<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/api_keys.php';
require_once __DIR__ . '/OAuthRepository.php';
require_once dirname(__DIR__) . '/rate_file.php';

/**
 * OAuth 2.1 (Authorization Code + PKCE S256) för /api/mcp, Fas 2. Flowstack core, alla kunder lika.
 *
 * Klienter registreras dynamiskt (RFC 7591, publika klienter utan hemlighet). Användaren godkänner i en inloggad session
 * (/api/oauth/authorize). Koden är engångs och gäller 5 minuter. Token-ändpunkten byter koden mot en accesstoken (1 timme,
 * «fso_live_» + 48 hex) och en refresh-token (30 dagar, «fsr_live_» + 64 hex, roteras vid varje användning). Koder och tokens lagras
 * bara som SHA-256-hash. Alla tokens från en kod bildar en familj (family_id): återanvänds en kod eller en refresh-token
 * återkallas hela familjen. Accesstoken gäller som en API-nyckel (api_auth.php), med scopes read och write.
 */

const FLOW_OAUTH_ACCESS_PREFIX = 'fso_live_';
const FLOW_OAUTH_REFRESH_PREFIX = 'fsr_live_';
const FLOW_OAUTH_CODE_TTL = 300;
const FLOW_OAUTH_ACCESS_TTL = 3600;
const FLOW_OAUTH_REFRESH_TTL = 2592000; // 30 dagar
const FLOW_OAUTH_REDIRECT_MAX = 10;
const FLOW_OAUTH_REDIRECT_LEN = 512;
const FLOW_OAUTH_REGISTER_LIMIT = 10; // registreringar per IP och 15 minuter
const FLOW_OAUTH_REGISTER_WINDOW = 900;
const FLOW_OAUTH_TOUCH_SECONDS = 60;

/** Repositoryt på den delade PDO:n. Tabellerna skapas en gång per förfrågan när appen får. */
function flow_oauth_repo(): FlowOAuthRepository
{
    static $ensured = null;
    $pdo = flow_store()->pdo();
    $repo = new FlowOAuthRepository($pdo);
    if ($ensured !== $pdo) {
        $repo->ensure();
        $ensured = $pdo;
    }

    return $repo;
}

function flow_oauth_hash(string $raw): string
{
    return hash('sha256', $raw);
}

/** Tid «Y-m-d H:i:s» $seconds sekunder fram. */
function flow_oauth_in(int $seconds): string
{
    return flow_clock_now()->modify('+' . $seconds . ' seconds')->format('Y-m-d H:i:s');
}

/**
 * Förfrågans origin, till exempel «https://flow.example.test». Värdnamnet valideras (ingen Host-header-injektion). Schemat är
 * https (även när det inte går att avgöra), http bara för localhost och 127.0.0.1 utan TLS. Null om Host saknas eller är ogiltig.
 */
function flow_oauth_origin(): ?string
{
    $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if (preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*(?::[0-9]{1,5})?\z/', $host) !== 1 || strlen($host) > 255) {
        return null;
    }
    $tls = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $local = preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z/', $host) === 1;

    return ($local && !$tls ? 'http://' : 'https://') . $host;
}

/** Adressen till resursmetadatan (RFC 9728), eller null utan giltig Host. */
function flow_oauth_resource_metadata_url(): ?string
{
    $origin = flow_oauth_origin();

    return $origin === null ? null : $origin . '/.well-known/oauth-protected-resource';
}

/** @return array<string, mixed>|null */
function flow_oauth_protected_resource_metadata(): ?array
{
    $origin = flow_oauth_origin();
    if ($origin === null) {
        return null;
    }

    return [
        'resource' => $origin . '/api/mcp',
        'authorization_servers' => [$origin],
        'scopes_supported' => ['read', 'write'],
        'bearer_methods_supported' => ['header'],
    ];
}

/** @return array<string, mixed>|null */
function flow_oauth_authorization_server_metadata(): ?array
{
    $origin = flow_oauth_origin();
    if ($origin === null) {
        return null;
    }

    return [
        'issuer' => $origin,
        'authorization_endpoint' => $origin . '/api/oauth/authorize',
        'token_endpoint' => $origin . '/api/oauth/token',
        'registration_endpoint' => $origin . '/api/oauth/register',
        'revocation_endpoint' => $origin . '/api/oauth/revoke',
        'code_challenge_methods_supported' => ['S256'],
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => ['read', 'write'],
    ];
}

/**
 * Är adressen en tillåten redirect-URI? Bara https:// med giltigt värdnamn, eller http://localhost och http://127.0.0.1
 * (valfri port). Aldrig fragment, userinfo, kontrolltecken, blanksteg, backslash, javascript:/data: eller annan http://.
 * Högst 512 tecken.
 */
function flow_oauth_redirect_uri_valid(mixed $uri): bool
{
    if (!is_string($uri) || $uri === '' || strlen($uri) > FLOW_OAUTH_REDIRECT_LEN) {
        return false;
    }
    if (preg_match('/[\x00-\x20\x7f-\xff\\\\#]/', $uri) === 1 || preg_match('#\Ahttps?://#', $uri) !== 1) {
        return false;
    }
    $p = parse_url($uri);
    if (!is_array($p) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || !isset($p['host']) || $p['host'] === '') {
        return false;
    }
    $start = (int) strpos($uri, '//') + 2;
    if (str_contains(substr($uri, $start, (int) strcspn($uri, '/?', $start)), '@')) {
        return false; // userinfo, även tom («https://@host»)
    }
    if (isset($p['port']) && ($p['port'] < 1 || $p['port'] > 65535)) {
        return false;
    }
    $host = strtolower((string) $p['host']);
    if ($p['scheme'] === 'http') {
        return $host === 'localhost' || $host === '127.0.0.1';
    }
    if ($p['scheme'] !== 'https') {
        return false;
    }

    return preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host) === 1;
}

/** Klientnamnet rensat från kontrolltecken och HTML-tecken. Tomt om inget återstår. */
function flow_oauth_client_name_clean(string $name): string
{
    $name = (string) preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $name);
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));

    return $name;
}

/** @return array{status: int, body: array<string, mixed>, headers: array<string, string>} */
function flow_oauth_error(int $status, string $code, string $description = '', array $headers = []): array
{
    $body = ['error' => $code];
    if ($description !== '') {
        $body['error_description'] = $description;
    }

    return ['status' => $status, 'body' => $body, 'headers' => $headers];
}

/** Klientens IP som hash (aldrig klartext i databasen). */
function flow_oauth_ip_hash(): string
{
    $ip = function_exists('flow_auth_client_ip') ? flow_auth_client_ip() : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

    return hash('sha256', 'oauth-register|' . $ip);
}

/**
 * Dynamisk klientregistrering (RFC 7591). Kroppen är redan tolkad JSON. Ingen inloggning. Taket är 10 registreringar per IP
 * och 15 minuter (fönstret räknar även misslyckade försök). Svar 201 med klientens uppgifter.
 *
 * @param mixed $body
 * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
 */
function flow_oauth_register(mixed $body): array
{
    if (!flow_rate_file_take('oauth_reg_' . substr(flow_oauth_ip_hash(), 0, 32), [FLOW_OAUTH_REGISTER_WINDOW => FLOW_OAUTH_REGISTER_LIMIT])) {
        return flow_oauth_error(429, 'rate_limited', 'För många registreringar. Försök igen senare.', ['Retry-After' => (string) FLOW_OAUTH_REGISTER_WINDOW]);
    }
    if (!is_array($body) || array_is_list($body) && $body !== []) {
        return flow_oauth_error(400, 'invalid_client_metadata', 'Kroppen måste vara ett JSON-objekt.');
    }
    $name = flow_oauth_client_name_clean(is_string($body['client_name'] ?? null) ? $body['client_name'] : '');
    if ($name === '' || mb_strlen($name) > 120) {
        return flow_oauth_error(400, 'invalid_client_metadata', 'client_name krävs och får vara högst 120 tecken.');
    }
    $uris = $body['redirect_uris'] ?? null;
    if (!is_array($uris) || $uris === [] || !array_is_list($uris) || count($uris) > FLOW_OAUTH_REDIRECT_MAX) {
        return flow_oauth_error(400, 'invalid_redirect_uri', 'redirect_uris måste vara en lista med 1 till ' . FLOW_OAUTH_REDIRECT_MAX . ' adresser.');
    }
    foreach ($uris as $u) {
        if (!flow_oauth_redirect_uri_valid($u)) {
            return flow_oauth_error(400, 'invalid_redirect_uri', 'Ogiltig redirect-URI. Tillåtet: https://… eller http://localhost och http://127.0.0.1.');
        }
    }
    $uris = array_values(array_unique($uris));
    $grants = $body['grant_types'] ?? ['authorization_code', 'refresh_token'];
    if (!is_array($grants) || $grants === [] || !array_is_list($grants) || array_diff($grants, ['authorization_code', 'refresh_token']) !== [] || !in_array('authorization_code', $grants, true)) {
        return flow_oauth_error(400, 'invalid_client_metadata', 'grant_types får bara vara authorization_code och refresh_token (authorization_code krävs).');
    }
    $responses = $body['response_types'] ?? ['code'];
    if (!is_array($responses) || $responses !== ['code']) {
        return flow_oauth_error(400, 'invalid_client_metadata', 'response_types måste vara ["code"].');
    }
    if (($body['token_endpoint_auth_method'] ?? 'none') !== 'none') {
        return flow_oauth_error(400, 'invalid_client_metadata', 'Bara token_endpoint_auth_method «none» (publik klient med PKCE) stöds.');
    }
    $grants = array_values(array_unique($grants));
    $clientId = 'fsc_' . bin2hex(random_bytes(16));
    $now = flow_now();
    flow_oauth_repo()->insertClient($clientId, $name, $uris, $grants, ['code'], flow_oauth_ip_hash(), $now);

    return [
        'status' => 201,
        'body' => [
            'client_id' => $clientId,
            'client_name' => $name,
            'redirect_uris' => $uris,
            'grant_types' => $grants,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_id_issued_at' => (int) (flow_clock_now()->getTimestamp()),
        ],
        'headers' => [],
    ];
}

/**
 * Scopes ur en blankstegsseparerad sträng. Utelämnad eller tom ger ['read']. Okänt scope ger null.
 *
 * @return list<string>|null
 */
function flow_oauth_scopes_parse(mixed $scope): ?array
{
    if ($scope === null || $scope === '') {
        return ['read'];
    }
    if (!is_string($scope)) {
        return null;
    }
    $parts = preg_split('/ +/', trim($scope), -1, PREG_SPLIT_NO_EMPTY);

    return $parts === false || $parts === [] ? ['read'] : flow_api_scopes_normalize($parts);
}

/** Är texten en giltig PKCE S256-utmaning (43–128 base64url-tecken)? */
function flow_oauth_challenge_valid(mixed $challenge): bool
{
    return is_string($challenge) && preg_match('/\A[A-Za-z0-9_-]{43,128}\z/', $challenge) === 1;
}

/** PKCE S256: base64url(sha256(verifier)) utan utfyllnad. */
function flow_oauth_pkce_challenge(string $verifier): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

/**
 * Skapar en engångskod för en godkänd begäran. Klartexten returneras (bara här), databasen får hashen.
 *
 * @param list<string> $scopes
 */
function flow_oauth_code_issue(int $tenant, int $userId, string $clientId, string $redirectUri, string $challenge, array $scopes): string
{
    $raw = bin2hex(random_bytes(32));
    flow_oauth_repo()->insertCode(flow_oauth_hash($raw), $clientId, $tenant, $userId, $redirectUri, $challenge, $scopes, bin2hex(random_bytes(16)), flow_oauth_in(FLOW_OAUTH_CODE_TTL), flow_now());

    return $raw;
}

/**
 * Utfärdar accesstoken och refresh-token i en familj.
 *
 * @param list<string> $scopes
 * @return array<string, mixed> token-svaret (RFC 6749 §5.1)
 */
function flow_oauth_tokens_issue(FlowOAuthRepository $repo, int $tenant, int $userId, string $clientId, string $familyId, array $scopes): array
{
    $access = FLOW_OAUTH_ACCESS_PREFIX . bin2hex(random_bytes(24));
    $refresh = FLOW_OAUTH_REFRESH_PREFIX . bin2hex(random_bytes(32));
    $now = flow_now();
    try {
        $repo->insertToken(flow_oauth_hash($access), 'access', substr($access, 0, 16), $familyId, $clientId, $tenant, $userId, $scopes, flow_oauth_in(FLOW_OAUTH_ACCESS_TTL), $now);
        $repo->insertToken(flow_oauth_hash($refresh), 'refresh', substr($refresh, 0, 16), $familyId, $clientId, $tenant, $userId, $scopes, flow_oauth_in(FLOW_OAUTH_REFRESH_TTL), $now);
    } catch (Throwable $e) {
        $repo->revokeFamily($tenant, $familyId, flow_now()); // inget halvt par får stå kvar
        throw $e;
    }

    return [
        'access_token' => $access,
        'token_type' => 'Bearer',
        'expires_in' => FLOW_OAUTH_ACCESS_TTL,
        'refresh_token' => $refresh,
        'scope' => implode(' ', $scopes),
    ];
}

/**
 * Token-ändpunkten. $params är form- eller JSON-fälten. Alla fel är 400 med ett OAuth-felkod, aldrig orsaken i klartext.
 *
 * @param array<string, mixed> $params
 * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
 */
function flow_oauth_token(array $params): array
{
    $str = static fn (string $k): string => is_string($params[$k] ?? null) ? $params[$k] : '';
    $grant = $str('grant_type');
    if ($grant !== 'authorization_code' && $grant !== 'refresh_token') {
        return flow_oauth_error(400, $grant === '' ? 'invalid_request' : 'unsupported_grant_type', 'grant_type måste vara authorization_code eller refresh_token.');
    }
    $clientId = $str('client_id');
    if ($clientId === '' || strlen($clientId) > 64) {
        return flow_oauth_error(400, 'invalid_request', 'client_id krävs.');
    }
    $repo = flow_oauth_repo();
    $client = $repo->findClient($clientId);
    if ($client === null || !in_array($grant, $client['grant_types'], true)) {
        return flow_oauth_error(400, 'invalid_client', 'Okänd klient.');
    }
    $invalidGrant = static fn (): array => flow_oauth_error(400, 'invalid_grant', 'Koden eller token är ogiltig, utgången eller redan använd.');
    $now = flow_now();
    try {
        if ($grant === 'authorization_code') {
            $code = $str('code');
            $redirect = $str('redirect_uri');
            $verifier = $str('code_verifier');
            if ($code === '' || $redirect === '' || $verifier === '') {
                return flow_oauth_error(400, 'invalid_request', 'code, redirect_uri, client_id och code_verifier krävs.');
            }
            if (preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) !== 1) {
                return flow_oauth_error(400, 'invalid_grant', 'code_verifier har fel format.');
            }
            $row = $repo->findCodeByHash(flow_oauth_hash($code));
            if ($row === null || !hash_equals((string) $row['client_id'], $clientId)) {
                return $invalidGrant();
            }
            $tenant = (int) $row['tenant_id'];
            if (!flow_oauth_bind_tenant($tenant)) {
                return $invalidGrant();
            }
            $repo = flow_oauth_repo(); // efter bindningen: anslutningen och tabellerna hör till kunden
            if ($row['used_at'] !== null) {
                $repo->revokeFamily($tenant, (string) $row['family_id'], $now); // återanvänd kod: hela familjen dör
                return $invalidGrant();
            }
            if ((string) $row['expires_at'] <= $now || !hash_equals((string) $row['redirect_uri'], $redirect)
                || !hash_equals((string) $row['code_challenge'], flow_oauth_pkce_challenge($verifier))) {
                return $invalidGrant();
            }
            if (flow_api_repo()->userRow($tenant, (int) $row['user_id']) === null) {
                return $invalidGrant();
            }
            if (!$repo->markCodeUsed($tenant, (int) $row['id'], $now)) {
                $repo->revokeFamily($tenant, (string) $row['family_id'], $now); // förlorade loppet: samma sak som en återanvändning
                return $invalidGrant();
            }
            $scopes = flow_api_scopes_normalize(json_decode((string) $row['scopes'], true)) ?? ['read'];
            $res = flow_oauth_tokens_issue($repo, $tenant, (int) $row['user_id'], $clientId, (string) $row['family_id'], $scopes);
        } else {
            $raw = $str('refresh_token');
            if ($raw === '') {
                return flow_oauth_error(400, 'invalid_request', 'refresh_token och client_id krävs.');
            }
            $row = preg_match('/\Afsr_live_[0-9a-f]{64}\z/', $raw) === 1 ? $repo->findTokenByHash(flow_oauth_hash($raw)) : null;
            if ($row === null || (string) $row['token_type'] !== 'refresh' || !hash_equals((string) $row['client_id'], $clientId)) {
                return $invalidGrant();
            }
            $tenant = (int) $row['tenant_id'];
            if (!flow_oauth_bind_tenant($tenant)) {
                return $invalidGrant();
            }
            $repo = flow_oauth_repo();
            if ($row['used_at'] !== null || $row['revoked_at'] !== null) {
                $repo->revokeFamily($tenant, (string) $row['family_id'], $now); // återanvänd refresh-token: hela familjen dör
                return $invalidGrant();
            }
            if ((string) $row['expires_at'] <= $now || flow_api_repo()->userRow($tenant, (int) $row['user_id']) === null) {
                return $invalidGrant();
            }
            $scopes = flow_api_scopes_normalize(json_decode((string) $row['scopes'], true)) ?? ['read'];
            if (isset($params['scope']) && $params['scope'] !== '') {
                $asked = flow_oauth_scopes_parse($params['scope']);
                if ($asked === null || array_diff($asked, $scopes) !== []) {
                    return flow_oauth_error(400, 'invalid_scope', 'Begärt scope är bredare än det som beviljades.');
                }
                $scopes = $asked;
            }
            if (!$repo->markRefreshUsed($tenant, (int) $row['id'], $now)) {
                $repo->revokeFamily($tenant, (string) $row['family_id'], $now);
                return $invalidGrant();
            }
            $res = flow_oauth_tokens_issue($repo, $tenant, (int) $row['user_id'], $clientId, (string) $row['family_id'], $scopes);
        }
    } catch (Throwable $e) {
        error_log('oauth: token misslyckades: ' . get_class($e));

        return flow_oauth_error(500, 'server_error', 'Tjänsten är tillfälligt otillgänglig.');
    }

    return ['status' => 200, 'body' => $res, 'headers' => []];
}

/** Binder förfrågan till kodens eller tokenens kund (som api_auth.php gör för nycklar). */
function flow_oauth_bind_tenant(int $tenant): bool
{
    flow_tenant_id();

    return function_exists('flow_tenant_login_bind') && flow_tenant_login_bind($tenant) && flow_tenant_id() === $tenant;
}

/**
 * Återkallelse (RFC 7009). Svarar alltid 200. En refresh-token återkallar hela familjen, en accesstoken bara sig själv.
 * Ett uppgivet client_id som inte är tokenens gör ingenting.
 *
 * @param array<string, mixed> $params
 * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
 */
function flow_oauth_revoke(array $params): array
{
    $ok = ['status' => 200, 'body' => ['ok' => true], 'headers' => []];
    $raw = is_string($params['token'] ?? null) ? $params['token'] : '';
    if ($raw === '' || strlen($raw) > 200 || preg_match('/\Afs[or]_live_[0-9a-f]{48,64}\z/', $raw) !== 1) {
        return $ok;
    }
    try {
        $repo = flow_oauth_repo();
        $row = $repo->findTokenByHash(flow_oauth_hash($raw));
        if ($row === null) {
            return $ok;
        }
        $clientId = is_string($params['client_id'] ?? null) ? $params['client_id'] : '';
        if ($clientId !== '' && !hash_equals((string) $row['client_id'], $clientId)) {
            return $ok;
        }
        $tenant = (int) $row['tenant_id'];
        if ((string) $row['token_type'] === 'refresh') {
            $repo->revokeFamily($tenant, (string) $row['family_id'], flow_now());
        } else {
            $repo->revokeToken($tenant, (int) $row['id'], flow_now());
        }
    } catch (Throwable $e) {
        error_log('oauth: revoke misslyckades: ' . get_class($e));
    }

    return $ok;
}

/**
 * Prövar en accesstoken: rätt form, finns, är en accesstoken, inte återkallad, inte utgången. Raden returneras i samma form som
 * flow_api_key_validate() (id, tenant_id, user_id, prefix, scopes) plus family_id och client_id. Null för allt annat.
 *
 * @return array<string, mixed>|null
 */
function flow_oauth_token_validate(string $raw): ?array
{
    if (preg_match('/\Afso_live_[0-9a-f]{48}\z/', $raw) !== 1) {
        return null;
    }
    $hash = flow_oauth_hash($raw);
    $row = flow_oauth_repo()->findTokenByHash($hash);
    if ($row === null || !hash_equals((string) $row['token_hash'], $hash) || (string) $row['token_type'] !== 'access') {
        return null;
    }
    if ($row['revoked_at'] !== null || (string) $row['expires_at'] <= flow_now()) {
        return null;
    }

    return [
        'id' => (int) $row['id'],
        'tenant_id' => (int) $row['tenant_id'],
        'user_id' => (int) $row['user_id'],
        'prefix' => (string) $row['token_prefix'],
        'scopes' => flow_api_scopes_normalize(json_decode((string) $row['scopes'], true)) ?? [],
        'family_id' => (string) $row['family_id'],
        'client_id' => (string) $row['client_id'],
    ];
}

/** Inställningar: aktiva kopplingar med klientnamn. @return list<array<string, mixed>> */
function flow_oauth_connections(int $tenant, ?int $userId): array
{
    $repo = flow_oauth_repo();
    $fams = $repo->activeFamilies($tenant, $userId, flow_now());
    $names = $repo->clientNames(array_map(static fn (array $f): string => $f['client_id'], $fams));
    foreach ($fams as &$f) {
        $f['client_name'] = $names[$f['client_id']] ?? $f['client_id'];
    }
    unset($f);

    return $fams;
}

/** Återkallar en koppling (familj). Bara inom kunden, och bara användarens egen när $userId är satt. */
function flow_oauth_connection_revoke(int $tenant, string $familyId, ?int $userId): bool
{
    if ($tenant < 1 || preg_match('/\A[0-9a-f]{32}\z/', $familyId) !== 1) {
        return false;
    }

    return flow_oauth_repo()->revokeFamilyFor($tenant, $familyId, $userId, flow_now());
}
