INSERT IGNORE INTO `permissions` (`permission_key`,`provider`,`resource`,`action`,`label`,`supports_scope`) VALUES
  ('core.theme_content.publish','core','theme_content','publish','Publish theme content',1),
  ('core.theme_content.change_owner','core','theme_content','change_owner','Change theme content owner',1),
  ('core.theme_content.change_dates','core','theme_content','change_dates','Change theme content dates',1);

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_key`,`scope`)
SELECT role_id, 'core.theme_content.publish', scope FROM role_permissions
WHERE permission_key = 'core.theme_content.update';

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_key`,`scope`)
SELECT role_id, 'core.theme_content.publish', 'own' FROM role_permissions
WHERE permission_key = 'core.theme_content.create';

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_key`,`scope`)
SELECT r.id, p.permission_key, 'any' FROM roles r CROSS JOIN permissions p
WHERE r.slug = 'admin' AND r.is_system = 1
  AND p.permission_key IN ('core.theme_content.change_owner','core.theme_content.change_dates');
