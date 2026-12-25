<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source tenant helper: always locked to tenant 1.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

if (!function_exists('flow_tenant_id')) {
    function flow_tenant_id(): int
    {
        return 1;
    }
}

if (!function_exists('flow_tenant_id_run')) {
    function flow_tenant_id_run(): int
    {
        return 1;
    }
}

if (!function_exists('flow_tenant_host')) {
    function flow_tenant_host(): string
    {
        $host = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        return rtrim($host, '.');
    }
}

if (!function_exists('flow_tenant_explicit')) {
    function flow_tenant_explicit(): string
    {
        return '';
    }
}

if (!function_exists('flow_tenant_preliminary')) {
    function flow_tenant_preliminary(): bool
    {
        return false;
    }
}

if (!function_exists('flow_tenant_shared_request')) {
    function flow_tenant_shared_request(): bool
    {
        return false;
    }
}

if (!function_exists('flow_tenant_login_allowed')) {
    function flow_tenant_login_allowed(int $tenant): bool
    {
        return $tenant === 1;
    }
}

if (!function_exists('flow_tenant_login_bind')) {
    function flow_tenant_login_bind(int $tenant): bool
    {
        return $tenant === 1;
    }
}

if (!function_exists('flow_tenant_webhook_request')) {
    function flow_tenant_webhook_request(): bool
    {
        return false;
    }
}

if (!function_exists('flow_tenant_webhook_token_ok')) {
    function flow_tenant_webhook_token_ok(): bool
    {
        return false;
    }
}

if (!function_exists('flow_tenant_enter')) {
    function flow_tenant_enter(int $id, callable $fn): mixed
    {
        unset($id);
        return $fn();
    }
}

if (!function_exists('flow_tenant_boot')) {
    function flow_tenant_boot(): void {}
}

if (!function_exists('flow_tenant_boot_web')) {
    function flow_tenant_boot_web(): void {}
}

if (!function_exists('flow_tenant_reset')) {
    function flow_tenant_reset(): void {}
}

if (!function_exists('flow_tenant_switch_reset')) {
    function flow_tenant_switch_reset(): void {}
}
