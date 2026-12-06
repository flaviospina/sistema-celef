<?php
// app/Assets.php — arquivos estáticos próprios (public/assets): endereço com versão e conferência de publicação
declare(strict_types=1);

namespace App;

/**
 * A pasta public/ é publicada à mão, separada de app/. Se só app/ for atualizada, as telas novas passam a
 * depender de um app.js antigo e recursos param sem erro visível (ex.: importação em partes que não continua).
 * Esta classe resolve dois pontos:
 *  - url(): o "?v=" leva a data de modificação do arquivo, então o navegador busca a cópia nova assim que ela
 *    é publicada (os estáticos têm validade de 7 dias no .htaccess);
 *  - outdated(): compara o que está em public/ com app/asset-manifest.php (gerado por tools/gen_assets.php)
 *    e devolve os arquivos que não são os desta versão — usado no aviso da área administrativa e no /status.
 */
final class Assets
{
    /** @var array<string,string>|null */
    private static ?array $manifest = null;

    /** Pasta pública real: a do index.php em execução; no cron/CLI, <raiz>/public. */
    public static function publicDir(): string
    {
        $dir = dirname((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
        return $dir !== '' && is_dir($dir . '/assets') ? $dir : APP_ROOT . '/public';
    }

    /** Endereço de um arquivo de public/ com versão. Ex.: url($baseUrl, 'assets/js/app.js'). */
    public static function url(string $baseUrl, string $path): string
    {
        $mtime = @filemtime(self::publicDir() . '/' . $path);
        return rtrim($baseUrl, '/') . '/' . $path . '?v=' . APP_VERSION . ($mtime ? '.' . base_convert((string) $mtime, 10, 36) : '');
    }

    /** Impressão digital do conteúdo, indiferente a fim de linha (FTP em modo texto troca LF por CRLF). */
    public static function fingerprint(string $content): string
    {
        return hash('sha256', str_replace("\r", '', $content));
    }

    /** @return array<string,string> caminho relativo a public/ → impressão digital esperada nesta versão */
    public static function manifest(): array
    {
        if (self::$manifest === null) {
            $file = APP_PATH . '/asset-manifest.php';
            $data = is_file($file) ? require $file : [];
            self::$manifest = is_array($data) ? $data : [];
        }
        return self::$manifest;
    }

    /** @return list<string> arquivos de public/ ausentes ou diferentes dos desta versão */
    public static function outdated(): array
    {
        $bad = [];
        foreach (self::manifest() as $path => $expected) {
            $content = @file_get_contents(self::publicDir() . '/' . $path);
            if ($content === false || !hash_equals($expected, self::fingerprint($content))) {
                $bad[] = 'public/' . $path;
            }
        }
        return $bad;
    }
}
