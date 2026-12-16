// Primary Article/Page mode switcher. Plugin mounts use the same bar with their own buffers.
(function () {
  'use strict';
  const dashboard = window.ADIWIRA = window.ADIWIRA || {};
  const editor = dashboard.editor = dashboard.editor || {};
  let workspace = null;
  let canonical, controls, panels, bar, active;
  let pending = false;

  function isComplexHtml(html) {
    const quillApi = dashboard.quill;
    return /<\?(?:php\b|=)/i.test(html) || !quillApi || quillApi.isHtmlComplex(html);
  }

  function capture() {
    const quill = dashboard.quill?.getInstance();
    const cm = dashboard.codemirror?.getInstance();
    if (active === 'quill' && quill) canonical.value = dashboard.quill.getHTML(quill);
    if (active === 'codemirror' && cm) canonical.value = cm.getValue();
    return canonical.value;
  }

  function display(mode) {
    const cm = dashboard.codemirror?.getInstance();
    for (const [name, panel] of panels) {
      panel.hidden = name !== mode;
      panel.style.display = name === mode ? '' : 'none';
    }
    controls.get(mode).checked = true;
    active = mode;
    const content = canonical.value;
    if (mode === 'codemirror' && cm) {
      if (cm.getValue() !== content) dashboard.codemirror.setValueSilent(content);
      cm.refresh();
    } else if (mode === 'quill') {
      dashboard.quill.initQuill();
      dashboard.quill.setHTMLIfDifferent(content);
    }
    bar?.show(mode, dashboard.quill?.getInstance());
  }

  async function applyEditorMode() {
    if (!workspace) return;
    const next = [...controls.values()].find(input => input.checked)?.value;
    if (!next || !panels.has(next) || pending) {
      if (active) controls.get(active).checked = true;
      return;
    }
    if (next === active) return;
    // Read the outgoing engine, not the newly checked control. Empty drafts count too.
    const value = capture();
    let converted = false;
    if (next === 'quill' && isComplexHtml(value)) {
      controls.get(active).checked = true;
      const labels = window.jyavaniEditorI18n || {};
      pending = true;
      try {
        const approved = window.NewNotifConfirm?.warning
          ? await window.NewNotifConfirm.warning({ title: labels.switchRich, message: labels.lossy, confirmText: labels.switchRich, cancelText: labels.cancel })
          : window.confirm(labels.lossy);
        if (!approved || value !== capture()) return;
        canonical.value = dashboard.quill.stripComplexHtml(value);
        converted = true;
      } finally {
        pending = false;
      }
    }
    display(next);
    // The previous selection was restored while the asynchronous dialog was open.
    if (converted) controls.get(next).dispatchEvent(new Event('change', { bubbles: true }));
  }

  function initialize() {
    const initialMode = [...controls.values()].find(input => input.checked)?.value;
    const complex = isComplexHtml(canonical.value);
    let mode = initialMode;
    if (complex && (initialMode === 'quill' || initialMode === 'codemirror')) mode = 'codemirror';
    if (!panels.has(mode)) mode = panels.keys().next().value;
    if (mode) display(mode);
  }

  function initEditorMode() {
    const root = document.querySelector('form[data-content-editor] [data-primary-editor]');
    if (!root || workspace === root) return;
    workspace = root;
    canonical = root.querySelector('[data-editor-canonical]');
    controls = new Map();
    panels = new Map();
    for (const input of root.querySelectorAll(':scope > [data-editor-bar] [data-editor-mode]')) {
      const panel = document.getElementById(input.value + '-area');
      if (!panel || !root.contains(panel)) continue;
      controls.set(input.value, input);
      panels.set(input.value, panel);
      input.addEventListener('change', applyEditorMode);
    }
    dashboard.codemirror?.initCM();
    bar = editor.bindBar(root, dashboard.codemirror?.getInstance());
    initialize();
    root.closest('form').addEventListener('reset', event => {
      setTimeout(() => { if (!event.defaultPrevented) initialize(); }, 0);
    });
  }

  Object.assign(editor, { applyEditorMode, initEditorMode });
})();
