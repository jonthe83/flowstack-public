<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/quotes/QuoteRepository.php';
require_once __DIR__ . '/quotes/integrations.php';
require_once __DIR__ . '/quotes/QuoteDomain.php';
require_once __DIR__ . '/quotes/QuoteApi.php';
require_once __DIR__ . '/offert_logg.php';

/**
 * Offertkön som SQL-utbox. En rad per tråd och produkt.
 * Raden lämnar kön först när utskicket är bekräftat eller ett slutligt hopp är loggat.
 * JSON-filen är kvar som återgång när backend tvingas till json.
 */

function flow_quote_queue_backend(): string
{
    $force = (string) ($GLOBALS['_FLOW_QUOTE_QUEUE_FORCE'] ?? '');
    if ($force === 'json' || $force === 'sql') {
        return $force;
    }
    if (function_exists('flow_cutover_sql') && flow_cutover_sql('quote_queue')) {
        return 'sql';
    }
    // Samma PDO-källor som utboxen (inkluderar testernas temp-sqlite). Ingen ensure här: ingen extra SQL per anrop.
    if (function_exists('flow_data_pdo') && flow_data_pdo() instanceof PDO) {
        return 'sql';
    }
    if (function_exists('flow_store_pdo_override')) {
        try {
            if (flow_store_pdo_override() instanceof PDO) {
                return 'sql';
            }
        } catch (Throwable) {
        }
    }

    return 'json';
}

/** Glöm ensure-memot för PDO:n (#1320) så en självläkning efter «kolumn saknas» faktiskt kör om ensure. */
function flow_quote_outbox_ensure_forget(PDO $pdo): void
{
    if (function_exists('flow_pdo_cache')) {
        $m = flow_pdo_cache('quote_outbox_ensure');
        unset($m[$pdo]);
    }
}

function flow_quote_outbox_pdo(): ?PDO
{
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    // Testens temp-sqlite (json-drivare + flow_store_pdo_override) syns inte i flow_data_pdo.
    if (!$pdo instanceof PDO && function_exists('flow_store_pdo_override')) {
        try {
            $over = flow_store_pdo_override();
        } catch (Throwable) {
            $over = null;
        }
        if ($over instanceof PDO) {
            $pdo = $over;
        }
    }
    if (!$pdo instanceof PDO) {
        return null;
    }
    if (function_exists('flow_ensure_quote_outbox')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        try {
            flow_ensure_quote_outbox($pdo, $driver);
        } catch (Throwable) {
            return null;
        }
    }

    return $pdo;
}

function flow_quote_outbox_driver(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

/**
 * Väntande rader, en per tråd. Skickade och hoppade rader syns inte.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_quote_outbox_load_map(): array
{
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $rows = flow_quote_repo($pdo)->selectOpenMap();
    } catch (Throwable) {
        return [];
    }
    $rank = ['pending' => 0, 'retry' => 1, 'sending' => 2];
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($tid === '' || str_contains($tid, '@')) {
            continue;
        }
        $status = (string) ($row['status'] ?? 'pending');
        $candidate = [
            'at' => (int) ($row['queued_at'] ?? 0),
            'product' => (string) ($row['product'] ?? ''),
            'idem' => (string) ($row['idem_key'] ?? ''),
            'attempts' => (int) ($row['attempts'] ?? 0),
            'next_attempt_at' => (int) ($row['next_attempt_at'] ?? 0),
            'status' => $status,
            'manual_send' => (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0,
            'operator_send' => (int) ($row['operator_send'] ?? 0) === 1 ? 1 : 0,
        ];
        if (!isset($out[$tid])) {
            $out[$tid] = $candidate;
            continue;
        }
        $have = (string) ($out[$tid]['status'] ?? 'pending');
        $better = ($rank[$status] ?? 9) < ($rank[$have] ?? 9);
        $newer = ($rank[$status] ?? 9) === ($rank[$have] ?? 9) && $candidate['at'] >= (int) ($out[$tid]['at'] ?? 0);
        if ($better || $newer) {
            $out[$tid] = $candidate;
        }
    }

    return $out;
}

/**
 * @return array<string, true>
 */
function flow_quote_outbox_pending_keys(PDO $pdo): array
{
    $keys = [];
    foreach (flow_quote_repo($pdo)->selectOpenKeys() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = (string) ($row['idem_key'] ?? '');
        if ($key !== '') {
            $keys[$key] = true;
        }
    }

    return $keys;
}

function flow_quote_outbox_lock_acquire(PDO $pdo): bool
{
    if (flow_quote_outbox_driver($pdo) === 'mysql') {
        try {
            $got = flow_quote_repo($pdo)->mysqlGetLock();
        } catch (Throwable) {
            return false;
        }
        if ($got !== 1) {
            return false;
        }
        $GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_MYSQL'] = true;

        return true;
    }
    $path = flow_data_dir() . '/quote-outbox.lock';
    $fh = @fopen($path, 'c');
    if ($fh === false) {
        return false;
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);

        return false;
    }
    $GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_FH'] = $fh;

    return true;
}

function flow_quote_outbox_lock_release(PDO $pdo): void
{
    if (!empty($GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_MYSQL'])) {
        try {
            flow_quote_repo($pdo)->mysqlReleaseLock();
        } catch (Throwable) {
        }
        unset($GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_MYSQL']);
    }
    $fh = $GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_FH'] ?? null;
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    unset($GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_FH']);
}

/**
 * Ett lås och en transaktion. Återinträde delar den yttersta.
 *
 * @template T
 * @param callable(PDO): T $fn
 * @return T
 */
function flow_quote_outbox_locked(PDO $pdo, callable $fn): mixed
{
    $depth = (int) ($GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_DEPTH'] ?? 0);
    $release = false;
    if ($depth === 0) {
        $release = flow_quote_outbox_lock_acquire($pdo);
        if (!$release) {
            throw new RuntimeException('offertkön kunde inte låsas');
        }
    }
    $GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_DEPTH'] = $depth + 1;
    try {
        if ($depth > 0) {
            return $fn($pdo);
        }

        return flow_pdo_transaction($pdo, static function (PDO $pdo) use ($fn): mixed {
            return $fn($pdo);
        });
    } finally {
        $left = (int) ($GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_DEPTH'] ?? 1) - 1;
        if ($left <= 0) {
            unset($GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_DEPTH']);
            if ($release) {
                flow_quote_outbox_lock_release($pdo);
            }
        } else {
            $GLOBALS['_FLOW_QUOTE_OUTBOX_LOCK_DEPTH'] = $left;
        }
    }
}

/**
 * Ersätter väntande rader med ögonblicksbilden.
 * Skickade och hoppade rader rörs inte.
 * Bara nycklar som fanns i före-bilden och som saknas i bilden tas bort,
 * så en rad som kommer till efter före-bilden får stå.
 * Vakten kastas innan minnet uppdateras.
 *
 * @param array<string, mixed> $all
 */
function flow_quote_outbox_replace_pending(array $all): void
{
    if (function_exists('flow_data_write_guard')) {
        flow_data_write_guard();
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('offertkön saknar SQL');
    }
    $now = flow_quote_outbox_now();
    $rows = [];
    foreach ($all as $tid => $row) {
        if (!is_string($tid) && !is_int($tid)) {
            continue;
        }
        $thread = trim((string) $tid);
        if ($thread === '' || str_contains($thread, '@')) {
            continue;
        }
        $item = is_array($row) ? $row : [];
        $status = (string) ($item['status'] ?? '');
        if ($status === 'sent' || $status === 'skipped' || $status === 'waiting') {
            continue;
        }
        if (!in_array($status, ['pending', 'retry', 'sending'], true)) {
            $status = 'pending';
        }
        $product = trim((string) ($item['product'] ?? ''));
        if (function_exists('mb_substr')) {
            $product = mb_substr($product, 0, 32);
        }
        $idem = flow_quote_outbox_idem($thread, $product, (string) ($item['idem'] ?? ''));
        $rows[$idem] = [
            'idem' => $idem,
            'thread' => function_exists('mb_substr') ? mb_substr($thread, 0, 191) : substr($thread, 0, 191),
            'product' => $product,
            'at' => (int) ($item['at'] ?? time()),
            'attempts' => max(0, (int) ($item['attempts'] ?? 0)),
            'next' => max(0, (int) ($item['next_attempt_at'] ?? 0)),
            'status' => $status,
            'manual' => (int) ($item['manual_send'] ?? 0) === 1 ? 1 : 0,
            'operator' => (int) ($item['operator_send'] ?? 0) === 1 ? 1 : 0,
            // company följer inte med från JSON. Tom kolumn är en äldre rad och hålls inte.
        ];
    }
    flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($rows, $now): void {
        $stored = $GLOBALS['_FLOW_QUOTE_OUTBOX_BEFORE'] ?? null;
        $before = is_array($stored) ? $stored : flow_quote_outbox_pending_keys($pdo);
        $mid = $GLOBALS['_FLOW_QUOTE_OUTBOX_AFTER_BEFORE'] ?? null;
        if (is_callable($mid)) {
            $mid($pdo);
        }
        $repo = flow_quote_repo($pdo);
        foreach ($rows as $row) {
            $repo->upsertPending(
                $row['idem'],
                $row['thread'],
                $row['product'],
                $row['status'],
                $row['attempts'],
                $row['next'],
                $row['at'] > 0 ? $row['at'] : time(),
                $now,
                $row['manual'],
                $row['operator']
            );
        }
        $drop = [];
        foreach ($before as $key => $_own) {
            $key = (string) $key;
            if ($key !== '' && !isset($rows[$key])) {
                $drop[] = $key;
            }
        }
        foreach (array_chunk($drop, 200) as $chunk) {
            $repo->deleteOpenKeys($chunk);
        }
    });
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $GLOBALS['_FLOW_QUOTE_QUEUE_MEM'] = flow_quote_outbox_load_map();
}

/**
 * Rader som får tömmas nu.
 *
 * @return list<array{thread_id:string,product:string,idem:string,attempts:int,at:int,manual_send:int}>
 */
function flow_quote_outbox_due(int $limit): array
{
    $limit = max(1, $limit);
    $now = time();
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        try {
            $fetched = flow_quote_repo($pdo)->selectDue($limit, $now);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($fetched as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = trim((string) ($row['thread_id'] ?? ''));
            if ($tid === '') {
                continue;
            }
            $out[] = [
                'thread_id' => $tid,
                'product' => (string) ($row['product'] ?? ''),
                'idem' => (string) ($row['idem_key'] ?? ''),
                'attempts' => (int) ($row['attempts'] ?? 0),
                'at' => (int) ($row['queued_at'] ?? 0),
                'manual_send' => (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0,
            ];
        }

        return $out;
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $all = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
    $out = [];
    foreach ($all as $tid => $row) {
        if (!is_string($tid) && !is_int($tid)) {
            continue;
        }
        $item = is_array($row) ? $row : [];
        $next = (int) ($item['next_attempt_at'] ?? 0);
        if ($next > $now) {
            continue;
        }
        $status = (string) ($item['status'] ?? 'pending');
        if (!in_array($status, ['pending', 'retry', 'sending', ''], true)) {
            continue;
        }
        $thread = (string) $tid;
        $product = (string) ($item['product'] ?? '');
        $out[] = [
            'thread_id' => $thread,
            'product' => $product,
            'idem' => flow_quote_outbox_idem($thread, $product, (string) ($item['idem'] ?? '')),
            'attempts' => (int) ($item['attempts'] ?? 0),
            'at' => (int) ($item['at'] ?? 0),
            'manual_send' => (int) ($item['manual_send'] ?? 0) === 1 ? 1 : 0,
        ];
        if (count($out) >= $limit) {
            break;
        }
    }

    return $out;
}

/**
 * Tar leaset med en villkorad UPDATE.
 * Träffar pending eller retry där next_attempt_at redan är inne,
 * och ett utgånget sending-lease (next_attempt_at <= nu).
 * Raden blir sending, attempts ökar med ett, och next_attempt_at blir nu+600.
 * En rad som redan har åtta försök hoppas med max_attempts och skickas inte.
 * Bara anropet som fick raden får skicka.
 */
function flow_quote_outbox_claim(string $idem): bool
{
    $idem = trim($idem);
    $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_PREV'] = '';
    $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_REASON'] = '';
    if ($idem === '') {
        return false;
    }
    $now = time();
    $until = $now + flow_quote_outbox_send_lease();
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        $prev = '';
        $claimReason = '';
        try {
            $claimed = flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $now, $until, &$prev, &$claimReason): bool {
                $repo = flow_quote_repo($pdo);
                $got = $repo->selectStatusReason($idem);
                $prev = is_array($got) ? (string) ($got['status'] ?? '') : '';
                $claimReason = is_array($got) ? (string) ($got['reason'] ?? '') : '';
                // En avbruten rad kan redan ha gått ut. reclaim_done kollar already_out före nytt mejl.
                $prev = flow_quote_outbox_claim_seen($prev, $claimReason);
                if ($repo->claimSending($idem, $until, flow_quote_outbox_now(), $now) > 0) {
                    return true;
                }
                flow_quote_outbox_skip_max_attempts($pdo, $idem, $now);

                return false;
            });
        } catch (Throwable) {
            $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_PREV'] = $prev;
            $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_REASON'] = $claimReason;

            return false;
        }
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_PREV'] = $prev;
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_REASON'] = $claimReason;
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return $claimed;
    }
    if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
        return false;
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $all = flow_inbox_quote_queue_load();
    $hit = false;
    $skipped = null;
    foreach ($all as $tid => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
        if ($rowIdem !== $idem) {
            continue;
        }
        $status = (string) ($row['status'] ?? 'pending');
        if ($status === '') {
            $status = 'pending';
        }
        $next = (int) ($row['next_attempt_at'] ?? 0);
        // Samma som SQL: avbruten rad kollar already_out före nytt mejl.
        $claimReason = (string) ($row['reason'] ?? '');
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_REASON'] = $claimReason;
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_PREV'] = flow_quote_outbox_claim_seen($status, $claimReason);
        if (!in_array($status, ['pending', 'retry', 'queued', 'sending'], true) || $next > $now) {
            return false;
        }
        $attempts = (int) ($row['attempts'] ?? 0);
        if ($attempts >= 8 && !flow_quote_outbox_transport_reason((string) ($row['reason'] ?? ''))) {
            unset($all[$tid]);
            $skipped = [
                'thread' => (string) $tid,
                'product' => (string) ($row['product'] ?? ''),
                'attempts' => $attempts,
            ];
            break;
        }
        $row['status'] = 'sending';
        $row['next_attempt_at'] = $until;
        $row['attempts'] = $attempts + 1;
        $row['idem'] = $rowIdem;
        $all[$tid] = $row;
        $hit = true;
        break;
    }
    if ($skipped !== null) {
        flow_inbox_quote_queue_save($all);
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        flow_quote_outbox_log($skipped['thread'], $skipped['product'], 'skipped', 'max_attempts', $skipped['attempts']);

        return false;
    }
    if (!$hit) {
        return false;
    }
    flow_inbox_quote_queue_save($all);
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

    return true;
}

/** Status före senaste claim. Tom när claim inte träffade en rad. */
function flow_quote_outbox_claim_prev(): string
{
    return (string) ($GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_PREV'] ?? '');
}

/**
 * Idem som den här processen har claimat och inte avslutat.
 * Shutdown markerar dem retry med aborted, utan att räkna ett försök till.
 */
function flow_quote_outbox_inflight_arm(): void
{
    if (!empty($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT_ARMED'])) {
        return;
    }
    $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT_ARMED'] = true;
    register_shutdown_function(static function (): void {
        flow_quote_outbox_inflight_abort();
    });
}

function flow_quote_outbox_inflight_add(string $idem, string $tid, string $product): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    flow_quote_outbox_inflight_arm();
    if (!isset($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT']) || !is_array($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'])) {
        $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] = [];
    }
    $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'][$idem] = [
        'thread_id' => $tid,
        'product' => $product,
    ];
}

function flow_quote_outbox_inflight_clear(string $idem): void
{
    $idem = trim($idem);
    if ($idem === '' || !isset($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT']) || !is_array($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'])) {
        return;
    }
    unset($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'][$idem]);
}

/**
 * Sending-rader. Ingen kundtext.
 *
 * @return list<array{idem:string,thread_id:string,product:string,attempts:int,next_attempt_at:int,updated_at:string}>
 */
function flow_quote_outbox_sending_open(): array
{
    $out = [];
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        try {
            $rows = flow_quote_repo($pdo)->selectSendingOpen();
        } catch (Throwable) {
            return [];
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = trim((string) ($row['thread_id'] ?? ''));
            if ($tid === '' || str_contains($tid, '@')) {
                continue;
            }
            $out[] = [
                'idem' => (string) ($row['idem_key'] ?? ''),
                'thread_id' => $tid,
                'product' => (string) ($row['product'] ?? ''),
                'attempts' => (int) ($row['attempts'] ?? 0),
                'next_attempt_at' => (int) ($row['next_attempt_at'] ?? 0),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }

        return $out;
    }
    $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
    foreach ($map as $tid => $row) {
        if (!is_array($row) || (string) ($row['status'] ?? '') !== 'sending') {
            continue;
        }
        $thread = trim((string) $tid);
        if ($thread === '' || str_contains($thread, '@')) {
            continue;
        }
        $product = (string) ($row['product'] ?? '');
        $out[] = [
            'idem' => flow_quote_outbox_idem($thread, $product, (string) ($row['idem'] ?? '')),
            'thread_id' => $thread,
            'product' => $product,
            'attempts' => (int) ($row['attempts'] ?? 0),
            'next_attempt_at' => (int) ($row['next_attempt_at'] ?? 0),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    return $out;
}

function flow_quote_outbox_sending_age(int $nextAttemptAt, string $updatedAt): int
{
    $stamp = $updatedAt !== '' ? strtotime($updatedAt) : false;
    if (is_int($stamp) && $stamp > 0) {
        return max(0, time() - $stamp);
    }
    if ($nextAttemptAt > time()) {
        return max(0, time() - ($nextAttemptAt - flow_quote_outbox_send_lease()));
    }

    return 0;
}

/** @return list<array{thread_id:string,attempts:int,age:int}> */
function flow_quote_outbox_dead_sending(): array
{
    $limit = flow_quote_outbox_dead_after();
    $out = [];
    foreach (flow_quote_outbox_sending_open() as $row) {
        $age = flow_quote_outbox_sending_age((int) $row['next_attempt_at'], (string) $row['updated_at']);
        if ($age < $limit) {
            continue;
        }
        $out[] = [
            'thread_id' => (string) $row['thread_id'],
            'attempts' => (int) $row['attempts'],
            'age' => $age,
        ];
    }

    return $out;
}

function flow_quote_outbox_release_unfinished(string $idem, string $tid, string $product, string $reason): void
{
    $row = flow_quote_outbox_idem_row($idem);
    if (!is_array($row) || (string) ($row['status'] ?? '') !== 'sending') {
        flow_quote_outbox_inflight_clear($idem);

        return;
    }
    // Skickat mejl får inte bli retry för att efterarbetet drog ut på tiden.
    // sent_uncertain är landning som inte fick skrivas som sent. Den får inte bli ett nytt utskick.
    $rowReason = (string) ($row['reason'] ?? '');
    if (flow_quote_outbox_transport_landed($idem) || $rowReason === 'sent_uncertain') {
        if (flow_quote_outbox_transport_landed($idem)) {
            flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'sent');
        } else {
            flow_quote_outbox_mark($idem, 'held', (int) ($row['attempts'] ?? 0), 0, 'sent_uncertain');
            error_log('quote_outbox dead release höll sent_uncertain ' . $idem);
        }
        flow_quote_outbox_inflight_clear($idem);

        return;
    }
    if (in_array($reason, ['dead', 'tidsgrans'], true)) {
        if (flow_quote_outbox_stale_close($tid, $product)) {
            flow_quote_outbox_inflight_clear($idem);

            return;
        }
        if (flow_quote_outbox_reclaim_done($tid, $product, $idem, 'sending')) {
            flow_quote_outbox_inflight_clear($idem);

            return;
        }
    }
    $attempts = (int) ($row['attempts'] ?? 0);
    if (flow_quote_outbox_transport_reason($reason) && flow_quote_outbox_transport_exhausted($tid, $product, $attempts, $reason)) {
        // Släpporsaken (dead, tidsgrans utan märken) ska stå i historiken: raden låg i sending och kan ha hunnit skicka.
        flow_quote_outbox_log($tid, $product, 'retry', $reason, $attempts);
        flow_quote_outbox_transport_giveup($idem, $tid, $product, $attempts, $reason);

        return;
    }
    if (flow_quote_outbox_should_hold($attempts, $reason)) {
        flow_quote_outbox_hold($idem, $tid, $product, $attempts, $reason);

        return;
    }
    $next = time() + flow_quote_outbox_release_delay($attempts, $reason, $rowReason);
    flow_quote_outbox_mark($idem, 'retry', $attempts, $next, $reason);
    $logged = function_exists('flow_quote_drain_timing_reason') ? flow_quote_drain_timing_reason($reason) : $reason;
    flow_quote_outbox_log($tid, $product, 'retry', $logged, $attempts);
    flow_quote_outbox_maybe_alert($idem);
    flow_quote_outbox_inflight_clear($idem);
}

function flow_quote_outbox_release_dead_sending(): int
{
    $n = 0;
    $limit = flow_quote_outbox_dead_after();
    foreach (flow_quote_outbox_sending_open() as $row) {
        $age = flow_quote_outbox_sending_age((int) $row['next_attempt_at'], (string) $row['updated_at']);
        if ($age < $limit) {
            continue;
        }
        flow_quote_outbox_release_unfinished(
            (string) $row['idem'],
            (string) $row['thread_id'],
            (string) $row['product'],
            'dead'
        );
        $after = flow_quote_outbox_idem_row((string) $row['idem']);
        if (is_array($after) && (string) ($after['status'] ?? '') === 'retry') {
            $n++;
        }
    }

    return $n;
}

/**
 * Affärsstopp kan fortfarande skriva held. Tidsbudget och transportfel gör det inte.
 * inbox.offer_send_one släpper en held rad efter kontrollen mot redan skickat.
 */
function flow_quote_outbox_hold(string $idem, string $tid, string $product, int $attempts, string $reason): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    $reason = flow_quote_outbox_circuit_reason($reason) ? $reason : 'aborted';
    flow_quote_outbox_mark($idem, 'held', $attempts, 0, $reason);
    flow_quote_outbox_log($tid, $product, 'held', $reason, $attempts);
    flow_quote_outbox_inflight_clear($idem);
    error_log('quote_outbox held reason=' . $reason . ' attempts=' . $attempts);
    if ($tid === '' || str_contains($tid, '@') || !function_exists('flow_auto_note')) {
        return;
    }
    $note = flow_quote_outbox_rules()['held_note'] ?? null;
    $note = is_string($note) && trim($note) !== '' ? $note : 'offert behöver manuellt utskick – kontrollera Skickat';
    try {
        flow_auto_note($tid, $note);
    } catch (Throwable) {
    }
}

/** @return array{idem:string,thread_id:string,product:string,status:string,attempts:int,deferred:int,deferred_at:int,queued_at:int,alerted_at:int,reason:string}|null */
function flow_quote_outbox_alert_snapshot(string $idem): ?array
{
    $idem = trim($idem);
    if ($idem === '') {
        return null;
    }
    $pack = static function (string $thread, array $row) use ($idem): array {
        return [
            'idem' => $idem,
            'thread_id' => $thread,
            'product' => (string) ($row['product'] ?? ''),
            'status' => (string) ($row['status'] ?? 'pending'),
            'attempts' => (int) ($row['attempts'] ?? 0),
            'deferred' => (int) ($row['deferred'] ?? 0),
            'deferred_at' => (int) ($row['deferred_at'] ?? 0),
            'queued_at' => (int) ($row['queued_at'] ?? $row['at'] ?? 0),
            'alerted_at' => (int) ($row['alerted_at'] ?? 0),
            'reason' => (string) ($row['reason'] ?? ''),
        ];
    };
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $tid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem !== $idem) {
                continue;
            }

            return $pack((string) $tid, $row);
        }

        return null;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        $row = flow_quote_repo($pdo)->selectAlertRow($idem);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }

    return $pack((string) ($row['thread_id'] ?? ''), $row);
}

function flow_quote_outbox_alert_claim(string $idem): bool
{
    $idem = trim($idem);
    if ($idem === '') {
        return false;
    }
    $now = time();
    if (flow_quote_queue_backend() !== 'sql') {
        if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
            return false;
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $all = flow_inbox_quote_queue_load();
        $won = false;
        foreach ($all as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $key, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem !== $idem) {
                continue;
            }
            if ((int) ($row['alerted_at'] ?? 0) > 0) {
                break;
            }
            $row['alerted_at'] = $now;
            $all[$key] = $row;
            $won = true;
            break;
        }
        if ($won) {
            flow_inbox_quote_queue_save($all);
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return $won;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        $won = false;
        flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $now, &$won): void {
            $won = flow_quote_repo($pdo)->claimAlert($idem, $now) > 0;
        });
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return $won;
    } catch (Throwable) {
        return false;
    }
}

function flow_quote_outbox_maybe_alert(string $idem): bool
{
    $row = flow_quote_outbox_alert_snapshot($idem);
    if ($row === null) {
        return false;
    }
    $status = (string) $row['status'];
    if (!in_array($status, ['pending', 'retry', 'sending', 'waiting'], true)) {
        return false;
    }
    if ((int) $row['alerted_at'] > 0) {
        return false;
    }
    if (!flow_quote_outbox_stuck_row((int) $row['attempts'], (int) $row['deferred'], (int) $row['queued_at'], (int) $row['deferred_at'])) {
        return false;
    }
    if (!flow_quote_outbox_alert_claim($idem)) {
        return false;
    }
    $tid = trim((string) $row['thread_id']);
    $product = trim((string) $row['product']);
    $cause = flow_quote_outbox_alert_cause((string) $row['reason']);
    $message = 'Offerten ligger kvar i kön. tråd ' . $tid . ', produkt ' . $product . ', orsak ' . $cause . '.';
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('offert', $message, [
            'fingerprint' => hash('sha256', 'quote-outbox-stuck|' . $idem),
            'dedupe_seconds' => 86400 * 365,
            'skip_request' => true,
            'ref' => substr(hash('sha256', $idem), 0, 16),
        ]);
    }

    return true;
}

/** @return list<array<string, mixed>> */
function flow_quote_outbox_stuck_rows(int $limit = 40): array
{
    $limit = max(1, min(40, $limit));
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $rows = flow_quote_repo($pdo)->selectStuck($limit);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        if ($tid === '' || str_contains($tid, '@')) {
            continue;
        }
        $out[] = [
            'thread_id' => $tid,
            'product' => (string) ($row['product'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'attempts' => (int) ($row['attempts'] ?? 0),
            'reason' => flow_quote_outbox_reason((string) ($row['reason'] ?? '')),
            'queued_at' => (int) ($row['queued_at'] ?? 0),
            'events' => flow_quote_outbox_events($tid),
        ];
    }

    return $out;
}

/** Claimad rad som fortfarande är sending blir retry med kort backoff. Försöken rörs inte. */
function flow_quote_outbox_inflight_abort(): void
{
    $open = $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] ?? [];
    $GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] = [];
    if (!is_array($open) || $open === []) {
        return;
    }
    foreach ($open as $idem => $meta) {
        $idem = trim((string) $idem);
        if ($idem === '' || !is_array($meta)) {
            continue;
        }
        try {
            $row = flow_quote_outbox_idem_row($idem);
            if (!is_array($row) || (string) ($row['status'] ?? '') !== 'sending') {
                continue;
            }
            $attempts = (int) ($row['attempts'] ?? 0);
            $tid = (string) ($meta['thread_id'] ?? '');
            $product = (string) ($meta['product'] ?? $row['product'] ?? '');
            if (flow_quote_outbox_transport_landed($idem) || (string) ($row['reason'] ?? '') === 'sent_uncertain') {
                if (flow_quote_outbox_transport_landed($idem)) {
                    flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'sent');
                } else {
                    flow_quote_outbox_mark($idem, 'held', $attempts, 0, 'sent_uncertain');
                }

                continue;
            }
            // Med 0 tar den avbrutna raden första platsen i varje drain och raderna bakom väljs aldrig.
            $next = time() + flow_quote_outbox_release_delay($attempts, 'aborted', (string) ($row['reason'] ?? ''));
            flow_quote_outbox_mark($idem, 'retry', $attempts, $next, 'aborted');
            flow_quote_outbox_log(
                (string) ($meta['thread_id'] ?? ''),
                (string) ($meta['product'] ?? $row['product'] ?? ''),
                'retry',
                'aborted',
                $attempts
            );
        } catch (Throwable) {
        }
    }
}

/** Försök 8 är redan gjort. Raden hoppas och loggas, den skickas inte. */
function flow_quote_outbox_skip_max_attempts(PDO $pdo, string $idem, int $now): void
{
    $repo = flow_quote_repo($pdo);
    if ($repo->skipMaxAttempts($idem, flow_quote_outbox_now(), $now) < 1) {
        return;
    }
    $got = $repo->selectThreadProductAttempts($idem);
    if (!is_array($got)) {
        return;
    }
    flow_quote_outbox_log(
        (string) ($got['thread_id'] ?? ''),
        (string) ($got['product'] ?? ''),
        'skipped',
        'max_attempts',
        (int) ($got['attempts'] ?? 0)
    );
}

function flow_quote_outbox_log(string $tid, string $product, string $status, string $reason, int $attempts): void
{
    $entry = [
        'thread_id' => $tid,
        'product' => $product,
        'status' => $status,
        'reason' => flow_quote_outbox_reason($reason),
        'attempts' => $attempts,
    ];
    $GLOBALS['_FLOW_QUOTE_OUTBOX_LOG'][] = $entry;
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        flow_quote_repo($pdo)->insertEvent(
            flow_quote_outbox_now(),
            function_exists('mb_substr') ? mb_substr($tid, 0, 191) : substr($tid, 0, 191),
            function_exists('mb_substr') ? mb_substr($product, 0, 32) : substr($product, 0, 32),
            function_exists('mb_substr') ? mb_substr($status, 0, 16) : substr($status, 0, 16),
            $entry['reason'],
            $attempts
        );
    } catch (Throwable) {
    }
}

/** @return list<array{status:string,reason:string,attempts:int,product:string}> */
function flow_quote_outbox_events(string $tid): array
{
    $pdo = flow_quote_outbox_pdo();
    $out = [];
    if ($pdo instanceof PDO && $tid !== '') {
        try {
            foreach (flow_quote_repo($pdo)->selectEvents($tid) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $out[] = flow_quote_outbox_event_public($row);
            }
        } catch (Throwable) {
            $out = [];
        }
    }
    if ($out !== []) {
        return $out;
    }
    foreach ((array) ($GLOBALS['_FLOW_QUOTE_OUTBOX_LOG'] ?? []) as $row) {
        if (!is_array($row) || (string) ($row['thread_id'] ?? '') !== $tid) {
            continue;
        }
        $out[] = flow_quote_outbox_event_public($row);
    }

    return $out;
}

function flow_quote_outbox_attempts(string $idem): int
{
    if ($idem === '') {
        return 0;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $row) {
            if (is_array($row) && (string) ($row['idem'] ?? '') === $idem) {
                return (int) ($row['attempts'] ?? 0);
            }
        }

        return 0;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return 0;
    }
    try {
        return (int) flow_quote_repo($pdo)->selectAttempts($idem);
    } catch (Throwable) {
        return 0;
    }
}


function flow_quote_outbox_state_visible(string $status): string
{
    if (in_array($status, ['done', 'reminder_created'], true)) {
        return 'sent';
    }

    return $status;
}

function flow_quote_outbox_state(string $tid, string $product = ''): string
{
    $tid = trim($tid);
    $product = trim($product);
    if ($tid === '') {
        return 'absent';
    }
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return 'absent';
        }
        try {
            $repo = flow_quote_repo($pdo);
            if ($product !== '') {
                $status = $repo->selectStatusByIdem(flow_quote_outbox_idem($tid, $product));
                if (is_string($status) && $status !== '') {
                    return flow_quote_outbox_state_visible($status);
                }
            }
            $status = $repo->selectStatusByThread($tid);

            return is_string($status) && $status !== '' ? flow_quote_outbox_state_visible($status) : 'absent';
        } catch (Throwable) {
            return 'absent';
        }
    }
    $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
    $row = $map[$tid] ?? null;
    if (!is_array($row)) {
        return 'absent';
    }
    if ($product !== '' && (string) ($row['product'] ?? '') !== '' && (string) ($row['product'] ?? '') !== $product) {
        return 'absent';
    }
    $status = (string) ($row['status'] ?? 'pending');

    return $status !== '' ? flow_quote_outbox_state_visible($status) : 'pending';
}

function flow_quote_outbox_mark(string $idem, string $status, int $attempts, int $nextAt, string $reason): void
{
    $reason = flow_quote_outbox_reason($reason);
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if ($pdo instanceof PDO && $idem !== '') {
            try {
                flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $status, $attempts, $nextAt, $reason): void {
                    flow_quote_repo($pdo)->mark($idem, $status, $attempts, $nextAt, $reason, flow_quote_outbox_now());
                });
            } catch (Throwable) {
            }
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return;
    }
    if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
        return;
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $all = flow_inbox_quote_queue_load();
    foreach ($all as $tid => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
        if ($rowIdem !== $idem) {
            continue;
        }
        $row['status'] = $status;
        $row['attempts'] = $attempts;
        $row['next_attempt_at'] = $nextAt;
        $row['idem'] = $rowIdem;
        $row['reason'] = $reason;
        $all[$tid] = $row;
    }
    flow_inbox_quote_queue_save($all);
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
}

/** Sant bara för drainens medvetna håll. Andra hoppor, även de som nämner manuell åtgärd senare, räknas inte. */
function flow_quote_outbox_manual_hold_reason(string $reason): bool
{
    $reason = flow_quote_outbox_reason($reason);

    return $reason !== '' && str_starts_with($reason, 'kräver manuell åtgärd');
}

/**
 * Sätter bara operator_send. manual_send, status, försök och orsak lämnas.
 * Operatörens confirm=1 och omköning av ett manuellt håll räknas som manuella
 * utan att släppa Grok-osäkerhet.
 */
function flow_quote_outbox_mark_operator(string $idem): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        try {
            flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem): void {
                flow_quote_repo($pdo)->markOperator($idem, flow_quote_outbox_now());
            });
        } catch (Throwable) {
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return;
    }
    if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
        return;
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $all = flow_inbox_quote_queue_load();
    $changed = false;
    foreach ($all as $tid => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
        if ($rowIdem !== $idem) {
            continue;
        }
        $row['operator_send'] = 1;
        $all[$tid] = $row;
        $changed = true;
    }
    if ($changed) {
        flow_inbox_quote_queue_save($all);
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
}

/**
 * Öppnar bara en rad som drain avslutade för auto_quote_manual.
 * Anropas från den manuella kön. Andra skipped-orsaker lämnas.
 * Reason blir tom och operator_send sätts, så drain skickar raden som manuell.
 */
function flow_quote_outbox_reopen_manual_hold(string $threadId): bool
{
    $threadId = trim($threadId);
    if ($threadId === '' || str_contains($threadId, '@')) {
        return false;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        if (!function_exists('flow_inbox_quote_queue_load')) {
            return false;
        }
        $map = flow_inbox_quote_queue_load();
        $row = $map[$threadId] ?? null;
        if (!is_array($row) || (string) ($row['status'] ?? '') !== 'skipped') {
            return false;
        }
        if (!flow_quote_outbox_manual_hold_reason((string) ($row['reason'] ?? ''))) {
            return false;
        }
        $product = trim((string) ($row['product'] ?? ''));
        $idem = flow_quote_outbox_idem($threadId, $product, (string) ($row['idem'] ?? ''));
        if ($idem === '') {
            return false;
        }
        flow_quote_outbox_mark($idem, 'pending', 0, 0, '');
        flow_quote_outbox_mark_operator($idem);
        flow_quote_outbox_log($threadId, $product, 'pending', '', 0);

        return true;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        $rows = flow_quote_repo($pdo)->selectSkippedByThread($threadId);
    } catch (Throwable) {
        return false;
    }
    $opened = false;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $idem = trim((string) ($row['idem_key'] ?? ''));
        $tid = trim((string) ($row['thread_id'] ?? ''));
        $product = trim((string) ($row['product'] ?? ''));
        if ($idem === '' || $tid === '' || !flow_quote_outbox_manual_hold_reason((string) ($row['reason'] ?? ''))) {
            continue;
        }
        flow_quote_outbox_mark($idem, 'pending', 0, 0, '');
        flow_quote_outbox_mark_operator($idem);
        flow_quote_outbox_log($tid, $product, 'pending', '', 0);
        $opened = true;
    }

    return $opened;
}

/**
 * $reopen är false när drain medvetet håller en automatisk rad.
 * En orsak som börjar med «kräver manuell åtgärd» öppnar aldrig ärendet och skriver ingen anteckning, oavsett anropare.
 * Övriga skipped-anrop öppnar ärendet som förut.
 */
function flow_quote_outbox_finalize(string $tid, string $product, string $idem, string $status, string $reason, bool $reopen = true): void
{
    $attempts = flow_quote_outbox_attempts($idem);
    flow_quote_outbox_log($tid, $product, $status, $reason, $attempts);
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if ($pdo instanceof PDO && $idem !== '') {
            try {
                $clean = flow_quote_outbox_reason($reason);
                flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $status, $clean): void {
                    flow_quote_repo($pdo)->finalize($idem, $status, $clean, flow_quote_outbox_now());
                });
            } catch (Throwable) {
            }
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        if ($status === 'skipped' && $reopen && !flow_quote_outbox_manual_hold_reason($reason)) {
            flow_quote_outbox_reopen_on_fail($tid, $reason);
        }

        return;
    }
    if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
        return;
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    $all = flow_inbox_quote_queue_load();
    foreach ($all as $key => $row) {
        if ((string) $key === $tid) {
            unset($all[$key]);
        }
    }
    flow_inbox_quote_queue_save($all);
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    if ($status === 'skipped' && $reopen && !flow_quote_outbox_manual_hold_reason($reason)) {
        flow_quote_outbox_reopen_on_fail($tid, $reason);
    }
}

/**
 * Slutligt misslyckat utskick: öppna ärendet igen och skriv larmanteckning.
 */
function flow_quote_outbox_reopen_on_fail(string $tid, string $reason): void
{
    $tid = trim($tid);
    if ($tid === '') {
        return;
    }
    $why = function_exists('flow_quote_outbox_reason') ? flow_quote_outbox_reason($reason) : trim($reason);
    if (flow_quote_outbox_manual_hold_reason($why)) {
        return;
    }
    if ($why === '') {
        $why = 'okänd orsak';
    }
    $note = 'Offertutskick misslyckades: ' . $why . '. Ärendet öppnades igen.';
    try {
        if (function_exists('flow_inkorg_thread_write')) {
            flow_inkorg_thread_write($tid, static function (array $row) use ($note): array {
                if ((string) ($row['status'] ?? '') === 'closed') {
                    $row['status'] = 'open';
                    $row['status_source'] = 'quote_fail';
                    $row['quote_fail_reopened_at'] = date('c');
                    unset($row['hook_closed']);
                }
                $row['updated_at'] = date('c');

                return $row;
            });
        }
        if (function_exists('flow_auto_note')) {
            flow_auto_note($tid, $note);
        }
    } catch (Throwable) {
        // Larmet får inte krascha kön.
    }
}

/**
 * Sekunder till nästa försök. Vanligt fel: 30 s per försök, högst 15 min. Tidsgräns växer snabbare (120 s per försök, högst 30 min):
 * en rad som gång på gång inte hinner får inte ta cron-luckan från raderna bakom. Efter flow_quote_outbox_tidsgrans_cap försök blir raden held/tidsgrans_cap.
 */
function flow_quote_outbox_retry_delay(int $attempts, string $reason): int
{
    $n = max(1, $attempts);
    if (str_contains(strtolower($reason), 'tidsgrans')) {
        return min(1800, 120 * $n);
    }

    return min(900, 30 * $n);
}

/**
 * Backoff när en rad släpps efter död eller avbruten process. Raden hade en orsak före avbrottet:
 * var den tidsgrans gäller den långa backoffen även nu, annars tar en rad som inte hinner luckan igen efter 30 s.
 */
function flow_quote_outbox_release_delay(int $attempts, string $reason, string $priorReason): int
{
    return max(flow_quote_outbox_retry_delay($attempts, $reason), flow_quote_outbox_retry_delay($attempts, $priorReason));
}

function flow_quote_outbox_after_send(string $tid, string $product, string $idem, array $res, bool $failed, string $class = ''): void
{
    if (!empty($res['state_owned'])) {
        if (function_exists('flow_quote_outbox_inflight_clear')) {
            flow_quote_outbox_inflight_clear($idem);
        }
        $owned = flow_quote_outbox_idem_row($idem);
        if (is_array($owned) && (string) ($owned['status'] ?? '') === 'sending') {
            flow_quote_outbox_finalize($tid, $product, $idem, 'done', 'done');
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return;
    }
    if (flow_quote_outbox_transport_landed($idem)) {
        $landed = flow_quote_outbox_idem_row($idem);
        $landedStatus = is_array($landed) ? (string) ($landed['status'] ?? '') : '';
        if (!flow_quote_outbox_mail_done($landedStatus)) {
            flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'sent');
        }
        flow_quote_outbox_inflight_clear($idem);

        return;
    }
    if (!$failed && flow_quote_outbox_after_defer($tid, $product, $idem, $res)) {
        return;
    }
    $attempts = flow_quote_outbox_attempts($idem);
    if (!$failed && !empty($res['uncertain_hold'])) {
        if (flow_quote_outbox_transport_exhausted($tid, $product, $attempts)) {
            flow_quote_outbox_transport_giveup($idem, $tid, $product, $attempts);

            return;
        }
        $next = time() + flow_quote_outbox_send_lease();
        flow_quote_outbox_mark($idem, 'retry', $attempts, $next, 'uncertain');
        flow_quote_outbox_log($tid, $product, 'retry', 'uncertain', $attempts);

        return;
    }
    $why = $failed ? 'throw' : trim((string) ($res['why'] ?? $res['error'] ?? $res['action'] ?? ''));
    // Claim har redan räknat det här försöket. Lägg inte på ett till.
    // Ett manuellt håll är inte ett förbrukat försök och får inte bli ett slutligt hopp.
    $manualHold = !$failed
        && (string) ($res['action'] ?? '') === 'hold'
        && flow_quote_outbox_manual_now($idem) === 1;
    if ($failed) {
        $failWhy = trim((string) ($res['why'] ?? $res['error'] ?? 'throw'));
        $class = ($attempts >= 8 && !flow_quote_outbox_transport_reason($failWhy)) ? 'skip' : 'retry';
    } elseif ($manualHold) {
        $class = 'retry';
        if ($attempts > 0) {
            $attempts--;
        }
    } elseif ($class === '') {
        $class = flow_quote_drain_class($res, $attempts > 0 ? $attempts - 1 : 0);
    }
    if ($class === 'waiting') {
        $jobId = (int) ($res['send_queue_id'] ?? $res['id'] ?? 0);
        flow_quote_outbox_mark_guard_waiting($tid, $product, $idem, $jobId);

        return;
    }
    if ($class === 'sent') {
        $have = flow_quote_outbox_idem_row($idem);
        $haveStatus = is_array($have) ? (string) ($have['status'] ?? '') : '';
        if (function_exists('flow_quote_outbox_mail_done') && flow_quote_outbox_mail_done($haveStatus)) {
            if (function_exists('flow_quote_outbox_inflight_clear')) {
                flow_quote_outbox_inflight_clear($idem);
            }

            return;
        }
        flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'sent');
        if ($product !== '' && function_exists('flow_inkorg_relabel_offer_idem_remember')) {
            flow_inkorg_relabel_offer_idem_remember($tid, $product, true);
        }

        return;
    }
    if ($product !== '' && function_exists('flow_inkorg_relabel_offer_idem_clear')) {
        flow_inkorg_relabel_offer_idem_clear($tid, $product);
    }
    if ($class === 'skip') {
        $prior = flow_quote_outbox_idem_row($idem);
        $priorWhy = is_array($prior) ? (string) ($prior['reason'] ?? '') : '';
        if (flow_quote_outbox_transport_reason($why) || flow_quote_outbox_transport_reason($priorWhy)) {
            $class = 'retry';
        } else {
            flow_quote_outbox_finalize($tid, $product, $idem, 'skipped', $why !== '' ? $why : 'hoppad');

            return;
        }
    }
    $why = $why !== '' ? $why : 'retry';
    if (flow_quote_outbox_transport_reason($why) && flow_quote_outbox_transport_exhausted($tid, $product, $attempts, $why)) {
        flow_quote_outbox_transport_giveup($idem, $tid, $product, $attempts, $why);

        return;
    }
    $backoff = time() + flow_quote_outbox_retry_delay($attempts, $why);
    flow_quote_outbox_mark($idem, 'retry', $attempts, $backoff, $why);
    $logged = function_exists('flow_quote_drain_timing_reason') ? flow_quote_drain_timing_reason($why) : $why;
    flow_quote_outbox_log($tid, $product, 'retry', $logged, $attempts);
    if (function_exists('flow_quote_outbox_maybe_alert')) {
        flow_quote_outbox_maybe_alert($idem);
    }
}

/** @return array<string, mixed> */
function flow_quote_queue_legacy_json_map(): array
{
    $dirs = [flow_data_dir()];
    if (function_exists('flow_public_data_dir')) {
        $public = flow_public_data_dir();
        if ($public !== '' && $public !== flow_data_dir()) {
            $dirs[] = $public;
        }
    }
    $merged = [];
    foreach ($dirs as $dir) {
        $path = $dir . '/quote-queue.json';
        if (!is_file($path)) {
            continue;
        }
        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            continue;
        }
        foreach ($decoded as $key => $row) {
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $row;
            }
        }
    }

    return $merged;
}

/** @return array<string, mixed> */
function flow_quote_queue_legacy_cutover_map(): array
{
    if (!function_exists('flow_data_pdo')) {
        return [];
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $payload = flow_quote_repo($pdo)->selectLegacyQueuePayload();
    } catch (Throwable) {
        return [];
    }
    if (!is_string($payload) || $payload === '') {
        return [];
    }
    $decoded = json_decode($payload, true);

    return is_array($decoded) ? $decoded : [];
}

/** @return array{pending:int,retry:int,sending:int,waiting:int,sent:int,skipped:int} */
function flow_quote_outbox_counts(): array
{
    $counts = ['pending' => 0, 'retry' => 0, 'sending' => 0, 'waiting' => 0, 'sent' => 0, 'skipped' => 0];
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return $counts;
        }
        try {
            $rows = flow_quote_repo($pdo)->selectStatusCounts();
        } catch (Throwable) {
            return $counts;
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) ($row['n'] ?? 0);
            }
        }

        return $counts;
    }
    $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
    foreach ($map as $row) {
        if (!is_array($row)) {
            continue;
        }
        $status = (string) ($row['status'] ?? 'pending');
        if ($status === '') {
            $status = 'pending';
        }
        if (array_key_exists($status, $counts)) {
            $counts[$status]++;
        }
    }

    return $counts;
}

function flow_quote_outbox_manual_fetch(PDO $pdo, string $idem): int
{
    $val = flow_quote_repo($pdo)->selectManualSend($idem);

    return (int) $val === 1 ? 1 : 0;
}

/** manual_send som raden har nu. 1 eller 0. Saknas kolumnen blir det inte en tyst nolla. */
function flow_quote_outbox_manual_now(string $idem): int
{
    $idem = trim($idem);
    if ($idem === '') {
        return 0;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        foreach ($map as $tid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem === $idem) {
                return (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0;
            }
        }

        return 0;
    }
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO) {
        return 0;
    }
    try {
        return flow_quote_outbox_manual_fetch($pdo, $idem);
    } catch (Throwable $e) {
        if (!flow_quote_outbox_manual_column_missing($e)) {
            return 0;
        }
        // Saknas kolumnen ska det inte bli en tyst nolla. Lägg till den och läs igen.
        if (function_exists('flow_ensure_quote_outbox')) {
            flow_quote_outbox_ensure_forget($pdo);
            flow_ensure_quote_outbox($pdo, flow_quote_outbox_driver($pdo));
        }

        return flow_quote_outbox_manual_fetch($pdo, $idem);
    }
}

/** 1 när operatörens confirm=1 eller omköning av ett manuellt håll äger raden. */
function flow_quote_outbox_operator_now(string $idem): int
{
    $idem = trim($idem);
    if ($idem === '') {
        return 0;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        foreach ($map as $tid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem === $idem) {
                return (int) ($row['operator_send'] ?? 0) === 1 ? 1 : 0;
            }
        }

        return 0;
    }
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO) {
        return 0;
    }
    try {
        return (int) flow_quote_repo($pdo)->selectOperatorSend($idem) === 1 ? 1 : 0;
    } catch (Throwable $e) {
        if (!flow_quote_outbox_manual_column_missing($e)) {
            return 0;
        }
        if (function_exists('flow_ensure_quote_outbox')) {
            flow_quote_outbox_ensure_forget($pdo);
            flow_ensure_quote_outbox($pdo, flow_quote_outbox_driver($pdo));
        }
        try {
            return (int) flow_quote_repo($pdo)->selectOperatorSend($idem) === 1 ? 1 : 0;
        } catch (Throwable) {
            return 0;
        }
    }
}

/** En rad för idempotensnyckeln. Ingen annan produkt i samma tråd. */
function flow_quote_outbox_idem_row(string $idem): ?array
{
    $idem = trim($idem);
    if ($idem === '') {
        return null;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $tid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem === $idem) {
                return flow_quote_outbox_row_from($row);
            }
        }

        return null;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        $row = flow_quote_repo($pdo)->selectIdemRow($idem);
    } catch (Throwable) {
        return null;
    }

    return is_array($row) ? flow_quote_outbox_row_from($row) : null;
}

/**
 * Samma rad som flow_quote_outbox_state. Produktens nyckel först, annars trådens rad.
 *
 * @return array{status:string,attempts:int,next_attempt_at:int,reason:string,product:string}
 */
function flow_quote_outbox_lookup(string $tid, string $product = ''): array
{
    $tid = trim($tid);
    $product = trim($product);
    if ($tid === '') {
        return flow_quote_outbox_blank_row();
    }
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return flow_quote_outbox_blank_row();
        }
        try {
            if ($product !== '') {
                $exact = flow_quote_outbox_idem_row(flow_quote_outbox_idem($tid, $product));
                if (is_array($exact)) {
                    return $exact;
                }
            }
            $row = flow_quote_repo($pdo)->selectThreadRow($tid);
        } catch (Throwable) {
            return flow_quote_outbox_blank_row();
        }

        return is_array($row) ? flow_quote_outbox_row_from($row) : flow_quote_outbox_blank_row();
    }
    $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
    $row = $map[$tid] ?? null;
    if (!is_array($row)) {
        return flow_quote_outbox_blank_row();
    }
    if ($product !== '' && (string) ($row['product'] ?? '') !== '' && (string) ($row['product'] ?? '') !== $product) {
        return flow_quote_outbox_blank_row();
    }

    return flow_quote_outbox_row_from($row);
}

/** Bolag som gällde när raden köades. Tomt på äldre rader och när tråden saknas. */
function flow_quote_outbox_company_snapshot(string $tid): string
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@') || !function_exists('flow_auto_thread_by_id') || !function_exists('flow_inkorg_thread_company')) {
        return '';
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread)) {
        return '';
    }
    $company = (string) flow_inkorg_thread_company($thread);
    if (function_exists('flow_normalize_company')) {
        $company = (string) (flow_normalize_company($company) ?? '');
    }

    return $company === 'branch' || $company === 'hq' ? $company : '';
}

/** Sparat bolag på offertkön. Tom sträng betyder att raden köades innan kolumnen fanns. */
function flow_quote_outbox_stored_company(string $tid, string $product): string
{
    $tid = trim($tid);
    $product = trim($product);
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return '';
    }
    $idem = flow_quote_outbox_idem($tid, $product);
    $raw = '';
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $key, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem === $idem) {
                $raw = (string) ($row['company'] ?? '');
                break;
            }
        }
    } else {
        $pdo = flow_quote_outbox_pdo();
        if ($pdo instanceof PDO) {
            try {
                $raw = flow_quote_repo($pdo)->selectCompany($idem);
            } catch (Throwable) {
                $raw = '';
            }
        }
    }
    if (function_exists('flow_normalize_company')) {
        return (string) (flow_normalize_company($raw) ?? '');
    }
    $raw = strtolower(trim($raw));

    return $raw === 'branch' || $raw === 'hq' ? $raw : '';
}

/**
 * Lägger en väntande rad för tråd och produkt. Andra väntande rader rörs inte.
 * replace_pending får inte användas: kartan har en rad per tråd och skulle ta bort en annan produkt.
 * $manualSend sätts bara av offer_send_one, aldrig från hookens indata. En vanlig köning nollar inte en etta.
 */
function flow_quote_outbox_enqueue_one(string $tid, string $product, bool $manualSend = false): string
{
    $tid = trim($tid);
    $product = trim($product);
    if (function_exists('mb_substr')) {
        $tid = mb_substr($tid, 0, 191);
        $product = mb_substr($product, 0, 32);
    } else {
        $tid = substr($tid, 0, 191);
        $product = substr($product, 0, 32);
    }
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return '';
    }
    $idem = flow_quote_outbox_idem($tid, $product);
    // Automatiska offerter köas i offertloggen. Alltid icke-tom nyckel: anroparna skickar annars direkt, förbi kön.
    // Bokföringen efter ett utskick (flow_quote_deliver_ensure) köar inget nytt och går vidare till raden nedan.
    if (!$manualSend && flow_offert_logg_pa() && empty($GLOBALS['_FLOW_OFFERT_LOGG_RAD']) && empty($GLOBALS['_FLOW_OFFERT_LOGG_BOKFOR'])) {
        flow_offert_logg_koa_arende($tid, $product);

        return $idem;
    }
    $manual = $manualSend ? 1 : 0;
    $company = flow_quote_outbox_company_snapshot($tid);
    if (flow_quote_queue_backend() !== 'sql') {
        if (!function_exists('flow_inbox_quote_queue_update')) {
            return '';
        }
        $kept = '';
        $wrote = false;
        flow_inbox_quote_queue_update(static function (array $all) use ($tid, $product, $idem, $manual, $company, &$kept, &$wrote): ?array {
            $row = $all[$tid] ?? null;
            $prev = 0;
            if (is_array($row)) {
                $status = (string) ($row['status'] ?? '');
                if ($status === '') {
                    $status = 'pending';
                }
                $nextAt = (int) ($row['next_attempt_at'] ?? 0);
                // Bara manuell kö tar ett utgånget sending. Färskt lease och sent står kvar.
                $staleSend = $status === 'sending' && $manual === 1 && $nextAt <= time();
                if ($status === 'sent' || $status === 'waiting' || ($status === 'sending' && !$staleSend) || flow_quote_outbox_manual_keep($row)) {
                    $kept = flow_quote_outbox_idem($tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));

                    return null;
                }
                if (!$staleSend) {
                    $prev = (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0;
                }
            }
            $all[$tid] = [
                'at' => time(),
                'product' => $product,
                'idem' => $idem,
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => 0,
                'manual_send' => $manual === 1 ? 1 : $prev,
                'company' => $company,
            ];
            $wrote = true;

            return $all;
        });
        if ($wrote && $manual === 1) {
            flow_quote_outbox_log($tid, $product, 'pending', 'offer_send_one', 0);
        }

        return $kept !== '' ? $kept : $idem;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return '';
    }
    $now = flow_quote_outbox_now();
    $at = time();
    try {
        flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $tid, $product, $at, $now, $manual, $company): void {
            $repo = flow_quote_repo($pdo);
            $repo->enqueue($idem, $tid, $product, $at, $now, $manual, $company);
            if ($manual !== 1) {
                return;
            }
            // Väntande, hoppad och utgånget sending nollar försök. Färskt lease och sent står kvar.
            $repo->resetManualLease($idem, $now, time(), $company);
            $got = $repo->selectStatusManual($idem);
            if (!is_array($got)) {
                return;
            }
            $status = (string) ($got['status'] ?? '');
            if ((int) ($got['manual_send'] ?? 0) === 1 && ($status === 'pending' || $status === 'retry')) {
                flow_quote_outbox_log($tid, $product, $status, 'offer_send_one', 0);
            }
        });
    } catch (Throwable) {
        return '';
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

    return $idem;
}

/** Klassad produkt på tråden. Tom när tråden saknas eller inte är klassad. */
function flow_quote_outbox_classified_offer(string $tid): string
{
    if ($tid === '' || !function_exists('flow_auto_thread_by_id') || !function_exists('flow_auto_thread_classified_offer')) {
        return '';
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread) || !empty($thread['deleted'])) {
        return '';
    }

    return flow_auto_thread_classified_offer($thread);
}

/** Intern flagga. Sätts bara runt utboxens utskick, aldrig från hookens indata. */
function flow_quote_outbox_ctx_begin(): void
{
    $depth = (int) ($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_DEPTH'] ?? 0);
    if ($depth === 0) {
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_HAD'] = array_key_exists('_FLOW_QUOTE_OUTBOX_CTX', $GLOBALS);
        if (!empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_HAD'])) {
            $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_PREV'] = $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'];
        }
    }
    $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_DEPTH'] = $depth + 1;
    $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'] = true;
}

function flow_quote_outbox_ctx_end(): void
{
    $depth = (int) ($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_DEPTH'] ?? 0);
    if ($depth <= 0) {
        return;
    }
    if ($depth > 1) {
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_DEPTH'] = $depth - 1;

        return;
    }
    unset($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_DEPTH']);
    if (!empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_HAD'])) {
        $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'] = $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_PREV'] ?? true;
    } else {
        unset($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX']);
    }
    unset($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_HAD'], $GLOBALS['_FLOW_QUOTE_OUTBOX_CTX_PREV']);
}

/** Efter svaret, om php-fpm kan släppa klienten. Raden ligger kvar tills den är skickad. */
function flow_offer_send_one_finish_later(): void
{
    if (!flow_background_enabled()) {
        return;
    }
    if (!empty($GLOBALS['_FLOW_OFFER_SEND_ONE_LATER'])) {
        return;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    if ($sapi === 'cli' || $sapi === 'phpdbg' || !function_exists('fastcgi_finish_request')) {
        return;
    }
    $GLOBALS['_FLOW_OFFER_SEND_ONE_LATER'] = true;
    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        if (!function_exists('flow_inbox_queue_quote_drain')) {
            return;
        }
        $hadTick = array_key_exists('_FLOW_TICK', $GLOBALS);
        $prevTick = $GLOBALS['_FLOW_TICK'] ?? null;
        $GLOBALS['_FLOW_TICK'] = true;
        flow_quote_outbox_inflight_arm();
        try {
            flow_inbox_queue_quote_drain(1);
        } catch (Throwable) {
        } finally {
            flow_quote_outbox_inflight_abort();
            if ($hadTick) {
                $GLOBALS['_FLOW_TICK'] = $prevTick;
            } else {
                unset($GLOBALS['_FLOW_TICK']);
            }
        }
    });
}

/**
 * Omläsning efter köning. queued kräver manual_send=1 och pending eller retry.
 *
 * @return array{status:string,manual_send:int,ready:bool,attempts:int,next_attempt_at:int,reason:string}
 */
function flow_quote_outbox_manual_ready(string $idem): array
{
    $exact = flow_quote_outbox_idem_row($idem);
    $state = is_array($exact) ? (string) ($exact['status'] ?? 'absent') : 'absent';
    $manual = flow_quote_outbox_manual_now($idem);

    return [
        'status' => $state,
        'manual_send' => $manual,
        'ready' => $manual === 1 && ($state === 'pending' || $state === 'retry'),
        'attempts' => (int) ($exact['attempts'] ?? 0),
        'next_attempt_at' => (int) ($exact['next_attempt_at'] ?? 0),
        'reason' => (string) ($exact['reason'] ?? ''),
    ];
}

/**
 * Claim hoppas. Raden är pending och får tömmas nu.
 * Svarar queued bara när omläsningen visar manual_send=1 och pending eller retry.
 *
 * @param array<string, mixed> $view
 * @return array<string, mixed>
 */
function flow_offer_send_one_queued(array $view, string $idem): array
{
    $ready = flow_quote_outbox_manual_ready($idem);
    $state = $ready['status'];
    if ($state === 'sent') {
        $view['ok'] = false;
        $view['error'] = 'already_out';
        $view['sent'] = 0;
        $view['would_send'] = false;
        $view['outbox'] = 'sent';
        $view['already_out'] = true;
        $view['queued'] = 0;

        return $view;
    }
    if (!$ready['ready']) {
        $view['ok'] = false;
        $view['error'] = in_array($state, ['sending', 'skipped'], true) ? $state : 'not_queued';
        $view['sent'] = 0;
        $view['queued'] = 0;
        $view['would_send'] = false;
        $view['outbox'] = $state;
        $view['already_out'] = false;
        $view['read_only'] = true;

        return $view;
    }
    if ($state !== 'pending' || $ready['next_attempt_at'] > time()) {
        flow_quote_outbox_mark($idem, 'pending', $ready['attempts'], 0, $ready['reason']);
        $state = 'pending';
    }
    flow_offer_send_one_finish_later();
    $view['ok'] = true;
    $view['read_only'] = false;
    $view['sent'] = 0;
    $view['queued'] = 1;
    $view['would_send'] = false;
    $view['outbox'] = $state;
    $view['already_out'] = false;
    $view['reason'] = flow_quote_outbox_reason('queued');

    return $view;
}

function flow_quote_outbox_guard_job(string $idem): int
{
    $row = flow_quote_outbox_idem_row($idem);

    return is_array($row) ? (int) ($row['guard_job'] ?? 0) : 0;
}

/**
 * Lägger raden i väntan tills send_guard faktiskt skickat jobbet.
 * En rad som redan är sent eller skipped rörs inte. Saknas raden skapas den.
 */
function flow_quote_outbox_mark_guard_waiting(string $tid, string $product, string $idem, int $jobId): void
{
    $tid = trim($tid);
    $product = trim($product);
    $idem = trim($idem);
    if (function_exists('mb_substr')) {
        $tid = mb_substr($tid, 0, 191);
        $product = mb_substr($product, 0, 32);
    }
    if ($idem === '' && $tid !== '' && $product !== '') {
        $idem = flow_quote_outbox_idem($tid, $product);
    }
    if ($tid === '' || $idem === '' || str_contains($tid, '@')) {
        return;
    }
    $reason = 'send_guard_queued';
    if (flow_quote_queue_backend() !== 'sql') {
        if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
            return;
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $all = flow_inbox_quote_queue_load();
        $key = $tid;
        if (!isset($all[$key]) || !is_array($all[$key])) {
            $key = '';
            foreach ($all as $candidate => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowIdem = flow_quote_outbox_idem((string) $candidate, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
                if ($rowIdem === $idem) {
                    $key = (string) $candidate;
                    break;
                }
            }
        }
        if ($key !== '' && is_array($all[$key] ?? null)) {
            $row = $all[$key];
            $status = (string) ($row['status'] ?? 'pending');
            if ($status === 'sent' || $status === 'skipped') {
                return;
            }
            $keptJob = (int) ($row['guard_job'] ?? 0);
            $row['status'] = 'waiting';
            $row['reason'] = $reason;
            $row['next_attempt_at'] = 0;
            $row['guard_job'] = $jobId > 0 ? $jobId : $keptJob;
            $row['idem'] = $idem;
            if ($product !== '' && trim((string) ($row['product'] ?? '')) === '') {
                $row['product'] = $product;
            }
            $all[$key] = $row;
            flow_inbox_quote_queue_save($all);
            unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
            if ($status !== 'waiting') {
                flow_quote_outbox_log($tid, (string) ($row['product'] ?? $product), 'waiting', $reason, (int) ($row['attempts'] ?? 0));
            }

            return;
        }
        $fresh = [
            'at' => time(),
            'product' => $product,
            'idem' => $idem,
            'status' => 'waiting',
            'attempts' => 0,
            'next_attempt_at' => 0,
            'reason' => $reason,
            'guard_job' => max(0, $jobId),
            'manual_send' => 0,
        ];
        $all[$tid] = $fresh;
        flow_inbox_quote_queue_save($all);
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        flow_quote_outbox_log($tid, $product, 'waiting', $reason, 0);

        return;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($tid, $product, $idem, $jobId, $reason): void {
            $repo = flow_quote_repo($pdo);
            $got = $repo->selectGuardLook($idem);
            if (is_array($got)) {
                $status = (string) ($got['status'] ?? '');
                if ($status === 'sent' || $status === 'skipped') {
                    return;
                }
                $repo->updateGuardWaiting($idem, $reason, $jobId, $product, flow_quote_outbox_now());
                if ($status !== 'waiting') {
                    $loggedProduct = trim((string) ($got['product'] ?? ''));
                    if ($loggedProduct === '') {
                        $loggedProduct = $product;
                    }
                    flow_quote_outbox_log($tid, $loggedProduct, 'waiting', $reason, (int) ($got['attempts'] ?? 0));
                }

                return;
            }
            $repo->insertGuardWaiting($idem, $tid, $product, $reason, time(), flow_quote_outbox_now(), max(0, $jobId));
            flow_quote_outbox_log($tid, $product, 'waiting', $reason, 0);
        });
    } catch (Throwable) {
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
}

/**
 * Bevis att en väntande offert redan gått ut, utan att skicka något.
 * sent = send_queue eller sent-logg visar skickat. open = jobb väntar fortfarande.
 * failed = bara misslyckat jobb. missing = inget jobb och ingen sent-logg.
 */
function flow_quote_outbox_waiting_evidence(string $tid, int $guardJob = 0): string
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return 'missing';
    }
    $sawOpen = false;
    $sawFailed = false;
    $pdo = function_exists('flow_send_guard_pdo') ? flow_send_guard_pdo() : null;
    if ($pdo instanceof PDO) {
        if (function_exists('flow_send_guard_ensure')) {
            try {
                flow_send_guard_ensure($pdo);
            } catch (Throwable) {
            }
        }
        if (!function_exists('flow_send_queue_status_by_id')) {
            require_once __DIR__ . '/send_queue_lookup.php';
        }
        if ($guardJob > 0) {
            $status = flow_send_queue_status_by_id($pdo, $guardJob);
            if ($status === 'sent') {
                return 'sent';
            }
            if (in_array($status, ['waiting', 'sending', 'planned'], true)) {
                $sawOpen = true;
            } elseif ($status === 'failed') {
                $sawFailed = true;
            }
        }
        $rows = flow_send_queue_job_rows($pdo);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $jobTid = '';
            if (function_exists('flow_inkorg_thread_send_log_job_thread')) {
                $jobTid = flow_inkorg_thread_send_log_job_thread((string) ($row['job'] ?? ''));
            }
            if ($jobTid !== $tid) {
                continue;
            }
            $status = strtolower(trim((string) ($row['status'] ?? '')));
            if ($status === 'sent') {
                return 'sent';
            }
            if (in_array($status, ['waiting', 'sending', 'planned'], true)) {
                $sawOpen = true;
            } elseif ($status === 'failed') {
                $sawFailed = true;
            }
        }
    }
    if (function_exists('flow_inkorg_thread_send_log_guard')) {
        foreach (flow_inkorg_thread_send_log_guard($tid) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (strtolower((string) ($row['status'] ?? '')) === 'sent') {
                return 'sent';
            }
        }
    }
    if (function_exists('flow_inkorg_thread_send_log_sent')) {
        foreach (flow_inkorg_thread_send_log_sent($tid) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $kind = strtolower((string) ($row['template'] ?? $row['kind'] ?? ''));
            $status = strtolower((string) ($row['status'] ?? $row['outcome'] ?? ''));
            if ($status === 'sent' && ($kind === 'offert' || $kind === '')) {
                return 'sent';
            }
        }
    }
    if ($sawOpen) {
        return 'open';
    }
    if ($sawFailed) {
        return 'failed';
    }

    return 'missing';
}

/**
 * Väntande utbox: redan skickat jobb eller sent-logg blir sent utan nytt mejl.
 * Saknat eller misslyckat jobb blir retry. Öppet jobb lämnas.
 *
 * @return int antal ändrade rader
 */
function flow_quote_outbox_reconcile_waiting(int $limit = 20): int
{
    $limit = max(1, min(50, $limit));
    $rows = [];
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }
        try {
            $fetched = flow_quote_repo($pdo)->selectWaiting($limit);
        } catch (Throwable) {
            return 0;
        }
        foreach ($fetched as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
    } else {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $tid => $row) {
            if (!is_array($row) || count($rows) >= $limit) {
                break;
            }
            if ((string) ($row['status'] ?? '') !== 'waiting') {
                continue;
            }
            $rows[] = [
                'idem_key' => flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? '')),
                'thread_id' => (string) $tid,
                'product' => (string) ($row['product'] ?? ''),
                'guard_job' => (int) ($row['guard_job'] ?? 0),
            ];
        }
    }
    $n = 0;
    foreach ($rows as $row) {
        $tid = trim((string) ($row['thread_id'] ?? ''));
        $product = (string) ($row['product'] ?? '');
        $idem = trim((string) ($row['idem_key'] ?? ''));
        if ($tid === '' || $idem === '' || str_contains($tid, '@')) {
            continue;
        }
        $evidence = flow_quote_outbox_waiting_evidence($tid, (int) ($row['guard_job'] ?? 0));
        if ($evidence === 'sent') {
            flow_quote_outbox_guard_mark_sent($tid, $product, $idem, 'send_guard_sent');
            $n++;
            continue;
        }
        if ($evidence === 'open') {
            continue;
        }
        flow_quote_outbox_guard_drop_row($tid, $product, $idem);
        $n++;
    }

    return $n;
}

function flow_quote_outbox_guard_mark_sent(string $tid, string $product, string $idem, string $reason = 'sent'): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    $row = flow_quote_outbox_idem_row($idem);
    $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
    if (flow_quote_outbox_mail_done($status)) {
        return;
    }
    if (flow_quote_queue_backend() === 'sql') {
        flow_quote_outbox_finalize($tid, $product, $idem, 'sent', $reason);

        return;
    }
    $attempts = flow_quote_outbox_attempts($idem);
    flow_quote_outbox_mark($idem, 'sent', $attempts, 0, $reason);
    flow_quote_outbox_log($tid, $product, 'sent', $reason, $attempts);
}

/** @return array{status:string,attempts:int,deferred:int,deferred_at:int} */
function flow_quote_outbox_defer_state(string $idem): array
{
    $blank = ['status' => 'absent', 'attempts' => 0, 'deferred' => 0, 'deferred_at' => 0];
    $idem = trim($idem);
    if ($idem === '') {
        return $blank;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $tid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem !== $idem) {
                continue;
            }

            return [
                'status' => (string) ($row['status'] ?? 'pending'),
                'attempts' => (int) ($row['attempts'] ?? 0),
                'deferred' => (int) ($row['deferred'] ?? 0),
                'deferred_at' => (int) ($row['deferred_at'] ?? 0),
            ];
        }

        return $blank;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return $blank;
    }
    try {
        $row = flow_quote_repo($pdo)->selectDefer($idem);
    } catch (Throwable) {
        return $blank;
    }
    if (!is_array($row)) {
        return $blank;
    }

    return [
        'status' => (string) ($row['status'] ?? 'absent'),
        'attempts' => (int) ($row['attempts'] ?? 0),
        'deferred' => (int) ($row['deferred'] ?? 0),
        'deferred_at' => (int) ($row['deferred_at'] ?? 0),
    ];
}

/** @param array{status:string,attempts:int,deferred:int,deferred_at:int} $state */
function flow_quote_outbox_defer_store(string $idem, string $tid, string $product, array $state, string $status, string $reason, int $nextAt): void
{
    $attempts = (int) $state['attempts'];
    $deferred = (int) $state['deferred'];
    $since = (int) $state['deferred_at'];
    if (flow_quote_queue_backend() !== 'sql') {
        if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
            return;
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $all = flow_inbox_quote_queue_load();
        $found = false;
        foreach ($all as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $key, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem !== $idem) {
                continue;
            }
            $row['status'] = $status;
            $row['attempts'] = $attempts;
            $row['next_attempt_at'] = $nextAt;
            $row['reason'] = flow_quote_outbox_reason($reason);
            $row['deferred'] = $deferred;
            $row['deferred_at'] = $since;
            $row['idem'] = $rowIdem;
            $all[$key] = $row;
            $found = true;
            break;
        }
        if ($found) {
            flow_inbox_quote_queue_save($all);
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        flow_quote_outbox_log($tid, $product, $status, $reason, $attempts);
        if (function_exists('flow_quote_outbox_inflight_clear')) {
            flow_quote_outbox_inflight_clear($idem);
        }

        return;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO || $idem === '') {
        return;
    }
    $clean = flow_quote_outbox_reason($reason);
    try {
        flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $status, $attempts, $nextAt, $clean, $deferred, $since): void {
            flow_quote_repo($pdo)->updateDefer($idem, $status, $attempts, $nextAt, $clean, $deferred, $since, flow_quote_outbox_now());
        });
    } catch (Throwable) {
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
    flow_quote_outbox_log($tid, $product, $status, $reason, $attempts);
    if (function_exists('flow_quote_outbox_inflight_clear')) {
        flow_quote_outbox_inflight_clear($idem);
    }
}

/** Claim räknade ett försök. Paus tar tillbaka det och lämnar raden köad. */
function flow_quote_outbox_defer_apply(string $idem, string $tid, string $product, string $pause): string
{
    $idem = trim($idem);
    $pause = $pause === 'budget' ? 'budget' : 'drain';
    if ($idem === '') {
        return 'retry';
    }
    $state = flow_quote_outbox_defer_state($idem);
    if ((string) $state['status'] === 'absent') {
        return 'retry';
    }
    if ((string) $state['status'] === 'sending' && (int) $state['attempts'] > 0) {
        $state['attempts'] = (int) $state['attempts'] - 1;
    }
    $state['deferred'] = (int) $state['deferred'] + 1;
    if ((int) $state['deferred_at'] < 1) {
        $state['deferred_at'] = time();
    }
    flow_quote_outbox_defer_store($idem, $tid, $product, $state, 'retry', $pause, time());
    flow_quote_outbox_maybe_alert($idem);

    return 'retry';
}

/** Tidsbudgeten tar inte slut som held. Raden ligger kvar med paus och backoff. */
function flow_quote_outbox_defer_giveup(string $idem, string $tid, string $product): void
{
    flow_quote_outbox_defer_apply($idem, $tid, $product, 'budget');
}

/** Kundens regler för offertkön ur krok `quote_outbox_rules` (array). Saknas kroken: []. */
function flow_quote_outbox_rules(): array
{
    if (!function_exists('flow_ext_has') || !flow_ext_has('quote_outbox_rules')) {
        return [];
    }
    $rules = flow_ext('quote_outbox_rules');

    return is_array($rules) ? $rules : [];
}

/**
 * Antal rader som hålls efter upprepade transportavbrott. Kärnans standard är 0: transportfel stannar i retry.
 * Kunden styr det med krok `quote_outbox_rules` (hold_repeated_aborts, callable(): int).
 */
function flow_quote_outbox_hold_repeated_aborts(): int
{
    $fn = flow_quote_outbox_rules()['hold_repeated_aborts'] ?? null;
    if (!is_callable($fn)) {
        return 0;
    }
    try {
        return (int) $fn();
    } catch (Throwable) {
        return 0;
    }
}

/** @param array<string, mixed> $res */
function flow_quote_outbox_after_defer(string $tid, string $product, string $idem, array $res): bool
{
    if (!empty($res['budget_hold'])) {
        flow_quote_outbox_defer_apply($idem, $tid, $product, 'budget');

        return true;
    }
    if ((string) ($res['action'] ?? '') !== 'defer' && empty($res['deferred'])) {
        return false;
    }
    $pause = (string) ($res['status'] ?? '');
    if ($pause !== 'drain' && $pause !== 'budget') {
        $why = (string) ($res['why'] ?? $res['error'] ?? '');
        $pause = function_exists('flow_auto_quote_pause_token') ? flow_auto_quote_pause_token($why) : '';
        if ($pause === '' && str_contains($why, 'budget')) {
            $pause = 'budget';
        }
        if ($pause === '') {
            $pause = 'drain';
        }
    }
    flow_quote_outbox_defer_apply($idem, $tid, $product, $pause);

    return true;
}

/** Rader som redan väntat. En gång per rad. */
function flow_quote_outbox_alert_stuck(int $limit = 20): int
{
    $limit = max(1, min(50, $limit));
    $cut = time() - flow_quote_outbox_defer_window();
    $min = flow_quote_outbox_defer_limit();
    $keys = [];
    if (flow_quote_queue_backend() === 'sql') {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }
        try {
            $keys = flow_quote_repo($pdo)->selectAlertStuckKeys($limit, $min, $cut);
        } catch (Throwable) {
            return 0;
        }
    }
    $n = 0;
    foreach ($keys as $idem) {
        if ($idem !== '' && flow_quote_outbox_maybe_alert($idem)) {
            $n++;
        }
    }

    return $n;
}

/** @return array{on:bool,reason:string} */
function flow_quote_outbox_force_now(string $idem): array
{
    $blank = ['on' => false, 'reason' => ''];
    $idem = trim($idem);
    if ($idem === '') {
        return $blank;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        return $blank;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return $blank;
    }
    try {
        $row = flow_quote_repo($pdo)->selectForce($idem);
    } catch (Throwable) {
        return $blank;
    }
    if (!is_array($row)) {
        return $blank;
    }
    $status = (string) ($row['status'] ?? '');
    if (!in_array($status, ['pending', 'retry', 'queued'], true)) {
        return $blank;
    }
    $reason = trim((string) ($row['override_reason'] ?? ''));

    return ['on' => (int) ($row['force_already_out'] ?? 0) === 1 && $reason !== '', 'reason' => $reason];
}

function flow_quote_outbox_set_force(string $idem, bool $on, string $reason): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    $reason = $on ? trim($reason) : '';
    if ($on && $reason === '') {
        $on = false;
    }
    $flag = $on ? 1 : 0;
    $reason = function_exists('mb_substr') ? mb_substr($reason, 0, 500) : substr($reason, 0, 500);
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        flow_quote_repo($pdo)->updateForce($idem, $flag, $reason);
    } catch (Throwable) {
    }
}

/** @param array<string, mixed> $sendIn @param array{on?:bool,reason?:string} $force @return array<string, mixed> */
function flow_quote_outbox_apply_force(array $sendIn, array $force): array
{
    $reason = trim((string) ($force['reason'] ?? ''));
    if (empty($force['on']) || $reason === '') {
        return $sendIn;
    }
    $sendIn['force_already_out'] = 1;
    $sendIn['override_reason'] = $reason;

    return $sendIn;
}

/** Radens senaste köhändelse (tråd och produkt) visar att inget mejl kan ha lämnat oss. Ingen läsbar händelse räknas som nej. */
function flow_quote_outbox_last_event_presend(string $tid, string $product): bool
{
    $last = null;
    foreach (flow_quote_outbox_events($tid) as $event) {
        if ((string) ($event['product'] ?? '') === $product) {
            $last = (string) ($event['reason'] ?? '');
        }
    }

    return $last !== null && flow_quote_outbox_event_presend($last);
}

/**
 * Offertko släpper själv tillbaka hållna rader (held/tidsgrans_cap och held/transport_cap utan landningsbevis), så kunden
 * får sin offert utan att någon måste godkänna. Två vägar, avgjorda av köhändelserna för tråden och produkten:
 * - Bevisat före utskicket (bara tidsgrans med tidsmärken, flow_quote_outbox_event_presend): raden blir pending igen.
 * - Allt annat (dead, aborted, uncertain, graph 0, inga händelser …): ett mejl kan ha lämnat oss. Raden blir retry/uncertain,
 *   och kön gör då Skickat-kontrollen före utskicket (flow_quote_drain_uncertain_before_send): träff avslutar raden som
 *   skickad, oläst Skickat håller den, och bara ett läst nej går vidare.
 * En rad med sent_uncertain i historiken rörs aldrig. Har offerten redan gått ut avslutas raden som sent. Högst
 * flow_quote_outbox_requeue_max gånger per rad och $limit rader per körning. Utskicket går sedan samma väg som alla
 * rader: sjudagarsfönstret, Skickat-kontrollen, send_once och spärren (src/send_guard*).
 */
function flow_quote_outbox_requeue_held(int $limit = 2): int
{
    if (flow_quote_queue_backend() !== 'sql') {
        return 0;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return 0;
    }
    try {
        $repo = flow_quote_repo($pdo);
        // shortcut: bara rader köade senaste 14 dygnen, äldre leads väcks inte av sig själva. Ta bort gränsen om äldre ska med.
        $rows = $repo->selectHeldForRequeue(time() - 14 * 86400, 50);
        if ($rows === []) {
            return 0;
        }
        $events = [];
        $all = $repo->selectEventsForThreads(array_values(array_unique(array_map(static fn (array $r): string => (string) $r['thread_id'], $rows))));
        if (count($all) >= 2000) {
            return 0; // historiken är avklippt (de nyaste händelserna saknas): ingen återköning på ofullständigt underlag
        }
        foreach ($all as $e) {
            $events[(string) $e['thread_id'] . '|' . (string) $e['product']][] = (string) $e['reason'];
        }
    } catch (Throwable) {
        return 0;
    }
    $n = 0;
    foreach ($rows as $row) {
        if ($n >= $limit) {
            break;
        }
        $idem = trim((string) ($row['idem_key'] ?? ''));
        $tid = trim((string) ($row['thread_id'] ?? ''));
        $product = trim((string) ($row['product'] ?? ''));
        $seen = $events[$tid . '|' . $product] ?? [];
        if ($idem === '' || $tid === '' || in_array('sent_uncertain', $seen, true)
            || count(array_keys($seen, 'requeue', true)) >= flow_quote_outbox_requeue_max()) {
            continue;
        }
        // Beviset är minst ett tidsgrans-försök med tidsmärken och ingen händelse med möjlig leverans. Annars Skickat-kontroll först.
        // Radens egen orsak avgör också: en rad hållen på transporttaket är aldrig bevisad, även om takhändelsen saknas i loggen.
        $proven = (string) ($row['reason'] ?? '') === 'tidsgrans_cap'
            && array_filter($seen, static fn (string $r): bool => !flow_quote_outbox_event_presend($r)) === []
            && array_filter($seen, static fn (string $r): bool => str_starts_with($r, 'tidsgrans ')) !== [];
        try {
            if (flow_quote_offer_already_out($tid, $product)) {
                flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'already_out');
                continue;
            }
            $done = flow_quote_outbox_locked($pdo, static fn (PDO $pdo): int => flow_quote_repo($pdo)->requeueHeld($idem, flow_quote_outbox_now(), !$proven));
        } catch (Throwable) {
            continue;
        }
        if ($done > 0) {
            flow_quote_outbox_log($tid, $product, $proven ? 'pending' : 'retry', 'requeue', 0);
            $n++;
        }
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

    return $n;
}

/** Bara en väntande rad släpps till retry. Sent och pågående försök lämnas. */
function flow_quote_outbox_guard_drop_row(string $tid, string $product, string $idem): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    $row = flow_quote_outbox_idem_row($idem);
    if (!is_array($row) || (string) ($row['status'] ?? '') !== 'waiting') {
        return;
    }
    $attempts = (int) ($row['attempts'] ?? 0);
    $loggedProduct = trim($product) !== '' ? trim($product) : (string) ($row['product'] ?? '');
    $loggedThread = trim($tid);
    flow_quote_outbox_mark($idem, 'retry', $attempts, time(), 'send_guard_dropped');
    flow_quote_outbox_log($loggedThread, $loggedProduct, 'retry', 'send_guard_dropped', $attempts);
}

function flow_quote_outbox_guard_drop_job(int $jobId): void
{
    if ($jobId < 1) {
        return;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $key => $row) {
            if (!is_array($row) || (int) ($row['guard_job'] ?? 0) !== $jobId) {
                continue;
            }
            $idem = flow_quote_outbox_idem((string) $key, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            flow_quote_outbox_guard_drop_row((string) $key, (string) ($row['product'] ?? ''), $idem);
        }

        return;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        $rows = flow_quote_repo($pdo)->selectWaitingByGuardJob($jobId);
    } catch (Throwable) {
        return;
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        flow_quote_outbox_guard_drop_row(
            (string) ($row['thread_id'] ?? ''),
            (string) ($row['product'] ?? ''),
            (string) ($row['idem_key'] ?? '')
        );
    }
}

/**
 * @param array{thread_id:string,product:string,quote_idem:string,offer_idem:string,from:string,via:string,actor:string,kind:string,offer:string,idem_keys:list<string>,party:array<string,mixed>} $meta
 * @param array<string, mixed> $result
 */
function flow_quote_outbox_guard_commit(array $meta, array $result): void
{
    $tid = $meta['thread_id'];
    $product = $meta['product'];
    $idem = $meta['quote_idem'];
    $from = trim((string) ($result['from'] ?? ''));
    if ($from === '') {
        $from = $meta['from'];
    }
    try {
        if (function_exists('flow_quote_send_commit')) {
            flow_quote_send_commit($tid, $from, $meta['via'], $meta['actor'], $meta['offer'], $meta['offer_idem'], $meta['kind'], $meta['party']);
        }
        // Testkrok: kasta efter sent-loggen. Utboxen ska ändå bli sent i finally.
        if ((string) ($GLOBALS['_FLOW_QUOTE_GUARD_COMMIT_CRASH'] ?? '') === 'after_sent_log') {
            throw new RuntimeException('quote-guard-commit-crash');
        }
        if ($meta['idem_keys'] !== [] && function_exists('flow_send_once_remember')) {
            flow_send_once_remember('offert', $meta['idem_keys'], 600, [
                'ok' => true,
                'already_sent' => true,
                'from' => $from,
            ]);
        }
        if ($product !== '' && function_exists('flow_inkorg_relabel_offer_idem_remember')) {
            flow_inkorg_relabel_offer_idem_remember($tid, $product, true);
        }
    } finally {
        flow_quote_outbox_guard_mark_sent($tid, $product, $idem, 'sent');
    }
}

/**
 * @param array<string, mixed> $job
 * @param array<string, mixed> $result
 */
function flow_quote_outbox_guard_replay(array $job, array $result): void
{
    $meta = flow_quote_guard_meta_from_job($job);
    if ($meta === null) {
        return;
    }
    $real = !empty($result['ok']) && empty($result['skipped']) && empty($result['queued']);
    if ($real) {
        flow_quote_outbox_guard_commit($meta, $result);

        return;
    }
    flow_quote_outbox_guard_drop_row($meta['thread_id'], $meta['product'], $meta['quote_idem']);
}

function flow_quote_send_guard_blocks(string $tid, string $product): bool
{
    $tid = trim($tid);
    if ($tid === '') {
        return false;
    }
    $product = trim($product);
    if ($product !== '' && function_exists('flow_auto_quote_offer_key')) {
        $key = flow_auto_quote_offer_key($product);
        if ($key !== '') {
            $product = $key;
        }
    }
    // Offertutbox waiting (5-min brake) is on the way. send_queue waiting alone is not:
    // already_out calls this and must still allow a queued brake job to proceed later.
    if ($product !== '' && function_exists('flow_quote_outbox_idem') && function_exists('flow_quote_outbox_idem_row')) {
        $exact = flow_quote_outbox_idem_row(flow_quote_outbox_idem($tid, $product));
        if (is_array($exact) && (string) ($exact['status'] ?? '') === 'waiting') {
            return true;
        }
    }
    if (!function_exists('flow_inkorg_thread_send_log_guard')) {
        return false;
    }
    foreach (flow_inkorg_thread_send_log_guard($tid) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $status = (string) ($row['status'] ?? '');
        if (!in_array($status, ['sending', 'sent'], true)) {
            continue;
        }
        if (flow_quote_guard_names_product((string) ($row['template'] ?? ''), $product)) {
            return true;
        }
    }

    return false;
}

/**
 * Trådens offertmarkering är «uncertain» (kan ha gått, inget verifierat utskick). Spärrar inte hårt (flow_quote_offer_already_out):
 * knappen varnar och låter användaren bekräfta. Bara läsning.
 */
function flow_quote_offer_maybe_out(string $tid): bool
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@') || !function_exists('flow_auto_thread_by_id')
        || !function_exists('flow_inkorg_quote_mark_tier') || !function_exists('flow_inkorg_quote_mark_of')) {
        return false;
    }
    $thread = flow_auto_thread_by_id($tid);

    return is_array($thread) && flow_inkorg_quote_mark_tier(flow_inkorg_quote_mark_of($thread)) === 'uncertain';
}

/** Riktigt utskick av samma produkt. En gammal idempotensrad utan sent räknas inte. Osäker offertmarkering räknas inte. */
function flow_quote_offer_already_out(string $tid, string $product): bool
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return false;
    }
    $product = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($product) : trim($product);
    if ($product !== '') {
        $exact = flow_quote_outbox_idem_row(flow_quote_outbox_idem($tid, $product));
        if (is_array($exact) && flow_quote_outbox_mail_done((string) ($exact['status'] ?? ''))) {
            return true;
        }
        if (flow_quote_outbox_send_landed($tid, $product)) {
            return true;
        }
        if (function_exists('flow_inkorg_relabel_offer_idem_after_send') && flow_inkorg_relabel_offer_idem_after_send($tid, $product)) {
            return true;
        }
    } else {
        $any = flow_quote_outbox_lookup($tid, '');
        if (flow_quote_outbox_mail_done((string) ($any['status'] ?? ''))) {
            return true;
        }
        if (function_exists('flow_inkorg_relabel_offer_idem_map')) {
            foreach (flow_inkorg_relabel_offer_idem_map($tid) as $flag) {
                if (is_array($flag) && !empty($flag['sent'])) {
                    return true;
                }
            }
        }
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($thread)) {
        if (function_exists('flow_quote_chain_thread_quoted') && flow_quote_chain_thread_quoted($tid, $product, true)) {
            return true;
        }
        // Offertmarkering «uncertain» (cachad, produktlös, hs_import) är inget verifierat utskick: se flow_quote_offer_maybe_out.
        if (function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread, $product)) {
            return true;
        }
        if (function_exists('flow_offer_idem_keys') && function_exists('flow_send_once_peek') && function_exists('flow_quote_chain_thread_message')) {
            $msg = flow_quote_chain_thread_message($thread);
            $rcpt = '';
            if (function_exists('flow_lead_customer')) {
                $cust = flow_lead_customer(is_array($msg) ? $msg : []);
                $rcpt = mb_strtolower(trim((string) ($cust['email'] ?? '')));
            }
            $remId = 0;
            if (function_exists('flow_lead_find_reminder')) {
                $rem = flow_lead_find_reminder($tid, $rcpt);
                $remId = is_array($rem) ? (int) ($rem['id'] ?? 0) : 0;
            }
            $sets = [flow_offer_idem_keys($tid, $rcpt, $product, $remId)];
            if ($remId !== 0) {
                $sets[] = flow_offer_idem_keys($tid, $rcpt, $product, 0);
            }
            foreach ($sets as $keys) {
                if ($keys !== [] && flow_send_once_peek('offert', $keys, 600) !== null) {
                    return true;
                }
            }
        }
    }

    return flow_quote_send_guard_blocks($tid, $product);
}

/**
 * Köad eller skickad offert i mail_queue för samma tråd och produkt.
 * Överstyrningen av already_out rör inte den här spärren.
 */
function flow_offer_send_one_mail_queue_blocks(string $tid, string $product): bool
{
    $tid = trim($tid);
    $product = trim($product);
    if ($tid === '' || $product === '' || str_contains($tid, '@') || !function_exists('flow_mail_queue_pdo')) {
        return false;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_mail_queue_repo')) {
        return false;
    }
    $family = function_exists('flow_mail_queue_product_family') ? flow_mail_queue_product_family($product) : '';
    try {
        foreach (flow_mail_queue_repo($pdo)->offerActiveProducts($tid) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $prev = trim((string) ($row['product'] ?? ''));
            if ($prev === '') {
                continue;
            }
            if (strcasecmp($prev, $product) === 0) {
                return true;
            }
            if ($family !== '' && function_exists('flow_mail_queue_product_family')) {
                $pf = flow_mail_queue_product_family($prev);
                if ($pf !== '' && $pf === $family) {
                    return true;
                }
            }
        }
    } catch (Throwable) {
        return false;
    }

    return false;
}

/** Utgånget sending som redan har gått ut. Avslutas utan nytt mejl. */
function flow_quote_outbox_stale_close(string $tid, string $product): bool
{
    $idem = flow_quote_outbox_idem($tid, $product);
    $row = flow_quote_outbox_idem_row($idem);
    if (!is_array($row) || (string) ($row['status'] ?? '') !== 'sending') {
        return false;
    }
    if ((int) ($row['next_attempt_at'] ?? 0) > time()) {
        return false;
    }
    if (!flow_quote_offer_already_out($tid, $product)) {
        return false;
    }
    flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'already_out');
    if ($product !== '' && function_exists('flow_inkorg_relabel_offer_idem_remember')) {
        flow_inkorg_relabel_offer_idem_remember($tid, $product, true);
    }

    return true;
}

/**
 * Claim av ett utgånget sending. Redan ute avslutas, annars får anropet skicka.
 */
function flow_quote_outbox_reclaim_done(string $tid, string $product, string $idem, string $prev): bool
{
    if ($prev !== 'sending' || $tid === '' || $idem === '') {
        return false;
    }
    if (!flow_quote_offer_already_out($tid, $product)) {
        return false;
    }
    flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'already_out');
    if ($product !== '' && function_exists('flow_inkorg_relabel_offer_idem_remember')) {
        flow_inkorg_relabel_offer_idem_remember($tid, $product, true);
    }

    return true;
}

/**
 * Sant bara när quote_outbox_event har orsaken offer_send_one i fönstret.
 * Send-logg, send_queue och andra orsaker visar utskicket, inte vem som köade.
 */
function flow_quote_outbox_manual_evidence(string $tid, string $product, int $since, int $until): bool
{
    if ($tid === '' || str_contains($tid, '@')) {
        return false;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        return flow_quote_repo($pdo)->hasManualEvidence(
            $tid,
            $product,
            date('Y-m-d H:i:s', $since),
            date('Y-m-d H:i:s', $until)
        );
    } catch (Throwable) {
        return false;
    }
}

/**
 * Väntande rader vars queued_at ligger i fönstret.
 *
 * @return list<array{thread_id:string,idem:string,product:string,manual_send:int,status:string}>
 */
function flow_quote_outbox_manual_candidates(int $since, int $until): array
{
    if (flow_quote_queue_backend() !== 'sql') {
        $all = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        $out = [];
        foreach ($all as $tid => $row) {
            if (!is_string($tid) && !is_int($tid)) {
                continue;
            }
            $item = is_array($row) ? $row : [];
            $status = (string) ($item['status'] ?? 'pending');
            if ($status === '') {
                $status = 'pending';
            }
            if (!in_array($status, ['pending', 'retry'], true)) {
                continue;
            }
            $at = (int) ($item['at'] ?? 0);
            if ($at < $since || $at > $until) {
                continue;
            }
            $thread = (string) $tid;
            $product = (string) ($item['product'] ?? '');
            $out[] = [
                'thread_id' => $thread,
                'idem' => flow_quote_outbox_idem($thread, $product, (string) ($item['idem'] ?? '')),
                'product' => $product,
                'manual_send' => (int) ($item['manual_send'] ?? 0) === 1 ? 1 : 0,
                'status' => $status,
            ];
        }

        return $out;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $fetched = flow_quote_repo($pdo)->selectManualCandidates($since, $until);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($fetched as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'thread_id' => (string) ($row['thread_id'] ?? ''),
            'idem' => (string) ($row['idem_key'] ?? ''),
            'product' => (string) ($row['product'] ?? ''),
            'manual_send' => (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0,
            'status' => (string) ($row['status'] ?? ''),
        ];
    }

    return $out;
}

/**
 * JSON-ånger. Sending och sent rörs inte. Bara ett värde som faktiskt byts räknas.
 *
 * @param list<array{id:int,thread_id:string,idem:string,manual_send:int}> $rows
 * @return array<int, array{id:int,thread_id:string,idem:string,manual_send:int}>
 */
function flow_quote_outbox_undo_json(array $rows): array
{
    if (flow_quote_queue_backend() === 'sql' || !function_exists('flow_inbox_quote_queue_update')) {
        return [];
    }
    $hit = [];
    flow_inbox_quote_queue_update(static function (array $all) use ($rows, &$hit): ?array {
        $changed = false;
        foreach ($rows as $row) {
            $tid = (string) ($row['thread_id'] ?? '');
            if ($tid === '' || !isset($all[$tid]) || !is_array($all[$tid])) {
                continue;
            }
            $status = (string) ($all[$tid]['status'] ?? 'pending');
            if ($status === '') {
                $status = 'pending';
            }
            if (!in_array($status, ['pending', 'retry'], true)) {
                continue;
            }
            $next = (int) ($row['manual_send'] ?? 0) === 1 ? 1 : 0;
            $cur = (int) ($all[$tid]['manual_send'] ?? 0) === 1 ? 1 : 0;
            if ($cur === $next) {
                continue;
            }
            $all[$tid]['manual_send'] = $next;
            $hit[(int) ($row['id'] ?? 0)] = $row;
            $changed = true;
        }

        return $changed ? $all : null;
    });

    return $hit;
}

/** Transportförsök som får fortsätta. Därefter stannar raden. Inget mejl. */
function flow_quote_outbox_transport_hold_cap(): int
{
    return 24;
}

/**
 * Tidsgrans-försök som får fortsätta. Raden hinner inte inom jobbets vägg (xAI, tung tråd). Backoffen är 120 s x försök,
 * så 6 försök är ca en halvtimme. Därefter held/tidsgrans_cap, synligt i inkorg.flow_status, i stället för oändliga retries.
 */
function flow_quote_outbox_tidsgrans_cap(): int
{
    return 6;
}

/** Köradens reason är tidsgrans, även med tidsstämplar efter («tidsgrans xai_skip=…»). */
function flow_quote_outbox_tidsgrans_reason(string $reason): bool
{
    return str_starts_with(strtolower(trim($reason)), 'tidsgrans');
}

/** Sex timmar från första transportorsaken. */
function flow_quote_outbox_transport_hold_window(): int
{
    return 6 * 3600;
}

/**
 * Samma avsändare som utskicket (flow_quote_sender_for via flow_gp_owner_email). Kim-flaggan sätts bara under anropet.
 */
function flow_quote_send_mailbox(string $offer, string $company, bool $kimThread, bool $manualKim = false): string
{
    $offer = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer);
    $family = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : $offer;
    if ($family === '') {
        $family = $offer;
    }
    if ($manualKim && $company === 'branch' && in_array($family, ['batteri', 'laddbox'], true)) {
        $person = function_exists('flow_branch_hs_sender') ? flow_branch_hs_sender() : '';

        return flow_quote_outbox_mailbox_clean($person);
    }
    if ($kimThread) {
        $GLOBALS['_FLOW_BRANCH_HS_KIM_QUOTE'] = true;
    }
    try {
        $person = ($offer !== '' && function_exists('flow_gp_owner_email')) ? (string) flow_gp_owner_email($offer, $company) : '';
    } finally {
        if ($kimThread) {
            unset($GLOBALS['_FLOW_BRANCH_HS_KIM_QUOTE']);
        }
    }
    // Ingen reserv via påminnelseägaren (roll owner): brevlådan är bara säljaren enligt flow_quote_sender_for.
    if ($kimThread && $person === '' && in_array($family, ['batteri', 'laddbox'], true) && function_exists('flow_branch_hs_sender')) {
        $person = flow_branch_hs_sender();
    }
    $person = function_exists('mb_strtolower') ? mb_strtolower(trim($person)) : strtolower(trim($person));

    return filter_var($person, FILTER_VALIDATE_EMAIL) ? $person : '';
}

function flow_quote_outbox_mailbox_clean(string $mailbox): string
{
    $mailbox = function_exists('mb_strtolower') ? mb_strtolower(trim($mailbox)) : strtolower(trim($mailbox));
    if ($mailbox === '' || !filter_var($mailbox, FILTER_VALIDATE_EMAIL)) {
        return '';
    }

    return function_exists('mb_substr') ? mb_substr($mailbox, 0, 191) : substr($mailbox, 0, 191);
}

/** Brevlådan som faktiskt användes, om den är sparad på raden. */
function flow_quote_outbox_sender_mailbox(string $tid, string $product): string
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return '';
    }
    $product = trim($product);
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        $row = $map[$tid] ?? null;
        if (!is_array($row)) {
            return '';
        }
        if ($product !== '' && (string) ($row['product'] ?? '') !== '' && (string) ($row['product'] ?? '') !== $product) {
            return '';
        }

        return flow_quote_outbox_mailbox_clean((string) ($row['sender_mailbox'] ?? ''));
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return '';
    }
    try {
        if (function_exists('flow_ensure_quote_outbox')) {
            flow_ensure_quote_outbox($pdo, flow_quote_outbox_driver($pdo));
        }
        $repo = flow_quote_repo($pdo);
        if ($product !== '') {
            $one = flow_quote_outbox_mailbox_clean($repo->selectSenderMailbox(flow_quote_outbox_idem($tid, $product)));
            if ($one !== '') {
                return $one;
            }
        }

        return flow_quote_outbox_mailbox_clean($repo->selectSenderMailboxForThread($tid));
    } catch (Throwable) {
        return '';
    }
}

/**
 * Skickat-kontrollen. Sparad avsändare vinner. Annars samma väg som utskicket.
 *
 * @param array<string, mixed>|null $thread
 */
function flow_quote_sent_owner_mailbox(string $tid, string $offer, ?array $thread = null): string
{
    $offerKey = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer);
    $stored = flow_quote_outbox_sender_mailbox($tid, $offerKey !== '' ? $offerKey : $offer);
    if ($stored !== '') {
        return $stored;
    }
    if (!is_array($thread) && $tid !== '' && function_exists('flow_auto_thread_by_id')) {
        $loaded = flow_auto_thread_by_id($tid);
        $thread = is_array($loaded) ? $loaded : null;
    }
    $company = is_array($thread) && function_exists('flow_inkorg_thread_company')
        ? (string) flow_inkorg_thread_company($thread) : '';
    $kim = $company === 'branch'
        && function_exists('flow_branch_hs_kim_thread')
        && flow_branch_hs_kim_thread($tid);

    return flow_quote_send_mailbox($offerKey !== '' ? $offerKey : $offer, $company, $kim, false);
}

/**
 * Graph eller Help Scout har accepterat mejlet. Raden blir sent innan påminnelse, anteckning och stängning.
 * En egen transaktion, så ett senare avbrott inte rullar tillbaka utskicket.
 */
function flow_quote_outbox_commit_sent(string $tid, string $product, string $mailbox): void
{
    $tid = trim($tid);
    $product = trim($product);
    $mailbox = flow_quote_outbox_mailbox_clean($mailbox);
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return;
    }
    $idem = flow_quote_outbox_idem($tid, $product);
    if ($idem === '') {
        return;
    }
    $stamp = time();
    try {
        flow_quote_outbox_commit_sent_tx($idem, $mailbox, $stamp);
    } catch (Throwable $e) {
        error_log('quote_outbox commit_sent: ' . $e->getMessage());
        flow_quote_outbox_commit_sent_rescue($tid, $product, $mailbox, $e);
    }
    unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
}

/**
 * Transaktionen som sätter sent. Ett kast här rullas tillbaka och får inte vara sista ordet.
 */
function flow_quote_outbox_commit_sent_tx(string $idem, string $mailbox, int $stamp): void
{
    if (flow_quote_queue_backend() !== 'sql') {
        if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
            throw new RuntimeException('offertkön saknar json');
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $all = flow_inbox_quote_queue_load();
        $all = flow_quote_outbox_commit_sent_map($all, $idem, $mailbox, $stamp, 'sent');
        flow_inbox_quote_queue_save($all);
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('offertkön saknar SQL');
    }
    $driver = flow_quote_outbox_driver($pdo);
    if (function_exists('flow_ensure_quote_outbox')) {
        flow_ensure_quote_outbox($pdo, $driver);
    }
    flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($idem, $mailbox, $stamp): void {
        if (!empty($GLOBALS['_FLOW_QUOTE_COMMIT_SENT_FAIL'])) {
            throw new RuntimeException('commit_sent');
        }
        flow_quote_outbox_commit_sent_apply($pdo, $idem, $mailbox, $stamp, 'sent');
    });
}

/**
 * Graph har redan accepterat mejlet. Skriv beviset utanför den transaktion som föll, och försök en gång till.
 * Misslyckas båda blir raden held/sent_uncertain. Den får inte bli retry.
 */
function flow_quote_outbox_commit_sent_rescue(string $tid, string $product, string $mailbox, ?Throwable $error = null): void
{
    $tid = trim($tid);
    $product = trim($product);
    $mailbox = flow_quote_outbox_mailbox_clean($mailbox);
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return;
    }
    $idem = flow_quote_outbox_idem($tid, $product);
    if ($idem === '') {
        return;
    }
    if ($error instanceof Throwable) {
        error_log('quote_outbox commit_sent rescue: ' . $error->getMessage());
    }
    $stamp = time();
    if (flow_quote_outbox_commit_sent_plain($idem, $mailbox, $stamp, 'sent')) {
        return;
    }
    error_log('quote_outbox landningsbevis misslyckades, nytt försök ' . $idem);
    if (flow_quote_outbox_commit_sent_plain($idem, $mailbox, $stamp, 'sent')) {
        return;
    }
    error_log('quote_outbox landningsbevis föll, raden hålls ' . $idem);
    if (flow_quote_outbox_commit_sent_plain($idem, $mailbox, $stamp, 'sent_uncertain')) {
        return;
    }
    flow_quote_outbox_commit_sent_plain($idem, $mailbox, $stamp, 'sent_uncertain');
}

function flow_quote_outbox_commit_sent_plain(string $idem, string $mailbox, int $stamp, string $mode): bool
{
    try {
        if (flow_quote_queue_backend() !== 'sql') {
            if (!function_exists('flow_inbox_quote_queue_load') || !function_exists('flow_inbox_quote_queue_save')) {
                return false;
            }
            unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
            $all = flow_inbox_quote_queue_load();
            $all = flow_quote_outbox_commit_sent_map($all, $idem, $mailbox, $stamp, $mode);
            flow_inbox_quote_queue_save($all);
            unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

            return true;
        }
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        flow_quote_outbox_commit_sent_apply($pdo, $idem, $mailbox, $stamp, $mode);
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return flow_quote_outbox_transport_landed($idem) || $mode === 'sent_uncertain';
    } catch (Throwable $e) {
        error_log('quote_outbox landningsbevis: ' . $e->getMessage());

        return false;
    }
}

/**
 * @param array<string, mixed> $all
 * @return array<string, mixed>
 */
function flow_quote_outbox_commit_sent_map(array $all, string $idem, string $mailbox, int $stamp, string $mode): array
{
    foreach ($all as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowIdem = flow_quote_outbox_idem((string) $key, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
        if ($rowIdem !== $idem) {
            continue;
        }
        $all[$key] = flow_quote_outbox_commit_sent_fields($row, $mailbox, $stamp, $mode);
    }

    return $all;
}

/**
 * Enkel skrivning, inte inne i flow_quote_outbox_locked.
 *
 * @throws Throwable
 */
function flow_quote_outbox_commit_sent_apply(PDO $pdo, string $idem, string $mailbox, int $stamp, string $mode): void
{
    $repo = flow_quote_repo($pdo);
    $got = $repo->selectCommitRow($idem);
    if (!is_array($got)) {
        return;
    }
    $fields = flow_quote_outbox_commit_sent_fields([
        'status' => (string) ($got['status'] ?? ''),
        'reason' => (string) ($got['reason'] ?? ''),
        'quote_sent_at' => (int) ($got['quote_sent_at'] ?? 0),
        'sender_mailbox' => (string) ($got['sender_mailbox'] ?? ''),
    ], $mailbox, $stamp, $mode);
    $repo->writeCommitSent(
        $idem,
        (string) $fields['status'],
        (string) $fields['reason'],
        (int) $fields['quote_sent_at'],
        (string) $fields['sender_mailbox'],
        flow_quote_outbox_now()
    );
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_quote_outbox_commit_sent_fields(array $row, string $mailbox, int $stamp, string $mode): array
{
    $status = (string) ($row['status'] ?? '');
    $sentAt = (int) ($row['quote_sent_at'] ?? 0);
    $have = flow_quote_outbox_mailbox_clean((string) ($row['sender_mailbox'] ?? ''));
    $mailbox = flow_quote_outbox_mailbox_clean($mailbox);
    if ($sentAt < 1) {
        $row['quote_sent_at'] = $stamp;
    }
    if ($have === '' && $mailbox !== '') {
        $row['sender_mailbox'] = $mailbox;
    } elseif ($have !== '') {
        $row['sender_mailbox'] = $have;
    }
    if (!isset($row['reason'])) {
        $row['reason'] = '';
    }
    if ($mode === 'sent_uncertain') {
        if (!flow_quote_outbox_mail_done($status)) {
            $row['status'] = 'held';
            $row['reason'] = 'sent_uncertain';
            $row['next_attempt_at'] = 0;
        }

        return $row;
    }
    if (!flow_quote_outbox_mail_done($status)) {
        $row['status'] = 'sent';
        $row['reason'] = 'sent';
        $row['next_attempt_at'] = 0;
    }

    return $row;
}

/** Sant när transporten redan är accepterad, även om status fortfarande är sending. */
function flow_quote_outbox_transport_landed(string $idem): bool
{
    $idem = trim($idem);
    if ($idem === '') {
        return false;
    }
    if (flow_quote_queue_backend() !== 'sql') {
        $map = function_exists('flow_inbox_quote_queue_load') ? flow_inbox_quote_queue_load() : [];
        foreach ($map as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowIdem = flow_quote_outbox_idem((string) $key, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''));
            if ($rowIdem !== $idem) {
                continue;
            }
            if (flow_quote_outbox_mail_done((string) ($row['status'] ?? ''))) {
                return true;
            }
            if ((int) ($row['quote_sent_at'] ?? 0) > 0) {
                return true;
            }

            return flow_quote_outbox_mailbox_clean((string) ($row['sender_mailbox'] ?? '')) !== '';
        }

        return false;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        $row = flow_quote_repo($pdo)->selectLandedRow($idem);
    } catch (Throwable) {
        return false;
    }
    if (!is_array($row)) {
        return false;
    }
    if (flow_quote_outbox_mail_done((string) ($row['status'] ?? ''))) {
        return true;
    }
    if ((int) ($row['quote_sent_at'] ?? 0) > 0) {
        return true;
    }

    return flow_quote_outbox_mailbox_clean((string) ($row['sender_mailbox'] ?? '')) !== '';
}

/** Första transportorsaken, unix-tid. 0 när ingen finns. */
function flow_quote_outbox_transport_open_since(string $tid, string $product): int
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return 0;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        return 0;
    }
    try {
        $rows = flow_quote_repo($pdo)->selectEvents($tid);
    } catch (Throwable) {
        return 0;
    }
    $since = 0;
    foreach ($rows as $row) {
        if (!is_array($row) || (string) ($row['product'] ?? '') !== $product) {
            continue;
        }
        // En rad som släppts tillbaka (requeue) börjar om: fönstret räknas inte från försöken före.
        if ((string) ($row['reason'] ?? '') === 'requeue') {
            $since = 0;
            continue;
        }
        if ($since > 0 || !flow_quote_outbox_transport_reason((string) ($row['reason'] ?? ''))) {
            continue;
        }
        $stamp = strtotime((string) ($row['created_at'] ?? ''));
        if (is_int($stamp) && $stamp > 0) {
            $since = $stamp;
        }
    }

    return $since;
}

function flow_quote_outbox_transport_exhausted(string $tid, string $product, int $attempts, string $reason = ''): bool
{
    if ($attempts >= flow_quote_outbox_transport_hold_cap()) {
        return true;
    }
    if (flow_quote_outbox_tidsgrans_reason($reason) && $attempts >= flow_quote_outbox_tidsgrans_cap()) {
        return true;
    }
    $since = flow_quote_outbox_transport_open_since($tid, $product);

    return $since > 0 && (time() - $since) >= flow_quote_outbox_transport_hold_window();
}

/** Taket är nått. Raden väntar på en människa. Inget nytt mejl. */
function flow_quote_outbox_transport_giveup(string $idem, string $tid, string $product, int $attempts, string $reason = ''): void
{
    $idem = trim($idem);
    if ($idem === '') {
        return;
    }
    $code = (flow_quote_outbox_tidsgrans_reason($reason) && $attempts < flow_quote_outbox_transport_hold_cap())
        ? 'tidsgrans_cap'
        : 'transport_cap';
    flow_quote_outbox_mark($idem, 'held', $attempts, 0, $code);
    flow_quote_outbox_log($tid, $product, 'held', $code, $attempts);
    flow_quote_outbox_inflight_clear($idem);
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $tid = trim($tid);
    $product = trim($product);
    flow_log_app_error(
        'offert',
        'Offertkön slutade försöka efter osäker leverans. Ingen ny sändning. tråd ' . $tid . ', produkt ' . $product . '.',
        [
            'fingerprint' => hash('sha256', 'quote-transport-cap|' . $tid . '|' . $product),
            'dedupe_seconds' => flow_quote_outbox_transport_hold_window(),
            'skip_request' => true,
        ]
    );
}

/** Landningsbevis eller sent_uncertain. Inte en färdig sent/done-rad. */
function flow_quote_outbox_send_landed(string $tid, string $product): bool
{
    $tid = trim($tid);
    $product = trim($product);
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return false;
    }
    $idem = flow_quote_outbox_idem($tid, $product);
    $row = flow_quote_outbox_idem_row($idem);
    $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
    if (flow_quote_outbox_mail_done($status)) {
        return false;
    }
    if (is_array($row) && (string) ($row['reason'] ?? '') === 'sent_uncertain') {
        return true;
    }

    return flow_quote_outbox_transport_landed($idem);
}

/** Manuell kö får inte röra en rad som Graph redan accepterat. */
function flow_quote_outbox_manual_keep(array $row): bool
{
    if ((int) ($row['quote_sent_at'] ?? 0) > 0) {
        return true;
    }
    if (flow_quote_outbox_mailbox_clean((string) ($row['sender_mailbox'] ?? '')) !== '') {
        return true;
    }

    return (string) ($row['reason'] ?? '') === 'sent_uncertain';
}

function flow_quote_outbox_probable_sent_text(): string
{
    return 'Offerten är troligen redan skickad.';
}

/**
 * Graph har redan accepterat mejlet, eller raden är sent_uncertain.
 * Avsluta utan ett nytt utskick.
 */
function flow_quote_outbox_close_landed(string $tid, string $product, string $idem): void
{
    if (flow_quote_outbox_transport_landed($idem) && function_exists('flow_quote_deliver_settle')) {
        try {
            flow_quote_deliver_settle($tid, $product, $idem, [
                'offer' => $product,
                'settle_only' => 1,
                'already_sent' => true,
                'sent' => 0,
            ]);
        } catch (Throwable) {
            flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'sent');
        }

        return;
    }
    if (flow_quote_outbox_transport_landed($idem)) {
        flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'sent');

        return;
    }
    flow_quote_outbox_mark($idem, 'held', flow_quote_outbox_attempts($idem), 0, 'sent_uncertain');
}

require_once __DIR__ . '/quote_deliver.php';
