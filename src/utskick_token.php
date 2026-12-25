<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';

function flow_utskick_secret(): string
{
    $injected = $GLOBALS['FLOW_UTSKICK_SECRET'] ?? null;
    if (is_string($injected) && $injected !== '') {
        return $injected;
    }
    if (function_exists('flow_auth_secret')) {
        $secret = flow_auth_secret();
        if ($secret !== '') {
            return $secret;
        }
    }

    return '';
}

function flow_utskick_b64(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function flow_utskick_b64_decode(string $raw): string
{
    $raw = strtr($raw, '-_', '+/');
    $pad = strlen($raw) % 4;
    if ($pad > 0) {
        $raw .= str_repeat('=', 4 - $pad);
    }
    $out = base64_decode($raw, true);

    return is_string($out) ? $out : '';
}

function flow_utskick_secret_equals(string $known, string $given): bool
{
    $klen = strlen($known);
    if ($klen === 0) {
        return false;
    }
    $glen = strlen($given);
    $probe = $glen === $klen ? $given : str_pad(substr($given, 0, $klen), $klen, "\0");
    $same = hash_equals($known, $probe);

    return $same && $glen === $klen;
}

function flow_utskick_token_mint(string $purpose, int $campaignId, int $recipientId, string $email, string $extra, int $exp): string
{
    $secret = flow_utskick_secret();
    if ($secret === '' || $purpose === '') {
        return '';
    }
    $email = flow_utskick_email($email);
    $payload = $purpose . "\n" . $campaignId . "\n" . $recipientId . "\n" . $email . "\n" . $extra . "\n" . $exp;
    $mac = hash_hmac('sha256', $payload, $secret, true);

    return flow_utskick_b64($payload) . '.' . flow_utskick_b64($mac);
}

/**
 * @return array{purpose:string,campaign_id:int,recipient_id:int,email:string,extra:string,exp:int}|null
 */
function flow_utskick_token_open(string $token): ?array
{
    $secret = flow_utskick_secret();
    if ($secret === '' || !str_contains($token, '.')) {
        return null;
    }
    [$left, $right] = explode('.', $token, 2);
    $payload = flow_utskick_b64_decode($left);
    $mac = flow_utskick_b64_decode($right);
    if ($payload === '' || $mac === '') {
        return null;
    }
    $expect = hash_hmac('sha256', $payload, $secret, true);
    $elen = strlen($expect);
    $probe = strlen($mac) === $elen ? $mac : str_pad(substr($mac, 0, $elen), $elen, "\0");
    $same = hash_equals($expect, $probe);
    if (!$same || strlen($mac) !== $elen) {
        return null;
    }
    $parts = explode("\n", $payload);
    if (count($parts) !== 6) {
        return null;
    }
    $exp = (int) $parts[5];
    if ($exp > 0 && flow_utskick_unix() > $exp) {
        return null;
    }

    return [
        'purpose' => $parts[0],
        'campaign_id' => (int) $parts[1],
        'recipient_id' => (int) $parts[2],
        'email' => $parts[3],
        'extra' => $parts[4],
        'exp' => $exp,
    ];
}

/**
 * Admin-only: riktig signerad avregistreringslank for en tillaten testadress.
 *
 * @return array{ok:bool,error?:string,email?:string,url?:string,post_url?:string,post_body?:string}
 */
function flow_utskick_unsub_preview(string $email): array
{
    if (function_exists('flow_utskick_email')) {
        $email = flow_utskick_email($email);
    } else {
        $email = strtolower(trim($email));
    }
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        return ['ok' => false, 'error' => 'Bara admin kan visa avregistreringslänken.'];
    }
    if ($email === '' || !function_exists('flow_utskick_is_test_recipient') || !flow_utskick_is_test_recipient($email)) {
        return ['ok' => false, 'error' => 'Bara tillåtna testadresser kan få en avregistreringslänk.'];
    }
    $token = flow_utskick_token_mint('unsub', 0, 0, $email, 't' . flow_tenant_param(), 0);
    if ($token === '') {
        return ['ok' => false, 'error' => 'Kunde inte skapa länken.'];
    }
    $base = function_exists('flow_utskick_public_base') ? flow_utskick_public_base(true) : '';
    $url = rtrim($base, '/') . '/utskick/avreg.php?t=' . rawurlencode($token);

    return [
        'ok' => true,
        'email' => $email,
        'url' => $url,
        'post_url' => $url,
        'post_body' => 'List-Unsubscribe=One-Click',
    ];
}
