<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tenant_secrets.php';

/**
 * Fortnox-token i tenant_secrets ('fortnox_tokens', normaliserad store per konto: Hq, Branch).
 *
 * Läsning importerar aldrig filen: raden skrivs bara av secrets.migrate (mode=write) och av en lyckad refresh.
 * Finns raden (ok) gäller den, överlagrad med filsidan (tokens.json + tokens.rotated.json + minnet) bara där
 * filen är strikt nyare (expires_at), bär avvisningen av samma refresh, eller är en omkoppling (Laga,
 * rot/oauth_setup.php) skriven efter avvisningen. En gammal fil skriver alltså aldrig över en nyare rad.
 * Saknas raden, eller svarar inte SQL, nyckeln eller ext-sodium, läses filen som förut.
 * Filerna (tokens.json, tokens.rotated.json, markören, gamla sökvägar) är flows och gäller bara tenant 1. Andra kunder
 * får bara sin rad: ingen filreserv, ingen sammanslagning med filen, ingen skrivning i filerna. Utan rad: inte kopplat.
 *
 * Markören fortnox/tokens.in-sql (ingen hemlighet) skrivs när token ligger i SQL. Då vägrar refresh att
 * falla tillbaka till filen när SQL inte svarar: tokens.json har då ett gammalt refresh, och ett gammalt
 * refresh drar in hela Fortnox-kopplingen.
 */

const FLOW_FORTNOX_TOKENS_SECRET = 'fortnox_tokens';

function flow_fortnox_tokens_sql_marker_path(): string
{
    return dirname(flow_fortnox_tokens_canonical_path()) . '/tokens.in-sql';
}

function flow_fortnox_tokens_sql_marked(): bool
{
    return is_file(flow_fortnox_tokens_sql_marker_path());
}

function flow_fortnox_tokens_sql_mark(): bool
{
    $path = flow_fortnox_tokens_sql_marker_path();
    if (is_file($path)) {
        return true;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }

    return @file_put_contents($path, "Fortnox-token ligger i tenant_secrets. Ingen hemlighet i den här filen.\n", LOCK_EX) !== false;
}

/**
 * Raden i tenant_secrets. $fresh går förbi läsminnet (under låset). Isolationsläge: aldrig SQL.
 *
 * @return array{status: string, store: array<string, mixed>}
 */
function flow_fortnox_tokens_sql(bool $fresh = false): array
{
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return ['status' => 'unavailable', 'store' => []];
    }
    if ($fresh) {
        flow_secret_reopen_pdo();
    }
    $r = $fresh ? flow_secret_lookup(FLOW_FORTNOX_TOKENS_SECRET, false) : flow_secret_lookup_cached(FLOW_FORTNOX_TOKENS_SECRET);
    $store = $r['status'] === 'ok' && is_array($r['value']) ? flow_fortnox_tokens_normalize_store($r['value']) : [];
    if ($r['status'] === 'ok' && $fresh) {
        flow_secret_cache_reset(FLOW_FORTNOX_TOKENS_SECRET);
    }

    return ['status' => $r['status'], 'store' => $store];
}

function flow_fortnox_token_rejected(mixed $row): bool
{
    $refresh = flow_fortnox_token_refresh_value($row);
    $sha = is_array($row) ? (string) ($row['rejected_refresh_sha256'] ?? '') : '';

    return $refresh !== '' && $sha !== '' && hash_equals($sha, hash('sha256', $refresh));
}

/**
 * Filsidan över SQL-raden, konto för konto. Filen vinner bara när den är strikt nyare, när den bär avvisningen
 * av samma refresh, eller när den är en omkoppling skriven efter avvisningen ($fileMtime > rejected_at).
 *
 * @param array<string, mixed> $sql
 * @param array<string, mixed> $file
 * @return array<string, mixed>
 */
function flow_fortnox_tokens_merge_sql(array $sql, array $file, int $fileMtime): array
{
    $out = $sql;
    foreach ($file as $account => $row) {
        $refresh = flow_fortnox_token_refresh_value($row);
        if (!is_array($row) || $refresh === '') {
            continue;
        }
        $have = $out[$account] ?? null;
        $haveRefresh = flow_fortnox_token_refresh_value($have);
        if (!is_array($have) || $haveRefresh === '') {
            $out[$account] = $row;
            continue;
        }
        $newer = (int) ($row['expires_at'] ?? 0) > (int) ($have['expires_at'] ?? 0);
        $sameRejected = $refresh === $haveRefresh && flow_fortnox_token_rejected($row) && !flow_fortnox_token_rejected($have);
        $relinked = flow_fortnox_token_rejected($have) && $refresh !== $haveRefresh && !flow_fortnox_token_rejected($row)
            && $fileMtime > (int) ($have['rejected_at'] ?? PHP_INT_MAX);
        if ($newer || $sameRejected || $relinked) {
            $out[$account] = $row;
        }
    }

    return $out;
}

/** Senaste ändring av tokens.json eller tokens.rotated.json (0 när ingen finns). */
function flow_fortnox_tokens_file_mtime(): int
{
    $max = 0;
    foreach ([flow_fortnox_tokens_canonical_path(), flow_fortnox_tokens_rotated_path()] as $path) {
        clearstatcache(true, $path);
        if (is_file($path)) {
            $max = max($max, (int) @filemtime($path));
        }
    }

    return $max;
}

/** @return array<string, mixed> tokens.json + tokens.rotated.json + minnet, normaliserat. */
function flow_fortnox_tokens_file_store(): array
{
    return flow_fortnox_tokens_normalize_store(flow_fortnox_tokens_read_file(flow_fortnox_tokens_canonical_path()));
}

/**
 * @return array{sql: bool, status: string, store: array<string, mixed>}
 */
function flow_fortnox_tokens_state(bool $fresh = false): array
{
    $sql = flow_fortnox_tokens_sql($fresh);
    if (!flow_secret_file_fallback()) {
        return ['sql' => $sql['status'] === 'ok', 'status' => $sql['status'], 'store' => $sql['status'] === 'ok' ? $sql['store'] : []];
    }
    if ($sql['status'] !== 'ok') {
        return ['sql' => false, 'status' => $sql['status'], 'store' => flow_fortnox_tokens_file_store()];
    }

    return [
        'sql' => true,
        'status' => 'ok',
        'store' => flow_fortnox_tokens_merge_sql($sql['store'], flow_fortnox_tokens_file_store(), flow_fortnox_tokens_file_mtime()),
    ];
}

/** @return array<string, mixed> */
function flow_fortnox_tokens_load(bool $fresh = false): array
{
    return flow_fortnox_tokens_state($fresh)['store'];
}

/** Sant när token finns i SQL eller som fil (ersätter is_file(flow_fortnox_tokens_path())). Filen bara för tenant 1. */
function flow_fortnox_tokens_configured(): bool
{
    if (!flow_secret_file_fallback()) {
        return flow_fortnox_tokens_sql()['status'] === 'ok';
    }

    return flow_fortnox_tokens_sql()['status'] === 'ok' || is_file(flow_fortnox_tokens_path());
}

/**
 * Sparar efter refresh. SQL-läge: krypterat i tenant_secrets, tokens.rotated.json rensas. Misslyckas SQL efter att
 * Fortnox redan roterat skrivs tokens.rotated.json hållbart, så ett roterat refresh aldrig går förlorat.
 * Annars filen som förut. Andra kunder än tenant 1: bara raden, aldrig flows filer, markör eller minne.
 *
 * @param array<string, mixed> $store
 */
function flow_fortnox_tokens_save(bool $sql, array $store): bool
{
    if (!flow_secret_file_fallback()) {
        if (!$sql) {
            return false;
        }
        flow_secret_reopen_pdo();
        if (flow_secret_put(FLOW_FORTNOX_TOKENS_SECRET, $store)) {
            return true;
        }
        // shortcut: ingen filreserv för kund ≠ 1 (ett roterat refresh går förlorat och kunden kopplar om), egen per-kund-reserv när en kund 2 kör Fortnox live
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('fortnox', 'Fortnox-token kunde inte sparas i tenant_secrets (ingen filreserv för den här kunden)');
        }

        return false;
    }
    if (!$sql) {
        return flow_fortnox_tokens_write_durable(flow_fortnox_tokens_canonical_path(), $store);
    }
    $GLOBALS['_FLOW_FORTNOX_TOKENS_MEMORY'] = $store;
    flow_secret_reopen_pdo();
    if (flow_secret_put(FLOW_FORTNOX_TOKENS_SECRET, $store)) {
        $rotated = flow_fortnox_tokens_rotated_path();
        if (is_file($rotated)) {
            @unlink($rotated);
        }
        flow_fortnox_tokens_sql_mark();

        return true;
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('fortnox', 'Fortnox-token kunde inte sparas i tenant_secrets, sparas i tokens.rotated.json');
    }
    for ($try = 0; $try < 3; $try++) {
        if (flow_fortnox_tokens_write_file(flow_fortnox_tokens_rotated_path(), $store)) {
            return true;
        }
    }

    return false;
}
