<?php

declare(strict_types=1);

/**
 * Ortsbudget, cachad ort och ort på bakgrunden.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Tidsbox för ett uppslag i sidans request. Längre än så blockerar påminnelsesidan. */
const FLOW_REMINDER_ORT_REQUEST_SECONDS = 1.5;
/** Tidsbox för uppslag efter svaret eller i tick. */
const FLOW_REMINDER_ORT_BACKGROUND_SECONDS = 8.0;
/** Ett uppslag som bröt tidsboxen cachas som miss så här mycket kortare än FLOW_REMINDER_ORT_MISS_TTL. */
const FLOW_REMINDER_ORT_TIMEOUT_TTL = 600;

function flow_reminder_ort_lookup_budget(?int $reset = null): int
{
    if ($reset !== null) {
        $GLOBALS['_FLOW_REMINDER_ORT_BUDGET'] = $reset;
    }
    if (!array_key_exists('_FLOW_REMINDER_ORT_BUDGET', $GLOBALS)) {
        $GLOBALS['_FLOW_REMINDER_ORT_BUDGET'] = FLOW_REMINDER_ORT_LOOKUPS_PER_REQUEST;
    }
    return (int) $GLOBALS['_FLOW_REMINDER_ORT_BUDGET'];
}

/** Var uppslaget görs: 'request' (sidan), 'efter_svar' (efter fastcgi_finish_request) eller 'tick'. */
function flow_reminder_ort_mode(): string
{
    return (string) ($GLOBALS['_FLOW_ORT_MODE'] ?? 'request');
}

/** Sätter läget och returnerar det förra, så anroparen kan återställa det i finally. */
function flow_reminder_ort_mode_set(string $mode): string
{
    $prev = flow_reminder_ort_mode();
    $GLOBALS['_FLOW_ORT_MODE'] = $mode;
    return $prev;
}

/** Kan uppslaget läggas efter svaret i stället för i sidans request? */
function flow_reminder_ort_can_finish(): bool
{
    return function_exists('fastcgi_finish_request');
}

/** Marginal före ett bakgrundsjobbs deadline: nätanrop får inte pågå in i den (Loopia dödar PHP vid 25 s). */
const FLOW_BACKGROUND_DEADLINE_MARGIN_SEC = 2.0;

/**
 * Tid i offertko som uppslag lämnar kvar åt bygge och utskick: samma 9 s som flow_quote_drain_min_prep_sec. Leadsteget får då ca 10 s
 * uppslagstid. xAI-svaret skyddas separat av flow_quote_drain_xai_blocked (kräver ≥16 s kvar för anropet).
 */
const FLOW_OFFERTKO_LOOKUP_RESERVE_SEC = 9.0;

/**
 * Klassningsjobbet (_FLOW_CLASSIFY_JOB): uppslag stängs senast så här många sekunder efter requestens start (minus marginalen),
 * oavsett jobbets egen deadline. Jobbet har 22 s och larmgränsen är 20 s; en klassning gick på 22 s när adress-/geocode-arbete åt tiden.
 */
const FLOW_KLASSNING_LOOKUP_SOFT_SEC = 14.0;

/**
 * Sista tidpunkt för nya nätanrop i ett bakgrundsjobb (klassning, offertkö, tick), annars null.
 * Jobben sätter _FLOW_TICK_PHP_DEADLINE respektive _FLOW_QUOTE_DRAIN_DEADLINE (epoch-sekunder, float). Den tidigaste gäller.
 * Kön för Lantmäteri-uppslag har egen deadline (_FLOW_LM_QUEUE_DEADLINE): då gäller den, inte den här.
 */
function flow_background_deadline(): ?float
{
    if (is_float($GLOBALS['_FLOW_LM_QUEUE_DEADLINE'] ?? null)) {
        return null;
    }
    $min = null;
    foreach (['_FLOW_TICK_PHP_DEADLINE', '_FLOW_QUOTE_DRAIN_DEADLINE'] as $key) {
        $value = $GLOBALS[$key] ?? null;
        if (is_int($value) || is_float($value)) {
            $value = (float) $value;
            // Jobbet offertko: adress- och Lantmäteriuppslag är bara förarbete. De stängs så tidigt att xAI-svaret och
            // utskicket får sin tid kvar (9 s, se konstanten; xAI-svaret skyddas av flow_quote_drain_xai_blocked). Ticken och klassningen oförändrade.
            if ($key === '_FLOW_QUOTE_DRAIN_DEADLINE' && !empty($GLOBALS['_FLOW_QUOTE_DRAIN_OWN_JOB'])) {
                $value -= FLOW_OFFERTKO_LOOKUP_RESERVE_SEC;
            }
            // Klassningsjobbet: mjuk gräns från requestens start, så uppslagen stänger före larmgränsen. Offertko och ticken oförändrade.
            if ($key === '_FLOW_TICK_PHP_DEADLINE' && !empty($GLOBALS['_FLOW_CLASSIFY_JOB']) && function_exists('flow_tick_request_started')) {
                $value = min($value, flow_tick_request_started() + FLOW_KLASSNING_LOOKUP_SOFT_SEC);
            }
            $min = $min === null ? $value : min($min, $value);
        }
    }

    return $min === null ? null : $min - FLOW_BACKGROUND_DEADLINE_MARGIN_SEC;
}

/**
 * Tak i hela sekunder för ett nätanrop i uppslaget: min(default, sekunder kvar i tidsboxen, sekunder kvar till
 * bakgrundsjobbets deadline minus marginal). 0 = tiden är slut (anropet ska inte göras). Utan tidsbox och bakgrundsjobb: default.
 * Markeras _FLOW_ORT_TIMED_OUT bara när tidsboxens tid faktiskt är slut (anropet nekas). Att taket
 * bara är lägre än default gör inte uppslaget avbrutet: det avgörs efter anropet i timebox().
 */
function flow_reminder_ort_timeout_cap(int $default): int
{
    $deadline = $GLOBALS['_FLOW_ORT_DEADLINE'] ?? null;
    $background = flow_background_deadline();
    if (!is_float($deadline) && $background === null) {
        return $default;
    }
    $cap = $default;
    if (is_float($deadline)) {
        $left = (int) floor($deadline - microtime(true));
        if ($left < 1) {
            $GLOBALS['_FLOW_ORT_TIMED_OUT'] = true;
        }
        $cap = min($cap, $left);
    }
    if ($background !== null) {
        $cap = min($cap, (int) floor($background - microtime(true)));
    }

    return max(0, $cap);
}

/**
 * Påminnelsesidan (index.php sätter _FLOW_LM_PAGE_NO_SYNC) får inte göra synkrona Lantmäteri-anrop i sidans request.
 * Då undantar ortens tidsbox inte taket. Läget efter_svar och tick styrs som förut.
 */
function flow_lm_page_no_sync(): bool
{
    return !empty($GLOBALS['_FLOW_LM_PAGE_NO_SYNC']) && flow_reminder_ort_mode() === 'request';
}

/** Högsta antal Lantmäteri-adressuppslag (fritext) per bakgrundsjobb eller request med tak. Kan ändras i settings: lm.background_max_calls. */
const FLOW_LM_BACKGROUND_MAX_CALLS = 2;

/**
 * Tak för antal adressuppslag mot Lantmäteriet i den här requesten, annars null (inget tak).
 * Satt av requesten själv: _FLOW_LM_FOREGROUND_MAX (index.php sätter 0 för listrendering i påminnelser och 2 för
 * åtgärder). Annars gäller FLOW_LM_BACKGROUND_MAX_CALLS i bakgrundsjobb (tick, klassning, offertkö). Ortens tidsbox,
 * Lantmäteri-kön och bekräftat uppslag (_FLOW_BEKRAFTA_LOOKUP) har egna gränser och får inget tak här. Användare som
 * skriver (suggest) och sidor utan bakgrundsjobb påverkas aldrig.
 */
function flow_lm_request_cap(): ?int
{
    if (is_float($GLOBALS['_FLOW_LM_QUEUE_DEADLINE'] ?? null) || (is_float($GLOBALS['_FLOW_ORT_DEADLINE'] ?? null) && !flow_lm_page_no_sync()) || !empty($GLOBALS['_FLOW_BEKRAFTA_LOOKUP'])) {
        return null;
    }
    $set = $GLOBALS['_FLOW_LM_FOREGROUND_MAX'] ?? null;
    if (is_int($set)) {
        return max(0, $set);
    }
    if (flow_background_deadline() === null) {
        return null;
    }
    if (!array_key_exists('_FLOW_LM_BG_MAX_CACHED', $GLOBALS)) {
        $raw = function_exists('flow_lm_setting') ? flow_lm_setting('lm.background_max_calls') : null;
        $GLOBALS['_FLOW_LM_BG_MAX_CACHED'] = is_string($raw) && is_numeric(trim($raw)) ? max(0, (int) trim($raw)) : FLOW_LM_BACKGROUND_MAX_CALLS;
    }

    return (int) $GLOBALS['_FLOW_LM_BG_MAX_CACHED'];
}

/**
 * Grind för ett adressuppslag mot Lantmäteriet i bakgrundsjobb eller request med tak. '' = uppslaget får göras.
 * 'tidsbudget': bakgrundsjobbets deadline (minus marginal) har mindre än en sekund kvar. 'anropstak': taket är nått.
 * Anroparen sätter då _FLOW_LM_TIME_LOW_HIT (flow_rot_time_low_note), så en miss inte cachas.
 * Kontakten köas (flow_kontaktort_queue_add) bara där kontakt-id är känt: konfliktsvepet och flow_kontakt_find_or_create
 * (efter ett nekat flow_address_extract, som bara märker resultatet med lm_denied). Ett nekat uppslag sätter aldrig needs_review på tråden.
 * $count false: bara tidskontrollen (uppslaget är en del av ett som redan räknats, eller räknas senare).
 * Ortens tidsbox och Lantmäteri-kön styr sig själva (oförändrat) och passerar här.
 */
function flow_lm_background_gate(bool $count = true): string
{
    if ((is_float($GLOBALS['_FLOW_ORT_DEADLINE'] ?? null) && !flow_lm_page_no_sync()) || !empty($GLOBALS['_FLOW_BEKRAFTA_LOOKUP'])) {
        return '';
    }
    $background = flow_background_deadline();
    if ($background !== null && $background - microtime(true) < 1.0) {
        return 'tidsbudget';
    }
    $cap = flow_lm_request_cap();
    if ($cap === null || !$count || !empty($GLOBALS['_FLOW_LM_GATE_INNER'])) {
        return '';
    }
    $used = (int) ($GLOBALS['_FLOW_LM_REQUEST_CALLS'] ?? 0);
    if ($used >= $cap) {
        $GLOBALS['_FLOW_LM_REQUEST_DENIED'] = (int) ($GLOBALS['_FLOW_LM_REQUEST_DENIED'] ?? 0) + 1;

        return 'anropstak';
    }
    $GLOBALS['_FLOW_LM_REQUEST_CALLS'] = $used + 1;

    return '';
}

/**
 * Kör ett ortuppslag inom tidsboxen för läget. Inre anrop i ett pågående uppslag
 * använder den yttre boxen. Sätter _FLOW_ORT_TIMED_OUT när boxen brutits.
 */
function flow_reminder_ort_timebox(callable $lookup): string
{
    if (is_float($GLOBALS['_FLOW_ORT_DEADLINE'] ?? null)) {
        return (string) $lookup();
    }
    $seconds = flow_reminder_ort_mode() === 'request'
        ? FLOW_REMINDER_ORT_REQUEST_SECONDS
        : FLOW_REMINDER_ORT_BACKGROUND_SECONDS;
    $deadline = microtime(true) + $seconds;
    $GLOBALS['_FLOW_ORT_DEADLINE'] = $deadline;
    $GLOBALS['_FLOW_ORT_TIMED_OUT'] = false;
    try {
        $city = (string) $lookup();
    } finally {
        unset($GLOBALS['_FLOW_ORT_DEADLINE']);
    }
    if (microtime(true) >= $deadline) {
        $GLOBALS['_FLOW_ORT_TIMED_OUT'] = true;
    }

    return $city;
}

/**
 * Ort för en rad utan sparad ort: läs först från cachen. Nätverksuppslag
 * (Lantmäteriet, ca 1 s styck) görs högst FLOW_REMINDER_ORT_LOOKUPS_PER_REQUEST
 * gånger per anrop och sparas, så listan inte slår upp samma adress varje gång.
 * I sidans request görs aldrig uppslaget synkront: det läggs efter svaret, eller lämnas åt tick.
 */
function flow_reminder_cached_city(array $row): string
{
    $key = flow_reminder_ort_cache_key($row);
    $cached = flow_reminder_ort_cache_get($key);
    if ($cached !== null) {
        return $cached;
    }
    $budget = flow_reminder_ort_lookup_budget();
    if ($budget <= 0) {
        return '';
    }
    if (flow_reminder_ort_mode() === 'request') {
        if (flow_reminder_ort_can_finish()) {
            flow_reminder_ort_after_response((int) ($row['id'] ?? 0), $row);
        }
        return '';
    }
    flow_reminder_ort_lookup_budget($budget - 1);
    $GLOBALS['_FLOW_ORT_TIMED_OUT'] = false;
    $city = flow_reminder_resolve_city($row, true);
    $timedOut = $city === '' && !empty($GLOBALS['_FLOW_ORT_TIMED_OUT']);
    // Ett avbrutet uppslag cachas kort: samma rad försöks igen efter FLOW_REMINDER_ORT_TIMEOUT_TTL, inte vid varje sidvisning.
    $now = $timedOut ? time() - (FLOW_REMINDER_ORT_MISS_TTL - FLOW_REMINDER_ORT_TIMEOUT_TTL) : null;
    flow_reminder_ort_cache_put($key, $city, $now);

    return $city;
}

function flow_reminders_ensure_ort(FlowStore $store, array $rows, bool $lookup = true): array
{
    $prev = flow_reminder_ort_lookup_budget();
    if (!$lookup) {
        flow_reminder_ort_lookup_budget(0);
    }
    try {
        $out = [];
        foreach ($rows as $row) {
            $out[] = is_array($row) ? flow_reminder_ensure_ort($store, $row) : $row;
        }
        return $out;
    } finally {
        if (!$lookup) {
            flow_reminder_ort_lookup_budget($prev);
        }
    }
}

/** En saknad ort, från cron/tick. Inte från sidvisningen. */
function flow_reminders_tick_one_ort(FlowStore $store): void
{
    $rows = flow_list_reminders($store, false, null, null);
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $source = flow_reminder_address_source($row);
        if ($source === '' || flow_reminder_parse_city($source) !== '') {
            continue;
        }
        if (trim((string) ($row['ort'] ?? '')) !== '') {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $prev = flow_reminder_ort_lookup_budget();
        flow_reminder_ort_lookup_budget(1);
        $prevMode = flow_reminder_ort_mode_set('tick');
        try {
            $city = flow_reminder_cached_city($row);
        } finally {
            flow_reminder_ort_mode_set($prevMode);
            flow_reminder_ort_lookup_budget($prev);
        }
        if ($city === '') {
            return;
        }
        $fresh = $store->getReminder($id);
        if (!is_array($fresh) || trim((string) ($fresh['ort'] ?? '')) !== '') {
            return;
        }
        $store->saveReminder($id, [
            'ort' => $city,
            'updated_at' => (string) ($fresh['updated_at'] ?? flow_now()),
        ]);
        return;
    }
}
