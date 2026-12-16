import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from './playwright/node_modules/playwright/index.mjs';

// Exercise both library hosts and a placement together, without a database or a login.
const root = new URL('../', import.meta.url);
const html = execFileSync('php', ['-r', `
  require 'cfg/helpers/null_helpers.php';
  require 'cfg/helpers/media_detail.php';
  function __(string $s): string { return $s; }
  foreach ([false, true] as $modal) {
      echo '<section class="asset-detail"><h3 class="asset-detail-title">Original</h3><a class="asset-detail-open"></a>';
      echo '<form data-media-detail="library" data-media-id="7" data-unsaved-guard><input type="hidden" name="id" value="7">';
      media_detail_library_fields(['title'=>'Original', 'visibility'=>'public', 'target_url'=>'https://example.test/page'], $modal);
      echo '<input data-media-url readonly><button type="button">Save</button></form></section>';
  }
  echo '<form data-media-detail="placement">';
  media_detail_metadata();
  echo '<button type="button">Apply</button></form>';
`], { cwd: root, encoding: 'utf8' });

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
try {
  const page = await browser.newPage();
  await page.route('https://example.test/', route => route.fulfill({ contentType: 'text/html', body: html }));
  await page.goto('https://example.test/');
  for (const script of ['dashboard/js/unsaved-guard.js', 'components/media-detail/media-detail.js']) {
    await page.addScriptTag({ path: fileURLToPath(new URL('public/static/' + script, root)) });
  }
  const result = await page.evaluate(async () => {
    const [library, picker, draft] = document.forms;
    const guard = window.ADIWIRA.unsavedGuard;
    const saves = [];
    const notifications = [];
    let resolve;
    window.fetch = (_, { body }) => new Promise(done => {
      saves.push([body.get('title'), body.get('target_url')]);
      resolve = done;
    });
    for (const form of document.forms) {
      form.addEventListener('jyavani:media:saved', () => notifications.push(form.elements.title.value));
    }
    const save = form => window.JyavaniMediaDetail.save(form.querySelector('button'), '/save');
    await save(draft);
    picker.elements.title.value = 'First';
    const pending = save(picker);
    await save(picker);
    picker.elements.title.value = 'Second';
    resolve(Response.json({ ok: true, media: { id: 7, title: 'First', url: '/media/first/' } }));
    await pending;
    const dirty = guard.isDirty(picker);
    const retry = save(picker);
    resolve(new Response('Not JSON', { status: 200 }));
    const failed = await retry.then(() => false, () => true);
    return { saves, notifications, dirty, failed, stillDirty: guard.isDirty(picker),
      url: picker.querySelector('[data-media-url]').value, otherUrl: library.querySelector('[data-media-url]').value };
  });
  assert.deepEqual(result, {
    saves: [['First', 'https://example.test/page'], ['Second', 'https://example.test/page']],
    notifications: ['Second'], dirty: true, failed: true, stillDirty: true,
    url: 'https://example.test/media/first/', otherUrl: ''
  });
  console.log('PASS library save isolation, draft exclusion, duplicate saves, newer edits and malformed responses');
} finally {
  await browser.close();
}
