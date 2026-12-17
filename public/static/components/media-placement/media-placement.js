(function () {
  'use strict';
  if (window.JyavaniMediaPlacement) return;
  const labels = () => window.jyavaniEditorI18n || {};
  const editable = 'img[src]:not([data-media-removed])';
  function notify(message) {
    if (window.NewNotifToast?.show) window.NewNotifToast.show({ type: 'warning', message });
    else window.alert(message);
  }
  function placementKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
  }

  function fileDetails(pane, media, url) {
    const preview = pane.querySelector('[data-placement-preview]');
    const link = pane.querySelector('[data-file-link]');
    const input = pane.querySelector('[data-file-url]');
    const copy = pane.querySelector('[data-file-copy]');
    let address;
    try { address = new URL(url, document.baseURI); } catch (_) { /* An invalid src can still be removed. */ }
    const safe = address && ['http:', 'https:'].includes(address.protocol) && !address.username && !address.password;
    link.hidden = preview.parentElement.hidden = input.closest('.media-url-section').hidden = !safe;
    if (safe) {
      preview.src = link.href = input.value = address.href;
      copy.onclick = async () => {
        try { await navigator.clipboard.writeText(input.value); }
        catch (_) { input.select(); if (!document.execCommand('copy')) return; }
        window.NewNotifToast?.show({ type: 'success', message: labels().copiedUrl });
      };
    }
    const filename = media.filename || (safe ? address.pathname.split('/').pop() : '') || '';
    preview.parentElement.title = filename;
    pane.querySelector('.asset-detail-subtitle').textContent = filename;
    const bytes = Number(media.size);
    const unit = bytes > 0 ? Math.min(4, Math.floor(Math.log2(bytes) / 10)) : 0;
    const facts = {
      filename, mime: media.mime, credit: media.credit,
      dimensions: media.width && media.height ? `${media.width} × ${media.height} px` : '',
      size: bytes > 0 ? `${(bytes / 1024 ** unit).toFixed(2)} ${['B','KB','MB','GB','TB'][unit]}` : ''
    };
    for (const [name, value] of Object.entries(facts)) {
      const cell = pane.querySelector(`[data-file-fact="${name}"]`);
      cell.textContent = value || '';
      cell.parentElement.hidden = !value;
    }
    pane.querySelector('[data-placement-reused]').hidden = !media.uploadDraft?.duplicate;
  }

  // Upload, gallery and direct editing share the same authorized modal_img pane.
  function present(pane, selection, request, complete) {
    const { quickPick, showDetails, ...media } = selection || JSON.parse(pane.dataset.media);
    const options = request.placement || {};
    const edit = request.edit;
    const picker = pane.parentElement.querySelector('#mdlib-root');
    const unlinked = media?.unlinked === true && !edit?.id && !!edit?.src;
    if (!unlinked && (!media?.id || !media.url || (edit?.id && Number(edit.id) !== Number(media.id)))) return;
    const reason = options.validate?.(media);
    if (reason) {
      if (!picker) window.adamModalClose();
      notify(reason);
      return;
    }
    const protectedFile = !unlinked && (media.visibility !== 'public' || media.storage_disk !== 'public' || media.access_scope !== 'public');
    if (protectedFile && !showDetails) {
      if (!edit) complete(media);
      return;
    }
    let url = unlinked ? edit.src : media.protected_url || media.url;
    const controls = pane.elements;
    let readExtension;
    function loadFields() {
      const draft = { ...media, ...edit };
      for (const field of ['title', 'alt', 'caption']) controls[field].value = draft[field] ?? '';
      readExtension = protectedFile ? null : options.configure?.({ pane, media, draft, edit, url: edit?.src || url, editing: !!edit });
    }
    loadFields();
    function useImage() {
      if (protectedFile) return complete(media);
      const result = { ...media, url, title: controls.title.value, alt: controls.alt.value,
        caption: controls.caption.value, placement: { ...readExtension?.(), key: edit?.key || placementKey() } };
      delete result.uploadDraft;
      delete result.metadata_revision;
      complete(result);
    }
    // Direct selection still uses the same validated metadata and placement key.
    if (quickPick && !edit && pane.checkValidity()) return useImage();
    fileDetails(pane, media, url);
    pane.querySelector('.jy-media-placement-fields').hidden = protectedFile;
    const heading = pane.querySelector('.asset-detail-title');
    heading.dataset.fallback ||= heading.textContent;
    heading.textContent = controls.title.value || media.filename || heading.dataset.fallback;
    previewAlt();
    function previewAlt() { pane.querySelector('[data-media-preview]').alt = controls.alt.value; }
    controls.alt.oninput = previewAlt;
    const save = pane.querySelector('[data-save-metadata]');
    const status = pane.querySelector('[data-metadata-status]');
    const scope = pane.querySelector('[data-placement-scope]');
    if (save && picker) {
      save.hidden = protectedFile || !media.metadata_revision;
      scope.dataset.local ||= scope.textContent;
      scope.textContent = save.hidden ? scope.dataset.local : save.dataset.help;
      status.hidden = true;
      pane.addEventListener('input', () => { status.hidden = true; }, { once: true });
      save.onclick = async () => {
        if (save.hidden || save.disabled || !pane.reportValidity()) return;
        const message = (text, error = false) => {
          status.textContent = text;
          status.classList.toggle('is-error', error);
          status.hidden = false;
        };
        const body = new FormData();
        for (const name of ['title','alt','caption']) {
          if (controls[name].value !== (media[name] ?? '')) body.set(name, controls[name].value);
        }
        const extra = options.libraryFields?.({ pane, media, placement: readExtension?.() || {} });
        for (const [key, value] of Object.entries(extra || {})) {
          if (key.startsWith('media_extension[')) body.set(key, value);
        }
        if (!Array.from(body.keys()).length) return message(save.dataset.empty);
        body.set('metadata_only', '1');
        body.set('metadata_revision', media.metadata_revision);
        body.set('id', media.id);
        body.set('csrf_token', picker.querySelector('input[name="csrf_token"]').value);
        const context = JSON.parse(picker.dataset.mediaContext);
        for (const key of ['surface','consumer','resource_id','field','content_locale','selection_mode']) {
          if (context[key] != null) body.set('media_' + key, context[key]);
        }
        const locked = pane.querySelectorAll('.actions button:not(:disabled), .jy-media-placement-fields :is(input,textarea,select):not(:disabled)');
        locked.forEach(control => { control.disabled = true; });
        message(save.dataset.saving);
        try {
          const response = await fetch(picker.dataset.metadataEndpoint, { method:'POST', credentials:'same-origin', body });
          const result = await response.json();
          if (!pane.isConnected) return;
          if (!response.ok || !result.ok || Number(result.media?.id) !== Number(media.id)) {
            return message(result.error || save.dataset.error, true);
          }
          delete media.uploadDraft;
          delete media.protected_url;
          delete media.metadata_revision;
          Object.assign(media, result.media);
          url = media.url;
          loadFields();
          fileDetails(pane, media, url);
          previewAlt();
          heading.textContent = media.title || media.filename || heading.dataset.fallback;
          save.hidden = !media.metadata_revision;
          picker.dispatchEvent(new CustomEvent('jyavani:media:metadata-saved', {detail:result.media}));
          message(save.dataset.saved);
        } catch (_) {
          message(save.dataset.error, true);
        } finally {
          locked.forEach(control => { control.disabled = false; });
          pane.addEventListener('input', () => { status.hidden = true; }, { once:true });
        }
      };
    }
    const opener = document.activeElement;
    const box = pane.closest('[role=dialog]');
    const scroll = [box, pane.parentElement].map(node => node?.scrollTop);
    if (picker) picker.hidden = true;
    pane.hidden = false;
    if (box) {
      box.scrollTop = 0;
      pane.parentElement.scrollTop = 0;
      box.setAttribute('aria-label', pane.querySelector('h3').textContent);
    }
    pane.querySelector('[data-placement-cancel]').onclick = () => {
      if (!picker) return window.adamModalClose();
      pane.hidden = true;
      picker.hidden = false;
      box?.removeAttribute('aria-label');
      if (picker.contains(opener)) opener.focus({ preventScroll: true });
      if (box) box.scrollTop = scroll[0];
      pane.parentElement.scrollTop = scroll[1];
    };
    const remove = pane.querySelector('[data-placement-remove]');
    if (remove) remove.onclick = () => complete({ id: media.id, remove: true });
    pane.onsubmit = event => {
      event.preventDefault();
      if (save?.disabled) return;
      useImage();
    };
    (protectedFile ? pane.querySelector('[data-placement-cancel]') : pane.querySelector('.jy-media-placement-fields input:not(:disabled)')).focus({ preventScroll: true });
  }

  // Keep source offsets: never serialize the whole document through the DOM.
  // Skip comments, raw text and other tags (including quoted attribute values).
  function* images(html) {
    const tags = /<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<(script|style|textarea|title)\b[^>]*>[\s\S]*?<\/\1\s*>|<[a-z][\w:-]*(?:[^'"<>]|"[^"]*"|'[^']*')*>/gi;
    for (const match of html.matchAll(tags)) {
      if (!/^<img\s/i.test(match[0])) continue;
      const template = document.createElement('template');
      template.innerHTML = match[0];
      const image = template.content.querySelector(editable);
      if (!image?.getAttribute('src')?.trim()) continue;
      const start = match.index;
      const end = start + match[0].length;
      const caption = html.slice(end).match(/^\s*<figcaption>([^<]*)<\/figcaption>/i);
      if (caption) template.innerHTML = caption[0];
      yield { image, start, end, caption: caption ? template.content.textContent.trim() : image.dataset.caption || '' };
    }
  }

  function change(html, range, selected) {
    let { image, start, end } = range;
    const before = html.slice(0, start);
    const after = html.slice(end);
    const caption = after.match(/^\s*<figcaption>[^<]*<\/figcaption>/i);
    const figure = before.match(/<figure(?:\s[^<>]*)?>\s*$/i);
    const closeFigure = after.slice(caption?.[0].length || 0).match(/^\s*<\/figure>/i);
    if (selected.remove) {
      if (figure && closeFigure) {
        start -= figure[0].length;
        end += (caption?.[0].length || 0) + closeFigure[0].length;
      }
      return { start, end, text: '' };
    }
    const keep = selected.placement.preserve || [];
    if (!keep.includes('alt')) image.alt = selected.alt;
    if (!keep.includes('title')) image.title = selected.title;
    if (selected.placementSource && selected.id) {
      image.dataset.mediaId = String(selected.id);
      image.setAttribute('src', selected.placementSource);
    }
    if (image.dataset.mediaId) image.dataset.mediaUsage = selected.placement.key;
    if (Number.isInteger(selected.placement.overrides)) image.dataset.mediaOverrides = String(selected.placement.overrides);
    if (selected.placement.slug) image.dataset.mediaSlug = selected.placement.slug;
    else if (selected.placement.slug === '') delete image.dataset.mediaSlug;
    if (keep.includes('caption')) return { start, end, text: image.outerHTML };
    if (selected.caption) image.dataset.caption = selected.caption;
    else delete image.dataset.caption;
    let text = image.outerHTML;
    const label = document.createElement('figcaption');
    label.textContent = selected.caption;
    if (figure && closeFigure) {
      end += caption?.[0].length || 0;
      if (selected.caption) text += label.outerHTML;
    } else if (selected.caption && /<p>\s*$/i.test(before) && /^\s*<\/p>/i.test(after)) {
      start -= before.match(/<p>\s*$/i)[0].length;
      end += after.match(/^\s*<\/p>/i)[0].length;
      text = '<figure>' + text + label.outerHTML + '</figure>';
    }
    return { start, end, text };
  }

  function bindEditor(editor, form, context, quill, cm, url, root) {
    if (!form || !editor || !context || context.field !== 'content' || !['post','page'].includes(context.consumer)) return;
    const events = new AbortController();
    const options = { signal: events.signal };
    let editing = false;
    async function editImage(range, html) {
      if (!range || editing || !window.openMediaSelector || !range.image.getAttribute('src')) return;
      const { image } = range;
      const mode = editor.getMode();
      if ((mode === 'quill' && !quill?.isEnabled()) || (mode === 'codemirror' && cm?.getOption('readOnly'))) return;
      const revision = editor.getRevision();
      const edit = { id: Number(image.dataset.mediaId) || null, key: image.dataset.mediaUsage,
        overrides: image.dataset.mediaOverrides, hasAlt: image.hasAttribute('alt'),
        title: image.title, alt: image.alt, src: image.getAttribute('src'), caption: range.caption, slug: image.dataset.mediaSlug ?? '' };
      editing = true;
      try {
        const selected = await window.openMediaSelector({ form, context, edit, url, maxWidth: '760px' });
        if (!selected || !form.isConnected || events.signal.aborted) return;
        if (mode !== editor.getMode() || revision !== editor.getRevision() || html !== editor.getContent()) {
          notify(labels().imageConflict);
          return;
        }
        const { start, end, text } = change(html, range, selected);
        if (mode === 'codemirror') {
          cm.replaceRange(text, cm.posFromIndex(start), cm.posFromIndex(end), '+media-placement');
          editor.sync();
        } else {
          editor.setContent(html.slice(0,start) + text + html.slice(end), { ifRevision: revision, source: 'media-placement' });
        }
      } catch (error) {
        if (!events.signal.aborted) notify(labels().imageUnavailable || error.message);
      } finally { editing = false; }
    }
    if (quill) {
      quill.root.classList.add('jy-placement-enabled');
      quill.root.addEventListener('click', event => {
        if (!event.target.matches(editable) || editor.getMode() !== 'quill' || !quill.isEnabled()) return;
        event.preventDefault();
        const html = editor.getContent();
        const index = Array.from(quill.root.querySelectorAll(editable)).filter(img => img.getAttribute('src').trim()).indexOf(event.target);
        const range = Array.from(images(html))[index];
        if (range && range.image.dataset.mediaId === event.target.dataset.mediaId && range.image.getAttribute('src') === event.target.getAttribute('src')) editImage(range, html);
      }, { ...options, capture: true });
    }
    // A second, keyboard-accessible entry point for long drafts and tiny images.
    // Keep controls outside the editable HTML and resolve each occurrence afresh.
    const workspace = root || (quill?.root || cm?.getWrapperElement())?.closest('[data-primary-editor], [data-jyavani-editor-mount]');
    const menu = document.createElement('details');
    menu.className = 'jy-placement-list';
    const summary = document.createElement('summary');
    summary.setAttribute('aria-live', 'polite');
    const list = document.createElement('div');
    menu.append(summary, list);
    workspace?.append(menu);
    let frame = 0;
    let previousCount = null;
    let listedHtml = null;
    let items = [];
    function refreshList() {
      if (events.signal.aborted) return;
      const mode = editor.getMode();
      menu.hidden = mode !== 'quill' && mode !== 'codemirror';
      if (menu.hidden) return;
      const html = editor.getContent();
      if (html !== listedHtml) {
        items = Array.from(images(html));
        listedHtml = html;
      }
      if (items.length !== previousCount) {
        summary.textContent = `${labels().contentImages} (${items.length})`;
        if (previousCount === 0 && items.length) menu.open = true;
        previousCount = items.length;
      }
      if (!items.length) {
        if (!list.querySelector('small')) {
          const empty = document.createElement('small');
          empty.textContent = labels().noContentImages;
          list.replaceChildren(empty);
        }
        return;
      }
      list.querySelector('small')?.remove();
      while (list.childElementCount > items.length) list.lastElementChild.remove();
      if (!menu.open) return;
      items.forEach((range, index) => {
        const img = range.image;
        let action = list.children[index];
        if (!action) {
          action = document.createElement('button');
          action.type = 'button';
          action.className = 'btn';
          action.onclick = () => {
            if (listedHtml !== editor.getContent()) return refreshList();
            editImage(items[index], listedHtml);
          };
          list.appendChild(action);
        }
        const name = img.alt || img.title || img.getAttribute('src').split(/[?#]/)[0].split('/').filter(Boolean).pop() || '';
        const text = `${labels().editImage} ${index + 1} · ${name}`;
        if (action.textContent !== text) action.textContent = text;
      });
    }
    // Read after the engine finishes applying the edit, even when an adapter
    // stops DOM event propagation. Keep one pending refresh per editor.
    function scheduleRefresh() {
      if (!frame) frame = requestAnimationFrame(() => { frame = 0; refreshList(); });
    }
    menu.addEventListener('toggle', refreshList, options);
    const offChange = editor.on('change', scheduleRefresh);
    const offMode = editor.on('modechange', scheduleRefresh);
    form.addEventListener('reset', () => setTimeout(() => {
      if (!events.signal.aborted) scheduleRefresh();
    }, 0), options);
    refreshList();
    let clearCode = () => {};
    if (cm) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'btn jy-placement-code-edit';
      button.textContent = labels().editImage;
      button.hidden = true;
      button.setAttribute('aria-keyshortcuts', 'Alt+Enter');
      cm.getWrapperElement().append(button);
      let current = null;
      let source = null;
      let ranges = [];
      function update() {
        current = null;
        if (editor.getMode() === 'codemirror' && !cm.getOption('readOnly')) {
          const cursor = cm.indexFromPos(cm.getCursor());
          if (source === null) {
            source = cm.getValue();
            ranges = Array.from(images(source));
          }
          for (const range of ranges) {
            if (range.start > cursor) break;
            if (cursor <= range.end) { current = { range, html: source }; break; }
          }
        }
        button.hidden = !current;
      }
      const open = () => {
        update();
        if (!current) return window.CodeMirror.Pass;
        editImage(current.range, current.html);
      };
      const keys = { 'Alt-Enter': open };
      function invalidate() { source = null; current = null; button.hidden = true; }
      button.addEventListener('click', open, options);
      cm.addKeyMap(keys);
      cm.on('change', invalidate);
      cm.on('cursorActivity', update);
      cm.on('focus', update);
      clearCode = () => {
        cm.off('change', invalidate);
        cm.off('cursorActivity', update);
        cm.off('focus', update);
        cm.removeKeyMap(keys);
        button.remove();
      };
    }
    return () => {
      events.abort();
      offChange();
      offMode();
      cancelAnimationFrame(frame);
      menu.remove();
      quill?.root.classList.remove('jy-placement-enabled');
      clearCode();
    };
  }
  window.JyavaniMediaPlacement = { present, bindEditor };
})();
