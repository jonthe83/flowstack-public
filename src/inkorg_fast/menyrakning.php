<?php

declare(strict_types=1);

/**
 * Menyräkningar: sammanslagning, komplettering och likhet.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Historik 0 i cachen är en miss när COUNT ser stängda rader eller arkivet.
 *
 * @param array<string, int> $counts
 * @param list<array<string, mixed>> $menu
 * @return array<string, int>
 */
function flow_inkorg_counts_repair_historik(array $counts, array $menu, string $box, string $me): array
{
    foreach ($menu as $view) {
        if (!is_array($view)) {
            continue;
        }
        $id = (string) ($view['id'] ?? '');
        $filter = (array) ($view['filter'] ?? []);
        if ($id === '' || (string) ($filter['folder'] ?? '') !== 'historik') {
            continue;
        }
        // Klart sätts av overlayn med samma anrop (flow_inkorg_view_klart_total).
        if ($id === 'v-historik' && !empty($GLOBALS['_FLOW_KLART_SET'])) {
            continue;
        }
        $assignee = (string) ($filter['assignee'] ?? '');
        $who = $me;
        if ($assignee === 'none-person') {
            $assignee = 'me';
            $who = '';
        }
        $n = flow_inkorg_historik_total_noddl($box, $assignee, $who, trim((string) ($filter['q'] ?? '')));
        $cur = array_key_exists($id, $counts) ? (int) $counts[$id] : 0;
        // En gammal liten cache får inte dölja arkivet.
        if ($n > $cur) {
            $counts[$id] = $n;
        }
    }

    return $counts;
}

/**
 * Sidomenyns vyer (Sam L, Service, …) som saknas i flikpåsen.
 * Räknas på raderna sidan redan har, annars med COUNT mot inkorg_list.
 * Importarkivet läses inte.
 *
 * @param array<string, int> $counts
 * @param list<array<string, mixed>> $light
 * @return array<string, int>
 */
function flow_inkorg_menu_counts_merge(array $counts, array $light, string $box): array
{
    if ($box === '' || !function_exists('flow_inkorg_views') || !function_exists('flow_inkorg_menu_views') || !function_exists('flow_inkorg_company_views')) {
        return $counts;
    }
    $prevSkip = $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] ?? null;
    $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = true;
    try {
        return flow_inkorg_menu_counts_merge_rows($counts, $light, $box);
    } finally {
        if ($prevSkip === null) {
            unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
        } else {
            $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = $prevSkip;
        }
    }
}

/**
 * @param array<string, int> $counts
 * @param list<array<string, mixed>> $light
 * @return array<string, int>
 */
function flow_inkorg_menu_counts_merge_rows(array $counts, array $light, string $box): array
{
    $views = flow_inkorg_menu_views(flow_inkorg_company_views(flow_inkorg_views(), $box), '');
    $need = [];
    foreach ($views as $view) {
        if (!is_array($view)) {
            continue;
        }
        $id = (string) ($view['id'] ?? '');
        if ($id === '' || array_key_exists($id, $counts)) {
            continue;
        }
        $need[] = $view;
    }
    if ($need === []) {
        return $counts;
    }
    $store = null;
    if ($light === [] && function_exists('flow_inkorg_pdo_store') && function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
        $got = flow_inkorg_pdo_store();
        if ($got instanceof FlowPdoInkorgStore) {
            $store = $got;
        }
    }
    $pending = [];
    $still = [];
    foreach ($need as $view) {
        $id = (string) ($view['id'] ?? '');
        $filter = (array) ($view['filter'] ?? []) + ['company' => $box];
        if ((string) ($filter['folder'] ?? '') === 'historik' || !empty($filter['historik'])) {
            $counts[$id] = flow_inkorg_settings_historik_total($filter);
            continue;
        }
        if ($light !== [] && function_exists('flow_inkorg_view_total')) {
            $counts[$id] = flow_inkorg_view_total($light, $filter);
            continue;
        }
        if ($store instanceof FlowPdoInkorgStore) {
            $pending[] = [$id, $filter, $view];
            continue;
        }
        $still[] = $view;
    }
    if ($pending !== [] && $store instanceof FlowPdoInkorgStore) {
        $sqlCounts = [];
        try {
            $sqlCounts = $store->countMenuMatches(array_map(static fn (array $row): array => [$row[0], $row[1]], $pending));
        } catch (Throwable $e) {
            flow_inkorg_trace_event('menu_counts_merge.sql', $e);
            $sqlCounts = [];
        }
        $fallback = [];
        foreach ($pending as $row) {
            $id = (string) $row[0];
            $n = array_key_exists($id, $sqlCounts) ? (int) $sqlCounts[$id] : -1;
            if ($n < 0) {
                $fallback[] = $row[2];
                continue;
            }
            $counts[$id] = $n;
        }
        if ($fallback !== []) {
            try {
                $light = $store->listWorking($box);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('menu_counts_merge.catch', $e);
                $light = [];
            }
            if ($light !== [] && function_exists('flow_inkorg_view_total')) {
                foreach ($fallback as $view) {
                    if (!is_array($view)) {
                        continue;
                    }
                    $id = (string) ($view['id'] ?? '');
                    $filter = (array) ($view['filter'] ?? []) + ['company' => $box];
                    if ($id !== '') {
                        $counts[$id] = flow_inkorg_view_total($light, $filter);
                    }
                }
            } else {
                foreach ($fallback as $view) {
                    if (is_array($view)) {
                        $still[] = $view;
                    }
                }
            }
        }
    }
    if ($still === []) {
        return $counts;
    }
    foreach (flow_inkorg_settings_view_counts($still, true) as $id => $n) {
        if ((int) $n < 0 || array_key_exists((string) $id, $counts)) {
            continue;
        }
        $counts[(string) $id] = (int) $n;
    }

    return $counts;
}

/**
 * Mappar som saknas i cachen räknas på raderna sidan redan har. Historik med COUNT.
 *
 * @param array<string, int> $counts
 * @param list<array<string, mixed>> $menu
 * @param list<array<string, mixed>> $light
 * @return array<string, int>
 */
function flow_inkorg_counts_fill_missing(array $counts, array $menu, string $box, string $me, array $light): array
{
    $missing = [];
    foreach ($menu as $v) {
        if (!is_array($v)) {
            continue;
        }
        $id = (string) ($v['id'] ?? '');
        if ($id !== '' && !array_key_exists($id, $counts)) {
            $missing[] = $v;
        }
    }
    if ($missing === []) {
        return $counts;
    }
    $filled = flow_inkorg_page_counts_from_light($missing, $box, $me, $light, $counts);
    foreach ((array) ($filled['counts'] ?? []) as $id => $n) {
        if (!array_key_exists($id, $counts)) {
            $counts[$id] = (int) $n;
        }
    }

    return $counts;
}

/**
 * Arbetsmappar från rader som sidan redan har. Historik är en COUNT, inte importarkivet.
 * fresh och at är 0 så påsen inte blir en cacheträff.
 *
 * @param list<array<string, mixed>> $menu
 * @param list<array<string, mixed>> $light
 * @param array<string, int> $known vyer som redan har ett tal och inte ska räknas igen
 * @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}
 */
function flow_inkorg_page_counts_from_light(array $menu, string $box, string $me, array $light, array $known = []): array
{
    $need = [];
    foreach ($menu as $v) {
        if (!is_array($v)) {
            continue;
        }
        $id = (string) ($v['id'] ?? '');
        if ($id === '' || array_key_exists($id, $known)) {
            continue;
        }
        $need[] = $v;
    }
    $prevSkip = $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] ?? null;
    $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = true;
    try {
        $counts = flow_inkorg_view_count_menu($light, $need, $box, $me, !array_key_exists('granska', $known));
        $unreadFilter = ['folder' => 'inkorg', 'company' => $box];
        foreach ($menu as $v) {
            if (is_array($v) && (string) ($v['id'] ?? '') === 'v-inkorg') {
                $unreadFilter = (array) ($v['filter'] ?? []) + ['company' => $box];
            }
        }
        $unread = 0;
        foreach ($light as $t) {
            if (!is_array($t) || !flow_inkorg_thread_matches($t, $unreadFilter) || !flow_inkorg_is_unread($t, $me)) {
                continue;
            }
            $unread++;
        }
        $sources = is_array($GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] ?? null) ? $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] : [];

        return ['counts' => $counts, 'unread' => $unread, 'sources' => $sources, 'fresh' => 0, 'at' => 0];
    } finally {
        if ($prevSkip === null) {
            unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
        } else {
            $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = $prevSkip;
        }
    }
}

/**
 * Vykort och lista räknas på samma rader. Importarkivet läggs inte på en gång till.
 *
 * @param list<array<string, mixed>> $light
 * @param list<array<string, mixed>> $menu
 * @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}
 */
function flow_inkorg_fast_counts_same(array $light, array $menu, string $box, string $me): array
{
    $store = flow_inkorg_fast_count_store();
    $prevSkip = $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] ?? null;
    $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = true;
    if ($store instanceof FlowPdoInkorgStore) {
        $GLOBALS['_FLOW_INKORG_COUNT_HISTORIK'] = $store;
    }
    try {
        return flow_inkorg_fast_counts($light, $menu, $box, $me, true);
    } finally {
        unset($GLOBALS['_FLOW_INKORG_COUNT_HISTORIK']);
        if ($prevSkip === null) {
            unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
        } else {
            $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = $prevSkip;
        }
    }
}
