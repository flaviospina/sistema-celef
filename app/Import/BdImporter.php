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
     * @param array<string,mixed> $sheet linha de connected_sheets
     * @return array{done:bool,run_id:int,offset:int,total:int}
     */
    public function run(array $sheet, string $tab, int $year, bool $write, int $actorId, int $deadline, ?int $resumeRunId = null, int $batch = 500): array
    {
        $rows = SheetsClient::get((string) $sheet['spreadsheet_id'], SheetsClient::range($tab, 'A1:CZ'), $deadline);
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
        $map = $layout['map'];
        $total = count($rows) - 1;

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

        // Duplicidades na planilha inteira (por CPF válido; sem CPF, por nome + nascimento). A última linha vence.
        $get = static fn(array $r, string $f): ?string => isset($map[$f]) ? FieldParser::clean($r[$map[$f]] ?? null) : null;
        $lastByKey = [];
        $keyOfRow = [];
        for ($i = 1; $i <= $total; $i++) {
            $name = $get($rows[$i], 'full_name');
            if ($name === null) { continue; }
            $cpf = FieldParser::cpf($get($rows[$i], 'cpf'));
            $birth = FieldParser::date($get($rows[$i], 'birth_date'));
            $key = $cpf['valid'] ? 'cpf:' . $cpf['digits'] : 'nome:' . Validator::normalizeName($name) . '|' . (is_string($birth) ? $birth : '');
            $keyOfRow[$i] = $key;
            $lastByKey[$key] = $i;
        }

        Database::setActor($actorId, $write ? 'CARGA_INICIAL_PLANILHA' : 'APP');
        $processed = 0;
        $i = $offset;
        for (; $i <= $total; $i++) {
            if ($processed >= $batch || time() >= $deadline - 3) {
                break;
            }
            $r = $rows[$i];
            $rowNum = $i + 1;
            $name = $get($r, 'full_name');
            if ($name === null) {
                if (trim(implode('', $r)) !== '') { $run->count('sem_nome'); }
                continue;
            }
            $processed++;
            $run->count('lidas');
            $label = Masker::name($name);
            if (($lastByKey[$keyOfRow[$i]] ?? $i) !== $i) {
                $run->finding(ImportRun::AVISO, str_starts_with($keyOfRow[$i], 'cpf:') ? 'DUPLICADO_CPF' : 'DUPLICADO_NOME',
                    "Linha {$rowNum} ({$label}) repete o mesmo aluno da linha " . ($lastByKey[$keyOfRow[$i]] + 1) . '. Vale a linha mais abaixo; esta foi ignorada.', null, $rowNum, $label);
                $run->count('ignoradas');
                continue;
            }
            try {
                if ($write) {
                    Database::transaction(fn() => $this->importRow($run, $r, $rowNum, $map, $year, $actorId, true, $label));
                } else {
                    $this->importRow($run, $r, $rowNum, $map, $year, $actorId, false, $label);
                }
            } catch (\Throwable $e) {
                \App\Security\Logger::exception($e, 'Falha ao importar linha da BD');
                $run->finding(ImportRun::ERRO, 'ERRO_LINHA', "Linha {$rowNum} ({$label}) não pôde ser importada: " . mb_substr($e->getMessage(), 0, 200), null, $rowNum, $label);
                $run->count('erros');
            }
        }
        Database::setActor($actorId, 'APP');
        if ($i <= $total) {
            $run->pause(['offset' => $i, 'tab' => $tab, 'year' => $year, 'total' => $total]);
            return ['done' => false, 'run_id' => $run->id, 'offset' => $i, 'total' => $total];
        }
        $run->finish('OK', ['aba' => $tab, 'ano_letivo' => $year, 'linhas_na_aba' => $total, 'modo' => $write ? 'GRAVAR' : 'SIMULAÇÃO']);
        return ['done' => true, 'run_id' => $run->id, 'offset' => $total, 'total' => $total];
    }

    /** @param list<string> $r  @param array<string,int> $map */
    private function importRow(ImportRun $run, array $r, int $rowNum, array $map, int $year, int $actorId, bool $write, string $label): void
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

        $existing = null;
        $method = 'NOME';
        if ($cpf['valid']) {
            $existing = StudentRepository::findByCpf((string) $cpf['digits']);
            $method = 'CPF';
        }
        if ($existing === null && $email['value'] !== null) {
            $existing = StudentRepository::findBySchoolEmail($email['value']);
            if ($existing !== null) { $method = 'EMAIL'; }
        }
        if ($existing === null) {
            // sem CPF/e-mail conhecidos: só casa pelo nome se for único e a data de nascimento não contradisser
            $same = StudentRepository::findByNameNorm(Validator::normalizeName($name));
            if (count($same) === 1) {
                $known = StudentRepository::decryptFields($same[0], ['birth_date', 'cpf']);
                $birthOk = $known['birth_date'] === null || $birth === null || $known['birth_date'] === $birth;
                $cpfOk = $known['cpf'] === null || !$cpf['valid'] || $known['cpf'] === $cpf['digits'];
                if ($birthOk && $cpfOk) {
                    $existing = $same[0];
                } else {
                    $warn('HOMONIMO', 'Existe outro aluno com o mesmo nome e data de nascimento ou CPF diferentes. Tratado como aluno novo.');
                }
            } elseif (count($same) > 1) {
                $warn('HOMONIMO', 'Há mais de um aluno com este nome no sistema e a linha não tem CPF válido para decidir. Tratado como aluno novo.');
            }
            if (!$cpf['valid'] && $email['value'] === null) {
                $run->finding(ImportRun::INFO, 'SEM_CHAVE', "Linha {$rowNum} ({$label}): sem CPF válido nem e-mail do aluno; identificado só por nome" . ($birth ? ' e nascimento' : '') . '.', null, $rowNum, $label);
            }
        }
        if ($existing !== null && $existing['deleted_at'] !== null) {
            $warn('ALUNO_NA_LIXEIRA', 'O aluno correspondente está na lixeira do sistema; a linha foi ignorada. Restaure-o antes, se for o caso.');
            $run->count('ignoradas');
            return;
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
            $warn('SEM_TURMA', 'Ano ou turma não reconhecidos (Ano Letivo = "' . ($g('grade') ?? '') . '", Turma = "' . ($g('letter') ?? '') . '"). A ficha é importada sem matrícula em turma.');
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
            if ($gc['digits'] !== null && !$gc['valid']) { $warn('CPF_INVALIDO', 'CPF do ' . ($pos === 1 ? 'responsável direto' : 'segundo responsável') . ' não confere com os dígitos verificadores.'); }
            $data['guardians'][$pos]['cpf'] = $gc['digits'];
        }
        $exit = $bool('exit_authorized');
        $rowHash = hash('sha256', json_encode([$data, $grade, $letter, $enrollStatus, $exit, $g('weekday'), $g('time_range'), $g('teacher'), $previousClass, $transferReason,
            $transferredOn, $withdrawalReason, $withdrawnOn, $g('reenrollment_status'), $g('reenrolled_date'), $g('reenrolled_time')], JSON_UNESCAPED_UNICODE));
        $data['row_hash'] = $rowHash;

        if ($existing !== null && $existing['source_row_hash'] === $rowHash) {
            $run->count('inalteradas');
            return;
        }
        $run->count($existing === null ? 'criadas' : 'atualizadas');
        if (!$write) {
            return;
        }
        $saved = StudentRepository::save($existing, $data, $actorId);

        if ($grade !== null && $letter !== null) {
            [$start, $end] = FieldParser::timeRange($g('time_range'));
            $class = ClassRepository::findOrCreate($year, $grade, $letter, ['weekday' => FieldParser::weekday($g('weekday')), 'starts_at' => $start, 'ends_at' => $end,
                'period' => FieldParser::period($start), 'teacher_name' => $g('teacher') === null ? null : mb_substr((string) $g('teacher'), 0, 80)], $actorId);
            if ($class['created']) { $run->count('turmas_criadas'); }
            $res = EnrollmentRepository::ensure($saved['id'], $class['id'], $year, $enrollStatus, [
                'exit_authorized' => $exit, 'previous_class_label' => $previousClass === null ? null : mb_substr($previousClass, 0, 40),
                'transfer_reason' => $transferReason === null ? null : mb_substr($transferReason, 0, 300), 'transferred_on' => $transferredOn,
                'withdrawal_reason' => $withdrawalReason === null ? null : mb_substr($withdrawalReason, 0, 300), 'withdrawn_on' => $withdrawnOn,
                'reenrollment_status' => $g('reenrollment_status') === null ? null : mb_substr((string) $g('reenrollment_status'), 0, 60),
                'reenrolled_at' => FieldParser::dateTime($g('reenrolled_date'), $g('reenrolled_time')),
            ], $actorId);
            if ($res['action'] === 'conflict') {
                $other = Database::value('SELECT code FROM classes WHERE id = :id', ['id' => $res['conflict_class_id']]);
                $run->finding(ImportRun::ERRO, 'ALUNO_EM_DUAS_TURMAS', "Linha {$rowNum} ({$label}): o aluno já tem matrícula ativa em {$other} neste ano; a matrícula em {$grade}{$letter} não foi criada.", null, $rowNum, $label);
            } elseif ($res['action'] === 'created') {
                $run->count('matriculas_criadas');
            }
        }
    }
}
