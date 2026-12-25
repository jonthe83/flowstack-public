<?php

declare(strict_types=1);

/**
 * Läshook inbox.aggregate_explain (CLA-127): EXPLAIN och tid för vyplansräkningen (med och utan indexledtråd)
 * och för COUNT(*)-frågan på flow_hs_import_index. Svaret har bara tekniska fält, aldrig data.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * En SELECT: EXPLAIN (key, possible_keys, type, rows, Extra) och en mätt körning (ms). Fel ger bara error=true.
 *
 * $firstCol (valfri): får första kolumnen som strängar ur samma körning som ms mäts på. Utan den ändras inget.
 *
 * @param list<mixed> $args
 * @return array<string, mixed>
 */
function flow_sql_explain_timed(PDO $pdo, string $sql, array $args, ?array &$firstCol = null): array
{
    $out = ['key' => '', 'possible_keys' => '', 'type' => '', 'rows' => 0, 'Extra' => '', 'ms' => -1, 'error' => false];
    if (!str_starts_with(ltrim($sql), 'SELECT')) {
        $out['error'] = true;

        return $out;
    }
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    try {
        $explainSql = ($mysql ? 'EXPLAIN ' : 'EXPLAIN QUERY PLAN ') . $sql;
        $st = $pdo->prepare($explainSql);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $r = is_array($rows[0] ?? null) ? $rows[0] : [];
        if ($mysql) {
            foreach (['key', 'possible_keys', 'type', 'Extra'] as $f) {
                $out[$f] = substr((string) ($r[$f] ?? ''), 0, 200);
            }
            $out['rows'] = (int) ($r['rows'] ?? 0);
        } else {
            $detail = (string) ($r['detail'] ?? '');
            $out['Extra'] = substr($detail, 0, 200);
            $out['key'] = preg_match('/USING (?:COVERING )?INDEX (\w+)/', $detail, $m) === 1 ? $m[1] : '';
        }
    } catch (Throwable) {
        $out['error'] = true;
    }
    if ($mysql) {
        // Tak på körtiden: MySQL i ms, MariaDB i sekunder. Den som inte finns ger fel och hoppas över.
        foreach (['SET SESSION MAX_EXECUTION_TIME = 8000', 'SET SESSION max_statement_time = 8'] as $set) {
            try {
                $pdo->exec($set);
            } catch (Throwable) {
            }
        }
    }
    try {
        $t0 = microtime(true);
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $all = $st->fetchAll(PDO::FETCH_NUM);
        if (func_num_args() >= 4) {
            $firstCol = array_map(static fn($r) => (string) $r[0], $all);
        }
        $out['ms'] = (int) round((microtime(true) - $t0) * 1000);
    } catch (Throwable) {
        $out['error'] = true;
    }

    return $out;
}

/** labels_type-flaggan (labelkolumn=1) och EXPLAIN för nyLead-frågan. Bara tekniska fält. @return array<string, mixed> */
function flow_inkorg_label_explain(FlowPdoInkorgStore $store): array
{
    try {
        return flow_inbox_messages($store->pdo())->explainNyLead();
    } catch (Throwable) {
        return ['error' => true];
    }
}

/**
 * Id-listfrågan (idsViewPlan) per läge, nuvarande SQL mot omskrivningen, första 50. Bara ms/key/rows/Extra, antal och same_order (aldrig id:n).
 * Ordningen växlar mellan lägena, total tidsbudget ca 40 s (resten får skipped) och sessionstaket 8 s sätts uttryckligen och återställs.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_inkorg_ids_explain(FlowPdoInkorgStore $store, string $box): array
{
    // Fasta satser (ingen SQL byggs av variabler). Tidigare värde återställs bara om det var 0 (standard); annars ligger taket kvar, som i flow_sql_explain_timed.
    $caps = [
        ['SELECT @@SESSION.max_execution_time', 'SET SESSION max_execution_time = 8000', 'SET SESSION max_execution_time = 0'],
        ['SELECT @@SESSION.max_statement_time', 'SET SESSION max_statement_time = 8', 'SET SESSION max_statement_time = 0'],
    ];
    $restore = [];
    $pdo = null;
    try {
        $pdo = $store->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            foreach ($caps as [$read, $set, $reset]) {
                try {
                    $was = (string) $pdo->query($read)->fetchColumn();
                    $pdo->exec($set);
                    if ($was === '0') {
                        $restore[] = $reset;
                    }
                } catch (Throwable) {
                }
            }
        }
    } catch (Throwable) {
        return ['att-gora' => ['error' => true], 'oppen' => ['error' => true], 'v-inkorg' => ['error' => true], 'klart' => ['error' => true]];
    }
    $base = ['company' => $box, 'me' => ''];
    $out = [];
    // Budget ca 40 s kontrolleras före varje körning; värsta fallet är budgeten plus en körning (tak 8 s).
    $deadline = microtime(true) + 40.0;
    $n = 0;
    foreach (['att-gora' => ['att-gora', []], 'oppen' => ['oppen', []], 'v-inkorg' => ['att-gora', ['folder' => 'inkorg']], 'klart' => ['klart', []]] as $name => [$view, $extra]) {
        $n++;
        if (microtime(true) > $deadline) {
            $out[$name] = ['error' => true, 'skipped' => true];
            continue;
        }
        try {
            $out[$name] = $store->explainIdsViewPlan(flow_inkorg_view_plan($view, $extra + $base), 50, $n % 2 === 0, $deadline);
        } catch (Throwable) {
            $out[$name] = ['error' => true];
        }
    }
    foreach ($restore as $reset) {
        try {
            $pdo->exec($reset);
        } catch (Throwable) {
        }
    }

    return $out;
}

/** @return array<string, mixed> */
function flow_inkorg_aggregate_explain_hook(array $input): array
{
    $box = strtolower(trim((string) ($input['box'] ?? '')));
    if ($box !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $box) !== 1) {
        return ['ok' => false, 'error' => 'box', 'read_only' => true];
    }
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return ['ok' => false, 'error' => 'no_sql', 'read_only' => true];
    }
    if ($box === '') {
        return ['ok' => true, 'read_only' => true, 'companies' => flow_inkorg_aggregate_explain_all($store), 'labelkolumn' => flow_inkorg_label_explain($store)];
    }
    $out = ['ok' => true, 'read_only' => true, 'box' => $box, 'labelkolumn' => flow_inkorg_label_explain($store)];
    $out['vyplan'] = $store->explainViewPlans(flow_inkorg_view_queue_plans($box, ''));
    try {
        $pdo = $store->pdo();
        [$where, $args] = flow_hs_import_historik_where($pdo, flow_company_match_ids($box), '', '', '', false);
        $sql = flow_hs_repo($pdo)->historikCountSql($where);
        $out['hs_count'] = flow_sql_explain_timed($pdo, $sql, array_merge([flow_tenant_param()], $args));
    } catch (Throwable) {
        $out['hs_count'] = ['error' => true];
    }
    try {
        $out['mention_scan'] = flow_inbox_messages($store->pdo())->explainMentionScan();
    } catch (Throwable) {
        $out['mention_scan'] = ['error' => true];
    }
    try {
        $out['catchup'] = flow_inbox_messages($store->pdo())->explainCatchup();
    } catch (Throwable) {
        $out['catchup'] = ['error' => true];
    }
    $out['ids'] = flow_inkorg_ids_explain($store, $box); // sist: den längsta delen

    return $out;
}

/** ms för en funktion med resultatcachen avstängd (samma kod som sidorna kör). -1 vid fel. */
function flow_inkorg_aggregate_cold_ms(callable $fn): int
{
    $GLOBALS['_FLOW_PLAN_COLD'] = true;
    try {
        $t0 = microtime(true);
        $fn();

        return (int) round((microtime(true) - $t0) * 1000);
    } catch (Throwable) {
        return -1;
    } finally {
        unset($GLOBALS['_FLOW_PLAN_COLD']);
    }
}

/**
 * Alla bolag för kunden: samma funktioner som klassning och offertkö (flow_inkorg_view_queue_counts, flow_inkorg_view_badge_map)
 * mätta kalla, samt vyplansfrågan med och utan ledtråd. Bara bolagsnyckel (bolagsnamn) och tekniska fält.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_aggregate_explain_all(FlowPdoInkorgStore $store): array
{
    $out = [];
    try {
        $counts = $store->companyRowCounts(30);
    } catch (Throwable) {
        return [];
    }
    foreach ($counts as $company => $rows) {
        $co = strtolower((string) $company);
        $row = ['co' => preg_match('/^[a-z0-9_-]{1,32}$/', $co) === 1 ? $co : '', 'rows' => $rows];
        if ($row['co'] === '') {
            $out[] = $row;
            continue;
        }
        $row['vyplan'] = $store->explainViewPlans(flow_inkorg_view_queue_plans($co, ''));
        $row['queue_ms'] = flow_inkorg_aggregate_cold_ms(static fn() => flow_inkorg_view_queue_counts($store, $co));
        $row['badge_ms'] = function_exists('flow_inkorg_view_badge_map')
            ? flow_inkorg_aggregate_cold_ms(static fn() => flow_inkorg_view_badge_map($store, $co, '', true))
            : -1;
        if (function_exists('flow_inkorg_count_warm_plans')) {
            $row['warm'] = flow_inkorg_aggregate_warm_measure($store, $co);
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * Samma planuppsättning som värmningen (flow_inkorg_count_warm_plans, den som körs efter jobben klassning och offertko):
 * hela svepet kallt, varje plan för sig kall, och EXPLAIN för den långsammaste. Bara tal och tekniska fält.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_aggregate_warm_measure(FlowPdoInkorgStore $store, string $co): array
{
    $prevGet = $_GET;
    try {
        $_GET['p'] = 'inkorg';
        $_GET['box'] = $co;
        $_GET['co'] = $co;
        $_GET['view'] = 'v-inkorg';
        unset($_GET['ansvarig'], $_GET['alder'], $_GET['q'], $_GET['scope'], $_GET['ko'], $_GET['typ'], $_GET['produkt'], $_GET['vy']);
        $plans = flow_inkorg_count_warm_plans($co, flow_inkorg_count_warm_me_ids());
    } catch (Throwable) {
        return ['error' => true];
    } finally {
        $_GET = $prevGet;
    }
    $out = ['plans' => count($plans), 'all_ms' => flow_inkorg_aggregate_cold_ms(static fn() => $store->countViewPlans($plans))];
    $slow = -1;
    $slowMs = -1;
    $deadline = microtime(true) + 12.0; // egen tidsbudget: hooken får inte bli en långkörare
    foreach ($plans as $i => $plan) {
        if (microtime(true) > $deadline) {
            $out['stopped_at'] = $i;
            break;
        }
        $ms = flow_inkorg_aggregate_cold_ms(static fn() => $store->countViewPlans([$plan]));
        if ($ms > $slowMs) {
            $slowMs = $ms;
            $slow = $i;
        }
    }
    $out['slowest_idx'] = $slow;
    $out['slowest_ms'] = $slowMs;
    if ($slow >= 0) {
        $out['slowest_mode'] = substr(preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($plans[$slow]['mode'] ?? ''))) ?? '', 0, 32);
        $pl = $plans[$slow];
        $word = static fn(string $v, array $ok): string => in_array($v, $ok, true) ? $v : 'annat';
        $out['slowest_folder'] = $word((string) ($pl['folder'] ?? ''), ['', 'inkorg', 'service', 'alla']);
        $out['slowest_ansvarig'] = $word((string) ($pl['ansvarig'] ?? ''), ['', 'mig', 'egna', 'otilldelad', 'others', 'mig-ingens']);
        $out['slowest_person_set'] = trim((string) ($pl['me'] ?? '')) !== '';
        $out['slowest_offers'] = min(99, count((array) ($pl['offers'] ?? [])));
        $out['slowest_explain'] = $store->explainViewPlans([$plans[$slow]]);
        // Delmätning (samma plan, en del bortplockad i taget) bara för de två första bolagen med en plan över 300 ms: hooken ska inte bli en långkörare.
        static $partsDone = 0;
        if ($slowMs >= 300 && $partsDone < 2) {
            $partsDone++;
            $out['slowest_parts'] = $store->measurePlanParts($plans[$slow]);
        }
    }

    return $out;
}
