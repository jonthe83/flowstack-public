<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SureSMS som utbytbar transport.
 * real anropar den befintliga flow_sms_send-vägen.
 * off och test gör inget nätanrop.
 * Demon, FLOW_ISOLATION, FLOW_TEST och tester kan inte välja real.
 * Uttryckligt test eller off gäller fortfarande. Allt annat blir off.
 */

interface FlowSmsCarrier
{
    public function mode(): string;

    /**
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    public function send(string $to, string $text, ?string $company, ?string $from, array $opts): array;
}

final class FlowSmsCarrierOff implements FlowSmsCarrier
{
    public function mode(): string
    {
        return 'off';
    }

    public function send(string $to, string $text, ?string $company, ?string $from, array $opts): array
    {
        unset($to, $text, $company, $from, $opts);

        return ['ok' => false, 'error' => 'SureSMS är av.', 'skipped' => true, 'reason' => 'off', 'sent' => 0];
    }
}

final class FlowSmsCarrierTest implements FlowSmsCarrier
{
    public function mode(): string
    {
        return 'test';
    }

    public function send(string $to, string $text, ?string $company, ?string $from, array $opts): array
    {
        $log = $GLOBALS['_FLOW_SMS_CARRIER_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = [
            'to' => $to,
            'text' => $text,
            'company' => $company,
            'from' => $from,
            'opts' => $opts,
        ];
        $GLOBALS['_FLOW_SMS_CARRIER_LOG'] = $log;

        return ['ok' => true, 'error' => null, 'id' => 'test', 'test' => true, 'sent' => 0];
    }
}

final class FlowSmsCarrierLive implements FlowSmsCarrier
{
    public function mode(): string
    {
        return 'real';
    }

    public function send(string $to, string $text, ?string $company, ?string $from, array $opts): array
    {
        if (!function_exists('flow_sms_send')) {
            return ['ok' => false, 'error' => 'SureSMS är av.', 'skipped' => true, 'reason' => 'off', 'sent' => 0];
        }

        return flow_sms_send($to, $text, $company, $from, $opts);
    }
}

function flow_sms_normalize_path(string $path): string
{
    $path = str_replace('\\', '/', trim($path));
    if ($path !== '' && !str_starts_with($path, '/')) {
        $cwd = str_replace('\\', '/', (string) getcwd());
        if ($cwd !== '') {
            $path = rtrim($cwd, '/') . '/' . $path;
        }
    }

    return $path;
}

/** Samma startskript som integrationsportarna. Fallbacken är samma mönster. */
function flow_sms_entry_script_is_test(string $path): bool
{
    if ($path === '') {
        return false;
    }
    if (!function_exists('flow_integration_script_is_test')) {
        return preg_match('#(?:^|/)tests/[^/]+_test\.php$#', flow_sms_normalize_path($path)) === 1;
    }
    $saved = $_SERVER['SCRIPT_FILENAME'] ?? null;
    $_SERVER['SCRIPT_FILENAME'] = $path;
    try {
        return flow_integration_script_is_test();
    } finally {
        if ($saved === null) {
            unset($_SERVER['SCRIPT_FILENAME']);
        } else {
            $_SERVER['SCRIPT_FILENAME'] = $saved;
        }
    }
}

function flow_sms_path_under_tests(string $path): bool
{
    $path = flow_sms_normalize_path($path);

    return $path !== '' && preg_match('#(?:^|/)tests(?:/|$)#', $path) === 1;
}

function flow_sms_env_present(string $name): bool
{
    $value = getenv($name);

    return is_string($value) && trim($value) !== '';
}

/** FLOW_TEST och de FLOW_TEST_*-markörer testköraren och php -S-barn redan sätter. */
function flow_sms_test_marker_set(): bool
{
    $env = getenv();
    if (is_array($env)) {
        foreach ($env as $name => $value) {
            if (!is_string($name) || preg_match('/^FLOW_TEST(?:_|$)/', $name) !== 1) {
                continue;
            }
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
    } elseif (flow_sms_env_present('FLOW_TEST')
        || flow_sms_env_present('FLOW_TEST_TEMP_SQLITE')
        || flow_sms_env_present('FLOW_TEST_ROUTER')
        || flow_sms_env_present('FLOW_TEST_DATA')
        || flow_sms_env_present('FLOW_TEST_DIR')) {
        return true;
    }
    $prepend = ini_get('auto_prepend_file');

    return is_string($prepend) && flow_sms_path_under_tests($prepend);
}

function flow_sms_argv_is_test(): bool
{
    $argv = $_SERVER['argv'] ?? null;
    if (!is_array($argv)) {
        return false;
    }
    foreach ($argv as $arg) {
        if (is_string($arg) && flow_sms_entry_script_is_test($arg)) {
            return true;
        }
    }

    return false;
}

/** php -S som startats från tests/, eller som barn till ett testskript. */
function flow_sms_cli_server_under_tests(): bool
{
    if (PHP_SAPI !== 'cli-server') {
        return false;
    }
    $paths = [
        (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''),
        (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
        (string) getcwd(),
    ];
    $argv = $_SERVER['argv'] ?? null;
    if (is_array($argv)) {
        foreach ($argv as $arg) {
            if (is_string($arg)) {
                $paths[] = $arg;
            }
        }
    }
    foreach ($paths as $path) {
        if (flow_sms_entry_script_is_test($path) || flow_sms_path_under_tests($path)) {
            return true;
        }
    }
    $ppid = 0;
    $status = @file_get_contents('/proc/self/status');
    if (is_string($status) && preg_match('/^PPid:\s*(\d+)/m', $status, $match) === 1) {
        $ppid = (int) $match[1];
    }
    if ($ppid <= 1) {
        return false;
    }
    $cmdline = @file_get_contents('/proc/' . $ppid . '/cmdline');
    if (!is_string($cmdline) || $cmdline === '') {
        return false;
    }
    $cmdline = str_replace("\0", ' ', str_replace('\\', '/', $cmdline));

    return preg_match('#(?:^|[\\s/])tests/[^/\\s]+_test\\.php(?:\\s|$)#', $cmdline) === 1;
}

function flow_sms_carrier_locked(): bool
{
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return true;
    }
    if (flow_sms_env_present('FLOW_ISOLATION')) {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    if (function_exists('flow_integration_script_is_test') && flow_integration_script_is_test()) {
        return true;
    }
    if (flow_sms_entry_script_is_test((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
        return true;
    }
    if (flow_sms_test_marker_set() || flow_sms_argv_is_test() || flow_sms_cli_server_under_tests()) {
        return true;
    }

    return false;
}

function flow_sms_carrier_is_safe(FlowSmsCarrier $carrier): bool
{
    $class = $carrier::class;

    return $class === FlowSmsCarrierOff::class || $class === FlowSmsCarrierTest::class;
}

function flow_sms_carrier_mode(): string
{
    $forced = $GLOBALS['_FLOW_SMS_CARRIER_MODE'] ?? null;
    if (is_string($forced)) {
        $forced = strtolower(trim($forced));
        if (in_array($forced, ['real', 'off', 'test'], true)) {
            if ($forced === 'real' && flow_sms_carrier_locked()) {
                return 'off';
            }

            return $forced;
        }
    }
    $env = getenv('FLOW_SMS_CARRIER');
    if (is_string($env) && $env !== '') {
        $env = strtolower(trim($env));
        if (in_array($env, ['real', 'off', 'test'], true)) {
            if ($env === 'real' && flow_sms_carrier_locked()) {
                return 'off';
            }

            return $env;
        }
    }
    if (flow_sms_carrier_locked()) {
        return 'off';
    }

    return 'real';
}

function flow_sms_carrier(): FlowSmsCarrier
{
    $set = $GLOBALS['_FLOW_SMS_CARRIER'] ?? null;
    if ($set instanceof FlowSmsCarrier) {
        if (flow_sms_carrier_locked() && !flow_sms_carrier_is_safe($set)) {
            return new FlowSmsCarrierOff();
        }

        return $set;
    }
    $mode = flow_sms_carrier_mode();
    if ($mode === 'test') {
        return new FlowSmsCarrierTest();
    }
    if ($mode === 'off') {
        return new FlowSmsCarrierOff();
    }

    return new FlowSmsCarrierLive();
}
