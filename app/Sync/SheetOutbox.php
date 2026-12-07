<?php
// app/Sync/SheetOutbox.php — fila Sistema → Planilha (sheet_outbox): alterações feitas no sistema que precisam chegar à aba BD
declare(strict_types=1);

namespace App\Sync;

use App\Database;
use App\Security\Crypto;

/**
 * Cada item diz: "na linha deste aluno, estas colunas devem passar a ter estes valores". Os valores ficam cifrados
 * (podem ser telefone, endereço, documento). Enquanto o item não é escrito, a leitura da planilha respeita o valor do
 * sistema nesses campos; se a planilha também mudou o mesmo campo, vira conflito e ninguém é sobrescrito.
 *
 * Quem produz itens: os módulos de edição (Fase 6 em diante) chamam studentChanged() depois de gravar a alteração.
 */
final class SheetOutbox
{
    private const CTX = 'sheet_outbox.payload';
    public const MAX_ATTEMPTS = 6;

    /**
     * Enfileira a alteração de campos de um aluno para todas as abas BD em que ele é acompanhado.
     * @param array<string,?string> $fields  campo da BD (ver BdLayout::FIELDS) → valor como deve aparecer na planilha
     * @return int quantos itens foram criados ou atualizados
     */
    public static function studentChanged(int $studentId, array $fields, ?string $byEmail = null, ?int $auditLogId = null): int
    {
        $fields = array_map(static fn($v): string => trim((string) ($v ?? '')), array_intersect_key($fields, \App\Import\BdLayout::FIELDS));
        if ($fields === []) {
            return 0;
        }
        $targets = Database::rows("SELECT st.tab_id, t.connected_sheet_id FROM sheet_sync_state st
                                   JOIN connected_sheet_tabs t ON t.id = st.tab_id AND t.tab_kind = 'ALUNOS' AND t.deleted_at IS NULL
                                   JOIN connected_sheets s ON s.id = t.connected_sheet_id AND s.deleted_at IS NULL AND s.write_enabled = 1
                                   WHERE st.entity = 'students' AND st.entity_id = :id AND st.status = 'OK'", ['id' => $studentId]);
        $n = 0;
        foreach ($targets as $t) {
            $open = Database::row("SELECT * FROM sheet_outbox WHERE connected_sheet_id = :s AND tab_id = :t AND entity = 'students' AND entity_id = :e AND operation = 'UPDATE_ROW' AND status = 'PENDING'
                                   ORDER BY id DESC LIMIT 1", ['s' => $t['connected_sheet_id'], 't' => $t['tab_id'], 'e' => $studentId]);
            if ($open !== null) {
                // já há uma escrita pendente para a mesma linha: junta (o valor mais novo vence)
                $p = self::decode($open);
                $p['fields'] = $fields + $p['fields'];
                $p['by'] = $byEmail ?? $p['by'];
                self::store((int) $open['id'], $p, ['next_attempt_at' => null]);
            } else {
                $payload = self::encode(['fields' => $fields, 'by' => $byEmail, 'expect' => []]);
                Database::insert('sheet_outbox', ['connected_sheet_id' => $t['connected_sheet_id'], 'tab_id' => $t['tab_id'], 'entity' => 'students', 'entity_id' => $studentId,
                    'operation' => 'UPDATE_ROW', 'row_key' => 'S' . $studentId, 'payload_json' => $payload, 'payload_hash' => hash('sha256', $payload), 'status' => 'PENDING', 'audit_log_id' => $auditLogId]);
            }
            $n++;
        }
        return $n;
    }

    /**
     * Itens que ainda valem para uma planilha, por aluno: os pendentes e os retidos por conflito.
     * @return array<int,list<array<string,mixed>>>
     */
    public static function open(int $sheetId, int $tabId): array
    {
        $out = [];
        foreach (Database::rows("SELECT * FROM sheet_outbox WHERE connected_sheet_id = :s AND tab_id = :t AND entity = 'students' AND operation = 'UPDATE_ROW' AND status IN ('PENDING', 'CONFLICT')
                                 ORDER BY id", ['s' => $sheetId, 't' => $tabId]) as $r) {
            $out[(int) $r['entity_id']][] = $r;
        }
        return $out;
    }

    /** Campos que o sistema quer ver na planilha para um aluno (todos os itens abertos; o mais novo vence). @param list<array<string,mixed>> $items @return array<string,string> */
    public static function fieldsOf(array $items): array
    {
        $fields = [];
        foreach ($items as $it) {
            $fields = self::decode($it)['fields'] + $fields;
        }
        return $fields;
    }

    /** @param array<string,mixed> $item @return array{fields:array<string,string>,by:?string,expect:array<string,string>} */
    public static function decode(array $item): array
    {
        $j = json_decode((string) $item['payload_json'], true);
        $plain = is_array($j) && isset($j['enc']) ? json_decode((string) Crypto::decrypt((string) base64_decode((string) $j['enc'], true), self::CTX), true) : null;
        return ['fields' => is_array($plain['fields'] ?? null) ? $plain['fields'] : [], 'by' => $plain['by'] ?? null, 'expect' => is_array($plain['expect'] ?? null) ? $plain['expect'] : []];
    }

    /** @param array{fields:array<string,string>,by:?string,expect:array<string,string>} $payload */
    private static function encode(array $payload): string
    {
        return (string) json_encode(['enc' => base64_encode((string) Crypto::encrypt((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), self::CTX))]);
    }

    /** Regrava o conteúdo de um item (e, se for o caso, outras colunas). @param array<string,mixed> $payload @param array<string,mixed> $extra */
    public static function store(int $id, array $payload, array $extra = []): void
    {
        $json = self::encode(['fields' => $payload['fields'], 'by' => $payload['by'] ?? null, 'expect' => $payload['expect'] ?? []]);
        $data = ['payload_json' => $json, 'payload_hash' => hash('sha256', $json)] + $extra;
        $set = implode(', ', array_map(static fn(string $k): string => "`{$k}` = :{$k}", array_keys($data)));
        Database::run("UPDATE sheet_outbox SET {$set} WHERE id = :id", $data + ['id' => $id]);
    }

    public static function setStatus(int $id, string $status, ?string $error = null): void
    {
        Database::run('UPDATE sheet_outbox SET status = :s, last_error = :e, sent_at = IF(:s2 = \'DONE\', NOW(3), sent_at) WHERE id = :id',
            ['s' => $status, 's2' => $status, 'e' => $error === null ? null : mb_substr($error, 0, 500), 'id' => $id]);
    }

    /** Falha temporária: tenta de novo mais tarde, com espera crescente; depois de MAX_ATTEMPTS fica como FAILED para um administrador ver. */
    public static function retryLater(array $item, string $error): void
    {
        $attempts = (int) $item['attempts'] + 1;
        $failed = $attempts >= self::MAX_ATTEMPTS;
        Database::run('UPDATE sheet_outbox SET attempts = :a, status = :s, last_error = :e, next_attempt_at = :n WHERE id = :id', [
            'a' => $attempts, 's' => $failed ? 'FAILED' : 'PENDING', 'e' => mb_substr($error, 0, 500),
            'n' => $failed ? null : date('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** $attempts))), 'id' => (int) $item['id'],
        ]);
    }

    /** @param array<string,mixed> $item */
    public static function isDue(array $item): bool
    {
        return $item['status'] === 'PENDING' && ($item['next_attempt_at'] === null || strtotime((string) $item['next_attempt_at']) <= time());
    }
}
