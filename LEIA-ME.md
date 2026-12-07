# Sistema de Gestão Escolar CELEF — LEIA-ME

Sistema web do **CELEF – Centro de Estudos de Línguas do Ensino Fundamental** (SME São Caetano do Sul): única
porta de entrada para alunos, turmas, diários, remanejamentos e desistências, com login individual Google
(@scseduca.com.br), auditoria imutável e sincronização com as planilhas Google da escola.

> Este LEIA-ME cresce a cada fase. **Fase 1 (banco de dados)** está descrita abaixo. As seções de código PHP,
> login Google, conta técnica, planilhas e cron serão acrescentadas nas fases seguintes.

---

## 1. Requisitos (HostGator plano Turbo)

| Item | Valor |
|---|---|
| PHP | 8.2 (cPanel → MultiPHP Manager), extensões `pdo_mysql`, `openssl`, `curl`, `sodium`, `mbstring`, `fileinfo`, `gd` |
| Banco | MySQL 8.0.16+ **ou** MariaDB 10.6+ (o padrão da HostGator atende; verificar em phpMyAdmin → "Servidor de banco de dados") |
| SSL | AutoSSL ativo no domínio do CELEF |
| Domínio | domínio próprio do CELEF (addon domain), **não** `public_html` |

---

## 2. Fase 1 — Banco de dados

### 2.1 Arquivos

| Arquivo | Para quê | Como usar |
|---|---|---|
| `sql/schema.sql` | 49 tabelas + 23 tabelas `*_history` | importar no phpMyAdmin (1º) |
| `sql/triggers.sql` | 150 triggers: cadeia de hash, imutabilidade, versionamento, validação de exclusão lógica | importar no phpMyAdmin (2º) |
| `sql/seed.sql` | perfis, permissões, configurações, padrões bloqueados, anos letivos, modelos, Super Admin | importar no phpMyAdmin (3º) |
| `sql/grants.sql` | **não importar**: roteiro dos usuários MySQL no cPanel + consultas de conferência | ler e seguir |

Os três arquivos importáveis são **idempotentes**: importar de novo não duplica nem apaga nada.

### 2.2 Passo a passo no cPanel

1. **MySQL® Databases → Criar novo banco:** `celef` (vira `<prefixo>_celef`).
2. **Adicionar novo usuário** duas vezes, com senhas geradas pelo botão do cPanel:
   - `celef_app` → senha vai para o `.env` (Fase 2).
   - `celef_inst` → senha fica só com você (gerenciador de senhas).
3. **Adicionar usuário ao banco:**
   - `celef_app` → marcar **somente** `SELECT`, `INSERT`, `UPDATE`, `EXECUTE`.
   - `celef_inst` → **Todos os privilégios**.
4. **Remote MySQL®:** não liberar nenhum host.
5. **phpMyAdmin → banco `<prefixo>_celef` → Importar**, nesta ordem: `schema.sql`, `triggers.sql`, `seed.sql`.
   Ao final do `seed.sql` aparece uma linha de conferência (6 perfis, 55 permissões, 1 usuário, hash de gênese).
6. **Conferir** com as consultas da seção C de `sql/grants.sql`. A consulta C6 **deve falhar** com a
   mensagem do trigger: é a prova de que a auditoria está protegida.

### 2.3 O que o banco já garante sozinho (antes de existir código PHP)

- **Nada é apagado:** `DELETE` falha em toda tabela de negócio e de histórico, para qualquer usuário.
- **Exclusão lógica exige motivo** (≥ 10 caracteres) e responsável.
- **Cada alteração gera uma versão anterior** em `*_history`, com quem, quando e origem.
- **Alteração fora da aplicação** (ex.: phpMyAdmin sem o contexto `@app_origin`) é aceita, mas marcada
  `FORA_DA_APLICACAO` e registrada em `security_events` para alerta.
- **Auditoria encadeada por hash** calculado pelo próprio banco; `UPDATE`/`DELETE` em `audit_log` falham.
- **Um aluno ativo por ano letivo**, **nº único por turma**, **uma conta técnica ativa**, **último Super Admin
  não pode ser removido**, **e-mail só @scseduca.com.br** — tudo por índice, `CHECK` ou trigger.

### 2.4 Versão do banco na HostGator

Em phpMyAdmin, no painel direito, veja "Versão do servidor". Aceitos: MySQL ≥ 8.0.16 ou MariaDB ≥ 10.6.
Se for MySQL 5.7 ou MariaDB < 10.2, as cláusulas `CHECK` são ignoradas silenciosamente (a app valida de
qualquer forma), mas peça à HostGator a migração do banco para a versão atual antes de ir para produção.

---

## 3. Fase 2 — Núcleo de segurança (código PHP)

### 3.1 O que foi entregue

| Pasta/arquivo | Conteúdo |
|---|---|
| `public/index.php`, `public/.htaccess` | front controller (constante `APP_ROOT`), HTTPS forçado, cabeçalhos, bloqueio de arquivos sensíveis |
| `public/assets/` | Bootstrap 5.3.3 local (`vendor/`), `css/app.css` (paleta provisória em variáveis CSS), `js/app.js`, pasta `img/marca/` com os nomes esperados |
| `app/config.php` | leitura do `.env` sem biblioteca (`App\Config`) |
| `app/bootstrap.php` | autoload, fuso, tratamento de erros, verificação de extensões |
| `app/Database.php` | PDO (prepared statements nativos, uma instrução por execução), **`@app_user_id`/`@app_origin` em toda conexão**, `updateVersioned` (lock otimista), `GET_LOCK` |
| `app/Settings.php` | leitura/gravação da tabela `settings` |
| `app/Security/Crypto.php` | XChaCha20-Poly1305 por campo com versão de chave e contexto autenticado; blind index HMAC; cifragem de arquivos em blocos |
| `app/Security/AuditLog.php` | gravação encadeada (`GET_LOCK('celef_audit')`), diff mascarado em JSON canônico, fila para a planilha de logs, `verifyChain`, sonda dos triggers, âncora diária |
| `app/Security/SecurityEvents.php` | eventos de segurança + fila `alert_outbox` com destinatários (admins ativos + `SUPER_ADMIN_EMAILS`) |
| `app/Security/Csrf.php`, `Headers.php`, `RateLimiter.php`, `SecureSession.php`, `Validator.php`, `Masker.php`, `Logger.php`, `RequestContext.php` | CSRF + verificação de Origin; CSP com nonce e demais cabeçalhos; limite por chave na tabela `rate_limits`; sessão `__Host-` Strict com expirações; validação (CPF etc.); mascaramento; log JSON diário; IP/UA/request_id |
| `app/Http/*` | Request, Response (`{ok,data,mensagem}`), Router, Kernel, View (escape + nonce), Controller base |
| `app/controllers/SystemController.php` | `/` (página provisória), `/status`, `/instalacao`, `/privacidade` |
| `cron/_bootstrap.php`, `cron/verify_audit.php`, `app/Cron/JobRunner.php` | scripts de cron (recusam web), lock anti-sobreposição, registro em `cron_runs` |
| `.env.example` | todas as variáveis, comentadas |

### 3.2 Publicar no HostGator (passo a passo)

1. **Document root do domínio.** cPanel → Domínios → (domínio do CELEF) → *Document Root* =
   `/home/<usuario>/<dominio-do-celef>/public`. Se o cPanel não permitir alterar, use o **plano B**: deixe o document
   root na pasta do domínio, coloque nela só o conteúdo de `public/`, mova `app/ sql/ cron/ storage/ .env` para
   `/home/<usuario>/<dominio-do-celef>_privado/` e, em `index.php`, troque a linha
   `define('APP_ROOT', dirname(__DIR__));` por `define('APP_ROOT', '/home/<usuario>/<dominio-do-celef>_privado');`.
2. **Upload.** Gerenciador de Arquivos → enviar o `.zip` do projeto para `/home/<usuario>/<dominio-do-celef>/` → Extrair.
   Conferir que existem `public/`, `app/`, `sql/`, `cron/`, `storage/`, `.env.example`.
3. **Permissões.** `storage/` e subpastas (`logs`, `uploads`, `sessions`, `cache`, `tmp`): 750. Depois de criar o
   `.env`: 600 (botão direito → Alterar permissões).
4. **MultiPHP Manager:** PHP 8.2 para o domínio. **MultiPHP INI Editor** (modo editor, para o domínio):
   `display_errors=Off`, `expose_php=Off`, `session.cookie_secure=1`, `session.use_strict_mode=1`,
   `allow_url_include=Off`, `allow_url_fopen=Off`, `memory_limit=256M`, `upload_max_filesize=10M`, `post_max_size=12M`.
5. **`.env`.** Copiar `.env.example` → `.env` (mesma pasta) e preencher `BASE_URL`, `DB_*` (usuário **celef_app**),
   `SUPER_ADMIN_EMAILS`. Deixe `APP_KEY_V1` e `BLIND_INDEX_KEY` vazios por enquanto.
6. **Chaves.** Abrir `https://<dominio>/instalacao`: a página gera `APP_KEY_V1`, `BLIND_INDEX_KEY` e `STATUS_TOKEN`.
   Copiar as linhas para o `.env`, salvar, **guardar uma cópia das chaves fora do servidor** (sem elas os dados cifrados
   e os backups são irrecuperáveis). Recarregar `/instalacao`: deve responder "Não encontrado".
7. **Conferir.** `https://<dominio>/status?token=<STATUS_TOKEN>` deve mostrar tudo **OK**, inclusive
   "Triggers de proteção (sonda funcional)" e "Privilégios do usuário da app: mínimos". Sem o token, `/status`
   responde só OK/erro.
8. **Cron.** cPanel → Cron Jobs → uma vez por dia (ex.: `20 0 * * *`):
   ```
   /usr/local/bin/php /home/<usuario>/<dominio-do-celef>/cron/verify_audit.php >> /home/<usuario>/<dominio-do-celef>/storage/logs/cron.log 2>&1
   ```
   Confirme o caminho do PHP 8.2 em cPanel → MultiPHP Manager (geralmente `/usr/local/bin/php` ou `/opt/cpanel/ea-php82/root/usr/bin/php`).
   Os demais crons (sincronização, planilha de logs, alertas, backup) entram nas fases 4, 5 e 10.

### 3.3 Decisões que valem registro

- **Fail-closed:** sem banco ou sem auditoria, a requisição falha (500/erro genérico) em vez de seguir sem registro.
  POST sem token CSRF → 419. Token válido mas `Origin`/`Referer` de outro site → negado.
- **Sonda funcional dos triggers.** O usuário da app não enxerga `information_schema.triggers` (exige privilégio
  TRIGGER). Por isso `/status` e o cron testam o comportamento: tentam um UPDATE em `audit_log` (deve falhar com
  45000), um INSERT (deve sair com hash encadeado) e um UPDATE neutro em `users`/`students` (deve versionar), tudo
  dentro de uma transação desfeita em seguida.
- **Sessões em `storage/sessions`**, não no `/tmp` compartilhado da hospedagem.
- **IP = `REMOTE_ADDR`** apenas: na HostGator não há proxy confiável; `X-Forwarded-For` é forjável.
- **Contexto autenticado na cifra:** o campo é cifrado com o nome `tabela.coluna` como dado adicional. Um blob
  copiado de `students.cpf` para `students.rg` não decifra.
- **E-mails de alerta** são enfileirados em `alert_outbox` desde já; o envio (SMTP da conta do domínio) chega na Fase 10.

---

## 4. Fase 3 — Login Google, perfis e área administrativa

### 4.1 O que foi entregue

| Arquivo | Conteúdo |
|---|---|
| `app/Auth/GoogleOidc.php` | OpenID Connect sem bibliotecas: discovery, PKCE (S256), troca do código via cURL, validação do ID Token (assinatura RS256 via JWKS com `openssl_verify`, `iss`, `aud`, `azp`, `exp`, `iat`, `nonce`, `hd`, `email_verified`) |
| `app/Auth/Auth.php` | fluxo de login/reautenticação, allowlist (`users`), contas genéricas bloqueadas, vínculo da sessão em `user_sessions` (IP, navegador, expiração absoluta, revogação), logout, "encerrar outras sessões" |
| `app/Auth/Rbac.php` | permissões por perfil e **escopo de turmas aplicado no SQL** (`classScopeSql`); padrão = negar |
| `app/controllers/AuthController.php`, `HomeController.php` | telas de login, reautenticação, aceite do aviso de privacidade, minhas sessões, menu por perfil |
| `app/controllers/Admin/*` | Painel, Usuários, Administradores, Perfis e permissões, Configurações (+ padrões bloqueados), Segurança (eventos, sessões de todos, logins negados, fila de alertas), Auditoria (busca + verificação da cadeia) |
| `app/models/UserService.php` | regras de proteção (último Super Admin, `SUPER_ADMIN_EMAILS`, autoedição), vínculos de turma sem exclusão |
| `tools/mock_google.php`, `tools/test_phase3.php` | emulador do Google e roteiro ponta a ponta (55 verificações) — só para desenvolvimento |

### 4.2 Criar o app OAuth no Google Cloud (uma vez, logado como administrador do Workspace)

1. Acesse `console.cloud.google.com`, crie um projeto (ex.: **Sistema CELEF**) na organização **scseduca.com.br**.
2. **APIs e serviços → Tela de permissão OAuth**: tipo **Interno** (só contas do Workspace), nome "Sistema CELEF",
   e-mail de suporte da direção. Escopos: `openid`, `email`, `profile` (não há mais nada a pedir para o login).
3. **Credenciais → Criar credenciais → ID do cliente OAuth**: tipo **Aplicativo da Web**, nome "Sistema CELEF – login".
   Em **URIs de redirecionamento autorizados** informe exatamente (o final `.css` é proposital, ver 4.2.1):
   ```
   https://<dominio-do-celef>/auth/google/retorno.css
   ```
   (na instalação de teste em subpasta: `https://itthrive.com.br/celef/public/auth/google/retorno.css`).
4. Copie **ID do cliente** e **Chave secreta do cliente** para o `.env`:
   ```
   GOOGLE_CLIENT_ID=xxxxxxxx.apps.googleusercontent.com
   GOOGLE_CLIENT_SECRET=GOCSPX-...
   GOOGLE_HOSTED_DOMAIN=scseduca.com.br
   ```
5. Recomendado ao administrador do Workspace: **verificação em duas etapas obrigatória** para os usuários do sistema
   (Admin Console → Segurança → Autenticação → Verificação em duas etapas → Aplicar). O sistema registra o claim `amr`
   quando o Google o envia.

### 4.2.1 ModSecurity da HostGator e o retorno do Google

O firewall do servidor recusa (406, "generated by Mod_Security") qualquer pedido com parâmetro cujo valor seja uma URL,
e o Google acrescenta `iss=https://accounts.google.com` ao retorno do login. O painel da HostGator não oferece o controle
do ModSecurity por domínio. Medições feitas no servidor mostraram que o firewall **libera pela extensão do endereço**
(`.css`, `.png`, `.svg`, `.ico`, `.gif`, `.jpg`) e barra todo o resto (`.html`, `.js`, `.txt`, rotas sem extensão).
O Google também ignora `response_mode=fragment` no fluxo de código. Solução adotada, sem depender do suporte:

1. o `redirect_uri` é `…/auth/google/retorno.css`. **Não existe arquivo com esse nome**: o pedido cai no front
   controller (`Kernel::googleReturnPage`), que responde uma página HTML mínima, sem iniciar sessão nem tocar no banco;
2. o script dessa página encaminha apenas `code`, `state` e `error` para a rota `/auth/google/callback`, onde ocorre
   toda a validação (state, PKCE, assinatura do ID Token, allowlist);
3. como essa segunda navegação parte do próprio site, o cookie de sessão `SameSite=Strict` é enviado. Na primeira ele
   não viria, e por isso a página-ponte não pode criar sessão (sobrescreveria o cookie do usuário).

Se o 406 reaparecer, a hospedagem mudou a regra: peça ao suporte a exceção do ModSecurity para `/auth/google/` e,
enquanto isso, troque a extensão em `GoogleOidc::RETURN_PATH` por outra da lista liberada e atualize o URI no Google.

### 4.3 Primeiro acesso

1. Abra `https://<dominio>/login` → **Entrar com Google** → escolha a conta `flaviospina@scseduca.com.br`
   (já cadastrada pelo `seed.sql`). Qualquer outra conta recebe "Acesso negado" até ser cadastrada.
2. Registre a ciência do aviso de privacidade.
3. **Admin → Usuários → Novo usuário** para cada funcionário (nome, e-mail @scseduca, perfil, turmas se professor).
4. **Admin → Configurações**: revise os tempos de sessão e os padrões de contas bloqueadas.

### 4.4 Comportamentos de segurança que valem saber

- A sessão é encerrada se mudar o **navegador** ou o **IP** (configurável em Admin → Configurações → Sessão).
  Em redes móveis o IP pode mudar; se gerar reclamações, desligue só o vínculo por IP.
- A área **/admin** pede confirmação no Google quando o login tem mais de 10 minutos (configurável).
- Ninguém altera o próprio perfil, nem se desativa. E-mails em `SUPER_ADMIN_EMAILS` não podem ser rebaixados
  nem desativados pela interface. O último Super Admin ativo não pode ser removido (regra também no banco).
- Toda ação do admin gera linha `ADMIN` na auditoria e um alerta para os **outros** administradores (fila `alert_outbox`).
- Logins negados ficam em `login_attempts` e na auditoria (`LOGIN_NEGADO`); 10 recusas do mesmo IP em 15 min
  geram evento de segurança; 15 tentativas em 5 min bloqueiam o IP por 10 min.

---

## 5. Fase 4 — Conta técnica, planilhas conectadas e planilha de logs

### 5.1 O que foi entregue

| Arquivo | Conteúdo |
|---|---|
| `app/Google/GoogleOAuthToken.php` | access token da conta técnica: renovação pelo refresh token (conta `celef@`) ou por JWT (Service Account); cache cifrado; ao receber `invalid_grant` marca a credencial como inválida e alerta |
| `app/Google/GoogleJwt.php` | Service Account: JWT RS256 assinado com `openssl_sign` |
| `app/Google/GoogleHttp.php` | chamadas REST com cURL, retentativa exponencial em 429/5xx, renovação automática em 401 |
| `app/Google/SheetsClient.php` | `metadata`, `get`, `batchGet`, `append`, `batchUpdateValues`, `batchUpdate`, proteção de intervalo, **proteção contra injeção de fórmula** (apóstrofo + `valueInputOption=RAW`) |
| `app/Google/DriveClient.php` | dono, último editor e revisões do arquivo (`revisions.list`) |
| `app/Google/TechAccount.php` | conexão da conta técnica por OAuth (escopos `spreadsheets` e `drive.metadata.readonly`) |
| `app/Google/SheetLogger.php` | cria as 7 abas (cabeçalho congelado, aba protegida), envia a fila `sheet_log_outbox`, confere planilha × banco |
| `app/controllers/Admin/TechAccountController.php`, `SheetsController.php`, `LogSheetController.php` | telas Conta técnica, Planilhas conectadas e Planilha de logs |
| `cron/flush_sheet_log.php` | envio da fila a cada 5 minutos |

### 5.2 Ativar as APIs no Google Cloud (uma vez)

No projeto "Sistema CELEF": **APIs e serviços → Biblioteca** → procurar e **Ativar**:

1. **Google Sheets API**
2. **Google Drive API**

Não é preciso criar outra credencial nem outro URI: a conta técnica usa o mesmo cliente OAuth e o mesmo retorno
(`…/auth/google/retorno.css`) do login.

### 5.3 Conectar a conta técnica (`celef@scseduca.com.br`)

1. Entre no sistema com a **sua** conta e abra **Admin → Conta técnica Google**.
2. Clique em **Conectar conta Google**. Na tela do Google escolha **celef@scseduca.com.br** (se ela não aparecer, use
   "Usar outra conta" e entre com a senha da celef@) e marque **todas** as permissões.
3. Você volta ao sistema ainda logado como você; a página mostra "Conectada · celef@scseduca.com.br". Clique em **Testar**.

O token de renovação fica cifrado no banco e nunca é exibido. Se a senha da celef@ for trocada ou o acesso revogado,
o sistema marca "Autorização inválida", alerta os administradores e as filas aguardam até você clicar em **Reconectar**.

### 5.4 Planilha de logs e segurança

1. Logado no Google como **celef@**, crie uma planilha vazia (ex.: "CELEF • LOGS E SEGURANÇA").
2. No sistema, **Admin → Planilha de logs** → cole o link → **Definir planilha de logs** → **Testar escrita**.
   O sistema cria as abas `AUDITORIA`, `ACESSOS`, `SEGURANCA`, `ADMIN`, `SINCRONIZACAO`, `EXPORTACOES`, `ANCORAS`,
   congela e protege, e envia tudo o que estava na fila.
3. Compartilhamento da planilha: **Editor só a celef@**; **Leitor** para a direção e para você; mais ninguém.
4. **Conferir planilha de logs × banco**: aponta linhas apagadas, alteradas ou inventadas na planilha.

### 5.5 Planilhas da escola e da Secretaria

1. Compartilhe cada planilha com **celef@scseduca.com.br**: **Editor** nas planilhas da escola (ALUNOS 2026,
   TURMAS-2027); **Leitor** na planilha da Secretaria de Educação.
2. **Admin → Planilhas conectadas** → cole o link, dê um nome, escolha o papel e o ano → **Cadastrar** →
   **Testar conexão**. A tela lista as abas e os cabeçalhos encontrados.
3. A sincronização fica **desligada** até ser ligada em **Admin → Sincronização** (seção 7).

Modelo de mensagem para a Secretaria de Educação:

> Prezados, para integrar o novo sistema de gestão do CELEF, pedimos que a planilha de alunos seja compartilhada
> **somente para leitura** com a conta `celef@scseduca.com.br`. O sistema apenas lê os nomes dos alunos; não altera
> a planilha nem muda o processo de vocês. Obrigado.

### 5.6 Cron

cPanel → Cron Jobs, a cada 5 minutos:

```
*/5 * * * * /usr/local/bin/php /home/<usuario>/<pasta-do-projeto>/cron/flush_sheet_log.php >> /home/<usuario>/<pasta-do-projeto>/storage/logs/cron.log 2>&1
```

### 5.7 O que vale saber

- **O link da planilha não é enviado ao servidor.** O firewall da hospedagem recusa qualquer campo cujo valor seja uma
  URL. O navegador extrai o ID do link e envia só o ID. Sem JavaScript, cole o ID (trecho entre `/d/` e `/edit`).
- **Apóstrofo visível.** Valores que começam com `=`, `+`, `-` ou `@` são gravados com um apóstrofo na frente
  (ex.: `'+55 11 9…`), além de irem como texto puro (`RAW`). É a proteção contra injeção de fórmula.
- **Service Account** é alternativa à celef@ (mesma tela, seção recolhida). Só serve se o administrador do Workspace
  permitir compartilhar planilhas com o e-mail `…@<projeto>.iam.gserviceaccount.com`.
- **Planilha da Secretaria**: cadastrada como somente leitura. Permitir escrita exige Super Administrador e digitar SIM.

---

## 6. Fase 5A — Importações (sorteio da SEEDUC, aba BD e listas de turmas)

### 6.1 O que foi entregue

| Arquivo | Conteúdo |
|---|---|
| `sql/migrations/002_fase5a.sql` | colunas novas em `students`, `enrollments`, `classes`, `sync_runs`; tabelas `student_guardians`, `student_pickup_persons`, `student_health`, `admission_candidates` (e os respectivos `*_history`); permissões `admin.importacoes`, `candidato.ver`, `candidato.editar` |
| `app/Import/PdfTextExtractor.php`, `LotteryPdfParser.php`, `LotteryImporter.php` | leitura do PDF do sorteio em PHP puro (texto + destaque amarelo), conferência e gravação dos candidatos |
| `app/Import/BdLayout.php`, `FieldParser.php`, `BdImporter.php` | importação da aba `BD` (83 colunas): ficha completa, responsáveis, saúde, turma e situação |
| `app/Import/TurmasImporter.php` | leitura das abas de ano em blocos; turmas, matrículas e vínculo por nome |
| `app/models/StudentRepository.php`, `ClassRepository.php`, `EnrollmentRepository.php` | gravação com criptografia de campo, versão e auditoria |
| `app/controllers/Admin/ImportController.php`, `app/controllers/CandidatesController.php` | telas **Admin → Importações** e **Candidatos** |

### 6.2 Como publicar

1. **phpMyAdmin** → banco do CELEF → **Importar** `sql/migrations/002_fase5a.sql`.
2. Em seguida, **Importar** de novo `sql/triggers.sql` (os triggers precisam conhecer as colunas novas). Nesta ordem.
3. **Gerenciador de Arquivos**: substitua as pastas `app/` **e** `public/` pelas desta versão — as duas, sempre juntas.
   **Não toque** em `.env` nem em `storage/`.
4. Abra `/status`: deve mostrar a versão **0.5.3** e tudo em verde. Se só `app/` for publicada, o `/status` acusa
   problema e a área administrativa mostra um aviso vermelho dizendo qual arquivo de `public/` ficou antigo.
5. Pré-requisito das importações de planilha: Fase 4 concluída (conta técnica conectada e as planilhas CARÔMETRO e
   TURMAS-2027 cadastradas em **Admin → Planilhas conectadas**, com o **ano letivo** preenchido na de turmas).
   O sorteio (PDF) não depende disso.

### 6.3 Como usar (Admin → Importações)

Toda importação de planilha tem **Simular** (não grava nada, só gera o relatório) e **Gravar** (exige marcar a caixa de
confirmação). Repetir uma importação não duplica: atualiza só o que mudou.

1. **Sorteio da SEEDUC**: envie o PDF. O sistema mostra, por ano e período, quantos classificados e quantos de reserva
   leu. Confira com o documento, informe o ano letivo e confirme. Os candidatos ficam em **Candidatos** (menu inicial),
   onde a secretaria registra *convocado*, *matriculado*, *desistiu* ou *não compareceu*.
2. **Aba BD** (primeiro): escolha a planilha CARÔMETRO, a aba `BD` e o **ano letivo a que as turmas da BD se referem**.
   Simule, leia o relatório, depois grave. Em planilhas grandes a importação anda em partes e continua sozinha na tela.
3. **Listas de turmas** (depois, e só se houver uma planilha de turmas daquele ano): escolha a planilha TURMAS — não a
   da BD. A BD sozinha já cria as turmas e as matrículas do ano informado. Cria as turmas (dia, horário e professor vêm do título de
   cada bloco) e as matrículas.
4. **Conferir vínculos**: quem estava na lista de turma mas não na BD vira *ficha provisória* (só o nome) e aparece em
   **Vínculos por nome**. Quando a secretaria completar a BD e a importação for repetida, a ficha é completada e o
   vínculo pode ser confirmado.

### 6.4 O que vale saber

- **Quem é o aluno**: pelo CPF válido; sem CPF, pelo e-mail do aluno; sem os dois, por nome (só se for único e a data
  de nascimento não contradisser). Homônimo nunca é vinculado automaticamente.
- **O relatório não expõe dados**: nomes abreviados ("Ana L."), CPF mascarado. CPF, RG, endereço, telefones,
  nascimento, contato de emergência, cor e todo o questionário de saúde são gravados cifrados.
- **CPF sem zero à esquerda** (a planilha guarda como número) é recomposto. CPF que não confere é guardado, mas não
  serve de chave e aparece no relatório.
- **Mesmo aluno em duas linhas da BD**: o sistema decide isso antes de gravar e mostra na simulação (itens
  `DUPLICADO_CPF`, `DUPLICADO_NOME`, `DUPLICADO_EMAIL`). Vale a linha mais abaixo; se faltar nela o CPF, o e-mail ou o
  nascimento, eles são aproveitados da linha de cima. Duas linhas são o mesmo aluno quando têm o mesmo CPF; ou o mesmo
  nome sem CPF nem nascimento que os diferencie; ou o mesmo e-mail **e** o mesmo nascimento. Irmãos que usam o mesmo
  e-mail continuam sendo dois alunos.
- **Mudança de turma na BD**: se o aluno já está ativo numa turma e a BD passa a indicar outra, a matrícula antiga é
  encerrada como *remanejada* (nada é apagado) e a nova é aberta. Aparece no relatório como `REMANEJADO`.
- **Dia, horário e professor** vindos da BD só preenchem o que estiver vazio na turma; quem manda nesses dados é o
  título do bloco na planilha de turmas.
- **Versão 0.5.0 → 0.5.1**: quem importou a BD com a 0.5.0 deve publicar a 0.5.1 e **repetir** Simular e Gravar. A
  0.5.0 podia unir duas linhas pelo e-mail sem conferir nome nem nascimento e deixava de matricular quando as linhas
  unidas indicavam turmas diferentes. A repetição separa os alunos unidos indevidamente e acerta as matrículas.
- **Versão 0.5.2**: a importação em partes parava em "500 de 1159" quando o `public/assets/js/app.js` do servidor era
  o da fase anterior (pasta `public/` não atualizada). Agora a barra de andamento não depende de JavaScript, a tela
  orienta a clicar em **Continuar** se não avançar sozinha, e o sistema avisa quando `public/` está desatualizada.
  O endereço dos arquivos estáticos passou a levar a data do arquivo, então não é preciso limpar o cache do navegador.
- **Versão 0.5.3 — como ler o relatório**: avisos não são falhas da importação; apontam dados da planilha. O
  relatório agora traz, para cada tipo, o que significa e o que fazer, e o botão **Baixar a lista (CSV)** gera a
  relação por linha da planilha (nome abreviado, sem documentos) para a secretaria corrigir na origem. Linha sem
  Ano/Turma virou três casos: `SEM_TURMA` (aluno ativo, pede ação), `SEM_TURMA_INATIVO` (desistente ou transferido,
  só informação) e `TURMA_INVALIDA` (valor escrito errado). CPF de responsável inválido passou a ser
  `CPF_RESP_INVALIDO`, separado do CPF do aluno. Só publicar `app/` e `public/`; não há SQL.
- **Limite de envio**: se o PDF for maior que o limite do servidor, a tela diz qual é o limite
  (cPanel → MultiPHP INI Editor → `upload_max_filesize` e `post_max_size`). O arquivo de 2027 tem 1,5 MB.
- **PDF não reconhecido** (digitalizado ou protegido): use a opção "cole o texto" na mesma tela.
- As planilhas **não são alteradas** pelas importações: o sistema só lê. A escrita de volta é a Fase 5B (seção 7).

---

## 7. Fase 5B — Sincronização contínua com a aba BD

### 7.1 O que foi entregue

| Arquivo | Conteúdo |
|---|---|
| `sql/migrations/003_fase5b.sql` | `connected_sheets.out_enabled`, retrato cifrado da linha em `sheet_sync_state`, `sync_conflicts.outbox_id` e a tabela `sheet_tab_sync` |
| `app/Sync/RowState.php` | retrato (cifrado) e impressão digital de cada linha da aba; andamento da leitura por aba |
| `app/Sync/BdSync.php` | o ciclo: lê, compara, aplica só o que mudou, registra alteração externa, linhas que sumiram e conflitos; escreve IDs e a fila de saída |
| `app/Sync/SheetOutbox.php` | fila Sistema → Planilha (conteúdo cifrado, nova tentativa com espera crescente) |
| `app/controllers/Admin/SyncController.php`, `app/views/admin/sincronizacao/` | tela **Admin → Sincronização** |
| `app/controllers/Admin/RunReports.php` | relatório de execução e CSV, agora usados por Importações e por Sincronização |
| `cron/sync_sheets.php` | leitura automática (cron a cada 5 minutos) |
| `tools/test_phase5b.php`, `tools/test_phase5b_browser.js` | roteiros de teste (dados fictícios) |

### 7.2 Como publicar

1. **phpMyAdmin** → **Importar** `sql/migrations/003_fase5b.sql`; em seguida **Importar** de novo `sql/triggers.sql`.
2. **Gerenciador de Arquivos**: substitua `app/` e `public/` (as duas) e a pasta `cron/`. **Não toque** em `.env` nem em `storage/`.
3. `/status` deve mostrar a versão **0.6.0**, tudo em verde.
4. **cPanel → Cron Jobs**, a cada 5 minutos (mesmo padrão do cron da planilha de logs):

```
*/5 * * * * /usr/local/bin/php /home/<usuario>/<pasta-do-projeto>/cron/sync_sheets.php >> /home/<usuario>/<pasta-do-projeto>/storage/logs/cron.log 2>&1
```

5. **Admin → Importações → Aba BD**: faça **uma** importação em modo **Gravar** (mesma planilha, aba e ano de antes).
   Ela cria a *referência* — o retrato de cada linha — e aplica a regra nova dos desistentes (item 7.4).
6. **Admin → Sincronização** → **Ligar leitura automática**. A partir daí o cron confere a aba a cada execução.
7. Opcional, quando quiser que o sistema escreva na planilha: **Preparar colunas de controle** e depois
   **Ligar escrita na planilha** (ver 7.3).

### 7.3 Como funciona (Admin → Sincronização)

- **Planilha → sistema.** A cada ciclo a aba é lida inteira (uma chamada à API). Se nada mudou, termina ali, sem
  gerar registro. Se mudou, só as linhas diferentes passam pelo importador, com origem `PLANILHA:<nome>`. Cada coluna
  alterada vira um registro de **alteração externa**: linha, coluna, valor anterior e novo (mascarados quando
  sensíveis; saúde nunca é exibida), mais o último editor informado pelo Google Drive. Quando o último editor é a
  própria `celef@`, o registro diz que a pessoa não pode ser identificada.
- **Linha que sumiu.** Ninguém é apagado. O aluno aparece em *Aguardando confirmação* e um administrador escolhe
  **Manter no sistema** ou **Enviar para a lixeira** (motivo de 10 caracteres ou mais). Se a linha voltar, o aluno
  volta a ser acompanhado; se a ficha estiver na lixeira, o sistema avisa e não restaura sozinho.
- **Mudança em massa.** Se uma leitura mostrar mais linhas diferentes que o limite (o maior entre 25 linhas e 25% dos
  acompanhados; ajustável em Configurações) ou mais linhas removidas que o maior entre 10 e 10%, **nada é aplicado**, os
  administradores são alertados e a leitura fica suspensa até uma importação manual (Simular, conferir, Gravar). Isso
  cobre aba trocada, colada por cima, ordenada com perda de colunas ou leitura incompleta.
- **Colunas de controle.** O botão cria, à direita dos dados, `ID SISTEMA`, `ÚLTIMA ALTERAÇÃO` e `ALTERADO POR`,
  ocultas e protegidas (só a conta técnica edita). Nenhum dado existente é alterado. Com o `ID SISTEMA` na linha, o
  aluno continua sendo o mesmo ainda que o nome ou o CPF sejam corrigidos na planilha.
- **Sistema → planilha.** Só com a escrita ligada. O sistema grava o ID de cada linha e envia as alterações feitas
  nas fichas (fila de saída). Antes de escrever, relê a aba; se alguém mexeu nela durante o ciclo, adia para o
  seguinte. Depois de escrever, confere o que ficou.
- **Conflito.** Mesma coluna do mesmo aluno alterada na planilha e no sistema antes de uma sincronização: nada é
  sobrescrito. O administrador escolhe **Vale o sistema** ou **Vale a planilha**. As outras colunas seguem normalmente.

### 7.4 O que vale saber

- **Desistentes.** Linha da BD sem Ano e sem Turma passou a ser tratada como desistente (era aviso `SEM_TURMA`): a
  situação do aluno vira DESISTENTE, a matrícula ativa (se houver) é encerrada e o relatório traz só a informação
  `SEM_TURMA_INATIVO`. Na primeira gravação com esta versão, os 197 casos saem da lista de avisos.
- **O que ainda não escreve na planilha.** A fila de saída está pronta e testada, mas quem a alimenta é a edição de
  fichas dentro do sistema (Fase 6). Até lá, com a escrita ligada, o sistema grava apenas o `ID SISTEMA`. A escrita na
  planilha **TURMAS** (marcar remanejado/desistente, abas REMANEJAMENTOS e DESISTENTES) entra com esses módulos, na
  Fase 7; as listas de turma continuam por importação manual.
- **Escrita desligada por padrão**, e ligar exige confirmar que só a conta técnica edita a planilha. A escrita é por
  posição (linha e coluna): com outras pessoas editando ao mesmo tempo, o risco de escrever na linha errada só é
  reduzido, não eliminado, pelas conferências antes e depois.
- **ID copiado ou trocado.** Linha copiada para cadastrar outro aluno leva o ID junto: o sistema percebe o ID
  repetido, identifica pelo conteúdo e corrige o ID (`ID_REPETIDO`). ID de um aluno numa linha com dados de outra
  pessoa (CPF diferente, ou nome e nascimento que não batem) é recusado (`ID_DIVERGENTE`).
- **Linhas que não viram ficha** (repetidas de outro aluno, ou com erro) ficam fora do acompanhamento e só voltam a
  ser avaliadas quando forem alteradas; a quantidade aparece no painel.
- **Cron parado.** O painel avisa. Enquanto isso, abrir a tela de Sincronização confere as abas com leitura atrasada
  (Configurações → "Sincronizar quando um admin abre o painel").
- **Alerta por e-mail a cada alteração externa** vem desligado (a secretaria edita a planilha todo dia); liga em
  Configurações → Sincronização. Mudança em massa sempre alerta.
- **Apóstrofo.** O valor que o sistema escreve começando com `=`, `+`, `-` ou `@` vai com apóstrofo na frente; na
  leitura seguinte esse apóstrofo é desconsiderado, então não vira "alteração".
- **Limite da autoria.** O Drive informa o último editor do *arquivo* no momento da leitura, não o autor de cada
  célula. Se duas pessoas editarem entre duas leituras, todas as alterações daquele ciclo saem no nome da última.

---

## 8. Próximas fases

Fases 6–10 (módulos: alunos e turmas, remanejamento/desistência/transferência, diário, documentos, indicadores) e
11 (testes de segurança). Cada fase acrescenta aqui a sua seção "Como publicar".
