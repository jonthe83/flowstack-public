<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Texter och förväntade DNS-poster. Ingen drivare laddas här.
 *
 * @return list<string>
 */
function flow_utskick_provider_ids(): array
{
    return ['graph', 'postmark', 'ses', 'sendora', 'mailjet', 'smtp'];
}

function flow_utskick_provider_label(string $id): string
{
    return match ($id) {
        'postmark' => 'Postmark',
        'ses' => 'Amazon SES',
        'sendora' => 'Sendora',
        'mailjet' => 'Mailjet',
        'smtp' => 'SMTP',
        'graph' => 'Microsoft Graph',
        default => 'Microsoft Graph',
    };
}

/**
 * @return array{
 *   spf:string,
 *   spf_missing:string,
 *   dkim_mode:string,
 *   dkim_selector:string,
 *   dkim_expect:string,
 *   dkim_missing:string
 * }
 */
function flow_utskick_provider_dns_plan(string $id): array
{
    $selector = function_exists('flow_utskick_setting') ? trim(flow_utskick_setting('utskick_dkim_selector', '')) : '';
    if ($selector !== '' && preg_match('/^[a-z0-9._-]+$/i', $selector) !== 1) {
        $selector = '';
    }
    $plan = [
        'spf' => '',
        'spf_missing' => 'SPF saknas.',
        'dkim_mode' => 'txt',
        'dkim_selector' => $selector !== '' ? $selector : 'selector1',
        'dkim_expect' => '',
        'dkim_missing' => 'Skapa TXT med nyckeln från leverantören.',
    ];
    if ($id === 'postmark') {
        $plan['spf'] = 'spf.mtasv.net';
        $plan['dkim_missing'] = 'Skapa TXT för selektorn med nyckeln från Postmark.';

        return $plan;
    }
    if ($id === 'ses') {
        $plan['spf'] = 'amazonses.com';
        $plan['dkim_mode'] = 'cname';
        $plan['dkim_selector'] = $selector;
        $plan['dkim_expect'] = 'dkim.amazonses.com';
        $plan['dkim_missing'] = 'Lägg de tre CNAME som SES visar. Spara en token som selektor så kontrollen kan slå upp den.';

        return $plan;
    }
    if ($id === 'mailjet') {
        $plan['spf'] = 'spf.mailjet.com';
        $plan['dkim_selector'] = $selector !== '' ? $selector : 'mailjet';
        $plan['dkim_missing'] = 'TXT mailjet._domainkey får värdet från Mailjet-kontot.';

        return $plan;
    }
    if ($id === 'sendora') {
        $include = function_exists('flow_utskick_setting') ? flow_utskick_spf_value('utskick_sendora_spf') : '';
        $plan['spf'] = $include;
        $plan['spf_missing'] = 'Sendora visar include i kontot.';
        $plan['dkim_selector'] = $selector;
        $plan['dkim_missing'] = 'Sendora visar selektorn i kontot. Spara den här så kontrollen kan slå upp den.';

        return $plan;
    }
    if ($id === 'smtp') {
        $include = function_exists('flow_utskick_setting') ? flow_utskick_spf_value('utskick_smtp_spf') : '';
        $plan['spf'] = $include;
        $plan['spf_missing'] = 'SPF beror på SMTP-värden. Spara include när värden visar den.';
        $plan['dkim_selector'] = $selector;
        $plan['dkim_missing'] = 'DKIM beror på värden. Spara selektorn om värden har en.';

        return $plan;
    }
    $plan['spf'] = 'spf.protection.outlook.com';
    $plan['dkim_missing'] = 'TXT selector1._domainkey kommer från Microsoft 365.';

    return $plan;
}

function flow_utskick_spf_value(string $key): string
{
    $raw = strtolower(trim(flow_utskick_setting($key, '')));
    $raw = (string) preg_replace('/^include:/', '', $raw);
    if ($raw === '' || preg_match('/^[a-z0-9.-]+$/', $raw) !== 1) {
        return '';
    }

    return $raw;
}

/**
 * @return list<array{label:string,type:string,host:string,value:string}>
 */
function flow_utskick_provider_expected(string $id, string $domain, string $bounce): array
{
    $plan = flow_utskick_provider_dns_plan($id);
    $rows = [];
    if ($plan['spf'] !== '') {
        $rows[] = [
            'label' => 'SPF',
            'type' => 'TXT',
            'host' => $domain,
            'value' => 'v=spf1 include:' . $plan['spf'] . ' -all',
        ];
    } else {
        $rows[] = [
            'label' => 'SPF',
            'type' => 'TXT',
            'host' => $domain,
            'value' => $plan['spf_missing'],
        ];
    }
    $selector = $plan['dkim_selector'] !== '' ? $plan['dkim_selector'] : '{token}';
    if ($plan['dkim_mode'] === 'cname') {
        $rows[] = [
            'label' => 'DKIM',
            'type' => 'CNAME',
            'host' => $selector . '._domainkey.' . $domain,
            'value' => $selector . '.dkim.amazonses.com (tre token från konsolen)',
        ];
    } else {
        $rows[] = [
            'label' => 'DKIM',
            'type' => 'TXT',
            'host' => $selector . '._domainkey.' . $domain,
            'value' => $plan['dkim_missing'],
        ];
    }
    $rows[] = [
        'label' => 'DMARC',
        'type' => 'TXT',
        'host' => '_dmarc.' . $domain,
        'value' => 'v=DMARC1; p=none',
    ];
    if ($id === 'ses') {
        $region = function_exists('flow_utskick_setting') ? strtolower(trim(flow_utskick_setting('utskick_ses_region', ''))) : '';
        if (preg_match('/^[a-z]{2}-[a-z]+-\d+$/', $region) !== 1) {
            $region = 'eu-north-1';
        }
        $rows[] = [
            'label' => 'Return-Path',
            'type' => 'MX',
            'host' => $bounce,
            'value' => '10 feedback-smtp.' . $region . '.amazonses.com',
        ];
        $rows[] = [
            'label' => 'Return-Path SPF',
            'type' => 'TXT',
            'host' => $bounce,
            'value' => 'v=spf1 include:amazonses.com -all',
        ];
    } elseif ($id === 'postmark') {
        $rows[] = [
            'label' => 'Return-Path',
            'type' => 'CNAME',
            'host' => $bounce,
            'value' => 'CNAME dit Postmark pekar, ofta en adress under pm.mtasv.net',
        ];
    } elseif ($id === 'mailjet') {
        $rows[] = [
            'label' => 'Return-Path',
            'type' => 'CNAME',
            'host' => $bounce,
            'value' => 'CNAME som Mailjet visar i kontot',
        ];
    } elseif ($id === 'smtp') {
        $rows[] = [
            'label' => 'Return-Path',
            'type' => '—',
            'host' => $bounce,
            'value' => 'Studsar kommer inte in som webhook. Värden måste skicka dem, eller så saknas de.',
        ];
    } elseif ($id === 'graph') {
        $rows[] = [
            'label' => 'Return-Path',
            'type' => '—',
            'host' => $domain,
            'value' => 'Microsoft 365 tar studsar i den vanliga lådan. Graph sätter inte List-Unsubscribe. Länken ligger i sidfoten.',
        ];
    } else {
        $rows[] = [
            'label' => 'Return-Path',
            'type' => 'CNAME',
            'host' => $bounce,
            'value' => 'Det namn Sendora visar för studsar.',
        ];
    }

    return $rows;
}

function flow_utskick_provider_note(string $id): string
{
    return match ($id) {
        'postmark' => 'Postmark kan sätta List-Unsubscribe och List-Unsubscribe-Post. Data ligger i USA. Webhooken vill ha en hemlighet som token eller som Basic-lösenord.',
        'ses' => 'SES v2 i eu-north-1 om du inte byter region. Sandbox är 1 brev per sekund och 200 per dygn tills production access är på. List-Unsubscribe går med. Webhooken är SNS. Signaturen på certifikatet kontrolleras. Ingen hemlighet i adressen.',
        'sendora' => 'Svensk leverantör. Transaktion är förvalt, 5 brev per sekund. Utskick (broadcast) är 10 per sekund och Sendora sätter List-Unsubscribe själv. Då ska {{ unsubscribe_url }} ligga i brevet. Webhooken signeras med HMAC.',
        'mailjet' => 'Send API v3.1. Data i EU. List-Unsubscribe går med. Mailjet signerar inte webhooken. Skydda den med Basic auth. Lägg inte lösenordet i en länk.',
        'smtp' => 'STARTTLS på 587 eller SSL på 465. AUTH PLAIN eller AUTH LOGIN. List-Unsubscribe går med. Ingen webhook, så studsar syns inte här.',
        default => 'Graph skickar högst 20 brev per minut och 8 000 per dygn. List-Unsubscribe kan inte sättas. Avregistreringen ligger i sidfoten. Ingen egen webhook.',
    };
}
