<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/dev_lock.php';
jy_dev_lock_enforce(dirname(__DIR__));

// Keep the development gate first. Archive access uses the normal Core session.
$jyArchiveCheck = ($_SERVER['JY_ARCHIVE_ASSET_CHECK'] ?? '') === '1';
$jyArchiveEnabled = jy_dev_lock_enabled_value(jy_dev_lock_environment_value('ARCHIVE_MODE_ENABLED'));
if ($jyArchiveEnabled === false) {
    if ($jyArchiveCheck) {
        http_response_code(204);
        exit;
    }
    return;
}
require_once __DIR__ . '/../app/archive_mode.php';
$jyArchiveBehavior = jy_dev_lock_environment_value('ARCHIVE_BEHAVIOR') ?? 'hard';
if (!in_array($jyArchiveBehavior, ['hard','soft'], true)) jy_dev_lock_unavailable();
jy_archive_headers();
header_register_callback('jy_archive_headers');
if ($jyArchiveEnabled === null) jy_dev_lock_unavailable();
try {
    $jyArchivePolicy = jy_archive_policy(
        jy_dev_lock_environment_value('ARCHIVE_PUBLIC_REDIRECT') ?? '',
        jy_dev_lock_environment_value('ARCHIVE_REDIRECTS') ?? '{}',
        jy_dev_lock_environment_value('ARCHIVE_PUBLIC_FILES') ?? '[]'
    );
} catch (JsonException | InvalidArgumentException $error) {
    error_log('Invalid Archive Mode policy.');
    jy_dev_lock_unavailable();
}
if ($jyArchiveCheck) {
    define('JY_ARCHIVE_ASSET_CHECK', true);
    // A bootstrap error must not authorize a static download.
    http_response_code(403);
}
require_once __DIR__ . '/../app/bootstrap_core.php';
if (!$jyArchiveCheck && auth_path_matches(get_login_path($pdo))) {
    require __DIR__ . '/../dashboard/auth/login/index.php';
    exit;
}
jy_archive_enforce($pdo, $jyArchivePolicy, $jyArchiveCheck, $jyArchiveBehavior === 'soft');
