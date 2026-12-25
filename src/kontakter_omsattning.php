<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/fortnox_tokens.php';
require_once __DIR__ . '/flow_ext.php';
require_once __DIR__ . '/people.php';

/**
 * Omsättning (exkl. moms) per kontakt, från Fortnox.
 * Huvudbolaget och Filialbolaget är två bolag (token Hq respektive Branch).
 * Beloppet är exklusive moms. Kreditfakturor dras av. Makulerade fakturor räknas inte.
 * Bara GET mot Fortnox. Ingen kundmejl och inget SMS.
 *
 * Matchning, i ordning: kundens adress + ort mot kontakten (kontakt = adress,
 * «38 A» = «38A», två eller fler bokstäver efter husnumret är ort när ort saknas),
 * sedan kundnummer, sedan personnummer. Flera träffar på kundnummer eller
 * personnummer gissas inte. Omatchade fakturor räknas och rapporteras.
 *
 * Hook: kontakter.omsattning_sync. company=hq|branch|all, dry=1 är standard.
 * En sida per anrop. Cursor i svaret bär väntande fakturanummer och senast listade sida,
 * så att samma svar kan skickas tillbaka utan att sidan börjar om.
 */

const FLOW_OMSATTNING_LABEL = 'Omsättning (exkl. moms)';
// Kärnans standardtext. Kundens egen tooltip och bolagsetiketter kommer från krok catalog (omsattning_title, omsattning_labels).
const FLOW_OMSATTNING_TITLE_DEFAULT = 'Omsättning (exkl. moms) sedan start. Kreditfakturor är avdragna. Makulerade fakturor räknas inte.';
const FLOW_OMSATTNING_LIST_REPEAT_MAX = 3;

function flow_omsattning_company_id(mixed $company): string
{
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) $company), 'UTF-8')
        : strtolower(trim((string) $company));
    $raw = strtr($raw, ['ä' => 'a', 'ö' => 'o', 'å' => 'a', 'é' => 'e']);
    if ($raw === 'branch' || $raw === 'branch') {
        return 'branch';
    }
    if ($raw === 'hq' || $raw === 'flow') {
        return 'hq';
    }
    if ($raw === 'all') {
        return 'all';
    }

    return '';
}

function flow_omsattning_account(string $company): string
{
    return $company === 'branch' ? 'Branch' : 'Hq';
}

function flow_omsattning_pdo(): ?PDO
{
    $injected = $GLOBALS['_FLOW_OMSATTNING_PDO'] ?? null;
    if ($injected instanceof PDO) {
        return $injected;
    }
    if (function_exists('flow_contact_store_pdo')) {
        $pdo = flow_contact_store_pdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }
    if (function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }

    return null;
}

function flow_omsattning_driver(PDO $pdo): string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
}

function flow_omsattning_repo(PDO $pdo): ContactRepository
{
    if (!class_exists(ContactRepository::class, false)) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }

    return ContactRepository::on($pdo);
}

function flow_omsattning_table_ready(PDO $pdo): bool
{
    $ready = flow_pdo_cache('omsattning_ready');
    if (isset($ready[$pdo])) {
        return (bool) $ready[$pdo];
    }
    $ok = flow_omsattning_repo($pdo)->omsattningInvoiceProbe();
    $ready[$pdo] = $ok;

    return $ok;
}

/** Skapar tabellerna om de saknas. Kolumner fylls via flow_ensure_table_columns. */
function flow_omsattning_ensure(PDO $pdo): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_omsattning_repo($pdo)->ensureOmsattning(flow_omsattning_driver($pdo));
    flow_pdo_cache('omsattning_ready')[$pdo] = true;
}

function flow_omsattning_now(): string
{
    return function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
}

function flow_omsattning_flag(mixed $value): bool
{
    return $value === true || $value === 1 || $value === '1' || (is_string($value) && strcasecmp($value, 'true') === 0);
}

function flow_omsattning_is_cancelled(array $invoice): bool
{
    return flow_omsattning_flag($invoice['Cancelled'] ?? false);
}

function flow_omsattning_is_credit(array $invoice): bool
{
    if (flow_omsattning_flag($invoice['Credit'] ?? false)) {
        return true;
    }

    return strtoupper(trim((string) ($invoice['InvoiceType'] ?? ''))) === 'CREDITINVOICE';
}

/**
 * Exkl. moms i öre. Negativt när fakturan är en kredit.
 * null när underlaget saknar Net eller moms, så beloppet inte gissas.
 */
function flow_omsattning_amount_ore(array $invoice): ?int
{
    $net = null;
    if (array_key_exists('Net', $invoice) && is_numeric($invoice['Net'])) {
        $net = (float) $invoice['Net'];
    } elseif (array_key_exists('TotalVAT', $invoice) && array_key_exists('Total', $invoice) && is_numeric($invoice['Total']) && is_numeric($invoice['TotalVAT'])) {
        $net = (float) $invoice['Total'] - (float) $invoice['TotalVAT'];
    } elseif (array_key_exists('VAT', $invoice) && array_key_exists('Total', $invoice) && is_numeric($invoice['Total']) && is_numeric($invoice['VAT'])) {
        $net = (float) $invoice['Total'] - (float) $invoice['VAT'];
    }
    if ($net === null || !is_finite($net)) {
        return null;
    }
    $currency = strtoupper(trim((string) ($invoice['Currency'] ?? 'SEK')));
    if ($currency !== '' && $currency !== 'SEK') {
        $rate = (float) ($invoice['CurrencyRate'] ?? 0);
        if ($rate > 0) {
            $net *= $rate;
        }
    }
    if (flow_omsattning_is_credit($invoice)) {
        $net = -abs($net);
    }

    return (int) round($net * 100, 0, PHP_ROUND_HALF_UP);
}

/**
 * Gata och ort med samma bokstavsregel som kontakten.
 * En ensam bokstav klistras («38 A» → «38A»). Saknas ort och ett ord
 * med två eller fler bokstäver står efter husnumret, är det ordet orten.
 *
 * @return array{street:string,city:string,key:string}
 */
function flow_omsattning_place(string $street, string $city, string $address2 = ''): array
{
    $street = trim(preg_replace('/\s+/u', ' ', $street) ?? $street);
    $city = trim(preg_replace('/\s+/u', ' ', $city) ?? $city);
    $address2 = trim(preg_replace('/\s+/u', ' ', $address2) ?? $address2);
    if ($street !== '' && preg_match('/\d/u', $street) !== 1 && preg_match('/\d/u', $address2) === 1) {
        $street = $address2;
        $address2 = '';
    }
    if (function_exists('flow_norm_street_letter')) {
        $street = flow_norm_street_letter($street);
    }
    if ($city === '' && $address2 !== '' && preg_match('/^\p{L}{2,}$/u', $address2) === 1) {
        $city = $address2;
    }
    if ($city === '' && preg_match('/^(.*\d)\s*\p{L}?\s+(\p{L}{2,})\s*$/u', $street, $match) === 1) {
        $word = (string) $match[2];
        $fold = function_exists('mb_strtolower') ? mb_strtolower($word, 'UTF-8') : strtolower($word);
        if (!in_array($fold, ['lgh', 'lagenhet', 'trappa', 'vaning', 'van', 'nb', 'bv'], true)) {
            $street = trim((string) $match[1]);
            $city = $word;
        }
    }
    $key = function_exists('flow_contact_address_key') ? flow_contact_address_key($street, $city) : '';

    return ['street' => $street, 'city' => $city, 'key' => $key];
}

/** @return list<string> */
function flow_omsattning_pnr_keys(string $raw): array
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (strlen($digits) === 12) {
        return [$digits, substr($digits, 2)];
    }
    if (strlen($digits) === 10) {
        return [$digits];
    }

    return [];
}

function flow_omsattning_format_kr(int $ore): string
{
    $sign = $ore < 0 ? '-' : '';
    $abs = abs($ore);
    $decimals = $abs % 100 === 0 ? 0 : 2;
    $text = number_format($abs / 100, $decimals, ',', ' ');

    return $sign . $text . ' kr';
}

/**
 * @param array<string, mixed> $contacts
 * @param array<string, list<string>> $orderCustomers kundnummer => kontakt-id
 * @return array{address:array<string, array<string, true>>,customer:array<string, array<string, true>>,pnr:array<string, array<string, true>>,address_of:array<string, string>,ids:array<string, true>}
 */
function flow_omsattning_index(array $contacts, array $orderCustomers = []): array
{
    $index = ['address' => [], 'customer' => [], 'pnr' => [], 'address_of' => [], 'ids' => []];
    $add = static function (array &$map, string $key, string $id): void {
        if ($key === '' || $id === '') {
            return;
        }
        $map[$key][$id] = true;
    };
    foreach ($contacts as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '' && is_string($key)) {
            $id = trim($key);
        }
        if ($id === '') {
            continue;
        }
        $index['ids'][$id] = true;
        $place = flow_omsattning_place((string) ($row['street'] ?? $row['gata'] ?? ''), (string) ($row['city'] ?? $row['ort'] ?? ''));
        $index['address_of'][$id] = $place['key'];
        $add($index['address'], $place['key'], $id);
        foreach (['fortnox_customer', 'fortnox_customer_number', 'fortnox_kundnummer', 'CustomerNumber'] as $field) {
            $add($index['customer'], trim((string) ($row[$field] ?? '')), $id);
        }
        $people = is_array($row['owners'] ?? null) ? $row['owners'] : [];
        if (trim((string) ($row['personnummer'] ?? '')) !== '') {
            $people[] = ['personnummer' => $row['personnummer']];
        }
        foreach ($people as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            foreach (flow_omsattning_pnr_keys((string) ($owner['personnummer'] ?? '')) as $pnr) {
                $add($index['pnr'], $pnr, $id);
            }
        }
    }
    foreach ($orderCustomers as $number => $ids) {
        $number = trim((string) $number);
        foreach ((array) $ids as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $index['ids'][$id] = true;
            }
            $add($index['customer'], $number, $id);
        }
    }

    return $index;
}

/** @param array<string, true> $set */
function flow_omsattning_canonical(array $set): string
{
    $ids = array_keys($set);
    if ($ids === []) {
        return '';
    }
    sort($ids, SORT_STRING);

    return (string) $ids[0];
}

/**
 * @param array<string, mixed> $customer
 * @param array<string, mixed> $index
 * @return array{contact_id:string,address_key:string,matched_by:string}
 */
function flow_omsattning_match(array $customer, array $index): array
{
    $empty = ['contact_id' => '', 'address_key' => '', 'matched_by' => ''];
    $place = flow_omsattning_place(
        (string) ($customer['Address1'] ?? $customer['address1'] ?? ''),
        (string) ($customer['City'] ?? $customer['city'] ?? ''),
        (string) ($customer['Address2'] ?? $customer['address2'] ?? '')
    );
    $address = is_array($index['address'] ?? null) ? $index['address'] : [];
    if ($place['key'] !== '' && isset($address[$place['key']]) && is_array($address[$place['key']])) {
        $id = flow_omsattning_canonical($address[$place['key']]);
        if ($id !== '') {
            return ['contact_id' => $id, 'address_key' => $place['key'], 'matched_by' => 'address'];
        }
    }
    $number = trim((string) ($customer['CustomerNumber'] ?? $customer['customer_number'] ?? ''));
    $customers = is_array($index['customer'] ?? null) ? $index['customer'] : [];
    if ($number !== '' && isset($customers[$number]) && is_array($customers[$number]) && count($customers[$number]) === 1) {
        return ['contact_id' => (string) array_key_first($customers[$number]), 'address_key' => '', 'matched_by' => 'customer_number'];
    }
    $org = (string) ($customer['OrganisationNumber'] ?? $customer['organisation_number'] ?? $customer['org_digits'] ?? '');
    $hits = [];
    $pnrIndex = is_array($index['pnr'] ?? null) ? $index['pnr'] : [];
    foreach (flow_omsattning_pnr_keys($org) as $key) {
        foreach ((array) ($pnrIndex[$key] ?? []) as $id => $on) {
            unset($on);
            $hits[(string) $id] = true;
        }
    }
    if (count($hits) === 1) {
        return ['contact_id' => (string) array_key_first($hits), 'address_key' => '', 'matched_by' => 'pnr'];
    }

    return $empty;
}

/**
 * @param array<string, mixed> $invoice
 * @param array<string, mixed> $customer
 * @param array<string, mixed> $index
 * @return array<string, mixed>|null
 */
function flow_omsattning_decide(array $invoice, array $customer, array $index): ?array
{
    $doc = trim((string) ($invoice['DocumentNumber'] ?? $invoice['InvoiceNumber'] ?? ''));
    if ($doc === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,30}$/', $doc) !== 1) {
        return null;
    }
    $number = trim((string) ($invoice['CustomerNumber'] ?? $customer['CustomerNumber'] ?? $customer['customer_number'] ?? ''));
    if ($number !== '') {
        $customer['CustomerNumber'] = $number;
    }
    if (flow_omsattning_is_cancelled($invoice)) {
        return [
            'document_number' => $doc,
            'cancelled' => 1,
            'ex_vat_ore' => 0,
            'contact_id' => '',
            'address_key' => '',
            'matched_by' => '',
            'customer_number' => $number,
            'unknown' => 0,
        ];
    }
    $ore = flow_omsattning_amount_ore($invoice);
    if ($ore === null) {
        return [
            'document_number' => $doc,
            'cancelled' => 0,
            'ex_vat_ore' => 0,
            'contact_id' => '',
            'address_key' => '',
            'matched_by' => '',
            'customer_number' => $number,
            'unknown' => 1,
        ];
    }
    $match = flow_omsattning_match($customer, $index);

    return [
        'document_number' => $doc,
        'cancelled' => 0,
        'ex_vat_ore' => $ore,
        'contact_id' => $match['contact_id'],
        'address_key' => $match['matched_by'] === 'address' ? $match['address_key'] : '',
        'matched_by' => $match['matched_by'],
        'customer_number' => $number,
        'unknown' => 0,
    ];
}

/** @return array<string, list<string>> */
function flow_omsattning_purchase_customers(PDO $pdo): array
{
    if (!function_exists('flow_order_repository')) {
        $file = __DIR__ . '/orders/OrderRepository.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (!function_exists('flow_order_repository')) {
        return [];
    }

    return flow_order_repository()->purchaseFortnoxCustomerContacts($pdo);
}

/** @return array<string, mixed> */
function flow_omsattning_load_index(PDO $pdo): array
{
    $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    if (!is_array($contacts)) {
        $contacts = [];
    }

    return flow_omsattning_index($contacts, flow_omsattning_purchase_customers($pdo));
}

/**
 * Index för en enda faktura, utan att läsa hela kontaktregistret (docs/sql-regler.md avsnitt 4).
 * Live 23–24/11 dog fakturering på minnesgränsen i sqlAll() härifrån.
 * Samma träffordning som flow_omsattning_match över hela registret: först kontakterna på kundens adress.
 * Träffar inte adressen tas också kontakterna med kundnumret (ordrarna och kontaktraden) och personnumret.
 * Fler än 50 rader för ett kundnummer eller personnummer räknas som tvetydigt, som när fler än en kontakt har det.
 *
 * @param array<string, mixed> $customer
 * @return array<string, mixed>
 */
function flow_omsattning_index_for_customer(PDO $pdo, array $customer): array
{
    $orderCustomers = flow_omsattning_purchase_customers($pdo);
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return flow_omsattning_index([], $orderCustomers);
    }
    $contacts = [];
    $place = flow_omsattning_place(
        (string) ($customer['Address1'] ?? ''),
        (string) ($customer['City'] ?? ''),
        (string) ($customer['Address2'] ?? '')
    );
    if ($place['key'] !== '' && function_exists('flow_kontakt_street_key')) {
        $near = $sql->candidateRows('', '', flow_kontakt_street_key($place['street']), '', $place['city']);
        foreach ((array) $near as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowPlace = flow_omsattning_place((string) ($row['street'] ?? $row['gata'] ?? ''), (string) ($row['city'] ?? $row['ort'] ?? ''));
            if ($rowPlace['key'] === $place['key']) {
                $contacts[(string) $id] = $row;
            }
        }
    }
    $index = flow_omsattning_index($contacts, $orderCustomers);
    if (flow_omsattning_match($customer, $index)['matched_by'] === 'address') {
        return $index;
    }
    $esc = static fn (string $v): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);
    $repo = flow_omsattning_repo($pdo);
    $ids = [];
    $over = [];
    $number = trim((string) ($customer['CustomerNumber'] ?? ''));
    if ($number !== '') {
        foreach ((array) ($orderCustomers[$number] ?? []) as $id) {
            $ids[trim((string) $id)] = true;
        }
        $patterns = [];
        foreach (['fortnox_customer', 'fortnox_customer_number', 'fortnox_kundnummer', 'CustomerNumber'] as $field) {
            $quoted = trim((string) json_encode($number, JSON_UNESCAPED_UNICODE), '"');
            $patterns[] = '%"' . $field . '":"' . $esc($quoted) . '"%';
            if (preg_match('/^\d+$/', $number) === 1) {
                $patterns[] = '%"' . $field . '":' . $esc($number) . ',%';
                $patterns[] = '%"' . $field . '":' . $esc($number) . '}%';
            }
        }
        $found = $repo->idsByRowJsonLike($patterns);
        if (count($found) > 50) {
            $over['customer'] = $number;
        }
        foreach (array_slice($found, 0, 50) as $id) {
            $ids[$id] = true;
        }
    }
    $org = (string) ($customer['OrganisationNumber'] ?? '');
    $pnrKeys = flow_omsattning_pnr_keys($org);
    $short = $pnrKeys !== [] ? (string) end($pnrKeys) : '';
    if (strlen($short) === 10) {
        $found = $repo->idsByRowJsonLike(['%' . substr($short, 0, 6) . '%' . substr($short, 6) . '%']);
        if (count($found) > 50) {
            $over['pnr'] = $pnrKeys;
        }
        foreach (array_slice($found, 0, 50) as $id) {
            $ids[$id] = true;
        }
    }
    unset($ids['']);
    $contacts += $sql->getMany(array_keys($ids));
    ksort($contacts, SORT_STRING);
    $index = flow_omsattning_index($contacts, $orderCustomers);
    // Fler träffar än urvalet rymmer: tvetydigt, som i hela registret. Ingen gissning.
    if (isset($over['customer'])) {
        $index['customer'][$over['customer']]['~fler'] = true;
        $index['customer'][$over['customer']]['~fler2'] = true;
    }
    foreach ((array) ($over['pnr'] ?? []) as $key) {
        $index['pnr'][$key]['~fler'] = true;
        $index['pnr'][$key]['~fler2'] = true;
    }

    return $index;
}

function flow_omsattning_upsert_invoice(PDO $pdo, string $company, array $row): void
{
    flow_omsattning_repo($pdo)->omsattningUpsertInvoice(flow_omsattning_driver($pdo), $company, $row, flow_omsattning_now());
}

/**
 * @return array{hq:int,branch:int,hq_count:int,branch_count:int,total:int}
 */
function flow_omsattning_contact_sums(PDO $pdo, string $id, string $addressKey): array
{
    if ($id === '' || !flow_omsattning_table_ready($pdo)) {
        return flow_omsattning_sums_from_rows([]);
    }

    return flow_omsattning_sums_from_rows(flow_omsattning_repo($pdo)->omsattningSumRows($id, $addressKey));
}

/**
 * @param list<array<string, mixed>> $rows
 * @return array{hq:int,branch:int,hq_count:int,branch_count:int,total:int}
 */
function flow_omsattning_sums_from_rows(array $rows): array
{
    $sums = ['hq' => 0, 'branch' => 0, 'hq_count' => 0, 'branch_count' => 0, 'total' => 0];
    $seen = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $company = (string) ($row['company'] ?? '');
        $doc = (string) ($row['document_number'] ?? '');
        if (($company !== 'hq' && $company !== 'branch') || $doc === '' || isset($seen[$company . '|' . $doc])) {
            continue;
        }
        $seen[$company . '|' . $doc] = true;
        $ore = (int) ($row['ex_vat_ore'] ?? 0);
        $sums[$company] += $ore;
        if ($ore !== 0) {
            $sums[$company . '_count']++;
        }
    }
    $sums['total'] = $sums['hq'] + $sums['branch'];

    return $sums;
}

/** Inga summor alls: kontaktens rad tas bort (gamla tabellen) eller nollas (nya). */
function flow_omsattning_sums_zero(array $sums): bool
{
    $total = (int) $sums['total'];
    if ($total === 0 && (int) $sums['hq'] === 0 && (int) $sums['branch'] === 0) {
        return true;
    }

    return false;
}

function flow_omsattning_store_contact(PDO $pdo, string $id, string $addressKey, array $sums): void
{
    if ($id === '') {
        return;
    }
    if (flow_omsattning_sums_zero($sums)) {
        flow_omsattning_repo($pdo)->omsattningDeleteContact($id);

        return;
    }
    flow_omsattning_repo($pdo)->omsattningUpsertContact(flow_omsattning_driver($pdo), $id, $addressKey, $sums, flow_omsattning_now());
}

/** @param list<string> $ids @param array<string, mixed> $index */
function flow_omsattning_recompute_ids(PDO $pdo, array $ids, array $index): void
{
    $addressOf = is_array($index['address_of'] ?? null) ? $index['address_of'] : [];
    $address = is_array($index['address'] ?? null) ? $index['address'] : [];
    $want = [];
    foreach ($ids as $id) {
        $id = trim($id);
        if ($id === '') {
            continue;
        }
        $want[$id] = true;
        $key = (string) ($addressOf[$id] ?? '');
        foreach ((array) ($address[$key] ?? []) as $sibling => $on) {
            unset($on);
            $want[(string) $sibling] = true;
        }
    }
    $keys = [];
    foreach (array_keys($want) as $id) {
        $id = (string) $id;
        $key = (string) ($addressOf[$id] ?? '');
        if ($key === '' && function_exists('flow_kontakt_get')) {
            $row = flow_kontakt_get($id);
            if (is_array($row)) {
                $key = flow_omsattning_place((string) ($row['street'] ?? ''), (string) ($row['city'] ?? ''))['key'];
            }
        }
        $keys[$id] = $key;
    }
    if ($keys === []) {
        return;
    }
    // Summorna för alla kontakter i en fråga per 50 (samma villkor som contact_sums), skrivningarna i flerradssatser.
    $rows = flow_omsattning_table_ready($pdo) ? flow_omsattning_repo($pdo)->omsattningSumRowsMany($keys) : [];
    $repo = flow_omsattning_repo($pdo);
    $store = [];
    foreach ($keys as $id => $key) {
        $sums = flow_omsattning_sums_from_rows($rows[$id] ?? []);
        if (flow_omsattning_sums_zero($sums)) {
            $repo->omsattningDeleteContact((string) $id);
        } else {
            $store[(string) $id] = [$key, $sums];
        }
    }
    if ($store !== []) {
        $repo->omsattningUpsertContacts(flow_omsattning_driver($pdo), $store, flow_omsattning_now());
    }
}

/**
 * Omsättning följer mastern när två kontakter slås ihop.
 * Anropas från flow_kontakt_repoint och contacts.merge.
 */
function flow_omsattning_follow(string $from, string $to, ?PDO $pdo = null): void
{
    if ($from === '' || $to === '' || $from === $to) {
        return;
    }
    try {
        $pdo = $pdo instanceof PDO ? $pdo : flow_omsattning_pdo();
        if (!$pdo instanceof PDO || !flow_omsattning_table_ready($pdo)) {
            return;
        }
        flow_omsattning_repo($pdo)->omsattningRepointInvoices($from, $to);
        $index = flow_omsattning_load_index($pdo);
        flow_omsattning_recompute_ids($pdo, [$from, $to], $index);
    } catch (Throwable) {
    }
}

/** Tooltip på omsättningskortet. Kunden utan krok (omsattning_title) får kärnans neutrala text. */
function flow_omsattning_title(): string
{
    $title = flow_customer_catalog('omsattning_title');

    return is_string($title) && $title !== '' ? $title : FLOW_OMSATTNING_TITLE_DEFAULT;
}

/** Delningen «<bolag> X · <bolag> Y». Etiketter från krok catalog (omsattning_labels). Utan dem, eller när ett bolag är 0: tom. */
function flow_omsattning_split(int $hq, int $branch): string
{
    $labels = flow_customer_catalog('omsattning_labels');
    if (!is_array($labels) || !isset($labels['hq'], $labels['branch']) || $hq === 0 || $branch === 0) {
        return '';
    }

    return $labels['hq'] . ' ' . flow_omsattning_format_kr($hq) . ' · ' . $labels['branch'] . ' ' . flow_omsattning_format_kr($branch);
}

/** @return array<string, mixed> */
function flow_omsattning_for_contact(array $contact): array
{
    $blank = [
        'label' => FLOW_OMSATTNING_LABEL,
        'title' => flow_omsattning_title(),
        'hq_ore' => 0,
        'branch_ore' => 0,
        'total_ore' => 0,
        'text' => flow_omsattning_format_kr(0),
        'split' => '',
    ];
    try {
        $pdo = flow_omsattning_pdo();
        if (!$pdo instanceof PDO) {
            return $blank;
        }
        $id = trim((string) ($contact['id'] ?? ''));
        $key = flow_omsattning_place((string) ($contact['street'] ?? ''), (string) ($contact['city'] ?? ''))['key'];
        $sums = flow_omsattning_contact_sums($pdo, $id, $key);
    } catch (Throwable) {
        return $blank;
    }
    $blank['hq_ore'] = $sums['hq'];
    $blank['branch_ore'] = $sums['branch'];
    $blank['total_ore'] = $sums['total'];
    $blank['text'] = flow_omsattning_format_kr($sums['total']);
    $blank['split'] = flow_omsattning_split((int) $sums['hq'], (int) $sums['branch']);

    return $blank;
}

function flow_omsattning_invoice_body(array $payload): array
{
    $invoice = $payload['Invoice'] ?? null;

    return is_array($invoice) ? $invoice : $payload;
}

/** Efter att flow själv skapat en faktura. Skriver inte till Fortnox. */
function flow_omsattning_note_invoice(mixed $company, array $payload): void
{
    try {
        $companyId = flow_omsattning_company_id($company);
        if ($companyId !== 'hq' && $companyId !== 'branch') {
            return;
        }
        $pdo = flow_omsattning_pdo();
        if (!$pdo instanceof PDO) {
            return;
        }
        if (!(function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo))) {
            flow_omsattning_ensure($pdo);
        }
        if (!flow_omsattning_table_ready($pdo)) {
            return;
        }
        $invoice = flow_omsattning_invoice_body($payload);
        $number = trim((string) ($invoice['CustomerNumber'] ?? ''));
        $customer = $number !== '' ? flow_omsattning_customer_get($pdo, $companyId, $number) : [];
        $index = flow_omsattning_index_for_customer($pdo, $customer + ['CustomerNumber' => $number]);
        $decision = flow_omsattning_decide($invoice, $customer, $index);
        if ($decision === null || !empty($decision['unknown'])) {
            return;
        }
        flow_omsattning_upsert_invoice($pdo, $companyId, $decision);
        flow_omsattning_recompute_ids($pdo, [(string) $decision['contact_id']], $index);
    } catch (Throwable) {
    }
}

function flow_omsattning_note_cancelled(mixed $company, string $documentNumber): void
{
    flow_omsattning_note_invoice($company, [
        'DocumentNumber' => $documentNumber,
        'Cancelled' => true,
    ]);
}

/** @return array<string, mixed> */
function flow_omsattning_customer_hold(string $company, array $customer): void
{
    $number = trim((string) ($customer['CustomerNumber'] ?? ''));
    if ($number === '') {
        return;
    }
    $GLOBALS['_FLOW_OMSATTNING_DRY_CUSTOMERS'][$company][$number] = [
        'CustomerNumber' => $number,
        'Address1' => (string) ($customer['Address1'] ?? ''),
        'Address2' => (string) ($customer['Address2'] ?? ''),
        'City' => (string) ($customer['City'] ?? ''),
        'OrganisationNumber' => (string) ($customer['OrganisationNumber'] ?? ''),
    ];
}

function flow_omsattning_customer_get(PDO $pdo, string $company, string $number): array
{
    $held = $GLOBALS['_FLOW_OMSATTNING_DRY_CUSTOMERS'][$company][$number] ?? null;
    if (is_array($held)) {
        return $held;
    }
    if (!flow_omsattning_table_ready($pdo)) {
        return [];
    }
    try {
        $row = flow_omsattning_repo($pdo)->omsattningCustomerRow($company, $number);
    } catch (Throwable) {
        return [];
    }

    return is_array($row) ? flow_omsattning_customer_from_row($row, $number) : [];
}

/** @param array<string, mixed> $row @return array<string, string> */
function flow_omsattning_customer_from_row(array $row, string $number): array
{
    return [
        'CustomerNumber' => (string) ($row['customer_number'] ?? $number),
        'Address1' => (string) ($row['address1'] ?? ''),
        'Address2' => (string) ($row['address2'] ?? ''),
        'City' => (string) ($row['city'] ?? ''),
        'OrganisationNumber' => (string) ($row['org_digits'] ?? ''),
    ];
}

/**
 * Kunderna för flera nummer med högst två frågor per 200 (i stället för två per nummer). Som flow_omsattning_customer_get:
 * hållna kunder (torrkörning) först, saknade nummer finns inte i svaret. Fel ger tomt svar, som customer_get.
 *
 * @param list<string> $numbers
 * @return array<string, array<string, string>>
 */
function flow_omsattning_customers_get_many(PDO $pdo, string $company, array $numbers): array
{
    $out = [];
    $todo = [];
    foreach ($numbers as $number) {
        $held = $GLOBALS['_FLOW_OMSATTNING_DRY_CUSTOMERS'][$company][$number] ?? null;
        if (is_array($held)) {
            $out[$number] = $held;
        } elseif ($number !== '') {
            $todo[$number] = $number;
        }
    }
    if ($todo === [] || !flow_omsattning_table_ready($pdo)) {
        return $out;
    }
    try {
        $rows = flow_omsattning_repo($pdo)->omsattningCustomerRows($company, array_values($todo));
    } catch (Throwable) {
        return $out;
    }
    foreach ($rows as $number => $row) {
        $out[(string) $number] = flow_omsattning_customer_from_row($row, (string) $number);
    }

    return $out;
}

/**
 * Kunden som den sparas (och läses tillbaka av customer_get): trimmade och kapade fält, organisationsnummer som siffror.
 * Null när kundnumret är tomt eller har ogiltiga tecken (då sparas inget).
 *
 * @param array<string, mixed> $customer
 * @return array{CustomerNumber:string,Address1:string,Address2:string,City:string,OrganisationNumber:string}|null
 */
function flow_omsattning_customer_fields(array $customer): ?array
{
    $number = trim((string) ($customer['CustomerNumber'] ?? ''));
    if ($number === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,30}$/', $number) !== 1) {
        return null;
    }
    $org = preg_replace('/\D+/', '', (string) ($customer['OrganisationNumber'] ?? '')) ?? '';
    if (strlen($org) !== 10 && strlen($org) !== 12) {
        $org = '';
    }

    return [
        'CustomerNumber' => $number,
        'Address1' => mb_substr(trim((string) ($customer['Address1'] ?? '')), 0, 191),
        'Address2' => mb_substr(trim((string) ($customer['Address2'] ?? '')), 0, 191),
        'City' => mb_substr(trim((string) ($customer['City'] ?? '')), 0, 80),
        'OrganisationNumber' => $org,
    ];
}

/** Sparar kunden och returnerar fälten som lästes tillbaka (null när inget sparades). */
function flow_omsattning_customer_save(PDO $pdo, string $company, array $customer): ?array
{
    $f = flow_omsattning_customer_fields($customer);
    if ($f === null) {
        return null;
    }
    flow_omsattning_repo($pdo)->omsattningSaveCustomer(
        flow_omsattning_driver($pdo),
        $company,
        $f['CustomerNumber'],
        $f['Address1'],
        $f['Address2'],
        $f['City'],
        $f['OrganisationNumber'],
        flow_omsattning_now()
    );

    return $f;
}

/** @return array{configured:int,reachable:int,account:string,reason:string} */
function flow_omsattning_ready(string $company): array
{
    $account = flow_omsattning_account($company);
    $base = ['configured' => 0, 'reachable' => 0, 'account' => $account, 'reason' => 'ingen token'];
    if (isset($GLOBALS['_FLOW_OMSATTNING_CLIENT']) && is_callable($GLOBALS['_FLOW_OMSATTNING_CLIENT'])) {
        return ['configured' => 1, 'reachable' => 0, 'account' => $account, 'reason' => ''];
    }
    if (!function_exists('flow_fortnox_tokens_canonical_path') || !function_exists('flow_fortnox_token_refresh_value')) {
        return $base;
    }
    try {
        // SQL-raden (tenant_secrets) när den finns, annars tokens.json som förut. Gamla sökvägar är flows: bara tenant 1.
        $store = flow_fortnox_tokens_load();
        if (flow_fortnox_token_refresh_value($store[$account] ?? null) === '' && function_exists('flow_fortnox_tokens_legacy_paths') && flow_secret_file_fallback()) {
            foreach (flow_fortnox_tokens_legacy_paths() as $legacy) {
                if (!is_file($legacy)) {
                    continue;
                }
                $from = flow_fortnox_tokens_normalize_store(flow_fortnox_tokens_read_file($legacy));
                if (flow_fortnox_token_refresh_value($from[$account] ?? null) !== '') {
                    $store[$account] = $from[$account];
                    break;
                }
            }
        }
    } catch (Throwable) {
        return $base;
    }
    if (flow_fortnox_token_refresh_value($store[$account] ?? null) === '') {
        return $base;
    }

    return ['configured' => 1, 'reachable' => 0, 'account' => $account, 'reason' => ''];
}

function flow_omsattning_client(string $company): object
{
    $factory = $GLOBALS['_FLOW_OMSATTNING_CLIENT'] ?? null;
    if (is_callable($factory)) {
        $client = $factory(flow_omsattning_account($company));
        if (is_object($client)) {
            return $client;
        }
    }
    if (!class_exists('FortnoxAPI')) {
        require_once __DIR__ . '/fortnox.php';
    }

    return new FortnoxAPI(flow_omsattning_account($company));
}

function flow_omsattning_pause(): void
{
    $wait = array_key_exists('_FLOW_OMSATTNING_SLEEP_US', $GLOBALS) ? (int) $GLOBALS['_FLOW_OMSATTNING_SLEEP_US'] : 250000;
    if ($wait > 0) {
        usleep($wait);
    }
}

/**
 * @param array<string, mixed> $query
 * @return array{rows:list<array<string,mixed>>,pages:int,page:int}
 */
function flow_omsattning_list_page(object $client, string $path, string $key, array $query, int $page, int $limit): array
{
    if (!method_exists($client, 'listPage')) {
        throw new RuntimeException('Fortnox-listan saknas.');
    }
    $data = $client->listPage($path, $key, $query, $page, $limit);
    if (!is_array($data)) {
        throw new RuntimeException('Fortnox-listan saknas.');
    }
    $rows = [];
    foreach ((array) ($data['rows'] ?? []) as $row) {
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    $pages = (int) ($data['pages'] ?? 1);

    return ['rows' => $rows, 'pages' => max(1, $pages), 'page' => max(1, (int) ($data['page'] ?? $page))];
}

/** @return array<string, mixed> */
function flow_omsattning_state_default(string $company): array
{
    return [
        'company' => $company,
        'phase' => 'customers',
        'page_no' => 1,
        'lastmodified' => '',
        'pending' => [],
        'cleared' => 0,
        'inc_page' => 1,
        'cycle_start' => '',
        'list_pages' => 0,
        'listed_page' => 0,
        'list_key' => '',
        'list_repeat' => 0,
        'halted' => 0,
        'loop_logged' => 0,
    ];
}

/**
 * pending_json är antingen en lista med fakturanummer (äldre körningar)
 * eller ett objekt med listan plus sidminne, så tick kan fortsätta utan ny kolumn.
 *
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function flow_omsattning_state_apply_pending(array $state, mixed $decoded): array
{
    if (!is_array($decoded)) {
        return $state;
    }
    $meta = array_key_exists('docs', $decoded) || array_key_exists('list_pages', $decoded) || array_key_exists('halted', $decoded);
    if ($meta) {
        $docs = $decoded['docs'] ?? [];
        $state['pending'] = is_array($docs) ? array_values(array_map('strval', $docs)) : [];
        $state['list_pages'] = max(0, (int) ($decoded['list_pages'] ?? 0));
        $state['listed_page'] = max(0, (int) ($decoded['listed_page'] ?? 0));
        $state['list_key'] = (string) ($decoded['list_key'] ?? '');
        $state['list_repeat'] = max(0, (int) ($decoded['list_repeat'] ?? 0));
        $state['halted'] = (int) ($decoded['halted'] ?? 0) === 1 ? 1 : 0;
        $state['loop_logged'] = (int) ($decoded['loop_logged'] ?? 0) === 1 ? 1 : 0;
        $state['cycle_start'] = (string) ($decoded['cycle_start'] ?? ''); // saknas hos äldre rader: då används nu minus 3 timmar

        return $state;
    }
    $state['pending'] = array_values(array_map('strval', $decoded));

    return $state;
}

/** @param array<string, mixed> $state */
function flow_omsattning_state_pending_json(array $state): string
{
    $payload = [
        'docs' => array_values(array_map('strval', (array) ($state['pending'] ?? []))),
        'list_pages' => (int) ($state['list_pages'] ?? 0),
        'listed_page' => (int) ($state['listed_page'] ?? 0),
        'list_key' => (string) ($state['list_key'] ?? ''),
        'list_repeat' => (int) ($state['list_repeat'] ?? 0),
        'halted' => (int) ($state['halted'] ?? 0) === 1 ? 1 : 0,
        'loop_logged' => (int) ($state['loop_logged'] ?? 0) === 1 ? 1 : 0,
        'cycle_start' => (string) ($state['cycle_start'] ?? ''),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

    return is_string($json) ? $json : '{"docs":[]}';
}

/** @return array<string, mixed> */
function flow_omsattning_state_load(PDO $pdo, string $company): array
{
    $state = flow_omsattning_state_default($company);
    try {
        $row = flow_omsattning_repo($pdo)->omsattningStateRow($company);
    } catch (Throwable) {
        return $state;
    }
    if (!is_array($row)) {
        return $state;
    }
    $pending = json_decode((string) ($row['pending_json'] ?? '[]'), true);
    $state['phase'] = (string) ($row['phase'] ?? 'customers');
    $state['page_no'] = max(1, (int) ($row['page_no'] ?? 1));
    $state['lastmodified'] = (string) ($row['lastmodified'] ?? '');
    $state = flow_omsattning_state_apply_pending($state, $pending);
    $state['cleared'] = (int) ($row['cleared'] ?? 0);
    $state['inc_page'] = max(1, (int) ($row['inc_page'] ?? 1));

    return $state;
}

/** @param array<string, mixed> $state */
function flow_omsattning_state_save(PDO $pdo, array $state): void
{
    $pending = flow_omsattning_state_pending_json($state);
    flow_omsattning_repo($pdo)->omsattningSaveState(
        flow_omsattning_driver($pdo),
        (string) $state['company'],
        (string) $state['phase'],
        (int) $state['page_no'],
        (string) $state['lastmodified'],
        is_string($pending) ? $pending : '[]',
        (int) $state['cleared'],
        (int) $state['inc_page'],
        flow_omsattning_now()
    );
}

/**
 * @return array<string, mixed>
 */
function flow_omsattning_company_counts(PDO $pdo, string $company, array $index): array
{
    $matched = 0;
    $unmatched = 0;
    $unmatchedOre = 0;
    $invoices = 0;
    $own = [];
    $addr = [];
    $ownAddr = [];
    if (flow_omsattning_table_ready($pdo)) {
        foreach (flow_omsattning_repo($pdo)->omsattningCompanyInvoices($company) as $row) {
            if (!is_array($row) || (int) ($row['cancelled'] ?? 0) === 1) {
                continue;
            }
            $invoices++;
            $ore = (int) ($row['ex_vat_ore'] ?? 0);
            $id = (string) ($row['contact_id'] ?? '');
            if ($id === '') {
                $unmatched++;
                $unmatchedOre += $ore;
                continue;
            }
            $matched += $ore;
            $own[$id] = ($own[$id] ?? 0) + $ore;
            if ((string) ($row['matched_by'] ?? '') === 'address') {
                $key = (string) ($row['address_key'] ?? '');
                if ($key !== '') {
                    $addr[$key] = ($addr[$key] ?? 0) + $ore;
                    $ownAddr[$id][$key] = ($ownAddr[$id][$key] ?? 0) + $ore;
                }
            }
        }
    }
    $with = 0;
    $addressOf = is_array($index['address_of'] ?? null) ? $index['address_of'] : [];
    foreach (array_keys((array) ($index['ids'] ?? [])) as $id) {
        $id = (string) $id;
        $key = (string) ($addressOf[$id] ?? '');
        $ore = ($own[$id] ?? 0) + ($key !== '' ? ($addr[$key] ?? 0) - ($ownAddr[$id][$key] ?? 0) : 0);
        if ($ore !== 0) {
            $with++;
        }
    }

    return [
        'contacts_with_revenue' => $with,
        'total_ex_vat_ore' => $matched,
        'total_kr' => flow_omsattning_format_kr($matched),
        'unmatched_invoices' => $unmatched,
        'unmatched_ex_vat_ore' => $unmatchedOre,
        'invoices' => $invoices,
    ];
}

/**
 * Samma fas och sida får listas högst FLOW_OMSATTNING_LIST_REPEAT_MAX gånger i rad.
 * Nästa försök stoppar omsättningen och skriver en felloggrad.
 *
 * @param array<string, mixed> $state
 */
function flow_omsattning_allow_list(array &$state, string $phase, int $page): bool
{
    if ((int) ($state['halted'] ?? 0) === 1) {
        return false;
    }
    $key = $phase . ':' . $page;
    if ((string) ($state['list_key'] ?? '') === $key) {
        $state['list_repeat'] = (int) ($state['list_repeat'] ?? 0) + 1;
    } else {
        $state['list_key'] = $key;
        $state['list_repeat'] = 1;
    }
    if ((int) $state['list_repeat'] <= FLOW_OMSATTNING_LIST_REPEAT_MAX) {
        return true;
    }
    $state['halted'] = 1;
    if ((int) ($state['loop_logged'] ?? 0) !== 1 && function_exists('flow_log_app_error')) {
        $state['loop_logged'] = 1;
        flow_log_app_error('omsattning', 'Omsättning stannade: ' . $phase . ' sida ' . $page . ' listades om utan framsteg.', [
            'level' => 'error',
            'fingerprint' => hash('sha256', 'omsattning-loop|' . (string) ($state['company'] ?? '') . '|' . $phase . '|' . $page),
            'dedupe_seconds' => 86400,
            'skip_request' => true,
        ]);
    }

    return false;
}

/**
 * @param array<string, mixed> $state
 * @return array<string, mixed>
 */
function flow_omsattning_finish_listed_page(array $state): array
{
    $total = (int) ($state['list_pages'] ?? 0);
    $current = (int) ($state['page_no'] ?? 1);
    $state['listed_page'] = 0;
    $state['pending'] = [];
    if ($total > 0 && $current >= $total) {
        $state['phase'] = 'done';

        return $state;
    }
    $state['page_no'] = $current + 1;

    return $state;
}

/**
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_omsattning_state_ahead(array $a, array $b): bool
{
    $rank = ['customers' => 1, 'invoices' => 2, 'done' => 3];
    $ra = $rank[(string) ($a['phase'] ?? '')] ?? 0;
    $rb = $rank[(string) ($b['phase'] ?? '')] ?? 0;
    if ($ra !== $rb) {
        return $ra > $rb;
    }
    if ((int) ($a['page_no'] ?? 1) !== (int) ($b['page_no'] ?? 1)) {
        return (int) $a['page_no'] > (int) $b['page_no'];
    }
    $aPending = array_values(array_map('strval', (array) ($a['pending'] ?? [])));
    $bPending = array_values(array_map('strval', (array) ($b['pending'] ?? [])));
    if ($aPending !== [] && $bPending === []) {
        return true;
    }
    if ($aPending === [] && $bPending === [] && (int) ($a['listed_page'] ?? 0) === (int) ($a['page_no'] ?? 1) && (int) ($b['listed_page'] ?? 0) !== (int) ($b['page_no'] ?? 1)) {
        return true;
    }

    return false;
}

/**
 * Cursor med pending som lista kan återupptas. Ett tal (äldre svar) får inte sudda listan.
 *
 * @param array<string, mixed> $cursor
 * @param array<string, mixed>|null $saved
 * @return array<string, mixed>
 */
function flow_omsattning_cursor_state(string $company, array $cursor, ?array $saved): array
{
    $base = $saved ?? flow_omsattning_state_default($company);
    if (!is_array($cursor['pending'] ?? null)) {
        return $base;
    }
    $next = $base;
    $next['phase'] = (string) ($cursor['phase'] ?? $base['phase']);
    $next['page_no'] = max(1, (int) ($cursor['page'] ?? $base['page_no'] ?? 1));
    $next['pending'] = array_values(array_map('strval', $cursor['pending']));
    if (array_key_exists('cleared', $cursor)) {
        $next['cleared'] = (int) $cursor['cleared'];
    }
    foreach (['list_pages', 'listed_page', 'list_repeat', 'halted', 'loop_logged'] as $key) {
        if (array_key_exists($key, $cursor)) {
            $next[$key] = (int) $cursor[$key];
        }
    }
    if (array_key_exists('list_key', $cursor)) {
        $next['list_key'] = (string) $cursor['list_key'];
    }
    if ($saved !== null && flow_omsattning_state_ahead($saved, $next)) {
        return $saved;
    }

    return $next;
}

/**
 * @param array<string, mixed> $state
 * @return array{phase:string,page:int,pending:list<string>,cleared:int,list_pages:int,listed_page:int,list_key:string,list_repeat:int,halted:int}
 */
function flow_omsattning_cursor_from_state(array $state): array
{
    return [
        'phase' => (string) ($state['phase'] ?? 'customers'),
        'page' => (int) ($state['page_no'] ?? 1),
        'pending' => array_values(array_map('strval', (array) ($state['pending'] ?? []))),
        'cleared' => (int) ($state['cleared'] ?? 0),
        'list_pages' => (int) ($state['list_pages'] ?? 0),
        'listed_page' => (int) ($state['listed_page'] ?? 0),
        'list_key' => (string) ($state['list_key'] ?? ''),
        'list_repeat' => (int) ($state['list_repeat'] ?? 0),
        'halted' => (int) ($state['halted'] ?? 0) === 1 ? 1 : 0,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>|null
 */
function flow_omsattning_input_cursor(array $input, string $company): ?array
{
    $cursor = $input['cursor'] ?? null;
    if (is_array($cursor)) {
        if (is_array($cursor[$company] ?? null)) {
            return $cursor[$company];
        }
        if (isset($cursor['phase'])) {
            return $cursor;
        }
    }
    $echoed = $input['companies'][$company]['cursor'] ?? null;

    return is_array($echoed) ? $echoed : null;
}

/**
 * @param array<string, mixed> $state
 * @param list<array<string, mixed>> $memory
 * @return array{state:array<string,mixed>,applied:int,error:string,reachable:int}
 */
function flow_omsattning_step(PDO $pdo, string $company, array $state, bool $dry, bool $resetInvoices, int $limit, int $detailBudget, array &$memory): array
{
    $applied = 0;
    $client = flow_omsattning_client($company);
    $prevGet = $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] ?? null;
    $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] = true;
    try {
        $index = flow_omsattning_load_index($pdo);
        $phase = (string) ($state['phase'] ?? 'customers');
        if ($phase === 'done') {
            return ['state' => $state, 'applied' => 0, 'error' => '', 'reachable' => 1];
        }
        if ((int) ($state['halted'] ?? 0) === 1) {
            return ['state' => $state, 'applied' => 0, 'error' => 'loop', 'reachable' => 0];
        }
        $halt = static function () use ($pdo, $dry, &$state, &$applied): array {
            if (!$dry) {
                flow_omsattning_state_save($pdo, $state);
            }

            return ['state' => $state, 'applied' => $applied, 'error' => 'loop', 'reachable' => 0];
        };
        if ($phase === 'customers') {
            if (!flow_omsattning_allow_list($state, 'customers', (int) $state['page_no'])) {
                return $halt();
            }
            $page = flow_omsattning_list_page($client, '/customers', 'Customers', [], (int) $state['page_no'], $limit);
            foreach ($page['rows'] as $customer) {
                flow_omsattning_customer_hold($company, $customer);
                if (!$dry) {
                    flow_omsattning_customer_save($pdo, $company, $customer);
                }
            }
            if ((int) $state['page_no'] >= $page['pages']) {
                $state['phase'] = 'invoices';
                $state['page_no'] = 1;
                $state['list_pages'] = 0;
                $state['listed_page'] = 0;
            } else {
                $state['page_no'] = (int) $state['page_no'] + 1;
            }

            return ['state' => $state, 'applied' => 0, 'error' => '', 'reachable' => 1];
        }
        if (!$dry && $resetInvoices && (int) ($state['cleared'] ?? 0) !== 1 && (int) $state['page_no'] === 1 && (array) ($state['pending'] ?? []) === []) {
            $repo = flow_omsattning_repo($pdo);
            $ids = $repo->omsattningDistinctContacts($company);
            $repo->omsattningDeleteCompanyInvoices($company);
            flow_omsattning_recompute_ids($pdo, $ids, $index);
            $state['cleared'] = 1;
        }
        $started = array_values(array_unique(array_map('strval', (array) ($state['pending'] ?? []))));
        $pending = $started;
        $listedThisStep = false;
        if ($pending === []) {
            if (!flow_omsattning_allow_list($state, 'invoices', (int) $state['page_no'])) {
                return $halt();
            }
            $page = flow_omsattning_list_page($client, '/invoices', 'Invoices', [], (int) $state['page_no'], $limit);
            $listedThisStep = true;
            $state['list_pages'] = (int) $page['pages'];
            $state['listed_page'] = (int) $state['page_no'];
            if ((int) $page['page'] !== (int) $state['page_no']) {
                $state['listed_page'] = 0;
                $state['pending'] = [];

                return ['state' => $state, 'applied' => $applied, 'error' => '', 'reachable' => 1];
            }
            foreach ($page['rows'] as $invoice) {
                $number = trim((string) ($invoice['CustomerNumber'] ?? ''));
                $customer = $number !== '' ? flow_omsattning_customer_get($pdo, $company, $number) : [];
                if ($customer === [] && $number !== '') {
                    $customer = ['CustomerNumber' => $number];
                }
                $decision = flow_omsattning_decide($invoice, $customer, $index);
                if ($decision === null) {
                    continue;
                }
                if (!empty($decision['unknown'])) {
                    $pending[] = (string) $decision['document_number'];
                    continue;
                }
                $applied += flow_omsattning_keep($pdo, $company, $decision, $dry, $memory, $index);
            }
            $state['pending'] = $pending;
        }
        $left = [];
        $used = 0;
        foreach ((array) ($state['pending'] ?? []) as $doc) {
            $doc = (string) $doc;
            if ($used >= $detailBudget) {
                $left[] = $doc;
                continue;
            }
            $used++;
            flow_omsattning_pause();
            if (!method_exists($client, 'getInvoice')) {
                $left[] = $doc;
                continue;
            }
            $full = $client->getInvoice($doc);
            $invoice = is_array($full) ? flow_omsattning_invoice_body($full) : [];
            $number = trim((string) ($invoice['CustomerNumber'] ?? ''));
            $customer = $number !== '' ? flow_omsattning_customer_get($pdo, $company, $number) : [];
            $decision = flow_omsattning_decide($invoice, $customer, $index);
            if ($decision === null || !empty($decision['unknown'])) {
                $left[] = $doc;
                continue;
            }
            $applied += flow_omsattning_keep($pdo, $company, $decision, $dry, $memory, $index);
        }
        $state['pending'] = $left;
        if ($left === [] && (string) ($state['phase'] ?? '') === 'invoices' && ($listedThisStep || $started !== [])) {
            $state = flow_omsattning_finish_listed_page($state);
        }

        return ['state' => $state, 'applied' => $applied, 'error' => '', 'reachable' => 1];
    } catch (Throwable $e) {
        $rate = str_contains($e->getMessage(), '429');

        return ['state' => $state, 'applied' => $applied, 'error' => $rate ? 'rate' : 'lasfel', 'reachable' => 0];
    } finally {
        if ($prevGet === null) {
            unset($GLOBALS['_FLOW_FORTNOX_GET_ONLY']);
        } else {
            $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] = $prevGet;
        }
    }
}

/**
 * @param list<array<string, mixed>> $memory
 * @param array<string, mixed> $index
 */
function flow_omsattning_keep(PDO $pdo, string $company, array $decision, bool $dry, array &$memory, array $index): int
{
    if ($dry) {
        $memory[] = $decision + ['company' => $company];

        return 1;
    }
    flow_omsattning_upsert_invoice($pdo, $company, $decision);
    flow_omsattning_recompute_ids($pdo, [(string) $decision['contact_id']], $index);

    return 1;
}

/**
 * Skriver de väntande fakturorna (document_number => beslut) och räknar om berörda kontakter en gång, i stället för en
 * gång per faktura. Summorna läses ur fakturatabellen, så slutsumman blir densamma. Töms först när allt är skrivet.
 *
 * @param array<string, array<string, mixed>> $pending
 * @param array<string, mixed> $index
 */
function flow_omsattning_keep_flush(PDO $pdo, string $company, array &$pending, array $index): void
{
    if ($pending === []) {
        return;
    }
    $ids = [];
    foreach ($pending as $decision) {
        $ids[(string) $decision['contact_id']] = true;
    }
    $ids = array_map('strval', array_keys($ids));
    try {
        flow_omsattning_repo($pdo)->omsattningUpsertInvoices(flow_omsattning_driver($pdo), $company, array_values($pending), flow_omsattning_now());
    } catch (Throwable $e) {
        // Gäller bara när upserten kastar (omräkningen längre ner ligger utanför try): satserna före felet är redan skrivna, så
        // kontakterna räknas om ändå och anroparens catch-försök får inte skriva om allt, därför töms $pending här.
        $pending = [];
        try {
            flow_omsattning_recompute_ids($pdo, $ids, $index);
        } catch (Throwable) {
        }
        throw $e;
    }
    flow_omsattning_recompute_ids($pdo, $ids, $index);
    $pending = [];
}

/** @param list<array<string, mixed>> $memory */
function flow_omsattning_memory_counts(array $memory, string $company, array $index): array
{
    $matched = 0;
    $unmatched = 0;
    $unmatchedOre = 0;
    $invoices = 0;
    $own = [];
    $addr = [];
    $ownAddr = [];
    foreach ($memory as $row) {
        if ((string) ($row['company'] ?? '') !== $company || (int) ($row['cancelled'] ?? 0) === 1) {
            continue;
        }
        $invoices++;
        $ore = (int) ($row['ex_vat_ore'] ?? 0);
        $id = (string) ($row['contact_id'] ?? '');
        if ($id === '') {
            $unmatched++;
            $unmatchedOre += $ore;
            continue;
        }
        $matched += $ore;
        $own[$id] = ($own[$id] ?? 0) + $ore;
        if ((string) ($row['matched_by'] ?? '') === 'address' && (string) ($row['address_key'] ?? '') !== '') {
            $key = (string) $row['address_key'];
            $addr[$key] = ($addr[$key] ?? 0) + $ore;
            $ownAddr[$id][$key] = ($ownAddr[$id][$key] ?? 0) + $ore;
        }
    }
    $with = 0;
    $addressOf = is_array($index['address_of'] ?? null) ? $index['address_of'] : [];
    foreach (array_keys((array) ($index['ids'] ?? [])) as $id) {
        $id = (string) $id;
        $key = (string) ($addressOf[$id] ?? '');
        $ore = ($own[$id] ?? 0) + ($key !== '' ? ($addr[$key] ?? 0) - ($ownAddr[$id][$key] ?? 0) : 0);
        if ($ore !== 0) {
            $with++;
        }
    }

    return [
        'contacts_with_revenue' => $with,
        'total_ex_vat_ore' => $matched,
        'total_kr' => flow_omsattning_format_kr($matched),
        'unmatched_invoices' => $unmatched,
        'unmatched_ex_vat_ore' => $unmatchedOre,
        'invoices' => $invoices,
    ];
}

/**
 * @param array<string, mixed>|null $cursor
 * @return array<string, mixed>
 */
function flow_omsattning_sync_company(string $company, bool $dry, int $pages, int $limit, ?array $cursor, bool $reset): array
{
    $ready = flow_omsattning_ready($company);
    $empty = [
        'configured' => $ready['configured'],
        'reachable' => 0,
        'account' => $ready['account'],
        'contacts_with_revenue' => 0,
        'total_ex_vat_ore' => 0,
        'total_kr' => flow_omsattning_format_kr(0),
        'unmatched_invoices' => 0,
        'unmatched_ex_vat_ore' => 0,
        'invoices' => 0,
        'partial' => 0,
        'reason' => $ready['reason'],
    ];
    if ($ready['configured'] !== 1) {
        return $empty;
    }
    $pdo = flow_omsattning_pdo();
    if (!$pdo instanceof PDO) {
        $empty['reason'] = 'ingen databas';

        return $empty;
    }
    if (!$dry) {
        flow_omsattning_ensure($pdo);
    }
    $saved = null;
    if (!$reset && !$dry && flow_omsattning_table_ready($pdo)) {
        $saved = flow_omsattning_state_load($pdo, $company);
    }
    if ($reset) {
        $state = flow_omsattning_state_default($company);
    } elseif (is_array($cursor) && isset($cursor['phase'])) {
        $state = flow_omsattning_cursor_state($company, $cursor, $saved);
    } elseif ($saved !== null) {
        $state = $saved;
    } else {
        $state = flow_omsattning_state_default($company);
    }
    $memory = [];
    $reachable = 0;
    $error = '';
    for ($step = 0; $step < $pages; $step++) {
        if ((string) $state['phase'] === 'done') {
            break;
        }
        if ($step > 0) {
            flow_omsattning_pause();
        }
        $ran = flow_omsattning_step($pdo, $company, $state, $dry, true, $limit, 25, $memory);
        $state = $ran['state'];
        $reachable = (int) $ran['reachable'];
        $error = (string) $ran['error'];
        if ($error !== '') {
            break;
        }
    }
    if (!$dry && $error === '') {
        flow_omsattning_state_save($pdo, $state);
    }
    $index = flow_omsattning_load_index($pdo);
    $counts = $dry ? flow_omsattning_memory_counts($memory, $company, $index) : flow_omsattning_company_counts($pdo, $company, $index);
    $partial = (string) $state['phase'] === 'done' ? 0 : 1;

    return $counts + [
        'configured' => 1,
        'reachable' => $reachable,
        'account' => $ready['account'],
        'partial' => $partial,
        'reason' => $error,
        'cursor' => flow_omsattning_cursor_from_state($state),
    ];
}

function flow_omsattning_is_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];

    return !($dry === false || $dry === 0 || $dry === '0');
}

/** Hook kontakter.omsattning_sync. */
function flow_omsattning_sync(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $asked = array_key_exists('company', $input) ? flow_omsattning_company_id($input['company']) : 'all';
    if ($asked === '') {
        return ['ok' => false, 'error' => 'Ogiltigt bolag.', 'status' => 400, 'read_only' => 1];
    }
    $companies = $asked === 'all' ? flow_company_scan_ids() : [$asked];
    $pages = (int) ($input['pages'] ?? $input['batch'] ?? 1);
    if ($pages < 1) {
        $pages = 1;
    }
    if ($pages > 3) {
        $pages = 3;
    }
    $limit = (int) ($input['limit'] ?? 100);
    if ($limit < 1) {
        $limit = 1;
    }
    if ($limit > 200) {
        $limit = 200;
    }
    $dry = flow_omsattning_is_dry($input);
    $reset = flow_omsattning_flag($input['reset'] ?? false);
    $out = [
        'ok' => true,
        'action' => 'kontakter.omsattning_sync',
        'dry' => $dry ? 1 : 0,
        'read_only' => 1,
        'company' => $asked,
        'companies' => [],
    ];
    foreach ($companies as $company) {
        $out['companies'][$company] = flow_omsattning_sync_company($company, $dry, $pages, $limit, flow_omsattning_input_cursor($input, $company), $reset);
        flow_omsattning_pause();
    }

    return $out;
}

// Tick-tidsbox: starta inte om requesten redan använt mer än START_MAX_SEC, och jobbet får aldrig dra requesten förbi CAP_SEC.
const FLOW_OMSATTNING_TICK_START_MAX_SEC = 5.0;
const FLOW_OMSATTNING_TICK_CAP_SEC = 9.0;

/**
 * Stegtid för slow-raden (oms=…). Bara steg över 100 ms, högst åtta, fasta ord utan data. Kastar aldrig.
 * Namnet får bolagsprefix (första bokstaven, j eller m) där steget är per bolag.
 */
function flow_omsattning_mark(string $name, float $since, string $company = ''): void
{
    try {
        $ms = (int) round((microtime(true) - $since) * 1000);
        $name = ($company !== '' ? substr(strtolower($company), 0, 1) : '') . $name;
        $steps = $GLOBALS['_FLOW_TICK_OMS_STEPS'] ?? [];
        if (!is_array($steps)) {
            $steps = [];
        }
        $min = (int) ($GLOBALS['_FLOW_OMSATTNING_STEP_MIN_MS'] ?? 100);
        if ($ms >= $min && count($steps) < 8 && preg_match('/^[a-z0-9]{1,12}$/', $name) === 1) {
            $steps[$name] = ($steps[$name] ?? 0) + $ms;
            $GLOBALS['_FLOW_TICK_OMS_STEPS'] = $steps;
        }
    } catch (Throwable) {
    }
}

/** «oms=jens:120,jlista:2400» till slow-raden, tom sträng när inget steg var över tröskeln. */
function flow_omsattning_steps_note(): string
{
    try {
        $steps = $GLOBALS['_FLOW_TICK_OMS_STEPS'] ?? [];
        if (!is_array($steps) || $steps === []) {
            return '';
        }
        $bits = [];
        foreach ($steps as $name => $ms) {
            $bits[] = preg_replace('/[^a-z0-9]/', '', (string) $name) . ':' . (int) $ms;
        }

        return 'oms=' . implode(',', $bits);
    } catch (Throwable) {
        return '';
    }
}

/**
 * Stämplar bolagets state-rad (bara updated_at, aldrig ett inläst tillstånd) när ett försök inte sparade något.
 * Anropas efter fel, rate, loop/halted och avbruten sida, så att turordningen går vidare till nästa bolag.
 */
function flow_omsattning_touch_state(PDO $pdo, string $company): void
{
    try {
        $repo = flow_omsattning_repo($pdo);
        if (is_array($repo->omsattningStateRow($company))) {
            $repo->omsattningTouchState($company, flow_omsattning_now());
        } else {
            // Ingen rad ännu: lägg standardraden (samma som ett första lyckat steg skriver), så bolaget inte väljs först för alltid.
            flow_omsattning_state_save($pdo, flow_omsattning_state_default($company));
        }
    } catch (Throwable) {
        // Läsfel: skriv ingenting (ett inläst tillstånd skrivs aldrig över).
    }
}

/**
 * Bolaget vars state-rad är äldst (saknad rad först). Läsfel eller ett enda bolag: första.
 *
 * @param list<string> $companies
 */
function flow_omsattning_pick_company(PDO $pdo, array $companies): string
{
    $best = $companies[0];
    if (count($companies) < 2) {
        return $best;
    }
    try {
        $oldest = null;
        foreach ($companies as $company) {
            $row = flow_omsattning_repo($pdo)->omsattningStateRow($company);
            $stamp = is_array($row) ? (string) ($row['updated_at'] ?? '') : '';
            if ($oldest === null || strcmp($stamp, $oldest) < 0) {
                $oldest = $stamp;
                $best = $company;
            }
        }
    } catch (Throwable) {
        return $companies[0];
    }

    return $best;
}

/**
 * Lätt inkrementell läsning i tick: fakturor ändrade sedan förra gången.
 * En sida per bolag. Saknas token hoppas bolaget över.
 *
 * @return array{ok:bool,count:int,skipped?:string,error?:string}
 */
function flow_omsattning_tick(float $deadline): array
{
    $GLOBALS['_FLOW_TICK_OMS_STEPS'] = [];
    if (function_exists('flow_tick_wall_started')) {
        $wall = flow_tick_wall_started();
        if (microtime(true) - $wall > FLOW_OMSATTNING_TICK_START_MAX_SEC) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'tidsgrans'];
        }
        $deadline = min($deadline, $wall + FLOW_OMSATTNING_TICK_CAP_SEC);
    }
    if ($deadline - microtime(true) < 0.4) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'tidsgrans'];
    }
    $pdo = flow_omsattning_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'ingen_databas'];
    }
    $t = microtime(true);
    if (!flow_omsattning_table_ready($pdo)) {
        flow_omsattning_ensure($pdo);
    }
    flow_omsattning_mark('ens', $t);
    $count = 0;
    $configured = 0;
    $looping = 0;
    $ready = [];
    foreach (flow_company_scan_ids() as $company) {
        $t = microtime(true);
        $isReady = flow_omsattning_ready($company)['configured'] === 1;
        flow_omsattning_mark('redo', $t, $company);
        if ($isReady) {
            $ready[] = $company;
        }
    }
    $configured = count($ready);
    // Ett bolag per tungt varv: det vars state är äldst. Bolagen tas i turordning över varven.
    foreach ($ready === [] ? [] : [flow_omsattning_pick_company($pdo, $ready)] as $company) {
        if ($deadline - microtime(true) < 0.4) {
            break;
        }
        $ran = flow_omsattning_incremental($pdo, $company, $deadline);
        $count += (int) ($ran['applied'] ?? 0);
        if (($ran['error'] ?? '') !== '' || ($ran['skipped'] ?? '') === 'loop' || !empty($ran['partial'])) {
            flow_omsattning_touch_state($pdo, $company); // misslyckat försök räknas i turordningen, så ett trasigt bolag inte stoppar det andra
        }
        if (($ran['error'] ?? '') === 'rate') {
            return ['ok' => true, 'count' => $count, 'error' => 'rate'];
        }
        if (($ran['error'] ?? '') === 'loop' || ($ran['skipped'] ?? '') === 'loop') {
            $looping++;
        }
    }
    if ($configured === 0) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'ingen_token'];
    }
    if ($looping > 0 && $count === 0) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'loop'];
    }

    return ['ok' => true, 'count' => $count];
}

/** Tidsstämpel ('Y-m-d H:i:s', samma tidszon som flow_omsattning_now()) tre timmar före $stamp; tom eller ogiltig stämpel ger nu minus 3 timmar. */
function flow_omsattning_cursor_before(string $stamp): string
{
    foreach ([trim($stamp), flow_omsattning_now()] as $try) {
        if ($try === '') {
            continue;
        }
        try {
            return (new DateTimeImmutable($try))->modify('-3 hours')->format('Y-m-d H:i:s');
        } catch (Throwable) {
        }
    }

    return date('Y-m-d H:i:s', time() - 3 * 3600);
}

/** @return array{applied:int,error:string} */
function flow_omsattning_incremental(PDO $pdo, string $company, float $deadline): array
{
    if (($deadline - microtime(true)) < 1.5) {
        return ['applied' => 0, 'error' => '', 'skipped' => 'tidsgrans'];
    }
    $t = microtime(true);
    $state = flow_omsattning_state_load($pdo, $company);
    flow_omsattning_mark('state', $t, $company);
    if ((int) ($state['halted'] ?? 0) === 1) {
        return ['applied' => 0, 'error' => '', 'skipped' => 'loop'];
    }
    if ((string) $state['phase'] !== 'done' && (string) $state['phase'] !== '') {
        $t = microtime(true);
        $memory = [];
        $ran = flow_omsattning_step($pdo, $company, $state, false, true, 100, 10, $memory);
        if (($ran['error'] ?? '') === '' || ($ran['error'] ?? '') === 'loop') {
            flow_omsattning_state_save($pdo, $ran['state']);
        }
        flow_omsattning_mark('synk', $t, $company);
        if (($ran['error'] ?? '') === 'loop') {
            return ['applied' => (int) $ran['applied'], 'error' => 'loop', 'skipped' => 'loop'];
        }

        return ['applied' => (int) $ran['applied'], 'error' => (string) $ran['error']];
    }
    $since = trim((string) $state['lastmodified']);
    if ($since === '') {
        $since = date('Y-m-d H:i:s', time() - 2 * 86400);
    }
    $client = flow_omsattning_client($company);
    $prevGet = $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] ?? null;
    $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] = true;
    $toKeep = [];
    $index = null;
    try {
        $pageNo = (int) $state['inc_page'];
        if ($deadline - microtime(true) < 1.5) {
            return ['applied' => 0, 'error' => '', 'skipped' => 'tidsgrans'];
        }
        $cycleNew = false;
        if ($pageNo === 1 && trim((string) ($state['cycle_start'] ?? '')) === '') {
            $state['cycle_start'] = flow_omsattning_now(); // varvets start: första sidan hämtas nu
            $cycleNew = true;
        }
        $t = microtime(true);
        $page = flow_omsattning_list_page($client, '/invoices', 'Invoices', ['lastmodified' => $since], $pageNo, 100);
        flow_omsattning_mark('lista', $t, $company);
        $numbers = []; // $index byggs lat: först när en faktura behöver ett beslut, högst en gång
        $docs = [];
        foreach ($page['rows'] as $invoice) {
            $numbers[trim((string) ($invoice['CustomerNumber'] ?? ''))] = true;
            $docs[] = trim((string) ($invoice['DocumentNumber'] ?? $invoice['InvoiceNumber'] ?? ''));
        }
        unset($numbers['']);
        $known = []; // nyckel: kundnummer som databasen jämför det (skiftlägesokänsligt, utan avslutande blanksteg), som customer_get
        foreach (flow_omsattning_customers_get_many($pdo, $company, array_map('strval', array_keys($numbers))) as $n => $row) { // en fråga per tabell i stället för per faktura
            $known[strtolower(rtrim((string) $n))] = $row;
        }
        $haveInvoices = flow_omsattning_repo($pdo)->omsattningKnownInvoices($company, array_values(array_filter($docs, static fn (string $d): bool => $d !== ''))); // en gång per sida
        $applied = 0;
        $unknownCount = 0;
        $details = 0;
        $partial = false;
        foreach ($page['rows'] as $invoice) {
            if ($deadline - microtime(true) < 1.0) {
                $partial = true;
                break;
            }
            $docNo = trim((string) ($invoice['DocumentNumber'] ?? $invoice['InvoiceNumber'] ?? ''));
            if ($docNo !== '' && isset($haveInvoices[$docNo])) {
                // Kända fakturor uppdateras medvetet inte efter första läsningen (belopp, adress och koppling ändras inte i efterhand;
                // enda undantaget är makulering nedan). Redan inläst: rörs inte (contact_id/matched_by skrivs aldrig över, ingen getInvoice/getCustomer). Enda undantaget är en
                // faktura som nu är makulerad: raden skrivs makulerad med den gamla kopplingen kvar, så kontaktens summa räknas om.
                $had = $haveInvoices[$docNo];
                if ($had['cancelled'] === 0 && flow_omsattning_is_cancelled($invoice)) {
                    if ($index === null) {
                        $t = microtime(true);
                        $index = flow_omsattning_load_index($pdo);
                        flow_omsattning_mark('index', $t, $company);
                    }
                    $toKeep[$docNo] = [
                        'document_number' => $docNo,
                        'cancelled' => 1,
                        'ex_vat_ore' => 0,
                        'contact_id' => $had['contact_id'],
                        'address_key' => $had['address_key'],
                        'matched_by' => $had['matched_by'],
                        'customer_number' => $had['customer_number'] !== '' ? $had['customer_number'] : trim((string) ($invoice['CustomerNumber'] ?? '')),
                        'unknown' => 0,
                    ];
                    $applied++;
                }
                continue;
            }
            if ($index === null) {
                $t = microtime(true);
                $index = flow_omsattning_load_index($pdo);
                flow_omsattning_mark('index', $t, $company);
            }
            $number = trim((string) ($invoice['CustomerNumber'] ?? ''));
            $customer = $known[strtolower(rtrim($number))] ?? [];
            if ($customer === [] && $number !== '' && method_exists($client, 'getCustomer')) {
                if ($details >= 10) {
                    $partial = true; // budgeten slut: sidan markeras inte klar, nästa körning tar om den och hoppar över det som skrivits
                    break;
                }
                if ($deadline - microtime(true) < 1.5) {
                    $partial = true;
                    break;
                }
                $details++;
                flow_omsattning_pause();
                $t = microtime(true);
                $loaded = $client->getCustomer($number);
                flow_omsattning_mark('kund', $t, $company);
                if (is_array($loaded)) {
                    $body = is_array($loaded['Customer'] ?? null) ? $loaded['Customer'] : $loaded;
                    if ($body !== []) {
                        $saved = flow_omsattning_customer_save($pdo, $company, $body);
                        if ($saved !== null) {
                            $known[strtolower(rtrim((string) $saved['CustomerNumber']))] = $saved; // som customer_get hade läst tillbaka den
                        }
                        $customer = $body;
                    }
                }
            }
            if ($customer === [] && $number !== '') {
                $customer = ['CustomerNumber' => $number];
            }
            $decision = flow_omsattning_decide($invoice, $customer, $index);
            if ($decision === null) {
                continue;
            }
            if (!empty($decision['unknown']) && method_exists($client, 'getInvoice')) {
                if ($details >= 10) {
                    $partial = true;
                    break;
                }
                if ($deadline - microtime(true) < 1.5) {
                    $partial = true;
                    break;
                }
                $details++;
                flow_omsattning_pause();
                $t = microtime(true);
                $full = $client->getInvoice((string) $decision['document_number']);
                flow_omsattning_mark('fakt', $t, $company);
                $invoice = is_array($full) ? flow_omsattning_invoice_body($full) : $invoice;
                $decision = flow_omsattning_decide($invoice, $customer, $index);
            }
            if ($decision === null) {
                continue;
            }
            if (!empty($decision['unknown'])) {
                // Beloppet förblir okänt också efter getInvoice: raden skrivs ändå (okänd, 0 öre, ingen kontakt) så att fakturan blir känd,
                // hoppas över nästa gång och inte låter sidan fastna. Räknas som hanterad.
                $decision['matched_by'] = 'okand';
                $decision['contact_id'] = '';
                $decision['ex_vat_ore'] = 0;
                $decision['cancelled'] = 0;
                $decision['unknown'] = 0;
                $unknownCount++;
            }
            $toKeep[(string) $decision['document_number']] = $decision; // skrivs och räknas om en gång per sida, se keep_flush
            $applied++;
        }
        flow_omsattning_keep_flush($pdo, $company, $toKeep, (array) $index);
        if ($unknownCount > 0 && function_exists('flow_log_app_error')) {
            flow_log_app_error('omsattning', 'Omsättning: ' . $unknownCount . ' fakturor utan belopp sparades som okända (' . $company . ').', [
                'level' => 'warning',
                'fingerprint' => hash('sha256', 'omsattning-okand|' . $company),
                'dedupe_seconds' => 86400,
                'skip_request' => true,
            ]);
        }
        if (!$partial) {
            if ($pageNo >= $page['pages']) {
                // Varvet klart: markören blir varvets start minus 3 timmar (listraderna saknar LastModified i Fortnox), aldrig bakåt.
                $next = flow_omsattning_cursor_before((string) ($state['cycle_start'] ?? ''));
                $state['lastmodified'] = $next > (string) $state['lastmodified'] ? $next : (string) $state['lastmodified'];
                $state['inc_page'] = 1;
                $state['cycle_start'] = '';
                $state['phase'] = 'done';
            } else {
                $state['inc_page'] = $pageNo + 1;
                $state['phase'] = 'done';
            }
            flow_omsattning_state_save($pdo, $state);
        } elseif ($cycleNew) {
            flow_omsattning_state_save($pdo, $state); // varvets start sparas även när första sidan blev partial
        }

        return ['applied' => $applied, 'error' => '', 'partial' => $partial];
    } catch (Throwable $e) {
        try {
            flow_omsattning_keep_flush($pdo, $company, $toKeep, (array) $index); // fakturor som redan beslutats förlorar inte sin summa
        } catch (Throwable) {
        }

        return ['applied' => 0, 'error' => str_contains($e->getMessage(), '429') ? 'rate' : 'lasfel'];
    } finally {
        if ($prevGet === null) {
            unset($GLOBALS['_FLOW_FORTNOX_GET_ONLY']);
        } else {
            $GLOBALS['_FLOW_FORTNOX_GET_ONLY'] = $prevGet;
        }
    }
}
