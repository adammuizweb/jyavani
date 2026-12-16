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
} finally { await browser.close(); }
