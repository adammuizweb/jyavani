<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/cfg/helpers/package_archive.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/update_metadata_http.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/extension_compatibility.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/extension_release_manifest.php';

class ThemeStoreClient
{
    private const STORE_BASE = 'https://jyavani.org/theme-store';
    private const UPDATE_TTL = 3600;
    private const MAX_PACKAGE_BYTES = 50 * 1024 * 1024;
    private const MAX_ARCHIVE_ENTRIES = 5000;
    private const MAX_ENTRY_BYTES = 64 * 1024 * 1024;
    private const MAX_TOTAL_UNCOMPRESSED_BYTES = 256 * 1024 * 1024;
    private const MAX_COMPRESSION_RATIO = 200;
    private const MAX_DECISIONS = 64;
    private const MAX_ISSUES = 64;
    private const MAX_TECHNOLOGY_BYTES = 1024;

    private static function technologyMetadata(array $metadata): array|false
    {
        if (!array_key_exists('technology', $metadata)) return [];
        if ($metadata['technology'] === null) return false;
        $encoded = json_encode($metadata['technology'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_TECHNOLOGY_BYTES) return false;
        $technology = extension_technology_profile($metadata, 'theme');
        if (($technology['aware'] ?? false) !== true || !is_array($technology['profile'] ?? null)) return false;
        $compatibilityErrors = [
            'Extension targets another Jyavani distribution',
            'Extension targets another implementation API',
            'Theme API requirement is not satisfied',
        ];
        foreach ($technology['errors'] ?? [] as $error) if (!in_array($error, $compatibilityErrors, true)) return false;
        return $technology['profile'];
    }

    public static function fetchCatalogPage(string $query = '', string $cursor = '', int $limit = 24): ?array
    {
        $query = trim($query);
        if (preg_match('//u', $query) !== 1 || strlen($query) > 400 || mb_strlen($query) > 100
            || strlen($cursor) > 2048 || $limit < 1 || $limit > 48) return null;
        $url = self::STORE_BASE . '/?api_version=2&limit=' . $limit;
        if ($query !== '') $url .= '&q=' . rawurlencode($query);
        if ($cursor !== '') $url .= '&cursor=' . rawurlencode($cursor);
        $data = update_metadata_fetch_json($url, 'JyavaniCMS-ThemeCatalog');
        if (!is_array($data) || ($data['schema_version'] ?? null) !== 2
            || !is_array($data['themes'] ?? null) || count($data['themes']) > $limit
            || !is_array($data['pagination'] ?? null)) return null;

        $themes = [];
        $seen = [];
        foreach ($data['themes'] as $theme) {
            if (!is_array($theme)) return null;
            $name = (string)($theme['name'] ?? '');
            $title = trim((string)($theme['title'] ?? ''));
            $version = trim((string)($theme['version'] ?? ''));
            if (preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $name) !== 1 || isset($seen[$name])
                || $title === '' || strlen($title) > 1020 || $version === '' || strlen($version) > 50) return null;
            $seen[$name] = true;
            $screenshot = extension_store_artwork_url('theme', $name, (string)($theme['screenshot'] ?? ''));
            $homepage = self::validatedPublicUrl((string)($theme['homepage'] ?? ''));
            $technology = self::technologyMetadata($theme);
            if ($technology === false) return null;
            $parsedTheme = [
                'name' => $name,
                'title' => $title,
                'version' => $version,
                'php_required' => mb_substr(trim((string)($theme['php_required'] ?? '')), 0, 20),
                'description' => mb_substr(trim((string)($theme['description'] ?? '')), 0, 500),
                'author' => mb_substr(trim((string)($theme['author'] ?? '')), 0, 255),
                'homepage' => $homepage,
                'screenshot' => $screenshot,
                'avg_rating' => max(0, min(5, (float)($theme['avg_rating'] ?? 0))),
                'total_ratings' => max(0, (int)($theme['total_ratings'] ?? 0)),
            ];
            if ($technology !== []) $parsedTheme['technology'] = $technology;
            $themes[] = $parsedTheme;
        }
        $pagination = $data['pagination'];
        $hasMore = ($pagination['has_more'] ?? false) === true;
        $nextCursor = $pagination['next_cursor'] ?? null;
        if (($nextCursor !== null && (!is_string($nextCursor) || preg_match('/\A[A-Za-z0-9_-]{1,2048}\z/', $nextCursor) !== 1))
            || ($hasMore && (!is_string($nextCursor) || $nextCursor === $cursor))) return null;
        return [
            'store_name' => mb_substr(trim((string)($data['store_name'] ?? 'Jyavani Theme Store')), 0, 100),
            'themes' => $themes,
            'pagination' => ['has_more' => $hasMore, 'next_cursor' => $hasMore ? $nextCursor : null],
        ];
    }

    public static function fetchOfficialTheme(string $name): ?array
    {
        if (preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $name) !== 1) return null;
        $data = update_metadata_fetch_json(self::STORE_BASE . '/' . rawurlencode($name) . '/version.json', 'JyavaniCMS-ThemeInstall');
        if (!is_array($data) || !hash_equals($name, (string)($data['name'] ?? ''))
            || !is_string($data['version'] ?? null) || trim($data['version']) === ''
            || preg_match('/\A[a-f0-9]{64}\z/', strtolower((string)($data['checksum'] ?? ''))) !== 1) return null;
        $technology = self::technologyMetadata($data);
        if ($technology === false) return null;
        $download = self::validatedStoreUrl((string)($data['download_url'] ?? ''), '/theme-store/download/' . rawurlencode($name) . '/');
        if ($download === '') return null;
        $data['download_url'] = $download;
        $data['checksum'] = strtolower((string)$data['checksum']);
        if ($technology !== []) $data['technology'] = $technology;
        return $data;
    }

    private static function validatedStoreUrl(string $url, string $pathPrefix): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string)($parts['host'] ?? '')) !== 'jyavani.org' || isset($parts['port'])
            || !str_starts_with((string)($parts['path'] ?? ''), $pathPrefix)) return '';
        return $url;
    }

    private static function validatedPublicUrl(string $url): string
    {
        if ($url === '') return '';
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $url : '';
    }

    public static function checkUpdates(PDO $pdo): array
    {
        return self::checkUpdatesDetailed($pdo)['updates'];
    }

    public static function checkUpdatesDetailed(PDO $pdo, ?array $themes = null, ?float $deadline = null): array
    {
        self::loadThemeHelpers();
        $scanFolders = theme_registration_lock_folders($pdo);
        if (is_array($themes)) $scanFolders = array_merge($scanFolders, array_keys($themes));
        $scanLocks = self::discoveryLocks(theme_lifecycle_lock_keys($scanFolders), $deadline);
        try {
            if ($themes === null) {
                if (function_exists('register_all_themes_from_fs')) register_all_themes_from_fs($pdo);
                $themes = self::scanInstalledThemes($pdo);
            }
            $transient = self::readTransient();
            $baselineGeneration = (string)($transient['generation'] ?? '');
            $baselineUpdates = is_array($transient['updates'] ?? null) ? $transient['updates'] : [];
            $baselineInstalledVersions = is_array($transient['installed_versions'] ?? null) ? $transient['installed_versions'] : [];
            // Core ships and replaces the bundled default theme.
            unset($themes['default']);
            $baselinePhysical = [];
            foreach (array_keys($themes) as $folder) {
                try {
                    $physical = self::readPhysicalManifest((string)$folder)['manifest'];
                    $baselinePhysical[(string)$folder] = hash('sha256', json_encode($physical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    $themes[$folder] = $physical;
                } catch (Throwable $error) {
                    unset($themes[$folder]);
                }
            }
        } finally {
            theme_operation_release($scanLocks);
        }
        $updates = $baselineUpdates;
        $eligible = [];
        $observed = [];
        $fetched = 0;
        $failed = [];
        $now = time();
        $remainingEligible = count(array_filter($themes, static fn(mixed $manifest): bool => is_array($manifest) && !empty($manifest['store'])));

        foreach ($themes as $folder => $manifest) {
            $store = $manifest['store'] ?? null;
            if (!$store) continue;
            $eligible[$folder] = true;
            $storeUrl = extension_store_base_url('theme', $store['url'] ?? self::STORE_BASE);
            $storeSlug = $store['slug'] ?? $folder;
            $currentVersion = $manifest['version'] ?? '0.0.0';

            $itemDeadline = self::itemDeadline($deadline, $remainingEligible);
            $remainingEligible--;
            $latest = self::fetchVersionInfo($storeUrl . '/' . $storeSlug . '/version.json', $itemDeadline);
            if ($latest === null || !is_string($latest['version'] ?? null) || trim($latest['version']) === '') {
                $failed[] = $folder;
                $observed[$folder] = false;
                if (isset($updates[$folder]) && is_array($updates[$folder])) $updates[$folder]['actionable'] = false;
                continue;
            }
            if (!is_string($latest['checksum'] ?? null) || preg_match('/^[a-f0-9]{64}$/i', $latest['checksum']) !== 1) {
                $failed[] = $folder;
                $observed[$folder] = false;
                if (isset($updates[$folder]) && is_array($updates[$folder])) $updates[$folder]['actionable'] = false;
                continue;
            }
            $fetched++;

            if (version_compare($latest['version'] ?? '0.0.0', $currentVersion, '>')) {
                $compatibilityErrors = self::compatibilityErrors($latest);
                $candidate = [
                    'current_version' => $currentVersion,
                    'new_version' => $latest['version'],
                    'download_url' => $latest['download_url'] ?? ($storeUrl . '/download/' . $storeSlug . '/'),
                    'changelog' => $latest['changelog'] ?? '',
                    'zip_size' => $latest['zip_size'] ?? 0,
                    'php_required' => $latest['php_required'] ?? '',
                    'compatible' => $compatibilityErrors === [],
                    'compatibility_errors' => $compatibilityErrors,
                    'checksum' => $latest['checksum'] ?? '',
                    'checked_at' => $now,
                    'actionable' => true,
                ];
                if (array_key_exists('technology', $latest)) $candidate['technology'] = $latest['technology'];
                $observed[$folder] = $updates[$folder] = $candidate;
            } else {
                $observed[$folder] = null;
                unset($updates[$folder]);
            }
        }

        $updates = array_intersect_key($updates, $eligible);
        $state = $failed === [] ? 'ok' : ($fetched > 0 ? 'partial' : 'error');
        if ($eligible === []) $state = 'ok';
        $commitLocks = self::discoveryLocks(theme_lifecycle_lock_keys(array_keys($themes)), $deadline);
        try {
            $currentPhysical = [];
            foreach (array_keys($themes) as $folder) {
                try {
                    $physical = self::readPhysicalManifest((string)$folder)['manifest'];
                    $currentPhysical[(string)$folder] = hash('sha256', json_encode($physical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                } catch (Throwable $error) {
                    $currentPhysical[(string)$folder] = null;
                }
            }
            $committed = self::mutateTransient(static function (array $current) use (
                $baselineGeneration, $baselineUpdates, $baselineInstalledVersions, $baselinePhysical, $currentPhysical,
                $eligible, $observed, $state, $failed, $now
            ): array {
            $currentUpdates = is_array($current['updates'] ?? null) ? $current['updates'] : [];
            $installedVersions = is_array($current['installed_versions'] ?? null) ? $current['installed_versions'] : [];
            $generationChanged = (string)($current['generation'] ?? '') !== $baselineGeneration;

            foreach ($eligible as $folder => $_) {
                if (!array_key_exists($folder, $observed)) continue;
                $result = $observed[$folder];
                $baseline = $baselineUpdates[$folder] ?? null;
                $present = $currentUpdates[$folder] ?? null;
                if (($currentPhysical[$folder] ?? null) === null) {
                    unset($currentUpdates[$folder]);
                    continue;
                }
                if (($currentPhysical[$folder] ?? null) !== ($baselinePhysical[$folder] ?? null)) {
                    if (!$generationChanged || $present === $baseline) unset($currentUpdates[$folder]);
                    continue;
                }
                if ($result === false) {
                    if (!$generationChanged || $present === $baseline) {
                        if (is_array($present)) $currentUpdates[$folder]['actionable'] = false;
                    }
                    continue;
                }
                if ($result === null) {
                    if (!$generationChanged || $present === $baseline) unset($currentUpdates[$folder]);
                    continue;
                }

                $candidate = $result;
                $installedVersion = is_string($installedVersions[$folder] ?? null) ? $installedVersions[$folder] : '';
                $installedDuringCheck = $generationChanged
                    && $installedVersion !== (is_string($baselineInstalledVersions[$folder] ?? null) ? $baselineInstalledVersions[$folder] : '');
                if ($installedDuringCheck && $installedVersion !== ''
                    && version_compare($installedVersion, (string)$candidate['current_version'], '>')) {
                    if (version_compare((string)$candidate['new_version'], $installedVersion, '>')) {
                        $candidate['current_version'] = $installedVersion;
                    } else {
                        if (!is_array($present)
                            || !version_compare((string)($present['new_version'] ?? ''), $installedVersion, '>')) {
                            unset($currentUpdates[$folder]);
                        }
                        continue;
                    }
                }
                if (is_array($present)) {
                    $comparison = version_compare((string)($present['new_version'] ?? ''), (string)$candidate['new_version']);
                    if ($comparison > 0 || ($comparison === 0 && $generationChanged && $present !== $baseline)) {
                        continue;
                    }
                }
                $currentUpdates[$folder] = $candidate;
            }

            $current['last_attempt'] = $now;
            if ($state !== 'error') $current['last_check'] = $now;
            $current['state'] = $state;
            $current['errors'] = $failed;
            if ($generationChanged) {
                foreach ($baselineUpdates as $folder => $baseline) {
                    if (!isset($eligible[$folder]) && ($currentUpdates[$folder] ?? null) === $baseline) {
                        unset($currentUpdates[$folder]);
                    }
                }
                $current['updates'] = $currentUpdates;
            } else {
                $current['updates'] = array_intersect_key($currentUpdates, $eligible);
            }
            return $current;
            });
        } finally {
            theme_operation_release($commitLocks);
        }

        return ['state' => $state, 'updates' => self::refreshCompatibility($committed['updates'] ?? []), 'errors' => $failed];
    }

    public static function getCachedUpdates(): array
    {
        $transient = self::readTransient();
        $updates = is_array($transient['updates'] ?? null) ? $transient['updates'] : [];
        $freshAfter = time() - self::UPDATE_TTL;
        $updates = array_filter($updates, static fn(mixed $update): bool => is_array($update)
            && ($update['actionable'] ?? false) === true
            && (int)($update['checked_at'] ?? 0) >= $freshAfter);
        return self::refreshCompatibility($updates);
    }

    public static function compatibilityErrors(array $metadata): array
    {
        self::loadThemeHelpers();
        return extension_technology_errors($metadata, 'theme');
    }

    public static function refreshCompatibility(array $updates): array
    {
        unset($updates['default']);
        foreach ($updates as &$update) {
            if (!is_array($update)) continue;
            $metadata = [];
            if (array_key_exists('technology', $update)) $metadata['technology'] = $update['technology'];
            $errors = self::compatibilityErrors($metadata);
            $update['compatible'] = $errors === [];
            $update['compatibility_errors'] = $errors;
        }
        unset($update);
        return $updates;
    }

    public static function forgetInstalledTheme(string $folder): void
    {
        if (!self::validFolder($folder)) return;
        self::mutateTransient(static function (array $transient) use ($folder): array {
            unset($transient['updates'][$folder], $transient['installed_versions'][$folder]);
            return $transient;
        });
    }

    public static function preflightUpdate(PDO $pdo, string $folder, array $decisions = []): array
    {
        if (!self::validFolder($folder)) return self::safePreflightError('Invalid theme name.');
        $locks = [];
        try {
            self::loadThemeHelpers();
            $normalizedDecisions = self::normalizeDecisions($decisions);
            $locks = theme_operation_acquire(theme_lifecycle_lock_keys([$folder]));
            $update = self::actionableUpdate($folder);
            if ($update === null) {
                return self::safePreflightError('No update available for "' . $folder . '". Run "Check for Updates" first.');
            }
            $compatibilityErrors = self::compatibilityErrors($update);
            if ($compatibilityErrors !== []) {
                return self::safePreflightError('Theme update is incompatible with this Jyavani distribution: ' . implode('; ', $compatibilityErrors));
            }
            $installed = self::readPhysicalManifest($folder);
            return array_merge(['success' => true], self::runPreflight($pdo, $folder, $update, $installed['manifest'], $normalizedDecisions));
        } catch (Throwable $error) {
            error_log('[theme-update-preflight] ' . $error->getMessage());
            return self::safePreflightError('Unable to validate this theme update safely.');
        } finally {
            if (function_exists('theme_operation_release')) theme_operation_release($locks);
        }
    }

    public static function applyUpdate(PDO $pdo, string $folderName, string $progressToken = '', array $decisions = [], ?int $actor = null): array
    {
        if (!self::validFolder($folderName)) {
            if ($progressToken !== '') self::writeProgress($progressToken, 0, __('Invalid theme name.'), true, __('Invalid theme name.'));
            return ['success' => false, 'error' => 'Invalid theme name.'];
        }
        require_once __DIR__ . '/UpdateStatusController.php';
        $p = static function (int $pct, string $status, string $stage = 'preparing', bool $cancelAllowed = true) use ($progressToken): void {
            if ($progressToken !== '') self::writeProgress($progressToken, $pct, $status, false, null, $stage, $cancelAllowed);
        };
        $fail = static function (string $error, ?string $code = null, array $extra = []) use ($progressToken): array {
            self::writeProgress($progressToken, 0, $error, true, $error, 'failed', false);
            return array_merge(['success' => false, 'error' => $error], $code === null ? [] : ['code' => $code], $extra);
        };
        $locks = [];
        $tmpZip = null;
        $stage = null;
        $themeDir = null;
        $oldIdentity = null;
        $oldManifest = null;
        $rollbackPath = null;
        $swapped = false;
        $zip = null;
        $standaloneUpdateLock = null;
        if ($progressToken === '') {
            $standaloneUpdateLock = update_operation_acquire_lock();
            if (!is_resource($standaloneUpdateLock)) {
                return ['success' => false, 'error' => __('Another update is already running.')];
            }
        }
        try {
            self::loadThemeHelpers();
            $normalizedDecisions = self::normalizeDecisions($decisions);
            $locks = theme_operation_acquire(theme_lifecycle_lock_keys([$folderName]));
            $update = self::actionableUpdate($folderName);
            if ($update === null) return $fail('No update available for "' . $folderName . '". Run "Check for Updates" first.');
            $compatibilityErrors = self::compatibilityErrors($update);
            if ($compatibilityErrors !== []) {
                return $fail('Theme update is incompatible with this Jyavani distribution: ' . implode('; ', $compatibilityErrors),
                    'theme_update_incompatible', ['compatibility_errors' => $compatibilityErrors]);
            }
            $installedBefore = self::readPhysicalManifest($folderName);
            $themeDir = $installedBefore['directory'];
            $oldManifest = $installedBefore['manifest'];
            $oldVersion = (string)($oldManifest['version'] ?? '');
            if ($oldVersion === '' || !hash_equals((string)($update['current_version'] ?? ''), $oldVersion)) {
                return $fail(__('Installed theme version changed. Run "Check for Updates" again.'));
            }
            $store = is_array($oldManifest['store'] ?? null) ? $oldManifest['store'] : [];
            $storeUrl = extension_store_base_url('theme', (string)($store['url'] ?? self::STORE_BASE));
            $storeSlug = (string)($store['slug'] ?? $folderName);
            $authoritative = self::fetchVersionInfo($storeUrl . '/' . $storeSlug . '/version.json');
            $authoritativeChecksum = strtolower((string)($authoritative['checksum'] ?? ''));
            if (!is_array($authoritative) || !is_string($authoritative['version'] ?? null)
                || version_compare($authoritative['version'], (string)($update['new_version'] ?? ''), '!=')
                || preg_match('/\A[a-f0-9]{64}\z/', $authoritativeChecksum) !== 1
                || !hash_equals($authoritativeChecksum, strtolower((string)($update['checksum'] ?? '')))) {
                return $fail(__('Theme update metadata changed. Run "Check for Updates" again.'));
            }
            $authoritativeCompatibilityErrors = self::compatibilityErrors($authoritative);
            if ($authoritativeCompatibilityErrors !== []) {
                return $fail('Theme update is incompatible with this Jyavani distribution: ' . implode('; ', $authoritativeCompatibilityErrors),
                    'theme_update_incompatible', ['compatibility_errors' => $authoritativeCompatibilityErrors]);
            }
            if (is_string($authoritative['download_url'] ?? null) && trim($authoritative['download_url']) !== '') {
                $update['download_url'] = $authoritative['download_url'];
            }
            $preflight = self::runPreflight($pdo, $folderName, $update, $oldManifest, $normalizedDecisions);
            if (!$preflight['allowed']) {
                return $fail(__('Theme update requirements must be resolved before continuing.'), 'theme_update_preflight_required', ['issues' => $preflight['issues']]);
            }
            $oldIdentity = package_tree_identity($themeDir);
            if ($oldIdentity === null) return $fail(__('Installed theme tree contains unsupported entries.'));

            $p(18, __('Downloading update package...'), 'download');
            $tmpZip = self::downloadPackage((string)$update['download_url'], $p, $progressToken);
            if ($progressToken !== '') update_operation_checkpoint($progressToken);
            if ($tmpZip === null) return $fail(__('Failed to download update from store.'));
            if (!is_string($update['checksum'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/i', (string)$update['checksum']) !== 1
                || !hash_equals(strtolower((string)$update['checksum']), (string)hash_file('sha256', $tmpZip))) {
                return $fail(__('Invalid update package.'));
            }
            if ($progressToken !== '') update_operation_checkpoint($progressToken);
            $zip = new ZipArchive();
            if ($zip->open($tmpZip) !== true) return $fail(__('Invalid update package.'));
            $validation = package_archive_validate($zip);
            if ($progressToken !== '') update_operation_checkpoint($progressToken);
            if (!$validation['success']) { $zip->close(); return $fail($validation['error']); }
            $manifestIndex = $zip->locateName('theme.json', ZipArchive::FL_NOCASE);
            if ($manifestIndex === false || (string)($zip->statIndex($manifestIndex)['name'] ?? '') !== 'theme.json') {
                $zip->close();
                return $fail(__('theme.json not found in package.'));
            }
            $manifestRaw = $zip->getFromIndex($manifestIndex);
            $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
            $identityMatches = is_array($manifest) && (!array_key_exists('folder', $manifest)
                || (is_string($manifest['folder']) && hash_equals($folderName, $manifest['folder'])));
            if (!is_array($manifest) || !$identityMatches || !is_string($manifest['version'] ?? null)
                || version_compare($manifest['version'], (string)$update['new_version'], '!=')
                || validate_theme_manifest($manifest) !== []) {
                $zip->close();
                return $fail(__('Invalid theme.json.'));
            }
            $files = [];
            $hasPhp = false;
            foreach ($validation['entries'] as $entry) {
                if ($progressToken !== '' && update_operation_cancellation_requested($progressToken)) {
                    $zip->close();
                    $zip = null;
                    update_operation_checkpoint($progressToken);
                }
                if ($entry['directory']) continue;
                $relative = $entry['path'];
                $relativeKey = strtolower($relative);
                if ($relativeKey === '.store.json' || $relativeKey === '.git' || str_starts_with($relativeKey, '.git/')) {
                    $zip->close();
                    return $fail(__('Invalid update package.'));
                }
                if (strtolower((string)pathinfo($relative, PATHINFO_EXTENSION)) === 'php') $hasPhp = true;
                $files[] = ['source' => $entry['source'], 'relative' => $relative];
            }
            if (!$hasPhp) { $zip->close(); return $fail(__('Invalid update package.')); }
            $stage = package_private_directory(dirname($themeDir), 'theme-stage-' . $folderName);
            if ($stage === null) { $zip->close(); return $fail(__('Failed to create theme staging directory.')); }
            $p(55, __('Installing update files to staging...'), 'extract');
            // Legacy callers may still use package_archive_extract_files($zip, $files, $stage).
            $extracted = package_archive_extract_files($zip, $files, $stage, static function () use ($progressToken): bool {
                return $progressToken === '' || !update_operation_cancellation_requested($progressToken);
            });
            $zip->close();
            $zip = null;
            @unlink($tmpZip);
            $tmpZip = null;
            if ($progressToken !== '') update_operation_checkpoint($progressToken);
            if (!$extracted || !package_chmod_tree($stage)
                || !package_copy_preserved_paths($themeDir, $stage, ['.store.json', '.git'])) {
                return $fail(__('Failed to build the complete theme staging tree.'));
            }
            $stagedRaw = @file_get_contents($stage . '/theme.json');
            $stagedManifest = is_string($stagedRaw) ? json_decode($stagedRaw, true) : null;
            if (!is_array($stagedManifest) || $stagedManifest !== $manifest || package_tree_identity($stage) === null) {
                return $fail(__('Staged theme verification failed.'));
            }
            $technologyParityErrors = extension_technology_parity_errors($authoritative, $stagedManifest, 'theme');
            if ($technologyParityErrors !== []) {
                return $fail('Theme package technology metadata does not match the Store: ' . implode('; ', $technologyParityErrors),
                    'theme_update_technology_mismatch', ['compatibility_errors' => $technologyParityErrors]);
            }
            $requirementParityErrors = theme_requirement_parity_errors($authoritative, $stagedManifest);
            if ($requirementParityErrors !== []) {
                return $fail(__('Theme package requirements do not match the store catalog.'),
                    'theme_update_requirement_mismatch', ['compatibility_errors' => $requirementParityErrors]);
            }
            $p(75, __('Verifying staged theme tree...'), 'validate');
            $newIdentity = package_tree_identity($stage);
            if ($newIdentity === null) return $fail(__('Staged theme identity verification failed.'));
            if ($progressToken !== '') {
                update_operation_enter_critical($progressToken, 80, 'publish', __('Publishing complete theme tree...'));
            } else {
                $p(80, __('Publishing complete theme tree...'), 'publish', false);
            }
            $publication = package_guarded_publish($stage, $themeDir, $oldIdentity, $newIdentity);
            if (!$publication['success']) {
                $recovery = $publication['recovery_paths'][0] ?? null;
                return $fail($publication['restored']
                    ? __('Theme publication failed; exact old tree restored.')
                    : __('Theme publication failed closed. Recovery path: ') . ($recovery ?? __('unavailable')));
            }
            $rollbackPath = $publication['rollback_path'];
            $stage = null;
            $swapped = true;

            $rollback = static function (string $failure, string $code) use (
                $pdo, $folderName, $themeDir, &$rollbackPath, $oldIdentity, $oldManifest, $fail, &$swapped
            ): array {
                $restoration = is_string($rollbackPath)
                    ? package_guarded_rollback($themeDir, $rollbackPath, $oldIdentity)
                    : ['restored' => false, 'recovery_paths' => []];
                $filesRestored = ($restoration['restored'] ?? false) === true;
                if ($filesRestored) {
                    $rollbackPath = null;
                    $swapped = false;
                }
                $metadataRestored = false;
                if ($filesRestored) {
                    try { $metadataRestored = register_theme_in_db($pdo, $folderName, $oldManifest) === true; }
                    catch (Throwable $error) { error_log('[theme-update] Metadata rollback failed: ' . $error->getMessage()); }
                }
                if ($filesRestored && $metadataRestored) {
                    return $fail($failure . ' ' . __('Exact old theme tree and database metadata were restored.'), $code, [
                        'restored' => true, 'metadata_restored' => true,
                    ]);
                }
                $recovery = $restoration['recovery_paths'][0] ?? $rollbackPath;
                return $fail($failure . ' ' . __('Rollback was incomplete; a recovery artifact was preserved when possible.'), $code, [
                    'restored' => $filesRestored, 'metadata_restored' => $metadataRestored, 'recovery' => $recovery,
                ]);
            };

            $installedManifest = self::readPhysicalManifest($folderName)['manifest'];
            if (!hash_equals((string)$update['new_version'], (string)($installedManifest['version'] ?? ''))
                || package_tree_identity($themeDir) === null) {
                return $rollback(__('Updated theme verification failed.'), 'theme_update_verification_failed');
            }
            $auditTransaction = false;
            try {
                if ($actor !== null) {
                    $auditTransaction = $pdo->beginTransaction();
                    if (!$auditTransaction) throw new RuntimeException('Theme transaction failed.');
                    $activeBefore = audit_active_themes($pdo);
                }
                if (register_theme_in_db($pdo, $folderName, $installedManifest) !== true) throw new RuntimeException('Theme registration failed.');
                if ($actor !== null) {
                    $operation = audit_log_operation_id();
                    audit_theme_selection($pdo, $actor, $activeBefore, 'admin.themes.update', $operation);
                    audit_extension_event($pdo, $actor, 'theme', 'updated', $folderName, (string)$update['new_version'],
                        'admin.themes.update', $operation, ['previous_version' => $oldVersion, 'package_source' => 'store']);
                    if (!$pdo->commit()) throw new RuntimeException('Theme commit failed.');
                }
            } catch (Throwable $error) {
                if ($auditTransaction && $pdo->inTransaction()) $pdo->rollBack();
                error_log('[theme-update] ' . $error->getMessage());
                return $rollback(__('Theme registration failed.'), 'theme_update_registration_failed');
            }
            $cleanupWarning = is_string($rollbackPath) && package_guarded_finalize($themeDir, $rollbackPath, $oldIdentity)
                ? ''
                : __('Exact old rollback-tree cleanup requires manual attention.');
            if ($cleanupWarning === '') {
                $rollbackPath = null;
                $swapped = false;
            }
            $metadataWarning = '';
            try {
                self::removeCachedUpdate($folderName, (string)$update['new_version']);
            } catch (Throwable $metadataError) {
                error_log('[theme-update] Unable to finalize update metadata: ' . $metadataError->getMessage());
                $metadataWarning = __('Update metadata cleanup requires another Check for Updates.');
            }
            if (function_exists('do_action_isolated')) {
                foreach (do_action_isolated('theme_update_completed', $folderName, $oldVersion, (string)$update['new_version'], $installedManifest) as $hookError) {
                    error_log('[theme_update_completed] ' . $hookError['message']);
                }
            }
            self::writeProgress($progressToken, 100, __('Done!'), true, null, 'complete', false);
            $result = ['success' => true, 'new_version' => $update['new_version']];
            if ($cleanupWarning !== '' || $metadataWarning !== '') $result['warning'] = trim($cleanupWarning . ' ' . $metadataWarning);
            return $result;
        } catch (UpdateOperationCancelled $error) {
            if ($progressToken !== '') update_operation_mark_cancelled($progressToken, __('Update cancelled.'));
            return ['success' => false, 'cancelled' => true, 'error' => null];
        } catch (Throwable $error) {
            error_log('[theme-update] ' . $error->getMessage());
            if ($swapped && is_string($rollbackPath) && is_string($themeDir) && is_array($oldIdentity) && is_array($oldManifest)) {
                $restoration = package_guarded_rollback($themeDir, $rollbackPath, $oldIdentity);
                $restored = ($restoration['restored'] ?? false) === true;
                if ($restored) {
                    $rollbackPath = null;
                    $swapped = false;
                }
                $metadata = false;
                if ($restored) {
                    try { $metadata = register_theme_in_db($pdo, $folderName, $oldManifest) === true; }
                    catch (Throwable $metadataError) { error_log('[theme-update] Metadata rollback failed: ' . $metadataError->getMessage()); }
                }
                if ($restored && $metadata) {
                    return $fail(__('Theme update failed unexpectedly; exact old tree and metadata were restored.'), 'theme_update_unexpected_failure', ['restored' => true, 'metadata_restored' => true]);
                }
                $recovery = $restoration['recovery_paths'][0] ?? $rollbackPath;
                return $fail(__('Theme update failed and rollback was incomplete.'), 'theme_update_unexpected_failure', ['restored' => $restored, 'metadata_restored' => $metadata, 'recovery' => $recovery]);
            }
            return $fail(__('Theme update failed safely.'));
        } finally {
            if ($zip instanceof ZipArchive) $zip->close();
            if (is_string($tmpZip) && is_file($tmpZip)) @unlink($tmpZip);
            if (!$swapped && is_string($stage) && is_dir($stage)) package_remove_tree($stage);
            if ($locks !== []) theme_operation_release($locks);
            update_operation_release_lock($standaloneUpdateLock);
        }
    }

    private static function validFolder(string $folder): bool
    {
        return strlen($folder) <= 128
            && preg_match('/\A[a-zA-Z0-9_-][a-zA-Z0-9._-]*\z/', $folder) === 1
            && !in_array($folder, ['.', '..'], true);
    }

    private static function loadThemeHelpers(): void
    {
        if (!function_exists('theme_operation_acquire')) {
            require_once dirname(__DIR__, 2) . '/cfg/helpers/theme_helper.php';
        }
    }

    private static function actionableUpdate(string $folder): ?array
    {
        require_once __DIR__ . '/UpdateStatusController.php';
        if (!UpdateStatusController::isUpdateActionable('themes', $folder)) return null;
        $updates = self::getCachedUpdates();
        return isset($updates[$folder]) && is_array($updates[$folder]) ? $updates[$folder] : null;
    }

    private static function readPhysicalManifest(string $folder): array
    {
        $themesRoot = realpath(rtrim(VIEWS_BASE, DIRECTORY_SEPARATOR));
        $themeCandidate = rtrim(VIEWS_BASE, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $folder;
        $directory = realpath($themeCandidate);
        if ($themesRoot === false || $directory === false || is_link($themeCandidate)
            || !str_starts_with($directory, $themesRoot . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Theme directory not found.');
        }

        $path = $directory . DIRECTORY_SEPARATOR . 'theme.json';
        $manifestReal = realpath($path);
        $size = @filesize($path);
        if ($manifestReal === false || is_link($path) || !is_file($path) || !is_int($size) || $size < 2 || $size > 1024 * 1024
            || !str_starts_with($manifestReal, $directory . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Invalid installed theme manifest.');
        }
        $raw = @file_get_contents($manifestReal);
        if (!is_string($raw)) throw new RuntimeException('Unable to read installed theme manifest.');
        try {
            $manifest = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('Invalid installed theme manifest.', 0, $error);
        }
        if (!is_array($manifest) || array_is_list($manifest)
            || !is_string($manifest['version'] ?? null) || trim($manifest['version']) === '') {
            throw new RuntimeException('Invalid installed theme manifest.');
        }
        $manifestFolder = $manifest['folder'] ?? $folder;
        if (!is_string($manifestFolder) || $manifestFolder !== $folder) {
            throw new RuntimeException('Installed theme identity does not match its folder.');
        }
        $manifest['folder'] = $folder;
        return ['directory' => $directory, 'manifest' => $manifest];
    }

    private static function normalizeDecisions(array $decisions): array
    {
        if (count($decisions) > self::MAX_DECISIONS || ($decisions !== [] && array_is_list($decisions))) {
            throw new InvalidArgumentException('Invalid theme update decisions.');
        }
        $normalized = [];
        foreach ($decisions as $issueId => $decision) {
            if (!is_string($issueId) || !self::validIdentifier($issueId) || !is_array($decision)
                || count($decision) !== 2 || !array_key_exists('choice', $decision) || !array_key_exists('state_token', $decision)
                || !is_string($decision['choice']) || !self::validIdentifier($decision['choice'])
                || !is_string($decision['state_token']) || strlen($decision['state_token']) > 64
                || ($decision['state_token'] !== '' && preg_match('/\A[a-f0-9]{64}\z/i', $decision['state_token']) !== 1)) {
                throw new InvalidArgumentException('Invalid theme update decisions.');
            }
            $normalized[$issueId] = [
                'choice' => $decision['choice'],
                'state_token' => strtolower($decision['state_token']),
            ];
        }
        return $normalized;
    }

    private static function runPreflight(PDO $pdo, string $folder, array $update, array $manifest, array $decisions): array
    {
        try {
            $state = ['schema' => 1, 'issues' => [], 'decisions' => $decisions];
            $previousIssues = [];
            $callbacks = $GLOBALS['_hooks']['filters']['theme_update_preflight'] ?? [];
            ksort($callbacks);
            foreach ($callbacks as $listeners) {
                foreach ($listeners as $listener) {
                    $candidate = call_user_func($listener, $state, $folder, $update, $manifest, $pdo);
                    $normalized = self::normalizePreflight($candidate, $decisions);
                    if (count($normalized['issues']) < count($previousIssues)
                        || array_slice($normalized['issues'], 0, count($previousIssues)) !== $previousIssues) {
                        throw new RuntimeException('Theme update preflight issues are not monotonic.');
                    }
                    $previousIssues = $normalized['issues'];
                    $state = ['schema' => 1, 'issues' => $previousIssues, 'decisions' => $decisions];
                }
            }
            return self::normalizePreflight($state, $decisions);
        } catch (Throwable $error) {
            error_log('[theme_update_preflight] ' . $error->getMessage());
            return ['allowed' => false, 'issues' => [self::invalidPreflightIssue()]];
        }
    }

    private static function normalizePreflight(mixed $filtered, array $decisions): array
    {
        if (!is_array($filtered) || ($filtered['schema'] ?? null) !== 1
            || !is_array($filtered['issues'] ?? null) || !array_is_list($filtered['issues'])
            || count($filtered['issues']) > self::MAX_ISSUES
            || !array_key_exists('decisions', $filtered)
            || self::normalizeDecisions(is_array($filtered['decisions']) ? $filtered['decisions'] : throw new RuntimeException('Malformed preflight decisions.')) !== $decisions) {
            throw new RuntimeException('Malformed theme update preflight output.');
        }

        $issues = [];
        $seen = [];
        foreach ($filtered['issues'] as $issue) {
            if (!is_array($issue) || !is_string($issue['id'] ?? null) || !self::validIdentifier($issue['id'])
                || isset($seen[$issue['id']]) || !is_string($issue['label'] ?? null)
                || !self::boundedString($issue['label'], 200, false)
                || !is_string($issue['message'] ?? null) || !self::boundedString($issue['message'], 2000, true)
                || !is_bool($issue['blocking'] ?? null) || !is_bool($issue['resolved'] ?? null)) {
                throw new RuntimeException('Malformed theme update preflight issue.');
            }
            $seen[$issue['id']] = true;
            $choices = self::normalizeChoices($issue['choices'] ?? []);
            $normalized = [
                'id' => $issue['id'],
                'label' => $issue['label'],
                'message' => $issue['message'],
                'blocking' => $issue['blocking'],
                'resolved' => $issue['resolved'],
                'choices' => $choices,
                'links' => self::normalizeLinks($issue['links'] ?? []),
                'details' => self::normalizeScalarMap($issue['details'] ?? [], 64, 4000),
            ];
            if (array_key_exists('state_token', $issue)) {
                if (!is_string($issue['state_token']) || preg_match('/\A[a-f0-9]{64}\z/i', $issue['state_token']) !== 1) {
                    throw new RuntimeException('Malformed theme update issue state token.');
                }
                $normalized['state_token'] = strtolower($issue['state_token']);
            }
            foreach ($choices as $choice) {
                if ($choice['destructive'] && !isset($normalized['state_token'])) {
                    throw new RuntimeException('Destructive theme update choices require a state token.');
                }
            }
            $issues[] = $normalized;
        }

        $allowed = true;
        foreach ($issues as $issue) {
            if ($issue['blocking'] && !$issue['resolved']) {
                $allowed = false;
                break;
            }
        }
        return ['allowed' => $allowed, 'issues' => $issues];
    }

    private static function normalizeChoices(mixed $choices): array
    {
        if (!is_array($choices) || !array_is_list($choices) || count($choices) > 20) {
            throw new RuntimeException('Malformed theme update choices.');
        }
        $result = [];
        $seen = [];
        foreach ($choices as $choice) {
            if (!is_array($choice) || !is_string($choice['id'] ?? null) || !self::validIdentifier($choice['id'])
                || isset($seen[$choice['id']]) || !is_string($choice['label'] ?? null)
                || !self::boundedString($choice['label'], 200, false) || !is_bool($choice['destructive'] ?? null)) {
                throw new RuntimeException('Malformed theme update choice.');
            }
            $seen[$choice['id']] = true;
            $result[] = ['id' => $choice['id'], 'label' => $choice['label'], 'destructive' => $choice['destructive']];
        }
        return $result;
    }

    private static function normalizeLinks(mixed $links): array
    {
        if (!is_array($links) || !array_is_list($links) || count($links) > 20) {
            throw new RuntimeException('Malformed theme update links.');
        }
        $result = [];
        foreach ($links as $link) {
            $url = $link['url'] ?? null;
            $method = $link['method'] ?? null;
            if (!is_array($link) || !is_string($link['label'] ?? null) || !self::boundedString($link['label'], 200, false)
                || !is_string($method) || !in_array($method, ['GET', 'POST'], true)
                || !is_string($url) || !self::safeRelativeUrl($url)) {
                throw new RuntimeException('Malformed theme update link.');
            }
            $result[] = [
                'label' => $link['label'],
                'method' => $method,
                'url' => $url,
                'params' => self::normalizeScalarMap($link['params'] ?? [], 32, 1000),
            ];
        }
        return $result;
    }

    private static function normalizeScalarMap(mixed $values, int $limit, int $stringLimit): array
    {
        if (!is_array($values) || count($values) > $limit || ($values !== [] && array_is_list($values))) {
            throw new RuntimeException('Malformed bounded scalar map.');
        }
        $result = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || !self::validIdentifier($key)
                || (!is_null($value) && !is_bool($value) && !is_int($value) && !is_float($value) && !is_string($value))
                || (is_float($value) && !is_finite($value))
                || (is_string($value) && strlen($value) > $stringLimit)) {
                throw new RuntimeException('Malformed bounded scalar map.');
            }
            $result[$key] = $value;
        }
        return $result;
    }

    private static function validIdentifier(string $value): bool
    {
        return strlen($value) <= 64 && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]*\z/', $value) === 1;
    }

    private static function boundedString(string $value, int $limit, bool $allowEmpty): bool
    {
        return strlen($value) <= $limit && ($allowEmpty || trim($value) !== '') && !str_contains($value, "\0");
    }

    private static function safeRelativeUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 1000 || $url[0] !== '/' || str_starts_with($url, '//')
            || str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) return false;
        $parts = parse_url($url);
        return is_array($parts) && !isset($parts['scheme'], $parts['host'], $parts['user'], $parts['pass']);
    }

    private static function invalidPreflightIssue(): array
    {
        return [
            'id' => 'core_preflight_invalid',
            'label' => function_exists('__') ? __('Update Failed') : 'Update Failed',
            'message' => function_exists('__') ? __('The update requirements could not be validated safely.') : 'The update requirements could not be validated safely.',
            'blocking' => true,
            'resolved' => false,
            'choices' => [],
            'links' => [],
            'details' => [],
        ];
    }

    private static function safePreflightError(string $error): array
    {
        if (function_exists('__')) $error = __($error);
        return ['success' => false, 'allowed' => false, 'issues' => [], 'error' => $error];
    }

    private static function safeThemeTarget(string $root, string $relative): ?string
    {
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\')
            || str_starts_with($relative, '/') || preg_match('/^[A-Za-z]:/', $relative) === 1) return null;
        $parts = explode('/', $relative);
        if (in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)) return null;
        $base = realpath($root);
        if ($base === false) return null;
        $parentPath = dirname($base . '/' . $relative);
        while (!file_exists($parentPath) && dirname($parentPath) !== $parentPath) $parentPath = dirname($parentPath);
        $parent = realpath($parentPath);
        if ($parent === false || ($parent !== $base && !str_starts_with($parent, $base . DIRECTORY_SEPARATOR))) return null;
        return $base . '/' . $relative;
    }

    private static function zipEntryTypeIsSafe(ZipArchive $zip, int $index, bool $directory): bool
    {
        $opsys = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes)) return true;
        $type = ($attributes >> 16) & 0170000;
        return $type === 0 || $type === 0100000 || ($directory && $type === 0040000);
    }

    public static function readProgress(string $token): ?array
    {
        return update_operation_read($token);
    }

    public static function clearProgress(string $token): void
    {
        update_operation_clear($token);
    }

    private static function transientFile(): string
    {
        $backend = defined('BACKEND_PATH') ? BACKEND_PATH : __DIR__ . '/../../cfg';
        return $backend . '/var/theme-update-transient.json';
    }

    private static function readTransient(): array
    {
        $file = self::transientFile();
        if (!is_file($file)) return ['last_check' => 0, 'generation' => '', 'updates' => [], 'installed_versions' => []];
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : ['last_check' => 0, 'generation' => '', 'updates' => [], 'installed_versions' => []];
    }

    private static function writeTransient(array $data): void
    {
        self::mutateTransient(static fn(array $current): array => $data);
    }

    private static function mutateTransient(callable $mutation): array
    {
        $file = self::transientFile();
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create the theme update transient directory.');
        }
        $lockPath = $file . '.lock';
        if (is_link($lockPath)) throw new RuntimeException('Invalid theme update transient lock.');
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false && is_file($lockPath) && !is_link($lockPath)) {
            // The lock carries no data, so a readable cross-worker lock is sufficient.
            $lock = @fopen($lockPath, 'rb');
        }
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) fclose($lock);
            throw new RuntimeException('Unable to acquire the theme update transient lock.');
        }
        runtime_set_mode($lockPath, runtime_private_mode(0660));
        try {
            $current = self::readTransient();
            $next = $mutation($current);
            if (!is_array($next)) throw new RuntimeException('Invalid theme update transient mutation.');
            $next['generation'] = bin2hex(random_bytes(16));
            $temporary = $dir . '/.theme-update-transient-' . bin2hex(random_bytes(12)) . '.tmp';
            $json = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
            $mode = runtime_private_mode(0640);
            $mask = umask(0666 & ~$mode);
            try { $handle = @fopen($temporary, 'x+b'); } finally { umask($mask); }
            if ($handle === false) throw new RuntimeException('Unable to create the theme update transient replacement.');
            if (!runtime_set_mode($temporary, $mode)) {
                fclose($handle);
                @unlink($temporary);
                throw new RuntimeException('Unable to protect the theme update transient.');
            }
            $written = fwrite($handle, $json);
            $flushed = $written === strlen($json) && fflush($handle);
            $synced = $flushed && (!function_exists('fsync') || fsync($handle));
            fclose($handle);
            if (!$synced || !rename($temporary, $file)) {
                if (is_file($temporary)) @unlink($temporary);
                throw new RuntimeException('Unable to persist the theme update transient.');
            }
            return $next;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function removeCachedUpdate(string $folder, string $installedVersion): void
    {
        self::mutateTransient(static function (array $transient) use ($folder, $installedVersion): array {
            $recorded = is_string($transient['installed_versions'][$folder] ?? null)
                ? $transient['installed_versions'][$folder]
                : '';
            if ($recorded === '' || version_compare($installedVersion, $recorded, '>')) {
                $transient['installed_versions'][$folder] = $installedVersion;
            }
            $update = $transient['updates'][$folder] ?? null;
            if (is_array($update) && version_compare((string)($update['new_version'] ?? ''), $installedVersion, '>')) {
                $transient['updates'][$folder]['current_version'] = $installedVersion;
            } else {
                unset($transient['updates'][$folder]);
            }
            return $transient;
        });
    }

    private static function progressFile(string $token): string
    {
        $backend = defined('BACKEND_PATH') ? BACKEND_PATH : __DIR__ . '/../../cfg';
        return $backend . '/var/update-progress-' . $token . '.json';
    }

    private static function writeProgress(string $token, int $percentage, string $status, bool $done = false, ?string $error = null, string $stage = 'working', bool $cancelAllowed = true): void
    {
        if ($token === '') return;
        if ($done) {
            if ($error !== null) update_operation_fail($token, $status, $error);
            else update_operation_complete($token, $status);
            return;
        }
        update_operation_progress($token, $percentage, $stage, $status, $cancelAllowed);
    }

    private static function downloadPackage(string $url, callable $progress, string $progressToken = ''): ?string
    {
        $progress(18, __('Downloading update package...'), 'download');
        return package_download($url, 'theme-update-', 'JyavaniCMS-ThemeUpdate', static function (int $downloaded, int $total) use ($progress, $progressToken): bool {
            if ($total > 0) $progress(18 + (int)floor(17 * min(1, $downloaded / $total)), __('Downloading update package...'), 'download');
            return $progressToken === '' || !update_operation_cancellation_requested($progressToken);
        });
    }

    private static function fetchVersionInfo(string $url, ?float $deadline = null): ?array
    {
        return update_metadata_fetch_json($url, 'JyavaniCMS-ThemeUpdate', $deadline);
    }

    private static function lockDeadline(?float $deadline): ?float
    {
        return $deadline === null ? null : min($deadline, microtime(true) + 0.5);
    }

    private static function discoveryLocks(array $keys, ?float $deadline): array
    {
        if (function_exists('theme_lifecycle_reader_is_active') && theme_lifecycle_reader_is_active()) return [];
        return theme_operation_acquire($keys, LOCK_SH, self::lockDeadline($deadline));
    }

    private static function itemDeadline(?float $deadline, int $remainingItems): ?float
    {
        if ($deadline === null || $remainingItems < 1) return $deadline;
        $now = microtime(true);
        return min($deadline, $now + max(0.0, $deadline - $now) / $remainingItems);
    }

    public static function scanInstalledThemes(PDO $pdo): array
    {
        $themes = [];
        $registered = get_registered_themes($pdo);
        foreach ($registered as $t) {
            $folder = $t['folder_name'] ?? '';
            if ($folder === '') continue;

            $manifest = [];
            try {
                $manifest = read_theme_manifest(path_candidate(VIEWS_BASE, $folder, ''));
            } catch (Throwable $e) {
                $manifest = [];
            }

            $themes[$folder] = $manifest;
        }
        return $themes;
    }
}
