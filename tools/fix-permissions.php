<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('BACKEND_PATH', dirname(__DIR__) . '/cfg');
require_once BACKEND_PATH . '/helpers/runtime_storage.php';
require_once BACKEND_PATH . '/env.php';
if (is_file(BACKEND_PATH . '/.env')) load_env(BACKEND_PATH . '/.env');

$var = BACKEND_PATH . '/var';
if (is_link(BACKEND_PATH) || is_link($var) || !is_dir($var)) {
    fwrite(STDERR, "Check cfg/var before repairing runtime permissions.\n");
    exit(1);
}
$dirs = [
    'runtime' => $var,
    'lifecycle locks' => runtime_lock_directory(BACKEND_PATH),
    'sessions' => getenv('SESSION_SAVE_PATH') ?: $var . '/sessions',
];
foreach (['terminal-tokens', 'uploads', 'plugin-backups', 'theme-backups', 'update-operations', 'public-cache'] as $name) {
    $dirs[$name] = $var . '/' . $name;
}
echo 'Runtime permission model: ' . runtime_storage_model() . PHP_EOL;
$failed = false;
foreach ($dirs as $label => $path) {
    if (!file_exists($path) && !is_link($path)) continue;
    if ($path !== $var && dirname($path) !== $var) {
        echo "[SKIP] $label: manage external storage separately.\n";
        continue;
    }
    $ok = runtime_private_directory($path, false);
    $failed = $failed || !$ok;
    echo ($ok ? '[OK] ' : '[CHECK] ') . $label . PHP_EOL;
}
exit($failed ? 1 : 0);
