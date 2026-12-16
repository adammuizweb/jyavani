<?php
declare(strict_types=1);

// /adiwira/admin/pages/edit.php
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$me] = adiwira_require_login($pdo, false);

if (!function_exists('slugify')) {
    function slugify(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\-]+/u', '-', $text);
        $text = preg_replace('/[-]{2,}/', '-', $text);
        $text = trim($text, '-');
        return $text ?: bin2hex(random_bytes(4));
    }
}

if (!function_exists('fetch_users_for_dropdown')) {
    function fetch_users_for_dropdown(PDO $pdo): array {
        try {
            $sql = "
                SELECT
                    id,
                    name,
                    username,
                    email,
                    img,
                    CASE
                      WHEN name IS NOT NULL AND name != '' THEN CONCAT(name, ' (', email, ')')
                      WHEN email IS NOT NULL AND email != '' THEN email
                      ELSE CONCAT('user-', id)
                    END AS label
                FROM users
                WHERE is_deleted = 0
                  AND is_locked = 0
                ORDER BY name ASC, email ASC
            ";
            $stmt = $pdo->query($sql);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

$base = ADMIN_BASE_PATH;
$return_to = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_REQUEST['return_to'] ?? ''), $base . '/?page=admin/pages/index')
    : ($base . '/?page=admin/pages/index');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    echo '<p>' . __('Invalid page ID.') . '</p>';
    return;
}

// ambil page
$stmt = $pdo->prepare("
    SELECT *
    FROM posts
    WHERE id = :id
      AND type = 'page'
      AND is_deleted = 0
    LIMIT 1
");
$stmt->execute([':id' => $id]);
$post = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$post) {
    http_response_code(404);
    echo '<p>' . __('Page not found or is not a page.') . '</p>';
    return;
}
$editorStatus = apply_filters('admin_page_editor_status', (string)($post['status'] ?? 'draft'), $post, $pdo);
if (!is_string($editorStatus) || !in_array($editorStatus, ['draft', 'published', 'private'], true)) {
    http_response_code(500);
    echo '<p>' . __('Page editor status is invalid.') . '</p>';
    return;
}
$post['status'] = content_schedule_editor_status($editorStatus, $post);

$pageOwnerId = (int)($post['created_by'] ?? 0);
$editorContext = authorization_editor_context($pdo, $me, $pageOwnerId, 'core.pages.read', 'core.pages.update', [
    'resource_type' => 'page',
    'resource_id' => (int)$post['id'],
]);
if ($editorContext === null) {
    http_response_code(403);
    echo '<p>' . __('Access denied.') . '</p>';
    return;
}
$ownerContext = ['owner_id' => $pageOwnerId];
$canPublish = user_can($pdo, $me, 'core.pages.publish', $ownerContext);
$canChangeOwner = user_can($pdo, $me, 'core.pages.change_owner', $ownerContext);
$canChangeDates = user_can($pdo, $me, 'core.pages.change_dates', $ownerContext);
$canUseUnfilteredHtml = user_can($pdo, $me, 'core.pages.unfiltered_html');
$isReadOnly = $editorContext['read_only'] || ((string)($post['status'] ?? 'draft') !== 'draft' && !$canPublish);

if ($isReadOnly) {
    ?>
    <section class="adam-card">
      <div class="adam-notice adam-notice--info" role="status"><?=_e('Read-only: you can view this item, but you cannot change it.')?></div>
      <h2 class="edit-heading"><?=_e('View Page')?></h2>
      <label><?=_e('Title')?><br><input class="inpud" type="text" readonly value="<?= htmlspecialchars((string)$post['title'], ENT_QUOTES, 'UTF-8') ?>"></label>
      <label style="display:block;margin-top:.6rem"><?=_e('Slug')?><br><input class="inpud" type="text" readonly value="<?= htmlspecialchars((string)$post['slug'], ENT_QUOTES, 'UTF-8') ?>"></label>
      <label style="display:block;margin-top:.6rem"><?=_e('Status')?><br><input class="inpud" type="text" readonly value="<?= htmlspecialchars(__(ucfirst((string)$post['status'])), ENT_QUOTES, 'UTF-8') ?>"></label>
      <label style="display:block;margin-top:.6rem"><?=_e('Content')?><br><textarea class="inpud" rows="20" readonly><?= htmlspecialchars((string)$post['content'], ENT_QUOTES, 'UTF-8') ?></textarea></label>
      <?php do_action('admin_content_readonly_actions', $post, $editorContext, $pdo); ?>
      <p><a class="adam-cancle" href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>"><?=_e('Back')?></a></p>
    </section>
    <?php
    return;
}

$users = $canChangeOwner ? array_values(array_filter(
    fetch_users_for_dropdown($pdo),
    static fn(array $user): bool => user_can($pdo, $me, 'core.pages.change_owner', ['owner_id' => (int)$user['id']])
)) : [];

// prefer POST value kalau ada redisplay
$val = function($key, $default = '') {
    return isset($_POST[$key]) ? $_POST[$key] : $default;
};

$title      = (string)$val('title', $post['title'] ?? '');
$slug       = (string)$val('slug', $post['slug'] ?? '');
$content    = cms_strip_html_xml_preamble((string)$val('content', $post['content'] ?? ''));
$content = $canUseUnfilteredHtml ? $content : cms_sanitize_restricted_html($content);
$status     = (string)$val('status', $post['status'] ?? 'draft');
$thumbnail  = (string)$val('thumbnail', $post['thumbnail'] ?? '');
$thumbnailMediaId = (int)$val('thumbnail_media_id', $post['thumbnail_media_id'] ?? 0);
$created_by = (int)$val('created_by', $post['created_by'] ?? 0);

// mode editor default
$chosenMode = (string)($_POST['editor_mode'] ?? '');
$isComplex  = (bool)preg_match('/<(script|style|iframe|embed|object|form|svg|canvas|php|link|meta|div|section|article|main)[\s>]|on[a-z]+\s*=/i', $content);

if ($chosenMode === '') {
    $chosenMode = $isComplex ? 'codemirror' : 'quill';
}
?>

<section class="adam-card">
  <h2 class="edit-heading"><?=_e('Edit Page')?></h2>

  <form method="post"
        id="page-edit-form"
        action="<?= htmlspecialchars($base . '/admin/pages/save.php', ENT_QUOTES, 'UTF-8') ?>"
        novalidate
        data-unsaved-guard
        data-content-editor>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="id" value="<?= (int)$post['id'] ?>">
    <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>">

    <?php $profile = content_editor_profile('page', 'edit'); ?>
    <?= content_editor_render_settings($profile, compact('title', 'slug'), static function () use (
        $profile, $canUseUnfilteredHtml, $thumbnail, $thumbnailMediaId
    ) {
        echo content_editor_render_thumbnail($profile, ['thumbnail' => $thumbnail, 'thumbnail_media_id' => $thumbnailMediaId],
            $canUseUnfilteredHtml, content_default_locale());
    }) ?>

    <?php
      $contentEditorContext = [
          'schema' => 1,
          'resource_type' => 'page',
          'operation' => 'edit',
          'resource_id' => (int)$post['id'],
          'form_id' => 'page-edit-form',
          'can_update' => true,
          'can_use_unfiltered_html' => $canUseUnfilteredHtml,
      ];
      $editorReferences = function_exists('editor_reference_configuration')
          ? editor_reference_configuration($pdo, [
              'surface' => 'content',
              'resource_type' => 'page',
              'operation' => 'edit',
              'resource_id' => (int)$post['id'],
              'actor_id' => $me,
              'content' => $content,
              'admin_base_path' => $base,
              'can_update' => true,
          ])
          : [];
      do_action('content_editor_before', $contentEditorContext, $post, $pdo);
      do_action('editor_mode_before_options', $post ?? [], $chosenMode, $editorContext, $pdo);
    ?>

    <label class="jy-editor-mode-picker">
      <?=_e('Select Editor')?><br>
      <?php
      [$editorModes, $chosenMode] = content_editor_mode_options($profile, $post, $chosenMode, (bool)$isComplex);
      ?>
      <span class="jy-editor-mode-options">
        <?php foreach ($editorModes as $modeVal => $modeLabel): ?>
        <label><input type="radio" class="adam-choice" name="editor_mode" value="<?= htmlspecialchars($modeVal, ENT_QUOTES) ?>" id="editor-<?= htmlspecialchars($modeVal, ENT_QUOTES) ?>" <?= ($chosenMode === $modeVal || ($chosenMode === '' && $modeVal === 'quill')) ? 'checked' : '' ?>> <?= htmlspecialchars($modeLabel, ENT_QUOTES) ?></label>
        <?php endforeach; ?>
      </span>
    </label>

    <div id="page-edit-content-label" class="field-label" data-required-editor-label><?=_e('Content')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span></div>
    <div class="jy-editor-actions" data-jyavani-editor-actions hidden></div>
    <?php do_action('content_editor_actions', $contentEditorContext, $post, $pdo); ?>
    <textarea name="content" id="content-textarea" data-editor-canonical style="display:none"><?= htmlspecialchars($content, ENT_QUOTES, 'UTF-8') ?></textarea>

    <div id="quill-area" class="adam-quill adam-quill--auto">
      <div id="quill-toolbar"></div>
      <div id="quill-editor"></div>
    </div>

    <div id="codemirror-area" style="display:none;">
      <div id="cm-wrap" class="jy-editor-code-wrap">
        <textarea id="cm-textarea"><?= htmlspecialchars($content, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>
      <?php if (($editorReferences['providers'] ?? []) !== []): ?>
        <p class="field-note jy-editor-reference-help"><?=_e('Hover over a reference for details. Ctrl/Cmd-click or press F12 to open its editor in a new tab.')?></p>
      <?php endif; ?>
    </div>

    <?php do_action('editor_mode_after_areas', $post ?? [], $chosenMode, $editorContext, $pdo); ?>
    <?php do_action('content_editor_after', $contentEditorContext, $post, $pdo); ?>

    <?= content_editor_render_publish_row($profile + ['status_id' => 'status'], $status,
        $canPublish ? content_schedule_statuses() : ['draft'], content_scheduling_enabled($pdo),
        (string)($_POST['schedule_at'] ?? content_schedule_datetime_local($post['publish_at_utc'] ?? null))) ?>

    <?php if ($canChangeOwner): ?>
      <label style="display:block;margin-top:.6rem">
        <?=_e('Created By')?><br>
        <select name="created_by" class="inp" style="margin-top:.4rem">
          <?php
            if (!empty($users)) {
                foreach ($users as $u) {
                    $uidOpt = (int)$u['id'];
                    $label  = htmlspecialchars($u['label'], ENT_QUOTES, 'UTF-8');
                    $username = htmlspecialchars($u['username'] ?? '', ENT_QUOTES, 'UTF-8');
                    $img = htmlspecialchars($u['img'] ?? '', ENT_QUOTES, 'UTF-8');
                    $sel = ($uidOpt === $created_by) ? 'selected' : '';
                    echo "<option value=\"{$uidOpt}\" data-username=\"{$username}\" data-img=\"{$img}\" {$sel}>{$label}</option>";
                }
            } else {
                echo '<option value="' . (int)$created_by . '" selected>User ID ' . (int)$created_by . '</option>';
            }
          ?>
        </select>
        <div class="field-note"><?= _e('Requires permission to change the owner.') ?></div>
      </label>
    <?php endif; ?>

    <?php if ($canChangeDates) echo content_editor_render_dates($profile, $post, $_POST); ?>

    <?php $editorMeta = content_editor_metadata_values($post['meta'] ?? null, $_POST); ?>
    <?= content_editor_render_sidebar($profile, $editorMeta['sidebar_override'], content_sidebar_overrides_enabled($pdo)) ?>
    <?= content_editor_render_meta($profile, $editorMeta['meta_description']) ?>

    <p style="margin-top:.8rem">
      <button type="submit" class="adam-button" id="btn-save"><?= _e('Save Changes') ?></button>
      <a class="adam-cancle" href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>"><?=_e('Cancel')?></a>
    </p>
  </form>
</section>

<script>
  window.ADIWIRA = window.ADIWIRA || {};
  window.ADIWIRA_FORM_ID = 'page-edit-form';
  window.ADIWIRA_EDITOR_REFERENCES = <?= json_encode($editorReferences, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  window.JyavaniEditorContext = <?= json_encode([
      'resourceType' => 'page',
      'operation' => 'edit',
      'resourceId' => (int)$post['id'],
      'formId' => 'page-edit-form',
      'canUpdate' => true,
      'canUseUnfilteredHtml' => $canUseUnfilteredHtml,
      'adminBasePath' => $base,
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<script src="/static/js/edit/utils.js"></script>

<!-- pakai helper modal + selector yang sudah terbukti jalan di halaman add -->
<script src="/static/js/add/modal-helpers.js"></script>
<script src="/static/js/add/media-selector.js"></script>
<script src="/static/js/add/file-selector.js"></script>

<!-- editor spesifik edit tetap -->
<script>window.QUILL_PLACEHOLDER = <?= json_encode(__('Write article content here...')) ?>;</script>
<script src="/static/js/edit/codemirror.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js') ?: 0) ?>"></script>
<script src="/static/js/edit/quill.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/quill.js') ?: 0) ?>"></script>
<script src="/static/js/edit/editor_mode.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/editor_mode.js') ?: 0) ?>"></script>
<script src="/static/js/editor/core-api.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/editor/core-api.js') ?: 0) ?>"></script>
<script src="/static/js/edit/thumbnail.js?v=<?= (int)filemtime(PUBLIC_PATH . '/static/js/edit/thumbnail.js') ?>"></script>
<script src="/static/js/edit/ajax_save.js"></script>
<script src="/static/js/edit/main-init.js"></script>
<script src="/static/dashboard/js/content-schedule.js"></script>

<script>
(function(){
  const form = document.getElementById('page-edit-form');
  const saveBtn = document.getElementById('btn-save');
  const contentField = document.getElementById('content-textarea');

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
    return Promise.resolve(window.confirm(opts.message || '<?=__('Proceed with this action?')?>'));
  }

  function currentEditorMode(){
    const checked = document.querySelector('input[name="editor_mode"]:checked');
    return checked ? checked.value : 'quill';
  }

  function getCodeMirrorValue(){
    const direct = window.ADIWIRA && window.ADIWIRA.cm;
    if (direct && typeof direct.getValue === 'function') {
      return direct.getValue();
    }

    const wrapper = document.querySelector('#codemirror-area .CodeMirror');
    if (wrapper && wrapper.CodeMirror && typeof wrapper.CodeMirror.getValue === 'function') {
      return wrapper.CodeMirror.getValue();
    }

    const textarea = document.getElementById('cm-textarea');
    return textarea ? textarea.value : '';
  }

  function getQuillValue(){
    const direct = window.ADIWIRA && window.ADIWIRA.quill;
    if (direct && direct.root) {
      return direct.root.innerHTML;
    }

    if (window.quill && window.quill.root) {
      return window.quill.root.innerHTML;
    }

    const editor = document.querySelector('#quill-editor .ql-editor');
    return editor ? editor.innerHTML : '';
  }

  function syncContent(){
    contentField.value = currentEditorMode() === 'codemirror'
      ? getCodeMirrorValue()
      : getQuillValue();
  }

  async function submitAjax(){
    syncContent();

    const oldLabel = saveBtn ? saveBtn.textContent : '';
    if (saveBtn) {
      saveBtn.disabled = true;
      saveBtn.textContent = <?= json_encode(__('Saving...')) ?>;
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
        return { ok:false, errors:[<?= json_encode(__('The server returned an invalid response.')) ?>] };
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

      if (data.redirect) {
        window.location.href = data.redirect;
        return;
      }

      notify('success', data.message || '<?=__('Changes saved successfully.')?>', '<?=__('Success')?>');

    } catch (err) {
      notify('error', '<?=__('Network error while saving.')?>', '<?=__('Network')?>');
    } finally {
      if (saveBtn) {
        saveBtn.disabled = false;
        saveBtn.textContent = oldLabel || '<?=__('Save Changes')?>';
      }
    }
  }

  form.addEventListener('submit', function(ev){
    const mode = currentEditorMode();
    if (mode !== 'quill' && mode !== 'codemirror') return;
    ev.preventDefault();
    syncContent();

    askWarning({
      title: <?= json_encode(__('Save changes')) ?>,
      message: <?= json_encode(__('This page will be saved. Proceed?')) ?>,
      confirmText: <?= json_encode(__('Yes, save')) ?>,
      cancelText: <?= json_encode(__('Cancel')) ?>
    }).then(function(ok){
      if (!ok) return;
      submitAjax();
    });
  });
})();
</script>
