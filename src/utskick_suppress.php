<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';

function flow_utskick_suppress(string $email, string $reason, ?int $campaignId, string $source): bool
{
    $email = flow_utskick_email($email);
    if ($email === '' || !in_array($reason, ['unsub', 'hard_bounce', 'complaint', 'manual'], true)) {
        return false;
    }
    if (!function_exists('flow_store')) {
        return false;
    }
    $pdo = flow_store()->pdo();
    $driver = flow_utskick_driver_name($pdo);
    // Aldrig DDL mitt i någon annans transaktion (MySQL gör implicit commit): anroparen i en transaktion har säkrat tabellerna före begin.
    if (!$pdo->inTransaction() && function_exists('flow_ensure_utskick_tables')) {
        flow_ensure_utskick_tables($pdo, $driver);
    }
    // KOM-34: nyckeln är (tenant_id, email), en annan kunds spärr krockar inte. flow_tenant_upsert skyddar om MySQL ännu har gamla nyckeln.
    $insertSql = 'INSERT INTO mail_suppression (tenant_id, email, reason, created_at, campaign_id, source) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)';
    // En hårdare orsak (studs, klagomål) vinner över unsub. Övriga krockar lämnas orörda.
    $upsertSql = $insertSql . ($driver === 'mysql'
        ? " ON DUPLICATE KEY UPDATE reason = IF(reason = 'unsub' AND VALUES(reason) IN ('hard_bounce','complaint'), VALUES(reason), reason)"
        : " ON CONFLICT(tenant_id, email) DO UPDATE SET reason = CASE WHEN reason = 'unsub' AND excluded.reason IN ('hard_bounce','complaint') THEN excluded.reason ELSE reason END");
    flow_tenant_upsert($pdo, 'mail_suppression', ['email' => $email], $insertSql, $upsertSql, [
        $email,
        $reason,
        flow_utskick_now(),
        $campaignId !== null && $campaignId > 0 ? $campaignId : null,
        substr($source, 0, 40),
    ]);
    $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = null;

    return true;
}

function flow_utskick_is_suppressed(string $email): bool
{
    $email = flow_utskick_email($email);
    if ($email === '') {
        return false;
    }
    $map = flow_utskick_suppression_map();

    return isset($map[$email]);
}

/**
 * @return array<string, string> email => reason
 */
function flow_utskick_suppression_map(): array
{
    $cached = $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] ?? null;
    if (is_array($cached)) {
        return $cached;
    }
    $map = [];
    if (!function_exists('flow_store')) {
        $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = $map;

        return $map;
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = flow_tenant_query($pdo, 'SELECT email, reason FROM mail_suppression WHERE tenant_id = ?');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $email = (string) ($row['email'] ?? '');
            if ($email !== '') {
                $map[$email] = (string) ($row['reason'] ?? '');
            }
        }
    } catch (Throwable $e) {
        // Fel kastas vidare och cachen sparas inte: en tom lista får aldrig släppa igenom spärrade adresser.
        // Saknas tabellen finns inga spärrar ännu, så då är listan tom.
        if (!$e instanceof PDOException || !flow_pdo_is_missing_table($e)) {
            throw $e;
        }
    }
    $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = $map;

    return $map;
}

function flow_utskick_suppression_reason(string $email): string
{
    $email = flow_utskick_email($email);
    if ($email === '') {
        return '';
    }

    return flow_utskick_suppression_map()[$email] ?? '';
}

/** Tar bara bort unsub. Studs och klagomål ligger kvar. */
function flow_utskick_resubscribe(string $email): string
{
    $email = flow_utskick_email($email);
    if ($email === '' || !function_exists('flow_store')) {
        return 'missing';
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = $pdo->prepare('SELECT reason FROM mail_suppression WHERE tenant_id = ? AND email = ?');
        $stmt->execute([flow_tenant_param(), $email]);
        $reason = $stmt->fetchColumn();
        if ($reason === false) {
            return 'missing';
        }
        if ((string) $reason !== 'unsub') {
            return 'kept';
        }
        $pdo->prepare('DELETE FROM mail_suppression WHERE tenant_id = ? AND email = ? AND reason = \'unsub\'')->execute([flow_tenant_param(), $email]);
        $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = null;

        return 'unsub';
    } catch (Throwable) {
        return 'missing';
    }
}

/**
 * @return list<array{email:string, reason:string, created_at:string, source:string}>
 */
function flow_utskick_suppression_rows(int $limit = 500): array
{
    $limit = max(1, min(500, $limit));
    if (!function_exists('flow_store')) {
        return [];
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = flow_tenant_query($pdo, 'SELECT email, reason, created_at, source FROM mail_suppression WHERE tenant_id = ? ORDER BY created_at DESC, email ASC LIMIT ' . $limit);
        $rows = [];
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $email = (string) ($row['email'] ?? '');
            if ($email === '') {
                continue;
            }
            $rows[] = [
                'email' => $email,
                'reason' => (string) ($row['reason'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'source' => (string) ($row['source'] ?? ''),
            ];
        }

        return $rows;
    } catch (Throwable) {
        return [];
    }
}

function flow_utskick_unsuppress(string $email): bool
{
    $email = flow_utskick_email($email);
    if ($email === '' || !function_exists('flow_store')) {
        return false;
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = $pdo->prepare('DELETE FROM mail_suppression WHERE tenant_id = ? AND email = ?');
        $stmt->execute([flow_tenant_param(), $email]);
        $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = null;

        return $stmt->rowCount() > 0;
    } catch (Throwable) {
        return false;
    }
}

/** Tak för en importkörning. Över taket avvisas hela körningen. */
const FLOW_UTSKICK_SUPPRESS_IMPORT_MAX = 20000;

/**
 * Plockar e-postadresser ur fri text eller CSV. Avgränsare: radbrytning, komma, semikolon, blanksteg, citattecken
 * (apostrof är inte avgränsare: o'brien@example.test är en adress). BOM tas bort; text som inte är UTF-8 tolkas som
 * ISO-8859-1. Fält utan @ (rubriker, namn) ignoreras. Ogiltiga adresser räknas men sparas aldrig i klartext.
 *
 * @return array{valid:list<string>,invalid:int,dupes:int,error:string}
 */
function flow_utskick_suppress_parse(string $raw): array
{
    $out = ['valid' => [], 'invalid' => 0, 'dupes' => 0, 'error' => ''];
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
    }
    $tokens = mb_check_encoding($raw, 'UTF-8') ? preg_split('/[\s,;"]+/u', $raw) : false;
    if ($tokens === false) {
        $out['error'] = 'Texten kunde inte läsas (okänd teckenkodning).';

        return $out;
    }
    $seen = [];
    foreach ($tokens as $token) {
        $token = trim($token, " \t<>()[]'`");
        if (stripos($token, 'mailto:') === 0) {
            $token = trim(substr($token, 7), "'`");
        }
        if ($token === '' || !str_contains($token, '@')) {
            continue;
        }
        $email = flow_utskick_email($token);
        if ($email === '' || strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $out['invalid']++;
            continue;
        }
        if (isset($seen[$email])) {
            $out['dupes']++;
            continue;
        }
        $seen[$email] = true;
        $out['valid'][] = $email;
    }

    return $out;
}

/**
 * Spärrar en lista avregistrerade (reason unsub, source import). Befintliga rader ändras aldrig. En map-läsning och en
 * transaktion, ingen SELECT per adress. Bara en dubblett i den egna kundens nyckel räknas som "fanns redan": alla andra
 * fel (även en annan kunds gamla globala nyckel) kastas och hela importen rullas tillbaka. "Nya" räknas ur faktiskt rowCount.
 *
 * @param list<string> $emails redan normaliserade och unika
 * @return array{ok:bool,new:int,existing:int}
 */
function flow_utskick_suppress_import_store(array $emails): array
{
    if ($emails === [] || count($emails) > FLOW_UTSKICK_SUPPRESS_IMPORT_MAX || !function_exists('flow_store')) {
        return ['ok' => false, 'new' => 0, 'existing' => 0];
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(120);
    }
    $pdo = flow_store()->pdo();
    $driver = flow_utskick_driver_name($pdo);
    if (function_exists('flow_ensure_utskick_tables')) {
        flow_ensure_utskick_tables($pdo, $driver);
    }
    $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = null;
    $known = flow_utskick_suppression_map();
    $stmt = $pdo->prepare('INSERT INTO mail_suppression (tenant_id, email, reason, created_at, campaign_id, source) VALUES (' . flow_tenant_sql_id() . ", ?, 'unsub', ?, NULL, 'import')");
    $now = flow_utskick_now();
    $new = 0;
    $existing = 0;
    $pdo->beginTransaction();
    try {
        foreach ($emails as $email) {
            if (isset($known[$email])) {
                $existing++;
                continue;
            }
            try {
                $stmt->execute([$email, $now]);
                $new += $stmt->rowCount() > 0 ? 1 : 0;
            } catch (PDOException $e) {
                if (!flow_pdo_is_duplicate($e) || !flow_tenant_owns_row($pdo, 'mail_suppression', ['email' => $email])) {
                    throw $e;
                }
                $existing++; // någon hann före: den egna kundens rad finns, och rörs inte
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        $GLOBALS['FLOW_UTSKICK_SUPPRESS_MAP'] = null;
    }

    return ['ok' => true, 'new' => $new, 'existing' => $existing];
}

/** @return array<string, int> orsak => antal */
function flow_utskick_suppression_counts(): array
{
    if (!function_exists('flow_store')) {
        return [];
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = flow_tenant_query($pdo, 'SELECT reason, COUNT(*) AS n FROM mail_suppression WHERE tenant_id = ? GROUP BY reason');
        $out = [];
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (is_array($row)) {
                $out[(string) ($row['reason'] ?? '')] = (int) ($row['n'] ?? 0);
            }
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}
