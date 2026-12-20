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
    if (!file_exists($path)) return ['mode'=>'public','behavior'=>'hard','redirect'=>'','routes'=>'{}','files'=>'[]','hash'=>''];
    $raw = file_get_contents($path, false, null, 0, 65537);
    if (!is_string($raw) || strlen($raw)>65536) throw new RuntimeException('Invalid access settings size');
    $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    foreach (['mode','redirect','routes','files','hash'] as $key) {
        if (!is_string($data[$key] ?? null)) throw new RuntimeException('Invalid access settings');
    }
    if (!in_array($data['mode'], ['public','archive','dev'], true)) throw new RuntimeException('Invalid access mode');
    // Archives saved before the selector must keep their original behavior.
    if (!array_key_exists('behavior', $data)) $data['behavior'] = 'hard';
    if (!in_array($data['behavior'], ['soft','hard'], true)) throw new RuntimeException('Invalid archive behavior');
    return $data;
}

function jy_access_save(string $path, array $old, array $next): void
{
    require_once dirname(__DIR__) . '/cfg/helpers/runtime_storage.php';
    if (!in_array($next['behavior'] ?? null, ['hard','soft'], true)
        || !in_array($next['mode'] ?? null, ['public','dev','archive'], true)) {
        throw new InvalidArgumentException('Invalid access mode');
    }
    $dir = dirname($path);
    $json = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if (strlen($json)>65536 || !is_writable($dir)) throw new RuntimeException('Access settings unavailable');
    $lock = fopen($path.'.lock','c');
    if (!$lock) throw new RuntimeException('Access settings unavailable');
    try {
        if (!flock($lock,LOCK_EX) || jy_access_read($path)!==$old) throw new RuntimeException('Access settings changed');
        $tmp = tempnam($dir, 'access-');
        if (!$tmp || dirname($tmp)!==realpath($dir) || !runtime_set_mode($tmp,0600)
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
    $dev = jy_dev_lock_enabled_value(jy_dev_lock_environment_value('DEV_LOCK_ENABLED'));
    $archive = jy_dev_lock_enabled_value(jy_dev_lock_environment_value('ARCHIVE_MODE_ENABLED'));
    if ($dev === null || $archive === null || ($dev && $archive)) {
        jy_dev_lock_unavailable();
    }
    if ($dev || $archive) {
        $GLOBALS['jy_access_managed'] = $dev ? 'dev' : 'archive';
        return;
    }
    if ($data['mode']==='dev') {
        putenv('DEV_LOCK_ENABLED=1');
        putenv('DEV_LOCK_PASSWORD_HASH='.$data['hash']);
    } elseif ($data['mode']==='archive') {
        putenv('ARCHIVE_MODE_ENABLED=1');
        putenv('ARCHIVE_BEHAVIOR='.$data['behavior']);
        putenv('ARCHIVE_PUBLIC_REDIRECT='.$data['redirect']);
        putenv('ARCHIVE_REDIRECTS='.$data['routes']);
        putenv('ARCHIVE_PUBLIC_FILES='.$data['files']);
    }
}

function jy_access_selection(array $data, array $input): array
{
    $mode = $input['mode'] ?? null;
    $allowed = ['revision','mode'];
    if ($mode === 'dev') $allowed = array_merge($allowed, ['password','confirm']);
    if ($mode === 'archive') $allowed = array_merge($allowed, ['routes','files','redirect','behavior']);
    if (!in_array($mode, ['public','dev','archive'], true)
        || array_diff(array_keys($input), $allowed) || array_diff($allowed, array_keys($input))
        || array_filter($input, static fn($v) => !is_string($v))
        || !hash_equals(hash('sha256', json_encode($data)), $input['revision'])) {
        throw new RuntimeException('Invalid or outdated access selection');
    }
    $next = $data;
    $next['mode'] = $mode;
    if ($mode !== 'dev') $next['hash'] = '';
    $field = static fn(string $key): string => $input[$key];
    if ($mode === 'archive') {
        if (!in_array($input['behavior'], ['soft','hard'], true)) {
            throw new RuntimeException('Invalid archive behavior');
        }
        $next['behavior'] = $input['behavior'];
        $routes = [];
        foreach (preg_split('/\R/',trim($field('routes'))) as $line) {
            if (trim($line)==='') continue;
            $pair = preg_split('/\s+/',trim($line),2);
            if (count($pair)!==2 || isset($routes[$pair[0]]) || $pair[0]==='/') throw new InvalidArgumentException();
            $routes[$pair[0]] = $pair[1]==='410' ? 410 : $pair[1];
        }
        $files = array_values(array_filter(array_map('trim',preg_split('/\R/',$field('files'))),'strlen'));
        $next['redirect'] = trim($field('redirect'));
        $next['routes'] = json_encode((object)$routes,JSON_THROW_ON_ERROR);
        $next['files'] = json_encode($files,JSON_THROW_ON_ERROR);
        jy_archive_policy($next['redirect'],$next['routes'],$next['files']);
    } elseif ($mode === 'dev' && ($data['mode'] !== 'dev' || $input['password'] !== '' || $input['confirm'] !== '')) {
        $pass=$field('password');
        if (strlen($pass)<12 || strlen($pass)>72 || str_contains($pass,"\0") || !hash_equals($pass,$field('confirm'))) {
            throw new InvalidArgumentException();
        }
        $next['hash']=password_hash($pass,PASSWORD_DEFAULT);
    }
    return $next;
}
