<?php /** tabela de alterações externas (usada no painel e na lista completa) */ ?>
<div class="table-responsive"><table class="table table-sm align-middle small">
  <thead><tr><th>Detectada em</th><th>Planilha</th><th>Linha</th><th>Aluno</th><th>Coluna</th><th>De</th><th>Para</th><th>Último editor (Drive)</th></tr></thead>
  <tbody><?php foreach ($alteracoes as $x): ?><tr>
    <td class="text-nowrap"><?= $e(date('d/m/Y H:i', strtotime($x['detected_at']))) ?></td><td><?= $e($x['sheet_name']) ?></td><td><?= $e($x['row_number']) ?></td><td><?= $e($x['row_key']) ?></td>
    <td><?= $e($x['column_header']) ?></td><td><?= $e($x['old_value_masked']) ?></td><td><?= $e($x['new_value_masked']) ?></td>
    <td><?php if ($x['drive_user_email'] === null): ?><span class="text-muted">não informado</span><?php else: ?><?= $e($x['drive_user_email']) ?><?= $x['drive_modified_at'] ? ' <span class="text-muted">' . $e(date('d/m H:i', strtotime($x['drive_modified_at']))) . '</span>' : '' ?>
      <?php if (!(int) $x['authorship_identified']): ?><div class="text-muted">conta compartilhada: a pessoa não pode ser identificada</div><?php endif; ?><?php endif; ?></td>
  </tr><?php endforeach; ?></tbody>
</table></div>
