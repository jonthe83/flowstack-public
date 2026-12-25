<?php

declare(strict_types=1);

/**
 * Räknarcache: läsning, skrivning, räkning och sidräkningar.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}|null */
function flow_inkorg_fast_count_read(string $key): ?array
{
    $bag = null;
    $from = 'miss';
    $mode = flow_inkorg_count_mode();
    $rejected = '';
    // En påse utan läge, eller räknad i ett annat läge, är från före bytet. Den är en miss.
    $usable = static function (mixed $hit) use ($mode, &$rejected): bool {
        if (!is_array($hit) || !isset($hit['counts']) || !is_array($hit['counts'])) {
            return false;
        }
        if ((string) ($hit['mode'] ?? '') !== $mode || (string) ($hit['ver'] ?? '') !== FLOW_INKORG_COUNT_VER) {
            $rejected = (string) ($hit['mode'] ?? '') === '' ? 'no-mode' : 'mode:' . (string) $hit['mode'];

            return false;
        }

        return true;
    };
    if (function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch('flow_ixc_' . $key, $ok);
        if ($ok && $usable($hit)) {
            $bag = $hit;
            $from = 'apcu';
        }
    }
    if ($bag === null) {
        $store = flow_inkorg_fast_count_store();
        if ($store instanceof FlowPdoInkorgStore) {
            $hit = $store->countCacheGet($key, 6 * 3600);
            if ($usable($hit)) {
                $bag = $hit;
                $from = 'sql';
            }
        }
    }
    if ($bag === null) {
        flow_inkorg_count_trace(['key' => substr($key, 0, 8), 'mode' => $mode, 'from' => 'miss', 'rejected' => $rejected]);

        return null;
    }
    $age = time() - (int) ($bag['at'] ?? 0);
    $bag['fresh'] = ($age >= 0 && (int) ($bag['at'] ?? 0) > 0 && $age <= FLOW_INKORG_COUNT_TTL) ? 1 : 0;
    $bag['unread'] = (int) ($bag['unread'] ?? 0);
    $bag['sources'] = is_array($bag['sources'] ?? null) ? $bag['sources'] : [];
    $bag['at'] = (int) ($bag['at'] ?? 0);
    flow_inkorg_count_trace([
        'key' => substr($key, 0, 8),
        'mode' => $mode,
        'from' => $from,
        'age' => $bag['at'] > 0 ? max(0, time() - $bag['at']) : -1,
        'fresh' => (int) $bag['fresh'],
    ]);

    return $bag;
}

/** @param array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh?: int, at?: int} $bag */
function flow_inkorg_fast_count_write(string $key, array $bag): void
{
    $bag['at'] = time();
    $bag['fresh'] = 1;
    $bag['mode'] = flow_inkorg_count_mode();
    $bag['ver'] = FLOW_INKORG_COUNT_VER;
    if (function_exists('apcu_store')) {
        apcu_store('flow_ixc_' . $key, $bag, 6 * 3600);
    }
    $store = flow_inkorg_fast_count_store();
    if ($store instanceof FlowPdoInkorgStore) {
        $store->countCachePut($key, $bag);
    }
}

/**
 * Vykortens tal. $compute false läser bara MySQL/APCu och returnerar direkt.
 * Räkningen körs i ix_part=counts, aldrig i en klick-hämtning.
 *
 * @param list<array<string, mixed>> $light
 * @param list<array<string, mixed>> $menu
 * @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}
 */
function flow_inkorg_fast_counts(array $light, array $menu, string $box, string $me, bool $compute = false): array
{
    $t0 = microtime(true);
    $key = flow_inkorg_fast_count_key($menu, $box, $me);
    static $mem = [];
    if (!empty($GLOBALS['_FLOW_IXC_MEM_RESET'])) {
        // Proben kör flera delanrop i samma process. Varje del ska börja som ett eget anrop.
        $mem = [];
        unset($GLOBALS['_FLOW_IXC_MEM_RESET']);
    }
    $force = !empty($GLOBALS['_FLOW_INKORG_COUNT_FORCE']);
    if (!$force && isset($mem[$key]) && is_array($mem[$key]) && ($compute === false || !empty($mem[$key]['fresh']))) {
        flow_inkorg_count_trace(['key' => substr($key, 0, 8), 'mode' => flow_inkorg_count_mode(), 'from' => 'mem', 'fresh' => (int) ($mem[$key]['fresh'] ?? 0)]);
        if (function_exists('flow_timing_span')) {
            flow_timing_span('fast_counts', microtime(true) - $t0);
        }

        return $mem[$key];
    }
    $cached = flow_inkorg_fast_count_read($key);
    if (!$force && is_array($cached) && ($compute === false || !empty($cached['fresh']))) {
        $sources = is_array($GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] ?? null) ? $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] : [];
        if ($sources !== []) {
            $cached['sources'] = $sources;
        }
        $mem[$key] = $cached;
        if (function_exists('flow_timing_span')) {
            flow_timing_span('fast_counts', microtime(true) - $t0);
        }

        return $cached;
    }
    if ($compute === false) {
        $sources = is_array($GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] ?? null) ? $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] : [];
        $counts = [];
        $unread = 0;
        $at = 0;
        if (is_array($cached)) {
            $counts = is_array($cached['counts'] ?? null) ? $cached['counts'] : [];
            $unread = (int) ($cached['unread'] ?? 0);
            if ($sources === [] && is_array($cached['sources'] ?? null)) {
                $sources = $cached['sources'];
            }
            $at = (int) ($cached['at'] ?? 0);
        }
        $empty = ['counts' => $counts, 'unread' => $unread, 'sources' => $sources, 'fresh' => 0, 'at' => $at];
        $mem[$key] = $empty;
        if (function_exists('flow_timing_span')) {
            flow_timing_span('fast_counts', microtime(true) - $t0);
        }

        return $empty;
    }
    flow_inkorg_compute_mark('fast_counts');
    $GLOBALS['_FLOW_INKORG_COUNT_COMPUTE'] = (int) ($GLOBALS['_FLOW_INKORG_COUNT_COMPUTE'] ?? 0) + 1;
    $counts = flow_inkorg_view_count_menu($light, $menu, $box, $me);
    // Märket följer Att göra-planen (samma urval som vyn), inte den gamla mappen.
    $unreadPlan = flow_inkorg_view_plan_from_filter(flow_inkorg_view_att_gora_filter($box, $me));
    $unread = 0;
    foreach ($light as $t) {
        if (!is_array($t) || !flow_inkorg_view_plan_matches($t, $unreadPlan) || !flow_inkorg_is_unread($t, $me)) {
            continue;
        }
        $unread++;
    }
    // Utan SQL-lager är menyns Att göra mappfiltret, och planen i minnet kan ge fler ärenden
    // (inkorg_folder_counts: ett Information-ärende som planen räknar). Märket får inte passera menyn.
    if (!flow_inkorg_use_sql()) {
        $unread = min($unread, (int) ($counts['v-inkorg'] ?? PHP_INT_MAX));
    }
    $sources = is_array($GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] ?? null) ? $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] : [];
    $bag = ['counts' => $counts, 'unread' => $unread, 'sources' => $sources, 'fresh' => 1, 'at' => time()];
    // Raderna lästes tomma (lås, tom stämpel, DB-fel) men listan har öppna trådar: en nollpåse skrivs aldrig, den förra består.
    if ($light === [] && flow_inkorg_counts_all_zero($bag) && flow_inkorg_list_open_count_noddl($box) > 0) {
        $keep = is_array($cached) && !flow_inkorg_counts_all_zero($cached) ? $cached : $bag;
        $keep['fresh'] = 0;
        $mem[$key] = $keep;

        return $keep;
    }
    flow_inkorg_fast_count_write($key, $bag);
    $mem[$key] = $bag;
    if (function_exists('flow_timing_span')) {
        flow_timing_span('fast_counts', microtime(true) - $t0);
    }

    return $bag;
}

/**
 * Vykort från cachen. Klick och sidritning räknar inte om, även om talen är gamla.
 *
 * @param list<array<string, mixed>> $menu
 * @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}
 */
function flow_inkorg_fast_counts_ready(array $menu, string $box, string $me): array
{
    return flow_inkorg_fast_counts([], $menu, $box, $me, false);
}

/**
 * Sidan läser cachen. En träff ritas även om den är gammal eller saknar en mapp.
 * Saknas cachen helt och listan redan är laddad räknas arbetsmapparna på de raderna
 * och Historik med COUNT. Den påsen skrivs inte. ix_part=counts fyller importen.
 *
 * @param list<array<string, mixed>> $menu
 * @param list<array<string, mixed>>|null $light
 * @return array{counts: array<string, int>, unread: int, sources: array<string, int>, fresh: int, at: int}
 */
function flow_inkorg_page_counts(array $menu, string $box, string $me, ?array $light = null): array
{
    $ready = flow_inkorg_fast_counts_ready($menu, $box, $me);
    $counts = is_array($ready['counts'] ?? null) ? $ready['counts'] : [];
    $zeros = flow_inkorg_counts_all_zero($ready);
    $discard = $zeros && flow_inkorg_list_open_count_noddl($box) > 0;
    if ($discard) {
        $counts = [];
        $ready['at'] = 0;
        $ready['fresh'] = 0;
        flow_inkorg_counts_note('discard', $ready);
    }
    if (!$discard && (int) ($ready['at'] ?? 0) > 0 && $counts !== [] && !$zeros) {
        flow_inkorg_counts_note('warm', $ready);
        if ($light !== null) {
            $ready['counts'] = flow_inkorg_counts_fill_missing($counts, $menu, $box, $me, $light);
        }
        $ready['counts'] = flow_inkorg_counts_publish($ready, $box, is_array($light) ? $light : [])['counts'];
        $ready['counts'] = flow_inkorg_counts_repair_historik($ready['counts'], $menu, $box, $me);

        return $ready;
    }
    if ($light === null) {
        $light = flow_inkorg_page_count_light($box);
    }
    if (!$discard) {
        flow_inkorg_counts_note('cold', $ready);
    }
    $from = flow_inkorg_page_counts_from_light($menu, $box, $me, $light);
    $from = flow_inkorg_counts_publish($from, $box, $light);
    // Alla tal 0 men listan har öppna rader (stämpel och arbetsrader saknas): räkna direkt mot inkorg_list, samma plan som
    // listan. Aldrig 0 när listan har trådar (#1381). Påsen skrivs inte.
    if ($light === [] && flow_inkorg_counts_all_zero($from) && function_exists('flow_inkorg_view_badge_overlay') && flow_inkorg_list_open_count_noddl($box) > 0) {
        $from['counts'] = flow_inkorg_view_badge_overlay(is_array($from['counts'] ?? null) ? $from['counts'] : [], $box, $me, true);
    }
    $from['counts'] = flow_inkorg_counts_repair_historik(is_array($from['counts'] ?? null) ? $from['counts'] : [], $menu, $box, $me);

    return $from;
}

/**
 * Arbetsrader när sidans cache saknas. Tom lista lämnas tom. Ingen ombyggnad.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_page_count_light(string $box): array
{
    if ($box === '' || !function_exists('flow_inkorg_use_sql') || !flow_inkorg_use_sql() || !function_exists('flow_inkorg_pdo_store')) {
        return [];
    }
    $store = flow_inkorg_pdo_store();
    if (!$store instanceof FlowPdoInkorgStore) {
        flow_inkorg_trace_event('page_count_light.store_null');

        return [];
    }
    try {
        return $store->listWorking($box);
    } catch (Throwable $e) {
        flow_inkorg_trace_event('page_count_light.catch', $e);

        return [];
    }
}
