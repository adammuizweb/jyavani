<?php
declare(strict_types=1);
// Dashboard widgets — helpers for the widgetized home page

if (!function_exists('dash_widget_cms_info')):

function dash_widget_cms_info(PDO $pdo): string
{
    require_once dirname(DASH_PATH) . '/app/controllers/UpdateStatusController.php';
    try {
        $ver = jyavani_product_metadata(dirname(DASH_PATH));
    } catch (Throwable $error) {
        $ver = [];
    }
    $name    = $ver['name'] ?? 'Jyavani CMS';
    $version = $ver['version'] ?? '0.0.0';
    $edition = $ver['edition'] ?? '—';
    $build   = $ver['build'] ?? '—';
    $phpReq  = $ver['php_required'] ?? '8.1';
    $homepage = filter_var($ver['homepage'] ?? null, FILTER_VALIDATE_URL) ?: 'https://jyavani.org';
    $changelogUrl = filter_var($ver['changelog_url'] ?? null, FILTER_VALIDATE_URL)
        ?: 'https://github.com/adammuizweb/jyavani/releases';
    $updateSnapshot = UpdateStatusController::getSnapshot();
    $cmsStatus = $updateSnapshot['components']['core'] ?? [];
    $cmsLatest = ($cmsStatus['state'] ?? 'unknown') === 'ok' && ($cmsStatus['has_update'] ?? false) !== true
        ? '<span class="dw-latest">' . __('Latest') . '</span>'
        : '';

    $editionBadge = $edition !== '—'
        ? '<span class="edition-badge"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>' . h($edition) . '</span>'
        : '—';

    return '
<div class="dw-card">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('braces') . '</span>
    <span class="dw-card-title">' . __('CMS Info') . '</span>
  </div>
  <div class="dw-card-body">
    <table class="dw-table">
      <tr><td>' . __('CMS') . '</td><td><a class="dw-cms-link" href="' . h($homepage) . '" target="_blank" rel="noopener noreferrer" title="' . h(__('Visit the official Jyavani website')) . '"><strong>' . h($name) . '</strong>' . svg_ico('external-link') . '</a></td></tr>
      <tr><td>' . __('Version') . '</td><td><a class="dw-version-link" href="' . h($changelogUrl) . '" target="_blank" rel="noopener noreferrer" title="' . h(__('View this version on GitHub')) . '"><strong>v' . h($version) . '</strong>' . svg_ico('external-link') . '</a> <span data-cms-latest>' . $cmsLatest . '</span></td></tr>
      <tr><td>' . __('Edition') . '</td><td>' . $editionBadge . '</td></tr>
      <tr><td>' . __('Build') . '</td><td>' . h($build) . '</td></tr>
      <tr><td>' . __('PHP Required') . '</td><td>' . h($phpReq) . '+ (' . __('server:') . ' ' . PHP_VERSION . ')</td></tr>
    </table>
  </div>
</div>';
}

function dash_widget_update_status(PDO $pdo): string
{
    require_once dirname(DASH_PATH) . '/app/controllers/UpdateStatusController.php';
    $snapshot = UpdateStatusController::getSnapshot();
    $pluginUpdates = is_array($snapshot['components']['plugins']['updates'] ?? null) ? $snapshot['components']['plugins']['updates'] : [];
    $themeUpdates = is_array($snapshot['components']['themes']['updates'] ?? null) ? $snapshot['components']['themes']['updates'] : [];
    $cmsUpdate = is_array($snapshot['components']['core'] ?? null) ? $snapshot['components']['core'] : [];

    $hasCms  = ($cmsUpdate['has_update'] ?? false) === true;
    $hasPlugin = count($pluginUpdates) > 0;
    $hasTheme  = count($themeUpdates) > 0;
    $total     = ($hasCms ? 1 : 0) + count($pluginUpdates) + count($themeUpdates);

    $base = ADMIN_BASE_PATH;
    $items = '';

    if ($hasCms) {
        $items .= '<tr><td>' . svg_ico('monitor') . ' ' . __('CMS') . '</td>'
               . '<td class="dw-up">v' . h($cmsUpdate['current']) . ' → v' . h($cmsUpdate['latest']) . '</td>'
               . '<td><a href="' . h($base) . '/?page=admin/update/index" class="dw-link">' . __('Update') . '</a></td></tr>';
    }
    foreach ($pluginUpdates as $name => $info) {
        $items .= '<tr><td>' . svg_ico('puzzle') . ' ' . h($name) . '</td>'
               . '<td class="dw-up">v' . h($info['current_version']) . ' → v' . h($info['new_version']) . '</td>'
               . '<td><a href="' . h($base) . '/?page=admin/plugins/index" class="dw-link">' . __('Update') . '</a></td></tr>';
    }
    foreach ($themeUpdates as $folder => $info) {
        $items .= '<tr><td>' . svg_ico('palette') . ' ' . h($folder) . '</td>'
               . '<td class="dw-up">v' . h($info['current_version']) . ' → v' . h($info['new_version']) . '</td>'
               . '<td><a href="' . h($base) . '/?page=admin/themes/assign" class="dw-link">' . __('Update') . '</a></td></tr>';
    }

    if (!$items) {
        $emptyMessage = ($snapshot['state'] ?? 'unknown') === 'unknown'
            ? __('Updates have not been checked yet.')
            : __('Everything is up to date.');
        $items = '<tr><td colspan="3" class="dw-na">' . $emptyMessage . '</td></tr>';
    }

    $checkedAt = (int)($snapshot['checked_at'] ?? 0);
    $statusNote = $checkedAt > 0
        ? __('Last checked:') . ' ' . app_display_datetime(new DateTimeImmutable('@' . $checkedAt))
        : __('Updates have not been checked yet.');
    if (($snapshot['state'] ?? 'unknown') !== 'ok' && ($snapshot['state'] ?? 'unknown') !== 'unknown') {
        $statusNote = __('Some update sources could not be reached. Showing the last known results.');
    }

    return '
<div class="dw-card dw-card-update" data-update-widget>
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('bell') . '</span>
    <span class="dw-card-title">' . __('Update Status') . '</span>
    <span class="dw-badge" data-update-total' . ($total > 0 ? '' : ' style="display:none"') . '>' . $total . '</span>
  </div>
  <div class="dw-card-body">
    <table class="dw-table">
      <thead><tr><th>' . __('Item') . '</th><th>' . __('Version') . '</th><th></th></tr></thead>
      <tbody data-update-items>' . $items . '</tbody>
    </table>
    <div class="dw-na" data-update-meta style="padding-top:.6rem">' . h($statusNote) . '</div>
  </div>
</div>';
}

function dash_widget_site_health(PDO $pdo): string
{
    $actor = function_exists('authorization_actor') ? authorization_actor($pdo) : null;
    if ($actor === null || $actor['is_site_owner'] !== true
        || !function_exists('current_user_can') || !current_user_can($pdo, 'core.settings.manage')) return '';

    $labels = [
        'clean' => __('Clean'),
        'unverified' => __('Unverified'),
        'modified' => __('Modified'),
        'contaminated' => __('Contaminated'),
        'infected' => __('Infected'),
        'scanned' => __('Scanned'),
        'meets_floor' => __('Meets advisory floor'),
        'update_required' => __('Update required'),
        'unsupported' => __('Unsupported'),
        'unknown' => __('Unknown'),
    ];
    $report = function_exists('site_health_read_report') ? site_health_read_report() : null;
    if (function_exists('site_health_live_summary')) $report = site_health_live_summary($report);
    $status = is_array($report) ? (string)($report['status'] ?? 'unverified') : 'unverified';
    if (!isset($labels[$status]) || $status === 'scanned') $status = 'unverified';
    $presentationStatus = function_exists('site_health_presentation_status') ? site_health_presentation_status($report) : $status;
    if (!isset($labels[$presentationStatus]) || $presentationStatus === 'scanned') $presentationStatus = $status;
    $completedAt = is_array($report) ? (int)($report['completed_at'] ?? 0) : 0;
    $scanTime = $completedAt > 0
        ? format_date_ddmmyyyy_time_bracket(date('Y-m-d H:i:s', $completedAt))
        : __('Never scanned');
    $components = is_array($report['components'] ?? null) ? $report['components'] : [];
    $core = is_array($components['core'] ?? null) ? $components['core'] : [];
    $coreSummary = is_array($core['summary'] ?? null) ? $core['summary'] : [];
    $expected = max(0, (int)($coreSummary['expected'] ?? 0));
    $observed = 0;
    foreach (['clean', 'unverified', 'modified', 'contaminated', 'infected'] as $summaryStatus) {
        $observed += max(0, (int)($coreSummary[$summaryStatus] ?? 0));
    }
    $scoreTotal = max($expected, $observed);
    $distributionCounts = [];
    foreach (['clean', 'unverified', 'modified', 'contaminated', 'infected'] as $summaryStatus) {
        $distributionCounts[$summaryStatus] = max(0, (int)($coreSummary[$summaryStatus] ?? 0));
    }
    $distributionCounts['unverified'] += max(0, $expected - array_sum($distributionCounts));
    $distributionOffset = 0.0;
    $distributionHtml = '';
    $legendHtml = '';
    foreach ($distributionCounts as $distributionStatus => $distributionCount) {
        $percentage = $scoreTotal > 0 ? min(100, max(0, ($distributionCount / $scoreTotal) * 100)) : 0.0;
        $display = number_format($percentage, $percentage === floor($percentage) ? 0 : 1);
        if ($percentage > 0) {
            $distributionHtml .= '<circle class="dw-health-chart-segment dw-health-chart-segment--' . h($distributionStatus) . '" cx="60" cy="60" r="47" pathLength="100" transform="rotate(-90 60 60)" style="--segment-size:' . h(number_format($percentage, 4, '.', '')) . ';--segment-offset:' . h(number_format($distributionOffset, 4, '.', '')) . '"><title>' . h(sprintf('%s: %s%%', $labels[$distributionStatus], $display)) . '</title></circle>';
        }
        $legendHtml .= '<div class="dw-health-chart-key"><span class="dw-health-chart-dot dw-health-chart-dot--' . h($distributionStatus) . '" aria-hidden="true"></span><span>' . h($labels[$distributionStatus]) . '</span><strong>' . h($display) . '%</strong></div>';
        $distributionOffset += $percentage;
    }
    $cleanPercentage = $scoreTotal > 0 ? min(100, max(0, ($distributionCounts['clean'] / $scoreTotal) * 100)) : 0.0;
    $cleanDisplay = number_format($cleanPercentage, $cleanPercentage === floor($cleanPercentage) ? 0 : 1) . '%';
    $findingCount = array_sum(array_map(
        static fn(string $findingStatus): int => max(0, (int)($coreSummary[$findingStatus] ?? 0)),
        ['unverified', 'modified', 'contaminated', 'infected']
    ));
    $componentRows = [
        [__('PHP runtime'), 'runtime', 'unknown'],
        [__('Core files'), 'core', 'unverified'],
        [__('Plugins and themes'), 'extensions', 'unverified'],
        [__('Media and files'), 'content', 'unverified'],
    ];
    $componentHtml = '';
    foreach ($componentRows as [$label, $key, $fallback]) {
        $component = is_array($components[$key] ?? null) ? $components[$key] : [];
        $componentStatus = (string)($component['status'] ?? $fallback);
        if (!isset($labels[$componentStatus])) $componentStatus = $fallback;
        $componentHtml .= '<div class="dw-health-component"><span>' . h($label) . '</span><strong class="dw-health-text--' . h($componentStatus) . '">' . h($labels[$componentStatus]) . '</strong></div>';
    }
    $url = ADMIN_BASE_PATH . '/?page=admin/settings/health';
    $actionLabel = $completedAt > 0 ? __('View Site Health') : __('Run full scan');

    return '
<div class="dw-card dw-health-card dw-health-card--' . h($presentationStatus) . '">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('shield-check') . '</span>
    <span class="dw-card-title">' . __('Site Health') . '</span>
    <span class="dw-health-badge dw-health-text--' . h($presentationStatus) . '">' . h($labels[$presentationStatus]) . '</span>
  </div>
  <div class="dw-card-body">
    <div class="dw-health-overview">
      <div class="dw-health-chart">
        <svg viewBox="0 0 120 120" role="img" aria-label="' . h(__('Core file status')) . '">
          <circle class="dw-health-chart-track" cx="60" cy="60" r="47"></circle>' . $distributionHtml . '
        </svg>
        <div class="dw-health-chart-center"><strong>' . h($cleanDisplay) . '</strong><span>' . h($labels['clean']) . '</span></div>
      </div>
      <div class="dw-health-chart-legend">' . $legendHtml . '</div>
    </div>
    <div class="dw-health-meta"><span>' . h(sprintf(__('Last scan: %s'), $scanTime)) . '</span><span><strong>' . number_format($findingCount) . '</strong> ' . h(__('Integrity Findings')) . '</span></div>
    <div class="dw-health-components">' . $componentHtml . '</div>
    <a class="dw-health-action" href="' . h($url) . '"><span>' . h($actionLabel) . '</span>' . svg_ico('chevron-right') . '</a>
  </div>
</div>';
}

function dash_widget_recent_login(PDO $pdo): string
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0 || !function_exists('user_can')
        || !user_can($pdo, $uid, 'core.sessions.manage', ['owner_id' => $uid])) return '';

    $actor = function_exists('authorization_actor') ? authorization_actor($pdo, $uid) : null;
    $canViewAll = $actor !== null && $actor['is_site_owner'] === true
        && user_can($pdo, $uid, 'core.sessions.manage');
    $actorLabel = trim((string)($actor['name'] ?? ''));
    if ($actorLabel === '') $actorLabel = trim((string)($actor['username'] ?? ''));
    if ($actorLabel === '') $actorLabel = __('User') . ' #' . $uid;
    $currentHash = function_exists('session_correlation_id') ? session_correlation_id(false) : null;
    $loadFailed = false;
    try {
        $sessions = $canViewAll
            ? auth_sessions_recent($pdo, is_string($currentHash) ? $currentHash : null, 5)
            : auth_sessions_for_user($pdo, $uid, is_string($currentHash) ? $currentHash : null, 5);
    } catch (Throwable $error) {
        error_log('[dashboard-widget] recent login unavailable: ' . $error->getMessage());
        $sessions = [];
        $loadFailed = true;
    }

    $displayUtc = static function (?string $value): string {
        $date = function_exists('app_utc_mysql_to_site') ? app_utc_mysql_to_site($value) : null;
        return $date ? app_display_datetime($date) : '-';
    };
    $items = $loadFailed ? '<div class="dw-feed-empty">' . h(__('Data is temporarily unavailable.')) . '</div>' : '';
    if (!$loadFailed) {
        foreach ($sessions as $session) {
            $isCurrent = ($session['current'] ?? false) === true;
            $isActive = ($session['active'] ?? false) === true;
            $status = $isCurrent ? __('Current session') : ($isActive ? __('Active') : __('Ended'));
            $statusClass = $isCurrent ? 'current' : ($isActive ? 'active' : 'ended');
            $sessionUserId = max(0, (int)($session['user_id'] ?? $uid));
            $userLabel = trim((string)($session['user_label'] ?? '')) ?: $actorLabel;
            $userMarkup = h($userLabel);
            if ($canViewAll && $sessionUserId > 0) {
                $userUrl = ADMIN_BASE_PATH . '/?page=admin/sessions/index&user_id=' . $sessionUserId;
                $userMarkup = '<a class="dw-feed-user" href="' . h($userUrl) . '">' . $userMarkup . '</a>';
            }
            $deviceLabel = trim((string)($session['device_label'] ?? ''));
            if ($deviceLabel === '') $deviceLabel = auth_sessions_device_label($session['user_agent'] ?? null);
            $items .= '<div class="dw-feed-item">'
                . '<span class="dw-feed-item-icon">' . svg_ico('user') . '</span>'
                . '<div class="dw-feed-content"><div class="dw-feed-primary">'
                . '<strong>' . $userMarkup . '</strong>'
                . '<span class="dw-feed-status dw-feed-status--' . $statusClass . '">' . h($status) . '</span>'
                . '</div><span class="dw-feed-meta">' . h($deviceLabel) . ' · '
                . h(__('Signed in')) . ': '
                . h($displayUtc(is_string($session['created_at_utc'] ?? null) ? $session['created_at_utc'] : null))
                . '</span></div></div>';
        }
    }
    if ($items === '') $items = '<div class="dw-feed-empty">' . h(__('No login history yet.')) . '</div>';

    $url = ADMIN_BASE_PATH . '/?page=admin/sessions/index';
    return '
<div class="dw-card dw-feed-card dw-login-card">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('monitor') . '</span>
    <span class="dw-card-title">' . h(__('Recent Login')) . '</span>
  </div>
  <div class="dw-card-body">
    <div class="dw-feed">' . $items . '</div>
    <a class="dw-feed-action" href="' . h($url) . '"><span>' . h(__('Manage sessions')) . '</span>' . svg_ico('chevron-right') . '</a>
  </div>
</div>';
}

function dash_widget_recent_activity(PDO $pdo): string
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $actor = $uid > 0 && function_exists('authorization_actor') ? authorization_actor($pdo, $uid) : null;
    if ($actor === null || $actor['is_site_owner'] !== true || !function_exists('user_can')
        || !user_can($pdo, $uid, 'core.audit.read')) return '';

    $loadFailed = false;
    try {
        $stmt = $pdo->query(
            'SELECT actor_label, event_key, resource_type, resource_id, resource_label, occurred_at_utc
             FROM audit_events
             ORDER BY id DESC
             LIMIT 5'
        );
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $error) {
        error_log('[dashboard-widget] recent activity unavailable: ' . $error->getMessage());
        $events = [];
        $loadFailed = true;
    }

    $displayUtc = static function (?string $value): string {
        $date = function_exists('app_utc_mysql_to_site') ? app_utc_mysql_to_site($value) : null;
        return $date ? app_display_datetime($date) : '-';
    };
    $items = $loadFailed ? '<div class="dw-feed-empty">' . h(__('Data is temporarily unavailable.')) . '</div>' : '';
    if (!$loadFailed) {
        foreach ($events as $event) {
            $resourceLabel = trim((string)($event['resource_label'] ?? ''));
            if ($resourceLabel === '') {
                $resourceLabel = trim((string)($event['resource_type'] ?? ''));
                $resourceId = trim((string)($event['resource_id'] ?? ''));
                if ($resourceId !== '') $resourceLabel .= ' #' . $resourceId;
            }
            $items .= '<div class="dw-feed-item">'
                . '<span class="dw-feed-item-icon">' . svg_ico('history') . '</span>'
                . '<div class="dw-feed-content"><div class="dw-feed-primary">'
                . '<strong>' . h($resourceLabel !== '' ? $resourceLabel : (string)$event['event_key']) . '</strong>'
                . '<span class="dw-feed-event">' . h((string)$event['event_key']) . '</span>'
                . '</div><span class="dw-feed-meta">' . h((string)$event['actor_label']) . ' · '
                . h($displayUtc(is_string($event['occurred_at_utc'] ?? null) ? $event['occurred_at_utc'] : null))
                . '</span></div></div>';
        }
    }
    if ($items === '') $items = '<div class="dw-feed-empty">' . h(__('No action events have been recorded yet.')) . '</div>';

    $url = ADMIN_BASE_PATH . '/?page=admin/settings/audit&tab=mutations';
    return '
<div class="dw-card dw-feed-card dw-activity-card">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('history') . '</span>
    <span class="dw-card-title">' . h(__('Recent Activity')) . '</span>
  </div>
  <div class="dw-card-body">
    <div class="dw-feed">' . $items . '</div>
    <a class="dw-feed-action" href="' . h($url) . '"><span>' . h(__('Audit Log')) . '</span>' . svg_ico('chevron-right') . '</a>
  </div>
</div>';
}

function dash_widget_quick_stats(PDO $pdo): string
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $base = ADMIN_BASE_PATH;
    $stats = [];
    $countScoped = static function(
        string $table,
        string $where,
        string $ownerColumn,
        string $readPermission,
        string $prefix
    ) use ($pdo, $uid): ?int {
        $statsCondition = authorization_owner_scope_condition(
            $pdo,
            $uid,
            'core.dashboard.stats.read',
            $ownerColumn,
            $prefix . '_stats'
        );
        $readCondition = authorization_owner_scope_condition(
            $pdo,
            $uid,
            $readPermission,
            $ownerColumn,
            $prefix . '_read'
        );
        if ($statsCondition === null || $readCondition === null) return null;
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM $table WHERE $where"
            . ' AND (' . $statsCondition['sql'] . ')'
            . ' AND (' . $readCondition['sql'] . ')'
        );
        $stmt->execute(array_merge($statsCondition['params'], $readCondition['params']));
        return (int)$stmt->fetchColumn();
    };

    try {
        $resources = [
            ['posts', "type='article' AND is_deleted=0", 'posts.created_by', 'core.posts.read', 'widget_posts', 'admin/posts/index', __('Posts')],
            ['posts', "type='page' AND is_deleted=0", 'posts.created_by', 'core.pages.read', 'widget_pages', 'admin/pages/index', __('Pages')],
            ['categories', 'is_deleted=0', 'categories.created_by', 'core.categories.read', 'widget_categories', 'admin/categories/index', __('Categories')],
            ['users', 'is_deleted=0', 'users.id', 'core.users.read', 'widget_users', 'admin/users/index', __('Users')],
        ];
        foreach ($resources as [$table, $where, $ownerColumn, $permission, $prefix, $route, $label]) {
            $count = $countScoped($table, $where, $ownerColumn, $permission, $prefix);
            if ($count === null) continue;
            $stats[] = '<a href="' . h($base) . '/?page=' . h($route) . '" class="dw-stat">'
                . '<span class="dw-stat-num">' . $count . '</span>'
                . '<span class="dw-stat-label">' . h($label) . '</span></a>';
        }
    } catch (Throwable $e) {
        $stats = [];
    }
    if ($stats === []) return '';

    return '
<div class="dw-card">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('chart-bar') . '</span>
    <span class="dw-card-title">' . __('Quick Stats') . '</span>
  </div>
  <div class="dw-card-body">
    <div class="dw-stats">
      ' . implode('', $stats) . '
    </div>
  </div>
</div>';
}

function dash_widget_recent_posts(PDO $pdo): string
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $statsCondition = authorization_owner_scope_condition(
        $pdo,
        $uid,
        'core.dashboard.stats.read',
        'posts.created_by',
        'widget_recent_stats'
    );
    $readCondition = authorization_owner_scope_condition(
        $pdo,
        $uid,
        'core.posts.read',
        'posts.created_by',
        'widget_recent_read'
    );
    if ($statsCondition === null || $readCondition === null) return '';
    try {
        $st = $pdo->prepare(
            "SELECT id, title, status, created_by, created_at, updated_at
             FROM posts
             WHERE type='article' AND is_deleted=0
               AND ({$statsCondition['sql']})
               AND ({$readCondition['sql']})
             ORDER BY updated_at DESC LIMIT 5"
        );
        $st->execute(array_merge($statsCondition['params'], $readCondition['params']));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = [];
    }

    $base = ADMIN_BASE_PATH;
    $items = '';

    foreach ($rows as $r) {
        $status = strtolower(trim((string)($r['status'] ?? 'unknown')));
        $statusClass = in_array($status, ['published','draft','private'], true) ? $status : 'unknown';
        $ownerId = (int)($r['created_by'] ?? 0);
        $canUpdate = user_can($pdo, $uid, 'core.posts.update', ['owner_id' => $ownerId])
            && ($status === 'draft' || user_can($pdo, $uid, 'core.posts.publish', ['owner_id' => $ownerId]));
        $rawTitle = trim((string)$r['title']);
        $displayTitle = mb_strlen($rawTitle, 'UTF-8') > 40
            ? rtrim(mb_substr($rawTitle, 0, 40, 'UTF-8')) . '...'
            : $rawTitle;
        $title = '<span class="dw-post-title" title="' . h($rawTitle) . '">' . h($displayTitle) . '</span>';
        $titleCell = $canUpdate
            ? '<a href="' . h($base) . '/?page=admin/posts/edit&id=' . (int)$r['id'] . '" class="dw-link">' . $title . '</a>'
            : $title;
        $items .= '<tr>'
               . '<td>' . $titleCell . '</td>'
                . '<td><span class="adam-status ' . h($statusClass) . '"><span class="adam-status-text">' . h(__(ucfirst($status))) . '</span></span></td>'
               . '<td class="dw-muted">' . h(function_exists('format_date_ddmmyyyy_time_bracket') ? format_date_ddmmyyyy_time_bracket((string)$r['updated_at']) : (string)$r['updated_at']) . '</td>'
               . '</tr>';
    }

    if (!$items) {
        $items = '<tr><td colspan="3" class="dw-na">' . __('No posts yet.') . '</td></tr>';
    }

    return '
<div class="dw-card">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('file-text') . '</span>
    <span class="dw-card-title">' . __('Recent Posts') . '</span>
  </div>
  <div class="dw-card-body">
    <table class="dw-table">
      <thead><tr><th>' . __('Title') . '</th><th>' . __('Status') . '</th><th>' . __('Updated') . '</th></tr></thead>
      <tbody>' . $items . '</tbody>
    </table>
  </div>
</div>';
}

function dash_widget_system_info(PDO $pdo): string
{
    $actor = function_exists('authorization_actor') ? authorization_actor($pdo) : null;
    if ($actor === null || $actor['is_site_owner'] !== true
        || !function_exists('current_user_can') || !current_user_can($pdo, 'core.settings.manage')) return '';
    $server = is_string($_SERVER['SERVER_SOFTWARE'] ?? null) ? substr((string)$_SERVER['SERVER_SOFTWARE'], 0, 200) : '—';
    $dbDriver = '—';
    $dbVersion = '—';
    try {
        $dbDriver = substr((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 0, 40);
        $dbVersion = substr((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 0, 120);
    } catch (Throwable $error) {
    }
    try {
        $distribution = jyavani_installed_product_metadata()['distribution'];
        $distributionName = (string)$distribution['name'];
    } catch (Throwable $error) {
        $distributionName = __('Unavailable');
    }
    $url = ADMIN_BASE_PATH . '/?page=admin/settings/system';

    return '
<div class="dw-card">
  <div class="dw-card-head">
    <span class="dw-card-icon">' . svg_ico('server') . '</span>
    <span class="dw-card-title">' . __('System Info') . '</span>
  </div>
  <div class="dw-card-body">
    <table class="dw-table">
      <tr><td>' . __('Server') . '</td><td>' . h($server) . '</td></tr>
      <tr><td>' . __('PHP Version') . '</td><td>' . PHP_VERSION . '</td></tr>
      <tr><td>' . __('Distribution') . '</td><td>' . h($distributionName) . '</td></tr>
      <tr><td>' . __('Database') . '</td><td>' . h($dbDriver . ' ' . $dbVersion) . '</td></tr>
      <tr><td>' . __('Admin Path') . '</td><td><code>' . h(ADMIN_BASE_PATH) . '</code></td></tr>
    </table>
    <a class="dw-health-action" href="' . h($url) . '"><span>' . h(__('View System Information')) . '</span>' . svg_ico('chevron-right') . '</a>
  </div>
</div>';
}

function dashboard_widgets_registry(PDO $pdo, ?array $actor = null): array
{
    $actor ??= function_exists('authorization_actor') ? authorization_actor($pdo) : null;
    $actorId = max(0, (int)($actor['id'] ?? 0));
    $statsScope = function_exists('current_user_permission_scope')
        ? current_user_permission_scope($pdo, 'core.dashboard.stats.read')
        : null;
    $widgets = [
        'cms_info' => ['title' => __('CMS Info'), 'render' => 'dash_widget_cms_info'],
    ];
    if ($statsScope !== null) {
        $widgets['quick_stats'] = ['title' => __('Quick Stats'), 'render' => 'dash_widget_quick_stats'];
        $widgets['recent_posts'] = ['title' => __('Recent Posts'), 'render' => 'dash_widget_recent_posts'];
    }
    if ($actor !== null && $actor['is_site_owner'] === true
        && function_exists('current_user_can') && current_user_can($pdo, 'core.settings.manage')) {
        $widgets['system_info'] = ['title' => __('System Info'), 'render' => 'dash_widget_system_info'];
    }
    if (function_exists('user_can')
        && user_can($pdo, $actorId, 'core.sessions.manage', ['owner_id' => $actorId])) {
        $widgets['recent_login'] = [
            'title' => __('Recent Login'),
            'render' => 'dash_widget_recent_login',
            'protected' => $actor === null || $actor['is_site_owner'] !== true,
        ];
    }
    if ($actor !== null && $actor['is_site_owner'] === true
        && function_exists('current_user_can') && current_user_can($pdo, 'core.audit.read')) {
        $widgets['recent_activity'] = ['title' => __('Recent Activity'), 'render' => 'dash_widget_recent_activity'];
    }
    if ($actor !== null && $actor['is_site_owner'] === true
        && function_exists('current_user_can') && current_user_can($pdo, 'core.updates.manage')) {
        $widgets['update_status'] = ['title' => __('Update Status'), 'render' => 'dash_widget_update_status'];
    }
    $siteHealthRequired = $actor !== null && $actor['is_site_owner'] === true
        && function_exists('current_user_can') && current_user_can($pdo, 'core.settings.manage');
    if ($siteHealthRequired) {
        $widgets['site_health'] = ['title' => __('Site Health'), 'render' => 'dash_widget_site_health', 'required' => true];
    }
    if (function_exists('apply_filters')) $widgets = apply_filters('dashboard_widgets', $widgets);
    if (!is_array($widgets)) $widgets = [];
    if ($siteHealthRequired) {
        $widgets['site_health'] = ['title' => __('Site Health'), 'render' => 'dash_widget_site_health', 'required' => true];
    }
    return $widgets;
}

/** @return list<string> */
function dashboard_widgets_default_layout(): array
{
    return [
        'cms_info:l',
        'quick_stats:r',
        'recent_activity:l',
        'recent_login:r',
        'recent_posts:l',
        'site_health:r',
        'system_info:l',
        'update_status:r',
    ];
}

endif;
