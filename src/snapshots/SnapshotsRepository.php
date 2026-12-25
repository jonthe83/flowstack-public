<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället i snapshot-lagret som kör SQL.
 * Tabellerna är inbox_sent (kopian), inbox_lead_party och log_webshop_orders (bara antal).
 * CREATE för inbox_sent stannar i flow_ensure_inbox_sent. Den anropas härifrån.
 * SQLite och MySQL. Inget utskick.
 */
final class FlowSnapshotsRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function ensureInboxSent(): void
    {
        $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_inbox_sent($this->pdo, $driver);
    }

    /** @return list<array<string, mixed>> */
    public function inboxSentRows(): array
    {
        try {
            $stmt = flow_tenant_query($this->pdo, 'SELECT id, created_at, thread_id, kind, snapshot_json FROM inbox_sent WHERE tenant_id = ?');
        } catch (Throwable) {
            return [];
        }
        $rows = [];
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function updateInboxSentSnapshot(int $id, string $json): void
    {
        $stmt = $this->pdo->prepare('UPDATE inbox_sent SET snapshot_json = ? WHERE tenant_id = ? AND id = ?');
        $stmt->execute([$json, flow_tenant_param(), $id]);
    }

    public function inboxSentSnapshotJson(int $id): mixed
    {
        $stmt = $this->pdo->prepare('SELECT snapshot_json FROM inbox_sent WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $id]);

        return $stmt->fetchColumn();
    }

    /**
     * Samma svar som den gamla räkningen: ok utan count när frågan faller.
     *
     * @return array{ok:bool,count?:int,max?:string}
     */
    public function countPair(string $which): array
    {
        if ($which === 'lead_party') {
            $sql = 'SELECT COUNT(*), MAX(updated_at) FROM inbox_lead_party WHERE tenant_id = ?';
        } elseif ($which === 'webshop') {
            $sql = 'SELECT COUNT(*), NULL FROM log_webshop_orders WHERE tenant_id = ?';
        } else {
            return ['ok' => false];
        }
        try {
            $stmt = str_contains($sql, 'tenant_id = ?') ? flow_tenant_query($this->pdo, $sql) : $this->pdo->query($sql);
            $row = $stmt ? $stmt->fetch(PDO::FETCH_NUM) : false;

            return ['ok' => true, 'count' => (int) ($row[0] ?? 0), 'max' => (string) ($row[1] ?? '')];
        } catch (Throwable) {
            return ['ok' => false];
        }
    }

    /**
     * @return array{ok:bool,ids:array<string,true>}
     */
    public function leadPartyThreadIds(): array
    {
        try {
            $stmt = flow_tenant_query($this->pdo, "SELECT thread_id FROM inbox_lead_party WHERE tenant_id = ? AND email <> ''");
            $have = [];
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [] as $t) {
                $have[(string) $t] = true;
            }

            return ['ok' => true, 'ids' => $have];
        } catch (Throwable) {
            return ['ok' => false, 'ids' => []];
        }
    }

    /** @return array{0:int,1:string}|null */
    public function inkorgContactsStamp(): ?array
    {
        $stamp = flow_contacts_repo($this->pdo)->inboxStampRow();

        return is_array($stamp) ? $stamp : null;
    }
}

function flow_snapshots_repository_open(bool $ensure): ?FlowSnapshotsRepository
{
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable) {
        return null;
    }
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    $pdo = $store->pdo();
    $repo = FlowSnapshotsRepository::on($pdo);
    if (!$ensure) {
        return $repo;
    }
    if (!function_exists('flow_ensure_inbox_sent')) {
        return null;
    }
    $repo->ensureInboxSent();

    return $repo;
}

function flow_snapshots_log_repository(): ?FlowSnapshotsRepository
{
    try {
        $logPdo = function_exists('flow_log_pdo') ? flow_log_pdo() : null;
    } catch (Throwable) {
        return null;
    }
    if (!$logPdo instanceof PDO) {
        return null;
    }

    return FlowSnapshotsRepository::on($logPdo);
}
