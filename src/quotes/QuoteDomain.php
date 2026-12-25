<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Regler för offertkön. Ingen SQL och inget utskick.
 */

function flow_quote_outbox_now(): string
{
    return function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
}


/** Tar bort adresser och telefonliknande tal. Tråd-id hör hemma i egen kolumn. */
function flow_quote_outbox_reason(string $reason): string
{
    $reason = preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', '', $reason) ?? '';
    $reason = preg_replace('/\+?\d[\d\s().-]{6,}\d/u', '', $reason) ?? '';
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    if (function_exists('mb_substr')) {
        return mb_substr($reason, 0, 160);
    }

    return substr($reason, 0, 160);
}

function flow_quote_outbox_idem(string $tid, string $product, string $given = ''): string
{
    $tid = trim($tid);
    $product = trim($product);
    $given = trim($given);
    if ($given !== '' && !str_contains($given, '@') && str_starts_with($given, $tid . '|')) {
        return function_exists('mb_substr') ? mb_substr($given, 0, 255) : substr($given, 0, 255);
    }
    $key = $tid . '|' . $product;

    return function_exists('mb_substr') ? mb_substr($key, 0, 255) : substr($key, 0, 255);
}



/** Avbruten eller släppt väntan ska kollas mot already_out innan ett nytt mejl. */
function flow_quote_outbox_claim_reason(): string
{
    return (string) ($GLOBALS['_FLOW_QUOTE_OUTBOX_CLAIM_REASON'] ?? '');
}

function flow_quote_outbox_claim_seen(string $status, string $reason): string
{
    if ($status === 'retry' && in_array($reason, ['aborted', 'send_guard_dropped', 'dead', 'tidsgrans', 'uncertain'], true)) {
        return 'sending';
    }

    return $status;
}

/** sent, påminnelse skapad och klar är samma avslut. De ska inte skickas igen. */
function flow_quote_outbox_mail_done(string $status): bool
{
    return in_array($status, ['sent', 'reminder_created', 'done'], true);
}

/**
 * Transport och tidsbudget. De här orsakerna får inte bli held, skipped eller ett tak.
 * Affärsstopp räknas inte.
 */
/**
 * Köhändelsen visar att inget mejl kan ha lämnat oss. Tidsgrans med radens tidsmärken (enter, xai_skip, gate, pdf, render):
 * alla de returerna ligger före steget graph_send. Tidsgrans utan märken (raden släpptes av en annan körning) och allt
 * annat (uncertain, dead, aborted, graph 0, throw …) räknas som möjlig leverans. transport_cap likaså: en rad som hållits
 * på transporttaket går alltid via Skickat-kontrollen.
 */
function flow_quote_outbox_event_presend(string $reason): bool
{
    $flat = strtolower(trim($reason));
    if (in_array($flat, ['', 'klassning', 'offer_send_one', 'requeue', 'tidsgrans_cap'], true)) {
        return true;
    }

    // Märket sent sätts efter Skickat-kontrollen i offertbygget, också före utskicket. graph_send och sent_check är själva utskicket och efterkollen.
    return str_starts_with($flat, 'tidsgrans ') && !str_contains($flat, 'graph_send=') && !str_contains($flat, 'sent_check=');
}

/** Så många gånger får en hållen rad släppas tillbaka automatiskt. Sedan väntar den på en människa. */
function flow_quote_outbox_requeue_max(): int
{
    return 2;
}

function flow_quote_outbox_transport_reason(string $reason): bool
{
    $flat = function_exists('mb_strtolower') ? mb_strtolower(trim($reason)) : strtolower(trim($reason));
    if ($flat === '') {
        return false;
    }
    if (in_array($flat, ['aborted', 'timeout', 'tidsgrans', 'tidsbudget', 'drain', 'budget', 'uncertain', 'dead'], true)) {
        return true;
    }
    foreach ([
        'graph 0',
        'timeout',
        'tidsgrans',
        'tidsgräns',
        'tidsbudget',
        'quote drain',
        'quote budget',
        'kunde inte läsa skickat',
        'utskicket misslyckades',
        'osäker leverans',
    ] as $needle) {
        if (str_contains($flat, $needle)) {
            return true;
        }
    }

    return false;
}

/** Tidsbudget blir aldrig held. Tröskeln larms i stället. */
function flow_quote_outbox_defer_should_hold(string $idem): bool
{
    unset($idem);

    return false;
}

/** Unix-tid. En datumtext som 2026-11-07 02:56:53 får inte bli året 2026. */
function flow_quote_outbox_event_time(mixed $value): int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_float($value)) {
        return (int) $value;
    }
    $text = trim((string) $value);
    if ($text === '') {
        return 0;
    }
    if (preg_match('/^\d{9,12}$/', $text) === 1) {
        return (int) $text;
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $text, $tz);
    if ($dt instanceof DateTimeImmutable) {
        return $dt->getTimestamp();
    }
    $parsed = strtotime($text);

    return $parsed === false ? 0 : $parsed;
}

/** @param array<string, mixed> $row @return array{created_at:int,product:string,status:string,reason:string,attempts:int} */
function flow_quote_outbox_event_public(array $row): array
{
    return [
        'created_at' => flow_quote_outbox_event_time($row['created_at'] ?? 0),
        'product' => (string) ($row['product'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'reason' => flow_quote_outbox_reason((string) ($row['reason'] ?? '')),
        'attempts' => (int) ($row['attempts'] ?? 0),
    ];
}

/** @param array<string, mixed> $in */
function flow_offer_send_one_force_asked(array $in): bool
{
    if (!array_key_exists('force_already_out', $in)) {
        return false;
    }
    $v = $in['force_already_out'];

    return $v === 1 || $v === '1' || $v === true;
}

/** @param array<string, mixed> $in */
function flow_offer_send_one_override_reason(array $in): string
{
    $raw = $in['override_reason'] ?? '';
    if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
        return '';
    }
    $text = trim((string) $raw);
    if ($text === '') {
        return '';
    }

    return function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500);
}

function flow_offer_force_trusted(): bool
{
    return !empty($GLOBALS['_FLOW_OFFER_FORCE_TRUST']);
}

/**
 * Andra vägar får inte bära force_already_out. Fälten släpps bara när kökörningen
 * eller offer_send_one just satt förtroendet.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_offer_force_strip(array $in): array
{
    if (flow_offer_force_trusted()) {
        return $in;
    }
    unset($in['force_already_out'], $in['override_reason']);

    return $in;
}

function flow_offer_force_trust(bool $on): void
{
    if ($on) {
        $GLOBALS['_FLOW_OFFER_FORCE_TRUST'] = true;

        return;
    }
    unset($GLOBALS['_FLOW_OFFER_FORCE_TRUST']);
}

function flow_offer_force_log(string $tid, string $product, string $reason): void
{
    $tid = trim($tid);
    $reason = trim($reason);
    if ($tid === '' || $reason === '' || !function_exists('flow_quote_outbox_log')) {
        return;
    }
    $key = $tid . '|' . trim($product) . '|' . $reason;
    $seen = $GLOBALS['_FLOW_FORCE_LOGGED'] ?? [];
    if (!is_array($seen)) {
        $seen = [];
    }
    if (isset($seen[$key])) {
        return;
    }
    $seen[$key] = true;
    $GLOBALS['_FLOW_FORCE_LOGGED'] = $seen;
    flow_quote_outbox_log($tid, $product, 'override', 'override_reason: ' . $reason, 0);
}

function flow_offer_force_push(string $tid, string $reason): bool
{
    $tid = trim($tid);
    $reason = trim($reason);
    if ($tid === '' || $reason === '') {
        return false;
    }
    $depth = (int) ($GLOBALS['_FLOW_FORCE_SCOPE_DEPTH'] ?? 0);
    if ($depth === 0) {
        $GLOBALS['_FLOW_FORCE_SCOPE'] = ['thread' => $tid, 'reason' => $reason];
    }
    $GLOBALS['_FLOW_FORCE_SCOPE_DEPTH'] = $depth + 1;

    return true;
}

function flow_offer_force_pop(): void
{
    $depth = (int) ($GLOBALS['_FLOW_FORCE_SCOPE_DEPTH'] ?? 0);
    if ($depth <= 1) {
        unset($GLOBALS['_FLOW_FORCE_SCOPE_DEPTH'], $GLOBALS['_FLOW_FORCE_SCOPE']);

        return;
    }
    $GLOBALS['_FLOW_FORCE_SCOPE_DEPTH'] = $depth - 1;
}

/** @return array{on:bool,reason:string,thread:string} */
function flow_offer_force_scope(): array
{
    $scope = $GLOBALS['_FLOW_FORCE_SCOPE'] ?? null;
    if (!is_array($scope)) {
        return ['on' => false, 'reason' => '', 'thread' => ''];
    }
    $thread = trim((string) ($scope['thread'] ?? ''));
    $reason = trim((string) ($scope['reason'] ?? ''));

    return ['on' => $thread !== '' && $reason !== '', 'reason' => $reason, 'thread' => $thread];
}

/** @param array<string, mixed> $in */
function flow_offer_force_push_in(array $in): bool
{
    if (!function_exists('flow_offer_send_one_force_asked') || !flow_offer_send_one_force_asked($in)) {
        return false;
    }
    $reason = function_exists('flow_offer_send_one_override_reason') ? flow_offer_send_one_override_reason($in) : '';
    $tid = trim((string) ($in['thread_id'] ?? $in['thread'] ?? ''));

    return flow_offer_force_push($tid, $reason);
}

/** Hängande queued i sent_log utan mail_queue-rad är inte ett pågående utskick. */
function flow_offer_force_stale_log(string $tid): bool
{
    $scope = flow_offer_force_scope();
    if (!$scope['on'] || $scope['thread'] !== trim($tid)) {
        return false;
    }
    if (function_exists('flow_mail_queue_thread_has') && flow_mail_queue_thread_has($tid)) {
        return false;
    }

    return true;
}

function flow_quote_outbox_defer_limit(): int
{
    return 6;
}

function flow_quote_outbox_defer_window(): int
{
    return 30 * 60;
}

function flow_quote_outbox_send_lease(): int
{
    return 600;
}

/** Förarbetet är slut. SendMail får fortsätta tills väggklockan tar slut. */
function flow_quote_drain_prep_closed(): bool
{
    if (function_exists('flow_quote_drain_row_over_budget') && flow_quote_drain_row_over_budget()) {
        return true;
    }

    return function_exists('flow_quote_drain_leave_for_send') && flow_quote_drain_leave_for_send();
}

/** Förarbete plus sendMail, högst 45 s. Tickens offertplats är den här väggen. */
function flow_quote_drain_wall_sec(): float
{
    $budget = function_exists('flow_quote_drain_budget_sec') ? flow_quote_drain_budget_sec() : 20.0;
    $curl = function_exists('flow_quote_drain_curl_sec') ? (float) flow_quote_drain_curl_sec() : 20.0;

    return min(45.0, $budget + $curl);
}

function flow_quote_outbox_dead_after(): int
{
    $row = function_exists('flow_quote_drain_row_seconds') ? flow_quote_drain_row_seconds() : 120;

    return max(1, $row) * 2;
}

function flow_quote_outbox_circuit_reason(string $reason): bool
{
    return in_array($reason, ['aborted', 'timeout', 'tidsgrans'], true);
}

function flow_quote_outbox_should_hold(int $attempts, string $reason): bool
{
    unset($attempts, $reason);

    return false;
}

function flow_quote_outbox_stuck_row(int $attempts, int $deferred, int $queuedAt, int $deferredAt): bool
{
    if ($deferred >= flow_quote_outbox_defer_limit() || $attempts >= flow_quote_outbox_defer_limit()) {
        return true;
    }
    $since = $queuedAt;
    if ($deferredAt > 0 && ($since < 1 || $deferredAt < $since)) {
        $since = $deferredAt;
    }

    return $since > 0 && (time() - $since) >= flow_quote_outbox_defer_window();
}

function flow_quote_outbox_alert_cause(string $reason): string
{
    $flat = function_exists('mb_strtolower') ? mb_strtolower(trim($reason)) : strtolower(trim($reason));
    if (str_contains($flat, 'token')) {
        return 'token';
    }
    if (preg_match('/graph\s+(\d+)/', $flat, $match) === 1) {
        $code = (int) $match[1];

        return $code === 0 ? 'timeout' : 'http ' . $code;
    }
    if ($flat === 'aborted' || str_contains($flat, 'timeout') || str_contains($flat, 'tidsgrans') || str_contains($flat, 'tidsbudget') || str_contains($flat, 'budget') || str_contains($flat, 'drain')) {
        return 'timeout';
    }

    return 'transport';
}

function flow_quote_drain_class(array $res, int $attempts): string
{
    if (!empty($res['queued']) || ($res['action'] ?? '') === 'waiting') {
        return 'waiting';
    }
    if (!empty($res['sent']) || ($res['action'] ?? '') === 'quoted') {
        return 'sent';
    }
    $action = (string) ($res['action'] ?? '');
    if (!empty($res['already_sent']) || $action === 'closed' || $action === 'blocked_duplicate') {
        return 'skip';
    }
    $why = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) ($res['why'] ?? $res['error'] ?? '')))
        : strtolower(trim((string) ($res['why'] ?? $res['error'] ?? '')));
    $final = [
        'redan skickad',
        'already sent',
        'testlead',
        'offertutskick är av',
        'butiksorder',
        'filial/skåne',
        'help scout',
        'importerat',
        'ingen automatik',
        'manuell åtgärd',
        'kunden har frågor',
        'omklassning',
        'saknar mejl',
        'kundadress',
        'no-reply',
        'formulär',
        'redan mailad',
        'product_mismatch',
        'product_unclassified',
    ];
    foreach ($final as $needle) {
        if ($why !== '' && str_contains($why, $needle)) {
            return 'skip';
        }
    }
    if ($attempts + 1 >= 8) {
        return 'skip';
    }

    return 'retry';
}


/**
 * @param array<string, mixed> $map
 * @return array{total:int,companies:array{hq:int,branch:int,other:int}}
 */
function flow_quote_queue_legacy_counts(array $map): array
{
    $companies = ['hq' => 0, 'branch' => 0, 'other' => 0];
    $total = 0;
    foreach ($map as $tid => $row) {
        if (!is_string($tid) && !is_int($tid)) {
            continue;
        }
        $thread = trim((string) $tid);
        if ($thread === '' || str_contains($thread, '@')) {
            continue;
        }
        if (!is_array($row)) {
            continue;
        }
        $total++;
        $companies[flow_quote_queue_legacy_company($thread, $row)]++;
    }

    return ['total' => $total, 'companies' => $companies];
}


/** @param array<string, mixed> $row */
function flow_quote_queue_legacy_company(string $tid, array $row): string
{
    $company = flow_quote_queue_legacy_company_name($row['company'] ?? null);
    if ($company !== 'other') {
        return $company;
    }
    if ($tid === '' || !function_exists('flow_data_pdo')) {
        return 'other';
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return 'other';
    }
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
        }
        $raw = flow_inbox_threads($pdo)->threadRowJson($tid);
    } catch (Throwable) {
        return 'other';
    }
    if (!is_string($raw) || $raw === '') {
        return 'other';
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return 'other';
    }

    return flow_quote_queue_legacy_company_name($decoded['company'] ?? null);
}

function flow_quote_queue_legacy_company_name(mixed $raw): string
{
    if (function_exists('flow_normalize_company')) {
        $name = flow_normalize_company($raw);

        return $name === 'hq' || $name === 'branch' ? $name : 'other';
    }
    $name = strtolower(trim((string) $raw));

    return $name === 'hq' || $name === 'branch' ? $name : 'other';
}


/** Känd produkt. Tom offert och okänd produkt ger ingen brevlåda. Samma uppslag som utskicket (flow_quote_sender_for). */
function flow_quote_product_sender_email(string $offer, string $company): string
{
    if ($company !== 'hq' && $company !== 'branch') {
        return '';
    }

    return function_exists('flow_quote_sender_for') ? flow_quote_sender_for($offer, $company)['mailbox'] : '';
}

function flow_quote_sender_email(string $offer, string $company, string $ownerEmail): string
{
    $ownerEmail = trim($ownerEmail);
    if ($ownerEmail !== '') {
        return $ownerEmail;
    }

    return flow_quote_product_sender_email($offer, $company);
}


/**
 * @param array<string, mixed> $row
 * @return array{status:string,attempts:int,next_attempt_at:int,reason:string,product:string,guard_job:int,quote_sent_at:int,sender_mailbox:string}
 */
function flow_quote_outbox_row_from(array $row): array
{
    $status = (string) ($row['status'] ?? '');

    return [
        'status' => $status !== '' ? $status : 'absent',
        'attempts' => (int) ($row['attempts'] ?? 0),
        'next_attempt_at' => (int) ($row['next_attempt_at'] ?? 0),
        'reason' => (string) ($row['reason'] ?? ''),
        'product' => (string) ($row['product'] ?? ''),
        'guard_job' => (int) ($row['guard_job'] ?? 0),
        'quote_sent_at' => (int) ($row['quote_sent_at'] ?? 0),
        'sender_mailbox' => (string) ($row['sender_mailbox'] ?? ''),
    ];
}


/** @return array{status:string,attempts:int,next_attempt_at:int,reason:string,product:string} */
function flow_quote_outbox_blank_row(): array
{
    return flow_quote_outbox_row_from(['status' => 'absent']);
}

function flow_quote_outbox_manual_column_missing(Throwable $e): bool
{
    $msg = $e->getMessage();

    return str_contains($msg, 'manual_send')
        || str_contains($msg, 'operator_send')
        || str_contains($msg, 'no such column')
        || str_contains($msg, 'Unknown column');
}


/**
 * Produktfamilj stoppar inte utskicket. Tom sträng släpper alltid igenom.
 */
function flow_quote_outbox_product_blocked(string $tid, string $product): string
{
    unset($tid, $product);

    return '';
}


/**
 * Bara tråd och dry. Produkten är redan samma som klassningen och skickas inte med.
 *
 * @return array{thread_id:string,dry:string}
 */
function flow_quote_outbox_send_input(string $tid, string $product = ''): array
{
    $out = ['thread_id' => $tid, 'dry' => '0'];
    $product = trim($product);
    if ($product !== '') {
        $out['product'] = $product;
        $out['force_product'] = 1;
    }

    return $out;
}


/**
 * Kvarvarande case-håll från sparade etiketter. Inget nät.
 * Anropas bara från offer_send_one. Det är ett manuellt utskick, så Grok-osäkerhet släpps
 * redan i förhandsvisningen. Övriga håll står kvar. Tömningen släpper samma håll bara när manual_send är 1.
 */
function flow_quote_outbox_case_hold(string $tid): string
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return '';
    }
    if (!function_exists('flow_auto_thread_by_id') || !function_exists('flow_inkorg_case_hold_why') || !function_exists('flow_inkorg_case_of')) {
        return '';
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread) || !empty($thread['deleted'])) {
        return '';
    }
    $msg = function_exists('flow_quote_chain_thread_message') ? flow_quote_chain_thread_message($thread) : [];
    $msg = is_array($msg) ? $msg : [];
    $why = flow_inkorg_case_hold_why(flow_inkorg_case_of($msg, $thread));
    if ($why === '') {
        return '';
    }
    if (str_starts_with($why, 'Grok är osäker')) {
        return '';
    }

    return $why;
}


/** OFFER_SEND_ONE_ENABLED. Standard av. Samma källor som övriga flaggor. */
function flow_offer_send_one_enabled(): bool
{
    if (!function_exists('flow_flag_effective')) {
        return false;
    }
    $flag = flow_flag_effective('OFFER_SEND_ONE_ENABLED');

    return (int) ($flag['value'] ?? 0) === 1;
}


/** Synkront utskick bara när test eller CLI sätter flaggan. Annars köas raden. */
function flow_offer_send_one_sync(): bool
{
    // Med offertloggen skickar knappen direkt, utan kö (Jonathan 23/11).
    return !empty($GLOBALS['_FLOW_OFFER_SEND_ONE_SYNC']) || (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa());
}


/** Tom mall, eller en mall utan produkt, stoppar. En namngiven annan produkt gör det inte. */
function flow_quote_guard_names_product(string $template, string $product): bool
{
    $template = function_exists('mb_strtolower') ? mb_strtolower(trim($template)) : strtolower(trim($template));
    $family = function_exists('flow_offer_product_family') ? flow_offer_product_family($product) : '';
    $product = $family !== '' ? $family : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($product) : trim($product));
    if ($product === '' || $template === '') {
        return true;
    }
    $needles = match ($product) {
        'laddbox' => ['laddbox', 'elbil'],
        'batteri' => ['batteri'],
        'sol' => ['sol'],
        'sol+batteri' => ['sol', 'batteri'],
        default => [$product],
    };
    foreach ($needles as $needle) {
        if ($needle !== '' && str_contains($template, $needle)) {
            return true;
        }
    }

    return false;
}


/**
 * Metadata som lades på send_queue-jobbet när offerten köades.
 *
 * @param array<string, mixed> $job
 * @return array{thread_id:string,product:string,quote_idem:string,offer_idem:string,from:string,via:string,actor:string,kind:string,offer:string,idem_keys:list<string>,party:array<string,mixed>}|null
 */
function flow_quote_guard_meta_from_job(array $job): ?array
{
    $args = is_array($job['args'] ?? null) ? $job['args'] : [];
    $opts = is_array($args['opts'] ?? null) ? $args['opts'] : [];
    $guard = $opts['quote_guard'] ?? ($args['quote_guard'] ?? null);
    if (!is_array($guard)) {
        return null;
    }
    $tid = trim((string) ($guard['thread_id'] ?? $guard['thread'] ?? ''));
    $product = trim((string) ($guard['product'] ?? ''));
    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
        return null;
    }
    $quoteIdem = trim((string) ($guard['quote_idem'] ?? ''));
    if ($quoteIdem === '') {
        $quoteIdem = flow_quote_outbox_idem($tid, $product);
    }
    $offerIdem = trim((string) ($guard['offer_idem'] ?? ''));
    if ($offerIdem === '') {
        $offerIdem = $quoteIdem;
    }
    $keys = [];
    foreach ((array) ($guard['idem_keys'] ?? []) as $key) {
        if (is_string($key) && $key !== '') {
            $keys[] = $key;
        }
    }
    $party = is_array($guard['party'] ?? null) ? $guard['party'] : [];

    return [
        'thread_id' => $tid,
        'product' => $product,
        'quote_idem' => $quoteIdem,
        'offer_idem' => $offerIdem,
        'from' => trim((string) ($guard['from'] ?? '')),
        'via' => trim((string) ($guard['via'] ?? 'manual')) !== '' ? trim((string) ($guard['via'] ?? 'manual')) : 'manual',
        'actor' => trim((string) ($guard['actor'] ?? 'hook')) !== '' ? trim((string) ($guard['actor'] ?? 'hook')) : 'hook',
        'kind' => trim((string) ($guard['kind'] ?? 'offert')) !== '' ? trim((string) ($guard['kind'] ?? 'offert')) : 'offert',
        'offer' => trim((string) ($guard['offer'] ?? $product)),
        'idem_keys' => $keys,
        'party' => $party,
    ];
}


/** Unix-tid från heltal, siffra eller datum. Tomt och ogiltigt blir null. */
function flow_quote_outbox_window_bound(mixed $raw): ?int
{
    if (is_int($raw)) {
        return $raw;
    }
    if (is_float($raw)) {
        return (int) $raw;
    }
    if (!is_string($raw)) {
        return null;
    }
    $raw = trim($raw);
    if ($raw === '' || str_contains($raw, '@')) {
        return null;
    }
    if (preg_match('/^\d+$/', $raw) === 1) {
        return (int) $raw;
    }
    $parsed = strtotime($raw);

    return $parsed === false ? null : $parsed;
}


/**
 * @return array<string, mixed>
 */
function flow_quote_outbox_manual_blank(bool $dry): array
{
    return [
        'ok' => false,
        'dry' => $dry ? 1 : 0,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'error' => '',
        'marked' => 0,
        'would_mark' => 0,
        'no_evidence' => 0,
        'already' => 0,
        'rows' => [],
        'undo_id' => '',
    ];
}


/**
 * @param list<array{thread_id:string,idem:string,result:string}> $rows
 * @return list<array{thread_id:string,idem:string,result:string}>
 */
function flow_quote_outbox_manual_public(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $tid = (string) ($row['thread_id'] ?? '');
        $idem = (string) ($row['idem'] ?? '');
        if ($tid === '' || $idem === '' || str_contains($tid, '@') || str_contains($idem, '@')) {
            continue;
        }
        $out[] = [
            'thread_id' => $tid,
            'idem' => $idem,
            'result' => (string) ($row['result'] ?? ''),
        ];
    }
    usort($out, static function (array $a, array $b): int {
        return [$a['thread_id'], $a['idem']] <=> [$b['thread_id'], $b['idem']];
    });

    return $out;
}

