<?php
declare(strict_types=1);

// /adiwira/admin/menus/save.php
if (!defined('DASHBOARD_CONTEXT')) {
    define('DASHBOARD_CONTEXT', true);
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

$defaultReturnTo = ADMIN_BASE_PATH . '/?page=admin/menus/index';

$returnTo = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_POST['return_to'] ?? ''), $defaultReturnTo)
    : $defaultReturnTo;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    adiwira_redirect_with_flash($returnTo, 'error', __('Method not allowed.'));
}

[$uid] = adiwira_require_permission($pdo, 'core.menus.manage', false);

$token = (string)($_POST['csrf_token'] ?? '');
if (!adiwira_csrf_validate($token)) {
    adiwira_redirect_with_flash($returnTo, 'error', __('Invalid CSRF token.'));
}

$action = (string)($_POST['action'] ?? '');

if ($action === 'create') {
    $name = trim((string)($_POST['name'] ?? ''));
    $slug = trim((string)($_POST['slug'] ?? ''));

    if ($name === '' || $slug === '') {
        adiwira_redirect_with_flash($returnTo, 'error', __('Name and slug are required.'));
    }

    $st = $pdo->prepare("SELECT COUNT(*) FROM menus WHERE slug = :slug");
    $st->execute([':slug' => $slug]);
    if ((int)$st->fetchColumn() > 0) {
        adiwira_redirect_with_flash($returnTo, 'error', 'Slug "' . htmlspecialchars($slug) . '" sudah digunakan.');
    }

    $menuId = audit_transaction($pdo, static function () use ($pdo, $uid, $name, $slug): int {
        $st = $pdo->prepare("INSERT INTO menus (name, slug) VALUES (:name, :slug)");
        $st->execute([':name' => $name, ':slug' => $slug]);
        $id = (int)$pdo->lastInsertId();
        audit_row_changes($pdo, $uid, 'menu', 'admin.menus.save', [], audit_rows($pdo, 'menu', [$id]));
        return $id;
    });

    $returnTo = ADMIN_BASE_PATH . '/?page=admin/menus/index&menu_id=' . $menuId;
    adiwira_redirect_with_flash($returnTo, 'success', __('Menu') . ' "' . htmlspecialchars($name) . '" ' . __('created successfully.'));
}

if ($action === 'rename') {
    $menuId = (int)($_POST['menu_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $slug = trim((string)($_POST['slug'] ?? ''));

    if ($menuId <= 0 || $name === '' || $slug === '') {
        adiwira_redirect_with_flash($returnTo, 'error', __('Incomplete data.'));
    }

    $st = $pdo->prepare("SELECT COUNT(*) FROM menus WHERE slug = :slug AND id != :id");
    $st->execute([':slug' => $slug, ':id' => $menuId]);
    if ((int)$st->fetchColumn() > 0) {
        adiwira_redirect_with_flash($returnTo, 'error', 'Slug "' . htmlspecialchars($slug) . '" sudah digunakan.');
    }

    audit_transaction($pdo, static function () use ($pdo, $uid, $name, $slug, $menuId): void {
        $before = audit_rows($pdo, 'menu', [$menuId]);
        $st = $pdo->prepare("UPDATE menus SET name = :name, slug = :slug WHERE id = :id");
        $st->execute([':name' => $name, ':slug' => $slug, ':id' => $menuId]);
        audit_row_changes($pdo, $uid, 'menu', 'admin.menus.save', $before, audit_rows($pdo, 'menu', [$menuId]));
    });

    adiwira_redirect_with_flash($returnTo, 'success', __('Menu updated successfully.'));
}

if ($action === 'set_default') {
    $menuId = (int)($_POST['menu_id'] ?? 0);
    if ($menuId <= 0) {
        adiwira_redirect_with_flash($returnTo, 'error', __('Invalid menu.'));
    }

    audit_transaction($pdo, static function () use ($pdo, $uid, $menuId): void {
        $before = audit_rows($pdo, 'menu', [0, 1], 'default');
        if (!isset($before[$menuId])) throw new DomainException('Menu not found.');
        $pdo->prepare('UPDATE menus SET is_default = (id = ?)')->execute([$menuId]);
        audit_row_changes($pdo, $uid, 'menu', 'admin.menus.save', $before, audit_rows($pdo, 'menu', [0, 1], 'default'), 'default_changed');
    });

    adiwira_redirect_with_flash($returnTo, 'success', __('Default menu updated successfully.'));
}

adiwira_redirect_with_flash($returnTo, 'error', __('Unknown action.'));
