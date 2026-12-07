<?php
// app/models/EnrollmentRepository.php — matrícula do aluno em uma turma, por ano letivo
declare(strict_types=1);

namespace App\models;

use App\Database;
use App\Security\AuditLog;

final class EnrollmentRepository
{
    private const ATTRS = ['roll_number', 'started_on', 'ended_on', 'exit_authorized', 'notes', 'link_method', 'previous_class_label', 'transfer_reason',
                           'transferred_on', 'withdrawal_reason', 'withdrawn_on', 'reenrollment_status', 'reenrolled_at'];

    /** @return array<string,mixed>|null matrícula ATIVA do aluno no ano */
    public static function active(int $studentId, int $year): ?array
    {
        return Database::row("SELECT * FROM enrollments WHERE student_id = :s AND school_year = :y AND status = 'ATIVA' AND deleted_at IS NULL", ['s' => $studentId, 'y' => $year]);
    }

    /** @return array<string,mixed>|null qualquer matrícula do aluno naquela turma */
    public static function inClass(int $studentId, int $classId): ?array
    {
        return Database::row('SELECT * FROM enrollments WHERE student_id = :s AND class_id = :c AND deleted_at IS NULL ORDER BY id DESC LIMIT 1', ['s' => $studentId, 'c' => $classId]);
    }

    /**
     * Garante a matrícula do aluno na turma com a situação informada.
     * @param array<string,mixed> $attrs
     * @return array{id:?int,action:string,conflict_class_id:?int}  action = created | updated | unchanged | conflict
     */
    public static function ensure(int $studentId, int $classId, int $year, string $status, array $attrs, ?int $actorId): array
    {
        $attrs = array_intersect_key($attrs, array_flip(self::ATTRS));
        if (isset($attrs['exit_authorized'])) { $attrs['exit_authorized'] = (int) $attrs['exit_authorized']; }
        if (isset($attrs['notes'])) { $attrs['notes'] = mb_substr((string) $attrs['notes'], 0, 1000); }
        $cur = self::inClass($studentId, $classId);
        if ($cur === null && $status === 'ATIVA') {
            $other = self::active($studentId, $year);
            if ($other !== null) {
                return ['id' => (int) $other['id'], 'action' => 'conflict', 'conflict_class_id' => (int) $other['class_id']];
            }
        }
        // nº de chamada só vale se estiver livre entre os ativos da turma
        if (isset($attrs['roll_number']) && $status === 'ATIVA') {
            $taken = Database::value("SELECT id FROM enrollments WHERE class_id = :c AND roll_number = :n AND status = 'ATIVA' AND deleted_at IS NULL AND student_id <> :s",
                ['c' => $classId, 'n' => (int) $attrs['roll_number'], 's' => $studentId]);
            if ($taken !== null) { $attrs['roll_number'] = null; }
        }
        if ($cur === null) {
            $id = Database::insert('enrollments', ['student_id' => $studentId, 'class_id' => $classId, 'school_year' => $year, 'status' => $status, 'created_by' => $actorId]
                + array_filter($attrs, static fn($v) => $v !== null));
            AuditLog::log('CRIAR', 'enrollments', $id, "Matrícula ({$status}) criada por importação", ['aluno' => $studentId, 'turma' => $classId]);
            return ['id' => $id, 'action' => 'created', 'conflict_class_id' => null];
        }
        $changes = [];
        if ($cur['status'] !== $status) {
            if ($status === 'ATIVA') {
                $other = self::active($studentId, $year);
                if ($other !== null && (int) $other['id'] !== (int) $cur['id']) {
                    return ['id' => (int) $other['id'], 'action' => 'conflict', 'conflict_class_id' => (int) $other['class_id']];
                }
            }
            $changes['status'] = $status;
        }
        foreach ($attrs as $k => $v) {
            if ($v === null) { continue; }
            if ($k === 'link_method') {
                continue;   // o modo de vínculo é o de quando a matrícula nasceu: uma matrícula já identificada por CPF não vira "por nome"
            }
            if ((string) ($cur[$k] ?? '') !== (string) $v) {
                $changes[$k] = $v;
            }
        }
        if ($changes === []) {
            return ['id' => (int) $cur['id'], 'action' => 'unchanged', 'conflict_class_id' => null];
        }
        Database::updateVersioned('enrollments', (int) $cur['id'], (int) $cur['version'], $changes + ['updated_by' => $actorId]);
        AuditLog::log('EDITAR', 'enrollments', (int) $cur['id'], 'Matrícula atualizada por importação', ['campos' => array_keys($changes)]);
        return ['id' => (int) $cur['id'], 'action' => 'updated', 'conflict_class_id' => null];
    }
}
