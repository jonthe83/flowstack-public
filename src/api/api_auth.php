<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/api_keys.php';
require_once __DIR__ . '/oauth_service.php';
require_once dirname(__DIR__) . '/rate_file.php';

/**
 * Autentisering för /api/v1 och /api/mcp med Bearer: personlig API-nyckel («fsk_live_…») eller OAuth-accesstoken («fso_live_…», oauth_service.php).
 * Båda följer samma regler nedan. Ingen session och ingen cookie.
 * Förfrågan binds till nyckelns kund (samma bindning som en vanlig inloggning på delad värd, flow_tenant_login_bind;
 * på en kunds egen värd måste nyckelns kund vara värdens kund). Användaren är kontot som nyckeln skapades för: rollen
 * räknas av flow_is_admin() precis som för en inloggad användare. Hittas inte kontot längre (raderat) eller hör det inte till
 * kunden är nyckeln död. Svaret är alltid samma 401 oavsett orsak.
 */

const FLOW_API_RATE_LIMIT = 120; // anrop per nyckel och minut
const FLOW_API_TOUCH_SECONDS = 60; // last_used_at skrivs högst en gång per nyckel och minut

/** Bearer-token ur Authorization (HTTP_AUTHORIZATION, REDIRECT_HTTP_AUTHORIZATION eller getallheaders()). Tom sträng om saknas. */
function flow_api_bearer_token(): string
{
    $header = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (!empty($_SERVER[$key]) && is_string($_SERVER[$key])) {
            $header = $_SERVER[$key];
            break;
        }
    }
    if ($header === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $name => $value) {
            if (is_string($name) && strcasecmp($name, 'Authorization') === 0 && is_string($value)) {
                $header = $value;
                break;
            }
        }
    }

    return preg_match('/\ABearer[ \t]+(\S+)[ \t]*\z/i', trim($header), $m) === 1 ? $m[1] : '';
}

/** Prefixet för en token som har nyckelns eller OAuth-accesstokenens form, annars tomt. För auditloggen vid misslyckad auth. */
function flow_api_token_prefix(string $token): string
{
    return flow_api_key_format_ok($token) || preg_match('/\Afso_live_[0-9a-f]{48}\z/', $token) === 1 ? flow_api_key_prefix($token) : '';
}

/** Rate limit per nyckel (fast minutfönster). Går räknaren inte att läsa gäller inget tak (autentiseringen är redan klar). */
function flow_api_rate_ok(string $keyHash): bool
{
    if (!function_exists('flow_rate_file_take') || !function_exists('flow_data_dir')) {
        return true;
    }
    $limit = (int) ($GLOBALS['_FLOW_API_RATE_LIMIT'] ?? FLOW_API_RATE_LIMIT);

    return flow_rate_file_take('api_' . substr($keyHash, 0, 32), [60 => $limit]);
}

/**
 * Sätter användaren som inloggad för resten av förfrågan utan session: auth.php läser adressen härifrån
 * (flow_auth_user_email), så flow_is_admin() och övrig behörighet svarar som för kontot. Sätts bara efter giltig nyckel.
 */
function flow_api_bind_identity(string $email): void
{
    $GLOBALS['_FLOW_API_USER_EMAIL'] = $email;
    if (function_exists('flow_auth_memo_forget')) {
        flow_auth_memo_forget();
    }
}

/** Tar bort bindningen (efter förfrågan, och i tester). */
function flow_api_unbind_identity(): void
{
    unset($GLOBALS['_FLOW_API_USER_EMAIL'], $GLOBALS['_FLOW_API_CTX']);
    if (function_exists('flow_auth_memo_forget')) {
        flow_auth_memo_forget();
    }
}

/**
 * Autentiserar förfrågan. Lyckas den returneras användarkontexten, annars en felrad med HTTP-status.
 *
 * @return array{ok: true, ctx: array<string, mixed>}|array{ok: false, status: int, code: string, message: string, tenant_id: int, key_prefix: string, retry_after?: int}
 */
function flow_api_authenticate(): array
{
    $token = flow_api_bearer_token();
    $fail = static function (int $status, string $code, string $message, int $tenant = 0, string $prefix = '') use ($token): array {
        if ($tenant < 1) {
            try {
                $tenant = flow_tenant_id();
            } catch (Throwable) {
                $tenant = 0;
            }
        }

        return ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message, 'tenant_id' => $tenant, 'key_prefix' => $prefix !== '' ? $prefix : flow_api_token_prefix($token)];
    };
    $unauth = static fn (): array => $fail(401, 'unauthorized', 'Saknar giltig API-nyckel. Skicka Authorization: Bearer <nyckel>.');
    if ($token === '') {
        return $unauth();
    }
    try {
        $oauth = str_starts_with($token, FLOW_OAUTH_ACCESS_PREFIX);
        $key = $oauth ? flow_oauth_token_validate($token) : flow_api_key_validate($token);
        if ($key === null) {
            return $unauth();
        }
        $tenant = (int) $key['tenant_id'];
        // Kundbindning: delad värd binds till nyckelns kund, kunds egen värd kräver samma kund. Annars som ogiltig nyckel.
        flow_tenant_id();
        if (!function_exists('flow_tenant_login_bind') || !flow_tenant_login_bind($tenant) || flow_tenant_id() !== $tenant) {
            return $unauth();
        }
        $repo = flow_api_repo(); // efter bindningen: anslutningen och tabellerna hör till kunden
        $user = $repo->userRow($tenant, (int) $key['user_id']);
        if ($user === null) {
            return $unauth();
        }
        if (!flow_api_rate_ok(flow_api_key_hash($token))) { // samma hash som tabellen: ett tak per nyckel eller token
            $r = $fail(429, 'rate_limited', 'För många anrop. Högst ' . (int) ($GLOBALS['_FLOW_API_RATE_LIMIT'] ?? FLOW_API_RATE_LIMIT) . ' per minut och nyckel.', $tenant, (string) $key['prefix']);
            $r['retry_after'] = 60;

            return $r;
        }
        $before = flow_clock_now()->modify('-' . FLOW_API_TOUCH_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        if ($oauth) {
            flow_oauth_repo()->touchToken($tenant, (int) $key['id'], flow_now(), $before);
        } else {
            $repo->touchKey($tenant, (int) $key['id'], flow_now(), $before);
        }
    } catch (Throwable $e) {
        error_log('api: auth misslyckades: ' . get_class($e));

        return $fail(500, 'server_error', 'Tjänsten är tillfälligt otillgänglig.');
    }
    flow_api_bind_identity($user['email']);
    $admin = function_exists('flow_is_admin') && flow_is_admin();
    $ctx = [
        'tenant_id' => $tenant,
        'user_id' => (int) $user['id'],
        'username' => $user['email'],
        'name' => $user['label'] !== '' ? $user['label'] : $user['email'],
        'role' => $admin ? 'admin' : 'user',
        'key_id' => (int) $key['id'],
        'key_prefix' => (string) $key['prefix'],
        'scopes' => $key['scopes'],
        'auth' => $oauth ? 'oauth' : 'key',
    ];
    $GLOBALS['_FLOW_API_CTX'] = $ctx;

    return ['ok' => true, 'ctx' => $ctx];
}

/** Har nyckeln scopet? @param array<string, mixed> $ctx */
function flow_api_has_scope(array $ctx, string $scope): bool
{
    return in_array($scope, (array) ($ctx['scopes'] ?? []), true);
}
