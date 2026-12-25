<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: hosted multi-tenant self-signup is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_signup_offered(): bool { return false; }
/** @return array{google:string, link:string} */
function flow_signup_login_extras(): array { return ['google' => '', 'link' => '']; }
function flow_signup_gate(mixed ...$args): void {}

if (is_file(__DIR__ . '/signup_google.php')) {
    require_once __DIR__ . '/signup_google.php';
}
