<?php

declare(strict_types=1);

/**
 * Uppvärmning av räknarcachen.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Fyller liststämpel, Filial-importens cache och vykort för båda scopen.
 * Sidträffen anropar inte det här.
 *
 * Med $deadline (tickens warm-steg): listan rättas inkrementellt eller i portioner (flow_inkorg_sql_list_catchup,
 * aldrig ett helbygge av alla mejl), och varje del kräver tid kvar. Det som inte hinns tas av nästa tick; alla delar är
 * idempotenta. Räknarna värms inte medan catch-upen är avbruten, så de inte publiceras som färska på en halvfärdig lista.
 * Utan $deadline (tester, hook) är beteendet det gamla.
 *
 * @return array{ok: bool, rebuilt: int}
 */
function flow_inkorg_tick_warm(?float $deadline = null): array
{
    $prevAllow = $GLOBALS['_FLOW_INKORG_ALLOW_REBUILD'] ?? null;
    $prevPart = $GLOBALS['_FLOW_INKORG_PART'] ?? null;
    $prevGet = $_GET;
    $prevPin = $GLOBALS['_FLOW_INKORG_BOX_PIN'] ?? null;
    if ($deadline === null) {
        $GLOBALS['_FLOW_INKORG_ALLOW_REBUILD'] = true;
    }
    $GLOBALS['_FLOW_INKORG_PART'] = 'tick';
    $before = (int) ($GLOBALS['_FLOW_INKORG_LIST_REBUILD'] ?? 0);
    $room = static fn (float $min): bool => $deadline === null || $deadline - microtime(true) >= $min;
    // Delstegen skrivs till tickens slow-rad när jobbet körs av flow_tick_inkorg_live (annars hoppas de över).
    $step = static function (string $name, float $sec): void {
        if (function_exists('flow_tick_inkorg_step') && is_array($GLOBALS['_FLOW_TICK_INKORG_STEPS'] ?? null)) {
            flow_tick_inkorg_step($GLOBALS['_FLOW_TICK_INKORG_STEPS'], $name, microtime(true) - $sec);
        }
    };
    try {
        $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
        $partial = false;
        if ($store instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
            $t = microtime(true);
            if ($deadline === null) {
                flow_inkorg_sql_list_sync($store, '');
            } elseif ($room(0.4)) {
                try {
                    $r = flow_inkorg_sql_list_catchup($store, $deadline);
                    // skip/locked: ingen catch-up denna tick, så en sentinel från förra tickens helbygge står kvar.
                    $partial = !empty($r['partial']) || in_array($r['mode'], ['skip', 'locked'], true);
                } catch (Throwable $e) {
                    $partial = true; // okänt läge: värm inga räknare på en lista som kan vara halvfärdig
                    if (function_exists('flow_log_app_error')) {
                        flow_log_app_error('inkorg', 'inkorg lista catch-up fel ' . $e::class, [ // bara klassnamnet: meddelandet kan bära id
                            'level' => 'error',
                            'fingerprint' => hash('sha256', 'inkorg-list-catchup|fel'),
                            'dedupe_seconds' => 600,
                            'path' => '/tick',
                        ]);
                    }
                }
            }
            // Helbygge under sentinel (även från en tidigare tick): räknarna värms först när det är klart.
            $partial = $partial || str_starts_with($store->listStamp(), FLOW_INKORG_CATCHUP_SENTINEL);
            $step('wlist', microtime(true) - $t);
        }
        $countSec = 0.0;
        foreach (flow_company_scan_ids() as $box) {
            if ($room(0.3)) {
                flow_inkorg_fast_import_threads($box);
            }
            foreach (['allas', 'egna'] as $scope) {
                if ($partial || !$room(0.5)) {
                    continue;
                }
                $_GET['p'] = 'inkorg';
                $_GET['box'] = $box;
                $_GET['co'] = $box;
                $_GET['scope'] = $scope;
                $_GET['view'] = 'v-inkorg';
                unset($GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_INKORG_LIGHT_FP'], $GLOBALS['_FLOW_INKORG_BOX_PIN']);
                if (function_exists('flow_inkorg_fast_counts_refresh')) {
                    $t = microtime(true);
                    flow_inkorg_fast_counts_refresh();
                    $countSec += microtime(true) - $t;
                }
            }
        }
        $step('wcount', $countSec);
    } finally {
        $_GET = $prevGet;
        if ($prevAllow === null) {
            unset($GLOBALS['_FLOW_INKORG_ALLOW_REBUILD']);
        } else {
            $GLOBALS['_FLOW_INKORG_ALLOW_REBUILD'] = $prevAllow;
        }
        if ($prevPart === null) {
            unset($GLOBALS['_FLOW_INKORG_PART']);
        } else {
            $GLOBALS['_FLOW_INKORG_PART'] = $prevPart;
        }
        if ($prevPin === null) {
            unset($GLOBALS['_FLOW_INKORG_BOX_PIN']);
        } else {
            $GLOBALS['_FLOW_INKORG_BOX_PIN'] = $prevPin;
        }
        unset($GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_INKORG_LIGHT_FP']);
    }

    return ['ok' => true, 'rebuilt' => (int) ($GLOBALS['_FLOW_INKORG_LIST_REBUILD'] ?? 0) - $before];
}

/** Kvar av Loopias 25 s (FLOW_PHP_HARD_LIMIT_SEC) från requestens start. */
function flow_inkorg_count_warm_seconds_left(): float
{
    $limit = defined('FLOW_PHP_HARD_LIMIT_SEC') ? (float) FLOW_PHP_HARD_LIMIT_SEC : 25.0;
    $now = microtime(true);
    if (function_exists('flow_tick_request_started')) {
        $started = flow_tick_request_started();
    } else {
        $override = $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] ?? null;
        $started = is_float($override) || is_int($override) ? min($now, (float) $override) : $now;
    }

    return ($started + $limit) - $now;
}

/** Gräns i ms: en lyckad värmning loggas bara om den tog minst så här lång tid. */
function flow_inkorg_count_warm_slow_ms(): int
{
    return 12000;
}

function flow_inkorg_count_warm_note(string $status, string $why, int $ms): void
{
    $why = trim((string) (preg_replace('/\s+/', ' ', $why) ?? ''));
    $why = function_exists('mb_substr') ? mb_substr($why, 0, 120) : substr($why, 0, 120);
    $GLOBALS['_FLOW_IX_WARM_LAST'] = [
        'ok' => $status !== 'fel',
        'ms' => $ms,
        'status' => $status,
        'skipped' => $status === 'ok' ? '' : $why,
        'why' => $why,
    ];
    if ($status === 'skip' || ($status === 'ok' && $ms < flow_inkorg_count_warm_slow_ms())) {
        return;
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'inkorg warm ' . $status . ' ' . $why . ' ' . $ms . ' ms', [
            'level' => $status === 'fel' ? 'error' : 'info',
            'fingerprint' => hash('sha256', 'inkorg-warm|' . $status . '|' . ($status === 'ok' ? '' : $why)), // fast nyckel: olika ms ska inte bli olika grupper
            'dedupe_seconds' => 300,
            'path' => '/tick',
        ]);
    }
}

/**
 * Personer sidan räknar för: tom me (alla), personalen.
 *
 * @return list<string>
 */
function flow_inkorg_count_warm_me_ids(): array
{
    $ids = [''];
    $seen = ['' => true];
    $add = static function (string $id) use (&$ids, &$seen): void {
        $id = trim($id);
        if ($id === '' || isset($seen[$id])) {
            return;
        }
        // shortcut: 40 personer i ett SUM-svep, höj när tidsbudgeten rymmer fler
        if (count($ids) >= 40) {
            return;
        }
        $seen[$id] = true;
        $ids[] = $id;
    };
    if (function_exists('flow_people')) {
        foreach (flow_people() as $person) {
            if (is_array($person)) {
                $add((string) ($person['id'] ?? ''));
            }
        }
    }

    return $ids;
}

/** Sant när någon ixr-rad för aktuell rev saknas eller är äldre än $maxAge sekunder. */
function flow_inkorg_count_warm_stale(PDO $pdo, int $maxAge): bool
{
    if (!class_exists('InboxRestRepository') || !function_exists('flow_inkorg_rev_pair')) {
        return true;
    }
    $pair = flow_inkorg_rev_pair($pdo);
    $suffix = ':' . $pair['__listrev'] . ':' . $pair['__hsrev'];
    $oldest = InboxRestRepository::countCacheOldestIxr($pdo, $suffix);
    if ($oldest === null) {
        return true;
    }

    return time() - $oldest >= $maxAge;
}

/**
 * Bakgrund: en höjd rev eller en cache äldre än ~4 min gör nästa sidträff kall.
 * Räkna om med samma funktioner som sidan och skriv resultatcachen.
 * Inget lås. Anropas efter polling, inte från sidträffen.
 */
function flow_inkorg_count_warm_pending(): bool
{
    $t0 = microtime(true);
    $note = static function (string $status, string $why) use ($t0): void {
        flow_inkorg_count_warm_note($status, $why, (int) round((microtime(true) - $t0) * 1000));
    };
    if (flow_inkorg_count_warm_seconds_left() < 6.0) {
        $note('skip', 'tid');

        return false;
    }
    $dirty = !empty($GLOBALS['_FLOW_IX_REV_DIRTY']);
    $refresh = false;
    $refreshFrom = time();
    try {
        if (!$dirty) {
            $at = (int) ($GLOBALS['_FLOW_IX_WARM_AT'] ?? 0);
            if ($at > 0 && time() - $at < 240) {
                $note('skip', 'färsk');

                return false;
            }
            $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
            if ($store instanceof FlowPdoInkorgStore && !flow_inkorg_count_warm_stale($store->pdo(), 240)) {
                $note('skip', 'färsk');

                return false;
            }
            // Samma rev, gamla rader är fortfarande träffar. Läsningen hoppas över så stored_at skrivs om.
            $refresh = true;
            $refreshFrom = time();
            $GLOBALS['_FLOW_IX_WARM_REFRESH'] = true;
            if (class_exists('FlowPdoInkorgStore')) {
                FlowPdoInkorgStore::forgetViewPlanMemo();
            }
            unset($GLOBALS['_FLOW_IX_RESULT_MEM']);
        }
        $GLOBALS['_FLOW_IX_WARM_WHY'] = '';
        $GLOBALS['_FLOW_IX_REV_DIRTY'] = false;
        $ok = flow_inkorg_count_warm_cities();
    } catch (Throwable $e) {
        if ($dirty) {
            $GLOBALS['_FLOW_IX_REV_DIRTY'] = true;
        }
        $note('fel', $e->getMessage());

        return false;
    } finally {
        unset($GLOBALS['_FLOW_IX_WARM_REFRESH']);
    }
    $cleanNote = '';
    if ($ok && $refresh) {
        // Värmningen är klar. Städfel får inte slå ut den: kvarlämnade gamla rader gör att nästa åldersvärmning städar igen.
        try {
            $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
            if ($store instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_rev_pair')) {
                $pair = flow_inkorg_rev_pair($store->pdo());
                $suffix = ':' . $pair['__listrev'] . ':' . $pair['__hsrev'];
                // Giltiga rader som värmningen inte räknade om (listor, sök, andra vyer) hålls kvar som träffar.
                // Bara utgångna rader raderas. Ändras rev under värmningen gäller det nya suffixet; gamla rev-rader är oåtkomliga ändå.
                InboxRestRepository::countCacheTouchOlderIxr($store->pdo(), $suffix, $refreshFrom, flow_inkorg_result_ttl());
                InboxRestRepository::countCacheDropOlderIxr($store->pdo(), $suffix, $refreshFrom);
            }
        } catch (Throwable $e) {
            $cleanNote = flow_inkorg_count_warm_cleanup_failed($e);
        }
    }
    if (!$ok) {
        if ($dirty) {
            $GLOBALS['_FLOW_IX_REV_DIRTY'] = true;
        }
        $why = trim((string) ($GLOBALS['_FLOW_IX_WARM_WHY'] ?? ''));
        $note('skip', $why !== '' ? $why : 'avbruten');

        return false;
    }
    $GLOBALS['_FLOW_IX_WARM_AT'] = time();
    $note('ok', $dirty ? 'rev' : 'ålder');
    if ($cleanNote !== '') {
        $GLOBALS['_FLOW_IX_WARM_LAST']['cleanup'] = $cleanNote;
    }

    return true;
}

/** Städfel efter lyckad värmning: övergående lås/borta tyst, annat loggas som error (klass + kod, inga värden). */
function flow_inkorg_count_warm_cleanup_failed(Throwable $e): string
{
    $msg = strtolower($e->getMessage());
    $busy = (function_exists('flow_settings_error_is_busy') && flow_settings_error_is_busy($e))
        || str_contains($msg, 'gone away') || str_contains($msg, 'lost connection');
    if (!$busy && function_exists('flow_pdo_is_lock_conflict') && $e instanceof PDOException) {
        $busy = flow_pdo_is_lock_conflict($e);
    }
    if ($busy) {
        return 'lås';
    }
    if ($e instanceof PDOException) {
        $what = get_class($e) . ' ' . (string) ($e->errorInfo[0] ?? $e->getCode()) . '/' . (string) ($e->errorInfo[1] ?? '');
    } else {
        // Icke-PDO (t.ex. TypeError) har kod 0, så plats (fil:rad) identifierar felet. Samma format som flow_job_error_line.
        $what = function_exists('flow_job_error_line')
            ? flow_job_error_line($e)
            : get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'inkorg warm städning fel ' . $what, [
            'level' => 'error',
            'fingerprint' => hash('sha256', 'inkorg-warm-stad|' . $what),
            'dedupe_seconds' => 300,
            'path' => '/tick',
        ]);
    }

    return 'fel';
}

function flow_inkorg_count_warm_cities(): bool
{
    if (!empty($GLOBALS['_FLOW_IX_COUNT_WARMING'])) {
        $GLOBALS['_FLOW_IX_WARM_WHY'] = 'pågår';

        return false;
    }
    if (flow_inkorg_count_warm_seconds_left() < 6.0) {
        $GLOBALS['_FLOW_IX_WARM_WHY'] = 'tid';

        return false;
    }
    if (function_exists('flow_inkorg_result_blocked') && flow_inkorg_result_blocked()) {
        $GLOBALS['_FLOW_IX_WARM_WHY'] = 'blockerad';

        return false;
    }
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore || !function_exists('flow_inkorg_view_queue_plans')) {
        $GLOBALS['_FLOW_IX_WARM_WHY'] = 'ingen-sql';

        return false;
    }
    try {
        if (flow_pdo_tx_busy($store->pdo())) {
            $GLOBALS['_FLOW_IX_WARM_WHY'] = 'upptagen';

            return false;
        }
    } catch (Throwable) {
        $GLOBALS['_FLOW_IX_WARM_WHY'] = 'upptagen';

        return false;
    }
    $GLOBALS['_FLOW_IX_COUNT_WARMING'] = true;
    $prevGet = $_GET;
    try {
        $people = flow_inkorg_count_warm_me_ids();
        foreach (flow_company_scan_ids() as $box) {
            if (flow_inkorg_count_warm_seconds_left() < 6.0) {
                $GLOBALS['_FLOW_IX_WARM_WHY'] = 'tid';
                if (function_exists('flow_inkorg_result_flush')) {
                    flow_inkorg_result_flush();
                }

                return false;
            }
            $_GET['p'] = 'inkorg';
            $_GET['box'] = $box;
            $_GET['co'] = $box;
            $_GET['view'] = 'v-inkorg';
            unset($_GET['ansvarig'], $_GET['alder'], $_GET['q'], $_GET['scope'], $_GET['ko'], $_GET['typ'], $_GET['produkt'], $_GET['vy']);
            $plans = flow_inkorg_count_warm_plans($box, $people);
            $store->countViewPlans($plans);
            if (function_exists('flow_inkorg_historik_total_noddl')) {
                flow_inkorg_historik_total_noddl($box);
            }
        }
        if (function_exists('flow_inkorg_result_flush')) {
            flow_inkorg_result_flush();
        }
    } finally {
        $_GET = $prevGet;
        unset($GLOBALS['_FLOW_IX_COUNT_WARMING']);
    }

    return true;
}

/**
 * Alla vyplaner värmningen räknar för ett bolag (personerna × köplaner, Att göra, personens förval, Alla-raden).
 * Samma lista körs av hooken inbox.aggregate_explain. Anroparen sätter och återställer $_GET (p, box, co, view).
 *
 * @param list<string> $people
 * @return list<array<string, mixed>>
 */
function flow_inkorg_count_warm_plans(string $box, array $people): array
{
    $plans = [];
    // Utan boot är flow_inkorg_view_ansvarig_active() bara adressens värde: sätt personens förval i $_GET.
    $byId = [];
    foreach (function_exists('flow_people') ? flow_people() : [] as $p) {
        if (is_array($p)) {
            $byId[(string) ($p['id'] ?? '')] = $p;
        }
    }
    foreach ($people as $me) {
        foreach (flow_inkorg_view_queue_plans($box, $me) as $plan) {
            $plans[] = $plan;
        }
        if ($me === '' || !function_exists('flow_inkorg_view_plan')) {
            continue;
        }
        $_GET['scope'] = 'egna';
        $_GET['ansvarig'] = 'mig';
        $plans[] = flow_inkorg_view_plan('att-gora', [
            'company' => $box,
            'folder' => 'inkorg',
            'view' => 'v-inkorg',
            'me' => $me,
            'assignee' => 'me',
            'ansvarig' => 'egna',
        ]);
        unset($_GET['scope'], $_GET['ansvarig']);
        // Påsen sidan läser vid första laddning: personens förval i Ansvarig-rutan.
        if (function_exists('flow_inkorg_design_ansvarig_default_for') && function_exists('flow_inkorg_view_request_filter') && function_exists('flow_inkorg_view_plan_from_filter')) {
            $_GET['ansvarig'] = flow_inkorg_design_ansvarig_default_for($byId[$me] ?? null);
            $plans[] = flow_inkorg_view_plan_from_filter(flow_inkorg_view_request_filter(['company' => $box, 'folder' => 'inkorg', 'view' => 'v-inkorg', 'me' => $me], 'v-inkorg'));
            unset($_GET['ansvarig']);
        }
    }
    unset($_GET['scope'], $_GET['ansvarig']);
    // Alla-raden: sidan har inget förval.
    $filter = ['company' => $box, 'folder' => 'inkorg', 'view' => 'v-inkorg'];
    if (function_exists('flow_inkorg_view_request_filter')) {
        $filter = flow_inkorg_view_request_filter($filter, 'v-inkorg');
    }
    if (function_exists('flow_inkorg_view_plan_from_filter')) {
        $plans[] = flow_inkorg_view_plan_from_filter($filter);
    }

    return $plans;
}
