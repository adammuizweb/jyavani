<?php
declare(strict_types=1);

// /adiwira/admin/settings/site.php
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid] = adiwira_require_permission($pdo, 'core.settings.manage', false);

$errors = [];
$success_msg = '';

// dukung query toast lama bila masih ada route lama
$page_toasts = function_exists('adiwira_collect_query_toasts')
    ? adiwira_collect_query_toasts()
    : [];

// dukung flash session bila helper tersedia
if (function_exists('adiwira_flash_pull')) {
    $flash = adiwira_flash_pull();
    if (is_array($flash)) {
        foreach ($flash as $f) {
            $type = isset($f['type']) ? (string)$f['type'] : 'info';
            $text = isset($f['text']) ? (string)$f['text'] : (isset($f['message']) ? (string)$f['message'] : '');
            if ($text !== '') {
                $page_toasts[] = [
                    'type' => $type,
                    'message' => $text,
                ];
            }
        }
    }
}

$current_title = function_exists('settings_get')
    ? (settings_get($pdo, 'site_title', 'My Website') ?? 'My Website')
    : 'My Website';

$current_site_description = function_exists('settings_get')
    ? (settings_get($pdo, 'site_description', '') ?? '')
    : '';

$stored_site_url = function_exists('settings_get') ? trim((string)settings_get($pdo, 'site_url', '')) : '';
$origin_configuration = app_site_origin_configuration($pdo);
$current_site_origin = (string)$origin_configuration['origin'];
$current_site_url = $stored_site_url !== '' ? $stored_site_url : (string)$origin_configuration['origin'];
$environment_site_url = trim((string)(getenv('APP_SITE_URL') ?: ''));
$observed_site_url = app_observed_request_origin();

$current_posts_permalink = function_exists('get_permalink_structure')
    ? get_permalink_structure($pdo, 'post')
    : '/%slug%/';

$current_pages_permalink = function_exists('get_permalink_structure')
    ? get_permalink_structure($pdo, 'page')
    : '/%slug%/';

$current_posts_list_path = function_exists('get_posts_list_path')
    ? get_posts_list_path($pdo)
    : 'artikel';

$current_pages_list_path = function_exists('get_pages_list_path')
    ? get_pages_list_path($pdo)
    : 'halaman';

$current_category_path = function_exists('get_category_path')
    ? get_category_path($pdo)
    : 'category';

$current_site_language = settings_get($pdo, 'site_language', 'en') ?? 'en';
$current_content_language = settings_get($pdo, 'content_default_language', $current_site_language) ?? $current_site_language;
$stored_content_language = $current_content_language;
$current_site_timezone = settings_get($pdo, 'site_timezone', app_timezone_default_id()) ?? app_timezone_default_id();
if (!app_timezone_is_valid($current_site_timezone)) $current_site_timezone = app_timezone_default_id();
$timezone_options = app_timezone_identifiers();
$current_date_format = settings_get($pdo, 'date_format', app_date_format_default()) ?? app_date_format_default();
if (!app_display_format_is_valid($current_date_format, 'date')) $current_date_format = app_date_format_default();
$current_time_format = settings_get($pdo, 'time_format', app_time_format_default()) ?? app_time_format_default();
if (!app_display_format_is_valid($current_time_format, 'time')) $current_time_format = app_time_format_default();
$date_format_presets = app_date_format_presets();
$time_format_presets = app_time_format_presets();
$current_date_format_choice = in_array($current_date_format, $date_format_presets, true) ? $current_date_format : 'custom';
$current_time_format_choice = in_array($current_time_format, $time_format_presets, true) ? $current_time_format : 'custom';
$current_date_format_custom = $current_date_format_choice === 'custom' ? $current_date_format : app_date_format_default();
$current_time_format_custom = $current_time_format_choice === 'custom' ? $current_time_format : app_time_format_default();
$current_content_scheduling_enabled = content_scheduling_enabled($pdo);

$current_og_image = (string)settings_get($pdo, 'default_og_image', '');
$current_favicon_url = settings_get($pdo, 'favicon_url', '') ?? '';
$current_search_engines_enabled = settings_get($pdo, 'search_engines_enabled', '1') !== '0';
$current_search_engine_indexing = settings_get($pdo, 'search_engine_indexing', '1') !== '0';
$current_robots_txt_custom = settings_get($pdo, 'robots_txt_custom', '') ?? '';

$base = ADMIN_BASE_PATH;
$self_url = $base . '/?page=admin/settings/site';

$accessOwner = (authorization_actor($pdo, $uid)['is_site_owner'] ?? false) === true;
$managedMode = $GLOBALS['jy_access_managed'] ?? null;
$accessInput = $_POST['access'] ?? null;
unset($_POST['access']);
$accessError = '';
$accessNext = null;
if ($accessOwner && !$managedMode) {
    require_once dirname(DASH_PATH).'/app/archive_mode.php';
    $accessPath = jy_access_path(dirname(DASH_PATH));
    $accessData = jy_access_read($accessPath);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!adiwira_csrf_validate($token)) {
        $errors[] = __('Invalid CSRF token.');
    }

    if ($accessInput !== null && !$errors) {
        adiwira_require_site_owner($pdo, false);
        try {
            if ($managedMode || !is_array($accessInput)) throw new RuntimeException();
            $accessNext = jy_access_selection($accessData, $accessInput);
        } catch (InvalidArgumentException $e) {
            $accessError = ($accessInput['mode'] ?? '') === 'archive'
                ? __('Check the paths and HTTPS destinations.')
                : __('Passwords must match and contain 12 to 72 bytes.');
        } catch (Throwable $e) {
            $accessError = __('Reload the page and try again.');
        }
    }

    $site_title = trim((string)($_POST['site_title'] ?? ''));
    $site_description = trim((string)($_POST['site_description'] ?? ''));
    $site_url = trim((string)($_POST['site_url'] ?? ''));
    $posts_permalink = trim((string)($_POST['permalink_posts'] ?? '/%slug%/'));
    $pages_permalink = trim((string)($_POST['permalink_pages'] ?? '/%slug%/'));
    $posts_list_path = trim((string)($_POST['posts_list_path'] ?? 'artikel'));
    $pages_list_path = trim((string)($_POST['pages_list_path'] ?? 'halaman'));
    $category_path = trim((string)($_POST['category_path'] ?? 'category'));
    $current_site_language = trim((string)($_POST['site_language'] ?? 'en'));
    $current_content_language = trim((string)($_POST['content_default_language'] ?? $current_site_language));
    $current_site_timezone = trim((string)($_POST['site_timezone'] ?? app_timezone_default_id()));
    $current_date_format_choice = trim((string)($_POST['date_format_choice'] ?? app_date_format_default()));
    $current_time_format_choice = trim((string)($_POST['time_format_choice'] ?? app_time_format_default()));
    $current_date_format_custom = trim((string)($_POST['date_format_custom'] ?? app_date_format_default()));
    $current_time_format_custom = trim((string)($_POST['time_format_custom'] ?? app_time_format_default()));
    $current_date_format = $current_date_format_choice === 'custom' ? $current_date_format_custom : $current_date_format_choice;
    $current_time_format = $current_time_format_choice === 'custom' ? $current_time_format_custom : $current_time_format_choice;
    $current_content_scheduling_enabled = (string)($_POST['content_scheduling_enabled'] ?? '0') === '1';
    if ($current_date_format_choice !== 'custom' && !in_array($current_date_format_choice, $date_format_presets, true)) {
        $current_date_format_custom = $current_date_format;
        $current_date_format_choice = 'custom';
    }
    if ($current_time_format_choice !== 'custom' && !in_array($current_time_format_choice, $time_format_presets, true)) {
        $current_time_format_custom = $current_time_format;
        $current_time_format_choice = 'custom';
    }
    $favicon_url = trim((string)($_POST['favicon_url'] ?? ''));
    $search_engines_enabled = (string)($_POST['search_engines_enabled'] ?? '0') === '1';
    $search_engine_indexing = (string)($_POST['search_engine_indexing'] ?? '0') === '1';
    $robots_txt_custom = is_string($_POST['robots_txt_custom'] ?? null)
        ? (string)$_POST['robots_txt_custom']
        : '';

    // pertahankan nilai input saat validasi gagal
    $current_title = $site_title;
    $current_site_description = $site_description;
    $current_site_url = $site_url;
    $current_posts_permalink = $posts_permalink;
    $current_pages_permalink = $pages_permalink;
    $current_posts_list_path = $posts_list_path;
    $current_pages_list_path = $pages_list_path;
    $current_category_path = $category_path;
    $current_favicon_url = $favicon_url;
    $ogImage = $_POST['default_og_image'] ?? $current_og_image;
    $current_og_image = is_string($ogImage) ? trim($ogImage) : '';
    if (!is_string($ogImage) || strlen($current_og_image) > 2048 ||
        ($current_og_image !== '' && social_image_url($current_og_image, app_site_origin($pdo)) === '')) {
        $errors[] = __('Enter an HTTP or HTTPS image URL or a path starting with a single slash.');
    }
    $current_search_engines_enabled = $search_engines_enabled;
    $current_search_engine_indexing = $search_engine_indexing;
    $current_robots_txt_custom = $robots_txt_custom;

    if ($site_title === '') {
        $errors[] = __('Site title cannot be empty.');
    }

    $normalized_site_url = app_normalize_site_url($site_url);
    if ($site_url === '') {
        $errors[] = __('Site URL cannot be empty.');
    } elseif ($normalized_site_url === null) {
        $errors[] = __('Site URL must be an absolute HTTP or HTTPS origin without a path, query, fragment, or credentials.');
    } else {
        $site_url = $normalized_site_url;
        $current_site_url = $normalized_site_url;
    }

    if ($posts_permalink === '') {
        $errors[] = __('Post permalink cannot be empty.');
    } elseif (!function_exists('validate_permalink_structure') || !validate_permalink_structure($posts_permalink)) {
        $errors[] = __('Post permalink must contain %slug% and may only use tokens: %year%, %monthnum%, %day%, %slug%, %cat%.');
    }

    if ($pages_permalink === '') {
        $errors[] = __('Page permalink cannot be empty.');
    } elseif (!function_exists('validate_permalink_structure') || !validate_permalink_structure($pages_permalink)) {
        $errors[] = __('Page permalink must contain %slug% and may only use tokens: %year%, %monthnum%, %day%, %slug%, %cat%.');
    }

    if ($posts_list_path !== '' && !preg_match('/^[a-z0-9_\/-]+$/', $posts_list_path)) {
        $errors[] = __('Posts list path may only contain lowercase letters, numbers, slashes, underscores, and hyphens.');
    }

    if ($pages_list_path !== '' && !preg_match('/^[a-z0-9_\/-]+$/', $pages_list_path)) {
        $errors[] = __('Pages list path may only contain lowercase letters, numbers, slashes, underscores, and hyphens.');
    }

    if ($category_path !== '' && !preg_match('/^[a-z0-9_\/-]+$/', $category_path)) {
        $errors[] = __('Category path may only contain lowercase letters, numbers, slashes, underscores, and hyphens.');
    }
    if (function_exists('settings_favicon_url_validation_error')) {
        $faviconError = settings_favicon_url_validation_error($favicon_url);
        if ($faviconError !== null) $errors[] = __($faviconError);
    }
    if (function_exists('settings_robots_txt_validation_error')) {
        $robotsError = settings_robots_txt_validation_error($robots_txt_custom);
        if ($robotsError !== null) $errors[] = __($robotsError);
    }
    foreach ([$posts_list_path, $pages_list_path, $category_path] as $publicBase) {
        if ($publicBase !== '' && function_exists('content_route_conflicts_with_setting_path')
            && content_route_conflicts_with_setting_path($pdo, $publicBase, true)) {
            $errors[] = __('Path conflicts with an existing content route.');
            break;
        }
    }

    if (!in_array($current_site_language, get_supported_locales(), true)) {
        $current_site_language = 'en';
    }
    if (!in_array($current_content_language, get_supported_locales(), true)) {
        $current_content_language = $current_site_language;
    }
    if (!app_timezone_is_valid($current_site_timezone)) {
        $errors[] = __('Invalid site timezone.');
    }
    $dateFormatError = app_display_format_validation_error($current_date_format, 'date');
    if ($dateFormatError !== null) $errors[] = __($dateFormatError);
    $timeFormatError = app_display_format_validation_error($current_time_format, 'time');
    if ($timeFormatError !== null) $errors[] = __($timeFormatError);

    $filteredErrors = apply_filters('site_settings_validation_errors', $errors, $pdo, $_POST, [
        'stored_content_default_language' => $stored_content_language,
        'content_default_language' => $current_content_language,
    ]);
    if (is_array($filteredErrors)) {
        $filteredErrors = array_values(array_filter($filteredErrors, 'is_string'));
        $errors = array_values(array_unique(array_merge($errors, $filteredErrors)));
    } else {
        $errors[] = __('Site settings validation failed.');
    }

    if ($accessError !== '') $errors[] = $accessError;
    if (!$errors) {
        $accessWritten = false;
        $writingAccess = false;
        try {
            $pdo->beginTransaction();
            $before = audit_settings_snapshot($pdo, 'site');
            $ok1 = settings_set($pdo, 'site_title', $site_title, 1);
            $ok2 = settings_set($pdo, 'site_url', $site_url, 1);
            $ok3 = function_exists('set_permalink_structure')
                ? (set_permalink_structure($pdo, 'post', $posts_permalink) && set_permalink_structure($pdo, 'page', $pages_permalink))
                : true;
            $ok4 = settings_set($pdo, 'posts_list_path', $posts_list_path, 1);
            $ok5 = settings_set($pdo, 'pages_list_path', $pages_list_path, 1);
            $ok6 = settings_set($pdo, 'category_path', $category_path, 1);
            $enable_custom_meta = (string)($_POST['enable_custom_meta'] ?? '0') === '1' ? '1' : '0';
            $ok7  = settings_set($pdo, 'site_language', $current_site_language, 1);
            $ok8  = settings_set($pdo, 'favicon_url', $favicon_url, 1);
            $okImage = settings_set($pdo, 'default_og_image', $current_og_image, 1);
            $ok9  = settings_set($pdo, 'enable_custom_meta', $enable_custom_meta, 1);
            $ok10 = settings_set($pdo, 'content_default_language', $current_content_language, 1);
            $ok11 = settings_set($pdo, 'site_description', $site_description, 1);
            $ok12 = settings_set($pdo, 'search_engines_enabled', $search_engines_enabled ? '1' : '0', 1);
            $ok13 = settings_set($pdo, 'search_engine_indexing', $search_engine_indexing ? '1' : '0', 1);
            $ok14 = settings_set($pdo, 'robots_txt_custom', site_robots_txt_normalize($robots_txt_custom), 1);
            $ok15 = settings_set($pdo, 'site_timezone', $current_site_timezone, 1);
            $ok16 = settings_set($pdo, 'date_format', $current_date_format, 1);
            $ok17 = settings_set($pdo, 'time_format', $current_time_format, 1);
            $ok18 = settings_set($pdo, 'content_scheduling_enabled', $current_content_scheduling_enabled ? '1' : '0', 1);

            if (!($ok1 && $ok2 && $ok3 && $ok4 && $ok5 && $ok6 && $ok7 && $ok8 && $ok9 && $ok10 && $ok11 && $ok12 && $ok13 && $ok14 && $ok15 && $ok16 && $ok17 && $ok18 && $okImage)) {
                throw new RuntimeException('Site settings write failed.');
            }
            $operation = audit_log_operation_id();
            audit_editor_change($pdo, $uid, 'site', 'settings', $before, audit_settings_snapshot($pdo, 'site'), $operation);
            if ($accessNext !== null && $accessNext !== $accessData) {
                audit_editor_change($pdo, $uid, 'site_access', 'access', $accessData, $accessNext, $operation);
                $writingAccess = true;
                jy_access_save($accessPath, $accessData, $accessNext);
                $accessWritten = true;
                $writingAccess = false;
            }
            if (!$pdo->commit()) throw new RuntimeException('Site settings commit failed.');
            if ($accessWritten) {
                $accessData = $accessNext;
                $self_url .= '&section=access#access';
            }
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            unset($GLOBALS['__jy_settings_autoload_cache']);
            if ($accessWritten) {
                try {
                    // Compare before restoring so a concurrent edit is never overwritten.
                    jy_access_save($accessPath, $accessNext, $accessData);
                } catch (Throwable $restoreError) {
                    error_log('[site-settings] Unable to restore access settings after failed commit.');
                    $writingAccess = true;
                }
            }
            error_log('[site-settings] ' . get_class($error));
            if ($writingAccess) {
                $errors[] = $accessError = __('Could not save access settings. Check private storage permissions.');
            } else {
                $errors[] = __('Failed to save settings.');
            }
        }
        if (!$errors) {
            app_time_bootstrap($pdo);
            do_action('site_settings_after_save', $pdo, $_POST);
            if (function_exists('adiwira_redirect_with_flash')) {
                adiwira_redirect_with_flash($self_url, 'success', __('Site settings saved successfully.'));
                exit;
            }

            $success_msg = __('Site settings saved successfully.');
        }
    }
}

// fallback inline bila sistem toast tidak tersedia
$show_inline_success = ($success_msg !== '' && !function_exists('adiwira_bootstrap_toasts_script'));
$show_inline_errors  = (!empty($errors) && !function_exists('adiwira_bootstrap_toasts_script'));
?>

<section class="adam-card settings-card">
  <h2 class="edit-heading"><?=_e('Site Settings')?></h2>

  <?php if ($show_inline_success): ?>
    <div class="adam-success" style="margin:10px 0;">
      <?= svg_ico('circle-check') ?> <?= htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <?php if ($show_inline_errors): ?>
    <div class="adam-error" style="margin:10px 0;">
      <ul>
        <?php foreach ($errors as $e): ?>
          <li><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <form method="post" action="<?=h($base.'/?page=admin/settings/site')?>" novalidate id="site-settings-form" data-unsaved-guard data-unsaved-floating-save<?= ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors) ? ' data-unsaved-guard-initial-dirty' : '' ?>>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

    <!-- General -->
    <div class="settings-section settings-section--general" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('globe') ?> <?=_e('General')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">

        <div class="form-group">
          <label for="site_title"><?=_e('Site Title (default)')?></label>
          <input type="text" name="site_title" id="site_title"
            value="<?= htmlspecialchars($current_title, ENT_QUOTES, 'UTF-8') ?>"
            class="inp inp-w100">
        </div>

        <div class="form-group">
          <label for="site_description"><?=_e('Site Description')?></label>
          <textarea name="site_description" id="site_description" rows="3"
            class="inp inp-w100"
            placeholder="<?=_e('Short description used for meta tags and SEO.')?>"><?= htmlspecialchars($current_site_description, ENT_QUOTES, 'UTF-8') ?></textarea>
          <span class="field-note"><?=_e('Used as fallback for meta description on homepage and other non-article pages.')?></span>
        </div>

        <?php do_action('site_settings_after_general', $pdo); ?>

        <div class="form-group">
          <label for="site_url"><?=_e('Site URL')?></label>
          <input type="url" name="site_url" id="site_url"
            value="<?= htmlspecialchars($current_site_url, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="https://example.com"
            class="inp inp-w100">
          <span class="field-note"><?=_e('Canonical origin used for redirects, metadata, sitemaps, email links, and security checks. Include the scheme and optional port, with no path.')?></span>
          <?php if ($environment_site_url !== ''): ?>
            <span class="field-note"><?=h(sprintf(__('APP_SITE_URL is active and overrides this database value with %s.'), (string)$origin_configuration['origin']))?></span>
          <?php endif; ?>
          <?php if ($observed_site_url !== null && !hash_equals((string)$origin_configuration['origin'], $observed_site_url)): ?>
            <span class="field-note"><?=h(sprintf(__('This dashboard is currently accessed from %s.'), $observed_site_url))?></span>
          <?php endif; ?>
        </div>

      </div>
    </div>

    <!-- Timezone -->
    <div class="settings-section settings-section--timezone" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('timer') ?> <?=_e('Timezone')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">
        <div class="form-group">
          <label for="site_timezone"><?=_e('Site Timezone')?></label>
          <select name="site_timezone" id="site_timezone" class="inp inp-w100">
            <?php foreach ($timezone_options as $timezone_id):
              $timezone = new DateTimeZone($timezone_id);
              $offset = (new DateTimeImmutable('now', $timezone))->format('P');
            ?>
              <option value="<?= h($timezone_id) ?>"<?= $current_site_timezone === $timezone_id ? ' selected' : '' ?>><?= h('(UTC' . $offset . ') ' . $timezone_id) ?></option>
            <?php endforeach; ?>
          </select>
          <span class="field-note"><?=_e('Controls how local dates and times are entered, displayed, and written to legacy wall-clock fields.')?></span>
          <span class="field-note"><?=_e('Current site time:')?> <strong><?= h((new DateTimeImmutable('now', new DateTimeZone(app_timezone_is_valid($current_site_timezone) ? $current_site_timezone : app_timezone_default_id())))->format('Y-m-d H:i:s T')) ?></strong></span>
          <span class="field-note"><?=_e('Existing timestamps are not shifted when this setting changes.')?></span>
        </div>

        <?php
          $formatPreviewNow = new DateTimeImmutable('now', new DateTimeZone(app_timezone_is_valid($current_site_timezone) ? $current_site_timezone : app_timezone_default_id()));
        ?>
        <div class="form-group">
          <label for="date-format-choice"><?=_e('Date Format')?></label>
          <select name="date_format_choice" id="date-format-choice" class="inp inp-w100">
            <?php foreach ($date_format_presets as $format): ?>
              <option value="<?= h($format) ?>"<?= $current_date_format_choice === $format ? ' selected' : '' ?>><?= h(app_display_format($formatPreviewNow, $format) . ' - ' . $format) ?></option>
            <?php endforeach; ?>
            <option value="custom"<?= $current_date_format_choice === 'custom' ? ' selected' : '' ?>><?=_e('Custom:')?></option>
          </select>
          <div data-format-custom="date"<?= $current_date_format_choice === 'custom' ? '' : ' hidden' ?>>
            <input type="text" name="date_format_custom" value="<?= h($current_date_format_custom) ?>" maxlength="64" class="inp inp-w100" style="margin-top:.65rem;font-family:monospace;">
            <span class="field-note"><?=_e('Enter a custom date format below.')?></span>
          </div>
          <span class="field-note"><?=_e('Preview:')?> <strong id="date-format-preview"><?= h(app_display_format_is_valid($current_date_format, 'date') ? app_display_format($formatPreviewNow, $current_date_format) : '') ?></strong></span>
          <span class="field-note"><?=_e('Supported date tokens: d, j, m, n, F, M, Y, y, l, D.')?></span>
          <span class="field-note"><?=_e('Use spaces or - . , / : ( ) as separators.')?></span>
        </div>

        <div class="form-group">
          <label for="time-format-choice"><?=_e('Time Format')?></label>
          <select name="time_format_choice" id="time-format-choice" class="inp inp-w100">
            <?php foreach ($time_format_presets as $format): ?>
              <option value="<?= h($format) ?>"<?= $current_time_format_choice === $format ? ' selected' : '' ?>><?= h(app_display_format($formatPreviewNow, $format) . ' - ' . $format) ?></option>
            <?php endforeach; ?>
            <option value="custom"<?= $current_time_format_choice === 'custom' ? ' selected' : '' ?>><?=_e('Custom:')?></option>
          </select>
          <div data-format-custom="time"<?= $current_time_format_choice === 'custom' ? '' : ' hidden' ?>>
            <input type="text" name="time_format_custom" value="<?= h($current_time_format_custom) ?>" maxlength="64" class="inp inp-w100" style="margin-top:.65rem;font-family:monospace;">
            <span class="field-note"><?=_e('Enter a custom time format below.')?></span>
          </div>
          <span class="field-note"><?=_e('Preview:')?> <strong id="time-format-preview"><?= h(app_display_format_is_valid($current_time_format, 'time') ? app_display_format($formatPreviewNow, $current_time_format) : '') ?></strong></span>
          <span class="field-note"><?=_e('Supported time tokens: H, G, h, g, i, s, a, A, T, P.')?></span>
          <span class="field-note"><?=_e('Use spaces or - . , / : ( ) as separators.')?></span>
        </div>

        <div class="metatags-card content-scheduling-card">
          <div class="metatags-row">
            <div class="metatags-info">
              <label class="metatags-label" for="content_scheduling_enabled"><?=_e('Enable scheduled publishing')?></label>
              <p class="metatags-desc"><?=_e('Shows Scheduled status and Publish At controls in Article, Page, and Theme Content editors.')?></p>
            </div>
            <label class="metatags-toggle">
              <input type="hidden" name="content_scheduling_enabled" value="0">
              <input type="checkbox" name="content_scheduling_enabled" id="content_scheduling_enabled" value="1"<?= $current_content_scheduling_enabled ? ' checked' : '' ?>>
              <span class="slider"></span>
            </label>
          </div>
        </div>

        <details class="settings-details content-scheduling-guide" style="margin-top:.75rem">
          <summary><?=_e('Scheduled publishing setup guide')?></summary>
          <div class="inner">
            <p><strong><?=_e('A server task is required.')?></strong> <?=_e('Enabling this setting only enables the editor controls; it does not start the publishing worker.')?></p>
            <p><?=_e('Configure your server to run this command once every minute:')?></p>
            <p><code><?= h('php ' . dirname(__DIR__, 3) . '/tools/publish-scheduled.php') ?></code></p>
            <ul>
              <li><?=_e('On shared hosting, create a Cron Job in the hosting control panel and use the command above.')?></li>
              <li><?=_e('On a VPS or home server, use cron or a systemd timer and run the worker as a user that can read the CMS environment and connect to its database.')?></li>
              <li><?=_e('If the worker is not running, scheduled content remains safely stored as a draft and will not appear on the public site.')?></li>
              <li><?=_e('Turning this setting off removes scheduling controls. Existing scheduled items remain queued and can still be published by an active worker.')?></li>
            </ul>
          </div>
        </details>
      </div>
    </div>

    <!-- Custom Permalink -->
    <div class="settings-section settings-section--permalink" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('link') ?> <?=_e('Custom Permalink')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">

        <details class="settings-details">
          <summary><?=_e('How permalinks work? (click for details)')?></summary>
          <div class="inner">

            <p><strong><?=_e('Available tokens for Posts:')?></strong></p>
            <table class="settings-table">
              <tr><td>%slug%</td><td><?=_e('The post\'s own slug (required)')?></td></tr>
              <tr><td>%year%</td><td><?=_e('Publication year (4 digits, e.g. 2026)')?></td></tr>
              <tr><td>%monthnum%</td><td><?=_e('Publication month (2 digits, e.g. 06)')?></td></tr>
              <tr><td>%day%</td><td><?=_e('Publication day (2 digits, e.g. 02)')?></td></tr>
              <tr><td>%cat%</td><td><?=_e('Slug of the <strong>parent category</strong> (top-level ancestor, not full child path). Empty if no category.')?></td></tr>
            </table>

            <p><strong><?=_e('Example Post structures:')?></strong></p>
            <table class="settings-table">
              <tr><td>/%slug%/</td><td><?=_e('Standard')?> &mdash; <code>/los-geht/</code></td></tr>
              <tr><td>/%year%/%slug%/</td><td><?=_e('Date-based')?> &mdash; <code>/2026/los-geht/</code></td></tr>
              <tr><td>/%year%/%monthnum%/%slug%/</td><td><?=_e('Date + month')?> &mdash; <code>/2026/06/los-geht/</code></td></tr>
              <tr><td>/%cat%/%slug%/</td><td><?=_e('Category + slug')?> &mdash; <code>/berita/los-geht/</code></td></tr>
              <tr><td>/%cat%/%year%/%slug%/</td><td><?=_e('Category + date')?> &mdash; <code>/berita/2026/los-geht/</code></td></tr>
              <tr><td>/blog/%slug%/</td><td><?=_e('Static prefix')?> &mdash; <code>/blog/los-geht/</code></td></tr>
            </table>

            <p><strong><?=_e('Important notes:')?></strong></p>
            <ul>
              <li><?=_e('Structure <strong>must start with <code>/</code></strong> and contain <code>%slug%</code>.')?></li>
              <li><?=_e('If the structure contains <code>%year%</code>, the path with a year in the first segment (e.g. <code>/2026/</code>) will be treated as <strong>archive year</strong>, not a category.')?></li>
              <li><?=_e('The <code>%cat%</code> token is for Posts only, not Pages.')?></li>
              <li><?=_e('If <code>%cat%</code> is used but the post has no category, the token will be removed (URL becomes <code>//slug/</code> &rarr; normalized to <code>/slug/</code>).')?></li>
              <li><?=_e('If there is a slug conflict between a post and a category, <strong>the post wins</strong> (post is always checked first).')?></li>
            </ul>

            <hr class="settings-hr" style="margin:.6rem 0;">

            <p><strong><?=_e('Post &amp; Page List:')?></strong></p>
            <p><?=_e('Path prefix for listing pages (index). If left empty, listing pages are not available (404). Example: <code>artikel</code> &rarr; <code>/artikel/</code>, <code>blog</code> &rarr; <code>/blog/</code>.')?></p>

            <hr class="settings-hr" style="margin:.6rem 0;">

            <p><strong><?=_e('Category path:')?></strong></p>
            <p>
              <?=_e('Prefix for all category pages. Default <code>category</code> &rarr; <code>/category/slug/</code>. If left empty, categories are accessible <strong>directly at root</strong> &rarr; <code>/slug/</code> (without prefix). The category index (listing all categories) is not available when the prefix is empty. To configure this together with the <code>%cat%</code> token in posts, ensure the category path is empty so post URLs like <code>/category-slug/post-slug/</code> can work.')?>
            </p>

          </div>
        </details>

        <div class="form-group">
          <label for="permalink_posts"><?=_e('Post permalink structure')?></label>
          <div class="permalink-builder">
            <span class="permalink-prefix"><?= htmlspecialchars($current_site_origin, ENT_QUOTES, 'UTF-8') ?>/</span>
            <input type="text" name="permalink_posts" id="permalink_posts"
              value="<?= htmlspecialchars($current_posts_permalink, ENT_QUOTES, 'UTF-8') ?>"
              placeholder="/%slug%/"
              class="permalink-input">
          </div>
          <div class="permalink-example" id="permalink-posts-example">
            → <?= htmlspecialchars($current_site_origin, ENT_QUOTES, 'UTF-8') ?><span class="example-path"><?= htmlspecialchars($current_posts_permalink === '/%slug%/' ? '/sample-post/' : str_replace('%slug%', 'sample-post', $current_posts_permalink), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
        </div>

        <div class="form-group">
          <label for="permalink_pages"><?=_e('Page permalink structure')?></label>
          <div class="permalink-builder">
            <span class="permalink-prefix"><?= htmlspecialchars($current_site_origin, ENT_QUOTES, 'UTF-8') ?>/</span>
            <input type="text" name="permalink_pages" id="permalink_pages"
              value="<?= htmlspecialchars($current_pages_permalink, ENT_QUOTES, 'UTF-8') ?>"
              placeholder="/%slug%/"
              class="permalink-input">
          </div>
          <div class="permalink-example" id="permalink-pages-example">
            → <?= htmlspecialchars($current_site_origin, ENT_QUOTES, 'UTF-8') ?><span class="example-path"><?= htmlspecialchars($current_pages_permalink === '/%slug%/' ? '/sample-page/' : str_replace('%slug%', 'sample-page', $current_pages_permalink), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
        </div>

      </div>
    </div>

    <!-- Post & Page List -->
    <div class="settings-section settings-section--postlist" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('file-text') ?> <?=_e('Post & Page List')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">

        <p class="settings-desc">
          <?=_e('Path prefix for the post and page listing pages. Leave empty to disable.')?>
        </p>

        <div class="form-group">
          <label for="posts_list_path"><?=_e('Posts list path')?></label>
          <input type="text" name="posts_list_path" id="posts_list_path"
            value="<?= htmlspecialchars($current_posts_list_path, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="<?=__('artikel')?>"
            class="inp inp-w100" style="font-family:monospace;">
          <span class="field-note"><?=_e('Leave empty to disable the posts list page.')?></span>
        </div>

        <div class="form-group">
          <label for="pages_list_path"><?=_e('Pages list path')?></label>
          <input type="text" name="pages_list_path" id="pages_list_path"
            value="<?= htmlspecialchars($current_pages_list_path, ENT_QUOTES, 'UTF-8') ?>"
            placeholder="<?=__('halaman')?>"
            class="inp inp-w100" style="font-family:monospace;">
          <span class="field-note"><?=_e('Leave empty to disable the pages list page.')?></span>
        </div>

        <?php do_action('site_settings_after_collection_paths', $pdo, $_POST); ?>

      </div>
    </div>

    <!-- Categories -->
    <div class="settings-section settings-section--categories" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('folder') ?> <?=_e('Categories')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">

        <div class="form-group">
          <label for="category_path"><?=_e('Category path')?></label>
          <div class="permalink-builder">
            <span class="permalink-prefix"><?= htmlspecialchars($current_site_origin, ENT_QUOTES, 'UTF-8') ?>/</span>
            <input type="text" name="category_path" id="category_path"
              value="<?= htmlspecialchars($current_category_path, ENT_QUOTES, 'UTF-8') ?>"
              placeholder="category"
              class="permalink-input">
            <span class="permalink-suffix">/slug/</span>
          </div>
          <span class="field-note"><?=_e('Leave empty to disable categories entirely.')?></span>
        </div>

      </div>
    </div>

    <!-- Favicon -->
    <div class="settings-section settings-section--favicon" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('image') ?> <?=_e('Favicon')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">

        <div class="form-group">
          <label for="favicon-url-input"><?=_e('Custom Favicon URL')?></label>
          <div class="thumb-row">
            <input type="text" name="favicon_url" id="favicon-url-input"
              value="<?= htmlspecialchars($current_favicon_url, ENT_QUOTES, 'UTF-8') ?>"
              placeholder="/static/img/favicon/favicon.ico"
              class="inp" style="flex:1;min-width:140px;">
            <button type="button" id="btn-favicon-gallery" class="thumb-gallery-btn">
              <?= svg_ico('image', '', ['style' => 'width:14px;height:14px']) ?> <?=_e('Gallery')?>
            </button>
            <button type="button" id="favicon-clear" class="thumb-clear-btn">&times;</button>
          </div>
          <div id="favicon-preview" style="margin-top:.6rem;">
            <?php if ($current_favicon_url !== ''): ?>
              <img src="<?= htmlspecialchars($current_favicon_url, ENT_QUOTES, 'UTF-8') ?>" alt="favicon preview" class="settings-favicon-preview">
            <?php endif; ?>
          </div>
          <span class="field-note"><?=_e('Use a square (1:1) PNG, ICO, or SVG at least 48×48 pixels. Use a stable URL for search engines, or leave empty for the default favicon.')?></span>
        </div>

      </div>
    </div>

    <?php if ($accessOwner) require dirname(DASH_PATH).'/app/access_form.php'; ?>

    <!-- Search Engines -->
    <div class="settings-section settings-section--search-engines" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('search') ?> <?=_e('Search Engines')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">
        <div class="metatags-card">
          <div class="metatags-row">
            <div class="metatags-info">
              <label class="metatags-label" for="search_engines_enabled"><?=_e('Enable Core search engine controls')?></label>
              <p class="metatags-desc"><?=_e('When disabled, Core omits robots directives and leaves /robots.txt available to a physical file or plugin route.')?></p>
            </div>
            <label class="metatags-toggle">
              <input type="hidden" name="search_engines_enabled" value="0">
              <input type="checkbox" name="search_engines_enabled" id="search_engines_enabled" value="1"<?= $current_search_engines_enabled ? ' checked' : '' ?>>
              <span class="slider"></span>
            </label>
          </div>
        </div>

        <div id="search-engine-controls"<?= $current_search_engines_enabled ? '' : ' hidden' ?>>
          <div class="form-group" style="margin-top:1rem;">
            <label><?=_e('Indexing policy')?></label>
            <div class="search-policy-options">
              <label class="search-policy-option">
                <input type="radio" class="adam-choice" name="search_engine_indexing" value="1"<?= $current_search_engine_indexing ? ' checked' : '' ?>>
                <span><strong><?=_e('Allow Index')?></strong><small><?=_e('Publishes index,follow and an allow-crawling fallback.')?></small></span>
              </label>
              <label class="search-policy-option">
                <input type="radio" class="adam-choice" name="search_engine_indexing" value="0"<?= $current_search_engine_indexing ? '' : ' checked' ?>>
                <span><strong><?=_e('Disallow Crawling')?></strong><small><?=_e('Publishes noindex,nofollow and a disallow-crawling fallback.')?></small></span>
              </label>
            </div>
          </div>

          <div class="form-group" style="margin-top:1rem;">
          <label for="robots_txt_custom"><?=_e('Custom robots.txt rules')?></label>
          <textarea name="robots_txt_custom" id="robots_txt_custom" rows="8" maxlength="16384"
            class="inp inp-w100" style="font-family:monospace;"
            placeholder="User-agent: *&#10;Allow: /&#10;Sitemap: <?= htmlspecialchars($current_site_origin, ENT_QUOTES, 'UTF-8') ?>/sitemap.xml"><?= htmlspecialchars($current_robots_txt_custom, ENT_QUOTES, 'UTF-8') ?></textarea>
          <span class="field-note"><?=_e('Leave empty to generate the fallback for the selected policy. Custom rules take precedence over that fallback, while the policy still controls the robots meta tag.')?></span>
          <span class="field-note"><?=_e('Custom rules are preserved when the controls or policy change. A preset replaces only an empty or unchanged default template.')?></span>
          <span class="field-note"><?=_e('robots.txt guides cooperative crawlers and is not an access-control mechanism.')?></span>
          <a href="/robots.txt" target="_blank" rel="noopener" class="field-note" style="display:inline-block;margin-top:.4rem;"><?=_e('View robots.txt')?></a>
          </div>
        </div>
      </div>
    </div>

    <!-- Meta Tags -->
    <div class="settings-section settings-section--metatags" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('tag') ?> <?=_e('Meta Tags')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">
        <div class="metatags-card">
          <label class="metatags-label" for="default_og_image"><?= _e('Default social image (Open Graph)') ?></label>
          <input class="inp inp-w100" type="text" name="default_og_image" id="default_og_image"
                 maxlength="2048" aria-describedby="og-image-hint"
                 value="<?= htmlspecialchars($current_og_image, ENT_QUOTES, 'UTF-8') ?>">
          <p class="metatags-desc" id="og-image-hint"><?= _e('Used when a post has no image. Enter a public image URL or a path starting with /. Recommended size is 1200 × 630 px.') ?></p>
        </div>
        <div class="metatags-card">
          <div class="metatags-row">
            <div class="metatags-info">
              <span class="metatags-label"><?=_e('Custom Meta Description')?></span>
              <p class="metatags-desc"><?=_e('When enabled, editors can set a custom meta description per post/page. Falls back to auto-generated excerpt (160 chars) if empty.')?></p>
            </div>
            <label class="metatags-toggle">
              <input type="hidden" name="enable_custom_meta" value="0">
              <input type="checkbox" name="enable_custom_meta" id="enable_custom_meta" value="1"<?= settings_get($pdo, 'enable_custom_meta', '0') === '1' ? ' checked' : '' ?>>
              <span class="slider"></span>
            </label>
          </div>
        </div>
      </div>
    </div>

    <!-- Language -->
    <div class="settings-section settings-section--language" data-open="1">
      <button type="button" class="settings-section-toggle" aria-expanded="true">
        <?= svg_ico('book-open') ?> <?=_e('Language')?>
        <span class="chevron">▸</span>
      </button>
      <div class="settings-section-body">

        <div class="form-group">
          <label for="site_language"><?=_e('Site Language')?></label>
          <select name="site_language" id="site_language" class="inp inp-w100">
            <option value="en" <?=$current_site_language==='en'?'selected':''?>><?=_e('English')?></option>
            <option value="id" <?=$current_site_language==='id'?'selected':''?>><?=_e('Indonesian')?></option>
            <option value="de" <?=$current_site_language==='de'?'selected':''?>><?=_e('German')?></option>
          </select>
        </div>

        <div class="form-group">
          <label for="content_default_language"><?=_e('Content Default Language')?></label>
          <select name="content_default_language" id="content_default_language" class="inp inp-w100">
            <option value="en" <?=$current_content_language==='en'?'selected':''?>><?=_e('English')?></option>
            <option value="id" <?=$current_content_language==='id'?'selected':''?>><?=_e('Indonesian')?></option>
            <option value="de" <?=$current_content_language==='de'?'selected':''?>><?=_e('German')?></option>
          </select>
          <div style="font-size:12px;color:var(--adam-muted);margin-top:4px"><?=_e('Default language for posts/pages. The Site Language above controls the admin dashboard.')?></div>
        </div>

      </div>
    </div>

    <div class="settings-floating-actions">
      <span class="settings-floating-save-tip" data-unsaved-clean-title="<?= e(__('No changes to save')) ?>"><button type="submit" class="adam-button settings-floating-save"><?= svg_ico('save') ?> <?=_e('Save')?></button></span>
      <a class="adam-cancle settings-floating-back" href="<?= ADMIN_BASE_PATH ?>/?page=admin/settings/index"><?= svg_ico('arrow-left') ?> <?=_e('Back')?></a>
    </div>
  </form>
</section>

<script src="/static/js/add/modal-helpers.js"></script>
<script src="/static/js/add/media-selector.js"></script>
<script>
(function(){
  var enabled = document.getElementById('search_engines_enabled');
  var controls = document.getElementById('search-engine-controls');
  var textarea = document.getElementById('robots_txt_custom');
  var policies = document.querySelectorAll('input[name="search_engine_indexing"]');
  var allowTemplate = <?= json_encode("User-agent: *\nAllow: /\nSitemap: " . $current_site_origin . "/sitemap.xml\n", JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var disallowTemplate = "User-agent: *\nDisallow: /\n";

  function normalized(value) {
    return String(value || '').replace(/\r\n?/g, '\n').trim();
  }

  function refreshVisibility() {
    if (controls && enabled) controls.hidden = !enabled.checked;
  }

  function applyPreset(event) {
    if (!textarea) return;
    var current = normalized(textarea.value);
    if (current !== '' && current !== normalized(allowTemplate) && current !== normalized(disallowTemplate)) return;
    textarea.value = event.currentTarget.value === '1' ? allowTemplate : disallowTemplate;
  }

  if (enabled) enabled.addEventListener('change', refreshVisibility);
  Array.prototype.forEach.call(policies, function(policy){ policy.addEventListener('click', applyPreset); });
  refreshVisibility();
})();
</script>
<script>
(function(){
  var input = document.getElementById('favicon-url-input');
  var preview = document.getElementById('favicon-preview');
  var clearBtn = document.getElementById('favicon-clear');
  var galleryBtn = document.getElementById('btn-favicon-gallery');

  if (galleryBtn && input) {
    galleryBtn.addEventListener('click', function(){
      openMediaSelector({ url: ADMIN_PATH + '/admin/modal_img/list_modal.php?embedded=1' })
        .then(function(detail){
          var m = (typeof normalizeMedia === 'function')
            ? normalizeMedia(detail)
            : (detail || null);
          if (!m || !m.url) return;
          input.value = m.url;
          input.dispatchEvent(new Event('input', { bubbles: true }));
          input.dispatchEvent(new Event('change', { bubbles: true }));
          if (preview) {
            preview.innerHTML = '<img src="' + m.url.replace(/&/g,'&amp;').replace(/"/g,'&quot;') + '" alt="favicon preview" class="settings-favicon-preview">';
          }
        });
    });
  }

  if (clearBtn && input) {
    clearBtn.addEventListener('click', function(){
      input.value = '';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
      if (preview) preview.innerHTML = '';
    });
  }
})();
</script>
<script>
(function(){
  var tokenValues = <?= json_encode(array_combine(
      str_split('djmnFMYylDHGhgisaATP'),
      array_map(static fn(string $token): string => app_display_format($formatPreviewNow, $token), str_split('djmnFMYylDHGhgisaATP'))
    ), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var separatorPattern = /^[ .,/():-]*$/;

  function bindFormatPreview(kind, tokens) {
    var choice = document.querySelector('select[name="' + kind + '_format_choice"]');
    var custom = document.querySelector('input[name="' + kind + '_format_custom"]');
    var customWrap = document.querySelector('[data-format-custom="' + kind + '"]');
    var preview = document.getElementById(kind + '-format-preview');
    if (!choice || !custom || !customWrap || !preview) return;

    function refresh() {
      var isCustom = choice.value === 'custom';
      customWrap.hidden = !isCustom;
      custom.disabled = !isCustom;
      var format = isCustom ? custom.value : choice.value;
      var output = '';
      var valid = format.length > 0 && format.length <= 64;
      for (var index = 0; valid && index < format.length; index++) {
        var character = format.charAt(index);
        if (tokens.indexOf(character) !== -1) output += tokenValues[character];
        else if (separatorPattern.test(character)) output += character;
        else valid = false;
      }
      preview.textContent = valid ? output : <?= json_encode(__('Invalid format.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    }

    choice.addEventListener('change', refresh);
    custom.addEventListener('input', refresh);
    refresh();
  }

  bindFormatPreview('date', 'djmnFMYylD');
  bindFormatPreview('time', 'HGhgisaATP');
})();
</script>
<script>
(function(){
  function updatePermalinkExample(inputId, exampleId) {
    var input = document.getElementById(inputId);
    var example = document.getElementById(exampleId);
    if (!input || !example) return;
    var pathSpan = example.querySelector('.example-path');

    function refresh() {
      var val = input.value || '';
      var exampleUrl = val.replace(/%slug%/g, inputId === 'permalink_posts' ? 'sample-post' : 'sample-page');
      if (pathSpan) pathSpan.textContent = exampleUrl;
    }

    input.addEventListener('input', refresh);
    input.addEventListener('change', refresh);
  }

  updatePermalinkExample('permalink_posts', 'permalink-posts-example');
  updatePermalinkExample('permalink_pages', 'permalink-pages-example');
})();
</script>
<script>
(function(){
  var sections = document.querySelectorAll('.settings-section[data-open]');
  Array.prototype.forEach.call(sections, function(section){
    var toggle = section.querySelector('.settings-section-toggle');
    var body = section.querySelector('.settings-section-body');
    if (!toggle || !body) return;

    var isOpen = section.getAttribute('data-open') === '1';
    body.hidden = !isOpen;
    toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

    toggle.addEventListener('click', function(){
      var open = section.getAttribute('data-open') === '1';
      var newOpen = open ? '0' : '1';
      section.setAttribute('data-open', newOpen);
      body.hidden = !(newOpen === '1');
      toggle.setAttribute('aria-expanded', newOpen === '1' ? 'true' : 'false');
    });
  });
})();
</script>
<?php
if (function_exists('adiwira_bootstrap_toasts_script')) {
    $toast_items = $page_toasts;

    if ($success_msg !== '') {
        $toast_items[] = [
            'type' => 'success',
            'message' => $success_msg,
        ];
    }

    foreach ($errors as $msg) {
        $toast_items[] = [
            'type' => 'error',
            'message' => (string)$msg,
        ];
    }

    if (!empty($toast_items)) {
        echo adiwira_bootstrap_toasts_script($toast_items);
    }
}
?>
