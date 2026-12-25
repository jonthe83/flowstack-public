<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';

/**
 * Lead utan kundens mejladress (Sam 21/10).
 * Ingen automatisk offert. Påminnelse till samma säljare som offerten,
 * och högst ett SMS per lead. Nyckeln ligger i SQL, inte i JSON.
 */

function flow_no_email_reminder_text(): string
{
    return 'ring kunden och ta mejladressen';
}

function flow_no_email_sms_body(string $who): string
{
    $base = 'Får jag din mejladress så skickar jag offert';
    $who = trim($who);
    return $who === '' ? $base : $base . ' ' . $who;
}

/** Påminnelseägaren. Regeln (ansvarstabellen och reserven) kommer ur kundens krok `inkorg_no_email_owner`; utan krok tom. */
function flow_no_email_owner(string $offer, string $company): string
{
    $hook = flow_ext_template('inkorg_no_email_owner');

    return is_callable($hook) ? (string) $hook($offer, $company) : '';
}

function flow_no_email_offer(array $thread, array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $offer = (string) ($labels['offer'] ?? '');
    $exclusive = function_exists('flow_lead_grok_product_exclusive') ? flow_lead_grok_product_exclusive($labels) : '';
    if ($exclusive !== '') {
        $offer = $exclusive;
    }
    if ($offer === '' && function_exists('flow_lead_infer_offer')) {
        $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    }
    if (function_exists('flow_inkorg_form_quote_offer')) {
        $form = flow_inkorg_form_quote_offer($msg);
        if (function_exists('flow_auto_offer_is') && flow_auto_offer_is($form)) {
            $offer = $form;
        }
    }
    if ($offer === 'sol+batteri' || (function_exists('flow_auto_offer_canonical') && flow_auto_offer_canonical($offer) === 'sol+batteri')) {
        return 'sol';
    }
    if (!in_array($offer, ['laddbox', 'batteri', 'sol'], true) && function_exists('flow_inkorg_product_token')) {
        $token = flow_inkorg_product_token($offer);
        if (in_array($token, ['laddbox', 'batteri', 'sol'], true)) {
            $offer = $token;
        }
    }
    return in_array($offer, ['laddbox', 'batteri', 'sol'], true) ? $offer : '';
}

function flow_no_email_company(array $thread): string
{
    return flow_company_pick(function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '');
}

function flow_no_email_suppressed(): bool
{
    return !empty($GLOBALS['_FLOW_AUTO_SELFTEST']) || trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '')) !== '';
}

function flow_no_email_blocked(array $thread, array $msg): bool
{
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        return true;
    }
    if (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($msg) || flow_hs_import_frozen($thread))) {
        return true;
    }
    if (function_exists('flow_hs_import_no_auto') && (flow_hs_import_no_auto($msg) || flow_hs_import_no_auto($thread))) {
        return true;
    }
    return false;
}

/** Lead där mottagaren inte är kundens mejl. Säljarens domän räknas inte: där skickas inget. */
function flow_no_email_missing(array $thread, array $msg): bool
{
    if (!empty($thread['deleted']) || !function_exists('flow_lead_is_lead') || !flow_lead_is_lead($thread, $msg)) {
        return false;
    }
    if (function_exists('flow_lead_send_recipient')) {
        $resolved = flow_lead_send_recipient($msg, $thread);
        $resolvedEmail = trim((string) ($resolved['email'] ?? ''));
        if ($resolvedEmail !== '' && function_exists('flow_lead_bought_partner') && flow_lead_bought_partner($resolvedEmail)) {
            return true;
        }
        if ($resolvedEmail !== '') {
            return false;
        }
        // «kundadressen har samma domän …» betyder att en adress finns. Bara en saknad adress ger SMS.
        $why = (string) ($resolved['why'] ?? '');
        if (str_contains($why, 'kundadress') && !str_contains($why, 'samma domän')) {
            return true;
        }
    }
    if (!function_exists('flow_lead_customer')) {
        return false;
    }
    $cust = flow_lead_customer($msg);
    return (string) ($cust['platform'] ?? '') !== '' && trim((string) ($cust['email'] ?? '')) === '';
}

function flow_no_email_phone_raw(array $thread, array $msg): string
{
    $phone = '';
    if (function_exists('flow_lead_customer')) {
        $phone = trim((string) (flow_lead_customer($msg)['phone'] ?? ''));
    }
    if ($phone === '' && function_exists('flow_lead_send_recipient')) {
        $phone = trim((string) (flow_lead_send_recipient($msg, $thread)['phone'] ?? ''));
    }
    if ($phone === '' && function_exists('flow_inkorg_find_mobile')) {
        $blob = (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
        $phone = trim(flow_inkorg_find_mobile($blob));
    }
    return $phone;
}

/** Svenskt mobilnummer, eller tomt. Landnummer och ogiltiga nummer blir ingen mobil. */
function flow_no_email_mobile(string $raw): string
{
    if (trim($raw) === '' || !function_exists('flow_reminder_phone_from_text')) {
        return '';
    }
    $norm = (string) (flow_reminder_phone_from_text($raw) ?? '');
    return preg_match('/^\+467\d{8}$/', $norm) === 1 ? $norm : '';
}

function flow_no_email_ensure(PDO $pdo): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    InboxRestRepository::createNoEmail($pdo, function_exists('flow_driver') && flow_driver() === 'mysql');
}

function flow_no_email_pdo(): ?PDO
{
    if (!function_exists('flow_lead_sql')) {
        return null;
    }
    $pdo = flow_lead_sql();
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        flow_no_email_ensure($pdo);
    } catch (Throwable) {
        return null;
    }
    return $pdo;
}

function flow_no_email_sms_seen(string $tid): bool
{
    $tid = mb_substr(trim($tid), 0, 191);
    $pdo = flow_no_email_pdo();
    if ($tid === '' || !$pdo instanceof PDO) {
        return false;
    }
    return InboxRestRepository::noEmailSeen($pdo, $tid);
}

function flow_no_email_sms_reserve(string $tid): bool
{
    $tid = mb_substr(trim($tid), 0, 191);
    $pdo = flow_no_email_pdo();
    if ($tid === '' || !$pdo instanceof PDO) {
        return false;
    }
    try {
        InboxRestRepository::noEmailReserve($pdo, $tid, date('Y-m-d H:i:s'));
        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_no_email_sms_release(string $tid): void
{
    $tid = mb_substr(trim($tid), 0, 191);
    $pdo = flow_no_email_pdo();
    if ($tid === '' || !$pdo instanceof PDO) {
        return;
    }
    try {
        InboxRestRepository::noEmailRelease($pdo, $tid);
    } catch (Throwable) {
    }
}

/**
 * @return array{thread_id:string,owner:string,company:string,offer:string,quote:bool,reminder:string,reminder_id:int,sms:string}
 */
function flow_no_email_row(string $tid, string $owner, string $company, string $offer, int $reminderId, string $sms): array
{
    return [
        'thread_id' => $tid,
        'owner' => $owner,
        'company' => $company,
        'offer' => $offer,
        'quote' => false,
        'reminder' => flow_no_email_reminder_text(),
        'reminder_id' => $reminderId,
        'sms' => $sms,
    ];
}

function flow_no_email_customer_name(array $msg): string
{
    if (!function_exists('flow_lead_customer')) {
        return 'Kund';
    }
    $name = trim((string) (flow_lead_customer($msg)['name'] ?? ''));
    if ($name === '' || (function_exists('flow_auto_company_name') && flow_auto_company_name($name)) || (function_exists('flow_auto_unresolved_name') && flow_auto_unresolved_name($name))) {
        return 'Kund';
    }
    return $name;
}

/**
 * @return array{thread_id:string,owner:string,company:string,offer:string,quote:bool,reminder:string,reminder_id:int,sms:string}
 */
function flow_no_email_apply(array $thread, array $msg, bool $dry): array
{
    $tid = trim((string) ($thread['id'] ?? ''));
    $company = flow_no_email_company($thread);
    $offer = flow_no_email_offer($thread, $msg);
    $owner = flow_no_email_owner($offer, $company);
    $mobile = flow_no_email_mobile(flow_no_email_phone_raw($thread, $msg));
    $seen = $tid !== '' && flow_no_email_sms_seen($tid);
    // SMS bara för kalenderns mötesbekräftelser (2026-12-08): no_email står inte i flow_sms_allowed_purposes().
    // Slå på igen: lägg no_email i listan (anropet nedan har redan sms_purpose).
    $smsOn = function_exists('flow_sms_allowed_purposes') && in_array('no_email', flow_sms_allowed_purposes(), true);
    if ($mobile === '') {
        $sms = 'ingen mobil';
    } elseif (!$smsOn) {
        $sms = 'avstängd';
    } else {
        $sms = $seen ? 'redan skickat' : 'skulle skickas';
    }
    $existing = ($tid !== '' && function_exists('flow_lead_find_reminder')) ? flow_lead_find_reminder($tid, '') : null;
    $reminderId = is_array($existing) ? (int) ($existing['id'] ?? 0) : 0;
    if ($dry || flow_no_email_blocked($thread, $msg)) {
        if (flow_no_email_blocked($thread, $msg)) {
            $sms = 'stoppad';
        }
        return flow_no_email_row($tid, $owner, $company, $offer, $reminderId, $sms);
    }
    if ($reminderId < 1 && $tid !== '' && function_exists('flow_create_reminder') && function_exists('flow_store')
        && (!function_exists('flow_inkorg_auto_reminder_gate') || flow_inkorg_auto_reminder_gate($tid, $thread))) {
        $label = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller'][$offer] ?? 'Lead';
        $note = function_exists('flow_inkorg_reminder_seed_note')
            ? flow_inkorg_reminder_seed_note($msg, $thread, flow_no_email_reminder_text())
            : flow_no_email_reminder_text();
        if (function_exists('flow_lead_mail_url')) {
            $note .= "\nmail: " . flow_lead_mail_url($tid);
        }
        $storedPhone = $mobile;
        try {
            $created = flow_create_reminder(flow_store(), flow_no_email_customer_name($msg) . ' – ' . $label, function_exists('flow_today_start') ? flow_today_start() : null, null, null, [
                'customer' => flow_no_email_customer_name($msg),
                'email' => '',
                'phone' => $storedPhone,
                'company' => $company,
                'who' => $owner,
                'note' => $note,
                'thread_id' => $tid,
            ]);
            if (is_array($created)) {
                $reminderId = (int) ($created['id'] ?? 0);
            }
        } catch (Throwable) {
            $reminderId = 0;
        }
    } elseif ($reminderId > 0 && is_array($existing) && function_exists('flow_lead_reminder_append') && !str_contains((string) ($existing['note'] ?? ''), flow_no_email_reminder_text())) {
        $updated = flow_lead_reminder_append($existing, $tid, flow_no_email_reminder_text());
        if (is_array($updated)) {
            $reminderId = (int) ($updated['id'] ?? $reminderId);
        }
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return flow_no_email_row($tid, $owner, $company, $offer, $reminderId, 'stoppad');
    }
    $testMatch = function_exists('flow_test_lead_fields') ? flow_test_lead_fields($msg, $thread) : ['test' => false];
    $strictSms = function_exists('flow_test_lead_strict') ? flow_test_lead_strict([
        'email' => (string) ($testMatch['email'] ?? ''),
        'is_test' => !empty($msg['is_test']) || (string) ($testMatch['reason'] ?? '') === 'grok' || (string) ($testMatch['reason'] ?? '') === 'is_test',
        'flag_reason' => (string) ($testMatch['reason'] ?? ''),
    ]) : ['test' => false];
    if (!empty($strictSms['test']) && $mobile !== '' && $smsOn && $sms !== 'redan skickat' && !flow_test_lead_selftest_active()) {
        flow_test_lead_log('sms', (string) ($strictSms['reason'] ?? 'test'), (string) ($strictSms['email'] ?? ''), (string) (($strictSms['phone'] ?? '') !== '' ? $strictSms['phone'] : $mobile));
        $sms = 'testlead';
    } elseif ($mobile !== '' && $smsOn && $sms !== 'redan skickat') {
        // Före reserve: avstängt SMS skriver ingen rad i inbox_no_email_sms.
        if (!flow_no_email_sms_reserve($tid)) {
            $sms = flow_no_email_sms_seen($tid) ? 'redan skickat' : 'stoppad';
        } else {
            $sent = ['ok' => false];
            try {
                if (function_exists('flow_sms_send')) {
                    $sent = flow_sms_send($mobile, flow_no_email_sms_body($owner), $company, null, [
                        'sms_purpose' => 'no_email',
                        'guard_template' => 'no_email',
                        'guard_mode' => 'auto',
                        'guard_via' => 'auto',
                        'guard_actor' => 'system',
                        'email' => (string) ($testMatch['email'] ?? ''),
                        'name' => flow_no_email_customer_name($msg),
                        'phone' => $mobile,
                        'lead' => is_array($testMatch) ? $testMatch : [],
                    ]);
                }
            } catch (Throwable) {
                $sent = ['ok' => false];
            }
            if (empty($sent['ok'])) {
                flow_no_email_sms_release($tid);
                $sms = 'stoppad';
            } else {
                $sms = !empty($sent['queued']) ? 'köad' : 'skickat';
            }
        }
    }
    return flow_no_email_row($tid, $owner, $company, $offer, $reminderId, $sms);
}

/** Körs från automatiken. Självtest och importerade ärenden hoppas över. */
function flow_no_email_maybe(array $thread, array $msg, bool $dry = false): ?array
{
    if (flow_no_email_suppressed() || flow_no_email_blocked($thread, $msg) || !flow_no_email_missing($thread, $msg)) {
        return null;
    }
    return flow_no_email_apply($thread, $msg, $dry);
}

/** Högsta antal leads per omgång och tidsbudget. Loopias gateway ger 504 efter cirka 60 s. */
const FLOW_NO_EMAIL_SCAN_MAX_LIMIT = 25;
const FLOW_NO_EMAIL_SCAN_BUDGET_SEC = 20.0;

/**
 * inbox.no_email_scan. dry=1 är standard och listar bara vad som skulle hända.
 * dry=0 kräver confirm=CONFIRM och skapar påminnelse och SMS.
 *
 * Körs i omgångar. limit (standard och tak 25) är antal leads per omgång, och
 * omgången slutar även efter FLOW_NO_EMAIL_SCAN_BUDGET_SEC. cursor är next_cursor
 * från förra svaret (tråd-id, trådarna går i id-ordning). Utan cursor börjar den
 * första omgången. Svaret har done, next_cursor, scanned och count för omgången.
 * Ingen adress eller telefon i svaret.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_no_email_scan(array $input): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : true;
    if (!$dry && (string) ($input['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0, 'would_send' => false, 'leads' => []];
    }
    $limit = (int) ($input['limit'] ?? FLOW_NO_EMAIL_SCAN_MAX_LIMIT);
    $limit = max(1, min(FLOW_NO_EMAIL_SCAN_MAX_LIMIT, $limit > 0 ? $limit : FLOW_NO_EMAIL_SCAN_MAX_LIMIT));
    $cursor = trim((string) ($input['cursor'] ?? ''));
    $budget = (float) ($GLOBALS['_FLOW_NO_EMAIL_SCAN_BUDGET'] ?? FLOW_NO_EMAIL_SCAN_BUDGET_SEC);
    $started = microtime(true);
    $threads = [];
    foreach (function_exists('flow_inkorg_threads') ? flow_inkorg_threads() : [] as $thread) {
        if (is_array($thread) && (string) ($thread['id'] ?? '') !== '') {
            $threads[(string) $thread['id']] = $thread;
        }
    }
    ksort($threads, SORT_STRING);
    $leads = [];
    $scanned = 0;
    $last = '';
    $more = false;
    foreach ($threads as $tid => $thread) {
        $tid = (string) $tid;
        if ($cursor !== '' && strcmp($tid, $cursor) <= 0) {
            continue;
        }
        if ($scanned > 0 && (count($leads) >= $limit || microtime(true) - $started >= $budget)) {
            $more = true;
            break;
        }
        $scanned++;
        $last = $tid;
        $msg = (array) ($thread['first'] ?? []);
        if ($msg === [] && isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
            $msg = $thread['messages'][0];
        }
        if (flow_no_email_blocked($thread, $msg) || !flow_no_email_missing($thread, $msg)) {
            continue;
        }
        $leads[] = flow_no_email_apply($thread, $msg, $dry);
    }
    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'would_send' => false,
        'count' => count($leads),
        'scanned' => $scanned,
        'limit' => $limit,
        'done' => !$more,
        'next_cursor' => $more ? $last : '',
        'leads' => $leads,
    ];
}
