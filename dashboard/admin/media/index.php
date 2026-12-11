<?php
declare(strict_types=1);

// /adiwira/admin/media/?
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid, $role] = adiwira_require_role($pdo, ['author', 'editor', 'admin'], false);

$csrf = csrf_token();
$initialTab = strtolower(trim((string)($_GET['tab'] ?? 'add')));
if (!in_array($initialTab, ['add', 'list'], true)) {
    $initialTab = 'add';
}

$page_toasts = function_exists('adiwira_collect_query_toasts')
    ? adiwira_collect_query_toasts()
    : [];

if (function_exists('adiwira_flash_pull')) {
    $flash = adiwira_flash_pull();
    if (is_array($flash)) {
        foreach ($flash as $f) {
            $type = isset($f['type']) ? (string)$f['type'] : 'info';
            $text = isset($f['message']) ? (string)$f['message'] : (isset($f['text']) ? (string)$f['text'] : '');
            if ($text !== '') {
            $f['type'] = $type;
            $f['message'] = $text;
            $page_toasts[] = $f;
            }
        }
    }
}
?>
<h2 class="page-heading page-heading--spaced"><?=_e('Media Manager')?></h2>

<input type="hidden" id="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

<div class="tabs">
  <button class="tab-btn <?= $initialTab === 'add' ? 'active' : '' ?>" data-target="panel-add"><?=_e('Add')?></button>
  <button class="tab-btn <?= $initialTab === 'list' ? 'active' : '' ?>" data-target="panel-list"><?=_e('List')?></button>
</div>

<div id="panel-add" class="panel" style="<?= $initialTab === 'add' ? '' : 'display:none;' ?>">
  <?php include __DIR__ . '/add.php'; ?>
</div>

<div id="panel-list" class="panel" style="<?= $initialTab === 'list' ? '' : 'display:none;' ?>">
  <?php include __DIR__ . '/list.php'; ?>
</div>

<div id="adam-modal-backdrop" style="display:none;">
  <div id="adam-modal" role="dialog" aria-modal="true">
    <button type="button" class="adam-modal-close" aria-label="<?=h(__('Close'))?>" title="<?=h(__('Close'))?>">&times;</button>
    <div id="adam-modal-content"></div>
  </div>
</div>

<?php
if (!empty($page_toasts) && function_exists('adiwira_bootstrap_toasts_script')) {
    echo adiwira_bootstrap_toasts_script($page_toasts);
}
?>

<script>
(function(){
  const tabs = document.querySelectorAll('.tab-btn');
  const modalBackdrop = document.getElementById('adam-modal-backdrop');
  const modalBox = document.getElementById('adam-modal');
  const modalContent = document.getElementById('adam-modal-content');
  const modalCloseButton = modalBox ? modalBox.querySelector(':scope > .adam-modal-close') : null;
  let listRequestSequence = 0;
  let listController = null;

  function uiToast(type, title, message, duration, action) {
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({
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

  function uiAsk(variant, opts) {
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
    const el = document.getElementById('csrf_token');
    return el && el.value ? el.value : '';
  }

  async function readJsonSafe(res) {
    const txt = await res.text();
    let j = null;
    try { j = txt ? JSON.parse(txt) : null; } catch(e) {}
    return { txt, j };
  }

  function activateTab(targetName) {
    tabs.forEach(btn => {
      const isActive = btn.dataset.target === 'panel-' + targetName;
      btn.classList.toggle('active', isActive);
    });

    document.querySelectorAll('[id^="panel-"]').forEach(p => p.style.display = 'none');
    const targetPanel = document.getElementById('panel-' + targetName);
    if (targetPanel) targetPanel.style.display = 'block';

    try {
      const url = new URL(window.location.href);
      url.searchParams.set('tab', targetName);
      history.replaceState(null, '', url.toString());

      const page = url.searchParams.get('page') || '';
      document.querySelectorAll('.adam-nav-sublink').forEach(function(sl){
        const href = sl.getAttribute('href') || '';
        const sp = new URLSearchParams(href.split('?')[1] || '');
        if (sp.get('page') === page) {
          sl.classList.toggle('adam-nav-sublink--active', sp.get('tab') === targetName);
        }
      });
    } catch(e){}
  }

  async function refreshListPanel(opts = {}) {
    const silent = !!opts.silent;
    const forcePage1 = !!opts.forcePage1;

    const panel = document.getElementById('panel-list');
    if (!panel) return;

    const qEl = document.getElementById('media-search');
    const q = typeof opts.q === 'string' ? opts.q.trim() : (qEl ? (qEl.value || '').trim() : '');

    const vEl = document.getElementById('visibility-filter');
    const v = vEl ? vEl.value : '';

    const perPageEl = document.getElementById('media-per-page');
    const requestedPerPage = opts.perPage != null
      ? parseInt(String(opts.perPage), 10)
      : (perPageEl ? parseInt(perPageEl.value || '20', 10) : 20);
    const perPage = [20, 50, 100, 200].includes(requestedPerPage) ? requestedPerPage : 20;

    const localeEl = panel.querySelector('[name="media_content_locale"]');
    const mediaContentLocale = localeEl
      ? (localeEl.value || '').trim()
      : ((panel.querySelector('.media-list')?.dataset.mediaContentLocale || '').trim());

    const activePageEl = panel.querySelector('.media-pagination strong');
    const requestedPage = opts.page != null ? parseInt(String(opts.page), 10) : NaN;
    const p = forcePage1
      ? 1
      : (Number.isFinite(requestedPage) && requestedPage > 0
        ? requestedPage
        : (activePageEl ? parseInt(activePageEl.textContent || '1', 10) : 1));

    const url = '<?= ADMIN_BASE_PATH ?>/admin/media/list.php?q='
      + encodeURIComponent(q)
      + '&p=' + encodeURIComponent((Number.isFinite(p) && p > 0) ? p : 1)
      + '&per_page=' + encodeURIComponent(perPage)
      + (v ? '&v=' + encodeURIComponent(v) : '')
      + (mediaContentLocale ? '&media_content_locale=' + encodeURIComponent(mediaContentLocale) : '')
      + '&_ts=' + Date.now();

    try {
      const requestId = ++listRequestSequence;
      if (listController) listController.abort();
      listController = typeof AbortController === 'function' ? new AbortController() : null;
      const res = await fetch(url, {
        credentials: 'include',
        cache: 'no-store',
        signal: listController ? listController.signal : undefined
      });
      if (!res.ok) throw new Error('HTTP ' + res.status);

      const html = await res.text();
      const parser = new DOMParser();
      const doc = parser.parseFromString(html, 'text/html');
      const fresh = doc.querySelector('.media-list');
      const cur = panel.querySelector('.media-list');
      if (requestId !== listRequestSequence) return;

      if (fresh && cur) {
        cur.replaceWith(fresh);
      } else if (fresh && !cur) {
        panel.innerHTML = '';
        panel.appendChild(fresh);
      } else {
        panel.innerHTML = html;
      }
      try {
        const pageUrl = new URL(window.location.href);
        if (mediaContentLocale) pageUrl.searchParams.set('media_content_locale', mediaContentLocale);
        else pageUrl.searchParams.delete('media_content_locale');
        history.replaceState(null, '', pageUrl.toString());
      } catch(e) {}
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      console.error('refreshListPanel error:', err);
      if (!silent) {
        uiToast('error', '<?=__('Media')?>', '<?=__('Failed to load media:')?> ' + (err.message || err));
      }
    }
  }

  window.adamModalOpen = window.adamModalOpen || async function(url){
    try {
      const res = await fetch(url, {
        credentials: 'include',
        cache:'no-store'
      });
      if (!res.ok) throw new Error('HTTP ' + res.status);
      const html = await res.text();

      if (!modalBackdrop || !modalBox || !modalContent) {
        window.open(url, '_blank');
        return;
      }

      modalContent.innerHTML = html;
      if (modalBackdrop.style.display !== 'flex') {
        modalBackdrop.__documentOverflow = document.documentElement.style.overflow;
        modalBackdrop.__bodyOverflow = document.body.style.overflow;
      }
      modalBackdrop.style.display = 'flex';
      document.documentElement.style.overflow = 'hidden';
      document.body.style.overflow = 'hidden';
      modalBackdrop.onclick = function(e){
        if (e.target === modalBackdrop) {
          window.adamModalClose();
        }
      };
    } catch (err) {
      uiToast('error', '<?=__('Media')?>', '<?=__('Failed to load modal:')?> ' + (err.message || err));
    }
  };

  window.adamModalClose = function(force){
    if (!modalBackdrop || !modalBox) return;
    const form = modalContent ? modalContent.querySelector('form[data-unsaved-guard]') : null;
    const guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
    if (form && force !== true && guard && typeof guard.confirmDiscardForm === 'function' && guard.isDirty(form)) {
      guard.confirmDiscardForm(form).then(function(ok){
        if (!ok) return;
        if (typeof guard.unregister === 'function') guard.unregister(form);
        window.adamModalClose(true);
      });
      return false;
    }
    if (guard && typeof guard.unregister === 'function') guard.unregister(form);
    modalBackdrop.style.display = 'none';
    if (modalContent) modalContent.innerHTML = '';
    document.documentElement.style.overflow = modalBackdrop.__documentOverflow || '';
    document.body.style.overflow = modalBackdrop.__bodyOverflow || '';
    delete modalBackdrop.__documentOverflow;
    delete modalBackdrop.__bodyOverflow;
    return true;
  };

  if (modalCloseButton) {
    modalCloseButton.addEventListener('click', function(){
      window.adamModalClose();
    });
  }

  document.addEventListener('keydown', function(e){
    if (e.key === 'Escape' && modalBackdrop && modalBackdrop.style.display === 'flex') {
      window.adamModalClose();
    }
  });

  window.mediaUi = {
    toast: uiToast,
    ask: uiAsk,
    getCsrfToken: getCsrfToken,
    readJsonSafe: readJsonSafe,
    refreshListPanel: refreshListPanel
  };

  tabs.forEach(btn => {
    btn.addEventListener('click', async function(){
      const target = (btn.dataset.target || '').replace(/^panel-/, '');
      activateTab(target);
      if (target === 'list') {
        await refreshListPanel({ silent:true, forcePage1:false });
      }
    });
  });

  document.addEventListener('media:updated', () => refreshListPanel({ silent:true, forcePage1:false }));
  document.addEventListener('media:deleted', () => refreshListPanel({ silent:true, forcePage1:false }));
  document.addEventListener('media:added',   () => refreshListPanel({ silent:true, forcePage1:true  }));

  function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', 'readonly');
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
      uiToast('success', '<?=__('Media')?>', '<?=__('URL copied successfully.')?>');
    } catch (e) {
      uiToast('error', '<?=__('Media')?>', '<?=__('Failed to copy URL.')?>');
    }
    document.body.removeChild(ta);
  }

  document.addEventListener('click', async function(ev){
    const target = ev.target;

    if (target && target.id === 'media-save-btn') {
      ev.preventDefault();

      const ok = await uiAsk('warning', {
        title: <?= json_encode(__('Save media changes')) ?>,
        message: '<?=__('Media metadata changes will be saved. Continue?')?>',
        confirmText: <?= json_encode(__('Yes, save')) ?>,
        cancelText: <?= json_encode(__('Cancel')) ?>
      });
      if (!ok) return;

      const btn = target;
      const form = btn.closest('form');
      if (!form) return;
      const guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
      const submittedSnapshot = guard && typeof guard.capture === 'function' ? guard.capture(form) : null;

      btn.disabled = true;
      const fd = new FormData(form);
      const csrf = getCsrfToken();
      if (csrf && !fd.get('csrf_token')) fd.append('csrf_token', csrf);

      try {
        const res = await fetch('<?= ADMIN_BASE_PATH ?>/admin/media/save.php', {
          method: 'POST',
          credentials: 'include',
          body: fd
        });

        const { txt, j } = await readJsonSafe(res);

        if (!res.ok) {
          const msg = (j?.errors && Array.isArray(j.errors) && j.errors.length)
            ? j.errors.join('\n')
            : (j?.error || txt || ('HTTP ' + res.status));
          uiToast('error', '<?=__('Media')?>', msg);
          return;
        }

        if (j && j.ok) {
          if (guard && typeof guard.markSaved === 'function') guard.markSaved(submittedSnapshot, null, form);
          uiToast('success', '<?=__('Media')?>', '<?=__('Media updated successfully.')?>');
          document.dispatchEvent(new CustomEvent('media:updated', { detail: j }));
        } else {
          uiToast('error', '<?=__('Media')?>', j?.error || txt || '<?=__('Something happened.')?>');
        }
      } catch (err) {
        uiToast('error', '<?=__('Media')?>', '<?=__('Network error:')?> ' + (err.message || err));
      } finally {
        btn.disabled = false;
      }
      return;
    }

    if (target && target.id === 'media-delete-btn') {
      ev.preventDefault();

      const ok = await uiAsk('danger', {
        title: <?= json_encode(__('Move media to trash')) ?>,
        message: <?= json_encode(__('This media will be moved to trash. Proceed?')) ?>,
        confirmText: <?= json_encode(__('Yes, move to trash')) ?>,
        cancelText: <?= json_encode(__('Cancel')) ?>
      });
      if (!ok) return;

      const form = target.closest('form');
      const idEl = form ? form.querySelector('input[name="id"]') : null;
      const id = idEl ? idEl.value : '';

      const fd = new FormData();
      if (id) fd.append('id', id);

      const csrf = getCsrfToken();
      if (csrf) fd.append('csrf_token', csrf);

      try {
        const res = await fetch('<?= ADMIN_BASE_PATH ?>/admin/media/delete.php', {
          method: 'POST',
          credentials: 'include',
          body: fd
        });

        const { txt, j } = await readJsonSafe(res);

        if (!res.ok) {
          uiToast('error', '<?=__('Media')?>', j?.error || txt || ('HTTP ' + res.status));
          return;
        }

        if (j && j.ok) {
          const guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
          if (guard && typeof guard.unregister === 'function') guard.unregister(form);
          uiToast('success', '<?=__('Media')?>', '<?=__('Media moved to trash.')?>', undefined, j.action);
          if (j.warning) {
            uiToast('warning', '<?=__('Media')?>', j.warning);
          }
          document.dispatchEvent(new CustomEvent('media:deleted', { detail: j }));
          window.adamModalClose(true);
        } else {
          uiToast('error', '<?=__('Media')?>', j?.error || txt || '<?=__('Something happened.')?>');
        }
      } catch (err) {
        uiToast('error', '<?=__('Media')?>', '<?=__('Network error:')?> ' + (err.message || err));
      }
      return;
    }

    const copyBtn = (target && target.closest) ? target.closest('[data-action="copy-url"], .copy-btn') : null;
    if (copyBtn) {
      ev.preventDefault();

      const scope = copyBtn.closest('form') || copyBtn.closest('.media-single-wrap') || document;
      const urlEl = scope.querySelector('#media-url') || document.getElementById('media-url');
      const full = urlEl ? (urlEl.value || '').trim() : '';

      if (!full) {
        uiToast('warning', '<?=__('Media')?>', '<?=__('URL not found.')?>', 5000);
        return;
      }

      if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
        navigator.clipboard.writeText(full).then(() => {
          uiToast('success', '<?=__('Media')?>', '<?=__('URL copied successfully.')?>');
        }).catch(() => {
          fallbackCopy(full);
        });
      } else {
        fallbackCopy(full);
      }
      return;
    }
  }, false);
})();
</script>
