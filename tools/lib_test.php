<?php
// tools/lib_test.php — utilitários compartilhados pelos roteiros de teste (navegador simulado com cURL + contadores)
declare(strict_types=1);

$GLOBALS['pass'] = 0; $GLOBALS['fail'] = 0;
function ok(bool $c, string $l, string $x = ''): void { if ($c) { $GLOBALS['pass']++; echo "  ✔ $l\n"; } else { $GLOBALS['fail']++; echo "  ✘ $l $x\n"; } }
function finish(): never { echo "\nRESULTADO: {$GLOBALS['pass']} ok, {$GLOBALS['fail']} falhas\n"; exit($GLOBALS['fail'] === 0 ? 0 : 1); }

final class Browser
{
    public string $jar; public string $lastUrl = ''; public int $status = 0; public string $body = ''; public string $headers = '';
    public function __construct(public string $base, public string $mockDir, public string $ua = 'TesteCELEF/1.0') { $this->jar = (string) tempnam('/dev/shm', 'jar'); }

    public function req(string $method, string $url, array $post = [], bool $follow = true, array $hdr = []): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 10, CURLOPT_USERAGENT => $this->ua, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 60]);
        if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
        $r = (string) curl_exec($ch);
        $this->status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $this->lastUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE); $this->headers = substr($r, 0, $hs); $this->body = substr($r, $hs); curl_close($ch);
        return $this->body;
    }
    public function get(string $path): string { return $this->req('GET', $this->base . $path); }
    public function post(string $path, array $data = []): string { $data['_csrf'] = $this->csrf(); return $this->req('POST', $this->base . $path, $data, true, ['Origin: ' . preg_replace('~^(https?://[^/]+).*~', '$1', $this->base)]); }
    /** POST multipart/form-data com um arquivo (conteúdo em memória). */
    public function upload(string $path, array $data, string $field, string $fileName, string $bytes, string $mime = 'application/pdf'): string
    {
        $data['_csrf'] = $this->csrf();
        $data[$field] = new CURLStringFile($bytes, $fileName, $mime);
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 10,
            CURLOPT_USERAGENT => $this->ua, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['Origin: ' . preg_replace('~^(https?://[^/]+).*~', '$1', $this->base), 'Expect:'], CURLOPT_TIMEOUT => 60, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $data]);
        $r = (string) curl_exec($ch);
        $this->status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $this->lastUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE); $this->headers = substr($r, 0, $hs); $this->body = substr($r, $hs); curl_close($ch);
        return $this->body;
    }
    public function csrf(): string { return preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $this->body, $m) ? $m[1] : ''; }
    public function has(string $needle): bool { return str_contains($this->body, $needle); }
    /** Texto dos alertas (mensagens flash) da página atual. */
    public function alerts(): string { preg_match_all('~<div class="alert[^"]*"[^>]*>(.*?)</div>~s', $this->body, $m); return html_entity_decode(trim(strip_tags(implode(' | ', $m[1])))); }

    /** Faz o que o JS da página-ponte (retorno.css) faria. */
    public function forwardCallback(): void
    {
        if (!preg_match_all('~^Location:\s*(\S*retorno\.css[#?]\S+)~mi', $this->headers, $m)) { return; }
        $loc = end($m[1]);
        parse_str(str_contains($loc, '#') ? substr($loc, strpos($loc, '#') + 1) : (string) parse_url($loc, PHP_URL_QUERY), $q);
        $this->req('GET', $this->base . '/auth/google/callback?' . http_build_query(array_intersect_key($q, array_flip(['code', 'state', 'error']))));
    }
    public function setGoogleUser(array $user): void { @mkdir($this->mockDir, 0700, true); file_put_contents($this->mockDir . '/user.json', json_encode($user)); }
    public function login(array $user): string
    {
        $this->setGoogleUser($user); $this->get('/login'); $this->post('/login/google'); $this->forwardCallback();
        if (str_contains($this->lastUrl, '/privacidade/aceite')) { $this->post('/privacidade/aceite', ['ciente' => '1']); }
        return $this->body;
    }
}

/** CPF válido a partir de 9 dígitos (calcula os dois verificadores). Só para dados de teste. */
function test_cpf(string $base9): string
{
    $d = $base9;
    foreach ([10, 11] as $w) { $sum = 0; foreach (str_split($d) as $i => $c) { $sum += (int) $c * ($w - $i); } $r = ($sum * 10) % 11; $d .= $r === 10 ? '0' : (string) $r; }
    return $d;
}

/**
 * PDF sintético no formato do "Classificados no sorteio" (para testes; o arquivo real da SEEDUC nunca entra no repositório).
 * Uma página por seção: cabeçalho à direita (idioma + "1º Ano - Manhã"), título, "CLASSIFICAÇÃO | INSCRIÇÃO | NOME",
 * linhas com fundo amarelo para classificados e um rótulo lateral girado.
 * @param list<array{grade:int,period:string,rows:list<array{0:?int,1:int,2:string,3:bool}>}> $sections
 */
function test_lottery_pdf(array $sections, string $language = 'Inglês'): string
{
    $w = static fn(string $s): string => '(' . addcslashes((string) mb_convert_encoding($s, 'Windows-1252', 'UTF-8'), "\\()") . ')';
    $streams = [];
    foreach ($sections as $sec) {
        $c = "BT /F1 9 Tf 1 0 0 1 480 800 Tm {$w($language)} Tj ET\n";
        $c .= "BT /F1 9 Tf 1 0 0 1 455 788 Tm {$w($sec['grade'] . 'º Ano - ' . $sec['period'])} Tj ET\n";
        $c .= "BT /F1 12 Tf 1 0 0 1 220 760 Tm {$w($sec['grade'] . 'º ANO - ' . mb_strtoupper($sec['period']))} Tj ET\n";
        $c .= "BT /F1 9 Tf 1 0 0 1 60 740 Tm {$w('CLASSIFICAÇÃO')} Tj 1 0 0 1 160 740 Tm {$w('INSCRIÇÃO')} Tj 1 0 0 1 330 740 Tm {$w('NOME')} Tj ET\n";
        $c .= "BT /F1 8 Tf 0 1 -1 0 40 500 Tm {$w('CLASSIFICADOS PELO SORTEIO')} Tj ET\n";
        foreach ($sec['rows'] as $i => [$class, $insc, $name, $yellow]) {
            $y = 720 - 14 * $i;
            if ($yellow) { $c .= "q 1 1 0 rg 50 " . ($y - 3) . " 500 13 re f Q\n"; }
            $c .= 'BT /F1 9 Tf ';
            if ($class !== null) { $c .= "1 0 0 1 " . (95 - 2 * strlen((string) $class)) . " {$y} Tm {$w((string) $class)} Tj "; }
            $c .= "1 0 0 1 " . (185 - 2 * strlen((string) $insc)) . " {$y} Tm {$w((string) $insc)} Tj 1 0 0 1 250 {$y} Tm {$w($name)} Tj ET\n";
        }
        $streams[] = (string) gzcompress($c);
    }
    $objs = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
    $kids = [];
    foreach ($streams as $i => $st) {
        $page = 4 + 2 * $i; $content = $page + 1; $kids[] = "{$page} 0 R";
        $objs[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$content} 0 R >>";
        $objs[$content] = '<< /Length ' . strlen($st) . " /Filter /FlateDecode >>\nstream\n{$st}\nendstream";
    }
    $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
    ksort($objs);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $offsets = [];
    foreach ($objs as $n => $o) { $offsets[$n] = strlen($pdf); $pdf .= "{$n} 0 obj\n{$o}\nendobj\n"; }
    $xref = strlen($pdf); $max = max(array_keys($objs));
    $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
    for ($n = 1; $n <= $max; $n++) { $pdf .= sprintf("%010d 00000 n \n", $offsets[$n]); }
    return $pdf . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}
