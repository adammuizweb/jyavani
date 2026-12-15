<?php
declare(strict_types=1);

$root = dirname(__DIR__);
define('PUBLIC_PATH', $root . '/public');
define('VIEWS_BASE', PUBLIC_PATH . '/views/themes');
require_once $root . '/app/bootstrap_theme.php';

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$pdo = new PDO('sqlite::memory:');
ob_start();
$legacyResult = render_assigned_slot($pdo, 'content', 'posts_single:example', ['post' => ['id' => 1]]);
$legacyOutput = (string)ob_get_clean();

$check($legacyResult === null && $legacyOutput === '',
    'legacy four-argument controller probes remain a silent no-op when no legacy renderer is installed');
$check(render_assigned_slot('single.post', 'fallback') === 'fallback',
    'the original two-argument fallback contract remains compatible');

$bootstrap = (string)file_get_contents($root . '/app/bootstrap_theme.php');
$controllers = '';
foreach (['ArchiveController.php', 'AuthorController.php', 'PageController.php', 'PostController.php'] as $controller) {
    $controllers .= (string)file_get_contents($root . '/app/controllers/' . $controller);
}
$check(str_contains($bootstrap, 'PDO|string $slotOrPdo')
    && substr_count($controllers, 'render_assigned_slot($pdo,') >= 10,
    'the installed shim explicitly accepts the historical PDO-first calls still exercised by Core controllers');

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " assertion(s) failed.\n");
    exit(1);
}
echo "RESULT: ALL PASS\n";
