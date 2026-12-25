<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Utgående HTTP för Zapier-röret och Einstein-webhooken.
 * real anropar flow_isolation_http_get, samma väg som tidigare.
 * off och test gör inget nätanrop.
 * Demon, FLOW_ISOLATION, FLOW_TEST och tester kan inte välja real.
 * En injicerad port under lås måste vara klassen av eller test.
 * Live vägrar själv om låset är på, så new FlowWebhookHttpLive() inte når nätet.
 */

interface FlowWebhookHttp
{
    public function mode(): string;

    /** @param resource|null $context */
    public function fetch(string $url, bool $useIncludePath, $context, string $channel): string|false;
}

/**
 * Svarshuvudena finns bara hos den som anropar file_get_contents.
 * Porten lämnar statusraden här så flow_einstein_webhook_exchange kan läsa den.
 *
 * @param list<string>|null $headers
 */
function flow_webhook_http_publish_headers(?array $headers): void
{
    if (is_array($headers) && isset($headers[0]) && is_string($headers[0]) && $headers[0] !== '') {
        $GLOBALS['_FLOW_WEBHOOK_HTTP_RESPONSE_HEADERS'] = array_values($headers);

        return;
    }
    unset($GLOBALS['_FLOW_WEBHOOK_HTTP_RESPONSE_HEADERS']);
}

final class FlowWebhookHttpOff implements FlowWebhookHttp
{
    public function mode(): string
    {
        return 'off';
    }

    public function fetch(string $url, bool $useIncludePath, $context, string $channel): string|false
    {
        unset($url, $useIncludePath, $context, $channel);
        flow_webhook_http_publish_headers(null);

        return false;
    }
}

final class FlowWebhookHttpTest implements FlowWebhookHttp
{
    public function mode(): string
    {
        return 'test';
    }

    public function fetch(string $url, bool $useIncludePath, $context, string $channel): string|false
    {
        unset($useIncludePath, $context);
        $log = $GLOBALS['_FLOW_WEBHOOK_HTTP_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = ['url' => $url, 'channel' => $channel];
        $GLOBALS['_FLOW_WEBHOOK_HTTP_LOG'] = $log;
        $scripted = $GLOBALS['_FLOW_WEBHOOK_HTTP_BODY'] ?? null;
        $status = $GLOBALS['_FLOW_WEBHOOK_HTTP_STATUS'] ?? null;
        if (is_int($status) || (is_string($status) && is_numeric($status))) {
            $code = (int) $status;
        } else {
            $code = is_string($scripted) ? 200 : 0;
        }
        flow_webhook_http_publish_headers($code >= 100 && $code <= 599 ? ['HTTP/1.1 ' . $code . ' OK'] : null);

        return is_string($scripted) ? $scripted : false;
    }
}

final class FlowWebhookHttpLive implements FlowWebhookHttp
{
    public function mode(): string
    {
        return 'real';
    }

    public function fetch(string $url, bool $useIncludePath, $context, string $channel): string|false
    {
        if (flow_webhook_http_locked()) {
            unset($url, $useIncludePath, $context, $channel);
            flow_webhook_http_publish_headers(null);

            return false;
        }
        $headers = [];
        $saw = null;
        $raw = flow_isolation_http_get($url, $useIncludePath, $context, $channel, $saw, $headers);
        flow_webhook_http_publish_headers($headers);

        return $raw;
    }
}

function flow_webhook_normalize_path(string $path): string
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

function flow_webhook_entry_script_is_test(string $path): bool
{
    if ($path === '') {
        return false;
    }
    if (!function_exists('flow_integration_script_is_test')) {
        return preg_match('#(?:^|/)tests/[^/]+_test\.php$#', flow_webhook_normalize_path($path)) === 1;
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

function flow_webhook_path_under_tests(string $path): bool
{
    $path = flow_webhook_normalize_path($path);

    return $path !== '' && preg_match('#(?:^|/)tests(?:/|$)#', $path) === 1;
}

function flow_webhook_env_present(string $name): bool
{
    $value = getenv($name);

    return is_string($value) && trim($value) !== '';
}

/** FLOW_TEST och de FLOW_TEST_*-markörer testköraren och php -S-barn redan sätter. */
function flow_webhook_test_marker_set(): bool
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
    } elseif (flow_webhook_env_present('FLOW_TEST')
        || flow_webhook_env_present('FLOW_TEST_TEMP_SQLITE')
        || flow_webhook_env_present('FLOW_TEST_ROUTER')
        || flow_webhook_env_present('FLOW_TEST_DATA')
        || flow_webhook_env_present('FLOW_TEST_DIR')) {
        return true;
    }
    $prepend = ini_get('auto_prepend_file');

    return is_string($prepend) && flow_webhook_path_under_tests($prepend);
}

function flow_webhook_argv_is_test(): bool
{
    $argv = $_SERVER['argv'] ?? null;
    if (!is_array($argv)) {
        return false;
    }
    foreach ($argv as $arg) {
        if (is_string($arg) && flow_webhook_entry_script_is_test($arg)) {
            return true;
        }
    }

    return false;
}

/** php -S som startats från tests/, eller som barn till ett testskript. */
function flow_webhook_cli_server_under_tests(): bool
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
        if (flow_webhook_entry_script_is_test($path) || flow_webhook_path_under_tests($path)) {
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

function flow_webhook_http_locked(): bool
{
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return true;
    }
    if (getenv('FLOW_ISOLATION') === '1') {
        return true;
    }
    if (flow_webhook_env_present('FLOW_ISOLATION')) {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    if (function_exists('flow_integration_script_is_test') && flow_integration_script_is_test()) {
        return true;
    }
    if (flow_webhook_entry_script_is_test((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
        return true;
    }
    if (flow_webhook_test_marker_set() || flow_webhook_argv_is_test() || flow_webhook_cli_server_under_tests()) {
        return true;
    }

    return false;
}

function flow_webhook_http_is_safe(FlowWebhookHttp $port): bool
{
    $class = $port::class;

    return $class === FlowWebhookHttpOff::class || $class === FlowWebhookHttpTest::class;
}

function flow_webhook_http_mode(): string
{
    $forced = $GLOBALS['_FLOW_WEBHOOK_HTTP_MODE'] ?? null;
    if (is_string($forced)) {
        $forced = strtolower(trim($forced));
        if (in_array($forced, ['real', 'off', 'test'], true)) {
            if ($forced === 'real' && flow_webhook_http_locked()) {
                return 'off';
            }

            return $forced;
        }
    }
    $env = getenv('FLOW_WEBHOOK_HTTP');
    if (is_string($env) && $env !== '') {
        $env = strtolower(trim($env));
        if (in_array($env, ['real', 'off', 'test'], true)) {
            if ($env === 'real' && flow_webhook_http_locked()) {
                return 'off';
            }

            return $env;
        }
    }
    if (flow_webhook_http_locked()) {
        return 'off';
    }

    return 'real';
}

function flow_webhook_http(): FlowWebhookHttp
{
    $injected = $GLOBALS['_FLOW_WEBHOOK_HTTP'] ?? null;
    if ($injected instanceof FlowWebhookHttp) {
        if (flow_webhook_http_locked() && !flow_webhook_http_is_safe($injected)) {
            return new FlowWebhookHttpOff();
        }

        return $injected;
    }
    $mode = flow_webhook_http_mode();
    if ($mode === 'test') {
        return new FlowWebhookHttpTest();
    }
    if ($mode === 'off') {
        return new FlowWebhookHttpOff();
    }

    return new FlowWebhookHttpLive();
}
