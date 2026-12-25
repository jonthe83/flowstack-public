<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, tidsbudget, steg och konfiguration för offertkön (drain).
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sparat utkast för ärendet: svaret på kundens fråga från en tidigare körning av offertkön, högst ett dygn gammalt och
 * för samma fråga, produkt, bolag, mall och svarsregler (nyckeln). Null när inget finns.
 *
 * @return array{answer:string, error:string}|null
 */
function flow_auto_quote_draft_get(string $tid, string $key): ?array
{
    if ($tid === '' || $key === '' || !function_exists('flow_inkorg_thread_meta')) {
        return null;
    }
    $meta = flow_inkorg_thread_meta($tid);
    $draft = is_array($meta) && is_array($meta['quote_draft'] ?? null) ? $meta['quote_draft'] : [];
    $answer = trim((string) ($draft['answer'] ?? ''));
    if ($answer === '' || !hash_equals($key, (string) ($draft['key'] ?? '')) || (int) ($draft['at'] ?? 0) < time() - 86400) {
        return null;
    }

    return ['answer' => $answer, 'error' => ''];
}

function flow_quote_drain_tick_deadline(): ?float
{
    $raw = $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] ?? null;
    if (is_int($raw) || is_float($raw)) {
        return (float) $raw;
    }

    return null;
}

/** Minsta tid kvar för att börja förarbete (xAI, Skickat-koll, tung läsning). Under det bryts raden rent som tidsgrans. */
function flow_quote_drain_min_prep_sec(): float
{
    return 9.0;
}

/** Sekunder kvar för raden: tickens deadline och jobbets egen vägg, den minsta. Null utanför tickens offertkö. */
function flow_quote_drain_left_sec(): ?float
{
    $deadline = flow_quote_drain_tick_deadline();
    if ($deadline === null) {
        return null;
    }
    $left = $deadline - microtime(true);
    $jobLeft = flow_quote_drain_job_seconds_left();

    return $jobLeft !== null ? min($left, $jobLeft) : $left;
}

/** Sant bara i jobbet offertko (src/jobs.php). Ticken har inte flaggan och beter sig som på main. */
function flow_quote_drain_own_job(): bool
{
    return !empty($GLOBALS['_FLOW_QUOTE_DRAIN_OWN_JOB']);
}

/**
 * Minsta tid kvar för att claima en rad. Jobbet offertko: 9 s (förarbetet). xAI kräver mer, 16 s
 * (FLOW_QUOTE_DRAIN_XAI_MIN_CURL_SEC + 8), så en rad med kundfråga som claimas vid 9-16 s går till retry/tidsgrans.
 * Det kostar ett försök med backoff (120 s x försök, högst 30 min), och efter transport_hold_cap försök hamnar raden i
 * held/transport_cap. Avsiktligt: raderna utan kundfråga ska fortfarande claimas vid 9 s, och före ändringen dog
 * samma rader på errno 28. Ticken: 3 s som på main (den får högst ca 10 s och skickar som förut). Raden ligger kvar
 * orörd till nästa körning.
 */
function flow_quote_drain_min_claim_sec(): float
{
    return flow_quote_drain_own_job() ? flow_quote_drain_min_prep_sec() : 3.0;
}

function flow_quote_drain_leave_for_send(): bool
{
    $left = flow_quote_drain_left_sec();

    return $left !== null && $left < flow_quote_drain_min_prep_sec();
}

/** Kortaste curl-tid ett xAI-anrop i offertko får starta med. Kortare dör på errno 28 och bränner ett försök. */
const FLOW_QUOTE_DRAIN_XAI_MIN_CURL_SEC = 8;

/**
 * Sant i offertko när xAI inte ska startas: förarbetet är stängt, eller curl-gränsen (flow_quote_drain_tick_curl_limits)
 * skulle bli kortare än 8 s (alltså left < 16 s). Ticken har ingen flagga och påverkas inte.
 */
function flow_quote_drain_xai_blocked(): bool
{
    if (!flow_quote_drain_own_job()) {
        return false;
    }
    if (flow_quote_drain_leave_for_send()) {
        return true;
    }
    $lim = flow_quote_drain_tick_curl_limits();

    return $lim !== null && $lim['timeout'] < FLOW_QUOTE_DRAIN_XAI_MIN_CURL_SEC;
}

/** Klocka för en claimad rad. Tickens vägg är offertbudgeten, inte PHP:s 120 s. */
function flow_quote_drain_row_begin(): void
{
    $GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'] = [];
    unset($GLOBALS['_FLOW_QUOTE_DRAIN_PRE']);
    if (flow_quote_drain_tick_deadline() === null && empty($GLOBALS['_FLOW_TICK'])) {
        return;
    }
    $GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START'] = microtime(true);
}

function flow_quote_drain_row_clear(): void
{
    unset($GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START'], $GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'], $GLOBALS['_FLOW_QUOTE_DRAIN_PRE']);
}

function flow_quote_drain_row_over_budget(): bool
{
    $start = $GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START'] ?? null;
    if (!is_int($start) && !is_float($start)) {
        return false;
    }
    $budget = function_exists('flow_quote_drain_budget_sec') ? flow_quote_drain_budget_sec() : 20.0;

    return (microtime(true) - (float) $start) >= $budget;
}

function flow_quote_drain_confirm_rounds(): int
{
    $inTick = flow_quote_drain_tick_deadline() !== null || !empty($GLOBALS['_FLOW_TICK']);
    if (!$inTick) {
        return 4;
    }
    if (flow_quote_drain_row_over_budget() || flow_quote_drain_leave_for_send()) {
        return 0;
    }

    return 1;
}

function flow_quote_drain_mark(string $stage): void
{
    $stage = strtolower(trim($stage));
    if ($stage === '' || preg_match('/^[a-z_]{1,16}$/', $stage) !== 1) {
        return;
    }
    $start = $GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START'] ?? null;
    if (!is_int($start) && !is_float($start)) {
        return;
    }
    if (!isset($GLOBALS['_FLOW_QUOTE_DRAIN_MARKS']) || !is_array($GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'])) {
        $GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'] = [];
    }
    $GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'][$stage] = max(0, (int) round((microtime(true) - (float) $start) * 1000));
}

/**
 * Tidsmärke för förarbetet före offertbygget (millisekunder sedan raden claimades). Bara för felloggsraden i
 * flow_quote_drain_pre_log, inte i köhändelsen: händelsetexten kapas vid 160 tecken och får inte tappa graph_send.
 */
function flow_quote_drain_pre_mark(string $stage): void
{
    $start = $GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START'] ?? null;
    if (is_int($start) || is_float($start)) {
        $GLOBALS['_FLOW_QUOTE_DRAIN_PRE'][$stage] = max(0, (int) round((microtime(true) - (float) $start) * 1000));
    }
}

/** En rad i felloggen (info) när förarbetet före offertbygget tog över 5 s: var tiden gick. Inga id:n, inga adresser. */
function flow_quote_drain_pre_log(): void
{
    $pre = $GLOBALS['_FLOW_QUOTE_DRAIN_PRE'] ?? null;
    unset($GLOBALS['_FLOW_QUOTE_DRAIN_PRE']);
    if (!is_array($pre) || $pre === [] || max($pre) < 5000 || !function_exists('flow_log_app_error')) {
        return;
    }
    $parts = [];
    foreach ($pre as $stage => $ms) {
        $parts[] = $stage . '=' . (int) $ms;
    }
    flow_log_app_error('offert', 'Offertrad: långsamt förarbete före offertbygget, ms sedan claim: ' . implode(' ', $parts) . '.', [
        'fingerprint' => hash('sha256', 'quote-pre-slow'),
        'dedupe_seconds' => 240,
        'skip_request' => true,
        'level' => 'info',
    ]);
}

function flow_quote_drain_timing_reason(string $why): string
{
    $why = trim($why);
    if ($why !== 'tidsgrans') {
        return $why;
    }
    $marks = $GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'] ?? null;
    if (!is_array($marks) || $marks === []) {
        return $why;
    }
    $parts = ['tidsgrans'];
    foreach ($marks as $stage => $ms) {
        if (!is_string($stage) || preg_match('/^[a-z_]{1,16}$/', $stage) !== 1) {
            continue;
        }
        $parts[] = $stage . '=' . max(0, (int) $ms);
    }
    $deadline = flow_quote_drain_tick_deadline();
    if ($deadline !== null) {
        $parts[] = 'left=' . max(0, (int) round(($deadline - microtime(true)) * 1000));
    }

    return implode(' ', $parts);
}

function flow_quote_drain_ambiguous_claim(string $reason): bool
{
    $flat = function_exists('mb_strtolower') ? mb_strtolower(trim($reason)) : strtolower(trim($reason));
    if ($flat === '' || $flat === 'tidsgrans') {
        return false;
    }
    if (in_array($flat, ['uncertain', 'aborted', 'dead', 'timeout'], true)) {
        return true;
    }

    return str_contains($flat, 'graph 0')
        || str_contains($flat, 'timeout')
        || str_contains($flat, 'osäker leverans')
        || str_contains($flat, 'osaker leverans');
}

function flow_quote_drain_running_step(string $step): void
{
    if ($step !== '' && !in_array($step, ['pdf', 'render', 'graph_send', 'sent_check'], true)) {
        return;
    }
    if ($step !== '') {
        flow_quote_drain_mark($step);
    }
    $GLOBALS['_FLOW_QUOTE_DRAIN_STEP'] = $step;
    if (!function_exists('flow_tick_run_step')) {
        return;
    }
    $state = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (!is_array($state) || !empty($state['closed'])) {
        return;
    }
    if ((string) ($state['job'] ?? '') !== 'quote_drain') {
        return;
    }
    flow_tick_run_step($step);
}

function flow_quote_drain_cfg(string $key, int $fallback, int $min, int $max): int
{
    $n = 0;
    if (function_exists('flow_config')) {
        $n = (int) (flow_config()[$key] ?? 0);
    }
    if ($n < 1) {
        $n = $fallback;
    }

    return max($min, min($max, $n));
}

function flow_quote_drain_budget_sec(): float
{
    return (float) flow_quote_drain_cfg('quote_drain_budget_sec', 20, 1, 60);
}

function flow_quote_drain_curl_sec(): int
{
    return flow_quote_drain_cfg('quote_drain_curl_sec', 20, 1, 30);
}

function flow_quote_drain_curl_connect_sec(): int
{
    return flow_quote_drain_cfg('quote_drain_curl_connect_sec', 10, 1, 15);
}

function flow_quote_drain_rows(): int
{
    return flow_quote_drain_cfg('quote_drain_rows', 1, 1, 5);
}

function flow_quote_drain_job_seconds(): float
{
    $budget = flow_quote_drain_budget_sec();
    if (function_exists('flow_tick_job_php_seconds')) {
        return (float) flow_tick_job_php_seconds('quote_drain', $budget);
    }

    return min(45.0, $budget + 8.0);
}

function flow_quote_drain_job_seconds_left(): ?float
{
    $start = $GLOBALS['_FLOW_QUOTE_DRAIN_ROW_START'] ?? null;
    if (!is_int($start) && !is_float($start)) {
        return null;
    }

    return flow_quote_drain_job_seconds() - (microtime(true) - (float) $start);
}

/** @return array{timeout:int,connect:int}|null */
function flow_quote_drain_tick_curl_limits(?string $url = null): ?array
{
    $left = flow_quote_drain_left_sec();
    if ($left === null) {
        return null;
    }
    if ($left < 1) {
        return ['timeout' => 1, 'connect' => 1];
    }
    $sendMail = is_string($url) && stripos($url, '/sendMail') !== false;
    if ($sendMail) {
        $cap = flow_quote_drain_curl_sec();
        $connectCap = flow_quote_drain_curl_connect_sec();
        $timeout = max(1, (int) min($cap, (int) floor($left)));
    } else {
        // 8 s är xAI-taket och min_prep (9 s) är taket plus en sekund. Under det startas inget xAI-anrop (se flow_auto_llm_exchange).
        // Bara utkast (inget utskick efteråt i den här körningen): xAI får allt utom två sekunders marginal.
        $usable = $left - (!empty($GLOBALS['_FLOW_QUOTE_DRAIN_DRAFT_ONLY']) ? 2.0 : flow_quote_drain_min_prep_sec() - 1.0);
        if ($usable < 1) {
            return ['timeout' => 1, 'connect' => 1];
        }
        $timeout = max(1, (int) min(8, (int) floor($usable)));
        $connectCap = 3;
    }

    return ['timeout' => $timeout, 'connect' => min($connectCap, $timeout)];
}
