<?php
// app/Import/PdfTextExtractor.php — leitor mínimo de PDF em PHP puro: texto com posição e retângulos preenchidos.
// Cobre o que o Excel e o LibreOffice geram em "Salvar como PDF": PDF clássico (objetos "N 0 obj"), streams FlateDecode
// e fontes de um byte (WinAnsi). Não cobre PDF criptografado, com objetos compactados (ObjStm) ou fontes Identity-H:
// nesses casos lança ImportException com orientação (reexportar ou colar o texto).
declare(strict_types=1);

namespace App\Import;

final class PdfTextExtractor
{
    public const MAX_BYTES = 15_000_000;
    private const MAX_PAGES = 400;

    /** @var array<int,string> número do objeto → conteúdo bruto */
    private array $objects = [];

    /**
     * @return list<array{texts:list<array{x:float,y:float,s:string,rot:bool}>,rects:list<array{x1:float,x2:float,y1:float,y2:float,rgb:array{0:float,1:float,2:float}}>}>
     */
    public function extract(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ImportException('Arquivo PDF grande demais (limite de 15 MB).');
        }
        if (!str_starts_with(ltrim(substr($bytes, 0, 1024)), '%PDF-')) {
            throw new ImportException('O arquivo enviado não é um PDF.');
        }
        if (preg_match('/\/Encrypt\s+\d+\s+\d+\s+R/', $bytes)) {
            throw new ImportException('O PDF está protegido por senha/criptografia. Peça o arquivo sem proteção.');
        }
        $this->scanObjects($bytes);
        $pages = $this->pageObjects($bytes);
        if ($pages === []) {
            throw new ImportException('Não foi possível localizar as páginas do PDF (formato não suportado). Abra o arquivo e use "Imprimir → Salvar como PDF", ou cole o texto.');
        }
        $out = [];
        foreach (array_slice($pages, 0, self::MAX_PAGES) as $pageObj) {
            $content = '';
            if (preg_match('/\/Contents\s*(\[[^\]]*\]|\d+\s+\d+\s+R)/s', self::dictOf($this->objects[$pageObj] ?? ''), $m)) {
                preg_match_all('/(\d+)\s+\d+\s+R/', $m[1], $ids);
                foreach ($ids[1] as $id) {
                    $content .= ($this->streamOf((int) $id) ?? '') . "\n";
                }
            }
            $out[] = $this->interpret($content);
        }
        $total = array_sum(array_map(static fn(array $p): int => count($p['texts']), $out));
        if ($total === 0) {
            throw new ImportException('O PDF não tem texto legível (pode ser imagem digitalizada ou usar fontes não suportadas). Peça o arquivo gerado direto da planilha, ou cole o texto.');
        }
        return $out;
    }

    // ---- estrutura do arquivo ----------------------------------------------------------------------------

    /** Varre "N G obj … endobj" com strpos (sem expressões regulares gulosas sobre megabytes de binário). */
    private function scanObjects(string $bytes): void
    {
        $this->objects = [];
        $pos = 0;
        $len = strlen($bytes);
        while (preg_match('/(\d+)\s+(\d+)\s+obj\b/', $bytes, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1] + strlen($m[0][0]);
            $num = (int) $m[1][0];
            // se houver stream, o endobj válido vem depois do endstream
            $streamPos = strpos($bytes, 'stream', $start);
            $endObj = strpos($bytes, 'endobj', $start);
            if ($endObj === false) {
                break;
            }
            if ($streamPos !== false && $streamPos < $endObj) {
                $endStream = strpos($bytes, 'endstream', $streamPos);
                if ($endStream === false) {
                    break;
                }
                $endObj = strpos($bytes, 'endobj', $endStream);
                if ($endObj === false) {
                    break;
                }
            }
            $this->objects[$num] = substr($bytes, $start, $endObj - $start);
            $pos = $endObj + 6;
            if ($pos >= $len) {
                break;
            }
        }
    }

    private static function dictOf(string $obj): string
    {
        $p = strpos($obj, 'stream');
        return $p === false ? $obj : substr($obj, 0, $p);
    }

    private function streamOf(int $num): ?string
    {
        $obj = $this->objects[$num] ?? null;
        if ($obj === null) {
            return null;
        }
        $p = strpos($obj, 'stream');
        if ($p === false) {
            return null;
        }
        $dict = substr($obj, 0, $p);
        $data = substr($obj, $p + 6);
        $data = preg_replace('/^\r?\n/', '', $data, 1) ?? $data;
        $end = strrpos($data, 'endstream');
        if ($end !== false) {
            $data = substr($data, 0, $end);
        }
        $data = rtrim($data, "\r\n");
        if (str_contains($dict, '/FlateDecode')) {
            $u = @gzuncompress($data);
            if ($u === false) {
                $u = @gzinflate(substr($data, 2));
            }
            return $u === false ? null : $u;
        }
        return preg_match('/\/Filter\b/', $dict) ? null : $data;
    }

    /** @return list<int> objetos de página, na ordem do documento */
    private function pageObjects(string $bytes): array
    {
        $root = null;
        foreach ($this->objects as $num => $obj) {
            if (preg_match('/\/Type\s*\/Catalog\b/', self::dictOf($obj))) {
                $root = $num;
                break;
            }
        }
        if ($root === null || !preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $this->objects[$root], $m)) {
            return [];
        }
        $pages = [];
        $seen = [];
        $walk = function (int $n) use (&$walk, &$pages, &$seen): void {
            if (isset($seen[$n]) || !isset($this->objects[$n]) || count($pages) > self::MAX_PAGES) {
                return;
            }
            $seen[$n] = true;
            $d = self::dictOf($this->objects[$n]);
            if (preg_match('/\/Type\s*\/Pages\b/', $d)) {
                if (preg_match('/\/Kids\s*\[(.*?)\]/s', $d, $k)) {
                    preg_match_all('/(\d+)\s+\d+\s+R/', $k[1], $ids);
                    foreach ($ids[1] as $id) {
                        $walk((int) $id);
                    }
                }
            } elseif (preg_match('/\/Type\s*\/Page\b/', $d)) {
                $pages[] = $n;
            }
        };
        $walk((int) $m[1]);
        return $pages;
    }

    // ---- interpretação do conteúdo da página -----------------------------------------------------------

    /** @param array{0:float,1:float,2:float,3:float,4:float,5:float} $a */
    private static function mul(array $a, array $b): array
    {
        return [$a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3], $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3],
                $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5]];
    }

    private static function decodeString(string $token): string
    {
        if ($token[0] === '<') {
            $hex = preg_replace('/[^0-9A-Fa-f]/', '', $token) ?? '';
            $raw = (string) @hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
        } else {
            $raw = preg_replace_callback('/\\\\([0-7]{1,3}|\r?\n|.)/s', static function (array $x): string {
                $c = $x[1];
                if (ctype_digit($c)) {
                    return chr(octdec($c) & 0xFF);
                }
                return ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", "\n" => '', "\r\n" => ''][$c] ?? $c;
            }, substr($token, 1, -1)) ?? '';
        }
        return (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    /** @return array{texts:list<array<string,mixed>>,rects:list<array<string,mixed>>} */
    private function interpret(string $content): array
    {
        $texts = [];
        $rects = [];
        $ctm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        $stack = [];
        $fill = [0.0, 0.0, 0.0];
        $tm = $ctm;
        $lm = $ctm;
        $pending = [];
        $operands = [];
        $inArray = false;
        $array = [];
        if (!preg_match_all('/\((?:\\\\.|[^\\\\()])*\)|<[0-9A-Fa-f\s]*>|\[|\]|\/[^\s\/\[\]()<>]+|[-+]?\d*\.?\d+|[A-Za-z\'"*]+/s', $content, $t)) {
            return ['texts' => [], 'rects' => []];
        }
        foreach ($t[0] as $tok) {
            if ($tok === '[') { $inArray = true; $array = []; continue; }
            if ($tok === ']') { $inArray = false; $operands[] = $array; continue; }
            if ($inArray) { $array[] = $tok; continue; }
            if (!preg_match('/^[A-Za-z\'"*]+$/', $tok)) {
                $operands[] = $tok;
                continue;
            }
            $a = $operands;
            $operands = [];
            $nums = static fn(int $n): array => array_map('floatval', array_slice(array_filter($a, 'is_string'), -$n));
            switch ($tok) {
                case 'q': $stack[] = [$ctm, $fill]; break;
                case 'Q': if ($stack !== []) { [$ctm, $fill] = array_pop($stack); } break;
                case 'cm': $v = $nums(6); if (count($v) === 6) { $ctm = self::mul($v, $ctm); } break;
                case 'rg': $v = $nums(3); if (count($v) === 3) { $fill = $v; } break;
                case 'g': $v = $nums(1); if ($v !== []) { $fill = [$v[0], $v[0], $v[0]]; } break;
                case 'k': $v = $nums(4); if (count($v) === 4) { $fill = [(1 - $v[0]) * (1 - $v[3]), (1 - $v[1]) * (1 - $v[3]), (1 - $v[2]) * (1 - $v[3])]; } break;
                case 're': $v = $nums(4); if (count($v) === 4) { $pending[] = $v; } break;
                case 'f': case 'F': case 'f*': case 'B': case 'B*': case 'b': case 'b*':
                    foreach ($pending as $p) {
                        $x1 = $p[0] * $ctm[0] + $p[1] * $ctm[2] + $ctm[4];
                        $y1 = $p[0] * $ctm[1] + $p[1] * $ctm[3] + $ctm[5];
                        $x2 = ($p[0] + $p[2]) * $ctm[0] + ($p[1] + $p[3]) * $ctm[2] + $ctm[4];
                        $y2 = ($p[0] + $p[2]) * $ctm[1] + ($p[1] + $p[3]) * $ctm[3] + $ctm[5];
                        $rects[] = ['x1' => min($x1, $x2), 'x2' => max($x1, $x2), 'y1' => min($y1, $y2), 'y2' => max($y1, $y2), 'rgb' => $fill];
                    }
                    $pending = [];
                    break;
                case 'n': case 'S': case 's': $pending = []; break;
                case 'BT': $tm = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0]; $lm = $tm; break;
                case 'Tm': $v = $nums(6); if (count($v) === 6) { $tm = $v; $lm = $v; } break;
                case 'Td': case 'TD': $v = $nums(2); if (count($v) === 2) { $lm = self::mul([1.0, 0.0, 0.0, 1.0, $v[0], $v[1]], $lm); $tm = $lm; } break;
                case 'Tj': case 'TJ': case "'": case '"':
                    $last = end($a);
                    $items = is_array($last) ? $last : [$last];
                    $s = '';
                    foreach ($items as $it) {
                        if (is_string($it) && $it !== '' && ($it[0] === '(' || $it[0] === '<')) {
                            $s .= self::decodeString($it);
                        }
                    }
                    if (trim($s) !== '') {
                        $full = self::mul($tm, $ctm);
                        $texts[] = ['x' => $full[4], 'y' => $full[5], 's' => $s, 'rot' => abs($full[1]) > 0.5];
                    }
                    break;
            }
        }
        return ['texts' => $texts, 'rects' => $rects];
    }

    /**
     * Agrupa os textos horizontais de uma página em linhas (tolerância de 3 pt na altura), de cima para baixo.
     * @param list<array{x:float,y:float,s:string,rot:bool}> $texts
     * @return list<array{y:float,items:list<array{x:float,s:string}>}>
     */
    public static function lines(array $texts, float $tolerance = 3.0): array
    {
        $flat = array_values(array_filter($texts, static fn(array $t): bool => !$t['rot']));
        usort($flat, static fn(array $a, array $b): int => $b['y'] <=> $a['y']);
        $lines = [];
        $curY = null;
        foreach ($flat as $t) {
            if ($curY === null || abs($t['y'] - $curY) > $tolerance) {
                $curY = $t['y'];
                $lines[] = ['y' => $curY, 'items' => []];
            }
            $lines[count($lines) - 1]['items'][] = ['x' => $t['x'], 's' => trim(preg_replace('/\s+/u', ' ', $t['s']) ?? $t['s'])];
        }
        foreach ($lines as &$l) {
            usort($l['items'], static fn(array $a, array $b): int => $a['x'] <=> $b['x']);
        }
        return $lines;
    }
}
