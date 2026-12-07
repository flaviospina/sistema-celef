<?php
// app/Sync/RowState.php — último estado conhecido de cada linha da aba BD (sheet_sync_state) e da leitura da aba (sheet_tab_sync)
declare(strict_types=1);

namespace App\Sync;

use App\Database;
use App\Google\SheetsClient;
use App\Import\BdLayout;
use App\Import\FieldParser;
use App\Security\Crypto;

/**
 * Para cada aluno acompanhado numa aba guardamos: em que linha estava, a impressão digital da linha e uma cópia cifrada
 * dos valores (o "retrato"). Com o retrato o sistema sabe dizer QUAL coluna mudou e de quanto para quanto, e distingue
 * a alteração feita na planilha da que ele próprio escreveu.
 */
final class RowState
{
    private const CTX = 'sheet_sync_state.row_snapshot';

    /** @param list<string> $row  @param array<string,int> $map  @return array<string,string> campo → valor limpo (só os preenchidos) */
    public static function snapshot(array $row, array $map): array
    {
        $out = [];
        foreach (BdLayout::FIELDS as $field => $_) {
            if (!isset($map[$field])) { continue; }
            $v = FieldParser::clean($row[$map[$field]] ?? null);
            if ($v !== null) { $out[$field] = $v; }
        }
        return $out;
    }

    /** Impressão digital dos dados da linha (as colunas de controle do sistema ficam de fora). @param array<string,string> $snapshot */
    public static function hash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array<string,string> */
    public static function decode(?string $enc): array
    {
        if ($enc === null || $enc === '') {
            return [];
        }
        $d = json_decode((string) Crypto::decrypt($enc, self::CTX), true);
        return is_array($d) ? $d : [];
    }

    /** Aba da planilha onde está a BD; cria o registro na primeira gravação. @param array<string,mixed> $sheet */
    public static function ensureTab(array $sheet, string $title, ?int $actorId, ?int $deadline = null): int
    {
        $row = Database::row("SELECT id FROM connected_sheet_tabs WHERE connected_sheet_id = :s AND tab_title = :t AND tab_kind = 'ALUNOS' AND deleted_at IS NULL", ['s' => $sheet['id'], 't' => $title]);
        if ($row !== null) {
            return (int) $row['id'];
        }
        $gid = null;
        foreach (SheetsClient::metadata((string) $sheet['spreadsheet_id'], $deadline)['tabs'] as $t) {
            if ($t['title'] === $title) { $gid = (int) $t['gid']; }
        }
        if ($gid === null) {
            throw new \RuntimeException("A aba \"{$title}\" não existe mais nesta planilha.");
        }
        $same = Database::row('SELECT id FROM connected_sheet_tabs WHERE connected_sheet_id = :s AND sheet_gid = :g', ['s' => $sheet['id'], 'g' => $gid]);
        if ($same !== null) {
            return (int) $same['id'];    // a aba foi renomeada na planilha: é a mesma (o gid não muda)
        }
        return Database::insert('connected_sheet_tabs', ['connected_sheet_id' => $sheet['id'], 'tab_title' => mb_substr($title, 0, 100), 'sheet_gid' => $gid, 'tab_kind' => 'ALUNOS',
            'key_field' => 'id', 'header_row' => 1, 'first_data_row' => 2, 'created_by' => $actorId]);
    }

    /** @return array<int,array<string,mixed>> estados da aba, por id do aluno */
    public static function loadByStudent(int $tabId): array
    {
        $out = [];
        foreach (Database::rows("SELECT id, entity_id, `row_number`, row_hash, status FROM sheet_sync_state WHERE tab_id = :t AND entity = 'students'", ['t' => $tabId]) as $s) {
            $out[(int) $s['entity_id']] = $s;
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function forStudent(int $tabId, int $studentId): ?array
    {
        return Database::row('SELECT * FROM sheet_sync_state WHERE tab_id = :t AND row_key = :k', ['t' => $tabId, 'k' => 'S' . $studentId]);
    }

    /**
     * Grava o estado da linha do aluno (cria ou atualiza) e marca como vista agora.
     * @param array<string,string> $snapshot
     */
    public static function save(int $tabId, int $studentId, int $rowNumber, array $snapshot, ?string $hash = null): void
    {
        $p = ['t' => $tabId, 'k' => 'S' . $studentId, 'n' => $rowNumber, 'e' => $studentId, 'h' => $hash ?? self::hash($snapshot),
              's' => Crypto::encrypt(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), self::CTX), 'v' => Crypto::currentVersion()];
        Database::run("INSERT INTO sheet_sync_state (tab_id, row_key, `row_number`, entity, entity_id, row_hash, row_snapshot_enc, key_version, status, last_seen_at, last_synced_at)
                       VALUES (:t, :k, :n, 'students', :e, :h, :s, :v, 'OK', NOW(3), NOW(3))
                       ON DUPLICATE KEY UPDATE `row_number` = VALUES(`row_number`), row_hash = VALUES(row_hash), row_snapshot_enc = VALUES(row_snapshot_enc), key_version = VALUES(key_version),
                                               status = 'OK', missing_since = NULL, last_seen_at = NOW(3), last_synced_at = NOW(3)", $p);
    }

    /** Linhas que continuam iguais: só registra que foram vistas (e a nova posição, se a planilha foi reordenada). @param array<int,int> $rowByStateId */
    public static function touch(array $rowByStateId): void
    {
        foreach (array_chunk(array_keys($rowByStateId), 300) as $chunk) {
            Database::run('UPDATE sheet_sync_state SET last_seen_at = NOW(3) WHERE id IN (' . implode(',', array_map('intval', $chunk)) . ')');
        }
    }

    /**
     * Fecha uma leitura COMPLETA da aba: quem estava acompanhado e não foi visto desde $since vai para "aguardando confirmação".
     * @return list<array{state_id:int,student_id:int,row_number:int}>
     */
    public static function markMissing(int $tabId, string $since): array
    {
        $gone = Database::rows("SELECT id AS state_id, entity_id AS student_id, `row_number` FROM sheet_sync_state
                                WHERE tab_id = :t AND entity = 'students' AND status = 'OK' AND last_seen_at < :s", ['t' => $tabId, 's' => $since]);
        foreach (array_chunk(array_column($gone, 'state_id'), 300) as $chunk) {
            Database::run("UPDATE sheet_sync_state SET status = 'PENDING_CONFIRMATION', missing_since = NOW(3) WHERE id IN (" . implode(',', array_map('intval', $chunk)) . ')');
        }
        return array_map(static fn(array $g): array => ['state_id' => (int) $g['state_id'], 'student_id' => (int) $g['student_id'], 'row_number' => (int) $g['row_number']], $gone);
    }

    /** Impressão digital da aba inteira: se não mudou desde a última leitura, não há nada a fazer. @param list<list<string>> $rows @param array<string,int> $map */
    public static function contentHash(array $rows, array $map): string
    {
        $ctx = hash_init('sha256');
        foreach ($rows as $i => $r) {
            if ($i === 0) { continue; }
            $snap = self::snapshot($r, $map);
            if ($snap !== []) {
                hash_update($ctx, json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            }
        }
        return hash_final($ctx);
    }

    /**
     * Linhas com nome que não têm ficha acompanhada (repetidas de outro aluno da aba, ou que deram erro): devolve as
     * impressões digitais, em JSON, para a leitura contínua não reavaliá-las a cada ciclo enquanto não mudarem.
     * @param list<list<string>> $rows @param array<string,int> $map
     */
    public static function untracked(int $tabId, array $rows, array $map): ?string
    {
        $known = array_flip(array_column(Database::rows("SELECT row_hash FROM sheet_sync_state WHERE tab_id = :t AND entity = 'students' AND status = 'OK'", ['t' => $tabId]), 'row_hash'));
        $out = [];
        foreach ($rows as $i => $r) {
            if ($i === 0) { continue; }
            $snap = self::snapshot($r, $map);
            if (isset($snap['full_name']) && !isset($known[$h = self::hash($snap)])) { $out[$h] = true; }
        }
        return $out === [] ? null : (string) json_encode(array_keys($out));
    }

    /** @param array<string,mixed> $sync linha de sheet_tab_sync @return array<string,bool> */
    public static function skipped(array $sync): array
    {
        $list = json_decode((string) ($sync['skipped_hashes'] ?? ''), true);
        return is_array($list) ? array_fill_keys(array_map('strval', $list), true) : [];
    }

    /** @return array<string,mixed> */
    public static function tabSync(int $tabId): array
    {
        return Database::row('SELECT * FROM sheet_tab_sync WHERE tab_id = :t', ['t' => $tabId])
            ?? ['tab_id' => $tabId, 'content_hash' => null, 'last_read_at' => null, 'last_change_at' => null, 'control_col' => null, 'last_error' => null, 'blocked_reason' => null, 'skipped_hashes' => null];
    }

    /** @param array<string,mixed> $data */
    public static function saveTabSync(int $tabId, array $data): void
    {
        if (Database::value('SELECT 1 FROM sheet_tab_sync WHERE tab_id = :t', ['t' => $tabId]) === null) {
            Database::insert('sheet_tab_sync', ['tab_id' => $tabId] + $data);
            return;
        }
        if ($data === []) {
            return;
        }
        $set = implode(', ', array_map(static fn(string $k): string => "`{$k}` = :{$k}", array_keys($data)));
        Database::run("UPDATE sheet_tab_sync SET {$set} WHERE tab_id = :tab_id", $data + ['tab_id' => $tabId]);
    }
}
