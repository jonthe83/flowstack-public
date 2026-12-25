<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, manuellt stopp, after-fil, osäkra utskick och Skickat-träffar i Graph.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * auto_quote_manual betyder att ärendet kräver manuell åtgärd.
 * Tom sträng när fältet saknas i både tråd och meta.
 * Listprojektionen sätter nyckeln till [] när markeringen saknas. Det är inte en hållning.
 * «notisen är avstängd» släpps när den notisen är på igen. Övriga orsaker ligger kvar.
 */
function flow_auto_quote_manual_stop_why(string $tid, array $thread = [], bool $clear = true): string
{
    $bags = [];
    if ($thread !== []) {
        $bags[] = $thread;
    }
    $tid = trim($tid !== '' ? $tid : (string) ($thread['id'] ?? ''));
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
        $why = flow_auto_quote_manual_mark_why($bag['auto_quote_manual']);
        if ($why === '') {
            continue;
        }
        if ($why === 'notisen är avstängd' && flow_auto_quote_manual_notis_open($tid, $thread)) {
            if ($clear && $tid !== '') {
                flow_auto_quote_manual_clear($tid);
            }

            return '';
        }

        return 'kräver manuell åtgärd: ' . $why;
    }

    return '';
}

/**
 * Offertnotisen för ärendets produkt och bolag är på.
 * Okänd produkt, okänt bolag eller en avstängd kandidat släpper inte hållningen.
 *
 * @param array<string, mixed> $thread
 */
function flow_auto_quote_manual_notis_open(string $tid, array $thread): bool
{
    if (!function_exists('flow_notiser_is_on') || !function_exists('flow_notiser_quote_notice_id')) {
        return false;
    }
    $source = $thread;
    if ($source === [] && $tid !== '' && function_exists('flow_auto_thread_by_id')) {
        $fresh = flow_auto_thread_by_id($tid);
        $source = is_array($fresh) ? $fresh : [];
    }
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($source) : [];
    $msg = is_array($msg) ? $msg : [];
    $labels = (array) ($msg['labels'] ?? []);
    if ($labels === []) {
        $labels = (array) ($source['labels'] ?? []);
    }
    $rawOffer = trim((string) ($labels['offer'] ?? $labels['product'] ?? ''));
    $offer = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($rawOffer) : $rawOffer;
    if (!in_array($offer, ['batteri', 'laddbox', 'sol'], true)) {
        return false;
    }
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($source) : '';
    if (!in_array($company, flow_company_scan_ids(), true)) {
        return false;
    }
    $ids = [flow_notiser_quote_notice_id($offer, $company, '', false)];
    if ($offer === 'sol' && $company === 'hq') {
        $variant = function_exists('flow_auto_sol_variant') ? flow_auto_sol_variant($msg) : '';
        if ($variant === 'kopt' || $variant === 'eget') {
            $ids[] = flow_notiser_quote_notice_id('sol', 'hq', $variant, true);
        } else {
            $ids[] = flow_notiser_quote_notice_id('sol', 'hq', 'kopt', true);
            $ids[] = flow_notiser_quote_notice_id('sol', 'hq', 'eget', true);
        }
    }
    foreach ($ids as $id) {
        if (!flow_notiser_is_on($id)) {
            return false;
        }
    }

    return true;
}


/** Sparad orsak. Tom array, null och tom sträng är projektionens frånvaro, inte en hållning. */
function flow_auto_quote_manual_mark_why(mixed $manual): string
{
    if ($manual === null || $manual === false || $manual === '' || $manual === []) {
        return '';
    }
    if (is_string($manual)) {
        return trim($manual);
    }
    if (!is_array($manual)) {
        return 'okänd orsak';
    }
    $why = trim((string) ($manual['why'] ?? ''));
    if ($why !== '') {
        return $why;
    }
    $line = trim((string) ($manual['line'] ?? ''));

    return $line;
}



/**
 * Tidsgräns för Inkorgens automatik (KOM-118). Bara mejl som tas emot strikt efter gränsen får få automatisk
 * offert, automatisk påminnelse eller svar från auto_on_message. Äldre mejl lämnas till personal utan ny hållning.
 * Live: tiden skrivs en gång vid första anropet efter att koden är på plats (alltså vid eller strax efter deploy),
 * i inkorgens datakatalog, och behålls vid senare deployer. Saknas en giltig stämpel automatiseras inget.
 * Tester ställer in $GLOBALS['_FLOW_INBOX_AUTO_AFTER'] (tests/flow_test_sqlite.php) och skriver då ingen stämpel.
 */
function flow_inbox_auto_after_file(): string
{
    if (!function_exists('flow_inkorg_dir')) {
        return '';
    }
    $dir = rtrim(str_replace('\\', '/', (string) flow_inkorg_dir()), '/');

    return $dir === '' ? '' : $dir . '/inbox_auto_after.txt';
}

/** Läser en giltig unix-tid från stämpelfilen, annars null. */
function flow_inbox_auto_after_read(string $file): ?int
{
    if ($file === '' || !is_readable($file)) {
        return null;
    }
    $raw = trim((string) @file_get_contents($file));
    if ($raw === '') {
        return null;
    }
    $ts = strtotime($raw);

    return $ts === false ? null : $ts;
}

/** Skriver stämpeln en gång. En redan befintlig fil lämnas orörd. */
function flow_inbox_auto_after_stamp(string $file): void
{
    if ($file === '' || is_file($file)) {
        return;
    }
    $dir = dirname($file);
    if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $fh = @fopen($file, 'x');
    if ($fh === false) {
        return;
    }
    if (flock($fh, LOCK_EX)) {
        fwrite($fh, date('c') . "\n");
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}

/** Tidsgränsen som unix-tid. Ett ogiltigt eller saknat värde ger PHP_INT_MAX: ingen automatik alls. */
function flow_inbox_auto_after_ts(): int
{
    $override = $GLOBALS['_FLOW_INBOX_AUTO_AFTER'] ?? null;
    if (is_string($override) && $override !== '') {
        $ts = strtotime($override);

        return $ts === false ? PHP_INT_MAX : $ts;
    }
    $file = flow_inbox_auto_after_file();
    if ($file === '') {
        return PHP_INT_MAX;
    }
    $ts = flow_inbox_auto_after_read($file);
    if ($ts !== null) {
        return $ts;
    }
    flow_inbox_auto_after_stamp($file);
    $ts = flow_inbox_auto_after_read($file);

    return $ts ?? PHP_INT_MAX;
}

/** Mejlets mottagningstid är strikt efter tidsgränsen. Saknad eller oläsbar tid ger false. */
function flow_inbox_auto_msg_ok(array $msg): bool
{
    $at = trim((string) ($msg['received_at'] ?? ''));
    if ($at === '') {
        return false;
    }
    $ts = strtotime($at);

    return $ts !== false && $ts > flow_inbox_auto_after_ts();
}

/** Trådens leadmejl (det offerten gäller) är mottaget efter tidsgränsen. */
function flow_inbox_auto_thread_ok(array $thread): bool
{
    $lead = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    if (!is_array($lead) || $lead === []) {
        $lead = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    }

    return flow_inbox_auto_msg_ok($lead);
}

/** Som flow_inbox_auto_thread_ok för ett trådid. Okänd tråd ger false. */
function flow_inbox_auto_tid_ok(string $tid): bool
{
    $thread = $tid !== '' && function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;

    return is_array($thread) && flow_inbox_auto_thread_ok($thread);
}

/** Manuella beslut (knapparna, utboxens manual_send, självtest) omfattas inte av tidsgränsen. */
function flow_inbox_auto_gate_exempt(): bool
{
    return !empty($GLOBALS['_FLOW_AUTO_SELFTEST'])
        || !empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX'])
        || !empty($GLOBALS['_FLOW_MANUAL_QUOTE_DIRECT']);
}


/**
 * Sparar bara auto_skip. Ingen påminnelse, ingen anteckning och ingen auto_quote_manual.
 * Anropas för ett inkommande lead som hoppas över utan hållning.
 */
function flow_auto_skip_remember_incoming(string $tid, string $why): void
{
    $tid = trim($tid);
    $why = trim($why);
    if ($tid === '' || $why === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    try {
        flow_inkorg_thread_write($tid, static function (array $t) use ($why): array {
            $t['auto_skip'] = ['why' => $why, 'at' => date('c')];
            $t['updated_at'] = date('c');

            return $t;
        });
    } catch (Throwable) {
    }
}


/**
 * Köat bolag mot bolaget vid utskick. Tomt company på äldre rader släpps igenom.
 * En träff håller raden och skickar inget. Bara en sending-rad i utboxen skrivs om till held.
 *
 * @return array<string, mixed>|null
 */
function flow_auto_quote_company_shift(string $tid, string $offer, string $company, bool $dry): ?array
{
    $why = 'bolaget ändrades efter förhandsvisningen';
    if ($tid === '' || $offer === '' || !function_exists('flow_quote_outbox_stored_company')) {
        return null;
    }
    $stored = flow_quote_outbox_stored_company($tid, $offer);
    $live = function_exists('flow_normalize_company') ? (string) (flow_normalize_company($company) ?? '') : trim($company);
    if ($stored === '' || $live === '' || $stored === $live) {
        return null;
    }
    $owned = false;
    $idem = function_exists('flow_quote_outbox_idem') ? flow_quote_outbox_idem($tid, $offer) : '';
    $row = ($idem !== '' && function_exists('flow_quote_outbox_idem_row')) ? flow_quote_outbox_idem_row($idem) : null;
    $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
    $inOutbox = !empty($GLOBALS['_FLOW_QUOTE_OUTBOX_CTX']);
    if (!$dry && $inOutbox && $status === 'sending' && $idem !== '' && function_exists('flow_quote_outbox_mark')) {
        $attempts = function_exists('flow_quote_outbox_attempts') ? flow_quote_outbox_attempts($idem) : 0;
        flow_quote_outbox_mark($idem, 'held', $attempts, 0, $why);
        if (function_exists('flow_quote_outbox_log')) {
            flow_quote_outbox_log($tid, $offer, 'held', $why, $attempts);
        }
        if (function_exists('flow_quote_outbox_inflight_clear')) {
            flow_quote_outbox_inflight_clear($idem);
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error(
                'offert',
                'Offertkön hölls. Bolaget ändrades efter förhandsvisningen. tråd ' . $tid . ', produkt ' . $offer . '.',
                [
                    'fingerprint' => hash('sha256', 'quote-company-shift|' . $tid . '|' . $offer),
                    'dedupe_seconds' => 3600,
                    'skip_request' => true,
                ]
            );
        }
        $fresh = function_exists('flow_quote_outbox_idem_row') ? flow_quote_outbox_idem_row($idem) : null;
        $owned = is_array($fresh) && (string) ($fresh['status'] ?? '') === 'held';
    }

    return [
        'ok' => false,
        'action' => 'hold',
        'why' => $why,
        'sent' => 0,
        'state_owned' => $owned ? 1 : 0,
    ];
}


/**
 * Fel efter ett offert-POST.
 * uncertain: anropet kan ha lämnat oss (curl 28, graph 0, timeout). Det blir 600 s osäker leverans.
 * never: anropet startade inte (curl 6, curl 7, connect). Det får bli vanlig retry.
 * Tom sträng: annat fel, som hålls som förut. HTTP 5xx ingår där.
 *
 * @param array<string, mixed> $sent
 */
function flow_auto_quote_send_fault_kind(array $sent): string
{
    $errno = (int) ($sent['curl_errno'] ?? 0);
    $blob = strtolower(trim((string) ($sent['error'] ?? '') . ' ' . (string) ($sent['curl_error'] ?? '')));
    if ($errno === 0 && preg_match('/curl[_\s-]*errno[=:\s]+(\d+)/', $blob, $match) === 1) {
        $errno = (int) $match[1];
    }
    if ($errno === 28) {
        return 'uncertain';
    }
    if ($errno === 6 || $errno === 7) {
        return 'never';
    }
    $code = array_key_exists('code', $sent) ? (int) $sent['code'] : null;
    if ($code !== null && $code >= 400) {
        return '';
    }
    if (preg_match('/\bgraph\s+([1-9]\d{2})\b/', $blob) === 1) {
        return '';
    }
    $timeout = str_contains($blob, 'timeout') || str_contains($blob, 'timed out');
    $graphZero = preg_match('/\bgraph\s+0\b/', $blob) === 1;
    if ($timeout || $graphZero || ($code === 0 && !empty($sent['transport']))) {
        return 'uncertain';
    }
    if ($errno === 0 && (str_contains($blob, 'could not resolve host')
        || str_contains($blob, "couldn't resolve host")
        || str_contains($blob, 'could not connect')
        || str_contains($blob, "couldn't connect")
        || str_contains($blob, 'failed to connect')
        || str_contains($blob, 'connection refused')
        || str_contains($blob, 'connect-fel'))) {
        return 'never';
    }

    return '';
}


/**
 * Osäker leverans utanför kön. send_once-reservasjonen får ett resultat,
 * så nästa anrop ser en dubblett direkt och väntar inte ut den tomma claimen.
 *
 * @param list<string> $keys
 */
function flow_auto_quote_uncertain_once(string $bucket, array $keys): void
{
    if ($keys === [] || !function_exists('flow_send_once_remember')) {
        return;
    }
    flow_send_once_remember($bucket, $keys, 600, ['uncertain_hold' => 1]);
}


/**
 * Tråden har haft en osäker leverans. Lever kvar efter 600 s så knappen kan
 * läsa Skickat innan ett nytt klick. Samma send_once-tabell som trådnyckeln.
 *
 * @param list<string> $keys
 * @return list<string>
 */
function flow_auto_quote_uncertain_seen_keys(array $keys): array
{
    $out = [];
    foreach ($keys as $key) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        $out[] = hash('sha256', "offert\nthread-seen\n" . $key);
    }

    return $out;
}


/** @param list<string> $keys */
function flow_auto_quote_uncertain_seen_mark(array $keys): void
{
    $seen = flow_auto_quote_uncertain_seen_keys($keys);
    if ($seen === [] || !function_exists('flow_send_once_remember')) {
        return;
    }
    flow_send_once_remember('offert', $seen, 30 * 86400, ['uncertain_seen' => 1]);
}


/** @param list<string> $keys */
function flow_auto_quote_uncertain_seen(array $keys): bool
{
    if ($keys === [] || !function_exists('flow_send_once_peek')) {
        return false;
    }
    $prior = flow_send_once_peek('offert', flow_auto_quote_uncertain_seen_keys($keys), 30 * 86400);

    return is_array($prior) && !empty($prior['uncertain_seen']);
}


function flow_auto_quote_once_is_uncertain(?array $prior): bool
{
    return is_array($prior) && !empty($prior['uncertain_hold']);
}


/** @return array{ok:false,sent:int,action:string,why:string,uncertain_hold:int} */
function flow_auto_quote_uncertain_hold(): array
{
    return [
        'ok' => false,
        'sent' => 0,
        'action' => 'hold',
        'why' => 'osäker leverans',
        'uncertain_hold' => 1,
    ];
}

/** Maskerad adress för loggtext (sent_hold). */
function flow_auto_sent_graph_mask(string $rcpt): string
{
    $masked = function_exists('flow_lead_mask_email') ? flow_lead_mask_email($rcpt) : '';

    return $masked !== '' ? $masked : '***';
}
