<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/sms/SmsRepository.php';
require_once __DIR__ . '/sms/SmsDomain.php';
require_once __DIR__ . '/sms/SmsTransport.php';
require_once __DIR__ . '/sms/SmsApi.php';

/**
 * Skickade SMS och mejlflaggor i SQL. Tabellerna skapas här, inte i src/db.php.
 * PDO kommer från flow_store(), som öppnar via flow_pdo_connect_sqlite/mysql.
 * sms-sent.json läses som reserv tills importen är gjord och skrivs inte längre.
 */

function flow_sms_store_pdo(): ?PDO
{
    if (function_exists('flow_store')) {
        try {
            $store = flow_store();
            if ($store instanceof FlowPdoStore) {
                return $store->pdo();
            }
        } catch (Throwable) {
        }
    }
    return flow_sms_store_sqlite_fallback();
}

/** Testharnessens SQLite, aldrig produktion: öppnar samma sqlite-fil som PDO-hjälparen skulle använt. */
function flow_sms_store_sqlite_fallback(): ?PDO
{
    $cached = $GLOBALS['_FLOW_SIDE_SQLITE'] ?? null;
    if ($cached instanceof PDO) {
        return $cached;
    }
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return null;
    }
    $path = (string) (function_exists('flow_config') ? (flow_config()['db']['sqlite_path'] ?? '') : '');
    if ($path === '' || (function_exists('flow_store_path_is_public_data') && flow_store_path_is_public_data($path))) {
        return null;
    }
    try {
        if (function_exists('flow_data_dir_ready')) {
            flow_data_dir_ready($path);
        }
        $pdo = function_exists('flow_pdo_connect_sqlite') ? flow_pdo_connect_sqlite() : null;
        if (!$pdo instanceof PDO) {
            return null;
        }
        $GLOBALS['_FLOW_SIDE_SQLITE'] = $pdo;
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

function flow_sms_store_driver(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

function flow_sms_store_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('sms_store_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    $done[$pdo] = true;
    if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi !== 'cli' && $sapi !== 'phpdbg' && ($method === 'GET' || $method === 'HEAD') && empty($GLOBALS['_FLOW_TICK']) && empty($GLOBALS['_FLOW_SCHEMA_DDL'])) {
        return;
    }
    if (flow_sms_store_driver($pdo) === 'mysql') {
        flow_sms_repo($pdo)->applySchema([
            'CREATE TABLE IF NOT EXISTS sms_sent (
                booking_id INT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                PRIMARY KEY (booking_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS sms_sent_state (
                id TINYINT UNSIGNED NOT NULL,
                tenant_id INT NOT NULL,
                imported TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ]);
        flow_ensure_tenant_indexes($pdo, 'mysql', ['sms_sent', 'sms_sent_state']);
        return;
    }
    flow_sms_repo($pdo)->applySchema([
        'CREATE TABLE IF NOT EXISTS sms_sent (
            booking_id INTEGER PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            payload TEXT NOT NULL
        )',
        'CREATE TABLE IF NOT EXISTS sms_sent_state (
            id INTEGER PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            imported INTEGER NOT NULL DEFAULT 0
        )',
    ]);
    flow_ensure_tenant_indexes($pdo, 'sqlite', ['sms_sent', 'sms_sent_state']);
}

function flow_sms_store_is_imported(PDO $pdo): bool
{
    return flow_sms_repo($pdo)->isImported();
}

function flow_sms_store_mark_imported(PDO $pdo): void
{
    flow_sms_memo('reset'); // skrivning: minnet töms (fynd 27)
    flow_sms_repo($pdo)->markImported();
}

/** @return array<string, array<string, mixed>> */
function flow_sms_json_read(): array
{
    if (!function_exists('flow_sms_sent_path') || flow_tenant_param() !== 1) {
        return []; // fas 4: JSON-filen är flows (från före SQL); andra kunder läser och kopierar den aldrig
    }
    $path = flow_sms_sent_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $data = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($data)) {
        return [];
    }
    $out = [];
    foreach ($data as $key => $row) {
        if (is_array($row)) {
            $out[(string) $key] = $row;
        }
    }
    return $out;
}

/** @return array<string, array<string, mixed>> */
function flow_sms_store_read_sql(PDO $pdo): array
{
    return flow_sms_repo($pdo)->readAll();
}

function flow_sms_store_payload(array $row): ?string
{
    $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json === false ? null : $json;
}

function flow_sms_store_insert_ignore(PDO $pdo, int $bookingId, string $payload): void
{
    flow_sms_memo('reset'); // skrivning: minnet töms (fynd 27)
    flow_sms_repo($pdo)->insertIgnore($bookingId, $payload);
}

function flow_sms_store_upsert(PDO $pdo, int $bookingId, string $payload): void
{
    flow_sms_memo('reset'); // skrivning: minnet töms (fynd 27)
    flow_sms_repo($pdo)->upsert($bookingId, $payload);
}

/**
 * @return array{inserted:int,skipped:int,json_rows:int}
 */
function flow_sms_store_copy_json(PDO $pdo): array
{
    $json = flow_sms_json_read();
    $have = flow_sms_repo($pdo)->bookingIdSet();
    $inserted = 0;
    $skipped = 0;
    foreach ($json as $key => $row) {
        $id = (int) $key;
        if ($id < 0) {
            $skipped++;
            continue;
        }
        if (isset($have[(string) $id])) {
            $skipped++;
            continue;
        }
        $payload = flow_sms_store_payload($row);
        if ($payload === null) {
            $skipped++;
            continue;
        }
        flow_sms_store_insert_ignore($pdo, $id, $payload);
        $have[(string) $id] = true;
        $inserted++;
    }
    return ['inserted' => $inserted, 'skipped' => $skipped, 'json_rows' => count($json)];
}

/** @return array<string, array<string, mixed>> */
function flow_sms_store_load(): array
{
    if (isset($GLOBALS['_FLOW_SMS_SENT_LOADS'])) {
        $GLOBALS['_FLOW_SMS_SENT_LOADS']++; // mätning för tester och bench (samma mönster som bookings)
    }
    $pdo = flow_sms_store_pdo();
    if (!$pdo instanceof PDO) {
        return flow_sms_json_read();
    }
    try {
        flow_sms_store_ensure($pdo);
        $sql = flow_sms_store_read_sql($pdo);
    } catch (Throwable) {
        error_log('SMS: SQL-läsning misslyckades.');

        return [];
    }
    if (flow_sms_store_is_imported($pdo) || $sql !== []) {
        return $sql;
    }

    return flow_sms_json_read();
}

/**
 * Kalenderloggens sms-snapshot för en vecka (SmsRepository::readWeek). Före import, utan SQL eller vid fel: hela
 * snapshoten som förr, så att legacy-läget oförändrat.
 *
 * @param list<int> $matchedIds
 * @return array<string, array<string, mixed>>
 */
function flow_sms_sent_store_week(string $from, string $to, array $matchedIds): array
{
    if (flow_sms_memo('get') !== null) {
        return flow_sms_sent_store();
    }
    $pdo = flow_sms_store_pdo();
    if (!$pdo instanceof PDO) {
        return flow_sms_sent_store();
    }
    try {
        flow_sms_store_ensure($pdo);
        $repo = flow_sms_repo($pdo);
        if (!$repo->isImported()) {
            return flow_sms_sent_store();
        }

        return $repo->readWeek($from, $to, $matchedIds);
    } catch (Throwable) {
        return flow_sms_sent_store();
    }
}

/**
 * Körningsminne för sms-tick (fynd 27): sms_sent läses en gång per körning i stället för en gång per bokning.
 * Aktivt bara mellan begin och end i flow_sms_tick_locked. Töms vid varje skrivning (flow_sms_store_write_tx).
 * Dubblettspärren, flow_sms_channel_claim, läser alltid färskt från SQL under lås.
 *
 * @return array<string, array<string, mixed>>|null
 */
function flow_sms_memo(string $op, ?array $rows = null): ?array
{
    static $active = false;
    static $memo = null;
    if ($op === 'begin' || $op === 'end') {
        $active = $op === 'begin';
        $memo = null;
        return null;
    }
    if ($op === 'reset') {
        $memo = null;
        return null;
    }
    if ($op === 'put') {
        if ($active) {
            $memo = $rows;
        }
        return $rows;
    }

    return $active ? $memo : null;
}

/** @param callable(PDO): mixed $fn */
function flow_sms_store_write_tx(PDO $pdo, callable $fn): mixed
{
    flow_sms_memo('reset');
    try {
        return flow_sms_store_write_tx_run($pdo, $fn);
    } finally {
        flow_sms_memo('reset');
    }
}

/** @param callable(PDO): mixed $fn */
function flow_sms_store_write_tx_run(PDO $pdo, callable $fn): mixed
{
    if (function_exists('flow_pdo_in_tx') && flow_pdo_in_tx($pdo)) {
        return $fn($pdo);
    }
    if (flow_sms_store_driver($pdo) === 'sqlite' && function_exists('flow_pdo_begin_immediate') && function_exists('flow_pdo_end')) {
        flow_pdo_begin_immediate($pdo);
        try {
            $result = $fn($pdo);
            flow_pdo_end($pdo, true);

            return $result;
        } catch (Throwable $e) {
            try {
                flow_pdo_end($pdo, false);
            } catch (Throwable) {
            }
            throw $e;
        }
    }

    return flow_pdo_transaction($pdo, $fn);
}

function flow_sms_claim_file_path(int $bookingId, string $channel, string $startsAt): ?string
{
    if (!function_exists('flow_db_slot_dir')) {
        return null;
    }
    $dir = flow_db_slot_dir() . '/sms-claims';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    $slot = substr(hash('sha256', $startsAt), 0, 12);

    return $dir . '/' . $bookingId . '-' . $channel . '-' . $slot;
}

/** @return 'send'|'held'|'sent'|'unstored' */
function flow_sms_channel_claim_file(int $bookingId, string $startsAt, string $channel): string
{
    $path = flow_sms_claim_file_path($bookingId, $channel, $startsAt);
    if ($path === null) {
        return 'unstored';
    }
    $fh = fopen($path, 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if (is_resource($fh)) {
            fclose($fh);
        }

        return 'unstored';
    }
    try {
        rewind($fh);
        $raw = stream_get_contents($fh);
        $state = is_string($raw) ? trim($raw) : '';
        if ($state === 'sent') {
            return 'sent';
        }
        if (str_starts_with($state, 'c:') && (time() - (int) substr($state, 2)) < flow_sms_claim_ttl()) {
            return 'held';
        }
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, 'c:' . time());
        fflush($fh);

        return 'send';
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function flow_sms_channel_release_file(int $bookingId, string $channel, string $startsAt): void
{
    $path = flow_sms_claim_file_path($bookingId, $channel, $startsAt);
    if ($path === null || !is_file($path)) {
        return;
    }
    $fh = fopen($path, 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if (is_resource($fh)) {
            fclose($fh);
        }

        return;
    }
    $raw = stream_get_contents($fh);
    $state = is_string($raw) ? trim($raw) : '';
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($state !== 'sent') {
        @unlink($path);
    }
}

/** Filflagga som överlever en misslyckad SQL-skrivning efter ett lyckat utskick. */
function flow_sms_channel_file_is_sent(int $bookingId, string $channel, string $startsAt): bool
{
    if (!function_exists('flow_db_slot_dir')) {
        return false;
    }
    $dir = flow_db_slot_dir() . '/sms-claims';
    if (!is_dir($dir)) {
        return false;
    }
    $path = flow_sms_claim_file_path($bookingId, $channel, $startsAt);
    if ($path === null || !is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);

    return is_string($raw) && trim($raw) === 'sent';
}

function flow_sms_channel_file_mark_sent(int $bookingId, string $channel, string $startsAt): void
{
    $path = flow_sms_claim_file_path($bookingId, $channel, $startsAt);
    if ($path === null) {
        return;
    }
    $fh = fopen($path, 'c+');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if (is_resource($fh)) {
            fclose($fh);
        }

        return;
    }
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, 'sent');
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
}

/**
 * Tar bokningen innan leverantören anropas.
 * sent = flaggan är redan satt. held = ett annat anrop äger anspråket.
 * send = den här körningen får skicka. unstored = anspråket gick inte att spara.
 *
 * @return 'send'|'held'|'sent'|'unstored'
 */
function flow_sms_channel_claim(int $bookingId, string $startsAt, string $channel): string
{
    if ($bookingId <= 0 || !in_array($channel, ['sms', 'email'], true)) {
        return 'unstored';
    }
    $pdo = flow_sms_store_pdo();
    if (!$pdo instanceof PDO) {
        return flow_sms_channel_claim_file($bookingId, $startsAt, $channel);
    }
    try {
        if (!function_exists('flow_pdo_tx_busy') || !flow_pdo_tx_busy($pdo)) {
            flow_sms_store_ensure($pdo);
        }
        $claimed = flow_sms_store_write_tx($pdo, static function (PDO $pdo) use ($bookingId, $startsAt, $channel): string {
            if (!flow_sms_store_is_imported($pdo)) {
                flow_sms_store_copy_json($pdo);
            }
            flow_sms_store_insert_ignore($pdo, $bookingId, '{}');
            $raw = flow_sms_repo($pdo)->lockPayload($bookingId);
            $prev = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($prev)) {
                $prev = [];
            }
            $decision = flow_sms_channel_claim_decision($prev, $startsAt, $channel);
            if ($decision === 'send' && flow_sms_channel_file_is_sent($bookingId, $channel, $startsAt)) {
                return 'sent';
            }
            if ($decision !== 'send') {
                return $decision;
            }
            $prev[$channel . '_claim_at'] = time();
            $prev[$channel . '_claim_starts'] = $startsAt;
            if (!isset($prev['starts_at']) || trim((string) $prev['starts_at']) === '') {
                $prev['starts_at'] = $startsAt;
            }
            $payload = flow_sms_store_payload($prev);
            if ($payload === null) {
                return 'unstored';
            }
            flow_sms_store_upsert($pdo, $bookingId, $payload);
            flow_sms_store_mark_imported($pdo);

            return 'send';
        });

        return is_string($claimed) ? $claimed : 'unstored';
    } catch (Throwable) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('sms', 'sms_sent-anspråk misslyckades');
        }

        return 'unstored';
    }
}

/** Spärren köade SMS:et (svaret queued). Markeringen hindrar nya köer för bokningen (fynd 28). */
function flow_sms_queued_mark(int $bookingId, string $startsAt): void
{
    flow_sms_store_update($bookingId, static function (?array $prev) use ($startsAt): array {
        $prev = is_array($prev) ? $prev : [];
        $prev['sms_queued_starts'] = $startsAt;

        return $prev;
    });
}

function flow_sms_channel_release(int $bookingId, string $channel, string $startsAt): void
{
    if ($bookingId <= 0 || !in_array($channel, ['sms', 'email'], true)) {
        return;
    }
    $pdo = flow_sms_store_pdo();
    if (!$pdo instanceof PDO) {
        flow_sms_channel_release_file($bookingId, $channel, $startsAt);

        return;
    }
    flow_sms_store_update($bookingId, static function (?array $prev) use ($channel): array {
        if (!is_array($prev)) {
            throw new RuntimeException('flow-sms-skip');
        }
        unset($prev[$channel . '_claim_at'], $prev[$channel . '_claim_starts']);

        return $prev;
    });
}

/** @param callable(?array<string, mixed>): array<string, mixed> $fn */
function flow_sms_store_update(int $bookingId, callable $fn): bool
{
    if ($bookingId < 0) {
        return false;
    }
    $pdo = flow_sms_store_pdo();
    if (!$pdo instanceof PDO) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('sms', 'sms_sent saknar databas');
        }

        return false;
    }
    try {
        if (!function_exists('flow_pdo_tx_busy') || !flow_pdo_tx_busy($pdo)) {
            flow_sms_store_ensure($pdo);
        }
        flow_sms_store_write_tx($pdo, static function (PDO $pdo) use ($bookingId, $fn): void {
            if (!flow_sms_store_is_imported($pdo)) {
                flow_sms_store_copy_json($pdo);
            }
            $raw = flow_sms_repo($pdo)->lockPayload($bookingId);
            $prev = is_string($raw) ? json_decode($raw, true) : null;
            $row = $fn(is_array($prev) ? $prev : null);
            if (!is_array($row)) {
                throw new RuntimeException('flow-sms-skip');
            }
            $payload = flow_sms_store_payload($row);
            if ($payload === null) {
                throw new RuntimeException('flow-sms-skip');
            }
            flow_sms_store_upsert($pdo, $bookingId, $payload);
            flow_sms_store_mark_imported($pdo);
        });

        return true;
    } catch (Throwable $e) {
        if ($e->getMessage() === 'flow-sms-skip') {
            return true;
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('sms', 'sms_sent kunde inte skrivas');
        }

        return false;
    }
}
