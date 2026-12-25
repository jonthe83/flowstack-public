<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot json_docs för affärsdokumenten
 * code_people, reminder_ort_cache, reminders_prune och webshop_catchup.
 * Samma cache som flow_sql_doc_get / flow_sql_doc_put, så blandade anrop ser samma rad.
 * get() skapar inte tabellen. Inloggningens läsning utan DDL är beroende av det.
 */
final class BizDocRepository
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

    public static function ensureMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS json_docs (
                doc_key VARCHAR(64) NOT NULL,
                tenant_id INT NOT NULL,
                payload LONGTEXT NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (doc_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function ensureSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS json_docs (
            doc_key TEXT PRIMARY KEY,
            tenant_id INTEGER NOT NULL,
            payload TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )
SQL;
    }

    public static function migrateMysqlSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS json_docs (
    doc_key VARCHAR(64) NOT NULL,
    tenant_id INT NOT NULL,
    payload LONGTEXT NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (doc_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function migrateSqliteSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS json_docs (
    doc_key TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    payload TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL;
    }

    public function ensure(): void
    {
        $done = flow_pdo_cache('biz_doc_ensure');
        if (isset($done[$this->pdo])) {
            return;
        }
        $done[$this->pdo] = true;
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec(self::ensureMysqlSql());

            return;
        }
        $this->pdo->exec(self::ensureSqliteSql());
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        $docs = flow_pdo_cache('sql_doc');
        $mine = $docs[$this->pdo] ?? [];
        $ck = flow_tenant_param() . "\0" . $key; // fas 4: minnet per kund
        if (array_key_exists($ck, $mine)) {
            $hit = $mine[$ck];

            return is_array($hit) ? $hit : null;
        }
        $raw = flow_json_doc_raw($this->pdo, $key);
        $data = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $data = is_array($decoded) ? $decoded : null;
        }
        $mine[$ck] = $data;
        $docs[$this->pdo] = $mine;

        return $data;
    }

    /** @param array<string, mixed> $data */
    public function put(string $key, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }
        $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        flow_json_doc_write($this->pdo, $key, $json, $at);
        $docs = flow_pdo_cache('sql_doc');
        $mine = $docs[$this->pdo] ?? [];
        $mine[flow_tenant_param() . "\0" . $key] = $data;
        $docs[$this->pdo] = $mine;
    }
}

/**
 * Läsning utan CREATE TABLE. Samma retur som flow_sql_doc_get: null när raden saknas.
 *
 * @return array<string, mixed>|null
 */
function flow_biz_doc_repository_get(PDO $pdo, string $key): ?array
{
    return BizDocRepository::on($pdo)->get($key);
}
