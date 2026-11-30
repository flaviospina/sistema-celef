# Fase 5A — Importações: sorteio da SEEDUC, aba BD e listas de turmas

Entregue em 30/11/2026. Testada com planilhas e PDF **fictícios** (emulador `tools/mock_google.php`) e com o usuário MySQL
restrito. O leitor de PDF também foi validado contra o arquivo real de 2027 (só contagens; o arquivo não está no repositório).

## Por que esta fase mudou

O levantamento das planilhas reais (`docs/levantamento-planilhas.md`) mostrou três coisas diferentes do plano inicial:

1. A Secretaria não mantém planilha: envia **um PDF por ano** com o resultado do sorteio.
2. A ficha do aluno fica na aba **`BD`** da planilha CARÔMETRO (83 colunas), digitada pela secretaria a partir da ficha em papel.
3. A planilha de turmas tem **uma aba por ano**, com as turmas em blocos, e só o **nome** do aluno.

Por isso a Fase 5 foi dividida: **5A** traz os dados para dentro do sistema (esta entrega); **5B** mantém as planilhas
atualizadas a partir do sistema.

## Verificações

| Roteiro | Resultado |
|---|---|
| `tools/test_phase5a.php` | 83 verificações |
| `tools/test_phase5a_browser.js` (Chromium real) | 7 verificações |
| Regressão `test_sql.sh` / `test_phase2.php` / `test_phase3.php` / `test_phase4.php` | 65 / 42 / 56 / 56 |
| Migração `002_fase5a.sql` sobre um banco da Fase 4 (aplicada 2×) | mesmas colunas de uma instalação nova |
| PDF real de 2027 | 18 seções, 1.278 candidatos (355 classificados, 923 reserva), 0,1 s, 8 MB de memória |

| Área | Verificado |
|---|---|
| Sorteio | arquivo que não é PDF recusado pelo conteúdo; conferência antes de gravar; leitura pendente cifrada no disco; inscrição repetida e saltos de numeração avisados; reimportação não duplica e preserva a situação do candidato; texto colado como alternativa |
| Candidatos | filtros, busca sem acento, alteração de situação com histórico, retorno só para dentro do sistema |
| BD — simulação | nada gravado; relatório com CPF duplicado, CPF inválido, data impossível, sem chave, sem turma, e-mail inválido, resposta fora do padrão; nenhum dado sensível no relatório |
| BD — gravação | campos sensíveis cifrados e decifráveis; índice cego do CPF; dois responsáveis; saúde em JSON cifrado; termo de imagem; turma criada com dia/horário/professor; desistente; repetição idempotente; atualização só da linha alterada; importação em partes com retomada |
| Turmas | blocos, "SALA FECHADA", vagas numeradas sem nome, título não reconhecido, aluna em duas turmas, conflito BD × lista, homônimo não vinculado, ficha provisória, estado por linha gravado |
| Vínculos | provisória não confirmável; BD completa a provisória; confirmação com data e autor |
| Permissões e auditoria | professor sem acesso; secretaria vê e atualiza candidatos mas não importa; POST sem sessão barrado; auditoria sem dado sensível; cadeia de hash íntegra |
| Navegador real | upload multipart com CSRF; diálogo de confirmação; continuação automática; nenhuma violação de CSP |

## Decisões

- **Leitor de PDF próprio, sem biblioteca.** O arquivo da SEEDUC é um PDF 1.4 gerado pelo Excel (texto WinAnsi, streams
  FlateDecode). O leitor extrai texto com posição e os retângulos preenchidos; a linha é "classificada" quando está sobre
  um retângulo amarelo. PDF digitalizado, protegido ou com fontes compostas gera mensagem clara e a alternativa de colar o texto.
- **Leitura pela ordem dos itens, não pela posição das colunas.** Os números são centralizados e os nomes alinhados à
  esquerda; a posição horizontal engana. Cada linha é: rótulo lateral opcional, um ou dois números, nome.
- **Chave do candidato = ano letivo + número de inscrição.** É o único identificador que o arquivo traz.
- **Chave do aluno = CPF válido** (índice cego HMAC). CPF inválido é guardado cifrado, sem índice, para não colidir com
  o de outro aluno. Depois vêm e-mail do aluno e, por último, nome único com nascimento compatível.
- **Simular antes de gravar.** A simulação percorre o mesmo código da gravação com a escrita desligada.
- **Uma transação por aluno.** Um erro numa linha vira um item do relatório e não derruba as demais.
- **Importação em partes.** Hospedagem compartilhada limita o tempo por requisição: o importador para antes do limite,
  guarda o ponto em `sync_runs.cursor_json` e a tela reenvia sozinha.
- **Importação nunca apaga.** Campo vazio na planilha não limpa um atributo de turma já preenchido; aluno na lixeira não
  é ressuscitado; a planilha não é alterada.
- **Vínculo por nome só fica pendente quando a matrícula nasce da lista de turmas.** Se a BD (por CPF) já matriculou o
  aluno naquela turma, a lista apenas confirma e acrescenta o número de chamada.
- **Saúde em um único JSON cifrado** (`student_health.answers_enc`): nenhuma resposta fica em coluna legível, nem a
  informação de que existe laudo.
- **Origem `CARGA_INICIAL_PLANILHA`** nos registros criados pela BD e pelo sorteio, e `PLANILHA:<nome>` nos criados pela
  lista de turmas, para distinguir na auditoria o que veio de carga do que foi digitado no sistema.

## Perguntas em aberto para a escola

1. As 252 linhas do PDF de 2027 **sem número de classificação** fazem parte do cadastro reserva?
2. As turmas que estão hoje na `BD` são do ano letivo **2026 ou 2027**? (A coluna `Ano Letivo` da BD guarda o ano escolar.)
