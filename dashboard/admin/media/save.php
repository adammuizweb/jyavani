<?php
declare(strict_types=1);

// /adiwira/admin/media/save.php
ob_start();
require_once __DIR__ . '/../_guard.php';

adiwira_cosmetic_404_on_direct_open();

[$uid, $role] = adiwira_require_editorial($pdo, true);
$isAdmin = ($role === 'admin');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    adiwira_json(['ok' => false, 'error' => __('Method not allowed')], 405);
}

$csrf = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if (!adiwira_csrf_validate($csrf)) {
    adiwira_json(['ok' => false, 'error' => __('CSRF invalid')], 419);
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    adiwira_json(['ok' => false, 'error' => __('Missing id')], 400);
}

$pickerSave = ($_POST['metadata_only'] ?? '') === '1';
if ($pickerSave) {
    try {
        $patch = media_picker_metadata_patch($_POST);
    } catch (InvalidArgumentException $e) {
        adiwira_json(['ok'=>false, 'error'=>__('Invalid image metadata.')], 422);
    }
}
$title   = trim((string)($_POST['title'] ?? ''));
$alt     = trim((string)($_POST['alt'] ?? ''));
$caption = trim((string)($_POST['caption'] ?? ''));
$credit  = trim((string)($_POST['credit'] ?? ''));

$target_url_raw       = trim((string)($_POST['target_url'] ?? ''));
$target_attribute_raw = trim((string)($_POST['target_attribute'] ?? ''));

$accessScope = strtolower(trim((string)($_POST['access_scope'] ?? '')));
if (!in_array($accessScope, ['public','editorial','admin'], true)) $accessScope = 'editorial';
$isDownloadable = !empty($_POST['is_downloadable']) ? 1 : 0;

$errors = [];

$link_url = null;
if ($target_url_raw !== '') {
    if (!filter_var($target_url_raw, FILTER_VALIDATE_URL)) {
        $errors[] = __('Invalid target URL. Use full URL starting with http:// or https://');
    } else {
        $parts = parse_url($target_url_raw);
        $scheme = isset($parts['scheme']) ? strtolower((string)$parts['scheme']) : '';
        if (!in_array($scheme, ['http', 'https'], true)) {
            $errors[] = __('Target URL must use http or https scheme');
        } else {
            $link_url = $target_url_raw;
        }
    }
}

$allowed = ['', '_self', '_blank', '_parent', '_top'];
$link_target = null;
if ($target_attribute_raw !== '') {
    if (!in_array($target_attribute_raw, $allowed, true)) {
        $errors[] = __('Invalid target attribute');
    } else {
        $link_target = $target_attribute_raw ?: null;
    }
}

if (!empty($errors)) {
    adiwira_json([
        'ok'     => false,
        'error' => __('Validation failed'),
        'errors' => $errors
    ], 400);
}

if (!function_exists('media_detect_link_columns')) {
    function media_detect_link_columns(PDO $pdo): array
    {
        $candidates = [
            'link_url',
            'link_target',
            'target_url',
            'target_attribute',
        ];

        $exists = [];
        foreach ($candidates as $col) {
            try {
                $st = $pdo->prepare("SHOW COLUMNS FROM media LIKE :col");
                $st->execute([':col' => $col]);
                $exists[$col] = (bool)$st->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                $exists[$col] = false;
            }
        }

        $urlColumn = null;
        $targetColumn = null;

        if ($exists['link_url']) {
            $urlColumn = 'link_url';
        } elseif ($exists['target_url']) {
            $urlColumn = 'target_url';
        }

        if ($exists['link_target']) {
            $targetColumn = 'link_target';
        } elseif ($exists['target_attribute']) {
            $targetColumn = 'target_attribute';
        }

        return [$urlColumn, $targetColumn];
    }
}

try {
    $pdo->beginTransaction();
    if (!authorization_lock_actor_permissions($pdo, $uid)) throw new DomainException('Media actor permission lock failed.');
    $mediaRow = media_load_live($pdo, $id, true);
    if (!$mediaRow || (!$isAdmin && (int)($mediaRow['user_id'] ?? 0) !== $uid)
        || !authorization_lock_owner_contexts($pdo, [(int)($mediaRow['user_id'] ?? 0)])
        || !user_can($pdo, $uid, 'core.media.update', ['owner_id' => (int)($mediaRow['user_id'] ?? 0)])) {
        throw new AssetLifecycleAccessDenied('Media update permission denied.');
    }
    $mediaContext = media_picker_context_from_request($_POST, ['surface' => 'admin.media.detail']);
    $mutationInput = $_POST;
    if ($pickerSave) {
        $pickerContext = $mediaContext;
        $revision = media_picker_metadata_revision($pdo, $mediaRow, $pickerContext, $uid, $role, true);
        if ($revision === null) throw new AssetLifecycleAccessDenied();
        if (!is_string($_POST['metadata_revision'] ?? null) || !hash_equals($revision, $_POST['metadata_revision'])) {
            throw new AssetLifecycleConflict();
        }
        // The picker is not a Library form. Only accept a bounded patch, and
        // let the extension build its Library input from the locked record.
        $mediaContext = media_extension_context(['surface'=>'admin.media.detail', 'consumer'=>'media-list',
            'resource_id'=>$id, 'content_locale'=>$pickerContext['content_locale']]);
        $mutationInput = apply_filters('media_picker_metadata_input', [], $patch, media_extension_input($_POST), $mediaRow, $pickerContext, $pdo);
        if (!is_array($mutationInput) || (!$patch && !$mutationInput)) throw new InvalidArgumentException();
    }
    $mutationMetadata = media_mutation_metadata($pdo, 'update', $mediaRow, $mutationInput, $mediaContext);
    $coreFields = is_array($mutationMetadata['core_fields'] ?? null) ? $mutationMetadata['core_fields'] : [];
    foreach (['title' => 255, 'alt' => 255, 'caption' => 65535, 'credit' => 255] as $field => $maxLength) {
        if ($pickerSave && (!array_key_exists($field, $patch) || array_key_exists($field, $coreFields))) {
            // Preserve NULL and whitespace exactly, including the source fingerprint.
            ${$field} = $mediaRow[$field];
        } elseif (array_key_exists($field, $coreFields) && is_string($coreFields[$field])) {
            if (strlen($coreFields[$field]) > $maxLength || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $coreFields[$field]) === 1) {
                throw new InvalidArgumentException('Invalid Core media field override.');
            }
            ${$field} = trim($coreFields[$field]);
        }
    }
    $event = resource_lifecycle_capture($pdo, 'media', 'update', [['row' => $mediaRow, 'artifacts' => []]], [
        'actor_id' => $uid,
        'source' => 'core.media_editor',
        'metadata' => $mutationMetadata,
    ]);

    [$urlColumn, $targetColumn] = $pickerSave ? [null, null] : media_detect_link_columns($pdo);

    $setParts = [
        'title = :title',
        'alt = :alt',
        'caption = :caption',
        'credit = :credit',
        'updated_at = NOW()',
    ];

    $exec = [
        ':title'   => $title,
        ':alt'     => $alt,
        ':caption' => $caption,
        ':credit'  => $credit,
        ':id'      => $id,
    ];

    $checkMediaCol = function (string $col) use ($pdo): bool {
        try { $st = $pdo->prepare("SELECT {$col} FROM media LIMIT 0"); $st->execute(); return true; }
        catch (Throwable $e) { return false; }
    };

    if (!$pickerSave && $checkMediaCol('access_scope') && $checkMediaCol('is_downloadable')) {
        $visibility = strtolower((string)($mediaRow['visibility'] ?? 'public'));

        if ($visibility === 'public') $accessScope = 'public';
        if ($visibility === 'private' && $accessScope === 'public') $accessScope = 'editorial';

        $setParts[] = 'access_scope = :access_scope';
        $setParts[] = 'is_downloadable = :is_downloadable';
        $exec[':access_scope'] = $accessScope;
        $exec[':is_downloadable'] = $isDownloadable;
    }

    if ($urlColumn !== null) {
        $setParts[] = $urlColumn . ' = :link_url';
        $exec[':link_url'] = $link_url;
    }

    if ($targetColumn !== null) {
        $setParts[] = $targetColumn . ' = :link_target';
        $exec[':link_target'] = $link_target;
    }

    $stmt = $pdo->prepare("
        UPDATE media
           SET " . implode(",\n               ", $setParts) . "
         WHERE id = :id
           AND is_deleted = 0
         LIMIT 1
    ");

    $stmt->execute($exec);
    $after = media_load_live($pdo, $id, true);
    if ($after === null) throw new AssetLifecycleConflict('Media is no longer active.');
    $items = $event['items'];
    $items[0]['after'] = $after;
    $event = resource_lifecycle_before_commit($pdo, $event, ['items' => $items, 'result' => ['affected' => 1]]);
    audit_editor_change($pdo, $uid, 'media', (string)$id, $mediaRow, $after, $event['event_id']);
    if ($pickerSave) $savedMedia = media_picker_data($pdo, $after, $pickerContext, $uid, $role);
    if (!$pdo->commit()) throw new RuntimeException('Unable to commit media update.');
    asset_lifecycle_committed($pdo, $event);
    if ($pickerSave) adiwira_json(['ok'=>true, 'id'=>$id, 'media'=>$savedMedia], 200);
    $response = [
        'ok' => true,
        'id' => $id,
        'updated' => [
            'title'            => $title,
            'alt'              => $alt,
            'caption'          => $caption,
            'credit'           => $credit,
            'link_url'         => $link_url,
            'link_target'      => $link_target,
            'target_url'       => $link_url,
            'target_attribute' => $link_target,
        ],
    ];
    try {
        $refreshed = media_load_live($pdo, $id);
        if ($refreshed !== null) $response = media_mutation_response($pdo, 'update', $refreshed, $mediaContext, $response, $mutationMetadata);
    } catch (Throwable $responseError) {
        error_log('media/save.php response extension error: ' . $responseError->getMessage());
    }
    adiwira_json($response, 200);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($pickerSave && $e instanceof AssetLifecycleConflict) {
        adiwira_json(['ok'=>false, 'error'=>__('Image details changed. Reopen the image and try again.')], 409);
    }
    if ($pickerSave && $e instanceof InvalidArgumentException) {
        adiwira_json(['ok'=>false, 'error'=>__('Invalid image metadata.')], 422);
    }
    if ($pickerSave && $e instanceof MediaMetadataRejected) {
        adiwira_json(['ok'=>false, 'error'=>$e->getMessage()], 422);
    }
    error_log('media/save.php error: ' . $e->getMessage());
    adiwira_json([
        'ok'    => false,
        'error' => $e instanceof AssetLifecycleAccessDenied ? __('Access denied.') : __('DB error'),
    ], $e instanceof AssetLifecycleAccessDenied ? 403 : 500);
}
