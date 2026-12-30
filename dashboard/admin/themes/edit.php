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
$ownerContext = ['owner_id' => (int)($theme['created_by'] ?? 0)];
$canPublish = user_can($pdo, $user_id, 'core.theme_content.publish', $ownerContext);
$canChangeOwner = user_can($pdo, $user_id, 'core.theme_content.change_owner', $ownerContext);
$canChangeDates = user_can($pdo, $user_id, 'core.theme_content.change_dates', $ownerContext);
$isReadOnly = $editorContext['read_only'] || (!$canPublish && content_schedule_editor_status($theme['status'], $theme) !== 'draft');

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

  <form method="post" id="theme-edit-form" action="<?= htmlspecialchars($base . '/admin/themes/save.php', ENT_QUOTES, 'UTF-8') ?>" data-unsaved-guard
        data-editor-confirm="<?= content_editor_escape(__('Changes to this theme partial will be saved. Continue?')) ?>">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="save_nonce" id="save_nonce" value="<?= htmlspecialchars($save_nonce, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="id" value="<?= (int)$theme['id'] ?>">
    <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>">

    <div class="form-toolbar theme-content-actions">
      <button type="submit" class="adam-button" id="btn-save"><?= svg_ico('save', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Save Changes')?></button>
      <a href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle"><?=_e('Cancel')?></a>

      <div class="theme-content-actions__meta">
        <?=_e('Updated:')?>
        <span id="updated-at" data-editor-updated>
          <?= htmlspecialchars(function_exists('format_datetime_indo') ? format_datetime_indo((string)($theme['updated_at'] ?? '-')) : (string)($theme['updated_at'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
        </span>
      </div>
    </div>

    <?php $profile = content_editor_profile('theme', 'edit'); ?>
    <?= content_editor_render_settings($profile, ['title' => $pref_title, 'slug' => $pref_slug], static function () use (
        $profile, $pdo, $theme, $pref_public_path, $pref_status, $enable_custom_meta, $canPublish, $canChangeOwner, $canChangeDates, $user_id
    ) { ?>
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

        <?php if ($enable_custom_meta): ?>
        <?= content_editor_render_meta($profile, content_editor_metadata_values($theme['meta'] ?? null)['meta_description']) ?>
        <?php endif; ?>
        <?= content_editor_render_social_preview($pdo, $theme) ?>

        <?= content_editor_render_publish_row($profile, $pref_status, $canPublish ? content_schedule_statuses() : ['draft'],
            content_scheduling_enabled($pdo), content_schedule_datetime_local($theme['publish_at_utc'] ?? null)) ?>

        <?php if ($canChangeDates) echo content_editor_render_dates($profile, $theme); ?>
        <?php jy_cache_editor_control($theme); ?>
        <?php if ($canChangeOwner): ?>
        <label style="margin-top:.6rem;display:block">
          <?=_e('Author')?><br>
          <select name="created_by" class="inpud">
            <?php
            $current_author = (int)($theme['created_by'] ?? 0);
            $authors = content_editor_theme_authors($pdo, $user_id);
            if (!in_array($current_author, array_map('intval', array_column($authors, 'id')), true)) {
                echo '<option value="" selected>—</option>';
            }
            foreach ($authors as $a) {
                $sel = (int)$a['id'] === $current_author ? 'selected' : '';
                echo '<option value="' . $a['id'] . '" ' . $sel . '>' . htmlspecialchars($a['email'], ENT_QUOTES, 'UTF-8') . '</option>';
            }
            ?>
          </select>
        </label>
        <?php endif; ?>
    <?php }) ?>

    <?php do_action('theme_editor_before_content', $theme, $pdo); ?>

    <div>
      <div id="theme-edit-content-label" class="field-label" data-required-editor-label><?=_e('Content (HTML / PHP fragment)')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span></div>
      <?= content_editor_render_mount(['id' => 'theme-edit-editor', 'modes' => $profile['modes'], 'value' => $pref_content]) ?>
      <?php if (($editorReferences['providers'] ?? []) !== []): ?>
        <p class="field-note jy-editor-reference-help"><?=_e('Hover over a reference for details. Ctrl/Cmd-click or press F12 to open its editor in a new tab.')?></p>
      <?php endif; ?>
    </div>
  </form>
</section>

<script>
  window.ADIWIRA = window.ADIWIRA || {};
  window.ADIWIRA_FORM_ID = 'theme-edit-form';
  window.ADIWIRA_EDITOR_REFERENCES = <?= json_encode($editorReferences, $jsFlags) ?>;
</script>

<script src="/static/js/edit/codemirror.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js') ?: 0) ?>"></script>
<script src="/static/js/editor/core-api.js?v=<?= (int)filemtime(PUBLIC_PATH . '/static/js/editor/core-api.js') ?>"></script>
<script src="/static/dashboard/js/content-schedule.js"></script>
<script src="/static/js/edit/ajax_save.js?v=<?= (int)filemtime(PUBLIC_PATH . '/static/js/edit/ajax_save.js') ?>"></script>

<script>
(function(){
  const form = document.getElementById('theme-edit-form');

  if (!form) return;
  const editor = window.JyavaniEditor.mount('#theme-edit-editor', {
    codeMode: 'php', codeHeight: '70vh', references: window.ADIWIRA_EDITOR_REFERENCES,
    context: { resourceType: 'theme', operation: 'edit', resourceId: <?= (int)$theme['id'] ?>, formId: 'theme-edit-form' }
  });

  window.JyavaniEditor.mountForm(form, { editor });
})();
</script>
