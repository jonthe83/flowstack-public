<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';
require_once __DIR__ . '/json_sql_roll.php';

/**
 * Hook inkorg_views.sql_resync.
 * Lägger filter och priority om de saknas, och uppdaterar rader som skiljer sig.
 * Extra SQL-rader lämnas. rules.json skrivs inte. dry saknas betyder dry=1.
 */

/** Samma PDO som kalenderlogg och raderade ordrar: MySQL-butiken först, sedan testharnessens sqlite. */
function flow_inkorg_views_sql_pdo(): ?PDO
{
    if (function_exists('flow_sql_store_pdo')) {
        $pdo = flow_sql_store_pdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }
    if (function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }

    return $store instanceof FlowPdoStore ? $store->pdo() : null;
}

function flow_inkorg_views_sql_boot(): void
{
    if (!function_exists('flow_migrate_inkorg_views_rows') || !function_exists('flow_migrate_inkorg_views_module')) {
        require_once __DIR__ . '/migrate/inkorg_views.php';
    }
}

function flow_inkorg_views_sql_dry(array $input): bool
{
    if (array_key_exists('write', $input) && ($input['write'] === 1 || $input['write'] === '1' || $input['write'] === true)) {
        return false;
    }
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];

    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

/** @return list<string> */
function flow_inkorg_views_sql_columns(PDO $pdo): array
{
    try {
        return InboxRestRepository::viewsColumns($pdo);
    } catch (Throwable) {
        return [];
    }
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_views_sql_resync(array $input): array
{
    $dry = flow_inkorg_views_sql_dry($input);
    $rulesPath = (function_exists('flow_data_dir') ? flow_data_dir() : '') . '/inkorg/rules.json';
    if (flow_sql_json_source_missing($rulesPath, ['views'])) {
        return flow_sql_json_source_skip($dry, 'inkorg_views.sql_resync') + [
            'json_rows' => 0,
        ];
    }
    if (array_key_exists('rollback', $input)) {
        $on = !($input['rollback'] === false || $input['rollback'] === 0 || $input['rollback'] === '0' || $input['rollback'] === 'false');
        if (!$dry && function_exists('flow_json_sql_rollback_set')) {
            flow_json_sql_rollback_set('inkorg_views_json', $on);
        }

        return [
            'ok' => true,
            'dry' => $dry,
            'action' => 'inkorg_views.sql_resync',
            'rollback' => $on,
            'would_rollback' => 1,
            'written' => !$dry,
            'file_unchanged' => true,
            'updated' => 0,
            'inserted' => 0,
            'would_update' => 0,
            'would_insert' => 0,
            'differ' => 0,
        ];
    }
    flow_inkorg_views_sql_boot();
    $pdo = flow_inkorg_views_sql_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_inkorg_views_rows') || !function_exists('flow_migrate_inkorg_views_module')) {
        return ['ok' => false, 'dry' => $dry, 'error' => 'Ingen SQL-databas.', 'file_unchanged' => true];
    }
    $disk = function_exists('flow_inkorg_json_side_disk') ? flow_inkorg_json_side_disk('rules.json') : null;
    $jsonRows = flow_migrate_inkorg_views_rows(is_array($disk) ? $disk : []);
    $have = flow_inkorg_views_sql_columns($pdo);
    $missing = [];
    foreach (['filter', 'priority'] as $column) {
        if (!in_array($column, $have, true)) {
            $missing[] = $column;
        }
    }
    $sqlById = [];
    if ($have !== []) {
        $wanted = array_values(array_intersect(['view_id', 'name', 'position', 'payload', 'filter', 'priority'], $have));
        if ($wanted !== []) {
            try {
                foreach (InboxRestRepository::viewsRows($pdo, $wanted) as $row) {
                    if (is_array($row) && (string) ($row['view_id'] ?? '') !== '') {
                        $sqlById[(string) $row['view_id']] = $row;
                    }
                }
            } catch (Throwable) {
                $sqlById = [];
            }
        }
    }
    $pending = [];
    $differ = 0;
    $wouldUpdate = 0;
    $wouldInsert = 0;
    foreach ($jsonRows as $row) {
        $id = (string) ($row['view_id'] ?? '');
        if ($id === '' || !isset($sqlById[$id])) {
            $wouldInsert++;
            $pending[] = $row;
            continue;
        }
        $sqlRow = $sqlById[$id];
        $valueDiffer = (string) ($sqlRow['name'] ?? '') !== (string) $row['name']
            || (int) ($sqlRow['position'] ?? -1) !== (int) $row['position']
            || (string) ($sqlRow['payload'] ?? '') !== (string) $row['payload'];
        if (in_array('filter', $have, true) && (string) ($sqlRow['filter'] ?? '') !== (string) $row['filter']) {
            $valueDiffer = true;
        }
        if (in_array('priority', $have, true) && (int) ($sqlRow['priority'] ?? 0) !== (int) $row['priority']) {
            $valueDiffer = true;
        }
        $needsColumns = $missing !== [] && ((string) $row['filter'] !== '' && (string) $row['filter'] !== '[]' && (string) $row['filter'] !== '{}' || (int) $row['priority'] !== 0);
        if ($valueDiffer) {
            $differ++;
        }
        if ($valueDiffer || $needsColumns) {
            $wouldUpdate++;
            $pending[] = $row;
        }
    }
    $sqlOnly = 0;
    $jsonIds = [];
    foreach ($jsonRows as $row) {
        $jsonIds[(string) ($row['view_id'] ?? '')] = true;
    }
    foreach ($sqlById as $id => $_row) {
        if (!isset($jsonIds[$id])) {
            $sqlOnly++;
        }
    }
    $updated = 0;
    $inserted = 0;
    $blocked = false;
    if (!$dry && ($pending !== [] || $missing !== [])) {
        if ($have !== [] && $missing !== []) {
            // Kolumnerna läggs av migreringen (flow_ensure_inkorg_views_columns, deployens schemasteg), aldrig av kroken.
            $blocked = true;
        } else {
            $module = flow_migrate_inkorg_views_module();
            flow_migrate_ensure($pdo, $module); // tabellen saknades: skapas med alla kolumner
            if ($pending !== [] && function_exists('flow_migrate_upsert')) {
                flow_migrate_upsert($pdo, $module, $pending, true);
            }
            $updated = $wouldUpdate;
            $inserted = $wouldInsert;
        }
    }

    return [
        'ok' => true,
        'dry' => $dry,
        'action' => 'inkorg_views.sql_resync',
        'json_rows' => count($jsonRows),
        'sql_rows' => count($sqlById),
        'differ' => $differ,
        'would_update' => $wouldUpdate,
        'would_insert' => $wouldInsert,
        'would' => $wouldUpdate + $wouldInsert,
        'updated' => $updated,
        'inserted' => $inserted,
        'columns_missing' => $missing,
        'blocked' => $blocked ? 'columns_missing' : '',
        'would_add_columns' => $missing,
        'sql_only' => $sqlOnly,
        'written' => !$dry && ($updated + $inserted) > 0,
        'file_unchanged' => true,
        'rollback' => function_exists('flow_json_sql_rollback') && flow_json_sql_rollback('inkorg_views_json'),
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_views_sql_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_inkorg_views_sql_resync($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;

    return $result;
}
