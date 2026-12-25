<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: multi-tenant cron orchestration is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @return list<int>|null */
function flow_cron_tenant_ids(): ?array
{
    return null;
}

/**
 * @param list<int> $ids
 * @return array<int, array<string, mixed>>
 */
function flow_cron_tenants_run(string $job, array $ids, float $deadline, callable $fn): array
{
    unset($job, $ids, $deadline, $fn);
    return [];
}
