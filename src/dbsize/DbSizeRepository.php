<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Läs-diagnos: tabellstorlekar. Bara tabellnamn och siffror, aldrig radvärden.
 * MySQL läser information_schema. SQLite läser dbstat om den finns, annars bara sidantal × sidstorlek.
 */
final class DbSizeRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    /**
     * @return array{tables:list<array{name:string,rows:int,data_bytes:?int,index_bytes:?int}>,total_bytes:?int,detail:bool}
     */
    public function tableSizes(): array
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? $this->mysql() : $this->sqlite();
    }

    /** `_` och `%` i ett LIKE-mönster gör vanliga tecken (escape-tecknet är !). */
    public static function likeEscape(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    /** Anslutningen lever och hur lång `SELECT 1` tar (ms). Kastar aldrig. @return array{ok:bool,ms:float} */
    public function ping(): array
    {
        $t = microtime(true);
        try {
            $ok = (int) $this->pdo->query('SELECT 1')->fetchColumn() === 1;
        } catch (Throwable) {
            $ok = false;
        }

        return ['ok' => $ok, 'ms' => round((microtime(true) - $t) * 1000, 2)];
    }

    /**
     * BARA tabeller vars namn börjar med $prefix (information_schema med TABLE_SCHEMA = DATABASE() och LIKE ... ESCAPE).
     * Kundens delade tenant-tabeller (FLOW_TENANT_TABLES) tas aldrig med här, och ett tomt prefix ger ingenting.
     *
     * @return array{tables:list<array{name:string,rows:int,data_bytes:?int,index_bytes:?int}>,total_bytes:?int,detail:bool}
     */
    public function prefixedTableSizes(string $prefix): array
    {
        $empty = ['tables' => [], 'total_bytes' => 0, 'detail' => true];
        if ($prefix === '' || preg_match('/\A[a-z0-9_]{2,60}\z/', $prefix) !== 1) {
            return $empty;
        }
        $r = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? $this->mysql($prefix) : $this->sqlite($prefix);
        $tables = array_values(array_filter(
            $r['tables'],
            static fn (array $t): bool => str_starts_with(strtolower($t['name']), $prefix) && !in_array($t['name'], FLOW_TENANT_TABLES, true)
        ));
        $total = 0;
        foreach ($tables as $t) {
            $total += (int) $t['data_bytes'] + (int) $t['index_bytes'];
        }

        return ['tables' => $tables, 'total_bytes' => $r['detail'] ? $total : null, 'detail' => $r['detail']];
    }

    /**
     * En angiven kunds egna rader i delade tenant-tabeller: räkning via flow_table_count_for_tenant (COUNT med tenant_id = just det id:t, inte sessionens),
     * bytes UPPSKATTAT som rader × medelradlängd. Id under 1 ger tomt. Aldrig globala totaler eller andra kunders rader. shortcut: en COUNT per tabell (index på tenant_id), uppgradera om sidan blir långsam.
     *
     * @return list<array{name:string,rows:int,est_bytes:?int}>
     */
    public function ownSharedRowsForTenant(int $tenantId): array
    {
        if ($tenantId < 1) {
            return [];
        }
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $avg = [];
        if ($mysql) {
            $q = $this->pdo->prepare('SELECT TABLE_NAME AS name, AVG_ROW_LENGTH AS a FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ?');
            $q->execute(['BASE TABLE']);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $avg[strtolower((string) $r['name'])] = (int) $r['a'];
            }
        } else {
            foreach ($this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $n) {
                $avg[strtolower((string) $n)] = null;
            }
        }
        $out = [];
        foreach (FLOW_TENANT_TABLES as $table) {
            if (!array_key_exists($table, $avg)) {
                continue;
            }
            try {
                $rows = flow_table_count_for_tenant($this->pdo, $table, $tenantId); // $table ur FLOW_TENANT_TABLES; räknar bara $tenantId
            } catch (Throwable) {
                continue;
            }
            if ($rows < 1) {
                continue;
            }
            $a = $mysql ? $avg[$table] : $this->sqliteAvgRow($table);
            $out[] = ['name' => $table, 'rows' => $rows, 'est_bytes' => $a === null ? null : $rows * $a];
        }
        usort($out, static fn (array $x, array $y): int => ((int) $y['est_bytes'] <=> (int) $x['est_bytes']) ?: $y['rows'] <=> $x['rows']);

        return array_slice($out, 0, 150);
    }

    private function sqliteAvgRow(string $table): ?int
    {
        try {
            $q = $this->pdo->prepare("SELECT SUM(payload) AS p, SUM(ncell) AS c FROM dbstat WHERE name = ? AND pagetype = 'leaf'");
            $q->execute([$table]);
            $r = $q->fetch(PDO::FETCH_ASSOC);

            return is_array($r) && (int) $r['c'] > 0 ? (int) round((int) $r['p'] / (int) $r['c']) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function mysql(?string $prefix = null): array
    {
        $sql = 'SELECT TABLE_NAME AS name, TABLE_ROWS AS n, DATA_LENGTH AS d, INDEX_LENGTH AS i '
            . 'FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ? ';
        $params = ['BASE TABLE'];
        if ($prefix !== null) {
            $sql .= "AND TABLE_NAME LIKE ? ESCAPE '!' ";
            $params[] = self::likeEscape($prefix) . '%';
        }
        $stmt = $this->pdo->prepare($sql . 'ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC LIMIT 500');
        $stmt->execute($params);
        $tables = [];
        $total = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (int) ($row['d'] ?? 0);
            $i = (int) ($row['i'] ?? 0);
            $total += $d + $i;
            $tables[] = ['name' => (string) $row['name'], 'rows' => (int) ($row['n'] ?? 0), 'data_bytes' => $d, 'index_bytes' => $i];
        }

        return ['tables' => $tables, 'total_bytes' => $total, 'detail' => true];
    }

    private function sqlite(?string $prefix = null): array
    {
        $q = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite!_%' ESCAPE '!' AND name LIKE ? ESCAPE '!' ORDER BY name LIMIT 500");
        $q->execute([$prefix === null ? '%' : self::likeEscape($prefix) . '%']);
        $names = $q->fetchAll(PDO::FETCH_COLUMN);
        $bytes = null;
        try {
            // Index har eget namn i dbstat. Räkna dem till sin tabell.
            $owner = [];
            foreach ($this->pdo->query("SELECT name, tbl_name FROM sqlite_master WHERE type IN ('table','index')")->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $owner[(string) $m['name']] = [(string) $m['tbl_name'], $m['name'] === $m['tbl_name']];
            }
            $bytes = [];
            foreach ($this->pdo->query('SELECT name, SUM(pgsize) AS s FROM dbstat GROUP BY name')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $o = $owner[(string) $r['name']] ?? null;
                if ($o === null) {
                    continue;
                }
                $k = $o[1] ? 'd' : 'i';
                $bytes[$o[0]][$k] = ($bytes[$o[0]][$k] ?? 0) + (int) $r['s'];
            }
        } catch (Throwable) {
            $bytes = null;
        }
        $tables = [];
        foreach ($names as $name) {
            $name = (string) $name;
            if (!flow_sql_ident_ok($name)) {
                continue;
            }
            $sql = 'SELECT COUNT(*) FROM "' . $name . '"'; // namnet kommer från sqlite_master och är kontrollerat med flow_sql_ident_ok
            $n = in_array($name, FLOW_TENANT_TABLES, true) ? flow_table_count($this->pdo, $name) : $this->pdo->query($sql)->fetchColumn(); // fas 4: bara den aktuella kundens rader
            $tables[] = [
                'name' => $name,
                'rows' => (int) $n,
                'data_bytes' => $bytes === null ? null : (int) ($bytes[$name]['d'] ?? 0),
                'index_bytes' => $bytes === null ? null : (int) ($bytes[$name]['i'] ?? 0),
            ];
        }
        usort($tables, static function (array $a, array $b): int {
            $sa = (int) $a['data_bytes'] + (int) $a['index_bytes'];
            $sb = (int) $b['data_bytes'] + (int) $b['index_bytes'];

            return $sb <=> $sa ?: $b['rows'] <=> $a['rows'];
        });
        $pages = (int) $this->pdo->query('PRAGMA page_count')->fetchColumn();
        $size = (int) $this->pdo->query('PRAGMA page_size')->fetchColumn();

        return ['tables' => $tables, 'total_bytes' => $pages * $size, 'detail' => $bytes !== null];
    }
}
