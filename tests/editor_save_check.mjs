import { chromium } from './playwright/node_modules/playwright/index.mjs';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
try {
  const page = await browser.newPage();
  await page.route('**/*', route => route.fulfill({ contentType: 'text/html', body: `
    <form action="/save" data-unsaved-guard data-editor-confirm="Save?">
      <input name="slug" value="start"><input name="save_nonce" value="one">
      <button type="submit"><svg></svg>Save</button>
    </form>` }));
  await page.goto('https://example.test/');
  for (const path of ['js/editor/core-api', 'dashboard/js/unsaved-guard', 'js/edit/ajax_save']) {
    await page.addScriptTag({ path: fileURLToPath(new URL(`../public/static/${path}.js`, import.meta.url)) });
  }
  await page.evaluate(() => {
    const form = document.forms[0];
    window.calls = [];
    window.NewNotifToast = { show() {} };
    window.NewNotifConfirm = { warning: () => new Promise(resolve => window.confirmSave = resolve) };
    window.fetch = (url, options) => new Promise(resolve => {
      calls.push(options.body.get('slug'));
      window.finish = data => resolve(Response.json(data));
    });
    window.handle = JyavaniEditor.mountForm(form, { editor: { sync() {} } });
  });
  const slug = page.locator('[name=slug]');
  await slug.fill('sent');
  await page.keyboard.press('Control+s');
  await page.evaluate(() => { document.forms[0].requestSubmit(); confirmSave(false); });
  assert.deepEqual(await page.evaluate(() => calls), []);
  await page.keyboard.press('Meta+s');
  await page.evaluate(() => confirmSave(true));
  await page.evaluate(() => document.forms[0].requestSubmit());
  await slug.fill('newer');
  await page.evaluate(() => finish({ ok: true, theme: { slug: 'canonical' }, new_save_nonce: 'two' }));
  await page.waitForFunction(() => !handle.isSaving());
  assert.deepEqual(await page.evaluate(() => calls), ['sent']);
  assert.equal(await slug.inputValue(), 'newer');
  assert.equal(await page.locator('[name=save_nonce]').inputValue(), 'two');
  assert.equal(await page.locator('button svg').count(), 1);
  assert.equal(await page.evaluate(() => ADIWIRA.unsavedGuard.isDirty()), true);
  await slug.fill('canonical');
  assert.equal(await page.evaluate(() => ADIWIRA.unsavedGuard.isDirty()), false);
  console.log('PASS confirmation, shortcuts, duplicate prevention, canonical rebase, nonce and in-flight edits');

  await page.addScriptTag({ path: fileURLToPath(new URL('../public/static/components/toast/toast.js', import.meta.url)) });
  await page.evaluate(() => {
    document.forms[0].removeAttribute('data-editor-confirm');
    window.jyavaniEditorI18n = { staleForm: 'Reopen editor', checkAccess: 'Check sign-in', invalidResponse: 'Invalid response' };
    window.fetch = async (url, options) => {
      calls.push(options.body.get('slug'));
      return new Response(window.reply.body, { status: window.reply.status });
    };
  });
  await slug.fill('keep-this-draft');
  let requests = 1;
  for (const [status, body, message] of [
    [404, '<html>Not found</html>', 'Check sign-in'],
    [404, '<html>Not found</html>', 'Check sign-in'],
    [200, '{"error":"Invalid CSRF token"}', 'Reopen editor'],
    [419, '{"errors":["CSRF invalid"]}', 'Reopen editor'],
    [404, '{"error":"Item unavailable"}', 'Item unavailable'],
  ]) {
    await page.evaluate(reply => { window.reply = reply; handle.save(); }, { status, body });
    await page.waitForFunction(() => !handle.isSaving());
    const messages = await page.locator('.newnotif-toast:not(.is-leaving) .newnotif-toast__message').allTextContents();
    assert.deepEqual(messages, [message]);
    assert.equal(await slug.inputValue(), 'keep-this-draft');
    assert.equal(await page.evaluate(() => ADIWIRA.unsavedGuard.isDirty()), true);
    assert.equal(await page.evaluate(() => calls.length), ++requests);
    assert.equal(await page.locator('button[type=submit]').isEnabled(), true);
  }
  console.log('PASS recovery guidance, no automatic retry, draft preserved and specific API errors retained');
  await page.evaluate(() => {
    const form = document.forms[0];
    form.elements.save_nonce.remove();
    form.insertAdjacentHTML('beforeend', '<input type="hidden" name="csrf_token" value="old">');
    window.ADMIN_PATH = '/custom-panel';
    window.jyavaniEditorUser = 7;
    window.jyavaniEditorI18n.resumeSave = 'Keep tab open';
    window.attempts = [];
    window.fetch = async (url, options) => {
      if (!options.body) {
        attempts.push([url.pathname, options.headers['X-Editor-User']]);
        return window.signedIn ? Response.json({ok:true, csrf_token:'fresh'}) : new Response('', {status:404});
      }
      const token = options.body.get('csrf_token');
      attempts.push([token, options.body.get('slug')]);
      return Response.json(token === 'fresh' ? {ok:true, message:'Saved'} : {error:'Invalid CSRF token'});
    };
  });
  const trySave = async () => {
    await page.evaluate(() => handle.save());
    await page.waitForFunction(() => !handle.isSaving());
  };
  await trySave();
  await trySave();
  const check = ['/custom-panel/admin/editor_session.php', '7'];
  assert.deepEqual(await page.evaluate(() => attempts), [['old','keep-this-draft'], check]);
  assert.equal(await page.evaluate(() => ADIWIRA.unsavedGuard.isDirty()), true);
  await page.evaluate(() => { window.signedIn = true; });
  await slug.fill('latest-edit');
  await trySave();
  assert.deepEqual(await page.evaluate(() => attempts), [['old','keep-this-draft'], check, check, ['fresh','latest-edit']]);
  assert.equal(await page.evaluate(() => ADIWIRA.unsavedGuard.isDirty()), false);
  console.log('PASS explicit retry checks the editor account before submitting the current draft');
} finally { await browser.close(); }
