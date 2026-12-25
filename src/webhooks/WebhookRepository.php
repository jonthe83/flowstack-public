<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Enda stället som kör SQL mot app_error_webhook.
 * Schemat är samma text som migrate hade. Inga villkor som kastar bort värden.
 * at och payload sparas som text. Negativa tal valideras inte bort.
 */
final class WebhookRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public static function mysqlSchemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS app_error_webhook (
    row_key VARCHAR(191) NOT NULL,
    tenant_id INT NOT NULL,
    slot VARCHAR(16) NOT NULL,
    fp VARCHAR(64) NOT NULL,
    at VARCHAR(40) NOT NULL,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (row_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function sqliteSchemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS app_error_webhook (
    row_key TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    slot TEXT NOT NULL,
    fp TEXT NOT NULL,
    at TEXT NOT NULL,
    payload TEXT NOT NULL
)
SQL;
    }

    public function ensureSchema(): void
    {
        $this->pdo->exec($this->isMysql() ? self::mysqlSchemaSql() : self::sqliteSchemaSql());
        flow_ensure_tenant_indexes($this->pdo, $this->isMysql() ? 'mysql' : 'sqlite', ['app_error_webhook']);
    }

    public function put(string $rowKey, string $slot, string $fp, string $at, string $payload): void
    {
        $table = flow_kt_name('app_error_webhook', $this->pdo); // _t: nyckel (tenant_id, row_key)
        $insert = 'INSERT INTO ' . $table . ' (tenant_id, row_key, slot, fp, at, payload) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
        if ($this->isMysql()) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE slot = VALUES(slot), fp = VALUES(fp), at = VALUES(at), payload = VALUES(payload)';
        } else {
            $sql = $insert . ' ON CONFLICT(' . ($table === 'app_error_webhook' ? '' : 'tenant_id, ') . 'row_key) DO UPDATE SET slot = excluded.slot, fp = excluded.fp, at = excluded.at, payload = excluded.payload';
        }
        flow_tenant_upsert($this->pdo, $table, ['row_key' => $rowKey], $insert, $sql, [$rowKey, $slot, $fp, $at, $payload]);
    }

    /** @return array{row_key:string,slot:string,fp:string,at:string,payload:string}|null */
    public function find(string $rowKey): ?array
    {
        $tbl = flow_kt_name('app_error_webhook', $this->pdo);
        $sql = 'SELECT row_key, slot, fp, at, payload FROM ' . $tbl . ' WHERE tenant_id = ? AND row_key = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $rowKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'row_key' => (string) ($row['row_key'] ?? ''),
            'slot' => (string) ($row['slot'] ?? ''),
            'fp' => (string) ($row['fp'] ?? ''),
            'at' => (string) ($row['at'] ?? ''),
            'payload' => (string) ($row['payload'] ?? ''),
        ];
    }
}
