<?php

declare(strict_types=1);

/**
 * Importer, flikräkning, hook och uppdatering av räkningar.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kopior som inte redan ligger i SQL. Bara bolag som sköts i Help Scout.
 * Bara explicit öppna batteri- och laddärenden till Kim. Allt annat stannar i Historik.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function flow_inkorg_fast_with_imports(array $rows, string $box): array
{
    if ($box === '' || !function_exists('flow_inkorg_company_live') || flow_inkorg_company_live($box)) {
        return $rows;
    }
    $extra = flow_inkorg_fast_import_threads($box);
    if ($extra === []) {
        return $rows;
    }
    $seen = [];
    foreach ($rows as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id !== '') {
            $seen[$id] = true;
        }
    }
    foreach ($extra as $thread) {
        $id = (string) ($thread['id'] ?? '');
        if ($id !== '' && isset($seen[$id])) {
            continue;
        }
        $rows[] = $thread;
        if ($id !== '') {
            $seen[$id] = true;
        }
    }

    return $rows;
}

function flow_inkorg_fast_row_is_import(array $row): bool
{
    $source = (string) ($row['import_source'] ?? '');
    if ($source === '') {
        $source = (string) ($row['source'] ?? '');
    }
    if ($source === 'helpscout_import' || (defined('FLOW_HS_IMPORT_SOURCE') && $source === FLOW_HS_IMPORT_SOURCE)) {
        return true;
    }
    $id = (string) ($row['id'] ?? '');

    return preg_match('/^hsi-[a-f0-9]{16}$/', $id) === 1;
}

/**
 * Tal per flik. imports är andelen från arkivet, open_imports den andel som är explicit öppna.
 *
 * @param list<array<string, mixed>> $rows
 * @return array{total: int, imports: int, open_imports: int}
 */
function flow_inkorg_fast_tab_numbers(array $rows): array
{
    $imports = 0;
    $openImports = 0;
    foreach ($rows as $row) {
        if (!is_array($row) || !flow_inkorg_fast_row_is_import($row)) {
            continue;
        }
        $imports++;
        if (array_key_exists('status', $row) && (string) $row['status'] === 'open') {
            $openImports++;
        }
    }

    return ['total' => count($rows), 'imports' => $imports, 'open_imports' => $openImports];
}

/**
 * inkorg.counts. Hela boxen, inte en person. Bara tal.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_counts_hook(array $input): array
{
    $prevPart = $GLOBALS['_FLOW_INKORG_PART'] ?? null;
    if ($prevPart === null || $prevPart === '') {
        $GLOBALS['_FLOW_INKORG_PART'] = 'counts';
    }
    try {
        return flow_inkorg_counts_hook_run($input);
    } finally {
        if ($prevPart === null) {
            unset($GLOBALS['_FLOW_INKORG_PART']);
        } else {
            $GLOBALS['_FLOW_INKORG_PART'] = $prevPart;
        }
    }
}

/**
 * inkorg.counts. Hela boxen, inte en person. Bara tal.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_counts_hook_run(array $input): array
{
    $raw = (string) ($input['box'] ?? '');
    $box = function_exists('flow_normalize_company') ? (flow_normalize_company($raw) ?? '') : trim($raw);
    if (!in_array($box, function_exists('flow_inkorg_known_boxes') ? flow_inkorg_known_boxes() : flow_company_scan_ids(), true)) {
        return ['ok' => false, 'error' => 'box'];
    }
    $boxAllowed = !function_exists('flow_company_allowed') || flow_company_allowed($box);
    if (!$boxAllowed) {
        return ['ok' => false, 'error' => 'box'];
    }
    $menu = function_exists('flow_inkorg_folder_views') ? flow_inkorg_folder_views() : [];
    $light = flow_inkorg_fast_working_light($box);
    $tabs = [];
    foreach ($menu as $view) {
        if (!is_array($view)) {
            continue;
        }
        $id = (string) ($view['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $filter = (array) ($view['filter'] ?? []) + ['company' => $box];
        if ((string) ($filter['folder'] ?? '') === 'historik') {
            $store = flow_inkorg_fast_count_store();
            $sqlTotal = $store instanceof FlowPdoInkorgStore ? $store->countHistorik($box) : 0;
            $imported = function_exists('flow_hs_import_store_historik_rows') ? flow_hs_import_store_historik_rows($box) : [];
            $ids = [];
            foreach ($imported as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') !== '') {
                    $ids[] = (string) $row['id'];
                }
            }
            $present = [];
            if ($store instanceof FlowPdoInkorgStore && $ids !== []) {
                foreach ($store->existingIds($ids) as $have) {
                    $present[$have] = true;
                }
            }
            $rows = [];
            foreach ($imported as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowId = (string) ($row['id'] ?? '');
                if ($rowId !== '' && isset($present[$rowId])) {
                    continue;
                }
                $thread = function_exists('flow_hs_import_row_thread') ? flow_hs_import_row_thread($row) : $row;
                if (!function_exists('flow_inkorg_thread_matches') || !flow_inkorg_thread_matches($thread, $filter)) {
                    continue;
                }
                $rows[] = $row;
            }
            $numbers = flow_inkorg_fast_tab_numbers($rows);
            $numbers['total'] += $sqlTotal;
            $tabs[$id] = $numbers;
            continue;
        }
        $matched = [];
        foreach ($light as $thread) {
            if (!is_array($thread) || !function_exists('flow_inkorg_thread_matches') || !flow_inkorg_thread_matches($thread, $filter)) {
                continue;
            }
            $matched[] = $thread;
        }
        $tabs[$id] = flow_inkorg_fast_tab_numbers($matched);
    }

    return ['ok' => true, 'box' => $box, 'tabs' => $tabs];
}

/**
 * Flikpåsen plus sidomenyns vyer. Importarkivet läses inte för chippen.
 *
 * @param array{counts?: array<string, int>, unread?: int, sources?: array<string, int>, fresh?: int, at?: int, settled?: int} $bag
 * @param list<array<string, mixed>> $light
 * @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}
 */
function flow_inkorg_counts_publish(array $bag, string $box, array $light = []): array
{
    $counts = is_array($bag['counts'] ?? null) ? $bag['counts'] : [];
    $counts = flow_inkorg_menu_counts_merge($counts, $light, $box);
    $me = function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '';
    if (function_exists('flow_inkorg_view_badge_overlay')) {
        $counts = flow_inkorg_view_badge_overlay($counts, $box, $me);
    }
    $counts = flow_inkorg_saved_view_plan_counts_auto($counts, $box);
    $bag['counts'] = $counts;
    $bag['sources'] = is_array($bag['sources'] ?? null) ? $bag['sources'] : [];
    $bag['fresh'] = (int) ($bag['fresh'] ?? 0);
    $bag['at'] = (int) ($bag['at'] ?? 0);

    return $bag;
}

/** Bakgrund: fyller vykortens tal. Anropas inte från en klick-hämtning. */
function flow_inkorg_fast_counts_refresh(): array
{
    $prev = $GLOBALS['_FLOW_INKORG_PART'] ?? null;
    $GLOBALS['_FLOW_INKORG_PART'] = 'counts';
    try {
        $views = flow_inkorg_views();
        $me = flow_inkorg_me_id();
        $box = flow_inkorg_box();
        $publish = static function (array $bag, array $light = []) use ($box): array {
            return flow_inkorg_counts_publish($bag, $box, $light);
        };
        $vyId = flow_inkorg_requested_view((string) ($_GET['view'] ?? $_GET['vy'] ?? ''), $views, $me);
        $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';
        $menu = function_exists('flow_inkorg_fast_scope_menu')
            ? flow_inkorg_fast_scope_menu($scope)
            : (function_exists('flow_inkorg_folder_views')
                ? flow_inkorg_folder_views()
                : flow_inkorg_menu_views(flow_inkorg_company_views($views, $box), $vyId));
        unset($GLOBALS['_FLOW_INKORG_LIST_SYNC']);
        $key = flow_inkorg_fast_count_key($menu, $box, $me);
        $cached = flow_inkorg_fast_count_read($key);
        $countStore = flow_inkorg_fast_count_store();
        $needsList = $countStore instanceof FlowPdoInkorgStore && $countStore->listStamp() === '';
        if (!$countStore instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
            flow_inkorg_trace_event('counts_refresh.store_null');
        } elseif ($needsList) {
            flow_inkorg_trace_source('counts_refresh_needs_list');
        }
        $direct = [];
        $suspect = is_array($cached) && !empty($cached['fresh']) && flow_inkorg_counts_all_zero($cached) && empty($cached['settled']);
        if ($countStore instanceof FlowPdoInkorgStore && !$needsList && ($suspect || !is_array($cached) || empty($cached['fresh']))) {
            try {
                $direct = flow_inkorg_fast_working_light($box);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('counts_refresh.direct_light_catch', $e);
                $direct = [];
            }
        }
        if ($suspect && $direct === [] && flow_inkorg_list_open_count_noddl($box) === 0) {
            $cached['settled'] = 1;
            flow_inkorg_fast_count_write($key, $cached);

            return $publish($cached);
        }
        if (is_array($cached) && !empty($cached['fresh']) && !$needsList && !$suspect) {
            return $publish($cached);
        }
        if ($direct !== [] && !$needsList) {
            if ($suspect) {
                $GLOBALS['_FLOW_INKORG_COUNT_FORCE'] = true;
            }
            try {
                $bag = flow_inkorg_fast_counts_same($direct, $menu, $box, $me);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('counts_refresh.same_direct_catch', $e);
                if (is_array($cached)) {
                    $cached['fresh'] = 0;

                    return $publish($cached);
                }

                return $publish(['counts' => [], 'unread' => 0, 'sources' => [], 'fresh' => 0, 'at' => 0]);
            } finally {
                unset($GLOBALS['_FLOW_INKORG_COUNT_FORCE']);
            }

            return $publish($bag, $direct);
        }
        try {
            $light = flow_inkorg_fast_working_light($box);
        } catch (Throwable $e) {
            flow_inkorg_trace_event('counts_refresh.light_catch', $e);
            if (is_array($cached)) {
                $cached['fresh'] = 0;

                return $publish($cached);
            }

            return $publish(['counts' => [], 'unread' => 0, 'sources' => [], 'fresh' => 0, 'at' => 0]);
        }
        if (($GLOBALS['_FLOW_INKORG_LIST_SYNC'] ?? '') === 'locked') {
            if ($light !== []) {
                try {
                    return $publish(flow_inkorg_fast_counts_same($light, $menu, $box, $me), $light);
                } catch (Throwable $e) {
                    flow_inkorg_trace_event('counts_refresh.same_locked_catch', $e);
                    if (is_array($cached)) {
                        $cached['fresh'] = 0;

                        return $publish($cached, $light);
                    }
                }
            }
            if (is_array($cached)) {
                $cached['fresh'] = 0;

                return $publish($cached, $light);
            }

            return $publish(['counts' => [], 'unread' => 0, 'sources' => [], 'fresh' => 0, 'at' => 0], $light);
        }

        try {
            return $publish(flow_inkorg_fast_counts_same($light, $menu, $box, $me), $light);
        } catch (Throwable $e) {
            flow_inkorg_trace_event('counts_refresh.same_catch', $e);
            if (is_array($cached)) {
                $cached['fresh'] = 0;

                return $publish($cached, $light);
            }

            return $publish(['counts' => [], 'unread' => 0, 'sources' => [], 'fresh' => 0, 'at' => 0], $light);
        }
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_INKORG_PART']);
        } else {
            $GLOBALS['_FLOW_INKORG_PART'] = $prev;
        }
    }
}
