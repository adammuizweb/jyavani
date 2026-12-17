<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$mediaPublicFixture = sys_get_temp_dir() . '/jy-media-public-' . bin2hex(random_bytes(8));
mkdir($mediaPublicFixture . '/static/img/contract', 0770, true);
define('PUBLIC_PATH', $mediaPublicFixture);
register_shutdown_function(static function () use ($mediaPublicFixture): void {
    @unlink($mediaPublicFixture . '/static/img/contract/image.png');
    @unlink($mediaPublicFixture . '/static/img/contract/link.png');
    @rmdir($mediaPublicFixture . '/static/img/contract');
    @rmdir($mediaPublicFixture . '/static/img');
    @rmdir($mediaPublicFixture . '/static');
    @rmdir($mediaPublicFixture);
});
require_once $root . '/cfg/helpers/hooks.php';
require_once $root . '/cfg/helpers/resource_lifecycle.php';
require_once $root . '/cfg/helpers/authorization.php';
require_once $root . '/cfg/helpers/media_helpers.php';
require_once $root . '/cfg/helpers/cms_content.php';
require_once $root . '/cfg/helpers/widget_helper.php';
require_once $root . '/cfg/helpers/asset_lifecycle.php';
require_once $root . '/app/controllers/PostController.php';

$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$context = media_picker_context_from_request([
    'media_surface' => 'admin.content.editor', 'media_consumer' => 'post',
    'media_resource_id' => '42', 'media_field' => 'featured', 'media_content_locale' => 'pt-BR',
    'media_selection_mode' => 'review',
]);
$check($context === ['schema' => 2, 'surface' => 'admin.content.editor', 'consumer' => 'post', 'resource_id' => 42, 'field' => 'featured', 'content_locale' => 'pt-BR', 'selection_mode' => 'review', 'allow_edit' => false, 'allow_delete' => false],
    'picker context has a stable validated structure');
$invalid = media_extension_context(['surface' => '../bad', 'consumer' => str_repeat('x', 101), 'selection_mode' => 'later']);
$check($invalid['surface'] === 'media' && $invalid['consumer'] === null && $invalid['selection_mode'] === 'immediate',
    'unsafe context values and selection modes fail to bounded defaults');
$managed = media_extension_context(['surface' => 'admin.media.detail'], ['allow_edit' => true, 'allow_delete' => true]);
$check($managed['allow_edit'] === true && $managed['allow_delete'] === true
    && media_picker_context_from_request(['media_allow_edit' => '1', 'media_allow_delete' => '1'])['allow_edit'] === false,
    'management capabilities are trusted defaults and cannot be enabled through picker query parameters');
$pickerQuery = media_picker_query($context, 'picker-123');
$check(str_contains($pickerQuery, 'media_resource_id=42') && str_contains($pickerQuery, 'media_content_locale=pt-BR')
    && str_contains($pickerQuery, 'media_selection_mode=review') && str_contains($pickerQuery, 'media_picker_id=picker-123'),
    'validated context serializes for modal routes');
$check(media_picker_id_from_request(['media_picker_id' => 'picker-123']) === 'picker-123'
    && media_picker_id_from_request(['media_picker_id' => '../picker']) === null, 'picker correlation identifiers are bounded and validated');

$pdo = new PDO('sqlite::memory:');
$processingFields = static fn(array $owners): array => $owners + ['processor'=>['convert']];
add_filter('media_upload_processing_fields', $processingFields);
$check(!media_upload_has_persistent_fields(['processor'=>['convert'=>'0']])
    && !media_upload_has_persistent_fields(['processor'=>['convert'=>'1']])
    && media_upload_has_persistent_fields(['processor'=>['convert'=>'1','profile'=>'de']])
    && media_upload_has_persistent_fields(['processor'=>['convert'=>'1'],'library'=>['convert'=>'1']])
    && media_upload_has_persistent_fields(['processor'=>['convert'=>['1']]]),
    'only registered scalar preprocessing controls allow reuse without dropping extension metadata');
remove_filter('media_upload_processing_fields', $processingFields);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE media (id INTEGER PRIMARY KEY, url TEXT, filename TEXT, mime TEXT, size INTEGER, width INTEGER, height INTEGER, title TEXT, alt TEXT, caption TEXT, credit TEXT, target_url TEXT, target_attribute TEXT, visibility TEXT, storage_disk TEXT, storage_path TEXT, access_scope TEXT, is_downloadable INTEGER, user_id INTEGER, is_deleted INTEGER)');
$pdo->exec("INSERT INTO media VALUES (1, '/static/img/live.jpg', 'live.jpg', 'image/jpeg', 10, 20, 30, 'Base', 'Alt', 'Caption', 'Credit', NULL, NULL, 'public', 'public', 'secret/path.jpg', 'public', 1, 9, 0)");
$pdo->exec("INSERT INTO media VALUES (2, '/private/media/view/?id=2', 'private.jpg', 'image/jpeg', 10, 20, 30, 'Private', '', '', '', NULL, NULL, 'private', 'private', 'secret/private.jpg', 'editorial', 0, 9, 0)");
$pdo->exec("INSERT INTO media VALUES (3, '/static/img/deleted.jpg', 'deleted.jpg', 'image/jpeg', 10, 20, 30, '', '', '', '', NULL, NULL, 'public', 'public', 'deleted.jpg', 'public', 1, 9, 1)");
$pdo->exec("INSERT INTO media VALUES (4, '/static/img/protected.jpg', 'protected.jpg', 'image/jpeg', 10, 20, 30, 'Protected', '', '', '', NULL, NULL, 'public', 'public', 'protected.jpg', 'editorial', 1, 9, 0)");
$check(media_load_live($pdo, 1)['title'] === 'Base' && media_load_live($pdo, 3) === null, 'live-row loading excludes trashed media');
$safe = media_filter_data($pdo, media_load_live($pdo, 1), $context);
$check($safe['url'] === '/static/img/live.jpg' && !array_key_exists('storage_path', $safe) && !array_key_exists('user_id', $safe),
    'client projection omits storage and ownership data');
$check(media_client_url(media_load_live($pdo, 2), false) === null && media_client_url(media_load_live($pdo, 2), true) === '/private/media/view/?id=2',
    'private media requires explicit protected access');
$check(media_client_url(media_load_live($pdo, 4), false) === null
    && media_client_url(media_load_live($pdo, 4), true) === '/private/media/view/?id=4'
    && media_filter_data($pdo, media_load_live($pdo, 4), $context, true)['url'] === '/private/media/view/?id=4',
    'nonpublic scope on public disk always projects through the protected controller');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
file_put_contents($mediaPublicFixture . '/static/img/contract/image.png', $png);
$publicFileRow = array_replace(media_load_live($pdo, 1), [
    'url' => '/static/img/contract/image.png', 'filename' => 'image.png', 'mime' => 'image/png',
    'size' => strlen($png), 'storage_path' => 'contract/image.png', 'content_hash' => hash('sha256', $png),
]);
$descriptor = media_public_file_descriptor($publicFileRow);
$getPlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET']) : [];
$headPlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'HEAD']) : [];
$cachedPlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET', 'HTTP_IF_NONE_MATCH' => $descriptor['etag']]) : [];
$rangePlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET', 'HTTP_RANGE' => 'bytes=1-3']) : [];
$invalidRangePlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET', 'HTTP_RANGE' => 'bytes=999-1000']) : [];
$multiRangePlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET', 'HTTP_RANGE' => 'bytes=0-1,4-5']) : [];
$weakCachedPlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET', 'HTTP_IF_NONE_MATCH' => substr($descriptor['etag'], 2)]) : [];
$invalidDatePlan = is_array($descriptor) ? media_public_file_response_plan($descriptor, ['REQUEST_METHOD' => 'GET', 'HTTP_IF_MODIFIED_SINCE' => 'tomorrow']) : [];
$check(is_array($descriptor) && $descriptor['mime'] === 'image/png' && $descriptor['size'] === strlen($png)
    && $getPlan['status'] === 200 && $getPlan['send_body'] === true && $getPlan['headers']['Content-Length'] === (string)strlen($png)
    && $headPlan['status'] === 200 && $headPlan['send_body'] === false
    && $cachedPlan['status'] === 304 && $rangePlan['status'] === 206 && $rangePlan['offset'] === 1 && $rangePlan['length'] === 3
    && $invalidRangePlan['status'] === 416 && $multiRangePlan['status'] === 200
    && $weakCachedPlan['status'] === 304 && $invalidDatePlan['status'] === 200,
    'public media response resolves one contained image and plans GET, HEAD, cache, and byte-range responses');
$privateFileRow = array_replace($publicFileRow, ['visibility' => 'private']);
$externalFileRow = array_replace($publicFileRow, ['url' => 'https://cdn.example/image.png', 'storage_path' => 'missing.png']);
$traversalFileRow = array_replace($publicFileRow, ['storage_path' => '../image.png']);
$symlinkRejected = true;
if (function_exists('symlink') && @symlink($mediaPublicFixture . '/static/img/contract/image.png', $mediaPublicFixture . '/static/img/contract/link.png')) {
    $symlinkRejected = media_public_file_descriptor(array_replace($publicFileRow, ['storage_path' => 'contract/link.png'])) === null;
}
$check(media_public_file_descriptor($privateFileRow) === null
    && media_public_file_descriptor($externalFileRow) === null
    && media_public_file_descriptor($traversalFileRow) === null
    && $symlinkRejected,
    'public media response rejects private, unmanaged, traversal, and symlink-backed media');
$changedIdentity = $descriptor;
$changedIdentity['inode']++;
$check(media_public_file_identity_matches($descriptor, lstat($descriptor['path']))
    && !media_public_file_identity_matches($changedIdentity, lstat($descriptor['path'])),
    'public media streaming binds the opened regular file to the validated filesystem identity');
$check(!media_projected_url_is_valid('/private/media/view/?id=999', false)
    && !media_projected_url_is_valid('/private/media/view/?id=999', true, '/private/media/view/?id=2')
    && media_projected_url_is_valid('/private/media/view/?id=2', true, '/private/media/view/?id=2'),
    'projected protected URLs cannot be introduced or switched by filters');

add_filter('media_data', static function (array $data, array $row, array $ctx): array {
    if ($ctx['content_locale'] === 'pt-BR') $data['alt'] = 'Localized alt';
    $data['extensions']['example.extension'] = ['available' => ['en', 'pt-BR']];
    $data['storage_path'] = 'must-not-leak';
    return $data;
});
$filtered = media_filter_data($pdo, media_load_live($pdo, 1), $context);
$check($filtered['alt'] === 'Localized alt' && !isset($filtered['storage_path'])
    && $filtered['extensions'] === ['example.extension' => ['available' => ['en', 'pt-BR']]],
    'media filters expose bounded extension payloads without expanding the safe projection');
$malformedFilter = static function (array $data): array {
    $data['id'] = 2;
    $data['url'] = 'javascript:alert(1)';
    $data['title'] = ['not', 'text'];
    $data['visibility'] = 'private';
    $data['storage_path'] = 'must-not-leak';
    return $data;
};
add_filter('media_data', $malformedFilter, 20);
$hardened = media_filter_data($pdo, media_load_live($pdo, 1), $context);
$check($hardened['id'] === 1 && $hardened['url'] === '/static/img/live.jpg' && $hardened['title'] === 'Base'
    && $hardened['visibility'] === 'public' && !isset($hardened['storage_path']),
    'media projection rejects malformed identity, URL, metadata, and security changes');
remove_filter('media_data', $malformedFilter, 20);

$authorized = [media_load_live($pdo, 1), media_load_live($pdo, 2)];
$restricted = media_filter_authorized_rows($authorized, [
    ['id' => 2, 'title' => 'Decorated', 'user_id' => 999, 'visibility' => 'public', 'storage_path' => 'leak.jpg'],
    ['id' => 999, 'title' => 'Injected'],
]);
$check(count($restricted) === 1 && $restricted[0]['id'] === 2 && $restricted[0]['title'] === 'Decorated'
    && $restricted[0]['user_id'] === 9 && $restricted[0]['visibility'] === 'private'
    && $restricted[0]['storage_path'] === 'secret/private.jpg',
    'list filtering may remove, reorder, or decorate but cannot inject identities or alter authorization fields');
$featured = media_resolve_featured($pdo, ['id' => 8, 'thumbnail_media_id' => 1, 'thumbnail' => 'https://legacy.example/image.jpg'], $context);
$fallback = media_resolve_featured($pdo, ['id' => 9, 'thumbnail_media_id' => null, 'thumbnail' => 'https://legacy.example/image.jpg'], $context);
$missingIdentity = media_resolve_featured($pdo, ['id' => 10, 'thumbnail_media_id' => 999, 'thumbnail' => 'https://legacy.example/image.jpg'], $context);
$protectedIdentity = media_resolve_featured($pdo, ['id' => 11, 'thumbnail_media_id' => 4, 'thumbnail' => 'https://legacy.example/image.jpg'], $context);
$trashedIdentity = media_resolve_featured($pdo, ['id' => 12, 'thumbnail_media_id' => 3, 'thumbnail' => 'https://legacy.example/image.jpg'], $context);
$check($featured['id'] === 1 && $featured['alt'] === 'Localized alt' && $fallback['id'] === null && $fallback['url'] === 'https://legacy.example/image.jpg',
    'featured resolution prefers live identity and preserves legacy URL fallback');
$check($missingIdentity === null && $protectedIdentity === null && $trashedIdentity === null,
    'associated missing, trashed, or protected media never falls back to the legacy URL');
$malformedFeatured = static fn(): array => [
    'id' => 2, 'url' => '/static/img/live.jpg', 'title' => ['invalid'], 'storage_path' => 'must-not-leak',
];
add_filter('featured_media', $malformedFeatured);
$hardenedFeatured = media_resolve_featured($pdo, ['id' => 8, 'thumbnail_media_id' => 1, 'thumbnail' => 'https://legacy.example/image.jpg'], $context);
$check($hardenedFeatured['id'] === 1 && $hardenedFeatured['url'] === '/static/img/live.jpg'
    && !isset($hardenedFeatured['storage_path']), 'featured filtering rejects switched identities and raw fields');
remove_filter('featured_media', $malformedFeatured);
$suppressFeatured = static fn(): null => null;
add_filter('featured_media', $suppressFeatured);
$suppressedPosts = [
    ['id' => 10, 'thumbnail_media_id' => 1, 'thumbnail' => 'https://legacy.example/image.jpg'],
    ['id' => 11, 'thumbnail_media_id' => 1, 'thumbnail' => 'https://legacy.example/image.jpg', 'youtube' => 'https://youtu.be/abcdefghijk'],
];
media_normalize_featured_posts($pdo, $suppressedPosts, $context);
$check(PostController::resolve_post_display_image($suppressedPosts[0]) === null
    && $suppressedPosts[0]['thumbnail'] === null
    && PostController::resolve_post_display_image($suppressedPosts[1]) === 'https://img.youtube.com/vi/abcdefghijk/hqdefault.jpg',
    'featured null suppresses canonical fallback while preserving YouTube-first behavior');
remove_filter('featured_media', $suppressFeatured);
$youtubePosts = [[
    'id' => 12, 'youtube' => 'https://youtu.be/abcdefghijk', 'thumbnail_media_id' => 1,
    'thumbnail' => '/static/img/live.jpg',
]];
media_normalize_featured_posts($pdo, $youtubePosts, $context);
$check($youtubePosts[0]['display_image'] === 'https://img.youtube.com/vi/abcdefghijk/hqdefault.jpg'
    && media_post_display_url($youtubePosts[0]) === $youtubePosts[0]['display_image'],
    'shared collection normalization preserves YouTube-first display precedence');
$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, content TEXT, type TEXT, meta TEXT, youtube TEXT, thumbnail TEXT, thumbnail_media_id INTEGER, status TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT, sort_order INTEGER, is_deleted INTEGER)');
$pdo->exec("INSERT INTO posts VALUES (30,'Video','video','<p>Body</p>','article',NULL,'https://youtu.be/abcdefghijk','/static/img/live.jpg',1,'published',9,'2026-01-01','2026-01-01',0,0)");
$cmsRows = cms_posts_fetch($pdo, ['limit' => 1]);
$widgetRows = widget_fetch_recent_posts($pdo, 1);
$check(($cmsRows[0]['display_image'] ?? null) === 'https://img.youtube.com/vi/abcdefghijk/hqdefault.jpg'
    && ($widgetRows[0]['display_image'] ?? null) === 'https://img.youtube.com/vi/abcdefghijk/hqdefault.jpg',
    'CMS and recent-widget collection helpers apply identical YouTube-first normalization at runtime');

$mutationFilter = static function (array $metadata, string $operation, array $row, array $input): array {
    $metadata['saved'] = $input['example.extension']['locale'] ?? null;
    return $metadata;
};
add_filter('media_mutation_metadata', $mutationFilter);
$mutationMetadata = media_mutation_metadata($pdo, 'update', media_load_live($pdo, 1), [
    'title' => 'Core value',
    'media_extension' => [
        'example.extension' => ['locale' => 'pt-BR', 'oversized' => str_repeat('x', 5000)],
        '../invalid' => ['field' => 'ignored'],
    ],
], $context);
$check($mutationMetadata['saved'] === 'pt-BR'
    && $mutationMetadata['extension_input'] === ['example.extension' => ['locale' => 'pt-BR']],
    'mutation metadata receives only bounded namespaced extension input');
$tooManyFields = [];
for ($index = 0; $index < 101; $index++) $tooManyFields['field' . $index] = 'value';
$check(media_extension_input(['media_extension' => ['example.extension' => $tooManyFields]]) === [],
    'direct requests cannot exceed the extension field-count bound');
$responseFilter = static function (array $response): array {
    $response['id'] = 999;
    $response['media'] = ['id' => 999, 'url' => 'javascript:bad'];
    $response['extensions']['example.extension'] = ['admin_state' => ['locale' => 'pt-BR']];
    return $response;
};
add_filter('media_mutation_response', $responseFilter);
$mutationResponse = media_mutation_response($pdo, 'update', media_load_live($pdo, 1), $context, ['updated' => ['title' => 'Base']]);
$check($mutationResponse['id'] === 1 && $mutationResponse['media']['id'] === 1
    && $mutationResponse['media']['alt'] === 'Localized alt' && $mutationResponse['context'] === $context
    && $mutationResponse['extensions']['example.extension']['admin_state']['locale'] === 'pt-BR',
    'mutation responses preserve canonical refreshed media and bounded extension admin state');
remove_filter('media_mutation_response', $responseFilter);

$pdo->beginTransaction();
$createEvent = resource_lifecycle_capture($pdo, 'media', 'create', [['row' => media_load_live($pdo, 1), 'artifacts' => []]], [
    'actor_id' => 9, 'source' => 'core.contract', 'metadata' => [],
]);
$updateEvent = resource_lifecycle_capture($pdo, 'media', 'update', [['row' => media_load_live($pdo, 1), 'artifacts' => []]], [
    'actor_id' => 9, 'source' => 'core.contract', 'metadata' => [],
]);
$pdo->rollBack();
$check($createEvent['items'][0]['before'] === null && $updateEvent['items'][0]['before']['id'] === 1,
    'media lifecycle provider distinguishes create and update snapshots at runtime');

$pdo->exec('CREATE TABLE media_extension_metadata (media_id INTEGER, locale TEXT)');
$persistMetadata = static function (array $event, ResourceLifecycleDatabase $database): void {
    $locale = $event['metadata']['extension_input']['example.extension']['locale'] ?? null;
    if ($event['resource'] !== 'media' || $event['operation'] !== 'update' || !is_string($locale)) return;
    $stmt = $database->prepare('INSERT INTO media_extension_metadata (media_id, locale) VALUES (?, ?)');
    $stmt->execute([(int)$event['items'][0]['id'], $locale]);
};
add_action('resource_lifecycle_before_commit', $persistMetadata);
$pdo->beginTransaction();
$event = resource_lifecycle_capture($pdo, 'media', 'update', [['row' => media_load_live($pdo, 1), 'artifacts' => []]], [
    'actor_id' => 9, 'source' => 'core.contract', 'metadata' => $mutationMetadata,
]);
$changedItems = $event['items'];
$changedItems[0]['after'] = array_replace($changedItems[0]['before'], ['title' => 'Changed']);
$ready = resource_lifecycle_before_commit($pdo, $event, ['items' => $changedItems, 'result' => ['affected' => 1]]);
$persisted = $pdo->query('SELECT media_id, locale FROM media_extension_metadata')->fetch(PDO::FETCH_ASSOC);
$pdo->rollBack();
$check($ready['items'][0]['before']['title'] === 'Base' && $ready['items'][0]['after']['title'] === 'Changed'
    && $persisted === ['media_id' => 1, 'locale' => 'pt-BR'],
    'before-commit listeners receive immutable before, intended after, and extension input inside the transaction');
remove_action('resource_lifecycle_before_commit', $persistMetadata);
remove_filter('media_mutation_metadata', $mutationFilter);

$preflightCalls = [];
$pdo->exec('CREATE TABLE media_publication_preflight (filename TEXT, locale TEXT)');
$preflightListener = static function (array $candidate, array $ctx, array $input, ResourceLifecycleDatabase $database) use (&$preflightCalls): void {
    $preflightCalls[] = [$candidate['filename'], $ctx['content_locale'], $database->inTransaction()];
    $stmt = $database->prepare('INSERT INTO media_publication_preflight (filename, locale) VALUES (?, ?)');
    $stmt->execute([$candidate['filename'], $input['example.extension']['locale'] ?? '']);
};
add_action('media_create_before_publication', $preflightListener);
$candidate = [
    'schema' => 2, 'filename' => 'candidate.jpg', 'mime' => 'image/jpeg', 'ext' => 'jpg',
    'size' => 10, 'width' => 20, 'height' => 30, 'url' => '/static/img/2026/01/candidate.jpg',
    'content_hash' => str_repeat('a', 64),
    'visibility' => 'public', 'storage_disk' => 'public', 'access_scope' => 'public', 'is_downloadable' => 1,
];
$pdo->beginTransaction();
media_create_before_publication($pdo, $candidate, $context, ['example.extension' => ['locale' => 'pt-BR']]);
$preflightRow = $pdo->query('SELECT filename, locale FROM media_publication_preflight')->fetch(PDO::FETCH_ASSOC);
$pdo->rollBack();
$check($preflightCalls === [['candidate.jpg', 'pt-BR', true]]
    && $preflightRow === ['filename' => 'candidate.jpg', 'locale' => 'pt-BR'],
    'create pre-publication listeners run transactionally with bounded candidate and extension input');
remove_action('media_create_before_publication', $preflightListener);

$auth = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$auth->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
$auth->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, username TEXT, name TEXT, role TEXT, is_site_owner INTEGER, is_deleted INTEGER, is_locked INTEGER)');
$auth->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, slug TEXT, name TEXT, authority_rank INTEGER, is_system INTEGER)');
$auth->exec('CREATE TABLE permissions (permission_key TEXT PRIMARY KEY, provider TEXT, resource TEXT, action TEXT, label TEXT, supports_scope INTEGER, is_delegable INTEGER, is_active INTEGER)');
$auth->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER, expires_at TEXT)');
$auth->exec('CREATE TABLE role_permissions (role_id INTEGER, permission_key TEXT, scope TEXT)');
$auth->exec('CREATE TABLE authorized_media (id INTEGER PRIMARY KEY, user_id INTEGER)');
$auth->exec('CREATE TABLE media (id INTEGER PRIMARY KEY, user_id INTEGER, content_hash TEXT, is_deleted INTEGER)');
$auth->exec("INSERT INTO users VALUES (10,'own@test','own','Own','author',0,0,0),(11,'other@test','other','Other','author',0,0,0),(12,'admin@test','admin','Admin','admin',0,0,0)");
$auth->exec("INSERT INTO roles VALUES (1,'author','Author',10,1),(2,'admin','Admin',100,1)");
$auth->exec("INSERT INTO permissions VALUES ('core.media.read','core','media','read','Read media',1,1,1)");
$auth->exec("INSERT INTO user_roles VALUES (10,1,NULL),(11,1,NULL),(12,2,NULL)");
$auth->exec("INSERT INTO role_permissions VALUES (1,'core.media.read','own'),(2,'core.media.read','any')");
$auth->exec('INSERT INTO authorized_media VALUES (1,10),(2,11)');
$auth->exec("INSERT INTO media VALUES (1,10,'" . str_repeat('a', 64) . "',0),(2,11,'" . str_repeat('a', 64) . "',0),(3,10,'" . str_repeat('b', 64) . "',1)");
$ownRead = authorization_owner_scope_condition($auth, 10, 'core.media.read', 'authorized_media.user_id', 'contract_media_read');
$readStmt = $auth->prepare('SELECT id FROM authorized_media WHERE ' . ($ownRead['sql'] ?? '0=1') . ' ORDER BY id');
$readStmt->execute($ownRead['params'] ?? []);
$check(media_user_can_read($auth, 10, ['id' => 1, 'user_id' => 10])
    && !media_user_can_read($auth, 10, ['id' => 2, 'user_id' => 11])
    && media_user_can_read($auth, 12, ['id' => 2, 'user_id' => 11])
    && array_map('intval', $readStmt->fetchAll(PDO::FETCH_COLUMN)) === [1],
    'media read permission enforces owner context consistently for details, rows, and counts');

function app_site_origin(?PDO $pdo = null): string { return 'https://example.test'; }
$auth->exec('ALTER TABLE media ADD COLUMN url TEXT');
$auth->exec("UPDATE media SET url = '/static/img/example.jpg'");
$pickerContext = media_extension_context(['surface'=>'admin.content.editor', 'field'=>'content', 'consumer'=>'post', 'selection_mode'=>'review']);
$pickerRow = media_load_live($auth, 1);
$check(media_picker_metadata_revision($auth, $pickerRow, $pickerContext, 10, 'author') === null,
    'read permission alone does not enable a Library save');
$auth->exec("INSERT INTO permissions VALUES ('core.media.update','core','media','update','Update media',1,1,1)");
$auth->exec("INSERT INTO role_permissions VALUES (1,'core.media.update','own'),(2,'core.media.update','any')");
$revision = media_picker_metadata_revision($auth, $pickerRow, $pickerContext, 10, 'author');
$check(is_string($revision) && strlen($revision) === 64
    && media_picker_metadata_revision($auth, $pickerRow + ['alt'=>'changed'], $pickerContext, 10, 'author') !== $revision
    && media_picker_metadata_revision($auth, $pickerRow, $pickerContext, 11, 'author') === null
    && media_picker_metadata_revision($auth, $pickerRow + ['visibility'=>'private'], $pickerContext, 10, 'author') === null,
    'picker save revisions bind current text, ownership and public access');
$check(media_picker_metadata_patch(['title'=>'Example','alt'=>'','credit'=>'Other','access_scope'=>'admin','target_url'=>'https://example.test/'])
    === ['title'=>'Example','alt'=>''], 'picker saves retain intentional empty text but cannot change management fields');
$rejected = false;
try { media_picker_metadata_patch(['title'=>str_repeat('a',256)]); } catch (InvalidArgumentException $error) { $rejected=true; }
$check($rejected, 'oversized picker metadata is rejected before storage');
$check(media_validate_featured_selection($auth, '1', 'https://example.test/static/img/example.jpg', 10) === 1
    && media_validate_featured_selection($auth, '1', '/static/img/example.jpg', 10) === 1
    && media_validate_featured_selection($auth, '1', 'https://other.test/static/img/example.jpg', 10) === null
    && media_validate_featured_selection($auth, '1', 'https://example.test/static/img/example.jpg?other', 10) === null
    && media_validate_featured_selection($auth, '2', 'https://example.test/static/img/example.jpg', 10) === null,
    'absolute gallery selections preserve only authorized media with the exact local URL');
$inlineContext = ['field' => 'content'];
$check(media_resolve_inline_path($auth, '/static/img/example.jpg', 12, $inlineContext) === null,
    'a reused path with multiple live owners never guesses a media identity');
$auth->exec("UPDATE media SET url='https://example.test/static/img/other.jpg' WHERE id=2");
$check((media_resolve_inline_path($auth, '/static/img/example.jpg', 10, $inlineContext)['row']['id'] ?? 0) === 1
    && media_resolve_inline_path($auth, '/static/img/other.jpg', 10, $inlineContext) === null
    && media_resolve_inline_path($auth, '/static/img/other.jpg', 12, $inlineContext)['source'] === 'https://example.test/static/img/other.jpg'
    && media_resolve_inline_path($auth, '/static/img/example.jpg?size=1', 12, $inlineContext) === null
    && media_resolve_inline_path($auth, 'https://other.test/static/img/example.jpg', 12, $inlineContext) === null,
    'legacy image paths bind only to accessible, exact local media URLs');
$check((int)(media_find_authorized_duplicate($auth, str_repeat('a', 64), 10)['id'] ?? 0) === 1
    && media_find_authorized_duplicate($auth, str_repeat('a', 64), 11)['id'] === 2
    && media_find_authorized_duplicate($auth, str_repeat('b', 64), 10) === null,
    'duplicate lookup returns only a live media row authorized for the actor');

$detail = (string)file_get_contents($root . '/dashboard/admin/media/single.php');
$modalDetail = (string)file_get_contents($root . '/dashboard/admin/modal_img/single_modal.php');
$detailComponent = (string)file_get_contents($root . '/cfg/helpers/media_detail.php');
$modalIndex = (string)file_get_contents($root . '/dashboard/admin/modal_img/index.php');
$modalList = (string)file_get_contents($root . '/dashboard/admin/modal_img/list_modal.php');
$fullUpload = (string)file_get_contents($root . '/dashboard/admin/media/add.php');
$modalUpload = (string)file_get_contents($root . '/dashboard/admin/modal_img/add_modal.php');
$upload = (string)file_get_contents($root . '/dashboard/admin/upload_image.php');
$save = (string)file_get_contents($root . '/dashboard/admin/media/save.php');
$fullList = (string)file_get_contents($root . '/dashboard/admin/media/list.php');
$fullMediaIndex = (string)file_get_contents($root . '/dashboard/admin/media/index.php');
$schema = (string)file_get_contents($root . '/schema/default.sql');
$migration = (string)file_get_contents($root . '/schema/migrations/023-post-featured-media.sql');
$hashMigration = (string)file_get_contents($root . '/schema/migrations/024-media-content-hash.sql');
$selector = (string)file_get_contents($root . '/public/static/js/add/media-selector.js');
$check(str_contains($detail, "require __DIR__ . '/../modal_img/single_modal.php'")
    && str_contains($modalIndex, "require __DIR__ . '/single_modal.php'")
    && !str_contains($detail . $modalIndex, 'jy-image-heading')
    && substr_count($modalDetail, "do_action('media_placement_fields'") === 1
    && substr_count($modalDetail, "do_action('media_admin_detail_before_fields'") === 1
    && substr_count($modalDetail, "do_action('media_admin_detail_after_fields'") === 1,
    'the single detail template exposes plugin hooks for shared and draft fields');
$check(str_contains($modalDetail, "'admin.media.detail' : 'admin.media.modal.detail'")
    && str_contains($modalDetail, "asset_detail_action_context('media'")
    && str_contains($modalDetail, 'asset_detail_actions_render($pdo, $detailActionContext)'),
    'both Media detail surfaces expose the validated asset action contract');
$check(substr_count($detailComponent . $fullList . $modalList,
    "\$showAccessScope = !(\$visibility === 'public' && \$accessScope === 'public')") === 3
    && str_contains($modalDetail, 'media_detail_preview($row, $data,')
    && str_contains($modalUpload, "const showAccessScope = !(visibility === 'public' && scope === 'public')")
    && str_contains($modalUpload, "\${showAccessScope ? '<span class=\"mdlib-pill\">'"),
    'Media list, detail, and upload-result surfaces suppress only the redundant public access-scope label');
$check(preg_match('/asset-detail-title.*media_admin_detail_before_fields.*media_detail_library_fields.*media_admin_detail_after_fields/s', $modalDetail) === 1,
    'both detail surfaces place extension fields below the Core Media Details header');
$check(str_contains($modalDetail, 'media_picker_context_from_request($_GET')
    && str_contains($modalDetail, 'name="media_<?= e($key)')
    && str_contains($modalDetail, 'content_default_locale()'),
    'full detail validates request context and preserves it through metadata save');
$check(str_contains($fullList, "apply_filters('media_admin_list_context'")
    && str_contains($fullList, "do_action('media_admin_list_filters'")
    && str_contains($fullList, "apply_filters('media_admin_list_rows'")
    && str_contains($fullList, 'media_filter_authorized_rows($rows, $filteredRows)')
    && str_contains($fullList, 'media_admin_list_badges($pdo, $mediaData, $r, $mediaContext)'),
    'full Media List exposes validated context, controls, authorized row decoration, and badge hooks');
$check(str_contains($fullList, "'surface' => 'admin.media.list'")
    && str_contains($fullList, "'content_locale' => \$_GET['media_content_locale'] ?? null")
    && str_contains($fullList, "[name=\"media_content_locale\"]")
    && str_contains($fullList, "url.searchParams.set('media_consumer', 'media-list')")
    && str_contains($fullMediaIndex, "'&media_content_locale='")
    && str_contains($fullMediaIndex, "pageUrl.searchParams.set('media_content_locale'"),
    'Media List preserves its validated content locale through fragments, history, pagination, and details');
$check(str_contains($fullList, "e(\$mediaData['title'] ?? '')")
    && str_contains($fullList, "e(\$mediaData['alt'] ?? '')")
    && str_contains($fullList, "e(\$mediaData['caption'] ?? '')")
    && str_contains($modalDetail, "e(\$data['title'] ?:")
    && str_contains($detailComponent, "e(\$data['alt'])"),
    'Media List and detail presentation consume the locale-aware safe media projection');
$check(substr_count($fullUpload . $modalUpload, '<div data-media-extension-fields>') === 2
    && substr_count($fullUpload . $modalUpload, 'appendMediaExtensionFields(fd)') === 4
    && substr_count($fullUpload . $modalUpload, "reserved = new Set(['image','auto_save','csrf_token'") === 2
    && substr_count($fullUpload . $modalUpload, 'media_extension\\[') >= 2,
    'both upload surfaces serialize bounded namespaced controls without Core-key overwrite');
$check(preg_match('/<div class="mdlib-uploader-left">.*<div data-media-extension-fields>.*<div class="mdlib-uploader-right">/s', $modalUpload) === 1,
    'modal upload extension fields stay inside the configuration column without creating a phantom grid cell');
$check(str_contains($modalDetail, 'media_picker_query($mediaContext, $mediaPickerId)') && str_contains($modalList, 'context: <?= json_encode($mediaContext')
    && str_contains($modalList, "broadcast('media:insert', detail)"), 'modal routes preserve context in the insert payload');
$check(!str_contains($modalDetail, "parse_url((string)(\$r['url']")
    && str_contains($modalDetail, 'media_detail_absolute_url((string)$data[\'url\'], $pdo)')
    && str_contains($detailComponent, 'data-media-url type="text" readonly value="<?= e($url)')
    && !str_contains($modalDetail, "\$row['url']"),
    'modal detail exposes the complete projected URL without republishing a protected row raw URL');
$check(str_contains($schema, '`thumbnail_media_id`') && str_contains($migration, 'ADD COLUMN `thumbnail_media_id`')
    && str_contains($migration, 'fk_posts_thumbnail_media') && str_contains($migration, 'ON DELETE SET NULL')
    && str_contains($migration, 'GROUP BY BINARY `url`') && str_contains($migration, 'HAVING COUNT(*) = 1')
    && str_contains($migration, 'BINARY p.`thumbnail` = m.`exact_url`'),
    'migration adds featured identity and backfills only exact unambiguous live URLs');
$check(str_contains($upload, "resource_lifecycle_capture(\$pdo, 'media', 'create'")
    && str_contains($save, "resource_lifecycle_capture(\$pdo, 'media', 'update'")
    && strpos($save, 'FOR UPDATE') < strpos($save, "resource_lifecycle_capture(\$pdo, 'media', 'update'"),
    'create and lock-aware update participate in generic lifecycle phases');
$check(str_contains($schema, '`content_hash` char(64)') && str_contains($schema, 'idx_media_content_hash')
    && str_contains($hashMigration, 'ADD COLUMN `content_hash` char(64)')
    && str_contains($hashMigration, 'ADD INDEX `idx_media_content_hash`')
    && !str_contains($hashMigration, 'UNIQUE'), 'fresh schema and append-only migration add a non-unique SHA-256 media index');
$preprocessCall = strpos($upload, 'media_upload_preprocess($stagePath');
$finalHash = strpos($upload, "\$contentHash = \$finalImage['sha256']");
$hashLock = strpos($upload, "theme_operation_acquire(['media-content-' . \$contentHash]");
$duplicateLookup = strpos($upload, 'media_find_authorized_duplicate');
$stageMove = strpos($upload, 'move_uploaded_file');
$check($preprocessCall !== false && $finalHash !== false && $hashLock !== false && $duplicateLookup !== false && $stageMove !== false
    && $stageMove < $preprocessCall && $preprocessCall < $finalHash && $finalHash < $hashLock && $hashLock < $duplicateLookup
    && str_contains($upload, "'duplicate' => true") && str_contains($upload, "'content_hash' => \$contentHash")
    && str_contains($upload, "theme_operation_acquire(['media-content-' . \$contentHash]")
    && str_contains($upload, "compact('visibility', 'storage_disk', 'access_scope', 'is_downloadable')")
    && str_contains($upload, "\$mediaContext['selection_mode'] !== 'review'")
    && str_contains($upload, 'media_upload_has_persistent_fields($extensionInput)'),
    'upload preprocesses private staged bytes before final hashing and authorized duplicate lookup');
$check(str_contains($upload, "\$duplicatePolicy !== 'copy'") && str_contains($upload, "\$duplicatePolicy !== 'reuse'")
    && substr_count($fullUpload . $modalUpload, "fd.append('duplicate_policy', policy)") === 2
    && substr_count($fullUpload . $modalUpload, "copy.checked ? 'copy' : 'reuse'") === 2,
    'explicit copy is opt-in for each upload batch in both hosts');
$check(str_contains($save, '$refreshed = media_load_live($pdo, $id)')
    && str_contains($save, 'media_mutation_response(') && str_contains($save, "'update', \$refreshed, \$mediaContext")
    && str_contains($save, "'updated' => ["), 'media save returns refreshed projected media through the generic mutation response filter');
$check(str_contains($save, "\$mutationMetadata['core_fields']")
    && str_contains($save, 'Invalid Core media field override.')
    && strpos($save, "\$mutationMetadata['core_fields']") < strpos($save, 'UPDATE media'),
    'trusted extensions may preserve bounded canonical media fields before Core persistence');
$initialUploadAuth = strpos($upload, "user_can(\$pdo, \$uid, 'core.media.upload')");
$stageMove = strpos($upload, 'move_uploaded_file');
$preflight = strpos($upload, 'media_create_before_publication');
$publish = strpos($upload, 'asset_lifecycle_rename($publicationStage, $target_path)');
$check($initialUploadAuth !== false && $stageMove !== false && $initialUploadAuth < $stageMove
    && $preflight !== false && $publish !== false && $preflight < $publish
    && str_contains($upload, 'media_upload_private_workspace') && str_contains($upload, '@chmod($stagePath, 0600)'),
    'upload authorization precedes private byte staging and transactional preflight precedes atomic publication');
$check(!str_contains($detail, 'media_load_live') && str_contains($modalDetail, 'media_user_can_read')
    && str_contains($modalDetail, 'adiwira_require_editorial') && str_contains($modalDetail, 'media_resolve_inline_path')
    && str_contains($fullList, "authorization_owner_scope_condition(\$pdo, \$uid, 'core.media.read'")
    && str_contains($modalList, "authorization_owner_scope_condition(\$pdo, (int)\$uid, 'core.media.read'"),
    'all media detail and list surfaces use dynamic read authorization');

foreach (['PostController.php', 'SearchController.php', 'CategoryController.php', 'ArchiveController.php', 'AuthorController.php', 'PageController.php'] as $controller) {
    $source = (string)file_get_contents($root . '/app/controllers/' . $controller);
    $check(str_contains($source, 'thumbnail_media_id') || str_contains($source, 'media_normalize_featured_posts'), $controller . ' covers featured media identity');
}
$check(str_contains((string)file_get_contents($root . '/cfg/helpers/cms_content.php'), 'media_normalize_featured_posts')
    && str_contains((string)file_get_contents($root . '/cfg/helpers/widget_helper.php'), 'media_normalize_featured_posts'),
    'shared theme collection and recent-post helpers normalize featured media centrally');
if (!function_exists('__')) { function __(string $text): string { return $text; } }
require_once $root . '/cfg/helpers/null_helpers.php';
require_once $root . '/cfg/helpers/media_detail.php';
foreach ([false, true] as $picker) {
    $prefix = $picker ? 'mdlib-' : '';
    ob_start();
    media_detail_library_fields(['visibility'=>'public', 'title'=>'"Example"', 'target_url'=>'https://example.test/read', 'target_attribute'=>'_blank'], $picker);
    $publicForm = ob_get_clean();
    ob_start();
    media_detail_library_fields(['visibility'=>'private', 'access_scope'=>'admin', 'link_url'=>'https://example.test/legacy', 'link_target'=>'_parent'], $picker);
    $privateForm = ob_get_clean();
    $check(str_contains($publicForm, 'class="asset-scope-readonly" role="textbox" aria-readonly="true"')
        && str_contains($publicForm, 'class="field-help__tooltip" role="tooltip"')
        && str_contains($publicForm, 'aria-label="Access Scope" aria-describedby="'.$prefix.'media-public-scope-help"')
        && str_contains($publicForm, 'type="hidden" name="access_scope" value="public"')
        && !str_contains($privateForm, 'value="public"') && str_contains($privateForm, 'value="admin" selected')
        && str_contains($privateForm, 'value="editorial"'), $prefix.'public scope is read-only and private scope exposes only persistable choices');
    $check(str_contains($publicForm, 'value="&quot;Example&quot;"') && str_contains($publicForm, 'id="'.$prefix.'field-caption"')
        && str_contains($publicForm, 'value="https://example.test/read"') && str_contains($publicForm, 'value="_blank" selected')
        && str_contains($privateForm, 'value="https://example.test/legacy"') && str_contains($privateForm, 'value="_parent" selected'),
        $prefix.'library editor escapes metadata and preserves both supported link schemas');
}
ob_start();
media_detail_library_fields(['title'=>'Original', 'alt'=>'Original alt', 'caption'=>'', 'credit'=>'Original credit', 'target_url'=>'https://example.test/source'], false,
    ['title'=>'Bibliothek', 'alt'=>'', 'caption'=>'Bücher & Bilder', 'credit'=>'', 'target_url'=>'https://example.test/display']);
$localizedForm = ob_get_clean();
$check(str_contains($localizedForm, 'value="Bibliothek"') && str_contains($localizedForm, '>Bücher &amp; Bilder</textarea>')
    && !str_contains($localizedForm, 'Original') && str_contains($localizedForm, 'https://example.test/source')
    && !str_contains($localizedForm, 'https://example.test/display'), 'library HTML shows projected text, including intentional empty fields, and retains the stored link');
ob_start();
media_detail_metadata();
$draftForm = ob_get_clean();
$check(substr_count($draftForm, 'data-media-field=') === 3 && !str_contains($draftForm, 'name="credit"')
    && !str_contains($draftForm, 'target_url') && !str_contains($draftForm, 'access_scope'), 'draft metadata excludes library controls');
require_once $root . '/cfg/helpers/editor_helpers.php';
$legacyPath = '/static/img/contract/image.png';
$legacyUrl = app_site_origin($auth) . $legacyPath;
$stored = ['thumbnail' => $legacyUrl, 'thumbnail_media_id' => null];
$auth->exec("ALTER TABLE media ADD COLUMN storage_path TEXT");
$auth->exec("ALTER TABLE media ADD COLUMN visibility TEXT DEFAULT 'public'");
$auth->exec("ALTER TABLE media ADD COLUMN storage_disk TEXT DEFAULT 'public'");
$auth->exec("ALTER TABLE media ADD COLUMN access_scope TEXT DEFAULT 'public'");
$auth->exec('ALTER TABLE media ADD COLUMN is_downloadable INTEGER DEFAULT 1');
$auth->exec('UPDATE media SET is_downloadable=0 WHERE id=1');
$access = ['visibility'=>'public', 'storage_disk'=>'public', 'access_scope'=>'public', 'is_downloadable'=>1];
$check(media_find_authorized_duplicate($auth, str_repeat('a', 64), 12, false, $access)['id'] === 2
    && media_find_authorized_duplicate($auth, str_repeat('a', 64), 10, false, $access) === null,
    'reuse skips earlier incompatible copies and never crosses read permission');
foreach (['storage_disk'=>'private', 'visibility'=>'private', 'access_scope'=>'admin'] as $key=>$value) {
    $check(media_find_authorized_duplicate($auth, str_repeat('a', 64), 12, false, [$key=>$value]+$access) === null,
        'reuse rejects a different ' . $key);
}
$auth->exec("UPDATE media SET url='$legacyPath',storage_path='contract/image.png' WHERE id=1");
$candidate = content_editor_thumbnail_values($auth, 10, $stored, []);
$check($candidate['thumbnail_candidate'] === 1 && $candidate['thumbnail_media_id'] === null
    && content_editor_validate_thumbnail($auth, 10, $stored, $legacyUrl, '', false) === null
    && content_editor_validate_thumbnail($auth, 10, $stored, $legacyUrl, '1', true) === 1,
    'opening or saving text does not bind a legacy thumbnail; applying its edit does');
$check(media_legacy_thumbnail_id($auth, $legacyPath, 10) === 1
    && media_legacy_thumbnail_id($auth, $legacyUrl, 11) === null
    && media_legacy_thumbnail_id($auth, 'https://example.test.invalid'.$legacyPath, 10) === null
    && media_legacy_thumbnail_id($auth, '//example.test'.$legacyPath, 10) === null
    && media_legacy_thumbnail_id($auth, $legacyUrl.'?size=1', 10) === null
    && media_legacy_thumbnail_id($auth, $legacyPath.'#image', 10) === null
    && content_editor_thumbnail_values($auth, 10, $stored, ['thumbnail'=>''])['thumbnail_candidate'] === null
    && content_editor_thumbnail_values($auth, 10, array_replace($stored, ['thumbnail_media_id'=>999]), [])['thumbnail_candidate'] === null,
    'thumbnail discovery checks origin, permission and identity and never replaces an explicit link');
$auth->exec("UPDATE media SET url='$legacyUrl',storage_path='contract/image.png' WHERE id=2");
$changed = false;
try { content_editor_validate_thumbnail($auth, 10, $stored, $legacyUrl, '1', true); }
catch (ContentEditorValidationException $e) { $changed = true; }
$check($changed && media_legacy_thumbnail_id($auth, $legacyPath, 10) === null
    && content_editor_validate_thumbnail($auth, 10, $stored, $legacyUrl, '1', false) === 1,
    'a new competing owner blocks automatic association but explicit Gallery selection still works');
$auth->exec('UPDATE media SET is_deleted=1 WHERE id=1');
$check(media_legacy_thumbnail_id($auth, $legacyPath, 12) === 2
    && media_validate_featured_selection($auth, 2, $legacyPath, 12) === 2,
    'an absolute library URL also matches a root-relative thumbnail after save');
$auth->exec("UPDATE media SET access_scope='editorial' WHERE id=2");
$check(media_legacy_thumbnail_id($auth, $legacyPath, 12) === null, 'protected thumbnails are not inferred');
$auth->exec("UPDATE media SET access_scope='public',storage_path='missing.png' WHERE id=2");
$check(media_legacy_thumbnail_id($auth, $legacyPath, 12) === null, 'missing or mismatched thumbnail files are not inferred');
foreach (['article' => 'post', 'page' => 'page'] as $type => $consumer) {
    foreach (['add', 'edit'] as $operation) {
        $profile = content_editor_profile($type, $operation);
        $markup = content_editor_render_thumbnail($profile, ['thumbnail' => '/example.jpg?a=1&b=2', 'thumbnail_media_id' => '42'], false, 'de');
        $check(str_contains($markup, 'data-content-locale="de"') && str_contains($markup, 'data-consumer="' . $consumer . '"')
            && str_contains($markup, 'name="thumbnail_media_id" value="42"') && str_contains($markup, 'data-media-id="42"')
            && str_contains($markup, 'src="/example.jpg?a=1&amp;b=2"') && !str_contains($markup, 'thumb-url-btn')
            && str_contains($markup, 'type="hidden" id="thumbnail-input"'),
            "$type $operation retains featured identity and locale with a gallery-only URL field");
    }
}
$markup = content_editor_render_thumbnail(content_editor_profile('page', 'edit', 'example'), [], true, 'id');
$check(str_contains($markup, 'aria-controls="example-thumbnail-input"') && str_contains($markup, 'id="example-thumbnail-input"')
    && !str_contains($markup, '<img '), 'plugin prefixes scope URL controls without requesting an empty thumbnail');
if (!function_exists('safe_strip_tags')) { function safe_strip_tags(string $html): string { return strip_tags($html); } }
$posts = [[
    'id' => 20, 'title' => 'Visible title', 'slug' => 'visible', 'content' => '<p>Body</p>',
    'display_image' => '/static/img/live.jpg',
    'featured_media' => ['id' => 1, 'url' => '/static/img/live.jpg', 'alt' => '', 'caption' => 'Localized caption'],
]];
$page = 1; $total = 1; $perPage = 10; $base = '/artikel/'; $q = '';
ob_start();
include $root . '/public/views/themes/default/main/list/post.php';
$listHtml = (string)ob_get_clean();
$posts = [[
    'id' => 21, 'title' => 'Suppressed', 'slug' => 'suppressed',
    'content' => '<p><img src="/content-fallback.jpg"></p>', 'display_image' => null,
    'featured_media' => null, 'featured_media_suppressed' => true, 'thumbnail' => null,
]];
$total = 1;
ob_start();
include $root . '/public/views/themes/default/main/list/post.php';
$suppressedHtml = (string)ob_get_clean();
$post = [
    'id' => 22, 'title' => 'Page title', 'content' => '<p>Page body</p>',
    'display_image' => '/static/img/page.jpg',
    'featured_media' => ['id' => 1, 'url' => '/static/img/page.jpg', 'alt' => 'Localized page alt', 'caption' => 'Localized page caption'],
];
require_once $root . '/cfg/helpers/author_helpers.php';
ob_start();
include $root . '/public/views/themes/default/main/single/page.php';
$pageHtml = (string)ob_get_clean();
$check(str_contains($listHtml, 'alt=""') && !str_contains($listHtml, 'alt="Visible title"')
    && str_contains($listHtml, 'Localized caption')
    && !str_contains($suppressedHtml, '/content-fallback.jpg')
    && str_contains($pageHtml, 'alt="Localized page alt"') && str_contains($pageHtml, 'Localized page caption'),
    'default list and page rendering preserve decorative alt, localized metadata, and suppression');

$check(str_contains($modalList, 'data-extensions=') && str_contains($selector, 'Array.isArray(m.extensions)')
    && str_contains($modalList, 'JSON.parse') && str_contains($modalList, 'extensions: extensions'),
    'modal gallery and normalized insert payloads carry safe media extensions');
$check(str_contains($modalUpload, 'if (!reviewMode) useMedia(media)')
    && str_contains($modalUpload, 'mdlib-btn-use') && str_contains($modalUpload, 'mdlib-btn-detail')
    && str_contains($modalUpload, 'reviewMode && !placementOnly')
    && str_contains($modalList, '<button class="mdlib-btn-detail"')
    && !str_contains($modalList, 'if (!$placementOnly): ?><button class="mdlib-btn-detail"')
    && str_contains($modalUpload, "box.querySelector('.mdlib-btn-detail')?.addEventListener")
    && str_contains($modalDetail, "CustomEvent('media:insert'") && str_contains($modalList, "\$reviewMode ? _e('Use')"),
    'gallery detail is available alongside selection even for editor placements');
$check(str_contains($modalDetail, "__('Use image')") && str_contains($modalDetail, "__('Apply changes')")
    && !str_contains($modalDetail, 'Save and use')
    && str_contains($modalList, 'media_admin_list_badges('),
    'review actions distinguish editing an occurrence from selecting an image and preserve extension badges');
$check(str_contains($modalUpload, 'const allowEdit = <?= json_encode($allowEdit) ?>')
    && str_contains($modalUpload, 'const allowDelete = <?= json_encode($allowDelete) ?>')
    && str_contains($modalUpload, 'allowEdit ?') && str_contains($modalUpload, 'allowDelete ?')
    && str_contains($modalUpload, 'mdlib-btn-delete')
    && preg_match('/if \(\$library\): \?>\s*<button[^>]+id="media-save-btn".*?id="media-delete-btn"/s', $modalDetail)
    && !str_contains($modalDetail, 'admin/media/save.php'),
    'picker upload and review-detail surfaces keep media management actions opt-in');
$pickerMessageSources = $modalUpload . $modalList . $modalDetail . $modalIndex;
$check(!preg_match('/postMessage\([^\n]+,\s*[\'\"]\*[\'\"]\)/', $pickerMessageSources)
    && preg_match_all('/postMessage\([^\n]+, window.location.origin\)/', $pickerMessageSources) === substr_count($pickerMessageSources, 'postMessage(')
    && substr_count($pickerMessageSources, 'postMessage(') >= 3
    && str_contains($selector, 'ev.origin !== window.location.origin')
    && str_contains($selector, 'ev.data.picker_id !== pickerId')
    && str_contains($selector, 'frame.contentWindow === ev.source'),
    'picker messages target same-origin and selector acceptance checks origin, source, and correlation');
$check(str_contains($selector, "'selection_mode'") && str_contains($selector, 'context: context'),
    'browser selector preserves selection mode in requests and normalized media context');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " media extension contract check(s) failed.\n");
    exit(1);
}
echo "Media extension contract passed ({$checks} checks).\n";
