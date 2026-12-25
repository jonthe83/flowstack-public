<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/webhooks/WebhookDomain.php';
require_once __DIR__ . '/webhooks/integrations.php';
function flow_fire_webhook(FlowStore $store, string $event, array $data): void
{
    if (!empty($data['_strict_blocked'])) {
        return;
    }
    if (!empty($GLOBALS['_FLOW_QUIET_BOOKING'])) {
        return; // självtest av ombokning: inga webhooks för testbokningen
    }
    $url = flow_outgoing_url($store);
    if ($url === '') {
        return;
    }

    $payload = [
        'event' => $event,
        'occurred_at' => flow_iso(flow_now()),
        'timezone' => date_default_timezone_get(),
        'data' => $data,
    ];

    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return;
    }

    if (getenv('FLOW_WEBHOOK_CAPTURE')) {
        $GLOBALS['_FLOW_WEBHOOKS'][] = $payload;
        return;
    }

    flow_post_json($url, $body);
}

function flow_ip_is_blocked_ssrf(string $ip): bool
{
    $ip = trim($ip);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return true;
    }
    // Private + reserved (incl. 127/8, 10/8, 172.16/12, 192.168/16, ::1, fc00::/7, link-local).
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true;
    }
    // Explicit metadata / link-local (belt-and-suspenders).
    if (str_starts_with($ip, '169.254.') || $ip === '169.254.169.254') {
        return true;
    }
    return false;
}

function flow_host_is_local_test(string $host): bool
{
    $host = strtolower(trim($host, '[]'));
    return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1' || $host === '0.0.0.0';
}

function flow_http_no_follow(array $http): array
{
    $http['follow_location'] = 0;
    $http['max_redirects'] = 0;
    return $http;
}

function flow_url_ssrf_safe(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
    if ($host === '') {
        return false;
    }
    if ($scheme !== 'https') {
        return false;
    }
    if (flow_host_is_local_test($host)) {
        return false;
    }
    // Respect Einstein pastebin / requestbin host blocklist when available.
    if (function_exists('flow_einstein_webhook_host_blocked') && flow_einstein_webhook_host_blocked($url)) {
        return false;
    }
    $blockedHostnames = [
        'metadata.google.internal',
        'metadata',
        'instance-data',
    ];
    foreach ($blockedHostnames as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return false;
        }
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return !flow_ip_is_blocked_ssrf($host);
    }
    $ips = [];
    $v4 = @gethostbynamel($host);
    if (is_array($v4)) {
        foreach ($v4 as $ip) {
            if (is_string($ip) && $ip !== '') {
                $ips[] = $ip;
            }
        }
    }
    if (function_exists('dns_get_record')) {
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $row) {
                $ip = (string) ($row['ipv6'] ?? '');
                if ($ip !== '') {
                    $ips[] = $ip;
                }
            }
        }
    }
    if ($ips === []) {
        // Fail closed: unresolved host must not be fetched.
        return false;
    }
    foreach ($ips as $ip) {
        if (flow_ip_is_blocked_ssrf($ip)) {
            return false;
        }
    }
    return true;
}

function flow_post_json(string $url, string $body): void
{
    if (!flow_url_ssrf_safe($url)) {
        return;
    }

    $context = stream_context_create([
        'http' => flow_http_no_follow([
            'method' => 'POST',
            'header' => "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n",
            'content' => $body,
            'timeout' => 3,
            'ignore_errors' => true,
        ]),
    ]);

    try {
        flow_webhook_http()->fetch($url, false, $context, 'webhook');
    } catch (Throwable) {
        // Utgående hook får inte blockera appen.
    }
}
