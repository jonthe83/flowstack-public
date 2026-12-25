<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/helpscout_keys_purge.php';

if (!array_key_exists('_FLOW_TICK_BOOT_RTF', $GLOBALS)) {
    $GLOBALS['_FLOW_TICK_BOOT_RTF'] = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
}
require_once __DIR__ . '/datarest/DataRestRepository.php';
require_once __DIR__ . '/quotes/QuoteDomain.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/tenant_cron.php';
require_once __DIR__ . '/retention.php';

/**
 * Gemensam cron-tick var 5:e minut. Kör tre deljobb som redan finns.
 * Bokningsnotiser och bokningspåminnelser ligger kvar på sms-cron.php
 * (flow_sms_tick), varannan timme, så kalendern hinner flyttas.
 *
 * Deljobb, i ordning:
 * 1. Nödbromsens kö. flow_tick_guard_live() anropar send_guard_drain()
 *    med exclude_booking och högst fem jobb. Bara när SEND_GUARD_TICK_DRAIN
 *    är på. Standard är av, så kön kan läsas med send_guard.peek först.
 * 2. Graph-delta för nya mejl, före ombokning och stängning.
 *    Ombokning körs inuti flow_graph_ingest_message när ett nytt mejl tas in.
 * Därefter, högst var 30:e minut: Wix Forms spamrapporter, bara när
 * wix_spam_enabled är på. Standard är av. Tick anropar då inte Wix och
 * loggar avstängt. Hyran förnyas före blocket. När jobbet är på tar
 * Wix-anropen högst 10 sekunder och fångar alla fel, så de tre deljobben
 * inte kan vänta på dem. En intern inkorgsanteckning när domänen inte är
 * en testdomän. Inget kundmejl.
 * Därefter, högst en gång per Stockholm-dygn: ikapp av betalda Wix-ordrar.
 * Samma körning som tidigare låg efter första sidklicket. Den får samma
 * deadline som resten av ticken, och högst 8 sekunder. Inget kundmejl.
 * Först efter hyran, före backup och de tunga jobben: ärenden med skickad
 * offert i kön senaste dygnet stängs om påminnelse finns. Högst var 10:e
 * minut, högst 20, och en egen budget på 5 sekunder. Den tiden läggs tillbaka
 * på tickens deadline, så den räknas inte mot de 25 sekunderna. Inte hela
 * inkorgen. Backup, utskicksköer, orderreparation, kalender och Wix loggas
 * med millisekunder så det syns vad som tar budgeten.
 * wix_spam och wix slutar senast vid deadline minus
 * FLOW_TICK_CLASSIFY_MIN_SEC, så klassningen har sex sekunder kvar.
 * quote_drain körs först, före stängsvep, backup, inkorg och xAI.
 * En hängande inkorg (set_time_limit på 12 s) eller klassning kan inte
 * svälta offerten: raden är redan hanterad när de jobben startar.
 * Kön har en förarbetsbudget, quote_drain_budget_sec (20 s). Tickens vägg är
 * den plus quote_drain_curl_sec (20 s), högst 45 s, och läggs tillbaka på
 * tickens deadline så den inte äter de 25 sekunderna. En rad per tick,
 * quote_drain_rows. När förarbetet har tagit sina 20 s startas inget nytt
 * AI-svar och ingen ny Skickat-läsning. sendMail får tiden som är kvar, med
 * quote_drain_curl_sec och quote_drain_curl_connect_sec (10 s). Övriga
 * Graph-anrop lämnar åtta sekunder och tar högst åtta, med 3 s anslutning.
 * Webbens send_quote och manuella vägar sätter ingen tick-deadline och behåller sina 30 s.
 * PHP-tiden höjs inte längre över det som återstår av Loopias 25 s från requestens
 * start (flow_tick_request_php_seconds). Maintenance och resend höjer inte själva.
 * KOM-75 (#741): ticken har 12 s och loggar jobb:ms per tick (flow_tick_summary_log).
 * Graph-intaget (inkorg) körs före klassningen, direkt efter offertkön och
 * stängsvepet, så nya mejl hämtas även när xAI tar timeout. Klassningen får
 * bara tiden som återstår av tickens 12 s (ingen tid läggs tillbaka på deadline).
 * Loopias PHP dör vid 25 s från requestens start oavsett set_time_limit.
 * Den väggen är FLOW_PHP_HARD_LIMIT_SEC. Ett enda xAI-anrop per tick.
 * Curl får kvarvarande tid minus FLOW_TICK_CLASSIFY_SAFETY_SEC (2 s). Under
 * FLOW_TICK_CLASSIFY_CALL_MIN_SEC (5 s) startas inget anrop och posten ligger
 * kvar. Två ticks i rad med xAI-timeout pausar klassningen i 15 minuter
 * (mail_queue_state, classify_xai_backoff_until). flow_tick_run avvisar
 * sidförfrågningar (skipped=tick_inline).
 * Vid start skrivs tid och pid i mail_queue_state (tick_run). Pågående jobb
 * uppdateras där. register_shutdown_function skriver tickraden om processen
 * dör av fatal eller tidsgräns, med jobbnamn och error_get_last().
 * En sen eller saknad tick skrivs i felloggen från sidvisningen.
 *
 * Nödbroms. Saknas send_guard_drain hoppas jobbet över.
 * Tick skickar exclude_booking true (bokningsnotiser stannar på sms-cron)
 * och limit 5. deadline är microtime(true) när jobbet ska sluta.
 * Returen till tick har bara ok och count. Namn och adresser följer inte med.
 * flow_tick_booking_templates() och flow_tick_booking_categories() är
 * samma bokningsmängd som sms-cron redan äger.
 */

/** Tickens totalbudget från requestens start (KOM-75, #741): Loopia dödar PHP vid 17–25 s. */
const FLOW_TICK_BUDGET_SEC = 12.0;
// Egen deadline för felrättarens steg, som körs först i varvet. Sen-gränsen följer transportens timeout (FLOW_FELLOGG_GH_LATE_MIN), så 8 s räcker till uppslag + POST (CLA-127).
const FLOW_TICK_FELLOGG_GITHUB_SEC = 8.0;
/** Egen tidsgräns för nattens rensning (flow_tick_retention), så den inte äter tickens budget. */
const FLOW_TICK_RETENTION_SEC = 2.0;
const FLOW_TICK_LEASE_TTL = 300;
const FLOW_TICK_CLOSE_QUOTED_BUDGET_SEC = 3.0;
/** Tid som tunga jobb lämnar kvar till klassningen (flow_tick_heavy_deadline). */
const FLOW_TICK_CLASSIFY_MIN_SEC = 6.0;
/** Klassningens maxbudget, ryms inom tickens 12 s (ingen tid läggs tillbaka på deadline). */
const FLOW_TICK_CLASSIFY_BUDGET_SEC = 10.0;
/** Loopia dödar PHP vid 25 s från requestens start. set_time_limit ändrar inte det. */
const FLOW_PHP_HARD_LIMIT_SEC = 25.0;
/**
 * OBS: PHP:s max_execution_time räknar CPU-tid på Linux, inte väggtid. Taket garanterar därför bara `tick timeout`
 * före Loopias död för CPU-bundna jobb; ett jobb som väntar på IO (curl, DB) kan dö av Loopia utan logg. Deadlines
 * mellan portioner är det som håller ticken kort, inte det här värdet.
 * PHP:s egen tidsgräns för ticken: budgeten + 3 s, så `tick timeout` hinner skrivas före Loopias död (17–25 s, utan logg). */
const FLOW_TICK_PHP_CAP_SEC = FLOW_TICK_BUDGET_SEC + 3.0;
/** Curl slutar så här långt före den hårda väggen, så resten av ticken hinner. */
const FLOW_TICK_CLASSIFY_SAFETY_SEC = 2.0;
/** Starta inte ett klassningsanrop med mindre kvar (av tickens deadline och väggen). Curl får då minst 3 s. */
const FLOW_TICK_CLASSIFY_CALL_MIN_SEC = 5.0;
/** Antal ticks i rad med xAI-timeout innan klassningen pausas. */
const FLOW_TICK_CLASSIFY_BACKOFF_AFTER = 2;
/** Paus i klassningen efter upprepade xAI-timeouts. Intag och kodklassning påverkas inte. */
const FLOW_TICK_CLASSIFY_BACKOFF_SEC = 900;
/** Marginal före tickens totala PHP-tid. Klassningen slutar i god tid före den. */
const FLOW_TICK_PHP_MARGIN_SEC = 5.0;
/**
 * Tidsbox för intaget (inkorg) per tick. Graph-delta sparar sin markör och delstegen köar det som inte hinns,
 * så nästa tick tar vid där den slutade. Tidigare 6 s, vilket åt upp till hälften av ticken.
 */
const FLOW_TICK_INKORG_BOX_SEC = 4.0;
/** Tunga jobb (Outlook-veckan, omsättning) får bara köra i en tick där intaget förbrukade mindre än så. */
const FLOW_TICK_HEAVY_INKORG_MAX_SEC = 2.0;
/** Tungt jobb som inte lyckats på så här länge får köra trots tung inkorg, så det inte svälts. */
const FLOW_TICK_HEAVY_STARVE_SEC = 600;
/** Ett tungt jobb som precis körts klart kör inte om förrän så här länge (samma minut hoppas över). */
const FLOW_TICK_HEAVY_GAP_SEC = 60;
/** Tunga jobb i tickens rundgång: högst ett per tick (om inte något är svältande). */
const FLOW_TICK_HEAVY_JOBS = ['gp_week_refresh', 'omsattning'];

/** @return array<string, float> */
function flow_tick_job_budgets(): array
{
    return [
        'guard' => 5.0,
        'inkorg' => FLOW_TICK_INKORG_BOX_SEC, // cap + 5 blev 17 s och dödade ticken (#741)
        'quote_drain' => function_exists('flow_quote_drain_wall_sec') ? flow_quote_drain_wall_sec() : 40.0,
        'crm_classify' => 3.0, // bara kund ≠ 1 (flow_tick_tenant_jobs); Grok-steget har egen tidsgräns
        'google_key_probe' => 5.0, // ett token-utbyte per dygn (kund ≠ 1, key_probe.php); HTTP-taket sätts av flow_google_key_probe_tick (min(deadline, nu + budget))
        'google_intag' => 4.0, // bara kund ≠ 1 med kopplad Google-brevlåda (src/mail_google/GoogleIntake.php)
        'kundkrok_byt_kund' => 8.0, // engångsbyte av kunden (tenant 2, src/tenants/kundkrok_byt_kund.php); backupen har egen deadline och tak på 20 000 rader
        'kundkrok_onboard' => 6.0, // engångsonboarding av tenant 5 (tenant 2, src/tenants/kundkrok_onboard.php); ett inbjudningsmejl via Graph är det långsammaste
        'flowstack_admin_invite' => 6.0, // engångsinbjudan av fyra admin i tenant 2 (src/tenants/flowstack_admin_invite.php); dry gör bara läsningar, skarp mejlar högst ett per tick
        'studs_graph' => 4.0, // bara kund ≠ 1 med egen Graph (src/utskick_bounce_graph.php): läser studsmejl i avsändarlådan, högst var 10:e minut
        'kalender_skriv' => 3.0, // bara kund ≠ 1 med förfallna rader i mail_calendar_events (omförsök bokning → händelse, src/mail_calendar/Write.php)
    ];
}

/** Minsta kvarvarande tid innan ett jobb startas, annars skjuts det till nästa tick.
 *
 * @return array<string, float>
 */
function flow_tick_job_min_seconds(): array
{
    return [
        'quote_drain' => 3.0,
        'close_quoted' => 1.0,
        'gp_week_refresh' => 1.5,
        'crm_classify' => 2.0,
        'google_key_probe' => 3.0,
        'google_intag' => 1.5,
        'kalender_skriv' => 1.5,
        'studs_graph' => 1.5,
        'kundkrok_onboard' => 1.0, // = cronloopens golv; steg som mejlar kräver själva 3 s kvar och hoppar annars (en rad per timme)
        'flowstack_admin_invite' => 1.0, // = cronloopens golv; steget som mejlar kräver själva 3 s kvar och hoppar annars
        'kundkrok_byt_kund' => 1.0, // = cronloopens golv (1,0 s): en kund som kommit in i loopen ska få försöka; backupens deadline ger tillbaka försöket
        'guard' => 0.5,
        'inkorg' => 1.5,
        'resend' => 8.0, // FLOW_RESEND_TICK_MIN_SEC: ett utskick har inget eget tak
        'mail_queue' => 5.0, // FLOW_MAIL_QUEUE_ROW_MIN_SEC + marginal
        'ordrar_repair' => 2.0,
        'omsattning' => 2.0,
        'utskick' => 1.5,
        'webhook' => 1.0,
        'maintenance' => 2.0,
        'bug_sync' => 3.0,
        'fellogg_github' => 3.0, // körs först i varvet med egen kort deadline (flow_tick_fellogg_github_step)
        'backup' => 10.0, // körs inte i ticken (eget varv, migrate.backup); tröskeln ryms i 12 s
    ];
}

/**
 * Starttid för hela HTTP-requesten (REQUEST_TIME_FLOAT på webben).
 * I CLI används REQUEST_TIME_FLOAT bara när ett test ändrat den från processstarten,
 * så långa testsviter inte börjar med redan förbrukad budget.
 */
function flow_tick_request_started(): float
{
    $now = microtime(true);
    $override = $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] ?? null;
    if (is_float($override) || is_int($override)) {
        return min($now, (float) $override);
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    $rtf = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
    if (is_float($rtf) || is_int($rtf)) {
        $rtfFloat = (float) $rtf;
        if ($rtfFloat > 0.0) {
            if (!in_array($sapi, ['cli', 'phpdbg'], true)) {
                return min($now, $rtfFloat);
            }
            $bootRtf = $GLOBALS['_FLOW_TICK_BOOT_RTF'] ?? null;
            if (!is_numeric($bootRtf) || abs($rtfFloat - (float) $bootRtf) > 0.0001) {
                return min($now, $rtfFloat);
            }
        }
    }

    return $now;
}

/**
 * Requestens verkliga start, även när tenant-loopen flyttar flow_tick_request_started() för en kunds andel.
 * Loopias vägg räknas alltid härifrån.
 */
function flow_tick_wall_started(): float
{
    $real = $GLOBALS['_FLOW_TICK_REAL_STARTED'] ?? null;
    $started = flow_tick_request_started();

    return is_float($real) || is_int($real) ? min($started, (float) $real) : $started;
}

/** Tunga jobb lämnar FLOW_TICK_CLASSIFY_MIN_SEC (6 s) av tickbudgeten till klassningen. */
function flow_tick_heavy_deadline(float $deadline): float
{
    return $deadline - FLOW_TICK_CLASSIFY_MIN_SEC;
}

/**
 * Bekräftelsemejl (bekraft-*) och SMS «kommer imorgon» (sms-*).
 * Samma id som flow_notiser_confirm_mail_row / flow_notiser_confirm_sms_row.
 *
 * @return list<string>
 */
function flow_tick_booking_templates(): array
{
    $ids = [];
    foreach (['bekraft', 'sms'] as $prefix) {
        foreach (['laddbox', 'batteri', 'sol', 'service'] as $job) {
            foreach (flow_company_ids() as $company) {
                $ids[] = $prefix . '-' . $job . '-' . $company;
            }
        }
    }
    foreach (flow_company_ids() as $company) {
        $ids[] = 'flytt-' . $company;
    }
    return $ids;
}

/**
 * bokningsnotis = bekräftelsemejlet. bokningspaminnelse = SMS «kommer imorgon».
 *
 * @return list<string>
 */
function flow_tick_booking_categories(): array
{
    return ['bokningsnotis', 'bokningspaminnelse'];
}

function flow_tick_token_file(): string
{
    if (function_exists('flow_isolation_tick_token_file')) {
        $isolated = flow_isolation_tick_token_file();
        if ($isolated !== '') {
            return $isolated;
        }
    }
    $override = $GLOBALS['_FLOW_TICK_TOKEN_FILE'] ?? null;
    if (is_string($override) && $override !== '') {
        return $override;
    }
    $root = realpath(FLOW_ROOT);
    if ($root === false) {
        $root = FLOW_ROOT;
    }
    return flow_privat_dir_or($root) . '/flow_tick_token';
}

function flow_tick_expected_token(): string
{
    $file = flow_tick_token_file();
    if (function_exists('flow_read_token_file')) {
        return flow_read_token_file($file);
    }
    if (!is_file($file) || !is_readable($file)) {
        return '';
    }
    $raw = file_get_contents($file);
    return is_string($raw) ? trim($raw) : '';
}

/**
 * Bara tick-filens token. GET ?token= och POST. Inte andra nycklar.
 * Värdet loggas inte.
 */
function flow_tick_token_ok(): bool
{
    if (!function_exists('flow_cron_token_matches')) {
        return false;
    }

    return flow_cron_token_matches(flow_tick_expected_token());
}

function flow_tick_pdo(): ?PDO
{
    $injected = $GLOBALS['_FLOW_TICK_PDO'] ?? null;
    if ($injected instanceof PDO) {
        return $injected;
    }
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }
    if ($store instanceof FlowPdoStore) {
        return $store->pdo();
    }
    return null;
}

function flow_tick_lease_now(): int
{
    $frozen = $GLOBALS['_FLOW_TICK_LEASE_NOW'] ?? null;
    if (is_int($frozen)) {
        return $frozen;
    }

    return time();
}

function flow_tick_lease_token(string $payload): string
{
    $pos = strpos($payload, '|');
    if ($pos === false) {
        return '';
    }

    return substr($payload, $pos + 1);
}

function flow_tick_lease_driver(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

/**
 * Hyra i settings. Anslutningen släpps innan Graph, mejl och inkorg så sms-cron
 * får platsen. Värdet är utgångstid|token. Första tagningen jämför-och-sätter
 * när tiden gått ut. Förnyelse jämför-och-sätter med samma token.
 */
/** Fas 6: hyran per kund i settings. Tenant 1 behåller `flow_tick_lease`, övriga `flow_tick_lease.t{id}`. */
function flow_tick_lease_key(): string
{
    return flow_tenant_settings_key('flow_tick_lease');
}

function flow_tick_lock_acquire(PDO $pdo, int $staleSeconds = FLOW_TICK_LEASE_TTL): bool
{
    $staleSeconds = max(1, $staleSeconds);
    $now = flow_tick_lease_now();
    $payload = ($now + $staleSeconds) . '|' . bin2hex(random_bytes(8));
    $key = flow_tick_lease_key();
    try {
        $driver = flow_tick_lease_driver($pdo);
        if ($driver === 'mysql') {
            $sql = 'INSERT INTO settings (`key`, value) VALUES (?, ?)'
                . ' ON DUPLICATE KEY UPDATE value = IF(CAST(value AS SIGNED) < ?, ?, value)';
            flow_datarest_repo($pdo)->run($sql, [$key, $payload, $now, $payload]);
        } else {
            flow_datarest_repo($pdo)->execSql('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
            $sql = 'INSERT INTO settings ("key", value) VALUES (?, ?)'
                . ' ON CONFLICT("key") DO UPDATE SET value = excluded.value'
                . ' WHERE CAST(settings.value AS INTEGER) < ?';
            flow_datarest_repo($pdo)->run($sql, [$key, $payload, $now]);
        }
        if (function_exists('flow_settings_cache_forget')) {
            flow_settings_cache_forget($pdo, $driver, $key);
        }
        $have = function_exists('flow_settings_value') ? flow_settings_value($pdo, $driver, $key) : null;
        if ($have !== $payload) {
            return false;
        }
        $GLOBALS['_FLOW_TICK_LEASE_VALUE'] = $payload;

        return true;
    } catch (Throwable) {
        return false;
    }
}

/** Förläng den egna hyran. En annan token rörs inte. */
function flow_tick_lock_renew(PDO $pdo, int $staleSeconds = FLOW_TICK_LEASE_TTL): bool
{
    $current = $GLOBALS['_FLOW_TICK_LEASE_VALUE'] ?? '';
    if (!is_string($current)) {
        return false;
    }
    $token = flow_tick_lease_token($current);
    if ($token === '') {
        return false;
    }
    $staleSeconds = max(1, $staleSeconds);
    $payload = (flow_tick_lease_now() + $staleSeconds) . '|' . $token;
    $key = flow_tick_lease_key();
    try {
        $driver = flow_tick_lease_driver($pdo);
        if ($driver === 'mysql') {
            $sql = 'UPDATE settings SET value = ? WHERE `key` = ?'
                . ' AND SUBSTRING(value, LOCATE(\'|\', value) + 1) = ?';
        } else {
            $sql = 'UPDATE settings SET value = ? WHERE "key" = ?'
                . ' AND substr(value, instr(value, \'|\') + 1) = ?';
        }
        flow_datarest_repo($pdo)->run($sql, [$payload, $key, $token]);
        if (function_exists('flow_settings_cache_forget')) {
            flow_settings_cache_forget($pdo, $driver, $key);
        }
        $have = function_exists('flow_settings_value') ? flow_settings_value($pdo, $driver, $key) : null;
        if ($have !== $payload) {
            return false;
        }
        $GLOBALS['_FLOW_TICK_LEASE_VALUE'] = $payload;
        if (is_array($GLOBALS['_FLOW_TICK_LEASE_TRACE'] ?? null)) {
            $GLOBALS['_FLOW_TICK_LEASE_TRACE'][] = 'renew';
        }

        return true;
    } catch (Throwable) {
        return false;
    }
}

function flow_tick_lock_renew_outside(): bool
{
    $pdo = flow_tick_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        return flow_tick_lock_renew($pdo);
    } catch (Throwable) {
        return false;
    } finally {
        $pdo = null;
        if (function_exists('flow_pdo_release_if_idle')) {
            flow_pdo_release_if_idle();
        }
    }
}

function flow_tick_lock_release(PDO $pdo): void
{
    $payload = $GLOBALS['_FLOW_TICK_LEASE_VALUE'] ?? '';
    unset($GLOBALS['_FLOW_TICK_LEASE_VALUE']);
    if (!is_string($payload) || $payload === '') {
        return;
    }
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $col = $driver === 'mysql' ? '`key`' : '"key"';
        flow_datarest_repo($pdo)->run(
            'UPDATE settings SET value = ? WHERE ' . $col . ' = ? AND value = ?',
            ['0', flow_tick_lease_key(), $payload]
        );
        if (function_exists('flow_settings_cache_forget')) {
            flow_settings_cache_forget($pdo, $driver, flow_tick_lease_key());
        }
    } catch (Throwable) {
    }
}

/**
 * Påfyllnad och listindex i portioner (KOM-75, #741). Sidan läser bara flaggan.
 * CREATE INDEX körs här, inte på första kontorsklicket. Stegen körs i fast ordning från en markör
 * (mail_queue_state, tmaint_next) och stannar mellan två steg när tickens deadline är nära, aldrig mitt i ett steg.
 * Nästa tick fortsätter vid det steg som inte hann. Hann alla steg återställs markören. Tidsgränsen höjs inte:
 * Loopia dödar PHP vid 17–25 s oavsett set_time_limit, så ett långt steg får vänta på sin egen tick.
 * $deadline är microtime(true) när jobbet ska sluta (utan den körs alla steg, som i tester och CLI).
 * Utan ett markörlager (flow_mail_queue_pdo saknas eller kan inte läsas/skrivas) portioneras inget: alla steg körs
 * som förut, så sena steg (rensning, optimize, esign) inte svälts av en markör som aldrig flyttas.
 * Obegränsade steg: avbrottet sker bara mellan steg. Stegen `orderindex` (ordrarnas backfills och bokningscachen),
 * `optimize` (OPTIMIZE TABLE), `inkorg_tabeller` och `bokningsmigr` (CREATE INDEX/migrering), `kalenderlogg`,
 * `notishistorik` (skanning, högst var 15:e min) och `esign` har ingen egen deadline och kan var för sig ta längre
 * tid än hela 12 s; då fäller PHP:s tak (FLOW_TICK_PHP_CAP_SEC) ticken med en `tick timeout`-rad som namnger steget.
 * `kontaktlista` och `rensning` har egen deadline (200 rader respektive 2 s).
 *
 * @return array{ok: bool, count: int, skipped?: string}
 */
function flow_tick_maintenance(PDO $pdo, ?float $deadline = null): array
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $steps = flow_tick_maintenance_steps($pdo, $driver, $deadline);
    $override = $GLOBALS['_FLOW_TICK_MAINT_STEPS_TEST'] ?? null; // test: byt ut steg
    if ($override instanceof Closure) {
        $steps = $override($steps);
    }
    $names = array_keys($steps);
    $stateKey = 'tmaint_next';
    $statePdo = function_exists('flow_mail_queue_pdo') && empty($GLOBALS['_FLOW_TICK_MAINT_NO_STATE']) ? flow_mail_queue_pdo() : null; // global: test av saknat markörlager
    $start = 0;
    $canMark = false;
    if ($statePdo instanceof PDO && function_exists('flow_mail_queue_state_get') && function_exists('flow_mail_queue_state_set')) {
        try {
            $start = (int) flow_mail_queue_state_get($statePdo, $stateKey);
            $canMark = true;
        } catch (Throwable) {
            $start = 0;
        }
    }
    if (!$canMark) {
        $deadline = null; // ingen markör: alla steg varje tick, annars svälts de sista
    }
    if ($start < 0 || $start >= count($names)) {
        $start = 0;
    }
    $ran = 0;
    $next = 0;
    $cut = false;
    $count = count($names);
    for ($i = 0; $i < $count; $i++) {
        $idx = ($start + $i) % $count;
        $name = $names[$idx];
        if ($deadline !== null && ($i > 0 || $name === 'optimize')) {
            $need = $name === 'optimize' ? 4.0 : 0.5;
            if ($deadline - microtime(true) < $need) {
                // Första steget kollas bara för optimize (övriga får köra: anroparen har garanterat minst 2 s och en tick ska alltid göra framsteg). Hinns det inte flyttas markören förbi det när inget steg körts,
                // så ett steg som aldrig ryms inte blockerar de efter det.
                $next = $i === 0 ? ($idx + 1) % $count : $idx;
                $cut = true;
                break;
            }
        }
        // Markören flyttas före steget: dör ticken i steget (PHP-tak, fatal) börjar nästa tick på nästa steg, och
        // steget som dog körs igen först efter ett helt varv. Annars skulle det blockera alla efter det för alltid.
        if ($canMark) {
            try {
                flow_mail_queue_state_set($statePdo, $stateKey, (string) (($idx + 1) % $count));
            } catch (Throwable) {
            }
        }
        flow_tick_run_step($name);
        try {
            $steps[$name]();
        } catch (Throwable $e) {
            error_log('tick maintenance ' . $name . ' ' . $e::class);
        }
        $ran++;
    }
    flow_tick_run_step('');
    if ($canMark) {
        try {
            flow_mail_queue_state_set($statePdo, $stateKey, (string) $next);
        } catch (Throwable) {
        }
    }
    $out = ['ok' => true, 'count' => $ran];
    if ($cut) {
        $out['skipped'] = 'portion';
    }

    return $out;
}

/**
 * Maintenance-stegen i ordning. Varje steg fångar sina egna fel: ett misslyckat steg stoppar inte de andra.
 * Stegnamnen är flow_tick_run_step-giltiga (högst 16 tecken).
 *
 * @return array<string, callable(): void>
 */
function flow_tick_maintenance_steps(PDO $pdo, string $driver, ?float $deadline): array
{
    return [
        'inkorg_tabeller' => static function () use ($pdo, $driver): void {
            try {
                if (function_exists('flow_ensure_inkorg_tables')) {
                    flow_ensure_inkorg_tables($pdo, $driver);
                }
                if (function_exists('flow_inkorg_ensure_revision_indexes')) {
                    flow_inkorg_ensure_revision_indexes($pdo, $driver);
                }
            } catch (Throwable) {
            }
        },
        'order_hs_lager' => static function () use ($pdo): void {
            try {
                $purchaseFile = __DIR__ . '/purchase_store.php';
                if (is_file($purchaseFile)) {
                    require_once $purchaseFile;
                }
                if (function_exists('flow_purchases_store_ensure')) {
                    flow_purchases_store_ensure($pdo);
                }
                $hsFile = __DIR__ . '/hs_import_store.php';
                if (is_file($hsFile)) {
                    require_once $hsFile;
                }
                if (function_exists('flow_hs_import_store_ensure')) {
                    flow_hs_import_store_ensure($pdo);
                }
                if (function_exists('flow_hs_import_ensure_contact_column')) {
                    flow_hs_import_ensure_contact_column($pdo);
                }
            } catch (Throwable) {
            }
        },
        'paminnelseindex' => static function () use ($pdo, $driver): void {
            if (function_exists('flow_ensure_reminder_list_index')) {
                try {
                    flow_ensure_reminder_list_index($pdo, $driver);
                } catch (Throwable) {
                }
            }
        },
        'kontaktlista' => static function () use ($pdo, $deadline): void {
            $contacts = __DIR__ . '/kontakt_store.php';
            if (is_file($contacts)) {
                require_once $contacts;
            }
            if (function_exists('flow_contacts_list_backfill')) {
                try {
                    flow_contacts_list_backfill($pdo, $deadline);
                } catch (Throwable $e) {
                    error_log('tick contacts_list_backfill ' . $e::class);
                }
            }
        },
        'orderindex' => static function (): void {
            if (!function_exists('flow_purchase_sql_pdo') || !function_exists('flow_purchases_contact_index_backfill')) {
                return;
            }
            $orders = flow_purchase_sql_pdo();
            if (!$orders instanceof PDO) {
                return;
            }
            foreach (['flow_purchases_contact_index_backfill', 'flow_purchases_list_index_backfill', 'flow_purchases_list_json_backfill'] as $fn) {
                if (function_exists($fn)) {
                    try {
                        $fn($orders);
                    } catch (Throwable) {
                    }
                }
            }
            $purchaseApi = __DIR__ . '/purchase.php';
            if (is_file($purchaseApi)) {
                require_once $purchaseApi;
            }
            if (function_exists('flow_purchase_booking_ids')) {
                try {
                    $bookingCache = flow_purchase_booking_ids_cache_path();
                    if (is_file($bookingCache)) {
                        @unlink($bookingCache);
                    }
                    flow_purchase_booking_ids();
                } catch (Throwable) {
                }
            }
        },
        'bokningsmigr' => static function () use ($pdo, $driver): void {
            foreach (['flow_booking_week_query_migrate', 'flow_booking_company_canon'] as $fn) {
                if (function_exists($fn)) {
                    try {
                        $fn($pdo, $driver);
                    } catch (Throwable) {
                    }
                }
            }
        },
        'kontaktkolumner' => static function () use ($pdo, $driver): void {
            foreach (['flow_ensure_contact_emails', 'flow_ensure_contact_secondary_columns', 'flow_ensure_contact_search_prefix'] as $fn) {
                if (function_exists($fn)) {
                    try {
                        $fn($pdo, $driver);
                    } catch (Throwable $e) {
                        error_log('tick ' . $fn . ' ' . $e::class);
                    }
                }
            }
        },
        'kalenderlogg' => static function (): void {
            if (function_exists('flow_store') && function_exists('flow_calendar_log_backfill')) {
                try {
                    flow_calendar_log_backfill(flow_store());
                } catch (Throwable $e) {
                    error_log('tick calendar_log_backfill ' . $e::class);
                }
            }
        },
        'sparr_claims' => static function () use ($pdo): void {
            if (function_exists('flow_send_guard_legacy_claims_backfill')) {
                try {
                    flow_send_guard_legacy_claims_backfill($pdo);
                } catch (Throwable) {
                }
            }
        },
        'kodflytt' => static function () use ($pdo): void {
            // Engångsflytt av personliga koder till e-postkonton (src/auth_kodflytt.php). Idempotent, inga mejl.
            try {
                require_once __DIR__ . '/auth_kodflytt.php';
                flow_auth_kodflytt($pdo, function_exists('flow_auth_tenant_id') ? flow_auth_tenant_id() : 1);
            } catch (Throwable $e) {
                error_log('tick kodflytt ' . $e::class);
            }
        },
        'inkorg_lista' => static function () use ($pdo, $driver): void {
            if (function_exists('flow_inkorg_ensure_list_contact')) {
                try {
                    flow_inkorg_ensure_list_contact($pdo, $driver);
                } catch (Throwable) {
                }
            }
            // Sidvisningen läser bara list_status; ticken räknar (läser bara) rader där JSON säger öppen.
            if (function_exists('flow_inkorg_pdo_store')) {
                try {
                    $healStore = flow_inkorg_pdo_store();
                    if ($healStore instanceof FlowPdoInkorgStore) {
                        $healStore->countListStatusDrift();
                    }
                } catch (Throwable) {
                }
            }
        },
        'notishistorik' => static function (): void {
            if (function_exists('flow_notiser_history_refresh')) {
                try {
                    flow_notiser_history_refresh();
                } catch (Throwable) {
                }
            }
        },
        'esign' => static function (): void {
            // Högst tre original per körning. Misslyckad städning stoppar inte tick.
            try {
                $esignFile = __DIR__ . '/esign.php';
                if (is_file($esignFile)) {
                    require_once $esignFile;
                }
                if (function_exists('flow_esign_purge_originals')) {
                    flow_esign_purge_originals(3);
                }
            } catch (Throwable $e) {
                error_log('tick esign originals ' . $e::class);
            }
            try {
                $esignStore = __DIR__ . '/esign_store.php';
                if (is_file($esignStore)) {
                    require_once $esignStore;
                }
                if (function_exists('flow_esign_store_tick')) {
                    flow_esign_store_tick();
                }
            } catch (Throwable $e) {
                error_log('tick esign store ' . $e::class);
            }
        },
        'rensning' => static function () use ($pdo, $driver): void {
            flow_tick_retention($pdo);
            // Villkor 13.2: dygnsrensning av säkerhetskopior inför uppdatering (installationsgemensam, bara kund 1; aldrig undantag).
            try {
                require_once __DIR__ . '/schema_backup.php';
                flow_schema_backup_daily_purge();
            } catch (Throwable $e) {
                error_log('tick schema_backup_purge ' . $e::class);
            }
            // KOM-139: engångsstädning av Help Scout-nycklar, en gång per kund.
            try {
                flow_helpscout_keys_purge_once($pdo, $driver);
            } catch (Throwable $e) {
                error_log('tick helpscout_keys_purge ' . $e::class);
            }
        },
        'optimize' => static function () use ($pdo): void {
            try {
                flow_retention_optimize_step($pdo);
            } catch (Throwable $e) {
                error_log('tick optimize ' . $e::class);
            }
        },
    ];
}

/**
 * Rensning av loggar och köinnehåll som annars växer utan tak (ägarbeslut 22/11: kunddata sparas,
 * loggar och cachar ersätter det äldsta). Högst en gång per dygn: dagen stämplas före arbetet, så ett
 * fel inte upprepas varje tick. Kunddatatabeller rörs aldrig. Loggar bara antal rader, aldrig innehåll.
 * Egen tidsgräns på FLOW_TICK_RETENTION_SEC (2 s, aldrig förbi tickens PHP-gräns), kontrollerad före varje
 * varv om 500 rader. Slår gränsen till återställs dagsstämpeln, så nästa tick fortsätter (inte först nästa dygn).
 * $timeUp byts i tester mot en egen klocka.
 *
 * @return array<string, int> antal rensade rader per tabell eller typ
 */
function flow_tick_retention(PDO $pdo, ?int $now = null, ?callable $timeUp = null): array
{
    if (!function_exists('flow_settings_value') || !function_exists('flow_settings_put')) {
        return [];
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $day = date('Y-m-d', $now ?? time());
    $prevDay = '';
    try {
        $prevDay = (string) (flow_settings_value($pdo, $driver, 'retention_day') ?? '');
        if ($prevDay === $day) {
            return [];
        }
        if (!flow_settings_put($pdo, $driver, 'retention_day', $day)) {
            return [];
        }
    } catch (Throwable) {
        return [];
    }
    if ($timeUp === null) {
        $limit = microtime(true) + FLOW_TICK_RETENTION_SEC;
        $php = $GLOBALS['_FLOW_TICK_PHP_DEADLINE'] ?? null;
        if (is_float($php) || is_int($php)) {
            $limit = min($limit, (float) $php);
        }
        $timeUp = static fn (): bool => microtime(true) >= $limit;
    }
    $done = [];
    $step = static function (string $name, callable $fn) use (&$done, $timeUp): void {
        if ($timeUp()) {
            return;
        }
        try {
            $n = (int) $fn();
        } catch (Throwable $e) {
            error_log('tick rensning ' . $name . ' ' . $e::class);

            return;
        }
        $done[$name] = $n;
        if ($n > 0) {
            error_log('flow rensning ' . $name . ' rader=' . $n);
        }
    };
    $sendQueue = static function (callable $purge): int {
        $guard = function_exists('flow_send_guard_pdo') ? flow_send_guard_pdo() : null;
        if (!$guard instanceof PDO || !function_exists('flow_send_guard_purge_sent_jobs')) {
            return 0;
        }
        flow_send_guard_ensure($guard);
        if (!function_exists('flow_inkorg_thread_send_log_job_thread')) {
            require_once __DIR__ . '/inkorg_auto.php';
        }

        return (int) $purge($guard);
    };
    // Chefen 2026-11-26: job töms efter 14 dygn för alla slutstatusar. sent via spärrens egen funktion
    // (src/send_guard* rörs inte), failed och cancelled med samma tråd-id-stubbe (src/retention.php).
    $step('send_queue.job', static fn (): int => $sendQueue(static fn (PDO $g): int => flow_send_guard_purge_sent_jobs($g, FLOW_RETENTION_QUEUE_JOB_DAYS, $now, $timeUp)));
    $step('send_queue.job_closed', static fn (): int => $sendQueue(static fn (PDO $g): int => flow_retention_send_queue_closed_jobs($g, FLOW_RETENTION_QUEUE_JOB_DAYS, $now, $timeUp)));
    $step('mail_queue.job', static function () use ($now, $timeUp): int {
        $mq = function_exists('flow_mail_queue_pdo') ? flow_mail_queue_pdo() : null;

        return $mq instanceof PDO ? flow_mail_queue_purge_done_jobs($mq, FLOW_RETENTION_QUEUE_JOB_DAYS, $now, $timeUp) : 0;
    });
    if (function_exists('flow_log_retention_prune') && function_exists('flow_log_pdo')) {
        $logPdo = flow_log_pdo();
        if ($logPdo instanceof PDO) {
            foreach (flow_log_retention_kinds() as $kind) {
                $step('log_lines.' . $kind, static fn (): int => flow_log_retention_prune($logPdo, $kind, flow_log_retention_days(), $now, $timeUp));
            }
        }
    }
    $data = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($data instanceof PDO) {
        // De tre senaste bilderna behålls; utan taket på två bilder per körning, bara tidsgränsen.
        $step('contacts_write_snapshot', static function () use ($data, $timeUp): int {
            if (!function_exists('flow_contacts_maint_repo') || !flow_tenant_table_exists($data, flow_retention_driver($data), 'contacts_write_snapshot_meta')) {
                return 0;
            }

            return flow_contacts_maint_repo($data)->pruneSnapshots(FLOW_RETENTION_SNAPSHOT_KEEP, 1000, $timeUp);
        });
        foreach (array_keys(flow_retention_ttl_specs()) as $table) {
            $step($table, static fn (): int => flow_retention_ttl_prune($data, $table, FLOW_RETENTION_TTL_DAYS, $now, $timeUp));
        }
    }
    if ($data instanceof PDO) {
        $step('platform_status_events', static function () use ($data): int {
            if (!is_file(__DIR__ . '/platform_status/PlatformStatusRepository.php')) { return 0; }
            require_once __DIR__ . '/platform_status/PlatformStatusRepository.php';

            return FlowPlatformStatusRepository::on($data)->pruneKeepLatest(500); // senaste 500 per kind
        });
        $step('klicktest_runs', static function () use ($data): int {
            if (!is_file(__DIR__ . '/klicktest/KlicktestRepository.php')) { return 0; }
            require_once __DIR__ . '/klicktest/KlicktestRepository.php';

            return FlowKlicktestRepository::on($data)->pruneKeepLatest(500); // runs + info + steg för borttagna körningar
        });
        $step('klicktest_mail', static function () use ($data): int {
            if (!is_file(__DIR__ . '/klicktest/KlicktestRepository.php')) { return 0; }
            require_once __DIR__ . '/klicktest/KlicktestRepository.php';

            return FlowKlicktestRepository::on($data)->pruneMailKeepLatest(500);
        });
    }
    $step('app_error_webhook', static fn (): int => flow_retention_app_error_webhook(FLOW_RETENTION_TTL_DAYS, $now));
    if ($timeUp()) {
        try {
            flow_settings_put($pdo, $driver, 'retention_day', $prevDay);
        } catch (Throwable) {
        }
        error_log('flow rensning tidsgrans, fortsatter nasta tick');
    } else {
        // Första varv som gått hela vägen: engångs-OPTIMIZE kan börja (flow_retention_optimize_step, en tabell per tick).
        try {
            flow_retention_optimize_arm($pdo, $driver);
        } catch (Throwable) {
        }
    }

    return $done;
}

/** Stockholm-klocka för nattbackupen. Tester sätter _FLOW_BACKUP_NOW som unixtid. */
function flow_tick_backup_now(): DateTimeImmutable
{
    $zone = new DateTimeZone('Europe/Stockholm');
    $raw = $GLOBALS['_FLOW_BACKUP_NOW'] ?? null;
    if (is_int($raw) || (is_string($raw) && preg_match('/\A\d{1,12}\z/', $raw) === 1)) {
        return (new DateTimeImmutable('@' . (int) $raw))->setTimezone($zone);
    }

    return new DateTimeImmutable('now', $zone);
}

/**
 * Ett försök per Stockholm-natt, klockan 03. CLI gör det bara när testet ber om det,
 * så en testkörning mitt i natten inte hoppar över mejlen.
 */
function flow_tick_backup_due(PDO $pdo): bool
{
    if (empty($GLOBALS['_FLOW_TICK'])) {
        return false;
    }
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
    // php -S är testservern, inte webbens cron. Samma regel som CLI: backup
    // bara när testet ber om den, så klockan 03 inte hoppar över mejlen.
    if (($sapi === 'cli' || $sapi === 'phpdbg' || $sapi === 'cli-server') && empty($GLOBALS['_FLOW_TICK_BACKUP_ALLOW'])) {
        return false;
    }
    $now = flow_tick_backup_now();
    if ((int) $now->format('G') !== 3 && empty($GLOBALS['_FLOW_TICK_BACKUP_FORCE'])) {
        return false;
    }
    if (!function_exists('flow_settings_value')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $stamp = (string) (flow_settings_value($pdo, $driver, 'migrate_backup_night') ?? '');

    return $stamp !== $now->format('Y-m-d');
}

/**
 * mode=run med den gallring backupen redan har. Stämplar natten även vid fel,
 * så nästa tick samma natt kan skicka mejl. null betyder att det inte var dags.
 *
 * @return array{ok:bool,ms:int,count:int,error?:string}|null
 */
function flow_tick_nightly_backup(PDO $pdo): ?array
{
    if (!flow_tick_backup_due($pdo)) {
        return null;
    }
    $now = flow_tick_backup_now();
    $day = $now->format('Y-m-d');
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $started = microtime(true);
    $ok = false;
    $file = __DIR__ . '/migrate/backup.php';
    if (is_file($file)) {
        require_once $file;
    }
    $prevLimit = (int) ini_get('max_execution_time');
    if ($prevLimit !== 0 && $prevLimit < 180 && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
        set_time_limit(180);
    }
    try {
        if (function_exists('flow_migrate_backup_from_tick')) {
            $result = flow_migrate_backup_from_tick();
            $ok = !empty($result['ok']) && !empty($result['written']);
        }
    } catch (Throwable $e) {
        error_log('tick migrate.backup ' . $e::class);
        $ok = false;
    } finally {
        if ($prevLimit !== 0 && $prevLimit < 180 && PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            set_time_limit($prevLimit);
        }
    }
    if (function_exists('flow_settings_put')) {
        try {
            flow_settings_put($pdo, $driver, 'migrate_backup_night', $day);
        } catch (Throwable $e) {
            error_log('tick migrate.backup ' . $e::class);
        }
    }
    if (!$ok && function_exists('flow_log_app_error')) {
        flow_log_app_error('tick', 'nattbackup misslyckades', [
            'level' => 'info',
            'dedupe_seconds' => 86400,
            'skip_request' => true,
            'path' => '/tick.php',
        ]);
    }
    $job = [
        'ok' => $ok,
        'ms' => (int) round((microtime(true) - $started) * 1000),
        'count' => $ok ? 1 : 0,
    ];
    if (!$ok) {
        $job['error'] = 'fel';
    }

    return $job;
}

/** @return array{ok: bool, count: int, skipped?: string, error?: string} */
function flow_tick_guard_live(float $deadline): array
{
    $file = __DIR__ . '/send_guard.php';
    if (is_file($file)) {
        require_once $file;
    }
    if (!function_exists('send_guard_drain')) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'saknas'];
    }
    if (!function_exists('flow_send_guard_tick_drain_enabled') || !flow_send_guard_tick_drain_enabled()) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'av'];
    }
    $result = send_guard_drain([
        'exclude_booking' => true,
        'limit' => 5,
        'deadline' => $deadline,
    ]);
    if (!is_array($result)) {
        return ['ok' => false, 'count' => 0, 'error' => 'fel'];
    }
    $reason = (string) ($result['reason'] ?? '');
    $count = max(0, (int) ($result['sent'] ?? 0));
    if ($reason === 'error' || $reason === 'sql' || $reason === 'killed') {
        return ['ok' => false, 'count' => $count, 'error' => 'fel'];
    }
    if (function_exists('flow_send_once_purge')) {
        try {
            flow_send_once_purge();
        } catch (Throwable) {
        }
    }
    return ['ok' => true, 'count' => $count];
}

/**
 * Stegtid för ett delsteg i inkorg-jobbet. Bara steg över tröskeln (100 ms) och högst åtta, så slow-raden blir kort.
 * Namnen är fasta ord. Mätningen kastar aldrig.
 *
 * @param array<string, int> $steps
 */
function flow_tick_inkorg_step(array &$steps, string $name, float $since): void
{
    try {
        $ms = (int) round((microtime(true) - $since) * 1000);
        $min = (int) ($GLOBALS['_FLOW_INKORG_STEP_MIN_MS'] ?? 100);
        // Taket 8 är fullt: graph, wlist, wcount, warm, rebook, close, learn, filed. Ett nionde steg trängs ut tyst: höj taket först.
        if ($ms >= $min && count($steps) < 8 && preg_match('/^[a-z]{1,12}$/', $name) === 1) {
            $steps[$name] = $ms;
        }
    } catch (Throwable) {
    }
}

/** Delsteg-noten för slow-raden: «steps=graph:120,warm:300», eller tom sträng när inget steg var över tröskeln. */
function flow_tick_inkorg_steps_note(): string
{
    try {
        $steps = $GLOBALS['_FLOW_TICK_INKORG_STEPS'] ?? [];
        $g = (string) ($GLOBALS['_FLOW_TICK_GRAPH_NOTE'] ?? '');
        $gn = $g !== '' ? 'graph=' . $g : '';
        if (!is_array($steps) || $steps === []) {
            return $gn;
        }
        $bits = [];
        foreach ($steps as $name => $ms) {
            $bits[] = $name . ':' . (int) $ms;
        }

        $q = (int) ($GLOBALS['_FLOW_DB_QCOUNT'] ?? 0);
        $db = $q > 0 ? ' db=' . (int) round((float) ($GLOBALS['_FLOW_DB_MS'] ?? 0)) . ',q=' . $q : '';

        $xai = function_exists('flow_ext_note') ? flow_ext_note() : '';

        return 'steps=' . implode(',', $bits) . ($gn !== '' ? ' ' . $gn : '') . $db . $xai;
    } catch (Throwable) {
        return '';
    }
}

/** @return array{ok: bool, count: int, skipped?: string, error?: string} */
function flow_tick_inkorg_live(float $deadline): array
{
    $count = 0;
    $deltaOk = true;
    // Stegtider för slow-raden (tick.php). Nollställs här; inkorg-jobbet körs en gång per tenant och tick.
    $steps = &$GLOBALS['_FLOW_TICK_INKORG_STEPS'];
    $steps = [];
    $t = microtime(true);
    flow_tick_run_step('graph', false);
    if (function_exists('flow_graph_mail_tick') || function_exists('flow_graph_delta')) {
        // Graph lämnar minst 1,5 s av jobbets tid till delstegen nedan, så de inte svälter när Graph är långsamt.
        $graphDeadline = $deadline - microtime(true) > 2.5 ? $deadline - 1.5 : $deadline;
        try {
            $result = function_exists('flow_graph_mail_tick') ? flow_graph_mail_tick($graphDeadline) : ['delta' => flow_graph_delta(0, 3)];
            $delta = (array) ($result['delta'] ?? $result);
            $deltaOk = !array_key_exists('ok', $delta) || !empty($delta['ok']);
            foreach ((array) ($delta['boxes'] ?? []) as $box) {
                if (is_array($box)) {
                    $count += (int) ($box['new'] ?? 0);
                }
            }
        } catch (Throwable) {
            $deltaOk = false;
        }
        flow_tick_inkorg_step($steps, 'graph', $t);
    } else {
        return ['ok' => true, 'count' => 0, 'skipped' => 'saknas'];
    }
    // Delstegen (warm, rebook, close, learn, file_missed) körs i portioner om högst 10 rader. Före varje steg
    // kollas deadline; det som inte hinns ligger kvar köat till nästa tick (KOM-75, #741).
    $room = static fn (float $min): bool => $deadline - microtime(true) >= $min;
    if (!$room(0.2)) {
        return ['ok' => $deltaOk, 'count' => $count];
    }
    $t = microtime(true);
    flow_tick_run_step('warm', false);
    if (function_exists('flow_inkorg_tick_warm')) {
        try {
            // 0,6 s reserveras så att rebook, close, learn och filed (0,5 s vardera) inte svälts; 2,5 s ligger över normal warm-tid (0,6–0,8 s).
            flow_inkorg_tick_warm(min($deadline - 0.6, microtime(true) + 2.5));
        } catch (Throwable) {
        }
    }
    flow_tick_inkorg_step($steps, 'warm', $t);
    $learned = 0;
    $retried = 0;
    $t = microtime(true);
    flow_tick_run_step('rebook', false);
    if ($room(0.5) && function_exists('flow_rebook_pending_drain')) {
        try {
            $retried = flow_rebook_pending_drain(10);
        } catch (Throwable) {
            $retried = 0;
        }
    }
    flow_tick_inkorg_step($steps, 'rebook', $t);
    $closes = 0;
    $t = microtime(true);
    flow_tick_run_step('close', false);
    if ($room(0.5) && function_exists('flow_inkorg_close_retry_drain')) {
        try {
            $closes = flow_inkorg_close_retry_drain(10);
        } catch (Throwable) {
            $closes = 0;
        }
    }
    flow_tick_inkorg_step($steps, 'close', $t);
    $t = microtime(true);
    flow_tick_run_step('learn', false);
    if ($room(0.5) && function_exists('flow_inkorg_learn_drain')) {
        try {
            $learned = flow_inkorg_learn_drain(10);
        } catch (Throwable) {
            $learned = 0;
        }
    }
    flow_tick_inkorg_step($steps, 'learn', $t);
    $filed = 0;
    $t = microtime(true);
    flow_tick_run_step('filed', false);
    if ($room(0.5) && function_exists('flow_inkorg_file_missed')) {
        try {
            $filed = flow_tick_filed_run($deadline);
        } catch (Throwable) {
            $filed = 0;
        }
    }
    flow_tick_inkorg_step($steps, 'filed', $t);

    return [
        'ok' => $deltaOk,
        'count' => $count + $learned + $retried + $closes + $filed,
    ];
}

/** Filed-steget (flow_inkorg_file_missed dry=0) körs högst var 15:e minut per kund. Settings är en tabell per databas. */
const FLOW_TICK_FILED_AT_KEY = 'tick_filed_at';
/** Rotationsmarkören: sista tråden som hanns i föregående körning. Tom = börja från början. */
const FLOW_TICK_FILED_AFTER_KEY = 'tick_filed_after';
const FLOW_TICK_FILED_EVERY_SEC = 900;
const FLOW_TICK_FILED_BUDGET_SEC = 1.5;

/**
 * Stämplar försöket före arbetet, så ett fel eller avbrott ger inte omkörning varje tick. Tidsbudgeten avbryter mellan
 * trådar; det som inte hanns tas av nästa körning, som börjar efter sista tråden. Inget går förlorat: steget är idempotent.
 * shortcut: utan SQL (ingen settings) körs steget utan spärr och utan rotation, som förr; prod är SQL, upgrade om JSON-läge kvarstår.
 */
function flow_tick_filed_run(float $deadline): int
{
    $pdo = flow_tick_pdo();
    $sql = $pdo instanceof PDO && function_exists('flow_settings_put') && function_exists('flow_settings_value');
    $driver = $sql && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $after = '';
    if ($sql) {
        $now = time();
        $at = flow_settings_value($pdo, $driver, FLOW_TICK_FILED_AT_KEY);
        $age = is_string($at) && ctype_digit($at) ? $now - (int) $at : -1;
        if ($age >= 0 && $age < FLOW_TICK_FILED_EVERY_SEC) {
            return 0;
        }
        flow_settings_put($pdo, $driver, FLOW_TICK_FILED_AT_KEY, (string) $now);
        $after = (string) (flow_settings_value($pdo, $driver, FLOW_TICK_FILED_AFTER_KEY) ?? '');
    }
    $row = flow_inkorg_file_missed([
        'dry' => 0,
        'limit' => 10,
        'deadline' => min($deadline, microtime(true) + FLOW_TICK_FILED_BUDGET_SEC),
        'after' => $after,
    ]);
    if ($sql) {
        // Avbruten före första tråden: behåll gamla markören, annars svälts sena trådar.
        $lastTid = substr((string) ($row['last'] ?? ''), 0, 200);
        $next = empty($row['partial']) ? '' : ($lastTid !== '' ? $lastTid : $after);
        flow_settings_put($pdo, $driver, FLOW_TICK_FILED_AFTER_KEY, $next);
    }

    return (int) ($row['changed'] ?? 0);
}

/**
 * Curl-tid för ett klassningsanrop. Kvarvarande tid mot luckan, tickens
 * deadline och Loopias 25 s, minus säkerhetsmarginalen. Under minimum
 * returneras det som är kvar och anropet ska inte starta.
 */
function flow_tick_classify_php_seconds(float $deadline): int
{
    $left = flow_tick_classify_left($deadline);
    if ($left < FLOW_TICK_CLASSIFY_CALL_MIN_SEC) {
        return max(0, (int) floor($left));
    }

    return max(1, (int) floor($left - FLOW_TICK_CLASSIFY_SAFETY_SEC));
}

function flow_tick_classify_left(float $deadline): float
{
    $now = microtime(true);
    $left = $deadline - $now;
    $php = $GLOBALS['_FLOW_TICK_PHP_DEADLINE'] ?? null;
    if (is_float($php) || is_int($php)) {
        $left = min($left, (float) $php - $now);
    }
    $left = min($left, flow_tick_wall_started() + FLOW_PHP_HARD_LIMIT_SEC - $now);

    return $left;
}

function flow_tick_classify_may_call(float $deadline): bool
{
    return flow_tick_classify_left($deadline) >= FLOW_TICK_CLASSIFY_CALL_MIN_SEC;
}

/** Kön har ett ärende som får prövas nu. Hoppar vi över då skrivs en felloggrad. */
function flow_tick_classify_has_due(): bool
{
    if (!function_exists('flow_auto_classify_pending_read')) {
        return false;
    }
    $clock = function_exists('flow_auto_classify_clock') ? flow_auto_classify_clock() : time();
    foreach (flow_auto_classify_pending_read() as $row) {
        $nextAt = is_array($row) ? (int) ($row['next_at'] ?? 0) : 0;
        if ($nextAt <= $clock) {
            return true;
        }
    }

    return false;
}

/** Minsta tid innan ett xAI-anrop startas. Curl kortas till det som ryms. */
function flow_tick_classify_xai_need_sec(): float
{
    return FLOW_TICK_CLASSIFY_CALL_MIN_SEC;
}

/** Ett xAI-anrop startas bara när minst 8 s ryms före den hårda väggen. */
function flow_tick_classify_xai_ok(float $deadline): bool
{
    return flow_tick_classify_left($deadline) >= flow_tick_classify_xai_need_sec();
}

function flow_tick_classify_backoff_active(): bool
{
    if (!function_exists('flow_mail_queue_pdo') || !function_exists('flow_mail_queue_state_get')) {
        return false;
    }
    try {
        $pdo = flow_mail_queue_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        $until = (int) flow_mail_queue_state_get($pdo, 'classify_xai_backoff_until');
    } catch (Throwable) {
        return false;
    }
    $now = function_exists('flow_mail_queue_now') ? flow_mail_queue_now() : time();

    return $until > $now;
}

/**
 * Bokför om det sista xAI-anropet tog timeout. Ticken: två i rad ger paus i FLOW_TICK_CLASSIFY_BACKOFF_SEC och en
 * rad i felloggen (en gång per paus), serien nollas. Jobbet (docs/bakgrundsjobb.md): tre i rad öppnar brytaren, och
 * pausen växer 10, 30, 60 min. Serien nollas inte vid pausen, så nästa körning efter provtiden gör ett enda
 * provanrop (flow_tick_classify_calls_allowed) och en timeout till öppnar brytaren direkt igen.
 * Ett lyckat eller felsvarande anrop nollar serien. Inget anrop ändrar inget. Samma state-nycklar i båda lägena.
 */
function flow_tick_classify_backoff_record(bool $called, bool $timedOut, bool $asJob = false): void
{
    if (!$called || !function_exists('flow_mail_queue_pdo') || !function_exists('flow_mail_queue_state_get') || !function_exists('flow_mail_queue_state_set')) {
        return;
    }
    try {
        $pdo = flow_mail_queue_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        $streak = $timedOut ? (int) flow_mail_queue_state_get($pdo, 'classify_xai_timeout_streak') + 1 : 0;
        $after = $asJob ? FLOW_JOB_KLASSNING_BREAKER_AFTER : FLOW_TICK_CLASSIFY_BACKOFF_AFTER;
        if ($streak >= $after) {
            $now = function_exists('flow_mail_queue_now') ? flow_mail_queue_now() : time();
            $pause = $asJob ? [600, 1800, 3600][min(2, $streak - $after)] : FLOW_TICK_CLASSIFY_BACKOFF_SEC;
            flow_mail_queue_state_set($pdo, 'classify_xai_backoff_until', (string) ($now + $pause));
            if (!$asJob) {
                $streak = 0;
            }
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('tick', $asJob ? 'xAI-klassning (jobb) pausad ' . intdiv($pause, 60) . ' min efter ' . $streak . ' timeouts i rad' : 'xAI-klassning pausad 15 min efter två timeouts i rad');
            }
        }
        flow_mail_queue_state_set($pdo, 'classify_xai_timeout_streak', (string) $streak);
    } catch (Throwable) {
    }
}

/** PHP:s tidsgräns i klassningen. Tester kan fånga värdet med _FLOW_TICK_SET_TIME_LIMIT. */
function flow_tick_set_time_limit(int $seconds): void
{
    $hook = $GLOBALS['_FLOW_TICK_SET_TIME_LIMIT'] ?? null;
    if ($hook instanceof Closure) {
        $hook($seconds);

        return;
    }
    if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        @set_time_limit($seconds);
    }
}

/**
 * Ett klassningsanrop per tick. Två anrop hann inte före Loopias 25 s.
 * Jobbet `klassning` (docs/bakgrundsjobb.md) har sin egen väggtid: ett anrop per körning (FLOW_JOB_KLASSNING_CALLS),
 * inget efter en timeout, och bara ett provanrop när brytaren varit öppen (serien står kvar på tre eller fler).
 */
function flow_tick_classify_calls_allowed(float $deadline): int
{
    if (!empty($GLOBALS['_FLOW_CLASSIFY_JOB'])) {
        return flow_job_klassning_calls_allowed($deadline);
    }

    return flow_tick_classify_may_call($deadline) ? 1 : 0;
}

/**
 * Klassning efter offertsvepet, ett ärende. Ticken lämnar klassningen till jobbet `klassning` (jobb.php) när det
 * körts inom FLOW_JOB_HANDOFF_SEC, och tar annars en hyra i job_state med samma namn som jobbet, så de två
 * aldrig klassar samtidigt. Config `jobs.klassning` = `tick` tvingar ticken, `egen` tvingar jobbet.
 *
 * @return array{ok: bool, ms: int, count: int, skipped?: string}
 */
function flow_tick_classify_later(float $deadline): array
{
    flow_tick_job_begin('classify', true);
    $mode = flow_job_mode('klassning');
    if ($mode === 'egen' || ($mode === 'auto' && flow_job_recent_run('klassning'))) {
        return ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'jobb'];
    }
    $out = null;
    $run = flow_job_run('klassning', static function () use ($deadline, &$out): void {
        $out = flow_tick_classify_core($deadline, false);
    }, ['budget' => (int) ceil(FLOW_TICK_CLASSIFY_BUDGET_SEC), 'run_prefix' => 'tick-']);
    if ($run['status'] === 'busy') {
        return ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'jobb_kor'];
    }
    if ($run['status'] === 'unavailable') {
        // job_state går inte att nå. Jobbet når den inte heller, så ticken klassar som förut.
        return flow_tick_classify_core($deadline, false);
    }

    return $out ?? ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'fel'];
}

/**
 * Själva klassningen, gemensam för ticken ($asJob=false) och jobbet ($asJob=true). Curl slutar före den hårda
 * 25 s-väggen. Under 8 s kvar startas inget anrop.
 *
 * @return array{ok: bool, ms: int, count: int, skipped?: string}
 */
function flow_tick_classify_core(float $deadline, bool $asJob): array
{
    $start = microtime(true);
    if (!flow_tick_classify_may_call($deadline)) {
        if (flow_tick_classify_has_due() && function_exists('flow_inkorg_classify_fellogg')) {
            flow_inkorg_classify_fellogg('classify_skipped');
        }

        return ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    }
    $stub = $GLOBALS['_FLOW_TICK_CLASSIFY'] ?? null;
    if ($stub instanceof Closure) {
        try {
            $raw = $stub($deadline);
        } catch (Throwable) {
            $raw = ['ok' => true, 'count' => 0, 'skipped' => 'fel'];
        }
        if (!is_array($raw)) {
            $raw = ['ok' => true, 'count' => 0];
        }

        return flow_tick_public_job($raw, (int) round((microtime(true) - $start) * 1000));
    }
    $prevDrain = $GLOBALS['_FLOW_CLASSIFY_DRAIN'] ?? null;
    $prevDeadline = $GLOBALS['_FLOW_CLASSIFY_TICK_DEADLINE'] ?? null;
    $GLOBALS['_FLOW_CLASSIFY_DRAIN'] = true;
    $GLOBALS['_FLOW_CLASSIFY_RETRY_TICK_QUOTES'] = 0;
    $GLOBALS['_FLOW_CLASSIFY_TICK_DEADLINE'] = $deadline;
    $n = 0;
    $skipped = '';
    try {
        if (function_exists('flow_auto_classify_requeue_failed')) {
            flow_auto_classify_requeue_failed(20);
        }
        if (!flow_tick_classify_may_call($deadline) || !flow_tick_classify_xai_ok($deadline)) {
            if (flow_tick_classify_has_due() && function_exists('flow_inkorg_classify_fellogg')) {
                flow_inkorg_classify_fellogg('classify_skipped');
            }
            $skipped = 'tidsgrans';
        } elseif (flow_tick_classify_backoff_active()) {
            // Bara xAI pausas. Requeue ovan och quote_admit_missing nedan körs varje tick.
            $skipped = 'backoff';
        } elseif (!$asJob && !flow_tick_lock_renew_outside()) {
            $skipped = 'hyra';
        } else {
            // Samma höga tak som ticken startade med. Aldrig luckans reserv + 5 s:
            // PHP räknar om från anropet och två 15 s-anrop dog då på 25 s.
            // Gränsen sätts av flow_tick_classify_left, inte av PHP:s ofångbara tidsgräns.
            // Jobbet har sin egen tidsgräns (jobb.php) och ingen tickhyra att förnya.
            if (!$asJob) {
                flow_tick_set_time_limit(flow_tick_request_php_seconds());
            }
            unset($GLOBALS['_FLOW_AUTO_LLM_TRANSPORT'], $GLOBALS['_FLOW_INKORG_LLM_TRIED']);
            if (function_exists('flow_auto_classify_pending_drain')) {
                $drainT0 = microtime(true);
                $n = flow_auto_classify_pending_drain(flow_tick_classify_calls_allowed($deadline));
                if (function_exists('flow_timing_add')) {
                    flow_timing_add('klass_drain', microtime(true) - $drainT0);
                }
            }
            flow_tick_classify_backoff_record(
                !empty($GLOBALS['_FLOW_AUTO_LLM_TRANSPORT']),
                function_exists('flow_inkorg_llm_transport_timeout') && flow_inkorg_llm_transport_timeout(),
                $asJob
            );
        }
    } catch (Throwable) {
        $n = 0;
        if ($skipped === '') {
            $skipped = 'fel';
        }
    } finally {
        if ($prevDrain === null) {
            unset($GLOBALS['_FLOW_CLASSIFY_DRAIN']);
        } else {
            $GLOBALS['_FLOW_CLASSIFY_DRAIN'] = $prevDrain;
        }
        if ($prevDeadline === null) {
            unset($GLOBALS['_FLOW_CLASSIFY_TICK_DEADLINE']);
        } else {
            $GLOBALS['_FLOW_CLASSIFY_TICK_DEADLINE'] = $prevDeadline;
        }
    }
    $admitted = 0;
    if (function_exists('flow_auto_quote_admit_missing') && flow_tick_classify_left($deadline) >= 1.0) {
        try {
            $admitT0 = microtime(true);
            $admitted = flow_auto_quote_admit_missing(2);
            if (function_exists('flow_timing_add')) {
                flow_timing_add('klass_admit', microtime(true) - $admitT0);
            }
        } catch (Throwable) {
            $admitted = 0;
        }
    }
    $out = [
        'ok' => true,
        'ms' => (int) round((microtime(true) - $start) * 1000),
        'count' => $n,
        'admitted' => $admitted,
    ];
    if ($skipped !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $skipped) === 1) {
        $out['skipped'] = $skipped;
    }

    return $out;
}

/**
 * Klassningens lucka, efter offertkön, stängsvepet och Graph-intaget (inkorg).
 * Intaget körs först så nya mejl alltid hämtas även när xAI är långsamt. Luckan
 * är högst FLOW_TICK_CLASSIFY_BUDGET_SEC och aldrig längre än det som återstår av
 * tickens deadline. Ingen tid läggs tillbaka på deadline. Ett xAI-anrop startas
 * bara när curl-timeouten plus marginal ryms, annars skipped=tidsgrans och posten
 * ligger kvar i classify_pending. Två ticks i rad med timeout pausar klassningen
 * i 15 minuter (skipped=backoff). Kodklassning vid intaget (regler, köpta
 * lead-källor) väntar aldrig på xAI.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_classify_slot(array &$jobs, ?float $tickDeadline = null): float
{
    if (!function_exists('flow_auto_classify_pending_drain') && !function_exists('flow_auto_classify_requeue_failed')) {
        return 0.0;
    }
    $start = microtime(true);
    $slotDeadline = $start + FLOW_TICK_CLASSIFY_BUDGET_SEC;
    if ($tickDeadline !== null) {
        $slotDeadline = min($slotDeadline, $tickDeadline);
    }
    try {
        $jobs['classify'] = flow_tick_classify_later($slotDeadline);
    } catch (Throwable) {
        $jobs['classify'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'fel'];
    }

    return microtime(true) - $start;
}

/**
 * PHP-tid kvar för tick-anropet: aldrig mer än det som återstår av tickens PHP-tak (FLOW_TICK_PHP_CAP_SEC, 15 s
 * från requestens start, under Loopias vägg FLOW_PHP_HARD_LIMIT_SEC). Jobbens cap + 5 (flow_tick_one) begränsas av samma värde. Tidigare 45–120 s, vilket lät maintenance, resend och offertjobbet leva
 * förbi väggen (KOM-75, #741). set_time_limit räknas om från anropet, därför beräknas värdet vid varje anrop.
 */
function flow_tick_request_php_seconds(): int
{
    $cap = min(FLOW_PHP_HARD_LIMIT_SEC, FLOW_TICK_PHP_CAP_SEC);
    $left = flow_tick_wall_started() + $cap - microtime(true);

    return max(1, (int) floor(min($cap, $left)));
}

/**
 * PHP:s tidsgräns är ofångbar och får inte vara jobbets budget.
 * quote_drain får förarbetsbudgeten plus en sendMail-curl, högst 45.
 * Den får inte tickens tak på 120: det var väggen som lät graph_send stå
 * i två minuter. Övriga jobb behåller taket lika med sin budget.
 */
function flow_tick_job_php_seconds(string $name, float $cap): int
{
    $seconds = max(1, (int) ceil($cap));
    if ($name === 'quote_drain') {
        $wall = function_exists('flow_quote_drain_wall_sec') ? flow_quote_drain_wall_sec() : 40.0;

        return (int) min(45, max($seconds, (int) ceil($wall)));
    }

    return $seconds;
}

/**
 * @param callable(float): array $fn
 * @return array{ok: bool, ms: int, count: int, skipped?: string, error?: string}
 */
function flow_tick_one(string $name, float $deadline, callable $fn, ?float $budget = null, ?float $minLeft = null): array
{
    flow_tick_job_begin($name, true);
    $start = microtime(true);
    $left = $deadline - $start;
    $budget ??= flow_tick_job_budgets()[$name] ?? 5.0;
    $minLeft ??= flow_tick_job_min_seconds()[$name] ?? 0.5;
    if ($left < $minLeft) {
        return ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    }
    $cap = min($left, $budget);
    $jobDeadline = $start + $cap;
    if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        // Jobbets tak plus marginal, inte tickens 98 s: en skenande callable ska dödas nära sin budget. Taket återställs efter jobbet.
        @set_time_limit(min(flow_tick_request_php_seconds(), flow_tick_job_php_seconds($name, $cap) + 5));
    }
    try {
        $raw = $fn($jobDeadline);
        if (!is_array($raw)) {
            $raw = ['ok' => false, 'count' => 0, 'error' => 'fel'];
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('tick', $name . ' ' . $e::class);
        }
        $raw = ['ok' => false, 'count' => 0, 'error' => 'fel'];
    } finally {
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            @set_time_limit(flow_tick_request_php_seconds());
        }
    }
    return flow_tick_public_job($raw, (int) round((microtime(true) - $start) * 1000));
}

/**
 * @param array<string, mixed> $raw
 * @return array{ok: bool, ms: int, count: int, prep_ms?: int, skipped?: string, error?: string}
 */
function flow_tick_public_job(array $raw, int $ms): array
{
    $out = [
        'ok' => !empty($raw['ok']),
        'ms' => max(0, $ms),
        'count' => max(0, (int) ($raw['count'] ?? 0)),
    ];
    if (isset($raw['prep_ms']) && is_int($raw['prep_ms']) && $raw['prep_ms'] >= 0) {
        $out['prep_ms'] = $raw['prep_ms']; // offertkön: tid före första claim
    }
    $skipped = trim((string) ($raw['skipped'] ?? ''));
    if ($skipped !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $skipped) === 1) {
        $out['skipped'] = $skipped;
        $out['ok'] = true;
    }
    if (empty($out['ok'])) {
        $err = trim((string) ($raw['error'] ?? 'fel'));
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $err) !== 1) {
            $err = 'fel';
        }
        $out['error'] = $err;
    }
    return $out;
}

/** @return callable(float): array */
function flow_tick_job(string $name, callable $live): callable
{
    $key = match ($name) {
        'guard' => '_FLOW_TICK_GUARD',
        'inkorg' => '_FLOW_TICK_INKORG',
        default => '',
    };
    $stub = $key !== '' ? ($GLOBALS[$key] ?? null) : null;
    if ($stub instanceof Closure) {
        return $stub;
    }
    return $live;
}

/**
 * Trådar svepet skulle ta nu. Samma urval som körningen. Ingen stängning.
 *
 * @return list<string>
 */
function flow_tick_close_quoted_candidate_ids(PDO $pdo, int $limit, int $now): array
{
    $limit = max(1, min(20, $limit));
    if (!function_exists('flow_mail_queue_sent_offer_thread_ids') || !function_exists('flow_mail_queue_stamp')) {
        return [];
    }
    $since = flow_mail_queue_stamp($now - 86400);
    $ids = [];
    foreach (flow_mail_queue_sent_offer_thread_ids($pdo, $since, $limit) as $id) {
        $tid = trim((string) $id);
        if ($tid !== '' && !str_contains($tid, '@')) {
            $ids[] = $tid;
        }
    }

    return $ids;
}

/** Tid, antal, hopporsak och senaste fel. Samma tabell som close_quoted_sweep_at. v är högst 255 tecken. */
function flow_tick_close_quoted_remember(int $count, string $skipped, string $error): void
{
    if (!function_exists('flow_mail_queue_pdo') || !function_exists('flow_mail_queue_stamp') || !function_exists('flow_mail_queue_state_set')) {
        return;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    if (preg_match('/^[a-z0-9_-]{0,32}$/', $skipped) !== 1) {
        $skipped = '';
    }
    if (function_exists('flow_log_mask_text')) {
        $error = trim(flow_log_mask_text($error));
    }
    $error = trim((string) (preg_replace('/[^\s@]+@[^\s@]+/', '', $error) ?? ''));
    $error = trim((string) (preg_replace('/\s+/', ' ', $error) ?? ''));
    $error = mb_substr($error, 0, 80);
    $payload = [
        'at' => flow_mail_queue_stamp(),
        'count' => max(0, $count),
        'skipped' => $skipped,
        'error' => $error,
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || strlen($json) > 250) {
        $payload['error'] = mb_substr($error, 0, 40);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    }
    if (!is_string($json) || strlen($json) > 255) {
        return;
    }
    try {
        flow_mail_queue_state_set($pdo, 'close_quoted_last', $json);
    } catch (Throwable) {
    }
}

/**
 * Fångst för offerter som kön redan skickat. Samma stängning som inbox.close_quoted,
 * bara trådar med en skickad offertrad senaste dygnet. Högst 20. Inte hela inkorgen.
 * Körs högst var 10:e minut om $force är falsk. Returen är alltid ok.
 * Varje utfall, även hopp, sparas som close_quoted_last.
 *
 * @return array{ok: bool, count: int, skipped?: string, error?: string}
 */
function flow_tick_close_quoted_sweep(float $deadline, int $limit = 20, bool $force = false): array
{
    $limit = max(1, min(20, $limit));
    $finish = static function (int $count, string $skipped, string $error = '') : array {
        flow_tick_close_quoted_remember($count, $skipped, $error);
        $out = ['ok' => true, 'count' => $count];
        if ($skipped !== '') {
            $out['skipped'] = $skipped;
        }
        if ($error !== '') {
            $out['error'] = $error;
        }

        return $out;
    };
    if ($deadline - microtime(true) < 0.2) {
        return $finish(0, 'tidsgrans');
    }
    if (!function_exists('flow_mail_queue_pdo') || !function_exists('flow_inkorg_close_quoted_sent') || !function_exists('flow_mail_queue_stamp') || !function_exists('flow_mail_queue_state_get') || !function_exists('flow_mail_queue_state_set')) {
        return $finish(0, 'saknas');
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return $finish(0, 'sql');
    }
    $now = function_exists('flow_mail_queue_now') ? flow_mail_queue_now() : time();
    if (!$force) {
        $raw = flow_mail_queue_state_get($pdo, 'close_quoted_sweep_at');
        $last = $raw !== '' ? strtotime($raw) : false;
        if ($last !== false && $last > $now - 600) {
            return $finish(0, 'vantar');
        }
    }
    flow_mail_queue_state_set($pdo, 'close_quoted_sweep_at', flow_mail_queue_stamp($now));
    try {
        $ids = flow_tick_close_quoted_candidate_ids($pdo, $limit, $now);
    } catch (Throwable) {
        return $finish(0, 'sql');
    }
    $n = 0;
    $tried = [];
    foreach ($ids as $tid) {
        if ($deadline - microtime(true) < 0.2) {
            break;
        }
        $tried[] = $tid;
        try {
            flow_inkorg_close_quoted_sent($tid);
        } catch (Throwable $e) {
            $triedError = $e->getMessage();
        }
        $n++;
    }
    $error = '';
    if (isset($triedError) && $triedError !== '') {
        $error = $triedError;
    }
    if ($tried !== [] && function_exists('flow_inkorg_close_retry_read')) {
        $retry = flow_inkorg_close_retry_read();
        foreach ($tried as $tid) {
            $why = trim((string) ($retry[$tid]['why'] ?? ''));
            if ($why !== '') {
                $error = $why;
            }
        }
    }

    return $finish($n, '', $error);
}

/**
 * Kort feltext till tickloggen. Högst 120 tecken. Inga adresser, Bearer eller nycklar.
 */
function flow_tick_job_error_detail(string $raw): string
{
    $raw = str_replace(["\r", "\n", "\t"], ' ', $raw);
    $raw = preg_replace('/Bearer\s+\S+/iu', '', $raw) ?? $raw;
    $raw = preg_replace('/\bBearer\b/iu', '', $raw) ?? $raw;
    $raw = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $raw) ?? $raw;
    $raw = preg_replace('/\S*(?:nyckel|secret|token|password|passwd|api[_-]?key)\S*/iu', '', $raw) ?? $raw;
    $raw = preg_replace('/\b[A-Za-z0-9+\/=_-]{20,}\b/u', '', $raw) ?? $raw;
    $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
    if (function_exists('mb_substr')) {
        $raw = mb_substr($raw, 0, 120);
    } else {
        $raw = substr($raw, 0, 120);
    }

    return trim($raw);
}

/**
 * Jobbraderna `namn:ms` eller `namn:ms:flagga` (flagga = hopporsak eller e-<fel>), samma form som tlog.
 * Bara validerade namn och flaggor, aldrig adresser eller värden.
 *
 * @param array<string, array<string, mixed>> $jobs
 * @return array{0: list<string>, 1: list<string>} rader och feldetaljer (namn, tab, text)
 */
function flow_tick_jobs_parts(array $jobs): array
{
    $parts = [];
    $details = [];
    foreach ($jobs as $name => $job) {
        if (!is_array($job)) {
            continue;
        }
        $name = strtolower((string) $name);
        if (preg_match('/^[a-z0-9_]{1,24}$/', $name) !== 1) {
            continue;
        }
        $ms = max(0, (int) ($job['ms'] ?? 0));
        $flag = '';
        $skipped = trim((string) ($job['skipped'] ?? ''));
        $err = trim((string) ($job['error'] ?? ''));
        if ($skipped !== '' && preg_match('/^[a-z0-9_åäö-]{1,32}$/u', $skipped) === 1) {
            $flag = $skipped;
        } elseif ($err !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $err) === 1) {
            $flag = 'e-' . $err;
        }
        $parts[] = $name . ':' . $ms . ($flag !== '' ? ':' . $flag : '');
        $detail = flow_tick_job_error_detail((string) ($job['error_detail'] ?? ''));
        if ($detail !== '') {
            $details[] = $name . "\t" . $detail;
        }
    }

    return [$parts, $details];
}

/**
 * En rad per avslutad tick i serverns felrad (error_log): total tid och jobb:ms[:flagga]. Utan kunddata (KOM-75, #741).
 * Fatal och timeout får dessutom en egen felloggrad i flow_tick_shutdown.
 *
 * @param list<string> $parts
 */
function flow_tick_summary_log(array $parts): void
{
    if ($parts === []) {
        return;
    }
    $id = max(1, (int) flow_tenant_param());
    $GLOBALS['_FLOW_TICK_SUMMARY'][$id] = implode(',', $parts);
    if (empty($GLOBALS['_FLOW_TICK_SUMMARY_DEFER'])) {
        flow_tick_summary_flush();
    }
}

/**
 * Skriver en enda rad per request: kund 1 först utan prefix, övriga kunder som `k<id>[...]`. Anropas sist i
 * flow_tick_run (efter tenant-loopen) och i shutdown. Tom buffert gör inget, så dubbla anrop ger en rad.
 */
function flow_tick_summary_flush(): void
{
    $rows = $GLOBALS['_FLOW_TICK_SUMMARY'] ?? [];
    unset($GLOBALS['_FLOW_TICK_SUMMARY']);
    if (!is_array($rows) || $rows === []) {
        return;
    }
    ksort($rows);
    $segments = [];
    foreach ($rows as $id => $line) {
        $segments[] = (int) $id === 1 ? (string) $line : 'k' . (int) $id . '[' . $line . ']';
    }
    $line = implode(' ', $segments);
    if (strlen($line) > 600) {
        $line = substr($line, 0, 600);
    }
    $ms = (int) round((microtime(true) - flow_tick_wall_started()) * 1000);
    error_log('tick jobb ' . max(0, $ms) . 'ms ' . $line);
}

/**
 * Kort rad per tick: jobb, millisekunder och hopporsak. Samma tabell som svepet.
 * Nyckeln tlog + tid. Feltexten ligger på tdet med samma suffix. Högst åtta rader. Inga adresser.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_jobs_log(array $jobs): void
{
    try {
        flow_tick_summary_log(flow_tick_jobs_parts($jobs)[0]);
    } catch (Throwable) {
    }
    if (!function_exists('flow_mail_queue_pdo') || !function_exists('flow_mail_queue_state_set')) {
        return;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    [$parts, $details] = flow_tick_jobs_parts($jobs);
    $line = implode(',', $parts);
    if (strlen($line) > 240) {
        $line = substr($line, 0, 240);
    }
    $sec = time();
    $msPart = (int) floor((microtime(true) - $sec) * 1000);
    if ($msPart < 0) {
        $msPart = 0;
    }
    static $seq = 0;
    $seq = ($seq + 1) % 100;
    $key = sprintf('tlog%010d%03d%02d', $sec, $msPart, $seq);
    try {
        flow_mail_queue_state_set($pdo, $key, $line);
        $detKey = 'tdet' . substr($key, 4);
        if ($details !== []) {
            flow_mail_queue_state_set($pdo, $detKey, implode("\n", $details));
        }
        $index = [];
        if (function_exists('flow_mail_queue_state_get')) {
            foreach (explode(',', flow_mail_queue_state_get($pdo, 'tlog_index')) as $oldKey) {
                $oldKey = trim($oldKey);
                if (preg_match('/^tlog\d{15}$/', $oldKey) === 1) {
                    $index[] = $oldKey;
                }
            }
        }
        array_unshift($index, $key);
        $index = array_values(array_unique($index));
        $drop = array_slice($index, 8);
        $index = array_slice($index, 0, 8);
        flow_mail_queue_state_set($pdo, 'tlog_index', implode(',', $index));
        if ($drop !== [] && function_exists('flow_mail_queue_state_delete')) {
            foreach ($drop as $oldKey) {
                flow_mail_queue_state_delete($pdo, $oldKey);
                flow_mail_queue_state_delete($pdo, 'tdet' . substr($oldKey, 4));
            }
        }
    } catch (Throwable) {
    }
}

/**
 * @return list<array{at: string, jobs: list<array{name: string, ms: int, skipped?: string, error?: string, error_detail?: string}>}>
 */
function flow_tick_jobs_recent(int $limit = 8): array
{
    if (!function_exists('flow_mail_queue_pdo')) {
        return [];
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $limit = max(1, min(8, $limit));
    try {
        if (function_exists('flow_mail_queue_state_get')) {
            $rows = [];
            foreach (explode(',', flow_mail_queue_state_get($pdo, 'tlog_index')) as $keyName) {
                $keyName = trim($keyName);
                if (preg_match('/^tlog\d{15}$/', $keyName) !== 1) {
                    continue;
                }
                $rows[] = ['k' => $keyName, 'v' => flow_mail_queue_state_get($pdo, $keyName)];
            }
        } else {
            return [];
        }
        if (!is_array($rows)) {
            return [];
        }
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (count($out) >= $limit || !is_array($row)) {
            break;
        }
        $key = (string) ($row['k'] ?? '');
        if (preg_match('/^tlog(\d{10})\d{5}$/', $key, $m) !== 1) {
            continue;
        }
        $jobs = [];
        $extra = [];
        if (function_exists('flow_mail_queue_state_get')) {
            $det = flow_mail_queue_state_get($pdo, 'tdet' . substr($key, 4));
            foreach (explode("\n", $det) as $line) {
                $tab = strpos($line, "\t");
                if ($tab === false) {
                    continue;
                }
                $detName = substr($line, 0, $tab);
                $detText = flow_tick_job_error_detail(substr($line, $tab + 1));
                if ($detName !== '' && $detText !== '') {
                    $extra[$detName] = $detText;
                }
            }
        }
        foreach (explode(',', (string) ($row['v'] ?? '')) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $bits = explode(':', $part);
            $name = (string) ($bits[0] ?? '');
            if (preg_match('/^[a-z0-9_]{1,24}$/', $name) !== 1) {
                continue;
            }
            $job = ['name' => $name, 'ms' => max(0, (int) ($bits[1] ?? 0))];
            $flag = (string) ($bits[2] ?? '');
            if (str_starts_with($flag, 'e-') && preg_match('/^[a-z0-9_-]{1,32}$/', substr($flag, 2)) === 1) {
                $job['error'] = substr($flag, 2);
            } elseif ($flag !== '' && preg_match('/^[a-z0-9_åäö-]{1,32}$/u', $flag) === 1) {
                $job['skipped'] = $flag;
            }
            $detail = trim((string) ($extra[$name] ?? ''));
            if ($detail !== '') {
                $job['error_detail'] = $detail;
            }
            $jobs[] = $job;
        }
        $out[] = ['at' => date('Y-m-d H:i:s', (int) $m[1]), 'jobs' => $jobs];
    }

    return $out;
}

/**
 * Kort läge för pågående tick. Samma tabell som tickloggen (mail_queue_state, nyckel tick_run).
 * v är högst 255 tecken. Inga adresser och inga hemligheter.
 *
 * @return array{started: int, pid: int, job: string, job_at: int, step: string, finished: int, err: string, open: int}
 */
function flow_tick_run_blank(): array
{
    return ['started' => 0, 'pid' => 0, 'job' => '', 'job_at' => 0, 'step' => '', 'finished' => 0, 'err' => '', 'open' => 0];
}

/** @param array<string, mixed> $state */
function flow_tick_run_pack(array $state): string
{
    $row = [
        's' => max(0, (int) ($state['started'] ?? 0)),
        'p' => max(0, (int) ($state['pid'] ?? 0)),
        'o' => empty($state['closed']) ? 1 : 0,
    ];
    $job = strtolower((string) ($state['job'] ?? ''));
    if (preg_match('/^[a-z0-9_]{1,24}$/', $job) === 1) {
        $row['j'] = $job;
        $row['a'] = max(0, (int) ($state['job_at'] ?? 0));
    }
    $step = strtolower((string) ($state['step'] ?? ''));
    if (preg_match('/^[a-z0-9_]{1,16}$/', $step) === 1) {
        $row['t'] = $step;
    }
    $finished = max(0, (int) ($state['finished'] ?? 0));
    if ($finished > 0) {
        $row['f'] = $finished;
    }
    $err = trim((string) ($state['err'] ?? ''));
    if ($err !== '') {
        $row['e'] = mb_substr($err, 0, 80);
    }
    $json = json_encode($row, JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || strlen($json) > 255) {
        if (isset($row['e'])) {
            $row['e'] = mb_substr((string) $row['e'], 0, 40);
        }
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
    }
    if (!is_string($json) || strlen($json) > 255) {
        unset($row['e']);
        $json = json_encode($row, JSON_UNESCAPED_UNICODE);
    }

    return is_string($json) ? $json : '';
}

/** @return array{started: int, pid: int, job: string, job_at: int, step: string, finished: int, err: string, open: int} */
function flow_tick_run_load(): array
{
    $blank = flow_tick_run_blank();
    if (!function_exists('flow_mail_queue_pdo') || !function_exists('flow_mail_queue_state_get')) {
        return $blank;
    }
    $pdo = flow_mail_queue_pdo();
    if (!$pdo instanceof PDO) {
        return $blank;
    }
    try {
        $raw = flow_mail_queue_state_get($pdo, 'tick_run');
    } catch (Throwable) {
        return $blank;
    }
    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return $blank;
    }
    $job = strtolower((string) ($decoded['j'] ?? ''));
    if (preg_match('/^[a-z0-9_]{1,24}$/', $job) !== 1) {
        $job = '';
    }
    $step = strtolower((string) ($decoded['t'] ?? ''));
    if (preg_match('/^[a-z0-9_]{1,16}$/', $step) !== 1) {
        $step = '';
    }
    $err = trim((string) ($decoded['e'] ?? ''));
    if (function_exists('flow_log_mask_text')) {
        $err = flow_log_mask_text($err);
    }

    return [
        'started' => max(0, (int) ($decoded['s'] ?? 0)),
        'pid' => max(0, (int) ($decoded['p'] ?? 0)),
        'job' => $job,
        'job_at' => max(0, (int) ($decoded['a'] ?? 0)),
        'step' => $step,
        'finished' => max(0, (int) ($decoded['f'] ?? 0)),
        'err' => mb_substr($err, 0, 80),
        'open' => (int) ($decoded['o'] ?? 0) === 1 ? 1 : 0,
    ];
}

function flow_tick_run_persist(bool $release): void
{
    $state = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (!is_array($state)) {
        return;
    }
    try {
        if (!function_exists('flow_mail_queue_pdo') || !function_exists('flow_mail_queue_state_set')) {
            return;
        }
        $pdo = flow_mail_queue_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        $json = flow_tick_run_pack($state);
        if ($json === '') {
            return;
        }
        flow_mail_queue_state_set($pdo, 'tick_run', $json);
    } catch (Throwable) {
    } finally {
        if ($release && function_exists('flow_pdo_release_if_idle')) {
            flow_pdo_release_if_idle();
        }
    }
}

function flow_tick_shutdown_register(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    register_shutdown_function('flow_tick_shutdown');
}

/** Tid och pid när ticken tagit hyran och börjar arbeta. */
function flow_tick_run_begin(): void
{
    unset($GLOBALS['_FLOW_TICK_SHUTDOWN_RAN']);
    $prev = flow_tick_run_load();
    $GLOBALS['_FLOW_TICK_RUN'] = [
        'started' => time(),
        'pid' => (int) (getmypid() ?: 0),
        'job' => '',
        'job_at' => 0,
        'step' => '',
        'finished' => (int) $prev['finished'],
        'err' => (string) $prev['err'],
        'closed' => false,
    ];
    flow_tick_run_persist(false);
    flow_tick_shutdown_register();
}

/** Pågående jobb, så ett avbrott mitt i syns även om shutdown inte hinner. */
function flow_tick_job_begin(string $name, bool $release = false): void
{
    $state = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (!is_array($state) || !empty($state['closed'])) {
        return;
    }
    $name = strtolower($name);
    if (preg_match('/^[a-z0-9_]{1,24}$/', $name) !== 1) {
        return;
    }
    $GLOBALS['_FLOW_TICK_RUN']['job'] = $name;
    $GLOBALS['_FLOW_TICK_RUN']['job_at'] = time();
    $GLOBALS['_FLOW_TICK_RUN']['step'] = '';
    flow_tick_run_persist($release);
}

/** Steg i pågående jobb. Tom sträng betyder att inget steg pågår. */
function flow_tick_run_step(string $step, bool $persist = true): void
{
    $state = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (!is_array($state) || !empty($state['closed'])) {
        return;
    }
    $step = strtolower($step);
    if ($step !== '' && preg_match('/^[a-z0-9_]{1,16}$/', $step) !== 1) {
        return;
    }
    $GLOBALS['_FLOW_TICK_RUN']['step'] = $step;
    if ($persist) {
        flow_tick_run_persist(false);
    }
}

function flow_tick_run_complete(): void
{
    $state = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (!is_array($state) || !empty($state['closed'])) {
        return;
    }
    $GLOBALS['_FLOW_TICK_RUN']['finished'] = time();
    $GLOBALS['_FLOW_TICK_RUN']['job'] = '';
    $GLOBALS['_FLOW_TICK_RUN']['job_at'] = 0;
    $GLOBALS['_FLOW_TICK_RUN']['step'] = '';
    $GLOBALS['_FLOW_TICK_RUN']['closed'] = true;
    flow_tick_run_persist(false);
    unset($GLOBALS['_FLOW_TICK_JOBS']);
}

/** Feltext till status. Bara meddelandet, utan sökväg, adress eller nyckel. */
function flow_tick_shutdown_error_text(?array $last): string
{
    if (!is_array($last)) {
        return 'avbrott';
    }
    $msg = trim((string) ($last['message'] ?? ''));
    if ($msg === '') {
        return 'avbrott';
    }
    if (function_exists('flow_log_mask_text')) {
        $msg = flow_log_mask_text($msg);
    }
    $msg = preg_replace('/Bearer\s+\S+/i', '', $msg) ?? '';
    $msg = preg_replace('/[^\s@]+@[^\s@]+/', '', $msg) ?? '';
    $msg = preg_replace('/(token|password|secret|api[_-]?key)\s*[:=]\s*\S+/i', '$1', $msg) ?? '';
    $msg = trim((string) (preg_replace('/\s+/', ' ', $msg) ?? ''));
    if ($msg === '') {
        return 'avbrott';
    }

    return mb_substr($msg, 0, 80);
}

/**
 * Fatal eller tidsgräns i ticken till felloggen, med jobbnamn och ungefärlig tid (felloggen som skapade #741 saknade båda).
 * Namn, steg och flagga är validerade ord. Texten är redan maskad (flow_tick_shutdown_error_text) och går dessutom genom
 * flow_log_app_error (flow_log_mask_strict): inga adresser, nycklar eller sökvägar. Fast fingeravtryck per jobb och flagga,
 * så att tiden i texten inte delar upp gruppen.
 */
function flow_tick_fatal_log(string $job, string $step, string $flag, int $ms, string $text): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $job = preg_match('/^[a-z0-9_]{1,24}$/', $job) === 1 ? $job : 'okant';
    $step = preg_match('/^[a-z0-9_]{1,16}$/', $step) === 1 ? '/' . $step : '';
    $flag = in_array($flag, ['timeout', 'avbrott'], true) ? $flag : 'avbrott';
    $total = (int) round((microtime(true) - flow_tick_wall_started()) * 1000);
    $msg = 'tick ' . $flag . ': jobb ' . $job . $step . ' ' . max(0, $ms) . ' ms (tick ' . max(0, $total) . ' ms) ' . $text;
    $gn = (string) ($GLOBALS['_FLOW_TICK_GRAPH_NOTE'] ?? '');
    if ($gn !== '' && preg_match('/^[a-z0-9=,]{1,40}$/', $gn) === 1) {
        $msg .= ' graph=' . $gn;
    }
    flow_log_app_error('tick', $msg, [
        'dedupe_seconds' => 300,
        'path' => '/tick',
        'skip_request' => true,
        'fingerprint' => hash('sha256', 'tick|' . $flag . '|' . $job),
    ]);
}

/**
 * Fatal, tidsgräns eller avbruten process som ändå kör shutdown.
 * Skriver tickraden för jobbet som pågick och släpper hyran om den är vår.
 */
function flow_tick_shutdown(): void
{
    $state = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (!is_array($state) || !empty($state['closed']) || !empty($GLOBALS['_FLOW_TICK_SHUTDOWN_RAN'])) {
        return;
    }
    $GLOBALS['_FLOW_TICK_SHUTDOWN_RAN'] = true;
    $text = flow_tick_shutdown_error_text(error_get_last());
    $job = (string) ($state['job'] ?? '');
    $jobs = $GLOBALS['_FLOW_TICK_JOBS'] ?? [];
    if (!is_array($jobs)) {
        $jobs = [];
    }
    $flag = 'avbrott';
    $low = strtolower($text);
    if (str_contains($low, 'maximum execution time') || str_contains($low, 'timed out') || str_contains($low, 'timeout')) {
        $flag = 'timeout';
    }
    $step = strtolower((string) ($state['step'] ?? ''));
    if (preg_match('/^[a-z0-9_]{1,16}$/', $step) !== 1) {
        $step = '';
    }
    if ($job !== '' && !is_array($jobs[$job] ?? null)) {
        $at = (int) ($state['job_at'] ?? 0);
        $jobs[$job] = [
            'ok' => false,
            'ms' => $at > 0 ? max(0, time() - $at) * 1000 : 0,
            'count' => 0,
            'error' => $flag,
        ];
        if ($step !== '') {
            $jobs[$job]['error_detail'] = $step;
        }
    }
    try {
        flow_tick_jobs_log($jobs);
        unset($GLOBALS['_FLOW_TICK_SUMMARY_DEFER']);
        flow_tick_summary_flush();
    } catch (Throwable) {
    }
    // Samma fatal är redan skriven som röd php_fatal av flow_log_php_fatal (src/deploy_guard.php, registrerad före ticken):
    // ingen gul tickrad till. Timeout/avbrott utan php_fatal-rad loggas som förr.
    $last = error_get_last();
    $fatalSig = is_array($last) ? (int) ($last['type'] ?? 0) . '|' . (string) ($last['message'] ?? '') . '|' . (string) ($last['file'] ?? '') . '|' . (int) ($last['line'] ?? 0) : '';
    $alreadyLogged = $fatalSig !== '' && ($GLOBALS['_FLOW_PHP_FATAL_LOGGED'] ?? null) === $fatalSig;
    try {
        $at = (int) ($state['job_at'] ?? 0);
        if (!$alreadyLogged) {
            flow_tick_fatal_log($job, $step, $flag, $at > 0 ? max(0, time() - $at) * 1000 : 0, $text);
        }
    } catch (Throwable) {
    }
    $prefix = $job;
    if ($step !== '') {
        $prefix = $prefix !== '' ? $prefix . '/' . $step : $step;
    }
    $err = $prefix !== '' ? $prefix . ': ' . $text : $text;
    $GLOBALS['_FLOW_TICK_RUN']['err'] = mb_substr($err, 0, 80);
    $GLOBALS['_FLOW_TICK_RUN']['finished'] = time();
    $GLOBALS['_FLOW_TICK_RUN']['closed'] = true;
    flow_tick_run_persist(false);
    try {
        $pdo = flow_tick_pdo();
        if ($pdo instanceof PDO) {
            flow_tick_lock_release($pdo);
        }
    } catch (Throwable) {
    }
}

function flow_tick_run_stamp(int $ts): string
{
    if ($ts <= 0) {
        return '';
    }
    if (function_exists('flow_mail_queue_stamp')) {
        return flow_mail_queue_stamp($ts);
    }

    return date('Y-m-d H:i:s', $ts);
}

/**
 * @return array{last_tick_started: string, last_tick_pid: int, last_tick_finished: string, running_job: string, running_step: string, last_shutdown_error: string}
 */
function flow_tick_run_status(): array
{
    $state = flow_tick_run_load();
    $running = '';
    $step = '';
    if (!empty($state['open']) && $state['job'] !== '') {
        $running = $state['job'];
        $step = (string) ($state['step'] ?? '');
    }

    return [
        'last_tick_started' => flow_tick_run_stamp($state['started']),
        'last_tick_pid' => $state['pid'],
        'last_tick_finished' => flow_tick_run_stamp($state['finished']),
        'running_job' => $running,
        'running_step' => $step,
        'last_shutdown_error' => $state['err'],
    ];
}

/**
 * inbox.close_quoted_sweep_status. Bara läsning. Samma token som övriga inbox-hookar.
 * Visar senaste svep, trådar urvalet tar nu, omkörningskön och de senaste tickarnas jobb med millisekunder.
 * Också när senaste ticken startade och slutade, pågående jobb, pågående steg och senaste avbrottsfelet.
 * Avstängd wix_spam visas som avstängt, inte som fel.
 * Ingen adress och ingen hemlighet. Ingenting skrivs och ingenting skickas.
 * calendar är samma läsning: önskad vecka, ålder och om den är förfallen. Inga namn.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_close_quoted_sweep_status(array $in = []): array
{
    unset($in);
    $empty = [
        'ok' => false,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'dry' => 1,
    ];
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return $empty + ['error' => 'Fel token.', 'status' => 401];
    }
    $sweepAt = '';
    $last = null;
    $threads = [];
    if (function_exists('flow_mail_queue_pdo') && function_exists('flow_mail_queue_state_get')) {
        $pdo = flow_mail_queue_pdo();
        if ($pdo instanceof PDO) {
            try {
                $sweepAt = flow_mail_queue_state_get($pdo, 'close_quoted_sweep_at');
                $rawLast = flow_mail_queue_state_get($pdo, 'close_quoted_last');
                $decoded = $rawLast !== '' ? json_decode($rawLast, true) : null;
                if (is_array($decoded)) {
                    $last = [
                        'at' => (string) ($decoded['at'] ?? ''),
                        'count' => (int) ($decoded['count'] ?? 0),
                        'skipped' => (string) ($decoded['skipped'] ?? ''),
                        'error' => (string) ($decoded['error'] ?? ''),
                    ];
                }
                $now = function_exists('flow_mail_queue_now') ? flow_mail_queue_now() : time();
                $threads = flow_tick_close_quoted_candidate_ids($pdo, 20, $now);
            } catch (Throwable) {
                $threads = [];
            }
        }
    }
    $retry = [];
    if (function_exists('flow_inkorg_close_retry_read')) {
        foreach (flow_inkorg_close_retry_read() as $tid => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) $tid);
            if ($id === '' || str_contains($id, '@')) {
                continue;
            }
            $why = trim((string) ($row['why'] ?? ''));
            if (str_contains($why, '@')) {
                $why = 'fel';
            }
            $retry[] = [
                'thread_id' => $id,
                'at' => (string) ($row['at'] ?? ''),
                'why' => mb_substr($why, 0, 240),
            ];
            if (count($retry) >= 100) {
                break;
            }
        }
    }

    $out = [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'dry' => 1,
        'close_quoted_sweep_at' => $sweepAt,
        'close_quoted_last' => $last,
        'threads' => $threads,
        'retry' => $retry,
        'ticks' => flow_tick_wix_spam_status(flow_tick_jobs_recent(8)),
        'calendar' => function_exists('flow_log_graph_week_observe')
            ? flow_log_graph_week_observe()
            : ['sql' => 'av', 'want' => [], 'due' => 0],
    ] + flow_tick_run_status();
    if (!function_exists('flow_wix_spam_enabled') || !flow_wix_spam_enabled()) {
        $out['wix_spam'] = 'avstängt';
    }

    return $out;
}

/**
 * Avstängd wix_spam ska inte se ut som ett fel. Gamla 403-rader blir avstängt.
 *
 * @param list<array<string, mixed>> $ticks
 * @return list<array<string, mixed>>
 */
function flow_tick_wix_spam_status(array $ticks): array
{
    $off = !function_exists('flow_wix_spam_enabled') || !flow_wix_spam_enabled();
    if (!$off) {
        return $ticks;
    }
    foreach ($ticks as $i => $tick) {
        if (!is_array($tick) || !is_array($tick['jobs'] ?? null)) {
            continue;
        }
        foreach ($tick['jobs'] as $j => $job) {
            if (!is_array($job) || (string) ($job['name'] ?? '') !== 'wix_spam') {
                continue;
            }
            unset($job['error'], $job['error_detail']);
            $job['skipped'] = 'avstängt';
            $ticks[$i]['jobs'][$j] = $job;
        }
    }

    return $ticks;
}

/**
 * Tid för ett jobb som annars inte syns i tickloggen.
 * ok är alltid sant: tidtagningen får inte fälla hela ticken.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_time_job(array &$jobs, string $name, callable $fn): void
{
    flow_tick_job_begin($name, true);
    $start = microtime(true);
    $count = 0;
    $skipped = '';
    $error = '';
    $detail = '';
    try {
        $raw = $fn();
        if (is_int($raw)) {
            $count = $raw;
        } elseif (is_array($raw)) {
            if (isset($raw['count'])) {
                $count = (int) $raw['count'];
            } elseif (isset($raw['sent'])) {
                $count = (int) $raw['sent'];
            } elseif (isset($raw['ran'])) {
                $count = (int) $raw['ran'];
            }
            $skipped = trim((string) ($raw['skipped'] ?? ''));
            $error = trim((string) ($raw['error'] ?? ''));
            $detail = flow_tick_job_error_detail((string) ($raw['error_detail'] ?? ''));
        }
    } catch (Throwable) {
        $error = 'fel';
    }
    $job = [
        'ok' => true,
        'ms' => (int) round((microtime(true) - $start) * 1000),
        'count' => max(0, $count),
    ];
    if ($skipped !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $skipped) === 1) {
        $job['skipped'] = $skipped;
    } elseif ($error !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $error) === 1) {
        $job['error'] = $error;
    }
    if ($detail !== '') {
        $job['error_detail'] = $detail;
    }
    $jobs[$name] = $job;
}

/**
 * Fångstsvep med egen budget på 5 s. Tiden räknas inte mot tickens 25 s:
 * anroparen lägger returen på tickbudgeten. Hyran förnyas på anslutningen
 * ticken redan har. 10-minutersgrinden ligger kvar i svepet.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_close_quoted_slot(array &$jobs, ?float $tickDeadline = null): float
{
    flow_tick_job_begin('close_quoted');
    $sweepStart = microtime(true);
    $minLeft = flow_tick_job_min_seconds()['close_quoted'] ?? 1.0;
    if ($tickDeadline !== null && ($tickDeadline - $sweepStart) < $minLeft) {
        $jobs['close_quoted'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
        flow_tick_close_quoted_remember(0, 'tidsgrans', '');

        return 0.0;
    }
    $pdo = flow_tick_pdo();
    $leased = $pdo instanceof PDO && flow_tick_lock_renew($pdo);
    $pdo = null;
    if (!$leased) {
        $jobs['close_quoted'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'hyra'];
        flow_tick_close_quoted_remember(0, 'hyra', '');

        return microtime(true) - $sweepStart;
    }
    $sweepDeadline = $sweepStart + FLOW_TICK_CLOSE_QUOTED_BUDGET_SEC;
    if ($tickDeadline !== null) {
        $sweepDeadline = min($sweepDeadline, $tickDeadline);
    }
    try {
        $swept = flow_tick_close_quoted_sweep($sweepDeadline);
        $jobs['close_quoted'] = [
            'ok' => true,
            'ms' => (int) round((microtime(true) - $sweepStart) * 1000),
            'count' => (int) ($swept['count'] ?? 0),
        ];
        $sweepSkip = trim((string) ($swept['skipped'] ?? ''));
        if ($sweepSkip !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $sweepSkip) === 1) {
            $jobs['close_quoted']['skipped'] = $sweepSkip;
        }
    } catch (Throwable) {
        $jobs['close_quoted'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'fel'];
        flow_tick_close_quoted_remember(0, 'fel', '');
    }

    return microtime(true) - $sweepStart;
}

/**
 * @return array{ok: bool, ms: int, busy?: bool, error?: string, jobs: array<string, array<string, mixed>>}
 */
function flow_tick_run(): array
{
    // Säkerhetsgrind: ticken hör hemma i tick.php. En sidförfrågan (index.php) kör inga jobb.
    if (!empty($GLOBALS['_FLOW_PAGE_REQUEST'])) {
        return ['ok' => true, 'ms' => 0, 'skipped' => 'tick_inline', 'jobs' => []];
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active() && !flow_isolation_schedules_enabled()) {
        return ['ok' => false, 'isolation' => true, 'schedules' => false, 'ms' => 0, 'jobs' => []];
    }
    $prevTick = array_key_exists('_FLOW_TICK', $GLOBALS) ? $GLOBALS['_FLOW_TICK'] : null;
    $prevAllow = array_key_exists('_FLOW_EXTERNAL_ALLOW', $GLOBALS) ? $GLOBALS['_FLOW_EXTERNAL_ALLOW'] : null;
    $GLOBALS['_FLOW_TICK'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    $GLOBALS['_FLOW_TICK_SUMMARY_DEFER'] = true; // en sammanfattningsrad per request, skrivs i finally
    try {
        $tenants = flow_cron_tenant_ids();

        return $tenants === null ? flow_tick_run_work() : flow_tick_run_tenants($tenants);
    } finally {
        unset($GLOBALS['_FLOW_TICK_SUMMARY_DEFER']);
        try {
            flow_tick_summary_flush();
        } catch (Throwable) {
        }
        if ($prevTick === null) {
            unset($GLOBALS['_FLOW_TICK']);
        } else {
            $GLOBALS['_FLOW_TICK'] = $prevTick;
        }
        if ($prevAllow === null) {
            unset($GLOBALS['_FLOW_EXTERNAL_ALLOW']);
        } else {
            $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = $prevAllow;
        }
    }
}

/**
 * Kund 1 hoppades över på tidsgräns: ticken försökte men hann inte. Skriver bara tried, aldrig flow_tick_seen
 * (inget jobb kördes). Annat skäl till hopp, eller en normal tick, skriver inget.
 *
 * @param array<int, array<string, mixed>> $results
 */
function flow_tick_note_tried(array $results): void
{
    if (($results[1]['skipped'] ?? '') !== 'tidsgrans') {
        return;
    }
    try {
        $triedPdo = flow_tick_pdo();
        if ($triedPdo instanceof PDO && !flow_tick_tried_write($triedPdo, flow_tick_lease_now())) {
            throw new RuntimeException('tried-skrivning misslyckades');
        }
    } catch (Throwable $e) {
        // B-027: bara klassen, med dedupe. Ett fel här får aldrig ändra tickens resultat.
        try {
            flow_log_app_error('tick', 'tick tried-skrivning ' . $e::class, ['level' => 'info', 'dedupe_seconds' => 3600, 'skip_request' => true]);
        } catch (Throwable) {
            error_log('tick tried ' . $e::class);
        }
    }
}

/**
 * Fas 6: ticken för varje aktiv kund, inom samma totala budget (FLOW_TICK_BUDGET_SEC från förfrågans start).
 * Flow (tenant 1) först med samma deadline som ensam; övriga kunder delar det som återstår och kör bara jobben vars
 * tabeller är per kund (flow_tick_tenant_jobs). Svaret är flows som förut, plus `tenants` med ok, ms och skäl per kund.
 * En annan kund som kastar stoppar inte de andra; flows fel kastas vidare (flow_cron_tenants_run).
 *
 * @param list<int> $ids
 * @return array<string, mixed>
 */
function flow_tick_run_tenants(array $ids): array
{
    $started = flow_tick_request_started();
    $GLOBALS['_FLOW_TICK_REAL_STARTED'] = $started; // alla kunder delar samma 12 s och samma vägg från requestens start
    $results = flow_cron_tenants_run('tick', $ids, $started + FLOW_TICK_BUDGET_SEC, static function (int $id, float $deadline): array {
        unset($id);
        $had = array_key_exists('_FLOW_TICK_REQUEST_STARTED', $GLOBALS);
        $prev = $had ? $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] : null;
        // Kundens andel: flow_tick_run_work räknar sin deadline som start + FLOW_TICK_BUDGET_SEC.
        $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] = $deadline - FLOW_TICK_BUDGET_SEC;
        try {
            return flow_tick_run_work();
        } finally {
            if ($had) {
                $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] = $prev;
            } else {
                unset($GLOBALS['_FLOW_TICK_REQUEST_STARTED']);
            }
        }
    });
    flow_tick_note_tried($results);
    $out = $results[1] ?? ['ok' => true, 'jobs' => []];
    unset($out['_cron_ms']);
    $out['ms'] = (int) round((microtime(true) - $started) * 1000);
    $out['tenants'] = flow_cron_tenants_summary($results);
    unset($GLOBALS['_FLOW_TICK_REAL_STARTED']);

    return $out;
}

/**
 * Tom kampanjkö gör bara en tabellkoll. Saknas tabellen blir det inget jobb.
 *
 * @return array{ok:bool,ms:int,count:int,skipped?:string,error?:string}|null
 */
function flow_tick_utskick_job(float $deadline): ?array
{
    try {
        $pdo = flow_tick_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $queueFile = __DIR__ . '/utskick_queue.php';
        if (!is_file($queueFile)) {
            return null;
        }
        require_once $queueFile;
        if (!function_exists('flow_utskick_recipients_table_ready') || !flow_utskick_recipients_table_ready($pdo)) {
            return null;
        }
        if ($deadline - microtime(true) < (flow_tick_job_min_seconds()['utskick'] ?? 1.5)) {
            return ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
        }
        $start = microtime(true);
        $result = flow_utskick_tick($deadline);

        return [
            'ok' => true,
            'ms' => (int) round((microtime(true) - $start) * 1000),
            'count' => (int) ($result['count'] ?? 0),
        ];
    } catch (Throwable) {
        return ['ok' => true, 'ms' => 0, 'count' => 0, 'error' => 'fel'];
    }
}

/**
 * @return array{ok: bool, ms: int, busy?: bool, error?: string, jobs: array<string, array<string, mixed>>}
 */
function flow_tick_run_work(): array
{
    $started = flow_tick_request_started();
    if (function_exists('flow_cutover_sends_paused') && flow_cutover_sends_paused()) {
        return [
            'ok' => true,
            'paused' => 1,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'jobs' => [],
        ];
    }
    if (function_exists('flow_data_maintenance') && flow_data_maintenance() && empty($GLOBALS['_FLOW_DATA_MIGRATE'])) {
        return [
            'ok' => true,
            'paused' => 1,
            'maintenance' => 1,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'jobs' => [],
        ];
    }
    if (function_exists('flow_job_overlap_acquire') && !flow_job_overlap_acquire()) {
        return [
            'ok' => true,
            'busy' => true,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'jobs' => [],
        ];
    }
    $GLOBALS['_FLOW_IX_WARM_DEFER'] = (int) ($GLOBALS['_FLOW_IX_WARM_DEFER'] ?? 0) + 1;
    $result = [
        'ok' => false,
        'ms' => (int) round((microtime(true) - $started) * 1000),
        'error' => 'tick',
        'jobs' => [],
    ];
    try {
        $result = flow_tick_run_work_locked($started);
    } finally {
        unset($GLOBALS['_FLOW_TICK_PHP_DEADLINE']);
        if (function_exists('flow_job_overlap_release')) {
            flow_job_overlap_release();
        }
        $left = (int) ($GLOBALS['_FLOW_IX_WARM_DEFER'] ?? 1) - 1;
        $skipped = !empty($result['busy']) || ($result['error'] ?? '') === 'las';
        if ($left <= 0) {
            unset($GLOBALS['_FLOW_IX_WARM_DEFER']);
        } else {
            $GLOBALS['_FLOW_IX_WARM_DEFER'] = $left;
        }
        if ($left <= 0 && !$skipped) {
            $warm = ['ok' => false, 'ms' => 0, 'skipped' => 'fel', 'error' => 'fel'];
            if (function_exists('flow_inkorg_count_warm_pending')) {
                try {
                    flow_inkorg_count_warm_pending();
                    $noted = $GLOBALS['_FLOW_IX_WARM_LAST'] ?? null;
                    if (is_array($noted)) {
                        $warm = $noted;
                    }
                } catch (Throwable $e) {
                    $line = function_exists('flow_job_error_line') ? flow_job_error_line($e) : $e->getMessage();
                    if (function_exists('flow_log_app_error')) {
                        flow_log_app_error('inkorg', 'inkorg warm fel ' . $line, ['level' => 'error', 'dedupe_seconds' => 300, 'path' => '/tick']);
                    }
                    $warm = ['ok' => false, 'ms' => 0, 'skipped' => 'fel', 'error' => 'fel', 'why' => 'fel'];
                }
            }
            if (is_array($result['jobs'] ?? null)) {
                $result['jobs']['inkorg_warm'] = $warm;
            }
        }
    }

    return $result;
}

/**
 * Nya felgrupper i felloggen till GitHub (config fellogg_github_mode: off, shadow eller live), först i varje kunds tickvarv,
 * före de tunga jobben. Egen kort deadline (högst 6 s, aldrig längre än tickens). Varvstaket (10 min och kund) tas före all
 * DB-åtkomst, så steget kostar nästan inget de varv det inte ska köra. Aldrig fatalt.
 */
function flow_tick_fellogg_github_step(float $deadline): void
{
    try {
        require_once __DIR__ . '/fellogg_github.php';
        flow_fellogg_github_tick(min($deadline, microtime(true) + FLOW_TICK_FELLOGG_GITHUB_SEC));
    } catch (Throwable) {
    }
}

/**
 * @return array{ok: bool, ms: int, busy?: bool, error?: string, jobs: array<string, array<string, mixed>>}
 */
function flow_tick_run_work_locked(float $started): array
{
    $deadline = $started + FLOW_TICK_BUDGET_SEC;
    // Gemensam hård tidsgräns från requestens start. Klassningen och övriga jobb ryms inom samma 12 s.
    $GLOBALS['_FLOW_TICK_PHP_DEADLINE'] = $deadline;
    flow_tick_heavy_reset(); // högst ett tungt jobb per kunds varv, inte per process (en kund blockerar inte nästa)
    $pdo = flow_tick_pdo();
    if (!$pdo instanceof PDO) {
        return [
            'ok' => false,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => 'las',
            'jobs' => [],
        ];
    }
    if (!flow_tick_lock_acquire($pdo)) {
        return [
            'ok' => true,
            'busy' => true,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'jobs' => [],
        ];
    }
    $jobs = [];
    $GLOBALS['_FLOW_TICK_JOBS'] = &$jobs;
    try {
        flow_tick_run_begin();
        if (!flow_tick_lock_renew($pdo)) {
            return [
                'ok' => true,
                'busy' => true,
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'jobs' => [],
            ];
        }
        if (flow_tenant_param() === 2) {
            flow_tick_kundkrok_onboard($jobs, $deadline); // före GitHub-steget, som annars kan ta hela kundens andel
            flow_tick_flowstack_admin_invite($jobs, $deadline);
        }
        $pdo = null; // ingen anslutning öppen under GitHub-anropen; finally hämtar en ny
        flow_tick_fellogg_github_step($deadline); // först i varje kunds varv: sist i ticken svalt steget (tiden var slut)
        // Offerten först, sedan stängsvep och klassning inom samma 12 s-tak från REQUEST_TIME_FLOAT.
        // Ingen förbrukad tid läggs tillbaka på $deadline: tunga jobb som inte hinner skjuts till nästa tick.
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            @set_time_limit(flow_tick_request_php_seconds());
        }
        if (flow_tenant_param() !== 1) {
            // Fas 6: kund ≠ 1 (loopen eller --tenant=N) kör bara spärr, offertkö och mail_queue. Ingen stämpel, inget
            // ticklarm: de gäller installationen och följer flow. finally loggar jobben och släpper hyran.
            flow_tick_tenant_jobs($jobs, $deadline);

            return flow_tick_result($jobs, $started);
        }
        $pdo = null;
        if (function_exists('flow_pdo_release_if_idle')) {
            flow_pdo_release_if_idle();
        }
        $heavyDeadline = flow_tick_heavy_deadline($deadline);
        flow_tick_quote_drain_job($jobs, $heavyDeadline);
        flow_tick_close_quoted_slot($jobs, $heavyDeadline);
        // Nödbromsen och Graph-intaget före klassningen: heavy_deadline har lämnat minst 6 s kvar,
        // så nya mejl hämtas även när xAI tar timeout. Klassningen får det som återstår.
        $early = [
            'guard' => flow_tick_job('guard', static function (float $deadline): array {
                return flow_tick_guard_live($deadline);
            }),
            'inkorg' => flow_tick_job('inkorg', static function (float $deadline): array {
                return flow_tick_inkorg_live($deadline);
            }),
        ];
        foreach ($early as $name => $fn) {
            $jobs[$name] = flow_tick_lock_renew_outside()
                ? flow_tick_one($name, $deadline, $fn)
                : ['ok' => false, 'ms' => 0, 'count' => 0, 'error' => 'upptagen'];
        }
        flow_tick_classify_slot($jobs, $deadline);
        $pdo = flow_tick_pdo();
        if ($pdo instanceof PDO && function_exists('flow_tick_seen_read') && function_exists('flow_log_app_error')) {
            try {
                $seen = flow_tick_seen_read($pdo);
                $now = flow_tick_lease_now();
                if ($seen !== null && ($now - $seen) > (defined('FLOW_TICK_STALE_SEC') ? FLOW_TICK_STALE_SEC : 1200)) {
                    flow_tick_alarm_log($pdo, $seen, $now);
                }
            } catch (Throwable) {
            }
        }
        // CLI-tick (tester) rör inte datakatalogen. Webbens tick.php städar läckorna. Plattformsjobb: bara som tenant 1.
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && flow_tenant_param() === 1) {
            try {
                if (function_exists('flow_shield_relocate_leaks_from_tick')) {
                    flow_shield_relocate_leaks_from_tick();
                }
            } catch (Throwable) {
            }
        }
        $night = null;
        $minSec = flow_tick_job_min_seconds();
        if ($pdo instanceof PDO) {
            if (($deadline - microtime(true)) < ($minSec['maintenance'] ?? 2.0)) {
                $jobs['maintenance'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
            } else {
                // Portioner med markör: stannar mellan stegen före tickens deadline, resten tas nästa tick.
                flow_tick_time_job($jobs, 'maintenance', static function () use ($pdo, $deadline): array {
                    return flow_tick_maintenance($pdo, $deadline);
                });
            }
            // Nattbackupen kan set_time_limit(180) och ryms inte i 12 s-ticken.
            // Kör den via hook.php action=migrate.backup (eget varv).
        }
        if ($night !== null) {
            $jobs['backup'] = $night;
        }
        // Hyresraden ligger kvar. Anslutningen och fil-låset släpps före Graph, mejl och inkorg.
        // Nattens backup är ett eget varv: mejl, inkorg och Wix väntar till nästa tick.
        if ($night === null) {
        $pdo = null;
        if (function_exists('flow_pdo_release_if_idle')) {
            flow_pdo_release_if_idle();
        }
        if (function_exists('flow_job_overlap_release')) {
            flow_job_overlap_release();
        }
        $minSec = flow_tick_job_min_seconds();
        // Outlook-veckan före planen, senast efterfrågad först.
        // Toppen är 6 s och tickens egen deadline. Tiden läggs inte på $deadline.
        if (function_exists('flow_gp_week_refresh_due')) {
            flow_tick_gp_week_job($jobs, $deadline);
        }
        // Kundens egna jobb före resend (krok cron_jobs, plats plan). Tappad hyra: de markeras upptagna och de sena jobben startar inte.
        $lockOk = flow_tick_cron_jobs_run($jobs, 'plan', $deadline, true);
        if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
            @set_time_limit(flow_tick_request_php_seconds());
        }
        if (function_exists('flow_inkorg_resend_drain_queued')) {
            flow_inkorg_resend_sweep(); // billig städning av hängande running, även när utskicket själv hoppas över
            if (($deadline - microtime(true)) < ($minSec['resend'] ?? 3.0)) {
                $jobs['resend'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
            } else {
                flow_tick_time_job($jobs, 'resend', static function () use ($deadline): int {
                    return flow_inkorg_resend_drain_queued($deadline);
                });
            }
        }
        // mail_queue: cron var 5:e minut släpper högst 5, offerter först.
        if (function_exists('flow_mail_queue_drain')) {
            flow_mail_queue_sweep(); // hängande sending städas även när drainen hoppas över
            if (($deadline - microtime(true)) < ($minSec['mail_queue'] ?? 2.0)) {
                $jobs['mail_queue'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
            } else {
                flow_tick_time_job($jobs, 'mail_queue', static function () use ($deadline): array {
                    if (!function_exists('flow_mail_queue_enabled') || !flow_mail_queue_enabled()) {
                        return ['ok' => true, 'count' => 0, 'skipped' => 'av'];
                    }

                    return flow_mail_queue_drain(FLOW_MAIL_QUEUE_BATCH, 'tick', $deadline);
                });
            }
        }
        flow_tick_studs_job($jobs, $deadline); // KOM-167: studsmejl, även kund 1
        // Ordrar-reparationer är inte ett fjärde deljobb. Shopnummer, aktivitet och
        // Ellevio-id som inte längre skrivs när ordern öppnas fylls i här, några åt gången.
        if (function_exists('flow_ordrar_repair_tick')) {
            if (($deadline - microtime(true)) < ($minSec['ordrar_repair'] ?? 3.0)) {
                $jobs['ordrar_repair'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
            } else {
                flow_tick_time_job($jobs, 'ordrar_repair', static function () use ($deadline): int {
                    return flow_ordrar_repair_tick(25, $deadline);
                });
            }
        }
        // Omsättning exkl. moms. En sida ändrade fakturor per bolag. Bara GET.
        $omsattningFile = __DIR__ . '/kontakter_omsattning.php';
        if (is_file($omsattningFile)) {
            require_once $omsattningFile;
            if (function_exists('flow_omsattning_tick')) {
                if (($deadline - microtime(true)) < ($minSec['omsattning'] ?? 3.0)) {
                    $jobs['omsattning'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
                } elseif (!flow_tick_heavy_turn('omsattning', $jobs)) {
                    $jobs['omsattning'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'rundgang'];
                } else {
                    flow_tick_time_job($jobs, 'omsattning', static function () use ($deadline): array {
                        return flow_omsattning_tick($deadline);
                    });
                    flow_tick_heavy_stamp('omsattning', $jobs);
                }
            }
        }
        // Kundens egna jobb efter omsättningen (krok cron_jobs, plats sen), inom tunga jobbens gräns.
        flow_tick_cron_jobs_run($jobs, 'sen', $deadline, $lockOk);
        $utskickJob = flow_tick_utskick_job($deadline);
        if ($utskickJob !== null) {
            $jobs['utskick'] = $utskickJob;
        }
        }
        // Sist, efter webhook-kön och efter att anslutning och lås släppts: buggrapport till GitHub, en per tick, bara om tid finns.
        if ($night === null) {
            try {
                require_once __DIR__ . '/bugg.php';
                flow_bug_sync_tick($deadline);
            } catch (Throwable) {
            }
        }
        try {
            flow_tick_jobs_log($jobs);
        } catch (Throwable) {
        }
        flow_tick_run_complete();
        if (function_exists('flow_tick_seen_write')) {
            try {
                $stampPdo = flow_tick_pdo();
                if ($stampPdo instanceof PDO) {
                    flow_tick_seen_write($stampPdo, flow_tick_lease_now());
                }
            } catch (Throwable) {
            }
        }
    } finally {
        if (isset($GLOBALS['_FLOW_TICK_RUN']) && is_array($GLOBALS['_FLOW_TICK_RUN']) && empty($GLOBALS['_FLOW_TICK_RUN']['closed'])) {
            try {
                flow_tick_jobs_log($jobs);
            } catch (Throwable) {
            }
            flow_tick_run_complete();
        }
        try {
            $release = flow_tick_pdo();
            if ($release instanceof PDO) {
                flow_tick_lock_release($release);
            }
        } catch (Throwable) {
        }
        $release = null;
        $pdo = null;
        if (function_exists('flow_pdo_release_if_idle')) {
            flow_pdo_release_if_idle();
        }
    }
    return flow_tick_result($jobs, $started);
}

/**
 * Aktuell kunds bakgrundsjobb (krok cron_jobs) för en plats i ticken, i krokens ordning.
 * Krokens värde: [jobbnamn => [callable, budget, minSek, plats, grind]]. Plats `plan` (efter Outlook-veckan, före resend) eller
 * `sen` (standard: efter omsättningen, före utskick). Grind (valfri): callable som ger ett färdigt jobbresultat i stället för att
 * köra jobbet, eller null. Kunden utan krok eller med ogiltiga poster får inga jobb.
 *
 * @return array<string, array{0: callable, 1: float, 2: float, 3: ?callable}>
 */
function flow_tick_cron_jobs(string $slot): array
{
    $list = function_exists('flow_ext') ? flow_ext('cron_jobs') : null;
    $out = [];
    foreach (is_array($list) ? $list : [] as $name => $e) {
        if (!is_string($name) || preg_match('/^[a-z0-9_]{1,24}$/', $name) !== 1 || !is_array($e) || !is_callable($e[0] ?? null)) {
            continue;
        }
        if (($e[3] ?? 'sen') !== $slot) {
            continue;
        }
        $gate = is_callable($e[4] ?? null) ? $e[4] : null;
        $out[$name] = [$e[0], (float) ($e[1] ?? 5.0), (float) ($e[2] ?? 0.5), $gate];
    }

    return $out;
}

/**
 * Kör kundens jobb för en plats. `plan`: som flow_tick_one mot tickens deadline, callable($jobDeadline): array. Tappar ticken
 * hyran markeras resten upptagna och returvärdet blir falskt. `sen`: hoppar över jobbet om hyran är tappad ($lockOk falskt eller
 * förnyelsen misslyckas), annars grind, jobbstart, gräns min(tunga jobbens deadline, nu + budget) och minSek; callable($jobs, $name,
 * $jobDeadline) skriver själv jobbets resultat.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_cron_jobs_run(array &$jobs, string $slot, float $deadline, bool $lockOk): bool
{
    $entries = flow_tick_cron_jobs($slot);
    $names = array_keys($entries);
    foreach ($names as $i => $name) {
        [$fn, $budget, $minSec, $gate] = $entries[$name];
        if ($slot === 'plan') {
            if (!flow_tick_lock_renew_outside()) {
                for ($left = $i; $left < count($names); $left++) {
                    $jobs[$names[$left]] = ['ok' => false, 'ms' => 0, 'count' => 0, 'error' => 'upptagen'];
                }

                return false;
            }
            $jobs[$name] = flow_tick_one($name, $deadline, $fn, $budget, $minSec);
            continue;
        }
        if (!$lockOk || !flow_tick_lock_renew_outside()) {
            continue;
        }
        $done = $gate !== null ? $gate() : null;
        if (is_array($done)) {
            $jobs[$name] = $done;
            continue;
        }
        flow_tick_job_begin($name, true);
        $jobDeadline = min(flow_tick_heavy_deadline($deadline), microtime(true) + $budget);
        if (($jobDeadline - microtime(true)) < $minSec) {
            $jobs[$name] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
            continue;
        }
        $fn($jobs, $name, $jobDeadline);
    }

    return $lockOk;
}

/**
 * @param array<string, array<string, mixed>> $jobs
 * @return array{ok: bool, ms: int, jobs: array<string, array<string, mixed>>}
 */
function flow_tick_result(array $jobs, float $started): array
{
    $ok = true;
    foreach ($jobs as $job) {
        if (empty($job['ok'])) {
            $ok = false;
        }
    }
    return [
        'ok' => $ok,
        'ms' => (int) round((microtime(true) - $started) * 1000),
        'jobs' => $jobs,
    ];
}

/** Nollställer tungt-jobb-markören för ny tick (tester anropar den mellan ticks i samma process). */
function flow_tick_heavy_reset(): void
{
    unset($GLOBALS['_FLOW_TICK_HEAVY_RAN']);
}

/** Sekunder sedan jobbet senast lyckades (job_state.last_ok_at). Okänt eller aldrig körts ger PHP_INT_MAX (svältande). */
function flow_tick_job_age_sec(string $job): int
{
    $pdo = flow_tick_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_job_tenant') || !class_exists('FlowJobStateRepository')) {
        return 0;
    }
    try {
        $row = (new FlowJobStateRepository($pdo))->find(flow_job_tenant(), $job);
    } catch (Throwable) {
        return 0;
    }
    $at = is_array($row) ? strtotime((string) ($row['last_ok_at'] ?? '')) : false;

    return $at === false ? PHP_INT_MAX : max(0, time() - $at);
}

/**
 * Får ett tungt jobb köra i den här ticken? Körs bara när intaget förbrukade lite, högst ett tungt jobb per tick.
 * Ett jobb som inte lyckats på FLOW_TICK_HEAVY_STARVE_SEC kör alltid, så rundgången inte svälter det.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_heavy_turn(string $name, array $jobs): bool
{
    $age = flow_tick_job_age_sec($name);
    if ($age >= FLOW_TICK_HEAVY_STARVE_SEC) {
        $GLOBALS['_FLOW_TICK_HEAVY_RAN'] = $name;

        return true;
    }
    if (isset($GLOBALS['_FLOW_TICK_HEAVY_RAN'])) {
        return false;
    }
    if ((int) ($jobs['inkorg']['ms'] ?? 0) >= FLOW_TICK_HEAVY_INKORG_MAX_SEC * 1000) {
        return false;
    }
    if ($age < FLOW_TICK_HEAVY_GAP_SEC) {
        return false;
    }
    $GLOBALS['_FLOW_TICK_HEAVY_RAN'] = $name;

    return true;
}

/**
 * Stämplar job_state.last_ok_at när ett tungt jobb körts klart i ticken (utan hyra). Fel och jobb som inte fick
 * köra klart (tidsgräns, rundgång, av) stämplas inte, så de räknas som svältande tills de faktiskt gått klart.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_heavy_stamp(string $name, array $jobs): void
{
    if (!empty($jobs[$name]['error']) || in_array($jobs[$name]['skipped'] ?? '', ['tidsgrans', 'rundgang', 'av'], true)) {
        return;
    }
    $pdo = flow_tick_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_job_tenant') || !class_exists('FlowJobStateRepository')) {
        return;
    }
    try {
        (new FlowJobStateRepository($pdo))->stampOk(flow_job_tenant(), $name, date('Y-m-d H:i:s'));
    } catch (Throwable) {
        // Ingen stämpel: jobbet räknas som svältande och kör nästa tick, som förut.
    }
}

/** Outlook-veckan i ticken, gemensam för flow och kunder: senast efterfrågad vecka först, högst 6 s och tickens egen deadline. */
function flow_tick_gp_week_job(array &$jobs, float $deadline): void
{
    if (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['gp_week_refresh'] ?? 1.5)) {
        $jobs['gp_week_refresh'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];

        return;
    }
    if (!flow_tick_heavy_turn('gp_week_refresh', $jobs)) {
        $jobs['gp_week_refresh'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'rundgang'];

        return;
    }
    flow_tick_time_job($jobs, 'gp_week_refresh', static function () use ($deadline): array {
        try {
            return flow_gp_week_refresh_due(2, min($deadline, microtime(true) + 6));
        } catch (Throwable $e) {
            error_log('tick calendar_graph ' . $e::class);

            return ['ok' => true, 'count' => 0, 'error' => 'fel'];
        }
    });
    flow_tick_heavy_stamp('gp_week_refresh', $jobs);
}

/**
 * Engångsonboarding av extern kundkrok (tenant 2), först i kundens varv och med en egen tidslucka: kundens andel av 12 s delas på
 * antalet kunder och räckte aldrig till de 3 s som mejlsteget kräver. Luckan ger deadline = nu + krav + 1 s, högst 1 s över
 * tickens 12 s från requestens start (under PHP-taket på 15 s), och bara för detta jobb. Är åtgärden klar eller stoppad
 * returnerar jobbet direkt och tar ingen tid. Luckan kan äta av tenant 3–5:s tid: de kan hoppas över (tidsgrans) i just den tick där jobbet körs. Körs först när byt-kund (kundkrok_byt_kund) är klar. Tid under kravet ger fortfarande hopp, aldrig en sändning.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_kundkrok_onboard(array &$jobs, float $deadline): void
{
    try {
        $pdo = flow_tick_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        if (!is_file(__DIR__ . '/tenants/kundkrok_onboard.php')) { return; }
        require_once __DIR__ . '/tenants/kundkrok_onboard.php';
        $driver = flow_tick_lease_driver($pdo);
        if (flow_settings_value($pdo, $driver, flow_tenant_settings_key(FLOW_kundkrok_BYT_KLAR)) !== '1') {
            return;
        }
        // Riktig start: flow_tick_wall_started() ger kundandelens flyttade start (för tidigt värde) i kundloopen.
        $real = (float) ($GLOBALS['_FLOW_TICK_REAL_STARTED'] ?? flow_tick_wall_started());
        $slot = min(microtime(true) + FLOW_kundkrok_ONBOARD_MIN_SECONDS + 1.0, $real + FLOW_TICK_BUDGET_SEC + 1.0);
        $deadline = max($deadline, $slot);
        $jobs['kundkrok_onboard'] = flow_tick_one('kundkrok_onboard', $deadline, static function (float $jobDeadline) use ($pdo, $driver, $real): array {
            // flow_tick_one satte PHP-taket från kundandelens flyttade start (kan bli ~3 s) trots luckan på 3,5–4 s. Höj det här, räknat
            // från anropet: luckan plus 5 s marginal, aldrig över tickens fasta tak (real + FLOW_TICK_PHP_CAP_SEC). Sänker aldrig ett längre tak; 0 = obegränsat (cli) lämnas.
            $cur = (int) ini_get('max_execution_time');
            $want = max(1, min((int) ceil($jobDeadline - microtime(true)) + 5, (int) floor($real + FLOW_TICK_PHP_CAP_SEC - microtime(true))));
            if ($cur > 0 && $cur < $want) {
                @set_time_limit($want);
            }
            $r = flow_kundkrok_onboard_once($pdo, $driver, $jobDeadline);

            return ['ok' => true, 'count' => $r['ran'] ? 1 : 0];
        });
        if (!empty($jobs['kundkrok_onboard']['skipped'])) {
            flow_kundkrok_onboard_note($pdo, $driver, 'hopp-tidsgrans-tick', 'resultat=hoppad orsak=tidsgrans', 3600,
                ' kvar_s=' . round(max(0.0, $deadline - microtime(true)), 1));
        }
    } catch (Throwable $e) {
        error_log('tick kundkrok_onboard ' . $e::class);
    }
}

/**
 * Engångsinbjudan av fyra admin i tenant 2 (src/tenants/flowstack_admin_invite.php). Läge 'av': direkt retur utan DB-arbete. Läge 'dry':
 * bara läsningar plus en loggrad per dygn, ingen tidslucka. Läge 'skarp': egen tidslucka som i flow_tick_kundkrok_onboard (kundens andel räcker
 * sällan till de 3 s som mejlsteget kräver): deadline = max(andelen, nu + krav + 1 s), högst 1 s över tickens budget från riktig start, och
 * PHP-taket höjs i callbacken. Luckan tas bara medan någon adress är öppen (varken skickad, klar eller stoppad); är alla fyra klara stänger jobbet av sig själv (direkt retur, inget jobb, ingen logg). $mode finns för test.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_flowstack_admin_invite(array &$jobs, float $deadline, ?string $mode = null): void
{
    try {
        if (!is_file(__DIR__ . '/tenants/flowstack_admin_invite.php')) { return; }
        require_once __DIR__ . '/tenants/flowstack_admin_invite.php';
        $mode ??= FLOW_FSA_INVITE_MODE;
        if ($mode === 'av') {
            return;
        }
        $pdo = flow_tick_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        $driver = flow_tick_lease_driver($pdo);
        $real = (float) ($GLOBALS['_FLOW_TICK_REAL_STARTED'] ?? flow_tick_wall_started());
        if ($mode === 'skarp') {
            $open = false;
            foreach (array_keys(flow_fsa_invite_emails()) as $n) {
                $open = $open || (flow_settings_value($pdo, $driver, flow_tenant_settings_key('invite_t2_' . $n . '_klar')) !== '1'
                    && flow_settings_value($pdo, $driver, flow_tenant_settings_key('invite_t2_' . $n . '_skickad')) !== '1'
                    && flow_settings_value($pdo, $driver, flow_tenant_settings_key('invite_t2_' . $n . '_stopp')) === null);
            }
            if (!$open) {
                return; // alla fyra klara (skickad, finns-i-t2 eller stopp): jobbet har stängt av sig, inget jobb, ingen logg
            }
            $deadline = max($deadline, min(microtime(true) + FLOW_FSA_INVITE_MIN_SECONDS + 1.0, $real + FLOW_TICK_BUDGET_SEC + 1.0));
        }
        $jobs['flowstack_admin_invite'] = flow_tick_one('flowstack_admin_invite', $deadline, static function (float $jobDeadline) use ($pdo, $driver, $real, $mode): array {
            if ($mode === 'skarp') {
                // Som i flow_tick_kundkrok_onboard: höj PHP-taket från luckan, aldrig över tickens fasta tak.
                $cur = (int) ini_get('max_execution_time');
                $want = max(1, min((int) ceil($jobDeadline - microtime(true)) + 5, (int) floor($real + FLOW_TICK_PHP_CAP_SEC - microtime(true))));
                if ($cur > 0 && $cur < $want) {
                    @set_time_limit($want);
                }
            }
            $r = flow_fsa_invite_once($pdo, $driver, $jobDeadline, $mode);

            return ['ok' => true, 'count' => $r['resultat'] === 'skickad' ? 1 : 0];
        });
    } catch (Throwable $e) {
        error_log('tick flowstack_admin_invite ' . $e::class);
    }
}

/** Jobb i ticken som läser tabeller eller nycklar som ännu inte är per kund. Kund ≠ 1 hoppar över dem (fas 4). */
const FLOW_TICK_EJ_PER_KUND = ['close_quoted', 'classify', 'maintenance', 'resend',
    'ordrar_repair', 'omsattning', 'utskick', 'webhook'];

/**
 * Studsmejl (KOM-167): läser DSN i avsändarlådorna via kundens Graph och matar flow_utskick_ingest_event. Gemensamt för kund 1:s
 * huvudtick och kundernas varv. Utan Graph-nycklar: tyst skipped, inget HTTP. Egen budget, högst ett försök per 10 minuter och låda.
 *
 * @param array<string, mixed> $jobs
 */
function flow_tick_studs_job(array &$jobs, float $deadline): void
{
    if (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['studs_graph'] ?? 1.5)) {
        $jobs['studs_graph'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];

        return;
    }
    flow_tick_time_job($jobs, 'studs_graph', static function () use ($deadline): array {
        require_once __DIR__ . '/utskick_bounce_graph.php';
        $studsPdo = flow_tick_pdo();
        if (!$studsPdo instanceof PDO) {
            return ['count' => 0, 'skipped' => 'ingen_db'];
        }

        return flow_studs_graph_tick($studsPdo, min($deadline, microtime(true) + (flow_tick_job_budgets()['studs_graph'] ?? 4.0)));
    });
}

/**
 * Fas 6: ticken för kund ≠ 1. Bara jobben vars tabeller är per kund: offertkön (quote_outbox), spärrens drain
 * (send_queue), mail_queue, kundens egna Graph-intag (`inkorg`: hook-kö, delta, prenumerationer med kundens egen Entra-app)
 * och Outlook-veckan (`gp_week_refresh`, bara när kundens flagga graph_person_calendar är på), med kundens hela deadline (ingen tiosekunderströskel för klassningen, som kunden inte
 * kör). Offertloggen (offert_logg) och inkorgen är per kund sedan Fas 4, men offertloggens kö körs inte för kund ≠ 1
 * (inga nya automatiska utskick): när offertloggen är på hoppas offertkön över. Övriga jobb får skipped=ej_per_kund.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_tenant_jobs(array &$jobs, float $deadline): void
{
    // Engångsbyte av kunden extern kundkrok Flytt AB (docs: plan i PR). Bara plattformens eget varv (tenant 2): rensning körs bara som kund 1.
    if (flow_tenant_param() === 2) {
        try {
            $swapPdo = flow_tick_pdo();
            if ($swapPdo instanceof PDO) {
                if (!is_file(__DIR__ . '/tenants/kundkrok_byt_kund.php')) { return; }
                require_once __DIR__ . '/tenants/kundkrok_byt_kund.php';
                $jobs['kundkrok_byt_kund'] = flow_tick_one('kundkrok_byt_kund', $deadline, static function (float $jobDeadline) use ($swapPdo): array {
                    $r = flow_kundkrok_byt_kund_once($swapPdo, flow_tick_lease_driver($swapPdo), null, $jobDeadline);

                    return ['ok' => true, 'count' => $r['ran'] ? 1 : 0];
                });
                if (!empty($jobs['kundkrok_byt_kund']['skipped'])) {
                    // Hoppad av flow_tick_one (tid kvar < min_seconds): annars tyst. Högst en rad per timme, med kvarvarande tid.
                    // Känd begränsning: enter(1) körs även när mindre än 1 s återstår, men högst en gång per timme.
                    flow_kundkrok_byt_kund_skip_note($swapPdo, flow_tick_lease_driver($swapPdo), 'tidsgrans', 3600,
                        ' kvar_s=' . round(max(0.0, $deadline - microtime(true)), 1) . ' krav_s=' . (flow_tick_job_min_seconds()['kundkrok_byt_kund'] ?? 0));
                }
            }
        } catch (Throwable $e) {
            error_log('tick kundkrok_byt_kund ' . $e::class);
        }
    }
    if (function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()) {
        $jobs['quote_drain'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'ej_per_kund'];
    } else {
        flow_tick_quote_drain_job($jobs, $deadline);
    }
    $jobs['guard'] = flow_tick_lock_renew_outside()
        ? flow_tick_one('guard', $deadline, flow_tick_job('guard', static function (float $deadline): array {
            return flow_tick_guard_live($deadline);
        }))
        : ['ok' => false, 'ms' => 0, 'count' => 0, 'error' => 'upptagen'];
    if (function_exists('flow_mail_queue_drain')) {
        flow_mail_queue_sweep();
        if (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['mail_queue'] ?? 2.0)) {
            $jobs['mail_queue'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
        } else {
            flow_tick_time_job($jobs, 'mail_queue', static function () use ($deadline): array {
                if (!function_exists('flow_mail_queue_enabled') || !flow_mail_queue_enabled()) {
                    return ['ok' => true, 'count' => 0, 'skipped' => 'av'];
                }

                return flow_mail_queue_drain(FLOW_MAIL_QUEUE_BATCH, 'tick', $deadline);
            });
        }
    }
    // Kundens egen Microsoft Graph: kundens nycklar (m365-tenant-<id>.json eller UI) och egna rader, aldrig flows.
    if (!function_exists('flow_graph_configured') || !flow_graph_configured() || !function_exists('flow_graph_mail_tick')) {
        $jobs['inkorg'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'ej_konfigurerad'];
    } elseif (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['inkorg'] ?? 1.5)) {
        $jobs['inkorg'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    } else {
        flow_tick_time_job($jobs, 'inkorg', static function () use ($deadline): array {
            try {
                $r = flow_graph_mail_tick($deadline);

                return ['count' => (int) ($r['hook'] ?? 0)];
            } catch (Throwable $e) {
                error_log('tick inkorg kund ' . $e::class);

                return ['count' => 0, 'error' => 'fel'];
            }
        });
    }
    // Google-intag (läsning, bara intag): stängt (ingen skrivning, inget HTTP) utan google-dwd.json eller kopplad Google-rad.
    require_once __DIR__ . '/mail_google/GoogleIntake.php';
    $googleRows = flow_google_intake_rows();
    if ($googleRows === []) {
        $jobs['google_intag'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'av'];
    } elseif (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['google_intag'] ?? 1.5)) {
        $jobs['google_intag'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    } else {
        flow_tick_time_job($jobs, 'google_intag', static fn (): array => flow_google_intake_tick($googleRows, $deadline));
    }
    flow_tick_studs_job($jobs, $deadline);
    // Bokning → händelse (Mejlkonton PR12): bokningsflödet köar bara, här görs HTTP-anropen (och omförsöken). Ingen rad förfallen = skipped=av, inget HTTP. Egen budget; fel stoppar inget annat.
    if (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['kalender_skriv'] ?? 1.5)) {
        $jobs['kalender_skriv'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    } else {
        flow_tick_time_job($jobs, 'kalender_skriv', static function () use ($deadline): array {
            require_once __DIR__ . '/mail_calendar/Write.php';

            return flow_mail_calendar_write_tick($deadline); // tidsgränsen min(deadline, nu + budget) sätts i funktionen
        });
    }
    if (!function_exists('flow_gp_calendar_on') || !flow_gp_calendar_on() || !function_exists('flow_gp_week_refresh_due')) {
        $jobs['gp_week_refresh'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'av'];
    } else {
        flow_tick_gp_week_job($jobs, $deadline);
    }
    // CRM-klassning (src/crm/CrmJob.php): bara här, aldrig i flows jobblista.
    if (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['crm_classify'] ?? 2.0)) {
        $jobs['crm_classify'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    } else {
        flow_tick_time_job($jobs, 'crm_classify', static function () use ($deadline): array {
            require_once __DIR__ . '/crm/CrmJob.php';

            return crm_classify_tick($deadline);
        });
    }
    // Googles nyckelprov (src/mail_google/key_probe.php): plattformsjobb, högst en gång per dygn globalt (stämpel före anropet), bara när google-dwd.json finns.
    if (!function_exists('flow_google_dwd_file_present')) {
        require_once __DIR__ . '/mail_google/key_probe.php';
    }
    if (($deadline - microtime(true)) < (flow_tick_job_min_seconds()['google_key_probe'] ?? 3.0)) {
        $jobs['google_key_probe'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];
    } else {
        flow_tick_time_job($jobs, 'google_key_probe', static fn (): array => flow_google_key_probe_tick($deadline));
    }
    // Kundens egna jobb (krok cron_jobs, plats plan). Utan krok inga jobb; konfigurerbara kundkrokar.
    try {
        flow_tick_cron_jobs_run($jobs, 'plan', $deadline, true);
    } catch (Throwable $e) { // uppslaget av kroken får inte fälla kundvarvet
        error_log('tick: cron_jobs-krok föll för tenant ' . (int) flow_tenant_param() . ' (' . get_class($e) . ')');
        $jobs['cron_jobs'] = ['ok' => false, 'ms' => 0, 'count' => 0, 'error' => 'fel'];
    }
    foreach (FLOW_TICK_EJ_PER_KUND as $name) {
        $jobs[$name] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'ej_per_kund'];
    }
}

/**
 * Offertkön i ticken. Ticken lämnar kön till jobbet `offertko` (jobb.php) när det körts inom FLOW_JOB_HANDOFF_SEC
 * (skipped=jobb), och tar annars en hyra i job_state med samma namn som jobbet (skipped=jobb_kor när jobbet kör),
 * så de två aldrig tömmer kön samtidigt. Config `jobs.offertko` = `tick` tvingar ticken, `egen` tvingar jobbet.
 * Ticken har bara tiden fram till flow_tick_heavy_deadline (6 s från förfrågans start); jobbet har 22 s.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_quote_drain_job(array &$jobs, float $deadline): void
{
    if (!function_exists('flow_inbox_queue_quote_drain')) {
        return;
    }
    $mode = flow_job_mode('offertko');
    if ($mode === 'egen' || ($mode === 'auto' && flow_job_recent_run('offertko'))) {
        $jobs['quote_drain'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'jobb'];

        return;
    }
    $run = flow_job_run('offertko', static function () use (&$jobs, $deadline): void {
        flow_tick_quote_drain_core($jobs, $deadline);
    }, ['budget' => max(1, (int) ceil($deadline - microtime(true))), 'run_prefix' => 'tick-']);
    if ($run['status'] === 'busy') {
        $jobs['quote_drain'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'jobb_kor'];
    } elseif ($run['status'] === 'unavailable') {
        // job_state går inte att nå. Jobbet når den inte heller, så ticken tömmer kön som förut.
        flow_tick_quote_drain_core($jobs, $deadline);
    } elseif ($run['status'] === 'error' && !isset($jobs['quote_drain'])) {
        $jobs['quote_drain'] = ['ok' => false, 'ms' => 0, 'count' => 0, 'error' => 'fel'];
    }
}

/**
 * Offertkön med egen deadline, gemensam för ticken och jobbet `offertko`. För lite tid kvar blir skipped,
 * så tick stannar ok. Antal rader är quote_drain_rows, en som standard.
 *
 * @param array<string, array<string, mixed>> $jobs
 */
function flow_tick_quote_drain_core(array &$jobs, float $deadline): void
{
    if (!function_exists('flow_inbox_queue_quote_drain')) {
        return;
    }
    $minWatch = 0.8;
    $minLeft = flow_tick_job_min_seconds()['quote_drain'] ?? 3.0;
    if ($deadline - microtime(true) < $minWatch) {
        $jobs['quote_watchdog'] = ['ok' => true, 'ran' => 0, 'skipped' => 'tidsgrans'];
        $jobs['quote_drain'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];

        return;
    }
    // Offertko (jobbet): vakthund och halvfärdiga leveranser körs efter raderna. Före dem äter de tid som xAI behöver.
    $late = flow_quote_drain_own_job();
    $housekeeping = static function () use (&$jobs, $deadline, $minWatch): void {
        if (flow_tenant_param() !== 1) {
            return; // fas 4: quote_watchdog är per kund, men vakten och leveransstädningen körs bara som flow (inga nya utskick)
        }
        if (function_exists('flow_quote_watchdog_tick')) {
            try {
                $jobs['quote_watchdog'] = flow_quote_watchdog_tick();
            } catch (Throwable) {
                $jobs['quote_watchdog'] = ['ok' => true, 'ran' => 0];
            }
        }
        if (($deadline - microtime(true)) >= $minWatch && function_exists('flow_quote_deliver_finish_open')) {
            try {
                flow_quote_deliver_finish_open(5, 60);
            } catch (Throwable) {
            }
        }
    };
    if (!$late) {
        $housekeeping();
    }
    flow_tick_job_begin('quote_drain', true);
    if ($deadline - microtime(true) < $minLeft) {
        $jobs['quote_drain'] = ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'tidsgrans'];

        return;
    }
    $rows = function_exists('flow_quote_drain_rows') ? flow_quote_drain_rows() : 1;
    $prevTick = array_key_exists('_FLOW_TICK', $GLOBALS) ? $GLOBALS['_FLOW_TICK'] : null;
    $GLOBALS['_FLOW_TICK'] = true;
    try {
        $jobs['quote_drain'] = flow_tick_one('quote_drain', $deadline, static function (float $jobDeadline) use ($rows): array {
            // Nya kön (docs/offertflode-analys.md). Gamla kön körs bara när offertloggen är av.
            return function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()
                ? flow_offert_logg_jobb($jobDeadline)
                : flow_inbox_queue_quote_drain($rows, $jobDeadline);
        });
    } finally {
        if ($prevTick === null) {
            unset($GLOBALS['_FLOW_TICK']);
        } else {
            $GLOBALS['_FLOW_TICK'] = $prevTick;
        }
    }
    if ($late) {
        if (($deadline - microtime(true)) >= 2.0) {
            $housekeeping();
        } else {
            $jobs['quote_watchdog'] = ['ok' => true, 'ran' => 0, 'skipped' => 'tidsgrans'];
        }
    }
    if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        @set_time_limit(flow_tick_request_php_seconds());
    }
}
