<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/SnapshotsDomain.php';

/**
 * Hookens API. Ingen sida ritades om.
 * snapshots.audit, snapshots.backfill, snapshots.backfill_undo och snapshots.counts.
 * Inloggningen stannar här. Inget utskick.
 */

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_snapshots_handle(array $input): array
{
    $action = (string) ($input['action'] ?? '');
    if ($action === 'snapshots.audit') {
        return flow_snapshots_scrub(flow_snapshots_audit($input));
    }
    if ($action === 'snapshots.backfill_undo') {
        return flow_snapshots_backfill_undo($input);
    }
    if ($action === 'snapshots.backfill') {
        return flow_snapshots_backfill($input);
    }
    if ($action === 'snapshots.counts') {
        return flow_snapshots_counts();
    }

    return ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_snapshots_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }

    return flow_snapshots_handle($input);
}
