<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: multi-tenant platform administration is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_platform_admin_list(): array { return []; }
function flow_platform_admin_account_listed(int $tenant, array $acct): bool { return false; }
function flow_platform_admin_identity(): bool { return false; }
function flow_is_platform_admin(): bool { return false; }
function flow_platform_admin_needs_mfa(): bool { return false; }
function flow_platform_admin_has_totp(): bool { return false; }
function flow_platform_admin_mfa_url(): string { return ''; }
function flow_platform_admin_mfa_html(): string { return ''; }
function flow_platform_admin_mfa_json(): array { return ['ok' => false, 'error' => 'Not available in single-tenant edition.']; }

function flow_platform_admin_deny(): never
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden\n";
    exit;
}

function flow_require_platform_admin(): void
{
    flow_platform_admin_deny();
}

function flow_tenant_feature(string $key, mixed $default = null): mixed
{
    return $default;
}

function flow_tenant_feature_set(int $tenantId, string $key, string|int|bool $value): bool
{
    return false;
}
