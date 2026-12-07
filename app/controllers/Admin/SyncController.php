<?php
// app/controllers/Admin/SyncController.php — Admin → Sincronização: leitura contínua da aba BD, alterações externas,
// linhas que sumiram, conflitos e fila de escrita na planilha
declare(strict_types=1);

namespace App\controllers\Admin;

use App\Auth\Rbac;
use App\Database;
use App\Google\GoogleApiException;
use App\Google\GoogleOAuthToken;
use App\Google\TechAccount;
use App\Http\HttpException;
use App\Http\Request;
use App\Import\BdLayout;
use App\Import\ImportException;
use App\Security\AuditLog;
use App\Security\Crypto;
use App\Security\Masker;
use App\Security\SecureSession;
use App\Settings;
use App\Sync\BdSync;
use App\Sync\RowState;
use App\Sync\SheetOutbox;

final class SyncController extends AdminController
{
    use RunReports;

    private const HOME = '/admin/sincronizacao';

    public function __construct(Request $request)
    {
        parent::__construct($request);
        Rbac::require('admin.sincronizacao');
    }

    /** GET /admin/sincronizacao */
    public function index(): never
    {
        $this->opportunistic();
        $this->page(null);
    }

    /** POST /admin/sincronizacao/abas/{id}/sincronizar — botão "Sincronizar agora" */
    public function syncNow(string $id): never
    {
        ['sheet' => $sheet, 'tab' => $tab] = $this->tab((int) $id);
        $r = (new BdSync())->cycle($sheet, $tab, $this->deadline(50), 'MANUAL', (int) $this->user['id']);
        $type = ['OK' => 'success', 'UNCHANGED' => 'info', 'NO_BASELINE' => 'warning', 'BLOCKED' => 'danger', 'BUSY' => 'warning', 'ERROR' => 'danger'][$r['status']] ?? 'info';
        SecureSession::flash($type, "{$sheet['name']}: {$r['message']}");
        $this->redirect(self::HOME);
    }

    /** POST /admin/sincronizacao/abas/{id}/leitura — liga ou desliga a leitura automática (cron) */
    public function toggleRead(string $id): never
    {
        ['sheet' => $sheet, 'tab' => $tab] = $this->tab((int) $id);
        $on = $this->request->input('ligar') === '1';
        if ($on && (int) Database::value("SELECT COUNT(*) FROM sheet_sync_state WHERE tab_id = :t AND entity = 'students'", ['t' => $tab['id']]) === 0) {
            SecureSession::flash('danger', 'Antes de ligar a leitura automática, faça uma importação desta aba em modo Gravar (Admin → Importações): é ela que cria a referência.');
            $this->redirect(self::HOME);
        }
        $data = ['sync_enabled' => $on ? 1 : 0, 'updated_by' => (int) $this->user['id']] + ($on ? [] : ['out_enabled' => 0]);
        if (!Database::updateVersioned('connected_sheets', (int) $sheet['id'], (int) $sheet['version'], $data)) {
            throw new HttpException(409, 'Conflito', 'A planilha foi alterada por outra pessoa. Recarregue a página.');
        }
        $this->adminAction(($on ? 'ligou' : 'desligou') . " a leitura automática da planilha \"{$sheet['name']}\"", 'connected_sheets', (int) $sheet['id'], ['sync_enabled' => [(int) $sheet['sync_enabled'], $on ? 1 : 0]]);
        SecureSession::flash('success', $on ? 'Leitura automática ligada. O cron passa a conferir esta aba a cada execução.' : 'Leitura automática desligada (a escrita na planilha também).');
        $this->redirect(self::HOME);
    }

    /** POST /admin/sincronizacao/abas/{id}/escrita — liga ou desliga a escrita do sistema na planilha */
    public function toggleWrite(string $id): never
    {
        ['sheet' => $sheet, 'tab' => $tab, 'sync' => $sync] = $this->tab((int) $id);
        $on = $this->request->input('ligar') === '1';
        if ($on) {
            $why = match (true) {
                (int) $sheet['write_enabled'] !== 1 => 'Esta planilha está cadastrada como somente leitura (Admin → Planilhas conectadas).',
                (int) $sheet['sync_enabled'] !== 1  => 'Ligue antes a leitura automática: a escrita depende dela para detectar conflitos.',
                $sync['control_col'] === null        => 'Prepare antes as colunas de controle (ID SISTEMA, ÚLTIMA ALTERAÇÃO, ALTERADO POR).',
                $this->request->input('confirmo') !== '1' => 'Marque a caixa confirmando que só a conta técnica edita esta planilha.',
                default => null,
            };
            if ($why !== null) {
                SecureSession::flash('danger', $why);
                $this->redirect(self::HOME);
            }
        }
        if (!Database::updateVersioned('connected_sheets', (int) $sheet['id'], (int) $sheet['version'], ['out_enabled' => $on ? 1 : 0, 'updated_by' => (int) $this->user['id']])) {
            throw new HttpException(409, 'Conflito', 'A planilha foi alterada por outra pessoa. Recarregue a página.');
        }
        RowState::saveTabSync((int) $tab['id'], ['content_hash' => null]);      // a próxima leitura confere tudo (e grava os IDs que faltam)
        $this->adminAction(($on ? 'ligou' : 'desligou') . " a escrita do sistema na planilha \"{$sheet['name']}\"", 'connected_sheets', (int) $sheet['id'], ['out_enabled' => [(int) $sheet['out_enabled'], $on ? 1 : 0]]);
        SecureSession::flash('success', $on ? 'Escrita ligada. Na próxima sincronização o sistema grava o ID SISTEMA de cada linha e passa a enviar as alterações feitas aqui.' : 'Escrita desligada. As alterações feitas no sistema ficam na fila.');
        $this->redirect(self::HOME);
    }

    /** POST /admin/sincronizacao/abas/{id}/colunas — cria, oculta e protege as colunas de controle */
    public function prepareColumns(string $id): never
    {
        ['sheet' => $sheet, 'tab' => $tab] = $this->tab((int) $id);
        if ((int) $sheet['write_enabled'] !== 1) {
            SecureSession::flash('danger', 'Esta planilha está cadastrada como somente leitura (Admin → Planilhas conectadas). O sistema não escreve nela.');
            $this->redirect(self::HOME);
        }
        try {
            $msg = BdSync::prepareControlColumns($sheet, $tab, $this->deadline(40));
            $this->adminAction("preparou as colunas de controle na planilha \"{$sheet['name']}\"", 'connected_sheets', (int) $sheet['id']);
            SecureSession::flash('success', $msg);
        } catch (ImportException $e) {
            SecureSession::flash('danger', $e->getMessage());
        } catch (GoogleApiException $e) {
            SecureSession::flash('danger', $e->friendly(GoogleOAuthToken::accountEmail() ?? TechAccount::expectedEmail()));
        }
        $this->redirect(self::HOME);
    }

    /** POST /admin/sincronizacao/ausentes/{id} — aluno cuja linha sumiu da aba: manter no sistema ou enviar para a lixeira */
    public function decideMissing(string $id): never
    {
        $decision = $this->request->input('decisao') === 'LIXEIRA' ? 'LIXEIRA' : 'MANTER';
        $reason = trim((string) $this->request->input('motivo', ''));
        if ($decision === 'LIXEIRA' && mb_strlen($reason) < 10) {
            SecureSession::flash('danger', 'Para enviar a ficha para a lixeira, informe o motivo (mínimo de 10 caracteres).');
            $this->redirect(self::HOME . '#ausentes');
        }
        try {
            SecureSession::flash('success', BdSync::decideMissing((int) $id, $decision, $reason, (int) $this->user['id']));
        } catch (ImportException | \InvalidArgumentException $e) {
            SecureSession::flash('danger', $e->getMessage());
        }
        $this->redirect(self::HOME . '#ausentes');
    }

    /** POST /admin/sincronizacao/conflitos/{id} — escolhe qual valor vale */
    public function resolveConflict(string $id): never
    {
        $decision = $this->request->input('decisao');
        if (!in_array($decision, ['SISTEMA', 'PLANILHA'], true)) {
            throw new HttpException(422, 'Decisão inválida', 'Escolha entre o valor do sistema e o valor da planilha.');
        }
        try {
            SecureSession::flash('success', BdSync::resolveConflict((int) $id, $decision, trim((string) $this->request->input('observacao', '')), (int) $this->user['id']));
        } catch (ImportException $e) {
            SecureSession::flash('danger', $e->getMessage());
        }
        $this->redirect(self::HOME . '#conflitos');
    }

    /** POST /admin/sincronizacao/conflitos/{id}/ver — mostra os valores completos de um conflito (leitura sensível, auditada) */
    public function revealConflict(string $id): never
    {
        $c = Database::row("SELECT id, entity_id, field_name FROM sync_conflicts WHERE id = :id AND status = 'PENDING'", ['id' => (int) $id]) ?? throw HttpException::notFound();
        AuditLog::log('VER_SENSIVEL', 'students', (int) $c['entity_id'], 'Viu os valores completos do conflito #' . $c['id'] . ' (coluna "' . BdLayout::header((string) $c['field_name']) . '")');
        $this->page((int) $c['id']);
    }

    /** POST /admin/sincronizacao/fila/{id} — cancela ou reenvia um item da fila de escrita */
    public function queueItem(string $id): never
    {
        $item = Database::row("SELECT * FROM sheet_outbox WHERE id = :id AND operation = 'UPDATE_ROW'", ['id' => (int) $id]) ?? throw HttpException::notFound();
        $action = $this->request->input('acao');
        $label = Masker::name((string) Database::value('SELECT full_name FROM students WHERE id = :id', ['id' => $item['entity_id']]));
        if ($action === 'reenviar' && $item['status'] === 'FAILED') {
            Database::run("UPDATE sheet_outbox SET status = 'PENDING', attempts = 0, next_attempt_at = NULL, last_error = NULL WHERE id = :id", ['id' => $item['id']]);
            RowState::saveTabSync((int) $item['tab_id'], ['content_hash' => null]);
            AuditLog::log('ADMIN', 'students', (int) $item['entity_id'], "Fila de escrita: item #{$item['id']} ({$label}) recolocado para envio");
            SecureSession::flash('success', "{$label}: a escrita será tentada de novo na próxima sincronização.");
        } elseif ($action === 'cancelar' && in_array($item['status'], ['PENDING', 'FAILED'], true)) {
            Database::transaction(static function () use ($item, $label): void {
                SheetOutbox::setStatus((int) $item['id'], 'CANCELLED', 'Cancelado por um administrador.');
                // sem a escrita, sistema e planilha ficariam diferentes sem ninguém saber: a linha é relida e volta a valer a planilha
                Database::run('UPDATE sheet_sync_state SET row_hash = :h WHERE tab_id = :t AND row_key = :k', ['h' => str_repeat('0', 64), 't' => $item['tab_id'], 'k' => $item['row_key']]);
                RowState::saveTabSync((int) $item['tab_id'], ['content_hash' => null]);
                AuditLog::log('ADMIN', 'students', (int) $item['entity_id'], "Fila de escrita: item #{$item['id']} ({$label}) cancelado; o sistema volta a ter o valor da planilha");
            });
            SecureSession::flash('success', "{$label}: escrita cancelada. Na próxima sincronização o sistema volta a ter o valor que está na planilha.");
        } else {
            SecureSession::flash('warning', $item['status'] === 'CONFLICT' ? 'Este item está retido por um conflito: resolva o conflito.' : 'Este item não pode mais ser alterado.');
        }
        $this->redirect(self::HOME . '#fila');
    }

    /** GET /admin/sincronizacao/alteracoes — histórico completo das alterações feitas direto na planilha */
    public function changes(): never
    {
        $page = max(1, (int) ($this->request->query('pagina', '1') ?? 1));
        $per = 100;
        $this->render('admin/sincronizacao/alteracoes', ['titulo' => 'Alterações feitas na planilha', 'secaoAdmin' => 'sincronizacao', 'pagina' => $page, 'porPagina' => $per,
            'total' => (int) Database::value('SELECT COUNT(*) FROM external_sheet_changes'),
            'alteracoes' => Database::rows("SELECT x.*, s.name AS sheet_name FROM external_sheet_changes x LEFT JOIN connected_sheets s ON s.id = x.connected_sheet_id ORDER BY x.id DESC LIMIT {$per} OFFSET " . (($page - 1) * $per)),
            'contaTecnica' => TechAccount::expectedEmail()]);
    }

    /** GET /admin/sincronizacao/execucoes/{id} */
    public function run(string $id): never
    {
        $this->showRun((int) $id, ['SYNC'], 'sincronizacao', self::HOME . '/execucoes', self::HOME);
    }

    /** GET /admin/sincronizacao/execucoes/{id}/exportar */
    public function runCsv(string $id): never
    {
        $this->exportRun((int) $id, ['SYNC']);
    }

    // ---- apoio -------------------------------------------------------------------------------------------------

    private function page(?int $revealConflictId): never
    {
        $tabs = [];
        foreach (BdSync::tabs() as $t) {
            $tabId = (int) $t['tab']['id'];
            $counts = Database::row("SELECT SUM(status = 'OK') AS ok, SUM(status = 'PENDING_CONFIRMATION') AS ausentes FROM sheet_sync_state WHERE tab_id = :t AND entity = 'students'", ['t' => $tabId]) ?? [];
            $tabs[] = $t + ['acompanhados' => (int) ($counts['ok'] ?? 0), 'ausentes' => (int) ($counts['ausentes'] ?? 0), 'nao_acompanhadas' => count(RowState::skipped($t['sync'])), 'ano' => BdSync::yearOf($t['sheet']),
                'fila' => (int) Database::value("SELECT COUNT(*) FROM sheet_outbox WHERE tab_id = :t AND status = 'PENDING'", ['t' => $tabId])];
        }
        $conflicts = [];
        foreach (Database::rows("SELECT c.*, s.name AS sheet_name, st.full_name FROM sync_conflicts c LEFT JOIN connected_sheets s ON s.id = c.connected_sheet_id LEFT JOIN students st ON st.id = c.entity_id
                                 WHERE c.status = 'PENDING' AND c.entity = 'students' ORDER BY c.id LIMIT 100") as $c) {
            $f = (string) $c['field_name'];
            $full = $revealConflictId === (int) $c['id'];
            $show = static fn(?string $enc): string => ($v = (string) Crypto::decrypt((string) $enc, 'sync_conflicts.value')) === '' ? '(vazio)' : ($full ? $v : BdLayout::mask($f, $v));
            $conflicts[] = ['id' => (int) $c['id'], 'planilha' => $c['sheet_name'], 'linha' => (int) $c['row_number'], 'aluno' => Masker::name((string) $c['full_name']), 'coluna' => BdLayout::header($f),
                'quando' => $c['detected_at'], 'base' => $show($c['base_value_enc']), 'sistema' => $show($c['system_value_enc']), 'na_planilha' => $show($c['sheet_value_enc']),
                'revelado' => $full, 'mascarado' => !$full && !BdLayout::isOpen($f)];
        }
        $queue = [];
        foreach (Database::rows("SELECT o.*, s.name AS sheet_name, st.full_name FROM sheet_outbox o LEFT JOIN connected_sheets s ON s.id = o.connected_sheet_id LEFT JOIN students st ON st.id = o.entity_id
                                 WHERE o.operation = 'UPDATE_ROW' AND o.status IN ('PENDING', 'FAILED', 'CONFLICT') ORDER BY o.id LIMIT 100") as $o) {
            $p = SheetOutbox::decode($o);
            $queue[] = ['id' => (int) $o['id'], 'planilha' => $o['sheet_name'], 'aluno' => Masker::name((string) $o['full_name']), 'colunas' => implode(', ', array_map([BdLayout::class, 'header'], array_keys($p['fields']))),
                'status' => $o['status'], 'tentativas' => (int) $o['attempts'], 'proxima' => $o['next_attempt_at'], 'erro' => $o['last_error'], 'criado' => $o['created_at'], 'por' => $p['by']];
        }
        $cron = Database::row("SELECT started_at, finished_at, status, summary, error FROM cron_runs WHERE job_name = 'sync_sheets' ORDER BY id DESC LIMIT 1");
        $minutes = max(1, Settings::int('sync.cron_minutes', 5));
        $this->render('admin/sincronizacao/index', ['titulo' => 'Sincronização', 'secaoAdmin' => 'sincronizacao', 'abas' => $tabs, 'conflitos' => $conflicts, 'fila' => $queue,
            'conectada' => GoogleOAuthToken::isConnected(), 'contaTecnica' => TechAccount::expectedEmail(), 'cron' => $cron, 'cronMinutos' => $minutes,
            'cronAtrasado' => $cron === null || strtotime((string) $cron['started_at']) < time() - 3 * 60 * $minutes,
            'ausentes' => Database::rows("SELECT st.id, st.`row_number`, st.missing_since, s.name AS sheet_name, a.full_name,
                                                 (SELECT GROUP_CONCAT(CONCAT(c.grade, c.letter, '/', e.school_year) ORDER BY e.school_year DESC SEPARATOR ', ') FROM enrollments e JOIN classes c ON c.id = e.class_id
                                                  WHERE e.student_id = a.id AND e.status = 'ATIVA' AND e.deleted_at IS NULL) AS turmas
                                          FROM sheet_sync_state st JOIN connected_sheet_tabs t ON t.id = st.tab_id JOIN connected_sheets s ON s.id = t.connected_sheet_id JOIN students a ON a.id = st.entity_id
                                          WHERE st.status = 'PENDING_CONFIRMATION' AND st.entity = 'students' AND a.deleted_at IS NULL ORDER BY st.missing_since LIMIT 200"),
            'alteracoes' => Database::rows('SELECT x.*, s.name AS sheet_name FROM external_sheet_changes x LEFT JOIN connected_sheets s ON s.id = x.connected_sheet_id ORDER BY x.id DESC LIMIT 30'),
            'totalAlteracoes' => (int) Database::value('SELECT COUNT(*) FROM external_sheet_changes'),
            'execucoes' => Database::rows("SELECT r.id, r.trigger_type, r.status, r.started_at, r.finished_at, r.external_changes, r.conflicts, r.rows_written, r.rows_created, r.rows_updated, r.errors, s.name AS sheet_name, u.email AS user_email
                                           FROM sync_runs r LEFT JOIN connected_sheets s ON s.id = r.connected_sheet_id LEFT JOIN users u ON u.id = r.triggered_by WHERE r.kind = 'SYNC' ORDER BY r.id DESC LIMIT 15"),
            'filaTotais' => Database::row("SELECT SUM(status = 'PENDING') AS pendentes, SUM(status = 'FAILED') AS falhas, SUM(status = 'CONFLICT') AS conflitos, SUM(status = 'DONE') AS enviadas FROM sheet_outbox WHERE operation = 'UPDATE_ROW'") ?? []]);
    }

    /**
     * Rede de segurança para quando o cron do cPanel não está rodando: ao abrir esta tela, as abas com leitura automática
     * ligada e leitura atrasada são conferidas na hora (com prazo curto). Liga/desliga em Configurações → Sincronização.
     */
    private function opportunistic(): void
    {
        if (!Settings::bool('sync.opportunistic', true) || !GoogleOAuthToken::isConnected()) {
            return;
        }
        $stale = time() - 2 * 60 * max(1, Settings::int('sync.cron_minutes', 5));
        $deadline = $this->deadline(15);
        foreach (BdSync::tabs() as $t) {
            if ((int) $t['sheet']['sync_enabled'] !== 1 || $t['sync']['blocked_reason'] !== null || time() >= $deadline - 5) {
                continue;
            }
            if ($t['sync']['last_read_at'] !== null && strtotime((string) $t['sync']['last_read_at']) >= $stale) {
                continue;
            }
            (new BdSync())->cycle($t['sheet'], $t['tab'], $deadline, 'OPORTUNISTA', (int) $this->user['id']);
        }
    }

    /** @return array{sheet:array<string,mixed>,tab:array<string,mixed>,sync:array<string,mixed>} */
    private function tab(int $tabId): array
    {
        foreach (BdSync::tabs() as $t) {
            if ((int) $t['tab']['id'] === $tabId) {
                return $t;
            }
        }
        throw HttpException::notFound();
    }

    /** Prazo de trabalho desta requisição (hospedagem compartilhada costuma limitar a 30 s). */
    private function deadline(int $wanted): int
    {
        @set_time_limit(120);
        $max = (int) ini_get('max_execution_time');
        return time() + ($max > 0 ? max(8, min($wanted, $max - 6)) : $wanted);
    }
}
