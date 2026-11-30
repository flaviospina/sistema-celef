<?php $per = ['MANHA' => 'Manhã', 'TARDE' => 'Tarde', 'NOITE' => 'Noite']; $tc = 0; $tr = 0; $ts = 0; foreach ($dados['secoes'] as $s) { $tc += $s['classificados']; $tr += $s['reserva']; $ts += $s['sem_classificacao']; } ?>
<h1 class="h4 mb-2">Conferência do sorteio</h1>
<p class="text-muted small">Arquivo: <strong><?= $e($arquivo) ?></strong>. Nada foi gravado ainda. Compare os totais abaixo com o documento da SEEDUC e só então confirme.</p>
<?php if ($jaImportado): ?><div class="alert alert-info py-2 small">Este mesmo arquivo já foi importado em <?= $e(date('d/m/Y H:i', strtotime($jaImportado))) ?>. Importar de novo não duplica: só atualiza o que mudou e preserva a situação de cada candidato.</div><?php endif; ?>
<div class="row g-3 mb-3">
  <?php foreach ([['Candidatos lidos', count($dados['candidatos'])], ['Classificados pelo sorteio', $tc], ['Cadastro reserva', $tr], ['Sem nº de classificação', $ts]] as [$t, $v]): ?>
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><?= $e($t) ?></div><div class="h4 mb-0"><?= $e($v) ?></div></div></div></div>
  <?php endforeach; ?>
</div>
<?php foreach ($dados['avisos'] as $a): ?><div class="alert alert-warning py-2 small mb-2"><?= $e($a) ?></div><?php endforeach; ?>
<div class="table-responsive"><table class="table table-sm align-middle">
  <thead><tr><th>Ano</th><th>Período</th><th>Idioma</th><th class="text-end">Classificados</th><th class="text-end">Reserva</th><th class="text-end">Sem classificação</th><th class="text-end">Total</th></tr></thead>
  <tbody>
  <?php foreach ($dados['secoes'] as $s): ?>
    <tr><td><?= $e($s['grade']) ?>º</td><td><?= $e($per[$s['period']] ?? $s['period']) ?></td><td><?= $e($s['language'] ?? '—') ?></td>
      <td class="text-end"><?= $e($s['classificados']) ?></td><td class="text-end"><?= $e($s['reserva']) ?></td><td class="text-end"><?= $e($s['sem_classificacao']) ?></td><td class="text-end fw-semibold"><?= $e($s['classificados'] + $s['reserva']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot><tr class="fw-semibold"><td colspan="3">Total</td><td class="text-end"><?= $e($tc) ?></td><td class="text-end"><?= $e($tr) ?></td><td class="text-end"><?= $e($ts) ?></td><td class="text-end"><?= $e($tc + $tr) ?></td></tr></tfoot>
</table></div>
<form method="post" action="<?= $e($baseUrl) ?>/admin/importacoes/sorteio/<?= $e($token) ?>/gravar" class="card"><div class="card-body"><?= $csrf ?>
  <div class="row g-3 align-items-end">
    <div class="col-md-3"><label class="form-label" for="school_year">Ano letivo do sorteio</label><input class="form-control" type="number" id="school_year" name="school_year" value="<?= $e($anoSugerido) ?>" min="2020" max="2100" required></div>
    <div class="col-md-9">
      <?php if ($ts > 0): ?><div class="form-check"><input class="form-check-input" type="checkbox" id="inc" name="incluir_sem_classificacao" value="1" checked>
        <label class="form-check-label" for="inc">Incluir as <?= $e($ts) ?> linha(s) sem número de classificação, como cadastro reserva</label></div>
        <div class="form-text">No arquivo, essas linhas vêm depois da lista numerada, só com inscrição e nome. Desmarque se elas não fizerem parte da reserva.</div><?php endif; ?>
    </div>
  </div>
  <div class="mt-3 d-flex gap-2"><button class="btn btn-primary">Confirmar e gravar candidatos</button><a class="btn btn-outline-secondary" href="<?= $e($baseUrl) ?>/admin/importacoes">Cancelar</a></div>
</div></form>
