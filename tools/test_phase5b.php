<?php
// tools/test_phase5b.php — sincronização contínua da aba BD: referência, leitura do que mudou, alteração externa com
// autoria, linhas que somem e voltam, trava de mudança em massa, colunas de controle, ID SISTEMA, fila de escrita e conflitos.
// Tudo com dados FICTÍCIOS no emulador do Google.
// Pré-requisitos: app em 127.0.0.1:8088 (/celef/public), emulador em localhost:8090, banco recém-recriado.
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';
require __DIR__ . '/lib_test.php';

use App\Database;
use App\Google\SheetsClient;
use App\Import\BdLayout;
use App\Import\FieldParser;
use App\models\StudentRepository;
use App\Security\AuditLog;
use App\Sync\BdSync;
use App\Sync\RowState;
use App\Sync\SheetOutbox;

$BASE = rtrim((string) App\Config::get('BASE_URL'), '/');
$MOCK = '/dev/shm/mock_google';
@mkdir("$MOCK/sheets", 0700, true);
$putSheet = static function (string $id, array $s) use ($MOCK): void { file_put_contents("$MOCK/sheets/$id.json", json_encode($s, JSON_UNESCAPED_UNICODE)); };
$getSheet = static fn(string $id): array => json_decode((string) file_get_contents("$MOCK/sheets/$id.json"), true);
$count = static fn(string $sql, array $p = []): int => (int) Database::value($sql, $p);
$cron = static fn(): string => (string) shell_exec(PHP_BINARY . ' ' . escapeshellarg(APP_ROOT . '/cron/sync_sheets.php') . ' 2>&1');
$lastRun = static fn(): array => Database::row("SELECT * FROM sync_runs WHERE kind = 'SYNC' ORDER BY id DESC LIMIT 1") ?? ['id' => 0];
$codes = static fn(int $run): array => array_column(Database::rows('SELECT code, COUNT(*) n FROM sync_findings WHERE sync_run_id = :r GROUP BY code', ['r' => $run]), 'n', 'code');
$dump = static fn(string $table, string $where = '1=1'): string => serialize(Database::rows("SELECT * FROM {$table} WHERE {$where}"));

$flavio = ['email' => 'flaviospina@scseduca.com.br', 'sub' => 'sub-flavio', 'hd' => 'scseduca.com.br', 'email_verified' => true, 'name' => 'Flávio Spina'];
$celef = ['email' => 'celef@scseduca.com.br', 'sub' => 'sub-celef', 'hd' => 'scseduca.com.br', 'email_verified' => true, 'name' => 'CELEF'];
$MARIA = 'prof.maria@scseduca.com.br';

// as 83 colunas da aba BD, na ordem real
$header = [];
foreach (BdLayout::FIELDS as $field => [$title]) {
    $header[] = $title;
    if ($field === 'school_email') { $header[] = ''; $header[] = ''; }
    if ($field === 'letter' || $field === 'lives_with' || $field === 'reenrollment_status') { $header[] = ''; }
    if ($field === 'birth_date') { $header[] = 'Idade'; }
}
$layout = BdLayout::resolve($header);
$C = $layout['map'];                                    // campo → índice da coluna
$bdRow = static function (array $data) use ($C, $header): array {
    $r = array_fill(0, count($header), '');
    foreach ($data as $k => $v) { $r[$C[$k] ?? throw new RuntimeException("campo $k")] = (string) $v; }
    return $r;
};
$syl = ['ba', 'ce', 'di', 'fo', 'gu', 'la', 'me', 'ni', 'po', 'ru'];
$first = ['Alice', 'Bento', 'Clara', 'Davi', 'Elisa', 'Fabio', 'Giovana', 'Heitor', 'Iris', 'Jonas'];
$name = static fn(int $k): string => $first[$k % 10] . ' ' . ucfirst($syl[$k % 10] . $syl[intdiv($k, 10)] . 'ra') . ' Teste ' . ucfirst($syl[($k * 3) % 10] . 'zim' . $syl[intdiv($k, 10)]);
$cpf = static fn(int $k): string => test_cpf(sprintf('%09d', 100000000 + $k * 37));
$student = static function (int $k) use ($name, $cpf, $bdRow): array {
    [$g, $l, $wd, $tm, $tc] = $k <= 20 ? ['6', 'A', 'Segunda-feira', '8h - 9h40', 'Carla Mendes'] : ($k <= 40 ? ['6', 'B', 'Terça-feira', '13h30 - 15h10', 'João Paulo'] : ['7', 'A', 'Quarta-feira', '10h - 11h40', 'Marta Reis']);
    $d = ['full_name' => $name($k), 'cpf' => $cpf($k), 'school_email' => "aluno{$k}@scseduca.com.br", 'grade' => $g, 'letter' => $l, 'weekday' => $wd, 'time_range' => $tm, 'teacher' => $tc,
          'birth_date' => sprintf('%02d/%02d/2014', 1 + $k % 28, 1 + $k % 12), 'g1_name' => "Responsável {$k} Souza", 'g1_phone' => sprintf('(11) 9%04d-%04d', 1000 + $k, 2000 + $k),
          'address' => "Rua Teste, {$k}", 'emergency_phone' => sprintf('(11) 9%04d-%04d', 3000 + $k, 4000 + $k), 'origin_school' => 'EMEF Fictícia', 'image_consent' => 'Sim', 'observations' => "Obs {$k}"];
    if ($k === 2) { unset($d['cpf'], $d['school_email']); }                    // identificado só por nome e nascimento
    if ($k === 60) { unset($d['grade'], $d['letter'], $d['weekday'], $d['time_range'], $d['teacher']); }      // sem turma: desistente
    return $bdRow($d);
};
$rows = [$header, $bdRow(['full_name' => $name(10), 'cpf' => $cpf(10), 'grade' => '6', 'letter' => 'B'])];     // linha 2: versão antiga do aluno 10 (mesmo CPF)
for ($k = 1; $k <= 60; $k++) { $rows[] = $student($k); }                                                        // aluno k na linha k + 2
$SHEET = 'CAROMETRO_5B_ficticio_abcdefghijklmnopqr';
$putSheet($SHEET, ['title' => 'CARÔMETRO (fictício)', 'shared' => 'editor', 'owner' => 'celef@scseduca.com.br', 'revisions' => [], 'tabs' => [
    ['gid' => 1, 'title' => 'BD', 'frozen' => 1, 'protected' => [], 'cols' => count($header), 'values' => $rows]]]);
/** Edição feita por uma pessoa direto na planilha (fora do sistema). */
$edit = static function (callable $fn, string $who) use ($getSheet, $putSheet, $SHEET): void {
    $s = $getSheet($SHEET);
    $fn($s['tabs'][0]['values']);
    $s['tabs'][0]['values'] = array_values($s['tabs'][0]['values']);
    $s['version'] = ($s['version'] ?? 1) + 1;
    $s['revisions'][] = ['id' => (string) $s['version'], 'modifiedTime' => gmdate('Y-m-d\TH:i:s.000\Z'), 'lastModifyingUser' => ['emailAddress' => $who, 'displayName' => 'Pessoa']];
    $putSheet($SHEET, $s);
};
$values = static fn(): array => $getSheet($SHEET)['tabs'][0]['values'];
/** Índice (base 0) da linha em que está o aluno de nome $n. */
$find = static function (string $n) use ($values, $C): int {
    foreach ($values() as $i => $r) { if ($i > 0 && ($r[$C['full_name']] ?? '') === $n) { $hit = $i; } }
    return $hit ?? -1;
};
$sid = static fn(string $n): int => (int) Database::value('SELECT id FROM students WHERE full_name = :n ORDER BY id DESC LIMIT 1', ['n' => $n]);
$plain = static fn(int $id, string $f): ?string => StudentRepository::decryptFields((array) StudentRepository::find($id), [$f])[$f] ?? null;

// ---------------------------------------------------------------------------------------------------------------
echo "== Unidades\n";
ok(FieldParser::clean("'+55 11 4000-1000") === '+55 11 4000-1000' && FieldParser::clean("'=CMD()") === '=CMD()' && FieldParser::clean("'texto") === "'texto" && FieldParser::clean("D'Ávila") === "D'Ávila",
    'apóstrofo de proteção posto pelo sistema é retirado na leitura; apóstrofos comuns ficam');
$l3 = BdLayout::resolve(array_merge($header, ['ID SISTEMA', 'ÚLTIMA ALTERAÇÃO', 'ALTERADO POR']));
ok($l3['control'] === ['sys_id' => 83, 'sys_updated_at' => 84, 'sys_updated_by' => 85] && $l3['unknown'] === [] && $l3['map'] === $C, 'colunas de controle reconhecidas no cabeçalho, sem contar como coluna desconhecida');
ok(BdLayout::mask('h_which_medication', 'Dipirona') === '(informação de saúde)' && !str_contains(BdLayout::mask('g1_phone', '(11) 91234-5678'), '1234') && BdLayout::mask('grade', '6') === '6'
    && BdLayout::mask('address', '') === '(vazio)' && !str_contains(BdLayout::mask('address', 'Rua das Flores, 100'), 'Flores') && !str_contains(BdLayout::mask('cpf', $cpf(1)), substr($cpf(1), 3, 6)),
    'máscaras: saúde nunca aparece; telefone, endereço e CPF mascarados; ano e turma em claro');
$r1 = $student(1); $r1c = array_merge($r1, ['123', '01/01/2027 10:00', 'alguem@scseduca.com.br']);
ok(RowState::hash(RowState::snapshot($r1, $C)) === RowState::hash(RowState::snapshot($r1c, $C)) && RowState::hash(RowState::snapshot($r1, $C)) !== RowState::hash(RowState::snapshot($student(3), $C)),
    'impressão digital da linha ignora as colunas de controle');
ok(SheetsClient::sanitizeCell('=CMD()') === "'=CMD()" && SheetsClient::reqHideColumns(1, 83, 86)['updateDimensionProperties']['properties']['hiddenByUser'] === true
    && SheetsClient::reqProtectColumns(1, 'x', ['a@b'], 83, 86)['addProtectedRange']['protectedRange']['warningOnly'] === false, 'requisições de ocultar e proteger colunas');

// ---------------------------------------------------------------------------------------------------------------
echo "== Preparação e referência\n";
$b = new Browser($BASE, $MOCK);
$b->login($flavio);
$b->setGoogleUser($celef); $b->get('/admin/conta-tecnica'); $b->post('/admin/conta-tecnica/conectar'); $b->forwardCallback(); $b->setGoogleUser($flavio);
$b->get('/admin/planilhas');
$b->post('/admin/planilhas', ['spreadsheet_id' => $SHEET, 'name' => 'CARÔMETRO', 'sheet_role' => 'ESPELHO_ESCOLA', 'school_year' => '2027']);
$idSheet = (int) Database::value('SELECT id FROM connected_sheets WHERE spreadsheet_id = :s', ['s' => $SHEET]);
$b->get('/admin/sincronizacao');
ok($b->status === 200 && $b->has('Nenhuma aba está sendo acompanhada') && $b->has('class="list-group-item list-group-item-action active') && !$b->has('aria-disabled="true">Sincronização'), 'tela de Sincronização aberta pelo menu; avisa que falta a referência');
ok(str_contains($cron(), 'Nenhuma aba com leitura automática ligada'), 'cron sem nada a fazer antes da referência');

$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idSheet, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$tabId = (int) Database::value("SELECT id FROM connected_sheet_tabs WHERE connected_sheet_id = :s AND tab_kind = 'ALUNOS'", ['s' => $idSheet]);
$ts = RowState::tabSync($tabId);
ok($count('SELECT COUNT(*) FROM students') === 60 && $count("SELECT COUNT(*) FROM sheet_sync_state WHERE tab_id = :t AND status = 'OK'", ['t' => $tabId]) === 60 && strlen((string) $ts['content_hash']) === 64,
    'importação em modo Gravar cria a referência: 60 alunos acompanhados e a impressão digital da aba');
ok(count(RowState::skipped($ts)) === 1, 'a linha repetida (mesmo CPF) fica registrada como não acompanhada');
$st5 = RowState::forStudent($tabId, $sid($name(5)));
ok((int) $st5['row_number'] === 7 && !str_contains((string) $st5['row_snapshot_enc'], 'Teste') && RowState::decode($st5['row_snapshot_enc'])['address'] === 'Rua Teste, 5', 'retrato da linha guardado cifrado (nome não aparece em claro no banco)');
ok(Database::value('SELECT status FROM students WHERE id = :i', ['i' => $sid($name(60))]) === 'DESISTENTE', 'linha sem ano e sem turma entra como desistente');

$b->get('/admin/sincronizacao');
ok($b->has('leitura automática desligada') && $b->has('colunas de controle não preparadas') && $b->has('ano letivo 2027') && $b->has('1 linha(s) com nome não viraram ficha'), 'painel mostra a aba com leitura desligada, colunas não preparadas e a linha não acompanhada');
ok(str_contains($cron(), 'Nenhuma aba com leitura automática ligada'), 'com a leitura desligada o cron não toca na planilha');
$b->post("/admin/sincronizacao/abas/{$tabId}/leitura", ['ligar' => '1']);
ok($b->has('Leitura automática ligada') && $count('SELECT sync_enabled FROM connected_sheets WHERE id = :i', ['i' => $idSheet]) === 1
    && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'ADMIN' AND summary LIKE '%ligou a leitura automática%'") === 1, 'leitura automática ligada pelo administrador (auditado)');

// ---------------------------------------------------------------------------------------------------------------
echo "== Leitura contínua: sem mudança e alteração externa\n";
$out = $cron();
ok(str_contains($out, 'sem mudança') && $lastRun()['id'] === 0 && RowState::tabSync($tabId)['last_read_at'] !== null, 'nada mudou: o cron lê, confere e não gera execução nem registro', $out);

$i5 = $find($name(5));
$edit(static function (array &$v) use ($i5, $C): void {
    $v[$i5][$C['address']] = 'Av. Central, 500';
    $v[$i5][$C['emergency_phone']] = '(11) 95555-0005';
    $v[$i5][$C['h_which_medication']] = 'Insulina';
    $v[$i5][$C['origin_school']] = 'EMEF Nova';
}, $MARIA);
$out = $cron();
$run = $lastRun();
$ext = Database::rows('SELECT * FROM external_sheet_changes ORDER BY id');
$byCol = array_column($ext, null, 'column_header');
ok(str_contains($out, '4 alteração(ões)') && $run['status'] === 'OK' && $run['trigger_type'] === 'CRON' && (int) $run['external_changes'] === 4 && count($ext) === 4, 'alteração de 4 colunas na planilha: detectada e registrada coluna a coluna', $out);
ok(isset($byCol[$header[$C['address']]], $byCol[$header[$C['emergency_phone']]], $byCol[$header[$C['h_which_medication']]], $byCol[$header[$C['origin_school']]])
    && (int) $ext[0]['row_number'] === $i5 + 1 && $byCol[$header[$C['origin_school']]]['old_value_masked'] === 'EMEF Fictícia' && $byCol[$header[$C['origin_school']]]['new_value_masked'] === 'EMEF Nova'
    && $byCol[$header[$C['h_which_medication']]]['new_value_masked'] === '(informação de saúde)' && $byCol[$header[$C['h_which_medication']]]['old_value_masked'] === '(vazio)',
    'registro traz linha, coluna, valor anterior e novo; saúde nunca é exibida');
ok($ext[0]['drive_user_email'] === $MARIA && (int) $ext[0]['authorship_identified'] === 1 && $ext[0]['drive_revision_id'] !== null && $ext[0]['audit_log_id'] !== null && $ext[0]['security_event_id'] !== null,
    'autoria informada pelo Drive: último editor identificado, com revisão, auditoria e evento de segurança');
$s5 = $sid($name(5));
ok($plain($s5, 'address') === 'Av. Central, 500' && str_starts_with((string) Database::value('SELECT origin FROM students WHERE id = :i', ['i' => $s5]), 'PLANILHA:'), 'a ficha do aluno recebeu o valor da planilha, com origem PLANILHA');
$leak = $dump('external_sheet_changes') . $dump('audit_log') . $dump('security_events') . $dump('sheet_log_outbox') . $dump('sync_findings');
ok(!str_contains($leak, '95555-0005') && !str_contains($leak, 'Insulina') && !str_contains($leak, 'Av. Central') && !str_contains($leak, $name(5)), 'nenhum valor sensível nem nome completo nos registros, na auditoria ou na fila da planilha de logs');
ok($count("SELECT COUNT(*) FROM audit_log WHERE action = 'ALTERACAO_EXTERNA_PLANILHA'") === 1 && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'SYNC_IN'") === 1
    && $count("SELECT COUNT(*) FROM security_events WHERE kind = 'ALTERACAO_EXTERNA_PLANILHA' AND severity = 'INFO'") === 1, 'auditoria: ALTERACAO_EXTERNA_PLANILHA e SYNC_IN; evento de segurança informativo');
ok(str_contains($cron(), 'sem mudança') && $lastRun()['id'] === $run['id'], 'ciclo seguinte: nada a fazer (a alteração não é registrada duas vezes)');

$edit(static function (array &$v) use ($i5, $C): void { $v[$i5][$C['address_complement']] = 'Bloco B'; }, 'celef@scseduca.com.br');
$cron();
$last = Database::row('SELECT * FROM external_sheet_changes ORDER BY id DESC LIMIT 1');
ok($last['drive_user_email'] === 'celef@scseduca.com.br' && (int) $last['authorship_identified'] === 0, 'edição feita com a conta compartilhada: registrada como autoria não identificável');
$b->get('/admin/sincronizacao');
ok($b->has('EMEF Nova') && $b->has($MARIA) && $b->has('conta compartilhada: a pessoa não pode ser identificada') && !$b->has('Insulina') && !$b->has('Av. Central') && !$b->has($name(5)), 'painel lista as alterações com editor, sem valores sensíveis e com nome abreviado');

// ---------------------------------------------------------------------------------------------------------------
echo "== Linha nova, reordenação, linhas que somem e voltam\n";
$novo = $bdRow(['full_name' => 'Zeca Novato Teste Final', 'cpf' => test_cpf('987654321'), 'grade' => '7', 'letter' => 'A', 'birth_date' => '03/03/2014', 'address' => 'Rua Nova, 1']);
$edit(static function (array &$v) use ($novo): void { $v[] = $novo; }, $MARIA);
$before = $count('SELECT COUNT(*) FROM external_sheet_changes');
$cron();
$sNovo = $sid('Zeca Novato Teste Final');
ok($sNovo > 0 && $count('SELECT COUNT(*) FROM students') === 61 && RowState::forStudent($tabId, $sNovo)['status'] === 'OK'
    && Database::value('SELECT column_header FROM external_sheet_changes ORDER BY id DESC LIMIT 1') === '(linha nova)' && $count('SELECT COUNT(*) FROM external_sheet_changes') === $before + 1, 'linha nova na planilha: aluno criado, acompanhado e registrado como alteração externa');

$row30 = $values()[$find($name(30))]; $row31 = $values()[$find($name(31))];
$edit(static function (array &$v) use ($find, $name): void {
    [$a, $z] = [$find($name(20)), $find($name(21))];
    [$v[$a], $v[$z]] = [$v[$z], $v[$a]];                         // troca duas linhas de lugar
    unset($v[$find($name(30))], $v[$find($name(31))]);          // apaga duas linhas
}, $MARIA);
$before = $count('SELECT COUNT(*) FROM external_sheet_changes');
$out = $cron();
$run = $lastRun();
[$s20, $s30, $s31] = [$sid($name(20)), $sid($name(30)), $sid($name(31))];
ok(str_contains($out, '2 linha(s) removida(s)') && ($codes((int) $run['id'])['LINHA_SUMIU'] ?? 0) === 2 && RowState::forStudent($tabId, $s30)['status'] === 'PENDING_CONFIRMATION'
    && RowState::forStudent($tabId, $s31)['status'] === 'PENDING_CONFIRMATION' && $count('SELECT COUNT(*) FROM students WHERE deleted_at IS NULL') === 61, 'linhas apagadas: alunos ficam aguardando confirmação; ninguém é excluído', $out);
ok((int) RowState::forStudent($tabId, $s20)['row_number'] === $find($name(20)) + 1 && $count('SELECT COUNT(*) FROM external_sheet_changes') === $before + 2
    && $count("SELECT COUNT(*) FROM external_sheet_changes WHERE column_header = '(linha removida)'") === 2, 'linhas que só mudaram de posição não viram alteração; a nova posição é anotada');
$b->get('/admin/sincronizacao');
$st30 = (int) RowState::forStudent($tabId, $s30)['id']; $st31 = (int) RowState::forStudent($tabId, $s31)['id'];
ok($b->has('Aguardando confirmação: linhas que sumiram da planilha <span class="badge text-bg-warning">2</span>') && $b->has("/admin/sincronizacao/ausentes/{$st30}") && $b->has('6B/2027'), 'painel mostra os dois alunos aguardando decisão, com a turma ativa');
$b->post("/admin/sincronizacao/ausentes/{$st30}", ['decisao' => 'LIXEIRA', 'motivo' => 'curto']);
ok($b->has('informe o motivo') && Database::value('SELECT deleted_at FROM students WHERE id = :i', ['i' => $s30]) === null, 'lixeira sem motivo de pelo menos 10 caracteres é recusada');
$b->post("/admin/sincronizacao/ausentes/{$st30}", ['decisao' => 'LIXEIRA', 'motivo' => 'Matrícula cancelada a pedido da família']);
ok($b->has('ficha enviada para a lixeira') && Database::value('SELECT deleted_at FROM students WHERE id = :i', ['i' => $s30]) !== null && RowState::forStudent($tabId, $s30)['status'] === 'EXCLUDED'
    && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'EXCLUIR' AND entity = 'students' AND entity_id = :i", ['i' => $s30]) === 1, 'decisão "lixeira": exclusão lógica com motivo, auditada');
$b->post("/admin/sincronizacao/ausentes/{$st31}", ['decisao' => 'MANTER']);
ok($b->has('mantido no sistema') && Database::value('SELECT deleted_at FROM students WHERE id = :i', ['i' => $s31]) === null && RowState::forStudent($tabId, $s31)['status'] === 'EXCLUDED', 'decisão "manter": aluno continua no sistema e sai da lista');
$b->post("/admin/sincronizacao/ausentes/{$st31}", ['decisao' => 'MANTER']);
ok($b->has('não está mais aguardando confirmação'), 'decisão repetida é recusada');

$edit(static function (array &$v) use ($row30, $row31): void { $v[] = $row31; $v[] = $row30; }, $MARIA);
$cron();
$run = $lastRun();
ok(RowState::forStudent($tabId, $s31)['status'] === 'OK' && $count("SELECT COUNT(*) FROM external_sheet_changes WHERE column_header = '(linha de volta)'") === 1, 'a linha do aluno mantido voltou à planilha: ele volta a ser acompanhado');
ok(($codes((int) $run['id'])['ALUNO_NA_LIXEIRA'] ?? 0) === 1 && RowState::forStudent($tabId, $s30)['status'] === 'EXCLUDED' && Database::value('SELECT deleted_at FROM students WHERE id = :i', ['i' => $s30]) !== null
    && count(RowState::skipped(RowState::tabSync($tabId))) === 2, 'a linha de quem está na lixeira voltou: avisa e não restaura sozinho');
$edit(static function (array &$v) use ($find, $name, $C): void { $v[$find($name(40))][$C['origin_school']] = 'EMEF Outra'; }, $MARIA);
$cron();
ok(!isset($codes((int) $lastRun()['id'])['ALUNO_NA_LIXEIRA']) && !isset($codes((int) $lastRun()['id'])['DUPLICADO_CPF']) && (int) $lastRun()['external_changes'] === 1, 'linhas que não viram ficha não são reavaliadas (nem avisadas de novo) a cada ciclo');

// ---------------------------------------------------------------------------------------------------------------
echo "== Trava de mudança em massa\n";
$edit(static function (array &$v) use ($C): void { for ($i = 3; $i <= 32; $i++) { $v[$i][$C['observations']] = 'Texto trocado em massa ' . $i; } }, $MARIA);
$before = [$count('SELECT COUNT(*) FROM external_sheet_changes'), $lastRun()['id'], $plain($sid($name(3)), 'observations')];
$out = $cron();
$ts = RowState::tabSync($tabId);
ok(str_contains($out, 'blocked') && str_contains((string) $ts['blocked_reason'], '30 linhas da aba estão diferentes') && $count('SELECT COUNT(*) FROM external_sheet_changes') === $before[0] && $lastRun()['id'] === $before[1]
    && $plain($sid($name(3)), 'observations') === $before[2], '30 linhas diferentes de uma vez: nada é aplicado e a leitura automática é suspensa', $out);
ok($count("SELECT COUNT(*) FROM security_events WHERE kind = 'ALTERACAO_EXTERNA_PLANILHA' AND severity = 'AVISO'") === 1, 'mudança em massa gera alerta de segurança aos administradores');
ok(str_contains($cron(), 'blocked') && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'SEGURANCA' AND summary LIKE '%Mudança em massa%'") === 1, 'enquanto suspensa, o cron não insiste nem repete o alerta');
$b->get('/admin/sincronizacao');
ok($b->has('Leitura suspensa') && $b->has('faça uma importação manual'), 'painel mostra a suspensão e o que fazer');
$b->post("/admin/sincronizacao/abas/{$tabId}/sincronizar");
ok(str_contains($b->alerts(), 'suspensa'), '"Sincronizar agora" também respeita a suspensão');
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idSheet, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
ok(RowState::tabSync($tabId)['blocked_reason'] === null && str_starts_with((string) $plain($sid($name(3)), 'observations'), 'Texto trocado em massa') && str_contains($cron(), 'sem mudança'), 'importação manual conferida aplica as mudanças e retoma a leitura automática');

// ---------------------------------------------------------------------------------------------------------------
echo "== Colunas de controle e ID SISTEMA\n";
$b->get('/admin/sincronizacao');
$b->post("/admin/sincronizacao/abas/{$tabId}/escrita", ['ligar' => '1', 'confirmo' => '1']);
ok($b->has('Prepare antes as colunas de controle') && $count('SELECT out_enabled FROM connected_sheets WHERE id = :i', ['i' => $idSheet]) === 0, 'escrita não liga antes de preparar as colunas de controle');
$b->post("/admin/sincronizacao/abas/{$tabId}/colunas");
$t = $getSheet($SHEET)['tabs'][0];
ok($b->has('Colunas criadas, ocultas e protegidas') && array_slice($t['values'][0], 83, 3) === ['ID SISTEMA', 'ÚLTIMA ALTERAÇÃO', 'ALTERADO POR'] && $t['cols'] === 86 && $t['hidden'] === [83, 84, 85], 'colunas criadas à direita dos dados (a grade foi ampliada) e ocultas', $b->alerts());
ok(count($t['protected']) === 1 && $t['protected'][0]['description'] === BdSync::PROTECT_LABEL && $t['protected'][0]['editors'] === ['celef@scseduca.com.br'] && $t['protected'][0]['cols'] === [83, 86] && $t['protected'][0]['warningOnly'] === false,
    'colunas protegidas: só a conta técnica edita');
$b->post("/admin/sincronizacao/abas/{$tabId}/colunas");
ok($b->has('já existiam') && count($getSheet($SHEET)['tabs'][0]['protected']) === 1 && count($getSheet($SHEET)['tabs'][0]['values'][0]) === 86, 'preparar de novo não duplica colunas nem proteção');
ok((int) RowState::tabSync($tabId)['control_col'] === 84 && str_contains($cron(), 'sem mudança') && $count('SELECT COUNT(*) FROM external_sheet_changes WHERE column_header LIKE \'%SISTEMA%\'') === 0, 'criar as colunas de controle não conta como alteração da planilha');
$b->get('/admin/sincronizacao');
$b->post("/admin/sincronizacao/abas/{$tabId}/escrita", ['ligar' => '1']);
ok($b->has('Marque a caixa confirmando'), 'ligar a escrita exige confirmar que só a conta técnica edita a planilha');
$b->post("/admin/sincronizacao/abas/{$tabId}/escrita", ['ligar' => '1', 'confirmo' => '1']);
ok($b->has('Escrita ligada') && $count('SELECT out_enabled FROM connected_sheets WHERE id = :i', ['i' => $idSheet]) === 1, 'escrita ligada');
$tracked = $count("SELECT COUNT(*) FROM sheet_sync_state WHERE tab_id = :t AND status = 'OK'", ['t' => $tabId]);
$out = $cron();
$v = $values();
ok(str_contains($out, "{$tracked} ID(s) gravado(s)") && (int) $v[$find($name(5))][83] === $s5 && (int) $v[$find('Zeca Novato Teste Final')][83] === $sNovo && ($v[1][83] ?? '') === '' && ($v[$find($name(30))][83] ?? '') === '',
    'primeira sincronização com escrita: ID SISTEMA gravado em cada linha acompanhada (linhas repetidas ou na lixeira ficam sem ID)', $out);
ok(str_contains($cron(), 'sem mudança') && str_contains($cron(), 'sem mudança'), 'gravar os IDs não gera alteração nem nova escrita nos ciclos seguintes');

$s2 = $sid($name(2));
$edit(static function (array &$v) use ($find, $name, $C): void { $v[$find($name(2))][$C['full_name']] = $name(2) . ' Junior'; }, $MARIA);
$cron();
ok($count('SELECT COUNT(*) FROM students') === 61 && Database::value('SELECT full_name FROM students WHERE id = :i', ['i' => $s2]) === $name(2) . ' Junior'
    && Database::value('SELECT column_header FROM external_sheet_changes ORDER BY id DESC LIMIT 1') === 'Nome do aluno', 'nome corrigido na planilha de aluno sem CPF: o ID SISTEMA mantém a mesma ficha (não cria outro aluno)');

$copy = $values()[$find($name(7))];
$copy[$C['full_name']] = 'Ulisses Copiado Teste Linha'; $copy[$C['cpf']] = test_cpf('192837465'); $copy[$C['school_email']] = ''; $copy[$C['birth_date']] = '09/09/2013';
$edit(static function (array &$v) use ($copy): void { $v[] = $copy; }, $MARIA);
$cron();
$run = $lastRun(); $sCopy = $sid('Ulisses Copiado Teste Linha'); $s7 = $sid($name(7));
ok($sCopy > 0 && $sCopy !== $s7 && ($codes((int) $run['id'])['ID_REPETIDO'] ?? 0) === 1 && (int) $values()[$find('Ulisses Copiado Teste Linha')][83] === $sCopy && (int) $values()[$find($name(7))][83] === $s7,
    'linha copiada (leva o ID junto) para cadastrar outro aluno: aluno novo criado, aviso de ID repetido e ID corrigido na planilha');

$s8 = $sid($name(8)); $i8 = $find($name(8));
$edit(static function (array &$v) use ($i8, $C): void { $v[$i8][$C['full_name']] = 'Xavier Outro Teste Pessoa'; $v[$i8][$C['cpf']] = test_cpf('564738291'); $v[$i8][$C['birth_date']] = '01/01/2012'; $v[$i8][$C['school_email']] = ''; }, $MARIA);
$cron();
$run = $lastRun(); $sX = $sid('Xavier Outro Teste Pessoa');
ok(($codes((int) $run['id'])['ID_DIVERGENTE'] ?? 0) === 1 && $sX > 0 && $sX !== $s8 && Database::value('SELECT full_name FROM students WHERE id = :i', ['i' => $s8]) === $name(8)
    && RowState::forStudent($tabId, $s8)['status'] === 'PENDING_CONFIRMATION' && (int) $values()[$i8][83] === $sX, 'linha com ID de um aluno e dados de outra pessoa: o ID é recusado, a ficha original não é alterada e fica aguardando confirmação');

// ---------------------------------------------------------------------------------------------------------------
echo "== Fila de escrita (sistema → planilha)\n";
$s12 = $sid($name(12)); $i12 = $find($name(12));
$n = SheetOutbox::studentChanged($s12, ['g1_phone' => '(11) 98888-7777', 'observations' => '=IMPORTXML("http://x","//a")', 'campo_inexistente' => 'x'], 'flaviospina@scseduca.com.br');
$item = Database::row('SELECT * FROM sheet_outbox ORDER BY id DESC LIMIT 1');
ok($n === 1 && $item['status'] === 'PENDING' && !str_contains((string) $item['payload_json'], '98888') && !str_contains((string) $item['payload_json'], 'IMPORTXML') && array_keys(SheetOutbox::decode($item)['fields']) === ['g1_phone', 'observations'],
    'alteração do sistema entra na fila com o conteúdo cifrado; campos desconhecidos são descartados');
SheetOutbox::studentChanged($s12, ['address' => 'Rua da Fila, 12'], 'flaviospina@scseduca.com.br');
ok($count("SELECT COUNT(*) FROM sheet_outbox WHERE status = 'PENDING'") === 1 && count(SheetOutbox::decode(Database::row('SELECT * FROM sheet_outbox WHERE id = :i', ['i' => $item['id']]))['fields']) === 3, 'segunda alteração do mesmo aluno junta-se ao item pendente');
$s = $getSheet($SHEET); $s['shared'] = 'reader'; $putSheet($SHEET, $s);
$out = $cron();
$item = Database::row('SELECT * FROM sheet_outbox WHERE id = :i', ['i' => $item['id']]);
ok($item['status'] === 'PENDING' && (int) $item['attempts'] === 1 && $item['next_attempt_at'] !== null && RowState::tabSync($tabId)['last_error'] !== null && $values()[$i12][$C['address']] === 'Rua Teste, 12',
    'planilha sem permissão de edição: a escrita falha, fica agendada nova tentativa e o erro aparece no painel', $out);
$s = $getSheet($SHEET); $s['shared'] = 'editor'; $putSheet($SHEET, $s);
$cron();
ok(Database::value('SELECT status FROM sheet_outbox WHERE id = :i', ['i' => $item['id']]) === 'PENDING' && $values()[$i12][$C['address']] === 'Rua Teste, 12', 'antes do horário da nova tentativa o item não é reenviado');
Database::run('UPDATE sheet_outbox SET next_attempt_at = NOW() - INTERVAL 1 MINUTE WHERE id = :i', ['i' => $item['id']]);
$extBefore = $count('SELECT COUNT(*) FROM external_sheet_changes');
$out = $cron();
$v = $values();
ok(str_contains($out, '1 linha(s) escrita(s)') && $v[$i12][$C['g1_phone']] === '(11) 98888-7777' && $v[$i12][$C['address']] === 'Rua da Fila, 12' && $v[$i12][$C['observations']] === '\'=IMPORTXML("http://x","//a")',
    'na tentativa seguinte a linha é escrita; valor que começa com "=" vai com apóstrofo (não vira fórmula)', $out);
ok(preg_match('~^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$~', (string) $v[$i12][84]) === 1 && $v[$i12][85] === 'flaviospina@scseduca.com.br' && Database::value('SELECT status FROM sheet_outbox WHERE id = :i', ['i' => $item['id']]) === 'DONE'
    && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'SYNC_OUT' AND entity = 'students' AND entity_id = :i", ['i' => $s12]) === 1, 'ÚLTIMA ALTERAÇÃO e ALTERADO POR preenchidos; item concluído e auditado (SYNC_OUT)');
ok(str_contains($cron(), 'sem mudança') && $count('SELECT COUNT(*) FROM external_sheet_changes') === $extBefore && RowState::decode(RowState::forStudent($tabId, $s12)['row_snapshot_enc'])['observations'] === '=IMPORTXML("http://x","//a")',
    'a própria escrita do sistema não é confundida com alteração externa');
ok(!str_contains($dump('audit_log') . $dump('sheet_log_outbox'), '98888-7777') && !str_contains($dump('audit_log'), 'Rua da Fila'), 'o que foi escrito não aparece na auditoria (só os nomes das colunas)');

// ---------------------------------------------------------------------------------------------------------------
echo "== Conflitos\n";
$s14 = $sid($name(14)); $i14 = $find($name(14)); $old14 = $values()[$i14][$C['g1_phone']];
SheetOutbox::studentChanged($s14, ['g1_phone' => '(11) 97000-0001', 'address' => 'Rua do Sistema, 14'], 'flaviospina@scseduca.com.br');
$edit(static function (array &$v) use ($i14, $C): void { $v[$i14][$C['g1_phone']] = '(11) 96000-0002'; $v[$i14][$C['origin_school']] = 'EMEF Conflito'; }, $MARIA);
$out = $cron();
$run = $lastRun(); $v = $values();
$conf = Database::row("SELECT * FROM sync_conflicts WHERE status = 'PENDING' ORDER BY id DESC LIMIT 1");
ok(str_contains($out, '1 conflito(s)') && $conf !== null && $conf['field_name'] === 'g1_phone' && (int) $conf['entity_id'] === $s14 && (int) $run['conflicts'] === 1 && ($codes((int) $run['id'])['CONFLITO'] ?? 0) === 1,
    'mesma coluna alterada na planilha e no sistema: conflito registrado', $out);
ok($v[$i14][$C['g1_phone']] === '(11) 96000-0002' && $v[$i14][$C['address']] === 'Rua do Sistema, 14' && $plain($s14, 'address') !== null, 'nada é sobrescrito na coluna em conflito; a outra coluna do mesmo aluno é escrita normalmente');
ok(Database::value('SELECT column_header FROM external_sheet_changes ORDER BY id DESC LIMIT 1') === $header[$C['origin_school']] && $count("SELECT COUNT(*) FROM external_sheet_changes WHERE sync_run_id = :r", ['r' => $run['id']]) === 1,
    'a coluna alterada só na planilha entra normalmente como alteração externa; a coluna em conflito não');
$held = Database::row('SELECT * FROM sheet_outbox WHERE id = :i', ['i' => $conf['outbox_id']]);
ok($held['status'] === 'CONFLICT' && array_keys(SheetOutbox::decode($held)['fields']) === ['g1_phone'] && !str_contains(serialize($conf), '96000') && !str_contains(serialize($conf), '97000')
    && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'SYNC_CONFLITO' AND entity_id = :i", ['i' => $s14]) === 1, 'a escrita da coluna em conflito fica retida; os três valores ficam cifrados; auditado');
ok(str_contains($cron(), 'sem mudança') && $count("SELECT COUNT(*) FROM sync_conflicts WHERE status = 'PENDING'") === 1, 'o conflito aguarda a decisão sem se repetir a cada ciclo');
$b->get('/admin/sincronizacao');
ok($b->has('Conflitos <span class="badge text-bg-danger">1</span>') && !$b->has('96000-0002') && !$b->has('97000-0001') && $b->has('Mostrar os valores completos'), 'painel mostra o conflito com os valores mascarados');
$b->post("/admin/sincronizacao/conflitos/{$conf['id']}/ver");
ok($b->has('(11) 96000-0002') && $b->has('(11) 97000-0001') && $b->has($old14) && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'VER_SENSIVEL' AND entity_id = :i", ['i' => $s14]) === 1, 'ver os valores completos de um conflito é possível e fica auditado como leitura sensível');
$b->get('/admin/sincronizacao');
$b->post("/admin/sincronizacao/conflitos/{$conf['id']}", ['decisao' => 'SISTEMA', 'observacao' => 'Confirmado por telefone']);
ok($b->has('Vale o valor do sistema') && Database::value('SELECT status FROM sync_conflicts WHERE id = :i', ['i' => $conf['id']]) === 'KEEP_SYSTEM' && Database::value('SELECT status FROM sheet_outbox WHERE id = :i', ['i' => $held['id']]) === 'PENDING', 'decisão "vale o sistema": a escrita retida volta para a fila');
$out = $cron();
ok($values()[$i14][$C['g1_phone']] === '(11) 97000-0001' && Database::value('SELECT status FROM sheet_outbox WHERE id = :i', ['i' => $held['id']]) === 'DONE' && str_contains($cron(), 'sem mudança'), 'o valor do sistema é escrito por cima do valor da planilha, como decidido', $out);
$b->post("/admin/sincronizacao/conflitos/{$conf['id']}", ['decisao' => 'PLANILHA']);
ok($b->has('já foi resolvido'), 'conflito já resolvido não aceita nova decisão');

$s16 = $sid($name(16)); $i16 = $find($name(16));
SheetOutbox::studentChanged($s16, ['address' => 'Rua do Sistema, 16'], 'flaviospina@scseduca.com.br');
$edit(static function (array &$v) use ($i16, $C): void { $v[$i16][$C['address']] = 'Rua da Planilha, 16'; }, $MARIA);
$cron();
$conf2 = Database::row("SELECT * FROM sync_conflicts WHERE status = 'PENDING' ORDER BY id DESC LIMIT 1");
$b->get('/admin/sincronizacao');
$b->post("/admin/sincronizacao/conflitos/{$conf2['id']}", ['decisao' => 'PLANILHA']);
$extBefore = $count('SELECT COUNT(*) FROM external_sheet_changes');
$out = $cron();
ok($b->has('Vale o valor da planilha') && Database::value('SELECT status FROM sheet_outbox WHERE id = :i', ['i' => $conf2['outbox_id']]) === 'CANCELLED' && $values()[$i16][$C['address']] === 'Rua da Planilha, 16'
    && $plain($s16, 'address') === 'Rua da Planilha, 16' && $count('SELECT COUNT(*) FROM external_sheet_changes') === $extBefore + 1, 'decisão "vale a planilha": escrita cancelada, o sistema adota o valor da planilha e a alteração externa fica registrada', $out);

$s18 = $sid($name(18)); $i18 = $find($name(18));
SheetOutbox::studentChanged($s18, ['address' => 'Rua Igual, 18'], 'flaviospina@scseduca.com.br');
$edit(static function (array &$v) use ($i18, $C): void { $v[$i18][$C['address']] = 'Rua Igual, 18'; }, $MARIA);
$cron();
ok($count("SELECT COUNT(*) FROM sync_conflicts WHERE entity_id = :i", ['i' => $s18]) === 0 && $count("SELECT COUNT(*) FROM sheet_outbox WHERE entity_id = :i AND status = 'DONE'", ['i' => $s18]) === 1, 'planilha e sistema alterados para o MESMO valor: não é conflito');

$s19 = $sid($name(19)); $i19 = $find($name(19));
SheetOutbox::studentChanged($s19, ['address' => 'Rua Cancelada, 19'], 'flaviospina@scseduca.com.br');
$q = (int) Database::value("SELECT id FROM sheet_outbox WHERE entity_id = :i AND status = 'PENDING'", ['i' => $s19]);
$b->get('/admin/sincronizacao');
ok($b->has("/admin/sincronizacao/fila/{$q}") && $b->has('aguardando envio') && !$b->has('Rua Cancelada'), 'fila de escrita visível no painel, só com os nomes das colunas');
$b->post("/admin/sincronizacao/fila/{$q}", ['acao' => 'cancelar']);
$cron();
ok($b->has('escrita cancelada') && Database::value('SELECT status FROM sheet_outbox WHERE id = :i', ['i' => $q]) === 'CANCELLED' && $values()[$i19][$C['address']] === 'Rua Teste, 19' && $plain($s19, 'address') === 'Rua Teste, 19', 'item cancelado pelo administrador: nada é escrito e vale o que está na planilha');

// ---------------------------------------------------------------------------------------------------------------
echo "== Aba renomeada, leitura ao abrir a tela, relatórios e permissões\n";
$s = $getSheet($SHEET); $s['tabs'][0]['title'] = 'BD 2027'; $putSheet($SHEET, $s);
$edit(static function (array &$v) use ($find, $name, $C): void { $v[$find($name(41))][$C['origin_school']] = 'EMEF Renomeada'; }, $MARIA);
$out = $cron();
ok(Database::value('SELECT tab_title FROM connected_sheet_tabs WHERE id = :i', ['i' => $tabId]) === 'BD 2027' && (int) $lastRun()['external_changes'] === 1, 'aba renomeada na planilha: reconhecida pelo identificador e a leitura continua', $out);

Database::run("UPDATE sheet_tab_sync SET last_read_at = NOW() - INTERVAL 2 HOUR WHERE tab_id = :t", ['t' => $tabId]);
$edit(static function (array &$v) use ($find, $name, $C): void { $v[$find($name(42))][$C['origin_school']] = 'EMEF Oportuna'; }, $MARIA);
$b->get('/admin/sincronizacao');
$run = $lastRun();
ok($run['trigger_type'] === 'OPORTUNISTA' && (int) $run['external_changes'] === 1 && $b->has('EMEF Oportuna') && $b->has('ao abrir a tela'), 'leitura atrasada (cron parado): ao abrir a tela a aba é conferida na hora');
Database::run("UPDATE cron_runs SET started_at = NOW() - INTERVAL 3 HOUR WHERE job_name = 'sync_sheets'");
$b->get('/admin/sincronizacao');
ok($b->has('O cron da sincronização não está rodando'), 'painel avisa quando o cron da sincronização parou');
$b->post("/admin/sincronizacao/abas/{$tabId}/sincronizar");
ok(str_contains($b->alerts(), 'Nada mudou'), '"Sincronizar agora" funciona e informa o resultado');

$b->get('/admin/sincronizacao/execucoes/' . $run['id']);
ok($b->status === 200 && $b->has('Sincronização da BD') && $b->has('href="' . $BASE . '/admin/sincronizacao">Voltar') && $b->has('Alterações feitas na planilha'), 'relatório de uma sincronização abre dentro da seção Sincronização');
$runBlock = (int) Database::value("SELECT sync_run_id FROM sync_findings WHERE code = 'LINHA_SUMIU' ORDER BY id LIMIT 1");
$b->get("/admin/sincronizacao/execucoes/{$runBlock}");
ok($b->has("/admin/sincronizacao/execucoes/{$runBlock}/exportar") && $b->has('Linha que sumiu da aba') && $b->has("/admin/sincronizacao/execucoes/{$runBlock}?codigo=LINHA_SUMIU"), 'relatório com inconsistências: explicação por tipo, filtro e botão do CSV apontam para a seção Sincronização');
$b->get("/admin/sincronizacao/execucoes/{$runBlock}/exportar");
ok($b->status === 200 && str_contains($b->headers, 'text/csv') && str_contains($b->body, 'LINHA_SUMIU') && str_contains($b->headers, 'sincronizacao-' . $runBlock), 'CSV das inconsistências da sincronização');
$b->get('/admin/importacoes/execucoes/' . $run['id']);
ok($b->status === 404, 'execução de sincronização não abre pela rota das importações');
$b->get('/admin/sincronizacao/alteracoes');
ok($b->status === 200 && $b->has('EMEF Oportuna') && $b->has($count('SELECT COUNT(*) FROM external_sheet_changes') . ' registro(s)'), 'histórico completo das alterações externas');
$b->get('/admin');
ok($b->has('conflito(s) aguardando decisão') === ($count("SELECT COUNT(*) FROM sync_conflicts WHERE status = 'PENDING'") > 0) && $b->has('cuja linha sumiu da planilha'), 'painel da administração avisa das pendências da sincronização');
$b->get('/admin/configuracoes');
ok($b->has('sync.mass_change_pct') && $b->has('sync.alert_external_changes'), 'configurações da sincronização disponíveis (limite de mudança em massa e alerta por e-mail)');

$roleProf = (int) Database::value("SELECT id FROM roles WHERE code = 'PROFESSOR'");
Database::insert('users', ['email' => 'prof.teste@scseduca.com.br', 'full_name' => 'Prof Teste', 'role_id' => $roleProf, 'is_active' => 1, 'created_by' => 1]);
$p = new Browser($BASE, $MOCK);
$p->login(['email' => 'prof.teste@scseduca.com.br', 'sub' => 'sub-prof', 'hd' => 'scseduca.com.br', 'email_verified' => true, 'name' => 'Prof Teste']);
$p->get('/admin/sincronizacao');
$denied = $p->status === 403;
$p->get('/');
$p->post("/admin/sincronizacao/abas/{$tabId}/leitura", ['ligar' => '0']);
ok($denied && $p->status === 403 && $count('SELECT sync_enabled FROM connected_sheets WHERE id = :i', ['i' => $idSheet]) === 1, 'professor não acessa a tela nem as ações de sincronização');
$anon = new Browser($BASE, $MOCK);
$anon->req('POST', $BASE . "/admin/sincronizacao/abas/{$tabId}/sincronizar", [], false);
ok($anon->status !== 200, 'sem login não há sincronização manual');
$b->setGoogleUser($flavio);
$b->get('/admin/sincronizacao');
$b->req('POST', $BASE . "/admin/sincronizacao/abas/{$tabId}/escrita", ['ligar' => '0'], true, ['Origin: ' . preg_replace('~^(https?://[^/]+).*~', '$1', $BASE)]);
ok($b->status === 403 || $b->status === 419 || $count('SELECT out_enabled FROM connected_sheets WHERE id = :i', ['i' => $idSheet]) === 1, 'ação sem o código CSRF é recusada');

// ---------------------------------------------------------------------------------------------------------------
echo "== Remoção em massa, desligar e integridade\n";
$edit(static function (array &$v): void { array_splice($v, 40, 15); }, $MARIA);
$pend = $count("SELECT COUNT(*) FROM sheet_sync_state WHERE status = 'PENDING_CONFIRMATION'");
$out = $cron();
ok(str_contains($out, 'blocked') && str_contains((string) RowState::tabSync($tabId)['blocked_reason'], 'não estão mais na aba') && $count("SELECT COUNT(*) FROM sheet_sync_state WHERE status = 'PENDING_CONFIRMATION'") === $pend,
    '15 linhas apagadas de uma vez: ninguém é marcado como ausente e a leitura é suspensa', $out);
$b->get('/admin/sincronizacao');
$b->post("/admin/sincronizacao/abas/{$tabId}/leitura", ['ligar' => '0']);
$row = Database::row('SELECT sync_enabled, out_enabled FROM connected_sheets WHERE id = :i', ['i' => $idSheet]);
ok((int) $row['sync_enabled'] === 0 && (int) $row['out_enabled'] === 0 && str_contains($cron(), 'Nenhuma aba com leitura automática ligada'), 'desligar a leitura desliga também a escrita; o cron para de tocar na planilha');
$chain = AuditLog::verifyChain();
ok(($chain['ok'] ?? false) === true, 'cadeia de hash da auditoria íntegra depois de tudo', json_encode($chain));
$all = $dump('audit_log') . $dump('security_events') . $dump('sheet_log_outbox') . $dump('external_sheet_changes') . $dump('sync_findings') . $dump('cron_runs');
$leaks = array_filter(['96000-0002', '97000-0001', 'Rua da Planilha', 'Rua do Sistema', 'Insulina', $cpf(5), $name(14)], static fn(string $x): bool => str_contains($all, $x));
ok($leaks === [], 'varredura final: nenhum telefone, endereço, CPF, dado de saúde ou nome completo em auditoria, eventos, fila da planilha de logs, relatórios e cron', implode(', ', $leaks));
ok($count("SELECT COUNT(*) FROM students_history WHERE origin = 'FORA_DA_APLICACAO'") === 0 && $count("SELECT COUNT(*) FROM security_events WHERE kind LIKE '%FORA_DA_APLICACAO%'") === 0, 'nenhuma gravação da sincronização foi classificada como "fora da aplicação"');

finish();
