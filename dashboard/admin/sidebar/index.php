<?php
declare(strict_types=1);
require_once __DIR__ . '/../_deny.php';
if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}
require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';
[$uid] = adiwira_require_permission($pdo, 'core.sidebar.manage', false);
$sidebarActor = authorization_actor($pdo, $uid);
$canManageRawHtml = $sidebarActor !== null && $sidebarActor['is_site_owner'] === true;
$canTranslateSidebar = function_exists('ct_user_can_integration')
    && ct_user_can_integration($pdo, 'core.sidebar.manage', $uid);

require_once __DIR__ . '/../../../cfg/helpers/sidebar_helper.php';

$errors = [];
$success_msg = '';
$base = ADMIN_BASE_PATH;
$self_url = $base . '/?page=admin/sidebar/index';
$translationLocales = $canTranslateSidebar && function_exists('ct_enabled_locales') ? ct_enabled_locales($pdo) : [];
$translationLocale = trim((string)($_GET['ct_locale'] ?? ''));
if (!in_array($translationLocale, $translationLocales, true)) $translationLocale = '';

$hasHelper = function_exists('sidebar_zone_get_all');
$zones = $hasHelper ? sidebar_zone_get_all($pdo) : [];

$selectedZoneId = (int)($_GET['zone_id'] ?? 0);
if ($selectedZoneId > 0 && $hasHelper && function_exists('sidebar_zone_get_by_id')) {
    $zoneCheck = sidebar_zone_get_by_id($pdo, $selectedZoneId);
    if (!$zoneCheck) $selectedZoneId = 0;
} else {
    $selectedZoneId = 0;
}
if ($selectedZoneId <= 0) {
    $first = $zones[0] ?? null;
    $selectedZoneId = $first ? (int)$first['id'] : 0;
}
$currentZone = null;
$currentItems = [];
if ($selectedZoneId > 0 && $hasHelper) {
    $currentZone = sidebar_zone_get_by_id($pdo, $selectedZoneId);
    $currentItems = $currentZone ? sidebar_zone_get_items($pdo, $selectedZoneId) : [];
}
$currentItemsById = [];
foreach ($currentItems as $currentItem) {
    $currentItemsById[(int)$currentItem['id']] = $currentItem;
}

$widget_types = [
    'search' => [
        'label' => __('Search'),
        'desc'  => __('Article search form.'),
        'default_config' => ['title' => __('Search'), 'placeholder' => __('Search articles...')],
    ],
    'last_posts' => [
        'label' => 'Last Post (List Title)',
        'desc'  => __('Latest articles list - titles only.'),
        'default_config' => ['title' => __('Recent Articles'), 'limit' => 5, 'type' => 'article'],
    ],
    'editor_pick' => [
        'label' => 'Editor Pick (Card)',
        'desc'  => __('Featured posts with card/shortcode display.'),
        'default_config' => ['title' => __("Editor's Pick"), 'limit' => 3, 'layout' => 'cards', 'type' => 'article', 'random' => false],
    ],
    'html' => [
        'label' => 'Custom HTML',
        'desc'  => __('Custom HTML content.'),
        'default_config' => ['title' => '', 'html' => ''],
    ],
    'categories' => [
        'label' => __('Categories'),
        'desc'  => __('Category list.'),
        'default_config' => ['title' => __('Categories'), 'limit' => 30, 'only_parents' => true],
    ],
    'shortcode_preset' => [
        'label' => __('Published Preset'),
        'desc'  => __('Render a published Preset using its saved query and Collection Layout.'),
        'default_config' => ['title' => '', 'preset_slug' => ''],
    ],
];
$widget_types = apply_filters('sidebar_widget_types', $widget_types);
$delegatedConfigurableTypes = ['search', 'last_posts', 'editor_pick', 'categories', 'tz_social'];
$sidebarWidgetConfigFields = [];
foreach ($widget_types as $widgetType => $widgetDefinition) {
    if (!is_string($widgetType) || !is_array($widgetDefinition)) continue;
    $fields = sidebar_widget_config_fields($widgetDefinition);
    if ($fields === []) continue;
    $sidebarWidgetConfigFields[$widgetType] = $fields;
    $delegatedConfigurableTypes[] = $widgetType;
}
$delegatedConfigurableTypes = array_values(array_unique($delegatedConfigurableTypes));
$sidebarAddableWidgetTypes = array_filter(
    $widget_types,
    static fn($definition): bool => is_array($definition) && ($definition['addable'] ?? true) === true
        && ($definition['sidebar_addable'] ?? true) === true
);
$addableWidgetTypes = $canManageRawHtml
    ? $sidebarAddableWidgetTypes
    : array_intersect_key($sidebarAddableWidgetTypes, array_fill_keys($delegatedConfigurableTypes, true));
$presets = [];
$pst = $pdo->prepare("SELECT slug, title, meta FROM posts WHERE type = 'sc_preset' AND status = 'published' AND is_deleted = 0 ORDER BY title ASC");
$pst->execute();
$presets = $pst->fetchAll(PDO::FETCH_ASSOC);
$publishedPresetSlugs = [];
foreach ($presets as &$preset) {
    $slug = (string)($preset['slug'] ?? '');
    if ($slug !== '') $publishedPresetSlugs[$slug] = true;
    $config = function_exists('shortcode_preset_config_loaded')
        ? shortcode_preset_config_loaded((string)($preset['meta'] ?? ''), $preset, $pdo, ['scope' => 'sidebar_manager'])
        : json_decode((string)($preset['meta'] ?? ''), true);
    $layout = is_array($config) ? trim((string)($config['layout'] ?? '')) : '';
    $descriptor = $layout !== '' && function_exists('post_cat__layout_template_descriptor')
        ? post_cat__layout_template_descriptor($pdo, $layout)
        : null;
    $preset['layout_name'] = $layout;
    $preset['layout_source'] = (string)($descriptor['source'] ?? '');
    $preset['layout_theme_folder'] = (string)($descriptor['theme_folder'] ?? '');
}
unset($preset);
$presetOptionLabel = static function (array $preset): string {
    $label = (string)($preset['title'] ?? '') . ' (' . (string)($preset['slug'] ?? '') . ')';
    $layout = (string)($preset['layout_name'] ?? '');
    if ($layout === '') return $label;
    $owner = match ((string)($preset['layout_source'] ?? '')) {
        'theme' => sprintf(__('Theme: %s'), (string)($preset['layout_theme_folder'] ?? '')),
        'global' => __('Global'),
        default => __('Unavailable'),
    };
    return $label . ' | ' . __('Collection Layout') . ': ' . $layout . ' | ' . $owner;
};
$cats = [];
$cst = $pdo->query("SELECT id, name, slug FROM categories WHERE is_deleted = 0 ORDER BY name ASC");
if ($cst) $cats = $cst->fetchAll(PDO::FETCH_ASSOC);

// ── POST handling ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = (string)($_POST['csrf_token'] ?? '');
    if (!adiwira_csrf_validate($token)) {
        $errors[] = __('Invalid CSRF token.');
    }
    $action = (string)($_POST['_action'] ?? 'save');
    if ($action === 'add' && (string)($_POST['new_type'] ?? '') === 'shortcode_preset') {
        $presetSlug = trim((string)($_POST['new_preset_slug'] ?? ''));
        if (!isset($publishedPresetSlugs[$presetSlug])) $errors[] = __('Choose a published Preset.');
    }
    if ($action === 'save') {
        $submittedWidgets = (array)($_POST['widget'] ?? []);
        foreach ($submittedWidgets as $widgetId => $submittedWidget) {
            $existingWidget = $currentItemsById[(int)$widgetId] ?? null;
            if (!$existingWidget || !is_array($submittedWidget)) continue;
            $submittedConfig = is_array($submittedWidget['config'] ?? null) ? $submittedWidget['config'] : [];
            $existingType = (string)($existingWidget['type'] ?? '');
            if ($existingType === 'shortcode_preset' && $canManageRawHtml) {
                $presetSlug = trim((string)($submittedConfig['preset_slug'] ?? ''));
                if (!isset($publishedPresetSlugs[$presetSlug])) {
                    $errors[] = __('Choose a published Preset.');
                }
            }
            if ($existingType === 'tz_social' && function_exists('theme_zone_normalize_social_config')) {
                $invalidNetworks = [];
                theme_zone_normalize_social_config($submittedConfig, $invalidNetworks);
                $socialNetworks = theme_zone_social_networks();
                foreach ($invalidNetworks as $network) {
                    $label = (string)($socialNetworks[$network]['label'] ?? $network);
                    $errors[] = sprintf(__('Invalid URL for %s. Use a complete http:// or https:// address.'), $label);
                }
            }
        }
    }
    if ($errors !== []) $action = '';

    if ($action === 'add') {
        $type = (string)($_POST['new_type'] ?? '');
        if (!isset($addableWidgetTypes[$type])) {
            $errors[] = __('Tipe widget tidak valid.');
        } elseif (!$currentZone) {
            $errors[] = __('Choose a zone first.');
        } else {
            $cfg = $widget_types[$type]['default_config'];
            $newTitle = trim((string)($_POST['new_title'] ?? ''));
            if ($newTitle !== '') $cfg['title'] = $newTitle;

            if ($type === 'shortcode_preset') {
                $presetSlug = trim((string)($_POST['new_preset_slug'] ?? ''));
                if ($presetSlug !== '') $cfg['preset_slug'] = $presetSlug;
            }

            $maxOrder = 0;
            foreach ($currentItems as $it) {
                if ((int)$it['ordering'] > $maxOrder) $maxOrder = (int)$it['ordering'];
            }

            if (!$errors) {
                $params = [
                    ':zid' => $selectedZoneId,
                    ':typ' => $type,
                    ':title' => $cfg['title'] ?? $widget_types[$type]['label'],
                    ':cfg' => json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ':ord' => $maxOrder + 1,
                ];
                audit_transaction($pdo, static function () use ($pdo, $params, $uid): void {
                    $st = $pdo->prepare("INSERT INTO sidebar_zone_items (zone_id, type, title, config, ordering, active) VALUES (:zid, :typ, :title, :cfg, :ord, 1)");
                    $st->execute($params);
                    audit_row_changes($pdo, $uid, 'widget', 'admin.sidebar.add', [], audit_rows($pdo, 'widget', [(int)$pdo->lastInsertId()]));
                });
            }
        }
    } elseif ($action === 'delete') {
        $delId = (int)($_POST['delete_id'] ?? 0);
        if ($delId > 0) {
            try {
                sidebar_delete_items($pdo, $selectedZoneId, [$delId], $uid, 'item_delete');
            } catch (Throwable $error) {
                error_log('[sidebar-manager] item deletion failed: ' . $error->getMessage());
                $errors[] = __('Failed to delete data.');
            }
        }
    } elseif ($action === 'save') {
        $orderRaw = (string)($_POST['_widget_order'] ?? '');
        $orderIds = array_filter(array_map('trim', explode(',', $orderRaw)));
        $submitted = (array)($_POST['widget'] ?? []);
        $keepIds = [];
        $idx = 0;
        $saveDeletionEvent = null;

        try {
            if ($pdo->inTransaction()) throw new LogicException('Sidebar settings save owns its transaction.');
            $pdo->beginTransaction();
            $auditBefore = audit_rows($pdo, 'widget', [$selectedZoneId], 'zone');
            foreach ($orderIds as $wid) {
            $wid = (int)$wid;
            if ($wid <= 0 || !isset($submitted[$wid])) continue;
            $data = $submitted[$wid];
            if (!isset($currentItemsById[$wid])) continue;
            $type = (string)($currentItemsById[$wid]['type'] ?? '');
            if (!isset($widget_types[$type])) continue;
            $config = (array)($data['config'] ?? []);
            $translation = is_array($data['translation'] ?? null) ? $data['translation'] : [];
            $preserveWidgetConfig = !$canManageRawHtml && !in_array($type, $delegatedConfigurableTypes, true);
            if ($preserveWidgetConfig) {
                $config = is_array($currentItemsById[$wid]['config'] ?? null)
                    ? $currentItemsById[$wid]['config']
                    : [];
                $translation = [];
            }
            if (!$canManageRawHtml && !$preserveWidgetConfig && $type !== 'html') {
                unset($config['html']);
            }
            $title = (string)($config['title'] ?? '');
            $active = $preserveWidgetConfig
                ? !empty($currentItemsById[$wid]['active'])
                : !empty($data['active']);

            if ($type === 'last_posts') {
                $config['limit'] = max(1, min(50, (int)($config['limit'] ?? 5)));
                $config['type'] = in_array($config['type'] ?? '', ['article','page'], true) ? $config['type'] : 'article';
            }
            if ($type === 'editor_pick') {
                $config['limit'] = max(1, min(20, (int)($config['limit'] ?? 3)));
                $config['layout'] = in_array($config['layout'] ?? '', ['cards','list','card2','sliderpage'], true) ? $config['layout'] : 'cards';
                $config['type'] = in_array($config['type'] ?? '', ['article','page'], true) ? $config['type'] : 'article';
                $config['random'] = !empty($config['random']);
            }
            if ($type === 'categories') {
                $config['limit'] = max(1, min(200, (int)($config['limit'] ?? 30)));
                $config['only_parents'] = !empty($config['only_parents']);
            }
            if ($type === 'html') {
                if ($canManageRawHtml) {
                    $config['html'] = (string)($config['html'] ?? '');
                } else {
                    $existingConfig = is_array($currentItemsById[$wid]['config'] ?? null)
                        ? $currentItemsById[$wid]['config']
                        : [];
                    $config['html'] = (string)($existingConfig['html'] ?? '');
                    $translation = [];
                }
            }
            if ($type === 'shortcode_preset') {
                $config['preset_slug'] = (string)($config['preset_slug'] ?? '');
            }
            if ($type === 'tz_social' && function_exists('theme_zone_normalize_social_config')) {
                $existingConfig = is_array($currentItemsById[$wid]['config'] ?? null)
                    ? $currentItemsById[$wid]['config']
                    : [];
                $social = theme_zone_normalize_social_config($config);
                $tag = (string)($existingConfig['_title_tag'] ?? 'div');
                $titleAlign = (string)($existingConfig['_align_title'] ?? 'left');
                $contentAlign = (string)($existingConfig['_align_content'] ?? 'left');
                $config = [
                    'title' => $title,
                    '_title_tag' => in_array($tag, ['h1','h2','h3','h4','h5','h6'], true) ? $tag : 'div',
                    '_align_title' => in_array($titleAlign, ['left','center','right'], true) ? $titleAlign : 'left',
                    '_align_content' => in_array($contentAlign, ['left','center','right'], true) ? $contentAlign : 'left',
                    'enabled' => $social['enabled'],
                    'links' => $social['links'],
                ];
            }
            if (isset($sidebarWidgetConfigFields[$type])) {
                $existingConfig = is_array($currentItemsById[$wid]['config'] ?? null)
                    ? $currentItemsById[$wid]['config']
                    : [];
                $config = array_replace(
                    $existingConfig,
                    ['title' => $title],
                    sidebar_widget_normalize_config($widget_types[$type], $config, $existingConfig)
                );
            }

            $st = $pdo->prepare("UPDATE sidebar_zone_items SET type = :typ, title = :title, config = :cfg, ordering = :ord, active = :act WHERE id = :id AND zone_id = :zid");
            $st->execute([
                ':typ' => $type,
                ':title' => $title,
                ':cfg' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':ord' => $idx++,
                ':act' => $active ? 1 : 0,
                ':id' => $wid,
                ':zid' => $selectedZoneId,
            ]);
            $keepIds[] = $wid;
            if ($translationLocale !== '' && !$preserveWidgetConfig
                && ($type !== 'html' || $canManageRawHtml)
                && $canTranslateSidebar && function_exists('ct_save_sidebar_item_translation')) {
                if (!ct_save_sidebar_item_translation($pdo, $wid, $translationLocale, $translation)) {
                    throw new RuntimeException('Sidebar item translation could not be saved.');
                }
            }
            }

            if ($selectedZoneId > 0) {
                $omittedIds = array_values(array_diff(array_keys($currentItemsById), $keepIds));
                if ($omittedIds !== []) {
                    $saveDeletionEvent = sidebar_delete_items_in_transaction(
                        $pdo,
                        $selectedZoneId,
                        $omittedIds,
                        $uid,
                        'save_omitted'
                    );
                }
            }
            audit_row_changes($pdo, $uid, 'widget', 'admin.sidebar.save', $auditBefore, audit_rows($pdo, 'widget', [$selectedZoneId], 'zone'));
            if (!$pdo->commit()) throw new RuntimeException('Unable to commit sidebar settings.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[sidebar-manager] settings save failed: ' . $error->getMessage());
            $errors[] = __('Failed to save settings.');
        }
        if ($saveDeletionEvent !== null && $errors === []) sidebar_lifecycle_notify_committed($pdo, $saveDeletionEvent);
    }

    if (!$errors) {
        // Refresh after mutation
        if (function_exists('sidebar_zone_invalidate_cache')) sidebar_zone_invalidate_cache();
        $zones = function_exists('sidebar_zone_get_all') ? sidebar_zone_get_all($pdo) : [];
        $currentItems = $currentZone ? sidebar_zone_get_items($pdo, $selectedZoneId) : [];

        $msg = match ($action) {
            'add'    => __('Widget added successfully.'),
            'delete' => __('Widget deleted successfully.'),
            default  => __('Widget settings saved successfully.'),
        };
        if (function_exists('adiwira_redirect_with_flash')) {
            $url = $self_url . '&zone_id=' . $selectedZoneId . ($translationLocale !== '' ? '&ct_locale=' . rawurlencode($translationLocale) : '');
            adiwira_redirect_with_flash($url, 'success', $msg);
        }
        $success_msg = $msg;
    }
}

$show_inline_success = ($success_msg !== '' && !function_exists('adiwira_bootstrap_toasts_script'));
$show_inline_errors  = (!empty($errors) && !function_exists('adiwira_bootstrap_toasts_script'));
$zone_edit_id = (int)($_GET['edit_zone'] ?? 0);
$zone_to_edit = $zone_edit_id > 0 ? sidebar_zone_get_by_id($pdo, $zone_edit_id) : null;
$zone_to_delete = (int)($_GET['delete_zone'] ?? 0);
?>
<div class="panel" style="max-width:900px;margin:20px auto;">

  <div style="margin-bottom:20px;">
    <h2 class="page-heading page-heading--compact"><?=_e('Sidebar Zones')?></h2>
    <div class="muted" style="font-size:13px;"><?=_e('Create and manage sidebar zones. The primary zone is only the default when a theme renders a sidebar without naming a zone.')?></div>
  </div>

  <?php if (!empty($translationLocales)): ?>
  <div style="margin-bottom:16px;display:flex;align-items:center;gap:8px;">
    <label for="ct-sidebar-locale" style="font-weight:600;font-size:13px;"><?=_e('Edit translation')?></label>
    <select id="ct-sidebar-locale" class="pht-select">
      <option value="<?= h($self_url . '&zone_id=' . $selectedZoneId) ?>"><?=_e('Source language')?></option>
      <?php foreach ($translationLocales as $locale): ?>
      <option value="<?= h($self_url . '&zone_id=' . $selectedZoneId . '&ct_locale=' . rawurlencode($locale)) ?>" <?= $translationLocale === $locale ? 'selected' : '' ?>><?= h(strtoupper($locale)) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($translationLocale !== ''): ?><span class="pht-muted" style="font-size:12px;"><?=_e('Only translated text is saved; widget behavior stays global.')?></span><?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($show_inline_success): ?>
    <div style="background:var(--adam-success);color:#fff;padding:10px 14px;border-radius:var(--adam-radius);margin-bottom:14px;font-size:14px;">&#10004; <?= h($success_msg) ?></div>
  <?php endif; ?>
  <?php if ($show_inline_errors): ?>
    <div style="background:var(--adam-danger);color:#fff;padding:10px 14px;border-radius:var(--adam-radius);margin-bottom:14px;font-size:14px;">
      <ul style="margin:0;padding-left:18px"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
    </div>
  <?php endif; ?>

  <!-- Zone Selector & Management -->
  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:var(--adam-card);border:1px solid var(--adam-border);border-radius:var(--adam-radius);padding:12px 16px;margin-bottom:16px;">
    <strong style="font-size:14px;white-space:nowrap;"><?=_e('Select Zone:')?></strong>
    <select id="zone-selector" style="flex:1;min-width:140px;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
      <?php foreach ($zones as $z): ?>
        <option value="<?= h($self_url . '&zone_id=' . $z['id']) ?>" <?= (int)$z['id'] === $selectedZoneId ? 'selected' : '' ?>>
          <?= h($z['name']) ?><?= !empty($z['is_primary']) ? ' ★' : '' ?>
        </option>
      <?php endforeach; ?>
    </select>

    <button type="button" class="adam-button" style="padding:6px 14px;white-space:nowrap;" onclick="showCreateZone()"><?=_e('+ New Zone')?></button>

    <?php if ($currentZone): ?>
      <a href="<?= h($self_url . '&zone_id=' . $selectedZoneId . '&edit_zone=' . $selectedZoneId) ?>" class="adam-cancle" style="padding:6px 12px;font-size:13px;text-decoration:none;">&#9998; Edit</a>
      <?php if (empty($currentZone['is_primary'])): ?>
        <form method="post" action="<?= h($base) ?>/?page=admin/sidebar/save" style="display:inline;" id="sidebar-primary-form">
          <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="set_primary">
          <input type="hidden" name="zone_id" value="<?= $selectedZoneId ?>">
          <button type="submit" class="adam-cancle" style="padding:6px 12px;font-size:13px;cursor:pointer;"><?=_e('Make Primary')?></button>
        </form>
      <?php endif; ?>
      <a href="<?= h($self_url . '&zone_id=' . $selectedZoneId . '&delete_zone=' . $selectedZoneId) ?>" class="adam-cancle" style="padding:6px 12px;font-size:13px;text-decoration:none;color:var(--adam-danger);" onclick="return confirm('<?=__('Delete zone')?> &quot;<?= h($currentZone['name']) ?>&quot; <?=__('and all its widgets?')?>')">&#x2715; <?=_e('Delete')?></a>
    <?php endif; ?>
  </div>

  <!-- Create Zone Modal (inline toggle) -->
  <div id="create-zone-box" style="display:none;background:var(--adam-card);border:1px solid var(--adam-border-2);border-radius:var(--adam-radius);padding:16px;margin-bottom:16px;">
    <form method="post" action="<?= h($base) ?>/?page=admin/sidebar/save" id="sidebar-create-zone-form" data-unsaved-guard>
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="create">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;max-width:500px;">
        <div>
          <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Zone Name')?></label>
          <input type="text" name="name" required placeholder="<?=_e('e.g. Main Sidebar')?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        </div>
        <div>
          <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Slug')?></label>
          <input type="text" name="slug" required placeholder="main" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        </div>
        <div style="grid-column:1/-1;">
          <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Description (optional)')?></label>
          <input type="text" name="description" placeholder="<?=_e('Main website sidebar')?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        </div>
      </div>
      <div style="margin-top:10px;display:flex;gap:8px;">
        <button type="submit" class="adam-button" style="padding:6px 16px;"><?=_e('Create Zone')?></button>
        <button type="button" class="adam-cancle" style="padding:6px 16px;" id="sidebar-create-zone-cancel"><?=_e('Cancel')?></button>
      </div>
    </form>
  </div>

  <!-- Edit Zone Modal (inline toggle) -->
  <?php if ($zone_to_edit): ?>
  <div id="edit-zone-box" style="background:var(--adam-card);border:1px solid var(--adam-border-2);border-radius:var(--adam-radius);padding:16px;margin-bottom:16px;">
    <form method="post" action="<?= h($base) ?>/?page=admin/sidebar/save" id="sidebar-edit-zone-form" data-unsaved-guard>
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="rename">
      <input type="hidden" name="zone_id" value="<?= $selectedZoneId ?>">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;max-width:500px;">
        <div>
          <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Zone Name')?></label>
          <input type="text" name="name" required value="<?= h($zone_to_edit['name']) ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        </div>
        <div>
          <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Slug')?></label>
          <input type="text" name="slug" required value="<?= h($zone_to_edit['slug']) ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        </div>
        <div style="grid-column:1/-1;">
          <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Description')?></label>
          <input type="text" name="description" value="<?= h($zone_to_edit['description'] ?? '') ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        </div>
      </div>
      <div style="margin-top:10px;display:flex;gap:8px;">
        <button type="submit" class="adam-button" style="padding:6px 16px;"><?=_e('Save')?></button>
        <a href="<?= h($self_url . '&zone_id=' . $selectedZoneId) ?>" class="adam-cancle" style="padding:6px 16px;text-decoration:none;"><?=_e('Cancel')?></a>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <!-- Delete Zone form -->
  <?php if ($zone_to_delete > 0 && $zone_to_delete === $selectedZoneId): ?>
  <form method="post" action="<?= h($base) ?>/?page=admin/sidebar/delete" style="display:none;" id="delete-zone-form">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="zone_id" value="<?= $selectedZoneId ?>">
  </form>
  <script>document.getElementById('delete-zone-form').submit();</script>
  <?php endif; ?>

  <?php if ($currentZone): ?>
  <!-- Add Widget Form -->
  <div style="background:var(--adam-card);border:1px solid var(--adam-border);border-radius:var(--adam-radius);padding:16px;margin-bottom:16px;">
    <form method="post" id="sidebar-add-widget-form" data-unsaved-guard style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="_action" value="add">
      <strong style="font-size:14px;white-space:nowrap;"><?=_e('+ Add Widget')?></strong>
      <select name="new_type" id="sw-add-type" onchange="swTogglePresetField()" style="padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        <option value=""><?=_e('- Select type -')?></option>
        <?php foreach ($addableWidgetTypes as $wt => $wi): ?>
          <option value="<?= h($wt) ?>"><?= h($wi['label']) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="text" name="new_title" placeholder="<?=_e('Widget title (optional)')?>" style="flex:1;min-width:160px;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
      <span id="sw-preset-field" style="display:none;">
        <?php if (!empty($presets)): ?>
        <select name="new_preset_slug" style="padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;min-width:180px;">
          <option value=""><?=_e('- Select preset -')?></option>
          <?php foreach ($presets as $p): ?>
            <option value="<?= h($p['slug']) ?>"><?= h($presetOptionLabel($p)) ?></option>
          <?php endforeach; ?>
        </select>
        <?php else: ?>
        <input type="text" name="new_preset_slug" placeholder="<?=_e('Preset slug (manual)')?>" style="width:180px;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
        <?php endif; ?>
      </span>
      <button type="submit" class="adam-button" style="padding:6px 16px;white-space:nowrap;"><?=_e('Add')?></button>
    </form>
  </div>
  <script>
  function swTogglePresetField() {
    var t = document.getElementById('sw-add-type');
    var w = document.getElementById('sw-preset-field');
    if (t && w) w.style.display = t.value === 'shortcode_preset' ? 'inline' : 'none';
  }
  document.addEventListener('DOMContentLoaded', swTogglePresetField);
  </script>

  <!-- Widget Items List -->
  <form method="post" id="sidebar-widgets-form" data-unsaved-guard data-unsaved-floating-save>
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="_action" value="save">
    <input type="hidden" name="_widget_order" id="widget-order" value="<?= h(implode(',', array_map(fn($it) => $it['id'] ?? '', $currentItems))) ?>">

    <div id="sidebar-widgets-list">
      <?php if (empty($currentItems)): ?>
        <div style="background:var(--adam-card);border:1px solid var(--adam-border);border-radius:var(--adam-radius);padding:24px;text-align:center;color:var(--adam-muted);font-size:14px;">
          <?=__('No widgets yet in zone')?> <strong><?= h($currentZone['name']) ?></strong>. <?=__('Add new widget above.')?>
        </div>
      <?php else: ?>
        <?php foreach ($currentItems as $it):
          $itemId = (int)$it['id'];
          $type = (string)$it['type'];
          $active = !empty($it['active']);
           $config = is_array($it['config']) ? $it['config'] : [];
           $itemTranslation = $canTranslateSidebar && $translationLocale !== '' && function_exists('ct_sidebar_item_translation') ? ct_sidebar_item_translation($pdo, $itemId, $translationLocale) : null;
           $translationConfig = is_array($itemTranslation['config'] ?? null) ? $itemTranslation['config'] : [];
           $typeInfo = $widget_types[$type] ?? ['label' => ucfirst($type), 'desc' => ''];
           $extensionConfigFields = $sidebarWidgetConfigFields[$type] ?? [];
           $canConfigureItem = $canManageRawHtml || in_array($type, $delegatedConfigurableTypes, true);
          $isOpen = (string)($_GET['edit'] ?? '') === (string)$itemId;
        ?>
            <div class="sw-item" data-id="<?= $itemId ?>" style="background:var(--adam-card);border:1px solid var(--adam-border);border-radius:var(--adam-radius);margin-bottom:10px;<?= $active ? '' : 'opacity:.55;' ?>">
              <input type="hidden" name="widget[<?= $itemId ?>][type]" value="<?= h($type) ?>">

              <!-- Header bar -->
            <div class="sw-header" style="display:flex;align-items:center;gap:8px;padding:10px 14px;user-select:none;">
              <button type="button" class="sw-header-main" aria-expanded="<?= $isOpen ? 'true' : 'false' ?>" aria-controls="sw-body-<?= $itemId ?>" onclick="toggleWidget(this)">
                <span class="sw-drag" style="cursor:grab;color:var(--adam-muted);font-size:18px;line-height:1;" title="<?=_e('Drag to reorder')?>">&#x283F;</span>
                <span class="sw-badge" style="background:var(--adam-primary-soft,var(--adam-surface-3));color:var(--adam-primary,var(--adam-text));padding:2px 8px;border-radius:5px;font-size:11px;font-weight:700;white-space:nowrap;"><?= h($typeInfo['label']) ?></span>
                <span class="sw-title" style="font-weight:600;font-size:14px;color:var(--adam-text);"><?= h($it['title'] ?: $typeInfo['label']) ?></span>
              </button>
              <div class="sw-header-actions">
                <input type="hidden" name="widget[<?= $itemId ?>][active]" value="0">
                <label class="sw-active-control">
                   <input type="checkbox" name="widget[<?= $itemId ?>][active]" value="1" <?= $active ? 'checked' : '' ?> <?= $canConfigureItem ? '' : 'disabled' ?> style="width:16px;height:16px;accent-color:var(--adam-primary);cursor:pointer;" onchange="this.closest('.sw-item').style.opacity=this.checked?'':'0.55'">
                  <?=_e('Active')?>
                </label>
                <div class="sw-order-actions">
                  <button type="button" class="sw-up" onclick="moveWidget(this,-1)" title="<?=_e('Move up')?>" aria-label="<?=_e('Move up')?>">&#x25B2;</button>
                  <button type="button" class="sw-down" onclick="moveWidget(this,1)" title="<?=_e('Move down')?>" aria-label="<?=_e('Move down')?>">&#x25BC;</button>
                </div>
                <button type="button" class="sw-delete" onclick="deleteWidget(this, <?= $itemId ?>)" title="<?=_e('Delete widget')?>" aria-label="<?=_e('Delete widget')?>">&#x2715;</button>
              </div>
            </div>

            <!-- Edit fields (collapsible) -->
            <div class="sw-body" id="sw-body-<?= $itemId ?>" style="border-top:1px solid var(--adam-border);padding:14px;display:<?= $isOpen ? 'block' : 'none' ?>;">
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;max-width:600px;">
                <!-- Common: title -->
                 <div style="grid-column:1/-1;">
                  <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Widget Title')?></label>
                  <input type="text" name="widget[<?= $itemId ?>][config][title]" value="<?= h($config['title'] ?? $it['title'] ?? '') ?>" placeholder="<?= h($typeInfo['label']) ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                 </div>

                 <?php if ($translationLocale !== ''): ?>
                 <div style="grid-column:1/-1;border-top:1px solid var(--adam-border);padding-top:10px;">
                   <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?= h(strtoupper($translationLocale)) ?> <?=_e('Widget Title')?></label>
                   <input type="text" name="widget[<?= $itemId ?>][translation][title]" value="<?= h($itemTranslation['title'] ?? '') ?>" placeholder="<?= h($config['title'] ?? $it['title'] ?? '') ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                 </div>
                 <?php endif; ?>

                 <?php if ($type === 'search'): ?>
                  <div style="grid-column:1/-1;">
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;">Placeholder</label>
                    <input type="text" name="widget[<?= $itemId ?>][config][placeholder]" value="<?= h($config['placeholder'] ?? __('Search articles...')) ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                   </div>
                   <?php if ($translationLocale !== ''): ?>
                   <div style="grid-column:1/-1;">
                     <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?= h(strtoupper($translationLocale)) ?> <?=_e('Placeholder')?></label>
                     <input type="text" name="widget[<?= $itemId ?>][translation][config][placeholder]" value="<?= h($translationConfig['placeholder'] ?? '') ?>" placeholder="<?= h($config['placeholder'] ?? '') ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                   </div>
                   <div style="grid-column:1/-1;">
                     <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?= h(strtoupper($translationLocale)) ?> <?=_e('Button text')?></label>
                     <input type="text" name="widget[<?= $itemId ?>][translation][config][button]" value="<?= h($translationConfig['button'] ?? '') ?>" placeholder="<?= h($config['button'] ?? '') ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                   </div>
                   <?php endif; ?>

                <?php elseif ($type === 'last_posts'): ?>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Amount')?></label>
                    <input type="number" name="widget[<?= $itemId ?>][config][limit]" value="<?= (int)($config['limit'] ?? 5) ?>" min="1" max="50" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                  </div>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Type')?></label>
                    <select name="widget[<?= $itemId ?>][config][type]" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                      <option value="article" <?= ($config['type'] ?? 'article') === 'article' ? 'selected' : '' ?>><?=_e('Articles')?></option>
                      <option value="page" <?= ($config['type'] ?? '') === 'page' ? 'selected' : '' ?>><?=_e('Pages')?></option>
                    </select>
                  </div>

                <?php elseif ($type === 'editor_pick'): ?>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Amount')?></label>
                    <input type="number" name="widget[<?= $itemId ?>][config][limit]" value="<?= (int)($config['limit'] ?? 3) ?>" min="1" max="20" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                  </div>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Layout')?></label>
                    <select name="widget[<?= $itemId ?>][config][layout]" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                      <?php foreach (['cards' => 'Cards', 'list' => 'List', 'card2' => 'Card 2', 'sliderpage' => 'Slider'] as $lv => $ll): ?>
                        <option value="<?= h($lv) ?>" <?= ($config['layout'] ?? 'cards') === $lv ? 'selected' : '' ?>><?= h($ll) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Type')?></label>
                    <select name="widget[<?= $itemId ?>][config][type]" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                      <option value="article" <?= ($config['type'] ?? 'article') === 'article' ? 'selected' : '' ?>><?=_e('Articles')?></option>
                      <option value="page" <?= ($config['type'] ?? '') === 'page' ? 'selected' : '' ?>><?=_e('Pages')?></option>
                    </select>
                  </div>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Category (optional)')?></label>
                    <select name="widget[<?= $itemId ?>][config][category]" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                      <option value=""><?=_e('- All -')?></option>
                      <?php foreach ($cats as $c): ?>
                        <option value="<?= h($c['slug']) ?>" <?= ($config['category'] ?? '') === $c['slug'] ? 'selected' : '' ?>><?= h($c['name']) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div style="grid-column:1/-1;">
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px;">
                      <input type="hidden" name="widget[<?= $itemId ?>][config][random]" value="0">
                      <input type="checkbox" name="widget[<?= $itemId ?>][config][random]" value="1" <?= !empty($config['random']) ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:var(--adam-primary);cursor:pointer;">
                      <?=_e('Random')?>
                    </label>
                  </div>

                 <?php elseif ($type === 'html'): ?>
                  <div style="grid-column:1/-1;">
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('HTML Content')?></label>
                    <textarea name="widget[<?= $itemId ?>][config][html]" rows="6" <?= $canManageRawHtml ? '' : 'readonly' ?> style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;font-family:monospace;resize:vertical;"><?= h($config['html'] ?? '') ?></textarea>
                   </div>
                   <?php if ($translationLocale !== ''): ?>
                   <div style="grid-column:1/-1;">
                     <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?= h(strtoupper($translationLocale)) ?> <?=_e('HTML Content')?></label>
                      <textarea name="widget[<?= $itemId ?>][translation][config][html]" rows="6" <?= $canManageRawHtml ? '' : 'readonly' ?> placeholder="<?= h($config['html'] ?? '') ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;font-family:monospace;resize:vertical;"><?= h($translationConfig['html'] ?? '') ?></textarea>
                   </div>
                   <?php endif; ?>

                 <?php elseif ($type === 'categories'): ?>
                  <div>
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Amount')?></label>
                    <input type="number" name="widget[<?= $itemId ?>][config][limit]" value="<?= (int)($config['limit'] ?? 30) ?>" min="1" max="200" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                  </div>
                  <div style="grid-column:1/-1;">
                    <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px;">
                      <input type="hidden" name="widget[<?= $itemId ?>][config][only_parents]" value="0">
                      <input type="checkbox" name="widget[<?= $itemId ?>][config][only_parents]" value="1" <?= !empty($config['only_parents']) ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:var(--adam-primary);cursor:pointer;">
                      <?=_e('Only parent categories')?>
                    </label>
                   </div>

                 <?php elseif ($type === 'tz_social'): ?>
                   <?php
                   $socialNetworks = function_exists('theme_zone_social_networks') ? theme_zone_social_networks() : [];
                   $enabledNetworks = (array)($config['enabled'] ?? []);
                   $socialLinks = is_array($config['links'] ?? null) ? $config['links'] : [];
                   ?>
                   <div style="grid-column:1/-1;">
                     <p style="margin:0 0 10px;color:var(--adam-muted);font-size:12px;"><?=_e('Select the social networks to show. Links left empty are hidden.')?></p>
                     <div style="display:grid;gap:10px;">
                       <?php foreach ($socialNetworks as $network => $networkDefinition):
                         $networkLabel = (string)($networkDefinition['label'] ?? $network);
                         $urlId = 'sidebar-social-' . $itemId . '-' . $network;
                       ?>
                         <div style="display:grid;grid-template-columns:minmax(120px,150px) minmax(0,1fr);gap:10px;align-items:end;">
                           <label style="display:flex;align-items:center;gap:7px;min-height:34px;cursor:pointer;font-size:13px;">
                             <input type="checkbox" class="adam-choice" name="widget[<?= $itemId ?>][config][enabled][]" value="<?= h($network) ?>" <?= in_array($network, $enabledNetworks, true) ? 'checked' : '' ?>>
                             <?= h($networkLabel) ?>
                           </label>
                           <div>
                             <label for="<?= h($urlId) ?>" style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?= h(sprintf(__('%s URL'), $networkLabel)) ?></label>
                             <input id="<?= h($urlId) ?>" type="url" inputmode="url" maxlength="2048" autocomplete="url" name="widget[<?= $itemId ?>][config][links][<?= h($network) ?>]" value="<?= h((string)($socialLinks[$network] ?? '')) ?>" placeholder="https://" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                           </div>
                         </div>
                       <?php endforeach; ?>
                     </div>
                   </div>

                 <?php elseif ($type === 'shortcode_preset'): ?>
                  <div style="grid-column:1/-1;">
                    <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?=_e('Select Preset')?></label>
                    <select name="widget[<?= $itemId ?>][config][preset_slug]" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                      <option value=""><?=_e('- Select -')?></option>
                      <?php foreach ($presets as $p): ?>
                        <option value="<?= h($p['slug']) ?>" <?= ($config['preset_slug'] ?? '') === $p['slug'] ? 'selected' : '' ?>><?= h($presetOptionLabel($p)) ?></option>
                      <?php endforeach; ?>
                    </select>
                    <?php if (empty($presets)): ?>
                      <div style="margin-top:6px;font-size:12px;color:var(--adam-muted);"><?=__('No preset yet.')?> <a href="<?= h($base . '/?page=admin/shortcodes/edit') ?>"><?=__('Create preset')?></a> <?=__('first.')?></div>
                    <?php endif; ?>
                   </div>

                 <?php elseif ($extensionConfigFields !== []): ?>
                   <?php foreach ($extensionConfigFields as $fieldKey => $field):
                     $defaultConfig = is_array($typeInfo['default_config'] ?? null) ? $typeInfo['default_config'] : [];
                     $fieldValue = $config[$fieldKey] ?? $defaultConfig[$fieldKey] ?? '';
                   ?>
                     <div>
                       <label style="display:block;font-size:12px;font-weight:600;color:var(--adam-muted);margin-bottom:3px;"><?= h($field['label']) ?></label>
                       <?php if ($field['control'] === 'number'): ?>
                         <input type="number" name="widget[<?= $itemId ?>][config][<?= h($fieldKey) ?>]" value="<?= (int)$fieldValue ?>" min="<?= (int)$field['min'] ?>" max="<?= (int)$field['max'] ?>" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                       <?php else: ?>
                         <select name="widget[<?= $itemId ?>][config][<?= h($fieldKey) ?>]" style="width:100%;padding:6px 10px;border:1px solid var(--adam-border-2);border-radius:6px;background:var(--adam-bg);color:var(--adam-text);font-size:13px;">
                           <?php foreach ($field['options'] as $optionValue => $optionLabel): ?>
                             <option value="<?= h((string)$optionValue) ?>" <?= (string)$fieldValue === (string)$optionValue ? 'selected' : '' ?>><?= h($optionLabel) ?></option>
                           <?php endforeach; ?>
                         </select>
                       <?php endif; ?>
                     </div>
                   <?php endforeach; ?>

                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="settings-floating-actions">
      <span class="settings-floating-save-tip" data-unsaved-clean-title="<?= e(__('No changes to save')) ?>"><button type="submit" class="adam-button settings-floating-save"><?=_e('Save All Widgets')?></button></span>
      <a class="adam-cancle settings-floating-back" href="<?= h($base . '/?page=admin/settings/index') ?>"><?= svg_ico('arrow-left') ?> <?=_e('Back to Settings')?></a>
    </div>
  </form>
  <?php else: ?>
    <div style="background:var(--adam-card);border:1px solid var(--adam-border);border-radius:var(--adam-radius);padding:24px;text-align:center;color:var(--adam-muted);font-size:14px;">
      <?=__('No sidebar zones yet.')?> <?=__('Click')?> <strong>+ <?=_e('New Zone')?></strong> <?=__('to create the first zone.')?>
    </div>
  <?php endif; ?>

  <!-- Delete form (hidden, submitted by JS) -->
  <form id="sw-delete-form" method="post" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="_action" value="delete">
    <input type="hidden" name="delete_id" id="sw-delete-id">
  </form>

  <div style="background:var(--adam-surface-3);border-radius:var(--adam-radius);padding:14px 16px;font-size:12px;color:var(--adam-muted);line-height:1.7;margin-top:20px;">
    <strong style="font-size:13px;"><?= svg_ico('book-open', '', ['style' => 'width:14px;height:14px;vertical-align:middle']) ?> <?=_e('How to Use Sidebar Zones')?></strong>
    <ol style="margin:6px 0 0;padding-left:20px;">
      <li><strong><?=_e('Create Zone')?></strong> — <?=_e('click')?> <strong>+ <?=_e('New Zone')?></strong> <?=_e('to create a new sidebar zone (e.g. Main, Alt, Footer).')?></li>
      <li><strong><?=_e('Select Primary')?></strong> — <?=_e('the primary zone is used when a theme renders a sidebar without naming a zone. Use the')?> <strong><?=_e('Make Primary')?></strong> <?=_e('button to change it.')?></li>
      <li><strong><?=_e('Add Widget')?></strong> — <?=_e('select a zone, then choose a type from the dropdown, click')?> <strong><?=_e('Add')?></strong>.</li>
      <li><?=_e('A Published Preset widget renders the Preset query through its saved Collection Layout; the layout itself is not a separate widget.')?></li>
      <li><?=_e('The active theme must render the selected sidebar zone. A saved widget remains invisible when the theme has no sidebar output.')?></li>
      <li><strong><?=_e('Configure')?></strong> — <?=_e('click the widget title to expand the edit form.')?></li>
      <li><strong><?=_e('Reorder')?></strong> — <?=_e('use the ▲ (up) / ▼ (down) buttons to change widget position.')?></li>
      <li><strong><?=_e('Active/Inactive')?></strong> — <?=_e('check the')?> <strong><?=_e('Active')?></strong> <?=_e('checkbox to show or hide a widget.')?></li>
      <li><?=_e('Click')?> <strong><?=_e('Save All Widgets')?></strong> <?=_e('to save configuration changes and order.')?></li>
      <li><?=_e('Saved changes appear only in frontend templates that render this sidebar zone.')?></li>
    </ol>
  </div>
</div>

<script>
function toggleWidget(header) {
  var item = header.closest('.sw-item');
  var body = item ? item.querySelector('.sw-body') : null;
  if (!body) return;
  var expanded = body.style.display === 'none';
  body.style.display = expanded ? 'block' : 'none';
  header.setAttribute('aria-expanded', expanded ? 'true' : 'false');
}

function moveWidget(btn, dir) {
  var item = btn.closest('.sw-item');
  if (!item) return;
  var list = document.getElementById('sidebar-widgets-list');
  var items = list.querySelectorAll('.sw-item');
  var idx = Array.prototype.indexOf.call(items, item);
  var target = idx + dir;
  if (target < 0 || target >= items.length) return;
  if (dir < 0) {
    list.insertBefore(item, items[target]);
  } else {
    list.insertBefore(item, items[target].nextSibling);
  }
  updateOrder();
}

function deleteWidget(btn, id) {
  if (!confirm('<?=__('Delete this widget?')?>')) return;
  var deleteForm = document.getElementById('sw-delete-form');
  var guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
  function submitDelete() {
    document.getElementById('sw-delete-id').value = id;
    if (guard && typeof guard.allowNavigation === 'function') guard.allowNavigation();
    deleteForm.submit();
  }
  if (!guard || typeof guard.confirmDiscardForm !== 'function') {
    submitDelete();
    return;
  }
  guard.confirmDiscardForm().then(function(confirmed) {
    if (confirmed) submitDelete();
  });
}

function updateOrder() {
  var items = document.querySelectorAll('#sidebar-widgets-list .sw-item');
  var ids = [];
  items.forEach(function(el) {
    var id = el.getAttribute('data-id');
    if (id) ids.push(id);
  });
  document.getElementById('widget-order').value = ids.join(',');
}

function showCreateZone() {
  var box = document.getElementById('create-zone-box');
  if (box.style.display === 'none') {
    box.style.display = 'block';
    return;
  }
  closeCreateZone();
}

function closeCreateZone() {
  var box = document.getElementById('create-zone-box');
  var form = document.getElementById('sidebar-create-zone-form');
  var guard = window.ADIWIRA && window.ADIWIRA.unsavedGuard;
  function close() {
    if (form) form.reset();
    if (guard && typeof guard.markSaved === 'function') guard.markSaved(null, null, form);
    box.style.display = 'none';
  }
  if (!guard || typeof guard.confirmDiscardForm !== 'function') {
    close();
    return;
  }
  guard.confirmDiscardForm(form).then(function(confirmed) {
    if (confirmed) close();
  });
}

document.addEventListener('DOMContentLoaded', function() {
  var observer = new MutationObserver(function() { updateOrder(); });
  var list = document.getElementById('sidebar-widgets-list');
  if (list) observer.observe(list, { childList: true, subtree: false });

  var guardedForms = [
    document.getElementById('sidebar-create-zone-form'),
    document.getElementById('sidebar-edit-zone-form'),
    document.getElementById('sidebar-add-widget-form'),
    document.getElementById('sidebar-widgets-form')
  ].filter(Boolean);

  function guardApi() {
    return window.ADIWIRA && window.ADIWIRA.unsavedGuard;
  }

  function firstDirtyForm(excluded) {
    var guard = guardApi();
    if (!guard || typeof guard.isDirty !== 'function') return null;
    return guardedForms.find(function(form) {
      return form !== excluded && guard.isDirty(form);
    }) || null;
  }

  function submitActionForm(form, ownDraft) {
    if (!form) return;
    form.addEventListener('submit', function(event) {
      event.preventDefault();
      var guard = guardApi();
      var dirtyForm = firstDirtyForm(ownDraft);
      function submit() {
        if (guard && typeof guard.allowNavigation === 'function') guard.allowNavigation();
        form.submit();
      }
      if (!dirtyForm || !guard || typeof guard.confirmDiscardForm !== 'function') {
        submit();
        return;
      }
      guard.confirmDiscardForm(dirtyForm).then(function(confirmed) {
        if (confirmed) submit();
      });
    });
  }

  guardedForms.forEach(function(form) { submitActionForm(form, form); });
  submitActionForm(document.getElementById('sidebar-primary-form'), null);

  function bindNavigationSelect(select) {
    if (!select) return;
    var originalValue = select.value;
    select.addEventListener('change', function() {
      var target = select.value;
      var guard = guardApi();
      if (!guard || typeof guard.confirmDiscardForm !== 'function') {
        window.location.assign(target);
        return;
      }
      guard.confirmDiscardForm().then(function(confirmed) {
        if (!confirmed) {
          select.value = originalValue;
          return;
        }
        if (typeof guard.allowNavigation === 'function') guard.allowNavigation();
        window.location.assign(target);
      });
    });
  }

  bindNavigationSelect(document.getElementById('zone-selector'));
  bindNavigationSelect(document.getElementById('ct-sidebar-locale'));

  var createCancel = document.getElementById('sidebar-create-zone-cancel');
  if (createCancel) createCancel.addEventListener('click', closeCreateZone);
});
</script>

<style>
.sw-item { transition: opacity .2s ease; }
.sw-header { border-radius: var(--adam-radius, 8px); }
.sw-header-main {
  display:flex;
  align-items:center;
  gap:8px;
  flex:1;
  min-width:0;
  padding:0;
  border:0;
  background:none;
  color:inherit;
  font:inherit;
  text-align:left;
  cursor:pointer;
}
.sw-header-main:focus-visible {
  outline:2px solid var(--adam-primary);
  outline-offset:4px;
  border-radius:4px;
}
.sw-title { min-width:0;overflow-wrap:anywhere; }
.sw-header-actions,.sw-order-actions { display:flex;align-items:center;gap:4px; }
.sw-header-actions { flex:none;gap:8px; }
.sw-active-control { display:flex;align-items:center;gap:4px;cursor:pointer;font-size:12px;white-space:nowrap; }
.sw-up,.sw-down {
  min-width:28px;
  min-height:28px;
  padding:2px 6px;
  border:1px solid var(--adam-border-2);
  border-radius:4px;
  background:none;
  color:var(--adam-muted);
  font-size:13px;
  cursor:pointer;
}
.sw-delete {
  min-width:28px;
  min-height:28px;
  padding:2px 4px;
  border:0;
  background:none;
  color:var(--adam-danger);
  font-size:18px;
  line-height:1;
  cursor:pointer;
}
.sw-drag { touch-action: none; }
.sw-delete:hover { transform: scale(1.2); }
.sw-up:hover, .sw-down:hover { background: var(--adam-surface-2, #eee) !important; }
@media (max-width:600px) {
  .sw-header { flex-direction:column;align-items:stretch !important;padding:12px !important; }
  .sw-header-main { width:100%; }
  .sw-badge { max-width:52%;white-space:normal !important;line-height:1.25;overflow-wrap:anywhere; }
  .sw-title { flex:1; }
  .sw-header-actions {
    width:100%;
    padding-top:8px;
    border-top:1px solid var(--adam-border);
    justify-content:flex-end;
  }
  .sw-active-control { min-height:44px;margin-right:auto; }
  .sw-up,.sw-down,.sw-delete { width:44px;height:44px;padding:0; }
}
</style>
