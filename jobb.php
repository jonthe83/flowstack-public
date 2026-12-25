<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('schedule');
}

/**
 * Cron-ingång för ett bakgrundsjobb (docs/bakgrundsjobb.md, steg 2): en cron-rad per jobb, till exempel
 * GET /jobb.php?job=klassning&token=... var 5:e minut. Samma token och IP-lista som tick.php
 * (privat/flow_tick_token, flow_cron_http_gate). Bara `job` styr något, och bara om namnet finns i
 * jobblistan (src/jobs.php). Ett jobb körs bara här när config `jobs.<namn>` är `egen`; annars svarar
 * ingången skipped=tick utan att köra. `ping` körs alltid. Svaret har aldrig token, namn eller adresser.
 */


$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
$flowJobbSelf = realpath(__FILE__);
$flowJobbScript = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($flowJobbSelf !== false && $flowJobbSelf === $flowJobbScript) {
    $GLOBALS['_FLOW_PDO_BACKGROUND'] = true;
}
require __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/tick.php';
require_once __DIR__ . '/src/jobs.php';
// jobb.php saknar p. flow_timing_page_slug() ger därför jobbnamnet (förr «reminders»).
// Den automatiska shutdown-loggen behålls så en timeout också syns som p=klassning.
flow_background_reject_cron();

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');

if (!$isCli && !flow_cron_http_gate(static function (): bool {
    return flow_tick_token_ok();
})) {
    exit;
}

$flowJobbReply = static function (int $code, array $body) use ($isCli): void {
    $out = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($out === false) {
        $out = '{"ok":false,"error":"fel"}';
    }
    if ($isCli) {
        fwrite(STDOUT, $out . PHP_EOL);
        exit($code < 400 ? 0 : 1);
    }
    http_response_code($code);
    echo $out;
    exit;
};

$flowJobbName = $isCli ? (string) ($argv[1] ?? '') : (is_string($_GET['job'] ?? null) ? $_GET['job'] : '');
if ($flowJobbName === '' || flow_job_budget($flowJobbName) === null) {
    $flowJobbReply(400, ['ok' => false, 'error' => 'Okänt jobb.']);
}
$flowJobbHandlers = flow_job_handlers();
// `tick` (standard, eller tvingat i config) körs inte här. `egen` och `auto` (klassning utan config) körs.
if ($flowJobbName !== 'ping' && flow_job_mode($flowJobbName) === 'tick') {
    $flowJobbReply(200, ['ok' => true, 'skipped' => 'tick']);
}
if (!isset($flowJobbHandlers[$flowJobbName])) {
    $flowJobbReply(200, ['ok' => true, 'skipped' => 'ingen_kod']);
}

// Migreringen efter en deploy sker vid första anslutningen (schemat stämplas i data/.db-slots). Den får inte köras
// samtidigt från tick och jobb.php, så tills stämpeln finns tar jobb.php samma lås som ticken (job-overlap.lock)
// och hoppar över varvet om ticken håller det. Annars tar jobb.php inget lås: ett jobb ska inte vänta på ticken.
if (!$isCli && function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()
    && function_exists('flow_pdo_schema_current') && !flow_pdo_schema_current(flow_driver() === 'mysql' ? 'mysql' : 'sqlite')) {
    if (!flow_job_overlap_acquire()) {
        $flowJobbReply(200, ['ok' => true, 'skipped' => 'migrering']);
    }
}

try {
    if (!$isCli) {
        // Budget plus 15 s, som ritningen anger. ignore_user_abort: cron-klienten kan ge upp före jobbet.
        ignore_user_abort(true);
        @set_time_limit((int) flow_job_budget($flowJobbName) + 15);
    }
    $run = flow_job_run($flowJobbName, $flowJobbHandlers[$flowJobbName]);
    $code = match ($run['status']) {
        'ok', 'busy' => 200,
        'unavailable' => 503,
        default => 500,
    };
    $flowJobbReply($code, [
        'ok' => $run['status'] === 'ok' || $run['status'] === 'busy',
        'job' => $flowJobbName,
        'status' => $run['status'],
        'ms' => $run['ms'] ?? 0,
    ]);
} catch (Throwable $e) {
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('jobb', $e::class);
    }
    $flowJobbReply(500, ['ok' => false, 'error' => 'Något gick fel.']);
}
