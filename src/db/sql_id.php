<?php

declare(strict_types=1);

/**
 * Id-generering, autoincrement, kolumnkopiering och insert-id.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Tabeller där store.php skapar rader utan id och läser lastInsertId().
 *
 * @return list<string>
 */
function flow_sql_autoincrement_tables(): array
{
    return ['reminders', 'bookings', 'customers', 'reminder_lists', 'offert_logg', 'salestack_order'];
}

function flow_sql_ident_ok(string $name): bool
{
    return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1;
}

/** @param array<string, bool> $set */
function flow_sql_id_generates_map(): WeakMap
{
    static $map;
    $map ??= new WeakMap();

    return $map;
}

function flow_sql_id_generates_cache_set(PDO $pdo, string $table, bool $generates): void
{
    $map = flow_sql_id_generates_map();
    $bag = isset($map[$pdo]) && is_array($map[$pdo]) ? $map[$pdo] : [];
    $bag[$table] = $generates;
    $map[$pdo] = $bag;
}

/**
 * Lägger AUTO_INCREMENT på id om den saknas, och sätter räknaren till MAX(id)+1.
 * Idempotent. Raderar inga rader och byter inga id. Misslyckad ALTER (t.ex. främmande nyckel)
 * lämnar tabellen orörd och returnerar false så insert kan sätta id själv.
 */
function flow_sql_ensure_autoincrement(PDO $pdo, ?string $only = null): bool
{
    try {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return false;
        }
    } catch (Throwable) {
        return false;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return false;
    }
    $tables = $only !== null ? [$only] : flow_sql_autoincrement_tables();
    $ok = true;
    foreach ($tables as $table) {
        if (!in_array($table, flow_sql_autoincrement_tables(), true)) {
            continue;
        }
        if (!flow_sql_ensure_autoincrement_table($pdo, $table)) {
            $ok = false;
        }
    }

    return $ok;
}

function flow_sql_autoincrement_gave_up(string $table, ?bool $set = null): bool
{
    static $gave = [];
    if ($set === true) {
        $gave[$table] = true;
    }

    return !empty($gave[$table]);
}

/**
 * Räknare som bara ökar. MAX(id)+1 återanvänder ett raderat högsta id.
 * Tabellen skapas före transaktionen: CREATE i MySQL committar implicit.
 */
function flow_sql_id_seq_ensure(PDO $pdo): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $map = flow_sql_id_generates_map();
    $bag = isset($map[$pdo]) && is_array($map[$pdo]) ? $map[$pdo] : [];
    if (!empty($bag['flow_id_seq'])) {
        return;
    }
    $driver = 'sqlite';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {
        $driver = 'sqlite';
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS flow_id_seq (
                name VARCHAR(64) NOT NULL,
                next_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS flow_id_seq (
                name TEXT NOT NULL PRIMARY KEY,
                next_id INTEGER NOT NULL
            )'
        );
    }
    $bag['flow_id_seq'] = true;
    $map[$pdo] = $bag;
}

/** Nuvarande AUTO_INCREMENT, eller null när den inte går att läsa. Sänks aldrig här. */
function flow_sql_mysql_autoincrement(PDO $pdo, string $table): ?int
{
    if (!flow_sql_ident_ok($table)) {
        return null;
    }
    try {
        $stmt = $pdo->query(
            'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $pdo->quote($table)
        );
        $value = $stmt ? $stmt->fetchColumn() : false;
    } catch (Throwable) {
        return null;
    }
    if ($value === false || $value === null || $value === '') {
        return null;
    }
    $current = (int) $value;

    return $current > 0 ? $current : null;
}

/**
 * Nästa id. Anropas inuti en transaktion. Räknaren i flow_id_seq går bara upp,
 * så ett raderat id inte kommer tillbaka. Befintliga rader uppdateras inte.
 */
function flow_sql_next_id_locked(PDO $pdo, string $table): int
{
    if (!flow_sql_ident_ok($table)) {
        throw new InvalidArgumentException('Ogiltig tabell.');
    }
    $driver = 'sqlite';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {
        $driver = 'sqlite';
    }
    $max = flow_sql_max_id($pdo, $table);
    $floor = $max < 0 ? 1 : $max + 1;
    if ($floor < 1) {
        $floor = 1;
    }
    if ($driver === 'mysql') {
        $pdo->prepare('INSERT INTO flow_id_seq (name, next_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE next_id = next_id')
            ->execute([$table, $floor]);
        $stmt = $pdo->prepare('SELECT next_id FROM flow_id_seq WHERE name = ? FOR UPDATE');
    } else {
        $pdo->prepare('INSERT INTO flow_id_seq (name, next_id) VALUES (?, ?) ON CONFLICT(name) DO NOTHING')
            ->execute([$table, $floor]);
        $stmt = $pdo->prepare('SELECT next_id FROM flow_id_seq WHERE name = ?');
    }
    $stmt->execute([$table]);
    $next = (int) $stmt->fetchColumn();
    $id = max($next, $floor, 1);
    $pdo->prepare('UPDATE flow_id_seq SET next_id = ? WHERE name = ?')->execute([$id + 1, $table]);

    return $id;
}

/**
 * MAX(id). För en tenant-tabell bara den aktuella kundens rader (spärren). shortcut: id är global tills nyckeln blir
 * (tenant_id, id); räknarna (AUTO_INCREMENT, flow_id_seq) är globala och går bara upp, och golvet höjer dem aldrig
 * felaktigt. En krock med en annan kunds id ger nyckelfel, aldrig överskrivning. Nycklarna är kvar globala efter KOM-34.
 */
function flow_sql_max_id(PDO $pdo, string $table): int
{
    if (!flow_sql_ident_ok($table)) {
        throw new InvalidArgumentException('Ogiltig tabell.');
    }
    if (flow_is_tenant_table($table)) {
        return (int) flow_tenant_query($pdo, 'SELECT COALESCE(MAX(id), 0) FROM ' . $table . ' WHERE tenant_id = ?')->fetchColumn();
    }
    $maxSql = 'SELECT COALESCE(MAX(id), 0) FROM `' . $table . '`';
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        $maxSql = 'SELECT COALESCE(MAX(id), 0) FROM ' . $table;
    }
    $maxStmt = $pdo->query($maxSql);

    return (int) ($maxStmt ? $maxStmt->fetchColumn() : 0);
}

/**
 * Saknade id-kolumnen värde? Bara kolumnen `id`: ett saknat tenant_id (eller annan kolumn) är ett annat fel och ska
 * inte leda till flow_sql_insert_explicit_id.
 */
function flow_sql_insert_missing_id(PDOException $e): bool
{
    $msg = $e->getMessage();

    return preg_match('/NOT NULL constraint failed: (?:\w+\.)?id\b|Field \'id\' does(?:n\'t| not) have a default value/', $msg) === 1;
}

/**
 * Kundkopior som contacts.drop_customer_fields kan ta bort. Kontakten via contact_id är källan.
 * Koden fungerar både med och utan kolumnerna. solkampanj_recipients är en egen lista
 * utanför kontakter och ingår inte.
 *
 * @return list<string>
 */
function flow_copy_columns(string $table): array
{
    return match ($table) {
        'reminders' => ['customer_name', 'email', 'phone', 'address', 'ort', 'postal'],
        'bookings' => ['customer_name', 'email', 'phone', 'address'],
        'inkorg_list' => ['customer_email'],
        default => [],
    };
}

function flow_copy_columns_forget(): void
{
    flow_pdo_cache('copy_cols', true);
    flow_pdo_cache('copy_dropped', true);
}

/** Inställningen som contacts.drop_customer_fields sätter. Schemat lägger då inte tillbaka kopiekolumnerna. */
function flow_copy_columns_marker_key(): string
{
    return 'contacts_drop_customer_fields';
}

function flow_copy_columns_dropped(PDO $pdo, string $table): bool
{
    return isset(flow_copy_columns_marker($pdo)[$table]);
}

/**
 * SELECT-lista där en borttagen kopiekolumn blir NULL AS kolumn.
 *
 * @param list<string> $columns
 */
function flow_copy_select(PDO $pdo, string $table, array $columns, string $prefix = ''): string
{
    $out = [];
    foreach ($columns as $col) {
        $out[] = flow_copy_column_present($pdo, $table, $col) ? $prefix . $col : 'NULL AS ' . $col;
    }

    return implode(', ', $out);
}

/**
 * Tar bort borttagna kopiekolumner ur en INSERT/UPDATE.
 *
 * @param list<string> $columns
 * @param list<mixed> $values
 * @return array{0:list<string>,1:list<mixed>}
 */
function flow_copy_filter_write(PDO $pdo, string $table, array $columns, array $values): array
{
    $c = [];
    $v = [];
    foreach ($columns as $i => $col) {
        if (flow_copy_column_present($pdo, $table, $col)) {
            $c[] = $col;
            $v[] = $values[$i] ?? null;
        }
    }

    return [$c, $v];
}

/**
 * INSERT som alltid lämnar ett id > 0.
 * INTEGER PRIMARY KEY och AUTO_INCREMENT låter databasen sätta id via lastInsertId().
 * Utan AUTO_INCREMENT sätts id från flow_id_seq, som inte går bakåt.
 *
 * @param list<string> $columns
 * @param list<mixed> $params
 */
function flow_sql_insert_id(PDO $pdo, string $table, array $columns, array $params): int
{
    if (!in_array($table, flow_sql_autoincrement_tables(), true) || !flow_sql_ident_ok($table)) {
        throw new InvalidArgumentException('Ogiltig tabell.');
    }
    foreach ($columns as $column) {
        if (!flow_sql_ident_ok((string) $column) || (string) $column === 'id') {
            throw new InvalidArgumentException('Ogiltig kolumn.');
        }
    }
    if (count($columns) !== count($params)) {
        throw new InvalidArgumentException('Insert saknar värden.');
    }
    if (!flow_sql_id_generates($pdo, $table)) {
        flow_sql_ensure_autoincrement($pdo, $table);
    }
    if (flow_sql_id_generates($pdo, $table)) {
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . $marks . ')';
        if (flow_is_tenant_table($table)) {
            $sql = 'INSERT INTO ' . $table . ' (tenant_id, ' . implode(', ', $columns) . ') VALUES (' . flow_tenant_sql_id() . ', ' . $marks . ')';
        }
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $id = (int) $pdo->lastInsertId();
            if ($id > 0) {
                return $id;
            }
            // Raden är redan skriven. En andra insert skulle bli en kopia,
            // och en UPDATE av id 0 skulle ändra en äldre rad.
            throw new RuntimeException($table . ': insert gav inget id.');
        } catch (PDOException $e) {
            if (!flow_sql_insert_missing_id($e)) {
                throw $e;
            }
        }
    }

    return flow_sql_insert_explicit_id($pdo, $table, $columns, $params);
}

/**
 * @param list<string> $columns
 * @param list<mixed> $params
 */
function flow_sql_insert_explicit_id(PDO $pdo, string $table, array $columns, array $params): int
{
    flow_sql_id_seq_ensure($pdo);
    try {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }
    } catch (Throwable) {
    }
    $last = null;
    for ($try = 0; $try < 5; $try++) {
        try {
            return flow_pdo_transaction($pdo, static function (PDO $tx) use ($table, $columns, $params): int {
                $id = flow_sql_next_id_locked($tx, $table);
                $marks = implode(', ', array_fill(0, count($columns) + 1, '?'));
                $tenant = flow_is_tenant_table($table);
                $sql = 'INSERT INTO ' . $table . ' (' . ($tenant ? 'tenant_id, ' : '') . 'id, ' . implode(', ', $columns) . ') VALUES ('
                    . ($tenant ? flow_tenant_sql_id() . ', ' : '') . $marks . ')';
                $tx->prepare($sql)->execute(array_merge([$id], $params));
                $checkSql = 'SELECT id FROM ' . $table . ' WHERE ' . ($tenant ? 'tenant_id = ? AND ' : '') . 'id = ?';
                $check = $tx->prepare($checkSql);
                $check->execute($tenant ? [flow_tenant_param(), $id] : [$id]);
                $got = $check->fetchColumn();
                if ((int) $got !== $id || $id <= 0) {
                    throw new RuntimeException($table . ': insert gav inget id.');
                }

                return $id;
            });
        } catch (PDOException $e) {
            $last = $e;
            $state = (string) ($e->errorInfo[0] ?? '');
            $msg = $e->getMessage();
            $duplicate = $state === '23000'
                || str_contains($msg, 'UNIQUE constraint failed')
                || str_contains($msg, 'Duplicate entry');
            $busy = str_contains($msg, 'database is locked')
                || str_contains($msg, 'database schema is locked')
                || str_contains($msg, 'Lock wait timeout')
                || str_contains($msg, 'Deadlock');
            if (!$duplicate && !$busy) {
                throw $e;
            }
        }
    }
    throw new RuntimeException($table . ': insert gav inget id.', 0, $last);
}
