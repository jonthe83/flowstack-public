<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';

/**
 * Nya inkorgsvyer är permanenta.
 * flow_inkorg_view_matches(view, filters) och SQL-planen viewPlanWhere är samma urval
 * för lista och räknare. Env FLOW_INKORG_NEW_VIEWS och config-nyckeln inkorg_new_views
 * läses inte. En gammal data/config.php som fortfarande har nyckeln är ofarlig.
 */

function flow_inkorg_new_views_flag(): bool
{
    return true;
}

/** Gammalt id, kö eller sparad nyckel. Okänt id blir att-gora så sidan inte blir tom eller 500. */
function flow_inkorg_view_canon(string $view): string
{
    $view = mb_strtolower(trim($view));

    return match ($view) {
        'vantar', 'v-vantar', 'parkerade', 'parkerat', 'awaiting_quote' => 'vantar',
        'klart', 'v-historik', 'historik', 'stangda' => 'klart',
        'information', 'v-information' => 'information',
        'skrap', 'v-skrap', 'skräp' => 'skrap',
        'skrappost', 'skräppost' => 'skrappost',
        'alla', 'v-alla' => 'alla',
        'granska', 'review' => 'granska',
        'oppen' => 'oppen',
        'skickade' => 'skickade',
        'utkast' => 'utkast',
        'att-gora', 'v-inkorg', 'inkorg', 'oppna', 'mina', 'otilldelade', 'v-service', 'service' => 'att-gora',
        default => 'att-gora',
    };
}

/**
 * Nya id:n som den gamla mappmenyn inte känner. Tomt och mapparna lämnas åt den gamla resolvern.
 */
function flow_inkorg_view_accept_id(string $requested): ?string
{
    $requested = trim($requested);
    if ($requested === '') {
        return null;
    }
    if (function_exists('flow_inkorg_folder_by_id') && flow_inkorg_folder_by_id($requested) !== null) {
        return null;
    }
    $key = mb_strtolower($requested);
    $known = [
        'att-gora', 'vantar', 'klart', 'information', 'skrap', 'skrappost', 'skräppost', 'alla', 'granska', 'oppen',
        'v-vantar', 'parkerade', 'parkerat', 'awaiting_quote', 'priority',
        'v-historik', 'historik', 'stangda',
        'v-information', 'v-skrap', 'skräp',
        'v-alla', 'review',
        'v-inkorg', 'inkorg', 'oppna', 'mina', 'otilldelade', 'v-service', 'service',
        'skickade', 'utkast',
    ];
    if (!in_array($key, $known, true)) {
        return null;
    }
    $canon = flow_inkorg_view_canon($requested);

    return $canon === 'oppen' ? 'att-gora' : $canon;
}

/** @return array<string, mixed> */
function flow_inkorg_view_placeholder(string $id): array
{
    $canon = flow_inkorg_view_canon($id);
    $name = [
        'att-gora' => flow_copy('Att göra', 'Behöver svar'),
        'vantar' => 'Väntar',
        'klart' => 'Klart',
        'information' => 'Information',
        'skrap' => 'Skräp',
        'skrappost' => 'Skräppost',
        'alla' => 'Alla',
        'granska' => 'Granska',
        'skickade' => 'Skickade',
        'utkast' => 'Utkast',
    ][$canon] ?? 'Att göra';

    $filter = ['view' => $canon];
    $key = mb_strtolower(trim($id));
    if ($key === 'priority') {
        $filter['priority'] = 1;
    } elseif ($key === 'awaiting_quote') {
        $filter['awaiting_quote'] = 1;
    } elseif ($key === 'review') {
        $filter['review'] = 1;
    }

    return ['id' => $canon, 'name' => $name, 'filter' => $filter];
}

/** @param array<string, mixed> $filter */
function flow_inkorg_view_filter_is_blank(array $filter): bool
{
    foreach (['view', 'folder', 'queue', 'assignee', 'type', 'offer', 'q', 'tag', 'alder', 'ansvarig', 'produkt'] as $key) {
        if (trim((string) ($filter[$key] ?? '')) !== '') {
            return false;
        }
    }
    if (!empty($filter['historik']) || !empty($filter['deleted']) || !empty($filter['review']) || !empty($filter['priority']) || !empty($filter['awaiting_quote']) || !empty($filter['service'])) {
        return false;
    }
    if (array_key_exists('show', $filter)) {
        return false;
    }
    if ((array) ($filter['status'] ?? []) !== [] || (array) ($filter['types'] ?? []) !== [] || (array) ($filter['tags_any'] ?? []) !== []) {
        return false;
    }

    return true;
}

/** Ansvarig som filtrerar: adressens val, annars det förval rutan visar (annars skiljer räknare/lista från rutan vid första laddning). */
function flow_inkorg_view_ansvarig_active(): string
{
    $get = trim((string) ($_GET['ansvarig'] ?? ''));
    if ($get !== '') {
        return $get;
    }
    if (!function_exists('flow_inkorg_design_public') || !is_array($GLOBALS['_FLOW_INKORG_DESIGN_PUBLIC'] ?? null)) {
        // Ej bootad: samma upplösning som boot, så räknarnyckeln blir densamma före och efter boot.
        return function_exists('flow_inkorg_design_ansvarig_resolve') ? flow_inkorg_design_ansvarig_resolve(null) : '';
    }

    return trim((string) (flow_inkorg_design_public()['ansvarig'] ?? ''));
}

/** @return list<string> */
function flow_inkorg_view_type_aliases(string $type): array
{
    $type = trim($type);
    $out = $type === '' ? [] : [$type];
    if (function_exists('flow_inkorg_type_map')) {
        foreach (flow_inkorg_type_map() as $old => $new) {
            if ((string) $new === $type) {
                $out[] = (string) $old;
            }
        }
    }

    return array_values(array_unique($out));
}

function flow_inkorg_view_row_type(array $row): string
{
    $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
    $raw = trim((string) ($labels['type'] ?? ''));
    if ($raw === '') {
        $raw = trim((string) ($row['list_type'] ?? ''));
    }
    if ($raw === '') {
        return '';
    }

    return function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new($raw) : $raw;
}

/** Sparad vy: varken inbyggt läge (Att göra, Väntar …) eller mapp. */
function flow_inkorg_view_is_saved_id(string $id): bool
{
    if (flow_inkorg_view_accept_id($id) !== null) {
        return false;
    }

    return !(function_exists('flow_inkorg_folder_by_id') && flow_inkorg_folder_by_id($id) !== null);
}

/** @param array<string, mixed> $filter @return array<string, mixed> */
function flow_inkorg_view_request_filter(array $filter, string $vyId): array
{
    // Ett sparat vy-id ska inte bli läge: då tar planen Att göra och filtret (show/taggar) styr (#1263).
    if ($vyId !== '' && trim((string) ($filter['view'] ?? '')) === '' && !flow_inkorg_view_is_saved_id($vyId)) {
        $filter['view'] = $vyId;
    }
    $ansvarig = flow_inkorg_view_ansvarig_active();
    if (!array_key_exists('ansvarig', $filter) && $ansvarig !== '') {
        $filter['ansvarig'] = $ansvarig;
    }
    if (!array_key_exists('alder', $filter) && isset($_GET['alder'])) {
        $filter['alder'] = (string) $_GET['alder'];
    }

    return $filter;
}

/**
 * @param array<string, mixed> $filter
 * @return array{view: string, filters: array<string, mixed>}
 */
function flow_inkorg_view_resolve(array $filter): array
{
    if (flow_inkorg_view_filter_is_blank($filter)) {
        return ['view' => 'alla', 'filters' => $filter];
    }
    $view = trim((string) ($filter['view'] ?? ''));
    if ($view !== '' && flow_inkorg_view_canon($view) === 'skrappost') {
        // Skräppost har ingen ansvarig, produkt eller typ: bara bolag och sökord gäller, annars döljer förvalet «Mig» allt.
        return ['view' => 'skrappost', 'filters' => array_intersect_key($filter, ['company' => 1, 'q' => 1, 'me' => 1, 'now' => 1])];
    }
    $folder = trim((string) ($filter['folder'] ?? ''));
    if ($view === '' && $folder !== '') {
        $view = $folder;
    }
    $service = $folder === 'service' || $view === 'service' || $view === 'v-service' || !empty($filter['service']);
    if (!empty($filter['review']) || $view === 'review' || $view === 'granska') {
        $view = 'granska';
    } elseif (!empty($filter['awaiting_quote'])) {
        $view = 'vantar';
    } elseif (!empty($filter['historik']) || !empty($filter['deleted'])) {
        $view = 'klart';
    } elseif ($view === '' && array_key_exists('show', $filter)) {
        $view = 'oppen';
    } elseif ($view === '' && !empty($filter['priority'])) {
        $view = 'att-gora';
    }
    $ko = trim((string) ($filter['queue'] ?? ''));
    if ($ko === 'stangda') {
        $view = 'klart';
    } elseif ($ko === 'parkerade') {
        $view = 'vantar';
    } elseif (in_array($ko, ['oppna', 'mina', 'otilldelade'], true)) {
        $current = flow_inkorg_view_canon($view);
        if (!in_array($current, ['information', 'skrap', 'klart', 'vantar', 'granska'], true)) {
            $view = 'att-gora';
        }
    }
    $typ = trim((string) ($filter['type'] ?? ''));
    if ($typ !== '' && function_exists('flow_inkorg_type_new')) {
        $typ = flow_inkorg_type_new($typ);
    }
    // Sparade vyers types (inkludera) och types_not (exkludera) går in i samma plan som URL-typen.
    $savedTypes = [];
    foreach ((array) ($filter['types'] ?? []) as $one) {
        $one = trim((string) $one);
        if ($one !== '') {
            $savedTypes[] = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new($one) : $one;
        }
    }
    $savedTypes = array_values(array_unique($savedTypes));
    if ($typ === '' && count($savedTypes) === 1 && in_array($savedTypes[0], ['Information', 'Skräp'], true)
        && in_array(flow_inkorg_view_canon($view === '' ? 'att-gora' : $view), ['att-gora', 'information', 'skrap'], true)) {
        $typ = $savedTypes[0];
    }
    if ($typ === 'Information') {
        $view = 'information';
    } elseif ($typ === 'Skräp') {
        $view = 'skrap';
    }
    $viewBeforeCanon = mb_strtolower(trim($view === '' ? 'att-gora' : $view));
    $view = flow_inkorg_view_canon($view === '' ? 'att-gora' : $view);
    if ($service && $view === 'att-gora') {
        $filter['service'] = 1;
    }
    $ansvarig = trim((string) ($filter['ansvarig'] ?? ''));
    $ansvarigKey = mb_strtolower($ansvarig);
    $explicitAlla = in_array($ansvarigKey, ['alla', 'allas'], true);
    if (in_array($ansvarigKey, ['mig-ingens', 'mig+ingens', 'mig_ingens'], true)) {
        $ansvarig = 'mig-ingens';
    } elseif (in_array($ansvarigKey, ['mig-produkt', 'mig+produkt', 'mig_produkt'], true)) {
        $ansvarig = 'egna';
    } elseif ($explicitAlla) {
        $ansvarig = '';
    }
    if ($ansvarig === '' && !$explicitAlla) {
        if ($ko === 'mina' || $viewBeforeCanon === 'mina') {
            $ansvarig = 'mig';
        } elseif ($ko === 'otilldelade' || $viewBeforeCanon === 'otilldelade') {
            $ansvarig = 'otilldelad';
        } else {
            $as = trim((string) ($filter['assignee'] ?? ''));
            if ($as === 'me') {
                $ansvarig = 'egna';
            } elseif ($as === 'none') {
                $ansvarig = 'otilldelad';
            } elseif ($as === 'others') {
                $ansvarig = 'others';
            } elseif ($as !== '') {
                $ansvarig = $as;
            }
        }
    }
    if ($explicitAlla) {
        unset($filter['ansvarig']);
    } elseif ($ansvarig !== '') {
        $filter['ansvarig'] = $ansvarig;
    }
    if ($typ === 'Service' || $typ === 'Support') {
        $filter['type_in'] = array_values(array_unique(array_merge(
            flow_inkorg_view_type_aliases('Service'),
            flow_inkorg_view_type_aliases('Support')
        )));
    } elseif ($typ !== '' && $typ !== 'Information' && $typ !== 'Skräp') {
        $filter['type_in'] = flow_inkorg_view_type_aliases($typ);
    }
    $savedIn = [];
    foreach ($savedTypes as $one) {
        $savedIn = array_merge($savedIn, flow_inkorg_view_type_aliases($one));
    }
    $savedIn = array_values(array_unique($savedIn));
    // Information/Skräp som enda sparade typ styr redan läget (ovan); ingen extra typlista då.
    $modeTyped = in_array($view, ['information', 'skrap'], true) && $savedTypes !== [] && array_diff($savedTypes, ['Information', 'Skräp']) === [];
    if ($savedIn !== [] && !$modeTyped) {
        $urlIn = (array) ($filter['type_in'] ?? []);
        if ($urlIn === []) {
            $filter['type_in'] = $savedIn;
        } else {
            $both = array_values(array_intersect($urlIn, $savedIn));
            // Tom lista = inget filter; tomt snitt ska ge inga rader.
            $filter['type_in'] = $both !== [] ? $both : ['__ingen_typ__'];
        }
    }
    $notIn = [];
    foreach ((array) ($filter['types_not'] ?? []) as $one) {
        $one = trim((string) $one);
        if ($one !== '') {
            $notIn = array_merge($notIn, flow_inkorg_view_type_aliases(function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new($one) : $one));
        }
    }
    $filter['type_not'] = array_values(array_unique($notIn));

    return ['view' => $view, 'filters' => $filter];
}

/**
 * @param array<string, mixed> $filters
 * @return array<string, mixed>
 */
function flow_inkorg_view_plan(string $view, array $filters, ?int $now = null): array
{
    $now = $now ?? (isset($filters['now']) ? (int) $filters['now'] : time());
    $resolved = flow_inkorg_view_resolve(['view' => $view] + $filters);
    $view = $resolved['view'];
    $filters = $resolved['filters'];
    $zone = new DateTimeZone('Europe/Stockholm');
    $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
    $company = (string) ($filters['company'] ?? '');
    if ($company === 'branch') {
        $company = 'branch';
    }
    $me = trim((string) ($filters['me'] ?? ''));
    if ($me === '' && function_exists('flow_egna_me_id')) {
        $me = flow_egna_me_id();
    }
    $ansvarig = trim((string) ($filters['ansvarig'] ?? ''));
    $personId = $ansvarig;
    if ($ansvarig === 'mig' || $ansvarig === 'egna' || $ansvarig === 'others' || $ansvarig === 'mig-ingens') {
        $personId = $me;
    }
    $needles = flow_inkorg_view_person_needles($personId);
    $likes = ($company === 'branch' || $company === '') ? flow_inkorg_view_person_likes($personId) : [];
    $offers = [];
    if ($ansvarig === 'egna' && $me !== '' && function_exists('flow_inkorg_person_offers')) {
        $offers = flow_inkorg_person_offers($me, $company !== '' ? $company : flow_company_fallback());
    }
    $capOpen = [];
    $liveCompany = $company !== '' && function_exists('flow_inkorg_company_live') && flow_inkorg_company_live($company);
    // Sökning är hela boxen (mode alla). Taket på 20 öppna importer ingår inte i den frågan.
    $seeking = trim((string) ($filters['q'] ?? '')) !== '';
    if (!$liveCompany && !$seeking && function_exists('flow_inkorg_hs_open_cap')) {
        $cap = flow_inkorg_hs_open_cap();
        if (is_array($cap['open'] ?? null)) {
            $capOpen = array_keys($cap['open']);
        }
    }
    $alder = flow_inkorg_view_alder_seconds((string) ($filters['alder'] ?? ''));
    $offer = trim((string) ($filters['offer'] ?? $filters['produkt'] ?? ''));
    if ($offer === 'elbilsladdare') {
        $offer = 'laddbox';
    }

    $plan = [
        'mode' => $view,
        'company' => $company,
        'ansvarig' => $ansvarig,
        'me' => $me,
        'needles' => $needles,
        'likes' => $likes,
        'offers' => $offers,
        'offer' => $offer,
        'type_in' => array_values(array_map('strval', (array) ($filters['type_in'] ?? []))),
        'type_not' => array_values(array_map('strval', (array) ($filters['type_not'] ?? []))),
        'service' => !empty($filters['service']),
        'folder' => trim((string) ($filters['folder'] ?? '')),
        'show' => array_key_exists('show', $filters) ? (array) $filters['show'] : null,
        'priority' => (int) ($filters['priority'] ?? 0),
        'q' => trim((string) ($filters['q'] ?? '')),
        'older_than' => $alder,
        'now' => $now,
        'today' => $today,
        'hs_open_ids' => array_values(array_map('strval', $capOpen)),
        'tag' => trim((string) ($filters['tag'] ?? '')),
        'tags_any' => array_values(array_filter(array_map('strval', (array) ($filters['tags_any'] ?? [])), static fn (string $t): bool => $t !== '' && $t !== 'ingen')),
    ];
    if ($plan['q'] !== '' && $plan['company'] !== '' && $view !== 'skrappost') {
        $plan['mode'] = 'alla';
        $plan['ansvarig'] = '';
        $plan['needles'] = [];
        $plan['likes'] = [];
        $plan['offers'] = [];
        $plan['offer'] = '';
        $plan['type_in'] = [];
        $plan['type_not'] = [];
        $plan['service'] = false;
        $plan['folder'] = '';
        $plan['show'] = null;
        $plan['priority'] = 0;
        $plan['older_than'] = 0;
        $plan['tag'] = '';
        $plan['tags_any'] = [];
    }

    return $plan;
}

/** @param array<string, mixed> $filter @return array<string, mixed> */
function flow_inkorg_view_plan_from_filter(array $filter, ?int $now = null): array
{
    $resolved = flow_inkorg_view_resolve($filter);

    return flow_inkorg_view_plan($resolved['view'], $resolved['filters'], $now);
}

function flow_inkorg_view_alder_seconds(string $raw): int
{
    $raw = mb_strtolower(trim($raw));
    if ($raw === '') {
        return 0;
    }
    if (preg_match('/^>?\s*(\d+)\s*d?$/', $raw, $m) !== 1) {
        return 0;
    }
    $days = (int) $m[1];
    if (!in_array($days, [1, 3, 7], true)) {
        return 0;
    }

    return $days * 86400;
}

/** @return list<string> */
function flow_inkorg_view_person_needles(string $personId): array
{
    $personId = trim($personId);
    if ($personId === '') {
        return [];
    }
    $out = [$personId];
    if (function_exists('flow_people')) {
        foreach (flow_people() as $person) {
            if (!is_array($person)) {
                continue;
            }
            $id = trim((string) ($person['id'] ?? ''));
            $name = trim((string) ($person['name'] ?? ''));
            if ($id === '' || !function_exists('flow_inkorg_same_person') || !flow_inkorg_same_person($id, $personId)) {
                if ($name === '' || !function_exists('flow_inkorg_same_person') || !flow_inkorg_same_person($name, $personId)) {
                    continue;
                }
            }
            $out[] = $id;
            if ($name !== '') {
                $out[] = $name;
            }
        }
    }

    return array_values(array_unique(array_filter($out, static fn (string $v): bool => $v !== '')));
}

/** @return list<string> */
function flow_inkorg_view_person_likes(string $personId): array
{
    $likes = [];
    if (!function_exists('flow_people')) {
        return [];
    }
    foreach (flow_people() as $person) {
        if (!is_array($person) || (string) ($person['company'] ?? '') !== 'branch') {
            continue;
        }
        $id = trim((string) ($person['id'] ?? ''));
        $name = trim((string) ($person['name'] ?? ''));
        $hit = function_exists('flow_inkorg_same_person') && (flow_inkorg_same_person($id, $personId) || ($name !== '' && flow_inkorg_same_person($name, $personId)));
        if (!$hit) {
            continue;
        }
        if ($name === '') {
            continue;
        }
        $parts = preg_split('/\s+/u', $name) ?: [];
        if (count($parts) >= 2) {
            $likes[] = $parts[0] . ' ' . $parts[count($parts) - 1] . '%';
        } else {
            $likes[] = $name . ' %';
        }
    }

    return array_values(array_unique($likes));
}

function flow_inkorg_view_branch_name(string $assignee, string $personId): bool
{
    $assignee = trim($assignee);
    if ($assignee === '' || $personId === '') {
        return false;
    }
    foreach (flow_inkorg_view_person_needles($personId) as $needle) {
        if (function_exists('flow_inkorg_same_person') && flow_inkorg_same_person($assignee, $needle)) {
            return true;
        }
    }
    foreach (flow_inkorg_view_person_likes($personId) as $like) {
        $prefix = rtrim($like, '%');
        if ($prefix !== '' && strncasecmp($assignee, $prefix, strlen($prefix)) === 0) {
            return true;
        }
    }

    return false;
}

function flow_inkorg_view_person_hit(array $row, string $personId): bool
{
    $assignee = trim((string) ($row['assignee'] ?? ''));
    if ($assignee === '' || $personId === '') {
        return false;
    }
    if (function_exists('flow_inkorg_same_person') && flow_inkorg_same_person($assignee, $personId)) {
        return true;
    }
    $company = function_exists('flow_inkorg_case_company') ? flow_inkorg_case_company($row) : mb_strtolower(trim((string) ($row['company'] ?? '')));
    if ($company !== 'branch') {
        return false;
    }

    return flow_inkorg_view_branch_name($assignee, $personId);
}

/**
 * @param array<string, mixed> $filters row ligger i filters['row']
 */
function flow_inkorg_view_matches(string $view, array $filters, ?int $now = null): bool
{
    $row = $filters['row'] ?? ($filters['thread'] ?? null);
    if (!is_array($row)) {
        return false;
    }
    $plan = flow_inkorg_view_plan($view, $filters, $now);

    return flow_inkorg_view_plan_matches($row, $plan);
}

/** @param array<string, mixed> $row @param array<string, mixed> $filter */
function flow_inkorg_view_matches_thread(array $row, array $filter, ?int $now = null): bool
{
    $plan = flow_inkorg_view_plan_from_filter($filter, $now);

    return flow_inkorg_view_plan_matches($row, $plan);
}

/** @param array<string, mixed> $row @param array<string, mixed> $plan */
function flow_inkorg_view_plan_matches(array $row, array $plan): bool
{
    $company = (string) ($plan['company'] ?? '');
    if ($company !== '') {
        $got = (string) ($row['company'] ?? '');
        if ($got === 'branch') {
            $got = 'branch';
        }
        if ($got !== $company) {
            return false;
        }
    }
    if (!flow_inkorg_view_mode_ok($row, (string) ($plan['mode'] ?? 'alla'), (int) ($plan['now'] ?? time()))) {
        return false;
    }
    if (!flow_inkorg_view_ansvarig_ok($row, $plan)) {
        return false;
    }
    $offer = (string) ($plan['offer'] ?? '');
    if ($offer !== '') {
        $got = function_exists('flow_inkorg_stored_offer') ? flow_inkorg_stored_offer($row) : (string) ($row['labels']['offer'] ?? $row['offer'] ?? '');
        if ($got !== $offer) {
            return false;
        }
    }
    $typeIn = array_map('strval', (array) ($plan['type_in'] ?? []));
    if ($typeIn !== []) {
        $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
        $raw = trim((string) ($labels['type'] ?? ''));
        $mapped = flow_inkorg_view_row_type($row);
        if (!in_array($raw, $typeIn, true) && !in_array($mapped, $typeIn, true)) {
            return false;
        }
    }
    $typeNot = array_map('strval', (array) ($plan['type_not'] ?? []));
    if ($typeNot !== []) {
        $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
        if (in_array(trim((string) ($labels['type'] ?? '')), $typeNot, true) || in_array(flow_inkorg_view_row_type($row), $typeNot, true)) {
            return false;
        }
    }
    if ((string) ($plan['folder'] ?? '') === 'service') {
        $manual = array_map('strval', (array) ($row['manual_tags'] ?? []));
        if (!in_array('service', $manual, true)) {
            return false;
        }
    } elseif (!empty($plan['service']) && !flow_inkorg_view_is_service_row($row)) {
        return false;
    }
    // Gamla Alla-mappen är arbetsraderna. Nya vyn alla, utan mapp, tar även stängda.
    if ((string) ($plan['folder'] ?? '') === 'alla'
        && ((function_exists('flow_inkorg_in_historik') && flow_inkorg_in_historik($row)) || !empty($row['deleted']))) {
        return false;
    }
    // Gamla Inkorg-mappen räknar bort service-etiketten. Att göra utan den mappen,
    // och ett explicit Service/Support-filter, gör det inte.
    $typeIn = array_map('strval', (array) ($plan['type_in'] ?? []));
    if ((string) ($plan['folder'] ?? '') === 'inkorg' && empty($plan['service'])
        && !in_array('Service', $typeIn, true) && !in_array('Support', $typeIn, true)) {
        $bag = array_merge(array_map('strval', (array) ($row['tags'] ?? [])), array_map('strval', (array) ($row['manual_tags'] ?? [])));
        if (in_array('service', $bag, true)) {
            return false;
        }
    }
    $tag = (string) ($plan['tag'] ?? '');
    if ($tag !== '') {
        $tags = array_map('strval', (array) ($row['tags'] ?? []));
        if (!in_array($tag, $tags, true)) {
            return false;
        }
    }
    $tagsAny = array_map('strval', (array) ($plan['tags_any'] ?? []));
    if ($tagsAny !== [] && array_intersect($tagsAny, array_map('strval', (array) ($row['tags'] ?? []))) === []) {
        return false;
    }
    if (is_array($plan['show'] ?? null)) {
        if (!function_exists('flow_inkorg_view_matches_show') || !flow_inkorg_view_matches_show($row, ['show' => $plan['show']])) {
            return false;
        }
    }
    $priority = (int) ($plan['priority'] ?? 0);
    if ($priority > 0 && (int) ($row['labels']['priority'] ?? 0) !== $priority) {
        return false;
    }
    $older = (int) ($plan['older_than'] ?? 0);
    if ($older > 0) {
        $ts = flow_inkorg_view_age_ts($row);
        if ($ts <= 0 || ((int) $plan['now'] - $ts) <= $older) {
            return false;
        }
    }
    $q = (string) ($plan['q'] ?? '');
    if ($q !== '' && function_exists('flow_inkorg_thread_search') && !flow_inkorg_thread_search($row, $q)) {
        return false;
    }

    return true;
}

function flow_inkorg_view_age_ts(array $row): int
{
    $best = 0;
    foreach ((array) ($row['messages'] ?? []) as $msg) {
        if (!is_array($msg) || !empty($msg['internal_note'])) {
            continue;
        }
        $src = (string) ($msg['source'] ?? '');
        if (str_starts_with($src, 'outbound')) {
            continue;
        }
        $ts = strtotime((string) ($msg['received_at'] ?? ''));
        if ($ts !== false && $ts > $best) {
            $best = $ts;
        }
    }
    if ($best > 0) {
        return $best;
    }
    foreach (['last_inbound', 'list_at', 'updated_at'] as $key) {
        $ts = strtotime((string) ($row[$key] ?? ''));
        if ($ts !== false && $ts > 0) {
            return $ts;
        }
    }

    return 0;
}

/** Informationsrad med order eller installation hör hemma i Att göra. */
function flow_inkorg_view_purchase_keeps(array $row): bool
{
    if (flow_inkorg_view_row_type($row) !== 'Information') {
        return false;
    }
    $tags = array_map('strval', (array) ($row['tags'] ?? []));
    if (in_array('restnoterad', $tags, true)) {
        return false;
    }
    if (!function_exists('flow_inkorg_klassning_stored_message') || !function_exists('flow_inkorg_klassning_purchase_sender')) {
        return false;
    }

    return flow_inkorg_klassning_purchase_sender(flow_inkorg_klassning_stored_message($row));
}

function flow_inkorg_view_is_service_row(array $row): bool
{
    $type = flow_inkorg_view_row_type($row);
    if ($type === 'Information' || $type === 'Skräp') {
        return false;
    }
    if (in_array($type, ['Service', 'Support'], true)) {
        return true;
    }
    $tags = array_merge(array_map('strval', (array) ($row['tags'] ?? [])), array_map('strval', (array) ($row['manual_tags'] ?? [])));

    return in_array('service', $tags, true);
}

function flow_inkorg_view_needs_review(array $row): bool
{
    if (!empty($row['needs_review'])) {
        return true;
    }
    $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
    if (!empty($labels['needs_review'])) {
        return true;
    }
    $type = flow_inkorg_view_row_type($row);

    return $type === '' || $type === 'Oklassad';
}

function flow_inkorg_view_effective_status(array $row): string
{
    if (function_exists('flow_inkorg_thread_status')) {
        $status = flow_inkorg_thread_status($row);

        return $status === '' ? 'open' : $status;
    }
    $status = trim((string) ($row['status'] ?? ''));

    return $status === '' ? 'open' : $status;
}

function flow_inkorg_view_park_passed(array $row, int $now): bool
{
    return function_exists('flow_inkorg_park_date_passed') && flow_inkorg_park_date_passed($row, $now);
}

/** @param array<string, mixed> $row trådrad eller trådmeta */
function flow_inkorg_is_junk(array $row): bool
{
    return (string) ($row['status'] ?? '') === 'spam'
        && (!empty($row['deleted']) || trim((string) ($row['deleted_at'] ?? '')) !== '');
}

function flow_inkorg_view_mode_ok(array $row, string $mode, int $now): bool
{
    if ($mode === 'skrappost' || flow_inkorg_is_junk($row)) {
        return $mode === 'skrappost' && flow_inkorg_is_junk($row);
    }
    $deleted = !empty($row['deleted']);
    $status = flow_inkorg_view_effective_status($row);
    $type = flow_inkorg_view_row_type($row);
    $waiting = in_array($status, ['waiting_customer', 'waiting_supplier'], true);
    $passed = $waiting && flow_inkorg_view_park_passed($row, $now);
    $open = !$deleted && ($status === 'open' || $status === '' || $passed);
    if ($mode === 'granska') {
        return $open && $type !== 'Information' && $type !== 'Skräp' && flow_inkorg_view_needs_review($row);
    }
    if ($mode === 'att-gora' || $mode === 'oppen') {
        if (!$open) {
            return false;
        }
        if ($mode === 'att-gora' && $type === 'Skräp') {
            return false;
        }
        if ($mode === 'att-gora' && $type === 'Information' && !flow_inkorg_view_purchase_keeps($row)) {
            return false;
        }

        return true;
    }
    if ($mode === 'vantar') {
        return !$deleted && $waiting && !$passed;
    }
    if ($mode === 'klart') {
        return $deleted || $status === 'closed';
    }
    if ($mode === 'information') {
        return !$deleted && ($status === 'open' || $status === '') && $type === 'Information' && !flow_inkorg_view_purchase_keeps($row);
    }
    if ($mode === 'skrap') {
        if ($status === 'closed') {
            return false;
        }
        if ($deleted) {
            return true;
        }
        $tags = array_map('strval', (array) ($row['tags'] ?? []));

        return $type === 'Skräp' || in_array('skrap', $tags, true);
    }
    if ($mode === 'skickade') {
        if ($deleted || $status === 'closed') {
            return false;
        }
        $last = flow_inkorg_view_last_noninternal($row);

        return $last !== '' && str_starts_with($last, 'outbound');
    }
    if ($mode === 'utkast') {
        if ($deleted || $status === 'closed') {
            return false;
        }
        foreach ((array) ($row['drafts'] ?? []) as $d) {
            if (is_array($d) && (string) ($d['state'] ?? '') === 'pending') {
                return true;
            }
        }

        return false;
    }

    return true;
}

/** Source of the last non-internal message. '' when no messages found. */
function flow_inkorg_view_last_noninternal(array $row): string
{
    $best = '';
    $bestTs = 0;
    foreach ((array) ($row['messages'] ?? []) as $m) {
        if (!is_array($m) || !empty($m['internal_note'])) {
            continue;
        }
        $ts = strtotime((string) ($m['received_at'] ?? '')) ?: 0;
        if ($ts >= $bestTs) {
            $bestTs = $ts;
            $best = (string) ($m['source'] ?? '');
        }
    }

    return $best;
}

/** @param array<string, mixed> $row @param array<string, mixed> $plan */
function flow_inkorg_view_ansvarig_ok(array $row, array $plan): bool
{
    $mode = (string) ($plan['ansvarig'] ?? '');
    if ($mode === '') {
        return true;
    }
    $assignee = trim((string) ($row['assignee'] ?? ''));
    $me = (string) ($plan['me'] ?? '');
    if ($mode === 'otilldelad') {
        return $assignee === '';
    }
    if ($mode === 'egna' && $me === '') {
        return true;
    }
    if ($mode === 'mig-ingens') {
        return $assignee === '' || ($me !== '' && flow_inkorg_view_person_hit($row, $me));
    }
    if ($mode === 'mig' || $mode === 'others' || ($mode === 'egna' && $me !== '')) {
        $hit = flow_inkorg_view_person_hit($row, $me);
        if ($mode === 'mig') {
            return $hit;
        }
        if ($mode === 'others') {
            return $assignee !== '' && !$hit;
        }
        if ($hit) {
            return true;
        }
        if ($assignee !== '') {
            return false;
        }
        $offer = function_exists('flow_inkorg_stored_offer') ? flow_inkorg_stored_offer($row) : '';
        $owned = array_map('strval', (array) ($plan['offers'] ?? []));

        return $offer !== '' && in_array($offer, $owned, true);
    }
    if ($mode === 'person') {
        return false;
    }

    return flow_inkorg_view_person_hit($row, $mode);
}

function flow_inkorg_view_cache_gen(): int
{
    $gen = (int) ($GLOBALS['_FLOW_INKORG_VIEW_CACHE_GEN'] ?? 0);
    if (function_exists('apcu_fetch')) {
        $ok = false;
        $hit = apcu_fetch('flow_ixc_gen', $ok);
        if ($ok) {
            $gen = (int) $hit;
            $GLOBALS['_FLOW_INKORG_VIEW_CACHE_GEN'] = $gen;
        }
    }
    return $gen;
}

function flow_inkorg_view_count_key_extra(): string
{
    $bits = [
        'nv',
        '1',
        (string) ($_GET['view'] ?? ''),
        (string) ($_GET['vy'] ?? ''),
        (string) ($_GET['scope'] ?? ''),
        (string) ($_GET['ko'] ?? ''),
        (string) ($_GET['produkt'] ?? ''),
        (string) ($_GET['typ'] ?? ''),
        (string) ($_GET['q'] ?? ''),
        (string) ($_GET['alder'] ?? ''),
        // Förvalet ingår: värmare/cron (utan boot) och sidladdning (med boot) får olika nyckel.
        flow_inkorg_view_ansvarig_active(),
    ];

    return implode('|', $bits);
}

function flow_inkorg_view_cache_forget(?PDO $pdo = null): void
{
    $gen = flow_inkorg_view_cache_gen() + 1;
    $GLOBALS['_FLOW_INKORG_VIEW_CACHE_GEN'] = $gen;
    if (function_exists('apcu_store')) {
        apcu_store('flow_ixc_gen', $gen, 7 * 86400);
    }
    if (class_exists('APCUIterator')) {
        try {
            foreach (new APCUIterator('/^flow_ixc_/', APC_ITER_KEY) as $item) {
                $key = is_array($item) ? (string) ($item['key'] ?? '') : '';
                if ($key !== '' && $key !== 'flow_ixc_gen' && function_exists('apcu_delete')) {
                    apcu_delete($key);
                }
            }
        } catch (Throwable) {
        }
    }
    if (!$pdo instanceof PDO && function_exists('flow_inkorg_store_pdo')) {
        $pdo = flow_inkorg_store_pdo();
    }
    if ($pdo instanceof PDO) {
        try {
            flow_inbox_count_cache_forget_runtime($pdo);
        } catch (Throwable) {
        }
    }
}

/**
 * @param list<array<string, mixed>> $light
 * @param list<array<string, mixed>> $menu
 * @return array<string, int>
 */
function flow_inkorg_view_count_menu(array $light, array $menu, string $box, string $me, bool $countGranska = true): array
{
    $store = function_exists('flow_inkorg_fast_count_store') ? flow_inkorg_fast_count_store() : null;
    $counts = [];
    $scopeEgna = function_exists('flow_inkorg_list_scope') && flow_inkorg_list_scope() === 'egna' && $me !== '';
    // Samma Ansvarig som listan (adress eller förval). Annars visar menyn ett annat tal än listan (#1264).
    $ansvarig = function_exists('flow_inkorg_view_ansvarig_active') ? flow_inkorg_view_ansvarig_active() : '';
    foreach ($menu as $view) {
        if (!is_array($view)) {
            continue;
        }
        $id = (string) ($view['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $filter = (array) ($view['filter'] ?? []) + ['company' => $box, 'me' => $me];
        if ($ansvarig !== '' && !array_key_exists('ansvarig', $filter)) {
            $filter['ansvarig'] = $ansvarig;
        }
        if ($scopeEgna && trim((string) ($filter['assignee'] ?? '')) === '' && trim((string) ($filter['ansvarig'] ?? '')) === '') {
            $filter['assignee'] = 'me';
        }
        // Tom läsning (inga arbetsrader) behåller mappfiltret: påsen ska då vara en ren nollpåse som inte skrivs (inkorg_count_zero_test).
        // Utan SQL-lager listas mappflikarna (view=v-inkorg) med mappens predikat (flow_inkorg_thread_matches), inte med
        // vyplanen. Räknaren ska då också behålla mappfiltret, annars räknas Service-ärenden i Inkorg (#1419).
        if ($light !== [] && $store instanceof FlowPdoInkorgStore) {
            $filter = flow_inkorg_view_count_plan_filter($filter);
            if (in_array((string) ($filter['view'] ?? ''), ['att-gora', 'information'], true)) {
                // Listan skickar ingen me: planen fyller i flow_egna_me_id(). Ett eget me här kan vara en annan person
                // än listans (gäst i demon) och gav 0 för Mig (#1381).
                $filter['me'] = '';
            }
        }
        $counts[$id] = flow_inkorg_view_count_one($store, $light, $filter);
    }
    if ($countGranska) {
        $granska = ['view' => 'granska', 'company' => $box, 'me' => $me];
        if ($scopeEgna) {
            $granska['assignee'] = 'me';
        }
        if ($ansvarig !== '') {
            $granska['ansvarig'] = $ansvarig;
        }
        $counts['granska'] = flow_inkorg_view_count_one($store, $light, $granska);
    }
    // Väntar-fliken: samma plan och Ansvarig som listan. Utan det föll fliken tillbaka på kötalet (flow_inkorg_view_queue_counts),
    // som räknar utan Ansvarig och visade 6 mot listans 1 (#1264, #1381).
    $vantar = ['view' => 'vantar', 'company' => $box, 'me' => ''];
    if ($scopeEgna) {
        $vantar['assignee'] = 'me';
    }
    if ($ansvarig !== '') {
        $vantar['ansvarig'] = $ansvarig;
    }
    if ($light !== []) {
        $counts['vantar'] = flow_inkorg_view_count_one($store, $light, $vantar);
    }

    return $counts;
}

/**
 * Menyns Att göra (mappen inkorg) och Information räknas med samma plan som listan i fliken (#1381, #1264).
 * Mappens eget predikat (flow_inkorg_folder_thread) har inget statusvillkor och räknade Väntar-ärenden med, och
 * Skräp, Information och Väntar hamnade därför i fel flik: räknaren visade fler än listan. Nu är talet listans total
 * (samma plan, samma Ansvarig, samma bolag). Övriga mappar (Service, Alla, Historik) är orörda.
 *
 * @param array<string, mixed> $filter
 * @return array<string, mixed>
 */
function flow_inkorg_view_count_plan_filter(array $filter): array
{
    if (trim((string) ($filter['view'] ?? '')) !== '') {
        return $filter;
    }
    $folder = trim((string) ($filter['folder'] ?? ''));
    $view = ['inkorg' => 'att-gora', 'information' => 'information'][$folder] ?? '';
    if ($view === '') {
        return $filter;
    }
    unset($filter['folder']);
    $filter['view'] = $view;

    return $filter;
}

/**
 * @param list<array<string, mixed>> $light
 * @param array<string, mixed> $filter
 */
function flow_inkorg_view_count_one(?FlowPdoInkorgStore $store, array $light, array $filter): int
{
    $view = mb_strtolower(trim((string) ($filter['view'] ?? '')));
    $planViews = ['att-gora', 'vantar', 'klart', 'information', 'skrap', 'skrappost', 'alla', 'granska', 'oppen', 'skickade', 'utkast'];
    // Sparade mappar (Inkorg, Parkerat, Historik) räknas med samma predikat som listan.
    if (!in_array($view, $planViews, true)) {
        // Mappens predikat känner inte Ansvarig (#1264): lägg på samma ansvarig-kontroll som planen.
        $ansvarigPlan = trim((string) ($filter['ansvarig'] ?? '')) !== ''
            ? flow_inkorg_view_plan_from_filter(['view' => 'att-gora', 'ansvarig' => $filter['ansvarig'], 'me' => $filter['me'] ?? '', 'company' => $filter['company'] ?? ''])
            : null;
        $n = 0;
        foreach ($light as $row) {
            if (is_array($row) && function_exists('flow_inkorg_thread_matches') && flow_inkorg_thread_matches($row, $filter)
                && ($ansvarigPlan === null || flow_inkorg_view_ansvarig_ok($row, $ansvarigPlan))) {
                $n++;
            }
        }

        return $n;
    }
    if ($store instanceof FlowPdoInkorgStore && $store->listStamp() !== '') {
        $n = $store->countViewPlan(flow_inkorg_view_plan_from_filter($filter));
        $company = (string) ($filter['company'] ?? '');
        if ($company !== '' && function_exists('flow_inkorg_fast_unlisted_import_matches')) {
            $n += flow_inkorg_fast_unlisted_import_matches($store, $company, $filter);
        }
        return $n;
    }
    $n = 0;
    foreach ($light as $row) {
        if (is_array($row) && flow_inkorg_view_matches_thread($row, $filter)) {
            $n++;
        }
    }

    return $n;
}

/**
 * Samma planer som kötalen. $me null är den inloggade, samma som sidan.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_view_queue_plans(string $box, ?string $me = null, ?int $now = null): array
{
    if ($me === null) {
        $me = function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    }
    $base = ['company' => $box, 'me' => $me];
    if ($now !== null) {
        $base['now'] = $now;
    }

    return [
        flow_inkorg_view_plan('att-gora', ['ansvarig' => 'mig'] + $base),
        flow_inkorg_view_plan('att-gora', ['ansvarig' => 'otilldelad'] + $base),
        flow_inkorg_view_plan('att-gora', $base),
        flow_inkorg_view_plan('vantar', $base),
        flow_inkorg_view_plan('klart', $base),
    ];
}

/** @return array<string, int> */
function flow_inkorg_view_queue_counts(FlowPdoInkorgStore $store, string $box, ?int $now = null, ?string $me = null): array
{
    $plans = flow_inkorg_view_queue_plans($box, $me, $now);
    $nums = $store->countViewPlans($plans);
    // Samma tillägg som listan (flow_inkorg_view_sql_page) och menytalet (flow_inkorg_view_count_one):
    // importkopior som inte ligger i SQL, med samma predikat. Utan dem visade chippet färre än listan.
    if ($box !== '' && function_exists('flow_inkorg_fast_unlisted_import_matches')) {
        foreach ($plans as $i => $plan) {
            $filter = ['view' => (string) ($plan['mode'] ?? ''), 'company' => $box, 'me' => (string) ($plan['me'] ?? '')];
            if ((string) ($plan['ansvarig'] ?? '') !== '') {
                $filter['ansvarig'] = (string) $plan['ansvarig'];
            }
            $nums[$i] = (int) ($nums[$i] ?? 0) + flow_inkorg_fast_unlisted_import_matches($store, $box, $filter);
        }
    }

    return [
        'mina' => (int) ($nums[0] ?? 0),
        'otilldelade' => (int) ($nums[1] ?? 0),
        'oppna' => (int) ($nums[2] ?? 0),
        'parkerade' => (int) ($nums[3] ?? 0),
        'stangda' => (int) ($nums[4] ?? 0),
    ];
}

/**
 * Tidsnyckeln för sorteringen: updated_at (den tid listan visar) som unix-tid. SQL-rader har
 * «Y-m-d H:i:s» i kundens tidszon och importrader ISO 8601 med tidszon, så strängjämförelse ger fel ordning.
 * Saknas tidszon i strängen används FLOW_TZ, inte processens standardzon (CLI är UTC).
 *
 * @param array<string, mixed> $row
 */
function flow_inkorg_view_time_key(array $row): int
{
    $raw = trim((string) ($row['updated_at'] ?? ''));
    if ($raw === '') {
        return 0;
    }
    try {
        return (new DateTimeImmutable($raw, new DateTimeZone(FLOW_TZ)))->getTimestamp();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Nyast först, samma tie-break som SQL (id DESC). Negativt tal betyder att $a kommer före $b.
 *
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_inkorg_view_newer_first(array $a, array $b): int
{
    $at = flow_inkorg_view_time_key($a);
    $bt = flow_inkorg_view_time_key($b);
    if ($at !== $bt) {
        return $at > $bt ? -1 : 1;
    }

    return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
}

/**
 * Sidan i sorteringen när importrader blandas in. SQL-raderna behåller databasens ordning
 * (list_at DESC, id DESC) och importraderna sätts in på sin tid. Då hamnar ingen rad på två sidor
 * och ingen försvinner, eftersom varje sida är en prefix-konsekvent del av samma lista.
 *
 * @param list<array<string, mixed>> $head SQL-rader från början av listan till och med sidan, i SQL-ordning
 * @param list<array<string, mixed>> $extra importrader
 * @return list<array<string, mixed>>
 */
function flow_inkorg_view_import_page(array $head, array $extra, int $page, int $size): array
{
    $imports = $extra;
    usort($imports, 'flow_inkorg_view_newer_first');
    $all = [];
    $i = 0;
    $j = 0;
    $n = count($head);
    $m = count($imports);
    while ($i < $n && $j < $m) {
        if (flow_inkorg_view_newer_first($imports[$j], $head[$i]) < 0) {
            $all[] = $imports[$j++];
        } else {
            $all[] = $head[$i++];
        }
    }
    while ($i < $n) {
        $all[] = $head[$i++];
    }
    while ($j < $m) {
        $all[] = $imports[$j++];
    }

    return array_values(array_slice($all, ($page - 1) * $size, $size));
}

/**
 * @param array<string, mixed> $filter
 * @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int, exact: bool, search_widened: bool, others_from: int}
 */
/**
 * Gemensamt filter för bricka och lista: bolag, person och det Ansvarig-värde adressen har.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_view_badge_shared(string $box, string $me): array
{
    // Tom me fylls i view_plan med flow_egna_me_id(), samma som listan.
    unset($me);
    $filter = ['company' => $box];
    $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';
    $egnaMe = $scope === 'egna' && function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    if ($egnaMe !== '') {
        $filter['assignee'] = 'me';
    }
    $designAs = function_exists('flow_inkorg_design_assignee_filter') ? flow_inkorg_design_assignee_filter() : '';
    if ($designAs !== '') {
        $filter['assignee'] = $designAs;
    }
    $ansvarig = flow_inkorg_view_ansvarig_active();
    if ($ansvarig !== '') {
        $filter['ansvarig'] = $ansvarig;
    }
    if (isset($_GET['alder']) && trim((string) $_GET['alder']) !== '') {
        $filter['alder'] = trim((string) $_GET['alder']);
    }
    $produkt = function_exists('flow_inkorg_produkt_filter') ? flow_inkorg_produkt_filter() : '';
    if ($produkt !== '') {
        $filter['offer'] = $produkt;
    }
    $ko = function_exists('flow_inkorg_queue') ? flow_inkorg_queue() : '';
    if ($ko !== '') {
        $filter['queue'] = $ko;
    }
    $typ = trim((string) ($_GET['typ'] ?? ''));
    $typ = function_exists('flow_inkorg_type_url') ? flow_inkorg_type_url($typ) : $typ;
    if ($typ !== '' && function_exists('flow_inkorg_type_list') && in_array($typ, flow_inkorg_type_list(), true)) {
        $filter['type'] = $typ;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $filter['q'] = $q;
    }

    return $filter;
}

/**
 * Listans total. Samma tal som brickan: countViewPlan plus olagrade importkopior.
 *
 * @param array<string, mixed> $filter
 */
function flow_inkorg_view_selection_total(FlowPdoInkorgStore $store, array $filter): int
{
    $t0 = microtime(true);
    $plan = flow_inkorg_view_plan_from_filter($filter);
    $n = $store->countViewPlan($plan);
    $company = (string) ($filter['company'] ?? '');
    if ($company !== '' && function_exists('flow_inkorg_fast_unlisted_import_matches')) {
        $n += flow_inkorg_fast_unlisted_import_matches($store, $company, $filter);
    }
    flow_inkorg_sok_span(trim((string) ($filter['q'] ?? '')) !== '', 'sok_total', $t0);

    return $n;
}

/** Server-Timing för sökvägen (KOM-176): bara när ett sökord är satt. Bara mätning. */
function flow_inkorg_sok_span(bool $searching, string $name, float $t0): void
{
    if ($searching && function_exists('flow_timing_add')) {
        flow_timing_add($name, microtime(true) - $t0);
    }
}

/**
 * Filter för Att göra. Märkets olästa räknas med samma urval som vyn.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_view_att_gora_filter(string $box, string $me): array
{
    $filter = flow_inkorg_view_badge_shared($box, $me);
    $filter['view'] = 'att-gora';

    return flow_inkorg_view_request_filter($filter, 'att-gora');
}

/**
 * En siffra per designvy. Samma plan (viewPlanWhere) som flow_inkorg_view_sql_page.
 *
 * @return array<string, int>
 */
function flow_inkorg_view_badge_map(FlowPdoInkorgStore $store, string $box, string $me, bool $folders = false): array
{
    $shared = flow_inkorg_view_badge_shared($box, $me);
    $views = ['att-gora', 'vantar', 'klart', 'information', 'skrap', 'skrappost', 'alla'];
    $plans = [];
    $filters = [];
    foreach ($views as $view) {
        $filter = $shared;
        $filter['view'] = $view;
        $filter = flow_inkorg_view_request_filter($filter, $view);
        $filters[$view] = $filter;
        $plans[$view] = flow_inkorg_view_plan_from_filter($filter);
    }
    // Mappflikarna listas med mappfiltret (folder), som har egna undantag: Alla utesluter stängda och raderade, Inkorg service.
    if ($folders) {
        foreach (['v-inkorg' => 'inkorg', 'v-alla' => 'alla'] as $tabId => $folder) {
            $filter = $shared;
            $filter['folder'] = $folder;
            $filter = flow_inkorg_view_request_filter($filter, '');
            $filters[$tabId] = $filter;
            $plans[$tabId] = flow_inkorg_view_plan_from_filter($filter);
        }
    }
    $sokT0 = microtime(true);
    $nums = $store->badgeCounts($plans);
    flow_inkorg_sok_span(trim((string) ($shared['q'] ?? '')) !== '', 'sok_counts', $sokT0);
    $out = [];
    foreach (array_keys($plans) as $view) {
        $n = (int) ($nums[$view] ?? 0);
        if ($box !== '' && function_exists('flow_inkorg_fast_unlisted_import_matches')) {
            $n += flow_inkorg_fast_unlisted_import_matches($store, $box, $filters[$view]);
        }
        $out[$view] = $n;
    }

    return $out;
}

/**
 * Sparade vyer i menyn räknas med listans plan och aktiv Ansvarig (en badgeCounts-fråga för alla).
 * Enda stället som sätter sparade vyers tal, för sidopanelen och counts-svaret. Historikvyer rörs inte.
 *
 * @param array<string, int> $counts
 * @return array<string, int>
 */
function flow_inkorg_saved_view_plan_counts(array $counts, string $box, FlowPdoInkorgStore $store, ?string $open = null): array
{
    if ($box === '' || !function_exists('flow_inkorg_views') || !function_exists('flow_inkorg_menu_views') || !function_exists('flow_inkorg_company_views')) {
        return $counts;
    }
    $open = $open ?? trim((string) ($_GET['view'] ?? '')); // öppen sparad vy utanför menyn får också sitt tal
    // Samma adressfilter som listan lägger på vyn (forbered.php): typ, produkt, kö, sök och personfilter.
    // q gäller alltid från adressen, även tom, som i listan.
    $url = array_intersect_key(flow_inkorg_view_badge_shared($box, ''), array_flip(['type', 'offer', 'queue', 'q', 'assignee'])) + ['q' => ''];
    $open = ($open !== '' && function_exists('flow_inkorg_view_is_saved_id') && flow_inkorg_view_is_saved_id($open)) ? $open : ''; // samma nyckel för 'v-inkorg' och tom adress
    $key = $box . '|' . $open . '|' . flow_inkorg_view_ansvarig_active() . '|' . json_encode($url)
        . '|' . (function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : '')
        . '|' . (function_exists('flow_inkorg_scope_me_id') ? flow_inkorg_scope_me_id() : '')
        . '|' . (function_exists('flow_egna_me_id') ? flow_egna_me_id() : '')
        . '|' . (function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : (function_exists('flow_tenant_id') ? flow_tenant_id() : 0))
        . '|' . (string) ($_GET['alder'] ?? '');
    // En räkning per request: counts_publish, forbered och sidopanelen delar resultatet.
    $nums = &$GLOBALS['_FLOW_SAVED_VIEW_NUMS'][$key];
    if ($nums === null) {
        $nums = [];
        $plans = [];
        $filters = [];
        foreach (flow_inkorg_menu_views(flow_inkorg_company_views(flow_inkorg_views(), $box), $open) as $v) {
            $vid = (string) ($v['id'] ?? '');
            $raw = (array) ($v['filter'] ?? []);
            if ($vid === '' || !flow_inkorg_view_is_saved_id($vid) || (string) ($raw['folder'] ?? '') === 'historik' || !empty($raw['historik']) || !empty($raw['deleted'])) {
                continue;
            }
            $filters[$vid] = flow_inkorg_view_request_filter($url + $raw + ['company' => $box, 'me' => ''], $vid);
            $plans[$vid] = flow_inkorg_view_plan_from_filter($filters[$vid]);
        }
        if ($plans !== []) {
            $sokT0 = microtime(true);
            try {
                foreach ($store->badgeCounts($plans) as $vid => $n) {
                    $nums[$vid] = (int) $n + (function_exists('flow_inkorg_fast_unlisted_import_matches') ? flow_inkorg_fast_unlisted_import_matches($store, $box, $filters[$vid]) : 0);
                }
                flow_inkorg_sok_span(trim((string) ($url['q'] ?? '')) !== '', 'sok_saved', $sokT0);
            } catch (Throwable $e) {
                if (function_exists('flow_inkorg_trace_event')) {
                    flow_inkorg_trace_event('saved_view_counts', $e);
                }
                $nums = null; // inget memo av ett misslyckat försök
                return $counts;
            }
        }
    }

    return $nums + $counts;
}

/** Som flow_inkorg_saved_view_plan_counts, med SQL-lagret hämtat själv. Orört utan SQL. */
function flow_inkorg_saved_view_plan_counts_auto(array $counts, string $box): array
{
    if ($counts === []) {
        return $counts; // tom påse = klienten hämtar counts separat (ix_part=counts); fyll den inte här
    }
    $store = function_exists('flow_inkorg_fast_count_store') ? flow_inkorg_fast_count_store() : null;

    return $store instanceof FlowPdoInkorgStore ? flow_inkorg_saved_view_plan_counts($counts, $box, $store) : $counts;
}

/**
 * Designvyer (Att göra, Väntar, Klart, Information, Skräp, Alla) och deras menyid får alltid
 * planens tal, oavsett vilken vy URL:en står på. Annars visar samma menyid olika tal
 * beroende på om sidan, listsvaret eller bakgrundsräkningen körde sist.
 *
 * @param array<string, int> $counts
 * @return array<string, int>
 */
function flow_inkorg_view_badge_overlay(array $counts, string $box, string $me, bool $ignoreStamp = false): array
{
    unset($GLOBALS['_FLOW_KLART_SET']);
    if (!function_exists('flow_inkorg_use_sql') || !flow_inkorg_use_sql() || !function_exists('flow_inkorg_pdo_store')) {
        return $counts;
    }
    $store = flow_inkorg_pdo_store();
    // $ignoreStamp: sidan räknar direkt mot raderna i inkorg_list när stämpeln saknas och det inte finns något annat tal än 0.
    if (!$store instanceof FlowPdoInkorgStore || (!$ignoreStamp && $store->listStamp() === '')) {
        return $counts;
    }
    try {
        $map = flow_inkorg_view_badge_map($store, $box, $me, true);
        $klart = flow_inkorg_view_klart_total($box, $me);
    } catch (Throwable $e) {
        if (function_exists('flow_inkorg_trace_event')) {
            flow_inkorg_trace_event('badge.overlay', $e);
        }

        return $counts;
    }
    $alias = [
        'att-gora' => 'v-inkorg',
        'information' => 'v-information',
        'klart' => 'v-historik',
        'alla' => 'v-alla',
    ];
    foreach ($map as $view => $n) {
        $counts[$view] = $n;
        if (isset($alias[$view])) {
            $counts[$alias[$view]] = $n;
        }
    }
    // Klart-listan visar Historik (stängda + importarkivet), så menyn visar samma tal.
    if ($klart >= 0) {
        $counts['klart'] = $klart;
        $counts['v-historik'] = $klart;
        $GLOBALS['_FLOW_KLART_SET'] = true;
    }
    // Mappflikarna visar listans tal, inte vyplanens (se badge_map).
    foreach (['v-inkorg', 'v-alla'] as $tabId) {
        if (isset($map[$tabId])) {
            $counts[$tabId] = $map[$tabId];
        }
    }

    return $counts;
}

/**
 * Klart-listans total: samma anrop som Historik-listan (flow_inkorg_fast_historik_listed).
 * Billig: en COUNT över inkorg_list och importarkivet för bolaget. -1 utan bolag.
 */
function flow_inkorg_view_klart_total(string $box, string $me): int
{
    if ($box === '' || !function_exists('flow_inkorg_historik_total_noddl')) {
        return -1;
    }
    $shared = flow_inkorg_view_badge_shared($box, $me);
    $who = (string) ($shared['assignee'] ?? '');
    $whoId = function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '';
    if (function_exists('flow_inkorg_list_scope') && flow_inkorg_list_scope() === 'egna' && function_exists('flow_egna_me_id')) {
        $whoId = flow_egna_me_id();
    }
    $q = (string) ($shared['q'] ?? '');
    $sokT0 = microtime(true);
    $total = (int) flow_inkorg_historik_total_noddl($box, $who, $whoId, $q);
    flow_inkorg_sok_span(trim($q) !== '', 'sok_klart', $sokT0);

    return $total;
}

/**
 * @param array<string, mixed> $filter
 * @return array{rows: list<array<string, mixed>>, total: int, pages: int, page: int, exact: bool, search_widened: bool, others_from: int}
 */
function flow_inkorg_view_sql_page(FlowPdoInkorgStore $store, array $filter, int $page, int $size): array
{
    $plan = flow_inkorg_view_plan_from_filter($filter);
    $klart = (string) ($plan['mode'] ?? '') === 'klart';
    $allT0 = microtime(true);
    if ($klart) {
        $backT0 = microtime(true);
        $store->backfillListStatus();
        if (function_exists('flow_timing_span')) {
            flow_timing_span('historik_backfill', microtime(true) - $backT0);
        }
    }
    $filterT0 = microtime(true);
    $total = flow_inkorg_view_selection_total($store, $filter);
    if ($klart && function_exists('flow_timing_span')) {
        flow_timing_span('folder_filter', microtime(true) - $filterT0);
    }
    $size = $size < 1 ? 1 : $size;
    $pages = $total < 1 ? 1 : (int) ceil($total / $size);
    if ($pages < 1) {
        $pages = 1;
    }
    if ($page < 1) {
        $page = 1;
    }
    if ($page > $pages) {
        $page = $pages;
    }
    if ($size > 0) {
        $GLOBALS['_FLOW_LIST_WORKING_LIMIT'] = $size;
    }
    if (in_array((string) ($plan['mode'] ?? ''), ['att-gora', 'oppen', 'alla', 'information', 'skrap', 'skrappost', 'vantar', 'granska', 'skickade', 'utkast'], true)) {
        $GLOBALS['_FLOW_LIST_WORKING_CALLS'] = (int) ($GLOBALS['_FLOW_LIST_WORKING_CALLS'] ?? 0) + 1;
    }
    $listT0 = microtime(true);
    $ids = $store->idsViewPlan($plan, $size, ($page - 1) * $size);
    $rows = $store->listRowsByIds($ids);
    flow_inkorg_sok_span(trim((string) ($filter['q'] ?? '')) !== '', 'sok_list', $listT0);
    if ($klart && function_exists('flow_timing_span')) {
        flow_timing_span('view_list', microtime(true) - $listT0);
    }
    $company = (string) ($filter['company'] ?? '');
    $importT0 = microtime(true);
    if ($company !== '' && function_exists('flow_inkorg_fast_unlisted_import_rows')) {
        $extra = flow_inkorg_fast_unlisted_import_rows($store, $company, $filter);
        if ($extra !== []) {
            // total kommer från flow_inkorg_view_selection_total, som redan räknat importraderna.
            $pages = max(1, (int) ceil($total / $size));
            if ($page > $pages) {
                $page = $pages;
            }
            // Importraderna blandas in i sorteringen, så SQL-raderna måste räknas från början av listan.
            $head = $store->listRowsByIds($store->idsViewPlan($plan, $page * $size, 0));
            $rows = flow_inkorg_view_import_page($head, $extra, $page, $size);
        }
    }
    if ($klart && function_exists('flow_timing_span')) {
        flow_timing_span('import_match', microtime(true) - $importT0);
        flow_timing_span('historik_page', microtime(true) - $allT0);
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'pages' => $pages,
        'page' => $page,
        'exact' => true,
        'search_widened' => false,
        'others_from' => -1,
    ];
}
