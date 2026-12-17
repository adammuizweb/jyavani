var ADMIN_PATH = window.ADMIN_PATH || '/adiwira';
/* public/adiwira/static/js/add/media-selector.js */
(function(){
  function normalizeMedia(detail) {
    if (!detail) return null;
    let m = (detail.media && typeof detail.media === 'object') ? detail.media : detail;
    const context = (detail.context && typeof detail.context === 'object' && !Array.isArray(detail.context))
      ? detail.context
      : ((m.context && typeof m.context === 'object' && !Array.isArray(m.context)) ? m.context : {});
    return {
      id: (m.id != null) ? (parseInt(m.id,10) || null) : null,
      url: (m.url != null) ? String(m.url || '') : '',
      title: (m.title != null) ? String(m.title || '') : '',
      alt: (m.alt != null) ? String(m.alt || '') : '',
      caption: (m.caption != null) ? String(m.caption || '') : '',
      placement: m.placement || null,
      credit: (m.credit != null) ? String(m.credit || '') : '',
      extensions: (m.extensions && typeof m.extensions === 'object' && !Array.isArray(m.extensions)) ? m.extensions : {},
      context: context
    };
  }

  if (!window.normalizeMedia) window.normalizeMedia = normalizeMedia;

  function openMediaSelector(opts) {
    opts = opts || {};
    let url = opts.url || ADMIN_PATH + (opts.edit ? '/admin/modal_img/single_modal.php?embedded=1' : '/admin/modal_img/index.php?embedded=1');
    const context = opts.context && typeof opts.context === 'object' ? { ...opts.context } : null;
    const request = { context, review: null, placement: null, edit: opts.edit || null };
    if (context && opts.form) opts.form.dispatchEvent(new CustomEvent('jyavani:media:prepare', { bubbles: true, detail: request }));
    const placement = window.JyavaniMediaPlacement;
    const usePlacement = !!(placement && context && !request.review && (request.placement ||
      (context.surface === 'admin.content.editor' && context.field === 'content')));
    const legacy = opts.edit && !opts.edit.id && context?.field === 'content' && typeof opts.edit.src === 'string';
    if (opts.edit && (!usePlacement || (!legacy && (!Number.isSafeInteger(Number(opts.edit.id)) || Number(opts.edit.id) <= 0)))) return Promise.resolve(null);
    if (usePlacement) context.selection_mode = 'review';
    const pickerId = (window.crypto && typeof window.crypto.randomUUID === 'function')
      ? window.crypto.randomUUID()
      : String(Date.now()) + '-' + Math.random().toString(16).slice(2);
    if (context) {
      const params = new URLSearchParams();
      ['surface', 'consumer', 'resource_id', 'field', 'content_locale', 'selection_mode'].forEach(function(key){
        if (context[key] != null && String(context[key]).trim() !== '') params.set('media_' + key, String(context[key]));
      });
      if (usePlacement || typeof request.review === 'function') params.set('media_auto_review', '1');
      if (usePlacement) params.set('media_placement', '1');
      if (legacy) {
        params.set('media_edit_inline', '1');
        // Only send a local path. Never put an external URL, query or fragment in a picker request.
        try {
          const src = new URL(opts.edit.src, document.baseURI);
          if (src.origin === location.origin && !src.username && !src.password && !src.search && !src.hash
              && [src.pathname, src.href].includes(opts.edit.src) && src.pathname.length <= 512) {
            params.set('media_edit_path', src.pathname);
          }
        } catch (_) { /* Attribute-only editing. */ }
      } else if (opts.edit) params.set('media_edit_id', String(opts.edit.id));
      const query = params.toString();
      if (query) url += (url.indexOf('?') >= 0 ? '&' : '?') + query;
    }
    url += (url.indexOf('?') >= 0 ? '&' : '?') + 'media_picker_id=' + encodeURIComponent(pickerId);
    return new Promise(function(resolve, reject){
      let resolved = false;
      let openedWindow = null;
      let backdrop = null;
      let iv = null;

      function cleanup() {
        document.removeEventListener('media:insert', onInsert);
        document.removeEventListener('jyavani:media:pick', onPick);
        window.removeEventListener('message', onMessage);
        if (iv) clearInterval(iv);
      }

      function fail(error) {
        if (resolved) return;
        resolved = true;
        cleanup();
        reject(error instanceof Error ? error : new Error('Media selector failed'));
      }

      function present(media) {
        if (resolved || !backdrop?.isConnected || !opts.form?.isConnected) return;
        const pane = backdrop.querySelector('form[data-media-placement]');
        if (!pane || pane.dataset.mediaPlacement !== pickerId) return fail(new Error('Media picker unavailable'));
        placement.present(pane, media, request, function (detail) {
          if (resolved || !backdrop.isConnected) return;
          document.dispatchEvent(new CustomEvent('media:insert', { detail: { ...detail, context, picker_id: pickerId } }));
        });
      }

      function onPick(event) {
        if (event.detail?.picker_id !== pickerId || resolved) return;
        event.preventDefault();
        present(event.detail);
      }

      function onInsert(e) {
        if (resolved) return;
        if (!e || !e.detail || e.detail.picker_id !== pickerId) return;
        if (usePlacement && !backdrop?.isConnected) return;
        resolved = true;
        cleanup();
        try { if (typeof window.adamModalClose === 'function') window.adamModalClose(); } catch(e){}
        resolve(e && e.detail ? e.detail : null);
      }

      function onMessage(ev) {
        try {
          if (ev.origin !== window.location.origin || !ev.data || ev.data.picker_id !== pickerId) return;
          let sourceAccepted = ev.source === openedWindow || ev.source === window;
          if (!sourceAccepted) {
            document.querySelectorAll('iframe').forEach(function(frame){
              if (frame.contentWindow === ev.source) sourceAccepted = true;
            });
          }
          if (!sourceAccepted) return;
          if (ev.data.type === 'media:insert') {
            if (resolved) return;
            resolved = true;
            cleanup();
            try { if (typeof window.adamModalClose === 'function') window.adamModalClose(); } catch(e){}
            resolve(ev.data.detail || null);
          }
        } catch(e){}
      }

      document.addEventListener('media:insert', onInsert);
      if (usePlacement) document.addEventListener('jyavani:media:pick', onPick);
      window.addEventListener('message', onMessage);

      try {
        const modalOpts = Object.assign({}, opts, { onError: fail });
        backdrop = window.adamModalOpen(url, modalOpts);
        if (opts.edit) backdrop.__loadPromise.then(() => present(null)).catch(fail);
      } catch(e){
        if (usePlacement) return fail(e);
        openedWindow = window.open(url, '_blank');
        if (!openedWindow) fail(e);
        else console.warn('modal open fallback to new tab');
      }

      iv = setInterval(function(){
        const closed = openedWindow
          ? openedWindow.closed
          : backdrop ? !backdrop.isConnected : !document.getElementById('adam-modal-backdrop');
        if (closed) {
          clearInterval(iv);
          if (!resolved) { cleanup(); resolve(null); }
        }
      }, 200);
    }).then(function (selection) {
      if (!selection || typeof request.review !== 'function') return selection;
      if (!opts.form?.isConnected) return null;
      return request.review(selection);
    });
  }

  if (!window.openMediaSelector) window.openMediaSelector = openMediaSelector;
})();
