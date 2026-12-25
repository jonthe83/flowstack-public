<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_provider_meta.php';

/**
 * DNS körs bara när någon ber om det. Andra sidor läser inte posten.
 *
 * @return list<array{key:string,label:string,ok:bool,help:string}>
 */
function flow_utskick_dns_check(bool $force = false): array
{
    $cached = flow_utskick_dns_cache_read();
    if (!$force && $cached !== null) {
        return $cached;
    }
    $domain = flow_utskick_sender_domain();
    $provider = 'ses'; // Utskick går alltid via Amazon SES.
    $plan = flow_utskick_provider_dns_plan($provider);
    $bounce = trim(flow_utskick_setting('utskick_bounce_domain', ''));
    if ($bounce === '') {
        $bounce = 'bounce.' . $domain;
    }
    if ($plan['spf'] === '') {
        $spf = [
            'key' => 'spf',
            'label' => 'SPF',
            'ok' => false,
            'help' => $plan['spf_missing'],
        ];
    } else {
        $spf = flow_utskick_dns_spf($domain, $plan['spf']);
    }
    if ($plan['dkim_selector'] === '') {
        $dkim = [
            'key' => 'dkim',
            'label' => 'DKIM',
            'ok' => false,
            'help' => $plan['dkim_missing'],
        ];
    } elseif ($plan['dkim_mode'] === 'cname') {
        $dkim = flow_utskick_dns_dkim_cname($domain, $plan['dkim_selector'], $plan['dkim_expect']);
    } else {
        $dkim = flow_utskick_dns_dkim($domain, $plan['dkim_selector']);
    }
    $rows = [
        $spf,
        $dkim,
        flow_utskick_dns_dmarc($domain),
        $provider === 'ses' ? flow_utskick_dns_ses_mail_from($bounce) : flow_utskick_dns_return_path($bounce),
    ];
    flow_utskick_dns_cache_write($rows);

    return $rows;
}

function flow_utskick_sender_domain(): string
{
    $domain = strtolower(trim(flow_utskick_setting('utskick_sender_domain', '')));
    if ($domain === '' || preg_match('/^[a-z0-9.-]+$/', $domain) !== 1) {
        $email = flow_utskick_from_email();
        $domain = substr($email, (int) strpos($email, '@') + 1);
    }

    return $domain;
}

/** @return list<array{key:string,label:string,ok:bool,help:string}>|null */
function flow_utskick_dns_cache_read(): ?array
{
    $raw = flow_utskick_setting('utskick_dns_cache', '');
    if ($raw === '' || !str_contains($raw, "\n")) {
        return null;
    }
    [$stamp, $json] = explode("\n", $raw, 2);
    if ((flow_utskick_unix() - (int) $stamp) > 3600) {
        return null;
    }
    $rows = json_decode($json, true);
    if (!is_array($rows)) {
        return null;
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !isset($row['label'], $row['ok'], $row['help'])) {
            return null;
        }
        $out[] = [
            'key' => (string) ($row['key'] ?? ''),
            'label' => (string) $row['label'],
            'ok' => (bool) $row['ok'],
            'help' => (string) $row['help'],
        ];
    }

    return $out === [] ? null : $out;
}

/** @param list<array{key:string,label:string,ok:bool,help:string}> $rows */
function flow_utskick_dns_cache_write(array $rows): void
{
    $json = json_encode($rows, JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        return;
    }
    flow_utskick_put_setting('utskick_dns_cache', (string) flow_utskick_unix() . "\n" . $json);
}

/** @return array{key:string,label:string,ok:bool,help:string} */
function flow_utskick_dns_spf(string $domain, string $include): array
{
    $txt = flow_utskick_dns_txt($domain);
    $ok = false;
    foreach ($txt as $line) {
        if (stripos($line, 'v=spf1') !== false && stripos($line, 'include:' . $include) !== false) {
            $ok = true;
        }
    }

    return [
        'key' => 'spf',
        'label' => 'SPF',
        'ok' => $ok,
        'help' => $ok
            ? 'SPF pekar på ' . $include . '.'
            : 'Lägg include:' . $include . ' i TXT-posten för ' . $domain . '.',
    ];
}

/** @return array{key:string,label:string,ok:bool,help:string} */
function flow_utskick_dns_dkim(string $domain, string $selector): array
{
    $host = $selector . '._domainkey.' . $domain;
    $txt = flow_utskick_dns_txt($host);
    $ok = false;
    foreach ($txt as $line) {
        if (stripos($line, 'v=DKIM1') !== false || stripos($line, 'p=') !== false) {
            $ok = true;
        }
    }

    return [
        'key' => 'dkim',
        'label' => 'DKIM',
        'ok' => $ok,
        'help' => $ok
            ? 'Selektor ' . $selector . ' har en nyckel.'
            : 'Skapa TXT ' . $host . ' med nyckeln från leverantören. Selektor ändras under inställningar.',
    ];
}

/** @return array{key:string,label:string,ok:bool,help:string} */
function flow_utskick_dns_dkim_cname(string $domain, string $selector, string $expect): array
{
    $host = $selector . '._domainkey.' . $domain;
    $ok = false;
    foreach (flow_utskick_dns_records($host, DNS_CNAME) as $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $target = strtolower((string) ($rec['target'] ?? ''));
        if ($target !== '' && ($expect === '' || str_contains($target, strtolower($expect)))) {
            $ok = true;
        }
    }

    return [
        'key' => 'dkim',
        'label' => 'DKIM',
        'ok' => $ok,
        'help' => $ok
            ? 'CNAME för ' . $selector . ' pekar på ' . $expect . '.'
            : 'Lägg CNAME ' . $host . ' mot ' . $selector . '.' . $expect . '.',
    ];
}

/** @return array{key:string,label:string,ok:bool,help:string} */
function flow_utskick_dns_ses_mail_from(string $bounce): array
{
    $region = strtolower(trim(flow_utskick_setting('utskick_ses_region', '')));
    if (preg_match('/^[a-z]{2}-[a-z]+-\d+$/', $region) !== 1) {
        $region = 'eu-north-1';
    }
    $expect = 'feedback-smtp.' . $region . '.amazonses.com';
    $ok = false;
    foreach (flow_utskick_dns_records($bounce, DNS_MX) as $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $target = strtolower((string) ($rec['target'] ?? ''));
        if ($target !== '' && str_contains($target, 'amazonses.com')) {
            $ok = true;
        }
    }

    return [
        'key' => 'return',
        'label' => 'Return-Path',
        'ok' => $ok,
        'help' => $ok
            ? 'MAIL FROM för ' . $bounce . ' pekar på Amazon SES.'
            : 'Lägg MX ' . $bounce . ' mot ' . $expect . ' och TXT med include:amazonses.com på samma namn.',
    ];
}

/** @return array{key:string,label:string,ok:bool,help:string} */
function flow_utskick_dns_dmarc(string $domain): array
{
    $txt = flow_utskick_dns_txt('_dmarc.' . $domain);
    $ok = false;
    foreach ($txt as $line) {
        if (stripos($line, 'v=DMARC1') !== false) {
            $ok = true;
        }
    }

    return [
        'key' => 'dmarc',
        'label' => 'DMARC',
        'ok' => $ok,
        'help' => $ok
            ? 'DMARC finns.'
            : 'Lägg TXT på _dmarc.' . $domain . ' med v=DMARC1. Börja med p=none om ni vill mäta först.',
    ];
}

/** @return array{key:string,label:string,ok:bool,help:string} */
function flow_utskick_dns_return_path(string $bounce): array
{
    $cname = flow_utskick_dns_records($bounce, DNS_CNAME);
    $mx = $cname === [] ? flow_utskick_dns_records($bounce, DNS_MX) : [];
    $ok = $cname !== [] || $mx !== [];

    return [
        'key' => 'return',
        'label' => 'Return-Path',
        'ok' => $ok,
        'help' => $ok
            ? 'Studsdomänen ' . $bounce . ' pekar vidare.'
            : 'Lägg en CNAME för ' . $bounce . ' enligt leverantörens studsadress.',
    ];
}

/** @return list<string> */
function flow_utskick_dns_txt(string $host): array
{
    $recs = flow_utskick_dns_records($host, DNS_TXT);
    $out = [];
    foreach ($recs as $rec) {
        if (!is_array($rec)) {
            continue;
        }
        $txt = $rec['txt'] ?? $rec['entries'] ?? '';
        if (is_array($txt)) {
            $out[] = implode('', $txt);
        } elseif (is_string($txt) && $txt !== '') {
            $out[] = $txt;
        }
    }

    return $out;
}

/** @return list<array<string, mixed>> */
function flow_utskick_dns_records(string $host, int $type): array
{
    if ($host === '' || preg_match('/^[a-z0-9._-]+$/i', $host) !== 1) {
        return [];
    }
    $fn = $GLOBALS['FLOW_UTSKICK_DNS'] ?? null;
    if (is_callable($fn)) {
        $out = $fn($host, $type);

        return is_array($out) ? $out : [];
    }
    $prev = ini_get('default_socket_timeout');
    ini_set('default_socket_timeout', '2');
    try {
        $recs = @dns_get_record($host, $type);
    } catch (Throwable) {
        $recs = false;
    }
    if ($prev !== false) {
        ini_set('default_socket_timeout', (string) $prev);
    }

    return is_array($recs) ? $recs : [];
}
