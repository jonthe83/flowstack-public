<?php

declare(strict_types=1);

/**
 * Tenant-frågor: prober, AND-villkor, upsert och förberedda satser.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Finns tabellen och går den att läsa? Samma prov som `SELECT 1 FROM t LIMIT n`. För en tenant-tabell med villkoret
 * `tenant_id = ?`, så att provet går igenom spärren (och i fönstret skrivs om som andra satser). Kastar som förut när
 * tabellen saknas.
 */
function flow_table_probe(PDO $pdo, string $table, int $limit = 0): PDOStatement|false
{
    if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
        throw new InvalidArgumentException('Ogiltig tabell.');
    }
    if (!in_array($table, FLOW_TENANT_TABLES, true)) {
        $tenantSql = 'SELECT 1 FROM ' . $table . ' LIMIT ' . $limit;
        return $pdo->query($tenantSql);
    }
    $tenantSql = 'SELECT 1 FROM ' . $table . ' WHERE tenant_id = ? LIMIT ' . $limit;
    $stmt = $pdo->prepare($tenantSql);

    return $stmt instanceof PDOStatement && $stmt->execute([flow_tenant_param()]) ? $stmt : false;
}

/** Finns tabellen? Läser katalogen, inte tabellen (en fråga mot en saknad tabell kan tystas av tenant-fönstret). $table är ett kontrollerat namn. */
function flow_table_exists(PDO $pdo, string $table): bool
{
    if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
        throw new InvalidArgumentException('Ogiltig tabell.');
    }
    try {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $st = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        } else {
            $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        }
        $st->execute([$table]);

        return $st->fetchColumn() !== false;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Kundisolation (medelrisk): tabellerna som har en <namn>_t med nyckel (tenant_id, <pk>). Gamla tabellerna har global nyckel.
 * Cutover, migreringsmodulerna och repositoryn väljer tabell med flow_kt_name(), så att all läsning och skrivning går mot samma tabell.
 */
const FLOW_KT_TABLES = [
    'login_throttle', 'inkorg_views', 'log_who_picks', 'external_queue_jobs',
    'inkorg_corrections', 'app_error_webhook', 'mail_system_sends', 'quote_watchdog',
    'kontakter_backfill_addr', 'kontakter_backfill_postnr', 'kontakter_backfill_cursor', 'kontakter_backfill_applied',
    'json_docs',
];

/** Är $table en av <namn>_t-tabellerna med nyckel (tenant_id, <pk>)? */
function flow_kt_keyed(string $table): bool
{
    $t = strtolower(trim($table, '`"'));

    return str_ends_with($t, '_t') && in_array(substr($t, 0, -2), FLOW_KT_TABLES, true);
}

/**
 * Tabellen att använda för $table: <namn>_t när den finns, annars $table (före migreringen allt som förut). Ingen DDL. Både "finns"
 * och "finns inte" cachas per anslutning (en katalogfråga per tabell och request); en tabell som skapas under körningen syns efter
 * flow_kt_reset(), som migreringen anropar.
 */
function flow_kt_name(string $table, ?PDO $pdo = null): string
{
    if (!in_array($table, FLOW_KT_TABLES, true)) {
        return $table;
    }
    if ($pdo === null) {
        $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    }
    if (!$pdo instanceof PDO) {
        return $table;
    }
    $has = flow_pdo_cache('kt_has');
    if (!isset($has[$pdo][$table])) {
        $row = isset($has[$pdo]) ? $has[$pdo] : [];
        $row[$table] = flow_table_exists($pdo, $table . '_t');
        $has[$pdo] = $row;
    }

    return $has[$pdo][$table] ? $table . '_t' : $table;
}

/** Efter att migreringen skapat en _t-tabell: glöm cachad modulbeskrivning (tabellnamnet i migreringsregistret). */
function flow_kt_reset(): void
{
    flow_pdo_cache('kt_has', true);
    unset($GLOBALS['_FLOW_MIGRATE_REGISTRY']);
}

/** Antal rader i tabellen. För en tenant-tabell bara den aktuella kundens rader. $table måste vara ett kontrollerat namn. */
function flow_table_count(PDO $pdo, string $table): int
{
    $name = strtolower(trim($table, '`"'));
    if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
        throw new InvalidArgumentException('Ogiltig tabell.');
    }
    if (in_array($name, FLOW_TENANT_TABLES, true)) {
        return (int) flow_tenant_query($pdo, 'SELECT COUNT(*) FROM ' . $name . ' WHERE tenant_id = ?')->fetchColumn();
    }
    $tenantSql = 'SELECT COUNT(*) FROM ' . $table;
    $stmt = $pdo->query($tenantSql);

    return $stmt instanceof PDOStatement ? (int) $stmt->fetchColumn() : 0;
}

/**
 * Som flow_table_count, men för ett angivet tenant_id (felloggens databasstatus). Id under 1 ger 0.
 * Sätter ett kortlivat undantag som flow_tenant_param() läser, så befintlig räkning används utan ny SQL-konkatenering.
 */
function flow_table_count_for_tenant(PDO $pdo, string $table, int $tenantId): int
{
    if ($tenantId < 1) {
        return 0;
    }
    $prev = $GLOBALS['_FLOW_TABLE_COUNT_TENANT'] ?? null;
    $GLOBALS['_FLOW_TABLE_COUNT_TENANT'] = $tenantId;
    try {
        return flow_table_count($pdo, $table);
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_TABLE_COUNT_TENANT']);
        } else {
            $GLOBALS['_FLOW_TABLE_COUNT_TENANT'] = $prev;
        }
    }
}

/** Är tabellen en tenant-tabell (FLOW_TENANT_TABLES)? */
function flow_is_tenant_table(string $table): bool
{
    return in_array(strtolower(trim($table, '`"')), FLOW_TENANT_TABLES, true);
}

/**
 * Fas 4: SQL där tabellnamnet är en variabel (bokningar och påminnelser i samma kod). `tenant_id = ? AND ` när tabellen
 * är en tenant-tabell, annars tom sträng. Parametern läggs till med flow_tenant_args() på samma plats.
 */
function flow_tenant_and(string $table): string
{
    return flow_is_tenant_table($table) ? 'tenant_id = ? AND ' : '';
}

/**
 * Parametrarna efter flow_tenant_and(): tenant först när tabellen är en tenant-tabell.
 *
 * @param list<mixed> $params
 * @return list<mixed>
 */
function flow_tenant_args(string $table, array $params): array
{
    return flow_is_tenant_table($table) ? array_merge([flow_tenant_param()], array_values($params)) : array_values($params);
}

/**
 * Finns raden med nyckeln hos aktuell kund? $key är kolumn => värde, kolumnnamnen kontrollerade av anroparen.
 * $forUpdate låser raden (bara MySQL, inne i en transaktion).
 *
 * @param array<string, mixed> $key
 */
function flow_tenant_owns_row(PDO $pdo, string $table, array $key, bool $forUpdate = false): bool
{
    $where = [];
    foreach (array_keys($key) as $column) {
        if (!flow_sql_ident_ok($table) || !flow_sql_ident_ok((string) $column)) {
            throw new InvalidArgumentException('Ogiltig tabell eller kolumn.');
        }
        $where[] = $column . ' = ?';
    }
    $tenantSql = 'SELECT 1 FROM ' . $table . ' WHERE tenant_id = ? AND ' . implode(' AND ', $where) . ' LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '');

    return flow_tenant_query($pdo, $tenantSql, array_values($key))->fetchColumn() !== false;
}

/**
 * Fas 4: upsert på en nyckel som är global (unika nycklar byttes inte när DEFAULT 1 togs bort, KOM-34). Finns raden inte
 * hos aktuell kund körs $insertSql (vanlig INSERT), så att en krock med en annan kunds rad ger nyckelfel i stället för
 * överskrivning. Hann raden skapas hos den här kunden emellan (krock och nu egen) körs $upsertSql som förut.
 * Samma parametrar till båda satserna, utom när $upsertParams anges (upsert med egna villkor, t.ex. send_once).
 * Samma mönster som ContactRepository::ownsContact.
 * MySQL: allt i en transaktion; den egna raden låses med FOR UPDATE innan $upsertSql körs, så att en samtidig skrivning
 * inte hinner emellan. Deadlock eller låsväntan (1213, 1205) prövas om högst tre gånger, bara utan yttre transaktion
 * (en deadlock har då redan rullat tillbaka den yttre). SQLite serialiserar skrivningar och kör som förut.
 *
 * @param array<string, mixed> $key
 * @param list<mixed> $params
 */
function flow_tenant_upsert(PDO $pdo, string $table, array $key, string $insertSql, string $upsertSql, array $params, ?array $upsertParams = null): void
{
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        flow_tenant_upsert_once($pdo, $table, $key, $insertSql, $upsertSql, $params, false, $upsertParams);

        return;
    }
    $outer = flow_pdo_in_tx($pdo);
    for ($try = 1; ; $try++) {
        try {
            flow_pdo_transaction($pdo, static function (PDO $tx) use ($table, $key, $insertSql, $upsertSql, $params, $upsertParams): void {
                flow_tenant_upsert_once($tx, $table, $key, $insertSql, $upsertSql, $params, true, $upsertParams);
            });

            return;
        } catch (PDOException $e) {
            if ($outer || $try >= 3 || !flow_pdo_is_lock_conflict($e)) {
                throw $e;
            }
            usleep(20000 * $try);
        }
    }
}

/**
 * Ett varv av flow_tenant_upsert. $lock: läs den egna raden med FOR UPDATE före $upsertSql (MySQL, i transaktion).
 *
 * @param array<string, mixed> $key
 * @param list<mixed> $params
 */
function flow_tenant_upsert_once(PDO $pdo, string $table, array $key, string $insertSql, string $upsertSql, array $params, bool $lock, ?array $upsertParams = null): void
{
    $duplicate = null;
    if (!flow_tenant_owns_row($pdo, $table, $key)) {
        try {
            $pdo->prepare($insertSql)->execute($params);

            return;
        } catch (PDOException $e) {
            if (!flow_pdo_is_duplicate($e)) {
                throw $e;
            }
            $duplicate = $e;
        }
    }
    if (($duplicate !== null || $lock) && !flow_tenant_owns_row($pdo, $table, $key, $lock)) {
        if ($duplicate !== null) {
            throw $duplicate; // nyckeln är en annan kunds: skriv aldrig över
        }
        // Raden försvann mellan läsningen och låset: vanlig INSERT (en annan kunds nyckel ger nyckelfel).
        $pdo->prepare($insertSql)->execute($params);

        return;
    }
    $pdo->prepare($upsertSql)->execute($upsertParams ?? $params);
}

/** MySQL deadlock (1213) eller låsväntan (1205). */
function flow_pdo_is_lock_conflict(PDOException $e): bool
{
    $code = (int) ($e->errorInfo[1] ?? 0);
    if ($code === 1213 || $code === 1205) {
        return true;
    }
    $msg = $e->getMessage();

    return (string) $e->getCode() === '40001' || str_contains($msg, 'Deadlock found') || str_contains($msg, 'Lock wait timeout');
}

/**
 * Fas 4: settings-nyckel per kund för flaggor som bara gäller den aktuella kundens rader. Tenant 1 behåller dagens
 * namn (live bakfyller inte om), övriga får `.t{id}`.
 */
function flow_tenant_settings_key(string $key): string
{
    $tenant = flow_tenant_param();

    return $tenant === 1 ? $key : $key . '.t' . $tenant;
}

/**
 * Kundunik nyckel i en tabell vars PRIMARY KEY är kolumnen själv (log_docs.doc_key, inkorg_import_cache.cache_key). Kund 1 behåller
 * nyckeln oförändrad, övriga får suffixet `:t{id}`. Högst $max tecken (kolumnbredden), suffixet bevaras.
 */
function flow_tenant_scoped_key(string $key, int $max = 64): string
{
    $tenant = flow_tenant_param();
    if ($tenant === 1) {
        return $key;
    }
    $suffix = ':t' . $tenant;
    if (str_ends_with($key, $suffix)) {
        return $key; // redan kundens nyckel (t.ex. graph_week_want:t2)
    }

    return substr($key, 0, max(1, $max - strlen($suffix))) . $suffix;
}

function flow_pdo_is_duplicate(PDOException $e): bool
{
    $msg = $e->getMessage();

    return (string) $e->getCode() === '23000' || str_contains($msg, 'UNIQUE constraint failed') || str_contains($msg, 'Duplicate entry');
}

/** Tabellen saknas (MySQL 1146, SQLite «no such table»). Används för att bara svälja det väntade felet före migreringen. */
function flow_pdo_is_missing_table(PDOException $e): bool
{
    $info = $e->errorInfo;

    return (is_array($info) && (int) ($info[1] ?? 0) === 1146) || str_contains($e->getMessage(), 'no such table');
}

/** prepare och execute med tenant som första parameter. Satsen har `tenant_id = ?` som första platshållare. */
function flow_tenant_query(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([flow_tenant_param()], array_values($params)));

    return $stmt;
}

/** Fönstret och spärren för en sats, i den ordningen. */
function flow_tenant_sql_prepare(PDO $pdo, string $sql): string
{
    $sql = flow_tenant_window_sql($pdo, $sql, $legacy);
    if (!$legacy) {
        flow_tenant_guard($sql);
    }

    return $sql;
}
