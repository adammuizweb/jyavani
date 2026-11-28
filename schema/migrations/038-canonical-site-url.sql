-- Promote the legacy host-only setting without replacing an explicit canonical URL.
UPDATE `settings` AS `canonical`
INNER JOIN `settings` AS `legacy` ON `legacy`.`key` = 'site_host'
SET
  `canonical`.`value` = CASE
    WHEN TRIM(`legacy`.`value`) REGEXP '^https?://' THEN TRIM(TRAILING '/' FROM TRIM(`legacy`.`value`))
    ELSE CONCAT('https://', TRIM(TRAILING '/' FROM TRIM(`legacy`.`value`)))
  END,
  `canonical`.`autoload` = 1
WHERE `canonical`.`key` = 'site_url'
  AND TRIM(`canonical`.`value`) = ''
  AND TRIM(`legacy`.`value`) <> ''
  AND TRIM(`legacy`.`value`) REGEXP '^(https?://)?[^/@?#[:space:]]+/?$';

INSERT IGNORE INTO `settings` (`key`, `value`, `autoload`)
SELECT
  'site_url',
  CASE
    WHEN TRIM(`legacy`.`value`) REGEXP '^https?://' THEN TRIM(TRAILING '/' FROM TRIM(`legacy`.`value`))
    ELSE CONCAT('https://', TRIM(TRAILING '/' FROM TRIM(`legacy`.`value`)))
  END,
  1
FROM `settings` AS `legacy`
WHERE `legacy`.`key` = 'site_host'
  AND TRIM(`legacy`.`value`) <> ''
  AND TRIM(`legacy`.`value`) REGEXP '^(https?://)?[^/@?#[:space:]]+/?$';
