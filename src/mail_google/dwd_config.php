<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Google Workspace domain-wide delegation (Mejlkonton PR6), konfig och scopes. Tjänstekontots nyckel-JSON ligger i
 * data/.private/secrets/google-dwd.json (0600, skrivs av deployen från FLOWSTACK_GOOGLE_DWD_KEY) och läses bara på delad
 * värd. Nyckeln returneras bara till anroparen i src/mail_google/dwd.php; den skrivs aldrig i logg, fel eller HTML.
 * Vilande: inga anropare i befintliga flöden. Utan giltig fil är hela vägen av.
 */

const FLOW_GOOGLE_DWD_TOKEN_URL = 'https://oauth2.googleapis.com/token';
/** Beslutade omfång (PLAN avsnitt 4). Bara dessa får begäras. */
const FLOW_GOOGLE_DWD_SCOPES = [
    'https://www.googleapis.com/auth/gmail.readonly',
    'https://www.googleapis.com/auth/gmail.send',
    'https://www.googleapis.com/auth/gmail.compose',
    'https://www.googleapis.com/auth/calendar.events',
    'https://www.googleapis.com/auth/contacts.readonly',
];

/**
 * Tick-kontext (CLI saknar HTTP_HOST, så flow_host_is_shared() är falskt): körs $fn inom den får DWD läsa sin konfiguration utan att
 * flow_host_is_shared() ändras för andra. Gäller bara CLI utan värdnamn; tenanten väljs fortfarande av tickens flow_tenant_enter().
 */
function flow_google_dwd_tick(callable $fn): mixed
{
    $prev = $GLOBALS['_FLOW_GOOGLE_DWD_TICK'] ?? null;
    $GLOBALS['_FLOW_GOOGLE_DWD_TICK'] = true;
    try {
        return $fn();
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_GOOGLE_DWD_TICK']);
        } else {
            $GLOBALS['_FLOW_GOOGLE_DWD_TICK'] = $prev;
        }
    }
}

function flow_google_dwd_host_ok(): bool
{
    if (PHP_SAPI === 'cli' && !empty($GLOBALS['_FLOW_GOOGLE_DWD_TICK']) && trim((string) ($_SERVER['HTTP_HOST'] ?? '')) === '') {
        return true;
    }

    return function_exists('flow_host_is_shared') && flow_host_is_shared();
}

/** Billig förkontroll (värd och fil finns, ingen tolkning): false → grinden är säkert stängd. Sant betyder inte att filen är giltig, det avgör flow_google_dwd_enabled(). */
function flow_google_dwd_file_present(): bool
{
    return flow_google_dwd_host_ok() && is_file(flow_data_dir() . '/secrets/google-dwd.json');
}

/** @return array{type:string,client_email:string,private_key:string,private_key_id:string,project_id:string,client_id:string}|null null när filen saknas, är ogiltig eller värden inte är delad. */
function flow_google_dwd_config(): ?array
{
    if (!flow_google_dwd_host_ok()) {
        return null;
    }
    $path = flow_data_dir() . '/secrets/google-dwd.json';
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $j = json_decode((string) file_get_contents($path), true);
    if (!is_array($j) || ($j['type'] ?? null) !== 'service_account') {
        return null;
    }
    $out = ['type' => 'service_account'];
    foreach (['client_email', 'private_key', 'private_key_id', 'project_id', 'client_id'] as $k) {
        $v = $j[$k] ?? null;
        if (!is_string($v) || $v === '' || strlen($v) > 5000) {
            return null;
        }
        $out[$k] = $v;
    }
    if (filter_var($out['client_email'], FILTER_VALIDATE_EMAIL) === false || openssl_pkey_get_private($out['private_key']) === false) {
        return null;
    }

    return $out;
}

function flow_google_dwd_enabled(): bool
{
    return flow_google_dwd_config() !== null;
}

/** Flowstacks tjänstekonto flowstack-dwd (GCP-projekt flowstack-mejl, Chefen 10/12). Inte hemligt: det är detta kundens admin klistrar in. */
const FLOW_GOOGLE_DWD_FLOWSTACK_CLIENT_ID = '102930147545337456978';

/** true när nyckelfilens klient-id är Flowstacks tjänstekonto. Kortet varnar annars, så att ingen kund godkänner fel id. */
function flow_google_dwd_client_id_is_flowstack(): bool
{
    return flow_google_dwd_client_id() === FLOW_GOOGLE_DWD_FLOWSTACK_CLIENT_ID;
}

/** Siffer-id som kundens Workspace-admin klistrar in under domänövergripande delegering. Inte hemligt. Null när av eller inte siffror. */
function flow_google_dwd_client_id(): ?string
{
    $id = flow_google_dwd_config()['client_id'] ?? null;

    return is_string($id) && preg_match('/^[0-9]{1,40}$/D', $id) === 1 ? $id : null;
}

/** Omfången kommaseparerade, till adminguidens kopieringsfält. */
function flow_google_dwd_scopes_csv(): string
{
    return implode(',', FLOW_GOOGLE_DWD_SCOPES);
}
