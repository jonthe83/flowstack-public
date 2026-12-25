<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Enda lagret i installationsguiden som kör SQL.
 * Schemat ligger i schema/mysql.php och flow_migrate_mysql. schema/sqlite.php är bara för testharnessen.
 * Den här filen öppnar anslutningen och räknar tabellerna. Pinnen i src/db.php rörs inte.
 */

function fs_sqlite_pdo(string $path): PDO
{
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Kan inte skapa mappen för SQLite-databasen.');
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    return $pdo;
}

function fs_install_repository_ping(PDO $pdo): void
{
    $pdo->query('SELECT 1');
}

/** Räknaren hanterar sqlite bara för testharnessen (endast testharnessen/CI, aldrig produktion). */
function fs_install_repository_table_count(PDO $pdo, string $driver): int
{
    if ($driver === 'sqlite') {
        return (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
    }

    return count($pdo->query('SHOW TABLES')->fetchAll());
}

/** (d) Skapar tabeller med appens egen migrering. Bootstrap laddas från install.php. */
function fs_migrate(string $root, array $db): void
{
    if (!function_exists('fs_install_require_bootstrap')) {
        throw new RuntimeException('Hittar inte src/bootstrap.php. Ligger install.php i appens rot?');
    }
    fs_install_require_bootstrap($root);
    $driver = (string) ($db['driver'] ?? 'mysql');
    if ($driver === 'sqlite') {
        $pdo = fs_sqlite_pdo((string) ($db['sqlite_path'] ?? ($root . '/data/.private/flowstack.sqlite')));
        if (!function_exists('flow_migrate_sqlite')) {
            throw new RuntimeException('Saknar flow_migrate_sqlite i src/db.php');
        }
        flow_migrate_sqlite($pdo);
        $n = fs_install_repository_table_count($pdo, 'sqlite');
    } elseif ($driver === 'mysql') {
        $pdo = fs_mysql_pdo($db['mysql']);
        if (!function_exists('flow_migrate_mysql')) {
            throw new RuntimeException('Saknar flow_migrate_mysql i src/db.php');
        }
        flow_migrate_mysql($pdo);
        $n = fs_install_repository_table_count($pdo, 'mysql');
    } else {
        throw new RuntimeException('Okänd databasdrivrutin.');
    }
    if ($n < 1) {
        throw new RuntimeException('Inga tabeller skapades.');
    }
    $_SESSION['tables'] = $n;
}

/**
 * Första admin som e-postkonto i tenant 1: raden i auth_users (lösenordshash och inloggningsadress) och adressen i
 * shared_login_emails (admin). Bootstrap är laddad av fs_migrate. Finns adressen redan kastas ett fel.
 */
function fs_install_repository_admin(PDO $pdo, string $email, string $password): void
{
    require_once dirname(__DIR__) . '/tenant_config/TenantConfigRepository.php';
    $driver = ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') ? 'sqlite' : 'mysql';
    flow_ensure_users($pdo, $driver);
    flow_ensure_auth_password_login($pdo, $driver);
    flow_ensure_tenant_config($pdo, $driver);
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $taken = $pdo->prepare('SELECT 1 FROM auth_login_emails WHERE email_normalized = ?');
        $taken->execute([$email]);
        if ($taken->fetchColumn() !== false) {
            throw new RuntimeException('Adressen har redan ett konto.');
        }
        $pdo->prepare('INSERT INTO auth_users (tenant_id, fp, hash, email, label, created_at, password_hash, password_set_at) VALUES (1, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([substr(hash('sha256', $hash), 0, 16), $hash, $email, 'admin', $now, $hash, $now]);
        $pdo->prepare('INSERT INTO auth_login_emails (email_normalized, auth_user_id, tenant_id, created_at) VALUES (?, ?, 1, ?)')
            ->execute([$email, (int) $pdo->lastInsertId(), $now]);
        (new FlowTenantConfigRepository($pdo))->addSharedLoginEmail(1, $email, false);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
