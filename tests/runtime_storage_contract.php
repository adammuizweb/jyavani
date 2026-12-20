<?php
declare(strict_types=1);

// Separate PHP workers let the contract exercise truly disabled functions.
if (!isset($argv[1])) {
    foreach (['group' => '', 'single' => '', 'restricted' => 'chmod,chown,chgrp,posix_geteuid,posix_getegid',
              'no-setgid' => 'chmod', 'no-lock' => 'flock'] as $case => $disabled) {
        $process = proc_open([PHP_BINARY, '-d', 'disable_functions=' . $disabled, __FILE__, $case], [], $pipes);
        if (!$process || proc_close($process) !== 0) exit(1);
        echo "PASS runtime storage: $case\n";
    }
    exit(0);
}

$case = $argv[1];
$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/jy-storage-' . bin2hex(random_bytes(12));
if (!mkdir($fixture, 0700)) throw new RuntimeException('Cannot create fixture');
define('BACKEND_PATH', $fixture . '/cfg');
define('PUBLIC_PATH', $fixture . '/public');
define('DASH_PATH', $fixture . '/dashboard');
define('PLUGIN_PATH', $fixture . '/plugins');
define('PLUGIN_DISABLED_JSON', BACKEND_PATH . '/var/plugins-disabled.json');
putenv('THEME_OPERATION_LOCK_DIR');
putenv('RUNTIME_PERMISSION_MODEL');
putenv('SESSION_SAVE_USER');
require_once $root . '/cfg/helpers/theme_helper.php';
require_once $root . '/cfg/helpers/public_cache_store.php';
require_once $root . '/cfg/helpers/update_operation.php';
require_once $root . '/cfg/helpers/media_helpers.php';
require_once $root . '/plugins/index.php';
require_once $root . '/dashboard/admin/update/_update_helpers.php';
$check = static function (bool $condition, string $message) use ($case): void {
    if (!$condition) throw new RuntimeException("FAIL $case: $message");
};
$denied = static function (callable $operation): bool {
    try { $operation(); } catch (RuntimeException) { return true; }
    return false;
};
$single = in_array($case, ['single', 'restricted'], true);
$model = $single ? 'single' : 'group';
$dirMode = $single ? 0700 : 02770;
$lockMode = $single ? 0600 : 0660;
$stateMode = $single ? 0600 : 0640;
$var = BACKEND_PATH . '/var';
$locks = $var . '/theme-operation-locks';
$oldMask = umask(0022);
try {
    foreach (['cfg', 'plugins', 'app', 'dashboard', 'schema', 'public/static/img', 'public/views/themes'] as $name) {
        mkdir("$fixture/$name", 0755, true);
    }
    if ($case === 'group') chmod(BACKEND_PATH, 02770);
    if ($case === 'no-setgid') {
        umask(0007);
        mkdir($locks, 0770, true);
        umask(0022);
    }
    if ($case === 'no-lock') {
        $check($denied(static fn() => theme_lifecycle_reader_start()), 'reader must not run unlocked');
        $check(update_operation_acquire_lock() === null, 'updater must not run unlocked');
        $check(runtime_storage_probe(BACKEND_PATH)['lock'] === false, 'probe reports missing flock');
        return;
    }
    $check(runtime_install_model(BACKEND_PATH) === $model, 'installer selects ownership model');
    putenv('RUNTIME_PERMISSION_MODEL=' . $model);
    $check(runtime_private_directory($var), 'runtime root');
    $check(theme_lifecycle_reader_start() && theme_lifecycle_reader_is_active(), 'shared lifecycle reader');
    $file = $locks . '/' . hash('sha256', THEME_LIFECYCLE_LOCK_KEY) . '.lock';
    $check((fileperms($locks) & 07777) === ($case === 'no-setgid' ? 0770 : $dirMode)
        && (fileperms($file) & 07777) === $lockMode, 'exact lock modes');
    $inode = fileinode($file);
    $other = fopen($file, 'r+');
    $check(!flock($other, LOCK_EX | LOCK_NB), 'reader blocks a second writer');
    fclose($other);
    $writer = theme_operation_acquire(theme_lifecycle_lock_keys(['storage-test']));
    theme_operation_release($writer);
    $check(theme_lifecycle_reader_is_active() && fileinode($file) === $inode, 'writer restores same reader inode');
    theme_lifecycle_reader_stop();
    putenv('RUNTIME_PERMISSION_MODEL=auto');
    $check(runtime_storage_model() === $model, 'existing lock model retained');
    $token = bin2hex(random_bytes(16));
    $check(update_operation_begin($token, 7, 'core', '', 'Test'), 'update record');
    $lock = update_operation_acquire_lock();
    $check(is_resource($lock) && update_operation_acquire_lock() === null, 'updater exclusion');
    update_operation_release_lock($lock);
    update_operation_complete($token, 'Done');
    $check(update_operation_read($token)['done'] && (fileperms(update_operation_path($token)) & 0777) === $lockMode, 'update publication');
    $cache = new PublicCacheStore(BACKEND_PATH);
    $cache->save('queue', ['count' => 2]);
    $cache->save('queue', ['count' => 3]);
    $check($cache->json('queue') === ['count' => 3] && (fileperms($cache->dir . '/queue.json') & 0777) === $lockMode, 'cache replacement');
    $check(_plugin_write_disabled_names_already_locked(['sample']) && plugin_disabled_names() === ['sample']
        && (fileperms(PLUGIN_DISABLED_JSON) & 0777) === $stateMode, 'plugin state publication');
    [$upload, $stream] = media_upload_create_private_file($var, 'fixture');
    fwrite($stream, 'fixture');
    fclose($stream);
    $check(media_publish_permissions($upload, true) && (fileperms($upload) & 0777) === $stateMode, 'private upload');
    if ($single) {
        $check(media_publish_permissions($upload, false) && file_get_contents($upload) === 'fixture'
            && (fileperms($upload) & 0777) === 0644, 'public upload promotion');
    }
    $target = $fixture . '/app/sample.php';
    $backups = $created = [];
    $check(_cms_atomic_replace_file($target, 'original') && _cms_track_target('app/sample.php', $target, $var . '/backup', $backups, $created)
        && _cms_atomic_replace_file($target, 'replacement') && (fileperms($var . '/backup/app/sample.php') & 0777) === $stateMode
        && _cms_rollback_files($backups, $created, $fixture) === [] && file_get_contents($target) === 'original', 'backup and rollback');
    $sessions = $var . '/sessions';
    putenv('SESSION_SAVE_PATH=' . $sessions);
    require $root . '/cfg/session.php';
    $check($session_storage_ready && session_save_path() === sprintf('0;%04o;%s', $lockMode, $sessions), 'session path policy');
    $checks = runtime_storage_checks(BACKEND_PATH, PUBLIC_PATH, $sessions, true);
    $check($checks['runtime'] && $checks['lock'] && $checks['replace'] && $checks['sessions'] && $checks['cache'], 'storage checks');
    $check(!glob($var . '/.storage-probe-*') && !glob($locks . '/.storage-probe-*'), 'probe cleanup');
    $check(umask() === 0022, 'worker umask restored');
    if (function_exists('chmod')) {
        chmod($file, 0666);
        $check($denied(static fn() => theme_lifecycle_reader_start()), 'reject writable-by-all lock');
        chmod($file, $lockMode);
        chmod($locks, 0777);
        $check($denied(static fn() => theme_lifecycle_reader_start()), 'reject writable-by-all directory');
        chmod($locks, $dirMode);
    }
    putenv('RUNTIME_PERMISSION_MODEL=invalid');
    $check($denied(static fn() => runtime_storage_model()), 'invalid policy refused');
} finally {
    umask($oldMask);
    putenv('RUNTIME_PERMISSION_MODEL=' . $model);
    theme_lifecycle_reader_stop();
    package_remove_tree($fixture);
}
