<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/cfg/helpers/social_metadata.php';
$source = (string)file_get_contents($root . '/cfg/helpers/url_helpers.php');
$router = (string)file_get_contents($root . '/public/router.php');
$layout = (string)file_get_contents($root . '/app/layout.php');
$sitemap = (string)file_get_contents($root . '/app/controllers/SitemapController.php');
$settingsPage = (string)file_get_contents($root . '/dashboard/admin/settings/site.php');
$healthPage = (string)file_get_contents($root . '/dashboard/admin/settings/health.php');
$installer = (string)file_get_contents($root . '/public/pondasi/index.php');
$migration = (string)file_get_contents($root . '/schema/migrations/038-canonical-site-url.sql');
$canonicalControllers = array_map(
    static fn(string $file): string => (string)file_get_contents($root . '/app/controllers/' . $file),
    ['ArchiveController.php', 'AuthorController.php', 'PageController.php', 'PostController.php', 'SearchController.php', 'ThemeController.php', 'PluginStoreController.php']
);
$helperPath = $root . '/cfg/helpers/url_helpers.php';
require_once $root . '/cfg/helpers/settings_helpers.php';
require_once $helperPath;
$database = new PDO('sqlite::memory:');
$database->exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT, autoload INTEGER NOT NULL DEFAULT 1)');
$database->exec("INSERT INTO settings (`key`, `value`, autoload) VALUES ('site_url', 'https://production.example/', 1), ('site_host', 'legacy.example', 1)");
$previousAppSiteUrl = getenv('APP_SITE_URL');
$previousForceHttps = getenv('FORCE_HTTPS');
putenv('APP_SITE_URL=https://development.example:8443/');
$GLOBALS['__jy_settings_autoload_cache'] = null;
$environmentOrigin = app_site_origin($database);
putenv('APP_SITE_URL');
$GLOBALS['__jy_settings_autoload_cache'] = null;
$databaseOrigin = app_site_origin($database);
$database->exec("UPDATE settings SET value = '' WHERE `key` = 'site_url'");
putenv('FORCE_HTTPS=1');
$GLOBALS['__jy_settings_autoload_cache'] = null;
$legacyOrigin = app_site_origin($database);
putenv('APP_SITE_URL=https://user@example.test/path');
$invalidOverride = app_site_origin_configuration($database);
putenv('APP_SITE_URL');
$_SERVER['SERVER_NAME'] = 'Jyavani.LAN.';
$_SERVER['SERVER_PORT'] = '443';
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = 'attacker.example';
$observedOrigin = app_observed_request_origin();
$fallbackOrigin = app_site_origin();
unset($_SERVER['HTTP_HOST'], $_SERVER['SERVER_NAME'], $_SERVER['SERVER_PORT'], $_SERVER['HTTPS']);
if ($previousAppSiteUrl === false) putenv('APP_SITE_URL'); else putenv('APP_SITE_URL=' . $previousAppSiteUrl);
if ($previousForceHttps === false) putenv('FORCE_HTTPS'); else putenv('FORCE_HTTPS=' . $previousForceHttps);
$checks = [
    str_contains($source, 'function app_site_origin(?PDO $pdo = null)')
        && str_contains($source, "getenv('APP_SITE_URL')")
        && str_contains($source, "settings_get(\$pdo, 'site_url', '')")
        && str_contains($source, "settings_get(\$pdo, 'site_host', '')"),
    str_contains($source, 'isset($parts[\'user\'])')
        && str_contains($source, 'isset($parts[\'fragment\'])'),
    $fallbackOrigin === 'http://localhost',
    str_contains($router, 'app_site_origin($pdo)') && !str_contains($router, '$host = $_SERVER[\'HTTP_HOST\']'),
    str_contains($layout, 'app_site_origin($pdo)') && !str_contains($layout, 'HTTP_HOST'),
    str_contains($layout, "social_image_url((string)(\$socialPost['display_image'] ?? ''), \$site_base_url)")
        && social_image_url('/images/cover.jpg', 'https://example.test') === 'https://example.test/images/cover.jpg'
        && social_image_url('//example.test/cover.jpg', 'https://example.org') === ''
        && social_image_url('javascript:alert(1)', 'https://example.test') === ''
        && str_contains($layout, 'og:image:secure_url')
        && str_contains($layout, 'og:image:width')
        && str_contains($layout, 'twitter:image:alt'),
    str_contains($sitemap, 'app_site_origin()'),
    !array_filter($canonicalControllers, static fn(string $source): bool => str_contains($source, 'HTTP_HOST')),
    app_normalize_site_url('HTTPS://Example.COM.:443/') === 'https://example.com'
        && app_normalize_site_url('http://localhost:8080') === 'http://localhost:8080'
        && app_normalize_site_url('https://[::1]:8443/') === 'https://[::1]:8443'
        && app_normalize_site_url('https://example.test/path') === null
        && app_normalize_site_url('https://user@example.test') === null,
    $environmentOrigin === 'https://development.example:8443'
        && $databaseOrigin === 'https://production.example'
        && $legacyOrigin === 'https://legacy.example',
    $invalidOverride['origin'] === 'http://localhost'
        && $invalidOverride['source'] === 'environment'
        && $invalidOverride['valid'] === false,
    $observedOrigin === 'https://jyavani.lan' && !str_contains($source, 'HTTP_HOST'),
    str_contains($settingsPage, "settings_set(\$pdo, 'site_url'")
        && str_contains($settingsPage, 'name="site_url"')
        && !str_contains($settingsPage, "settings_set(\$pdo, 'site_host'"),
    str_contains($installer, '$installerSiteUrlDefault = app_observed_request_origin()')
        && str_contains($installer, 'app_normalize_site_url($siteUrl)')
        && str_contains($installer, "['site_url', \$siteUrl]"),
    str_contains($healthPage, 'app_site_origin_diagnostics($pdo)')
        && str_contains($healthPage, 'matches_request')
        && str_contains($healthPage, 'Open Site Settings'),
    str_contains($migration, "'site_url'")
        && str_contains($migration, "`legacy`.`key` = 'site_host'")
        && str_contains($migration, "TRIM(`canonical`.`value`) = ''")
        && str_contains($migration, "CONCAT('https://'")
        && str_contains($migration, 'INSERT IGNORE INTO `settings`'),
];

foreach ($checks as $index => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ' trusted site origin check ' . ($index + 1) . PHP_EOL;
}
if (in_array(false, $checks, true)) exit(1);
echo "RESULT: ALL PASS\n";
