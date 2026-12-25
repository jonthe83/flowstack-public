<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/contract.php';

/**
 * HTTP för kampanjdrivern. Befintliga Graph-anrop (flow_graph_http) rörs inte.
 * CLI skickar inte ut på nätet. FLOW_BLOCK_LIVE_MAIL stänger av även på webben.
 * Tester sätter FLOW_UTSKICK_HTTP. Svaret bär status och rubriker, inklusive Retry-After.
 * Tillåtna värdar är en fast lista. app.example.com går aldrig ut.
 *
 * @param list<string> $headers
 * @return array{code:int, headers:array<string,string>, body:string, blocked?:bool, sent?:bool}
 */
function flow_utskick_http_request(string $method, string $url, array $headers, string $body, string $channel = 'utskick'): array
{
    $fn = $GLOBALS['FLOW_UTSKICK_HTTP'] ?? null;
    if (is_callable($fn)) {
        $out = $fn($method, $url, $headers, $body);
        return is_array($out) ? $out + ['code' => 0, 'headers' => [], 'body' => ''] : ['code' => 0, 'headers' => [], 'body' => '', 'blocked' => true];
    }
    // Testkrok ovan får simulera HTTP. Riktiga anrop stannar i isolering, test och demo.
    if (function_exists('flow_integration_locked') && flow_integration_locked()) {
        return ['code' => 0, 'headers' => [], 'body' => '', 'blocked' => true];
    }
    // Kanalen 'ses' (Instack-svar) släpps i den öppna demon bara med passet från flow_ses_outbound_send. Kampanjen är 'utskick'.
    if (flow_utskick_live_mail_blocked() || !flow_utskick_http_host_ok($url)) {
        return ['code' => 0, 'headers' => [], 'body' => '', 'blocked' => true];
    }
    $GLOBALS['FLOW_UTSKICK_HTTP_CALLS'] = (int) ($GLOBALS['FLOW_UTSKICK_HTTP_CALLS'] ?? 0) + 1;
    if (!function_exists('curl_init')) {
        return ['code' => 0, 'headers' => [], 'body' => '', 'blocked' => true];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['code' => 0, 'headers' => [], 'body' => ''];
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body,
    ]);
    // Anslutningen ligger kvar: anroparen läser status och rubriker efteråt.
    $raw = flow_isolation_curl_exec($ch, $channel);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    // Är 0 när DNS eller anslutningen misslyckades: då gick inget ut. Större än 0 först när uppkopplingen fanns.
    $sent = (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0;
    curl_close($ch);
    $raw = is_string($raw) ? $raw : '';
    $rawHeaders = substr($raw, 0, $headerSize);
    $respBody = substr($raw, $headerSize);
    $parsed = [];
    foreach (preg_split("/\r\n|\n|\r/", $rawHeaders) ?: [] as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
    }

    return ['code' => $code, 'headers' => $parsed, 'body' => $respBody, 'sent' => $sent];
}

function flow_utskick_live_mail_blocked(): bool
{
    if (getenv('FLOW_BLOCK_LIVE_MAIL') === '1' || !empty($GLOBALS['FLOW_BLOCK_LIVE_MAIL'])) {
        return true;
    }

    return in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && getenv('FLOW_ALLOW_LIVE_MAIL') !== '1';
}

function flow_utskick_http_host_ok(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '' || $host === 'app.example.com' || str_ends_with($host, '.app.example.com')) {
        return false;
    }
    if (in_array($host, ['graph.microsoft.com', 'api.postmarkapp.com', 'api.sendora.se', 'api.mailjet.com'], true)) {
        return true;
    }
    if (preg_match('/^email\.[a-z0-9-]+\.amazonaws\.com$/', $host) === 1) {
        return true;
    }

    return preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host) === 1;
}

function flow_utskick_retry_after(array $headers): ?int
{
    $raw = '';
    foreach ($headers as $name => $value) {
        if (strtolower((string) $name) === 'retry-after') {
            $raw = trim((string) $value);
            break;
        }
    }
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d+$/', $raw) === 1) {
        return max(0, min(3600, (int) $raw));
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return null;
    }

    return max(0, min(3600, $ts - time()));
}

/**
 * @param array{code?:int,headers?:array<string,string>,body?:string,blocked?:bool} $res
 */
function flow_utskick_http_mail_result(array $res, bool $success, string $id): FlowMailResult
{
    if (!empty($res['blocked'])) {
        return new FlowMailResult(false, '', null, true, 0, 'blockerad');
    }
    $code = (int) ($res['code'] ?? 0);
    $headers = is_array($res['headers'] ?? null) ? $res['headers'] : [];
    $retry = flow_utskick_retry_after($headers);
    if ($success) {
        return new FlowMailResult(true, $id !== '' ? $id : 'ok', null, false, $code);
    }
    $permanent = $code >= 400 && $code < 500 && $code !== 429;
    if ($code === 0 || $code === 429 || $code >= 500) {
        $permanent = false;
    }
    if ($code >= 200 && $code < 300) {
        $permanent = true;
    }

    return new FlowMailResult(false, '', $retry, $permanent, $code, 'http ' . $code, $code === 0 && !empty($res['sent']));
}

/** @return array{per_second:int, per_minute:int, per_day:int} */
function flow_mail_rate_per_second(string $key, int $default): array
{
    $per = $default;
    if (function_exists('flow_utskick_setting')) {
        $raw = flow_utskick_setting($key, '');
        if ($raw !== '') {
            $per = (int) $raw;
        }
    }
    $per = max(10, min(50, $per));

    return [
        'per_second' => $per,
        'per_minute' => $per * 60,
        'per_day' => 500000,
    ];
}

/** @param array<string, mixed> $headers */
function flow_utskick_header_map(array $headers): array
{
    $out = [];
    foreach ($headers as $name => $value) {
        $out[strtolower((string) $name)] = (string) $value;
    }

    return $out;
}

function flow_utskick_event_stamp(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return function_exists('flow_utskick_now') ? flow_utskick_now() : date('Y-m-d H:i:s');
    }
    if (preg_match('/^\d+$/', $raw) === 1 && function_exists('flow_utskick_format_unix')) {
        return flow_utskick_format_unix((int) $raw);
    }
    try {
        $dt = new DateTimeImmutable($raw);

        return $dt->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return function_exists('flow_utskick_now') ? flow_utskick_now() : date('Y-m-d H:i:s');
    }
}

function flow_utskick_event_email(string $raw): string
{
    if (function_exists('flow_utskick_email')) {
        return flow_utskick_email($raw);
    }
    $raw = strtolower(trim($raw));

    return str_contains($raw, '@') ? $raw : '';
}

function flow_utskick_event_reason(string $raw): string
{
    $raw = trim(preg_replace('/\s+/u', ' ', str_replace(["\r", "\n"], ' ', $raw)) ?? '');
    if (strlen($raw) > 180) {
        return substr($raw, 0, 180);
    }

    return $raw;
}
