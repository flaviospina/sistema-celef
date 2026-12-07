<?php
// app/Import/BdLayout.php — mapeamento da aba BD (planilha CARÔMETRO): cabeçalho da planilha → campo do sistema.
// O casamento é pelo TEXTO do cabeçalho (normalizado), não pela posição: se a escola mover ou inserir colunas, continua funcionando.
// Cabeçalhos repetidos ("Grau de parentesco", "Telefone com DDD") são distinguidos pela ordem em que aparecem.
declare(strict_types=1);

namespace App\Import;

use App\Security\Masker;
use App\Security\Validator;

final class BdLayout
{
    /**
     * campo interno => [cabeçalho exato na BD, ocorrência (1 = primeira), obrigatório?]
     * Cabeçalhos conferidos com a linha 1 da aba BD em 30/11/2026 (83 colunas, 5 sem título).
     */
    public const FIELDS = [
        'form_submitted_at'      => ['Carimbo de data/hora', 1, false],
        'school_email'           => ['E-mail do Aluno', 1, false],
        'full_name'              => ['Nome do aluno', 1, true],
        'observations'           => ['OBSERVAÇÕES', 1, false],
        'grade'                  => ['Ano Letivo', 1, false],
        'letter'                 => ['Turma', 1, false],
        'previous_class'         => ['Turma anterior', 1, false],
        'transfer_reason'        => ['Motivo Transferência', 1, false],
        'transferred_on'         => ['Data Transferência', 1, false],
        'weekday'                => ['Dia', 1, false],
        'time_range'             => ['Horário', 1, false],
        'teacher'                => ['Professor', 1, false],
        'birth_date'             => ['Data de nascimento', 1, false],
        'birth_city'             => ['Cidade de nascimento', 1, false],
        'rg'                     => ['RG do aluno', 1, false],
        'birth_state'            => ['UF', 1, false],
        'cpf'                    => ['CPF do aluno', 1, false],
        'origin_school'          => ['Escola em que estuda na rede', 1, false],
        'g1_name'                => ['Nome completo do responsável direto', 1, false],
        'g1_rg'                  => ['RG do responsável', 1, false],
        'g1_cpf'                 => ['CPF do responsável', 1, false],
        'g1_phone'               => ['Telefone do responsável', 1, false],
        'g1_phone2'              => ['Telefone de contato do responsável', 1, false],
        'g2_name'                => ['Nome completo do segundo responsável', 1, false],
        'g2_rg'                  => ['RG do segundo responsável', 1, false],
        'g2_cpf'                 => ['CPF do segundo responsável', 1, false],
        'g2_phone'               => ['Telefone do segundo responsável', 1, false],
        'g2_phone2'              => ['Telefone de recado do segundo responsável', 1, false],
        'address'                => ['Rua, nº, Bairro', 1, false],
        'address_complement'     => ['Complemento (Casa, Apto, Bloco, etc)', 1, false],
        'residential_phone'      => ['Telefone residencial', 1, false],
        'guardian_email'         => ['E-mail para contato', 1, false],
        'h_allergy_medication'   => ['Alérgico a algum tipo de medicamento?', 1, false],
        'h_which_medication'     => ['Qual medicamento?', 1, false],
        'h_disability'           => ['Possui alguma deficiência?', 1, false],
        'h_which_disability'     => ['Qual deficiência?', 1, false],
        'h_allergy'              => ['Possui alguma alergia?', 1, false],
        'h_which_allergy'        => ['Qual alergia?', 1, false],
        'h_hypertensive'         => ['É Hipertenso?', 1, false],
        'h_epileptic'            => ['É Epilético?', 1, false],
        'h_diabetic'             => ['É Diabético?', 1, false],
        'h_asthmatic'            => ['É Asmático?', 1, false],
        'h_bronchitis'           => ['Tem Bronquite?', 1, false],
        'h_treatment'            => ['Faz algum tratamento médico?', 1, false],
        'h_which_treatment'      => ['Qual tratamento médico?', 1, false],
        'emergency_name'         => ['Nome para contato de emergência', 1, false],
        'emergency_relationship' => ['Parentesco', 1, false],
        'emergency_phone'        => ['Telefone com DDD', 1, false],
        'image_consent'          => ['Autoriza uso de imagem', 1, false],
        'exit_authorized'        => ['Autoriza aluno a sair sozinho (Somente maiores de 12 anos)', 1, false],
        'p1_name'                => ['Nome do responsável (1) para pegar o aluno', 1, false],
        'p1_relationship'        => ['Grau de parentesco', 1, false],
        'p1_phone'               => ['Telefone com DDD (1)', 1, false],
        'p2_name'                => ['Nome do responsável (2) para pegar o aluno', 1, false],
        'p2_relationship'        => ['Grau de parentesco (2)', 1, false],
        'p2_phone'               => ['Telefone com DDD (2)', 1, false],
        'filled_by'              => ['Nome completo do responsável pelo preenchimento', 1, false],
        'h_disorder'             => ['O aluno possui algum transtorno? (Laudo obrigatório)', 1, false],
        'h_which_disorder'       => ['Qual transtorno?', 1, false],
        'h_support_level'        => ['Qual o nível de suporte? (em caso de TEA)', 1, false],
        'x_rematricula'          => ['Rematrícula', 1, false],
        'parents_separated'      => ['Pais são separados?', 1, false],
        'lives_with'             => ['Se sim, o aluno mora com quem?', 1, false],
        'photo_ref'              => ['Foto do aluno', 1, false],
        'observations_extra'     => ['Complemento das observações', 1, false],
        'withdrawn_on'           => ['Data', 1, false],
        'withdrawal_reason'      => ['Motivo Desistência', 1, false],
        'has_photo'              => ['Possuí foto', 1, false],
        'x_rematricula_2026'     => ['Rematricula 2026', 1, false],
        'reenrollment_status'    => ['Rematriculado', 1, false],
        'x_apm'                  => ['APM', 1, false],
        'x_declaracao'           => ['Declaração de Escolaridade', 1, false],
        'skin_color'             => ['cor da pele', 1, false],
        'x_condicao_declaracao'  => ['Condição da Declaração', 1, false],
        'x_impressao'            => ['Impressão', 1, false],
        'reenrolled_date'        => ['Data Rematrícula', 1, false],
        'reenrolled_time'        => ['Hora Rematrícula', 1, false],
        // "Idade" existe na BD mas é calculada: não é importada.
    ];

    /** Colunas de controle que o SISTEMA cria à direita da BD (ocultas e protegidas). Não são dado do aluno. */
    public const CONTROL = ['sys_id' => 'ID SISTEMA', 'sys_updated_at' => 'ÚLTIMA ALTERAÇÃO', 'sys_updated_by' => 'ALTERADO POR'];

    /** Campos cujo valor pode aparecer em claro na lista de alterações (os demais saem mascarados). */
    private const OPEN = ['form_submitted_at', 'grade', 'letter', 'previous_class', 'transferred_on', 'weekday', 'time_range', 'teacher', 'birth_state', 'origin_school',
        'image_consent', 'exit_authorized', 'x_rematricula', 'has_photo', 'withdrawn_on', 'x_rematricula_2026', 'reenrollment_status', 'x_apm', 'x_declaracao',
        'x_condicao_declaracao', 'x_impressao', 'reenrolled_date', 'reenrolled_time', 'parents_separated', 'emergency_relationship', 'p1_relationship', 'p2_relationship'];

    /** O campo pode aparecer em claro nas telas e nos registros (não identifica nem expõe ninguém)? */
    public static function isOpen(string $field): bool
    {
        return in_array($field, self::OPEN, true);
    }

    /** Cabeçalho da coluna na planilha para um campo (de dado ou de controle). */
    public static function header(string $field): string
    {
        return self::FIELDS[$field][0] ?? self::CONTROL[$field] ?? $field;
    }

    /**
     * Valor de uma coluna pronto para aparecer em relatório, auditoria ou alerta: documentos, contatos, endereço e saúde
     * nunca saem em claro.
     */
    public static function mask(string $field, ?string $value): string
    {
        $v = trim((string) $value);
        if ($v === '') {
            return '(vazio)';
        }
        return match (true) {
            in_array($field, self::OPEN, true)                    => mb_substr($v, 0, 60),
            str_starts_with($field, 'h_')                         => '(informação de saúde)',
            str_ends_with($field, 'cpf')                          => Masker::cpf(preg_replace('/\D/', '', $v) ?? ''),
            str_ends_with($field, 'rg')                           => Masker::rg($v),
            str_contains($field, 'phone')                         => Masker::phone($v),
            str_contains($field, 'email')                         => Masker::email($v),
            str_ends_with($field, 'name') || $field === 'filled_by' => Masker::name($v),
            $field === 'birth_date'                               => preg_match('/(\d{4})\s*$/', $v, $m) ? '**/**/' . $m[1] : '***',
            default                                               => Masker::generic($v),
        };
    }

    /** Chave de comparação de cabeçalho: sem acento, maiúsculas, espaços e quebras de linha colapsados, sem "?" e ":" finais. */
    public static function key(string $header): string
    {
        $h = Validator::normalizeName(str_replace(["\r", "\n"], ' ', $header));
        return rtrim(preg_replace('/\s+/', ' ', $h) ?? $h, ' ?:.');
    }

    /**
     * Resolve em que coluna está cada campo.
     * @param list<string> $headerRow
     * @return array{map:array<string,int>,control:array<string,int>,missing:list<string>,required_missing:list<string>,unknown:list<string>}
     */
    public static function resolve(array $headerRow): array
    {
        $positions = [];   // chave normalizada → lista de índices de coluna
        foreach ($headerRow as $i => $h) {
            $k = self::key((string) $h);
            if ($k !== '') {
                $positions[$k][] = $i;
            }
        }
        $map = [];
        $missing = [];
        $requiredMissing = [];
        $used = [];
        foreach (self::FIELDS as $field => [$header, $occurrence, $required]) {
            $k = self::key($header);
            $idx = $positions[$k][$occurrence - 1] ?? null;
            if ($idx === null) {
                $missing[] = $header;
                if ($required) {
                    $requiredMissing[] = $header;
                }
                continue;
            }
            $map[$field] = $idx;
            $used[$idx] = true;
        }
        $control = [];
        foreach (self::CONTROL as $field => $header) {
            $idx = $positions[self::key($header)][0] ?? null;
            if ($idx !== null) {
                $control[$field] = $idx;
                $used[$idx] = true;
            }
        }
        $unknown = [];
        foreach ($headerRow as $i => $h) {
            if (trim((string) $h) !== '' && !isset($used[$i]) && self::key((string) $h) !== 'IDADE') {
                $unknown[] = SheetColumn::letter($i + 1) . ': ' . trim(str_replace(["\r", "\n"], ' ', (string) $h));
            }
        }
        return ['map' => $map, 'control' => $control, 'missing' => $missing, 'required_missing' => $requiredMissing, 'unknown' => $unknown];
    }
}
