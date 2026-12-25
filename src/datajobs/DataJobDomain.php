<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/DataJobRepository.php';
require_once dirname(__DIR__) . '/datastore.php';

/**
 * Regler för bakgrundsjobb: ett jobb per typ, återupptagning och maskering.
 * Läser och skriver genom repositoryt. Migrate och konflikter är samma anrop
 * som tidigare. Det här lagret öppnar inget nät och skickar inget.
 * Personnummer och långa sifferlöp maskas. Negativa belopp och antal lämnas.
 */

/** Ett tyst jobb räknas som dött efter 15 minuter, samma budget som svepet. */
const FLOW_DATA_JOB_STALE_SEC = 900;

function flow_data_job_now(): string
{
    return date('Y-m-d H:i:s');
}

function flow_data_job_fresh(string $heartbeat): bool
{
    $beat = strtotime($heartbeat);
    if ($beat === false) {
        return false;
    }

    return $beat >= time() - FLOW_DATA_JOB_STALE_SEC;
}

function flow_data_job_json(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return is_string($json) ? $json : '{}';
}

/** @return mixed */
function flow_data_job_public(mixed $value): mixed
{
    if (is_string($value)) {
        return preg_replace('/\d{10,}/', '######', $value) ?? $value;
    }
    if (!is_array($value)) {
        return $value;
    }
    $drop = ['samples', 'before_json', 'after_json', 'personnummer', 'pnr', 'SocialSecurityNumber', 'OrganisationNumber'];
    $out = [];
    foreach ($value as $key => $item) {
        if (in_array((string) $key, $drop, true)) {
            continue;
        }
        $out[$key] = flow_data_job_public($item);
    }

    return $out;
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_data_job_accept(string $type, array $input): array
{
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Ingen SQL-databas.', 'status' => 400];
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $ownTx = false;
    try {
        flow_ensure_data_jobs($pdo, $driver);
        $ownTx = flow_data_job_tx_begin($pdo);
        $now = flow_data_job_now();
        $lock = flow_data_job_lock_row($pdo, $type, true);
        if (is_array($lock) && flow_data_job_fresh((string) ($lock['heartbeat_at'] ?? ''))) {
            flow_data_job_tx_finish($pdo, $ownTx, true);

            return [
                'ok' => false,
                'error' => 'Ett jobb av samma typ kör redan.',
                'job_id' => (string) ($lock['job_id'] ?? ''),
                'state' => 'running',
                'status' => 409,
            ];
        }
        $open = flow_data_job_open($pdo, $type);
        $resumed = is_array($open);
        if ($resumed) {
            // Ett torrt anrop får aldrig ta upp ett skarpt jobb (och tvärtom): jobbet körs med sin sparade payload.
            $saved = json_decode((string) ($open['payload_json'] ?? ''), true);
            if (flow_data_backend_wants_dry(is_array($saved) ? $saved : []) !== flow_data_backend_wants_dry($input)) {
                flow_data_job_tx_finish($pdo, $ownTx, true);

                return [
                    'ok' => false,
                    'error' => 'Ett öppet jobb av samma typ har ett annat läge (torr eller skarp). Avbryt det med data.job_cancel först.',
                    'job_id' => (string) ($open['job_id'] ?? ''),
                    'state' => (string) ($open['status'] ?? ''),
                    'status' => 409,
                ];
            }
            $jobId = (string) ($open['job_id'] ?? '');
            flow_data_job_repo($pdo)->touch($jobId, $now);
        } else {
            $jobId = bin2hex(random_bytes(16));
            flow_data_job_repo($pdo)->insertQueued($jobId, $type, flow_data_job_json($input), $now);
        }
        flow_data_job_lock_write($pdo, $driver, $type, $jobId, $now);
        flow_data_job_tx_finish($pdo, $ownTx, true);
    } catch (Throwable) {
        flow_data_job_tx_finish($pdo, $ownTx, false);

        return ['ok' => false, 'error' => 'Jobbet gick inte att starta.', 'status' => 400];
    }

    return [
        'ok' => true,
        'job_id' => $jobId,
        'state' => $resumed ? 'running' : 'queued',
        'resumed' => $resumed,
        'status' => 200,
        'background' => true,
    ];
}

function flow_data_job_run(string $jobId): void
{
    @ignore_user_abort(true);
    @set_time_limit(0);
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO || !preg_match('/^[a-f0-9]{32}$/', $jobId)) {
        return;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_data_jobs($pdo, $driver);
    $job = flow_data_job_row($pdo, $jobId);
    if ($job === null) {
        return;
    }
    $type = (string) ($job['job_type'] ?? '');
    $status = (string) ($job['status'] ?? '');
    if ($status === 'done' || $status === 'error' || $status === 'cancelled') {
        return;
    }
    $lock = flow_data_job_lock_row($pdo, $type);
    if (is_array($lock) && (string) ($lock['job_id'] ?? '') !== $jobId && flow_data_job_fresh((string) ($lock['heartbeat_at'] ?? ''))) {
        return;
    }
    $owns = false;
    $state = [];
    try {
        if (!flow_data_job_claim($pdo, $jobId) || !flow_data_job_heartbeat($pdo, $driver, $type, $jobId)) {
            return;
        }
        $owns = true;
        if ($type === 'kontakter.conflicts') {
            flow_data_job_run_conflicts($pdo, $driver, $jobId, $job);
            return;
        }
        if ($type !== 'data.migrate_all') {
            flow_data_job_fail($pdo, $jobId, 'Okänd jobbtyp.');
            return;
        }
        $decoded = json_decode((string) ($job['state_json'] ?? ''), true);
        if (!is_array($decoded) || !isset($decoded['phase'])) {
            $payload = json_decode((string) ($job['payload_json'] ?? ''), true);
            $state = flow_data_migrate_initial(is_array($payload) ? $payload : []);
        } else {
            $state = $decoded;
        }
        if (!empty($state['held']) && empty($state['released']) && empty($state['done']) && empty($state['dry'])) {
            if (!flow_data_maintenance()) {
                flow_data_maintenance_set(true);
            } else {
                flow_data_maintenance_touch();
            }
            $GLOBALS['_FLOW_DATA_MIGRATE'] = true;
            $GLOBALS['_FLOW_DATA_MAINTENANCE'] = true;
            $GLOBALS['_FLOW_DATA_JOB_HOLDING_MAINTENANCE'] = true;
            $GLOBALS['_FLOW_DATA_JOB_MAINTENANCE_WAS'] = !empty($state['maintenance_was']);
            flow_data_maintenance_arm_shutdown();
        }
        $store = null;
        if (function_exists('flow_store')) {
            try {
                $opened = flow_store();
                $store = $opened instanceof FlowStore ? $opened : null;
            } catch (Throwable) {
                $store = null;
            }
        }
        $taken = 0;
        do {
            if (!flow_data_job_heartbeat($pdo, $driver, $type, $jobId)) {
                return;
            }
            $state = flow_data_migrate_step($state, $store);
            $taken++;
            if (!flow_data_job_save($pdo, $jobId, $state)) {
                return;
            }
            $max = (int) ($GLOBALS['_FLOW_DATA_JOB_MAX_STEPS'] ?? 0);
            if ($max > 0 && $taken >= $max && empty($state['done'])) {
                return;
            }
        } while (empty($state['done']));
    } catch (Throwable $e) {
        if ($state !== []) {
            flow_data_migrate_release($state);
        }
        flow_data_job_fail($pdo, $jobId, $e->getMessage());
    } finally {
        if ($owns) {
            flow_data_job_lock_release($pdo, $type, $jobId);
        }
    }
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_data_job_status(array $input): array
{
    $jobId = trim((string) ($input['job_id'] ?? ''));
    if (!preg_match('/^[a-f0-9]{32}$/', $jobId)) {
        return ['ok' => false, 'error' => 'job_id saknas.', 'status' => 400];
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Ingen SQL-databas.', 'status' => 400];
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_data_jobs($pdo, $driver);
    $row = flow_data_job_row($pdo, $jobId);
    if ($row === null) {
        return ['ok' => false, 'error' => 'Jobbet finns inte.', 'status' => 404];
    }
    $progress = json_decode((string) ($row['progress_json'] ?? ''), true);
    $result = null;
    $state = (string) ($row['status'] ?? '');
    if ($state === 'done' || $state === 'error') {
        $decoded = json_decode((string) ($row['result_json'] ?? ''), true);
        $result = is_array($decoded) ? $decoded : ['ok' => false];
    }

    return [
        'ok' => true,
        'job_id' => $jobId,
        'state' => $state,
        'progress' => is_array($progress) ? $progress : [],
        'result' => $result,
        'status' => 200,
    ];
}

/** @param array<string, mixed> $job */
function flow_data_job_run_conflicts(PDO $pdo, string $driver, string $jobId, array $job): void
{
    require_once dirname(__DIR__) . '/kontakter_conflicts.php';
    $decoded = json_decode((string) ($job['state_json'] ?? ''), true);
    if (is_array($decoded) && (string) ($decoded['kind'] ?? '') === 'conflicts' && empty($decoded['done'])) {
        $state = $decoded;
    } else {
        $payload = json_decode((string) ($job['payload_json'] ?? ''), true);
        $input = is_array($payload) ? $payload : [];
        $input['action'] = 'kontakter.conflicts';
        $state = flow_kontakter_conflicts_initial($input);
    }
    try {
        if (!flow_data_job_save($pdo, $jobId, $state)) {
            return;
        }
        $taken = 0;
        do {
            if (!flow_data_job_heartbeat($pdo, $driver, 'kontakter.conflicts', $jobId)) {
                return;
            }
            $state = flow_kontakter_conflicts_chunk($state, null);
            $taken++;
            if (!flow_data_job_save($pdo, $jobId, $state)) {
                return;
            }
            $max = (int) ($GLOBALS['_FLOW_DATA_JOB_MAX_STEPS'] ?? 0);
            if ($max > 0 && $taken >= $max && empty($state['done'])) {
                return;
            }
        } while (empty($state['done']));
    } finally {
        flow_kontakter_conflicts_cache_clear();
    }
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_data_job_cancel(array $input): array
{
    $jobId = trim((string) ($input['job_id'] ?? ''));
    if (!preg_match('/^[a-f0-9]{32}$/', $jobId)) {
        return ['ok' => false, 'error' => 'job_id saknas.', 'status' => 400];
    }
    $pdo = flow_data_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Ingen SQL-databas.', 'status' => 400];
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_data_jobs($pdo, $driver);
    $ownTx = false;
    try {
        $ownTx = flow_data_job_tx_begin($pdo);
        $row = flow_data_job_row($pdo, $jobId, true);
        if ($row === null) {
            flow_data_job_tx_finish($pdo, $ownTx, true);

            return ['ok' => false, 'error' => 'Jobbet finns inte.', 'status' => 404];
        }
        $status = (string) ($row['status'] ?? '');
        if ($status === 'cancelled') {
            flow_data_job_tx_finish($pdo, $ownTx, true);

            return ['ok' => true, 'job_id' => $jobId, 'state' => 'cancelled', 'status' => 200];
        }
        if ($status === 'done' || $status === 'error') {
            flow_data_job_tx_finish($pdo, $ownTx, true);

            return ['ok' => false, 'error' => 'Jobbet är redan klart.', 'state' => $status, 'status' => 400];
        }
        $now = flow_data_job_now();
        flow_data_job_repo($pdo)->cancelOpen($jobId, $now);
        flow_data_job_tx_finish($pdo, $ownTx, true);
    } catch (Throwable) {
        flow_data_job_tx_finish($pdo, $ownTx, false);

        return ['ok' => false, 'error' => 'Jobbet gick inte att avbryta.', 'status' => 400];
    }

    return ['ok' => true, 'job_id' => $jobId, 'state' => 'cancelled', 'status' => 200];
}

/** @param array<string, mixed> $state */
function flow_data_job_save(PDO $pdo, string $jobId, array $state): bool
{
    $done = !empty($state['done']);
    $now = flow_data_job_now();
    if ((string) ($state['kind'] ?? '') === 'conflicts') {
        $progressValue = [
            'phase' => (string) ($state['phase'] ?? ''),
            'cursor' => (int) ($state['cursor'] ?? 0),
            'limit' => (int) ($state['limit'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
            'type' => 'kontakter.conflicts',
            'index' => (int) ($state['cursor'] ?? 0),
            'done' => $done,
        ];
    } else {
        $progressValue = flow_data_migrate_progress($state);
    }
    $progress = flow_data_job_json(flow_data_job_public($progressValue));
    $stored = $state;
    unset($stored['result']);
    $stateJson = flow_data_job_json($stored);
    if ($done) {
        $result = flow_data_job_public($state['result'] ?? []);
        flow_data_job_repo($pdo)->markDone($jobId, $progress, $stateJson, flow_data_job_json($result), $now);
    } else {
        flow_data_job_repo($pdo)->markRunning($jobId, $progress, $stateJson, $now);
    }
    $fresh = flow_data_job_row($pdo, $jobId);
    $want = $done ? 'done' : 'running';
    $kept = is_array($fresh) && (string) ($fresh['status'] ?? '') === $want;
    if ($kept && !$done && !empty($state['held']) && empty($state['released'])) {
        flow_data_maintenance_touch();
    }

    return $kept;
}

function flow_data_job_fail(PDO $pdo, string $jobId, string $message): void
{
    $current = flow_data_job_row($pdo, $jobId);
    if (is_array($current) && in_array((string) ($current['status'] ?? ''), ['cancelled', 'done'], true)) {
        return;
    }
    $clean = flow_data_job_public(['ok' => false, 'error' => $message]);
    $now = flow_data_job_now();
    flow_data_job_repo($pdo)->markError(
        $jobId,
        flow_data_job_json(['phase' => 'error', 'done' => true]),
        flow_data_job_json($clean),
        $now
    );
}

function flow_data_job_heartbeat(PDO $pdo, string $driver, string $type, string $jobId): bool
{
    $ownTx = false;
    try {
        $ownTx = flow_data_job_tx_begin($pdo);
        $row = flow_data_job_row($pdo, $jobId, true);
        $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
        if ($status !== 'running') {
            flow_data_job_tx_finish($pdo, $ownTx, true);

            return false;
        }
        $lock = flow_data_job_lock_row($pdo, $type, true);
        if (is_array($lock) && (string) ($lock['job_id'] ?? '') !== $jobId && flow_data_job_fresh((string) ($lock['heartbeat_at'] ?? ''))) {
            flow_data_job_tx_finish($pdo, $ownTx, true);

            return false;
        }
        flow_data_job_lock_write($pdo, $driver, $type, $jobId, flow_data_job_now());
        flow_data_job_tx_finish($pdo, $ownTx, true);
    } catch (Throwable) {
        flow_data_job_tx_finish($pdo, $ownTx, false);

        return false;
    }

    return true;
}
