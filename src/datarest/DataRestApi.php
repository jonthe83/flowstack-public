<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/data_cutover_all.php';
require_once dirname(__DIR__) . '/remain_sql.php';

/**
 * Behörighet och svar för cutover, rollback och kvarvarande lager.
 * Anropar domänen. Kör ingen SQL och anropar inte förrådet.
 */

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_datarest_api_cutover_all(array $input): array
{
    if (!flow_cutover_all_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'written' => false];
    }
    $result = flow_cutover_all($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;

    return $result;
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_datarest_api_cutover_rollback(array $input): array
{
    if (!flow_cutover_all_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'written' => false];
    }
    $result = flow_cutover_rollback_type($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;

    return $result;
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_datarest_api_remain_import(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'dry' => 1];
    }

    return flow_remain_import($input);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_datarest_api_remain_storage(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'dry' => 1];
    }
    $result = flow_remain_set_storage($input);
    if (empty($result['ok'])) {
        $result['status'] = 400;
    }

    return $result;
}
