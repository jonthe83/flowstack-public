<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/fortnox_app_config.php';
require_once __DIR__ . '/fortnox_app_tokens.php';
require_once __DIR__ . '/fortnox_tokens.php';
require_once __DIR__ . '/fortnox_reconnect.php';
require_once __DIR__ . '/people.php'; // flow_is_admin (fail closed: ingen tyst function_exists-reserv)

/**
 * Aktivering av Flowstacks gemensamma Fortnox-app på kortet Fortnox (Inställningar → Integrationer), för alla kunder utan
 * egen Fortnox-uppsättning. Authorization code + PKCE (S256). Vilande utan data/.private/secrets/fortnox-app.json:
 * flow_fortnox_app_mode() är då falsk, kortet är exakt som förut och start, callback och disconnect gör ingenting
 * (ingen HTTP, ingen skrivning, ingen sessionsdata).
 *
 * - Redirect-URI är en ren sökväg (https://app.example.com/fortnox-callback.php, byggd från flow_primary_public_host(), aldrig
 *   från Host). Fortnox lägger själv till ?code=&state=. Samma adress är appens landningssida från appmarknaden.
 * - Tenant avgörs alltid av inloggningen (flow_tenant_config_tenant()), aldrig av $_GET/$_POST. Bara admin i tenanten.
 * - state (32 slumpbyte, engångs, i sessionen, SHA-256-hashat, bundet till tenant, 10 min; sessionen är själv per inloggning och överlever session_regenerate_id) och PKCE-verifier
 *   skapas vid start och raderas vid första callbacken med ett state. En callback utan giltigt state växlar aldrig en kod.
 * - Aktivering och callback bara på delad värd. Flows väg (fortnox_repair_url, egen fortnox_config.php, fortnox_tokens) vinner alltid.
 * Inga koder, verifier, tokens eller nycklar i HTML, flash, fel eller logg.
 */

const FLOW_FORTNOX_APP_SCOPE = 'customer order invoice article';
const FLOW_FORTNOX_APP_AUTH_URL = 'https://apps.fortnox.se/oauth-v1/auth';
const FLOW_FORTNOX_APP_STATE_KEY = 'flow_fortnox_app_state';
const FLOW_FORTNOX_APP_STATE_TTL = 600;
/** Kvittenserna som kortet kan visa efter en callback (vitlistan i SettingsPage; en länk får inte visa godtycklig text). */
const FLOW_FORTNOX_APP_FLASH_OK = 'Fortnox är anslutet.';
const FLOW_FORTNOX_APP_FLASH_FAIL = 'Fortnox-anslutningen kunde inte slutföras. Försök igen.';
const FLOW_FORTNOX_APP_FLASH_DENIED = 'Fortnox-anslutningen avbröts.';
const FLOW_FORTNOX_APP_FLASH_LANDING = 'Tryck på Aktivera på Fortnox-kortet för att ansluta Fortnox.';
const FLOW_FORTNOX_APP_FLASH_NA = 'Inte tillgänglig.';
const FLOW_FORTNOX_APP_FLASHES = [
    FLOW_FORTNOX_APP_FLASH_OK, FLOW_FORTNOX_APP_FLASH_FAIL, FLOW_FORTNOX_APP_FLASH_DENIED, FLOW_FORTNOX_APP_FLASH_LANDING,
];

/** Exakt den adress som är registrerad i Fortnox Developer Portal: ren sökväg, ingen query. */
function flow_fortnox_app_redirect_uri(): string
{
    return 'https://' . flow_primary_public_host() . '/fortnox-callback.php';
}

/** Sant när kunden redan har flows väg: reparationslänk i katalogen, egen fortnox_config.php eller en fortnox_tokens-rad. */
function flow_fortnox_app_legacy(): bool
{
    if (flow_fortnox_repair_url() !== '') {
        return true;
    }
    if (is_file(flow_fortnox_config_path())) {
        return true;
    }

    return flow_fortnox_tokens_present(flow_fortnox_tokens_load()) !== [];
}

/** Kortet visar appvägen: nyckeln finns och kunden har ingen egen uppsättning. Konfigkontrollen först: utan filen inga andra anrop. */
function flow_fortnox_app_mode(): bool
{
    return flow_fortnox_app_configured() && !flow_fortnox_app_legacy();
}

/** Aktivering och callback: appvägen och delad värd (kunden väljs av inloggningen, inte av värdnamnet). */
function flow_fortnox_app_activation_available(): bool
{
    return flow_fortnox_app_mode() && flow_host_is_shared();
}

function flow_fortnox_app_b64(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/** Skapar state och PKCE, sparar dem i sessionen och ger adressen hos Fortnox. '' när aktivering inte är tillgänglig. */
function flow_fortnox_app_begin(?int $now = null): string
{
    if (!flow_fortnox_app_activation_available() || flow_isolation_active() || !isset($_SESSION) || !is_array($_SESSION)) {
        return '';
    }
    $now = $now ?? flow_auth_now();
    $state = flow_fortnox_app_b64(random_bytes(32));
    $verifier = flow_fortnox_app_b64(random_bytes(48));
    flow_mfa_session_put(FLOW_FORTNOX_APP_STATE_KEY, [
        'h' => hash('sha256', $state), 'v' => $verifier, 't' => flow_tenant_config_tenant(), 'exp' => $now + FLOW_FORTNOX_APP_STATE_TTL,
    ]);

    return flow_fortnox_app_auth_url(flow_fortnox_app_config()['client_id'], $state, $verifier);
}

/** Ren URL-byggare (testas direkt): adressen hos Fortnox med PKCE S256. */
function flow_fortnox_app_auth_url(string $clientId, string $state, string $verifier): string
{
    return FLOW_FORTNOX_APP_AUTH_URL . '?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => flow_fortnox_app_redirect_uri(),
        'scope' => FLOW_FORTNOX_APP_SCOPE,
        'state' => $state,
        'access_type' => 'offline',
        'response_type' => 'code',
        'code_challenge' => flow_fortnox_app_b64(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986);
}

/**
 * Hämtar och raderar det sparade state-objektet (engångs, även när kontrollen misslyckas). Ger PKCE-verifiern,
 * eller null när det saknas, gått ut, hör till en annan tenant eller state inte stämmer.
 */
function flow_fortnox_app_take_state(string $state, ?int $now = null): ?string
{
    $p = isset($_SESSION) && is_array($_SESSION) ? ($_SESSION[FLOW_FORTNOX_APP_STATE_KEY] ?? null) : null;
    if ($p !== null) {
        flow_mfa_session_put(FLOW_FORTNOX_APP_STATE_KEY, null);
    }
    $now = $now ?? flow_auth_now();
    // Tenantkontexten som flow_secret_* sparar i (flow_tenant_id) och inloggningens tenant måste båda vara state-tenanten.
    $t = (int) ($p['t'] ?? 0);
    if (!is_array($p) || $state === '' || strlen($state) > 200 || !is_string($p['h'] ?? null) || !is_string($p['v'] ?? null)
        || (int) ($p['exp'] ?? 0) < $now || $t < 1 || $t !== flow_tenant_id() || $t !== flow_tenant_config_tenant()
        || !hash_equals($p['h'], hash('sha256', $state))) {
        return null;
    }

    return $p['v'];
}

/**
 * Tar emot svaret från Fortnox. Allt utom en lyckad växling är utan skrivning. Utan state (appmarknadens landningssida)
 * växlas aldrig en kod.
 *
 * @param array<string, mixed> $q $_GET
 * @return array{ok:bool,kind:string,msg:string} kind: ok|landing|denied|fail|na
 */
function flow_fortnox_app_callback(array $q, bool $admin, ?int $now = null): array
{
    $na = ['ok' => false, 'kind' => 'na', 'msg' => FLOW_FORTNOX_APP_FLASH_NA];
    if (!$admin || !flow_fortnox_app_activation_available()) {
        return $na;
    }
    $state = is_string($q['state'] ?? null) ? $q['state'] : '';
    if ($state === '') {
        return ['ok' => false, 'kind' => 'landing', 'msg' => FLOW_FORTNOX_APP_FLASH_LANDING];
    }
    $fail = ['ok' => false, 'kind' => 'fail', 'msg' => FLOW_FORTNOX_APP_FLASH_FAIL];
    $verifier = flow_fortnox_app_take_state($state, $now);
    if ($verifier === null) {
        return $fail;
    }
    if (isset($q['error'])) {
        return ['ok' => false, 'kind' => 'denied', 'msg' => FLOW_FORTNOX_APP_FLASH_DENIED];
    }
    $code = is_string($q['code'] ?? null) ? $q['code'] : '';
    if (preg_match('/\A[\x21-\x7E]{1,512}\z/', $code) !== 1) {
        return $fail;
    }
    $now = $now ?? time();
    try {
        $saved = flow_fortnox_app_tokens_with_lock(static function () use ($code, $verifier, $now): bool {
            $r = flow_fortnox_app_token_request([
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => flow_fortnox_app_redirect_uri(), 'code_verifier' => $verifier,
            ]);
            if (empty($r['ok']) || ($r['access_token'] ?? '') === '' || ($r['refresh_token'] ?? '') === '') {
                flow_log_app_error('fortnox', 'Fortnox OAuth (app): anslutningen misslyckades (' . flow_fortnox_app_scrub((string) ($r['detail'] ?? 'okänt'), [$code, $verifier]) . ')');

                return false;
            }
            $ttl = (int) ($r['expires_in'] ?? 0);

            // Ersätter hela raden: rensar rejected_* och retry_after från en tidigare koppling.
            return flow_fortnox_app_tokens_save([
                'refresh_token' => $r['refresh_token'], 'access_token' => $r['access_token'], 'expires_at' => $now + ($ttl > 0 ? $ttl : 3600),
                'scope' => (string) ($r['scope'] ?? ''), 'connected_at' => $now, 'connection_id' => bin2hex(random_bytes(8)),
            ]);
        });
    } catch (Throwable $e) {
        // Bara klass och kort rensad orsak; aldrig kod, verifier, token eller nyckel.
        flow_log_app_error('fortnox', 'Fortnox OAuth (app): callback föll (' . $e::class . ': ' . substr(flow_fortnox_app_scrub($e->getMessage(), [$code, $verifier]), 0, 120) . ')');

        return $fail;
    }

    return $saved ? ['ok' => true, 'kind' => 'ok', 'msg' => FLOW_FORTNOX_APP_FLASH_OK] : $fail;
}

/**
 * Ta bort kopplingen för den inloggade kunden: refresh-token återkallas hos Fortnox (bästa försök, under kundens lås) och
 * raden skrivs som [] lokalt under samma lås, oavsett resultat (inget raderas). Utan nyckel eller rad görs inget anrop.
 */
function flow_fortnox_app_disconnect(): string
{
    $cleared = null;
    if (flow_fortnox_app_configured() && !flow_isolation_active()) {
        try {
            // Återkallelse och rensning under samma lås: en samtidig token-uppdatering hinner inte skriva emellan.
            $cleared = flow_fortnox_app_tokens_with_lock(static function (): bool {
                try {
                    $refresh = flow_fortnox_app_str(flow_fortnox_app_tokens_load(true)['refresh_token'] ?? null);
                    if ($refresh !== '') {
                        flow_fortnox_app_revoke($refresh);
                    }
                } catch (Throwable $e) {
                    flow_log_app_error('fortnox', 'Fortnox OAuth (app): återkallelsen föll (' . $e::class . ': ' . substr(flow_fortnox_app_scrub($e->getMessage()), 0, 120) . ')');
                }

                return flow_fortnox_app_tokens_clear();
            });
        } catch (Throwable $e) {
            flow_log_app_error('fortnox', 'Fortnox OAuth (app): låset föll vid Ta bort (' . $e::class . ': ' . substr(flow_fortnox_app_scrub($e->getMessage()), 0, 120) . ')');
        }
    }

    // Låset gick inte att ta: rensa ändå (kunden ska alltid kunna ta bort kopplingen).
    $cleared ??= flow_fortnox_app_tokens_clear();

    return $cleared ? 'Fortnox är frånkopplat.' : 'Kunde inte ta bort.';
}

/**
 * Ingången fortnox-callback.php (efter bootstrap): redirect-URI och appmarknadens landningssida.
 * Utan nyckel, inloggning eller admin: bara en omdirigering till inloggningen, utan detaljer.
 * Kunden kommer alltid ur inloggningen; inget tenantfält läses ur förfrågan.
 *
 * @param array<string, mixed> $q $_GET
 */
function flow_fortnox_app_callback_entry(array $q): never
{
    $home = flow_url('index.php');
    if (!flow_fortnox_app_configured()) {
        flow_redirect($home); // vilande: ingen session, inget HTTP, ingen skrivning
    }
    flow_boot_session();
    flow_boot_store();
    if (!flow_auth_ok()) {
        flow_redirect($home);
    }
    flow_auth_bind_user(flow_auth_user_email());
    $admin = flow_is_admin();
    $r = flow_fortnox_app_callback($q, $admin);
    if ($r['kind'] === 'na') {
        flow_redirect($home);
    }
    flow_redirect(flow_url('index.php?p=installningar&flash=' . rawurlencode($r['msg']) . '#integrationer'));
}
