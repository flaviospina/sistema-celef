<div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
  <h1 class="h4 mb-0">Vínculos por nome</h1>
  <a class="btn btn-outline-secondary btn-sm" href="<?= $e($baseUrl) ?>/admin/importacoes">Voltar</a>
</div>
<p class="text-muted small">A planilha de turmas só traz o nome do aluno. Cada linha abaixo é uma matrícula que o sistema ligou a uma ficha <strong>porque o nome é igual</strong>. Confira e confirme. Enquanto não for confirmado, o vínculo aparece como pendente em todo o sistema.</p>
<?php if ($total === 0): ?><div class="alert alert-success">Nenhum vínculo pendente.</div><?php else: ?>
<div class="alert alert-info py-2 small"><?= $e($total) ?> pendente(s)<?= $provisorias > 0 ? ', sendo ' . $e($provisorias) . ' de ficha provisória (só o nome). Essas só podem ser confirmadas depois que a importação da BD completar a ficha.' : '.' ?></div>
<form method="post" action="<?= $e($baseUrl) ?>/admin/importacoes/vinculos/confirmar"><?= $csrf ?>
  <div class="d-flex flex-wrap gap-2 mb-2">
    <button class="btn btn-primary btn-sm">Confirmar os marcados</button>
    <button class="btn btn-outline-primary btn-sm" name="todos" value="1" data-confirm-button="Confirmar todos os vínculos pendentes que têm ficha completa?">Confirmar todos com ficha completa</button>
  </div>
  <div class="table-responsive"><table class="table table-sm align-middle">
    <thead><tr><th></th><th>Turma</th><th>Nº</th><th>Nome na lista e na ficha</th><th>Ficha</th><th>Nasc.</th><th>CPF</th><th>Escola</th></tr></thead>
    <tbody>
    <?php foreach ($linhas as $l): ?>
      <tr class="<?= $l['is_stub'] ? 'table-warning' : '' ?>">
        <td><?php if (!$l['is_stub']): ?><input class="form-check-input" type="checkbox" name="ids[]" value="<?= $e($l['id']) ?>" aria-label="confirmar"><?php endif; ?></td>
        <td><?= $e($l['class_code']) ?></td><td><?= $e($l['roll_number'] ?? '—') ?></td><td><?= $e($l['full_name']) ?></td>
        <td><?= $l['is_stub'] ? '<span class="badge text-bg-warning">provisória</span>' : '<span class="badge text-bg-success">completa</span>' ?></td>
        <td class="small"><?= $e($l['birth_year'] ?? '—') ?></td><td class="small celef-mascarado"><?= $e($l['cpf_masked'] ?? '—') ?></td><td class="small"><?= $e($l['origin_school'] ?? '—') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</form>
<?php $pags = (int) ceil($total / $porPagina); if ($pags > 1): ?><nav><ul class="pagination pagination-sm flex-wrap"><?php for ($p = 1; $p <= $pags; $p++): ?><li class="page-item <?= $p === $pagina ? 'active' : '' ?>"><a class="page-link" href="<?= $e($baseUrl) ?>/admin/importacoes/vinculos?pagina=<?= $p ?>"><?= $p ?></a></li><?php endfor; ?></ul></nav><?php endif; ?>
<?php endif; ?>
