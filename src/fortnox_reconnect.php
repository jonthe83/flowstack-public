<?php

declare(strict_types=1);

/** Fortnox-omkopplingen: länk, bolagsnamn och JSON-fält. Delas av Ordrar (kunder/flow/ordrar.php) och skalet (src/layout.php). */
require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Fortnox-setupens URL ur kundens katalog (krok catalog, nyckel fortnox_repair_url). Tom sträng när kunden inte har den. */
function flow_fortnox_repair_url(): string
{
    $catalog = function_exists('flow_ext') ? flow_ext('catalog') : null;
    $fn = is_array($catalog) ? ($catalog['fortnox_repair_url'] ?? null) : null;

    return is_callable($fn) ? (string) $fn() : '';
}

function flow_error_is_fortnox_oauth(string $error): bool
{
    return (bool) preg_match('/fortnox\s*oauth|oauth\s*misslyckades|fortnox-token saknas|ingen kontakt med fortnox oauth|fortnox behöver kopplas om/i', $error);
}

/** Visningsnamn för Fortnox-bolagen: Hq → Huvudkontor, Branch → Filial. Okända värden lämnas orörda. */
function flow_fortnox_company_label(string $account): string
{
    $key = function_exists('flow_fortnox_token_account_key') ? flow_fortnox_token_account_key($account) : $account;

    return match ($key) {
        'Hq' => 'Huvudkontor',
        'Branch' => 'Filial',
        default => $account,
    };
}

/** Byter Hq/Branch mot visningsnamnet i Fortnox-omkopplingsfelen. Annan text ändras inte. */
function flow_fortnox_reconnect_text(string $text): string
{
    return (string) preg_replace_callback(
        '/(Fortnox behöver kopplas om för |Fortnox-token saknas för )(Hq|Branch)\b/',
        static fn (array $m): string => $m[1] . flow_fortnox_company_label($m[2]),
        $text
    );
}

/**
 * Omkopplingslänken för ett Fortnox-fel, eller null. Länken finns bara när kunden har Fortnox-config
 * och URL:en kommer från kundens katalog. Med $error: bara för ett Fortnox-oauth-/omkopplingsfel.
 */
function flow_fortnox_reconnect_url(?string $error = null): ?string
{
    if (!function_exists('flow_fortnox_config_path') || !is_file(flow_fortnox_config_path())) {
        return null;
    }
    if ($error !== null && !flow_error_is_fortnox_oauth($error)) {
        return null;
    }
    $url = flow_fortnox_repair_url();

    // URL-regeln hör till Flow (kunder/flow/fortnox_setup_url.php). Saknas den: ingen länk.
    return function_exists('flow_fortnox_setup_url_ok') && flow_fortnox_setup_url_ok($url) ? $url : null;
}

/** Extra JSON-fält för ett fel: reconnect_url när felet har omkopplingslänk. */
function flow_fortnox_reconnect_payload(string $error): array
{
    $url = flow_fortnox_reconnect_url($error);

    return $url === null ? [] : ['reconnect_url' => $url];
}

