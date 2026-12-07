<?php
// app/Import/FieldParser.php — interpretação tolerante dos valores digitados nas planilhas (datas, CPF, sim/não, turma, horário)
declare(strict_types=1);

namespace App\Import;

use App\Security\Validator;

final class FieldParser
{
    public static function clean(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', str_replace(["\r\n", "\r"], "\n", $v)) ?? $v);
        if (preg_match('/^\'[=+\-@]/', $v)) {
            $v = substr($v, 1);     // apóstrofo que o próprio sistema põe ao escrever (SheetsClient::sanitizeCell)
        }
        return $v === '' || in_array(mb_strtolower($v), ['-', '--', 'n/a', '#n/a', '#ref!', 'null'], true) ? null : $v;
    }

    /**
     * Data → 'Y-m-d'. Aceita dd/mm/aaaa, dd/mm/aa, dd-mm-aaaa, dd.mm.aaaa, aaaa-mm-dd, com ou sem hora, e número
     * serial de planilha (dias desde 30/12/1899). Retorna null se vazio; false se preenchido mas inválido.
     */
    public static function date(?string $v): string|false|null
    {
        $v = self::clean($v);
        if ($v === null) {
            return null;
        }
        if (preg_match('~^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2}|\d{4})(?:\s+\d{1,2}:\d{2}(?::\d{2})?)?$~', $v, $m)) {
            $y = (int) $m[3];
            if ($y < 100) {
                $y += $y <= ((int) date('y')) + 1 ? 2000 : 1900;
            }
            return checkdate((int) $m[2], (int) $m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : false;
        }
        if (preg_match('~^(\d{4})-(\d{2})-(\d{2})(?:[T\s].*)?$~', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : false;
        }
        if (preg_match('/^\d{4,5}(?:[.,]\d+)?$/', $v)) {     // serial de planilha
            $days = (int) floor((float) str_replace(',', '.', $v));
            if ($days > 20000 && $days < 80000) {
                return (new \DateTimeImmutable('1899-12-30'))->modify("+{$days} days")->format('Y-m-d');
            }
        }
        return false;
    }

    /** Data e hora (carimbo do formulário: dd/mm/aaaa hh:mm:ss) → 'Y-m-d H:i:s' | null */
    public static function dateTime(?string $date, ?string $time = null): ?string
    {
        $v = self::clean($date);
        if ($v === null) {
            return null;
        }
        $t = self::clean($time);
        if ($t === null && preg_match('/\s(\d{1,2}:\d{2}(?::\d{2})?)$/', $v, $m)) {
            $t = $m[1];
        }
        $d = self::date($v);
        if (!is_string($d)) {
            return null;
        }
        if ($t !== null && preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $t, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
            return sprintf('%s %02d:%02d:%02d', $d, $m[1], $m[2], $m[3] ?? 0);
        }
        return $d . ' 00:00:00';
    }

    /**
     * CPF → 11 dígitos. Planilhas guardam CPF como número e perdem zeros à esquerda: 9 ou 10 dígitos são completados.
     * @return array{digits:?string,valid:bool}
     */
    public static function cpf(?string $v): array
    {
        $d = preg_replace('/\D/', '', (string) self::clean($v)) ?? '';
        if ($d === '') {
            return ['digits' => null, 'valid' => false];
        }
        if (strlen($d) >= 8 && strlen($d) < 11) {
            $d = str_pad($d, 11, '0', STR_PAD_LEFT);
        }
        return ['digits' => $d, 'valid' => Validator::isCpf($d)];
    }

    /** sim/não em qualquer grafia (Sim, SIM, S, x, TRUE, VERDADEIRO, 1 / Não, N, FALSE, FALSO, 0). null = vazio ou irreconhecível. */
    public static function bool(?string $v): ?bool
    {
        $v = self::clean($v);
        if ($v === null) {
            return null;
        }
        $n = Validator::normalizeName($v);
        if (in_array($n, ['SIM', 'S', 'X', 'TRUE', 'VERDADEIRO', '1', 'AUTORIZO', 'AUTORIZA', 'AUTORIZADO', 'YES', 'OK'], true) || str_starts_with($n, 'SIM')) {
            return true;
        }
        if (in_array($n, ['NAO', 'N', 'FALSE', 'FALSO', '0', 'NAO AUTORIZO', 'NAO AUTORIZA', 'NAO AUTORIZADO', 'NO'], true) || str_starts_with($n, 'NAO')) {
            return false;
        }
        return null;
    }

    /** "6", "6º", "6° ano", "6º ANO 2027" → 6 (1 a 9) ou null */
    public static function grade(?string $v): ?int
    {
        $v = self::clean($v);
        return ($v !== null && preg_match('/^\D*([1-9])(?!\d)/u', $v, $m)) ? (int) $m[1] : null;
    }

    /** "A", "6A", "6º A", "6°-A" → 'A' ou null */
    public static function letter(?string $v): ?string
    {
        $v = self::clean($v);
        if ($v === null) {
            return null;
        }
        $n = Validator::normalizeName($v);
        return preg_match('/(?:^|[^A-Z])([A-Z])$/', $n, $m) ? $m[1] : null;
    }

    /** "Segunda-feira", "segunda", "2ª", "SEG" → 1..7 (segunda = 1) */
    public static function weekday(?string $v): ?int
    {
        $v = self::clean($v);
        if ($v === null) {
            return null;
        }
        $n = Validator::normalizeName($v);
        foreach (['SEG' => 1, 'TER' => 2, 'QUA' => 3, 'QUI' => 4, 'SEX' => 5, 'SAB' => 6, 'DOM' => 7] as $prefix => $day) {
            if (str_starts_with($n, $prefix)) {
                return $day;
            }
        }
        return preg_match('/^([2-6])\s*(?:A|ª)?/u', $n, $m) ? (int) $m[1] - 1 : null;
    }

    /**
     * "8h - 9h40", "08h00 às 09h40", "13:30 - 15:10", "(15h30- 17h10)" → ['08:00:00','09:40:00'] (qualquer um pode ser null)
     * @return array{0:?string,1:?string}
     */
    public static function timeRange(?string $v): array
    {
        $v = self::clean($v);
        if ($v === null || !preg_match_all('/(\d{1,2})\s*(?:h|:)\s*(\d{2})?/iu', $v, $m, PREG_SET_ORDER)) {
            return [null, null];
        }
        $fmt = static function (array $x): ?string {
            $h = (int) $x[1];
            $min = isset($x[2]) && $x[2] !== '' ? (int) $x[2] : 0;
            return ($h < 24 && $min < 60) ? sprintf('%02d:%02d:00', $h, $min) : null;
        };
        return [$fmt($m[0]), isset($m[1]) ? $fmt($m[1]) : null];
    }

    public static function period(?string $startTime): ?string
    {
        if ($startTime === null) {
            return null;
        }
        $h = (int) substr($startTime, 0, 2);
        return $h < 12 ? 'MANHA' : ($h < 18 ? 'TARDE' : 'NOITE');
    }

    /** E-mail em minúsculas ou null; $valid indica se passou na validação. @return array{value:?string,valid:bool} */
    public static function email(?string $v): array
    {
        $v = self::clean($v);
        if ($v === null) {
            return ['value' => null, 'valid' => true];
        }
        $e = mb_strtolower(preg_replace('/\s+/', '', $v) ?? $v);
        return ['value' => $e, 'valid' => Validator::isEmail($e)];
    }

    /**
     * Título de bloco da planilha de turmas:
     *   "6º ANO - A - Segunda-feira (8h - 9h40) - Fulana"   |   "7º ANO - D - SALA FECHADA"
     * @return array{grade:int,letter:string,closed:bool,weekday:?int,starts_at:?string,ends_at:?string,teacher:?string}|null
     */
    public static function classTitle(?string $v): ?array
    {
        $v = self::clean($v);
        if ($v === null || !preg_match('/^\s*([1-9])\s*[º°o]?\s*ANO\s*-\s*([A-Za-z])\s*(?:-\s*(.*))?$/iu', $v, $m)) {
            return null;
        }
        $rest = trim($m[3] ?? '');
        $closed = (bool) preg_match('/SALA\s+FECHADA/iu', $rest);
        $teacher = null;
        $times = [null, null];
        $weekday = null;
        if (!$closed && $rest !== '') {
            $weekday = self::weekday($rest);
            if (preg_match('/\(([^)]*)\)/u', $rest, $t)) {
                $times = self::timeRange($t[1]);
            }
            // professor = o que vem depois do último ")" ou do último " - "
            $tail = preg_match('/\)\s*-?\s*(.*)$/u', $rest, $p) ? $p[1] : (str_contains($rest, ' - ') ? substr($rest, strrpos($rest, ' - ') + 3) : '');
            $tail = trim($tail, " -\t");
            $teacher = ($tail !== '' && self::weekday($tail) === null) ? mb_substr($tail, 0, 80) : null;
        }
        return ['grade' => (int) $m[1], 'letter' => mb_strtoupper($m[2]), 'closed' => $closed, 'weekday' => $weekday,
                'starts_at' => $times[0], 'ends_at' => $times[1], 'teacher' => $teacher];
    }
}
