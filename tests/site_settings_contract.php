<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$public = $root . '/public';
require_once $root . '/cfg/helpers/settings_helpers.php';

$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$invalidUrl = 'Favicon must use a root-relative path or an HTTPS URL to a PNG, ICO, or SVG file.';
$invalidFile = 'Local favicon file is missing or outside the public directory.';
$invalidDimensions = 'Favicon must be square (1:1) and at least 48×48 pixels.';

$check(settings_favicon_url_validation_error('', $public) === null
    && settings_favicon_url_validation_error('https://cdn.example.test/brand/favicon.png?v=2', $public) === null,
    'favicon validation accepts empty and external HTTPS image URLs without fetching them');
$check(settings_favicon_url_validation_error('http://example.test/favicon.png', $public) === $invalidUrl
    && settings_favicon_url_validation_error('//example.test/favicon.png', $public) === $invalidUrl
    && settings_favicon_url_validation_error('https://user@example.test/favicon.png', $public) === $invalidUrl
    && settings_favicon_url_validation_error('https://example.test/favicon.jpg', $public) === $invalidUrl
    && settings_favicon_url_validation_error('https://example.test/favicon%0A.png', $public) === $invalidUrl,
    'favicon validation rejects unsafe schemes, credentials, unsupported formats, and encoded controls');
$check(settings_favicon_url_validation_error('/static/img/favicon/apple-touch-icon.png', $public) === null,
    'favicon validation accepts a square local image at least 48 pixels wide');
$check(settings_favicon_url_validation_error('/static/img/favicon/favicon-32x32.png', $public) === $invalidDimensions
    && settings_favicon_url_validation_error('/static/img/favicon/jyavani.svg', $public) === $invalidDimensions,
    'favicon validation rejects undersized and non-square local images');
$check(settings_favicon_url_validation_error('/static/img/favicon/missing.png', $public) === $invalidFile,
    'favicon validation rejects missing local files');

$layout = (string)file_get_contents($root . '/app/layout.php');
$dashboardLayout = (string)file_get_contents($root . '/dashboard/theme/adiwira/layout.php');
$dashboardCss = (string)file_get_contents($root . '/public/static/dashboard/css/style.css');
$settingsPage = (string)file_get_contents($root . '/dashboard/admin/settings/site.php');
$floatingSaveRule = strpos($dashboardCss, '.settings-floating-save.is-ready{');
$floatingSaveMobileOverride = $floatingSaveRule === false
    ? false
    : strpos($dashboardCss, '@media (max-width:640px){', $floatingSaveRule);
$check(!is_file($public . '/static/img/favicon-16x16.png')
    && !is_file($public . '/static/img/favicon-32x32.png'),
    'obsolete root favicon assets cannot be mistaken for canonical Jyavani fallbacks');
$check(str_contains($settingsPage, 'id="site-settings-form" data-unsaved-guard')
    && str_contains($settingsPage, "data-unsaved-guard-initial-dirty' : ''"),
    'Site Settings warns before leaving changed or server-rejected values unsaved');
$check(str_contains($settingsPage, 'data-unsaved-guard data-unsaved-floating-save')
    && str_contains($settingsPage, 'class="adam-button settings-floating-save"')
    && $floatingSaveRule !== false
    && $floatingSaveMobileOverride !== false
    && $floatingSaveRule < $floatingSaveMobileOverride
    && str_contains($dashboardCss, '.settings-floating-save.is-ready.is-visible{'),
    'Site Settings exposes its Save action as a progressive floating dirty-state control on long desktop and mobile forms');
$collectionHook = strpos($settingsPage, "do_action('site_settings_after_collection_paths', \$pdo, \$_POST)");
$postsPath = strpos($settingsPage, 'id="posts_list_path"');
$pagesPath = strpos($settingsPage, 'id="pages_list_path"');
$categoriesSection = strpos($settingsPage, 'settings-section--categories');
$check($collectionHook !== false && $postsPath !== false && $pagesPath !== false && $categoriesSection !== false
    && $postsPath < $pagesPath && $pagesPath < $collectionHook && $collectionHook < $categoriesSection,
    'Site Settings exposes collection extensions directly below the Core Post and Page list paths');
$translations = (string)file_get_contents($root . '/schema/translations.sql');
$check(str_contains($layout, '$defaultAppleTouchIconUrl = $faviconUrl !== \'\' ? $faviconUrl')
    && str_contains($layout, "apply_filters('apple_touch_icon_url', \$defaultAppleTouchIconUrl, \$pdo)"),
    'frontend custom favicon is the default Apple touch icon while preserving plugin override');
$check(str_contains($dashboardLayout, "settings_get(\$pdo, 'favicon_url', '')")
    && str_contains($dashboardLayout, '<link rel="icon" href="<?= htmlspecialchars($faviconUrl')
    && str_contains($dashboardLayout, '/static/img/favicon/jyavani.svg')
    && str_contains($dashboardLayout, '/static/img/favicon/favicon-32x32.png')
    && !str_contains($dashboardLayout, 'href="/static/img/favicon-32x32.png"'),
    'dashboard uses the custom favicon setting with canonical Jyavani fallbacks');
$check(str_contains($settingsPage, 'settings_favicon_url_validation_error($favicon_url)')
    && str_contains($settingsPage, 'Use a square (1:1) PNG, ICO, or SVG at least 48×48 pixels.'),
    'Site Settings validates favicon input and documents search-compatible dimensions');
$check(str_contains($settingsPage, 'settings-section--timezone')
    && str_contains($settingsPage, 'name="site_timezone"')
    && str_contains($settingsPage, 'app_timezone_identifiers()')
    && str_contains($settingsPage, 'app_timezone_is_valid($current_site_timezone)')
    && str_contains($settingsPage, "settings_set(\$pdo, 'site_timezone'"),
    'Site Settings exposes, validates, and persists the IANA site timezone');
$check(str_contains($settingsPage, 'name="site_url"')
    && str_contains($settingsPage, 'app_normalize_site_url($site_url)')
    && str_contains($settingsPage, "settings_set(\$pdo, 'site_url'")
    && !str_contains($settingsPage, "settings_set(\$pdo, 'site_host'")
    && str_contains($settingsPage, "getenv('APP_SITE_URL')")
    && str_contains($settingsPage, '$observed_site_url')
    && str_contains($settingsPage, "\$origin_configuration['origin']"),
    'Site Settings owns the validated canonical Site URL and exposes deployment override diagnostics');
$check(str_contains($settingsPage, "\$current_site_origin = (string)\$origin_configuration['origin'];")
    && !str_contains($settingsPage, '$current_host')
    && str_contains($settingsPage, 'Sitemap: " . $current_site_origin . "/sitemap.xml'),
    'Site Settings renders permalink and robots previews from the canonical origin without the removed host variable');
$check(str_contains($settingsPage, 'name="date_format_choice"')
    && str_contains($settingsPage, 'name="date_format_custom"')
    && str_contains($settingsPage, 'name="time_format_choice"')
    && str_contains($settingsPage, 'name="time_format_custom"')
    && str_contains($settingsPage, 'id="date-format-preview"')
    && str_contains($settingsPage, 'id="time-format-preview"')
    && str_contains($settingsPage, "bindFormatPreview('date'")
    && str_contains($settingsPage, "bindFormatPreview('time'")
    && str_contains($settingsPage, "app_display_format_validation_error(\$current_date_format, 'date')")
    && str_contains($settingsPage, "app_display_format_validation_error(\$current_time_format, 'time')")
    && str_contains($settingsPage, "settings_set(\$pdo, 'date_format'")
    && str_contains($settingsPage, "settings_set(\$pdo, 'time_format'"),
    'Site Settings provides preset and custom validated date/time display formats');
$check(str_contains($settingsPage, '<select name="date_format_choice"')
    && str_contains($settingsPage, '<select name="time_format_choice"')
    && !str_contains($settingsPage, 'type="radio" name="date_format_choice"')
    && !str_contains($settingsPage, 'type="radio" name="time_format_choice"')
    && str_contains($settingsPage, 'customWrap.hidden = !isCustom')
    && str_contains($settingsPage, 'custom.disabled = !isCustom'),
    'Date and Time Format use compact selects and reveal custom inputs only when selected');
$timeFormatPosition = strpos($settingsPage, 'id="time-format-choice"');
$schedulingPosition = strpos($settingsPage, 'id="content_scheduling_enabled"');
$permalinkPosition = strpos($settingsPage, 'settings-section--permalink');
$check($timeFormatPosition !== false && $schedulingPosition !== false && $permalinkPosition !== false
    && $timeFormatPosition < $schedulingPosition && $schedulingPosition < $permalinkPosition
    && str_contains($settingsPage, "settings_set(\$pdo, 'content_scheduling_enabled'")
    && str_contains($settingsPage, "'php ' . dirname(__DIR__, 3) . '/tools/publish-scheduled.php'")
    && str_contains($settingsPage, 'Scheduled publishing setup guide')
    && str_contains($dashboardCss, '.content-scheduling-card')
    && str_contains($dashboardCss, '.content-scheduling-guide code')
    && str_contains($dashboardCss, 'overflow-x:auto'),
    'Site Settings places the persisted opt-in and readable server setup guide after Time Format');

foreach ([$invalidUrl, $invalidFile, $invalidDimensions,
    'Use a square (1:1) PNG, ICO, or SVG at least 48×48 pixels. Use a stable URL for search engines, or leave empty for the default favicon.'] as $source) {
    $escaped = str_replace("'", "''", $source);
    $check(substr_count($translations, "'{$escaped}'") >= 2, "favicon UI translation coverage: {$source}");
}
foreach (['Timezone', 'Site Timezone', 'Invalid site timezone.',
    'Controls how local dates and times are entered, displayed, and written to legacy wall-clock fields.',
    'Current site time:', 'Existing timestamps are not shifted when this setting changes.',
    'Leave empty to use the current site time.'] as $source) {
    $escaped = str_replace("'", "''", $source);
    $check(substr_count($translations, "'{$escaped}'") >= 2, "timezone UI translation coverage: {$source}");
}
foreach (['Date Format', 'Time Format', 'Custom:', 'Enter a custom date format below.',
    'Enter a custom time format below.', 'Preview:',
    'Supported date tokens: d, j, m, n, F, M, Y, y, l, D.',
    'Supported time tokens: H, G, h, g, i, s, a, A, T, P.',
    'Use spaces or - . , / : ( ) as separators.',
    'Invalid date format.', 'Invalid time format.', 'Invalid format.'] as $source) {
    $escaped = str_replace("'", "''", $source);
    $check(substr_count($translations, "'{$escaped}'") >= 2, "date/time format translation coverage: {$source}");
}
foreach (['Enable scheduled publishing',
    'Shows Scheduled status and Publish At controls in Article, Page, and Theme Content editors.',
    'Scheduled publishing setup guide', 'A server task is required.',
    'Enabling this setting only enables the editor controls; it does not start the publishing worker.',
    'Configure your server to run this command once every minute:',
    'On shared hosting, create a Cron Job in the hosting control panel and use the command above.',
    'On a VPS or home server, use cron or a systemd timer and run the worker as a user that can read the CMS environment and connect to its database.',
    'If the worker is not running, scheduled content remains safely stored as a draft and will not appear on the public site.',
    'Turning this setting off removes scheduling controls. Existing scheduled items remain queued and can still be published by an active worker.',
    'Scheduled publishing is disabled in Site Settings.'] as $source) {
    $escaped = str_replace("'", "''", $source);
    $check(substr_count($translations, "'{$escaped}'") >= 2, "scheduled publishing translation coverage: {$source}");
}
foreach (['Site URL', 'Site URL cannot be empty.',
    'Site URL must be an absolute HTTP or HTTPS origin without a path, query, fragment, or credentials.',
    'Canonical origin used for redirects, metadata, sitemaps, email links, and security checks. Include the scheme and optional port, with no path.',
    'APP_SITE_URL is active and overrides this database value with %s.',
    'This dashboard is currently accessed from %s.',
    'The canonical Site URL configuration is missing or invalid. Update Site Settings or configure APP_SITE_URL for this deployment.',
    'This dashboard is accessed from %s, but the canonical Site URL is %s. Verify the deployment before following generated links or redirects.',
    'This installation still uses the legacy Site Host setting. Open Site Settings and save a full canonical Site URL.',
    'Open Site Settings'] as $source) {
    $escaped = str_replace("'", "''", $source);
    $check(substr_count($translations, "'{$escaped}'") >= 2, "canonical Site URL translation coverage: {$source}");
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " site settings contract check(s) failed.\n");
    exit(1);
}
echo "Site settings contract passed ({$checks} checks).\n";
