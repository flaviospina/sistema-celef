<?php
// cron/sync_sheets.php — sincronização contínua da aba BD: lê o que mudou na planilha, registra alteração externa,
// linhas que sumiram e conflitos, e (se a escrita estiver ligada) envia a fila do sistema para a planilha.
// cPanel → Cron Jobs (a cada 5 min):  */5 * * * *  /usr/local/bin/php /home/<usuario>/<dominio>/cron/sync_sheets.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use App\Cron\JobRunner;
use App\Google\GoogleOAuthToken;
use App\Sync\BdSync;

exit(JobRunner::run('sync_sheets', static function (int $deadline): string {
    if (!GoogleOAuthToken::isConnected()) {
        return 'Conta técnica não conectada: nada a fazer.';
    }
    $parts = [];
    foreach (BdSync::tabs() as $t) {
        if ((int) $t['sheet']['sync_enabled'] !== 1) {
            continue;
        }
        if (time() >= $deadline - 8) {
            $parts[] = "{$t['sheet']['name']}: sem tempo nesta execução";
            continue;
        }
        $r = (new BdSync())->cycle($t['sheet'], $t['tab'], $deadline, 'CRON');
        $parts[] = "{$t['sheet']['name']}: " . ($r['status'] === 'UNCHANGED' ? 'sem mudança' : mb_strtolower($r['status']) . ' — ' . $r['message']);
    }
    return $parts === [] ? 'Nenhuma aba com leitura automática ligada.' : implode(' | ', $parts);
}));
