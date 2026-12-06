// tools/test_phase5a_browser.js — Fase 5A em navegador real (Chromium/Playwright): envio do PDF do sorteio por formulário
// multipart, confirmação por diálogo, continuação automática da importação em partes e ausência de violações de CSP.
// Uso: rode ANTES o tools/test_phase5a.php (este roteiro aproveita a conta técnica, as planilhas fictícias e os dados que ele deixa).
//      node tools/test_phase5a_browser.js
const { chromium } = require('playwright');
const { execSync } = require('child_process');
const fs = require('fs');
const BASE = 'http://127.0.0.1:8088/celef/public', MOCK = '/dev/shm/mock_google', ROOT = require('path').dirname(__dirname);
const php = (code) => execSync(`php -r '${code}'`, { cwd: ROOT, env: { ...process.env, no_proxy: '127.0.0.1,localhost' } }).toString().trim();
const BOOT = 'define("APP_ROOT", getcwd()); require "app/bootstrap.php"; require "tools/lib_test.php";';
let pass = 0, fail = 0;
const ok = (c, l) => { c ? pass++ : fail++; console.log(`  ${c ? '✔' : '✘'} ${l}`); };
(async () => {
  const pdf = '/dev/shm/sorteio-navegador.pdf';
  php(`${BOOT} file_put_contents("${pdf}", test_lottery_pdf([["grade"=>3,"period"=>"Manhã","rows"=>[[1,7001,"NAVEGADOR UM",true],[2,7002,"NAVEGADOR DOIS",false]]]]));`);
  fs.writeFileSync(`${MOCK}/user.json`, JSON.stringify({ email: 'flaviospina@scseduca.com.br', sub: 'sub-flavio', hd: 'scseduca.com.br', email_verified: true, name: 'Flávio Spina' }));
  const browser = await chromium.launch();
  const page = await (await browser.newContext()).newPage();
  const csp = [];
  page.on('console', m => { if (/Content Security Policy|Refused to/i.test(m.text())) csp.push(m.text()); });
  page.on('pageerror', e => csp.push('erro JS: ' + e.message));
  await page.goto(`${BASE}/login`);
  await page.click('button:has-text("Entrar com Google")');
  await page.waitForURL(u => !/login|callback|retorno\.css|8090/.test(u.href), { timeout: 20000 });
  await page.waitForLoadState('networkidle');

  console.log('== Sorteio: envio do PDF pelo formulário');
  await page.goto(`${BASE}/admin/importacoes`);
  await page.setInputFiles('#arquivo', pdf);
  await page.click('button:has-text("Ler arquivo e conferir")');
  await page.waitForURL(/\/sorteio\/[a-f0-9]{32}$/);
  let txt = await page.textContent('body');
  ok(txt.includes('Conferência do sorteio') && txt.includes('sorteio-navegador.pdf') && txt.includes('Candidatos lidos'), 'upload multipart com CSRF passa e abre a conferência');
  await page.screenshot({ path: '/dev/shm/5a-conferencia.png', fullPage: true });
  await page.fill('#school_year', '2029');
  await page.click('button:has-text("Confirmar e gravar candidatos")');
  await page.waitForURL(/\/execucoes\/\d+$/);
  txt = await page.textContent('body');
  ok(txt.includes('Sorteio importado') && txt.includes('Ver candidatos de 2029'), 'gravação concluída e resumo exibido');
  await page.click('a:has-text("Ver candidatos de 2029")');
  await page.waitForLoadState('networkidle');
  await page.selectOption('tr:has-text("NAVEGADOR UM") select[name="outcome"]', 'CONVOCADO');
  await page.click('tr:has-text("NAVEGADOR UM") button:has-text("OK")');
  await page.waitForLoadState('networkidle');
  ok((await page.textContent('body')).includes('Situação registrada') && (await page.inputValue('tr:has-text("NAVEGADOR UM") select[name="outcome"]')) === 'CONVOCADO' && page.url().includes('ano=2029'), 'situação do candidato alterada na lista, voltando ao mesmo filtro');
  await page.screenshot({ path: '/dev/shm/5a-candidatos.png', fullPage: true });

  console.log('== BD: diálogo de confirmação e continuação automática');
  await page.goto(`${BASE}/admin/importacoes`);
  await page.screenshot({ path: '/dev/shm/5a-importacoes.png', fullPage: true });
  let dialogs = 0;
  page.once('dialog', d => { dialogs++; d.dismiss(); });
  await page.check('#bd_ok');
  await page.click('form[action$="/admin/importacoes/bd"] button[value="gravar"]');
  await page.waitForTimeout(600);
  ok(dialogs === 1 && page.url().endsWith('/admin/importacoes'), 'botão Gravar pede confirmação; cancelar não envia nada');
  const runId = php(`${BOOT} $s = App\\Database::row("SELECT * FROM connected_sheets WHERE name = :n", ["n" => "CARÔMETRO"]); $r = (new App\\Import\\BdImporter())->run($s, "BD", 2027, false, 1, time() + 30, null, 3); echo $r["run_id"];`);
  await page.goto(`${BASE}/admin/importacoes/execucoes/${runId}`);
  const w = await page.evaluate(() => { const p = document.querySelector('progress.celef-progress'); return p ? p.value : -1; });
  ok(w > 0 && w < 100, `barra de andamento nativa preenchida (${w}%), sem depender de script nem de estilo inline`);
  await page.waitForFunction(() => !document.querySelector('form[data-auto-submit]') && document.body.textContent.includes('Inconsistências encontradas'), null, { timeout: 30000 });
  txt = await page.textContent('body');
  ok(!txt.includes('em andamento') && txt.includes('SIMULAÇÃO'), 'importação em partes continua sozinha até concluir');
  await page.screenshot({ path: '/dev/shm/5a-execucao.png', fullPage: true });
  await page.goto(`${BASE}/admin/importacoes/vinculos`);
  await page.screenshot({ path: '/dev/shm/5a-vinculos.png', fullPage: true });
  ok(csp.length === 0, 'nenhuma violação de CSP nem erro de JavaScript nas telas novas' + (csp.length ? ': ' + csp.join(' | ') : ''));
  await browser.close();
  console.log(`\nRESULTADO: ${pass} ok, ${fail} falhas`);
  process.exit(fail === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
