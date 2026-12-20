<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$temporary = sys_get_temp_dir() . '/jyavani-update-status-' . bin2hex(random_bytes(6)) . '.json';
define('UPDATE_STATUS_FILE', $temporary);
require_once $root . '/app/controllers/UpdateStatusController.php';

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$failures = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    echo ($condition ? 'PASS' : 'FAIL') . ' ' . $message . PHP_EOL;
    if (!$condition) $failures[] = $message;
};

$pdo = new PDO('sqlite::memory:');
$calls = ['core' => 0, 'plugins' => 0, 'themes' => 0];
$providers = [
    'core' => static function (string $url, string $current) use (&$calls): array {
        $calls['core']++;
        return [
            'version' => '99.0.0',
            'download_url' => $url === UpdateStatusController::officialCoreUrl()
                ? UpdateStatusController::officialCorePackageUrl('99.0.0')
                : 'https://updates.example.test/core.zip',
            'critical_advisory' => [
                'severity' => 'critical',
                'id' => 'ADV-TEST',
                'fixed_version' => '99.0.0',
                'expires_at' => gmdate(DATE_ATOM, time() + 3600),
                'title' => 'Test advisory',
                'message' => 'Test only',
            ],
        ];
    },
    'plugins' => static function (PDO $pdo) use (&$calls): array {
        $calls['plugins']++;
        return ['state' => 'ok', 'errors' => [], 'updates' => [
            'sample-plugin' => ['current_version' => '1.0.0', 'new_version' => '1.1.0'],
        ]];
    },
    'themes' => static function (PDO $pdo) use (&$calls): array {
        $calls['themes']++;
        return ['state' => 'ok', 'errors' => [], 'updates' => [
            'default' => ['current_version' => '1.7.1', 'new_version' => '1.7.2'],
            'sample-theme' => ['current_version' => '2.0.0', 'new_version' => '2.1.0'],
        ]];
    },
];

try {
    $initial = UpdateStatusController::getSnapshot();
    $check($initial['state'] === 'unknown' && $initial['stale'] === true && $initial['total'] === 0, 'missing snapshot is unknown and stale, never falsely current');
    $canonical = UpdateStatusController::validateOfficialCoreMetadata(['version' => '9.8.7']);
    $check(($canonical['download_url'] ?? '') === UpdateStatusController::officialCorePackageUrl('9.8.7'),
        'official Core metadata derives its exact-version package URL when transport metadata is absent');
    foreach ([
        ['version' => '9.8.7', 'download_url' => 'http://jyavani.org/download/latest/?version=9.8.7'],
        ['version' => '9.8.7', 'download_url' => 'https://user@jyavani.org/download/latest/?version=9.8.7'],
        ['version' => '9.8.7', 'download_url' => 'https://updates.example.test/core.zip'],
        ['version' => '9.8.7', 'package_sha256' => 'not-a-hash'],
    ] as $invalidOfficialMetadata) {
        try {
            UpdateStatusController::validateOfficialCoreMetadata($invalidOfficialMetadata);
            $invalidOfficialRejected = false;
        } catch (Throwable $error) {
            $invalidOfficialRejected = true;
        }
        $check($invalidOfficialRejected, 'official Core metadata rejects noncanonical transport fields');
    }

    file_put_contents($temporary . '.lock', '');
    chmod($temporary . '.lock', 0444);
    $snapshot = UpdateStatusController::checkAll($pdo, 'https://updates.example.test/latest/', $providers);
    $check($calls === ['core' => 1, 'plugins' => 1, 'themes' => 1], 'one coordinated check invokes every provider exactly once');
    $check($snapshot['state'] === 'ok' && $snapshot['stale'] === false && $snapshot['total'] === 2,
        'successful custom-source snapshot aggregates extension updates without making Core metadata actionable');
    $check(is_file($temporary) && is_file($temporary . '.lock') && (fileperms($temporary . '.lock') & 0777) === 0660,
        'snapshot and a cross-worker group-writable coordination lock are persisted');
    $check(($snapshot['components']['core']['remote']['download_url'] ?? '') === 'https://updates.example.test/core.zip', 'Core package metadata is retained for one-click handoff');
    $check(($snapshot['components']['core']['check_url'] ?? '') === 'https://updates.example.test/latest/', 'snapshot records the exact Core URL used for safe request coalescing');

    $contendedCalls = 0;
    $contendedLock = fopen($temporary . '.lock', 'c+');
    if ($contendedLock !== false && flock($contendedLock, LOCK_EX)) {
        $contended = UpdateStatusController::checkAll($pdo, 'https://updates.example.test/latest/', [
            'core' => static function () use (&$contendedCalls): array { $contendedCalls++; return ['version' => '100.0.0']; },
        ]);
        $check($contendedCalls === 0 && $contended['generation'] === $snapshot['generation'], 'a concurrent refresh returns the current snapshot without waiting or issuing duplicate requests');
        $check((static function () use ($pdo, $providers): bool {
            try {
                UpdateStatusController::checkAll($pdo, 'https://other-updates.example.test/latest/', $providers);
                return false;
            } catch (RuntimeException $error) {
                return true;
            }
        })(), 'a contended custom Core check never reuses metadata from a different update URL');
        flock($contendedLock, LOCK_UN);
        fclose($contendedLock);
    } else {
        if (is_resource($contendedLock)) fclose($contendedLock);
        $check(false, 'a concurrent refresh returns the current snapshot without waiting or issuing duplicate requests');
    }

    $expiredDeadlineStart = microtime(true);
    $expiredDeadlineResult = update_metadata_fetch_json('https://192.0.2.1/version.json', 'JyavaniCMS-Test', $expiredDeadlineStart - 1);
    $check($expiredDeadlineResult === null && microtime(true) - $expiredDeadlineStart < 0.25, 'an exhausted update deadline prevents another network request');

    if (function_exists('pcntl_fork') && function_exists('curl_init')) {
        $reuseServer = stream_socket_server('tcp://127.0.0.1:0', $reuseError, $reuseMessage);
        $reusePid = is_resource($reuseServer) ? pcntl_fork() : -1;
        if ($reusePid === 0) {
            $client = stream_socket_accept($reuseServer, 2);
            if (is_resource($client)) {
                stream_set_timeout($client, 2);
                for ($request = 1; $request <= 2; $request++) {
                    while (($line = fgets($client)) !== false && $line !== "\r\n" && $line !== "\n") {}
                    if ($line === false) break;
                    $json = json_encode(['request' => $request], JSON_THROW_ON_ERROR);
                    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json)
                        . "\r\nConnection: keep-alive\r\n\r\n" . $json);
                }
                fclose($client);
            }
            fclose($reuseServer);
            exit(0);
        }
        if ($reusePid > 0) {
            $reuseAddress = (string)stream_socket_get_name($reuseServer, false);
            fclose($reuseServer);
            $reuseUrl = 'http://' . $reuseAddress . '/version.json';
            $reuseFirst = update_metadata_fetch_json($reuseUrl, 'JyavaniCMS-Test', microtime(true) + 1.0);
            $reuseSecond = update_metadata_fetch_json($reuseUrl, 'JyavaniCMS-Test', microtime(true) + 1.0);
            pcntl_waitpid($reusePid, $reuseStatus);
            $check(($reuseFirst['request'] ?? 0) === 1 && ($reuseSecond['request'] ?? 0) === 2,
                'metadata requests reuse an origin connection within one coordinated check');
        } else {
            if (is_resource($reuseServer)) fclose($reuseServer);
            $check(false, 'metadata requests reuse an origin connection within one coordinated check');
        }
    }

    if (function_exists('pcntl_fork')) {
        $server = stream_socket_server('tcp://127.0.0.1:0', $serverError, $serverMessage);
        $pid = is_resource($server) ? pcntl_fork() : -1;
        if ($pid === 0) {
            $client = stream_socket_accept($server, 2);
            if (is_resource($client)) {
                fread($client, 4096);
                usleep(1000000);
                fclose($client);
            }
            fclose($server);
            exit(0);
        }
        if ($pid > 0) {
            $address = (string)stream_socket_get_name($server, false);
            fclose($server);
            $stallStarted = microtime(true);
            $stallResult = update_metadata_fetch_json('http://' . $address . '/version.json', 'JyavaniCMS-Test', $stallStarted + 0.2);
            $stallElapsed = microtime(true) - $stallStarted;
            $streamStarted = microtime(true);
            $streamResult = update_metadata_stream_request('http://' . $address . '/version.json', 'JyavaniCMS-Test', $streamStarted + 0.2);
            $streamElapsed = microtime(true) - $streamStarted;
            pcntl_waitpid($pid, $childStatus);
            $check($stallResult === null && $stallElapsed < 1.0, 'an active metadata request cannot exceed its remaining whole-check deadline');
            $check($streamResult === null && $streamElapsed < 1.0, 'the no-cURL metadata transport bounds connection and header waits by the same deadline');
        } else {
            if (is_resource($server)) fclose($server);
            $check(false, 'an active metadata request cannot exceed its remaining whole-check deadline');
        }
    }
    if (function_exists('pcntl_fork')) {
        $slowServer = stream_socket_server('tcp://127.0.0.1:0', $slowError, $slowMessage);
        $slowPid = is_resource($slowServer) ? pcntl_fork() : -1;
        if ($slowPid === 0) {
            $client = stream_socket_accept($slowServer, 2);
            if (is_resource($client)) {
                fread($client, 4096);
                foreach (str_split("HTTP/1.1 200 OK\r\n") as $byte) {
                    if (@fwrite($client, $byte) !== 1) break;
                    usleep(50000);
                }
                fclose($client);
            }
            fclose($slowServer);
            exit(0);
        }
        if ($slowPid > 0) {
            $slowAddress = (string)stream_socket_get_name($slowServer, false);
            fclose($slowServer);
            $slowStarted = microtime(true);
            $slowResult = update_metadata_stream_request('http://' . $slowAddress . '/version.json', 'JyavaniCMS-Test', $slowStarted + 0.2);
            $slowElapsed = microtime(true) - $slowStarted;
            pcntl_waitpid($slowPid, $slowStatus);
            $check($slowResult === null && $slowElapsed < 1.0, 'slow-drip response lines cannot extend the absolute metadata deadline');
        } else {
            if (is_resource($slowServer)) fclose($slowServer);
            $check(false, 'slow-drip response lines cannot extend the absolute metadata deadline');
        }

        $hintsServer = stream_socket_server('tcp://127.0.0.1:0', $hintsError, $hintsMessage);
        $hintsPid = is_resource($hintsServer) ? pcntl_fork() : -1;
        if ($hintsPid === 0) {
            $client = stream_socket_accept($hintsServer, 2);
            if (is_resource($client)) {
                fread($client, 4096);
                $json = '{"version":"9.9.9"}';
                fwrite($client, "HTTP/1.1 103 Early Hints\r\nLink: </version.json>; rel=preload\r\n\r\n"
                    . "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($json) . "\r\n\r\n" . $json);
                fclose($client);
            }
            fclose($hintsServer);
            exit(0);
        }
        if ($hintsPid > 0) {
            $hintsAddress = (string)stream_socket_get_name($hintsServer, false);
            fclose($hintsServer);
            $hintsResult = update_metadata_stream_request('http://' . $hintsAddress . '/version.json', 'JyavaniCMS-Test', microtime(true) + 1.0);
            pcntl_waitpid($hintsPid, $hintsStatus);
            $check(($hintsResult['status'] ?? 0) === 200
                && (json_decode((string)($hintsResult['body'] ?? ''), true)['version'] ?? '') === '9.9.9',
                'the no-cURL transport continues from informational responses to the final JSON response');
        } else {
            if (is_resource($hintsServer)) fclose($hintsServer);
            $check(false, 'the no-cURL transport continues from informational responses to the final JSON response');
        }
    }
    $check(update_metadata_redirect_url('https://example.test/store/version.json', '?format=json') === 'https://example.test/store/version.json?format=json'
        && update_metadata_redirect_url('https://[::1]/store/version.json', '/next.json') === 'https://[::1]/next.json',
        'the no-cURL redirect resolver preserves query-only targets and IPv6 origins');

    $check(!isset($snapshot['components']['themes']['updates']['default'])
        && isset($snapshot['components']['themes']['updates']['sample-theme']), 'Core manages default while other themes remain independent');
    $payload = UpdateStatusController::publicPayload($snapshot);
    $serializedPayload = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $check($payload['total'] === 2 && $payload['cms']['has_update'] === false
        && count($payload['plugins']) === 1 && count($payload['themes']) === 1,
        'public payload advertises only Core updates that can open the direct apply flow');
    $check(is_string($serializedPayload) && !str_contains($serializedPayload, 'core.zip'), 'public payload does not expose package metadata');
    $check(($payload['critical_advisory']['id'] ?? '') === 'ADV-TEST', 'critical advisory remains available to the notification UI');
    $expiredNotice = $snapshot;
    $expiredNotice['components']['core']['remote']['critical_advisory']['expires_at'] = gmdate(DATE_ATOM, time() - 1);
    $check(UpdateStatusController::publicPayload($expiredNotice)['critical_advisory'] === null,
        'cached critical advisory stops at expiry even without a successful refresh');
    $installedNotice = $snapshot;
    $installedNotice['components']['core']['critical_advisory']['fixed_version'] = trim(file_get_contents($root . '/VERSION'));
    $check(UpdateStatusController::publicPayload($installedNotice)['critical_advisory'] === null,
        'manual upgrades suppress cached notices for the installed version');

    $readOnly = UpdateStatusController::getSnapshot();
    $check($calls === ['core' => 1, 'plugins' => 1, 'themes' => 1] && $readOnly['generation'] === $snapshot['generation'], 'snapshot reads perform no remote checks');

    UpdateStatusController::hydrateCoreSession($snapshot);
    $check(!isset($_SESSION['cms_update_remote']) && !UpdateStatusController::isUpdateActionable('core'),
        'custom Core metadata cannot hydrate or pass the apply-time guard');
    $officialSnapshot = UpdateStatusController::checkAll($pdo, UpdateStatusController::officialCoreUrl(), $providers);
    $actionableCoreUpdate = UpdateStatusController::actionableCoreUpdate($officialSnapshot);
    $check(($actionableCoreUpdate['remote']['version'] ?? '') === '99.0.0'
        && ($actionableCoreUpdate['base_url'] ?? '') === UpdateStatusController::officialCoreUrl(),
        'a fresh detected Core update is directly available to the Update Manager');
    $officialPayload = UpdateStatusController::publicPayload($officialSnapshot);
    $check($officialPayload['cms']['has_update'] === true && $officialPayload['total'] === 3,
        'an actionable official Core update is advertised by the dashboard notification');
    UpdateStatusController::hydrateCoreSession($officialSnapshot);
    $check(($_SESSION['cms_update_remote']['version'] ?? '') === '99.0.0'
        && ($_SESSION['cms_update_base_url'] ?? '') === UpdateStatusController::officialCoreUrl(), 'official shared Core result hydrates the existing apply flow without a second check');
    $check(UpdateStatusController::isUpdateActionable('core', '', '99.0.0'), 'fresh official Core metadata is actionable only for the checked target version');
    $expired = $officialSnapshot;
    $expired['checked_at'] = time() - 3601;
    $expired['expires_at'] = time() - 1;
    $expired['components']['core']['checked_at'] = time() - 3601;
    $writeSnapshot = new ReflectionMethod(UpdateStatusController::class, 'writeSnapshot');
    $writeSnapshot->invoke(null, $expired);
    $expiredPayload = UpdateStatusController::publicPayload(UpdateStatusController::getSnapshot());
    $check($expiredPayload['cms']['has_update'] === false && $expiredPayload['total'] === 2,
        'expired Core metadata is not advertised as an actionable dashboard update');
    unset($_SESSION['cms_update_remote'], $_SESSION['cms_update_base_url']);
    UpdateStatusController::hydrateCoreSession(UpdateStatusController::getSnapshot());
    $check(!isset($_SESSION['cms_update_remote']) && !UpdateStatusController::isUpdateActionable('core'), 'expired Core metadata cannot hydrate or pass the apply-time guard');
    $writeSnapshot->invoke(null, $officialSnapshot);
    $_SESSION['cms_update_package'] = '/tmp/manual-update.zip';
    $_SESSION['cms_update_remote'] = ['version' => '88.0.0'];
    UpdateStatusController::hydrateCoreSession($officialSnapshot);
    $check(($_SESSION['cms_update_remote']['version'] ?? '') === '88.0.0', 'shared status never overwrites a pending manual upload manifest');
    unset($_SESSION['cms_update_package'], $_SESSION['cms_update_remote']);

    $partialProviders = [
        'core' => static fn(): ?array => null,
        'plugins' => static fn(PDO $pdo): array => ['state' => 'partial', 'errors' => ['sample-plugin'], 'updates' => [
            'sample-plugin' => ['current_version' => '1.0.0', 'new_version' => '1.1.0'],
        ]],
        'themes' => static fn(PDO $pdo): array => ['state' => 'ok', 'errors' => [], 'updates' => [
            'sample-theme' => ['current_version' => '2.0.0', 'new_version' => '2.1.0'],
        ]],
    ];
    $partial = UpdateStatusController::checkAll($pdo, UpdateStatusController::officialCoreUrl(), $partialProviders);
    $check($partial['state'] === 'partial' && $partial['components']['core']['state'] === 'error', 'failed sources produce a partial state instead of a false success');
    $check(($partial['components']['core']['latest'] ?? '') === '99.0.0' && $partial['total'] === 2, 'partial checks retain last-known data without counting non-actionable failures');
    UpdateStatusController::hydrateCoreSession($partial);
    $check(!isset($_SESSION['cms_update_remote']), 'failed Core checks retain status but disable stale package application');
    $check(!UpdateStatusController::isUpdateActionable('core'), 'failed Core metadata is rejected by the apply-time guard');
    $check($partial['expires_at'] - $partial['checked_at'] === 300, 'partial results use a short retry interval');
    $partialPayload = UpdateStatusController::publicPayload($partial);
    $check(in_array('core', $partialPayload['failed_components'], true)
        && in_array('plugins', $partialPayload['failed_components'], true), 'public payload identifies incomplete components');

    UpdateStatusController::removeUpdate('plugins', 'sample-plugin', '1.0.1');
    $afterOlderPluginApply = UpdateStatusController::getSnapshot();
    $check(($afterOlderPluginApply['components']['plugins']['updates']['sample-plugin']['new_version'] ?? '') === '1.1.0'
        && ($afterOlderPluginApply['components']['plugins']['updates']['sample-plugin']['current_version'] ?? '') === '1.0.1', 'plugin completion retains a newer concurrently discovered global update');
    UpdateStatusController::removeUpdate('plugins', 'sample-plugin', '1.1.0');
    $afterPlugin = UpdateStatusController::getSnapshot();
    $check($afterPlugin['total'] === 1 && !isset($afterPlugin['components']['plugins']['updates']['sample-plugin']), 'successful plugin apply removes its exact global notification immediately');
    UpdateStatusController::removeUpdate('core', '', '99.0.0');
    $afterCore = UpdateStatusController::getSnapshot();
    $check($afterCore['total'] === 1 && $afterCore['components']['core']['has_update'] === false, 'successful Core apply clears its global notification immediately');
    UpdateStatusController::removeUpdate('themes', 'sample-theme', '2.0.0');
    $afterOlderThemeApply = UpdateStatusController::getSnapshot();
    $check($afterOlderThemeApply['total'] === 1
        && ($afterOlderThemeApply['components']['themes']['updates']['sample-theme']['new_version'] ?? '') === '2.1.0', 'theme completion retains a newer concurrently discovered update');
    UpdateStatusController::removeUpdate('themes', 'sample-theme', '2.1.0');
    $afterThemeApply = UpdateStatusController::getSnapshot();
    $check($afterThemeApply['total'] === 0 && !isset($afterThemeApply['components']['themes']['updates']['sample-theme']), 'theme completion removes only the update version that was installed');

    $endpoint = (string)file_get_contents($root . '/dashboard/admin/check_updates_ajax.php');
    $guard = (string)file_get_contents($root . '/dashboard/admin/_guard.php');
    $javascript = (string)file_get_contents($root . '/public/static/dashboard/js/update-notif.js');
    $layout = (string)file_get_contents($root . '/dashboard/theme/adiwira/layout.php');
    $updatePage = (string)file_get_contents($root . '/dashboard/admin/update/index.php');
    $pluginPage = (string)file_get_contents($root . '/dashboard/admin/plugins/index.php');
    $themePage = (string)file_get_contents($root . '/dashboard/admin/themes/assign.php');
    $themeApply = (string)file_get_contents($root . '/dashboard/admin/themes/update_apply.php');
    $statusController = (string)file_get_contents($root . '/app/controllers/UpdateStatusController.php');
    $pluginStore = (string)file_get_contents($root . '/app/controllers/PluginStoreController.php');
    $themeStore = (string)file_get_contents($root . '/app/controllers/ThemeStoreClient.php');
    $coreActions = (string)file_get_contents($root . '/dashboard/admin/update/_update_actions.php');
    $updateApply = (string)file_get_contents($root . '/dashboard/admin/update/update_apply.php');
    $config = (string)file_get_contents($root . '/cfg/config.php');
    $envSample = (string)file_get_contents($root . '/cfg/env-sample');
    $check(str_contains($endpoint, "if (\$method === 'POST')") && str_contains($endpoint, 'adiwira_csrf_validate(')
        && str_contains($endpoint, 'UpdateStatusController::getSnapshot()'), 'GET is read-only while coordinated refresh is POST with CSRF');
    $check(str_contains($guard, 'JSON_THROW_ON_ERROR')
        && str_contains($guard, 'app_emit_exclusive_response($json)')
        && str_contains($javascript, "'Invalid JSON [' + response.length + ']: '")
        && str_contains($javascript, 'response.substring(Math.max(120, response.length - 120))'),
        'dashboard JSON responses reject encoding failures, isolate shutdown output, and expose a bounded response tail');
    $fetchStart = strpos($javascript, 'function fetchUpdates(');
    $parseTry = strpos($javascript, 'try {', $fetchStart === false ? 0 : $fetchStart);
    $parseCatch = strpos($javascript, '} catch(_){', $parseTry === false ? 0 : $parseTry);
    $successDispatch = strpos($javascript, 'if (data && data.ok)', $parseCatch === false ? 0 : $parseCatch);
    $parseTryBody = $parseTry !== false && $parseCatch !== false
        ? substr($javascript, $parseTry, $parseCatch - $parseTry)
        : '';
    $check($fetchStart !== false && $parseTry !== false && $parseCatch !== false && $successDispatch !== false
        && $parseTry < $parseCatch && $parseCatch < $successDispatch
        && !str_contains($parseTryBody, 'done(')
        && str_contains(substr($javascript, $parseCatch, $successDispatch - $parseCatch), 'return;'),
        'valid JSON callbacks execute outside the parser catch and cannot be mislabeled as parse failures');

    $exclusiveResponseCode = <<<'PHP'
require $argv[1];
register_shutdown_function(static function (): void { echo 'TRAILING-SHUTDOWN-OUTPUT'; });
app_emit_exclusive_response('{"ok":true,"state":"ok"}');
PHP;
    $exclusiveProcess = proc_open(
        [PHP_BINARY, '-r', $exclusiveResponseCode, $root . '/cfg/helpers/debug_helpers.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $exclusivePipes,
        $root
    );
    $exclusiveOutput = '';
    $exclusiveError = '';
    $exclusiveStatus = 1;
    if (is_resource($exclusiveProcess)) {
        $exclusiveOutput = (string)stream_get_contents($exclusivePipes[1]);
        $exclusiveError = (string)stream_get_contents($exclusivePipes[2]);
        fclose($exclusivePipes[1]);
        fclose($exclusivePipes[2]);
        $exclusiveStatus = proc_close($exclusiveProcess);
    }
    $check($exclusiveStatus === 0
        && $exclusiveError === ''
        && $exclusiveOutput === '{"ok":true,"state":"ok"}'
        && json_decode($exclusiveOutput, true, 8, JSON_THROW_ON_ERROR) === ['ok' => true, 'state' => 'ok'],
        'exclusive response emission discards output from earlier shutdown callbacks');
    $check(str_contains($javascript, "xhr.open(refreshMode ? 'POST' : 'GET'")
        && str_contains($javascript, 'window.jyavaniUpdateStatus')
        && str_contains($javascript, 'jyavani:update-status'), 'notification client renders the shared snapshot and broadcasts refreshes');
    $check(str_contains($javascript, "basePath + '/?page=admin/update/index'")
        && str_contains($javascript, "basePath + '/?page=admin/plugins/index'")
        && str_contains($javascript, "basePath + '/?page=admin/themes/assign'")
        && substr_count($javascript, '<a class="adam-update-dd-item" href="') === 3,
        'notification dropdown links each update to its actionable Core, Plugin, or Theme manager');
    $check(str_contains($javascript, "if (refreshMode && document.querySelector('[data-update-status-page]'))")
        && !str_contains($javascript, "if (refreshMode && !silent && document.querySelector('[data-update-status-page]'))")
        && strpos($javascript, 'sessionStorage.setItem(autoCheckKey') < strpos($javascript, '_lastResult = data;')
        && !str_contains($javascript, 'sessionStorage.setItem(autoKey'),
        'successful silent refreshes hydrate the Core Update page and abandoned requests do not suppress its retry');
    $check(str_contains($updatePage, 'data-cms-latest data-latest-class="up-latest"')
        && str_contains($javascript, "document.querySelectorAll('[data-cms-latest]')")
        && str_contains($javascript, "latest.getAttribute('data-latest-class') || 'dw-latest'"), 'dashboard and Update Manager receive the live Latest badge after an asynchronous check');
    $check(str_contains($updatePage, 'UpdateStatusController::actionableCoreUpdate($updateSnapshot)')
        && str_contains($updatePage, "['remote'] ?? null")
        && str_contains($updatePage, "_e('Apply Update')")
        && str_contains($updateApply, 'UpdateStatusController::actionableCoreUpdate()'),
        'the Update Manager and apply endpoint consume a detected actionable Core snapshot without another check');
    $check(str_contains($layout, '/static/dashboard/js/update-notif.js?v=')
        && str_contains($layout, "filemtime(\$updateNotifFile)"), 'update notification script uses a file-version cache buster');
    $check(str_contains($layout, 'JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT'), 'remote update metadata is safe inside the dashboard script context');
    $check(str_contains($pluginPage, 'UpdateStatusController::checkAll($pdo)')
        && str_contains($themePage, 'UpdateStatusController::checkAll($pdo)')
        && str_contains($coreActions, 'UpdateStatusController::checkAll($pdo);'), 'all dedicated Check buttons invoke the same coordinator');
    $metadataClient = (string)file_get_contents($root . '/cfg/helpers/update_metadata_http.php');
    $check(str_contains($statusController, 'CHECK_BUDGET_SECONDS')
        && str_contains($statusController, '$startedAt + 16.0')
        && str_contains($statusController, 'LOCK_EX | LOCK_NB')
        && str_contains($pluginStore, 'update_metadata_fetch_json(')
        && str_contains($themeStore, 'update_metadata_fetch_json(')
        && str_contains($metadataClient, 'CURLOPT_CONNECTTIMEOUT_MS')
        && str_contains($metadataClient, 'CURLOPT_TIMEOUT_MS')
        && str_contains($metadataClient, 'stream_socket_client(')
        && str_contains($metadataClient, 'stream_select('), 'manual checks share bounded metadata requests, a whole-check budget, and a non-blocking coordinator lock');
    $check(str_contains($coreActions, "UpdateStatusController::removeUpdate('core')"), 'successful reinstall synchronizes the global Core snapshot');
    $check(str_contains($config, "env('UPDATE_STATUS_FILE', '')")
        && str_contains($config, "define('UPDATE_STATUS_FILE', \$configuredUpdateStatusFile)")
        && str_contains($config, 'UPDATE_STATUS_FILE must be an absolute file path.')
        && str_contains($envSample, 'UPDATE_STATUS_FILE='), 'update snapshots support an absolute external state file for mounted deployments');
    $check(strpos($pluginPage, "(\$snapshot['state'] ?? 'ok') !== 'ok'") < strpos($pluginPage, 'elseif ($count > 0)')
        && strpos($themePage, "(\$snapshot['state'] ?? 'ok') !== 'ok'") < strpos($themePage, 'elseif ($count > 0)'), 'dedicated checks report partial failures before update counts');
    $check(str_contains($themeApply, "removeUpdate('themes', \$folderName, (string)\$result['new_version'])")
        && str_contains($themePage, "removeUpdate('themes', \$folder, (string)\$result['new_version'])"), 'both theme apply endpoints synchronize the exact installed version');
    $scanStart = strpos($themeStore, '$scanLocks = self::discoveryLocks(theme_lifecycle_lock_keys($scanFolders), $deadline)');
    $scanRelease = strpos($themeStore, 'theme_operation_release($scanLocks)', $scanStart === false ? 0 : $scanStart);
    $remoteCheck = strpos($themeStore, 'self::fetchVersionInfo(', $scanStart === false ? 0 : $scanStart);
    $commitLock = strpos($themeStore, '$commitLocks = self::discoveryLocks(theme_lifecycle_lock_keys(array_keys($themes)), $deadline)', $remoteCheck === false ? 0 : $remoteCheck);
    $transientCommit = strpos($themeStore, '$committed = self::mutateTransient(', $commitLock === false ? 0 : $commitLock);
    $check($scanStart !== false && $scanRelease !== false && $remoteCheck !== false && $commitLock !== false && $transientCommit !== false
        && $scanStart < $scanRelease && $scanRelease < $remoteCheck && $remoteCheck < $commitLock && $commitLock < $transientCommit,
        'theme scan binds its transient generation under the global lock and reacquires global before transient commit revalidation');

    $check(str_contains($pluginStore, "['actionable'] = false") && str_contains($pluginStore, "'actionable' => true")
        && str_contains($themeStore, "['actionable'] = false") && str_contains($themeStore, "'actionable' => true"), 'failed Store checks remain visible but cannot apply retained metadata');
    $check(str_contains($themeStore, "hash_file('sha256', \$tmpZip)")
        && str_contains($themeStore, "version_compare(\$manifest['version'], (string)\$update['new_version'], '!=')"), 'theme updates verify package checksum and advertised version before installation');
    $check(str_contains($themeStore, 'package_archive_validate($zip)')
        && str_contains($themeStore, 'package_archive_extract_files($zip, $files, $stage)')
        && str_contains($themeStore, 'is_link($themeCandidate)'), 'theme updates use the shared validator to reject escaped, duplicate, symbolic-link, and special-file package targets');
    $check(str_contains($themeStore, 'package_guarded_publish($stage, $themeDir, $oldIdentity, $newIdentity)')
        && str_contains($themeStore, 'package_guarded_rollback($themeDir, $rollbackPath, $oldIdentity)')
        && str_contains($themeStore, 'package_guarded_finalize($themeDir, $rollbackPath, $oldIdentity)'),
        'theme updates retain the exact old tree through registration, guarded rollback, and final cleanup');
    $check(str_contains($pluginStore, 'removeCachedUpdate($name, (string)$update[\'new_version\'])')
        && str_contains($pluginPage, "removeUpdate('plugins', \$pluginName, (string)\$updateResult['new_version'])")
        && str_contains($themeStore, 'array_key_exists($folder, $observed)'), 'plugin completion and global status use exact versions, while explicit null theme observations remain distinguishable');

    require_once $root . '/app/controllers/ThemeStoreClient.php';
    $themeFixture = sys_get_temp_dir() . '/jyavani-theme-target-' . bin2hex(random_bytes(6));
    $outsideFixture = sys_get_temp_dir() . '/jyavani-theme-outside-' . bin2hex(random_bytes(6));
    mkdir($themeFixture, 0700, true);
    mkdir($outsideFixture, 0700, true);
    $safeThemeTarget = new ReflectionMethod(ThemeStoreClient::class, 'safeThemeTarget');
    $check($safeThemeTarget->invoke(null, $themeFixture, 'assets/style.css') === $themeFixture . '/assets/style.css', 'theme target validation accepts a contained new path');
    if (symlink($outsideFixture, $themeFixture . '/assets')) {
        $check($safeThemeTarget->invoke(null, $themeFixture, 'assets/pwn.php') === null, 'theme target validation rejects an existing parent symlink outside the theme');
        unlink($themeFixture . '/assets');
    } else {
        $check(false, 'theme target validation rejects an existing parent symlink outside the theme');
    }
    rmdir($themeFixture);
    rmdir($outsideFixture);

    $translations = (string)file_get_contents($root . '/schema/translations.sql');
    foreach (['Check All Updates', 'Updates have not been checked yet.', 'Some update sources could not be reached. Showing the last known results.', 'Last checked:', 'Failed to create complete theme backup.'] as $source) {
        $check(substr_count($translations, "'" . str_replace("'", "''", $source) . "'") >= 2, 'translation coverage: ' . $source);
    }
} finally {
    foreach ([$temporary, $temporary . '.lock'] as $file) if (is_file($file)) unlink($file);
}

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " update status contract checks failed.\n");
    exit(1);
}
echo "Update status contract passed ({$checks} checks).\n";
