<?php $per = ['MANHA' => 'Manhã', 'TARDE' => 'Tarde', 'NOITE' => 'Noite']; $qs = static fn(array $extra = []) => http_build_query(array_filter($extra + $filtros, static fn($v) => $v !== '' && $v !== null)); ?>
<h1 class="h4 mb-2">Candidatos do sorteio</h1>
<p class="text-muted small">Lista enviada pela Secretaria de Educação (SEEDUC). Finalidade: convocar os classificados e a reserva e acompanhar quem efetivou a matrícula.</p>
<?php if ($anos === []): ?><div class="alert alert-info">Nenhum sorteio importado ainda. Um administrador importa o PDF em Admin → Importações.</div><?php else: ?>
<details class="mb-3"><summary class="small">Resumo por ano e período</summary>
  <div class="table-responsive mt-2"><table class="table table-sm"><thead><tr><th>Ano</th><th>Período</th><th class="text-end">Classificados</th><th class="text-end">Reserva</th><th class="text-end">Convocados</th><th class="text-end">Matriculados</th></tr></thead><tbody>
  <?php foreach ($resumo as $r): ?><tr><td><?= $e($r['grade']) ?>º</td><td><?= $e($per[$r['period']] ?? $r['period']) ?></td><td class="text-end"><?= $e($r['classificados']) ?></td><td class="text-end"><?= $e($r['reserva']) ?></td><td class="text-end"><?= $e($r['convocados']) ?></td><td class="text-end"><?= $e($r['matriculados']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div></details>
<form class="row g-2 mb-3" method="get" action="<?= $e($baseUrl) ?>/candidatos">
  <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="ano" aria-label="Ano letivo"><?php foreach ($anos as $a): ?><option <?= $filtros['ano'] === $a ? 'selected' : '' ?>><?= $e($a) ?></option><?php endforeach; ?></select></div>
  <div class="col-6 col-md-1"><select class="form-select form-select-sm" name="serie" aria-label="Ano escolar"><option value="">Ano</option><?php for ($g = 1; $g <= 9; $g++): ?><option value="<?= $g ?>" <?= (string) $filtros['serie'] === (string) $g ? 'selected' : '' ?>><?= $g ?>º</option><?php endfor; ?></select></div>
  <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="periodo" aria-label="Período"><option value="">Período</option><?php foreach ($per as $k => $v): ?><option value="<?= $e($k) ?>" <?= $filtros['periodo'] === $k ? 'selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></div>
  <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="lista" aria-label="Lista"><option value="">Lista</option><option value="CLASSIFICADO" <?= $filtros['lista'] === 'CLASSIFICADO' ? 'selected' : '' ?>>Classificados</option><option value="RESERVA" <?= $filtros['lista'] === 'RESERVA' ? 'selected' : '' ?>>Reserva</option></select></div>
  <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="situacao" aria-label="Situação"><option value="">Situação</option><?php foreach ($situacoes as $k => $v): ?><option value="<?= $e($k) ?>" <?= $filtros['situacao'] === $k ? 'selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></div>
  <div class="col-6 col-md-3"><div class="input-group input-group-sm"><input class="form-control" name="q" value="<?= $e($filtros['q']) ?>" placeholder="Nome ou nº de inscrição"><button class="btn btn-outline-primary">Buscar</button></div></div>
</form>
<div class="table-responsive"><table class="table table-sm table-hover align-middle">
  <thead><tr><th>Ano</th><th>Período</th><th>Lista</th><th class="text-end">Class.</th><th class="text-end">Inscrição</th><th>Nome</th><th>Situação</th></tr></thead>
  <tbody>
  <?php foreach ($linhas as $l): ?>
    <tr>
      <td><?= $e($l['grade']) ?>º</td><td><?= $e($per[$l['period']] ?? $l['period']) ?></td>
      <td><span class="badge <?= $l['list_status'] === 'CLASSIFICADO' ? 'text-bg-warning' : 'text-bg-light' ?>"><?= $l['list_status'] === 'CLASSIFICADO' ? 'classificado' : 'reserva' ?></span></td>
      <td class="text-end"><?= $e($l['classification'] ?? '—') ?></td><td class="text-end"><?= $e($l['inscription_number']) ?></td><td><?= $e($l['full_name']) ?></td>
      <td><?php if ($podeEditar): ?>
        <form method="post" action="<?= $e($baseUrl) ?>/candidatos/<?= $e($l['id']) ?>/situacao" class="d-flex gap-1"><?= $csrf ?><input type="hidden" name="voltar" value="/candidatos?<?= $e($qs(['pagina' => $pagina])) ?>">
          <select class="form-select form-select-sm" name="outcome" aria-label="Situação do candidato"><?php foreach ($situacoes as $k => $v): ?><option value="<?= $e($k) ?>" <?= $l['outcome'] === $k ? 'selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select>
          <button class="btn btn-sm btn-outline-primary">OK</button></form>
      <?php else: ?><?= $e($situacoes[$l['outcome']] ?? $l['outcome']) ?><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if ($linhas === []): ?><tr><td colspan="7" class="text-muted">Nenhum candidato com esses filtros.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?php $pags = (int) ceil($total / $porPagina); if ($pags > 1): ?><nav><ul class="pagination pagination-sm flex-wrap">
  <?php for ($p = max(1, $pagina - 5); $p <= min($pags, $pagina + 5); $p++): ?><li class="page-item <?= $p === $pagina ? 'active' : '' ?>"><a class="page-link" href="<?= $e($baseUrl) ?>/candidatos?<?= $e($qs(['pagina' => $p])) ?>"><?= $p ?></a></li><?php endfor; ?>
</ul></nav><?php endif; ?>
<p class="small text-muted"><?= $e($total) ?> candidato(s).</p>
<?php endif; ?>
