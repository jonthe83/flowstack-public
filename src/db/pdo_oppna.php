<?php

declare(strict_types=1);

/**
 * Öppna anslutningar: teckenuppsättning, väntan, pool, transaktioner.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @param array<int|string, mixed> $opts */
function flow_pdo_open_new(string $dsn, ?string $user, ?string $pass, array $opts): PDO
{
    $factory = $GLOBALS['_FLOW_PDO_FACTORY'] ?? null;
    if (is_callable($factory)) {
        $pdo = $factory($dsn, $user, $pass, $opts);
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('PDO-fabriken returnerade ingen anslutning.');
        }
        flow_pdo_track($pdo);

        return $pdo;
    }

    $pdo = new FlowTracePdo($dsn, $user ?? '', $pass, $opts);
    flow_pdo_track($pdo);

    return $pdo;
}

/** @return array<int, mixed> */
function flow_pdo_mysql_names_sql(): string
{
    return 'SET NAMES utf8mb4 COLLATE utf8mb4_swedish_ci';
}

/** Tom sträng i config är inte null; DSN behöver utf8mb4. */
function flow_pdo_mysql_charset(mixed $charset): string
{
    $value = trim((string) $charset);

    return $value === '' ? 'utf8mb4' : $value;
}

function flow_pdo_log_charset(string $message): void
{
    $message = trim($message);
    if ($message === '') {
        return;
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('db', $message, [
            'skip_request' => true,
            'no_webhook' => true,
        ]);
    }
    error_log($message);
}

/**
 * SET NAMES när anslutningen inte redan fick det via MYSQL_ATTR_INIT_COMMAND.
 * @@character_set_connection läses inte: den frågan är en extra runda per anslutning.
 * Loggar, kastar inte.
 */
function flow_pdo_mysql_ensure_utf8mb4(PDO $pdo): void
{
    if (defined('PDO::MYSQL_ATTR_INIT_COMMAND') && empty($GLOBALS['_FLOW_PDO_NAMES_FORCE'])) {
        return;
    }
    try {
        $pdo->exec(flow_pdo_mysql_names_sql());
    } catch (Throwable $e) {
        flow_pdo_log_charset('SET NAMES misslyckades: ' . $e->getMessage());
    }
}

function flow_pdo_mysql_warn_unless_utf8mb4(PDO $pdo): void
{
    $got = '';
    try {
        $stmt = $pdo->query('SELECT @@character_set_connection');
        $got = $stmt instanceof PDOStatement ? trim((string) $stmt->fetchColumn()) : '';
    } catch (Throwable $e) {
        flow_pdo_log_charset('@@character_set_connection kunde inte läsas: ' . $e->getMessage());

        return;
    }
    if (strcasecmp($got, 'utf8mb4') === 0) {
        return;
    }
    flow_pdo_log_charset('@@character_set_connection=' . $got . ' (förväntat utf8mb4)');
}

function flow_pdo_base_options(): array
{
    return [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_PERSISTENT => false,
    ];
}

/** Sidan och klicket får sova högst 300 ms totalt. Bakgrund sover inte alls. */
function flow_pdo_busy_budget_us(): int
{
    $cap = (int) ($GLOBALS['_FLOW_PDO_INTERACTIVE_BUDGET_US'] ?? 300000);

    return max(0, $cap);
}

/** @return bool false när nästa sömn skulle överskrida det interaktiva taket */
function flow_pdo_busy_wait(int $attempt): bool
{
    if (flow_pdo_is_background()) {
        return false;
    }
    $base = (int) ($GLOBALS['_FLOW_PDO_RETRY_US'] ?? 80000);
    if ($base <= 0) {
        return true;
    }
    $sleep = $base * max(1, $attempt);
    $budget = flow_pdo_busy_budget_us();
    if ($budget > 0) {
        $used = (int) ($GLOBALS['_FLOW_PDO_WAITED_US'] ?? 0);
        $room = $budget - $used;
        if ($room <= 0) {
            return false;
        }
        if ($sleep > $room) {
            $sleep = $room;
        }
    }
    usleep($sleep);
    $GLOBALS['_FLOW_PDO_WAITED_US'] = (int) ($GLOBALS['_FLOW_PDO_WAITED_US'] ?? 0) + $sleep;

    return true;
}

/**
 * Väntan enbart för flow_pdo_open_once. Frågor och transaktioner använder den inte.
 *
 * @return bool false när nästa sömn skulle överskrida taket
 */
function flow_pdo_open_wait(int $attempt): bool
{
    $base = (int) ($GLOBALS['_FLOW_PDO_RETRY_US'] ?? 80000);
    if ($base <= 0) {
        return true;
    }
    $sleep = $base * max(1, $attempt);
    $budget = flow_pdo_is_background()
        ? max(0, (int) ($GLOBALS['_FLOW_PDO_BG_BUDGET_US'] ?? 120000))
        : flow_pdo_busy_budget_us();
    if ($budget > 0) {
        $used = (int) ($GLOBALS['_FLOW_PDO_WAITED_US'] ?? 0);
        $room = $budget - $used;
        if ($room <= 0) {
            return false;
        }
        if ($sleep > $room) {
            $sleep = $room;
        }
    }
    usleep($sleep);
    $GLOBALS['_FLOW_PDO_WAITED_US'] = (int) ($GLOBALS['_FLOW_PDO_WAITED_US'] ?? 0) + $sleep;

    return true;
}

/** @param array<int|string, mixed> $opts */
function flow_pdo_open_once(string $dsn, ?string $user, ?string $pass, array $opts): PDO
{
    if (function_exists('flow_isolation_assert_dsn')) {
        flow_isolation_assert_dsn($dsn);
    }
    $last = null;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        try {
            return flow_pdo_open_new($dsn, $user, $pass, $opts);
        } catch (PDOException $e) {
            $last = $e;
            if (!flow_pdo_is_max_user_connections($e) || $attempt === 3 || !flow_pdo_open_wait($attempt)) {
                if (flow_pdo_is_max_user_connections($e)) {
                    flow_pdo_busy_fail($e);
                }
                throw $e;
            }
        }
    }
    if ($last instanceof PDOException && flow_pdo_is_max_user_connections($last)) {
        flow_pdo_busy_fail($last);
    }
    throw $last instanceof Throwable ? $last : new FlowDbBusyException(flow_pdo_busy_message());
}

function flow_pdo_pool_get(string $key): ?PDO
{
    $pdo = $GLOBALS['_FLOW_PDO_POOL'][$key] ?? null;

    return $pdo instanceof PDO ? $pdo : null;
}

function flow_pdo_pool_put(string $key, PDO $pdo): PDO
{
    if (!isset($GLOBALS['_FLOW_PDO_POOL']) || !is_array($GLOBALS['_FLOW_PDO_POOL'])) {
        $GLOBALS['_FLOW_PDO_POOL'] = [];
    }
    $GLOBALS['_FLOW_PDO_POOL'][$key] = $pdo;
    $GLOBALS['_FLOW_PDO_OPENS'] = (int) ($GLOBALS['_FLOW_PDO_OPENS'] ?? 0) + 1;
    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {
        $driver = str_starts_with($key, 'mysql:') ? 'mysql' : 'sqlite';
    }
    flow_pdo_meta_map()[$pdo] = ['driver' => $driver, 'key' => $key];
    flow_pdo_note_connect($pdo);

    return $pdo;
}

/** SQLite räknar inte alltid BEGIN i inTransaction(). Släpp låset innan handtaget tappas. */
function flow_pdo_rollback_quiet(PDO $pdo): void
{
    try {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return;
        }
        $pdo->exec('ROLLBACK');
    } catch (Throwable) {
    }
}

function flow_pdo_release(): void
{
    $live = [];
    foreach (flow_pdo_alive() as $pdo => $on) {
        unset($on);
        if ($pdo instanceof PDO) {
            flow_pdo_rollback_quiet($pdo);
            $live[] = $pdo;
        }
    }
    foreach ($live as $pdo) {
        $map = flow_pdo_alive();
        unset($map[$pdo]);
    }
    if (function_exists('flow_inkorg_queue_drop')) {
        flow_inkorg_queue_drop();
    }
    $GLOBALS['_FLOW_PDO_POOL'] = [];
    $GLOBALS['_FLOW_SIDE_SQLITE'] = null;
    if (function_exists('flow_stores_disconnect')) {
        flow_stores_disconnect();
    }
    flow_pdo_bg_unlock();
}

/** Lägg anslutningen kvar över ett läsanrop som följs av en databasrad. */
function flow_pdo_hold_push(): void
{
    $GLOBALS['_FLOW_PDO_HOLD_DEPTH'] = (int) ($GLOBALS['_FLOW_PDO_HOLD_DEPTH'] ?? 0) + 1;
    $GLOBALS['_FLOW_PDO_HOLD'] = true;
}

function flow_pdo_hold_pop(): void
{
    $depth = (int) ($GLOBALS['_FLOW_PDO_HOLD_DEPTH'] ?? 0) - 1;
    if ($depth <= 0) {
        $GLOBALS['_FLOW_PDO_HOLD_DEPTH'] = 0;
        unset($GLOBALS['_FLOW_PDO_HOLD']);

        return;
    }
    $GLOBALS['_FLOW_PDO_HOLD_DEPTH'] = $depth;
    $GLOBALS['_FLOW_PDO_HOLD'] = true;
}

/** Släpp anslutningen före ett läsanrop. En öppen transaktion får ligga kvar. */
function flow_pdo_release_if_idle(): void
{
    foreach ($GLOBALS['_FLOW_PDO_POOL'] ?? [] as $pdo) {
        if ($pdo instanceof PDO && flow_pdo_tx_busy($pdo)) {
            return;
        }
    }
    flow_pdo_release();
}

function flow_pdo_tx_map(): WeakMap
{
    static $map;
    $map ??= new WeakMap();

    return $map;
}

function flow_pdo_tx_depth(PDO $pdo): int
{
    $map = flow_pdo_tx_map();

    return isset($map[$pdo]) ? (int) $map[$pdo] : 0;
}

/** Sant när den här anslutningen redan har en transaktion. DDL får inte köras då. */
function flow_pdo_tx_busy(PDO $pdo): bool
{
    return flow_pdo_tx_depth($pdo) > 0 || flow_pdo_in_tx($pdo);
}

/**
 * sqlite-transaktioner som startats med exec('BEGIN IMMEDIATE').
 * PHP < 8.4 räknar inte dem i PDO::inTransaction(), så vi håller reda själva.
 */
function flow_pdo_raw_tx_map(): WeakMap
{
    static $map;
    $map ??= new WeakMap();

    return $map;
}

/** Sant om PDO eller en egen BEGIN IMMEDIATE har en öppen transaktion. */
function flow_pdo_in_tx(PDO $pdo): bool
{
    $raw = flow_pdo_raw_tx_map();

    return $pdo->inTransaction() || isset($raw[$pdo]);
}

/** sqlite: BEGIN IMMEDIATE (skrivlås direkt). Övriga: beginTransaction. */
function flow_pdo_begin_immediate(PDO $pdo): void
{
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $pdo->exec('BEGIN IMMEDIATE');
        $raw = flow_pdo_raw_tx_map();
        $raw[$pdo] = true;

        return;
    }
    $pdo->beginTransaction();
}

/**
 * COMMIT kan ha nått servern fast svaret föll bort. Kastas vidare och körs inte om.
 */
function flow_pdo_raise_commit_unknown(PDOException $e, ?PDO $pdo = null): never
{
    flow_pdo_log_gone($e, 'commit');
    if ($pdo instanceof PDO && empty($GLOBALS['_FLOW_PDO_REPLACING'])) {
        try {
            flow_pdo_replace($pdo);
        } catch (Throwable) {
        }
    }
    $code = flow_pdo_mysql_gone_code($e);
    throw new FlowPdoCommitUnknownException('mysql ' . $code . ' commit', 0, $e);
}

/** Skickar COMMIT. 2006/2013 blir FlowPdoCommitUnknownException, inte ett omförsök. */
function flow_pdo_send_commit(PDO $pdo, callable $send): void
{
    $GLOBALS['_FLOW_PDO_COMMITTING'] = true;
    try {
        $fail = $GLOBALS['_FLOW_PDO_COMMIT_FAIL'] ?? null;
        if ($fail instanceof PDOException) {
            unset($GLOBALS['_FLOW_PDO_COMMIT_FAIL']);
            throw $fail;
        }
        $send();
    } catch (FlowPdoCommitUnknownException $e) {
        throw $e;
    } catch (PDOException $e) {
        if (flow_pdo_mysql_gone($e)) {
            flow_pdo_raise_commit_unknown($e, $pdo);
        }
        throw $e;
    } finally {
        unset($GLOBALS['_FLOW_PDO_COMMITTING']);
    }
}

/** Avslutar en transaktion från flow_pdo_begin_immediate eller beginTransaction. */
function flow_pdo_end(PDO $pdo, bool $commit): void
{
    $raw = flow_pdo_raw_tx_map();
    if (isset($raw[$pdo])) {
        unset($raw[$pdo]);
        if ($commit) {
            try {
                flow_pdo_send_commit($pdo, static function () use ($pdo): void {
                    $pdo->exec('COMMIT');
                });
            } catch (Throwable $e) {
                if (function_exists('flow_inkorg_rev_after_close')) {
                    flow_inkorg_rev_after_close($pdo, false);
                }
                throw $e;
            }
            if (function_exists('flow_inkorg_rev_after_close')) {
                flow_inkorg_rev_after_close($pdo, true);
            }

            return;
        }
        $pdo->exec('ROLLBACK');
        if (function_exists('flow_inkorg_rev_after_close')) {
            flow_inkorg_rev_after_close($pdo, false);
        }

        return;
    }
    if (!$pdo->inTransaction()) {
        return;
    }
    if ($commit) {
        flow_pdo_send_commit($pdo, static function () use ($pdo): void {
            $pdo->commit();
        });

        return;
    }
    $pdo->rollBack();
}

function flow_pdo_tx_closed_error(Throwable $e): bool
{
    $msg = $e->getMessage();

    return str_contains($msg, 'no active transaction')
        || str_contains($msg, 'no transaction is active');
}

function flow_pdo_tx_finish(PDO $pdo, bool $commit): void
{
    $raw = flow_pdo_raw_tx_map();
    if (isset($raw[$pdo])) {
        flow_pdo_end($pdo, $commit);

        return;
    }
    if (!$pdo->inTransaction()) {
        return;
    }
    try {
        if ($commit) {
            flow_pdo_send_commit($pdo, static function () use ($pdo): void {
                $pdo->commit();
            });
        } else {
            $pdo->rollBack();
        }
    } catch (FlowPdoCommitUnknownException $e) {
        throw $e;
    } catch (Throwable $e) {
        try {
            $still = $pdo->inTransaction();
        } catch (Throwable) {
            $still = false;
        }
        if ($still && !flow_pdo_tx_closed_error($e)) {
            throw $e;
        }
    }
}

/**
 * En PDO, en transaktion. Nästlade anrop delar den yttersta.
 * Bara djup 0 kör beginTransaction och commit eller rollBack.
 * 1203 kör inte om $fn. Bara anslutningen i flow_pdo_open_once gör det.
 * 2006 och 2013 före COMMIT: yttersta anropet kör hela enheten en gång till.
 * 2006 och 2013 under COMMIT: FlowPdoCommitUnknownException, enheten körs inte om.
 *
 * @template T
 * @param callable(PDO): T $fn
 * @return T
 */
function flow_pdo_transaction(PDO $pdo, callable $fn): mixed
{
    $GLOBALS['_FLOW_PDO_TX_STACK'] = (int) ($GLOBALS['_FLOW_PDO_TX_STACK'] ?? 0) + 1;
    try {
        $current = $pdo;
        $retry = true;
        while (true) {
            try {
                return flow_pdo_transaction_once($current, $fn);
            } catch (FlowPdoCommitUnknownException $e) {
                throw $e;
            } catch (PDOException $e) {
                $outer = (int) ($GLOBALS['_FLOW_PDO_TX_STACK'] ?? 0) === 1;
                if (!$outer || !$retry || !flow_pdo_mysql_gone($e)) {
                    throw $e;
                }
                $retry = false;
                $next = flow_pdo_replaced($current);
                if (!$next instanceof PDO) {
                    $next = flow_pdo_replace($current);
                }
                $current = $next;
            }
        }
    } finally {
        $left = (int) ($GLOBALS['_FLOW_PDO_TX_STACK'] ?? 1) - 1;
        if ($left <= 0) {
            unset($GLOBALS['_FLOW_PDO_TX_STACK']);
        } else {
            $GLOBALS['_FLOW_PDO_TX_STACK'] = $left;
        }
    }
}

/**
 * @template T
 * @param callable(PDO): T $fn
 * @return T
 */
function flow_pdo_transaction_once(PDO $pdo, callable $fn): mixed
{
    $map = flow_pdo_tx_map();
    $depth = isset($map[$pdo]) ? (int) $map[$pdo] : 0;
    $owner = $depth === 0 && !flow_pdo_in_tx($pdo);
    if ($owner) {
        try {
            $pdo->beginTransaction();
        } catch (Throwable $e) {
            if (flow_pdo_is_max_user_connections($e)) {
                flow_pdo_busy_fail($e);
            }
            throw $e;
        }
    }
    $map[$pdo] = $depth + 1;
    $goneMark = (int) ($GLOBALS['_FLOW_PDO_GONE_GEN'] ?? 0);
    try {
        $result = $fn($pdo);
        if ($owner && (int) ($GLOBALS['_FLOW_PDO_GONE_GEN'] ?? 0) !== $goneMark) {
            $gone = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006);
            $gone->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
            throw $gone;
        }
        if ($depth === 0) {
            unset($map[$pdo]);
        } else {
            $map[$pdo] = $depth;
        }
        if ($owner) {
            flow_pdo_tx_finish($pdo, true);
        }

        return $result;
    } catch (Throwable $e) {
        if ($depth === 0) {
            unset($map[$pdo]);
        } else {
            $map[$pdo] = $depth;
        }
        if ($owner && !$e instanceof FlowPdoCommitUnknownException) {
            try {
                flow_pdo_tx_finish($pdo, false);
            } catch (Throwable) {
            }
        }
        if ($owner && flow_pdo_is_max_user_connections($e)) {
            flow_pdo_busy_fail($e);
        }
        throw $e;
    }
}
