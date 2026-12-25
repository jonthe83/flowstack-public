<?php

declare(strict_types=1);

/**
 * Läsbudgetens återställning, listans sortering, sökning och kontaktlistans vy.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/crm/CrmList.php';
require_once __DIR__ . '/senast_kontakt.php';

function flow_pdo_read_budget_clear(PDO $pdo): void
{
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return;
    }
    try {
        $pdo->exec('SET SESSION MAX_EXECUTION_TIME=0');
    } catch (Throwable) {
    }
    try {
        $pdo->exec('SET SESSION max_statement_time=0');
    } catch (Throwable) {
    }
}

function flow_kontakt_has_address(array $row): bool
{
    return trim((string) ($row['street'] ?? '')) !== '';
}

/** Svensk bokstavsordning (…z å ä ö). Tom gata sorteras sist av anroparen. */
function flow_kontakt_sort_key(string $text): string
{
    $text = trim($text);
    if (function_exists('mb_strtolower')) {
        $text = mb_strtolower($text, 'UTF-8');
    } else {
        $text = strtolower($text);
    }
    $text = strtr($text, [
        'å' => '{',
        'ä' => '|',
        'ö' => '}',
        'é' => 'e',
        'ü' => 'u',
    ]);
    $padded = preg_replace_callback('/\d+/', static function (array $m): string {
        return str_pad($m[0], 8, '0', STR_PAD_LEFT);
    }, $text);
    return is_string($padded) ? $padded : $text;
}

function flow_kontakt_list_name(array $row): string
{
    $fallback = '';
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name === '' || (str_contains($name, '@') && flow_kontakt_name_is_email($name))) {
            continue;
        }
        if (!empty($owner['contact'])) {
            return $name;
        }
        if ($fallback === '') {
            $fallback = $name;
        }
    }
    return $fallback;
}

/**
 * Diskret radtext: företag, namn som saknas, konflikt. Inte chips.
 * $listName är redan uträknat visningsnamn, så listan inte slår upp det igen.
 */
function flow_kontakt_list_marks(array $row, ?string $listName = null): string
{
    $marks = [];
    if ((string) ($row['kind'] ?? '') === 'company') {
        $marks[] = 'Företag';
    }
    if (!empty($row['name_missing']) && ($listName ?? flow_kontakt_list_name($row)) === '') {
        $marks[] = 'namn saknas';
    }
    if (!empty($row['conflict'])) {
        $marks[] = 'granska';
    }
    return implode(' · ', $marks);
}

/** Nya rader i Övrigt. Text som redan fanns räknas inte. */
function flow_kontakt_ovrigt_added_lines(string $before, string $after): int
{
    $before = trim($before);
    $after = trim($after);
    if ($after === '' || $after === $before) {
        return 0;
    }
    $extra = $after;
    if ($before !== '' && str_starts_with($after, $before)) {
        $extra = trim(substr($after, strlen($before)));
    }
    if ($extra === '') {
        return 0;
    }
    $parts = preg_split("/\r\n|\n|\r/", $extra) ?: [];
    $count = 0;
    foreach ($parts as $part) {
        if (trim((string) $part) !== '') {
            $count++;
        }
    }
    return $count;
}

/** Fritext «Övrigt». Nyckeln är ovrigt; note/extra läses om en annan gren hann skriva dit. */
function flow_kontakt_ovrigt(array $row): string
{
    foreach (['ovrigt', 'övrigt', 'note', 'notes', 'extra'] as $key) {
        $text = trim((string) ($row[$key] ?? ''));
        if ($text !== '') {
            return $text;
        }
    }
    return '';
}

function flow_kontakt_search_hay(array $row): string
{
    $parts = [
        (string) ($row['street'] ?? ''),
        (string) ($row['postal_code'] ?? ''),
        (string) ($row['city'] ?? ''),
        (string) ($row['fastighetsbeteckning'] ?? ''),
        flow_kontakt_row_email($row),
        flow_kontakt_row_phone($row),
        flow_kontakt_ovrigt($row),
    ];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $parts[] = (string) ($owner['name'] ?? '');
        }
    }
    return flow_kontakt_fold_text(implode(' ', $parts));
}

function flow_kontakt_matches_query(array $row, string $query): bool
{
    if ($query === '') {
        return true;
    }
    $id = (string) ($row['id'] ?? '');
    if ($id !== '' && ($query === $id || $query === flow_kontakt_fold_text($id))) {
        return true;
    }
    $hay = flow_kontakt_search_hay($row);
    $words = array_values(array_filter(explode(' ', $query), static fn (string $w): bool => $w !== ''));
    if (count($words) <= 1) {
        $tight = str_replace(' ', '', $query);
        return str_contains($hay, $query) || ($tight !== '' && str_contains($hay, $tight));
    }
    // Multi-word AND: each word must appear somewhere in the hay.
    $hayPhone = preg_replace('/[^\d]/', '', $hay) ?? '';
    foreach ($words as $word) {
        $wordDigits = preg_replace('/[^\d]/', '', $word) ?? '';
        $isPhone = strlen($wordDigits) >= 4 && $wordDigits === $word;
        if ($isPhone && str_contains($hayPhone, $wordDigits)) {
            continue;
        }
        if (!str_contains($hay, $word)) {
            return false;
        }
    }
    return true;
}

/** Normalize phone for search: strip non-digits, treat +46 and leading 0 as same. */
function flow_kontakt_search_phone_norm(string $phone): string
{
    $digits = preg_replace('/[^\d]/', '', $phone) ?? '';
    if (str_starts_with($digits, '46') && strlen($digits) >= 9) {
        $digits = '0' . substr($digits, 2);
    }
    return $digits;
}

/** Söksträngen är ett helt kontakt-id (kt_…), inte ett prefix. */
function flow_kontakt_exact_id(string $query): string
{
    $folded = flow_kontakt_fold_text($query);
    if ($folded === '' || preg_match('/^kt_[a-z0-9]+$/', $folded) !== 1) {
        return '';
    }
    foreach ([$folded, trim($query)] as $candidate) {
        if ($candidate === '') {
            continue;
        }
        $row = flow_kontakt_get($candidate);
        if (is_array($row) && (string) ($row['id'] ?? '') !== '') {
            return (string) $row['id'];
        }
    }
    return '';
}

/**
 * Bolag från kontaktens eget fält plus kopplade påminnelser, ordrar och bokningar.
 * En kontakt utan känt bolag syns i båda, så importen inte försvinner.
 *
 * @return array<string, array<string, true>>
 */
function flow_kontakter_office_map(?FlowStore $store): array
{
    $map = [];
    if (!$store instanceof FlowStore) {
        return $map;
    }
    $add = static function (array &$map, string $id, ?string $company): void {
        $id = trim($id);
        $company = flow_normalize_company($company);
        if ($id === '' || $company === null) {
            return;
        }
        $map[$id][$company] = true;
    };
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row)) {
            $add($map, (string) ($row['contact_id'] ?? ''), function_exists('flow_reminder_company') ? flow_reminder_company($row) : (string) ($row['company'] ?? ''));
        }
    }
    if (flow_kontakt_orders_enabled() && function_exists('flow_purchase_all') && (!function_exists('flow_purchase_sql_live') || flow_purchase_sql_live() instanceof PDO)) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $add($map, (string) ($row['contact_id'] ?? ''), (string) ($row['company'] ?? ''));
            }
        }
    }
    foreach ($store->listAllBookings() as $row) {
        if (is_array($row)) {
            $company = function_exists('flow_booking_company') ? flow_booking_company($row) : (string) ($row['company'] ?? '');
            $add($map, (string) ($row['contact_id'] ?? ''), $company);
        }
    }
    return $map;
}

/**
 * @param array<string, true> $linked
 */
function flow_kontakt_matches_office(array $row, ?string $office, array $linked): bool
{
    $office = flow_normalize_company($office);
    if ($office === null) {
        return true;
    }
    $known = $linked;
    $stored = flow_normalize_company($row['company'] ?? null);
    if ($stored !== null) {
        $known[$stored] = true;
    }
    if ($known === []) {
        return true;
    }
    return isset($known[$office]);
}

/**
 * Svensk sortering på namn A–Ö (kund ≥ 2). Kontakter utan namn sorteras sist.
 *
 * @param array<string, array<string, mixed>> $rows
 * @param array<string, string> $names
 * @return array<string, array<string, mixed>>
 */
function flow_kontakter_sort_rows_by_name(array $rows, array $names = []): array
{
    $rank = [];
    foreach ($rows as $id => $row) {
        $name = array_key_exists($id, $names) ? (string) $names[$id] : flow_kontakt_list_name(is_array($row) ? $row : []);
        $rank[$id] = [
            $name === '' ? 1 : 0,
            flow_kontakt_sort_key($name),
            (string) ($row['id'] ?? $id),
        ];
    }
    uksort($rows, static function ($a, $b) use ($rank): int {
        $left = $rank[$a];
        $right = $rank[$b];
        if ($left[0] !== $right[0]) {
            return $left[0] <=> $right[0];
        }
        $cmp = strcmp($left[1], $right[1]);
        return $cmp !== 0 ? $cmp : strcmp($left[2], $right[2]);
    });
    return $rows;
}

/**
 * Svensk sortering. Nyckel och visningsnamn räknas en gång per rad, inte i varje jämförelse.
 *
 * @param array<string, array<string, mixed>> $rows
 * @param array<string, string> $names Förberäknat resultat från flow_kontakt_list_name, nycklat som $rows.
 * @return array<string, array<string, mixed>>
 */
function flow_kontakter_sort_rows(array $rows, array $names = []): array
{
    $rank = [];
    foreach ($rows as $id => $row) {
        $row = is_array($row) ? $row : [];
        $missing = !flow_kontakt_has_address($row);
        if ($missing) {
            $text = array_key_exists($id, $names) ? (string) $names[$id] : flow_kontakt_list_name($row);
        } else {
            $text = (string) ($row['street'] ?? '');
        }
        $rank[$id] = [
            $missing ? 1 : 0,
            flow_kontakt_sort_key($text),
            flow_kontakt_sort_key((string) ($row['city'] ?? '')),
            (string) ($row['id'] ?? $id),
        ];
    }
    uksort($rows, static function ($a, $b) use ($rank): int {
        $left = $rank[$a];
        $right = $rank[$b];
        if ($left[0] !== $right[0]) {
            return $left[0] <=> $right[0];
        }
        $cmp = strcmp($left[1], $right[1]);
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcmp($left[2], $right[2]);
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp($left[3], $right[3]);
    });

    return $rows;
}

/**
 * @param array<string, mixed> $row
 * @return array{id:string,street:string,city:string,name:string,missing:bool,marks:string,hay:string}
 */
function flow_kontakt_catalog_row(string $id, array $row, ?string $listName = null): array
{
    $place = flow_kontakt_display_place($row);
    $name = $listName ?? flow_kontakt_list_name($row);
    $hay = flow_kontakt_fold_text(implode(' ', [
        $place['street'],
        $place['city'],
        $name,
        (string) ($row['postal_code'] ?? ''),
        function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '',
        function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '',
    ]));
    if (strlen($hay) > 160) {
        $hay = substr($hay, 0, 160);
    }

    return [
        'id' => $id,
        'street' => $place['street'],
        'city' => $place['city'],
        'name' => $name,
        'missing' => !flow_kontakt_has_address($row),
        'marks' => flow_kontakt_list_marks($row, $name),
        'hay' => $hay,
    ];
}

/**
 * Lista för sidan: bolag, chip, sök, svensk sortering, en sida åt gången.
 *
 * @return array{
 *   rows: array<string, array<string, mixed>>,
 *   total: int,
 *   next: int|null,
 *   counts: array{alla:int,adress:int,saknas:int},
 *   catalog: list<array{id:string,street:string,city:string,name:string,missing:bool,marks:string,hay:string}>
 * }
 */
/**
 * @param array{
 *   rows: array<string, array<string, mixed>>,
 *   total: int,
 *   next: int|null,
 *   counts: array{alla:int,adress:int,saknas:int},
 *   catalog: list<array{id:string,street:string,city:string,name:string,missing:bool,marks:string,hay:string}>,
 *   paged?: bool,
 *   pinned?: array<string, array<string, mixed>>
 * } $view
 * @return array{
 *   rows: array<string, array<string, mixed>>,
 *   total: int,
 *   next: int|null,
 *   counts: array{alla:int,adress:int,saknas:int},
 *   catalog: list<array{id:string,street:string,city:string,name:string,missing:bool,marks:string,hay:string}>,
 *   paged?: bool,
 *   pinned?: array<string, array<string, mixed>>
 * }
 */
function flow_kontakter_reveal(array $view, string $query, string $pinId): array
{
    $ids = [];
    $exact = flow_kontakt_exact_id($query);
    if ($exact !== '') {
        $ids[] = $exact;
    }
    $pinId = trim($pinId);
    if ($pinId !== '' && !in_array($pinId, $ids, true)) {
        $ids[] = $pinId;
    }
    foreach ($ids as $id) {
        if (isset($view['rows'][$id])) {
            continue;
        }
        $row = flow_kontakt_get($id);
        if (!is_array($row)) {
            continue;
        }
        $row['id'] = (string) ($row['id'] ?? $id);
        $view['rows'] = [$id => $row] + $view['rows'];
        // Hämtad en gång här. Kortet återanvänder raden i stället för att läsa registret igen.
        $view['pinned'][$id] = $row;
        $view['total'] = (int) ($view['total'] ?? 0) + 1;
        $known = false;
        foreach ($view['catalog'] as $item) {
            if ((string) ($item['id'] ?? '') === $id) {
                $known = true;
                break;
            }
        }
        if (!$known) {
            $view['catalog'][] = flow_kontakt_catalog_row($id, $row);
        }
    }
    return $view;
}

function flow_kontakter_view(?FlowStore $store, string $query, string $filter, ?string $office, int $limit, string $pinId = '', string $relation = '', string $sort = 'adress', array $listFilter = []): array
{
    $t0 = microtime(true);
    $view = flow_kontakter_view_rows($store, $query, $filter, $office, $limit, $pinId, $relation, $sort, $listFilter);
    if (function_exists('flow_timing_add')) {
        flow_timing_add('kontakt_list', microtime(true) - $t0);
    }
    if (isset($GLOBALS['_FLOW_RENDER_T0']) && (float) $GLOBALS['_FLOW_RENDER_T0'] <= $t0) {
        $GLOBALS['_FLOW_RENDER_T0'] = microtime(true);
    }

    return $view;
}

/**
 * @return array{
 *   rows: array<string, array<string, mixed>>,
 *   total: int,
 *   next: int|null,
 *   counts: array{alla:int,adress:int,saknas:int},
 *   catalog: list<array{id:string,street:string,city:string,name:string,missing:bool,marks:string,hay:string}>,
 *   paged?: bool,
 *   pinned?: array<string, array<string, mixed>>
 * }
 */
function flow_kontakter_view_rows(?FlowStore $store, string $query, string $filter, ?string $office, int $limit, string $pinId = '', string $relation = '', string $sort = 'adress', array $listFilter = []): array
{
    // Relationsfilter och -sortering gäller bara kund ≠ 1; kund 1 går som förut.
    $tenant = flow_tenant_param();
    if ($tenant === 1 || !crm_relation_valid($relation)) {
        $relation = '';
    }
    $byRelation = $tenant !== 1 && $sort === 'relation';
    $byName = $tenant !== 1 && $sort === 'namn';
    $rawQuery = trim($query);
    $pinId = trim($pinId);
    $query = flow_kontakt_fold_text($query);
    if (!in_array($filter, ['alla', 'adress', 'saknas'], true)) {
        $filter = 'alla';
    }
    $office = flow_normalize_company($office);
    $limit = max(1, $limit);
    // PHP_INT_MAX var signalen som läste hela registret. Listan är alltid en sida.
    if ($limit >= 100000) {
        $limit = 99999;
    }
    $sole = function_exists('flow_kontakter_sql_is_sole_source') && flow_kontakter_sql_is_sole_source();
    $sql = function_exists('flow_kontakter_list_ready_store') ? flow_kontakter_list_ready_store() : null;
    $contactFilter = $sql instanceof FlowPdoContactStore ? $sql->contactFilterClause($listFilter, (string) $office) : ['sql' => '', 'args' => []];
    // Snabbval (listFilter['sv']): ett fragment till mot contacts, samma väg som villkorsfiltret. Kastar frågan visas listan utan valet
    // (view['sv_failed']) i stället för att sidan faller.
    $contactFilterBase = $contactFilter;
    $svPdo = $sql instanceof FlowPdoContactStore && (string) ($listFilter['sv'] ?? '') !== '' ? flow_contact_store_pdo() : null;
    if ($svPdo instanceof PDO) {
        try {
            $sv = flow_kontakter_snabbval_where($svPdo, (string) $listFilter['sv']);
            $contactFilter = ['sql' => (string) ($contactFilter['sql'] ?? '') . $sv['sql'], 'args' => array_merge((array) ($contactFilter['args'] ?? []), $sv['args'])];
        } catch (Throwable) {
        }
    }
    // Sökningen i PHP täcker övrigt, fastighetsbeteckning och gata utan nummer. page() gör inte det.
    // Ett villkorsfilter måste ligga i samma SQL som sökningen, så sidan tar SQL-vägen då också.
    if ($sql instanceof FlowPdoContactStore && ($sole || $query === '' || (string) ($contactFilter['sql'] ?? '') !== '')) {
        $relWhere = $relation !== '' ? crm_list_where($relation, $tenant) : [];
        $runPage = static fn (array $cf): array => $byRelation
            ? $sql->pageByRelation($query, $filter, $office, $limit, !$sole, $tenant, $cf)
            : ($byName
                ? $sql->pageByName($query, $filter, $office, $limit, !$sole, $relWhere, $cf)
                : $sql->page($query, $filter, $office, $limit, !$sole, $relWhere, $cf));
        $svFailed = false;
        try {
            $page = $runPage($contactFilter);
        } catch (Throwable $e) {
            if ($contactFilter === $contactFilterBase) {
                throw $e;
            }
            $svFailed = true;
            $page = $runPage($contactFilterBase);
        }
        $total = (int) $page['total'];
        $rows = $page['rows'];
        $catalog = [];
        foreach ($rows as $id => $row) {
            $catalog[] = flow_kontakt_catalog_row((string) $id, $row);
        }
        $view = flow_kontakter_reveal([
            'rows' => $rows,
            'total' => $total,
            'next' => $limit < $total ? $limit : null,
            'counts' => $page['counts'],
            'catalog' => $catalog,
        ], $rawQuery, $pinId);
        // Ensam källa har alltid SQL-sidor. Annars samma data-kt-server som den fulla katalogen.
        if ($sole || (int) ($view['counts']['alla'] ?? 0) > count($view['rows'])) {
            $view['paged'] = true;
        }
        if ($svFailed) {
            $view['sv_failed'] = true;
        }

        return $view;
    }
    // Kartan används bara när ett bolag är valt. «Alla» läser inte påminnelserna.
    $officeMap = $office !== null ? flow_kontakter_office_map($store) : [];
    $inOffice = [];
    foreach (flow_kontakter_load() as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = (string) $id;
        if (!flow_kontakt_matches_office($row, $office, $officeMap[$key] ?? [])) {
            continue;
        }
        $row['id'] = (string) ($row['id'] ?? $key);
        $inOffice[$key] = $row;
    }
    $counts = ['alla' => count($inOffice), 'adress' => 0, 'saknas' => 0];
    $names = [];
    foreach ($inOffice as $key => $row) {
        if (flow_kontakt_has_address($row)) {
            $counts['adress']++;
        } else {
            $counts['saknas']++;
        }
        $names[$key] = flow_kontakt_list_name($row);
    }
    $sortedOffice = $byName ? flow_kontakter_sort_rows_by_name($inOffice, $names) : flow_kontakter_sort_rows($inOffice, $names);
    $matched = [];
    $catalog = [];
    $relMap = [];
    if ($relation !== '' || $byRelation) {
        $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
        try {
            if ($pdo instanceof PDO) {
                $st = $pdo->prepare('SELECT contact_id, relation FROM contact_relation WHERE tenant_id = ? LIMIT 200000');
                $st->execute([$tenant]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $relMap[(string) $r['contact_id']] = ['relation' => (string) $r['relation']];
                }
            }
        } catch (Throwable) {
            $relMap = []; // tabellen finns inte än: alla är okända
        }
    }
    foreach ($sortedOffice as $id => $row) {
        $catalog[] = flow_kontakt_catalog_row((string) $id, $row, $names[$id] ?? null);
        $has = flow_kontakt_has_address($row);
        if ($filter === 'adress' && !$has) {
            continue;
        }
        if ($filter === 'saknas' && $has) {
            continue;
        }
        if (!flow_kontakt_matches_query($row, $query)) {
            continue;
        }
        if ($relation !== '' && ($relMap[(string) $id]['relation'] ?? 'okänd') !== $relation) {
            continue;
        }
        $matched[(string) $id] = $row;
    }
    if ($byRelation) {
        $matched = crm_list_group_rows($matched, $relMap);
    }
    $total = count($matched);
    if ($limit < $total) {
        $matched = array_slice($matched, 0, $limit, true);
        $next = $limit;
    } else {
        $next = null;
    }
    return flow_kontakter_reveal([
        'rows' => $matched,
        'total' => $total,
        'next' => $next,
        'counts' => $counts,
        'catalog' => $catalog,
    ], $rawQuery, $pinId);
}

/** @return array<string, array<string, mixed>> */
function flow_kontakter_sorted(?string $query = null): array
{
    $limit = 99999;
    if (function_exists('flow_kontakter_sql_is_sole_source') && flow_kontakter_sql_is_sole_source()) {
        $limit = FLOW_KONTAKT_PAGE;
    }
    $view = flow_kontakter_view(null, (string) $query, 'alla', null, $limit);
    return $view['rows'];
}
