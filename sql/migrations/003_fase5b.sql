-- =====================================================================================================
-- sql/migrations/003_fase5b.sql
-- Sistema de Gestão Escolar CELEF — Fase 5B: sincronização contínua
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

-- ---- connected_sheets: 1 coluna(s) nova(s)
CALL `celef_add_column`('connected_sheets', 'out_enabled', 'TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''escrita de dados na planilha ligada pelo admin em Sincronização (além de write_enabled)''');
CALL `celef_add_column`('connected_sheets_history', 'out_enabled', 'TINYINT(1) NULL');

-- ---- sheet_sync_state: 2 coluna(s) nova(s)
CALL `celef_add_column`('sheet_sync_state', 'row_snapshot_enc', 'MEDIUMBLOB NULL COMMENT ''valores da linha na última sincronização (JSON cifrado): base para apontar a coluna alterada e detectar conflito''');
CALL `celef_add_column`('sheet_sync_state', 'key_version', 'TINYINT UNSIGNED NOT NULL DEFAULT 1');

-- ---- sync_conflicts: 1 coluna(s) nova(s)
CALL `celef_add_column`('sync_conflicts', 'outbox_id', 'BIGINT UNSIGNED NULL COMMENT ''item da fila de saída que ficou retido por este conflito''');

DROP PROCEDURE IF EXISTS `celef_add_column`;

-- ---- tabelas novas (e suas tabelas de histórico)
CREATE TABLE IF NOT EXISTS `sheet_tab_sync` (
  `tab_id`            BIGINT UNSIGNED NOT NULL,
  `content_hash`      CHAR(64) NULL COMMENT 'SHA-256 do conteúdo acompanhado na última leitura completa; NULL força nova conferência',
  `last_read_at`      DATETIME(3) NULL,
  `last_change_at`    DATETIME(3) NULL COMMENT 'última leitura em que algo mudou',
  `control_col`       SMALLINT UNSIGNED NULL COMMENT 'índice (1 = A) da coluna ID SISTEMA, quando preparada',
  `last_error`        VARCHAR(500) NULL,
  `blocked_reason`    VARCHAR(500) NULL COMMENT 'mudança em massa: leitura automática suspensa até uma importação manual',
  `skipped_hashes`    MEDIUMTEXT NULL COMMENT 'impressões digitais das linhas com nome que não viraram ficha (repetidas ou com erro): não são reavaliadas enquanto não mudarem',
  PRIMARY KEY (`tab_id`),
  CONSTRAINT `fk_tab_sync_tab` FOREIGN KEY (`tab_id`) REFERENCES `connected_sheet_tabs` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Andamento da leitura contínua de cada aba (muda a cada execução, sem histórico)';

SET FOREIGN_KEY_CHECKS = 1;
