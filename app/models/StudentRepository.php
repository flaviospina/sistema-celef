<?php
// app/models/StudentRepository.php — gravação e leitura da ficha do aluno (campos sensíveis cifrados, blind index para busca)
declare(strict_types=1);

namespace App\models;

use App\Database;
use App\Security\AuditLog;
use App\Security\Crypto;
use App\Security\Validator;

final class StudentRepository
{
    /** campo em claro → [coluna cifrada, contexto de cifra] */
    private const ENCRYPTED = [
        'rg' => 'rg_enc', 'birth_date' => 'birth_date_enc', 'mother_name' => 'mother_name_enc', 'guardian_phone' => 'guardian_phone_enc',
        'address' => 'address_enc', 'address_complement' => 'address_complement_enc', 'residential_phone' => 'residential_phone_enc',
        'emergency_name' => 'emergency_name_enc', 'emergency_phone' => 'emergency_phone_enc', 'lives_with' => 'lives_with_enc',
        'filled_by' => 'filled_by_enc', 'observations' => 'observations_enc', 'photo_ref' => 'photo_ref_enc', 'skin_color' => 'skin_color_enc',
        'social_media' => 'social_media_enc', 'health_notes' => 'health_notes_enc',
    ];
    private const PLAIN = ['birth_city', 'birth_state', 'origin_school', 'group_name', 'emergency_relationship', 'parents_separated', 'has_photo', 'form_submitted_at'];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        return Database::row('SELECT * FROM students WHERE id = :id', ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public static function findByCpf(string $digits): ?array
    {
        return Database::row('SELECT * FROM students WHERE cpf_bidx = :b', ['b' => Crypto::blindIndex($digits)]);
    }

    /** @return array<string,mixed>|null */
    public static function findBySchoolEmail(string $email): ?array
    {
        return Database::row('SELECT * FROM students WHERE school_email = :e', ['e' => mb_strtolower($email)]);
    }

    /** @return list<array<string,mixed>> alunos (não excluídos) com esse nome normalizado */
    public static function findByNameNorm(string $nameNorm): array
    {
        return Database::rows('SELECT * FROM students WHERE full_name_norm = :n AND deleted_at IS NULL', ['n' => $nameNorm]);
    }

    /** Cria ficha só com o nome (aluno que aparece numa lista de turma antes de a ficha completa existir). */
    public static function createStub(string $fullName, ?int $actorId, string $sourceKey = ''): int
    {
        $id = Database::insert('students', [
            'full_name' => mb_substr($fullName, 0, 160), 'full_name_norm' => mb_substr(Validator::normalizeName($fullName), 0, 160),
            'is_stub' => 1, 'status' => 'ATIVO', 'source_row_key' => mb_substr($sourceKey, 0, 190) ?: null,
            'key_version' => Crypto::currentVersion(), 'created_by' => $actorId,
        ]);
        AuditLog::log('CRIAR', 'students', $id, 'Ficha provisória criada a partir de lista de turma (só o nome)');
        return $id;
    }

    /**
     * Cria ou atualiza a ficha completa a partir de uma linha importada.
     * $d traz valores em claro; aqui eles são cifrados. Chaves ausentes em $d não são tocadas.
     * @param array<string,mixed> $d  @return array{id:int,action:string}  action = created | updated
     */
    public static function save(?array $existing, array $d, ?int $actorId): array
    {
        $row = [];
        if (array_key_exists('full_name', $d)) {
            $row['full_name'] = mb_substr((string) $d['full_name'], 0, 160);
            $row['full_name_norm'] = mb_substr(Validator::normalizeName((string) $d['full_name']), 0, 160);
        }
        if (array_key_exists('school_email', $d)) {
            $row['school_email'] = $d['school_email'] === null ? null : mb_strtolower((string) $d['school_email']);
        }
        if (array_key_exists('cpf', $d)) {
            $digits = $d['cpf'] === null ? null : Crypto::normalizeDigits((string) $d['cpf']);
            $row['cpf_enc'] = Crypto::encrypt($digits, 'students.cpf');
            // índice de busca só para CPF válido: CPF digitado errado não pode colidir com o de outro aluno
            $row['cpf_bidx'] = ($digits !== null && Validator::isCpf($digits)) ? Crypto::blindIndex($digits) : null;
        }
        if (array_key_exists('guardian_email', $d)) {
            $e = $d['guardian_email'] === null ? null : Crypto::normalizeEmail((string) $d['guardian_email']);
            $row['guardian_email_enc'] = Crypto::encrypt($e, 'students.guardian_email');
            $row['guardian_email_bidx'] = Crypto::blindIndex($e);
        }
        if (array_key_exists('birth_date', $d)) {
            $row['birth_year'] = is_string($d['birth_date']) && preg_match('/^(\d{4})-/', $d['birth_date'], $m) ? (int) $m[1] : null;
        }
        foreach (self::ENCRYPTED as $field => $col) {
            if (array_key_exists($field, $d)) {
                $row[$col] = Crypto::encrypt($d[$field] === null ? null : (string) $d[$field], 'students.' . $field);
            }
        }
        foreach (self::PLAIN as $field) {
            if (array_key_exists($field, $d)) {
                $row[$field] = is_bool($d[$field]) ? (int) $d[$field] : $d[$field];
            }
        }
        if (array_key_exists('extra', $d)) {
            $row['extra_json'] = $d['extra'] === [] || $d['extra'] === null ? null : json_encode($d['extra'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('status', $d)) {
            $row['status'] = $d['status'];
        }
        if (array_key_exists('row_hash', $d)) {
            $row['source_row_hash'] = $d['row_hash'];
        }
        if (array_key_exists('source_row_key', $d)) {
            $row['source_row_key'] = $d['source_row_key'] === null ? null : mb_substr((string) $d['source_row_key'], 0, 190);
        }
        $row['is_stub'] = 0;
        $row['key_version'] = Crypto::currentVersion();

        if ($existing === null) {
            $row['created_by'] = $actorId;
            $id = Database::insert('students', $row);
            $action = 'created';
            AuditLog::log('CRIAR', 'students', $id, 'Ficha do aluno criada por importação', ['campos' => array_values(array_diff(array_keys($d), ['row_hash', 'extra', 'guardians', 'pickup', 'health']))]);
        } else {
            $id = (int) $existing['id'];
            $row['updated_by'] = $actorId;
            Database::updateVersioned('students', $id, (int) $existing['version'], $row);
            $action = 'updated';
            AuditLog::log('EDITAR', 'students', $id, (int) $existing['is_stub'] === 1 ? 'Ficha provisória completada por importação' : 'Ficha do aluno atualizada por importação');
        }

        foreach ($d['guardians'] ?? [] as $pos => $g) {
            self::saveGuardian($id, (int) $pos, $g, $actorId);
        }
        foreach ($d['pickup'] ?? [] as $pos => $p) {
            self::savePickup($id, (int) $pos, $p, $actorId);
        }
        if (array_key_exists('health', $d)) {
            self::saveHealth($id, $d['health'], $actorId);
        }
        if (array_key_exists('image_consent', $d) && $d['image_consent'] !== null) {
            self::recordImageConsent($id, (bool) $d['image_consent'], $existing, $actorId);
        }
        return ['id' => $id, 'action' => $action];
    }

    /** @param array{name?:?string,rg?:?string,cpf?:?string,phone?:?string,phone2?:?string} $g */
    private static function saveGuardian(int $studentId, int $position, array $g, ?int $actorId): void
    {
        $empty = trim(implode('', array_map('strval', array_filter($g, static fn($v) => $v !== null)))) === '';
        $cur = Database::row('SELECT id, version FROM student_guardians WHERE student_id = :s AND position = :p', ['s' => $studentId, 'p' => $position]);
        if ($empty && $cur === null) {
            return;
        }
        $cpf = Crypto::normalizeDigits($g['cpf'] ?? null);
        $row = [
            'full_name_enc' => Crypto::encrypt($g['name'] ?? null, 'student_guardians.full_name'), 'rg_enc' => Crypto::encrypt($g['rg'] ?? null, 'student_guardians.rg'),
            'cpf_enc' => Crypto::encrypt($cpf, 'student_guardians.cpf'), 'cpf_bidx' => ($cpf !== null && Validator::isCpf($cpf)) ? Crypto::blindIndex($cpf) : null,
            'phone_enc' => Crypto::encrypt($g['phone'] ?? null, 'student_guardians.phone'), 'phone2_enc' => Crypto::encrypt($g['phone2'] ?? null, 'student_guardians.phone2'),
            'key_version' => Crypto::currentVersion(),
        ];
        if ($cur === null) {
            Database::insert('student_guardians', $row + ['student_id' => $studentId, 'position' => $position, 'created_by' => $actorId]);
        } else {
            Database::updateVersioned('student_guardians', (int) $cur['id'], (int) $cur['version'], $row + ['updated_by' => $actorId]);
        }
    }

    /** @param array{name?:?string,relationship?:?string,phone?:?string} $p */
    private static function savePickup(int $studentId, int $position, array $p, ?int $actorId): void
    {
        $empty = trim(implode('', array_map('strval', array_filter($p, static fn($v) => $v !== null)))) === '';
        $cur = Database::row('SELECT id, version FROM student_pickup_persons WHERE student_id = :s AND position = :p', ['s' => $studentId, 'p' => $position]);
        if ($empty && $cur === null) {
            return;
        }
        $row = ['full_name_enc' => Crypto::encrypt($p['name'] ?? null, 'student_pickup_persons.full_name'),
                'relationship' => isset($p['relationship']) ? mb_substr((string) $p['relationship'], 0, 60) : null,
                'phone_enc' => Crypto::encrypt($p['phone'] ?? null, 'student_pickup_persons.phone'), 'key_version' => Crypto::currentVersion()];
        if ($cur === null) {
            Database::insert('student_pickup_persons', $row + ['student_id' => $studentId, 'position' => $position, 'created_by' => $actorId]);
        } else {
            Database::updateVersioned('student_pickup_persons', (int) $cur['id'], (int) $cur['version'], $row + ['updated_by' => $actorId]);
        }
    }

    /** Questionário de saúde: um único JSON cifrado; nenhuma resposta fica em claro no banco. @param array<string,mixed>|null $answers */
    private static function saveHealth(int $studentId, ?array $answers, ?int $actorId): void
    {
        $answers = array_filter($answers ?? [], static fn($v) => $v !== null && $v !== '');
        $cur = Database::row('SELECT id, version FROM student_health WHERE student_id = :s', ['s' => $studentId]);
        if ($answers === [] && $cur === null) {
            return;
        }
        ksort($answers);
        $enc = $answers === [] ? null : Crypto::encrypt(json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'student_health.answers');
        if ($cur === null) {
            Database::insert('student_health', ['student_id' => $studentId, 'answers_enc' => $enc, 'key_version' => Crypto::currentVersion(), 'created_by' => $actorId]);
        } else {
            Database::updateVersioned('student_health', (int) $cur['id'], (int) $cur['version'], ['answers_enc' => $enc, 'key_version' => Crypto::currentVersion(), 'updated_by' => $actorId]);
        }
    }

    /** Registra a autorização de imagem (histórico em image_consents) só quando muda. */
    private static function recordImageConsent(int $studentId, bool $consented, ?array $existing, ?int $actorId): void
    {
        $current = Database::row('SELECT image_consent FROM students WHERE id = :id', ['id' => $studentId]);
        $has = Database::value('SELECT 1 FROM image_consents WHERE student_id = :s LIMIT 1', ['s' => $studentId]) !== null;
        if ($has && (int) $current['image_consent'] === (int) $consented) {
            return;
        }
        Database::insert('image_consents', ['student_id' => $studentId, 'consented' => (int) $consented,
            'term_version' => (string) \App\Settings::get('lgpd.image_term_version', '1.0'), 'recorded_by' => $actorId, 'source' => Database::origin()]);
        Database::run('UPDATE students SET image_consent = :c, updated_by = :u WHERE id = :id', ['c' => (int) $consented, 'u' => $actorId, 'id' => $studentId]);
    }

    /**
     * Envia a ficha para a lixeira (exclusão lógica: nada é apagado do banco; o histórico e a auditoria ficam).
     * O motivo é obrigatório, com pelo menos 10 caracteres.
     */
    public static function softDelete(int $id, string $reason, int $actorId): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw new \InvalidArgumentException('Informe o motivo da exclusão (mínimo de 10 caracteres).');
        }
        $s = self::find($id) ?? throw new \RuntimeException('Aluno não encontrado.');
        if ($s['deleted_at'] !== null) {
            return;
        }
        Database::updateVersioned('students', $id, (int) $s['version'], ['deleted_at' => date('Y-m-d H:i:s'), 'deleted_by' => $actorId, 'delete_reason' => mb_substr($reason, 0, 500), 'updated_by' => $actorId]);
        AuditLog::log('EXCLUIR', 'students', $id, 'Ficha do aluno enviada para a lixeira', ['motivo' => mb_substr($reason, 0, 200)]);
    }

    /** Leitura dos campos cifrados em claro (uso interno dos importadores e, depois, das telas com permissão). @return array<string,?string> */
    public static function decryptFields(array $student, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if ($f === 'cpf') {
                $out[$f] = Crypto::decrypt($student['cpf_enc'] ?? null, 'students.cpf');
            } elseif ($f === 'guardian_email') {
                $out[$f] = Crypto::decrypt($student['guardian_email_enc'] ?? null, 'students.guardian_email');
            } elseif (isset(self::ENCRYPTED[$f])) {
                $out[$f] = Crypto::decrypt($student[self::ENCRYPTED[$f]] ?? null, 'students.' . $f);
            }
        }
        return $out;
    }
}
