<?php

declare(strict_types=1);

/**
 * Räknare för SQL-frågor och spårande PDOStatement (FlowTraceStatement).
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_sql_hit(float $seconds, string $sql = ''): void
{
    $GLOBALS['_FLOW_SQL_N'] = (int) ($GLOBALS['_FLOW_SQL_N'] ?? 0) + 1;
    $GLOBALS['_FLOW_SQL_S'] = (float) ($GLOBALS['_FLOW_SQL_S'] ?? 0) + max(0, $seconds);
    if ($sql !== '') {
        $log = $GLOBALS['_FLOW_SQL_LOG'] ?? [];
        if (!is_array($log)) {
            $log = [];
        }
        if (count($log) < 80) {
            $log[] = $sql;
        }
        $GLOBALS['_FLOW_SQL_LOG'] = $log;
    }
    if ($sql !== '' && function_exists('flow_inkorg_rev_note_sql')) {
        $head = strtoupper(ltrim(substr($sql, 0, 16)));
        if (str_starts_with($head, 'INSERT') || str_starts_with($head, 'UPDATE') || str_starts_with($head, 'DELETE') || str_starts_with($head, 'REPLACE')) {
            flow_inkorg_rev_note_sql($sql);
        }
    }
    if (function_exists('flow_timing_query')) {
        flow_timing_query($sql, $seconds);
    }
    $GLOBALS['_FLOW_PDO_LAST_USED'] = microtime(true);
}

function flow_sql_stats_reset(): void
{
    $GLOBALS['_FLOW_SQL_N'] = 0;
    $GLOBALS['_FLOW_SQL_S'] = 0.0;
    $GLOBALS['_FLOW_SQL_LOG'] = [];
}

/** @return array{n:int,seconds:float,log:list<string>} */
function flow_sql_stats(): array
{
    $log = $GLOBALS['_FLOW_SQL_LOG'] ?? [];

    return [
        'n' => (int) ($GLOBALS['_FLOW_SQL_N'] ?? 0),
        'seconds' => (float) ($GLOBALS['_FLOW_SQL_S'] ?? 0),
        'log' => is_array($log) ? array_values(array_map('strval', $log)) : [],
    ];
}

class FlowTraceStatement extends PDOStatement
{
    private ?PDOStatement $retryStmt = null;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        // Ersättningssatsen från spärren har inga platshållare. Parametrarna ignoreras.
        if ((string) $this->queryString === 'SELECT 0 WHERE 0') {
            try {
                return parent::execute(null);
            } catch (PDOException) {
                return true;
            }
        }
        if (flow_schema_ddl_hold((string) $this->queryString, flow_pdo_stmt_owner($this))) {
            return true;
        }
        try {
            return $this->executeTraced($params);
        } catch (PDOException $e) {
            if (!flow_schema_ddl_missing($e, (string) $this->queryString)) {
                flow_tenant_missing_db_error($e, (string) $this->queryString);
                flow_collation_note($e, (string) $this->queryString);
                throw $e;
            }
            $empty = flow_schema_ddl_empty_stmt(flow_pdo_stmt_owner($this));
            if ($empty instanceof PDOStatement) {
                $this->retryStmt = $empty;
            }

            return true;
        }
    }

    private function executeTraced(?array $params): bool
    {
        $owner = flow_pdo_stmt_owner($this);
        if (!$owner instanceof PDO) {
            return flow_pdo_call(function () use ($params): bool {
                $t = microtime(true);
                try {
                    return parent::execute($params);
                } finally {
                    if (!empty($GLOBALS['_FLOW_EXPLAIN_ARM'])) {
                        $GLOBALS['_FLOW_EXPLAIN_ARGS'] = is_array($params) ? array_values($params) : [];
                    }
                    flow_sql_hit(microtime(true) - $t, (string) $this->queryString);
                }
            });
        }

        return flow_pdo_gone_retry($owner, 'statement', function () use ($params): bool {
            flow_pdo_fail_once_throw();

            return flow_pdo_call(function () use ($params): bool {
                $t = microtime(true);
                try {
                    return parent::execute($params);
                } finally {
                    if (!empty($GLOBALS['_FLOW_EXPLAIN_ARM'])) {
                        $GLOBALS['_FLOW_EXPLAIN_ARGS'] = is_array($params) ? array_values($params) : [];
                    }
                    flow_sql_hit(microtime(true) - $t, (string) $this->queryString);
                }
            });
        }, function (PDO $fresh) use ($params): bool {
            $stmt = $fresh->prepare((string) $this->queryString);
            if (!$stmt instanceof PDOStatement) {
                $gone = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 2006);
                $gone->errorInfo = ['HY000', 2006, 'MySQL server has gone away'];
                throw $gone;
            }
            $ok = $stmt->execute($params);
            $this->retryStmt = $stmt;

            return $ok;
        }, (string) $this->queryString);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($this->retryStmt instanceof PDOStatement) {
            return $this->retryStmt->fetch($mode, $cursorOrientation, $cursorOffset);
        }

        return parent::fetch($mode, $cursorOrientation, $cursorOffset);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($this->retryStmt instanceof PDOStatement) {
            return $this->retryStmt->fetchAll($mode, ...$args);
        }

        return parent::fetchAll($mode, ...$args);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if ($this->retryStmt instanceof PDOStatement) {
            return $this->retryStmt->fetchColumn($column);
        }

        return parent::fetchColumn($column);
    }

    public function rowCount(): int
    {
        // Den tomma ersättningssatsen (schema_ddl av, tabell saknas) ändrar ingenting. SQLite ger annars antalet från förra satsen.
        if ((string) $this->queryString === 'SELECT 0 WHERE 0') {
            return 0;
        }
        if ($this->retryStmt instanceof PDOStatement) {
            return $this->retryStmt->rowCount();
        }

        return parent::rowCount();
    }
}
