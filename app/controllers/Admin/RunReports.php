<?php
// app/controllers/Admin/RunReports.php — relatório de uma execução (importação ou sincronização) e o CSV das inconsistências
declare(strict_types=1);

namespace App\controllers\Admin;

use App\Database;
use App\Google\SheetsClient;
use App\Http\HttpException;
use App\Import\FindingCatalog;
use App\Security\AuditLog;

/** Usado por Importações e por Sincronização: a tela e o arquivo são os mesmos, muda só de onde se chega. */
trait RunReports
{
    /** @param list<string> $kinds tipos de execução que esta seção pode mostrar */
    protected function showRun(int $id, array $kinds, string $section, string $basePath, string $backPath): never
    {
        $in = "'" . implode("','", array_map(static fn(string $k): string => preg_replace('/[^A-Z_]/', '', $k) ?? '', $kinds)) . "'";
        $run = Database::row("SELECT r.*, u.email AS user_email, s.name AS sheet_name FROM sync_runs r LEFT JOIN users u ON u.id = r.triggered_by
                              LEFT JOIN connected_sheets s ON s.id = r.connected_sheet_id WHERE r.id = :id AND r.kind IN ({$in})", ['id' => $id]) ?? throw HttpException::notFound();
        $sev = $this->request->query('gravidade', '');
        $code = $this->request->query('codigo', '');
        $where = 'sync_run_id = :r';
        $params = ['r' => (int) $run['id']];
        if (in_array($sev, ['INFO', 'AVISO', 'ERRO'], true)) { $where .= ' AND severity = :s'; $params['s'] = $sev; }
        if ($code !== '' && preg_match('/^[A-Z_]{3,30}$/', (string) $code)) { $where .= ' AND code = :c'; $params['c'] = $code; }
        $page = max(1, (int) ($this->request->query('pagina', '1') ?? 1));
        $per = 50;
        $this->render('admin/importacoes/execucao', ['titulo' => 'Execução #' . $run['id'], 'secaoAdmin' => $section, 'exec' => $run, 'rotaExec' => $basePath, 'rotaVoltar' => $backPath,
            'cursor' => json_decode((string) ($run['cursor_json'] ?? ''), true) ?: null, 'resumo' => json_decode((string) ($run['summary_json'] ?? ''), true) ?: [],
            'porCodigo' => Database::rows('SELECT severity, code, COUNT(*) AS n FROM sync_findings WHERE sync_run_id = :r GROUP BY severity, code ORDER BY FIELD(severity, \'ERRO\', \'AVISO\', \'INFO\'), n DESC', ['r' => (int) $run['id']]),
            'catalogo' => FindingCatalog::CODES,
            'achados' => Database::rows("SELECT severity, code, message, `row_number` FROM sync_findings WHERE {$where} ORDER BY id LIMIT {$per} OFFSET " . (($page - 1) * $per), $params),
            'totalAchados' => (int) Database::value("SELECT COUNT(*) FROM sync_findings WHERE {$where}", $params), 'pagina' => $page, 'porPagina' => $per, 'filtro' => ['gravidade' => $sev, 'codigo' => $code]]);
    }

    /**
     * CSV com a lista de inconsistências para a secretaria corrigir na planilha. Mesmo conteúdo da tela (nome abreviado,
     * nenhum documento), respeitando o filtro por tipo. Separador ";" e BOM para o Excel.
     * @param list<string> $kinds
     */
    protected function exportRun(int $id, array $kinds): never
    {
        $in = "'" . implode("','", array_map(static fn(string $k): string => preg_replace('/[^A-Z_]/', '', $k) ?? '', $kinds)) . "'";
        $run = Database::row("SELECT id, kind, mode FROM sync_runs WHERE id = :id AND kind IN ({$in})", ['id' => $id]) ?? throw HttpException::notFound();
        $code = (string) $this->request->query('codigo', '');
        $where = 'sync_run_id = :r';
        $params = ['r' => (int) $run['id']];
        if ($code !== '' && preg_match('/^[A-Z_]{3,30}$/', $code)) { $where .= ' AND code = :c'; $params['c'] = $code; } else { $code = ''; }
        $rows = Database::rows("SELECT severity, code, message, `row_number`, row_key FROM sync_findings WHERE {$where} ORDER BY `row_number` IS NULL, `row_number`, id LIMIT 20000", $params);
        AuditLog::log('EXPORTAR', 'sync_runs', (int) $run['id'], 'Baixou a lista de inconsistências da ' . ($run['kind'] === 'SYNC' ? 'sincronização' : 'importação') . ' #' . $run['id']
            . ($code !== '' ? " (tipo {$code})" : '') . ': ' . count($rows) . ' registro(s), nomes abreviados');

        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        $put = static function (array $cells) use ($out): void {
            // planilhas executam o que começa com = + - @: neutraliza antes de escrever
            fputcsv($out, array_map(static fn($c) => (string) SheetsClient::sanitizeCell((string) ($c ?? '')), $cells), ';', '"', '');
        };
        $put(['Linha da planilha', 'Aluno (abreviado)', 'Gravidade', 'Tipo', 'O que é', 'Descrição', 'O que fazer']);
        foreach ($rows as $r) {
            [$nome, , $acao] = FindingCatalog::describe((string) $r['code']);
            $desc = preg_replace('/^Linha \d+ \([^)]*\): /u', '', (string) $r['message']) ?? (string) $r['message'];
            $put([$r['row_number'], $r['row_key'], $r['severity'], $r['code'], $nome, $desc, $acao]);
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . ($run['kind'] === 'SYNC' ? 'sincronizacao' : 'importacao') . '-' . (int) $run['id'] . '-inconsistencias' . ($code !== '' ? '-' . strtolower($code) : '') . '.csv"');
        header('Cache-Control: no-store');
        echo $csv;
        exit;
    }
}
