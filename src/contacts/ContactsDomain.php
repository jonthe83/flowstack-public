<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

require_once dirname(__DIR__) . '/crm/CrmList.php';
require_once dirname(__DIR__) . '/kontakter/senast_kontakt.php';
require_once dirname(__DIR__) . '/crm/CrmStore.php';

/**
 * Kontaktregler: kontor Huvudkontor/Filial, ägare, lagring, dedup och listan.
 * Sidor och API anropar den här modulen. SQL ligger i ContactRepository.
 */

function flow_contacts_domain_storage(): string
{
    return function_exists('flow_kontakter_storage_mode') ? flow_kontakter_storage_mode() : 'json';
}

/** @return array{all:bool,office:?string} */
function flow_contacts_domain_office(): array
{
    $all = function_exists('flow_kontakter_all_offices') && flow_kontakter_all_offices();

    return [
        'all' => $all,
        'office' => $all ? null : (function_exists('flow_selected_company') ? flow_selected_company() : null),
    ];
}

/**
 * Kontaktperson är ägare 2 bara när den är märkt contact. Annars ägare 1.
 *
 * @param array<string, mixed>|null $contact
 * @return array{owners:list<array<string, mixed>>,owner1:array<string, mixed>,owner2:array<string, mixed>,slot:string,contact:array<string, mixed>}
 */
function flow_contacts_domain_owners(?array $contact): array
{
    $owners = is_array($contact['owners'] ?? null) ? array_values($contact['owners']) : [];
    $owner1 = is_array($owners[0] ?? null) ? $owners[0] : ['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => ''];
    $owner2 = is_array($owners[1] ?? null) ? $owners[1] : ['name' => '', 'personnummer' => '', 'contact' => false, 'email' => '', 'phone' => ''];
    $slot = !empty($owner2['contact']) ? '2' : '1';

    return [
        'owners' => $owners,
        'owner1' => $owner1,
        'owner2' => $owner2,
        'slot' => $slot,
        'contact' => $slot === '2' ? $owner2 : $owner1,
    ];
}

/**
 * @param array<string, array<string, mixed>> $contacts
 * @return array<string, mixed>
 */
function flow_contacts_domain_dedupe(array $contacts, ?FlowStore $store = null): array
{
    if (!function_exists('flow_kontakt_dedupe_plan')) {
        return [];
    }

    return flow_kontakt_dedupe_plan($contacts, $store);
}

/**
 * Den öppna kontakten: reveal-raden i view['pinned'] om den finns, annars en läsning från registret.
 * Tom $cid ger null.
 *
 * @param array<string, mixed> $view
 * @return array<string, mixed>|null
 */
function flow_contacts_open_row(array $view, string $cid): ?array
{
    if ($cid === '') {
        return null;
    }

    return isset($view['pinned'][$cid]) && is_array($view['pinned'][$cid])
        ? $view['pinned'][$cid]
        : flow_kontakt_get($cid);
}

/**
 * Förslag till växelriktare och laddbox: distinkta värden på andra kontakter i samma kund.
 *
 * @return array{vaxelriktare:list<string>,laddbox:list<string>}
 */
function flow_contacts_brand_suggestions(string $exceptId): array
{
    $empty = ['vaxelriktare' => [], 'laddbox' => []];
    if (!function_exists('flow_kontakter_use_sql') || !flow_kontakter_use_sql()) {
        return $empty;
    }
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        return $empty;
    }
    return flow_contacts_repo($pdo)->brandSuggestions($exceptId);
}

/** @return array<string, array{label:string,num:bool}> */
function flow_contacts_filter_fields(): array
{
    return [
        'street' => ['label' => 'Gata och nummer', 'num' => false],
        'postal_code' => ['label' => 'Postnummer', 'num' => false],
        'city' => ['label' => 'Ort', 'num' => false],
        'fastighetsbeteckning' => ['label' => 'Fastighetsbeteckning', 'num' => false],
        'omsattning' => ['label' => 'Omsättning', 'num' => true],
        'owner1' => ['label' => 'Ägare 1', 'num' => false],
        'pnr1' => ['label' => 'Personnummer 1', 'num' => false],
        'owner2' => ['label' => 'Ägare 2', 'num' => false],
        'pnr2' => ['label' => 'Personnummer 2', 'num' => false],
        'phone' => ['label' => 'Mobil', 'num' => false],
        'phone2' => ['label' => 'Mobil 2', 'num' => false],
        'email' => ['label' => 'E-post', 'num' => false],
        'email2' => ['label' => 'E-post 2', 'num' => false],
        'email3' => ['label' => 'E-post 3', 'num' => false],
        'vaxelriktare' => ['label' => 'Växelriktare', 'num' => false],
        'laddbox' => ['label' => 'Laddbox', 'num' => false],
        'ovrigt' => ['label' => 'Övrigt', 'num' => false],
    ];
}

/** @return array<string, string> */
function flow_contacts_filter_ops(): array
{
    return [
        'har' => 'innehåller',
        'borjar' => 'börjar med',
        'inte' => 'innehåller inte',
        'gt' => 'större än',
        'lt' => 'mindre än',
    ];
}

/**
 * Råa filterrader från queryn. Ofullständiga rader rensas i SQL-lagret.
 *
 * @param array<string, mixed>|null $get
 * @return array{kf:list<string>,ko:list<string>,kv:list<string>,kj:list<string>}
 */
function flow_contacts_filter_input(?array $get = null): array
{
    $get ??= $_GET;
    $out = ['kf' => [], 'ko' => [], 'kv' => [], 'kj' => []];
    foreach (array_keys($out) as $key) {
        $raw = $get[$key] ?? [];
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        foreach (array_values($raw) as $value) {
            if (is_array($value)) {
                continue;
            }
            $out[$key][] = trim((string) $value);
        }
    }

    return $out;
}

/**
 * Sant när minst en villkorsrad faktiskt bygger ett villkor i SQL-lagret (samma kontroller som
 * filterOne). Då gäller inget sidtak utöver vaktgränsen.
 */
function flow_contacts_filter_active(array $input): bool
{
    $kf = (array) ($input['kf'] ?? []);
    $ko = (array) ($input['ko'] ?? []);
    $kv = (array) ($input['kv'] ?? []);
    foreach ($kf as $i => $f) {
        if (ContactRepository::filterRowUsable((string) $f, (string) ($ko[$i] ?? ''), (string) ($kv[$i] ?? ''))) {
            return true;
        }
    }

    return false;
}

/**
 * Listläge för kontaktsidan. Kortfragmentet hoppar över listan.
 *
 * @return array<string, mixed>
 */
function flow_contacts_page_state(FlowStore $store, bool $cardIntent): array
{
    $sok = trim((string) ($_GET['q'] ?? ''));
    $cid = trim((string) ($_GET['id'] ?? ''));
    $sqlSole = function_exists('flow_kontakter_sql_is_sole_source') && flow_kontakter_sql_is_sole_source();
    $listStore = function_exists('flow_kontakter_list_ready_store') ? flow_kontakter_list_ready_store() : null;
    if (!$sqlSole && $cid !== '' && function_exists('flow_kontakt_get') && flow_kontakt_get($cid) === null && function_exists('flow_kontakt_migrate_already') && function_exists('flow_kontakter_load')) {
        $found = $listStore instanceof FlowPdoContactStore
            ? $listStore->migratedId($cid)
            : flow_kontakt_migrate_already(flow_kontakter_load(), $cid);
        if ($found !== null && $found !== '') {
            $cid = $found;
        }
    }
    // Som flow: ny=1 öppnar dialogen Skapa kontakt, inte ett tomt kort.
    $openCreate = !empty($_GET['ny']);
    $isNew = false;
    $filter = (string) ($_GET['f'] ?? 'alla');
    if (!in_array($filter, ['alla', 'adress', 'saknas'], true)) {
        $filter = 'alla';
    }
    $officeChoice = flow_contacts_domain_office();
    $officeAll = $officeChoice['all'];
    $office = $officeChoice['office'];
    // Aktivt filter räknas en gång här och skickas i state till sidan («Visa fler»-steget).
    // Snabbval (?sv=tyst30|affar): okänt eller otillgängligt värde ignoreras. Räknas som aktivt filter för «Visa fler».
    $sv = flow_kontakter_snabbval_norm((string) ($_GET['sv'] ?? ''));
    $filterActive = flow_contacts_filter_active(flow_contacts_filter_input()) || $sv !== '';
    $limit = FLOW_KONTAKT_PAGE;
    $asked = (int) ($_GET['n'] ?? 0);
    if ($asked > $limit) {
        $limit = min($asked, FLOW_KONTAKT_PAGE * 5);
        if ($filterActive) {
            // Vaktgräns 99999 är medvetet vald, aldrig PHP_INT_MAX: en oavgränsad n skulle
            // kunna begära hela kontaktlistan i ett enda svep. Utan aktivt filter gäller 250.
            $limit = max($limit, min($asked, 99999));
        }
    }
    $tenant = flow_tenant_param();
    $rel = crm_list_relation_param($_GET, $tenant);
    $sort = crm_list_sort_param($_GET, $tenant);
    // Tabellen kan saknas före migreringen: då ignoreras rel/sort i stället för att sidan faller.
    if ($tenant !== 1 && ($rel !== '' || $sort === 'relation') && $store instanceof FlowPdoStore) {
        try {
            crm_relation_counts($store->pdo(), $tenant);
        } catch (Throwable) {
            $rel = '';
            $sort = 'adress';
        }
    }
    $fragment = $cardIntent && $cid !== '' && !$isNew;
    if ($fragment) {
        $view = [
            'rows' => [],
            'total' => 0,
            'next' => null,
            'counts' => ['alla' => 0, 'adress' => 0, 'saknas' => 0],
            'catalog' => [],
            'paged' => true,
        ];
    } else {
        $view = flow_kontakter_view($store, $sok, $filter, $office, $limit, $isNew ? '' : $cid, $rel, $sort, flow_contacts_filter_input() + ['sv' => $sv]);
    }
    // Relationer för listan (kund ≠ 1). Tabellen kan saknas före migreringen: sidan ritas ändå.
    $relCounts = [];
    $relMap = [];
    if ($tenant !== 1 && !$fragment && $store instanceof FlowPdoStore) {
        try {
            $relCounts = crm_relation_counts($store->pdo(), $tenant);
            $relMap = crm_relation_map($store->pdo(), $tenant, array_map('strval', array_keys($view['rows'])));
        } catch (Throwable) {
            $relCounts = [];
            $relMap = [];
        }
    }
    // Reveal har redan hämtat den öppna raden. Den återanvänds så att den inte läses två gånger.
    $cur = $isNew ? null : flow_contacts_open_row($view, $cid);
    if ($cur !== null) {
        $cid = (string) ($cur['id'] ?? $cid);
    }
    // «Senast i kontakt» för raderna som ritas: en fråga per källa för hela sidan (aldrig per rad). Fel ger tom karta.
    // Med ett öppet kort (cur) hoppas den över: kortet har sin egen frågebudget (tests/kontakter_lista_perf_test.php), så listan hämtar
    // värdena efteråt via ?intent=senast (flow_kontakt_senast_request) och state['lastDeferred'] är sant.
    $last = [];
    if (!$fragment && $cur === null && $store instanceof FlowPdoStore && $view['rows'] !== []) {
        try {
            $last = flow_kontakt_senast_map($store->pdo(), array_map('strval', array_keys($view['rows'])));
        } catch (Throwable) {
            $last = [];
        }
    }
    $owners = flow_contacts_domain_owners(is_array($cur) ? $cur : null);
    $secondary = function_exists('flow_kontakt_secondary_pair') && is_array($cur) ? flow_kontakt_secondary_pair($cur) : ['', ''];
    $phone2 = '';
    if (is_array($cur)) {
        $phone2 = trim((string) ($cur['phone2'] ?? ''));
        if ($phone2 === '' && is_array($owners['contact'])) {
            $phone2 = trim((string) ($owners['contact']['phone2'] ?? ''));
        }
    }
    $company = function_exists('flow_normalize_company')
        ? flow_normalize_company(is_array($cur) ? ($cur['company'] ?? null) : null)
        : null;

    $brandSuggestions = ['vaxelriktare' => [], 'laddbox' => []];
    if (is_array($cur)) {
        try {
            $brandSuggestions = flow_contacts_brand_suggestions((string) ($cur['id'] ?? ''));
        } catch (Throwable $e) {
            error_log('kontakter brand: ' . get_class($e));
            $brandSuggestions = ['vaxelriktare' => [], 'laddbox' => []];
        }
    }

    return [
        'sok' => $sok,
        'cid' => $cid,
        'isNew' => $isNew,
        'openCreate' => $openCreate,
        'filter' => $filter,
        'rel' => $rel,
        'sort' => $sort,
        'relCounts' => $relCounts,
        'relMap' => $relMap,
        'sv' => $sv,
        'svFailed' => !empty($view['sv_failed']),
        'last' => $last,
        'lastDeferred' => $cur !== null && $view['rows'] !== [],
        'officeAll' => $officeAll,
        'office' => $office,
        'limit' => $limit,
        'filterActive' => $filterActive,
        'fragment' => $fragment,
        'view' => $view,
        'rows' => $view['rows'],
        'counts' => $view['counts'],
        'total' => (int) $view['total'],
        'cur' => $cur,
        'show' => $cur !== null || $isNew,
        'owners' => $owners['owners'],
        'owner1' => $owners['owner1'],
        'owner2' => $owners['owner2'],
        'contactSlot' => $owners['slot'],
        'contactOwner' => $owners['contact'],
        'email' => trim((string) ($owners['contact']['email'] ?? '')),
        'email2' => $secondary[0],
        'email3' => $secondary[1],
        'phone' => trim((string) ($owners['contact']['phone'] ?? '')),
        'phone2' => $phone2,
        'ovrigt' => $cur && function_exists('flow_kontakt_ovrigt') ? flow_kontakt_ovrigt($cur) : '',
        'vaxelriktare' => trim((string) (is_array($cur) ? ($cur['vaxelriktare'] ?? '') : '')),
        'laddbox' => trim((string) (is_array($cur) ? ($cur['laddbox'] ?? '') : '')),
        'brandSuggestions' => $brandSuggestions,
        'contactCompany' => $company ?? $office,
        'storage' => flow_contacts_domain_storage(),
    ];
}
