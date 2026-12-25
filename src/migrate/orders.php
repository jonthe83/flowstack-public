<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Ersätts av src/migrate/purchases.php (flow_migrate_purchases_rows).
 * Registret anropar purchases, inte orders.
 * Grupp B. Ersätt kroppen om gränssnittet i README behålls.
 * flow_migrate_orders_migrate finns kvar och svarar retired.
 * Registret slår om id orders till purchases, så den här modulen körs inte.
 *
 * @return array<string, mixed>
 */
function flow_migrate_orders_module(): array
{
    return [
        'type' => 'orders',
        'group' => 'B',
        'title' => 'Ordrar',
        'tables' => ['purchases'],
        'json' => ['data/purchases.json'],
        'authoritative_sql' => 'flow_migrate_orders_authoritative_sql',
        'migrate' => 'flow_migrate_orders_migrate',
        'verify' => 'flow_migrate_orders_verify',
    ];
}

function flow_migrate_orders_authoritative_sql(): bool
{
    return function_exists('flow_purchases_mysql_live') && flow_purchases_mysql_live();
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_migrate_orders_migrate(array $input): array
{
    unset($input);

    return flow_migrate_retired_shape('orders');
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_migrate_orders_verify(array $input): array
{
    unset($input);

    return flow_migrate_retired_shape('orders');
}

/** @return array<string, mixed> */
function flow_migrate_orders_already(): array
{
    $count = 0;
    if (function_exists('flow_purchase_all')) {
        $count = count(flow_purchase_all());
    }
    return flow_migrate_shape('orders', [
        'ok' => true,
        'dry' => true,
        'match' => true,
        'skipped' => true,
        'json_count' => $count,
        'sql_count' => $count,
    ]);
}
