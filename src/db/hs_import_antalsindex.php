<?php

declare(strict_types=1);

/**
 * Täckande index för historikräkningen på flow_hs_import_index (tenant_id, list_company, list_status, list_at).
 * Tabellen har bara index utan tenant_id, så COUNT läste hela den feta raden (payload) och tog ~16 s kallt.
 * Bara CREATE INDEX: ingen DROP, ingen backfill, ingen ändring av kolumner eller av själva frågan. Tabellen skapas av
 * hs_import_store; saknas den eller en kolumn hoppar vi över utan flagga och försöker igen senare.
 * Laddas av src/db.php efter inkorg_label_kolumn.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

const FLOW_HS_IMPORT_HIST_CNT_FLAG = 'hs_import_hist_cnt_v1';

const FLOW_HS_IMPORT_HIST_CNT_IDX = 'flow_hs_import_hist_cnt';

/**
 * Kör ALTER via $exec(sql). Returnerar 'ok' (även 1061 = finns redan), 'fail:lock' (1205/1213, aldrig retry) eller
 * 'fail:index'. 1064/1845/1846 (ALGORITHM/LOCK stöds ej) ger ett enda nytt försök utan klausulerna.
 *
 * @param callable(string): mixed $exec
 */
function flow_hs_import_count_index_alter(callable $exec, string $table, array $cols): string
{
    $base = 'ALTER TABLE ' . $table . ' ADD INDEX ' . FLOW_HS_IMPORT_HIST_CNT_IDX . ' (' . implode(', ', $cols) . ')';
    $tries = [$base . ', ALGORITHM=INPLACE, LOCK=NONE', $base];
    foreach ($tries as $i => $sql) {
        try {
            $exec($sql);

            return 'ok';
        } catch (PDOException $e) {
            $code = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            if ($code === 1061) {
                return 'ok';
            }
            if ($code === 1064 || $code === 1845 || $code === 1846) {
                if ($i === 0) {
                    continue;
                }
            }
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('db', 'hs_import_hist_cnt, felkod ' . $code); // bara kod, ingen SQL-text
            }

            return $code === 1205 || $code === 1213 ? 'fail:lock' : 'fail:index';
        }
    }

    return 'fail:index';
}

function flow_ensure_hs_import_count_index(PDO $pdo, string $driver): void
{
    if (flow_pdo_tx_busy($pdo) || flow_schema_request_skips_ddl()) {
        return;
    }
    $flag = FLOW_HS_IMPORT_HIST_CNT_FLAG;
    $table = 'flow_hs_import_index';
    $cols = ['tenant_id', 'list_company', 'list_status', 'list_at'];
    $my = $driver === 'mysql';
    $lock = 'hs_import_hist_cnt';
    $locked = false;
    $prevWait = null;
    try {
        if (!flow_table_exists($pdo, $table)
            || array_diff($cols, flow_inkorg_table_cols_existing($pdo, $driver, $table, $cols)) !== []) {
            return;
        }
        if (in_array(FLOW_HS_IMPORT_HIST_CNT_IDX, flow_existing_index_names($pdo, $table, $driver), true)) {
            flow_settings_put($pdo, $driver, $flag, 'ok');

            return;
        }
        if ($my) {
            $locked = flow_db_get_lock($pdo, $lock);
            if (!$locked) {
                return; // en annan körning bygger indexet; prövas vid nästa deploy/tick
            }
            $prevWait = (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $pdo->exec('SET SESSION lock_wait_timeout = 2');
            $res = flow_hs_import_count_index_alter(static fn (string $sql) => $pdo->exec($sql), $table, $cols);
            if ($res === 'ok' && !in_array(FLOW_HS_IMPORT_HIST_CNT_IDX, flow_existing_index_names($pdo, $table, $driver), true)) {
                $res = 'fail:index';
            }
            if ($res !== 'ok') {
                flow_settings_put($pdo, $driver, $flag, $res);

                return; // nästa migreringskörning prövar igen
            }
        } else {
            flow_list_index_create($pdo, flow_create_index_sql($driver, FLOW_HS_IMPORT_HIST_CNT_IDX, $table . ' (' . implode(', ', $cols) . ')'));
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
            flow_log_app_error('db', 'hs_import_hist_cnt, felkod ' . $code); // bara kod, ingen SQL-text
        }
        flow_settings_put($pdo, $driver, $flag, 'fail:index');

        return;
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
    flow_settings_put($pdo, $driver, $flag, 'ok');
}
