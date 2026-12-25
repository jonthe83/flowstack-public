<?php

declare(strict_types=1);

/**
 * Historik: poster, listning och köpåse.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Historik från listtabellen och stängda importrader. Öppna rader och partnerklassning körs inte.
 *
 * @param list<array<string, mixed>> $rows
 * @param list<array<string, mixed>> $imports
 * @return list<array{at: string, id: string, live: array<string, mixed>|null, import: array<string, mixed>|null}>
 */
function flow_inkorg_historik_entries(array $rows, array $imports, array $filter): array
{
    // Raderade ärenden hör till Historik/Klart. Utan flaggan kräver legacy-matcharen filter.deleted för dem och tappar raderna (#1484).
    $filter['historik'] = true;
    $filterT0 = microtime(true);
    $entries = [];
    $seen = [];
    foreach ($rows as $t) {
        if (!is_array($t)) {
            continue;
        }
        $id = (string) ($t['id'] ?? '');
        if ($id !== '') {
            $seen[$id] = true;
        }
        if (!flow_inkorg_thread_matches($t, $filter)) {
            continue;
        }
        $entries[] = [
            'at' => (string) ($t['updated_at'] ?? ''),
            'id' => $id,
            'live' => $t,
            'import' => null,
        ];
    }
    if (function_exists('flow_timing_span')) {
        flow_timing_span('folder_filter', microtime(true) - $filterT0);
    }
    $importT0 = microtime(true);
    foreach ($imports as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? '');
        if ($id !== '' && isset($seen[$id])) {
            continue;
        }
        $thread = function_exists('flow_hs_import_row_thread') ? flow_hs_import_row_thread($row) : $row;
        if (!flow_inkorg_thread_matches($thread, $filter)) {
            continue;
        }
        if ($id !== '') {
            $seen[$id] = true;
        }
        $entries[] = [
            'at' => (string) ($row['updated_at'] ?? ''),
            'id' => $id,
            'live' => null,
            'import' => $row,
        ];
    }
    if (function_exists('flow_timing_span')) {
        flow_timing_span('import_match', microtime(true) - $importT0);
    }
    usort($entries, static function (array $a, array $b): int {
        if ($a['at'] !== $b['at']) {
            return $a['at'] < $b['at'] ? 1 : -1;
        }

        return strcmp($b['id'], $a['id']);
    });

    return $entries;
}

/** @return array{live: list<array<string, mixed>>, import: array<string, mixed>, rows: list<array<string, mixed>>, total: int, search_widened: bool} */
function flow_inkorg_fast_historik_listed(FlowPdoInkorgStore $store, array $filter, int $page, int $size): array
{
    $allT0 = microtime(true);
    $backT0 = microtime(true);
    $store->backfillListStatus();
    if (function_exists('flow_timing_span')) {
        flow_timing_span('historik_backfill', microtime(true) - $backT0);
    }
    $company = (string) ($filter['company'] ?? '');
    $companies = $company === 'branch' ? ['branch', 'branch'] : ($company === '' ? [] : [$company]);
    $assignee = (string) ($filter['assignee'] ?? '');
    $meId = function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '';
    if (function_exists('flow_inkorg_list_scope') && flow_inkorg_list_scope() === 'egna' && function_exists('flow_egna_me_id')) {
        $meId = flow_egna_me_id();
    }
    if ($assignee === 'none-person') {
        $assignee = 'me';
        $meId = '';
    }
    $q = trim((string) ($filter['q'] ?? ''));
    $size = max(1, $size);
    // Samma tal som proben (historik_total_noddl). Webbläsningen kör ingen DDL:
    // ett fel i ensure fick förr importarkivet att bli 0 och Historik visade bara live-raderna.
    $countOf = static function (string $who, string $whoId) use ($company, $q): int {
        return flow_inkorg_historik_total_noddl($company, $who, $whoId, $q);
    };
    $widened = false;
    $total = $countOf($assignee, $meId);
    $entryFilter = $filter;
    if ($q !== '' && (string) ($filter['assignee'] ?? '') === 'me' && $total === 0) {
        $assignee = 'others';
        $total = $countOf($assignee, $meId);
        $widened = $total > 0;
        if ($widened) {
            $entryFilter['assignee'] = 'others';
        }
    }
    $pages = max(1, (int) ceil($total / $size));
    $page = max(1, min($pages, $page));
    $offset = ($page - 1) * $size;
    $need = $offset + $size;
    $liveKeys = $store->historikKeys($company, $need, 0, $assignee, $meId, $q);
    $importKeys = function_exists('flow_hs_import_historik_keys')
        ? flow_hs_import_historik_keys($store->pdo(), $companies, $need, $assignee, $meId, $q, false)
        : [];
    $merged = [];
    foreach ($liveKeys as $key) {
        $merged[] = ['at' => (string) ($key['at'] ?? ''), 'id' => (string) ($key['id'] ?? ''), 'src' => 'live'];
    }
    foreach ($importKeys as $key) {
        $merged[] = ['at' => (string) ($key['at'] ?? ''), 'id' => (string) ($key['id'] ?? ''), 'src' => 'import'];
    }
    usort($merged, static function (array $a, array $b): int {
        if ($a['at'] !== $b['at']) {
            return $a['at'] < $b['at'] ? 1 : -1;
        }

        return strcmp($b['id'], $a['id']);
    });
    $sliceKeys = array_slice($merged, $offset, $size);
    $liveIds = [];
    $importIds = [];
    foreach ($sliceKeys as $key) {
        if ($key['src'] === 'import') {
            $importIds[] = $key['id'];
        } else {
            $liveIds[] = $key['id'];
        }
    }
    $rows = flow_inkorg_fast_normalize_company($store->listRowsByIds($liveIds), $company);
    $imports = function_exists('flow_hs_import_rows_by_ids') ? flow_hs_import_rows_by_ids($store->pdo(), $importIds, false) : [];
    $listT0 = microtime(true);
    $entries = flow_inkorg_historik_entries($rows, $imports, $entryFilter);
    $slice = $entries;
    $live = [];
    $importRows = [];
    $out = [];
    foreach ($slice as $entry) {
        if (is_array($entry['live'])) {
            $live[] = $entry['live'];
            $out[] = $entry['live'];
            continue;
        }
        $row = $entry['import'];
        if (!is_array($row)) {
            continue;
        }
        $stub = function_exists('flow_hs_import_stub_thread') ? flow_hs_import_stub_thread($row) : $row;
        $importRows[] = $stub;
        $out[] = $stub;
    }
    if (function_exists('flow_timing_span')) {
        flow_timing_span('view_list', microtime(true) - $listT0);
        flow_timing_span('historik_page', microtime(true) - $allT0);
    }

    return [
        'live' => $live,
        'import' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'rows' => $importRows],
        'rows' => $out,
        'total' => $total,
        'search_widened' => $widened,
    ];
}

/**
 * Kötal från rader sidan redan har. Stängda tar Historik-talet när det är högre
 * (importen ligger inte i arbetsraderna).
 *
 * @param list<array<string, mixed>> $light
 * @param array<string, int> $counts
 * @return array<string, int>
 */
function flow_inkorg_fast_queue_bag(array $light, array $counts): array
{
    $queues = function_exists('flow_inkorg_queue_counts') ? flow_inkorg_queue_counts($light) : [];
    $hist = (int) ($counts['v-historik'] ?? 0);
    if ($hist > (int) ($queues['stangda'] ?? 0)) {
        $queues['stangda'] = $hist;
    }

    return $queues;
}

/** @param array<string, mixed> $a @param array<string, mixed> $b */
function flow_inkorg_fast_row_newer(array $a, array $b): int
{
    $at = (string) ($a['updated_at'] ?? '');
    $bt = (string) ($b['updated_at'] ?? '');
    if ($at !== $bt) {
        return $at < $bt ? 1 : -1;
    }

    return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
}
