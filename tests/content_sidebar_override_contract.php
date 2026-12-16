<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static fn(string $path): string => (string)file_get_contents($root . '/' . $path);
$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

require_once $root . '/cfg/helpers/settings_helpers.php';
require_once $root . '/cfg/helpers/editor_helpers.php';
require_once $root . '/cfg/helpers/null_helpers.php';
function __(string $text): string { return $text; }

$check(content_sidebar_override_normalize('left') === 'left'
    && content_sidebar_override_normalize('right') === 'right'
    && content_sidebar_override_normalize('hide') === 'hide'
    && content_sidebar_override_normalize('invalid') === ''
    && content_sidebar_override_normalize(['left']) === '',
    'content Sidebar overrides use one strict normalizer');

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT, autoload INTEGER NOT NULL DEFAULT 1)');
$pdo->exec("INSERT INTO settings (`key`, `value`, autoload) VALUES ('sidebar_enabled', '0', 1)");
unset($GLOBALS['__jy_settings_autoload_cache']);
$check(content_sidebar_overrides_enabled($pdo) === false,
    'content Sidebar controls follow an explicitly disabled global master');
$pdo->exec("UPDATE settings SET `value` = '1' WHERE `key` = 'sidebar_enabled'");
unset($GLOBALS['__jy_settings_autoload_cache']);
$check(content_sidebar_overrides_enabled($pdo) === true,
    'content Sidebar controls remain available when the global master is enabled');
$pdo->exec("DELETE FROM settings WHERE `key` = 'sidebar_enabled'");
unset($GLOBALS['__jy_settings_autoload_cache']);
$check(content_sidebar_overrides_enabled($pdo) === true,
    'missing global Sidebar state retains the enabled compatibility default');

$stored = ['sidebar' => 'right', 'meta_tags' => ['description' => 'Stored description']];
$check(content_editor_metadata_values(json_encode($stored)) === ['sidebar_override' => 'right', 'meta_description' => 'Stored description']
    && content_editor_metadata_values($stored, ['sidebar_override' => '', 'meta_description' => '']) === ['sidebar_override' => '', 'meta_description' => ''],
    'stored fields survive absent controls and explicitly cleared values stay empty');
foreach (['article', 'page'] as $type) {
    foreach (['add', 'edit'] as $operation) {
        $profile = content_editor_profile($type, $operation);
        foreach (['right', 'left', 'hide', ''] as $choice) {
            $values = content_editor_metadata_values($stored, ['sidebar_override' => $choice]);
            $visible = content_editor_render_sidebar($profile, $values['sidebar_override'], true);
            $hidden = content_editor_render_sidebar($profile, $values['sidebar_override'], false);
            $check(substr_count($visible, ' selected') === 1 && str_contains($visible, 'value="' . $choice . '" selected>')
                && !str_contains($hidden, '<select') && str_contains($hidden, 'type="hidden" name="sidebar_override" value="' . $choice . '"'),
                "$type $operation retains '$choice' in both visual and hidden controls");
        }
    }
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " content Sidebar override contract check(s) failed.\n");
    exit(1);
}

echo "Content Sidebar override contract passed ({$checks} checks).\n";
