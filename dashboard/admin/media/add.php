<?php
declare(strict_types=1);

// /adiwira/admin/media/add.php
require_once __DIR__ . '/../_guard.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    if (adiwira_is_navigate_request()) {
        http_response_code(404);
        require FRONTEND_404_PATH;
        exit;
    }

    adiwira_require_role($pdo, ['author', 'editor', 'admin'], false);
}

$mediaCsrf = csrf_token();
if (!function_exists('mdlib_has_column')) {
    function mdlib_has_column(string $col): bool {
        try {
            $st = $GLOBALS['pdo']->prepare("SELECT {$col} FROM media LIMIT 0");
            $st->execute();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
$hasVisibility = mdlib_has_column('visibility');
$mediaContext = media_picker_context_from_request($_GET, [
    'surface' => 'admin.media.upload',
    'consumer' => 'core',
    'content_locale' => function_exists('content_default_locale') ? content_default_locale() : null,
    'allow_edit' => true,
    'allow_delete' => true,
]);
?>
<section class="media-uploader">
  <input type="hidden" id="media-csrf-token" value="<?= htmlspecialchars($mediaCsrf, ENT_QUOTES, 'UTF-8') ?>">
  <details class="jy-image-settings"><summary><?= e(__('Settings')) ?></summary>
  <div data-media-extension-fields>
    <?php do_action('media_admin_upload_fields', $mediaContext, $pdo); ?>
  </div>

  <?php if ($hasVisibility): ?>
  <div style="margin-bottom:8px;display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap;padding:4px 0">
    <div>
      <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px"><?=_e('Visibility')?></label>
      <select id="media-visibility" class="inp">
        <option value="auto"><?=_e('Auto')?></option>
        <option value="public"><?=_e('Public')?></option>
        <option value="private"><?=_e('Private')?></option>
      </select>
    </div>
    <div id="media-private-options" style="display:none">
      <div style="display:inline-block;margin-right:8px">
        <label style="font-size:11px;font-weight:600;display:block;margin-bottom:2px"><?=_e('Access Scope')?></label>
        <select id="media-access-scope" class="inp">
          <option value="editorial"><?=_e('Content Team')?></option>
          <option value="admin"><?=_e('Administrator')?></option>
        </select>
      </div>
      <div style="display:inline-block">
        <label style="display:inline-flex;align-items:center;gap:4px;cursor:pointer;font-size:11px;font-weight:600">
          <input type="checkbox" id="media-is-downloadable" class="adam-choice" value="1" checked>
          <?=_e('Downloadable')?>
        </label>
      </div>
    </div>
    <div class="small asset-upload-note"><?=_e('Private images stored outside public_html')?></div>
  </div>
  <?php endif; ?>

  </details>
  <div class="dropzone" id="dropzone">
    <p><?=_e('Drag image here or')?> <button class="adam-btn" id="browse-btn" type="button"><?= _e('Select file') ?></button></p>
    <div id="upload-progress" class="upload-progress"></div>
  </div>

  <label class="jy-image-copy"><input type="checkbox" class="adam-choice" id="media-create-copy"> <?= e(__('Create a new copy if this image already exists')) ?></label>
  <div id="preview-container" class="preview-grid"></div>
</section>

<input type="file" id="file-input" accept="image/*" multiple hidden>

<script>
(() => {
  const dz = document.getElementById('dropzone');
  const fileInput = document.getElementById('file-input');
  const browseBtn = document.getElementById('browse-btn');
  const progressWrap = document.getElementById('upload-progress');
  const previewWrap = document.getElementById('preview-container');
  const editLabel = <?= json_encode(__('Edit')) ?>;
  const deleteLabel = <?= json_encode(__('Delete')) ?>;

  if (!dz || !fileInput || !browseBtn || !progressWrap || !previewWrap) return;

  (function(){
    const visEl = document.getElementById('media-visibility');
    const privOpts = document.getElementById('media-private-options');
    if (visEl && privOpts) {
      visEl.addEventListener('change', function(){
        privOpts.style.display = this.value === 'private' ? '' : 'none';
      });
    }
  })();

  function uiToast(type, title, message, duration, action) {
    if (window.mediaUi && typeof window.mediaUi.toast === 'function') {
      window.mediaUi.toast(type, title, message, duration, action);
      return;
    }
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({ type: type, title: title, message: message, duration: duration, action: action || null });
      return;
    }
    alert(message || title || <?= json_encode(__('Something happened.')) ?>);
  }

  function uiAsk(variant, opts) {
    if (window.mediaUi && typeof window.mediaUi.ask === 'function') {
      return window.mediaUi.ask(variant, opts || {});
    }
    if (window.NewNotifConfirm) {
      if (variant === 'danger' && typeof window.NewNotifConfirm.danger === 'function') {
        return window.NewNotifConfirm.danger(opts || {});
      }
      if (typeof window.NewNotifConfirm.warning === 'function') {
        return window.NewNotifConfirm.warning(opts || {});
      }
    }
    return Promise.resolve(window.confirm((opts && opts.message) ? opts.message: <?= json_encode(__('Proceed with this action?')) ?>));
  }

  function getCsrfToken() {
    const local = document.getElementById('media-csrf-token');
    if (local && local.value) return local.value;

    const global = document.getElementById('csrf_token');
    if (global && global.value) return global.value;

    return '';
  }

  function appendMediaExtensionFields(fd) {
    const root = document.querySelector('[data-media-extension-fields]');
    if (!root) return;
    const reserved = new Set(['image','auto_save','csrf_token','title','alt','caption','credit','visibility','storage_disk','storage_path','access_scope','is_downloadable']);
    const controls = Array.from(root.querySelectorAll('input[name],select[name],textarea[name]')).slice(0, 100);
    let bytes = 0;
    controls.forEach(function(control){
      if (control.matches(':disabled') || reserved.has(control.name) || !/^media_extension\[[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\]\[[A-Za-z][A-Za-z0-9._-]{0,99}\](?:\[\])?$/.test(control.name)) return;
      if ((control.type === 'checkbox' || control.type === 'radio') && !control.checked) return;
      if (['file','button','submit','reset','image'].includes(control.type)) return;
      const values = control.tagName === 'SELECT'
        ? Array.from(control.selectedOptions).filter(function(option){ return !option.disabled; }).map(function(option){ return option.value; }) : [control.value];
      values.slice(0, 20).forEach(function(value){
        value = String(value);
        const length = new Blob([value]).size;
        if (length <= 4096 && bytes + length <= 65536) { fd.append(control.name, value); bytes += length; }
      });
    });
  }

  browseBtn.onclick = () => fileInput.click();
  fileInput.onchange = e => {
    handleFiles(e.target.files);
    fileInput.value = '';
  };

  ['dragenter','dragover'].forEach(ev =>
    dz.addEventListener(ev, e => {
      e.preventDefault();
      dz.classList.add('drag');
    })
  );
  ['dragleave','drop'].forEach(ev =>
    dz.addEventListener(ev, e => {
      e.preventDefault();
      dz.classList.remove('drag');
    })
  );
  dz.addEventListener('drop', e => handleFiles(e.dataTransfer.files));

  function handleFiles(files) {
    const copy = document.getElementById('media-create-copy');
    const policy = copy.checked ? 'copy' : 'reuse';
    if (files.length) copy.checked = false;
    for (const file of files) uploadFile(file, policy);
  }

  function addProgressRow(filename) {
    const row = document.createElement('div');
    row.className = 'progress-row';
    row.innerHTML = `
      <div style="font-size:.9rem;font-weight:600">${escapeHtml(filename)}</div>
      <div class="bar-wrap"><div class="bar"></div></div>
    `;
    progressWrap.appendChild(row);
    const bar = row.querySelector('.bar');
    return { row, bar };
  }

  async function uploadFile(file, policy) {
    const { row, bar } = addProgressRow(file.name);

    const fd = new FormData();
    fd.append('image', file);
    fd.append('auto_save', '1');
    fd.append('duplicate_policy', policy);
    fd.append('title', file.name);

    const visEl = document.getElementById('media-visibility');
    const scopeEl = document.getElementById('media-access-scope');
    const dlEl = document.getElementById('media-is-downloadable');
    if (visEl) fd.append('visibility', visEl.value);
    if (scopeEl) fd.append('access_scope', scopeEl.value);
    if (dlEl) fd.append('is_downloadable', dlEl.checked ? '1' : '0');
    appendMediaExtensionFields(fd);
    const mediaContext = <?= json_encode($mediaContext, JSON_UNESCAPED_SLASHES) ?>;
    Object.keys(mediaContext).forEach(function(key){
      if (key !== 'schema' && mediaContext[key] != null) fd.append('media_' + key, String(mediaContext[key]));
    });

    const csrf = getCsrfToken();
    if (csrf) fd.append('csrf_token', csrf);

    try {
      const res = await fetch('<?= ADMIN_BASE_PATH ?>/admin/upload_image.php', {
        method: 'POST',
        credentials: 'include',
        cache: 'no-store',
        body: fd
      });

      const txt = await res.text();
      let j = null;
      try { j = txt ? JSON.parse(txt) : null; } catch(e) {}

      if (!res.ok) {
        const httpMap = {
          413: '<?=__('File too large. Max 20MB.')?>'
        };
        const msg = j?.error || httpMap[res.status] || txt?.replace(/<[^>]+>/g, '').trim() || ('HTTP ' + res.status);
        uiToast('error', '<?=__('Media')?>', '<?=__('Upload failed: ')?>' + msg);
        setTimeout(() => {
          row.classList.add('fade');
          setTimeout(() => row.remove(), 400);
        }, 1200);
        return;
      }

      if (!j || !j.success) {
        uiToast('error', '<?=__('Media')?>', '<?=__('Upload failed: ')?>' + (j?.error || txt || 'unknown'));
        setTimeout(() => {
          row.classList.add('fade');
          setTimeout(() => row.remove(), 400);
        }, 1200);
        return;
      }

      bar.style.width = '100%';
      showThumb(j.url, j.media, j.duplicate === true);

      if (j.duplicate) {
        uiToast('info', <?= json_encode(__('Media')) ?>, <?= json_encode(__('Using existing image')) ?>, 2500);
      } else {
        uiToast('success', '<?=__('Media')?>', '<?=__('Upload successful: ')?>' + file.name, 1800);
        document.dispatchEvent(new CustomEvent('media:added', { detail: j.media }));
      }

      setTimeout(() => {
        row.classList.add('fade');
        setTimeout(() => {
          if (row.parentNode) row.parentNode.removeChild(row);
        }, 420);
      }, 900);

    } catch (err) {
      uiToast('error', '<?=__('Media')?>', '<?=__('Upload failed (network): ')?>' + (err.message || err));
      setTimeout(() => {
        row.classList.add('fade');
        setTimeout(() => row.remove(), 400);
      }, 1200);
    }
  }

  function showThumb(url, media, reused) {
    const box = document.createElement('div');
    box.className = 'thumb';

    const mediaId = media && media.id ? String(media.id) : '';
    if (mediaId) box.dataset.mediaId = mediaId;

    box.innerHTML = `
      <img src="${escapeHtml(url)}" alt="">
      <div class="meta">
        <div class="thumb-title" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:86px">
          ${escapeHtml((media && (media.title || media.filename)) || '')}
        </div>
        <div style="display:flex;gap:6px;align-items:center">
          <button class="edit-btn" type="button">${escapeHtml(editLabel)}</button>
          <button class="remove-btn" type="button" title="<?= _e('Delete from server') ?>">${escapeHtml(deleteLabel)}</button>
        </div>
      </div>
    `;
    if (reused) {
      // A reused file might already be published. Do not offer upload cleanup on it.
      box.querySelector('.remove-btn').remove();
      previewWrap.querySelector('.thumb[data-media-id="' + CSS.escape(String(mediaId)) + '"]')?.remove();
    }
    previewWrap.prepend(box);
    requestAnimationFrame(() => box.classList.add('show'));

    const editBtn = box.querySelector('.edit-btn');
    const removeBtn = box.querySelector('.remove-btn');

    if (editBtn) {
      editBtn.onclick = () => {
        const id = media && media.id ? media.id : '';
        const locale = document.querySelector('[name="media_content_locale"]')?.value;
        const link = "<?= ADMIN_BASE_PATH ?>/admin/media/single.php?id=" + encodeURIComponent(id)
          + (locale ? '&media_consumer=media-list&media_content_locale=' + encodeURIComponent(locale) : '');
        if (window.adamModalOpen) window.adamModalOpen(link, {maxWidth:'800px'});
        else window.open(link);
      };
    }

    if (removeBtn) {
      removeBtn.onclick = async (e) => {
        e.preventDefault();

        const ok = await uiAsk('danger', {
          title: <?= json_encode(__('Move media to trash')) ?>,
          message: '<?=__('This media will be moved to trash. Continue?')?>',
          confirmText: <?= json_encode(__('Yes, move to trash')) ?>,
          cancelText: <?= json_encode(__('Cancel')) ?>
        });
        if (!ok) return;

        const fd = new FormData();
        if (media && media.id) fd.append('id', media.id);
        else fd.append('url', url);

        const csrf = getCsrfToken();
        if (csrf) fd.append('csrf_token', csrf);

        try {
          const res = await fetch('<?= ADMIN_BASE_PATH ?>/admin/media/delete.php', {
            method: 'POST',
            credentials: 'include',
            body: fd
          });

          const txt = await res.text();
          let j = null;
          try { j = txt ? JSON.parse(txt) : null; } catch(e) {}

          if (!res.ok) {
            uiToast('error', '<?=__('Media')?>', '<?=__('Failed to delete: ')?>' + (j?.error || txt || ('HTTP ' + res.status)));
            return;
          }

          if (j && j.ok) {
            box.remove();
            uiToast('success', '<?=__('Media')?>', '<?=__('Media moved to trash.')?>', undefined, j.action);
            if (j.warning) {
              uiToast('warning', '<?=__('Media')?>', j.warning);
            }
            document.dispatchEvent(new CustomEvent('media:deleted', { detail: j }));
          } else {
            uiToast('error', '<?=__('Media')?>', '<?=__('Failed to delete: ')?>' + (j?.error || txt || 'unknown'));
          }
        } catch (err) {
          uiToast('error', '<?=__('Media')?>', '<?=__('Network error:')?> ' + (err.message || err));
        }
      };
    }
  }

  function extractDeletedMediaIds(detail) {
    const ids = new Set();

    if (!detail || typeof detail !== 'object') {
      return [];
    }

    if (detail.id != null) {
      const n = parseInt(detail.id, 10);
      if (Number.isFinite(n) && n > 0) ids.add(String(n));
    }

    if (Array.isArray(detail.ids)) {
      detail.ids.forEach(function(id){
        const n = parseInt(id, 10);
        if (Number.isFinite(n) && n > 0) ids.add(String(n));
      });
    }

    if (Array.isArray(detail.deleted_ids)) {
      detail.deleted_ids.forEach(function(id){
        const n = parseInt(id, 10);
        if (Number.isFinite(n) && n > 0) ids.add(String(n));
      });
    }

    if (detail.result && typeof detail.result === 'object') {
      if (detail.result.id != null) {
        const n = parseInt(detail.result.id, 10);
        if (Number.isFinite(n) && n > 0) ids.add(String(n));
      }

      if (Array.isArray(detail.result.deleted_ids)) {
        detail.result.deleted_ids.forEach(function(id){
          const n = parseInt(id, 10);
          if (Number.isFinite(n) && n > 0) ids.add(String(n));
        });
      }
    }

    return Array.from(ids);
  }

  function removePreviewByIds(ids) {
    if (!Array.isArray(ids) || !ids.length) return;

    ids.forEach(function(id){
      const box = previewWrap.querySelector('.thumb[data-media-id="' + CSS.escape(String(id)) + '"]');
      if (!box) return;

      box.classList.add('fade');
      setTimeout(function(){
        if (box.parentNode) box.parentNode.removeChild(box);
      }, 220);
    });
  }

  function syncUpdatedPreview(detail) {
    if (!detail || typeof detail !== 'object' || detail.id == null) return;

    const mediaId = String(detail.id);
    const box = previewWrap.querySelector('.thumb[data-media-id="' + CSS.escape(mediaId) + '"]');
    if (!box) return;

    const titleEl = box.querySelector('.thumb-title');
    if (titleEl && detail.updated && typeof detail.updated === 'object') {
      if (detail.updated.title !== undefined && String(detail.updated.title).trim() !== '') {
        titleEl.textContent = String(detail.updated.title);
      }
    }
  }

  document.addEventListener('media:deleted', function(ev){
    const ids = extractDeletedMediaIds(ev.detail);
    removePreviewByIds(ids);
  });

  document.addEventListener('media:updated', function(ev){
    syncUpdatedPreview(ev.detail);
  });

  function escapeHtml(s) {
    return String(s || '').replace(/[&<>"']/g, m => ({
      '&':'&amp;',
      '<':'&lt;',
      '>':'&gt;',
      '"':'&quot;',
      "'":'&#39;'
    }[m]));
  }
})();
</script>
