# Levantamento das planilhas reais (30/11/2026)

Leitura estrutural das planilhas compartilhadas pelo Flávio, feita por agentes instruídos a **não** devolver dados
pessoais. Este documento não contém nome de aluno, responsável ou professor, nem os IDs dos arquivos: enquanto as
planilhas estiverem como "qualquer pessoa com o link", o ID equivale a uma chave de acesso e não pode ir para o repositório.

## 1. Menu Celef-2026

- 3 abas, todas de navegação (links + 22 imagens: fachada, logotipos, ícones). **Nenhum dado de aluno.**
- Aba visível `Menu 2026`: Turmas, Diario Alunos, Diario Professores (pasta do Drive), Desistentes, Total Alunos,
  Carômetro, Classroom, Declaração (documento), Funcionarios. Turmas, Desistentes e Total Alunos apontam para **a mesma
  planilha de dados de 2026**, em abas diferentes. Essa planilha ainda não foi lida.
- Abas ocultas `Diario Professores` e `Turmas`: menus antigos. O mesmo rótulo leva a arquivos diferentes em cada aba
  (3 planilhas de Desistentes, 3 de Diário de Alunos, 2 de Carômetro, 2 de Funcionários, 2 de Atestados, Justificativas
  e Laudos). `Diario Professores` tem 67 links, um arquivo de diário por turma, cópias do mesmo modelo.
- "Remanejamentos" não aparece em nenhum menu. Nenhum link traz dia, horário, professor ou código do Classroom.
- Rótulos de turma variam: `6°-A`, `7°A`; sempre com `°` (grau, U+00B0).

**Consequência:** o Menu não é sincronizado. O menu do sistema o substitui. As imagens (fachada e logotipo) podem servir
de fonte para a identidade visual, se o Flávio confirmar que são as oficiais.

## 2. TURMAS-2027

### 2.1 Abas (na ordem)

`REMANEJAMENTOS 2027`, `DESISTENTES 2027`, `1º ANO 2027` … `9º ANO 2027`, `TOTAIS`, `TOTAL ALUNOS` (oculta).
O `º` dos títulos é U+00BA.

### 2.2 Abas de ano: várias turmas empilhadas por aba

**Não existe uma aba por turma.** Cada aba de ano traz as turmas em blocos verticais (82 blocos no total).
A coluna A é vazia; a tabela ocupa B:F. Sendo `h` a linha do cabeçalho do bloco:

| Linha | B (mesclada B:D) | E | F |
|---|---|---|---|
| h-3 | `Prefeitura de São Caetano do Sul - Secretaria Municipal de Educação` | `SIM` | `NÃO` |
| h-2 | `CELEF - CENTRO DE ESTUDOS DE LÍNGUAS DO ENSINO FUNDAMENTAL` | `TRUE` | `FALSE` |
| h-1 | **título da turma** | `LEGENDA` | |
| h | `Nº` · `NOME` · `Observações` | `Imagem` | `Saida` |
| h+1 … | linhas de alunos e de vagas (em geral 20; alguns blocos 21 ou 22) | | |
| fim | C = `TOTAL DE ALUNOS MATRICULADOS NA TURMA`, D = `=COUNT(B…)` | | |

- **Título da turma:** `Nº ANO - <LETRA> - <Dia>-feira (<início> - <fim>) - <PROFESSOR>` ou `Nº ANO - <LETRA> - SALA FECHADA`
  (9 turmas fechadas). Horas em formatos variados (`8h`, `08h`, `8h00`, `17h30`); espaços e hifens irregulares em 3 títulos.
  O professor aparece só pelo primeiro nome.
- **Cabeçalho:** `Nº`, `NOME`, `Observações`, `Imagem`, `Saida`. Variações: `imagem` (minúsculo) e `Saída` (com acento) em
  blocos do 5º ano.
- **`Imagem` e `Saida` são caixas de seleção** (TRUE/FALSE), não texto. `Saida` marcada cresce com a série (quase nenhuma
  até o 5º; maioria no 8º e 9º), o que confirma a leitura "autorizado a sair sozinho".
- **`Observações` está vazia em todas as turmas.** A formatação condicional da planilha pinta a linha quando essa coluna
  contém `REMANEJADO` (cinza) ou `DESISTENTE` (vermelho-claro): é a marcação que a escola previu.
- **`Nº`** é a posição na lista (1..n, reinicia a cada turma). Há **382 linhas numeradas sem nome** (vagas) e nenhum nome
  sem número. Um bloco do 5º ano tem numeração repetida.
- Altura do bloco varia (20 a 22 vagas; 1 ou 2 linhas em branco entre blocos): as linhas não são fixas entre abas.
- Contagem na leitura: **829 alunos** em 1.211 linhas numeradas. O 1º ano só tem vagas (matrícula ainda não feita).

### 2.3 Chave do aluno

**Não existe nenhuma chave além do nome.** Sem R.A., e-mail, CPF, nascimento ou responsável. Os 829 nomes são distintos
entre si depois de normalizados (maiúsculas, acentos, espaços).

### 2.4 REMANEJAMENTOS 2027 e DESISTENTES 2027

Cabeçalho na **linha 2** (linha 1 é título mesclado), numeração 1..200 pronta e **nenhum registro**.

| Aba | Colunas |
|---|---|
| REMANEJAMENTOS 2027 | `Nº`, `NOME`, `TURMA ANTIGA`, `TURMA NOVA`, `DATA DE REMANEJAMENTO - RESPONSÁVEL PELA PERMUTA`, `DATA DA TROCA/ RESPONSÁVEL PELA TROCA DE PRONTUÁRIO DO ALUNO.` |
| DESISTENTES 2027 | `Nº`, `NOME DO ALUNO`, `TURMA DE MATRÍCULA`, `DATA DESISTÊNCIA - RESPONSÁVEL PELA DESISTÊNCIA`, `DATA DA RETIRADA DOS DOCUMENTOS DO PRONTUÁRIO - RESPONSÁVEL PELA RETIRADA` |

Data e responsável dividem a mesma célula. Dois cabeçalhos têm espaços sobrando nas pontas.

### 2.5 TOTAIS e TOTAL ALUNOS

- `TOTAIS`: fórmulas que apontam para o rodapé de cada bloco. Contam **linhas numeradas, não alunos** (uma turma com 15
  vagas e nenhum aluno aparece como 15). Cinco células e os três totais gerais estão em `#REF!`; seis turmas não aparecem.
- `TOTAL ALUNOS` (oculta): painel com referências deslocadas de ano; todos os totais em `#N/A`.

## 2A. CARÔMETRO (planilha onde fica a aba `BD`)

**Leitura incompleta.** O arquivo tem 328 MB (provavelmente fotos embutidas) e o Google recusa a exportação
("File too large for export"). Só foi possível ver a lista de abas, os intervalos e a linha 1 de cada aba, com os
cabeçalhos longos cortados em 4 caracteres. Nenhuma célula de dados foi lida.

### Abas

| Aba | Intervalo | Natureza |
|---|---|---|
| `Matrículas 2027` | A1:AV1 | respostas de formulário (só cabeçalho, 48 colunas) |
| `Rematrícula 2027` | A1:AV867 | respostas de formulário (até 866 respostas, 48 colunas) |
| `CAROMETRO` | A1:Q66 | layout |
| `BD` | A1:CE1160 | **83 colunas, até 1.159 linhas** |
| `Cópia de BD 05/10` | A1:CE1162 | cópia da BD |
| `Lista_Suspensa` | A1:G1160 | apoio a listas |
| `Comp_arq` | A1:BS1235 | 71 colunas, parece base anterior |
| `Crachá`, `Novo Crachá (3)`, `Novo Crachá (2)`, `Novo Crachá ` | pequenos | layouts de crachá |
| `Página6` | A1:A1269 | uma coluna |
| `origem` | A1:CE1332 | mesmas 83 posições da BD, rótulos um pouco diferentes |

### A `BD` não tem as colunas descritas no prompt

A lista do prompt (`Nº, NOME, E-MAIL, ENTRADA, SAÍDA, NASCIMENTO, R.A., … GRUPO, ESCOLA`) **não corresponde** à `BD`.
A `BD` é a consolidação dos formulários de matrícula e rematrícula, mais colunas de controle da escola. Pelo que se vê na linha 1:

- **Não existem:** `R.A.`, `ENTRADA`, `SAÍDA`, `NOME DA MÃE`, `REDES SOCIAIS`, `EDUCAÇÃO FÍSICA`, `ODONTOLOGIA`, `GRUPO`.
- **Existem (inferido pelos prefixos e pelos cabeçalhos completos dos formulários):** carimbo de data/hora; e-mail; nome do
  aluno; observações; ano; turma (duas colunas); motivo e data (situação); dia; horário; professor; data e cidade de
  nascimento; idade; RG, UF e CPF do aluno; escola da rede; **dois responsáveis** (nome, RG, CPF, dois telefones cada);
  endereço em duas colunas (`Rua, nº, Bairro` e complemento); telefone residencial; e-mail de contato;
  **questionário de saúde** (alergia a medicamento, alergia, deficiência, transtorno com laudo, nível de suporte em TEA,
  hipertensão, epilepsia, diabetes, asma, bronquite, tratamento médico); contato de emergência; **autorização de imagem**;
  **autorização para sair sozinho** (só maiores de 12 anos); **duas pessoas autorizadas a buscar o aluno**; responsável pelo
  preenchimento; pais separados e com quem mora; foto; APM; declaração; cor/raça; condições de saúde; impressão; data e hora.
- **Candidata a chave do aluno:** `CPF do aluno` (formato e preenchimento não verificados).
- Série e turma em colunas separadas (`Ano`, `Turma`), além de `Dia`, `Horário` e `Professor`: os mesmos elementos do
  título de bloco da TURMAS-2027.

Cabeçalhos completos dos formulários (lidos por inteiro): ver o relatório da leitura; em resumo, `Rematrícula 2027` não traz
nascimento, UF, cor, ano nem turma; `Matrículas 2027` não traz e-mail nem as perguntas `É …?`. A grafia muda entre os dois
(`Autoriza uso de imagem?` × `Autoriza uso de imagem`; um cabeçalho da rematrícula tem quebra de linha).

### Cabeçalho completo (recebido em 30/11/2026)

A linha 1 da `BD` foi enviada por inteiro: 83 colunas, sendo 77 com dado importável, `Idade` (calculada) e 5 sem título.
O mapeamento campo a campo está em `app/Import/BdLayout.php`. Pontos que o cabeçalho esclareceu:

- Situação: `Turma anterior`, `Motivo Transferência`, `Data Transferência` (remanejamento/transferência) e, mais à
  direita, `Data` + `Motivo Desistência`.
- Rematrícula: `Rematrícula`, `Rematricula 2026`, `Rematriculado`, `Data Rematrícula`, `Hora Rematrícula`.
- Controle da secretaria: `APM`, `Declaração de Escolaridade`, `Condição da Declaração`, `Impressão`, `Possuí foto`.
- A coluna chamada `Ano Letivo` guarda o **ano escolar** (1 a 9), ao lado de `Turma` (letra). O ano letivo de fato
  (2026 ou 2027) não está na planilha: é informado na hora de importar.

### Pendente

Formatos reais dos valores (datas, telefones, sim/não) e preenchimento do CPF: aparecem no relatório da primeira
simulação feita no servidor.

## 2B. Arquivo da SEEDUC: resultado do sorteio (PDF)

A Secretaria **não mantém uma planilha Google**: ela envia ao CELEF um PDF, "Classificados no sorteio – publicação 2027"
(35 páginas), gerado a partir de uma planilha.

- 18 seções: 1º ao 9º ano × período (`MANHÃ` e `VESPERTINO` do 1º ao 5º; `MANHÃ` e `TARDE` do 6º ao 9º). Idioma no
  cabeçalho da página: `Inglês`.
- Colunas: `CLASSIFICAÇÃO` (1..n por seção), `INSCRIÇÃO` (número único no arquivo inteiro, de 1 a 1.309), `NOME` (em maiúsculas).
- Duas faixas por seção, indicadas por um rótulo lateral e pela cor: `CLASSIFICADOS PELO SORTEIO` (destacados em amarelo)
  e `CADASTRO RESERVA`.
- **1.278 candidatos**: 355 classificados (amarelo) e 923 de reserva; inscrições e nomes todos distintos.
  **Sem R.A., CPF, nascimento ou responsável.**
- 252 linhas da reserva vêm **sem número de classificação** (só inscrição e nome), em 10 das 18 seções. A tela de
  conferência mostra quantas são e deixa escolher se entram como reserva.

**Consequência:** a "fonte da Secretaria" não é sincronização contínua de planilha. É uma **importação anual** de uma lista
de candidatos (classificados e reserva), cuja única chave é o número de inscrição.

## 3. O que muda no projeto

| Premissa do prompt/modelagem | Realidade | Ajuste |
|---|---|---|
| Uma aba por turma (`1A` … `9I`) | Na TURMAS-2027, uma aba por **ano**, com as turmas em blocos | O leitor de abas precisa de um modo "blocos": localizar cada cabeçalho `Nº/NOME`, ler o título acima dele e tratar cada bloco como uma turma |
| Casar linhas por R.A. ou e-mail, nunca só pelo nome | A TURMAS-2027 só tem o nome | Vinculação assistida: o sistema propõe o par por nome normalizado, um administrador confirma, e a partir daí a chave é a coluna oculta `ID SISTEMA` gravada na linha |
| `Imagem`/`Saída` como "sim/não" em texto | Caixas de seleção TRUE/FALSE | Transformação `BOOL` no mapeamento; escrever booleano, não texto |
| Dia, horário e professor em colunas | Estão no **título do bloco** | Analisador do título para preencher `classes.weekday`, `starts_at`, `ends_at` e o professor (pelo primeiro nome, a confirmar com o cadastro de usuários) |
| Marcar aluno excluído/remanejado na planilha | A planilha já prevê `REMANEJADO`/`DESISTENTE` em `Observações` | O sistema escreve exatamente essas palavras; a formatação condicional existente faz o resto |
| Abas REMANEJAMENTOS/DESISTENTES com data e responsável em colunas separadas | Uma célula `DATA - RESPONSÁVEL`; cabeçalho na linha 2 | `header_row = 2`; o sistema escreve `dd/mm/aaaa - e-mail do usuário logado` |
| TOTAIS mantidos pela planilha | Fórmulas quebradas, contando vagas | O painel de indicadores do sistema passa a ser a contagem oficial; opcionalmente o sistema grava os totais corretos |

## 4. Pendências de informação

1. A planilha de **dados de 2026** (para onde apontam "Turmas", "Desistentes" e "Total Alunos" do menu visível) ainda não
   foi lida. Pode ser nela que estão as colunas do prompt (`R.A.`, `ENTRADA`, as duas `SAÍDA`, `GRUPO`), que não existem na `BD`.
1A. Resolvido em parte: o cabeçalho completo da `BD` foi recebido (seção 2A). Faltam exemplos de formato dos valores, que virão da simulação.
2. Resolvido: a Secretaria envia um PDF com o resultado do sorteio (seção 2B).
3. Confirmar se fachada e logotipo do Menu são as imagens oficiais.
4. O que são as 252 linhas do sorteio sem número de classificação (reserva fora da ordem? inscrições fora do prazo?).
5. A que ano letivo (2026 ou 2027) se referem as turmas hoje registradas na `BD`.
