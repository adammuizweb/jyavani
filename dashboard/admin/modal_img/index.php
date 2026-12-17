<?php
declare(strict_types=1);

require_once __DIR__ . '/../_guard.php';
require_once dirname(__DIR__, 3) . '/cfg/helpers/media_detail.php';
if (function_exists('adiwira_is_navigate_request') && adiwira_is_navigate_request()) {
    http_response_code(404);
    require FRONTEND_404_PATH;
    exit;
}

$embedded = in_array($_GET['embedded'] ?? '', ['1', 'true'], true);
$mediaContext = media_picker_context_from_request($_GET, ['surface' => 'admin.media.modal']);
$mediaPickerId = media_picker_id_from_request($_GET);
$placement = media_detail_is_placement($_GET, $mediaContext, $mediaPickerId);
if ($placement) {
    // The detail endpoint authorizes the caller before releasing the session.
    ob_start();
    require __DIR__ . '/single_modal.php';
    $detailHtml = ob_get_clean();
    if ($editing) {
        echo $detailHtml;
        return;
    }
} else {
    [$uid, $role] = adiwira_require_editorial($pdo, false);
}
$csrfToken = csrf_token();
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (!$embedded):
    $modalTheme = ($_COOKIE['adam_theme'] ?? '') === 'dark' ? 'dark' : 'light';
    $modalCssVersion = (int)filemtime(PUBLIC_PATH . '/static/dashboard/css/style.css');
?><!doctype html>
<html lang="<?=h(get_locale())?>" class="theme-<?=h($modalTheme)?>">
<head>
<meta charset="utf-8">
<title><?=_e('Media Modal')?></title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="<?=h($modalTheme)?>">
<link rel="stylesheet" href="/static/dashboard/css/style.css?v=<?=$modalCssVersion?>">
</head>
<body class="ad-body">
<?php endif; ?>
<?= $detailHtml ?? '' ?>
<div id="mdlib-root" data-media-context="<?= e(json_encode($mediaContext, JSON_UNESCAPED_SLASHES)) ?>"
     data-metadata-endpoint="<?= e(ADMIN_BASE_PATH . '/admin/media/save.php') ?>">
  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
  <div class="mdlib-toprow mdlib-toprow--media">
    <div class="mdlib-tabs" id="mdlib-tabs">
      <button type="button" class="mdlib-tab mdlib-is-active" aria-pressed="true" data-tab="upload"><?=_e('Upload')?></button>
      <button type="button" class="mdlib-tab" aria-pressed="false" data-tab="gallery"><?=_e('Gallery')?></button>
    </div>
  </div>
  <div id="mdlib-panel-upload" class="mdlib-panel">
    <?php include __DIR__ . '/add_modal.php'; ?>
  </div>
  <div id="mdlib-panel-gallery" class="mdlib-panel" hidden>
    <?php include __DIR__ . '/list_modal.php'; ?>
  </div>
</div>
<script>
(() => {
  const root = document.getElementById('mdlib-root');
  // Keep the original backdrop and picker ID alive while inspecting a Gallery item.
  root.showDetail = async (url) => {
    if (root.hidden || root.hasAttribute('aria-busy')) return;
    const opener = document.activeElement;
    root.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
      if (!response.ok) throw new Error();
      const html = await response.text();
      if (!root.isConnected) return;
      const host = document.createElement('div');
      root.before(host);
      await window.injectHtmlWithScriptsTo(host, html);
      const pane = host.querySelector('[data-media-detail="gallery"]');
      if (!pane) { host.remove(); throw new Error(); }
      root.hidden = true;
      pane.querySelector('[data-picker-back]').onclick = () => {
        host.remove();
        root.hidden = false;
        opener?.focus();
      };
      pane.querySelector('[data-picker-use]').focus();
    } catch (_) {
      window.alert(<?= json_encode(__('Failed to load media details.')) ?>);
    } finally { root.removeAttribute('aria-busy'); }
  };
  const tabs = root.querySelectorAll('#mdlib-tabs button');
  for (const tab of tabs) tab.onclick = () => {
    for (const item of tabs) {
      const active = item === tab;
      item.classList.toggle('mdlib-is-active', active);
      item.setAttribute('aria-pressed', String(active));
      root.querySelector('#mdlib-panel-' + item.dataset.tab).hidden = !active;
    }
  };
})();
</script>
<?php if (!$embedded): ?>
</body>
</html>
<?php endif; ?>
