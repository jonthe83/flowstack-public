<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/webhooks/integrations.php';
function flow_einstein_webhook_secret_path(): string
{
    return flow_data_file('secrets/einstein-bug-webhook.json');
}

function flow_einstein_webhook_host_blocked(string $url): bool
{
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    if ($host === '') {
        return true;
    }
    $blocked = [
        'pastebin.com',
        'pastebin.pl',
        'hastebin.com',
        'dpaste.com',
        'dpaste.org',
        '0x0.st',
        'anonfiles.com',
        'file.io',
        'transfer.sh',
        'gist.github.com',
        'paste.ee',
        'paste.mozilla.org',
        'justpaste.it',
        'rentry.co',
        'rentry.org',
        'controlc.com',
        'webhook.site',
        'requestbin.com',
        'requestbin.net',
        'pipedream.net',
    ];
    foreach ($blocked as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return true;
        }
    }
    return false;
}

function flow_webhook_secret_from_path(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return null;
    }
    $url = trim((string) ($decoded['url'] ?? ''));
    $key = trim((string) ($decoded['key'] ?? ''));
    if ($url === '' || $key === '') {
        return null;
    }
    if (!preg_match('#^https://#i', $url)) {
        return null;
    }
    if (flow_einstein_webhook_host_blocked($url)) {
        return null;
    }
    return ['url' => $url, 'key' => $key];
}

function flow_einstein_webhook_secret(): ?array
{
    if (isset($GLOBALS['_FLOW_EINSTEIN_SECRET']) && is_array($GLOBALS['_FLOW_EINSTEIN_SECRET'])) {
        $url = trim((string) ($GLOBALS['_FLOW_EINSTEIN_SECRET']['url'] ?? ''));
        $key = trim((string) ($GLOBALS['_FLOW_EINSTEIN_SECRET']['key'] ?? ''));
        if ($url !== '' && $key !== '') {
            return ['url' => $url, 'key' => $key];
        }
    }
    return flow_webhook_secret_from_path(flow_einstein_webhook_secret_path());
}

function flow_einstein_inbound_authorized(): bool
{
    $secret = flow_einstein_webhook_secret();
    if ($secret === null) {
        return false;
    }
    $key = trim((string) ($secret['key'] ?? ''));
    return $key !== '' && function_exists('flow_incoming_token_ok') && flow_incoming_token_ok($key);
}

function flow_einstein_inbound(array $input): array
{
    if (function_exists('flow_fellogg_open_asks_persist_sweep')) {
        flow_fellogg_open_asks_persist_sweep();
    }
    $type = (string) ($input['type'] ?? '');
    if ($type === 'fellogg_resolve') {
        $fp = trim((string) ($input['fingerprint'] ?? ''));
        if ($fp === '' || !function_exists('flow_log_app_error_resolved_put')) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $row = flow_log_app_error_resolved_put($fp, 'einstein', (string) ($input['note'] ?? ''));
        $at = is_array($row) ? (int) ($row['at'] ?? 0) : 0;
        if ($at <= 0 && function_exists('flow_fellogg_now')) {
            $at = flow_fellogg_now();
        }
        return ['ok' => true, 'fingerprint' => $fp, 'resolved_at' => $at];
    }
    if ($type === 'fellogg_ask_ack') {
        $id = trim((string) ($input['id'] ?? ''));
        $ask = ($id !== '' && function_exists('flow_fellogg_open_ask_ack')) ? flow_fellogg_open_ask_ack($id) : null;
        if (!is_array($ask)) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        return ['ok' => true, 'id' => $id, 'status' => 'delivered'];
    }
    return ['ok' => false, 'error' => 'not_found'];
}

/**
 * @return array{ok:bool,json:?array,http:int}
 */
function flow_einstein_webhook_exchange(array $secret, array $payload, int $timeoutSeconds = 5): array
{
    $url = (string) ($secret['url'] ?? '');
    $key = (string) ($secret['key'] ?? '');
    $empty = ['ok' => false, 'json' => null, 'http' => 0];
    if ($url === '' || $key === '' || flow_einstein_webhook_host_blocked($url) || !preg_match('#^https://#i', $url)) {
        return $empty;
    }
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return $empty;
    }
    if (getenv('FLOW_BUG_WEBHOOK_CAPTURE')) {
        $GLOBALS['_FLOW_BUG_WEBHOOKS'][] = $payload;
        $scripted = $GLOBALS['_FLOW_BUG_WEBHOOK_RESPONSE'] ?? null;
        return ['ok' => true, 'json' => is_array($scripted) ? $scripted : null, 'http' => 200];
    }
    if (function_exists('flow_url_ssrf_safe') && !flow_url_ssrf_safe($url)) {
        return $empty;
    }
    $timeoutSeconds = max(1, min(60, $timeoutSeconds));
    $headers = [
        'Content-Type: application/json; charset=utf-8',
        'Accept: application/json',
        'Authorization: Bearer ' . $key,
    ];
    $http = [
        'method' => 'POST',
        'header' => implode("\r\n", $headers) . "\r\n",
        'content' => $body,
        'timeout' => $timeoutSeconds,
        'ignore_errors' => true,
    ];
    if (function_exists('flow_http_no_follow')) {
        $http = flow_http_no_follow($http);
    } else {
        $http['follow_location'] = 0;
        $http['max_redirects'] = 0;
    }
    $context = stream_context_create(['http' => $http]);
    try {
        $result = flow_webhook_http()->fetch($url, false, $context, 'webhook');
        $headers = $GLOBALS['_FLOW_WEBHOOK_HTTP_RESPONSE_HEADERS'] ?? null;
        unset($GLOBALS['_FLOW_WEBHOOK_HTTP_RESPONSE_HEADERS']);
        if ($result === false) {
            return $empty;
        }
        $status = 0;
        if (is_array($headers) && isset($headers[0]) && preg_match('#\s(\d{3})\b#', (string) $headers[0], $m) === 1) {
            $status = (int) $m[1];
        }
        $decoded = is_string($result) ? json_decode($result, true) : null;
        return [
            'ok' => $status >= 200 && $status < 300,
            'json' => is_array($decoded) ? $decoded : null,
            'http' => $status,
        ];
    } catch (Throwable) {
        return $empty;
    }
}

function flow_einstein_webhook_post(array $secret, array $payload): bool
{
    return flow_einstein_webhook_exchange($secret, $payload)['ok'] === true;
}
