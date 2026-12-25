<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../webshop/WebshopRepository.php';

/**
 * data/webshop-orders.json → log_webshop_orders.
 * Ingen flagga, inget hook. Live MySQL skriver redan samma tabell.
 * Schemat ligger i WebshopRepository.
 */

function flow_migrate_webshop_orders_module(): array
{
    return flow_migrate_module(
        'webshop_orders',
        'log_webshop_orders',
        'data/webshop-orders.json',
        'order_key',
        ['order_key', 'payload'],
        WebshopRepository::mysqlSchemaSql(),
        WebshopRepository::sqliteSchemaSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_webshop_orders_rows(array $source): array
{
    $rows = [];
    foreach ($source as $key => $row) {
        if (!is_string($key) || $key === '' || !is_array($row)) {
            continue;
        }
        $payload = json_encode(flow_migrate_sort($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows[] = [
            'order_key' => $key,
            'payload' => is_string($payload) ? $payload : '{}',
        ];
    }
    return flow_migrate_project($rows, 'order_key', flow_migrate_webshop_orders_module()['columns']);
}

function flow_migrate_webshop_orders_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_webshop_orders_rows($source));
}
