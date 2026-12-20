<?php
declare(strict_types=1);
require_once dirname(__DIR__, 3) . '/cfg/helpers/cms_manifest.php';
require_once dirname(__DIR__, 3) . '/cfg/helpers/package_archive.php';
require_once dirname(__DIR__, 3) . '/app/controllers/UpdateStatusController.php';

// Shared helpers for CMS update page + AJAX handlers

/** Resolve the deployment policy for a Core mutation operation. */
function cms_update_operation_policy(string $operation, array $context = []): array {
    if (!in_array($operation, ['apply', 'upload', 'reinstall', 'hard_reset'], true)) {
        return ['allowed' => false, 'message' => __('Core update operation is invalid.')];
    }
    $state = ['allowed' => true, 'message' => ''];
    if (function_exists('apply_filters')) {
        try {
            $filtered = apply_filters('core_update_operation_policy', $state, $operation, $context);
            if (!is_array($filtered) || array_keys($filtered) !== ['allowed', 'message']
                || !is_bool($filtered['allowed']) || !is_string($filtered['message'])
                || strlen($filtered['message']) > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $filtered['message']) === 1) {
                return ['allowed' => false, 'message' => __('Core update operation was denied by an invalid deployment policy.')];
            }
            $state = $filtered;
        } catch (Throwable $error) {
            error_log('[core-update-policy] ' . $error->getMessage());
            return ['allowed' => false, 'message' => __('Core update operation was denied because deployment policy evaluation failed.')];
        }
    }
    if (!$state['allowed'] && trim($state['message']) === '') {
        $state['message'] = __('Core update operation is disabled by deployment policy.');
    }
    return $state;
}

// --- Progress tracking ---
function _cms_progress_file(string $token): string {
    return (string)(update_operation_path($token) ?? '');
}

function _cms_write_progress(string $token, int $pct, string $status, bool $done = false, ?string $error = null, string $stage = 'working', bool $cancelAllowed = true): void {
    if ($token === '') return;
    if ($done) {
        if ($error !== null) update_operation_fail($token, $status, $error);
        else update_operation_complete($token, $status);
        return;
    }
    update_operation_progress($token, $pct, $stage, $status, $cancelAllowed);
}

function _cms_read_progress(string $token): ?array {
    return update_operation_read($token);
}

function _cms_clear_progress(string $token): void {
    update_operation_clear($token);
}

function _cms_update_failure(string $token, string $message): array {
    if ($token !== '') {
        _cms_write_progress($token, 0, __('Update failed.'), true, $message, 'failed', false);
    }
    return ['success' => false, 'message' => $message];
}

function _cms_update_checkpoint(string $token, ?ZipArchive $zip = null): void {
    if ($token === '' || !update_operation_cancellation_requested($token)) return;
    if ($zip instanceof ZipArchive) $zip->close();
    update_operation_checkpoint($token);
}

function _cms_atomic_apply_metadata(string $temporaryPath, string $targetPath): bool {
    clearstatcache(true, $temporaryPath);
    $temporary = @lstat($temporaryPath);
    if (!is_array($temporary) || (($temporary['mode'] ?? 0) & 0170000) !== 0100000 || is_link($temporaryPath)) return false;

    if (!file_exists($targetPath) && !is_link($targetPath)) return runtime_set_mode($temporaryPath, 0644);
    clearstatcache(true, $targetPath);
    $target = @lstat($targetPath);
    if (!is_array($target) || (($target['mode'] ?? 0) & 0170000) !== 0100000 || is_link($targetPath)) return false;
    // Atomic replacement necessarily gives the inode to the trusted updater
    // worker; preserve the deployment group and permission contract.
    if (($temporary['gid'] ?? null) !== ($target['gid'] ?? null)
        && (!function_exists('chgrp') || !@chgrp($temporaryPath, (int)$target['gid']))) return false;
    if (!runtime_set_mode($temporaryPath, (int)$target['mode'] & 07777)) return false;

    clearstatcache(true, $temporaryPath);
    $updated = @lstat($temporaryPath);
    return is_array($updated)
        && ($updated['gid'] ?? null) === ($target['gid'] ?? null)
        && (($updated['mode'] ?? 0) & 07777) === (($target['mode'] ?? 0) & 07777);
}

function _cms_atomic_replace_ready(string $targetPath): bool {
    $parent = dirname($targetPath);
    if (!is_dir($parent) || !is_writable($parent)) return false;
    try {
        $probe = $parent . '/.' . basename($targetPath) . '.cms-update-probe-' . bin2hex(random_bytes(6));
    } catch (Throwable $error) {
        return false;
    }
    $handle = @fopen($probe, 'xb');
    if (!is_resource($handle)) return false;
    @fclose($handle);
    try {
        return _cms_atomic_apply_metadata($probe, $targetPath);
    } finally {
        @unlink($probe);
    }
}

function _cms_create_target_directory(string $directory): bool {
    if (is_dir($directory)) return !is_link($directory) && is_writable($directory);

    $missing = [];
    $cursor = $directory;
    while (!file_exists($cursor) && !is_link($cursor)) {
        $missing[] = $cursor;
        $parent = dirname($cursor);
        if ($parent === $cursor) return false;
        $cursor = $parent;
    }
    if (!is_dir($cursor) || is_link($cursor) || !is_writable($cursor)) return false;
    $mode = runtime_public_mode(02775);
    if (!@mkdir($directory, $mode, true) && !is_dir($directory)) return false;

    foreach (array_reverse($missing) as $created) {
        clearstatcache(true, $created);
        $stat = @lstat($created);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0040000
            || is_link($created) || !runtime_set_mode($created, $mode)) return false;
    }
    return is_dir($directory) && !is_link($directory) && is_writable($directory);
}

function _cms_atomic_replace_file(string $targetPath, string $contents): bool {
    $parent = dirname($targetPath);
    if (!is_dir($parent)) return false;
    try {
        $temporaryPath = $parent . '/.' . basename($targetPath) . '.cms-update-' . bin2hex(random_bytes(6));
    } catch (Throwable $error) {
        return false;
    }
    $handle = @fopen($temporaryPath, 'xb');
    if (!is_resource($handle)) return false;
    $written = 0;
    $length = strlen($contents);
    $ok = true;
    try {
        while ($ok && $written < $length) {
            $count = @fwrite($handle, substr($contents, $written));
            if (!is_int($count) || $count <= 0) {
                $ok = false;
                break;
            }
            $written += $count;
        }
        if ($ok) $ok = @fflush($handle);
        if ($ok && function_exists('fsync')) $ok = @fsync($handle);
    } finally {
        @fclose($handle);
    }
    if (!$ok) {
        @unlink($temporaryPath);
        return false;
    }
    if (!_cms_atomic_apply_metadata($temporaryPath, $targetPath) || !@rename($temporaryPath, $targetPath)) {
        @unlink($temporaryPath);
        return false;
    }
    return true;
}

function _cms_is_preserved(string $path, array $patterns): bool {
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $path)) return true;
    }
    return false;
}

function _cms_track_target(string $logicalPath, string $targetPath, string $backupDir, array &$backupFiles, array &$createdFiles): bool {
    if (isset($backupFiles[$logicalPath]) || isset($createdFiles[$logicalPath])) return true;
    if (!file_exists($targetPath) && !is_link($targetPath)) {
        $createdFiles[$logicalPath] = $targetPath;
        return true;
    }
    if (!is_file($targetPath) || is_link($targetPath)) return false;

    $backupPath = $backupDir . '/' . $logicalPath;
    $backupParent = dirname($backupPath);
    if (!runtime_private_directory($backupParent)) return false;
    $out = runtime_create_file($backupPath, runtime_private_mode(0640));
    if (!$out) return false;
    $in = @fopen($targetPath, 'rb');
    try {
        if (!$in || stream_copy_to_stream($in, $out) !== filesize($targetPath) || !fflush($out)
            || (function_exists('fsync') && !fsync($out))) return false;
    } finally {
        if ($in) fclose($in);
        fclose($out);
    }
    $backupFiles[$logicalPath] = ['target' => $targetPath, 'backup' => $backupPath];
    return true;
}

function _cms_rollback_files(array $backupFiles, array $createdFiles, string $projectRoot): array {
    $errors = [];
    foreach ($backupFiles as $logicalPath => $record) {
        $targetPath = (string)($record['target'] ?? '');
        $backupPath = (string)($record['backup'] ?? '');
        if (_cms_target_path((string)$logicalPath, $projectRoot) !== $targetPath) {
            $errors[] = (string)$logicalPath;
            continue;
        }
        $targetParent = dirname($targetPath);
        if (!is_dir($targetParent)) _cms_create_target_directory($targetParent);
        $backupContents = is_file($backupPath) ? @file_get_contents($backupPath) : false;
        if (!is_string($backupContents) || !_cms_atomic_replace_file($targetPath, $backupContents)) $errors[] = $targetPath;
    }
    foreach ($createdFiles as $logicalPath => $createdFile) {
        if (_cms_target_path((string)$logicalPath, $projectRoot) !== $createdFile) {
            $errors[] = (string)$logicalPath;
            continue;
        }
        if (is_file($createdFile) && !@unlink($createdFile)) $errors[] = $createdFile;
    }
    return $errors;
}

function _cms_new_backup_dir(string $projectRoot): string {
    $base = $projectRoot . '/cfg/var/backup-' . date('Ymd-His');
    if (!file_exists($base)) return $base;
    do {
        $candidate = $base . '-' . bin2hex(random_bytes(3));
    } while (file_exists($candidate));
    return $candidate;
}

// --- Helper: get preserve regex patterns ---
function _get_preserve_patterns(): array {
    return cms_manifest_preserve_patterns();
}

// --- Helper: load local manifest ---
function _get_local_manifest(): ?array {
    $f = dirname(DASH_PATH) . '/tools/cms-manifest.json';
    $json = cms_manifest_read_bounded_regular_file($f, 4 * 1024 * 1024);
    if (!is_string($json)) return null;
    return cms_manifest_decode($json, 'tools/cms-manifest.json', true);
}

function _cms_installed_version(): string {
    $raw = cms_manifest_read_bounded_regular_file(dirname(DASH_PATH) . '/version.json', 128 * 1024);
    if (!is_string($raw)) throw new RuntimeException(__('Installed Core version metadata is unavailable.'));
    $metadata = _cms_decode_json_array($raw, 'installed version.json');
    return jyavani_descriptor_version($metadata['version'] ?? null, 'Installed Core version');
}

function _cms_decode_json_array(string $json, string $label): array {
    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException('Invalid ' . $label . ': ' . $error->getMessage(), 0, $error);
    }
    if (!is_array($decoded)) throw new RuntimeException('Invalid ' . $label . ': expected a JSON object.');
    return $decoded;
}

function _cms_zip_read_bounded(ZipArchive $zip, string $name, int $maxBytes): string|false {
    $stat = $zip->statName($name);
    $size = is_array($stat) ? (int)($stat['size'] ?? -1) : -1;
    if ($size < 0) return false;
    if ($size > $maxBytes) throw new RuntimeException($name . ' exceeds the allowed size.');
    $stream = $zip->getStream($name);
    if (!is_resource($stream)) return false;
    try {
        $contents = stream_get_contents($stream, $maxBytes + 1);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents) || strlen($contents) !== $size || strlen($contents) > $maxBytes) {
        throw new RuntimeException($name . ' could not be read safely.');
    }
    return $contents;
}

function _cms_core_package_manifest(array $remoteMetadata): array {
    unset($remoteMetadata['download_url'], $remoteMetadata['package_sha256'], $remoteMetadata['critical_advisory']);
    return $remoteMetadata;
}

function _cms_safe_relative_path(string $path): ?string {
    return cms_manifest_safe_relative_path($path);
}

function _cms_target_path(string $logicalPath, string $projectRoot): ?string {
    $publicRoot = defined('PUBLIC_PATH') ? (string)PUBLIC_PATH : $projectRoot . '/public';
    return cms_manifest_target_path($logicalPath, $projectRoot, $publicRoot);
}

function _cms_zip_entry_is_symlink(ZipArchive $zip, int $index): bool {
    $opsys = 0;
    $attributes = 0;
    if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes)) return false;
    return (($attributes >> 16) & 0170000) === 0120000;
}

function _cms_validate_core_package_metadata(ZipArchive $zip, array $remoteManifest, ?array &$embeddedManifest = null): ?array {
    $aware = array_key_exists('product', $remoteManifest);
    $embeddedManifest = null;
    $embeddedJson = _cms_zip_read_bounded($zip, 'cms-manifest.json', 4 * 1024 * 1024);
    if ($aware && $embeddedJson === false) {
        throw new RuntimeException('Aware Core packages require an embedded cms-manifest.json.');
    }
    if ($embeddedJson !== false) {
        $embedded = cms_manifest_decode($embeddedJson, 'embedded cms-manifest.json');
        foreach (['version', 'total_files', 'files'] as $boundKey) {
            if (($embedded[$boundKey] ?? null) !== ($remoteManifest[$boundKey] ?? null)) {
                throw new RuntimeException('Embedded Core manifest does not match the update manifest.');
            }
        }
        $embeddedAware = array_key_exists('product', $embedded);
        if ($embeddedAware !== $aware || ($aware
            && ($embedded['product'] !== $remoteManifest['product']
                || $embedded['distribution'] !== $remoteManifest['distribution']
                || $embedded['contracts'] !== $remoteManifest['contracts']))) {
            throw new RuntimeException('Embedded Core distribution metadata does not match the update manifest.');
        }
        $embeddedManifest = $embedded;
    }

    $files = $remoteManifest['files'] ?? [];
    $versionJson = _cms_zip_read_bounded($zip, 'version.json', 128 * 1024);
    $versionFile = _cms_zip_read_bounded($zip, 'VERSION', 128);
    if ($aware && (!isset($files['version.json'], $files['VERSION']) || $versionJson === false || $versionFile === false)) {
        throw new RuntimeException('Aware Core packages require tracked version.json and VERSION files.');
    }

    $packageVersion = null;
    if ($versionJson !== false) {
        $packageVersion = _cms_decode_json_array($versionJson, 'package version.json');
        $distributionErrors = jyavani_core_package_distribution_errors($packageVersion);
        if ($distributionErrors !== []) throw new RuntimeException(implode('; ', $distributionErrors));
        if (!is_string($packageVersion['version'] ?? null)
            || !hash_equals((string)$remoteManifest['version'], trim($packageVersion['version']))) {
            throw new RuntimeException('Core package version.json does not match its manifest version.');
        }
        $packageAware = array_key_exists('product', $packageVersion);
        if ($aware !== $packageAware || ($aware
            && ($remoteManifest['product'] !== $packageVersion['product']
                || $remoteManifest['distribution'] !== $packageVersion['distribution']
                || $remoteManifest['contracts'] !== $packageVersion['contracts']))) {
            throw new RuntimeException('Core package distribution metadata does not match its manifest.');
        }
    } elseif ($aware) {
        throw new RuntimeException('Aware Core packages require version.json.');
    }

    if ($versionFile !== false && !hash_equals((string)$remoteManifest['version'], trim($versionFile))) {
        throw new RuntimeException('Core package VERSION does not match its manifest version.');
    }
    return $packageVersion;
}

// Run after hash verification while the updater still owns the lifecycle lock
// and can restore the previous files if the database transaction fails.
function cms_update_finalizer(PDO $pdo, int $uid, string $source, bool $reinstall = false): Closure {
    if ($uid <= 0) throw new InvalidArgumentException('Missing Core update actor.');
    return static function (string $from, array $manifest, int $written, int $removed) use ($pdo, $uid, $source, $reinstall): void {
        if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
            throw new RuntimeException('Core update requires a dedicated transaction.');
        }
        try {
            $operation = audit_log_operation_id();
            $metadata = ['package_source' => $source, 'files_written' => $written, 'files_removed' => $removed];
            $themePath = 'public/views/themes/default/theme.json';
            if (isset($manifest['files'][$themePath])) {
                $path = _cms_target_path($themePath, dirname(DASH_PATH));
                if ($path === null) throw new RuntimeException('Invalid bundled theme path.');
                $theme = read_theme_manifest(dirname($path));
                if (!is_string($theme['version']) || trim($theme['version']) === '') {
                    throw new RuntimeException('Invalid bundled theme version.');
                }
                $row = $pdo->query("SELECT id, version, is_active FROM themes WHERE folder_name = 'default' FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
                // Ignore activation hints in a package. Keep the site's own selection.
                $theme['is_active'] = false;
                if (!register_theme_in_db($pdo, 'default', $theme, (bool)($row['is_active'] ?? false))) {
                    throw new RuntimeException('Bundled theme registration failed.');
                }
                if ($row) db_cache_set('themes_by_id', (string)$row['id'], null);
                $metadata['default_theme_before'] = $row['version'] ?? null;
                $metadata['default_theme_after'] = $theme['version'];
                if ($row && $row['version'] !== $theme['version']) {
                    audit_extension_event($pdo, $uid, 'theme', 'updated', 'default', $theme['version'],
                        'admin.update.core', $operation, ['previous_version' => $row['version'], 'package_source' => 'core']);
                }
            }
            audit_log_record($pdo, [
                'provider' => 'core',
                'operation_id' => $operation,
                'event_key' => $reinstall ? 'cms.reinstalled' : 'cms.updated',
                'actor_user_id' => $uid,
                'resource_type' => 'cms',
                'resource_id' => 'core',
                'resource_label' => 'Jyavani CMS',
                'source' => $reinstall ? 'admin.update.reinstall' : 'admin.update.update_apply',
                'changes' => audit_log_changes(['version' => $from], ['version' => $manifest['version']]),
                'metadata' => $metadata + ['from_version' => $from, 'to_version' => $manifest['version']],
            ]);
            if (!$pdo->commit()) throw new RuntimeException('Core update commit failed.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    };
}

// --- Helper: apply update from zip ---
function _apply_cms_update_from_zip(string $zipPath, array $remoteManifest, string $currentVer, string $progressToken = '', ?callable $finalize = null): array {
    $projectRoot = realpath(dirname(DASH_PATH)) ?: dirname(DASH_PATH);
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return _cms_update_failure($progressToken, __('Failed to open ZIP package.'));
    }
    $archiveValidation = package_archive_validate($zip);
    if (!$archiveValidation['success']) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Update package archive is unsafe or exceeds resource limits.'));
    }
    if ($progressToken !== '') {
        _cms_write_progress($progressToken, 15, __('Validating update package…'), false, null, 'validate', true);
        _cms_update_checkpoint($progressToken, $zip);
    }

    $totalFiles = $zip->numFiles;
    if ($totalFiles === 0) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Update package is empty.'));
    }

    try {
        $remoteManifest = cms_manifest_validate(_cms_core_package_manifest($remoteManifest), 'update package manifest');
    } catch (Throwable $error) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Update package manifest is missing or invalid.'));
    }
    if (version_compare((string)$remoteManifest['version'], $currentVer, '<')) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Update package cannot downgrade the installed Core version.'));
    }
    $remoteFiles = $remoteManifest['files'];
    $preservePatterns = _get_preserve_patterns();
    if ($remoteFiles === null || $remoteFiles === []) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Update package manifest is missing or invalid.'));
    }

    foreach ($remoteFiles as $filename => $expectedHash) {
        _cms_update_checkpoint($progressToken, $zip);
        if (!is_string($filename) || _cms_safe_relative_path($filename) !== $filename
            || $filename === 'tools/cms-manifest.json'
            || !is_string($expectedHash) || $expectedHash !== strtolower(trim($expectedHash))
            || !preg_match('/^[a-f0-9]{64}$/', $expectedHash)) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Update package manifest contains an invalid path or hash.'));
        }
        $remoteFiles[$filename] = strtolower(trim($expectedHash));
    }

    // Validate every archive entry and every managed hash before mutating disk.
    $seenEntries = [];
    $verifiedFiles = [];
    for ($i = 0; $i < $totalFiles; $i++) {
        _cms_update_checkpoint($progressToken, $zip);
        $entry = $zip->getNameIndex($i);
        if ($entry === false) continue;
        if (_cms_zip_entry_is_symlink($zip, $i)) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Update package contains a symbolic link.'));
        }
        $isDirectory = str_ends_with($entry, '/');
        $filename = _cms_safe_relative_path($entry);
        if ($filename === null) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Update package contains an invalid file path.'));
        }
        if ($isDirectory) continue;
        if (isset($seenEntries[$filename])) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Update package contains duplicate files.'));
        }
        $seenEntries[$filename] = true;

        if (!isset($remoteFiles[$filename])) continue;
        $contents = $zip->getFromIndex($i);
        if ($contents === false || !hash_equals($remoteFiles[$filename], hash('sha256', $contents))) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Update package integrity verification failed:') . ' ' . $filename);
        }
        $verifiedFiles[$filename] = $i;
    }

    foreach ($remoteFiles as $filename => $_expectedHash) {
        _cms_update_checkpoint($progressToken, $zip);
        if (!isset($verifiedFiles[$filename])) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Update package is missing:') . ' ' . $filename);
        }
    }

    try {
        $embeddedManifest = null;
        $packageVersion = _cms_validate_core_package_metadata($zip, $remoteManifest, $embeddedManifest);
        if ($embeddedManifest !== null) {
            $remoteManifest = $embeddedManifest;
            $remoteFiles = $remoteManifest['files'];
        }
    } catch (Throwable $error) {
        $zip->close();
        return _cms_update_failure($progressToken, $error->getMessage());
    }

    try {
        $localManifest = _get_local_manifest();
    } catch (Throwable $error) {
        $zip->close();
        return _cms_update_failure($progressToken, $error->getMessage());
    }
    $localFiles = is_array($localManifest['files'] ?? null) ? $localManifest['files'] : [];
    foreach ($localFiles as $filename => $_hash) {
        _cms_update_checkpoint($progressToken, $zip);
        if (!is_string($filename) || _cms_safe_relative_path($filename) !== $filename) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Local manifest contains an invalid path.'));
        }
    }

    $changed = [];
    $obsolete = [];
    $writeErrors = [];
    foreach ($remoteFiles as $filename => $remoteHash) {
        _cms_update_checkpoint($progressToken, $zip);
        if (_cms_is_preserved($filename, $preservePatterns)) continue;
        $targetPath = _cms_target_path($filename, $projectRoot);
        if ($targetPath === null) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Unsafe update target:') . ' ' . $filename);
        }
        if (is_file($targetPath) && hash_equals($remoteHash, (string)hash_file('sha256', $targetPath))) continue;
        $changed[$filename] = $targetPath;
    }
    foreach ($localFiles as $filename => $_hash) {
        _cms_update_checkpoint($progressToken, $zip);
        if (isset($remoteFiles[$filename]) || _cms_is_preserved($filename, $preservePatterns)) continue;
        $targetPath = _cms_target_path($filename, $projectRoot);
        if ($targetPath === null) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Unsafe obsolete target:') . ' ' . $filename);
        }
        if (is_file($targetPath)) $obsolete[$filename] = $targetPath;
    }

    $manifestLogicalPath = 'tools/cms-manifest.json';
    $manifestPath = _cms_target_path($manifestLogicalPath, $projectRoot);
    if ($manifestPath === null) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Unsafe update target:') . ' ' . $manifestLogicalPath);
    }

    $versionContents = null;
    if (!isset($remoteFiles['version.json'])) {
        $newVersion = [
            'name' => $remoteManifest['name'] ?? 'Jyavani CMS',
            'version' => $remoteManifest['version'] ?? $currentVer,
            'build' => $remoteManifest['build'] ?? date('Y-m-d'),
            'edition' => $remoteManifest['edition'] ?? 'Phoenix',
            'php_required' => $remoteManifest['php_required'] ?? '8.1',
            'mysql_required' => $remoteManifest['mysql_required'] ?? '5.7',
        ];
        if ($packageVersion !== null) $newVersion = array_merge($newVersion, $packageVersion);
        try {
            $versionContents = json_encode($newVersion, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } catch (JsonException $error) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Failed to encode version.json:') . ' ' . $error->getMessage());
        }
        $versionPath = _cms_target_path('version.json', $projectRoot);
        if ($versionPath === null) {
            $zip->close();
            return _cms_update_failure($progressToken, __('Unsafe update target:') . ' version.json');
        }
        if (!is_file($versionPath) || !hash_equals(hash('sha256', $versionContents), (string)hash_file('sha256', $versionPath))) {
            $changed['version.json'] = $versionPath;
        }
    }

    foreach ($changed + $obsolete + [$manifestLogicalPath => $manifestPath] as $filename => $targetPath) {
        _cms_update_checkpoint($progressToken, $zip);
        $issue = _cms_write_issue($filename, $targetPath, isset($obsolete[$filename]));
        if ($issue !== null) $writeErrors[] = $issue;
    }
    if ($writeErrors) {
        $zip->close();
        return _cms_update_failure($progressToken, $writeErrors[0]);
    }

    $backupDir = _cms_new_backup_dir($projectRoot);
    $backupLogicalPath = ltrim(substr($backupDir, strlen($projectRoot)), '/\\');
    if (_cms_target_path($backupLogicalPath, $projectRoot) !== $backupDir) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Unsafe backup directory.'));
    }
    if ($progressToken !== '') {
        update_operation_enter_critical($progressToken, 30, 'backup', __('Backing up existing files…'));
    }
    if (!@mkdir($backupDir, runtime_private_mode(02770)) || !runtime_private_directory($backupDir, false)) {
        $zip->close();
        return _cms_update_failure($progressToken, __('Failed to create backup directory.'));
    }

    $processable = max(1, count($changed));
    $updated = 0;
    $backedUp = 0;
    $errors = [];
    $backupFiles = [];
    $createdFiles = [];
    $processedIndex = 0;

    foreach ($changed as $filename => $targetPath) {
        $processedIndex++;
        $backupCount = count($backupFiles);
        if (!_cms_track_target($filename, $targetPath, $backupDir, $backupFiles, $createdFiles)) {
            $errors[] = __('Failed to back up:') . ' ' . $filename;
            break;
        }
        if (count($backupFiles) > $backupCount) $backedUp++;
        $targetParent = dirname($targetPath);
        if (!is_dir($targetParent) && !_cms_create_target_directory($targetParent)) {
            $errors[] = __('Failed to create directory:') . ' ' . $filename;
            break;
        }
        if (_cms_target_path($filename, $projectRoot) !== $targetPath) {
            $errors[] = __('Unsafe update target:') . ' ' . $filename;
            break;
        }
        $contents = $filename === 'version.json' && !isset($remoteFiles['version.json'])
            ? $versionContents
            : $zip->getFromIndex($verifiedFiles[$filename]);
        if (!is_string($contents) || !_cms_atomic_replace_file($targetPath, $contents)) {
            $errors[] = __('Failed to write:') . ' ' . $filename;
            break;
        } else {
            $updated++;
        }
        if ($progressToken !== '' && $processable > 0) {
            $pct = 30 + (int)round(($processedIndex / $processable) * 50);
            if ($pct > 80) $pct = 80;
            if ($processedIndex % max(1, intdiv($processable, 20)) === 0 || $processedIndex === $processable) {
                _cms_write_progress($progressToken, $pct,
                    sprintf(__('Processing: %s (%d/%d)'), basename($filename), $processedIndex, $processable), false, null, 'write', false);
            }
        }
    }
    $zip->close();

    if ($errors) {
        $rollbackErrors = _cms_rollback_files($backupFiles, $createdFiles, $projectRoot);
        $message = __('Update failed. Existing files were restored.') . ' ' . implode('; ', array_slice($errors, 0, 5));
        if ($rollbackErrors) $message .= ' ' . __('Rollback incomplete:') . ' ' . implode(', ', array_slice($rollbackErrors, 0, 5));
        return _cms_update_failure($progressToken, $message);
    }

    $deleted = 0;
    $obsoleteIndex = 0;
    foreach ($obsolete as $filename => $targetPath) {
        $backupCount = count($backupFiles);
        if (!_cms_track_target($filename, $targetPath, $backupDir, $backupFiles, $createdFiles)) {
            $errors[] = __('Failed to back up:') . ' ' . $filename;
            break;
        }
        if (count($backupFiles) > $backupCount) $backedUp++;
        if (_cms_target_path($filename, $projectRoot) !== $targetPath || !@unlink($targetPath)) {
            $errors[] = __('Failed to remove obsolete file:') . ' ' . $filename;
            break;
        }
        $deleted++;
        $obsoleteIndex++;
        if ($progressToken !== '' && $obsolete !== []) {
            $pct = 80 + (int)round(($obsoleteIndex / count($obsolete)) * 8);
            _cms_write_progress($progressToken, min(88, $pct), __('Removing obsolete files…'), false, null, 'remove-obsolete', false);
        }
    }

    if ($errors) {
        $rollbackErrors = _cms_rollback_files($backupFiles, $createdFiles, $projectRoot);
        $message = __('Update failed. Existing files were restored.') . ' ' . implode('; ', array_slice($errors, 0, 5));
        if ($rollbackErrors) $message .= ' ' . __('Rollback incomplete:') . ' ' . implode(', ', array_slice($rollbackErrors, 0, 5));
        return _cms_update_failure($progressToken, $message);
    }

    if ($progressToken !== '') {
        _cms_write_progress($progressToken, 92, __('Verifying installed files…'), false, null, 'verify', false);
    }

    foreach ($remoteFiles as $filename => $expectedHash) {
        if (_cms_is_preserved($filename, $preservePatterns)) continue;
        $targetPath = _cms_target_path($filename, $projectRoot);
        if ($targetPath === null || !is_file($targetPath)
            || !hash_equals((string)$expectedHash, (string)hash_file('sha256', $targetPath))) {
            $errors[] = __('Final file verification failed:') . ' ' . $filename;
            break;
        }
    }

    if ($errors) {
        $rollbackErrors = _cms_rollback_files($backupFiles, $createdFiles, $projectRoot);
        $message = __('Update failed. Existing files were restored.') . ' ' . implode('; ', array_slice($errors, 0, 5));
        if ($rollbackErrors) $message .= ' ' . __('Rollback incomplete:') . ' ' . implode(', ', array_slice($rollbackErrors, 0, 5));
        return _cms_update_failure($progressToken, $message);
    }

    if ($progressToken !== '') _cms_write_progress($progressToken, 96, __('Installing verified manifest…'), false, null, 'manifest', false);
    try {
        $manifestContents = json_encode($remoteManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    } catch (JsonException $error) {
        $errors[] = __('Failed to encode update manifest:') . ' ' . $error->getMessage();
        $manifestContents = '';
    }
    if (!$errors) {
        $backupCount = count($backupFiles);
        if (!_cms_track_target($manifestLogicalPath, $manifestPath, $backupDir, $backupFiles, $createdFiles)) {
            $errors[] = __('Failed to back up:') . ' ' . $manifestLogicalPath;
        } else {
            if (count($backupFiles) > $backupCount) $backedUp++;
            if (_cms_target_path($manifestLogicalPath, $projectRoot) !== $manifestPath
                || !_cms_atomic_replace_file($manifestPath, $manifestContents)) {
                $errors[] = __('Failed to install local manifest.');
            }
        }
    }

    if ($errors) {
        $rollbackErrors = _cms_rollback_files($backupFiles, $createdFiles, $projectRoot);
        $message = __('Update failed. Existing files were restored.') . ' ' . implode('; ', array_slice($errors, 0, 5));
        if ($rollbackErrors) $message .= ' ' . __('Rollback incomplete:') . ' ' . implode(', ', array_slice($rollbackErrors, 0, 5));
        return _cms_update_failure($progressToken, $message);
    }

    try {
        if ($progressToken !== '') {
            _cms_write_progress($progressToken, 98, __('Finalizing…'), false, null, 'finalize', false);
        }
        if ($finalize !== null) $finalize($currentVer, $remoteManifest, $updated, $deleted);
    } catch (Throwable $error) {
        error_log('[core-update-finalize] ' . $error->getMessage());
        $rollbackErrors = _cms_rollback_files($backupFiles, $createdFiles, $projectRoot);
        $message = $rollbackErrors
            ? __('Rollback incomplete:') . ' ' . implode(', ', array_slice($rollbackErrors, 0, 5))
            : __('Update failed. Existing files were restored.');
        return _cms_update_failure($progressToken, $message);
    }

    $msg = __('Update complete:') . ' ' . $updated . ' ' . __('files updated') . ', ' . $backedUp . ' ' . __('files backed up') . '.';
    if ($deleted > 0) {
        $msg .= ' ' . $deleted . ' ' . __('obsolete files removed') . '.';
    }
    $msg .= ' Backup: ' . basename($backupDir);

    if ($progressToken !== '') {
        _cms_write_progress($progressToken, 100, __('Complete!'), true, null, 'complete', false);
    }

    return ['success' => true, 'message' => $msg];
}

// Report logical paths only, including the existing ancestor needed for new directories.
function _cms_write_issue(string $name, string $path, bool $remove = false): ?string {
    $parent = dirname($path);
    $label = dirname($name);
    while (!is_dir($parent) && dirname($parent) !== $parent) {
        $parent = dirname($parent);
        $label = dirname($label);
    }
    if (!is_writable($parent) || (DIRECTORY_SEPARATOR === '/' && !is_executable($parent))) {
        return sprintf(__('PHP cannot write to directory %s (needed for %s).'), $label === '.' ? './' : $label . '/', $name);
    }
    if (is_link($path) || (file_exists($path) && (!is_file($path) || (!$remove && !_cms_atomic_replace_ready($path))))) {
        return sprintf(__('Cannot replace %s in %s. Check directory permissions and file group.'), $name, dirname($name) . '/');
    }
    return null;
}

function _cms_preflight(string $root, array $files, string $token): ?string {
    $preserve = _get_preserve_patterns();
    $required = ['VERSION' => null, 'version.json' => null, 'tools/cms-manifest.json' => null];
    $count = 0;
    foreach ($required + $files as $name => $hash) {
        if ($count++ % 32 === 0) _cms_update_checkpoint($token);
        if (!is_string($name) || (!array_key_exists($name, $required) && _cms_is_preserved($name, $preserve))) continue;
        $path = _cms_target_path($name, $root);
        if ($path === null) return __('Unsafe update target:') . ' ' . $name;
        if (is_string($hash) && is_file($path) && hash_equals($hash, (string)@hash_file('sha256', $path))) continue;
        $issue = _cms_write_issue($name, $path);
        if ($issue !== null) return $issue;
    }
    return null;
}

// --- Helper: remote download + apply ---
function _apply_cms_update(array $remoteManifest, string $baseUrl, string $currentVer, string $progressToken = '', ?callable $finalize = null): array {
    $projectRoot = dirname(DASH_PATH);

    try {
        if (!hash_equals(UpdateStatusController::officialCoreUrl(), $baseUrl)) {
            throw new RuntimeException(__('Core update source is not official.'));
        }
        $remoteManifest = UpdateStatusController::validateOfficialCoreMetadata($remoteManifest);
        $files = $remoteManifest['files'] ?? [];
        $issue = _cms_preflight($projectRoot, is_array($files) ? $files : [], $progressToken);
        if ($issue !== null) return _cms_update_failure($progressToken, $issue);
        $downloadUrl = $remoteManifest['download_url'];

        if ($progressToken !== '') _cms_write_progress($progressToken, 0, __('Downloading update package…'), false, null, 'download', true);
        $lastDownloadProgress = -1;
        $lastCancellationCheck = 0.0;
        $downloadCancelled = false;
        $tmpZip = package_download($downloadUrl, 'cms-update-', 'JyavaniCMS-Update/' . $currentVer,
            static function (int $downloaded, int $total) use ($progressToken, &$lastDownloadProgress, &$lastCancellationCheck, &$downloadCancelled): bool {
                if ($progressToken !== '' && $total > 0) {
                    $percentage = (int)floor(15 * min(1, $downloaded / $total));
                    if ($percentage > $lastDownloadProgress) {
                        _cms_write_progress($progressToken, $percentage, __('Downloading update package…'), false, null, 'download', true);
                        $lastDownloadProgress = $percentage;
                    }
                }
                $now = microtime(true);
                if ($progressToken !== '' && $now - $lastCancellationCheck >= 0.25) {
                    $downloadCancelled = update_operation_cancellation_requested($progressToken);
                    $lastCancellationCheck = $now;
                }
                return !$downloadCancelled;
            }, false);
        _cms_update_checkpoint($progressToken);
        if ($tmpZip === null) {
            $diagnostic = package_download_last_error_code();
            $message = __('Failed to download update package.');
            if ($diagnostic !== '' && $diagnostic !== 'cancelled') $message .= ' [download:' . $diagnostic . ']';
            return _cms_update_failure($progressToken, $message);
        }

        $expectedPackageHash = strtolower(trim((string)($remoteManifest['package_sha256'] ?? '')));
        if ($expectedPackageHash !== '' && (!preg_match('/^[a-f0-9]{64}$/', $expectedPackageHash)
            || !hash_equals($expectedPackageHash, (string)hash_file('sha256', $tmpZip)))) {
            @unlink($tmpZip);
            return _cms_update_failure($progressToken, __('Package checksum verification failed.'));
        }

        if ($progressToken !== '') {
            _cms_write_progress($progressToken, 15, __('Download complete. Validating…'), false, null, 'validate', true);
        }

        $result = _apply_cms_update_from_zip($tmpZip, _cms_core_package_manifest($remoteManifest), $currentVer, $progressToken, $finalize);
        @unlink($tmpZip);
        return $result;

    } catch (UpdateOperationCancelled $e) {
        if (isset($tmpZip) && is_string($tmpZip)) @unlink($tmpZip);
        if ($progressToken !== '') update_operation_mark_cancelled($progressToken, __('Update cancelled.'));
        return ['success' => false, 'cancelled' => true, 'message' => __('Update cancelled.')];
    } catch (Throwable $e) {
        if ($progressToken !== '') {
            _cms_write_progress($progressToken, 0, __('Error.'), true, $e->getMessage(), 'failed', false);
        }
        return ['success' => false, 'message' => 'Error: ' . $e->getMessage()];
    }
}
