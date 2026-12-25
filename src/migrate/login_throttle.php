<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../users/LoginThrottleRepository.php';

/**
 * data/login-throttle.json → login_throttle. En rad per adress, utan att logga adressen.
 * Schemat ligger i LoginThrottleRepository.
 */

function flow_migrate_login_throttle_module(): array
{
    return flow_migrate_declare(
        'login_throttle',
        'login_throttle',
        'data/login-throttle.json',
        'ip_key',
        ['ip_key', 'fails', 'until', 'payload'],
        LoginThrottleRepository::mysqlSchemaSql(),
        LoginThrottleRepository::sqliteSchemaSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_login_throttle_rows(array $source): array
{
    $map = isset($source['ips']) && is_array($source['ips']) ? $source['ips'] : $source;
    $rows = [];
    foreach ($map as $ip => $row) {
        if ((!is_string($ip) && !is_int($ip)) || !is_array($row)) {
            continue;
        }
        $key = trim((string) $ip);
        if ($key === '' || $key === 'ips') {
            continue;
        }
        $clean = [
            'fails' => max(0, (int) ($row['fails'] ?? 0)),
            'until' => max(0, (int) ($row['until'] ?? 0)),
        ];
        $rows[] = [
            'ip_key' => $key,
            'fails' => $clean['fails'],
            'until' => $clean['until'],
            'payload' => flow_migrate_payload($clean),
        ];
    }

    return flow_migrate_project($rows, 'ip_key', flow_migrate_login_throttle_module()['columns']);
}

function flow_migrate_login_throttle_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_login_throttle_rows($source));
}
