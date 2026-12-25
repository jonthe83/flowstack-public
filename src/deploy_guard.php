<?php

declare(strict_types=1);

/**
 * Underhållsflagga och fatal-logg. Ingen hemlighet, ingen shield.
 *
 * Deploy skriver private/deploying.flag (unix-tid). Tom fil = av.
 * Yngre än 3 minuter = 503. Äldre än så ignoreras, så en avbruten
 * deploy låser inte sajten. Flaggan raderas aldrig här.
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    $flowDeployGuardScript = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $flowDeployGuardSelf = realpath(__FILE__);
    if ($flowDeployGuardScript !== false && $flowDeployGuardSelf !== false && $flowDeployGuardScript === $flowDeployGuardSelf) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo "Forbidden\n";
        exit;
    }
}

function flow_deploy_flag_ttl(): int
{
    return 180;
}

/** @return list<string> */
function flow_deploy_flag_paths(): array
{
    $root = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__);
    $paths = [$root . '/private/deploying.flag'];
    $sibling = dirname($root) . '/private/deploying.flag';
    if ($sibling !== $paths[0]) {
        $paths[] = $sibling;
    }

    return $paths;
}

function flow_deploy_flag_is_fresh(string $path, int $now): bool
{
    clearstatcache(true, $path);
    if (!is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw)) {
        return false;
    }
    $text = trim($raw);
    if ($text === '' || preg_match('/^\d{1,12}$/', $text) !== 1) {
        return false;
    }
    $ts = (int) $text;
    if ($ts < 1000000000) {
        return false;
    }
    $age = $now - $ts;

    return $age >= -30 && $age < flow_deploy_flag_ttl();
}

function flow_deploy_request_is_filer(): bool
{
    if (!empty($GLOBALS['_FLOW_FILER'])) {
        return true;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? ''));

    return strtolower(basename($script)) === 'filer.php';
}

function flow_deploy_guard_handles_request(): bool
{
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
        return true;
    }

    return isset($_SERVER['REQUEST_METHOD']) && trim((string) $_SERVER['REQUEST_METHOD']) !== '';
}

function flow_deploy_maintenance_active(?int $now = null): bool
{
    if (!flow_deploy_guard_handles_request() || flow_deploy_request_is_filer()) {
        return false;
    }
    $now = $now ?? time();
    foreach (flow_deploy_flag_paths() as $path) {
        if (flow_deploy_flag_is_fresh($path, $now)) {
            return true;
        }
    }

    return false;
}

function flow_deploy_maintenance_wants_json(): bool
{
    $script = strtolower(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['SCRIPT_FILENAME'] ?? '')));
    $uri = strtolower((string) ($_SERVER['REQUEST_URI'] ?? ''));
    // Sparknappar (fetch/XHR) ber om JSON och kan inte läsa en textsida: de visade «Svaret gick inte att läsa (503)».
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'))) {
        return true;
    }
    foreach (['hook', 'omtago', 'kalkyl', '/api/'] as $needle) {
        if (str_contains($script, $needle) || str_contains($uri, $needle)) {
            return true;
        }
    }

    return false;
}

function flow_deploy_maintenance_respond(): void
{
    if (!flow_deploy_maintenance_active()) {
        return;
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 30');
        header('Cache-Control: no-store');
        if (flow_deploy_maintenance_wants_json()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Underhåll. Försök igen.'], JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo "Underhåll. Försök igen.\n";
        }
    }
    exit;
}

function flow_fatal_redact(string $text): string
{
    $text = preg_replace('/(?<!\d)(?:\d{6}|\d{8})[-+]?\d{4}(?!\d)/', '[pnr]', $text) ?? $text;
    $text = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[mejl]', $text) ?? $text;
    $text = preg_replace('/(Bearer\s+)\S+/i', '$1[secret]', $text) ?? $text;
    $text = preg_replace('/((?:password|passwd|secret|token|api[_-]?key|authorization|campaign)\s*[=:]\s*)\S+/i', '$1[secret]', $text) ?? $text;
    $text = preg_replace('/\b[A-Za-z0-9+\/=_-]{24,}\b/', '[secret]', $text) ?? $text;
    if (strlen($text) > 500) {
        $text = substr($text, 0, 500);
    }

    return $text;
}

function flow_php_log_errors_on(): bool
{
    $value = strtolower(trim((string) ini_get('log_errors')));

    return $value !== '' && $value !== '0' && $value !== 'off' && $value !== 'false' && $value !== 'no';
}

/**
 * Jobb, steg och offertmarkeringar (bara små ordsträngar, aldrig id/adress) till fatal-raden,
 * så en tidsgräns visar vilket jobb och steg som tog tid. Tomt om inget är satt.
 */
function flow_fatal_job_suffix(): string
{
    $ok = static fn (mixed $v): bool => is_string($v) && preg_match('/^[a-z_0-9:.\-]{1,40}$/', $v) === 1;
    $parts = [];
    $run = $GLOBALS['_FLOW_TICK_RUN'] ?? null;
    if (is_array($run) && empty($run['closed'])) {
        if ($ok($run['job'] ?? null)) {
            $parts[] = 'jobb=' . $run['job'];
        }
        if ($ok($run['step'] ?? null)) {
            $parts[] = 'steg=' . $run['step'];
        }
    }
    $drain = $GLOBALS['_FLOW_QUOTE_DRAIN_STEP'] ?? null;
    if ($ok($drain)) {
        $parts[] = 'drain=' . $drain;
    }
    $marks = $GLOBALS['_FLOW_QUOTE_DRAIN_MARKS'] ?? null;
    if (is_array($marks) && $marks !== []) {
        $m = [];
        foreach ($marks as $stage => $ms) {
            if ($ok($stage) && (is_int($ms) || is_float($ms))) {
                $m[] = $stage . '=' . max(0, (int) $ms);
            }
        }
        if ($m !== []) {
            $parts[] = 'marks=' . substr(implode(',', $m), 0, 80);
        }
    }

    return $parts === [] ? '' : ' [' . implode(' ', $parts) . ']';
}

function flow_log_php_fatal(): void
{
    if (function_exists('flow_fatal_memory_release')) {
        flow_fatal_memory_release(); // minnesfel: plats för loggningen nedan
    }
    $err = error_get_last();
    if (!is_array($err)) {
        return;
    }
    $type = (int) ($err['type'] ?? 0);
    if (!in_array($type, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    $message = flow_fatal_redact((string) ($err['message'] ?? ''));
    $file = (string) ($err['file'] ?? '');
    $root = defined('FLOW_ROOT') ? FLOW_ROOT : dirname(__DIR__);
    if ($file !== '' && str_starts_with($file, $root)) {
        $file = ltrim(substr($file, strlen($root)), '/');
    } else {
        $file = basename(str_replace('\\', '/', $file));
    }
    $line = (int) ($err['line'] ?? 0);
    $text = 'PHP fatal: ' . $message;
    if ($file !== '') {
        $text .= ' @ ' . $file . ':' . $line;
    }
    try {
        $suffix = flow_fatal_job_suffix();
    } catch (Throwable) {
        $suffix = ''; // shutdown-loggen får aldrig tystas av suffixet
    }
    // PHP har redan skrivit fatalen när log_errors är på. Varningar och notices ska fortsätta dit.
    if (!flow_php_log_errors_on()) {
        @error_log($text . $suffix);
    }
    // Dessutom i appens fellogg, så att en 500 syns under Fel och buggar.
    if (function_exists('flow_log_app_error')) {
        try {
            // Fingeravtrycket bygger på raden utan suffix (marks växlar), så dedupe-fönstret på 300 s håller.
            flow_log_app_error('php_fatal', $text . $suffix, [
                'no_webhook' => true,
                'dedupe_seconds' => 300,
                'fingerprint' => hash('sha256', 'php_fatal|' . $text),
            ]);
            // Märker att just den här fatalen redan är loggad (röd php_fatal); ticken hoppar då över sin gula dubblett.
            $GLOBALS['_FLOW_PHP_FATAL_LOGGED'] = $type . '|' . (string) ($err['message'] ?? '') . '|' . (string) ($err['file'] ?? '') . '|' . $line;
        } catch (Throwable) {
        }
    }
}

function flow_deploy_guard(): void
{
    static $armed = false;
    if ($armed) {
        return;
    }
    $armed = true;
    register_shutdown_function('flow_log_php_fatal');
    flow_deploy_maintenance_respond();
}

/**
 * deploy.flag_status: bara om root/private/deploying.flag finns och dess mtime.
 * Filens innehåll läses inte och lämnar aldrig svaret.
 *
 * @return array{ok:bool,exists:bool,mtime:?int,mtime_iso:?string}
 */
function flow_deploy_flag_status(?string $path = null): array
{
    $path ??= flow_deploy_flag_paths()[0];
    clearstatcache(true, $path);
    $exists = is_file($path);
    $mtime = $exists ? @filemtime($path) : false;
    $mtime = is_int($mtime) ? $mtime : null;

    return [
        'ok' => true,
        'exists' => $exists,
        'mtime' => $mtime,
        'mtime_iso' => $mtime !== null ? gmdate('c', $mtime) : null,
    ];
}

/**
 * Hook-ingång. Samma tokenkontroll som övriga hooks (flow_inkorg_hook_authorized).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_deploy_flag_status_dispatch(array $input = []): array
{
    unset($input);
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }

    return flow_deploy_flag_status() + ['status' => 200];
}
