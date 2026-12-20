<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/cfg/helpers/package_archive.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/migration_helper.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/update_metadata_http.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/extension_compatibility.php';
require_once dirname(__DIR__, 2) . '/cfg/helpers/extension_release_manifest.php';

class PluginStoreController
{
    private const UPDATE_TTL = 3600;
    private const STORE_URL = 'https://jyavani.org/plugin-store';
    private const MAX_TECHNOLOGY_BYTES = 1024;

    private static function technologyMetadata(array $metadata): array|false
    {
        if (!array_key_exists('technology', $metadata)) return [];
        if ($metadata['technology'] === null) return false;
        $encoded = json_encode($metadata['technology'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_TECHNOLOGY_BYTES) return false;

        $technology = extension_technology_profile($metadata, 'plugin');
        if (($technology['aware'] ?? false) !== true || !is_array($technology['profile'] ?? null)) return false;
        $compatibilityErrors = [
            'Extension targets another Jyavani distribution',
            'Extension targets another implementation API',
            'Plugin API requirement is not satisfied',
        ];
        foreach ($technology['errors'] ?? [] as $error) {
            if (!in_array($error, $compatibilityErrors, true)) return false;
        }
        return $technology['profile'];
    }

    private static function compatibilityManifest(array $metadata): array
    {
        $manifest = ['requires' => is_array($metadata['requires'] ?? null) ? $metadata['requires'] : []];
        if (array_key_exists('technology', $metadata)) $manifest['technology'] = $metadata['technology'];
        return $manifest;
    }

    public static function fetchCatalogPage(string $query = '', string $cursor = '', int $limit = 24): ?array
    {
        $query = trim($query);
        if (preg_match('//u', $query) !== 1 || strlen($query) > 400 || mb_strlen($query) > 100
            || strlen($cursor) > 2048 || $limit < 1 || $limit > 48) return null;
        $url = self::STORE_URL . '/?api_version=2&limit=' . $limit;
        if ($query !== '') $url .= '&q=' . rawurlencode($query);
        if ($cursor !== '') $url .= '&cursor=' . rawurlencode($cursor);
        $data = update_metadata_fetch_json($url, 'JyavaniCMS-PluginCatalog');
        if (!is_array($data) || ($data['schema_version'] ?? null) !== 2
            || !is_array($data['plugins'] ?? null) || count($data['plugins']) > $limit
            || !is_array($data['pagination'] ?? null)) return null;

        $plugins = [];
        $seen = [];
        foreach ($data['plugins'] as $plugin) {
            if (!is_array($plugin)) return null;
            $name = (string)($plugin['name'] ?? '');
            $title = trim((string)($plugin['title'] ?? ''));
            $version = trim((string)($plugin['version'] ?? ''));
            if (preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $name) !== 1 || isset($seen[$name])
                || $title === '' || strlen($title) > 1020 || $version === '' || strlen($version) > 50) return null;
            $seen[$name] = true;
            $icon = extension_store_artwork_url('plugin', $name, (string)($plugin['icon'] ?? ''));
            $pluginUri = extension_store_plugin_link(self::validatedPublicUrl((string)($plugin['plugin_uri'] ?? '')));
            $technology = self::technologyMetadata($plugin);
            if ($technology === false) return null;
            $parsed = [
                'name' => $name,
                'title' => $title,
                'version' => $version,
                'php_required' => mb_substr(trim((string)($plugin['php_required'] ?? '')), 0, 20),
                'description' => mb_substr(trim((string)($plugin['description'] ?? '')), 0, 500),
                'author' => mb_substr(trim((string)($plugin['author'] ?? '')), 0, 255),
                'icon' => $icon,
                'plugin_uri' => $pluginUri,
            ];
            if ($technology !== []) $parsed['technology'] = $technology;
            $plugins[] = $parsed;
        }
        $pagination = $data['pagination'];
        $hasMore = ($pagination['has_more'] ?? false) === true;
        $nextCursor = $pagination['next_cursor'] ?? null;
        if (($nextCursor !== null && (!is_string($nextCursor) || preg_match('/\A[A-Za-z0-9_-]{1,2048}\z/', $nextCursor) !== 1))
            || ($hasMore && (!is_string($nextCursor) || $nextCursor === $cursor))) return null;
        return [
            'store_name' => mb_substr(trim((string)($data['store_name'] ?? 'Jyavani Plugin Store')), 0, 100),
            'plugins' => $plugins,
            'pagination' => ['has_more' => $hasMore, 'next_cursor' => $hasMore ? $nextCursor : null],
        ];
    }

    public static function fetchOfficialPlugin(string $name): ?array
    {
        if (preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', $name) !== 1) return null;
        $data = update_metadata_fetch_json(self::STORE_URL . '/' . rawurlencode($name) . '/version.json', 'JyavaniCMS-PluginInstall');
        if (!is_array($data) || !hash_equals($name, (string)($data['name'] ?? ''))
            || !is_string($data['version'] ?? null) || trim($data['version']) === ''
            || preg_match('/\A[a-f0-9]{64}\z/', (string)($data['checksum'] ?? '')) !== 1
            || !is_array($data['requires'] ?? null)) return null;
        $technology = self::technologyMetadata($data);
        if ($technology === false) return null;
        $download = self::validatedStoreUrl((string)($data['download_url'] ?? ''), '/plugin-store/download/' . rawurlencode($name) . '/');
        if ($download === '') return null;
        $data['download_url'] = $download;
        $data['description'] = '';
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

    public static function reconcileInstalledState(string $name): bool
    {
        if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $name) !== 1) return false;
        $physical = self::physicalPluginState($name);
        self::mutateTransient(static function (array $transient) use ($name, $physical): array {
            $transient['reconciliations'][$name] = bin2hex(random_bytes(16));
            if ($physical === null) {
                unset($transient['installed_versions'][$name]);
            } else {
                $transient['installed_versions'][$name] = $physical['version'];
            }
            unset($transient['updates'][$name]);
            return $transient;
        });
        return true;
    }

    public static function checkUpdates(PDO $pdo): array
    {
        return self::checkUpdatesDetailed($pdo)['updates'];
    }

    public static function checkUpdatesDetailed(PDO $pdo, ?float $deadline = null): array
    {
        $scanLocks = [];
        try {
            if (!function_exists('theme_operation_acquire')) require_once dirname(__DIR__, 2) . '/cfg/helpers/theme_helper.php';
            $scanLocks = self::discoveryLocks(theme_lifecycle_lock_keys(), $deadline);
            $transient = self::readTransient();
            $baselineGeneration = (string)($transient['generation'] ?? '');
            $baselineUpdates = is_array($transient['updates'] ?? null) ? $transient['updates'] : [];
            $baselineInstalledVersions = is_array($transient['installed_versions'] ?? null) ? $transient['installed_versions'] : [];
            $baselineReconciliations = is_array($transient['reconciliations'] ?? null) ? $transient['reconciliations'] : [];
            $plugins = function_exists('plugins_all') ? plugins_all() : [];
            $baselinePhysical = [];
            foreach (array_keys($plugins) as $name) $baselinePhysical[$name] = self::physicalPluginState((string)$name);
        } finally {
            if ($scanLocks !== []) theme_operation_release($scanLocks);
        }
        $updates = $baselineUpdates;
        $eligible = [];
        $observed = [];
        $fetched = 0;
        $failed = [];
        $now = time();
        $remainingEligible = 0;
        foreach ($plugins as $manifest) {
            if (($manifest['store'] ?? null)
                || extension_release_manifest_official_plugin_uri((string)($manifest['plugin_uri'] ?? ''))) {
                $remainingEligible++;
            }
        }

        foreach ($plugins as $name => $manifest) {
            $store = $manifest['store'] ?? null;
            // Store packages published before manifest metadata existed can still
            // discover their first update from the official Jyavani store.
            if (!$store && extension_release_manifest_official_plugin_uri((string)($manifest['plugin_uri'] ?? ''))) {
                $store = ['url' => self::STORE_URL];
            }
            if (!$store) continue;
            $eligible[$name] = true;
            $storeUrl = extension_store_base_url('plugin', $store['url'] ?? self::STORE_URL);
            $currentVersion = $manifest['version'] ?? '0.0.0';

            $itemDeadline = self::itemDeadline($deadline, $remainingEligible);
            $remainingEligible--;
            $latest = self::fetchVersionInfo($storeUrl . '/' . $name . '/version.json', $itemDeadline);
            if ($latest === null || !is_string($latest['version'] ?? null) || trim($latest['version']) === '') {
                $failed[] = $name;
                $observed[$name] = false;
                if (isset($updates[$name]) && is_array($updates[$name])) $updates[$name]['actionable'] = false;
                continue;
            }
            $fetched++;
            if (version_compare($latest['version'] ?? '0.0.0', $currentVersion, '>')) {
                $latestRequirements = is_array($latest['requires'] ?? null) ? $latest['requires'] : [];
                if (is_string($latest['jyavani_required'] ?? null) && $latest['jyavani_required'] !== '') {
                    $latestRequirements['jyavani'] = $latest['jyavani_required'];
                }
                if (is_string($latest['php_required'] ?? null) && $latest['php_required'] !== '') {
                    $latestRequirements['php'] = $latest['php_required'];
                }
                $requirementManifest = self::compatibilityManifest($latest);
                $requirementManifest['requires'] = $latestRequirements;
                $strictPluginDependencies = function_exists('plugin_is_active') ? plugin_is_active($name) : true;
                if ($strictPluginDependencies && function_exists('plugin_requirement_errors')) {
                    $compatibilityErrors = plugin_requirement_errors($requirementManifest);
                } elseif (function_exists('plugin_requirement_errors_without_plugin_state')) {
                    $compatibilityErrors = plugin_requirement_errors_without_plugin_state($requirementManifest);
                } else {
                    $compatibilityErrors = [];
                }
                if (function_exists('plugin_replacement_dependency_errors')) {
                    $compatibilityErrors = array_merge(
                        $compatibilityErrors,
                        plugin_replacement_dependency_errors($name, (string)($latest['version'] ?? ''))
                    );
                }
                $candidate = [
                    'current_version' => $currentVersion,
                    'current_identity' => (string)($baselinePhysical[$name]['identity'] ?? ''),
                    'current_reconciliation' => (string)($baselineReconciliations[$name] ?? ''),
                    'new_version' => $latest['version'],
                    'download_url' => $latest['download_url'] ?? ($storeUrl . '/download/' . $name . '/'),
                    'changelog' => $latest['changelog'] ?? '',
                    'zip_size' => $latest['zip_size'] ?? 0,
                    'php_required' => $latest['php_required'] ?? '',
                    'jyavani_required' => $latestRequirements['jyavani'] ?? '',
                    'requires' => $latestRequirements,
                    'compatible' => $compatibilityErrors === [],
                    'compatibility_errors' => $compatibilityErrors,
                    'checksum' => $latest['checksum'] ?? '',
                    'store_url' => $storeUrl,
                    'checked_at' => $now,
                    'actionable' => true,
                ];
                if (array_key_exists('technology', $latest)) $candidate['technology'] = $latest['technology'];
                $observed[$name] = $updates[$name] = $candidate;
            } else {
                $observed[$name] = null;
                unset($updates[$name]);
            }
        }

        $updates = array_intersect_key($updates, $eligible);
        $state = $failed === [] ? 'ok' : ($fetched > 0 ? 'partial' : 'error');
        if ($eligible === []) $state = 'ok';
        $commitLocks = self::discoveryLocks(theme_lifecycle_lock_keys(), $deadline);
        try {
            $currentPhysical = [];
            foreach (array_keys($plugins) as $name) $currentPhysical[$name] = self::physicalPluginState((string)$name);
            $committed = self::mutateTransient(static function (array $current) use (
                $baselineGeneration, $baselineUpdates, $baselineInstalledVersions, $baselineReconciliations,
                $baselinePhysical, $currentPhysical, $eligible, $observed, $state, $failed, $now
            ): array {
            $currentUpdates = is_array($current['updates'] ?? null) ? $current['updates'] : [];
            $installedVersions = is_array($current['installed_versions'] ?? null) ? $current['installed_versions'] : [];
            $reconciliations = is_array($current['reconciliations'] ?? null) ? $current['reconciliations'] : [];
            $generationChanged = (string)($current['generation'] ?? '') !== $baselineGeneration;
            foreach ($eligible as $name => $_) {
                if (!array_key_exists($name, $observed)) continue;
                $result = $observed[$name];
                $baseline = $baselineUpdates[$name] ?? null;
                $present = $currentUpdates[$name] ?? null;
                if (($currentPhysical[$name]['identity'] ?? null) !== ($baselinePhysical[$name]['identity'] ?? null)
                    || (string)($reconciliations[$name] ?? '') !== (string)($baselineReconciliations[$name] ?? '')) {
                    if (!$generationChanged || $present === $baseline) unset($currentUpdates[$name]);
                    continue;
                }
                if ($result === false) {
                    if (!$generationChanged || $present === $baseline) {
                        if (is_array($present)) $currentUpdates[$name]['actionable'] = false;
                    }
                    continue;
                }
                if ($result === null) {
                    if (!$generationChanged || $present === $baseline) unset($currentUpdates[$name]);
                    continue;
                }
                $candidate = $result;
                $installedVersion = is_string($installedVersions[$name] ?? null) ? $installedVersions[$name] : '';
                $installedDuringCheck = $generationChanged
                    && $installedVersion !== (is_string($baselineInstalledVersions[$name] ?? null) ? $baselineInstalledVersions[$name] : '');
                if ($installedDuringCheck && $installedVersion !== '') {
                    if (version_compare((string)$candidate['new_version'], $installedVersion, '>')) {
                        $candidate['current_version'] = $installedVersion;
                    } else {
                        if (!is_array($present)
                            || !version_compare((string)($present['new_version'] ?? ''), $installedVersion, '>')) {
                            unset($currentUpdates[$name]);
                        }
                        continue;
                    }
                }
                if (is_array($present)) {
                    $comparison = version_compare((string)($present['new_version'] ?? ''), (string)$candidate['new_version']);
                    if ($comparison > 0 || ($comparison === 0 && $generationChanged && $present !== $baseline)) continue;
                }
                $currentUpdates[$name] = $candidate;
            }
            $current['last_attempt'] = $now;
            if ($state !== 'error') $current['last_check'] = $now;
            $current['state'] = $state;
            $current['errors'] = $failed;
            $current['updates'] = $generationChanged ? $currentUpdates : array_intersect_key($currentUpdates, $eligible);
            return $current;
            });
        } finally {
            theme_operation_release($commitLocks);
        }

        return ['state' => $state, 'updates' => $committed['updates'] ?? [], 'errors' => $failed];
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

    public static function refreshCompatibility(array $updates): array
    {
        foreach ($updates as $name => &$update) {
            if (!is_array($update)) continue;
            $technology = self::technologyMetadata($update);
            if ($technology === false) $update['technology'] = null;
            elseif ($technology !== []) $update['technology'] = $technology;
            $requirements = self::compatibilityManifest($update);
            $strict = function_exists('plugin_is_active') ? plugin_is_active((string)$name) : true;
            if ($strict && function_exists('plugin_requirement_errors')) {
                $errors = plugin_requirement_errors($requirements);
            } elseif (function_exists('plugin_requirement_errors_without_plugin_state')) {
                $errors = plugin_requirement_errors_without_plugin_state($requirements);
            } else {
                continue;
            }
            if (function_exists('plugin_replacement_dependency_errors')) {
                $errors = array_merge($errors, plugin_replacement_dependency_errors((string)$name, (string)($update['new_version'] ?? '')));
            }
            $update['compatible'] = $errors === [];
            $update['compatibility_errors'] = $errors;
        }
        unset($update);
        return $updates;
    }

    public static function applyUpdate(PDO $pdo, string $name, string $progressToken = '', ?int $actor = null): array
    {
        if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $name) !== 1) {
            return ['success' => false, 'error' => 'Invalid plugin name.'];
        }
        $standaloneUpdateLock = null;
        if ($progressToken === '') {
            $standaloneUpdateLock = update_operation_acquire_lock();
            if (!is_resource($standaloneUpdateLock)) {
                return ['success' => false, 'error' => __('Another update is already running.')];
            }
        }
        try {
            $operationLocks = function_exists('plugin_lifecycle_locks') ? plugin_lifecycle_locks($name) : null;
        } catch (Throwable $error) {
            update_operation_release_lock($standaloneUpdateLock);
            throw $error;
        }
        if ($operationLocks === null) {
            update_operation_release_lock($standaloneUpdateLock);
            return ['success' => false, 'error' => 'Unable to lock plugin lifecycle operation.'];
        }
        try {
            return self::applyUpdateAlreadyLocked($pdo, $name, $progressToken, $actor);
        } catch (UpdateOperationCancelled $error) {
            if ($progressToken !== '') update_operation_mark_cancelled($progressToken, __('Update cancelled.'));
            return ['success' => false, 'cancelled' => true, 'error' => null];
        } finally {
            if (function_exists('theme_operation_release')) theme_operation_release($operationLocks);
            update_operation_release_lock($standaloneUpdateLock);
        }
    }

    private static function applyUpdateAlreadyLocked(PDO $pdo, string $name, string $progressToken, ?int $actor): array
    {
        require_once __DIR__ . '/UpdateStatusController.php';
        if (!UpdateStatusController::isUpdateActionable('plugins', $name)) {
            $error = 'No update available for "' . $name . '". Run "Check for Updates" first.';
            if ($progressToken !== '') self::writeProgress($progressToken, 0, __('No updates available.'), true, $error);
            return ['success' => false, 'error' => $error];
        }
        $updates = self::getCachedUpdates();
        if (!isset($updates[$name])) {
            if ($progressToken !== '') {
                self::writeProgress($progressToken, 0, __('No updates available.'), true, __('No updates available. Run "Check for Updates" first.'));
            }
            return ['success' => false, 'error' => 'No update available for "' . $name . '". Run "Check for Updates" first.'];
        }

        $update = $updates[$name];
        $physical = self::physicalPluginState($name);
        $reconciliation = (string)(self::readTransient()['reconciliations'][$name] ?? '');
        if ($physical === null
            || !hash_equals((string)($update['current_version'] ?? ''), $physical['version'])
            || !hash_equals((string)($update['current_identity'] ?? ''), $physical['identity'])
            || !hash_equals((string)($update['current_reconciliation'] ?? ''), $reconciliation)) {
            $error = 'Installed plugin identity changed. Run "Check for Updates" again.';
            if ($progressToken !== '') self::writeProgress($progressToken, 0, $error, true, $error);
            return ['success' => false, 'error' => $error];
        }
        $storeUrl = extension_store_base_url('plugin', (string)($update['store_url'] ?? self::STORE_URL));
        $authoritative = self::fetchVersionInfo($storeUrl . '/' . rawurlencode($name) . '/version.json');
        $authoritativeChecksum = strtolower((string)($authoritative['checksum'] ?? ''));
        $metadataErrors = is_array($authoritative) && function_exists('plugin_package_requirement_errors')
            ? plugin_package_requirement_errors($update, $authoritative)
            : ['Authoritative plugin metadata is unavailable'];
        if (!is_array($authoritative) || !is_string($authoritative['version'] ?? null)
            || version_compare($authoritative['version'], (string)($update['new_version'] ?? ''), '!=')
            || preg_match('/\A[a-f0-9]{64}\z/', $authoritativeChecksum) !== 1
            || !hash_equals($authoritativeChecksum, strtolower((string)($update['checksum'] ?? '')))
            || $metadataErrors !== []) {
            $error = 'Plugin update metadata changed. Run "Check for Updates" again.';
            if ($progressToken !== '') self::writeProgress($progressToken, 0, $error, true, $error);
            return ['success' => false, 'error' => $error];
        }
        foreach (['download_url', 'php_required', 'jyavani_required', 'requires', 'technology'] as $key) {
            if (array_key_exists($key, $authoritative)) $update[$key] = $authoritative[$key];
            else unset($update[$key]);
        }
        $strictPluginDependencies = function_exists('plugin_is_active') ? plugin_is_active($name) : true;
        $requirementManifest = self::compatibilityManifest($update);
        $currentCompatibilityErrors = $strictPluginDependencies && function_exists('plugin_requirement_errors')
            ? plugin_requirement_errors($requirementManifest)
            : (function_exists('plugin_requirement_errors_without_plugin_state')
                ? plugin_requirement_errors_without_plugin_state($requirementManifest)
                : []);
        if (function_exists('plugin_replacement_dependency_errors')) {
            $currentCompatibilityErrors = array_merge(
                $currentCompatibilityErrors,
                plugin_replacement_dependency_errors($name, (string)($update['new_version'] ?? ''))
            );
        }
        if ($currentCompatibilityErrors !== []) {
            $error = 'Plugin update requirements are not met: ' . implode('; ', $currentCompatibilityErrors) . '.';
            if ($progressToken !== '') self::writeProgress($progressToken, 0, $error, true, $error);
            return ['success' => false, 'error' => $error];
        }
        $pluginDir = (defined('PLUGIN_PATH') ? PLUGIN_PATH : __DIR__ . '/../../plugins') . '/' . $name;
        $pluginRoot = realpath(defined('PLUGIN_PATH') ? PLUGIN_PATH : __DIR__ . '/../../plugins');
        $pluginReal = realpath($pluginDir);
        if ($pluginRoot === false || $pluginReal === false || is_link($pluginDir)
            || !str_starts_with($pluginReal, $pluginRoot . DIRECTORY_SEPARATOR)) {
            if ($progressToken !== '') {
                self::writeProgress($progressToken, 0, __('Plugin directory not found.'), true, __('Plugin directory not found.'));
            }
            return ['success' => false, 'error' => 'Plugin directory not found.'];
        }
        $oldManifest = $physical['manifest'];
        $oldStaticValue = $oldManifest['static']['copy'] ?? [];
        if (!is_array($oldStaticValue)) {
            return ['success' => false, 'error' => 'Installed plugin static.copy is invalid; update cannot safely track old destinations.'];
        }
        $oldStaticCopy = $oldStaticValue;

        $p = function ($pct, $status, string $stage = 'preparing', bool $cancelAllowed = true) use ($progressToken) {
            if ($progressToken !== '') self::writeProgress($progressToken, $pct, $status, false, null, $stage, $cancelAllowed);
        };

        $p(3, __('Starting update...'), 'preparing');

        // Legacy installers may have left npm links behind. Snapshot links without
        // following them so the old directory can still be renamed and rolled back.
        $oldIdentity = package_tree_identity($pluginDir, true);
        if ($oldIdentity === null) return ['success' => false, 'error' => 'Installed plugin tree contains unsupported entries.'];
        if ($progressToken !== '') update_operation_checkpoint($progressToken);

        $tmpZip = self::resolvePackageSource($name, $update, $p, $progressToken);
        if ($progressToken !== '' && update_operation_cancellation_requested($progressToken)) {
            if (is_string($tmpZip) && is_file($tmpZip)) @unlink($tmpZip);
            update_operation_checkpoint($progressToken);
        }
        if ($tmpZip === null) {
            self::writeProgress($progressToken, 0, __('Failed to download update.'), true, __('Failed to download update from store.'));
            return ['success' => false, 'error' => __('Failed to download update from store.')];
        }
        if (empty($update['checksum']) || !hash_equals(strtolower((string)$update['checksum']), hash_file('sha256', $tmpZip))) {
            @unlink($tmpZip);
            self::writeProgress($progressToken, 0, __('Invalid update package.'), true, 'Plugin package integrity verification failed.');
            return ['success' => false, 'error' => 'Plugin package integrity verification failed.'];
        }

        $p(35, __('Download complete. Verifying package...'), 'validate');

        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            unlink($tmpZip);
            self::writeProgress($progressToken, 0, __('Invalid update package.'), true, __('Invalid update package.'));
            return ['success' => false, 'error' => __('Invalid update package.')];
        }

        $validation = package_archive_validate($zip);
        if ($progressToken !== '' && update_operation_cancellation_requested($progressToken)) {
            $zip->close();
            @unlink($tmpZip);
            update_operation_checkpoint($progressToken);
        }
        if (!$validation['success']) {
            $zip->close(); @unlink($tmpZip);
            return ['success' => false, 'error' => $validation['error']];
        }
        $rootManifest = $zip->locateName('plugin.json', ZipArchive::FL_NOCASE);
        $nestedManifest = $zip->locateName($name . '/plugin.json', ZipArchive::FL_NOCASE);
        if (($rootManifest === false) === ($nestedManifest === false)) {
            $zip->close(); @unlink($tmpZip);
            return ['success' => false, 'error' => 'Update package must contain exactly one plugin.json at the package root or requested plugin folder.'];
        }
        $prefix = $rootManifest !== false ? '' : $name . '/';
        $manifestEntry = $prefix . 'plugin.json';
        $packageManifestRaw = $zip->getFromName($manifestEntry);
        $packageManifest = $packageManifestRaw !== false ? json_decode($packageManifestRaw, true) : null;
        if (!is_array($packageManifest) || ($packageManifest['name'] ?? '') !== $name
            || !is_string($packageManifest['version'] ?? null)
            || version_compare($packageManifest['version'], (string)$update['new_version'], '!=')) {
            $zip->close(); @unlink($tmpZip);
            return ['success' => false, 'error' => 'Update package plugin.json is invalid or does not match the advertised plugin version.'];
        }
        $packageRequirementError = function_exists('plugin_install_requirements_error_message')
            ? plugin_install_requirements_error_message($packageManifest, $strictPluginDependencies)
            : '';
        if ($packageRequirementError !== '') {
            $zip->close(); @unlink($tmpZip);
            return ['success' => false, 'error' => $packageRequirementError];
        }
        if (function_exists('plugin_package_requirement_errors')) {
            $advertisedManifest = self::compatibilityManifest($update);
            $metadataErrors = plugin_package_requirement_errors($advertisedManifest, $packageManifest);
            if ($metadataErrors !== []) {
                $zip->close(); @unlink($tmpZip);
                return ['success' => false, 'error' => 'Update package requirements do not match store metadata: ' . implode('; ', $metadataErrors) . '.'];
            }
        }
        if (function_exists('plugin_replacement_dependency_errors')) {
            $replacementErrors = plugin_replacement_dependency_errors($name, (string)$packageManifest['version']);
            if ($replacementErrors !== []) {
                $zip->close(); @unlink($tmpZip);
                return ['success' => false, 'error' => implode('; ', $replacementErrors)];
            }
        }

        $filesToExtract = [];
        $logical = [];
        foreach ($validation['entries'] as $entry) {
            if ($progressToken !== '' && update_operation_cancellation_requested($progressToken)) {
                $zip->close();
                @unlink($tmpZip);
                update_operation_checkpoint($progressToken);
            }
            if ($entry['directory']) continue;
            if ($prefix !== '' && !str_starts_with($entry['source'], $prefix)) {
                $zip->close(); @unlink($tmpZip);
                return ['success' => false, 'error' => 'Update package contains files outside the requested plugin folder.'];
            }
            $relative = $prefix === '' ? $entry['path'] : substr($entry['path'], strlen($prefix));
            $key = strtolower($relative);
            if (!package_safe_relative_path($relative) || $key === '.store.json' || $key === '.git'
                || str_starts_with($key, '.git/') || isset($logical[$key])) {
                $zip->close(); @unlink($tmpZip);
                return ['success' => false, 'error' => 'Update package contains an invalid or duplicate logical target.'];
            }
            $logical[$key] = true;
            $filesToExtract[] = ['source' => $entry['source'], 'relative' => $relative];
        }

        $stage = package_private_directory(dirname($pluginDir), 'plugin-stage-' . $name);
        if ($stage === null) {
            $zip->close(); @unlink($tmpZip);
            return ['success' => false, 'error' => 'Unable to create a private plugin staging directory.'];
        }
        $p(55, __('Installing update files to staging...'), 'extract');
        // Legacy callers may still use package_archive_extract_files($zip, $files, $stage).
        $extracted = package_archive_extract_files($zip, $filesToExtract, $stage, static function () use ($progressToken): bool {
            return $progressToken === '' || !update_operation_cancellation_requested($progressToken);
        });
        $zip->close();
        @unlink($tmpZip);
        if ($progressToken !== '' && update_operation_cancellation_requested($progressToken)) {
            package_remove_tree($stage);
            update_operation_checkpoint($progressToken);
        }
        if (!$extracted || !self::chmodPluginTree($stage)
            || !package_copy_preserved_paths($pluginDir, $stage, ['.store.json', '.git'])) {
            package_remove_tree($stage);
            return ['success' => false, 'error' => 'Failed to build the complete plugin staging tree.'];
        }

        $p(70, __('Verifying plugin manifest...'), 'validate');
        $manifestPath = $stage . '/plugin.json';
        $manifest = is_file($manifestPath) && !is_link($manifestPath) ? json_decode((string)file_get_contents($manifestPath), true) : null;
        if (!is_array($manifest) || ($manifest['name'] ?? '') !== $name
            || ($manifest['version'] ?? '') !== $update['new_version']
            || plugin_install_requirements_error_message($manifest, $strictPluginDependencies) !== '') {
            package_remove_tree($stage);
            return ['success' => false, 'error' => 'Staged plugin manifest failed verification.'];
        }
        $staticCopy = $manifest['static']['copy'] ?? [];
        if (!is_array($staticCopy)) {
            package_remove_tree($stage);
            return ['success' => false, 'error' => 'Plugin static.copy is invalid.'];
        }
        $newIdentity = package_tree_identity($stage);
        if ($newIdentity === null) {
            package_remove_tree($stage);
            return ['success' => false, 'error' => 'Staged plugin identity verification failed.'];
        }
        try {
            $migrationPlan = plugin_migrations_plan_already_locked(
                $pdo,
                $name,
                (string)$manifest['version'],
                $stage
            );
        } catch (Throwable $error) {
            package_remove_tree($stage);
            return ['success' => false, 'error' => __('Plugin migration preflight failed: %s', $error->getMessage())];
        }
        $migrationStarted = $migrationPlan['pending'] !== [];
        $wasEnabled = !in_array($name, plugin_disabled_names(), true);
        if ($progressToken !== '') {
            try {
                update_operation_enter_critical($progressToken, 80, 'publish', __('Publishing complete plugin tree...'));
            } catch (UpdateOperationCancelled $error) {
                package_remove_tree($stage);
                throw $error;
            }
        } else {
            $p(80, __('Publishing complete plugin tree...'), 'publish', false);
        }
        $publication = package_guarded_publish($stage, $pluginDir, $oldIdentity, $newIdentity);
        if (!$publication['success']) {
            if (is_dir($stage)) package_remove_tree($stage);
            $recovery = $publication['recovery_paths'][0] ?? null;
            return ['success' => false, 'error' => $publication['restored']
                ? 'Plugin publication failed; exact old tree restored.'
                : 'Plugin publication failed closed. Recovery path: ' . ($recovery ?? 'unavailable')];
        }
        $rollbackPath = $publication['rollback_path'];

        $rollback = static function () use (&$rollbackPath, $pluginDir, $oldIdentity, $name): array {
            $restoration = is_string($rollbackPath)
                ? package_guarded_rollback($pluginDir, $rollbackPath, $oldIdentity)
                : ['restored' => false, 'recovery_paths' => []];
            $restored = ($restoration['restored'] ?? false) === true;
            if ($restored) $rollbackPath = null;
            try { self::reconcileInstalledState($name); }
            catch (Throwable $reconciliationError) { error_log('[plugin-reconciliation] ' . $reconciliationError->getMessage()); }
            return ['restored' => $restored, 'recovery' => $restoration['recovery_paths'][0] ?? $rollbackPath];
        };
        $restoreStatic = static function (array $restoration) use ($pluginDir, $oldStaticCopy, $staticCopy): bool {
            if (!$restoration['restored']) return false;
            if ($staticCopy === [] && $oldStaticCopy === []) return true;
            $result = plugin_static_copy($pluginDir, $oldStaticCopy, $staticCopy);
            return $result['failed'] === 0;
        };
        $staticApplied = false;

        try {
            if ($migrationStarted) {
                if ($wasEnabled && !_plugin_mark_disabled_already_locked($name)) {
                    $restoration = $rollback();
                    return ['success' => false, 'error' => ($restoration['restored']
                        ? __('Plugin update was stopped and the old files were restored.')
                        : __('Plugin update was stopped and exact file rollback failed.'))
                        . ' ' . (plugin_last_error() ?: __('Failed to update plugin state.'))];
                }
                $p(85, __('Running plugin database migrations...'), 'migrations', false);
                try {
                    plugin_migrations_run_pending_already_locked($pdo, $name, (string)$manifest['version'], $pluginDir);
                } catch (Throwable $migrationError) {
                    $restoration = $rollback();
                    return ['success' => false, 'error' => __('Plugin database migration failed: %s Database changes may remain; the plugin is inactive.', $migrationError->getMessage())
                        . ($restoration['restored'] ? '' : ' ' . __('Exact plugin file rollback failed.'))];
                }
            }
            if ($staticCopy !== [] || $oldStaticCopy !== []) {
                $p(90, __('Copying static files...'), 'static-copy', false);
                $copyResult = plugin_static_copy($pluginDir, $staticCopy, $oldStaticCopy);
                if ($copyResult['failed'] > 0) {
                    $restoration = $rollback();
                    $staticRollbackFailed = ($copyResult['rollback_incomplete'] ?? false) === true;
                    if ($staticRollbackFailed) {
                        return ['success' => false, 'error' => 'Declared static files failed and static asset rollback was incomplete. Manual recovery is required.'
                            . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')];
                    }
                    return ['success' => false, 'error' => $restoration['restored']
                        ? 'Declared static files failed to copy; exact old plugin tree restored.' . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')
                        : 'Declared static files failed and exact rollback could not be verified. Recovery artifact: ' . ($restoration['recovery'] ?? 'unavailable')
                            . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')];
                }
                $staticApplied = true;
            }

            $p(93, __('Running plugin installer...'), 'install', false);
            $installResult = plugin_run_install_script($pluginDir);
            try {
                plugin_migrations_assert_complete_already_locked($pdo, $name, (string)$manifest['version'], $pluginDir);
            } catch (Throwable $historyError) {
                $restoration = $rollback();
                $staticRestored = $restoreStatic($restoration);
                return ['success' => false, 'error' => __('Plugin migration history changed during update: %s', $historyError->getMessage())
                    . ($restoration['restored'] && $staticRestored
                        ? ''
                        : ' ' . __('Managed plugin file or static asset restoration was incomplete. Manual recovery is required.'))
                    . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')];
            }
            if (!$installResult['success']) {
                $installError = $installResult['error'];
                $restoration = $rollback();
                $staticRestored = $restoreStatic($restoration);
                $suffix = $restoration['restored'] && $staticRestored
                    ? ' ' . __('Managed plugin files were restored, but install.sh changes outside the plugin directory may remain.')
                    : ' ' . __('Managed plugin file restoration was incomplete, and install.sh changes outside the plugin directory may remain. Manual recovery is required.')
                        . ' Recovery artifact: ' . ($restoration['recovery'] ?? 'unavailable');
                if ($migrationStarted) $suffix .= ' ' . __('Database changes remain; the plugin is inactive.');
                return ['success' => false, 'error' => $installError . $suffix];
            }

            $installed = self::physicalPluginState($name);
            if ($installed === null || !hash_equals((string)$update['new_version'], $installed['version'])
                || package_tree_identity($pluginDir) === null) {
                $restoration = $rollback();
                $staticRestored = $restoreStatic($restoration);
                return ['success' => false, 'error' => $restoration['restored'] && $staticRestored
                    ? 'Post-install verification failed; exact old plugin tree restored.' . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')
                    : 'Post-install verification failed and file or static rollback was incomplete. Recovery artifact: ' . ($restoration['recovery'] ?? 'unavailable')
                        . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')];
            }
            self::reconcileInstalledState($name);
            if ($migrationStarted && $wasEnabled && !_plugin_enable_already_locked($name, $pdo)) {
                $restoration = $rollback();
                $staticRestored = $restoreStatic($restoration);
                return ['success' => false, 'error' => (plugin_last_error() ?: __('Failed to reactivate the updated plugin.'))
                    . ' ' . ($restoration['restored'] && $staticRestored
                        ? __('The old plugin files were restored, but database changes remain and the plugin is inactive.')
                        : __('Plugin file or static asset rollback failed; database changes remain and the plugin is inactive.'))];
            }
            $cleanupWarning = is_string($rollbackPath) && package_guarded_finalize($pluginDir, $rollbackPath, $oldIdentity)
                ? ''
                : 'Exact old rollback-tree cleanup requires manual attention.';
            if ($cleanupWarning === '') $rollbackPath = null;
        } catch (Throwable $error) {
            if ($migrationStarted) _plugin_mark_disabled_already_locked($name);
            $restoration = $rollback();
            $staticRestored = !$staticApplied || $restoreStatic($restoration);
            return ['success' => false, 'error' => $restoration['restored'] && $staticRestored
                ? 'Plugin update failed unexpectedly; exact old plugin tree restored. ' . $error->getMessage()
                    . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')
                : 'Plugin update failed unexpectedly and file or static rollback was incomplete. Recovery artifact: ' . ($restoration['recovery'] ?? 'unavailable')
                    . ($migrationStarted ? ' ' . __('Database changes remain; the plugin is inactive.') : '')];
        }

        if ($actor !== null) {
            audit_plugin_published($pdo, $actor, $name, (string)$update['new_version'], 'admin.plugins.update',
                ['updated'], ['previous_version' => (string)$update['current_version'], 'package_source' => 'store']);
        }
        $p(95, __('Finalizing…'), 'finalize', false);
        $metadataWarning = '';
        try {
            self::removeCachedUpdate($name, (string)$update['new_version']);
        } catch (Throwable $metadataError) {
            error_log('[plugin-update] Unable to finalize reconciliation metadata: ' . $metadataError->getMessage());
            $metadataWarning = ' Update metadata cleanup requires another Check for Updates.';
        }
        if (function_exists('plugin_reset_runtime_cache')) plugin_reset_runtime_cache();

        self::writeProgress($progressToken, 100, __('Done!'), true, null, 'complete', false);

        $result = ['success' => true, 'new_version' => $update['new_version']];
        if ($cleanupWarning !== '' || $metadataWarning !== '') $result['warning'] = trim($cleanupWarning . $metadataWarning);
        return $result;
    }

    public static function readProgress(string $token): ?array
    {
        return update_operation_read($token);
    }

    private static function transientFile(): string
    {
        $backend = defined('BACKEND_PATH') ? BACKEND_PATH : __DIR__ . '/../../cfg';
        return $backend . '/var/plugin-update-transient.json';
    }

    private static function readTransient(): array
    {
        $file = self::transientFile();
        if (!is_file($file)) return ['last_check' => 0, 'generation' => '', 'updates' => [], 'installed_versions' => []];
        $data = json_decode(file_get_contents($file), true);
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
        if (is_link($dir) || (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir))) {
            throw new RuntimeException('Unable to create the plugin update transient directory.');
        }
        $lockPath = $file . '.lock';
        if (is_link($lockPath)) throw new RuntimeException('Invalid plugin update transient lock.');
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false && is_file($lockPath) && !is_link($lockPath)) {
            // The lock carries no data, so a readable cross-worker lock is sufficient.
            $lock = @fopen($lockPath, 'rb');
        }
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) fclose($lock);
            throw new RuntimeException('Unable to acquire the plugin update transient lock.');
        }
        runtime_set_mode($lockPath, runtime_private_mode(0660));
        try {
            $current = self::readTransient();
            $next = $mutation($current);
            if (!is_array($next)) throw new RuntimeException('Invalid plugin update transient mutation.');
            $next['generation'] = bin2hex(random_bytes(16));
            $temporary = $dir . '/.plugin-update-transient-' . bin2hex(random_bytes(12)) . '.tmp';
            $json = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
            $handle = runtime_create_file($temporary, runtime_private_mode(0640));
            if ($handle === false) throw new RuntimeException('Unable to create the plugin update transient replacement.');
            $written = fwrite($handle, $json);
            $flushed = $written === strlen($json) && fflush($handle);
            $synced = $flushed && (!function_exists('fsync') || fsync($handle));
            fclose($handle);
            if (!$synced || !rename($temporary, $file)) {
                @unlink($temporary);
                throw new RuntimeException('Unable to persist the plugin update transient.');
            }
            return $next;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function removeCachedUpdate(string $name, string $installedVersion): void
    {
        self::mutateTransient(static function (array $transient) use ($name, $installedVersion): array {
            $recorded = is_string($transient['installed_versions'][$name] ?? null) ? $transient['installed_versions'][$name] : '';
            if ($recorded === '' || version_compare($installedVersion, $recorded, '>')) {
                $transient['installed_versions'][$name] = $installedVersion;
            }
            $update = $transient['updates'][$name] ?? null;
            if (is_array($update) && version_compare((string)($update['new_version'] ?? ''), $installedVersion, '>')) {
                $transient['updates'][$name]['current_version'] = $installedVersion;
            } else {
                unset($transient['updates'][$name]);
            }
            return $transient;
        });
    }

    private static function physicalPluginState(string $name): ?array
    {
        if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $name) !== 1) return null;
        $root = realpath(defined('PLUGIN_PATH') ? PLUGIN_PATH : __DIR__ . '/../../plugins');
        $candidate = (defined('PLUGIN_PATH') ? PLUGIN_PATH : __DIR__ . '/../../plugins') . '/' . $name;
        $directory = realpath($candidate);
        $manifestPath = $directory !== false ? $directory . '/plugin.json' : '';
        $size = $manifestPath !== '' ? @filesize($manifestPath) : false;
        if ($root === false || $directory === false || is_link($candidate)
            || !str_starts_with($directory, $root . DIRECTORY_SEPARATOR) || !is_int($size) || $size < 2 || $size > 1024 * 1024
            || !is_file($manifestPath) || is_link($manifestPath)) return null;
        $raw = @file_get_contents($manifestPath);
        if (!is_string($raw)) return null;
        $manifest = json_decode($raw, true);
        $version = is_array($manifest) && is_string($manifest['version'] ?? null) ? trim($manifest['version']) : '';
        if (!is_array($manifest) || ($manifest['name'] ?? null) !== $name || $version === ''
            || (function_exists('plugin_manifest_contract_errors') && plugin_manifest_contract_errors($manifest) !== [])) return null;
        return ['directory' => $directory, 'manifest' => $manifest, 'version' => $version, 'identity' => hash('sha256', $raw)];
    }

    private static function chmodPluginTree(string $directory): bool
    {
        if (!is_dir($directory) || is_link($directory)) return false;
        $ok = runtime_set_mode($directory, runtime_public_mode(0775));
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile())) return false;
            $mode = $entry->isDir() ? 0775 : (strtolower((string)pathinfo($entry->getFilename(), PATHINFO_EXTENSION)) === 'sh' ? 0775 : 0664);
            if (!runtime_set_mode($entry->getPathname(), runtime_public_mode($mode))) $ok = false;
        }
        return $ok;
    }

    public static function clearProgress(string $token): void
    {
        update_operation_clear($token);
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
        $tmp = package_download($url, 'plugin-update-', 'JyavaniCMS-PluginUpdate', static function (int $downloaded, int $total) use ($progress, $progressToken): bool {
            if ($total > 0) $progress(18 + (int)floor(17 * min(1, $downloaded / $total)), __('Downloading update package...'), 'download');
            return $progressToken === '' || !update_operation_cancellation_requested($progressToken);
        });
        if ($tmp === null) return null;
        $progress(35, __('Download complete. Verifying package...'), 'validate');
        return $tmp;
    }

    private static function resolvePackageSource(string $name, array $update, callable $progress, string $progressToken): ?string
    {
        $provided = null;
        if (function_exists('apply_filters')) {
            try {
                $provided = apply_filters('plugin_update_package_source', null, $name, $update);
            } catch (Throwable $error) {
                error_log('[plugin-update-package-source] ' . $error->getMessage());
                return null;
            }
        }
        if ($provided !== null) {
            if (!is_string($provided) || $provided === '' || !is_file($provided) || is_link($provided)) return null;
            clearstatcache(true, $provided);
            $stat = @lstat($provided);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000 || ($stat['nlink'] ?? 0) !== 1) return null;
            $progress(25, __('Using verified local update package...'), 'download');
            return $provided;
        }
        return self::downloadPackage((string)$update['download_url'], $progress, $progressToken);
    }

    private static function downloadPackageWithStream(string $url, string $tmp, callable $progress): bool
    {
        $ctx = stream_context_create(['http' => [
            'timeout' => 120,
            'user_agent' => 'JyavaniCMS-PluginUpdate',
            'follow_location' => 1,
            'max_redirects' => 5,
            'ignore_errors' => true,
        ]]);
        $input = @fopen($url, 'rb', false, $ctx);
        if ($input === false) return false;

        $headers = (array)(stream_get_meta_data($input)['wrapper_data'] ?? []);
        $status = 0;
        $length = 0;
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string)$header, $match)) $status = (int)$match[1];
            if (preg_match('/^Content-Length:\s*(\d+)/i', (string)$header, $match)) $length = (int)$match[1];
        }
        if ($status < 200 || $status >= 300 || $length > PACKAGE_MAX_BYTES) { fclose($input); return false; }

        $output = @fopen($tmp, 'wb');
        if ($output === false) { fclose($input); return false; }
        $downloaded = 0;
        $ok = true;
        while (!feof($input)) {
            $chunk = fread($input, 1024 * 1024);
            if ($chunk === false) { $ok = false; break; }
            if ($chunk === '') continue;
            $downloaded += strlen($chunk);
            if ($downloaded > PACKAGE_MAX_BYTES || fwrite($output, $chunk) !== strlen($chunk)) { $ok = false; break; }
            if ($length > 0) $progress(18 + (int)floor(17 * min(1, $downloaded / $length)), 'Mengunduh paket update...');
        }
        fclose($input);
        return fclose($output) && $ok && $downloaded > 0;
    }

    private static function fetchVersionInfo(string $url, ?float $deadline = null): ?array
    {
        $data = update_metadata_fetch_json($url, 'JyavaniCMS-PluginUpdate', $deadline);
        if (!is_array($data)) return null;
        $technology = self::technologyMetadata($data);
        if ($technology === false) return null;
        if ($technology !== []) $data['technology'] = $technology;
        return $data;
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

    // ─── Store API endpoints (served by jyavani.org) ───

    public static function list(PDO $pdo): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $plugins = [];
        try {
            $stmt = $pdo->query(
                "SELECT p.name, p.title, p.description, p.excerpt, p.icon, p.banner,
                        p.php_required, p.homepage, p.github_url, p.total_downloads,
                        m.username, m.display_name,
                        pv.version, pv.changelog, pv.zip_file, pv.zip_size
                 FROM plugins p
                 LEFT JOIN members m ON p.member_id = m.id
                 LEFT JOIN plugin_versions pv ON pv.plugin_id = p.id AND pv.is_current = 1
                 WHERE p.status = 'approved' AND p.is_deleted = 0
                 ORDER BY p.total_downloads DESC, p.title ASC"
            );
            $rows = $stmt ? $stmt->fetchAll() : [];
            foreach ($rows as $row) {
                $name = $row['name'];
                $packageMetadata = self::packageMetadata((string)($row['zip_file'] ?? ''), $name);
                $plugin = [
                    'name' => $name,
                    'title' => $row['title'] ?: $name,
                    'version' => $row['version'] ?: '1.0.0',
                    'php_required' => $row['php_required'] ?: '8.1',
                    'description' => $row['description'] ?: $row['excerpt'] ?: '',
                    'author' => $row['display_name'] ?: $row['username'] ?: 'Jyavani',
                    'icon' => self::storeStaticUrl($name, (string)$row['icon']),
                    'banner' => self::storeStaticUrl($name, (string)$row['banner']),
                    'plugin_uri' => $row['homepage'] ?: '',
                    'download_url' => self::storeDownloadUrl($name),
                    'jyavani_required' => $packageMetadata['requires']['jyavani'] ?? '',
                    'requires' => $packageMetadata['requires'],
                ];
                if (array_key_exists('technology', $packageMetadata)) $plugin['technology'] = $packageMetadata['technology'];
                $plugins[] = $plugin;
            }
        } catch (Throwable $e) {
            error_log('PluginStore list error: ' . $e->getMessage());
            // Return empty list on DB error rather than 500
        }
        echo json_encode([
            'store_name' => 'Jyavani Plugin Store',
            'plugins' => $plugins,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function download(PDO $pdo, string $name): void
    {
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        if ($name === '') {
            http_response_code(400);
            exit;
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT p.id, pv.zip_file, pv.version
                 FROM plugins p
                 LEFT JOIN plugin_versions pv ON pv.plugin_id = p.id AND pv.is_current = 1
                 WHERE p.name = ? AND p.status = 'approved' AND p.is_deleted = 0
                 LIMIT 1"
            );
            $stmt->execute([$name]);
            $row = $stmt->fetch();
            if (!$row || empty($row['zip_file'])) {
                http_response_code(404);
                exit;
            }

            $file = __DIR__ . '/../../' . $row['zip_file'];
            if (!is_file($file)) {
                http_response_code(404);
                exit;
            }

            $pdo->prepare("UPDATE plugins SET total_downloads = total_downloads + 1 WHERE id = ?")->execute([$row['id']]);

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $name . '-' . $row['version'] . '.zip"');
            header('Content-Length: ' . filesize($file));
            header('Cache-Control: no-store');
            readfile($file);
            exit;
        } catch (Throwable $e) {
            http_response_code(500);
            exit;
        }
    }

    public static function versionInfo(PDO $pdo, string $name): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        if ($name === '') {
            echo json_encode(['error' => 'Invalid plugin name.']);
            exit;
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT pv.version, pv.changelog, pv.zip_size, pv.php_required, pv.zip_file
                 FROM plugins p
                 LEFT JOIN plugin_versions pv ON pv.plugin_id = p.id AND pv.is_current = 1
                 WHERE p.name = ? AND p.status = 'approved' AND p.is_deleted = 0
                 LIMIT 1"
            );
            $stmt->execute([$name]);
            $row = $stmt->fetch();
            if (!$row || empty($row['version'])) {
                echo json_encode(['error' => 'Plugin not found.']);
                exit;
            }
            $packageMetadata = self::packageMetadata((string)($row['zip_file'] ?? ''), $name);
            $packagePath = __DIR__ . '/../../' . (string)($row['zip_file'] ?? '');
            $checksum = is_file($packagePath) ? hash_file('sha256', $packagePath) : false;
            $response = [
                'version' => $row['version'],
                'download_url' => self::storeDownloadUrl($name),
                'changelog' => $row['changelog'] ?: '',
                'zip_size' => (int)($row['zip_size'] ?: 0),
                'php_required' => $row['php_required'] ?: '8.1',
                'jyavani_required' => $packageMetadata['requires']['jyavani'] ?? '',
                'requires' => $packageMetadata['requires'],
                'checksum' => is_string($checksum) ? $checksum : '',
            ];
            if (array_key_exists('technology', $packageMetadata)) $response['technology'] = $packageMetadata['technology'];
            echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            echo json_encode(['error' => 'Failed to read version info.']);
            exit;
        }
    }

    public static function serveStatic(PDO $pdo, string $name, string $file): void
    {
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $name);
        if ($name === '' || $file === '') {
            http_response_code(400);
            exit;
        }
        // Prevent path traversal
        $file = basename($file);
        $allowedExtensions = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico'];
        $ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExtensions, true)) {
            http_response_code(403);
            exit;
        }
        $path = __DIR__ . '/../../plugin-store/plugins/' . $name . '/' . $file;
        if (!is_file($path)) {
            http_response_code(404);
            exit;
        }
        $mimeTypes = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon',
        ];
        header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: public, max-age=86400');
        readfile($path);
        exit;
    }

    private static function storeDownloadUrl(string $name): string
    {
        $siteOrigin = function_exists('app_site_origin') ? app_site_origin() : 'http://localhost';
        return $siteOrigin . '/plugin-store/download/' . rawurlencode($name) . '/';
    }

    private static function packageMetadata(string $relativeZip, string $name): array
    {
        $result = ['requires' => []];
        if ($relativeZip === '' || !class_exists('ZipArchive')) return $result;
        $root = realpath(__DIR__ . '/../../');
        $path = $root ? realpath($root . '/' . ltrim($relativeZip, '/')) : false;
        if (!$root || !$path || ($path !== $root && !str_starts_with($path, $root . DIRECTORY_SEPARATOR))) return $result;
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return $result;
        $raw = $zip->getFromName('plugin.json');
        if ($raw === false) $raw = $zip->getFromName($name . '/plugin.json');
        $zip->close();
        $manifest = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($manifest)) return $result;
        if (function_exists('plugin_normalize_requirements')) {
            $result['requires'] = plugin_normalize_requirements($manifest)['requires'];
        } else {
            $requires = is_array($manifest['requires'] ?? null) ? $manifest['requires'] : [];
            if (!isset($requires['jyavani']) && is_string($manifest['jyavani_required'] ?? null)) $requires['jyavani'] = trim($manifest['jyavani_required']);
            if (!isset($requires['php']) && is_string($manifest['php_required'] ?? null)) $requires['php'] = trim($manifest['php_required']);
            $result['requires'] = $requires;
        }
        if (array_key_exists('technology', $manifest)) {
            $technology = self::technologyMetadata($manifest);
            $result['technology'] = $technology === false ? null : $technology;
        }
        return $result;
    }

    private static function storeStaticUrl(string $name, string $file): string
    {
        if ($file === '') return '';
        $file = basename($file);
        $siteOrigin = function_exists('app_site_origin') ? app_site_origin() : 'http://localhost';
        return $siteOrigin . '/plugin-store/static/' . rawurlencode($name) . '/' . rawurlencode($file);
    }
}
