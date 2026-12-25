<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Flowstacks gemensamma Spiris-app (Spiris Bokföring & Fakturering, f.d. Visma eEkonomi): Client ID/Secret ur
 * data/.private/secrets/spiris-app.json (0600, samma mönster som fortnox-app.json; mall config/spiris-app.json.example).
 * Filen finns inte förrän Client ID finns: utan den är hela vägen avstängd. Endpoints och scope är inte hemligheter.
 * Värdena returneras bara till anroparen; de skrivs aldrig i fel, logg eller HTML. Fortnox och flow rörs inte.
 */

const FLOW_SPIRIS_APP_AUTHORIZE_URL = 'https://identity.vismaonline.com/connect/authorize';
const FLOW_SPIRIS_APP_TOKEN_URL = 'https://identity.vismaonline.com/connect/token';
const FLOW_SPIRIS_APP_REVOKE_URL = 'https://identity.vismaonline.com/connect/revocation';
const FLOW_SPIRIS_APP_API_BASE = 'https://eaccountingapi.vismaonline.com/v2/';
const FLOW_SPIRIS_APP_SCOPE = 'ea:api offline_access ea:sales';
const FLOW_SPIRIS_APP_REDIRECT_PATH = '/spiris-callback.php';

/** @return array{client_id:string,client_secret:string}|array{} Tomt när filen saknas eller är ogiltig (fail closed). */
function flow_spiris_app_config(): array
{
    $path = flow_data_dir() . '/secrets/spiris-app.json';
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $j = json_decode((string) file_get_contents($path), true);
    if (!is_array($j)) {
        return [];
    }
    $out = [];
    foreach (['client_id', 'client_secret'] as $k) {
        $v = $j[$k] ?? null;
        if (!is_string($v) || $v === '' || strlen($v) > 300 || preg_match('/\s/', $v) === 1 || str_starts_with($v, 'DIN_')) {
            return [];
        }
        $out[$k] = $v;
    }

    return $out;
}

/** Sant bara när Client ID och Secret är riktiga värden (inte tomma, inte platshållarna ur mallen). */
function flow_spiris_app_configured(): bool
{
    return flow_spiris_app_config() !== [];
}

/**
 * Valfritt fält "environment" i spiris-app.json: 'sandbox' bara när det står exakt så, annars 'production'. Slår inga URL:er om
 * (sandbox använder samma värdar, bara en annan klient); används av tools/spiris_sandbox_smoke.php så att produktionsklienten
 * aldrig kan användas av misstag. Mallen config/spiris-app.json.example har inte fältet.
 */
function flow_spiris_app_environment(): string
{
    $path = flow_data_dir() . '/secrets/spiris-app.json';
    $j = is_file($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

    return is_array($j) && ($j['environment'] ?? null) === 'sandbox' ? 'sandbox' : 'production';
}
