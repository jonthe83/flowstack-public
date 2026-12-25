<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('schedule');
}

/**
 * Cron anropar med GET var 5:e minut. Formuläret kan bara sätta en URL,
 * så ?token= måste fungera. Samma anrop tar också POST (Authorization,
 * X-Webhook-Token eller body).
 *
 * Token är bara privat/flow_tick_token (repo-secret FLOW_TICK_TOKEN).
 * Inte hookens token och inte webbshopens nyckel. sms-cron.php har sin
 * egen token och skickar fortfarande bokningsnotiser.
 *
 * Svaret är JSON: ok, ms och count per deljobb. Inga namn, adresser eller token.
 */


$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
$flowTickSelf = realpath(__FILE__);
$flowTickScript = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($flowTickSelf !== false && $flowTickSelf === $flowTickScript) {
    $GLOBALS['_FLOW_PDO_BACKGROUND'] = true;
}
require __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/tick.php';
// Ingen automatisk request-rad: tick.php saknar p, så den hette «p=reminders» (_FLOW_TICK är avsatt före shutdown-loggen). Ticken loggar själv som p=tick, se flow_tick_log_slow.
$GLOBALS['_FLOW_TIMING_LOG_DONE'] = true;
flow_background_reject_cron();

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');

if (!$isCli && !flow_cron_http_gate(static function (): bool {
    return flow_tick_token_ok();
})) {
    exit;
}

/**
 * En egen rad «långsam request N ms p=tick» när hela ticken är över tröskeln. Noten har bara jobbnamn och ms för de
 * fem långsammaste jobben (ur 'jobs') och, med flera kunder, den långsammaste kundens id (heltal) och ms.
 *
 * @param array<string, mixed> $result
 */
function flow_tick_log_slow(array $result, float $started): void
{
    try {
        $ms = (int) ($result['ms'] ?? 0);
        if ($ms <= 0) {
            $ms = (int) round((microtime(true) - $started) * 1000);
        }
        if ($ms < flow_timing_total_threshold_ms() || !function_exists('flow_log_slow_request')) {
            return;
        }
        $jobs = [];
        foreach ((array) ($result['jobs'] ?? []) as $name => $job) {
            $name = preg_replace('/[^a-z0-9_-]/i', '', (string) $name) ?? '';
            if ($name !== '' && is_array($job) && isset($job['ms'])) {
                $jobs[$name] = (int) $job['ms'];
            }
        }
        arsort($jobs);
        $bits = [];
        foreach (array_slice($jobs, 0, 5, true) as $name => $jobMs) {
            $bits[] = $name . ':' . $jobMs;
        }
        $note = $bits === [] ? '' : 'jobs=' . implode(',', $bits);
        $steps = flow_tick_inkorg_steps_note();
        if ($steps !== '') {
            $note = trim($note . ' ' . $steps);
        }
        $omsSteps = function_exists('flow_omsattning_steps_note') ? flow_omsattning_steps_note() : '';
        if ($omsSteps !== '') {
            $note = trim($note . ' ' . $omsSteps);
        }
        $slowTenant = null;
        foreach ((array) ($result['tenants'] ?? []) as $id => $row) {
            $tenantMs = is_array($row) ? (int) ($row['ms'] ?? 0) : 0;
            if (is_numeric($id) && ($slowTenant === null || $tenantMs > $slowTenant[1])) {
                $slowTenant = [(int) $id, $tenantMs];
            }
        }
        if ($slowTenant !== null) {
            $note = trim($note . ' kund=' . $slowTenant[0] . ':' . $slowTenant[1]);
        }
        flow_log_slow_request('total', 'tick', $ms, $note);
    } catch (Throwable) {
    }
}

$flowTickStarted = microtime(true);
try {
    $result = flow_tick_run();
    if (!$isCli) {
        flow_tick_log_slow($result, $flowTickStarted);
    }
    $out = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($out === false) {
        $out = '{"ok":false,"error":"fel"}';
    }
    if ($isCli) {
        fwrite(STDOUT, $out . PHP_EOL);
        exit(!empty($result['ok']) ? 0 : 1);
    }
    if (!empty($result['error']) && ($result['error'] ?? '') === 'las' && empty($result['busy'])) {
        http_response_code(503);
    }
    echo $out;
} catch (Throwable $e) {
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('tick', $e::class);
    }
    if ($isCli) {
        fwrite(STDERR, "fel\n");
        exit(1);
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Något gick fel.'], JSON_INVALID_UTF8_SUBSTITUTE);
}
