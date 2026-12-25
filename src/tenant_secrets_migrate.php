<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tenant_secrets.php';
require_once __DIR__ . '/fortnox_tokens.php';

/**
 * secrets.migrate: flyttar m365, m365_token och fortnox_tokens från fil till tenant_secrets (krypterat).
 *
 * mode=dry och mode=check läser bara: ingen tabell, ingen huvudnyckel, inga rader, inga filer.
 * check är dry plus ok=false när write skulle stoppas. mode=write skapar tabell och nyckel (om schema_ddl
 * tillåter) och importerar. Källfilerna raderas eller flyttas aldrig: de ligger kvar som reserv.
 * Svaret har bara metadata (status, bool, antal), aldrig värden, nycklar eller sökvägar.
 * Filerna är flows: bara tenant 1 får migrera. Andra kunder avvisas (not_tenant_1, 409) utan att filer läses eller SQL rörs.
 */

/** Avvisning för andra kunder än tenant 1, annars null. @return array<string, mixed>|null */
function flow_secrets_migrate_tenant_refusal(string $mode): ?array
{
    return flow_secret_file_fallback() ? null : ['ok' => false, 'mode' => $mode, 'reason_code' => 'not_tenant_1', 'status' => 409];
}

/** @return array<string, mixed> */
function flow_secrets_migrate_dispatch(array $input): array
{
    $mode = strtolower(trim((string) ($input['mode'] ?? 'dry')));
    if (!in_array($mode, ['dry', 'check', 'write'], true)) {
        return ['ok' => false, 'error' => 'mode ska vara dry, check eller write.', 'status' => 400];
    }
    $step = strtolower(trim(is_string($input['step'] ?? null) ? $input['step'] : ''));
    if (str_starts_with($step, 'spiris_')) {
        // Spiris-status och rökprov (docs/spiris.md): egen väg, rör inga flow-filer eller andra hemligheter.
        require_once __DIR__ . '/spiris_smoke.php';

        return flow_spiris_hook_dispatch($step, $mode);
    }
    $refused = flow_secrets_migrate_tenant_refusal($mode);
    if ($refused !== null) {
        return $refused;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return ['ok' => false, 'mode' => $mode, 'reason_code' => 'isolation', 'status' => 409];
    }
    if ($mode !== 'write') {
        return flow_secrets_migrate_report($mode);
    }
    $prev = $GLOBALS['_FLOW_SCHEMA_DDL'] ?? null;
    $GLOBALS['_FLOW_SCHEMA_DDL'] = true;
    try {
        return flow_secrets_migrate_write();
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_SCHEMA_DDL']);
        } else {
            $GLOBALS['_FLOW_SCHEMA_DDL'] = $prev;
        }
    }
}

function flow_secrets_migrate_m365_path(string $name): string
{
    if (!function_exists('flow_graph_secret_path')) {
        require_once __DIR__ . '/inkorg_graph.php';
    }

    return flow_graph_secret_path($name);
}

/** @return array<string, mixed>|null filens innehåll när det är ett giltigt värde, annars null. */
function flow_secrets_migrate_file(string $name): ?array
{
    $path = flow_secrets_migrate_m365_path($name === 'm365' ? 'm365.json' : 'm365-token.json');
    clearstatcache(true, $path);
    if (!is_file($path)) {
        return null;
    }
    $raw = json_decode((string) @file_get_contents($path), true);
    if (!is_array($raw)) {
        return null;
    }
    unset($raw[FLOW_SECRET_FILE_FP]);
    $need = $name === 'm365' ? ['tenant_id', 'client_id', 'client_secret'] : ['access_token'];
    foreach ($need as $k) {
        if (trim((string) ($raw[$k] ?? '')) === '') {
            return null;
        }
    }

    return $raw;
}

/** Filsidan för Fortnox: tokens.json + tokens.rotated.json + minnet, och gamla sökvägar för konton som saknas. Skriver inget. */
function flow_secrets_migrate_fortnox_file(): array
{
    $store = flow_fortnox_tokens_file_store();
    foreach (flow_fortnox_tokens_legacy_paths() as $legacy) {
        if (!is_file($legacy)) {
            continue;
        }
        foreach (flow_fortnox_tokens_normalize_store(flow_fortnox_tokens_read_file($legacy)) as $account => $row) {
            if (flow_fortnox_token_refresh_value($store[$account] ?? null) === '' && flow_fortnox_token_refresh_value($row) !== '') {
                $store[$account] = $row;
            }
        }
    }

    return $store;
}

function flow_secrets_migrate_fortnox_files_exist(): bool
{
    foreach (array_merge([flow_fortnox_tokens_canonical_path(), flow_fortnox_tokens_rotated_path()], flow_fortnox_tokens_legacy_paths()) as $path) {
        if (is_file($path)) {
            return true;
        }
    }

    return false;
}

/**
 * Åtgärd för en hemlighet utifrån SQL-status och filen.
 *
 * @param array<string, bool> $probe
 */
function flow_secrets_migrate_action(string $sqlStatus, bool $source, array $probe): string
{
    if ($sqlStatus === 'ok') {
        return 'already_in_sql';
    }
    if ($sqlStatus === 'error') {
        return 'sql_error';
    }
    if (!$source) {
        return 'missing_source';
    }
    if (!$probe['sodium']) {
        return 'no_sodium';
    }
    if (!$probe['sql']) {
        return 'sql_unavailable';
    }
    if (!$probe['table_exists'] && !flow_schema_ddl_allowed()) {
        return 'needs_schema_ddl';
    }
    if ($probe['has_rows'] && !$probe['master_key_valid']) {
        return 'needs_master_key';
    }

    return 'would_import';
}

/** @return array<string, mixed> */
function flow_secrets_migrate_report(string $mode): array
{
    $refused = flow_secrets_migrate_tenant_refusal($mode);
    if ($refused !== null) {
        return $refused;
    }
    $probe = flow_secret_probe();
    // Utan tabell svarar uppslaget unavailable utan att skapa något (ddl=false).
    $status = static fn (string $name): string => $probe['table_exists'] ? flow_secret_lookup($name, false)['status'] : ($probe['sql'] ? 'missing' : 'unavailable');
    $secrets = [];

    $m365File = flow_secrets_migrate_file('m365');
    $m365Status = $status('m365');
    $secrets['m365'] = [
        'sql_status' => $m365Status,
        'file_exists' => is_file(flow_secrets_migrate_m365_path('m365.json')),
        'file_valid' => $m365File !== null,
        'action' => flow_secrets_migrate_action($m365Status, $m365File !== null, $probe),
    ];
    $tokFile = flow_secrets_migrate_file('m365_token');
    $tokStatus = $status('m365_token');
    $secrets['m365_token'] = [
        'sql_status' => $tokStatus,
        'file_exists' => is_file(flow_secrets_migrate_m365_path('m365-token.json')),
        'file_valid' => $tokFile !== null,
        'action' => flow_secrets_migrate_action($tokStatus, $tokFile !== null, $probe),
    ];

    $fnFile = flow_secrets_migrate_fortnox_file();
    $fnStatus = $status(FLOW_FORTNOX_TOKENS_SECRET);
    $fnSource = flow_fortnox_tokens_present($fnFile) !== [];
    $fnAction = flow_secrets_migrate_action($fnStatus, $fnSource, $probe);
    $fnSqlAccounts = 0;
    if ($fnStatus === 'ok') {
        $sqlStore = flow_fortnox_tokens_normalize_store(flow_secret_lookup(FLOW_FORTNOX_TOKENS_SECRET, false)['value'] ?? []);
        $fnSqlAccounts = count(flow_fortnox_tokens_present($sqlStore));
        $merged = flow_fortnox_tokens_merge_sql($sqlStore, $fnFile, flow_fortnox_tokens_file_mtime());
        if ($merged != $sqlStore) {
            $fnAction = 'file_newer';
        } elseif ($fnSource && flow_fortnox_tokens_merge_sql($fnFile, $sqlStore, 0) != $fnFile) {
            $fnAction = 'sql_newer';
        }
    }
    $secrets['fortnox_tokens'] = [
        'sql_status' => $fnStatus,
        'file_exists' => flow_secrets_migrate_fortnox_files_exist(),
        'file_accounts' => count(flow_fortnox_tokens_present($fnFile)),
        'sql_accounts' => $fnSqlAccounts,
        'sql_marker' => flow_fortnox_tokens_sql_marked(),
        'action' => $fnAction,
    ];

    // Bara lässtatus: SMS importeras av sin egen läsning (#224, #267).
    $secrets['suresms'] = ['sql_status' => $status('suresms'), 'file_exists' => is_file(flow_suresms_path())];

    $blocked = false;
    foreach (['m365', 'm365_token', 'fortnox_tokens'] as $name) {
        if (in_array($secrets[$name]['action'], ['sql_error', 'no_sodium', 'sql_unavailable', 'needs_schema_ddl', 'needs_master_key'], true)) {
            $blocked = true;
        }
    }

    return [
        'ok' => $mode === 'check' ? !$blocked : true,
        'mode' => $mode,
        'dry' => true,
        'written' => false,
        'blocked' => $blocked,
        'sodium' => $probe['sodium'],
        'schema_ddl' => flow_schema_ddl_allowed(),
        'table_exists' => $probe['table_exists'],
        'master_key_exists' => $probe['master_key_exists'],
        'secrets' => $secrets,
    ];
}

/** @return array<string, mixed> */
function flow_secrets_migrate_write(): array
{
    $refused = flow_secrets_migrate_tenant_refusal('write');
    if ($refused !== null) {
        return $refused;
    }
    $out = ['ok' => false, 'mode' => 'write', 'dry' => false, 'written' => false];
    $probe = flow_secret_probe();
    $out['sodium'] = $probe['sodium'];
    $out['schema_ddl'] = flow_schema_ddl_allowed();
    if (!$probe['sodium']) {
        return $out + ['reason_code' => 'no_sodium'];
    }
    if ($probe['has_rows'] && !$probe['master_key_valid']) {
        return $out + ['reason_code' => 'needs_master_key'];
    }
    // schema_ddl av sväljer «no such table»: tabellen måste finnas enligt katalogen efter försöket att skapa den.
    if (flow_secret_repo(true) === null || !flow_secret_probe()['table_exists']) {
        return $out + ['reason_code' => $probe['sql'] ? 'needs_schema_ddl' : 'sql_unavailable'];
    }
    $out['table_exists'] = true;
    $failed = false;
    $wrote = false;
    $secrets = [];

    foreach (['m365', 'm365_token'] as $name) {
        $file = flow_secrets_migrate_file($name);
        $before = flow_secret_lookup($name)['status'];
        $row = ['sql_status' => $before, 'file_valid' => $file !== null, 'action' => flow_secrets_migrate_action($before, $file !== null, flow_secret_probe()), 'written' => false];
        // Token-cachen hör till m365-nycklarna: den importeras bara när m365 ligger i SQL.
        $allowed = $name === 'm365' || flow_secret_lookup('m365')['status'] === 'ok';
        if ($row['action'] === 'would_import' && $allowed && $file !== null) {
            $row['written'] = flow_secret_put($name, $file);
            $row['verified'] = $row['written'] && flow_secret_lookup($name)['value'] == $file;
            $row['action'] = $row['written'] ? 'imported' : 'write_failed';
            $failed = $failed || !$row['verified'];
            $wrote = $wrote || $row['written'];
        } elseif ($row['action'] === 'would_import') {
            $row['action'] = 'skipped';
        } elseif ($name === 'm365' && !in_array($row['action'], ['already_in_sql', 'missing_source'], true)) {
            $failed = true;
        }
        $secrets[$name] = $row;
    }

    $secrets['fortnox_tokens'] = flow_fortnox_tokens_with_lock(static function (): array {
        $file = flow_secrets_migrate_fortnox_file();
        $sql = flow_fortnox_tokens_sql(true);
        $row = ['sql_status' => $sql['status'], 'file_accounts' => count(flow_fortnox_tokens_present($file)), 'written' => false];
        $target = null;
        if ($sql['status'] === 'ok') {
            // Filen vinner bara där den är strikt nyare eller en omkoppling (Laga) efter avvisning.
            $merged = flow_fortnox_tokens_merge_sql($sql['store'], $file, flow_fortnox_tokens_file_mtime());
            $row['action'] = $merged != $sql['store'] ? 'file_newer' : 'already_in_sql';
            $target = $merged != $sql['store'] ? $merged : null;
        } elseif ($sql['status'] === 'missing') {
            $row['action'] = flow_fortnox_tokens_present($file) === [] ? 'missing_source' : 'would_import';
            $target = $row['action'] === 'would_import' ? $file : null;
        } else {
            $row['action'] = $sql['status'] === 'error' ? 'sql_error' : 'sql_unavailable';
        }
        if ($target !== null) {
            $row['written'] = flow_secret_put(FLOW_FORTNOX_TOKENS_SECRET, $target);
            $check = flow_fortnox_tokens_sql(true);
            $row['verified'] = $row['written'] && $check['status'] === 'ok' && $check['store'] == flow_fortnox_tokens_normalize_store($target);
            $row['action'] = $row['written'] ? 'imported' : 'write_failed';
            if ($row['verified']) {
                $GLOBALS['_FLOW_FORTNOX_TOKENS_MEMORY'] = $target;
            }
        }
        $inSql = flow_fortnox_tokens_sql(true)['status'] === 'ok';
        // Markören (ingen hemlighet) gör att refresh aldrig faller tillbaka till ett gammalt refresh i tokens.json.
        $row['sql_marker'] = $inSql ? flow_fortnox_tokens_sql_mark() : flow_fortnox_tokens_sql_marked();
        $row['sql_accounts'] = $inSql ? count(flow_fortnox_tokens_present(flow_fortnox_tokens_sql(true)['store'])) : 0;

        return $row;
    });
    $fn = $secrets['fortnox_tokens'];
    $wrote = $wrote || !empty($fn['written']);
    $inSql = in_array($fn['action'], ['imported', 'already_in_sql'], true);
    if (in_array($fn['action'], ['imported', 'write_failed', 'sql_error', 'sql_unavailable'], true) && empty($fn['verified'])) {
        $failed = true;
    }
    if ($inSql && empty($fn['sql_marker'])) {
        $failed = true;
    }

    $out['ok'] = !$failed;
    $out['written'] = $wrote;
    $out['master_key_exists'] = is_file(flow_secret_master_key_path());
    $out['secrets'] = $secrets;

    return $out;
}
