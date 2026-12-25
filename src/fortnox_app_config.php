<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Flowstacks gemensamma Fortnox-app: Client ID/Secret ur data/.private/secrets/fortnox-app.json (0600, skrivs av deploy,
 * samma mönster som google-login.json; mall config/fortnox-app.json.example). Filen finns inte förrän Client ID finns:
 * utan den är hela vägen avstängd. Redirect-URI och scope är inte hemligheter och ligger i src/fortnox_app_oauth.php.
 * Värdena returneras bara till anroparen; de skrivs aldrig i fel, logg eller HTML. Flows privata väg rörs inte.
 */

/** @return array{client_id:string,client_secret:string}|array{} Tomt när filen saknas eller är ogiltig (fail closed). */
function flow_fortnox_app_config(): array
{
    $path = flow_data_dir() . '/secrets/fortnox-app.json';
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
function flow_fortnox_app_configured(): bool
{
    return flow_fortnox_app_config() !== [];
}
