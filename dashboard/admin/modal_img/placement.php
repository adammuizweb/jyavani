<?php
declare(strict_types=1);

// Included by the authorized picker. These fields edit a draft, never a library row.
if (empty($placement) || empty($mediaPickerId) || !isset($mediaContext, $pdo)) {
    http_response_code(404);
    exit;
}
?>
<form hidden data-media-placement="<?= h($mediaPickerId) ?>" class="jy-media-placement"
      data-media="<?= h(json_encode($editMedia, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) ?>">
  <h3><?= h(__('Image details')) ?><?php if ($mediaContext['content_locale']): ?> · <?= h(strtoupper($mediaContext['content_locale'])) ?><?php endif; ?></h3>
  <img data-placement-preview alt="">
  <div class="jy-media-placement-fields">
    <?php do_action('media_placement_fields', $mediaContext, $pdo); ?>
    <label><?= h(__('Title')) ?><input name="title" type="text" maxlength="4096"></label>
    <label><?= h(__('Alt text')) ?><input name="alt" type="text" maxlength="4096"></label>
    <label><?= h(__('Caption')) ?><textarea name="caption" rows="2"></textarea></label>
  </div>
  <footer>
    <?php if ($editMedia && $mediaContext['field'] === 'content'): ?>
      <button type="button" class="btn btn-danger" data-placement-remove><?= h(__('Remove from content')) ?></button>
    <?php endif; ?>
    <button type="button" class="btn" data-placement-cancel><?= h($editMedia ? __('Cancel') : __('Back')) ?></button>
    <button type="submit" class="btn btn-primary"><?= h($editMedia ? __('Apply changes') : __('Use image')) ?></button>
  </footer>
</form>
