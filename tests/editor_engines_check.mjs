import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from './playwright/node_modules/playwright/index.mjs';

const root = new URL('../', import.meta.url);
const shells = JSON.parse(execFileSync('php', ['-r', `
    require 'cfg/helpers/editor_helpers.php';
    foreach (['quill', 'codemirror', 'dual'] as $variant) {
        $options = ['id' => 'test-editor', 'value' => '<p>Hello</p>'];
        if ($variant !== 'dual') $options['modes'] = [$variant];
        $html[$variant] = content_editor_render_mount($options);
    }
    echo json_encode($html, JSON_THROW_ON_ERROR);
`], { cwd: root, encoding: 'utf8' }));

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
try {
  for (const [variant, html] of Object.entries(shells)) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => route.fulfill({ contentType: 'text/html', body:
      `<form data-unsaved-guard>${html}</form>` }));
    await page.goto('https://example.test/');
    const script = path => page.addScriptTag({ path: fileURLToPath(new URL('public/static/' + path, root)) });
    if (variant !== 'codemirror') {
      await script('vendor/quill/quill.min.js');
      await script('vendor/quill/quill-table.js');
      await script('js/edit/quill.js');
    }
    if (variant !== 'quill') {
      await script('vendor/codemirror/codemirror.min.js');
      for (const mode of ['xml', 'javascript', 'css', 'htmlmixed', 'clike', 'php']) {
        await script(`vendor/codemirror/mode/${mode}/${mode}.min.js`);
      }
      await script('js/edit/codemirror.js');
    }
    await script('components/media-placement/media-placement.js');
    await script('js/editor/core-api.js');
    await script('dashboard/js/unsaved-guard.js');
    await page.evaluate(async variant => {
      const form = document.querySelector('form');
      const root = document.querySelector('#test-editor');
      const canonical = root.querySelector('[data-editor-canonical]');
      const api = window.JyavaniEditor;
      const guard = window.ADIWIRA.unsavedGuard;
      const check = (ok, msg) => { if (!ok) throw new Error(`${variant}: ${msg}`); };
      const reject = async (fn, code) => {
        try { await fn(); } catch (error) { check(error.code === code, error.message); return; }
        throw new Error(`Expected ${code}`);
      };
      const source = '<?php echo "Hello"; ?>\n[[widget:sample name="entry"]]';
      if (variant === 'quill') {
        canonical.value = source;
        await reject(() => api.mount(root), 'EDITOR_LOSSY_MODE_CHANGE');
        check(!api.get(root) && canonical.value === source && !root.querySelector('.ql-editor'), 'failed mount retains original');
        canonical.value = canonical.defaultValue;
      }
      const options = variant === 'codemirror' ? {
        codeMode: 'php', references: { schema: 1, admin_base_path: '/admin', providers: [{
          syntax: 'widget', shortcode: 'sample', attribute: 'name', value_pattern: '^[a-z]+$',
          entries: { entry: { title: 'Test link', url: '/admin/?page=example' } }
        }] }
      } : { mediaContext: { surface: 'admin.content.translation', consumer: 'post', field: 'content', content_locale: 'id' } };
      const editor = api.mount(root, options);
      check(editor === api.mount(root) && !editor.isDirty(), 'idempotent clean mount');
      check(!!root.querySelector('.CodeMirror') === (variant !== 'quill'), 'CodeMirror instance count');
      check(!!root.querySelector('.ql-editor') === (variant !== 'codemirror'), 'Quill instance count');
      if (variant !== 'dual') {
        check(editor.getModes().join() === variant && editor.getMode() === variant, 'single mode');
        await reject(() => editor.setMode(variant === 'quill' ? 'codemirror' : 'quill'), 'EDITOR_MODE_UNAVAILABLE');
      } else {
        await editor.setMode('codemirror');
        check(editor.getContent().includes('Hello'), 'rich to code');
        const chooser = root.querySelector('[data-editor-modes]');
        const rich = root.querySelector('[data-editor-mode="quill"]');
        chooser.hidden = true;
        rich.disabled = true;
        await reject(() => editor.setMode('quill'), 'EDITOR_MODE_UNAVAILABLE');
        check(root.querySelector('[role=tablist]').hidden && root.querySelector('[data-editor-tab=quill]').disabled,
          'code-only field hides the visible tabs and disables rich editing');
        rich.disabled = false;
        chooser.hidden = false;
        await editor.setMode('quill');
        check(editor.getContent().includes('Hello'), 'code to rich');
        const image = key => `<img src="/shared.jpg" alt="${key}" data-media-id="42" data-media-usage="${key.repeat(32)}" data-media-slug="${key}">`;
        const menu = root.querySelector('.jy-placement-list');
        const frame = () => new Promise(resolve => requestAnimationFrame(resolve));
        check(!menu.hidden && menu.querySelector('summary').textContent.endsWith('(0)'), 'empty translation shows the image list');
        editor.setContent(`<p>${image('a')}</p>`);
        await frame();
        check(menu.open && menu.querySelectorAll('button').length === 1, 'first insertion opens the list without reloading');
        editor.insert(image('b'), { range: { mode:'quill', from:1, to:1 } });
        await frame();
        check(menu.querySelectorAll('button').length === 2, 'a second occurrence appears before switching modes or saving');
        await editor.setMode('codemirror');
        await editor.setMode('quill');
        const images = [...root.querySelectorAll('.ql-editor img')];
        check(images.length === 2 && ['a','b'].every((key,i) => images[i].alt === key && images[i].dataset.mediaId === '42'
          && images[i].dataset.mediaUsage === key.repeat(32) && images[i].dataset.mediaSlug === key), 'distinct image placements sharing a URL survive mode changes');
        let pending;
        window.openMediaSelector = ({ edit }) => new Promise(resolve => { pending = { edit, resolve }; });
        images[1].click();
        check(pending.edit.key === 'b'.repeat(32), 'click targets the occurrence, not the first matching URL');
        pending.resolve({ ...pending.edit, alt: 'Second', placement: { key: pending.edit.key, slug: 'second' } });
        await Promise.resolve();
        const edited = [...root.querySelectorAll('.ql-editor img')];
        check(edited[0].alt === 'a' && edited[1].alt === 'Second', 'a sibling image remains independent');
        editor.setContent('<p><img src="/static/img/book.jpg" alt="old">' + image('a') + '</p>');
        root.querySelector('.ql-editor img').click();
        check(pending.edit.id === null && pending.edit.src === '/static/img/book.jpg', 'URL-only images open for editing');
        pending.resolve({ id: 72, placementSource: '/static/img/book.jpg', alt: 'Book', title: 'Book cover',
          placement: { key: 'c'.repeat(32), slug: 'books' } });
        await Promise.resolve();
        const recovered = root.querySelector('.ql-editor img');
        check(recovered.dataset.mediaId === '72' && recovered.dataset.mediaSlug === 'books' && recovered.alt === 'Book'
          && root.querySelectorAll('.ql-editor img')[1].alt === 'a', 'confirmed legacy placement gains identity without changing another image');
        menu.open = true;
        await frame();
        check(menu.querySelectorAll('button').length === 2, 'image list contains the two current placements');
        menu.querySelectorAll('button')[1].click();
        check(pending.edit.key === 'a'.repeat(32), 'list selects a specific placement');
        pending.resolve(null);
        await Promise.resolve();
        menu.open = false;
        await editor.setMode('codemirror');
        editor.setContent(`<section><!-- ${image('b')} -->${image('a')}</section>`);
        const position = editor.getContent().lastIndexOf('data-media-id');
        editor.setSelection({ mode: 'codemirror', from: position, to: position });
        const editButton = root.querySelector('.jy-placement-code-edit');
        check(!editButton.hidden, 'image action at the code cursor');
        editButton.click();
        check(pending.edit.key === 'a'.repeat(32), 'code action skips commented markup');
        window.NewNotifToast = { show() {} };
        editor.setContent('<p>New draft</p>');
        pending.resolve({ remove: true });
        await frame();
        check(!menu.hidden && !menu.querySelector('button') && menu.querySelector('summary').textContent.endsWith('(0)'), 'removing the last image clears the count and actions');
        check(editor.getContent() === '<p>New draft</p>', 'a stale image edit cannot replace a newer draft');
        await editor.setMode('quill');
      }
      const start = editor.getRevision();
      editor.setContent('<p>Changed</p>');
      await reject(() => editor.setContent('stale', { ifRevision: start }), 'EDITOR_REVISION_CONFLICT');
      const snapshot = editor.snapshot();
      check(editor.isDirty() && guard.isDirty(form), 'changed draft is guarded');
      editor.markSaved(snapshot);
      check(!editor.isDirty(), 'save snapshot');
      editor.setSelection({ mode: editor.getMode(), from: 0, to: 0 });
      editor.insert('Added', { format: 'text' });
      check(editor.getContent().includes('Added'), 'insertion');
      editor.markSaved(snapshot);
      check(editor.isDirty(), 'later draft survives in-flight save');
      if (variant === 'quill') {
        const before = editor.getContent();
        await reject(() => editor.setContent('<section>unsafe</section>'), 'EDITOR_LOSSY_MODE_CHANGE');
        await reject(() => editor.insert(source), 'EDITOR_LOSSY_MODE_CHANGE');
        check(before === editor.getContent(), 'no lossy change');
      } else {
        await editor.setMode('codemirror');
        editor.setContent(source);
        if (variant === 'dual') await reject(() => editor.setMode('quill'), 'EDITOR_LOSSY_MODE_CHANGE');
        check(editor.getContent() === source, 'exact code preservation');
        if (variant === 'codemirror') {
          await new Promise(resolve => setTimeout(resolve, 250));
          const marker = root.querySelector('[data-jy-editor-reference-id]');
          check(marker && marker.getAttribute('role') === 'link', 'scoped reference marker');
          marker.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
          check(document.getElementById(marker.getAttribute('aria-controls'))?.textContent.includes('Test link'), 'reference popover');
        }
      }
      form.dispatchEvent(new Event('submit', { cancelable: true }));
      const values = new FormData(form).getAll('content');
      check(values.length === 1 && values[0] === editor.getContent(), 'one submitted content value');
      form.reset();
      await new Promise(resolve => setTimeout(resolve, 30));
      check(editor.getContent().includes('Hello') && !editor.getContent().includes('Added'), 'native reset');
      editor.destroy();
      check(!api.get(root) && !document.querySelector('.CodeMirror,.ql-editor,.jy-editor-reference-popover'), 'teardown');
      await reject(() => editor.snapshot(), 'EDITOR_DESTROYED');
      check(api.mount(root, options).getContent().includes('Hello'), 'remount');
    }, variant);
    assert.deepEqual(errors, []);
    console.log(`PASS ${variant}: isolated engine, guarded editing, submission, reset and teardown`);
    await page.close();
  }
} finally {
  await browser.close();
}
