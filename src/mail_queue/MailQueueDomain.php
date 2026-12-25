<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/MailQueueRepository.php';
require_once __DIR__ . '/MailTransport.php';
require_once __DIR__ . '/AttachmentRefs.php';

/**
 * Regler för mejlkön: typ, dubblett, tak, reserv och avsändare.
 * Läser och skriver genom repositoryt. Utskicket går genom porten,
 * utom den befintliga testkroken _FLOW_MAIL_QUEUE_SEND som vinner.
 * send_guard.php rörs inte. Jobbets fält lämnas, även negativa belopp.
 */

const FLOW_MAIL_QUEUE_TYPES = ['offert', 'motesbekraftelse', 'inkorg_svar', 'ovrigt'];
const FLOW_MAIL_QUEUE_BATCH = 5;
const FLOW_MAIL_QUEUE_MAX_WAITING = 10;
const FLOW_MAIL_QUEUE_STALE_SECONDS = 600;
/** Minsta tid kvar före en rad från ticken: en Graph-sändning kan ta flera sekunder. */
const FLOW_MAIL_QUEUE_ROW_MIN_SEC = 4.0;
const FLOW_MAIL_QUEUE_FALLBACK_SECONDS = 600;
/** Samma svar (mottagare, typ, tråd, ämne, jobb) inom så många sekunder är ett dubbelklick. */
const FLOW_MAIL_QUEUE_TWIN_SECONDS = 600;
const FLOW_MAIL_QUEUE_RELEASE_MAX = 10;

/** Offertloggens fönster (7 dagar). offert_logg.php laddas inte alltid i mejlkön, så 7 är reserv. */
function flow_mail_queue_dup_days(): int
{
    return function_exists('flow_offert_logg_fonster_dagar') ? flow_offert_logg_fonster_dagar() : 7;
}

function flow_mail_queue_now(): int
{
    $t = $GLOBALS['_FLOW_MAIL_QUEUE_NOW'] ?? null;

    return is_int($t) ? $t : time();
}

function flow_mail_queue_stamp(?int $ts = null): string
{
    return date('Y-m-d H:i:s', $ts ?? flow_mail_queue_now());
}

function flow_mail_queue_pdo(): ?PDO
{
    $pdo = $GLOBALS['_FLOW_MAIL_QUEUE_PDO'] ?? null;
    if (!$pdo instanceof PDO) {
        $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    }
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        flow_mail_queue_ensure($pdo);
    } catch (Throwable) {
        return null;
    }

    return $pdo;
}

function flow_mail_queue_ensure(PDO $pdo): void
{
    flow_mail_queue_repo($pdo)->ensure();
}

/** Sant när tråden har någon rad i mejlkön (aktuell tenant). Fel och okänd tråd ger falskt. */
function flow_mail_queue_thread_has(string $tid): bool
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return false;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        return flow_mail_queue_repo($pdo)->threadHas($tid);
    } catch (Throwable) {
        return false;
    }
}

function flow_mail_queue_state_get(PDO $pdo, string $k): string
{
    $v = flow_mail_queue_repo($pdo)->stateGet($k);

    return is_string($v) ? $v : '';
}

function flow_mail_queue_state_set(PDO $pdo, string $k, string $v): void
{
    flow_mail_queue_repo($pdo)->stateSet($k, $v);
}

/** Bara tickloggens egna rader (tlog/tdet). Flaggor och lås rörs aldrig. */
function flow_mail_queue_state_delete(PDO $pdo, string $k): void
{
    if (preg_match('/^t(?:log|det)\d{15}$/', $k) !== 1) {
        return;
    }
    flow_mail_queue_repo($pdo)->stateDelete($k);
}

function flow_mail_queue_truthy(mixed $v): bool
{
    if (is_bool($v)) {
        return $v;
    }

    return in_array(strtolower(trim((string) $v)), ['1', 'true', 'on', 'yes', 'ja'], true);
}

/** Global > env > mail_queue_state. Standard av. */
function flow_mail_queue_flag(string $name): bool
{
    if (array_key_exists($name, $GLOBALS)) {
        return flow_mail_queue_truthy($GLOBALS[$name]);
    }
    $env = getenv($name);
    if (is_string($env) && $env !== '') {
        return flow_mail_queue_truthy($env);
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        return flow_mail_queue_truthy(flow_mail_queue_state_get($pdo, $name));
    } catch (Throwable) {
        return false;
    }
}

function flow_mail_queue_enabled(): bool
{
    return flow_mail_queue_flag('MAIL_QUEUE_ENABLED');
}

/** Kill switch. Pausad kö tar fortfarande emot mejl men släpper inget. */
function flow_mail_queue_paused(): bool
{
    return flow_mail_queue_flag('MAIL_QUEUE_PAUSED');
}

function flow_mail_queue_set_paused(bool $paused): array
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas'];
    }
    flow_mail_queue_state_set($pdo, 'MAIL_QUEUE_PAUSED', $paused ? '1' : '0');

    return ['ok' => true, 'paused' => $paused];
}

/** Slår på eller av kön i mail_queue_state. Global och env vinner fortfarande. */
function flow_mail_queue_set_enabled(bool $enabled): array
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas'];
    }
    flow_mail_queue_state_set($pdo, 'MAIL_QUEUE_ENABLED', $enabled ? '1' : '0');

    return ['ok' => true, 'enabled' => flow_mail_queue_enabled()];
}

/**
 * Typ från gate-kontexten.
 * @param array<string,mixed> $context
 */
function flow_mail_queue_classify(array $context): string
{
    $handler = (string) ($context['handler'] ?? '');
    $template = (string) ($context['template'] ?? '');
    $args = is_array($context['job'] ?? null) ? $context['job'] : [];
    $opts = is_array($args['opts'] ?? null) ? $args['opts'] : [];
    $qg = is_array($opts['quote_guard'] ?? null) ? $opts['quote_guard'] : [];
    if ($qg !== [] && (string) ($qg['kind'] ?? 'offert') === 'offert') {
        return 'offert';
    }
    if ($template === 'booking_notice') {
        return 'motesbekraftelse';
    }
    if (in_array($template, ['svar', 'nytt'], true) && in_array($handler, ['graph_reply', 'graph_send', 'outbound', 'gp_send'], true)) {
        return 'inkorg_svar';
    }

    return 'ovrigt';
}

/**
 * Inre anrop (t.ex. outbound -> gp_send) ska inte köas igen: det yttre anropet
 * har redan passerat. Räknar transportfunktioner på stacken.
 */
function flow_mail_queue_nested_call(): bool
{
    $names = ['flow_system_mail_send', 'flow_outbound_graph_send', 'flow_gp_send', 'flow_graph_send', 'flow_graph_reply', 'flow_email_send'];
    $n = 0;
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $f) {
        if (in_array((string) ($f['function'] ?? ''), $names, true)) {
            $n++;
        }
    }

    return $n > 1;
}

/** @param array<string,mixed> $context */
function flow_mail_queue_should_intercept(string $channel, array $context): bool
{
    if ($channel !== 'email' || !empty($GLOBALS['_FLOW_MAIL_QUEUE_DRAIN'])) {
        return false;
    }
    // Manuell Skicka i kundkortet går direkt via Graph i samma anrop (Jonathan 29/11). Kön är bara för automatiska utskick.
    if (!empty($GLOBALS['_FLOW_MANUAL_QUOTE_DIRECT'])) {
        return false;
    }
    $handler = (string) ($context['handler'] ?? '');
    // Gamla email_hs-jobb köas aldrig här.
    if ($handler === '' || $handler === 'email_hs' || $handler === 'sms') {
        return false;
    }
    if (!flow_mail_queue_enabled()) {
        return false;
    }
    if (flow_mail_queue_classify($context) === 'ovrigt') {
        return false;
    }
    // En bilaga som aldrig kan byggas om (kind missing) kan inte köas: den gamla vägen skickar med lokala bytes.
    if (flow_mail_att_job_missing($handler, is_array($context['job'] ?? null) ? $context['job'] : []) !== '') {
        return false;
    }

    return !flow_mail_queue_nested_call();
}

/** @param array<string,mixed> $args */
function flow_mail_queue_meta(string $handler, array $args): array
{
    $opts = is_array($args['opts'] ?? null) ? $args['opts'] : [];
    $qg = is_array($opts['quote_guard'] ?? null) ? $opts['quote_guard'] : [];
    $subject = (string) ($args['subject'] ?? $opts['subject'] ?? '');
    $company = (string) ($args['company'] ?? $opts['company'] ?? '');
    $sender = (string) ($opts['person_email'] ?? $opts['from_email'] ?? $args['email'] ?? '');
    $thread = (string) ($qg['thread_id'] ?? $opts['thread_id'] ?? $args['thread_id'] ?? '');
    if ($handler === 'system_mail') {
        $subject = (string) ($opts['subject'] ?? '');
    }

    return [
        'subject' => mb_substr($subject, 0, 250),
        'company' => $company,
        'sender' => $sender,
        'thread_id' => $thread,
        'product' => (string) ($qg['offer'] ?? $qg['product'] ?? ''),
    ];
}

function flow_mail_queue_norm_email(string $email): string
{
    return strtolower(trim($email));
}

/**
 * Loggar ett utskick som redan gått iväg. Raden är sent, så dräneringen tar den inte.
 */
function flow_mail_queue_log_sent(string $recipient, string $sender, string $subject, string $threadId, string $company, string $product): void
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    $rcpt = flow_mail_queue_norm_email($recipient);
    $threadId = trim($threadId);
    if ($rcpt === '' || $threadId === '' || str_contains($threadId, '@')) {
        return;
    }
    try {
        flow_mail_queue_repo($pdo)->logSent(
            flow_mail_queue_stamp(),
            $rcpt,
            mb_substr($sender, 0, 191),
            mb_substr($subject, 0, 250),
            mb_substr($threadId, 0, 191),
            mb_substr($company, 0, 32),
            mb_substr($product, 0, 32),
            flow_mail_queue_stamp() . ' skickad direkt'
        );
    } catch (Throwable) {
    }
}

/**
 * Produktfamilj som gamla vägen (flow_offer_product_family):
 * sol (även sol+batteri), laddbox eller batteri. '' när okänd.
 */
function flow_mail_queue_product_family(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (function_exists('flow_offer_product_family')) {
        $f = flow_offer_product_family($raw);
        if ($f !== '') {
            return $f;
        }
    }
    $o = mb_strtolower($raw, 'UTF-8');
    if (str_contains($o, 'sol')) {
        return 'sol';
    }
    if (str_contains($o, 'ladd') || str_contains($o, 'elbil')) {
        return 'laddbox';
    }
    if (str_contains($o, 'batteri')) {
        return 'batteri';
    }

    return '';
}

function flow_mail_queue_append_log(PDO $pdo, int $id, string $line): void
{
    flow_mail_queue_repo($pdo)->appendLog($id, flow_mail_queue_stamp() . ' ' . $line);
}

/**
 * Har kundmejlet fått offert på samma produktfamilj inom offertloggens fönster (7 dagar)?
 * Okänd familj på någon sida räknas som träff.
 */
function flow_mail_queue_offer_recent(PDO $pdo, string $email, int $exceptId = 0, string $product = ''): bool
{
    $since = flow_mail_queue_stamp(flow_mail_queue_now() - flow_mail_queue_dup_days() * 86400);
    $family = flow_mail_queue_product_family($product);
    foreach (flow_mail_queue_repo($pdo)->offerSentProducts(flow_mail_queue_norm_email($email), $since, $exceptId) as $prev) {
        $prevFamily = flow_mail_queue_product_family($prev);
        if ($family === '' || $prevFamily === '' || $prevFamily === $family) {
            return true;
        }
    }

    return false;
}

/**
 * Stopptext när kundens regel (kroken mail_company, del queue_offer_stop) hindrar en offert på produkten och bolaget, annars ''.
 * Flow: sol, även sol+batteri, i Skåne eller Filial offereras inte här (kunder/flow/mail_company.php).
 */
function flow_mail_queue_offer_stop(string $product, string $company): string
{
    $r = function_exists('flow_ext_mail_part')
        ? flow_ext_mail_part('queue_offer_stop', flow_mail_queue_product_family($product), flow_mail_queue_resp_region($company))
        : null;

    return is_string($r) ? $r : '';
}

/** Noterar stoppet i ärendet (Inkorg) när ett tråd-id finns. */
function flow_mail_queue_note_thread(string $threadId, string $text): void
{
    if ($threadId === '') {
        return;
    }
    $hook = $GLOBALS['_FLOW_MAIL_QUEUE_NOTE'] ?? null;
    if (is_callable($hook)) {
        $hook($threadId, $text);

        return;
    }
    // Annars syns raden (status dubblett_stoppad) i ärendets utskickslogg
    // via flow_mail_queue_thread_rows().
}

/**
 * Lägger ett mejl i kön. $job har samma form som send_queue: handler + args.
 * @param array<string,mixed> $job
 * @return array{ok:bool,id:int,status:string,error:?string}
 */
function flow_mail_queue_enqueue(string $type, string $recipient, array $job): array
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'id' => 0, 'status' => '', 'error' => 'Mejlkön saknar SQL.'];
    }
    if (!in_array($type, FLOW_MAIL_QUEUE_TYPES, true)) {
        $type = 'ovrigt';
    }
    $handler = (string) ($job['handler'] ?? '');
    $args = is_array($job['args'] ?? null) ? $job['args'] : [];
    $meta = flow_mail_queue_meta($handler, $args);
    $rcpt = flow_mail_queue_norm_email($recipient);
    $status = 'waiting';
    $log = 'köad';
    $stop = $type === 'offert' ? flow_mail_queue_offer_stop((string) $meta['product'], (string) $meta['company']) : '';
    $packed = base64_encode(serialize(['handler' => $handler, 'args' => $args]));
    if ($type !== 'offert') {
        // Dubbelklick: samma jobb väntar redan. Offerter har sin egen dubblettregel.
        $twin = flow_mail_queue_repo($pdo)->findWaitingTwin($rcpt, $type, (string) $meta['thread_id'], (string) $meta['subject'], $packed, flow_mail_queue_stamp(flow_mail_queue_now() - FLOW_MAIL_QUEUE_TWIN_SECONDS));
        if ($twin > 0) {
            return ['ok' => true, 'id' => $twin, 'status' => 'waiting', 'error' => null];
        }
    }
    if ($stop !== '') {
        $status = 'stoppad';
        $log = $stop;
    } elseif ($type === 'offert' && flow_mail_queue_offer_recent($pdo, $rcpt, 0, (string) $meta['product'])) {
        $status = 'dubblett_stoppad';
        $log = 'Dubblett stoppad (offert på samma produkt inom ' . flow_mail_queue_dup_days() . ' dagar)';
    }
    $id = flow_mail_queue_repo($pdo)->insert(
        flow_mail_queue_stamp(),
        $type,
        $status,
        $rcpt,
        (string) $meta['sender'],
        (string) $meta['subject'],
        (string) $meta['thread_id'],
        (string) $meta['company'],
        (string) $meta['product'],
        $handler,
        $status === 'waiting' ? $packed : null,
        flow_mail_queue_stamp() . ' ' . $log
    );
    if ($status === 'stoppad') {
        flow_mail_queue_note_thread((string) $meta['thread_id'], $stop . '.');

        return ['ok' => false, 'id' => $id, 'status' => $status, 'error' => $stop];
    }
    if ($status === 'dubblett_stoppad') {
        flow_mail_queue_note_thread((string) $meta['thread_id'], 'Offert stoppad: dubblett stoppad (kunden fick offert på samma produkt inom ' . flow_mail_queue_dup_days() . ' dagar).');

        return ['ok' => false, 'id' => $id, 'status' => $status, 'error' => 'dubblett stoppad'];
    }

    return ['ok' => true, 'id' => $id, 'status' => $status, 'error' => null];
}

/** Gate-svar för köat/stoppat mejl. Samma form som send_queue. */
function flow_mail_queue_gate_result(array $enq): array
{
    if (!empty($enq['ok'])) {
        $id = (string) $enq['id'];

        return ['ok' => true, 'path' => 'queued', 'error' => null, 'id' => $id, 'queued' => true, 'mail_queue' => true];
    }

    return ['ok' => false, 'path' => '', 'error' => (string) ($enq['error'] ?? 'Mejlkön tog inte emot mejlet.'), 'id' => '', 'mail_queue' => true];
}

function flow_mail_queue_resp_product(string $offer): string
{
    $o = strtolower($offer);
    if (str_contains($o, 'batteri')) {
        return 'batteri';
    }
    if (str_contains($o, 'ladd')) {
        return 'laddbox';
    }
    if (str_contains($o, 'sol')) {
        return 'sol';
    }

    return '';
}

function flow_mail_queue_resp_region(string $company): string
{
    $r = function_exists('flow_ext_mail_part') ? flow_ext_mail_part('queue_region', $company) : null;

    return is_string($r) && $r !== '' ? $r : 'stockholm';
}

/** Offertens avsändare från Användare-tabellen. '' om ingen är satt. */
function flow_mail_queue_offer_sender(string $offer, string $company): string
{
    $product = flow_mail_queue_resp_product($offer);
    if ($product === '' || !function_exists('flow_user_responsibility_for')) {
        return '';
    }
    $who = flow_user_responsibility_for($product, flow_mail_queue_resp_region($company), 'sender');
    if ($who === '') {
        return '';
    }
    if (filter_var($who, FILTER_VALIDATE_EMAIL)) {
        return strtolower($who);
    }
    $email = '';
    if (function_exists('flow_people')) {
        foreach (flow_people() as $p) {
            if (is_array($p) && strcasecmp((string) ($p['id'] ?? ''), $who) === 0) {
                $email = (string) ($p['email'] ?? '');
                break;
            }
        }
    }
    if ($email === '' && function_exists('flow_gp_person_email')) {
        $email = flow_gp_person_email($who, $company !== '' ? $company : null);
    }

    return filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '';
}

/**
 * Sätter offertens avsändare i jobbet.
 * @param array<string,mixed> $job
 * @return array<string,mixed>
 */
function flow_mail_queue_prepare_job(array $job, string $type, string $sender): array
{
    $args = is_array($job['args'] ?? null) ? $job['args'] : [];
    $handler = (string) ($job['handler'] ?? '');
    // Bilagorna lagras som referens i kön och byggs om här, före all sändning.
    $rebuilt = flow_mail_att_rebuild_job($handler, $args);
    if (!$rebuilt['ok']) {
        $job['_rebuild_error'] = $rebuilt['file'];

        return $job;
    }
    $args = $rebuilt['args'];
    if ($handler === 'system_mail') {
        $opts = is_array($args['opts'] ?? null) ? $args['opts'] : [];
        if ($type === 'offert' && $sender !== '') {
            $opts['from_email'] = $sender;
            if (is_array($opts['quote_guard'] ?? null)) {
                $opts['quote_guard']['from'] = $sender;
            }
        }
        $args['opts'] = $opts;
    } elseif ($type === 'offert' && $sender !== '') {
        if ($handler === 'gp_send') {
            $args['email'] = $sender;
        } else {
            $opts = is_array($args['opts'] ?? null) ? $args['opts'] : [];
            $opts['person_email'] = $sender;
            if (is_array($opts['quote_guard'] ?? null)) {
                $opts['quote_guard']['from'] = $sender;
            }
            $args['opts'] = $opts;
        }
    }
    $job['args'] = $args;

    return $job;
}

function flow_mail_queue_waiting(PDO $pdo): int
{
    return flow_mail_queue_repo($pdo)->waitingCount();
}

function flow_mail_queue_oldest_age(PDO $pdo): int
{
    $v = flow_mail_queue_repo($pdo)->oldestWaitingCreatedAt();
    if (!is_string($v) || $v === '') {
        return 0;
    }
    $t = strtotime($v);

    return $t === false ? 0 : max(0, flow_mail_queue_now() - $t);
}

/** Nödbromsen i send_guard gäller även kön. */
function flow_mail_queue_brake_on(PDO $pdo): bool
{
    if (!function_exists('flow_send_guard_state')) {
        return false;
    }
    try {
        return (int) (flow_send_guard_state($pdo)['killed'] ?? 0) === 1;
    } catch (Throwable) {
        return false;
    }
}

/** @return array<string,mixed> */
function flow_mail_queue_status(): array
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas'];
    }
    $waiting = flow_mail_queue_waiting($pdo);
    $age = flow_mail_queue_oldest_age($pdo);
    $repo = flow_mail_queue_repo($pdo);
    $now = flow_mail_queue_now();

    return [
        'ok' => true,
        'enabled' => flow_mail_queue_enabled(),
        'paused' => flow_mail_queue_paused(),
        'waiting' => $waiting,
        'oldest_age_s' => $age,
        'stopped' => $waiting > FLOW_MAIL_QUEUE_MAX_WAITING,
        'stale' => $waiting > 0 && $age > FLOW_MAIL_QUEUE_STALE_SECONDS,
        'sending_stale' => $repo->countStuckSending(flow_mail_queue_stamp($now - FLOW_MAIL_QUEUE_STALE_SECONDS)),
        'failed_24h' => $repo->countFailedSince(flow_mail_queue_stamp($now - 86400)),
        'last_sent_at' => flow_mail_queue_state_get($pdo, 'last_sent_at'),
        'last_fallback_at' => flow_mail_queue_state_get($pdo, 'last_fallback_at'),
    ];
}

/**
 * Släpper högst $limit väntande mejl, offerter först.
 * Från ticken ges $deadline (KOM-75, #741): före varje rad kollas att minst FLOW_MAIL_QUEUE_ROW_MIN_SEC finns kvar, och
 * rader som inte hinns ligger kvar väntande (inte tagna) till nästa tick. Dör processen mitt i en sändning blir den
 * `sending`-raden `failed` utan nytt försök vid nästa drain när den är äldre än FLOW_MAIL_QUEUE_STALE_SECONDS.
 * Spärren och sändvägen är oförändrade.
 * @return array<string,mixed>
 */
/**
 * Hängande sending (processen dog mitt i sändningen) blir failed, aldrig waiting: mejlet kan ha gått iväg.
 * Billig UPDATE; ticken anropar den före min-tidskontrollen så städningen inte beror på att drainen hinner starta.
 */
function flow_mail_queue_sweep(): int
{
    try {
        $pdo = flow_mail_queue_pdo();
        if (!$pdo instanceof PDO) {
            return 0;
        }

        return flow_mail_queue_repo($pdo)->failStuckSending(flow_mail_queue_stamp(flow_mail_queue_now() - FLOW_MAIL_QUEUE_STALE_SECONDS));
    } catch (Throwable) {
        return 0;
    }
}

function flow_mail_queue_drain(int $limit = FLOW_MAIL_QUEUE_BATCH, string $trigger = 'tick', ?float $deadline = null): array
{
    $out = ['ok' => true, 'trigger' => $trigger, 'sent' => 0, 'failed' => 0, 'dubbletter' => 0, 'skipped' => ''];
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas'] + $out;
    }
    if (flow_mail_queue_paused()) {
        $out['skipped'] = 'paused';

        return $out;
    }
    if (flow_mail_queue_brake_on($pdo)) {
        $out['skipped'] = 'nödbroms';

        return $out;
    }
    $waiting = flow_mail_queue_waiting($pdo);
    if ($waiting > FLOW_MAIL_QUEUE_MAX_WAITING) {
        flow_mail_queue_state_set($pdo, 'stopped_at', flow_mail_queue_stamp());
        $out['skipped'] = 'över ' . FLOW_MAIL_QUEUE_MAX_WAITING . ' väntande';
        $out['waiting'] = $waiting;

        return $out;
    }
    $limit = max(1, min(FLOW_MAIL_QUEUE_BATCH, $limit));
    // Lätta sidor laddar bara kärnan: transporterna (system_mail, outbound, graph) behövs.
    if (!function_exists('flow_system_mail_send') && function_exists('flow_bootstrap_load_files') && function_exists('flow_bootstrap_legacy_files')) {
        try {
            flow_bootstrap_load_files(flow_bootstrap_legacy_files());
        } catch (Throwable) {
        }
    }
    $repo = flow_mail_queue_repo($pdo);
    flow_mail_queue_sweep();
    $rows = $repo->waitingRows($limit);
    foreach ($rows as $row) {
        if ($deadline !== null && $deadline - microtime(true) < FLOW_MAIL_QUEUE_ROW_MIN_SEC) {
            $out['skipped'] = 'tidsgrans';
            break;
        }
        $id = (int) $row['id'];
        if (!$repo->claim($id, flow_mail_queue_stamp())) {
            continue;
        }
        $type = (string) $row['type'];
        $rcpt = (string) $row['recipient'];
        $thread = (string) $row['thread_id'];
        $stop = $type === 'offert' ? flow_mail_queue_offer_stop((string) $row['product'], (string) $row['company']) : '';
        if ($stop !== '') {
            $repo->setStatus($id, 'stoppad');
            flow_mail_queue_append_log($pdo, $id, $stop);
            flow_mail_queue_note_thread($thread, $stop . '.');
            $out['stoppade'] = ($out['stoppade'] ?? 0) + 1;
            continue;
        }
        if ($type === 'offert' && flow_mail_queue_offer_recent($pdo, $rcpt, $id, (string) $row['product'])) {
            $repo->setStatus($id, 'dubblett_stoppad');
            flow_mail_queue_append_log($pdo, $id, 'Dubblett stoppad (samma produkt inom ' . flow_mail_queue_dup_days() . ' dagar)');
            flow_mail_queue_note_thread($thread, 'Offert stoppad: dubblett stoppad (kunden fick offert på samma produkt inom ' . flow_mail_queue_dup_days() . ' dagar).');
            $out['dubbletter']++;
            continue;
        }
        $job = @unserialize(base64_decode((string) $row['job']), ['allowed_classes' => false]);
        if (!is_array($job)) {
            $repo->setStatus($id, 'failed');
            flow_mail_queue_append_log($pdo, $id, 'fel: jobbet går inte att läsa');
            $out['failed']++;
            continue;
        }
        $sender = (string) $row['sender'];
        if ($type === 'offert') {
            $sender = flow_mail_queue_offer_sender((string) $row['product'], (string) $row['company']);
            if ($sender === '') {
                // Tom avsändare i matrisen: ingen auto-offert, inget fel och ingen hållning.
                $repo->setStatus($id, 'stoppad');
                flow_mail_queue_append_log($pdo, $id, 'Stoppad: ingen offert-avsändare i Användare för ' . $row['product'] . '/' . flow_mail_queue_resp_region((string) $row['company']));
                $out['stoppade'] = ($out['stoppade'] ?? 0) + 1;
                continue;
            }
        }
        $job = flow_mail_queue_prepare_job($job, $type, $sender);
        if (isset($job['_rebuild_error'])) {
            $repo->setStatus($id, 'failed');
            flow_mail_queue_append_log($pdo, $id, 'fel: bilagan ' . mb_substr((string) $job['_rebuild_error'], 0, 120) . ' kunde inte byggas om');
            $out['failed']++;
            continue;
        }
        $GLOBALS['_FLOW_MAIL_QUEUE_DRAIN'] = true;
        try {
            $send = $GLOBALS['_FLOW_MAIL_QUEUE_SEND'] ?? null;
            if ($type === 'offert' && $thread !== '' && function_exists('flow_quote_deliver')) {
                $deliverIn = [
                    'thread_id' => $thread,
                    'product' => (string) $row['product'],
                    'force_product' => (string) $row['product'] !== '' ? 1 : 0,
                    'dry' => '0',
                    'automatic' => 1,
                    'deliver_now' => 1,
                    'via' => 'mail_queue',
                ];
                $delivered = flow_quote_deliver($deliverIn + [
                    'sender' => static function () use ($job, $send): array {
                        $replay = is_callable($send)
                            ? $send($job)
                            : flow_mail_queue_transport_port()->deliver($job);

                        return is_array($replay) ? $replay : ['ok' => false, 'error' => 'replay'];
                    },
                ]);
                $went = !empty($delivered['sent'])
                    || ($delivered['action'] ?? '') === 'quoted'
                    || ($delivered['state'] ?? '') === 'done'
                    || !empty($delivered['already_sent']);
                $result = [
                    'ok' => $went,
                    'error' => $went ? '' : (string) ($delivered['why'] ?? $delivered['error'] ?? 'inte skickad'),
                ];
            } else {
                $result = is_callable($send) ? $send($job) : flow_mail_queue_transport_port()->deliver($job);
            }
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            unset($GLOBALS['_FLOW_MAIL_QUEUE_DRAIN']);
        }
        if (!empty($result['ok'])) {
            $repo->markSent($id, flow_mail_queue_stamp(), $sender);
            flow_mail_queue_append_log($pdo, $id, 'skickad (' . $trigger . ')');
            if ($type === 'offert' && $thread !== '' && function_exists('flow_offert_logg_ko_skickad')) {
                // Gräns <= 0 (created_at saknas/ogiltig): hoppa över, efterhandsrättningen tar det med bevis per rad.
                $gransTs = (int) strtotime((string) ($row['created_at'] ?? ''));
                if ($gransTs > 0) {
                    try {
                        flow_offert_logg_ko_skickad($thread, '', (string) $row['product'], 0, $gransTs);
                    } catch (Throwable) {
                    }
                }
            }
            flow_mail_queue_state_set($pdo, 'last_sent_at', flow_mail_queue_stamp());
            $out['sent']++;
        } else {
            $repo->setStatus($id, 'failed');
            flow_mail_queue_append_log($pdo, $id, 'fel: ' . mb_substr((string) ($result['error'] ?? 'okänt'), 0, 300));
            $out['failed']++;
        }
    }

    return $out;
}

/**
 * Åtgärd för fastnade och väntande rader (hook, ingen automatik).
 * pause: de n äldsta väntande raderna flyttas till pausad, så kön under taket släpper igen.
 * release: de n äldsta pausade raderna väntar igen.
 * clear_stale: sending äldre än 600 s blir failed. Inget nytt försök, de kan ha lämnat servern.
 * @return array<string,mixed>
 */
function flow_mail_queue_release(string $action, int $n): array
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas'];
    }
    $repo = flow_mail_queue_repo($pdo);
    $n = max(1, min(FLOW_MAIL_QUEUE_RELEASE_MAX, $n));
    $changed = match ($action) {
        'pause' => $repo->moveOldest('waiting', 'pausad', $n),
        'release' => $repo->moveOldest('pausad', 'waiting', $n),
        'clear_stale' => $repo->failStuckSending(flow_mail_queue_stamp(flow_mail_queue_now() - FLOW_MAIL_QUEUE_STALE_SECONDS)),
        default => null,
    };
    if ($changed === null) {
        return ['ok' => false, 'error' => 'okänd åtgärd: ' . $action];
    }
    flow_mail_queue_state_set($pdo, 'last_release_at', flow_mail_queue_stamp());

    return ['ok' => true, 'action' => $action, 'changed' => $changed];
}

/**
 * Reserv: när sidan används och inget skickats på 10 minuter släpps upp till 5.
 * Sedan väntar reserven 10 minuter igen.
 */
function flow_mail_queue_page_fallback(): array
{
    if (!flow_background_enabled()) {
        return ['ok' => true, 'skipped' => 'bakgrund_av'];
    }
    // HTML-sidvisning: Graph spärras (http 0, blocked=1) och raden skulle bli failed. Tick tömmer kön.
    if (function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
        return ['ok' => true, 'skipped' => 'sidvisning'];
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO || !flow_mail_queue_enabled()) {
        return ['ok' => true, 'skipped' => 'av'];
    }
    $now = flow_mail_queue_now();
    foreach (['last_sent_at', 'last_fallback_at'] as $k) {
        $t = strtotime(flow_mail_queue_state_get($pdo, $k) ?: '1970-01-01');
        if ($t !== false && $t > $now - FLOW_MAIL_QUEUE_FALLBACK_SECONDS) {
            return ['ok' => true, 'skipped' => 'nyligen'];
        }
    }
    if (flow_mail_queue_waiting($pdo) === 0) {
        return ['ok' => true, 'skipped' => 'tom'];
    }
    flow_mail_queue_state_set($pdo, 'last_fallback_at', flow_mail_queue_stamp($now));

    return flow_mail_queue_drain(FLOW_MAIL_QUEUE_BATCH, 'sida');
}

function flow_mail_queue_schedule_fallback(): void
{
    if (!flow_background_enabled()) {
        return;
    }
    if (!empty($GLOBALS['_FLOW_MAIL_QUEUE_SCHEDULED'])) {
        return;
    }
    $GLOBALS['_FLOW_MAIL_QUEUE_SCHEDULED'] = true;
    register_shutdown_function(static function (): void {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            flow_mail_queue_page_fallback();
        } catch (Throwable) {
        }
    });
}

/**
 * Läsning av kö/logg. Filtrerar på status, typ, mottagare, ärende.
 * @param array<string,mixed> $f
 */
function flow_mail_queue_list(array $f = []): array
{
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas'];
    }
    $rows = flow_mail_queue_repo($pdo)->listRows($f);

    return ['ok' => true, 'read_only' => true, 'status' => flow_mail_queue_status(), 'rows' => $rows];
}

/**
 * Ärendets rader i kön (visas i Inkorgs utskickslogg för tråden).
 * @return list<array{time:string,type:string,status:string}>
 */
function flow_mail_queue_thread_rows(string $threadId): array
{
    if ($threadId === '') {
        return [];
    }
    try {
        $pdo = flow_mail_queue_pdo();
        if (!$pdo instanceof PDO) {
            return [];
        }
        $out = [];
        foreach (flow_mail_queue_repo($pdo)->threadRows($threadId) as $r) {
            $out[] = [
                'time' => (string) (($r['sent_at'] ?? '') ?: $r['created_at']),
                'type' => (string) $r['type'],
                'status' => $r['status'] === 'dubblett_stoppad' ? 'dubblett stoppad' : (string) $r['status'],
            ];
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}
