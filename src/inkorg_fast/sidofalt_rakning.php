<?php

declare(strict_types=1);

/**
 * Sidofältets sparade räkningar, inställningsvyn och historik.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sidomenyns tal. Flikarnas sparade ix_part=counts vinner när id:t finns där.
 * Övriga menyvyer räknas mot inkorg_list. Importarkivet läses inte.
 *
 * @param list<array<string, mixed>> $menuViews
 * @return array<string, int>
 */
function flow_inkorg_sidebar_saved_counts(array $menuViews): array
{
    $box = function_exists('flow_inkorg_box') ? flow_inkorg_box() : flow_company_fallback();
    $me = function_exists('flow_inkorg_scope_me_id') ? flow_inkorg_scope_me_id() : (function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '');
    $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';
    $tabs = function_exists('flow_inkorg_fast_scope_menu')
        ? flow_inkorg_fast_scope_menu($scope)
        : (function_exists('flow_inkorg_folder_views') ? flow_inkorg_folder_views() : []);
    $ready = flow_inkorg_fast_counts_ready($tabs, $box, $me);
    $saved = [];
    $cached = is_array($ready['counts'] ?? null) ? $ready['counts'] : [];
    // En nollpåse som ingen bekräftat (settled) får inte ritas när listan har öppna trådar: räkna då direkt mot inkorg_list.
    // Bara när påsen gäller hela boxen: i Egna (assignee=me) är 0 ofta rätt, och den direkta räkningen har inte Egna-filtret.
    $wholeBox = $scope !== 'egna' || (function_exists('flow_inkorg_egna_fallback') && flow_inkorg_egna_fallback());
    if ($wholeBox && $cached !== [] && empty($ready['settled']) && flow_inkorg_counts_all_zero($ready) && flow_inkorg_list_open_count_noddl($box) > 0) {
        $cached = [];
    }
    if ((int) ($ready['at'] ?? 0) > 0) {
        foreach ($cached as $id => $n) {
            if (is_numeric($n)) {
                $saved[(string) $id] = (int) $n;
            }
        }
    }
    $need = [];
    foreach ($menuViews as $view) {
        if (!is_array($view)) {
            continue;
        }
        $id = (string) ($view['id'] ?? '');
        if ($id === '' || array_key_exists($id, $saved)) {
            continue;
        }
        $need[] = $view;
    }
    $extra = $need === [] ? [] : flow_inkorg_settings_view_counts($need, true);

    return $saved + $extra;
}

/**
 * Antal per vy från inkorg_list. Importarkivet läses inte.
 * $withBox lägger på den öppna boxen, samma som sidomenyn.
 *
 * @param list<array<string, mixed>> $views
 * @return array<string, int>
 */
function flow_inkorg_settings_view_counts(array $views, bool $withBox = false): array
{
    $prev = $GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS'] ?? null;
    $GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS'] = 1;
    try {
        $box = $withBox && function_exists('flow_inkorg_box') ? flow_inkorg_box() : '';
        $cacheKey = function_exists('flow_inkorg_fast_count_key')
            ? flow_inkorg_fast_count_key($views, $withBox ? $box : 'both', 'settings')
            : '';
        if ($cacheKey !== '' && function_exists('flow_inkorg_fast_count_read')) {
            $cached = flow_inkorg_fast_count_read($cacheKey);
            if (is_array($cached) && (time() - (int) ($cached['at'] ?? 0)) < 45 && is_array($cached['counts'] ?? null)) {
                $hit = [];
                foreach ($cached['counts'] as $id => $n) {
                    $hit[(string) $id] = (int) $n;
                }

                return $hit;
            }
        }
        $counts = [];
        $pending = [];
        foreach ($views as $view) {
            if (!is_array($view)) {
                continue;
            }
            $id = (string) ($view['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $filter = (array) ($view['filter'] ?? []);
            if ($withBox && $box !== '') {
                $filter += ['company' => $box];
            }
            if (flow_inkorg_settings_historik_plain($view, $filter)) {
                $total = flow_inkorg_settings_historik_total($filter);
                if ($total >= 0) {
                    $counts[$id] = $total;
                    continue;
                }
            }
            $pending[] = [$id, $filter];
        }
        if ($pending !== []) {
            $store = flow_inkorg_fast_count_store();
            if ($store instanceof FlowPdoInkorgStore) {
                foreach ($store->countViewFilters($pending) as $id => $n) {
                    $counts[(string) $id] = (int) $n;
                }
            } else {
                foreach ($pending as [$id]) {
                    $counts[$id] = -1;
                }
            }
        }
        if ($cacheKey !== '' && function_exists('flow_inkorg_fast_count_write')) {
            flow_inkorg_fast_count_write($cacheKey, [
                'counts' => $counts,
                'unread' => 0,
                'sources' => [],
                'fresh' => 1,
                'at' => time(),
            ]);
        }

        return $counts;
    } finally {
        if (flow_inkorg_settings_request()) {
            $GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS'] = 1;
        } elseif ($prev === null) {
            unset($GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS']);
        } else {
            $GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS'] = $prev;
        }
    }
}

/** @param array<string, mixed> $view @param array<string, mixed> $filter */
function flow_inkorg_settings_historik_plain(array $view, array $filter): bool
{
    $byView = function_exists('flow_inkorg_view_is_historik') && flow_inkorg_view_is_historik($view);
    $byFilter = (string) ($filter['folder'] ?? '') === 'historik' || !empty($filter['historik']);
    if (!$byView && !$byFilter) {
        return false;
    }
    foreach (['tag', 'type', 'q', 'offer', 'queue'] as $key) {
        if (trim((string) ($filter[$key] ?? '')) !== '') {
            return false;
        }
    }
    foreach (['tags_any', 'types', 'types_not', 'status', 'show'] as $key) {
        if ((array) ($filter[$key] ?? []) !== []) {
            return false;
        }
    }

    return empty($filter['review']) && empty($filter['deleted']) && empty($filter['awaiting_quote']);
}

/** @param array<string, mixed> $filter */
function flow_inkorg_settings_historik_total(array $filter): int
{
    $company = (string) ($filter['company'] ?? '');
    if ($company === 'branch') {
        $company = 'branch';
    }
    $boxes = $company === '' ? flow_company_scan_ids() : [$company];
    $assignee = (string) ($filter['assignee'] ?? '');
    // Samma person som json-vägens Egna (sessionens kodperson räknas).
    $me = function_exists('flow_inkorg_scope_me_id') ? flow_inkorg_scope_me_id() : (function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '');
    if ($assignee === 'none-person') {
        $assignee = 'me';
        $me = '';
    }
    $n = 0;
    foreach ($boxes as $one) {
        $n += flow_inkorg_historik_total_noddl($one, $assignee, $me);
    }

    return $n;
}

/**
 * Historik som sidan visar: stängda/raderade i inkorg_list plus Help Scout-arkivet
 * i flow_hs_import_index som inte redan ligger i listan. Checkpointen
 * (flow_hs_import_state) och inkorg_messages är inte det talet.
 * Ingen CREATE och inget schema-uppslag.
 */
function flow_inkorg_historik_total_noddl(string $company, string $assignee = '', string $me = '', string $q = ''): int
{
    if ($company === 'branch') {
        $company = 'branch';
    }
    $pdo = null;
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        $pdo = $store->pdo();
    } elseif (function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
    }
    if (!$pdo instanceof PDO) {
        flow_inkorg_trace_event('historik_total.no_pdo');

        return 0;
    }
    $companies = $company === 'branch' ? ['branch', 'branch'] : ($company === '' ? [] : [$company]);
    if ($assignee === 'me' && $me === '') {
        return 0;
    }
    $live = 0;
    if ($companies !== []) {
        try {
            $marks = implode(',', array_fill(0, count($companies), '?'));
            if (!function_exists('flow_inbox_threads')) {
                require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
            }
            $where = 'company IN (' . $marks . ') AND list_status IN (\'closed\', \'deleted\') AND ' . flow_inbox_not_junk_sql();
            $args = [...$companies, flow_tenant_param()];
            if ($assignee === 'me' || $assignee === 'others') {
                $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
                $expr = $mysql
                    ? "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.assignee')), '')"
                    : "COALESCE(json_extract(row_json, '$.assignee'), '')";
                $flat = "LOWER(REPLACE(TRIM(" . $expr . "), ' ', ''))";
                $mine = "LOWER(REPLACE(TRIM(?), ' ', ''))";
                if ($assignee === 'me') {
                    // Egna Historik: bara personens egna, inte hela otilldelade arkivet.
                    // Samma person som Mina: Jonathan L och JonathanL är samma id.
                    $where .= ' AND ' . $expr . " <> '' AND " . $flat . ' = ' . $mine;
                } else {
                    $where .= ' AND ' . $expr . " <> '' AND " . $flat . ' <> ' . $mine;
                }
                $args[] = $me;
            }
            $needle = mb_strtolower(trim($q));
            if ($needle !== '') {
                $where .= ' AND instr(lower(row_json), ?) > 0';
                $args[] = $needle;
            }
            $live = flow_inbox_threads($pdo)->countListWhere($where, $args);
            $GLOBALS['_FLOW_LIST_HISTORIK_ROWS'] = $live;
        } catch (Throwable $e) {
            flow_inkorg_trace_event('historik_total.catch', $e);
            $live = 0;
        }
    }
    $imported = 0;
    if ($companies !== [] && function_exists('flow_hs_import_historik_count_noddl')) {
        $imported = flow_hs_import_historik_count_noddl($pdo, $companies, $assignee, $me, $q);
    }

    return $live + $imported;
}

/** Öppna rader i inkorg_list. -1 när frågan inte gick. Ingen DDL. */
function flow_inkorg_list_open_count_noddl(string $company): int
{
    if ($company === 'branch') {
        $company = 'branch';
    }
    $pdo = null;
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        $pdo = $store->pdo();
    } elseif (function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
    }
    if (!$pdo instanceof PDO || $company === '') {
        if (!$pdo instanceof PDO) {
            flow_inkorg_trace_event('list_open_count.no_pdo');
        }

        return -1;
    }
    $companies = $company === 'branch' ? ['branch', 'branch'] : [$company];
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
        }

        return flow_inbox_threads($pdo)->countOpenInCompanies($companies);
    } catch (Throwable $e) {
        flow_inkorg_trace_event('list_open_count.catch', $e);

        return -1;
    }
}

/**
 * Sök ska även se stängda rader i Historik. Arbetsvyns lista har dem inte.
 *
 * @param list<array<string, mixed>> $light
 * @return list<array<string, mixed>>
 */
function flow_inkorg_search_with_historik(array $light, string $box, string $q = '', int $limit = 0): array
{
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore || !function_exists('flow_inkorg_use_sql') || !flow_inkorg_use_sql()) {
        return $light;
    }
    $seen = [];
    foreach ($light as $row) {
        if (is_array($row) && (string) ($row['id'] ?? '') !== '') {
            $seen[(string) $row['id']] = true;
        }
    }
    $q = trim($q);
    $limit = $limit > 0 ? $limit : 50;
    $closed = $q !== '' ? $store->listHistorikMatching($box, $q, $limit) : [];
    foreach (flow_inkorg_fast_normalize_company($closed, $box) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $light[] = $row;
    }

    return $light;
}
