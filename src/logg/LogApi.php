<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/LogDomain.php';

/**
 * Hookens API för logs.import och logs.dedupe.
 * Inloggningen med cron-token stannar här. Repositoryt anropas inte.
 * Inget utskick.
 */

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_log_import_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    return flow_log_import($input);
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_log_dedupe_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    return flow_log_dedupe($input);
}

