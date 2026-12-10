<?php
declare(strict_types=1);

// /adiwira/admin/posts/bulk_action.php
if (!defined('DASHBOARD_CONTEXT')) {
    define('DASHBOARD_CONTEXT', true);
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';
require_once __DIR__ . '/../bin/_undo.php';

adiwira_cosmetic_404_on_direct_open();

[$uid] = adiwira_require_login($pdo, true);

if (!function_exists('is_ajax_request')) {
    function is_ajax_request(): bool {
        $xrw = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return ($xrw === 'xmlhttprequest') || (strpos($accept, 'application/json') !== false);
    }
}

$defaultReturnTo = ADMIN_BASE_PATH . '/?page=admin/posts/index';
$returnTo = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_POST['return_to'] ?? ''), $defaultReturnTo)
    : $defaultReturnTo;

if (!function_exists('respond')) {
    function respond(bool $ok, string $message = '', int $httpCode = 200, array $extra = [], ?string $redirect = null): void {
        $redirect = $redirect ?: ADMIN_BASE_PATH . '/?page=admin/posts/index';

        if (is_ajax_request()) {
            http_response_code($httpCode);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array_merge([
                'ok' => $ok,
                'message' => $message,
                'redirect' => $redirect,
            ], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        adiwira_redirect_with_flash($redirect, $ok ? 'success' : 'error', $message, 302, $extra);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(false, __('Method Not Allowed'), 405, [], $returnTo);
}

if (!function_exists('parse_datetime_local')) {
    function parse_datetime_local(string $value): ?DateTimeImmutable {
        return app_parse_site_datetime_local($value);
    }
}

$token = (string)($_POST['csrf_token'] ?? '');
if (!adiwira_csrf_validate($token)) {
    respond(false, __('Invalid CSRF token.'), 419, [], $returnTo);
}

$ids = $_POST['ids'] ?? [];
if (!is_array($ids) || empty($ids)) {
    respond(false, __('No articles selected.'), 400, [], $returnTo);
}

$ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));
sort($ids, SORT_NUMERIC);
if (empty($ids)) {
    respond(false, __('Invalid article ID.'), 400, [], $returnTo);
}
if (count($ids) > 100) {
    respond(false, __('You can select up to 100 items at a time.'), 400, [], $returnTo);
}

$action = (string)($_POST['action'] ?? '');
if ($action === '') {
    respond(false, __('Unknown bulk action.'), 400, [], $returnTo);
}
$requiredPermission = match ($action) {
    'delete' => 'core.posts.trash',
    'change_status', 'change_categories' => 'core.posts.update',
    'change_author' => 'core.posts.change_owner',
    'change_date' => 'core.posts.change_dates',
    default => '',
};
if ($requiredPermission === '' || user_permission_scope($pdo, $uid, $requiredPermission) === null) {
    respond(false, __('Access denied.'), 403, [], $returnTo);
}

$publicationEvents = [];
try {
    $pdo->beginTransaction();
    if (!authorization_lock_actor_permissions($pdo, $uid)) {
        $pdo->rollBack();
        respond(false, __('Access denied.'), 403, [], $returnTo);
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $selectedStmt = $pdo->prepare("SELECT id, title, status, status_revision, publish_at_utc, created_by, created_at, updated_at FROM posts WHERE id IN ($in) AND type = 'article' AND is_deleted = 0 FOR UPDATE");
    $selectedStmt->execute($ids);
    $selectedPosts = $selectedStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (count($selectedPosts) !== count($ids)) {
        $pdo->rollBack();
        respond(false, __('Article not found.'), 404, [], $returnTo);
    }
    $rawStatusesById = [];
    $statusRevisionsById = [];
    $publishAtById = [];
    if ($action === 'change_status') {
        foreach ($selectedPosts as $selectedPost) {
            $rawStatusesById[(int)$selectedPost['id']] = (string)$selectedPost['status'];
            $statusRevisionsById[(int)$selectedPost['id']] = (int)$selectedPost['status_revision'];
            $publishAtById[(int)$selectedPost['id']] = $selectedPost['publish_at_utc'] ?? null;
        }
        ksort($rawStatusesById, SORT_NUMERIC);
    }
    $statusUndoEligible = $action === 'change_status';
    if (!authorization_lock_owner_contexts($pdo, array_column($selectedPosts, 'created_by'))) {
        $pdo->rollBack();
        respond(false, __('Access denied.'), 403, [], $returnTo);
    }
    foreach ($selectedPosts as &$selectedPost) {
        $editorStatus = apply_filters('admin_post_editor_status', (string)($selectedPost['status'] ?? 'draft'), $selectedPost, $pdo);
        if (!is_string($editorStatus) || !in_array($editorStatus, ['draft', 'published', 'private'], true)) {
            throw new DomainException('Post editor status is invalid.');
        }
        $selectedPost['stored_status'] = (string)$selectedPost['status'];
        $selectedPost['status'] = $editorStatus;
        $editorStatus = content_schedule_editor_status($editorStatus, $selectedPost);
        $selectedPost['editor_status'] = $editorStatus;
        if ($statusUndoEligible && $editorStatus !== $rawStatusesById[(int)$selectedPost['id']]) {
            $statusUndoEligible = false;
        }
        if (!empty($selectedPost['publish_at_utc'])) $statusUndoEligible = false;
    }
    unset($selectedPost);
    $selectedById = [];
    foreach ($selectedPosts as $selectedPost) $selectedById[(int)$selectedPost['id']] = $selectedPost;
    $operationId = audit_log_operation_id();
    foreach ($selectedPosts as $selectedPost) {
        if (!user_can($pdo, $uid, $requiredPermission, ['owner_id' => (int)($selectedPost['created_by'] ?? 0)])) {
            $pdo->rollBack();
            respond(false, __('Access denied.'), 403, [], $returnTo);
        }
    }
    if ($action === 'change_categories') {
        foreach ($selectedPosts as $selectedPost) {
            if ((string)($selectedPost['editor_status'] ?? $selectedPost['status'] ?? 'draft') !== 'draft'
                && !user_can($pdo, $uid, 'core.posts.publish', ['owner_id' => (int)($selectedPost['created_by'] ?? 0)])) {
                $pdo->rollBack();
                respond(false, __('Access denied.'), 403, [], $returnTo);
            }
        }
    }

    if ($action === 'delete') {
        do_action('admin_posts_bulk_before_mutation', $action, $selectedPosts, $pdo, $_POST);
        $in = implode(',', array_fill(0, count($ids), '?'));

        $sql = "UPDATE posts
                SET is_deleted = 1, deleted_at = NOW(), updated_at = NOW(), updated_by = ?
                WHERE id IN ($in) AND type = 'article' AND is_deleted = 0";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([$uid], $ids));
        $affected = $stmt->rowCount();
        if ($affected !== count($ids)) {
            throw new RuntimeException('Bulk article deletion did not affect the complete selection.');
        }

        $categoryMap = adiwira_bin_post_category_map($pdo, $ids);
        $undoItems = [];
        foreach ($ids as $selectedId) {
            $auditId = adiwira_bin_record_audit($pdo, 'article', $selectedId, $uid, 'article.trashed', ['bulk' => true]);
            audit_log_content_event(
                $pdo,
                'article',
                'trashed',
                $uid,
                $selectedId,
                (string)$selectedById[$selectedId]['title'],
                'admin.posts.bulk',
                ['is_deleted' => false],
                ['is_deleted' => true],
                [
                    'operation_id' => $operationId,
                    'metadata' => ['bulk' => true],
                    'authorization_audit_id' => $auditId,
                ]
            );
            $undoItems[] = [
                'id' => $selectedId,
                'audit_id' => $auditId,
                'category_ids' => $categoryMap[$selectedId] ?? [],
            ];
        }

        $pdo->commit();
        $extra = ['count' => $affected];
        try {
            $undoAction = adiwira_bin_issue_trash_undo($pdo, 'article', $uid, $undoItems);
            if ($undoAction !== null) {
                $extra['action'] = $undoAction;
            }
        } catch (Throwable $e) {
            error_log('posts/bulk_action undo issuance error: ' . $e->getMessage());
        }
        $successMessage = sprintf(__('%d article(s) moved to trash.'), $affected);
        try {
            respond(true, $successMessage, 200, $extra, $returnTo);
        } catch (Throwable $notifyError) {
            error_log('posts/bulk_action deletion committed but notification failed: ' . $notifyError->getMessage());
            if (is_ajax_request()) {
                adiwira_json(['ok' => true, 'message' => $successMessage, 'count' => $affected, 'redirect' => $returnTo]);
            }
            header('Location: ' . $returnTo, true, 302);
            exit;
        }
    }

    if ($action === 'change_status') {
        $new_status = (string)($_POST['status'] ?? '');
        $allowed = ['draft', 'published', 'private'];

        if (!in_array($new_status, $allowed, true)) {
            $pdo->rollBack();
            respond(false, __('Invalid status.'), 400, [], $returnTo);
        }
        if ($new_status !== 'draft' || array_filter($selectedPosts, static fn(array $post): bool => (string)($post['editor_status'] ?? $post['status'] ?? 'draft') !== 'draft')) {
            foreach ($selectedPosts as $selectedPost) {
                if (!user_can($pdo, $uid, 'core.posts.publish', ['owner_id' => (int)($selectedPost['created_by'] ?? 0)])) {
                    $pdo->rollBack();
                    respond(false, __('Access denied.'), 403, [], $returnTo);
                }
            }
        }

        $hookInput = array_replace($_POST, ['status' => $new_status]);
        do_action('admin_posts_bulk_before_mutation', $action, $selectedPosts, $pdo, $hookInput);

        $changedIds = [];
        foreach ($ids as $selectedId) {
            if ($rawStatusesById[$selectedId] !== $new_status || !empty($publishAtById[$selectedId])) {
                $changedIds[] = $selectedId;
            }
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = "UPDATE posts
                SET status = ?, publish_at_utc = NULL, status_revision = status_revision + 1, updated_at = NOW(), updated_by = ?
                WHERE id IN ($in) AND type = 'article' AND is_deleted = 0 AND (status <> ? OR publish_at_utc IS NOT NULL)";
        $params = array_merge([$new_status, $uid], $ids, [$new_status]);

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $affected = $stmt->rowCount();
        if ($affected !== count($changedIds)) {
            throw new RuntimeException('Bulk article status change did not affect the expected selection.');
        }

        if ($statusUndoEligible) {
            foreach ($selectedPosts as $selectedPost) {
                $changedPost = array_replace($selectedPost, ['status' => $new_status, 'publish_at_utc' => null]);
                if (apply_filters('admin_post_editor_status', $new_status, $changedPost, $pdo) !== $new_status) {
                    $statusUndoEligible = false;
                    break;
                }
            }
        }
        $undoItems = [];
        $authorizationAuditIds = [];
        if ($statusUndoEligible) {
            foreach ($changedIds as $selectedId) {
                $previousStatus = $rawStatusesById[$selectedId];
                $auditId = adiwira_bin_record_audit($pdo, 'article', $selectedId, $uid, 'article.status_changed', [
                    'bulk' => true,
                    'from' => $previousStatus,
                    'to' => $new_status,
                ]);
                $authorizationAuditIds[$selectedId] = $auditId;
                $undoItems[] = [
                    'id' => $selectedId,
                    'audit_id' => $auditId,
                    'previous_status' => $previousStatus,
                    'changed_status' => $new_status,
                    'status_revision' => $statusRevisionsById[$selectedId] + 1,
                ];
            }
        }
        foreach ($changedIds as $selectedId) {
            audit_log_content_event(
                $pdo,
                'article',
                'status_changed',
                $uid,
                $selectedId,
                (string)$selectedById[$selectedId]['title'],
                'admin.posts.bulk',
                [
                    'status' => $rawStatusesById[$selectedId],
                    'publish_at_utc' => $publishAtById[$selectedId],
                ],
                ['status' => $new_status, 'publish_at_utc' => null],
                [
                    'operation_id' => $operationId,
                    'metadata' => ['bulk' => true],
                    'authorization_audit_id' => $authorizationAuditIds[$selectedId] ?? null,
                ]
            );
            if ($new_status === 'published' && $rawStatusesById[$selectedId] !== 'published') {
                $publicationEvents[] = content_status_published_create(
                    $pdo,
                    $selectedId,
                    $uid,
                    'admin.posts.bulk',
                    $rawStatusesById[$selectedId],
                    $statusRevisionsById[$selectedId] + 1
                );
            }
        }

        $pdo->commit();
        foreach ($publicationEvents as $publicationEvent) {
            content_status_published_notify_safely($pdo, $publicationEvent);
        }
        $extra = ['count' => $affected];
        if ($undoItems !== []) {
            try {
                $undoAction = adiwira_content_issue_status_undo($pdo, 'article', $uid, $undoItems);
                if ($undoAction !== null) {
                    $extra['action'] = $undoAction;
                }
            } catch (Throwable $e) {
                error_log('posts/bulk_action status undo issuance error: ' . $e->getMessage());
            }
        }
        $successMessage = sprintf(__('%d article(s) status changed to "%s".'), $affected, $new_status);
        try {
            respond(true, $successMessage, 200, $extra, $returnTo);
        } catch (Throwable $notifyError) {
            error_log('posts/bulk_action status change committed but notification failed: ' . $notifyError->getMessage());
            if (is_ajax_request()) {
                adiwira_json(array_merge([
                    'ok' => true,
                    'message' => $successMessage,
                    'redirect' => $returnTo,
                ], $extra));
            }
            header('Location: ' . $returnTo, true, 302);
            exit;
        }
    }

    if ($action === 'change_categories') {
        $mode = (string)($_POST['cat_mode'] ?? '');
        if (!in_array($mode, ['add', 'remove', 'toggle'], true)) {
            $pdo->rollBack();
            respond(false, __('Unknown category mode.'), 400, [], $returnTo);
        }

        $rawCategoryIds = $_POST['categories'] ?? [];
        if (!is_array($rawCategoryIds) || $rawCategoryIds === []) {
            $pdo->rollBack();
            respond(false, __('Select at least one category.'), 400, [], $returnTo);
        }
        if (count($rawCategoryIds) > 100) {
            $pdo->rollBack();
            respond(false, __('You can select up to 100 categories at a time.'), 400, [], $returnTo);
        }
        $cat_ids = [];
        foreach ($rawCategoryIds as $rawCategoryId) {
            if ((!is_string($rawCategoryId) && !is_int($rawCategoryId))
                || !preg_match('/^[1-9][0-9]*$/', (string)$rawCategoryId)) {
                $pdo->rollBack();
                respond(false, __('Invalid category.'), 400, [], $returnTo);
            }
            $cat_ids[] = (int)$rawCategoryId;
        }
        $cat_ids = array_values(array_unique($cat_ids));
        sort($cat_ids, SORT_NUMERIC);

        $inCats = implode(',', array_fill(0, count($cat_ids), '?'));
        $vstmt = $pdo->prepare("SELECT id, created_by FROM categories WHERE id IN ($inCats) AND is_deleted = 0 FOR UPDATE");
        $vstmt->execute($cat_ids);
        $categoryRows = $vstmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($categoryRows) !== count($cat_ids)) {
            $pdo->rollBack();
            respond(false, __('Invalid category.'), 400, [], $returnTo);
        }
        if (!authorization_lock_owner_contexts($pdo, array_column($categoryRows, 'created_by'))) {
            $pdo->rollBack();
            respond(false, __('Access denied.'), 403, [], $returnTo);
        }
        foreach ($categoryRows as $categoryRow) {
            if (!user_can($pdo, $uid, 'core.categories.read', ['owner_id' => (int)($categoryRow['created_by'] ?? 0)])) {
                $pdo->rollBack();
                respond(false, __('Access denied.'), 403, [], $returnTo);
            }
        }

        $hookInput = array_replace($_POST, ['categories' => $cat_ids, 'cat_mode' => $mode]);
        do_action('admin_posts_bulk_before_mutation', $action, $selectedPosts, $pdo, $hookInput);

        $post_ids = $ids;
        $placePost = implode(',', array_fill(0, count($post_ids), '?'));
        $placeCat  = implode(',', array_fill(0, count($cat_ids), '?'));

        $selectExistingSql = "SELECT post_id, category_id
                              FROM post_categories
                              WHERE post_id IN ($placePost)";
        $selectStmt = $pdo->prepare($selectExistingSql);
        $selectStmt->execute($post_ids);
        $existingRows = $selectStmt->fetchAll(PDO::FETCH_ASSOC);

        $existingSet = [];
        foreach ($existingRows as $r) {
            $existingSet[(int)$r['post_id']][] = (int)$r['category_id'];
        }

        $categoryAfterByPost = [];
        $changedPostIds = [];
        foreach ($post_ids as $postId) {
            $before = array_values(array_unique(array_map('intval', $existingSet[$postId] ?? [])));
            sort($before, SORT_NUMERIC);
            $after = $before;
            if ($mode === 'add') {
                $after = array_values(array_unique(array_merge($before, $cat_ids)));
            } elseif ($mode === 'remove') {
                $after = array_values(array_diff($before, $cat_ids));
            } else {
                foreach ($cat_ids as $categoryId) {
                    $index = array_search($categoryId, $after, true);
                    if ($index === false) $after[] = $categoryId;
                    else unset($after[$index]);
                }
                $after = array_values($after);
            }
            sort($after, SORT_NUMERIC);
            $categoryAfterByPost[$postId] = $after;
            if ($before !== $after) $changedPostIds[] = $postId;
        }

        $touchChangedPosts = static function () use ($pdo, $changedPostIds, $uid): void {
            if ($changedPostIds === []) return;
            $placeholders = implode(',', array_fill(0, count($changedPostIds), '?'));
            $pdo->prepare("UPDATE posts SET updated_at = NOW(), updated_by = ? WHERE id IN ($placeholders) AND type = 'article' AND is_deleted = 0")
                ->execute(array_merge([$uid], $changedPostIds));
        };
        $recordCategoryAudits = static function (string $categoryMode) use ($pdo, $changedPostIds, $existingSet, $categoryAfterByPost, $selectedById, $uid, $operationId): void {
            foreach ($changedPostIds as $postId) {
                $before = array_values(array_unique(array_map('intval', $existingSet[$postId] ?? [])));
                sort($before, SORT_NUMERIC);
                audit_log_content_event(
                    $pdo,
                    'article',
                    'categories_changed',
                    $uid,
                    $postId,
                    (string)$selectedById[$postId]['title'],
                    'admin.posts.bulk',
                    ['category_ids' => audit_log_id_set($before)],
                    ['category_ids' => audit_log_id_set($categoryAfterByPost[$postId])],
                    ['operation_id' => $operationId, 'metadata' => ['bulk' => true, 'mode' => $categoryMode]]
                );
            }
        };

        $assigned_by = $uid;
        $selectedCount = count($post_ids);
        $categoryCount = count($cat_ids);
        $categoryResponse = static function (string $message) use (&$changedPostIds, $selectedCount, $categoryCount, $returnTo): void {
            respond(true, $message, 200, [
                'count' => count($changedPostIds),
                'selected_count' => $selectedCount,
                'category_count' => $categoryCount,
            ], $returnTo);
        };

        if ($mode === 'add') {
            $values = [];
            $holders = [];

            foreach ($post_ids as $pid) {
                foreach ($cat_ids as $cid) {
                    if (isset($existingSet[$pid]) && in_array($cid, $existingSet[$pid], true)) {
                        continue;
                    }
                    $values[] = $pid;
                    $values[] = $cid;
                    $values[] = $assigned_by;
                    $holders[] = '(?, ?, ?)';
                }
            }

            if (!empty($values)) {
                $sql = "INSERT INTO post_categories (post_id, category_id, assigned_by) VALUES " . implode(',', $holders);
                $pdo->prepare($sql)->execute($values);
            }

            $touchChangedPosts();

            $recordCategoryAudits('add');
            $pdo->commit();
            $categoryResponse($changedPostIds === []
                ? __('No category assignments changed.')
                : sprintf(__('%d of %d article(s) had categories added.'), count($changedPostIds), $selectedCount));
        }

        if ($mode === 'remove') {
            $sql = "DELETE FROM post_categories WHERE post_id IN ($placePost) AND category_id IN ($placeCat)";
            $pdo->prepare($sql)->execute(array_merge($post_ids, $cat_ids));

            $touchChangedPosts();

            $recordCategoryAudits('remove');
            $pdo->commit();
            $categoryResponse($changedPostIds === []
                ? __('No category assignments changed.')
                : sprintf(__('%d of %d article(s) had categories removed.'), count($changedPostIds), $selectedCount));
        }

        if ($mode === 'toggle') {
            $toInsert = [];
            $holders = [];

            foreach ($post_ids as $pid) {
                foreach ($cat_ids as $cid) {
                    if (!isset($existingSet[$pid]) || !in_array($cid, $existingSet[$pid], true)) {
                        $toInsert[] = $pid;
                        $toInsert[] = $cid;
                        $toInsert[] = $assigned_by;
                        $holders[] = '(?, ?, ?)';
                    }
                }
            }

            $pdo->prepare("DELETE FROM post_categories WHERE post_id IN ($placePost) AND category_id IN ($placeCat)")
                ->execute(array_merge($post_ids, $cat_ids));

            if (!empty($toInsert)) {
                $pdo->prepare("INSERT INTO post_categories (post_id, category_id, assigned_by) VALUES " . implode(',', $holders))
                    ->execute($toInsert);
            }

            $touchChangedPosts();

            $recordCategoryAudits('toggle');
            $pdo->commit();
            $categoryResponse($changedPostIds === []
                ? __('No category assignments changed.')
                : sprintf(__('Category assignments inverted for %d of %d article(s).'), count($changedPostIds), $selectedCount));
        }

        $pdo->rollBack();
        respond(false, __('Unknown category mode.'), 400, [], $returnTo);
    }

    if ($action === 'change_author') {
        $author_id = (int)($_POST['author_id'] ?? 0);
        if ($author_id <= 0) {
            $pdo->rollBack();
            respond(false, __('Invalid author.'), 400, [], $returnTo);
        }

        $v = $pdo->prepare("
            SELECT id
            FROM users
            WHERE id = ?
              AND is_deleted = 0
              AND is_locked = 0
            LIMIT 1
            FOR UPDATE
        ");
        $v->execute([$author_id]);
        if (!$v->fetchColumn()) {
            $pdo->rollBack();
            respond(false, __('Author not found.'), 400, [], $returnTo);
        }

        $hookInput = array_replace($_POST, ['author_id' => $author_id]);
        do_action('admin_posts_bulk_before_mutation', $action, $selectedPosts, $pdo, $hookInput);

        $ownerChangedIds = [];
        foreach ($selectedById as $selectedId => $selectedPost) {
            if ($selectedPost['created_by'] === null || (int)$selectedPost['created_by'] !== $author_id) {
                $ownerChangedIds[] = $selectedId;
            }
        }
        if ($ownerChangedIds === []) {
            $pdo->commit();
            respond(true, __('Author changed for') . ' 0 ' . __('articles.'), 200, ['count' => 0], $returnTo);
        }
        $in = implode(',', array_fill(0, count($ownerChangedIds), '?'));
        $params = array_merge([$author_id, $uid], $ownerChangedIds);

        $stmt = $pdo->prepare("
            UPDATE posts
            SET created_by = ?, updated_at = NOW(), updated_by = ?
            WHERE type = 'article' AND id IN ($in) AND is_deleted = 0
        ");
        $stmt->execute($params);
        $affected = $stmt->rowCount();
        if ($affected !== count($ownerChangedIds)) throw new RuntimeException('Article owner mutation was incomplete.');

        foreach ($ownerChangedIds as $selectedId) {
            $selectedPost = $selectedById[$selectedId];
            $previousOwner = $selectedPost['created_by'] === null ? null : (int)$selectedPost['created_by'];
            audit_log_content_event(
                $pdo,
                'article',
                'owner_changed',
                $uid,
                $selectedId,
                (string)$selectedPost['title'],
                'admin.posts.bulk',
                ['owner_id' => $previousOwner],
                ['owner_id' => $author_id],
                ['operation_id' => $operationId, 'metadata' => ['bulk' => true]]
            );
        }

        $pdo->commit();
        respond(true, __('Author changed for') . " {$affected} " . __('articles.'), 200, ['count' => $affected], $returnTo);
    }

    if ($action === 'change_date') {
        $created_at = trim((string)($_POST['created_at'] ?? ''));
        $updated_at = trim((string)($_POST['updated_at'] ?? ''));

        if ($created_at === '' && $updated_at === '') {
            $pdo->rollBack();
            respond(false, __('Please enter at least one date.'), 400, [], $returnTo);
        }

        $fields = [];
        $params = [];
        $normalizedCreatedAt = '';
        $normalizedUpdatedAt = '';

        if ($created_at !== '') {
            $dt = parse_datetime_local($created_at);
            if (!$dt) {
                $pdo->rollBack();
                respond(false, __('Invalid date format.'), 400, [], $returnTo);
            }
            $fields[] = 'created_at = ?';
            $normalizedCreatedAt = $dt->format('Y-m-d H:i:s');
            $params[] = $normalizedCreatedAt;
        }

        if ($updated_at !== '') {
            $dt = parse_datetime_local($updated_at);
            if (!$dt) {
                $pdo->rollBack();
                respond(false, __('Invalid date format.'), 400, [], $returnTo);
            }
            $fields[] = 'updated_at = ?';
            $normalizedUpdatedAt = $dt->format('Y-m-d H:i:s');
            $params[] = $normalizedUpdatedAt;
        }

        // Supaya MySQL tidak menggeser updated_at ke NOW() karena ON UPDATE current_timestamp
        // saat hanya created_at yang diubah.
        if ($created_at !== '' && $updated_at === '') {
            $fields[] = 'updated_at = updated_at';
        }
        $fields[] = 'updated_by = ?';
        $params[] = $uid;

        $hookInput = array_replace($_POST, [
            'created_at' => $normalizedCreatedAt,
            'updated_at' => $normalizedUpdatedAt,
        ]);
        do_action('admin_posts_bulk_before_mutation', $action, $selectedPosts, $pdo, $hookInput);

        $dateChangedIds = [];
        foreach ($selectedById as $selectedId => $selectedPost) {
            if (($normalizedCreatedAt !== '' && (string)$selectedPost['created_at'] !== $normalizedCreatedAt)
                || ($normalizedUpdatedAt !== '' && (string)$selectedPost['updated_at'] !== $normalizedUpdatedAt)) {
                $dateChangedIds[] = $selectedId;
            }
        }
        if ($dateChangedIds === []) {
            $pdo->commit();
            respond(true, __('Date changed for') . ' 0 ' . __('articles.'), 200, ['count' => 0], $returnTo);
        }
        $in = implode(',', array_fill(0, count($dateChangedIds), '?'));
        $set = implode(', ', $fields);
        $params = array_merge($params, $dateChangedIds);

        $stmt = $pdo->prepare("
            UPDATE posts
            SET {$set}
            WHERE type = 'article' AND id IN ($in) AND is_deleted = 0
        ");
        $stmt->execute($params);
        $affected = $stmt->rowCount();

        foreach ($dateChangedIds as $selectedId) {
            $selectedPost = $selectedById[$selectedId];
            $before = [];
            $after = [];
            if ($normalizedCreatedAt !== '') {
                $before['created_at'] = (string)$selectedPost['created_at'];
                $after['created_at'] = $normalizedCreatedAt;
            }
            if ($normalizedUpdatedAt !== '') {
                $before['updated_at'] = (string)$selectedPost['updated_at'];
                $after['updated_at'] = $normalizedUpdatedAt;
            }
            if ($before === $after) continue;
            audit_log_content_event(
                $pdo,
                'article',
                'dates_changed',
                $uid,
                $selectedId,
                (string)$selectedPost['title'],
                'admin.posts.bulk',
                $before,
                $after,
                ['operation_id' => $operationId, 'metadata' => ['bulk' => true]]
            );
        }

        $pdo->commit();
        respond(true, __('Date changed for') . " {$affected} " . __('articles.'), 200, ['count' => $affected], $returnTo);
    }

    $pdo->rollBack();
    respond(false, __('Unknown bulk action.'), 400, [], $returnTo);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('posts/bulk_action error: ' . $e->getMessage());
    respond(false, __('An error occurred during bulk action.'), 500, [], $returnTo);
}
