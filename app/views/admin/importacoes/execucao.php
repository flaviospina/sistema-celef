<?php $x = $exec; $nomes = ['SORTEIO_PDF' => 'Sorteio da SEEDUC', 'BD' => 'Aba BD', 'TURMAS' => 'Listas de turmas', 'SYNC' => 'Sincronização da BD'];
$rotaExec ??= '/admin/importacoes/execucoes'; $rotaVoltar ??= '/admin/importacoes'; $c = $resumo['contagens'] ?? ($cursor['counts'] ?? []);
$rotulos = ['lidas' => 'Linhas com aluno lidas', 'criadas' => 'Fichas/candidatos novos', 'atualizadas' => 'Atualizadas', 'inalteradas' => 'Sem alteração', 'ignoradas' => 'Ignoradas (duplicadas ou na lixeira)',
  'sem_classificacao_ignoradas' => 'Sem classificação (não incluídas)', 'turmas_lidas' => 'Turmas lidas', 'turmas_criadas' => 'Turmas novas', 'turmas_atualizadas' => 'Turmas atualizadas', 'turmas_inalteradas' => 'Turmas sem alteração',
  'matriculas_criadas' => 'Matrículas novas', 'remanejadas' => 'Mudanças de turma (remanejamento)', 'matriculas_encerradas' => 'Matrículas encerradas (desistência/transferência)', 'sumiram' => 'Linhas que sumiram da aba', 'matriculas_atualizadas' => 'Matrículas atualizadas', 'matriculas_inalteradas' => 'Matrículas sem alteração', 'vinculados_por_nome' => 'Ligados à ficha pelo nome',
  'fichas_provisorias' => 'Fichas provisórias (só nome)', 'pendentes' => 'Sem vínculo (homônimos)', 'sem_nome' => 'Linhas sem nome (puladas)', 'erros' => 'Linhas com erro',
  'achados_erro' => 'Achados: erros', 'achados_aviso' => 'Achados: avisos', 'achados_info' => 'Achados: informações']; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
  <h1 class="h4 mb-0"><?= $e($nomes[$x['kind']] ?? $x['kind']) ?> <span class="text-muted">#<?= $e($x['id']) ?></span></h1>
  <a class="btn btn-outline-secondary btn-sm" href="<?= $e($baseUrl . $rotaVoltar) ?>">Voltar</a>
</div>
<p class="small text-muted">
  <span class="badge <?= $x['mode'] === 'WRITE' ? 'text-bg-primary' : 'text-bg-light' ?>"><?= $x['mode'] === 'WRITE' ? 'GRAVAÇÃO' : 'SIMULAÇÃO (nada foi gravado)' ?></span>
  <span class="badge <?= $x['status'] === 'OK' ? 'text-bg-success' : ($x['status'] === 'RUNNING' ? 'text-bg-warning' : 'text-bg-danger') ?>"><?= $e($x['status'] === 'RUNNING' ? 'em andamento' : $x['status']) ?></span>
  · <?= $e($x['sheet_name'] ?? $x['file_name']) ?><?= $x['school_year'] ? ' · ano letivo ' . $e($x['school_year']) : '' ?> · iniciada em <?= $e(date('d/m/Y H:i', strtotime($x['started_at']))) ?> <?= $x['user_email'] ? 'por ' . $e($x['user_email']) : '(automática)' ?>
</p>
<?php if ($x['status'] === 'RUNNING' && $x['kind'] === 'BD' && $cursor !== null): $pct = (int) round(100 * ($cursor['offset'] - 1) / max(1, (int) ($cursor['total'] ?? 1))); ?>
  <div class="alert alert-warning">
    <div class="mb-2">Importação em partes: <?= $e($cursor['offset'] - 1) ?> de <?= $e($cursor['total'] ?? '?') ?> linhas processadas.</div>
    <progress class="celef-progress d-block w-100 mb-2" value="<?= $pct ?>" max="100" aria-label="Andamento da importação"><?= $pct ?>%</progress>
    <form method="post" action="<?= $e($baseUrl) ?>/admin/importacoes/execucoes/<?= $e($x['id']) ?>/continuar" data-auto-submit="1500"><?= $csrf ?><button class="btn btn-primary btn-sm">Continuar</button> <span class="small text-muted"><?= $pct ?>% — a próxima parte começa sozinha em instantes. Se a tela não avançar em alguns segundos, clique em <strong>Continuar</strong> (repita até concluir).</span></form>
  </div>
<?php endif; ?>
<?php if ($x['kind'] === 'SYNC'): $c += ['_ext' => (int) $x['external_changes'], '_conf' => (int) $x['conflicts'], '_escr' => (int) $x['rows_written']];
  $rotulos += ['_ext' => 'Alterações feitas na planilha', '_conf' => 'Conflitos', '_escr' => 'Escritas do sistema na planilha (linhas e IDs)']; endif; ?>
<?php if ($x['log_excerpt']): ?><div class="alert alert-danger small"><?= $e($x['log_excerpt']) ?></div><?php endif; ?>
<div class="row g-2 mb-3">
  <?php foreach ($c as $k => $v): if (!isset($rotulos[$k])) continue; ?>
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><?= $e($rotulos[$k]) ?></div><div class="h5 mb-0"><?= $e($v) ?></div></div></div></div>
  <?php endforeach; ?>
</div>
<?php if (!empty($resumo['secoes'])): $per = ['MANHA' => 'Manhã', 'TARDE' => 'Tarde', 'NOITE' => 'Noite']; ?>
<div class="table-responsive mb-3"><table class="table table-sm"><thead><tr><th>Ano</th><th>Período</th><th class="text-end">Classificados</th><th class="text-end">Reserva</th><th class="text-end">Sem classificação</th></tr></thead><tbody>
  <?php foreach ($resumo['secoes'] as $s): ?><tr><td><?= $e($s['ano']) ?>º</td><td><?= $e($per[$s['periodo']] ?? $s['periodo']) ?></td><td class="text-end"><?= $e($s['classificados']) ?></td><td class="text-end"><?= $e($s['reserva']) ?></td><td class="text-end"><?= $e($s['sem_classificacao']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<p><a class="btn btn-outline-primary btn-sm" href="<?= $e($baseUrl) ?>/candidatos?ano=<?= $e($x['school_year']) ?>">Ver candidatos de <?= $e($x['school_year']) ?></a></p>
<?php endif; ?>
<?php if ($x['kind'] === 'TURMAS' && $x['mode'] === 'WRITE'): ?><p><a class="btn btn-outline-primary btn-sm" href="<?= $e($baseUrl) ?>/admin/importacoes/vinculos">Conferir vínculos por nome</a></p><?php endif; ?>
<?php if ($x['mode'] === 'DRY_RUN' && $x['status'] === 'OK'): ?><div class="alert alert-info py-2 small">Esta foi uma simulação. Se o relatório abaixo estiver aceitável, volte a Importações, marque a caixa de confirmação e use <strong>Gravar</strong>.</div><?php endif; ?>

<h2 class="h6">Inconsistências encontradas</h2>
<?php if ($porCodigo === []): ?><p class="text-success small">Nenhuma inconsistência.</p><?php else: ?>
<?php $nErro = 0; $nAviso = 0; $nInfo = 0; foreach ($porCodigo as $g) { if ($g['severity'] === 'ERRO') { $nErro += (int) $g['n']; } elseif ($g['severity'] === 'AVISO') { $nAviso += (int) $g['n']; } else { $nInfo += (int) $g['n']; } }
$urlExec = $baseUrl . $rotaExec . '/' . $x['id']; ?>
<?php if ($x['status'] !== 'RUNNING'): ?>
<div class="alert <?= $nErro > 0 ? 'alert-danger' : 'alert-light border' ?> py-2 small">
  <?php if ($nErro > 0): ?><strong><?= $e($nErro) ?> linha(s) com erro não foram importadas.</strong> Veja os itens em vermelho abaixo.<?php else: ?><strong>Nenhum erro: todas as linhas com aluno foram importadas.</strong><?php endif; ?>
  <?php if ($nAviso > 0): ?> Os <?= $e($nAviso) ?> avisos apontam dados da <strong>planilha</strong> que merecem correção na origem; não impedem o uso do sistema e somem do relatório quando a planilha for corrigida e importada de novo.<?php endif; ?>
  <?php if ($nInfo > 0): ?> As <?= $e($nInfo) ?> informações são só registro do que foi feito.<?php endif; ?>
</div>
<?php endif; ?>
<div class="table-responsive mb-2"><table class="table table-sm align-middle small">
  <thead><tr><th>Tipo</th><th class="text-end">Qtde.</th><th>O que significa</th><th>O que fazer</th></tr></thead>
  <tbody><?php foreach ($porCodigo as $g): $d = $catalogo[$g['code']] ?? [$g['code'], '', '']; ?>
    <tr class="<?= $filtro['codigo'] === $g['code'] ? 'table-active' : '' ?>">
      <td class="text-nowrap"><span class="badge <?= $g['severity'] === 'ERRO' ? 'text-bg-danger' : ($g['severity'] === 'AVISO' ? 'text-bg-warning' : 'text-bg-secondary') ?>"><?= $e($g['severity']) ?></span>
        <a href="<?= $e($urlExec) ?>?codigo=<?= $e($g['code']) ?>" title="Ver só este tipo (<?= $e($g['code']) ?>)"><?= $e($d[0]) ?></a></td>
      <td class="text-end fw-semibold"><?= $e($g['n']) ?></td><td><?= $e($d[1]) ?></td><td><?= $e($d[2]) ?></td>
    </tr><?php endforeach; ?></tbody>
</table></div>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
  <a class="btn btn-outline-primary btn-sm" href="<?= $e($urlExec) ?>/exportar<?= $filtro['codigo'] !== '' ? '?codigo=' . $e($filtro['codigo']) : '' ?>">Baixar <?= $filtro['codigo'] !== '' ? 'este tipo' : 'a lista completa' ?> (CSV)</a>
  <span class="small text-muted">para corrigir na planilha: traz o número da linha, o nome abreviado e o que fazer. O download fica registrado na auditoria.</span>
  <?php if ($filtro['codigo'] !== '' || $filtro['gravidade'] !== ''): ?><a class="small ms-2" href="<?= $e($urlExec) ?>">limpar filtro</a><?php endif; ?>
</div>
<div class="table-responsive"><table class="table table-sm align-middle">
  <thead><tr><th>Gravidade</th><th>Tipo</th><th>Linha</th><th>Descrição</th></tr></thead>
  <tbody><?php foreach ($achados as $a): ?><tr><td><span class="badge <?= $a['severity'] === 'ERRO' ? 'text-bg-danger' : ($a['severity'] === 'AVISO' ? 'text-bg-warning' : 'text-bg-secondary') ?>"><?= $e($a['severity']) ?></span></td>
    <td class="small"><?= $e($a['code']) ?></td><td class="small"><?= $e($a['row_number'] ?? '—') ?></td><td class="small"><?= $e($a['message']) ?></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php $pags = (int) ceil($totalAchados / $porPagina); if ($pags > 1): ?><nav><ul class="pagination pagination-sm flex-wrap">
  <?php for ($p = max(1, $pagina - 5); $p <= min($pags, $pagina + 5); $p++): ?><li class="page-item <?= $p === $pagina ? 'active' : '' ?>"><a class="page-link" href="<?= $e($baseUrl . $rotaExec) ?>/<?= $e($x['id']) ?>?<?= $e(http_build_query(array_filter($filtro) + ['pagina' => $p])) ?>"><?= $p ?></a></li><?php endfor; ?>
</ul></nav><?php endif; ?>
<p class="small text-muted"><?= $e($totalAchados) ?> registro(s). Nomes aparecem abreviados; nenhum documento é exibido aqui.</p>
<?php endif; ?>
