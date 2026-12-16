import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from './playwright/node_modules/playwright/index.mjs';

// Exercise the actual PHP components without accounts, writes or a running site.
const root = new URL('../', import.meta.url);
const html = execFileSync('php', ['-r', `
    require 'cfg/helpers/null_helpers.php';
    require 'cfg/helpers/time_helpers.php';
    require 'cfg/helpers/editor_helpers.php';
    function __(string $text): string { return $text; }
    foreach (['article', 'page', 'theme'] as $type) {
        foreach (['add', 'edit'] as $op) {
            $profile = content_editor_profile($type, $op, ($type === 'article' ? 'post' : $type) . '-' . $op);
            echo '<form id="' . $profile['prefix'] . '">';
            if ($op === 'edit') echo '<input type="hidden" name="id" value="42">';
            echo content_editor_render_settings($profile, ['title' => 'A "title"'], static function () use ($profile, $type, $op) {
                if ($type !== 'theme') echo content_editor_render_thumbnail($profile, [], $op === 'edit', 'de');
                if ($type !== 'article') return;
                echo '<div class="cat-accordion" data-adiwira-accordion data-open="0">
                    <button type="button" aria-controls="categories-' . $op . '">Categories</button>
                    <div class="cat-accordion-body" id="categories-' . $op . '">Example</div></div>';
            });
            echo content_editor_render_publish_row($profile, 'draft', ['draft', 'scheduled'], true);
            echo content_editor_render_meta($profile, 'Description');
            if ($type !== 'theme') echo content_editor_render_sidebar($profile, 'left', true);
            echo '</form>';
        }
    }
`], { cwd: root, encoding: 'utf8' });

const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH });
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => route.fulfill({ contentType: 'text/html', body: html }));
  await page.goto('https://example.test/');
  const asset = path => fileURLToPath(new URL('public/static/dashboard/' + path, root));
  await page.addStyleTag({ path: asset('css/style.css') });
  await page.addScriptTag({ path: asset('js/accordion.js') });
  await page.addScriptTag({ path: asset('js/content-schedule.js') });
  await page.addScriptTag({ path: asset('../js/add/media-selector.js') });
  await page.addScriptTag({ path: asset('../js/edit/thumbnail.js') });
  await page.evaluate(() => {
    window.ADIWIRA.thumbnail.initThumbnail();
    window.calls = [];
    window.adamModalOpen = url => {
      const params = new URL(url, location.origin).searchParams;
      window.calls.push(Object.fromEntries(params));
      document.dispatchEvent(new CustomEvent('media:insert', { detail: {
        picker_id: params.get('media_picker_id'), media: { id: 25, url: '/test.jpg', alt: 'Example' }
      } }));
    };
  });
  await page.evaluate(() => window.ADIWIRA.mountAccordions());
  const ids = await page.locator('[id]').evaluateAll(nodes => nodes.map(node => node.getAttribute('id')));
  assert.deepEqual(ids.filter((id, index) => ids.indexOf(id) !== index), [], 'Duplicate IDs in rendered forms');
  assert.equal(await page.locator('form').count(), 6);
  for (const width of [390, 1280]) {
    await page.setViewportSize({ width, height: 800 });
    const single = page.locator('#post-add .thumb-source-actions');
    assert.equal(await single.locator('button').count(), 1);
    assert.equal(await single.locator('.thumb-gallery-btn svg').isVisible(), true);
    const sources = page.locator('#post-edit .thumb-source-actions');
    const toggle = sources.locator('.thumb-url-btn');
    for (const expanded of [false, true, false]) {
      if ((await toggle.getAttribute('aria-expanded')) !== String(expanded)) await toggle.press('Enter');
      assert.equal(await page.locator('#post-edit [name=thumbnail]').isVisible(), expanded);
      assert.equal(await toggle.innerText(), expanded ? 'Hide URL input' : 'Insert via URL');
      const styles = await sources.locator('button').evaluateAll(buttons => buttons.map(button => {
        const { width, height, color, backgroundColor, border } = getComputedStyle(button);
        const icon = button.querySelector('svg').getBoundingClientRect();
        return { width, height, color, backgroundColor, border, iconWidth: icon.width, iconHeight: icon.height };
      }));
      assert.equal(styles.length, 2);
      assert.deepEqual(styles[0], styles[1]);
      assert.ok(styles[0].iconWidth > 0 && styles[0].iconHeight > 0);
    }
  }
  for (const form of await page.locator('form').all()) {
    const title = form.locator('[name=title]');
    const toggle = form.locator('.adam-accordion-toggle');
    assert.equal(await title.inputValue(), 'A "title"');
    await toggle.press('Enter');
    assert.equal(await title.isVisible(), false);
    assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(await page.locator('[name=title]:visible').count(), 5);
    await toggle.click();
    assert.equal(await title.isVisible(), true);
    const schedule = form.locator('[name=schedule_at]');
    assert.equal(await schedule.isDisabled(), true);
    await form.locator('[name=status]').selectOption('scheduled');
    assert.equal(await schedule.isVisible(), true);
    assert.equal(await schedule.evaluate(input => input.required && !input.disabled), true);
    assert.equal(await form.getByLabel('Meta Description').inputValue(), 'Description');
    const id = await form.getAttribute('id');
    if (id.startsWith('theme')) continue;
    assert.equal(await form.getByLabel('Sidebar Position').inputValue(), 'left');
    const picker = form.locator('.thumb-gallery-btn');
    const mediaId = form.locator('[name=thumbnail_media_id]');
    const input = form.locator('[name=thumbnail]');
    await picker.click();
    const context = await page.evaluate(() => window.calls.pop());
    assert.equal(context.media_consumer, id.split('-')[0]);
    assert.equal(context.media_content_locale, 'de');
    assert.equal(context.media_resource_id, id.endsWith('edit') ? '42' : undefined);
    assert.equal(context.media_field, 'featured');
    assert.equal(await mediaId.inputValue(), '25');
    assert.equal(await page.locator('.thumbnail-preview img').count(), 1);
    if (id.endsWith('edit')) {
      await form.locator('.thumb-url-btn').click();
      await input.fill('https://example.test/custom.jpg');
      await input.blur();
      assert.equal(await mediaId.inputValue(), '');
      assert.equal(await form.locator('.thumbnail-preview img').getAttribute('src'), 'https://example.test/custom.jpg');
      await form.locator('.thumb-clear-btn').click();
    } else {
      assert.equal(await input.getAttribute('type'), 'hidden');
      await page.evaluate(() => window.dispatchEvent(new CustomEvent('media:deleted', { detail: { deleted_ids: [25] } })));
    }
    assert.equal(await mediaId.inputValue(), '');
    assert.equal(await input.inputValue(), '');
    assert.equal(await form.locator('.thumbnail-preview img').count(), 0);
  }
  assert.deepEqual(await page.evaluate(() => window.calls), []);
  const resetForm = page.locator('#page-add');
  await resetForm.locator('.thumb-gallery-btn').click();
  await resetForm.evaluate(form => form.reset());
  assert.equal(await resetForm.locator('[name=thumbnail_media_id]').inputValue(), '');
  assert.equal(await resetForm.locator('[name=thumbnail]').inputValue(), '');
  assert.equal(await resetForm.locator('.thumbnail-preview img').count(), 0);
  await page.locator('#post-add .cat-accordion button').click();
  assert.equal(await page.locator('#categories-add').isVisible(), true);
  assert.equal(await page.locator('#categories-edit').isVisible(), false);
  await page.locator('#theme-edit [name=title]').fill('');
  await page.locator('#theme-edit .adam-accordion-toggle').click();
  await page.locator('#theme-edit').evaluate(form => form.checkValidity());
  assert.equal(await page.locator('#theme-edit [name=title]').isVisible(), true);
  assert.deepEqual(errors, []);
  console.log('PASS six profiles: scoped IDs, toggles, nesting, validation, scheduling, sidebar, metadata and thumbnail lifecycle');
} finally {
  await browser.close();
}
