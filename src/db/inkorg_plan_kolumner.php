<?php

declare(strict_types=1);

/**
 * Vyplanens kolumner på inkorg_list: plan_type, plan_park, plan_closed och plan_flags (VIRTUAL, genererade).
 * Samma värden som de JSON-uttryck som viewPlanWhere läste för varje rad (InboxRepository::viewTypeExpr m.fl.).
 * Databasen räknar värdet ur row_json vid varje läsning och skrivning, så det finns ingen backfill: befintliga rader
 * och nya skrivningar är alltid i synk. Laddas av src/db.php efter inkorg_kolumner.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

const FLOW_INKORG_PLAN_COLS_FLAG = 'inkorg_list_plan_cols_v1';

/** Täckande index: räkningen kan läsas ur indexet utan att röra row_json. */
const FLOW_INKORG_PLAN_COLS_INDEX = 'inkorg_list_plan_cover';

/** @return list<string> */
function flow_inkorg_plan_col_names(): array
{
    return ['plan_type', 'plan_park', 'plan_closed', 'plan_flags'];
}

/**
 * Uttrycken. Samma semantik som jsonScalar i InboxRepository: COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(doc, path)), 'null'), '').
 * plan_flags är en summa av bitar (1 service i tags, 2 service i manual_tags, 4 skrap i tags, 8 needs_review, 16 status_source
 * manual/helpscout). SQLite tillåter inte json_each i genererade kolumner, därför instr där: det är bara testharnessen.
 *
 * @return array<string, string>
 */
function flow_inkorg_plan_col_exprs(string $driver): array
{
    $my = $driver === 'mysql';
    $doc = $my ? "IF(JSON_VALID(row_json), row_json, '{}')" : "CASE WHEN json_valid(row_json) THEN row_json ELSE '{}' END";
    $raw = static fn (string $path): string => $my
        ? "JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '" . $path . "'))"
        : "json_extract(" . $doc . ", '" . $path . "')";
    $text = static fn (string $path): string => "COALESCE(NULLIF(" . $raw($path) . ", 'null'), '')";
    $flag = static fn (string $cond, int $bit): string => $my
        ? 'IF(' . $cond . ', ' . $bit . ', 0)'
        : 'CASE WHEN ' . $cond . ' THEN ' . $bit . ' ELSE 0 END';
    // Samma som viewTagSql/viewReviewSql. Värdet är en konstant i koden, aldrig indata.
    $tag = static function (string $path, string $value) use ($my, $doc): string {
        if ($my) {
            return "JSON_CONTAINS(COALESCE(JSON_EXTRACT(" . $doc . ", '" . $path . "'), JSON_ARRAY()), JSON_QUOTE('" . $value . "'))";
        }
        $quoted = '"' . $value . '"';

        return "(instr(COALESCE(json_extract(" . $doc . ", '" . $path . "'), ''), '" . $quoted . "') > 0 OR json_extract(" . $doc . ", '" . $path . "') = '" . $value . "')";
    };
    $review = $my
        ? "JSON_EXTRACT(" . $doc . ", '$.needs_review') IN (true, 1, '1', 'true') OR JSON_EXTRACT(" . $doc . ", '$.labels.needs_review') IN (true, 1, '1', 'true')"
        : "json_extract(" . $doc . ", '$.needs_review') IN (1, '1', 'true') OR json_extract(" . $doc . ", '$.labels.needs_review') IN (1, '1', 'true')";

    $type = 'CASE WHEN ' . $text('$.labels.type') . " <> '' THEN " . $text('$.labels.type') . ' ELSE ' . $text('$.list_type') . ' END';
    $park = 'CASE WHEN ' . $text('$.park_until') . " <> '' THEN " . $text('$.park_until') . ' ELSE ' . $text('$.waiting_until') . ' END';
    $closedPaths = ['$.closed_at', '$.closedAt', '$.hs_closed_at', '$.meta.closed_at', '$.meta.closedAt', '$.meta.hs_closed_at'];
    $allEmpty = implode(' AND ', array_map(static fn (string $p): string => $text($p) . " = ''", $closedPaths));
    $anyMarker = implode(' OR ', array_map(static fn (string $p): string => 'TRIM(' . $text($p) . ") <> ''", $closedPaths));
    $flags = [
        $flag($tag('$.tags', 'service'), 1),
        $flag($tag('$.manual_tags', 'service'), 2),
        $flag($tag('$.tags', 'skrap'), 4),
        $flag('(' . $review . ')', 8),
        $flag($text('$.status_source') . " IN ('manual', 'helpscout')", 16),
    ];

    return [
        'plan_type' => $my ? 'LEFT(' . $type . ', 64)' : $type,
        'plan_park' => $my ? 'LEFT(' . $park . ', 40)' : $park,
        'plan_closed' => 'CASE WHEN (' . $allEmpty . ') THEN 0 WHEN (' . $anyMarker . ') THEN 2 ELSE 1 END',
        'plan_flags' => implode(' + ', $flags),
    ];
}

/**
 * Typer och kollation. Binär kollation i MySQL: JSON_UNQUOTE är utf8mb4_bin, och som i viewTypeExpr ska å/ä/ö och versaler
 * inte vikas ihop (tabellen är utf8mb4_unicode_ci). Samma sak för plan_park.
 *
 * @return array<string, string> kolumn => definition
 */
function flow_inkorg_plan_col_defs(string $driver): array
{
    $e = flow_inkorg_plan_col_exprs($driver);
    if ($driver === 'mysql') {
        $bin = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';

        return [
            'plan_type' => 'VARCHAR(64) ' . $bin . ' GENERATED ALWAYS AS (' . $e['plan_type'] . ') VIRTUAL',
            'plan_park' => 'VARCHAR(40) ' . $bin . ' GENERATED ALWAYS AS (' . $e['plan_park'] . ') VIRTUAL',
            'plan_closed' => 'TINYINT(1) GENERATED ALWAYS AS (' . $e['plan_closed'] . ') VIRTUAL',
            'plan_flags' => 'TINYINT(3) GENERATED ALWAYS AS (' . $e['plan_flags'] . ') VIRTUAL',
        ];
    }

    return [
        'plan_type' => 'TEXT GENERATED ALWAYS AS (' . $e['plan_type'] . ') VIRTUAL',
        'plan_park' => 'TEXT GENERATED ALWAYS AS (' . $e['plan_park'] . ') VIRTUAL',
        'plan_closed' => 'INTEGER GENERATED ALWAYS AS (' . $e['plan_closed'] . ') VIRTUAL',
        'plan_flags' => 'INTEGER GENERATED ALWAYS AS (' . $e['plan_flags'] . ') VIRTUAL',
    ];
}

/** Alla fyra kolumnerna och täckande indexet finns. */
function flow_inkorg_list_plan_cols_present(PDO $pdo, string $driver): bool
{
    $names = flow_inkorg_plan_col_names();
    if (count(array_intersect($names, flow_inkorg_list_json_col_existing($pdo, $driver, $names))) !== count($names)) {
        return false;
    }

    return in_array(FLOW_INKORG_PLAN_COLS_INDEX, flow_existing_index_names($pdo, 'inkorg_list', $driver), true);
}

function flow_inkorg_plan_cols_cache_key(PDO $pdo): string
{
    return 'flow_ix_plan_cols_v1_' . flow_inkorg_cache_scope($pdo);
}

function flow_inkorg_list_plan_cols_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_plan_cols');
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_plan_cols_cache_key($pdo), $ready ? 1 : 0, 300);
    }
}

function flow_inkorg_list_plan_cols_forget(?PDO $pdo = null): void
{
    $bag = flow_pdo_cache('inkorg_plan_cols', $pdo === null);
    if ($pdo instanceof PDO) {
        unset($bag[$pdo]);
    }
    if ($pdo instanceof PDO && function_exists('apcu_store')) {
        apcu_store(flow_inkorg_plan_cols_cache_key($pdo), 0, 300);
    }
}

/** Flaggan är ok och (utanför sidvisning) kolumnerna och indexet finns. Cachad per anslutning. */
function flow_inkorg_list_plan_cols_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_plan_cols');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    if (!$refresh && function_exists('apcu_fetch')) {
        $hit = apcu_fetch(flow_inkorg_plan_cols_cache_key($pdo), $ok);
        if (!empty($ok)) {
            $bag[$pdo] = (bool) $hit;

            return (bool) $hit;
        }
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    try {
        $ready = flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_PLAN_COLS_FLAG))
            && (!flow_schema_probe_allowed() || flow_inkorg_list_plan_cols_present($pdo, $driver));
    } catch (Throwable) {
        $ready = false;
    }
    flow_inkorg_list_plan_cols_force_cache($pdo, $ready);

    return $ready;
}

/**
 * Additiv migrering: fyra genererade kolumner på inkorg_list plus täckande index. Bara ADD COLUMN och ADD INDEX, ingen
 * UPDATE eller backfill (värdena räknas ur row_json). Kräver de genererade kolumnerna från flow_ensure_inkorg_list_gen_cols
 * (list_open, status, assignee, deleted, hs_import). Saknas de gör migreringen inget och flaggan sätts till fail:needs_gen_cols.
 * Körs av migreringssteget, aldrig av en sidvisning. Idempotent. Läsvägen använder kolumnerna bara när flaggan är ok.
 */
function flow_ensure_inkorg_list_plan_cols(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_INKORG_PLAN_COLS_FLAG;
    if (!flow_inkorg_list_gen_cols_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:needs_gen_cols');
        flow_inkorg_list_plan_cols_force_cache($pdo, false);

        return;
    }
    $my = $driver === 'mysql';
    $lock = 'inkorg_list_plan_cols';
    $locked = false;
    $prevWait = null;
    try {
        if ($my) {
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                return; // en annan körning migrerar; prövas vid nästa deploy/tick
            }
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
        }
        $have = flow_inkorg_list_json_col_existing($pdo, $driver, flow_inkorg_plan_col_names());
        $adds = [];
        foreach (flow_inkorg_plan_col_defs($driver) as $name => $def) {
            if (!in_array($name, $have, true)) {
                $adds[$name] = $name . ' ' . $def;
            }
        }
        if ($adds !== []) {
            if ($my) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_list ADD COLUMN ' . implode(', ADD COLUMN ', $adds));
            } else {
                foreach ($adds as $add) {
                    $alter = 'ALTER TABLE inkorg_list ADD COLUMN ' . $add; // namn och definition ur kod
                    $pdo->exec($alter);
                }
            }
        }
        if (!in_array(FLOW_INKORG_PLAN_COLS_INDEX, flow_existing_index_names($pdo, 'inkorg_list', $driver), true)) {
            $cols = 'tenant_id, company, list_status, list_open, status, assignee, deleted, hs_import, plan_type, plan_park, plan_closed, plan_flags';
            if ($my) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_list ADD INDEX ' . FLOW_INKORG_PLAN_COLS_INDEX . ' (' . $cols . ')');
            } else {
                flow_list_index_create($pdo, flow_create_index_sql($driver, FLOW_INKORG_PLAN_COLS_INDEX, 'inkorg_list (' . $cols . ')'));
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'inkorg_list plan cols, felkod ' . $code); // bara kod, ingen SQL-text
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_list_plan_cols_force_cache($pdo, false);

        return; // fallback: vyplanen läser JSON tills kolumnerna finns; ett fel här ska inte stoppa driftsättningen
    } finally {
        if ($prevWait !== null) {
            try {
                $restore = 'SET SESSION lock_wait_timeout = ' . $prevWait; // heltal ur @@SESSION
                $pdo->exec($restore);
            } catch (Throwable) {
            }
        }
        if ($locked) {
            flow_db_release_lock($pdo, $lock);
        }
    }
    if (!flow_inkorg_list_plan_cols_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_list_plan_cols_force_cache($pdo, false);

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
    flow_inkorg_list_plan_cols_force_cache($pdo, true);
}

/* ---- v2: offertkolumner (CLA-127 agg6). Egen flagga; planerna använder dem bara när v2 är redo, annars gamla JSON-predikatet. ---- */

const FLOW_INKORG_PLAN_OFFER_FLAG = 'inkorg_list_plan_cols_v2';
const FLOW_INKORG_PLAN_OFFER_INDEX = 'inkorg_list_plan_cover2';

/** @return list<string> */
function flow_inkorg_plan_offer_col_names(): array
{
    return ['plan_offer_l', 'plan_offer_o', 'plan_tagtxt'];
}

/**
 * plan_offer_l = LOWER($.labels.offer), plan_offer_o = LOWER($.offer) (som viewOfferSql), plan_tagtxt = $.tags som text.
 * Tagtexten är bara ett förfilter (ett överskott): träff i texten följs av det exakta JSON-testet, och en text som nått
 * längdgränsen räknas alltid som möjlig träff. Därför blir talen exakt desamma som med JSON-predikatet.
 *
 * @return array<string, string> kolumn => definition
 */
function flow_inkorg_plan_offer_col_defs(string $driver): array
{
    $my = $driver === 'mysql';
    $doc = $my ? "IF(JSON_VALID(row_json), row_json, '{}')" : "CASE WHEN json_valid(row_json) THEN row_json ELSE '{}' END";
    $text = static fn (string $path): string => $my
        ? "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(" . $doc . ", '" . $path . "')), 'null'), '')"
        : "COALESCE(NULLIF(json_extract(" . $doc . ", '" . $path . "'), 'null'), '')";
    if ($my) {
        $bin = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin';
        $tags = "LEFT(COALESCE(CAST(JSON_EXTRACT(" . $doc . ", '$.tags') AS CHAR), ''), " . FLOW_INKORG_PLAN_TAGTXT_LEN . ')';

        return [
            'plan_offer_l' => 'VARCHAR(48) ' . $bin . ' GENERATED ALWAYS AS (LEFT(LOWER(' . $text('$.labels.offer') . '), 48)) VIRTUAL',
            'plan_offer_o' => 'VARCHAR(48) ' . $bin . ' GENERATED ALWAYS AS (LEFT(LOWER(' . $text('$.offer') . '), 48)) VIRTUAL',
            'plan_tagtxt' => 'VARCHAR(' . FLOW_INKORG_PLAN_TAGTXT_LEN . ') ' . $bin . ' GENERATED ALWAYS AS (' . $tags . ') VIRTUAL',
        ];
    }

    return [
        'plan_offer_l' => 'TEXT GENERATED ALWAYS AS (LOWER(' . $text('$.labels.offer') . ')) VIRTUAL',
        'plan_offer_o' => 'TEXT GENERATED ALWAYS AS (LOWER(' . $text('$.offer') . ')) VIRTUAL',
        'plan_tagtxt' => 'TEXT GENERATED ALWAYS AS (substr(COALESCE(CAST(json_extract(' . $doc . ", '\$.tags') AS TEXT), ''), 1, " . FLOW_INKORG_PLAN_TAGTXT_LEN . ')) VIRTUAL',
    ];
}

const FLOW_INKORG_PLAN_TAGTXT_LEN = 120;

function flow_inkorg_plan_offer_cols_present(PDO $pdo, string $driver): bool
{
    $names = flow_inkorg_plan_offer_col_names();
    if (count(array_intersect($names, flow_inkorg_list_json_col_existing($pdo, $driver, $names))) !== count($names)) {
        return false;
    }

    return in_array(FLOW_INKORG_PLAN_OFFER_INDEX, flow_existing_index_names($pdo, 'inkorg_list', $driver), true);
}

function flow_inkorg_plan_offer_cache_key(PDO $pdo): string
{
    return 'flow_ix_plan_cols_v2_' . flow_inkorg_cache_scope($pdo);
}

function flow_inkorg_list_plan_offer_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_plan_offer_cols');
    $bag[$pdo] = $ready;
    if (function_exists('apcu_store')) {
        apcu_store(flow_inkorg_plan_offer_cache_key($pdo), $ready ? 1 : 0, 300);
    }
}

function flow_inkorg_list_plan_offer_forget(?PDO $pdo = null): void
{
    $bag = flow_pdo_cache('inkorg_plan_offer_cols', $pdo === null);
    if ($pdo instanceof PDO) {
        unset($bag[$pdo]);
        if (function_exists('apcu_store')) {
            apcu_store(flow_inkorg_plan_offer_cache_key($pdo), 0, 300);
        }
    }
}

/** v2-flaggan är ok (och utanför sidvisning finns kolumnerna och indexet). Sätts flaggan till 0 går planerna på gamla JSON-vägen. */
function flow_inkorg_list_plan_offer_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_plan_offer_cols');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    if (!$refresh && function_exists('apcu_fetch')) {
        $hit = apcu_fetch(flow_inkorg_plan_offer_cache_key($pdo), $ok);
        if (!empty($ok)) {
            $bag[$pdo] = (bool) $hit;

            return (bool) $hit;
        }
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    try {
        $ready = flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_PLAN_OFFER_FLAG))
            && (!flow_schema_probe_allowed() || flow_inkorg_plan_offer_cols_present($pdo, $driver));
    } catch (Throwable) {
        $ready = false;
    }
    flow_inkorg_list_plan_offer_force_cache($pdo, $ready);

    return $ready;
}

/**
 * Additiv migrering v2: tre genererade kolumner och ett täckande index (v1-indexets kolumner plus de tre). Bara ADD COLUMN
 * och ADD INDEX, ingen backfill. Kräver v1 (flaggan ok). Idempotent. Körs av migreringssteget, aldrig av en sidvisning.
 * Misslyckas något sätts flaggan till fail:* och planerna går på JSON-vägen.
 */
function flow_ensure_inkorg_list_plan_offer_cols(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_INKORG_PLAN_OFFER_FLAG;
    if (!flow_inkorg_list_plan_cols_ready($pdo, $driver, true)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:needs_plan_cols');
        flow_inkorg_list_plan_offer_force_cache($pdo, false);

        return;
    }
    $my = $driver === 'mysql';
    $lock = 'inkorg_list_plan_offer_cols';
    $locked = false;
    $prevWait = null;
    try {
        if ($my) {
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                return;
            }
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
        }
        $have = flow_inkorg_list_json_col_existing($pdo, $driver, flow_inkorg_plan_offer_col_names());
        $adds = [];
        foreach (flow_inkorg_plan_offer_col_defs($driver) as $name => $def) {
            if (!in_array($name, $have, true)) {
                $adds[$name] = $name . ' ' . $def;
            }
        }
        if ($adds !== []) {
            if ($my) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_list ADD COLUMN ' . implode(', ADD COLUMN ', $adds));
            } else {
                foreach ($adds as $add) {
                    $alter = 'ALTER TABLE inkorg_list ADD COLUMN ' . $add; // namn och definition ur kod
                    $pdo->exec($alter);
                }
            }
        }
        if (!in_array(FLOW_INKORG_PLAN_OFFER_INDEX, flow_existing_index_names($pdo, 'inkorg_list', $driver), true)) {
            $cols = 'tenant_id, company, list_status, list_open, status, assignee, deleted, hs_import, plan_type, plan_park, plan_closed, plan_flags, '
                . implode(', ', flow_inkorg_plan_offer_col_names());
            if ($my) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_list ADD INDEX ' . FLOW_INKORG_PLAN_OFFER_INDEX . ' (' . $cols . ')');
            } else {
                flow_list_index_create($pdo, flow_create_index_sql($driver, FLOW_INKORG_PLAN_OFFER_INDEX, 'inkorg_list (' . $cols . ')'));
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'inkorg_list plan offer cols, felkod ' . $code);
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_list_plan_offer_force_cache($pdo, false);

        return;
    } finally {
        if ($prevWait !== null) {
            try {
                $restore = 'SET SESSION lock_wait_timeout = ' . $prevWait;
                $pdo->exec($restore);
            } catch (Throwable) {
            }
        }
        if ($locked) {
            flow_db_release_lock($pdo, $lock);
        }
    }
    if (!flow_inkorg_plan_offer_cols_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_list_plan_offer_force_cache($pdo, false);

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
    flow_inkorg_list_plan_offer_force_cache($pdo, true);
}
