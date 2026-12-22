<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$layout = file_get_contents($root . '/app/layout.php') ?: '';
$main = file_get_contents($root . '/public/static/assets/js/main.js') ?: '';
$script = file_get_contents($root . '/public/views/themes/default/assets/js/script.js') ?: '';
$css = file_get_contents($root . '/public/views/themes/default/assets/css/style.css') ?: '';

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$check(str_contains($layout, '$themeColorScheme = \'light dark\';'), 'layout defines a system color-scheme fallback');
$check(str_contains($layout, '$themeColorScheme = \'only light\';'), 'layout emits only light for explicit Light mode');
$check(str_contains($layout, 'meta name="color-scheme"'), 'layout emits the color-scheme meta');
$check(str_contains($main, 'window.JYAVANI_SYNC_COLOR_SCHEME'), 'core JavaScript exposes color-scheme synchronization');
$check(str_contains($main, 'serverRoot.classList.contains(\'theme-light\')'), 'core JavaScript honors the server-rendered theme on first load');
$check(str_contains($main, 'root.style.colorScheme = scheme'), 'core JavaScript updates the root color scheme');
$check(str_contains($main, 'meta[name="color-scheme"]'), 'core JavaScript updates the color-scheme meta');
$check(str_contains($script, 'syncColorScheme(theme);'), 'default theme selector synchronizes the selected scheme');
$check(str_contains($css, 'color-scheme: light dark;'), 'default theme keeps system scheme support');
$check(str_contains($css, 'html.theme-light{ color-scheme: only light; }'), 'default theme prevents forced dark in Light mode');

if ($failures !== []) {
    fwrite(STDERR, 'RESULT: ' . count($failures) . " failure(s)
");
    exit(1);
}
echo "RESULT: ALL PASS
";
