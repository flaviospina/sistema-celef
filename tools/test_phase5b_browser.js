// tools/test_phase5b_browser.js — Fase 5B em navegador real (Chromium/Playwright): tela Admin → Sincronização sem violações
// de CSP, confirmações por diálogo, caixa obrigatória para ligar a escrita e leitura em tela de celular.
// Uso: rode ANTES o tools/test_phase5b.php (este roteiro aproveita a planilha fictícia e as pendências que ele deixa).
//      node tools/test_phase5b_browser.js
const { chromium } = require('playwright');
const fs = require('fs');
const BASE = 'http://127.0.0.1:8088/celef/public', MOCK = '/dev/shm/mock_google';
let pass = 0, fail = 0;
const ok = (c, l) => { c ? pass++ : fail++; console.log(`  ${c ? '✔' : '✘'} ${l}`); };
(async () => {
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

  console.log('== Tela de Sincronização');
  await page.click('a:has-text("Administração")').catch(() => page.goto(`${BASE}/admin`));
  await page.goto(`${BASE}/admin`);
  await page.click('nav.celef-admin-nav a:has-text("Sincronização")');
  await page.waitForLoadState('networkidle');
  let txt = await page.textContent('body');
  ok(page.url().endsWith('/admin/sincronizacao') && txt.includes('Sincronização com a planilha') && txt.includes('Leitura suspensa') && txt.includes('Como funciona'), 'menu Sincronização habilitado; a tela abre com a aba, o aviso de suspensão e a explicação');
  await page.screenshot({ path: '/dev/shm/5b-sincronizacao.png', fullPage: true });

  let dialogs = 0, accept = false;
  page.on('dialog', async d => { dialogs++; accept ? await d.accept() : await d.dismiss(); });
  await page.click('button:has-text("Conferir colunas de controle")');
  await page.waitForTimeout(400);
  ok(dialogs === 1 && page.url().endsWith('/admin/sincronizacao') && !(await page.textContent('body')).includes('já existiam'), 'preparar colunas pede confirmação; ao cancelar, nada é enviado');
  accept = true;
  await page.click('button:has-text("Conferir colunas de controle")');
  await page.waitForLoadState('networkidle');
  ok(dialogs === 2 && (await page.textContent('body')).includes('já existiam'), 'confirmando, as colunas são conferidas e o resultado aparece');

  accept = false;
  const before = await page.locator('#ausentes ~ div table tbody tr').count();
  await page.fill('input[name="motivo"] >> nth=0', 'Motivo de teste com mais de dez caracteres');
  await page.click('button:has-text("Enviar para a lixeira") >> nth=0');
  await page.waitForTimeout(400);
  ok(dialogs === 3 && before > 0 && (await page.locator('#ausentes ~ div table tbody tr').count()) === before, 'enviar para a lixeira pede confirmação; ao cancelar, a ficha continua');

  await page.click('button:has-text("Ligar leitura automática")');
  await page.waitForLoadState('networkidle');
  ok((await page.textContent('body')).includes('Leitura automática ligada'), 'ligar a leitura automática pelo botão');
  await page.click('button:has-text("Ligar escrita na planilha")');
  await page.waitForTimeout(400);
  ok(!(await page.textContent('body')).includes('Escrita ligada') && await page.evaluate(() => !document.querySelector('input[name="confirmo"]').checkValidity()), 'ligar a escrita sem marcar a caixa de confirmação é barrado no próprio formulário');
  await page.check('input[name="confirmo"]');
  await page.click('button:has-text("Ligar escrita na planilha")');
  await page.waitForLoadState('networkidle');
  ok((await page.textContent('body')).includes('Escrita ligada'), 'com a caixa marcada a escrita é ligada');
  await page.click('button:has-text("Desligar leitura automática")');
  await page.waitForLoadState('networkidle');
  txt = await page.textContent('body');
  ok(txt.includes('leitura automática desligada') && txt.includes('escrita na planilha desligada'), 'desligar a leitura desliga as duas');

  await page.goto(`${BASE}/admin/sincronizacao/alteracoes`);
  ok((await page.textContent('body')).includes('Último editor (Drive)') && (await page.locator('table tbody tr').count()) > 5, 'histórico de alterações externas abre com a tabela');
  const run = await page.evaluate(async (b) => { const h = await (await fetch(b + '/admin/sincronizacao')).text(); const m = h.match(/sincronizacao\/execucoes\/(\d+)/); return m ? m[1] : null; }, BASE);
  await page.goto(`${BASE}/admin/sincronizacao/execucoes/${run}`);
  ok((await page.textContent('h1')).includes('Sincronização da BD'), 'relatório de uma sincronização abre pelo link da lista');

  console.log('== Celular e CSP');
  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto(`${BASE}/admin/sincronizacao`);
  await page.waitForLoadState('networkidle');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await page.screenshot({ path: '/dev/shm/5b-sincronizacao-celular.png', fullPage: true });
  ok(overflow <= 1, `em tela de celular a página não rola para o lado (sobra ${overflow}px)`);
  ok(csp.length === 0, 'nenhuma violação de CSP nem erro de JavaScript' + (csp.length ? ': ' + csp.join(' | ') : ''));
  await browser.close();
  console.log(`\nRESULTADO: ${pass} ok, ${fail} falhas`);
  process.exit(fail === 0 ? 0 : 1);
})().catch(e => { console.error(e); process.exit(1); });
