<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Utgående systemmejl går via Amazon SES som standard. Graph bara för kunder vars krok mail_company.transport är 'graph'
 * (i dag Flow). Saknas kroken, delen eller har den annat värde än 'graph' blir det 'ses'. Beslut: docs/epost-leverans.md.
 */
function flow_system_mail_route(): string
{
    return flow_ext_mail_part('transport') === 'graph' ? 'graph' : 'ses';
}

/** Är avsändardomänen kundens egen mejlvärd <etikett>.flowstack.se (ur tenant_domains, inte en domän satt av kundens krok)? */
function flow_mail_sender_is_flow_host(string $domain): bool
{
    return str_ends_with($domain, '.flowstack.se') && trim((string) flow_ext_mail_part('sender_domain')) === ''
        && !in_array($domain, array_map('strtolower', defined('FLOW_SHARED_HOSTS') ? (array) FLOW_SHARED_HOSTS : []), true) && $domain !== 'app.example.com';
}

/**
 * Kundens mejlvärd <etikett>.flowstack.se när utskick och Instack-svar ska gå från den, annars tom sträng. Tom för Graph-kunder (Flow),
 * kunder med egen avsändardomän (krok sender_domain), kunder med en egen värd utanför flowstack.se (behåller sin adress) och
 * kunder utan mejlvärd. Värden är alltid en av kundens egna icke-delade värdar, så avsändarregeln tillåter den utan specialfall.
 */
function flow_mail_customer_flow_host(): string
{
    // Single-tenant open-source edition: no hosted multi-tenant subdomain routing.
    return '';
}

/**
 * Avsändardomänen för kundens utgående systemmejl: krok sender_domain, annars kundens första egna subdomän under
 * flowstack.se (tenant_domains, ej delad värd och ej www), annars SES-konfigens domän. Alltid gemener.
 */
function flow_mail_sender_domain(): string
{
    $valid = static function (mixed $domain): string {
        $domain = is_string($domain) ? strtolower(trim($domain)) : '';
        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) === 1 ? $domain : '';
    };
    if (function_exists('flow_ext_mail_part')) {
        $fromKrok = $valid(flow_ext_mail_part('sender_domain'));
        if ($fromKrok !== '') {
            return $fromKrok;
        }
    }
    if (function_exists('flow_primary_public_host')) {
        $pub = $valid(flow_primary_public_host());
        if ($pub !== '') {
            return $pub;
        }
    }
    if (is_file(__DIR__ . '/ses_outbound.php')) {
        require_once __DIR__ . '/ses_outbound.php';
        if (function_exists('flow_ses_outbound_config')) {
            $cfg = flow_ses_outbound_config();
            $d = $valid($cfg['domain'] ?? '');
            if ($d !== '') {
                return $d;
            }
        }
    }
    return 'app.example.com';
}
