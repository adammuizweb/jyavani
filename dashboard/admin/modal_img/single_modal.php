<?php
declare(strict_types=1);

// /adiwira/admin/modal_img/single_modal.php
require_once __DIR__ . '/../_guard.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    if (function_exists('adiwira_is_navigate_request') && adiwira_is_navigate_request()) {
        http_response_code(404);
        require FRONTEND_404_PATH;
        exit;
    }
}

[$uid, $role] = adiwira_require_editorial($pdo, false);

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    echo '<div>' . e(__('Invalid ID')) . '</div>';
    exit;
}

$r = media_load_live($pdo, $id);
if ($r && !media_user_can_read($pdo, (int)$uid, $r)) $r = null;

if (!$r) {
    echo '<div>' . __('Media not found') . '</div>';
    exit;
}

require_once dirname(__DIR__, 3) . '/cfg/helpers/media_detail.php';
$mediaContext = media_picker_context_from_request($_GET, ['surface' => 'admin.media.modal.detail']);
$mediaPickerId = media_picker_id_from_request($_GET);
$reviewMode = $mediaContext['selection_mode'] === 'review';
$mediaData = media_filter_data($pdo, $r, $mediaContext, true);
$clientUrl = (string)($mediaData['url'] ?? '');
$url = media_detail_absolute_url($clientUrl, $pdo);
$detailActionContext = asset_detail_action_context('media', 'admin.media.modal.detail', $r, $clientUrl, (int)$uid);
$detailActions = asset_detail_actions_render($pdo, $detailActionContext);

$copyUrl = $url;

$csrfToken = csrf_token();
?>
<div class="mdlib-media-wrap asset-detail asset-detail--modal">
  <div class="mdlib-media-left">
    <?php media_detail_preview($r, $mediaData, true); ?>
  </div>

  <div class="mdlib-media-right">
    <form id="mdlib-media-edit-form" data-media-detail="library" data-media-id="<?= (int)$r['id'] ?>" data-unsaved-guard>
      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <?php foreach ($mediaContext as $key => $value): if ($key === 'schema' || $value === null) continue; ?>
        <input type="hidden" name="media_<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') ?>">
      <?php endforeach; ?>

      <div class="asset-detail-kicker"><?=_e('Media Library')?> / <?=_e('Details')?></div>
      <div class="asset-detail-title"><?= htmlspecialchars((string)($mediaData['title'] ?: $r['filename']), ENT_QUOTES, 'UTF-8') ?></div>
      <div class="asset-detail-subtitle"><?= htmlspecialchars((string)($r['filename'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
      <div class="asset-detail-actions">
        <a class="asset-detail-open" href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><?=_e('Open in new tab')?> <span aria-hidden="true">&nearr;</span></a>
        <?= $detailActions ?>
      </div>

      <?php if ($reviewMode): ?>
        <button type="button" class="mdlib-btn mdlib-btn-primary" id="mdlib-use-original"><?=_e('Use without editing the library')?></button>
        <details><summary><?=_e('Edit shared Media Library metadata')?></summary>
      <?php endif; ?>
      <?php do_action('media_admin_detail_before_fields', $r, $mediaData, $mediaContext, $pdo); ?>

      <div class="asset-detail-form">

        <?php media_detail_library_fields($r, true); ?>

        <div class="mdlib-field">
          <label for="mdlib-media-url"><?=_e('File URL (read-only)')?></label>
          <div class="mdlib-urlrow">
            <input type="text" data-media-url id="mdlib-media-url" class="mdlib-url" readonly value="<?= htmlspecialchars($copyUrl, ENT_QUOTES, 'UTF-8') ?>">
            <button type="button" class="mdlib-btn-copy" data-action="copy-url"><?=_e('Copy')?></button>
          </div>
        </div>
      </div>
      <?php do_action('media_admin_detail_after_fields', $r, $mediaData, $mediaContext, $pdo); ?>
      <?php if ($reviewMode): ?></details><?php endif; ?>

      <input type="hidden" data-unsaved-guard-ignore name="url" value="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>">

      <div class="mdlib-actions">
        <button type="button" class="mdlib-btn" id="mdlib-back-btn"><?=_e('← Back to Gallery')?></button>
        <button type="button" class="mdlib-btn mdlib-btn-primary" id="mdlib-media-save-btn"><?= $reviewMode ? _e('Save and use') : _e('Save') ?></button>
        <?php if (!$reviewMode): ?><button type="button" class="mdlib-btn mdlib-btn-danger" id="mdlib-media-delete-btn"><?=_e('Delete')?></button><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<script src="/static/components/media-detail/media-detail.js?v=<?= (int)filemtime(PUBLIC_PATH . '/static/components/media-detail/media-detail.js') ?>"></script>
<script>
(function(){
  const reviewMode = <?= json_encode($reviewMode) ?>;
  const mediaPickerId = <?= json_encode($mediaPickerId) ?>;
  const currentMedia = <?= json_encode($mediaData, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
  const mediaContext = <?= json_encode($mediaContext, JSON_UNESCAPED_SLASHES) ?>;
  function getToastApi(){
    try {
      if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') return window.NewNotifToast;
      if (window.parent && window.parent !== window && window.parent.NewNotifToast && typeof window.parent.NewNotifToast.show === 'function') return window.parent.NewNotifToast;
    } catch(e){}
    return null;
  }

  function getConfirmApi(){
    try {
      if (window.NewNotifConfirm) return window.NewNotifConfirm;
      if (window.parent && window.parent !== window && window.parent.NewNotifConfirm) return window.parent.NewNotifConfirm;
    } catch(e){}
    return null;
  }

  function uiToast(type, title, message, duration, action){
    const api = getToastApi();
    if (api) {
      api.show({
        type: type || 'info',
        title: title || null,
        message: message || '',
        duration: duration,
        action: action || null
      });
      return;
    }
    alert(message || title || <?= json_encode(__('Something happened.')) ?>);
  }

  function uiAsk(variant, opts){
    const api = getConfirmApi();
    if (api) {
      if (variant === 'danger' && typeof api.danger === 'function') return api.danger(opts || {});
      if (typeof api.warning === 'function') return api.warning(opts || {});
    }
    return Promise.resolve(window.confirm((opts && opts.message) ? opts.message: <?= json_encode(__('Proceed with this action?')) ?>));
  }

  function broadcast(name, detail){
    detail = Object.assign({}, detail || {}, { picker_id: mediaPickerId });
    try { document.dispatchEvent(new CustomEvent(name, { detail })); } catch(e){}
    try { window.dispatchEvent(new CustomEvent(name, { detail })); } catch(e){}
    try {
      if (window.parent && window.parent !== window) {
        window.parent.postMessage({ type: name, detail, picker_id: mediaPickerId }, window.location.origin);
      }
    } catch(e){}
  }

  function getCsrf(){
    const el = document.querySelector('input[name="csrf_token"]');
    return el && el.value ? el.value : '';
  }

  const useOriginal = document.getElementById('mdlib-use-original');
  if (reviewMode && useOriginal) {
    const shared = useOriginal.nextElementSibling;
    const save = document.getElementById('mdlib-media-save-btn');
    save.hidden = true;
    shared.addEventListener('toggle', () => { save.hidden = !shared.open; });
    useOriginal.addEventListener('click', () => broadcast('media:insert', { ...currentMedia, context: mediaContext }));
  }
  document.getElementById('mdlib-media-save-btn')?.addEventListener('click', async function(){
    const ok = await uiAsk('warning', {
      title: <?= json_encode(__('Save media changes')) ?>,
      message: <?= json_encode(__('Media metadata changes will be saved. Proceed?')) ?>,
      confirmText: <?= json_encode(__('Yes, save')) ?>,
      cancelText: <?= json_encode(__('Cancel')) ?>
    });
    if (!ok) return;

    try {
      const j = await window.JyavaniMediaDetail.save(this, '<?= ADMIN_BASE_PATH ?>/admin/media/save.php');
      if (!j) return;
      uiToast('success', <?= json_encode(__('Gallery')) ?>, <?= json_encode(__('Media updated successfully.')) ?>, 2500);
      broadcast('media:updated', j);
      if (reviewMode && this.isConnected) {
        const selected = j.media || Object.assign({}, currentMedia, j.updated || {});
        broadcast('media:insert', Object.assign({}, selected, { context: j.context || mediaContext }));
      }
    } catch (error) {
      uiToast('error', <?= json_encode(__('Gallery')) ?>, <?= json_encode(__('Save error:')) ?> + ' ' + error.message, 6000);
    }
  });

  document.getElementById('mdlib-media-delete-btn')?.addEventListener('click', async function(){
    const ok = await uiAsk('danger', {
      title: <?= json_encode(__('Move media to trash')) ?>,
      message: <?= json_encode(__('This media will be moved to trash. Proceed?')) ?>,
      confirmText: <?= json_encode(__('Yes, move to trash')) ?>,
      cancelText: <?= json_encode(__('Cancel')) ?>
    });
    if (!ok) return;

    const btn = this;
    btn.disabled = true;

    const form = document.getElementById('mdlib-media-edit-form');
    const fd = new FormData();
    const idEl = form.querySelector('input[name="id"]');
    const urlEl = form.querySelector('input[name="url"]');

    if (idEl) fd.append('id', idEl.value);
    if (urlEl) fd.append('url', urlEl.value);

    const csrf = getCsrf();
    if (csrf) fd.append('csrf_token', csrf);

    fetch('<?= ADMIN_BASE_PATH ?>/admin/media/delete.php', {
      method: 'POST',
      credentials: 'include',
      body: fd
    })
      .then(res => res.text().then(t => {
        let j = null;
        try { j = t ? JSON.parse(t) : null; } catch(e){}
        return { ok: res.ok, json: j, text: t, status: res.status };
      }))
      .then(resp => {
        if (!resp.ok || (resp.json && resp.json.ok === false)) {
          const msg = resp.json && resp.json.error
            ? resp.json.error
            : ('HTTP ' + resp.status + ' — ' + (resp.text || ''));
          throw new Error(msg);
        }

        const j = resp.json || {};
        const finalUrl = urlEl ? String(urlEl.value || '') : '';

        uiToast('success', <?= json_encode(__('Gallery')) ?>, <?= json_encode(__('Media moved to trash.')) ?>, undefined, j.action);
        if (j.warning) uiToast('warning', 'Gallery', j.warning, 6000);

        const payload = Object.assign({}, j || {}, {
          id: idEl ? parseInt(idEl.value || '0', 10) || null : (j.id || null),
          url: finalUrl,
          deleted_ids: (j && Array.isArray(j.deleted_ids)) ? j.deleted_ids : (idEl ? [parseInt(idEl.value || '0', 10)].filter(Boolean) : []),
          deleted_urls: finalUrl ? [finalUrl] : []
        });

        broadcast('media:deleted', payload);
        const guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
        if (guard && typeof guard.unregister === 'function') guard.unregister(form);

        try {
          if (window.parent && window.parent.adamModalClose) window.parent.adamModalClose();
        } catch(e){}

        try {
          if (window.adamModalClose) window.adamModalClose();
        } catch(e){}
      })
      .catch(err => {
        console.error('Delete error', err);
        uiToast('error', 'Gallery', <?= json_encode(__('Delete error:')) ?> + ' ' + (err.message || <?= json_encode(__('Failed')) ?>), 6000);
      })
      .finally(() => {
        btn.disabled = false;
      });
  });

  document.getElementById('mdlib-back-btn')?.addEventListener('click', function(){
    const form = document.getElementById('mdlib-media-edit-form');
    const guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
    const goBack = function(departureSnapshot){
        var listUrl = <?= json_encode(ADMIN_BASE_PATH . '/admin/modal_img/list_modal.php?embedded=1&' . media_picker_query($mediaContext, $mediaPickerId)) ?>;

      var content = null;
      try { content = document.getElementById('adam-modal-content'); } catch(e){}
      if (!content) {
        try { content = window.parent.document.getElementById('adam-modal-content'); } catch(e){}
      }

      if (content && typeof window.injectHtmlWithScriptsTo === 'function') {
        fetch(listUrl, { credentials: 'include', cache: 'no-store' })
          .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
          .then(function(html){
            const replaceContent = function(){
              if (guard && typeof guard.unregister === 'function') guard.unregister(form);
              return window.injectHtmlWithScriptsTo(content, html);
            };
            if (guard && typeof guard.capture === 'function' && guard.capture(form) !== departureSnapshot) {
              return guard.confirmDiscardForm(form).then(function(ok){
                return ok ? replaceContent() : false;
              });
            }
            return replaceContent();
          })
          .catch(function(err){
            console.error('back-to-list error', err);
            uiToast('error', 'Gallery', <?= json_encode(__('Failed to load media list.')) ?>, 4000);
          });
      } else {
        try {
          if (window.parent && window.parent.adamModalOpen) {
            if (guard && typeof guard.unregister === 'function') guard.unregister(form);
            window.parent.adamModalOpen(listUrl, { maxWidth: '980px' });
          }
        } catch(e){}
      }
    };

    if (!guard || typeof guard.confirmDiscardForm !== 'function') {
      goBack(null);
      return;
    }
    guard.confirmDiscardForm(form).then(function(ok){
      if (!ok) return;
      goBack(typeof guard.capture === 'function' ? guard.capture(form) : null);
    });
  });

  document.querySelector('#mdlib-media-edit-form [data-action="copy-url"]')?.addEventListener('click', function(ev){
    ev.preventDefault();

    const urlEl = document.getElementById('mdlib-media-url');
    const full = urlEl ? (urlEl.value || '').trim() : '';

    if (!full) {
      uiToast('warning', 'Gallery', <?= json_encode(__('URL not found.')) ?>, 4000);
      return;
    }

    if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
      navigator.clipboard.writeText(full)
        .then(() => uiToast('success', 'Gallery', <?= json_encode(__('URL copied successfully.')) ?>, 2000))
        .catch(() => fallbackCopy(full));
    } else {
      fallbackCopy(full);
    }

    function fallbackCopy(text){
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', 'readonly');
      ta.style.position = 'fixed';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      try {
        document.execCommand('copy');
        uiToast('success', 'Gallery', <?= json_encode(__('URL copied successfully.')) ?>, 2000);
      } catch(e){
        uiToast('error', 'Gallery', <?= json_encode(__('Failed to copy URL.')) ?>, 4000);
      }
      document.body.removeChild(ta);
    }
  });
})();
</script>
