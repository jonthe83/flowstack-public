<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Append-only bevislogg for e-signering. Skriver aldrig over en rad.
 * Kastas inte: ett loggfel far inte stoppa signering eller tavlan.
 */

function flow_esign_event_label(string $event): string
{
    return match ($event) {
        'created' => 'Skapad',
        'sent' => 'Skickad',
        'queued' => 'Köad',
        'delivered' => 'Levererad',
        'opened' => 'Öppnad',
        'viewed' => 'Visad',
        'consented' => 'Samtyckt',
        'signed' => 'Signerat',
        'declined' => 'Nekad',
        'reminded' => 'Påmind',
        'reminder_queued' => 'Påminnelse köad',
        'revoked' => 'Återkallad',
        'expired' => 'Utgången',
        'resent' => 'Omskickad',
        'downloaded' => 'Nedladdad',
        'otp_sent' => 'Engångskod skickad',
        'otp_verified' => 'Engångskod verifierad',
        'completed' => 'Klart',
        'link_hit' => 'Länk träffad',
        'device' => 'Enhetsuppgifter',
        'fields_saved' => 'Fält placerade',
        default => $event,
    };
}

function flow_esign_event_actor(): string
{
    if (function_exists('flow_esign_actor_fields')) {
        $fields = flow_esign_actor_fields('me');
        $name = trim((string) ($fields['me_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $key = trim((string) ($fields['me'] ?? ''));
        if ($key !== '') {
            return $key;
        }
    }

    return 'system';
}

function flow_esign_event_ip(): string
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (strlen($ip) > 64) {
        $ip = substr($ip, 0, 64);
    }

    return $ip;
}

function flow_esign_event_ua(): string
{
    $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if (strlen($ua) > 255) {
        $ua = substr($ua, 0, 255);
    }

    return $ua;
}

/**
 * @param array{ip?:string,ua?:string,method?:string,actor?:string,detail?:string,at?:string} $extra
 */
function flow_esign_event(string $docToken, ?int $signerId, string $event, array $extra = []): void
{
    try {
        $docToken = preg_replace('/[^A-Za-z0-9_-]/', '', $docToken) ?? '';
        $event = strtolower(trim($event));
        if ($docToken === '' || $event === '' || strlen($event) > 32) {
            return;
        }
        $store = __DIR__ . '/esign_store.php';
        if (is_file($store)) {
            require_once $store;
        }
        if (!function_exists('flow_esign_event_insert')) {
            return;
        }
        $at = trim((string) ($extra['at'] ?? ''));
        if ($at === '') {
            $at = gmdate('Y-m-d\TH:i:s\Z');
        }
        $detail = trim((string) ($extra['detail'] ?? ''));
        if (function_exists('mb_substr')) {
            $detail = mb_substr($detail, 0, 300, 'UTF-8');
        } else {
            $detail = substr($detail, 0, 300);
        }
        $actor = trim((string) ($extra['actor'] ?? ''));
        if ($actor === '') {
            $actor = flow_esign_event_actor();
        }
        if (strlen($actor) > 80) {
            $actor = substr($actor, 0, 80);
        }
        $method = strtolower(trim((string) ($extra['method'] ?? '')));
        if (strlen($method) > 24) {
            $method = substr($method, 0, 24);
        }
        $ip = array_key_exists('ip', $extra) ? substr(trim((string) $extra['ip']), 0, 64) : flow_esign_event_ip();
        $ua = array_key_exists('ua', $extra) ? substr(trim((string) $extra['ua']), 0, 255) : flow_esign_event_ua();
        flow_esign_event_insert($docToken, $signerId, $event, $at, $ip, $ua, $method, $actor, $detail);
    } catch (Throwable) {
    }
}

function flow_esign_event_once(string $docToken, ?int $signerId, string $event, array $extra = []): void
{
    try {
        if (!function_exists('flow_esign_events_has')) {
            $store = __DIR__ . '/esign_store.php';
            if (is_file($store)) {
                require_once $store;
            }
        }
        if (function_exists('flow_esign_events_has') && flow_esign_events_has($docToken, $signerId, $event)) {
            return;
        }
    } catch (Throwable) {
    }
    flow_esign_event($docToken, $signerId, $event, $extra);
}

function flow_esign_time_stockholm(string $utc): string
{
    $utc = trim($utc);
    if ($utc === '') {
        return '';
    }
    try {
        $at = new DateTimeImmutable($utc);
        $local = $at->setTimezone(new DateTimeZone('Europe/Stockholm'));

        return $local->format('Y-m-d H:i:s P');
    } catch (Throwable) {
        return $utc;
    }
}
