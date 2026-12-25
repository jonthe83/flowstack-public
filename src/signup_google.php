<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Single-tenant open-source stub: hosted multi-tenant Google signup is excluded from the public edition.

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_signup_google_shown(): bool { return false; }
function flow_signup_google_button(): string { return ''; }

/** Hosted Google signup is not part of the single-tenant edition. Always answers 404 and exits. */
function flow_signup_google_gate(mixed ...$args): never
{
    unset($args);
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "Sidan finns inte.\n";
    exit;
}
