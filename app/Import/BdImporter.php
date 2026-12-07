<?php
// app/Import/BdImporter.php — importa a aba BD (planilha CARÔMETRO): ficha completa do aluno, responsáveis, saúde, turma e situação.
// Modo simulação: nada é gravado; só o relatório de inconsistências. Modo gravar: cria/atualiza com origem CARGA_INICIAL_PLANILHA.
// Trabalha em partes (lote + prazo) e retoma de onde parou.
declare(strict_types=1);

namespace App\Import;

use App\Database;
use App\Google\SheetsClient;
use App\models\ClassRepository;
use App\models\EnrollmentRepository;
use App\models\StudentRepository;
use App\Security\Masker;
use App\Security\Validator;
use App\Sync\RowState;
use App\Sync\SheetOutbox;

final class BdImporter
{
    private const HEALTH = [
        'h_allergy_medication' => ['alergia_medicamento', true], 'h_which_medication' => ['qual_medicamento', false],
        'h_disability' => ['deficiencia', true], 'h_which_disability' => ['qual_deficiencia', false],
        'h_allergy' => ['alergia', true], 'h_which_allergy' => ['qual_alergia', false],
        'h_hypertensive' => ['hipertenso', true], 'h_epileptic' => ['epiletico', true], 'h_diabetic' => ['diabetico', true],
        'h_asthmatic' => ['asmatico', true], 'h_bronchitis' => ['bronquite', true],
        'h_treatment' => ['tratamento_medico', true], 'h_which_treatment' => ['qual_tratamento', false],
        'h_disorder' => ['transtorno', true], 'h_which_disorder' => ['qual_transtorno', false], 'h_support_level' => ['nivel_suporte_tea', false],
    ];
    private const EXTRA = ['x_rematricula' => 'Rematrícula', 'x_rematricula_2026' => 'Rematricula 2026', 'x_apm' => 'APM', 'x_declaracao' => 'Declaração de Escolaridade',
                           'x_condicao_declaracao' => 'Condição da Declaração', 'x_impressao' => 'Impressão'];

    /**
     * Lê a aba e confere o cabeçalho. @param array<string,mixed> $sheet
     * @return array{rows:list<list<string>>,layout:array<string,mixed>,map:array<string,int>,total:int}
     */
    public static function read(array $sheet, string $tab, ?int $deadline = null): array
    {
        $rows = SheetsClient::get((string) $sheet['spreadsheet_id'], SheetsClient::range($tab, 'A1:DZ'), $deadline);
        if ($rows === []) {
            throw new ImportException("A aba \"{$tab}\" está vazia ou não existe nesta planilha.");
        }
        $layout = BdLayout::resolve($rows[0]);
        if ($layout['required_missing'] !== []) {
            throw new ImportException('A linha 1 da aba não tem as colunas obrigatórias: ' . implode('; ', $layout['required_missing']) . '. Confira se a aba escolhida é a BD.');
        }
        if (count($layout['map']) < 20) {
            throw new ImportException('Menos de 20 colunas conhecidas foram encontradas na linha 1. Esta aba não parece ser a BD.');
        }
        return ['rows' => $rows, 'layout' => $layout, 'map' => $layout['map'], 'total' => count($rows) - 1];
    }

    /**
     * Importação manual (Admin → Importações). No modo gravar também registra o estado de cada linha: é a referência da
     * leitura contínua (Fase 5B) para saber o que mudou depois.
     * @param array<string,mixed> $sheet linha de connected_sheets
     * @return array{done:bool,run_id:int,offset:int,total:int}
     */
    public function run(array $sheet, string $tab, int $year, bool $write, int $actorId, int $deadline, ?int $resumeRunId = null, int $batch = 500): array
    {
        ['rows' => $rows, 'layout' => $layout, 'map' => $map, 'total' => $total] = self::read($sheet, $tab, $deadline);

        if ($resumeRunId === null) {
            $run = ImportRun::start('BD', $write, (int) $sheet['id'], $year, $actorId);
            $offset = 1;
            if ($layout['missing'] !== []) {
                $run->finding(ImportRun::AVISO, 'CABECALHO_DIVERGENTE', 'Colunas esperadas que não existem na aba (serão ignoradas): ' . implode('; ', $layout['missing']));
            }
            if ($layout['unknown'] !== []) {
                $run->finding(ImportRun::INFO, 'CABECALHO_DIVERGENTE', 'Colunas da aba que o sistema não conhece (não são importadas): ' . implode('; ', $layout['unknown']));
            }
        } else {
            $run = ImportRun::resume($resumeRunId);
            $cursor = json_decode((string) Database::value('SELECT cursor_json FROM sync_runs WHERE id = :id', ['id' => $resumeRunId]), true) ?: [];
            $offset = max(1, (int) ($cursor['offset'] ?? 1));
        }
        $tabId = $write ? RowState::ensureTab($sheet, $tab, $actorId, $deadline) : null;

        // Linhas da planilha que são o MESMO aluno são resolvidas antes de qualquer gravação (a simulação mostra exatamente
        // o que a gravação fará): vale a linha mais abaixo; as anteriores viram itens DUPLICADO_* do relatório.
        $dup = self::sameStudentRows($rows, $map, $total);
        $idCol = $layout['control']['sys_id'] ?? null;
        $dup['ids'] = self::idCounts($rows, $idCol);

        // alterações feitas no sistema que ainda não chegaram à planilha continuam valendo (ver SheetOutbox)
        $open = $tabId === null ? [] : SheetOutbox::open((int) $sheet['id'], $tabId);
        $pendingFor = $open === [] ? null : static fn(int $sid): array => SheetOutbox::fieldsOf($open[$sid] ?? []);

        Database::setActor($actorId, $write ? 'CARGA_INICIAL_PLANILHA' : 'APP');
        $processed = 0;
        $i = $offset;
        for (; $i <= $total; $i++) {
            if ($processed >= $batch || time() >= $deadline - 3) {
                break;
            }
            $res = $this->processRow($run, $rows, $i, $map, $dup, $year, $actorId, $write, $idCol, $pendingFor);
            if ($res['status'] === 'blank') {
                continue;
            }
            $processed++;
            if ($tabId !== null && $res['student_id'] !== null) {
                $snap = RowState::snapshot($rows[$i], $map);
                $hash = RowState::hash($snap);
                $mine = $open[$res['student_id']] ?? [];
                if ($mine !== []) {
                    // nos campos com escrita pendente o retrato guarda o valor anterior: se a planilha mudou o mesmo campo,
                    // a próxima sincronização enxerga o conflito em vez de sobrescrever
                    $old = RowState::decode(RowState::forStudent($tabId, $res['student_id'])['row_snapshot_enc'] ?? null);
                    foreach (array_keys(SheetOutbox::fieldsOf($mine)) as $f) {
                        if (isset($old[$f])) { $snap[$f] = $old[$f]; } else { unset($snap[$f]); }
                    }
                }
                RowState::save($tabId, $res['student_id'], $i + 1, $snap, $hash);
            }
        }
        Database::setActor($actorId, 'APP');
        if ($i <= $total) {
            $run->pause(['offset' => $i, 'tab' => $tab, 'year' => $year, 'total' => $total]);
            return ['done' => false, 'run_id' => $run->id, 'offset' => $i, 'total' => $total];
        }
        if ($tabId !== null) {
            // leitura completa: quem era acompanhado nesta aba e não apareceu fica aguardando a decisão de um administrador
            $started = (string) Database::value('SELECT started_at FROM sync_runs WHERE id = :id', ['id' => $run->id]);
            foreach (RowState::markMissing($tabId, $started) as $gone) {
                $label = Masker::name((string) Database::value('SELECT full_name FROM students WHERE id = :id', ['id' => $gone['student_id']]));
                $run->finding(ImportRun::AVISO, 'LINHA_SUMIU', "{$label}: estava na linha {$gone['row_number']} e não está mais na aba. Nada foi apagado; decida em Admin → Sincronização.", null, null, $label);
                $run->count('sumiram');
            }
            RowState::saveTabSync($tabId, ['content_hash' => RowState::contentHash($rows, $map), 'last_read_at' => date('Y-m-d H:i:s'), 'blocked_reason' => null, 'last_error' => null,
                'control_col' => $idCol === null ? null : $idCol + 1, 'skipped_hashes' => RowState::untracked($tabId, $rows, $map)]);
        }
        $run->finish('OK', ['aba' => $tab, 'ano_letivo' => $year, 'linhas_na_aba' => $total, 'modo' => $write ? 'GRAVAR' : 'SIMULAÇÃO']);
        return ['done' => true, 'run_id' => $run->id, 'offset' => $total, 'total' => $total];
    }

    /** Valor da coluna ID SISTEMA de uma linha (null se vazio ou inválido). @param list<string> $row */
    public static function rowId(array $row, ?int $idCol): ?int
    {
        $v = $idCol === null ? '' : trim((string) ($row[$idCol] ?? ''));
        return preg_match('/^\d{1,12}$/', $v) && (int) $v > 0 ? (int) $v : null;
    }

    /** Quantas linhas trazem cada ID SISTEMA. @param list<list<string>> $rows @return array<int,int> */
    public static function idCounts(array $rows, ?int $idCol): array
    {
        $n = [];
        if ($idCol !== null) {
            foreach ($rows as $i => $r) {
                if ($i > 0 && ($id = self::rowId($r, $idCol)) !== null) { $n[$id] = ($n[$id] ?? 0) + 1; }
            }
        }
        return $n;
    }

    /**
     * Trata UMA linha da aba: pula as vazias, relata as repetidas e importa as demais (cada uma na sua transação).
     * @param list<list<string>> $rows  @param array<string,int> $map  @param array<string,mixed> $dup resultado de sameStudentRows()
     * @param ?callable(int):array<string,string> $pendingFor  dado o id do aluno, devolve campo → valor que o SISTEMA alterou e ainda não
     *        conseguiu escrever na planilha: nesses campos vale o valor do sistema, não o que está na linha
     * @return array{status:string,student_id:?int}  status = blank | duplicate | imported | error
     */
    public function processRow(ImportRun $run, array $rows, int $i, array $map, array $dup, int $year, ?int $actorId, bool $write, ?int $idCol = null, ?callable $pendingFor = null): array
    {
        $get = static fn(array $r, string $f): ?string => isset($map[$f]) ? FieldParser::clean($r[$map[$f]] ?? null) : null;
        $r = $rows[$i];
        $rowNum = $i + 1;
        $name = $get($r, 'full_name');
        if ($name === null) {
            if (trim(implode('', $r)) !== '') { $run->count('sem_nome'); }
            return ['status' => 'blank', 'student_id' => null];
        }
        $run->count('lidas');
        $label = Masker::name($name);
        if (isset($dup['winner'][$i])) {
            $w = $dup['winner'][$i];
            $why = ['CPF' => 'mesmo CPF', 'NOME' => 'mesmo nome, sem CPF nem data de nascimento que os diferencie', 'EMAIL' => 'mesmo e-mail e mesma data de nascimento'][$dup['reason'][$i]];
            $msg = "Linha {$rowNum} ({$label}) é o mesmo aluno da linha " . ($w + 1) . " ({$why}). Vale a linha mais abaixo; esta foi ignorada.";
            $mine = [FieldParser::grade($get($r, 'grade')), FieldParser::letter($get($r, 'letter'))];
            $theirs = [FieldParser::grade($get($rows[$w], 'grade')), FieldParser::letter($get($rows[$w], 'letter'))];
            if ($mine[0] !== null && $mine[1] !== null && $theirs[0] !== null && $theirs[1] !== null && $mine !== $theirs) {
                $msg .= " Atenção: esta linha indica a turma {$mine[0]}{$mine[1]} e a linha " . ($w + 1) . " indica {$theirs[0]}{$theirs[1]}.";
            }
            $used = array_keys(array_filter($dup['fill_from'][$w] ?? [], static fn(int $from): bool => $from === $i));
            if ($used !== []) {
                $msg .= ' Aproveitado desta linha, por faltar na de baixo: ' . implode(', ', array_map(static fn(string $f): string => ['cpf' => 'CPF', 'school_email' => 'e-mail do aluno', 'birth_date' => 'data de nascimento'][$f], $used)) . '.';
            }
            $run->finding(ImportRun::AVISO, 'DUPLICADO_' . $dup['reason'][$i], $msg, null, $rowNum, $label);
            $run->count('ignoradas');
            return ['status' => 'duplicate', 'student_id' => null];
        }
        // campos de identificação que faltam na linha vencedora vêm da linha anterior do mesmo aluno
        foreach ($dup['fill_from'][$i] ?? [] as $field => $from) {
            $r = array_pad($r, $map[$field] + 1, '');
            $r[$map[$field]] = (string) ($rows[$from][$map[$field]] ?? '');
        }
        $hint = self::rowId($rows[$i], $idCol);
        if ($hint !== null && ($dup['ids'][$hint] ?? 1) > 1) {
            // linha copiada para cadastrar outro aluno leva o ID junto: com ID repetido, nenhuma das linhas é identificada por ele
            $run->finding(ImportRun::AVISO, 'ID_REPETIDO', "Linha {$rowNum} ({$label}): o mesmo ID SISTEMA aparece em mais de uma linha (linha copiada). O ID foi desconsiderado e o aluno foi identificado pelos dados da linha.", null, $rowNum, $label);
            $hint = null;
        }
        $ambiguous = isset($dup['ambiguous'][$i]);
        try {
            $id = $write
                ? Database::transaction(fn() => $this->importRow($run, $r, $rowNum, $map, $year, $actorId, true, $label, $ambiguous, $hint, $pendingFor))
                : $this->importRow($run, $r, $rowNum, $map, $year, $actorId, false, $label, $ambiguous, $hint, $pendingFor);
            return ['status' => 'imported', 'student_id' => $id];
        } catch (\Throwable $e) {
            \App\Security\Logger::exception($e, 'Falha ao importar linha da BD');
            $run->finding(ImportRun::ERRO, 'ERRO_LINHA', "Linha {$rowNum} ({$label}) não pôde ser importada: " . mb_substr($e->getMessage(), 0, 200), null, $rowNum, $label);
            $run->count('erros');
            return ['status' => 'error', 'student_id' => null];
        }
    }

    /**
     * Agrupa as linhas da aba que são o mesmo aluno. Regras, da mais forte para a mais fraca:
     *   1. mesmo CPF válido;
     *   2. mesmo nome, desde que entre as linhas com esse nome haja no máximo um CPF válido e uma data de nascimento
     *      (com dois CPFs ou duas datas são homônimos: só se juntam as linhas da mesma data e sem CPF que as separe);
     *   3. mesmo e-mail do aluno E mesma data de nascimento (irmãos que usam o mesmo e-mail não são unidos).
     * Um grupo nunca reúne dois CPFs válidos diferentes.
     * @param list<list<string>> $rows  @param array<string,int> $map
     * @return array{winner:array<int,int>,reason:array<int,string>,fill_from:array<int,array<string,int>>,ambiguous:array<int,bool>}
     */
    public static function sameStudentRows(array $rows, array $map, int $total): array
    {
        $get = static fn(array $r, string $f): ?string => isset($map[$f]) ? FieldParser::clean($r[$map[$f]] ?? null) : null;
        $info = [];
        for ($i = 1; $i <= $total; $i++) {
            $name = $get($rows[$i], 'full_name');
            if ($name === null) { continue; }
            $cpf = FieldParser::cpf($get($rows[$i], 'cpf'));
            $email = FieldParser::email($get($rows[$i], 'school_email'));
            $birth = FieldParser::date($get($rows[$i], 'birth_date'));
            $info[$i] = ['cpf' => $cpf['valid'] ? $cpf['digits'] : null, 'email' => $email['valid'] ? $email['value'] : null,
                         'name' => Validator::normalizeName($name), 'birth' => is_string($birth) ? $birth : null];
        }
        $parent = [];
        $groupCpf = [];
        foreach ($info as $i => $x) { $parent[$i] = $i; $groupCpf[$i] = $x['cpf']; }
        $find = static function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) { $parent[$x] = $parent[$parent[$x]]; $x = $parent[$x]; }
            return $x;
        };
        $union = static function (int $a, int $b) use (&$parent, &$groupCpf, $find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra === $rb || ($groupCpf[$ra] !== null && $groupCpf[$rb] !== null && $groupCpf[$ra] !== $groupCpf[$rb])) {
                return;     // já unidos, ou a união juntaria dois CPFs diferentes
            }
            [$lo, $hi] = [min($ra, $rb), max($ra, $rb)];
            $parent[$hi] = $lo;
            $groupCpf[$lo] ??= $groupCpf[$hi];
        };
        $unionAll = static function (array $list) use ($union): void {
            for ($k = 1, $n = count($list); $k < $n; $k++) { $union($list[0], $list[$k]); }
        };
        $byCpf = [];
        $byName = [];
        $byEmail = [];
        foreach ($info as $i => $x) {
            if ($x['cpf'] !== null) { $byCpf[$x['cpf']][] = $i; }
            $byName[$x['name']][] = $i;
            if ($x['email'] !== null) { $byEmail[$x['email']][] = $i; }
        }
        array_map($unionAll, $byCpf);
        foreach ($byName as $list) {
            if (count($list) < 2) { continue; }
            $births = array_values(array_unique(array_filter(array_map(static fn(int $i) => $info[$i]['birth'], $list))));
            $buckets = [];
            foreach ($list as $i) {
                $buckets[$info[$i]['birth'] ?? (count($births) <= 1 ? ($births[0] ?? '') : '?')][] = $i;
            }
            foreach ($buckets as $key => $members) {
                $cpfs = array_unique(array_filter(array_map(static fn(int $i) => $info[$i]['cpf'], $members)));
                $unionAll(($key !== '?' && count($cpfs) <= 1) ? $members : array_values(array_filter($members, static fn(int $i) => $info[$i]['cpf'] === null)));
            }
        }
        foreach ($byEmail as $list) {
            if (count($list) < 2) { continue; }
            $buckets = [];
            foreach ($list as $i) {
                if ($info[$i]['birth'] !== null) { $buckets[$info[$i]['birth']][] = $i; }
            }
            foreach ($buckets as $members) {
                if (count(array_unique(array_filter(array_map(static fn(int $i) => $info[$i]['cpf'], $members)))) <= 1) { $unionAll($members); }
            }
        }
        $groups = [];
        foreach (array_keys($info) as $i) { $groups[$find($i)][] = $i; }
        $out = ['winner' => [], 'reason' => [], 'fill_from' => [], 'ambiguous' => []];
        foreach ($groups as $members) {
            $w = max($members);
            foreach ($members as $m) {
                if ($m === $w) { continue; }
                $out['winner'][$m] = $w;
                $out['reason'][$m] = ($info[$m]['cpf'] !== null && $info[$m]['cpf'] === $info[$w]['cpf']) ? 'CPF' : ($info[$m]['name'] === $info[$w]['name'] ? 'NOME' : 'EMAIL');
            }
            foreach (['cpf' => 'cpf', 'email' => 'school_email', 'birth' => 'birth_date'] as $k => $field) {
                if ($info[$w][$k] !== null) { continue; }
                foreach (array_reverse($members) as $m) {
                    if ($info[$m][$k] !== null) { $out['fill_from'][$w][$field] = $m; break; }
                }
            }
        }
        // nome que continua em mais de um grupo = homônimos na própria planilha
        foreach ($byName as $list) {
            $roots = array_unique(array_map($find, $list));
            if (count($roots) > 1) {
                foreach ($list as $i) { $out['ambiguous'][$i] = true; }
            }
        }
        return $out;
    }

    /**
     * @param list<string> $r  @param array<string,int> $map
     * @param ?int $hintId  valor da coluna ID SISTEMA da linha (só vale se nada na linha o contradisser)
     * @return ?int id do aluno desta linha (null na simulação e quando a linha foi ignorada)
     */
    private function importRow(ImportRun $run, array $r, int $rowNum, array $map, int $year, ?int $actorId, bool $write, string $label, bool $ambiguousName = false, ?int $hintId = null,
                               ?callable $pendingFor = null, ?int $forcedId = null): ?int
    {
        $g = static fn(string $f): ?string => isset($map[$f]) ? FieldParser::clean($r[$map[$f]] ?? null) : null;
        $warn = static function (string $code, string $msg) use ($run, $rowNum, $label): void {
            $run->finding(ImportRun::AVISO, $code, "Linha {$rowNum} ({$label}): {$msg}", null, $rowNum, $label);
        };
        $name = (string) $g('full_name');

        // ---- identificação
        $cpf = FieldParser::cpf($g('cpf'));
        if ($cpf['digits'] !== null && !$cpf['valid']) {
            $warn('CPF_INVALIDO', 'CPF do aluno não confere com os dígitos verificadores (' . Masker::cpf($cpf['digits']) . '). Será guardado, mas não serve de chave.');
        }
        $email = FieldParser::email($g('school_email'));
        if (!$email['valid']) {
            $warn('EMAIL_INVALIDO', 'E-mail do aluno inválido; ignorado.');
            $email['value'] = null;
        }
        $gEmail = FieldParser::email($g('guardian_email'));
        if (!$gEmail['valid']) {
            $warn('EMAIL_INVALIDO', 'E-mail para contato inválido; ignorado.');
            $gEmail['value'] = null;
        }
        $birth = FieldParser::date($g('birth_date'));
        if ($birth === false) {
            $warn('DATA_INVALIDA', 'Data de nascimento em formato não reconhecido; ignorada.');
            $birth = null;
        }

        // Quem já está no sistema é o mesmo aluno desta linha? Um candidato só serve se nada o contradisser:
        // não pode ter outro CPF válido (o desta linha, se válido, já não achou ninguém) nem outra data de nascimento.
        $nameNorm = Validator::normalizeName($name);
        $compatible = static function (array $s) use ($cpf, $birth): bool {
            $known = StudentRepository::decryptFields($s, ['birth_date'])['birth_date'];
            return !($cpf['valid'] && $s['cpf_bidx'] !== null) && ($known === null || $birth === null || $known === $birth);
        };
        $existing = $forcedId === null ? null : StudentRepository::find($forcedId);
        if ($existing === null && $hintId !== null && ($hinted = StudentRepository::find($hintId)) !== null) {
            // A coluna ID SISTEMA diz quem é o aluno mesmo que o nome ou o CPF tenham sido corrigidos na planilha. Ela só é
            // recusada quando a linha claramente é de outra pessoa (ex.: a planilha foi ordenada sem levar as colunas ocultas).
            $hCpf = $hinted['cpf_bidx'];
            $hBirth = StudentRepository::decryptFields($hinted, ['birth_date'])['birth_date'];
            similar_text((string) $hinted['full_name_norm'], Validator::normalizeName($name), $pct);
            $sameCpf = $cpf['valid'] && $hCpf !== null && hash_equals((string) $hCpf, (string) \App\Security\Crypto::blindIndex((string) $cpf['digits']));
            $otherCpf = $cpf['valid'] && $hCpf !== null && !$sameCpf;
            $births = $birth !== null && $hBirth !== null;
            // aceita: mesmo CPF; ou mesma data de nascimento com nome parecido; ou, sem data para comparar, nome quase idêntico
            if (!$otherCpf && ($sameCpf || ($births && $birth === $hBirth && $pct >= 60.0) || (!$births && $pct >= 88.0))) {
                $existing = $hinted;
            } else {
                $warn('ID_DIVERGENTE', 'A coluna ID SISTEMA desta linha aponta para outro aluno (a planilha pode ter sido ordenada sem as colunas ocultas). O ID foi desconsiderado e o aluno foi identificado pelos dados da linha.');
            }
        }
        if ($existing === null && $cpf['valid']) {
            $existing = StudentRepository::findByCpf((string) $cpf['digits']);
        }
        if ($existing === null && $email['value'] !== null && ($cand = StudentRepository::findBySchoolEmail($email['value'])) !== null && $compatible($cand)) {
            // o e-mail sozinho não basta (irmãos podem usar o mesmo): exige também o mesmo nome ou a mesma data de nascimento
            $known = StudentRepository::decryptFields($cand, ['birth_date'])['birth_date'];
            if ($cand['full_name_norm'] === $nameNorm || ($known !== null && $known === $birth)) {
                $existing = $cand;
            }
        }
        if ($existing === null) {
            $same = StudentRepository::findByNameNorm($nameNorm);
            $fits = array_values(array_filter($same, $compatible));
            $mine = array_values(array_filter($fits, static fn(array $s): bool => $s['source_row_key'] === 'BD#' . $rowNum));
            if (count($fits) === 1 && !$ambiguousName) {
                $existing = $fits[0];
            } elseif (count($mine) === 1) {
                $existing = $mine[0];       // homônimos: é o mesmo se a ficha nasceu desta mesma linha…
            } elseif ($birth !== null && count($strong = array_values(array_filter($fits, static fn(array $s): bool => StudentRepository::decryptFields($s, ['birth_date'])['birth_date'] === $birth))) === 1) {
                $existing = $strong[0];     // …ou se é o único com a mesma data de nascimento
            } elseif ($same !== []) {
                $warn('HOMONIMO', $fits === [] ? 'Existe outro aluno com o mesmo nome e data de nascimento ou CPF diferentes. Tratado como aluno novo.'
                    : 'Há mais de um aluno com este nome e a linha não tem CPF válido para decidir. Tratado como aluno novo.');
            }
            if (!$cpf['valid'] && $email['value'] === null) {
                $run->finding(ImportRun::INFO, 'SEM_CHAVE', "Linha {$rowNum} ({$label}): sem CPF válido nem e-mail do aluno; identificado só por nome" . ($birth ? ' e nascimento' : '') . '.', null, $rowNum, $label);
            }
        }
        if ($existing !== null && $pendingFor !== null && ($mine = $pendingFor((int) $existing['id'])) !== []) {
            // O sistema alterou campos deste aluno e a escrita na planilha ainda está na fila (ou em conflito): a linha é
            // relida com esses campos no valor do sistema, para a leitura não desfazer o que foi alterado aqui.
            $changed = false;
            foreach ($mine as $field => $value) {
                if (isset($map[$field]) && (string) ($r[$map[$field]] ?? '') !== (string) $value) {
                    $r = array_pad($r, $map[$field] + 1, '');
                    $r[$map[$field]] = (string) $value;
                    $changed = true;
                }
            }
            if ($changed) {
                return $this->importRow($run, $r, $rowNum, $map, $year, $actorId, $write, $label, $ambiguousName, null, null, (int) $existing['id']);
            }
        }
        if ($existing !== null && $existing['deleted_at'] !== null) {
            $warn('ALUNO_NA_LIXEIRA', 'O aluno correspondente está na lixeira do sistema; a linha foi ignorada. Restaure-o antes, se for o caso.');
            $run->count('ignoradas');
            return null;
        }
        // o e-mail @scseduca do aluno é único no sistema
        if ($email['value'] !== null && ($owner = StudentRepository::findBySchoolEmail($email['value'])) !== null && ($existing === null || (int) $owner['id'] !== (int) $existing['id'])) {
            $warn('EMAIL_DUPLICADO', 'O e-mail do aluno já pertence a outro aluno; não foi gravado nesta ficha.');
            $email['value'] = null;
        }

        // ---- situação e turma
        $withdrawnOn = FieldParser::date($g('withdrawn_on'));
        $transferredOn = FieldParser::date($g('transferred_on'));
        if ($withdrawnOn === false) { $warn('DATA_INVALIDA', 'Data da desistência em formato não reconhecido; ignorada.'); $withdrawnOn = null; }
        if ($transferredOn === false) { $warn('DATA_INVALIDA', 'Data da transferência em formato não reconhecido; ignorada.'); $transferredOn = null; }
        $withdrawalReason = $g('withdrawal_reason');
        $transferReason = $g('transfer_reason');
        $previousClass = $g('previous_class');
        $enrollStatus = 'ATIVA';
        $studentStatus = 'ATIVO';
        if ($withdrawalReason !== null || $withdrawnOn !== null) {
            [$enrollStatus, $studentStatus] = ['DESISTENTE', 'DESISTENTE'];
        } elseif (($transferReason !== null || $transferredOn !== null) && $previousClass === null) {
            [$enrollStatus, $studentStatus] = ['TRANSFERIDA', 'TRANSFERIDO'];
        }
        $grade = FieldParser::grade($g('grade'));
        $letter = FieldParser::letter($g('letter'));
        if ($grade === null || $letter === null) {
            // três casos diferentes para quem lê o relatório: escrito errado, saiu da escola, ou ativo sem turma (o que pede ação)
            if ($g('grade') !== null || $g('letter') !== null) {
                $warn('TURMA_INVALIDA', 'Ano ou turma não reconhecidos (Ano Letivo = "' . mb_substr($g('grade') ?? '', 0, 20) . '", Turma = "' . mb_substr($g('letter') ?? '', 0, 20) . '"). A ficha é importada sem matrícula em turma.');
            } else {
                // Regra informada pela escola (06/12/2026): na BD, linha sem Ano Letivo e sem Turma é de aluno que desistiu,
                // mesmo quando a data e o motivo da desistência não foram preenchidos.
                if ($studentStatus === 'ATIVO') {
                    [$enrollStatus, $studentStatus] = ['DESISTENTE', 'DESISTENTE'];
                }
                $run->finding(ImportRun::INFO, 'SEM_TURMA_INATIVO', "Linha {$rowNum} ({$label}): sem Ano Letivo e Turma na planilha; consta como " . ($studentStatus === 'DESISTENTE' ? 'desistente' : 'transferido') . '. A ficha é importada com essa situação, sem matrícula ativa.', null, $rowNum, $label);
            }
        }

        // ---- ficha
        $bool = static function (string $f) use ($g, $warn): ?bool {
            $raw = $g($f);
            $b = FieldParser::bool($raw);
            if ($raw !== null && $b === null) { $warn('VALOR_NAO_RECONHECIDO', 'Resposta "' . mb_substr($raw, 0, 30) . '" não é sim/não na coluna ' . BdLayout::FIELDS[$f][0] . '.'); }
            return $b;
        };
        $health = [];
        foreach (self::HEALTH as $field => [$key, $isBool]) {
            $raw = $g($field);
            if ($raw === null) { continue; }
            $health[$key] = $isBool ? (FieldParser::bool($raw) ?? $raw) : $raw;
        }
        $extra = [];
        foreach (self::EXTRA as $field => $labelExtra) {
            if (($v = $g($field)) !== null) { $extra[$labelExtra] = mb_substr($v, 0, 200); }
        }
        $obs = trim(implode("\n", array_filter([$g('observations'), $g('observations_extra')])));
        $data = [
            'full_name' => $name, 'school_email' => $email['value'], 'cpf' => $cpf['digits'], 'rg' => $g('rg'), 'birth_date' => $birth,
            'birth_city' => $g('birth_city') === null ? null : mb_substr((string) $g('birth_city'), 0, 80),
            'birth_state' => ($uf = $g('birth_state')) !== null && preg_match('/^[A-Za-z]{2}$/', $uf) ? mb_strtoupper($uf) : null,
            'origin_school' => $g('origin_school') === null ? null : mb_substr((string) $g('origin_school'), 0, 160),
            'guardian_email' => $gEmail['value'], 'guardian_phone' => $g('g1_phone'), 'address' => $g('address'), 'address_complement' => $g('address_complement'),
            'residential_phone' => $g('residential_phone'), 'emergency_name' => $g('emergency_name'),
            'emergency_relationship' => $g('emergency_relationship') === null ? null : mb_substr((string) $g('emergency_relationship'), 0, 60),
            'emergency_phone' => $g('emergency_phone'), 'parents_separated' => $bool('parents_separated'), 'lives_with' => $g('lives_with'),
            'filled_by' => $g('filled_by'), 'observations' => $obs === '' ? null : $obs, 'photo_ref' => $g('photo_ref'), 'has_photo' => FieldParser::bool($g('has_photo')),
            'form_submitted_at' => FieldParser::dateTime($g('form_submitted_at')), 'skin_color' => $g('skin_color'), 'extra' => $extra, 'status' => $studentStatus,
            'image_consent' => $bool('image_consent'), 'source_row_key' => 'BD#' . $rowNum,
            'guardians' => [1 => ['name' => $g('g1_name'), 'rg' => $g('g1_rg'), 'cpf' => $g('g1_cpf'), 'phone' => $g('g1_phone'), 'phone2' => $g('g1_phone2')],
                            2 => ['name' => $g('g2_name'), 'rg' => $g('g2_rg'), 'cpf' => $g('g2_cpf'), 'phone' => $g('g2_phone'), 'phone2' => $g('g2_phone2')]],
            'pickup' => [1 => ['name' => $g('p1_name'), 'relationship' => $g('p1_relationship'), 'phone' => $g('p1_phone')],
                         2 => ['name' => $g('p2_name'), 'relationship' => $g('p2_relationship'), 'phone' => $g('p2_phone')]],
            'health' => $health,
        ];
        foreach ([1, 2] as $pos) {
            $gc = FieldParser::cpf($data['guardians'][$pos]['cpf']);
            if ($gc['digits'] !== null && !$gc['valid']) { $warn('CPF_RESP_INVALIDO', 'CPF do ' . ($pos === 1 ? 'responsável direto' : 'segundo responsável') . ' não confere com os dígitos verificadores.'); }
            $data['guardians'][$pos]['cpf'] = $gc['digits'];
        }
        $exit = $bool('exit_authorized');
        $rowHash = hash('sha256', json_encode([$data, $grade, $letter, $enrollStatus, $exit, $g('weekday'), $g('time_range'), $g('teacher'), $previousClass, $transferReason,
            $transferredOn, $withdrawalReason, $withdrawnOn, $g('reenrollment_status'), $g('reenrolled_date'), $g('reenrolled_time')], JSON_UNESCAPED_UNICODE));
        $data['row_hash'] = $rowHash;

        $unchanged = $existing !== null && $existing['source_row_hash'] === $rowHash;
        $run->count($unchanged ? 'inalteradas' : ($existing === null ? 'criadas' : 'atualizadas'));
        $hasClass = $grade !== null && $letter !== null;
        if (!$write) {
            // simulação: prevê a mudança de turma de quem já está matriculado em outra
            if ($existing !== null && $hasClass && $enrollStatus === 'ATIVA' && ($active = EnrollmentRepository::active((int) $existing['id'], $year)) !== null) {
                $target = ClassRepository::find($year, $grade, $letter);
                if ($target === null || (int) $target['id'] !== (int) $active['class_id']) {
                    $from = Database::value('SELECT code FROM classes WHERE id = :id', ['id' => $active['class_id']]);
                    $run->finding(ImportRun::INFO, 'REMANEJADO', "Linha {$rowNum} ({$label}): está em {$from} e a BD indica {$grade}{$letter}. Ao gravar, a matrícula em {$from} será encerrada como remanejada e aberta em {$grade}{$letter}.", null, $rowNum, $label);
                    $run->count('remanejadas');
                }
            }
            return null;
        }
        $studentId = $unchanged ? (int) $existing['id'] : StudentRepository::save($existing, $data, $actorId)['id'];
        if (!$hasClass) {
            // saiu da escola e a planilha já não diz a turma: a matrícula que estava ativa é encerrada (fica no histórico)
            if ($enrollStatus !== 'ATIVA' && ($open = EnrollmentRepository::active($studentId, $year)) !== null) {
                $endedOn = ($enrollStatus === 'DESISTENTE' ? $withdrawnOn : $transferredOn) ?? date('Y-m-d');
                Database::updateVersioned('enrollments', (int) $open['id'], (int) $open['version'], array_filter(['status' => $enrollStatus, 'ended_on' => $endedOn, 'withdrawn_on' => $withdrawnOn,
                    'withdrawal_reason' => $withdrawalReason === null ? null : mb_substr($withdrawalReason, 0, 300), 'transferred_on' => $transferredOn,
                    'transfer_reason' => $transferReason === null ? null : mb_substr($transferReason, 0, 300)], static fn($v) => $v !== null) + ['updated_by' => $actorId]);
                \App\Security\AuditLog::log('EDITAR', 'enrollments', (int) $open['id'], 'Matrícula encerrada (' . mb_strtolower($enrollStatus) . '): a BD não indica mais turma para o aluno', ['status' => ['de' => 'ATIVA', 'para' => $enrollStatus]]);
                $run->count('matriculas_encerradas');
            }
            return $studentId;
        }
        [$start, $end] = FieldParser::timeRange($g('time_range'));
        // dia, horário e professor da BD só preenchem o que estiver vazio na turma (a planilha de turmas é quem manda nesses dados)
        $class = ClassRepository::findOrCreate($year, $grade, $letter, ['weekday' => FieldParser::weekday($g('weekday')), 'starts_at' => $start, 'ends_at' => $end,
            'period' => FieldParser::period($start), 'teacher_name' => $g('teacher') === null ? null : mb_substr((string) $g('teacher'), 0, 80)], $actorId, true);
        if ($class['created']) { $run->count('turmas_criadas'); }
        $attrs = [
            'exit_authorized' => $exit, 'previous_class_label' => $previousClass === null ? null : mb_substr($previousClass, 0, 40),
            'transfer_reason' => $transferReason === null ? null : mb_substr($transferReason, 0, 300), 'transferred_on' => $transferredOn,
            'withdrawal_reason' => $withdrawalReason === null ? null : mb_substr($withdrawalReason, 0, 300), 'withdrawn_on' => $withdrawnOn,
            'reenrollment_status' => $g('reenrollment_status') === null ? null : mb_substr((string) $g('reenrollment_status'), 0, 60),
            'reenrolled_at' => FieldParser::dateTime($g('reenrolled_date'), $g('reenrolled_time')),
        ];
        $res = EnrollmentRepository::ensure($studentId, $class['id'], $year, $enrollStatus, $attrs, $actorId);
        if ($res['action'] === 'conflict') {
            // o aluno está ativo em outra turma e a BD indica esta: remanejamento (nada é apagado; a matrícula antiga fica no histórico)
            $old = Database::row('SELECT e.*, c.code FROM enrollments e JOIN classes c ON c.id = e.class_id WHERE e.id = :id', ['id' => $res['id']]);
            Database::updateVersioned('enrollments', (int) $old['id'], (int) $old['version'], ['status' => 'REMANEJADA', 'ended_on' => $transferredOn ?? date('Y-m-d'), 'updated_by' => $actorId]);
            \App\Security\AuditLog::log('EDITAR', 'enrollments', (int) $old['id'], "Matrícula em {$old['code']} encerrada como remanejada (a BD indica {$grade}{$letter})", ['status' => ['de' => 'ATIVA', 'para' => 'REMANEJADA']]);
            $res = EnrollmentRepository::ensure($studentId, $class['id'], $year, $enrollStatus, $attrs + ['previous_class_label' => mb_substr((string) $old['code'], 0, 40)], $actorId);
            if ($res['action'] === 'conflict') {
                throw new \RuntimeException('não foi possível mudar a matrícula de turma');
            }
            Database::insert('class_transfers', ['student_id' => $studentId, 'from_enrollment_id' => (int) $old['id'], 'to_enrollment_id' => (int) $res['id'], 'from_class_id' => (int) $old['class_id'],
                'to_class_id' => $class['id'], 'school_year' => $year, 'transferred_by' => $actorId, 'reason' => mb_substr($transferReason ?? 'Importação da BD: a planilha indica outra turma', 0, 500), 'created_by' => $actorId]);
            $run->finding(ImportRun::INFO, 'REMANEJADO', "Linha {$rowNum} ({$label}): estava em {$old['code']} e a BD indica {$grade}{$letter}. A matrícula em {$old['code']} foi encerrada como remanejada e aberta em {$grade}{$letter}.", null, $rowNum, $label);
            $run->count('remanejadas');
        } elseif ($res['action'] === 'created') {
            $run->count('matriculas_criadas');
        }
        return $studentId;
    }
}
