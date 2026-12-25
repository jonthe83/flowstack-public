<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: hosted multi-tenant passwordless demo is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_demo_open_active(): bool { return false; }
function flow_demo_open_config_tenant(): int { return 0; }
function flow_demo_open_tenant_locked(): bool { return false; }
function flow_demo_open_payload_marked(string $body = ''): bool { return false; }
function flow_demo_open_cookie_tenant_ok(int $tenant = 0): bool { return false; }
function flow_demo_open_guest_person(): ?array { return null; }
function flow_demo_open_email_to(mixed $to): mixed { return $to; }
function flow_demo_open_email_cc(mixed $cc): mixed { return $cc; }
function flow_demo_open_cap_refused(): bool { return false; }
function flow_demo_open_mail_cap_text(): string { return ''; }
function flow_demo_open_sms_block(): string { return ''; }
function flow_demo_open_reset(): void {}
function flow_demo_open_post_actions(): array { return []; }
function flow_demo_open_flow_redirect_target(): string { return ''; }
function flow_demo_open_entry_wanted(): bool { return false; }
function flow_demo_open_gate(mixed ...$args): array { return ['ok' => true]; }
function flow_demo_open_enter(): void {}

if (!function_exists('flow_auth_cookie_via_demo')) {
    function flow_auth_cookie_via_demo(string $raw = ''): bool { return false; }
}
