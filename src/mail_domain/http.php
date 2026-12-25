<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * HTTP för SES-admin och Loopia. Tester sätter $GLOBALS['FLOW_MAIL_DOMAIN_HTTP'] (fn(method,url,headers,body): array).
 * Utan krok: bara https till email.<region>.amazonaws.com och api.loopia.se, och aldrig i isolering eller test.
 *
 * @param list<string> $headers
 * @return array{code:int, body:string, blocked?:bool}
 */
function flow_mail_domain_http(string $method, string $url, array $headers, string $body): array
{
    $fn = $GLOBALS['FLOW_MAIL_DOMAIN_HTTP'] ?? null;
    if (is_callable($fn)) {
        $out = $fn($method, $url, $headers, $body);

        return is_array($out) ? $out + ['code' => 0, 'body' => ''] : ['code' => 0, 'body' => '', 'blocked' => true];
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $okHost = $host === 'api.loopia.se' || preg_match('/^email\.[a-z]{2}-[a-z]+-\d+\.amazonaws\.com$/', $host) === 1;
    if (!$okHost || !str_starts_with($url, 'https://') || !function_exists('curl_init')
        || (function_exists('flow_integration_locked') && flow_integration_locked())) {
        return ['code' => 0, 'body' => '', 'blocked' => true];
    }
    // Testkrok ovan får simulera HTTP. Riktiga anrop stannar i isolering, test och demo.
    $ch = curl_init($url);
    if ($ch === false) {
        return ['code' => 0, 'body' => ''];
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== '') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = flow_isolation_curl_exec($ch, 'mail_domain');
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'body' => is_string($raw) ? $raw : ''];
}

/**
 * Hemlighetsfil under data/.private/secrets/ (annars config-nyckeln). Samma mönster som flow_ses_outbound_config. Värdena skrivs aldrig ut.
 *
 * @return array<string, mixed>
 */
function flow_mail_domain_secret(string $file, string $cfgKey): array
{
    $path = flow_data_dir() . '/secrets/' . $file;
    if (is_file($path) && is_readable($path)) {
        $json = json_decode((string) file_get_contents($path), true);
        if (is_array($json) && $json !== []) {
            return $json;
        }
    }
    $cfg = function_exists('flow_config') ? flow_config() : [];

    return is_array($cfg) && is_array($cfg[$cfgKey] ?? null) ? $cfg[$cfgKey] : [];
}

/** Konfig mail_domain.<nyckel> eller loopia_dns.<nyckel> (inte hemligt). */
function flow_mail_domain_cfg(string $group, string $key, mixed $default): mixed
{
    $cfg = function_exists('flow_config') ? flow_config() : [];

    return is_array($cfg) && is_array($cfg[$group] ?? null) && array_key_exists($key, $cfg[$group]) ? $cfg[$group][$key] : $default;
}
