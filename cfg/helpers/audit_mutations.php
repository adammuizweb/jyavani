<?php
declare(strict_types=1);

/** For formerly autocommit writes. A nested caller retains rollback responsibility. */
function audit_transaction(PDO $pdo, callable $write): mixed
{
    if ($pdo->inTransaction()) return $write();
    if (!$pdo->beginTransaction()) throw new RuntimeException('Cannot start mutation.');
    try {
        $result = $write();
        if (!$pdo->commit()) throw new RuntimeException('Cannot commit mutation.');
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        unset($GLOBALS['__jy_settings_autoload_cache']);
        throw $e;
    }
}

/** Visible fields and comparison-only fields. Unknown keys never reach audit_events. */
function audit_mutation_fields(string $type): array
{
    return match ($type) {
        'user' => ['is_deleted is_locked is_site_owner role_ids', 'email username name phone bio img password'],
        'role' => ['slug authority_rank grant_count', 'description name grants'],
        'plugin_permission' => ['is_active is_delegable supports_scope grant_count', 'label grants'],
        'auth' => ['registered active exists is_locked', ''],
        'category' => ['parent_id is_deleted name slug', 'description meta'],
        'menu' => ['is_default name slug', ''],
        'menu_item' => ['menu_id parent_id sort_order target_id target_blank hidden', 'type label url'],
        'sidebar_zone' => ['is_primary name slug', 'description'],
        'widget' => ['zone_id ordering active', 'type title config'],
        'theme_widget' => ['theme_folder zone_slug position ordering active', 'type title config'],
        'theme_content', 'preset' => ['status is_deleted created_by created_at updated_at publish_at_utc', 'title slug content meta thumbnail youtube'],
        'dashboard' => ['count', 'layout'],
        'theme' => ['theme_id custom_post_id version', 'theme_file slot_owner mods manifest_json'],
        'content_route' => ['post_id locale count', 'path'],
        'theme_source', 'layout' => ['exists', 'source'],
        'cache' => ['enabled duration unit count bytes', 'options queue generation'],
        'cms' => ['reset', ''],
        'update' => ['requested', ''],
    };
}

function audit_mutation(PDO $pdo, ?int $actor, string $type, string $action, int|string $id,
    string $source, array $before, array $after, ?string $operation = null, ?int $securityId = null): int
{
    [$visible, $private] = audit_mutation_fields($type);
    $keys = array_flip(explode(' ', trim($visible . ' ' . $private)));
    $changes = audit_log_changes(array_intersect_key($before, $keys), array_intersect_key($after, $keys), explode(' ', $private));
    if (!$changes) return 0;
    return audit_log_record($pdo, [
        'provider' => 'core', 'actor_user_id' => $actor, 'event_key' => "$type.$action",
        'resource_type' => $type, 'resource_id' => (string)$id, 'resource_label' => "$type #$id",
        'source' => $source, 'operation_id' => $operation ?? audit_log_operation_id(),
        'authorization_audit_id' => $securityId, 'changes' => $changes,
    ]);
}

/** Locked, deterministic snapshots. Scope and projection are Core constants, never request SQL. */
function audit_rows(PDO $pdo, string $type, array $ids, string $scope = 'id', bool $explicitDate = false): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Snapshot requires transaction.');
    if (!$ids) return [];
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    // Compare large bodies without loading a whole bulk selection into PHP.
    // Both raw fallback values and digests are comparison-only fields.
    $body = $mysql ? 'SHA2(content,256) AS content,SHA2(meta,256) AS meta' : 'content,meta';
    [$table, $columns] = match ($type) {
        'user' => ['users', 'email,username,name,phone,bio,img,password,is_locked,is_deleted,is_site_owner'],
        'category' => ['categories', 'name,slug,parent_id,description,meta,is_deleted'],
        'menu' => ['menus', 'name,slug,is_default'],
        'menu_item' => ['menu_items', 'menu_id,parent_id,sort_order,type,label,url,target_id,target_blank,hidden'],
        'sidebar_zone' => ['sidebar_zones', 'name,slug,description,is_primary'],
        'widget' => ['sidebar_zone_items', 'zone_id,type,title,config,ordering,active'],
        'theme_widget' => ['theme_zone_items', 'theme_folder,zone_slug,position,type,title,config,ordering,active'],
        'theme_content', 'preset' => ['posts', "status,is_deleted,created_by,created_at,publish_at_utc,title,slug,$body,thumbnail,youtube"],
    };
    if ($explicitDate && $type === 'theme_content') $columns .= ',updated_at';
    $column = match ($scope) {
        'id' => 'id', 'zone' => 'zone_id', 'menu' => 'menu_id', 'folder' => 'theme_folder',
        'default' => 'is_default', 'primary' => 'is_primary',
    };
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $condition = match ($type) {
        'theme_content' => " AND type = 'theme'", 'preset' => " AND type = 'sc_preset'", default => '',
    };
    $lock = $mysql ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare("SELECT id,$columns FROM $table WHERE $column IN ($marks)$condition ORDER BY id$lock");
    $stmt->execute(array_values($ids));
    return $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

/** Compare persisted rows after all hooks. Keys also deduplicate repeated bulk IDs. */
function audit_row_changes(PDO $pdo, int $actor, string $type, string $source, array $before, array $after,
    string $update = 'updated', ?string $operation = null, string $delete = 'deleted'): void
{
    $operation ??= audit_log_operation_id();
    foreach ($before + $after as $id => $_) {
        $action = !isset($before[$id]) ? 'created' : (!isset($after[$id]) ? $delete : $update);
        audit_mutation($pdo, $actor, $type, $action, $id, $source, $before[$id] ?? [], $after[$id] ?? [], $operation);
    }
}

/** Irreversible publication succeeded already. Do not retry it or expose exception details. */
function audit_published(PDO $pdo, callable $record): bool
{
    try {
        if ($pdo->inTransaction()) throw new LogicException('Publication requires separate audit transaction.');
        audit_transaction($pdo, $record);
        return true;
    } catch (Throwable) {
        error_log('[audit] completed publication could not be recorded');
        return false;
    }
}

function audit_role_change(PDO $pdo, int $actor, int $user, array $change, string $operation): void
{
    audit_mutation($pdo, $actor, 'user', 'role_changed', $user, 'admin.users.roles',
        ['role_ids' => audit_log_id_set($change['old_role_ids'])],
        ['role_ids' => audit_log_id_set($change['new_role_ids'])], $operation);
}

/** Compare effective grants, not the delete/reinsert work done on every dashboard request. */
function audit_plugin_policy(PDO $pdo): array
{
    $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $rows = $pdo->query("SELECT permission_key, label, supports_scope, is_delegable, is_active
        FROM permissions WHERE permission_key LIKE 'plugin.%' ORDER BY permission_key" . $suffix)
        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $grants = $pdo->query("SELECT permission_key, role_id, scope FROM role_permissions
        WHERE permission_key LIKE 'plugin.%' ORDER BY permission_key, role_id" . $suffix);
    foreach ($grants as $row) {
        $key = $row['permission_key'];
        if (isset($rows[$key])) $rows[$key]['grants'][(int)$row['role_id']] = $row['scope'];
    }
    foreach ($rows as &$row) $row['grant_count'] = count($row['grants'] ?? []);
    return $rows;
}

/** Called only after the locked selection and affected count have been verified. */
function audit_user_bin(PDO $pdo, int $actor, array $ids, string $action): void
{
    $operation = audit_log_operation_id();
    foreach (array_unique($ids) as $id) {
        audit_mutation($pdo, $actor, 'user', $action, $id, 'admin.bin.users', ['is_deleted' => true],
            $action === 'purged' ? [] : ['is_deleted' => false], $operation);
    }
}

function audit_assignment_snapshot(PDO $pdo): array
{
    return $pdo->query('SELECT slot_key, slot_owner, theme_id, theme_file, custom_post_id FROM assignments ORDER BY slot_key FOR UPDATE')
        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function audit_assignment_changes(PDO $pdo, int $actor, array $before, string $operation): void
{
    $after = audit_assignment_snapshot($pdo);
    foreach ($before + $after as $slot => $_) {
        audit_mutation($pdo, $actor, 'theme', 'assignment_changed', $slot, 'admin.themes.assign',
            $before[$slot] ?? [], $after[$slot] ?? [], $operation);
    }
}

function audit_apply_theme(PDO $pdo, int $actor, string $folder, string $operation): bool
{
    return audit_transaction($pdo, static function () use ($pdo, $actor, $folder, $operation): bool {
        $before = audit_assignment_snapshot($pdo);
        if (!bulk_assign_theme($pdo, $folder, null, $actor)) throw new RuntimeException('Theme assignment failed.');
        audit_assignment_changes($pdo, $actor, $before, $operation);
        return true;
    });
}

function audit_theme_widgets(PDO $pdo, int $actor, string $folder, callable $write): bool
{
    // The legacy schema check can issue DDL, so run it before taking ownership.
    theme_zone_ensure_schema($pdo);
    return audit_transaction($pdo, static function () use ($pdo, $actor, $folder, $write): bool {
        $before = audit_rows($pdo, 'theme_widget', [$folder], 'folder');
        if (!$write($before)) throw new RuntimeException('Theme widget change failed.');
        audit_row_changes($pdo, $actor, 'theme_widget', 'admin.themes.customize', $before,
            audit_rows($pdo, 'theme_widget', [$folder], 'folder'));
        return true;
    });
}

function audit_cache_state(PublicCacheStore $store, string $action): array
{
    $config = $store->json('config') + PublicCacheStore::DEFAULTS;
    if ($action === 'save') {
        $options = array_intersect_key($config, PublicCacheStore::DEFAULTS);
        ksort($options);
        return ['enabled' => $config['enabled'], 'duration' => $config['duration'], 'unit' => $config['unit'], 'options' => $options];
    }
    $state = ['queue' => $store->json('queue')];
    if ($action === 'purge') {
        $state['generation'] = $config['epoch'] ?? null;
        $state += array_intersect_key($store->json('usage'), ['count' => true, 'bytes' => true]);
    }
    return $state;
}

function audit_cache_published(PDO $pdo, ?int $actor, PublicCacheStore $store, string $action, array $before): void
{
    audit_published($pdo, static function () use ($pdo, $actor, $store, $action, $before): void {
        $key = match ($action) {
            'save' => 'settings_changed', 'purge' => 'cleared', 'clear' => 'queue_cleared',
            'expired' => 'expired_queued', 'warm' => 'warm_queued',
        };
        audit_mutation($pdo, $actor, 'cache', $key, 'public', $actor === null ? 'cli.cache' : 'admin.settings.cache',
            $before, audit_cache_state($store, $action));
    });
}
