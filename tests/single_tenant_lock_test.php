<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies that the open-source edition is locked to single-tenant (tenant 1)
// and that Super Flow Admin, platform admin, open demo, and public signup are disabled.

$root = dirname(__DIR__);
require_once $root . '/src/shield.php';
require_once $root . '/src/tenant_config.php';
require_once $root . '/src/platform_admin.php';
require_once $root . '/src/sfa_logga_in.php';
require_once $root . '/src/demo_open.php';
require_once $root . '/src/host_handoff.php';
require_once $root . '/src/signup.php';
require_once $root . '/src/signup_google.php';

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "Assertion failed: {$msg}\n");
        exit(1);
    }
}

$GLOBALS['_FLOW_TENANT_FORCE'] = true;
assert_true(flow_tenant_mode() === false, 'flow_tenant_mode() must always be false');
assert_true(flow_tenant_config_tenant() === 1, 'flow_tenant_config_tenant() must always be 1');

assert_true(flow_is_platform_admin() === false, 'flow_is_platform_admin() must be false');
assert_true(flow_platform_admin_list() === [], 'flow_platform_admin_list() must be empty');
assert_true(flow_platform_admin_account_listed(1, ['email' => 'admin@example.com']) === false, 'no account is platform admin');
assert_true(flow_sfa_session() === null, 'flow_sfa_session() must be null');
assert_true(flow_sfa_banner_html() === '', 'flow_sfa_banner_html() must be empty');
assert_true(flow_sfa_payload_marked('4.1.sfa.token.1.x.sfa') === false, 'SFA payload must be rejected');

assert_true(flow_demo_open_active() === false, 'flow_demo_open_active() must be false');
assert_true(flow_demo_open_email_to('user@example.com') === 'user@example.com', 'demo email pass-through');
assert_true(flow_handoff_target_host(1) === null, 'host handoff disabled');
assert_true(flow_signup_offered() === false, 'public signup disabled');
assert_true(flow_signup_google_shown() === false, 'Google signup disabled');

assert_true(!is_dir($root . '/kunder'), 'kunder/ directory must not exist in OSS export');
assert_true(!is_file($root . '/config/platform_admins.php'), 'platform_admins.php must not exist');
