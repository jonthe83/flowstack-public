<?php

declare(strict_types=1);

/**
 * Arbetslistan: insamling, filter, importrader och sökning.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Arbetsrader som matchar filtret, nyast först, högst $limit stycken.
 * Nästa rad efter gränsen sätter more, så sidan inte läser hela mejlboxen.
 *
 * @param array<string, mixed> $filter
 * @return array{rows: list<array<string, mixed>>, more: bool}
 */
function flow_inkorg_fast_collect_working(FlowPdoInkorgStore $store, string $box, array $filter, int $limit): array
{
    $limit = max(0, $limit);
    // En rad extra, så en full sida kan stanna utan att läsa nästa batch.
    $batch = max(40, min(80, max($limit + 1, 1)));
    $beforeAt = '';
    $beforeId = '';
    $matched = [];
    $seen = [];
    $more = false;
    $sqlDone = false;
    $guard = 0;
    $q = trim((string) ($filter['q'] ?? ''));
    while ($guard < 500) {
        $guard++;
        $rows = flow_inkorg_fast_normalize_company($store->listWorking($box, $batch, $beforeAt, $beforeId), $box);
        if ($rows === []) {
            $sqlDone = true;
            break;
        }
        if (function_exists('flow_inkorg_klassning_contacts_prefetch')) {
            try {
                flow_inkorg_klassning_contacts_prefetch($rows, true);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('collect_working.prefetch_catch', $e);
            }
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $beforeAt = (string) ($row['_list_at'] ?? $row['updated_at'] ?? '');
            $beforeId = (string) ($row['_list_id'] ?? $row['id'] ?? '');
            unset($row['_list_at'], $row['_list_id']);
            $id = (string) ($row['id'] ?? '');
            if ($id !== '') {
                $seen[$id] = true;
            }
            if (!function_exists('flow_inkorg_thread_matches') || !flow_inkorg_thread_matches($row, $filter)) {
                continue;
            }
            if (count($matched) < $limit) {
                $matched[] = $row;
                continue;
            }
            $more = true;
            break 2;
        }
        if (count($rows) < $batch) {
            $sqlDone = true;
            break;
        }
    }
    if ($q !== '' && $limit > 0) {
        // Nyaste stängda träffarna kan ligga före öppna rader. De hämtas även när öppna sidan är full.
        $closed = flow_inkorg_fast_normalize_company($store->listHistorikMatching($box, $q, $limit + 1), $box);
        if (function_exists('flow_inkorg_klassning_contacts_prefetch') && $closed !== []) {
            try {
                flow_inkorg_klassning_contacts_prefetch($closed, true);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('collect_working.closed_prefetch_catch', $e);
            }
        }
        $closedRows = [];
        foreach ($closed as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id !== '' && isset($seen[$id])) {
                continue;
            }
            if (!function_exists('flow_inkorg_thread_matches') || !flow_inkorg_thread_matches($row, $filter)) {
                continue;
            }
            if ($id !== '') {
                $seen[$id] = true;
            }
            $closedRows[] = $row;
        }
        if (count($closed) > $limit) {
            $more = true;
        }
        if ($closedRows !== []) {
            $matched = array_merge($matched, $closedRows);
            usort($matched, 'flow_inkorg_fast_row_newer');
        }
        if (count($matched) > $limit) {
            $more = true;
            $matched = array_slice($matched, 0, $limit);
        }
    }
    $withImports = flow_inkorg_fast_with_imports($matched, $box);
    if ($withImports !== $matched) {
        $merged = [];
        foreach ($withImports as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (!function_exists('flow_inkorg_thread_matches') || !flow_inkorg_thread_matches($row, $filter)) {
                continue;
            }
            $merged[] = $row;
        }
        usort($merged, 'flow_inkorg_fast_row_newer');
        if (!$sqlDone || $more) {
            if (count($merged) > $limit) {
                $more = true;
                $merged = array_slice($merged, 0, $limit);
            }
        }
        $matched = $merged;
    } elseif ($sqlDone && !$more && count($matched) > $limit) {
        $more = true;
        $matched = array_slice($matched, 0, $limit);
    }

    return ['rows' => $matched, 'more' => $more];
}

/**
 * Mappfiltret Alla (eller inget) släpper igenom varje arbetsrad.
 * Då är COUNT samma tal som listan. Andra mappar klassas i PHP.
 *
 * @param array<string, mixed> $filter
 */
function flow_inkorg_fast_working_filter_is_all(array $filter): bool
{
    $folder = (string) ($filter['folder'] ?? '');
    if ($folder !== '' && $folder !== 'alla') {
        return false;
    }
    foreach (['q', 'type', 'offer', 'queue', 'assignee', 'tag'] as $key) {
        if (trim((string) ($filter[$key] ?? '')) !== '') {
            return false;
        }
    }

    return empty($filter['types']) && empty($filter['tags_any']) && empty($filter['status']);
}

/**
 * Importkopior som inte redan ligger i listtabellen och som matchar filtret.
 *
 * @param array<string, mixed> $filter
 * @return list<array<string, mixed>>
 */
function flow_inkorg_fast_unlisted_import_rows(FlowPdoInkorgStore $store, string $box, array $filter): array
{
    if ($box === '' || (function_exists('flow_inkorg_company_live') && flow_inkorg_company_live($box))) {
        return [];
    }
    $extra = flow_inkorg_fast_import_threads($box);
    if ($extra === []) {
        return [];
    }
    // Räkningen sätter SKIP_IMPORT så arkivet inte räknas två gånger. Statusen
    // på de olagrade raderna måste ändå följa samma öppna-tak som listan.
    $prevSkip = $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] ?? null;
    unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
    try {
        $ids = [];
        foreach ($extra as $thread) {
            if (is_array($thread) && (string) ($thread['id'] ?? '') !== '') {
                $ids[] = (string) $thread['id'];
            }
        }
        $present = array_fill_keys($store->existingIds($ids), true);
        $rows = [];
        foreach ($extra as $thread) {
            if (!is_array($thread)) {
                continue;
            }
            $id = (string) ($thread['id'] ?? '');
            if ($id !== '' && isset($present[$id])) {
                continue;
            }
            if (!function_exists('flow_inkorg_thread_matches') || !flow_inkorg_thread_matches($thread, $filter)) {
                continue;
            }
            $rows[] = $thread;
        }

        return $rows;
    } finally {
        if ($prevSkip === null) {
            unset($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']);
        } else {
            $GLOBALS['_FLOW_INKORG_SKIP_IMPORT'] = $prevSkip;
        }
    }
}

/**
 * @param array<string, mixed> $filter
 */
function flow_inkorg_fast_unlisted_import_matches(FlowPdoInkorgStore $store, string $box, array $filter): int
{
    return count(flow_inkorg_fast_unlisted_import_rows($store, $box, $filter));
}

/**
 * En sida av arbetsvyn. Första sidan har samma ordning som hela listan.
 * Alla räknas med COUNT. En ofullständig sida är inte totalen.
 *
 * @param array<string, mixed> $filter
 * @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int, exact: bool, search_widened: bool, others_from: int}
 */
function flow_inkorg_fast_working_listed(FlowPdoInkorgStore $store, string $box, array $filter, int $page, int $size): array
{
    $size = max(1, $size);
    $page = max(1, $page);
    $q = trim((string) ($filter['q'] ?? ''));
    if ($q !== '' && (string) ($filter['assignee'] ?? '') === 'me') {
        return flow_inkorg_fast_working_me_search($store, $box, $filter, $page, $size);
    }
    $offset = ($page - 1) * $size;
    $collected = flow_inkorg_fast_collect_working($store, $box, $filter, $offset + $size + 1);
    $found = $collected['rows'];
    $more = $collected['more'];
    $rows = array_slice($found, $offset, $size);
    $exact = !$more;
    if ($more) {
        $total = $offset + count($rows) + 1;
        $pages = $page + 1;
        if (flow_inkorg_fast_working_filter_is_all($filter)) {
            $sqlTotal = $store->countWorking($box) + flow_inkorg_fast_unlisted_import_matches($store, $box, $filter);
            if ($sqlTotal >= $offset + count($rows)) {
                $total = $sqlTotal;
                $pages = max(1, (int) ceil($total / $size));
                $exact = true;
            }
        }
    } else {
        $total = count($found);
        $pages = max(1, (int) ceil($total / $size));
        $page = min($page, $pages);
        $rows = array_slice($found, ($page - 1) * $size, $size);
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'pages' => max(1, $pages),
        'page' => $page,
        'exact' => $exact,
        'search_widened' => false,
        'others_from' => -1,
    ];
}

/**
 * Sök med «mina»: egna träffar först, sedan andras, utan att bygga hela träfflistan.
 *
 * @param array<string, mixed> $filter
 * @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int, exact: bool, search_widened: bool, others_from: int}
 */
function flow_inkorg_fast_working_me_search(FlowPdoInkorgStore $store, string $box, array $filter, int $page, int $size): array
{
    $size = max(1, $size);
    $page = max(1, $page);
    $offset = ($page - 1) * $size;
    $want = $offset + $size;
    $own = flow_inkorg_fast_collect_working($store, $box, $filter, $want + 1);
    $ownRows = $own['rows'];
    $ownMore = $own['more'];
    $ownCount = $ownMore ? $want + 1 : count($ownRows);
    $othersFrom = -1;
    $widened = false;
    $otherRows = [];
    $otherMore = false;
    $otherCount = 0;
    if ($ownCount <= $offset || ($ownCount < $want && !$ownMore)) {
        $wide = $filter;
        $wide['assignee'] = 'others';
        $otherNeed = $ownMore ? 1 : max(1, $want - count($ownRows) + 1);
        $other = flow_inkorg_fast_collect_working($store, $box, $wide, $otherNeed);
        $otherRows = $other['rows'];
        $otherMore = $other['more'];
        $otherCount = $otherMore ? $otherNeed : count($otherRows);
        if ($otherRows !== [] && count($ownRows) === 0 && !$ownMore) {
            $widened = true;
        }
    }
    $merged = array_merge($ownMore ? array_slice($ownRows, 0, $want) : $ownRows, $otherRows);
    $rows = array_slice($merged, $offset, $size);
    $exact = !$ownMore && !$otherMore;
    if ($exact) {
        $total = count($ownRows) + $otherCount;
        $pages = max(1, (int) ceil($total / $size));
        $page = min($page, $pages);
        $rows = array_slice($merged, ($page - 1) * $size, $size);
        $ownTotal = count($ownRows);
    } else {
        $total = $offset + count($rows) + 1;
        $pages = $page + 1;
        $ownTotal = $ownMore ? $want + 1 : count($ownRows);
    }
    if ($otherRows !== [] && $rows !== []) {
        $end = $offset + count($rows);
        if ($ownTotal <= $offset) {
            $othersFrom = 0;
        } elseif ($ownTotal < $end) {
            $othersFrom = $ownTotal - $offset;
        }
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'pages' => max(1, $pages),
        'page' => $page,
        'exact' => $exact,
        'search_widened' => $widened,
        'others_from' => $othersFrom,
    ];
}

/**
 * Kötal från SQL plus de få importkopior som inte redan ligger i listan.
 *
 * @param array<string, int> $counts
 * @return array<string, int>
 */
function flow_inkorg_fast_sql_queue_bag(FlowPdoInkorgStore $store, string $box, array $counts): array
{
    if (function_exists('flow_inkorg_view_queue_counts')) {
        return flow_inkorg_view_queue_counts($store, $box);
    }
    $me = function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    $queues = $store->queueCounts($box, $me);
    // Listan tar bara med importkopior för en Help Scout-box (unlisted_import_matches).
    // En live-box fick förr en kopia extra i chippet (Alla öppna 24 mot listans 23).
    $live = function_exists('flow_inkorg_company_live') && flow_inkorg_company_live($box);
    $extra = $live ? [] : flow_inkorg_fast_import_threads($box);
    if ($extra !== []) {
        $ids = [];
        foreach ($extra as $thread) {
            if (is_array($thread) && (string) ($thread['id'] ?? '') !== '') {
                $ids[] = (string) $thread['id'];
            }
        }
        $present = array_fill_keys($store->existingIds($ids), true);
        $fresh = [];
        foreach ($extra as $thread) {
            if (!is_array($thread)) {
                continue;
            }
            $id = (string) ($thread['id'] ?? '');
            if ($id !== '' && isset($present[$id])) {
                continue;
            }
            $fresh[] = $thread;
        }
        if ($fresh !== [] && function_exists('flow_inkorg_queue_counts')) {
            foreach (flow_inkorg_queue_counts($fresh) as $key => $n) {
                $queues[$key] = (int) ($queues[$key] ?? 0) + (int) $n;
            }
        }
    }
    $hist = (int) ($counts['v-historik'] ?? 0);
    if (function_exists('flow_inkorg_list_scope') && flow_inkorg_list_scope() === 'egna') {
        // Köflikarna gäller hela boxen (de leder till scope=allas). Under Egna är
        // v-historik personens tal, så Stängda räknas för boxen som Historik i Alla.
        $hist = flow_inkorg_historik_total_noddl($box);
    }
    if ($hist > (int) ($queues['stangda'] ?? 0)) {
        $queues['stangda'] = $hist;
    }

    return $queues;
}
