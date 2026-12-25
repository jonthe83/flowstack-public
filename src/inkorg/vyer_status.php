<?php

declare(strict_types=1);

/**
 * Trådstatus, vyer, vy-poster och trådmatchning.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Status som meny och lista använder.
 * Osäker Help Scout-import: de 20 senaste mejlen per bolag är öppna, resten stängda.
 */
function flow_inkorg_thread_status(array $t): string
{
    $stored = (string) ($t['status'] ?? '');
    if (!flow_inkorg_is_hs_import($t)) {
        return $stored === '' ? 'open' : $stored;
    }
    if (flow_inkorg_hs_closed_marker($t)) {
        return 'closed';
    }
    if (!flow_inkorg_hs_status_uncertain($t)) {
        return $stored === '' ? 'open' : $stored;
    }
    $id = (string) ($t['id'] ?? '');
    $cap = flow_inkorg_hs_open_cap();
    if ($id !== '' && isset($cap['closed'][$id])) {
        return 'closed';
    }
    if ($id !== '' && isset($cap['open'][$id])) {
        return 'open';
    }

    return 'closed';
}

/**
 * Gemensam status för meny och lista.
 * Arbetsvyer och typ-/produktfilter: Öppen, plus Parkerad vars datum har passerat.
 * Stängda och raderade syns i Historik. Ren status closed (vyn Stängda) träffar inget.
 * En blandad statuslista som även innehåller closed är ett uppslag och lämnas kvar.
 * Ren textsökning också.
 * Osäker importerad status följer flow_inkorg_thread_status.
 */
function flow_inkorg_inbox_status_ok(array $t, array $f, ?int $now = null): bool
{
    $status = flow_inkorg_thread_status($t);
    $closed = $status === 'closed';
    $deleted = !empty($t['deleted']);
    // Skräp-knappen stänger ärendet. Vyn Skräp ska ändå visa det. Andra typchip döljer stängda.
    $types = array_values(array_map('strval', (array) ($f['types'] ?? [])));
    $labelType = flow_inkorg_type_new((string) ($t['labels']['type'] ?? ''));
    if ($types === ['Skräp'] && $labelType === 'Skräp' && $closed && !$deleted && empty($f['historik']) && empty($f['deleted'])) {
        return true;
    }
    // Typchip på en arbetsvy döljer stängda. I Historik ska samma chip träffa stängda och raderade.
    if (flow_inkorg_filter_has_kind($f) && ($closed || $deleted) && empty($f['historik']) && empty($f['deleted'])) {
        return false;
    }
    if (!empty($f['historik']) || !empty($f['deleted'])) {
        return true;
    }
    $want = array_values(array_map('strval', (array) ($f['status'] ?? [])));
    if (in_array('closed', $want, true)) {
        // Bara status closed är vyn Stängda. De ärendena hör hemma i Historik.
        // En blandad statuslista (öppen + stängd) är ett uppslag och lämnas kvar.
        return array_diff($want, ['closed']) !== [];
    }
    $limits = $want !== []
        || array_key_exists('show', $f)
        || flow_inkorg_filter_has_kind($f)
        || (string) ($f['assignee'] ?? '') !== ''
        || !empty($f['review'])
        || !empty($f['awaiting_quote'])
        || (array) ($f['types_not'] ?? []) !== [];
    if (!$limits) {
        return true;
    }
    if ($deleted || $closed) {
        return false;
    }
    $parked = in_array($status, ['waiting_customer', 'waiting_supplier'], true);
    $due = $parked && flow_inkorg_park_date_passed($t, $now);
    if (flow_inkorg_filter_is_park_view($f)) {
        if ($deleted || $closed || flow_inkorg_case_is_closed($t)) {
            return false;
        }

        return $parked && !$due && in_array($status, $want, true);
    }

    return $status === 'open' || $status === '' || $due;
}

/**
 * Importerade rader som träffar vyn. Samma funktion för tal och lista.
 * flow_hs_import_count ligger i importfilen och kan inte bytas ut medan importen kör.
 * Den äldre träffen där ser inte show-filtret och inte det beräknade öppna taket,
 * så Service blev lika med hela indexet.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_import_matched(array $filter, ?int $now = null): array
{
    static $mem = [];
    $indexPath = function_exists('flow_hs_import_root') ? flow_hs_import_root() . '/index.jsonl' : '';
    $stamp = ($indexPath !== '' && is_file($indexPath)) ? ((string) filemtime($indexPath) . ':' . (string) filesize($indexPath)) : '0';
    $key = md5($stamp . (string) json_encode([$filter, $now]));
    if (isset($mem[$key])) {
        return $mem[$key];
    }
    if (function_exists('flow_inkorg_thread_overrides')) {
        flow_inkorg_thread_overrides();
    }
    $matched = [];
    if (!function_exists('flow_hs_import_index')) {
        $mem[$key] = [];

        return [];
    }
    $GLOBALS['_FLOW_HS_INDEX_FULL'] = (int) ($GLOBALS['_FLOW_HS_INDEX_FULL'] ?? 0) + 1;
    $prefetch = (string) ($filter['folder'] ?? '') !== 'historik' && function_exists('flow_inkorg_klassning_contacts_prefetch');
    // Batchar om 500 rader: bara träffarna behålls, så hela indexet och alla trådar ligger aldrig i minnet samtidigt.
    // Förhämtningen är en ren cache per adress, så batchning ger samma träffar.
    $flush = static function (array $built) use ($filter, $now, $prefetch, &$matched): void {
        if ($prefetch) {
            try {
                flow_inkorg_klassning_contacts_prefetch(array_map(static fn (array $item): array => $item['thread'], $built), true);
            } catch (Throwable $e) {
                flow_inkorg_trace_event('import_matched.prefetch_catch', $e);
            }
        }
        foreach ($built as $item) {
            if (flow_inkorg_thread_matches($item['thread'], $filter, $now)) {
                $matched[] = $item['row'];
            }
        }
    };
    $built = [];
    $rows = function_exists('flow_hs_import_index_iter') ? flow_hs_import_index_iter() : flow_hs_import_index()['by_id'];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $thread = function_exists('flow_hs_import_row_thread') ? flow_hs_import_row_thread($row) : [
            'id' => (string) ($row['id'] ?? ''),
            'import_source' => 'helpscout_import',
            'source' => 'helpscout_import',
            'status' => (string) ($row['status'] ?? ''),
            'company' => (string) ($row['company'] ?? ''),
            'labels' => is_array($row['labels'] ?? null) ? $row['labels'] : [],
            'tags' => array_values(array_map('strval', (array) ($row['tags'] ?? []))),
            'deleted' => !empty($row['deleted']),
            'assignee' => (string) ($row['assignee'] ?? ''),
        ];
        $built[] = ['row' => $row, 'thread' => $thread];
        if (count($built) >= 500) {
            $flush($built);
            $built = [];
        }
    }
    $flush($built);
    usort($matched, static fn(array $a, array $b): int => strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? '')));
    $mem[$key] = $matched;

    return $matched;
}

/**
 * Live och importerade träffar i en lista. Nyast först: raderingsdatum, annars
 * stängningsdatum, annars senaste mejl. Samma id en gång, live vinner.
 *
 * @return list<array{at: string, id: string, live: array<string, mixed>|null, import: array<string, mixed>|null}>
 */
function flow_inkorg_view_entries(array $threads, array $filter, ?int $now = null): array
{
    $filterT0 = microtime(true);
    if ((string) ($filter['folder'] ?? '') !== 'historik' && function_exists('flow_inkorg_klassning_contacts_prefetch')) {
        try {
            flow_inkorg_klassning_contacts_prefetch($threads, true);
        } catch (Throwable $e) {
            flow_inkorg_trace_event('view_entries.prefetch_catch', $e);
        }
    }
    $entries = [];
    $seen = [];
    foreach ($threads as $t) {
        if (!is_array($t)) {
            continue;
        }
        $id = (string) ($t['id'] ?? '');
        if ($id !== '') {
            $seen[$id] = true;
        }
        if (!flow_inkorg_thread_matches($t, $filter, $now)) {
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
    $imported = !empty($GLOBALS['_FLOW_INKORG_SKIP_IMPORT']) ? [] : flow_inkorg_import_matched($filter, $now);
    if (function_exists('flow_timing_span')) {
        flow_timing_span('import_match', microtime(true) - $importT0);
    }
    foreach ($imported as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? '');
        if ($id !== '' && isset($seen[$id])) {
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
    usort($entries, static function (array $a, array $b): int {
        if ($a['at'] !== $b['at']) {
            return $a['at'] < $b['at'] ? 1 : -1;
        }

        return strcmp($b['id'], $a['id']);
    });

    return $entries;
}

/** Menytal och listrader. Samma filter, samma träffar, inklusive importerad historik. */
function flow_inkorg_view_total(array $threads, array $filter, ?int $now = null): int
{
    $GLOBALS['_FLOW_INKORG_VIEW_TOTAL_CALLS'] = (int) ($GLOBALS['_FLOW_INKORG_VIEW_TOTAL_CALLS'] ?? 0) + 1;

    return count(flow_inkorg_view_entries($threads, $filter, $now));
}

/** @return array{live: list<array<string, mixed>>, import: array<string, mixed>, rows: list<array<string, mixed>>, total: int} */
function flow_inkorg_view_list(array $threads, array $filter, int $page = 1, int $size = 50, ?int $now = null): array
{
    $listT0 = microtime(true);
    $entries = flow_inkorg_view_entries($threads, $filter, $now);
    $size = max(1, $size);
    $total = count($entries);
    $pages = max(1, (int) ceil($total / $size));
    $page = max(1, min($pages, $page));
    $slice = array_slice($entries, ($page - 1) * $size, $size);
    $live = [];
    $importRows = [];
    $rows = [];
    foreach ($slice as $entry) {
        if (is_array($entry['live'])) {
            $live[] = $entry['live'];
            $rows[] = $entry['live'];
            continue;
        }
        $row = $entry['import'];
        if (!is_array($row)) {
            continue;
        }
        $stub = function_exists('flow_hs_import_stub_thread') ? flow_hs_import_stub_thread($row) : $row;
        $importRows[] = $stub;
        $rows[] = $stub;
    }

    if (function_exists('flow_timing_span')) {
        flow_timing_span('view_list', microtime(true) - $listT0);
    }

    return [
        'live' => $live,
        'import' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'rows' => $importRows],
        'rows' => $rows,
        'total' => $total,
    ];
}

/** Bolagsnyckel: äldre rader med branch räknas som branch överallt. */
function flow_inkorg_co_key(string $company): string
{
    return $company === 'branch' ? 'branch' : $company;
}

function flow_inkorg_thread_matches(array $t, array $f, ?int $now = null): bool
{
    if (flow_inkorg_is_junk($t)) {
        return (string) ($f['view'] ?? '') === 'skrappost' && flow_inkorg_view_matches_thread($t, $f, $now); // bara i sin egen vy
    }
    // Vytestet slår på de nya predikaten för typfilter. Avslagen global behåller mapparna.
    if (($GLOBALS['_FLOW_INKORG_NEW_VIEWS'] ?? null) === true && function_exists('flow_inkorg_view_matches_thread')) {
        return flow_inkorg_view_matches_thread($t, $f, $now);
    }
    // Steg 1: kontofilter – tråden måste tillhöra valt konto
    if (!empty($f['konto']) && function_exists('flow_inbox_thread_matches_account') && !flow_inbox_thread_matches_account($t, (string) $f['konto'])) {
        return false;
    }
    $q = trim((string) ($f['q'] ?? ''));
    $folder = (string) ($f['folder'] ?? '');
    // Sök i Inkorg (och andra arbetsmappar) tar med stängda träffar som ligger i Historik.
    if ($q !== '' && $folder !== '' && $folder !== 'historik' && empty($f['_flow_search_historik'])
        && function_exists('flow_inkorg_in_historik') && flow_inkorg_in_historik($t)) {
        $hist = $f;
        $hist['folder'] = 'historik';
        $hist['_flow_search_historik'] = true;

        return flow_inkorg_thread_matches($t, $hist, $now);
    }
    if ($folder !== '' && function_exists('flow_inkorg_folder_thread')) {
        if (!flow_inkorg_folder_thread($t, $folder)) {
            return false;
        }
        if (!empty($f['company']) && flow_inkorg_co_key((string) ($t['company'] ?? '')) !== flow_inkorg_co_key((string) $f['company'])) {
            return false;
        }
        if (!empty($f['q']) && !flow_inkorg_thread_search($t, (string) $f['q'])) {
            return false;
        }
        if (!function_exists('flow_inkorg_assignee_ok') || !flow_inkorg_assignee_ok($t, (string) ($f['assignee'] ?? ''))) {
            return false;
        }
        if (!flow_inkorg_match_type_offer_queue($t, $f)) {
            return false;
        }

        return true;
    }
    if (!flow_inkorg_inbox_status_ok($t, $f, $now)) {
        return false;
    }
    if (array_key_exists('show', $f)) {
        if (!flow_inkorg_view_matches_show($t, $f)) {
            return false;
        }
        if (!empty($f['company']) && flow_inkorg_co_key((string) ($t['company'] ?? '')) !== flow_inkorg_co_key((string) $f['company'])) {
            return false;
        }
        if (!empty($f['q']) && !flow_inkorg_thread_search($t, (string) $f['q'])) {
            return false;
        }
        if (!empty($f['type']) && ($t['labels']['type'] ?? '') !== $f['type']) {
            return false;
        }
        if (!empty($f['types']) && !in_array((string) ($t['labels']['type'] ?? ''), (array) $f['types'], true)) {
            return false;
        }
        if (!flow_inkorg_match_type_offer_queue($t, $f)) {
            return false;
        }

        return true;
    }
    // Papperskorgen visar bara raderade ärenden. Historik visar även stängda och raderade.
    if (empty($f['historik']) && !empty($f['deleted']) !== !empty($t['deleted'])) {
        return false;
    }
    if (!empty($f['company']) && flow_inkorg_co_key((string) ($t['company'] ?? '')) !== flow_inkorg_co_key((string) $f['company'])) {
        return false;
    }
    if (!empty($f['brand']) && ($t['brand'] ?? '') !== '' && $t['brand'] !== $f['brand']) {
        return false;
    }
    if (!empty($f['brand']) && ($t['brand'] ?? '') === '' && empty($f['brand_keep_unknown'])) {
        return false;
    }
    if (!empty($f['q']) && !flow_inkorg_thread_search($t, (string) $f['q'])) {
        return false;
    }
    if (!empty($f['historik'])) {
        // Sökning i Historik tar med öppen Help Scout-import. Mappen Klart gör det inte.
        $src = (string) ($t['import_source'] ?? '');
        if ($src === '' && (string) ($t['source'] ?? '') === 'helpscout_import') {
            $src = 'helpscout_import';
        }
        $openImportSearch = $src === 'helpscout_import' && $q !== '';
        $closed = function_exists('flow_inkorg_thread_status')
            ? flow_inkorg_thread_status($t) === 'closed'
            : (string) ($t['status'] ?? '') === 'closed';
        $inHistory = $openImportSearch || $closed || !empty($t['deleted']);
        if (!$inHistory) {
            return false;
        }
        if (!flow_inkorg_filter_has_kind($f)) {
            return true;
        }
    }
    $tags = flow_inkorg_effective_tags($t);
    if (!empty($f['tag']) && !in_array((string) $f['tag'], $tags, true)) {
        return false;
    }
    if (!empty($f['tags_any'])) {
        $prod = flow_inkorg_product_tag_ids();
        $hit = false;
        foreach ((array) $f['tags_any'] as $want) {
            if ($want === 'ingen' ? array_intersect($prod, $tags) === [] : in_array((string) $want, $tags, true)) {
                $hit = true;
            }
        }
        if (!$hit) {
            return false;
        }
    }
    if (!empty($f['types_not']) && in_array((string) ($t['labels']['type'] ?? ''), (array) $f['types_not'], true)) {
        return false;
    }
    $wantStatus = array_map('strval', (array) ($f['status'] ?? []));
    $governed = $wantStatus !== [] && !in_array('closed', $wantStatus, true) && empty($f['historik']) && empty($f['deleted']);
    if (!empty($f['status']) && !$governed && !in_array((string) ($t['status'] ?? ''), $wantStatus, true)) {
        return false;
    }
    if (!empty($f['types']) && !in_array((string) ($t['labels']['type'] ?? ''), (array) $f['types'], true)) {
        return false;
    }
    if (!empty($f['type']) && ($t['labels']['type'] ?? '') !== $f['type']) {
        return false;
    }
    if (!empty($f['priority']) && (int) ($t['labels']['priority'] ?? 0) !== (int) $f['priority']) {
        return false;
    }
    if (!empty($f['review']) && empty($t['needs_review'])) {
        return false;
    }
    $as = (string) ($f['assignee'] ?? '');
    if ($as !== '') {
        $me = function_exists('flow_who_me_person') ? (string) ((flow_who_me_person() ?? [])['id'] ?? '') : '';
        $cur = (string) ($t['assignee'] ?? '');
        if ($as === 'none' && $cur !== '') {
            return false;
        }
        if ($as === 'me' && ($me === '' || strcasecmp($cur, $me) !== 0)) {
            return false;
        }
        if (!in_array($as, ['none', 'me'], true) && strcasecmp($cur, $as) !== 0) {
            return false;
        }
    }
    if (!empty($f['awaiting_quote']) && !flow_inkorg_awaiting_quote($t)) {
        return false;
    }
    if (!flow_inkorg_match_type_offer_queue($t, $f)) {
        return false;
    }
    return true;
}
