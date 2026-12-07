<?php /** Admin → Sincronização */
$dt = static fn(?string $v): string => $v ? date('d/m/Y H:i', strtotime($v)) : '—';
$home = $baseUrl . '/admin/sincronizacao'; ?>
<h1 class="h4 mb-3">Sincronização com a planilha</h1>
<?php if (!$conectada): ?><div class="alert alert-warning small">A conta técnica não está conectada (<a href="<?= $e($baseUrl) ?>/admin/conta-tecnica">Admin → Conta técnica</a>). Nenhuma planilha é lida ou escrita enquanto isso.</div><?php endif; ?>
<?php $algumaLigada = (bool) array_filter($abas, static fn(array $a): bool => (int) $a['sheet']['sync_enabled'] === 1); ?>
<?php if ($algumaLigada && $cronAtrasado): ?>
  <div class="alert alert-danger small"><strong>O cron da sincronização não está rodando.</strong>
    <?= $cron === null ? 'O arquivo <code>cron/sync_sheets.php</code> ainda não executou nenhuma vez.' : 'Última execução: ' . $e($dt($cron['started_at'])) . '.' ?>
    No cPanel → Cron Jobs, agende <code>cron/sync_sheets.php</code> a cada <?= $e($cronMinutos) ?> minutos (o comando está no LEIA-ME). Enquanto isso, a leitura só acontece quando um administrador abre esta tela ou usa "Sincronizar agora".</div>
<?php elseif ($cron !== null): ?>
  <p class="small text-muted mb-2">Último cron: <?= $e($dt($cron['started_at'])) ?> (<?= $e($cron['status']) ?>)<?= $cron['summary'] ? ' · ' . $e($cron['summary']) : '' ?><?= $cron['error'] ? ' · <span class="text-danger">' . $e($cron['error']) . '</span>' : '' ?></p>
<?php endif; ?>

<?php if ($abas === []): ?>
  <div class="alert alert-info">Nenhuma aba está sendo acompanhada ainda. Faça uma importação da aba BD em modo <strong>Gravar</strong> (<a href="<?= $e($baseUrl) ?>/admin/importacoes">Admin → Importações</a>): é ela que cria a referência para o sistema saber o que mudou depois.</div>
<?php endif; ?>

<?php foreach ($abas as $a): $s = $a['sheet']; $t = $a['tab']; $y = $a['sync']; $temRef = $a['acompanhados'] + $a['ausentes'] > 0; $lendo = (int) $s['sync_enabled'] === 1; $escrevendo = (int) $s['out_enabled'] === 1; $acao = $home . '/abas/' . $t['id']; ?>
<div class="card mb-3 <?= $y['blocked_reason'] !== null ? 'border-danger' : '' ?>"><div class="card-body">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
      <h2 class="h6 mb-1"><?= $e($s['name']) ?> <span class="text-muted fw-normal">· aba <?= $e($t['tab_title']) ?><?= $a['ano'] ? ' · ano letivo ' . $e($a['ano']) : '' ?></span></h2>
      <div class="small">
        <span class="badge <?= $lendo ? 'text-bg-success' : 'text-bg-secondary' ?>">leitura automática <?= $lendo ? 'ligada' : 'desligada' ?></span>
        <span class="badge <?= $escrevendo ? 'text-bg-success' : 'text-bg-secondary' ?>">escrita na planilha <?= $escrevendo ? 'ligada' : 'desligada' ?></span>
        <span class="badge <?= $y['control_col'] !== null ? 'text-bg-light border' : 'text-bg-warning' ?>">colunas de controle <?= $y['control_col'] !== null ? 'prontas (ID SISTEMA na coluna ' . $e(\App\Google\SheetsClient::colLetter((int) $y['control_col'])) . ')' : 'não preparadas' ?></span>
      </div>
    </div>
    <form method="post" action="<?= $e($acao) ?>/sincronizar"><?= $csrf ?><button class="btn btn-primary btn-sm" <?= $temRef && $conectada ? '' : 'disabled' ?>>Sincronizar agora</button></form>
  </div>
  <?php if ($y['blocked_reason'] !== null): ?><div class="alert alert-danger small mt-3 mb-0"><strong>Leitura suspensa.</strong> <?= $e($y['blocked_reason']) ?></div><?php endif; ?>
  <?php if ($y['last_error'] !== null): ?><div class="alert alert-warning small mt-3 mb-0"><strong>Última tentativa falhou:</strong> <?= $e($y['last_error']) ?></div><?php endif; ?>
  <?php if (!$temRef): ?><div class="alert alert-info small mt-3 mb-0">Esta aba ainda não tem referência. Faça uma importação em modo Gravar (<a href="<?= $e($baseUrl) ?>/admin/importacoes">Admin → Importações</a>).</div><?php endif; ?>
  <div class="row g-2 mt-2 small">
    <div class="col-6 col-md-3"><div class="text-muted">Alunos acompanhados</div><div class="h5 mb-0"><?= $e($a['acompanhados']) ?></div></div>
    <div class="col-6 col-md-3"><div class="text-muted">Aguardando confirmação</div><div class="h5 mb-0"><?= $e($a['ausentes']) ?></div></div>
    <div class="col-6 col-md-3"><div class="text-muted">Na fila de escrita</div><div class="h5 mb-0"><?= $e($a['fila']) ?></div></div>
    <div class="col-6 col-md-3"><div class="text-muted">Última leitura</div><div class="fw-semibold"><?= $e($dt($y['last_read_at'])) ?></div><div class="text-muted">última mudança: <?= $e($dt($y['last_change_at'])) ?></div></div>
  </div>
  <?php if ($a['nao_acompanhadas'] > 0): ?><p class="small text-muted mt-2 mb-0"><?= $e($a['nao_acompanhadas']) ?> linha(s) com nome não viraram ficha (repetidas de outro aluno ou com erro): estão no relatório da última importação e só voltam a ser avaliadas quando forem alteradas na planilha.</p><?php endif; ?>
  <hr>
  <div class="d-flex flex-wrap gap-3 align-items-start">
    <form method="post" action="<?= $e($acao) ?>/leitura"><?= $csrf ?><input type="hidden" name="ligar" value="<?= $lendo ? '0' : '1' ?>">
      <button class="btn btn-sm <?= $lendo ? 'btn-outline-secondary' : 'btn-outline-primary' ?>" <?= $temRef || $lendo ? '' : 'disabled' ?>><?= $lendo ? 'Desligar leitura automática' : 'Ligar leitura automática' ?></button></form>
    <?php if ((int) $s['write_enabled'] === 1): ?>
      <form method="post" action="<?= $e($acao) ?>/colunas" data-confirm="O sistema vai criar na aba (se ainda não existirem) as colunas ID SISTEMA, ÚLTIMA ALTERAÇÃO e ALTERADO POR, à direita dos dados, ocultas e protegidas. Nenhum dado existente é alterado. Continuar?"><?= $csrf ?>
        <button class="btn btn-sm btn-outline-primary" <?= $temRef && $conectada ? '' : 'disabled' ?>><?= $y['control_col'] !== null ? 'Conferir colunas de controle' : 'Preparar colunas de controle' ?></button></form>
      <?php if ($escrevendo): ?>
        <form method="post" action="<?= $e($acao) ?>/escrita"><?= $csrf ?><input type="hidden" name="ligar" value="0"><button class="btn btn-sm btn-outline-secondary">Desligar escrita na planilha</button></form>
      <?php else: ?>
        <form method="post" action="<?= $e($acao) ?>/escrita" class="d-flex flex-wrap align-items-center gap-2"><?= $csrf ?><input type="hidden" name="ligar" value="1">
          <div class="form-check small mb-0"><input class="form-check-input" type="checkbox" name="confirmo" value="1" id="conf<?= $e($t['id']) ?>" required>
            <label class="form-check-label" for="conf<?= $e($t['id']) ?>">Confirmo que só <?= $e($contaTecnica) ?> edita esta planilha</label></div>
          <button class="btn btn-sm btn-outline-primary" <?= $lendo && $y['control_col'] !== null ? '' : 'disabled' ?>>Ligar escrita na planilha</button></form>
      <?php endif; ?>
    <?php else: ?>
      <span class="small text-muted">Planilha cadastrada como somente leitura: o sistema lê, mas nunca escreve nela.</span>
    <?php endif; ?>
  </div>
</div></div>
<?php endforeach; ?>

<h2 class="h6 mt-4" id="conflitos">Conflitos <span class="badge <?= $conflitos === [] ? 'text-bg-secondary' : 'text-bg-danger' ?>"><?= $e(count($conflitos)) ?></span></h2>
<?php if ($conflitos === []): ?><p class="small text-muted">Nenhum conflito. Há conflito quando a mesma coluna do mesmo aluno é alterada na planilha e no sistema antes de uma sincronização: nesse caso nada é sobrescrito e a decisão aparece aqui.</p><?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle small">
  <thead><tr><th>Aluno</th><th>Coluna</th><th>Valor anterior</th><th>No sistema</th><th>Na planilha</th><th>Decisão</th></tr></thead>
  <tbody><?php foreach ($conflitos as $c): ?><tr class="<?= $c['revelado'] ? 'table-warning' : '' ?>">
    <td><?= $e($c['aluno']) ?><div class="text-muted"><?= $e($c['planilha']) ?>, linha <?= $e($c['linha']) ?> · <?= $e($dt($c['quando'])) ?></div></td>
    <td><?= $e($c['coluna']) ?></td><td><?= $e($c['base']) ?></td><td class="fw-semibold"><?= $e($c['sistema']) ?></td><td class="fw-semibold"><?= $e($c['na_planilha']) ?></td>
    <td>
      <form method="post" action="<?= $e($home) ?>/conflitos/<?= $e($c['id']) ?>" class="d-flex flex-wrap gap-1 align-items-center"><?= $csrf ?>
        <input class="form-control form-control-sm w-auto" name="observacao" maxlength="200" placeholder="Observação (opcional)">
        <button class="btn btn-sm btn-outline-primary" name="decisao" value="SISTEMA">Vale o sistema</button>
        <button class="btn btn-sm btn-outline-primary" name="decisao" value="PLANILHA">Vale a planilha</button>
      </form>
      <?php if ($c['mascarado']): ?><form method="post" action="<?= $e($home) ?>/conflitos/<?= $e($c['id']) ?>/ver" class="mt-1"><?= $csrf ?><button class="btn btn-link btn-sm p-0">Mostrar os valores completos (fica registrado)</button></form><?php endif; ?>
    </td></tr><?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<h2 class="h6 mt-4" id="ausentes">Aguardando confirmação: linhas que sumiram da planilha <span class="badge <?= $ausentes === [] ? 'text-bg-secondary' : 'text-bg-warning' ?>"><?= $e(count($ausentes)) ?></span></h2>
<?php if ($ausentes === []): ?><p class="small text-muted">Ninguém. Quando a linha de um aluno acompanhado deixa de existir na aba, o sistema não apaga nada: o aluno aparece aqui para um administrador decidir.</p><?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle small">
  <thead><tr><th>Aluno</th><th>Estava em</th><th>Turma ativa</th><th>Sumiu em</th><th>Decisão</th></tr></thead>
  <tbody><?php foreach ($ausentes as $m): ?><tr>
    <td><?= $e(\App\Security\Masker::name((string) $m['full_name'])) ?></td><td><?= $e($m['sheet_name']) ?>, linha <?= $e($m['row_number']) ?></td><td><?= $e($m['turmas'] ?? '—') ?></td><td><?= $e($dt($m['missing_since'])) ?></td>
    <td><form method="post" action="<?= $e($home) ?>/ausentes/<?= $e($m['id']) ?>" class="d-flex flex-wrap gap-1 align-items-center"><?= $csrf ?>
      <input class="form-control form-control-sm w-auto" name="motivo" maxlength="300" placeholder="Motivo (obrigatório para a lixeira)">
      <button class="btn btn-sm btn-outline-primary" name="decisao" value="MANTER">Manter no sistema</button>
      <button class="btn btn-sm btn-outline-danger" name="decisao" value="LIXEIRA" data-confirm-button="Enviar a ficha deste aluno para a lixeira? (Exclusão lógica: pode ser restaurada por um administrador.)">Enviar para a lixeira</button>
    </form></td></tr><?php endforeach; ?></tbody>
</table></div>
<p class="small text-muted">"Manter no sistema": o aluno continua cadastrado, só deixa de ser acompanhado nesta aba. Se a linha voltar à planilha, ele volta a ser acompanhado sozinho.</p>
<?php endif; ?>

<h2 class="h6 mt-4" id="alteracoes">Alterações feitas direto na planilha <span class="badge text-bg-secondary"><?= $e($totalAlteracoes) ?></span></h2>
<?php if ($alteracoes === []): ?><p class="small text-muted">Nenhuma até agora. Toda edição feita na planilha fora do sistema aparece aqui com linha, coluna, valor anterior e novo (mascarados quando sensíveis) e o último editor informado pelo Google Drive.</p><?php else: ?>
<?php require __DIR__ . '/_alteracoes.php'; ?>
<?php if ($totalAlteracoes > count($alteracoes)): ?><p class="small"><a href="<?= $e($home) ?>/alteracoes">Ver todas as <?= $e($totalAlteracoes) ?></a></p><?php endif; ?>
<?php endif; ?>

<h2 class="h6 mt-4" id="fila">Fila de escrita na planilha</h2>
<p class="small text-muted mb-2">Pendentes: <?= $e((int) ($filaTotais['pendentes'] ?? 0)) ?> · retidos por conflito: <?= $e((int) ($filaTotais['conflitos'] ?? 0)) ?> · com falha: <?= $e((int) ($filaTotais['falhas'] ?? 0)) ?> · já escritos: <?= $e((int) ($filaTotais['enviadas'] ?? 0)) ?></p>
<?php if ($fila !== []): ?>
<div class="table-responsive"><table class="table table-sm align-middle small">
  <thead><tr><th>Aluno</th><th>Colunas</th><th>Situação</th><th>Alterado por</th><th></th></tr></thead>
  <tbody><?php $rot = ['PENDING' => ['aguardando envio', 'text-bg-secondary'], 'FAILED' => ['falhou', 'text-bg-danger'], 'CONFLICT' => ['retido por conflito', 'text-bg-warning']];
  foreach ($fila as $f): ?><tr>
    <td><?= $e($f['aluno']) ?><div class="text-muted"><?= $e($f['planilha']) ?> · <?= $e($dt($f['criado'])) ?></div></td><td><?= $e($f['colunas']) ?></td>
    <td><span class="badge <?= $rot[$f['status']][1] ?>"><?= $e($rot[$f['status']][0]) ?></span><?= $f['tentativas'] > 0 ? ' <span class="text-muted">' . $e($f['tentativas']) . ' tentativa(s)' . ($f['proxima'] ? ', próxima às ' . $e(date('H:i', strtotime($f['proxima']))) : '') . '</span>' : '' ?>
      <?= $f['erro'] ? '<div class="text-danger">' . $e($f['erro']) . '</div>' : '' ?></td>
    <td><?= $e($f['por'] ?? '—') ?></td>
    <td class="text-nowrap"><?php if ($f['status'] !== 'CONFLICT'): ?><form method="post" action="<?= $e($home) ?>/fila/<?= $e($f['id']) ?>" class="d-inline"><?= $csrf ?>
      <?php if ($f['status'] === 'FAILED'): ?><button class="btn btn-sm btn-outline-primary" name="acao" value="reenviar">Tentar de novo</button><?php endif; ?>
      <button class="btn btn-sm btn-outline-secondary" name="acao" value="cancelar" data-confirm-button="Cancelar esta escrita? A alteração feita no sistema será desfeita: volta a valer o que está na planilha.">Cancelar</button></form><?php endif; ?></td>
  </tr><?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<h2 class="h6 mt-4">Últimas sincronizações com mudança</h2>
<?php if ($execucoes === []): ?><p class="small text-muted">Nenhuma ainda. As leituras em que nada mudou não geram registro.</p><?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle small">
  <thead><tr><th>#</th><th>Quando</th><th>Planilha</th><th>Disparo</th><th class="text-end">Alterações externas</th><th class="text-end">Conflitos</th><th class="text-end">Escritas</th><th>Situação</th></tr></thead>
  <tbody><?php $disp = ['CRON' => 'automático', 'MANUAL' => 'manual', 'OPORTUNISTA' => 'ao abrir a tela']; foreach ($execucoes as $x): ?><tr>
    <td><a href="<?= $e($home) ?>/execucoes/<?= $e($x['id']) ?>">#<?= $e($x['id']) ?></a></td><td><?= $e($dt($x['started_at'])) ?></td><td><?= $e($x['sheet_name']) ?></td>
    <td><?= $e($disp[$x['trigger_type']] ?? $x['trigger_type']) ?><?= $x['user_email'] ? ' · ' . $e($x['user_email']) : '' ?></td>
    <td class="text-end"><?= $e($x['external_changes']) ?></td><td class="text-end"><?= $e($x['conflicts']) ?></td><td class="text-end"><?= $e($x['rows_written']) ?></td>
    <td><span class="badge <?= $x['status'] === 'OK' ? 'text-bg-success' : ($x['status'] === 'RUNNING' ? 'text-bg-warning' : 'text-bg-danger') ?>"><?= $e($x['status']) ?></span></td>
  </tr><?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>

<div class="card mt-4"><div class="card-body small">
  <h2 class="h6">Como funciona</h2>
  <ul class="mb-0">
    <li><strong>Referência:</strong> a importação da aba BD em modo Gravar guarda um retrato cifrado de cada linha. A leitura automática compara a planilha com esse retrato e só processa o que mudou.</li>
    <li><strong>Planilha → sistema:</strong> a alteração feita na planilha é aplicada à ficha do aluno com origem "PLANILHA" e fica registrada acima e na auditoria. A autoria vem do Google Drive; quando o último editor é <?= $e($contaTecnica) ?>, a pessoa não pode ser identificada (conta compartilhada).</li>
    <li><strong>Linha removida:</strong> ninguém é apagado. O aluno fica aguardando a decisão de um administrador.</li>
    <li><strong>Mudança em massa</strong> (aba trocada, limpa ou reordenada com muitos valores diferentes): nada é aplicado e a leitura fica suspensa até uma importação manual conferida.</li>
    <li><strong>Sistema → planilha:</strong> só com a escrita ligada. O sistema grava o ID SISTEMA de cada linha (coluna oculta e protegida) e envia as alterações feitas nas fichas. Se a mesma coluna mudou dos dois lados, vira conflito e nada é sobrescrito.</li>
    <li>Valores sensíveis (documentos, contatos, endereço, saúde) aparecem mascarados nesta tela e nunca vão para a planilha de logs.</li>
  </ul>
</div></div>
