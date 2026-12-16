<?php
declare(strict_types=1);

// /adiwira/admin/media/single.php
require_once __DIR__ . '/../_guard.php';

[$uid, $role] = adiwira_require_editorial($pdo, false);

header('Content-Type: text/html; charset=utf-8');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    echo '<div>' . __('Invalid ID') . '</div>';
    exit;
}

$r = media_load_live($pdo, $id);
if ($r && !media_user_can_read($pdo, $uid, $r)) $r = null;

if (!$r) {
    echo '<div>' . __('Media not found') . '</div>';
    exit;
}

require_once dirname(__DIR__, 3) . '/cfg/helpers/media_detail.php';
$mediaContext = media_picker_context_from_request($_GET, [
    'surface' => 'admin.media.detail',
    'consumer' => 'core',
    'resource_id' => $id,
    'content_locale' => function_exists('content_default_locale') ? content_default_locale() : null,
    'allow_edit' => true,
    'allow_delete' => true,
]);
$mediaData = media_filter_data($pdo, $r, $mediaContext, true);
$displayClientUrl = (string)($mediaData['url'] ?? '');
$copyUrl = media_detail_absolute_url($displayClientUrl, $pdo);
$detailActionContext = asset_detail_action_context('media', 'admin.media.detail', $r, $displayClientUrl, (int)$uid);
$detailActions = asset_detail_actions_render($pdo, $detailActionContext);
?>
<div class="media-single-wrap asset-detail">
  <div class="media-single-card asset-detail-card">
    <div class="media-grid">
      <div class="media-left">
        <?php media_detail_preview($r, $mediaData, false); ?>
      </div>

      <div class="media-right">
        <div class="asset-detail-kicker"><?=_e('Media Library')?> / <?=_e('Details')?></div>
        <h3 class="asset-detail-title"><?= htmlspecialchars((string)(($mediaData['title'] ?? '') ?: $r['filename']), ENT_QUOTES, 'UTF-8') ?></h3>
        <div class="asset-detail-subtitle"><?= htmlspecialchars((string)$r['filename'], ENT_QUOTES, 'UTF-8') ?></div>
        <div class="asset-detail-actions">
          <a class="asset-detail-open" href="<?= htmlspecialchars($displayClientUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><?=_e('Open in new tab')?> <span aria-hidden="true">&nearr;</span></a>
          <?= $detailActions ?>
        </div>
        <div class="media-section-title"><?=_e('Metadata')?></div>

        <form id="media-edit-form" class="asset-detail-fields" data-media-detail="library" data-media-id="<?= (int)$r['id'] ?>" data-unsaved-guard>
          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <?php foreach ($mediaContext as $key => $value): if ($key === 'schema' || $value === null) continue; ?>
            <input type="hidden" name="media_<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') ?>">
          <?php endforeach; ?>

          <?php do_action('media_admin_detail_before_fields', $r, $mediaData, $mediaContext, $pdo); ?>

          <?php media_detail_library_fields($r, false); ?>

          <div class="media-url-section">
            <div class="media-section-title"><?=_e('File URL')?></div>
            <div class="media-url-row">
              <input type="text" data-media-url id="media-url" class="media-url-path" readonly value="<?= htmlspecialchars($copyUrl, ENT_QUOTES, 'UTF-8') ?>">
              <button type="button" class="copy-btn" data-action="copy-url"><?=_e('Copy')?></button>
            </div>
          </div>

          <?php do_action('media_admin_detail_after_fields', $r, $mediaData, $mediaContext, $pdo); ?>
          <div class="actions">
            <button type="button" class="media-btn media-btn-save" id="media-save-btn"><?=_e('Save')?></button>
            <button type="button" class="media-btn media-btn-delete" id="media-delete-btn"><?=_e('Delete')?></button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
