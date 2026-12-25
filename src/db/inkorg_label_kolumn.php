<?php

declare(strict_types=1);

/**
 * labels_type på inkorg_messages (VIRTUAL, genererad): samma värde som klassningens predikat
 * COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.labels.type')), '') (nyLeadThreadIds, unclassifiedRows). 'null' som text
 * och versaler bevaras som förut (binär kollation). Ogiltig JSON ger '' (läses som '{}'). Ingen backfill: databasen räknar
 * värdet ur row_json. Egen flagga; läsvägen använder kolumnen bara när flaggan är ok, annars gamla JSON-predikatet.
 * Laddas av src/db.php efter inkorg_plan_kolumner.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

const FLOW_INKORG_LABEL_COL_FLAG = 'inkorg_label_col_v1';

const FLOW_INKORG_LABEL_COL_IDX_UPDATED = 'inkorg_messages_label_updated';

const FLOW_INKORG_LABEL_COL_IDX_RECEIVED = 'inkorg_messages_label_received';

/** @return array<string, string> indexnamn => kolumner */
function flow_inkorg_label_col_indexes(): array
{
    return [
        FLOW_INKORG_LABEL_COL_IDX_UPDATED => 'tenant_id, is_note, labels_type, updated_at',
        FLOW_INKORG_LABEL_COL_IDX_RECEIVED => 'tenant_id, is_note, labels_type, received_at',
    ];
}

function flow_inkorg_label_col_def(string $driver): string
{
    if ($driver === 'mysql') {
        $doc = "IF(JSON_VALID(row_json), row_json, '{}')";

        return 'VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (LEFT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT('
            . $doc . ", '\$.labels.type')), ''), 40)) VIRTUAL";
    }
    $doc = 'CASE WHEN json_valid(row_json) THEN row_json ELSE \'{}\' END';

    return "TEXT GENERATED ALWAYS AS (COALESCE(json_extract(" . $doc . ", '\$.labels.type'), '')) VIRTUAL";
}

function flow_inkorg_label_col_present(PDO $pdo, string $driver): bool
{
    if (!in_array('labels_type', flow_inkorg_table_cols_existing($pdo, $driver, 'inkorg_messages', ['labels_type']), true)) {
        return false;
    }
    $have = flow_existing_index_names($pdo, 'inkorg_messages', $driver);

    return array_diff(array_keys(flow_inkorg_label_col_indexes()), $have) === [];
}

function flow_inkorg_label_col_force_cache(PDO $pdo, bool $ready): void
{
    $bag = flow_pdo_cache('inkorg_label_col');
    $bag[$pdo] = $ready;
}

/** Flaggan är ok och (utanför sidvisning) kolumnen och indexen finns. Cachad per anslutning. */
function flow_inkorg_label_col_ready(PDO $pdo, ?string $driver = null, bool $refresh = false): bool
{
    $bag = flow_pdo_cache('inkorg_label_col');
    if (!$refresh && isset($bag[$pdo])) {
        return (bool) $bag[$pdo];
    }
    $driver = $driver ?? ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    try {
        $ready = flow_schema_flag_ok(flow_settings_value($pdo, $driver, FLOW_INKORG_LABEL_COL_FLAG))
            && (!flow_schema_probe_allowed() || flow_inkorg_label_col_present($pdo, $driver));
    } catch (Throwable) {
        $ready = false;
    }
    flow_inkorg_label_col_force_cache($pdo, $ready);

    return $ready;
}

/**
 * Additiv migrering: kolumnen labels_type plus två index. Bara ADD COLUMN och ADD INDEX, ingen backfill. Körs av
 * migreringssteget, aldrig av en sidvisning. Idempotent. Misslyckas något sätts flaggan till fail:* och klassningen
 * läser JSON som förut. Tillbaka: sätt settings-nyckeln inkorg_label_col_v1 till 0.
 */
function flow_ensure_inkorg_label_col(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_INKORG_LABEL_COL_FLAG;
    $my = $driver === 'mysql';
    $lock = 'inkorg_label_col';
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
        $needCol = !in_array('labels_type', flow_inkorg_table_cols_existing($pdo, $driver, 'inkorg_messages', ['labels_type']), true);
        $existing = flow_existing_index_names($pdo, 'inkorg_messages', $driver);
        $idx = [];
        foreach (flow_inkorg_label_col_indexes() as $name => $cols) {
            if (!in_array($name, $existing, true)) {
                $idx[$name] = $cols;
            }
        }
        $add = 'labels_type ' . flow_inkorg_label_col_def($driver);
        if ($my) {
            if ($needCol) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_messages ADD COLUMN ' . $add);
            }
            foreach ($idx as $name => $cols) {
                flow_mysql_exec_inplace($pdo, 'ALTER TABLE inkorg_messages ADD INDEX ' . $name . ' (' . $cols . ')');
            }
        } else {
            if ($needCol) {
                $alter = 'ALTER TABLE inkorg_messages ADD COLUMN ' . $add; // namn och definition ur kod
                $pdo->exec($alter);
            }
            foreach ($idx as $name => $cols) {
                flow_list_index_create($pdo, flow_create_index_sql($driver, $name, 'inkorg_messages (' . $cols . ')'));
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'inkorg labels_type, felkod ' . $code); // bara kod, ingen SQL-text
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:cols');
        flow_inkorg_label_col_force_cache($pdo, false);

        return; // reservväg: klassningen läser JSON tills kolumnen finns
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
    if (!flow_inkorg_label_col_present($pdo, $driver)) {
        flow_settings_put($pdo, $driver, $flag, 'fail:missing');
        flow_inkorg_label_col_force_cache($pdo, false);

        return;
    }
    flow_settings_put($pdo, $driver, $flag, 'ok');
    flow_inkorg_label_col_force_cache($pdo, true);
}
