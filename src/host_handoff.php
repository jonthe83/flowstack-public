<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: multi-tenant cross-host handoff is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_handoff_target_host(int $tenant = 1): ?string
{
    unset($tenant);
    return null;
}

function flow_handoff_receive(): void {}

/**
 * @param int|array<string, mixed> $tenantOrRow
 */
function flow_handoff_issue(int|array $tenantOrRow = 1, mixed $account = null, bool $mfa = false): string|false|null
{
    unset($tenantOrRow, $account, $mfa);
    return null;
}
