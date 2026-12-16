import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from './playwright/node_modules/playwright/index.mjs';

const root = new URL('../', import.meta.url);
const bar = execFileSync('php', ['-r', `
  require 'cfg/helpers/editor_helpers.php';
  echo content_editor_render_bar('post-edit', ['quill'=>'Quill', 'codemirror'=>'CodeMirror', 'custom'=>'Visual'], 'quill');
`], { cwd: root, encoding: 'utf8' });
const asset = name => fileURLToPath(new URL('public/static/' + name, root));
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
try {
  const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
  page.setDefaultTimeout(5000);
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.setContent(`<!doctype html><html class="theme-dark"><body>
    <div id="unrelated-area">Outside</div>
    <form id="post-edit-form" data-content-editor data-unsaved-guard>
      <div class="jy-editor-workspace" data-primary-editor>
        ${bar}
        <textarea hidden name="content" id="content-textarea" data-editor-canonical>&lt;p&gt;Initial&lt;/p&gt;</textarea>
        <div class="adam-quill adam-quill--auto" id="quill-area"><div id="quill-editor"></div></div>
        <div id="codemirror-area" style="display:none"><textarea id="cm-textarea"></textarea></div>
        <div id="custom-area" style="display:none"><a href="#builder">Open</a></div>
      </div>
    </form><div style="height:120vh"></div></body></html>`);
  for (const path of ['vendor/quill/quill.snow.css', 'vendor/codemirror/codemirror.min.css', 'dashboard/css/style.css']) {
    await page.addStyleTag({ path: asset(path) });
  }
  for (const path of ['vendor/quill/quill.min.js', 'vendor/quill/quill-table.js', 'vendor/codemirror/codemirror.min.js',
    'js/edit/quill.js', 'js/edit/codemirror.js', 'js/edit/editor_mode.js', 'js/editor/core-api.js', 'js/edit/main-init.js']) {
    await page.addScriptTag({ path: asset(path) });
  }
  await page.evaluate(async () => {
    window.jyavaniEditorI18n = { switchRich: 'Switch', lossy: 'Convert?', cancel: 'Cancel' };
    window.editor = await JyavaniEditor.ready();
  });
  const tab = name => page.getByRole('tab', { name, exact: true });
  const tools = command => page.locator(`[data-code-command="${command}"]`);
  const content = () => page.evaluate(() => editor.getContent());
  const setContent = text => page.evaluate(text => editor.setContent(text), text);
  const selected = async name => {
    await page.locator(`[data-primary-editor][data-active-editor="${name}"]`).waitFor();
    assert.equal(await page.getByRole('tabpanel').count(), 1);
    assert.equal(await page.getByRole('tab', { selected: true }).getAttribute('data-editor-tab'), name);
    assert.equal(await page.evaluate(() => new FormData(document.forms[0]).get('editor_mode')), name);
    assert.equal(await page.locator('[data-editor-bar] .ql-toolbar').isVisible(), name === 'quill');
    assert.equal(await page.locator('[data-code-tools]').isVisible(), name === 'codemirror');
  };
  await selected('quill');
  assert.equal(await page.getByRole('radio').count(), 0);
  await page.addScriptTag({ path: asset('dashboard/js/unsaved-guard.js') });
  await page.addScriptTag({ path: asset('js/edit/ajax_save.js') });
  await page.evaluate(() => { window.lifecycle = JyavaniEditor.mountForm(document.forms[0]); });
  await tab('Visual').click();
  await selected('custom');
  assert.equal(await page.evaluate(() => ADIWIRA.unsavedGuard.isDirty(document.forms[0])), false);
  assert.equal(await page.evaluate(() => lifecycle.ownsMode()), false);
  await page.locator('#custom-area').evaluate(panel => panel.setAttribute('data-editor-launcher', ''));
  assert.equal(await page.evaluate(() => lifecycle.ownsMode()), true);
  await tab('Quill').click();
  await setContent('<p>Unsaved draft</p>');
  await tab('Quill').press('ArrowRight');
  await page.keyboard.press('Enter');
  await selected('codemirror');
  assert.match(await content(), /Unsaved draft/);
  await setContent('line one\nline two');
  await page.evaluate(() => editor.setSelection({ mode:'codemirror', from:0, to:8 }));
  await tools('indentMore').click();
  assert.match(await content(), /^  line one/);
  await tools('undo').click();
  assert.equal(await content(), 'line one\nline two');
  await tools('redo').click();
  await tools('indentLess').click();
  assert.equal(await content(), 'line one\nline two');
  await tools('wrap').click();
  assert.equal(await tools('wrap').getAttribute('aria-pressed'), 'false');
  const complex = '<section>Keep this markup</section>';
  await setContent(complex);
  await tab('Visual').click();
  await selected('custom');
  assert.equal(await page.locator('#unrelated-area').isVisible(), true);
  assert.equal(await content(), complex);
  await tab('CodeMirror').click();
  assert.equal(await content(), complex);
  page.once('dialog', dialog => dialog.dismiss());
  await tab('Quill').click();
  await selected('codemirror');
  assert.equal(await content(), complex);
  page.once('dialog', dialog => dialog.accept());
  await tab('Quill').click();
  await selected('quill');
  assert.doesNotMatch(await content(), /<section>/);
  await tab('CodeMirror').click();
  await setContent('<p>Restored</p>');
  await tab('Quill').click();
  await selected('quill');
  assert.match(await content(), /Restored/);
  await setContent('<p>Long document</p>'.repeat(120));
  await page.evaluate(() => window.scrollTo(0, 500));
  const sticky = await page.locator('[data-editor-bar]').evaluate(el => ({
    y: el.getBoundingClientRect().top, offset: parseFloat(getComputedStyle(el).top),
    outside: el.parentElement.getBoundingClientRect().top, width: el.scrollWidth - el.clientWidth
  }));
  assert.ok(sticky.outside < 0 && Math.abs(sticky.y - sticky.offset) < 2 && sticky.width <= 1, JSON.stringify(sticky));
  await tab('Visual').click();
  await selected('custom');
  await tab('Quill').click();
  assert.equal((await content()).match(/Long document/g).length, 120);
  assert.deepEqual(errors, []);
  console.log('PASS sticky tabs, keyboard navigation, code tools, extension isolation, loss prevention and draft preservation');
} finally { await browser.close(); }
