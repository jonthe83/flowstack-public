<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, lead-kroken, bakfyllning, fastnade ärenden, omsändning och granskningslista.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Hook: inbox.leads. dry=1 (standard) läser bara. dry=0 får skriva.
 * Utan since listas alla öppna leads. since är en ISO-tid, limit ett tak.
 */
function flow_lead_hook(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $hasSince = array_key_exists('since', $in) && trim((string) $in['since']) !== '';
    $since = 0;
    if ($hasSince) {
        $since = strtotime((string) $in['since']) ?: 0;
        if ($since <= 0) {
            return ['ok' => false, 'error' => 'ogiltigt since'];
        }
    }
    $limit = 0;
    if (array_key_exists('limit', $in) && $in['limit'] !== '' && $in['limit'] !== null) {
        $limit = max(1, min(500, (int) $in['limit']));
    }
    $only = (string) ($in['thread'] ?? '');
    $rows = [];
    foreach (flow_inkorg_threads() as $t) {
        if ($only !== '' && $t['id'] !== $only) {
            continue;
        }
        $first = (array) $t['first'];
        $at = strtotime((string) (($first['date'] ?? '') ?: ($first['received_at'] ?? ''))) ?: 0;
        if ($only === '' && $hasSince && $at > 0 && $at < $since) {
            continue;
        }
        if ($only === '' && $t['status'] === 'closed') {
            continue;
        }
        $r = flow_lead_process($t, !$dry);
        if (!$dry && function_exists('flow_inkorg_mark_lead_hook') && function_exists('flow_inkorg_thread_awaits_lead_hook')) {
            $freshLead = null;
            foreach (flow_inkorg_threads() as $oneLead) {
                if (is_array($oneLead) && (string) ($oneLead['id'] ?? '') === (string) $t['id']) {
                    $freshLead = $oneLead;
                    break;
                }
            }
            if (is_array($freshLead) && flow_inkorg_thread_awaits_lead_hook($freshLead)) {
                flow_inkorg_mark_lead_hook((string) $t['id']);
            }
        }
        if (!empty($r['lead']) || $only !== '') {
            if (!empty($in['with_body'])) {
                $r['body'] = mb_substr((string) ($first['body'] ?? ''), 0, 3000);
            }
            $rows[] = $r;
            if ($limit > 0 && count($rows) >= $limit) {
                break;
            }
        }
    }
    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'since' => $hasSince ? date('c', $since) : '',
        'limit' => $limit,
        'leads' => $rows,
    ];
}

/** Offert i samma ärende: anteckning, utgående offert eller bilaga, eller quote_sent. */
function flow_inkorg_lead_backfill_quoted(array $t): bool
{
    foreach ((array) ($t['drafts'] ?? []) as $d) {
        if (!is_array($d) || ($d['kind'] ?? '') !== 'note') {
            continue;
        }
        if (preg_match('/Offert \([^)\n]+\) skickad(?!es)/u', (string) ($d['body'] ?? '')) === 1) {
            return true;
        }
    }
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        if (!str_starts_with($src, 'outbound')) {
            continue;
        }
        if ((string) ($m['kind'] ?? '') === 'offert' || str_contains((string) ($m['body'] ?? ''), '[Bilaga:')) {
            return true;
        }
    }
    $raw = function_exists('flow_inkorg_quote_mark_of') ? flow_inkorg_quote_mark_of($t) : null;
    $tier = function_exists('flow_inkorg_quote_mark_tier')
        ? flow_inkorg_quote_mark_tier(is_array($raw) ? $raw : [])
        : 'no';
    if ($tier === 'no') {
        return false;
    }
    if (!is_array($raw) && array_key_exists('quote_sent', $t)) {
        $raw = $t['quote_sent'];
    }
    if (!is_array($raw) && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta((string) ($t['id'] ?? ''));
        $raw = is_array($meta['quote_sent'] ?? null) ? $meta['quote_sent'] : null;
    }
    if (is_array($raw) && (string) ($raw['source'] ?? '') === 'Skickat'
        && function_exists('flow_auto_offer_window_recent')
        && !flow_auto_offer_window_recent((string) ($raw['date'] ?? ''), 30)) {
        return false;
    }

    return true;
}

/** @return array{0:string,1:string} e-post och adressnyckel, utan plattformsadress */
function flow_inkorg_lead_backfill_party(array $msg): array
{
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        $store = function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg);
        if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) !== false && !$store && !flow_inkorg_own_address($from)) {
            $email = $from;
        } else {
            $email = '';
        }
    }
    if ($email !== '' && function_exists('flow_lead_platform') && flow_lead_platform($email) !== '') {
        $email = '';
    }
    $addr = function_exists('flow_inkorg_party_address') ? flow_inkorg_party_address((string) ($cust['address'] ?? '')) : '';
    return [$email, $addr];
}

function flow_inkorg_lead_backfill_row(string $id, string $subject, string $action, string $reason, string $owner = '', string $target = ''): array
{
    $subject = trim((string) (preg_replace('/[^\s@]+@[^\s@]+/u', '', $subject) ?? $subject));
    $subject = trim((string) (preg_replace('/\s+/u', ' ', $subject) ?? $subject));
    $row = ['id' => $id, 'subject' => $subject, 'action' => $action, 'reason' => $reason];
    if ($owner !== '') {
        $row['owner'] = $owner;
    }
    if ($target !== '') {
        $row['target'] = $target;
    }
    return $row;
}

/**
 * Samma påminnelse som inbox.threads: produkt och e-post, inte bara ärende-id.
 *
 * @param array<string,mixed> $thread
 */
function flow_inkorg_thread_list_reminder_for(array $thread): int
{
    $view = flow_inkorg_thread_quote_view($thread, false);
    $offer = (string) ($view['offer'] ?? '');
    $msg = flow_auto_quote_lead_message($thread);
    $cust = $msg !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if ($email === '') {
        $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    }

    return flow_inkorg_thread_list_reminder($thread, $offer, $email);
}

/**
 * Påminnelse som redan är kopplad via orderlänk, kontaktlänk eller ärendets contact_id.
 *
 * @param array<string,mixed> $thread
 */
function flow_inkorg_thread_order_contact_reminder(array $thread): int
{
    $ids = [];
    $cases = [];
    if (is_array($thread['case_class'] ?? null)) {
        $cases[] = $thread['case_class'];
    }
    foreach (['first', 'last'] as $key) {
        $msg = is_array($thread[$key] ?? null) ? $thread[$key] : [];
        $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
        if (is_array($labels['case_class'] ?? null)) {
            $cases[] = $labels['case_class'];
        }
    }
    foreach (is_array($thread['messages'] ?? null) ? $thread['messages'] : [] as $msg) {
        if (!is_array($msg)) {
            continue;
        }
        $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
        if (is_array($labels['case_class'] ?? null)) {
            $cases[] = $labels['case_class'];
        }
    }
    foreach ($cases as $case) {
        $link = is_array($case['order_link'] ?? null) ? $case['order_link'] : [];
        $via = (string) ($link['via'] ?? '');
        $rid = (int) ($link['reminder_id'] ?? 0);
        if ($rid > 0 && ($via === 'order' || $via === 'contact')) {
            $ids[] = $rid;
        }
    }
    $orderRid = (int) ($thread['order_reminder_id'] ?? 0);
    if ($orderRid < 1 && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta((string) ($thread['id'] ?? ''));
        $orderRid = (int) ($meta['order_reminder_id'] ?? 0);
    }
    if ($orderRid > 0) {
        $ids[] = $orderRid;
    }
    $contact = trim((string) ($thread['contact_id'] ?? ''));
    if ($contact === '' && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta((string) ($thread['id'] ?? ''));
        $contact = trim((string) ($meta['contact_id'] ?? ''));
    }
    if ($ids === [] && $contact === '') {
        return 0;
    }
    if (!function_exists('flow_list_reminders')) {
        return 0;
    }
    $contactHit = 0;
    foreach (flow_list_reminders(flow_store(), true) as $rem) {
        if (!is_array($rem)) {
            continue;
        }
        $id = (int) ($rem['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        if (in_array($id, $ids, true)) {
            return $id;
        }
        if ($contact !== '' && trim((string) ($rem['contact_id'] ?? '')) === $contact && $contactHit < 1) {
            $contactHit = $id;
        }
    }

    return $contactHit;
}

/**
 * Öppet klassat Ny lead utan offert och inte i Behöver granskas. Påminnelsen räknas inte här.
 *
 * @param array<string,mixed> $t
 */
function flow_inkorg_thread_stuck_shape(array $t, int $since): bool
{
    if (flow_inkorg_thread_is_test($t)) {
        return false;
    }
    if (!empty($t['deleted']) || (string) ($t['status'] ?? '') !== 'open') {
        return false;
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($t)) {
        return false;
    }
    $msg = (array) ($t['first'] ?? []);
    if ($msg === []) {
        return false;
    }
    $at = strtotime((string) ($msg['received_at'] ?? $msg['date'] ?? '')) ?: 0;
    if ($at < $since) {
        return false;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new')
        ? flow_inkorg_type_new((string) ($labels['type'] ?? ''))
        : (string) ($labels['type'] ?? '');
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    if ($type !== 'Ny lead' || !empty($labels['needs_review']) || (int) ($labels['confidence'] ?? 0) < $floor) {
        return false;
    }
    $reason = (string) ($labels['reason'] ?? '');
    if ($reason === 'Behöver granskas' || str_starts_with($reason, 'Behöver granskas')) {
        return false;
    }
    foreach ((array) ($t['messages'] ?? []) as $one) {
        if (!is_array($one)) {
            continue;
        }
        $oneLabels = (array) ($one['labels'] ?? []);
        if (!empty($oneLabels['needs_review'])) {
            return false;
        }
        $oneReason = (string) ($oneLabels['reason'] ?? '');
        if ($oneReason === 'Behöver granskas' || str_starts_with($oneReason, 'Behöver granskas')) {
            return false;
        }
    }
    if (flow_inkorg_lead_backfill_quoted($t)) {
        return false;
    }

    return (string) ($t['id'] ?? '') !== '';
}

/**
 * Öppet klassat Ny lead utan offert, utan matchande påminnelse och inte i Behöver granskas.
 *
 * @param array<string,mixed> $t
 */
function flow_inkorg_thread_is_stuck(array $t, int $since): bool
{
    if (flow_inkorg_thread_order_contact_reminder($t) > 0) {
        return false;
    }

    return flow_inkorg_thread_stuck_shape($t, $since) && flow_inkorg_thread_list_reminder_for($t) < 1;
}

/**
 * Påminnelse som inbox.threads redan visar, men som inte pekar på ärendet.
 *
 * @param array<string,mixed> $t
 */
function flow_inkorg_stuck_unlinked_reminder(array $t, int $since): int
{
    if (flow_inkorg_thread_order_contact_reminder($t) > 0) {
        return 0;
    }
    if (!flow_inkorg_thread_stuck_shape($t, $since)) {
        return 0;
    }
    $rid = flow_inkorg_thread_list_reminder_for($t);
    if ($rid < 1) {
        return 0;
    }
    $rem = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), $rid) : null;
    if (!is_array($rem)) {
        return $rid;
    }
    if (flow_inkorg_reminder_links_thread($rem, (string) ($t['id'] ?? ''))) {
        return 0;
    }

    return $rid;
}

/** Söndagens fyra ärenden som blev utan offert och påminnelse. */
function flow_inkorg_missed_sunday_ids(): array
{
    return [
        'g-e3f791ef89c8363b',
        'b2c190b31452287a',
        'g-770ec201af41ed8d',
        'mhs-7ed4af5c57a71cf1',
    ];
}

/**
 * Öppet Ny lead som saknar offert eller påminnelse. Ingen kundtext.
 *
 * @param array<string, mixed> $thread
 * @return array<string, mixed>|null
 */
function flow_inkorg_missing_offer_row(array $thread): ?array
{
    if (!empty($thread['deleted']) || (string) ($thread['status'] ?? '') !== 'open') {
        return null;
    }
    $first = (array) ($thread['first'] ?? []);
    if ($first === [] && isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
        $first = $thread['messages'][0];
    }
    $labels = (array) ($first['labels'] ?? []);
    if ($labels === []) {
        $labels = (array) ($thread['labels'] ?? []);
    }
    $type = (string) ($labels['type'] ?? '');
    $tid = (string) ($thread['id'] ?? '');
    $kim = function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid);
    if ($type !== 'Ny lead' && !$kim) {
        return null;
    }
    $rid = function_exists('flow_inkorg_thread_list_reminder_for') ? (int) flow_inkorg_thread_list_reminder_for($thread) : 0;
    $quoteMark = function_exists('flow_inkorg_quote_mark_of') ? flow_inkorg_quote_mark_of($thread) : [];
    $quoteTier = function_exists('flow_inkorg_quote_mark_tier') ? flow_inkorg_quote_mark_tier($quoteMark) : 'no';
    $quoted = flow_inkorg_lead_backfill_quoted($thread);
    if ($rid > 0 && $quoted) {
        return null;
    }
    $from = (string) ($first['from'] ?? '');
    $platform = function_exists('flow_lead_platform') ? flow_lead_platform($from) : '';
    $at = strtotime((string) ($first['received_at'] ?? $first['date'] ?? '')) ?: 0;

    return [
        'id' => $tid,
        'message_id' => (string) ($first['id'] ?? ''),
        'company' => function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : (string) ($thread['company'] ?? ''),
        'offer' => (string) ($labels['offer'] ?? ''),
        'lead' => (string) ($labels['lead'] ?? ''),
        'assignee' => (string) ($thread['assignee'] ?? ''),
        'reminder_id' => $rid,
        'quoted' => $quoteTier === 'uncertain' ? 'osäker' : ($quoted ? 1 : 0),
        'backfilled' => ((int) ($thread['backfilled'] ?? 0) === 1 || (int) ($first['backfilled'] ?? 0) === 1) ? 1 : 0,
        'platform' => $platform,
        'received' => $at > 0 ? date('Y-m-d', $at) : '',
        'received_ts' => $at,
    ];
}

/**
 * inbox.missing_offer. Bara läsning. Skickar aldrig, även om dry=0.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_missing_offer(array $in): array
{
    $sinceRaw = trim((string) ($in['since'] ?? ''));
    if ($sinceRaw === '') {
        $sinceRaw = '2026-10-25';
    }
    $since = strtotime($sinceRaw);
    if ($since === false || $since <= 0) {
        return ['ok' => false, 'dry' => 1, 'sent' => 0, 'would_send' => false, 'error' => 'ogiltigt since', 'leads' => []];
    }
    $only = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    $rows = [];
    foreach (flow_inkorg_threads() as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        $row = flow_inkorg_missing_offer_row($thread);
        if ($row === null) {
            continue;
        }
        $at = (int) ($row['received_ts'] ?? 0);
        if ($at > 0 && $at < $since) {
            continue;
        }
        if ($only !== '' && (string) $row['id'] !== $only && (string) $row['message_id'] !== $only) {
            continue;
        }
        unset($row['received_ts']);
        $rows[] = $row;
    }
    usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));

    return [
        'ok' => true,
        'dry' => 1,
        'sent' => 0,
        'would_send' => false,
        'since' => date('Y-m-d', $since),
        'count' => count($rows),
        'leads' => $rows,
    ];
}

function flow_inkorg_resend_thread(string $id): ?array
{
    if ($id === '' || !function_exists('flow_auto_thread_by_id')) {
        return null;
    }
    $thread = flow_auto_thread_by_id($id);
    if (is_array($thread) && (string) ($thread['id'] ?? '') !== '') {
        return $thread;
    }
    $msg = function_exists('flow_inkorg_get') ? flow_inkorg_get($id) : null;
    if (!is_array($msg)) {
        return null;
    }
    $tid = (string) ($msg['thread_id'] ?? '');
    if ($tid === '') {
        return null;
    }
    $thread = flow_auto_thread_by_id($tid);

    return is_array($thread) && (string) ($thread['id'] ?? '') !== '' ? $thread : null;
}

/**
 * inbox.resend_missed. dry=1 är standard och skickar inget.
 * dry=0 kräver confirm=CONFIRM och kör kedjan högst en gång per ärende.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_resend_missed(array $in): array
{
    if (function_exists('flow_inkorg_resend_missed_body')) {
        return flow_inkorg_resend_missed_body($in);
    }
    $dry = flow_auto_send_quote_is_dry($in);
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0, 'sent' => 0, 'would_send' => false, 'leads' => []];
    }
    $ids = $in['ids'] ?? $in['thread_ids'] ?? null;
    if (!is_array($ids) || $ids === []) {
        $one = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
        $ids = $one !== '' ? [$one] : flow_inkorg_missed_sunday_ids();
    }
    $rows = [];
    $sent = 0;
    foreach ($ids as $raw) {
        $id = trim((string) $raw);
        if ($id === '') {
            continue;
        }
        $thread = flow_inkorg_resend_thread($id);
        if (!is_array($thread)) {
            $rows[] = ['id' => $id, 'found' => 0, 'quoted' => 0, 'reminder_id' => 0, 'action' => 'missing', 'sent' => 0];
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        $quoted = flow_inkorg_lead_backfill_quoted($thread) ? 1 : 0;
        $rid = function_exists('flow_inkorg_thread_list_reminder_for') ? (int) flow_inkorg_thread_list_reminder_for($thread) : 0;
        $already = function_exists('flow_inkorg_resend_evidence') && (flow_inkorg_resend_evidence($thread)['any'] ?? 'no') === 'yes';
        if ($dry || $already) {
            $rows[] = [
                'id' => $tid,
                'found' => 1,
                'quoted' => $quoted,
                'reminder_id' => $rid,
                'action' => $already ? 'already' : 'would',
                'sent' => 0,
                'backfilled' => (int) ($thread['backfilled'] ?? 0) === 1 ? 1 : 0,
            ];
            continue;
        }
        $first = (array) ($thread['first'] ?? []);
        $mid = (string) ($first['id'] ?? '');
        if ($mid === '' && isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
            $mid = (string) ($thread['messages'][0]['id'] ?? '');
        }
        $res = ['action' => 'skip', 'sent' => 0];
        try {
            if (str_starts_with($tid, 'mhs-') || (function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid))) {
                flow_inkorg_thread_write($tid, static function (array $t): array {
                    $t['branch_hs_kim'] = true;
                    $t['status'] = 'open';
                    if ((string) ($t['assignee'] ?? '') === '' && !(function_exists('flow_inkorg_auto_minimal') ? flow_inkorg_auto_minimal() : true)) {
                        $t['assignee'] = flow_inkorg_kundregler_person('branch_kim_person')[1];
                    }
                    unset($t['no_auto']);

                    return $t;
                });
            }
            if ($mid !== '') {
                $res = flow_auto_on_message($mid, true);
            } else {
                flow_lead_process($thread, true);
                $res = ['action' => 'reminder', 'sent' => 0];
            }
        } catch (Throwable $e) {
            unset($e);
            $res = ['action' => 'error', 'sent' => 0];
        }
        if ((string) ($res['action'] ?? '') !== 'error' && function_exists('flow_inkorg_thread_write')) {
            flow_inkorg_thread_write($tid, static function (array $t): array {
                $t['missed_resend_at'] = date('c');

                return $t;
            });
        }
        $after = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
        $quotedAfter = is_array($after) && flow_inkorg_lead_backfill_quoted($after) ? 1 : $quoted;
        $ridAfter = is_array($after) && function_exists('flow_inkorg_thread_list_reminder_for') ? (int) flow_inkorg_thread_list_reminder_for($after) : $rid;
        $oneSent = ((string) ($res['action'] ?? '') === 'quoted' || (int) ($res['sent'] ?? 0) === 1) ? 1 : 0;
        $sent += $oneSent;
        $rows[] = [
            'id' => $tid,
            'found' => 1,
            'quoted' => $quotedAfter,
            'reminder_id' => $ridAfter,
            'action' => (string) ($res['action'] ?? 'skip'),
            'sent' => $oneSent,
        ];
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'sent' => $dry ? 0 : $sent,
        'would_send' => false,
        'count' => count($rows),
        'leads' => $rows,
    ];
}

/**
 * En ny påminnelse tar med andra öppna fastnade ärenden på samma adress.
 * Annan gata lämnas. Det är samma koppling som lead-backfill.
 */
function flow_inkorg_stuck_link_same_address(string $tid, int $since): void
{
    if ($tid === '' || !function_exists('flow_lead_find_reminder') || !function_exists('flow_inkorg_lead_backfill_party')) {
        return;
    }
    $rem = flow_lead_find_reminder($tid, '');
    if (!is_array($rem)) {
        return;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $msg = is_array($thread) ? (array) ($thread['first'] ?? []) : [];
    [, $addr] = flow_inkorg_lead_backfill_party($msg);
    if ($addr === '') {
        return;
    }
    foreach (flow_inkorg_threads() as $other) {
        if (!is_array($other)) {
            continue;
        }
        $oid = (string) ($other['id'] ?? '');
        if ($oid === '' || $oid === $tid || !flow_inkorg_thread_is_stuck($other, $since)) {
            continue;
        }
        $omsg = (array) ($other['first'] ?? []);
        [, $oaddr] = flow_inkorg_lead_backfill_party($omsg);
        if ($oaddr === '' || $oaddr !== $addr) {
            continue;
        }
        $linked = flow_lead_reminder_append($rem, $oid, 'Samma kund, annat öppet ärende.');
        if (is_array($linked)) {
            $rem = $linked;
        }
    }
}

/**
 * inbox.stuck_leads. dry=1 är standard och listar bara tråd-id.
 * dry=0 kör den vanliga kedjan. Offert bara vid första kontakten, med e-post, enligt befintliga regler.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_stuck_leads(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $sinceRaw = trim((string) ($in['since'] ?? ''));
    if ($sinceRaw === '') {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'error' => 'since krävs'];
    }
    $since = strtotime($sinceRaw);
    if ($since === false || $since <= 0) {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'error' => 'ogiltigt since'];
    }
    $only = trim((string) ($in['thread'] ?? $in['thread_id'] ?? ''));
    $ids = [];
    $links = [];
    foreach (flow_inkorg_threads() as $t) {
        if (!is_array($t)) {
            continue;
        }
        $tid = (string) ($t['id'] ?? '');
        if ($tid === '' || ($only !== '' && $tid !== $only)) {
            continue;
        }
        $rid = flow_inkorg_stuck_unlinked_reminder($t, $since);
        if ($rid > 0) {
            $links[] = ['id' => $tid, 'reminder_id' => $rid, 'linked' => 0];
            continue;
        }
        if (flow_inkorg_thread_is_stuck($t, $since)) {
            $ids[] = $tid;
        }
    }
    sort($ids, SORT_STRING);
    usort($links, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
    if ($dry) {
        return ['ok' => true, 'dry' => 1, 'sent' => 0, 'since' => date('c', $since), 'threads' => $ids, 'links' => $links];
    }
    foreach ($links as $i => $link) {
        $rid = (int) ($link['reminder_id'] ?? 0);
        $tid = (string) ($link['id'] ?? '');
        $rem = $rid > 0 && function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), $rid) : null;
        if (is_array($rem) && !flow_inkorg_reminder_links_thread($rem, $tid)) {
            flow_lead_reminder_append($rem, $tid);
        }
        $links[$i]['linked'] = 1;
    }
    $rows = [];
    $sent = 0;
    foreach ($ids as $tid) {
        $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
        if (!is_array($thread) || !flow_inkorg_thread_is_stuck($thread, $since)) {
            continue;
        }
        $msg = (array) ($thread['first'] ?? []);
        $mid = (string) ($msg['id'] ?? '');
        $res = ['action' => 'skip', 'sent' => 0];
        $firstContact = count((array) ($thread['messages'] ?? [])) === 1 && $mid !== '';
        try {
            if ($firstContact) {
                $res = flow_auto_on_message($mid);
            } else {
                flow_lead_process($thread, true);
                $res = ['action' => 'reminder', 'sent' => 0];
            }
        } catch (Throwable $e) {
            unset($e);
            $res = ['action' => 'skip', 'sent' => 0];
        }
        $after = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
        $quoted = is_array($after) && flow_inkorg_lead_backfill_quoted($after);
        $reminded = is_array($after) && flow_inkorg_thread_list_reminder_for($after) > 0;
        $action = (string) ($res['action'] ?? 'skip');
        if ($action === 'quoted' || $quoted) {
            $action = 'quoted';
        } elseif ($reminded && $action !== 'review') {
            $action = $action === 'skip' ? 'reminder' : $action;
        } elseif (!$quoted && !$reminded && $mid !== '') {
            flow_auto_mark_needs_review($mid);
            $action = 'review';
        }
        $oneSent = $action === 'quoted' ? 1 : 0;
        $sent += $oneSent;
        $rows[] = ['id' => $tid, 'action' => $action, 'sent' => $oneSent];
        flow_inkorg_stuck_link_same_address($tid, $since);
    }

    return ['ok' => true, 'dry' => 0, 'sent' => $sent, 'since' => date('c', $since), 'threads' => $rows, 'links' => $links];
}

/** @return array<string,mixed> */
function flow_inkorg_review_filter(): array
{
    if (function_exists('flow_inkorg_views')) {
        foreach (flow_inkorg_views() as $view) {
            if (!is_array($view) || (string) ($view['id'] ?? '') !== 'v-granska') {
                continue;
            }
            $filter = (array) ($view['filter'] ?? []);
            if ($filter !== []) {
                return $filter;
            }
        }
    }

    return ['review' => true, 'status' => ['open']];
}

function flow_inkorg_review_plain(string $text, array $msg = []): string
{
    $text = (string) (preg_replace('/[^\s@]+@[^\s@]+/u', '', $text) ?? $text);
    $text = (string) (preg_replace('/\b(?:19|20)?\d{6}[-+]?\d{4}\b/u', '', $text) ?? $text);
    $text = (string) (preg_replace('/(?:\+46|0)\s*[1-9](?:[\s\-]*\d){6,10}/u', '', $text) ?? $text);
    $text = (string) (preg_replace('/\b\d{3}\s?\d{2}\b/u', '', $text) ?? $text);
    $text = (string) (preg_replace('/\b\p{L}{2,}(?:vägen|vagen|gatan|gränd|grand|allé|alle|torg)\s*\d*\b/u', '', $text) ?? $text);
    $bits = [];
    if ($msg !== [] && function_exists('flow_lead_customer')) {
        $cust = flow_lead_customer($msg);
        foreach (['name', 'email', 'phone', 'address'] as $key) {
            $bits[] = trim((string) ($cust[$key] ?? ''));
        }
    }
    $bits[] = trim((string) ($msg['from_name'] ?? ''));
    foreach ($bits as $bit) {
        if (mb_strlen($bit) >= 3 && !str_contains($bit, "\n")) {
            $text = str_ireplace($bit, '', $text);
        }
    }
    $text = trim((string) (preg_replace('/\s+/u', ' ', $text) ?? $text));
    if (str_starts_with($text, 'Behöver granskas')) {
        return 'Behöver granskas';
    }

    return mb_substr($text, 0, 160);
}

/**
 * inbox.review_list. Bara läsning. Samma urval som vyn Behöver granskas.
 * since är valfritt. Ingen kundtext.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_review_list(array $in): array
{
    $sinceRaw = trim((string) ($in['since'] ?? ''));
    $since = 0;
    if ($sinceRaw !== '') {
        $parsed = strtotime($sinceRaw);
        if ($parsed === false || $parsed <= 0) {
            return ['ok' => false, 'sent' => 0, 'error' => 'ogiltigt since'];
        }
        $since = $parsed;
    }
    $filter = flow_inkorg_review_filter();
    $staff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
    $knownProduct = ['solceller', 'batteri', 'elbilsladdare', 'sol', 'laddbox', 'sol+batteri', 'support'];
    $rows = [];
    foreach (flow_inkorg_threads() as $thread) {
        if (!is_array($thread) || !flow_inkorg_thread_matches($thread, $filter)) {
            continue;
        }
        $first = (array) ($thread['first'] ?? []);
        $at = strtotime((string) ($first['received_at'] ?? $first['date'] ?? '')) ?: 0;
        if ($since > 0 && ($at === 0 || $at < $since)) {
            continue;
        }
        $labels = (array) ($thread['labels'] ?? []);
        $reason = (string) ($labels['reason'] ?? '');
        $confidence = (int) ($labels['confidence'] ?? 0);
        $labelSource = (string) ($labels['source'] ?? '');
        foreach ((array) ($thread['messages'] ?? []) as $one) {
            if (!is_array($one) || empty($one['labels']['needs_review'])) {
                continue;
            }
            $oneLabels = (array) $one['labels'];
            $reason = (string) ($oneLabels['reason'] ?? $reason);
            $confidence = (int) ($oneLabels['confidence'] ?? $confidence);
            $labelSource = (string) ($oneLabels['source'] ?? $labelSource);
            break;
        }
        $type = (string) ($labels['type'] ?? '');
        $intent = (string) ($labels['intent'] ?? '');
        $source = 'own';
        if ($type === 'Support' || $intent === 'support' || (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($first))) {
            $source = 'support';
        } elseif ((string) ($labels['lead'] ?? '') === 'kopt') {
            $source = 'bought';
        }
        $product = (string) ($labels['product'] ?? '');
        if (!in_array($product, $knownProduct, true)) {
            $offer = (string) ($labels['offer'] ?? '');
            $product = in_array($offer, ['sol', 'batteri', 'laddbox', 'sol+batteri'], true) && function_exists('flow_inkorg_offer_label')
                ? flow_inkorg_offer_label($offer)
                : '';
        }
        $assignee = (string) ($thread['assignee'] ?? '');
        $owner = $assignee !== '' && isset($staff[$assignee]) ? (string) $staff[$assignee] : $assignee;
        if (str_contains($owner, '@')) {
            $owner = '';
        }
        $quoted = function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread);
        $rows[] = [
            'id' => (string) ($thread['id'] ?? ''),
            'mailbox' => (string) ($thread['company'] ?? ''),
            'arrived' => $at > 0 ? date('c', $at) : '',
            'source' => $source,
            'type' => flow_inkorg_review_plain($type, $first),
            'product' => flow_inkorg_review_plain($product, $first),
            'owner' => flow_inkorg_review_plain($owner, $first),
            'confidence' => $confidence,
            'label_source' => flow_inkorg_review_plain($labelSource, $first),
            'reason' => flow_inkorg_review_plain($reason, $first),
            'intent' => flow_inkorg_review_plain($intent, $first),
            'quoted' => $quoted ? 'y' : 'n',
            'reminder' => flow_inkorg_thread_list_reminder_for($thread) > 0 ? 'y' : 'n',
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        $byTime = strcmp((string) ($a['arrived'] ?? ''), (string) ($b['arrived'] ?? ''));

        return $byTime !== 0 ? $byTime : strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    });

    return ['ok' => true, 'sent' => 0, 'since' => $since > 0 ? date('c', $since) : '', 'total' => count($rows), 'threads' => $rows];
}

/**
 * Felpåminnelser («Kontakt kunde inte skapas») senaste 14 dagarna utan contact_id, aktuell kund.
 *
 * @return list<array{id:int,thread:string}>
 */
function flow_lead_contact_missing_rows(): array
{
    $out = [];
    $since = time() - 14 * 86400;
    foreach (flow_store()->listReminders(true) as $row) {
        if (!is_array($row) || !flow_reminder_is_contact_fail($row) || flow_reminder_is_trashed($row)) {
            continue;
        }
        $tid = trim((string) ($row['thread_id'] ?? ''));
        $made = strtotime((string) ($row['created_at'] ?? ''));
        if ($tid === '' || trim((string) ($row['contact_id'] ?? '')) !== '' || $made === false || $made < $since) {
            continue;
        }
        $out[] = ['id' => (int) ($row['id'] ?? 0), 'thread' => $tid];
    }

    return $out;
}

/** Samma uppgifter som leadflödet plockar ur trådens första meddelande. @return array<string,mixed>|null */
function flow_lead_contact_repair_hint(string $tid): ?array
{
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $first = is_array($thread) ? (array) ($thread['first'] ?? []) : [];
    if ($first === []) {
        return null;
    }
    $company = trim((string) ($first['company'] ?? $thread['company'] ?? ''));

    return flow_lead_intake_hint($first, flow_lead_customer($first), $tid, $company);
}

/**
 * Var parsningen faller, utan data: bara booleans, kategori och 8 tecken sha256.
 *
 * @param array<string,mixed>|null $hint
 * @return array<string,mixed>
 */
function flow_lead_contact_diag(string $tid, ?array $hint): array
{
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $first = is_array($thread) ? (array) ($thread['first'] ?? []) : [];
    $body = function_exists('flow_lead_msg_text') ? flow_lead_msg_text($first) : (string) ($first['body'] ?? '') . "\n" . (string) ($first['body_text'] ?? '');
    $from = (string) ($first['from'] ?? '');
    $ownAddr = function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from);
    $ownPlatforms = function_exists('flow_lead_own_platforms') ? flow_lead_own_platforms() : [];
    $platform = function_exists('flow_lead_platform') ? flow_lead_platform(function_exists('flow_msg_platform_address') ? flow_msg_platform_address($first) : $from) : '';
    $source = function_exists('flow_lead_source_id') ? flow_lead_source_id($from) : '';
    $has = static fn (string $k): bool => is_array($hint) && trim((string) ($hint[$k] ?? '')) !== '';

    return [
        'thread' => substr(hash('sha256', $tid), 0, 8),
        'source' => preg_match('/^[a-z0-9_.\-]{1,40}$/i', $source) === 1 ? $source : ($platform !== '' ? 'plattform' : 'okand'),
        'sender' => $platform === '' ? ($ownAddr ? 'egen' : 'okand') : (in_array($platform, $ownPlatforms, true) ? 'egen' : 'formular'),
        'body' => trim($body) !== '',
        'at' => str_contains($body, '@'),
        'phone_pattern' => preg_match('/(?:\+46|0)[\d \-]{7,}\d/', $body) === 1,
        'postal_pattern' => preg_match('/\b\d{3} ?\d{2}\b/', $body) === 1,
        'html_only' => trim((string) ($first['body'] ?? '')) !== '' && trim((string) ($first['body_text'] ?? '')) === '' && preg_match('/<[a-z][^>]*>/i', (string) ($first['body'] ?? '')) === 1,
        'name' => $has('name'),
        'email' => $has('email'),
        'phone' => $has('phone'),
        'street' => $has('address'),
    ];
}

/**
 * lead.contact_missing_status (bara läsning) och lead.contact_repair (mode dry|write).
 * Svar: siffror, skälskoder och 8 tecken sha256 av tråd-id. Inga personuppgifter. Skickar aldrig mejl eller SMS.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_lead_contact_missing_hook(array $in, bool $repair): array
{
    $write = $repair && (string) ($in['mode'] ?? 'dry') === 'write';
    $reasons = [];
    $threads = [];
    $diag = [];
    $fixed = 0;
    foreach (flow_lead_contact_missing_rows() as $r) {
        $hint = flow_lead_contact_repair_hint($r['thread']);
        $code = 'trad_saknas';
        if ($hint !== null) {
            $dry = flow_kontakt_find_or_create(flow_contacts_sole_inflow_place($hint, false), false, false, !empty($hint['fill_blanks_only']), true);
            $code = is_array($dry) ? 'kan_skapas' : (string) ($GLOBALS['_FLOW_KONTAKT_SKIP_REASON'] ?? 'mutate_null');
        }
        $reasons[$code] = ($reasons[$code] ?? 0) + 1;
        $diag[] = flow_lead_contact_diag($r['thread'], $hint) + ['reason' => $code];
        if ($code !== 'kan_skapas') {
            continue;
        }
        $threads[] = substr(hash('sha256', $r['thread']), 0, 8);
        if (!$write) {
            continue;
        }
        $row = flow_contacts_sole_inflow_upsert($hint);
        $cid = is_array($row) ? trim((string) ($row['id'] ?? '')) : '';
        if ($cid === '') {
            continue;
        }
        flow_contacts_sole_inflow_link(flow_store(), $r['id'], $cid, false);
        if (function_exists('flow_lead_contact_fail_close')) {
            try {
                flow_lead_contact_fail_close($r['thread'], $cid);
            } catch (Throwable) {
            }
        }
        flow_inkorg_thread_write($r['thread'], static function (array $t) use ($cid): array {
            if (trim((string) ($t['contact_id'] ?? '')) === '') {
                $t['contact_id'] = $cid;
            }

            return $t;
        });
        $fixed++;
    }
    ksort($reasons);
    $out = ['ok' => true, 'count' => array_sum($reasons), 'reasons' => $reasons, 'diag' => array_slice($diag, 0, 50)];
    if ($repair) {
        $out += ['mode' => $write ? 'write' : 'dry', 'would' => $reasons['kan_skapas'] ?? 0, 'repaired' => $fixed, 'threads' => $threads];
    }

    return $out;
}
