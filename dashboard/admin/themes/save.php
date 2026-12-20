<?php
declare(strict_types=1);

// /adiwira/admin/themes/save.php
ob_start();

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

adiwira_cosmetic_404_on_direct_open();

[$user_id] = adiwira_require_login($pdo, true);

if (!function_exists('adiwira_request_wants_json')) {
    function adiwira_request_wants_json(): bool {
        $xrw = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return ($xrw === 'xmlhttprequest') || (strpos($accept, 'application/json') !== false);
    }
}

if (!function_exists('theme_save_success_response')) {
    function theme_save_success_response(string $message, string $redirect, array $extra = []): void {
        if (adiwira_request_wants_json()) {
            adiwira_json(array_merge([
                'ok' => true,
                'message' => $message,
            ], $extra), 200);
        }

        adiwira_flash_push('success', $message);
        header('Location: ' . $redirect, true, 302);
        exit;
    }
}

if (!function_exists('theme_save_error_response')) {
    function theme_save_error_response(array $errors, string $redirect, int $httpCode = 400): void {
        $errors = array_values(array_filter(array_map('strval', $errors)));
        if (!$errors) {
            $errors = [__('Failed to save changes.')];
        }

        if (adiwira_request_wants_json()) {
            adiwira_json([
                'ok' => false,
                'errors' => $errors,
            ], $httpCode);
        }

        adiwira_redirect_with_flash($redirect, 'error', $errors[0]);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    adiwira_json(['ok' => false, 'error' => __('Not found')], 404);
}

$csrf = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if (!adiwira_csrf_validate($csrf)) {
    theme_save_error_response(['CSRF invalid'], ADMIN_BASE_PATH . '/?page=admin/themes/index', 419);
}

if (!function_exists('adiwira_slugify_theme')) {
    function adiwira_slugify_theme(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\-]+/u', '-', $text);
        $text = preg_replace('/[-]{2,}/', '-', $text);
        $text = trim((string)$text, '-');
        return $text !== '' ? $text : bin2hex(random_bytes(4));
    }
}

$errors = [];
try {
    $overrides = content_editor_date_overrides($_POST);
} catch (InvalidArgumentException $error) {
    $errors[] = __($error->getMessage());
    $overrides = [];
}
$authorId = isset($_POST['created_by']) && $_POST['created_by'] !== ''
    ? filter_var($_POST['created_by'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
if ($authorId === false) $errors[] = __('Author not found.');
$id         = (int)($_POST['id'] ?? 0);
$save_nonce = (string)($_POST['save_nonce'] ?? '');
$title      = trim((string)($_POST['title'] ?? ''));
$slug_in    = trim((string)($_POST['slug'] ?? ''));
$publicPath = trim((string)($_POST['public_path'] ?? ''));
$content    = (string)($_POST['content'] ?? '');
$statusIn   = (string)($_POST['status'] ?? 'draft');
$requestedStatus = in_array($statusIn, content_schedule_statuses(), true) ? $statusIn : 'draft';
$scheduleAtIn = trim((string)($_POST['schedule_at'] ?? ''));
try {
    $schedule = content_schedule_resolve_for_site($pdo, $requestedStatus, $scheduleAtIn);
} catch (InvalidArgumentException $error) {
    $errors[] = __($error->getMessage());
    $schedule = ['status' => 'draft', 'publish_at_utc' => null];
}
$status = $schedule['status'];
$publishAtUtc = $schedule['publish_at_utc'];
$return_to  = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_POST['return_to'] ?? ''), ADMIN_BASE_PATH . '/?page=admin/themes/index')
    : ADMIN_BASE_PATH . '/?page=admin/themes/index';

$edit_return = ADMIN_BASE_PATH . '/?' . http_build_query([
    'page'      => 'admin/themes/edit',
    'id'        => $id,
    'return_to' => $return_to,
]);

if ($id <= 0) {
    $errors[] = __('Invalid ID.');
}

$session_key   = 'theme_save_nonce_' . $id;
$session_nonce = $_SESSION[$session_key] ?? null;

if (!$session_nonce || $save_nonce === '' || !hash_equals((string)$session_nonce, (string)$save_nonce)) {
    $errors[] = __('Token penyimpanan tidak valid atau sudah digunakan (duplikat). Coba muat ulang halaman.');
}

if ($title === '') {
    $errors[] = __('Title is required.');
}

if (trim($content) === '') {
    $errors[] = __('Content is required.');
}

$slug = adiwira_slugify_theme($slug_in !== '' ? $slug_in : $title);

$theme = null;
if (empty($errors)) {
    $sql = "SELECT * FROM posts WHERE id = :id AND type = 'theme' AND is_deleted = 0";
    $params = [':id' => $id];

    $sql .= " LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $theme = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$theme) {
        $errors[] = __('Theme tidak ditemukan.');
    } elseif (!user_can($pdo, $user_id, 'core.theme_content.update', ['owner_id' => (int)($theme['created_by'] ?? 0)])) {
        $errors[] = __('Access denied.');
    }
}
$existingEditorStatus = content_schedule_editor_status((string)($theme['status'] ?? 'draft'), is_array($theme) ? $theme : []);
$maySave = static function (int $owner, string $previous) use ($pdo, $user_id, $authorId, $overrides, $requestedStatus): bool {
    foreach (array_unique([$owner, $authorId ?? $owner]) as $target) {
        $context = ['owner_id' => $target];
        if (($previous !== 'draft' || $requestedStatus !== 'draft') && !user_can($pdo, $user_id, 'core.theme_content.publish', $context)) return false;
        if ($overrides && !user_can($pdo, $user_id, 'core.theme_content.change_dates', $context)) return false;
        if ($authorId !== null && $authorId !== $owner && !user_can($pdo, $user_id, 'core.theme_content.change_owner', $context)) return false;
    }
    return true;
};
if ($theme && !$maySave((int)$theme['created_by'], $existingEditorStatus)) $errors[] = __('Access denied.');
$scheduleTransitionError = content_schedule_transition_error($existingEditorStatus, $requestedStatus);
if ($scheduleTransitionError !== null) $errors[] = __($scheduleTransitionError);

if ($publicPath !== '' && empty($errors)) {
    try {
        $publicPath = content_route_normalize_path($publicPath);
        $conflict = content_route_path_conflict($pdo, $publicPath, '', $id);
        if ($conflict !== null) $errors[] = __('Public path is already used or reserved.');
    } catch (Throwable $e) {
        $errors[] = __('Public path must contain lowercase letters, numbers, hyphens, underscores, and slashes only.');
    }
}

if (empty($errors)) {
    $s = $pdo->prepare("SELECT id FROM posts WHERE slug = :slug AND id != :id LIMIT 1");
    $s->execute([':slug' => $slug, ':id' => $id]);
    if ($s->fetch()) {
        $errors[] = __('Slug sudah dipakai.');
    }
}

if (!empty($errors)) {
    theme_save_error_response($errors, $edit_return, 400);
}

try {
    $themeMeta = !empty($theme['meta']) ? json_decode($theme['meta'], true) : [];
    if (!is_array($themeMeta)) $themeMeta = [];
    $metaDescription = trim((string)($_POST['meta_description'] ?? ''));
    if ($metaDescription !== '') {
        $themeMeta['meta_tags']['description'] = $metaDescription;
    } elseif (array_key_exists('meta_description', $_POST)) {
        unset($themeMeta['meta_tags']['description']);
        if (empty($themeMeta['meta_tags'])) {
            unset($themeMeta['meta_tags']);
        }
    }
    $themeMeta = jy_cache_editor_meta($themeMeta, $_POST);
    $finalMeta = !empty($themeMeta) ? json_encode($themeMeta, JSON_UNESCAPED_UNICODE) : null;

    $params = [
        ':title'   => $title,
        ':slug'    => $slug,
        ':content' => $content,
        ':status'  => $status,
        ':revision_status' => $status,
        ':publish_at_utc' => $publishAtUtc,
        ':revision_publish_at_utc' => $publishAtUtc,
        ':meta'    => $finalMeta,
        ':updated_by' => $user_id,
        ':id'      => $id,
    ];
    shortcode_collection_layout_content_mutation($pdo, static function () use ($pdo, $authorId, $maySave, $overrides, $params, $publicPath, $id, $user_id, $requestedStatus, &$hookInput): void {
        $pdo->beginTransaction();
        try {
            if (!authorization_lock_actor_permissions($pdo, $user_id)) throw new DomainException('Theme actor permission lock failed.');
            $themeLock = $pdo->prepare("SELECT id, status, publish_at_utc, created_by, created_at FROM posts WHERE id = :id AND type = 'theme' AND is_deleted = 0 FOR UPDATE");
            $themeLock->execute([':id' => $id]);
            $lockedTheme = $themeLock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($lockedTheme)) throw new DomainException('Theme changed.');
            $lockedOwnerId = (int)($lockedTheme['created_by'] ?? 0);
            if (!authorization_lock_owner_contexts($pdo, [$lockedOwnerId, $authorId])
                || !user_can($pdo, $user_id, 'core.theme_content.update', ['owner_id' => $lockedOwnerId])) {
                throw new DomainException('Theme update permission changed.');
            }
            $lockedEditorStatus = content_schedule_editor_status((string)($lockedTheme['status'] ?? 'draft'), $lockedTheme);
            if (!$maySave($lockedOwnerId, $lockedEditorStatus)) throw new DomainException('Theme permission changed.');
            if ($authorId !== null && $authorId !== $lockedOwnerId) {
                $target = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_deleted = 0 AND is_locked = 0 FOR UPDATE');
                $target->execute([$authorId]);
                if (!$target->fetchColumn()) throw new DomainException('Theme owner unavailable.');
            }
            $dates = content_editor_resolve_dates($overrides, $lockedTheme);
            $params[':created_at'] = $dates['created_at'];
            $params[':updated_at'] = $dates['updated_at'];
            $params[':author_id'] = $authorId ?? $lockedTheme['created_by'];
            if (content_schedule_transition_error($lockedEditorStatus, $requestedStatus) !== null) {
                throw new DomainException('Published theme content cannot be scheduled directly.');
            }
            $slugLock = $pdo->prepare("SELECT id FROM posts WHERE slug = :slug AND id != :id AND type IN ('article', 'page', 'theme') AND is_deleted = 0 LIMIT 1 FOR UPDATE");
            $explicitDate = isset($overrides['updated_at']);
            $auditBefore = audit_rows($pdo, 'theme_content', [$id], explicitDate: $explicitDate);
            $slugLock->execute([':slug' => (string)$params[':slug'], ':id' => $id]);
            if ($slugLock->fetchColumn()) throw new DomainException('Theme slug changed.');
            $upd = $pdo->prepare("
                UPDATE posts
                SET title = :title,
                    slug = :slug,
                    content = :content,
                    status_revision = status_revision + IF(status <> :revision_status OR NOT (publish_at_utc <=> :revision_publish_at_utc), 1, 0),
                    status = :status,
                    publish_at_utc = :publish_at_utc,
                    meta = :meta,
                    created_by = :author_id,
                    created_at = :created_at,
                    updated_at = :updated_at,
                    updated_by = :updated_by
                WHERE id = :id
                  AND type = 'theme'
                  AND is_deleted = 0
                LIMIT 1
            ");
            if (!$upd->execute($params)) throw new RuntimeException('DB error saat menyimpan.');
            if ($publicPath === '') content_route_delete_for_post($pdo, $id);
            else content_route_set_canonical($pdo, $id, $publicPath);
            $hookInput = $dates + [
                'title' => $params[':title'], 'slug' => $params[':slug'], 'content' => $params[':content'],
                'public_path' => $publicPath, 'previous_created_by' => $lockedOwnerId,
                'created_by' => $params[':author_id'], 'updated_by' => $user_id,
                'status' => $params[':status'], 'editor_status' => $requestedStatus, 'publish_at_utc' => $params[':publish_at_utc'],
            ];
            do_action('admin_theme_before_edit_commit', $id, $pdo, $hookInput);
            $auditAfter = audit_rows($pdo, 'theme_content', [$id], explicitDate: $explicitDate);
            audit_row_changes($pdo, $user_id, 'theme_content', 'admin.themes.save', $auditBefore, $auditAfter);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    });

    unset($_SESSION[$session_key]);
    do_action('admin_theme_after_edit', $id, $pdo, array_replace($_POST, $hookInput));

    $stmt2 = $pdo->prepare("SELECT id, slug, title, status, updated_at FROM posts WHERE id = :id LIMIT 1");
    $stmt2->execute([':id' => $id]);
    $new = $stmt2->fetch(PDO::FETCH_ASSOC) ?: ($theme ?: []);

    $new_nonce = bin2hex(random_bytes(12));
    $_SESSION[$session_key] = $new_nonce;

    theme_save_success_response(__('Theme partial berhasil diperbarui.'), $return_to, [
        'theme' => [
            'id'     => (int)($new['id'] ?? $id),
            'slug'   => (string)($new['slug'] ?? $slug),
            'title'  => (string)($new['title'] ?? $title),
            'status' => (string)($new['status'] ?? $status),
            'editor_status' => $requestedStatus,
        ],
        'updated_at' => (string)($new['updated_at'] ?? date('Y-m-d H:i:s')),
        'new_save_nonce' => $new_nonce,
        'dates' => content_editor_date_controls($hookInput),
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('themes/save.php error: ' . $e->getMessage());
    theme_save_error_response(['Server error'], $edit_return, 500);
}
