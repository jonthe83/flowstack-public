<?php

declare(strict_types=1);

/**
 * Anslutningar som tappats: spårning, ersättning och omförsök.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_pdo_alive(): WeakMap
{
    static $map;
    if (!$map instanceof WeakMap) {
        $map = new WeakMap();
    }

    return $map;
}

function flow_pdo_track(PDO $pdo): void
{
    flow_pdo_alive()[$pdo] = true;
    flow_pdo_held_count();
}

/** Antal PDO-objekt som fortfarande har en referens. Poolen kan vara tom ändå. */
function flow_pdo_held_count(): int
{
    $n = count(flow_pdo_alive());
    if ($n > (int) ($GLOBALS['_FLOW_PDO_HELD_PEAK'] ?? 0)) {
        $GLOBALS['_FLOW_PDO_HELD_PEAK'] = $n;
    }

    return $n;
}

function flow_pdo_held_peak(): int
{
    return (int) ($GLOBALS['_FLOW_PDO_HELD_PEAK'] ?? 0);
}

function flow_pdo_any_tx(): bool
{
    foreach (flow_pdo_alive() as $pdo => $on) {
        unset($on);
        if ($pdo instanceof PDO && flow_pdo_tx_busy($pdo)) {
            return true;
        }
    }

    return false;
}

/**
 * En fråga. 1203 försöks inte om. Bara anslutningen i flow_pdo_open_once gör det.
 * 2006 och 2013 hanteras i flow_pdo_gone_retry: en gång, aldrig tyst inuti en transaktion.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function flow_pdo_call(callable $fn): mixed
{
    if (flow_pdo_any_tx()) {
        return $fn();
    }
    try {
        return $fn();
    } catch (PDOException $e) {
        if (flow_pdo_is_max_user_connections($e)) {
            flow_pdo_busy_fail($e);
        }
        throw $e;
    }
}

function flow_pdo_mysql_gone_code(PDOException $e): int
{
    $info = $e->errorInfo ?? null;
    if (is_array($info) && isset($info[1]) && is_numeric($info[1])) {
        $code = (int) $info[1];
        if ($code === 2006 || $code === 2013) {
            return $code;
        }
    }
    if (is_numeric($e->getCode())) {
        $code = (int) $e->getCode();
        if ($code === 2006 || $code === 2013) {
            return $code;
        }
    }
    $msg = $e->getMessage();
    if (str_contains($msg, 'Lost connection')) {
        return 2013;
    }

    return 2006;
}

/** 2006 server has gone away, 2013 Lost connection. Ingen SQL och ingen kundtext. */
function flow_pdo_mysql_gone(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $info = $e->errorInfo ?? null;
    if (is_array($info) && isset($info[1]) && is_numeric($info[1])) {
        $code = (int) $info[1];
        if ($code === 2006 || $code === 2013) {
            return true;
        }
    }
    if (is_numeric($e->getCode())) {
        $code = (int) $e->getCode();
        if ($code === 2006 || $code === 2013) {
            return true;
        }
    }
    $msg = $e->getMessage();

    return str_contains($msg, 'server has gone away') || str_contains($msg, 'Lost connection');
}

/** Bara felkod och ett kort ord (exec, prepare, mail). Ingen mejltext. */
function flow_pdo_log_gone(PDOException $e, string $context): void
{
    $context = strtolower($context);
    $context = preg_replace('/[^a-z0-9_-]/', '', $context) ?? '';
    if ($context === '') {
        $context = 'db';
    }
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    flow_log_app_error('db', (string) flow_pdo_mysql_gone_code($e) . ' ' . $context, [
        'skip_request' => true,
        'no_webhook' => true,
    ]);
}

function flow_pdo_stmt_map(): WeakMap
{
    static $map;
    $map ??= new WeakMap();

    return $map;
}

function flow_pdo_bind_stmt(PDO $pdo, mixed $stmt): mixed
{
    if ($stmt instanceof PDOStatement) {
        flow_pdo_stmt_map()[$stmt] = $pdo;
    }

    return $stmt;
}

function flow_pdo_stmt_owner(PDOStatement $stmt): ?PDO
{
    $map = flow_pdo_stmt_map();
    if (isset($map[$stmt]) && $map[$stmt] instanceof PDO) {
        return $map[$stmt];
    }

    return flow_pdo_pool_current();
}

function flow_pdo_meta_map(): WeakMap
{
    static $map;
    $map ??= new WeakMap();

    return $map;
}

function flow_pdo_replaced_map(): WeakMap
{
    static $map;
    $map ??= new WeakMap();

    return $map;
}

function flow_pdo_replaced(PDO $dead): ?PDO
{
    $map = flow_pdo_replaced_map();
    $pdo = $map[$dead] ?? null;

    return $pdo instanceof PDO ? $pdo : null;
}

function flow_pdo_pool_current(): ?PDO
{
    foreach ($GLOBALS['_FLOW_PDO_POOL'] ?? [] as $pdo) {
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }

    return null;
}

/** Glöm den döda anslutningen. Transaktionsflaggan nollas så nästa enhet börjar rent. */
function flow_pdo_gone_break(PDO $dead): void
{
    if (function_exists('flow_inkorg_queue_drop')) {
        flow_inkorg_queue_drop($dead);
    }
    $tx = flow_pdo_tx_map();
    unset($tx[$dead]);
    $raw = flow_pdo_raw_tx_map();
    $hadRaw = isset($raw[$dead]);
    unset($raw[$dead]);
    $GLOBALS['_FLOW_PDO_GONE_BREAK'] = true;
    try {
        if ($hadRaw) {
            try {
                $dead->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        try {
            if ($dead->inTransaction()) {
                $dead->rollBack();
            }
        } catch (Throwable) {
        }
    } finally {
        unset($GLOBALS['_FLOW_PDO_GONE_BREAK']);
    }
}

function flow_pdo_forget(PDO $dead): void
{
    $pool = $GLOBALS['_FLOW_PDO_POOL'] ?? [];
    if (is_array($pool)) {
        foreach ($pool as $key => $pdo) {
            if ($pdo === $dead) {
                unset($GLOBALS['_FLOW_PDO_POOL'][$key]);
            }
        }
    }
    $alive = flow_pdo_alive();
    unset($alive[$dead]);
    $tx = flow_pdo_tx_map();
    unset($tx[$dead]);
    $raw = flow_pdo_raw_tx_map();
    unset($raw[$dead]);
}

function flow_pdo_adopt(PDO $dead, PDO $fresh): void
{
    $store = $GLOBALS['_FLOW_ACTIVE_STORE'] ?? null;
    if ($store instanceof FlowPdoStore && ($store->holdsPdo($dead) || !$store->hasPdo())) {
        $store->adoptPdo($fresh);
    }
    $ink = $GLOBALS['_FLOW_INKORG_STORE'] ?? null;
    if ($ink instanceof FlowPdoInkorgStore && ($ink->holdsPdo($dead) || !$ink->hasPdo())) {
        $ink->adoptPdo($fresh);
    }
}

/** Släpp cachen och öppna en ny anslutning mot samma databas. */
function flow_pdo_replace(PDO $dead): PDO
{
    $known = flow_pdo_replaced($dead);
    if ($known instanceof PDO) {
        flow_pdo_adopt($dead, $known);

        return $known;
    }
    if (!empty($GLOBALS['_FLOW_PDO_REPLACING'])) {
        $busy = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006);
        $busy->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
        throw $busy;
    }
    $driver = '';
    $meta = flow_pdo_meta_map();
    if (isset($meta[$dead]) && is_array($meta[$dead])) {
        $driver = (string) ($meta[$dead]['driver'] ?? '');
    }
    $GLOBALS['_FLOW_PDO_REPLACING'] = true;
    try {
        flow_pdo_gone_break($dead);
        flow_pdo_forget($dead);
        $fresh = $driver === 'mysql' ? flow_pdo_connect_mysql() : flow_pdo_connect_sqlite();
        flow_pdo_replaced_map()[$dead] = $fresh;
        flow_pdo_adopt($dead, $fresh);
        $GLOBALS['_FLOW_PDO_LAST_USED'] = microtime(true);

        return $fresh;
    } finally {
        unset($GLOBALS['_FLOW_PDO_REPLACING']);
    }
}

/** Tester: en PDOException i _FLOW_PDO_EXEC_FAIL kastas en gång från nästa sats. */
function flow_pdo_fail_once_throw(): void
{
    $fail = $GLOBALS['_FLOW_PDO_EXEC_FAIL'] ?? null;
    if (!$fail instanceof PDOException) {
        return;
    }
    unset($GLOBALS['_FLOW_PDO_EXEC_FAIL']);
    throw $fail;
}

function flow_pdo_sql_flat(string $sql): string
{
    $sql = preg_replace('/\/\*.*?\*\//s', ' ', $sql) ?? $sql;
    $sql = preg_replace('/--[^\n]*/', ' ', $sql) ?? $sql;
    $sql = str_replace(["\r", "\n", "\t"], ' ', $sql);
    $sql = preg_replace('/\s+/', ' ', $sql) ?? $sql;
    $sql = trim($sql);
    $sql = preg_replace('/^\(\s*/', '', $sql) ?? $sql;

    return rtrim($sql, " \t;");
}

/** Tar bort strängar och parenteser så WHERE inuti en underråga inte räknas. */
function flow_pdo_sql_strip_nested(string $sql): string
{
    $out = '';
    $depth = 0;
    $quote = '';
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($quote !== '') {
            if ($c === $quote && ($i === 0 || $sql[$i - 1] !== '\\')) {
                $quote = '';
            }
            $out .= ' ';
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $quote = $c;
            $out .= ' ';
            continue;
        }
        if ($c === '(') {
            $depth++;
            $out .= ' ';
            continue;
        }
        if ($c === ')') {
            $depth = max(0, $depth - 1);
            $out .= ' ';
            continue;
        }
        $out .= $depth > 0 ? ' ' : $c;
    }

    return preg_replace('/\s+/', ' ', $out) ?? $out;
}

/**
 * 2013 på en skrivning kan redan vara committad. Bara läsning och idempotenta
 * skrivningar får köras om. Vanlig INSERT får inte det.
 */
function flow_pdo_sql_retry_safe(string $sql): bool
{
    $flat = flow_pdo_sql_flat($sql);
    if ($flat === '' || str_contains($flat, ';')) {
        return false;
    }
    if (preg_match('/^(SELECT|SHOW|EXPLAIN|DESCRIBE|DESC|PRAGMA|SET)\b/i', $flat) === 1) {
        return true;
    }
    if (preg_match('/^INSERT\s+(OR\s+IGNORE\s+|IGNORE\s+)/i', $flat) === 1) {
        return true;
    }
    if (preg_match('/^INSERT\s+OR\s+REPLACE\b/i', $flat) === 1 || preg_match('/^REPLACE\b/i', $flat) === 1) {
        return true;
    }
    if (preg_match('/^INSERT\b/i', $flat) === 1 && preg_match('/\bON\s+DUPLICATE\s+KEY\b/i', $flat) === 1) {
        return true;
    }
    if (preg_match('/^(UPDATE|DELETE)\b/i', $flat) !== 1) {
        return false;
    }
    $bare = flow_pdo_sql_strip_nested($flat);
    if (preg_match('/\bWHERE\b\s*(.+)$/i', $bare, $match) !== 1) {
        return false;
    }
    $where = trim((string) $match[1]);
    $where = preg_replace('/\b(ORDER\s+BY|LIMIT|RETURNING)\b.*$/i', '', $where) ?? $where;
    $where = trim($where);
    if ($where === '' || preg_match('/^(1|0|true|false|1\s*=\s*1|0\s*=\s*0)$/i', $where) === 1) {
        return false;
    }

    return preg_match('/\b[a-z_][a-z0-9_]*\b\s*(=|IN\b)/i', $where) === 1;
}

/**
 * inTransaction() kastade för att anslutningen redan är död.
 * Bara en läsning får då räknas som «inte i transaktion» och köras om en gång.
 */
function flow_pdo_gone_read_retry(Throwable $e, string $sql): bool
{
    if (!$e instanceof PDOException || !flow_pdo_mysql_gone($e)) {
        return false;
    }
    $flat = flow_pdo_sql_flat($sql);
    if ($flat === '' || str_contains($flat, ';')) {
        return false;
    }

    return preg_match('/^(SELECT|SHOW|EXPLAIN|DESCRIBE|DESC|PRAGMA|WITH)\b/i', $flat) === 1;
}

function flow_pdo_gone_may_retry(int $code, string $context, string $sql): bool
{
    if ($code !== 2013) {
        return true;
    }
    if ($context === 'prepare' || $context === 'ping') {
        return true;
    }

    return flow_pdo_sql_retry_safe($sql);
}

/**
 * Ett anrop. Utan transaktion: ny anslutning och samma säkra sats en gång till.
 * 2013 på vanlig INSERT: ny anslutning och kasta om (servern kan redan ha skrivit).
 * Med transaktion: rulla tillbaka, ny anslutning, kasta om. Yttersta flow_pdo_transaction
 * kör hela enheten en gång till.
 *
 * @template T
 * @param callable(): T $run
 * @param callable(PDO): T $again
 * @return T
 */
function flow_pdo_gone_retry(PDO $pdo, string $context, callable $run, callable $again, string $sql = ''): mixed
{
    try {
        return $run();
    } catch (PDOException $e) {
        if (!flow_pdo_mysql_gone($e)) {
            throw $e;
        }
        if (!empty($GLOBALS['_FLOW_PDO_COMMITTING'])) {
            flow_pdo_raise_commit_unknown($e, $pdo);
        }
        $depth = (int) ($GLOBALS['_FLOW_PDO_GONE_DEPTH'] ?? 0);
        flow_pdo_log_gone($e, $context);
        $inTx = flow_pdo_tx_depth($pdo) > 0;
        if (!$inTx) {
            try {
                if (($GLOBALS['_FLOW_PDO_IN_TX_THROWS'] ?? null) instanceof Throwable) {
                    $probe = $GLOBALS['_FLOW_PDO_IN_TX_THROWS'];
                    unset($GLOBALS['_FLOW_PDO_IN_TX_THROWS']);
                    throw $probe;
                }
                $inTx = flow_pdo_any_tx() || $pdo->inTransaction();
            } catch (Throwable $probe) {
                // Död anslutning kastar i inTransaction(). En läsning får
                // återanslutas och köras en gång till. En skrivning får inte det.
                $inTx = !flow_pdo_gone_read_retry($probe, $sql);
            }
        }
        if ($inTx || $depth >= 1) {
            if ($inTx) {
                $GLOBALS['_FLOW_PDO_GONE_GEN'] = (int) ($GLOBALS['_FLOW_PDO_GONE_GEN'] ?? 0) + 1;
                flow_pdo_gone_break($pdo);
                if ($depth < 1) {
                    flow_pdo_replace($pdo);
                }
            }
            throw $e;
        }
        if (!flow_pdo_gone_may_retry(flow_pdo_mysql_gone_code($e), $context, $sql)) {
            flow_pdo_replace($pdo);
            throw $e;
        }
        $GLOBALS['_FLOW_PDO_GONE_DEPTH'] = $depth + 1;
        try {
            $fresh = flow_pdo_replace($pdo);

            return $again($fresh);
        } finally {
            $GLOBALS['_FLOW_PDO_GONE_DEPTH'] = $depth;
        }
    }
}

/**
 * Lång import. Pingar bara när anslutningen legat stilla.
 * MySQL som redan är borta byts ut. Sqlite rörs inte.
 */
function flow_pdo_ping_if_idle(?int $idleSeconds = null): void
{
    if (flow_pdo_any_tx()) {
        return;
    }
    $limit = $idleSeconds ?? (int) ($GLOBALS['_FLOW_PDO_IDLE_SECONDS'] ?? 10);
    if ($limit < 0) {
        $limit = 0;
    }
    $last = (float) ($GLOBALS['_FLOW_PDO_LAST_USED'] ?? 0);
    if ($last > 0 && (microtime(true) - $last) < $limit) {
        return;
    }
    $pdo = flow_pdo_pool_current();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (PDOException $e) {
        if (flow_pdo_mysql_gone($e)) {
            flow_pdo_log_gone($e, 'ping');
            flow_pdo_replace($pdo);
        }

        return;
    }
    if ($driver !== 'mysql') {
        $GLOBALS['_FLOW_PDO_LAST_USED'] = microtime(true);

        return;
    }
    try {
        $pdo->query('SELECT 1');
    } catch (PDOException $e) {
        if (!flow_pdo_mysql_gone($e)) {
            return;
        }
    }
}

/**
 * Ett mejl. 2006/2013: den cachade anslutningen byts och samma mejl körs en gång till.
 * Anroparen ska vara idempotent på message id.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function flow_pdo_retry_mail(callable $fn): mixed
{
    flow_pdo_ping_if_idle();
    try {
        return $fn();
    } catch (PDOException $e) {
        if (!flow_pdo_mysql_gone($e)) {
            throw $e;
        }
        flow_pdo_log_gone($e, 'mail');
        $current = flow_pdo_pool_current();
        if ($current instanceof PDO) {
            try {
                flow_pdo_replace($current);
            } catch (Throwable) {
            }
        }

        return $fn();
    }
}
