<?php /** Admin → Sincronização → todas as alterações feitas direto na planilha */ ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h1 class="h4 mb-0">Alterações feitas direto na planilha</h1>
  <a class="btn btn-outline-secondary btn-sm" href="<?= $e($baseUrl) ?>/admin/sincronizacao">Voltar</a>
</div>
<p class="small text-muted"><?= $e($total) ?> registro(s), do mais recente para o mais antigo. O "último editor" é o que o Google Drive informa para o arquivo no momento da leitura; quando é <?= $e($contaTecnica) ?>, a pessoa não pode ser identificada.</p>
<?php if ($alteracoes === []): ?><p class="text-muted">Nenhuma alteração registrada.</p><?php else: require __DIR__ . '/_alteracoes.php'; endif; ?>
<?php $pags = (int) ceil($total / $porPagina); if ($pags > 1): ?><nav><ul class="pagination pagination-sm flex-wrap">
  <?php for ($p = max(1, $pagina - 5); $p <= min($pags, $pagina + 5); $p++): ?><li class="page-item <?= $p === $pagina ? 'active' : '' ?>"><a class="page-link" href="<?= $e($baseUrl) ?>/admin/sincronizacao/alteracoes?pagina=<?= $p ?>"><?= $p ?></a></li><?php endfor; ?>
</ul></nav><?php endif; ?>
