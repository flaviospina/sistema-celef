<?php
// app/Sync/BdSync.php — sincronização contínua da aba BD: lê o que mudou na planilha, aponta alteração externa,
// linhas que sumiram e conflitos, e escreve na planilha o que foi alterado no sistema.
declare(strict_types=1);

namespace App\Sync;

use App\Database;
use App\Google\DriveClient;
use App\Google\GoogleApiException;
use App\Google\SheetsClient;
use App\Google\TechAccount;
use App\Import\BdImporter;
use App\Import\BdLayout;
use App\Import\FieldParser;
use App\Import\ImportException;
use App\Import\ImportRun;
use App\Security\AuditLog;
use App\Security\Crypto;
use App\Security\Logger;
use App\Security\Masker;
use App\Security\SecurityEvents;
use App\Settings;

/**
 * Um ciclo, por aba:
 *   1. lê a aba inteira (uma chamada) e compara cada linha com o "retrato" guardado na última sincronização;
 *   2. só as linhas diferentes passam pelo importador (origem PLANILHA:<nome>); para cada coluna alterada fica o registro
 *      de alteração externa, com o autor informado pelo Drive;
 *   3. quem era acompanhado e não está mais na aba vai para "aguardando confirmação" (nada é apagado);
 *   4. se o sistema tem escrita ligada: grava o ID SISTEMA das linhas e envia a fila de saída; campo alterado dos dois
 *      lados vira conflito e ninguém é sobrescrito.
 * Proteção: se uma leitura mostrar mudança em massa (planilha trocada, aba limpa, leitura truncada), nada é aplicado e a
 * leitura automática fica suspensa até um administrador conferir com uma importação manual.
 */
final class BdSync
{
    public const PROTECT_LABEL = 'Sistema CELEF: colunas de controle (não editar)';

    /** @var array<string,mixed> */
    private array $sheet = [];
    /** @var array<string,mixed> */
    private array $tab = [];
    private int $tabId = 0;
    private string $trigger = 'CRON';
    private ?int $actorId = null;
    private ?ImportRun $run = null;
    /** @var list<array<string,mixed>> */
    private array $external = [];
    private int $conflicts = 0;
    private bool $postponed = false;
    private int $year = 0;

    /**
     * Abas BD conhecidas (as que já receberam uma importação em modo gravar), com a planilha e o andamento.
     * @return list<array{sheet:array<string,mixed>,tab:array<string,mixed>,sync:array<string,mixed>}>
     */
    public static function tabs(): array
    {
        $out = [];
        foreach (Database::rows("SELECT t.id AS tab_id FROM connected_sheet_tabs t JOIN connected_sheets s ON s.id = t.connected_sheet_id
                                 WHERE t.tab_kind = 'ALUNOS' AND t.deleted_at IS NULL AND t.is_active = 1 AND s.deleted_at IS NULL ORDER BY s.school_year DESC, s.name") as $r) {
            $tab = Database::row('SELECT * FROM connected_sheet_tabs WHERE id = :id', ['id' => $r['tab_id']]);
            $out[] = ['tab' => $tab, 'sheet' => Database::row('SELECT * FROM connected_sheets WHERE id = :id', ['id' => $tab['connected_sheet_id']]), 'sync' => RowState::tabSync((int) $tab['id'])];
        }
        return $out;
    }

    /** Ano letivo das turmas da aba: o informado na última importação gravada (é ela que cria a referência). @param array<string,mixed> $sheet */
    public static function yearOf(array $sheet): int
    {
        return (int) (Database::value("SELECT school_year FROM sync_runs WHERE kind = 'BD' AND mode = 'WRITE' AND status = 'OK' AND connected_sheet_id = :s ORDER BY id DESC LIMIT 1", ['s' => $sheet['id']])
            ?? $sheet['school_year'] ?? 0);
    }

    /**
     * Executa um ciclo completo para uma aba.
     * @param array<string,mixed> $sheet  @param array<string,mixed> $tab
     * @return array{status:string,message:string,run_id:?int,external:int,missing:int,conflicts:int,written:int,stamped:int}
     *         status = OK | UNCHANGED | NO_BASELINE | BLOCKED | BUSY | ERROR
     */
    public function cycle(array $sheet, array $tab, int $deadline, string $trigger = 'CRON', ?int $actorId = null): array
    {
        $this->sheet = $sheet;
        $this->tab = $tab;
        $this->tabId = (int) $tab['id'];
        $this->trigger = $trigger;
        $this->actorId = $actorId;
        $this->run = null;
        $this->external = [];
        $this->conflicts = 0;
        $this->postponed = false;

        if (!Database::lock('sync_tab_' . $this->tabId, 0)) {
            return self::result('BUSY', 'Já há uma sincronização desta aba em andamento.');
        }
        $prevOrigin = Database::origin();
        $prevActor = Database::actorUserId();
        try {
            return $this->doCycle($deadline);
        } catch (GoogleApiException $e) {
            return $this->fail($e->friendly(TechAccount::expectedEmail()), $e);
        } catch (ImportException $e) {
            return $this->fail($e->getMessage(), $e);
        } catch (\Throwable $e) {
            Logger::exception($e, 'Falha na sincronização da BD');
            return $this->fail('Erro inesperado na sincronização. O detalhe está no log do sistema.', $e);
        } finally {
            Database::setActor($prevActor, $prevOrigin);
            Database::unlock('sync_tab_' . $this->tabId);
        }
    }

    /** @return array{status:string,message:string,run_id:?int,external:int,missing:int,conflicts:int,written:int,stamped:int} */
    private function doCycle(int $deadline): array
    {
        $sheetId = (int) $this->sheet['id'];
        $sync = RowState::tabSync($this->tabId);
        $states = Database::rows("SELECT id, entity_id, `row_number`, row_hash, status FROM sheet_sync_state WHERE tab_id = :t AND entity = 'students'", ['t' => $this->tabId]);
        if ($states === []) {
            return self::result('NO_BASELINE', 'Ainda não há carga de referência desta aba. Faça uma importação em modo Gravar (Admin → Importações).');
        }
        if ($sync['blocked_reason'] !== null) {
            return self::result('BLOCKED', (string) $sync['blocked_reason']);
        }
        $year = $this->year = self::yearOf($this->sheet);
        if ($year < 2000) {
            return self::result('ERROR', 'Não foi possível saber o ano letivo desta aba. Faça uma importação em modo Gravar (Admin → Importações) informando o ano.');
        }

        ['rows' => $rows, 'layout' => $layout, 'map' => $map, 'total' => $total] = $this->read($deadline);
        $idCol = $layout['control']['sys_id'] ?? null;
        $contentHash = RowState::contentHash($rows, $map);
        $canWrite = (int) $this->sheet['write_enabled'] === 1 && (int) $this->sheet['out_enabled'] === 1 && $idCol !== null;
        $open = SheetOutbox::open($sheetId, $this->tabId);
        $now = date('Y-m-d H:i:s');

        if ($contentHash === $sync['content_hash'] && ($open === [] || !$canWrite)) {
            RowState::saveTabSync($this->tabId, ['last_read_at' => $now, 'last_error' => null]);
            return self::result('UNCHANGED', 'Nada mudou na planilha desde a última leitura.');
        }

        // ---- 1. casa cada linha com o retrato guardado (pela impressão digital: a posição pode ter mudado) -------------
        // Só os acompanhados entram: a linha de quem estava "aguardando confirmação" ou já teve decisão, se reaparecer, passa
        // de novo pelo importador (que sabe, por exemplo, que a ficha está na lixeira).
        $pool = [];
        foreach ($states as $k => $st) {
            if ($st['status'] === 'OK') { $pool[$st['row_hash']][] = $k; }
        }
        $skipped = RowState::skipped($sync);     // linhas que não viram ficha (repetidas, com erro): só voltam a ser avaliadas se mudarem
        $rowStudent = [];   // índice da linha → id do aluno
        $seen = [];
        $moved = [];
        $candidates = [];
        for ($i = 1; $i <= $total; $i++) {
            $snap = RowState::snapshot($rows[$i], $map);
            if (!isset($snap['full_name'])) {
                continue;
            }
            $h = RowState::hash($snap);
            $pick = null;
            foreach ($pool[$h] ?? [] as $n => $k) {
                $pick ??= $n;
                if ((int) $states[$k]['row_number'] === $i + 1) { $pick = $n; break; }
            }
            if ($pick === null) {
                if (!isset($skipped[$h])) { $candidates[] = $i; }
                continue;
            }
            $k = $pool[$h][$pick];
            unset($pool[$h][$pick]);
            $seen[$k] = true;
            $rowStudent[$i] = (int) $states[$k]['entity_id'];
            if ((int) $states[$k]['row_number'] !== $i + 1) { $moved[(int) $states[$k]['id']] = $i + 1; }
        }

        // ---- 2. trava de mudança em massa ----------------------------------------------------------------------------------
        $tracked = count(array_filter($states, static fn(array $s): bool => $s['status'] === 'OK'));
        $pct = Settings::int('sync.mass_change_pct', 25);
        $limit = max(25, (int) ceil($tracked * $pct / 100));
        if (count($candidates) > $limit) {
            return $this->block(count($candidates) . " linhas da aba estão diferentes da última leitura (o limite para aplicar sozinho é {$limit}). Nada foi aplicado.");
        }

        // ---- 3. linhas novas ou alteradas passam pelo importador --------------------------------------------------------------
        $complete = true;
        $imported = [];
        if ($candidates !== []) {
            $dup = BdImporter::sameStudentRows($rows, $map, $total);
            $dup['ids'] = BdImporter::idCounts($rows, $idCol);
            $importer = new BdImporter();
            $pendingFor = static fn(int $sid): array => SheetOutbox::fieldsOf($open[$sid] ?? []);
            Database::setActor($this->actorId, 'PLANILHA:' . mb_substr((string) $this->sheet['name'], 0, 45));
            foreach ($candidates as $i) {
                if (time() >= $deadline - 6) {
                    $complete = false;
                    break;
                }
                $res = $importer->processRow($this->run(), $rows, $i, $map, $dup, $year, $this->actorId, true, $idCol, $pendingFor);
                if ($res['status'] !== 'imported' || $res['student_id'] === null) {
                    continue;
                }
                $sid = $res['student_id'];
                $rowStudent[$i] = $sid;
                $imported[$sid] = true;
                $this->afterRow($sid, $i + 1, RowState::snapshot($rows[$i], $map), $open[$sid] ?? []);
            }
            Database::setActor($this->actorId, $this->trigger === 'CRON' ? 'CRON' : 'APP');
        }
        if (!$complete) {
            // o prazo acabou no meio: o que já foi aplicado está gravado; a próxima execução continua do que falta
            $this->recordExternal($deadline);
            $this->closeRun('PARTIAL');
            RowState::saveTabSync($this->tabId, ['last_read_at' => $now, 'last_change_at' => $now, 'last_error' => null]);
            return self::result('OK', 'Leitura parcial (prazo da execução); continua na próxima.', $this->run?->id, count($this->external), 0, $this->conflicts);
        }

        // ---- 4. posição e sumiço -----------------------------------------------------------------------------------------------------
        foreach ($moved as $stateId => $rowNumber) {
            Database::run('UPDATE sheet_sync_state SET `row_number` = :n WHERE id = :id', ['n' => $rowNumber, 'id' => $stateId]);
        }
        $missing = [];
        foreach ($states as $k => $st) {
            if ($st['status'] === 'OK' && !isset($seen[$k]) && !isset($imported[(int) $st['entity_id']])) {
                $missing[] = $st;
            }
        }
        $missLimit = max(10, (int) ceil($tracked * 0.10));
        if (count($missing) > $missLimit) {
            $this->recordExternal($deadline);
            $this->closeRun('PARTIAL');
            return $this->block(count($missing) . " alunos acompanhados não estão mais na aba (o limite para tratar sozinho é {$missLimit}). Ninguém foi marcado como ausente.");
        }
        foreach ($missing as $st) {
            Database::run("UPDATE sheet_sync_state SET status = 'PENDING_CONFIRMATION', missing_since = NOW(3) WHERE id = :id", ['id' => $st['id']]);
            $label = Masker::name((string) Database::value('SELECT full_name FROM students WHERE id = :id', ['id' => $st['entity_id']]));
            $this->run()->finding(ImportRun::AVISO, 'LINHA_SUMIU', "{$label}: estava na linha {$st['row_number']} e não está mais na aba. Nada foi apagado; decida em Admin → Sincronização.", $this->tabId, null, $label);
            $this->run()->count('sumiram');
            $this->external[] = ['row' => (int) $st['row_number'], 'label' => $label, 'column' => '(linha removida)', 'old' => $label, 'new' => '(vazio)', 'audit' => null,
                'student' => (int) $st['entity_id']];
        }
        $this->recordExternal($deadline);

        // ---- 5. escrita na planilha -----------------------------------------------------------------------------------------------------
        $stamped = 0;
        $written = 0;
        $wrote = false;
        $writeError = null;
        if ($canWrite) {
            $open = SheetOutbox::open($sheetId, $this->tabId);      // a leitura acima pode ter retido itens em conflito
            try {
                [$stamped, $written] = $this->writeOut($rows, $map, $layout['control'], $rowStudent, $open, $deadline, $contentHash);
                $wrote = $stamped + $written > 0;
                if ($stamped > 0) {
                    AuditLog::log('SYNC_OUT', 'connected_sheets', $sheetId, "ID SISTEMA gravado em {$stamped} linha(s) da aba {$this->tab['tab_title']} de \"{$this->sheet['name']}\"");
                }
            } catch (GoogleApiException $e) {
                $writeError = $e->friendly(TechAccount::expectedEmail());
                Logger::exception($e, 'Falha ao escrever na planilha (fila de saída)');
            }
        }

        $changed = $this->external !== [] || $wrote || $this->conflicts > 0;
        RowState::saveTabSync($this->tabId, ['content_hash' => $wrote || $writeError !== null || $this->postponed ? null : $contentHash, 'last_read_at' => $now, 'last_error' => $writeError,
            'control_col' => $idCol === null ? null : $idCol + 1, 'skipped_hashes' => RowState::untracked($this->tabId, $rows, $map)] + ($changed ? ['last_change_at' => $now] : []));
        $runId = $this->run?->id;
        $nExternal = count($this->external);
        if ($this->run !== null) {
            AuditLog::log('SYNC_IN', 'connected_sheets', $sheetId, "Leitura da aba {$this->tab['tab_title']} de \"{$this->sheet['name']}\": {$nExternal} alteração(ões) externa(s), "
                . count($missing) . " linha(s) removida(s), {$this->conflicts} conflito(s), {$written} escrita(s)");
        }
        $this->closeRun($writeError === null ? 'OK' : 'PARTIAL', $written + $stamped);
        $parts = array_filter([
            $nExternal > 0 ? "{$nExternal} alteração(ões) feita(s) na planilha" : null, $missing !== [] ? count($missing) . ' linha(s) removida(s)' : null,
            $this->conflicts > 0 ? "{$this->conflicts} conflito(s)" : null, $written > 0 ? "{$written} linha(s) escrita(s) na planilha" : null,
            $stamped > 0 ? "{$stamped} ID(s) gravado(s)" : null, $writeError !== null ? 'escrita não concluída: ' . $writeError : null,
            $this->postponed ? 'a planilha foi alterada durante a sincronização: a escrita ficou para a próxima' : null,
        ]);
        return self::result($changed || $missing !== [] ? 'OK' : 'UNCHANGED', $parts === [] ? 'Nada mudou na planilha desde a última leitura.' : ucfirst(implode('; ', $parts)) . '.',
            $runId, $nExternal, count($missing), $this->conflicts, $written, $stamped);
    }

    /**
     * Lê a aba; se o título guardado não existir mais (aba renomeada), localiza pelo identificador e atualiza o título.
     * @return array{rows:list<list<string>>,layout:array<string,mixed>,map:array<string,int>,total:int}
     */
    private function read(int $deadline): array
    {
        try {
            return BdImporter::read($this->sheet, (string) $this->tab['tab_title'], $deadline);
        } catch (GoogleApiException | ImportException $e) {
            if ($e instanceof GoogleApiException && ($e->isAuth() || $e->isQuota() || $e->status >= 500)) {
                throw $e;
            }
            foreach (SheetsClient::metadata((string) $this->sheet['spreadsheet_id'], $deadline)['tabs'] as $t) {
                if ((int) $t['gid'] === (int) $this->tab['sheet_gid'] && $t['title'] !== $this->tab['tab_title']) {
                    Database::updateVersioned('connected_sheet_tabs', $this->tabId, (int) $this->tab['version'], ['tab_title' => mb_substr((string) $t['title'], 0, 100), 'updated_by' => $this->actorId]);
                    $this->tab['tab_title'] = $t['title'];
                    return BdImporter::read($this->sheet, (string) $t['title'], $deadline);
                }
            }
            throw $e;
        }
    }

    /**
     * Depois de importar uma linha alterada: descobre quais colunas mudaram em relação ao retrato, separa o que é conflito
     * com uma escrita pendente do sistema e grava o novo retrato.
     * @param array<string,string> $new  @param list<array<string,mixed>> $items itens abertos da fila de saída para este aluno
     */
    private function afterRow(int $studentId, int $rowNumber, array $new, array $items): void
    {
        $state = RowState::forStudent($this->tabId, $studentId);
        $label = Masker::name($new['full_name'] ?? '');
        $save = $new;
        if ($state === null) {
            $audit = AuditLog::log('ALTERACAO_EXTERNA_PLANILHA', 'students', $studentId, "Linha nova na planilha \"{$this->sheet['name']}\" (linha {$rowNumber}): {$label}");
            $this->external[] = ['row' => $rowNumber, 'label' => $label, 'column' => '(linha nova)', 'old' => '(vazio)', 'new' => $label, 'audit' => $audit, 'student' => $studentId];
        } else {
            $old = RowState::decode($state['row_snapshot_enc']);
            $changes = [];
            foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $f) {
                $a = $old[$f] ?? '';
                $b = $new[$f] ?? '';
                if ($a === $b || $old === []) {
                    continue;
                }
                $item = self::itemWith($items, $f);
                if ($item === null) {
                    $changes[$f] = [$a, $b];
                    continue;
                }
                $want = FieldParser::clean(SheetOutbox::decode($item)['fields'][$f]) ?? '';
                if ($b === $want) {
                    $this->fieldSettled($item, $f);          // a planilha já tem o valor que o sistema ia escrever
                    continue;
                }
                $this->raiseConflict($item, $studentId, $rowNumber, $f, $a, $want, $b);
                if ($a === '') { unset($save[$f]); } else { $save[$f] = $a; }    // o retrato continua no valor anterior até alguém decidir
            }
            if ($state['status'] !== 'OK') {
                // a linha tinha sumido da aba e voltou
                $this->external[] = ['row' => $rowNumber, 'label' => $label, 'column' => '(linha de volta)', 'old' => '(vazio)', 'new' => $label, 'audit' => null, 'student' => $studentId];
            }
            if ($changes !== []) {
                $diff = [];
                foreach ($changes as $f => [$a, $b]) {
                    $diff[BdLayout::header($f)] = ['de' => BdLayout::mask($f, $a), 'para' => BdLayout::mask($f, $b)];
                }
                $audit = AuditLog::log('ALTERACAO_EXTERNA_PLANILHA', 'students', $studentId,
                    "Planilha \"{$this->sheet['name']}\", linha {$rowNumber} ({$label}): " . count($changes) . ' coluna(s) alterada(s) fora do sistema', ['colunas' => array_keys($diff)]);
                foreach ($diff as $header => $d) {
                    $this->external[] = ['row' => $rowNumber, 'label' => $label, 'column' => $header, 'old' => $d['de'], 'new' => $d['para'], 'audit' => $audit, 'student' => $studentId];
                }
            }
        }
        RowState::save($this->tabId, $studentId, $rowNumber, $save, RowState::hash($new));
    }

    /** @param list<array<string,mixed>> $items @return array<string,mixed>|null item aberto que traz o campo */
    private static function itemWith(array $items, string $field): ?array
    {
        foreach (array_reverse($items) as $it) {
            if (array_key_exists($field, SheetOutbox::decode($it)['fields'])) {
                return $it;
            }
        }
        return null;
    }

    /** O campo já está na planilha com o valor do sistema: sai do item (e encerra o conflito, se havia). @param array<string,mixed> $item */
    private function fieldSettled(array $item, string $field): void
    {
        $item = Database::row('SELECT * FROM sheet_outbox WHERE id = :id', ['id' => $item['id']]) ?? $item;     // o item pode ter sido alterado neste mesmo ciclo
        $p = SheetOutbox::decode($item);
        if (!array_key_exists($field, $p['fields'])) {
            return;
        }
        unset($p['fields'][$field], $p['expect'][$field]);
        Database::run("UPDATE sync_conflicts SET status = 'IGNORED', resolved_at = NOW(3), resolution_note = 'A planilha passou a ter o mesmo valor do sistema.' WHERE outbox_id = :o AND field_name = :f AND status = 'PENDING'",
            ['o' => $item['id'], 'f' => $field]);
        if ($p['fields'] === []) {
            SheetOutbox::setStatus((int) $item['id'], 'DONE');
        } else {
            SheetOutbox::store((int) $item['id'], $p);
        }
    }

    /**
     * O mesmo campo mudou na planilha e no sistema: registra o conflito com os três valores (cifrados) e retém a escrita.
     * @param array<string,mixed> $item
     */
    private function raiseConflict(array $item, int $studentId, int $rowNumber, string $field, string $base, string $system, string $sheetValue): void
    {
        $existing = Database::row("SELECT id FROM sync_conflicts WHERE entity = 'students' AND entity_id = :e AND field_name = :f AND connected_sheet_id = :s AND status = 'PENDING'",
            ['e' => $studentId, 'f' => $field, 's' => $this->sheet['id']]);
        if ($existing !== null) {
            // o conflito já estava aberto e a planilha mudou de novo: guarda o valor atual
            Database::run('UPDATE sync_conflicts SET sheet_value_enc = :v, `row_number` = :n WHERE id = :id', ['v' => Crypto::encrypt($sheetValue, 'sync_conflicts.value'), 'n' => $rowNumber, 'id' => $existing['id']]);
            return;
        }
        // o campo em conflito vai para um item só dele: os outros campos do mesmo aluno continuam podendo ser escritos
        $item = Database::row('SELECT * FROM sheet_outbox WHERE id = :id', ['id' => $item['id']]) ?? $item;     // o item pode ter sido alterado neste mesmo ciclo
        $p = SheetOutbox::decode($item);
        if (!array_key_exists($field, $p['fields'])) {
            return;
        }
        $outboxId = (int) $item['id'];
        if (count($p['fields']) > 1) {
            $rest = $p;
            unset($rest['fields'][$field], $rest['expect'][$field]);
            SheetOutbox::store($outboxId, $rest);
            $outboxId = Database::insert('sheet_outbox', ['connected_sheet_id' => $item['connected_sheet_id'], 'tab_id' => $item['tab_id'], 'entity' => 'students', 'entity_id' => $studentId,
                'operation' => 'UPDATE_ROW', 'row_key' => 'S' . $studentId, 'payload_json' => '{}', 'payload_hash' => str_repeat('0', 64), 'status' => 'CONFLICT', 'audit_log_id' => $item['audit_log_id']]);
            SheetOutbox::store($outboxId, ['fields' => [$field => $system], 'by' => $p['by'], 'expect' => []]);
        } else {
            SheetOutbox::setStatus($outboxId, 'CONFLICT');
        }
        Database::insert('sync_conflicts', ['sync_run_id' => $this->run()->id, 'connected_sheet_id' => $this->sheet['id'], 'tab_id' => $this->tabId, 'row_number' => $rowNumber, 'row_key' => 'S' . $studentId,
            'entity' => 'students', 'entity_id' => $studentId, 'field_name' => $field, 'base_value_enc' => Crypto::encrypt($base, 'sync_conflicts.value'),
            'system_value_enc' => Crypto::encrypt($system, 'sync_conflicts.value'), 'sheet_value_enc' => Crypto::encrypt($sheetValue, 'sync_conflicts.value'),
            'key_version' => Crypto::currentVersion(), 'outbox_id' => $outboxId]);
        AuditLog::log('SYNC_CONFLITO', 'students', $studentId, 'Conflito: a coluna "' . BdLayout::header($field) . "\" foi alterada na planilha \"{$this->sheet['name']}\" (linha {$rowNumber}) e no sistema. Nada foi sobrescrito.");
        $this->run()->finding(ImportRun::AVISO, 'CONFLITO', 'Linha ' . $rowNumber . ': a coluna "' . BdLayout::header($field) . '" foi alterada na planilha e no sistema. Decida em Admin → Sincronização.', $this->tabId, $rowNumber);
        $this->conflicts++;
    }

    /** Grava as alterações externas acumuladas, com a autoria informada pelo Drive, e gera o evento de segurança. */
    private function recordExternal(int $deadline): void
    {
        $pending = array_values(array_filter($this->external, static fn(array $e): bool => !isset($e['saved'])));
        if ($pending === []) {
            return;
        }
        $email = null;
        $modified = null;
        $revision = null;
        try {
            $f = DriveClient::file((string) $this->sheet['spreadsheet_id'], $deadline);
            [$email, $modified, $revision] = [$f['last_user_email'], $f['modified_at'], $f['head_revision']];
            if ($revision !== null) {
                Database::run('INSERT IGNORE INTO drive_revisions (connected_sheet_id, revision_id, modified_at, modifying_user_email, modifying_user_name) VALUES (:s, :r, :m, :e, :n)',
                    ['s' => $this->sheet['id'], 'r' => mb_substr($revision, 0, 64), 'm' => $modified ?? date('Y-m-d H:i:s'), 'e' => $email, 'n' => $f['last_user_name'] === null ? null : mb_substr((string) $f['last_user_name'], 0, 160)]);
            }
        } catch (\Throwable $e) {
            Logger::exception($e, 'Não foi possível consultar o autor da alteração no Drive');
        }
        $identified = $email !== null && $email !== TechAccount::expectedEmail();
        $who = $email === null ? 'autor não informado pelo Drive' : ($identified ? "último editor: {$email}" : "último editor: {$email} (conta compartilhada: a pessoa não pode ser identificada)");
        $rowsTouched = count(array_unique(array_map(static fn(array $e): string => $e['row'] . '/' . $e['student'], $pending)));
        $eventId = SecurityEvents::record('ALTERACAO_EXTERNA_PLANILHA', Settings::bool('sync.alert_external_changes', false) ? SecurityEvents::AVISO : SecurityEvents::INFO,
            "Planilha \"{$this->sheet['name']}\" alterada fora do sistema: " . count($pending) . " coluna(s) em {$rowsTouched} linha(s); {$who}",
            ['planilha' => $this->sheet['name'], 'aba' => $this->tab['tab_title'], 'linhas' => array_values(array_unique(array_column($pending, 'row'))), 'editor' => $email, 'autoria_identificada' => $identified],
            'connected_sheets', (int) $this->sheet['id'], Settings::bool('sync.alert_external_changes', false));
        foreach ($this->external as $k => $e) {
            if (isset($e['saved'])) {
                continue;
            }
            Database::insert('external_sheet_changes', ['sync_run_id' => $this->run()->id, 'connected_sheet_id' => $this->sheet['id'], 'tab_id' => $this->tabId, 'row_number' => $e['row'],
                'column_header' => mb_substr((string) $e['column'], 0, 100), 'row_key' => mb_substr((string) $e['label'], 0, 190), 'old_value_masked' => mb_substr((string) $e['old'], 0, 300),
                'new_value_masked' => mb_substr((string) $e['new'], 0, 300), 'drive_revision_id' => $revision === null ? null : mb_substr($revision, 0, 64), 'drive_modified_at' => $modified,
                'drive_user_email' => $email, 'authorship_identified' => $identified ? 1 : 0, 'security_event_id' => $eventId, 'audit_log_id' => $e['audit']]);
            $this->external[$k]['saved'] = true;
        }
    }

    /**
     * Grava o ID SISTEMA das linhas e envia a fila de saída. Devolve [ids gravados, linhas escritas].
     * @param list<list<string>> $rows  @param array<string,int> $map  @param array<string,int> $control
     * @param array<int,int> $rowStudent  @param array<int,list<array<string,mixed>>> $open
     * @return array{0:int,1:int}
     */
    private function writeOut(array $rows, array $map, array $control, array $rowStudent, array $open, int $deadline, string $contentHash): array
    {
        $tab = (string) $this->tab['tab_title'];
        $idCol = $control['sys_id'];
        $cell = static fn(int $col0, int $rowNumber): string => SheetsClient::range($tab, SheetsClient::colLetter($col0 + 1) . $rowNumber);
        $data = [];

        // ID SISTEMA: toda linha identificada deve trazer o id do aluno (regrava se alguém apagou, copiou ou desalinhou)
        $stamps = [];
        foreach ($rowStudent as $i => $sid) {
            if (BdImporter::rowId($rows[$i], $idCol) !== $sid) { $stamps[$i] = $sid; }
        }
        ksort($stamps);
        $letter = SheetsClient::colLetter($idCol + 1);
        $start = null;
        $values = [];
        $prev = null;
        foreach ($stamps + [PHP_INT_MAX => 0] as $i => $sid) {
            if ($start !== null && $i !== $prev + 1) {
                $data[] = ['range' => SheetsClient::range($tab, "{$letter}" . ($start + 1) . ":{$letter}" . ($prev + 1)), 'values' => $values];
                $start = null;
                $values = [];
            }
            if ($i === PHP_INT_MAX) { break; }
            $start ??= $i;
            $values[] = [$sid];
            $prev = $i;
        }

        // fila de saída
        $studentRow = array_flip($rowStudent);
        $plan = [];
        $stamp = date('d/m/Y H:i');
        foreach ($open as $sid => $items) {
            foreach ($items as $item) {
                if (!SheetOutbox::isDue($item)) {
                    continue;
                }
                if (!isset($studentRow[$sid])) {
                    SheetOutbox::retryLater($item, 'A linha do aluno não foi encontrada na aba.');
                    continue;
                }
                $i = $studentRow[$sid];
                $base = RowState::decode(RowState::forStudent($this->tabId, $sid)['row_snapshot_enc'] ?? null);
                $p = SheetOutbox::decode($item);
                $cells = [];
                foreach ($p['fields'] as $f => $v) {
                    if (!isset($map[$f])) {
                        continue;       // a coluna não existe (mais) nesta aba: não há onde escrever
                    }
                    $cur = FieldParser::clean($rows[$i][$map[$f]] ?? null) ?? '';
                    $want = FieldParser::clean($v) ?? '';
                    $expect = array_key_exists($f, $p['expect']) ? (FieldParser::clean($p['expect'][$f]) ?? '') : null;
                    if ($cur === $want) {
                        continue;
                    }
                    if ($cur === ($base[$f] ?? '') || $cur === $expect) {
                        $cells[$f] = $want;
                        $data[] = ['range' => $cell($map[$f], $i + 1), 'values' => [[$want]]];
                    } else {
                        $this->raiseConflict($item, $sid, $i + 1, $f, $base[$f] ?? '', $want, $cur);
                    }
                }
                if ($cells !== []) {
                    if (isset($control['sys_updated_at'])) { $data[] = ['range' => $cell($control['sys_updated_at'], $i + 1), 'values' => [[$stamp]]]; }
                    if (isset($control['sys_updated_by'])) { $data[] = ['range' => $cell($control['sys_updated_by'], $i + 1), 'values' => [[(string) ($p['by'] ?? 'Sistema CELEF')]]]; }
                }
                $plan[] = ['item' => $item, 'sid' => $sid, 'i' => $i, 'cells' => $cells, 'base' => $base];
            }
        }
        if ($data === []) {
            foreach ($plan as $pl) {
                if (Database::value("SELECT status FROM sheet_outbox WHERE id = :id", ['id' => $pl['item']['id']]) === 'PENDING') {
                    SheetOutbox::setStatus((int) $pl['item']['id'], 'DONE');      // nada a escrever: a planilha já está igual
                }
            }
            return [0, 0];
        }
        // A escrita é por posição (linha/coluna). Se alguém inseriu, apagou ou ordenou linhas depois da leitura, os endereços
        // não valem mais: confere de novo imediatamente antes de escrever e, se algo mudou, deixa para o próximo ciclo.
        $check = BdImporter::read($this->sheet, $tab, $deadline);
        if (RowState::contentHash($check['rows'], $check['map']) !== $contentHash || ($check['layout']['control']['sys_id'] ?? null) !== $idCol || $check['map'] !== $map) {
            $this->postponed = true;
            return [0, 0];
        }
        try {
            foreach (array_chunk($data, 400) as $chunk) {
                SheetsClient::batchUpdateValues((string) $this->sheet['spreadsheet_id'], $chunk, $deadline);
            }
        } catch (GoogleApiException $e) {
            foreach ($plan as $pl) {
                if ($pl['cells'] !== []) { SheetOutbox::retryLater($pl['item'], $e->friendly(TechAccount::expectedEmail())); }
            }
            throw $e;
        }

        // confere o que ficou na planilha e atualiza o retrato só nas colunas escritas
        $written = 0;
        $again = array_filter($plan, static fn(array $pl): bool => $pl['cells'] !== []) === [] ? null : BdImporter::read($this->sheet, $tab, $deadline);
        foreach ($plan as $pl) {
            $itemId = (int) $pl['item']['id'];
            $stillPending = Database::value('SELECT status FROM sheet_outbox WHERE id = :id', ['id' => $itemId]) === 'PENDING';
            if ($pl['cells'] !== [] && $again !== null) {
                $now = RowState::snapshot($again['rows'][$pl['i']] ?? [], $again['map']);
                if (array_filter(array_keys($pl['cells']), static fn(string $f): bool => ($now[$f] ?? '') !== $pl['cells'][$f]) !== []) {
                    // o que foi escrito não está onde deveria: a linha saiu do lugar no instante da escrita
                    SecurityEvents::record('FALHA_SINCRONIZACAO', SecurityEvents::AVISO, "Planilha \"{$this->sheet['name']}\": a linha " . ($pl['i'] + 1) . ' mudou de lugar durante uma escrita do sistema. Confira essa linha e as vizinhas.',
                        ['planilha' => $this->sheet['name'], 'aba' => $tab, 'linha' => $pl['i'] + 1], 'connected_sheets', (int) $this->sheet['id'], true);
                    SheetOutbox::retryLater($pl['item'], 'A linha mudou de lugar durante a escrita; será conferida de novo.');
                    continue;
                }
                $snap = $pl['base'];
                foreach (array_keys($pl['cells']) as $f) {
                    if (isset($now[$f])) { $snap[$f] = $now[$f]; } else { unset($snap[$f]); }
                }
                RowState::save($this->tabId, $pl['sid'], $pl['i'] + 1, $snap, RowState::hash($now));
                AuditLog::log('SYNC_OUT', 'students', $pl['sid'], "Planilha \"{$this->sheet['name']}\", linha " . ($pl['i'] + 1) . ': ' . count($pl['cells']) . ' coluna(s) escrita(s) pelo sistema',
                    ['colunas' => array_map([BdLayout::class, 'header'], array_keys($pl['cells']))]);
                $written++;
            }
            if ($stillPending) {
                SheetOutbox::setStatus($itemId, 'DONE');
            }
        }
        return [count($stamps), $written];
    }

    // ---- preparação das colunas de controle ---------------------------------------------------------------------------------

    /**
     * Cria (se faltarem) as colunas ID SISTEMA, ÚLTIMA ALTERAÇÃO e ALTERADO POR à direita dos dados, oculta e protege.
     * @param array<string,mixed> $sheet  @param array<string,mixed> $tab  @return string mensagem do que foi feito
     */
    public static function prepareControlColumns(array $sheet, array $tab, int $deadline): string
    {
        $id = (string) $sheet['spreadsheet_id'];
        $read = BdImporter::read($sheet, (string) $tab['tab_title'], $deadline);
        $control = $read['layout']['control'];
        $missing = array_diff_key(BdLayout::CONTROL, $control);
        $gid = (int) $tab['sheet_gid'];
        $meta = null;
        foreach (SheetsClient::metadata($id, $deadline)['tabs'] as $t) {
            if ((int) $t['gid'] === $gid) { $meta = $t; }
        }
        if ($meta === null) {
            throw new ImportException('A aba não existe mais nesta planilha.');
        }
        $created = [];
        if ($missing !== []) {
            $used = 0;
            foreach ($read['rows'] as $r) {
                for ($c = count($r) - 1; $c >= $used; $c--) {
                    if (trim((string) $r[$c]) !== '') { $used = $c + 1; break; }
                }
            }
            $need = $used + count($missing);
            if ($need > $meta['cols']) {
                SheetsClient::batchUpdate($id, [SheetsClient::reqAppendColumns($gid, $need - $meta['cols'])], $deadline);
            }
            $data = [];
            foreach ($missing as $field => $header) {
                $control[$field] = $used;
                $data[] = ['range' => SheetsClient::range((string) $tab['tab_title'], SheetsClient::colLetter($used + 1) . '1'), 'values' => [[$header]]];
                $created[] = $header . ' (coluna ' . SheetsClient::colLetter($used + 1) . ')';
                $used++;
            }
            SheetsClient::batchUpdateValues($id, $data, $deadline);
        }
        $cols = array_values($control);
        sort($cols);
        $requests = [];
        foreach ($cols as $c) {
            $requests[] = SheetsClient::reqHideColumns($gid, $c, $c + 1);
        }
        $protected = (bool) array_filter($meta['protected'], static fn(array $p): bool => $p['description'] === self::PROTECT_LABEL);
        if (!$protected) {
            $contiguous = $cols[count($cols) - 1] - $cols[0] === count($cols) - 1;
            foreach ($contiguous ? [[$cols[0], $cols[count($cols) - 1] + 1]] : array_map(static fn(int $c): array => [$c, $c + 1], $cols) as [$a, $b]) {
                $requests[] = SheetsClient::reqProtectColumns($gid, self::PROTECT_LABEL, [TechAccount::expectedEmail()], $a, $b);
            }
        }
        SheetsClient::batchUpdate($id, $requests, $deadline);
        RowState::saveTabSync((int) $tab['id'], ['control_col' => $control['sys_id'] + 1, 'content_hash' => null]);
        AuditLog::log('SYNC_OUT', 'connected_sheets', (int) $sheet['id'], "Colunas de controle preparadas na aba {$tab['tab_title']} de \"{$sheet['name']}\""
            . ($created === [] ? ' (já existiam; ocultas e protegidas de novo)' : ': ' . implode(', ', $created)));
        return $created === [] ? 'As colunas de controle já existiam; foram ocultadas e protegidas de novo.' : 'Colunas criadas, ocultas e protegidas: ' . implode(', ', $created) . '.';
    }

    // ---- decisões do administrador --------------------------------------------------------------------------------------------

    /** Linha que sumiu: MANTER (o aluno continua no sistema, sem linha na planilha) ou LIXEIRA (exclusão lógica com motivo). */
    public static function decideMissing(int $stateId, string $decision, string $reason, int $actorId): string
    {
        $st = Database::row("SELECT * FROM sheet_sync_state WHERE id = :id AND status = 'PENDING_CONFIRMATION' AND entity = 'students'", ['id' => $stateId])
            ?? throw new ImportException('Este item não está mais aguardando confirmação.');
        $studentId = (int) $st['entity_id'];
        $label = Masker::name((string) Database::value('SELECT full_name FROM students WHERE id = :id', ['id' => $studentId]));
        return Database::transaction(static function () use ($st, $studentId, $decision, $reason, $actorId, $label): string {
            if ($decision === 'LIXEIRA') {
                \App\models\StudentRepository::softDelete($studentId, $reason, $actorId);
                $msg = "{$label}: ficha enviada para a lixeira.";
            } else {
                AuditLog::log('ADMIN', 'students', $studentId, 'Linha removida da planilha: o administrador decidiu manter o aluno no sistema', $reason === '' ? null : ['observacao' => mb_substr($reason, 0, 200)]);
                $msg = "{$label}: mantido no sistema.";
            }
            Database::run("UPDATE sheet_sync_state SET status = 'EXCLUDED', last_synced_at = NOW(3) WHERE id = :id", ['id' => $st['id']]);
            return $msg;
        });
    }

    /** Conflito: SISTEMA (escreve o valor do sistema na planilha) ou PLANILHA (o sistema adota o valor da planilha). */
    public static function resolveConflict(int $conflictId, string $decision, string $note, int $actorId): string
    {
        $c = Database::row("SELECT * FROM sync_conflicts WHERE id = :id AND status = 'PENDING'", ['id' => $conflictId]) ?? throw new ImportException('Este conflito já foi resolvido.');
        $item = $c['outbox_id'] === null ? null : Database::row('SELECT * FROM sheet_outbox WHERE id = :id', ['id' => $c['outbox_id']]);
        $field = (string) $c['field_name'];
        return Database::transaction(static function () use ($c, $item, $field, $decision, $note, $actorId): string {
            if ($decision === 'SISTEMA') {
                if ($item !== null) {
                    $p = SheetOutbox::decode($item);
                    $p['expect'][$field] = (string) Crypto::decrypt($c['sheet_value_enc'], 'sync_conflicts.value');
                    SheetOutbox::store((int) $item['id'], $p, ['status' => 'PENDING', 'next_attempt_at' => null, 'attempts' => 0, 'last_error' => null]);
                }
                $status = 'KEEP_SYSTEM';
                $msg = 'Vale o valor do sistema: ele será escrito na planilha na próxima sincronização.';
            } else {
                if ($item !== null) {
                    SheetOutbox::setStatus((int) $item['id'], 'CANCELLED', 'Conflito resolvido a favor da planilha.');
                }
                // força a releitura da linha: o valor da planilha entra no sistema como alteração externa aceita
                Database::run("UPDATE sheet_sync_state SET row_hash = :h WHERE tab_id = :t AND row_key = :k", ['h' => str_repeat('0', 64), 't' => $c['tab_id'], 'k' => $c['row_key']]);
                RowState::saveTabSync((int) $c['tab_id'], ['content_hash' => null]);
                $status = 'KEEP_SHEET';
                $msg = 'Vale o valor da planilha: o sistema será atualizado na próxima sincronização.';
            }
            Database::run('UPDATE sync_conflicts SET status = :s, resolved_at = NOW(3), resolved_by = :u, resolution_note = :n WHERE id = :id',
                ['s' => $status, 'u' => $actorId, 'n' => $note === '' ? null : mb_substr($note, 0, 500), 'id' => $c['id']]);
            AuditLog::log('SYNC_CONFLITO', (string) $c['entity'], (int) $c['entity_id'], 'Conflito na coluna "' . BdLayout::header($field) . '" resolvido: vale ' . ($decision === 'SISTEMA' ? 'o sistema' : 'a planilha'));
            return $msg;
        });
    }

    // ---- apoio -----------------------------------------------------------------------------------------------------------------------

    private function run(): ImportRun
    {
        return $this->run ??= ImportRun::start('SYNC', true, (int) $this->sheet['id'], $this->year, $this->actorId, null, null, $this->trigger);
    }

    private function closeRun(string $status, int $written = 0): void
    {
        if ($this->run === null) {
            return;
        }
        $this->run->finish(($this->run->counts['achados_erro'] ?? 0) > 0 ? 'PARTIAL' : $status, ['aba' => $this->tab['tab_title'], 'ano_letivo' => $this->year, 'modo' => 'SINCRONIZAÇÃO']);
        Database::run("UPDATE sync_runs SET direction = :d, external_changes = :x, conflicts = :c, rows_written = :w WHERE id = :id",
            ['d' => $written > 0 ? 'BOTH' : 'IN', 'x' => count($this->external), 'c' => $this->conflicts, 'w' => $written, 'id' => $this->run->id]);
    }

    /** Suspende a leitura automática: uma mudança deste tamanho precisa ser conferida por uma pessoa. */
    private function block(string $why): array
    {
        $reason = $why . ' A leitura automática desta aba está suspensa. Confira a planilha e faça uma importação manual (Admin → Importações: Simular e depois Gravar) para retomá-la.';
        RowState::saveTabSync($this->tabId, ['blocked_reason' => mb_substr($reason, 0, 500), 'last_read_at' => date('Y-m-d H:i:s')]);
        SecurityEvents::record('ALTERACAO_EXTERNA_PLANILHA', SecurityEvents::AVISO, "Mudança em massa na planilha \"{$this->sheet['name']}\": {$why}",
            ['planilha' => $this->sheet['name'], 'aba' => $this->tab['tab_title']], 'connected_sheets', (int) $this->sheet['id']);
        return self::result('BLOCKED', $reason, $this->run?->id, count($this->external), 0, $this->conflicts);
    }

    private function fail(string $message, \Throwable $e): array
    {
        try {
            RowState::saveTabSync($this->tabId, ['last_error' => mb_substr($message, 0, 500), 'last_read_at' => date('Y-m-d H:i:s')]);
            if ($this->run !== null) {
                $this->run->finish('ERROR', ['aba' => $this->tab['tab_title'] ?? ''], mb_substr($e->getMessage(), 0, 1000));
            }
        } catch (\Throwable $inner) {
            Logger::exception($inner, 'Falha ao registrar o erro da sincronização');
        }
        return self::result('ERROR', $message, $this->run?->id);
    }

    /** @return array{status:string,message:string,run_id:?int,external:int,missing:int,conflicts:int,written:int,stamped:int} */
    private static function result(string $status, string $message, ?int $runId = null, int $external = 0, int $missing = 0, int $conflicts = 0, int $written = 0, int $stamped = 0): array
    {
        return ['status' => $status, 'message' => $message, 'run_id' => $runId, 'external' => $external, 'missing' => $missing, 'conflicts' => $conflicts, 'written' => $written, 'stamped' => $stamped];
    }
}
