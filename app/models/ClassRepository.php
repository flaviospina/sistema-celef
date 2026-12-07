<?php
// app/models/ClassRepository.php — turmas (ano letivo + ano + letra)
declare(strict_types=1);

namespace App\models;

use App\Database;
use App\Security\AuditLog;

final class ClassRepository
{
    /** @var array<string,array<string,mixed>> cache por execução */
    private static array $cache = [];

    public static function ensureYear(int $year, ?int $actorId): void
    {
        if (Database::value('SELECT 1 FROM school_years WHERE school_year = :y', ['y' => $year]) === null) {
            Database::insert('school_years', ['school_year' => $year, 'label' => "Ano letivo {$year}", 'is_current' => 0, 'created_by' => $actorId]);
        }
    }

    /** @return array<string,mixed>|null */
    public static function find(int $year, int $grade, string $letter): ?array
    {
        $key = "{$year}|{$grade}|{$letter}";
        return self::$cache[$key] ??= Database::row('SELECT * FROM classes WHERE school_year = :y AND grade = :g AND letter = :l', ['y' => $year, 'g' => $grade, 'l' => $letter]);
    }

    /**
     * Localiza ou cria a turma; atributos informados (dia, horário, professor…) atualizam o cadastro quando mudam.
     * Com $fillOnly, um atributo já preenchido não é trocado.
     * @param array<string,mixed> $attrs  @return array{id:int,created:bool,updated:bool}
     */
    public static function findOrCreate(int $year, int $grade, string $letter, array $attrs, ?int $actorId, bool $fillOnly = false): array
    {
        $letter = mb_strtoupper($letter);
        $attrs = array_intersect_key($attrs, array_flip(['weekday', 'starts_at', 'ends_at', 'period', 'teacher_name', 'is_closed', 'sheet_title', 'classroom_email']));
        $cur = self::find($year, $grade, $letter);
        if ($cur === null) {
            self::ensureYear($year, $actorId);
            $id = Database::insert('classes', ['school_year' => $year, 'grade' => $grade, 'letter' => $letter, 'created_by' => $actorId] + array_filter($attrs, static fn($v) => $v !== null));
            AuditLog::log('CRIAR', 'classes', $id, "Turma {$grade}{$letter}/{$year} criada por importação");
            unset(self::$cache["{$year}|{$grade}|{$letter}"]);
            return ['id' => $id, 'created' => true, 'updated' => false];
        }
        if ($cur['deleted_at'] !== null) {
            return ['id' => (int) $cur['id'], 'created' => false, 'updated' => false];
        }
        $changes = [];
        foreach ($attrs as $k => $v) {
            if ($v === null) {
                continue;   // importação nunca apaga um atributo já preenchido
            }
            $old = $cur[$k];
            if ($fillOnly && $old !== null && $k !== 'is_closed') {
                continue;   // só completa o que está vazio (várias linhas da BD falam da mesma turma, nem sempre do mesmo jeito)
            }
            if ($k === 'is_closed') { $old = (int) $old; $v = (int) $v; }
            if ((string) $old !== (string) $v) {
                $changes[$k] = $v;
            }
        }
        if ($changes !== []) {
            Database::updateVersioned('classes', (int) $cur['id'], (int) $cur['version'], $changes + ['updated_by' => $actorId]);
            AuditLog::log('EDITAR', 'classes', (int) $cur['id'], "Turma {$grade}{$letter}/{$year} atualizada por importação", ['campos' => array_keys($changes)]);
            unset(self::$cache["{$year}|{$grade}|{$letter}"]);
        }
        return ['id' => (int) $cur['id'], 'created' => false, 'updated' => $changes !== []];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
