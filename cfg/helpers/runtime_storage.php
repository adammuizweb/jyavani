<?php
declare(strict_types=1);

/** One deployment policy for all cooperating PHP processes, independent of SAPI. */
function runtime_storage_model(): string
{
    $setting = strtolower(trim((string)getenv('RUNTIME_PERMISSION_MODEL')));
    if ($setting === 'single' || $setting === 'group') return $setting;
    if ($setting !== '' && $setting !== 'auto') throw new RuntimeException('Invalid runtime permission model.');

    // Preserve the existing shared-worker contract on upgrades. Never decide
    // based on the current worker's UID (CLI and FPM may be different users).
    $base = defined('BACKEND_PATH') ? BACKEND_PATH : dirname(__DIR__);
    $dir = runtime_lock_directory($base);
    $stat = @lstat($dir);
    if (is_array($stat) && ($stat['mode'] & 0777) === 0700) return 'single';
    if (!$stat && ((int)@fileperms($base . '/var') & 0777) === 0700) return 'single';
    return 'group';
}

function runtime_lock_directory(string $backend): string
{
    $configured = trim((string)getenv('THEME_OPERATION_LOCK_DIR'));
    return $configured !== '' ? rtrim($configured, '/\\') : rtrim($backend, '/\\') . '/var/theme-operation-locks';
}

/** Only fresh installs choose a new model. Existing lock trees retain their policy. */
function runtime_install_model(string $backend): string
{
    if (!in_array(strtolower(trim((string)getenv('RUNTIME_PERMISSION_MODEL'))), ['', 'auto'], true)
        || is_dir(runtime_lock_directory($backend))) {
        return runtime_storage_model();
    }
    $parent = is_dir($backend . '/var') ? $backend . '/var' : $backend;
    if (((int)@fileperms($parent) & 02070) === 02070) return 'group';
    if (function_exists('posix_geteuid')) return @fileowner($parent) === posix_geteuid() ? 'single' : 'group';
    // Without POSIX support, compare the actual creator with the deployment owner.
    $path = $parent . '/.owner-probe-' . bin2hex(random_bytes(12));
    $handle = runtime_create_file($path, 0600);
    if (!$handle) return 'group';
    try { return (fstat($handle)['uid'] ?? -1) === @fileowner($parent) ? 'single' : 'group'; }
    finally { fclose($handle); @unlink($path); }
}

function runtime_private_mode(int $groupMode): int
{
    return runtime_storage_model() === 'single' ? ($groupMode & 0700) : $groupMode;
}

/** Verify the actual mode, including on hosts where chmod is absent or a no-op. */
function runtime_set_mode(string $path, int $mode): bool
{
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!$before || is_link($path)) return false;
    $type = $before['mode'] & 0170000;
    if ($type !== 0040000 && ($type !== 0100000 || $before['nlink'] !== 1)) return false;
    if (($before['mode'] & 07777) === $mode) return true;
    if (!function_exists('chmod')) return false;
    @chmod($path, $mode);
    clearstatcache(true, $path);
    $after = @lstat($path);
    return $after && $before['dev'] === $after['dev'] && $before['ino'] === $after['ino']
        && ($after['mode'] & 07777) === $mode && !is_link($path);
}

/** Only for private application directories, never public assets or source. */
function runtime_private_directory(string $dir, bool $create = true): bool
{
    if ($dir === '' || $dir === '/' || is_link($dir) || is_link(dirname($dir))
        || in_array(basename($dir), ['.', '..'], true)) return false;
    $mode = runtime_private_mode(02770);
    if (!is_dir($dir)) {
        if (!$create || file_exists($dir)) return false;
        $mask = umask($mode === 0700 ? 0077 : 0007);
        try {
            if (!@mkdir($dir, $mode, true) && !is_dir($dir)) return false;
        } finally { umask($mask); }
    }
    clearstatcache(true, $dir);
    $stat = @lstat($dir);
    if (!$stat || ($stat['mode'] & 0170000) !== 0040000 || ($stat['mode'] & 05002) || is_link($dir)) return false;
    if ($mode === 0700 && function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid()) return false;
    // A setgid parent can pass its bit to an otherwise owner-only directory.
    $actualMode = $stat['mode'] & 07777;
    if ($actualMode !== $mode && $actualMode !== ($mode | 02000) && !runtime_set_mode($dir, $mode)) {
        // Some hosts strip setgid. Require evidence that newly created files
        // inherit the right group without it, and verify each lock again.
        clearstatcache(true, $dir);
        $actual = @lstat($dir);
        if (!$actual || $actual['ino'] !== $stat['ino'] || $actual['dev'] !== $stat['dev']
            || $mode !== 02770 || ($actual['mode'] & 07777) !== 0770
            || !function_exists('posix_getegid') || $actual['gid'] !== posix_getegid()) return false;
    }
    return is_readable($dir) && is_writable($dir) && is_executable($dir);
}

/** Published code remains readable by the web server; do not require a shared writer on single-user hosts. */
function runtime_public_mode(int $groupMode): int
{
    return runtime_storage_model() === 'single' ? ($groupMode & 0755) : $groupMode;
}

function runtime_file_matches(array $stat, string $directory): bool
{
    if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
        || ($stat['mode'] & 07777) !== runtime_private_mode(0660)) return false;
    if (runtime_storage_model() === 'single') {
        return $stat['uid'] === @fileowner($directory) && (!function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid());
    }
    return $stat['gid'] === @filegroup($directory);
}

/** Exclusive creation only. Check descriptor, link count and mode before writing. */
function runtime_create_file(string $path, int $mode)
{
    $mask = umask(0666 & ~$mode);
    try { $handle = @fopen($path, 'x+b'); } finally { umask($mask); }
    if (!$handle) return false;
    $ok = runtime_set_mode($path, $mode);
    $stat = fstat($handle);
    $name = @lstat($path);
    $same = $stat && $name && $stat['dev'] === $name['dev'] && $stat['ino'] === $name['ino'];
    if ($ok && $same && $stat['nlink'] === 1 && ($stat['mode'] & 07777) === $mode) return $handle;
    fclose($handle);
    if ($same) @unlink($path);
    return false;
}

/** Probe only fresh random names. Never rename or lock a live application file. */
function runtime_storage_probe(string $directory): array
{
    $result = ['write' => false, 'lock' => false, 'replace' => false];
    if (!is_dir($directory) || is_link($directory) || !is_writable($directory)
        || (@fileperms($directory) & 0002) !== 0) return $result;
    $first = $directory . '/.storage-probe-' . bin2hex(random_bytes(16));
    $second = $first . '.next';
    $a = $b = $other = null;
    try {
        $a = runtime_create_file($first, runtime_private_mode(0660));
        if (!$a || !runtime_file_matches(fstat($a), $directory) || fwrite($a, 'old') !== 3 || !fflush($a)) return $result;
        $other = @fopen($first, 'r+b');
        if (!$other || fread($other, 3) !== 'old') return $result;
        $result['write'] = true;
        if (function_exists('flock') && @flock($a, LOCK_SH | LOCK_NB)) {
            $blocked = 0;
            $result['lock'] = !@flock($other, LOCK_EX | LOCK_NB, $blocked) && $blocked === 1
                && @flock($a, LOCK_UN) && @flock($other, LOCK_EX | LOCK_NB);
        }
        fclose($other);
        fclose($a);
        $b = runtime_create_file($second, runtime_private_mode(0660));
        if (!$b || fwrite($b, 'new') !== 3 || !fflush($b) || (function_exists('fsync') && !@fsync($b))) return $result;
        $identity = fstat($b);
        fclose($b);
        if (!function_exists('rename') || !@rename($second, $first)) return $result;
        clearstatcache(true, $first);
        $published = @lstat($first);
        $result['replace'] = $published && $identity['ino'] === $published['ino'] && $identity['dev'] === $published['dev']
            && @file_get_contents($first) === 'new';
        return $result;
    } finally {
        foreach ([$a, $b, $other] as $handle) if (is_resource($handle)) fclose($handle);
        if ($a) @unlink($first);
        if ($b) @unlink($second);
    }
}

/** Read-only directory checks for the web worker. The updater still checks every target. */
function runtime_targets_writable(array $paths): bool
{
    foreach ($paths as $path) {
        if (is_link($path) || !is_dir($path) || !is_writable($path) || !is_executable($path)
            || (@fileperms($path) & 0002) !== 0) return false;
    }
    return true;
}

/** Read-only on GET. Only an explicit installer or owner POST runs probes. */
function runtime_storage_checks(string $backend, string $public, string $sessions, bool $probe): array
{
    $root = dirname($backend);
    $var = $backend . '/var';
    $locks = runtime_lock_directory($backend);
    $checks = [
        'runtime' => runtime_targets_writable([$var]) && !(fileperms($var) & 0007),
        'sessions' => runtime_targets_writable([$sessions]) && is_readable($sessions) && !(fileperms($sessions) & 0007),
        'lock' => null, 'replace' => null,
        'updates' => class_exists('ZipArchive') && runtime_targets_writable([$root, $backend, $var, $root . '/app',
            $root . '/dashboard', $root . '/schema', $public, is_dir($root . '/tools') ? $root . '/tools' : $root]),
        'extensions' => class_exists('ZipArchive') && function_exists('chmod')
            && runtime_targets_writable([$root . '/plugins', $public . '/views/themes']),
        'uploads' => function_exists('move_uploaded_file') && runtime_targets_writable([is_dir($root . '/private_files') ? $root . '/private_files' : $root,
            $public . '/static/img', is_dir($public . '/static/files') ? $public . '/static/files' : $public . '/static']),
        'cache' => runtime_targets_writable([is_dir($var . '/public-cache') ? $var . '/public-cache' : $var]),
    ];
    if ($probe) {
        $state = runtime_storage_probe($var);
        $coordination = runtime_storage_probe($locks);
        $checks['runtime'] = $checks['runtime'] && $state['write'];
        $checks['lock'] = $coordination['lock'] && $state['lock'];
        $checks['replace'] = $state['replace'];
        $checks['sessions'] = $checks['sessions'] && runtime_storage_probe($sessions)['write'];
        $updates = $var . '/update-operations';
        $checks['updates'] = $checks['updates'] && $checks['replace'] && $checks['lock']
            && (!file_exists($updates) ? !is_link($updates) : !in_array(false, runtime_storage_probe($updates), true));
        $checks['extensions'] = $checks['extensions'] && $checks['replace'] && $checks['lock'];
        $cache = $var . '/public-cache';
        $checks['cache'] = $checks['cache'] && $checks['replace'] && $checks['lock']
            && (!file_exists($cache) ? !is_link($cache) : !in_array(false, runtime_storage_probe($cache), true));
    }
    return $checks;
}
