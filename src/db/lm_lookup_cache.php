<?php

declare(strict_types=1);

/**
 * Cache för Lantmäteriet-adressuppslag (träff och miss), per kund. Nyckeln är en hash av den avvikningsfoldade adressen,
 * ingen klartext och ingen persondata: bara postnummer, ort och fastighetsbeteckning (kind=postal_fill) eller upp till
 * åtta {ort, postnummer}-par (kind=extract). Träff gäller 90 dygn, miss 24 timmar. Ett nätfel, en timeout eller ett
 * stopp av tidsbudget/tak är inget «hittades inte» och skrivs aldrig.
 * _FLOW_LM_CACHE_BYPASS delas med ordersidans egen cache (adminflode/ordrar.php): satt flagga = ingen läsning härifrån, färskt resultat skrivs ändå.
 * Tabellen växer: utgångna rader skrivs bara över vid nytt uppslag av samma nyckel, inget städjobb (data raderas inte).
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

const FLOW_LM_CACHE_TTL_FOUND = 90 * 86400;
const FLOW_LM_CACHE_TTL_MISS = 86400;
const FLOW_LM_CACHE_MAX_PAYLOAD = 500;

/** Additivt: CREATE TABLE IF NOT EXISTS. Nyckeln börjar med tenant_id, så en kund aldrig läser en annans rad. */
function flow_ensure_lm_lookup_cache(PDO $pdo, string $driver): void
{
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS lm_lookup_cache (
                tenant_id INT NOT NULL,
                key_hash CHAR(40) NOT NULL,
                kind VARCHAR(16) NOT NULL,
                found TINYINT NOT NULL DEFAULT 0,
                payload VARCHAR(512) NOT NULL DEFAULT \'\',
                fetched_at INT NOT NULL,
                PRIMARY KEY (tenant_id, key_hash, kind)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lm_lookup_cache (
            tenant_id INTEGER NOT NULL,
            key_hash TEXT NOT NULL,
            kind TEXT NOT NULL,
            found INTEGER NOT NULL DEFAULT 0,
            payload TEXT NOT NULL DEFAULT \'\',
            fetched_at INTEGER NOT NULL,
            PRIMARY KEY (tenant_id, key_hash, kind)
        )'
    );
}

/**
 * Cachen används bara när ett riktigt nätanrop är möjligt (som i dag: demo och test utan nät rör den inte).
 * _FLOW_LM_LOOKUP_CACHE (bool) tvingar av eller på, för test.
 */
function flow_lm_cache_enabled(): bool
{
    $force = $GLOBALS['_FLOW_LM_LOOKUP_CACHE'] ?? null;
    if (is_bool($force)) {
        return $force;
    }

    return function_exists('flow_lm_paid_network_blocked')
        && !flow_lm_paid_network_blocked()
        && !is_callable($GLOBALS['_FLOW_LM_FREE_HTTP'] ?? null);
}

function flow_lm_cache_key(string $kind, string $query): string
{
    $text = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
    $text = strtr($text, ['å' => 'a', 'ä' => 'a', 'ö' => 'o', 'é' => 'e', 'ü' => 'u']);
    $text = trim(preg_replace('/[^a-z0-9]+/', ' ', $text) ?? '');

    return sha1($kind . '|' . $text);
}

function flow_lm_cache_pdo(): ?PDO
{
    $pdo = function_exists('flow_address_extract_pdo') ? flow_address_extract_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    $ready = flow_pdo_cache('lm_lookup_cache_ensure');
    if (!isset($ready[$pdo])) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        flow_ensure_lm_lookup_cache($pdo, $driver);
        $ready[$pdo] = true;
    }

    return $pdo;
}

function flow_lm_cache_now(): int
{
    return (int) ($GLOBALS['_FLOW_LM_CACHE_NOW'] ?? time());
}

/**
 * @return array{found:bool,data:array<string,mixed>}|null null = ingen giltig rad (eller cachen är av/förbigås)
 */
function flow_lm_cache_get(string $kind, string $query): ?array
{
    if (trim($query) === '' || !flow_lm_cache_enabled() || !empty($GLOBALS['_FLOW_LM_CACHE_BYPASS'])) {
        return null;
    }
    try {
        $pdo = flow_lm_cache_pdo();
        if (!$pdo instanceof PDO) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT found, payload, fetched_at FROM lm_lookup_cache WHERE tenant_id = ? AND key_hash = ? AND kind = ?');
        $stmt->execute([flow_tenant_param(), flow_lm_cache_key($kind, $query), $kind]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    $found = (int) $row['found'] === 1;
    if (flow_lm_cache_now() - (int) $row['fetched_at'] > ($found ? FLOW_LM_CACHE_TTL_FOUND : FLOW_LM_CACHE_TTL_MISS)) {
        return null;
    }
    $data = json_decode((string) $row['payload'], true);

    return ['found' => $found, 'data' => is_array($data) ? $data : []];
}

/** @param array<string, mixed> $data */
function flow_lm_cache_put(string $kind, string $query, bool $found, array $data): void
{
    if (trim($query) === '' || !flow_lm_cache_enabled()) {
        return;
    }
    $payload = $found ? json_encode($data, JSON_UNESCAPED_UNICODE) : '';
    if (!is_string($payload) || strlen($payload) > FLOW_LM_CACHE_MAX_PAYLOAD) {
        return;
    }
    try {
        $pdo = flow_lm_cache_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        $key = flow_lm_cache_key($kind, $query);
        $del = $pdo->prepare('DELETE FROM lm_lookup_cache WHERE tenant_id = ? AND key_hash = ? AND kind = ?');
        $del->execute([flow_tenant_param(), $key, $kind]);
        $ins = $pdo->prepare('INSERT INTO lm_lookup_cache (tenant_id, key_hash, kind, found, payload, fetched_at) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([flow_tenant_param(), $key, $kind, $found ? 1 : 0, $payload, flow_lm_cache_now()]);
    } catch (Throwable) {
        // En parallell skrivning av samma nyckel eller saknad tabell får aldrig stoppa uppslaget.
    }
}

/** Antal nätfel hittills i requesten (timeout, HTTP-fel, stopp). Jämförs före och efter ett uppslag. */
function flow_lm_net_fail_count(): int
{
    return (int) ($GLOBALS['_FLOW_LM_NET_FAIL'] ?? 0);
}

function flow_lm_net_fail_note(): void
{
    $GLOBALS['_FLOW_LM_NET_FAIL'] = flow_lm_net_fail_count() + 1;
}

/** Antal besvarade fritextanrop hittills i requesten (sätts i flow_lm_free_exchange). */
function flow_lm_free_answered_count(): int
{
    return (int) ($GLOBALS['_FLOW_LM_FREE_ANSWERED'] ?? 0);
}

/**
 * Sant när uppslaget gick hela vägen: inget nätfel, ingen tidsstopp, inget Lantmäteri-fel. Bara då är en tom träff en riktig miss.
 * $callsBefore/$answeredBefore (_FLOW_LM_SEARCH_CALLS och fritextsvar före uppslaget): inget gjort nätanrop (tyst läge, blockerad sida,
 * budget slut, nyckel saknas) är aldrig en miss. Inskrivningsläget återställer SEARCH_CALLS för en tom träff, så ett besvarat
 * fritextanrop räknas också som gjort, och «Ingen registerenhet hittades.» är då en riktig miss.
 */
function flow_lm_cache_run_clean(int $failBefore, ?int $callsBefore = null, ?int $answeredBefore = null): bool
{
    $answered = $answeredBefore !== null && flow_lm_free_answered_count() > $answeredBefore;
    if ($callsBefore !== null && (int) ($GLOBALS['_FLOW_LM_SEARCH_CALLS'] ?? 0) <= $callsBefore && !$answered) {
        return false;
    }
    $error = trim((string) ($GLOBALS['_FLOW_LM_PAID_ERROR'] ?? ''));

    return flow_lm_net_fail_count() === $failBefore
        && empty($GLOBALS['_FLOW_LM_TIME_LOW_HIT'])
        && ($error === '' || ($answered && $error === 'Ingen registerenhet hittades.'));
}
