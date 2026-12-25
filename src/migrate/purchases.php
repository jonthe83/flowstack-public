<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once dirname(__DIR__) . '/orders/OrderRepository.php';

/**
 * data/purchases.json → purchases. Ingen flagga, inget hook.
 * payload är kanonisk JSON. Personnummer stannar i payload och skrivs inte i loggar.
 * flow_idnr_normalize_row körs bara om den redan är laddad, så checksumman
 * är densamma i ett rent test och i appen när id-fält saknas.
 */

function flow_migrate_purchases_module(): array
{
    [$mysql, $sqlite] = flow_order_repository()->migratePurchasesDdl();

    return flow_migrate_module(
        'purchases',
        'purchases',
        'data/purchases.json',
        'reminder_id',
        ['reminder_id', 'payload', 'updated_at', 'company', 'kind', 'seller', 'klart', 'created_at'],
        $mysql,
        $sqlite,
        ['reminders']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_purchases_rows(array $source): array
{
    $list = array_is_list($source) ? $source : array_values($source);
    $rows = [];
    $stamp = '1970-01-01 00:00:00';
    foreach ($list as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (function_exists('flow_idnr_normalize_row')) {
            $row = flow_idnr_normalize_row($row);
        }
        $id = (int) ($row['reminder_id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $payload = json_encode(flow_migrate_sort($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows[] = [
            'reminder_id' => $id,
            'payload' => is_string($payload) ? $payload : '{}',
            'updated_at' => flow_migrate_text(isset($row['updated_at']) ? (string) $row['updated_at'] : null) ?? $stamp,
            'company' => flow_migrate_company($row['company'] ?? null, false),
            'kind' => flow_migrate_text(isset($row['kind']) ? (string) $row['kind'] : null),
            'seller' => flow_migrate_text(isset($row['seller']) ? (string) $row['seller'] : null),
            'klart' => !empty($row['klart']) ? 1 : 0,
            'created_at' => flow_migrate_text(isset($row['created_at']) ? (string) $row['created_at'] : null),
        ];
    }
    return flow_migrate_project($rows, 'reminder_id', flow_migrate_purchases_module()['columns']);
}

function flow_migrate_purchases_checksum(array $rows): string
{
    return flow_migrate_checksum(flow_migrate_purchases_rows($rows));
}

function flow_migrate_purchases_authoritative_sql(): bool
{
    return function_exists('flow_purchases_mysql_live') && flow_purchases_mysql_live();
}
