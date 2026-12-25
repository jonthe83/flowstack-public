<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Verifies that Entra ID (Microsoft 365) app configuration accepts any user-configured
// client_id and home_tenant_id from m365-app.json with no hardcoded vendor UUIDs.

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/flowstack-m365-test-' . bin2hex(random_bytes(6));
mkdir($tmpDir . '/secrets', 0750, true);

register_shutdown_function(static function () use ($tmpDir): void {
    @unlink($tmpDir . '/secrets/m365-app.json');
    @rmdir($tmpDir . '/secrets');
    @rmdir($tmpDir);
});

if (!function_exists('flow_data_dir')) {
    function flow_data_dir(): string
    {
        return $GLOBALS['_TEST_M365_DATA_DIR'];
    }
}
$GLOBALS['_TEST_M365_DATA_DIR'] = $tmpDir;

require_once $root . '/src/mail_accounts/M365App.php';

// Missing file -> disabled (fail closed)
if (flow_m365_app_enabled() !== false) {
    fwrite(STDERR, "Expected M365 app disabled when file missing\n");
    exit(1);
}

// Synthetic user-configured client_id & secret -> enabled
$syntheticClient = '11111111-2222-3333-4444-555555555555';
$syntheticTenant = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
file_put_contents($tmpDir . '/secrets/m365-app.json', json_encode([
    'client_id' => $syntheticClient,
    'client_secret' => 'synthetic-test-value-not-real-0001',
    'home_tenant_id' => $syntheticTenant,
]));

$cfg = flow_m365_app_config();
if (!is_array($cfg) || $cfg['client_id'] !== $syntheticClient) {
    fwrite(STDERR, "Expected M365 app config to accept custom client_id\n");
    exit(1);
}
if (function_exists('flow_m365_home_tenant_id') && flow_m365_home_tenant_id() !== $syntheticTenant) {
    fwrite(STDERR, "Expected M365 home_tenant_id to match config\n");
    exit(1);
}
