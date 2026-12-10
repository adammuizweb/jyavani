<?php
declare(strict_types=1);

// /adiwira/admin/menus/?
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid] = adiwira_require_permission($pdo, 'core.menus.manage', false);
$canTranslateMenus = function_exists('ct_user_can_integration')
    && ct_user_can_integration($pdo, 'core.menus.manage', $uid);

$page_toasts = function_exists('adiwira_collect_query_toasts')
    ? adiwira_collect_query_toasts()
    : [];

$base = ADMIN_BASE_PATH;
$csrf = csrf_token();

$allMenus = function_exists('menu_get_all') ? menu_get_all($pdo) : [];

$selectedMenuId = (int)($_GET['menu_id'] ?? 0);
$selectedMenu = null;
$menuTree = [];
$menuItems = [];

if ($selectedMenuId > 0) {
    foreach ($allMenus as $m) {
        if ((int)$m['id'] === $selectedMenuId) {
            $selectedMenu = $m;
            break;
        }
    }
}

if (!$selectedMenu && !empty($allMenus)) {
    $selectedMenu = $allMenus[0];
    $selectedMenuId = (int)$selectedMenu['id'];
}

if ($selectedMenu && function_exists('menu_build_tree')) {
    $menuTree = menu_build_tree($pdo, $selectedMenuId);
    $menuItems = menu_get_items($pdo, $selectedMenuId);
}
$menuTranslations = $canTranslateMenus && $selectedMenu && function_exists('ct_menu_item_translations_for_menu')
    ? ct_menu_item_translations_for_menu($pdo, $selectedMenuId)
    : [];
$translationLocales = $canTranslateMenus && function_exists('ct_enabled_locales') ? ct_enabled_locales($pdo) : [];

// Fetch available items for adding to menu
$articles = [];
$pages = [];
$themePages = [];
$categories = [];

try {
    $st = $pdo->query("SELECT id, title, slug FROM posts WHERE type='article' AND status='published' AND is_deleted=0 ORDER BY title ASC LIMIT 200");
    $articles = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $pdo->query("SELECT id, title, slug FROM posts WHERE type='page' AND status='published' AND is_deleted=0 ORDER BY title ASC LIMIT 200");
    $pages = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $pdo->query("SELECT p.id, p.title, p.slug, cr.path AS public_path FROM posts p INNER JOIN content_routes cr ON cr.post_id = p.id AND cr.locale = '' AND cr.canonical_slot = 1 WHERE p.type='theme' AND p.status='published' AND p.is_deleted=0 ORDER BY p.title ASC LIMIT 200");
    $themePages = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

try {
    $st = $pdo->query("SELECT id, name, slug FROM categories WHERE is_deleted=0 ORDER BY name ASC LIMIT 200");
    $categories = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {}

if (!function_exists('render_menu_items_admin')) {
    function render_menu_items_admin(array $items, int $depth, array $translations = []): string {
        if (empty($items)) return '';
        $actionLabels = [
            'show' => h(__('Show')),
            'hide' => h(__('Hide')),
            'indent' => h(__('Make sub-menu')),
            'outdent' => h(__('Raise level')),
            'edit' => h(__('Edit')),
            'delete' => h(__('Delete')),
        ];
        $actionIcons = [
            'handle' => svg_ico('grip-vertical'),
            'visible' => svg_ico('eye'),
            'hidden' => svg_ico('eye-off'),
            'indent' => svg_ico('chevron-right'),
            'outdent' => svg_ico('chevron-left'),
            'edit' => svg_ico('pen'),
            'delete' => svg_ico('trash-2'),
        ];
        $html = '<ul class="menu-sortable"' . ($depth > 0 ? ' style="margin-left:20px;"' : '') . '>';
        foreach ($items as $item) {
            $id = (int)$item['id'];
            $label = htmlspecialchars((string)($item['label'] ?? ''), ENT_QUOTES, 'UTF-8');
            $type = htmlspecialchars((string)($item['type'] ?? 'custom'), ENT_QUOTES, 'UTF-8');
            $url = htmlspecialchars((string)($item['url'] ?? ''), ENT_QUOTES, 'UTF-8');
            $targetId = (int)($item['target_id'] ?? 0);
            $targetBlank = !empty($item['target_blank']) ? '1' : '0';
            $hidden = !empty($item['hidden']) ? '1' : '0';
            $visibilityLabel = $hidden === '1' ? $actionLabels['show'] : $actionLabels['hide'];
            $hasChildren = !empty($item['children']);
            $localized = htmlspecialchars((string)json_encode($translations[$id] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
            $html .= '<li class="menu-item-admin' . ($hidden === '1' ? ' menu-item-hidden' : '') . '" data-id="' . $id . '" data-type="' . $type . '" data-label="' . $label . '" data-target="' . $targetId . '" data-url="' . $url . '" data-target-blank="' . $targetBlank . '" data-hidden="' . $hidden . '" data-translations="' . $localized . '">';
            $html .= '<div class="menu-item-bar">';
            $html .= '<span class="menu-item-handle">' . $actionIcons['handle'] . '</span>';
            $html .= '<span class="menu-item-label">' . $label . '</span>';
            $html .= '<span class="menu-item-type">' . $type . '</span>';
            $html .= '<span class="menu-item-actions">';
            $html .= '<button type="button" class="menu-item-hide menu-item-action adam-ubah" title="' . $visibilityLabel . '" aria-label="' . $visibilityLabel . '">' . ($hidden === '1' ? $actionIcons['hidden'] : $actionIcons['visible']) . '</button>';
            $html .= '<button type="button" class="menu-item-indent menu-item-action adam-ubah" title="' . $actionLabels['indent'] . '" aria-label="' . $actionLabels['indent'] . '">' . $actionIcons['indent'] . '</button>';
            $html .= '<button type="button" class="menu-item-outdent menu-item-action adam-ubah" title="' . $actionLabels['outdent'] . '" aria-label="' . $actionLabels['outdent'] . '">' . $actionIcons['outdent'] . '</button>';
            $html .= '<button type="button" class="menu-item-edit menu-item-action adam-ubah" title="' . $actionLabels['edit'] . '" aria-label="' . $actionLabels['edit'] . '">' . $actionIcons['edit'] . '</button>';
            $html .= '<button type="button" class="menu-item-remove menu-item-action adam-hapus" title="' . $actionLabels['delete'] . '" aria-label="' . $actionLabels['delete'] . '">' . $actionIcons['delete'] . '</button>';
            $html .= '</span>';
            $html .= '</div>';
            if ($hasChildren) {
                $html .= render_menu_items_admin($item['children'], $depth + 1, $translations);
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
        return $html;
    }
}
?>
<section class="adam-card">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap;">
    <div>
      <h2 class="page-heading page-heading--compact"><?=_e('Menu Manager')?></h2>
      <div style="margin-top:6px;font-size:12px" class="pht-muted">
        <?=_e('Create and manage navigation menus like WordPress.')?>
      </div>
    </div>
  </div>

  <hr style="margin:16px 0;border:none;border-top:1px solid var(--adam-border-softer);">

  <div class="menus-grid" style="display:grid;grid-template-columns:minmax(0,1fr) minmax(320px,360px);gap:20px;">

    <!-- LEFT: Menu Structure -->
    <div class="menus-structure">
      <div class="menus-select-row" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px;">
        <label style="font-weight:600;"><?=_e('Select Menu:')?></label>
        <select id="menuSelect" class="pht-select" style="min-width:200px;">
          <option value=""><?=_e('-- Select Menu --')?></option>
          <?php foreach ($allMenus as $m): ?>
            <option value="<?= (int)$m['id'] ?>" <?= $selectedMenuId === (int)$m['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars((string)($m['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
              <?= !empty($m['is_default']) ? ' ' . __('(Default)') : '' ?>
            </option>
          <?php endforeach; ?>
          <option value="__create__">+ <?=_e('Create New Menu')?></option>
        </select>

        <?php if ($selectedMenu && empty($selectedMenu['is_default'])): ?>
          <form method="post" action="<?= htmlspecialchars($base . '/admin/menus/save.php', ENT_QUOTES, 'UTF-8') ?>" style="display:inline;" id="menu-default-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="set_default">
            <input type="hidden" name="menu_id" value="<?= (int)$selectedMenu['id'] ?>">
            <input type="hidden" name="return_to" value="<?= htmlspecialchars($base . '/?page=admin/menus/index&menu_id=' . $selectedMenuId, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="adam-button" style="padding:6px 12px;font-size:12px;"><?=_e('Set Default')?></button>
          </form>
        <?php endif; ?>
      </div>

      <?php if ($selectedMenu): ?>
        <div class="menus-current-row" style="margin-bottom:12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <span style="font-weight:600;"><?=_e('Menu:')?></span>
          <span id="menuNameDisplay"><?= htmlspecialchars((string)($selectedMenu['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
          <span style="color:var(--adam-muted);font-size:12px;">(slug: <?= htmlspecialchars((string)($selectedMenu['slug'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)</span>
          <button type="button" id="btnRenameMenu" class="adam-ubah" style="font-size:12px;"><?=_e('Rename')?></button>

          <?php if (count($allMenus) > 1): ?>
            <span style="margin-left:auto;">
              <form method="post" action="<?= htmlspecialchars($base . '/admin/menus/delete.php', ENT_QUOTES, 'UTF-8') ?>" style="display:inline;" id="menu-delete-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="menu_id" value="<?= (int)$selectedMenu['id'] ?>">
                <input type="hidden" name="return_to" value="<?= htmlspecialchars($base . '/?page=admin/menus/index', ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="adam-hapus" style="font-size:12px;"><?=_e('Delete Menu')?></button>
              </form>
            </span>
          <?php endif; ?>
        </div>

        <!-- Menu Items Tree -->
        <div id="menuItemsContainer" style="border:1px solid var(--adam-border-2);border-radius:12px;padding:12px;background:var(--adam-surface-4);min-height:100px;">
          <?php if (empty($menuTree)): ?>
            <div style="text-align:center;padding:24px;color:var(--adam-muted);font-size:13px;">
              <?=_e('No menu items yet. Add items from the right panel.')?>
            </div>
          <?php else: ?>
            <?= render_menu_items_admin($menuTree, 0, $menuTranslations) ?>
          <?php endif; ?>
        </div>

        <form id="menu-items-draft-form" data-unsaved-guard data-unsaved-floating-save data-unsaved-floating-save-target="#btnSaveItems" style="display:none;">
          <input type="hidden" name="menu_items_json" id="menuItemsDraftState" value="">
        </form>

        <div id="menuItemEditModal" class="menu-item-edit-modal" role="dialog" aria-modal="true" aria-labelledby="menuItemEditTitle" hidden>
        <form id="menuItemEditForm" class="menu-item-edit-dialog" data-unsaved-guard>
          <h4 id="menuItemEditTitle" style="margin:0 0 12px 0;"><?=_e('Edit Item')?></h4>
           <input type="hidden" id="editItemId" name="edit_item_id" value="">
           <div style="display:grid;gap:8px;">
             <?php if (!empty($translationLocales)): ?>
             <div>
               <label style="display:block;font-size:12px;margin-bottom:4px;"><?=_e('Language')?></label>
               <select id="editItemLocale" name="edit_item_locale" class="pht-select"><option value=""><?=_e('Source language')?></option><?php foreach ($translationLocales as $locale): ?><option value="<?= htmlspecialchars($locale, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(strtoupper($locale), ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
             </div>
             <?php endif; ?>
            <div>
              <label style="display:block;font-size:12px;margin-bottom:4px;"><?=_e('Label')?></label>
               <input id="editItemLabel" name="edit_item_label" class="pht-input" placeholder="<?=_e('Label menu')?>">
            </div>
            <div>
              <label id="editItemUrlLabel" for="editItemUrl" style="display:block;font-size:12px;margin-bottom:4px;"><?=_e('URL (custom link only)')?></label>
               <input id="editItemUrl" name="edit_item_url" class="pht-input" placeholder="<?=_e('https://...')?>">
               <div id="editItemUrlHelp" class="menu-managed-url-note" hidden>
                 <span aria-hidden="true"><?=svg_ico('lock')?></span>
                 <span><?=_e('This URL follows the selected content and cannot be changed here.')?></span>
               </div>
            </div>
            <div>
              <label style="display:block;font-size:12px;margin-bottom:4px;">
                 <input type="checkbox" class="adam-choice" id="editItemTargetBlank" name="edit_item_target_blank" value="1"> <?=_e('Open in new tab')?>
              </label>
            </div>
            <div style="display:flex;gap:8px;">
              <button type="button" id="saveItemEdit" class="adam-button" style="padding:6px 16px;"><?= _e('Save') ?></button>
              <button type="button" id="cancelItemEdit" class="adam-cancle" style="padding:6px 16px;"><?= _e('Cancel') ?></button>
            </div>
          </div>
        </form>
        </div>

        <div class="menus-save-row settings-floating-actions" style="display:flex;gap:8px;">
          <span class="settings-floating-save-tip" data-unsaved-clean-title="<?= e(__('No changes to save')) ?>"><button type="button" id="btnSaveItems" class="adam-button settings-floating-save"><?=_e('Save All Items')?></button></span>
          <a class="adam-cancle settings-floating-back" href="<?= htmlspecialchars($base . '/?page=admin/settings/index', ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('arrow-left') ?> <?=_e('Back to Settings')?></a>
          <span id="saveItemsStatus" style="font-size:12px;color:var(--adam-muted);align-self:center;"></span>
        </div>

      <?php else: ?>
        <div class="menus-empty-state" style="text-align:center;padding:40px;color:var(--adam-muted);">
          <?=_e('No menus yet. Choose + Create New Menu above to create one.')?>
        </div>
      <?php endif; ?>
    </div>

    <!-- RIGHT: Add Items + New Menu -->
    <div class="menus-tools">
      <!-- Create New Menu -->
      <div class="menu-create-card" style="border:1px solid var(--adam-border-2);border-radius:12px;padding:16px;margin-bottom:16px;background:var(--adam-surface-4);" hidden>
        <h4 style="margin:0 0 12px 0;"><?=_e('Create New Menu')?></h4>
        <form method="post" action="<?= htmlspecialchars($base . '/admin/menus/save.php', ENT_QUOTES, 'UTF-8') ?>" id="menu-create-form" data-unsaved-guard>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="action" value="create">
          <input type="hidden" name="return_to" value="<?= htmlspecialchars($base . '/?page=admin/menus/index', ENT_QUOTES, 'UTF-8') ?>">
          <div style="display:flex;gap:8px;flex-direction:column;">
            <input type="text" name="name" class="pht-input" placeholder="<?=_e('Menu name (e.g. Primary)')?>" required>
            <input type="text" name="slug" class="pht-input" placeholder="<?=_e('Slug (e.g. primary)')?>" required>
            <div class="menu-create-actions" style="display:flex;gap:8px;">
              <button type="submit" class="adam-button" style="flex:1;"><?=_e('Create Menu')?></button>
              <button type="button" id="cancelCreateMenu" class="adam-cancle"><?=_e('Cancel')?></button>
            </div>
          </div>
        </form>
      </div>

      <?php if ($selectedMenu): ?>
      <!-- Add Items -->
      <form id="menu-add-item-form" class="menu-add-card" data-unsaved-guard>
        <div class="menu-add-intro">
          <span class="menu-add-intro-icon" aria-hidden="true"><?= svg_ico('plus') ?></span>
          <div>
            <h3><?=_e('Add items to this menu')?></h3>
            <p><?=_e('Choose a content type, then select an item below. It will be added to the end of this menu.')?></p>
          </div>
        </div>

        <div class="add-item-tabs" role="tablist" aria-label="<?=h(__('Add Item'))?>">
          <button type="button" id="add-item-tab-custom" class="add-item-tab is-active" data-tab="custom" role="tab" aria-selected="true" aria-controls="panel-custom">
            <span class="add-item-tab-icon" aria-hidden="true"><?=svg_ico('link')?></span>
            <span class="add-item-tab-label"><?=_e('Custom Link')?></span>
          </button>
          <button type="button" id="add-item-tab-article" class="add-item-tab" data-tab="article" role="tab" aria-selected="false" aria-controls="panel-article" tabindex="-1">
            <span class="add-item-tab-icon" aria-hidden="true"><?=svg_ico('newspaper')?></span>
            <span class="add-item-tab-label"><?=_e('Articles')?></span>
            <span class="add-item-tab-count"><?=count($articles)?></span>
          </button>
          <button type="button" id="add-item-tab-page" class="add-item-tab" data-tab="page" role="tab" aria-selected="false" aria-controls="panel-page" tabindex="-1">
            <span class="add-item-tab-icon" aria-hidden="true"><?=svg_ico('file-text')?></span>
            <span class="add-item-tab-label"><?=_e('Page')?></span>
            <span class="add-item-tab-count"><?=count($pages)?></span>
          </button>
          <button type="button" id="add-item-tab-theme" class="add-item-tab" data-tab="theme" role="tab" aria-selected="false" aria-controls="panel-theme" tabindex="-1">
            <span class="add-item-tab-icon" aria-hidden="true"><?=svg_ico('palette')?></span>
            <span class="add-item-tab-label"><?=_e('Theme pages')?></span>
            <span class="add-item-tab-count"><?=count($themePages)?></span>
          </button>
          <button type="button" id="add-item-tab-category" class="add-item-tab" data-tab="category" role="tab" aria-selected="false" aria-controls="panel-category" tabindex="-1">
            <span class="add-item-tab-icon" aria-hidden="true"><?=svg_ico('folder')?></span>
            <span class="add-item-tab-label"><?=_e('Categories')?></span>
            <span class="add-item-tab-count"><?=count($categories)?></span>
          </button>
        </div>

        <!-- Custom Link -->
        <div class="add-item-panel" id="panel-custom" role="tabpanel" aria-labelledby="add-item-tab-custom">
          <div style="display:grid;gap:8px;">
            <input type="text" id="customLabel" name="custom_label" class="pht-input" placeholder="<?=_e('Label')?>">
            <input type="url" id="customUrl" name="custom_url" class="pht-input" placeholder="<?=_e('https://...')?>">
            <label style="font-size:12px;"><input type="checkbox" class="adam-choice" id="customTargetBlank" name="custom_target_blank" value="1"> <?=_e('Open in new tab')?></label>
            <button type="button" class="add-item-btn adam-button" data-type="custom"><?=_e('Add to Menu')?></button>
          </div>
        </div>

        <!-- Articles -->
        <div class="add-item-panel" id="panel-article" role="tabpanel" aria-labelledby="add-item-tab-article" hidden>
          <input type="text" id="articleSearch" class="pht-input" placeholder="<?=_e('Search articles...')?>" style="margin-bottom:8px;">
          <div class="source-list" id="articleList" style="max-height:200px;overflow-y:auto;">
            <?php if (empty($articles)): ?>
              <div style="font-size:12px;color:var(--adam-muted);"><?=_e('No articles.')?></div>
            <?php else: ?>
              <?php foreach ($articles as $a): ?>
                <?php $articleLabel = (string)($a['title'] ?: $a['slug']); ?>
                <button type="button" class="source-item" data-id="<?= (int)$a['id'] ?>" data-type="article" data-label="<?=h($articleLabel)?>">
                  <span class="source-item-label"><?=h($articleLabel)?></span>
                  <span class="source-item-action" aria-hidden="true"><?=svg_ico('plus')?></span>
                  <span class="sr-only"> - <?=_e('Add to Menu')?></span>
                </button>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>

        <!-- Pages -->
        <div class="add-item-panel" id="panel-page" role="tabpanel" aria-labelledby="add-item-tab-page" hidden>
          <input type="text" id="pageSearch" class="pht-input" placeholder="<?=_e('Search pages...')?>" style="margin-bottom:8px;">
          <div class="source-list" id="pageList" style="max-height:200px;overflow-y:auto;">
            <?php if (empty($pages)): ?>
              <div style="font-size:12px;color:var(--adam-muted);"><?=_e('No pages.')?></div>
            <?php else: ?>
              <?php foreach ($pages as $p): ?>
                <?php $pageLabel = (string)($p['title'] ?: $p['slug']); ?>
                <button type="button" class="source-item" data-id="<?= (int)$p['id'] ?>" data-type="page" data-label="<?=h($pageLabel)?>">
                  <span class="source-item-label"><?=h($pageLabel)?></span>
                  <span class="source-item-action" aria-hidden="true"><?=svg_ico('plus')?></span>
                  <span class="sr-only"> - <?=_e('Add to Menu')?></span>
                </button>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>

        <!-- Public Theme pages -->
        <div class="add-item-panel" id="panel-theme" role="tabpanel" aria-labelledby="add-item-tab-theme" hidden>
          <input type="text" id="themeSearch" class="pht-input" placeholder="<?=_e('Search Theme pages...')?>" style="margin-bottom:8px;">
          <div class="source-list" id="themeList" style="max-height:200px;overflow-y:auto;">
            <?php if (empty($themePages)): ?>
              <div style="font-size:12px;color:var(--adam-muted);"><?=_e('No public Theme pages.')?></div>
            <?php else: ?>
              <?php foreach ($themePages as $themePage): ?>
                <?php $themePageLabel = (string)($themePage['title'] ?: $themePage['public_path']); ?>
                <button type="button" class="source-item" data-id="<?= (int)$themePage['id'] ?>" data-type="theme" data-label="<?=h($themePageLabel)?>">
                  <span class="source-item-label"><?=h($themePageLabel)?></span>
                  <span class="source-item-action" aria-hidden="true"><?=svg_ico('plus')?></span>
                  <span class="sr-only"> - <?=_e('Add to Menu')?></span>
                </button>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>

        <!-- Categories -->
        <div class="add-item-panel" id="panel-category" role="tabpanel" aria-labelledby="add-item-tab-category" hidden>
          <input type="text" id="categorySearch" class="pht-input" placeholder="<?=_e('Search categories...')?>" style="margin-bottom:8px;">
          <div class="source-list" id="categoryList" style="max-height:200px;overflow-y:auto;">
            <?php if (empty($categories)): ?>
              <div style="font-size:12px;color:var(--adam-muted);"><?=_e('No categories.')?></div>
            <?php else: ?>
              <?php foreach ($categories as $c): ?>
                <?php $categoryLabel = (string)($c['name'] ?: $c['slug']); ?>
                <button type="button" class="source-item" data-id="<?= (int)$c['id'] ?>" data-type="category" data-label="<?=h($categoryLabel)?>">
                  <span class="source-item-label"><?=h($categoryLabel)?></span>
                  <span class="source-item-action" aria-hidden="true"><?=svg_ico('plus')?></span>
                  <span class="sr-only"> - <?=_e('Add to Menu')?></span>
                </button>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </form>
      <?php endif; ?>
    </div>

  </div>
</section>

<?php
if (!empty($page_toasts) && function_exists('adiwira_bootstrap_toasts_script')) {
    echo adiwira_bootstrap_toasts_script($page_toasts);
}
?>

<!-- Rename Menu Modal -->
<div id="renameModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center;">
  <div style="background:var(--adam-card);padding:24px;border-radius:16px;min-width:320px;max-width:90vw;" onclick="event.stopPropagation()">
    <h4 style="margin:0 0 12px 0;"><?=_e('Rename Menu')?></h4>
    <form method="post" action="<?= htmlspecialchars($base . '/admin/menus/save.php', ENT_QUOTES, 'UTF-8') ?>" id="menu-rename-form" data-unsaved-guard>
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="rename">
      <input type="hidden" name="menu_id" value="<?= $selectedMenuId ?>">
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($base . '/?page=admin/menus/index&menu_id=' . $selectedMenuId, ENT_QUOTES, 'UTF-8') ?>">
      <div style="display:grid;gap:8px;">
        <label style="font-size:12px;"><?=_e('New Name')?></label>
        <input type="text" name="name" class="pht-input" value="<?= htmlspecialchars((string)($selectedMenu['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
        <label style="font-size:12px;"><?=_e('New Slug')?></label>
        <input type="text" name="slug" class="pht-input" value="<?= htmlspecialchars((string)($selectedMenu['slug'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
        <div style="display:flex;gap:8px;margin-top:8px;">
          <button type="submit" class="adam-button"><?= _e('Save') ?></button>
          <button type="button" class="adam-cancle" id="cancelRenameMenu"><?= _e('Cancel') ?></button>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
(function(){
  const CSRF = <?= json_encode($csrf) ?>;
  const MENU_ID = <?= json_encode($selectedMenuId) ?>;
  const SAVE_URL = <?= json_encode($base . '/admin/menus/items_save.php') ?>;
  const ITEM_URL = <?= json_encode($base . '/admin/menus/item_url.php') ?>;
  const MENU_ITEM_ICONS = <?= json_encode([
      'handle' => svg_ico('grip-vertical'),
      'visible' => svg_ico('eye'),
      'hidden' => svg_ico('eye-off'),
      'indent' => svg_ico('chevron-right'),
      'outdent' => svg_ico('chevron-left'),
      'edit' => svg_ico('pen'),
      'delete' => svg_ico('trash-2'),
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const MENU_ITEM_LABELS = <?= json_encode([
      'show' => __('Show'),
      'hide' => __('Hide'),
      'indent' => __('Make sub-menu'),
      'outdent' => __('Raise level'),
      'edit' => __('Edit'),
      'delete' => __('Delete'),
      'customUrlLabel' => __('URL (custom link only)'),
      'managedUrlLabel' => __('URL (managed automatically)'),
      'customUrlPlaceholder' => __('https://...'),
      'managedUrlPlaceholder' => __('Generated from the selected content'),
      'resolvingUrl' => __('Resolving current URL...'),
      'unavailableUrl' => __('Current URL is unavailable'),
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const MENU_DROP_LABELS = <?= json_encode([
      'place' => __('Place here'),
      'before' => __('Before "%s"'),
      'after' => __('After "%s"'),
      'inside' => __('Inside "%s"'),
      'end' => __('At the end of this level'),
      'parent' => __('Parent / top level - level 1'),
      'child' => __('Child of "%s" - level 2'),
      'grandchild' => __('Grandchild of "%s" - level 3'),
      'descendant' => __('Descendant of "%s" - level %d'),
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const MENU_CONFIRM_LABELS = <?= json_encode([
      'removeItemTitle' => __('Remove menu item?'),
      'removeItemMessage' => __('Remove "%s" from this menu? Child items nested under it will also be removed.'),
      'remove' => __('Remove'),
      'deleteMenuTitle' => __('Delete menu'),
      'deleteMenuMessage' => __('Delete menu "%s"? All items in this menu will be deleted.'),
      'delete' => __('Delete'),
      'cancel' => __('Cancel'),
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

  const container = document.getElementById('menuItemsContainer');
  const saveBtn = document.getElementById('btnSaveItems');
  const saveStatus = document.getElementById('saveItemsStatus');
  const itemsDraftForm = document.getElementById('menu-items-draft-form');
  const itemsDraftState = document.getElementById('menuItemsDraftState');
  const itemEditModal = document.getElementById('menuItemEditModal');
  const itemEditForm = document.getElementById('menuItemEditForm');
  const addItemForm = document.getElementById('menu-add-item-form');
  const createMenuForm = document.getElementById('menu-create-form');
  const createMenuCard = document.querySelector('.menu-create-card');
  const menusGrid = document.querySelector('.menus-grid');
  const renameMenuForm = document.getElementById('menu-rename-form');

  // Temporary ID counter for new items (negative numbers avoid DB ID conflicts)
  var tempIdCounter = 0;
  var managedUrlRequest = 0;

  // =============== Helpers ===============

  function toast(type, message, title){
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({ type: type, title: title, message: message });
      return;
    }
    alert(message);
  }

  function askDanger(options){
    if (window.NewNotifConfirm && typeof window.NewNotifConfirm.danger === 'function') {
      return window.NewNotifConfirm.danger(options);
    }
    return Promise.resolve(window.confirm(options.message || MENU_CONFIRM_LABELS.deleteMenuTitle));
  }

  function formatMenuConfirmLabel(template, label){
    return String(template).replace('%s', label);
  }

  function guardApi(){
    return window.ADIWIRA && window.ADIWIRA.unsavedGuard;
  }

  function markFormSaved(form){
    var guard = guardApi();
    if (guard && typeof guard.markSaved === 'function') guard.markSaved(null, null, form);
  }

  function firstDirtyForm(excluded){
    var guard = guardApi();
    if (!guard || typeof guard.isDirty !== 'function') return null;
    return [itemsDraftForm, itemEditForm, addItemForm, createMenuForm, renameMenuForm].find(function(form){
      return form && form !== excluded && guard.isDirty(form);
    }) || null;
  }

  function confirmOtherDrafts(excluded){
    var guard = guardApi();
    var dirtyForm = firstDirtyForm(excluded);
    if (!dirtyForm || !guard || typeof guard.confirmDiscardForm !== 'function') return Promise.resolve(true);
    return guard.confirmDiscardForm(dirtyForm);
  }

  function escapeHtml(s){
    return String(s).replace(/[&<>"']/g, function(m){
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[m];
    });
  }

  function getItemData(li){
    var rawId = li.getAttribute('data-id') || '';
    var id = rawId === '' ? null : parseInt(rawId, 10);
    return {
      id: id,
      type: li.getAttribute('data-type') || 'custom',
      label: li.getAttribute('data-label') || '',
      targetId: parseInt(li.getAttribute('data-target') || '0'),
      url: li.getAttribute('data-url') || '',
      resolvedUrl: li.getAttribute('data-resolved-url') || '',
      targetBlank: li.getAttribute('data-target-blank') === '1',
      hidden: parseInt(li.getAttribute('data-hidden') || '0')
      ,translations: JSON.parse(li.getAttribute('data-translations') || '{}')
    };
  }

  function setItemData(li, data){
    if (data.id) li.setAttribute('data-id', data.id);
    li.setAttribute('data-type', data.type || 'custom');
    li.setAttribute('data-label', data.label || '');
    li.setAttribute('data-target', String(data.targetId || 0));
    li.setAttribute('data-url', data.type === 'custom' ? (data.url || '') : '');
    if (data.type === 'custom') li.removeAttribute('data-resolved-url');
    else if (data.resolvedUrl) li.setAttribute('data-resolved-url', data.resolvedUrl);
    li.setAttribute('data-target-blank', data.targetBlank ? '1' : '0');
    li.setAttribute('data-hidden', data.hidden ? '1' : '0');
    li.setAttribute('data-translations', JSON.stringify(data.translations || {}));
    // Update display
    const labelEl = li.querySelector('.menu-item-label');
    const typeEl = li.querySelector('.menu-item-type');
    if (labelEl) labelEl.textContent = data.label || '';
    if (typeEl) typeEl.textContent = data.type || 'custom';
    // Update hidden CSS class + eye icon
    var hideBtn = li.querySelector('.menu-item-hide');
    if (data.hidden) {
      li.classList.add('menu-item-hidden');
      if (hideBtn) {
        hideBtn.innerHTML = MENU_ITEM_ICONS.hidden;
        hideBtn.title = MENU_ITEM_LABELS.show;
        hideBtn.setAttribute('aria-label', MENU_ITEM_LABELS.show);
      }
    } else {
      li.classList.remove('menu-item-hidden');
      if (hideBtn) {
        hideBtn.innerHTML = MENU_ITEM_ICONS.visible;
        hideBtn.title = MENU_ITEM_LABELS.hide;
        hideBtn.setAttribute('aria-label', MENU_ITEM_LABELS.hide);
      }
    }
    syncItemsDraft();
  }

  function buildListItemHTML(data){
    var isHidden = data.hidden ? true : false;
    var visibilityLabel = isHidden ? MENU_ITEM_LABELS.show : MENU_ITEM_LABELS.hide;
    return '<div class="menu-item-bar">'
      + '<span class="menu-item-handle">' + MENU_ITEM_ICONS.handle + '</span>'
      + '<span class="menu-item-label">' + escapeHtml(data.label) + '</span>'
      + '<span class="menu-item-type">' + escapeHtml(data.type) + '</span>'
      + '<span class="menu-item-actions">'
      + '<button type="button" class="menu-item-hide menu-item-action adam-ubah" title="' + escapeHtml(visibilityLabel) + '" aria-label="' + escapeHtml(visibilityLabel) + '">' + (isHidden ? MENU_ITEM_ICONS.hidden : MENU_ITEM_ICONS.visible) + '</button>'
      + '<button type="button" class="menu-item-indent menu-item-action adam-ubah" title="' + escapeHtml(MENU_ITEM_LABELS.indent) + '" aria-label="' + escapeHtml(MENU_ITEM_LABELS.indent) + '">' + MENU_ITEM_ICONS.indent + '</button>'
      + '<button type="button" class="menu-item-outdent menu-item-action adam-ubah" title="' + escapeHtml(MENU_ITEM_LABELS.outdent) + '" aria-label="' + escapeHtml(MENU_ITEM_LABELS.outdent) + '">' + MENU_ITEM_ICONS.outdent + '</button>'
      + '<button type="button" class="menu-item-edit menu-item-action adam-ubah" title="' + escapeHtml(MENU_ITEM_LABELS.edit) + '" aria-label="' + escapeHtml(MENU_ITEM_LABELS.edit) + '">' + MENU_ITEM_ICONS.edit + '</button>'
      + '<button type="button" class="menu-item-remove menu-item-action adam-hapus" title="' + escapeHtml(MENU_ITEM_LABELS.delete) + '" aria-label="' + escapeHtml(MENU_ITEM_LABELS.delete) + '">' + MENU_ITEM_ICONS.delete + '</button>'
      + '</span>'
      + '</div>';
  }

  function configureItemUrlField(data, localized){
    var input = document.getElementById('editItemUrl');
    var label = document.getElementById('editItemUrlLabel');
    var help = document.getElementById('editItemUrlHelp');
    var isCustom = data.type === 'custom';
    input.readOnly = !isCustom;
    input.classList.toggle('is-managed', !isCustom);
    input.value = isCustom ? (localized.url || '') : (data.resolvedUrl || '');
    input.placeholder = isCustom
      ? MENU_ITEM_LABELS.customUrlPlaceholder
      : (data.resolvedUrl ? MENU_ITEM_LABELS.managedUrlPlaceholder : MENU_ITEM_LABELS.resolvingUrl);
    label.textContent = isCustom ? MENU_ITEM_LABELS.customUrlLabel : MENU_ITEM_LABELS.managedUrlLabel;
    help.hidden = isCustom;
    if (isCustom) {
      input.name = 'edit_item_url';
      input.removeAttribute('aria-describedby');
    } else {
      input.removeAttribute('name');
      input.setAttribute('aria-describedby', 'editItemUrlHelp');
    }
  }

  function loadManagedItemUrl(li, data){
    var requestId = ++managedUrlRequest;
    if (data.type === 'custom' || data.resolvedUrl || data.targetId <= 0) return;
    var query = '?type=' + encodeURIComponent(data.type) + '&target_id=' + encodeURIComponent(String(data.targetId));
    fetch(ITEM_URL + query, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function(response){
        return response.json().then(function(payload){
          if (!response.ok || !payload || !payload.ok || typeof payload.url !== 'string') throw new Error('unavailable');
          return payload.url;
        });
      })
      .then(function(url){
        if (requestId !== managedUrlRequest || itemEditForm._targetLi !== li) return;
        li.setAttribute('data-resolved-url', url);
        document.getElementById('editItemUrl').value = url;
        document.getElementById('editItemUrl').placeholder = MENU_ITEM_LABELS.managedUrlPlaceholder;
      })
      .catch(function(){
        if (requestId !== managedUrlRequest || itemEditForm._targetLi !== li) return;
        document.getElementById('editItemUrl').placeholder = MENU_ITEM_LABELS.unavailableUrl;
      });
  }

  function showEmptyState(){
    container.innerHTML = '<div style="text-align:center;padding:24px;color:var(--adam-muted);font-size:13px;">'
      + '<?=__('No menu items yet. Add items from the right panel.')?>'
      + '</div>';
  }

  // =============== Tab switching ===============

  var addItemTabs = Array.from(document.querySelectorAll('.add-item-tab'));

  function activateAddItemTab(activeTab, moveFocus){
    addItemTabs.forEach(function(tab){
      var active = tab === activeTab;
      tab.classList.toggle('is-active', active);
      tab.setAttribute('aria-selected', active ? 'true' : 'false');
      tab.tabIndex = active ? 0 : -1;
      var panel = document.getElementById('panel-' + tab.getAttribute('data-tab'));
      if (panel) panel.hidden = !active;
    });
    if (moveFocus) activeTab.focus();
  }

  addItemTabs.forEach(function(btn){
    btn.addEventListener('click', function(){
      activateAddItemTab(this, false);
    });
    btn.addEventListener('keydown', function(event){
      var current = addItemTabs.indexOf(this);
      var next = current;
      if (event.key === 'ArrowRight' || event.key === 'ArrowDown') next = (current + 1) % addItemTabs.length;
      else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') next = (current - 1 + addItemTabs.length) % addItemTabs.length;
      else if (event.key === 'Home') next = 0;
      else if (event.key === 'End') next = addItemTabs.length - 1;
      else return;
      event.preventDefault();
      activateAddItemTab(addItemTabs[next], true);
    });
  });

  // =============== Source item click ===============

  document.querySelectorAll('.source-item').forEach(function(item){
    item.addEventListener('click', function(){
      addItemToMenu({
        type: this.getAttribute('data-type'),
        label: this.getAttribute('data-label'),
        targetId: parseInt(this.getAttribute('data-id') || '0'),
        url: ''
      });
    });
  });

  // =============== Custom link add ===============

  var addBtn = document.querySelector('.add-item-btn');
  if (addBtn) {
    addBtn.addEventListener('click', function(){
      var label = document.getElementById('customLabel').value.trim();
      var url = document.getElementById('customUrl').value.trim();
      var targetBlank = document.getElementById('customTargetBlank').checked;

      if (!label || !url) {
        toast('error', '<?=__('Label and URL are required.')?>');
        return;
      }

      addItemToMenu({ type: 'custom', label: label, targetId: 0, url: url, targetBlank: targetBlank });
      if (addItemForm) addItemForm.reset();
      markFormSaved(addItemForm);
    });
  }

  // =============== Search filtering ===============

  function setupSearch(inputId, listId) {
    var input = document.getElementById(inputId);
    var list = document.getElementById(listId);
    if (!input || !list) return;
    input.addEventListener('input', function(){
      var q = this.value.toLowerCase();
      list.querySelectorAll('.source-item').forEach(function(el){
        el.style.display = el.textContent.toLowerCase().includes(q) ? '' : 'none';
      });
    });
  }
  setupSearch('articleSearch', 'articleList');
  setupSearch('pageSearch', 'pageList');
  setupSearch('themeSearch', 'themeList');
  setupSearch('categorySearch', 'categoryList');

  // =============== Add item to menu ===============

  function addItemToMenu(data){
    var emptyMsg = container.querySelector('div[style*="text-align:center"]');
    if (emptyMsg) emptyMsg.remove();

    var ul = container.querySelector('ul.menu-sortable');
    if (!ul) {
      ul = document.createElement('ul');
      ul.className = 'menu-sortable';
      container.appendChild(ul);
    }

    var li = document.createElement('li');
    li.className = 'menu-item-admin';
    li.innerHTML = buildListItemHTML(data);
    tempIdCounter--;
    li.setAttribute('data-id', String(tempIdCounter));
    li.setAttribute('data-type', data.type || 'custom');
    li.setAttribute('data-label', data.label || '');
    li.setAttribute('data-target', String(data.targetId || 0));
    li.setAttribute('data-url', data.type === 'custom' ? (data.url || '') : '');
    li.setAttribute('data-resolved-url', data.resolvedUrl || '');
    li.setAttribute('data-target-blank', data.targetBlank ? '1' : '0');
    li.setAttribute('data-hidden', data.hidden ? '1' : '0');
    li.setAttribute('data-translations', '{}');

    ul.appendChild(li);
    syncItemsDraft();
    toast('success', '<?=__('Item added to menu')?> "' + data.label + '"');
  }

  // =============== Remove item ===============

  // =============== Hide toggle ===============

  container.addEventListener('click', function(e){
    var btn = e.target.closest('.menu-item-hide');
    if (!btn) return;
    var li = btn.closest('.menu-item-admin');
    if (!li) return;
    var data = getItemData(li);
    data.hidden = data.hidden ? 0 : 1;
    setItemData(li, data);
  });

  // =============== Remove item ===============

  container.addEventListener('click', function(e){
    var btn = e.target.closest('.menu-item-remove');
    if (!btn) return;

    var li = btn.closest('.menu-item-admin');
    if (!li) return;
    var label = directItemLabel(li);
    askDanger({
      title: MENU_CONFIRM_LABELS.removeItemTitle,
      message: formatMenuConfirmLabel(MENU_CONFIRM_LABELS.removeItemMessage, label),
      confirmText: MENU_CONFIRM_LABELS.remove,
      cancelText: MENU_CONFIRM_LABELS.cancel,
      focus: 'cancel'
    }).then(function(confirmed){
      if (!confirmed || !li.isConnected) return;
      li.remove();
      if (!container.querySelector('ul.menu-sortable') || !container.querySelector('ul.menu-sortable').querySelector('li')) {
        showEmptyState();
      }
      syncItemsDraft();
    });
  });

  // =============== Edit item ===============

  function openItemEditor(li, trigger){
    var data = getItemData(li);
    document.getElementById('editItemId').value = data.id || '';
    document.getElementById('editItemLabel').value = data.label;
    configureItemUrlField(data, data);
    document.getElementById('editItemTargetBlank').checked = data.targetBlank;

    itemEditModal.hidden = false;
    itemEditModal.classList.add('is-open');
    itemEditModal._previousBodyOverflow = document.body.style.overflow || '';
    document.body.style.overflow = 'hidden';
    itemEditForm._targetLi = li;
    loadManagedItemUrl(li, data);
    itemEditForm._returnFocus = trigger || null;
    itemEditForm._originalData = JSON.parse(JSON.stringify(data));
    itemEditForm._editingLocale = '';
    var localeSelect = document.getElementById('editItemLocale');
    if (localeSelect) localeSelect.value = '';
    markFormSaved(itemEditForm);
    window.setTimeout(function(){ document.getElementById('editItemLabel').focus(); }, 0);
  }

  function closeItemEditor(revert){
    if (!itemEditForm) return;
    managedUrlRequest++;
    if (revert && itemEditForm._targetLi && itemEditForm._originalData) {
      var currentData = getItemData(itemEditForm._targetLi);
      currentData.label = itemEditForm._originalData.label;
      currentData.url = itemEditForm._originalData.url;
      currentData.targetBlank = itemEditForm._originalData.targetBlank;
      currentData.translations = itemEditForm._originalData.translations;
      setItemData(itemEditForm._targetLi, currentData);
    }
    itemEditForm.reset();
    itemEditModal.classList.remove('is-open');
    itemEditModal.hidden = true;
    document.body.style.overflow = itemEditModal._previousBodyOverflow || '';
    itemEditForm._targetLi = null;
    itemEditForm._originalData = null;
    itemEditForm._editingLocale = '';
    markFormSaved(itemEditForm);
    if (itemEditForm._returnFocus && typeof itemEditForm._returnFocus.focus === 'function') {
      itemEditForm._returnFocus.focus();
    }
    itemEditForm._returnFocus = null;
  }

  container.addEventListener('click', function(e){
    var btn = e.target.closest('.menu-item-edit');
    if (!btn) return;
    var li = btn.closest('.menu-item-admin');
    if (!li) return;

    var guard = guardApi();
    if (!itemEditForm || !guard || typeof guard.confirmDiscardForm !== 'function') {
      openItemEditor(li, btn);
      return;
    }
    guard.confirmDiscardForm(itemEditForm).then(function(confirmed){
      if (!confirmed) return;
      if (itemEditForm._targetLi) closeItemEditor(true);
      openItemEditor(li, btn);
    });
  });

  var localeSelect = document.getElementById('editItemLocale');
  if (localeSelect) localeSelect.addEventListener('change', function(){
    var form = document.getElementById('menuItemEditForm');
    var li = form._targetLi;
    if (!li) return;
    var data = getItemData(li);
    var oldLocale = form._editingLocale || '';
    if (oldLocale) {
      data.translations[oldLocale] = {label: document.getElementById('editItemLabel').value.trim(), url: document.getElementById('editItemUrl').value.trim()};
    }
    var nextLocale = this.value;
    var localized = nextLocale ? (data.translations[nextLocale] || {}) : data;
    document.getElementById('editItemLabel').value = localized.label || '';
    configureItemUrlField(data, localized);
    document.getElementById('editItemTargetBlank').checked = data.targetBlank;
    form._editingLocale = nextLocale;
    setItemData(li, data);
  });

  document.getElementById('saveItemEdit').addEventListener('click', function(){
    var form = document.getElementById('menuItemEditForm');
    var li = form._targetLi;
    if (!li) return;

    var data = getItemData(li);
    var locale = form._editingLocale || '';
    var customUrl = data.type === 'custom' ? document.getElementById('editItemUrl').value.trim() : '';
    if (locale) {
      data.translations[locale] = {label: document.getElementById('editItemLabel').value.trim(), url: customUrl};
    } else {
      data.label = document.getElementById('editItemLabel').value.trim() || data.label;
      data.url = customUrl;
    }
    data.targetBlank = document.getElementById('editItemTargetBlank').checked;

    setItemData(li, data);
    closeItemEditor(false);
    toast('success', '<?=__('Item updated')?>');
  });

  document.getElementById('cancelItemEdit').addEventListener('click', function(){
    requestCloseItemEditor();
  });
  if (itemEditModal) itemEditModal.addEventListener('click', function(event){
    if (event.target === itemEditModal) requestCloseItemEditor();
  });

  function requestCloseItemEditor(){
    var guard = guardApi();
    if (!guard || typeof guard.confirmDiscardForm !== 'function') {
      closeItemEditor(true);
      return;
    }
    guard.confirmDiscardForm(itemEditForm).then(function(confirmed){
      if (confirmed) closeItemEditor(true);
    });
  }
  if (itemEditForm) itemEditForm.addEventListener('submit', function(event){ event.preventDefault(); });
  if (addItemForm) addItemForm.addEventListener('submit', function(event){ event.preventDefault(); });

  // =============== Indent / Outdent ===============

  container.addEventListener('click', function(e){
    var btn = e.target.closest('.menu-item-indent');
    if (!btn) return;
    var li = btn.closest('.menu-item-admin');
    if (!li) return;

    var prevLi = li.previousElementSibling;
    if (!prevLi || prevLi.tagName !== 'LI') return;

    var childUl = prevLi.querySelector(':scope > ul.menu-sortable');
    if (!childUl) {
      childUl = document.createElement('ul');
      childUl.className = 'menu-sortable';
      childUl.style.marginLeft = '20px';
      prevLi.appendChild(childUl);
    }
    childUl.appendChild(li);
    syncItemsDraft();
  });

  container.addEventListener('click', function(e){
    var btn = e.target.closest('.menu-item-outdent');
    if (!btn) return;
    var li = btn.closest('.menu-item-admin');
    if (!li) return;

    var parentUl = li.closest('ul.menu-sortable');
    var grandParentLi = parentUl ? parentUl.closest('.menu-item-admin') : null;
    if (!grandParentLi) return;

    var grandParentUl = grandParentLi.parentNode;
    if (!grandParentUl || grandParentUl.tagName !== 'UL') return;

    // Move li after grandParentLi
    var nextSibling = grandParentLi.nextElementSibling;
    if (nextSibling) {
      grandParentUl.insertBefore(li, nextSibling);
    } else {
      grandParentUl.appendChild(li);
    }

    // Clean up empty child ul
    if (parentUl && !parentUl.querySelector('li')) {
      parentUl.remove();
    }
    syncItemsDraft();
  });

  // =============== Drag and Drop ===============

  var dragSrcLi = null;
  var dropPreview = null;
  var dropParentTarget = null;
  var dropDestination = null;
  var dragGrabOffsetX = 0;
  var gapChildIntent = false;
  var gapChildIntentTarget = null;
  var GAP_CHILD_ENTER_OFFSET = 24;
  var GAP_CHILD_EXIT_OFFSET = 12;

  function directItemLabel(li){
    var label = li ? li.querySelector(':scope > .menu-item-bar > .menu-item-label') : null;
    return label ? label.textContent.trim() : '';
  }

  function menuListDepth(ul){
    var depth = 0;
    var node = ul ? ul.parentElement : null;
    while (node && node !== container) {
      if (node.classList && node.classList.contains('menu-item-admin')) depth++;
      node = node.parentElement;
    }
    return depth;
  }

  function formatDropLabel(template, parentLabel, level){
    return String(template).replace('%s', parentLabel).replace('%d', String(level));
  }

  function destinationLabel(ul, parentTarget){
    var depth = ul ? menuListDepth(ul) : menuListDepth(parentTarget ? parentTarget.parentNode : null) + 1;
    if (depth === 0) return MENU_DROP_LABELS.parent;

    var parentLi = ul && ul.parentElement && ul.parentElement.classList.contains('menu-item-admin')
      ? ul.parentElement
      : parentTarget;
    var parentLabel = directItemLabel(parentLi);
    if (depth === 1) return formatDropLabel(MENU_DROP_LABELS.child, parentLabel, 2);
    if (depth === 2) return formatDropLabel(MENU_DROP_LABELS.grandchild, parentLabel, 3);
    return formatDropLabel(MENU_DROP_LABELS.descendant, parentLabel, depth + 1);
  }

  function ensureDropPreview(){
    if (dropPreview) return dropPreview;
    dropPreview = document.createElement('div');
    dropPreview.className = 'menu-drop-preview';
    dropPreview.setAttribute('role', 'status');
    dropPreview.innerHTML = '<div class="menu-drop-preview-bar">'
      + '<span class="menu-drop-preview-copy">'
      + '<strong class="menu-drop-preview-position"></strong>'
      + '<span class="menu-drop-preview-level"></span></span>'
      + '</div>';
    container.appendChild(dropPreview);
    return dropPreview;
  }

  function cleanupEmptyNestedList(ul){
    if (!ul || !ul.parentElement || !ul.parentElement.classList.contains('menu-item-admin')) return;
    if (!ul.querySelector(':scope > li.menu-item-admin')) ul.remove();
  }

  function clearDropParentTarget(){
    if (dropParentTarget) dropParentTarget.classList.remove('drop-parent-target');
    dropParentTarget = null;
  }

  function clearDropPreview(){
    clearDropParentTarget();
    dropDestination = null;
    if (dropPreview) dropPreview.remove();
    dropPreview = null;
  }

  function childList(li, create){
    var ul = li.querySelector(':scope > ul.menu-sortable');
    if (ul || !create) return ul;
    ul = document.createElement('ul');
    ul.className = 'menu-sortable';
    ul.style.marginLeft = '20px';
    li.appendChild(ul);
    return ul;
  }

  function closestDirectItem(ul, clientY){
    if (!ul) return null;
    var closest = null;
    var closestDistance = Infinity;
    ul.querySelectorAll(':scope > li.menu-item-admin').forEach(function(li){
      if (li === dragSrcLi || dragSrcLi.contains(li)) return;
      var bar = li.querySelector(':scope > .menu-item-bar');
      if (!bar) return;
      var rect = bar.getBoundingClientRect();
      var distance = Math.abs(clientY - (rect.top + rect.height / 2));
      if (distance < closestDistance) {
        closest = li;
        closestDistance = distance;
      }
    });
    return closest;
  }

  function wantsGapChild(li, barRect, clientX){
    if (gapChildIntentTarget !== li) {
      gapChildIntentTarget = li;
      gapChildIntent = false;
    }

    // Keep the original grab point stable when comparing items from different levels.
    var projectedItemLeft = clientX - dragGrabOffsetX;
    var horizontalOffset = projectedItemLeft - barRect.left;
    if (gapChildIntent) {
      if (horizontalOffset <= GAP_CHILD_EXIT_OFFSET) gapChildIntent = false;
    } else if (horizontalOffset >= GAP_CHILD_ENTER_OFFSET) {
      gapChildIntent = true;
    }
    return gapChildIntent;
  }

  function showDropPreview(ul, beforeNode, parentTarget, positionLabel, anchorBar, placement){
    if ((!ul && !parentTarget) || (ul && dragSrcLi && dragSrcLi.contains(ul))) {
      clearDropPreview();
      return;
    }

    var preview = ensureDropPreview();
    var containerRect = container.getBoundingClientRect();
    var anchorRect = anchorBar ? anchorBar.getBoundingClientRect() : containerRect;
    var top = placement === 'before' ? anchorRect.top : anchorRect.bottom;
    var destinationLeft = ul
      ? ul.getBoundingClientRect().left
      : anchorRect.left + 20;

    preview.style.top = (top - containerRect.top + container.scrollTop) + 'px';
    preview.style.left = Math.max(8, destinationLeft - containerRect.left + container.scrollLeft) + 'px';
    preview.style.right = '8px';
    preview.querySelector('.menu-drop-preview-position').textContent = positionLabel || MENU_DROP_LABELS.end;
    preview.querySelector('.menu-drop-preview-level').textContent = destinationLabel(ul, parentTarget);
    dropDestination = { list: ul, beforeNode: beforeNode, parentTarget: parentTarget };

    clearDropParentTarget();
    if (parentTarget) {
      dropParentTarget = parentTarget;
      dropParentTarget.classList.add('drop-parent-target');
    }
  }

  container.addEventListener('dragstart', function(e){
    var li = e.target.closest('.menu-item-admin');
    if (!li) return;
    dragSrcLi = li;
    var bar = li.querySelector(':scope > .menu-item-bar');
    var barRect = bar ? bar.getBoundingClientRect() : li.getBoundingClientRect();
    dragGrabOffsetX = Math.max(0, Math.min(barRect.width, e.clientX - barRect.left));
    gapChildIntent = false;
    gapChildIntentTarget = null;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', li.getAttribute('data-id') || 'menu-item');
    li.classList.add('is-dragging');
  });

  container.addEventListener('dragend', function(e){
    var li = e.target.closest('.menu-item-admin');
    if (li) li.classList.remove('is-dragging');
    clearDropPreview();
    dragSrcLi = null;
    dragGrabOffsetX = 0;
    gapChildIntent = false;
    gapChildIntentTarget = null;
    syncItemsDraft();
  });

  container.addEventListener('dragover', function(e){
    if (!dragSrcLi) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';

    var li = e.target.closest('.menu-item-admin');
    if (!li) {
      var hoveredList = e.target.closest('ul.menu-sortable');
      var rootList = container.querySelector(':scope > ul.menu-sortable');
      hoveredList = hoveredList || rootList;
      li = closestDirectItem(hoveredList, e.clientY);
      if (!li) {
        showDropPreview(hoveredList, null, null, MENU_DROP_LABELS.end, null, 'after');
        return;
      }
    }
    if (li === dragSrcLi || dragSrcLi.contains(li)) {
      clearDropPreview();
      return;
    }

    var bar = li.querySelector(':scope > .menu-item-bar');
    if (!bar) return;
    var rect = bar.getBoundingClientRect();
    var offsetY = e.clientY - rect.top;
    var edge = rect.height * 0.3;

    if (offsetY < edge) {
      showDropPreview(li.parentNode, li, null, formatDropLabel(MENU_DROP_LABELS.before, directItemLabel(li), 0), bar, 'before');
    } else if (offsetY > rect.height - edge) {
      if (wantsGapChild(li, rect, e.clientX)) {
        showDropPreview(childList(li, false), null, li, formatDropLabel(MENU_DROP_LABELS.inside, directItemLabel(li), 0), bar, 'after');
      } else {
        showDropPreview(li.parentNode, li.nextElementSibling, null, formatDropLabel(MENU_DROP_LABELS.after, directItemLabel(li), 0), bar, 'after');
      }
    } else {
      showDropPreview(childList(li, false), null, li, formatDropLabel(MENU_DROP_LABELS.inside, directItemLabel(li), 0), bar, 'after');
    }
  });

  container.addEventListener('drop', function(e){
    e.preventDefault();
    if (!dragSrcLi || !dropDestination) return;

    var oldList = dragSrcLi.parentNode;
    var destinationList = dropDestination.parentTarget
      ? childList(dropDestination.parentTarget, true)
      : dropDestination.list;
    if (!destinationList) return;
    if (dropDestination.beforeNode) destinationList.insertBefore(dragSrcLi, dropDestination.beforeNode);
    else destinationList.appendChild(dragSrcLi);
    cleanupEmptyNestedList(oldList);
    clearDropPreview();
    syncItemsDraft();
  });

  // Make all items draggable
  function initDraggable(){
    container.querySelectorAll('.menu-item-admin').forEach(function(li){
      li.setAttribute('draggable', 'true');
    });
  }
  initDraggable();

  // Re-init draggable when new items added
  var observer = new MutationObserver(function(){
    container.querySelectorAll('.menu-item-admin:not([draggable])').forEach(function(li){
      li.setAttribute('draggable', 'true');
    });
  });
  observer.observe(container, { childList: true, subtree: true });

  // =============== Collect items (recursive) ===============

  function collectItems(){
    var items = [];

    function walk(ul, parentId){
      var lis = ul.querySelectorAll(':scope > li.menu-item-admin');
      lis.forEach(function(li, idx){
        var data = getItemData(li);
        var itemId = data.id; // null for new items (insert), negative for new items with children, positive for existing
        items.push({
          id: itemId,
          parent_id: parentId,
          sort_order: idx,
          type: data.type,
          label: data.label,
          target_id: data.targetId,
          url: data.url,
          target_blank: data.targetBlank ? 1 : 0,
          hidden: data.hidden ? 1 : 0
          ,translations: data.translations || {}
        });
        var childUl = li.querySelector(':scope > ul.menu-sortable');
        if (childUl) {
          // Use temp negative ID as parent reference so children know their parent
          walk(childUl, itemId !== null ? itemId : parentId);
        }
      });
    }

    var rootUl = container.querySelector(':scope > ul.menu-sortable');
    if (rootUl) walk(rootUl, null);

    return items;
  }

  function syncItemsDraft(){
    if (itemsDraftState && container) itemsDraftState.value = JSON.stringify(collectItems());
  }

  // =============== Save ===============

  if (saveBtn) {
    saveBtn.addEventListener('click', function(){
      confirmOtherDrafts(itemsDraftForm).then(function(confirmed){
        if (!confirmed) return;
        var activeGuard = guardApi();
        if (itemEditForm && itemEditForm._targetLi && activeGuard
            && typeof activeGuard.isDirty === 'function' && activeGuard.isDirty(itemEditForm)) {
          closeItemEditor(true);
        }
        syncItemsDraft();
        var items = collectItems();
        var guard = guardApi();
        var submittedSnapshot = guard && typeof guard.capture === 'function'
          ? guard.capture(itemsDraftForm)
          : null;
        var menusGrid = document.querySelector('.menus-grid');
        saveBtn.disabled = true;
        if (menusGrid) menusGrid.setAttribute('inert', '');
        saveStatus.textContent = '<?=__('Saving...')?>';

        fetch(SAVE_URL, {
          method: 'POST',
          headers: {'Content-Type':'application/json'},
          body: JSON.stringify({
            csrf_token: CSRF,
            menu_id: MENU_ID,
            items: items
          }),
          credentials: 'same-origin'
        })
        .then(function(r){ return r.json(); })
        .then(function(data){
          if (data && data.ok) {
            if (guard && typeof guard.markSaved === 'function') guard.markSaved(submittedSnapshot, null, itemsDraftForm);
            toast('success', '<?=__('Menu saved successfully.')?>');
            if (guard && typeof guard.allowNavigation === 'function') guard.allowNavigation();
            setTimeout(function(){ window.location.reload(); }, 600);
            return;
          }
          toast('error', (data && data.error) ? data.error : '<?=__('Failed to save.')?>');
          saveBtn.disabled = false;
          if (menusGrid) menusGrid.removeAttribute('inert');
          saveStatus.textContent = '';
        })
        .catch(function(err){
          toast('error', 'Error: ' + err.message);
          saveBtn.disabled = false;
          if (menusGrid) menusGrid.removeAttribute('inert');
          saveStatus.textContent = '';
        });
      });
    });
  }

  // =============== Rename menu ===============

  var renameBtn = document.getElementById('btnRenameMenu');
  if (renameBtn) {
    renameBtn.addEventListener('click', function(){
      document.getElementById('renameModal').style.display = 'flex';
    });
  }

  function closeRenameModal(){
    var modal = document.getElementById('renameModal');
    var guard = guardApi();
    function close(){
      if (renameMenuForm) renameMenuForm.reset();
      markFormSaved(renameMenuForm);
      modal.style.display = 'none';
    }
    if (!guard || typeof guard.confirmDiscardForm !== 'function') {
      close();
      return;
    }
    guard.confirmDiscardForm(renameMenuForm).then(function(confirmed){
      if (confirmed) close();
    });
  }

  var renameModal = document.getElementById('renameModal');
  if (renameModal) renameModal.addEventListener('click', function(event){
    if (event.target === renameModal) closeRenameModal();
  });
  var cancelRename = document.getElementById('cancelRenameMenu');
  if (cancelRename) cancelRename.addEventListener('click', closeRenameModal);

  function submitActionForm(form, ownDraft, confirmation){
    if (!form) return;
    form.addEventListener('submit', function(event){
      event.preventDefault();
      var decision = confirmation ? askDanger(confirmation) : Promise.resolve(true);
      decision.then(function(actionConfirmed){
        if (!actionConfirmed) return;
        return confirmOtherDrafts(ownDraft);
      }).then(function(confirmed){
        if (!confirmed) return;
        var guard = guardApi();
        if (guard && typeof guard.allowNavigation === 'function') guard.allowNavigation();
        form.submit();
      });
    });
  }

  submitActionForm(document.getElementById('menu-default-form'), null, null);
  submitActionForm(document.getElementById('menu-delete-form'), null, {
    title: MENU_CONFIRM_LABELS.deleteMenuTitle,
    message: formatMenuConfirmLabel(MENU_CONFIRM_LABELS.deleteMenuMessage, <?= json_encode((string)($selectedMenu['name'] ?? ''), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>),
    confirmText: MENU_CONFIRM_LABELS.delete,
    cancelText: MENU_CONFIRM_LABELS.cancel,
    focus: 'cancel'
  });
  submitActionForm(createMenuForm, createMenuForm, null);
  submitActionForm(renameMenuForm, renameMenuForm, null);

  var menuSelect = document.getElementById('menuSelect');
  var createMenuOption = '__create__';
  function setCreateMenuMode(active){
    if (!menuSelect || !createMenuCard || !menusGrid) return;
    createMenuCard.hidden = !active;
    menusGrid.classList.toggle('is-create-mode', active);
    menuSelect.value = active ? createMenuOption : originalMenu;
    if (active) {
      window.setTimeout(function(){
        var nameInput = createMenuForm ? createMenuForm.querySelector('input[name="name"]') : null;
        if (nameInput) nameInput.focus();
      }, 0);
    }
  }

  function closeCreateMenuMode(){
    var guard = guardApi();
    function close(){
      if (createMenuForm) createMenuForm.reset();
      markFormSaved(createMenuForm);
      setCreateMenuMode(false);
    }
    if (!guard || typeof guard.confirmDiscardForm !== 'function') {
      close();
      return;
    }
    guard.confirmDiscardForm(createMenuForm).then(function(confirmed){
      if (confirmed) close();
      else menuSelect.value = createMenuOption;
    });
  }

  if (menuSelect) {
    var originalMenu = menuSelect.value;
    menuSelect.addEventListener('change', function(){
      if (menuSelect.value === createMenuOption) {
        setCreateMenuMode(true);
        return;
      }
      if (menusGrid && menusGrid.classList.contains('is-create-mode') && menuSelect.value === originalMenu) {
        closeCreateMenuMode();
        return;
      }
      if (!menuSelect.value) {
        menuSelect.value = menusGrid && menusGrid.classList.contains('is-create-mode') ? createMenuOption : originalMenu;
        return;
      }
      var target = <?= json_encode($base . '/?page=admin/menus/index&menu_id=') ?> + menuSelect.value;
      var guard = guardApi();
      if (!guard || typeof guard.confirmDiscardForm !== 'function') {
        window.location.assign(target);
        return;
      }
      guard.confirmDiscardForm().then(function(confirmed){
        if (!confirmed) {
          menuSelect.value = menusGrid && menusGrid.classList.contains('is-create-mode') ? createMenuOption : originalMenu;
          return;
        }
        if (typeof guard.allowNavigation === 'function') guard.allowNavigation();
        window.location.assign(target);
      });
    });
  }
  var cancelCreateMenu = document.getElementById('cancelCreateMenu');
  if (cancelCreateMenu) cancelCreateMenu.addEventListener('click', closeCreateMenuMode);

  document.addEventListener('keydown', function(event){
    if (itemEditModal && !itemEditModal.hidden) {
      if (event.key === 'Escape') {
        event.preventDefault();
        requestCloseItemEditor();
        return;
      }
      if (event.key === 'Tab') {
        var focusable = Array.from(itemEditForm.querySelectorAll('button, input, select, textarea, [tabindex]:not([tabindex="-1"])'))
          .filter(function(element){ return !element.disabled && element.offsetParent !== null; });
        if (!focusable.length) return;
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
      return;
    }
    if (event.key === 'Escape' && renameModal && renameModal.style.display !== 'none') closeRenameModal();
  });

  syncItemsDraft();
})();
</script>

<style>
.menu-sortable {
  list-style: none;
  margin: 0;
  padding: 0;
}
.menus-grid,
.menus-grid > * {
  min-width: 0;
}
.menu-create-card[hidden]{ display:none !important; }
.menus-grid.is-create-mode .menus-current-row,
.menus-grid.is-create-mode #menu-default-form,
.menus-grid.is-create-mode #menu-add-item-form,
.menus-grid.is-create-mode #menuItemsContainer,
.menus-grid.is-create-mode .menus-empty-state,
.menus-grid.is-create-mode .menus-save-row{ display:none !important; }
.menu-add-card {
  overflow:hidden;
  border:1px solid var(--adam-border-2);
  border-radius:14px;
  background:var(--adam-surface-4);
  box-shadow:0 8px 24px rgba(15,23,42,.07);
}
.menu-add-intro {
  display:flex;
  gap:12px;
  padding:16px;
  border-bottom:1px solid var(--adam-border-softer);
  background:linear-gradient(135deg,var(--adam-card),var(--adam-surface-3));
}
.menu-add-intro-icon {
  display:grid;
  place-items:center;
  flex:0 0 38px;
  width:38px;
  height:38px;
  border-radius:11px;
  background:var(--adam-primary);
  color:#fff;
  box-shadow:0 7px 16px var(--adam-focus);
}
.menu-add-intro-icon .lucide-icon { width:20px;height:20px; }
.menu-add-intro h3 {
  margin:0;
  font-size:15px;
  line-height:1.3;
}
.menu-add-intro p {
  margin:4px 0 0;
  color:var(--adam-text-3);
  font-size:12px;
  line-height:1.45;
}
.add-item-tabs {
  display:grid;
  grid-template-columns:repeat(2,minmax(0,1fr));
  gap:7px;
  padding:12px;
  border-bottom:1px solid var(--adam-border-softer);
  background:var(--adam-card);
}
.add-item-tab {
  display:grid;
  grid-template-columns:auto minmax(0,1fr) auto;
  align-items:center;
  gap:7px;
  min-height:42px;
  padding:7px 9px;
  border:1px solid var(--adam-border);
  border-radius:9px;
  background:var(--adam-surface-2);
  color:var(--adam-text-2);
  font:inherit;
  font-size:12px;
  text-align:left;
  cursor:pointer;
}
.add-item-tab:first-child { grid-column:1 / -1; }
.add-item-tab:hover {
  border-color:var(--adam-border-2);
  background:var(--adam-surface-3);
}
.add-item-tab.is-active {
  border-color:var(--adam-primary);
  background:var(--adam-focus);
  color:var(--adam-primary);
  box-shadow:inset 0 0 0 1px var(--adam-primary);
}
.add-item-tab:focus-visible {
  outline:2px solid var(--adam-focus);
  outline-offset:2px;
}
.add-item-tab-icon { display:grid;place-items:center; }
.add-item-tab-icon .lucide-icon { width:16px;height:16px; }
.add-item-tab-label { min-width:0;font-weight:650;line-height:1.25; }
.add-item-tab-count {
  min-width:21px;
  padding:2px 5px;
  border-radius:999px;
  background:var(--adam-surface-4);
  color:var(--adam-text-3);
  font-size:10px;
  line-height:1.4;
  text-align:center;
}
.add-item-tab.is-active .add-item-tab-count {
  background:var(--adam-card);
  color:var(--adam-primary);
}
.add-item-panel { padding:14px; }
.add-item-panel[hidden] { display:none !important; }
.source-list {
  display:grid;
  gap:6px;
  scrollbar-gutter:stable;
}
.source-item {
  display:grid;
  grid-template-columns:minmax(0,1fr) auto;
  align-items:center;
  gap:8px;
  width:100%;
  padding:8px 9px;
  border:1px solid var(--adam-border);
  border-radius:8px;
  background:var(--adam-card);
  color:var(--adam-text);
  font:inherit;
  font-size:13px;
  text-align:left;
  cursor:pointer;
}
.source-item-label {
  min-width:0;
  overflow:hidden;
  text-overflow:ellipsis;
  white-space:nowrap;
}
.source-item-action {
  display:grid;
  place-items:center;
  width:24px;
  height:24px;
  border-radius:7px;
  background:var(--adam-focus);
  color:var(--adam-primary);
}
.source-item-action .lucide-icon { width:14px;height:14px; }
.source-item:focus-visible {
  outline:2px solid var(--adam-focus);
  outline-offset:1px;
  border-color:var(--adam-primary);
}
.menu-item-edit-modal {
  position:fixed;
  inset:0;
  z-index:10000;
  display:none;
  align-items:center;
  justify-content:center;
  padding:20px;
  background:rgba(15,23,42,.58);
  backdrop-filter:blur(2px);
}
.menu-item-edit-modal.is-open { display:flex; }
.menu-item-edit-dialog {
  box-sizing:border-box;
  width:min(520px,100%);
  max-height:min(720px,calc(100vh - 40px));
  max-height:min(720px,calc(100dvh - 40px));
  overflow:auto;
  padding:20px;
  border:1px solid var(--adam-border-2);
  border-radius:14px;
  background:var(--adam-card);
  box-shadow:0 24px 60px rgba(15,23,42,.28);
}
.menu-managed-url-note {
  display:flex;
  align-items:flex-start;
  gap:6px;
  margin-top:6px;
  color:var(--adam-text-3);
  font-size:11px;
  line-height:1.4;
}
.menu-managed-url-note[hidden] { display:none !important; }
.menu-managed-url-note .lucide-icon {
  flex:0 0 auto;
  width:14px;
  height:14px;
  margin-top:1px;
}
#editItemUrl.is-managed {
  border-style:dashed;
  background:var(--adam-surface-3);
  color:var(--adam-text-3);
  cursor:not-allowed;
}
.menu-item-admin {
  margin: 4px 0;
  padding: 0;
}
#menuItemsContainer {
  position:relative;
}
.menu-item-bar {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  background: var(--adam-card);
  border: 1px solid var(--adam-border);
  border-radius: 8px;
  font-size: 13px;
  cursor: default;
}
.menu-item-handle {
  display:inline-grid;
  place-items:center;
  width:24px;
  height:32px;
  cursor: grab;
  color: var(--adam-muted);
  user-select: none;
}
.menu-item-handle .lucide-icon {
  width:18px;
  height:18px;
}
.menu-item-handle:active {
  cursor: grabbing;
}
.menu-item-label {
  flex: 1;
  font-weight: 500;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.menu-item-type {
  font-size: 10px;
  color: var(--adam-muted);
  background: var(--adam-surface-4);
  padding: 1px 5px;
  border-radius: 4px;
  text-transform: uppercase;
  white-space: nowrap;
}
.menu-item-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex: 0 0 auto;
}
.menu-item-admin.menu-item-hidden > .menu-item-bar {
  background: repeating-linear-gradient(45deg, transparent, transparent 4px, rgba(0,0,0,0.03) 4px, rgba(0,0,0,0.03) 8px);
}
.menu-item-admin.menu-item-hidden .menu-item-label,
.menu-item-admin.menu-item-hidden .menu-item-type {
  opacity:.55;
}
.menu-item-admin.menu-item-hidden .menu-item-label {
  text-decoration: line-through;
}
.menu-item-admin.is-dragging {
  opacity:.32;
}
.menu-item-admin.drop-parent-target > .menu-item-bar {
  border-color:var(--adam-primary);
  box-shadow:0 0 0 2px var(--adam-focus);
}
.menu-drop-preview {
  position:absolute;
  z-index:20;
  box-sizing:border-box;
  height:0;
  margin:0;
  padding:0;
  pointer-events:none;
}
.menu-drop-preview::before {
  content:"";
  position:absolute;
  z-index:1;
  top:-1px;
  left:0;
  right:0;
  height:3px;
  border-radius:999px;
  background:var(--adam-primary);
  box-shadow:0 0 0 3px var(--adam-focus);
}
.menu-drop-preview::after {
  content:"";
  position:absolute;
  z-index:2;
  top:-5px;
  left:0;
  width:11px;
  height:11px;
  border:2px solid var(--adam-card);
  border-radius:50%;
  background:var(--adam-primary);
}
.menu-drop-preview-bar {
  position:absolute;
  z-index:3;
  top:0;
  left:18px;
  box-sizing:border-box;
  display:flex;
  align-items:center;
  width:calc(100% - 26px);
  max-width:560px;
  min-height:38px;
  padding:5px 10px;
  border:1px solid var(--adam-primary);
  border-radius:8px;
  background:var(--adam-card);
  color:var(--adam-text);
  box-shadow:0 2px 8px rgba(15,23,42,.14);
  transform:translateY(-50%);
}
.menu-drop-preview-copy {
  display:grid;
  gap:1px;
  min-width:0;
}
.menu-drop-preview-position {
  overflow-wrap:anywhere;
  font-size:12px;
  line-height:1.25;
  color:var(--adam-primary);
}
.menu-drop-preview-level {
  overflow-wrap:anywhere;
  font-size:11px;
  line-height:1.25;
  color:var(--adam-text-3);
}
.menu-item-action {
  display:inline-grid;
  place-items:center;
  width:32px;
  height:32px;
  padding:0;
  border:1px solid transparent;
  border-radius:8px;
  cursor:pointer;
}
.menu-item-action .lucide-icon {
  width:18px;
  height:18px;
}
.menu-item-indent,
.menu-item-outdent {
  color:var(--adam-text-3);
}
.menu-item-remove {
  color:var(--adam-danger);
  background:rgba(229,57,53,.07);
}
.menu-item-action:focus-visible {
  outline:2px solid var(--adam-focus);
  outline-offset:2px;
}
.source-item:hover {
  border-color:var(--adam-primary);
  background:var(--adam-surface-3);
}
.source-item:active {
  background:var(--adam-border-2);
}
@media (max-width:768px){
  .menus-grid{
    display:flex !important;
    flex-direction:column;
    gap:16px !important;
  }
  .menus-structure,
  .menus-tools{ display:contents; }
  .menus-select-row{ order:1;margin-bottom:0 !important; }
  .menus-current-row{ order:2;margin-bottom:0 !important; }
  #menu-add-item-form{ order:3; }
  .menu-create-card{ order:4;margin-bottom:0 !important; }
  #menuItemsContainer,
  .menus-empty-state{ order:5; }
  .menus-save-row{ order:6;margin-top:0 !important; }
  .menu-item-bar{
    display:grid;
    grid-template-columns:auto minmax(0,1fr) auto;
    align-items:center;
    padding:8px;
  }
  .menu-item-label{
    white-space:normal;
    overflow-wrap:anywhere;
  }
  .menu-item-actions{
    grid-column:1 / -1;
    justify-content:flex-end;
    flex-wrap:wrap;
    min-width:0;
    gap:8px;
    margin-top:4px;
  }
  .menu-item-action{
    width:44px;
    height:44px;
    border-color:var(--adam-border);
    background:var(--adam-surface-2);
    border-radius:10px;
  }
  .menu-item-remove{
    border-color:rgba(229,57,53,.22);
    background:rgba(229,57,53,.09);
  }
  .menu-item-action .lucide-icon{
    width:20px;
    height:20px;
  }
  .menu-sortable .menu-sortable{ margin-left:12px !important; }
  .menu-item-edit-modal{ align-items:center;padding:12px; }
  .menu-item-edit-dialog{ max-height:calc(100vh - 24px);max-height:calc(100dvh - 24px);padding:18px;border-radius:14px; }
}
</style>
