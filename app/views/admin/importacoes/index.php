<h1 class="h4 mb-2">Importações</h1>
<p class="text-muted small">Carga de dados para o sistema. Toda importação tem um modo <strong>simulação</strong>, que só gera o relatório de inconsistências, e um modo <strong>gravar</strong>. Cada execução fica registrada na auditoria.</p>
<div class="row g-3 mb-3">
  <?php foreach ([['Alunos', $totais['alunos']], ['Fichas provisórias (só nome)', $totais['provisorias']], ['Turmas', $totais['turmas']], ['Candidatos do sorteio', $totais['candidatos']]] as [$t, $v]): ?>
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><?= $e($t) ?></div><div class="h4 mb-0"><?= $e($v) ?></div></div></div></div>
  <?php endforeach; ?>
</div>
<?php if ($porAno !== []): ?>
<div class="table-responsive mb-3"><table class="table table-sm align-middle mb-1">
  <thead><tr><th>Ano letivo</th><th class="text-end">Turmas</th><th class="text-end">Matrículas ativas</th><th class="text-end">Desistentes</th><th class="text-end">Remanejadas</th><th class="text-end">Transferidas</th></tr></thead>
  <tbody><?php foreach ($porAno as $a): ?><tr><td><?= $e($a['school_year']) ?></td><td class="text-end"><?= $e($a['turmas']) ?></td><td class="text-end fw-semibold"><?= $e((int) $a['ativas']) ?></td>
    <td class="text-end"><?= $e((int) $a['desistentes']) ?></td><td class="text-end"><?= $e((int) $a['remanejadas']) ?></td><td class="text-end"><?= $e((int) $a['transferidas']) ?></td></tr><?php endforeach; ?></tbody>
</table></div>
<p class="small text-muted">O que já está carregado no sistema, por ano letivo<?= $semTurma > 0 ? '. Alunos sem matrícula em nenhuma turma: ' . $e($semTurma) : '' ?>. As telas de Alunos e Turmas chegam na Fase 6.</p>
<?php endif; ?>
<?php if ($pendentesVinculo > 0): ?><div class="alert alert-warning py-2 small">Há <strong><?= $e($pendentesVinculo) ?></strong> matrícula(s) ligada(s) à ficha do aluno só pelo nome, aguardando confirmação. <a href="<?= $e($baseUrl) ?>/admin/importacoes/vinculos">Conferir vínculos</a></div><?php endif; ?>
<?php if (!$conectada): ?><div class="alert alert-warning py-2 small">A conta técnica Google não está conectada: as importações de planilha (itens 2 e 3) não funcionam até conectar em <a href="<?= $e($baseUrl) ?>/admin/conta-tecnica">Conta técnica</a>. O sorteio (item 1) não depende disso.</div><?php endif; ?>

<div class="card mb-3"><div class="card-body">
  <h2 class="h6">1. Sorteio da SEEDUC (PDF)</h2>
  <p class="small text-muted">Envie o PDF "Classificados no sorteio" como a Secretaria manda. O sistema lê as listas por ano e período, separa classificados (destaque amarelo) de cadastro reserva e mostra uma conferência antes de gravar.</p>
  <form method="post" action="<?= $e($baseUrl) ?>/admin/importacoes/sorteio/analisar" enctype="multipart/form-data" class="row g-2 align-items-end"><?= $csrf ?>
    <div class="col-md-8"><label class="form-label small" for="arquivo">Arquivo PDF</label><input class="form-control form-control-sm" type="file" id="arquivo" name="arquivo" accept="application/pdf,.pdf"></div>
    <div class="col-md-4"><button class="btn btn-primary btn-sm w-100">Ler arquivo e conferir</button></div>
    <div class="col-12"><details><summary class="small">O PDF não foi reconhecido? Cole o texto</summary>
      <p class="small text-muted mt-2">Abra o PDF, selecione tudo, copie e cole abaixo. Cada lista deve começar com uma linha como <code>1º ANO - MANHÃ</code>; a linha <code>CADASTRO RESERVA</code> marca onde a reserva começa.</p>
      <textarea class="form-control form-control-sm" name="texto" rows="5" placeholder="1º ANO - MANHÃ&#10;1 957 NOME DO CANDIDATO&#10;…"></textarea>
    </details></div>
  </form>
</div></div>

<div class="card mb-3"><div class="card-body">
  <h2 class="h6">2. Ficha completa dos alunos (aba BD)</h2>
  <p class="small text-muted">Lê a aba <code>BD</code> da planilha CARÔMETRO: dados do aluno, dois responsáveis, pessoas autorizadas a buscar, contato de emergência, questionário de saúde, autorizações, turma e situação. CPF, RG, endereço, telefones e saúde são gravados cifrados. O aluno é identificado pelo CPF; sem CPF válido, pelo e-mail ou por nome e nascimento.</p>
  <?php if ($planilhas === []): ?><p class="small text-danger mb-0">Cadastre a planilha CARÔMETRO em <a href="<?= $e($baseUrl) ?>/admin/planilhas">Planilhas conectadas</a> primeiro.</p><?php else: ?>
  <form method="post" action="<?= $e($baseUrl) ?>/admin/importacoes/bd" class="row g-2 align-items-end"><?= $csrf ?>
    <div class="col-md-4"><label class="form-label small" for="bd_sheet">Planilha</label><select class="form-select form-select-sm" id="bd_sheet" name="sheet_id"><?php foreach ($planilhas as $p): ?><option value="<?= $e($p['id']) ?>" <?= preg_match('/CAR[OÔ]METRO|\bBD\b/iu', (string) $p['name']) ? 'selected' : '' ?>><?= $e($p['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="bd_tab">Aba</label><input class="form-control form-control-sm" id="bd_tab" name="tab" value="BD" maxlength="100"></div>
    <div class="col-md-2"><label class="form-label small" for="bd_year">Ano letivo das turmas</label><input class="form-control form-control-sm" type="number" id="bd_year" name="school_year" value="<?= $e($anoAtual) ?>" min="2020" max="2100"></div>
    <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100" name="modo" value="simular">Simular</button></div>
    <div class="col-md-2"><button class="btn btn-primary btn-sm w-100" name="modo" value="gravar" data-confirm-button="Gravar os dados da BD no sistema?">Gravar</button></div>
    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="bd_ok" name="confirmo" value="1"><label class="form-check-label small" for="bd_ok">Conferi o relatório da simulação e quero gravar (só vale para o botão Gravar).</label></div></div>
  </form><?php endif; ?>
</div></div>

<div class="card mb-3"><div class="card-body">
  <h2 class="h6">3. Listas de turmas (planilha TURMAS)</h2>
  <p class="small text-muted">Lê as abas de ano (<code>1º ANO 2027</code>…), em que as turmas vêm em blocos. Cria as turmas com dia, horário e professor a partir do título de cada bloco e matricula os alunos. Como a lista só tem o nome, o vínculo com a ficha é proposto pelo nome e fica aguardando a sua confirmação; nome sem ficha gera uma ficha provisória.</p>
  <?php if ($planilhas === []): ?><p class="small text-danger mb-0">Cadastre a planilha de turmas em <a href="<?= $e($baseUrl) ?>/admin/planilhas">Planilhas conectadas</a>, com o ano letivo preenchido.</p><?php else: ?>
  <form method="post" action="<?= $e($baseUrl) ?>/admin/importacoes/turmas" class="row g-2 align-items-end"><?= $csrf ?>
    <div class="col-md-8"><label class="form-label small" for="t_sheet">Planilha</label><select class="form-select form-select-sm" id="t_sheet" name="sheet_id"><?php foreach ($planilhas as $p): ?><option value="<?= $e($p['id']) ?>" <?= preg_match('/TURMA/iu', (string) $p['name']) ? 'selected' : '' ?>><?= $e($p['name']) ?><?= $p['school_year'] ? ' (ano letivo ' . $e($p['school_year']) . ')' : ' (sem ano letivo)' ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100" name="modo" value="simular">Simular</button></div>
    <div class="col-md-2"><button class="btn btn-primary btn-sm w-100" name="modo" value="gravar" data-confirm-button="Gravar turmas e matrículas no sistema?">Gravar</button></div>
    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="t_ok" name="confirmo" value="1"><label class="form-check-label small" for="t_ok">Conferi o relatório da simulação e quero gravar (só vale para o botão Gravar).</label></div>
      <div class="form-text">Ordem recomendada: importe a BD antes das turmas. Assim os nomes das listas encontram fichas completas, e não provisórias.</div></div>
  </form><?php endif; ?>
</div></div>

<h2 class="h6">Últimas execuções</h2>
<div class="table-responsive"><table class="table table-sm align-middle">
  <thead><tr><th>#</th><th>Quando</th><th>O quê</th><th>Modo</th><th>Situação</th><th>Lidas</th><th>Novas</th><th>Atualizadas</th><th>Avisos</th><th>Erros</th><th>Quem</th></tr></thead>
  <tbody>
  <?php $nomes = ['SORTEIO_PDF' => 'Sorteio SEEDUC', 'BD' => 'Aba BD', 'TURMAS' => 'Turmas']; foreach ($execucoes as $x): ?>
    <tr><td><a href="<?= $e($baseUrl) ?>/admin/importacoes/execucoes/<?= $e($x['id']) ?>"><?= $e($x['id']) ?></a></td>
      <td class="small"><?= $e(date('d/m H:i', strtotime($x['started_at']))) ?></td>
      <td class="small"><?= $e($nomes[$x['kind']] ?? $x['kind']) ?><?= $x['school_year'] ? ' ' . $e($x['school_year']) : '' ?><br><span class="text-muted"><?= $e($x['sheet_name'] ?? $x['file_name']) ?></span></td>
      <td><span class="badge <?= $x['mode'] === 'WRITE' ? 'text-bg-primary' : 'text-bg-light' ?>"><?= $x['mode'] === 'WRITE' ? 'gravação' : 'simulação' ?></span></td>
      <td><span class="badge <?= $x['status'] === 'OK' ? 'text-bg-success' : ($x['status'] === 'RUNNING' ? 'text-bg-warning' : 'text-bg-danger') ?>"><?= $e($x['status'] === 'RUNNING' ? 'em andamento' : $x['status']) ?></span></td>
      <td><?= $e($x['rows_read']) ?></td><td><?= $e($x['rows_created']) ?></td><td><?= $e($x['rows_updated']) ?></td><td><?= $e($x['conflicts']) ?></td><td><?= $e($x['errors']) ?></td>
      <td class="small"><?= $e($x['user_email']) ?></td></tr>
  <?php endforeach; ?>
  <?php if ($execucoes === []): ?><tr><td colspan="11" class="text-muted">Nenhuma importação executada ainda.</td></tr><?php endif; ?>
  </tbody>
</table></div>
