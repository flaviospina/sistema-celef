<?php
// app/controllers/Admin/ImportController.php — Admin → Importações: sorteio da SEEDUC (PDF), aba BD e listas de turmas
declare(strict_types=1);

namespace App\controllers\Admin;

use App\Auth\Rbac;
use App\Database;
use App\Google\GoogleApiException;
use App\Google\GoogleOAuthToken;
use App\Google\TechAccount;
use App\Http\HttpException;
use App\Http\Request;
use App\Import\BdImporter;
use App\Import\ImportException;
use App\Import\LotteryImporter;
use App\Import\LotteryPdfParser;
use App\Import\PdfTextExtractor;
use App\Import\TurmasImporter;
use App\Security\AuditLog;
use App\Security\Crypto;
use App\Security\SecureSession;

final class ImportController extends AdminController
{
    public function __construct(Request $request)
    {
        parent::__construct($request);
        Rbac::require('admin.importacoes');
    }

    public function index(): never
    {
        $sheets = Database::rows("SELECT id, name, school_year, sheet_role FROM connected_sheets WHERE deleted_at IS NULL AND sheet_role <> 'LOGS' ORDER BY school_year DESC, name");
        $runs = Database::rows("SELECT r.id, r.kind, r.mode, r.status, r.started_at, r.finished_at, r.school_year, r.rows_read, r.rows_created, r.rows_updated, r.errors, r.conflicts, r.file_name,
                                       u.email AS user_email, s.name AS sheet_name
                                FROM sync_runs r LEFT JOIN users u ON u.id = r.triggered_by LEFT JOIN connected_sheets s ON s.id = r.connected_sheet_id
                                WHERE r.kind IN ('SORTEIO_PDF','BD','TURMAS') ORDER BY r.id DESC LIMIT 25");
        $this->render('admin/importacoes/index', ['titulo' => 'Importações', 'secaoAdmin' => 'importacoes', 'planilhas' => $sheets, 'execucoes' => $runs,
            'conectada' => GoogleOAuthToken::isConnected(), 'anoAtual' => (int) (Database::value('SELECT school_year FROM school_years WHERE is_current = 1 LIMIT 1') ?? date('Y')),
            'pendentesVinculo' => (int) Database::value("SELECT COUNT(*) FROM enrollments WHERE link_method = 'NOME' AND link_confirmed_at IS NULL AND deleted_at IS NULL"),
            'porAno' => Database::rows("SELECT y.school_year, (SELECT COUNT(*) FROM classes c WHERE c.school_year = y.school_year AND c.deleted_at IS NULL) AS turmas,
                                               SUM(e.status = 'ATIVA') AS ativas, SUM(e.status = 'DESISTENTE') AS desistentes, SUM(e.status = 'REMANEJADA') AS remanejadas, SUM(e.status = 'TRANSFERIDA') AS transferidas
                                        FROM school_years y LEFT JOIN enrollments e ON e.school_year = y.school_year AND e.deleted_at IS NULL
                                        GROUP BY y.school_year HAVING turmas > 0 OR COUNT(e.id) > 0 ORDER BY y.school_year DESC"),
            'semTurma' => (int) Database::value('SELECT COUNT(*) FROM students s WHERE s.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id = s.id AND e.deleted_at IS NULL)'),
            'totais' => ['alunos' => (int) Database::value('SELECT COUNT(*) FROM students WHERE deleted_at IS NULL'),
                         'provisorias' => (int) Database::value('SELECT COUNT(*) FROM students WHERE deleted_at IS NULL AND is_stub = 1'),
                         'turmas' => (int) Database::value('SELECT COUNT(*) FROM classes WHERE deleted_at IS NULL'),
                         'candidatos' => (int) Database::value('SELECT COUNT(*) FROM admission_candidates WHERE deleted_at IS NULL')]]);
    }

    // ---- 1. Sorteio da SEEDUC -----------------------------------------------------------------------------

    /** POST /admin/importacoes/sorteio/analisar — lê o PDF (ou o texto colado) e mostra a conferência; nada é gravado */
    public function lotteryAnalyze(): never
    {
        $parser = new LotteryPdfParser();
        $fileName = null;
        $sha = null;
        try {
            $up = $_FILES['arquivo'] ?? null;
            if (is_array($up) && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
                    throw new ImportException($up['error'] === UPLOAD_ERR_INI_SIZE || $up['error'] === UPLOAD_ERR_FORM_SIZE
                        ? 'O arquivo excede o tamanho máximo de envio do servidor (ajuste upload_max_filesize no MultiPHP INI Editor).' : 'Falha no envio do arquivo. Tente novamente.');
                }
                if ($up['size'] > PdfTextExtractor::MAX_BYTES) {
                    throw new ImportException('Arquivo grande demais (limite de 15 MB).');
                }
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']);
                if ($mime !== 'application/pdf') {
                    throw new ImportException('O arquivo enviado não é um PDF (tipo detectado: ' . $mime . ').');
                }
                $bytes = (string) file_get_contents($up['tmp_name']);
                $fileName = basename((string) $up['name']);
                $sha = hash('sha256', $bytes);
                $parsed = $parser->parsePdf($bytes);
            } else {
                $text = (string) ($_POST['texto'] ?? '');
                if (trim($text) === '') {
                    throw new ImportException('Envie o PDF do sorteio ou cole o texto da lista.');
                }
                if (strlen($text) > 2_000_000) {
                    throw new ImportException('Texto grande demais.');
                }
                $parsed = $parser->parseText($text, $this->request->input('idioma') ?: null);
                $fileName = 'texto colado';
                $sha = hash('sha256', $text);
            }
        } catch (ImportException $e) {
            SecureSession::flash('danger', $e->getMessage());
            $this->redirect('/admin/importacoes');
        }
        // a leitura fica cifrada em storage/tmp até a confirmação (contém nomes de candidatos); conferências abandonadas há mais de 1 h são apagadas
        foreach (glob(STORAGE_PATH . '/tmp/sorteio-*.bin') ?: [] as $old) {
            if ((int) @filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $token = bin2hex(random_bytes(16));
        $payload = json_encode(['parsed' => $parsed, 'file' => $fileName, 'sha' => $sha, 'user' => (int) $this->user['id'], 'at' => time()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents(STORAGE_PATH . "/tmp/sorteio-{$token}.bin", (string) Crypto::encrypt($payload, 'tmp.sorteio'), LOCK_EX);
        @chmod(STORAGE_PATH . "/tmp/sorteio-{$token}.bin", 0600);
        AuditLog::log('ADMIN', 'admission_candidates', null, 'Analisou arquivo do sorteio da SEEDUC (' . count($parsed['candidatos']) . ' candidatos lidos; nada gravado)');
        $this->redirect('/admin/importacoes/sorteio/' . $token);
    }

    /** GET /admin/importacoes/sorteio/{token} — conferência antes de gravar */
    public function lotteryPreview(string $token): never
    {
        $data = $this->loadLottery($token);
        $year = (int) (Database::value('SELECT MAX(school_year) FROM school_years') ?? date('Y'));
        $this->render('admin/importacoes/sorteio-previa', ['titulo' => 'Conferência do sorteio', 'secaoAdmin' => 'importacoes', 'token' => $token, 'dados' => $data['parsed'],
            'arquivo' => $data['file'], 'anoSugerido' => $year,
            'jaImportado' => Database::value("SELECT started_at FROM sync_runs WHERE kind = 'SORTEIO_PDF' AND file_sha256 = :h AND status = 'OK' ORDER BY id DESC LIMIT 1", ['h' => $data['sha']])]);
    }

    /** POST /admin/importacoes/sorteio/{token}/gravar */
    public function lotterySave(string $token): never
    {
        $data = $this->loadLottery($token);
        $year = $this->request->int('school_year');
        if ($year === null || $year < 2020 || $year > 2100) {
            SecureSession::flash('danger', 'Informe o ano letivo a que o sorteio se refere.');
            $this->redirect('/admin/importacoes/sorteio/' . $token);
        }
        $res = (new LotteryImporter())->save($data['parsed'], $year, $this->request->input('incluir_sem_classificacao') === '1', (int) $this->user['id'], $data['file'], $data['sha']);
        @unlink(STORAGE_PATH . "/tmp/sorteio-{$token}.bin");
        $this->adminAction("importou o sorteio da SEEDUC para {$year}", 'sync_runs', $res['run_id']);
        SecureSession::flash('success', 'Sorteio importado. Confira o resultado abaixo.');
        $this->redirect('/admin/importacoes/execucoes/' . $res['run_id']);
    }

    /** @return array{parsed:array<string,mixed>,file:?string,sha:?string} */
    private function loadLottery(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw HttpException::notFound();
        }
        $file = STORAGE_PATH . "/tmp/sorteio-{$token}.bin";
        if (!is_file($file)) {
            throw HttpException::notFound('Esta conferência expirou ou já foi gravada. Envie o arquivo de novo.');
        }
        $data = json_decode((string) Crypto::decrypt((string) file_get_contents($file), 'tmp.sorteio'), true);
        if (!is_array($data) || (int) $data['user'] !== (int) $this->user['id'] || $data['at'] < time() - 3600) {
            @unlink($file);
            throw HttpException::notFound('Esta conferência expirou. Envie o arquivo de novo.');
        }
        return $data;
    }

    // ---- 2. Aba BD e 3. Turmas ------------------------------------------------------------------------------

    /** POST /admin/importacoes/bd — inicia (simulação ou gravação) */
    public function bdStart(): never
    {
        $sheet = $this->sheet((int) $this->request->int('sheet_id'));
        $tab = trim((string) $this->request->input('tab', 'BD')) ?: 'BD';
        $year = $this->request->int('school_year');
        $write = $this->request->input('modo') === 'gravar';
        if ($year === null || $year < 2020 || $year > 2100) {
            SecureSession::flash('danger', 'Informe o ano letivo das turmas que estão na BD.');
            $this->redirect('/admin/importacoes');
        }
        if ($write && $this->request->input('confirmo') !== '1') {
            SecureSession::flash('danger', 'Para gravar, marque a caixa confirmando que a simulação foi conferida.');
            $this->redirect('/admin/importacoes');
        }
        $this->runBd($sheet, $tab, $year, $write, null);
    }

    /** POST /admin/importacoes/execucoes/{id}/continuar — próxima parte de uma importação da BD */
    public function bdContinue(string $id): never
    {
        $run = Database::row("SELECT * FROM sync_runs WHERE id = :id AND kind = 'BD' AND status = 'RUNNING'", ['id' => (int) $id]) ?? throw HttpException::notFound();
        $cursor = json_decode((string) $run['cursor_json'], true) ?: [];
        $this->runBd($this->sheet((int) $run['connected_sheet_id']), (string) ($cursor['tab'] ?? 'BD'), (int) $run['school_year'], $run['mode'] === 'WRITE', (int) $run['id']);
    }

    /** @param array<string,mixed> $sheet */
    private function runBd(array $sheet, string $tab, int $year, bool $write, ?int $resumeId): never
    {
        try {
            $res = (new BdImporter())->run($sheet, $tab, $year, $write, (int) $this->user['id'], $this->deadline(22), $resumeId);
        } catch (ImportException $e) {
            SecureSession::flash('danger', $e->getMessage());
            $this->redirect($resumeId === null ? '/admin/importacoes' : '/admin/importacoes/execucoes/' . $resumeId);
        } catch (GoogleApiException $e) {
            SecureSession::flash('danger', $e->friendly(GoogleOAuthToken::accountEmail() ?? TechAccount::expectedEmail()));
            $this->redirect($resumeId === null ? '/admin/importacoes' : '/admin/importacoes/execucoes/' . $resumeId);
        }
        if ($res['done']) {
            $this->adminAction(($write ? 'gravou a importação' : 'simulou a importação') . " da aba {$tab} de \"{$sheet['name']}\" ({$year})", 'sync_runs', $res['run_id']);
        }
        $this->redirect('/admin/importacoes/execucoes/' . $res['run_id']);
    }

    /** POST /admin/importacoes/turmas */
    public function turmas(): never
    {
        $sheet = $this->sheet((int) $this->request->int('sheet_id'));
        $write = $this->request->input('modo') === 'gravar';
        if ($write && $this->request->input('confirmo') !== '1') {
            SecureSession::flash('danger', 'Para gravar, marque a caixa confirmando que a simulação foi conferida.');
            $this->redirect('/admin/importacoes');
        }
        try {
            $res = (new TurmasImporter())->run($sheet, $write, (int) $this->user['id'], $this->deadline(45));
        } catch (ImportException $e) {
            SecureSession::flash('danger', $e->getMessage());
            $this->redirect('/admin/importacoes');
        } catch (GoogleApiException $e) {
            SecureSession::flash('danger', $e->friendly(GoogleOAuthToken::accountEmail() ?? TechAccount::expectedEmail()));
            $this->redirect('/admin/importacoes');
        }
        $this->adminAction(($write ? 'gravou a importação' : 'simulou a importação') . " das turmas de \"{$sheet['name']}\"", 'sync_runs', $res['run_id']);
        $this->redirect('/admin/importacoes/execucoes/' . $res['run_id']);
    }

    // ---- execuções e vínculos -------------------------------------------------------------------------------

    /** GET /admin/importacoes/execucoes/{id} */
    public function run(string $id): never
    {
        $run = Database::row("SELECT r.*, u.email AS user_email, s.name AS sheet_name FROM sync_runs r LEFT JOIN users u ON u.id = r.triggered_by
                              LEFT JOIN connected_sheets s ON s.id = r.connected_sheet_id WHERE r.id = :id AND r.kind IN ('SORTEIO_PDF','BD','TURMAS')", ['id' => (int) $id]) ?? throw HttpException::notFound();
        $sev = $this->request->query('gravidade', '');
        $code = $this->request->query('codigo', '');
        $where = 'sync_run_id = :r';
        $params = ['r' => (int) $run['id']];
        if (in_array($sev, ['INFO', 'AVISO', 'ERRO'], true)) { $where .= ' AND severity = :s'; $params['s'] = $sev; }
        if ($code !== '' && preg_match('/^[A-Z_]{3,30}$/', (string) $code)) { $where .= ' AND code = :c'; $params['c'] = $code; }
        $page = max(1, (int) ($this->request->query('pagina', '1') ?? 1));
        $per = 50;
        $this->render('admin/importacoes/execucao', ['titulo' => 'Execução #' . $run['id'], 'secaoAdmin' => 'importacoes', 'exec' => $run,
            'cursor' => json_decode((string) ($run['cursor_json'] ?? ''), true) ?: null, 'resumo' => json_decode((string) ($run['summary_json'] ?? ''), true) ?: [],
            'porCodigo' => Database::rows('SELECT severity, code, COUNT(*) AS n FROM sync_findings WHERE sync_run_id = :r GROUP BY severity, code ORDER BY FIELD(severity, \'ERRO\', \'AVISO\', \'INFO\'), n DESC', ['r' => (int) $run['id']]),
            'catalogo' => \App\Import\FindingCatalog::CODES,
            'achados' => Database::rows("SELECT severity, code, message, `row_number` FROM sync_findings WHERE {$where} ORDER BY id LIMIT {$per} OFFSET " . (($page - 1) * $per), $params),
            'totalAchados' => (int) Database::value("SELECT COUNT(*) FROM sync_findings WHERE {$where}", $params), 'pagina' => $page, 'porPagina' => $per, 'filtro' => ['gravidade' => $sev, 'codigo' => $code]]);
    }

    /**
     * GET /admin/importacoes/execucoes/{id}/exportar — CSV com a lista de inconsistências para a secretaria corrigir na planilha.
     * Mesmo conteúdo da tela (nome abreviado, CPF mascarado), respeitando o filtro por tipo. Separador ";" e BOM para o Excel.
     */
    public function runCsv(string $id): never
    {
        $run = Database::row("SELECT id, kind, mode FROM sync_runs WHERE id = :id AND kind IN ('SORTEIO_PDF','BD','TURMAS')", ['id' => (int) $id]) ?? throw HttpException::notFound();
        $code = (string) $this->request->query('codigo', '');
        $where = 'sync_run_id = :r';
        $params = ['r' => (int) $run['id']];
        if ($code !== '' && preg_match('/^[A-Z_]{3,30}$/', $code)) { $where .= ' AND code = :c'; $params['c'] = $code; } else { $code = ''; }
        $rows = Database::rows("SELECT severity, code, message, `row_number`, row_key FROM sync_findings WHERE {$where} ORDER BY `row_number` IS NULL, `row_number`, id LIMIT 20000", $params);
        AuditLog::log('EXPORTAR', 'sync_runs', (int) $run['id'], 'Baixou a lista de inconsistências da importação #' . $run['id'] . ($code !== '' ? " (tipo {$code})" : '') . ': ' . count($rows) . ' registro(s), nomes abreviados');

        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        $put = static function (array $cells) use ($out): void {
            // planilhas executam o que começa com = + - @: neutraliza antes de escrever
            fputcsv($out, array_map(static fn($c) => (string) \App\Google\SheetsClient::sanitizeCell((string) ($c ?? '')), $cells), ';', '"', '');
        };
        $put(['Linha da planilha', 'Aluno (abreviado)', 'Gravidade', 'Tipo', 'O que é', 'Descrição', 'O que fazer']);
        foreach ($rows as $r) {
            [$nome, , $acao] = \App\Import\FindingCatalog::describe((string) $r['code']);
            $desc = preg_replace('/^Linha \d+ \([^)]*\): /u', '', (string) $r['message']) ?? (string) $r['message'];
            $put([$r['row_number'], $r['row_key'], $r['severity'], $r['code'], $nome, $desc, $acao]);
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="importacao-' . (int) $run['id'] . '-inconsistencias' . ($code !== '' ? '-' . strtolower($code) : '') . '.csv"');
        header('Cache-Control: no-store');
        echo $csv;
        exit;
    }

    /** GET /admin/importacoes/vinculos — matrículas ligadas à ficha só pelo nome, aguardando confirmação */
    public function links(): never
    {
        $page = max(1, (int) ($this->request->query('pagina', '1') ?? 1));
        $per = 100;
        $rows = Database::rows("SELECT e.id, e.school_year, e.roll_number, c.code AS class_code, s.id AS student_id, s.full_name, s.is_stub, s.birth_year, s.cpf_enc, s.origin_school
                                FROM enrollments e JOIN students s ON s.id = e.student_id JOIN classes c ON c.id = e.class_id
                                WHERE e.link_method = 'NOME' AND e.link_confirmed_at IS NULL AND e.deleted_at IS NULL
                                ORDER BY s.is_stub DESC, c.school_year DESC, c.grade, c.letter, e.roll_number LIMIT {$per} OFFSET " . (($page - 1) * $per));
        foreach ($rows as &$r) {
            $r['cpf_masked'] = $r['cpf_enc'] === null ? null : \App\Security\Masker::cpf(Crypto::decrypt($r['cpf_enc'], 'students.cpf'));
            unset($r['cpf_enc']);
        }
        unset($r);
        $this->render('admin/importacoes/vinculos', ['titulo' => 'Vínculos por nome', 'secaoAdmin' => 'importacoes', 'linhas' => $rows, 'pagina' => $page, 'porPagina' => $per,
            'total' => (int) Database::value("SELECT COUNT(*) FROM enrollments WHERE link_method = 'NOME' AND link_confirmed_at IS NULL AND deleted_at IS NULL"),
            'provisorias' => (int) Database::value("SELECT COUNT(*) FROM enrollments e JOIN students s ON s.id = e.student_id WHERE e.link_method = 'NOME' AND e.link_confirmed_at IS NULL AND e.deleted_at IS NULL AND s.is_stub = 1")]);
    }

    /** POST /admin/importacoes/vinculos/confirmar — ids[] marcados, ou todos os que têm ficha completa */
    public function confirmLinks(): never
    {
        $ids = $_POST['ids'] ?? [];
        $ids = is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, static fn($v) => is_string($v) && ctype_digit($v))))) : [];
        $all = $this->request->input('todos') === '1';
        if (!$all && $ids === []) {
            SecureSession::flash('warning', 'Marque ao menos um vínculo ou use "Confirmar todos com ficha completa".');
            $this->redirect('/admin/importacoes/vinculos');
        }
        $sql = "UPDATE enrollments e JOIN students s ON s.id = e.student_id SET e.link_confirmed_at = NOW(3), e.link_confirmed_by = :u, e.updated_by = :u2
                WHERE e.link_method = 'NOME' AND e.link_confirmed_at IS NULL AND e.deleted_at IS NULL AND s.is_stub = 0";
        if (!$all) {
            $sql .= ' AND e.id IN (' . implode(',', $ids) . ')';
        }
        $n = Database::run($sql, ['u' => (int) $this->user['id'], 'u2' => (int) $this->user['id']])->rowCount();
        $this->adminAction("confirmou {$n} vínculo(s) de aluno por nome", 'enrollments', null, ['quantidade' => $n, 'todos' => $all]);
        SecureSession::flash('success', "{$n} vínculo(s) confirmado(s)." . ($n === 0 ? ' Fichas provisórias só podem ser confirmadas depois de completadas pela importação da BD.' : ''));
        $this->redirect('/admin/importacoes/vinculos');
    }

    /**
     * Prazo de trabalho desta requisição. Hospedagem compartilhada costuma limitar a 30 s e nem sempre deixa aumentar:
     * o importador para sozinho antes do limite (e continua na chamada seguinte) em vez de ser interrompido no meio.
     */
    private function deadline(int $wanted): int
    {
        @set_time_limit(120);
        $max = (int) ini_get('max_execution_time');
        return time() + ($max > 0 ? max(8, min($wanted, $max - 6)) : $wanted);
    }

    /** @return array<string,mixed> */
    private function sheet(int $id): array
    {
        return Database::row("SELECT * FROM connected_sheets WHERE id = :id AND deleted_at IS NULL AND sheet_role <> 'LOGS'", ['id' => $id])
            ?? throw new HttpException(422, 'Planilha não encontrada', 'Cadastre a planilha em Admin → Planilhas conectadas e teste a conexão antes de importar.');
    }
}
