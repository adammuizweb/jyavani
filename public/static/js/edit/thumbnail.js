(function () {
  'use strict';
  const dashboard = window.ADIWIRA = window.ADIWIRA || {};
  if (dashboard.thumbnail?.mount) {
    dashboard.thumbnail.initThumbnail();
    return;
  }
  const mounted = new WeakMap();

  function imageUrl(value) {
    if (!value) return null;
    try {
      const url = new URL(value, document.baseURI);
      return ['https:', 'http:'].includes(url.protocol) ? url : null;
    } catch (_) { return null; }
  }

  function deleted(detail, id, url) {
    const ids = Array.isArray(detail.deleted_ids) ? detail.deleted_ids : [detail.id];
    if (id && ids.some(value => Number(value) > 0)) return ids.some(value => String(value) === id);
    const current = imageUrl(url);
    if (!current) return false;
    const urls = Array.isArray(detail.deleted_urls) ? detail.deleted_urls : [detail.url];
    return urls.some(value => {
      const removed = imageUrl(value);
      return removed && removed.origin === current.origin && removed.pathname === current.pathname;
    });
  }

  function mount(root) {
    if (mounted.has(root)) return mounted.get(root);
    const form = root.closest('form');
    const gallery = root.querySelector('.thumb-gallery-btn, #btn-open-media-for-thumb');
    const edit = root.querySelector('[data-edit-thumbnail]');
    const input = root.querySelector('[name="thumbnail"]');
    const mediaId = root.querySelector('[name="thumbnail_media_id"]');
    const recovery = root.querySelector('[data-thumbnail-candidate]');
    const preview = root.querySelector('.thumbnail-preview, #thumbnail-preview');
    const clear = root.querySelector('.thumb-clear-btn, #thumbnail-clear');
    const toggle = root.querySelector('.thumb-url-btn, #btn-toggle-url-input');
    if (!form || !gallery || !input || !mediaId || !preview || !clear) return;

    // Old forms have no profile metadata. Named controls can shadow form.id.
    const formId = form.getAttribute('id') || '';
    const consumer = root.dataset.consumer || (formId.includes('page') ? 'page' : 'post');
    const operation = root.dataset.operation || (formId.includes('add') ? 'add' : 'edit');
    const stateKey = operation === 'add' ? '__ADIWIRA_THUMBNAIL_MEDIA' : '__ADIWIRA_EDIT_THUMBNAIL_MEDIA';
    const original = { url: input.value.trim(), id: mediaId.value };
    let selected = original;
    let revision = 0;
    const events = new AbortController();
    const options = { signal: events.signal };

    function editableId() {
      return mediaId.value || (input.value.trim() === original.url ? recovery?.dataset.thumbnailCandidate : '');
    }

    function sync() {
      const url = input.value.trim();
      if (url !== selected.url) {
        selected = { url, id: '' };
        mediaId.value = '';
        if (recovery) recovery.value = '';
        preview.replaceChildren();
        revision++;
      }
      if (gallery.id === 'btn-open-media-for-thumb') window[stateKey] = url ? selected : null;
      clear.hidden = !url;
      if (edit) edit.hidden = !(window.JyavaniMediaPlacement && form.querySelector('[data-featured-placement]') && url && editableId());
      clear.style.removeProperty('display');
    }

    function render() {
      preview.replaceChildren();
      if (!imageUrl(selected.url)) return;
      const image = document.createElement('img');
      image.alt = selected.alt || selected.title || '';
      image.src = selected.url;
      if (selected.id) image.dataset.mediaId = selected.id;
      preview.appendChild(image);
    }

    function select(media, recovered = false) {
      revision++;
      selected = media;
      mediaId.value = media.id || '';
      if (recovery) recovery.value = recovered ? '1' : '';
      input.value = media.url;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    input.addEventListener('input', sync, options);
    input.addEventListener('change', () => { sync(); render(); }, options);
    clear.addEventListener('click', () => select({ url: '', id: '' }), options);
    if (toggle && input.type !== 'hidden') {
      const label = toggle.querySelector('span') || toggle;
      const showLabel = label.textContent;
      input.hidden = input.hidden || input.style.display === 'none';
      input.style.removeProperty('display');
      toggle.addEventListener('click', () => {
        input.hidden = !input.hidden;
        toggle.setAttribute('aria-expanded', String(!input.hidden));
        label.textContent = input.hidden ? showLabel : (toggle.dataset.hideLabel || showLabel);
        if (!input.hidden) input.focus();
      }, options);
    }

    async function choose(editing) {
      const request = ++revision;
      const id = editing ? Number(editableId()) : null;
      if (editing && !id) return;
      try {
        const result = await window.openMediaSelector({
          form,
          edit: editing ? { id } : null,
          context: {
            surface: 'admin.content.editor', consumer, field: 'featured',
            resource_id: form.querySelector('input[name="id"]')?.value || null,
            content_locale: gallery.dataset.contentLocale || null
          }
        });
        if (!result || request !== revision || !root.isConnected) return;
        const media = window.normalizeMedia(result);
        if (media?.url && imageUrl(media.url.trim())) {
          if (editing && (Number(media.id) !== id || Number(editableId()) !== id)) return;
          if (!editing) select({ ...media, url: media.url.trim() });
          else if (!mediaId.value) select({ ...media, url: original.url }, true);
          form.dispatchEvent(new CustomEvent('jyavani:media:featured', { bubbles: true, detail: media }));
        }
      } catch (error) {
        if (request !== revision) return;
        console.error('Thumbnail selector error', error);
        if (root.dataset.unavailable) window.NewNotifToast?.show({ type: 'error', message: root.dataset.unavailable });
      }
    }
    gallery.addEventListener('click', () => choose(false), options);
    edit?.addEventListener('click', () => choose(true), options);
    preview.addEventListener('click', event => {
      if (edit && !edit.hidden && event.target.matches('img')) choose(true);
    }, options);

    form.addEventListener('reset', event => queueMicrotask(() => {
      if (event.defaultPrevented || events.signal.aborted) return;
      revision++;
      // Hidden inputs reflect their value into the attribute, so a native
      // reset alone cannot restore the original gallery identity.
      selected = original;
      input.value = original.url;
      mediaId.value = original.id;
      if (recovery) recovery.value = '';
      sync();
      render();
    }), options);
    const handle = {
      removeDeleted(detail) {
        if (!deleted(detail, editableId(), input.value)) return;
        select({ url: '', id: '' });
        preview.textContent = root.dataset.removed || '';
      },
      destroy() {
        revision++;
        events.abort();
        mounted.delete(root);
      }
    };
    mounted.set(root, handle);
    sync();
    return handle;
  }

  function eachRoot(scope, callback) {
    const selector = '[data-editor-thumbnail]';
    if (scope.matches?.(selector)) callback(scope);
    scope.querySelectorAll(selector).forEach(callback);
    const legacy = scope.querySelector('#btn-open-media-for-thumb');
    if (legacy && !legacy.closest(selector) && legacy.form) callback(legacy.form);
  }

  function initThumbnail(scope = document) { eachRoot(scope, mount); }
  function removeDeleted(detail) {
    if (!detail || typeof detail !== 'object') return;
    eachRoot(document, root => mounted.get(root)?.removeDeleted(detail));
  }
  document.addEventListener('media:deleted', event => removeDeleted(event.detail));
  window.addEventListener('media:deleted', event => removeDeleted(event.detail));
  window.addEventListener('message', event => {
    if (event.origin === location.origin && event.data?.type === 'media:deleted') removeDeleted(event.data.detail);
  });
  dashboard.thumbnail = { ...dashboard.thumbnail, initThumbnail, mount };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => initThumbnail());
  else initThumbnail();
})();
