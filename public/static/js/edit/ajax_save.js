// Shared lifecycle for explicit Core forms and plugin-owned editor mounts.
(function () {
  'use strict';
  const api = window.JyavaniEditor;
  if (!api || api.mountForm) return;
  const forms = new WeakMap();

  function notify(type, message) {
    if (window.NewNotifToast?.show) return window.NewNotifToast.show({ type, message });
    window.alert(message);
  }

  function recoveryMessage(response, data, labels) {
    // Some editor extensions return a JSON error with HTTP 200 for a stale form.
    if (response.status === 419 || data?.error === 'Invalid CSRF token' || data?.error === 'CSRF invalid') {
      return labels.staleForm;
    }
    // A masked dashboard response is HTML. Keep specific JSON errors from the save handler.
    if (response.status === 401 || (response.status === 404 && !data)) return labels.checkAccess;
    return null;
  }

  function coreValues(data) {
    const record = data.post || data.page || data.theme;
    return { slug: record?.slug, ...data.dates };
  }

  // Mirror social_excerpt without inserting draft markup into the page.
  function socialExcerpt(html) {
    const decoder = document.createElement('textarea');
    decoder.innerHTML = html
      .replace(/<\?[\s\S]*?(?:\?>|$)|<!--[\s\S]*?(?:-->|$)|<(script|style|template|noscript|svg)\b[^>]*>[\s\S]*?(?:<\/\1\s*>|$)/gi, ' ')
      .replace(/<\/?(?:address|article|aside|blockquote|br|div|figcaption|h[1-6]|hr|li|p|section|td|th|tr|ul|ol)\b[^>]*>/gi, ' ')
      .replace(/<[^>]+>/g, '').replace(/</g, '&lt;');
    const text = decoder.value
      .replace(/\[\[\s*widget:[\s\S]*?\]\]|\[\/?(?:post_cat_shortcode|private_pdf|private_file|protected_file|video)\b[^\]]*\]/gi, ' ')
      .replace(/[\s\u200b]+/gu, ' ').trim();
    const chars = Array.from(text);
    return chars.length > 160 ? chars.slice(0, 157).join('') + '...' : text;
  }

  function mountSocialPreview(form, editor, signal) {
    const panel = form.querySelector('[data-social-preview]');
    if (!panel || signal.aborted) return;
    const config = panel.dataset;
    const image = panel.querySelector('img');
    const field = name => form.elements.namedItem(name)?.value?.trim();
    let timer;
    function render() {
      if (!panel.open || signal.aborted) return;
      panel.querySelector('[data-preview-title]').textContent = field('title') || config.title;
      const custom = config.custom === '1' && field('meta_description');
      panel.querySelector('[data-preview-description]').textContent = custom
        || socialExcerpt(editor?.getContent() ?? field('content') ?? '') || config.description;
      const value = field('thumbnail') ?? config.thumbnail;
      let src = config.image;
      if (/^(?:https?:\/\/|\/(?!\/))/i.test(value) && !/[\s\\]/.test(value)) {
        try {
          const url = new URL(value, config.origin);
          if (!url.username && !url.password) src = url.href;
        } catch { /* Keep the site default for incomplete URLs. */ }
      }
      if (src !== (image.getAttribute('src') || '')) {
        image.hidden = true;
        if (src) image.src = src;
        else image.removeAttribute('src');
      }
    }
    function schedule() {
      clearTimeout(timer);
      if (panel.open) timer = setTimeout(render, 150);
    }
    image.addEventListener('load', () => { image.hidden = false; }, { signal });
    image.addEventListener('error', () => { image.hidden = true; }, { signal });
    panel.addEventListener('toggle', render, { signal });
    form.addEventListener('input', schedule, { signal });
    form.addEventListener('change', schedule, { signal });
    const off = editor?.on?.('change', schedule);
    signal.addEventListener('abort', () => { clearTimeout(timer); off?.(); }, { once: true });
    render();
  }

  function mountForm(form, options = {}) {
    if (!(form instanceof HTMLFormElement)) throw new TypeError('Expected an editor form.');
    if (forms.has(form)) return forms.get(form);
    const native = form.dataset.editorSubmit === 'native';
    const primary = form.hasAttribute('data-content-editor') && !options.editor;
    const events = new AbortController();
    const button = form.querySelector('button[type="submit"]');
    let busy = false;
    let recoveryNotice = null;
    let needsSessionCheck = false;

    function showRecovery(message) {
      recoveryNotice?.querySelector?.('.newnotif-toast__close')?.click();
      recoveryNotice = notify('error', message);
    }

    // Only called on the next explicit Save. Never replay a rejected write.
    async function resumeSession(field, body) {
      const url = new URL(window.ADMIN_PATH + '/admin/editor_session.php', location.origin);
      if (url.origin !== location.origin) return false;
      const response = await fetch(url, {
        credentials: 'same-origin', mode: 'same-origin', cache: 'no-store', redirect: 'error',
        signal: events.signal, headers: {
          'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json',
          'X-Editor-User': String(window.jyavaniEditorUser)
        }
      });
      if (!response.ok) return false;
      const session = await response.json().catch(() => null);
      if (session?.ok !== true || typeof session.csrf_token !== 'string' || !session.csrf_token) return false;
      if (events.signal.aborted || !form.isConnected || field.form !== form) return false;
      field.value = session.csrf_token;
      body.set('csrf_token', session.csrf_token);
      return true;
    }
    const dates = [];
    for (const wrapper of form.querySelectorAll('[data-editor-date]')) {
      const manual = wrapper.querySelector('[data-editor-manual]');
      const input = wrapper.querySelector('input[type="datetime-local"]');
      const note = wrapper.querySelector('.field-note');
      function update() {
        input.disabled = !manual.checked;
        input.required = manual.checked;
        note.hidden = manual.checked;
      }
      manual.addEventListener('change', update, { signal: events.signal });
      form.addEventListener('reset', () => queueMicrotask(update), { signal: events.signal });
      update();
      dates.push(input);
    }

    function ownsMode() {
      const mode = form.querySelector('input[name="editor_mode"]:checked')?.value;
      // Launchers leave the captured draft in Core; other extension modes own submission.
      return !primary || !mode || mode === 'quill' || mode === 'codemirror'
        || !!form.querySelector('[data-primary-editor] [data-editor-launcher]:not([hidden])');
    }

    async function submit(event) {
      if (event.defaultPrevented || !ownsMode()) return;
      if (busy) { event.preventDefault(); return; }
      if (dates.some(input => !input.reportValidity())) { event.preventDefault(); return; }
      const labels = window.jyavaniEditorI18n || {};
      const editor = options.editor || (primary ? api.current() : null);
      if (native) {
        try {
          if (!editor) throw new Error('Editor is not ready');
          editor.sync();
        } catch (error) {
          event.preventDefault();
          notify('error', labels.failedToSave);
          return;
        }
        busy = true;
        queueMicrotask(() => {
          if (event.defaultPrevented) busy = false;
          else if (button) button.disabled = true;
        });
        return;
      }

      event.preventDefault();
      busy = true;
      const original = button && [...button.childNodes];
      const disabled = button?.disabled;
      try {
        const prompt = form.dataset.editorConfirm;
        if (prompt) {
          const approved = window.NewNotifConfirm?.warning
            ? await window.NewNotifConfirm.warning({ title: labels.saveTitle, message: prompt, confirmText: labels.confirm, cancelText: labels.cancel })
            : window.confirm(prompt);
          if (!approved || !form.isConnected || events.signal.aborted) return;
        }
        if (!editor || !ownsMode()) throw new Error('Editor is not ready');
        const action = new URL(form.getAttribute('action') || '', location.href);
        if (!form.getAttribute('action') || action.origin !== location.origin) throw new Error('Invalid editor action');
        const snapshot = editor.snapshot ? editor.snapshot() : { content: editor.sync() };
        const guard = window.ADIWIRA?.unsavedGuard;
        const submitted = guard?.capture(form);
        const body = new FormData(form);
        body.set('ajax', '1');
        if (button) { button.disabled = true; button.textContent = labels.saving; }
        form.setAttribute('aria-busy', 'true');
        const csrf = form.elements.namedItem('csrf_token');
        const canResume = csrf instanceof HTMLInputElement && csrf.type === 'hidden' && !csrf.disabled
          && !form.elements.namedItem('save_nonce') && window.jyavaniEditorUser > 0 && Boolean(window.ADMIN_PATH);
        if (needsSessionCheck) {
          const ready = canResume && await resumeSession(csrf, body);
          if (events.signal.aborted || !form.isConnected || !ownsMode()) return;
          if (!ready) { showRecovery(labels.checkAccess); return; }
          needsSessionCheck = false;
        }
        const response = await fetch(action, {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', body,
          signal: events.signal, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
        });
        const data = await response.json().catch(() => null);
        if (events.signal.aborted || !form.isConnected) return;
        const succeeded = response.ok && (options.success ? options.success(data) : data?.ok === true);
        const recovery = !succeeded && recoveryMessage(response, data, labels);
        if (recovery) {
          needsSessionCheck = canResume;
          showRecovery(canResume ? labels.resumeSave : recovery);
          return;
        }
        recoveryNotice?.querySelector?.('.newnotif-toast__close')?.click();
        recoveryNotice = null;
        if (!succeeded) {
          const messages = Array.isArray(data?.errors) ? data.errors.join('\n') : '';
          notify('error', messages || data?.error || data?.message || (data ? labels.failedToSave : labels.invalidResponse));
          return;
        }

        const canonical = {};
        for (const [name, value] of Object.entries((options.values || coreValues)(data))) {
          const field = form.elements.namedItem(name);
          if (!field || typeof value !== 'string') continue;
          if (!body.has(name)) {
            if (dates.includes(field) && field.disabled) field.value = value;
            continue;
          }
          canonical[name] = value;
          if (field.value === body.get(name)) field.value = value;
        }
        const nonce = form.elements.namedItem('save_nonce');
        if (nonce && data.new_save_nonce) nonce.value = data.new_save_nonce;
        const stamp = form.querySelector('[data-editor-updated]');
        if (stamp && data.updated_at) stamp.textContent = data.updated_at;
        editor.markSaved?.(snapshot);
        if (submitted) guard.markSaved(submitted, canonical, form);
        notify('success', data.message || labels.saved);
        options.onSaved?.(data);
      } catch (error) {
        if (!events.signal.aborted) {
          console.error('Editor save failed', error);
          notify('error', labels.failedToSave);
        }
      } finally {
        busy = false;
        form.removeAttribute('aria-busy');
        if (button) { button.disabled = disabled; button.replaceChildren(...original); }
      }
    }

    const handle = {
      save() { if (!busy && form.isConnected) form.requestSubmit(); },
      isSaving: () => busy,
      ownsMode,
      destroy() { events.abort(); forms.delete(form); }
    };
    form.addEventListener('submit', submit, { signal: events.signal });
    if (native) window.addEventListener('pageshow', event => {
      if (event.persisted && busy) { busy = false; if (button) button.disabled = false; }
    }, { signal: events.signal });
    if (form.querySelector('[data-social-preview]')) {
      const ready = primary ? api.ready() : Promise.resolve(options.editor);
      ready.then(editor => mountSocialPreview(form, editor, events.signal));
    }
    forms.set(form, handle);
    return handle;
  }

  function currentForm(target) {
    const active = target?.closest?.('form');
    if (active) return forms.get(active);
    const registered = Array.from(document.forms).filter(form => forms.has(form));
    return registered.length === 1 ? forms.get(registered[0]) : null;
  }
  document.addEventListener('keydown', event => {
    if (event.defaultPrevented || !(event.ctrlKey || event.metaKey) || event.altKey || event.key.toLowerCase() !== 's') return;
    const handle = currentForm(event.target);
    if (!handle?.ownsMode()) return;
    event.preventDefault();
    event.stopPropagation();
    if (!event.repeat) handle.save();
  }, true);
  api.mountForm = mountForm;
  window.ADIWIRA = window.ADIWIRA || {};
  window.ADIWIRA.save = { ...window.ADIWIRA.save, ajaxSave: () => currentForm(document.activeElement)?.save() };
})();
