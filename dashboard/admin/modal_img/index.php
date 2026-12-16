<?php
// /adiwira/admin/modal_img/?
declare(strict_types=1);

require_once __DIR__ . '/../_guard.php';

if (function_exists('adiwira_is_navigate_request') && adiwira_is_navigate_request()) {
    http_response_code(404);
    require FRONTEND_404_PATH;
    exit;
}

[$uid, $role] = adiwira_require_editorial($pdo, false);

$embedded = isset($_GET['embedded']) && (($_GET['embedded'] === '1') || ($_GET['embedded'] === 'true'));
$mediaContext = media_picker_context_from_request($_GET, ['surface' => 'admin.media.modal']);
$mediaPickerId = media_picker_id_from_request($_GET);
$placement = $mediaPickerId !== null && ($_GET['media_placement'] ?? '') === '1'
    && $mediaContext['selection_mode'] === 'review'
    && in_array($mediaContext['field'], ['content', 'featured'], true);
$editMedia = null;
if ($placement && isset($_GET['media_edit_id'])) {
    $id = filter_var($_GET['media_edit_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $row = $id ? media_load_live($pdo, $id) : null;
    if (!$row || !media_user_can_read($pdo, (int)$uid, $row) || media_client_url($row, false) === null) {
        http_response_code(404);
        exit;
    }
    $editMedia = media_filter_data($pdo, $row, $mediaContext, false);
} elseif ($placement && $mediaContext['field'] === 'content' && isset($_GET['media_edit_inline'])) {
    $path = $_GET['media_edit_path'] ?? '';
    $match = is_string($path) ? media_resolve_inline_path($pdo, $path, (int)$uid, $mediaContext) : null;
    // An unlinked image still has editable HTML attributes, but no library privileges.
    $editMedia = $match ? media_filter_data($pdo, $match['row'], $mediaContext, false)
        + ['placementSource' => $match['source']] : ['unlinked' => true];
}

$csrfToken = '';
try { if (function_exists('csrf_token')) $csrfToken = (string)csrf_token(); } catch (Throwable $e) { $csrfToken = ''; }
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$modalTheme = in_array((string)($_COOKIE['adam_theme'] ?? ''), ['light', 'dark'], true)
    ? (string)$_COOKIE['adam_theme']
    : 'light';
$modalCssPath = defined('PUBLIC_PATH') ? PUBLIC_PATH . '/static/dashboard/css/style.css' : '';
$modalCssVersion = is_file($modalCssPath) ? (int)filemtime($modalCssPath) : 0;

if (!$embedded):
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

<?php if ($placement) include __DIR__ . '/placement.php'; ?>
<?php if ($editMedia === null): ?>
<div id="mdlib-root" data-media-context="<?= htmlspecialchars(json_encode($mediaContext, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

  <div class="mdlib-toprow mdlib-toprow--media">
    <div class="mdlib-tabs" id="mdlib-tabs">
      <div class="mdlib-tab mdlib-is-active" data-tab="upload"><?=_e('Upload')?></div>
      <div class="mdlib-tab" data-tab="gallery"><?=_e('Gallery')?></div>
    </div>
    <div class="small"><?= _e('Select media to insert') ?></div>
  </div>

  <div id="mdlib-panel-upload" class="mdlib-panel" style="display:block;">
    <?php include __DIR__ . '/add_modal.php'; ?>
  </div>

  <div id="mdlib-panel-gallery" class="mdlib-panel" style="display:none;">
    <?php include __DIR__ . '/list_modal.php'; ?>
  </div>
</div>

<script>
(function(){
  function getToastApi(){
    try {
      if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') return window.NewNotifToast;
      if (window.parent && window.parent !== window && window.parent.NewNotifToast && typeof window.parent.NewNotifToast.show === 'function') return window.parent.NewNotifToast;
    } catch(e){}
    return null;
  }

  function modalToast(type, title, message, duration, action){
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

  window.modalImgToast = window.modalImgToast || modalToast;
})();

/* tabs */
(function(){
  const tabs = document.querySelectorAll('.mdlib-tab');
  tabs.forEach(t=>{
    t.addEventListener('click', ()=>{
      tabs.forEach(x=>x.classList.remove('mdlib-is-active'));
      t.classList.add('mdlib-is-active');
      document.getElementById('mdlib-panel-upload').style.display = t.dataset.tab === 'upload' ? 'block' : 'none';
      document.getElementById('mdlib-panel-gallery').style.display = t.dataset.tab === 'gallery' ? 'block' : 'none';
    });
  });
})();

function injectHtmlWithScriptsTo(container, html) {
  try {
    const parser = new DOMParser();
    const doc = parser.parseFromString(html, 'text/html');

    let bodyHtml = '';
    Array.from(doc.body.childNodes).forEach(n => {
      if (n.nodeName && n.nodeName.toLowerCase() === 'script') return;
      bodyHtml += n.outerHTML || n.textContent;
    });
    container.innerHTML = bodyHtml;

    const scripts = doc.querySelectorAll('script');
    const externals = [];
    scripts.forEach(s => { if (s.src) externals.push(s.src); });

    externals.forEach(src => {
      try {
        if (!document.querySelector('script[src="' + src + '"]')) {
          const el = document.createElement('script');
          el.src = src;
          el.async = false;
          document.head.appendChild(el);
        }
      } catch (e) {
        console.error('inject external script', e);
      }
    });

    scripts.forEach(s => {
      if (!s.src) {
        try {
          const el = document.createElement('script');
          el.text = s.textContent;
          document.body.appendChild(el);
        } catch (e) {
          console.error('inject inline script', e);
        }
      }
    });

  } catch (err) {
    console.error('injectHtmlWithScriptsTo error', err);
    if (container) container.innerHTML = '<div class="mdlib-loading mdlib-loading--error">' + <?=json_encode(__('Failed to load content.'))?> + '</div>';
  }
}

function openSingleDetailInModal(id) {
  if (!id) return;
  const url = <?= json_encode(ADMIN_BASE_PATH . '/admin/modal_img/single_modal.php?embedded=1&' . media_picker_query($mediaContext, $mediaPickerId) . '&id=') ?> + encodeURIComponent(id);

  const modalContent =
    document.getElementById('adam-modal-content') ||
    (
      window.parent &&
      window.parent.document &&
      window.parent.document.getElementById &&
      window.parent.document.getElementById('adam-modal-content')
        ? window.parent.document.getElementById('adam-modal-content')
        : null
    );

  if (modalContent) {
    modalContent.innerHTML = '<div class="mdlib-loading">' + <?= json_encode(__('Loading details…')) ?> + '</div>';
    fetch(url, { credentials: 'include' })
      .then(res => { if (!res.ok) throw new Error('HTTP ' + res.status); return res.text(); })
      .then(html => injectHtmlWithScriptsTo(modalContent, html))
      .catch(err => {
        console.error('Failed to load single_modal:', err);
        modalContent.innerHTML = '<div class="mdlib-loading mdlib-loading--error">' + <?= json_encode(__('Failed to load details.')) ?> + '</div>';
        if (typeof window.modalImgToast === 'function') {
          window.modalImgToast('error', 'Gallery', <?= json_encode(__('Failed to load media details.')) ?>);
        }
      });
    return;
  }

  const panel = document.getElementById('panel-gallery');
  if (panel) {
    panel.innerHTML = '<div class="mdlib-loading">' + <?= json_encode(__('Loading details…')) ?> + '</div>';
    fetch(url, { credentials: 'include' })
      .then(res => { if (!res.ok) throw new Error('HTTP ' + res.status); return res.text(); })
      .then(html => injectHtmlWithScriptsTo(panel, html))
      .catch(err => {
        console.error('Failed to load single_modal into gallery panel:', err);
        panel.innerHTML = '<div class="mdlib-loading mdlib-loading--error">' + <?= json_encode(__('Failed to load details.')) ?> + '</div>';
        if (typeof window.modalImgToast === 'function') {
          window.modalImgToast('error', 'Gallery', <?= json_encode(__('Failed to load media details.')) ?>);
        }
      });
    return;
  }

  if (typeof window.adamModalOpen === 'function') {
    try {
      window.adamModalOpen(url, { maxWidth: '800px' });
      return;
    } catch(e) {
      console.warn('adamModalOpen failed', e);
    }
  }

  window.open(url, '_blank');
}

document.addEventListener('click', function(ev){
  const btn = ev.target.closest && ev.target.closest('.mdlib-btn-detail');
  if (!btn) return;
  ev.preventDefault();
  ev.stopPropagation();

  let id = btn.getAttribute('data-id') || btn.getAttribute('data-media-id') || (btn.dataset ? btn.dataset.id : null);
  if (!id) {
    const tr = btn.closest && btn.closest('tr[data-id]');
    if (tr) id = tr.getAttribute('data-id');
  }
  if (!id) {
    if (typeof window.modalImgToast === 'function') {
      window.modalImgToast('warning', 'Gallery', '<?=__('Media ID not found.')?>');
    }
    return;
  }

  openSingleDetailInModal(id);
}, false);

(function tryEnhanceGallery(){
  try {
  const panel = document.getElementById('mdlib-panel-gallery');
    if (!panel) return;

    const rows = panel.querySelectorAll('tr[data-id]');
    if (!rows || rows.length === 0) return;

    rows.forEach(tr=>{
      if (tr.__enhanced) return;
      tr.__enhanced = true;

      const id = tr.getAttribute('data-id');
      const img = tr.querySelector('img');
      if (!img) return;

      const wrapper = document.createElement('div');
      wrapper.className = 'mdlib-pic';

      const cloned = img.cloneNode(true);
      wrapper.appendChild(cloned);

      const actions = document.createElement('div');
      actions.className = 'mdlib-pic-actions';

      const detailBtn = document.createElement('button');
      detailBtn.className = 'mdlib-btn-detail';
      detailBtn.type = 'button';
      detailBtn.textContent = <?= json_encode(__('Detail')) ?>;
      detailBtn.setAttribute('data-id', id);

      const insertBtn = document.createElement('button');
      insertBtn.className = 'mdlib-btn-insert';
      insertBtn.type = 'button';
      insertBtn.textContent = <?= json_encode(__('Insert')) ?>;

      const src = cloned.src || '';
      insertBtn.setAttribute('data-url', src);

      const alt = tr.getAttribute('data-alt') || (img.getAttribute('alt') || '');
      const title = tr.getAttribute('data-title') || '';
      const caption = tr.getAttribute('data-caption') || '';
      const credit = tr.getAttribute('data-credit') || '';
      const extensions = tr.getAttribute('data-extensions') || '';

      if (alt) insertBtn.setAttribute('data-alt', alt);
      if (title) insertBtn.setAttribute('data-title', title);
      if (caption) insertBtn.setAttribute('data-caption', caption);
      if (credit) insertBtn.setAttribute('data-credit', credit);
      if (extensions) insertBtn.setAttribute('data-extensions', extensions);

      actions.appendChild(detailBtn);
      actions.appendChild(insertBtn);
      wrapper.appendChild(actions);

      const td = img.closest && img.closest('td');
      if (td) {
        td.innerHTML = '';
        td.appendChild(wrapper);
      } else {
        const newTd = document.createElement('td');
        newTd.appendChild(wrapper);
        tr.insertBefore(newTd, tr.firstChild);
      }
    });

    panel.addEventListener('click', function(ev){
      const ins = ev.target.closest && ev.target.closest('.mdlib-btn-insert');
      if (!ins) return;

      ev.preventDefault();
      ev.stopPropagation();

      const thumb = ins.closest && ins.closest('.mdlib-pic');
      const tr = ins.closest && ins.closest('tr[data-id]');
      const id = ins.getAttribute('data-id') || (tr && tr.getAttribute('data-id')) || (thumb && thumb.getAttribute('data-id')) || null;
      const url = ins.getAttribute('data-url') || (thumb && thumb.getAttribute('data-url')) || (tr && tr.querySelector('img') && tr.querySelector('img').src) || '';
      const title = (ins.getAttribute('data-title') || (thumb && thumb.getAttribute('data-title')) || (tr && tr.getAttribute('data-title')) || '').trim();
      const alt = (ins.getAttribute('data-alt') || (thumb && thumb.getAttribute('data-alt')) || (tr && tr.getAttribute('data-alt')) || '').trim();
      const caption = (ins.getAttribute('data-caption') || (thumb && thumb.getAttribute('data-caption')) || (tr && tr.getAttribute('data-caption')) || '').trim();
      const credit = (ins.getAttribute('data-credit') || (thumb && thumb.getAttribute('data-credit')) || (tr && tr.getAttribute('data-credit')) || '').trim();
      let extensions = {};
      try { extensions = JSON.parse(ins.getAttribute('data-extensions') || (thumb && thumb.getAttribute('data-extensions')) || (tr && tr.getAttribute('data-extensions')) || '{}'); } catch(e) {}

      const detail = {
        id: id ? parseInt(id, 10) : null,
        url,
        title,
        alt,
        caption,
        credit,
        extensions,
        context: <?= json_encode($mediaContext, JSON_UNESCAPED_SLASHES) ?>,
        picker_id: <?= json_encode($mediaPickerId) ?>
      };

      try { document.dispatchEvent(new CustomEvent('media:insert', { detail })); } catch(e){}
      try {
        if (window.parent && window.parent !== window) {
          window.parent.postMessage({ type: 'media:insert', detail, picker_id: <?= json_encode($mediaPickerId) ?> }, window.location.origin);
        }
      } catch(e){}
    }, false);

  } catch(e) {}
})();
</script>

<?php endif; ?>
<?php if (!$embedded): ?>
</body>
</html>
<?php endif; ?>
