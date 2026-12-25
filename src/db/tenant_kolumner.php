<?php

declare(strict_types=1);

/**
 * Tenant-kolumner, primärnycklar, e-postindex och kolumnprober.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Fas 4: `tenant_id NOT NULL` utan default och index med tenant_id först på varje tenant-tabell som finns. Saknas
 * kolumnen läggs den till med DEFAULT 1 (befintliga rader är kund 1) och defaulten tas bort direkt. Annars tas bara
 * defaulten bort (flow_tenant_drop_default). Inget annat ändras. Idempotent. Körs sist i migreringen, före
 * schemastämpeln. Saknas kolumnen efteråt kastas ett fel, så att stämpeln inte skrivs och koden stannar i fönsterläget
 * (flow_tenant_columns_ready). Tabeller som inte finns än skapas senare av sin CREATE, som redan har kolumnen.
 */
function flow_ensure_tenant_columns(PDO $pdo, string $driver): void
{
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_schema_ddl_allowed') && !flow_schema_ddl_allowed()) {
        return; // schema_ddl av: ALTER hålls ändå tillbaka och stämpeln skrivs inte; koden stannar i fönsterläget
    }
    $type = $driver === 'mysql' ? 'INT NOT NULL DEFAULT 1' : 'INTEGER NOT NULL DEFAULT 1';
    foreach (FLOW_TENANT_TABLES as $table) {
        if (!flow_tenant_table_exists($pdo, $driver, $table)) {
            continue;
        }
        if (!in_array('tenant_id', flow_tenant_table_column_names($pdo, $driver, $table), true)) {
            $tenantSql = 'ALTER TABLE ' . $table . ' ADD COLUMN tenant_id ' . $type;
            $pdo->exec($tenantSql);
        }
        if (!in_array('tenant_id', flow_tenant_table_column_names($pdo, $driver, $table), true)) {
            throw new RuntimeException('tenant_id kunde inte läggas på ' . $table . '.');
        }
        flow_tenant_drop_default($pdo, $driver, $table);
    }
    foreach (FLOW_TENANT_DEFAULT_EXTRA_TABLES as $table) {
        if (flow_tenant_table_exists($pdo, $driver, $table)) {
            flow_tenant_drop_default($pdo, $driver, $table);
        }
    }
    flow_ensure_tenant_indexes($pdo, $driver);
}

/**
 * KOM-34: tabeller vars primärnyckel var global och nu är (tenant_id, <kolumner här>). Samma kolumner som förut, tenant_id först.
 * Tabeller med AUTO_INCREMENT-id eller främmande nycklar som nyckel (customers, bookings m.fl.) står inte här.
 */
const FLOW_TENANT_PK_SPECS = [
    'mail_suppression' => ['email'],
    'mail_pref' => ['email'],
    'outlook_sync_state_t' => ['email'], // 12e: gamla outlook_sync_state byts aldrig på plats, ny tabell i stället
    'contact_emails' => ['email', 'contact_id'],
    'notiser_items' => ['item_key'],
    'notis_switches' => ['notis_id'],
    'inkop_mallar' => ['mall_id'],
    'address_extract_quota' => ['day'],
    'user_responsibility_t' => ['person_id'], // 12f: gamla user_responsibility byts aldrig på plats, ny tabell i stället
];

/** @return list<string> primärnyckelns kolumner i ordning ([] när tabellen saknar nyckel) */
function flow_tenant_pk_columns(PDO $pdo, string $driver, string $table): array
{
    $cols = [];
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            . ' AND INDEX_NAME = \'PRIMARY\' ORDER BY SEQ_IN_INDEX');
        $stmt->execute([$table]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $cols[] = strtolower((string) $name);
        }

        return $cols;
    }
    $pk = [];
    $tenantSql = 'PRAGMA table_info(' . $table . ')';
    $stmt = $pdo->query($tenantSql);
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
        if ((int) ($col['pk'] ?? 0) > 0) {
            $pk[(int) $col['pk']] = strtolower((string) ($col['name'] ?? ''));
        }
    }
    ksort($pk);

    return array_values($pk);
}

/** Unikt index på contact_emails(email) som kroken kontakter.email_unique_index skapade förr: globalt, alltså fel för kund 2. */
const FLOW_EMAIL_KEY_INDEX_OLD = 'contact_emails_email_unique';
/** Samma sak per kund: UNIQUE (tenant_id, email). */
const FLOW_EMAIL_KEY_INDEX_NEW = 'contact_emails_tenant_email_unique';

/**
 * Ren plan för indexbytet på contact_emails. `$oldCols` är kolumnerna i det gamla globala indexet (null när det saknas),
 * `$newExists` om det nya finns. Svar: ALTER-satsen, eller null när inget ska göras. Det gamla rörs bara när det är exakt UNIQUE (email),
 * vilket `$oldCols === ['email']` betyder (anroparen skickar null för ett index som inte är unikt).
 *
 * @param list<string>|null $oldCols
 */
function flow_tenant_email_index_plan(?array $oldCols, bool $newExists): ?string
{
    if ($oldCols !== ['email']) {
        return null;
    }
    return ContactRepository::emailKeyIndexSwapSql(FLOW_EMAIL_KEY_INDEX_OLD, FLOW_EMAIL_KEY_INDEX_NEW, $newExists);
}

/** @return list<string>|null kolumnerna i ett UNIQUE-index på contact_emails (null: indexet saknas eller är inte unikt) */
function flow_tenant_unique_index_columns(PDO $pdo, string $table, string $index): ?array
{
    $stmt = $pdo->prepare('SELECT COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        . ' AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX');
    $stmt->execute([$table, $index]);
    $cols = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ((int) ($row['NON_UNIQUE'] ?? 1) !== 0) {
            return null;
        }
        $cols[] = strtolower((string) $row['COLUMN_NAME']);
    }

    return $cols === [] ? null : $cols;
}

/**
 * KOM-34: byter den globala primärnyckeln till (tenant_id, ...) på tabellerna i FLOW_TENANT_PK_SPECS. MySQL: ETT atomiskt
 * `ALTER TABLE t DROP PRIMARY KEY, ADD PRIMARY KEY (tenant_id, ...)`, inga rader skrivs om eller raderas. Bara när nyckeln är exakt
 * den gamla och tenant_id är NOT NULL. På contact_emails byts också det globala UNIQUE (email) (FLOW_EMAIL_KEY_INDEX_OLD) mot
 * UNIQUE (tenant_id, email), i ett eget ALTER. Aldrig i en öppen transaktion (ALTER committar implicit i MySQL): då hoppas tabellen
 * över och prövas vid nästa anrop. Kort lock_wait_timeout (5 s) under ALTER, så att en hängande transaktion inte köar sidor bakom
 * metadatalåset. Lås per tabell (GET_LOCK, icke-blockerande). Redan bytt: ingenting. Oväntad nyckel, upptaget lås, öppen transaktion
 * och fel loggas (en gång per process och orsak) och tabellen markeras inte klar, utom vid oväntad nyckel som aldrig rörs. Sidan
 * fortsätter med gammal nyckel (flow_tenant_upsert skyddar då som förut). SQLite (bara testharnessen) byggs inte om.
 * Resultatet för en tabell lagras per anslutning, så anropet är en katalogfråga högst en gång per tabell och process.
 *
 * @param list<string>|null $tables
 */
function flow_ensure_tenant_pk(PDO $pdo, string $driver, ?array $tables = null): void
{
    if ($driver !== 'mysql' || (function_exists('flow_schema_ddl_allowed') && !flow_schema_ddl_allowed())) {
        return;
    }
    static $logged = [];
    $log = static function (string $table, string $why) use (&$logged): void {
        if (!isset($logged[$table . '|' . $why])) {
            $logged[$table . '|' . $why] = true;
            error_log('tenant: primärnyckel på ' . $table . ' ' . $why);
        }
    };
    $cache = flow_pdo_cache('tenant_pk_done');
    $done = $cache[$pdo] ?? [];
    foreach (FLOW_TENANT_PK_SPECS as $table => $spec) {
        if (($tables !== null && !in_array($table, $tables, true)) || isset($done[$table])) {
            continue;
        }
        if (flow_pdo_tx_busy($pdo)) {
            $log($table, 'rörs inte i en öppen transaktion (ALTER committar), prövas senare');
            continue;
        }
        $lock = 'tenant_pk_' . $table;
        $locked = false;
        $prevWait = null;
        try {
            $current = flow_tenant_pk_columns($pdo, $driver, $table);
            if ($table !== 'contact_emails' && $current !== [] && $current[0] === 'tenant_id') {
                $done[$table] = true; // redan bytt: en katalogfråga, sedan klart för processen
                continue;
            }
            if (!flow_tenant_table_exists($pdo, $driver, $table)) {
                continue; // skapas senare av sin CREATE, som redan har nya nyckeln
            }
            $col = flow_tenant_column_info($pdo, $driver, $table);
            if (!$col['exists'] || $col['nullable']) {
                continue;
            }
            $emailPlan = $table === 'contact_emails'
                ? flow_tenant_email_index_plan(flow_tenant_unique_index_columns($pdo, $table, FLOW_EMAIL_KEY_INDEX_OLD), flow_tenant_unique_index_columns($pdo, $table, FLOW_EMAIL_KEY_INDEX_NEW) !== null)
                : null;
            if (flow_tenant_pk_plan($table, $current, $spec) === null && $emailPlan === null) {
                if ($current !== [] && $current[0] === 'tenant_id') {
                    $done[$table] = true; // redan bytt
                } else {
                    $log($table, 'är oväntad (' . implode(',', $current) . '), rörs inte');
                    $done[$table] = true;
                }
                continue;
            }
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                $log($table, 'lås upptaget, prövas senare');
                continue; // en annan förfrågan kör bytet
            }
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
            // Läs om under låset: den andra hann kanske klart.
            $sql = flow_tenant_pk_plan($table, flow_tenant_pk_columns($pdo, $driver, $table), $spec);
            if ($sql !== null) {
                $pdo->exec($sql);
            }
            if ($table === 'contact_emails') {
                $sql = flow_tenant_email_index_plan(flow_tenant_unique_index_columns($pdo, $table, FLOW_EMAIL_KEY_INDEX_OLD), flow_tenant_unique_index_columns($pdo, $table, FLOW_EMAIL_KEY_INDEX_NEW) !== null);
                if ($sql !== null) {
                    $pdo->exec($sql);
                }
            }
            $done[$table] = true;
        } catch (Throwable $e) {
            error_log('tenant: primärnyckel på ' . $table . ' kunde inte bytas: ' . substr($e->getMessage(), 0, 200));
        } finally {
            if ($prevWait !== null) {
                try {
                    $restore = 'SET SESSION lock_wait_timeout = ' . $prevWait; // $prevWait är ett heltal ur @@SESSION
                    $pdo->exec($restore);
                } catch (Throwable) {
                }
            }
            if ($locked) {
                flow_db_release_lock($pdo, $lock);
            }
        }
    }
    $cache[$pdo] = $done;
}

/**
 * tenant_id på en tabell: finns kolumnen, MySQL-typen (COLUMN_TYPE), om den får vara NULL och om den har en default.
 * SQLite: PRAGMA table_info (dflt_value).
 *
 * @return array{exists: bool, type: string, nullable: bool, has_default: bool}
 */
function flow_tenant_column_info(PDO $pdo, string $driver, string $table): array
{
    $none = ['exists' => false, 'type' => '', 'nullable' => false, 'has_default' => false];
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = \'tenant_id\'');
        $stmt->execute([$table]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $none;
        }
        $default = $row['COLUMN_DEFAULT'] ?? null;

        return [
            'exists' => true,
            'type' => (string) ($row['COLUMN_TYPE'] ?? ''),
            'nullable' => strtoupper((string) ($row['IS_NULLABLE'] ?? '')) === 'YES',
            // MariaDB skriver en uttrycklig DEFAULT NULL som texten NULL.
            'has_default' => $default !== null && strtoupper(trim((string) $default)) !== 'NULL',
        ];
    }
    $tenantSql = 'PRAGMA table_info(' . $table . ')';
    $stmt = $pdo->query($tenantSql);
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $col) {
        if (strtolower((string) ($col['name'] ?? '')) === 'tenant_id') {
            return [
                'exists' => true,
                'type' => (string) ($col['type'] ?? ''),
                'nullable' => (int) ($col['notnull'] ?? 0) !== 1,
                'has_default' => ($col['dflt_value'] ?? null) !== null,
            ];
        }
    }

    return $none;
}

/**
 * Index med tenant_id först (flow_tenant_index_specs). Utan $tables: alla, från migreringen. Med $tables: från en
 * ensure-funktion som skapar tabellen efter migreringen, och bara där schemat får läsas (inte i en GET-sida).
 *
 * @param list<string>|null $tables
 */
function flow_ensure_tenant_indexes(PDO $pdo, string $driver, ?array $tables = null): void
{
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    if ($tables !== null && !flow_schema_probe_allowed()) {
        return;
    }
    flow_ensure_tenant_pk($pdo, $driver, $tables); // KOM-34: primärnyckel med tenant_id först (idempotent)
    foreach (flow_tenant_index_specs() as $name => [$table, $cols]) {
        if ($tables !== null && !in_array($table, $tables, true)) {
            continue;
        }
        try {
            if (!flow_tenant_table_exists($pdo, $driver, $table) || in_array($name, flow_existing_index_names($pdo, $table, $driver), true)) {
                continue;
            }
            flow_list_index_create($pdo, flow_create_index_sql($driver, $name, $table . ' (' . $cols . ')'));
        } catch (Throwable $e) {
            error_log('tenant: index ' . $name . ' kunde inte skapas: ' . substr($e->getMessage(), 0, 200));
        }
    }
}

/**
 * Har alla tenant-tabeller som finns kolumnen tenant_id? Först schemastämpeln för aktuellt schema-id (en filläsning;
 * migreringen lägger till kolumnen före stämpeln), annars en katalogkoll. Svaret cachas per anslutning och nollas
 * när stämpeln skrivs. Katalogkollen behövs där migreringen inte körs (schema_ddl av) men databasen redan är migrerad.
 */
function flow_tenant_columns_ready(PDO $pdo): bool
{
    $cache = flow_pdo_cache('tenant_cols_ready');
    if (isset($cache[$pdo])) {
        return $cache[$pdo];
    }
    static $probing = false;
    if ($probing) {
        return false;
    }
    $probing = true;
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $ready = flow_tenant_columns_ok_file($pdo, $driver);
        if (!$ready) {
            $ready = flow_tenant_columns_probe($pdo, $driver);
            if ($ready) {
                flow_tenant_columns_ok_file($pdo, $driver, true);
            }
        }
    } catch (Throwable) {
        $ready = false;
    } finally {
        $probing = false;
    }

    return $cache[$pdo] = $ready;
}

/**
 * Positivt katalogsvar över requests: fil per schema-id och databas. Schemat ändras bara additivt, så ett ja för ett
 * schema-id kan inte bli nej. Ett nej skrivs aldrig (fail-closed). Fel läser/skriver tyst, då körs katalogkollen som förut.
 */
function flow_tenant_columns_ok_file(PDO $pdo, string $driver, bool $write = false): bool
{
    try {
        if ($driver === 'mysql') {
            $m = (array) (flow_config()['db']['mysql'] ?? []);
            $ident = 'mysql|' . (string) ($m['host'] ?? '') . '|' . (string) ($m['name'] ?? '');
            if (empty($m['name'])) {
                return false;
            }
        } else {
            $ident = 'sqlite|' . (string) ($pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'] ?? '');
            if ($ident === 'sqlite|') {
                return false;
            }
        }
        $path = flow_db_slot_dir() . '/tenantcols-' . flow_pdo_schema_id($driver) . '-' . substr(hash('sha256', implode(',', FLOW_TENANT_TABLES)), 0, 12) . '-' . substr(hash('sha256', $ident), 0, 16) . '.ok';
        if (!$write) {
            return is_file($path) && trim((string) @file_get_contents($path)) === flow_pdo_schema_id($driver);
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, flow_pdo_schema_id($driver), LOCK_EX) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
        }
    } catch (Throwable) {
    }

    return false;
}

function flow_tenant_columns_probe(PDO $pdo, string $driver): bool
{
    if ($driver === 'mysql') {
        // En fråga: varje tenant-tabell som finns ska ha kolumnen.
        $marks = implode(', ', array_fill(0, count(FLOW_TENANT_TABLES), '?'));
        $stmt = $pdo->prepare('SELECT TABLE_NAME, SUM(CASE WHEN COLUMN_NAME = \'tenant_id\' THEN 1 ELSE 0 END) AS has_tenant'
            . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $marks . ') GROUP BY TABLE_NAME');
        $stmt->execute(FLOW_TENANT_TABLES);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) ($row['has_tenant'] ?? 0) < 1) {
                return false;
            }
        }

        return true;
    }
    foreach (FLOW_TENANT_TABLES as $table) {
        $cols = flow_tenant_table_column_names($pdo, $driver, $table);
        if ($cols !== [] && !in_array('tenant_id', $cols, true)) {
            return false;
        }
    }

    return true;
}

/**
 * Fönstret mellan deploy och migrering. SQL mot tenant-tabeller skrivs alltid med tenant_id. Saknas kolumnen än
 * (flow_tenant_columns_ready) skrivs satsen om till samma fråga utan kolumnen, men bara för tenant 1, som då ser
 * precis det den såg före fas 4. En annan tenant nekas (fail-closed). $legacy blir true när satsen skrevs om, och då
 * hoppar spärren över den (den saknar tenant_id med avsikt). DDL och schemafrågor lämnas orörda.
 */
function flow_tenant_window_sql(PDO $pdo, string $sql, ?bool &$legacy = null): string
{
    $legacy = false;
    if (stripos($sql, 'tenant_id') === false) {
        return $sql;
    }
    $named = false;
    foreach (flow_tenant_tables() as $table) {
        if (stripos($sql, $table) !== false && preg_match('/(?<![A-Za-z0-9_])' . preg_quote($table, '/') . '(?![A-Za-z0-9_])/i', $sql) === 1) {
            $named = true;
            break;
        }
    }
    if (!$named || preg_match('/^\s*(?:create|alter|drop|show|pragma|describe|desc)\b/i', $sql) === 1) {
        return $sql;
    }
    if (flow_tenant_columns_ready($pdo)) {
        return $sql;
    }
    if (flow_tenant_param() !== 1) {
        throw new FlowTenantGuardException('tenant_id finns inte än i schemat. Bara tenant 1 läser före migreringen.');
    }
    if (flow_tenant_insert_target_has_column($pdo, $sql)) {
        return $sql; // tabellen har redan tenant_id utan default (ny CREATE): raden måste få värdet
    }
    $legacy = true;

    return flow_tenant_sql_legacy($sql);
}

/**
 * I fönstret: har tabellen som en INSERT/REPLACE skriver till redan kolumnen tenant_id? Sedan KOM-34 har en ny CREATE
 * ingen default, så en sådan rad kan inte skrivas utan tenant_id även om andra tabeller saknar kolumnen. Cachas per
 * anslutning och tabell; nollas när schemastämpeln skrivs.
 */
function flow_tenant_insert_target_has_column(PDO $pdo, string $sql): bool
{
    if (preg_match('/^\s*(?:insert|replace)\b(?:\s+(?:or\s+\w+|ignore|low_priority|delayed|high_priority))*\s+(?:into\s+)?[`"]?(\w+)/i', $sql, $m) !== 1) {
        return false;
    }
    $table = strtolower($m[1]);
    if (!in_array($table, flow_tenant_tables(), true)) {
        return false;
    }
    $cache = flow_pdo_cache('tenant_insert_cols');
    $known = $cache[$pdo] ?? [];
    if (!array_key_exists($table, $known)) {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
            $known[$table] = in_array('tenant_id', flow_tenant_table_column_names($pdo, $driver, $table), true);
        } catch (Throwable) {
            $known[$table] = false;
        }
        $cache[$pdo] = $known;
    }

    return $known[$table];
}

/**
 * Samma sats utan kolumnen tenant_id, för tenant 1 före migreringen. `[a.]tenant_id = ?` blir `? IN (1, '1')`
 * (parametern ligger kvar på sin plats och är 1), `a.tenant_id = b.tenant_id` blir `1 = 1`, och i en INSERT tas
 * `tenant_id` bort ur kolumnlistan och talet 1 först i varje VALUES-rad (eller efter SELECT), se flow_tenant_sql_id().
 */
function flow_tenant_sql_legacy(string $sql): string
{
    $sql = (string) preg_replace('/(?<![\w.])(?:\w+\.)?tenant_id\s*=\s*(?:\w+\.)?tenant_id\b/i', '1 = 1', $sql);
    $sql = (string) preg_replace('/(?<![\w.])(?:\w+\.)?tenant_id\s*=\s*(\?|:\w+)/i', '$1 IN (1, \'1\')', $sql);
    $sql = (string) preg_replace('/(\?|:\w+)\s*=\s*(?:\w+\.)?tenant_id\b/i', '$1 IN (1, \'1\')', $sql);
    if (preg_match('/^\s*(?:insert|replace)\b/i', $sql) !== 1) {
        return $sql;
    }
    $parts = preg_split('/(\bon\s+(?:duplicate|conflict)\b)/i', $sql, 2, PREG_SPLIT_DELIM_CAPTURE);
    $head = (string) ($parts[0] ?? $sql);
    $tail = is_array($parts) && count($parts) === 3 ? $parts[1] . $parts[2] : '';
    // KOM-34: konfliktmålet (tenant_id, x) blir (x) när tabellen saknar kolumnen.
    $tail = (string) preg_replace('/(\bon\s+conflict\s*\(\s*)tenant_id\s*,\s*/i', '$1', $tail);
    $head = (string) preg_replace('/\(\s*tenant_id\s*,\s*/i', '(', $head, 1);
    $head = (string) preg_replace('/(\bvalues\s*|\)\s*,\s*)\(\s*1\s*,\s*/i', '$1(', $head);
    $head = (string) preg_replace('/\bselect\s+1\s*,\s*/i', 'SELECT ', $head, 1);

    return $head . $tail;
}
