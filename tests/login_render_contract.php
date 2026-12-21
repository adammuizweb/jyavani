<?php
declare(strict_types=1);

// Render the actual login GET without a database, a configured theme or a web server.
require_once dirname(__DIR__) . '/cfg/helpers/hooks.php';

function settings_get(PDO $pdo, string $key, mixed $default = null): mixed {
    return $key === 'favicon_url' ? $GLOBALS['testIcon'] : $default;
}
function auth_path_matches(string $path): bool { return $path === 'login'; }
function csrf_token(): string { return 'fixture-token'; }
function is_logged_in(): bool { return false; }
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function __(string $value): string { return $value; }
function _e(string $value): void { echo h($value); }
function get_locale(): string { return 'en'; }

$dir = sys_get_temp_dir() . '/jy-login-' . bin2hex(random_bytes(8));
$path = '/dashboard/auth/login/index.php';
$files = [$path, '/app/bootstrap_core.php', '/cfg/helpers/auth_helpers.php'];
$dirs = ['/app', '/cfg', '/cfg/helpers', '/dashboard', '/dashboard/auth', '/dashboard/auth/login'];
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
};
$check(mkdir($dir, 0700), 'fixture directory');
try {
    foreach ($dirs as $folder) $check(mkdir($dir . $folder, 0700), $folder);
    define('BACKEND_PATH', $dir . '/cfg');
    $check(copy(dirname(__DIR__) . $path, $dir . $path), 'copy template');
    foreach (array_slice($files, 1) as $file) $check(touch($dir . $file), $file);
    $connection = new class extends PDO { public function __construct() {} };
    $render = static function (?string $icon) use ($dir, $path, $connection): string {
        $GLOBALS['testIcon'] = $icon;
        $pdo = $connection;
        ob_start();
        try {
            require $dir . $path;
            return (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }
    };
    $html = $render(null);
    $check(str_contains($html, '<link rel="icon" href="/static/img/jyavani.svg">'), 'default logo fallback');
    add_filter('jy_login_logo_url', static fn() => '/logo.webp');
    foreach (['', '   '] as $empty) {
        $check(str_contains($render($empty), '<link rel="icon" href="/logo.webp">'), 'filtered logo fallback');
    }
    foreach (['before_main', 'after_main'] as $hook) {
        add_action('jy_login_' . $hook, static function (PDO $pdo) use ($check, $connection, $hook): void {
            $check($pdo === $connection, 'active connection');
            echo "<!--$hook-->";
        });
    }
    $html = $render('/icon.png?a=1&b="q"');
    $check(substr_count($html, 'rel="icon"') === 1
        && str_contains($html, '<link rel="icon" href="/icon.png?a=1&amp;b=&quot;q&quot;">')
        && str_contains($html, 'class="jy-login__logo" src="/logo.webp"'), 'escaped favicon independent of logo');
    $last = -1;
    foreach (['<body ', '<!--before_main-->', '<main id="site-main"', 'name="csrf_token"', '</main>', '<!--after_main-->', '</body>'] as $marker) {
        $check(substr_count($html, $marker) === 1 && strpos($html, $marker) > $last, 'order: ' . $marker);
        $last = strpos($html, $marker);
    }
    echo "PASS login favicon and main actions\n";
} finally {
    foreach ($files as $file) if (is_file($dir . $file)) unlink($dir . $file);
    foreach (array_reverse($dirs) as $folder) if (is_dir($dir . $folder)) rmdir($dir . $folder);
    rmdir($dir);
}
