<?php

declare(strict_types=1);

/**
 * Inställningar, databaslås, indexnamn och påminnelsekolumner.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_settings_put(PDO $pdo, string $driver, string $key, string $value): bool
{
    try {
        if ($driver === 'mysql') {
            $sql = 'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)';
        } else {
            $sql = 'INSERT INTO settings ("key", value) VALUES (?, ?) ON CONFLICT("key") DO UPDATE SET value = excluded.value';
        }
        $pdo->prepare($sql)->execute([$key, $value]);
        flow_settings_cache_store($pdo, $driver, $key, $value);

        return true;
    } catch (Throwable) {
        flow_settings_cache_forget($pdo, $driver, $key);

        return false;
    }
}

function flow_db_lock_name(string $name): string
{
    $name = strtolower(trim($name));
    if (preg_match('/\A[a-z0-9_]{1,64}\z/', $name) !== 1) {
        return 'flow_lock';
    }

    return $name;
}

/**
 * Tagna lås per anslutning (namn => true för GET_LOCK, namn => flock-handtag för SQLite).
 * Posten följer PDO:n: när anslutningen frigörs släpps MySQL-låset av servern och
 * SQLite-handtaget stängs, så ett lås kan inte stå kvar på ett återanvänt objekt-id.
 *
 * @return array<string, mixed>
 */
function flow_db_lock_bag(PDO $pdo): array
{
    return flow_pdo_cache('db_locks')[$pdo] ?? [];
}

function flow_db_lock_file(PDO $pdo, string $name): string
{
    $file = '';
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $row = $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $file = (string) ($row['file'] ?? '');
            }
        }
    } catch (Throwable) {
        $file = '';
    }
    if ($file === '') {
        $file = sys_get_temp_dir() . '/flow-lock-' . spl_object_id($pdo);
    }

    return $file . '.' . $name . '.lock';
}

function flow_ensure_reminder_ort_column(PDO $pdo, string $driver): void
{
    $type = $driver === 'mysql' ? 'VARCHAR(191) DEFAULT NULL' : 'TEXT';
    flow_ensure_table_columns($pdo, 'reminders', ['ort' => $type], $driver);
}

function flow_ensure_reminder_postal_column(PDO $pdo, string $driver): void
{
    $type = $driver === 'mysql' ? 'VARCHAR(16) DEFAULT NULL' : 'TEXT';
    flow_ensure_table_columns($pdo, 'reminders', ['postal' => $type], $driver);
}

function flow_ensure_reminder_tap_columns(PDO $pdo, string $driver): void
{
    $type = $driver === 'mysql' ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0';
    flow_ensure_table_columns($pdo, 'reminders', [
        'ringt' => $type,
        'pratat' => $type,
        'mailat' => $type,
        'smsat' => $type,
    ], $driver);
}

function flow_ensure_reminder_apple_columns(PDO $pdo, string $driver): void
{
    flow_ensure_table_columns($pdo, 'reminders', [
        'flagged' => $driver === 'mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
        'tags' => 'TEXT',
    ], $driver);
}
