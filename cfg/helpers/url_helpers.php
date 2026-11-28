<?php
// url_helpers.php (atau di i18n_helpers.php)

function url_for(string $path = '', ?string $locale = null) : string {
    // path seharusnya tanpa leading slash atau bisa menerima juga '/foo' -> kita normalisasi
    $path = (string)$path;
    if ($path === '' || $path === '/') $path = '/';
    // Ensure single leading slash
    $path = '/' . ltrim($path, '/');

    $locale = $locale ?? get_locale();
    $default = default_locale();

    // If locale is default, do NOT prefix. Otherwise, prefix like '/id'
    if ($locale === $default) {
        return $path;
    }
    // Avoid double slashes: '/id/' + '/slug' -> '/id/slug'
    return '/' . $locale . rtrim($path, '/');
}

/** Append a raw query string before any fragment without creating a second question mark. */
function url_append_query_string(string $url, string $query): string {
    if ($query === '') return $url;
    if (preg_match('/[\r\n\0]/', $url)) return '';

    [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
    $separator = str_contains($base, '?')
        ? (str_ends_with($base, '?') || str_ends_with($base, '&') ? '' : '&')
        : '?';
    return $base . $separator . $query . ($fragment !== null ? '#' . $fragment : '');
}

/** File-like request paths must not receive collection-style trailing slashes. */
function url_path_is_file_like(string $path): bool {
    $path = parse_url($path, PHP_URL_PATH);
    if (!is_string($path)) return false;
    return preg_match('#(?:^|/)[^/]+\.(?:[a-z0-9]{1,10}|webmanifest)$#i', $path) === 1;
}

/** Validate and normalize an absolute HTTP(S) origin without a path. */
function app_normalize_site_url(string $candidate): ?string {
    $candidate = trim($candidate);
    if ($candidate === '' || strlen($candidate) > 2048 || preg_match('/[\x00-\x20\x7F]/', $candidate) === 1) return null;
    try {
        $parts = parse_url($candidate);
    } catch (ValueError) {
        $parts = false;
    }
    if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        || !is_string($parts['host'] ?? null) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !in_array((string)($parts['path'] ?? ''), ['', '/'], true)) return null;

    $scheme = strtolower((string)$parts['scheme']);
    $host = strtolower(rtrim(trim($parts['host']), '.'));
    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
        $host = substr($host, 1, -1);
    }
    $validHost = filter_var($host, FILTER_VALIDATE_IP) !== false
        || $host === 'localhost'
        || preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $host) === 1;
    if (!$validHost) return null;

    $authority = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
    if (isset($parts['port'])) {
        $port = (int)$parts['port'];
        if ($port < 1 || $port > 65535) return null;
        if (!(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) $authority .= ':' . $port;
    }
    return $scheme . '://' . $authority;
}

function app_site_origin_configuration(?PDO $pdo = null): array {
    $pdo ??= ($GLOBALS['pdo'] ?? null);
    $environment = trim((string)(getenv('APP_SITE_URL') ?: ''));
    if ($environment !== '') {
        $normalized = app_normalize_site_url($environment);
        return [
            'origin' => $normalized ?? 'http://localhost',
            'source' => 'environment',
            'configured' => $environment,
            'valid' => $normalized !== null,
        ];
    }

    $configured = $pdo instanceof PDO && function_exists('settings_get')
        ? trim((string)settings_get($pdo, 'site_url', ''))
        : '';
    if ($configured !== '') {
        $normalized = app_normalize_site_url($configured);
        return [
            'origin' => $normalized ?? 'http://localhost',
            'source' => 'database',
            'configured' => $configured,
            'valid' => $normalized !== null,
        ];
    }

    // Existing installations may still have the old host-only setting.
    $legacyHost = $pdo instanceof PDO && function_exists('settings_get')
        ? trim((string)settings_get($pdo, 'site_host', ''))
        : '';
    if ($legacyHost !== '') {
        $forceHttps = in_array(strtolower(trim((string)(getenv('FORCE_HTTPS') ?: ''))), ['1', 'true', 'yes'], true);
        $requestHttps = !empty($_SERVER['HTTPS']) && !in_array(strtolower((string)$_SERVER['HTTPS']), ['off', '0'], true);
        $candidate = ($forceHttps || $requestHttps ? 'https://' : 'http://') . $legacyHost;
        $normalized = app_normalize_site_url($candidate);
        return [
            'origin' => $normalized ?? 'http://localhost',
            'source' => 'legacy_site_host',
            'configured' => $legacyHost,
            'valid' => $normalized !== null,
        ];
    }

    return ['origin' => 'http://localhost', 'source' => 'fallback', 'configured' => '', 'valid' => false];
}

/** Return the canonical deployment origin without trusting an arbitrary Host header. */
function app_site_origin(?PDO $pdo = null): string {
    return app_site_origin_configuration($pdo)['origin'];
}

/** Observe the server-selected request origin for diagnostics, never canonical URL generation. */
function app_observed_request_origin(): ?string {
    $serverName = strtolower(rtrim(trim((string)($_SERVER['SERVER_NAME'] ?? '')), '.'));
    if ($serverName === '') return null;
    $https = !empty($_SERVER['HTTPS']) && !in_array(strtolower((string)$_SERVER['HTTPS']), ['off', '0'], true);
    $scheme = $https ? 'https' : 'http';
    $port = (int)($_SERVER['SERVER_PORT'] ?? ($https ? 443 : 80));
    $candidate = $scheme . '://' . (filter_var($serverName, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $serverName . ']' : $serverName);
    if (!(($https && $port === 443) || (!$https && $port === 80))) $candidate .= ':' . $port;
    return app_normalize_site_url($candidate);
}

function app_site_origin_diagnostics(?PDO $pdo = null): array {
    $configuration = app_site_origin_configuration($pdo);
    $observed = app_observed_request_origin();
    return $configuration + [
        'observed_origin' => $observed,
        'matches_request' => $observed === null ? null : hash_equals($configuration['origin'], $observed),
    ];
}
