<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Räknare per kund och timme (Mejlkonton PR7): hastighetsgräns för domänbeviset och «högst en gång per timme»-loggar.
 * En rad per (tenant_id, nyckel, timme); raden skrivs över aldrig, bara n räknas upp (atomärt i UPDATE ... WHERE n < gräns).
 * Fast timfönster (gmdate('YmdH')), inte rullande. Tenanten skickas in av anroparen. SQLite (test) och MySQL (live).
 */
final class FlowMailRate
{
    public function __construct(private PDO $pdo)
    {
    }

    public function ensure(): void
    {
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $this->pdo->exec($mysql
            ? 'CREATE TABLE IF NOT EXISTS mail_rate (
                tenant_id INT NOT NULL,
                rkey VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                bucket VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                n INT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, rkey, bucket)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            : 'CREATE TABLE IF NOT EXISTS mail_rate (
                tenant_id INTEGER NOT NULL,
                rkey TEXT NOT NULL,
                bucket TEXT NOT NULL,
                n INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, rkey, bucket)
            )');
    }

    /** Räknar upp och ger true om anropet ryms under $limit denna timme, annars false (räknas inte upp). Kastar PDOException om tabellen saknas. */
    public function hit(int $tenant, string $key, int $limit): bool
    {
        if ($limit < 1) {
            return false;
        }
        $b = gmdate('YmdH');
        try {
            $this->pdo->prepare('INSERT INTO mail_rate (tenant_id, rkey, bucket, n) VALUES (?, ?, ?, 1)')->execute([$tenant, $key, $b]);

            return true;
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
        }
        $st = $this->pdo->prepare('UPDATE mail_rate SET n = n + 1 WHERE tenant_id = ? AND rkey = ? AND bucket = ? AND n < ?');
        $st->execute([$tenant, $key, $b, $limit]);

        return $st->rowCount() === 1;
    }
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar mail_rate. */
function flow_ensure_mail_rate(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowMailRate($pdo))->ensure();
}
