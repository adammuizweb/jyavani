<?php
declare(strict_types=1);

// Called only after the owning dashboard endpoint has checked media access.
function media_detail_absolute_url(string $url, PDO $pdo): string
{
    if ($url === '' || preg_match('~^https?://~i', $url)) return $url;
    $origin = app_site_origin($pdo);
    if (str_starts_with($url, '//')) return parse_url($origin, PHP_URL_SCHEME) . ':' . $url;
    return rtrim($origin, '/') . '/' . ltrim($url, '/');
}

function media_detail_preview(array $row, array $data, bool $draft): void
{
    $data += ['filename'=>'', 'mime'=>'', 'size'=>0, 'width'=>0, 'height'=>0, 'visibility'=>'public', 'access_scope'=>'public', 'alt'=>''];
    $size = max(0, (int)$data['size']);
    $unit = $size ? min(4, (int)floor(log($size, 1024))) : 0;
    $facts = [
        'filename' => [__('Filename'), $data['filename']], 'mime' => [__('MIME'), $data['mime']],
        'size' => [__('Size'), sprintf('%.2f %s', $size / (1024 ** $unit), ['B', 'KB', 'MB', 'GB', 'TB'][$unit])],
    ];
    if ($draft || ($data['width'] && $data['height'])) $facts['dimensions'] = [__('Dimensions'), $data['width'] . ' × ' . $data['height'] . ' px'];
    if (!empty($row['created_at'])) $facts['uploaded'] = [__('Uploaded'), $row['created_at']];
    if ($draft) $facts['credit'] = [__('Credit'), $data['credit'] ?? ''];
    $visibility = $data['visibility'];
    $accessScope = $data['access_scope'];
    $showAccessScope = !($visibility === 'public' && $accessScope === 'public');
    ?>
    <div class="img-frame" title="<?= e($data['filename']) ?>">
      <img data-media-preview <?= $draft ? 'data-placement-preview' : 'src="'.e($data['url']).'"' ?> alt="<?= e($data['alt']) ?>">
    </div>
    <div class="media-meta">
      <?php foreach ($facts as $key => [$label, $value]): ?>
        <div class="media-meta-row"><span class="media-meta-label"><?= e($label) ?></span><span class="media-meta-value" data-file-fact="<?= $key ?>"><?= e($value) ?></span></div>
      <?php endforeach; ?>
      <?php if (isset($row['visibility'])): ?>
        <div class="media-meta-badges">
          <span class="badge badge--<?= $visibility === 'private' ? 'warn' : 'ok' ?>"><?= e(strtoupper($visibility)) ?></span>
          <?php if ($showAccessScope): ?><span class="badge badge--info"><?= e(content_access_scope_label($accessScope)) ?></span><?php endif; ?>
          <?php if (!$data['is_downloadable']): ?><span class="badge badge--danger"><?= e(__('NO DOWNLOAD')) ?></span><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
}

function media_detail_is_placement(array $request, array $context, ?string $picker): bool
{
    return $picker !== null && ($request['media_placement'] ?? '') === '1'
        && $context['selection_mode'] === 'review'
        && in_array($context['field'], ['content', 'featured'], true);
}

function media_detail_file(string $urlId, string $url): void
{
    ?>
    <div class="media-url-section">
      <div class="media-section-title" id="<?= $urlId ?>-label"><?= e(__('File URL')) ?></div>
      <div class="media-url-row">
        <input class="media-url-path" id="<?= $urlId ?>" aria-labelledby="<?= $urlId ?>-label" data-file-url data-media-url type="text" readonly value="<?= e($url) ?>">
        <button type="button" class="copy-btn" data-file-copy data-action="copy-url"><?= e(__('Copy')) ?></button>
      </div>
    </div>
    <?php
}

// Placement fields start empty. The picker supplies the current occurrence's draft.
function media_detail_metadata(?array $row = null, bool $modal = false): void
{
    $library = $row !== null;
    $labels = ['title' => __('Title'), 'alt' => __('Alt text'), 'caption' => __('Caption')];
    if ($library) $labels['credit'] = __('Credit');
    foreach ($labels as $name => $label) {
        $id = ($library ? ($modal ? 'mdlib-field-' : 'field-') : 'placement-field-') . $name;
        $value = e($row[$name] ?? '');
        ?>
      <div data-media-field="<?= $name ?>"<?= $library ? ' class="mdlib-field"' : '' ?>>
        <label for="<?= $id ?>"><?= e($label) ?></label>
        <?php if ($name === 'caption'): ?>
          <textarea id="<?= $id ?>" name="caption" rows="<?= $library ? 3 : 2 ?>"><?= $value ?></textarea>
        <?php else: ?>
          <input id="<?= $id ?>" name="<?= $name ?>" type="text"<?= $library ? '' : ' maxlength="4096"' ?> value="<?= $value ?>">
        <?php endif; ?>
      </div>
        <?php
    }
}

function media_detail_library_fields(array $row, bool $modal = false, array $data = []): void
{
    $prefix = $modal ? 'mdlib-' : '';
    $target = $row['link_target'] ?? $row['target_attribute'] ?? '';
    $options = ['' => __('Default'), '_self' => __('Open in same tab (_self)'), '_blank' => __('Open in new tab (_blank)'), '_parent' => '_parent', '_top' => '_top'];
    // Start with the same localized text as the list and preview. Keep link
    // and access settings bound to the stored row, not its display projection.
    media_detail_metadata(array_intersect_key($data, array_flip(['title', 'alt', 'caption', 'credit'])) + $row, $modal);
    ?>
    <div class="mdlib-field">
      <label for="<?= $prefix ?>field-target-url"><?= e(__('Target URL')) ?></label>
      <input id="<?= $prefix ?>field-target-url" type="text" name="target_url" value="<?= e($row['link_url'] ?? $row['target_url'] ?? '') ?>">
    </div>
    <div class="mdlib-field">
      <label for="<?= $prefix ?>field-target-attr"><?= e(__('Open behavior')) ?></label>
      <select id="<?= $prefix ?>field-target-attr" class="mdlib-select" name="target_attribute">
        <?php foreach ($options as $value => $text): ?>
          <option value="<?= e($value) ?>"<?= $target === $value ? ' selected' : '' ?>><?= e($text) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php if (isset($row['visibility'])): ?>
    <div class="mdlib-field">
      <?php if ($row['visibility'] === 'public'): ?>
        <div class="field-heading">
          <span id="<?= $prefix ?>media-public-scope-label" class="asset-scope-label"><?= e(__('Access Scope')) ?></span>
          <span class="field-help">
            <button type="button" class="field-help__trigger" aria-label="<?= e(__('Access Scope')) ?>" aria-describedby="<?= $prefix ?>media-public-scope-help" aria-controls="<?= $prefix ?>media-public-scope-help" aria-expanded="false">?</button>
            <span id="<?= $prefix ?>media-public-scope-help" class="field-help__tooltip" role="tooltip"><?= e(__('Public media always has public access scope. For private, re-upload in Private mode.')) ?></span>
          </span>
        </div>
        <input type="hidden" name="access_scope" value="public">
        <div class="asset-scope-readonly" role="textbox" aria-readonly="true" aria-labelledby="<?= $prefix ?>media-public-scope-label"><?= e(__('Public')) ?></div>
      <?php else: ?>
        <label for="<?= $prefix ?>field-access-scope"><?= e(__('Access Scope')) ?></label>
        <select id="<?= $prefix ?>field-access-scope" class="mdlib-select" name="access_scope">
          <option value="editorial"><?= e(__('Content Team')) ?></option>
          <option value="admin"<?= ($row['access_scope'] ?? '') === 'admin' ? ' selected' : '' ?>><?= e(__('Administrator')) ?></option>
        </select>
      <?php endif; ?>
    </div>
    <label class="<?= $modal ? 'mdlib-checkline' : 'file-check-label' ?>">
      <input type="checkbox" class="adam-choice" name="is_downloadable" value="1"<?= ($row['is_downloadable'] ?? 1) ? ' checked' : '' ?>>
      <?= e(__('Allow download')) ?>
    </label>
    <?php endif; ?>
    <?php
}
