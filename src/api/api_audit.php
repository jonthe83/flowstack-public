<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/api_keys.php';

/**
 * Auditlogg för /api/v1 (flow_api_audit). Loggar varje skrivning (POST, PUT, PATCH, DELETE) och varje misslyckad auth.
 * Loggen får aldrig innehålla PII, personnummer eller hemligheter: bara metod, sökväg utan query och utan identifierande
 * segment, statuskod, nyckelns prefix (inte hela nyckeln), användar-id och målets typ och id (bara tecken ur [A-Za-z0-9_-]).
 * Kroppen, headrar och query-parametrar loggas aldrig.
 */

/** Metoder som ändrar något. */
function flow_api_audit_write_method(string $method): bool
{
    return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
}

/** Ska den här förfrågan loggas? Skrivningar och misslyckad auth, aldrig vanliga läsningar. */
function flow_api_audit_wanted(string $method, bool $authFailed): bool
{
    return $authFailed || flow_api_audit_write_method($method);
}

/**
 * Sökvägen rensad för loggen: ingen query, och varje segment som inte ser ut som ett ordinärt namn eller id
 * (e-post, mellanslag, långa siffror som kan vara personnummer) ersätts med «:x». Högst 255 tecken.
 */
function flow_api_audit_path(string $path): string
{
    $path = (string) (parse_url($path, PHP_URL_PATH) ?? '');
    $segments = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '') {
            continue;
        }
        $seg = rawurldecode($seg);
        if (preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $seg) !== 1 || preg_match('/\d{8,}/', $seg) === 1) {
            $seg = ':x';
        }
        $segments[] = $seg;
    }

    return substr('/' . implode('/', $segments), 0, 255);
}

/** Id eller typ som får loggas: bara [A-Za-z0-9_-], högst $max tecken, annars tomt. */
function flow_api_audit_token(?string $value, int $max): string
{
    $value = (string) $value;

    return preg_match('/\A[A-Za-z0-9_-]{1,' . $max . '}\z/', $value) === 1 && preg_match('/\d{10,}/', $value) !== 1 ? $value : '';
}

/**
 * Skriver en auditrad. Kastar aldrig: ett fel i loggen får inte stoppa eller ändra svaret.
 *
 * @param array{tenant_id?: int, user_id?: int, key_prefix?: string, target_type?: string, target_id?: string} $ctx
 */
function flow_api_audit_log(array $ctx, string $method, string $path, int $status): bool
{
    try {
        $prefix = (string) ($ctx['key_prefix'] ?? '');
        flow_api_repo()->insertAudit(
            (int) ($ctx['tenant_id'] ?? 0),
            (int) ($ctx['user_id'] ?? 0),
            preg_match('/\Afs[ko]_live_[0-9a-f]{0,7}\z/', $prefix) === 1 ? $prefix : '',
            substr(strtoupper($method), 0, 8),
            flow_api_audit_path($path),
            $status,
            flow_api_audit_token($ctx['target_type'] ?? '', 32),
            flow_api_audit_token($ctx['target_id'] ?? '', 64),
            flow_now()
        );

        return true;
    } catch (Throwable) {
        return false;
    }
}
