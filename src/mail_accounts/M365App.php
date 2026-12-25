<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Configurable Microsoft 365 / Entra ID application credentials.
 * Reads client_id, client_secret and optional home_tenant_id from data/.private/secrets/m365-app.json (0600).
 * No vendor client_id or tenant_id is hardcoded in the open-source edition.
 *
 * @return array{client_id:string,client_secret:string,home_tenant_id?:string}|null
 */
function flow_m365_app_config(): ?array
{
    $path = flow_data_dir() . '/secrets/m365-app.json';
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $j = json_decode((string) file_get_contents($path), true);
    if (!is_array($j)) {
        return null;
    }
    $id = $j['client_id'] ?? null;
    $secret = $j['client_secret'] ?? null;
    if (!is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $id) !== 1) {
        return null;
    }
    if (!is_string($secret) || $secret === '' || strlen($secret) > 300 || preg_match('/\s/', $secret) === 1 || str_starts_with($secret, 'DIN_')) {
        return null;
    }
    $out = ['client_id' => strtolower($id), 'client_secret' => $secret];
    $home = $j['home_tenant_id'] ?? null;
    if (is_string($home) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $home) === 1) {
        $out['home_tenant_id'] = strtolower($home);
    }

    return $out;
}

function flow_m365_app_client_id(): string
{
    $cfg = flow_m365_app_config();
    return is_array($cfg) ? (string) $cfg['client_id'] : '';
}

function flow_m365_home_tenant_id(): string
{
    $cfg = flow_m365_app_config();
    return is_array($cfg) ? (string) ($cfg['home_tenant_id'] ?? '') : '';
}

function flow_m365_app_enabled(): bool
{
    return flow_m365_app_config() !== null;
}