<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * HTTP-porten för adressutvinning och Lantmäteriets reservanrop.
 * Av i demon, i tester, när FLOW_ISOLATION är satt och när isoleringen är aktiv.
 * Uttryckligt live nedgraderas till av i de lägena, samma regel som SMS-porten.
 * Uttryckligt test och off gäller även då. I drift slår live på anropet.
 */
function flow_address_normalize_path(string $path): string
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

function flow_address_entry_script_is_test(string $path): bool
{
    if ($path === '') {
        return false;
    }
    if (!function_exists('flow_integration_script_is_test')) {
        return preg_match('#(?:^|/)tests/[^/]+_test\.php$#', flow_address_normalize_path($path)) === 1;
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

function flow_address_path_under_tests(string $path): bool
{
    $path = flow_address_normalize_path($path);

    return $path !== '' && preg_match('#(?:^|/)tests(?:/|$)#', $path) === 1;
}

function flow_address_env_present(string $name): bool
{
    $value = getenv($name);

    return is_string($value) && trim($value) !== '';
}

function flow_address_test_marker_set(): bool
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
    } elseif (flow_address_env_present('FLOW_TEST')
        || flow_address_env_present('FLOW_TEST_TEMP_SQLITE')
        || flow_address_env_present('FLOW_TEST_ROUTER')
        || flow_address_env_present('FLOW_TEST_DATA')
        || flow_address_env_present('FLOW_TEST_DIR')) {
        return true;
    }
    $prepend = ini_get('auto_prepend_file');

    return is_string($prepend) && flow_address_path_under_tests($prepend);
}

function flow_address_argv_is_test(): bool
{
    $argv = $_SERVER['argv'] ?? null;
    if (!is_array($argv)) {
        return false;
    }
    foreach ($argv as $arg) {
        if (is_string($arg) && flow_address_entry_script_is_test($arg)) {
            return true;
        }
    }

    return false;
}

function flow_address_cli_server_under_tests(): bool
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
        if (flow_address_entry_script_is_test($path) || flow_address_path_under_tests($path)) {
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

function flow_address_http_locked(): bool
{
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return true;
    }
    if (flow_address_env_present('FLOW_ISOLATION')) {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    if (function_exists('flow_integration_script_is_test') && flow_integration_script_is_test()) {
        return true;
    }
    if (flow_address_entry_script_is_test((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
        return true;
    }
    if (flow_address_test_marker_set() || flow_address_argv_is_test() || flow_address_cli_server_under_tests()) {
        return true;
    }

    return false;
}

function flow_address_http_enabled(): bool
{
    if (flow_address_http_locked()) {
        return false;
    }
    $forced = $GLOBALS['_FLOW_ADDRESS_HTTP'] ?? null;
    if ($forced === 'live') {
        return true;
    }
    if ($forced === 'off' || $forced === 'test') {
        return false;
    }
    $mode = getenv('FLOW_ADDRESS_INTEGRATION');
    if ($mode === 'off' || $mode === 'test') {
        return false;
    }

    return true;
}
