<?php
// tools/gen_assets.php — gera app/asset-manifest.php (impressão digital dos estáticos próprios de public/)
// Uso: php tools/gen_assets.php            (grava o arquivo)
//      php tools/gen_assets.php --check    (só confere; sai com 1 se estiver desatualizado)
// Rodar sempre que public/assets/css/app.css ou public/assets/js/app.js mudarem. O teste da fase confere.
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_PATH', APP_ROOT . '/app');
define('APP_VERSION', 'gen');
require APP_PATH . '/Assets.php';

$files = ['assets/css/app.css', 'assets/js/app.js'];
$out = "<?php\n// app/asset-manifest.php — GERADO por tools/gen_assets.php; não editar à mão.\n"
     . "// Impressão digital dos arquivos de public/ que pertencem a esta versão (ver App\\Assets).\n"
     . "declare(strict_types=1);\n\nreturn [\n";
foreach ($files as $f) {
    $content = file_get_contents(APP_ROOT . '/public/' . $f);
    if ($content === false) {
        fwrite(STDERR, "Arquivo ausente: public/{$f}\n");
        exit(2);
    }
    $out .= "    '" . $f . "' => '" . App\Assets::fingerprint($content) . "',\n";
}
$out .= "];\n";

$target = APP_PATH . '/asset-manifest.php';
if (in_array('--check', $argv, true)) {
    $same = is_file($target) && file_get_contents($target) === $out;
    echo $same ? "asset-manifest.php em dia\n" : "asset-manifest.php DESATUALIZADO: rode php tools/gen_assets.php\n";
    exit($same ? 0 : 1);
}
file_put_contents($target, $out);
echo "Gravado {$target}\n";
