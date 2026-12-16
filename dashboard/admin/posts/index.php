<?php
// /adiwira/admin/posts/?
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$uid] = adiwira_require_permission_scope($pdo, 'core.posts.read', false);
$readCondition = authorization_owner_scope_condition($pdo, $uid, 'core.posts.read', 'p.created_by', 'post_list_read');
if ($readCondition === null) adiwira_render_404();

// dukung query toast lama bila masih ada route lama yang kirim ?msg= / ?err=
$page_toasts = function_exists('adiwira_collect_query_toasts')
    ? adiwira_collect_query_toasts()
    : [];

$filter_status   = $_GET['status'] ?? '';
$filter_category = $_GET['category'] ?? '';
$filter_author   = trim((string)($_GET['author'] ?? ''));
$filter_date_from = trim((string)($_GET['date_from'] ?? ''));
$filter_date_to   = trim((string)($_GET['date_to'] ?? ''));
$search          = trim($_GET['q'] ?? '');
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
$filter_author = preg_match('/\A[1-9][0-9]*\z/D', $filter_author) === 1 ? $filter_author : '';
$sortColumns = [
    'title' => 'p.title',
    'created' => 'p.created_at',
    'updated' => 'p.updated_at',
    'author' => "COALESCE(NULLIF(u.name, ''), NULLIF(u.username, ''), CAST(u.id AS CHAR))",
];
$sortDefaults = ['title' => 'asc', 'created' => 'desc', 'updated' => 'desc', 'author' => 'asc'];
$sort = strtolower(trim((string)($_GET['sort'] ?? 'updated')));
$sortWasValid = isset($sortColumns[$sort]);
if (!$sortWasValid) $sort = 'updated';
$direction = strtolower(trim((string)($_GET['direction'] ?? $sortDefaults[$sort])));
if (!$sortWasValid || !in_array($direction, ['asc', 'desc'], true)) $direction = $sortDefaults[$sort];
$sortDirectionSql = strtoupper($direction);
if ((int)$filter_category > 0) {
    $filterCategoryStmt = $pdo->prepare('SELECT created_by FROM categories WHERE id = :id AND is_deleted = 0 LIMIT 1');
    $filterCategoryStmt->execute([':id' => (int)$filter_category]);
    $filterCategoryOwner = $filterCategoryStmt->fetchColumn();
    if ($filterCategoryOwner === false
        || !user_can($pdo, $uid, 'core.categories.read', ['owner_id' => (int)$filterCategoryOwner])) {
        $filter_category = '';
    }
}

$page_num = max(1, (int)($_GET['p'] ?? 1));
$per_page = 15;
$offset   = ($page_num - 1) * $per_page;

$where = ["p.is_deleted = 0", "p.type = 'article'"];
$where[] = '(' . $readCondition['sql'] . ')';
$params = $readCondition['params'];
$listContext = [
    'schema' => 1,
    'type' => 'article',
    'actor_id' => $uid,
    'page' => 'admin/posts/index',
    'filter_form_id' => 'posts-list-filter',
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

if ($filter_category !== '') {
    $where[] = "c.id = :category_id";
    $params[':category_id'] = $filter_category;
}

if ($filter_author !== '') {
    $where[] = 'p.created_by = :author_id';
    $params[':author_id'] = (int)$filter_author;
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
LEFT JOIN post_categories pc ON pc.post_id = p.id
LEFT JOIN categories c ON c.id = pc.category_id AND c.is_deleted = 0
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

$count_sql = "
SELECT COUNT(DISTINCT p.id)
FROM posts p
LEFT JOIN post_categories pc ON pc.post_id = p.id
LEFT JOIN categories c ON c.id = pc.category_id AND c.is_deleted = 0
$listJoin
WHERE $where_sql
";
$totalStmt = $pdo->prepare($count_sql);
$totalStmt->execute($params);
$total = (int)$totalStmt->fetchColumn();
$pages = max(1, (int)ceil($total / $per_page));

$listSelect = apply_filters('post_list_select', '', $where_sql, $listContext);
if (!is_string($listSelect) || str_contains($listSelect, ';')) $listSelect = '';

$sql = "
SELECT
  p.id, p.title, p.slug, p.status, p.publish_at_utc, p.created_by AS owner_id,
  {$sortColumns['created']} AS created_at, {$sortColumns['updated']} AS updated_at,
  ({$statusExpression}) AS editor_status,
  COALESCE(NULLIF(u.name, ''), NULLIF(u.username, ''), CAST(u.id AS CHAR)) AS created_by,
  u.username AS author_username,
  GROUP_CONCAT(DISTINCT c.name SEPARATOR ', ') AS categories,
  GROUP_CONCAT(DISTINCT c.id SEPARATOR ',') AS category_ids
  $listSelect
FROM posts p
LEFT JOIN post_categories pc ON pc.post_id = p.id
LEFT JOIN categories c ON c.id = pc.category_id AND c.is_deleted = 0
LEFT JOIN users u ON u.id = p.created_by
$listJoin
WHERE $where_sql
GROUP BY p.id
ORDER BY {$sortColumns[$sort]} {$sortDirectionSql}, p.id {$sortDirectionSql}
LIMIT :limit OFFSET :offset
";
$stmt = $pdo->prepare($sql);
foreach ($params as $key => $val) {
    $stmt->bindValue($key, $val);
}
$stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$posts = $stmt->fetchAll(PDO::FETCH_ASSOC);

$categoryReadCondition = authorization_owner_scope_condition($pdo, $uid, 'core.categories.read', 'categories.created_by', 'post_category_read');
$categoryWhere = $categoryReadCondition !== null ? ' AND (' . $categoryReadCondition['sql'] . ')' : ' AND 1=0';
$allCatsStmt = $pdo->prepare("SELECT id, slug, parent_id, name FROM categories WHERE is_deleted = 0 $categoryWhere");
$allCatsStmt->execute($categoryReadCondition['params'] ?? []);
$allCatsRows = $allCatsStmt->fetchAll(PDO::FETCH_ASSOC);
$catsMap = [];
foreach ($allCatsRows as $r) {
    $catsMap[(int)$r['id']] = [
        'slug' => $r['slug'],
        'parent_id' => $r['parent_id'] === null ? null : (int)$r['parent_id'],
        'name' => $r['name'],
    ];
}

$categoryPathCache = [];
function build_category_path(array $catsMap, int $catId, array &$cache) : ?string {
    if (isset($cache[$catId])) {
        return $cache[$catId];
    }

    if (!isset($catsMap[$catId])) {
        $cache[$catId] = null;
        return null;
    }

    $segments = [];
    $cur = $catId;
    $seen = [];
    while ($cur !== null && isset($catsMap[$cur]) && !in_array($cur, $seen, true)) {
        $seen[] = $cur;
        array_unshift($segments, $catsMap[$cur]['slug']);
        $cur = $catsMap[$cur]['parent_id'] ?? null;
    }

    if (empty($segments)) {
        $cache[$catId] = null;
        return null;
    }

    $path = implode('/', $segments);
    $cache[$catId] = $path;
    return $path;
}

if (!function_exists('cat_hue')) {
    function cat_hue(int $id): int {
        return ($id * 57) % 360;
    }
}

$catStmt = $pdo->prepare("SELECT id, name FROM categories WHERE is_deleted = 0 $categoryWhere ORDER BY name ASC");
$catStmt->execute($categoryReadCondition['params'] ?? []);
$categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);
$categoryLabelCache = [];
$categoryDisplayLabel = static function (int $catId) use ($catsMap, &$categoryLabelCache): string {
    if (isset($categoryLabelCache[$catId])) return $categoryLabelCache[$catId];
    $segments = [];
    $current = $catId;
    $seen = [];
    while ($current > 0 && isset($catsMap[$current]) && !isset($seen[$current])) {
        $seen[$current] = true;
        array_unshift($segments, (string)$catsMap[$current]['name']);
        $current = (int)($catsMap[$current]['parent_id'] ?? 0);
    }
    return $categoryLabelCache[$catId] = implode(' / ', $segments);
};
$categoryDisplayLabels = [];
$categoryLabelCounts = [];
foreach ($categories as $category) {
    $categoryId = (int)$category['id'];
    $categoryLabel = $categoryDisplayLabel($categoryId);
    $categoryDisplayLabels[$categoryId] = $categoryLabel;
    $categoryLabelCounts[$categoryLabel] = ($categoryLabelCounts[$categoryLabel] ?? 0) + 1;
}
foreach ($categoryDisplayLabels as $categoryId => $categoryLabel) {
    if (($categoryLabelCounts[$categoryLabel] ?? 0) > 1) {
        $categoryDisplayLabels[$categoryId] .= ' (#' . $categoryId . ')';
    }
}
usort($categories, static fn(array $left, array $right): int => strnatcasecmp(
    $categoryDisplayLabels[(int)$left['id']],
    $categoryDisplayLabels[(int)$right['id']]
));

$canChangeOwner = user_permission_scope($pdo, $uid, 'core.posts.change_owner') !== null;
$filterAuthorsStmt = $pdo->prepare(
    "SELECT DISTINCT u.id, u.name, u.username
     FROM posts p
     JOIN users u ON u.id = p.created_by AND u.is_deleted = 0
     WHERE p.type = 'article' AND p.is_deleted = 0
       AND (" . $readCondition['sql'] . ")
     ORDER BY u.name ASC, u.username ASC"
);
$filterAuthorsStmt->execute($readCondition['params']);
$filterAuthors = $filterAuthorsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$authorsStmt = $canChangeOwner ? $pdo->query("
    SELECT id, name, username
    FROM users
    WHERE is_deleted = 0
      AND is_locked = 0
    ORDER BY name ASC, username ASC
") : null;
$authors = $authorsStmt ? $authorsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

$base = ADMIN_BASE_PATH;
$_catPath = function_exists('get_category_path') ? get_category_path($pdo) : 'category';
$catBase = $_catPath !== '' ? '/' . $_catPath . '/' : '/';
$canCreate = user_can($pdo, $uid, 'core.posts.create');
$canUpdate = user_permission_scope($pdo, $uid, 'core.posts.update') !== null;
$canTrash = user_permission_scope($pdo, $uid, 'core.posts.trash') !== null;
$canPublish = user_permission_scope($pdo, $uid, 'core.posts.publish') !== null;
$canChangeDates = user_permission_scope($pdo, $uid, 'core.posts.change_dates') !== null;
$canBulk = $canUpdate || $canTrash || $canPublish || $canChangeOwner || $canChangeDates;
$canOpenTrash = user_permission_scope($pdo, $uid, 'core.posts.restore') !== null
    || user_permission_scope($pdo, $uid, 'core.posts.purge') !== null;

$normalizedListQuery = ['page' => 'admin/posts/index'];
if ($search !== '') $normalizedListQuery['q'] = $search;
if ($filter_status !== '') $normalizedListQuery['status'] = $filter_status;
if ($filter_category !== '') $normalizedListQuery['category'] = $filter_category;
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
    'page' => 'admin/posts/add',
    'return_to' => $currentReturnTo,
]);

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

    if ($start > 3) {
        $items[] = '...';
    }

    for ($i = $start; $i <= $end; $i++) {
        $items[] = $i;
    }

    if ($end < $total - 2) {
        $items[] = '...';
    }

    $items[] = $total - 1;
    $items[] = $total;

    while (count($items) > $max_visible) {
        for ($i = 0; $i < count($items); $i++) {
            if (is_int($items[$i]) && $items[$i] !== 1 && $items[$i] !== 2 && $items[$i] !== $total - 1 && $items[$i] !== $total) {
                array_splice($items, $i, 1);
                break;
            }
        }
    }

    return $items;
}

$paging_items = build_pagination_items($page_num, $pages, 9);
$activeFilterCount = ($filter_status !== '' ? 1 : 0) + ($filter_category !== '' ? 1 : 0)
    + ($filter_author !== '' ? 1 : 0)
    + ($filter_date_from !== '' || $filter_date_to !== '' ? 1 : 0);
$hasActiveQuery = $search !== '' || $activeFilterCount > 0;
$activeCategoryLabel = '';
foreach ($categories as $category) {
    if ((string)$category['id'] === (string)$filter_category) {
        $activeCategoryLabel = (string)$category['name'];
        break;
    }
}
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
    $icon = $active
        ? svg_ico($direction === 'desc' ? 'arrow-down' : 'arrow-up')
        : svg_ico('chevron-down');
    return '<th class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"' . $ariaSort . '>'
        . '<a class="posts-sort-link" href="' . htmlspecialchars($buildListUrl(['sort' => $key, 'direction' => $nextDirection], ['p']), ENT_QUOTES, 'UTF-8') . '"'
        . ' aria-label="' . htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8') . '">'
        . '<span>' . htmlspecialchars(__($label), ENT_QUOTES, 'UTF-8') . '</span><span class="posts-sort-icon" aria-hidden="true">' . $icon . '</span></a></th>';
};
$sortLabels = ['title' => __('Title'), 'created' => __('Created'), 'updated' => __('Updated'), 'author' => __('Author')];
$hasCustomSort = $sort !== 'updated' || $direction !== 'desc';
$sortResetUrl = $buildListUrl([], ['sort', 'direction', 'p']);
$sortSummaryLabel = $hasCustomSort
    ? __('Sort') . ': ' . $sortLabels[$sort] . ' ' . __($direction === 'asc' ? 'Ascending' : 'Descending')
    : __('Default order');
?>

<section class="adam-card posts-list-card">
  <div class="posts-toolbar">
    <div class="posts-toolbar-head">
      <div class="posts-toolbar-title">
        <h2 class="page-heading"><?=_e('Post')?></h2>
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
          <a class="adam-button toolbar-add posts-toolbar-add" href="<?= htmlspecialchars($addHref, ENT_QUOTES, 'UTF-8') ?>">
            <?= svg_ico('plus') ?><span><?=_e('New Article')?></span>
          </a>
        <?php endif; ?>
        <?php if ($canOpenTrash): ?>
          <a class="adam-att toolbar-trash posts-toolbar-trash" href="<?= htmlspecialchars($base . '/?page=admin/bin/article/index', ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Trash'), ENT_QUOTES, 'UTF-8') ?>">
            <?= svg_ico('trash-2') ?><span class="posts-toolbar-trash-label"><?=_e('Trash')?></span>
          </a>
        <?php endif; ?>
      </div>
    </div>

    <div class="posts-command-bar">
    <form method="get" class="toolbar-filter posts-filter-shell" id="posts-list-filter">
      <input type="hidden" name="page" value="admin/posts/index">
      <input type="hidden" name="sort" value="<?= htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="direction" value="<?= htmlspecialchars($direction, ENT_QUOTES, 'UTF-8') ?>">
      <div class="posts-search-control">
        <label class="sr-only" for="posts-search"><?=_e('Search')?></label>
        <input id="posts-search" type="search" name="q" placeholder="<?= _e('Search…') ?>" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" class="inp posts-search-input">
        <?php if ($search !== ''): ?>
          <a class="posts-search-clear" href="<?= htmlspecialchars($filterUrlWithout('q'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Reset') . ' ' . __('Search'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Search'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('x') ?></a>
        <?php endif; ?>
        <button type="submit" class="posts-search-submit" aria-label="<?= htmlspecialchars(__('Search'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Search'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('search') ?></button>
      </div>

      <details class="posts-filter-disclosure<?= $activeFilterCount > 0 ? ' has-active' : '' ?>">
        <summary class="posts-filter-trigger">
          <?= svg_ico('list-collapse') ?>
          <span><?=_e('Filters')?></span>
          <?php if ($activeFilterCount > 0): ?><span class="posts-filter-count"><?= $activeFilterCount ?></span><?php endif; ?>
          <span class="posts-filter-chevron" aria-hidden="true"><?= svg_ico('chevron-down') ?></span>
        </summary>
        <div class="posts-filter-panel">
          <label class="posts-filter-field">
            <span><?=_e('Status')?></span>
            <select name="status" class="inp">
              <option value=""><?= _e('All Status') ?></option>
              <option value="draft" <?= $filter_status==='draft'?'selected':'' ?>><?=_e('Draft')?></option>
              <option value="published" <?= $filter_status==='published'?'selected':'' ?>><?=_e('Published')?></option>
              <option value="private" <?= $filter_status==='private'?'selected':'' ?>><?=_e('Private')?></option>
              <option value="scheduled" <?= $filter_status==='scheduled'?'selected':'' ?>><?=_e('Scheduled')?></option>
            </select>
          </label>
          <label class="posts-filter-field">
            <span><?=_e('Category')?></span>
            <select name="category" class="inp">
              <option value=""><?= _e('All Categories') ?></option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= (int)$cat['id'] ?>" <?= $filter_category==$cat['id']?'selected':'' ?>><?= htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="posts-filter-field">
            <span><?=_e('Author')?></span>
            <select name="author" class="inp">
              <option value=""><?= _e('All Authors') ?></option>
              <?php foreach ($filterAuthors as $author):
                  $authorLabel = $author['name'] ?: ($author['username'] ?: $author['id']);
              ?>
                <option value="<?= (int)$author['id'] ?>" <?= $filter_author === (string)$author['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string)$authorLabel, ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </label>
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
            <?php if ($hasActiveQuery): ?><a href="<?= htmlspecialchars($buildListUrl([], ['q', 'status', 'category', 'author', 'date_from', 'date_to', 'p']), ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle posts-filter-reset"><?= svg_ico('rotate-ccw') ?><span><?=_e('Reset')?></span></a><?php endif; ?>
          </div>
        </div>
      </details>
    </form>

    <?php if ($canBulk): ?>
    <form id="bulkForm" class="posts-bulk-form" method="post" action="<?= htmlspecialchars($base . '/admin/posts/bulk_action.php', ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">

      <div class="bulk-bar posts-bulk-bar">
        <select id="bulkAction" name="action" class="inp posts-bulk-action">
          <option value=""><?=_e('-- Bulk action --')?></option>
          <?php if ($canTrash): ?><option value="delete"><?= _e('Delete') ?></option><?php endif; ?>
          <?php if ($canUpdate): ?><option value="change_status"><?= _e('Change Status') ?></option><?php endif; ?>
          <?php if ($canUpdate): ?><option value="change_categories"><?= _e('Manage Categories') ?></option><?php endif; ?>
          <?php if ($canChangeOwner): ?><option value="change_author"><?= _e('Change Author') ?></option><?php endif; ?>
          <?php if ($canChangeDates): ?><option value="change_date"><?= _e('Change Date') ?></option><?php endif; ?>
        </select>

        <button type="submit" class="adam-button posts-bulk-apply"><?= svg_ico('circle-check') ?><span><?= _e('Apply') ?></span></button>
        <div class="posts-bulk-end">
          <div class="cols-toggle">
            <button type="button" class="cols-toggle-btn" title="<?=_e('Columns')?>"><?= svg_ico('columns-2') ?></button>
            <div class="cols-dropdown">
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-status" checked> <?=_e('Status')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-categories" checked> <?=_e('Categories')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-created" checked> <?=_e('Created')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-updated"> <?=_e('Updated')?></label>
              <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-author" checked> <?=_e('Author')?></label>
            </div>
          </div>
        </div>
      </div>

      <div id="bulkOptionsPanel" class="posts-bulk-options" hidden>
        <label id="bulkStatusOption" class="posts-bulk-option" hidden>
          <span><?=_e('Status')?></span>
          <select id="bulkStatus" name="status" class="inp">
            <option value="draft"><?=_e('Draft')?></option>
            <?php if ($canPublish): ?><option value="published"><?=_e('Published')?></option>
            <option value="private"><?=_e('Private')?></option><?php endif; ?>
          </select>
        </label>

        <?php if ($canChangeOwner): ?>
        <label id="bulkAuthorOption" class="posts-bulk-option" hidden>
          <span><?=_e('Change Author')?></span>
          <select id="bulkAuthor" name="author_id" class="inp">
            <option value=""><?= _e('-- Select Author --') ?></option>
            <?php foreach ($authors as $a):
              $label = $a['name'] ?: ($a['username'] ?: $a['id']);
            ?>
              <option value="<?= (int)$a['id'] ?>"><?= htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php endif; ?>

        <div id="bulkCategoriesOption" class="posts-bulk-option posts-bulk-option--categories" hidden>
          <label>
            <span><?=_e('Manage Categories')?></span>
            <select id="bulkCatMode" name="cat_mode" class="inp" aria-describedby="bulkCatModeHelp">
              <option value="add"><?= _e('Add to articles') ?></option>
              <option value="remove"><?= _e('Remove from articles') ?></option>
              <option value="toggle"><?=_e('Invert per article')?></option>
            </select>
            <span id="bulkCatModeHelp" class="field-note"></span>
          </label>
          <div id="bulkCategoriesPanel" class="cat-panel">
            <?php foreach ($categories as $cat): ?>
              <label class="nested-label">
                <input type="checkbox" class="adam-choice" name="categories[]" value="<?= (int)$cat['id'] ?>">
                <?= htmlspecialchars($categoryDisplayLabels[(int)$cat['id']], ENT_QUOTES, 'UTF-8') ?>
              </label>
            <?php endforeach; ?>
          </div>
        </div>

        <?php if ($canChangeDates): ?>
        <div id="bulkDatesPanel" class="posts-bulk-option posts-bulk-option--dates" hidden>
          <span><?=_e('Change Date')?></span>
          <div class="date-panel">
            <label class="date-label">
              <?= _e('Created at') ?>
              <input type="datetime-local" id="bulkCreatedAt" name="created_at" class="inp">
            </label>
            <label class="date-label">
              <?= _e('Updated at') ?>
              <input type="datetime-local" id="bulkUpdatedAt" name="updated_at" class="inp">
            </label>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </form>
    <?php endif; ?>
    <?php if (!$canBulk): ?>
    <div class="content-list-display-controls posts-list-display-controls">
      <div class="cols-toggle">
        <button type="button" class="cols-toggle-btn" title="<?=_e('Columns')?>"><?= svg_ico('columns-2') ?></button>
        <div class="cols-dropdown">
          <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-status" checked> <?=_e('Status')?></label>
          <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-categories" checked> <?=_e('Categories')?></label>
          <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-created" checked> <?=_e('Created')?></label>
          <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-updated"> <?=_e('Updated')?></label>
          <label class="cols-opt"><input type="checkbox" class="adam-choice" data-col="col-author" checked> <?=_e('Author')?></label>
        </div>
      </div>
    </div>
    <?php endif; ?>
    </div>

    <div id="postsListMetaRow" class="posts-list-meta-row" data-custom-sort="<?= $hasCustomSort ? '1' : '0' ?>"<?= !$hasCustomSort ? ' hidden' : '' ?>>
      <?php if ($canBulk): ?>
        <span id="bulkSelectionCount" class="bulk-selection-count posts-bulk-selection-count" role="status" aria-live="polite" hidden>
          <span class="bsc-number">0</span>
          <span class="bsc-label"><?= _e('Post Selected') ?></span>
        </span>
      <?php endif; ?>

      <div class="posts-sort-control">
        <details class="posts-sort-disclosure">
          <summary class="posts-sort-summary">
            <?= svg_ico($direction === 'asc' ? 'arrow-up' : 'arrow-down') ?>
            <strong><?= htmlspecialchars($sortSummaryLabel, ENT_QUOTES, 'UTF-8') ?></strong>
            <button type="button" class="posts-sort-close" data-reset-url="<?= htmlspecialchars($sortResetUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(__('Reset sorting'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset sorting'), ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('x') ?></button>
          </summary>
          <form method="get" class="posts-sort-panel">
            <input type="hidden" name="page" value="admin/posts/index">
            <?php if ($search !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_status !== ''): ?><input type="hidden" name="status" value="<?= htmlspecialchars($filter_status, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <?php if ($filter_category !== ''): ?><input type="hidden" name="category" value="<?= htmlspecialchars((string)$filter_category, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
            <label class="posts-sort-field"><span><?=_e('Sort')?></span><select name="sort" class="inp">
              <?php foreach ($sortLabels as $sortKey => $sortLabel): ?><option value="<?= htmlspecialchars($sortKey, ENT_QUOTES, 'UTF-8') ?>"<?= $sort === $sortKey ? ' selected' : '' ?>><?= htmlspecialchars($sortLabel, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
            </select></label>
            <label class="posts-sort-field"><span><?=_e('Direction')?></span><select name="direction" class="inp">
              <option value="asc"<?= $direction === 'asc' ? ' selected' : '' ?>><?=_e('Ascending')?></option>
              <option value="desc"<?= $direction === 'desc' ? ' selected' : '' ?>><?=_e('Descending')?></option>
            </select></label>
            <div class="posts-sort-actions">
              <button type="submit" class="adam-button posts-sort-apply"><?=_e('Apply')?></button>
            </div>
          </form>
        </details>
      </div>
    </div>

    <?php if ($activeFilterCount > 0): ?>
      <div class="posts-filter-chips" aria-label="<?= htmlspecialchars(__('Filters'), ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($filter_status !== ''): ?>
          <a class="posts-filter-chip" href="<?= htmlspecialchars($filterUrlWithout('status'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Status'), ENT_QUOTES, 'UTF-8') ?>">
            <span><?=_e('Status')?>:</span><strong><?= htmlspecialchars(__(ucfirst($filter_status)), ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?>
          </a>
        <?php endif; ?>
        <?php if ($filter_category !== '' && $activeCategoryLabel !== ''): ?>
          <a class="posts-filter-chip" href="<?= htmlspecialchars($filterUrlWithout('category'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Category'), ENT_QUOTES, 'UTF-8') ?>">
            <span><?=_e('Category')?>:</span><strong><?= htmlspecialchars($activeCategoryLabel, ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?>
          </a>
        <?php endif; ?>
        <?php if ($filter_author !== '' && $activeAuthorLabel !== ''): ?>
          <a class="posts-filter-chip" href="<?= htmlspecialchars($filterUrlWithout('author'), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Author'), ENT_QUOTES, 'UTF-8') ?>">
            <span><?=_e('Author')?>:</span><strong><?= htmlspecialchars($activeAuthorLabel, ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?>
          </a>
        <?php endif; ?>
        <?php if ($filter_date_from !== '' || $filter_date_to !== ''): ?>
          <a class="posts-filter-chip" href="<?= htmlspecialchars($buildListUrl([], ['date_from', 'date_to', 'p']), ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars(__('Reset') . ' ' . __('Created'), ENT_QUOTES, 'UTF-8') ?>">
            <span><?=_e('Created')?>:</span><strong><?= htmlspecialchars($filter_date_from !== '' ? $filter_date_from : '…', ENT_QUOTES, 'UTF-8') ?> – <?= htmlspecialchars($filter_date_to !== '' ? $filter_date_to : '…', ENT_QUOTES, 'UTF-8') ?></strong><?= svg_ico('x') ?>
          </a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

    <div class="adam-table-wrapper">
      <table class="adam-table mt-8">
        <thead>
          <tr>
            <th class="th-narrow"><?php if ($canBulk): ?><input type="checkbox" id="selectAll" class="adam-choice" aria-label="<?= htmlspecialchars(__('Select all on page'), ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?></th>
            <?= $renderSortableHeader('title', 'Title') ?>
            <th class="col-status"><?=_e('Status')?></th>
            <th class="col-categories"><?= _e('Categories') ?></th>
            <?= $renderSortableHeader('created', 'Created', 'col-created') ?>
            <?= $renderSortableHeader('updated', 'Updated', 'col-updated col-hidden') ?>
            <?= $renderSortableHeader('author', 'Author', 'col-author') ?>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($posts)): ?>
            <tr><td class="empty-state" colspan="7"><?= _e('No articles found.') ?></td></tr>
          <?php else: ?>
            <?php foreach ($posts as $p): ?>
            <?php
              $postOwnerId = (int)($p['owner_id'] ?? 0);
              $status = strtolower(trim($p['editor_status'] ?? $p['status'] ?? 'unknown'));
              $canPublishPost = user_can($pdo, $uid, 'core.posts.publish', ['owner_id' => $postOwnerId]);
              $canUpdatePost = user_can($pdo, $uid, 'core.posts.update', ['owner_id' => $postOwnerId])
                && ($status === 'draft' || $canPublishPost);
              $canTrashPost = user_can($pdo, $uid, 'core.posts.trash', ['owner_id' => $postOwnerId]);
              $canChangeOwnerPost = user_can($pdo, $uid, 'core.posts.change_owner', ['owner_id' => $postOwnerId]);
              $canChangeDatesPost = user_can($pdo, $uid, 'core.posts.change_dates', ['owner_id' => $postOwnerId]);
              $canSelectPost = $canUpdatePost || $canTrashPost || $canChangeOwnerPost || $canChangeDatesPost;
              $statusClass = in_array($status, ['published','draft','private','scheduled'], true) ? $status : 'unknown';
              $icons = [
                'published' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M20 6L9 17l-5-5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'draft'     => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><path d="M3 21v-3l11-11 3 3L6 21H3z" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'private'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><rect x="3" y="11" width="18" height="10" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M7 11V8a5 5 0 0 1 10 0v3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>',
                'scheduled' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5"/><path d="M12 7v5l3 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>',
                'unknown'   => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.4"/><path d="M9.5 9a2.5 2.5 0 1 1 5 1c0 1.5-1.5 1.75-1.5 2.5" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="17.2" r="0.6" fill="currentColor"/></svg>',
              ];
              $iconSvg = $icons[$statusClass] ?? $icons['unknown'];

              $editHref = $base . '/?' . http_build_query([
                  'page' => 'admin/posts/edit',
                  'id' => (int)$p['id'],
                  'return_to' => $currentReturnTo,
              ]);
            ?>
            <tr class="adam-row">
              <td class="td-center">
                <?php if ($canBulk && $canSelectPost): ?><input type="checkbox" class="bulkCheckbox adam-choice" name="ids[]" value="<?= (int)$p['id'] ?>" form="bulkForm" data-can-delete="<?= $canTrashPost ? '1' : '0' ?>" data-can-update="<?= $canUpdatePost ? '1' : '0' ?>" data-can-author="<?= $canChangeOwnerPost ? '1' : '0' ?>" data-can-date="<?= $canChangeDatesPost ? '1' : '0' ?>"><?php else: ?>&mdash;<?php endif; ?>
              </td>

              <td>
                <div class="title-wrap">
                  <?php
                    $titleHref = (function_exists('get_post_permalink') && !empty($p['slug']))
                      ? get_post_permalink($p)
                      : (($p['slug'] ?? '') !== '' ? '/' . rawurlencode((string)$p['slug']) . '/' : '#');
                    $extensionPublicUrl = function_exists('content_row_actions_public_url')
                      ? content_row_actions_public_url((string)$titleHref)
                      : null;
                    $contentRowActions = function_exists('content_row_actions_render')
                      ? content_row_actions_render($pdo, $p, [
                          'schema' => 1,
                          'content_type' => 'article',
                          'actor_id' => $uid,
                          'status' => $status,
                          'is_public' => $status === 'published' && $extensionPublicUrl !== null,
                          'public_url' => $extensionPublicUrl ?? '',
                          'return_to' => $currentReturnTo,
                          'can_update' => $canUpdatePost,
                          'can_delete' => $canTrashPost,
                        ])
                      : '';
                    $showCoreEdit = !$canUpdatePost || !function_exists('content_core_edit_action_visible')
                      || content_core_edit_action_visible($pdo, $p, [
                          'schema' => 1,
                          'content_type' => 'article',
                          'actor_id' => $uid,
                          'return_to' => $currentReturnTo,
                          'can_update' => $canUpdatePost,
                        ]);
                    $hasPrimaryAction = !$canUpdatePost || $showCoreEdit || $contentRowActions !== '';
                  ?>
                  <a class="adam-link--full" href="<?= htmlspecialchars($titleHref, ENT_QUOTES, 'UTF-8') ?>"
                     title="<?= htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8') ?>">
                     <?= htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8') ?>
                  </a>
                  <?= apply_filters('post_list_title_after', '', $p) ?>
                   <div class="row-actions">
                       <?php if ($canUpdatePost && $showCoreEdit): ?><a class="adam-ubah" href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>"><?= svg_ico('pen', '', ['class' => 'lucide-icon']) ?><?=_e('Edit')?></a><?php endif; ?>
                       <?php if (!$canUpdatePost): ?><a class="adam-ubah" href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>"><?=_e('View')?></a><?php endif; ?>
                      <?php if ($contentRowActions !== ''): ?><?php if (!$canUpdatePost || $showCoreEdit): ?><span class="muted-divider">|</span><?php endif; ?><?= $contentRowActions ?><?php endif; ?>
                      <?php if ($canTrashPost && $hasPrimaryAction): ?><span class="muted-divider">|</span><?php endif; ?>
                     <?php if ($canTrashPost): ?><button type="button"
                            class="adam-hapus js-post-delete"
                            data-id="<?= (int)$p['id'] ?>"
                            data-title="<?= htmlspecialchars($p['title'], ENT_QUOTES, 'UTF-8') ?>"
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

              <td class="col-categories">
                <?php
                  if (!empty($p['category_ids'])) {
                    $catIds = array_filter(array_map('trim', explode(',', $p['category_ids'])));
                    $catLinks = [];
                    foreach ($catIds as $cidRaw) {
                      $cid = (int)$cidRaw;
                      $catName = $catsMap[$cid]['name'] ?? '';
                      $catPath = build_category_path($catsMap, $cid, $categoryPathCache);

                      if ($catPath !== null && $catPath !== '') {
                        $catHref = $catBase . implode('/', array_map('rawurlencode', explode('/', $catPath))) . '/';
                      } else {
                        $catHref = '/admin/categories/view.php?id=' . $cid;
                      }

                      $hue = cat_hue($cid);
                      $catLinks[] = '<a class="adam-category" href="' . htmlspecialchars($catHref, ENT_QUOTES, 'UTF-8') . '"'
                                  . ' style="--cat-h:' . (int)$hue . ';"'
                                  . ' title="' . htmlspecialchars($catName, ENT_QUOTES, 'UTF-8') . '">'
                                  . htmlspecialchars($catName, ENT_QUOTES, 'UTF-8') . '</a>';
                    }
                    echo implode(' ', $catLinks);
                  } else {
                    echo '<span class="adam-category-empty">-</span>';
                  }
                ?>
              </td>

              <td class="col-created"><?= htmlspecialchars(format_date_ddmmyyyy_time_bracket($p['created_at']), ENT_QUOTES, 'UTF-8') ?></td>

              <td class="col-updated col-hidden"><?= htmlspecialchars(format_date_ddmmyyyy_time_bracket($p['updated_at']), ENT_QUOTES, 'UTF-8') ?></td>

              <td class="col-author">
                <?php
                  $authorName = $p['created_by'] ?? '-';
                  $authorUsername = $p['author_username'] ?? '';
                  if ($authorUsername !== '') {
                    $authorHref = '/author/' . rawurlencode($authorUsername) . '/';
                    echo '<a class="adam-penulis" href="' . htmlspecialchars($authorHref, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8') . '</a>';
                  } else {
                    echo htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8');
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

  <?php if ($canTrash): ?><form id="newnotif-delete-form" method="post" action="<?= htmlspecialchars($base . '/admin/posts/delete.php', ENT_QUOTES, 'UTF-8') ?>" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="id" id="newnotif-delete-id">
    <input type="hidden" name="return_to" id="newnotif-delete-return-to" value="<?= htmlspecialchars($currentReturnTo, ENT_QUOTES, 'UTF-8') ?>">
  </form><?php endif; ?>
</section>

<?php
if (!empty($page_toasts) && function_exists('adiwira_bootstrap_toasts_script')) {
    echo adiwira_bootstrap_toasts_script($page_toasts);
}
?>

<script>
(function(){
  const selectAll = document.getElementById('selectAll');
  const bulkForm = document.getElementById('bulkForm');
  const bulkAction = document.getElementById('bulkAction');
  const bulkOptionsPanel = document.getElementById('bulkOptionsPanel');
  const bulkStatusOption = document.getElementById('bulkStatusOption');
  const bulkStatus = document.getElementById('bulkStatus');
  const bulkAuthorOption = document.getElementById('bulkAuthorOption');
  const bulkAuthor = document.getElementById('bulkAuthor');
  const bulkCategoriesOption = document.getElementById('bulkCategoriesOption');
  const bulkCatMode = document.getElementById('bulkCatMode');
  const bulkCatModeHelp = document.getElementById('bulkCatModeHelp');
  const bulkCategoriesPanel = document.getElementById('bulkCategoriesPanel');
  const bulkDatesPanel = document.getElementById('bulkDatesPanel');
  const bulkCreatedAt = document.getElementById('bulkCreatedAt');
  const bulkUpdatedAt = document.getElementById('bulkUpdatedAt');
  const bulkSelectionCount = document.getElementById('bulkSelectionCount');
  const postsListMetaRow = document.getElementById('postsListMetaRow');
  const postsFilterDisclosure = document.querySelector('.posts-filter-disclosure');
  const postsSortDisclosure = document.querySelector('.posts-sort-disclosure');
  const postsSortClose = document.querySelector('.posts-sort-close');
  const deleteForm = document.getElementById('newnotif-delete-form');
  const deleteIdInput = document.getElementById('newnotif-delete-id');
  const deleteReturnTo = document.getElementById('newnotif-delete-return-to');

  function updateSelectionCount(){
    const checkboxes = Array.from(document.querySelectorAll('.bulkCheckbox'));
    const eligible = checkboxes.filter(function(checkbox){ return !checkbox.disabled; });
    const count = checkboxes.filter(function(checkbox){ return checkbox.checked; }).length;
    if (postsListMetaRow) {
      const hasCustomSort = postsListMetaRow.dataset.customSort === '1';
      postsListMetaRow.hidden = !hasCustomSort && count === 0;
    }
    if (!bulkSelectionCount) return;
    if (selectAll) {
      selectAll.disabled = eligible.length === 0;
      selectAll.checked = eligible.length > 0 && count === eligible.length;
      selectAll.indeterminate = count > 0 && count < eligible.length;
    }
    const numEl = bulkSelectionCount.querySelector('.bsc-number');
    const labelEl = bulkSelectionCount.querySelector('.bsc-label');
    if (numEl) numEl.textContent = String(count);
    if (labelEl) labelEl.textContent = (count === 1 ? <?= json_encode(__('Post Selected')) ?> : <?= json_encode(__('Posts Selected')) ?>);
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
    return Promise.resolve(window.confirm(opts.message || '<?=__('Proceed with this action?')?>'));
  }

  function formatBulkMessage(template, count, labels){
    return template.replace('%1$d', String(count)).replace('%2$s', labels);
  }

  function updateBulkEligibility(){
    const action = bulkAction ? bulkAction.value : '';
    const permissionAttribute = action === 'delete' ? 'canDelete'
      : (action === 'change_status' || action === 'change_categories' ? 'canUpdate'
      : (action === 'change_author' ? 'canAuthor'
      : (action === 'change_date' ? 'canDate' : '')));
    document.querySelectorAll('.bulkCheckbox').forEach(function(checkbox){
      const eligible = !permissionAttribute || checkbox.dataset[permissionAttribute] === '1';
      checkbox.disabled = !eligible;
      if (!eligible) checkbox.checked = false;
    });
    updateSelectionCount();
  }

  function updateCategoryModeHelp(){
    if (!bulkCatModeHelp) return;
    const mode = bulkCatMode ? bulkCatMode.value : 'add';
    const messages = {
      add: <?= json_encode(__('Categories already assigned remain unchanged.')) ?>,
      remove: <?= json_encode(__('Only selected category assignments are removed; categories themselves are not deleted.')) ?>,
      toggle: <?= json_encode(__('For each article, existing assignments are removed and missing assignments are added.')) ?>
    };
    bulkCatModeHelp.textContent = messages[mode] || messages.add;
  }

  function toggleBulkExtras(){
    const v = bulkAction ? bulkAction.value : '';
    const options = [bulkStatusOption, bulkAuthorOption, bulkCategoriesOption, bulkDatesPanel];
    options.forEach(function(option){ if (option) option.hidden = true; });
    const activeOption = v === 'change_status' ? bulkStatusOption
      : (v === 'change_author' ? bulkAuthorOption
      : (v === 'change_categories' ? bulkCategoriesOption
      : (v === 'change_date' ? bulkDatesPanel : null)));
    if (activeOption) activeOption.hidden = false;
    if (bulkOptionsPanel) bulkOptionsPanel.hidden = !activeOption;
    updateBulkEligibility();
    updateCategoryModeHelp();
  }

  function checkedCount(){
    return document.querySelectorAll('.bulkCheckbox:checked').length;
  }

  function checkedCategoryLabels(){
    return Array.from(document.querySelectorAll('#bulkCategoriesPanel input[type="checkbox"]:checked'))
      .map(function(el){
        const label = el.closest('label');
        return label ? label.textContent.trim() : '';
      })
      .filter(Boolean);
  }

  function getBulkSummary(){
    const action = bulkAction ? bulkAction.value : '';
    const count = checkedCount();

    if (!action) {
      return { ok:false, message: <?= json_encode(__('Select a bulk action first.')) ?> };
    }

    if (count < 1) {
      return { ok:false, message: <?= json_encode(__('Select at least one article.')) ?> };
    }

    if (action === 'delete') {
      return {
        ok: true,
        variant: 'danger',
        title: <?= json_encode(__('Delete selected articles')) ?>,
        message: <?= json_encode(__('')) ?> + count + '<?=__(' articles will be moved to trash. Continue?')?>',
        confirmText: <?= json_encode(__('Yes, delete')) ?>
      };
    }

    if (action === 'change_status') {
      const status = bulkStatus ? bulkStatus.value : 'draft';
      return {
        ok: true,
        variant: 'warning',
        title: <?= json_encode(__('Change article status')) ?>,
        message: <?= json_encode(__('Change status of ')) ?> + count + '<?=__(' articles to')?> "' + status + '"?',
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    if (action === 'change_categories') {
      const mode = bulkCatMode ? bulkCatMode.value : 'add';
      const names = checkedCategoryLabels();
      if (!names.length) {
        return { ok:false, message: <?= json_encode(__('Select at least one category for bulk categories.')) ?> };
      }

      const labelText = names.length > 3
        ? names.slice(0, 3).join(', ') + ' ' + <?= json_encode(__('+%d more')) ?>.replace('%d', String(names.length - 3))
        : names.join(', ');
      const templates = {
        add: <?= json_encode(__('Add the selected categories to %1$d article(s): %2$s. Continue?')) ?>,
        remove: <?= json_encode(__('Remove the selected categories from %1$d article(s): %2$s. Continue?')) ?>,
        toggle: <?= json_encode(__('Invert each selected category per article for %1$d article(s): %2$s. Existing assignments will be removed and missing assignments added. Continue?')) ?>
      };

      return {
        ok: true,
        variant: 'warning',
        title: <?= json_encode(__('Manage article categories')) ?>,
        message: formatBulkMessage(templates[mode] || templates.add, count, labelText),
        confirmText: <?= json_encode(__('Yes, apply')) ?>
      };
    }

    if (action === 'change_author') {
      if (<?= json_encode(!$canChangeOwner) ?>) {
        return { ok:false, message: <?= json_encode(__('Access denied: only admin can change author.')) ?> };
      }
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
        title: <?= json_encode(__('Change article author')) ?>,
        message: <?= json_encode(__('Change author of ')) ?> + count + '<?=__(' articles to')?> "' + authorLabel + '"?',
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    if (action === 'change_date') {
      if (<?= json_encode(!$canChangeDates) ?>) {
        return { ok:false, message: <?= json_encode(__('Access denied: only admin can change date.')) ?> };
      }
      const createdAt = bulkCreatedAt ? bulkCreatedAt.value : '';
      const updatedAt = bulkUpdatedAt ? bulkUpdatedAt.value : '';
      if (!createdAt && !updatedAt) {
        return { ok:false, message: <?= json_encode(__('Please enter at least one date.')) ?> };
      }
      return {
        ok: true,
        variant: 'warning',
        title: <?= json_encode(__('Change article date')) ?>,
        message: <?= json_encode(__('Change date of ')) ?> + count + <?= json_encode(__(' articles to')) ?> + ' ' + <?= json_encode(__('Created')) ?> + ': ' + (createdAt || '-') + ', ' + <?= json_encode(__('Updated')) ?> + ': ' + (updatedAt || '-') + ' ' + <?= json_encode(__('Continue?')) ?>,
        confirmText: <?= json_encode(__('Yes, change')) ?>
      };
    }

    return {
      ok: true,
      variant: 'warning',
      title: <?= json_encode(__('Confirm bulk action')) ?>,
        message: <?= json_encode(__('Execute action for ')) ?> + count + '<?=__(' articles?')?>',
      confirmText: <?= json_encode(__('Proceed')) ?>
    };
  }

  if (selectAll) {
    selectAll.addEventListener('change', function(){
      const checked = !!this.checked;
      document.querySelectorAll('.bulkCheckbox').forEach(function(cb){
        if (!cb.disabled) cb.checked = checked;
      });
      updateSelectionCount();
    });
  }

  document.querySelectorAll('.bulkCheckbox').forEach(function(cb){
    cb.addEventListener('change', updateSelectionCount);
  });

  if (bulkAction) {
    bulkAction.addEventListener('change', toggleBulkExtras);
    toggleBulkExtras();
  }
  if (bulkCatMode) bulkCatMode.addEventListener('change', updateCategoryModeHelp);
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

  /* ── Column visibility toggle ── */
  (function(){
    const STORAGE_KEY = 'posts_columns';
    const mobileColumns = window.matchMedia('(max-width: 640px)');
    const defaultHiddenColumns = new Set(['col-updated']);
    const mobileDefaultHidden = new Set(['col-categories', 'col-created', 'col-author']);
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

    /* toggle dropdown */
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

    /* handle checkbox change */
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

  document.querySelectorAll('.js-post-delete').forEach(function(btn){
    btn.addEventListener('click', function(){
      const id = this.getAttribute('data-id') || '';
      const title = this.getAttribute('data-title') || '<?=__('this article')?>';
      const returnTo = this.getAttribute('data-return-to') || '';

      ask('danger', {
        title: <?= json_encode(__('Delete confirmation')) ?>,
        message: <?= json_encode(__('Delete article "')) ?> + title + '<?=__('"? Article will be moved to trash.')?>',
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
