<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som läser och skriver tabellen job_state (hyra och hälsa per kund och bakgrundsjobb).
 * Se docs/bakgrundsjobb.md avsnitt 3 och 4. SQLite och MySQL. Varje rad bär tenant_id (flow är 1).
 *
 * Hyran är en tidpunkt (lease_until, sekunder sedan epoken), inget lås som måste släppas.
 * Den tas med en villkorad UPDATE eller en INSERT som bara går igenom när ingen giltig hyra finns.
 */
final class FlowJobStateRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Idempotent. Anropas av flow_ensure_job_state() i src/db.php. */
    public function ensure(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS job_state (
                    tenant_id INT NOT NULL,
                    job VARCHAR(32) NOT NULL,
                    lease_until BIGINT NOT NULL DEFAULT 0,
                    lease_token VARCHAR(32) NOT NULL DEFAULT \'\',
                    run_id VARCHAR(32) NOT NULL DEFAULT \'\',
                    next_due_at BIGINT NOT NULL DEFAULT 0,
                    last_start_at DATETIME NULL DEFAULT NULL,
                    last_end_at DATETIME NULL DEFAULT NULL,
                    last_ok_at DATETIME NULL DEFAULT NULL,
                    last_error_at DATETIME NULL DEFAULT NULL,
                    last_outcome VARCHAR(16) NOT NULL DEFAULT \'\',
                    last_error VARCHAR(191) NOT NULL DEFAULT \'\',
                    last_ms INT NOT NULL DEFAULT 0,
                    runs INT NOT NULL DEFAULT 0,
                    takeovers INT NOT NULL DEFAULT 0,
                    fails_in_row INT NOT NULL DEFAULT 0,
                    breaker_until BIGINT NOT NULL DEFAULT 0,
                    queue_len INT NOT NULL DEFAULT 0,
                    queue_oldest_at DATETIME NULL DEFAULT NULL,
                    PRIMARY KEY (tenant_id, job)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS job_state (
                tenant_id INTEGER NOT NULL,
                job TEXT NOT NULL,
                lease_until INTEGER NOT NULL DEFAULT 0,
                lease_token TEXT NOT NULL DEFAULT \'\',
                run_id TEXT NOT NULL DEFAULT \'\',
                next_due_at INTEGER NOT NULL DEFAULT 0,
                last_start_at TEXT NULL,
                last_end_at TEXT NULL,
                last_ok_at TEXT NULL,
                last_error_at TEXT NULL,
                last_outcome TEXT NOT NULL DEFAULT \'\',
                last_error TEXT NOT NULL DEFAULT \'\',
                last_ms INTEGER NOT NULL DEFAULT 0,
                runs INTEGER NOT NULL DEFAULT 0,
                takeovers INTEGER NOT NULL DEFAULT 0,
                fails_in_row INTEGER NOT NULL DEFAULT 0,
                breaker_until INTEGER NOT NULL DEFAULT 0,
                queue_len INTEGER NOT NULL DEFAULT 0,
                queue_oldest_at TEXT NULL,
                PRIMARY KEY (tenant_id, job)
            )'
        );
    }

    /**
     * Tar hyran om ingen giltig hyra finns. Atomiskt: en INSERT för en ny rad, annars en UPDATE som bara
     * träffar när den gamla hyran gått ut (lease_until < nu).
     *
     * @return string 'taken' (ny hyra), 'takeover' (en utgången hyra från en körning som aldrig slutade
     *                togs över) eller 'busy' (en annan körning har giltig hyra)
     */
    public function claim(int $tenant, string $job, string $token, string $runId, int $now, int $leaseUntil, string $startAt): string
    {
        $verb = $this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $ins = $this->pdo->prepare(
            // Fas 4: tenant_id som tal först (flow_tenant_sql_id-konventionen), så att fönstret före migreringen kan ta bort kolumnen.
            $verb . ' INTO job_state (tenant_id, job, lease_until, lease_token, run_id, last_start_at, last_outcome, runs)
             VALUES (' . (int) $tenant . ', ?, ?, ?, ?, ?, \'running\', 1)'
        );
        $ins->execute([$job, $leaseUntil, $token, $runId, $startAt]);
        if ($ins->rowCount() === 1) {
            return 'taken';
        }
        // Två villkorade UPDATE. Övertaget avgörs av vilken som träffar, inte av en läsning före (annars kan en
        // hyra som släpps mitt i anropet räknas som krasch).
        $set = 'UPDATE job_state SET lease_until = ?, lease_token = ?, run_id = ?, last_start_at = ?, last_outcome = \'running\', runs = runs + 1';
        $args = [$leaseUntil, $token, $runId, $startAt, $tenant, $job, $now];
        $free = $this->pdo->prepare($set . ' WHERE tenant_id = ? AND job = ? AND lease_until < ? AND lease_token = \'\'');
        $free->execute($args);
        if ($free->rowCount() === 1) {
            return 'taken';
        }
        $expired = $this->pdo->prepare($set . ', takeovers = takeovers + 1 WHERE tenant_id = ? AND job = ? AND lease_until < ? AND lease_token <> \'\'');
        $expired->execute($args);
        if ($expired->rowCount() === 1) {
            return 'takeover';
        }
        // Ingen träff: antingen har en annan körning giltig hyra, eller så finns ingen rad. FlowTracePdo sväljer «tabellen saknas»
        // när schema_ddl är av, så en saknad rad får inte tolkas som busy.
        $exists = $this->pdo->prepare('SELECT 1 FROM job_state WHERE tenant_id = ? AND job = ?');
        $exists->execute([$tenant, $job]);
        if ($exists->fetchColumn() === false) {
            throw new RuntimeException('job_state saknar raden (tabellen saknas eller INSERT misslyckades)');
        }

        return 'busy';
    }

    /**
     * Skriver resultatet och släpper hyran, men bara om hyran fortfarande är den egna (annars har den tagits över).
     *
     * @param string $outcome 'ok', 'error' eller 'krasch'
     * @return bool sant när den egna raden uppdaterades
     */
    public function finish(int $tenant, string $job, string $token, string $outcome, int $ms, string $error, string $endAt): bool
    {
        $ok = $outcome === 'ok';
        $sql = $ok
            ? 'UPDATE job_state SET lease_until = 0, lease_token = \'\', last_end_at = ?, last_outcome = ?, last_ms = ?, last_ok_at = ?, fails_in_row = 0
               WHERE tenant_id = ? AND job = ? AND lease_token = ?'
            : 'UPDATE job_state SET lease_until = 0, lease_token = \'\', last_end_at = ?, last_outcome = ?, last_ms = ?, last_error_at = ?, last_error = ?, fails_in_row = fails_in_row + 1
               WHERE tenant_id = ? AND job = ? AND lease_token = ?';
        $args = $ok
            ? [$endAt, $outcome, $ms, $endAt, $tenant, $job, $token]
            : [$endAt, $outcome, $ms, $endAt, $error, $tenant, $job, $token];
        $st = $this->pdo->prepare($sql);
        $st->execute($args);

        return $st->rowCount() === 1;
    }

    /**
     * Stämplar last_ok_at för ett tungt tickjobb som körts klart, utan hyra. Skapar raden om den saknas.
     * Används av tick.php (rundgången räknar svält från tidsstämpeln).
     */
    public function stampOk(int $tenant, string $job, string $at): void
    {
        $up = $this->pdo->prepare('UPDATE job_state SET last_ok_at = ? WHERE tenant_id = ? AND job = ?');
        $up->execute([$at, $tenant, $job]);
        if ($up->rowCount() === 1) {
            return;
        }
        $verb = $this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $ins = $this->pdo->prepare($verb . ' INTO job_state (tenant_id, job, last_ok_at) VALUES (?, ?, ?)');
        $ins->execute([$tenant, $job, $at]);
    }

    /** @return array<string, mixed>|null */
    /** Finns det någon rad för kunden? Används av skapa kund för att stoppa rester. */
    public function hasTenantRows(int $tenant): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM job_state WHERE tenant_id = ? LIMIT 1');
        $st->execute([$tenant]);
        $found = $st->fetchColumn() !== false;
        $st->closeCursor();

        return $found;
    }

    public function find(int $tenant, string $job): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT tenant_id, job, lease_until, lease_token, run_id, next_due_at, last_start_at, last_end_at, last_ok_at, last_error_at,
                    last_outcome, last_error, last_ms, runs, takeovers, fails_in_row, breaker_until, queue_len, queue_oldest_at
             FROM job_state WHERE tenant_id = ? AND job = ?'
        );
        $st->execute([$tenant, $job]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
