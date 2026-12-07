<?php
// app/Import/ImportRun.php — registro de uma execução de importação (sync_runs) e das inconsistências encontradas (sync_findings)
declare(strict_types=1);

namespace App\Import;

use App\Database;

final class ImportRun
{
    public const INFO = 'INFO';
    public const AVISO = 'AVISO';
    public const ERRO = 'ERRO';

    /** @var list<array<string,mixed>> */
    private array $buffer = [];
    /** @var array<string,int> */
    public array $counts = [];

    private function __construct(public readonly int $id, public readonly bool $write)
    {
    }

    public static function start(string $kind, bool $write, ?int $connectedSheetId, ?int $year, ?int $actorId, ?string $fileName = null, ?string $fileSha256 = null, string $trigger = 'MANUAL'): self
    {
        $id = Database::insert('sync_runs', [
            'trigger_type' => $trigger, 'triggered_by' => $actorId, 'connected_sheet_id' => $connectedSheetId, 'mode' => $write ? 'WRITE' : 'DRY_RUN',
            'direction' => 'IN', 'status' => 'RUNNING', 'kind' => $kind, 'school_year' => $year, 'file_name' => $fileName === null ? null : mb_substr($fileName, 0, 200), 'file_sha256' => $fileSha256,
        ]);
        return new self($id, $write);
    }

    /** Retoma uma execução em andamento (importação em partes). */
    public static function resume(int $id): self
    {
        $row = Database::row('SELECT id, mode, cursor_json FROM sync_runs WHERE id = :id', ['id' => $id]) ?? throw new ImportException('Execução não encontrada.');
        $run = new self((int) $row['id'], $row['mode'] === 'WRITE');
        $cursor = json_decode((string) ($row['cursor_json'] ?? ''), true);
        $run->counts = is_array($cursor['counts'] ?? null) ? $cursor['counts'] : [];
        return $run;
    }

    public function count(string $key, int $n = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $n;
    }

    /**
     * Anota uma inconsistência. $detail nunca deve trazer dado sensível em claro (use máscara).
     * @param array<string,mixed> $detail
     */
    public function finding(string $severity, string $code, string $message, ?int $tabId = null, ?int $rowNumber = null, ?string $rowKey = null, array $detail = []): void
    {
        $this->buffer[] = ['sync_run_id' => $this->id, 'tab_id' => $tabId, 'row_number' => $rowNumber, 'row_key' => $rowKey === null ? null : mb_substr($rowKey, 0, 190),
            'severity' => $severity, 'code' => mb_substr($code, 0, 30), 'message' => mb_substr($message, 0, 500),
            'detail_json' => $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        $this->count('achados_' . mb_strtolower($severity));
        if (count($this->buffer) >= 200) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        foreach ($this->buffer as $f) {
            Database::insert('sync_findings', $f);
        }
        $this->buffer = [];
    }

    /** Salva o ponto de retomada e mantém a execução em andamento. @param array<string,mixed> $cursor */
    public function pause(array $cursor): void
    {
        $this->flush();
        Database::run('UPDATE sync_runs SET cursor_json = :c WHERE id = :id', ['c' => json_encode($cursor + ['counts' => $this->counts], JSON_UNESCAPED_UNICODE), 'id' => $this->id]);
    }

    /** @param array<string,mixed> $summary */
    public function finish(string $status = 'OK', array $summary = [], ?string $log = null): void
    {
        $this->flush();
        $c = $this->counts;
        Database::run('UPDATE sync_runs SET finished_at = NOW(3), status = :s, rows_read = :r, rows_created = :c, rows_updated = :u, conflicts = :k, errors = :e,
                       cursor_json = NULL, summary_json = :j, log_excerpt = :l WHERE id = :id', [
            's' => $status, 'r' => $c['lidas'] ?? 0, 'c' => $c['criadas'] ?? 0, 'u' => $c['atualizadas'] ?? 0, 'k' => $c['achados_aviso'] ?? 0, 'e' => $c['achados_erro'] ?? 0,
            'j' => json_encode($summary + ['contagens' => $c], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'l' => $log === null ? null : mb_substr($log, 0, 4000), 'id' => $this->id,
        ]);
    }
}
