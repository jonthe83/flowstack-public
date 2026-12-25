<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot data_jobs och data_job_locks.
 * SQLite och MySQL. CREATE ligger kvar i flow_ensure_data_jobs.
 * Inget utskick.
 */
final class FlowDataJobRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    /** @return array<string, mixed>|null */
    public function row(string $jobId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT job_id, job_type, status, progress_json, state_json, result_json, payload_json, heartbeat_at FROM data_jobs WHERE tenant_id = ? AND job_id = ?';
        if ($forUpdate && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $jobId]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function open(string $type): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT job_id, status, heartbeat_at, payload_json FROM data_jobs WHERE tenant_id = ? AND job_type = ? AND status IN (\'queued\', \'running\') ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute([flow_tenant_param(), $type]);
        $row = $stmt->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function lockRow(string $type, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT job_type, job_id, heartbeat_at FROM data_job_locks WHERE tenant_id = ? AND job_type = ?';
        if ($forUpdate && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), self::lockKey($type)]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $row['job_type'] = $type;
        }

        return is_array($row) ? $row : null;
    }

    /** Fas 4: job_type är PK i data_job_locks. Tenant 1 behåller namnet, övriga får `.t{id}` (flow_tenant_settings_key). */
    private static function lockKey(string $type): string
    {
        return flow_tenant_settings_key($type);
    }

    public function touch(string $jobId, string $now): void
    {
        $this->pdo->prepare('UPDATE data_jobs SET heartbeat_at = ?, updated_at = ? WHERE tenant_id = ? AND job_id = ?')->execute([$now, $now, flow_tenant_param(), $jobId]);
    }

    public function insertQueued(string $jobId, string $type, string $payload, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO data_jobs (tenant_id, job_id, job_type, status, progress_json, state_json, result_json, payload_json, heartbeat_at, created_at, updated_at)
             VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $jobId,
            $type,
            'queued',
            '{}',
            '',
            '',
            $payload,
            $now,
            $now,
            $now,
        ]);
    }

    public function claim(string $jobId, string $now): bool
    {
        $this->pdo->prepare('UPDATE data_jobs SET status = ?, updated_at = ? WHERE tenant_id = ? AND job_id = ? AND status IN (\'queued\', \'running\')')
            ->execute(['running', $now, flow_tenant_param(), $jobId]);
        $row = $this->row($jobId);

        return is_array($row) && (string) ($row['status'] ?? '') === 'running';
    }

    public function markRunning(string $jobId, string $progress, string $stateJson, string $now): void
    {
        $this->pdo->prepare(
            'UPDATE data_jobs SET status = ?, progress_json = ?, state_json = ?, heartbeat_at = ?, updated_at = ? WHERE tenant_id = ? AND job_id = ? AND status IN (\'queued\', \'running\')'
        )->execute(['running', $progress, $stateJson, $now, $now, flow_tenant_param(), $jobId]);
    }

    public function markDone(string $jobId, string $progress, string $stateJson, string $result, string $now): void
    {
        $this->pdo->prepare(
            'UPDATE data_jobs SET status = ?, progress_json = ?, state_json = ?, result_json = ?, heartbeat_at = ?, updated_at = ? WHERE tenant_id = ? AND job_id = ? AND status IN (\'queued\', \'running\')'
        )->execute(['done', $progress, $stateJson, $result, $now, $now, flow_tenant_param(), $jobId]);
    }

    public function markError(string $jobId, string $progress, string $result, string $now): void
    {
        $this->pdo->prepare(
            'UPDATE data_jobs SET status = ?, progress_json = ?, result_json = ?, heartbeat_at = ?, updated_at = ? WHERE tenant_id = ? AND job_id = ?'
        )->execute(['error', $progress, $result, $now, $now, flow_tenant_param(), $jobId]);
    }

    public function cancelOpen(string $jobId, string $now): void
    {
        $this->pdo->prepare('UPDATE data_jobs SET status = ?, updated_at = ? WHERE tenant_id = ? AND job_id = ? AND status IN (\'queued\', \'running\')')->execute(['cancelled', $now, flow_tenant_param(), $jobId]);
        $this->pdo->prepare('DELETE FROM data_job_locks WHERE tenant_id = ? AND job_id = ?')->execute([flow_tenant_param(), $jobId]);
    }

    public function lockWrite(string $driver, string $type, string $jobId, string $now): void
    {
        $insert = 'INSERT INTO data_job_locks (tenant_id, job_type, job_id, heartbeat_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?)';
        if ($driver === 'mysql') {
            $sql = $insert . '
            ON DUPLICATE KEY UPDATE job_id = VALUES(job_id), heartbeat_at = VALUES(heartbeat_at)';
        } else {
            $sql = $insert . '
            ON CONFLICT(job_type) DO UPDATE SET job_id = excluded.job_id, heartbeat_at = excluded.heartbeat_at';
        }
        $key = self::lockKey($type);
        flow_tenant_upsert($this->pdo, 'data_job_locks', ['job_type' => $key], $insert, $sql, [$key, $jobId, $now]);
    }

    public function lockRelease(string $type, string $jobId): void
    {
        $this->pdo->prepare('DELETE FROM data_job_locks WHERE tenant_id = ? AND job_type = ? AND job_id = ?')->execute([flow_tenant_param(), self::lockKey($type), $jobId]);
    }

    public function txBegin(): bool
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            if (flow_pdo_in_tx($this->pdo)) {
                return false;
            }
            flow_pdo_begin_immediate($this->pdo);

            return true;
        }
        if ($this->pdo->inTransaction()) {
            return false;
        }
        $this->pdo->beginTransaction();

        return true;
    }

    public function txFinish(bool $own, bool $commit): void
    {
        if (!$own) {
            return;
        }
        $sqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if ($commit) {
            // Ett misslyckat commit får inte se ut som att låset är sparat.
            if ($sqlite) {
                flow_pdo_end($this->pdo, true);

                return;
            }
            if (!$this->pdo->inTransaction()) {
                return;
            }
            $this->pdo->commit();

            return;
        }
        try {
            if ($sqlite) {
                flow_pdo_end($this->pdo, false);

                return;
            }
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } catch (Throwable) {
        }
    }

    /**
     * Körande jobb och lås till sys.health. Ett fel i den ena läsningen
     * lämnar den andra, samma som den tidigare direkta läsningen.
     *
     * @return array{running: list<array<string, string>>, locks: list<array<string, string>>}
     */
    public function health(): array
    {
        $jobs = ['running' => [], 'locks' => []];
        try {
            $stmt = flow_tenant_query($this->pdo, "SELECT job_id, job_type, status, heartbeat_at FROM data_jobs WHERE tenant_id = ? AND status IN ('queued', 'running') ORDER BY heartbeat_at DESC LIMIT 50");
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $jobs['running'][] = [
                    'job_id' => (string) ($row['job_id'] ?? ''),
                    'job_type' => (string) ($row['job_type'] ?? ''),
                    'status' => (string) ($row['status'] ?? ''),
                    'heartbeat_at' => (string) ($row['heartbeat_at'] ?? ''),
                ];
            }
        } catch (Throwable) {
        }
        try {
            $stmt = flow_tenant_query($this->pdo, 'SELECT job_type, job_id, heartbeat_at FROM data_job_locks WHERE tenant_id = ? ORDER BY job_type LIMIT 50');
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $jobs['locks'][] = [
                    'job_type' => (string) preg_replace('/\.t\d+$/', '', (string) ($row['job_type'] ?? '')),
                    'job_id' => (string) ($row['job_id'] ?? ''),
                    'heartbeat_at' => (string) ($row['heartbeat_at'] ?? ''),
                ];
            }
        } catch (Throwable) {
        }

        return $jobs;
    }

    public function latestResultJson(string $type, string $status): mixed
    {
        $stmt = $this->pdo->prepare(
            'SELECT result_json FROM data_jobs WHERE tenant_id = ? AND job_type = ? AND status = ? ORDER BY updated_at DESC, job_id DESC LIMIT 1'
        );
        $stmt->execute([flow_tenant_param(), $type, $status]);

        return $stmt->fetchColumn();
    }
}

function flow_data_job_repo(PDO $pdo): FlowDataJobRepository
{
    return FlowDataJobRepository::on($pdo);
}

/** @return array<string, mixed>|null */
function flow_data_job_row(PDO $pdo, string $jobId, bool $forUpdate = false): ?array
{
    return flow_data_job_repo($pdo)->row($jobId, $forUpdate);
}

/** @return array<string, mixed>|null */
function flow_data_job_open(PDO $pdo, string $type): ?array
{
    return flow_data_job_repo($pdo)->open($type);
}

/** @return array<string, mixed>|null */
function flow_data_job_lock_row(PDO $pdo, string $type, bool $forUpdate = false): ?array
{
    return flow_data_job_repo($pdo)->lockRow($type, $forUpdate);
}

function flow_data_job_claim(PDO $pdo, string $jobId): bool
{
    return flow_data_job_repo($pdo)->claim($jobId, flow_data_job_now());
}

function flow_data_job_lock_write(PDO $pdo, string $driver, string $type, string $jobId, string $now): void
{
    flow_data_job_repo($pdo)->lockWrite($driver, $type, $jobId, $now);
}

function flow_data_job_lock_release(PDO $pdo, string $type, string $jobId): void
{
    flow_data_job_repo($pdo)->lockRelease($type, $jobId);
}

function flow_data_job_tx_begin(PDO $pdo): bool
{
    return flow_data_job_repo($pdo)->txBegin();
}

function flow_data_job_tx_finish(PDO $pdo, bool $own, bool $commit): void
{
    flow_data_job_repo($pdo)->txFinish($own, $commit);
}

/** @return array{running: list<array<string, string>>, locks: list<array<string, string>>} */
function flow_data_job_health(PDO $pdo): array
{
    return flow_data_job_repo($pdo)->health();
}

function flow_data_job_latest_result_json(PDO $pdo, string $type, string $status): mixed
{
    return flow_data_job_repo($pdo)->latestResultJson($type, $status);
}
