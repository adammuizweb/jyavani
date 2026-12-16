<?php
declare(strict_types=1);

// /adiwira/admin/pages/?
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid] = adiwira_require_permission_scope($pdo, 'core.pages.read', false);
$readCondition = authorization_owner_scope_condition($pdo, $uid, 'core.pages.read', 'p.created_by', 'page_list_read');
if ($readCondition === null) adiwira_render_404();

// dukung query toast lama bila masih ada route lama yang kirim ?msg= / ?err=
$page_toasts = function_exists('adiwira_collect_query_toasts')
    ? adiwira_collect_query_toasts()
    : [];

// filter
$filter_status = (string)($_GET['status'] ?? '');
$filter_author = (string)($_GET['author'] ?? '');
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
$filter_author = preg_match('/\A[1-9][0-9]*\z/D', trim($filter_author)) === 1 ? trim($filter_author) : '';
$sortColumns = [
    'title' => 'p.title',
    'created' => 'p.created_at',
    'updated' => 'p.updated_at',
    'author' => "COALESCE(NULLIF(u.name, ''), NULLIF(u.username, ''), CAST(u.id AS CHAR))",
];
$sortDefaults = ['title' => 'asc', 'created' => 'desc', 'updated' => 'desc', 'author' => 'asc'];
$sort = strtolower(trim((string)($_GET['sort'] ?? 'created')));
$sortWasValid = isset($sortColumns[$sort]);
if (!$sortWasValid) $sort = 'created';
$direction = strtolower(trim((string)($_GET['direction'] ?? $sortDefaults[$sort])));
if (!$sortWasValid || !in_array($direction, ['asc', 'desc'], true)) $direction = $sortDefaults[$sort];
$sortDirectionSql = strtoupper($direction);

// pagination
$page_num = max(1, (int)($_GET['p'] ?? 1));
$per_page = 10;
$offset   = ($page_num - 1) * $per_page;

// base where
$where = ["p.is_deleted = 0", "p.type = 'page'"];
$where[] = '(' . $readCondition['sql'] . ')';
$params = $readCondition['params'];
$listContext = [
    'schema' => 1,
    'type' => 'page',
    'actor_id' => $uid,
    'page' => 'admin/pages/index',
    'filter_form_id' => 'pages-list-filter',
    'status' => $filter_status,
    'search' => $search,
    'author' => $filter_author,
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
$sortColumns = array_replace($sortColumns, content_list_date_columns($listContext));

// filter author
if ($filter_author !== '') {
    $aid = (int)$filter_author;
    if ($aid > 0) {
        $where[] = "p.created_by = :author_id";
        $params[':author_id'] = $aid;
    }
}

if ($filter_date_from !== '') {
    $where[] = $sortColumns['created'] . ' >= :date_from';
    $params[':date_from'] = $filter_date_from . ' 00:00:00';
}

if ($filter_date_to !== '') {
    $dateToExclusive = DateTimeImmutable::createFromFormat('!Y-m-d', $filter_date_to)->modify('+1 day')->format('Y-m-d');
    $where[] = $sortColumns['created'] . ' < :date_to_exclusive';
    $params[':date_to_exclusive'] = $dateToExclusive . ' 00:00:00';
}

// search
if ($search !== '') {
    $searchCondition = apply_filters('post_list_search_condition', '(p.title LIKE :search OR p.slug LIKE :search)', $listContext);
    if (!is_string($searchCondition) || trim($searchCondition) === '' || str_contains($searchCondition, ';')) {
        $searchCondition = '(p.title LIKE :search OR p.slug LIKE :search)';
    }
    $where[] = "({$searchCondition})";
    $params[':search'] = '%' . $search . '%';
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
    if (array_key_exists($summaryStatus, $postSummaryCounts)) {
        $postSummaryCounts[$summaryStatus] = $summaryCount;
    }
}

// total count
$count_sql = "SELECT COUNT(DISTINCT p.id) FROM posts p $listJoin WHERE $where_sql";
$countStmt = $pdo->prepare($count_sql);
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $per_page));

// data
$listSelect = apply_filters('post_list_select', '', $where_sql, $listContext);
if (!is_string($listSelect) || str_contains($listSelect, ';')) $listSelect = '';

$sql = "
SELECT
  p.id, p.title, p.slug, p.status, p.publish_at_utc, p.created_by AS owner_id,
  {$sortColumns['created']} AS created_at, {$sortColumns['updated']} AS updated_at,
  ({$statusExpression}) AS editor_status,
  u.id AS author_id,
  u.username AS author_username,
  COALESCE(NULLIF(u.name, ''), NULLIF(u.username, ''), CAST(u.id AS CHAR)) AS author_name
  $listSelect
FROM posts p
LEFT JOIN users u ON u.id = p.created_by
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
$pages_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

$readScope = user_permission_scope($pdo, $uid, 'core.pages.read');
$canCreate = user_can($pdo, $uid, 'core.pages.create');
$canUpdate = user_permission_scope($pdo, $uid, 'core.pages.update') !== null;
$canTrash = user_permission_scope($pdo, $uid, 'core.pages.trash') !== null;
$canPublish = user_permission_scope($pdo, $uid, 'core.pages.publish') !== null;
$canChangeOwner = user_permission_scope($pdo, $uid, 'core.pages.change_owner') !== null;
$canChangeDates = user_permission_scope($pdo, $uid, 'core.pages.change_dates') !== null;
$canOpenTrash = user_permission_scope($pdo, $uid, 'core.pages.restore') !== null
    || user_permission_scope($pdo, $uid, 'core.pages.purge') !== null;
$canBulk = $canUpdate || $canTrash || $canChangeOwner || $canChangeDates;

$filterAuthorsStmt = $pdo->prepare(
    "SELECT DISTINCT u.id, u.name, u.username
     FROM posts p
     JOIN users u ON u.id = p.created_by
     WHERE p.type = 'page' AND p.is_deleted = 0
       AND (" . $readCondition['sql'] . ")
     ORDER BY u.name ASC, u.username ASC"
);
$filterAuthorsStmt->execute($readCondition['params']);
$filterAuthors = $filterAuthorsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$authors = [];
if ($canChangeOwner) {
    $authorsStmt = $pdo->query("SELECT id, name, username FROM users WHERE is_deleted = 0 AND is_locked = 0 ORDER BY name ASC, username ASC");
    $authors = array_values(array_filter($authorsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [], static fn(array $author): bool =>
        user_can($pdo, $uid, 'core.pages.change_owner', ['owner_id' => (int)$author['id']])));
}

// base
$base = ADMIN_BASE_PATH;

$currentQuery = $_GET;
$currentQuery['page'] = 'admin/pages/index';
$normalizedListQuery = ['page' => 'admin/pages/index'];
if ($search !== '') $normalizedListQuery['q'] = $search;
if ($filter_status !== '') $normalizedListQuery['status'] = $filter_status;
if ($filter_author !== '') $normalizedListQuery['author'] = $filter_author;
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
    'page'      => 'admin/pages/add',
    'return_to' => $currentReturnTo,
]);

/** helper pagination */
if (!function_exists('build_pagination_items')) {
    function build_pagination_items(int $current, int $total, int $max_visible = 9): array {
        if ($total <= $max_visible) {
            return range(1, $total);
        }

        $items = [];
        $reserved = 6;
        $middle_slots = max(1, $max_visible - $reserved);

        $half = (int)floor($middle_slots / 2);
        $start = max(3, $current - $half);
        $end = min($total - 2, $current + $half);

        if ($start === 3) {
            $end = min($total - 2, $start + $middle_slots - 1);
        }
        if ($end === $total - 2) {
            $start = max(3, $end - $middle_slots + 1);
        }

        $items[] = 1;
        $items[] = 2;

        if ($start > 3) $items[] = '...';

        for ($i = $start; $i <= $end; $i++) {
            $items[] = $i;
        }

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
$activeFilterCount = ($filter_status !== '' ? 1 : 0) + ($filter_author !== '' ? 1 : 0)
    + ($filter_date_from !== '' || $filter_date_to !== '' ? 1 : 0);
$hasActiveQuery = $search !== '' || $activeFilterCount > 0;
$activeAuthorLabel = '';
foreach ($filterAuthors as $author) {
    if ((string)$author['id'] === $filter_author) {
        $activeAuthorLabel = (string)($author['name'] ?: ($author['username'] ?: $author['id']));
        break;
    }
}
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
$sortLabels = ['title' => __('Title'), 'created' => __('Created'), 'updated' => __('Updated'), 'author' => __('Author')];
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
        <h2 class="page-heading"><?=_e('Pages')?></h2>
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
        <?php if ($canCreate): ?>
          <a class="adam-button toolbar-add posts-toolbar-add" href="<?= htmlspecialchars($addHref, ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('plus') ?><span><?=_e('Add Page')?></span></a>
        <?php endif; ?>
        <?php if ($canOpenTrash): ?>
          <a class="adam-att toolbar-trash posts-toolbar-trash" href="<?= htmlspecialchars($base . '/?page=admin/bin/page/index', ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Trash'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('trash-2') ?><span class="posts-toolbar-trash-label"><?=_e('Trash')?></span></a>
        <?php endif; ?>
      </div>
    </div>

    <div class="posts-command-bar">
      <form method="get" class="toolbar-filter posts-filter-shell" id="pages-list-filter">
        <input type="hidden" name="page" value="admin/pages/index">
        <input type="hidden" name="sort" value="<?= htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="direction" value="<?= htmlspecialchars($direction, ENT_QUOTES, 'UTF-8') ?>">
        <div class="posts-search-control">
          <label class="sr-only" for="pages-search"><?=_e('Search')?></label>
          <input id="pages-search" type="search" name="q" placeholder="<?= _e('Search…') ?>" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" class="inp posts-search-input">
          <?php if ($search !== ''): ?><a class="posts-search-clear" href="<?= htmlspecialchars($filterUrlWithout('q'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Reset') . ' ' . __('Search'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Search'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('x') ?></a><?php endif; ?>
          <button type="submit" class="posts-search-submit" aria-label="<?= htmlspecialchars(__('Search'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Search'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('search') ?></button>
        </div>

        <details class="posts-filter-disclosure<?= $activeFilterCount > 0 ? ' has-active' : '' ?>">
          <summary class="posts-filter-trigger">
            <?= svg_ico('list-collapse') ?><span><?=_e('Filters')?></span>
            <?php if ($activeFilterCount > 0): ?><span class="posts-filter-count"><?= $activeFilterCount ?></span><?php endif; ?>
            <span class="posts-filter-chevron" aria-hidden="true"><?= svg_ico('chevron-down') ?></span>
          </summary>
          <div class="posts-filter-panel">
            <label class="posts-filter-field">
              <span><?=_e('Status')?></span>
              <select name="status" class="inp">
                <option value=""><?= _e('All Status') ?></option>
                <option value="draft" <?= $filter_status === 'draft' ? 'selected' : '' ?>><?=_e('Draft')?></option>
                <option value="published" <?= $filter_status === 'published' ? 'selected' : '' ?>><?=_e('Published')?></option>
                <option value="private" <?= $filter_status === 'private' ? 'selected' : '' ?>><?=_e('Private')?></option>
                <option value="scheduled" <?= $filter_status === 'scheduled' ? 'selected' : '' ?>><?=_e('Scheduled')?></option>
              </select>
            </label>
            <?php if ($readScope !== 'own'): ?>
              <label class="posts-filter-field">
                <span><?=_e('Author')?></span>
                <select name="author" class="inp">
                  <option value=""><?= _e('All Authors') ?></option>
                  <?php foreach ($filterAuthors as $a): $label = $a['name'] ?: ($a['username'] ?: $a['id']); ?>
                    <option value="<?= (int)$a['id'] ?>" <?= $filter_author === (string)$a['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            <?php endif; ?>
            <div class="posts-filter-divider" role="separator"></div>
            <div class="posts-filter-date-range">
              <span class="posts-filter-group-label"><?=_e('Created')?></span>
              <div class="posts-filter-date-fields">
                <label class="posts-filter-field">
                  <span><?=_e('Created from')?></span>
                  <input type="date" name="date_from" class="inp" value="<?= htmlspecialchars($filter_date_from, ENT_QUOTES, 'UTF-8') ?>">
                </label>
                <label class="posts-filter-field">
                  <span><?=_e('Created to')?></span>
                  <input type="date" name="date_to" class="inp" value="<?= htmlspecialchars($filter_date_to, ENT_QUOTES, 'UTF-8') ?>">
                </label>
              </div>
            </div>
            <div class="posts-filter-actions">
              <button type="submit" class="adam-button posts-filter-apply"><?= svg_ico('circle-check') ?><span><?=_e('Apply filters')?></span></button>
              <?php if ($hasActiveQuery): ?><a href="<?= htmlspecialchars($buildListUrl([], ['q', 'status', 'author', 'date_from', 'date_to', 'p']), ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle posts-filter-reset"><?= svg_ico('rotate-ccw') ?><span><?=_e('Reset')?></span></a><?php endif; ?>
            </div>
          </div>
        </details>
      </form>

      <?php if ($canBulk): ?>
        <form id="pagesBulkForm" class="posts-bulk-form" method="post" action="<?= htmlspecialchars($base . '/admin/pages/bulk_action.php', ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="return_to" value="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
          <div class="bulk-bar posts-bulk-bar">
            <select id="bulkActionPages" name="action" class="inp posts-bulk-action">
              <option value=""><?=_e('-- Bulk action --')?></option>
              <?php if ($canTrash): ?><option value="delete"><?= _e('Delete') ?></option><?php endif; ?>
              <?php if ($canUpdate): ?><option value="change_status"><?= _e('Change Status') ?></option><?php endif; ?>
              <?php if ($canChangeOwner): ?><option value="change_author"><?= _e('Change Author') ?></option><?php endif; ?>
              <?php if ($canChangeDates): ?><option value="change_date"><?= _e('Change Date') ?></option><?php endif; ?>
            </select>
            <button type="submit" class="adam-button posts-bulk-apply"><?= svg_ico('circle-check') ?><span><?= _e('Apply') ?></span></button>
            <div class="posts-bulk-end">
              <div class="cols-toggle">
                <button type="button" class="cols-toggle-btn" title="<?=_e('Columns')?>"><?= svg_ico('columns-2') ?></button>
                <div class="cols-dropdown">
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-status" checked> <?=_e('Status')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-created" checked> <?=_e('Created')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-updated"> <?=_e('Updated')?></label>
                  <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-author" checked> <?=_e('Author')?></label>
                </div>
              </div>
            </div>
          </div>
          <div id="bulkOptionsPanelPages" class="posts-bulk-options" hidden>
            <label id="bulkStatusOptionPages" class="posts-bulk-option" hidden>
              <span><?=_e('Status')?></span>
              <select id="bulkStatusPages" name="status" class="inp">
                <option value="draft"><?=_e('Draft')?></option>
                <?php if ($canPublish): ?><option value="published"><?=_e('Published')?></option><option value="private"><?=_e('Private')?></option><?php endif; ?>
              </select>
            </label>
            <?php if ($canChangeOwner): ?>
              <label id="bulkAuthorOptionPages" class="posts-bulk-option" hidden>
                <span><?=_e('Change Author')?></span>
                <select id="bulkAuthorPages" name="author_id" class="inp">
                  <option value=""><?= _e('-- Select Author --') ?></option>
                  <?php foreach ($authors as $a): $label = $a['name'] ?: ($a['username'] ?: $a['id']); ?>
                    <option value="<?= (int)$a['id'] ?>"><?= htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
            <?php endif; ?>
            <?php if ($canChangeDates): ?>
              <div id="bulkDatesPanelPages" class="posts-bulk-option posts-bulk-option--dates" hidden>
                <span><?=_e('Change Date')?></span>
                <div class="date-panel">
                  <label class="date-label"><?= _e('Created at') ?><input type="datetime-local" id="bulkCreatedAtPages" name="created_at" class="inp"></label>
                  <label class="date-label"><?= _e('Updated at') ?><input type="datetime-local" id="bulkUpdatedAtPages" name="updated_at" class="inp"></label>
                </div>
              </div>
            <?php endif; ?>
          </div>
        </form>
      <?php else: ?>
        <div class="content-list-display-controls posts-list-display-controls">
          <div class="cols-toggle">
            <button type="button" class="cols-toggle-btn" title="<?=_e('Columns')?>"><?= svg_ico('columns-2') ?></button>
            <div class="cols-dropdown">
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-status" checked> <?=_e('Status')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-created" checked> <?=_e('Created')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-updated"> <?=_e('Updated')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-author" checked> <?=_e('Author')?></label>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <div id="pagesListMetaRow" class="posts-list-meta-row" data-custom-sort="<?= $hasCustomSort ? '1' : '0' ?>"<?= !$hasCustomSort ? ' hidden' : '' ?>>
      <?php if ($canBulk): ?>
        <span id="bulkSelectionCount" class="bulk-selection-count posts-bulk-selection-count" role="status" aria-live="polite" hidden><span class="bsc-number">0</span><span class="bsc-label"><?= _e('Page Selected') ?></span></span>
      <?php endif; ?>
      <div class="posts-sort-control">
        <details class="posts-sort-disclosure">
          <summary class="posts-sort-summary">
            <?= svg_ico($direction === 'asc' ? 'arrow-up' : 'arrow-down') ?>
            <strong><?= htmlspecialchars($sortSummaryLabel, ENT_QUOTES, 'UTF-8') ?></strong>
            <button type="button" class="posts-sort-close" data-reset-url="<?= htmlspecialchars($sortResetUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Reset sorting'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset sorting'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('x') ?></button>
          </summary>
          <form method="get" class="posts-sort-panel">
            <input type="hidden" name="page" value="admin/pages/index">
            <?php if ($search !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_status !== ''): ?><input type="hidden" name="status" value="<?= htmlspecialchars($filter_status, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_author !== ''): ?><input type="hidden" name="author" value="<?= htmlspecialchars($filter_author, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_date_from !== ''): ?><input type="hidden" name="date_from" value="<?= htmlspecialchars($filter_date_from, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_date_to !== ''): ?><input type="hidden" name="date_to" value="<?= htmlspecialchars($filter_date_to, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <label class="posts-sort-field"><span><?=_e('Sort')?></span><select name="sort" class="inp">
              <?php foreach ($sortLabels as $sortKey => $sortLabel): ?><option value="<?= htmlspecialchars($sortKey, ENT_QUOTES, 'UTF-8') ?>"<?= $sort === $sortKey ? ' selected' : '' ?>><?= htmlspecialchars($sortLabel, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
            </select></label>
            <label class="posts-sort-field"><span><?=_e('Direction')?></span><select name="direction" class="inp">
              <option value="asc"<?= $direction === 'asc' ? ' selected' : '' ?>><?=_e('Ascending')?></option>
              <option value="desc"<?= $direction === 'desc' ? ' selected' : '' ?>><?=_e('Descending')?></option>
            </select></label>
            <div class="posts-sort-actions"><button type="submit" class="adam-button posts-sort-apply"><?=_e('Apply')?></button></div>
          </form>
        </details>
      </div>
    </div>

    <?php if ($activeFilterCount > 0): ?>
      <div class="posts-filter-chips" aria-label="<?= htmlspecialchars(__('Filters'), ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($filter_status !== ''): ?><a class="posts-filter-chip" href="<?= htmlspecialchars($filterUrlWithout('status'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Status'), ENT_QUOTES, 'UTF-8') ?>"><span><?=_e('Status')?>:</span><strong><?= htmlspecialchars(__(ucfirst($filter_status)), ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?></a><?php endif; ?>
        <?php if ($filter_author !== '' && $activeAuthorLabel !== ''): ?><a class="posts-filter-chip" href="<?= htmlspecialchars($filterUrlWithout('author'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Author'), ENT_QUOTES, 'UTF-8') ?>"><span><?=_e('Author')?>:</span><strong><?= htmlspecialchars($activeAuthorLabel, ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?></a><?php endif; ?>
        <?php if ($filter_date_from !== '' || $filter_date_to !== ''): ?><a class="posts-filter-chip" href="<?= htmlspecialchars($buildListUrl([], ['date_from', 'date_to', 'p']), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Created'), ENT_QUOTES, 'UTF-8') ?>"><span><?=_e('Created')?>:</span><strong><?= htmlspecialchars($filter_date_from !== '' ? $filter_date_from : '…', ENT_QUOTES, 'UTF-8') ?> – <?= htmlspecialchars($filter_date_to !== '' ? $filter_date_to : '…', ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?></a><?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

    <div class="adam-table-wrapper">
      <table class="adam-table" style="margin-top:.5rem;">
      <thead>
        <tr>
           <th class="th-narrow"><?php if ($canBulk): ?><input type="checkbox" id="selectAllPages" class="adam-choice" aria-label="<?= htmlspecialchars(__('Select all on page'), ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?></th>
           <?= $renderSortableHeader('title', 'Title') ?>
           <th class="col-status"><?=_e('Status')?></th>
           <?= $renderSortableHeader('created', 'Created', 'col-created') ?>
           <?= $renderSortableHeader('updated', 'Updated', 'col-updated col-hidden') ?>
           <?= $renderSortableHeader('author', 'Author', 'col-author') ?>
        </tr>
      </thead>
        <tbody>
          <?php if (empty($pages_list)): ?>
            <tr><td colspan="6" style="padding:1rem;"><?= _e('No pages found.') ?></td></tr>
          <?php else: ?>
            <?php foreach ($pages_list as $p): ?>
              <?php
                $pageOwnerId = (int)($p['owner_id'] ?? 0);
                $status = strtolower(trim((string)($p['editor_status'] ?? $p['status'] ?? 'unknown')));
                $canPublishPage = user_can($pdo, $uid, 'core.pages.publish', ['owner_id' => $pageOwnerId]);
                $canUpdatePage = user_can($pdo, $uid, 'core.pages.update', ['owner_id' => $pageOwnerId])
                    && ($status === 'draft' || $canPublishPage);
                $canTrashPage = user_can($pdo, $uid, 'core.pages.trash', ['owner_id' => $pageOwnerId]);
                $canSelectPage = $canTrashPage
                    || user_can($pdo, $uid, 'core.pages.update', ['owner_id' => $pageOwnerId])
                    || user_can($pdo, $uid, 'core.pages.change_owner', ['owner_id' => $pageOwnerId])
                    || user_can($pdo, $uid, 'core.pages.change_dates', ['owner_id' => $pageOwnerId]);
                $statusClass = in_array($status, ['published','draft','private','scheduled'], true) ? $status : 'unknown';

                $icons = [
                  'published' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M20 6L9 17l-5-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                  'draft'     => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M3 21v-3l11-11 3 3L6 21H3z" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                  'private'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><rect x="3" y="11" width="18" height="10" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M7 11V8a5 5 0 0 1 10 0v3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>',
                  'scheduled' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                  'unknown'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.4"/><path d="M9.5 9a2.5 2.5 0 1 1 5 1c0 1.5-1.5 1.75-1.5 2.5" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="17.2" r="0.6" fill="currentColor"/></svg>',
                ];
                $iconSvg = $icons[$statusClass] ?? $icons['unknown'];

                $titleHref = (function_exists('get_page_permalink') && !empty($p['slug']))
                    ? get_page_permalink($p)
                    : (($p['slug'] ?? '') !== '' ? '/' . rawurlencode((string)$p['slug']) . '/' : '#');

                $editHref = $base . '/?' . http_build_query([
                    'page'      => 'admin/pages/edit',
                    'id'        => (int)$p['id'],
                    'return_to' => $currentReturnTo,
                ]);
              ?>
              <tr class="adam-row">
                <td style="text-align:center;">
                  <?php if ($canBulk && $canSelectPage): ?><input type="checkbox" class="bulkCheckboxPage adam-choice" name="ids[]" value="<?= (int)$p['id'] ?>" form="pagesBulkForm"><?php else: ?>&mdash;<?php endif; ?>
                </td>

                <td>
                  <div class="title-wrap">
                    <?php
                      $titleHref = (function_exists('get_page_permalink') && !empty($p['slug']))
                          ? get_page_permalink($p)
                          : (($p['slug'] ?? '') !== '' ? '/' . rawurlencode((string)$p['slug']) . '/' : '#');

                      $editHref = $base . '/?' . http_build_query([
                          'page'      => 'admin/pages/edit',
                          'id'        => (int)$p['id'],
                          'return_to' => $currentReturnTo,
                      ]);
                      $extensionPublicUrl = function_exists('content_row_actions_public_url')
                        ? content_row_actions_public_url((string)$titleHref)
                        : null;
                    ?>
                    <a class="adam-link--full" href="<?= htmlspecialchars($titleHref, ENT_QUOTES, 'UTF-8') ?>"
                       title="<?= htmlspecialchars((string)($p['title'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>">
                       <?= htmlspecialchars((string)($p['title'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                     </a>
                     <?= apply_filters('post_list_title_after', '', $p) ?>
                     <?php
                       $contentRowActions = function_exists('content_row_actions_render')
                         ? content_row_actions_render($pdo, $p, [
                             'schema' => 1,
                             'content_type' => 'page',
                             'actor_id' => $uid,
                             'status' => $status,
                             'is_public' => $status === 'published' && $extensionPublicUrl !== null,
                             'public_url' => $extensionPublicUrl ?? '',
                             'return_to' => $currentReturnTo,
                             'can_update' => $canUpdatePage,
                             'can_delete' => $canTrashPage,
                           ])
                          : '';
                       $showCoreEdit = !$canUpdatePage || !function_exists('content_core_edit_action_visible')
                         || content_core_edit_action_visible($pdo, $p, [
                             'schema' => 1,
                             'content_type' => 'page',
                             'actor_id' => $uid,
                             'return_to' => $currentReturnTo,
                             'can_update' => $canUpdatePage,
                           ]);
                       $hasPrimaryAction = !$canUpdatePage || $showCoreEdit || $contentRowActions !== '';
                      ?>
                      <div class="row-actions">
                         <?php if ($canUpdatePage && $showCoreEdit): ?><a class="adam-ubah" href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('pen', '', ['class' => 'lucide-icon']) ?><?=_e('Edit')?></a><?php endif; ?>
                         <?php if (!$canUpdatePage): ?><a class="adam-ubah" href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>"><?=_e('View')?></a><?php endif; ?>
                        <?php if ($contentRowActions !== ''): ?><?php if (!$canUpdatePage || $showCoreEdit): ?><span class="muted-divider">|</span><?php endif; ?><?= $contentRowActions ?><?php endif; ?>
                        <?php if ($canTrashPage && $hasPrimaryAction): ?><span class="muted-divider">|</span><?php endif; ?>
                       <?php if ($canTrashPage): ?><button type="button"
                              class="adam-hapus js-page-delete"
                              data-id="<?= (int)$p['id'] ?>"
                              data-title="<?= htmlspecialchars((string)($p['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                              data-return-to="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
                        <?= svg_ico('trash-2', '', ['class' => 'lucide-icon']) ?><?=_e('Delete')?>
                      </button><?php endif; ?>
                    </div>
                  </div>
                </td>

                <td class="col-status">
                  <span class="adam-status <?= htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8') ?>"
                        role="status" aria-label="<?= htmlspecialchars(__(ucfirst($status)), ENT_QUOTES, 'UTF-8') ?>">
                    <span class="adam-status-icon"><?= $iconSvg ?></span>
                    <span class="adam-status-text"><?= htmlspecialchars(__(ucfirst($status)), ENT_QUOTES, 'UTF-8') ?></span>
                  </span>
                  <?php if ($status === 'scheduled'): ?><div class="field-note"><?= htmlspecialchars(app_display_datetime(app_utc_mysql_to_site($p['publish_at_utc'] ?? null)), ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                </td>

                <td class="col-created"><?= htmlspecialchars(format_date_ddmmyyyy_time_bracket($p['created_at']), ENT_QUOTES, 'UTF-8') ?></td>

                <td class="col-updated col-hidden"><?= htmlspecialchars(format_date_ddmmyyyy_time_bracket($p['updated_at']), ENT_QUOTES, 'UTF-8') ?></td>

                <td class="col-author">
                  <?php
                    $authorName = $p['author_name'] ?? '-';
                    $authorUsername = trim((string)($p['author_username'] ?? ''));
                    if ($authorUsername !== '') {
                      $authorHref = '/author/' . rawurlencode($authorUsername) . '/';
                      echo '<a class="adam-penulis" href="' . htmlspecialchars($authorHref, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars((string)$authorName, ENT_QUOTES, 'UTF-8') . '</a>';
                    } else {
                      echo htmlspecialchars((string)$authorName, ENT_QUOTES, 'UTF-8');
                    }
                  ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  <?php if ($pages > 1): ?>
    <nav class="adam-pagination" style="margin-top:1rem;">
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

  <form id="newnotif-pages-delete-form" method="post" action="<?= htmlspecialchars($base . '/admin/pages/delete.php', ENT_QUOTES, 'UTF-8') ?>" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="id" id="newnotif-pages-delete-id">
    <input type="hidden" name="return_to" id="newnotif-pages-delete-return-to" value="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
  </form>
</section>

<?php
if (!empty($page_toasts) && function_exists('adiwira_bootstrap_toasts_script')) {
    echo adiwira_bootstrap_toasts_script($page_toasts);
}
?>

<script>
(function(){
  const selectAll = document.getElementById('selectAllPages');
  const bulkForm = document.getElementById('pagesBulkForm');
  const bulkAction = document.getElementById('bulkActionPages');
  const bulkOptionsPanel = document.getElementById('bulkOptionsPanelPages');
  const bulkStatusOption = document.getElementById('bulkStatusOptionPages');
  const bulkStatus = document.getElementById('bulkStatusPages');
  const bulkAuthorOption = document.getElementById('bulkAuthorOptionPages');
  const bulkAuthor = document.getElementById('bulkAuthorPages');
  const bulkDatesPanel = document.getElementById('bulkDatesPanelPages');
  const bulkCreatedAt = document.getElementById('bulkCreatedAtPages');
  const bulkUpdatedAt = document.getElementById('bulkUpdatedAtPages');
  const deleteForm = document.getElementById('newnotif-pages-delete-form');
  const deleteIdInput = document.getElementById('newnotif-pages-delete-id');
  const deleteReturnTo = document.getElementById('newnotif-pages-delete-return-to');
  const bulkSelectionCount = document.getElementById('bulkSelectionCount');
  const pagesListMetaRow = document.getElementById('pagesListMetaRow');
  const postsFilterDisclosure = document.querySelector('.posts-filter-disclosure');
  const postsSortDisclosure = document.querySelector('.posts-sort-disclosure');
  const postsSortClose = document.querySelector('.posts-sort-close');

  function updateSelectionCount(){
    const checkboxes = Array.from(document.querySelectorAll('.bulkCheckboxPage'));
    const count = checkboxes.filter(function(checkbox){ return checkbox.checked; }).length;
    if (pagesListMetaRow) {
      const hasCustomSort = pagesListMetaRow.dataset.customSort === '1';
      pagesListMetaRow.hidden = !hasCustomSort && count === 0;
    }
    if (!bulkSelectionCount) return;
    if (selectAll) {
      selectAll.checked = checkboxes.length > 0 && count === checkboxes.length;
      selectAll.indeterminate = count > 0 && count < checkboxes.length;
    }
    const numEl = bulkSelectionCount.querySelector('.bsc-number');
    const labelEl = bulkSelectionCount.querySelector('.bsc-label');
    if (numEl) numEl.textContent = String(count);
    if (labelEl) labelEl.textContent = (count === 1 ? <?= json_encode(__('Page Selected')) ?> : <?= json_encode(__('Pages Selected')) ?>);
    bulkSelectionCount.hidden = (count === 0);
    if (count > 0) {
      bulkSelectionCount.classList.remove('is-pulse');
      void bulkSelectionCount.offsetWidth;
      bulkSelectionCount.classList.add('is-pulse');
    }
  }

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
    return Promise.resolve(window.confirm(opts.message || '<?=__('Continue this action?')?>'));
  }

  function toggleBulkExtras(){
    const v = bulkAction ? bulkAction.value : '';
    const options = [bulkStatusOption, bulkAuthorOption, bulkDatesPanel];
    options.forEach(function(option){ if (option) option.hidden = true; });
    const activeOption = v === 'change_status' ? bulkStatusOption
      : (v === 'change_author' ? bulkAuthorOption
      : (v === 'change_date' ? bulkDatesPanel : null));
    if (activeOption) activeOption.hidden = false;
    if (bulkOptionsPanel) bulkOptionsPanel.hidden = !activeOption;
  }

  function checkedCount(){
    return document.querySelectorAll('.bulkCheckboxPage:checked').length;
  }

  function getBulkSummary(){
    const action = bulkAction ? bulkAction.value : '';
    const count = checkedCount();

    if (!action) {
      return { ok:false, message: <?= json_encode(__('Select a bulk action first.')) ?> };
    }

    if (count < 1) {
      return { ok:false, message: <?= json_encode(__('Select at least one page.')) ?> };
    }

    if (action === 'delete') {
      return {
        ok: true,
        variant: 'danger',
        title: <?= json_encode(__('Delete selected pages')) ?>,
        message: <?= json_encode(__('')) ?> + count + <?= json_encode(__(' pages will be moved to trash. Continue?')) ?>,
        confirmText: <?= json_encode(__('Yes, delete')) ?>
      };
    }

    if (action === 'change_status') {
      const status = bulkStatus ? bulkStatus.value : 'draft';
      return {
        ok: true,
        variant: 'warning',
        title: <?= json_encode(__('Change page status')) ?>,
        message: <?= json_encode(__('Change status of ')) ?> + count + <?= json_encode(__(' pages to')) ?> + ' "' + status + '"?',
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    if (action === 'change_author') {
      const authorId = bulkAuthor ? bulkAuthor.value : '';
      const authorLabel = bulkAuthor && bulkAuthor.selectedIndex >= 0
        ? (bulkAuthor.options[bulkAuthor.selectedIndex].textContent || '').trim()
        : '';

      if (!authorId) {
        return { ok:false, message: <?= json_encode(__('Select an author first.')) ?> };
      }

      return {
        ok: true,
        variant: 'warning',
        title: <?= json_encode(__('Change page author')) ?>,
        message: <?= json_encode(__('Change author of ')) ?> + count + <?= json_encode(__(' pages to')) ?> + ' "' + authorLabel + '"?',
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    if (action === 'change_date') {
      const createdAt = bulkCreatedAt ? bulkCreatedAt.value : '';
      const updatedAt = bulkUpdatedAt ? bulkUpdatedAt.value : '';
      if (!createdAt && !updatedAt) {
        return { ok:false, message: <?= json_encode(__('Please enter at least one date.')) ?> };
      }
      return {
        ok: true,
        variant: 'warning',
        title: <?= json_encode(__('Change page date')) ?>,
        message: <?= json_encode(__('Change date of ')) ?> + count + <?= json_encode(__(' pages to')) ?> + ' ' + <?= json_encode(__('Created')) ?> + ': ' + (createdAt || '-') + ', ' + <?= json_encode(__('Updated')) ?> + ': ' + (updatedAt || '-') + ' ' + <?= json_encode(__('Continue?')) ?>,
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    return {
      ok: true,
      variant: 'warning',
      title: <?= json_encode(__('Confirm bulk action')) ?>,
      message: <?= json_encode(__('Execute action for ')) ?> + count + ' halaman?',
      confirmText: <?= json_encode(__('Proceed')) ?>
    };
  }

  if (selectAll) {
    selectAll.addEventListener('change', function(){
      const checked = !!this.checked;
      document.querySelectorAll('.bulkCheckboxPage').forEach(function(cb){
        cb.checked = checked;
      });
      updateSelectionCount();
    });
  }

  document.querySelectorAll('.bulkCheckboxPage').forEach(function(cb){
    cb.addEventListener('change', updateSelectionCount);
  });

  if (bulkAction) {
    bulkAction.addEventListener('change', toggleBulkExtras);
    toggleBulkExtras();
  }

  if (postsSortClose && postsSortDisclosure) {
    postsSortClose.addEventListener('click', function(event){
      event.preventDefault();
      event.stopPropagation();
      window.location.href = postsSortClose.dataset.resetUrl;
    });
    document.addEventListener('click', function(event){
      if (postsSortDisclosure.open && !postsSortDisclosure.contains(event.target)) {
        postsSortDisclosure.open = false;
      }
    });
    document.addEventListener('keydown', function(event){
      if (event.key === 'Escape' && postsSortDisclosure.open) {
        postsSortDisclosure.open = false;
        const summary = postsSortDisclosure.querySelector('.posts-sort-summary');
        if (summary) summary.focus();
      }
    });
  }
  if (postsFilterDisclosure) {
    document.addEventListener('click', function(event){
      if (postsFilterDisclosure.open && !postsFilterDisclosure.contains(event.target)) {
        postsFilterDisclosure.open = false;
      }
    });
    document.addEventListener('keydown', function(event){
      if (event.key === 'Escape' && postsFilterDisclosure.open) {
        postsFilterDisclosure.open = false;
        const summary = postsFilterDisclosure.querySelector('.posts-filter-trigger');
        if (summary) summary.focus();
      }
    });
  }

  updateSelectionCount();

  document.querySelectorAll('.js-page-delete').forEach(function(btn){
    btn.addEventListener('click', function(){
      const id = this.getAttribute('data-id') || '';
      const title = this.getAttribute('data-title') || '<?=__('this page')?>';
      const returnTo = this.getAttribute('data-return-to') || '';

      ask('danger', {
        title: <?= json_encode(__('Delete confirmation')) ?>,
        message: <?= json_encode(__('Delete page "')) ?> + title + <?= json_encode(__('"? Page will be moved to trash.')) ?>,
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
    const STORAGE_KEY = 'pages_columns';
    const mobileColumns = window.matchMedia('(max-width: 640px)');
    const defaultHiddenColumns = new Set(['col-updated']);
    const mobileDefaultHidden = new Set(['col-created', 'col-author']);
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
