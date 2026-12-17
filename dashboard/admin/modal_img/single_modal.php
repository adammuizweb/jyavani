<?php
declare(strict_types=1);

require_once __DIR__ . '/../_guard.php';
require_once dirname(__DIR__, 3) . '/cfg/helpers/media_detail.php';

$library = ($mediaLibraryHost ?? false) === true;
if (!$library && !defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME') && adiwira_is_navigate_request()) {
    http_response_code(404);
    require FRONTEND_404_PATH;
    exit;
}
[$uid, $role] = adiwira_require_editorial($pdo, false);
$mediaPickerId = media_picker_id_from_request($_GET);
$mediaContext = media_picker_context_from_request($_GET, $library ? [
    'surface' => 'admin.media.detail', 'consumer' => 'core',
    'resource_id' => (int)($_GET['id'] ?? 0), 'content_locale' => content_default_locale(),
    'allow_edit' => true, 'allow_delete' => true,
] : ['surface' => isset($_GET['id']) ? 'admin.media.modal.detail' : 'admin.media.modal']);
$draft = !$library && media_detail_is_placement($_GET, $mediaContext, $mediaPickerId);
$gallery = !$library && !$draft;
$data = $row = [];
$actions = '';
if (!$draft || isset($_GET['media_edit_id'])) {
    $id = filter_var($_GET[$draft ? 'media_edit_id' : 'id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $row = $id ? media_load_live($pdo, $id) : null;
    if (!$row || !media_user_can_read($pdo, (int)$uid, $row) || ($draft && media_client_url($row, false) === null)) {
        http_response_code(404);
        echo '<div>' . e(__('Media not found')) . '</div>';
        exit;
    }
    $data = media_filter_data($pdo, $row, $mediaContext, !$draft);
    if (!$draft) {
        $surface = $library ? 'admin.media.detail' : 'admin.media.modal.detail';
        $detailActionContext = asset_detail_action_context('media', $surface, $row, (string)$data['url'], (int)$uid);
        $actions = asset_detail_actions_render($pdo, $detailActionContext);
    }
} elseif ($mediaContext['field'] === 'content' && isset($_GET['media_edit_inline'])) {
    $path = $_GET['media_edit_path'] ?? '';
    $match = is_string($path) ? media_resolve_inline_path($pdo, $path, (int)$uid, $mediaContext) : null;
    $data = $match ? media_filter_data($pdo, $match['row'], $mediaContext, false)
        + ['placementSource' => $match['source']] : ['unlinked' => true];
}

$editing = $draft && !empty($data);
$url = $draft ? '' : media_detail_absolute_url((string)$data['url'], $pdo);
$urlId = $draft ? 'placement-file-url' : ($library ? 'media-url' : 'mdlib-media-url');
?>
<?php if ($draft): ?>
<form hidden class="media-single-wrap asset-detail jy-image-detail jy-media-placement" data-media-detail="placement"
      data-media-field-context="<?= e($mediaContext['field']) ?>" data-media-placement="<?= e($mediaPickerId) ?>"
      data-media="<?= e(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) ?>">
<?php else: ?>
<div class="media-single-wrap asset-detail jy-image-detail"<?= $gallery ? ' data-media-detail="gallery"' : '' ?>>
<?php endif; ?>
  <div class="media-single-card asset-detail-card">
    <div class="media-grid">
      <div class="media-left">
        <?php media_detail_preview($row, $data, $draft); ?>
      </div>
      <div class="media-right">
        <div class="asset-detail-kicker"><?= e(__('Media Library')) ?> / <?= e(__('Details')) ?></div>
        <h3 class="asset-detail-title"><?= $draft ? e(__('Image details')) : e($data['title'] ?: $data['filename']) ?></h3>
        <div class="asset-detail-subtitle"><?= e($data['filename'] ?? '') ?></div>
        <?php if ($draft): ?><small hidden role="status" data-placement-reused><?= e(__('Using existing image')) ?></small><?php endif; ?>
        <div class="asset-detail-actions">
          <a class="asset-detail-open" data-file-link<?= $draft ? '' : ' href="'.e($url).'"' ?> target="_blank" rel="noopener noreferrer"><?= e(__('Open in new tab')) ?> <span aria-hidden="true">&nearr;</span></a>
          <?= $actions ?>
        </div>
        <div class="media-section-title"><?= e(__('Metadata')) ?>
          <?php if ($draft && !empty($mediaContext['content_locale'])): ?><span class="jy-image-locale"><?= e(strtoupper($mediaContext['content_locale'])) ?></span><?php endif; ?>
        </div>
        <?php if ($library): ?>
          <form id="media-edit-form" class="asset-detail-fields" data-media-detail="library" data-media-id="<?= (int)$row['id'] ?>" data-unsaved-guard>
            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <?php foreach ($mediaContext as $key => $value): if ($key === 'schema' || $value === null) continue; ?>
              <input type="hidden" name="media_<?= e($key) ?>" value="<?= e($value) ?>">
            <?php endforeach; ?>
            <?php do_action('media_admin_detail_before_fields', $row, $data, $mediaContext, $pdo); ?>
            <?php media_detail_library_fields($row, false, $data); ?>
        <?php elseif ($draft): ?>
          <div class="asset-detail-fields jy-media-placement-fields">
            <small data-placement-scope><?= e(__('Changes apply only to this image in this content.')) ?></small>
            <?php do_action('media_placement_fields', $mediaContext, $pdo); ?>
            <?php media_detail_metadata(); ?>
          </div>
        <?php else: ?>
          <div class="asset-detail-fields">
            <?php foreach (['title'=>__('Title'), 'alt'=>__('Alt text'), 'caption'=>__('Caption'), 'credit'=>__('Credit')] as $key=>$label): ?>
              <div><strong><?= e($label) ?></strong><div><?= e($data[$key] ?? '') ?></div></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php media_detail_file($urlId, $url); ?>
        <?php if ($library) do_action('media_admin_detail_after_fields', $row, $data, $mediaContext, $pdo); ?>
        <?php if ($draft && !$editing): ?>
          <small hidden role="status" data-metadata-status></small>
        <?php endif; ?>
        <div class="actions">
          <?php if ($library): ?>
            <button type="button" class="media-btn media-btn-save" id="media-save-btn"><?= e(__('Save')) ?></button>
            <button type="button" class="media-btn media-btn-delete" id="media-delete-btn"><?= e(__('Delete')) ?></button>
          <?php elseif ($draft): ?>
            <button type="submit" class="media-btn media-btn-save"><?= e($editing ? __('Apply changes') : __('Use image')) ?></button>
            <?php if (!$editing): ?>
              <button type="button" class="media-btn" hidden data-save-metadata
                      data-help="<?= e(__('Use Image applies edits here. Save Metadata updates the shared Media Library.')) ?>"
                      data-saved="<?= e(__('Metadata saved to the Media Library.')) ?>"
                      data-empty="<?= e(__('No changes to save')) ?>"
                      data-saving="<?= e(__('Saving...')) ?>"
                      data-error="<?= e(__('Failed to save changes.')) ?>"><?= e(__('Save Metadata')) ?></button>
            <?php endif; ?>
            <button type="button" class="media-btn" data-placement-cancel><?= e($editing ? __('Cancel') : __('Back')) ?></button>
            <?php if ($editing && $mediaContext['field'] === 'content'): ?>
              <button type="button" class="media-btn media-btn-delete" data-placement-remove><?= e(__('Remove from content')) ?></button>
            <?php endif; ?>
          <?php else: ?>
            <button type="button" class="media-btn media-btn-save" data-picker-use><?= e(__('Use image')) ?></button>
            <button type="button" class="media-btn" data-picker-back><?= e(__('Back')) ?></button>
          <?php endif; ?>
        </div>
        <?php if ($library): ?></form><?php endif; ?>
      </div>
    </div>
  </div>
<?= $draft ? '</form>' : '</div>' ?>
<?php if (!$gallery) return; ?>
<script>
// Non-editor selectors can inspect or use an asset, never submit a Library edit.
(() => {
  const pane = document.querySelector('[data-media-detail="gallery"]');
  const picker_id = <?= json_encode($mediaPickerId) ?>;
  const detail = { ...<?= json_encode($data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>,
    context: <?= json_encode($mediaContext, JSON_HEX_TAG) ?>, picker_id };
  pane.querySelector('[data-file-copy]').onclick = async () => {
    const input = pane.querySelector('[data-file-url]');
    try { await navigator.clipboard.writeText(input.value); }
    catch (_) { input.select(); document.execCommand('copy'); }
  };
  pane.querySelector('[data-picker-use]').onclick = () => {
    document.dispatchEvent(new CustomEvent('media:insert', { detail }));
    window.dispatchEvent(new CustomEvent('media:insert', { detail }));
    if (parent !== window) parent.postMessage({ type: 'media:insert', detail, picker_id }, window.location.origin);
  };
  pane.querySelector('[data-picker-back]').onclick = () => {
    const url = <?= json_encode(ADMIN_BASE_PATH . '/admin/modal_img/list_modal.php?embedded=1&' . media_picker_query($mediaContext, $mediaPickerId)) ?>;
    if (window.adamModalOpen) window.adamModalOpen(url);
    else location.assign(url);
  };
})();
</script>
