<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: Super Flow Admin is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_sfa_payload_marked(string $payload): bool { return false; }
function flow_sfa_cookie_ok(string $payload): bool { return false; }
function flow_sfa_session(): ?array { return null; }
function flow_sfa_close_current(string $reason = ''): void {}
function flow_sfa_receive(): void {}
function flow_sfa_banner_html(): string { return ''; }
