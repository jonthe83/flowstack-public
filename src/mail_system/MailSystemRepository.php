<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot mail_system_sends (hook mail.send_system).
 * SQLite och MySQL. Tabellen har varken ämne, brödtext eller token: bara
 * nyckel, innehållshash, mottagarhash och utfall. Tid skickas in som
 * Y-m-d H:i:s (Europe/Stockholm) av anroparen.
 */
final class MailSystemRepository
{
    private const COLUMNS = 'idem_key, request_hash, status, from_addr, to_hash, contact_id, fullmakt_token, path, graph_id, thread_id, message_id, error_code, created_at, updated_at';

    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    /** mail_system_sends_t (nyckel (tenant_id, idem_key)) när migreringen skapat den, annars gamla tabellen. */
    private function t(): string
    {
        return flow_kt_name('mail_system_sends', $this->pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Idempotent. Kör aldrig CREATE när tabellen redan finns. */
    public function ensure(): void
    {
        $done = flow_pdo_cache('mail_system_sends');
        if (isset($done[$this->pdo]) || $this->tableExists()) { // tableExists följer _t: finns den skapas inte gamla tabellen på nytt
            $done[$this->pdo] = true;

            return;
        }
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS mail_system_sends (
                    idem_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    tenant_id INT NOT NULL,
                    request_hash CHAR(64) NOT NULL,
                    status VARCHAR(16) NOT NULL,
                    from_addr VARCHAR(190) NOT NULL DEFAULT \'\',
                    to_hash CHAR(64) NOT NULL,
                    contact_id VARCHAR(64) NOT NULL DEFAULT \'\',
                    fullmakt_token VARCHAR(128) NOT NULL DEFAULT \'\',
                    path VARCHAR(32) NOT NULL DEFAULT \'\',
                    graph_id VARCHAR(255) NOT NULL DEFAULT \'\',
                    thread_id VARCHAR(64) NOT NULL DEFAULT \'\',
                    message_id VARCHAR(255) NOT NULL DEFAULT \'\',
                    error_code VARCHAR(64) NOT NULL DEFAULT \'\',
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (idem_key),
                    KEY mail_system_sends_created_status (created_at, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );
        } else {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS mail_system_sends (
                    idem_key TEXT PRIMARY KEY,
                    tenant_id INTEGER NOT NULL,
                    request_hash TEXT NOT NULL,
                    status TEXT NOT NULL,
                    from_addr TEXT NOT NULL DEFAULT \'\',
                    to_hash TEXT NOT NULL,
                    contact_id TEXT NOT NULL DEFAULT \'\',
                    fullmakt_token TEXT NOT NULL DEFAULT \'\',
                    path TEXT NOT NULL DEFAULT \'\',
                    graph_id TEXT NOT NULL DEFAULT \'\',
                    thread_id TEXT NOT NULL DEFAULT \'\',
                    message_id TEXT NOT NULL DEFAULT \'\',
                    error_code TEXT NOT NULL DEFAULT \'\',
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )'
            );
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS mail_system_sends_created_status ON mail_system_sends (created_at, status)');
        }
        if (function_exists('flow_ensure_tenant_indexes')) {
            flow_ensure_tenant_indexes($this->pdo, $this->isMysql() ? 'mysql' : 'sqlite', ['mail_system_sends']); // fas 4: index efter lat CREATE
        }
        $done[$this->pdo] = true;
    }

    /** Läsvägen (dry=1) skapar ingenting: saknas tabellen finns inga rader. */
    public function tableExists(): bool
    {
        if ($this->isMysql()) {
            $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            $stmt->execute([$this->t()]);
        } else {
            $stmt = $this->pdo->prepare('SELECT 1 FROM sqlite_master WHERE type = ? AND name = ?');
            $stmt->execute(['table', $this->t()]);
        }

        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string, string>|null */
    public function find(string $key): ?array
    {
        if (!$this->tableExists()) {
            return null;
        }
        $sql = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->t() . ' WHERE tenant_id = ? AND idem_key = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? array_map('strval', $row) : null;
    }

    /** Antal rader sedan gränsen. Läser bara, skapar ingen tabell. */
    public function countSince(string $sinceSql): int
    {
        if (!$this->tableExists()) {
            return 0;
        }
        $sql = 'SELECT COUNT(*) FROM ' . $this->t() . ' WHERE tenant_id = ? AND created_at >= ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $sinceSql]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Atomisk reservation. 'go' = raden är din (pending). Annars den befintliga raden.
     * En gammal pending (äldre än $staleSql) kan ha skickat före kraschen och blir uncertain.
     *
     * @param array<string, string> $row nycklar: idem_key, request_hash, from_addr, to_hash, contact_id, fullmakt_token
     * @return array{state: string, row: array<string, string>|null}
     */
    public function reserve(array $row, string $nowSql, string $staleSql): array
    {
        $this->ensure();
        $key = (string) $row['idem_key'];
        $run = function (PDO $pdo) use ($row, $key, $nowSql, $staleSql): array {
            $verb = $this->isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
            $insert = $verb . ' INTO ' . $this->t() . ' (tenant_id, idem_key, request_hash, status, from_addr, to_hash, contact_id, fullmakt_token, created_at, updated_at)
                 VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $stmt = $pdo->prepare($insert);
            $stmt->execute([
                $key,
                (string) $row['request_hash'],
                'pending',
                (string) $row['from_addr'],
                (string) $row['to_hash'],
                (string) $row['contact_id'],
                (string) $row['fullmakt_token'],
                $nowSql,
                $nowSql,
            ]);
            if ($stmt->rowCount() === 1) {
                return ['state' => 'go', 'row' => null];
            }
            // I gamla tabellen är idem_key global: en annan kunds rad ger 'busy' (fail-closed, aldrig 'exists'/'go'). I _t är nyckeln per kund.
            $sel = 'SELECT ' . self::COLUMNS . ' FROM ' . $this->t() . ' WHERE tenant_id = ? AND idem_key = ?';
            $existing = $pdo->prepare($sel);
            $existing->execute([flow_tenant_param(), $key]);
            $found = $existing->fetch(PDO::FETCH_ASSOC);
            if (!is_array($found)) {
                return ['state' => 'busy', 'row' => null];
            }
            $found = array_map('strval', $found);
            if ($found['status'] === 'pending' && strcmp($found['created_at'], $staleSql) < 0) {
                $updSql = 'UPDATE ' . $this->t() . ' SET status = ?, error_code = ?, updated_at = ? WHERE tenant_id = ? AND idem_key = ? AND status = ? AND created_at = ?';
                $upd = $pdo->prepare($updSql);
                $upd->execute(['uncertain', 'stale_pending', $nowSql, flow_tenant_param(), $key, 'pending', $found['created_at']]);
                $found['status'] = 'uncertain';
                $found['error_code'] = 'stale_pending';
            }

            return ['state' => 'exists', 'row' => $found];
        };
        $out = flow_pdo_transaction($this->pdo, $run);

        return is_array($out) ? $out : ['state' => 'busy', 'row' => null];
    }

    /** @param array<string, string> $fields path, graph_id, thread_id, message_id */
    public function markDone(string $key, string $status, array $fields, string $nowSql): void
    {
        $sql = 'UPDATE ' . $this->t() . ' SET status = ?, path = ?, graph_id = ?, thread_id = ?, message_id = ?, error_code = ?, updated_at = ? WHERE tenant_id = ? AND idem_key = ? AND status = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            $status === 'queued' ? 'queued' : 'sent',
            mb_substr((string) ($fields['path'] ?? ''), 0, 32),
            mb_substr((string) ($fields['graph_id'] ?? ''), 0, 255),
            mb_substr((string) ($fields['thread_id'] ?? ''), 0, 64),
            mb_substr((string) ($fields['message_id'] ?? ''), 0, 255),
            '',
            $nowSql,
            flow_tenant_param(),
            $key,
            'pending',
        ]);
    }

    public function markUncertain(string $key, string $errorCode, string $nowSql): void
    {
        $sql = 'UPDATE ' . $this->t() . ' SET status = ?, error_code = ?, updated_at = ? WHERE tenant_id = ? AND idem_key = ? AND status = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['uncertain', mb_substr($errorCode, 0, 64), $nowSql, flow_tenant_param(), $key, 'pending']);
    }

    /** Släpper bara den egna pending-reservationen så anroparen kan försöka igen. */
    public function release(string $key): void
    {
        $sql = 'DELETE FROM ' . $this->t() . ' WHERE tenant_id = ? AND idem_key = ? AND status = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), $key, 'pending']);
    }
}
