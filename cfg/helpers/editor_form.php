<?php
declare(strict_types=1);

/** A translated, user-safe validation message from a pre-commit listener. */
final class ContentEditorValidationException extends InvalidArgumentException {}

/** Vendor requirements for the current dashboard document, including extension adapters. */
function content_editor_page_engines(string $page, array $scripts, bool $pluginPage): array
{
    $modes = match ($page) {
        'admin/posts/add', 'admin/posts/edit', 'admin/pages/add', 'admin/pages/edit',
        'admin/themes/customize' => ['quill', 'codemirror'],
        'admin/themes/add', 'admin/themes/edit', 'admin/themes/source', 'admin/shortcodes/layout' => ['codemirror'],
        default => [],
    };
    foreach ($scripts as $script) {
        $path = explode('?', (string)$script, 2)[0];
        if ($path === '/static/js/edit/quill.js') $modes[] = 'quill';
        if ($path === '/static/js/edit/codemirror.js') $modes[] = 'codemirror';
    }
    // Older plugin pages may use vendor globals directly without declaring adapters.
    if ($pluginPage && !$modes) $modes = ['quill', 'codemirror'];
    $extra = function_exists('apply_filters') ? apply_filters('admin_editor_engines', [], $page) : [];
    if (is_array($extra)) {
        foreach ($extra as $mode) if (in_array($mode, ['quill', 'codemirror'], true)) $modes[] = $mode;
    }
    return array_values(array_unique($modes));
}

/** Presentation defaults only. The caller owns authorization, data and the form action. */
function content_editor_profile(string $type, string $operation, ?string $prefix = null): array
{
    $heading = match ($type) {
        'article' => 'Post Settings',
        'page' => 'Page Settings',
        'theme' => 'Theme Settings',
        default => throw new InvalidArgumentException('Unknown editor profile.'),
    };
    if (!in_array($operation, ['add', 'edit'], true)) {
        throw new InvalidArgumentException('Unknown editor operation.');
    }
    $useCoreIds = $prefix === null;
    $prefix ??= ($type === 'article' ? 'post' : $type) . '-' . $operation;
    if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $prefix) !== 1) {
        throw new InvalidArgumentException('Invalid editor prefix.');
    }
    return [
        'schema' => 1,
        'resource_type' => $type,
        'operation' => $operation,
        'prefix' => $prefix,
        'use_core_ids' => $useCoreIds,
        'settings_label' => $heading,
        'modes' => $type === 'theme' ? ['codemirror'] : ['quill', 'codemirror'],
    ];
}

/** Only persisted, URL-only thumbnails are candidates for implicit discovery. */
function content_editor_thumbnail_values(PDO $pdo, int $actorId, array $post, array $submitted): array
{
    $url = $submitted['thumbnail'] ?? $post['thumbnail'] ?? '';
    $url = is_string($url) ? trim($url) : '';
    $id = $submitted['thumbnail_media_id'] ?? $post['thumbnail_media_id'] ?? null;
    $candidate = null;
    if (!$id && empty($post['thumbnail_media_id']) && $url !== '' && $url === ($post['thumbnail'] ?? null)) {
        $candidate = media_legacy_thumbnail_id($pdo, $url, $actorId);
    }
    return ['thumbnail' => $url, 'thumbnail_media_id' => $id, 'thumbnail_candidate' => $candidate];
}

/** Called with the post and actor locked. Never switch a recovered ID to a different file. */
function content_editor_validate_thumbnail(PDO $pdo, int $actorId, array $stored, ?string $url, mixed $id, bool $recovered): ?int
{
    if ($recovered) {
        $matched = $url !== null && $url === ($stored['thumbnail'] ?? null)
            ? media_legacy_thumbnail_id($pdo, $url, $actorId, true) : null;
        if ($matched === null || (!is_string($id) && !is_int($id)) || (string)$matched !== (string)$id
            || (!empty($stored['thumbnail_media_id']) && (int)$stored['thumbnail_media_id'] !== $matched)) {
            throw new ContentEditorValidationException(__('The thumbnail changed. Reload the editor and select the image again.'));
        }
        return $matched;
    }
    return media_validate_featured_selection($pdo, $id, $url, $actorId, true);
}

/** Featured media controls. Keep the URL and media identity in the same form. */
function content_editor_render_thumbnail(array $profile, array $values, bool $allowUrl, string $locale): string
{
    $consumer = match ($profile['resource_type']) {
        'article' => 'post',
        'page' => 'page',
        default => throw new InvalidArgumentException('This editor does not support featured media.'),
    };
    $prefix = ($profile['use_core_ids'] ?? false) ? '' : content_editor_escape($profile['prefix']) . '-';
    $url = is_string($values['thumbnail'] ?? null) ? trim($values['thumbnail']) : '';
    $mediaId = filter_var($values['thumbnail_media_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $candidate = $profile['operation'] === 'edit' && !$mediaId
        ? filter_var($values['thumbnail_candidate'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    $preview = $url !== '' && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['', 'http', 'https'], true);
    ob_start();
    ?>
    <div class="mt-12" role="group" aria-labelledby="<?= $prefix ?>thumbnail-label" data-editor-thumbnail
         data-consumer="<?= $consumer ?>" data-operation="<?= content_editor_escape($profile['operation']) ?>"
         data-removed="<?= content_editor_escape(__('Media was deleted from the gallery.')) ?>"
         data-unavailable="<?= content_editor_escape(__('Media selector not available yet.')) ?>">
      <div id="<?= $prefix ?>thumbnail-label"><?= content_editor_escape(__('Thumbnail')) ?></div>
      <div class="thumb-row">
        <button type="button" class="btn jy-placement-featured" data-edit-thumbnail hidden><?= content_editor_escape(__('Edit image')) ?></button>
        <?php if ($candidate): ?>
          <input type="hidden" name="thumbnail_recovered" data-thumbnail-candidate="<?= $candidate ?>" value="">
        <?php endif; ?>
        <input type="<?= $allowUrl ? 'text' : 'hidden' ?>" id="<?= $prefix ?>thumbnail-input" name="thumbnail" value="<?= content_editor_escape($url) ?>"
               <?php if ($allowUrl): ?>class="inpud" aria-label="<?= content_editor_escape(__('Thumbnail URL')) ?>" placeholder="<?= content_editor_escape(__('Thumbnail URL')) ?>" hidden<?php endif; ?>>
        <input type="hidden" id="<?= $prefix ?>thumbnail-media-id-input" name="thumbnail_media_id" value="<?= $mediaId ?: '' ?>">
        <div class="thumb-source-actions">
          <button type="button" id="<?= $prefix ?>btn-open-media-for-thumb" class="thumb-gallery-btn" data-content-locale="<?= content_editor_escape($locale) ?>">
            <?= svg_ico('image') ?> <span><?= content_editor_escape(__('Gallery')) ?></span>
          </button>
          <?php if ($allowUrl): ?>
          <button type="button" id="<?= $prefix ?>btn-toggle-url-input" class="thumb-url-btn" aria-expanded="false"
                  aria-controls="<?= $prefix ?>thumbnail-input" data-hide-label="<?= content_editor_escape(__('Hide URL input')) ?>">
            <?= svg_ico('link') ?> <span><?= content_editor_escape(__('Insert via URL')) ?></span>
          </button>
          <?php endif; ?>
        </div>
        <button type="button" id="<?= $prefix ?>thumbnail-clear" class="thumb-clear-btn" title="<?= content_editor_escape(__('Clear')) ?>" aria-label="<?= content_editor_escape(__('Clear')) ?>"<?= $url === '' ? ' hidden' : '' ?>>&times;</button>
      </div>
      <div id="<?= $prefix ?>thumbnail-preview" class="thumbnail-preview mt-12" aria-live="polite">
        <?php if ($preview): ?><img src="<?= content_editor_escape($url) ?>" data-media-id="<?= $mediaId ?: '' ?>" alt=""><?php endif; ?>
      </div>
    </div>
    <?php
    return (string)ob_get_clean();
}

function content_editor_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Submitted empty fields deliberately clear stored values on a rejected form. */
function content_editor_metadata_values(mixed $meta, array $submitted = []): array
{
    if (is_string($meta)) $meta = json_decode($meta, true);
    if (!is_array($meta)) $meta = [];
    $description = $submitted['meta_description'] ?? $meta['meta_tags']['description'] ?? '';
    return [
        'sidebar_override' => content_sidebar_override_normalize($submitted['sidebar_override'] ?? $meta['sidebar'] ?? ''),
        'meta_description' => is_string($description) ? $description : '',
    ];
}

function content_editor_render_sidebar(array $profile, string $value, bool $enabled): string
{
    $value = content_sidebar_override_normalize($value);
    if (!$enabled) {
        return '<input type="hidden" name="sidebar_override" value="' . $value . '" data-content-sidebar-override-preserved>';
    }
    $id = content_editor_escape($profile['prefix']) . '-sidebar';
    $choices = ['' => __('Default (follow global hierarchy)'), 'right' => __('Right'), 'left' => __('Left'), 'hide' => __('Hide')];
    ob_start();
    ?>
    <div class="section-divider" data-content-sidebar-override>
      <label class="section-label" for="<?= $id ?>"><?= svg_ico('columns-2', '', ['width' => '16', 'height' => '16']) ?> <?= content_editor_escape(__('Sidebar Position')) ?></label>
      <select id="<?= $id ?>" name="sidebar_override" class="inp inp-w100">
        <?php foreach ($choices as $key => $label): ?>
        <option value="<?= $key ?>"<?= $key === $value ? ' selected' : '' ?>><?= content_editor_escape($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php
    return (string)ob_get_clean();
}

function content_editor_render_social_preview(PDO $pdo, array $post = []): string
{
    $origin = app_site_origin($pdo);
    $image = social_image_url((string)settings_get($pdo, 'default_og_image', ''), $origin);
    ob_start();
    ?>
    <details class="jy-social-preview" data-social-preview
             data-origin="<?= content_editor_escape($origin) ?>"
             data-title="<?= content_editor_escape((string)settings_get($pdo, 'site_title', '')) ?>"
             data-description="<?= content_editor_escape(trim((string)settings_get($pdo, 'site_description', ''))) ?>"
             data-custom="<?= settings_get($pdo, 'enable_custom_meta', '0') === '1' ? '1' : '0' ?>"
             data-thumbnail="<?= content_editor_escape((string)($post['display_image'] ?? $post['thumbnail'] ?? '')) ?>"
             data-image="<?= content_editor_escape($image) ?>">
        <summary><?= _e('Social media preview') ?></summary>
        <div class="jy-social-preview__card">
            <img alt="" referrerpolicy="no-referrer" hidden>
            <div>
                <small><?= content_editor_escape((string)parse_url($origin, PHP_URL_HOST)) ?></small>
                <strong data-preview-title></strong>
                <span data-preview-description></span>
            </div>
        </div>
        <small class="adam-muted"><?= _e('Preview only. Plugins and social networks may change how the link appears.') ?></small>
    </details>
    <?php
    return (string)ob_get_clean();
}

function content_editor_render_meta(array $profile, string $description): string
{
    $theme = $profile['resource_type'] === 'theme';
    $id = content_editor_escape($profile['prefix']) . '-meta-description';
    $placeholder = $theme ? __('Custom description for SEO & social share')
        : __('Custom meta description for SEO & social share. Leave empty to auto-generate from content.');
    ob_start();
    ?>
    <div class="<?= $theme ? 'mt-12' : 'section-divider' ?>" data-editor-meta>
      <label class="section-label" for="<?= $id ?>">
        <?php if (!$theme) echo svg_ico('search', '', ['width' => '16', 'height' => '16']); ?>
        <?= content_editor_escape(__('Meta Description')) ?>
      </label>
      <textarea id="<?= $id ?>" name="meta_description" rows="<?= $theme ? 2 : 3 ?>" class="inp inp-w100" maxlength="320" placeholder="<?= content_editor_escape($placeholder) ?>"<?= $theme ? '' : ' aria-describedby="' . $id . '-note"' ?>><?= content_editor_escape($description) ?></textarea>
      <?php if (!$theme): ?>
      <div class="field-note" id="<?= $id ?>-note"><?= content_editor_escape(__('Recommended: 150-160 characters. Falls back to excerpt when empty.')) ?></div>
      <?php endif; ?>
    </div>
    <?php
    return (string)ob_get_clean();
}

/** Keep the legacy Article/Page mode filter and its extension-owned selection. */
function content_editor_mode_options(array $profile, array $resource, string $requested, bool $complex = false): array
{
    $labels = ['quill' => __('Quill'), 'codemirror' => __('CodeMirror')];
    $defaults = array_intersect_key($labels, array_flip($profile['modes']));
    if ($profile['resource_type'] === 'theme') return [['codemirror' => $labels['codemirror']], 'codemirror'];
    $options = apply_filters('editor_mode_options', $defaults, $resource);
    if (!is_array($options) || !$options) $options = $defaults;
    if (array_key_exists($requested, $options)) return [$options, $requested];
    if ($complex && isset($options['codemirror'])) return [$options, 'codemirror'];
    return [$options, isset($options['quill']) ? 'quill' : (string)array_key_first($options)];
}

/** A single sticky surface. Existing extensions still receive editor_mode changes. */
function content_editor_render_bar(string $id, array $modes, string $active, string $field = 'editor_mode', bool $primary = true): string
{
    $t = static fn(string $text): string => content_editor_escape(function_exists('__') ? __($text) : $text);
    $prefix = content_editor_escape($id);
    $tools = [
        'undo' => ['Undo', 'M9 5 4 10l5 5M4 10h10a6 6 0 0 1 0 12'],
        'redo' => ['Redo', 'm15 5 5 5-5 5m5-5H10a6 6 0 0 0 0 12'],
        'indentLess' => ['Decrease indent', 'M3 4h18M3 20h18M12 9h9M12 15h9M8 9l-4 3 4 3'],
        'indentMore' => ['Increase indent', 'M3 4h18M3 20h18M12 9h9M12 15h9M4 9l4 3-4 3'],
        'wrap' => ['Wrap lines', 'M3 5h18M3 11h14a4 4 0 0 1 0 8h-5m3-3-3 3 3 3M3 18h4'],
    ];
    $switchable = count($modes) > 1;
    ob_start(); ?>
    <div class="jy-editor-bar" data-editor-bar>
      <?php if ($switchable): ?>
      <div class="jy-editor-tabs" data-editor-modes role="tablist" aria-label="<?= $t('Select Editor') ?>">
        <?php foreach ($modes as $mode => $label):
            $key = content_editor_escape((string)$mode);
            $selected = $active === (string)$mode;
        ?>
          <button type="button" role="tab" id="<?= $prefix ?>-tab-<?= $key ?>" data-editor-tab="<?= $key ?>"
                  aria-controls="<?= $primary ? $key . '-area' : $prefix . '-area-' . $key ?>"
                  aria-selected="<?= $selected ? 'true' : 'false' ?>" tabindex="<?= $selected ? '0' : '-1' ?>"><?= content_editor_escape((string)$label) ?></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if ($switchable || $primary): ?>
      <div hidden>
        <?php foreach ($modes as $mode => $label): $key = content_editor_escape((string)$mode); ?>
          <input type="radio" class="adam-choice" data-unsaved-guard-ignore name="<?= content_editor_escape($field) ?>" id="<?= $primary ? 'editor-' : $prefix . '-mode-' ?><?= $key ?>" value="<?= $key ?>" data-editor-mode="<?= $key ?>"<?= $active === (string)$mode ? ' checked' : '' ?>>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if (isset($modes['quill'])): ?>
      <div class="adam-quill adam-quill--auto" data-rich-tools hidden></div>
      <?php endif; ?>
      <?php if (isset($modes['codemirror'])): ?>
      <div class="jy-code-tools" data-code-tools role="group" aria-label="<?= $t('Code tools') ?>" hidden>
        <?php foreach ($tools as $command => [$label, $path]): ?>
        <button type="button" data-code-command="<?= $command ?>" title="<?= $t($label) ?>" aria-label="<?= $t($label) ?>"<?= $command === 'wrap' ? ' aria-pressed="true"' : '' ?>>
          <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $path ?>"/></svg>
          <?php if ($command === 'wrap'): ?><span><?= $t($label) ?></span><?php endif; ?>
        </button>
        <?php endforeach; ?>
        <span data-code-position dir="ltr" title="<?= $t('Line and column') ?>"></span>
      </div>
      <?php endif; ?>
    </div>
    <?php return (string)ob_get_clean();
}

function content_editor_parse_date(string $input): ?string
{
    if (!preg_match('/\A[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $input)) return null;
    $date = app_parse_site_datetime_local($input);
    return $date ? app_mysql_datetime($date) : null;
}

/** Missing controls are automatic. Only explicit overrides need change_dates. */
function content_editor_date_overrides(array $input): array
{
    $dates = [];
    foreach (['created_at', 'updated_at'] as $name) {
        if (!array_key_exists($name, $input) || $input[$name] === '') continue;
        $date = is_string($input[$name]) ? content_editor_parse_date($input[$name]) : null;
        if ($date === null) throw new InvalidArgumentException($name === 'created_at'
            ? 'Invalid Created At format.' : 'Invalid Updated At format.');
        $dates[$name] = $date;
    }
    return $dates;
}

/** On edits pass the locked row, including the original seconds. */
function content_editor_resolve_dates(array $overrides, array $stored = []): array
{
    $now = app_now_wall_mysql();
    return [
        'created_at' => $overrides['created_at'] ?? $stored['created_at'] ?? $now,
        'updated_at' => $overrides['updated_at'] ?? $now,
    ];
}

function content_editor_date_controls(array $row): array
{
    return [
        'created_at' => app_wall_mysql_to_datetime_local($row['created_at'] ?? null) ?? '',
        'updated_at' => app_wall_mysql_to_datetime_local($row['updated_at'] ?? null) ?? '',
    ];
}

/** Only list active transfer targets in the actor's grant scope. */
function content_editor_theme_authors(PDO $pdo, int $actor): array
{
    $scope = authorization_owner_scope_condition($pdo, $actor, 'core.theme_content.change_owner', 'u.id');
    if ($scope === null) return [];
    $stmt = $pdo->prepare('SELECT u.id, u.email FROM users u WHERE u.is_deleted = 0 AND u.is_locked = 0 AND (' . $scope['sql'] . ') ORDER BY u.email');
    $stmt->execute($scope['params']);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Stored values are site-local SQL dates; submitted controls are datetime-local strings. */
function content_editor_render_dates(array $profile, array $stored, array $submitted = []): string
{
    $editing = $profile['operation'] === 'edit';
    $labels = $editing
        ? ['created_at' => __('Created At'), 'updated_at' => __('Updated At')]
        : ['created_at' => __('Created At (optional)'), 'updated_at' => __('Updated At (optional)')];
    $html = '';
    foreach ($labels as $field => $label) {
        $original = (string)($stored[$field] ?? '');
        $value = $submitted[$field] ?? ($editing ? app_wall_mysql_to_datetime_local($original) : '');
        $manual = is_string($submitted[$field] ?? null) && $submitted[$field] !== '';
        $id = content_editor_escape($profile['prefix']) . '-' . $field;
        $note = $editing && $field === 'created_at' ? __('Automatic: keep the original date.') : __('Automatic: use the site time when saving.');
        $html .= '<div class="mt-12" data-editor-date><label for="' . $id . '">' . content_editor_escape($label) . '</label> '
            . '<label><input type="checkbox" class="adam-choice" data-editor-manual aria-controls="' . $id . '" aria-label="' . content_editor_escape($label . ': ' . __('Set manually')) . '"' . ($manual ? ' checked' : '') . '> ' . content_editor_escape(__('Set manually')) . '</label><br>'
            . '<input id="' . $id . '" type="datetime-local" name="' . $field . '" value="' . content_editor_escape(is_string($value) ? $value : '') . '" class="inp"' . ($manual ? ' required' : ' disabled') . '>'
            . '<div class="field-note"' . ($manual ? ' hidden' : '') . '>' . content_editor_escape($note) . '</div></div>';
    }
    return $html;
}

/** The optional callback renders trusted, resource-specific controls inside the accordion. */
function content_editor_render_settings(array $profile, array $values, ?callable $extraFields = null): string
{
    $prefix = content_editor_escape($profile['prefix']);
    $internal = $profile['resource_type'] === 'theme';
    $slugHelp = $profile['slug_help'] ?? ($internal
        ? __('An internal slug is a stable identifier for this theme partial. The public path below controls its web address.')
        : __('A slug is the URL-friendly part of the web address. Leave it empty to generate one automatically from the title.'));
    $length = $profile['identity_maxlength'] ?? null;
    $limit = is_int($length) && $length > 0 ? ' maxlength="' . $length . '"' : '';
    $pattern = isset($profile['slug_pattern']) ? ' pattern="' . content_editor_escape($profile['slug_pattern']) . '"' : '';
    $title = is_string($values['title'] ?? null) ? $values['title'] : '';
    $slug = is_string($values['slug'] ?? null) ? $values['slug'] : '';
    $required = ($profile['title_required'] ?? true) === true;
    ob_start();
    try {
        ?>
    <div class="adam-accordion" id="<?= $prefix ?>-settings" data-adiwira-accordion data-storage-key="adiwira.editor.<?= $prefix ?>.open" data-open="1">
      <button type="button" class="adam-accordion-toggle" aria-expanded="true" aria-controls="<?= $prefix ?>-settings-body">
        <?= svg_ico('cog', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) ?> <?= content_editor_escape(__($profile['settings_label'])) ?>
        <span class="chevron" aria-hidden="true">▸</span>
      </button>
      <div class="adam-accordion-body" id="<?= $prefix ?>-settings-body">
        <label><?= content_editor_escape(__('Title')) ?><?php if ($required): ?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?= content_editor_escape(__('Required')) ?>)</span><?php endif; ?><br>
          <input type="text" name="title" value="<?= content_editor_escape($title) ?>" class="inpud"<?= $limit ?><?= $required ? ' required aria-required="true"' : '' ?>>
        </label>
        <div class="field-heading field-heading--spaced">
          <label for="<?= $prefix ?>-slug"><?= content_editor_escape($internal ? __('Internal slug (optional)') : __('Slug (optional)')) ?></label>
          <span class="field-help">
            <button type="button" class="field-help__trigger" aria-label="<?= content_editor_escape(__('What is a slug?')) ?>" aria-describedby="<?= $prefix ?>-slug-help" aria-controls="<?= $prefix ?>-slug-help" aria-expanded="false">?</button>
            <span id="<?= $prefix ?>-slug-help" class="field-help__tooltip" role="tooltip"><?= content_editor_escape($slugHelp) ?></span>
          </span>
        </div>
        <input type="text" id="<?= $prefix ?>-slug" name="slug" value="<?= content_editor_escape($slug) ?>" class="inpud"<?= $limit . $pattern ?>>
        <?php if ($extraFields !== null) $extraFields(); ?>
      </div>
    </div>
        <?php
        return (string)ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

/** Only offer caller-authorized statuses. Schedule eligibility is a separate site setting. */
function content_editor_render_publish_row(
    array $profile,
    string $status,
    array $statuses,
    bool $schedulingEnabled = false,
    string $scheduleAt = ''
): string {
    $labels = ['draft' => 'Draft', 'published' => 'Published', 'private' => 'Private', 'scheduled' => 'Scheduled'];
    $available = [];
    foreach ($statuses as $choice) {
        if (!is_string($choice) || !isset($labels[$choice])) {
            throw new InvalidArgumentException('Invalid editor status.');
        }
        if ($choice === 'scheduled' && (!$schedulingEnabled || ($profile['operation'] === 'edit' && $status === 'published'))) continue;
        $available[$choice] = $labels[$choice];
    }
    if (!$available) throw new InvalidArgumentException('At least one editor status is required.');
    $statusId = $profile['status_id'] ?? $profile['prefix'] . '-status';
    ob_start();
    ?>
    <div class="content-publish-row mt-12">
      <label><?= content_editor_escape(__('Status')) ?><br>
        <select name="status" id="<?= content_editor_escape($statusId) ?>" class="inp">
          <?php foreach ($available as $choice => $label): ?>
          <option value="<?= $choice ?>"<?= $choice === $status ? ' selected' : '' ?>><?= content_editor_escape(__($label)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <?php if (isset($available['scheduled'])): ?>
      <label data-content-schedule hidden><?= content_editor_escape(__('Publish At')) ?> (<?= content_editor_escape(app_timezone_id()) ?>)<br>
        <input type="datetime-local" name="schedule_at" value="<?= content_editor_escape($scheduleAt) ?>" class="inp">
        <span class="field-note"><?= content_editor_escape(__('Required when status is Scheduled. The time must be in the future.')) ?></span>
      </label>
      <?php endif; ?>
    </div>
    <?php
    return (string)ob_get_clean();
}
