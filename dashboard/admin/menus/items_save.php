<?php
declare(strict_types=1);

// /adiwira/admin/menus/items_save.php — AJAX endpoint to save menu items
if (!defined('DASHBOARD_CONTEXT')) {
    define('DASHBOARD_CONTEXT', true);
}

require_once __DIR__ . '/../_guard.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => __('Method not allowed')]);
    exit;
}

[$uid] = adiwira_require_permission($pdo, 'core.menus.manage', true);
$canTranslateMenus = function_exists('ct_user_can_integration')
    && ct_user_can_integration($pdo, 'core.menus.manage');

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || !is_array($input)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
    exit;
}

$csrf = (string)($input['csrf_token'] ?? '');
if (!adiwira_csrf_validate($csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'CSRF token invalid']);
    exit;
}

$menuId = (int)($input['menu_id'] ?? 0);
if ($menuId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid menu ID']);
    exit;
}

$items = $input['items'] ?? [];
if (!is_array($items)) {
    $items = [];
}
foreach ($items as $item) {
    if (!is_array($item)) continue;
    $urls = [];
    $type = (string)($item['type'] ?? 'custom');
    if ($type === 'custom') {
        $urls[] = (string)($item['url'] ?? '');
        foreach ($canTranslateMenus ? (array)($item['translations'] ?? []) : [] as $translation) {
            if (!is_array($translation)) continue;
            $translatedUrl = trim((string)($translation['url'] ?? ''));
            if ($translatedUrl !== '') $urls[] = $translatedUrl;
        }
    }
    foreach ($urls as $url) {
        if (function_exists('menu_url_is_safe') && menu_url_is_safe($url)) continue;
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => __('Invalid menu.')]);
        exit;
    }
}

try {
    if ($canTranslateMenus && function_exists('ct_ensure_schema')) {
        ct_ensure_schema($pdo);
    }
    $pdo->beginTransaction();
    $auditBefore = audit_rows($pdo, 'menu_item', [$menuId], 'menu');

    // Map temp negative client IDs → real DB IDs (for new items that are parents)
    $idMap = [];
    $keepIds = [];

    foreach ($items as $item) {
        $itemId = isset($item['id']) && $item['id'] !== null ? $item['id'] : null;
        $parentId = isset($item['parent_id']) && $item['parent_id'] !== null ? $item['parent_id'] : null;
        $sortOrder = (int)($item['sort_order'] ?? 0);
        $type = (string)($item['type'] ?? 'custom');
        $label = (string)($item['label'] ?? '');
        $url = $type === 'custom' ? (string)($item['url'] ?? '') : '';
        $targetId = (int)($item['target_id'] ?? 0);
        $targetBlank = !empty($item['target_blank']) ? 1 : 0;
        $hidden = !empty($item['hidden']) ? 1 : 0;
        $translations = $canTranslateMenus && is_array($item['translations'] ?? null) ? $item['translations'] : [];
        if ($type !== 'custom') {
            foreach ($translations as &$translation) {
                if (is_array($translation)) $translation['url'] = '';
            }
            unset($translation);
        }

        if ($label === '') continue;

        // Resolve parent_id: temp negative IDs reference other new items
        $resolvedParentId = null;
        if ($parentId !== null) {
            $parentIdInt = (int)$parentId;
            if ($parentIdInt < 0) {
                // Temp negative reference → look up in idMap
                $resolvedParentId = isset($idMap[$parentIdInt]) ? $idMap[$parentIdInt] : null;
            } else {
                $resolvedParentId = $parentIdInt;
            }
        }

        if ($itemId !== null && (int)$itemId > 0) {
            // Update existing item
            $st = $pdo->prepare("UPDATE menu_items SET parent_id = :pid, sort_order = :so, type = :typ, label = :lbl, url = :url, target_id = :tid, target_blank = :tb, hidden = :hd WHERE id = :id AND menu_id = :mid");
            $st->execute([
                ':pid' => $resolvedParentId,
                ':so' => $sortOrder,
                ':typ' => $type,
                ':lbl' => $label,
                ':url' => $url,
                ':tid' => $targetId ?: null,
                ':tb' => $targetBlank,
                ':hd' => $hidden,
                ':id' => (int)$itemId,
                ':mid' => $menuId,
            ]);
            $keepIds[] = (int)$itemId;
            $savedItemId = (int)$itemId;
        } else {
            // Insert new item
            $st = $pdo->prepare("INSERT INTO menu_items (menu_id, parent_id, sort_order, type, label, url, target_id, target_blank, hidden) VALUES (:mid, :pid, :so, :typ, :lbl, :url, :tid, :tb, :hd)");
            $st->execute([
                ':mid' => $menuId,
                ':pid' => $resolvedParentId,
                ':so' => $sortOrder,
                ':typ' => $type,
                ':lbl' => $label,
                ':url' => $url,
                ':tid' => $targetId ?: null,
                ':tb' => $targetBlank,
                ':hd' => $hidden,
            ]);
            $newId = (int)$pdo->lastInsertId();
            $keepIds[] = $newId;
            $savedItemId = $newId;

            // If this item had a temp negative ID, remember mapping for child references
            if ($itemId !== null && (int)$itemId < 0) {
                $idMap[(int)$itemId] = $newId;
            }
        }

        if ($canTranslateMenus && function_exists('ct_save_menu_item_translation')) {
            foreach ($translations as $locale => $translation) {
                if (!is_array($translation)) continue;
                ct_save_menu_item_translation($pdo, $savedItemId, (string)$locale, $translation);
            }
        }
    }

    if ($canTranslateMenus && function_exists('ct_ensure_schema')) {
        ct_ensure_schema($pdo);
        $pdo->exec('DELETE mit FROM menu_item_translations mit LEFT JOIN menu_items mi ON mi.id = mit.menu_item_id WHERE mi.id IS NULL');
    }

    if (!empty($keepIds)) {
        $placeholders = implode(',', array_fill(0, count($keepIds), '?'));
        $st = $pdo->prepare("DELETE FROM menu_items WHERE menu_id = ? AND id NOT IN ($placeholders)");
        $st->execute(array_merge([$menuId], $keepIds));
    } else {
        $st = $pdo->prepare("DELETE FROM menu_items WHERE menu_id = ?");
        $st->execute([$menuId]);
    }

    audit_row_changes($pdo, $uid, 'menu_item', 'admin.menus.items_save', $auditBefore, audit_rows($pdo, 'menu_item', [$menuId], 'menu'));
    $pdo->commit();
    echo json_encode(['ok' => true, 'message' => 'Menu items saved']);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
