<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som läser och skriver tabellen tenant_secrets (krypterade hemligheter).
 * Repositoryt ser bara nonce och chiffertext (base64), aldrig klartext eller nyckel.
 * SQLite och MySQL. Varje rad bär tenant_id (flow är 1).
 */
final class FlowTenantSecretsRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Idempotent. Anropas av flow_ensure_tenant_secrets() i src/db.php. */
    public function ensure(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS tenant_secrets (
                    tenant_id INT NOT NULL,
                    name VARCHAR(64) NOT NULL,
                    nonce VARCHAR(64) NOT NULL,
                    ciphertext MEDIUMTEXT NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, name)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS tenant_secrets (
                tenant_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                nonce TEXT NOT NULL,
                ciphertext TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, name)
            )'
        );
    }

    /**
     * @return array{nonce: string, ciphertext: string, updated_at: string}|null null när raden saknas. Kastar om tabellen saknas.
     */
    public function find(int $tenant, string $name): ?array
    {
        $st = $this->pdo->prepare('SELECT nonce, ciphertext, updated_at FROM tenant_secrets WHERE tenant_id = ? AND name = ?');
        $st->execute([$tenant, $name]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['nonce' => (string) $row['nonce'], 'ciphertext' => (string) $row['ciphertext'], 'updated_at' => (string) $row['updated_at']] : null;
    }

    /** Finns det någon rad för kunden? Används av skapa kund för att stoppa rester. */
    public function hasTenantRows(int $tenant): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM tenant_secrets WHERE tenant_id = ? LIMIT 1');
        $st->execute([$tenant]);
        $found = $st->fetchColumn() !== false;
        $st->closeCursor();

        return $found;
    }

    /** Sant när det finns någon rad alls (någon tenant). Kastar om tabellen saknas. */
    public function hasRows(): bool
    {
        return $this->pdo->query('SELECT 1 FROM tenant_secrets LIMIT 1')->fetchColumn() !== false;
    }

    /** Sant när tabellen finns. Läser katalogen, så schema_ddl av (som sväljer «no such table») inte ger fel svar. */
    public function tableExists(): bool
    {
        $sql = $this->isMysql()
            ? 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            : "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?";
        $st = $this->pdo->prepare($sql);
        $st->execute(['tenant_secrets']);

        return (int) $st->fetchColumn() > 0;
    }

    public function delete(int $tenant, string $name): void
    {
        $this->pdo->prepare('DELETE FROM tenant_secrets WHERE tenant_id = ? AND name = ?')->execute([$tenant, $name]);
    }

    public function upsert(int $tenant, string $name, string $nonce, string $ciphertext, string $updatedAt): void
    {
        if ($this->isMysql()) {
            $sql = 'INSERT INTO tenant_secrets (tenant_id, name, nonce, ciphertext, updated_at) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE nonce = VALUES(nonce), ciphertext = VALUES(ciphertext), updated_at = VALUES(updated_at)';
        } else {
            $sql = 'INSERT INTO tenant_secrets (tenant_id, name, nonce, ciphertext, updated_at) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT (tenant_id, name) DO UPDATE SET nonce = excluded.nonce, ciphertext = excluded.ciphertext, updated_at = excluded.updated_at';
        }
        $this->pdo->prepare($sql)->execute([$tenant, $name, $nonce, $ciphertext, $updatedAt]);
    }
}
