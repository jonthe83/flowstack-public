<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/jobs/JobStateRepository.php';

/**
 * Bakgrundsjobb (docs/bakgrundsjobb.md): jobblistan och köraren flow_job_run().
 * Steg 2: ingången jobb.php (cron-rad per jobb) anropar köraren. Steg 3: `klassning` är flyttat hit (ticken lämnar över
 * när jobbet gått, se flow_job_recent_run). Steg 5: `offertko` likaså. Övriga jobb ligger kvar i ticken.
 *
 * Hyran är en tidpunkt i job_state, inte ett lås. Den går ut efter budget + 30 s och gäller likadant
 * i läge `tick` och `egen`, så ett jobb aldrig körs från två håll samtidigt.
 */

/** Hyran går ut så här många sekunder efter jobbets budget. */
const FLOW_JOB_LEASE_SLACK_SEC = 30;

/** Ticken hoppar över ett överlämnat jobb när det startats via jobb.php och slutat inom så här många sekunder. */
const FLOW_JOB_HANDOFF_SEC = 900;

/** Klassningsjobbets brytare: tre timeouts i rad öppnar den, perioden växer 10, 30, 60 min (docs/bakgrundsjobb.md). */
const FLOW_JOB_KLASSNING_BREAKER_AFTER = 3;

/** Högst så här många xAI-anrop per körning av jobbet. Ett: två anrop ryms inte under Loopias 25 s (FLOW_PHP_HARD_LIMIT_SEC). */
const FLOW_JOB_KLASSNING_CALLS = 1;

/**
 * Den fasta jobblistan: namn => budget (väggtid i sekunder). Namnen och budgeten är från avsnitt 2 i ritningen.
 * Sidojobben och nattjobben har ett namn var.
 *
 * @return array<string, int>
 */
function flow_job_list(): array
{
    return [
        'ping' => 5,
        'intag' => 25,
        'klassning' => 22, // Loopias vägg är 25 s (FLOW_PHP_HARD_LIMIT_SEC), så jobbet får inte planera längre än så
        'offertko' => 22, // samma vägg som klassningen: Loopia stoppar förfrågan efter 25 s
        'sparrko' => 15,
        'mejlko' => 30,
        'kampanj' => 20,
        'webhook' => 10,
        'branch' => 30,
        'kalender_sms' => 40,
        'orderreparation' => 20,
        'omsattning' => 20,
        'wix_spam' => 20,
        'wix_ikapp' => 20,
        'graph_prenumeration' => 30,
        'natt_backup' => 180,
        'natt_index' => 120,
        'natt_gallring' => 20,
    ];
}

/**
 * Jobbens kod: namn => callable. Bara jobb som flyttats hit finns med: `ping` (gör inget utåt), från steg 3
 * `klassning` och från steg 5 `offertko`.
 *
 * @return array<string, callable>
 */
function flow_job_handlers(): array
{
    return [
        'ping' => static fn (array $ctx): array => ['pong' => true],
        'klassning' => static fn (array $ctx): array => flow_job_klassning($ctx),
        'offertko' => static fn (array $ctx): array => flow_job_offertko($ctx),
    ];
}

/**
 * Jobb som ticken lämnar över av sig själv: utan config-nyckel (läge `auto`) hoppar ticken över jobbet när det
 * startats via jobb.php och slutat inom FLOW_JOB_HANDOFF_SEC. Då behövs ingen config på servern.
 *
 * @return list<string>
 */
function flow_job_handoff_jobs(): array
{
    return ['klassning', 'offertko'];
}

/** Jobbets budget i sekunder, eller null för ett okänt namn. */
function flow_job_budget(string $name): ?int
{
    return flow_job_list()[$name] ?? null;
}

/**
 * Läge för ett jobb ur config `jobs.<namn>`: `tick`, `egen` eller `auto`. Både platt nyckel
 * (`'jobs.klassning' => 'egen'`) och nästlad (`'jobs' => ['klassning' => 'egen']`) läses.
 * `tick` tvingar ticken (backa), `egen` tvingar jobbet. Utan nyckel (eller med nonsens) är läget `tick`, utom
 * för jobb i flow_job_handoff_jobs(): där är det `auto` (jobb.php kör, ticken lämnar över när jobbet nyligen gått).
 * Läget påverkar inte köraren. jobb.php kör ett jobb i läge `egen` och `auto`, `ping` alltid.
 */
function flow_job_mode(string $name): string
{
    if (flow_job_budget($name) === null) {
        return 'tick';
    }
    $cfg = function_exists('flow_config') ? flow_config() : [];
    $value = $cfg['jobs.' . $name] ?? (is_array($cfg['jobs'] ?? null) ? ($cfg['jobs'][$name] ?? null) : null);
    $value = is_string($value) ? strtolower(trim($value)) : '';
    if ($value === 'egen' || $value === 'tick') {
        return $value;
    }

    return in_array($name, flow_job_handoff_jobs(), true) ? 'auto' : 'tick';
}

/**
 * Har jobbet startats via jobb.php och slutat `ok` inom $withinSec? `error`, `krasch`, `unavailable` och en körning
 * som dött utan finish (utfallet står kvar som `running`, sluttiden är ärvd från ticken) räknas inte, så ticken
 * klassar då som förut. Körningar som ticken gjort under hyran har run_id med prefixet `tick-` och räknas inte,
 * annars skulle tickens egen klassning se ut som att jobbet gått och ticken sluta klassa efter första varvet.
 */
function flow_job_recent_run(string $name, int $withinSec = FLOW_JOB_HANDOFF_SEC): bool
{
    try {
        $row = flow_job_repo(flow_store()->pdo())->find(flow_job_tenant(), $name);
    } catch (Throwable) {
        return false;
    }
    if ($row === null || (string) $row['last_end_at'] === '' || (string) $row['last_outcome'] !== 'ok' || str_starts_with((string) $row['run_id'], 'tick-')) {
        return false;
    }
    $end = strtotime((string) $row['last_end_at']);

    return $end !== false && (flow_job_now() - $end) <= $withinSec && $end <= flow_job_now() + 60;
}

/** Nu i sekunder. Ett test får frysa klockan med $GLOBALS['_FLOW_JOB_NOW'] (heltal). */
function flow_job_now(): int
{
    $frozen = $GLOBALS['_FLOW_JOB_NOW'] ?? null;

    return is_int($frozen) ? $frozen : time();
}

function flow_job_tenant(): int
{
    return function_exists('flow_tenant_id') ? max(1, flow_tenant_id()) : 1;
}

function flow_job_repo(PDO $pdo): FlowJobStateRepository
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_ensure_job_state')) {
        flow_ensure_job_state($pdo, $driver);
    }

    return new FlowJobStateRepository($pdo);
}

/** Felraden: klass och plats, aldrig meddelandet (det kan innehålla kunddata eller hemligheter). */
function flow_job_error_line(Throwable $e): string
{
    return substr($e::class . ' ' . basename($e->getFile()) . ':' . $e->getLine(), 0, 190);
}

/**
 * Skriver slutraden och släpper hyran. Hämtar anslutningen på nytt (köraren håller ingen över jobbet, så
 * flow_pdo_release_if_idle() i jobbet kan stänga den) och rullar först tillbaka en öppen transaktion, annars
 * rullas felraden och släppet av hyran tillbaka tillsammans med den.
 */
function flow_job_write_finish(int $tenant, string $job, string $token, string $outcome, int $ms, string $error): void
{
    $pdo = flow_store()->pdo();
    if (function_exists('flow_pdo_rollback_quiet')) {
        flow_pdo_rollback_quiet($pdo);
    }
    flow_job_repo($pdo)->finish($tenant, $job, $token, $outcome, $ms, $error, date('Y-m-d H:i:s'));
}

/**
 * Körningar som tagit hyran och inte slutat än, för shutdown-funktionen. Ingen anslutning sparas här.
 *
 * @return array<string, array{tenant:int, job:string, token:string, started:float}>
 */
function &flow_job_running(): array
{
    static $running = [];

    return $running;
}

/**
 * Körs när PHP stängs. Står en körning kvar (fatalt fel, tidsgräns, dödad process) skrivs en felrad
 * och hyran släpps. Anropas också direkt av test.
 */
function flow_job_shutdown(): void
{
    $running = &flow_job_running();
    foreach ($running as $key => $run) {
        unset($running[$key]);
        $last = error_get_last();
        $line = 'avbruten' . ($last !== null ? ' (fel ' . (int) $last['type'] . ' ' . basename((string) $last['file']) . ':' . (int) $last['line'] . ')' : '');
        try {
            $ms = (int) round((microtime(true) - $run['started']) * 1000);
            flow_job_write_finish($run['tenant'], $run['job'], $run['token'], 'krasch', $ms, $line);
            flow_log_app_error('jobb', 'jobb ' . $run['job'] . ' ' . $line, ['level' => 'error', 'dedupe_seconds' => 3600, 'path' => '/job/' . $run['job']]);
        } catch (Throwable) {
            // Databasen kan vara borta. Hyran går ut av sig själv.
        }
    }
}

/**
 * Kör ett jobb under hyra. Tar hyran, kör $fn, skriver hälsa, släpper hyran.
 * $fn får en array: job, budget_sec, deadline (microtime-sekunder), run_id.
 * $opts: `budget` (sekunder, ersätter jobblistans budget för hyra och deadline) och `run_prefix` (till exempel
 * `tick-` när ticken kör jobbet under samma hyra, så flow_job_recent_run kan skilja körningarna åt).
 *
 * @return array{ok: bool, status: string, job: string, run_id?: string, ms?: int, takeover?: bool, result?: mixed}
 *   status: 'ok', 'busy' (en annan körning har hyran), 'error' ($fn kastade), 'unknown' (jobbet finns inte i listan)
 *   eller 'unavailable' (hyran gick inte att ta, till exempel när databasen saknar tabellen). $fn körs bara vid 'ok' och 'error'.
 */
function flow_job_run(string $name, callable $fn, array $opts = []): array
{
    $budget = flow_job_budget($name);
    if ($budget !== null && isset($opts['budget'])) {
        $budget = max(1, (int) $opts['budget']);
    }
    if ($budget === null) {
        return ['ok' => false, 'status' => 'unknown', 'job' => $name];
    }
    $tenant = flow_job_tenant();
    $token = bin2hex(random_bytes(8));
    $runId = (preg_match('/^[a-z]{1,8}-$/', (string) ($opts['run_prefix'] ?? '')) === 1 ? $opts['run_prefix'] : '') . bin2hex(random_bytes(8));
    $now = flow_job_now();
    try {
        $claim = flow_job_repo(flow_store()->pdo())->claim($tenant, $name, $token, $runId, $now, $now + $budget + FLOW_JOB_LEASE_SLACK_SEC, date('Y-m-d H:i:s', $now));
    } catch (Throwable $e) {
        flow_log_app_error('jobb', 'jobb ' . $name . ' hyra ' . flow_job_error_line($e), ['level' => 'error', 'dedupe_seconds' => 3600, 'path' => '/job/' . $name]);

        return ['ok' => false, 'status' => 'unavailable', 'job' => $name];
    }
    if ($claim === 'busy') {
        return ['ok' => false, 'status' => 'busy', 'job' => $name];
    }
    $takeover = $claim === 'takeover';
    if ($takeover) {
        flow_log_app_error('jobb', 'jobb ' . $name . ' hyra övertagen efter krasch', ['level' => 'error', 'dedupe_seconds' => 3600, 'path' => '/job/' . $name]);
    }
    static $hooked = false;
    if (!$hooked) {
        register_shutdown_function('flow_job_shutdown');
        $hooked = true;
    }
    $started = microtime(true);
    $running = &flow_job_running();
    $running[$tenant . '|' . $name] = ['tenant' => $tenant, 'job' => $name, 'token' => $token, 'started' => $started];
    $outcome = 'ok';
    $error = '';
    $result = null;
    try {
        $result = $fn(['job' => $name, 'budget_sec' => $budget, 'deadline' => $started + $budget, 'run_id' => $runId]);
    } catch (Throwable $e) {
        $outcome = 'error';
        $error = flow_job_error_line($e);
    }
    unset($running[$tenant . '|' . $name]);
    $ms = (int) round((microtime(true) - $started) * 1000);
    try {
        flow_job_write_finish($tenant, $name, $token, $outcome, $ms, $error);
    } catch (Throwable) {
        // Hyran går ut av sig själv. Körningen räknas ändå efter vad $fn gjorde.
    }
    // Hyran är släppt. Värmningen får inte förlänga den.
    if (empty($GLOBALS['_FLOW_IX_WARM_DEFER']) && function_exists('flow_inkorg_count_warm_pending')) {
        try {
            $warmT0 = microtime(true);
            flow_inkorg_count_warm_pending();
            if (function_exists('flow_timing_add')) {
                flow_timing_add('varm', microtime(true) - $warmT0);
            }
        } catch (Throwable $e) {
            $line = function_exists('flow_job_error_line') ? flow_job_error_line($e) : $e->getMessage();
            flow_log_app_error('inkorg', 'inkorg warm fel ' . $line, ['level' => 'error', 'dedupe_seconds' => 300, 'path' => '/job/' . $name]);
        }
    }
    if ($outcome === 'error') {
        flow_log_app_error('jobb', 'jobb ' . $name . ' fel ' . $error, ['level' => 'error', 'dedupe_seconds' => 3600, 'path' => '/job/' . $name]);
    }

    return ['ok' => $outcome === 'ok', 'status' => $outcome, 'job' => $name, 'run_id' => $runId, 'ms' => $ms, 'takeover' => $takeover, 'result' => $result];
}

/**
 * En egen rad «långsam request N ms p=<jobbnamn>» när jobbet är över tröskeln. jobb.php saknar p, så
 * den automatiska request-raden hette «p=reminders». Inga token, sökvägar eller adresser.
 */
function flow_job_log_slow(string $name, int $ms): void
{
    try {
        if ($ms < flow_timing_total_threshold_ms() || !function_exists('flow_log_slow_request')) {
            return;
        }
        $page = strtolower(trim($name));
        if (preg_match('/\A[a-z0-9_-]{1,32}\z/', $page) !== 1) {
            $page = 'jobb';
        }
        flow_log_slow_request('total', $page, $ms, '');
    } catch (Throwable) {
    }
}

/**
 * Jobbet `klassning`: samma klassning som ticken gör (flow_tick_classify_core), men med jobbets egen väggtid
 * (jobblistans budget, 22 s) i stället för det som blir över i ticken. xAI-anropets curl-timeout härleds
 * ur jobbets återstående tid (flow_tick_classify_php_seconds). Klassningen skickar inget själv: offerter köas
 * i quote_outbox och skickas av offertkön via spärren.
 *
 * @param array{deadline: float, budget_sec: int} $ctx
 * @return array<string, mixed>
 */
function flow_job_klassning(array $ctx): array
{
    $deadline = (float) $ctx['deadline'];
    $keys = ['_FLOW_TICK', '_FLOW_EXTERNAL_ALLOW', '_FLOW_CLASSIFY_JOB', '_FLOW_TICK_PHP_DEADLINE'];
    $prev = [];
    foreach ($keys as $k) {
        $prev[$k] = array_key_exists($k, $GLOBALS) ? [$GLOBALS[$k]] : null;
    }
    // Samma miljö som klassningen hade i ticken. PHP_DEADLINE gör att flow_tick_classify_left räknar mot jobbets deadline.
    $GLOBALS['_FLOW_TICK'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    $GLOBALS['_FLOW_CLASSIFY_JOB'] = true;
    $GLOBALS['_FLOW_TICK_PHP_DEADLINE'] = $deadline;
    try {
        return flow_tick_classify_core($deadline, true);
    } finally {
        foreach ($keys as $k) {
            if ($prev[$k] === null) {
                unset($GLOBALS[$k]);
            } else {
                $GLOBALS[$k] = $prev[$k][0];
            }
        }
    }
}

/** Hur många xAI-anrop jobbet får göra till (tick-funktionen flow_tick_classify_calls_allowed gäller ticken). */
function flow_job_klassning_calls_allowed(float $deadline): int
{
    if (!flow_tick_classify_may_call($deadline)) {
        return 0;
    }
    if (function_exists('flow_inkorg_llm_transport_timeout') && flow_inkorg_llm_transport_timeout()) {
        return 0;
    }

    return FLOW_JOB_KLASSNING_CALLS;
}

/** Offertjobbet slutar så här många sekunder före Loopias vägg (räknad från förfrågans start), så sendMail hinner tillbaka. */
const FLOW_JOB_OFFERTKO_SAFETY_SEC = 2.0;

/**
 * Jobbet `offertko` (docs/bakgrundsjobb.md, steg 5): samma offertkö som ticken (flow_tick_quote_drain_core: vakthund,
 * halvfärdiga leveranser, quote_drain_rows rader) men med jobbets egen väggtid i stället för tickens 10 s. Varje utskick
 * går som förut genom flow_inbox_queue_quote_drain, send_quote och spärren (src/send_guard*), med radens anspråk,
 * Skickat-kontroll och dygnstak. Jobbet skickar inget själv.
 *
 * @param array{deadline: float, budget_sec: int} $ctx
 * @return array<string, mixed>
 */
function flow_job_offertko(array $ctx): array
{
    $deadline = min((float) $ctx['deadline'], flow_tick_request_started() + FLOW_PHP_HARD_LIMIT_SEC - FLOW_JOB_OFFERTKO_SAFETY_SEC);
    $keys = ['_FLOW_TICK', '_FLOW_EXTERNAL_ALLOW', '_FLOW_QUOTE_DRAIN_OWN_JOB'];
    $prev = [];
    foreach ($keys as $k) {
        $prev[$k] = array_key_exists($k, $GLOBALS) ? [$GLOBALS[$k]] : null;
    }
    // Samma miljö som offertkön har i ticken: kön tömmer bara från cron (_FLOW_TICK), aldrig från en sidförfrågan.
    $GLOBALS['_FLOW_TICK'] = true;
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    $GLOBALS['_FLOW_QUOTE_DRAIN_OWN_JOB'] = true; // egen vägg: claima bara när förarbetet hinns (flow_quote_drain_min_claim_sec)
    try {
        $jobs = [];
        flow_tick_quote_drain_core($jobs, $deadline);

        return $jobs['quote_drain'] ?? ['ok' => true, 'ms' => 0, 'count' => 0, 'skipped' => 'saknas'];
    } finally {
        foreach ($keys as $k) {
            if ($prev[$k] === null) {
                unset($GLOBALS[$k]);
            } else {
                $GLOBALS[$k] = $prev[$k][0];
            }
        }
    }
}
