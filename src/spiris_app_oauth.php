<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/spiris_app_config.php';
require_once __DIR__ . '/spiris_app_tokens.php';
require_once __DIR__ . '/people.php'; // flow_is_admin (fail closed: ingen tyst function_exists-reserv)
require_once __DIR__ . '/tenant_secrets.php'; // huvudnyckeln (flow_secret_master_key_read) för PKCE-verifiern
require_once __DIR__ . '/spiris/SpirisAPI.php'; // scope-koll (probeRead) när tokensvaret saknar scope

/**
 * Aktivering av Flowstacks gemensamma Spiris-app på kortet Spiris (Inställningar → Integrationer). Authorization code
 * med PKCE (S256) och state; klienthemligheten och bindningen till tenant och inloggning bär resten av skyddet. Vilande utan data/.private/secrets/spiris-app.json:
 * flow_spiris_app_mode() är då falsk, inget kort visas och start, callback och disconnect gör ingenting
 * (ingen HTTP, ingen skrivning, ingen sessionsdata).
 *
 * - Redirect-URI är en ren sökväg (https://app.example.com/spiris-callback.php, byggd från FLOW_SHARED_HOSTS[0], aldrig från Host).
 * - Tenant avgörs alltid av inloggningen (flow_tenant_config_tenant()), aldrig av $_GET/$_POST. Bara admin i tenanten.
 * - state (32 slumpbyte, engångs, i sessionen, SHA-256-hashat, bundet till tenant, 10 min) skapas vid start och raderas vid
 *   första callbacken med ett state. En callback utan giltigt state växlar aldrig en kod.
 * - PKCE: code_verifier (32 slumpbyte, base64url, 43 tecken) skapas vid start och sparas bara krypterad (secretbox, nyckel härledd ur
 *   huvudnyckeln) i state-objektet, bundet till state-hashen. Callbacken skickar den i kodväxlingen och aldrig i refresh. Saknas den,
 *   går den inte att öppna eller har fel format växlas ingen kod (fail closed). Verifiern loggas och visas aldrig.
 * - Aktivering och callback bara på delad värd. Spiris har ingen flow-väg: ingen legacy-gren.
 * Inga koder, tokens eller nycklar i HTML, flash, fel eller logg.
 */

const FLOW_SPIRIS_APP_STATE_KEY = 'flow_spiris_app_state';
const FLOW_SPIRIS_APP_STATE_TTL = 600;
const FLOW_SPIRIS_APP_ACR = 'service:44643EB1-3F76-4C1C-A672-402AE8085934';
/** Kvittenserna som kortet kan visa efter en callback (vitlistan i SettingsPage; en länk får inte visa godtycklig text). */
const FLOW_SPIRIS_APP_FLASH_OK = 'Spiris är anslutet.';
const FLOW_SPIRIS_APP_FLASH_FAIL = 'Spiris-anslutningen kunde inte slutföras. Försök igen.';
const FLOW_SPIRIS_APP_FLASH_DENIED = 'Spiris-anslutningen avbröts.';
const FLOW_SPIRIS_APP_FLASH_LANDING = 'Tryck på Aktivera på Spiris-kortet för att ansluta Spiris.';
const FLOW_SPIRIS_APP_FLASH_NO_SALES = 'Spiris gav inte behörigheten ea:sales. Kopplingen sparades inte.';
const FLOW_SPIRIS_APP_FLASH_NA = 'Inte tillgänglig.';
const FLOW_SPIRIS_APP_FLASH_START_FAIL = 'Spiris-aktiveringen kunde inte startas. Ladda om sidan och försök igen.';
const FLOW_SPIRIS_APP_FLASHES = [
    FLOW_SPIRIS_APP_FLASH_OK, FLOW_SPIRIS_APP_FLASH_FAIL, FLOW_SPIRIS_APP_FLASH_DENIED, FLOW_SPIRIS_APP_FLASH_LANDING,
    FLOW_SPIRIS_APP_FLASH_NO_SALES,
];

/** Exakt den adress som ska vara registrerad hos Spiris: ren sökväg, ingen query. */
function flow_spiris_app_redirect_uri(): string
{
    $host = function_exists('flow_primary_public_host') ? flow_primary_public_host() : '';
    return $host !== '' ? ('https://' . $host . FLOW_SPIRIS_APP_REDIRECT_PATH) : '';
}

/** Kortet visar appvägen när nyckeln finns. Ingen legacy-gren: Spiris har ingen flow-väg. */
function flow_spiris_app_mode(): bool
{
    return flow_spiris_app_configured();
}

/** Aktivering och callback: appvägen och delad värd (kunden väljs av inloggningen, inte av värdnamnet). */
function flow_spiris_app_activation_available(): bool
{
    return flow_spiris_app_mode() && flow_host_is_shared();
}

/** RFC 7636: verifiern är 43–128 tecken ur A-Z a-z 0-9 - . _ ~. */
const FLOW_SPIRIS_APP_PKCE_RE = '/\A[A-Za-z0-9\-._~]{43,128}\z/';

function flow_spiris_app_b64url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/** Egen delnyckel (domänseparerad) ur samma huvudnyckel som tokenraden i tenant_secrets. null utan sodium eller nyckel (fail closed). */
function flow_spiris_app_pkce_key(): ?string
{
    if (!function_exists('sodium_crypto_secretbox')) {
        return null;
    }
    $k = flow_secret_master_key_read();

    return $k === null ? null : hash_hmac('sha256', 'flowstack-spiris-pkce-v1', $k, true);
}

/** Krypterar verifiern (secretbox, slumpad nonce). Klartexten är state-hashen + verifiern, så ett objekt inte kan flyttas till ett annat state. '' vid fel. */
function flow_spiris_app_pkce_seal(string $verifier, string $stateHash): string
{
    $key = flow_spiris_app_pkce_key();
    if ($key === null) {
        return '';
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = $stateHash . $verifier;
    $sealed = base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    sodium_memzero($plain);

    return $sealed;
}

/** Öppnar verifiern. null om den saknas, inte går att dekryptera, hör till ett annat state eller har fel format. */
function flow_spiris_app_pkce_open(mixed $sealed, string $stateHash): ?string
{
    $key = flow_spiris_app_pkce_key();
    $raw = is_string($sealed) && $sealed !== '' && strlen($sealed) <= 1024 ? base64_decode($sealed, true) : false;
    $nl = defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES') ? SODIUM_CRYPTO_SECRETBOX_NONCEBYTES : 24;
    if ($key === null || !is_string($raw) || strlen($raw) <= $nl) {
        return null;
    }
    $plain = sodium_crypto_secretbox_open(substr($raw, $nl), substr($raw, 0, $nl), $key);
    if (!is_string($plain) || !str_starts_with($plain, $stateHash)) {
        return null;
    }
    $v = substr($plain, strlen($stateHash));

    return preg_match(FLOW_SPIRIS_APP_PKCE_RE, $v) === 1 ? $v : null;
}

/** Skapar state och PKCE-verifier, sparar state-hashen och den krypterade verifiern i sessionen och ger adressen hos Spiris. '' när aktivering inte är tillgänglig. */
function flow_spiris_app_begin(?int $now = null): string
{
    if (!flow_spiris_app_activation_available() || flow_isolation_active() || !isset($_SESSION) || !is_array($_SESSION)) {
        return '';
    }
    $now = $now ?? flow_auth_now();
    $state = flow_spiris_app_b64url(random_bytes(32));
    $verifier = flow_spiris_app_b64url(random_bytes(32));
    $hash = hash('sha256', $state);
    $sealed = flow_spiris_app_pkce_seal($verifier, $hash);
    if ($sealed === '') {
        flow_log_app_error('spiris', 'Spiris OAuth (app): PKCE-verifier kunde inte sparas (huvudnyckel eller sodium saknas)');
        flow_mfa_session_put(FLOW_SPIRIS_APP_STATE_KEY, null);

        return ''; // fail closed: ingen anslutning utan PKCE, och inget state lämnas kvar
    }
    flow_mfa_session_put(FLOW_SPIRIS_APP_STATE_KEY, [
        'h' => $hash, 't' => flow_tenant_config_tenant(), 'exp' => $now + FLOW_SPIRIS_APP_STATE_TTL, 'v' => $sealed,
    ]);

    return flow_spiris_app_auth_url(flow_spiris_app_config()['client_id'], $state, flow_spiris_app_b64url(hash('sha256', $verifier, true)));
}

/**
 * Sidan som skickar användaren vidare till Spiris, eller '' om adressen inte är Spiris authorize-URL.
 * Svaret på POST Aktivera är 200 med meta refresh, aldrig 303: CSP form-action 'self' får webbläsaren att tyst
 * blockera en extern omdirigering efter en formulärinskickning. Ingen inline-JS, ingen hemlighet i sidan.
 */
function flow_spiris_app_continue_html(string $url): string
{
    if (!str_starts_with($url, FLOW_SPIRIS_APP_AUTHORIZE_URL . '?') || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url) === 1) {
        return '';
    }
    $u = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

    return '<!doctype html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><meta http-equiv="refresh" content="0;url=' . $u . '"><title>Vidare till Spiris</title></head>'
        . '<body><p>Du skickas vidare till Spiris …</p><p><a href="' . $u . '">Fortsätt till Spiris</a></p></body></html>';
}

/** Skriver sidan ovan som HTTP 200 (ingen Location-header) och avslutar. Ogiltig adress: 500 utan vidarehopp. */
function flow_spiris_app_continue_page(string $url): never
{
    $html = flow_spiris_app_continue_html($url);
    http_response_code($html === '' ? 500 : 200);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo $html === '' ? 'Spiris-aktiveringen kunde inte startas.' : $html;
    flow_finish_http_response();
    exit;
}

/** Ren URL-byggare (testas direkt). $codeChallenge = base64url(sha256(verifier)), metod S256. */
function flow_spiris_app_auth_url(string $clientId, string $state, string $codeChallenge): string
{
    return FLOW_SPIRIS_APP_AUTHORIZE_URL . '?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => flow_spiris_app_redirect_uri(),
        'scope' => FLOW_SPIRIS_APP_SCOPE,
        'state' => $state,
        'response_type' => 'code',
        'prompt' => 'select_account',
        'acr_values' => FLOW_SPIRIS_APP_ACR,
        'code_challenge' => $codeChallenge,
        'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986);
}

/**
 * Hämtar och raderar det sparade state-objektet (engångs, även när kontrollen misslyckas). Sant bara när det finns,
 * inte gått ut, hör till aktuell tenant och inloggning och state stämmer. $verifier får den öppnade PKCE-verifiern, eller
 * null när den saknas eller inte går att använda (anroparen växlar då ingen kod).
 */
function flow_spiris_app_take_state(string $state, ?int $now = null, ?string &$verifier = null): bool
{
    $verifier = null;
    $p = isset($_SESSION) && is_array($_SESSION) ? ($_SESSION[FLOW_SPIRIS_APP_STATE_KEY] ?? null) : null;
    if ($p !== null) {
        flow_mfa_session_put(FLOW_SPIRIS_APP_STATE_KEY, null);
    }
    $now = $now ?? flow_auth_now();
    // Tenantkontexten som flow_secret_* sparar i (flow_tenant_id) och inloggningens tenant måste båda vara state-tenanten.
    $t = (int) ($p['t'] ?? 0);

    $ok = is_array($p) && $state !== '' && strlen($state) <= 200 && is_string($p['h'] ?? null)
        && (int) ($p['exp'] ?? 0) >= $now && $t >= 1 && $t === flow_tenant_id() && $t === flow_tenant_config_tenant()
        && hash_equals($p['h'], hash('sha256', $state));
    if ($ok) {
        $verifier = flow_spiris_app_pkce_open($p['v'] ?? null, $p['h']);
    }

    return $ok;
}

/**
 * Tar emot svaret från Spiris. Allt utom en lyckad växling är utan skrivning. Utan state växlas aldrig en kod.
 *
 * @param array<string, mixed> $q $_GET
 * @return array{ok:bool,kind:string,msg:string} kind: ok|landing|denied|fail|na
 */
function flow_spiris_app_callback(array $q, bool $admin, ?int $now = null): array
{
    $na = ['ok' => false, 'kind' => 'na', 'msg' => FLOW_SPIRIS_APP_FLASH_NA];
    if (!$admin || !flow_spiris_app_activation_available()) {
        return $na;
    }
    $state = is_string($q['state'] ?? null) ? $q['state'] : '';
    if ($state === '') {
        return ['ok' => false, 'kind' => 'landing', 'msg' => FLOW_SPIRIS_APP_FLASH_LANDING];
    }
    $fail = ['ok' => false, 'kind' => 'fail', 'msg' => FLOW_SPIRIS_APP_FLASH_FAIL];
    $verifier = null;
    if (!flow_spiris_app_take_state($state, $now, $verifier)) {
        return $fail;
    }
    if (isset($q['error'])) {
        return ['ok' => false, 'kind' => 'denied', 'msg' => FLOW_SPIRIS_APP_FLASH_DENIED];
    }
    $code = is_string($q['code'] ?? null) ? $q['code'] : '';
    if (preg_match('/\A[\x21-\x7E]{1,512}\z/', $code) !== 1) {
        return $fail;
    }
    if ($verifier === null) {
        // Fast orsak, ingen kod eller verifier i loggen. Gäller även en anslutning påbörjad före PKCE: användaren får försöka igen.
        flow_log_app_error('spiris', 'Spiris OAuth (app): PKCE-verifier saknas eller ogiltig, ingen kodväxling');

        return $fail;
    }
    $now = $now ?? flow_auth_now();
    $noSales = false;
    try {
        $saved = flow_spiris_app_tokens_with_lock(static function () use ($code, $verifier, $now, &$noSales): bool {
            $r = flow_spiris_app_token_request([
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => flow_spiris_app_redirect_uri(), 'code_verifier' => $verifier,
            ]);
            if (empty($r['ok']) || ($r['access_token'] ?? '') === '' || ($r['refresh_token'] ?? '') === '') {
                flow_log_app_error('spiris', 'Spiris OAuth (app): anslutningen misslyckades (' . flow_spiris_app_scrub((string) ($r['detail'] ?? 'okänt'), [$code, $verifier]) . ')');

                return false;
            }
            $scope = (string) ($r['scope'] ?? '');
            if ($scope !== '') {
                $has = in_array('ea:sales', preg_split('/\s+/', $scope) ?: [], true);
            } else {
                $has = flow_spiris_app_probe_sales((string) $r['access_token'], $noSales); // svaret anger inget scope: verifiera med ett läsanrop
            }
            if (!$has) {
                flow_log_app_error('spiris', 'Spiris OAuth (app): scope saknas');
                flow_spiris_app_revoke((string) $r['refresh_token']); // det nya refresh-token ska inte leva kvar hos Spiris

                return false;
            }
            $ttl = (int) ($r['expires_in'] ?? 0);

            // Ersätter hela raden: rensar rejected_* och retry_after från en tidigare koppling.
            $ok = false;
            try {
                $ok = flow_spiris_app_tokens_save([
                    'refresh_token' => $r['refresh_token'], 'access_token' => $r['access_token'], 'expires_at' => $now + ($ttl > 0 ? $ttl : 3600),
                    'scope' => $scope, 'connected_at' => $now, 'connection_id' => bin2hex(random_bytes(8)),
                ]);
            } finally {
                if (!$ok) {
                    flow_spiris_app_revoke((string) $r['refresh_token']); // sparandet föll eller kastade: återkalla, annars blir det giltigt men okänt
                }
            }

            return $ok;
        });
    } catch (Throwable $e) {
        // Bara klass och kort rensad orsak; aldrig kod, token eller nyckel.
        flow_log_app_error('spiris', 'Spiris OAuth (app): callback föll (' . $e::class . ': ' . substr(flow_spiris_app_scrub($e->getMessage(), [$code, $verifier]), 0, 120) . ')');

        return $fail;
    }

    if ($saved) {
        return ['ok' => true, 'kind' => 'ok', 'msg' => FLOW_SPIRIS_APP_FLASH_OK];
    }

    return $noSales ? ['ok' => false, 'kind' => 'fail', 'msg' => FLOW_SPIRIS_APP_FLASH_NO_SALES] : $fail;
}

/**
 * Tokensvaret anger inget scope: ett lätt läsanrop (GET /customerinvoicedrafts, sidstorlek 1; skapar inget, kräver ea:sales och gav 200
 * i sandbox) med det nya, ännu osparade access-tokenet. Sant bara vid 200. $noSales sätts när Spiris säger att behörigheten saknas
 * (ErrorCode 4006, eller 403 som inte är 4003 «startguiden ej slutförd»); allt annat (nät, 5xx, 429, 401, taket) är fail closed med
 * det vanliga felet. Loggar bara status och ErrorCode. Ingen omkörning.
 */
function flow_spiris_app_probe_sales(string $access, bool &$noSales): bool
{
    try {
        $r = (new SpirisAPI())->probeRead(SpirisAPI::listPath('/customerinvoicedrafts', null, 1, 1), $access);
    } catch (Throwable $e) {
        flow_log_app_error('spiris', 'Spiris OAuth (app): scope-kollen kunde inte köras (' . $e::class . ')');

        return false;
    }
    if ($r['code'] === 200) {
        return true;
    }
    $noSales = $r['error'] === 4006 || ($r['code'] === 403 && $r['error'] !== 4003 && $r['error'] !== 4010); // 4010 = anropstaket, inte saknad behörighet
    flow_log_app_error('spiris', 'Spiris OAuth (app): scope-kollen gav http=' . $r['code'] . ' kod=' . $r['error']);

    return false;
}

/**
 * Ta bort kopplingen för den inloggade kunden: refresh-token återkallas hos Spiris (bästa försök, under kundens lås) och
 * raden skrivs som [] lokalt under samma lås, oavsett resultat (inget raderas). Utan nyckel eller rad görs inget anrop.
 */
function flow_spiris_app_disconnect(): string
{
    $cleared = null;
    if (flow_spiris_app_configured() && !flow_isolation_active()) {
        try {
            // Återkallelse och rensning under samma lås: en samtidig token-förnyelse hinner inte skriva emellan.
            $cleared = flow_spiris_app_tokens_with_lock(static function (): bool {
                try {
                    $refresh = flow_spiris_app_str(flow_spiris_app_tokens_load(true)['refresh_token'] ?? null);
                    if ($refresh !== '') {
                        flow_spiris_app_revoke($refresh);
                    }
                } catch (Throwable $e) {
                    flow_log_app_error('spiris', 'Spiris OAuth (app): återkallelsen föll (' . $e::class . ': ' . substr(flow_spiris_app_scrub($e->getMessage()), 0, 120) . ')');
                }

                return flow_spiris_app_tokens_clear();
            });
        } catch (Throwable $e) {
            flow_log_app_error('spiris', 'Spiris OAuth (app): låset föll vid Ta bort (' . $e::class . ': ' . substr(flow_spiris_app_scrub($e->getMessage()), 0, 120) . ')');
        }
    }

    // Låset gick inte att ta: rensa ändå (kunden ska alltid kunna ta bort kopplingen).
    $cleared ??= flow_spiris_app_tokens_clear();

    return $cleared ? 'Spiris är frånkopplat.' : 'Kunde inte ta bort.';
}

/**
 * Ingången spiris-callback.php (efter bootstrap): redirect-URI.
 * Utan nyckel, inloggning eller admin: bara en omdirigering till inloggningen, utan detaljer.
 * Kunden kommer alltid ur inloggningen; inget tenantfält läses ur förfrågan.
 *
 * @param array<string, mixed> $q $_GET
 */
function flow_spiris_app_callback_entry(array $q): never
{
    $home = flow_url('index.php');
    if (!flow_spiris_app_configured()) {
        flow_redirect($home); // vilande: ingen session, inget HTTP, ingen skrivning
    }
    flow_boot_session();
    flow_boot_store();
    if (!flow_auth_ok()) {
        flow_redirect($home);
    }
    flow_auth_bind_user(flow_auth_user_email());
    $r = flow_spiris_app_callback($q, flow_is_admin());
    if ($r['kind'] === 'na') {
        flow_redirect($home);
    }
    flow_redirect(flow_url('index.php?p=installningar&flash=' . rawurlencode($r['msg']) . '#integrationer'));
}
