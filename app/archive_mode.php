<?php
declare(strict_types=1);

// All policy values come from the deployment, never from a query or Host header.
function jy_archive_policy(string $redirect, string $routes, string $files): array
{
    $map = json_decode($routes, false, 8, JSON_THROW_ON_ERROR);
    $public = json_decode($files, false, 8, JSON_THROW_ON_ERROR);
    if (!is_object($map) || !is_array($public)) {
        throw new InvalidArgumentException('Invalid archive policy.');
    }
    $map = (array)$map;
    if ($redirect !== '') $map['/'] = $redirect;
    foreach ($map as $path => $url) {
        if (!is_string($path) || !str_starts_with($path, '/') || strpbrk($path, "?#") !== false) {
            throw new InvalidArgumentException('Invalid archive path.');
        }
        if ($url === 410) continue;
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) !== null
            || str_contains($url, '\\')) {
            throw new InvalidArgumentException('Invalid archive redirect.');
        }
    }
    foreach ($public as $path) {
        if (!is_string($path) || !preg_match('~^/static/(?:img|files)/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$~D', $path)) {
            throw new InvalidArgumentException('Invalid archive file.');
        }
    }
    return [$map, $public];
}

function jy_archive_headers(): void
{
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
}

function jy_archive_owner(PDO $pdo): bool
{
    if (!is_logged_in()) return false;
    $actor = authorization_actor($pdo);
    return ($actor['is_site_owner'] ?? false) === true;
}

/** Zero continues Core routing. All other results terminate this request. */
function jy_archive_status(array $policy, string $path, string $method, bool $owner, bool $assetCheck): int
{
    [$redirects, $publicFiles] = $policy;
    $read = in_array($method, ['GET', 'HEAD'], true);
    if ($assetCheck) {
        return $owner || ($read && in_array($path, $publicFiles, true)) ? 204 : 403;
    }
    if ($owner) return 0;
    if ($read && isset($redirects[$path])) return $redirects[$path] === 410 ? 410 : 301;
    return $read && $path === '/robots.txt' ? 200 : 404;
}

function jy_archive_enforce(PDO $pdo, array $policy, bool $assetCheck, bool $soft = false): void
{
    $path = explode('?', (string)($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? '');
    // Soft mode exposes only the exact branding images, never an uploads directory.
    if ($soft && $assetCheck && preg_match('~^/static/img/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*\.(?:png|jpe?g|webp|gif|avif|ico|svg)$~iD', $path)) {
        require_once __DIR__.'/bootstrap_theme.php';
        $logo = function_exists('theme_mod') ? theme_mod('logo', '') : '';
        $favicon = settings_get($pdo, 'favicon_url', '') ?? '';
        $icons = $favicon !== '' ? [$favicon] : [
            '/static/img/favicon/favicon.ico', '/static/img/favicon/favicon-16x16.png',
            '/static/img/favicon/favicon-32x32.png', '/static/img/favicon/jyavani.svg',
            '/static/img/favicon/apple-touch-icon.png',
        ];
        if ($path === '/static/img/jyavani.svg' || $path === $logo || in_array($path, $icons, true)) {
            $policy[1][] = $path;
        }
    }
    $status = jy_archive_status($policy, $path, $method, jy_archive_owner($pdo), $assetCheck);
    if ($status === 0) return;
    http_response_code($status);
    if ($soft && $status === 404 && !$assetCheck && $method === 'GET') {
        // Render only the 404 slot. Never dispatch the requested route or a preview.
        define('JY_SOFT_ARCHIVE', true);
        $GLOBALS['robots_meta'] = 'noindex,nofollow,noarchive';
        require __DIR__.'/frontend_404.php';
        exit;
    }
    if ($status === 301) {
        header('Location: ' . $policy[0][$path], true, 301);
    } elseif ($status === 200) {
        header('Content-Type: text/plain; charset=utf-8');
        if ($method !== 'HEAD') echo "User-agent: *\nDisallow: /\n";
    }
    exit;
}
