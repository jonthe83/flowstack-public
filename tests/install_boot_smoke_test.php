<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies that core bootstrap and install domain load cleanly in single-tenant mode.

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
require_once $root . '/src/install/InstallDomain.php';

if (!function_exists('flow_tenant_mode') || flow_tenant_mode() !== false) {
    fwrite(STDERR, "Bootstrap did not keep single-tenant mode\n");
    exit(1);
}
if (!function_exists('flow_ext_registry') || flow_ext_registry() !== []) {
    fwrite(STDERR, "Customer extension registry must be empty in OSS export\n");
    exit(1);
}
