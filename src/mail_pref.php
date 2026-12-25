<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';

/**
 * Kategori 1 är mötesbekräftelser, offerter och annat transaktionsmejl.
 * Den kan inte väljas bort. Kategori 2 är nyhetsbrev. Kategori 3 är viktig
 * information, till exempel ändrade garantivillkor eller pris.
 */

function flow_mail_pref_ensure(?PDO $pdo = null, ?string $driver = null): void
{
    if (!empty($GLOBALS['FLOW_MAIL_PREF_READY'])) {
        if (!$pdo instanceof PDO && function_exists('flow_store')) {
            try {
                $pdo = flow_store()->pdo();
            } catch (Throwable) {
                $pdo = null;
            }
        }
        if ($pdo instanceof PDO) {
            flow_mail_pref_ensure_campaign_column($pdo, $driver ?? '');
        }

        return;
    }
    if (!$pdo instanceof PDO) {
        if (!function_exists('flow_store')) {
            return;
        }
        try {
            $pdo = flow_store()->pdo();
        } catch (Throwable) {
            return;
        }
    }
    if ($driver === null || $driver === '') {
        $driver = flow_utskick_driver_name($pdo);
    }
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_pref (
                email VARCHAR(191) NOT NULL,
                tenant_id INT NOT NULL,
                opt_news TINYINT NOT NULL DEFAULT 0,
                opt_info TINYINT NOT NULL DEFAULT 0,
                source VARCHAR(20) NOT NULL DEFAULT \'\',
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (tenant_id, email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_pref (
                email TEXT NOT NULL,
                tenant_id INTEGER NOT NULL,
                opt_news INTEGER NOT NULL DEFAULT 0,
                opt_info INTEGER NOT NULL DEFAULT 0,
                source TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, email)
            )'
        );
    }
    if (function_exists('flow_ensure_tenant_indexes')) {
        flow_ensure_tenant_indexes($pdo, $driver, ['mail_pref']); // fas 4: index efter lat CREATE
    }
    $GLOBALS['FLOW_MAIL_PREF_READY'] = true;
    $GLOBALS['FLOW_MAIL_PREF_MAP'] = null;
    flow_mail_pref_ensure_campaign_column($pdo, $driver);
}

/**
 * newsletter_campaigns.mail_category. Samma kolumn som flow lägger i
 * flow_utskick_add_campaign_columns. Den anropet hör till src/db.php, som
 * offert äger. Här läggs kolumnen idempotent tills det anropet finns, utan
 * att byta schemapinnen.
 */
function flow_mail_pref_ensure_campaign_column(PDO $pdo, string $driver): void
{
    if (!empty($GLOBALS['FLOW_MAIL_PREF_CAMPAIGN_COL'])) {
        return;
    }
    if ($driver === '') {
        $driver = flow_utskick_driver_name($pdo);
    }
    $type = $driver === 'mysql' ? 'TINYINT NOT NULL DEFAULT 2' : 'INTEGER NOT NULL DEFAULT 2';
    try {
        $existing = [];
        if ($driver === 'mysql') {
            $stmt = $pdo->query('SHOW COLUMNS FROM newsletter_campaigns');
            foreach ($stmt ? $stmt->fetchAll() : [] as $col) {
                if (is_array($col)) {
                    $existing[] = (string) ($col['Field'] ?? '');
                }
            }
        } else {
            $stmt = $pdo->query('PRAGMA table_info(newsletter_campaigns)');
            foreach ($stmt ? $stmt->fetchAll() : [] as $col) {
                if (is_array($col)) {
                    $existing[] = (string) ($col['name'] ?? '');
                }
            }
        }
        if (!in_array('mail_category', $existing, true)) {
            $pdo->exec('ALTER TABLE newsletter_campaigns ADD COLUMN mail_category ' . $type);
        }
        $GLOBALS['FLOW_MAIL_PREF_CAMPAIGN_COL'] = true;
    } catch (Throwable) {
    }
}

function flow_mail_pref_source(string $source): string
{
    return in_array($source, ['upload', 'page', 'admin'], true) ? $source : '';
}

function flow_mail_pref_email(string $raw): string
{
    $email = flow_utskick_email($raw);
    if ($email === '' || !str_contains($email, '@')) {
        return '';
    }
    $domain = substr(strrchr($email, '@') ?: '', 1);
    if ($domain === '' || !str_contains($domain, '.') || str_starts_with($domain, '.') || str_ends_with($domain, '.')) {
        return '';
    }

    return $email;
}

/**
 * Jämförelsenyckel. Plus-taggen i lokaldelen tas bort, så anna@ och
 * anna+nyhet@ är samma adress.
 */
function flow_mail_pref_key(string $raw): string
{
    $email = flow_mail_pref_email($raw);
    if ($email === '') {
        return '';
    }
    $at = strpos($email, '@');
    if ($at === false) {
        return '';
    }
    $local = substr($email, 0, $at);
    $domain = substr($email, $at + 1);
    $plus = strpos($local, '+');
    if ($plus !== false) {
        $local = substr($local, 0, $plus);
    }
    if ($local === '' || $domain === '') {
        return '';
    }

    return $local . '@' . $domain;
}

/**
 * Massutskick och kampanjmejl är kategori 2. Kategori 3 bara när texten
 * uttryckligen handlar om ändrade villkor eller pris.
 */
function flow_mail_pref_bulk_category(string $subject, string $text): int
{
    $blob = function_exists('mb_strtolower')
        ? mb_strtolower($subject . "\n" . $text, 'UTF-8')
        : strtolower($subject . "\n" . $text);
    if (preg_match('/garantivillkor|garanti\s*villkor|prisändring|ändring av pris|ändrade villkor|nya villkor|priset ändras|villkoren ändras/u', $blob) === 1) {
        return 3;
    }

    return 2;
}

/**
 * CSV eller inklistrad text. En adress per rad, eller flera på samma rad.
 * Rubrikrader utan @ hoppas över. Ogiltiga rader räknas, de sparas inte.
 *
 * @return array{valid:list<string>,invalid:int}
 */
function flow_mail_pref_parse(string $raw): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $valid = [];
    $seen = [];
    $invalid = 0;
    foreach (preg_split("/\n/", $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $line) !== 1) {
            if (preg_match('/^(e-?post|email|mail|adress|namn)\b/iu', $line) === 1) {
                continue;
            }
            $invalid++;
            continue;
        }
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $line, $found);
        $kept = 0;
        foreach ($found[0] ?? [] as $cand) {
            $email = flow_mail_pref_key((string) $cand);
            if ($email === '') {
                continue;
            }
            $kept++;
            if (isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            $valid[] = $email;
        }
        if ($kept === 0) {
            $invalid++;
        }
    }

    return ['valid' => $valid, 'invalid' => $invalid];
}

/**
 * @return array{opt_news:int,opt_info:int,source:string,updated_at:string}|null
 */
function flow_mail_pref_row(string $email): ?array
{
    $email = flow_mail_pref_key($email);
    if ($email === '') {
        return null;
    }
    $map = flow_mail_pref_map();
    $row = $map[$email] ?? null;

    return is_array($row) ? $row : null;
}

/**
 * @return array<string, array{opt_news:int,opt_info:int,source:string,updated_at:string}>
 */
function flow_mail_pref_map(): array
{
    $cached = $GLOBALS['FLOW_MAIL_PREF_MAP'] ?? null;
    if (is_array($cached)) {
        return $cached;
    }
    $map = [];
    if (!function_exists('flow_store')) {
        $GLOBALS['FLOW_MAIL_PREF_MAP'] = $map;

        return $map;
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = flow_tenant_query($pdo, 'SELECT email, opt_news, opt_info, source, updated_at FROM mail_pref WHERE tenant_id = ?');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $stored = (string) ($row['email'] ?? '');
            $email = flow_mail_pref_key($stored);
            if ($email === '') {
                continue;
            }
            $news = (int) ($row['opt_news'] ?? 0) === 1 ? 1 : 0;
            $info = (int) ($row['opt_info'] ?? 0) === 1 ? 1 : 0;
            $previous = $map[$email] ?? null;
            if (is_array($previous)) {
                $news = $previous['opt_news'] === 1 || $news === 1 ? 1 : 0;
                $info = $previous['opt_info'] === 1 || $info === 1 ? 1 : 0;
            }
            $map[$email] = [
                'opt_news' => $news,
                'opt_info' => $info,
                'source' => (string) ($row['source'] ?? ''),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        // Fel kastas vidare och cachen sparas inte: en tom lista får aldrig släppa igenom den som sagt nej.
        // Saknas tabellen finns inga val ännu, så då är listan tom.
        if (!$e instanceof PDOException || !flow_pdo_is_missing_table($e)) {
            throw $e;
        }
    }
    $GLOBALS['FLOW_MAIL_PREF_MAP'] = $map;

    return $map;
}

/**
 * @param list<string> $emails
 * @return list<string>
 */
function flow_mail_pref_keys(array $emails): array
{
    $out = [];
    $seen = [];
    foreach ($emails as $email) {
        $key = flow_mail_pref_key($email);
        if ($key === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $key;
    }

    return $out;
}

function flow_mail_pref_opted_out(string $email, int $category): bool
{
    if ($category !== 2 && $category !== 3) {
        return false;
    }
    $row = flow_mail_pref_row($email);
    if ($row === null) {
        return false;
    }

    return $category === 2 ? $row['opt_news'] === 1 : $row['opt_info'] === 1;
}

/**
 * Kategori 1 skickas alltid. Kategori 2 och 3 hoppas över vid avprenumeration
 * och vid den befintliga spärren (studs, klagomål, manuell spärr, gammal unsub).
 */
function flow_mail_pref_should_send(string $email, int $category): bool
{
    if ($category === 1) {
        return true;
    }
    if ($category !== 2 && $category !== 3) {
        $category = 2;
    }
    if (function_exists('flow_utskick_is_suppressed') && flow_utskick_is_suppressed($email)) {
        return false;
    }

    return !flow_mail_pref_opted_out($email, $category);
}

/** @param array<string, mixed> $campaign */
function flow_mail_pref_campaign_category(array $campaign): int
{
    return (int) ($campaign['mail_category'] ?? 2) === 3 ? 3 : 2;
}

/**
 * @param list<string> $emails
 * @return array{new:int,already:int,invalid:int}
 */
function flow_mail_pref_preview(array $emails, int $invalid, bool $alsoInfo): array
{
    $emails = flow_mail_pref_keys($emails);
    $new = 0;
    $already = 0;
    foreach ($emails as $email) {
        $row = flow_mail_pref_row($email);
        $hasNews = is_array($row) && $row['opt_news'] === 1;
        $hasInfo = is_array($row) && $row['opt_info'] === 1;
        $covered = $hasNews && (!$alsoInfo || $hasInfo);
        if ($covered) {
            $already++;
        } else {
            $new++;
        }
    }

    return ['new' => $new, 'already' => $already, 'invalid' => $invalid];
}

/**
 * @param list<string> $emails
 * @return array{new:int,already:int,invalid:int}
 */
function flow_mail_pref_import(array $emails, int $invalid, bool $alsoInfo, string $source): array
{
    $source = flow_mail_pref_source($source);
    $emails = flow_mail_pref_keys($emails);
    if ($source === '' || !function_exists('flow_store')) {
        return ['new' => 0, 'already' => 0, 'invalid' => $invalid];
    }
    $counts = flow_mail_pref_preview($emails, $invalid, $alsoInfo);
    if ($emails === []) {
        return $counts;
    }
    try {
        $pdo = flow_store()->pdo();
        flow_mail_pref_ensure($pdo);
        $driver = flow_utskick_driver_name($pdo);
        $now = flow_utskick_now();
        $pdo->beginTransaction();
        $read = $pdo->prepare('SELECT opt_news, opt_info FROM mail_pref WHERE tenant_id = ? AND email = ?');
        $insertSql = $driver === 'mysql'
            ? 'INSERT IGNORE INTO mail_pref (tenant_id, email, opt_news, opt_info, source, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO mail_pref (tenant_id, email, opt_news, opt_info, source, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
        $insert = $pdo->prepare($insertSql);
        $update = $pdo->prepare('UPDATE mail_pref SET opt_news = ?, opt_info = ?, source = ?, updated_at = ? WHERE tenant_id = ? AND email = ?');
        foreach ($emails as $email) {
            $read->execute([flow_tenant_param(), $email]);
            $current = $read->fetch(PDO::FETCH_ASSOC);
            $news = 1;
            $info = $alsoInfo ? 1 : (is_array($current) ? ((int) ($current['opt_info'] ?? 0) === 1 ? 1 : 0) : 0);
            if (!is_array($current)) {
                $insert->execute([$email, $news, $info, $source, $now]);
                continue;
            }
            $hasNews = (int) ($current['opt_news'] ?? 0) === 1;
            $hasInfo = (int) ($current['opt_info'] ?? 0) === 1;
            if ($hasNews && (!$alsoInfo || $hasInfo)) {
                continue;
            }
            $update->execute([$news, $alsoInfo ? 1 : ($hasInfo ? 1 : 0), $source, $now, flow_tenant_param(), $email]);
        }
        $pdo->commit();
    } catch (Throwable) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['new' => 0, 'already' => 0, 'invalid' => $invalid];
    }
    $GLOBALS['FLOW_MAIL_PREF_MAP'] = null;

    return $counts;
}

/**
 * Sidan och admin sparar valen. 1 betyder avprenumererad.
 */
function flow_mail_pref_save(string $email, bool $newsOut, bool $infoOut, string $source): bool
{
    $email = flow_mail_pref_key($email);
    $source = flow_mail_pref_source($source);
    if ($email === '' || $source === '' || !function_exists('flow_store')) {
        return false;
    }
    try {
        $pdo = flow_store()->pdo();
        flow_mail_pref_ensure($pdo);
        $driver = flow_utskick_driver_name($pdo);
        $now = flow_utskick_now();
        $news = $newsOut ? 1 : 0;
        $info = $infoOut ? 1 : 0;
        if ($news === 0 && $info === 0) {
            flow_mail_pref_delete_key($pdo, $email);
            $GLOBALS['FLOW_MAIL_PREF_MAP'] = null;

            return true;
        }
        $insertSql = 'INSERT INTO mail_pref (tenant_id, email, opt_news, opt_info, source, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
        $upsertSql = $driver === 'mysql'
            ? $insertSql . '
               ON DUPLICATE KEY UPDATE opt_news = VALUES(opt_news), opt_info = VALUES(opt_info), source = VALUES(source), updated_at = VALUES(updated_at)'
            : $insertSql . '
               ON CONFLICT(tenant_id, email) DO UPDATE SET opt_news = excluded.opt_news, opt_info = excluded.opt_info, source = excluded.source, updated_at = excluded.updated_at';
        // KOM-34: nyckeln är (tenant_id, email). flow_tenant_upsert skyddar även om MySQL-tabellen ännu har gamla nyckeln.
        flow_tenant_upsert($pdo, 'mail_pref', ['email' => $email], $insertSql, $upsertSql, [$email, $news, $info, $source, $now]);
    } catch (Throwable) {
        return false;
    }
    $GLOBALS['FLOW_MAIL_PREF_MAP'] = null;

    return true;
}

function flow_mail_pref_delete_key(PDO $pdo, string $email): int
{
    $email = flow_mail_pref_key($email);
    if ($email === '') {
        return 0;
    }
    $stmt = flow_tenant_query($pdo, 'SELECT email FROM mail_pref WHERE tenant_id = ?');
    $gone = 0;
    $delete = $pdo->prepare('DELETE FROM mail_pref WHERE tenant_id = ? AND email = ?');
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [] as $stored) {
        if (flow_mail_pref_key((string) $stored) !== $email) {
            continue;
        }
        $delete->execute([flow_tenant_param(), (string) $stored]);
        $gone += $delete->rowCount();
    }

    return $gone;
}

function flow_mail_pref_remove(string $email): bool
{
    $email = flow_mail_pref_key($email);
    if ($email === '' || !function_exists('flow_store')) {
        return false;
    }
    try {
        $pdo = flow_store()->pdo();
        flow_mail_pref_ensure($pdo);
        $gone = flow_mail_pref_delete_key($pdo, $email);
        $GLOBALS['FLOW_MAIL_PREF_MAP'] = null;

        return $gone > 0;
    } catch (Throwable) {
        return false;
    }
}

/**
 * @return list<array{email:string,opt_news:int,opt_info:int,source:string,updated_at:string}>
 */
function flow_mail_pref_search(string $query, int $limit = 100): array
{
    $limit = max(1, min(100, $limit));
    $query = strtolower(trim($query));
    if (strlen($query) > 80) {
        $query = substr($query, 0, 80);
    }
    $needle = flow_mail_pref_key($query);
    if ($needle === '' && str_contains($query, '+')) {
        $query = preg_replace('/\+[^@\s]*/', '', $query) ?? $query;
        $needle = flow_mail_pref_key($query);
    }
    if ($needle === '') {
        $needle = $query;
    }
    if (!function_exists('flow_store')) {
        return [];
    }
    try {
        $pdo = flow_store()->pdo();
        $sql = 'SELECT email, opt_news, opt_info, source, updated_at FROM mail_pref WHERE tenant_id = ? ORDER BY updated_at DESC, email ASC';
        if ($needle === '') {
            $sql .= ' LIMIT ' . $limit;
        }
        $stmt = flow_tenant_query($pdo, $sql);
        $rows = [];
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $email = (string) ($row['email'] ?? '');
            if ($email === '') {
                continue;
            }
            if ($needle !== '') {
                $stored = flow_mail_pref_key($email);
                if ($stored === '' || !str_contains($stored, $needle)) {
                    continue;
                }
            }
            $rows[] = [
                'email' => $email,
                'opt_news' => (int) ($row['opt_news'] ?? 0) === 1 ? 1 : 0,
                'opt_info' => (int) ($row['opt_info'] ?? 0) === 1 ? 1 : 0,
                'source' => (string) ($row['source'] ?? ''),
                'updated_at' => (string) ($row['updated_at'] ?? ''),
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    } catch (Throwable) {
        return [];
    }
}

function flow_mail_pref_log_skip(PDO $pdo, int $campaignId, int $recipientId, string $email, string $reason): void
{
    if (!function_exists('flow_utskick_event')) {
        require_once __DIR__ . '/utskick_events.php';
    }
    flow_utskick_event($pdo, $campaignId, $recipientId, $email, 'skipped', null, '', $reason);
}
