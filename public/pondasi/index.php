<?php
// pondasi/index.php — Jyavani CMS one-time web installer
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');

// ---------- paths ----------
$configuredBackend = trim((string)getenv('BACKEND_PATH'));
$cfgDir = $configuredBackend !== '' ? realpath($configuredBackend) : realpath(__DIR__ . '/../../cfg');
if ($cfgDir === false || !is_dir($cfgDir)) {
    throw new RuntimeException('Backend path not configured. Set BACKEND_PATH to the absolute cfg directory.');
}
$projectRoot = dirname($cfgDir);
$publicDir = realpath(__DIR__ . '/..');
if ($publicDir === false) throw new RuntimeException('Public directory could not be resolved.');
if (str_contains($publicDir, "\n") || str_contains($publicDir, "\r") || str_contains($publicDir, "\0")) {
    throw new RuntimeException('Public directory contains unsupported characters.');
}
$envFile = $cfgDir . '/.env';
$schemaDir = $projectRoot . '/schema';
$sessionDir = $cfgDir . '/var/sessions';
require_once $cfgDir . '/helpers/time_helpers.php';
require_once $cfgDir . '/helpers/url_helpers.php';
require_once $cfgDir . '/installer_demo.php';
date_default_timezone_set(app_timezone_default_id());
$normalizedProjectRoot = str_replace('\\', '/', $projectRoot);
if (PHP_OS_FAMILY === 'Linux' && preg_match('#^/mnt/[a-z](?:/|$)#i', $normalizedProjectRoot) === 1) {
    // DrvFS permission and locking semantics vary by WSL mount options. Keep
    // PHP sessions on the native Linux filesystem while source stays on Windows.
    $sessionDir = rtrim(sys_get_temp_dir(), '/\\') . '/jyavani-sessions-' . substr(hash('sha256', $normalizedProjectRoot), 0, 16);
}

// ---------- lock check ----------
function is_installed(): bool {
    global $envFile;
    if (!is_file($envFile)) return false;
    $raw = file_get_contents($envFile);
    return preg_match('/^SESSION_SECRET\s*=\s*[^\s]+/m', $raw) === 1;
}
if (is_installed()) {
    if (!defined('PUBLIC_PATH')) define('PUBLIC_PATH', $publicDir);
    chdir($publicDir);
    require $publicDir . '/router.php';
    exit;
}

// ---------- helpers ----------
function random_secret(): string { return bin2hex(random_bytes(32)); }

function split_sql_statements(string $sql): array {
    $statements = [];
    $current = '';
    $inString = false;
    $stringChar = '';
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $prev = $i > 0 ? $sql[$i - 1] : '';
        if ($inString) {
            if ($ch === $stringChar && $prev !== '\\') {
                $inString = false;
            }
            $current .= $ch;
        } elseif ($ch === "'" || $ch === '"') {
            $inString = true;
            $stringChar = $ch;
            $current .= $ch;
        } elseif ($ch === ';') {
            $trimmed = trim($current);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $current = '';
        } else {
            $current .= $ch;
        }
    }
    $trimmed = trim($current);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }
    return $statements;
}

function installer_execute_sql_statement(PDO $pdo, string $sql): void {
    $statement = $pdo->query($sql);
    if (!$statement instanceof PDOStatement) return;
    do {
        while ($statement->fetch(PDO::FETCH_NUM) !== false) {
        }
    } while ($statement->nextRowset());
    $statement->closeCursor();
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function installer_request_is_https(): bool {
    $https = strtolower(trim((string)($_SERVER['HTTPS'] ?? '')));
    return $https !== '' && $https !== 'off' && $https !== '0';
}

function verify_session_storage(string $directory): void {
    if (!runtime_private_directory($directory)) {
        throw new RuntimeException('Direktori session tidak dapat dibaca dan ditulis oleh PHP-FPM.');
    }
    if (session_status() !== PHP_SESSION_NONE) {
        throw new RuntimeException('Session handler tidak tersedia untuk pengujian installer.');
    }

    $oldName = session_name();
    $oldSaveHandler = (string)ini_get('session.save_handler');
    $oldSavePath = (string)ini_get('session.save_path');
    $oldUseCookies = (string)ini_get('session.use_cookies');
    $oldStrictMode = (string)ini_get('session.use_strict_mode');
    $probeId = bin2hex(random_bytes(16));
    $probeFile = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $probeId;
    $marker = bin2hex(random_bytes(16));

    try {
        ini_set('session.save_handler', 'files');
        ini_set('session.save_path', sprintf('0;%04o;%s', runtime_private_mode(0660), $directory));
        ini_set('session.use_cookies', '0');
        ini_set('session.use_strict_mode', '0');
        session_name('pondasi_storage_probe');
        session_id($probeId);
        if (!@session_start() || session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException('PHP session handler tidak dapat membuka session storage.');
        }
        $_SESSION = ['storage_probe' => $marker];
        if (!session_write_close()) {
            throw new RuntimeException('PHP session handler tidak dapat menyimpan session.');
        }
        $stored = @file_get_contents($probeFile);
        if (!is_string($stored) || $stored === '' || !str_contains($stored, $marker)
            || is_link($probeFile) || (fileperms($probeFile) & (runtime_storage_model() === 'single' ? 0077 : 0007))) {
            throw new RuntimeException('PHP session handler menghasilkan file kosong atau tidak dapat dibaca kembali.');
        }
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
        @unlink($probeFile);
        session_id('');
        session_name($oldName);
        ini_set('session.save_handler', $oldSaveHandler);
        ini_set('session.save_path', $oldSavePath);
        ini_set('session.use_cookies', $oldUseCookies);
        ini_set('session.use_strict_mode', $oldStrictMode);
    }
}

function input(string $name, string $label, string $type = 'text', string $default = '', string $hint = ''): string {
    $val = h($_POST[$name] ?? $default);
    $tip = $hint ? '<p class="hint">' . h($hint) . '</p>' : '';
    return '<label>' . h($label) . '<input type="' . $type . '" name="' . h($name) . '" value="' . $val . '" required>' . $tip . '</label>';
}

function pass(string $name, string $label): string {
    return '<label>' . h($label) . '<input type="password" name="' . h($name) . '" required minlength="6"></label>';
}

function installer_mysql_identifier(string $value): ?string {
    if (preg_match('/\A[a-zA-Z0-9_$-]{1,64}\z/', $value) !== 1) return null;
    return '`' . str_replace('`', '``', $value) . '`';
}

// ---------- process ----------
$step = (int)($_POST['_step'] ?? 1);
$error = '';
$installerSiteUrlDefault = app_observed_request_origin() ?? '';

$storageModel = '';
$storageWarnings = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($step, [1, 2], true)) {
    try {
        $storageModel = runtime_install_model($cfgDir);
        if (!putenv('RUNTIME_PERMISSION_MODEL=' . $storageModel)) throw new RuntimeException();
        $lockDirectory = runtime_lock_directory($cfgDir);
        if (!runtime_private_directory($cfgDir . '/var') || !str_starts_with($lockDirectory, '/')
            || !is_dir(dirname($lockDirectory)) || (fileperms(dirname($lockDirectory)) & 0002)
            || !runtime_private_directory($lockDirectory)) throw new RuntimeException();
        verify_session_storage($sessionDir);
        $checks = runtime_storage_checks($cfgDir, $publicDir, $sessionDir, true);
        if (!$checks['runtime'] || !$checks['lock'] || !$checks['sessions'] || !$checks['replace']) throw new RuntimeException();
        if (!$checks['updates']) $storageWarnings[] = 'Periksa izin direktori Core dan ZipArchive sebelum memperbarui dari dashboard.';
        if (!$checks['extensions']) $storageWarnings[] = 'Pemasangan plugin atau tema melalui dashboard mungkin memerlukan bantuan penyedia hosting.';
        if (!$checks['uploads']) $storageWarnings[] = 'Periksa izin penyimpanan unggahan dan file privat.';
    } catch (Throwable $errorDetail) {
        $step = 1;
        $error = 'Pemeriksaan penyimpanan gagal. Periksa pemilik dan izin cfg/var, penyimpanan sesi, dukungan flock dan penggantian file di hosting Anda.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === '') {
    // step 1 → 2: DB config + schema + Site Owner
    if ($step === 1) {
        $dbHost = trim($_POST['DB_HOST'] ?? 'localhost');
        $dbPort = trim($_POST['DB_PORT'] ?? '3306');
        $dbName = trim($_POST['DB_NAME'] ?? '');
        $dbUser = trim($_POST['DB_USER'] ?? '');
        $dbPass = $_POST['DB_PASS'] ?? '';

        $quotedDbName = installer_mysql_identifier($dbName);
        if ($dbName === '' || $dbUser === '') {
            $error = 'Nama database dan username wajib diisi.';
        } elseif (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,254}\z/', $dbHost) !== 1) {
            $error = 'Host database mengandung karakter yang tidak didukung.';
        } elseif (ctype_digit($dbPort) === false || (int)$dbPort < 1 || (int)$dbPort > 65535) {
            $error = 'Port database harus berupa angka antara 1 dan 65535.';
        } elseif ($quotedDbName === null) {
            $error = 'Nama database hanya boleh berisi huruf, angka, dolar, garis bawah, atau tanda hubung.';
        } else {
            try {
                $pdo = new PDO("mysql:host={$dbHost};port={$dbPort};charset=utf8mb4", $dbUser, $dbPass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
                ]);
                $pdo->exec("CREATE DATABASE IF NOT EXISTS {$quotedDbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $pdo->exec("USE {$quotedDbName}");
                app_db_set_session_timezone($pdo, app_timezone_default_id());

                // Ensure backslash is escape char (remove NO_BACKSLASH_ESCAPES if set)
                $pdo->exec("SET SESSION sql_mode = REPLACE(@@SESSION.sql_mode, 'NO_BACKSLASH_ESCAPES', '')");

                $defaultSql = $schemaDir . '/default.sql';
                $sql = file_get_contents($defaultSql);
                if ($sql === false) throw new RuntimeException('default.sql tidak ditemukan');
                $sql = str_replace("\\\\'", "''", $sql);
                $stmts = split_sql_statements($sql);
                foreach ($stmts as $stmt) {
                    installer_execute_sql_statement($pdo, $stmt);
                }

                // Authorization seeds are maintained by the idempotent migration so fresh
                // installs and existing sites receive exactly the same permission catalog.
                $authorizationMigration = $schemaDir . '/migrations/013-dynamic-authorization.sql';
                if (!is_file($authorizationMigration)) {
                    throw new RuntimeException('Migrasi otorisasi wajib tidak ditemukan.');
                }
                $authorizationSql = file_get_contents($authorizationMigration);
                if ($authorizationSql === false) {
                    throw new RuntimeException('Migrasi otorisasi tidak dapat dibaca.');
                }
                // The current fresh-install schema already carries the structural
                // authorization columns and index. Keep the migration's seeds and
                // compatibility ALTERs for older baselines, but do not replay an
                // ALTER that the fresh schema has already materialized.
                $authorizationColumnsQuery = $pdo->query(
                    "SELECT COLUMN_NAME
                     FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'users'
                       AND COLUMN_NAME IN ('is_site_owner', 'site_owner_previous_role')"
                );
                $authorizationColumns = $authorizationColumnsQuery->fetchAll(PDO::FETCH_COLUMN);
                $authorizationColumnsQuery->closeCursor();
                $authorizationColumns = array_fill_keys(array_map('strval', $authorizationColumns), true);
                $authorizationIndexQuery = $pdo->query(
                    "SELECT COUNT(*)
                     FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'users'
                       AND INDEX_NAME = 'idx_users_site_owner_active'"
                );
                $authorizationIndex = (int)$authorizationIndexQuery->fetchColumn() > 0;
                $authorizationIndexQuery->closeCursor();

                foreach (split_sql_statements($authorizationSql) as $authorizationStatement) {
                    $normalizedAuthorizationStatement = trim($authorizationStatement);
                    if (isset($authorizationColumns['is_site_owner'])
                        && str_starts_with($normalizedAuthorizationStatement, 'ALTER TABLE `users`')
                        && str_contains($normalizedAuthorizationStatement, 'ADD COLUMN `is_site_owner`')) {
                        continue;
                    }
                    if (isset($authorizationColumns['site_owner_previous_role'])
                        && str_starts_with($normalizedAuthorizationStatement, 'ALTER TABLE `users`')
                        && str_contains($normalizedAuthorizationStatement, 'ADD COLUMN `site_owner_previous_role`')) {
                        continue;
                    }
                    if ($authorizationIndex
                        && str_starts_with($normalizedAuthorizationStatement, 'ALTER TABLE `users`')
                        && str_contains($normalizedAuthorizationStatement, 'ADD INDEX `idx_users_site_owner_active`')) {
                        continue;
                    }
                    installer_execute_sql_statement($pdo, $authorizationStatement);
                }
                $contentPolicyMigration = $schemaDir . '/migrations/019-content-readonly-attribution.sql';
                if (!is_file($contentPolicyMigration)) {
                    throw new RuntimeException('Migrasi kebijakan konten wajib tidak ditemukan.');
                }
                $contentPolicySql = file_get_contents($contentPolicyMigration);
                if ($contentPolicySql === false) {
                    throw new RuntimeException('Migrasi kebijakan konten tidak dapat dibaca.');
                }
                foreach (split_sql_statements($contentPolicySql) as $contentPolicyStatement) {
                    installer_execute_sql_statement($pdo, $contentPolicyStatement);
                }

                // Import translation seed data (id + de)
                $translationsSql = $schemaDir . '/translations.sql';
                if (is_file($translationsSql)) {
                    $tsql = file_get_contents($translationsSql);
                    if ($tsql !== false) {
                        $tsql = str_replace("\\\\'", "''", $tsql);
                        $tstmts = split_sql_statements($tsql);
                        foreach ($tstmts as $tstmt) {
                            installer_execute_sql_statement($pdo, $tstmt);
                        }
                    }
                }

                // Seed schema_migrations: mark all existing migrations as applied
                $migrationsDir = $schemaDir . '/migrations';
                if (is_dir($migrationsDir)) {
                    $mfiles = glob($migrationsDir . '/*.sql');
                    if ($mfiles) {
                        sort($mfiles);
                        $pdo->exec("CREATE TABLE IF NOT EXISTS `schema_migrations` (
                            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                            `migration` varchar(255) NOT NULL,
                            `batch` int(10) unsigned NOT NULL DEFAULT 1,
                            `executed_at` datetime NOT NULL DEFAULT current_timestamp(),
                            PRIMARY KEY (`id`),
                            UNIQUE KEY `uq_migration` (`migration`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                        $insMig = $pdo->prepare("INSERT IGNORE INTO schema_migrations (migration, batch) VALUES (?, 0)");
                        foreach ($mfiles as $mfile) {
                            $insMig->execute([basename($mfile)]);
                        }
                    }
                }

                $step = 2;
                // carry DB creds forward
                $dbFields = [
                    'DB_HOST' => $dbHost, 'DB_PORT' => $dbPort,
                    'DB_NAME' => $dbName, 'DB_USER' => $dbUser, 'DB_PASS' => $dbPass,
                ];
            } catch (Throwable $e) {
                $error = 'Gagal: ' . $e->getMessage();
            }
        }
    }

    // step 2 → 3: create the initial Site Owner
    elseif ($step === 2) {
        $siteTitle  = trim($_POST['site_title'] ?? '');
        $siteDesc   = trim($_POST['site_description'] ?? '');
        $siteUrl    = trim($_POST['site_url'] ?? '');
        $adminEmail = trim($_POST['admin_email'] ?? '');
        $adminUser  = trim($_POST['admin_user'] ?? '');
        $adminPass  = $_POST['admin_pass'] ?? '';
        $adminName  = trim($_POST['admin_name'] ?? '');

        $normalizedSiteUrl = app_normalize_site_url($siteUrl);
        if ($adminEmail === '' || $adminPass === '' || strlen($adminPass) < 6 || $adminUser === '' || $adminName === '' || $siteTitle === '' || $siteUrl === '') {
            $error = 'Semua field wajib diisi. Password minimal 6 karakter.';
        } elseif ($normalizedSiteUrl === null) {
            $error = 'URL Situs harus berupa origin HTTP atau HTTPS tanpa path, query, fragment, atau kredensial.';
        } else {
            $siteUrl = $normalizedSiteUrl;
            $dbFields = [];
            foreach (['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS'] as $k) {
                $dbFields[$k] = $_POST[$k] ?? '';
            }

            try {
                $demoAssetOperation = null;
                $dsn = "mysql:host={$dbFields['DB_HOST']};port={$dbFields['DB_PORT']};dbname={$dbFields['DB_NAME']};charset=utf8mb4";
                $pdo = new PDO($dsn, $dbFields['DB_USER'], $dbFields['DB_PASS'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                app_db_set_session_timezone($pdo, app_timezone_default_id());
                $pdo->beginTransaction();

                $hash = password_hash($adminPass, PASSWORD_DEFAULT);
                $existingOwner = $pdo->prepare(
                    'SELECT id FROM users WHERE email = :email OR username = :username FOR UPDATE'
                );
                $existingOwner->execute([':email' => $adminEmail, ':username' => $adminUser]);
                $matchingOwnerIds = array_map('intval', $existingOwner->fetchAll(PDO::FETCH_COLUMN));
                if (count($matchingOwnerIds) > 1) {
                    throw new RuntimeException('Email dan username terhubung ke akun yang berbeda.');
                }

                if ($matchingOwnerIds !== []) {
                    $siteOwnerId = $matchingOwnerIds[0];
                    $st = $pdo->prepare(
                        "UPDATE users
                         SET email = ?, username = ?, password = ?, name = ?, role = 'admin',
                             is_site_owner = 1, is_deleted = 0, is_locked = 0, updated_at = NOW()
                         WHERE id = ?"
                    );
                    $st->execute([$adminEmail, $adminUser, $hash, $adminName, $siteOwnerId]);
                    $revokeSessions = $pdo->prepare(
                        "UPDATE user_sessions
                         SET revoked_at_utc = :revoked_at_utc,
                             revoked_by_user_id = :user_id,
                             revoke_reason = 'installer_reset'
                         WHERE user_id = :user_id AND revoked_at_utc IS NULL"
                    );
                    $revokeSessions->execute([
                        ':revoked_at_utc' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
                        ':user_id' => $siteOwnerId,
                    ]);
                } else {
                    $st = $pdo->prepare(
                        "INSERT INTO users
                            (email,username,password,name,role,is_site_owner,is_deleted,is_locked,created_at,updated_at)
                         VALUES (?,?,?,?,'admin',1,0,0,NOW(),NOW())"
                    );
                    $st->execute([$adminEmail, $adminUser, $hash, $adminName]);
                    $siteOwnerId = (int)$pdo->lastInsertId();
                }

                $clearRoles = $pdo->prepare('DELETE FROM user_roles WHERE user_id = :user_id');
                $clearRoles->execute([':user_id' => $siteOwnerId]);

                $assignRole = $pdo->prepare(
                    "INSERT INTO user_roles (user_id, role_id, assigned_by)
                     SELECT :user_id, id, :assigned_by FROM roles WHERE slug = 'admin' LIMIT 1"
                );
                $assignRole->execute([
                    ':user_id' => $siteOwnerId,
                    ':assigned_by' => $siteOwnerId,
                ]);
                if ($assignRole->rowCount() !== 1) {
                    throw new RuntimeException('Role Administrator tidak tersedia.');
                }

                $defaultCategoryRows = $pdo->query('SELECT id, slug FROM categories WHERE id IN (1, 2, 3, 4) ORDER BY id FOR UPDATE');
                $defaultCategoryIdentity = $defaultCategoryRows ? $defaultCategoryRows->fetchAll(PDO::FETCH_KEY_PAIR) : [];
                if ($defaultCategoryIdentity !== [1 => 'panduan', 2 => 'keamanan', 3 => 'pengembangan', 4 => 'sistem']) {
                    throw new RuntimeException('Identitas kategori bawaan tidak valid.');
                }
                $bindDefaultCategories = $pdo->prepare('UPDATE categories SET created_by = :owner WHERE id IN (1, 2, 3, 4)');
                $bindDefaultCategories->execute([':owner' => $siteOwnerId]);

                $auditOwner = $pdo->prepare(
                    "INSERT INTO authorization_audit_log
                        (actor_user_id, subject_user_id, event_key, resource_type, resource_id)
                     VALUES (:actor, :subject, 'site_owner.installed', 'user', :resource_id)"
                );
                $auditOwner->execute([
                    ':actor' => $siteOwnerId,
                    ':subject' => $siteOwnerId,
                    ':resource_id' => (string)$siteOwnerId,
                ]);

                // save site settings
                $st = $pdo->prepare("REPLACE INTO settings (`key`, `value`, `autoload`) VALUES (?, ?, 1)");
                $st->execute(['site_title', $siteTitle]);
                $st->execute(['site_description', $siteDesc]);
                $st->execute(['site_url', $siteUrl]);
                $st->execute(['admin_path', 'dashboard']);
                $st->execute(['login_path', 'login']);
                $st->execute(['register_path', 'register']);
                $st->execute(['site_timezone', app_timezone_default_id()]);
                $st->execute(['date_format', app_date_format_default()]);
                $st->execute(['time_format', app_time_format_default()]);
                $st->execute(['content_scheduling_enabled', '0']);

                // write .env
                $sessionName = 'sess_' . bin2hex(random_bytes(4));
                $isHttps = installer_request_is_https();

                $envContent = "# Database\n"
                    . "DB_HOST={$dbFields['DB_HOST']}\nDB_PORT={$dbFields['DB_PORT']}\n"
                    . "DB_NAME={$dbFields['DB_NAME']}\nDB_USER={$dbFields['DB_USER']}\n"
                    . "DB_PASS={$dbFields['DB_PASS']}\n"
                    . "\n# Absolute deployed web root (may be outside the project directory)\nPUBLIC_PATH={$publicDir}\n"
                    . "\n# Optional deployment override for the canonical Site URL stored in the database\nAPP_SITE_URL=\n"
                    . "\n# reCAPTCHA (v2 checkbox)\nRECAPTCHA_SITEKEY=\nRECAPTCHA_SECRET=\n"
                    . "\n# Web Debug 1 for activate\nAPP_DEBUG=0\n"
                    . "RUNTIME_PERMISSION_MODEL={$storageModel}\n"
                    . "\n# Session / Cookie (WSL /mnt projects use native Linux storage automatically)\nSESSION_SAVE_PATH={$sessionDir}\n"
                    . "SESSION_LIFETIME=604800\nSESSION_IDLE_TIMEOUT=1800\n"
                    . "SESSION_COOKIE_SAMESITE=Lax\n"
                    . "\n# Session cookie name\nSESSION_NAME={$sessionName}\n"
                    . "\n# Cookie domain (host-only is safest and supports local aliases)\nSESSION_COOKIE_DOMAIN=\n"
                    . "\n# Paths where cookies are valid\nSESSION_COOKIE_PATH=/\n"
                    . "\n# Disable PHP automatic session cookie\nSESSION_PHP_COOKIE_DISABLED=1\n"
                    . "\n# Security / Debug\nSESSION_DEBUG=0\nFORCE_HTTPS=" . ($isHttps ? '1' : '0') . "\n"
                    . "\n# Allow insecure cookies even if FORCE_HTTPS=1 (dev only)\nSESSION_ALLOW_INSECURE_COOKIES=" . ($isHttps ? '0' : '1') . "\n"
                    . "\n# Strong random secret for stateless CSRF\nSESSION_SECRET=" . random_secret() . "\n"
                    . "\n# HMAC protection for native session files\nSESSION_INTEGRITY_SECRET=" . random_secret() . "\n"
                    . "\n# Token secret for private file signed URLs\nPRIVATE_FILE_TOKEN_SECRET=" . random_secret() . "\n";

                // Optional demo content
                $installDemo = (int)($_POST['install_demo'] ?? 0) === 1;
                if ($installDemo) {
                    $demoSql = $schemaDir . '/demo.sql';
                    if (!is_file($demoSql)) throw new RuntimeException('Seed konten demo wajib tidak ditemukan.');
                    $dsql = file_get_contents($demoSql);
                    if ($dsql === false || trim($dsql) === '') throw new RuntimeException('Seed konten demo tidak dapat dibaca.');
                    $dsql = str_replace("\\\\'", "''", $dsql);
                    $dstmts = split_sql_statements($dsql);
                    if ($dstmts === []) throw new RuntimeException('Seed konten demo kosong.');

                    $pdo->exec('SET @jyavani_demo_owner_id = ' . (int)$siteOwnerId);
                    try {
                        foreach ($dstmts as $dstmt) {
                            installer_execute_sql_statement($pdo, $dstmt);
                        }
                    } finally {
                        try {
                            $pdo->exec('SET @jyavani_demo_owner_id = NULL');
                        } catch (Throwable $clearError) {
                            error_log('Pondasi could not clear the demo owner variable: ' . $clearError->getMessage());
                        }
                    }
                    $demoAssetsDir = $schemaDir . '/demo-assets';
                    $demoAssetOperation = pondasi_demo_assets_publish($demoAssetsDir, $publicDir);
                }

                $pdo->commit();
                $demoAssetOperation = null;

                $envStage = $cfgDir . '/.pondasi-env-' . bin2hex(random_bytes(12));
                $handle = runtime_create_file($envStage, runtime_private_mode(0640));
                $written = false;
                if ($handle) {
                    try {
                        $written = fwrite($handle, $envContent) === strlen($envContent) && fflush($handle)
                            && (!function_exists('fsync') || fsync($handle));
                    } finally { fclose($handle); }
                    $written = $written && !is_link($envFile) && !is_installed() && @rename($envStage, $envFile);
                    if (!$written) @unlink($envStage);
                }
                if (!$written) {
                    $manualEnv = $envContent;
                    $step = 3; // show manual copy
                } else {
                    $step = 4; // done
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (isset($demoAssetOperation) && is_array($demoAssetOperation)) {
                    pondasi_demo_assets_rollback($demoAssetOperation);
                }
                $error = 'Gagal: ' . $e->getMessage();
            }
        }
    }
}

// ---------- render ----------
function render(string $title, string $body): void {
    ?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h($title)?></title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;background:#f0f2f5;color:#1a1a2e;min-height:100vh;display:flex;align-items:center;justify-content:center}
.wrap{width:100%;max-width:520px;padding:20px}
.card{background:#fff;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.06);padding:32px}
.logo{text-align:center;margin-bottom:20px}
.logo h1{font-size:1.5rem;font-weight:700}
.logo p{color:#64748b;font-size:.875rem}
.steps{display:flex;justify-content:center;gap:8px;margin-bottom:24px}
.steps span{width:10px;height:10px;border-radius:50%;background:#e2e8f0}
.steps span.on{background:#6366f1}
.steps span.ok{background:#22c55e}
label{display:block;margin-bottom:14px;font-size:.8125rem;font-weight:600;color:#334155}
input{display:block;width:100%;margin-top:4px;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:.9375rem}
input:focus{outline:none;border-color:#6366f1;box-shadow:0 0 0 3px rgba(99,102,241,.15)}
.hint{font-weight:400;font-size:.75rem;color:#94a3b8;margin-top:2px}
.g2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.alert{padding:10px 14px;border-radius:8px;font-size:.8125rem;margin-bottom:16px;background:#fef2f2;color:#991b1b}
.alert.ok{background:#f0fdf4;color:#166534}
.btn{display:block;width:100%;padding:12px;border:none;border-radius:8px;font-size:.9375rem;font-weight:600;cursor:pointer;background:#6366f1;color:#fff;margin-top:8px}
.btn:hover{background:#4f46e5}
pre{background:#1e293b;color:#e2e8f0;padding:16px;border-radius:8px;font-size:.75rem;overflow-x:auto;white-space:pre-wrap;word-break:break-all;margin-bottom:16px}
.fin{font-size:3rem;text-align:center;margin-bottom:8px}
</style>
</head>
<body>
<div class="wrap">
<div class="logo"><h1>Jyavani CMS</h1><p><?=h($title)?></p></div>
<div class="card"><?=$body?></div>
</div>
</body>
</html><?php
}

// ---------- build body ----------
if ($step === 1) {
    // Keep manual deployments possible. Never widen code permissions from a web request.
    $blocked = [];
    foreach (['./' => $projectRoot, 'tools/' => $projectRoot . '/tools', 'cfg/' => $cfgDir,
              'app/' => $projectRoot . '/app', 'dashboard/' => $projectRoot . '/dashboard',
              'schema/' => $schemaDir, 'public/' => $publicDir] as $label => $dir) {
        if ($label === 'tools/' && !file_exists($dir) && !is_link($dir)) continue;
        if (is_link($dir) || !is_dir($dir) || !is_writable($dir) || (DIRECTORY_SEPARATOR === '/' && !is_executable($dir))) {
            $blocked[] = $label;
        }
    }
    $s = '<div class="steps"><span class="on"></span><span></span><span></span></div>'
        . ($error ? '<div class="alert">' . h($error) . '</div>' : '')
        . ($blocked ? '<div class="alert">Pembaruan dari dashboard memerlukan akses tulis PHP ke direktori berikut. '
            . h(implode(', ', $blocked)) . ' (./ berarti folder utama CMS). Periksa grup dan izin direktori di server sebelum mengaktifkan pembaruan.</div>' : '')
        . '<p style="margin-bottom:16px;font-size:.875rem;color:#475569;">Masukkan detail database MySQL/MariaDB.</p>'
        . '<form method="post"><input type="hidden" name="_step" value="1">'
        . input('DB_HOST','Host','text','localhost','Server database')
        . '<div class="g2">'
        . input('DB_PORT','Port','text','3306')
        . input('DB_NAME','Nama Database','text','','Contoh: jyavani_cms')
        . '</div>'
        . input('DB_USER','Username','text','','Contoh: root')
        . input('DB_PASS','Password','password')
        . '<button class="btn" type="submit">Lanjutkan →</button></form>';
    render('Instalasi — Langkah 1', $s);

} elseif ($step === 2) {
    // carry DB creds via hidden fields
    $hfields = '';
    foreach (['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS'] as $k) {
        $v = h($_POST[$k] ?? '');
        $hfields .= '<input type="hidden" name="' . h($k) . '" value="' . $v . '">';
    }
    $s = '<div class="steps"><span class="ok"></span><span class="on"></span><span></span></div>'
        . ($storageModel !== '' ? '<p class="hint">Pemeriksaan sesi, penguncian dan penggantian file berhasil. Mode: ' . h($storageModel) . '.</p>' : '')
        . ($storageWarnings ? '<div class="alert">' . h(implode(' ', $storageWarnings)) . '</div>' : '')
        . ($error ? '<div class="alert">' . h($error) . '</div>' : '<div class="alert ok">Database berhasil dibuat.</div>')
        . '<p style="margin-bottom:16px;font-size:.875rem;color:#475569;">Konfigurasi situs dan akun Site Owner pertama.</p>'
        . '<form method="post"><input type="hidden" name="_step" value="2">' . $hfields
        . input('site_title','Judul Situs','text','','Nama website kamu')
        . input('site_description','Deskripsi Situs','text','','Tagline atau deskripsi singkat')
        . input('site_url','URL Situs','url',$installerSiteUrlDefault,'Konfirmasi origin deployment ini, contoh: https://example.com')
        . '<hr style="border:none;border-top:1px solid #e2e8f0;margin:20px 0">'
        . input('admin_email','Email Site Owner','email')
        . '<div class="g2">'
        . input('admin_user','Username Site Owner','text','','Nama akun untuk login')
        . input('admin_name','Nama Lengkap Site Owner','text','','Nama yang akan ditampilkan')
        . '</div>'
        . pass('admin_pass','Password Site Owner')
        . '<label style="display:flex;align-items:flex-start;gap:8px;font-weight:400;cursor:pointer;margin:8px 0 0;"><input type="checkbox" name="install_demo" value="1" style="width:auto;margin:2px 0 0"><span>Pasang konten demo lengkap<small style="display:block;color:#64748b;margin-top:2px;line-height:1.45">22 artikel, 3 halaman, kategori, media, dua Preset published, contoh sidebar, serta Theme Section preset-backed yang langsung tampil di homepage tema default.</small></span></label>'
        . '<div style="display:flex;gap:8px;margin-top:8px">'
        . '<a class="btn" href="/pondasi/" style="text-decoration:none;text-align:center;background:#94a3b8;flex:1">← Kembali</a>'
        . '<button class="btn" type="submit" style="flex:1">Selesai →</button></div></form>';
    render('Instalasi — Langkah 2', $s);

} elseif ($step === 3) {
    $s = '<div class="steps"><span class="ok"></span><span class="ok"></span><span class="on"></span></div>'
        . '<div class="alert">Tidak bisa menulis <code>cfg/.env</code> secara otomatis.</div>'
        . '<p style="font-size:.875rem;color:#475569;margin-bottom:12px;">Salin isi di bawah ke <code>cfg/.env</code>:</p>'
        . '<pre>' . h($manualEnv ?? '') . '</pre>'
        . '<p style="font-size:.8125rem;color:#94a3b8;text-align:center;">Setelah itu refresh halaman ini.</p>';
    render('Instalasi — Manual', $s);

} elseif ($step === 4) {
    $s = '<div class="steps"><span class="ok"></span><span class="ok"></span><span class="ok"></span></div>'
        . '<div class="fin">&#10004;</div>'
        . '<p style="text-align:center;font-size:1.125rem;font-weight:600;margin-bottom:4px;">Instalasi Selesai!</p>'
        . '<p style="text-align:center;color:#64748b;font-size:.875rem;margin-bottom:20px;">Hapus folder <code>pondasi/</code> dari server.</p>'
        . '<p style="text-align:center;font-size:.8125rem;color:#475569;margin-bottom:16px;">'
        . '<a href="/login/" style="color:#6366f1;">Login</a> &middot; '
        . '<a href="/dashboard/" style="color:#6366f1;">Dashboard</a>'
        . '</p>'
        . '<a class="btn" href="/login/" style="text-decoration:none;text-align:center;">Masuk ke Dashboard</a>';
    render('Instalasi Selesai', $s);

} else {
    http_response_code(404);
    echo '<!doctype html><meta charset="utf-8"><title>404</title><p>Not found.</p>';
}
