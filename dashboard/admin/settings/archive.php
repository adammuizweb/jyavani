<?php
declare(strict_types=1);

require_once __DIR__ . '/../_deny.php';
if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) adiwira_admin_404();
require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';
adiwira_require_permission($pdo, 'core.settings.manage', false);
adiwira_require_site_owner($pdo, false);
$target = ADMIN_BASE_PATH.'/?page=admin/settings/site#access';
if (!headers_sent()) {
    header('Location: '.$target, true, 303);
    exit;
}
?>
<a href="<?=h($target)?>"><?=h(__('Site Settings'))?></a>
<script>location.replace(<?=json_encode($target, JSON_HEX_TAG)?>)</script>
