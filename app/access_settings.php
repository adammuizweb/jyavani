<?php
declare(strict_types=1);

function jy_access_path(string $root): string
{
    $backend = jy_dev_lock_environment_value('BACKEND_PATH') ?: $root . '/cfg';
    return rtrim($backend, '/\\') . '/var/site-access.json';
}

function jy_access_read(string $path): array
{
    if (is_link($path)) throw new RuntimeException('Invalid access settings path');
    if (!file_exists($path)) return ['mode'=>'public','redirect'=>'','routes'=>'{}','files'=>'[]','hash'=>''];
    $raw = file_get_contents($path, false, null, 0, 65537);
    if (!is_string($raw) || strlen($raw)>65536) throw new RuntimeException('Invalid access settings size');
    $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    foreach (['mode','redirect','routes','files','hash'] as $key) {
        if (!is_string($data[$key] ?? null)) throw new RuntimeException('Invalid access settings');
    }
    if (!in_array($data['mode'], ['public','archive','dev'], true)) throw new RuntimeException('Invalid access mode');
    return $data;
}

function jy_access_save(string $path, array $old, array $next): void
{
    $dir = dirname($path);
    $json = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if (strlen($json)>65536 || !is_writable($dir)) throw new RuntimeException('Access settings unavailable');
    $lock = fopen($path.'.lock','c');
    if (!$lock) throw new RuntimeException('Access settings unavailable');
    try {
        if (!flock($lock,LOCK_EX) || jy_access_read($path)!==$old) throw new RuntimeException('Access settings changed');
        $tmp = tempnam($dir, 'access-');
        if (!$tmp || dirname($tmp)!==realpath($dir) || !chmod($tmp,0600)
            || file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,$path)) {
            throw new RuntimeException('Access settings unavailable');
        }
    } finally {
        if (!empty($tmp) && is_file($tmp)) unlink($tmp);
        fclose($lock);
    }
}

function jy_access_apply(string $root): void
{
    $path = jy_access_path($root);
    try {
        $data = jy_access_read($path);
    } catch (Throwable $e) {
        jy_dev_lock_unavailable();
    }
    // Deployment restrictions always take priority over dashboard preferences.
    foreach (['DEV_LOCK_ENABLED','ARCHIVE_MODE_ENABLED'] as $flag) {
        if (jy_dev_lock_enabled_value(jy_dev_lock_environment_value($flag)) !== false) {
            $GLOBALS['jy_access_managed'] = true;
            return;
        }
    }
    if ($data['mode']==='dev') {
        putenv('DEV_LOCK_ENABLED=1');
        putenv('DEV_LOCK_PASSWORD_HASH='.$data['hash']);
    } elseif ($data['mode']==='archive') {
        putenv('ARCHIVE_MODE_ENABLED=1');
        putenv('ARCHIVE_PUBLIC_REDIRECT='.$data['redirect']);
        putenv('ARCHIVE_REDIRECTS='.$data['routes']);
        putenv('ARCHIVE_PUBLIC_FILES='.$data['files']);
    }
}
