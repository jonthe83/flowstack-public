<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som läser och skriver tabellen spiris_links: kopplingen mellan en lokal post (kontakt) och kundens
 * Spiris-nummer (kind 'customer'; PR 4b lägger 'invoice'). Tenanten skickas alltid in av anroparen (flow_tenant_id()) och
 * ingår i varje fråga, liksom anslutnings-id (connection_id: slumpat vid varje lyckad anslutning, sparat i tenantens tokenrad).
 * Efter Ta bort och en ny anslutning (kanske ett annat Spiris-bolag) syns därför inga gamla kopplingar; de ligger kvar dolda.
 * Bara nummer och tid, aldrig personuppgifter. SQLite (test) och MySQL (live).
 */
final class FlowSpirisLinkRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Idempotent, bara CREATE TABLE IF NOT EXISTS (docs/sql-regler.md 5b). */
    public function ensure(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS spiris_links (
                    tenant_id INT NOT NULL,
                    kind VARCHAR(16) NOT NULL,
                    local_id VARCHAR(64) NOT NULL,
                    connection_id VARCHAR(32) NOT NULL,
                    spiris_id VARCHAR(40) NOT NULL,
                    spiris_no VARCHAR(32) NOT NULL,
                    synced_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, kind, local_id, connection_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS spiris_links (
                tenant_id INTEGER NOT NULL,
                kind TEXT NOT NULL,
                local_id TEXT NOT NULL,
                connection_id TEXT NOT NULL,
                spiris_id TEXT NOT NULL,
                spiris_no TEXT NOT NULL,
                synced_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, kind, local_id, connection_id)
            )'
        );
    }

    /** Bara färdiga kopplingar; en pågående (pending) rad, spiris_id tomt, är ett lås och räknas inte. @return array{spiris_id: string, spiris_no: string, synced_at: string}|null */
    public function find(int $tenant, string $kind, string $localId, string $connection): ?array
    {
        $st = $this->pdo->prepare("SELECT spiris_id, spiris_no, synced_at FROM spiris_links WHERE tenant_id = ? AND kind = ? AND local_id = ? AND connection_id = ? AND spiris_id <> ''");
        $st->execute([$tenant, $kind, $localId, $connection]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? ['spiris_id' => (string) $row['spiris_id'], 'spiris_no' => (string) $row['spiris_no'], 'synced_at' => (string) $row['synced_at']] : null;
    }

    /**
     * Ett klick åt gången per kontakt, utan anslutningsbundet lås: en pending-rad (spiris_id tomt) satt före Spiris-anropet.
     * 'claimed' = du äger raden, 'linked' = färdig koppling finns, 'busy' = någon annan har en färsk pending-rad.
     * En pending-rad äldre än $staleBefore (kraschat anrop) tas över. Kastar vid databasfel.
     */
    public function claim(int $tenant, string $kind, string $localId, string $connection, string $now, string $staleBefore): string
    {
        try {
            $this->pdo->prepare("INSERT INTO spiris_links (tenant_id, kind, local_id, connection_id, spiris_id, spiris_no, synced_at) VALUES (?, ?, ?, ?, '', '', ?)")
                ->execute([$tenant, $kind, $localId, $connection, $now]);

            return 'claimed';
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
        }
        $st = $this->pdo->prepare("UPDATE spiris_links SET synced_at = ? WHERE tenant_id = ? AND kind = ? AND local_id = ? AND connection_id = ? AND spiris_id = '' AND synced_at < ?");
        $st->execute([$now, $tenant, $kind, $localId, $connection, $staleBefore]);
        if ($st->rowCount() === 1) {
            return 'claimed';
        }

        return $this->find($tenant, $kind, $localId, $connection) !== null ? 'linked' : 'busy';
    }

    /**
     * Släpper bara det egna låset utan att radera: $claimedAt är tiden claim() satte, så ett gammalt anrops finally nollar aldrig
     * en senare ägares lås. Tiden sätts långt bak, så nästa klick tar över. Rör aldrig en färdig koppling.
     */
    public function release(int $tenant, string $kind, string $localId, string $connection, string $claimedAt): void
    {
        $this->pdo->prepare("UPDATE spiris_links SET synced_at = '1970-01-01 00:00:00' WHERE tenant_id = ? AND kind = ? AND local_id = ? AND connection_id = ? AND spiris_id = '' AND synced_at = ?")
            ->execute([$tenant, $kind, $localId, $connection, $claimedAt]);
    }

    public function put(int $tenant, string $kind, string $localId, string $connection, string $spirisId, string $spirisNo, string $syncedAt): void
    {
        $sql = $this->isMysql()
            ? 'INSERT INTO spiris_links (tenant_id, kind, local_id, connection_id, spiris_id, spiris_no, synced_at) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE spiris_id = VALUES(spiris_id), spiris_no = VALUES(spiris_no), synced_at = VALUES(synced_at)'
            : 'INSERT INTO spiris_links (tenant_id, kind, local_id, connection_id, spiris_id, spiris_no, synced_at) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (tenant_id, kind, local_id, connection_id) DO UPDATE SET spiris_id = excluded.spiris_id, spiris_no = excluded.spiris_no, synced_at = excluded.synced_at';
        $st = $this->pdo->prepare($sql);
        $st->execute([$tenant, $kind, $localId, $connection, $spirisId, $spirisNo, $syncedAt]);
    }
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar tabellen spiris_links. */
function flow_ensure_spiris_links(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowSpirisLinkRepository($pdo))->ensure();
}
