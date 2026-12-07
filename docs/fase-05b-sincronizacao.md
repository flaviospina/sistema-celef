# Fase 5B — Sincronização contínua com a aba BD

Entregue em 07/12/2026 (versão 0.6.0). Testada com planilha **fictícia** (emulador `tools/mock_google.php`) e com o
usuário MySQL restrito (SELECT, INSERT, UPDATE, EXECUTE). Nenhum dado real de aluno foi usado.

## Escopo

| Pedido no projeto | Situação |
|---|---|
| Entrada por cron a cada 5 min e botão "Sincronizar agora" | entregue (`cron/sync_sheets.php`, Admin → Sincronização) |
| Hash por linha; aplicar só as diferenças; origem `PLANILHA` | entregue |
| Aluno que sumiu não é apagado: "Aguardando confirmação" | entregue |
| Diferença que não veio do sistema = `ALTERACAO_EXTERNA_PLANILHA`, com linha, coluna, valor anterior e novo | entregue (valores mascarados) |
| Autoria via Drive; se for a celef@, registrar que não pode ser identificada | entregue |
| Alerta aos administradores | evento de segurança sempre; e-mail em mudança em massa; e-mail a cada alteração é opção (desligada) |
| Colunas ocultas `ID SISTEMA`, `ÚLTIMA ALTERAÇÃO`, `ALTERADO POR` | entregue (criadas, ocultas e protegidas pelo botão) |
| Fila `sheet_outbox`, `batchUpdate`, retentativa exponencial | entregue; **quem alimenta a fila é a Fase 6** (edição de fichas) |
| Conflito: nada sobrescrito; admin escolhe | entregue |
| Auditoria `SYNC_IN`, `SYNC_OUT`, `SYNC_CONFLITO` | entregue |
| Escrita na planilha TURMAS (remanejado, desistente, abas REMANEJAMENTOS/DESISTENTES) | **Fase 7**, junto com os módulos que geram esses eventos |
| Remover "qualquer pessoa com o link" das planilhas | ação da escola no Google Drive; o sistema confere o dono e a permissão de edição no teste de conexão |

## Verificações

| Roteiro | Resultado |
|---|---|
| `tools/test_phase5b.php` | 94 verificações |
| `tools/test_phase5b_browser.js` (Chromium real) | 12 verificações |
| Regressão `test_sql.sh` / `test_phase2.php` / `test_phase3.php` / `test_phase4.php` / `test_phase5a.php` / `test_phase5a_browser.js` | 65 / 42 / 56 / 56 / 109 / 7 |
| Migração `003_fase5b.sql` sobre um banco da 0.5.3 (aplicada 2×) + `triggers.sql` | mesmas colunas e mesmos triggers de uma instalação nova |

| Área | Verificado |
|---|---|
| Referência | importação em modo Gravar cria o retrato cifrado de cada linha; linha repetida fica fora do acompanhamento; linha sem ano e turma entra como desistente |
| Leitura | ciclo sem mudança não gera registro; 4 colunas alteradas geram 4 registros com valores mascarados e autoria; ficha atualizada com origem `PLANILHA:`; a mesma alteração não é registrada duas vezes |
| Autoria | editor identificado; edição pela conta compartilhada marcada como não identificável |
| Linhas | linha nova cria aluno; troca de posição não é alteração; linha apagada → aguardando confirmação; lixeira exige motivo; "manter" tira da lista; linha que volta é reconhecida; quem está na lixeira não é restaurado |
| Mudança em massa | 30 linhas alteradas ou 15 apagadas: nada aplicado, leitura suspensa, um alerta (sem repetição); importação manual retoma |
| Colunas de controle | grade ampliada, cabeçalhos criados, colunas ocultas, proteção só para a conta técnica; repetir não duplica; criar as colunas não conta como alteração |
| ID SISTEMA | gravado em cada linha acompanhada; nome corrigido mantém a mesma ficha; linha copiada (ID repetido) cria aluno novo e corrige o ID; ID com dados de outra pessoa é recusado |
| Fila de saída | conteúdo cifrado; itens do mesmo aluno se juntam; sem permissão de edição → nova tentativa agendada; valor com `=` vai com apóstrofo; a própria escrita não vira alteração externa |
| Conflitos | detectado sem sobrescrever; a outra coluna do mesmo aluno é escrita; valores cifrados e mascarados na tela; ver valores completos é auditado (`VER_SENSIVEL`); "vale o sistema" e "vale a planilha"; mesmo valor dos dois lados não é conflito; cancelar item da fila |
| Operação | aba renomeada é reconhecida; leitura ao abrir a tela quando o cron está parado; aviso de cron parado; relatório e CSV por execução |
| Segurança | professor sem acesso; sem login e sem CSRF recusados; cadeia de hash da auditoria íntegra; varredura sem telefone, endereço, CPF, saúde ou nome completo em auditoria, eventos, fila da planilha de logs, relatórios e cron; nenhuma gravação classificada como "fora da aplicação" |
| Navegador real | diálogos de confirmação; caixa obrigatória para ligar a escrita; tela de celular sem rolagem lateral; nenhuma violação de CSP |

## Decisões

- **A referência nasce da importação manual.** O ciclo automático só roda em aba que já teve uma importação em modo
  Gravar. Assim a primeira carga é sempre conferida por uma pessoa (Simular → Gravar) e o cron nunca "descobre" uma
  planilha sozinho.
- **Retrato cifrado por linha** (`sheet_sync_state.row_snapshot_enc`). Só o hash não diz *qual* coluna mudou nem
  permite detectar conflito. O retrato guarda os valores limpos, cifrados com a mesma chave dos campos sensíveis.
- **Linhas casadas pela impressão digital, não pela posição.** Ordenar a planilha ou inserir uma linha no meio não
  gera centenas de "alterações"; só é reavaliada a linha cujo conteúdo mudou.
- **Uma leitura da aba inteira por ciclo.** A aba tem cerca de 1.200 linhas; uma chamada custa menos que controlar
  revisões, e o Drive não informa quais células mudaram. Se o conteúdo é idêntico ao da última leitura, o ciclo
  termina sem tocar no banco além de anotar a hora.
- **Andamento por aba em tabela sem histórico** (`sheet_tab_sync`). Esses campos mudam a cada 5 minutos; nas tabelas
  versionadas isso geraria uma linha de histórico por ciclo.
- **Trava de mudança em massa.** Uma planilha colada por cima, uma aba errada ou uma leitura truncada pareceriam
  centenas de alterações e de alunos removidos. Acima do limite, o sistema para e pede uma pessoa.
- **Sumiu ≠ excluído.** A remoção de linha nunca vira exclusão automática; a decisão é de um administrador, com motivo.
- **Escrita em dois tempos e desligada por padrão.** `write_enabled` (cadastro da planilha) diz se o sistema *pode*
  escrever; `out_enabled` (Sincronização) diz se *deve* escrever dados. Ligar exige as colunas de controle e a
  confirmação de que só a conta técnica edita a planilha.
- **Escrita por posição, com conferência antes e depois.** A API de valores endereça por linha e coluna. O ciclo relê
  a aba imediatamente antes de escrever (se algo mudou, adia) e depois (se o que escreveu não está onde deveria,
  alerta e tenta de novo). O risco residual existe enquanto houver pessoas editando a planilha ao mesmo tempo.
- **Conflito por campo, não por linha.** O campo em conflito vai para um item próprio da fila; os demais campos do
  mesmo aluno seguem. Enquanto há escrita pendente de um campo, a leitura da planilha não desfaz o valor do sistema.
- **`ID SISTEMA` é uma dica, não uma ordem.** Ele mantém a identidade quando nome ou CPF são corrigidos, mas é
  recusado se a linha tiver outro CPF válido, ou nome e nascimento que não batem (planilha ordenada sem levar as
  colunas ocultas, linha copiada).
- **Alerta por e-mail a cada alteração externa desligado por padrão.** No uso real a secretaria edita a planilha
  todos os dias; um e-mail por ciclo seria ignorado em uma semana. O registro (tela, auditoria, evento de segurança,
  planilha de logs) é sempre feito.
- **Regra dos desistentes** (informada pela escola em 07/12/2026): linha da BD sem Ano e sem Turma é desistente.

## Limites conhecidos

- A autoria é a do **último editor do arquivo** no momento da leitura, não de cada célula. Para saber quem alterou
  uma célula específica, o histórico de versões da própria planilha continua sendo a fonte.
- Entre duas leituras, só o estado final é visto: quem alterou e desfez no intervalo não deixa registro no sistema.
- Linhas que nunca viraram ficha (repetidas, com erro) não entram na detecção de remoção.
- As listas de turma (planilha TURMAS) continuam por importação manual até a Fase 7.

## Perguntas em aberto para a escola

1. As 252 linhas do PDF de 2027 **sem número de classificação** fazem parte do cadastro reserva?
2. As turmas que estão hoje na `BD` são do ano letivo **2026 ou 2027**?
3. Quando a escrita for ligada: a planilha CARÔMETRO pode ficar com edição **somente** para a conta técnica (demais
   pessoas como leitoras, editando pelo sistema a partir da Fase 6)? É a condição do projeto para a escrita ser segura.
