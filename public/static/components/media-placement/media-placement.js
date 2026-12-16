(function () {
  'use strict';
  if (window.JyavaniMediaPlacement) return;
  const labels = () => window.jyavaniEditorI18n || {};
  const linked = 'img[data-media-id]:not([data-media-removed])';
  function notify(message) {
    if (window.NewNotifToast?.show) window.NewNotifToast.show({ type: 'warning', message });
    else window.alert(message);
  }
  function placementKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
  }

  // Upload, gallery and direct editing share the same authorized modal_img pane.
  function present(pane, selection, request, complete) {
    const media = selection || JSON.parse(pane.dataset.media);
    const options = request.placement || {};
    const edit = request.edit;
    const picker = pane.parentElement.querySelector('#mdlib-root');
    if (!media?.id || !media.url || (edit && Number(edit.id) !== Number(media.id))) return;
    const reason = options.validate?.(media);
    if (reason) {
      if (!picker) window.adamModalClose();
      notify(reason);
      return;
    }
    if (media.visibility !== 'public' || media.storage_disk !== 'public' || media.access_scope !== 'public') {
      if (!edit) complete(media);
      return;
    }
    const url = media.protected_url || media.url;
    const draft = { ...media, ...edit };
    const controls = pane.elements;
    const preview = pane.querySelector('[data-placement-preview]');
    preview.src = url;
    for (const field of ['title', 'alt', 'caption']) controls[field].value = draft[field] ?? '';
    const readExtension = options.configure?.({ pane, media, draft, url: edit?.src || url, editing: !!edit });
    if (picker) picker.hidden = true;
    pane.hidden = false;
    const box = pane.closest('[role=dialog]');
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
      picker.querySelector('.mdlib-is-active')?.focus();
    };
    const remove = pane.querySelector('[data-placement-remove]');
    if (remove) remove.onclick = () => complete({ id: media.id, remove: true });
    pane.onsubmit = event => {
      event.preventDefault();
      const result = { ...media, url, title: controls.title.value, alt: controls.alt.value,
        caption: controls.caption.value, placement: { ...readExtension?.(), key: edit?.key || placementKey() } };
      delete result.uploadDraft;
      complete(result);
    };
    (pane.querySelector('input:not(:disabled)') || controls.title).focus({ preventScroll: true });
  }

  // Keep source offsets: never serialize the whole document through the DOM.
  // Skip comments, raw text and other tags (including quoted attribute values).
  function* images(html) {
    const tags = /<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<(script|style|textarea|title)\b[^>]*>[\s\S]*?<\/\1\s*>|<[a-z][\w:-]*(?:[^'"<>]|"[^"]*"|'[^']*')*>/gi;
    for (const match of html.matchAll(tags)) {
      if (!/^<img\s/i.test(match[0]) || !/\sdata-media-id\s*=/i.test(match[0])) continue;
      const template = document.createElement('template');
      template.innerHTML = match[0];
      const image = template.content.querySelector(linked);
      if (!image) continue;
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
    image.alt = selected.alt;
    image.title = selected.title;
    image.dataset.mediaUsage = selected.placement.key;
    if (selected.placement.slug) image.dataset.mediaSlug = selected.placement.slug;
    else if (selected.placement.slug === '') delete image.dataset.mediaSlug;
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

  function bindEditor(editor, form, context, quill, cm, url) {
    if (!form || !editor || !context || context.field !== 'content' || !['post','page'].includes(context.consumer)) return;
    const events = new AbortController();
    const options = { signal: events.signal };
    let editing = false;
    async function editImage(range, html) {
      if (!range || editing || !window.openMediaSelector || !range.image.getAttribute('src')
          || !/^[1-9]\d*$/.test(range.image.dataset.mediaId)) return;
      const { image } = range;
      const mode = editor.getMode();
      const revision = editor.getRevision();
      const edit = { id: Number(image.dataset.mediaId), key: image.dataset.mediaUsage,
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
        if (!event.target.matches(linked) || editor.getMode() !== 'quill' || !quill.isEnabled()) return;
        event.preventDefault();
        const html = editor.getContent();
        const index = Array.from(quill.root.querySelectorAll(linked)).indexOf(event.target);
        const range = Array.from(images(html))[index];
        if (range && range.image.dataset.mediaId === event.target.dataset.mediaId) editImage(range, html);
      }, options);
    }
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
      quill?.root.classList.remove('jy-placement-enabled');
      clearCode();
    };
  }
  window.JyavaniMediaPlacement = { present, bindEditor };
})();
