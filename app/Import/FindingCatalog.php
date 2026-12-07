<?php
// app/Import/FindingCatalog.php — o que significa cada tipo de inconsistência das importações e o que fazer com ele
declare(strict_types=1);

namespace App\Import;

/**
 * Texto de apoio do relatório de importação (tela e CSV). Os achados falam de dados da PLANILHA: a importação
 * não deixa de gravar por causa de um aviso. Cada entrada: [nome curto, o que significa, o que fazer].
 */
final class FindingCatalog
{
    /** @var array<string,array{0:string,1:string,2:string}> */
    public const CODES = [
        'SEM_TURMA'            => ['Aluno ativo sem turma', 'As colunas Ano Letivo e Turma estão em branco e a linha não indica desistência nem transferência. A ficha entra, mas o aluno não aparece em nenhuma turma.', 'Preencher Ano Letivo e Turma na planilha e importar de novo. Se o aluno saiu, preencher a data ou o motivo da desistência.'],
        'SEM_TURMA_INATIVO'    => ['Desistente ou transferido (sem turma)', 'A linha não tem Ano Letivo nem Turma. Pela regra da escola, é aluno que desistiu (ou foi transferido, quando a linha indica). A ficha entra com essa situação e a matrícula que estava ativa é encerrada.', 'Nada a fazer. Se o aluno continua na escola, preencher Ano Letivo e Turma na planilha.'],
        'TURMA_INVALIDA'       => ['Ano ou turma não reconhecidos', 'Há algo escrito em Ano Letivo ou Turma, mas não é um ano de 1 a 9 com uma letra de turma. A ficha entra sem matrícula.', 'Corrigir o valor na planilha (ex.: Ano Letivo 6, Turma A) e importar de novo.'],
        'CPF_INVALIDO'         => ['CPF do aluno inválido', 'O CPF do aluno não passa nos dígitos verificadores (erro de digitação ou outro documento no lugar). Ele é guardado, mas não serve para reconhecer o aluno: a identificação fica por nome e nascimento.', 'Conferir o CPF com o documento e corrigir na planilha.'],
        'CPF_RESP_INVALIDO'    => ['CPF de responsável inválido', 'O CPF de um responsável não passa nos dígitos verificadores. É guardado como está; não afeta a identificação do aluno.', 'Corrigir na planilha quando houver o documento em mãos. Não é urgente.'],
        'EMAIL_DUPLICADO'      => ['E-mail do aluno repetido', 'O mesmo e-mail de aluno aparece em outra ficha (comum entre irmãos ou por cópia de linha). Fica só na primeira ficha; nesta, o campo fica vazio.', 'Colocar o e-mail individual de cada aluno na planilha.'],
        'EMAIL_INVALIDO'       => ['E-mail inválido', 'O e-mail não tem formato válido (falta @, tem espaço, vírgula etc.) e foi ignorado.', 'Corrigir na planilha.'],
        'DATA_INVALIDA'        => ['Data não reconhecida', 'Uma data (nascimento, desistência ou transferência) não pôde ser lida e foi ignorada.', 'Corrigir na planilha no formato dd/mm/aaaa.'],
        'VALOR_NAO_RECONHECIDO' => ['Resposta fora do padrão', 'Uma coluna de sim/não tem outro texto; ficou sem resposta.', 'Trocar por Sim ou Não na planilha.'],
        'DUPLICADO_CPF'        => ['Mesmo aluno em duas linhas (CPF)', 'Duas linhas têm o mesmo CPF. Vale a mais abaixo; a outra é ignorada (dados que faltam na de baixo são aproveitados).', 'Apagar a linha antiga na planilha, se for mesmo repetição.'],
        'DUPLICADO_NOME'       => ['Mesmo aluno em duas linhas (nome)', 'Duas linhas têm o mesmo nome, sem CPF ou nascimento que as diferencie. Foram tratadas como o mesmo aluno; vale a mais abaixo.', 'Se forem alunos diferentes, preencher CPF ou nascimento nas duas linhas.'],
        'DUPLICADO_EMAIL'      => ['Mesmo aluno em duas linhas (e-mail)', 'Duas linhas têm o mesmo e-mail e a mesma data de nascimento. Foram tratadas como o mesmo aluno; vale a mais abaixo.', 'Apagar a linha antiga na planilha, se for mesmo repetição.'],
        'HOMONIMO'             => ['Homônimo', 'Há mais de um aluno com este nome e a linha não tem dado que permita decidir qual é.', 'Preencher o CPF ou o nascimento na planilha.'],
        'SEM_CHAVE'            => ['Identificado só pelo nome', 'A linha não tem CPF válido nem e-mail do aluno. O sistema reconhece o aluno pelo nome e pelo nascimento.', 'Nada obrigatório; preencher o CPF melhora a identificação.'],
        'REMANEJADO'           => ['Mudança de turma', 'O aluno estava em uma turma no sistema e a planilha indica outra. A matrícula antiga foi encerrada como remanejada e a nova foi aberta.', 'Conferir se a turma nova é a correta.'],
        'CONFLITO' => ['Conflito entre planilha e sistema', 'A mesma coluna do mesmo aluno foi alterada na planilha e no sistema antes de uma sincronização.',
            'Nada foi sobrescrito. Decida qual valor vale em Admin → Sincronização.'],
        'LINHA_SUMIU'          => ['Linha que sumiu da aba', 'O aluno era acompanhado nesta aba e sua linha não está mais lá. Nada foi apagado no sistema.', 'Decidir em Admin → Sincronização → Aguardando confirmação.'],
        'ID_DIVERGENTE'        => ['ID SISTEMA de outro aluno', 'A coluna oculta ID SISTEMA da linha aponta para outro aluno (a planilha foi ordenada sem levar as colunas ocultas, ou a linha foi reaproveitada). O ID foi desconsiderado.', 'Nada a fazer: o sistema regrava o ID correto. Ao ordenar, selecione a aba inteira.'],
        'ID_REPETIDO'          => ['ID SISTEMA repetido', 'A linha foi copiada de outra e levou junto o ID SISTEMA. O ID foi desconsiderado nas duas.', 'Nada a fazer: o sistema regrava os IDs corretos.'],
        'ALUNO_NA_LIXEIRA'     => ['Aluno na lixeira', 'A ficha correspondente foi excluída no sistema; a linha foi ignorada.', 'Restaurar a ficha no sistema, se for o caso.'],
        'ERRO_LINHA'           => ['Linha não importada', 'Ocorreu um erro ao gravar esta linha; nada dela foi gravado.', 'Enviar a mensagem ao suporte do sistema.'],
        'ALUNO_EM_DUAS_TURMAS' => ['Aluno em duas turmas', 'O mesmo aluno aparece em duas turmas do mesmo ano letivo.', 'Deixar o aluno em uma só turma na planilha.'],
        'ALUNO_SEM_FICHA'      => ['Aluno sem ficha', 'O nome está na lista da turma, mas não há ficha na aba BD. Foi criada uma ficha provisória só com o nome.', 'Cadastrar o aluno na BD.'],
        'CABECALHO_DIVERGENTE' => ['Coluna diferente do esperado', 'Uma coluna da planilha não é conhecida do sistema ou mudou de nome; seu conteúdo não é importado.', 'Avisar o suporte se a coluna for necessária.'],
        'TITULO_INCOMPLETO'    => ['Título de turma incompleto', 'Faltam dados (dia, horário ou professor) no título do bloco da turma.', 'Completar o título na planilha de turmas.'],
        'TITULO_NAO_RECONHECIDO' => ['Título de turma não reconhecido', 'O título do bloco não segue o padrão das turmas.', 'Ajustar o título na planilha de turmas.'],
        'TURMA_EM_ABA_ERRADA'  => ['Turma em aba de outro ano', 'O bloco indica um ano diferente do da aba.', 'Mover o bloco para a aba correta.'],
        'ABA_SEM_TURMAS'       => ['Aba sem turmas', 'Nenhuma lista de turma foi encontrada na aba.', 'Conferir a aba.'],
        'NOME_ALTERADO'        => ['Nome alterado', 'O nome na planilha difere do que está no sistema para a mesma posição.', 'Conferir qual grafia é a correta.'],
        'IMAGEM_DIVERGENTE'    => ['Autorização de imagem divergente', 'A lista de turma e a ficha indicam respostas diferentes para o uso de imagem.', 'Conferir com o termo assinado.'],
        'CANDIDATO_NA_LIXEIRA' => ['Candidato na lixeira', 'O candidato foi excluído no sistema; a linha foi ignorada.', 'Restaurar no sistema, se for o caso.'],
        'ARQUIVO_SORTEIO'      => ['Observação sobre o arquivo', 'Algo no arquivo do sorteio fugiu do esperado.', 'Ler a descrição.'],
    ];

    /** @return array{0:string,1:string,2:string} */
    public static function describe(string $code): array
    {
        return self::CODES[$code] ?? [$code, '', ''];
    }
}
