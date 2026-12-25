<?php

declare(strict_types=1);

/**
 * Förberedelse av sidan.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Lista, räknare och öppet ärende för den här laddningen.
 * $part list hoppar över tråden. $part thread hämtar bara tråden.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_fast_prepare(bool $force = false, string $part = ''): array
{
    if (function_exists('flow_inkorg_design_boot')) {
        flow_inkorg_design_boot();
    }
    $GLOBALS['_FLOW_INKORG_PART'] = $part;
    // Inställningar som listvägen läser ändå: en fråga i stället för en per nyckel (SQL-taket i tests/inkorg_sql_nav_test.php).
    // Smala sidor (ix_part=list) har inte laddat datastore.php här än: samma anslutning via inkorgsbutiken.
    $setPdo = function_exists('flow_data_pdo') ? flow_data_pdo() : (function_exists('flow_inkorg_store_pdo') ? flow_inkorg_store_pdo() : null);
    if ($setPdo instanceof PDO && function_exists('flow_settings_prefetch')) {
        flow_settings_prefetch($setPdo, $setPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite', [
            'json_sql_inkorg_views_json', flow_tenant_settings_key('inkorg_write_rev'), flow_tenant_settings_key('lead_sources'),
            FLOW_KONTAKTER_STORAGE_KEY, FLOW_CONTACTS_SOLE_KEY,
        ]);
    }
    $views = flow_inkorg_views();
    $me = flow_inkorg_me_id();
    $box = flow_inkorg_box();
    flow_inkorg_release_session();
    $vyId = flow_inkorg_requested_view((string) ($_GET['view'] ?? $_GET['vy'] ?? ''), $views, $me);
    $byId = [];
    foreach (flow_inkorg_company_views($views, $box) as $v) {
        if (is_array($v) && (string) ($v['id'] ?? '') !== '') {
            $byId[(string) $v['id']] = $v;
        }
    }
    $view = $byId[$vyId] ?? null;
    $view = is_array($view) ? $view : ['id' => $vyId, 'name' => 'Inkorg', 'filter' => []];
    if (function_exists('flow_inkorg_view_placeholder') && !isset($byId[$vyId]) && (!function_exists('flow_inkorg_folder_by_id') || flow_inkorg_folder_by_id($vyId) === null)) {
        $view = flow_inkorg_view_placeholder($vyId);
    }
    if (function_exists('flow_inkorg_folder_by_id')) {
        $folderView = flow_inkorg_folder_by_id($vyId);
        if (is_array($folderView)) {
            $view = $folderView;
        }
    }
    $typ = function_exists('flow_inkorg_type_url') ? flow_inkorg_type_url((string) ($_GET['typ'] ?? '')) : (string) ($_GET['typ'] ?? '');
    $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';
    $egnaMe = $scope === 'egna' && function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    $ko = function_exists('flow_inkorg_queue') ? flow_inkorg_queue() : '';
    $produkt = function_exists('flow_inkorg_produkt_filter') ? flow_inkorg_produkt_filter() : '';
    $sok = trim((string) ($_GET['q'] ?? ''));
    $page = max(1, (int) ($_GET['sida'] ?? 1));
    $size = flow_inkorg_fast_page_size($view, $sok);
    $openId = (string) ($_GET['id'] ?? '');
    if ($openId === '' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $openId = trim((string) ($_POST['thread'] ?? ''));
    }
    $highlight = $openId !== '' ? $openId : (string) ($_GET['ix_open'] ?? '');
    // KOM-176: ix_part=thread behöver varken vymeny, räknarnyckel eller revisionsfrågor; svara direkt.
    $staff = flow_inkorg_staff();
    $sql = function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql();
    flow_inkorg_trace_note(['prepare_sql' => $sql, 'me' => $me !== '']);
    if ($part === 'thread') {
        $open = flow_inkorg_fast_open($openId);
        $panel = is_array($open) ? ($sql ? flow_inkorg_sql_related($open) : flow_inkorg_fast_light()) : [];

        return [
            'vyId' => $vyId,
            'view' => $view,
            'box' => $box,
            'me' => $me,
            'menu' => [], // KOM-176: tråden ritar inte vymenyn; hoppar över uppslaget
            'html' => '',
            'range' => '',
            'total' => 0,
            'pages' => 1,
            'page' => 1,
            'stale' => 0,
            'counts' => [],
            'counts_fresh' => 0,
            'sources' => [],
            'open' => $open,
            'panel' => $panel,
            'filtered' => $typ !== '' || $sok !== '' || $ko !== '' || $produkt !== '',
            'typ' => $typ,
            'scope' => $scope,
            'ko' => $ko,
            'produkt' => $produkt,
            'queues' => [],
            'search_widened' => false,
            'q' => $sok,
            'staff' => $staff,
        ];
    }
    $menu = function_exists('flow_inkorg_fast_scope_menu')
        ? flow_inkorg_fast_scope_menu($scope)
        : flow_inkorg_menu_views(flow_inkorg_company_views($views, $box), $vyId);
    $mode = function_exists('flow_inkorg_storage_mode') ? flow_inkorg_storage_mode() : '';
    $key = md5(implode('|', ['park-closed', $mode, $me, $egnaMe, $box, $vyId, (string) $page, $sok, $typ, $scope, $ko, $produkt, (string) $size]));
    $key = md5($key . '|' . flow_inkorg_view_count_key_extra() . '|ixnd');
    $fp = flow_inkorg_messages_fp() . '|' . flow_inkorg_threads_fp();
    $keep = ['p' => 'inkorg', 'view' => $vyId, 'typ' => $typ, 'scope' => $scope, 'ko' => $ko, 'produkt' => $produkt, 'q' => $sok, 'box' => $box];
    if (function_exists('flow_inkorg_design_keep')) {
        $designKeep = flow_inkorg_design_keep($box);
        if (is_array($designKeep)) {
            $keep = $designKeep;
        }
    }
    $cached = ($force || $sql) ? null : flow_inkorg_fast_swr_read($key, $fp);
    if (is_array($cached) && is_string($cached['html'] ?? null)) {
        flow_inkorg_trace_source('cache_swr');
        $overlay = $part === ''
            ? flow_inkorg_page_counts($menu, $box, $me)
            : flow_inkorg_counts_for_page(flow_inkorg_fast_counts_ready($menu, $box, $me), (int) ($cached['total'] ?? 0));
        $counts = is_array($overlay['counts'] ?? null) ? $overlay['counts'] : [];
        if ($counts === [] && is_array($cached['counts'] ?? null)) {
            $counts = $cached['counts'];
        }
        $GLOBALS['_FLOW_INKORG_UNREAD'] = (int) ($overlay['unread'] ?? $cached['unread'] ?? 0);
        $open = $part === 'list' ? null : flow_inkorg_fast_open($openId);
        $panel = [];
        if (is_array($open)) {
            $panel = flow_inkorg_fast_light();
        }

        return [
            'vyId' => $vyId,
            'view' => $view,
            'box' => $box,
            'me' => $me,
            'menu' => $menu,
            'html' => (string) $cached['html'],
            'range' => (string) ($cached['range'] ?? ''),
            'total' => (int) ($cached['total'] ?? 0),
            'pages' => (int) ($cached['pages'] ?? 1),
            'page' => (int) ($cached['page'] ?? 1),
            'stale' => 0,
            'counts' => $counts,
            'counts_fresh' => (int) ($overlay['fresh'] ?? 0),
            'sources' => (array) ($overlay['sources'] ?? []) !== [] ? (array) $overlay['sources'] : (is_array($cached['sources'] ?? null) ? $cached['sources'] : []),
            'open' => $open,
            'panel' => $panel,
            'filtered' => $typ !== '' || $sok !== '' || $ko !== '' || $produkt !== '',
            'typ' => $typ,
            'scope' => $scope,
            'ko' => $ko,
            'produkt' => $produkt,
            'queues' => is_array($cached['queues'] ?? null) ? $cached['queues'] : [],
            'search_widened' => !empty($cached['search_widened']),
            'q' => $sok,
            'staff' => $staff,
        ];
    }
    $filter = (array) ($view['filter'] ?? []) + ['company' => $box];
    if (in_array($typ, flow_inkorg_type_list(), true)) {
        $filter['type'] = $typ;
    }
    if ($ko !== '') {
        $filter['queue'] = $ko;
    }
    if ($produkt !== '') {
        $filter['offer'] = $produkt;
    }
    if ($scope === 'egna' && $egnaMe !== '') {
        $filter['assignee'] = 'me';
    }
    $designAs = function_exists('flow_inkorg_design_assignee_filter') ? flow_inkorg_design_assignee_filter() : '';
    if ($designAs !== '') {
        $filter['assignee'] = $designAs;
    }
    // Egna utan känd person: inget personfilter, listan blir Alla (sidan visar en rad om det).
    $filter['q'] = $sok;
    $konto = strtolower(trim((string) ($_GET['konto'] ?? '')));
    if ($konto !== '' && function_exists('flow_inbox_thread_matches_account')) {
        $filter['konto'] = $konto;
    }
    $othersFrom = -1;
    $widened = false;
    $countLight = null;
    $pagedExact = false;
    $histStore = $sql ? flow_inkorg_pdo_store() : null;
    if ($sql && !$histStore instanceof FlowPdoInkorgStore) {
        flow_inkorg_trace_event('prepare.sql_store_null');
    }
    flow_inkorg_trace_note(['egna_me' => $scope === 'egna' ? $egnaMe !== '' : null]);
    $flowViewPage = false;
    if ($histStore instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_view_sql_page')) {
        $filter = flow_inkorg_view_request_filter($filter, $vyId);
        $resolvedView = function_exists('flow_inkorg_view_resolve')
            ? (string) (flow_inkorg_view_resolve($filter)['view'] ?? '')
            : '';
        $klartPlain = trim((string) ($filter['q'] ?? '')) === ''
            && $resolvedView === 'klart'
            && trim((string) ($filter['type'] ?? '')) === ''
            && trim((string) ($filter['offer'] ?? $filter['produkt'] ?? '')) === ''
            && trim((string) ($filter['queue'] ?? '')) === ''
            && (int) ($filter['priority'] ?? 0) === 0
            && !array_key_exists('show', $filter)
            && (array) ($filter['types'] ?? []) === []
            && (array) ($filter['tags_any'] ?? []) === [];
        if ($klartPlain) {
            flow_inkorg_trace_source('sql_historik');
            $listed = flow_inkorg_fast_historik_listed($histStore, $filter, $page, $size);
            $rows = $listed['rows'];
            $total = (int) $listed['total'];
            $pages = (int) ($listed['import']['pages'] ?? 1);
            $page = (int) ($listed['import']['page'] ?? 1);
            $klartPlan = flow_inkorg_view_plan_from_filter($filter);
            $planTotal = $histStore->countViewPlan($klartPlan);
            if ($planTotal > $total) {
                $ids = $histStore->idsViewPlan($klartPlan, $size, ($page - 1) * $size);
                $rows = $histStore->listRowsByIds($ids);
                $total = $planTotal;
                $pages = max(1, (int) ceil($total / $size));
            }
            $widened = !empty($listed['search_widened']);
            $light = [];
            $countLight = null;
            $pagedExact = true;
            $flowViewPage = true;
        }
    }
    if (!$flowViewPage && $histStore instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_view_sql_page')) {
        $syncPart = (string) ($GLOBALS['_FLOW_INKORG_PART'] ?? '');
        if ($syncPart === '' && function_exists('flow_inkorg_ix_part')) {
            $syncPart = flow_inkorg_ix_part();
        }
        // Samma som arbetsvägen: tidsspannet skrivs även när stämpeln redan matchar.
        flow_inkorg_sql_list_sync($histStore, '');
        try {
            flow_inkorg_trace_source('sql_view');
            $listed = flow_inkorg_view_sql_page($histStore, $filter, $page, $size);
            $rows = $listed['rows'];
            $total = (int) $listed['total'];
            $pages = (int) $listed['pages'];
            $page = (int) $listed['page'];
            $widened = false;
            $light = $rows;
            $countLight = null;
            $pagedExact = true;
            $flowViewPage = true;
        } catch (Throwable $e) {
            flow_inkorg_trace_event('prepare.view_page', $e);
        }
    }
    if (!$flowViewPage && $histStore instanceof FlowPdoInkorgStore && (string) ($filter['folder'] ?? '') === 'historik') {
        flow_inkorg_trace_source('sql_historik');
        $listed = flow_inkorg_fast_historik_listed($histStore, $filter, $page, $size);
        $rows = $listed['rows'];
        $total = (int) $listed['total'];
        $pages = (int) ($listed['import']['pages'] ?? 1);
        $page = (int) ($listed['import']['page'] ?? 1);
        $widened = !empty($listed['search_widened']);
        $light = [];
    } elseif (!$flowViewPage) {
        $skipImport = $sql && $histStore instanceof FlowPdoInkorgStore;
        $pagedExact = false;
        if ($skipImport) {
            flow_inkorg_sql_list_sync($histStore, '');
        }
        if ($skipImport && $histStore->listStamp() !== '') {
            $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = true;
            flow_inkorg_trace_source('sql_working_listed');
            try {
                $listed = flow_inkorg_fast_working_listed($histStore, $box, $filter, $page, $size);
            } finally {
                unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
            }
            $rows = $listed['rows'];
            $total = (int) $listed['total'];
            $pages = (int) $listed['pages'];
            $page = (int) $listed['page'];
            $widened = !empty($listed['search_widened']);
            $othersFrom = (int) $listed['others_from'];
            $pagedExact = !empty($listed['exact']);
            $light = $rows;
            $countLight = null;
        } else {
            if ($skipImport) {
                $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = true;
                $light = flow_inkorg_fast_working_light($box);
            } else {
                $light = flow_inkorg_fast_light();
            }
            $countLight = $light;
            try {
                if ($sok !== '' && (string) ($filter['folder'] ?? '') !== 'historik') {
                    $light = flow_inkorg_search_with_historik($light, $box, $sok, max($size, $page * $size));
                }
                if ($sok !== '' && ($filter['assignee'] ?? '') === 'me') {
                    $want = max($size, $page * $size);
                    $ownListed = flow_inkorg_view_list($light, $filter, 1, $want);
                    $wide = $filter;
                    $wide['assignee'] = 'others';
                    $ownRows = array_values(array_filter($ownListed['rows'], 'is_array'));
                    $ownTotal = (int) $ownListed['total'];
                    $otherNeed = $ownTotal >= $want ? 0 : $want - $ownTotal;
                    $otherListed = flow_inkorg_view_list($light, $wide, 1, max(1, $otherNeed));
                    $otherRows = $otherNeed > 0 ? array_values(array_filter($otherListed['rows'], 'is_array')) : [];
                    $otherTotal = (int) $otherListed['total'];
                    $merged = array_merge($ownRows, $otherRows);
                    $total = $ownTotal + $otherTotal;
                    $pages = max(1, (int) ceil($total / $size));
                    $page = max(1, min($pages, $page));
                    $offset = ($page - 1) * $size;
                    $rows = array_slice($merged, $offset, $size);
                    if ($otherRows !== [] && $ownTotal === 0) {
                        $widened = true;
                    }
                    if ($otherTotal > 0 && $rows !== []) {
                        $end = $offset + count($rows);
                        if ($ownTotal <= $offset) {
                            $othersFrom = 0;
                        } elseif ($ownTotal < $end) {
                            $othersFrom = $ownTotal - $offset;
                        }
                    }
                } else {
                    $listed = flow_inkorg_view_list($light, $filter, $page, $size);
                    $rows = $listed['rows'];
                    $total = (int) $listed['total'];
                    $pages = (int) ($listed['import']['pages'] ?? 1);
                    $page = (int) ($listed['import']['page'] ?? 1);
                }
            } finally {
                if ($skipImport) {
                    unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
                }
            }
        }
    }
    if ($rows !== [] && function_exists('flow_inkorg_klassning_contacts_prefetch')) {
        // Att göra har inga Information-rader. Ett uppslag för adresserna på sidan.
        flow_inkorg_klassning_contacts_prefetch($rows, false);
    }
    $bag = $part === ''
        ? flow_inkorg_page_counts($menu, $box, $me, $countLight)
        : flow_inkorg_counts_for_page(flow_inkorg_fast_counts($light, $menu, $box, $me, false), $total);
    $countsNow = is_array($bag['counts'] ?? null) ? $bag['counts'] : [];
    $cacheWarm = (int) ($bag['at'] ?? 0) > 0 && $countsNow !== [];
    if ($countLight === null && $histStore instanceof FlowPdoInkorgStore && $histStore->listStamp() !== '') {
        $hadCountCache = (int) ($bag['at'] ?? 0) > 0;
        if (!$cacheWarm && !$hadCountCache) {
            if ($pagedExact && $vyId !== '') {
                $countsNow[$vyId] = $total;
            }
            $bag['counts'] = $countsNow;
        } elseif ($cacheWarm && !$pagedExact && $sok === '' && $typ === '' && $ko === '' && $produkt === '' && isset($countsNow[$vyId])) {
            $cachedTotal = (int) $countsNow[$vyId];
            if ($cachedTotal >= $total) {
                $total = $cachedTotal;
                $pages = max(1, (int) ceil(max(1, $total) / max(1, $size)));
            }
        }
        $queues = flow_inkorg_fast_sql_queue_bag($histStore, $box, $countsNow);
    } elseif ($histStore instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_view_queue_counts')) {
        $queues = flow_inkorg_view_queue_counts($histStore, $box);
    } else {
        $queueLight = is_array($countLight) ? $countLight : $light;
        if ($queueLight === [] && function_exists('flow_inkorg_fast_working_light')) {
            $queueLight = flow_inkorg_fast_working_light($box);
        }
        $queues = flow_inkorg_fast_queue_bag($queueLight, $countsNow);
    }
    $dbgPre = $countsNow;
    if (function_exists('flow_inkorg_view_badge_overlay')) {
        $countsNow = flow_inkorg_view_badge_overlay($countsNow, $box, $me);
    }
    $countsNow = flow_inkorg_saved_view_plan_counts_auto($countsNow, $box);
    $bag['counts'] = $countsNow;
    // Felsökning av räknarna (#1381): bara tal och ja/nej, visas bara när flow_inkorg_diag_ok() släpper igenom.
    $dbgNum = static fn (array $c): string => (int) ($c['v-inkorg'] ?? -1) . '/' . (int) ($c['v-information'] ?? -1) . '/' . (int) ($c['vantar'] ?? -1);
    $GLOBALS['_FLOW_IX_COUNTS_DBG'] = 'pre=' . $dbgNum($dbgPre) . ' post=' . $dbgNum($countsNow) . ' me=' . ($me !== '' ? 1 : 0)
        . ' stamp=' . ($histStore instanceof FlowPdoInkorgStore && $histStore->listStamp() !== '' ? 1 : 0)
        . ' light=' . (is_array($countLight) ? count($countLight) : (is_array($light) ? count($light) : -1)) . ' total=' . (int) $total;
    // Öppna vyn: listans total (Historik för Klart) vinner över planräknaren.
    if ($vyId !== '' && $pagedExact && $scope !== 'egna' && $sok === '' && $typ === '' && $ko === '' && $produkt === ''
        && isset($countsNow[$vyId]) && (int) $countsNow[$vyId] !== $total) {
        $countsNow[$vyId] = $total;
        $bag['counts'] = $countsNow;
    }
    if ($vyId !== '' && $total > 0 && (int) ($countsNow[$vyId] ?? -1) === 0) {
        $countsNow[$vyId] = $total;
        $bag['counts'] = $countsNow;
    }
    if ($vyId === 'klart' && array_key_exists('klart', $countsNow)) {
        $countsNow['v-historik'] = (int) $countsNow['klart'];
        $bag['counts'] = $countsNow;
    }
    flow_inkorg_trace_note(['rows' => count($rows), 'light' => is_array($light) ? count($light) : null]);
    $html = flow_inkorg_fast_list_html($rows, $highlight, $me, $keep, $staff, $page, $pages, $othersFrom, $vyId);
    $range = flow_inkorg_fast_range(count($rows), $total, $pages, $typ !== '' || $sok !== '');
    $GLOBALS['_FLOW_INKORG_UNREAD'] = (int) $bag['unread'];
    if (!$sql) {
        flow_inkorg_fast_swr_write($key, [
            'at' => time(),
            'fp' => $fp,
            'html' => $html,
            'range' => $range,
            'total' => $total,
            'pages' => $pages,
            'page' => $page,
            'counts' => $bag['counts'],
            'unread' => $bag['unread'],
            'sources' => $bag['sources'],
            'search_widened' => $widened,
            'queues' => $queues,
        ]);
    }
    $open = $part === 'list' ? null : flow_inkorg_fast_open($openId);
    $panel = [];
    if (is_array($open)) {
        $panel = $sql ? flow_inkorg_sql_related($open) : $light;
    }

    return [
        'vyId' => $vyId,
        'view' => $view,
        'box' => $box,
        'me' => $me,
        'menu' => $menu,
        'html' => $html,
        'range' => $range,
        'total' => $total,
        'pages' => $pages,
        'page' => $page,
        'stale' => 0,
        'counts' => $bag['counts'],
        'counts_fresh' => (int) ($bag['fresh'] ?? 0),
        'sources' => $bag['sources'],
        'open' => $open,
        'panel' => $panel,
        'filtered' => $typ !== '' || $sok !== '' || $ko !== '' || $produkt !== '',
        'typ' => $typ,
        'scope' => $scope,
        'ko' => $ko,
        'produkt' => $produkt,
        'queues' => $queues,
        'search_widened' => $widened,
        'q' => $sok,
        'staff' => $staff,
    ];
}
