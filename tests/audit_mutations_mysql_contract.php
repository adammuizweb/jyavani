<?php
declare(strict_types=1);

$dsn = getenv('JY_TEST_MYSQL_DSN');
if (!$dsn) {
    echo "SKIP action audit MySQL contract requires JY_TEST_MYSQL_DSN\n";
    exit(0);
}
$root = dirname(__DIR__);
foreach (['settings_helpers', 'audit_log', 'content_route_helpers', 'authorization', 'resource_lifecycle', 'asset_lifecycle'] as $helper) {
    require_once "$root/cfg/helpers/$helper.php";
}
require_once $root . '/dashboard/admin/bin/_undo.php';
$pdo = new PDO($dsn, (string)getenv('JY_TEST_MYSQL_USER'), (string)getenv('JY_TEST_MYSQL_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo "PASS $label\n";
};

// Only connection-local tables. Mirror the production column types and indexes;
// foreign keys and FULLTEXT cannot be attached to temporary InnoDB tables.
$schema = file_get_contents($root . '/schema/default.sql');
foreach (['users', 'settings', 'authorization_audit_log', 'audit_events', 'categories', 'posts', 'content_routes',
          'permissions', 'roles', 'user_roles', 'site_owner_role_backups', 'role_permissions', 'assignments',
          'themes', 'menus', 'menu_items', 'sidebar_zones', 'sidebar_zone_items'] as $name) {
    if (!preg_match("~CREATE TABLE IF NOT EXISTS `$name` \\((.*?)\\n\\) ENGINE=InnoDB~s", $schema, $match)) {
        throw new RuntimeException('Missing fixture table ' . $name);
    }
    $fields = preg_replace('/^  (?:CONSTRAINT .* FOREIGN KEY|FULLTEXT KEY).*$/m', '', $match[1]);
    $fields = rtrim($fields, " \r\n,");
    $pdo->exec("CREATE TEMPORARY TABLE `$name` ($fields) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
$pdo->exec("INSERT INTO users(id,email,password,name,is_site_owner) VALUES
    (7,'actor@example.test','unused','Actor',1),(8,'target@example.test','unused','Subject',0)");
$pdo->exec("INSERT INTO categories (id,name,slug,description) VALUES (1,'A','a','private-marker'),(2,'B','b',NULL)");
$events = static fn() => $pdo->query('SELECT * FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$change = static function () use ($pdo): void {
    $ids = [2, 1, 2];
    $before = audit_rows($pdo, 'category', $ids);
    $pdo->exec("UPDATE categories SET name=UPPER(slug),parent_id=5,description='private-marker-next'");
    audit_row_changes($pdo, 7, 'category', 'admin.categories.bulk', $before, audit_rows($pdo, 'category', $ids), 'parent_changed');
};
$pdo->beginTransaction();
audit_transaction($pdo, $change);
audit_transaction($pdo, $change);
$rows = $events();
$check($pdo->inTransaction() && count($rows) === 2 && array_column($rows, 'resource_id') === ['1', '2']
    && $rows[0]['event_key'] === 'category.parent_changed' && (int)$rows[0]['actor_user_id'] === 7
    && $rows[0]['operation_id'] === $rows[1]['operation_id'] && $rows[0]['event_id'] !== $rows[1]['event_id']
    && json_decode($rows[0]['changes'], true)['parent_id'] === ['before' => null, 'after' => 5]
    && !str_contains(json_encode($rows), 'private-marker'), 'bulk grouping, no-op, redaction and actor attribution');
$pdo->rollBack();
$check(!$events() && !(int)$pdo->query('SELECT COUNT(parent_id) FROM categories')->fetchColumn(), 'caller rollback removes both writes');

// Reject the second audit row. The first event and the entire mutation must roll back.
$pdo->exec("ALTER TABLE audit_events ADD CONSTRAINT reject_second CHECK (resource_id <> '2')");
$failed = false;
try { audit_transaction($pdo, $change); } catch (PDOException) { $failed = true; }
$check($failed && !$pdo->inTransaction() && !$events() && !(int)$pdo->query('SELECT COUNT(parent_id) FROM categories')->fetchColumn(),
    'audit insert failure rolls back all affected rows');
$check(!audit_published($pdo, $change) && !$events() && !$pdo->inTransaction(), 'failed publication audit closes its own transaction');

$pdo->exec("INSERT INTO posts (id,title,slug,content,type) VALUES (10,'Title','title','private-marker','theme')");
$_SESSION = ['user_id' => 7];
$pdo->beginTransaction();
content_route_set_canonical($pdo, 10, 'private-marker');
content_route_set_canonical($pdo, 10, 'private-marker');
content_route_add_alias($pdo, 10, 'private-marker-alias');
content_route_add_alias($pdo, 10, 'private-marker-alias');
$rejected = false;
try { content_route_set_canonical($pdo, 10, 'dashboard'); } catch (DomainException) { $rejected = true; }
content_route_delete_for_post($pdo, 10);
content_route_delete_for_post($pdo, 10);
$check($rejected && $pdo->inTransaction() && array_column($events(), 'event_key') === [
    'content_route.canonical_changed', 'content_route.alias_added', 'content_route.deleted',
] && !str_contains(json_encode($events()), 'private-marker'), 'route APIs preserve savepoints, omit aliases on replay and redact paths');
$pdo->rollBack();

$pdo->beginTransaction();
$security = null;
$check(authorization_change_user_status($pdo, 8, 'lock', 7, null, null, $security) === 'ok'
    && $security > 0 && (int)$events()[0]['authorization_audit_id'] === $security, 'status event links to the original security row');
$check(authorization_change_user_status($pdo, 7, 'lock', 7) === 'last_site_owner' && count($events()) === 1,
    'rejected owner change produces no action event');
$pdo->rollBack();
$check(!$events() && !(int)$pdo->query('SELECT COUNT(*) FROM authorization_audit_log')->fetchColumn(), 'nested security and action logs roll back together');
settings_set($pdo, 'audit_dashboard_actions_enabled', '0');
audit_transaction($pdo, $change);
$check(!$events() && (int)$pdo->query('SELECT COUNT(parent_id) FROM categories')->fetchColumn() === 2,
    'disabled actor logging still commits the real mutation');
$pdo->beginTransaction();
$pdo->exec("INSERT INTO permissions(permission_key,provider,resource,action,label) VALUES ('plugin.sample.read','sample','sample','read','private-marker')");
$before = audit_plugin_policy($pdo);
$pdo->exec("INSERT INTO role_permissions(role_id,permission_key,scope) VALUES (8,'plugin.sample.read','global')");
$after = audit_plugin_policy($pdo);
foreach ([$before,$after] as $old) {
    audit_mutation($pdo, null, 'plugin_permission', 'synced', 'plugin.sample.read', 'core.plugin_sync',
        $old['plugin.sample.read'], $after['plugin.sample.read']);
}
$check(count($events()) === 1 && $events()[0]['actor_user_id'] === null && $events()[0]['session_correlation_id'] === null
    && !str_contains(json_encode($events()), 'private-marker'), 'system policy change is once-only and independent of the dashboard switch');
$pdo->rollBack();
settings_set($pdo, 'audit_dashboard_actions_enabled', '1');
$pdo->beginTransaction();
$before = audit_assignment_snapshot($pdo);
$pdo->exec("INSERT INTO assignments(slot_key,theme_id,theme_file) VALUES ('header',1,'private-marker')");
audit_assignment_changes($pdo, 7, $before, audit_log_operation_id());
audit_assignment_changes($pdo, 7, audit_assignment_snapshot($pdo), audit_log_operation_id());
$check(array_column($events(), 'event_key') === ['theme.assignment_changed'] && !str_contains(json_encode($events()), 'private-marker'),
    'slot changes ignore unchanged selections and protect file names');
$pdo->rollBack();

$items = adiwira_bin_parse_undo_items([['id'=>31,'audit_id'=>400], ['id'=>15,'audit_id'=>200]]);
$check(asset_lifecycle_expected_audits(array_keys($items), array_values($items)) === [15=>200,31=>400],
    'nonsequential asset Undo IDs retain their exact security references');
$pdo->beginTransaction();
$operation = audit_log_operation_id();
audit_asset_action($pdo, 7, 'media', 'restored', [15,31,31], $operation, [15=>200,31=>400], true);
$check(array_column($events(), 'authorization_audit_id') === [200,400]
    && json_decode($events()[0]['metadata'], true)['undo'] && $events()[1]['operation_id'] === $operation,
    'lifecycle event links, shared operation and Undo metadata survive projection');
$pdo->rollBack();

$pdo->exec("INSERT INTO roles (slug,name,is_system) VALUES ('admin','Admin',1)");
$check(authorization_recover_site_owner($pdo, 8) === 'ok' && authorization_recover_site_owner($pdo, 8) === 'unchanged'
    && array_column($events(), 'event_key') === ['user.ownership_recovered'] && $events()[0]['source'] === 'cli.recovery',
    'CLI recovery audits only the real promotion');

// Exercise the actual reset SQL with an inert plugin state publisher.
function plugins_all(): array { return []; }
function _plugin_write_disabled_names_already_locked(array $names): bool { return !$names; }
function plugin_reset_runtime_cache(): void {}
function __(string $text): string { return $text; }
require_once $root . '/dashboard/admin/update/_reset_service.php';
$pdo->exec("INSERT INTO sidebar_zones (name,slug,is_primary) VALUES ('Primary','primary',1)");
$pdo->exec("INSERT INTO menus (name,slug,is_default) VALUES ('Default','default',1)");
cms_reinstall_hard_reset($pdo, 7);
$check(array_column($events(), 'event_key') === ['user.ownership_recovered','cms.reset']
    && (int)$pdo->query('SELECT COUNT(*) FROM assignments')->fetchColumn() === 4
    && (int)$pdo->query('SELECT COUNT(*) FROM sidebar_zone_items')->fetchColumn() === 2,
    'hard reset commits one aggregate action with the new presentation state');
