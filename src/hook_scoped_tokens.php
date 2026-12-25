<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Agent-token per hook. Bara SHA-256-hex av token ligger här, aldrig själva token.
 * Tester kan lägga till poster via $GLOBALS['_FLOW_HOOK_SCOPED_TOKENS'].
 *
 * @var array<string, array{name:string, scopes:list<string>}>
 */
const FLOW_HOOK_SCOPED_TOKENS = [];

/**
 * @return array<string, array{name:string, scopes:list<string>}>
 */
function flow_hook_scoped_token_entries(): array
{
    $entries = FLOW_HOOK_SCOPED_TOKENS;
    $extra = $GLOBALS['_FLOW_HOOK_SCOPED_TOKENS'] ?? null;
    if (!is_array($extra)) {
        return $entries;
    }
    foreach ($extra as $hash => $row) {
        if (!is_string($hash) || !is_array($row)) {
            continue;
        }
        $entries[$hash] = $row;
    }
    return $entries;
}

/**
 * Presenterade token på POST. Loopia skickar inte Authorization till PHP.
 * Då duger X-Webhook-Token, eller REDIRECT_HTTP_AUTHORIZATION när den finns.
 * Query-strängen läses inte.
 *
 * @return list<string>
 */
function flow_hook_scoped_presented_tokens(): array
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        return [];
    }
    $out = [];
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        $auth = (string) ($_SERVER[$key] ?? '');
        if (preg_match('/^Bearer\s+(\S.*)$/i', $auth, $match) !== 1) {
            continue;
        }
        $token = trim($match[1]);
        if ($token !== '') {
            $out[] = $token;
        }
    }
    $header = trim((string) ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''));
    if ($header !== '') {
        $out[] = $header;
    }

    return $out;
}

function flow_hook_scoped_bearer(): string
{
    $tokens = flow_hook_scoped_presented_tokens();

    return $tokens[0] ?? '';
}

function flow_hook_scope_covers(string $scope, string $action): bool
{
    $scope = trim($scope);
    $action = trim($action);
    if ($scope === '' || $action === '' || str_contains($scope, "\n") || str_contains($action, "\n")) {
        return false;
    }
    $pattern = '/\A' . str_replace('\*', '.*', preg_quote($scope, '/')) . '\z/';
    return preg_match($pattern, $action) === 1;
}

function flow_hook_scoped_log(string $name, string $bearer): void
{
    static $logged = [];
    if ($name === '' || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $name) !== 1) {
        return;
    }
    if ($bearer !== '' && str_contains($name, $bearer)) {
        return;
    }
    if (isset($logged[$name])) {
        return;
    }
    $logged[$name] = true;
    error_log('hook-token ' . $name);
}

function flow_hook_scoped_authorized(string $action): bool
{
    if ($action === '') {
        return false;
    }
    // Hasharna nedan är flows och gäller bara tenant 1. Kundens token öppnar ingen scoped-åtgärd.
    if (function_exists('flow_tenant_webhook_auth') && flow_tenant_webhook_auth() === false) {
        return false;
    }
    foreach (flow_hook_scoped_presented_tokens() as $bearer) {
        $given = hash('sha256', $bearer);
        foreach (flow_hook_scoped_token_entries() as $hash => $entry) {
            $hash = strtolower(trim((string) $hash));
            if (strlen($hash) !== 64 || !ctype_xdigit($hash) || !is_array($entry)) {
                continue;
            }
            if (!hash_equals($hash, $given)) {
                continue;
            }
            $scopes = $entry['scopes'] ?? [];
            if (!is_array($scopes)) {
                continue;
            }
            foreach ($scopes as $scope) {
                if (is_string($scope) && flow_hook_scope_covers($scope, $action)) {
                    flow_hook_scoped_log((string) ($entry['name'] ?? ''), $bearer);

                    return true;
                }
            }
        }
    }

    return false;
}
