<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/archive_mode.php';
require_once dirname(__DIR__) . '/app/dev_lock.php';

function check_archive(bool $condition, string $description): void
{
    if (!$condition) throw new RuntimeException($description);
    echo "PASS $description\n";
}

check_archive(jy_dev_lock_enabled_value(null) === false, 'Archive is opt-in');
check_archive(jy_dev_lock_enabled_value('invalid') === null, 'Invalid switch is not treated as off');
[$routes, $files] = jy_archive_policy('https://example.org/', '{"/old/":"https://example.org/new/","/gone":410}', '["/static/files/report.pdf"]');
check_archive($routes['/'] === 'https://example.org/' && $routes['/gone'] === 410, 'Root redirect and retirement');
check_archive(!isset($routes['/old']) && !isset($routes['/old/child']), 'Exact paths only');
check_archive($files === ['/static/files/report.pdf'], 'Only named files are public');
foreach ([
    ['http://example.org/', '{}', '[]'],
    ['https://user@example.org/', '{}', '[]'],
    ['', '{"x":410}', '[]'],
    ['', '{"/x":"//example.org"}', '[]'],
    ['', '{"/x":302}', '[]'],
    ['', '[]', '[]'],
    ['', '{}', '{}'],
    ['', '{}', '["/static/files/../secret"]'],
    ['', '{}', '["/static/img/*"]'],
    ['', '{}', '["/private/internal.pdf"]'],
    ['', '{', '[]'],
] as $args) {
    try {
        jy_archive_policy(...$args);
        throw new RuntimeException('Expected invalid policy to fail');
    } catch (JsonException | InvalidArgumentException $error) {
        echo "PASS Invalid policy rejected\n";
    }
}

foreach ([
    ['/', 'GET', false, false, 301],
    ['/', 'POST', false, false, 404],
    ['/', 'GET', true, false, 0],
    ['/old/', 'HEAD', false, false, 301],
    ['/gone', 'GET', false, false, 410],
    ['/gone', 'GET', true, false, 0],
    ['/sitemap.xml', 'GET', false, false, 404],
    ['/robots.txt', 'GET', false, false, 200],
    ['/static/files/report.pdf', 'GET', false, true, 204],
    ['/static/files/report.pdf', 'POST', false, true, 403],
    ['/static/files/private.pdf', 'GET', false, true, 403],
    ['/static/files/private.pdf', 'GET', true, true, 204],
] as [$path, $method, $owner, $asset, $expected]) {
    $actual = jy_archive_status([$routes, $files], $path, $method, $owner, $asset);
    check_archive($actual === $expected, "$method $path returns $expected");
}
