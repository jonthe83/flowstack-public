<?php

declare(strict_types=1);

/**
 * Engångsrensning av job-bytes på avslutade rader i mail_queue och send_queue.
 * Torrkörning räknar bara. Skrivläge sätter job = NULL på mail_queue (slutstatus)
 * och krymper send_queue.job till samma tråd-id-stubbe som den dagliga rensningen,
 * därefter OPTIMIZE TABLE (bara MySQL). Raderna och all metadata behålls.
 * Status waiting, sending och pending rörs aldrig. src/send_guard* ändras inte.
 * Bara den anropande kunden (flow_tenant_param()); andra kunders köer läses eller skrivs aldrig.
 * Svaret har bara siffror, inga mottagare, ämnen, tråd-id eller job-innehåll.
 */

require_once __DIR__ . '/MailQueueRepository.php';

/** Stubb-prefix: base64 av a:1:{s:9:"thread_id"; — samma som flow_send_guard_purge_sent_jobs. */
const FLOW_QUEUE_PURGE_STUB_PREFIX = 'YToxOntzOjk6InRocmVhZF9pZCI7';

function flow_queue_purge_is_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $v = $input['dry'];

    return !($v === 0 || $v === '0' || $v === false);
}

/**
 * @return array{rows:int,job_rows:int,job_bytes:int,waiting_rows:int}
 */
function flow_queue_purge_mail_counts(PDO $pdo, int $tenant): array
{
    return flow_mail_queue_repo($pdo)->purgeCounts($tenant);
}

/**
 * job_rows/job_bytes: avslutade rader vars job inte redan är stubbe (det som skrivläget krymper).
 *
 * @return array{rows:int,job_rows:int,job_bytes:int,waiting_rows:int}
 */
function flow_queue_purge_send_counts(PDO $pdo, int $tenant): array
{
    $prefix = FLOW_QUEUE_PURGE_STUB_PREFIX . '%';
    $st = $pdo->prepare(
        "SELECT COUNT(*) AS n, SUM(CASE WHEN job IS NOT NULL AND job NOT LIKE ? THEN 1 ELSE 0 END) AS jobs,"
        . " COALESCE(SUM(CASE WHEN job IS NOT NULL AND job NOT LIKE ? THEN LENGTH(job) ELSE 0 END), 0) AS bytes"
        . " FROM send_queue WHERE tenant_id = ? AND status IN ('sent', 'failed', 'cancelled')"
    );
    $st->execute([$prefix, $prefix, $tenant]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $w = $pdo->prepare(
        "SELECT COUNT(*) FROM send_queue WHERE tenant_id = ? AND status IN ('waiting', 'sending', 'pending')"
    );
    $w->execute([$tenant]);

    return [
        'rows' => (int) ($r['n'] ?? 0),
        'job_rows' => (int) ($r['jobs'] ?? 0),
        'job_bytes' => (int) ($r['bytes'] ?? 0),
        'waiting_rows' => (int) $w->fetchColumn(),
    ];
}

function flow_queue_purge_mail_jobs(PDO $pdo, int $tenant, ?callable $timeUp = null): int
{
    return flow_mail_queue_repo($pdo)->purgeAllDoneJobs($tenant, $timeUp);
}

function flow_queue_purge_send_jobs(PDO $pdo, int $tenant, ?callable $timeUp = null): int
{
    if (!function_exists('flow_inkorg_thread_send_log_job_thread')) {
        $auto = dirname(__DIR__) . '/inkorg_auto.php';
        if (is_file($auto)) {
            require_once $auto;
        }
    }
    if (!function_exists('flow_inkorg_thread_send_log_job_thread')) {
        return 0;
    }
    $prefix = FLOW_QUEUE_PURGE_STUB_PREFIX . '%';
    $sel = $pdo->prepare(
        "SELECT id FROM send_queue WHERE tenant_id = ? AND status IN ('sent', 'failed', 'cancelled')"
        . " AND job IS NOT NULL AND job NOT LIKE ? AND id > ? ORDER BY id LIMIT 500"
    );
    $get = $pdo->prepare(
        "SELECT job FROM send_queue WHERE tenant_id = ? AND id = ? AND status IN ('sent', 'failed', 'cancelled')"
    );
    $upd = $pdo->prepare(
        "UPDATE send_queue SET job = ? WHERE tenant_id = ? AND id = ? AND status IN ('sent', 'failed', 'cancelled')"
    );
    $changed = 0;
    $last = 0;
    $stop = false;
    for ($round = 0; $round < 40 && !$stop; $round++) {
        if ($timeUp !== null && $timeUp()) {
            break;
        }
        $sel->execute([$tenant, $prefix, $last]);
        $ids = $sel->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($ids === []) {
            break;
        }
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $roundChanged = 0;
            foreach ($ids as $n => $id) {
                if ($n > 0 && $timeUp !== null && $timeUp()) {
                    $stop = true;
                    break;
                }
                $last = (int) $id;
                $get->execute([$tenant, $last]);
                $old = $get->fetchColumn();
                $get->closeCursor();
                if (!is_string($old)) {
                    continue;
                }
                $stub = base64_encode(serialize(['thread_id' => flow_inkorg_thread_send_log_job_thread($old)]));
                if ($old === $stub) {
                    continue;
                }
                unset($old);
                $upd->execute([$stub, $tenant, $last]);
                $roundChanged += $upd->rowCount();
            }
            if ($own) {
                $pdo->commit();
            }
            $changed += $roundChanged;
        } catch (Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    return $changed;
}

/** Tabellnamnet måste komma ur den fasta listan, aldrig ur indata. Returnerar 1 om OPTIMIZE kördes. */
function flow_queue_purge_optimize(PDO $pdo, string $table): int
{
    $sql = match ($table) {
        'mail_queue' => 'OPTIMIZE TABLE mail_queue',
        'send_queue' => 'OPTIMIZE TABLE send_queue',
        default => null,
    };
    if ($sql === null) {
        return 0;
    }
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return 0;
    }
    if (function_exists('flow_tenant_table_exists') && !flow_tenant_table_exists($pdo, 'mysql', $table)) {
        return 0;
    }
    try {
        $stmt = $pdo->query($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->fetchAll();
            $stmt->closeCursor();
        }
        error_log('flow queue purge optimize ' . $table);

        return 1;
    } catch (Throwable $e) {
        error_log('flow queue purge optimize ' . $table . ' ' . $e::class);

        return 0;
    }
}

/**
 * @return array<string,mixed>
 */
function flow_queue_purge_done_jobs(bool $write, ?callable $timeUp = null): array
{
    $tenant = (int) flow_tenant_param();
    $out = [
        'ok' => true,
        'action' => 'queue.purge_done_jobs',
        'dry' => $write ? 0 : 1,
        'written' => false,
        'tenant_id' => $tenant,
    ];
    $mailPdo = function_exists('flow_mail_queue_pdo') ? flow_mail_queue_pdo() : null;
    $sendPdo = function_exists('flow_send_guard_pdo') ? flow_send_guard_pdo() : null;

    if ($mailPdo instanceof PDO) {
        $out['mail_queue'] = flow_queue_purge_mail_counts($mailPdo, $tenant) + ['purged_rows' => 0, 'optimized' => 0];
    } else {
        $out['mail_queue'] = ['ok' => false, 'rows' => 0, 'job_rows' => 0, 'job_bytes' => 0, 'waiting_rows' => 0, 'purged_rows' => 0, 'optimized' => 0];
    }
    if ($sendPdo instanceof PDO) {
        $out['send_queue'] = flow_queue_purge_send_counts($sendPdo, $tenant) + ['purged_rows' => 0, 'optimized' => 0];
    } else {
        $out['send_queue'] = ['ok' => false, 'rows' => 0, 'job_rows' => 0, 'job_bytes' => 0, 'waiting_rows' => 0, 'purged_rows' => 0, 'optimized' => 0];
    }

    if (!$write) {
        return $out;
    }

    if ($mailPdo instanceof PDO) {
        $out['mail_queue']['purged_rows'] = flow_queue_purge_mail_jobs($mailPdo, $tenant, $timeUp);
        $out['mail_queue']['optimized'] = flow_queue_purge_optimize($mailPdo, 'mail_queue');
        $out['mail_queue'] = flow_queue_purge_mail_counts($mailPdo, $tenant) + [
            'purged_rows' => $out['mail_queue']['purged_rows'],
            'optimized' => $out['mail_queue']['optimized'],
        ];
    }
    if ($sendPdo instanceof PDO) {
        $out['send_queue']['purged_rows'] = flow_queue_purge_send_jobs($sendPdo, $tenant, $timeUp);
        $out['send_queue']['optimized'] = flow_queue_purge_optimize($sendPdo, 'send_queue');
        $out['send_queue'] = flow_queue_purge_send_counts($sendPdo, $tenant) + [
            'purged_rows' => $out['send_queue']['purged_rows'],
            'optimized' => $out['send_queue']['optimized'],
        ];
    }
    $out['written'] = true;

    return $out;
}

/** @param array<string,mixed> $input @return array<string,mixed> */
function flow_queue_purge_done_jobs_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_queue_purge_done_jobs(!flow_queue_purge_is_dry($input));
    $result['status'] = 200;

    return $result;
}
