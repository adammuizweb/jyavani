<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$fixture = sys_get_temp_dir() . '/jy-site-health-' . bin2hex(random_bytes(6));
$removeTree = static function (string $path) use (&$removeTree): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) $removeTree($entry->getPathname());
    @rmdir($path);
};
    foreach (['cfg/var', 'app', 'tools', 'public/views/themes/default', 'public/views/themes/store-theme', 'public/views/themes/wrong-theme', 'public/views/themes/missing-theme', 'public/views/themes/local-deployment-theme', 'public/static/img/2026', 'public/static/plugins/store-plugin/generated', 'plugins/local-plugin', 'plugins/local-deployment-plugin', 'plugins/store-plugin/assets', 'plugins/invalid-store-plugin', 'plugins/malformed-plugin', 'plugins/.backup-local-plugin', 'private_files/media/2026'] as $directory) {
    if (!is_dir($fixture . '/' . $directory) && !mkdir($fixture . '/' . $directory, 0755, true)) throw new RuntimeException('Unable to create fixture.');
}
define('BACKEND_PATH', $fixture . '/cfg');
require_once $root . '/cfg/helpers/update_operation.php';
require_once $root . '/cfg/helpers/theme_helper.php';
require_once $root . '/cfg/helpers/site_health.php';

$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

try {
    $runtimeBelowFloor = site_health_runtime_assessment('8.4.27', 'fpm-fcgi', '2026-12-18');
    $runtimeAtFloor = site_health_runtime_assessment('8.4.29', 'fpm-fcgi', '2026-12-18');
    $runtimeLastSupportedDay = site_health_runtime_assessment('8.2.37', 'fpm-fcgi', '2026-12-31');
    $runtimeAfterSupport = site_health_runtime_assessment('8.2.37', 'fpm-fcgi', '2027-01-01');
    $check($runtimeBelowFloor['status'] === 'update_required'
        && $runtimeBelowFloor['upstream_fixed_version'] === '8.4.29'
        && count(array_unique($runtimeBelowFloor['advisories'])) === 15
        && in_array('CVE-2026-150690', $runtimeBelowFloor['advisories'], true),
        'PHP runtime assessment identifies a version below its branch-specific upstream advisory floor');
    foreach (['8.2.36'=>'8.2.37','8.3.37'=>'8.3.38','8.4.28'=>'8.4.29','8.5.13'=>'8.5.14','8.6.0'=>'8.6.1'] as $previous=>$fixed) {
        $below = site_health_runtime_assessment($previous, 'fpm-fcgi', '2026-12-18');
        $check($below['status'] === 'update_required' && $below['upstream_fixed_version'] === $fixed
            && site_health_runtime_assessment($fixed, 'fpm-fcgi', '2026-12-18')['status'] === 'meets_floor',
            "December PHP security release boundary: $previous to $fixed");
    }
    $oldSummary = ['status'=>'modified', 'components'=>['runtime'=>$runtimeBelowFloor]];
    $live = site_health_live_summary($oldSummary);
    $check(site_health_live_summary(null)['components']['runtime'] === site_health_runtime_assessment()
        && $live['components']['runtime'] === site_health_runtime_assessment()
        && $oldSummary['components']['runtime'] === $runtimeBelowFloor && $live['status'] === 'modified',
        'live dashboard assessment works before a scan and does not rewrite persisted scan results');
    $check($runtimeAtFloor['status'] === 'meets_floor' && $runtimeAtFloor['reason'] === 'meets_advisory_floor',
        'PHP runtime assessment accepts the exact upstream advisory floor without claiming general security');
    $check($runtimeLastSupportedDay['status'] === 'meets_floor' && $runtimeAfterSupport['status'] === 'unsupported',
        'PHP runtime assessment treats the documented support end date as inclusive and fails closed afterward');
    $check(site_health_runtime_assessment('8.1.99', 'fpm-fcgi', '2026-10-21')['status'] === 'unsupported'
        && site_health_runtime_assessment('8.7.0', 'fpm-fcgi', '2026-12-18')['status'] === 'unknown'
        && site_health_runtime_assessment('8.4.29-RC1', 'fpm-fcgi', '2026-12-18')['status'] === 'unknown',
        'unsupported, future, and non-release PHP versions are assessed conservatively');
    $check(site_health_presentation_status(['status' => 'clean', 'components' => ['runtime' => $runtimeBelowFloor]]) === 'update_required'
        && site_health_presentation_status(['status' => 'modified', 'components' => ['runtime' => $runtimeBelowFloor]]) === 'modified'
        && site_health_presentation_status(['status' => 'clean', 'components' => ['runtime' => $runtimeAtFloor]]) === 'clean',
        'primary Site Health presentation surfaces runtime action without conflating it with stronger file-integrity findings');

    file_put_contents($fixture . '/version.json', json_encode(['version' => '2.3.194'], JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/app/core.php', "<?php\nreturn true;\n");
    file_put_contents($fixture . '/public/index.php', "<?php\n");
    file_put_contents($fixture . '/public/views/themes/default/theme.json', '{}');
    $coreFiles = [];
    foreach (['version.json', 'app/core.php', 'public/index.php', 'public/views/themes/default/theme.json'] as $logical) {
        $coreFiles[$logical] = hash_file('sha256', $fixture . '/' . $logical);
    }
    $manifest = ['version' => '2.3.194', 'total_files' => count($coreFiles), 'files' => $coreFiles];
    file_put_contents($fixture . '/tools/cms-manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/plugins/local-plugin/plugin.json', json_encode([
        'name' => 'local-plugin', 'version' => '1.0.0',
        'plugin_uri' => 'https://jyavani.com/plugin/local-plugin/',
        'release_manifest_url' => 'https://localhost/plugin-manifest.json',
    ], JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/plugins/local-plugin/plugin.php', '<?php');
    file_put_contents($fixture . '/plugins/local-deployment-plugin/plugin.json', json_encode([
        'name' => 'Local Deployment Plugin', 'version' => '4.5.6',
    ], JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/plugins/local-deployment-plugin/plugin.php', '<?php return true;');
    $storePluginData = [
        'name' => 'Store Plugin',
        'version' => '1.2.3',
        'store' => ['url' => 'https://jyavani.com/plugin-store/', 'slug' => 'store-plugin'],
        'static' => ['copy' => [['from' => 'assets/app.js', 'to' => 'static/plugins/store-plugin/app.js']]],
        'site_health' => ['generated_public_image_directories' => ['static/plugins/store-plugin/generated']],
    ];
    file_put_contents($fixture . '/plugins/store-plugin/plugin.json', json_encode($storePluginData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/plugins/store-plugin/plugin.php', '<?php return true;');
    file_put_contents($fixture . '/plugins/store-plugin/assets/app.js', 'window.storePlugin=true;');
    file_put_contents($fixture . '/public/static/plugins/store-plugin/app.js', 'window.storePlugin=true;');
    file_put_contents($fixture . '/public/static/plugins/store-plugin/generated/icon.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    file_put_contents($fixture . '/plugins/invalid-store-plugin/plugin.json', json_encode([
        'name' => 'Invalid Store Plugin', 'version' => '2.1.0',
        'store' => ['url' => 'https://jyavani.org/plugin-store', 'slug' => 'Invalid Slug'],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/plugins/invalid-store-plugin/plugin.php', '<?php return true;');
    file_put_contents($fixture . '/plugins/malformed-plugin/plugin.json', '{not-json');
    file_put_contents($fixture . '/plugins/malformed-plugin/plugin.php', '<?php return true;');
    file_put_contents($fixture . '/plugins/.backup-local-plugin/plugin.json', json_encode(['name' => 'Local Plugin', 'version' => '0.9.0'], JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/plugins/.backup-local-plugin/plugin.php', '<?php');
    file_put_contents($fixture . '/public/views/themes/store-theme/theme.json', json_encode([
        'name' => 'Store Theme', 'version' => '2.0.0', 'store' => ['url' => 'https://example.test/themes/', 'slug' => 'store-theme'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/public/views/themes/store-theme/index.php', '<?php');
    file_put_contents($fixture . '/public/views/themes/local-deployment-theme/theme.json', json_encode([
        'name' => 'Local Deployment Theme', 'version' => '7.8.9',
    ], JSON_THROW_ON_ERROR));
    file_put_contents($fixture . '/public/views/themes/local-deployment-theme/index.php', '<?php return true;');
    foreach (['wrong-theme', 'missing-theme'] as $canonicalTheme) {
        file_put_contents($fixture . '/public/views/themes/' . $canonicalTheme . '/theme.json', json_encode([
            'name' => ucfirst(str_replace('-', ' ', $canonicalTheme)), 'version' => '3.0.0',
            'store' => ['url' => 'https://jyavani.org/theme-store', 'slug' => $canonicalTheme],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($fixture . '/public/views/themes/' . $canonicalTheme . '/index.php', '<?php');
    }
    file_put_contents($fixture . '/private_files/media/2026/photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

    $provider = static fn(string $url, string $version): array => $manifest;
    $releaseManifest = static function (string $type, string $slug, string $version, string $directory): array {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        $prefixLength = strlen(rtrim($directory, '/')) + 1;
        foreach ($iterator as $entry) {
            if ($entry->isFile() && !$entry->isLink()) {
                $files[str_replace('\\', '/', substr($entry->getPathname(), $prefixLength))] = hash_file('sha256', $entry->getPathname());
            }
        }
        ksort($files, SORT_STRING);
        return [
            'schema_version' => 1, 'type' => $type, 'name' => $slug, 'version' => $version,
            'package_sha256' => str_repeat('a', 64), 'zip_size' => 1234,
            'total_files' => count($files), 'files' => $files,
        ];
    };
    $pluginRelease = $releaseManifest('plugin', 'store-plugin', '1.2.3', $fixture . '/plugins/store-plugin');
    $legacyPluginRelease = $releaseManifest('plugin', 'local-plugin', '1.0.0', $fixture . '/plugins/local-plugin');
    $deploymentComponents = [];
    foreach ([
        ['plugin', 'local-deployment-plugin', '4.5.6', $fixture . '/plugins/local-deployment-plugin'],
        ['plugin', 'store-plugin', '1.2.3', $fixture . '/plugins/store-plugin'],
        ['plugin', 'invalid-store-plugin', '2.1.0', $fixture . '/plugins/invalid-store-plugin'],
        ['theme', 'local-deployment-theme', '7.8.9', $fixture . '/public/views/themes/local-deployment-theme'],
    ] as [$deploymentType, $deploymentFolder, $deploymentVersion, $deploymentDirectory]) {
        $component = $releaseManifest($deploymentType, $deploymentFolder, $deploymentVersion, $deploymentDirectory);
        $deploymentComponents[] = [
            'type' => $deploymentType,
            'folder' => $deploymentFolder,
            'version' => $deploymentVersion,
            'total_files' => $component['total_files'],
            'files' => $deploymentFolder === 'store-plugin' ? ['not-the-store-tree.php' => str_repeat('f', 64)] : $component['files'],
        ];
        if ($deploymentFolder === 'store-plugin') $deploymentComponents[array_key_last($deploymentComponents)]['total_files'] = 1;
    }
    usort($deploymentComponents, static fn(array $left, array $right): int => strcmp(
        $left['type'] . '/' . $left['folder'],
        $right['type'] . '/' . $right['folder']
    ));
    $deploymentPayload = site_health_deployment_manifest_canonical_json([
        'schema' => 1,
        'deployment_id' => 'contract deployment',
        'source_revision' => str_repeat('1', 40),
        'components' => $deploymentComponents,
    ]);
    $deploymentKeypair = sodium_crypto_sign_keypair();
    $deploymentSecretKey = sodium_crypto_sign_secretkey($deploymentKeypair);
    $deploymentPublicKey = sodium_crypto_sign_publickey($deploymentKeypair);
    $deploymentManifestPath = $fixture . '/deployment-extensions.json';
    $writeDeploymentEnvelope = static function (string $signature) use ($deploymentManifestPath, $deploymentPayload): void {
        file_put_contents($deploymentManifestPath, json_encode([
            'schema' => 1, 'algorithm' => 'ed25519', 'payload' => base64_encode($deploymentPayload),
            'signature' => base64_encode($signature),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    };
    $writeDeploymentEnvelope(sodium_crypto_sign_detached(SITE_HEALTH_DEPLOYMENT_MANIFEST_DOMAIN . $deploymentPayload, $deploymentSecretKey));
    $_ENV['SITE_HEALTH_DEPLOYMENT_MANIFEST_PATH'] = $deploymentManifestPath;
    $_ENV['SITE_HEALTH_DEPLOYMENT_PUBLIC_KEY'] = base64_encode($deploymentPublicKey);
    $_ENV['SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION'] = str_repeat('1', 40);
    file_put_contents($fixture . '/plugins/store-plugin/.store.json', json_encode(['source' => 'preserved'], JSON_THROW_ON_ERROR));

    mkdir($fixture . '/plugins/store-plugin/empty-runtime-directory');
    $requestedManifestUrls = [];
    $extensionProvider = static function (string $url, string $type, string $slug, string $version, float $deadline) use (&$requestedManifestUrls, $pluginRelease, $legacyPluginRelease): ?array {
        $requestedManifestUrls[] = $url;
        if ($slug === 'store-plugin') return $pluginRelease;
        if ($slug === 'local-plugin') return $legacyPluginRelease;
        if ($slug === 'wrong-theme') {
            return [
                'schema_version' => 1, 'type' => $type, 'name' => $slug, 'version' => '3.0.1',
                'package_sha256' => str_repeat('b', 64), 'zip_size' => 100,
                'total_files' => 1, 'files' => ['theme.json' => str_repeat('c', 64)],
            ];
        }
        return null;
    };
    $report = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $check($report['components']['runtime'] === site_health_runtime_assessment(PHP_VERSION, PHP_SAPI, gmdate('Y-m-d', $report['started_at'])),
        'full scan records the exact web runtime as an independent assessment component');
    $check($report['components']['core']['status'] === 'clean', 'full scan retains independent clean Core integrity');
    $check($report['components']['extensions']['status'] === 'unverified'
        && $report['components']['extensions']['summary']['total'] === 9, 'plugins and themes retain an unverified component boundary when local or unresolved extensions exist');
    $extensionItemsByFolder = array_column($report['components']['extensions']['items'], null, 'folder');
    $check(($extensionItemsByFolder['store-plugin']['status'] ?? null) === 'clean'
        && ($extensionItemsByFolder['store-plugin']['baseline'] ?? null) === 'canonical_exact_https_store', 'an exact plugin tree, matching static copy, and declared MIME-valid generated image directory are clean');
    file_put_contents($fixture . '/public/static/plugins/store-plugin/generated/shell.php.png', '<?php echo 1;');
    $unsafeGenerated = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $unsafeGeneratedItems = array_column($unsafeGenerated['components']['extensions']['items'], null, 'folder');
    $check(($unsafeGeneratedItems['store-plugin']['status'] ?? null) === 'contaminated'
        && in_array('unsafe_generated_public_image', array_column($unsafeGenerated['components']['extensions']['findings'], 'reason'), true),
        'declared generated image directories still reject executable names and false image bytes');
    unlink($fixture . '/public/static/plugins/store-plugin/generated/shell.php.png');
    $check(site_health_generated_image_directories(['site_health' => ['generated_public_image_directories' => ['static/other/generated']]], 'store-plugin') === null,
        'generated image declarations cannot escape the exact plugin static namespace');
    $check(($extensionItemsByFolder['local-plugin']['status'] ?? null) === 'clean'
        && ($extensionItemsByFolder['local-plugin']['baseline'] ?? null) === 'canonical_exact_https_store'
        && ($extensionItemsByFolder['store-theme']['status'] ?? null) === 'unverified', 'an official legacy plugin URI can resolve an exact Store baseline while noncanonical theme metadata remains unverified');
    $check(($extensionItemsByFolder['local-deployment-plugin']['status'] ?? null) === 'clean'
        && ($extensionItemsByFolder['local-deployment-plugin']['baseline'] ?? null) === 'signed_local_deployment'
        && ($extensionItemsByFolder['local-deployment-plugin']['store_backed'] ?? null) === false
        && ($extensionItemsByFolder['local-deployment-plugin']['reason'] ?? null) === 'signed_deployment_manifest_match'
        && ($extensionItemsByFolder['local-deployment-theme']['status'] ?? null) === 'clean'
        && ($extensionItemsByFolder['local-deployment-theme']['baseline'] ?? null) === 'signed_local_deployment',
        'signed exact-version local plugin and theme trees receive a clean deployment baseline');
    $check(($extensionItemsByFolder['store-plugin']['baseline'] ?? null) === 'canonical_exact_https_store'
        && ($extensionItemsByFolder['store-plugin']['status'] ?? null) === 'clean',
        'a canonical Store baseline takes precedence over a conflicting signed deployment entry');
    $check(($extensionItemsByFolder['invalid-store-plugin']['baseline'] ?? null) === 'none'
        && ($extensionItemsByFolder['invalid-store-plugin']['status'] ?? null) === 'unverified'
        && ($extensionItemsByFolder['invalid-store-plugin']['reason'] ?? null) === 'extension_manifest_invalid',
        'canonical Store metadata with an invalid slug cannot fall back to a signed deployment entry');
    $check(($extensionItemsByFolder['malformed-plugin']['baseline'] ?? null) === 'none'
        && ($extensionItemsByFolder['malformed-plugin']['reason'] ?? null) === 'extension_manifest_invalid',
        'malformed extension metadata preserves the extension_manifest_invalid diagnostic');
    $storeUnavailableProvider = static function (string $url, string $type, string $slug, string $version, float $deadline) use ($extensionProvider): ?array {
        return $slug === 'store-plugin' ? null : $extensionProvider($url, $type, $slug, $version, $deadline);
    };
    $storeFallback = site_health_run($fixture, $fixture . '/public', $provider, $storeUnavailableProvider);
    $storeFallbackItems = array_column($storeFallback['components']['extensions']['items'], null, 'folder');
    $check(($storeFallbackItems['store-plugin']['baseline'] ?? null) === 'none'
        && ($storeFallbackItems['store-plugin']['store_backed'] ?? null) === true
        && ($storeFallbackItems['store-plugin']['status'] ?? null) === 'unverified'
        && ($storeFallbackItems['store-plugin']['reason'] ?? null) === 'store_release_manifest_unavailable',
        'a signed deployment entry cannot replace unavailable canonical Store provenance');

    $writeDeploymentEnvelope(str_repeat("\0", 64));
    $badSignature = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $badSignatureItems = array_column($badSignature['components']['extensions']['items'], null, 'folder');
    $check(($badSignatureItems['local-deployment-plugin']['status'] ?? null) === 'unverified'
        && ($badSignatureItems['local-deployment-plugin']['reason'] ?? null) === 'signed_deployment_manifest_signature_invalid'
        && ($badSignatureItems['store-plugin']['status'] ?? null) === 'clean',
        'a bad deployment signature fails local entries closed without displacing Store trust');
    $writeDeploymentEnvelope(sodium_crypto_sign_detached(SITE_HEALTH_DEPLOYMENT_MANIFEST_DOMAIN . $deploymentPayload, $deploymentSecretKey));

    file_put_contents($fixture . '/plugins/local-deployment-plugin/plugin.php', '<?php return false;');
    $modifiedDeployment = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $modifiedDeploymentItems = array_column($modifiedDeployment['components']['extensions']['items'], null, 'folder');
    $check(($modifiedDeploymentItems['local-deployment-plugin']['status'] ?? null) === 'modified'
        && ($modifiedDeploymentItems['local-deployment-plugin']['baseline'] ?? null) === 'signed_local_deployment',
        'a signed deployment file mismatch retains trusted modified semantics');
    file_put_contents($fixture . '/plugins/local-deployment-plugin/plugin.php', '<?php return true;');
    file_put_contents($fixture . '/plugins/local-deployment-plugin/unexpected.php', '<?php');
    $contaminatedDeployment = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $contaminatedDeploymentItems = array_column($contaminatedDeployment['components']['extensions']['items'], null, 'folder');
    $check(($contaminatedDeploymentItems['local-deployment-plugin']['status'] ?? null) === 'contaminated',
        'an unexpected signed deployment file retains contaminated semantics');
    unlink($fixture . '/plugins/local-deployment-plugin/unexpected.php');
    $check(($extensionItemsByFolder['wrong-theme']['reason'] ?? null) === 'store_release_manifest_invalid'
        && ($extensionItemsByFolder['missing-theme']['reason'] ?? null) === 'store_release_manifest_unavailable', 'wrong and missing exact-version release manifests remain unverified with distinct reasons');
    $check(in_array('https://jyavani.org/plugin-store/store-plugin/releases/1.2.3/manifest.json', $requestedManifestUrls, true)
        && in_array('https://jyavani.org/plugin-store/local-plugin/releases/1.0.0/manifest.json', $requestedManifestUrls, true)
        && in_array('https://jyavani.org/theme-store/wrong-theme/releases/3.0.0/manifest.json', $requestedManifestUrls, true), 'Site Health requests canonical exact-version plugin and theme manifest paths');
    $check(extension_release_manifest_canonical_store('plugin', 'https://jyavani.com/plugin-store')
        && extension_release_manifest_canonical_store('plugin', 'https://jyavani.org/plugin-store/')
        && !extension_release_manifest_canonical_store('plugin', 'http://jyavani.com/plugin-store')
        && !extension_release_manifest_canonical_store('plugin', 'https://jyavani.com.example/plugin-store')
        && !extension_release_manifest_canonical_store('plugin', 'https://jyavani.com/plugin-store?redirect=1')
        && !extension_release_manifest_official_plugin_uri('https://jyavani.com:443/plugin/example/')
        && !extension_release_manifest_official_plugin_uri('https://jyavani.com.example/plugin/example/'),
        'legacy plugin identifiers accept only the official HTTPS origins and paths');
    $check(extension_release_manifest_official_plugin_uri('https://jyavani.org/plugin/example/')
        && !extension_release_manifest_official_plugin_uri('http://jyavani.org/plugin/example/')
        && !extension_release_manifest_official_plugin_uri('https://user@jyavani.org/plugin/example/')
        && !extension_release_manifest_official_plugin_uri('https://example.com/plugin/example/'), 'legacy plugin provenance accepts only a strict official HTTPS listing URL');
    $unsortedManifest = $pluginRelease;
    $unsortedManifest['files'] = array_reverse($unsortedManifest['files'], true);
    try {
        extension_release_manifest_validate($unsortedManifest, 'plugin', 'store-plugin', '1.2.3');
        $unsortedRejected = false;
    } catch (RuntimeException $error) {
        $unsortedRejected = true;
    }
    $check($unsortedRejected, 'release manifests require the exact field contract and a sorted safe extension-relative file map');
    $collisionManifest = $pluginRelease;
    $collisionManifest['files'] = ['Code.php' => str_repeat('d', 64), 'code.php' => str_repeat('e', 64)];
    $collisionManifest['total_files'] = 2;
    try {
        extension_release_manifest_validate($collisionManifest, 'plugin', 'store-plugin', '1.2.3');
        $collisionRejected = false;
    } catch (RuntimeException $error) {
        $collisionRejected = true;
    }
    $check($collisionRejected, 'release manifests reject case-insensitive path collisions');
    $gitManifest = $pluginRelease;
    $gitManifest['files'] = ['.git/config' => str_repeat('f', 64)];
    $gitManifest['total_files'] = 1;
    try {
        extension_release_manifest_validate($gitManifest, 'plugin', 'store-plugin', '1.2.3');
        $gitRejected = false;
    } catch (RuntimeException $error) {
        $gitRejected = true;
    }
    $check($gitRejected, 'release manifests cannot make .git content trusted');
    $check(!in_array('.backup-local-plugin', array_column($report['components']['extensions']['items'], 'folder'), true), 'hidden plugin backups are excluded from installed extension inventory');
    $check($report['components']['content']['status'] === 'scanned'
        && $report['components']['content']['files_scanned'] === 1, 'safe site-owned content receives a completed safety scan');
    $check($report['status'] === 'unverified', 'overall state preserves the unverified extension boundary');

    file_put_contents($fixture . '/plugins/store-plugin/.STORE.JSON', '{}');
    $caseVariantMetadata = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $caseVariantItems = array_column($caseVariantMetadata['components']['extensions']['items'], null, 'folder');
    $check(($caseVariantItems['store-plugin']['status'] ?? null) === 'contaminated', 'only the exact updater-preserved .store.json filename is exempt from release identity');
    unlink($fixture . '/plugins/store-plugin/.STORE.JSON');

    file_put_contents($fixture . '/plugins/store-plugin/.store.json', '{invalid');
    $invalidMetadata = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $invalidMetadataItems = array_column($invalidMetadata['components']['extensions']['items'], null, 'folder');
    $check(($invalidMetadataItems['store-plugin']['status'] ?? null) === 'unverified', 'invalid updater-preserved Store metadata prevents a clean result');
    file_put_contents($fixture . '/plugins/store-plugin/.store.json', str_repeat('x', SITE_HEALTH_STORE_METADATA_MAX_BYTES + 1));
    $oversizedMetadata = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $oversizedMetadataItems = array_column($oversizedMetadata['components']['extensions']['items'], null, 'folder');
    $check(($oversizedMetadataItems['store-plugin']['status'] ?? null) === 'unverified', 'unreadable or oversized updater-preserved Store metadata prevents a clean result');
    unlink($fixture . '/plugins/store-plugin/.store.json');
    symlink($fixture . '/app/core.php', $fixture . '/plugins/store-plugin/.store.json');
    $unsafeMetadata = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $unsafeMetadataItems = array_column($unsafeMetadata['components']['extensions']['items'], null, 'folder');
    $check(($unsafeMetadataItems['store-plugin']['status'] ?? null) === 'contaminated', 'symlinked updater-preserved Store metadata is contaminated');
    unlink($fixture . '/plugins/store-plugin/.store.json');
    file_put_contents($fixture . '/plugins/store-plugin/.store.json', json_encode(['source' => 'preserved'], JSON_THROW_ON_ERROR));

    mkdir($fixture . '/plugins/store-plugin/.git');
    $gitTree = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $gitTreeItems = array_column($gitTree['components']['extensions']['items'], null, 'folder');
    $check(($gitTreeItems['store-plugin']['status'] ?? null) === 'contaminated', 'an empty .git directory cannot be clean Store content');
    rmdir($fixture . '/plugins/store-plugin/.git');

    symlink($fixture . '/plugins/store-plugin', $fixture . '/unsafe-extension-root');
    $rootEntries = 100;
    $rootBytes = 1024 * 1024;
    $unsafeTrustedRoot = site_health_scan_extension_tree(
        $fixture . '/unsafe-extension-root', 'plugins/store-plugin', $pluginRelease,
        microtime(true) + 1.0, $rootEntries, $rootBytes
    );
    $check(($unsafeTrustedRoot['summary']['contaminated'] ?? 0) === 1, 'trusted extension scanning rejects an unsafe root before constructing its recursive iterator');
    unlink($fixture . '/unsafe-extension-root');

    file_put_contents($fixture . '/plugins/store-plugin/plugin.php', '<?php return false;');
    $modifiedExtension = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $modifiedItems = array_column($modifiedExtension['components']['extensions']['items'], null, 'folder');
    $check(($modifiedItems['store-plugin']['status'] ?? null) === 'modified', 'a changed file in a trusted extension tree is modified');
    file_put_contents($fixture . '/plugins/store-plugin/plugin.php', '<?php return true;');

    unlink($fixture . '/plugins/store-plugin/plugin.php');
    $missingExtensionFile = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $missingExtensionItems = array_column($missingExtensionFile['components']['extensions']['items'], null, 'folder');
    $check(($missingExtensionItems['store-plugin']['status'] ?? null) === 'modified', 'a missing file from a trusted extension tree is modified');
    file_put_contents($fixture . '/plugins/store-plugin/plugin.php', '<?php return true;');

    file_put_contents($fixture . '/plugins/store-plugin/unexpected.php', '<?php');
    $contaminatedExtension = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $contaminatedItems = array_column($contaminatedExtension['components']['extensions']['items'], null, 'folder');
    $check(($contaminatedItems['store-plugin']['status'] ?? null) === 'contaminated', 'an unexpected file in a trusted extension tree is contaminated');
    unlink($fixture . '/plugins/store-plugin/unexpected.php');

    file_put_contents($fixture . '/public/static/plugins/store-plugin/app.js', 'changed');
    $modifiedStatic = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $modifiedStaticItems = array_column($modifiedStatic['components']['extensions']['items'], null, 'folder');
    $check(($modifiedStaticItems['store-plugin']['status'] ?? null) === 'modified', 'a changed static.copy destination is modified using the trusted plugin.json mapping');
    file_put_contents($fixture . '/public/static/plugins/store-plugin/app.js', 'window.storePlugin=true;');

    file_put_contents($fixture . '/public/static/plugins/store-plugin/stale.js', 'stale');
    $unexpectedStatic = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $unexpectedStaticItems = array_column($unexpectedStatic['components']['extensions']['items'], null, 'folder');
    $check(($unexpectedStaticItems['store-plugin']['status'] ?? null) === 'contaminated', 'an undeclared file in the plugin-owned static namespace is contaminated');
    unlink($fixture . '/public/static/plugins/store-plugin/stale.js');

    file_put_contents($fixture . '/public/static/plugins/store-plugin/.store.json', '{}');
    $unexpectedStaticMetadata = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $unexpectedStaticMetadataItems = array_column($unexpectedStaticMetadata['components']['extensions']['items'], null, 'folder');
    $check(($unexpectedStaticMetadataItems['store-plugin']['status'] ?? null) === 'contaminated', '.store.json is not exempt inside a public static namespace');
    unlink($fixture . '/public/static/plugins/store-plugin/.store.json');

    file_put_contents($fixture . '/public/views/themes/backdoor.php', '<?php');
    $rootArtifact = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $check($rootArtifact['components']['extensions']['status'] === 'contaminated'
        && in_array('public/views/themes/backdoor.php', array_column($rootArtifact['components']['extensions']['findings'], 'path'), true), 'regular executable files directly under the theme root are contaminated');
    unlink($fixture . '/public/views/themes/backdoor.php');

    symlink($fixture . '/app/core.php', $fixture . '/plugins/local-plugin/unsafe-link');
    $unsafeExtension = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $check($unsafeExtension['components']['extensions']['status'] === 'contaminated'
        && $unsafeExtension['status'] === 'contaminated', 'an unsafe extension artifact raises component and overall contamination');
    unlink($fixture . '/plugins/local-plugin/unsafe-link');

    file_put_contents($fixture . '/private_files/media/2026/shell.php.jpg', '<?php echo 1;');
    $unsafeContent = site_health_run($fixture, $fixture . '/public', $provider, $extensionProvider);
    $contentReasons = array_column($unsafeContent['components']['content']['findings'], 'reason');
    $check($unsafeContent['components']['content']['status'] === 'contaminated'
        && in_array('executable_upload', $contentReasons, true), 'double-extension executable content is contaminated');
    unlink($fixture . '/private_files/media/2026/shell.php.jpg');

    file_put_contents($fixture . '/private_files/media/2026/fake.jpg', 'not an image');
    $mimeContent = site_health_scan_content($fixture, $fixture . '/public', microtime(true) + 5.0);
    $check(in_array('image_mime_mismatch', array_column($mimeContent['findings'], 'reason'), true), 'image extension and detected MIME mismatch is reported');
    unlink($fixture . '/private_files/media/2026/fake.jpg');
    $emptyBudget = 0;
    $limitedContent = site_health_scan_content($fixture, $fixture . '/public', microtime(true) + 5.0, $emptyBudget);
    $check($limitedContent['status'] === 'unverified'
        && in_array('scan_limit_reached', array_column($limitedContent['findings'], 'reason'), true), 'dated image discovery consumes the shared full-scan entry budget');

    $lifecycleHeldDuringStoredScan = false;
    $lockedProvider = static function (string $url, string $version) use ($provider, &$lifecycleHeldDuringStoredScan): array {
        $lifecycleHeldDuringStoredScan = theme_operation_holds_lock(THEME_LIFECYCLE_LOCK_KEY, LOCK_SH);
        return $provider($url, $version);
    };
    $storedRun = site_health_run_and_store($fixture, $fixture . '/public', $lockedProvider, $extensionProvider);
    $check(site_health_report_valid($storedRun), 'combined Site Health report validates and writes atomically');
    $siteHealthSource = (string)file_get_contents($root . '/cfg/helpers/site_health.php');
    $runAndStoreSource = substr($siteHealthSource, (int)strpos($siteHealthSource, 'function site_health_run_and_store('));
    $check($lifecycleHeldDuringStoredScan
        && strpos($runAndStoreSource, 'site_health_write_report($report)') < strpos($runAndStoreSource, 'theme_operation_release($lifecycleLocks)'),
        'stored Site Health scans retain a shared lifecycle lock through report publication');
    $stored = site_health_read_report();
    $check(is_array($stored) && $stored['status'] === 'unverified'
        && isset($stored['components']['extensions'], $stored['components']['content']), 'combined report reload retains every ownership component');
    $automaticCoreRuns = 0;
    $automaticProvider = static function (string $url, string $version) use (&$automaticCoreRuns, $manifest): array {
        $automaticCoreRuns++;
        return $manifest;
    };
    $freshAutomaticRun = site_health_run_and_store_if_stale($fixture, $fixture . '/public', $automaticProvider, $extensionProvider);
    $check($automaticCoreRuns === 0 && $freshAutomaticRun['completed_at'] === $storedRun['completed_at'], 'automatic Site Health skips a fresh validated report');
    $check(site_health_report_is_stale($storedRun, time(), '9.8.8'), 'a report for a different Core version is immediately stale');
    $foreignRuntime = $storedRun;
    $foreignRuntime['components']['runtime'] = site_health_runtime_assessment('8.5.12', 'contract-sapi', gmdate('Y-m-d', $storedRun['started_at']));
    $check(site_health_report_valid($foreignRuntime) && site_health_report_is_stale($foreignRuntime, time(), '2.3.194'),
        'a valid report captured under a different PHP runtime is immediately stale');
    $expiredReport = $storedRun;
    $expiredReport['started_at'] -= SITE_HEALTH_AUTO_SCAN_TTL_SECONDS + 1;
    $expiredReport['completed_at'] -= SITE_HEALTH_AUTO_SCAN_TTL_SECONDS + 1;
    $check(site_health_write_report($expiredReport), 'an expired automatic-scan fixture remains a valid report');
    $expiredAutomaticRun = site_health_run_and_store_if_stale($fixture, $fixture . '/public', $automaticProvider, $extensionProvider);
    $check($automaticCoreRuns === 1 && $expiredAutomaticRun['completed_at'] > $expiredReport['completed_at'], 'automatic Site Health replaces an expired report');
    $fabricated = $report;
    $fabricated['components']['runtime']['status'] = $fabricated['components']['runtime']['status'] === 'meets_floor' ? 'update_required' : 'meets_floor';
    $check(!site_health_report_valid($fabricated), 'persisted runtime status must agree with its version, support window, and advisory floor');
    $fabricated = $report;
    $fabricated['components']['extensions']['summary']['unverified'] = 0;
    $fabricated['components']['extensions']['summary']['clean'] = 2;
    $fabricated['components']['extensions']['status'] = 'clean';
    $fabricated['status'] = 'clean';
    $check(!site_health_report_valid($fabricated), 'persisted extension counters must agree with item statuses');
    $fabricated = $report;
    foreach ($fabricated['components']['extensions']['items'] as &$fabricatedItem) {
        if ($fabricatedItem['folder'] === 'store-plugin') $fabricatedItem['baseline'] = 'none';
    }
    unset($fabricatedItem);
    $check(!site_health_report_valid($fabricated), 'persisted clean extension results require a canonical exact HTTPS Store baseline');
    $check(site_health_report_valid($modifiedExtension) && site_health_report_valid($modifiedDeployment), 'modified Store and signed deployment extension reports have valid structure');
    $fabricated = $modifiedExtension;
    foreach ($fabricated['components']['extensions']['items'] as &$fabricatedItem) {
        if ($fabricatedItem['folder'] === 'store-plugin') $fabricatedItem['baseline'] = 'none';
    }
    unset($fabricatedItem);
    $check(!site_health_report_valid($fabricated), 'persisted modified extension results require a trusted Store or signed deployment baseline');
    $fabricated = $report;
    foreach ($fabricated['components']['extensions']['items'] as &$fabricatedItem) {
        if ($fabricatedItem['folder'] === 'local-deployment-plugin') $fabricatedItem['store_backed'] = true;
    }
    unset($fabricatedItem);
    $check(!site_health_report_valid($fabricated), 'persisted signed local deployment baselines cannot claim Store backing');
    $fabricated = $report;
    $fabricated['components']['content']['findings'][] = ['path' => 'private_files/fake.php', 'status' => 'contaminated', 'reason' => 'executable_upload'];
    $check(!site_health_report_valid($fabricated), 'persisted content counters must agree with untruncated findings');
    $fabricated = $report;
    $fabricated['components']['extensions']['items'] = [];
    $fabricated['components']['extensions']['summary'] = ['total' => 0, 'clean' => 0, 'unverified' => 0, 'modified' => 0, 'contaminated' => 0, 'infected' => 0];
    $fabricated['components']['extensions']['status'] = 'clean';
    $fabricated['components']['extensions']['findings'] = [['path' => 'public/views/themes/backdoor.php', 'status' => 'contaminated', 'reason' => 'unexpected_file']];
    $fabricated['status'] = 'clean';
    $check(!site_health_report_valid($fabricated), 'persisted extension findings cannot contradict a clean component status');
    $scanLock = update_operation_open_lock(dirname(site_health_report_path()) . '/site-health-scan.lock');
    flock($scanLock, LOCK_EX);
    try {
        site_health_run_and_store($fixture, $fixture . '/public', $provider, $extensionProvider);
        $contentionRejected = false;
    } catch (RuntimeException $error) {
        $contentionRejected = true;
    }
    flock($scanLock, LOCK_UN);
    fclose($scanLock);
    $check($contentionRejected, 'a dedicated nonblocking lock prevents concurrent full scans from overwriting newer reports');

    $page = (string)file_get_contents($root . '/dashboard/admin/settings/health.php');
    $config = (string)file_get_contents($root . '/cfg/config.php');
    $translations = (string)file_get_contents($root . '/schema/translations.sql');
    $dashboardHome = (string)file_get_contents($root . '/dashboard/theme/adiwira/part/views/home.php');
    $dashboardWidgets = (string)file_get_contents($root . '/dashboard/theme/adiwira/part/views/widgets.php');
    $dashboardLayout = (string)file_get_contents($root . '/dashboard/theme/adiwira/layout.php');
    $dashboardStyles = (string)file_get_contents($root . '/public/static/dashboard/css/style.css');
    $automaticEndpoint = (string)file_get_contents($root . '/dashboard/admin/site_health_scan_ajax.php');
    $automaticScript = (string)file_get_contents($root . '/public/static/dashboard/js/site-health-auto.js');
    $chevronAsset = (string)file_get_contents($root . '/public/static/icons/lucide/chevron-down.svg');
    $check(str_contains($config, "helpers/site_health.php") && str_contains($page, 'site_health_run_and_store('), 'dashboard loads and executes the locked full Site Health orchestrator');
    $check(str_contains($page, 'name="site_health_action" value="run_site_health"')
        && !str_contains($page, 'name="action"'), 'full scan form cannot trigger the layout-bypassing dashboard action dispatcher');
    $check(str_contains($page, "'Plugin and Theme Inventory'")
        && str_contains($page, "'Media and File Safety'")
        && str_contains($page, "'PHP Runtime Security'")
        && str_contains($page, 'site_health_live_summary($report)')
        && str_contains($page, "foreach (\$runtime['advisories'] as \$advisory)")
        && !str_contains($page, "_e('Not scanned')"), 'dashboard presents real extension and content results instead of placeholder coverage');
    $check(str_contains($page, 'site-health__status-chart')
        && str_contains($page, "distributionCounts['unverified'] += max")
        && !str_contains($page, 'site-health__panel-result'), 'dashboard presents a conservative multi-status Core distribution outside the panel header');
    $check(str_contains($page, "item.addEventListener('mouseenter'")
        && str_contains($page, "item.addEventListener('focus'")
        && str_contains($page, "chart.classList.add('is-ready')")
        && str_contains($page, 'prefers-reduced-motion:reduce'), 'Core distribution exposes hover and keyboard details with a reduced-motion-aware load animation');
    $check(substr_count($page, 'data-health-list data-page-size="15"') === 3
        && str_contains($page, "search.addEventListener('input'")
        && str_contains($page, "status.addEventListener('change'")
        && str_contains($page, "list.healthFilterStatus=function"), 'all report tables provide client-side search, status filters, and pagination');
    $check(str_contains($page, "item.dataset.chartStatus==='clean'")
        && str_contains($page, "document.getElementById('core-findings')")
        && str_contains($page, "list.healthFilterStatus(item.dataset.chartStatus)"), 'non-clean chart selections navigate to matching filtered Core findings');
    $check(str_contains($page, 'site-health__signals')
        && str_contains($page, 'site-health__hero-meta')
        && !str_contains($page, 'site-health__hero-state')
        && str_contains($page, 'site_health_presentation_status($report)')
        && str_contains($page, 'site-health__status-color--<?=h($coreStatus)?> site-health__section-gap')
        && str_contains($page, 'site-health__panel--accent'), 'Site Health uses a status-aware visual hierarchy while separating runtime attention from file integrity');
    $check(str_contains($page, '.site-health__disclaimer b{display:flex;align-items:center;justify-content:center;width:9ch;min-height:100%')
        && str_contains($page, 'font-size:1.28rem;line-height:1.15;text-align:center')
        && str_contains($page, '.site-health__disclaimer-copy{display:grid;gap:6px;max-width:82ch}')
        && str_contains($page, 'foreach ($disclaimer as $paragraph)')
        && str_contains($page, '.site-health__disclaimer{grid-template-columns:1fr;gap:7px}'),
        'the mandatory disclaimer is split into readable responsive paragraphs');
    $check(substr_count($page, 'class="site-health__legend-icon site-health__status-color--') === 5
        && str_contains($page, "svg_ico('clipboard-list')")
        && str_contains($page, "svg_ico('circle-check')")
        && str_contains($page, "svg_ico('search')")
        && str_contains($page, "svg_ico('file-text')")
        && str_contains($page, "svg_ico('alert-triangle')")
        && str_contains($page, "svg_ico('circle-x')"),
        'Status Guide uses a heading icon and one semantic icon for every legend status');
    $check(str_contains($page, '.site-health__legend-row{grid-template-columns:32px minmax(0,1fr);align-items:start}')
        && str_contains($page, '.site-health__legend-row>.site-health__legend-icon{grid-row:1/span 2}')
        && str_contains($page, '.site-health__legend-row>.site-health__badge{justify-self:start;max-width:100%;box-sizing:border-box}')
        && str_contains($page, '.site-health__legend-row>span:last-child{grid-column:2}'),
        'Status Guide stacks mobile badge copy without allowing long labels to overlap descriptions');
    $check(str_contains($page, 'border-inline-start:4px solid var(--signal-color)')
        && str_contains($page, '.site-health__signal--overall{--signal-color:#7c3aed}')
        && str_contains($page, '.site-health__signal--runtime{--signal-color:#0f766e}')
        && str_contains($page, '.site-health__signal--core{--signal-color:#2563eb}')
        && str_contains($page, '.site-health__signal--extensions{--signal-color:#ea580c}')
        && str_contains($page, '.site-health__signal--content{--signal-color:#0891b2}')
        && str_contains($page, '.site-health__status-color--unverified,.site-health__status-color--unknown{--health-color:#6366f1}')
        && str_contains($page, '.site-health__status-color--scanned{--health-color:#0284c7}')
        && str_contains($page, '.site-health__signal-copy strong{display:block;margin-top:2px;color:var(--health-color)')
        && str_contains($page, '0 5px 14px rgba(15,23,42,.05)')
        && !str_contains($page, '0 14px 30px color-mix(in srgb,var(--signal-color)'),
        'overview signals use restrained distinct identities without an external colored glow');
    $check(substr_count($page, 'class="site-health__signal-action"') === 4
        && substr_count($page, "svg_ico('chevron-right')") === 4
        && str_contains($page, '.site-health__signal[href]{cursor:pointer}')
        && str_contains($page, '.site-health__signal[href]:focus-visible')
        && str_contains($page, '.site-health__signal[href]:hover .site-health__signal-action')
        && str_contains($page, '.site-health__signal,.site-health__signal-action{transition:none}'),
        'linked overview signals expose chevron, pointer, hover, and keyboard-focus affordances');
    $check(substr_count($page, 'href="#runtime-security"') === 1
        && substr_count($page, 'href="#core-integrity"') === 1
        && substr_count($page, 'href="#extension-inventory"') === 1
        && substr_count($page, 'href="#content-safety"') === 1,
        'exactly four overview signals navigate to their component details');
    $check(substr_count($page, 'site-health__disclosure" id=') === 3
        && substr_count($page, '<summary class="site-health__panel-head">') === 3
        && str_contains($chevronAsset, 'lucide-chevron-down')
        && str_contains($chevronAsset, 'm6 9 6 6 6-6')
        && str_contains($page, "findings.open=true")
        && str_contains($page, "target.open=true"), 'Core, extension, and content result panels collapse accessibly and reopen for direct navigation');
    foreach (['clean', 'unverified', 'modified', 'contaminated', 'infected'] as $colorStatus) {
        $check(str_contains($page, '.site-health__count--' . $colorStatus . '{--health-color:')
            && str_contains($page, 'html.theme-dark .site-health__count--' . $colorStatus)
            && str_contains($page, 'site-health__count--<?=h($countStatus)?>'), 'light and dark themes keep an explicit count-card color for ' . $colorStatus);
    }
    $check(str_contains($dashboardWidgets, "\$widgets['site_health']")
        && str_contains($dashboardWidgets, "'render' => 'dash_widget_site_health'")
        && str_contains($dashboardWidgets, "'site_health:r'")
        && str_contains($dashboardWidgets, "current_user_can(\$pdo, 'core.settings.manage')"), 'Site Health registers as a Site Owner settings widget in the Core dashboard layout');
    $saveDashboardLayout = (string)file_get_contents($root . '/dashboard/admin/save_dashboard_layout.php');
    $check(!str_contains($dashboardHome, "settings_set(\$pdo, 'dashboard_widget_layout'")
        && str_contains($dashboardHome, "\$order[] = \$requiredKey . ':r'")
        && str_contains($dashboardHome, 'count($order) < 100')
        && str_contains($dashboardWidgets, "'required' => true")
        && strrpos($dashboardWidgets, "\$widgets['site_health']") > strpos($dashboardWidgets, "apply_filters('dashboard_widgets'")
        && str_contains($dashboardHome, 'data-required="1"')
        && str_contains($saveDashboardLayout, "if (!in_array('site_health', \$layoutKeys, true)) \$decoded[] = 'site_health:r'")
        && str_contains($saveDashboardLayout, "'dashboard_widget_layout_version', '2'"), 'Site Health remains required at render time and in saved layouts for an authorized Site Owner dashboard');
    $check(str_contains($dashboardWidgets, 'function dash_widget_site_health')
        && str_contains($dashboardWidgets, 'site_health_read_report()')
        && str_contains($dashboardWidgets, "ADMIN_BASE_PATH . '/?page=admin/settings/health'")
        && !str_contains($dashboardWidgets, 'site_health_run_and_store(')
        && !str_contains($dashboardWidgets, 'site_health_run(')
        && !str_contains($dashboardWidgets, 'core_integrity_run('), 'dashboard Site Health widget reads only the persisted report and links to the manual scan page');
    $check(str_contains($dashboardWidgets, '$cleanPercentage')
        && str_contains($dashboardWidgets, '$findingCount')
        && str_contains($dashboardWidgets, "[__('PHP runtime'), 'runtime', 'unknown']")
        && str_contains($dashboardWidgets, 'site_health_presentation_status($report)')
        && str_contains($dashboardWidgets, "__('Integrity Findings')")
        && str_contains($dashboardWidgets, '$completedAt > 0 ? __(\'View Site Health\') : __(\'Run full scan\')')
        && str_contains($dashboardWidgets, '$scoreTotal > 0 ? min(100, max(0, ($distributionCount / $scoreTotal) * 100)) : 0.0')
        && str_contains($dashboardWidgets, 'dw-health-chart-segment')
        && str_contains($dashboardWidgets, 'dw-health-chart-legend')
        && str_contains($dashboardStyles, '.dw-health-chart-track,.dw-health-chart-segment')
        && str_contains($dashboardStyles, '.dw-health-chart-dot--clean')
        && str_contains($dashboardStyles, '@media(max-width:900px){.dw-health-components{grid-template-columns:repeat(2,minmax(0,1fr))}')
        && str_contains($dashboardStyles, '.dw-health-component span,.dw-health-component strong{white-space:normal}')
        && !str_contains($dashboardStyles, '.dw-health-progress')
        && !str_contains($dashboardWidgets, 'fetch('), 'dashboard widget presents a complete persisted Core percentage ring without running a scan during rendering');
    $check(str_contains($automaticEndpoint, "adiwira_require_permission(\$pdo, 'core.settings.manage', true)")
        && str_contains($automaticEndpoint, 'adiwira_require_site_owner($pdo, true)')
        && str_contains($automaticEndpoint, "REQUEST_METHOD'] ?? '') !== 'POST'")
        && strpos($automaticEndpoint, 'adiwira_csrf_validate(') < strpos($automaticEndpoint, 'session_write_close()')
        && strpos($automaticEndpoint, 'session_write_close()') < strpos($automaticEndpoint, "observe_only'] ?? '') === '1'")
        && strpos($automaticEndpoint, "observe_only'] ?? '') === '1'") < strpos($automaticEndpoint, 'site_health_run_and_store_if_stale(')
        && str_contains($automaticEndpoint, "\$busy ? 409 : 503"),
        'automatic Site Health endpoint is protected, releases the session, and separates lightweight observation from scans');
    $check(str_contains($dashboardLayout, 'site_health_report_is_stale(site_health_read_report(), null, core_integrity_local_version(dirname(DASH_PATH)))')
        && str_contains($dashboardLayout, "'reloadOnSuccess' => in_array(\$dashboardPage, ['home', 'admin/settings/health'], true)")
        && str_contains($dashboardLayout, 'window.jyavaniSiteHealthAuto')
        && str_contains($dashboardLayout, '/static/dashboard/js/site-health-auto.js')
        && str_contains($automaticScript, "config.stale !== true")
        && str_contains($automaticScript, "'jyavani-site-health-auto-scan'")
        && str_contains($automaticScript, "'/admin/site_health_scan_ajax.php'")
        && str_contains($automaticScript, "method: 'POST'")
        && str_contains($automaticScript, 'keepalive: true')
        && str_contains($automaticScript, 'config.reloadOnSuccess === true')
        && str_contains($automaticScript, 'window.location.reload()')
        && str_contains($automaticScript, "body.set('observe_only', '1')")
        && str_contains($automaticScript, 'result.data.stale === false')
        && str_contains($automaticScript, 'result.response.status === 409')
        && str_contains($automaticScript, 'attempt < 8')
        && str_contains($automaticScript, 'window.setTimeout(requestScan, 5000)')
        && str_contains($automaticScript, 'Date.now() - lastAttempt < 300000'),
        'stale Site Health reports trigger one throttled asynchronous scan and refresh only Site Health presentation surfaces');
    $translatedSources = [
        'Run full scan', 'Scanned', 'Plugin and Theme Inventory', 'Media and File Safety',
        'Canonical Store or signed deployment hashes and filesystem safety', 'Canonical exact HTTPS Store baseline',
        'Signed local deployment baseline', 'Every extension file matches the signed local deployment baseline.',
        'No trusted release baseline', 'Executable and MIME safety rules', 'Core file status', 'Search results…',
        'Filter by status', 'All statuses', 'Showing %d-%d of %d results', 'No results match these filters.',
        'Integrity center', 'Integrity Findings', 'Observed state', 'Integrity state', 'View Site Health',
        'PHP Runtime Security', 'Meets advisory floor', 'Update required', 'Unsupported', 'Unknown', 'Not available', 'PHP runtime',
        'Upstream support and advisory version comparison', 'The PHP runtime requires manual review.',
        'PHP version', 'Server API', 'Upstream fixed version', 'Branch support ends', 'Advisories assessed',
        'This site runs PHP %1$s. Ask your host to apply the security fixes in PHP %2$s or later. Updating Jyavani alone does not update PHP.', 'Upstream support and advisory patch floors',
        'Review PHP runtime support, verify Core release integrity, and inspect security signals by ownership boundary.',
        'The reported PHP version meets the upstream fixed release for the listed advisories.',
        'The reported PHP version is below the upstream fixed release for the listed advisories.',
        'This PHP branch is outside the listed upstream support window. Move to a supported branch and confirm vendor guidance.',
        "This PHP branch is outside this assessment's known upstream release table. Confirm its status with the runtime vendor.",
        'This PHP version could not be compared reliably. Confirm its status with the runtime vendor.',
        'PHP version comparison uses upstream release numbers and cannot detect vendor backports. Confirm the installed build with your hosting or operating-system vendor.',
        'Version-only assessment cannot detect vendor backports that retain an older PHP version number. Confirm the installed package or build with your vendor.',
        'Meeting this floor addresses only the listed advisories. It is not proof that PHP or the host is free from other vulnerabilities or compromise.',
    ];
    foreach ($translatedSources as $source) {
        $check(substr_count($translations, "'" . str_replace("'", "''", $source) . "'") >= 2, 'full Site Health translation coverage: ' . $source);
    }
    $check(site_health_write_report($storedRun) && site_health_invalidate_report() && site_health_read_report() === null,
        'successful mutations can safely invalidate the persisted Site Health report');
} finally {
    unset($_ENV['SITE_HEALTH_DEPLOYMENT_MANIFEST_PATH'], $_ENV['SITE_HEALTH_DEPLOYMENT_PUBLIC_KEY'], $_ENV['SITE_HEALTH_DEPLOYMENT_SOURCE_REVISION']);
    $removeTree($fixture);
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " Site Health contract checks failed.\n");
    exit(1);
}
echo "Site Health contract passed ({$checks} checks).\n";
