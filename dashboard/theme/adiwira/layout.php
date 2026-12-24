<?php
// /adiwira/theme/adiwira/layout.php
// Layout hanya boleh dimuat dari index.php (DASHBOARD_CONTEXT)
if (!defined('DASHBOARD_CONTEXT')) {
    http_response_code(404);
    require FRONTEND_404_PATH;
    exit;
}

define('ADAM_THEME', true);

require_once __DIR__ . '/../../admin/_notify.php';

$themePath = __DIR__;
$dashboard_toasts = function_exists('adiwira_flash_pull') ? adiwira_flash_pull() : [];
$dashboardPage = trim((string)($_GET['page'] ?? 'home'), " \t\n\r\0\x0B/");
if ($dashboardPage === '') $dashboardPage = 'home';
$detailsUserId = is_array($user ?? null) ? (int)($user['id'] ?? 0) : 0;
$adminDetailsContext = admin_details_context($pdo, $dashboardPage, $detailsUserId);
$adminDetailsVisible = admin_details_visible($pdo, $adminDetailsContext);

// server-side theme: read cookie so browser never flashes dark during nav
$adamTheme = '';
if (!empty($_COOKIE['adam_theme'])) {
    $at = (string)$_COOKIE['adam_theme'];
    if ($at === 'dark' || $at === 'light') $adamTheme = $at;
}
$htmlClass = ' class="theme-' . htmlspecialchars($adamTheme ?: 'light', ENT_QUOTES, 'UTF-8') . '"';
$colorScheme = $adamTheme ?: 'light';
$themeColor = $adamTheme === 'dark' ? '#071022' : '#f9fafb';
?>
<!doctype html>
<html lang="<?= h(apply_filters('html_lang_attribute', function_exists('admin_ui_locale') ? admin_ui_locale() : get_locale())) ?>"<?= $htmlClass ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="color-scheme" content="<?= htmlspecialchars($colorScheme, ENT_QUOTES, 'UTF-8') ?>">
  <meta name="theme-color" content="<?= htmlspecialchars($themeColor, ENT_QUOTES, 'UTF-8') ?>">

  <!-- apply state early -->
  <script src="/static/dashboard/js/aside-state.js"></script>

  <title><?= _e('Dashboard — Jyavani CMS') ?></title>
  <script>window.ADMIN_PATH = '<?= ADMIN_BASE_PATH ?>';</script>
<?php
$faviconUrl = (isset($pdo) && $pdo instanceof PDO && function_exists('settings_get'))
    ? (settings_get($pdo, 'favicon_url', '') ?? '')
    : '';
if ($faviconUrl !== ''): ?>
  <link rel="icon" href="<?= htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php else: ?>
  <link rel="shortcut icon" href="/static/img/favicon/favicon.ico">
  <link rel="icon" type="image/png" sizes="16x16" href="/static/img/favicon/favicon-16x16.png">
  <link rel="icon" type="image/png" sizes="32x32" href="/static/img/favicon/favicon-32x32.png">
  <link rel="icon" href="/static/img/favicon/jyavani.svg" type="image/svg+xml">
<?php endif; ?>
  
  <script>
(function(){
  try{
    var key = 'adam_theme';
    var saved = localStorage.getItem(key);
    var root = document.documentElement;

    if (saved === 'dark') {
      root.classList.add('theme-dark');
      root.style.colorScheme = 'dark';
    } else if (saved === 'light') {
      root.classList.add('theme-light');
      root.style.colorScheme = 'light';
    } else {
      // belum pernah memilih tema: paksa terang agar OS/browser dark mode tidak bocor ke kontrol
      root.classList.add('theme-light');
      root.style.colorScheme = 'light';
    }

    // sync to cookie so server prevents flash on next navigation
    if (saved === 'dark' || saved === 'light') {
      try { document.cookie = 'adam_theme=' + saved + '; path=/; max-age=' + (60*60*24*365); } catch(e){}
      var tc = document.querySelector('meta[name="theme-color"]');
      if (tc) tc.setAttribute('content', saved === 'dark' ? '#071022' : '#f9fafb');
    }
  }catch(e){}
})();
</script>

  <!-- stylesheet tema -->
<?php
  $cssFile = defined('PUBLIC_PATH') ? (PUBLIC_PATH . '/static/dashboard/css/style.css') : '';
  if (!$cssFile || !is_file($cssFile)) { $cssFile = __DIR__ . '/../../../public_html/static/dashboard/css/style.css'; }
  if (!is_file($cssFile)) { $cssFile = __DIR__ . '/../../../public/static/dashboard/css/style.css'; }
  $cssVer = is_file($cssFile) ? filemtime($cssFile) : '';
?><link rel="stylesheet" href="/static/dashboard/css/style.css?v=<?= $cssVer ?>">
<?php
  if ($dashboardPage === 'admin/update/index'):
      $updateCssFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/css/update.css' : '';
      $updateCssVer = is_file($updateCssFile) ? filemtime($updateCssFile) : '';
?>
  <link rel="stylesheet" href="/static/dashboard/css/update.css?v=<?= $updateCssVer ?>">
<?php endif; ?>
  <link rel="stylesheet" href="/static/components/confirm/confirm.css">
  <link rel="stylesheet" href="/static/components/toast/toast.css">

<?php
  $dashboardAssets = function_exists('plugin_assets') ? plugin_assets($dashboardPage) : [];
  $routePlugin = function_exists('plugin_resolve_route') ? plugin_resolve_route($dashboardPage) : null;
  $routeManifest = $routePlugin && function_exists('plugin_manifest') ? plugin_manifest($routePlugin['plugin']) : null;
  $editorEngines = content_editor_page_engines($dashboardPage, $dashboardAssets['js'] ?? [],
      $routePlugin !== null && !isset($routeManifest['dependencies']['editor_routes']));
  if ($editorEngines):
  ?>
  <link rel="stylesheet" href="/static/components/media-placement/media-placement.css?v=<?= (int)@filemtime(PUBLIC_PATH . '/static/components/media-placement/media-placement.css') ?>">
  <script src="/static/components/media-placement/media-placement.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/static/components/media-placement/media-placement.js') ?>"></script>
<?php endif; ?>
<?php if (in_array('quill', $editorEngines, true)): ?>
  <!-- quill -->
  <link href="/static/vendor/quill/quill.snow.css" rel="stylesheet">
  <script src="/static/vendor/quill/quill.min.js"></script>
  <script src="/static/vendor/quill/quill-table.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/vendor/quill/quill-table.js') ?: 0) ?>"></script>
  <style>.ql-editor p{margin:.35em 0 .75em}.ql-editor p:first-child{margin-top:0}.ql-editor p:last-child{margin-bottom:0}</style>

<?php endif; ?>
<?php if (in_array('codemirror', $editorEngines, true)): ?>
  <!-- codemirror -->
  <link rel="stylesheet" href="/static/vendor/codemirror/codemirror.min.css">
  <script src="/static/vendor/codemirror/codemirror.min.js"></script>

  <script src="/static/vendor/codemirror/mode/htmlmixed/htmlmixed.min.js"></script>
  <script src="/static/vendor/codemirror/mode/xml/xml.min.js"></script>
  <script src="/static/vendor/codemirror/mode/javascript/javascript.min.js"></script>
  <script src="/static/vendor/codemirror/mode/css/css.min.js"></script>
  <script src="/static/vendor/codemirror/mode/clike/clike.min.js"></script>
  <script src="/static/vendor/codemirror/mode/php/php.min.js"></script>
  <script src="/static/vendor/codemirror/addon/edit/closetag.min.js"></script>
  <script src="/static/vendor/codemirror/addon/edit/closebrackets.min.js"></script>
  <link rel="stylesheet" href="/static/vendor/codemirror/theme/dracula.min.css">

  <!-- CM fold addon -->
  <link rel="stylesheet" href="/static/vendor/codemirror/addon/fold/foldgutter.css">
  <script src="/static/vendor/codemirror/addon/fold/foldcode.js"></script>
  <script src="/static/vendor/codemirror/addon/fold/foldgutter.js"></script>
  <script src="/static/vendor/codemirror/addon/fold/brace-fold.js"></script>
  <script src="/static/vendor/codemirror/addon/fold/xml-fold.js"></script>
  <script src="/static/vendor/codemirror/addon/fold/comment-fold.js"></script>
<?php endif; ?>
<?php do_action('admin_head'); ?>
<?php
foreach ($dashboardAssets['css'] ?? [] as $css_url) {
    echo '<link rel="stylesheet" href="' . htmlspecialchars($css_url, ENT_QUOTES, 'UTF-8') . '">' . PHP_EOL;
}
?>
</head>

<body id="adam-body" class="adam-body ad-body<?= $adminDetailsVisible ? '' : ' details-panel-disabled' ?>">
  <div id="adam-app" class="adam-app">

    <?php require_once $themePath . '/part/header.php'; ?>

    <div id="adam-layout" class="adam-layout" role="application">
      <?php require_once $themePath . '/part/aside.php'; ?>
      <?php require_once $themePath . '/part/main.php'; ?>
      <?php require_once $themePath . '/part/details.php'; ?>
    </div>

    <?php require_once $themePath . '/part/footer.php'; ?>

    <div id="newnotif-confirm-root"></div>
    <div id="newnotif-toast-root" aria-live="polite" aria-atomic="true"></div>
    <div id="critical-update-modal" class="critical-update-modal" role="alertdialog" aria-modal="true" aria-labelledby="critical-update-title" style="display:none">
      <div class="critical-update-modal__panel">
        <span class="critical-update-modal__eyebrow"><?= _e('Critical security update') ?></span>
        <h2 id="critical-update-title"></h2>
        <p id="critical-update-message"></p>
        <p class="critical-update-modal__version"><?= _e('Update to') ?> <strong id="critical-update-version"></strong></p>
        <div class="critical-update-modal__actions">
          <a id="critical-update-action" class="adam-button" href="<?= h(ADMIN_BASE_PATH . '/?page=admin/update/index') ?>"><?= _e('Review update') ?></a>
          <a id="critical-update-details" class="adam-cancle" href="#" target="_blank" rel="noopener" style="display:none"><?= _e('View details') ?></a>
          <button id="critical-update-dismiss" type="button" class="adam-cancle"><?= _e('Acknowledge') ?></button>
        </div>
      </div>
    </div>

    <?php
      if (!empty($dashboard_toasts) && function_exists('adiwira_bootstrap_toasts_script')) {
          echo adiwira_bootstrap_toasts_script($dashboard_toasts);
      }
    ?>

    <!-- root lama dibiarkan sementara agar halaman lain tidak langsung rusak -->
    <div id="adam-toast-root" aria-live="polite" aria-atomic="true" style="position:fixed;right:16px;bottom:20px;z-index:120000;pointer-events:none;"></div>
  </div>

<?php
  $toastFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/components/toast/toast.js' : '';
  $toastVer = is_file($toastFile) ? filemtime($toastFile) : '';
?>
  <script src="/static/components/toast/toast.js?v=<?= $toastVer ?>" defer></script>
  <script src="/static/components/confirm/confirm.js" defer></script>

<?php
  $actionMenuFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/js/action-menu.js' : '';
  $actionMenuVer = is_file($actionMenuFile) ? filemtime($actionMenuFile) : '';
  $indexListFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/js/index-list.js' : '';
  $indexListVer = is_file($indexListFile) ? filemtime($indexListFile) : '';
?>
  <script src="/static/dashboard/js/action-menu.js?v=<?= $actionMenuVer ?>"></script>
  <script src="/static/dashboard/js/index-list.js?v=<?= $indexListVer ?>" defer></script>
  <script src="/static/dashboard/js/aside.js" defer></script>
  <script src="/static/dashboard/js/header.js?v=<?= (int)filemtime(PUBLIC_PATH . '/static/dashboard/js/header.js') ?>" defer></script>
  <script src="/static/dashboard/js/panel.js" defer></script>
  <script src="/static/dashboard/js/accordion.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/dashboard/js/accordion.js') ?: 0) ?>" defer></script>
  <script src="/static/dashboard/js/theme-toggle.js" defer></script>
  <script src="/static/dashboard/js/field-guidance.js" defer></script>
  <?php
  $initialUpdateStatus = null;
  if (($canCheckUpdates ?? false) === true) {
      require_once dirname(DASH_PATH) . '/app/controllers/UpdateStatusController.php';
      $initialUpdateStatus = UpdateStatusController::publicPayload();
  }
  $siteHealthActor = function_exists('authorization_actor') ? authorization_actor($pdo) : null;
  $canAutoScanSiteHealth = $siteHealthActor !== null && $siteHealthActor['is_site_owner'] === true
      && function_exists('current_user_can') && current_user_can($pdo, 'core.settings.manage');
  $siteHealthAuto = null;
  if ($canAutoScanSiteHealth) {
      $siteHealthAuto = [
          'stale' => site_health_report_is_stale(site_health_read_report(), null, core_integrity_local_version(dirname(DASH_PATH))),
          'csrf' => csrf_token(),
          'reloadOnSuccess' => in_array($dashboardPage, ['home', 'admin/settings/health'], true),
      ];
  }
  ?>
  <script>
window.jyavaniUpdateStatus = <?= json_encode($initialUpdateStatus, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.jyavaniUpdateCsrf = <?= json_encode(($canCheckUpdates ?? false) ? csrf_token() : '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.jyavaniSiteHealthAuto = <?= json_encode($siteHealthAuto, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.jyavaniTableEditorI18n = <?= json_encode([
    'title' => __('Insert table'),
    'editTitle' => __('Table settings'),
    'rows' => __('Rows'),
    'columns' => __('Columns'),
    'header' => __('Use first row as header'),
    'cell' => __('Row %d, column %d'),
    'cancel' => __('Cancel'),
    'insert' => __('Insert table'),
    'update' => __('Update table'),
    'remove' => __('Remove table'),
    'actions' => __('Table actions'),
    'settings' => __('Table settings'),
    'rowAbove' => __('Add row above'),
    'rowBelow' => __('Add row below'),
    'deleteRow' => __('Delete row'),
    'columnBefore' => __('Add column before'),
    'columnAfter' => __('Add column after'),
    'deleteColumn' => __('Delete column'),
    'confirmShrink' => __('Reducing rows or columns will remove cell content. Continue?'),
    'mediaLibrary' => __('Media Library'),
    'fileLibrary' => __('File Library'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.jyavaniLinkEditorI18n = <?= json_encode([
    'title' => __('Edit link'),
    'url' => __('URL'),
    'titleField' => __('Link title'),
    'seo' => __('SEO relationship'),
    'follow' => __('Follow (dofollow)'),
    'nofollow' => __('Nofollow'),
    'sponsored' => __('Sponsored'),
    'ugc' => __('User-generated (UGC)'),
    'newTab' => __('Open in new tab'),
    'newTabHint' => __('Adds secure noopener and noreferrer attributes.'),
    'cancel' => __('Cancel'),
    'apply' => __('Apply'),
    'remove' => __('Remove link'),
    'invalidUrl' => __('Enter a valid link URL.'),
    'urlPlaceholder' => __('https://example.com/page'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.i18n_upd = <?= json_encode([
    'failed_to_check'   => __('Failed to check updates.'),
    'all_up_to_date'    => __('All up to date.'),
    'checking'          => __('Checking...'),
    'updates_available' => __('Updates available:'),
    'item'              => __('item'),
    'notification'      => __('Update Notification'),
    'plugin'            => __('Plugin'),
    'theme'             => __('Theme'),
    'update'            => __('Update'),
    'latest'            => __('Latest'),
    'never_checked'     => __('Updates have not been checked yet.'),
    'partial_result'    => __('Some update sources could not be reached. Showing the last known results.'),
    'stale_result'      => __('Update information is out of date. Checking again…'),
    'last_checked'      => __('Last checked:'),
]) ?>;
window.newNotifConfirmI18n = <?= json_encode([
    'warningBadge' => __('Confirmation required'),
    'dangerBadge' => __('Delete confirmation'),
    'warningTitle' => __('Confirmation'),
    'dangerTitle' => __('Delete confirmation'),
    'message' => __('Continue this action?'),
    'cancel' => __('Cancel'),
    'confirm' => __('Continue'),
    'dangerConfirm' => __('Delete'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.newNotifToastI18n = <?= json_encode([
    'success' => __('Success'),
    'warning' => __('Warning'),
    'info' => __('Information'),
    'error' => __('Error'),
    'close' => __('Close notification'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.jyavaniEditorUser = <?= (int)$detailsUserId ?>;
window.jyavaniEditorI18n = <?= json_encode([
    'editImage' => __('Edit image'),
    'contentImages' => __('Images in this content'),
    'noContentImages' => __('Images will appear here when you insert them.'),
    'copiedUrl' => __('URL copied successfully.'),
    'imageConflict' => __('Content changed. Reopen the image options.'),
    'imageUnavailable' => __('Media not found'),
    'switchRich' => __('Switch to Quill'),
    'lossy' => __('Quill cannot preserve all of this markup. Switch and remove unsupported markup?'),
    'info' => __('Information'),
    'error' => __('Error'),
    'saving' => __('Saving...'),
    'saved' => __('Changes saved successfully.'),
    'saveTitle' => __('Save changes'),
    'confirm' => __('Yes, save'),
    'cancel' => __('Cancel'),
    'failedToSave' => __('Failed to save changes.'),
    'invalidResponse' => __('The server returned an invalid response.'),
    'resumeSave' => __('Not saved. Keep this tab open. Sign in with the same account in another tab, then return here and press Save again.'),
    'checkAccess' => __('Not saved. Keep this tab open. Check your sign-in and editing access in another tab, then copy your changes into a freshly opened editor.'),
    'staleForm' => __('Not saved. This form is no longer valid. Open the same editor in a new tab and copy your changes there before saving.'),
    'detailError' => __('Detail error'),
    'failedToLoadContent' => __('Failed to load content.'),
    'failedToLoadModal' => __('Failed to load modal content.'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.adiwiraUnsavedI18n = <?= json_encode([
    'badge' => __('Confirmation required'),
    'title' => __('Unsaved changes'),
    'message' => __('Discard unsaved changes?'),
    'confirm' => __('Discard changes'),
    'cancel' => __('Keep editing'),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?php
  $updateNotifFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/js/update-notif.js' : '';
  $updateNotifVer = is_file($updateNotifFile) ? filemtime($updateNotifFile) : '';
?>
  <script src="/static/dashboard/js/update-notif.js?v=<?= $updateNotifVer ?>" defer></script>
<?php
  $siteHealthAutoFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/js/site-health-auto.js' : '';
  $siteHealthAutoVer = is_file($siteHealthAutoFile) ? filemtime($siteHealthAutoFile) : '';
?>
  <script src="/static/dashboard/js/site-health-auto.js?v=<?= $siteHealthAutoVer ?>" defer></script>
<?php
  $unsavedGuardFile = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/js/unsaved-guard.js' : '';
  $unsavedGuardVer = is_file($unsavedGuardFile) ? filemtime($unsavedGuardFile) : '';
?>
  <script src="/static/dashboard/js/unsaved-guard.js?v=<?= $unsavedGuardVer ?>" defer></script>

<?php
foreach ($dashboardAssets['js'] ?? [] as $js_url) {
    if (in_array($js_url, ['/static/js/editor/core-api.js', '/static/js/edit/quill.js'], true)) {
        $js_url .= '?v=' . (int)filemtime(PUBLIC_PATH . $js_url);
    }
    echo '<script src="' . htmlspecialchars($js_url, ENT_QUOTES, 'UTF-8') . '"></script>' . PHP_EOL;
}
?>
<?php do_action('admin_footer'); ?>
</body>
</html>
