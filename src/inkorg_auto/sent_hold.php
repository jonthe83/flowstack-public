<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, spärr när ett utskick redan skickats (sent-hold).
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Bara den maskinskrivna Skickat-meningen, förankrad i båda ändar.
 * Köns sparade rad har adressen borttagen. Prefix, suffix och Help Scout träffar inte.
 */
function flow_auto_sent_hold_reason_exact(string $why): bool
{
    $why = trim(preg_replace('/\s+/u', ' ', $why) ?? '');
    if ($why === '') {
        return false;
    }
    $full = '/^(?:kräver manuell åtgärd: )?offerten är redan skickad till \S+ \(Skickat [^)]*\)$/u';
    $stored = '/^(?:kräver manuell åtgärd: )?offerten är redan skickad till \(Skickat [^)]*\)$/u';

    return preg_match($full, $why) === 1 || preg_match($stored, $why) === 1;
}


/** @param mixed $manual */
function flow_auto_sent_hold_mark_is(mixed $manual): bool
{
    if (is_array($manual)) {
        $source = trim((string) ($manual['hold_source'] ?? ''));
        if ($source === 'sent_hit') {
            return true;
        }
        if ($source !== '') {
            return false;
        }
    }

    return flow_auto_sent_hold_reason_exact(function_exists('flow_auto_quote_manual_mark_why')
        ? flow_auto_quote_manual_mark_why($manual)
        : (is_string($manual) ? $manual : ''));
}


/** @param array<string, mixed> $mark */
function flow_auto_sent_hold_with_source(array $mark, string $why): array
{
    if (flow_auto_sent_hold_reason_exact($why)) {
        $mark['hold_source'] = 'sent_hit';
    }

    return $mark;
}


/**
 * Bara den gamla Skickat-träffen: «offerten är redan skickad … (Skickat …)».
 * Help Scout, inkorgen, anteckning, operatörens stopp och Filial rörs inte.
 */
function flow_auto_sent_hold_reason_is(string $why): bool
{
    return flow_auto_sent_hold_reason_exact($why);
}


/** @param array<string, mixed> $thread */
function flow_auto_sent_hold_saved_why(array $thread): string
{
    $bags = [$thread];
    $tid = trim((string) ($thread['id'] ?? ''));
    if ($tid !== '' && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
        if (is_array($meta)) {
            $bags[] = $meta;
        }
    }
    foreach ($bags as $bag) {
        if (!is_array($bag) || !array_key_exists('auto_quote_manual', $bag)) {
            continue;
        }
        if (!flow_auto_sent_hold_mark_is($bag['auto_quote_manual'])) {
            continue;
        }
        $why = flow_auto_quote_manual_mark_why($bag['auto_quote_manual']);
        if ($why !== '') {
            return $why;
        }
    }

    return '';
}


/**
 * Produktetiketten som den står, sol+batteri förblir sol+batteri.
 *
 * @param array<string, mixed> $thread
 */
function flow_auto_sent_hold_product(array $thread): string
{
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    $labels = (array) ($msg['labels'] ?? []);
    foreach (['classified_offer', 'offer', 'product'] as $key) {
        $raw = trim((string) ($labels[$key] ?? ''));
        if ($raw === '') {
            continue;
        }
        if (function_exists('flow_auto_offer_canonical') && flow_auto_offer_canonical($raw) === 'sol+batteri') {
            return 'sol+batteri';
        }
        if (function_exists('flow_inkorg_force_offer')) {
            $forced = flow_inkorg_force_offer($raw);
            if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($forced)) {
                return $forced;
            }
        }
        if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($raw)) {
            return $raw;
        }
    }
    foreach ((array) ($thread['tags'] ?? []) as $tag) {
        $raw = trim((string) $tag);
        if (function_exists('flow_auto_offer_canonical') && flow_auto_offer_canonical($raw) === 'sol+batteri') {
            return 'sol+batteri';
        }
        if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($raw)) {
            return $raw;
        }
    }
    $family = function_exists('flow_auto_thread_classified_offer') ? flow_auto_thread_classified_offer($thread) : '';

    return function_exists('flow_auto_offer_is') && flow_auto_offer_is($family) ? $family : '';
}


function flow_auto_sent_hold_mask(string $text): string
{
    $masked = preg_replace_callback(
        '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu',
        static function (array $m): string {
            $mail = flow_auto_sent_graph_mask((string) ($m[0] ?? ''));

            return $mail !== '' ? $mail : '***';
        },
        $text
    );

    return is_string($masked) ? $masked : $text;
}


/**
 * @param array<string, mixed> $thread
 */
function flow_auto_sent_hold_blocks_now(array $thread, string $product): string
{
    $tid = trim((string) ($thread['id'] ?? ''));
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    $msg = is_array($msg) ? $msg : [];
    $rcpt = function_exists('flow_auto_customer_email') ? flow_auto_customer_email($msg) : '';
    if ($rcpt === '' && function_exists('flow_lead_customer')) {
        $cust = flow_lead_customer($msg);
        $rcpt = mb_strtolower(trim((string) (is_array($cust) ? ($cust['email'] ?? '') : '')));
    }
    if ($rcpt === '') {
        $rcpt = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    }
    if (!filter_var($rcpt, FILTER_VALIDATE_EMAIL)) {
        return 'skickat kunde inte läsas';
    }
    // Databasens källor (anteckning, märke, inkorgen, importerad historik), sedan loggen. Ingen Graph.
    try {
        $hit = flow_auto_quote_already_sent($thread, $rcpt, $product);
        if ($hit !== '') {
            return $hit;
        }
    } catch (Throwable) {
        return 'skickat kunde inte läsas';
    }
    if (flow_auto_sent_hold_log_duplicate($tid, $rcpt)) {
        return 'offerten är redan skickad (logg inom 30 dagar)';
    }

    return '';
}


function flow_auto_sent_hold_log_duplicate(string $tid, string $rcpt): bool
{
    $recent = static function (string $at): bool {
        return function_exists('flow_auto_offer_window_recent')
            ? flow_auto_offer_window_recent($at, 30)
            : true;
    };
    if ($tid !== '' && function_exists('flow_inkorg_thread_send_log_sent')) {
        foreach (flow_inkorg_thread_send_log_sent($tid) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $kind = mb_strtolower(trim((string) ($row['template'] ?? '')));
            $status = mb_strtolower(trim((string) ($row['status'] ?? '')));
            if (!in_array($kind, ['offert', 'offer', 'quote'], true) || $status === 'failed') {
                continue;
            }
            if ($recent((string) ($row['time'] ?? ''))) {
                return true;
            }
        }
    }
    if (!function_exists('flow_mail_queue_list')) {
        return false;
    }
    $filters = [];
    if ($tid !== '') {
        $filters[] = ['type' => 'offert', 'thread_id' => $tid, 'limit' => 20];
    }
    if ($rcpt !== '' && filter_var($rcpt, FILTER_VALIDATE_EMAIL)) {
        $filters[] = ['type' => 'offert', 'recipient' => $rcpt, 'limit' => 20];
    }
    foreach ($filters as $filter) {
        $list = flow_mail_queue_list($filter);
        foreach ((array) ($list['rows'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            if (!in_array($status, ['sent', 'waiting', 'queued', 'pending', 'sending'], true)) {
                continue;
            }
            $at = trim((string) ($row['sent_at'] ?? ''));
            if ($at === '') {
                $at = trim((string) ($row['created_at'] ?? ''));
            }
            if ($recent($at)) {
                return true;
            }
        }
    }

    return false;
}


/**
 * @return list<array<string, mixed>>
 */
function flow_auto_sent_hold_queue_rows(string $tid): array
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return [];
    }
    if (function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql' && function_exists('flow_quote_outbox_pdo')) {
        $pdo = flow_quote_outbox_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        return flow_quote_repo($pdo)->selectThreadQueueRows($tid);
    }
    if (!function_exists('flow_inbox_quote_queue_load')) {
        return [];
    }
    $map = flow_inbox_quote_queue_load();
    $row = $map[$tid] ?? null;
    if (!is_array($row)) {
        return [];
    }
    $row['thread_id'] = $tid;
    $row['idem_key'] = function_exists('flow_quote_outbox_idem')
        ? flow_quote_outbox_idem($tid, (string) ($row['product'] ?? ''), (string) ($row['idem'] ?? ''))
        : (string) ($row['idem'] ?? '');

    return [$row];
}



/**
 * En rad som inte är hoppad med exakt Skickat-orsaken får inte öppnas om.
 *
 * @param list<array<string, mixed>> $rows
 */
function flow_auto_sent_hold_queue_foreign(array $rows): bool
{
    foreach ($rows as $row) {
        if (!is_array($row)) {
            return true;
        }
        $status = (string) ($row['status'] ?? '');
        if ($status === 'skipped' && flow_auto_sent_hold_reason_exact((string) ($row['reason'] ?? ''))) {
            continue;
        }

        return true;
    }

    return false;
}


/**
 * @param array<string, mixed> $thread
 */
function flow_auto_sent_hold_relevant(string $tid, array $thread): bool
{
    if (flow_auto_sent_hold_reason_is(flow_auto_sent_hold_saved_why($thread))) {
        return true;
    }
    if (function_exists('flow_auto_skip_reason_of')) {
        $skip = flow_auto_skip_reason_of($thread);
        if (flow_auto_sent_hold_reason_is((string) ($skip['reason'] ?? ''))) {
            return true;
        }
    }
    foreach (flow_auto_sent_hold_queue_rows($tid) as $row) {
        if ((string) ($row['status'] ?? '') === 'skipped' && flow_auto_sent_hold_reason_is((string) ($row['reason'] ?? ''))) {
            return true;
        }
    }

    return false;
}


/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $undo
 * @return array<string, mixed>
 */
function flow_auto_sent_hold_apply(array $thread, bool $write, bool $requeue, ?array &$undo = null): array
{
    $tid = trim((string) ($thread['id'] ?? ''));
    $base = [
        'thread' => $tid,
        'action' => 'leave',
        'product' => '',
        'why' => '',
        'queue' => '',
        'automatic' => 0,
        'wrote' => 0,
    ];
    if ($tid === '' || !empty($GLOBALS['_FLOW_SENT_HOLD_APPLY'])) {
        return $base;
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : null;
    $flag = is_array($meta) && is_array($meta['sent_hold_recheck'] ?? null) ? $meta['sent_hold_recheck'] : null;
    if (!is_array($flag) && is_array($thread['sent_hold_recheck'] ?? null)) {
        $flag = $thread['sent_hold_recheck'];
    }
    if (is_array($flag)) {
        $base['action'] = 'already';
        $base['product'] = flow_auto_sent_hold_product($thread);
        $base['queue'] = 'en';
        $base['automatic'] = 1;
        $base['why'] = 'redan prövad';

        return $base;
    }
    $saved = flow_auto_sent_hold_saved_why($thread);
    $rows = flow_auto_sent_hold_queue_rows($tid);
    $skipped = null;
    foreach ($rows as $row) {
        if ((string) ($row['status'] ?? '') === 'skipped' && flow_auto_sent_hold_reason_is((string) ($row['reason'] ?? ''))) {
            $skipped = $row;
            break;
        }
    }
    if ($saved === '' && $skipped === null) {
        if (function_exists('flow_auto_skip_reason_of')) {
            $skip = flow_auto_skip_reason_of($thread);
            if (!flow_auto_sent_hold_reason_is((string) ($skip['reason'] ?? ''))) {
                return $base;
            }
        } else {
            return $base;
        }
    }
    $manualBag = null;
    if (is_array($meta) && array_key_exists('auto_quote_manual', $meta)) {
        $manualBag = $meta['auto_quote_manual'];
    } elseif (array_key_exists('auto_quote_manual', $thread)) {
        $manualBag = $thread['auto_quote_manual'];
    }
    if ($manualBag !== null && !flow_auto_sent_hold_mark_is($manualBag) && (function_exists('flow_auto_quote_manual_mark_why') ? flow_auto_quote_manual_mark_why($manualBag) : '') !== '') {
        return $base;
    }
    if (flow_auto_sent_hold_queue_foreign($rows)) {
        $base['action'] = 'stay';
        $base['why'] = 'kön har en annan rad';
        $base['queue'] = 'kvar';

        return $base;
    }
    $product = flow_auto_sent_hold_product($thread);
    $block = flow_auto_sent_hold_blocks_now($thread, $product);
    if ($block !== '') {
        $base['action'] = 'stay';
        $base['product'] = $product;
        $base['why'] = $block;
        $base['queue'] = 'kvar';

        return $base;
    }
    if ($product === '') {
        $base['action'] = 'stay';
        $base['why'] = 'ingen produkt';
        $base['queue'] = 'kvar';

        return $base;
    }
    $base['action'] = 'clear';
    $base['product'] = $product;
    $base['queue'] = $requeue ? 'requeue' : 'hold';
    $base['automatic'] = 1;
    $base['why'] = $saved !== '' ? $saved : (string) ($skipped['reason'] ?? '');
    if (!$write) {
        return $base;
    }
    $GLOBALS['_FLOW_SENT_HOLD_APPLY'] = true;
    try {
        $beforeManual = null;
        $beforeSkip = null;
        if (is_array($meta)) {
            $beforeManual = $meta['auto_quote_manual'] ?? ($thread['auto_quote_manual'] ?? null);
            $beforeSkip = $meta['auto_skip'] ?? ($thread['auto_skip'] ?? null);
        } else {
            $beforeManual = $thread['auto_quote_manual'] ?? null;
            $beforeSkip = $thread['auto_skip'] ?? null;
        }
        $beforeQueue = is_array($skipped) ? $skipped : null;
        if ($requeue && !flow_auto_sent_hold_requeue($tid, $product, $beforeQueue)) {
            $base['action'] = 'stay';
            $base['why'] = 'kön kunde inte öppnas';
            $base['queue'] = 'kvar';

            return $base;
        }
        if (function_exists('flow_inkorg_thread_write')) {
            flow_inkorg_thread_write($tid, static function (array $t) use ($product): array {
                if (!isset($t['auto_quote_manual']) || flow_auto_sent_hold_mark_is($t['auto_quote_manual'])) {
                    unset($t['auto_quote_manual']);
                }
                $skip = $t['auto_skip'] ?? null;
                $skipWhy = trim((string) (is_array($skip) ? ($skip['why'] ?? '') : ''));
                $skipSource = trim((string) (is_array($skip) ? ($skip['hold_source'] ?? '') : ''));
                if ($skipSource === 'sent_hit' || flow_auto_sent_hold_reason_is($skipWhy)) {
                    unset($t['auto_skip']);
                }
                $t['sent_hold_recheck'] = ['at' => date('c'), 'product' => $product];
                $t['updated_at'] = date('c');

                return $t;
            });
        }
        $base['wrote'] = 1;
        if ($undo !== null) {
            $undo[$tid] = [
                'manual' => $beforeManual,
                'skip' => $beforeSkip,
                'queue' => is_array($beforeQueue) ? $beforeQueue : null,
                'product' => $product,
            ];
        }
    } finally {
        unset($GLOBALS['_FLOW_SENT_HOLD_APPLY']);
    }

    return $base;
}


/**
 * Öppnar den hoppade Skickat-raden. False lämnar hållet orört.
 *
 * @param array<string, mixed>|null $before
 */
function flow_auto_sent_hold_requeue(string $tid, string $product, ?array $before): bool
{
    $tid = trim($tid);
    $product = trim($product);
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return false;
    }
    $newIdem = function_exists('flow_quote_outbox_idem') ? flow_quote_outbox_idem($tid, $product) : ($tid . '|' . $product);
    $oldIdem = trim((string) ($before['idem_key'] ?? $before['idem'] ?? ''));
    if (function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql' && function_exists('flow_quote_outbox_pdo') && function_exists('flow_quote_outbox_locked')) {
        $pdo = flow_quote_outbox_pdo();
        if ($pdo instanceof PDO) {
            $now = function_exists('flow_quote_outbox_now') ? flow_quote_outbox_now() : date('c');
            $at = time();
            $opened = false;
            try {
                flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($oldIdem, $newIdem, $tid, $product, $now, $at, &$opened): void {
                    $repo = flow_quote_repo($pdo);
                    $rows = $repo->selectThreadQueueRows($tid);
                    $target = '';
                    foreach ($rows as $row) {
                        $idem = (string) ($row['idem_key'] ?? '');
                        $skippedSent = (string) ($row['status'] ?? '') === 'skipped'
                            && flow_auto_sent_hold_reason_exact((string) ($row['reason'] ?? ''));
                        if (!$skippedSent) {
                            return;
                        }
                        if ($target === '' && ($oldIdem === '' || $idem === $oldIdem)) {
                            $target = $idem;
                        }
                    }
                    if ($newIdem !== $target && $repo->idemExists($newIdem)) {
                        return;
                    }
                    if ($rows === []) {
                        // company skrivs inte om. Tom kolumn beter sig som en rad från före låsningen.
                        $repo->insertKlassningPending($newIdem, $tid, $product, $at, $now);
                        $opened = true;

                        return;
                    }
                    if ($target === '') {
                        return;
                    }
                    $opened = $repo->reopenSkippedKlassning($newIdem, $product, $at, $now, $target) > 0;
                });
            } catch (Throwable) {
                $opened = false;
            }
            unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

            return $opened;
        }
    }
    if (!function_exists('flow_inbox_quote_queue_update')) {
        return false;
    }
    $opened = false;
    flow_inbox_quote_queue_update(static function (array $all) use ($tid, $product, $newIdem, $oldIdem, &$opened): array {
        $row = is_array($all[$tid] ?? null) ? $all[$tid] : null;
        if ($row === null) {
            $all[$tid] = [
                'at' => time(),
                'product' => $product,
                'idem' => $newIdem,
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => 0,
                'reason' => 'klassning',
                'manual_send' => 0,
                'operator_send' => 0,
            ];
            $opened = true;

            return $all;
        }
        $status = (string) ($row['status'] ?? '');
        $reason = (string) ($row['reason'] ?? '');
        if ($status !== 'skipped' || !flow_auto_sent_hold_reason_exact($reason)) {
            return $all;
        }
        $current = (string) ($row['idem'] ?? $oldIdem);
        if ($newIdem !== $current && $newIdem !== $oldIdem && isset($all[$newIdem])) {
            return $all;
        }
        $all[$tid] = [
            'at' => time(),
            'product' => $product,
            'idem' => $newIdem,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => 0,
            'reason' => 'klassning',
            'manual_send' => 0,
            'operator_send' => 0,
        ];
        $opened = true;

        return $all;
    });

    return $opened;
}


/**
 * @param array<string, mixed> $thread
 */
function flow_auto_sent_hold_pickup(string $tid, array $thread): bool
{
    if (!flow_auto_sent_hold_relevant($tid, $thread)) {
        return false;
    }
    $undo = [];
    flow_auto_sent_hold_apply($thread, true, true, $undo);
    if ($undo !== []) {
        flow_auto_sent_hold_undo_save($undo);
    }

    return true;
}



/** @param array<string, mixed> $threads */
function flow_auto_sent_hold_undo_save(array $threads): string
{
    if ($threads === []) {
        return '';
    }
    $payload = json_encode($threads, JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        return '';
    }
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_ensure_sent_hold_undo')) {
        return '';
    }
    $id = bin2hex(random_bytes(8));
    $driver = function_exists('flow_quote_outbox_driver') ? flow_quote_outbox_driver($pdo) : 'sqlite';
    try {
        flow_ensure_sent_hold_undo($pdo, $driver);
        $stmt = $pdo->prepare('INSERT INTO sent_hold_undo (tenant_id, undo_id, at, undone, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, 0, ?)');
        $stmt->execute([$id, date('c'), $payload]);
    } catch (Throwable) {
        return '';
    }

    return $id;
}


/** @param array<string, mixed> $in */
function flow_auto_sent_hold_undo(array $in, bool $dry): array
{
    $id = trim((string) ($in['undo_id'] ?? $in['batch'] ?? ''));
    $out = [
        'ok' => false,
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'undo' => 1,
        'undo_id' => $id,
        'restored' => 0,
    ];
    if ($id === '' || !preg_match('/\A[a-f0-9]{16}\z/', $id)) {
        $out['error'] = 'undo_id';

        return $out;
    }
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_ensure_sent_hold_undo')) {
        $out['error'] = 'undo_id';

        return $out;
    }
    $driver = function_exists('flow_quote_outbox_driver') ? flow_quote_outbox_driver($pdo) : 'sqlite';
    try {
        flow_ensure_sent_hold_undo($pdo, $driver);
        $stmt = $pdo->prepare('SELECT undone, payload FROM sent_hold_undo WHERE tenant_id = ? AND undo_id = ?');
        $stmt->execute([flow_tenant_param(), $id]);
        $raw = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        $out['error'] = 'undo_id';

        return $out;
    }
    if (!is_array($raw)) {
        $out['error'] = 'undo_id';

        return $out;
    }
    $threads = json_decode((string) ($raw['payload'] ?? ''), true);
    if (!is_array($threads)) {
        $out['error'] = 'undo_id';

        return $out;
    }
    if ($dry) {
        $out['ok'] = true;
        $out['restored'] = 0;
        $out['count'] = count($threads);

        return $out;
    }
    if ((int) ($raw['undone'] ?? 0) === 1) {
        $out['ok'] = true;
        $out['restored'] = 0;
        $out['already'] = 1;

        return $out;
    }
    $n = 0;
    foreach ($threads as $tid => $snap) {
        if (!is_string($tid) && !is_int($tid)) {
            continue;
        }
        $tid = trim((string) $tid);
        if ($tid === '' || !is_array($snap) || !function_exists('flow_inkorg_thread_write')) {
            continue;
        }
        $manual = $snap['manual'] ?? null;
        $skip = $snap['skip'] ?? null;
        flow_inkorg_thread_write($tid, static function (array $t) use ($manual, $skip): array {
            if ($manual === null) {
                unset($t['auto_quote_manual']);
            } else {
                $t['auto_quote_manual'] = $manual;
            }
            if ($skip === null) {
                unset($t['auto_skip']);
            } else {
                $t['auto_skip'] = $skip;
            }
            unset($t['sent_hold_recheck']);
            $t['updated_at'] = date('c');

            return $t;
        });
        flow_auto_sent_hold_queue_restore($tid, is_array($snap['queue'] ?? null) ? $snap['queue'] : null, (string) ($snap['product'] ?? ''));
        $n++;
    }
    try {
        $done = $pdo->prepare('UPDATE sent_hold_undo SET undone = 1 WHERE tenant_id = ? AND undo_id = ? AND undone = 0');
        $done->execute([flow_tenant_param(), $id]);
    } catch (Throwable) {
    }
    $out['ok'] = true;
    $out['restored'] = $n;

    return $out;
}


/** @param array<string, mixed>|null $queue */
function flow_auto_sent_hold_queue_restore(string $tid, ?array $queue, string $openedProduct): void
{
    $tid = trim($tid);
    if ($tid === '') {
        return;
    }
    $opened = function_exists('flow_quote_outbox_idem') && $openedProduct !== ''
        ? flow_quote_outbox_idem($tid, $openedProduct)
        : '';
    if ($queue === null) {
        if ($opened !== '' && function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql' && function_exists('flow_quote_outbox_pdo')) {
            $pdo = flow_quote_outbox_pdo();
            if ($pdo instanceof PDO) {
                try {
                    flow_quote_repo($pdo)->deleteKlassning($opened, $tid);
                } catch (Throwable) {
                }
                unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
            }
        }

        return;
    }
    $oldIdem = trim((string) ($queue['idem_key'] ?? $queue['idem'] ?? ''));
    $product = (string) ($queue['product'] ?? '');
    $status = (string) ($queue['status'] ?? 'skipped');
    $reason = (string) ($queue['reason'] ?? '');
    $attempts = (int) ($queue['attempts'] ?? 0);
    $next = (int) ($queue['next_attempt_at'] ?? 0);
    $manual = (int) ($queue['manual_send'] ?? 0) === 1 ? 1 : 0;
    $operator = (int) ($queue['operator_send'] ?? 0) === 1 ? 1 : 0;
    if (function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql' && function_exists('flow_quote_outbox_pdo') && function_exists('flow_quote_outbox_locked')) {
        $pdo = flow_quote_outbox_pdo();
        if ($pdo instanceof PDO && $oldIdem !== '') {
            $now = function_exists('flow_quote_outbox_now') ? flow_quote_outbox_now() : date('c');
            try {
                flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($oldIdem, $opened, $tid, $product, $status, $reason, $attempts, $next, $manual, $operator, $now): void {
                    flow_quote_repo($pdo)->restoreOutboxRow(
                        $oldIdem,
                        $product,
                        $status,
                        $reason,
                        $attempts,
                        $next,
                        $manual,
                        $operator,
                        $now,
                        $tid,
                        $opened !== '' ? $opened : $oldIdem
                    );
                });
            } catch (Throwable) {
            }
            unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

            return;
        }
    }
    if (!function_exists('flow_inbox_quote_queue_update')) {
        return;
    }
    flow_inbox_quote_queue_update(static function (array $all) use ($tid, $queue): array {
        $all[$tid] = $queue;

        return $all;
    });
}


/**
 * @param array<string, mixed> $plan
 * @return array<string, mixed>
 */
function flow_auto_sent_hold_public(array $plan): array
{
    $thread = (string) ($plan['thread'] ?? '');
    if (str_contains($thread, '@')) {
        $thread = flow_auto_sent_hold_mask($thread);
    }

    return [
        'thread' => $thread,
        'action' => (string) ($plan['action'] ?? 'leave'),
        'product' => (string) ($plan['product'] ?? ''),
        'queue' => (string) ($plan['queue'] ?? ''),
        'automatic' => (int) ($plan['automatic'] ?? 0) === 1 ? 1 : 0,
        'why' => flow_auto_sent_hold_mask((string) ($plan['why'] ?? '')),
        'wrote' => (int) ($plan['wrote'] ?? 0) === 1 ? 1 : 0,
    ];
}


/**
 * inbox.sent_hold_recheck. dry=1 är standard. dry=0 kräver confirm=1.
 * Skriver bara bort hållet och öppnar kön. Skickar inget.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_sent_hold_recheck(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : true;
    if (!empty($in['undo']) && (string) $in['undo'] !== '0') {
        if (!$dry && (string) ($in['confirm'] ?? '') !== '1' && ($in['confirm'] ?? null) !== 1) {
            return ['ok' => false, 'error' => 'confirm=1 krävs', 'dry' => 0, 'sent' => 0, 'would_send' => false, 'undo' => 1];
        }

        return flow_auto_sent_hold_undo($in, $dry);
    }
    if (!$dry && (string) ($in['confirm'] ?? '') !== '1' && ($in['confirm'] ?? null) !== 1) {
        return ['ok' => false, 'error' => 'confirm=1 krävs', 'dry' => 0, 'sent' => 0, 'would_send' => false];
    }
    $only = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    $ids = [];
    if ($only !== '') {
        $ids[] = $only;
    } elseif (function_exists('flow_inkorg_threads')) {
        foreach (flow_inkorg_threads() as $thread) {
            if (!is_array($thread)) {
                continue;
            }
            $id = trim((string) ($thread['id'] ?? ''));
            if ($id !== '' && flow_auto_sent_hold_relevant($id, $thread)) {
                $ids[] = $id;
            }
        }
    }
    $rows = [];
    $undo = [];
    foreach ($ids as $id) {
        $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($id) : null;
        if (!is_array($thread)) {
            $rows[] = flow_auto_sent_hold_public(['thread' => $id, 'action' => 'leave']);
            continue;
        }
        if ($only === '' && !flow_auto_sent_hold_relevant($id, $thread)) {
            continue;
        }
        $part = [];
        $plan = flow_auto_sent_hold_apply($thread, !$dry, true, $part);
        if ($only === '' && ($plan['action'] ?? '') === 'leave') {
            continue;
        }
        foreach ($part as $key => $snap) {
            $undo[$key] = $snap;
        }
        $rows[] = flow_auto_sent_hold_public($plan);
    }
    $undoId = !$dry && $undo !== [] ? flow_auto_sent_hold_undo_save($undo) : '';

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'undo_id' => $undoId,
        'count' => count($rows),
        'threads' => $rows,
    ];
}
