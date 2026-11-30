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
