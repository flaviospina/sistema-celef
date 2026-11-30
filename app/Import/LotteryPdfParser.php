<?php
// app/Import/LotteryPdfParser.php — interpreta o PDF "Classificados no sorteio" da SEEDUC (e o texto colado, como alternativa)
declare(strict_types=1);

namespace App\Import;

use App\Security\Validator;

final class LotteryPdfParser
{
    /**
     * Estrutura esperada (confirmada no arquivo de 2027):
     *   cabeçalho da página, à direita: idioma (ex.: "Inglês") e "1º Ano - Manhã";
     *   título da tabela "1º ANO - MANHÃ" (ou VESPERTINO / TARDE) e a linha "CLASSIFICAÇÃO | INSCRIÇÃO | NOME";
     *   linhas: classificação (pode faltar), inscrição, nome em maiúsculas;
     *   classificados pelo sorteio têm fundo AMARELO; o restante é cadastro reserva.
     *
     * @return array{secoes:list<array<string,mixed>>,candidatos:list<array<string,mixed>>,avisos:list<string>,idiomas:list<string>}
     */
    public function parsePdf(string $bytes): array
    {
        $pages = (new PdfTextExtractor())->extract($bytes);
        $rows = [];
        $section = null;       // ['grade'=>int,'period'=>string,'language'=>?string]
        $cols = null;          // ['c'=>x,'i'=>x,'n'=>x]
        foreach ($pages as $pageIndex => $page) {
            $yellow = array_values(array_filter($page['rects'], static fn(array $r): bool =>
                $r['rgb'][0] > 0.85 && $r['rgb'][1] > 0.85 && $r['rgb'][2] < 0.35 && ($r['x2'] - $r['x1']) > 40));
            $language = null;
            foreach (PdfTextExtractor::lines($page['texts']) as $line) {
                $text = implode(' ', array_column($line['items'], 's'));
                // cabeçalho da página: "… Inglês" numa linha e "… 1º Ano - Manhã" na seguinte
                $lastItem = end($line['items'])['s'];
                if (preg_match('/^(Ingl[eê]s|Espanhol|Franc[eê]s|Alem[aã]o|Italiano|Japon[eê]s|Mandarim|Libras)$/iu', $lastItem)) {
                    $language = mb_convert_case($lastItem, MB_CASE_TITLE, 'UTF-8');
                }
                if (preg_match('/(\d)\s*[º°o]\s*ANO\s*-\s*(MANH[ÃA]|VESPERTINO|TARDE|NOITE|NOTURNO)\s*$/iu', $text, $m)) {
                    $section = ['grade' => (int) $m[1], 'period' => self::period($m[2]), 'language' => $language ?? ($section['language'] ?? null)];
                    continue;
                }
                if (preg_match('/CLASSIFICA\S+\s+INSCRI\S+\s+NOME/iu', $text)) {
                    $cols = [];
                    foreach ($line['items'] as $it) {
                        $w = mb_strtoupper($it['s']);
                        if (str_starts_with($w, 'CLASSIFICA')) { $cols['c'] = $it['x']; }
                        elseif (str_starts_with($w, 'INSCRI')) { $cols['i'] = $it['x']; }
                        elseif ($w === 'NOME') { $cols['n'] = $it['x']; }
                    }
                    if (!isset($cols['c'], $cols['i'], $cols['n'])) { $cols = null; }
                    continue;
                }
                if ($section === null) {
                    continue;
                }
                $row = $this->rowFromLine($line['items'], $cols);
                if ($row === null) {
                    continue;
                }
                $isYellow = false;
                foreach ($yellow as $r) {
                    if ($line['y'] >= $r['y1'] - 1.5 && $line['y'] <= $r['y2'] + 1.5) { $isYellow = true; break; }
                }
                $rows[] = $row + ['grade' => $section['grade'], 'period' => $section['period'], 'language' => $section['language'],
                                  'list_status' => $isYellow ? 'CLASSIFICADO' : 'RESERVA', 'page' => $pageIndex + 1];
            }
        }
        if ($rows === []) {
            throw new ImportException('Nenhum candidato foi reconhecido neste PDF. O arquivo é mesmo a lista de classificados do sorteio?');
        }
        return $this->summarize($rows);
    }

    /**
     * Linha de candidato = [rótulo lateral opcional] [classificação opcional] inscrição NOME…
     * Os números ficam centralizados nas colunas e os nomes alinhados à esquerda, então a leitura é pela ORDEM dos itens:
     * ignora texto antes do primeiro número (rótulo lateral na mesma linha), lê um ou dois números e o resto é o nome.
     * Quando há um número só, a posição em relação aos cabeçalhos decide se é classificação ou inscrição.
     * @param list<array{x:float,s:string}> $items  @param array{c:float,i:float,n:float}|null $cols
     * @return array{classification:?int,inscription:int,name:string}|null
     */
    private function rowFromLine(array $items, ?array $cols): ?array
    {
        $i = 0;
        $n = count($items);
        while ($i < $n && !ctype_digit($items[$i]['s'])) { $i++; }           // rótulo lateral na mesma linha
        $nums = [];
        while ($i < $n && ctype_digit($items[$i]['s']) && count($nums) < 2) { $nums[] = $items[$i]; $i++; }
        $name = trim(implode(' ', array_column(array_slice($items, $i), 's')));
        if ($nums === [] || $name === '' || !preg_match('/^\p{L}/u', $name) || !preg_match('/\p{L}{2}/u', $name)) {
            return null;
        }
        if (count($nums) === 2) {
            return ['classification' => (int) $nums[0]['s'], 'inscription' => (int) $nums[1]['s'], 'name' => $name];
        }
        // um número só: é a inscrição, salvo se estiver claramente sob o cabeçalho CLASSIFICAÇÃO
        if ($cols !== null && $nums[0]['x'] < $cols['c'] + ($cols['i'] - $cols['c']) * 0.75) {
            return null;    // classificação sem inscrição: não há como identificar o candidato
        }
        return ['classification' => null, 'inscription' => (int) $nums[0]['s'], 'name' => $name];
    }

    /**
     * Alternativa ao PDF: texto colado. Cada seção começa com uma linha "1º ANO - MANHÃ"; as linhas seguintes são
     * "classificação inscrição NOME" (ou "inscrição NOME"). Uma linha "CADASTRO RESERVA" muda a faixa; sem ela,
     * $classifiedPerSection diz quantos primeiros de cada seção são classificados (0 = todos reserva).
     * @return array{secoes:list<array<string,mixed>>,candidatos:list<array<string,mixed>>,avisos:list<string>,idiomas:list<string>}
     */
    public function parseText(string $text, ?string $language = null): array
    {
        $rows = [];
        $section = null;
        $status = 'CLASSIFICADO';
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
            if ($line === '') { continue; }
            if (preg_match('/(\d)\s*[º°o]\s*ANO\s*-\s*(MANH[ÃA]|VESPERTINO|TARDE|NOITE|NOTURNO)\s*$/iu', $line, $m)) {
                $section = ['grade' => (int) $m[1], 'period' => self::period($m[2])];
                $status = 'CLASSIFICADO';
                continue;
            }
            if (preg_match('/CADASTRO\s+RESERVA/iu', $line)) { $status = 'RESERVA'; continue; }
            if (preg_match('/CLASSIFICADOS\s+PELO\s+SORTEIO/iu', $line)) { $status = 'CLASSIFICADO'; continue; }
            if ($section === null || !preg_match('/^(?:(\d{1,4})\s+)?(\d{1,6})\s+(\D.*)$/u', $line, $m)) { continue; }
            $rows[] = ['classification' => $m[1] === '' ? null : (int) $m[1], 'inscription' => (int) $m[2], 'name' => trim($m[3]),
                       'grade' => $section['grade'], 'period' => $section['period'], 'language' => $language, 'list_status' => $status, 'page' => 0];
        }
        if ($rows === []) {
            throw new ImportException('Nenhum candidato reconhecido no texto. Cada seção deve começar com uma linha como "1º ANO - MANHÃ" e cada candidato ocupar uma linha "classificação inscrição NOME".');
        }
        return $this->summarize($rows);
    }

    private static function period(string $raw): string
    {
        $p = Validator::normalizeName($raw);
        return match (true) {
            str_starts_with($p, 'MANH') => 'MANHA',
            str_starts_with($p, 'NOIT'), str_starts_with($p, 'NOTUR') => 'NOITE',
            default => 'TARDE',     // TARDE e VESPERTINO
        };
    }

    /**
     * Conferência por seção + avisos (saltos de numeração, linhas sem classificação, inscrições repetidas,
     * classificado depois de reserva).
     * @param list<array<string,mixed>> $rows
     */
    private function summarize(array $rows): array
    {
        $sections = [];
        $warnings = [];
        $seen = [];
        $languages = [];
        foreach ($rows as $i => &$r) {
            $r['name'] = trim(preg_replace('/\s+/u', ' ', $r['name']) ?? $r['name']);
            $r['name_norm'] = Validator::normalizeName($r['name']);
            $key = $r['grade'] . '|' . $r['period'];
            $sections[$key] ??= ['grade' => $r['grade'], 'period' => $r['period'], 'language' => $r['language'], 'classificados' => 0, 'reserva' => 0,
                                 'sem_classificacao' => 0, 'ultima' => 0, 'saltos' => [], 'fora_de_ordem' => false, 'viu_reserva' => false];
            $s = &$sections[$key];
            if ($r['list_status'] === 'CLASSIFICADO') {
                $s['classificados']++;
                if ($s['viu_reserva']) { $s['fora_de_ordem'] = true; }
            } else {
                $s['reserva']++;
                $s['viu_reserva'] = true;
            }
            if ($r['classification'] === null) {
                $s['sem_classificacao']++;
            } else {
                if ($r['classification'] !== $s['ultima'] + 1) { $s['saltos'][] = $s['ultima'] . '→' . $r['classification']; }
                $s['ultima'] = $r['classification'];
            }
            unset($s);
            if (isset($seen[$r['inscription']])) {
                $warnings[] = "Inscrição {$r['inscription']} aparece mais de uma vez (linhas " . ($seen[$r['inscription']] + 1) . ' e ' . ($i + 1) . ' da leitura). Só a primeira será gravada.';
                $r['duplicate'] = true;
            } else {
                $seen[$r['inscription']] = $i;
            }
            if ($r['language'] !== null) { $languages[$r['language']] = true; }
        }
        unset($r);
        foreach ($sections as $s) {
            $label = $s['grade'] . 'º ano ' . ['MANHA' => 'manhã', 'TARDE' => 'tarde', 'NOITE' => 'noite'][$s['period']];
            if ($s['saltos'] !== []) { $warnings[] = "{$label}: a numeração da classificação tem salto(s): " . implode(', ', array_slice($s['saltos'], 0, 5)) . '.'; }
            if ($s['sem_classificacao'] > 0) { $warnings[] = "{$label}: {$s['sem_classificacao']} linha(s) sem número de classificação (serão gravadas só com inscrição e nome)."; }
            if ($s['fora_de_ordem']) { $warnings[] = "{$label}: há classificado depois de linhas de reserva. Confira o destaque amarelo no arquivo."; }
        }
        return ['secoes' => array_values($sections), 'candidatos' => $rows, 'avisos' => $warnings, 'idiomas' => array_keys($languages)];
    }
}
