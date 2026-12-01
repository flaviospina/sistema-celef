-- =====================================================================================================
-- sql/migrations/002_fase5a.sql
-- Sistema de Gestão Escolar CELEF — migração da Fase 5A (ficha completa do aluno, responsáveis, saúde, candidatos do sorteio)
--
-- Para bancos JÁ INSTALADOS. Importar no phpMyAdmin com o usuário de instalação e, EM SEGUIDA, importar de novo
-- sql/triggers.sql (os triggers de versionamento precisam conhecer as colunas novas).
-- Idempotente: pode ser importado mais de uma vez. Compatível com MySQL 5.7+, MySQL 8 e MariaDB 10.6+.
-- Instalações novas não precisam deste arquivo: sql/schema.sql já traz tudo.
-- =====================================================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DELIMITER $$
DROP PROCEDURE IF EXISTS `celef_add_column`$$
CREATE PROCEDURE `celef_add_column`(IN p_table VARCHAR(64), IN p_column VARCHAR(64), IN p_definition TEXT)
BEGIN
  -- Comparação em binário: os parâmetros herdam o collation padrão do banco (no cPanel, utf8_unicode_ci) e o
  -- information_schema usa utf8_general_ci; comparar direto dá o erro #1267 "combinação ilegal de collations".
  IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                 WHERE table_schema = DATABASE()
                   AND CAST(table_name AS BINARY) = CAST(p_table AS BINARY)
                   AND CAST(column_name AS BINARY) = CAST(p_column AS BINARY)) THEN
    SET @celef_ddl = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
    PREPARE celef_st FROM @celef_ddl;
    EXECUTE celef_st;
    DEALLOCATE PREPARE celef_st;
  END IF;
END$$
DELIMITER ;

-- ---- sync_runs: 5 coluna(s) nova(s)
CALL `celef_add_column`('sync_runs', 'kind', 'VARCHAR(20) NULL COMMENT ''SYNC | SORTEIO_PDF | BD | TURMAS''');
CALL `celef_add_column`('sync_runs', 'school_year', 'SMALLINT UNSIGNED NULL');
CALL `celef_add_column`('sync_runs', 'file_name', 'VARCHAR(200) NULL');
CALL `celef_add_column`('sync_runs', 'file_sha256', 'CHAR(64) NULL');
CALL `celef_add_column`('sync_runs', 'summary_json', 'JSON NULL COMMENT ''totais e conferência da execução''');

-- ---- classes: 4 coluna(s) nova(s)
CALL `celef_add_column`('classes', 'period', 'VARCHAR(10) NULL COMMENT ''MANHA | TARDE | NOITE (derivado do horário ou do sorteio)''');
CALL `celef_add_column`('classes', 'teacher_name', 'VARCHAR(80) NULL COMMENT ''nome do professor como está na planilha, até ser vinculado a um usuário''');
CALL `celef_add_column`('classes', 'is_closed', 'TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = SALA FECHADA''');
CALL `celef_add_column`('classes', 'sheet_title', 'VARCHAR(200) NULL COMMENT ''título original do bloco na planilha de turmas''');
CALL `celef_add_column`('classes_history', 'period', 'VARCHAR(10) NULL');
CALL `celef_add_column`('classes_history', 'teacher_name', 'VARCHAR(80) NULL');
CALL `celef_add_column`('classes_history', 'is_closed', 'TINYINT(1) NULL');
CALL `celef_add_column`('classes_history', 'sheet_title', 'VARCHAR(200) NULL');

-- ---- students: 18 coluna(s) nova(s)
CALL `celef_add_column`('students', 'birth_city', 'VARCHAR(80) NULL COMMENT ''BD: Cidade de nascimento''');
CALL `celef_add_column`('students', 'birth_state', 'CHAR(2) NULL COMMENT ''BD: UF''');
CALL `celef_add_column`('students', 'skin_color_enc', 'VARBINARY(120) NULL COMMENT ''BD: cor da pele (dado pessoal sensível)''');
CALL `celef_add_column`('students', 'address_complement_enc', 'VARBINARY(400) NULL COMMENT ''BD: Complemento (Casa, Apto, Bloco, etc)''');
CALL `celef_add_column`('students', 'residential_phone_enc', 'VARBINARY(120) NULL COMMENT ''BD: Telefone residencial''');
CALL `celef_add_column`('students', 'emergency_name_enc', 'VARBINARY(400) NULL COMMENT ''BD: Nome para contato de emergência''');
CALL `celef_add_column`('students', 'emergency_relationship', 'VARCHAR(60) NULL COMMENT ''BD: Parentesco''');
CALL `celef_add_column`('students', 'emergency_phone_enc', 'VARBINARY(120) NULL COMMENT ''BD: Telefone com DDD''');
CALL `celef_add_column`('students', 'parents_separated', 'TINYINT(1) NULL COMMENT ''BD: Pais são separados?''');
CALL `celef_add_column`('students', 'lives_with_enc', 'VARBINARY(400) NULL COMMENT ''BD: Se sim, o aluno mora com quem?''');
CALL `celef_add_column`('students', 'filled_by_enc', 'VARBINARY(400) NULL COMMENT ''BD: Nome completo do responsável pelo preenchimento''');
CALL `celef_add_column`('students', 'observations_enc', 'BLOB NULL COMMENT ''BD: OBSERVAÇÕES + Complemento das observações (podem conter saúde)''');
CALL `celef_add_column`('students', 'photo_ref_enc', 'VARBINARY(900) NULL COMMENT ''BD: Foto do aluno (referência/endereço da foto)''');
CALL `celef_add_column`('students', 'has_photo', 'TINYINT(1) NULL COMMENT ''BD: Possuí foto''');
CALL `celef_add_column`('students', 'form_submitted_at', 'DATETIME NULL COMMENT ''BD: Carimbo de data/hora''');
CALL `celef_add_column`('students', 'extra_json', 'JSON NULL COMMENT ''colunas operacionais da BD sem campo próprio (APM, declaração, impressão, rematrícula…), sem dado sensível''');
CALL `celef_add_column`('students', 'is_stub', 'TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = só o nome (veio de lista de turma); ficha completa pendente''');
CALL `celef_add_column`('students', 'source_row_hash', 'CHAR(64) NULL COMMENT ''hash da linha de origem na última importação (pula linhas inalteradas)''');
CALL `celef_add_column`('students_history', 'birth_city', 'VARCHAR(80) NULL');
CALL `celef_add_column`('students_history', 'birth_state', 'CHAR(2) NULL');
CALL `celef_add_column`('students_history', 'skin_color_enc', 'VARBINARY(120) NULL');
CALL `celef_add_column`('students_history', 'address_complement_enc', 'VARBINARY(400) NULL');
CALL `celef_add_column`('students_history', 'residential_phone_enc', 'VARBINARY(120) NULL');
CALL `celef_add_column`('students_history', 'emergency_name_enc', 'VARBINARY(400) NULL');
CALL `celef_add_column`('students_history', 'emergency_relationship', 'VARCHAR(60) NULL');
CALL `celef_add_column`('students_history', 'emergency_phone_enc', 'VARBINARY(120) NULL');
CALL `celef_add_column`('students_history', 'parents_separated', 'TINYINT(1) NULL');
CALL `celef_add_column`('students_history', 'lives_with_enc', 'VARBINARY(400) NULL');
CALL `celef_add_column`('students_history', 'filled_by_enc', 'VARBINARY(400) NULL');
CALL `celef_add_column`('students_history', 'observations_enc', 'BLOB NULL');
CALL `celef_add_column`('students_history', 'photo_ref_enc', 'VARBINARY(900) NULL');
CALL `celef_add_column`('students_history', 'has_photo', 'TINYINT(1) NULL');
CALL `celef_add_column`('students_history', 'form_submitted_at', 'DATETIME NULL');
CALL `celef_add_column`('students_history', 'extra_json', 'JSON NULL');
CALL `celef_add_column`('students_history', 'is_stub', 'TINYINT(1) NULL');
CALL `celef_add_column`('students_history', 'source_row_hash', 'CHAR(64) NULL');

-- ---- enrollments: 10 coluna(s) nova(s)
CALL `celef_add_column`('enrollments', 'link_method', 'VARCHAR(10) NULL COMMENT ''como a linha da planilha foi ligada ao aluno: CPF | EMAIL | NOME | MANUAL''');
CALL `celef_add_column`('enrollments', 'link_confirmed_at', 'DATETIME(3) NULL COMMENT ''vínculo por NOME exige confirmação de um administrador''');
CALL `celef_add_column`('enrollments', 'link_confirmed_by', 'BIGINT UNSIGNED NULL');
CALL `celef_add_column`('enrollments', 'previous_class_label', 'VARCHAR(40) NULL COMMENT ''BD: Turma anterior''');
CALL `celef_add_column`('enrollments', 'transfer_reason', 'VARCHAR(300) NULL COMMENT ''BD: Motivo Transferência''');
CALL `celef_add_column`('enrollments', 'transferred_on', 'DATE NULL COMMENT ''BD: Data Transferência''');
CALL `celef_add_column`('enrollments', 'withdrawal_reason', 'VARCHAR(300) NULL COMMENT ''BD: Motivo Desistência''');
CALL `celef_add_column`('enrollments', 'withdrawn_on', 'DATE NULL COMMENT ''BD: Data (da desistência)''');
CALL `celef_add_column`('enrollments', 'reenrollment_status', 'VARCHAR(60) NULL COMMENT ''BD: Rematriculado''');
CALL `celef_add_column`('enrollments', 'reenrolled_at', 'DATETIME NULL COMMENT ''BD: Data Rematrícula + Hora Rematrícula''');
CALL `celef_add_column`('enrollments_history', 'link_method', 'VARCHAR(10) NULL');
CALL `celef_add_column`('enrollments_history', 'link_confirmed_at', 'DATETIME(3) NULL');
CALL `celef_add_column`('enrollments_history', 'link_confirmed_by', 'BIGINT UNSIGNED NULL');
CALL `celef_add_column`('enrollments_history', 'previous_class_label', 'VARCHAR(40) NULL');
CALL `celef_add_column`('enrollments_history', 'transfer_reason', 'VARCHAR(300) NULL');
CALL `celef_add_column`('enrollments_history', 'transferred_on', 'DATE NULL');
CALL `celef_add_column`('enrollments_history', 'withdrawal_reason', 'VARCHAR(300) NULL');
CALL `celef_add_column`('enrollments_history', 'withdrawn_on', 'DATE NULL');
CALL `celef_add_column`('enrollments_history', 'reenrollment_status', 'VARCHAR(60) NULL');
CALL `celef_add_column`('enrollments_history', 'reenrolled_at', 'DATETIME NULL');

DROP PROCEDURE IF EXISTS `celef_add_column`;

-- ---- tabelas novas (e suas tabelas de histórico)
CREATE TABLE IF NOT EXISTS `student_guardians` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id`    BIGINT UNSIGNED NOT NULL,
  `position`      TINYINT UNSIGNED NOT NULL COMMENT '1 = responsável direto; 2 = segundo responsável',
  `full_name_enc` VARBINARY(400) NULL,
  `rg_enc`        VARBINARY(120) NULL,
  `cpf_enc`       VARBINARY(120) NULL,
  `cpf_bidx`      BINARY(32) NULL,
  `phone_enc`     VARBINARY(120) NULL COMMENT 'Telefone do responsável',
  `phone2_enc`    VARBINARY(120) NULL COMMENT 'Telefone de contato / de recado',
  `key_version`   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `version`       INT UNSIGNED NOT NULL DEFAULT 1,
  `origin`        VARCHAR(60) NOT NULL DEFAULT 'APP',
  `created_at`    DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `created_by`    BIGINT UNSIGNED NULL,
  `updated_at`    DATETIME(3) NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP(3),
  `updated_by`    BIGINT UNSIGNED NULL,
  `deleted_at`    DATETIME(3) NULL,
  `deleted_by`    BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_guardians_student_pos` (`student_id`, `position`),
  KEY `ix_guardians_cpf` (`cpf_bidx`),
  CONSTRAINT `fk_guardians_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Responsáveis pelo aluno (até dois), dados cifrados';

CREATE TABLE IF NOT EXISTS `student_guardians_history` (
  `history_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `history_op`     VARCHAR(12) NOT NULL COMMENT 'UPDATE | SOFT_DELETE | RESTORE',
  `history_at`     DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `history_by`     BIGINT UNSIGNED NULL COMMENT '@app_user_id no momento da alteração',
  `history_origin` VARCHAR(60) NOT NULL COMMENT 'APP | CRON | PLANILHA:<nome> | FORA_DA_APLICACAO ...',
  `id` BIGINT UNSIGNED NULL,
  `student_id` BIGINT UNSIGNED NULL,
  `position` TINYINT UNSIGNED NULL,
  `full_name_enc` VARBINARY(400) NULL,
  `rg_enc` VARBINARY(120) NULL,
  `cpf_enc` VARBINARY(120) NULL,
  `cpf_bidx` BINARY(32) NULL,
  `phone_enc` VARBINARY(120) NULL,
  `phone2_enc` VARBINARY(120) NULL,
  `key_version` TINYINT UNSIGNED NULL,
  `version` INT UNSIGNED NULL,
  `origin` VARCHAR(60) NULL,
  `created_at` DATETIME(3) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME(3) NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `deleted_at` DATETIME(3) NULL,
  `deleted_by` BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`history_id`),
  KEY `ix_student_guardians_hist_row` (`id`, `history_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Versões anteriores de student_guardians';

CREATE TABLE IF NOT EXISTS `student_pickup_persons` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id`    BIGINT UNSIGNED NOT NULL,
  `position`      TINYINT UNSIGNED NOT NULL COMMENT '1 ou 2',
  `full_name_enc` VARBINARY(400) NULL,
  `relationship`  VARCHAR(60) NULL COMMENT 'Grau de parentesco',
  `phone_enc`     VARBINARY(120) NULL,
  `key_version`   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `version`       INT UNSIGNED NOT NULL DEFAULT 1,
  `origin`        VARCHAR(60) NOT NULL DEFAULT 'APP',
  `created_at`    DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `created_by`    BIGINT UNSIGNED NULL,
  `updated_at`    DATETIME(3) NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP(3),
  `updated_by`    BIGINT UNSIGNED NULL,
  `deleted_at`    DATETIME(3) NULL,
  `deleted_by`    BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pickup_student_pos` (`student_id`, `position`),
  CONSTRAINT `fk_pickup_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Pessoas autorizadas a buscar o aluno';

CREATE TABLE IF NOT EXISTS `student_pickup_persons_history` (
  `history_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `history_op`     VARCHAR(12) NOT NULL COMMENT 'UPDATE | SOFT_DELETE | RESTORE',
  `history_at`     DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `history_by`     BIGINT UNSIGNED NULL COMMENT '@app_user_id no momento da alteração',
  `history_origin` VARCHAR(60) NOT NULL COMMENT 'APP | CRON | PLANILHA:<nome> | FORA_DA_APLICACAO ...',
  `id` BIGINT UNSIGNED NULL,
  `student_id` BIGINT UNSIGNED NULL,
  `position` TINYINT UNSIGNED NULL,
  `full_name_enc` VARBINARY(400) NULL,
  `relationship` VARCHAR(60) NULL,
  `phone_enc` VARBINARY(120) NULL,
  `key_version` TINYINT UNSIGNED NULL,
  `version` INT UNSIGNED NULL,
  `origin` VARCHAR(60) NULL,
  `created_at` DATETIME(3) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME(3) NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `deleted_at` DATETIME(3) NULL,
  `deleted_by` BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`history_id`),
  KEY `ix_student_pickup_persons_hist_row` (`id`, `history_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Versões anteriores de student_pickup_persons';

CREATE TABLE IF NOT EXISTS `student_health` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `student_id`    BIGINT UNSIGNED NOT NULL,
  `answers_enc`   MEDIUMBLOB NULL COMMENT 'questionário de saúde inteiro como JSON cifrado (alergias, deficiência, transtorno, TEA, condições, tratamento). Nenhuma resposta fica em claro',
  `key_version`   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `version`       INT UNSIGNED NOT NULL DEFAULT 1,
  `origin`        VARCHAR(60) NOT NULL DEFAULT 'APP',
  `created_at`    DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `created_by`    BIGINT UNSIGNED NULL,
  `updated_at`    DATETIME(3) NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP(3),
  `updated_by`    BIGINT UNSIGNED NULL,
  `deleted_at`    DATETIME(3) NULL,
  `deleted_by`    BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_health_student` (`student_id`),
  CONSTRAINT `fk_health_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Questionário de saúde do aluno (cifrado por inteiro)';

CREATE TABLE IF NOT EXISTS `student_health_history` (
  `history_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `history_op`     VARCHAR(12) NOT NULL COMMENT 'UPDATE | SOFT_DELETE | RESTORE',
  `history_at`     DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `history_by`     BIGINT UNSIGNED NULL COMMENT '@app_user_id no momento da alteração',
  `history_origin` VARCHAR(60) NOT NULL COMMENT 'APP | CRON | PLANILHA:<nome> | FORA_DA_APLICACAO ...',
  `id` BIGINT UNSIGNED NULL,
  `student_id` BIGINT UNSIGNED NULL,
  `answers_enc` MEDIUMBLOB NULL,
  `key_version` TINYINT UNSIGNED NULL,
  `version` INT UNSIGNED NULL,
  `origin` VARCHAR(60) NULL,
  `created_at` DATETIME(3) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME(3) NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `deleted_at` DATETIME(3) NULL,
  `deleted_by` BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`history_id`),
  KEY `ix_student_health_hist_row` (`id`, `history_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Versões anteriores de student_health';

CREATE TABLE IF NOT EXISTS `admission_candidates` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `school_year`         SMALLINT UNSIGNED NOT NULL COMMENT 'ano letivo a que o sorteio se refere',
  `language`            VARCHAR(30) NULL COMMENT 'ex.: Inglês',
  `grade`               TINYINT UNSIGNED NOT NULL COMMENT '1 a 9',
  `period`              VARCHAR(10) NOT NULL COMMENT 'MANHA | TARDE',
  `classification`      SMALLINT UNSIGNED NULL COMMENT 'posição na lista (pode faltar no arquivo da SEEDUC)',
  `inscription_number`  INT UNSIGNED NOT NULL COMMENT 'número de inscrição no sorteio (único por ano)',
  `full_name`           VARCHAR(160) NOT NULL,
  `full_name_norm`      VARCHAR(160) NOT NULL,
  `list_status`         VARCHAR(12) NOT NULL COMMENT 'CLASSIFICADO | RESERVA',
  `outcome`             VARCHAR(15) NOT NULL DEFAULT 'PENDENTE' COMMENT 'PENDENTE | CONVOCADO | MATRICULADO | DESISTIU | NAO_COMPARECEU',
  `outcome_at`          DATETIME(3) NULL,
  `outcome_by`          BIGINT UNSIGNED NULL,
  `student_id`          BIGINT UNSIGNED NULL COMMENT 'ficha do aluno, quando a matrícula for efetivada',
  `sync_run_id`         BIGINT UNSIGNED NULL COMMENT 'importação que criou/atualizou a linha',
  `notes`               VARCHAR(500) NULL,
  `version`             INT UNSIGNED NOT NULL DEFAULT 1,
  `origin`              VARCHAR(60) NOT NULL DEFAULT 'APP',
  `created_at`          DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `created_by`          BIGINT UNSIGNED NULL,
  `updated_at`          DATETIME(3) NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP(3),
  `updated_by`          BIGINT UNSIGNED NULL,
  `deleted_at`          DATETIME(3) NULL,
  `deleted_by`          BIGINT UNSIGNED NULL,
  `delete_reason`       VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_candidates_year_inscription` (`school_year`, `inscription_number`),
  KEY `ix_candidates_section` (`school_year`, `grade`, `period`, `list_status`, `classification`),
  KEY `ix_candidates_name` (`full_name_norm`),
  KEY `ix_candidates_student` (`student_id`),
  CONSTRAINT `fk_candidates_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`),
  CONSTRAINT `chk_candidates_list` CHECK (`list_status` IN ('CLASSIFICADO', 'RESERVA')),
  CONSTRAINT `chk_candidates_outcome` CHECK (`outcome` IN ('PENDENTE', 'CONVOCADO', 'MATRICULADO', 'DESISTIU', 'NAO_COMPARECEU'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Candidatos do sorteio da SEEDUC (classificados e cadastro reserva)';

CREATE TABLE IF NOT EXISTS `admission_candidates_history` (
  `history_id`     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `history_op`     VARCHAR(12) NOT NULL COMMENT 'UPDATE | SOFT_DELETE | RESTORE',
  `history_at`     DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `history_by`     BIGINT UNSIGNED NULL COMMENT '@app_user_id no momento da alteração',
  `history_origin` VARCHAR(60) NOT NULL COMMENT 'APP | CRON | PLANILHA:<nome> | FORA_DA_APLICACAO ...',
  `id` BIGINT UNSIGNED NULL,
  `school_year` SMALLINT UNSIGNED NULL,
  `language` VARCHAR(30) NULL,
  `grade` TINYINT UNSIGNED NULL,
  `period` VARCHAR(10) NULL,
  `classification` SMALLINT UNSIGNED NULL,
  `inscription_number` INT UNSIGNED NULL,
  `full_name` VARCHAR(160) NULL,
  `full_name_norm` VARCHAR(160) NULL,
  `list_status` VARCHAR(12) NULL,
  `outcome` VARCHAR(15) NULL,
  `outcome_at` DATETIME(3) NULL,
  `outcome_by` BIGINT UNSIGNED NULL,
  `student_id` BIGINT UNSIGNED NULL,
  `sync_run_id` BIGINT UNSIGNED NULL,
  `notes` VARCHAR(500) NULL,
  `version` INT UNSIGNED NULL,
  `origin` VARCHAR(60) NULL,
  `created_at` DATETIME(3) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME(3) NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `deleted_at` DATETIME(3) NULL,
  `deleted_by` BIGINT UNSIGNED NULL,
  `delete_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`history_id`),
  KEY `ix_admission_candidates_hist_row` (`id`, `history_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Versões anteriores de admission_candidates';

-- ---- dados: permissões novas da Fase 5A (INSERT IGNORE: não sobrescreve ajustes feitos no admin)
SET @app_origin = 'SEED';
SET @app_user_id = NULL;

INSERT IGNORE INTO `permissions` (`code`, `module`, `description`, `is_sensitive`) VALUES
  ('candidato.ver',      'candidato', 'Ver candidatos do sorteio da SEEDUC', 0),
  ('candidato.editar',   'candidato', 'Registrar convocação, matrícula ou desistência de candidato', 0),
  ('admin.importacoes',  'admin',     'Importar o sorteio da SEEDUC, a BD e as listas de turmas (carga de dados)', 1);

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
  SELECT r.`id`, p.`id` FROM `roles` r JOIN `permissions` p
  WHERE r.`code` IN ('SUPER_ADMIN', 'ADMIN') AND p.`code` IN ('candidato.ver', 'candidato.editar', 'admin.importacoes');
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
  SELECT r.`id`, p.`id` FROM `roles` r JOIN `permissions` p
  WHERE r.`code` = 'SECRETARIA' AND p.`code` IN ('candidato.ver', 'candidato.editar');
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
  SELECT r.`id`, p.`id` FROM `roles` r JOIN `permissions` p
  WHERE r.`code` IN ('COORDENACAO', 'AUDITOR') AND p.`code` = 'candidato.ver';

SET FOREIGN_KEY_CHECKS = 1;
