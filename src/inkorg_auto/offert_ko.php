<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, offertkön: läsa, spara, ommärka, sändlogg och drain.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @return array<string, array{at:int}> */
function flow_inbox_quote_queue_load(): array
{
    if (isset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']) && is_array($GLOBALS['_FLOW_QUOTE_QUEUE_MEM'])) {
        return $GLOBALS['_FLOW_QUOTE_QUEUE_MEM'];
    }
    if (function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql') {
        $all = flow_quote_outbox_load_map();
        $GLOBALS['_FLOW_QUOTE_QUEUE_MEM'] = $all;

        return $all;
    }
    // Utan SQL: tom lista. Den gamla filen läses aldrig, så den kan inte bli utskicksunderlag.
    $all = [];
    $GLOBALS['_FLOW_QUOTE_QUEUE_MEM'] = $all;

    return $all;
}

/** @param array<string, array{at:int}> $all */
function flow_inbox_quote_queue_save(array $all): void
{
    if (function_exists('flow_quote_queue_backend') && flow_quote_queue_backend() === 'sql') {
        flow_quote_outbox_replace_pending($all);

        return;
    }
    // Ingen filskrivning och ingen tyst sparning i minnet: utan SQL tappas offerten annars utan spår.
    throw new RuntimeException('offertkön kräver SQL');
}

/**
 * Läser, ändrar och skriver kön i samma lås och transaktion.
 * null från $fn betyder att inget ska skrivas.
 * Före-bilden tas när cykeln börjar, så en rad som läggs till därefter inte raderas.
 *
 * @param callable(array<string, mixed>): mixed $fn
 */
function flow_inbox_quote_queue_update(callable $fn): mixed
{
    if (!function_exists('flow_quote_queue_backend') || flow_quote_queue_backend() !== 'sql' || !function_exists('flow_quote_outbox_locked')) {
        $all = flow_inbox_quote_queue_load();
        $next = $fn($all);
        if (is_array($next)) {
            flow_inbox_quote_queue_save($next);
        }

        return $next;
    }
    $pdo = flow_quote_outbox_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('offertkön saknar SQL');
    }

    return flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($fn): mixed {
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $GLOBALS['_FLOW_QUOTE_OUTBOX_BEFORE'] = flow_quote_outbox_pending_keys($pdo);
        try {
            $all = flow_quote_outbox_load_map();
            $GLOBALS['_FLOW_QUOTE_QUEUE_MEM'] = $all;
            $next = $fn($all);
            if (is_array($next)) {
                flow_quote_outbox_replace_pending($next);
            }

            return $next;
        } finally {
            unset($GLOBALS['_FLOW_QUOTE_OUTBOX_BEFORE']);
        }
    });
}

/**
 * inbox.queue_quote. Köar en tråd till cron. Skickar inget.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inbox_queue_quote(array $in): array
{
    $confirm = $in['confirm'] ?? null;
    if ($confirm !== 1 && $confirm !== '1' && $confirm !== true) {
        return ['ok' => false, 'error' => 'confirm=1 krävs', 'queued' => 0, 'sent' => 0];
    }
    $tid = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    if ($tid === '') {
        return ['ok' => false, 'error' => 'thread saknas', 'queued' => 0, 'sent' => 0];
    }
    $thread = flow_auto_thread_by_id($tid);
    if ($thread === null || !empty($thread['deleted'])) {
        return ['ok' => false, 'error' => 'not_found', 'queued' => 0, 'sent' => 0];
    }
    $out = ['ok' => true, 'queued' => 1, 'sent' => 0, 'already' => 0, 'thread' => $tid];
    flow_inbox_quote_queue_update(static function (array $all) use ($tid, &$out): ?array {
        if (isset($all[$tid])) {
            $live = $all[$tid];
            // JSON-kön har hoppade rader i kartan. Bara det medvetna hållet får öppnas igen.
            if (is_array($live) && (string) ($live['status'] ?? '') === 'skipped'
                && function_exists('flow_quote_outbox_reopen_manual_hold')
                && flow_quote_outbox_reopen_manual_hold($tid)) {
                $out = ['ok' => true, 'queued' => 1, 'sent' => 0, 'already' => 0, 'thread' => $tid];

                return null;
            }
            $status = is_array($live) ? (string) ($live['status'] ?? '') : '';
            if ($status === '' || in_array($status, ['pending', 'retry', 'sending'], true)) {
                $product = is_array($live) ? (string) ($live['product'] ?? '') : '';
                $given = is_array($live) ? (string) ($live['idem'] ?? '') : '';
                $idem = function_exists('flow_quote_outbox_idem') ? flow_quote_outbox_idem($tid, $product, $given) : $given;
                if ($idem !== '' && function_exists('flow_quote_outbox_mark_operator')) {
                    flow_quote_outbox_mark_operator($idem);
                }
            }
            $out = ['ok' => true, 'queued' => 1, 'sent' => 0, 'already' => 1, 'thread' => $tid];

            return null;
        }
        $finished = function_exists('flow_quote_outbox_state') ? flow_quote_outbox_state($tid) : 'absent';
        $mailed = function_exists('flow_quote_outbox_mail_done') && flow_quote_outbox_mail_done($finished);
        // Bara drainens håll för auto_quote_manual får köas om. Andra skipped-orsaker är redan klara.
        if ($finished === 'skipped'
            && function_exists('flow_quote_outbox_reopen_manual_hold')
            && flow_quote_outbox_reopen_manual_hold($tid)) {
            $out = ['ok' => true, 'queued' => 1, 'sent' => 0, 'already' => 0, 'thread' => $tid];

            return null;
        }
        if ($mailed || $finished === 'sent' || $finished === 'skipped' || $finished === 'waiting') {
            $out = ['ok' => true, 'queued' => 1, 'sent' => 0, 'already' => 1, 'thread' => $tid];

            return null;
        }
        $all[$tid] = ['at' => time(), 'operator_send' => 1];

        return $all;
    });

    return $out;
}

/**
 * Nyckel för manuell Ny lead + produkt. Samma tråd och produkt köas bara en gång.
 */
function flow_inkorg_relabel_offer_idem_key(string $tid, string $offer): string
{
    return $tid . '|' . $offer;
}

/** @return array<string, mixed> */
function flow_inkorg_relabel_offer_idem_map(string $tid): array
{
    if ($tid === '' || !function_exists('flow_inkorg_thread_meta')) {
        return [];
    }
    $meta = flow_inkorg_thread_meta($tid);
    $map = is_array($meta['relabel_offer_idem'] ?? null) ? $meta['relabel_offer_idem'] : [];

    return $map;
}

function flow_inkorg_relabel_offer_idem_seen(string $tid, string $offer): bool
{
    if ($tid === '' || $offer === '') {
        return false;
    }
    $all = flow_inbox_quote_queue_load();
    $row = $all[$tid] ?? null;
    if (!is_array($row)) {
        return false;
    }
    $product = (string) ($row['product'] ?? '');

    return $product === '' || $product === $offer;
}

/**
 * Nyckeln sätts bara efter ett verkligt utskick.
 * Anropet direkt efter köning är avsiktligt ett no-op tills $sent är sant.
 * En gammal rad utan sent räknas inte. Ett senare lyckat utskick sätter sent även om raden fanns.
 */
function flow_inkorg_relabel_offer_idem_remember(string $tid, string $offer, bool $sent = false): void
{
    if (!$sent) {
        return;
    }
    $key = flow_inkorg_relabel_offer_idem_key($tid, $offer);
    if ($tid === '' || $offer === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($key, $offer): array {
        $map = is_array($t['relabel_offer_idem'] ?? null) ? $t['relabel_offer_idem'] : [];
        $prev = is_array($map[$key] ?? null) ? $map[$key] : [];
        $at = (int) ($prev['at'] ?? 0);
        $map[$key] = [
            'at' => $at > 0 ? $at : time(),
            'offer' => $offer,
            'sent' => true,
        ];
        $t['relabel_offer_idem'] = $map;

        return $t;
    });
}

/** Sant bara när nyckeln skrevs efter ett lyckat utskick. En rad med bara at och offer räknas inte. */
function flow_inkorg_relabel_offer_idem_after_send(string $tid, string $offer): bool
{
    if ($tid === '' || $offer === '') {
        return false;
    }
    $row = flow_inkorg_relabel_offer_idem_map($tid)[flow_inkorg_relabel_offer_idem_key($tid, $offer)] ?? null;

    return is_array($row) && !empty($row['sent']);
}

function flow_inkorg_relabel_offer_idem_clear(string $tid, string $offer): void
{
    $key = flow_inkorg_relabel_offer_idem_key($tid, $offer);
    if ($tid === '' || $offer === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($key): array {
        $map = is_array($t['relabel_offer_idem'] ?? null) ? $t['relabel_offer_idem'] : [];
        if (!isset($map[$key])) {
            return $t;
        }
        unset($map[$key]);
        $t['relabel_offer_idem'] = $map;

        return $t;
    });
}

/** @param array<string, mixed> $thread */
function flow_inkorg_relabel_offer_message(array $thread): array
{
    $last = is_array($thread['last'] ?? null) ? $thread['last'] : [];
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    foreach ([$last, $first] as $msg) {
        if ($msg === []) {
            continue;
        }
        $type = (string) (($msg['labels']['type'] ?? ''));
        if (function_exists('flow_inkorg_type_new')) {
            $type = flow_inkorg_type_new($type);
        }
        if ($type === 'Ny lead') {
            return $msg;
        }
    }

    return $last !== [] ? $last : $first;
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_inkorg_relabel_offer_product(array $thread, array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new')
        ? flow_inkorg_type_new((string) ($labels['type'] ?? ''))
        : (string) ($labels['type'] ?? '');
    if ($type !== 'Ny lead') {
        return '';
    }
    $offer = function_exists('flow_quote_chain_resolved_offer')
        ? flow_quote_chain_resolved_offer($thread, $labels)
        : (string) ($labels['offer'] ?? '');
    if (!function_exists('flow_auto_offer_is') || !flow_auto_offer_is($offer)) {
        $offer = function_exists('flow_lead_offer') ? flow_lead_offer($labels, (array) ($thread['tags'] ?? [])) : '';
    }
    if (function_exists('flow_inkorg_force_offer')) {
        $forced = flow_inkorg_force_offer($offer);
        if ($forced !== '') {
            $offer = $forced;
        }
    }

    return function_exists('flow_auto_offer_is') && flow_auto_offer_is($offer) ? $offer : '';
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array{template:string,seller:string}
 */
function flow_inkorg_relabel_offer_identity(array $thread, array $msg, string $offer): array
{
    $workMsg = $msg;
    $labels = (array) ($workMsg['labels'] ?? []);
    $labels['offer'] = $offer;
    $labels['type'] = 'Ny lead';
    $workMsg['labels'] = $labels;
    $work = $thread;
    if (is_array($work['last'] ?? null) && (string) ($work['last']['id'] ?? '') === (string) ($msg['id'] ?? '')) {
        $work['last'] = $workMsg;
    }
    if (is_array($work['first'] ?? null) && (string) ($work['first']['id'] ?? '') === (string) ($msg['id'] ?? '')) {
        $work['first'] = $workMsg;
    }
    $identity = function_exists('flow_quote_chain_send_identity')
        ? flow_quote_chain_send_identity($work, $workMsg)
        : ['offer' => $offer, 'seller' => '', 'template' => ''];
    $template = (string) ($identity['template'] ?? '');
    if ($template !== '' && preg_match('/^offert-[a-z0-9+]+-(?:hq|branch)(?:-[a-z]+)?$/', $template) !== 1) {
        $template = '';
    }
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : flow_company_fallback();
    $seller = function_exists('flow_lead_quote_owner_name') ? flow_lead_quote_owner_name($offer, $company) : '';
    if ($seller === '' && function_exists('flow_inbox_queue_seller_name')) {
        $seller = flow_inbox_queue_seller_name((string) ($identity['seller'] ?? ''));
    }
    if (str_contains($seller, '@')) {
        $seller = '';
    }

    return ['template' => $template, 'seller' => $seller];
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_inkorg_relabel_offer_is_test(array $thread, array $msg): bool
{
    if (function_exists('flow_inkorg_msg_is_test_lead') && flow_inkorg_msg_is_test_lead($msg, $thread)) {
        return true;
    }
    if (function_exists('flow_thread_counts_as_production_lead') && !flow_thread_counts_as_production_lead($thread, $msg)) {
        return true;
    }
    if (function_exists('flow_test_lead_fields')) {
        $match = flow_test_lead_fields($msg, $thread);
        if (!empty($match['test'])) {
            return true;
        }
    }
    if (function_exists('flow_lead_customer') && function_exists('flow_auto_test_email')) {
        $cust = flow_lead_customer($msg);
        $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        if ($email !== '' && flow_auto_test_email($email)) {
            return true;
        }
        $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        if ($from !== '' && $from !== $email && flow_auto_test_email($from) && (function_exists('flow_lead_platform') ? flow_lead_platform($from) === '' : true)) {
            return true;
        }
    }
    if (function_exists('flow_inkorg_contact_for_thread')) {
        $contact = flow_inkorg_contact_for_thread($thread);
        if (is_array($contact)) {
            if (!empty($contact['is_test']) || !empty($contact['test'])) {
                return true;
            }
            $tags = $contact['tags'] ?? [];
            if (is_string($tags)) {
                $tags = preg_split('/\s+/', $tags) ?: [];
            }
            foreach ((array) $tags as $tag) {
                if ((string) $tag === 'test') {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Bara relabel-kön. «skickades» och «skickades inte» är inte ett utskick.
 */
function flow_inkorg_quote_note_is_sent(string $note): bool
{
    return preg_match('/Offert \([^)\n]+\) skickad\b(?!es(?:\s+inte)?)|(?<!\p{L})Offert skickad\b(?!es(?:\s+inte)?)/u', $note) === 1;
}

/** @param array<string, mixed> $rem */
function flow_inkorg_relabel_offer_reminder_quoted(array $rem, string $offer = ''): bool
{
    $wantFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : '';
    $want = $wantFamily !== '' ? $wantFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer));
    $remOffer = function_exists('flow_inkorg_reminder_offer') ? flow_inkorg_reminder_offer($rem) : '';
    $mark = is_array($rem['quote_sent'] ?? null) ? $rem['quote_sent'] : [];
    if ($mark !== [] && function_exists('flow_quote_mark_matches_offer') && flow_quote_mark_matches_offer($mark, $want, $remOffer)) {
        return true;
    }
    $note = (string) ($rem['note'] ?? '');
    if ($want === '') {
        if (flow_inkorg_quote_note_is_sent($note)) {
            return true;
        }
    } elseif (function_exists('flow_quote_note_matches_offer') && flow_quote_note_matches_offer($note, $want, $remOffer)) {
        return true;
    }
    $remFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($remOffer) : '';
    $remKey = $remFamily !== '' ? $remFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($remOffer) : trim($remOffer));
    if ($want !== '' && $remKey !== '' && $remKey !== $want) {
        return false;
    }

    return function_exists('flow_quote_chain_reminder_has_offer') && flow_quote_chain_reminder_has_offer($rem, $want);
}

/**
 * Kunden har redan fått offert, eller en påminnelse (öppen eller stängd) har en offert.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_inkorg_relabel_offer_already(array $thread, array $msg): bool
{
    $tid = (string) ($thread['id'] ?? '');
    $offer = function_exists('flow_auto_thread_classified_offer') ? flow_auto_thread_classified_offer($thread) : '';
    if ($tid !== '') {
        if ($offer !== '' && flow_inkorg_relabel_offer_idem_after_send($tid, $offer)) {
            return true;
        }
        if ($offer === '') {
            foreach (flow_inkorg_relabel_offer_idem_map($tid) as $row) {
                if (is_array($row) && !empty($row['sent'])) {
                    return true;
                }
            }
        }
    }
    if (function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread, $offer)) {
        return true;
    }
    if (function_exists('flow_inkorg_quote_sent_elsewhere') && flow_inkorg_quote_sent_elsewhere($thread)) {
        return true;
    }
    if ($tid !== '' && function_exists('flow_quote_chain_thread_quoted') && flow_quote_chain_thread_quoted($tid, $offer)) {
        return true;
    }
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    // reply false: den här trådens påminnelse bedöms nedan, inte av follow:s vidare mönster.
    if (function_exists('flow_follow_prior_quote') && flow_follow_prior_quote($thread, is_array($cust) ? $cust : [], false)) {
        return true;
    }
    if (!function_exists('flow_lead_find_reminder')) {
        return false;
    }
    $email = mb_strtolower(trim((string) (is_array($cust) ? ($cust['email'] ?? '') : '')));
    $rem = flow_lead_find_reminder($tid, $email);

    return is_array($rem) && flow_inkorg_relabel_offer_reminder_quoted($rem, $offer);
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_inkorg_relabel_offer_needs_call(array $thread, array $msg): bool
{
    if (function_exists('flow_no_email_missing') && flow_no_email_missing($thread, $msg)) {
        return true;
    }
    if (!function_exists('flow_lead_send_recipient')) {
        return false;
    }
    $resolved = flow_lead_send_recipient($msg, $thread);
    $email = trim((string) ($resolved['email'] ?? ''));
    if ($email !== '' && function_exists('flow_lead_bought_partner') && flow_lead_bought_partner($email)) {
        return true;
    }
    if ($email !== '') {
        return false;
    }
    $why = (string) ($resolved['why'] ?? '');

    return str_contains($why, 'kundadress') || !empty($resolved['lead']);
}

/**
 * @return array{thread:array<string,mixed>,msg:array<string,mixed>}|null
 */
function flow_inkorg_relabel_offer_load(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_auto_thread_by_id')) {
        return null;
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread) || !empty($thread['deleted'])) {
        return null;
    }
    $msg = flow_inkorg_relabel_offer_message($thread);
    if ($msg === []) {
        return null;
    }

    return ['thread' => $thread, 'msg' => $msg];
}

/** Tid för första mejlet. 0 när datum saknas eller inte går att läsa. */
function flow_inkorg_relabel_offer_first_at(array $thread): int
{
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    $raw = trim((string) ($first['received_at'] ?? $first['date'] ?? ''));
    if ($raw === '') {
        return 0;
    }
    $at = strtotime($raw);

    return $at === false || $at <= 0 ? 0 : $at;
}

/** Första mejlet är äldre än 14 dagar, eller saknar datum. Saknat datum är gammalt. */
function flow_inkorg_relabel_offer_too_old(array $thread): bool
{
    $at = flow_inkorg_relabel_offer_first_at($thread);
    if ($at <= 0) {
        return true;
    }

    return $at < time() - 14 * 86400;
}

/**
 * Vad en manuell Ny lead + produkt skulle göra. Skriver inget och skickar inget.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_relabel_offer_plan(string $tid, bool $ignoreAge = false): array
{
    $base = [
        'ok' => false,
        'sent' => 0,
        'would_send' => false,
        'quote' => 0,
        'template' => '',
        'seller' => '',
        'reason' => 'not_found',
        'thread' => trim($tid),
        'kind' => 'none',
        'offer' => '',
        'auto_skip' => '',
    ];
    $loaded = flow_inkorg_relabel_offer_load($tid);
    if ($loaded === null) {
        return $base;
    }
    $thread = $loaded['thread'];
    $msg = $loaded['msg'];
    $tid = (string) ($thread['id'] ?? $tid);
    $base['ok'] = true;
    $base['thread'] = $tid;
    if (function_exists('flow_auto_skip_reason_of')) {
        $skip = flow_auto_skip_reason_of($thread);
        if (!empty($skip['recorded'])) {
            $base['auto_skip'] = trim((string) ($skip['reason'] ?? ''));
        }
    }
    $offer = flow_inkorg_relabel_offer_product($thread, $msg);
    if ($offer === '') {
        $base['reason'] = 'saknar Ny lead och produkt';

        return $base;
    }
    $who = flow_inkorg_relabel_offer_identity($thread, $msg, $offer);
    $base['offer'] = $offer;
    $base['template'] = $who['template'];
    $base['seller'] = $who['seller'];
    if (flow_inkorg_relabel_offer_is_test($thread, $msg)) {
        $base['reason'] = 'testlead';
        $base['kind'] = 'test';

        return $base;
    }
    if (flow_inkorg_relabel_offer_already($thread, $msg)) {
        $base['reason'] = 'redan skickad';
        $base['kind'] = 'quoted';

        return $base;
    }
    if (flow_inkorg_relabel_offer_idem_seen($tid, $offer)) {
        $base['reason'] = 'redan köad';
        $base['kind'] = 'idem';

        return $base;
    }
    if (!$ignoreAge && flow_inkorg_relabel_offer_too_old($thread)) {
        $base['reason'] = flow_inkorg_relabel_offer_first_at($thread) <= 0
            ? 'första mejlet saknar datum'
            : 'första mejlet är äldre än 14 dagar';
        $base['kind'] = 'stale';

        return $base;
    }
    if (flow_inkorg_relabel_offer_needs_call($thread, $msg)) {
        $base['reason'] = 'ring kunden och ta mejladressen';
        $base['kind'] = 'no_email';

        return $base;
    }
    // Automatisk plan (inte ignoreAge / manuell ometikettering) köar inte när tråden eller mejlet är före tidsgränsen.
    if (!$ignoreAge && !flow_inbox_auto_gate_exempt() && (!flow_inbox_auto_tid_ok($tid) || !flow_inbox_auto_msg_ok($msg))) {
        $base['reason'] = 'mottaget före automatikens starttid';
        $base['kind'] = 'none';

        return $base;
    }
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    if (empty($set['quote_enabled'])) {
        $base['reason'] = 'offertutskick är av';
        $base['kind'] = 'held';

        return $base;
    }
    $base['quote'] = 1;
    $base['reason'] = 'första kontakt';
    $base['kind'] = 'queue';

    return $base;
}

/** Sätter offer på mejlet så samma utskick läser produkten. Skickar inget. */
function flow_inkorg_relabel_offer_stamp(array $msg, string $offer): void
{
    $mid = trim((string) ($msg['id'] ?? ''));
    if ($mid === '' || $offer === '' || !function_exists('flow_inkorg_update')) {
        return;
    }
    $product = ['laddbox' => 'elbilsladdare', 'batteri' => 'batteri', 'sol' => 'sol', 'sol+batteri' => 'sol+batteri'][$offer] ?? $offer;
    flow_inkorg_update($mid, static function (array $m) use ($offer, $product): array {
        $labels = (array) ($m['labels'] ?? []);
        $type = function_exists('flow_inkorg_type_new')
            ? flow_inkorg_type_new((string) ($labels['type'] ?? ''))
            : (string) ($labels['type'] ?? '');
        if ($type !== 'Ny lead') {
            return $m;
        }
        $labels['offer'] = $offer;
        $labels['product'] = $product;
        if (trim((string) ($labels['intent'] ?? '')) === '') {
            $labels['intent'] = 'kop';
        }
        $m['labels'] = $labels;

        return $m;
    });
}

/**
 * Körs när typen ändras till Ny lead, eller produktetiketten ändras, och båda finns.
 * Köar via inbox.queue_quote. Skickar inget själv. Är utskicket av skrivs bara en anteckning.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_relabel_offer_apply(string $tid, bool $ignoreAge = false): array
{
    $plan = flow_inkorg_relabel_offer_plan($tid, $ignoreAge);
    $kind = (string) ($plan['kind'] ?? '');
    $loaded = flow_inkorg_relabel_offer_load((string) ($plan['thread'] ?? $tid));
    if ($kind === 'test' && is_array($loaded) && function_exists('flow_test_lead_fields') && function_exists('flow_test_lead_log')) {
        $match = flow_test_lead_fields($loaded['msg'], $loaded['thread']);
        flow_test_lead_log('offert', (string) ($match['reason'] ?? 'testlead'), (string) ($match['email'] ?? ''), (string) ($match['phone'] ?? ''));
    }
    if ($kind === 'quoted') {
        flow_auto_note((string) ($plan['thread'] ?? ''), 'Offert skickades inte automatiskt: redan skickad. Ärendet lämnas till er.');
    }
    if ($kind === 'no_email' && is_array($loaded) && function_exists('flow_no_email_maybe')) {
        flow_no_email_maybe($loaded['thread'], $loaded['msg'], false);
        flow_auto_note((string) ($plan['thread'] ?? ''), 'Offert skickades inte automatiskt: saknar mejl. Ärendet lämnas till er.');
    }
    if ($kind === 'held') {
        flow_auto_note((string) ($plan['thread'] ?? ''), 'Offert skickades inte automatiskt: offertutskick är av. Ärendet lämnas till er.');
    }
    if ($kind !== 'queue' || !is_array($loaded)) {
        $plan['queued'] = 0;

        return $plan;
    }
    $offer = (string) ($plan['offer'] ?? '');
    flow_inkorg_relabel_offer_stamp($loaded['msg'], $offer);
    $fresh = flow_inkorg_relabel_offer_load((string) ($plan['thread'] ?? '')) ?? $loaded;
    try {
        flow_lead_process($fresh['thread'], true);
    } catch (Throwable $e) {
        flow_auto_note((string) ($plan['thread'] ?? ''), 'Leadhantering misslyckades: ' . $e->getMessage());
    }
    $queued = flow_inbox_queue_quote([
        'thread' => (string) ($plan['thread'] ?? ''),
        'thread_id' => (string) ($plan['thread'] ?? ''),
        'confirm' => 1,
    ]);
    $plan['queued'] = !empty($queued['ok']) ? 1 : 0;
    $plan['already'] = (int) ($queued['already'] ?? 0);
    if (empty($queued['ok'])) {
        $plan['quote'] = 0;
        $plan['reason'] = (string) ($queued['error'] ?? 'köade inte');
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('offert', 'relabel offert köade inte: ' . (string) ($queued['error'] ?? ''));
        }

        return $plan;
    }
    $rowOffer = '';
    $threadKey = (string) ($plan['thread'] ?? '');
    flow_inbox_quote_queue_update(static function (array $all) use ($threadKey, $offer, $queued, &$rowOffer): ?array {
        $row = $all[$threadKey] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $rowOffer = (string) ($row['product'] ?? '');
        if ((int) ($queued['already'] ?? 0) !== 0) {
            return null;
        }
        $row['product'] = $offer;
        $row['idem'] = flow_inkorg_relabel_offer_idem_key($threadKey, $offer);
        $all[$threadKey] = $row;
        $rowOffer = $offer;

        return $all;
    });
    if ($rowOffer === '' || $rowOffer === $offer) {
        flow_inkorg_relabel_offer_idem_remember((string) ($plan['thread'] ?? ''), $offer);
    }
    // Samma worker som klassningens kö: reason klassning gör att tick skickar med automatikens spärrar.
    if ((int) ($plan['already'] ?? 0) === 0 && $rowOffer === $offer && function_exists('flow_quote_outbox_mark')) {
        flow_quote_outbox_mark(flow_inkorg_relabel_offer_idem_key($threadKey, $offer), 'pending', 0, 0, 'klassning');
    }
    // Operatörens relabel är den manuella åtgärden. Flaggan ska inte stoppa tickens utskick av den här raden.
    if ($threadKey !== '' && function_exists('flow_auto_quote_manual_clear')) {
        flow_auto_quote_manual_clear($threadKey);
    }

    return $plan;
}

/**
 * inbox.relabel_offer_preview. Bara läsning. quote, template, seller, reason.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_relabel_offer_preview(array $in): array
{
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? $in['id'] ?? ''));
    $plan = flow_inkorg_relabel_offer_plan($tid);

    return [
        'ok' => !empty($plan['ok']),
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'quote' => (int) ($plan['quote'] ?? 0),
        'template' => (string) ($plan['template'] ?? ''),
        'seller' => (string) ($plan['seller'] ?? ''),
        'reason' => (string) ($plan['reason'] ?? ''),
        'offer' => (string) ($plan['offer'] ?? ''),
        'auto_skip' => (string) ($plan['auto_skip'] ?? ''),
        'thread' => (string) ($plan['thread'] ?? $tid),
        'error' => !empty($plan['ok']) ? '' : 'not_found',
    ];
}

/**
 * inbox.relabel_offer_queue. En namngiven tråd som redan är Ny lead.
 * dry=1 visar planen. dry=0 köar och skriver idempotensnyckeln när raden är läst tillbaka.
 * Ingen leadhantering, inget utskick, ingen stängning och ingen granskningsetikett.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_relabel_offer_queue(array $in): array
{
    $empty = [
        'ok' => false,
        'error' => 'one_thread',
        'dry' => 1,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'queued' => 0,
        'quote' => 0,
        'template' => '',
        'seller' => '',
        'reason' => '',
        'thread' => '',
        'reopen' => 0,
    ];
    foreach (['threads', 'ids', 'thread_ids', 'list', 'batch'] as $key) {
        if (array_key_exists($key, $in)) {
            return $empty;
        }
    }
    if (!array_key_exists('thread_id', $in) || is_array($in['thread_id'])) {
        return $empty;
    }
    $tid = trim((string) $in['thread_id']);
    if ($tid === '' || str_contains($tid, ',')) {
        return $empty;
    }
    $dryIn = $in['dry'] ?? 1;
    $dry = !($dryIn === 0 || $dryIn === '0' || $dryIn === false || $dryIn === 0.0);
    if ($dry) {
        $plan = flow_inkorg_relabel_offer_plan($tid, true);

        return [
            'ok' => !empty($plan['ok']),
            'error' => !empty($plan['ok']) ? '' : 'not_found',
            'dry' => 1,
            'read_only' => true,
            'sent' => 0,
            'would_send' => false,
            'queued' => 0,
            'quote' => (int) ($plan['quote'] ?? 0),
            'template' => (string) ($plan['template'] ?? ''),
            'seller' => (string) ($plan['seller'] ?? ''),
            'reason' => (string) ($plan['reason'] ?? ''),
            'thread' => (string) ($plan['thread'] ?? $tid),
        ];
    }
    $plan = flow_inkorg_relabel_offer_enqueue($tid);
    $failed = empty($plan['ok']);
    $err = '';
    if ($failed) {
        $err = trim((string) ($plan['error'] ?? ''));
        if ($err === '') {
            $err = 'not_found';
        }
    }

    return [
        'ok' => !$failed,
        'error' => $err,
        'dry' => 0,
        'read_only' => false,
        'sent' => 0,
        'would_send' => false,
        'queued' => (int) ($plan['queued'] ?? 0),
        'quote' => (int) ($plan['quote'] ?? 0),
        'template' => (string) ($plan['template'] ?? ''),
        'seller' => (string) ($plan['seller'] ?? ''),
        'reason' => (string) ($plan['reason'] ?? ''),
        'thread' => (string) ($plan['thread'] ?? $tid),
    ];
}

/**
 * dry=0 för en namngiven tråd. Kön skrivs först.
 * Idempotensnyckeln skrivs bara när raden finns kvar efter omläsning.
 * Leadhantering, adressuppslag, SMS och utskick lämnas till den vanliga tömningen.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_relabel_offer_enqueue(string $tid): array
{
    $plan = flow_inkorg_relabel_offer_plan($tid, true);
    $plan['queued'] = 0;
    $plan['sent'] = 0;
    if ((string) ($plan['kind'] ?? '') !== 'queue') {
        return $plan;
    }
    $offer = (string) ($plan['offer'] ?? '');
    $threadId = (string) ($plan['thread'] ?? $tid);
    try {
        $queued = flow_inbox_queue_quote([
            'thread' => $threadId,
            'thread_id' => $threadId,
            'confirm' => 1,
        ]);
        if (empty($queued['ok'])) {
            throw new RuntimeException((string) ($queued['error'] ?? 'köade inte'));
        }
        $seen = false;
        flow_inbox_quote_queue_update(static function (array $all) use ($threadId, $offer, $queued, &$seen): ?array {
            $row = $all[$threadId] ?? null;
            if (!is_array($row)) {
                return null;
            }
            $seen = true;
            if ((int) ($queued['already'] ?? 0) !== 0) {
                return null;
            }
            $row['product'] = $offer;
            $row['idem'] = flow_inkorg_relabel_offer_idem_key($threadId, $offer);
            $all[$threadId] = $row;

            return $all;
        });
        if (!$seen) {
            throw new RuntimeException('köade inte');
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $fresh = flow_inbox_quote_queue_load();
        if (!isset($fresh[$threadId]) || !is_array($fresh[$threadId])) {
            throw new RuntimeException('köade inte');
        }
    } catch (Throwable $e) {
        unset($e, $GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);
        $plan['ok'] = false;
        $plan['error'] = 'köade inte';
        $plan['quote'] = 0;
        $plan['queued'] = 0;
        $plan['reason'] = 'köade inte';

        return $plan;
    }
    flow_inkorg_relabel_offer_idem_remember($threadId, $offer);
    $loaded = flow_inkorg_relabel_offer_load($threadId);
    if (is_array($loaded)) {
        flow_inkorg_relabel_offer_stamp($loaded['msg'], $offer);
    }
    $plan['queued'] = 1;

    return $plan;
}

/**
 * Fält som får lämna kön. Bara produktnyckel, säljarnamn och mall-id.
 * Adress, kundnamn och mejltext tas bort.
 *
 * @param array<string, mixed> $thread
 * @return array{product:string,seller:string,template:string}
 */
function flow_inbox_queue_public_meta(array $thread): array
{
    $empty = ['product' => '', 'seller' => '', 'template' => ''];
    if (!empty($thread['deleted'])) {
        return $empty;
    }
    try {
        $msg = function_exists('flow_quote_chain_thread_message') ? flow_quote_chain_thread_message($thread) : [];
        $identity = flow_quote_chain_send_identity($thread, is_array($msg) ? $msg : []);
    } catch (Throwable $e) {
        unset($e);

        return $empty;
    }
    $product = (string) ($identity['offer'] ?? '');
    if (!function_exists('flow_auto_offer_is') || !flow_auto_offer_is($product)) {
        $product = '';
    }
    $template = (string) ($identity['template'] ?? '');
    if (preg_match('/^offert-[a-z0-9+]+-(?:hq|branch)(?:-[a-z]+)?$/', $template) !== 1) {
        $template = '';
    }

    return [
        'product' => $product,
        'seller' => flow_inbox_queue_seller_name((string) ($identity['seller'] ?? '')),
        'template' => $template,
    ];
}

/** Säljarnamn från personlistan. En adress blir namnet, aldrig adressen själv. */
function flow_inbox_queue_seller_name(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || !function_exists('flow_gp_staff_emails')) {
        return '';
    }
    $email = str_contains($raw, '@') ? mb_strtolower($raw) : '';
    foreach (flow_gp_staff_emails() as $addr => $info) {
        if (!is_array($info)) {
            continue;
        }
        $name = trim((string) ($info['name'] ?? ''));
        if ($name === '' || str_contains($name, '@')) {
            continue;
        }
        if ($email !== '' && $email === mb_strtolower((string) $addr)) {
            return $name;
        }
        if ($email === '' && $name === $raw) {
            return $name;
        }
    }

    return '';
}

/**
 * @param array<string, mixed> $row
 * @return array{thread_id:string,queued_at:string,product:string,seller:string,template:string}
 */
function flow_inbox_queue_public_row(string $tid, array $row): array
{
    $at = (int) ($row['at'] ?? 0);
    $queuedAt = '';
    if ($at > 0) {
        $queuedAt = (new DateTimeImmutable('@' . $at))
            ->setTimezone(new DateTimeZone('Europe/Stockholm'))
            ->format('c');
    }
    $meta = ['product' => '', 'seller' => '', 'template' => ''];
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($thread)) {
        $meta = flow_inbox_queue_public_meta($thread);
    }

    return [
        'thread_id' => $tid,
        'queued_at' => $queuedAt,
        'product' => $meta['product'],
        'seller' => $meta['seller'],
        'template' => $meta['template'],
    ];
}

/**
 * inbox.queue_list. Läser offertkön (SQL). Skriver inte kön och skickar inget.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_queue_list(array $in = []): array
{
    unset($in);
    $all = flow_inbox_quote_queue_load();
    $items = [];
    foreach ($all as $tid => $row) {
        if (!is_string($tid) && !is_int($tid)) {
            continue;
        }
        $items[] = flow_inbox_queue_public_row((string) $tid, is_array($row) ? $row : []);
    }

    return [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'count' => count($items),
        'items' => $items,
    ];
}

/**
 * inbox.thread_send_log. Bara läsning. Tid, mall och status för en tråd.
 * Ingen adress, inget jobb och ingen hash.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_thread_send_log(array $in): array
{
    $empty = [
        'ok' => false,
        'error' => 'one_thread',
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'thread' => '',
        'rows' => [],
    ];
    foreach (['threads', 'ids', 'thread_ids', 'list', 'batch'] as $key) {
        if (array_key_exists($key, $in)) {
            return $empty;
        }
    }
    if (!array_key_exists('thread_id', $in) || is_array($in['thread_id'])) {
        return $empty;
    }
    $tid = trim((string) $in['thread_id']);
    if ($tid === '' || str_contains($tid, ',') || str_contains($tid, '@')) {
        return $empty;
    }
    $rows = [];
    foreach (flow_inkorg_thread_send_log_sent($tid) as $row) {
        $rows[] = $row;
    }
    foreach (flow_inkorg_thread_send_log_guard($tid) as $row) {
        $rows[] = $row;
    }
    $queued = flow_inkorg_thread_send_log_queue($tid);
    if ($queued !== null) {
        $rows[] = $queued;
    }
    if (function_exists('flow_mail_queue_thread_rows')) {
        foreach (flow_mail_queue_thread_rows($tid) as $mq) {
            $rows[] = flow_inkorg_thread_send_log_row('mail_queue', (string) $mq['time'], (string) $mq['type'], (string) $mq['status']);
        }
    }

    return [
        'ok' => true,
        'error' => '',
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'thread' => $tid,
        'rows' => $rows,
    ];
}

/** @return list<array{source:string,time:string,template:string,status:string}> */
function flow_inkorg_thread_send_log_sent(string $tid): array
{
    $out = [];
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable $e) {
        unset($e);
        $store = null;
    }
    if (!$store instanceof FlowPdoStore || !function_exists('flow_ensure_inbox_sent')) {
        return $out;
    }
    $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
    $pdo = $store->pdo();
    flow_ensure_inbox_sent($pdo, $driver);
    foreach (InboxRestRepository::sentRowsForThread($pdo, $tid) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = flow_inkorg_thread_send_log_row(
            'sent_log',
            (string) ($row['created_at'] ?? ''),
            (string) ($row['kind'] ?? ''),
            (string) ($row['outcome'] ?? '')
        );
    }

    return $out;
}

/** @return list<array{source:string,time:string,template:string,status:string}> */
function flow_inkorg_thread_send_log_guard(string $tid): array
{
    $out = [];
    if (!function_exists('flow_send_guard_pdo') || !function_exists('flow_send_guard_ensure')) {
        return $out;
    }
    $pdo = flow_send_guard_pdo();
    if (!$pdo instanceof PDO) {
        return $out;
    }
    try {
        flow_send_guard_ensure($pdo);
        $stmt = $pdo->prepare('SELECT template, status, created_at, job FROM send_queue WHERE tenant_id = ? ORDER BY id ASC');
        $fetched = $stmt->execute([flow_tenant_param()]) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        unset($e);

        return $out;
    }
    foreach ($fetched as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (flow_inkorg_thread_send_log_job_thread((string) ($row['job'] ?? '')) !== $tid) {
            continue;
        }
        $out[] = flow_inkorg_thread_send_log_row(
            'send_guard',
            (string) ($row['created_at'] ?? ''),
            (string) ($row['template'] ?? ''),
            (string) ($row['status'] ?? '')
        );
    }

    return $out;
}

function flow_inkorg_thread_send_log_job_thread(string $encoded): string
{
    $raw = base64_decode($encoded, true);
    if (!is_string($raw) || $raw === '') {
        return '';
    }
    $job = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($job)) {
        return '';
    }
    $walk = static function (array $node) use (&$walk): string {
        $tid = trim((string) ($node['thread_id'] ?? ''));
        if ($tid !== '' && !str_contains($tid, '@')) {
            return $tid;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $found = $walk($child);
                if ($found !== '') {
                    return $found;
                }
            }
        }

        return '';
    };

    return $walk($job);
}

/** @return array{source:string,time:string,template:string,status:string}|null */
function flow_inkorg_thread_send_log_queue(string $tid): ?array
{
    $all = flow_inbox_quote_queue_load();
    $row = $all[$tid] ?? null;
    if (!is_array($row)) {
        return null;
    }
    $at = (int) ($row['at'] ?? 0);
    $time = '';
    if ($at > 0) {
        $time = (new DateTimeImmutable('@' . $at))
            ->setTimezone(new DateTimeZone('Europe/Stockholm'))
            ->format('c');
    }
    $template = '';
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($thread)) {
        $template = (string) (flow_inbox_queue_public_meta($thread)['template'] ?? '');
    }
    if ($template === '') {
        $template = (string) ($row['product'] ?? '');
    }

    return flow_inkorg_thread_send_log_row('queue', $time, $template, 'queued');
}

/** @return array{source:string,time:string,template:string,status:string} */
function flow_inkorg_thread_send_log_row(string $source, string $time, string $template, string $status): array
{
    $clean = static function (string $value): string {
        $value = trim($value);
        if ($value === '' || str_contains($value, '@')) {
            return '';
        }

        return mb_substr($value, 0, 64);
    };

    return [
        'source' => $clean($source),
        'time' => $clean($time),
        'template' => $clean($template),
        'status' => $clean($status),
    ];
}

/**
 * inbox.queue_remove. confirm=1 krävs. dry=1 är standard.
 * dry=0 tar bort en rad utan att skicka och antecknar det på ärendet.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_queue_remove(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $confirm = $in['confirm'] ?? null;
    $base = ['dry' => $dry ? 1 : 0, 'removed' => 0, 'sent' => 0, 'would_send' => false];
    if ($confirm !== 1 && $confirm !== '1' && $confirm !== true) {
        return ['ok' => false, 'error' => 'confirm=1 krävs'] + $base;
    }
    $tid = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    if ($tid === '') {
        return ['ok' => false, 'error' => 'thread saknas'] + $base;
    }
    $snapshot = null;
    flow_inbox_quote_queue_update(static function (array $all) use ($tid, $dry, &$snapshot): ?array {
        if (!array_key_exists($tid, $all)) {
            return null;
        }
        $snapshot = is_array($all[$tid]) ? $all[$tid] : [];
        if ($dry) {
            return null;
        }
        unset($all[$tid]);

        return $all;
    });
    if (!is_array($snapshot)) {
        return ['ok' => false, 'error' => 'not_found', 'thread' => $tid] + $base;
    }
    $public = flow_inbox_queue_public_row($tid, $snapshot);
    if ($dry) {
        return ['ok' => true, 'would_remove' => 1, 'thread' => $tid, 'logged' => 0] + $public + $base;
    }
    $logged = flow_inbox_queue_remove_log($tid) ? 1 : 0;

    return ['ok' => true, 'would_remove' => 0, 'thread' => $tid, 'logged' => $logged, 'removed' => 1] + $public + $base;
}

/** Anteckning på ärendet. Ingen adress och ingen kundtext. Kön är redan borttagen. */
function flow_inbox_queue_remove_log(string $tid): bool
{
    $text = 'Borttagen från offertkön via hook. Inget skickades.';
    if ($tid === '' || !function_exists('flow_inkorg_add_draft')) {
        return false;
    }
    try {
        $note = flow_inkorg_add_draft($tid, ['kind' => 'note', 'body' => $text], 'Hook', 'queue-remove');
    } catch (Throwable $e) {
        unset($e);

        return false;
    }

    return is_array($note) && trim((string) ($note['body'] ?? '')) === $text;
}

/** Tid per utskick i drainen på webben. Räknas om för varje rad. */
function flow_quote_drain_row_seconds(): int
{
    return 120;
}

/**
 * Cron tar kön. Webbens 30 s gäller inte. Samma send_quote, samma spärr.
 *
 * @return array{ok:bool,ran:int,sent:int,skipped?:string}
 */
function flow_quote_send_http_uncertain(array $r): bool
{
    if (flow_quote_drain_tick_curl_limits() === null) {
        return false;
    }
    $err = (string) ($r['curl_error'] ?? '');
    if ($err === 'quote drain' || $err === 'quote budget') {
        return false;
    }
    if ((int) ($r['code'] ?? 0) >= 400) {
        return false;
    }

    return !empty($r['transport']) || (int) ($r['code'] ?? 0) === 0;
}

function flow_quote_send_result_uncertain(array $sent): bool
{
    if (flow_quote_drain_tick_curl_limits() === null) {
        return false;
    }
    if (!empty($sent['ok']) || !empty($sent['queued']) || !empty($sent['__hold'])) {
        return false;
    }
    if (empty($sent['uncertain'])) {
        return false;
    }
    $err = (string) ($sent['error'] ?? $sent['curl_error'] ?? '');
    if ($err === 'quote drain' || $err === 'quote budget') {
        return false;
    }

    return true;
}

/**
 * Träff i databasens källor ger true. Annars null: utan Graph-Skickat bevisar ingen träff inte att mejlet inte gick,
 * så ett osäkert utskick skickas aldrig om automatiskt.
 *
 * @param array<string, array<string, mixed>> $sources
 */
function flow_quote_drain_sent_sources_verdict(array $sources): ?bool
{
    foreach ($sources as $row) {
        if (is_array($row) && !empty($row['hit'])) {
            return true;
        }
    }

    return null;
}

/** @param array<string, mixed> $thread */
function flow_quote_drain_fresh_sent_verdict(array $thread, string $rcpt, string $offer): ?bool
{
    flow_quote_drain_running_step('sent_check');
    try {
        return flow_quote_drain_sent_sources_verdict(flow_auto_quote_sent_sources($thread, $rcpt, true, false, $offer));
    } catch (Throwable) {
        return null;
    }
}

/** @param array<string, mixed> $sent */
function flow_quote_send_uncertain_decision(array $sent, callable $fresh): string
{
    if (!flow_quote_send_result_uncertain($sent)) {
        return 'send';
    }
    try {
        $verdict = $fresh();
    } catch (Throwable) {
        return 'send';
    }
    if ($verdict === true) {
        return 'sent';
    }
    if ($verdict === null) {
        return 'send';
    }

    return 'hold';
}

function flow_quote_drain_uncertain_before_send(string $tid, string $product): string
{
    $reason = function_exists('flow_quote_outbox_claim_reason') ? flow_quote_outbox_claim_reason() : '';
    if (!flow_quote_drain_ambiguous_claim($reason)) {
        return '';
    }
    // curl 6/7: anropet startade aldrig, inget kan ha gått iväg. Vanligt nytt försök.
    if (function_exists('flow_auto_quote_send_fault_kind') && flow_auto_quote_send_fault_kind(['error' => $reason]) === 'never') {
        return '';
    }
    // Osäker leverans skickas aldrig om automatiskt: träff i databasen avslutar raden, annars väntar den på en människa.
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($thread)) {
        $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
        $msg = is_array($msg) ? $msg : [];
        $rcpt = '';
        if (function_exists('flow_lead_customer')) {
            $cust = flow_lead_customer($msg);
            $rcpt = mb_strtolower(trim((string) (is_array($cust) ? ($cust['email'] ?? '') : '')));
        }
        if ($rcpt === '') {
            $rcpt = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        }
        if (flow_quote_drain_fresh_sent_verdict($thread, $rcpt, $product) === true) {
            return 'sent';
        }
    }
    if (function_exists('flow_quote_offer_already_out') && flow_quote_offer_already_out($tid, $product)) {
        return 'sent';
    }

    return 'hold';
}

function flow_quote_drain_force_trust(bool $on): void
{
    if (function_exists('flow_offer_force_trust')) {
        flow_offer_force_trust($on);
    }
}

function flow_inbox_queue_quote_drain(int $limit = 5, ?float $deadline = null): array
{
    if (array_key_exists('_FLOW_TICK_DRAIN_LIMIT', $GLOBALS)) {
        $limit = max(1, (int) $GLOBALS['_FLOW_TICK_DRAIN_LIMIT']);
        unset($GLOBALS['_FLOW_TICK_DRAIN_LIMIT']);
    }
    if (array_key_exists('_FLOW_TICK_DRAIN_DEADLINE', $GLOBALS)) {
        $deadline = (float) $GLOBALS['_FLOW_TICK_DRAIN_DEADLINE'];
        unset($GLOBALS['_FLOW_TICK_DRAIN_DEADLINE']);
    }
    if (flow_auto_llm_is_web_request() && empty($GLOBALS['_FLOW_TICK'])) {
        return ['ok' => true, 'ran' => 0, 'sent' => 0, 'count' => 0, 'skipped' => 'web'];
    }
    // Befintlig testkrok får simulera cron. Utan den stannar test, demo och isolering här.
    // Tick och en tvingad kö-rad får tömma i ett testskript. Isolering och demo stannar alltid.
    $drainHook = isset($GLOBALS['_FLOW_QUOTE_DRAIN_SEND']) && is_callable($GLOBALS['_FLOW_QUOTE_DRAIN_SEND']);
    if (!$drainHook && function_exists('flow_quote_transport_halt') && flow_quote_transport_halt()) {
        $hard = (function_exists('flow_isolation_active') && flow_isolation_active())
            || getenv('FLOW_ISOLATION') === '1';
        $tickRun = !empty($GLOBALS['_FLOW_TICK']);
        $forced = false;
        if (!$hard && !$tickRun && function_exists('flow_quote_outbox_due') && function_exists('flow_quote_outbox_force_now')) {
            foreach (flow_quote_outbox_due(max(1, $limit)) as $peek) {
                if (!is_array($peek)) {
                    continue;
                }
                $idemPeek = (string) ($peek['idem'] ?? '');
                if ($idemPeek !== '' && !empty(flow_quote_outbox_force_now($idemPeek)['on'])) {
                    $forced = true;
                    break;
                }
            }
        }
        if ($hard || (!$tickRun && !$forced)) {
            return ['ok' => true, 'ran' => 0, 'sent' => 0, 'count' => 0, 'skipped' => 'av'];
        }
    }
    $drainStart = microtime(true); // prep_ms räknas från städningen före första raden
    if (function_exists('flow_quote_outbox_release_dead_sending')) {
        flow_quote_outbox_release_dead_sending();
    }
    if (function_exists('flow_quote_outbox_hold_repeated_aborts')) {
        flow_quote_outbox_hold_repeated_aborts();
    }
    // Offertko: städningen (väntande rader, larm) tar tid som xAI behöver (16 s kvar för 8 s curl). Den körs efter raderna,
    // om tid finns. Ticken har ingen xAI-spärr och städar före som förut.
    $ownJob = flow_quote_drain_own_job();
    $housekeeping = static function (): void {
        if (isset($GLOBALS['_FLOW_QUOTE_DRAIN_HOUSEKEEPING']) && is_callable($GLOBALS['_FLOW_QUOTE_DRAIN_HOUSEKEEPING'])) {
            ($GLOBALS['_FLOW_QUOTE_DRAIN_HOUSEKEEPING'])(); // testkrok: syns i ordningen mot utskicket
        }
        if (function_exists('flow_quote_outbox_reconcile_waiting')) {
            flow_quote_outbox_reconcile_waiting();
        }
        if (function_exists('flow_quote_outbox_alert_stuck')) {
            flow_quote_outbox_alert_stuck();
        }
    };
    if (!$ownJob) {
        $housekeeping();
    }
    $prepMs = null;
    // Claimad rad får inte bli kvar i sending om processen dör mitt i utskicket.
    if (function_exists('flow_quote_outbox_inflight_arm')) {
        flow_quote_outbox_inflight_arm();
    }
    unset($GLOBALS['_FLOW_AUTO_QUOTE_BUDGET_START']);
    $prevDrainDeadline = $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] ?? null;
    if ($deadline !== null) {
        $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $deadline;
    }
    $limit = max(1, $limit);
    // Några extra kandidater: förlorar en rad claimen (annan körning) tas nästa i stället för att luckan går förlorad.
    $due = function_exists('flow_quote_outbox_due') ? flow_quote_outbox_due($limit + 4) : [];
    // Tom kö i det egna jobbet: släpp tillbaka hållna rader, och ta dem i samma körning.
    if ($due === [] && $ownJob && function_exists('flow_quote_outbox_requeue_held') && flow_quote_outbox_requeue_held() > 0) {
        $due = flow_quote_outbox_due($limit + 4);
    }
    $ran = 0;
    $sent = 0;
    $skipped = '';
    foreach ($due as $row) {
        if ($ran >= $limit) {
            break;
        }
        // Under minimum claimas inget: raden förbrukar inget försök och får ingen meningslös timeout.
        if ($deadline !== null && ($deadline - microtime(true)) < flow_quote_drain_min_claim_sec()) {
            $skipped = 'tidsgrans';
            break;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        $product = (string) ($row['product'] ?? '');
        $idem = (string) ($row['idem'] ?? '');
        if ($tid === '') {
            continue;
        }
        $prepMs ??= (int) round((microtime(true) - $drainStart) * 1000);
        $forceRow = function_exists('flow_quote_outbox_force_now')
            ? flow_quote_outbox_force_now($idem)
            : ['on' => false, 'reason' => ''];
        if (!function_exists('flow_quote_outbox_claim') || !flow_quote_outbox_claim($idem)) {
            continue;
        }
        $ran++;
        $prev = function_exists('flow_quote_outbox_claim_prev') ? flow_quote_outbox_claim_prev() : '';
        if (function_exists('flow_quote_outbox_inflight_add')) {
            flow_quote_outbox_inflight_add($idem, $tid, $product);
        }
        flow_quote_drain_row_begin();
        unset($GLOBALS['_FLOW_AUTO_QUOTE_BUDGET_START']);
        // Tick sätter set_time_limit till sista deljobbets tak (branch 5 s) och drainen körs efter det.
        // Utskicket hann inte klart, processen dog och shutdown markerade raden aborted.
        if (flow_auto_llm_is_web_request()) {
            @set_time_limit(flow_quote_drain_row_seconds());
        }
        // Grok-osäkerhet släpps bara när manual_send är 1.
        // Läs raden efter claim. Listan från due kan vara äldre än en ånger.
        // Kastar läsningen hamnar raden i finally, inte kvar i sending.
        $manual = false;
        $res = [];
        $failed = false;
        $closed = false;
        try {
            try {
                $manual = function_exists('flow_quote_outbox_manual_now')
                    && flow_quote_outbox_manual_now($idem) === 1;
                if ($manual && function_exists('flow_quote_outbox_ctx_begin')) {
                    flow_quote_outbox_ctx_begin();
                }
                // Rad som inte är manuell hoppas när auto_quote_manual är satt.
                // manual_send, operator_send och force räknas som manuella. operator_send släpper inte Grok.
                $manualStop = '';
                $operator = function_exists('flow_quote_outbox_operator_now')
                    && flow_quote_outbox_operator_now($idem) === 1;
                if (!$manual && !$operator && empty($forceRow['on'])) {
                    $manualStop = flow_auto_quote_manual_stop_why($tid);
                    if ($manualStop !== '' && function_exists('flow_auto_sent_hold_reason_is') && flow_auto_sent_hold_reason_is($manualStop)) {
                        $heldThread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
                        $undo = [];
                        $plan = flow_auto_sent_hold_apply(is_array($heldThread) ? $heldThread : ['id' => $tid], true, false, $undo);
                        if ($undo !== [] && function_exists('flow_auto_sent_hold_undo_save')) {
                            flow_auto_sent_hold_undo_save($undo);
                        }
                        if (($plan['action'] ?? '') === 'clear' || ($plan['action'] ?? '') === 'already') {
                            $manualStop = '';
                        }
                    }
                }
                flow_quote_drain_pre_mark('start');
                // Utgånget sending som redan gått ut avslutas utan nytt mejl.
                if (empty($forceRow['on'])
                    && function_exists('flow_quote_outbox_reclaim_done')
                    && flow_quote_outbox_reclaim_done($tid, $product, $idem, $prev)) {
                    $closed = true;
                } elseif ($manualStop !== '') {
                    $closed = true;
                    if (function_exists('flow_quote_outbox_finalize')) {
                        // Slutligt hopp. Inget fel: öppna inte ärendet och skriv ingen larmanteckning.
                        flow_quote_outbox_finalize($tid, $product, $idem, 'skipped', $manualStop, false);
                    }
                    if (function_exists('flow_quote_outbox_inflight_clear')) {
                        flow_quote_outbox_inflight_clear($idem);
                    }
                } else {
                    flow_quote_drain_pre_mark('reclaim');
                    $blocked = function_exists('flow_quote_outbox_product_blocked')
                        ? flow_quote_outbox_product_blocked($tid, $product)
                        : '';
                    $uncertain = function_exists('flow_quote_drain_uncertain_before_send')
                        ? flow_quote_drain_uncertain_before_send($tid, $product)
                        : '';
                    flow_quote_drain_pre_mark('kontroll');
                    if ($blocked !== '') {
                        $res = ['ok' => false, 'sent' => 0, 'action' => 'skip', 'why' => $blocked];
                    } elseif ($uncertain === 'sent') {
                        $closed = true;
                        if (function_exists('flow_quote_outbox_finalize')) {
                            flow_quote_outbox_finalize($tid, $product, $idem, 'sent', 'already_out');
                        }
                    } elseif ((function_exists('flow_quote_outbox_transport_landed') && flow_quote_outbox_transport_landed($idem))
                        || (function_exists('flow_quote_outbox_idem_row')
                            && is_array($sentUncertainRow = flow_quote_outbox_idem_row($idem))
                            && (string) ($sentUncertainRow['reason'] ?? '') === 'sent_uncertain')) {
                        $closed = true;
                        if (function_exists('flow_quote_outbox_close_landed')) {
                            flow_quote_outbox_close_landed($tid, $product, $idem);
                        }
                    } elseif (function_exists('flow_quote_outbox_transport_exhausted')
                        && function_exists('flow_quote_outbox_attempts')
                        && flow_quote_outbox_transport_exhausted($tid, $product, flow_quote_outbox_attempts($idem), flow_quote_outbox_claim_reason())) {
                        $closed = true;
                        if (function_exists('flow_quote_outbox_transport_giveup')) {
                            flow_quote_outbox_transport_giveup($idem, $tid, $product, flow_quote_outbox_attempts($idem), flow_quote_outbox_claim_reason());
                        }
                    } elseif ($uncertain === 'hold') {
                        $res = ['ok' => false, 'sent' => 0, 'action' => 'hold', 'why' => 'osäker leverans', 'uncertain_hold' => 1];
                    } elseif ($deadline !== null && ($deadline - microtime(true)) < 1.0) {
                        flow_quote_drain_mark('gate');
                        $res = ['ok' => false, 'sent' => 0, 'action' => 'retry', 'why' => 'tidsgrans'];
                    } elseif (isset($GLOBALS['_FLOW_QUOTE_DRAIN_SEND']) && is_callable($GLOBALS['_FLOW_QUOTE_DRAIN_SEND'])) {
                        flow_quote_drain_running_step('graph_send');
                        $res = ($GLOBALS['_FLOW_QUOTE_DRAIN_SEND'])($tid, $product);
                    } elseif (function_exists('flow_quote_outbox_claim_reason')
                        // Ett nytt försök på en automatisk rad (efter tidsgrans, eller efter osäker leverans där Skickat-kontrollen
                        // ovan sa nej) är samma automatiska utskick: produktfönstret och taket per adress gäller, inte de manuella
                        // spärrarna. Rader som en människa köat (operator_send, manual_send) går som förut.
                        && (flow_quote_outbox_claim_reason() === 'klassning'
                            // Tidsgrans bara när senaste köhändelsen visar att försöket stannade före utskicket. En rad som
                            // släppts ur sending av en annan körning (tidsgrans utan märken) går den manuella vägen, där oläst Skickat håller.
                            || (!$operator && ((flow_quote_outbox_tidsgrans_reason(flow_quote_outbox_claim_reason())
                                    && flow_quote_outbox_last_event_presend((string) $tid, $product))
                                || flow_quote_drain_ambiguous_claim(flow_quote_outbox_claim_reason()))))
                        && !$manual) {
                        $sendIn = function_exists('flow_quote_outbox_apply_force')
                            ? flow_quote_outbox_apply_force(flow_quote_outbox_send_input((string) $tid, $product), $forceRow)
                            : flow_quote_outbox_send_input((string) $tid, $product);
                        unset($sendIn['product'], $sendIn['force_product']);
                        $sendIn['automatic'] = 1;
                        $res = flow_auto_send_quote($sendIn);
                    } elseif (!empty($forceRow['on']) && function_exists('flow_quote_outbox_apply_force')) {
                        flow_quote_drain_force_trust(true);
                        $res = flow_auto_send_quote(flow_quote_outbox_apply_force(flow_quote_outbox_send_input((string) $tid, $product), $forceRow));
                    } else {
                        $res = flow_auto_send_quote(flow_quote_outbox_send_input((string) $tid, $product));
                    }
                }
            } catch (Throwable) {
                $failed = true;
                $res = ['action' => 'retry', 'why' => 'throw'];
            } finally {
                if (!empty($forceRow['on'])) {
                    flow_quote_drain_force_trust(false);
                }
                if ($manual && function_exists('flow_quote_outbox_ctx_end')) {
                    flow_quote_outbox_ctx_end();
                }
            }
            if (!$closed) {
                if (!is_array($res)) {
                    $res = ['action' => 'retry', 'why' => 'empty'];
                }
                $class = 'retry';
                if ($failed) {
                    if (function_exists('flow_quote_outbox_after_send')) {
                        flow_quote_outbox_after_send($tid, $product, $idem, $res, true);
                    }
                } else {
                    $class = function_exists('flow_quote_drain_class')
                        ? flow_quote_drain_class($res, (int) ($row['attempts'] ?? 0))
                        : 'retry';
                    if (function_exists('flow_quote_outbox_after_send')) {
                        flow_quote_outbox_after_send($tid, $product, $idem, $res, false, $class);
                    }
                }
                if (!$failed && $class === 'sent') {
                    $sent++;
                }
            }
        } finally {
            if (function_exists('flow_quote_outbox_inflight_abort')) {
                flow_quote_outbox_inflight_abort();
            }
            flow_quote_drain_row_clear();
        }
    }
    if ($ownJob && ($deadline === null || ($deadline - microtime(true)) >= 2.0)) {
        try {
            $housekeeping();
        } catch (Throwable) {
        }
    }
    if ($deadline !== null) {
        if ($prevDrainDeadline === null) {
            unset($GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE']);
        } else {
            $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $prevDrainDeadline;
        }
    }
    $out = ['ok' => true, 'ran' => $ran, 'sent' => $sent, 'count' => $ran];
    if ($prepMs !== null) {
        $out['prep_ms'] = $prepMs; // tid i kön före första claim (spårning: xAI kräver 16 s kvar)
    }
    if ($skipped !== '') {
        $out['skipped'] = $skipped;
    }

    return $out;
}
