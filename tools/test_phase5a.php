<?php
// tools/test_phase5a.php — importações: sorteio da SEEDUC (PDF), aba BD (ficha completa) e listas de turmas em blocos.
// Tudo com dados FICTÍCIOS: planilhas no emulador do Google e um PDF sintético gerado aqui.
// Pré-requisitos: app em 127.0.0.1:8088 (/celef/public), emulador em localhost:8090, banco recriado (tools/reset_test_db.sh).
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/bootstrap.php';
require __DIR__ . '/lib_test.php';

use App\Database;
use App\Import\BdImporter;
use App\Import\BdLayout;
use App\Import\FieldParser;
use App\Import\ImportException;
use App\Import\LotteryPdfParser;
use App\Import\PdfTextExtractor;
use App\Import\TurmasImporter;
use App\Security\AuditLog;
use App\Security\Crypto;

$BASE = rtrim((string) App\Config::get('BASE_URL'), '/');
$MOCK = '/dev/shm/mock_google';
@mkdir("$MOCK/sheets", 0700, true);
$putSheet = static function (string $id, array $s) use ($MOCK): void { file_put_contents("$MOCK/sheets/$id.json", json_encode($s, JSON_UNESCAPED_UNICODE)); };
$getSheet = static fn(string $id): array => json_decode((string) file_get_contents("$MOCK/sheets/$id.json"), true);
$count = static fn(string $sql, array $p = []): int => (int) Database::value($sql, $p);
$findings = static fn(int $run): array => array_column(Database::rows('SELECT code, COUNT(*) n FROM sync_findings WHERE sync_run_id = :r GROUP BY code', ['r' => $run]), 'n', 'code');
$lastRun = static fn(string $kind): array => Database::row('SELECT * FROM sync_runs WHERE kind = :k ORDER BY id DESC LIMIT 1', ['k' => $kind]) ?? [];

$flavio = ['email' => 'flaviospina@scseduca.com.br', 'sub' => 'sub-flavio', 'hd' => 'scseduca.com.br', 'email_verified' => true, 'name' => 'Flávio Spina'];
$celef = ['email' => 'celef@scseduca.com.br', 'sub' => 'sub-celef', 'hd' => 'scseduca.com.br', 'email_verified' => true, 'name' => 'CELEF'];

// ---------------------------------------------------------------------------------------------------------------
echo "== Unidades: interpretação de valores\n";
ok(FieldParser::date('15/03/2014') === '2014-03-15' && FieldParser::date('5/3/14') === '2014-03-05' && FieldParser::date('2014-03-15T10:00:00') === '2014-03-15' && FieldParser::date('15/03/2014 08:10:00') === '2014-03-15', 'datas: dd/mm/aaaa, dd/mm/aa, ISO e com hora');
ok(FieldParser::date('41713') === '2014-03-15' && FieldParser::date('31/02/2015') === false && FieldParser::date('amanhã') === false && FieldParser::date('  ') === null && FieldParser::date('-') === null, 'datas: serial de planilha; inválida = false; vazia = null');
$cpfOk = test_cpf('123456789'); $cpfZero = test_cpf('012345678');
ok(FieldParser::cpf(substr($cpfOk, 0, 3) . '.' . substr($cpfOk, 3, 3) . '.' . substr($cpfOk, 6, 3) . '-' . substr($cpfOk, 9))['valid'] && FieldParser::cpf(ltrim($cpfZero, '0')) === ['digits' => $cpfZero, 'valid' => true]
    && FieldParser::cpf('111.111.111-11')['valid'] === false && FieldParser::cpf('')['digits'] === null, 'CPF: com pontuação, zero à esquerda perdido pela planilha, inválido e vazio');
ok(FieldParser::bool('Sim') === true && FieldParser::bool('VERDADEIRO') === true && FieldParser::bool('TRUE') === true && FieldParser::bool('não') === false && FieldParser::bool('FALSO') === false && FieldParser::bool('talvez') === null && FieldParser::bool('') === null, 'sim/não em várias grafias (inclui VERDADEIRO/FALSO das caixas de seleção)');
ok(FieldParser::grade('6º') === 6 && FieldParser::grade('6º ANO 2027') === 6 && FieldParser::grade('2027') === null && FieldParser::grade('x') === null && FieldParser::letter('6º A') === 'A' && FieldParser::letter('b') === 'B' && FieldParser::letter('AB') === null, 'ano escolar e letra da turma');
ok(FieldParser::weekday('Segunda-feira') === 1 && FieldParser::weekday('sexta') === 5 && FieldParser::weekday('3ª') === 2 && FieldParser::timeRange('8h - 9h40') === ['08:00:00', '09:40:00'] && FieldParser::timeRange('13:30 às 15:10') === ['13:30:00', '15:10:00'] && FieldParser::period('13:30:00') === 'TARDE', 'dia da semana, faixa de horário e período');
$t = FieldParser::classTitle('6º ANO - A - Segunda-feira (8h - 9h40) - Carla Mendes');
$f = FieldParser::classTitle('7º ANO - D - SALA FECHADA');
ok($t === ['grade' => 6, 'letter' => 'A', 'closed' => false, 'weekday' => 1, 'starts_at' => '08:00:00', 'ends_at' => '09:40:00', 'teacher' => 'Carla Mendes'] && $f['closed'] === true && $f['letter'] === 'D' && FieldParser::classTitle('TOTAL DE ALUNOS') === null, 'título de bloco de turma (com professor e "SALA FECHADA")');

echo "== Unidades: cabeçalho da BD\n";
// as 83 colunas da aba BD, na ordem real: 77 campos conhecidos + "Idade" + 5 colunas sem título
$header = [];
foreach (BdLayout::FIELDS as $field => [$title]) {
    $header[] = $title;
    if ($field === 'school_email') { $header[] = ''; $header[] = ''; }
    if ($field === 'letter' || $field === 'lives_with' || $field === 'reenrollment_status') { $header[] = ''; }
    if ($field === 'birth_date') { $header[] = 'Idade'; }
}
$layout = BdLayout::resolve($header);
ok(count($header) === 83 && count($layout['map']) === 77 && $layout['missing'] === [] && $layout['unknown'] === [], 'as 83 colunas da BD: 77 campos reconhecidos, nenhum faltando, nenhum desconhecido');
$variant = $header; $variant[array_search('Nome do aluno', $header, true)] = "  nome do  ALUNO:\n"; $variant[] = 'Coluna Nova';
$l2 = BdLayout::resolve($variant);
ok(isset($l2['map']['full_name']) && count($l2['unknown']) === 1 && str_contains($l2['unknown'][0], 'Coluna Nova'), 'cabeçalho tolera maiúsculas, espaços e quebra de linha; coluna nova é apontada');
ok(BdLayout::resolve(['Nº', 'NOME', 'E-MAIL'])['required_missing'] === ['Nome do aluno'], 'aba que não é a BD é detectada pela coluna obrigatória');
$col = array_flip(array_map(static fn($i) => $i, $layout['map']));    // índice → campo
$bdRow = static function (array $data) use ($layout, $header): array {
    $r = array_fill(0, count($header), '');
    foreach ($data as $k => $v) { $r[$layout['map'][$k] ?? throw new RuntimeException("campo $k")] = (string) $v; }
    return $r;
};

echo "== Unidades: leitor de PDF e sorteio\n";
$pdf = test_lottery_pdf([
    ['grade' => 1, 'period' => 'Manhã', 'rows' => [[1, 957, 'ANA TESTE DA SILVA', true], [2, 12, "JOÃO D\u{2019}ÁVILA (NETO)", true], [3, 300, 'BIA RESERVA LIMA', false], [5, 301, 'CAIO RESERVA', false], [null, 77, 'SEM NUMERO SOUZA', false]]],
    ['grade' => 6, 'period' => 'Vespertino', 'rows' => [[1, 5, 'DANI TARDE ROCHA', true], [2, 6, 'EVA TARDE', false], [3, 957, 'INSCRICAO REPETIDA', false]]],
]);
$pages = (new PdfTextExtractor())->extract($pdf);
ok(count($pages) === 2 && count(array_filter($pages[0]['rects'], static fn($r) => $r['rgb'] === [1.0, 1.0, 0.0])) === 2 && count(array_filter($pages[0]['texts'], static fn($t) => $t['rot'])) === 1, 'PDF: 2 páginas, retângulos amarelos e texto girado identificados');
$parsed = (new LotteryPdfParser())->parsePdf($pdf);
$byInsc = array_column($parsed['candidatos'], null, 'inscription');
ok(count($parsed['candidatos']) === 8 && $parsed['secoes'][0]['classificados'] === 2 && $parsed['secoes'][0]['reserva'] === 3 && $parsed['secoes'][0]['sem_classificacao'] === 1 && $parsed['secoes'][1]['period'] === 'TARDE', 'sorteio: seções, classificados (amarelo) × reserva e linhas sem classificação');
ok($byInsc[12]['name'] === "JOÃO D\u{2019}ÁVILA (NETO)" && $byInsc[12]['list_status'] === 'CLASSIFICADO' && $byInsc[77]['classification'] === null && $byInsc[77]['list_status'] === 'RESERVA' && $parsed['idiomas'] === ['Inglês'], 'sorteio: acentos, parênteses, idioma e linha só com inscrição');
$avisos = implode(' | ', $parsed['avisos']);
ok(str_contains($avisos, 'Inscrição 957 aparece mais de uma vez') && str_contains($avisos, 'salto(s): 3→5') && str_contains($avisos, '1 linha(s) sem número de classificação'), 'sorteio: avisos de inscrição repetida, salto na numeração e linhas sem classificação');
$txt = (new LotteryPdfParser())->parseText("1º ANO - MANHÃ\n1 957 ANA TESTE\n2 12 JOAO\nCADASTRO RESERVA\n3 300 BIA\n77 SEM NUMERO\n\n6º ANO - VESPERTINO\n1 5 DANI\n", 'Inglês');
ok(count($txt['candidatos']) === 5 && $txt['candidatos'][2]['list_status'] === 'RESERVA' && $txt['candidatos'][3]['classification'] === null && $txt['candidatos'][4]['list_status'] === 'CLASSIFICADO', 'sorteio por texto colado (alternativa ao PDF)');
$err = static function (callable $fn): string { try { $fn(); } catch (ImportException $e) { return $e->getMessage(); } return ''; };
ok(str_contains($err(fn() => (new PdfTextExtractor())->extract('GIF89a...')), 'não é um PDF') && str_contains($err(fn() => (new PdfTextExtractor())->extract("%PDF-1.4\n1 0 obj << /Encrypt 5 0 R >> endobj")), 'protegido')
    && str_contains($err(fn() => (new PdfTextExtractor())->extract("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n")), 'páginas'), 'PDF inválido, protegido ou sem páginas: mensagem clara em vez de erro');

echo "== Unidades: blocos da planilha de turmas\n";
$tab6 = [
    [], ['', 'PREFEITURA MUNICIPAL', '', '', ''],
    ['', '6º ANO - A - Segunda-feira (8h - 9h40) - Carla Mendes'],
    ['', 'Nº', 'NOME', 'Observações', 'Imagem', 'Saida'],
    ['', '1', 'ANA BEATRIZ SOUZA LIMA', '', 'TRUE', 'FALSE'],
    ['', '2', 'Bruno Costa Pereira', '', 'VERDADEIRO', 'FALSO'],
    ['', '3', 'EDUARDO MARTINS', 'DESISTENTE', 'FALSE', 'FALSE'],
    ['', '4', 'HELENA PRADO NOVA', '', 'TRUE', 'TRUE'],
    ['', '5', '', '', 'FALSE', 'FALSE'], ['', '6', '', '', 'FALSE', 'FALSE'],
    ['', 'TOTAL DE ALUNOS MATRICULADOS NA TURMA', '', '4'],
    [],
    ['', '6º ANO - B - Terça-feira (13h30 - 15h10) - João Paulo'],
    ['', 'Nº', 'NOME', 'Observações', 'Imagem', 'Saida'],
    ['', '1', 'IGOR SILVA NOVO', '', 'TRUE', 'FALSE'],
    ['', '2', 'ANA BEATRIZ SOUZA LIMA', '', 'TRUE', 'FALSE'],         // mesma aluna em duas turmas
    ['', '3', 'FERNANDA ROCHA', '', 'TRUE', 'FALSE'],                 // na BD está no 6A
    ['', 'TOTAL DE ALUNOS MATRICULADOS NA TURMA', '', '3'],
];
$blocks = TurmasImporter::readBlocks($tab6);
ok(count($blocks) === 2 && $blocks[0]['info']['letter'] === 'A' && count($blocks[0]['students']) === 4 && $blocks[0]['vacancies'] === 2 && $blocks[1]['info']['teacher'] === 'João Paulo' && count($blocks[1]['students']) === 3, 'dois blocos na mesma aba; vagas numeradas sem nome não viram aluno');
ok($blocks[0]['students'][1] === ['row' => 6, 'num' => 2, 'name' => 'Bruno Costa Pereira', 'obs' => null, 'img' => true, 'out' => false] && $blocks[0]['students'][2]['obs'] === 'DESISTENTE', 'linha do aluno: número, nome, observação e caixas Imagem/Saída');

// ---------------------------------------------------------------------------------------------------------------
echo "== Preparação: conta técnica e planilhas fictícias\n";
$CARO = 'CAROMETRO_ficticio_abcdefghijklmnopqrstu'; $TURMAS = 'TURMAS2027_ficticia_abcdefghijklmnopqrst';
$cAna = test_cpf('111222333'); $cBruno = test_cpf('044555666'); $cEdu = test_cpf('222333444'); $cFer = test_cpf('333444555'); $cG1 = test_cpf('555666777'); $cG2 = test_cpf('666777888'); $cMae = test_cpf('777888999');
$fmt = static fn(string $c): string => substr($c, 0, 3) . '.' . substr($c, 3, 3) . '.' . substr($c, 6, 3) . '-' . substr($c, 9);
$bdRows = [
    $header,
    // linha 2: versão antiga da Ana (mesmo CPF da linha 11) → DUPLICADO_CPF, vale a de baixo
    $bdRow(['full_name' => 'Ana Beatriz Souza Lima', 'cpf' => $fmt($cAna), 'grade' => '6', 'letter' => 'B', 'g1_phone' => '(11) 90000-0000']),
    // linha 3: CPF como número, sem o zero à esquerda
    $bdRow(['form_submitted_at' => '02/02/2026 10:15:00', 'full_name' => 'Bruno Costa Pereira', 'cpf' => ltrim($cBruno, '0'), 'grade' => '6º', 'letter' => 'A', 'birth_date' => '41713', 'weekday' => 'Segunda-feira', 'time_range' => '8h - 9h40', 'teacher' => 'Carla Mendes', 'image_consent' => 'Não', 'exit_authorized' => 'Não']),
    // linha 4: CPF inválido e data impossível
    $bdRow(['full_name' => 'Carla Dias Moreira', 'cpf' => '123.456.789-00', 'birth_date' => '31/02/2015', 'grade' => '7', 'letter' => 'B', 'weekday' => 'Quarta', 'time_range' => '10h - 11h40', 'image_consent' => 'Sim']),
    // linha 5: sem CPF nem e-mail, sem turma
    $bdRow(['full_name' => 'Daniel Alves Pinto', 'birth_date' => '01/09/2013', 'image_consent' => 'talvez']),
    // linha 6: desistente
    $bdRow(['full_name' => 'Eduardo Martins', 'cpf' => $cEdu, 'grade' => '6', 'letter' => 'A', 'withdrawal_reason' => 'Mudou de cidade', 'withdrawn_on' => '10/05/2027', 'image_consent' => 'Não']),
    // linha 7: e-mail inválido e tentativa de fórmula nas observações
    $bdRow(['full_name' => 'Fernanda Rocha', 'cpf' => $cFer, 'school_email' => 'fernanda@@scseduca', 'grade' => '6', 'letter' => 'A', 'observations' => '=HYPERLINK("http://x","clique")', 'image_consent' => 'Sim']),
    // linha 8: só lixo, sem nome
    $bdRow(['grade' => '9', 'letter' => 'Z', 'observations' => 'linha perdida']),
    // linhas 9 e 10: homônimos com CPFs diferentes
    $bdRow(['full_name' => 'Gabriel Nunes', 'cpf' => $cG1, 'grade' => '8', 'letter' => 'C', 'birth_date' => '10/10/2012']),
    $bdRow(['full_name' => 'GABRIEL NUNES', 'cpf' => $cG2, 'grade' => '8', 'letter' => 'D', 'birth_date' => '11/11/2012']),
    // linha 11: Ana, ficha completa
    $bdRow(['form_submitted_at' => '01/02/2026 09:30:12', 'school_email' => 'Ana.Lima@scseduca.com.br', 'full_name' => 'Ana Beatriz Souza Lima', 'observations' => 'Usa óculos', 'grade' => '6', 'letter' => 'A',
        'weekday' => 'Segunda-feira', 'time_range' => '8h - 9h40', 'teacher' => 'Carla Mendes', 'birth_date' => '15/03/2014', 'birth_city' => 'São Caetano do Sul', 'rg' => '55.444.333-2', 'birth_state' => 'sp', 'cpf' => $fmt($cAna),
        'origin_school' => 'EMEF Fictícia', 'g1_name' => 'Maria Souza Lima', 'g1_rg' => '11.222.333-4', 'g1_cpf' => $fmt($cMae), 'g1_phone' => '(11) 91234-5678', 'g1_phone2' => '+55 11 4000-1000',
        'g2_name' => 'José Lima', 'g2_cpf' => '000.000.000-00', 'g2_phone' => '(11) 97777-6666', 'address' => 'Rua das Flores, 100, Centro', 'address_complement' => 'Apto 12', 'residential_phone' => '(11) 4222-0000',
        'guardian_email' => 'Maria.Lima@Example.com', 'h_allergy_medication' => 'Sim', 'h_which_medication' => 'Dipirona', 'h_disability' => 'Não', 'h_asthmatic' => 'Sim', 'h_disorder' => 'Sim', 'h_which_disorder' => 'TEA', 'h_support_level' => 'Nível 1',
        'emergency_name' => 'Tia Rosa', 'emergency_relationship' => 'Tia', 'emergency_phone' => '(11) 95555-4444', 'image_consent' => 'Sim', 'exit_authorized' => 'Não',
        'p1_name' => 'Avó Lúcia', 'p1_relationship' => 'Avó', 'p1_phone' => '(11) 93333-2222', 'filled_by' => 'Maria Souza Lima', 'parents_separated' => 'Sim', 'lives_with' => 'Mãe',
        'photo_ref' => 'ana.jpg', 'has_photo' => 'Sim', 'skin_color' => 'Parda', 'x_apm' => 'Pago', 'reenrollment_status' => 'Rematriculado', 'reenrolled_date' => '05/11/2026', 'reenrolled_time' => '14:20:00']),
];
$bdRows[2][array_search('Idade', $header, true)] = '12';
$putSheet($CARO, ['title' => 'CARÔMETRO (fictício)', 'shared' => 'editor', 'owner' => 'celef@scseduca.com.br', 'revisions' => [], 'tabs' => [
    ['gid' => 1, 'title' => 'BD', 'frozen' => 1, 'protected' => [], 'values' => $bdRows],
    ['gid' => 2, 'title' => 'CAROMETRO', 'frozen' => 0, 'protected' => [], 'values' => [['Nº', 'NOME', 'FOTO']]]]]);
$putSheet($TURMAS, ['title' => 'TURMAS-2027 (fictícia)', 'shared' => 'editor', 'owner' => 'celef@scseduca.com.br', 'revisions' => [], 'tabs' => [
    ['gid' => 10, 'title' => 'REMANEJAMENTOS 2027', 'frozen' => 0, 'protected' => [], 'values' => [['ALUNO', 'DE', 'PARA']]],
    ['gid' => 16, 'title' => '6º ANO 2027', 'frozen' => 0, 'protected' => [], 'values' => $tab6],
    ['gid' => 17, 'title' => '7º ANO 2027', 'frozen' => 0, 'protected' => [], 'values' => [
        ['', '7º ANO - B - Quarta-feira (10h - 11h40) - Marta'], ['', 'Nº', 'NOME', 'Observações', 'Imagem', 'Saida'], ['', '1', 'CARLA DIAS MOREIRA', '', 'FALSE', 'FALSE'], ['', '2', '', '', '', ''],
        [], ['', '7º ANO - D - SALA FECHADA'], ['', 'Nº', 'NOME', 'Observações', 'Imagem', 'Saida'], ['', '1', '', '', '', '']]],
    ['gid' => 18, 'title' => '8º ANO 2027', 'frozen' => 0, 'protected' => [], 'values' => [
        ['', '8º ANO - C - Sexta-feira (15h30 - 17h10) - Ivo'], ['', 'Nº', 'NOME', 'Observações', 'Imagem', 'Saida'], ['', '1', 'Gabriel Nunes', '', 'TRUE', 'FALSE'],
        [], ['', 'TURMA NOVA A DEFINIR'], ['', 'Nº', 'NOME', 'Observações', 'Imagem', 'Saida'], ['', '1', 'ALUNO PERDIDO', '', '', '']]],
    ['gid' => 19, 'title' => 'TOTAIS', 'frozen' => 0, 'protected' => [], 'values' => [['TURMA', 'TOTAL']]]]]);

$b = new Browser($BASE, $MOCK);
$b->login($flavio);
$b->get('/admin/importacoes');
ok($b->status === 200 && $b->has('Sorteio da SEEDUC') && $b->has('conta técnica Google não está conectada') && $b->has('Cadastre a planilha CARÔMETRO'), 'tela de importações abre e avisa o que falta (conta técnica e planilhas)');
$b->setGoogleUser($celef); $b->get('/admin/conta-tecnica'); $b->post('/admin/conta-tecnica/conectar'); $b->forwardCallback(); $b->setGoogleUser($flavio);
$b->get('/admin/planilhas');
$b->post('/admin/planilhas', ['spreadsheet_id' => $CARO, 'name' => 'CARÔMETRO', 'sheet_role' => 'ESPELHO_ESCOLA', 'school_year' => '2027']);
$b->get('/admin/planilhas');
$b->post('/admin/planilhas', ['spreadsheet_id' => $TURMAS, 'name' => 'TURMAS-2027', 'sheet_role' => 'ESPELHO_ESCOLA', 'school_year' => '2027']);
$idCaro = (int) Database::value('SELECT id FROM connected_sheets WHERE spreadsheet_id = :s', ['s' => $CARO]);
$idTurmas = (int) Database::value('SELECT id FROM connected_sheets WHERE spreadsheet_id = :s', ['s' => $TURMAS]);
$b->get('/admin/importacoes');
ok($idCaro > 0 && $idTurmas > 0 && $b->has('value="' . $idCaro . '"') && !$b->has('não está conectada'), 'conta técnica conectada e as duas planilhas disponíveis para importar');

// ---------------------------------------------------------------------------------------------------------------
echo "== Sorteio da SEEDUC (PDF)\n";
$b->upload('/admin/importacoes/sorteio/analisar', [], 'arquivo', 'nao-e-pdf.pdf', 'apenas texto comum, nada de PDF', 'application/pdf');
ok($b->has('não é um PDF') && $count('SELECT COUNT(*) FROM admission_candidates') === 0, 'arquivo que não é PDF é recusado pelo conteúdo, não pela extensão');
$b->upload('/admin/importacoes/sorteio/analisar', [], 'arquivo', 'CLASSIFICADOS 2027.pdf', $pdf);
preg_match('~/sorteio/([a-f0-9]{32})~', $b->lastUrl, $tk);
$token = $tk[1] ?? '';
ok($token !== '' && $b->has('Conferência do sorteio') && $b->has('CLASSIFICADOS 2027.pdf') && $b->has('Inscrição 957 aparece mais de uma vez') && $count('SELECT COUNT(*) FROM admission_candidates') === 0, 'PDF lido: tela de conferência com avisos; nada gravado ainda');
$tmp = (string) file_get_contents(STORAGE_PATH . "/tmp/sorteio-{$token}.bin");
ok(!str_contains($tmp, 'ANA TESTE') && !str_contains($tmp, 'candidatos'), 'leitura pendente fica cifrada em storage/tmp (nomes não ficam em claro no disco)');
$outro = new Browser($BASE, $MOCK);
$outro->login(['email' => 'intruso@scseduca.com.br', 'sub' => 'sub-x', 'hd' => 'scseduca.com.br', 'email_verified' => true]);
$outro->get('/admin/importacoes/sorteio/' . $token);
ok($outro->status !== 200 || !$outro->has('Conferência do sorteio'), 'quem não está cadastrado não acessa a conferência');
$b->get('/admin/importacoes/sorteio/' . $token);
$b->post("/admin/importacoes/sorteio/{$token}/gravar", ['school_year' => '1999']);
ok($b->has('Informe o ano letivo') && $count('SELECT COUNT(*) FROM admission_candidates') === 0, 'ano letivo inválido é recusado');
$b->post("/admin/importacoes/sorteio/{$token}/gravar", ['school_year' => '2027']);        // sem marcar "incluir sem classificação"
$run = $lastRun('SORTEIO_PDF');
ok($b->has('Sorteio importado') && $count('SELECT COUNT(*) FROM admission_candidates') === 6 && $count("SELECT COUNT(*) FROM admission_candidates WHERE list_status = 'CLASSIFICADO'") === 3
    && $count('SELECT COUNT(*) FROM admission_candidates WHERE inscription_number = 77') === 0, '6 candidatos gravados: a inscrição repetida e a linha sem classificação (opção desmarcada) ficaram de fora');
ok($run['status'] === 'OK' && $run['file_name'] === 'CLASSIFICADOS 2027.pdf' && strlen((string) $run['file_sha256']) === 64 && !is_file(STORAGE_PATH . "/tmp/sorteio-{$token}.bin"), 'execução registrada com nome e hash do arquivo; temporário apagado');
$dani = Database::row('SELECT * FROM admission_candidates WHERE inscription_number = 5');
ok($dani['grade'] == 6 && $dani['period'] === 'TARDE' && $dani['language'] === 'Inglês' && $dani['outcome'] === 'PENDENTE' && $dani['classification'] == 1, 'candidato com ano, período, idioma, classificação e situação inicial Pendente');

$b->get('/candidatos');
ok($b->status === 200 && $b->has('DANI TARDE ROCHA') && $b->has('6 candidato(s)'), 'lista de candidatos aberta pelo menu');
$b->get('/candidatos?ano=2027&lista=CLASSIFICADO&serie=1');
ok($b->has('ANA TESTE DA SILVA') && !$b->has('BIA RESERVA LIMA') && !$b->has('DANI TARDE ROCHA') && $b->has('2 candidato(s)'), 'filtros por lista e ano escolar');
$b->get('/candidatos?ano=2027&q=davila');
ok($b->has('2 candidato(s)') === false && $b->has('1 candidato(s)') && $b->has('NETO'), 'busca por nome ignora acento e apóstrofo');
$b->post('/candidatos/' . $dani['id'] . '/situacao', ['outcome' => 'CONVOCADO', 'voltar' => '/candidatos?ano=2027']);
$b->post('/candidatos/' . $dani['id'] . '/situacao', ['outcome' => 'MATRICULADO', 'voltar' => 'https://malicioso.example/x']);
$dani2 = Database::row('SELECT * FROM admission_candidates WHERE id = :i', ['i' => $dani['id']]);
ok($dani2['outcome'] === 'MATRICULADO' && $dani2['outcome_by'] !== null && $count('SELECT COUNT(*) FROM admission_candidates_history WHERE id = :i', ['i' => $dani['id']]) >= 2 && str_starts_with($b->lastUrl, $BASE . '/candidatos'), 'situação alterada com histórico; "voltar" externo é ignorado');
$b->post('/candidatos/' . $dani['id'] . '/situacao', ['outcome' => 'INVENTADA']);
ok($b->status === 422, 'situação fora da lista é recusada');

// reimportação: mesmo arquivo com um nome corrigido e, agora, incluindo as linhas sem classificação
$pdf2 = test_lottery_pdf([
    ['grade' => 1, 'period' => 'Manhã', 'rows' => [[1, 957, 'ANA TESTE DA SILVA', true], [2, 12, "JOÃO D\u{2019}ÁVILA (NETO)", true], [3, 300, 'BIA RESERVA LIMA CORRIGIDA', true], [4, 301, 'CAIO RESERVA', false], [null, 77, 'SEM NUMERO SOUZA', false]]],
    ['grade' => 6, 'period' => 'Vespertino', 'rows' => [[1, 5, 'DANI TARDE ROCHA', true], [2, 6, 'EVA TARDE', false]]],
]);
$b->get('/admin/importacoes');
$b->upload('/admin/importacoes/sorteio/analisar', [], 'arquivo', 'CLASSIFICADOS 2027 v2.pdf', $pdf2);
preg_match('~/sorteio/([a-f0-9]{32})~', $b->lastUrl, $tk);
$b->post("/admin/importacoes/sorteio/{$tk[1]}/gravar", ['school_year' => '2027', 'incluir_sem_classificacao' => '1']);
$run2 = $lastRun('SORTEIO_PDF');
$bia = Database::row('SELECT * FROM admission_candidates WHERE inscription_number = 300');
ok($count('SELECT COUNT(*) FROM admission_candidates') === 7 && (int) $run2['rows_created'] === 1 && (int) $run2['rows_updated'] === 2 && $bia['list_status'] === 'CLASSIFICADO' && str_ends_with($bia['full_name'], 'CORRIGIDA'), 'reimportar não duplica: 1 novo (sem classificação), 2 atualizados');
ok(Database::value('SELECT outcome FROM admission_candidates WHERE id = :i', ['i' => $dani['id']]) === 'MATRICULADO' && ($findings((int) $run2['id'])['NOME_ALTERADO'] ?? 0) === 1, 'reimportar preserva a situação já registrada e avisa quando o nome mudou');
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/sorteio/analisar', ['texto' => "9º ANO - NOITE\n1 9001 ZECA NOTURNO\nCADASTRO RESERVA\n2 9002 YARA NOTURNA\n"]);
preg_match('~/sorteio/([a-f0-9]{32})~', $b->lastUrl, $tk);
ok($b->has('texto colado') && $b->has('Noite'), 'alternativa: texto colado chega à mesma conferência');
$b->post("/admin/importacoes/sorteio/{$tk[1]}/gravar", ['school_year' => '2028']);
ok($count('SELECT COUNT(*) FROM admission_candidates WHERE school_year = 2028') === 2 && $count('SELECT COUNT(*) FROM school_years WHERE school_year = 2028') === 1, 'ano letivo novo é criado quando o sorteio é de um ano ainda não cadastrado');

// ---------------------------------------------------------------------------------------------------------------
echo "== Aba BD: simulação\n";
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'CAROMETRO', 'school_year' => '2027', 'modo' => 'simular']);
ok($b->has('não tem as colunas obrigatórias') && $b->has('Nome do aluno'), 'aba errada: mensagem dizendo qual coluna falta');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar']);
ok($b->has('marque a caixa') && $count('SELECT COUNT(*) FROM students') === 0, 'gravar sem marcar a confirmação é recusado');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'simular']);
$sim = $lastRun('BD');
$fs = $findings((int) $sim['id']);
ok($sim['mode'] === 'DRY_RUN' && $sim['status'] === 'OK' && $b->has('SIMULAÇÃO (nada foi gravado)') && $count('SELECT COUNT(*) FROM students') === 0 && $count('SELECT COUNT(*) FROM classes') === 0 && $count('SELECT COUNT(*) FROM enrollments') === 0, 'simulação não grava aluno, turma nem matrícula');
ok((int) $sim['rows_read'] === 9 && (int) $sim['rows_created'] === 8 && json_decode((string) $sim['summary_json'], true)['contagens']['sem_nome'] === 1, 'simulação: 9 linhas com aluno, 8 fichas seriam criadas, 1 linha sem nome pulada');
ok(($fs['DUPLICADO_CPF'] ?? 0) === 1 && ($fs['CPF_INVALIDO'] ?? 0) === 1 && ($fs['CPF_RESP_INVALIDO'] ?? 0) === 1 && ($fs['DATA_INVALIDA'] ?? 0) === 1 && ($fs['SEM_CHAVE'] ?? 0) === 2 && ($fs['SEM_TURMA_INATIVO'] ?? 0) === 1 && !isset($fs['SEM_TURMA']) && ($fs['EMAIL_INVALIDO'] ?? 0) === 1 && ($fs['VALOR_NAO_RECONHECIDO'] ?? 0) === 1,
    'relatório aponta: CPF duplicado, CPF inválido (aluno e responsável), data impossível, linhas sem chave, sem turma, e-mail inválido e resposta fora do padrão', json_encode($fs));
$msgs = implode("\n", array_column(Database::rows('SELECT message FROM sync_findings WHERE sync_run_id = :r', ['r' => $sim['id']]), 'message'));
ok(!str_contains($msgs, 'Souza Lima') && !str_contains($msgs, $cAna) && !str_contains($msgs, '123.456.789-00') && !str_contains($msgs, '91234') && str_contains($msgs, 'Linha 4 (Carla M.)') && str_contains($msgs, '***.***.789-**'), 'relatório traz nome abreviado e CPF mascarado: nenhum dado sensível em claro');
$b->get('/admin/importacoes/execucoes/' . $sim['id'] . '?codigo=CPF_INVALIDO');
ok($b->has('1 registro(s)') && $b->has('limpar filtro') && $b->has('Esta foi uma simulação'), 'tela da execução filtra por tipo de inconsistência');
ok($b->has('Nenhum erro: todas as linhas com aluno foram importadas') && $b->has('CPF do aluno inválido') && $b->has('CPF de responsável inválido') && $b->has('Desistente ou transferido (sem turma)') && $b->has('O que fazer') && $b->has('Baixar este tipo (CSV)'),
    'relatório explica cada tipo (o que significa e o que fazer) e separa CPF do aluno de CPF de responsável');
$auditBefore = $count("SELECT COUNT(*) FROM audit_log WHERE action = 'EXPORTAR'");
$csv = $b->get('/admin/importacoes/execucoes/' . $sim['id'] . '/exportar');
$csvLines = array_values(array_filter(explode("\n", $csv)));
ok($b->status === 200 && str_contains($b->headers, 'text/csv') && str_contains($b->headers, 'attachment; filename="importacao-' . $sim['id'] . '-inconsistencias.csv"') && str_starts_with($csv, "\xEF\xBB\xBF")
    && count($csvLines) === 1 + array_sum($fs) && str_contains($csvLines[0], '"Linha da planilha";"Aluno (abreviado)";Gravidade;Tipo') && str_contains($csv, '4;"Carla M.";AVISO;CPF_INVALIDO;"CPF do aluno inválido"'),
    'lista de inconsistências baixada em CSV (uma linha por achado, com a linha da planilha e o que fazer)', $csvLines[0] . ' | ' . count($csvLines));
ok(!str_contains($csv, 'Souza Lima') && !str_contains($csv, $cAna) && !str_contains($csv, '123.456.789-00') && !str_contains($csv, '91234') && !preg_match('/(^|;)"?[=+\-@]/m', $csv)
    && $count("SELECT COUNT(*) FROM audit_log WHERE action = 'EXPORTAR'") === $auditBefore + 1, 'o CSV não traz dado sensível em claro nem célula que comece como fórmula, e o download fica na auditoria');
$b->get('/admin/importacoes/execucoes/' . $sim['id'] . '/exportar?codigo=SEM_TURMA_INATIVO');
ok(count(array_filter(explode("\n", $b->body))) === 2 && str_contains($b->headers, 'inconsistencias-sem_turma_inativo.csv'), 'o CSV respeita o filtro por tipo');

echo "== Aba BD: gravação\n";
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$w = $lastRun('BD');
ok($w['mode'] === 'WRITE' && $w['status'] === 'OK' && $count('SELECT COUNT(*) FROM students') === 8 && $count('SELECT COUNT(*) FROM students WHERE is_stub = 1') === 0, '8 fichas criadas (a duplicada e a linha sem nome não viram aluno)');
$ana = Database::row("SELECT * FROM students WHERE full_name = 'Ana Beatriz Souza Lima'");
$raw = implode('|', array_map('strval', $ana));
ok($ana['school_email'] === 'ana.lima@scseduca.com.br' && $ana['birth_city'] === 'São Caetano do Sul' && $ana['birth_state'] === 'SP' && (int) $ana['birth_year'] === 2014 && (int) $ana['image_consent'] === 1 && (int) $ana['parents_separated'] === 1 && $ana['form_submitted_at'] === '2026-02-01 09:30:12', 'ficha da Ana: campos em claro normalizados (e-mail minúsculo, UF maiúscula, carimbo do formulário)');
ok(!str_contains($raw, $cAna) && !str_contains($raw, 'Rua das Flores') && !str_contains($raw, '91234') && !str_contains($raw, '2014-03-15') && !str_contains($raw, 'Tia Rosa') && !str_contains($raw, 'Parda') && !str_contains($raw, 'óculos'), 'CPF, endereço, telefone, nascimento, contato de emergência, cor e observações NÃO ficam em claro no banco');
ok(Crypto::decrypt($ana['cpf_enc'], 'students.cpf') === $cAna && $ana['cpf_bidx'] === Crypto::blindIndex($cAna) && Crypto::decrypt($ana['address_enc'], 'students.address') === 'Rua das Flores, 100, Centro' && Crypto::decrypt($ana['guardian_phone_enc'], 'students.guardian_phone') === '(11) 91234-5678', 'os mesmos campos decifram corretamente e o CPF tem índice de busca');
$g = Database::rows('SELECT * FROM student_guardians WHERE student_id = :s ORDER BY position', ['s' => $ana['id']]);
ok(count($g) === 2 && Crypto::decrypt($g[0]['full_name_enc'], 'student_guardians.full_name') === 'Maria Souza Lima' && Crypto::decrypt($g[0]['cpf_enc'], 'student_guardians.cpf') === $cMae && $g[0]['cpf_bidx'] !== null && $g[1]['cpf_bidx'] === null && !str_contains(implode('|', array_map('strval', $g[0])), 'Maria'), 'dois responsáveis cifrados; CPF inválido do segundo é guardado mas não indexado');
$health = json_decode((string) Crypto::decrypt(Database::value('SELECT answers_enc FROM student_health WHERE student_id = :s', ['s' => $ana['id']]), 'student_health.answers'), true);
ok($health['alergia_medicamento'] === true && $health['qual_medicamento'] === 'Dipirona' && $health['deficiencia'] === false && $health['qual_transtorno'] === 'TEA' && $health['nivel_suporte_tea'] === 'Nível 1', 'questionário de saúde inteiro em um JSON cifrado');
ok(Crypto::decrypt(Database::value('SELECT full_name_enc FROM student_pickup_persons WHERE student_id = :s AND position = 1', ['s' => $ana['id']]), 'student_pickup_persons.full_name') === 'Avó Lúcia' && $count('SELECT COUNT(*) FROM image_consents WHERE student_id = :s AND consented = 1', ['s' => $ana['id']]) === 1
    && json_decode((string) $ana['extra_json'], true) === ['APM' => 'Pago'], 'pessoa autorizada a buscar, termo de imagem registrado e colunas administrativas preservadas');
$enr = Database::row('SELECT e.*, c.code, c.weekday, c.starts_at, c.teacher_name, c.period FROM enrollments e JOIN classes c ON c.id = e.class_id WHERE e.student_id = :s', ['s' => $ana['id']]);
ok($enr['status'] === 'ATIVA' && (int) $enr['school_year'] === 2027 && (int) $enr['weekday'] === 1 && $enr['starts_at'] === '08:00:00' && $enr['teacher_name'] === 'Carla Mendes' && $enr['period'] === 'MANHA' && $enr['link_method'] === null && $enr['reenrollment_status'] === 'Rematriculado' && $enr['reenrolled_at'] === '2026-11-05 14:20:00', 'Ana matriculada no 6A/2027 com dia, horário, professor e rematrícula; a linha de baixo venceu a duplicada (6B)');
$bruno = Database::row("SELECT * FROM students WHERE full_name = 'Bruno Costa Pereira'");
ok(Crypto::decrypt($bruno['cpf_enc'], 'students.cpf') === $cBruno && Crypto::decrypt($bruno['birth_date_enc'], 'students.birth_date') === '2014-03-15', 'CPF sem o zero à esquerda é recomposto; data em número serial é convertida');
$carla = Database::row("SELECT * FROM students WHERE full_name = 'Carla Dias Moreira'");
ok($carla['cpf_bidx'] === null && Crypto::decrypt($carla['cpf_enc'], 'students.cpf') === '12345678900' && $carla['birth_date_enc'] === null, 'CPF inválido é guardado mas não serve de chave; data impossível não é gravada');
$edu = Database::row("SELECT s.status st, e.status es, e.withdrawal_reason, e.withdrawn_on FROM students s JOIN enrollments e ON e.student_id = s.id WHERE s.full_name = 'Eduardo Martins'");
ok($edu['st'] === 'DESISTENTE' && $edu['es'] === 'DESISTENTE' && $edu['withdrawal_reason'] === 'Mudou de cidade' && $edu['withdrawn_on'] === '2027-05-10', 'desistente: situação, motivo e data');
$fer = Database::row("SELECT * FROM students WHERE full_name = 'Fernanda Rocha'");
ok($fer['school_email'] === null && Crypto::decrypt($fer['observations_enc'], 'students.observations') === '=HYPERLINK("http://x","clique")', 'e-mail inválido não é gravado; texto com cara de fórmula é só texto');
ok($count("SELECT COUNT(*) FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.full_name = 'Daniel Alves Pinto'") === 0 && Database::value("SELECT status FROM students WHERE full_name = 'Daniel Alves Pinto'") === 'DESISTENTE' && $count("SELECT COUNT(*) FROM students WHERE full_name_norm = 'GABRIEL NUNES'") === 2 && $count('SELECT COUNT(*) FROM classes WHERE school_year = 2027') === 4, 'aluno sem turma fica sem matrícula; homônimos com CPFs diferentes são dois alunos; 4 turmas criadas');
ok($count("SELECT COUNT(*) FROM students WHERE origin = 'CARGA_INICIAL_PLANILHA'") === 8 && $count("SELECT COUNT(*) FROM students WHERE origin = 'FORA_DA_APLICACAO'") === 0
    && $count("SELECT COUNT(*) FROM security_events WHERE kind LIKE '%FORA_DA_APLICACAO%'") === 0, 'registros marcados com a origem CARGA_INICIAL_PLANILHA; nenhum alerta de alteração fora da aplicação');

echo "== Aba BD: repetir, atualizar e importar em partes\n";
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$w2 = $lastRun('BD');
$c2 = json_decode((string) $w2['summary_json'], true)['contagens'];
ok((int) $w2['rows_created'] === 0 && (int) $w2['rows_updated'] === 0 && $c2['inalteradas'] === 8 && $count('SELECT COUNT(*) FROM students') === 8 && $count('SELECT COUNT(*) FROM enrollments') === 7, 'repetir a importação não duplica nem altera nada (8 inalteradas)');
$s = $getSheet($CARO);
$s['tabs'][0]['values'][2][$layout['map']['g1_phone']] = '(11) 98888-1111';                 // Bruno: telefone novo
$s['tabs'][0]['values'][] = $bdRow(['full_name' => 'Hugo Novo Aluno', 'cpf' => test_cpf('888999000'), 'grade' => '6', 'letter' => 'A']);
$putSheet($CARO, $s);
$vBruno = (int) $bruno['version'];
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$w3 = $lastRun('BD');
$bruno2 = Database::row('SELECT * FROM students WHERE id = :i', ['i' => $bruno['id']]);
ok((int) $w3['rows_created'] === 1 && (int) $w3['rows_updated'] === 1 && Crypto::decrypt($bruno2['guardian_phone_enc'], 'students.guardian_phone') === '(11) 98888-1111' && (int) $bruno2['version'] > $vBruno
    && $count('SELECT COUNT(*) FROM students_history WHERE id = :i', ['i' => $bruno['id']]) >= 2, 'linha alterada atualiza só aquele aluno (com histórico) e a linha nova cria a ficha');
// em partes: lote de 3 linhas por chamada (no servidor o limite é o tempo; aqui forçamos pelo tamanho do lote)
$sheetRow = Database::row('SELECT * FROM connected_sheets WHERE id = :i', ['i' => $idCaro]);
$part = (new BdImporter())->run($sheetRow, 'BD', 2027, false, 1, time() + 30, null, 3);
$paused = Database::row('SELECT status, cursor_json FROM sync_runs WHERE id = :i', ['i' => $part['run_id']]);
ok($part['done'] === false && $paused['status'] === 'RUNNING' && json_decode((string) $paused['cursor_json'], true)['offset'] === $part['offset'], 'importação em partes: para no fim do lote e guarda o ponto de retomada');
$b->get('/admin/importacoes/execucoes/' . $part['run_id']);
ok($b->has('Importação em partes') && $b->has('data-auto-submit'), 'tela mostra o andamento e continua sozinha');
ok(preg_match('/<progress[^>]* value="([1-9]\d?)" max="100"/', $b->body) === 1 && !$b->has('data-pct') && $b->has('clique em <strong>Continuar</strong>'), 'barra de andamento nativa (sem JavaScript) e orientação para continuar à mão se a tela não avançar');
$b->post('/admin/importacoes/execucoes/' . $part['run_id'] . '/continuar');
$done = Database::row('SELECT * FROM sync_runs WHERE id = :i', ['i' => $part['run_id']]);
ok($done['status'] === 'OK' && (int) $done['rows_read'] === 10 && $done['cursor_json'] === null, 'a continuação conclui a mesma execução somando as contagens (10 linhas lidas no total)');

// ---------------------------------------------------------------------------------------------------------------
echo "== Listas de turmas (blocos)\n";
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/turmas', ['sheet_id' => $idTurmas, 'modo' => 'simular']);
$ts = $lastRun('TURMAS');
$tf = $findings((int) $ts['id']);
$tc = json_decode((string) $ts['summary_json'], true)['contagens'];
ok($ts['mode'] === 'DRY_RUN' && $ts['status'] === 'OK' && $count('SELECT COUNT(*) FROM students WHERE is_stub = 1') === 0 && $count("SELECT COUNT(*) FROM enrollments WHERE link_method = 'NOME'") === 0 && $count('SELECT COUNT(*) FROM classes WHERE school_year = 2027') === 4, 'simulação das turmas não grava nada');
ok($tc['turmas_lidas'] === 6 && ($tf['TITULO_NAO_RECONHECIDO'] ?? 0) === 1 && ($tf['ALUNO_EM_DUAS_TURMAS'] ?? 0) === 1 && ($tf['HOMONIMO'] ?? 0) === 1 && ($tf['ALUNO_SEM_FICHA'] ?? 0) === 2 && $tc['vinculados_por_nome'] === 5,
    'relatório: 6 blocos lidos, título não reconhecido, aluna em duas turmas, homônimo, 2 nomes sem ficha e 5 ligados pelo nome', json_encode($tf) . json_encode($tc));
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/turmas', ['sheet_id' => $idTurmas, 'modo' => 'gravar', 'confirmo' => '1']);
$tw = $lastRun('TURMAS');
$twf = $findings((int) $tw['id']);
$c6b = Database::row("SELECT * FROM classes WHERE school_year = 2027 AND grade = 6 AND letter = 'B'");
$c7d = Database::row("SELECT * FROM classes WHERE school_year = 2027 AND grade = 7 AND letter = 'D'");
$c7b = Database::row("SELECT * FROM classes WHERE school_year = 2027 AND grade = 7 AND letter = 'B'");
ok($tw['status'] === 'OK' && (int) $c6b['weekday'] === 2 && $c6b['starts_at'] === '13:30:00' && $c6b['period'] === 'TARDE' && $c6b['teacher_name'] === 'João Paulo' && (int) $c7d['is_closed'] === 1 && $c7b['teacher_name'] === 'Marta' && $count('SELECT COUNT(*) FROM classes WHERE school_year = 2027') === 6,
    'turmas criadas/completadas pelo título do bloco: 6B (terça, tarde, professor), 7D fechada, 7B ganhou a professora');
$helena = Database::row("SELECT s.*, e.link_method, e.roll_number, e.exit_authorized, c.letter FROM students s JOIN enrollments e ON e.student_id = s.id JOIN classes c ON c.id = e.class_id WHERE s.full_name = 'HELENA PRADO NOVA'");
ok((int) $helena['is_stub'] === 1 && $helena['link_method'] === 'NOME' && (int) $helena['roll_number'] === 4 && (int) $helena['exit_authorized'] === 1 && (int) $helena['image_consent'] === 1 && $helena['letter'] === 'A' && $count('SELECT COUNT(*) FROM students WHERE is_stub = 1') === 2, 'nome sem ficha vira ficha provisória já matriculada, com nº de chamada e caixas Imagem/Saída');
$anaE = Database::rows('SELECT e.link_method, e.roll_number, c.letter FROM enrollments e JOIN classes c ON c.id = e.class_id WHERE e.student_id = :s', ['s' => $ana['id']]);
ok(count($anaE) === 1 && $anaE[0]['letter'] === 'A' && $anaE[0]['link_method'] === null && (int) $anaE[0]['roll_number'] === 1, 'aluna já matriculada pela BD: mesma matrícula ganha o nº de chamada e continua identificada pelo CPF (não vira pendência)');
ok(($twf['ALUNO_EM_DUAS_TURMAS'] ?? 0) === 2 && $count("SELECT COUNT(*) FROM enrollments e JOIN classes c ON c.id = e.class_id WHERE e.student_id = :s AND c.letter = 'B'", ['s' => $fer['id']]) === 0, 'aluna que a BD põe no 6A e a lista põe no 6B: conflito apontado, nenhuma segunda matrícula');
ok($count("SELECT COUNT(*) FROM enrollments e JOIN students s ON s.id = e.student_id WHERE s.full_name_norm = 'GABRIEL NUNES' AND e.link_method = 'NOME'") === 0 && ($twf['HOMONIMO'] ?? 0) === 1, 'homônimo não é vinculado automaticamente');
ok($count('SELECT COUNT(*) FROM sheet_sync_state') >= 5 && $count("SELECT COUNT(*) FROM connected_sheet_tabs WHERE connected_sheet_id = :s AND tab_title LIKE '%ANO 2027'", ['s' => $idTurmas]) === 3, 'estado de cada linha guardado (base da sincronização contínua da Fase 5B)');
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/turmas', ['sheet_id' => $idTurmas, 'modo' => 'gravar', 'confirmo' => '1']);
$tw2 = json_decode((string) $lastRun('TURMAS')['summary_json'], true)['contagens'];
ok(($tw2['matriculas_criadas'] ?? 0) === 0 && ($tw2['turmas_criadas'] ?? 0) === 0 && $count('SELECT COUNT(*) FROM students WHERE is_stub = 1') === 2, 'repetir a importação das turmas não duplica turma, matrícula nem ficha provisória');

echo "== Vínculos por nome\n";
$b->get('/admin/importacoes/vinculos');
$pend = $count("SELECT COUNT(*) FROM enrollments WHERE link_method = 'NOME' AND link_confirmed_at IS NULL");
ok($b->status === 200 && $pend === 2 && $b->has('HELENA PRADO NOVA') && $b->has('provisória') && !$b->has($cAna), 'pendentes: só as matrículas criadas a partir do nome (as duas fichas provisórias)');
$b->post('/admin/importacoes/vinculos/confirmar', ['todos' => '1']);
ok($b->has('0 vínculo(s) confirmado(s)') && $count("SELECT COUNT(*) FROM enrollments WHERE link_confirmed_at IS NOT NULL") === 0, 'ficha provisória não pode ser confirmada');
// a secretaria digita a ficha da Helena na BD → a importação completa a ficha provisória em vez de criar outra
$s = $getSheet($CARO);
$s['tabs'][0]['values'][] = $bdRow(['full_name' => 'Helena Prado Nova', 'cpf' => test_cpf('999000111'), 'grade' => '6', 'letter' => 'A', 'birth_date' => '20/07/2014', 'image_consent' => 'Sim']);
$putSheet($CARO, $s);
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$helena2 = Database::row('SELECT * FROM students WHERE id = :i', ['i' => $helena['id']]);
ok((int) $helena2['is_stub'] === 0 && $helena2['cpf_bidx'] !== null && $count("SELECT COUNT(*) FROM students WHERE full_name_norm = 'HELENA PRADO NOVA'") === 1 && $count('SELECT COUNT(*) FROM enrollments WHERE student_id = :i', ['i' => $helena['id']]) === 1, 'ficha provisória é completada pela BD (mesmo aluno, mesma matrícula)');
$b->get('/admin/importacoes/vinculos');
$idEnr = (int) Database::value('SELECT id FROM enrollments WHERE student_id = :i', ['i' => $helena['id']]);
ok($b->has('name="ids[]" value="' . $idEnr . '"') && $b->has('completa'), 'agora o vínculo da Helena pode ser marcado');
$b->post('/admin/importacoes/vinculos/confirmar', ['ids' => [(string) $idEnr]]);
$conf = Database::row('SELECT link_confirmed_at, link_confirmed_by FROM enrollments WHERE id = :i', ['i' => $idEnr]);
ok($b->has('1 vínculo(s) confirmado(s)') && $conf['link_confirmed_at'] !== null && (int) $conf['link_confirmed_by'] === 1 && $count("SELECT COUNT(*) FROM enrollments WHERE link_method = 'NOME' AND link_confirmed_at IS NULL") === 1, 'vínculo confirmado fica com data e autor; o outro continua pendente');

// ---------------------------------------------------------------------------------------------------------------
echo "== Aba BD: mesmo aluno em duas linhas, irmãos, homônimos e mudança de turma\n";
$cLia = test_cpf('121212121'); $cRui = test_cpf('131313131'); $cSara = test_cpf('141414141');
$s = $getSheet($CARO);
$base = count($s['tabs'][0]['values']);                                      // nº da linha (na planilha) da primeira linha nova = $base + 1
array_push($s['tabs'][0]['values'],
    // mesma aluna em duas linhas: a de cima tem CPF e e-mail (turma 6A); a de baixo, só o nome (turma 6B)
    $bdRow(['full_name' => 'Lia Prado Sales', 'cpf' => $cLia, 'school_email' => 'lia.sales@scseduca.com.br', 'birth_date' => '02/02/2014', 'grade' => '6', 'letter' => 'A']),
    $bdRow(['full_name' => 'LIA PRADO SALES', 'grade' => '6', 'letter' => 'B', 'g1_phone' => '(11) 96666-0000']),
    // irmãos que usam o mesmo e-mail: são dois alunos
    $bdRow(['full_name' => 'Rui Teles', 'cpf' => $cRui, 'school_email' => 'familia.teles@scseduca.com.br', 'birth_date' => '03/03/2013', 'grade' => '7', 'letter' => 'B']),
    $bdRow(['full_name' => 'Sara Teles', 'cpf' => $cSara, 'school_email' => 'familia.teles@scseduca.com.br', 'birth_date' => '04/04/2015', 'grade' => '6', 'letter' => 'A']),
    // homônimos sem CPF: duas datas de nascimento diferentes e um sem data
    $bdRow(['full_name' => 'Teo Lima Braga', 'birth_date' => '05/05/2012', 'grade' => '8', 'letter' => 'C']),
    $bdRow(['full_name' => 'Teo Lima Braga', 'birth_date' => '06/06/2013', 'grade' => '8', 'letter' => 'D']),
    $bdRow(['full_name' => 'Teo Lima Braga', 'grade' => '7', 'letter' => 'B']));
// Bruno muda do 6A para o 6B na planilha, com os campos de transferência preenchidos
$s['tabs'][0]['values'][2][$layout['map']['letter']] = 'B';
$s['tabs'][0]['values'][2][$layout['map']['previous_class']] = '6A';
$s['tabs'][0]['values'][2][$layout['map']['transfer_reason']] = 'Pedido da família';
$s['tabs'][0]['values'][2][$layout['map']['transferred_on']] = '10/03/2027';
$putSheet($CARO, $s);
$groups = BdImporter::sameStudentRows($s['tabs'][0]['values'], $layout['map'], count($s['tabs'][0]['values']) - 1);
ok(($groups['winner'][$base] ?? null) === $base + 1 && $groups['reason'][$base] === 'NOME' && $groups['fill_from'][$base + 1] === ['cpf' => $base, 'school_email' => $base, 'birth_date' => $base]
    && !isset($groups['winner'][$base + 2], $groups['winner'][$base + 3], $groups['winner'][$base + 4], $groups['winner'][$base + 5], $groups['winner'][$base + 6]) && isset($groups['ambiguous'][$base + 6]),
    'agrupamento: Lia (2 linhas) é uma aluna só e herda CPF, e-mail e nascimento; irmãos e homônimos ficam separados');
$before = $count('SELECT COUNT(*) FROM students');
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'simular']);
$sm = $lastRun('BD'); $smF = $findings((int) $sm['id']); $smC = json_decode((string) $sm['summary_json'], true)['contagens'];
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$wr = $lastRun('BD'); $wrF = $findings((int) $wr['id']); $wrC = json_decode((string) $wr['summary_json'], true)['contagens'];
ok((int) $sm['rows_created'] === 6 && (int) $wr['rows_created'] === 6 && $sm['rows_updated'] === $wr['rows_updated'] && (int) $wr['errors'] === 0 && ($smC['remanejadas'] ?? 0) === 1 && ($wrC['remanejadas'] ?? 0) === 1
    && $count('SELECT COUNT(*) FROM students') === $before + 6, 'a simulação previu exatamente o que a gravação fez: 6 fichas novas, mesma quantidade de atualizadas, 1 mudança de turma, nenhum erro', json_encode([$smC, $wrC]));
$lia = Database::rows("SELECT * FROM students WHERE full_name_norm = 'LIA PRADO SALES'");
$liaE = Database::rows('SELECT c.letter, e.status FROM enrollments e JOIN classes c ON c.id = e.class_id WHERE e.student_id = :s', ['s' => $lia[0]['id'] ?? 0]);
$dupMsg = (string) Database::value("SELECT message FROM sync_findings WHERE sync_run_id = :r AND code = 'DUPLICADO_NOME'", ['r' => $wr['id']]);
ok(count($lia) === 1 && $lia[0]['cpf_bidx'] === Crypto::blindIndex($cLia) && $lia[0]['school_email'] === 'lia.sales@scseduca.com.br' && Crypto::decrypt($lia[0]['guardian_phone_enc'], 'students.guardian_phone') === '(11) 96666-0000'
    && count($liaE) === 1 && $liaE[0]['letter'] === 'B', 'Lia: uma ficha só, com os dados da linha de baixo, o CPF e o e-mail aproveitados da de cima, matriculada no 6B');
ok(str_contains($dupMsg, 'é o mesmo aluno da linha ' . ($base + 2)) && str_contains($dupMsg, 'indica a turma 6A') && str_contains($dupMsg, 'Aproveitado desta linha') && str_contains($dupMsg, 'CPF') && !str_contains($dupMsg, $cLia), 'o relatório explica a união, avisa que as turmas divergem e diz o que foi aproveitado');
$rui = Database::row("SELECT * FROM students WHERE full_name = 'Rui Teles'"); $sara = Database::row("SELECT * FROM students WHERE full_name = 'Sara Teles'");
ok($rui !== null && $sara !== null && $rui['id'] !== $sara['id'] && $rui['school_email'] === 'familia.teles@scseduca.com.br' && $sara['school_email'] === null && $sara['cpf_bidx'] === Crypto::blindIndex($cSara) && ($wrF['EMAIL_DUPLICADO'] ?? 0) === 1,
    'irmãos com o mesmo e-mail continuam sendo dois alunos; o e-mail fica só no primeiro e o relatório avisa');
ok($count("SELECT COUNT(*) FROM students WHERE full_name_norm = 'TEO LIMA BRAGA'") === 3 && ($wrF['HOMONIMO'] ?? 0) >= 1, 'três homônimos sem CPF viram três fichas, com aviso');
$brE = Database::rows('SELECT c.letter, e.status, e.ended_on, e.previous_class_label, e.transfer_reason FROM enrollments e JOIN classes c ON c.id = e.class_id WHERE e.student_id = :s ORDER BY e.id', ['s' => $bruno['id']]);
$ct = Database::row('SELECT * FROM class_transfers WHERE student_id = :s', ['s' => $bruno['id']]);
ok(count($brE) === 2 && $brE[0]['letter'] === 'A' && $brE[0]['status'] === 'REMANEJADA' && $brE[0]['ended_on'] === '2027-03-10' && $brE[1]['letter'] === 'B' && $brE[1]['status'] === 'ATIVA' && $brE[1]['transfer_reason'] === 'Pedido da família'
    && $ct !== null && $ct['reason'] === 'Pedido da família' && (int) $ct['transferred_by'] === 1 && ($smF['REMANEJADO'] ?? 0) === 1, 'mudança de turma na BD vira remanejamento: matrícula antiga encerrada (não apagada), nova aberta, registro em class_transfers');
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'gravar', 'confirmo' => '1']);
$again = $lastRun('BD'); $agC = json_decode((string) $again['summary_json'], true)['contagens'];
ok((int) $again['rows_created'] === 0 && (int) $again['rows_updated'] === 0 && (int) $again['errors'] === 0 && ($agC['remanejadas'] ?? 0) === 0 && $count('SELECT COUNT(*) FROM students') === $before + 6
    && $count('SELECT COUNT(*) FROM class_transfers') === 1, 'repetir depois disso não cria, não altera e não remaneja de novo (homônimos e linhas unidas ficam estáveis)', json_encode($agC));
$b->get('/admin/importacoes');
ok($b->has('Matrículas ativas') && $b->has('Remanejadas') && $b->has('por ano letivo'), 'a central mostra o que está carregado por ano letivo');
$b->post('/admin/importacoes/turmas', ['sheet_id' => $idCaro, 'modo' => 'simular']);
ok($b->has('não tem abas de lista de turma') && $b->has('entram pelo item 2'), 'usar o item 3 com a planilha da BD explica o engano em vez de citar um ano de exemplo');

// ---------------------------------------------------------------------------------------------------------------
echo "== Permissões e auditoria\n";
Database::setActor(1, 'APP');
$roleProf = (int) Database::value("SELECT id FROM roles WHERE code = 'PROFESSOR'");
$roleSec = (int) Database::value("SELECT id FROM roles WHERE code = 'SECRETARIA'");
foreach ([['prof.teste@scseduca.com.br', $roleProf, 'Prof Teste'], ['sec.teste@scseduca.com.br', $roleSec, 'Sec Teste']] as [$em, $role, $nm]) {
    Database::insert('users', ['email' => $em, 'full_name' => $nm, 'role_id' => $role, 'is_active' => 1, 'created_by' => 1]);
}
$prof = new Browser($BASE, $MOCK);
$prof->login(['email' => 'prof.teste@scseduca.com.br', 'sub' => 'sub-prof', 'hd' => 'scseduca.com.br', 'email_verified' => true]);
$prof->get('/admin/importacoes'); $s1 = $prof->status;
$prof->get('/candidatos'); $s2 = $prof->status;
ok($s1 === 403 && $s2 === 403, 'professor não acessa importações nem candidatos');
$sec = new Browser($BASE, $MOCK);
$sec->login(['email' => 'sec.teste@scseduca.com.br', 'sub' => 'sub-sec', 'hd' => 'scseduca.com.br', 'email_verified' => true]);
$sec->get('/candidatos'); $s3 = $sec->status; $temForm = $sec->has('/situacao');
$sec->get('/admin/importacoes'); $s4 = $sec->status;
ok($s3 === 200 && $temForm && $s4 === 403, 'secretaria consulta e atualiza candidatos, mas não importa');
// ---------------------------------------------------------------------------------------------------------------
echo "== Aba BD: os três casos de linha sem turma\n";
$sheetNow = $getSheet($CARO);
$sheetTmp = $sheetNow;
$sheetTmp['tabs'][0]['values'][] = $bdRow(['full_name' => 'Helena Prado Reis', 'withdrawal_reason' => 'Mudou de cidade']);                 // saiu: sem turma é esperado
$sheetTmp['tabs'][0]['values'][] = $bdRow(['full_name' => 'Igor Teles Brandao', 'transferred_on' => '03/03/2027', 'transfer_reason' => 'Mudança']); // transferido para outra escola
$sheetTmp['tabs'][0]['values'][] = $bdRow(['full_name' => 'Joana Vidal Couto', 'grade' => 'Sexto', 'letter' => '??']);                        // escrito errado
$sheetTmp['tabs'][0]['values'][] = $bdRow(['full_name' => 'Kleber Antunes Sá']);                                                             // ativo sem turma: pede ação
$putSheet($CARO, $sheetTmp);
$b->get('/admin/importacoes');
$b->post('/admin/importacoes/bd', ['sheet_id' => $idCaro, 'tab' => 'BD', 'school_year' => '2027', 'modo' => 'simular']);
$st = $lastRun('BD'); $stF = $findings((int) $st['id']);
$sev = array_column(Database::rows('SELECT code, MAX(severity) s FROM sync_findings WHERE sync_run_id = :r GROUP BY code', ['r' => $st['id']]), 's', 'code');
ok(($stF['SEM_TURMA_INATIVO'] ?? 0) === 4 && $sev['SEM_TURMA_INATIVO'] === 'INFO' && ($stF['TURMA_INVALIDA'] ?? 0) === 1 && $sev['TURMA_INVALIDA'] === 'AVISO' && !isset($stF['SEM_TURMA']),
    'sem Ano Letivo e Turma = desistente (regra da escola): vira informação; valor escrito errado continua como aviso', json_encode($stF));
ok($b->has('Desistente ou transferido (sem turma)') && $b->has('Ano ou turma não reconhecidos') && $b->has('consta como desistente') && $b->has('consta como transferido'), 'o relatório mostra os casos com a orientação de cada um');
foreach (array_keys($stF) as $codeSeen) { $semTexto = isset(App\Import\FindingCatalog::CODES[$codeSeen]) ? null : $codeSeen; if ($semTexto !== null) { break; } }
ok(($semTexto ?? null) === null, 'todo tipo de achado emitido tem explicação no catálogo', (string) ($semTexto ?? ''));
$putSheet($CARO, $sheetNow);

// ---------------------------------------------------------------------------------------------------------------
echo "== Arquivos de public/ (publicação parcial)\n";
exec('php ' . escapeshellarg(APP_ROOT . '/tools/gen_assets.php') . ' --check', $gaOut, $gaCode);
ok($gaCode === 0, 'app/asset-manifest.php confere com public/assets (rode php tools/gen_assets.php ao mudar app.js ou app.css)', implode(' ', $gaOut));
ok(App\Assets::outdated() === [], 'instalação completa: nenhum arquivo de public/ apontado como antigo');
$b->get('/admin/importacoes');
ok(!$b->has('não é a desta versão') && preg_match('#assets/js/app\.js\?v=' . preg_quote(APP_VERSION, '#') . '\.[0-9a-z]+"#', $b->body, $mJs1) === 1, 'sem aviso quando public/ está em dia; o endereço do app.js leva a versão e a data do arquivo');
$jsFile = APP_ROOT . '/public/assets/js/app.js';
$jsNew = (string) file_get_contents($jsFile);
try {
    // cenário real: app/ publicada, public/ ainda com o app.js da fase anterior
    file_put_contents($jsFile, substr($jsNew, 0, (int) strpos($jsNew, '// ---- Importações')));
    touch($jsFile, time() - 86400 * 30);
    clearstatcache();
    ok(App\Assets::outdated() === ['public/assets/js/app.js'], 'app.js antigo em public/ é detectado');
    $b->get('/admin/importacoes');
    ok($b->has('não é a desta versão') && $b->has('public/assets/js/app.js'), 'área administrativa avisa que a pasta public/ não foi atualizada e diz qual arquivo');
    $anonS = new Browser($BASE, $MOCK);
    $anonS->get('/status');
    ok($anonS->status === 503, '/status acusa problema enquanto public/ estiver desatualizada');
    preg_match('#assets/js/app\.js\?v=[^"]+"#', $b->body, $mJs2);
    // publicado por FTP em modo texto (CRLF): é o mesmo arquivo, não pode gerar aviso
    file_put_contents($jsFile, str_replace("\n", "\r\n", $jsNew));
    clearstatcache();
    ok(App\Assets::outdated() === [], 'mesmo arquivo com fim de linha CRLF não é apontado como antigo');
} finally {
    file_put_contents($jsFile, $jsNew);
    clearstatcache();
}
$b->get('/admin/importacoes');
preg_match('#assets/js/app\.js\?v=[^"]+"#', $b->body, $mJs3);
ok(!$b->has('não é a desta versão') && ($mJs2[0] ?? '') !== '' && $mJs2[0] !== $mJs3[0], 'ao publicar o arquivo certo o aviso some e o endereço muda (o navegador não reaproveita a cópia antiga)');

$anon = new Browser($BASE, $MOCK);
$anon->req('POST', $BASE . '/admin/importacoes/bd', ['sheet_id' => $idCaro, 'modo' => 'gravar', 'confirmo' => '1'], false);
ok(in_array($anon->status, [302, 303, 401, 403, 419], true), 'POST de importação sem sessão é barrado');
$b->get('/admin/importacoes');
ok($b->has('Últimas execuções') && $b->has('gravação') && $b->has('simulação') && $b->has('aguardando confirmação'), 'central de importações lista as execuções e os vínculos pendentes');
$audit = array_column(Database::rows("SELECT action, COUNT(*) n FROM audit_log GROUP BY action"), 'n', 'action');
$sumAll = implode("\n", array_column(Database::rows("SELECT CONCAT(summary, ' ', COALESCE(diff_json, '')) t FROM audit_log"), 't'));
ok(($audit['CRIAR'] ?? 0) >= 20 && ($audit['ADMIN'] ?? 0) >= 8 && !str_contains($sumAll, $cAna) && !str_contains($sumAll, 'Rua das Flores') && !str_contains($sumAll, 'Dipirona') && !str_contains($sumAll, '91234'), 'auditoria registra cada criação e cada execução, sem CPF, endereço, telefone ou saúde');
$chain = AuditLog::verifyChain();
ok(($chain['ok'] ?? false) === true, 'cadeia de hash da auditoria íntegra depois de todas as importações', json_encode($chain));

finish();
