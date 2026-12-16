<?php
declare(strict_types=1);

// /adiwira/admin/pages/halaman.php
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid] = adiwira_require_permission($pdo, 'core.pages.create', false);
$canPublish = user_can($pdo, $uid, 'core.pages.publish', ['owner_id' => $uid]);
$canChangeDates = user_can($pdo, $uid, 'core.pages.change_dates', ['owner_id' => $uid]);
$canUseUnfilteredHtml = user_can($pdo, $uid, 'core.pages.unfiltered_html');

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
    ? adiwira_safe_return_to((string)($_REQUEST['return_to'] ?? ''), $base . '/?page=admin/pages/index')
    : ($base . '/?page=admin/pages/index');

$errors = [];
$enable_custom_meta = ($pdo instanceof PDO && function_exists('settings_get'))
    ? (settings_get($pdo, 'enable_custom_meta', '0') === '1')
    : false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!adiwira_csrf_validate($token)) {
        $errors[] = __('Invalid CSRF token.');
    }

    $title     = trim((string)($_POST['title'] ?? ''));
    $slug      = trim((string)($_POST['slug'] ?? ''));
    $content   = cms_strip_html_xml_preamble((string)($_POST['content'] ?? ''));
    $requestedStatus = in_array($_POST['status'] ?? '', content_schedule_statuses(), true) ? (string)$_POST['status'] : 'draft';
    $schedule_at_in = trim((string)($_POST['schedule_at'] ?? ''));
    try {
        $schedule = content_schedule_resolve_for_site($pdo, $requestedStatus, $schedule_at_in);
    } catch (InvalidArgumentException $error) {
        $schedule = ['status' => 'draft', 'publish_at_utc' => null, 'editor_status' => 'draft'];
        $errors[] = __($error->getMessage());
    }
    $status = $schedule['status'];
    $publishAtUtc = $schedule['publish_at_utc'];
    $thumbnail = trim((string)($_POST['thumbnail'] ?? '')) ?: null;
    $thumbnailMediaIdInput = $_POST['thumbnail_media_id'] ?? null;

    $created_at_in = trim((string)($_POST['created_at'] ?? ''));
    $updated_at_in = trim((string)($_POST['updated_at'] ?? ''));

    $title = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', strip_tags($title)));

    if ($title === '') {
        $errors[] = __('Title is required.');
    }

    if (!$canUseUnfilteredHtml) $content = cms_sanitize_restricted_html($content);

if (function_exists('normalize_links_in_html') && class_exists('DOMDocument')) {
    $content = normalize_links_in_html($content);
}

    if (trim(strip_tags($content)) === '') {
        $errors[] = __('Content is required.');
    }

    $slug = $slug === '' ? slugify($title) : slugify($slug);

    if (empty($errors)) {
        $s = $pdo->prepare("
            SELECT id
            FROM posts
            WHERE slug = :slug
              AND type IN ('article', 'page', 'theme')
              AND is_deleted = 0
            LIMIT 1
        ");
        $s->execute([':slug' => $slug]);
        if ($s->fetch()) {
            $errors[] = __('Slug already used.');
        }
    }

    $created_at_parsed = null;
    $updated_at_parsed = null;

    if ($requestedStatus !== 'draft' && !$canPublish) $errors[] = __('Access denied.');
    if (($created_at_in !== '' || $updated_at_in !== '') && !$canChangeDates) $errors[] = __('Access denied.');
    if ($created_at_in !== '') {
        $created_at_parsed = content_editor_parse_date($created_at_in);
        if ($created_at_parsed === null) {
            $errors[] = __('Invalid Created At format.');
        }
    }
    if ($updated_at_in !== '') {
        $updated_at_parsed = content_editor_parse_date($updated_at_in);
        if ($updated_at_parsed === null) {
            $errors[] = __('Invalid Updated At format.');
        }
    }

    if (empty($errors)) {
        $final_created = $created_at_parsed ?? app_now_wall_mysql();
        $final_updated = $updated_at_parsed ?? app_now_wall_mysql();

        $sidebarOverride = (string)($_POST['sidebar_override'] ?? '');
        if ($sidebarOverride !== '' && !in_array($sidebarOverride, ['right', 'left', 'hide'], true)) {
            $sidebarOverride = '';
        }
        $metaDescription = trim((string)($_POST['meta_description'] ?? ''));
        $pageMeta = [];
        if ($sidebarOverride !== '') {
            $pageMeta['sidebar'] = $sidebarOverride;
        }
        if ($metaDescription !== '') {
            $pageMeta['meta_tags']['description'] = $metaDescription;
        }
        $metaVal = !empty($pageMeta) ? json_encode($pageMeta, JSON_UNESCAPED_UNICODE) : null;

        try {
            $requiresDatePermission = $created_at_in !== '' || $updated_at_in !== '';
            $page_id = shortcode_collection_layout_content_mutation($pdo, static function () use ($pdo, $title, $slug, $content, $metaVal, $thumbnail, $thumbnailMediaIdInput, $status, $publishAtUtc, $requestedStatus, $uid, $final_created, $final_updated, $requiresDatePermission): int {
                $pdo->beginTransaction();
                try {
                if (!authorization_lock_actor_permissions($pdo, $uid)) throw new DomainException('Page actor permission lock failed.');
                if (!user_can($pdo, $uid, 'core.pages.unfiltered_html')) $content = cms_sanitize_restricted_html($content);
                if (!user_can($pdo, $uid, 'core.pages.create')) throw new DomainException('Page create permission changed.');
                if ($requestedStatus !== 'draft' && !user_can($pdo, $uid, 'core.pages.publish', ['owner_id' => $uid])) {
                    throw new DomainException('Page publish permission changed.');
                }
                if ($requiresDatePermission && !user_can($pdo, $uid, 'core.pages.change_dates', ['owner_id' => $uid])) {
                    throw new DomainException('Page date permission changed.');
                }
                $slugLock = $pdo->prepare("SELECT id FROM posts WHERE slug = :slug AND type IN ('article', 'page', 'theme') AND is_deleted = 0 LIMIT 1 FOR UPDATE");
                $slugLock->execute([':slug' => $slug]);
                if ($slugLock->fetchColumn()) throw new DomainException('Page slug changed.');
                $thumbnailMediaId = media_validate_featured_selection($pdo, $thumbnailMediaIdInput, $thumbnail, $uid, true);
                $stmt = $pdo->prepare("
                    INSERT INTO posts
                    (title, slug, content, type, meta, thumbnail, thumbnail_media_id, status, publish_at_utc, created_by, updated_by, created_at, updated_at)
                    VALUES
                    (:title, :slug, :content, 'page', :meta, :thumbnail, :thumbnail_media_id, :status, :publish_at_utc, :created_by, :updated_by, :created_at, :updated_at)
                ");
                $ok = $stmt->execute([
                    ':title'      => $title,
                    ':slug'       => $slug,
                    ':content'    => $content,
                    ':meta'       => $metaVal,
                    ':thumbnail'  => $thumbnail,
                    ':thumbnail_media_id' => $thumbnailMediaId,
                    ':status'     => $status,
                    ':publish_at_utc' => $publishAtUtc,
                    ':created_by' => $uid,
                    ':updated_by' => $uid,
                    ':created_at' => $final_created,
                    ':updated_at' => $final_updated,
                ]);
                if (!$ok) throw new RuntimeException('Page insert failed.');
                $pageId = (int)$pdo->lastInsertId();
                do_action('admin_page_before_add_commit', $pageId, $pdo, [
                    'title' => $title,
                    'slug' => $slug,
                    'content' => $content,
                    'status' => $status,
                    'editor_status' => $requestedStatus,
                    'publish_at_utc' => $publishAtUtc,
                    'created_by' => $uid,
                    'created_at' => $final_created,
                    'updated_at' => $final_updated,
                ]);
                audit_log_content_event(
                    $pdo,
                    'page',
                    'created',
                    $uid,
                    $pageId,
                    $title,
                    'admin.pages.add',
                    [],
                    [
                        'title' => $title,
                        'slug' => $slug,
                        'content' => $content,
                        'meta' => $metaVal,
                        'thumbnail' => $thumbnail,
                        'status' => $status,
                        'publish_at_utc' => $publishAtUtc,
                        'owner_id' => $uid,
                        'created_at' => $final_created,
                        'updated_at' => $final_updated,
                        'thumbnail_media_id' => $thumbnailMediaId,
                    ],
                    ['redacted_fields' => ['content', 'meta', 'thumbnail']]
                );
                $pdo->commit();
                return $pageId;
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $error;
                }
            });

            if ($page_id > 0) {
                do_action('admin_page_after_add', $page_id, $pdo, array_replace($_POST, [
                    'status' => $status,
                    'editor_status' => $requestedStatus,
                    'publish_at_utc' => $publishAtUtc,
                ]));
                adiwira_redirect_with_flash($return_to, 'success', __('Page saved successfully.'));
            }

            $errors[] = __('Failed to create page.');
        } catch (Throwable $e) {
            error_log('pages/halaman.php insert error: ' . $e->getMessage());
            $errors[] = __('Failed to create page.');
        }
    }
}
?>

<section class="adam-card">
  <h2 class="edit-heading"><?=_e('Add Page')?></h2>

  <form id="page-add-form" method="post" novalidate data-unsaved-guard data-content-editor>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>">

    <?php $profile = content_editor_profile('page', 'add'); ?>
    <?= content_editor_render_settings($profile, $_POST, static function () use ($profile, $canUseUnfilteredHtml) {
        echo content_editor_render_thumbnail($profile, $_POST, $canUseUnfilteredHtml, content_default_locale());
    }) ?>

    <?php
      $editorContent = (string)($_POST['content'] ?? '');
      $chosenMode = (string)($_POST['editor_mode'] ?? 'quill');
      $editorResource = ['id' => null, 'type' => 'page', 'content' => $editorContent];
      $contentEditorContext = [
          'schema' => 1,
          'resource_type' => 'page',
          'operation' => 'add',
          'resource_id' => null,
          'form_id' => 'page-add-form',
          'can_update' => true,
          'can_use_unfiltered_html' => $canUseUnfilteredHtml,
      ];
      $editorReferences = function_exists('editor_reference_configuration')
          ? editor_reference_configuration($pdo, [
              'surface' => 'content',
              'resource_type' => 'page',
              'operation' => 'add',
              'resource_id' => null,
              'actor_id' => $uid,
              'content' => $editorContent,
              'admin_base_path' => $base,
              'can_update' => true,
          ])
          : [];
      do_action('content_editor_before', $contentEditorContext, $editorResource, $pdo);
      do_action('editor_mode_before_options', $editorResource, $chosenMode, $contentEditorContext, $pdo);
      [$editorModes, $chosenMode] = content_editor_mode_options($profile, $editorResource, $chosenMode);
    ?>
    <label class="jy-editor-mode-picker">
      <?=_e('Select Editor')?><br>
      <span class="jy-editor-mode-options">
        <?php foreach ($editorModes as $modeVal => $modeLabel): ?>
        <label><input type="radio" class="adam-choice" name="editor_mode" value="<?= htmlspecialchars((string)$modeVal, ENT_QUOTES, 'UTF-8') ?>" id="editor-<?= htmlspecialchars((string)$modeVal, ENT_QUOTES, 'UTF-8') ?>" <?= $chosenMode === $modeVal ? 'checked' : '' ?>> <?= htmlspecialchars((string)$modeLabel, ENT_QUOTES, 'UTF-8') ?></label>
        <?php endforeach; ?>
      </span>
    </label>

    <div id="page-add-content-label" class="field-label" data-required-editor-label><?=_e('Content')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span></div>
    <div class="jy-editor-actions" data-jyavani-editor-actions hidden></div>
    <?php do_action('content_editor_actions', $contentEditorContext, $editorResource, $pdo); ?>
    <textarea name="content" id="content-textarea" data-editor-canonical style="display:none"><?= htmlspecialchars($editorContent, ENT_QUOTES, 'UTF-8') ?></textarea>

    <div id="quill-area" class="adam-quill adam-quill--auto">
      <div id="quill-toolbar"></div>
      <div id="quill-editor"></div>
    </div>

    <div id="codemirror-area" style="display:none;">
      <div id="cm-wrap" class="jy-editor-code-wrap">
        <textarea id="cm-textarea"><?= htmlspecialchars($editorContent, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>
      <?php if (($editorReferences['providers'] ?? []) !== []): ?>
        <p class="field-note jy-editor-reference-help"><?=_e('Hover over a reference for details. Ctrl/Cmd-click or press F12 to open its editor in a new tab.')?></p>
      <?php endif; ?>
    </div>
    <?php
      do_action('editor_mode_after_areas', $editorResource, $chosenMode, $contentEditorContext, $pdo);
      do_action('content_editor_after', $contentEditorContext, $editorResource, $pdo);
    ?>

    <div id="media-single-panel" class="embedded-asset-panel" style="display:none">
      <div id="media-single-content"><?=_e('Click an image in Media to view details & edit.')?></div>
    </div>

    <?= content_editor_render_publish_row($profile, (string)($_POST['status'] ?? 'draft'),
        $canPublish ? content_schedule_statuses() : ['draft'], content_scheduling_enabled($pdo), (string)($_POST['schedule_at'] ?? '')) ?>

    <?php if ($canChangeDates) echo content_editor_render_dates($profile, [], $_POST); ?>

    <?php $editorMeta = content_editor_metadata_values(null, $_POST); ?>
    <?= content_editor_render_sidebar($profile, $editorMeta['sidebar_override'], content_sidebar_overrides_enabled($pdo)) ?>
    <?php if ($enable_custom_meta) echo content_editor_render_meta($profile, $editorMeta['meta_description']); ?>

    <p style="margin-top:.8rem">
      <button type="submit" class="adam-button"><?=_e('Save')?></button>
      <a href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle"><?=_e('Cancel')?></a>
    </p>
  </form>
</section>

<?php
if (!empty($errors) && function_exists('adiwira_bootstrap_toasts_script')) {
    $items = array_map(static fn($msg) => ['type' => 'error', 'message' => (string)$msg], $errors);
    echo adiwira_bootstrap_toasts_script($items);
}
?>

<script>
  window.ADIWIRA = window.ADIWIRA || {};
  window.ADIWIRA_BASE = <?= json_encode($base) ?>;
  window.ADIWIRA_FORM_ID = 'page-add-form';
  window.ADIWIRA_EDITOR_REFERENCES = <?= json_encode($editorReferences, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  window.JyavaniEditorContext = <?= json_encode([
      'resourceType' => 'page',
      'operation' => 'add',
      'resourceId' => null,
      'formId' => 'page-add-form',
      'canUpdate' => true,
      'canUseUnfilteredHtml' => $canUseUnfilteredHtml,
      'adminBasePath' => $base,
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<script src="/static/js/add/modal-helpers.js"></script>
<script src="/static/js/add/media-selector.js"></script>
<script src="/static/js/add/file-selector.js"></script>
<script>window.QUILL_PLACEHOLDER = <?= json_encode(__('Write article content here...')) ?>;</script>
<script src="/static/js/edit/codemirror.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js') ?: 0) ?>"></script>
<script src="/static/js/edit/quill.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/quill.js') ?: 0) ?>"></script>
<script src="/static/js/edit/editor_mode.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/editor_mode.js') ?: 0) ?>"></script>
<script src="/static/js/editor/core-api.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/editor/core-api.js') ?: 0) ?>"></script>
<script src="/static/js/edit/main-init.js"></script>
<script src="/static/js/edit/thumbnail.js?v=<?= (int)filemtime(PUBLIC_PATH . '/static/js/edit/thumbnail.js') ?>"></script>
<script src="/static/dashboard/js/content-schedule.js"></script>
