<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/calendar/CalendarLog.php';

/**
 * API för hook calendar_log.sql_resync. Reglerna ligger i CalendarLog.
 */

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_calendar_log_sql_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_calendar_log_sql_resync($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;

    return $result;
}
