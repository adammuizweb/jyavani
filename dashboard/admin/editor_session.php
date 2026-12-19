<?php
declare(strict_types=1);

require_once __DIR__ . '/_guard.php';

// Only the original editor may resume, after a normal dashboard login. This
// read grants no editing permissions; the save endpoint still checks them.
if (!defined('DASHBOARD_CONTEXT') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'
    || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') {
    adiwira_render_404();
}
[$editorId] = adiwira_require_permission($pdo, 'core.dashboard.access', true);
if (($editorId <= 0) || ($_SERVER['HTTP_X_EDITOR_USER'] ?? '') !== (string)$editorId) {
    adiwira_json(['ok' => false], 404);
}
adiwira_json(['ok' => true, 'csrf_token' => session_csrf_token()]);
