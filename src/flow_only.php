<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: always serves neutral Flowstack core copy and disables private customer pages.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_flow_only_allowed(): bool { return false; }
function flow_reminders_app_name(): string { return 'Sälj & drift'; }
function flow_tenant_is_known_customer(): bool { return true; }
function flow_copy_core(): bool { return true; }
function flow_copy(string $legacy, string $core): string { return $core; }
function flow_copy_attr(): string { return ' data-copy-core="1"'; }
function flow_flow_only_request(): bool { return false; }
function flow_flow_only_guard(): void {}
