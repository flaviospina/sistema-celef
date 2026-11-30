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
   foi lida. É nela que devem estar R.A., CPF, RG, responsáveis e as duas colunas "SAÍDA".
2. A planilha da **Secretaria de Educação** ainda não foi lida.
3. Confirmar se fachada e logotipo do Menu são as imagens oficiais.
