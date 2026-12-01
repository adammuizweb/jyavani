<?php
declare(strict_types=1);

// /adiwira/admin/posts/save.php
ob_start();

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

adiwira_cosmetic_404_on_direct_open();

[$uid] = adiwira_require_login($pdo, true);

if (!function_exists('adiwira_request_wants_json')) {
    function adiwira_request_wants_json(): bool {
        $xrw = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return ($xrw === 'xmlhttprequest') || (strpos($accept, 'application/json') !== false);
    }
}

if (!function_exists('save_success_response')) {
    function save_success_response(string $message, string $redirect, array $extra = []): void {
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

if (!function_exists('save_error_response')) {
    function save_error_response(array $errors, string $redirect, int $httpCode = 400): void {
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
    save_error_response(['CSRF invalid'], ADMIN_BASE_PATH . '/?page=admin/posts/index', 419);
}

if (!function_exists('sanitize_author_html')) {
    function sanitize_author_html(string $html): string {
        if (function_exists('cms_sanitize_restricted_html')) return cms_sanitize_restricted_html($html);
        $html = trim($html);
        if ($html === '') return '';

        $allowedTags = array_flip([
            'p','br','hr',
            'strong','b','em','i','u','s',
            'blockquote','pre','code',
            'h1','h2','h3','h4','h5','h6',
            'ul','ol','li',
            'a','img','figure','figcaption',
            'table','thead','tbody','tfoot','tr','th','td',
            'span','div'
        ]);

        $allowedAttrs = [
            'a'   => ['href','title','target','rel'],
            'img' => ['src','alt','title','width','height'],
            'div' => ['class'],
            'span'=> ['class'],
            'p'   => ['class'],
            'th'  => ['colspan','rowspan'],
            'td'  => ['colspan','rowspan'],
            '*'   => ['class'],
        ];

        $blockTags = ['script','style','iframe','object','embed','link','meta','form','svg','canvas'];

        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('//processing-instruction()') as $instruction) {
            $instruction->parentNode?->removeChild($instruction);
        }
        foreach ($xpath->query('//comment()') as $c) {
            $c->parentNode?->removeChild($c);
        }

        $walker = function(DOMNode $node) use (&$walker, $allowedTags, $allowedAttrs, $blockTags) {
            if ($node->nodeType === XML_ELEMENT_NODE) {
                $tag = strtolower($node->nodeName);

                if (in_array($tag, $blockTags, true)) {
                    $node->parentNode?->removeChild($node);
                    return;
                }

                if (!isset($allowedTags[$tag])) {
                    $parent = $node->parentNode;
                    if ($parent) {
                        while ($node->firstChild) {
                            $parent->insertBefore($node->firstChild, $node);
                        }
                        $parent->removeChild($node);
                    }
                    return;
                }

                if ($node->hasAttributes()) {
                    $toRemove = [];
                    foreach (iterator_to_array($node->attributes) as $attr) {
                        $name = strtolower($attr->name);
                        $val  = (string)$attr->value;

                        if (str_starts_with($name, 'on') || $name === 'style') {
                            $toRemove[] = $attr->name;
                            continue;
                        }

                        $allowedForTag = $allowedAttrs[$tag] ?? [];
                        $allowedForAll = $allowedAttrs['*'] ?? [];
                        if (!in_array($name, $allowedForTag, true) && !in_array($name, $allowedForAll, true)) {
                            $toRemove[] = $attr->name;
                            continue;
                        }

                        if (($tag === 'a' && $name === 'href') || ($tag === 'img' && $name === 'src')) {
                            $v = trim($val);
                            $ok = false;

                            if ($v === '' || $v[0] === '#' || $v[0] === '/') $ok = true;
                            if (!$ok && preg_match('#^https?://#i', $v)) $ok = true;
                            if (!$ok && $tag === 'a' && preg_match('#^mailto:#i', $v)) $ok = true;
                            if (!$ok && $tag === 'a' && preg_match('#^tel:#i', $v)) $ok = true;

                            if (preg_match('#^(javascript:|data:|vbscript:)#i', $v)) $ok = false;
                            if (!$ok) $toRemove[] = $attr->name;
                        }
                    }

                    foreach ($toRemove as $r) {
                        $node->removeAttribute($r);
                    }

                    if ($tag === 'a') {
                        $t = strtolower((string)$node->getAttribute('target'));
                        if ($t === '_blank') {
                            $rel = trim((string)$node->getAttribute('rel'));
                            foreach (['noopener','noreferrer'] as $n) {
                                if (!preg_match('/\b'.preg_quote($n,'/').'\b/i', $rel)) {
                                    $rel = trim($rel . ' ' . $n);
                                }
                            }
                            $node->setAttribute('rel', $rel);
                        }
                    }
                }
            }

            $children = [];
            foreach ($node->childNodes as $ch) $children[] = $ch;
            foreach ($children as $ch) $walker($ch);
        };

        $walker($doc);

        $out = cms_strip_html_xml_preamble($doc->saveHTML() ?: '');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return trim($out);
    }
}

if (!function_exists('parse_dt_jkt')) {
    function parse_dt_jkt(string $s): ?string {
        $date = app_parse_site_datetime_local($s);
        return $date ? app_mysql_datetime($date) : null;
    }
}

$errors = [];
$now = app_now_wall_mysql();

$id            = (int)($_POST['id'] ?? 0);
$title         = trim((string)($_POST['title'] ?? ''));
$slug_in       = trim((string)($_POST['slug'] ?? ''));
$content       = cms_strip_html_xml_preamble((string)($_POST['content'] ?? ''));
$statusIn      = (string)($_POST['status'] ?? 'draft');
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
$youtube       = trim((string)($_POST['youtube'] ?? '')) ?: null;
$thumbnail     = trim((string)($_POST['thumbnail'] ?? '')) ?: null;
$thumbnailMediaIdInput = $_POST['thumbnail_media_id'] ?? null;
$created_at_in = trim((string)($_POST['created_at'] ?? ''));
$updated_at_in = trim((string)($_POST['updated_at'] ?? ''));
$created_by_in = (int)($_POST['created_by'] ?? 0);
$categories    = (array)($_POST['categories'] ?? []);
$return_to     = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_POST['return_to'] ?? ''), ADMIN_BASE_PATH . '/?page=admin/posts/index')
    : ADMIN_BASE_PATH . '/?page=admin/posts/index';
$edit_return   = ADMIN_BASE_PATH . '/?' . http_build_query([
    'page' => 'admin/posts/edit',
    'id' => $id,
    'return_to' => $return_to,
]);

if ($id <= 0) $errors[] = __('Invalid ID.');

$title = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', strip_tags($title)));
if ($title === '') $errors[] = __('Title is required.');

if (!user_can($pdo, $uid, 'core.posts.unfiltered_html')) {
    $content = sanitize_author_html($content);

    if (function_exists('normalize_links_in_html')) {
        $content = normalize_links_in_html($content);
    }
}

if (trim(strip_tags($content)) === '') $errors[] = __('Content is required.');

if ($youtube !== null && mb_strlen($youtube) > 512) $errors[] = __('YouTube link is too long.');
if ($youtube !== null) {
    if (!preg_match('/^https?:\/\//i', $youtube)) $errors[] = __('YouTube link must start with http or https.');
    if (!preg_match('/^(https?:\/\/)?(www\.)?(youtube\.com|youtu\.be)\//i', $youtube)) $errors[] = __('Invalid YouTube link.');
}

$slugSeed = ($slug_in !== '') ? $slug_in : ($title !== '' ? $title : 'untitled');
$slug = preg_replace('/[^\p{L}\p{N}\-]+/u', '-', mb_strtolower($slugSeed, 'UTF-8'));
$slug = preg_replace('/[-]{2,}/', '-', (string)$slug);
$slug = trim((string)$slug, '-');
if ($slug === '') $slug = bin2hex(random_bytes(4));

$st = $pdo->prepare("\n    SELECT id, slug, status, publish_at_utc, created_by, created_at, updated_at, meta, thumbnail, thumbnail_media_id\n    FROM posts\n    WHERE id = :id\n      AND type = 'article'\n      AND is_deleted = 0\n    LIMIT 1\n");
$st->execute([':id' => $id]);
$existing = $st->fetch(PDO::FETCH_ASSOC);

if (!$existing) $errors[] = __('Post not found.');

$existingEditorStatus = $existing
    ? apply_filters('admin_post_editor_status', (string)($existing['status'] ?? 'draft'), $existing, $pdo)
    : 'draft';
if (!is_string($existingEditorStatus) || !in_array($existingEditorStatus, ['draft', 'published', 'private'], true)) {
    $errors[] = __('Post editor status is invalid.');
}
$existingEditorStatus = content_schedule_editor_status((string)$existingEditorStatus, is_array($existing) ? $existing : []);
$scheduleTransitionError = content_schedule_transition_error($existingEditorStatus, $requestedStatus);
if ($scheduleTransitionError !== null) $errors[] = __($scheduleTransitionError);

if (empty($errors) && !user_can($pdo, $uid, 'core.posts.update', ['owner_id' => (int)($existing['created_by'] ?? 0)])) {
    $errors[] = __('Access denied.');
}
if (empty($errors) && ($existingEditorStatus !== 'draft' || $requestedStatus !== 'draft')
    && !user_can($pdo, $uid, 'core.posts.publish', ['owner_id' => (int)($existing['created_by'] ?? 0)])) {
    $errors[] = __('Access denied.');
}
if (empty($errors) && ($created_at_in !== '' || $updated_at_in !== '')
    && !user_can($pdo, $uid, 'core.posts.change_dates', ['owner_id' => (int)($existing['created_by'] ?? 0)])) {
    $errors[] = __('Access denied.');
}

if (empty($errors)) {
    $q = $pdo->prepare("\n        SELECT id\n        FROM posts\n        WHERE slug = :slug\n          AND id != :id\n          AND type IN ('article', 'page', 'theme')\n          AND is_deleted = 0\n        LIMIT 1\n    ");
    $q->execute([
        ':slug' => $slug,
        ':id'   => $id,
    ]);
    if ($q->fetch()) $errors[] = __('Slug already used by another post.');
}

if (!empty($errors)) {
    save_error_response($errors, $edit_return, 400);
}

$pc = null;
$pu = null;

if ($created_at_in !== '') {
    $pc = parse_dt_jkt($created_at_in);
    if ($pc === null) {
        save_error_response(['Format Created At tidak valid.'], $edit_return, 400);
    }
}

if ($updated_at_in !== '') {
    $pu = parse_dt_jkt($updated_at_in);
    if ($pu === null) {
        save_error_response(['Format Updated At tidak valid.'], $edit_return, 400);
    }
}

$final_created = $pc ?: (string)($existing['created_at'] ?? $now);
$final_updated = $pu ?: $now;

$final_creator = (int)($existing['created_by'] ?? $uid);
if ($created_by_in > 0 && $created_by_in !== $final_creator
    && user_can($pdo, $uid, 'core.posts.change_owner', ['owner_id' => $final_creator])) {
    $chk = $pdo->prepare("\n        SELECT id\n        FROM users\n        WHERE id = :id\n          AND is_deleted = 0\n          AND is_locked = 0\n        LIMIT 1\n    ");
    $chk->execute([':id' => $created_by_in]);
    if ($chk->fetchColumn()) {
        $final_creator = $created_by_in;
    } else {
        save_error_response([__('Author not found.')], $edit_return, 400);
    }
} elseif ($created_by_in > 0 && $created_by_in !== $final_creator) {
    save_error_response([__('Access denied.')], $edit_return, 403);
}

$sidebarOverride = (string)($_POST['sidebar_override'] ?? '');
if ($sidebarOverride !== '' && !in_array($sidebarOverride, ['right', 'left', 'hide'], true)) {
    $sidebarOverride = '';
}
$metaDescription = trim((string)($_POST['meta_description'] ?? ''));
$currentMeta = !empty($existing['meta']) ? json_decode($existing['meta'], true) : [];
if (!is_array($currentMeta)) $currentMeta = [];
if ($sidebarOverride !== '') {
    $currentMeta['sidebar'] = $sidebarOverride;
} else {
    unset($currentMeta['sidebar']);
}
if ($metaDescription !== '') {
    $currentMeta['meta_tags']['description'] = $metaDescription;
} else {
    unset($currentMeta['meta_tags']['description']);
    if (empty($currentMeta['meta_tags'])) {
        unset($currentMeta['meta_tags']);
    }
}
$finalMeta = !empty($currentMeta) ? json_encode($currentMeta, JSON_UNESCAPED_UNICODE) : null;
$requiresDatePermission = $created_at_in !== '' || $updated_at_in !== '';

try {
    $publicationEvent = null;
    shortcode_collection_layout_content_mutation($pdo, static function () use ($pdo, $title, $slug, $content, $youtube, $thumbnail, $thumbnailMediaIdInput, $status, $publishAtUtc, $requestedStatus, $finalMeta, $final_creator, $final_created, $final_updated, $id, $categories, $uid, $requiresDatePermission, $created_at_in, $sidebarOverride, $metaDescription, &$publicationEvent): void {
    $pdo->beginTransaction();
    try {

    if (!authorization_lock_actor_permissions($pdo, $uid)) {
        throw new DomainException('Post actor permission lock failed.');
    }
    if (!user_can($pdo, $uid, 'core.posts.unfiltered_html')) {
        $content = cms_sanitize_restricted_html($content);
    }

    $lock = $pdo->prepare("SELECT id, title, slug, content, meta, youtube, created_by, status, status_revision, publish_at_utc, created_at, updated_at, thumbnail, thumbnail_media_id FROM posts WHERE id = :id AND type = 'article' AND is_deleted = 0 FOR UPDATE");
    $lock->execute([':id' => $id]);
    $lockedPost = $lock->fetch(PDO::FETCH_ASSOC);
    $lockedOwnerId = (int)($lockedPost['created_by'] ?? 0);
    if (!authorization_lock_owner_contexts($pdo, [$lockedOwnerId])) {
        throw new DomainException('Post owner context lock failed.');
    }
    if (!$lockedPost || !user_can($pdo, $uid, 'core.posts.update', ['owner_id' => $lockedOwnerId])) {
        throw new DomainException('Post update permission changed.');
    }
    $lockedEditorStatus = apply_filters('admin_post_editor_status', (string)($lockedPost['status'] ?? 'draft'), $lockedPost, $pdo);
    if (!is_string($lockedEditorStatus) || !in_array($lockedEditorStatus, ['draft', 'published', 'private'], true)) {
        throw new DomainException('Post editor status is invalid.');
    }
    $lockedEditorStatus = content_schedule_editor_status($lockedEditorStatus, $lockedPost);
    if (content_schedule_transition_error($lockedEditorStatus, $requestedStatus) !== null) {
        throw new DomainException('Published content cannot be scheduled directly.');
    }
    if (($lockedEditorStatus !== 'draft' || $requestedStatus !== 'draft')
        && !user_can($pdo, $uid, 'core.posts.publish', ['owner_id' => $lockedOwnerId])) {
        throw new DomainException('Post publish permission changed.');
    }
    if ($requiresDatePermission && !user_can($pdo, $uid, 'core.posts.change_dates', ['owner_id' => $lockedOwnerId])) {
        throw new DomainException('Post date permission changed.');
    }
    if ($final_creator !== $lockedOwnerId
        && !user_can($pdo, $uid, 'core.posts.change_owner', ['owner_id' => $lockedOwnerId])) {
        throw new DomainException('Post owner permission changed.');
    }
    if ($final_creator !== $lockedOwnerId) {
        $ownerLock = $pdo->prepare('SELECT id FROM users WHERE id = :id AND is_deleted = 0 AND is_locked = 0 FOR UPDATE');
        $ownerLock->execute([':id' => $final_creator]);
        if (!$ownerLock->fetchColumn()) throw new DomainException('Post owner target changed.');
    }
    $slugLock = $pdo->prepare("SELECT id FROM posts WHERE slug = :slug AND id != :id AND type IN ('article', 'page', 'theme') AND is_deleted = 0 LIMIT 1 FOR UPDATE");
    $slugLock->execute([':slug' => $slug, ':id' => $id]);
    if ($slugLock->fetchColumn()) throw new DomainException('Post slug changed.');
    $effectiveCreatedAt = $created_at_in !== '' ? $final_created : (string)$lockedPost['created_at'];
    $thumbnailMediaId = array_key_exists('thumbnail_media_id', $_POST)
        ? media_validate_featured_selection($pdo, $thumbnailMediaIdInput, $thumbnail, $uid, true)
        : ((string)($lockedPost['thumbnail'] ?? '') === (string)$thumbnail ? (int)($lockedPost['thumbnail_media_id'] ?? 0) ?: null : null);

    $upd = $pdo->prepare("\n        UPDATE posts\n        SET title      = :title,\n            slug       = :slug,\n            content    = :content,\n            youtube    = :youtube,\n            thumbnail  = :thumbnail,\n            thumbnail_media_id = :thumbnail_media_id,\n            status_revision = status_revision + IF(status <> :revision_status OR NOT (publish_at_utc <=> :revision_publish_at_utc), 1, 0),\n            status     = :status,\n            publish_at_utc = :publish_at_utc,\n            meta       = :meta,\n            created_by = :created_by,\n            created_at = :created_at,\n            updated_at = :updated_at,\n            updated_by = :updated_by\n        WHERE id = :id\n          AND type = 'article'\n          AND is_deleted = 0\n        LIMIT 1\n    ");

    $ok = $upd->execute([
        ':title'      => $title,
        ':slug'       => $slug,
        ':content'    => $content,
        ':youtube'    => $youtube,
        ':thumbnail'  => $thumbnail,
        ':thumbnail_media_id' => $thumbnailMediaId,
        ':status'     => $status,
        ':revision_status' => $status,
        ':revision_publish_at_utc' => $publishAtUtc,
        ':publish_at_utc' => $publishAtUtc,
        ':meta'       => $finalMeta,
        ':created_by' => $final_creator,
        ':created_at' => $effectiveCreatedAt,
        ':updated_at' => $final_updated,
        ':updated_by' => $uid,
        ':id'         => $id,
    ]);

    if (!$ok) throw new RuntimeException('DB update failed.');

    $cats = array_values(array_unique(array_filter(array_map('intval', $categories), fn($v) => $v > 0)));
    $protectedCategoryIds = [];
    $currentCategoryStmt = $pdo->prepare(
        'SELECT c.id, c.created_by
         FROM post_categories pc
         JOIN categories c ON c.id = pc.category_id
         WHERE pc.post_id = :post_id'
    );
    $currentCategoryStmt->execute([':post_id' => $id]);
    $currentCategoryRows = $currentCategoryStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $previousCategoryIds = array_values(array_map('intval', array_column($currentCategoryRows, 'id')));
    sort($previousCategoryIds, SORT_NUMERIC);
    if (!authorization_lock_owner_contexts($pdo, array_column($currentCategoryRows, 'created_by'))) {
        throw new DomainException('Category owner context lock failed.');
    }
    foreach ($currentCategoryRows as $currentCategory) {
        if (!user_can($pdo, $uid, 'core.categories.read', ['owner_id' => (int)($currentCategory['created_by'] ?? 0)])) {
            $protectedCategoryIds[] = (int)$currentCategory['id'];
        }
    }
    if (!empty($cats)) {
        $ph = implode(',', array_fill(0, count($cats), '?'));
        $v = $pdo->prepare("SELECT id, created_by FROM categories WHERE id IN ($ph) AND is_deleted = 0 FOR UPDATE");
        $v->execute($cats);
        $categoryRows = $v->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($categoryRows) !== count($cats)) throw new DomainException('Category selection changed.');
        if (!authorization_lock_owner_contexts($pdo, array_column($categoryRows, 'created_by'))) {
            throw new DomainException('Category owner context lock failed.');
        }
        foreach ($categoryRows as $categoryRow) {
            if (!user_can($pdo, $uid, 'core.categories.read', ['owner_id' => (int)($categoryRow['created_by'] ?? 0)])) {
                throw new DomainException('Category permission changed.');
            }
        }
    }
    $cats = array_values(array_unique(array_merge($cats, $protectedCategoryIds)));

    $pdo->prepare("DELETE FROM post_categories WHERE post_id = :pid")->execute([':pid' => $id]);

    if (!empty($cats)) {
        $insC = $pdo->prepare("\n            INSERT INTO post_categories (post_id, category_id, assigned_by)\n            VALUES (:pid, :cid, :by)\n        ");
        foreach ($cats as $cid) {
            $insC->execute([
                ':pid' => $id,
                ':cid' => (int)$cid,
                ':by'  => $uid,
            ]);
        }
    }

    $hookInput = array_replace($_POST, [
        'title' => $title,
        'slug' => $slug,
        'content' => $content,
        'status' => $status,
        'editor_status' => $requestedStatus,
        'publish_at_utc' => $publishAtUtc,
        'youtube' => $youtube,
        'thumbnail' => $thumbnail,
        'categories' => $cats,
        'previous_created_by' => $lockedOwnerId,
        'created_by' => $final_creator,
        'updated_by' => $uid,
        'created_at' => $effectiveCreatedAt,
        'updated_at' => $final_updated,
        'sidebar_override' => $sidebarOverride,
        'meta_description' => $metaDescription,
    ]);
    do_action('admin_post_before_edit_commit', $id, $pdo, $hookInput);
    $finalCategoryIds = $cats;
    sort($finalCategoryIds, SORT_NUMERIC);
    audit_log_content_event(
        $pdo,
        'article',
        'updated',
        $uid,
        $id,
        $title,
        'admin.posts.edit',
        [
            'title' => (string)$lockedPost['title'],
            'slug' => (string)$lockedPost['slug'],
            'content' => (string)$lockedPost['content'],
            'meta' => $lockedPost['meta'],
            'youtube' => $lockedPost['youtube'],
            'status' => (string)$lockedPost['status'],
            'publish_at_utc' => $lockedPost['publish_at_utc'],
            'owner_id' => $lockedOwnerId,
            'created_at' => (string)$lockedPost['created_at'],
            'updated_at' => (string)$lockedPost['updated_at'],
            'thumbnail_media_id' => isset($lockedPost['thumbnail_media_id']) ? (int)$lockedPost['thumbnail_media_id'] : null,
            'thumbnail' => $lockedPost['thumbnail'],
            'category_ids' => audit_log_id_set($previousCategoryIds),
        ],
        [
            'title' => $title,
            'slug' => $slug,
            'content' => $content,
            'meta' => $finalMeta,
            'youtube' => $youtube,
            'status' => $status,
            'publish_at_utc' => $publishAtUtc,
            'owner_id' => $final_creator,
            'created_at' => $effectiveCreatedAt,
            'updated_at' => $final_updated,
            'thumbnail_media_id' => $thumbnailMediaId,
            'thumbnail' => $thumbnail,
            'category_ids' => audit_log_id_set($finalCategoryIds),
        ],
        ['redacted_fields' => ['content', 'meta', 'thumbnail']]
    );
    if ((string)$lockedPost['status'] !== 'published' && $status === 'published') {
        $publicationEvent = content_status_published_create(
            $pdo,
            $id,
            $uid,
            'admin.posts.edit',
            (string)$lockedPost['status'],
            (int)$lockedPost['status_revision'] + 1
        );
    }
    $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    });

    if (is_array($publicationEvent)) {
        content_status_published_notify_safely($pdo, $publicationEvent);
    }
    do_action('admin_post_after_edit', $id, $pdo, array_replace($_POST, [
        'status' => $status,
        'editor_status' => $requestedStatus,
        'publish_at_utc' => $publishAtUtc,
    ]));

    save_success_response(__('Article updated successfully.'), $return_to, [
        'post' => [
            'id'         => $id,
            'slug'       => $slug,
            'status'     => $status,
            'editor_status' => $requestedStatus,
            'publish_at_utc' => $publishAtUtc,
            'created_by' => $final_creator,
            'updated_at' => $final_updated,
            'youtube'    => $youtube,
        ],
        'updated_at' => $final_updated,
    ]);

} catch (Throwable $e) {
    error_log('posts/save.php error: ' . $e->getMessage());
    save_error_response([__('Failed to save post.')], $edit_return, 500);
}
