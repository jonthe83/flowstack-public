<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL mot address_extract_quota och address_extract_audit.
 * SQLite och MySQL. Tabellerna skapas här, inte i schema/.
 */

function flow_address_extract_pdo(): ?PDO
{
    if (!function_exists('flow_contact_store_pdo')) {
        return null;
    }
    try {
        $pdo = flow_contact_store_pdo();
    } catch (Throwable) {
        return null;
    }
    return $pdo instanceof PDO ? $pdo : null;
}


function flow_address_quota_ensure(PDO $pdo): void
{
    $ready = flow_pdo_cache('address_quota_ensure');
    if (isset($ready[$pdo])) {
        return;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS address_extract_quota (
                day VARCHAR(10) NOT NULL,
                tenant_id INT NOT NULL,
                lookups INT NOT NULL DEFAULT 0,
                lm_calls INT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS address_extract_audit (
                id BIGINT NOT NULL AUTO_INCREMENT,
                tenant_id INT NOT NULL,
                contact_id VARCHAR(64) NOT NULL,
                company VARCHAR(16) NOT NULL,
                before_city VARCHAR(80) NOT NULL,
                before_postal VARCHAR(16) NOT NULL,
                after_city VARCHAR(80) NOT NULL,
                after_postal VARCHAR(16) NOT NULL,
                source VARCHAR(16) NOT NULL,
                review TINYINT NOT NULL DEFAULT 0,
                created_at VARCHAR(32) NOT NULL,
                PRIMARY KEY (id),
                KEY address_extract_audit_day (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS address_extract_quota (
                day TEXT NOT NULL,
                tenant_id INTEGER NOT NULL,
                lookups INTEGER NOT NULL DEFAULT 0,
                lm_calls INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, day)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS address_extract_audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                contact_id TEXT NOT NULL,
                company TEXT NOT NULL,
                before_city TEXT NOT NULL,
                before_postal TEXT NOT NULL,
                after_city TEXT NOT NULL,
                after_postal TEXT NOT NULL,
                source TEXT NOT NULL,
                review INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL
            )'
        );
    }
    // Fas 4: tabellerna kan skapas efter migreringen, så tenant-indexet läggs när de skapas.
    flow_ensure_tenant_indexes($pdo, $driver, ['address_extract_quota', 'address_extract_audit']);
    $ready[$pdo] = true;
}

/** Schemaregistrets post: skapar kvot- och granskningstabellerna vid deploy även när schema_ddl är av. */
function flow_ensure_address_extract(PDO $pdo, string $driver): void
{
    flow_address_quota_ensure($pdo);
}


/** @return array{lookups:int,lm_calls:int} */
function flow_address_quota_begin(): array
{
    $day = flow_address_quota_day();
    $pdo = flow_address_extract_pdo();
    if (!$pdo instanceof PDO) {
        $mem = $GLOBALS['_FLOW_ADDRESS_QUOTA_MEM'][$day] ?? ['lookups' => 0, 'lm_calls' => 0];
        $mem['lookups'] = (int) $mem['lookups'] + 1;
        $GLOBALS['_FLOW_ADDRESS_QUOTA_MEM'][$day] = $mem;
        return $mem;
    }
    flow_address_quota_ensure($pdo);
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    // KOM-34: nyckeln är (tenant_id, day). Upsert bara på den här kundens rad (skyddar även om MySQL ännu har gamla nyckeln).
    $insert = 'INSERT INTO address_extract_quota (tenant_id, day, lookups, lm_calls) VALUES (' . flow_tenant_sql_id() . ', ?, 1, 0)';
    if ($driver === 'mysql') {
        $sql = $insert . '
            ON DUPLICATE KEY UPDATE lookups = lookups + 1';
    } else {
        $sql = $insert . '
            ON CONFLICT(tenant_id, day) DO UPDATE SET lookups = lookups + 1';
    }
    flow_tenant_upsert($pdo, 'address_extract_quota', ['day' => $day], $insert, $sql, [$day]);
    $stmt = $pdo->prepare('SELECT lookups, lm_calls FROM address_extract_quota WHERE tenant_id = ? AND day = ?');
    $stmt->execute([flow_tenant_param(), $day]);
    $row = $stmt->fetch();
    return [
        'lookups' => (int) ($row['lookups'] ?? 0),
        'lm_calls' => (int) ($row['lm_calls'] ?? 0),
    ];
}


/** True om det här anropet fick använda LM. Kvoten låser när 1 av 10 överskrids, plus dagsgräns. */
function flow_address_quota_take_lm(): bool
{
    $day = flow_address_quota_day();
    $max = flow_address_lm_daily_max();
    $ratio = flow_address_lm_ratio();
    $pdo = flow_address_extract_pdo();
    if (!$pdo instanceof PDO) {
        $mem = $GLOBALS['_FLOW_ADDRESS_QUOTA_MEM'][$day] ?? ['lookups' => 0, 'lm_calls' => 0];
        $lookups = (int) ($mem['lookups'] ?? 0);
        $lm = (int) ($mem['lm_calls'] ?? 0);
        if ($lm >= $max || ($lm + 1) * $ratio > $lookups) {
            return false;
        }
        $mem['lm_calls'] = $lm + 1;
        $GLOBALS['_FLOW_ADDRESS_QUOTA_MEM'][$day] = $mem;
        return true;
    }
    flow_address_quota_ensure($pdo);
    $stmt = $pdo->prepare(
        'UPDATE address_extract_quota
         SET lm_calls = lm_calls + 1
         WHERE tenant_id = ? AND day = ? AND lm_calls < ? AND (lm_calls + 1) * ? <= lookups'
    );
    $stmt->execute([flow_tenant_param(), $day, $max, $ratio]);
    return $stmt->rowCount() === 1;
}


/** @return array{lookups:int,lm_calls:int} */
function flow_address_quota_read(): array
{
    $day = flow_address_quota_day();
    $pdo = flow_address_extract_pdo();
    if (!$pdo instanceof PDO) {
        $mem = $GLOBALS['_FLOW_ADDRESS_QUOTA_MEM'][$day] ?? ['lookups' => 0, 'lm_calls' => 0];
        return ['lookups' => (int) $mem['lookups'], 'lm_calls' => (int) $mem['lm_calls']];
    }
    flow_address_quota_ensure($pdo);
    $stmt = $pdo->prepare('SELECT lookups, lm_calls FROM address_extract_quota WHERE tenant_id = ? AND day = ?');
    $stmt->execute([flow_tenant_param(), $day]);
    $row = $stmt->fetch();
    return [
        'lookups' => (int) ($row['lookups'] ?? 0),
        'lm_calls' => (int) ($row['lm_calls'] ?? 0),
    ];
}


/**
 * Kopplade påminnelser, ordrar och bokningar. Saknat bolag blir inte Huvudkontor.
 *
 * @return array<string, array<string, true>>
 */
function flow_address_linked_offices(): array
{
    $map = [];
    $add = static function (array &$map, string $id, string $raw): void {
        $id = trim($id);
        $company = flow_address_company($raw);
        if ($id === '' || $company === '') {
            return;
        }
        $map[$id][$company] = true;
    };
    $pdo = flow_address_extract_pdo();
    if ($pdo instanceof PDO) {
        foreach (['reminders', 'bookings'] as $table) {
            try {
                $tenant = in_array($table, FLOW_TENANT_TABLES, true); // fas 4: bara den aktuella kundens rader
                $tSql = 'SELECT contact_id, company FROM ' . $table . ($tenant ? ' WHERE tenant_id = ?' : '');
                $found = $tenant ? flow_tenant_query($pdo, $tSql)->fetchAll() : $pdo->query($tSql)->fetchAll();
            } catch (Throwable) {
                continue;
            }
            foreach ($found as $row) {
                if (is_array($row)) {
                    $add($map, (string) ($row['contact_id'] ?? ''), (string) ($row['company'] ?? ''));
                }
            }
        }
    }
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $add($map, (string) ($row['contact_id'] ?? ''), (string) ($row['company'] ?? ''));
            }
        }
    }
    return $map;
}


function flow_address_audit(string $contactId, string $company, string $beforeCity, string $beforePostal, string $afterCity, string $afterPostal, string $source, bool $review): void
{
    $pdo = flow_address_extract_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    flow_address_quota_ensure($pdo);
    $stmt = $pdo->prepare(
        'INSERT INTO address_extract_audit (tenant_id, contact_id, company, before_city, before_postal, after_city, after_postal, source, review, created_at)
         VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $contactId,
        $company,
        $beforeCity,
        $beforePostal,
        $afterCity,
        $afterPostal,
        $source,
        $review ? 1 : 0,
        function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'),
    ]);
}
