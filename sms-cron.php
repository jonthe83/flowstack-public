<?php

declare(strict_types=1);

if (getenv('FLOW_ISOLATION') === '1') {
    require_once __DIR__ . '/src/isolation.php';
    flow_isolation_guard_entry('schedule');
}

/**
 * Hosting cron entrypoint for calendar SMS + email.
 * Cron kan ofta bara GET, så ?token= fungerar. POST (Authorization,
 * X-Webhook-Token eller body) fungerar också.
 * CLI behöver ingen token. Token är suresms tick_token, inte tick.php:s
 * fil och inte webbshopens nyckel. Värdet loggas inte och ekas inte.
 */


$GLOBALS['FLOW_NO_SESSION'] = true;
$GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
$flowCronSelf = realpath(__FILE__);
$flowCronScript = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($flowCronSelf !== false && $flowCronSelf === $flowCronScript) {
    $GLOBALS['_FLOW_PDO_BACKGROUND'] = true;
}
require __DIR__ . '/src/bootstrap.php';
// Samma zon som flow_boot_session; utan den räknas SMS-fönstret i PHP:s standardzon.
date_default_timezone_set((string) (flow_config()['timezone'] ?? '') ?: FLOW_TZ);
flow_background_reject_cron();

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');

if (!$isCli && !flow_cron_http_gate(static function (): bool {
    return flow_sms_cron_token_ok();
})) {
    exit;
}

if (function_exists('flow_job_overlap_acquire') && !flow_job_overlap_acquire(2000)) {
    $busy = json_encode(['ok' => true, 'busy' => 1, 'sent' => 0, 'sent_email' => 0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($isCli) {
        fwrite(STDOUT, $busy . PHP_EOL);
        exit(0);
    }
    echo $busy;
    exit;
}

try {
    $tenants = flow_sms_cron_tenant_ids();
    $result = $tenants === null ? flow_sms_cron_tick(flow_store()) : flow_sms_cron_tenants($tenants);
    $out = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($isCli) {
        fwrite(STDOUT, $out . PHP_EOL);
        exit(!empty($result['ok']) ? 0 : 1);
    }
    echo $out;
} catch (Throwable $e) {
    if ($isCli) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(1);
    }
    $busy = $e instanceof FlowDbBusyException;
    http_response_code($busy ? 503 : 500);
    if ($busy && !headers_sent()) {
        header('Retry-After: 3');
    }
    echo json_encode([
        'ok' => false,
        'error' => $busy ? 'Databasen är upptagen. Försök igen om en stund.' : 'Något gick fel.',
        'busy' => $busy ? 1 : 0,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} finally {
    if (function_exists('flow_job_overlap_release')) {
        flow_job_overlap_release();
    }
}

/** Fas 6: null = dagens väg (en kund). Annars de aktiva kunderna (src/tenant_cron.php). */
function flow_sms_cron_tenant_ids(): ?array
{
    require_once __DIR__ . '/src/tenant_cron.php';

    return flow_cron_tenant_ids();
}

/**
 * Fas 6: sms-cron för varje aktiv kund. Flow (tenant 1) först med hela budgeten, sedan övriga kunder med det som
 * återstår (flow_cron_tenants_run). Kund ≠ 1 kör bara spärrens drain (flow_sms_cron_tick). Svaret är flows som förut,
 * plus `tenants` per kund. En annan kund som kastar stoppar inte de andra; flows fel kastas vidare.
 *
 * @param list<int> $ids
 * @return array<string, mixed>
 */
function flow_sms_cron_tenants(array $ids): array
{
    $started = microtime(true);
    $results = flow_cron_tenants_run('sms-cron', $ids, $started + FLOW_SMS_CRON_BUDGET_SEC, static function (int $id, float $deadline): array {
        unset($id, $deadline);

        return flow_sms_cron_tick(flow_store());
    });
    $out = $results[1] ?? ['ok' => true, 'sent' => 0, 'sent_email' => 0];
    unset($out['_cron_ms']);
    $out['tenants'] = flow_cron_tenants_summary($results);

    return $out;
}

/** Egen cron-token (suresms tick_token). GET ?token= och POST. Inte tick.php:s fil. */
function flow_sms_cron_token_ok(): bool
{
    $expected = trim((string) (flow_suresms_config()['tick_token'] ?? ''));

    return flow_cron_token_matches($expected);
}

function flow_sms_cron_tick(FlowStore $store): array
{
    if (function_exists('flow_isolation_active') && flow_isolation_active() && !flow_isolation_schedules_enabled()) {
        return ['ok' => false, 'isolation' => true, 'schedules' => false, 'sent' => 0, 'sent_email' => 0];
    }
    if (flow_tenant_param() !== 1) {
        return flow_sms_cron_tenant_guard();
    }
    $stub = $GLOBALS['_FLOW_SMS_CRON_TICK'] ?? null;
    if ($stub instanceof Closure) {
        $result = $stub($store);
        if (!is_array($result)) {
            $result = ['ok' => false];
        }
        if (function_exists('send_guard_drain')) {
            try {
                $drain = send_guard_drain(['exclude_booking' => false]);
                $result['send_guard'] = [
                    'ran' => !empty($drain['ran']),
                    'sent' => (int) ($drain['sent'] ?? 0),
                ];
            } catch (Throwable) {
            }
        }
        return $result;
    }
    return flow_sms_tick($store);
}

/**
 * Fas 6: sms-cron för kund ≠ 1 (loopen eller --tenant=N). Bokningar, notiser, sms_sent, Filial och externa jobb är inte
 * per kund än, så bara spärrens kö (send_queue, per kund) töms.
 *
 * @return array<string, mixed>
 */
function flow_sms_cron_tenant_guard(): array
{
    $out = ['ok' => true, 'sent' => 0, 'sent_email' => 0, 'skipped' => 'ej_per_kund'];
    if (function_exists('send_guard_drain')) {
        $drain = send_guard_drain(['exclude_booking' => false]);
        $out['send_guard'] = ['ran' => !empty($drain['ran']), 'sent' => (int) ($drain['sent'] ?? 0)];
    }

    return $out;
}
