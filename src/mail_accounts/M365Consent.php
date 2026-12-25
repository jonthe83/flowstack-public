<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/M365App.php';
require_once __DIR__ . '/M365ConsentStates.php';
require_once __DIR__ . '/MailAccountsRepository.php';
require_once dirname(__DIR__) . '/inkorg_graph.php';
require_once dirname(__DIR__) . '/tenant_secrets.php';
require_once dirname(__DIR__) . '/people.php'; // flow_is_admin

/**
 * M365-samtycke med Flowstacks delade app (Mejlkonton PR3b). Kundadmin (tenant >= 2) skickas till Microsofts adminconsent;
 * callbacken (m365-callback.php) sparar kundens Entra-tenant-GUID. Vilande: avstängt utan giltig m365-app.json, inga anropare
 * i befintliga flöden, inget UI (kortet kommer i PR4). Tenant 1 (flow har egen app) nekas och rörs inte.
 *
 * - state: 32 slumpbyte (hex). Bara sha256(state) sparas, i tabellen mail_consent_states (egen liten tabell: callbacken
 *   känner inte tenanten förrän state slagits upp, så tenant_secrets (PK tenant_id, name) duger inte; samma tabell ger
 *   hastighetsgränsen). Engångs: consume() är en enda UPDATE som kräver oanvänd, ej utgången och sessionens tenant OCH person.
 * - Tenant och person kommer ur inloggningen och state-raden, aldrig ur URL:en. Microsofts «tenant» är data (GUID), inte identitet.
 * - Fas 1 (adminconsent-svaret): GUID:n i URL:en är osignerad och bevisar inget om vem som klickade. Därför skickas adminen vidare
 *   till Microsofts inloggning mot just den GUID:n (fas 2, nytt state bundet till GUID:n i tabellen). Bara id_token med tid ===
 *   GUID:n (kodinlösen på serversidan) visar att den inloggade hör till Entra-tenanten. Kund A kan alltså inte byta in kund B:s GUID.
 *   Fas 2 kräver också att id_token.wids har Global Administrator eller Privileged Role Administrator (de som kan ge samtycke till
 *   applikationsbehörigheter; saknas wids är svaret fail closed) och att app-tokenets roles har alla begärda applikationsbehörigheter
 *   (bevisar att en admin faktiskt gett samtycke). wids kommer bara med om appmanifestet har groupMembershipClaims = DirectoryRole.
 * - Egen app-rad (eller egen nyckelfil, kund 2) skrivs aldrig över: 'own_app'.
 * - Lyckat samtycke: app-token (client_credentials) mot den GUID:n, tid-claimet måste vara samma GUID (fail closed), global
 *   claim (FlowMailProviderClaims, provider 'm365') och först därefter raden 'm365' i tenant_secrets med shared_app=true
 *   (ingen client_secret i raden; flow_graph_config() fyller appens nycklar ur m365-app.json).
 * - Inga nätanrop i test: PHP_SAPI === 'cli' + $GLOBALS['_FLOW_M365_CONSENT_HTTP'] (callable(url, form): array{code, body}).
 */

const FLOW_M365_CONSENT_URL = 'https://login.microsoftonline.com/organizations/v2.0/adminconsent';
const FLOW_M365_REDIRECT_PATH = '/m365-callback.php';
const FLOW_M365_CONSENT_RATE = 10; // begin per tenant och timme
/**
 * Applikationsbehörigheterna samtycket begär; app-tokenets roles måste innehålla alla sju. Kravet gäller bara i flow_m365_consent_verify_token
 * (ny koppling och «Uppdatera behörigheter»). Efter kopplingen kontrolleras aldrig dessa roller: en kund med bara de fem äldre
 * fungerar vidare (mejl, utskick, kalender, kontakter) och får meddelandet «godkänn igen» bara i «Lägg till brevlåda» (Graph 403).
 */
const FLOW_M365_ROLES = ['Mail.Read', 'Mail.Send', 'Mail.ReadWrite', 'Calendars.ReadWrite', 'Contacts.Read', 'Organization.Read.All', 'User.Read.All'];
/** Entra-roller som kan ge samtycke till applikationsbehörigheter: Global Administrator, Privileged Role Administrator. */
const FLOW_M365_ADMIN_WIDS = ['62e90394-69f5-4237-9190-012177145e10', 'e8611ab8-c189-46e8-94e1-60213ab1f814'];
const FLOW_M365_GUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
/** Kvittenserna för kortet i PR4 (vitlista; en länk får inte visa godtycklig text). Microsofts egna feltexter visas aldrig. */
const FLOW_M365_FLASH_OK = 'Microsoft 365 är anslutet.';
const FLOW_M365_FLASH_FAIL = 'Microsoft 365-anslutningen kunde inte slutföras. Försök igen om en stund.';
const FLOW_M365_FLASH_DENIED = 'Microsoft 365-anslutningen avbröts.';
const FLOW_M365_FLASH_CLAIMED = 'Den här Microsoft 365-organisationen kan inte kopplas just nu.';
const FLOW_M365_FLASH_GUID_CHANGED = 'Kontot är kopplat till en annan Microsoft-organisation. Koppla från först.';
/** Vitlistan för ?flash= på Inställningar (SettingsPage): bara dessa texter visas efter omdirigering från m365-callback.php. */
const FLOW_M365_FLASHES = [FLOW_M365_FLASH_OK, FLOW_M365_FLASH_FAIL, FLOW_M365_FLASH_DENIED, FLOW_M365_FLASH_CLAIMED, FLOW_M365_FLASH_GUID_CHANGED];

function flow_m365_consent_pdo(?PDO $pdo): ?PDO
{
    return $pdo ?? (function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null);
}

/** Exakt den adress som ska vara registrerad i Entra: byggd ur delade värden, aldrig ur Host. */
function flow_m365_redirect_uri(): string
{
    $host = function_exists('flow_primary_public_host') ? flow_primary_public_host() : '';
    return $host !== '' ? ('https://' . $host . FLOW_M365_REDIRECT_PATH) : '';
}

/** Kundens egen app-rad eller egen nyckelfil (kund 2): samtycket skriver aldrig över den. Oläsbar rad räknas som egen. Körs i kundens tenant-kontext. */
function flow_m365_has_own_app(): bool
{
    flow_graph_config(); // importerar kundens egna nyckelfil till raden först (annars skrivs den över av filen senare)
    flow_secret_reopen_pdo();
    $r = flow_secret_lookup('m365', false);
    if ($r['status'] === 'error') {
        return true;
    }
    $v = $r['status'] === 'ok' && is_array($r['value']) ? $r['value'] : [];

    return ($v['shared_app'] ?? false) !== true && trim((string) ($v['client_secret'] ?? '')) !== '';
}

/**
 * Startar samtycket. $tenant och $personId kommer ur inloggningen (anroparen), aldrig ur förfrågan.
 *
 * @return array{ok: bool, url?: string, error?: string}
 */
function flow_m365_consent_begin(int $tenant, string $personId, ?PDO $pdo = null, ?int $now = null): array
{
    // Single-tenant open-source edition: tenant 1 is allowed to connect Entra ID / M365.
    $app = flow_m365_app_config();
    if ($tenant < 1 || $app === null) {
        return ['ok' => false, 'error' => $tenant < 1 ? 'invalid_tenant' : 'disabled'];
    }
    if (flow_tenant_config_tenant() !== $tenant) {
        return ['ok' => false, 'error' => 'unavailable']; // som disconnect: fel kontext är ett nej, inte ett state
    }
    if (flow_m365_has_own_app()) {
        return ['ok' => false, 'error' => 'own_app'];
    }
    $personId = trim($personId);
    $pdo = flow_m365_consent_pdo($pdo);
    if ($personId === '' || strlen($personId) > 64 || !$pdo instanceof PDO) {
        return ['ok' => false, 'error' => $personId === '' || strlen($personId) > 64 ? 'invalid_person' : 'unavailable'];
    }
    $now ??= time();
    $states = new FlowM365ConsentStates($pdo);
    // shortcut: räkna-sedan-skriv är inte atomärt, så två samtidiga begin kan ge 11. Ingen skada: gränsen är missbruksskydd.
    if ($states->recent($tenant, $now) >= FLOW_M365_CONSENT_RATE) {
        return ['ok' => false, 'error' => 'rate_limited'];
    }
    $state = bin2hex(random_bytes(32));
    $states->add($tenant, $personId, hash('sha256', $state), $now);

    return ['ok' => true, 'url' => FLOW_M365_CONSENT_URL . '?' . http_build_query([
        'client_id' => $app['client_id'],
        'scope' => 'https://graph.microsoft.com/.default',
        'redirect_uri' => flow_m365_redirect_uri(),
        'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986)];
}

/** @return array{code:int, body:array<string,mixed>} */
function flow_m365_consent_http(string $url, array $form): array
{
    $hook = PHP_SAPI === 'cli' ? ($GLOBALS['_FLOW_M365_CONSENT_HTTP'] ?? null) : null;
    if (is_callable($hook)) {
        return $hook($url, $form);
    }

    return flow_graph_http('POST', $url, null, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($form));
}

/** Claims ur en JWT utan signaturkontroll (egen token direkt från Microsoft över TLS). [] vid fel format. */
function flow_m365_jwt_claims(string $jwt): array
{
    $p = explode('.', $jwt);
    if (count($p) !== 3) {
        return [];
    }
    $j = json_decode((string) base64_decode(strtr($p[1], '-_', '+/'), false), true);

    return is_array($j) ? $j : [];
}

/** Tid-claimet (tid) ur en JWT. null vid fel format. */
function flow_m365_jwt_tid(string $jwt): ?string
{
    $tid = flow_m365_jwt_claims($jwt)['tid'] ?? null;

    return is_string($tid) ? strtolower($tid) : null;
}

/** Sant bara om $have är en lista som innehåller minst ett (any) eller alla (!any) av $want. Skiftlägesokänsligt. */
function flow_m365_claim_list_has(mixed $have, array $want, bool $any): bool
{
    if (!is_array($have)) {
        return false;
    }
    $have = array_map(static fn ($v): string => is_string($v) ? strtolower($v) : '', $have);
    $want = array_map('strtolower', $want);
    $hit = array_intersect($want, $have);

    return $any ? $hit !== [] : count($hit) === count($want);
}

/** App-token mot kundens Entra-tenant, bara om tokenets tid är just GUID:n och roles har alla begärda applikationsbehörigheter (admin har samtyckt). Fail closed: false vid varje fel. Token används inte vidare här. */
function flow_m365_consent_verify_token(string $guid): bool
{
    $app = flow_m365_app_config();
    if ($app === null || preg_match(FLOW_M365_GUID_RE, $guid) !== 1) {
        return false;
    }
    try {
        $r = flow_m365_consent_http('https://login.microsoftonline.com/' . $guid . '/oauth2/v2.0/token', [
            'client_id' => $app['client_id'], 'client_secret' => $app['client_secret'],
            'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials',
        ]);
    } catch (Throwable) {
        return false;
    }
    $t = $r['body']['access_token'] ?? null;

    return (int) ($r['code'] ?? 0) === 200 && is_string($t) && flow_m365_jwt_tid($t) === $guid
        && flow_m365_claim_list_has(flow_m365_jwt_claims($t)['roles'] ?? null, FLOW_M365_ROLES, false);
}

/** Fas 2: löser in koden mot kundens Entra-tenant; sant bara om id_token har tid === GUID och wids med en adminroll (FLOW_M365_ADMIN_WIDS). Saknas wids: false. */
function flow_m365_consent_identity(string $guid, string $code): bool
{
    $app = flow_m365_app_config();
    if ($app === null || preg_match(FLOW_M365_GUID_RE, $guid) !== 1 || $code === '' || strlen($code) > 4096) {
        return false;
    }
    try {
        $r = flow_m365_consent_http('https://login.microsoftonline.com/' . $guid . '/oauth2/v2.0/token', [
            'client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'grant_type' => 'authorization_code',
            'code' => $code, 'redirect_uri' => flow_m365_redirect_uri(), 'scope' => 'openid',
        ]);
    } catch (Throwable) {
        return false;
    }
    $t = $r['body']['id_token'] ?? null;

    return (int) ($r['code'] ?? 0) === 200 && is_string($t) && flow_m365_jwt_tid($t) === $guid
        && flow_m365_claim_list_has(flow_m365_jwt_claims($t)['wids'] ?? null, FLOW_M365_ADMIN_WIDS, true);
}

/**
 * Callbacken (två steg, se filhuvudet). $tenant och $personId är sessionens (inloggningen); state-raden måste höra till exakt dem.
 * Körs i kundens tenant-kontext (flow_tenant_config_tenant() === $tenant), annars 'wrong_tenant'.
 * Kind: ok | fail | denied | redirect (fas 1 klar, 'url' är Microsofts inloggning) | na (vilande).
 *
 * @param array<string, mixed> $q $_GET
 * @return array{ok: bool, kind: string, msg: string, error?: string, url?: string}
 */
function flow_m365_consent_callback(array $q, int $tenant, string $personId, ?PDO $pdo = null, ?int $now = null): array
{
    $fail = static fn (string $e, string $msg = FLOW_M365_FLASH_FAIL): array => ['ok' => false, 'kind' => 'fail', 'msg' => $msg, 'error' => $e];
    if (!flow_m365_app_enabled()) {
        return ['ok' => false, 'kind' => 'na', 'msg' => '', 'error' => 'disabled'];
    }
    $pdo = flow_m365_consent_pdo($pdo);
    $state = $q['state'] ?? null;
    $personId = trim($personId);
    if ($tenant < 1 || $personId === '' || !$pdo instanceof PDO || !is_string($state) || preg_match('/^[0-9a-f]{64}$/D', $state) !== 1) {
        return $fail('invalid_state');
    }
    $now ??= time();
    $hash = hash('sha256', $state);
    $states = new FlowM365ConsentStates($pdo);
    $bound = $states->consume($tenant, $personId, $hash, $now); // '' = fas 1, annars GUID:n som fas 1 bundit
    if ($bound === null) {
        return $fail('invalid_state'); // okänt, utgånget, återanvänt eller annan tenant/person
    }
    if (flow_tenant_config_tenant() !== $tenant) {
        return $fail('wrong_tenant');
    }
    if (isset($q['error'])) {
        return ['ok' => false, 'kind' => 'denied', 'msg' => FLOW_M365_FLASH_DENIED, 'error' => 'denied']; // error_description visas aldrig
    }
    if (flow_m365_has_own_app()) {
        return $fail('own_app');
    }
    $app = flow_m365_app_config();
    if ($bound === '') { // fas 1: adminconsent-svaret. GUID:n är bara ett påstående; bevisa det via inloggning hos Microsoft.
        $guid = is_string($q['tenant'] ?? null) ? strtolower($q['tenant']) : '';
        if ($app === null || strtolower((string) ($q['admin_consent'] ?? '')) !== 'true' || preg_match(FLOW_M365_GUID_RE, $guid) !== 1) {
            return $fail('bad_response');
        }
        if ($guid === flow_m365_home_tenant_id()) {
            return $fail('claimed_by_other', FLOW_M365_FLASH_CLAIMED); // Flowstacks egen Entra-organisation kan ingen kund koppla (ingen ägaruppgift)
        }
        $state2 = bin2hex(random_bytes(32));
        $states->add($tenant, $personId, hash('sha256', $state2), $now, $guid);

        return ['ok' => true, 'kind' => 'redirect', 'msg' => '', 'url' => 'https://login.microsoftonline.com/' . $guid . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => $app['client_id'], 'response_type' => 'code', 'response_mode' => 'query', 'scope' => 'openid',
            'redirect_uri' => flow_m365_redirect_uri(), 'state' => $state2, 'prompt' => 'login',
        ], '', '&', PHP_QUERY_RFC3986)];
    }
    // Fas 2: $bound är GUID:n från fas 1. Koden löses in mot just den; tid i id_token måste vara den (annars hör adminen inte dit).
    $guid = $bound;
    if ($guid === flow_m365_home_tenant_id()) {
        return $fail('claimed_by_other', FLOW_M365_FLASH_CLAIMED); // djupförsvar: fas 1 släpper aldrig igenom den, men ett manipulerat state-bundet GUID ska också nekas
    }
    $code = $q['code'] ?? null;
    if (!is_string($code) || !flow_m365_consent_identity($guid, $code)) {
        return $fail('identity_failed');
    }
    if (!flow_m365_consent_verify_token($guid)) {
        return $fail('token_failed'); // kan dröja någon minut efter samtycket: kunden startar om
    }
    flow_secret_reopen_pdo();
    $old = flow_secret_lookup('m365', false);
    $oldV = $old['status'] === 'ok' && is_array($old['value']) ? $old['value'] : [];
    // Aktiv koppling till en annan Microsoft-organisation byts aldrig här (spärr och brevlådor rörs inte): koppla från först.
    if (($oldV['shared_app'] ?? false) === true && ($oldV['disabled'] ?? false) !== true
        && preg_match(FLOW_M365_GUID_RE, strtolower((string) ($oldV['tenant_id'] ?? ''))) === 1 && strtolower((string) $oldV['tenant_id']) !== $guid) {
        return $fail('guid_changed', FLOW_M365_FLASH_GUID_CHANGED);
    }
    $claims = new FlowMailProviderClaims($pdo);
    $c = $claims->claimPending($tenant, 'm365', $guid, $hash);
    if (empty($c['ok'])) {
        return $fail($c['error'] ?? 'claim_failed', ($c['error'] ?? '') === 'claimed_by_other' ? FLOW_M365_FLASH_CLAIMED : FLOW_M365_FLASH_FAIL);
    }
    $fresh = empty($c['already_verified']); // bara en claim som skapades här får släppas vid sparfel
    if ($fresh && !$claims->markVerified($tenant, 'm365', $guid, $hash)) {
        return $fail('claimed_by_other', FLOW_M365_FLASH_CLAIMED);
    }
    $oldState = (string) ($oldV['client_state'] ?? '');
    // Nytt godkännande av samma aktiva organisation behåller connected_at (annars hoppas mejl över som kom emellan); brevlådorna rörs inte här.
    $sameOrg = ($oldV['shared_app'] ?? false) === true && ($oldV['disabled'] ?? false) !== true && strtolower((string) ($oldV['tenant_id'] ?? '')) === $guid && (int) ($oldV['connected_at'] ?? 0) > 0;
    $saved = flow_secret_put('m365', [
        'tenant_id' => $guid, 'shared_app' => true, 'disabled' => false,
        'client_state' => preg_match('/^[0-9a-f]{48}$/D', $oldState) === 1 ? $oldState : bin2hex(random_bytes(24)),
        'connected_at' => $sameOrg ? (int) $oldV['connected_at'] : $now, 'saved_at' => date('c'),
    ]);
    if (!$saved) {
        if ($fresh) {
            $claims->release($tenant, 'm365', $guid); // ingen rad sparades: spärren ska inte stå kvar
        }

        return $fail('save_failed');
    }
    $oldGuid = strtolower((string) ($oldV['tenant_id'] ?? ''));
    if (($oldV['shared_app'] ?? false) === true && $oldGuid !== $guid && preg_match(FLOW_M365_GUID_RE, $oldGuid) === 1) {
        $claims->release($tenant, 'm365', $oldGuid); // återkoppling till annan Entra-tenant: den gamla ska inte stå låst för andra
    }
    flow_graph_token_forget();
    flow_secret_delete('m365_token'); // token-cachen är inte nyckelad per GUID

    return ['ok' => true, 'kind' => 'ok', 'msg' => FLOW_M365_FLASH_OK];
}

/**
 * Kopplar från: släpper claim och stänger raden (shared_app + disabled, inget raderas; flow_graph_config() ger då tomt).
 * Körs i kundens tenant-kontext. Prenumerationerna och brevlådorna stängs av
 * flow_m365_disconnect_all() (M365Mailboxes.php), som kortet anropar; den här funktionen rör bara raden och claimen.
 *
 * @return array{ok: bool, error?: string}
 */
function flow_m365_disconnect(int $tenant, ?PDO $pdo = null): array
{
    if ($tenant < 1) {
        return ['ok' => false, 'error' => 'not_for_tenant'];
    }
    $pdo = flow_m365_consent_pdo($pdo);
    if (flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'unavailable'];
    }
    flow_secret_reopen_pdo();
    $row = flow_secret_lookup('m365', false);
    $v = $row['status'] === 'ok' && is_array($row['value']) ? $row['value'] : [];
    if (($v['shared_app'] ?? false) !== true) {
        return ['ok' => false, 'error' => 'not_connected']; // kundens egna app-rad rörs aldrig här
    }
    if (!flow_secret_put('m365', ['disabled' => true, 'disabled_at' => date('c')] + $v)) {
        return ['ok' => false, 'error' => 'save_failed'];
    }
    (new FlowMailProviderClaims($pdo))->release($tenant, 'm365', (string) ($v['tenant_id'] ?? ''));
    flow_graph_token_forget();
    flow_secret_delete('m365_token');

    return ['ok' => true];
}

/** Ingången m365-callback.php (efter bootstrap). Tenant och person ur inloggningen; inget ur förfrågan. */
function flow_m365_consent_callback_entry(array $q): never
{
    $home = flow_url('index.php');
    if (!flow_m365_app_enabled()) {
        flow_redirect($home); // vilande: ingen session, ingen skrivning
    }
    flow_boot_session();
    flow_boot_store();
    if (!flow_auth_ok()) {
        flow_redirect($home);
    }
    flow_auth_bind_user(flow_auth_user_email());
    $p = flow_auth_user_person();
    $r = flow_is_admin() && is_array($p) ? flow_m365_consent_callback($q, flow_tenant_config_tenant(), (string) ($p['id'] ?? '')) : ['kind' => 'na', 'msg' => ''];
    if ($r['kind'] === 'na') {
        flow_redirect($home);
    }
    if ($r['kind'] === 'redirect') {
        flow_redirect((string) $r['url']); // fas 2: Microsofts inloggning mot kundens GUID
    }
    flow_redirect(flow_url('index.php?p=installningar&flash=' . rawurlencode($r['msg']) . '#integrationer'));
}
