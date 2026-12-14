-- Link untouched Default Theme copyright branding without overwriting custom HTML.
UPDATE `theme_zone_items`
SET `config` = JSON_SET(
  `config`,
  '$.html',
  '<p style="margin:0;font-size:.85rem;opacity:.75">&copy; 2026 <a href="https://jyavani.org" target="_blank" rel="noopener">Jyavani</a>. Released under MIT License.</p>'
)
WHERE `theme_folder` = 'default'
  AND `zone_slug` = 'footer'
  AND `position` = 'copyright'
  AND `type` = 'tz_html'
  AND JSON_VALID(`config`)
  AND BINARY JSON_UNQUOTE(JSON_EXTRACT(`config`, '$.html')) = BINARY '<p style="margin:0;font-size:.85rem;opacity:.75">&copy; 2026 Jyavani. Released under MIT License.</p>';
