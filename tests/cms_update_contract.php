<?php
declare(strict_types=1);

$sourceRoot = dirname(__DIR__);
$fixtureBase = sys_get_temp_dir() . '/jyavani-update-contract-' . getmypid() . '-' . bin2hex(random_bytes(4));
$projectRoot = $fixtureBase . '/app';
$publicRoot = $fixtureBase . '/public_html';

function __(string $message, mixed ...$values): string {
    return $values === [] ? $message : sprintf($message, ...$values);
}

function contract_remove_tree(string $path): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        contract_remove_tree($path . '/' . $entry);
    }
    @rmdir($path);
}

function contract_write(string $path, string $contents): void {
    $parent = dirname($path);
    if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
        throw new RuntimeException('Cannot create fixture directory: ' . $parent);
    }
    if (file_put_contents($path, $contents) === false) throw new RuntimeException('Cannot write fixture: ' . $path);
}

function contract_manifest(string $version, array $entries, array $extra = []): array {
    $files = [];
    foreach ($entries as $path => $contents) $files[$path] = hash('sha256', $contents);
    return array_merge([
        'name' => 'Jyavani CMS Contract',
        'version' => $version,
        'build' => '2026-08-10',
        'total_files' => count($files),
        'files' => $files,
    ], $extra);
}

function contract_zip(string $path, array $entries): void {
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create fixture ZIP.');
    }
    foreach ($entries as $entry) {
        $name = (string)$entry['name'];
        $zip->addFromString($name, (string)$entry['contents']);
        if (!empty($entry['symlink'])) {
            $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
    }
    if (!$zip->close()) throw new RuntimeException('Cannot close fixture ZIP.');
}

function contract_entries(array $files): array {
    $entries = [];
    foreach ($files as $name => $contents) $entries[] = ['name' => $name, 'contents' => $contents];
    return $entries;
}

mkdir($projectRoot . '/dashboard', 0775, true);
mkdir($projectRoot . '/cfg/var', 0775, true);
mkdir($projectRoot . '/tools', 0775, true);
mkdir($publicRoot, 0775, true);
define('DASH_PATH', $projectRoot . '/dashboard');
define('PUBLIC_PATH', $publicRoot);
require_once $sourceRoot . '/dashboard/admin/update/_update_helpers.php';

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

if (DIRECTORY_SEPARATOR === '/') {
    foreach ([$projectRoot => './', $projectRoot . '/tools' => 'tools/'] as $directory => $expected) {
        $mode = fileperms($directory) & 07777;
        try {
            chmod($directory, 0555);
            clearstatcache();
            if (!is_writable($directory)) {
                $issue = _cms_preflight($projectRoot, [], '');
                $check(str_contains((string)$issue, 'directory ' . $expected . ' '),
                    'preflight identifies blocked directory ' . $expected . ' before download');
            }
        } finally {
            chmod($directory, $mode);
            clearstatcache();
        }
    }
    $check(_cms_preflight($projectRoot, [], '') === null, 'preflight passes after restoring permissions');
}

$updatePageSource = (string)file_get_contents($sourceRoot . '/dashboard/admin/update/index.php');
$updateActionsSource = (string)file_get_contents($sourceRoot . '/dashboard/admin/update/_update_actions.php');
$updateStatusSource = (string)file_get_contents($sourceRoot . '/app/controllers/UpdateStatusController.php');
$updateScriptSource = (string)file_get_contents($sourceRoot . '/public/static/dashboard/js/update.js');
$updateProcessSource = (string)file_get_contents($sourceRoot . '/dashboard/admin/update/process.php');
$dashboardLayoutSource = (string)file_get_contents($sourceRoot . '/dashboard/theme/adiwira/layout.php');
$updateStyleSource = (string)file_get_contents($sourceRoot . '/public/static/dashboard/css/update.css');
$check(
    str_contains($updatePageSource, "require_once __DIR__ . '/_update_actions.php';")
        && str_contains($updatePageSource, 'cms_update_handle_post('),
    'update page delegates request mutations to the action module'
);
$check(
    str_contains($updateActionsSource, 'function cms_update_check_remote(')
        && str_contains($updateActionsSource, 'function cms_update_store_upload(')
        && str_contains($updateActionsSource, 'function cms_update_reinstall('),
    'update actions remain separated by use case'
);
$check(
    str_contains($updateStatusSource, 'public static function officialCoreUrl(): string')
        && substr_count($updatePageSource, 'readonly aria-readonly="true"') === 2
        && !str_contains($updatePageSource, 'name="update_url"')
        && !str_contains($updatePageSource, 'name="reinstall_url"')
        && !str_contains($updateActionsSource, "\$_POST['update_url']")
        && !str_contains($updateActionsSource, "\$_POST['reinstall_url']")
        && str_contains($updateActionsSource, 'UpdateStatusController::officialCoreMetadataUrl($installedVersion)')
        && str_contains($updateActionsSource, 'UpdateStatusController::validateOfficialCoreMetadata($releaseMetadata, $installedVersion)')
        && str_contains($updateStyleSource, '.up-input[readonly]:hover')
        && str_contains($updateStyleSource, 'cursor: not-allowed;'),
    'Core check and reinstall URLs are read-only in the UI and authoritative on the server'
);
$check(
    !str_contains($updatePageSource, '<style>')
        && str_contains($dashboardLayoutSource, "\$dashboardPage === 'admin/update/index'")
        && str_contains($dashboardLayoutSource, '/static/dashboard/css/update.css?v=')
        && str_contains($updateStyleSource, '.up-file-input::file-selector-button')
        && str_contains($updateStyleSource, '.up-page .btn-primary'),
    'update page loads its versioned stylesheet in head with styled controls'
);
$check(
    !str_contains($updateScriptSource, '<?')
        && str_contains($updatePageSource, 'window.CMS_UPDATE_CONFIG')
        && str_contains($updatePageSource, '/static/dashboard/js/update.js'),
    'update behavior uses a static script with explicit server configuration'
);
$check(
    str_contains($updateScriptSource, 'Math.max(_cmsDisplayedProgress')
        && str_contains($updateScriptSource, '_cmsDisplayedProgress = 0;'),
    'update progress never moves backward while polling catches up'
);
$check(
    !str_contains($updatePageSource, 'cms_update_handle_progress_request();')
        && str_contains($updateProcessSource, 'adiwira_require_site_owner($pdo, true)')
        && str_contains($updateProcessSource, "'core' => 'core.updates.manage'"),
    'Core progress uses the centralized owner- and type-authorized endpoint'
);
$check(
    str_contains($updatePageSource, "'successUrl' => \$base . '/?cms_update_ok=1'"),
    'successful updates return to the authorized dashboard entry point'
);

try {
    $oldFiles = [
        'public/assets/changed.txt' => "old changed\n",
        'public/assets/obsolete.txt' => "old obsolete\n",
        'public/assets/unchanged.txt' => "same\n",
        'app/core.php' => "old core\n",
        'version.json' => "{\"version\":\"1.0.0\"}\n",
        'public/views/themes/default/canary.txt' => "old default theme\n",
        'public/views/themes/adam/canary.txt' => "adam Store theme\n",
        'public/views/themes/custom/canary.txt' => "theme canary\n",
        'public/static/plugins/custom/canary.txt' => "static plugin canary\n",
        'plugins/custom/canary.txt' => "plugin canary\n",
        'cfg/var/runtime-canary.txt' => "runtime canary\n",
    ];
    foreach ($oldFiles as $logical => $contents) {
        $target = str_starts_with($logical, 'public/')
            ? $publicRoot . '/' . substr($logical, 7)
            : $projectRoot . '/' . $logical;
        contract_write($target, $contents);
    }
    $localManifest = contract_manifest('1.0.0', $oldFiles);
    contract_write($projectRoot . '/tools/cms-manifest.json', json_encode($localManifest, JSON_THROW_ON_ERROR));

    $remoteFiles = [
        'public/assets/changed.txt' => "new changed\n",
        'public/assets/new.txt' => "new file\n",
        'public/new/nested/file.txt' => "new nested file\n",
        'public/assets/unchanged.txt' => "same\n",
        'app/core.php' => "new core\n",
        'version.json' => "{\"version\":\"1.0.0\"}\n",
        'public/views/themes/default/canary.txt' => "new default theme\n",
    ];
    $remoteManifest = contract_manifest('1.0.0', $remoteFiles);
    $successZip = $fixtureBase . '/success.zip';
    contract_zip($successZip, contract_entries($remoteFiles));
    $result = _apply_cms_update_from_zip($successZip, $remoteManifest, '1.0.0');

    $check($result['success'] === true, 'same-version update applies successfully');
    $check(file_get_contents($publicRoot . '/assets/changed.txt') === "new changed\n", 'changed public file maps to public_html');
    $check(file_get_contents($publicRoot . '/assets/new.txt') === "new file\n", 'new public file maps to public_html');
    $check(file_get_contents($publicRoot . '/new/nested/file.txt') === "new nested file\n", 'new nested public file maps to public_html');
    $check((fileperms($publicRoot . '/new') & 07777) === 02775
        && (fileperms($publicRoot . '/new/nested') & 07777) === 02775,
        'new Core target directories remain shared-group writable for future atomic updates');
    $check(!file_exists($publicRoot . '/assets/obsolete.txt'), 'obsolete mapped public file is deleted');
    $check(file_get_contents($projectRoot . '/app/core.php') === "new core\n", 'non-public file remains rooted in the project');
    $check(!file_exists($projectRoot . '/public/assets/changed.txt'), 'mapped files are not written to the source public directory');
    $check(file_get_contents($publicRoot . '/views/themes/default/canary.txt') === "new default theme\n", 'default system theme is updated by Core');
    $check(file_get_contents($publicRoot . '/views/themes/adam/canary.txt') === "adam Store theme\n", 'adam Store theme from an older Core manifest is preserved when absent from the new manifest');
    $check(file_get_contents($publicRoot . '/views/themes/custom/canary.txt') === "theme canary\n", 'theme canary is preserved by logical path');
    $check(file_get_contents($publicRoot . '/static/plugins/custom/canary.txt') === "static plugin canary\n", 'plugin static canary is preserved by logical path');
    $check(file_get_contents($projectRoot . '/plugins/custom/canary.txt') === "plugin canary\n", 'plugin canary is preserved');
    $check(file_get_contents($projectRoot . '/cfg/var/runtime-canary.txt') === "runtime canary\n", 'runtime canary is preserved');

    $backupDirs = glob($projectRoot . '/cfg/var/backup-*') ?: [];
    sort($backupDirs);
    $successBackup = end($backupDirs);
    $check(is_string($successBackup) && is_file($successBackup . '/public/assets/changed.txt'), 'backup uses canonical public/assets path');
    $check(is_string($successBackup) && is_file($successBackup . '/public/assets/obsolete.txt'), 'obsolete mapped file has a canonical backup');
    $check(is_string($successBackup) && is_file($successBackup . '/tools/cms-manifest.json'), 'previous manifest is tracked in the canonical backup');
    $check(is_string($successBackup) && !file_exists($successBackup . '/public_html'), 'backup never records the physical mapped root name');
    $installedManifest = _cms_decode_json_array((string)file_get_contents($projectRoot . '/tools/cms-manifest.json'), 'installed manifest');
    $check($installedManifest === cms_manifest_validate($remoteManifest, 'contract remote manifest'), 'verified normalized remote logical manifest is installed verbatim');

    // A failed database commit must restore the package, including its manifest.
    $newFiles = $remoteFiles;
    $newFiles['version.json'] = '{"version":"1.1.0"}';
    $newFiles['public/views/themes/default/theme.json'] = '{"folder":"default","name":"Default","version":"1.7.2","is_active":true}';
    $newManifest = contract_manifest('1.1.0', $newFiles);
    $newZip = $fixtureBase . '/next.zip';
    contract_zip($newZip, contract_entries($newFiles));
    $called = false;
    $reject = static function () use (&$called): void {
        $called = true;
        throw new RuntimeException('Simulated finalization failure');
    };
    $rejected = _apply_cms_update_from_zip($newZip, $newManifest, '1.0.0', '', $reject);
    $check($called && !$rejected['success'] && !is_file($publicRoot . '/views/themes/default/theme.json')
        && file_get_contents($projectRoot . '/version.json') === $remoteFiles['version.json']
        && json_decode(file_get_contents($projectRoot . '/tools/cms-manifest.json'), true) === $installedManifest,
        'failed finalization rolls back Core, bundled theme and installed manifest');

    if (getenv('JY_TEST_MYSQL_DSN')) {
        require_once $sourceRoot . '/cfg/helpers/theme_helper.php';
        require_once $sourceRoot . '/cfg/helpers/audit_log.php';
        $db = new PDO(getenv('JY_TEST_MYSQL_DSN'), (string)getenv('JY_TEST_MYSQL_USER'), (string)getenv('JY_TEST_MYSQL_PASSWORD'));
        $db->exec("CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, name TEXT, username TEXT, email TEXT)");
        $db->exec("INSERT INTO users VALUES (7,'Test','test','test@example.test')");
        $schema = file_get_contents($sourceRoot . '/schema/default.sql');
        foreach (['themes', 'audit_events'] as $table) {
            $start = strpos($schema, "CREATE TABLE IF NOT EXISTS `$table`");
            $sql = substr($schema, $start, strpos($schema, ';', $start) - $start);
            // Temporary InnoDB tables cannot reference permanent tables.
            $sql = preg_replace('/,\s*CONSTRAINT .*?\) ENGINE=/s', ') ENGINE=', $sql);
            $db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql));
        }
        $db->exec("INSERT INTO themes (folder_name,name,version,is_active,is_system) VALUES
            ('default','Default','1.7.1',0,1),('custom','Custom','2.0',1,0)");
        $apply = cms_update_finalizer($db, 7, 'official_remote');
        $db->exec('ALTER TABLE audit_events ADD CONSTRAINT reject_insert CHECK (actor_user_id <> 7)');
        $failed = _apply_cms_update_from_zip($newZip, $newManifest, '1.0.0', '', $apply);
        $check(!$failed['success'] && !$db->inTransaction() && !is_file($publicRoot . '/views/themes/default/theme.json')
            && $db->query("SELECT version FROM themes WHERE folder_name='default'")->fetchColumn() === '1.7.1'
            && !$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn(), 'audit failure restores files and rolls back theme metadata');
        $db->exec('ALTER TABLE audit_events DROP CONSTRAINT reject_insert');
        $applied = _apply_cms_update_from_zip($newZip, $newManifest, '1.0.0', '', $apply);
        $event = $db->query("SELECT * FROM audit_events WHERE event_key='cms.updated'")->fetch(PDO::FETCH_ASSOC);
        $theme = $db->query("SELECT * FROM themes WHERE folder_name='default'")->fetch(PDO::FETCH_ASSOC);
        $check($applied['success'] && $theme['version'] === '1.7.2' && json_decode($theme['manifest_json'], true)['version'] === '1.7.2'
            && (int)$theme['is_system'] === 1 && $db->query('SELECT folder_name FROM themes WHERE is_active=1')->fetchAll(PDO::FETCH_COLUMN) === ['custom'],
            'Core updates bundled theme registry without changing theme selection or system flags');
        $check($event && $event['event_key'] === 'cms.updated' && (int)$event['actor_user_id'] === 7
            && json_decode($event['metadata'], true)['package_source'] === 'official_remote'
            && json_decode($event['changes'], true) === audit_log_changes(['version'=>'1.0.0'], ['version'=>'1.1.0']),
            'Core audit captures authenticated actor, source and version change');
        $again = _apply_cms_update_from_zip($newZip, $newManifest, '1.1.0', '', cms_update_finalizer($db, 7, 'official_remote', true));
        $check($again['success'] && $db->query('SELECT event_key FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
            === ['theme.updated', 'cms.updated', 'cms.reinstalled'], 'same-version reinstall has its own event');
    }

    $downgradeFiles = ['app/downgrade.php' => "<?php\n"];
    $downgradeZip = $fixtureBase . '/downgrade.zip';
    contract_zip($downgradeZip, contract_entries($downgradeFiles));
    $downgrade = _apply_cms_update_from_zip($downgradeZip, contract_manifest('0.9.0', $downgradeFiles), '1.0.0');
    $check($downgrade['success'] === false && !file_exists($projectRoot . '/app/downgrade.php'),
        'Core update rejects a lower target version before filesystem mutation');

    $rollbackOld = [
        'public/rollback/changed.txt' => "rollback original\n",
        'public/rollback/obsolete.txt' => "rollback obsolete\n",
        'version.json' => "{\"version\":\"1.0.0\"}\n",
    ];
    contract_write($publicRoot . '/rollback/changed.txt', $rollbackOld['public/rollback/changed.txt']);
    contract_write($publicRoot . '/rollback/obsolete.txt', $rollbackOld['public/rollback/obsolete.txt']);
    $rollbackLocalManifest = contract_manifest('1.0.0', $rollbackOld);
    $rollbackManifestJson = json_encode($rollbackLocalManifest, JSON_THROW_ON_ERROR);
    contract_write($projectRoot . '/tools/cms-manifest.json', $rollbackManifestJson);
    $rollbackRemoteFiles = [
        'public/rollback/changed.txt' => "rollback mutated\n",
        'public/rollback/created.txt' => "rollback created\n",
        'version.json' => "{\"version\":\"1.0.0\"}\n",
    ];
    $invalidValue = fopen('php://memory', 'rb');
    $rollbackRemoteManifest = contract_manifest('1.0.0', $rollbackRemoteFiles, ['invalid_metadata' => $invalidValue]);
    $rollbackZip = $fixtureBase . '/rollback.zip';
    contract_zip($rollbackZip, contract_entries($rollbackRemoteFiles));
    $rollbackResult = _apply_cms_update_from_zip($rollbackZip, $rollbackRemoteManifest, '1.0.0');
    fclose($invalidValue);
    $check($rollbackResult['success'] === false, 'late manifest failure reports update failure');
    $check(file_get_contents($publicRoot . '/rollback/changed.txt') === "rollback original\n", 'rollback restores a changed mapped file');
    $check(!file_exists($publicRoot . '/rollback/created.txt'), 'rollback removes a newly created mapped file');
    $check(file_get_contents($publicRoot . '/rollback/obsolete.txt') === "rollback obsolete\n", 'rollback restores a deleted mapped file');
    $check(file_get_contents($projectRoot . '/tools/cms-manifest.json') === $rollbackManifestJson, 'failed apply retains the previous local manifest');

    $refusalBase = ['version.json' => "{\"version\":\"1.0.0\"}\n"];
    contract_write($projectRoot . '/tools/cms-manifest.json', json_encode(contract_manifest('1.0.0', $refusalBase), JSON_THROW_ON_ERROR));

    $traversalFiles = ['public/../escape.txt' => "escape\n"];
    $traversalZip = $fixtureBase . '/traversal.zip';
    contract_zip($traversalZip, contract_entries($traversalFiles));
    $check(_apply_cms_update_from_zip($traversalZip, contract_manifest('1.0.0', $traversalFiles), '1.0.0')['success'] === false, 'manifest traversal is refused');
    $check(!file_exists($fixtureBase . '/escape.txt'), 'traversal refusal does not write outside either root');

    $unmanagedFiles = ['custom/file.php' => "<?php\n"];
    $unmanagedZip = $fixtureBase . '/unmanaged.zip';
    contract_zip($unmanagedZip, contract_entries($unmanagedFiles));
    $check(_apply_cms_update_from_zip($unmanagedZip, contract_manifest('1.0.0', $unmanagedFiles), '1.0.0')['success'] === false, 'safe but unmanaged manifest paths are refused');
    $check(!file_exists($projectRoot . '/custom/file.php'), 'unmanaged path refusal occurs before mutation');

    $hashFiles = ['public/refusal/hash.txt' => "actual\n"];
    $hashManifest = contract_manifest('1.0.0', $hashFiles);
    $hashManifest['files']['public/refusal/hash.txt'] = hash('sha256', "different\n");
    $hashZip = $fixtureBase . '/hash.zip';
    contract_zip($hashZip, contract_entries($hashFiles));
    $check(_apply_cms_update_from_zip($hashZip, $hashManifest, '1.0.0')['success'] === false, 'package hash mismatch is refused');
    $check(!file_exists($publicRoot . '/refusal/hash.txt'), 'hash refusal occurs before mutation');

    $invalidVersionFiles = ['version.json' => "{not-json}\n"];
    $invalidVersionZip = $fixtureBase . '/invalid-version.zip';
    contract_zip($invalidVersionZip, contract_entries($invalidVersionFiles));
    $check(_apply_cms_update_from_zip($invalidVersionZip, contract_manifest('1.0.0', $invalidVersionFiles), '1.0.0')['success'] === false, 'malformed package version JSON is refused clearly');

    $duplicateZip = $fixtureBase . '/duplicate.zip';
    contract_zip($duplicateZip, [
        ['name' => 'public/dup-a.txt', 'contents' => "first\n"],
        ['name' => 'public/dup-b.txt', 'contents' => "second\n"],
    ]);
    $duplicateBytes = file_get_contents($duplicateZip);
    contract_write($duplicateZip, str_replace('public/dup-b.txt', 'public/dup-a.txt', (string)$duplicateBytes));
    $duplicateManifest = contract_manifest('1.0.0', ['public/dup-a.txt' => "first\n"]);
    $check(_apply_cms_update_from_zip($duplicateZip, $duplicateManifest, '1.0.0')['success'] === false, 'duplicate archive path is refused');

    $outside = $fixtureBase . '/outside';
    mkdir($outside, 0775, true);
    contract_write($outside . '/canary.txt', "outside\n");
    symlink($outside, $publicRoot . '/linked');
    $linkedFiles = ['public/linked/canary.txt' => "escaped\n"];
    $linkedZip = $fixtureBase . '/linked.zip';
    contract_zip($linkedZip, contract_entries($linkedFiles));
    $check(_apply_cms_update_from_zip($linkedZip, contract_manifest('1.0.0', $linkedFiles), '1.0.0')['success'] === false, 'physical target symlink escape is refused');
    $check(file_get_contents($outside . '/canary.txt') === "outside\n", 'symlink refusal leaves the outside target unchanged');

    $archiveSymlinkZip = $fixtureBase . '/archive-symlink.zip';
    contract_zip($archiveSymlinkZip, [[
        'name' => 'public/archive-link.txt',
        'contents' => 'outside-target',
        'symlink' => true,
    ]]);
    $archiveSymlinkManifest = contract_manifest('1.0.0', ['public/archive-link.txt' => 'outside-target']);
    $check(_apply_cms_update_from_zip($archiveSymlinkZip, $archiveSymlinkManifest, '1.0.0')['success'] === false, 'archive symlink entry is refused');

    $ratioBombFiles = ['public/refusal/ratio.txt' => str_repeat('A', 2 * 1024 * 1024)];
    $ratioBombZip = $fixtureBase . '/core-ratio-bomb.zip';
    contract_zip($ratioBombZip, contract_entries($ratioBombFiles));
    $check(_apply_cms_update_from_zip($ratioBombZip, contract_manifest('1.0.0', $ratioBombFiles), '1.0.0')['success'] === false
        && !file_exists($publicRoot . '/refusal/ratio.txt'),
        'Core updater applies shared compression-ratio limits before reading or mutating package entries');

    $awareVersion = json_decode((string)file_get_contents($sourceRoot . '/version.json'), true, 32, JSON_THROW_ON_ERROR);
    $awareVersion['version'] = '9.9.9';
    $awareVersion['distribution']['version'] = '9.9.9';
    $awareVersionJson = json_encode($awareVersion, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $awareFiles = ['version.json' => $awareVersionJson, 'VERSION' => "9.9.9\n", 'app/aware.php' => "<?php\n"];
    $awareManifest = contract_manifest('9.9.9', $awareFiles, [
        'product' => $awareVersion['product'],
        'distribution' => $awareVersion['distribution'],
        'contracts' => $awareVersion['contracts'],
    ]);
    $awareManifest = cms_manifest_validate($awareManifest, 'aware contract manifest');
    $awareZip = $fixtureBase . '/aware.zip';
    contract_zip($awareZip, array_merge(contract_entries($awareFiles), [[
        'name' => 'cms-manifest.json',
        'contents' => json_encode($awareManifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    ]]));
    $zip = new ZipArchive();
    $zip->open($awareZip);
    $check((_cms_validate_core_package_metadata($zip, $awareManifest)['version'] ?? null) === '9.9.9',
        'aware package binds its manifest, version descriptor, distribution, and flat VERSION');
    $remoteReleaseMetadata = array_merge($awareManifest, [
        'author' => 'Jyavani',
        'homepage' => 'https://jyavani.org',
        'changelog_url' => 'https://jyavani.org/changelog',
    ]);
    $embeddedAwareManifest = null;
    _cms_validate_core_package_metadata($zip, $remoteReleaseMetadata, $embeddedAwareManifest);
    $check($embeddedAwareManifest === $awareManifest,
        'descriptive release metadata may differ while exact files and distribution identity remain bound to the embedded manifest');
    $zip->close();

    $partialAware = $awareManifest;
    unset($partialAware['contracts']);
    try {
        cms_manifest_validate($partialAware, 'partial aware manifest');
        $partialAwareRefused = false;
    } catch (Throwable $error) {
        $partialAwareRefused = true;
    }
    $check($partialAwareRefused, 'partial aware Core manifest metadata is refused');

    $foreignVersion = $awareVersion;
    $foreignVersion['distribution']['distribution_id'] = 'org.jyavani.next';
    $foreignFiles = $awareFiles;
    $foreignFiles['version.json'] = json_encode($foreignVersion, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $foreignZip = $fixtureBase . '/foreign-aware.zip';
    contract_zip($foreignZip, array_merge(contract_entries($foreignFiles), [[
        'name' => 'cms-manifest.json',
        'contents' => json_encode($awareManifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    ]]));
    $zip = new ZipArchive();
    $zip->open($foreignZip);
    try {
        _cms_validate_core_package_metadata($zip, $awareManifest);
        $foreignRefused = false;
    } catch (Throwable $error) {
        $foreignRefused = true;
    }
    $zip->close();
    $check($foreignRefused, 'aware package for another distribution is refused');

    $oversizedMetadataZip = $fixtureBase . '/oversized-metadata.zip';
    $oversizedFiles = ['app/oversized.php' => "<?php\n"];
    contract_zip($oversizedMetadataZip, array_merge(contract_entries($oversizedFiles), [[
        'name' => 'cms-manifest.json',
        'contents' => random_bytes((4 * 1024 * 1024) + 1),
    ]]));
    $check(_apply_cms_update_from_zip($oversizedMetadataZip, contract_manifest('1.0.0', $oversizedFiles), '1.0.0')['success'] === false
        && !file_exists($projectRoot . '/app/oversized.php'),
        'Core updater bounds embedded manifest reads before mutation');

    $updateHelpersSource = (string)file_get_contents($sourceRoot . '/dashboard/admin/update/_update_helpers.php');
    $check(!str_contains($updateHelpersSource, "getFromName('cms-manifest.json')")
        && !str_contains($updateHelpersSource, "getFromName('version.json')")
        && !str_contains($updateHelpersSource, "getFromName('VERSION')"),
        'Core metadata reads use bounded streams instead of unbounded ZIP entry allocation');

    $generatorRoot = $fixtureBase . '/generator-app';
    contract_write($generatorRoot . '/tools/generate-manifest.php', (string)file_get_contents($sourceRoot . '/tools/generate-manifest.php'));
    contract_write($generatorRoot . '/cfg/helpers/cms_manifest.php', (string)file_get_contents($sourceRoot . '/cfg/helpers/cms_manifest.php'));
    contract_write($generatorRoot . '/cfg/helpers/product_descriptor.php', (string)file_get_contents($sourceRoot . '/cfg/helpers/product_descriptor.php'));
    contract_write($generatorRoot . '/version.json', (string)file_get_contents($sourceRoot . '/version.json'));
    contract_write($generatorRoot . '/VERSION', (string)file_get_contents($sourceRoot . '/VERSION'));
    contract_write($generatorRoot . '/cfg/env.php', "<?php\nfunction fixture_env(): void {}\n");
    contract_write($generatorRoot . '/plugins/example/plugin.json', json_encode([
        'name' => 'example',
        'static' => ['copy' => [['from' => 'assets/example.js', 'to' => 'static/plugins/example/example.js']]],
    ], JSON_THROW_ON_ERROR));
    contract_write($generatorRoot . '/plugins/example/assets/example.js', "plugin asset\n");
    mkdir($generatorRoot . '/public', 0775, true);
    $generatorOutput = [];
    $generatorStatus = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($generatorRoot . '/tools/generate-manifest.php') . ' 2>&1', $generatorOutput, $generatorStatus);
    $generatedManifest = _cms_decode_json_array((string)file_get_contents($generatorRoot . '/tools/cms-manifest.json'), 'generated fixture manifest');
    $check($generatorStatus === 0 && isset($generatedManifest['files']['cfg/env.php']), 'source manifest tracks Core-managed cfg/env.php');
    $check(!file_exists($generatorRoot . '/public/static/plugins/example/example.js'), 'manifest generation has no plugin-static mutation side effect');
} finally {
    contract_remove_tree($fixtureBase);
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " assertion(s) failed.\n");
    exit(1);
}
echo "RESULT: ALL PASS\n";
