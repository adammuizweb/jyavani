<?php
declare(strict_types=1);

require_once __DIR__ . '/../_deny.php';
if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) adiwira_admin_404();
require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';
adiwira_require_permission($pdo, 'core.settings.manage', false);
adiwira_require_site_owner($pdo, false);
$accessPage = basename(__FILE__, '.php');
require dirname(DASH_PATH) . '/app/access_form.php';
