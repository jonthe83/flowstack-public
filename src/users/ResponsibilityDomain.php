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

require_once __DIR__ . '/UserRepository.php';
// flow_customer_catalog(): kundens startmatris, regioner och reservperson.
require_once __DIR__ . '/../people.php';

/**
 * Användare: ansvarsområde per person. EN SQL-tabell (user_responsibility), ingen JSON-fil.
 *
 * Rad per person: fritext (note) och strukturerade regler (rules, JSON-text i kolumnen):
 *   [{"product":"sol|batteri|laddbox","region":"stockholm|skane","roles":["owner","quote","sender","install"]}]
 *
 * Roller:
 *   owner   påminnelse-/leadägare (flow_lead_owner, flow_no_email_owner, flow_webshop_assignee, support-tilldelning)
 *   quote   namn på offertägaren i inkorgen (flow_lead_quote_owner_name)
 *   sender  offert-avsändare: brevlåda och visat namn (flow_quote_sender_for i graph_person.php).
 *   install installationskalender/arbetslag (flow_branch_job_crew)
 *
 * Tom tabell seedas med dagens hårdkodade värden, så beteendet är oförändrat tills någon redigerar.
 * Utan SQL (json-drivern eller tester med FLOW_DISABLE_SQLITE) gäller seeden.
 */

const FLOW_RESP_PRODUCTS = ['sol' => 'Solceller', 'batteri' => 'Batteri', 'laddbox' => 'Elbilsladdare'];
const FLOW_RESP_ROLES = ['owner' => 'Påminnelseägare', 'quote' => 'Offertägare', 'sender' => 'Offert-avsändare', 'install' => 'Installation'];

/**
 * Kundens startmatris (katalogen `responsibility_seed`: person-id => [note, rules]). Kund utan katalog: tom, aldrig en annan kunds personer.
 *
 * @return array<string, array{note:string, rules:list<array{product:string,region:string,roles:list<string>}>}>
 */
function flow_user_responsibility_seed(): array
{
    $rows = function_exists('flow_customer_catalog') ? flow_customer_catalog('responsibility_seed') : null;

    return is_array($rows) ? $rows : [];
}

/**
 * Regionerna i matrisen (nyckel => etikett). Nycklarna är lagrade data. Etiketterna kan kunden byta (katalogen `responsibility_regions`).
 *
 * @return array<string, string>
 */
function flow_resp_regions(): array
{
    $rows = function_exists('flow_customer_catalog') ? flow_customer_catalog('responsibility_regions') : null;

    return is_array($rows) && $rows !== [] ? $rows : ['stockholm' => 'Stockholm', 'skane' => 'Skåne'];
}

/**
 * Reservperson för ett kontor utan matrisrad (katalogen `responsibility_fallback`: region, id, products, company). Tom id: ingen reserv.
 *
 * @return array{region:string,id:string,products:list<string>,company:string}
 */
function flow_resp_fallback(): array
{
    $row = function_exists('flow_customer_catalog') ? flow_customer_catalog('responsibility_fallback') : null;
    $row = is_array($row) ? $row : [];

    return [
        'region' => (string) ($row['region'] ?? ''),
        'id' => (string) ($row['id'] ?? ''),
        'products' => array_values(array_map('strval', (array) ($row['products'] ?? []))),
        'company' => (string) ($row['company'] ?? ''),
    ];
}

function flow_resp_region(string $raw): string
{
    $k = mb_strtolower(trim($raw), 'UTF-8');
    // Kundens bolagsnamn som regionalias (katalogen `responsibility_region_aliases`: alias => regionnyckel).
    $aliases = function_exists('flow_customer_catalog') ? flow_customer_catalog('responsibility_region_aliases') : null;
    if (is_array($aliases) && is_string($aliases[$k] ?? null)) {
        return $aliases[$k];
    }
    return match ($k) {
        'stockholm', 'sthlm' => 'stockholm',
        'skane', 'skåne' => 'skane',
        default => '',
    };
}

function flow_resp_product(string $raw): string
{
    $k = mb_strtolower(trim($raw), 'UTF-8');
    if (in_array($k, ['sol+batteri', 'solpaneler', 'solceller', 'solcell'], true)) {
        return 'sol';
    }
    if (in_array($k, ['elbilsladdare', 'laddare', 'laddbox'], true)) {
        return 'laddbox';
    }
    if (isset(FLOW_RESP_PRODUCTS[$k])) {
        return $k;
    }
    if (function_exists('flow_auto_offer_canonical') && flow_auto_offer_canonical($k) === 'sol+batteri') {
        return 'sol';
    }
    return '';
}

/** @return list<array{product:string,region:string,roles:list<string>}> */
function flow_resp_normalize_rules(mixed $raw): array
{
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    $out = [];
    $seen = [];
    foreach (is_array($raw) ? $raw : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $p = flow_resp_product((string) ($row['product'] ?? ''));
        $reg = flow_resp_region((string) ($row['region'] ?? ''));
        if ($p === '' || $reg === '') {
            continue;
        }
        $roles = [];
        foreach ((array) ($row['roles'] ?? []) as $role) {
            $role = (string) $role;
            if (isset(FLOW_RESP_ROLES[$role]) && !in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }
        if ($roles === [] || isset($seen[$p . '|' . $reg])) {
            continue;
        }
        $seen[$p . '|' . $reg] = true;
        $out[] = ['product' => $p, 'region' => $reg, 'roles' => $roles];
    }
    return $out;
}

function flow_resp_ensure(PDO $pdo, string $driver): void
{
    $done = flow_pdo_cache('resp_ensure');
    if (isset($done[$pdo])) {
        return;
    }
    $repo = UserRepository::on($pdo);
    $repo->ensureSchema($driver);
    // Fas 4: tabellen kan skapas efter migreringen, så tenant-indexet läggs här också.
    flow_ensure_tenant_indexes($pdo, $driver, ['user_responsibility']);
    // Seeden är flows personer (tenant 1). En annan kund börjar tom.
    if (flow_tenant_param() === 1 && $repo->countRows() === 0) {
        $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        foreach (flow_user_responsibility_seed() as $pid => $row) {
            $repo->insert((string) $pid, $row['note'], json_encode($row['rules'], JSON_UNESCAPED_UNICODE), $at, 'seed');
        }
    }
    $done[$pdo] = true;
}

/**
 * Läsning öppnar ingen egen databasanslutning: bara en som redan är öppen (aktiv store eller poolen).
 * Utan öppen anslutning gäller seeden (= dagens regler). Sidan Användare och sparande ansluter ($connect).
 */
function flow_resp_pdo(bool $connect = false): ?PDO
{
    if (($GLOBALS['_FLOW_RESP_PDO'] ?? null) instanceof PDO) {
        $pdo = $GLOBALS['_FLOW_RESP_PDO'];
        flow_resp_ensure($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
        return $pdo;
    }
    try {
        $driver = function_exists('flow_driver') ? flow_driver() : 'json';
        if (!$connect) {
            $store = $GLOBALS['_FLOW_ACTIVE_STORE'] ?? null;
            $open = class_exists('FlowPdoStore', false) && $store instanceof FlowPdoStore && $store->hasPdo();
            if (!$open && empty($GLOBALS['_FLOW_PDO_POOL'])) {
                return null;
            }
        }
        if ($driver === 'mysql' && function_exists('flow_pdo_connect_mysql')) {
            $pdo = flow_pdo_connect_mysql();
        } elseif ($driver === 'sqlite' && function_exists('flow_pdo_connect_sqlite') && getenv('FLOW_DISABLE_SQLITE') !== '1') {
            $pdo = flow_pdo_connect_sqlite();
        } else {
            return null;
        }
        flow_resp_ensure($pdo, $driver);
        return $pdo;
    } catch (Throwable $e) {
        error_log('user_responsibility: ' . $e::class);
        return null;
    }
}

function flow_user_responsibility_reset_cache(): void
{
    unset($GLOBALS['_FLOW_RESP_CACHE']);
}

/** @return array<string, array{note:string, rules:list<array{product:string,region:string,roles:list<string>}>, updated_at?:string, updated_by?:string}> */
function flow_user_responsibility_all(bool $connect = false): array
{
    if (isset($GLOBALS['_FLOW_RESP_CACHE']) && is_array($GLOBALS['_FLOW_RESP_CACHE'])) {
        return $GLOBALS['_FLOW_RESP_CACHE'];
    }
    $pdo = flow_resp_pdo($connect);
    if (!$pdo instanceof PDO) {
        // Seed cachas inte, så en senare öppnad anslutning läses.
        return flow_user_responsibility_seed();
    } else {
        $all = [];
        try {
            foreach (UserRepository::on($pdo)->all() as $row) {
                $all[(string) $row['person_id']] = [
                    'note' => (string) $row['note'],
                    'rules' => flow_resp_normalize_rules((string) $row['rules']),
                    'updated_at' => (string) $row['updated_at'],
                    'updated_by' => (string) $row['updated_by'],
                ];
            }
        } catch (Throwable $e) {
            error_log('user_responsibility read: ' . $e::class);
            $all = flow_user_responsibility_seed();
        }
    }
    $GLOBALS['_FLOW_RESP_CACHE'] = $all;
    return $all;
}

/** @return array{note:string, rules:list<array{product:string,region:string,roles:list<string>}>} */
function flow_user_responsibility_get(string $personId): array
{
    $all = flow_user_responsibility_all();
    return $all[$personId] ?? ['note' => '', 'rules' => []];
}

/** Sparar fritext + regler för en person. Kräver SQL. */
function flow_user_responsibility_save(string $personId, string $note, mixed $rules, string $by = ''): bool
{
    $personId = trim($personId);
    if ($personId === '' || strlen($personId) > 64) {
        return false;
    }
    $pdo = flow_resp_pdo(true);
    if (!$pdo instanceof PDO) {
        return false;
    }
    $note = mb_substr(trim($note), 0, 2000, 'UTF-8');
    $json = json_encode(flow_resp_normalize_rules($rules), JSON_UNESCAPED_UNICODE);
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    UserRepository::on($pdo)->replace($personId, $note, $json, $at, mb_substr($by, 0, 64, 'UTF-8'));
    flow_user_responsibility_reset_cache();
    return true;
}

/**
 * Sätter vilka personer som har en roll för produkt+region.
 * Övriga roller på samma personer lämnas orörda. Tom lista tömmer cellen.
 *
 * @param list<string> $personIds
 */
function flow_user_responsibility_set_cell(string $product, string $region, string $role, array $personIds, string $by = ''): bool
{
    $p = flow_resp_product($product);
    $reg = flow_resp_region($region);
    if ($p === '' || $reg === '' || !isset(FLOW_RESP_ROLES[$role])) {
        return false;
    }
    $known = [];
    foreach (function_exists('flow_people') ? flow_people() : [] as $person) {
        if (is_array($person) && (string) ($person['id'] ?? '') !== '') {
            $known[(string) $person['id']] = true;
        }
    }
    $want = [];
    foreach ($personIds as $id) {
        $id = trim((string) $id);
        if ($id === '') {
            continue;
        }
        if (!isset($known[$id])) {
            return false;
        }
        $want[$id] = true;
    }
    $all = flow_user_responsibility_all(true);
    $ids = array_values(array_unique(array_merge(array_keys($all), array_keys($want))));
    $roleOrder = array_keys(FLOW_RESP_ROLES);
    foreach ($ids as $pid) {
        $cur = $all[$pid] ?? ['note' => '', 'rules' => []];
        $next = [];
        $has = false;
        $changed = false;
        foreach ($cur['rules'] as $rule) {
            if (($rule['product'] ?? '') !== $p || ($rule['region'] ?? '') !== $reg) {
                $next[] = $rule;
                continue;
            }
            $roles = [];
            foreach ((array) ($rule['roles'] ?? []) as $one) {
                if ((string) $one !== $role && isset(FLOW_RESP_ROLES[(string) $one]) && !in_array((string) $one, $roles, true)) {
                    $roles[] = (string) $one;
                }
            }
            if (isset($want[$pid])) {
                $roles[] = $role;
                $has = true;
            }
            $ordered = [];
            foreach ($roleOrder as $one) {
                if (in_array($one, $roles, true)) {
                    $ordered[] = $one;
                }
            }
            if ($ordered !== array_values((array) ($rule['roles'] ?? []))) {
                $changed = true;
            }
            if ($ordered !== []) {
                $next[] = ['product' => $p, 'region' => $reg, 'roles' => $ordered];
            }
        }
        if (isset($want[$pid]) && !$has) {
            $next[] = ['product' => $p, 'region' => $reg, 'roles' => [$role]];
            $changed = true;
        }
        if (!$changed) {
            continue;
        }
        if (!flow_user_responsibility_save($pid, (string) ($cur['note'] ?? ''), $next, $by)) {
            return false;
        }
    }
    flow_user_responsibility_reset_cache();
    return true;
}

/** En rad per reserv, så en tick inte fyller loggen. */
function flow_resp_log_fallback(string $product, string $region, string $role, string $where, string $fallback): void
{
    static $seen = [];
    $key = $product . '|' . $region . '|' . $role . '|' . $where . '|' . $fallback;
    if (isset($seen[$key])) {
        return;
    }
    $seen[$key] = true;
    error_log('user_responsibility: ingen ' . $role . ' för ' . $product . '/' . $region . ' (' . $where . '), reserv ' . $fallback);
}

/**
 * Person-id från matrisen. Produkter och region som kundens reserv gäller (katalogen `responsibility_fallback`) utan rad blir
 * reservpersonen, och det loggas. Utan reserv i katalogen: tomt.
 */
function flow_resp_id_or_kim(string $product, string $region, string $role, string $where): string
{
    $p = flow_resp_product($product);
    $reg = flow_resp_region($region);
    if ($p === '' || $reg === '' || !isset(FLOW_RESP_ROLES[$role])) {
        return '';
    }
    $pid = flow_user_responsibility_for($p, $reg, $role);
    if ($pid !== '') {
        return $pid;
    }
    $fb = flow_resp_fallback();
    if ($fb['id'] !== '' && $reg === $fb['region'] && in_array($p, $fb['products'], true)) {
        flow_resp_log_fallback($p, $reg, $role, $where, $fb['id']);
        return $fb['id'];
    }

    return '';
}

/**
 * Avsändare för ett svar från reservkontoret. Matrisens sender, annars reservpersonen (katalogen `responsibility_fallback`).
 *
 * @return array{email:string,from_name:string}
 */
function flow_resp_branch_from(string $offer, string $where): array
{
    $fb = flow_resp_fallback();
    $kim = $fb['id'];
    $product = flow_resp_product($offer);
    if (in_array($product, $fb['products'], true)) {
        $pid = flow_resp_id_or_kim($product, $fb['region'], 'sender', $where);
    } else {
        $battery = flow_user_responsibility_for('batteri', $fb['region'], 'sender');
        $charger = flow_user_responsibility_for('laddbox', $fb['region'], 'sender');
        if ($battery !== '' && $battery === $charger) {
            $pid = $battery;
        } else {
            flow_resp_log_fallback('batteri', $fb['region'], 'sender', $where, $kim);
            $pid = $kim;
        }
    }
    $name = flow_user_responsibility_name($pid);
    if ($name === '') {
        $name = $pid !== '' ? $pid : $kim;
    }
    $email = flow_resp_person_email($pid, $fb['company']);
    if ($kim !== '' && $email === '' && $pid !== $kim) {
        flow_resp_log_fallback($offer !== '' ? $offer : 'okänd', $fb['region'], 'sender', $where, $kim);
        $pid = $kim;
        $name = $kim;
        $email = flow_resp_person_email($kim, $fb['company']);
    }
    return ['email' => $email, 'from_name' => $name . ', ' . flow_company_name($fb['company'] !== '' ? $fb['company'] : null)];
}

function flow_resp_person_email(string $personId, string $company): string
{
    $name = flow_user_responsibility_name($personId);
    if ($name !== '' && function_exists('flow_gp_person_email')) {
        $email = flow_gp_person_email($name, $company !== '' ? $company : null);
        if ($email !== '') {
            return $email;
        }
    }
    if (!function_exists('flow_people')) {
        return '';
    }
    foreach (flow_people() as $p) {
        if (!is_array($p) || strcasecmp((string) ($p['id'] ?? ''), $personId) !== 0) {
            continue;
        }
        $raw = (string) ($p['email'] ?? '');
        if (function_exists('flow_normalize_person_email')) {
            return (string) (flow_normalize_person_email($raw) ?? '');
        }
        return $raw;
    }
    return '';
}

/** Produkt från ett ärende: etiketter, sedan taggar. Tomt när inget säkert finns. */
function flow_resp_offer_of(array $thread): string
{
    $labels = is_array($thread['labels'] ?? null) ? $thread['labels'] : [];
    foreach (array_reverse((array) ($thread['messages'] ?? [])) as $m) {
        if (is_array($m) && is_array($m['labels'] ?? null) && $m['labels'] !== []) {
            $labels = $m['labels'];
            break;
        }
    }
    $tags = array_map('strval', (array) ($thread['tags'] ?? []));
    if (function_exists('flow_lead_offer')) {
        $offer = flow_lead_offer($labels, $tags);
        if ($offer === 'sol+batteri') {
            $offer = 'sol';
        }
        $p = flow_resp_product($offer);
        if ($p !== '') {
            return $p;
        }
    }
    $bits = [(string) ($labels['offer'] ?? ''), (string) ($labels['product'] ?? ''), (string) ($thread['offer'] ?? '')];
    foreach (array_merge($bits, $tags) as $bit) {
        $p = flow_resp_product($bit);
        if (in_array($p, ['batteri', 'laddbox', 'sol'], true)) {
            return $p;
        }
    }
    return '';
}

/**
 * Alla person-id med rollen för produkt+region, i tabellordning (seedordning först).
 *
 * @return list<string>
 */
function flow_user_responsibility_people_for(string $product, string $region, string $role = 'owner'): array
{
    $p = flow_resp_product($product);
    $reg = flow_resp_region($region);
    if ($p === '' || $reg === '' || !isset(FLOW_RESP_ROLES[$role])) {
        return [];
    }
    $all = flow_user_responsibility_all();
    $order = array_keys(flow_user_responsibility_seed());
    $ids = array_keys($all);
    usort($ids, static function (string $a, string $b) use ($order): int {
        $ia = array_search($a, $order, true);
        $ib = array_search($b, $order, true);
        return ($ia === false ? 999 : $ia) <=> ($ib === false ? 999 : $ib) ?: strcmp($a, $b);
    });
    $out = [];
    foreach ($ids as $pid) {
        foreach ($all[$pid]['rules'] as $rule) {
            if ($rule['product'] === $p && $rule['region'] === $reg && in_array($role, $rule['roles'], true)) {
                $out[] = $pid;
                break;
            }
        }
    }
    return $out;
}

/** Första person-id för produkt+region+roll, '' när ingen regel finns (t.ex. sol i Skåne, owner). */
function flow_user_responsibility_for(string $product, string $region, string $role = 'owner'): string
{
    return flow_user_responsibility_people_for($product, $region, $role)[0] ?? '';
}

/**
 * Installation-namnen för produkt och bolag ur matrisen, i matrisordning. Bolagets region, okänt bolag: Stockholm.
 * Tom lista när produkten är okänd eller cellen är tom.
 *
 * @return list<string>
 */
function flow_user_responsibility_install_names(string $product, ?string $company): array
{
    $region = flow_resp_region((string) $company);
    if ($region === '') {
        $region = 'stockholm';
    }
    return array_map('flow_user_responsibility_name', flow_user_responsibility_people_for($product, $region, 'install'));
}

/** Visningsnamn för ett person-id (Jonathan L för JonathanL). */
function flow_user_responsibility_name(string $personId): string
{
    if ($personId === '') {
        return '';
    }
    if (function_exists('flow_people')) {
        foreach (flow_people() as $p) {
            if (is_array($p) && strcasecmp((string) ($p['id'] ?? ''), $personId) === 0) {
                return (string) ($p['name'] ?? $personId);
            }
        }
    }
    return $personId;
}

/** Regler från formuläret: resp[product|region] = list<role>. */
function flow_user_responsibility_rules_from_post(array $grid): array
{
    $rules = [];
    foreach (FLOW_RESP_PRODUCTS as $p => $_) {
        foreach (flow_resp_regions() as $reg => $_r) {
            $roles = (array) ($grid[$p . '|' . $reg] ?? []);
            if ($roles !== []) {
                $rules[] = ['product' => $p, 'region' => $reg, 'roles' => array_values(array_map('strval', $roles))];
            }
        }
    }
    return flow_resp_normalize_rules($rules);
}
