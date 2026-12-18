<?php
declare(strict_types=1);

if (empty($accessOwner)) return;
$activeMode = $managedMode ?? $accessData['mode'];
$selectedMode = $activeMode;
$archiveBehavior = $managedMode ? (jy_dev_lock_environment_value('ARCHIVE_BEHAVIOR') ?? 'hard') : $accessData['behavior'];
$accessValues = [];
if (!$managedMode) {
    $lines = [];
    foreach (json_decode($accessData['routes'], true) as $src => $dest) $lines[] = $src.' '.$dest;
    $accessValues = [
        'redirect' => $accessData['redirect'],
        'routes' => implode("\n", $lines),
        'files' => implode("\n", json_decode($accessData['files'], true)),
    ];
    if ($errors && is_array($accessInput) && in_array($accessInput['mode'] ?? null, ['public','dev','archive'], true)) {
        $selectedMode = $accessInput['mode'];
        if (in_array($accessInput['behavior'] ?? null, ['soft','hard'], true)) $archiveBehavior = $accessInput['behavior'];
        foreach ($accessValues as $key => $value) {
            if (is_string($accessInput[$key] ?? null)) $accessValues[$key] = $accessInput[$key];
        }
    }
}
$accessOptions = [
    'public' => [__('Public (Normal)'), __('Anyone can visit published pages. Search engine settings still apply.')],
    'dev' => [__('Dev Lock'), __('Share a private preview. Visitors need a separate password before they can view the site or sign in.')],
    'archive' => [__('Archived'), __('Only the Site Owner can browse the archive. Other visitors see a 404 unless a rule applies. Indexing is disabled.')],
];
?>
<style>
#access{scroll-margin-top:88px;--access-accent:var(--adam-primary,#5366d9)}
#access fieldset{border:0;margin:0;padding:0;min-width:0}
#access .access-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,215px),1fr));gap:12px;margin:12px 0}
#access .access-choice{display:flex;align-items:flex-start;gap:10px;padding:16px;margin:0;border:1px solid var(--adam-border-2,#8886);border-radius:12px;cursor:pointer;line-height:1.45}
#access [data-access-choice="public"]{--access-accent:#16a34a}
#access [data-access-choice="dev"]{--access-accent:#eab308}
#access [data-access-choice="archive"],#access [data-mode="archive"]{--access-accent:#ef4444}
#access .access-choice{border-color:color-mix(in srgb,var(--access-accent) 38%,var(--adam-border-2));background:color-mix(in srgb,var(--access-accent) 5%,transparent)}
#access .access-choice:has(:enabled:not(:checked)):hover{border-color:var(--access-accent);background:color-mix(in srgb,var(--access-accent) 9%,transparent)}
#access .access-choice:has(:checked){border-color:var(--access-accent);box-shadow:inset 0 0 0 1px var(--access-accent);background:color-mix(in srgb,var(--access-accent) 14%,transparent)}
#access .access-choice:has(:focus-visible){outline:2px solid currentColor;outline-offset:3px}
#access .access-choice .adam-choice{--adam-choice-accent:var(--access-accent);margin:2px 0}
@media (forced-colors:none){
  #access .access-choice .adam-choice{border:2px solid var(--access-accent);background:transparent;color:var(--access-accent)}
}
#access .access-choice small{display:block;font-size:.83rem;font-weight:400;margin-top:6px;opacity:.82}
#access .access-live{display:inline-block;font-weight:600;font-size:.71rem;border-radius:20px;padding:2px 8px;background:color-mix(in srgb,var(--access-accent) 20%,transparent);color:inherit;margin-left:6px}
#access [hidden]{display:none!important}
#access [data-mode]{border-top:1px solid var(--adam-border-2,#8884);padding-top:14px}
#access textarea{font:14px/1.5 monospace;resize:vertical;height:auto}
</style>
<div class="settings-section" id="access" data-open="1">
  <button type="button" class="settings-section-toggle" aria-expanded="true">
    <?=svg_ico('lock')?> <?=h(__('Access'))?> <span class="chevron">▸</span>
  </button>
  <div class="settings-section-body">
    <?php if ($accessError): ?><p role="alert" class="adam-error"><?=h($accessError)?></p><?php endif ?>
    <fieldset <?=$managedMode ? 'disabled' : ''?>>
      <legend><?=h($managedMode ? __('Access is controlled by the server environment.') : __('Choose one mode. Save to apply it to the entire site.'))?></legend>
      <div class="access-grid">
        <?php foreach ($accessOptions as $key => [$title, $description]): ?>
          <label class="access-choice" data-access-choice="<?=$key?>">
            <input class="adam-choice" type="radio" name="access[mode]" value="<?=$key?>" <?=$selectedMode === $key ? 'checked' : ''?>>
            <span><strong><?=h($title)?></strong><?php if ($key === $activeMode): ?><span class="access-live"><?=h(__('Active'))?></span><?php endif ?>
              <small><?=h($description)?></small>
            </span>
          </label>
        <?php endforeach ?>
      </div>
    </fieldset>
    <?php if ($managedMode === 'archive'): ?>
      <strong><?=h($archiveBehavior === 'soft' ? __('Soft Archive') : __('Hard Archive'))?></strong>
    <?php endif ?>
    <?php if (!$managedMode): ?>
    <input type="hidden" name="access[revision]" value="<?=hash('sha256', json_encode($accessData))?>">
    <fieldset data-mode="dev" <?=$selectedMode === 'dev' ? '' : 'hidden disabled'?>>
      <span class="field-note"><?=h($activeMode === 'dev' ? __('Use 12 to 72 bytes. Leave both fields empty to keep the current password.') : __('Create a separate password of 12 to 72 bytes. Leaving Dev Lock clears it.'))?></span>
      <div class="access-grid">
        <div class="form-group">
          <label for="gatepass"><?=h(__('Access password'))?></label>
          <input class="inp inp-w100" type="password" id="gatepass" name="access[password]" autocomplete="new-password">
        </div>
        <div class="form-group">
          <label for="gateconfirm"><?=h(__('Confirm password'))?></label>
          <input class="inp inp-w100" type="password" id="gateconfirm" name="access[confirm]" autocomplete="new-password">
        </div>
      </div>
    </fieldset>
    <fieldset data-mode="archive" <?=$selectedMode === 'archive' ? '' : 'hidden disabled'?>>
      <legend><?=h(__('Archive Behavior'))?></legend>
      <div class="access-grid">
        <label class="access-choice">
          <input class="adam-choice" type="radio" name="access[behavior]" value="soft" <?=$archiveBehavior === 'soft' ? 'checked' : ''?>>
          <span><strong><?=h(__('Soft Archive'))?></strong><?php if ($activeMode === 'archive' && $accessData['behavior'] === 'soft'): ?><span class="access-live"><?=h(__('Active'))?></span><?php endif ?>
            <small><?=h(__('Show the theme header, navigation, 404 template and footer. The logo and favicon stay public.'))?></small>
          </span>
        </label>
        <label class="access-choice">
          <input class="adam-choice" type="radio" name="access[behavior]" value="hard" <?=$archiveBehavior === 'hard' ? 'checked' : ''?>>
          <span><strong><?=h(__('Hard Archive'))?></strong><?php if ($activeMode === 'archive' && $accessData['behavior'] === 'hard'): ?><span class="access-live"><?=h(__('Active'))?></span><?php endif ?>
            <small><?=h(__('Return an empty 404 response. Hide the theme and site identity.'))?></small>
          </span>
        </label>
      </div>
      <p class="field-note" data-soft <?=$archiveBehavior === 'soft' ? '' : 'hidden'?>><?=h(__('Edit the 404 - Not Found slot in Theme Customizer to use a Theme post. Its content will be public.'))?></p>
      <div class="form-group">
        <label for="destination"><?=h(__('Homepage redirect (optional)'))?></label>
        <input class="inp inp-w100" type="url" id="destination" name="access[redirect]" placeholder="https://example.org/" value="<?=h($accessValues['redirect'])?>">
      </div>
      <div class="access-grid">
        <div class="form-group">
          <label for="routes"><?=h(__('Permanent redirects and retired URLs'))?></label>
          <textarea class="inp inp-w100" id="routes" name="access[routes]" rows="3" placeholder="/old/ https://example.org/new/&#10;/retired/ 410"><?=h($accessValues['routes'])?></textarea>
          <span class="field-note"><?=h(__('One path and HTTPS destination per line. Use 410 to retire a URL.'))?></span>
        </div>
        <div class="form-group">
          <label for="files"><?=h(__('Public files (one exact path per line)'))?></label>
          <textarea class="inp inp-w100" id="files" name="access[files]" rows="3" placeholder="/static/files/2026/01/report.pdf"><?=h($accessValues['files'])?></textarea>
        </div>
      </div>
    </fieldset>
    <span class="field-note" data-private <?=$selectedMode === 'public' ? 'hidden' : ''?>><?=h(__('Direct uploads require server protection. Verify access in a private window.'))?></span>
    <script>
    (function () {
      const section = document.getElementById('access');
      function updateAccess() {
        const mode = section.querySelector('input[name="access[mode]"]:checked').value;
        section.querySelectorAll('[data-mode]').forEach(panel => {
          panel.disabled = panel.hidden = panel.dataset.mode !== mode;
        });
        section.querySelector('[data-soft]').hidden = !section.querySelector('input[value="soft"]').checked;
        section.querySelector('[data-private]').hidden = mode === 'public';
      }
      section.addEventListener('change', updateAccess);
      window.addEventListener('pageshow', updateAccess);
      updateAccess();
    })();
    </script>
    <?php endif ?>
  </div>
</div>
