<?php

declare(strict_types=1);

/**
 * Probe av sidan och dess delar.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sidans väg för Huvudkontor: samma flow_inkorg_fast_prepare som Inkorg-fliken,
 * plus kolumnfrågorna så avståndet mellan lista och probe syns.
 * person eller email simulerar inloggningen. E-post lämnas inte ut.
 * Ingen CREATE och inget schema-uppslag.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_probe(array $input = []): array
{
    $prevPage = $GLOBALS['_FLOW_PAGE_REQUEST'] ?? null;
    $prevGet = $_GET;
    $prevPin = $GLOBALS['_FLOW_INKORG_BOX_PIN'] ?? null;
    $prevForce = $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] ?? null;
    $prevIdent = $GLOBALS['_FLOW_LOGIN_IDENTITY'] ?? null;
    $GLOBALS['_FLOW_PAGE_REQUEST'] = true;
    $queries = [];
    $parts = null;
    $page = [
        'vy' => '',
        'scope' => '',
        'box' => '',
        'me' => '',
        'total' => 0,
        'empty' => true,
        'queues' => [],
        'counts' => [],
        'unread' => 0,
        'cache_at' => 0,
    ];
    $identity = ['certain' => false, 'reason' => 'none', 'person_id' => '', 'name' => ''];
    try {
        if (function_exists('flow_login_identity_simulate')) {
            $simulated = flow_inkorg_probe_simulate($input);
            $person = is_array($simulated['person'] ?? null) ? $simulated['person'] : null;
            $identity = [
                'certain' => !empty($simulated['certain']),
                'reason' => (string) ($simulated['reason'] ?? 'none'),
                'person_id' => is_array($person) ? trim((string) ($person['id'] ?? '')) : '',
                'name' => is_array($person) ? trim((string) ($person['name'] ?? '')) : '',
            ];
        }
        $_GET['p'] = 'inkorg';
        $_GET['box'] = flow_company_fallback();
        $_GET['view'] = '';
        $_GET['scope'] = 'allas';
        unset($_GET['ko'], $_GET['q'], $_GET['id'], $_GET['vy'], $_GET['typ'], $_GET['produkt'], $_GET['sida']);
        unset($GLOBALS['_FLOW_INKORG_BOX_PIN'], $GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_INKORG_LIGHT_FP']);
        $queries[] = flow_inkorg_probe_call('page.hq', static function () use (&$page): array {
            $prepared = flow_inkorg_fast_prepare(true, '');
            $counts = is_array($prepared['counts'] ?? null) ? $prepared['counts'] : [];
            $queues = is_array($prepared['queues'] ?? null) ? $prepared['queues'] : [];
            $page = [
                'vy' => (string) ($prepared['vyId'] ?? ''),
                'scope' => (string) ($prepared['scope'] ?? ''),
                'box' => (string) ($prepared['box'] ?? ''),
                'me' => (string) ($prepared['me'] ?? ''),
                'total' => (int) ($prepared['total'] ?? 0),
                'empty' => str_contains((string) ($prepared['html'] ?? ''), 'Inget här just nu') || str_contains((string) ($prepared['html'] ?? ''), 'data-ix-empty'),
                'queues' => $queues,
                'counts' => $counts,
                'unread' => (int) ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0),
                'cache_at' => (int) ($prepared['counts_fresh'] ?? 0) > 0 ? 1 : 0,
            ];

            return [
                'total' => $page['total'],
                'empty' => $page['empty'] ? 1 : 0,
                'oppna' => (int) ($queues['oppna'] ?? 0),
                'v-inkorg' => (int) ($counts['v-inkorg'] ?? 0),
                'v-historik' => (int) ($counts['v-historik'] ?? 0),
            ];
        });
        foreach (flow_company_scan_ids() as $box) {
            $queries[] = flow_inkorg_probe_call('open.' . $box, static fn (): int => flow_inkorg_list_open_count_noddl($box));
            $queries[] = flow_inkorg_probe_call('historik.' . $box, static fn (): int => flow_inkorg_historik_total_noddl($box));
            $queries[] = flow_inkorg_probe_call('working.' . $box, static function () use ($box): int {
                $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
                if (!$store instanceof FlowPdoInkorgStore) {
                    return 0;
                }

                return count($store->listWorking($box));
            });
            $queries[] = flow_inkorg_probe_call('queues.' . $box, static function () use ($box): array {
                $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
                if (!$store instanceof FlowPdoInkorgStore) {
                    return [];
                }

                return $store->queueCounts($box, '');
            });
            $queries[] = flow_inkorg_probe_call('chips.' . $box, static function () use ($box): array {
                $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
                $light = $store instanceof FlowPdoInkorgStore ? $store->listWorking($box) : [];
                $menu = function_exists('flow_inkorg_folder_views') ? flow_inkorg_folder_views() : [];
                $folders = flow_inkorg_page_counts_from_light($menu, $box, '', $light);

                return [
                    'folders' => is_array($folders['counts'] ?? null) ? $folders['counts'] : [],
                    'menu' => flow_inkorg_menu_counts_merge([], $light, $box),
                ];
            });
        }
        $queries[] = flow_inkorg_probe_call('folders.hq', static function (): array {
            $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
            $light = $store instanceof FlowPdoInkorgStore ? $store->listWorking(flow_company_fallback()) : [];
            $out = ['rows' => 0, 'inkorg' => 0, 'information' => 0, 'service' => 0, 'historik' => 0, 'deleted' => 0];
            foreach ($light as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $out['rows']++;
                if (!empty($row['deleted'])) {
                    $out['deleted']++;
                }
                if (!function_exists('flow_inkorg_folder_thread')) {
                    continue;
                }
                foreach (['inkorg', 'information', 'service', 'historik'] as $folder) {
                    if (flow_inkorg_folder_thread($row, $folder)) {
                        $out[$folder]++;
                    }
                }
            }

            return $out;
        });
        if (!empty($input['parts'])) {
            $parts = flow_inkorg_page_probe($input);
        }
    } finally {
        $_GET = $prevGet;
        if ($prevPin === null) {
            unset($GLOBALS['_FLOW_INKORG_BOX_PIN']);
        } else {
            $GLOBALS['_FLOW_INKORG_BOX_PIN'] = $prevPin;
        }
        if ($prevForce === null) {
            unset($GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE']);
        } else {
            $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] = $prevForce;
        }
        if ($prevIdent === null) {
            unset($GLOBALS['_FLOW_LOGIN_IDENTITY']);
        } else {
            $GLOBALS['_FLOW_LOGIN_IDENTITY'] = $prevIdent;
        }
        if ($prevPage === null) {
            unset($GLOBALS['_FLOW_PAGE_REQUEST']);
        } else {
            $GLOBALS['_FLOW_PAGE_REQUEST'] = $prevPage;
        }
    }
    $settings = '';
    $pdo = function_exists('flow_inkorg_store_pdo') ? flow_inkorg_store_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $settings = (string) (flow_settings_value($pdo, $driver, 'inkorg_storage') ?? '');
    }
    $file = function_exists('flow_cutover_storage_file') ? flow_cutover_storage_file('inkorg_storage') : '';
    $inbox = function_exists('flow_data_storage') ? flow_data_storage('inbox', $settings === 'sql' ? 'sql' : 'json') : '';
    $mode = function_exists('flow_inkorg_storage_mode') ? flow_inkorg_storage_mode() : '';
    $forced = [];
    foreach (['inbox', 'inbox_threads'] as $type) {
        $forced[$type] = function_exists('flow_cutover_type_flag') ? flow_cutover_type_flag($type) : '';
    }
    // Vilken flagga som bestämmer sidans väg. Samma ordning som flow_inkorg_storage_mode och flow_data_storage.
    $decidedBy = 'settings';
    if ($file === 'sql' || $file === 'json') {
        $decidedBy = 'file';
    }
    if ($forced['inbox'] !== '') {
        $decidedBy = 'type_list';
    }
    $note = '';
    if ($mode !== 'sql') {
        $note = 'Sidan läser JSON-vägen (messages.json/threads.json), inte inkorg_list. open.* och historik.* är SQL-tabellerna och följer inte flaggan.';
    }

    return [
        'ok' => true,
        'storage' => [
            'mode' => $mode,
            'settings' => $settings,
            'file' => $file,
            'inbox' => $inbox,
            'forced' => $forced,
            'decided_by' => $decidedBy,
            'note' => $note,
        ],
        'identity' => $identity,
        'page' => $page,
        'queries' => $queries,
    ] + ($parts !== null ? ['parts' => $parts] : []);
}

/**
 * Inloggning för proben. person=none ger ingen person (som en okänd inloggning),
 * person=shared ger samma svar som en delad inloggning. Annars flow_login_identity_simulate.
 *
 * @param array<string, mixed> $input
 * @return array{certain:bool,person:?array,reason:string}
 */
function flow_inkorg_probe_simulate(array $input): array
{
    $personId = strtolower(trim((string) ($input['person'] ?? $input['person_id'] ?? '')));
    if ($personId === 'none' || $personId === 'shared') {
        $pack = ['certain' => false, 'person' => null, 'reason' => $personId === 'shared' ? 'shared' : 'none'];
        $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] = $pack;
        unset($GLOBALS['_FLOW_LOGIN_IDENTITY']);

        return $pack;
    }

    return flow_login_identity_simulate($input);
}

/**
 * Sidans väg, del för del. Samma anrop som src/pages/inkorg.php gör för ix_part
 * '', list, all, counts, app och thread, plus menyns sparade siffror.
 * Varje del börjar med tomt minne och visar varifrån räknarna kom (mem, apcu, sql, miss).
 * Inga skrivningar utöver de som sidan själv gör (räknarcachen).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_page_probe(array $input): array
{
    $box = function_exists('flow_normalize_company') ? (flow_normalize_company((string) ($input['box'] ?? flow_company_fallback())) ?? flow_company_fallback()) : flow_company_fallback();
    $scope = (string) ($input['scope'] ?? '');
    $scope = in_array($scope, ['egna', 'allas', 'mina', 'alla'], true) ? $scope : '';
    $view = preg_replace('/[^a-z0-9_-]/i', '', (string) ($input['view'] ?? '')) ?? '';
    $want = ['', 'list', 'all', 'counts', 'app', 'thread'];
    $out = [
        'mode' => flow_inkorg_count_mode(),
        'ver' => FLOW_INKORG_COUNT_VER,
        'apcu' => function_exists('apcu_fetch') ? 1 : 0,
        'box' => $box,
        'scope_in' => $scope,
        'view_in' => $view,
        'who' => [],
        'mina' => [],
        'runs' => [],
    ];
    $base = ['p' => 'inkorg', 'box' => $box];
    if ($scope !== '') {
        $base['scope'] = $scope;
    }
    if ($view !== '') {
        $base['view'] = $view;
    }
    $prevTrace = $GLOBALS['_FLOW_IXC_TRACE_ON'] ?? null;
    $GLOBALS['_FLOW_IXC_TRACE_ON'] = true;
    $firstId = '';
    try {
        $out['who'] = [
            'me' => function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '',
            'egna_me' => function_exists('flow_egna_me_id') ? flow_egna_me_id() : '',
            'name' => function_exists('flow_who_me_name') ? flow_who_me_name() : '',
        ];
        if (function_exists('flow_reminders_sql_mina_name')) {
            foreach (flow_company_scan_ids() as $company) {
                $out['mina'][$company] = flow_reminders_sql_mina_name($company);
            }
        }
        foreach ($want as $part) {
            $_GET = $base + ($part !== '' ? ['ix_part' => $part] : []);
            if ($part === 'thread') {
                if ($firstId === '') {
                    $out['runs']['thread'] = ['skipped' => 'ingen rad i listan'];
                    continue;
                }
                $_GET['id'] = $firstId;
            }
            unset($GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_INKORG_LIGHT_FP'], $GLOBALS['_FLOW_INKORG_BOX_PIN'], $GLOBALS['_FLOW_INKORG_UNREAD']);
            $GLOBALS['_FLOW_IXC_MEM_RESET'] = true;
            $GLOBALS['_FLOW_IXC_TRACE'] = [];
            $run = flow_inkorg_probe_call('part.' . ($part === '' ? 'page' : $part), static function () use ($part, &$firstId): array {
                return flow_inkorg_page_probe_part($part, $firstId);
            });
            $run['trace'] = is_array($GLOBALS['_FLOW_IXC_TRACE'] ?? null) ? $GLOBALS['_FLOW_IXC_TRACE'] : [];
            $out['runs'][$part === '' ? 'page' : $part] = $run;
        }
    } finally {
        if ($prevTrace === null) {
            unset($GLOBALS['_FLOW_IXC_TRACE_ON']);
        } else {
            $GLOBALS['_FLOW_IXC_TRACE_ON'] = $prevTrace;
        }
        unset($GLOBALS['_FLOW_IXC_TRACE'], $GLOBALS['_FLOW_IXC_MEM_RESET']);
    }

    return $out;
}

/**
 * En del av sidan, med samma funktioner och samma ordning som src/pages/inkorg.php.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_page_probe_part(string $part, string &$firstId): array
{
    if ($part === 'counts') {
        $bag = flow_inkorg_fast_counts_refresh();

        return [
            'counts' => (array) ($bag['counts'] ?? []),
            'unread' => (int) ($bag['unread'] ?? 0),
            'fresh' => (int) ($bag['fresh'] ?? 0),
        ];
    }
    $appCounts = null;
    if ($part === 'app') {
        $appCounts = flow_inkorg_fast_counts_refresh();
    }
    $prepareAs = ($part === 'list' || $part === 'all') ? 'list' : ($part === 'thread' ? 'thread' : '');
    $fast = flow_inkorg_fast_prepare(false, $prepareAs);
    $counts = is_array($fast['counts'] ?? null) ? $fast['counts'] : [];
    $fresh = (int) ($fast['counts_fresh'] ?? 0);
    $countsFrom = 'prepare';
    if ($part === 'all') {
        $ready = flow_inkorg_fast_counts_ready(
            is_array($fast['menu'] ?? null) ? $fast['menu'] : [],
            (string) ($fast['box'] ?? ''),
            (string) ($fast['me'] ?? '')
        );
        $readyMap = is_array($ready['counts'] ?? null) ? $ready['counts'] : [];
        if ((int) ($ready['at'] ?? 0) > 0 && $readyMap !== []) {
            $counts = $readyMap;
            $fresh = (int) ($ready['fresh'] ?? 0);
            $countsFrom = 'ready';
        }
    }
    if ($part === 'app' && is_array($appCounts)) {
        $countsFrom = 'prepare+refresh';
    }
    $html = (string) ($fast['html'] ?? '');
    if ($firstId === '' && preg_match('/data-ix-id="([^"]+)"/', $html, $m) === 1) {
        $firstId = html_entity_decode($m[1], ENT_QUOTES);
    }
    $queues = is_array($fast['queues'] ?? null) ? $fast['queues'] : [];
    $row = [
        'vy' => (string) ($fast['vyId'] ?? ''),
        'scope' => (string) ($fast['scope'] ?? ''),
        'box' => (string) ($fast['box'] ?? ''),
        'me' => (string) ($fast['me'] ?? ''),
        'total' => (int) ($fast['total'] ?? 0),
        'range' => (string) ($fast['range'] ?? ''),
        'rows' => preg_match_all('/data-ix-id="/', $html),
        'empty' => str_contains($html, 'Inget här just nu') || str_contains($html, 'data-ix-empty') ? 1 : 0,
        'queues' => $queues,
        'counts' => $counts,
        'counts_from' => $countsFrom,
        'fresh' => $fresh,
        'unread' => (int) ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0),
    ];
    if ($part === 'thread') {
        $row['open'] = is_array($fast['open'] ?? null) ? 1 : 0;
    }
    if ($part === '' && function_exists('flow_inkorg_sidebar_saved_counts')) {
        $menuViews = is_array($fast['menu'] ?? null) ? $fast['menu'] : [];
        $row['menu_saved'] = flow_inkorg_sidebar_saved_counts($menuViews);
    }
    if (is_array($appCounts)) {
        $row['app_counts'] = (array) ($appCounts['counts'] ?? []);
    }

    return $row;
}

/** @return array{name:string, ms:int, ok:bool, value:mixed, error:string} */
function flow_inkorg_probe_call(string $name, callable $fn): array
{
    $t0 = microtime(true);
    try {
        $value = $fn();

        return [
            'name' => $name,
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'ok' => true,
            'value' => $value,
            'error' => '',
        ];
    } catch (Throwable $e) {
        $message = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
        $message = preg_replace('#/[A-Za-z0-9_./-]+#', '', $message) ?? $message;

        return [
            'name' => $name,
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'ok' => false,
            'value' => null,
            'error' => mb_substr(trim($message), 0, 180),
        ];
    }
}
