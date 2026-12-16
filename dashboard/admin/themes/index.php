<?php
declare(strict_types=1);

// /adiwira/admin/themes/?
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid] = adiwira_require_permission_scope($pdo, 'core.theme_content.read', false);
$readCondition = authorization_owner_scope_condition($pdo, $uid, 'core.theme_content.read', 'p.created_by', 'theme_content_read');
if ($readCondition === null) adiwira_render_404();

$page_toasts = function_exists('adiwira_collect_query_toasts')
    ? adiwira_collect_query_toasts()
    : [];

$filter_status = (string)($_GET['status'] ?? '');
$filter_date_from = trim((string)($_GET['date_from'] ?? ''));
$filter_date_to = trim((string)($_GET['date_to'] ?? ''));
$search        = trim((string)($_GET['q'] ?? ''));
$normalizeFilterDate = static function (string $value): string {
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value)) return '';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date instanceof DateTimeImmutable
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value
        ? $value
        : '';
};
$filter_date_from = $normalizeFilterDate($filter_date_from);
$filter_date_to = $normalizeFilterDate($filter_date_to);
if ($filter_date_from !== '' && $filter_date_to !== '' && $filter_date_from > $filter_date_to) {
    [$filter_date_from, $filter_date_to] = [$filter_date_to, $filter_date_from];
}
$sortColumns = [
    'title' => 'p.title',
    'created' => 'p.created_at',
    'updated' => 'p.updated_at',
    'path' => 'cr.path',
];
$sortDefaults = ['title' => 'asc', 'created' => 'desc', 'updated' => 'desc', 'path' => 'asc'];
$sort = strtolower(trim((string)($_GET['sort'] ?? 'created')));
$sortWasValid = isset($sortColumns[$sort]);
if (!$sortWasValid) $sort = 'created';
$direction = strtolower(trim((string)($_GET['direction'] ?? $sortDefaults[$sort])));
if (!$sortWasValid || !in_array($direction, ['asc', 'desc'], true)) $direction = $sortDefaults[$sort];
$sortDirectionSql = strtoupper($direction);

$page_num = max(1, (int)($_GET['p'] ?? 1));
$per_page = 10;
$offset   = ($page_num - 1) * $per_page;

$where  = ["p.is_deleted = 0", "p.type = 'theme'"];
$where[] = '(' . $readCondition['sql'] . ')';
$params = $readCondition['params'];
$listContext = [
    'schema' => 1,
    'type' => 'theme',
    'actor_id' => $uid,
    'page' => 'admin/themes/index',
    'filter_form_id' => 'themes-list-filter',
    'status' => $filter_status,
    'search' => $search,
    'date_from' => $filter_date_from,
    'date_to' => $filter_date_to,
    'sort' => $sort,
    'direction' => $direction,
];
$extensionStatusExpression = apply_filters('post_list_status_expression', 'p.status', $listContext);
if (!is_string($extensionStatusExpression) || trim($extensionStatusExpression) === '' || str_contains($extensionStatusExpression, ';')) {
    $extensionStatusExpression = 'p.status';
}
$statusExpression = content_schedule_status_sql($extensionStatusExpression, 'p');

if ($search !== '') {
    $searchCondition = apply_filters('post_list_search_condition', '(p.title LIKE :search OR p.slug LIKE :search OR cr.path LIKE :search)', $listContext);
    if (!is_string($searchCondition) || trim($searchCondition) === '' || str_contains($searchCondition, ';')) {
        $searchCondition = '(p.title LIKE :search OR p.slug LIKE :search OR cr.path LIKE :search)';
    }
    $where[] = "({$searchCondition})";
    $params[':search'] = '%' . $search . '%';
}

if ($filter_date_from !== '') {
    $where[] = 'p.created_at >= :date_from';
    $params[':date_from'] = $filter_date_from . ' 00:00:00';
}

if ($filter_date_to !== '') {
    $dateToExclusive = DateTimeImmutable::createFromFormat('!Y-m-d', $filter_date_to)->modify('+1 day')->format('Y-m-d');
    $where[] = 'p.created_at < :date_to_exclusive';
    $params[':date_to_exclusive'] = $dateToExclusive . ' 00:00:00';
}

$summaryWhereSql = implode(' AND ', $where);
$summaryParams = $params;

if ($filter_status !== '') {
    $where[] = "({$statusExpression}) = :status";
    $params[':status'] = $filter_status;
}

$where_sql = implode(' AND ', $where);
$listJoin = apply_filters('post_list_join', '', $where_sql, $listContext);
if (!is_string($listJoin) || str_contains($listJoin, ';')) $listJoin = '';

$summarySql = "
SELECT ({$statusExpression}) AS summary_status, COUNT(DISTINCT p.id) AS summary_total
FROM posts p
LEFT JOIN content_routes cr ON cr.post_id = p.id AND cr.locale = '' AND cr.canonical_slot = 1
$listJoin
WHERE $summaryWhereSql
GROUP BY summary_status
";
$summaryStmt = $pdo->prepare($summarySql);
$summaryStmt->execute($summaryParams);
$postSummaryCounts = ['published' => 0, 'private' => 0, 'draft' => 0, 'scheduled' => 0];
$postSummaryTotal = 0;
foreach ($summaryStmt->fetchAll(PDO::FETCH_ASSOC) as $summaryRow) {
    $summaryStatus = strtolower(trim((string)($summaryRow['summary_status'] ?? '')));
    $summaryCount = (int)($summaryRow['summary_total'] ?? 0);
    $postSummaryTotal += $summaryCount;
    if (array_key_exists($summaryStatus, $postSummaryCounts)) $postSummaryCounts[$summaryStatus] = $summaryCount;
}

$count_sql = "SELECT COUNT(DISTINCT p.id) FROM posts p LEFT JOIN content_routes cr ON cr.post_id = p.id AND cr.locale = '' AND cr.canonical_slot = 1 $listJoin WHERE $where_sql";
$countStmt = $pdo->prepare($count_sql);
foreach ($params as $k => $v) {
    $countStmt->bindValue($k, $v);
}
$countStmt->execute();
$total = (int)$countStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $per_page));
$listSelect = apply_filters('post_list_select', '', $where_sql, $listContext);
if (!is_string($listSelect) || str_contains($listSelect, ';')) $listSelect = '';

$sql = "
  SELECT p.id, p.title, p.slug, p.slug AS internal_slug, p.status, p.publish_at_utc, ({$statusExpression}) AS editor_status,
    p.created_at, p.updated_at, p.created_by, cr.path AS public_path
    $listSelect
  FROM posts p
  LEFT JOIN content_routes cr ON cr.post_id = p.id AND cr.locale = '' AND cr.canonical_slot = 1
  $listJoin
  WHERE $where_sql
  ORDER BY {$sortColumns[$sort]} {$sortDirectionSql}, p.id {$sortDirectionSql}
  LIMIT :limit OFFSET :offset
";
$stmt = $pdo->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$themes = $stmt->fetchAll(PDO::FETCH_ASSOC);
$filteredThemes = apply_filters('post_list_rows', $themes, $listContext);
if (is_array($filteredThemes)) $themes = $filteredThemes;

$base = ADMIN_BASE_PATH;
$canCreate = user_can($pdo, $uid, 'core.theme_content.create');
$canBulkUpdate = user_permission_scope($pdo, $uid, 'core.theme_content.update') !== null
    && user_permission_scope($pdo, $uid, 'core.theme_content.publish') !== null;
$canBulkDelete = user_permission_scope($pdo, $uid, 'core.theme_content.delete') !== null;
$canBulk = $canBulkUpdate || $canBulkDelete;
$canOpenTrash = user_permission_scope($pdo, $uid, 'core.theme_content.restore') !== null
    || user_permission_scope($pdo, $uid, 'core.theme_content.purge') !== null;

$normalizedListQuery = ['page' => 'admin/themes/index'];
if ($search !== '') $normalizedListQuery['q'] = $search;
if ($filter_status !== '') $normalizedListQuery['status'] = $filter_status;
if ($filter_date_from !== '') $normalizedListQuery['date_from'] = $filter_date_from;
if ($filter_date_to !== '') $normalizedListQuery['date_to'] = $filter_date_to;
$normalizedListQuery['sort'] = $sort;
$normalizedListQuery['direction'] = $direction;
$buildListUrl = static function (array $changes = [], array $remove = []) use ($base, $normalizedListQuery): string {
    $query = array_replace($normalizedListQuery, $changes);
    foreach ($remove as $key) unset($query[$key]);
    return $base . '/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
};
$currentQuery = $normalizedListQuery;
if ($page_num > 1) $currentQuery['p'] = $page_num;
$currentReturnTo = $base . '/?' . http_build_query($currentQuery, '', '&', PHP_QUERY_RFC3986);

$addHref = $base . '/?' . http_build_query([
    'page'      => 'admin/themes/add',
    'return_to' => $currentReturnTo,
]);

if (!function_exists('build_pagination_items')) {
    function build_pagination_items(int $current, int $total, int $max_visible = 9): array {
        if ($total <= $max_visible) return range(1, $total);

        $items = [];
        $reserved = 6;
        $middle_slots = max(1, $max_visible - $reserved);
        $half = (int)floor($middle_slots / 2);

        $start = max(3, $current - $half);
        $end   = min($total - 2, $current + $half);

        if ($start === 3) $end = min($total - 2, $start + $middle_slots - 1);
        if ($end === $total - 2) $start = max(3, $end - $middle_slots + 1);

        $items[] = 1;
        $items[] = 2;
        if ($start > 3) $items[] = '...';
        for ($i = $start; $i <= $end; $i++) $items[] = $i;
        if ($end < $total - 2) $items[] = '...';
        $items[] = $total - 1;
        $items[] = $total;

        while (count($items) > $max_visible) {
            for ($i = 0; $i < count($items); $i++) {
                if (is_int($items[$i]) && !in_array($items[$i], [1, 2, $total - 1, $total], true)) {
                    array_splice($items, $i, 1);
                    break;
                }
            }
        }

        return $items;
    }
}
$paging_items = build_pagination_items($page_num, $pages, 9);
$activeFilterCount = ($filter_status !== '' ? 1 : 0) + ($filter_date_from !== '' || $filter_date_to !== '' ? 1 : 0);
$hasActiveQuery = $search !== '' || $activeFilterCount > 0;
$filterUrlWithout = static function (string $key) use ($buildListUrl): string {
    return $buildListUrl([], [$key, 'p']);
};
$statusFilterUrl = static function (string $status) use ($buildListUrl): string {
    return $status === ''
        ? $buildListUrl([], ['status', 'p'])
        : $buildListUrl(['status' => $status], ['p']);
};
$renderSortableHeader = static function (string $key, string $label, string $class = '') use ($sort, $direction, $sortDefaults, $buildListUrl): string {
    $active = $sort === $key;
    $nextDirection = $active && $direction === 'asc' ? 'desc' : ($active ? 'asc' : $sortDefaults[$key]);
    $ariaSort = $active ? ' aria-sort="' . ($direction === 'asc' ? 'ascending' : 'descending') . '"' : '';
    $classes = trim($class . ' posts-sortable' . ($active ? ' is-active' : ''));
    $actionLabel = sprintf(__('Sort by %s %s'), __($label), __($nextDirection === 'asc' ? 'Ascending' : 'Descending'));
    $icon = $active ? svg_ico($direction === 'desc' ? 'arrow-down' : 'arrow-up') : svg_ico('chevron-down');
    return '<th class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"' . $ariaSort . '>'
        . '<a class="posts-sort-link" href="' . htmlspecialchars($buildListUrl(['sort' => $key, 'direction' => $nextDirection], ['p']), ENT_QUOTES, 'UTF-8') . '"'
        . ' aria-label="' . htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8') . '">'
        . '<span>' . htmlspecialchars(__($label), ENT_QUOTES, 'UTF-8') . '</span><span class="posts-sort-icon" aria-hidden="true">' . $icon . '</span></a></th>';
};
$sortLabels = ['title' => __('Title'), 'created' => __('Created'), 'updated' => __('Updated'), 'path' => __('Public path')];
$hasCustomSort = $sort !== 'created' || $direction !== 'desc';
$sortResetUrl = $buildListUrl([], ['sort', 'direction', 'p']);
$sortSummaryLabel = $hasCustomSort
    ? __('Sort') . ': ' . $sortLabels[$sort] . ' ' . __($direction === 'asc' ? 'Ascending' : 'Descending')
    : __('Default order');
?>

<section class="adam-card posts-list-card">
  <div class="posts-toolbar">
    <div class="posts-toolbar-head">
      <div class="posts-toolbar-title">
        <h2 class="page-heading"><?=_e('Themes / Partials')?></h2>
        <div class="posts-toolbar-counts" aria-label="<?= htmlspecialchars(__('Status'), ENT_QUOTES, 'UTF-8') ?>">
          <?php if ($postSummaryTotal > 0): ?><a class="posts-toolbar-count posts-toolbar-count--total<?= $filter_status === '' ? ' is-active' : '' ?>" href="<?= htmlspecialchars($statusFilterUrl(''), ENT_QUOTES, 'UTF-8') ?>"<?= $filter_status === '' ? ' aria-current="page"' : '' ?> aria-label="<?= htmlspecialchars(__('Total') . ' ' . number_format($postSummaryTotal), ENT_QUOTES, 'UTF-8') ?>"><strong><?= number_format($postSummaryTotal) ?></strong><span><?=_e('Total')?></span></a><?php endif; ?>
          <?php if ($postSummaryCounts['published'] > 0): ?><a class="posts-toolbar-count posts-toolbar-count--published<?= $filter_status === 'published' ? ' is-active' : '' ?>" href="<?= htmlspecialchars($statusFilterUrl('published'), ENT_QUOTES, 'UTF-8') ?>"<?= $filter_status === 'published' ? ' aria-current="page"' : '' ?> aria-label="<?= htmlspecialchars(__('Published') . ' ' . number_format($postSummaryCounts['published']), ENT_QUOTES, 'UTF-8') ?>"><strong><?= number_format($postSummaryCounts['published']) ?></strong><span><?=_e('Published')?></span></a><?php endif; ?>
          <?php if ($postSummaryCounts['private'] > 0): ?><a class="posts-toolbar-count posts-toolbar-count--private<?= $filter_status === 'private' ? ' is-active' : '' ?>" href="<?= htmlspecialchars($statusFilterUrl('private'), ENT_QUOTES, 'UTF-8') ?>"<?= $filter_status === 'private' ? ' aria-current="page"' : '' ?> aria-label="<?= htmlspecialchars(__('Private') . ' ' . number_format($postSummaryCounts['private']), ENT_QUOTES, 'UTF-8') ?>"><strong><?= number_format($postSummaryCounts['private']) ?></strong><span><?=_e('Private')?></span></a><?php endif; ?>
          <?php if ($postSummaryCounts['draft'] > 0): ?><a class="posts-toolbar-count posts-toolbar-count--draft<?= $filter_status === 'draft' ? ' is-active' : '' ?>" href="<?= htmlspecialchars($statusFilterUrl('draft'), ENT_QUOTES, 'UTF-8') ?>"<?= $filter_status === 'draft' ? ' aria-current="page"' : '' ?> aria-label="<?= htmlspecialchars(__('Draft') . ' ' . number_format($postSummaryCounts['draft']), ENT_QUOTES, 'UTF-8') ?>"><strong><?= number_format($postSummaryCounts['draft']) ?></strong><span><?=_e('Draft')?></span></a><?php endif; ?>
          <?php if ($postSummaryCounts['scheduled'] > 0): ?><a class="posts-toolbar-count posts-toolbar-count--scheduled<?= $filter_status === 'scheduled' ? ' is-active' : '' ?>" href="<?= htmlspecialchars($statusFilterUrl('scheduled'), ENT_QUOTES, 'UTF-8') ?>"<?= $filter_status === 'scheduled' ? ' aria-current="page"' : '' ?> aria-label="<?= htmlspecialchars(__('Scheduled') . ' ' . number_format($postSummaryCounts['scheduled']), ENT_QUOTES, 'UTF-8') ?>"><strong><?= number_format($postSummaryCounts['scheduled']) ?></strong><span><?=_e('Scheduled')?></span></a><?php endif; ?>
        </div>
      </div>
      <div class="posts-toolbar-actions">
        <div class="posts-toolbar-extensions"><?php do_action('admin_content_list_filters', $listContext, $pdo); ?></div>
        <?php if ($canCreate): ?><a class="adam-button toolbar-add posts-toolbar-add" href="<?= htmlspecialchars($addHref, ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('plus') ?><span><?=_e('Add Theme Partial')?></span></a><?php endif; ?>
        <?php if ($canOpenTrash): ?><a class="adam-att toolbar-trash posts-toolbar-trash" href="<?= htmlspecialchars($base . '/?page=admin/bin/theme/index', ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Trash'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('trash-2') ?><span class="posts-toolbar-trash-label"><?=_e('Trash')?></span></a><?php endif; ?>
      </div>
    </div>

    <div class="posts-command-bar">
      <form method="get" class="toolbar-filter posts-filter-shell" id="themes-list-filter">
        <input type="hidden" name="page" value="admin/themes/index">
        <input type="hidden" name="sort" value="<?= htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="direction" value="<?= htmlspecialchars($direction, ENT_QUOTES, 'UTF-8') ?>">
        <div class="posts-search-control">
          <label class="sr-only" for="themes-search"><?=_e('Search')?></label>
          <input id="themes-search" type="search" name="q" placeholder="<?= _e('Search title, internal slug, or public path...') ?>" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" class="inp posts-search-input">
          <?php if ($search !== ''): ?><a class="posts-search-clear" href="<?= htmlspecialchars($filterUrlWithout('q'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Reset') . ' ' . __('Search'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Search'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('x') ?></a><?php endif; ?>
          <button type="submit" class="posts-search-submit" aria-label="<?= htmlspecialchars(__('Search'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Search'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('search') ?></button>
        </div>
        <details class="posts-filter-disclosure<?= $activeFilterCount > 0 ? ' has-active' : '' ?>">
          <summary class="posts-filter-trigger"><?= svg_ico('list-collapse') ?><span><?=_e('Filters')?></span><?php if ($activeFilterCount > 0): ?><span class="posts-filter-count"><?= $activeFilterCount ?></span><?php endif; ?><span class="posts-filter-chevron" aria-hidden="true"><?= svg_ico('chevron-down') ?></span></summary>
           <div class="posts-filter-panel">
            <label class="posts-filter-field">
              <span><?=_e('Status')?></span>
              <select name="status" class="inp">
                <option value=""><?= _e('-- All Status --') ?></option>
                <option value="draft" <?= $filter_status === 'draft' ? 'selected' : '' ?>><?=_e('Draft')?></option>
                <option value="published" <?= $filter_status === 'published' ? 'selected' : '' ?>><?=_e('Published')?></option>
                <option value="private" <?= $filter_status === 'private' ? 'selected' : '' ?>><?=_e('Private')?></option>
                <option value="scheduled" <?= $filter_status === 'scheduled' ? 'selected' : '' ?>><?=_e('Scheduled')?></option>
              </select>
            </label>
            <div class="posts-filter-divider" role="separator"></div>
            <div class="posts-filter-date-range">
              <span class="posts-filter-group-label"><?=_e('Created')?></span>
              <div class="posts-filter-date-fields">
                <label class="posts-filter-field"><span><?=_e('Created from')?></span><input type="date" name="date_from" class="inp" value="<?= htmlspecialchars($filter_date_from, ENT_QUOTES, 'UTF-8') ?>"></label>
                <label class="posts-filter-field"><span><?=_e('Created to')?></span><input type="date" name="date_to" class="inp" value="<?= htmlspecialchars($filter_date_to, ENT_QUOTES, 'UTF-8') ?>"></label>
              </div>
            </div>
            <div class="posts-filter-actions">
              <button type="submit" class="adam-button posts-filter-apply"><?= svg_ico('circle-check') ?><span><?=_e('Apply filters')?></span></button>
              <?php if ($hasActiveQuery): ?><a href="<?= htmlspecialchars($buildListUrl([], ['q', 'status', 'date_from', 'date_to', 'p']), ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle posts-filter-reset"><?= svg_ico('rotate-ccw') ?><span><?=_e('Reset')?></span></a><?php endif; ?>
            </div>
          </div>
        </details>
      </form>

      <?php if ($canBulk): ?>
        <form id="themesBulkForm" class="posts-bulk-form" method="post" action="<?= htmlspecialchars($base . '/admin/themes/bulk_action.php', ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="return_to" value="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
          <div class="bulk-bar posts-bulk-bar">
            <select id="bulkActionThemes" name="action" class="inp posts-bulk-action">
              <option value=""><?=_e('-- Bulk action --')?></option>
              <?php if ($canBulkDelete): ?><option value="delete"><?= _e('Delete') ?></option><?php endif; ?>
              <?php if ($canBulkUpdate): ?><option value="change_status"><?= _e('Change Status') ?></option><?php endif; ?>
            </select>
            <button type="submit" class="adam-button posts-bulk-apply"><?= svg_ico('circle-check') ?><span><?= _e('Apply') ?></span></button>
            <div class="posts-bulk-end">
              <div class="cols-toggle">
                <button type="button" class="cols-toggle-btn" title="<?=_e('Columns')?>"><?= svg_ico('columns-2') ?></button>
                <div class="cols-dropdown">
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-slug" checked> <?=_e('Internal slug')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-public-path" checked> <?=_e('Public path')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-status" checked> <?=_e('Status')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-created" checked> <?=_e('Created')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-updated"> <?=_e('Updated')?></label>
                </div>
              </div>
            </div>
          </div>
          <div id="bulkOptionsPanelThemes" class="posts-bulk-options" hidden>
            <label id="bulkStatusOptionThemes" class="posts-bulk-option" hidden>
              <span><?=_e('Status')?></span>
              <select id="bulkStatusThemes" name="status" class="inp">
                <option value="draft"><?=_e('Draft')?></option>
                <option value="published"><?=_e('Published')?></option>
                <option value="private"><?=_e('Private')?></option>
              </select>
            </label>
          </div>
        </form>
      <?php else: ?>
        <div class="content-list-display-controls posts-list-display-controls">
          <div class="cols-toggle">
            <button type="button" class="cols-toggle-btn" title="<?=_e('Columns')?>"><?= svg_ico('columns-2') ?></button>
            <div class="cols-dropdown">
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-slug" checked> <?=_e('Internal slug')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-public-path" checked> <?=_e('Public path')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-status" checked> <?=_e('Status')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-created" checked> <?=_e('Created')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-updated"> <?=_e('Updated')?></label>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <div id="themesListMetaRow" class="posts-list-meta-row" data-custom-sort="<?= $hasCustomSort ? '1' : '0' ?>"<?= !$hasCustomSort ? ' hidden' : '' ?>>
      <?php if ($canBulk): ?><span id="bulkSelectionCountThemes" class="bulk-selection-count posts-bulk-selection-count" role="status" aria-live="polite" hidden><span class="bsc-number">0</span><span class="bsc-label"><?=_e('Theme Selected')?></span></span><?php endif; ?>
      <div class="posts-sort-control">
        <details class="posts-sort-disclosure">
          <summary class="posts-sort-summary">
            <?= svg_ico($direction === 'asc' ? 'arrow-up' : 'arrow-down') ?>
            <strong><?= htmlspecialchars($sortSummaryLabel, ENT_QUOTES, 'UTF-8') ?></strong>
            <button type="button" class="posts-sort-close" data-reset-url="<?= htmlspecialchars($sortResetUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Reset sorting'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset sorting'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('x') ?></button>
          </summary>
          <form method="get" class="posts-sort-panel">
            <input type="hidden" name="page" value="admin/themes/index">
            <?php if ($search !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_status !== ''): ?><input type="hidden" name="status" value="<?= htmlspecialchars($filter_status, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_date_from !== ''): ?><input type="hidden" name="date_from" value="<?= htmlspecialchars($filter_date_from, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_date_to !== ''): ?><input type="hidden" name="date_to" value="<?= htmlspecialchars($filter_date_to, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <label class="posts-sort-field"><span><?=_e('Sort')?></span><select name="sort" class="inp"><?php foreach ($sortLabels as $sortKey => $sortLabel): ?><option value="<?= htmlspecialchars($sortKey, ENT_QUOTES, 'UTF-8') ?>"<?= $sort === $sortKey ? ' selected' : '' ?>><?= htmlspecialchars($sortLabel, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
            <label class="posts-sort-field"><span><?=_e('Direction')?></span><select name="direction" class="inp"><option value="asc"<?= $direction === 'asc' ? ' selected' : '' ?>><?=_e('Ascending')?></option><option value="desc"<?= $direction === 'desc' ? ' selected' : '' ?>><?=_e('Descending')?></option></select></label>
            <div class="posts-sort-actions"><button type="submit" class="adam-button posts-sort-apply"><?=_e('Apply')?></button></div>
          </form>
        </details>
      </div>
    </div>
    <?php if ($activeFilterCount > 0): ?>
      <div class="posts-filter-chips" aria-label="<?= htmlspecialchars(__('Filters'), ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($filter_status !== ''): ?><a class="posts-filter-chip" href="<?= htmlspecialchars($filterUrlWithout('status'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Status'), ENT_QUOTES, 'UTF-8') ?>"><span><?=_e('Status')?>:</span><strong><?= htmlspecialchars(__(ucfirst($filter_status)), ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?></a><?php endif; ?>
        <?php if ($filter_date_from !== '' || $filter_date_to !== ''): ?><a class="posts-filter-chip" href="<?= htmlspecialchars($buildListUrl([], ['date_from', 'date_to', 'p']), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Created'), ENT_QUOTES, 'UTF-8') ?>"><span><?=_e('Created')?>:</span><strong><?= htmlspecialchars($filter_date_from !== '' ? $filter_date_from : '…', ENT_QUOTES, 'UTF-8') ?> – <?= htmlspecialchars($filter_date_to !== '' ? $filter_date_to : '…', ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?></a><?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <div class="adam-table-wrapper">
    <table class="adam-table mt-8">
      <thead>
        <tr>
          <?php if ($canBulk): ?><th class="th-narrow"><input type="checkbox" id="selectAllThemes" class="adam-choice" aria-label="<?= htmlspecialchars(__('Select all on page'), ENT_QUOTES, 'UTF-8') ?>"></th><?php endif; ?>
          <?= $renderSortableHeader('title', 'Name') ?>
          <th class="col-slug"><?=_e('Internal slug')?></th>
          <?= $renderSortableHeader('path', 'Public path', 'col-public-path') ?>
          <th class="col-status"><?=_e('Status')?></th>
          <?= $renderSortableHeader('created', 'Created', 'col-created') ?>
          <?= $renderSortableHeader('updated', 'Updated', 'col-updated col-hidden') ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($themes)): ?>
          <tr class="empty-state"><td colspan="<?= $canBulk ? 7 : 6 ?>"><?=_e('No theme partials.')?></td></tr>
        <?php else: ?>
          <?php foreach ($themes as $t): ?>
            <?php
              $status = strtolower(trim((string)($t['editor_status'] ?? $t['status'] ?? 'unknown')));
              $statusClass = in_array($status, ['published','draft','private','scheduled'], true) ? $status : 'unknown';
              $ownerId = (int)($t['created_by'] ?? 0);
              $canUpdateTheme = user_can($pdo, $uid, 'core.theme_content.update', ['owner_id' => $ownerId])
                  && ($status === 'draft' || user_can($pdo, $uid, 'core.theme_content.publish', ['owner_id' => $ownerId]));
              $canDeleteTheme = user_can($pdo, $uid, 'core.theme_content.delete', ['owner_id' => $ownerId]);

              $icons = [
                'published' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M20 6L9 17l-5-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'draft'     => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M3 21v-3l11-11 3 3L6 21H3z" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'private'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><rect x="3" y="11" width="18" height="10" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M7 11V8a5 5 0 0 1 10 0v3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>',
                'scheduled' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'unknown'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.4"/><path d="M9.5 9a2.5 2.5 0 1 1 5 1c0 1.5-1.5 1.75-1.5 2.5" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="17.2" r="0.6" fill="currentColor"/></svg>',
              ];
              $iconSvg = $icons[$statusClass] ?? $icons['unknown'];

              $editHref = $base . '/?' . http_build_query([
                  'page'      => 'admin/themes/edit',
                  'id'        => (int)$t['id'],
                  'return_to' => $currentReturnTo,
              ]);
              $titleHref = trim((string)($t['display_permalink'] ?? ''));
              if ($titleHref === '') {
                  $titleHref = function_exists('get_post_permalink') ? get_post_permalink($t) : '/' . rawurlencode((string)$t['slug']) . '/';
              }
              $extensionPublicUrl = function_exists('content_row_actions_public_url')
                ? content_row_actions_public_url((string)$titleHref)
                : null;
              $contentRowActions = function_exists('content_row_actions_render')
                ? content_row_actions_render($pdo, $t, [
                    'schema' => 1,
                    'content_type' => 'theme',
                    'actor_id' => $uid,
                    'status' => $status,
                    'is_public' => $status === 'published' && $extensionPublicUrl !== null,
                    'public_url' => $extensionPublicUrl ?? '',
                    'return_to' => $currentReturnTo,
                    'can_update' => $canUpdateTheme,
                    'can_delete' => $canDeleteTheme,
                  ])
                : '';
              $showCoreEdit = !$canUpdateTheme || !function_exists('content_core_edit_action_visible')
                || content_core_edit_action_visible($pdo, $t, [
                    'schema' => 1,
                    'content_type' => 'theme',
                    'actor_id' => $uid,
                    'return_to' => $currentReturnTo,
                    'can_update' => $canUpdateTheme,
                  ]);
              $hasPrimaryAction = !$canUpdateTheme || $showCoreEdit || $contentRowActions !== '';
            ?>
            <tr class="adam-row">
              <?php if ($canBulk): ?>
                <td class="td-center">
                   <?php if ($canUpdateTheme || $canDeleteTheme): ?><input type="checkbox" class="bulkCheckboxTheme adam-choice" name="ids[]" value="<?= (int)$t['id'] ?>" form="themesBulkForm"><?php else: ?>&mdash;<?php endif; ?>
                </td>
              <?php endif; ?>

              <td>
                <div class="title-wrap">
                  <a class="adam-link--full" href="<?= htmlspecialchars($titleHref, ENT_QUOTES, 'UTF-8') ?>"
                     title="<?= htmlspecialchars((string)($t['title'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars((string)($t['title'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                  </a>
                  <?= apply_filters('post_list_title_after', '', $t) ?>
                   <div class="row-actions">
                      <?php if (!$canUpdateTheme || $showCoreEdit): ?><a class="adam-ubah" href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>"><?= $canUpdateTheme ? svg_ico('pen', '', ['class' => 'lucide-icon']) : '' ?><?= htmlspecialchars($canUpdateTheme ? __('Edit') : __('View'), ENT_QUOTES, 'UTF-8') ?></a><?php endif; ?>
                      <?php if ($contentRowActions !== ''): ?><?php if (!$canUpdateTheme || $showCoreEdit): ?><span class="muted-divider">|</span><?php endif; ?><?= $contentRowActions ?><?php endif; ?>
                      <?php if ($canDeleteTheme): ?>
                       <?php if ($hasPrimaryAction): ?><span class="muted-divider">|</span><?php endif; ?>
                      <button type="button"
                              class="adam-hapus js-theme-delete"
                              data-id="<?= (int)$t['id'] ?>"
                              data-title="<?= htmlspecialchars((string)($t['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                              data-return-to="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
                        <?= svg_ico('trash-2', '', ['class' => 'lucide-icon']) ?><?=_e('Delete')?>
                      </button>
                    <?php endif; ?>
                  </div>
                </div>
              </td>

              <td class="col-slug"><?= htmlspecialchars((string)($t['internal_slug'] ?? $t['slug'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
              <td class="col-public-path"><?= ($t['public_path'] ?? '') !== '' ? '<code>/' . htmlspecialchars((string)$t['public_path'], ENT_QUOTES, 'UTF-8') . '/</code>' : '<span class="adam-muted">' . __('Assignment only') . '</span>' ?></td>

              <td class="col-status">
                <span class="adam-status <?= htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8') ?>"
                      role="status"
                      aria-label="<?= htmlspecialchars(__(ucfirst($status)), ENT_QUOTES, 'UTF-8') ?>">
                  <span class="adam-status-icon"><?= $iconSvg ?></span>
                  <span class="adam-status-text"><?= htmlspecialchars(__(ucfirst($status)), ENT_QUOTES, 'UTF-8') ?></span>
                </span>
                <?php if ($status === 'scheduled'): ?><div class="field-note"><?= htmlspecialchars(app_display_datetime(app_utc_mysql_to_site($t['publish_at_utc'] ?? null)), ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
              </td>

              <td class="col-created"><?= htmlspecialchars(function_exists('format_date_ddmmyyyy_time_bracket') ? format_date_ddmmyyyy_time_bracket((string)$t['created_at']) : (string)$t['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
              <td class="col-updated col-hidden"><?= htmlspecialchars(function_exists('format_date_ddmmyyyy_time_bracket') ? format_date_ddmmyyyy_time_bracket((string)$t['updated_at']) : (string)$t['updated_at'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($pages > 1): ?>
    <nav class="adam-pagination pagination-wrap">
      <?php foreach ($paging_items as $item):
        if ($item === '...') {
          echo '<span class="dots">…</span> ';
          continue;
        }
        $i = (int)$item;
        $link = $buildListUrl(['p' => $i]);
      ?>
        <?php if ($i === $page_num): ?>
          <strong><?= $i ?></strong>
        <?php else: ?>
          <a href="<?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?>"><?= $i ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>

  <?php if ($canBulkDelete): ?>
    <form id="newnotif-theme-delete-form" method="post" action="<?= htmlspecialchars($base . '/admin/themes/delete.php', ENT_QUOTES, 'UTF-8') ?>" class="hide">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="id" id="newnotif-theme-delete-id">
      <input type="hidden" name="return_to" id="newnotif-theme-delete-return-to" value="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
    </form>
  <?php endif; ?>
</section>

<?php
if (!empty($page_toasts) && function_exists('adiwira_bootstrap_toasts_script')) {
    echo adiwira_bootstrap_toasts_script($page_toasts);
}
?>

<?php if ($canBulk): ?>
<script>
(function(){
  const selectAll = document.getElementById('selectAllThemes');
  const bulkForm = document.getElementById('themesBulkForm');
  const bulkAction = document.getElementById('bulkActionThemes');
  const bulkOptionsPanel = document.getElementById('bulkOptionsPanelThemes');
  const bulkStatusOption = document.getElementById('bulkStatusOptionThemes');
  const bulkStatus = document.getElementById('bulkStatusThemes');
  const bulkSelectionCount = document.getElementById('bulkSelectionCountThemes');
  const deleteForm = document.getElementById('newnotif-theme-delete-form');
  const deleteIdInput = document.getElementById('newnotif-theme-delete-id');
  const deleteReturnTo = document.getElementById('newnotif-theme-delete-return-to');
  const themesListMetaRow = document.getElementById('themesListMetaRow');

  function toast(type, message, title){
    if (window.NewNotifToast && typeof window.NewNotifToast.show === 'function') {
      window.NewNotifToast.show({ type: type, title: title, message: message });
      return;
    }
    alert(message);
  }

  function ask(variant, opts){
    if (window.NewNotifConfirm) {
      if (variant === 'danger' && typeof window.NewNotifConfirm.danger === 'function') {
        return window.NewNotifConfirm.danger(opts);
      }
      if (typeof window.NewNotifConfirm.warning === 'function') {
        return window.NewNotifConfirm.warning(opts);
      }
    }
    return Promise.resolve(window.confirm(opts.message || '<?=__('Proceed with this action?')?>'));
  }

  function toggleBulkExtras(){
    const v = bulkAction ? bulkAction.value : '';
    if (bulkStatusOption) bulkStatusOption.hidden = v !== 'change_status';
    if (bulkOptionsPanel) bulkOptionsPanel.hidden = v !== 'change_status';
  }

  function checkedCount(){
    return document.querySelectorAll('.bulkCheckboxTheme:checked').length;
  }

  function updateSelectionCount(){
    const checkboxes = Array.from(document.querySelectorAll('.bulkCheckboxTheme'));
    const count = checkboxes.filter(function(cb){ return cb.checked; }).length;
    if (themesListMetaRow) {
      const hasCustomSort = themesListMetaRow.dataset.customSort === '1';
      themesListMetaRow.hidden = !hasCustomSort && count === 0;
    }
    if (selectAll) {
      selectAll.checked = checkboxes.length > 0 && count === checkboxes.length;
      selectAll.indeterminate = count > 0 && count < checkboxes.length;
      selectAll.disabled = checkboxes.length === 0;
    }
    if (!bulkSelectionCount) return;
    const number = bulkSelectionCount.querySelector('.bsc-number');
    const label = bulkSelectionCount.querySelector('.bsc-label');
    if (number) number.textContent = String(count);
    if (label) label.textContent = count === 1 ? <?= json_encode(__('Theme Selected')) ?> : <?= json_encode(__('Themes Selected')) ?>;
    bulkSelectionCount.hidden = count === 0;
    if (count > 0) {
      bulkSelectionCount.classList.remove('is-pulse');
      void bulkSelectionCount.offsetWidth;
      bulkSelectionCount.classList.add('is-pulse');
    }
  }

  function getBulkSummary(){
    const action = bulkAction ? bulkAction.value : '';
    const count = checkedCount();

    if (!action) {
      return { ok:false, message: <?= json_encode(__('Select a bulk action first.')) ?> };
    }

    if (count < 1) {
      return { ok:false, message:'<?=__('Select at least one theme partial.')?>' };
    }

    if (action === 'delete') {
      return {
        ok: true,
        variant: 'danger',
        title: '<?=__('Delete selected theme partials')?>',
        message: <?= json_encode(__('')) ?> + count + '<?=__(' theme partials will be moved to trash. Continue?')?>',
        confirmText: <?= json_encode(__('Yes, delete')) ?>
      };
    }

    if (action === 'change_status') {
      const status = bulkStatus ? bulkStatus.value : 'draft';
      return {
        ok: true,
        variant: 'warning',
        title: '<?=__('Change theme partial status')?>',
        message: <?= json_encode(__('Change status of ')) ?> + count + '<?=__(' theme partials to')?> "' + status + '"?',
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    return {
      ok: true,
      variant: 'warning',
      title: <?= json_encode(__('Confirm bulk action')) ?>,
        message: <?= json_encode(__('Execute action for ')) ?> + count + '<?=__(' theme partials?')?>',
      confirmText: <?= json_encode(__('Proceed')) ?>
    };
  }

  if (selectAll) {
    selectAll.addEventListener('change', function(){
      const checked = !!this.checked;
      document.querySelectorAll('.bulkCheckboxTheme').forEach(function(cb){
        cb.checked = checked;
      });
      updateSelectionCount();
    });
  }

  document.querySelectorAll('.bulkCheckboxTheme').forEach(function(cb){
    cb.addEventListener('change', updateSelectionCount);
  });
  updateSelectionCount();

  if (bulkAction) {
    bulkAction.addEventListener('change', toggleBulkExtras);
    toggleBulkExtras();
  }

  document.querySelectorAll('.js-theme-delete').forEach(function(btn){
    btn.addEventListener('click', function(){
      const id = this.getAttribute('data-id') || '';
      const title = this.getAttribute('data-title') || '<?=__('this theme partial')?>';
      const returnTo = this.getAttribute('data-return-to') || '';

      ask('danger', {
        title: <?= json_encode(__('Delete confirmation')) ?>,
        message: '<?=__('Delete theme partial')?> "' + title + '"? <?=__('Item will be moved to trash.')?>',
        confirmText: <?= json_encode(__('Yes, delete')) ?>,
        cancelText: <?= json_encode(__('Cancel')) ?>
      }).then(function(ok){
        if (!ok) return;
        if (!deleteForm || !deleteIdInput) return;
        deleteIdInput.value = id;
        if (deleteReturnTo) deleteReturnTo.value = returnTo;
        deleteForm.submit();
      });
    });
  });

  /* ── Column visibility toggle ── */
  (function(){
    const STORAGE_KEY = 'themes_columns';
    const mobileColumns = window.matchMedia('(max-width: 640px)');
    const defaultHiddenColumns = new Set(['col-updated']);
    const mobileDefaultHidden = new Set(['col-slug', 'col-public-path', 'col-created', 'col-updated']);
    const toggleBtn = document.querySelector('.cols-toggle-btn');
    const dropdown = document.querySelector('.cols-dropdown');
    const checkboxes = dropdown ? dropdown.querySelectorAll('input[data-col]') : [];

    function loadColState(){
      try {
        const saved = localStorage.getItem(STORAGE_KEY);
        const state = saved ? JSON.parse(saved) : null;
        return state && typeof state === 'object' && !Array.isArray(state) ? state : null;
      } catch(e){ return null; }
    }

    function saveColState(state){
      try { localStorage.setItem(STORAGE_KEY, JSON.stringify(state)); }
      catch(e){}
    }

    function defaultColState(){
      const state = {};
      checkboxes.forEach(function(cb){
        const col = cb.getAttribute('data-col');
        state[col] = !defaultHiddenColumns.has(col) && !(mobileColumns.matches && mobileDefaultHidden.has(col));
      });
      return state;
    }

    function resolvedColState(){
      return Object.assign(defaultColState(), loadColState() || {});
    }

    function applyColState(state){
      checkboxes.forEach(function(cb){
        const col = cb.getAttribute('data-col');
        const hidden = state && state[col] === false;
        cb.checked = !hidden;
        document.querySelectorAll('.' + col).forEach(function(el){
          el.classList.toggle('col-hidden', hidden);
        });
      });
    }

    applyColState(resolvedColState());
    if (typeof mobileColumns.addEventListener === 'function') {
      mobileColumns.addEventListener('change', function(){
        applyColState(resolvedColState());
      });
    }

    if (toggleBtn && dropdown) {
      toggleBtn.addEventListener('click', function(e){
        e.stopPropagation();
        dropdown.classList.toggle('open');
      });
      document.addEventListener('click', function(){
        dropdown.classList.remove('open');
      });
      dropdown.addEventListener('click', function(e){
        e.stopPropagation();
      });
    }

    checkboxes.forEach(function(cb){
      cb.addEventListener('change', function(){
        var col = this.getAttribute('data-col');
        var hidden = !this.checked;
        document.querySelectorAll('.' + col).forEach(function(el){
          el.classList.toggle('col-hidden', hidden);
        });
        var state = loadColState() || {};
        state[col] = this.checked;
        saveColState(state);
      });
    });
  })();

  if (bulkForm) {
    let bulkConfirmed = false;

    bulkForm.addEventListener('submit', function(ev){
      if (bulkConfirmed) {
        bulkConfirmed = false;
        return;
      }

      ev.preventDefault();
      const summary = getBulkSummary();

      if (!summary.ok) {
        toast('error', summary.message, <?= json_encode(__('Bulk action failed')) ?>);
        return;
      }

      ask(summary.variant || 'warning', {
        title: summary.title,
        message: summary.message,
        confirmText: summary.confirmText || '<?=__('Continue')?>',
        cancelText: <?= json_encode(__('Cancel')) ?>
      }).then(function(ok){
        if (!ok) return;
        bulkConfirmed = true;
        bulkForm.submit();
      });
    });
  }
})();
</script>
<?php endif; ?>
<script>
(function(){
  const filterDisclosure = document.querySelector('.posts-filter-disclosure');
  const sortDisclosure = document.querySelector('.posts-sort-disclosure');
  const sortReset = document.querySelector('.posts-sort-close');

  if (sortReset && sortDisclosure) {
    sortReset.addEventListener('click', function(event){
      event.preventDefault();
      event.stopPropagation();
      window.location.href = sortReset.dataset.resetUrl;
    });
    document.addEventListener('click', function(event){
      if (sortDisclosure.open && !sortDisclosure.contains(event.target)) sortDisclosure.open = false;
    });
    document.addEventListener('keydown', function(event){
      if (event.key === 'Escape' && sortDisclosure.open) {
        sortDisclosure.open = false;
        const summary = sortDisclosure.querySelector('.posts-sort-summary');
        if (summary) summary.focus();
      }
    });
  }

  if (filterDisclosure) {
    document.addEventListener('click', function(event){
      if (filterDisclosure.open && !filterDisclosure.contains(event.target)) filterDisclosure.open = false;
    });
    document.addEventListener('keydown', function(event){
      if (event.key === 'Escape' && filterDisclosure.open) {
        filterDisclosure.open = false;
        const summary = filterDisclosure.querySelector('.posts-filter-trigger');
        if (summary) summary.focus();
      }
    });
  }
})();
</script>
