<?php
declare(strict_types=1);

// /adiwira/admin/themes/edit.php
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$user_id] = adiwira_require_permission_scope($pdo, 'core.theme_content.read', false);
$user_role = authorization_active_legacy_role($pdo, $user_id);
$isAdmin = ($user_role === 'admin');

if (function_exists('ensure_session_started')) {
    ensure_session_started(false);
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!function_exists('slugify')) {
    function slugify(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\-]+/u', '-', $text);
        $text = preg_replace('/[-]{2,}/', '-', $text);
        $text = trim((string)$text, '-');
        return $text ?: bin2hex(random_bytes(4));
    }
}

$base = ADMIN_BASE_PATH;
$return_to = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_REQUEST['return_to'] ?? ''), $base . '/?page=admin/themes/index')
    : ($base . '/?page=admin/themes/index');

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo '<p>' . __('Invalid theme ID.') . '</p>';
    return;
}

$sql = "SELECT * FROM posts WHERE id = :id AND type = 'theme' AND is_deleted = 0 LIMIT 1";
$params = [':id' => $id];

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$theme = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$theme) {
    http_response_code(404);
    echo '<p>' . __('Theme not found.') . '</p>';
    return;
}
$editorContext = authorization_editor_context($pdo, $user_id, (int)($theme['created_by'] ?? 0), 'core.theme_content.read', 'core.theme_content.update', [
    'resource_type' => 'theme',
    'resource_id' => (int)$theme['id'],
]);
if ($editorContext === null) adiwira_render_404();
$isReadOnly = $editorContext['read_only'];

$save_nonce = bin2hex(random_bytes(12));
$_SESSION['theme_save_nonce_' . $id] = $save_nonce;

$pref_title   = (string)($theme['title'] ?? '');
$pref_slug    = (string)($theme['slug'] ?? '');
$pref_content = (string)($theme['content'] ?? '');
$pref_status  = content_schedule_editor_status((string)($theme['status'] ?? 'draft'), $theme);
$jsFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$editorActor = function_exists('authorization_actor') ? authorization_actor($pdo, $user_id) : null;
$editorReferences = [];
if (($editorActor['is_site_owner'] ?? false) === true && function_exists('editor_reference_configuration')) {
    $editorReturnTo = $base . '/?' . http_build_query([
        'page' => 'admin/themes/edit',
        'id' => $id,
        'return_to' => $return_to,
    ]);
    $editorReferences = editor_reference_configuration($pdo, [
        'surface' => 'theme_content',
        'content' => $pref_content,
        'admin_base_path' => $base,
        'return_to' => $editorReturnTo,
        'can_edit_executable' => true,
    ]);
}
$saveButtonHtml = svg_ico('save', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) . ' ' . __('Save Changes');
$canonicalRoute = function_exists('content_route_find_canonical')
    ? content_route_find_canonical($pdo, (int)$theme['id'])
    : null;
$pref_public_path = (string)($canonicalRoute['path'] ?? '');

$enable_custom_meta = ($pdo instanceof PDO && function_exists('settings_get'))
    ? (settings_get($pdo, 'enable_custom_meta', '0') === '1')
    : false;
if ($isReadOnly) {
    ?>
    <section class="adam-card">
      <div class="adam-notice adam-notice--info" role="status"><?=_e('Read-only: you can view this item, but you cannot change it.')?></div>
      <h2 class="edit-heading"><?=_e('View Theme / Partial')?></h2>
      <label><?=_e('Title')?><br><input class="inpud" readonly value="<?= htmlspecialchars($pref_title, ENT_QUOTES, 'UTF-8') ?>"></label>
      <label style="display:block;margin-top:.6rem"><?=_e('Internal slug')?><br><input class="inpud" readonly value="<?= htmlspecialchars($pref_slug, ENT_QUOTES, 'UTF-8') ?>"></label>
      <label style="display:block;margin-top:.6rem"><?=_e('Content')?><br><textarea class="inpud" rows="20" readonly><?= htmlspecialchars($pref_content, ENT_QUOTES, 'UTF-8') ?></textarea></label>
      <?php do_action('admin_content_readonly_actions', $theme, $editorContext, $pdo); ?>
      <p><a class="adam-cancle" href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>"><?=_e('Back')?></a></p>
    </section>
    <?php return;
}
?>
<section class="adam-card">
  <h2 class="edit-heading"><?=_e('Edit Theme / Partial')?></h2>

  <form method="post" id="theme-edit-form" action="<?= htmlspecialchars($base . '/admin/themes/save.php', ENT_QUOTES, 'UTF-8') ?>" data-unsaved-guard>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="save_nonce" id="save_nonce" value="<?= htmlspecialchars($save_nonce, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="id" value="<?= (int)$theme['id'] ?>">
    <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>">

    <div class="form-toolbar theme-content-actions">
      <button type="submit" class="adam-button" id="btn-save"><?= svg_ico('save', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Save Changes')?></button>
      <a href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle"><?=_e('Cancel')?></a>

      <div class="theme-content-actions__meta">
        <?=_e('Updated:')?>
        <span id="updated-at">
          <?= htmlspecialchars(function_exists('format_datetime_indo') ? format_datetime_indo((string)($theme['updated_at'] ?? '-')) : (string)($theme['updated_at'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
        </span>
      </div>
    </div>

    <div class="adam-accordion" id="theme-meta-accordion" data-open="1">
      <button type="button"
              class="adam-accordion-toggle"
              aria-expanded="true"
              aria-controls="theme-meta-body">
        <?= svg_ico('cog', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Theme Settings')?>
        <span class="chevron">▸</span>
      </button>

      <div class="adam-accordion-body" id="theme-meta-body">
        <label><?=_e('Title')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span><br>
          <input type="text" name="title"
                 value="<?= htmlspecialchars($pref_title, ENT_QUOTES, 'UTF-8') ?>"
                 class="inpud" required aria-required="true">
        </label>

        <div class="field-heading field-heading--spaced">
          <label for="theme-edit-slug"><?=_e('Internal slug (optional)')?></label>
          <span class="field-help"><button type="button" class="field-help__trigger" aria-label="<?= htmlspecialchars(__('What is a slug?'), ENT_QUOTES, 'UTF-8') ?>" aria-describedby="theme-edit-slug-help" aria-controls="theme-edit-slug-help" aria-expanded="false">?</button><span id="theme-edit-slug-help" class="field-help__tooltip" role="tooltip"><?= htmlspecialchars(__('An internal slug is a stable identifier for this theme partial. The public path below controls its web address.'), ENT_QUOTES, 'UTF-8') ?></span></span>
        </div>
        <input type="text" id="theme-edit-slug" name="slug"
               value="<?= htmlspecialchars($pref_slug, ENT_QUOTES, 'UTF-8') ?>"
               class="inpud">

        <div class="field-heading field-heading--spaced">
          <label for="theme-edit-public-path"><?=_e('Public path (optional)')?></label>
          <span class="field-help"><button type="button" class="field-help__trigger" aria-label="<?= htmlspecialchars(__('What is a public path?'), ENT_QUOTES, 'UTF-8') ?>" aria-describedby="theme-edit-public-path-help" aria-controls="theme-edit-public-path-help" aria-expanded="false">?</button><span id="theme-edit-public-path-help" class="field-help__tooltip" role="tooltip"><?= htmlspecialchars(__('A public path is the web address visitors use for this theme partial. Leave it empty for assignment-only partials.'), ENT_QUOTES, 'UTF-8') ?></span></span>
        </div>
        <label>
          <input type="text" id="theme-edit-public-path" name="public_path"
                 value="<?= htmlspecialchars($pref_public_path, ENT_QUOTES, 'UTF-8') ?>"
                 class="inpud" placeholder="showcase/themes/example">
          <small class="adam-muted"><?=_e('Changing this path keeps the previous URL as a permanent redirect.')?></small>
        </label>

        <?php if ($enable_custom_meta):
        $current_meta_desc = '';
        if (!empty($theme['meta'])) {
            $pm = is_string($theme['meta']) ? json_decode($theme['meta'], true) : $theme['meta'];
            if (is_array($pm) && isset($pm['meta_tags']['description'])) {
                $current_meta_desc = $pm['meta_tags']['description'];
            }
        }
        ?>
        <label style="margin-top:.6rem;display:block">
          <?=_e('Meta Description')?><br>
          <textarea name="meta_description" rows="2" style="width:100%;padding:.4rem;border:1px solid var(--adam-border-2);border-radius:4px;background:var(--adam-card);color:var(--adam-text);font-size:13px;resize:vertical;box-sizing:border-box;margin-top:4px" maxlength="320" placeholder="<?=_e('Custom description for SEO & social share')?>"><?= htmlspecialchars($current_meta_desc, ENT_QUOTES, 'UTF-8') ?></textarea>
        </label>
        <?php endif; ?>

        <div class="content-publish-row" style="margin-top:.6rem">
          <label><?=_e('Status')?><br>
            <select name="status" class="inp">
              <option value="draft" <?= $pref_status === 'draft' ? 'selected' : '' ?>><?= _e('Draft') ?></option>
              <option value="published" <?= $pref_status === 'published' ? 'selected' : '' ?>><?= _e('Published') ?></option>
              <option value="private" <?= $pref_status === 'private' ? 'selected' : '' ?>><?= _e('Private') ?></option>
              <?php if (content_scheduling_enabled($pdo) && $pref_status !== 'published'): ?><option value="scheduled" <?= $pref_status === 'scheduled' ? 'selected' : '' ?>><?= _e('Scheduled') ?></option><?php endif; ?>
            </select>
          </label>
          <?php if (content_scheduling_enabled($pdo) && $pref_status !== 'published'): ?><label data-content-schedule hidden><?=_e('Publish At')?> (<?= htmlspecialchars(app_timezone_id(), ENT_QUOTES, 'UTF-8') ?>)<br>
            <input type="datetime-local" name="schedule_at" value="<?= htmlspecialchars(content_schedule_datetime_local($theme['publish_at_utc'] ?? null), ENT_QUOTES, 'UTF-8') ?>" class="inp">
            <span class="field-note"><?=_e('Required when status is Scheduled. The time must be in the future.')?></span>
          </label><?php endif; ?>
        </div>

        <?php if ($isAdmin): ?>
        <label style="margin-top:.6rem;display:block">
          <?=_e('Author')?><br>
          <select name="created_by" class="inpud">
            <?php
            $current_author = (int)($theme['created_by'] ?? $user_id);
            $authors = $pdo->query("SELECT id, email FROM users WHERE is_deleted = 0 ORDER BY email ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($authors as $a) {
                $sel = $a['id'] === $current_author ? 'selected' : '';
                echo '<option value="' . $a['id'] . '" ' . $sel . '>' . htmlspecialchars($a['email'], ENT_QUOTES, 'UTF-8') . '</option>';
            }
            ?>
          </select>
        </label>
        <?php endif; ?>
      </div>
    </div>

    <?php do_action('theme_editor_before_content', $theme, $pdo); ?>

    <div>
      <div id="theme-edit-content-label" class="field-label" data-required-editor-label><?=_e('Content (HTML / PHP fragment)')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span></div>
      <div class="adam-cm-wrap">
        <textarea id="cm-textarea" style="width:100%;min-height:70vh;" aria-labelledby="theme-edit-content-label" aria-required="true"><?= htmlspecialchars($pref_content, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>
      <textarea id="content-textarea" name="content" style="display:none;"><?= htmlspecialchars($pref_content, ENT_QUOTES, 'UTF-8') ?></textarea>
      <?php if (($editorReferences['providers'] ?? []) !== []): ?>
        <p class="field-note jy-editor-reference-help"><?=_e('Hover over a reference for details. Ctrl/Cmd-click or press F12 to open its editor in a new tab.')?></p>
      <?php endif; ?>
    </div>
  </form>
</section>

<input type="hidden" id="editor-codemirror" checked>

<script>
  window.ADIWIRA = window.ADIWIRA || {};
  window.ADIWIRA_FORM_ID = 'theme-edit-form';
  window.ADIWIRA_EDITOR_REFERENCES = <?= json_encode($editorReferences, $jsFlags) ?>;
</script>

<script src="/static/js/edit/codemirror.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js') ?: 0) ?>"></script>
<script src="/static/js/edit/main-init.js"></script>
<script src="/static/dashboard/js/content-schedule.js"></script>

<script>
(function(){
  const form = document.getElementById('theme-edit-form');
  const saveBtn = document.getElementById('btn-save');
  const contentField = document.getElementById('content-textarea');
  const nonceField = document.getElementById('save_nonce');
  const updatedAtEl = document.getElementById('updated-at');

  if (!form || !contentField) return;

  function notify(type, message, title){
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({ type: type, title: title, message: message });
      return;
    }
    alert(message);
  }

  function askWarning(opts){
    if (window.NewNotifConfirm && typeof window.NewNotifConfirm.warning === 'function') {
      return window.NewNotifConfirm.warning(opts);
    }
    return Promise.resolve(window.confirm(opts.message || <?= json_encode(__('Continue this action?'), $jsFlags) ?>));
  }

  function getCMValue(){
    if (window.ADIWIRA && window.ADIWIRA.cm && typeof window.ADIWIRA.cm.getValue === 'function') {
      return window.ADIWIRA.cm.getValue();
    }
    const cmHelper = window.ADIWIRA && window.ADIWIRA.codemirror;
    if (cmHelper && typeof cmHelper.getInstance === 'function') {
      const cm = cmHelper.getInstance();
      if (cm && typeof cm.getValue === 'function') return cm.getValue();
    }
    const ta = document.getElementById('cm-textarea');
    return ta ? ta.value : '';
  }

  function syncContent(){
    contentField.value = getCMValue();
  }

  async function submitAjax(){
    syncContent();
    const unsavedGuard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
    const submittedSnapshot = unsavedGuard && typeof unsavedGuard.capture === 'function'
      ? unsavedGuard.capture(form)
      : null;
    const slugField = form.querySelector('input[name="slug"]');
    const submittedSlug = slugField ? slugField.value : undefined;

    const oldLabel = saveBtn ? saveBtn.textContent : '';
    if (saveBtn) {
      saveBtn.disabled = true;
      saveBtn.textContent = <?= json_encode(__('Saving...'), $jsFlags) ?>;
    }

    try {
      const res = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: {
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        }
      });

      const data = await res.json().catch(function(){
        return { ok:false, errors:[<?= json_encode(__('The server returned an invalid response.'), $jsFlags) ?>] };
      });

      if (!res.ok || !data.ok) {
        const errors = Array.isArray(data.errors) && data.errors.length
          ? data.errors
          : [data.error || data.message || <?= json_encode(__('Failed to save changes.')) ?>];

        errors.filter(Boolean).forEach(function(msg, idx){
          notify('error', String(msg), idx === 0 ? <?= json_encode(__('Save failed')) ?> : <?= json_encode(__('Detail error')) ?>);
        });
        return;
      }

      if (data.new_save_nonce && nonceField) {
        nonceField.value = data.new_save_nonce;
      }

      if (data.updated_at && updatedAtEl) {
        updatedAtEl.textContent = data.updated_at;
      }

      const canonicalSlug = data.theme && data.theme.slug ? String(data.theme.slug) : null;
      if (canonicalSlug && slugField && slugField.value === submittedSlug) {
        slugField.value = canonicalSlug;
      }
      if (unsavedGuard && typeof unsavedGuard.markSaved === 'function') {
        unsavedGuard.markSaved(submittedSnapshot, canonicalSlug ? { slug: canonicalSlug } : null, form);
      }

      if (data.redirect) {
        window.location.href = data.redirect;
        return;
      }

      notify('success', data.message || <?= json_encode(__('Changes saved successfully.'), $jsFlags) ?>, <?= json_encode(__('Success'), $jsFlags) ?>);

    } catch (err) {
      notify('error', <?= json_encode(__('Network error while saving.'), $jsFlags) ?>, <?= json_encode(__('Network'), $jsFlags) ?>);
    } finally {
      if (saveBtn) {
        saveBtn.disabled = false;
        saveBtn.innerHTML = oldLabel || <?= json_encode($saveButtonHtml, $jsFlags) ?>;
      }
    }
  }

  form.addEventListener('submit', function(ev){
    ev.preventDefault();
    syncContent();

    askWarning({
      title: <?= json_encode(__('Save changes')) ?>,
      message: <?= json_encode(__('Changes to this theme partial will be saved. Continue?'), $jsFlags) ?>,
      confirmText: <?= json_encode(__('Yes, save')) ?>,
      cancelText: <?= json_encode(__('Cancel')) ?>
    }).then(function(ok){
      if (!ok) return;
      submitAjax();
    });
  });

  document.addEventListener('keydown', function(e){
    if ((e.ctrlKey || e.metaKey) && e.key === 's') {
      e.preventDefault();
      form.requestSubmit();
    }
  });
})();
</script>
