<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Varumärket i appens UI (namn, initialer, titel, logga). Bara läsning, ingen SQL-skrivning.
 *
 * - Demoläget: Flowstack som förut.
 * - Delad värd (app.example.com) före inloggning: Flowstack. Kunden är inte vald än.
 * - Kunddomän (dedikerad värd) före inloggning, och all inloggad vy: kundens märke.
 *   Källa i ordning: tenant_settings-nyckeln `brand` (JSON), config-nyckeln `brand` (bara tenant 1, det är flows config),
 *   kundens kunder/<mapp>/brand.php, annars Flowstack.
 * Nyckelns form: {"name":"Flow","short":"JE","logo":"assets/img/x.png","title":"Flow","domain_label":"app.example.com"}.
 * Mejl, SMS, PDF:er och fullmakter använder inte det här.
 */

/** @return array{name:string,short:string,title:string,logo:string,domain_label:string,login_claim:string,icon:string} */
function flow_brand_builtin(int $tenant): array
{
    $flowstack = ['name' => 'Flowstack', 'short' => 'FS', 'title' => 'Flowstack', 'logo' => 'assets/img/flowstack-logo.png', 'domain_label' => 'flowstack.se',
        'login_claim' => 'Inkorg, kontakter, bokningar och kalender, påminnelser, offerter, ordrar, e-signering och utskick.', 'icon' => 'flowstack'];
    // Kundens egna märke (kunder/<mapp>/brand.php). En kund utan fil, eller tenant 0 (demo, delad värd), får Flowstack.
    $own = $tenant >= 1 && function_exists('flow_ext_brand') ? flow_ext_brand($tenant) : null;

    if ($own === null) {
        return $flowstack;
    }
    $brand = flow_brand_clean($own, $flowstack);
    // Inloggningstexten och ikonnyckeln kan bara sättas av märkesfilen i kunder/<mapp>/, aldrig av tenant_settings eller config.
    if (is_string($own['login_claim'] ?? null) && trim($own['login_claim']) !== '') {
        $brand['login_claim'] = trim($own['login_claim']);
    }
    if (is_string($own['icon'] ?? null) && preg_match('/^[a-z0-9_]+$/', $own['icon']) === 1) {
        $brand['icon'] = $own['icon'];
    }

    return $brand;
}

/** Rensar ett värde från settings eller config. Okända eller ogiltiga fält faller tillbaka på $base. */
function flow_brand_clean(mixed $raw, array $base): array
{
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) {
        return $base;
    }
    $text = static function (mixed $v, int $max): string {
        if (!is_string($v)) {
            return '';
        }
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));

        return mb_strlen($v) > $max ? '' : $v;
    };
    $name = $text($raw['name'] ?? null, 40);
    if ($name !== '') {
        $base['name'] = $name;
        $base['title'] = $name;
        $base['short'] = mb_strtoupper(mb_substr($name, 0, 2));
    }
    $short = $text($raw['short'] ?? null, 3);
    if ($short !== '') {
        $base['short'] = $short;
    }
    $title = $text($raw['title'] ?? null, 60);
    if ($title !== '') {
        $base['title'] = $title;
    }
    $domain = $text($raw['domain_label'] ?? null, 60);
    if ($domain !== '') {
        $base['domain_label'] = $domain;
    }
    if (array_key_exists('logo', $raw)) {
        $logo = $text($raw['logo'], 300);
        // Bara en relativ sökväg under assets/: CSP (src/shield.php, img-src 'self' data: blob:) blockerar bilder från andra värdar. Allt annat blir initialer.
        $ok = $logo !== '' && preg_match('#^assets/[A-Za-z0-9._/\-]+$#', $logo) === 1 && !str_contains($logo, '..');
        $base['logo'] = $ok ? $logo : '';
    }

    return $base;
}

/**
 * Själva valet, utan globalt tillstånd (testbart).
 *
 * @param array<string,mixed> $settings tenant_settings för kunden
 * @param array<string,mixed> $config   config (gäller bara tenant 1)
 * @return array{name:string,short:string,title:string,logo:string,domain_label:string,login_claim:string,icon:string}
 */
function flow_brand_resolve(int $tenant, array $settings = [], array $config = [], bool $sharedBeforeLogin = false): array
{
    if ($sharedBeforeLogin) {
        return flow_brand_builtin(0);
    }
    $brand = flow_brand_builtin($tenant);
    if ($tenant === 1 && isset($config['brand'])) {
        $brand = flow_brand_clean($config['brand'], $brand);
    }
    if (isset($settings['brand'])) {
        $brand = flow_brand_clean($settings['brand'], $brand);
    }

    return $brand;
}

/**
 * Märket för den här förfrågan. Ger alltid ett fullständigt värde. Fel i uppslagningen ger Flowstack.
 *
 * @return array{name:string,short:string,title:string,logo:string,domain_label:string,logo_html:string}
 */
function flow_brand(): array
{
    try {
        $shared = false;
        if (function_exists('flow_host_is_shared') && flow_host_is_shared()) {
            $shared = !(function_exists('flow_auth_ok') && flow_auth_ok());
        }
        $tenant = 1;
        $settings = [];
        $config = [];
        if (!$shared) {
            $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
            $loaded = function_exists('flow_tenant_config_load') ? flow_tenant_config_load() : null;
            $settings = is_array($loaded) && is_array($loaded['settings'] ?? null) ? $loaded['settings'] : [];
            $config = function_exists('flow_config') ? flow_config() : [];
        }
        $brand = flow_brand_resolve($tenant, $settings, is_array($config) ? $config : [], $shared);
    } catch (Throwable) {
        $brand = flow_brand_builtin(0);
    }
    $brand['logo_html'] = flow_brand_logo_html($brand);

    return $brand;
}

/**
 * Märket för en namngiven kund, för mejl som skickas från en annan kunds förfrågan (inbjudan under Kunder).
 * Samma källor och ordning som flow_brand(), men tenant_settings läses för $tenant och inte för förfrågans kund.
 * Tenant 0 eller fel i uppslagningen: Flowstack.
 * Delad värd räknas inte här: kunden är utpekad.
 *
 * @return array{name:string,short:string,title:string,logo:string,domain_label:string,login_claim:string,icon:string}
 */
function flow_brand_for_tenant(int $tenant): array
{
    if ($tenant < 1) {
        return flow_brand_builtin(0);
    }
    try {
        $settings = [];
        $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
        // Samma butik som inställningssidan sparar i, när config-läsningen inte har någon PDO (just efter ett tenantbyte).
        $pdo ??= function_exists('flow_app_settings_pdo') ? flow_app_settings_pdo() : null;
        if ($pdo instanceof PDO) {
            $raw = (new FlowTenantConfigRepository($pdo))->settingValue($tenant, 'brand');
            if ($raw !== null) {
                $settings['brand'] = $raw;
            }
        }
        $config = $tenant === 1 && function_exists('flow_config') ? flow_config() : [];

        return flow_brand_resolve($tenant, $settings, is_array($config) ? $config : []);
    } catch (Throwable) {
        return flow_brand_builtin($tenant);
    }
}

/** @param array{short:string,logo:string,name:string} $brand */
function flow_brand_logo_html(array $brand): string
{
    if ($brand['logo'] !== '') {
        $src = flow_url($brand['logo']) . '?v=2';

        return '<img src="' . e($src) . '" width="32" height="32" alt="" class="brand-img">';
    }

    return '<span class="brand-initials">' . e($brand['short']) . '</span>';
}

/** Sidtitel: FLOW (och Flowstack) i titeln byts mot märkets titel. */
function flow_brand_title(string $title): string
{
    $t = flow_brand()['title'];

    // strtr byter i ett pass, så en titel som själv innehåller «Flowstack» inte översätts två gånger.
    return strtr($title, ['FLOW' => $t, 'Flowstack' => $t]);
}
