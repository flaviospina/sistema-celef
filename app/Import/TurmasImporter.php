<?php
// app/Import/TurmasImporter.php — importa a planilha de turmas no formato "uma aba por ano, turmas em blocos":
//   título do bloco:  "6º ANO - A - Segunda-feira (8h - 9h40) - Fulana"  ou  "7º ANO - D - SALA FECHADA"
//   cabeçalho:        Nº | NOME | Observações | Imagem | Saida
//   linhas:           alunos; depois vagas numeradas sem nome; rodapé "TOTAL DE ALUNOS MATRICULADOS NA TURMA"
// A planilha só tem o NOME do aluno. O vínculo com a ficha é proposto pelo nome normalizado e fica pendente de confirmação.
declare(strict_types=1);

namespace App\Import;

use App\Database;
use App\Google\SheetsClient;
use App\models\ClassRepository;
use App\models\EnrollmentRepository;
use App\models\StudentRepository;
use App\Security\Masker;
use App\Security\Validator;

final class TurmasImporter
{
    /**
     * Lê uma aba e devolve os blocos encontrados.
     * @param list<list<string>> $rows
     * @return list<array{title:string,info:?array,header_row:int,cols:array<string,int>,students:list<array<string,mixed>>,vacancies:int}>
     */
    public static function readBlocks(array $rows): array
    {
        $norm = static fn(?string $v): string => Validator::normalizeName((string) $v);
        $headers = [];
        foreach ($rows as $i => $r) {
            foreach ($r as $c => $cell) {
                if ($norm($cell) === 'NOME' && $c > 0 && in_array($norm($r[$c - 1] ?? ''), ['Nº', 'N°', 'NO', 'N', 'Nº.', 'NUMERO'], true)) {
                    $cols = ['num' => $c - 1, 'name' => $c];
                    foreach ($r as $c2 => $h) {
                        $k = $norm($h);
                        if (str_starts_with($k, 'OBSERVA')) { $cols['obs'] = $c2; }
                        elseif ($k === 'IMAGEM') { $cols['img'] = $c2; }
                        elseif ($k === 'SAIDA') { $cols['out'] = $c2; }
                    }
                    $headers[] = ['row' => $i, 'cols' => $cols];
                    break;
                }
            }
        }
        $blocks = [];
        foreach ($headers as $n => $h) {
            // título: até 4 linhas acima do cabeçalho, em qualquer célula
            $title = '';
            $info = null;
            for ($up = 1; $up <= 4 && $h['row'] - $up >= 0; $up++) {
                foreach ($rows[$h['row'] - $up] as $cell) {
                    if (($parsed = FieldParser::classTitle($cell)) !== null) { $title = trim($cell); $info = $parsed; break 2; }
                }
            }
            $end = isset($headers[$n + 1]) ? $headers[$n + 1]['row'] - 1 : count($rows) - 1;
            $students = [];
            $vacancies = 0;
            for ($i = $h['row'] + 1; $i <= $end; $i++) {
                $r = $rows[$i] ?? [];
                $name = FieldParser::clean($r[$h['cols']['name']] ?? null);
                $num = FieldParser::clean($r[$h['cols']['num']] ?? null);
                $joined = $norm(implode(' ', $r));
                if (str_contains($joined, 'TOTAL DE ALUNOS')) { break; }                          // rodapé da turma
                if ($name !== null && FieldParser::classTitle($name) !== null) { break; }         // já é o título do próximo bloco
                if ($name === null) {
                    if ($num !== null && ctype_digit($num)) { $vacancies++; }
                    continue;
                }
                if (!preg_match('/\p{L}{2}/u', $name) || str_starts_with($norm($name), 'PREFEITURA') || str_starts_with($norm($name), 'CELEF')) { continue; }
                $students[] = ['row' => $i + 1, 'num' => ($num !== null && ctype_digit($num)) ? (int) $num : null, 'name' => $name,
                    'obs' => isset($h['cols']['obs']) ? FieldParser::clean($r[$h['cols']['obs']] ?? null) : null,
                    'img' => isset($h['cols']['img']) ? FieldParser::bool($r[$h['cols']['img']] ?? null) : null,
                    'out' => isset($h['cols']['out']) ? FieldParser::bool($r[$h['cols']['out']] ?? null) : null];
            }
            $blocks[] = ['title' => $title, 'info' => $info, 'header_row' => $h['row'] + 1, 'cols' => $h['cols'], 'students' => $students, 'vacancies' => $vacancies];
        }
        return $blocks;
    }

    /**
     * @param array<string,mixed> $sheet linha de connected_sheets (school_year obrigatório)
     * @return array{run_id:int}
     */
    public function run(array $sheet, bool $write, int $actorId, int $deadline): array
    {
        $year = (int) ($sheet['school_year'] ?? 0);
        if ($year < 2020) {
            throw new ImportException('Informe o ano letivo desta planilha em Admin → Planilhas conectadas antes de importar as turmas.');
        }
        $meta = SheetsClient::metadata((string) $sheet['spreadsheet_id'], $deadline);
        $tabs = array_values(array_filter($meta['tabs'], static fn(array $t): bool => (bool) preg_match('/^\s*[1-9]\s*[º°o]?\s*ANO\b/iu', $t['title'])));
        if ($tabs === []) {
            throw new ImportException('A planilha "' . $sheet['name'] . '" não tem abas de lista de turma (abas chamadas "1º ANO …" até "9º ANO …"). Este item serve para a planilha de TURMAS. '
                . 'As fichas dos alunos (aba BD) entram pelo item 2, que já cria as turmas e as matrículas do ano letivo informado.');
        }
        $ranges = array_map(static fn(array $t): string => SheetsClient::range($t['title'], 'A1:J600'), $tabs);
        $data = SheetsClient::batchGet((string) $sheet['spreadsheet_id'], $ranges, $deadline);

        $run = ImportRun::start('TURMAS', $write, (int) $sheet['id'], $year, $actorId);
        Database::setActor($actorId, $write ? 'PLANILHA:' . mb_substr((string) $sheet['name'], 0, 45) : 'APP');
        $seenNames = [];
        try {
            foreach ($tabs as $ti => $tab) {
                $blocks = self::readBlocks($data[$ranges[$ti]] ?? []);
                if ($blocks === []) {
                    $run->finding(ImportRun::AVISO, 'ABA_SEM_TURMAS', "Aba \"{$tab['title']}\": nenhum cabeçalho \"Nº | NOME\" encontrado.");
                    continue;
                }
                $tabGrade = FieldParser::grade($tab['title']);
                $tabId = $write ? $this->ensureTab((int) $sheet['id'], $tab, $actorId) : null;
                foreach ($blocks as $b) {
                    $run->count('turmas_lidas');
                    if ($b['info'] === null) {
                        $run->finding(ImportRun::ERRO, 'TITULO_NAO_RECONHECIDO', "Aba \"{$tab['title']}\", cabeçalho na linha {$b['header_row']}: não reconheci o título da turma nas linhas acima (esperado: \"6º ANO - A - Segunda-feira (8h - 9h40) - Professor\"). Bloco ignorado.", $tabId, $b['header_row']);
                        continue;
                    }
                    $info = $b['info'];
                    $code = "{$info['grade']}{$info['letter']}/{$year}";
                    if ($tabGrade !== null && $tabGrade !== $info['grade']) {
                        $run->finding(ImportRun::AVISO, 'TURMA_EM_ABA_ERRADA', "Turma {$code} está na aba \"{$tab['title']}\".", $tabId, $b['header_row']);
                    }
                    if (!$info['closed'] && ($info['weekday'] === null || $info['starts_at'] === null)) {
                        $run->finding(ImportRun::AVISO, 'TITULO_INCOMPLETO', "Turma {$code}: dia ou horário não reconhecidos no título \"" . mb_substr($b['title'], 0, 80) . '".', $tabId, $b['header_row']);
                    }
                    $classId = null;
                    if ($write) {
                        $class = Database::transaction(fn() => ClassRepository::findOrCreate($year, $info['grade'], $info['letter'], [
                            'weekday' => $info['weekday'], 'starts_at' => $info['starts_at'], 'ends_at' => $info['ends_at'], 'period' => FieldParser::period($info['starts_at']),
                            'teacher_name' => $info['teacher'], 'is_closed' => $info['closed'] ? 1 : 0, 'sheet_title' => mb_substr($b['title'], 0, 200)], $actorId));
                        $classId = $class['id'];
                        $run->count($class['created'] ? 'turmas_criadas' : ($class['updated'] ? 'turmas_atualizadas' : 'turmas_inalteradas'));
                    } else {
                        $run->count(ClassRepository::find($year, $info['grade'], $info['letter']) === null ? 'turmas_criadas' : 'turmas_inalteradas');
                    }
                    foreach ($b['students'] as $st) {
                        $run->count('lidas');
                        $norm = Validator::normalizeName($st['name']);
                        $label = Masker::name($st['name']);
                        if (isset($seenNames[$norm])) {
                            $run->finding(ImportRun::ERRO, 'ALUNO_EM_DUAS_TURMAS', "{$label} aparece em {$seenNames[$norm]} e em {$code} (aba \"{$tab['title']}\", linha {$st['row']}). A segunda ocorrência foi ignorada.", $tabId, $st['row'], $label);
                            continue;
                        }
                        $seenNames[$norm] = $code;
                        try {
                            if ($write) {
                                Database::transaction(fn() => $this->importStudent($run, $st, $norm, $label, (int) $classId, $code, $year, $tabId, $tab['title'], $actorId, true));
                            } else {
                                $this->importStudent($run, $st, $norm, $label, 0, $code, $year, null, $tab['title'], $actorId, false);
                            }
                        } catch (\Throwable $e) {
                            \App\Security\Logger::exception($e, 'Falha ao importar aluno da lista de turmas');
                            $run->finding(ImportRun::ERRO, 'ERRO_LINHA', "{$label} ({$code}, linha {$st['row']}): " . mb_substr($e->getMessage(), 0, 200), $tabId, $st['row'], $label);
                        }
                    }
                    if (time() >= $deadline - 2) {
                        throw new ImportException('O tempo desta execução acabou antes de ler todas as turmas. Execute novamente: o que já foi gravado não é duplicado.');
                    }
                }
            }
            $run->finish('OK', ['planilha' => $sheet['name'], 'ano_letivo' => $year, 'abas' => array_column($tabs, 'title'), 'modo' => $write ? 'GRAVAR' : 'SIMULAÇÃO']);
        } catch (ImportException $e) {
            $run->finish('PARTIAL', ['planilha' => $sheet['name'], 'ano_letivo' => $year, 'modo' => $write ? 'GRAVAR' : 'SIMULAÇÃO'], $e->getMessage());
        } finally {
            Database::setActor($actorId, 'APP');
        }
        return ['run_id' => $run->id];
    }

    /** @param array{row:int,num:?int,name:string,obs:?string,img:?bool,out:?bool} $st */
    private function importStudent(ImportRun $run, array $st, string $norm, string $label, int $classId, string $code, int $year, ?int $tabId, string $tabTitle, int $actorId, bool $write): void
    {
        $matches = StudentRepository::findByNameNorm($norm);
        if (count($matches) > 1) {
            $run->finding(ImportRun::ERRO, 'HOMONIMO', "{$label} ({$code}, linha {$st['row']}): há " . count($matches) . ' alunos com este nome no sistema. Vincule manualmente.', $tabId, $st['row'], $label);
            $run->count('pendentes');
            return;
        }
        $obsNorm = Validator::normalizeName((string) $st['obs']);
        $status = str_contains($obsNorm, 'DESISTENTE') ? 'DESISTENTE' : (str_contains($obsNorm, 'REMANEJADO') ? 'REMANEJADA' : (str_contains($obsNorm, 'TRANSFERIDO') ? 'TRANSFERIDA' : 'ATIVA'));
        $student = $matches[0] ?? null;
        if ($student === null) {
            $run->count('fichas_provisorias');
            $run->finding(ImportRun::INFO, 'ALUNO_SEM_FICHA', "{$label} ({$code}, linha {$st['row']}): não há ficha com este nome. " . ($write ? 'Criada ficha provisória (só o nome).' : 'Seria criada ficha provisória (só o nome).'), $tabId, $st['row'], $label);
        } else {
            $run->count('vinculados_por_nome');
            if ($st['img'] !== null && (int) $student['image_consent'] !== (int) $st['img'] && (int) $student['is_stub'] === 0) {
                $run->finding(ImportRun::AVISO, 'IMAGEM_DIVERGENTE', "{$label} ({$code}): a caixa \"Imagem\" da lista (" . ($st['img'] ? 'sim' : 'não') . ') difere da autorização de imagem da ficha (' . ((int) $student['image_consent'] ? 'sim' : 'não') . '). A ficha não foi alterada.', $tabId, $st['row'], $label);
            }
        }
        if (!$write) {
            return;
        }
        $studentId = $student === null ? StudentRepository::createStub($st['name'], $actorId, "{$tabTitle}#{$st['row']}") : (int) $student['id'];
        if ($student === null && $st['img'] !== null) {
            Database::run('UPDATE students SET image_consent = :c, updated_by = :u WHERE id = :id', ['c' => (int) $st['img'], 'u' => $actorId, 'id' => $studentId]);
        }
        $res = EnrollmentRepository::ensure($studentId, $classId, $year, $status, ['roll_number' => $st['num'], 'exit_authorized' => $st['out'], 'notes' => $st['obs'], 'link_method' => 'NOME'], $actorId);
        if ($res['action'] === 'conflict') {
            $other = Database::value('SELECT code FROM classes WHERE id = :id', ['id' => $res['conflict_class_id']]);
            $run->finding(ImportRun::ERRO, 'ALUNO_EM_DUAS_TURMAS', "{$label}: já tem matrícula ativa em {$other} em {$year}; não foi matriculado em {$code}.", $tabId, $st['row'], $label);
            return;
        }
        $run->count(['created' => 'matriculas_criadas', 'updated' => 'matriculas_atualizadas', 'unchanged' => 'matriculas_inalteradas'][$res['action']]);
        // estado conhecido da linha (base da sincronização contínua da Fase 5B)
        if ($tabId !== null) {
            $hash = hash('sha256', json_encode([$st['num'], $st['name'], $st['obs'], $st['img'], $st['out']], JSON_UNESCAPED_UNICODE));
            Database::run('INSERT INTO sheet_sync_state (tab_id, `row_number`, row_key, entity, entity_id, row_hash, status, last_seen_at, last_synced_at)
                           VALUES (:t, :r, :k, :e, :i, :h, :s, NOW(3), NOW(3))
                           ON DUPLICATE KEY UPDATE `row_number` = VALUES(`row_number`), entity_id = VALUES(entity_id), row_hash = VALUES(row_hash), status = VALUES(status), last_seen_at = NOW(3), last_synced_at = NOW(3), missing_since = NULL',
                ['t' => $tabId, 'r' => $st['row'], 'k' => mb_substr($code . '#' . $norm, 0, 190), 'e' => 'enrollments', 'i' => $res['id'], 'h' => $hash, 's' => 'OK']);
        }
    }

    /** Garante a linha da aba em connected_sheet_tabs. @param array{gid:int,title:string} $tab */
    private function ensureTab(int $sheetId, array $tab, int $actorId): int
    {
        $row = Database::row('SELECT id FROM connected_sheet_tabs WHERE connected_sheet_id = :s AND sheet_gid = :g', ['s' => $sheetId, 'g' => $tab['gid']]);
        if ($row !== null) {
            return (int) $row['id'];
        }
        return Database::insert('connected_sheet_tabs', ['connected_sheet_id' => $sheetId, 'tab_title' => $tab['title'], 'sheet_gid' => $tab['gid'], 'tab_kind' => 'TURMA',
            'key_field' => 'nome', 'header_row' => 4, 'first_data_row' => 5, 'created_by' => $actorId]);
    }
}
