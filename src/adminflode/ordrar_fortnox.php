<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
require_once __DIR__ . '/../flow_ext.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/../idnr.php';
require_once __DIR__ . '/../fortnox_tokens.php';
require_once __DIR__ . '/orders/lines.php';
require_once __DIR__ . '/../snapshots.php';
require_once __DIR__ . '/ordrar_parts.php';
require_once __DIR__ . '/../ordrar_lascache.php';
// 3 %-schablonkontrollen är kundkod (kunder/<mapp>/schablon.php, krok modules): laddas bara för kunden som registrerat den.
flow_ext_require_module('schablon.php');
/**
 * Fortnox push/create for Ordrar.
 * Extracted from ordrar.php so UI/steg stay separate.
 * Systerfunktioner som definieras i ordrar.php, ordrar_payout.php, purchase.php eller orders/OrderRepository.php anropas
 * bara via af_ordrar_sibling() / af_ordrar_sibling_call() (src/adminflode/ordrar_parts.php). Då använder Flows processer
 * sina egna flow_-funktioner (krok 'ordrar_functions') i stället för att kräva kärnans filer.
 *
 * Loading: ordrar.php require_once this file early.
 */

/**
 * Kundens bolag => Fortnox-konto och app-id (krok fortnox_account_map): ['hq' => ['account' => 'Hq', 'app_id' => '...']].
 * Valfri nyckel 'host' (apps<n>.fortnox.se) styr länkarna till Fortnox-webbappen; saknas den används apps5.fortnox.se.
 * Saknas kroken ger kärnan inget app-id och behåller de gamla kontonycklarna i tokenraden.
 *
 * @return array<string, array{account?: string, app_id?: string, host?: string}>
 */
function af_fortnox_account_map(): array
{
    $map = flow_ext('fortnox_account_map');

    return is_array($map) ? $map : [];
}

function af_ordrar_fortnox_app_id(?string $company): string
{
    $company = flow_normalize_company($company) ?? flow_company_fallback();

    return trim((string) (af_fortnox_account_map()[$company]['app_id'] ?? ''));
}

/**
 * Fortnox-webbappens värd för bolaget (nyckeln 'host' i fortnox_account_map). Måste vara apps<siffror>.fortnox.se.
 * Saknas den eller är den ogiltig gäller apps5.fortnox.se (som innan).
 */
function af_ordrar_fortnox_app_host(?string $company): string
{
    $company = flow_normalize_company($company) ?? flow_company_fallback();
    $host = strtolower(trim((string) (af_fortnox_account_map()[$company]['host'] ?? '')));

    return preg_match('/^apps\d*\.fortnox\.se$/', $host) === 1 ? $host : 'apps5.fortnox.se';
}

function af_ordrar_fortnox_order_url(array $row): string
{
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    $app = af_ordrar_fortnox_app_id($row['company'] ?? null);
    if ($no === '' || $app === '') {
        return '';
    }
    return 'https://' . af_ordrar_fortnox_app_host($row['company'] ?? null) . '/app/' . $app . '/order/order/' . rawurlencode($no);
}

function af_ordrar_fortnox_account(?string $company): string
{
    $company = flow_normalize_company($company) ?? flow_company_fallback();
    $mapped = trim((string) (af_fortnox_account_map()[$company]['account'] ?? ''));
    if ($mapped !== '') {
        return $mapped;
    }
    // shortcut: kontonycklarna i tokenraden heter fortfarande Hq/Branch, byt när tokenraden får neutrala nycklar.
    return $company === 'branch' ? 'Branch' : 'Hq';
}

function af_ordrar_fortnox_price(array $row): int
{
    $kind = af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? '') ?? '';
    if ($kind === 'laddbox' || $kind === 'batteri') {
        $pris = (int) ($row['pris'] ?? 0);
        if ($pris > 0) {
            return $pris;
        }
        return (int) ($row['kundpris'] ?? 0);
    }
    return (int) ($row['kundpris'] ?? 0);
}

/**
 * Kundnamn, e-post, telefon, adress och ägare från kontakten.
 * Flaggan av lämnar raden. Ifylld ägarslot vinner. Tom slot fylls från orderns ägare
 * på den här kopian. Kontakten skrivs inte. Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function af_ordrar_fortnox_forget_contact(array $row): void
{
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '') {
        return;
    }
    // Läser personnumret. Registret är redan laddat; bara den här kontaktens visning glöms.
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id]);
    }
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'])) {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id]);
    }
    if (function_exists('flow_contacts_sole_booking_order_cache_forget')) {
        flow_contacts_sole_booking_order_cache_forget($id);
    }
}

function af_ordrar_fortnox_customer_row(array $row): array
{
    if (function_exists('flow_snapshots_should_freeze') && flow_snapshots_should_freeze($row, 'invoice')) {
        return flow_snapshots_frozen_party($row, 'invoice');
    }
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole() || !function_exists('flow_contacts_sole_recipient_apply')) {
        return $row;
    }
    af_ordrar_fortnox_forget_contact($row);
    $out = flow_contacts_sole_recipient_apply($row);
    $contact = function_exists('flow_contacts_sole_recipient_contact')
        ? flow_contacts_sole_recipient_contact($row)
        : null;
    $slots = is_array($contact) ? af_ordrar_fortnox_contact_slot_pnrs($contact) : [];
    $owners = isset($out['owners']) && is_array($out['owners']) ? $out['owners'] : [];
    if ($slots !== []) {
        foreach ($owners as $i => $owner) {
            if (!is_array($owner)) {
                continue;
            }
            if (($slots[$i] ?? '') !== '') {
                $owners[$i]['personnummer'] = $slots[$i];
            }
        }
        $out['owners'] = $owners;
    }
    $owners = isset($out['owners']) && is_array($out['owners']) ? $out['owners'] : [];
    $owners = af_ordrar_fortnox_fill_empty_owner_pnr($row, $owners);
    $out['owners'] = $owners;
    $huvud = trim((string) ($out['huvudsokande'] ?? ''));
    if (function_exists('flow_contacts_sole_recipient_med_owners')) {
        $out['medsokande'] = af_ordrar_fortnox_fill_med_pnr(
            $row,
            flow_contacts_sole_recipient_med_owners($owners, $huvud)
        );
    }
    $out['personnummer'] = (af_ordrar_sibling('ordrar_canonical_personnummer') !== null)
        ? af_ordrar_sibling_call('ordrar_canonical_personnummer', $row)
        : '';

    return $out;
}

/**
 * Tom ägarslot på Fortnox-kopian tar orderns ägare, högst två.
 * Ifylld slot lämnas. Kontakten skrivs inte. Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $order
 * @param list<array<string, mixed>> $owners
 * @return list<array<string, mixed>>
 */
function af_ordrar_fortnox_fill_empty_owner_pnr(array $order, array $owners): array
{
    $people = (af_ordrar_sibling('ordrar_sync_lm_people') !== null) ? af_ordrar_sibling_call('ordrar_sync_lm_people', $order) : [];
    $used = [];
    foreach ($owners as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        if (trim((string) ($owner['personnummer'] ?? '')) !== '') {
            continue;
        }
        $hit = null;
        foreach ($people as $pi => $person) {
            if (isset($used[$pi]) || !is_array($person)) {
                continue;
            }
            if (trim((string) ($person['personnummer'] ?? '')) === '') {
                continue;
            }
            if ((af_ordrar_sibling('ordrar_person_matches') !== null) && af_ordrar_sibling_call('ordrar_person_matches', $owner, $person)) {
                $hit = $pi;
                break;
            }
        }
        if ($hit === null && isset($people[$i]) && !isset($used[$i]) && is_array($people[$i]) && trim((string) ($people[$i]['personnummer'] ?? '')) !== '') {
            $hit = $i;
        }
        if ($hit === null) {
            continue;
        }
        $raw = (string) ($people[$hit]['personnummer'] ?? '');
        $pnr = function_exists('flow_contacts_sole_pnr_text')
            ? flow_contacts_sole_pnr_text($raw)
            : ((af_ordrar_sibling('ordrar_format_pnr') !== null) ? af_ordrar_sibling_call('ordrar_format_pnr', $raw) : trim($raw));
        if ($pnr === '') {
            continue;
        }
        $owners[$i]['personnummer'] = $pnr;
        $used[$hit] = true;
    }

    return $owners;
}

/**
 * Medsökande utan nummer tar orderns andra ägare. Kontakten skrivs inte.
 *
 * @param array<string, mixed> $order
 * @param list<array<string, mixed>> $med
 * @return list<array<string, mixed>>
 */
function af_ordrar_fortnox_fill_med_pnr(array $order, array $med): array
{
    $people = (af_ordrar_sibling('ordrar_sync_lm_people') !== null) ? af_ordrar_sibling_call('ordrar_sync_lm_people', $order) : [];
    $second = is_array($people[1] ?? null) ? $people[1] : null;
    $secondPnr = is_array($second) ? trim((string) ($second['personnummer'] ?? '')) : '';
    if ($med === [] && $secondPnr !== '') {
        $name = trim((string) ($second['name'] ?? ''));
        if ($name !== '') {
            $med[] = ['name' => $name, 'personnummer' => ''];
        }
    }
    foreach ($med as $i => $person) {
        if (!is_array($person) || trim((string) ($person['personnummer'] ?? '')) !== '') {
            continue;
        }
        $raw = '';
        foreach ($people as $candidate) {
            if (!is_array($candidate) || trim((string) ($candidate['personnummer'] ?? '')) === '') {
                continue;
            }
            if ((af_ordrar_sibling('ordrar_person_matches') !== null) && af_ordrar_sibling_call('ordrar_person_matches', $person, $candidate)) {
                $raw = (string) $candidate['personnummer'];
                break;
            }
        }
        if ($raw === '' && $i === 0 && $secondPnr !== '') {
            $raw = $secondPnr;
        }
        if ($raw === '') {
            continue;
        }
        $pnr = function_exists('flow_contacts_sole_pnr_text')
            ? flow_contacts_sole_pnr_text($raw)
            : ((af_ordrar_sibling('ordrar_format_pnr') !== null) ? af_ordrar_sibling_call('ordrar_format_pnr', $raw) : trim($raw));
        if ($pnr === '') {
            continue;
        }
        $med[$i]['personnummer'] = $pnr;
    }

    return $med;
}

/**
 * Personnummer på kontaktens ägare, i samma ordning som utgående ägarlista.
 * Tom slot förblir tom. Orderns nummer tas inte med. Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $contact
 * @return list<string>
 */
function af_ordrar_fortnox_contact_slot_pnrs(array $contact): array
{
    $raw = $contact['owners'] ?? null;
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        $email = trim((string) ($owner['email'] ?? ''));
        $phone = trim((string) ($owner['phone'] ?? ''));
        $pnr = function_exists('flow_contacts_sole_pnr_text')
            ? flow_contacts_sole_pnr_text((string) ($owner['personnummer'] ?? ''))
            : trim((string) ($owner['personnummer'] ?? ''));
        if ($name === '' && $email === '' && $phone === '' && $pnr === '') {
            continue;
        }
        $out[] = $pnr;
    }

    return $out;
}

/**
 * Tar bort personnummer från en Fortnox-kopia så orderns nummer inte följer med.
 * Kontakten skrivs inte. Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function af_ordrar_fortnox_clear_personnummer(array $row): array
{
    $row['personnummer'] = '';
    foreach (['owners', 'medsokande'] as $key) {
        if (!isset($row[$key]) || !is_array($row[$key])) {
            continue;
        }
        foreach ($row[$key] as $i => $owner) {
            if (is_array($owner)) {
                $row[$key][$i]['personnummer'] = '';
            }
        }
    }

    return $row;
}

/**
 * Finns en kontakt att läsa personnummer från.
 *
 * @param array<string, mixed> $row
 */
function af_ordrar_fortnox_has_recipient(array $row): bool
{
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole()) {
        return false;
    }
    if (!function_exists('flow_contacts_sole_recipient_contact')) {
        return false;
    }

    return is_array(flow_contacts_sole_recipient_contact($row));
}

/**
 * Nummer som Fortnox-anropet får skicka.
 * Ägarsloten på kontakten vinner. En tom slot faller tillbaka på orderns ägare.
 * Saknas kontakten används orderns eget nummer, så Bekräfta utan kontakt fortfarande kan skapa ordern.
 * Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $row
 */
function af_ordrar_fortnox_submit_personnummer(array $row): string
{
    if (function_exists('flow_snapshots_should_freeze') && flow_snapshots_should_freeze($row, 'invoice')) {
        return flow_snapshots_row_pnr($row);
    }
    af_ordrar_fortnox_forget_contact($row);
    if (af_ordrar_fortnox_has_recipient($row) && function_exists('flow_contacts_sole_recipient_contact')) {
        $contact = flow_contacts_sole_recipient_contact($row);
        if (is_array($contact) && function_exists('flow_contacts_sole_contact_person_pnr')) {
            $fromPerson = flow_contacts_sole_contact_person_pnr($contact);
            if ($fromPerson !== '') {
                return (af_ordrar_sibling('ordrar_format_pnr') !== null) ? af_ordrar_sibling_call('ordrar_format_pnr', $fromPerson) : $fromPerson;
            }
        }
    }
    $canonical = (af_ordrar_sibling('ordrar_canonical_personnummer') !== null)
        ? af_ordrar_sibling_call('ordrar_canonical_personnummer', $row)
        : '';
    if ($canonical !== '') {
        return $canonical;
    }
    if (af_ordrar_fortnox_has_recipient($row)) {
        return '';
    }
    if (function_exists('flow_contacts_strict') && flow_contacts_strict()) {
        return '';
    }
    $raw = trim((string) ($row['personnummer'] ?? ''));
    if ($raw === '') {
        return '';
    }

    return (af_ordrar_sibling('ordrar_format_pnr') !== null) ? af_ordrar_sibling_call('ordrar_format_pnr', $raw) : $raw;
}

/**
 * Om kunden har en blockerande identitetskontroll för Fortnox-steget (delen 'fortnox_identity' med en Closure under
 * 'blocking_gaps'). Då hoppar kärnan inte över skrivningen tyst, se af_ordrar_fortnox_identity_gap().
 */
function af_ordrar_fortnox_identity_blocks(): bool
{
    $part = af_ordrar_part('fortnox_identity', []);

    return is_array($part) && ($part['blocking_gaps'] ?? null) instanceof \Closure;
}

/**
 * Kundens blockerande identitetsbrister för Fortnox-steget, t.ex. 'personnummer'. Utan blockerande kund (se
 * af_ordrar_fortnox_identity_blocks()) är resultatet alltid []. Closuren ansvarar själv för eventuell
 * Lantmäteriet-komplettering och ska inte ändra $row. Ger Closuren inte en array är det fail-closed: ['identitet'],
 * så Fortnox-steget stoppas i stället för att passera.
 *
 * @return list<string>
 */
function af_ordrar_fortnox_identity_blocking(array $row): array
{
    if (!af_ordrar_fortnox_identity_blocks()) {
        return [];
    }
    $part = af_ordrar_part('fortnox_identity', []);
    $gaps = ($part['blocking_gaps'])($row);
    if (!is_array($gaps)) {
        return ['identitet'];
    }

    return array_values(array_map(static fn (mixed $gap): string => (string) $gap, $gaps));
}

/**
 * Det som saknas för att Fortnox-steget ska få köras: först kundens blockerande identitetsbrister (delen
 * fortnox_identity, tom för kärnans standard), sedan produkt och pris. Kärnans standard kräver ingen identitet;
 * fattas den hoppar Fortnox-skrivningen över, se af_ordrar_fortnox_identity_gap.
 *
 * @return list<string>
 */
function af_ordrar_fortnox_missing(array $row): array
{
    $missing = af_ordrar_fortnox_identity_blocking($row);
    $kind = af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? '');
    if ($kind === null) {
        $missing[] = 'produkt';
    } elseif ($kind === 'laddbox' && af_ordrar_fortnox_price($row) <= 0) {
        $missing[] = 'pris';
    } elseif (($kind === 'batteri' || $kind === 'sol') && af_ordrar_fortnox_price($row) <= 0) {
        $missing[] = 'kundpris';
    }
    return $missing;
}

/**
 * Uppgifter Fortnox-API:et behöver för kund och grön teknik: huvudsökande, personnummer, fastighetsbeteckning och
 * medsökandes personnummer. Fattas något hoppar af_ordrar_create_fortnox över skrivningen utan fel
 * (ingen kund, order eller skattereduktion skapas), i stället för att stoppa flödet. Sparad data används som den är.
 * $lookup hämtar saknade uppgifter från Lantmäteriet-uppslaget i minnet, som förut.
 * En kund med blockerande identitetskontroll (delen fortnox_identity, se af_ordrar_fortnox_identity_blocks()) har inget
 * tyst hoppa över här: då ger funktionen []. Brister stoppar i stället Fortnox-steget via af_ordrar_fortnox_missing().
 *
 * @return list<string>
 */
function af_ordrar_fortnox_identity_gap(array $row, bool $lookup = true): array
{
    if (af_ordrar_fortnox_identity_blocks()) {
        return [];
    }
    if ($lookup && af_ordrar_sibling_call('ordrar_identity_missing', $row) !== []) {
        $row = af_ordrar_sibling_call('ordrar_backfill_lookup', $row, null, false);
    }
    $submitPnr = af_ordrar_fortnox_submit_personnummer($row);
    $unlinked = !af_ordrar_fortnox_has_recipient($row);
    $rawMed = $unlinked ? ($row['medsokande'] ?? []) : null;
    $row = af_ordrar_fortnox_customer_row($row);
    if ($unlinked && is_array($rawMed)) {
        $row['medsokande'] = $rawMed;
    }
    $gap = [];
    if ($submitPnr === '') {
        $gap[] = 'personnummer';
    }
    if (trim((string) ($row['fastighetsbeteckning'] ?? '')) === '') {
        $gap[] = 'fastighetsbeteckning';
    }
    if (trim((string) ($row['huvudsokande'] ?? '')) === '') {
        $gap[] = 'huvudsökande';
    }
    // Medsökande finns både i medsokande och i owners; Fortnox-anropet kastar för båda om personnummer saknas.
    $huvud = trim((string) ($row['huvudsokande'] ?? ''));
    foreach ([$row['medsokande'] ?? [], $row['owners'] ?? []] as $list) {
        foreach (af_ordrar_sibling_call('ordrar_other_owners', af_ordrar_sibling_call('ordrar_people_list', $list, 8), $huvud) as $med) {
            if (trim((string) ($med['name'] ?? '')) !== '' && trim((string) ($med['personnummer'] ?? '')) === '') {
                $gap[] = 'personnummer för medsökande';
                break 2;
            }
        }
    }
    return $gap;
}

function af_ordrar_fortnox_warehouse_lock_text(string $raw): bool
{
    return preg_match('/klarmarker|warehouseready|2003125/iu', $raw) === 1;
}

/** Fortnox nekade ändringen (2003125). Numret ligger kvar. Ingen ny order. */
function af_ordrar_fortnox_warehouse_stop(string $number): string
{
    $number = trim($number);
    $which = $number !== '' ? ' ' . $number : '';

    return 'Fortnox-ordern' . $which . ' är låst i lagret. Den uppdaterades inte och ingen ny order skapades.';
}

/** «Uppdatera»-knappen: låst order. Pekar på alternativet Makulera och skapa ny order. */
function af_ordrar_fortnox_warehouse_stop_update(string $number): string
{
    $number = trim($number);
    $which = $number !== '' ? ' ' . $number : '';

    return 'Fortnox-ordern' . $which . ' är låst i lagret och kan inte ändras. Ordern ändrades inte. Vill du ändå ändra den: öppna «Ordern är låst i lagret?» under knappen och välj Makulera och skapa ny order.';
}

function af_ordrar_fortnox_sv(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return 'Fortnox kunde inte skapa ordern.';
    }
    if (preg_match('/makulerat dokument|cancelled document|document is cancelled/iu', $raw)) {
        return 'Fortnox-ordern är makulerad, en ny skapas.';
    }
    if (af_ordrar_fortnox_warehouse_lock_text($raw)) {
        return af_ordrar_fortnox_warehouse_stop('');
    }
    if (preg_match('/faktura genererad|2001242|värden som är låsta|varden som ar lasta/iu', $raw)) {
        return 'Fortnox-ordern är låst mot en faktura, en ny skapas.';
    }
    if (preg_match('/inaktiv|inte aktiv|inte var aktiv|kunden finns inte|not active|inactive|does not exist/i', $raw)) {
        return 'Fortnox-ordern kunde inte skapas.';
    }
    return $raw;
}

function af_ordrar_fortnox_fail(string $raw, string $fallback, string $orderNo = ''): never
{
    $raw = trim($raw);
    if ($raw !== '' && af_ordrar_fortnox_warehouse_lock_text($raw)) {
        throw new InvalidArgumentException(af_ordrar_fortnox_warehouse_stop($orderNo));
    }
    throw new InvalidArgumentException($raw !== '' ? af_ordrar_fortnox_sv($raw) : $fallback);
}

/**
 * Klassar Fortnox-svaret. cancelled, warehouse_ready, invoice_reference eller tom sträng.
 *
 * Fortnox Lager sätter DeliveryState reservation på en ny order. Det är inte
 * en låsning och läses inte här. WarehouseReady är det skrivskyddade fältet
 * för «Lagerhantering klar». Skapandet skickar DeliveredQuantity på varje rad
 * och ingen DeliveryState, så Fortnox kan sätta WarehouseReady direkt när
 * det levererade antalet täcker raden. Det är samma fält, inte Cancelled
 * och inte reservation. Spara uppdaterar ändå. Bara fel 2003125 stoppar,
 * och då utan att skapa en ny order. InvoiceReference "0" är ingen låsning.
 *
 * @param array<string,mixed> $order
 */
function af_ordrar_fortnox_order_lock_reason(array $order): string
{
    $body = isset($order['Order']) && is_array($order['Order']) ? $order['Order'] : $order;
    if (!function_exists('flow_fortnox_leveransdatum_truthy')) {
        require_once __DIR__ . '/../fortnox_leveransdatum.php';
    }
    if (flow_fortnox_leveransdatum_truthy($body['Cancelled'] ?? false)) {
        return 'cancelled';
    }
    if (flow_fortnox_leveransdatum_truthy($body['WarehouseReady'] ?? false)) {
        return 'warehouse_ready';
    }
    $ref = trim((string) ($body['InvoiceReference'] ?? ''));
    if ($ref !== '' && $ref !== '0') {
        return 'invoice_reference';
    }
    return '';
}

function af_ordrar_fortnox_lock_message(string $reason, string $number): string
{
    $number = trim($number);
    $which = $number !== '' ? ' ' . $number : '';
    return match ($reason) {
        'cancelled' => 'Fortnox-ordern' . $which . ' är makulerad, en ny skapas.',
        'warehouse_ready' => af_ordrar_fortnox_warehouse_stop($number),
        'invoice_reference' => 'Fortnox-ordern' . $which . ' är låst mot en faktura, en ny skapas.',
        default => 'Fortnox-ordern' . $which . ' är låst, en ny skapas.',
    };
}

function af_fortnox_order_audit_write(int $reminderId, string $fortnoxOrder, string $reason, string $message): void
{
    $pdo = $GLOBALS['_FLOW_FORTNOX_ORDER_AUDIT_PDO'] ?? null;
    if (!$pdo instanceof PDO && (af_ordrar_sibling('purchase_sql_pdo') !== null)) {
        $pdo = af_ordrar_sibling_call('purchase_sql_pdo');
    }
    if (!$pdo instanceof PDO) {
        return;
    }
    if (!function_exists('flow_ensure_fortnox_order_audit')) {
        require_once __DIR__ . '/../db.php';
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_fortnox_order_audit($pdo, $driver);
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    af_ordrar_sibling_call('order_repository')->insertFortnoxAudit($pdo, $at, $reminderId, $fortnoxOrder, $reason, $message);
}

/**
 * Släpper en makulerad Fortnox-order bara när anropet är uttryckligt.
 * Spara, create_fortnox och export utan force_new anropar den inte.
 * WarehouseReady och InvoiceReference rensar aldrig fortnox_order.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_release_locked(array $row, bool $explicit = false): array
{
    if (!$explicit || af_ordrar_fortnox_attach_locked($row)) {
        return $row;
    }
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($no === '' || $id <= 0) {
        return $row;
    }
    try {
        $live = af_ordrar_fortnox_fetch_order($row);
    } catch (Throwable) {
        return $row;
    }
    $reason = af_ordrar_fortnox_order_lock_reason($live);
    if ($reason !== 'cancelled') {
        return $row;
    }
    $message = af_ordrar_fortnox_lock_message($reason, $no);
    $saved = (af_ordrar_sibling('purchase_patch') !== null)
        ? af_ordrar_sibling_call('purchase_patch', $id, static function (array $fresh) use ($no, $message, $reason): array {
            if (trim((string) ($fresh['fortnox_order'] ?? '')) !== $no) {
                return $fresh;
            }
            if (af_ordrar_sibling('ordrar_activity_append') !== null) {
                $fresh = af_ordrar_sibling_call('ordrar_activity_append', $fresh, $message, '', 'fortnox-order-locked:' . $reason . ':' . $no, false);
            }
            $fresh['fortnox_order'] = '';
            $storedRows = is_array($fresh['fortnox_order_rows'] ?? null) ? $fresh['fortnox_order_rows'] : [];
            $fresh['fortnox_order_rows'] = af_ordrar_fortnox_forget_row_ids($storedRows);
            return $fresh;
        })
        : null;
    if (!is_array($saved) || trim((string) ($saved['fortnox_order'] ?? '')) !== '') {
        return $row;
    }
    af_fortnox_order_audit_write($id, $no, $reason, $message);
    return $saved;
}

/** Uttrycklig åtgärd: släpp bara en makulerad Fortnox-order. */
function af_ordrar_fortnox_release_cancelled(array $row): array
{
    return af_ordrar_fortnox_release_locked($row, true);
}

function af_ordrar_fortnox_owner_key(string $name, string $pnr): string
{
    $fold = function_exists('mb_strtolower') ? mb_strtolower(trim($name), 'UTF-8') : strtolower(trim($name));
    $digits = preg_replace('/\D+/', '', $pnr) ?? '';
    if (strlen($digits) === 12) {
        $digits = substr($digits, 2);
    }
    return $digits . '|' . $fold;
}

function af_ordrar_fortnox_owners(array $row, ?string $knownPnr = null): array
{
    $submitPnr = $knownPnr !== null
        ? flow_pnr_normalize($knownPnr)
        : flow_pnr_normalize(af_ordrar_fortnox_submit_personnummer($row));
    $unlinked = !af_ordrar_fortnox_has_recipient($row);
    $rawMed = $unlinked && isset($row['medsokande']) ? $row['medsokande'] : null;
    $rawOwners = $unlinked && isset($row['owners']) ? $row['owners'] : null;
    $orderRow = $row;
    $row = af_ordrar_fortnox_customer_row($row);
    if ($unlinked) {
        if (is_array($rawMed)) {
            $row['medsokande'] = $rawMed;
        }
        if (is_array($rawOwners)) {
            $row['owners'] = $rawOwners;
        }
    } else {
        // Kontaktens ägarlista ersätter orderns. Personer som bara finns på ordern (t.ex. en medsökande
        // när kontakten bara har huvudsökanden) läggs till efter kontaktens ägare så ingen tappas.
        // Sker före owners_removed-filtret nedan, så en borttagen ägare aldrig kommer tillbaka.
        // Gäller även när fakturakopian är fryst: den togs vid första skapandet och kan ha färre ägare än ordern nu.
        $present = [];
        $huvudNow = trim((string) ($row['huvudsokande'] ?? ''));
        $huvudNowPnr = flow_pnr_normalize(af_ordrar_sibling_call('ordrar_canonical_personnummer', $row));
        if ($huvudNow !== '' || $huvudNowPnr !== '') {
            $present[] = ['name' => $huvudNow, 'personnummer' => $huvudNowPnr];
        }
        foreach (['owners', 'medsokande'] as $listKey) {
            foreach (af_ordrar_sibling_call('ordrar_people_list', $row[$listKey] ?? [], 8) as $have) {
                $present[] = $have;
            }
        }
        // Kontaktens ägarslotar ersätter orderns personer på samma plats (slot 1 ersätter orderns huvudsökande,
        // slot 2 orderns nästa person osv.). Bara orderns personer bortom kontaktens slotar och som inte redan
        // finns (personnummer eller namn) läggs till. Orderns egen huvudsökande är aldrig en ny person.
        $dedupe = static function (array $people): array {
            $out = [];
            foreach ($people as $person) {
                $dup = false;
                foreach ($out as $other) {
                    if (af_ordrar_sibling_call('ordrar_person_matches', $other, $person)) {
                        $dup = true;
                        break;
                    }
                }
                if (!$dup) {
                    $out[] = $person;
                }
            }

            return $out;
        };
        $orderHuvud = [
            'name' => trim((string) ($orderRow['huvudsokande'] ?? $orderRow['name'] ?? '')),
            'personnummer' => trim((string) ($orderRow['personnummer'] ?? '')),
        ];
        $orderPeople = af_ordrar_sibling_call('ordrar_sync_lm_people', $orderRow);
        $added = [];
        $harHuvud = $orderHuvud['name'] !== '' || $orderHuvud['personnummer'] !== '';
        $orderList = $dedupe(array_merge(
            $harHuvud ? [$orderHuvud] : [],
            af_ordrar_sibling_call('ordrar_people_list', $orderRow['owners'] ?? [], 4),
            af_ordrar_sibling_call('ordrar_people_list', $orderRow['medsokande'] ?? [], 4)
        ));
        $slots = count($dedupe(af_ordrar_sibling_call('ordrar_people_list', $row['owners'] ?? [], 8)));
        // Högst fyra personer totalt.
        $room = 4 - count($dedupe($present));
        foreach ($orderList as $index => $person) {
            if (count($added) >= $room) {
                break;
            }
            if ($index < $slots) {
                continue;
            }
            $known = false;
            foreach (array_merge($present, $added) as $have) {
                if (af_ordrar_sibling_call('ordrar_person_matches', $have, $person)) {
                    $known = true;
                    break;
                }
            }
            if ($known || ($harHuvud && af_ordrar_sibling_call('ordrar_person_matches', $orderHuvud, $person))) {
                continue;
            }
            if (trim((string) ($person['personnummer'] ?? '')) === '') {
                foreach ($orderPeople as $candidate) {
                    if (is_array($candidate) && trim((string) ($candidate['personnummer'] ?? '')) !== ''
                        && af_ordrar_sibling_call('ordrar_person_matches', $person, $candidate)) {
                        $person['personnummer'] = (string) $candidate['personnummer'];
                        break;
                    }
                }
            }
            if (trim((string) ($person['personnummer'] ?? '')) === '') {
                // Orderspecifik person utan personnummer även efter ifyllnaden hoppas över, så Fortnox-sändningen inte stoppas.
                continue;
            }
            $added[] = ['name' => (string) ($person['name'] ?? ''), 'personnummer' => (string) $person['personnummer']];
        }
        if ($added !== []) {
            foreach (['owners', 'medsokande'] as $listKey) {
                $list = is_array($row[$listKey] ?? null) ? array_values($row[$listKey]) : [];
                foreach ($added as $person) {
                    $list[] = $person;
                }
                $row[$listKey] = $list;
            }
        }
    }
    $huvud = trim((string) ($row['huvudsokande'] ?? ''));
    $people = [];
    // Raderade ägare (owners_removed) skickas aldrig till Fortnox. Samma regler som filtret i ordrar.php:
    // personnummer (sista 10 siffror) när båda har ett, annars namn; orderns huvudsökande tas aldrig bort.
    $removedList = is_array($row['owners_removed'] ?? null) ? $row['owners_removed'] : [];
    if ($removedList !== []) {
        $digits = static function (mixed $raw): string {
            $d = preg_replace('/\D+/', '', (string) $raw) ?? '';

            return strlen($d) >= 10 ? substr($d, -10) : '';
        };
        $fold = static function (mixed $raw): string {
            $n = preg_replace('/\s+/u', ' ', trim((string) $raw)) ?? '';

            return function_exists('mb_strtolower') ? mb_strtolower($n, 'UTF-8') : strtolower($n);
        };
        $matches = static function (array $person, array $gone) use ($digits, $fold): bool {
            $pnr = $digits($person['personnummer'] ?? $person['pnr'] ?? '');
            $gonePnr = $digits($gone['pnr'] ?? '');
            if ($pnr !== '' && $gonePnr !== '') {
                return $pnr === $gonePnr;
            }
            $name = $fold($person['name'] ?? $person['namn'] ?? '');

            return $name !== '' && $name === $fold($gone['name'] ?? '');
        };
        $huvudGone = ['name' => $row['huvudsokande'] ?? $row['name'] ?? '', 'pnr' => $row['personnummer'] ?? ''];
        foreach (['medsokande', 'owners'] as $listKey) {
            if (!is_array($row[$listKey] ?? null)) {
                continue;
            }
            $kept = [];
            foreach ($row[$listKey] as $k => $person) {
                $gone = false;
                if (is_array($person) && !$matches($person, $huvudGone)) {
                    foreach ($removedList as $entry) {
                        if (is_array($entry) && $matches($person, $entry)) {
                            $gone = true;
                            break;
                        }
                    }
                }
                if (!$gone) {
                    $kept[$k] = $person;
                }
            }
            $row[$listKey] = array_is_list($row[$listKey]) ? array_values($kept) : $kept;
        }
    }
    $huvudPnr = flow_pnr_normalize(af_ordrar_sibling_call('ordrar_canonical_personnummer', $row));
    if ($huvudPnr === '' && $submitPnr !== '') {
        $huvudPnr = $submitPnr;
    }
    if ($huvudPnr !== '') {
        // Namn och personnummer ska höra ihop: tillhör numret en LM-ägare används den ägarens namn.
        $huvudDigits = preg_replace('/\D+/', '', $huvudPnr) ?? '';
        $tail = strlen($huvudDigits) >= 10 ? substr($huvudDigits, -10) : '';
        $lmPeople = af_ordrar_sibling('ordrar_sync_lm_people') !== null ? af_ordrar_sibling_call('ordrar_sync_lm_people', $row) : [];
        if ($tail !== '' && is_array($lmPeople)) {
            foreach ($lmPeople as $lm) {
                if (!is_array($lm)) {
                    continue;
                }
                $lmDigits = preg_replace('/\D+/', '', (string) ($lm['personnummer'] ?? '')) ?? '';
                $lmName = trim((string) ($lm['name'] ?? ''));
                if (strlen($lmDigits) >= 10 && substr($lmDigits, -10) === $tail && $lmName !== '') {
                    $huvud = $lmName;
                    break;
                }
            }
        }
    }
    if ($huvud !== '' || $huvudPnr !== '') {
        $people[] = ['name' => $huvud, 'personnummer' => $huvudPnr, 'role' => 'huvudsökande'];
    }
    foreach (af_ordrar_sibling_call('ordrar_other_owners', af_ordrar_sibling_call('ordrar_people_list', $row['medsokande'] ?? []), $huvud) as $med) {
        $people[] = [
            'name' => trim((string) ($med['name'] ?? '')),
            'personnummer' => flow_pnr_normalize(trim((string) ($med['personnummer'] ?? ''))),
            'role' => 'medsökande',
        ];
    }
    foreach (af_ordrar_sibling_call('ordrar_other_owners', af_ordrar_sibling_call('ordrar_people_list', $row['owners'] ?? [], 4), $huvud) as $owner) {
        $people[] = [
            'name' => trim((string) ($owner['name'] ?? '')),
            'personnummer' => flow_pnr_normalize(trim((string) ($owner['personnummer'] ?? ''))),
            'role' => 'medsökande',
        ];
    }
    $out = [];
    $seen = [];
    foreach ($people as $person) {
        $name = trim((string) ($person['name'] ?? ''));
        $pnr = trim((string) ($person['personnummer'] ?? ''));
        if ($name === '' && $pnr === '') {
            continue;
        }
        $role = trim((string) ($person['role'] ?? 'medsökande'));
        if ($pnr === '') {
            $label = $name !== '' ? $role . ' (' . $name . ')' : $role;
            throw new InvalidArgumentException('Personnummer saknas för ' . $label . '.');
        }
        if ($name === '') {
            throw new InvalidArgumentException('Namn saknas för ' . $role . '.');
        }
        $key = af_ordrar_fortnox_owner_key($name, $pnr);
        // Samma personnummer är samma person även om namnet stavas olika.
        $pnrKey = explode('|', $key, 2)[0];
        if (isset($seen[$key]) || ($pnrKey !== '' && isset($seen['pnr:' . $pnrKey]))) {
            continue;
        }
        $seen[$key] = true;
        if ($pnrKey !== '') {
            $seen['pnr:' . $pnrKey] = true;
        }
        $out[] = ['name' => $name, 'personnummer' => $pnr];
    }
    return $out;
}

/**
 * Markerad regionplatshållare skickas inte som adress till Fortnox.
 *
 * @param array<string, mixed> $row
 * @return array{address:string,gata:string,postnr:string,ort:string}
 */
function af_ordrar_fortnox_address_fields(array $row): array
{
    $fields = [
        'address' => trim((string) ($row['huvudsokande_address'] ?? $row['address'] ?? '')),
        'gata' => trim((string) ($row['gata'] ?? '')),
        'postnr' => trim((string) ($row['postnr'] ?? $row['postnummer'] ?? '')),
        'ort' => trim((string) ($row['ort'] ?? '')),
    ];
    $placeholder = (af_ordrar_sibling('ordrar_row_is_region_placeholder') !== null) && af_ordrar_sibling_call('ordrar_row_is_region_placeholder', $row);
    if (!$placeholder && function_exists('flow_kontakt_region_export_place')) {
        $place = flow_kontakt_region_export_place($fields['postnr'], $fields['ort'], $fields['gata'], $row, false);
        $placeholder = $place['placeholder'];
        if (!$placeholder && $fields['address'] !== '' && function_exists('flow_kontakt_query_region_placeholder')) {
            $placeholder = flow_kontakt_query_region_placeholder($fields['address'], $row) !== '';
        }
    }
    if (!$placeholder) {
        return $fields;
    }

    return ['address' => '', 'gata' => '', 'postnr' => '', 'ort' => ''];
}

function af_ordrar_fortnox_payload(array $row): array
{
    if (!class_exists('FortnoxAPI')) {
        $apiFile = FLOW_ROOT . '/src/fortnox.php';
        if (is_file($apiFile)) {
            require_once $apiFile;
        }
    }
    $pnr = flow_pnr_normalize(af_ordrar_fortnox_submit_personnummer($row));
    $owners = af_ordrar_fortnox_owners($row, $pnr);
    $row = af_ordrar_fortnox_customer_row($row);
    $huvud = trim((string) ($row['huvudsokande'] ?? ''));
    $fast = trim((string) ($row['fastighetsbeteckning'] ?? ''));
    if ($fast === '') {
        throw new InvalidArgumentException('Fastighetsbeteckning saknas.');
    }
    $med = [];
    foreach ($owners as $owner) {
        if (af_ordrar_sibling_call('ordrar_same_person', $huvud, (string) ($owner['name'] ?? ''))) {
            continue;
        }
        $med[] = $owner;
    }
    return [
        'company' => trim((string) ($row['company'] ?? '')),
        'kind' => af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? ''),
        'name' => $huvud,
        'personnummer' => $pnr,
        'email' => trim((string) ($row['email'] ?? '')),
        'phone' => trim((string) ($row['phone'] ?? '')),
        'fastighetsbeteckning' => $fast,
        'price' => af_ordrar_fortnox_price($row),
        'kundpris' => af_ordrar_fortnox_price($row),
        'install_what' => trim((string) ($row['install_what'] ?? '')),
        'kwh' => trim((string) ($row['kwh'] ?? '')),
        'vaxelriktare' => trim((string) ($row['vaxelriktare'] ?? '')),
        'inkop_lines' => is_array($row['inkop_lines'] ?? null) ? $row['inkop_lines'] : [],
        'kalkyl' => is_array($row['kalkyl'] ?? null) ? $row['kalkyl'] : [],
        'fortnox_order' => trim((string) ($row['fortnox_order'] ?? '')),
        'fortnox_customer' => trim((string) ($row['fortnox_customer'] ?? '')),
        'delivery_date' => (af_ordrar_sibling('install_start') !== null) ? af_ordrar_sibling_call('install_start', $row) : '',
        'address' => FortnoxAPI::collectAddress(af_ordrar_fortnox_address_fields($row)),
        'owners' => $owners,
        'medsokande' => $med,
        'agare' => $med,
    ];
}

function af_ordrar_fortnox_require_designation(array $result): void
{
    $err = trim((string) ($result['taxReductionError'] ?? ''));
    if ($err !== '') {
        throw new InvalidArgumentException($err);
    }
}

function af_ordrar_push_fortnox(array $row): array
{
    if (af_ordrar_fortnox_attach_locked($row)) {
        throw new InvalidArgumentException(af_ordrar_fortnox_attach_error());
    }
    if (function_exists('flow_contacts_strict_block')) {
        $block = flow_contacts_strict_block($row, 'fortnox');
        if ($block !== '') {
            throw new InvalidArgumentException($block);
        }
    }
    $apiFile = FLOW_ROOT . '/src/fortnox.php';
    if (!is_file($apiFile)) {
        $apiFile = FLOW_ROOT . '/rot/fortnox.php';
    }
    $configFile = flow_fortnox_config_path();
    if (!is_file($apiFile) || !is_file($configFile) || !flow_fortnox_tokens_configured()) {
        throw new InvalidArgumentException('Fortnox är inte kopplad på servern.');
    }
    require_once $apiFile;
    $payload = af_ordrar_fortnox_payload($row);
    $account = af_ordrar_fortnox_account($row['company'] ?? null);
    try {
        $api = new FortnoxAPI($account);
        $existing = trim((string) ($row['fortnox_order'] ?? ''));
        if ($existing === '') {
            $existing = af_ordrar_fortnox_find_external_order($row);
        }
        if (isset($GLOBALS['_FLOW_ORDRAR_FORTNOX_PUSH_LOG']) && is_array($GLOBALS['_FLOW_ORDRAR_FORTNOX_PUSH_LOG'])) {
            $GLOBALS['_FLOW_ORDRAR_FORTNOX_PUSH_LOG'][] = $existing !== '' ? 'update' : 'create';
        }
        if ($existing !== '') {
            $result = $api->updateKopOrder($existing, $payload);
        } else {
            $result = $api->createKopOrder($payload);
        }
    } catch (InvalidArgumentException $e) {
        throw $e;
    } catch (Throwable $e) {
        $raw = $e->getMessage();
        if ($existing !== '' && af_ordrar_fortnox_warehouse_lock_text($raw)) {
            throw new InvalidArgumentException(af_ordrar_fortnox_warehouse_stop($existing));
        }
        throw new InvalidArgumentException(af_ordrar_fortnox_sv($raw));
    }
    if (trim((string) ($row['fortnox_order'] ?? '')) !== '') {
        af_ordrar_fortnox_require_designation($result);
    }
    return $result;
}

/**
 * Fortnox-felet som visas i det administrativa flödet. Ett gammalt «Saknas för Fortnox-order: personnummer …»
 * (sparat innan Fastighet & ägare togs bort) och ett personnummerfel som inte längre stämmer visas inte.
 * Görs vid visning, ingenting skrivs till databasen.
 */
function af_ordrar_admin_fortnox_error(array $row): string
{
    $err = trim((string) ($row['fortnox_error'] ?? ''));
    if ($err === '' || str_starts_with($err, 'Saknas för Fortnox-order')) {
        return '';
    }
    if (af_ordrar_fortnox_pnr_gap($err) && af_ordrar_fortnox_missing($row) === []) {
        return '';
    }
    // Sparat «Kontakten saknar …» visas inte när kontaktkontrollen nu går igenom (KOM-183).
    $low = function_exists('mb_strtolower') ? mb_strtolower($err, 'UTF-8') : strtolower($err);
    if (str_contains($low, 'kontakten saknar') && function_exists('flow_contacts_strict_block') && flow_contacts_strict_block($row, 'fortnox') === '') {
        return '';
    }
    return $err;
}

function af_ordrar_fortnox_pnr_gap(string $error): bool
{
    $error = function_exists('mb_strtolower') ? mb_strtolower($error, 'UTF-8') : strtolower($error);
    return str_contains($error, 'personnummer')
        && (str_contains($error, 'kontakt') || str_contains($error, 'saknas'));
}

/** Länk till kontaktens personnummer och en omförsöksknapp. Själva numret skrivs inte ut. */
function af_ordrar_fortnox_pnr_next_html(array $row, int $openId): string
{
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    $href = '';
    if ($contactId !== '' && function_exists('flow_kontakt_page_url')) {
        $href = flow_kontakt_page_url($contactId);
        if ($href !== '') {
            $href .= '#owner_pnr_1';
        }
    }
    $company = function_exists('flow_normalize_company') ? (flow_normalize_company($row['company'] ?? null) ?? '') : '';
    $action = (af_ordrar_sibling('order_url') !== null)
        ? af_ordrar_sibling_call('order_url', array_filter(['co' => $company, 'id' => $openId]))
        : '';
    $link = $href !== ''
        ? '<a href="' . e($href) . '">Lägg in personnummer på kontakten</a>'
        : '';
    $form = '<form method="post" action="' . e($action) . '">'
        . (function_exists('flow_csrf_field') ? flow_csrf_field() : '')
        . '<input type="hidden" name="action" value="ordrar.fortnox_retry">'
        . '<input type="hidden" name="id" value="' . (int) $openId . '">'
        . '<button type="submit">Försök igen</button>'
        . '</form>';

    return '<div class="ordrar-fortnox-pnr-next">' . $link . $form . '</div>';
}

function af_ordrar_fortnox_retry(array $input): array
{
    $id = (int) ($input['id'] ?? 0);
    if (af_ordrar_sibling('purchase_cache_forget') !== null) {
        af_ordrar_sibling_call('purchase_cache_forget');
    }
    $row = af_ordrar_sibling_call('order_require', $id);
    af_ordrar_fortnox_forget_contact($row);

    return af_ordrar_create_fortnox(['id' => $id]);
}

/**
 * «Uppdatera order i Fortnox». Skickar om orderns aktuella uppgifter (ägare,
 * fastighet, belopp) till SAMMA Fortnox-order. Samma väg som när ordern skapas
 * på nytt: af_ordrar_create_fortnox → updateKopOrder (PUT på samma nummer) →
 * ansökan per ägare. Ingen ny order skapas. Fakturerad, makulerad eller
 * lagerlåst order rörs inte. Ett samtidigt anrop för samma order avvisas.
 *
 * @param array<string,mixed> $input
 * @return array{ok:bool,message:string,row:array<string,mixed>|null,fortnox_order?:string,applicants?:int}
 */
function af_ordrar_fortnox_uppdatera(array $input): array
{
    $id = (int) ($input['id'] ?? 0);
    $fail = static function (string $message, ?array $row = null): array {
        $clean = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $message) : $message;

        return ['ok' => false, 'message' => is_string($clean) && trim($clean) !== '' ? $clean : 'Fortnox-ordern kunde inte uppdateras.', 'row' => $row];
    };
    if ($id <= 0) {
        return $fail('Ordern saknas.');
    }
    $lockFile = rtrim(sys_get_temp_dir(), '/\\') . '/flowstack_fx_uppdatera_' . md5((string) (defined('FLOW_ROOT') ? FLOW_ROOT : '') . '|' . $id) . '.lock';
    $handle = @fopen($lockFile, 'c');
    if ($handle === false) {
        return $fail('Uppdateringen kunde inte startas (låsfil kan inte öppnas).');
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);

        return $fail('Uppdateringen pågår redan.');
    }
    $row = null;
    $orderNo = '';
    try {
        if (af_ordrar_sibling('purchase_cache_forget') !== null) {
            af_ordrar_sibling_call('purchase_cache_forget');
        }
        $row = af_ordrar_sibling_call('order_require', $id);
        $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
        if ($orderNo === '') {
            return $fail('Ordern har ingen Fortnox-order att uppdatera.', $row);
        }
        if (af_ordrar_fortnox_attach_locked($row)) {
            return $fail(af_ordrar_fortnox_attach_error(), $row);
        }
        af_ordrar_fortnox_forget_contact($row);
        $liveOrder = af_ordrar_fortnox_fetch_order($row);
        $reason = af_ordrar_fortnox_order_lock_reason($liveOrder);
        $body = isset($liveOrder['Order']) && is_array($liveOrder['Order']) ? $liveOrder['Order'] : $liveOrder;
        $invoiceNo = af_ordrar_sibling_call('order_invoice_number', $row);
        if ($invoiceNo === '' && $reason === 'invoice_reference') {
            $invoiceNo = trim((string) ($body['InvoiceReference'] ?? ''));
        }
        if ($reason === 'invoice_reference' || $invoiceNo !== '') {
            $which = $invoiceNo !== '' ? ' (faktura ' . $invoiceNo . ')' : '';

            return $fail('Ordern är redan fakturerad' . $which . '. Ordern ändrades inte. Rätta via fakturan.', $row);
        }
        if ($reason === 'cancelled') {
            return $fail('Fortnox-ordern ' . $orderNo . ' är makulerad. Ordern ändrades inte.', $row);
        }
        if ($reason === 'warehouse_ready') {
            return $fail(af_ordrar_fortnox_warehouse_stop_update($orderNo), $row);
        }
        if (af_ordrar_fortnox_has_own_rows($row, $body)) {
            return $fail('Ordern har egna rader i Fortnox. Ändra ägare och rader med Spara i Fakturering så att raderna inte skrivs över. Ingenting ändrades.', $row);
        }
        unset($GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP']);
        $saved = af_ordrar_create_fortnox(['id' => $id]);
        $skippedGap = $GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP'] ?? null;
        unset($GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP']);
        if (is_array($skippedGap) && $skippedGap !== []) {
            return $fail('Kan inte uppdatera: saknas för Fortnox: ' . implode(', ', array_map('strval', $skippedGap)) . '. Ingenting skickades.', $row);
        }
        $savedNo = trim((string) ($saved['fortnox_order'] ?? ''));
        if ($savedNo !== $orderNo) {
            // Numret får aldrig bytas av den här knappen.
            return $fail('Fortnox-ordern uppdaterades inte.', $saved);
        }
        $gtError = trim((string) ($saved['fortnox_gt_error'] ?? ''));
        if ($gtError !== '') {
            $saved = af_ordrar_sibling_call('ordrar_activity_append', $saved, 'Uppdatera order i Fortnox: order ' . $orderNo . ', fel.');

            return $fail($gtError, $saved);
        }
        $count = 0;
        try {
            $count = count(af_ordrar_fortnox_owners($saved));
        } catch (Throwable) {
            $count = 0;
        }
        $saved = af_ordrar_sibling_call('ordrar_activity_append', $saved, 'Uppdatera order i Fortnox: order ' . $orderNo . ', ok.');

        return [
            'ok' => true,
            'message' => 'Fortnox-order ' . $orderNo . ' uppdaterad. Sökande: ' . $count . '. Fastighet och belopp skickade.',
            'row' => $saved,
            'fortnox_order' => $orderNo,
            'applicants' => $count,
        ];
    } catch (Throwable $e) {
        $msg = af_ordrar_fortnox_warehouse_lock_text($e->getMessage()) ? af_ordrar_fortnox_warehouse_stop_update($orderNo) : af_ordrar_fortnox_sv($e->getMessage());
        // De texterna lovar en ny order. Den här knappen skapar aldrig en.
        $msg = str_replace(', en ny skapas.', '. Ordern ändrades inte.', $msg);
        if (is_array($row) && $orderNo !== '') {
            try {
                // Läs om raden: purchase_put i create kan ha skrivit nyare fält.
                if (af_ordrar_sibling('purchase_cache_forget') !== null) {
                    af_ordrar_sibling_call('purchase_cache_forget');
                }
                $row = af_ordrar_sibling_call('order_require', $id);
                $row = af_ordrar_sibling_call('ordrar_activity_append', $row, 'Uppdatera order i Fortnox: order ' . $orderNo . ', fel.');
            } catch (Throwable) {
            }
        }

        return $fail($msg, is_array($row) ? $row : null);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * ordrar.fortnox_ersatt. Makulerar en Fortnox-order som är låst i lagret
 * (WarehouseReady, fel 2003125, går aldrig att ångra) och skapar en ersättande
 * order en enda gång. Kräver confirm=1. Den nya ordern skapas aldrig om den
 * gamla inte är bekräftat makulerad och frikopplad. Fakturerad eller olåst
 * order rörs inte. Ett samtidigt anrop, eller ett pågående «Uppdatera», avvisas.
 *
 * Begränsning: mellan att kopplingen släpps och att create körs finns ett kort fönster där Spara i en
 * annan flik kan skapa en order. Det ger aldrig två levande ordrar: create uppdaterar då den order
 * som Spara skapade, och ersättningen rapporterar ok med det numret. Inget lås tillkommer för det fönstret.
 *
 * @param array<string,mixed> $input
 * @return array{ok:bool,message:string,row:array<string,mixed>|null,fortnox_order?:string,old_order?:string}
 */
function af_ordrar_fortnox_ersatt(array $input): array
{
    $id = (int) ($input['id'] ?? 0);
    $fail = static function (string $message, ?array $row = null): array {
        $clean = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $message) : $message;

        return ['ok' => false, 'message' => is_string($clean) && trim($clean) !== '' ? $clean : 'Fortnox-ordern kunde inte ersättas.', 'row' => $row];
    };
    if ($id <= 0) {
        return $fail('Ordern saknas.');
    }
    if ((string) ($input['confirm'] ?? '') !== '1') {
        return $fail('Bekräftelse krävs: kryssa i rutan för att makulera Fortnox-ordern och skapa en ny. Ingenting ändrades.');
    }
    $lockBase = rtrim(sys_get_temp_dir(), '/\\') . '/flowstack_fx_';
    $lockKey = md5((string) (defined('FLOW_ROOT') ? FLOW_ROOT : '') . '|' . $id) . '.lock';
    $handles = [];
    $release = static function () use (&$handles): void {
        foreach ($handles as $h) {
            flock($h, LOCK_UN);
            fclose($h);
        }
        $handles = [];
    };
    // Eget lås, och uppdatera-låset: «Uppdatera order i Fortnox» får inte gå samtidigt.
    foreach (['ersatt_' => 'Ersättningen pågår redan.', 'uppdatera_' => 'En uppdatering av ordern pågår. Försök igen strax.'] as $prefix => $busy) {
        $h = @fopen($lockBase . $prefix . $lockKey, 'c');
        if ($h === false) {
            $release();

            return $fail('Ersättningen kunde inte startas (låsfil kan inte öppnas).');
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);
            $release();

            return $fail($busy);
        }
        $handles[] = $h;
    }
    $row = null;
    $orderNo = '';
    $madeCancel = false;
    try {
        if (af_ordrar_sibling('purchase_cache_forget') !== null) {
            af_ordrar_sibling_call('purchase_cache_forget');
        }
        $row = af_ordrar_sibling_call('order_require', $id);
        $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
        if ($orderNo === '') {
            return $fail('Ordern har ingen Fortnox-order att ersätta.', $row);
        }
        if (af_ordrar_fortnox_attach_locked($row)) {
            return $fail(af_ordrar_fortnox_attach_error(), $row);
        }
        af_ordrar_fortnox_forget_contact($row);
        $liveOrder = af_ordrar_fortnox_fetch_order($row);
        $reason = af_ordrar_fortnox_order_lock_reason($liveOrder);
        $body = isset($liveOrder['Order']) && is_array($liveOrder['Order']) ? $liveOrder['Order'] : $liveOrder;
        $invoiceNo = af_ordrar_sibling_call('order_invoice_number', $row);
        // En lagerlåst order kan också vara fakturerad: kolla alltid fakturareferensen, inte bara orsaken.
        $liveInvoice = trim((string) ($body['InvoiceReference'] ?? ''));
        if ($invoiceNo === '' && $liveInvoice !== '' && $liveInvoice !== '0') {
            $invoiceNo = $liveInvoice;
        }
        if ($reason === 'invoice_reference' || $invoiceNo !== '') {
            $which = $invoiceNo !== '' ? ' (faktura ' . $invoiceNo . ')' : '';

            return $fail('Ordern är redan fakturerad' . $which . '. Ordern makulerades inte och ingen ny order skapades. Rätta via fakturan.', $row);
        }
        if ($reason === '') {
            return $fail('Fortnox-ordern ' . $orderNo . ' är inte låst i lagret. Använd «Uppdatera order i Fortnox» i stället. Ingenting ändrades.', $row);
        }
        if ($reason !== 'warehouse_ready' && $reason !== 'cancelled') {
            return $fail('Fortnox-ordern ' . $orderNo . ' kan inte ersättas i det här läget. Ingenting ändrades.', $row);
        }
        // Kontrollera att en ny order går att skapa innan något makuleras.
        $missing = af_ordrar_fortnox_missing($row);
        if ($missing !== []) {
            return $fail('Kan inte ersätta: saknas för Fortnox: ' . implode(', ', array_map('strval', $missing)) . '. Ingenting ändrades.', $row);
        }
        $gap = af_ordrar_fortnox_identity_gap($row, false);
        if ($gap !== []) {
            return $fail('Kan inte ersätta: saknas för Fortnox: ' . implode(', ', array_map('strval', $gap)) . '. Ingenting ändrades.', $row);
        }
        if (af_ordrar_fortnox_has_own_rows($row, $body)) {
            return $fail('Ordern har egna rader i Fortnox som skulle gå förlorade. Ingenting ändrades.', $row);
        }
        // Allt som create kan kasta på utan Fortnox-anrop (kontaktkrav, personnummerlängd med mera) prövas före makuleringen.
        $cannot = af_ordrar_fortnox_can_create($row);
        if ($cannot !== '') {
            return $fail('Kan inte ersätta: ' . rtrim($cannot, '. ') . '. Ingenting ändrades.', $row);
        }

        // a. Makulera, och bekräfta. Redan makulerad: gå vidare (avbrutet försök).
        if ($reason === 'warehouse_ready') {
            try {
                af_ordrar_fortnox_api_for($row)->cancelOrder($orderNo);
            } catch (Throwable $e) {
                return $fail('Fortnox gav fel vid makulering av order ' . $orderNo . ': ' . rtrim(trim($e->getMessage()), '. ') . '. Kontrollera ordern i Fortnox innan du försöker igen. Ingen ny order skapades.', $row);
            }
            $madeCancel = true;
            $confirmed = '';
            try {
                $confirmed = af_ordrar_fortnox_order_lock_reason(af_ordrar_fortnox_fetch_order($row));
            } catch (Throwable) {
                $confirmed = '';
            }
            if ($confirmed !== 'cancelled') {
                return $fail('Fortnox bekräftade inte makuleringen av order ' . $orderNo . '. Ingen ny order skapades. Kontrollera ordern i Fortnox.', $row);
            }
        }

        // b. Ansökningar på den makulerade ordern. Fel här stoppar inte.
        try {
            af_ordrar_fortnox_api_for($row)->deleteOrderTaxReductions($orderNo);
        } catch (Throwable) {
            $row = af_ordrar_sibling_call('ordrar_activity_append', $row, 'Ansökningarna på Fortnox-order ' . $orderNo . ' kunde inte tas bort efter makuleringen. Ta bort dem i Fortnox.');
        }

        // c. Släpp kopplingen (skriver audit och aktivitet).
        if (af_ordrar_sibling('purchase_cache_forget') !== null) {
            af_ordrar_sibling_call('purchase_cache_forget');
        }
        $row = af_ordrar_sibling_call('order_require', $id);
        $row = af_ordrar_fortnox_release_locked($row, true);
        if (trim((string) ($row['fortnox_order'] ?? '')) !== '') {
            return $fail('Order ' . $orderNo . ' makulerades men kopplingen kunde inte släppas. Ingen ny order skapades.', $row);
        }

        // d. Skapa den nya, ett enda försök.
        unset($GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP']);
        $newFail = static function (string $why) use ($orderNo): string {
            $why = trim($why);

            return 'Order ' . $orderNo . ' makulerades, men den nya ordern kunde inte skapas: ' . ($why !== '' ? rtrim($why, '. ') : 'okänt fel')
                . '. Ordern saknar nu Fortnox-order. Kontrollera först i Fortnox att ingen ny order skapades, skapa den sedan med Spara i Fakturering.';
        };
        try {
            // skip_precheck: webshop-förkollen får inte koppla om ordern till en befintlig order i stället för att skapa en ny.
            // Ny version: frysningen av gamla fakturakopian släpps och snapshots.invoice byts mot en färsk kopia.
            $GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION'] = true;
            $saved = af_ordrar_create_fortnox(['id' => $id, 'skip_precheck' => true]);
        } catch (Throwable $e) {
            $skipped = $GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP'] ?? null;
            unset($GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP']);
            $why = af_ordrar_fortnox_sv($e->getMessage());
            $msg = $newFail($why);
            $logLine = 'Fortnox-order ' . $orderNo . ($madeCancel ? ' makulerad (låst i lagret)' : ' var redan makulerad') . '. Den nya ordern kunde inte skapas.';
            try {
                if (af_ordrar_sibling('purchase_cache_forget') !== null) {
                    af_ordrar_sibling_call('purchase_cache_forget');
                }
                $fresh = af_ordrar_sibling_call('order_require', $id);
                // Create kan ha hunnit skapa ordern i Fortnox innan något annat gick fel.
                $freshNo = trim((string) ($fresh['fortnox_order'] ?? ''));
                if ($freshNo !== '' && $freshNo !== $orderNo) {
                    $msg = 'Order ' . $orderNo . ' makulerades och ny order ' . $freshNo . ' skapades, men något misslyckades efteråt: '
                        . (trim($why) !== '' ? rtrim(trim($why), '. ') : 'okänt fel') . '. Kontrollera ordern.';
                    $logLine = 'Fortnox-order ' . $orderNo . ($madeCancel ? ' makulerad (låst i lagret)' : ' var redan makulerad')
                        . ' och ny order ' . $freshNo . ' skapades, men något misslyckades efteråt. Kontrollera ordern.';
                }
                $row = af_ordrar_sibling_call('ordrar_activity_append', $fresh, $logLine);
            } catch (Throwable) {
            }

            return $fail($msg, is_array($row) ? $row : null);
        } finally {
            unset($GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION']);
        }
        $skippedGap = $GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP'] ?? null;
        unset($GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP']);
        if (is_array($skippedGap) && $skippedGap !== []) {
            return $fail($newFail('saknas för Fortnox: ' . implode(', ', array_map('strval', $skippedGap))), $saved);
        }
        $newNo = trim((string) ($saved['fortnox_order'] ?? ''));
        if ($newNo === '' || $newNo === $orderNo) {
            return $fail($newFail('Fortnox gav inget nytt ordernummer'), $saved);
        }

        // e. Aktivitetslogg.
        $saved = af_ordrar_sibling_call('ordrar_activity_append', $saved, $madeCancel
            ? 'Fortnox-order ' . $orderNo . ' makulerad (låst i lagret) och ersatt av ' . $newNo
            : 'Fortnox-order ' . $orderNo . ' var redan makulerad och ersattes av ' . $newNo);

        return [
            'ok' => true,
            'message' => 'Fortnox-order ' . $orderNo . ($madeCancel ? ' makulerades (låst i lagret) och' : ' var redan makulerad och') . ' ersattes av ' . $newNo . '.',
            'row' => $saved,
            'fortnox_order' => $newNo,
            'old_order' => $orderNo,
        ];
    } catch (Throwable $e) {
        $msg = af_ordrar_fortnox_sv($e->getMessage());
        if ($madeCancel) {
            $msg = 'Order ' . $orderNo . ' makulerades, men ersättningen avbröts: ' . $msg . ' Kontrollera ordern i Fortnox.';
        }

        return $fail($msg, is_array($row) ? $row : null);
    } finally {
        $release();
    }
}

/**
 * Sant om Fortnox-ordern har rader som updateKopOrder (kalkylens rader utan RowId) skulle skriva över:
 * handredigerade rader lokalt, eller fler prissatta rader live än kalkylen skickar. Textrader utan pris räknas inte.
 *
 * @param array<string,mixed> $row
 * @param array<string,mixed> $liveBody
 */
function af_ordrar_fortnox_has_own_rows(array $row, array $liveBody): bool
{
    $manual = $row['fortnox_manual_rows'] ?? [];
    if (is_array($manual) && $manual !== []) {
        return true;
    }
    $count = static function (mixed $rows): int {
        $n = 0;
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (trim((string) ($r['ArticleNumber'] ?? '')) !== '' || (float) ($r['Price'] ?? 0) != 0.0) {
                $n++;
            }
        }
        return $n;
    };
    $formula = $count(af_ordrar_fortnox_formula_rows_or_empty($row));

    return $formula > 0 && $count($liveBody['OrderRows'] ?? []) > $formula;
}

function af_ordrar_fortnox_attach_locked(array $row): bool
{
    if (function_exists('flow_fortnox_order_attach_locked')) {
        return flow_fortnox_order_attach_locked($row);
    }
    $flag = $row['fortnox_attached'] ?? null;

    return $flag === true || $flag === 1 || $flag === '1';
}

function af_ordrar_fortnox_attach_error(): string
{
    if (function_exists('flow_fortnox_order_attach_export_error')) {
        return flow_fortnox_order_attach_export_error();
    }

    return 'Ordern är kopplad till Fortnox. Ingen export.';
}

/**
 * Skriver Fortnox-numret direkt efter en lyckad create, innan senare lokal jobb.
 *
 * @param array<string, mixed> $row
 */
function af_ordrar_fortnox_store_created_number(array $row): void
{
    $id = (int) ($row['reminder_id'] ?? 0);
    $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
    if ($id <= 0 || $orderNo === '' || (af_ordrar_sibling('purchase_patch') === null)) {
        throw new InvalidArgumentException('Fortnox-ordern kunde inte sparas.');
    }
    $customerNo = trim((string) ($row['fortnox_customer'] ?? ''));
    $snapshots = is_array($row['snapshots'] ?? null) ? $row['snapshots'] : null;
    $step = '';
    if (is_array($row['steps'] ?? null)) {
        $step = trim((string) ($row['steps']['order_skriven'] ?? ''));
    }
    $patched = af_ordrar_sibling_call('purchase_patch', $id, static function (array $fresh) use ($orderNo, $customerNo, $step, $snapshots): array {
        $fresh['fortnox_order'] = $orderNo;
        if ($customerNo !== '') {
            $fresh['fortnox_customer'] = $customerNo;
        }
        if (is_array($snapshots) && isset($snapshots['invoice']) && is_array($snapshots['invoice'])) {
            if (!isset($fresh['snapshots']) || !is_array($fresh['snapshots'])) {
                $fresh['snapshots'] = [];
            }
            $fresh['snapshots']['invoice'] = $snapshots['invoice'];
        }
        unset($fresh['fortnox_error']);
        if ($step !== '') {
            if (!is_array($fresh['steps'] ?? null)) {
                $fresh['steps'] = [];
            }
            if (trim((string) ($fresh['steps']['order_skriven'] ?? '')) === '') {
                $fresh['steps']['order_skriven'] = $step;
            }
        }

        return $fresh;
    });
    if (!is_array($patched) || trim((string) ($patched['fortnox_order'] ?? '')) !== $orderNo) {
        throw new InvalidArgumentException('Fortnox-ordern kunde inte sparas.');
    }
}

/**
 * Rena förkontroller som af_ordrar_create_fortnox kastar på (inga skrivningar, inga Fortnox-anrop).
 * Ger tom sträng eller skälet på svenska. Steg: 'early' (lås, kontaktkrav), 'missing' (saknade fält),
 * 'pnr' (personnummerlängd), 'all' (alla i den ordningen; personnummer prövas bara när identiteten är komplett,
 * för saknad identitet hoppar create över skrivningen utan fel).
 * Obs: ersatt prövar på raden som den är. create prövar missing och pnr efter backfill_lookup och sync_matched_owner, så en
 * synkning kan göra utfallet olika i sällsynta fall (create kastar då efter makuleringen; felet säger det och ordern kan skapas med Spara).
 *
 * @param array<string,mixed> $row
 */
function af_ordrar_fortnox_can_create(array $row, string $stage = 'all'): string
{
    if (!in_array($stage, ['early', 'missing', 'pnr', 'all'], true)) {
        throw new InvalidArgumentException('Okänt steg för förkontrollen.');
    }
    if ($stage === 'early' || $stage === 'all') {
        if (af_ordrar_fortnox_attach_locked($row)) {
            return af_ordrar_fortnox_attach_error();
        }
        af_ordrar_fortnox_forget_contact($row);
        if (function_exists('flow_contacts_strict_block')) {
            $block = flow_contacts_strict_block($row, 'fortnox');
            if ($block !== '') {
                return $block;
            }
        }
    }
    if ($stage === 'missing' || $stage === 'all') {
        $missing = af_ordrar_fortnox_missing($row);
        if ($missing) {
            return 'Saknas för Fortnox-order: ' . implode(', ', $missing) . '.';
        }
    }
    if ($stage === 'pnr' || ($stage === 'all' && af_ordrar_fortnox_identity_gap($row, false) === [])) {
        $pnrLen = strlen(preg_replace('/\D/', '', af_ordrar_fortnox_submit_personnummer($row)) ?? '');
        if ($pnrLen < 10 || $pnrLen > 13) {
            return 'Personnummer måste vara 10–13 siffror.';
        }
    }

    return '';
}

function af_ordrar_create_fortnox(array $input): array
{
    $row = af_ordrar_sibling_call('order_require', (int) ($input['id'] ?? 0));
    $early = af_ordrar_fortnox_can_create($row, 'early');
    if ($early !== '') {
        throw new InvalidArgumentException($early);
    }
    $row = af_ordrar_sibling_call('ordrar_backfill_lookup', $row, null, true);
    $row = af_ordrar_sibling_call('ordrar_sync_matched_owner', $row);
    $missingWhy = af_ordrar_fortnox_can_create($row, 'missing');
    if ($missingWhy !== '') {
        throw new InvalidArgumentException($missingWhy);
    }
    // Saknas personnummer, fastighet eller ägare hoppas Fortnox-skrivningen (kund, order, grön teknik) över utan fel.
    $identityGap = af_ordrar_fortnox_identity_gap($row, false);
    if ($identityGap !== []) {
        // Signal till anropare som måste veta att ingenting skickades (fältnamn, aldrig värden).
        $GLOBALS['_FLOW_ORDRAR_FORTNOX_SKIPPED_GAP'] = $identityGap;

        return $row;
    }
    $pnrWhy = af_ordrar_fortnox_can_create($row, 'pnr');
    if ($pnrWhy !== '') {
        throw new InvalidArgumentException($pnrWhy);
    }
    // Finns fortnox_order uppdateras den. WarehouseReady på en nyskapad order
    // får inte rensa numret här — då skapar nästa anrop en ny Fortnox-order.
    $releasedLocked = false;
    if (trim((string) ($row['fortnox_order'] ?? '')) === '') {
        $row = af_ordrar_fakturering_reuse_order($row);
    }
    $updating = trim((string) ($row['fortnox_order'] ?? '')) !== '';
    $skipPrecheck = false;
    foreach (['skip_precheck', 'released'] as $flagKey) {
        $flag = $input[$flagKey] ?? false;
        if ($flag === true || $flag === 1 || $flag === '1') {
            $skipPrecheck = true;
        }
    }
    if (!$updating && !$releasedLocked && !$skipPrecheck && function_exists('flow_webshop_precheck')) {
        // Förkoll: finns ordern redan i Fortnox (webshop) länkas den i stället för att skrivas igen.
        $linked = flow_webshop_precheck($row);
        if (is_array($linked)) {
            return $linked;
        }
    }
    $result = af_ordrar_push_fortnox($row);
    if (!$updating && function_exists('flow_snapshots_capture_sent')) {
        $painted = af_ordrar_fortnox_customer_row($row);
        $row = flow_snapshots_capture_sent($row, 'invoice', $painted, 'send');
    }
    $row['fortnox_order'] = (string) ($result['orderNumber'] ?? $row['fortnox_order'] ?? '');
    if (trim((string) ($result['customerNumber'] ?? '')) !== '') {
        $row['fortnox_customer'] = (string) $result['customerNumber'];
    }
    if ($row['fortnox_order'] === '') {
        throw new InvalidArgumentException('Fortnox skapade ingen order.');
    }
    unset($row['fortnox_error']);
    if (!is_array($row['steps'] ?? null)) {
        $row['steps'] = [];
    }
    if (!$updating) {
        $row['steps']['order_skriven'] = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
        // Numret sparas innan grön teknik och radfångst. Nästa klick uppdaterar den ordern.
        af_ordrar_fortnox_store_created_number($row);
    }
    if (isset($GLOBALS['_FLOW_ORDRAR_FORTNOX_AFTER_NUMBER']) && is_callable($GLOBALS['_FLOW_ORDRAR_FORTNOX_AFTER_NUMBER'])) {
        ($GLOBALS['_FLOW_ORDRAR_FORTNOX_AFTER_NUMBER'])($row);
    }
    $gtError = '';
    if ($updating) {
        // Kalkylens rader är skrivna. Ansökan följer dem (updateKopOrder
        // rättar bara fastighet och saknade ägare, inte beloppen).
        $synced = af_ordrar_fortnox_sync_gt($row, [], [], []);
        $gtError = trim((string) ($synced['error'] ?? ''));
        // Ett gammalt grön teknik-fel ska inte hänga kvar efter en lyckad körning.
        if ($gtError === '' && trim((string) ($row['fortnox_gt_error'] ?? '')) !== '') {
            $row['fortnox_gt_error'] = '';
        }
        if ($gtError === '' && !empty($synced['update'])) {
            if (!empty($synced['capped'])) {
                $row['fortnox_gt_capped'] = true;
            } else {
                // Frånvarande nyckel överlever SQL-merge. false tar bort taket.
                $row['fortnox_gt_capped'] = false;
            }
            if (isset($synced['asked']) && is_numeric($synced['asked'])) {
                $row['fortnox_gt_asked'] = (int) $synced['asked'];
            }
        }
    }
    $row = af_ordrar_fortnox_capture_rows($row);
    $row['updated_at'] = flow_now();
    $row = af_ordrar_sibling_call('purchase_put', $row);
    af_ordrar_fortnox_require_designation($result);
    if ($gtError !== '') {
        $row['fortnox_gt_error'] = $gtError;
    }
    $deliveryFile = __DIR__ . '/../fortnox_leveransdatum.php';
    if (is_file($deliveryFile)) {
        require_once $deliveryFile;
    }
    if (function_exists('flow_fortnox_leveransdatum_after_invoice')) {
        $deliveryResult = null;
        try {
            $deliveryResult = flow_fortnox_leveransdatum_after_invoice($row, is_array($result) ? $result : []);
        } catch (Throwable $e) {
            $deliveryResult = $e;
        }
        if (af_ordrar_sibling('ordrar_remember_leveransdatum') !== null) {
            $row = af_ordrar_sibling_call('ordrar_remember_leveransdatum', $row, $deliveryResult);
        }
    }
    return $row;
}

/**
 * ordrar.fortnox_rerun. Torr förhandsvisning av en Fortnox-order för en order.
 * dry=1 är standard och anropar inte Fortnox. dry=0 kräver confirm=CONFIRM.
 * Inget kundmejl. Svaret har inget personnummer.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_fortnox_rerun_run(FlowStore $store, array $input = []): array
{
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;
    $dry = (af_ordrar_sibling('ordrar_backfill_wants_dry') !== null) ? af_ordrar_sibling_call('ordrar_backfill_wants_dry', $input) : true;
    $id = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    $action = 'ordrar.fortnox_rerun';
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'ange order_id', 'action' => $action, 'dry' => $dry ? 1 : 0, 'written' => 0, 'mail' => 0, 'status' => 422];
    }
    $row = (af_ordrar_sibling('purchase_get') !== null) ? af_ordrar_sibling_call('purchase_get', $id) : null;
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'order saknas', 'action' => $action, 'order_id' => $id, 'dry' => $dry ? 1 : 0, 'written' => 0, 'mail' => 0, 'status' => 404];
    }
    $block = function_exists('flow_contacts_strict_block') ? flow_contacts_strict_block($row, 'fortnox') : '';
    $missing = function_exists('af_ordrar_fortnox_missing') ? af_ordrar_fortnox_missing($row) : [];
    // Fattas personnummer, fastighet eller ägare skriver ordrar.fortnox_rerun ingenting (hoppas över).
    $missing = array_merge($missing, function_exists('af_ordrar_fortnox_identity_gap') ? af_ordrar_fortnox_identity_gap($row) : []);
    $ready = $block === '' && $missing === [];
    $base = [
        'ok' => true,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'mail' => 0,
        'order_id' => $id,
        'ready' => $ready ? 1 : 0,
        'missing' => array_values($missing),
        'blocked' => $block === '' ? 0 : 1,
        'has_order' => trim((string) ($row['fortnox_order'] ?? '')) !== '' ? 1 : 0,
        'would_write' => $ready ? 1 : 0,
        'status' => 200,
    ];
    if ($dry) {
        $clean = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $base) : $base;

        return is_array($clean) ? $clean : $base;
    }
    if (trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
        return [
            'ok' => false,
            'error' => 'dry=0 kräver confirm=CONFIRM',
            'action' => $action,
            'dry' => 0,
            'order_id' => $id,
            'written' => 0,
            'mail' => 0,
            'status' => 422,
        ];
    }
    if (!$ready) {
        $why = $block !== '' ? $block : 'Saknas för Fortnox-order.';
        $whyMasked = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $why) : $why;

        return [
            'ok' => false,
            'error' => is_string($whyMasked) && $whyMasked !== '' ? $whyMasked : 'Saknas för Fortnox-order.',
            'action' => $action,
            'dry' => 0,
            'order_id' => $id,
            'written' => 0,
            'mail' => 0,
            'missing' => array_values($missing),
            'status' => 422,
        ];
    }
    try {
        $saved = af_ordrar_create_fortnox(['id' => $id, 'skip_precheck' => 1]);
    } catch (Throwable $e) {
        $masked = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $e->getMessage()) : '';
        $message = is_string($masked) ? trim($masked) : '';
        if ($message === '') {
            $message = 'Fortnox-ordern skapades inte.';
        }

        return [
            'ok' => false,
            'error' => $message,
            'action' => $action,
            'dry' => 0,
            'order_id' => $id,
            'written' => 0,
            'mail' => 0,
            'status' => 502,
        ];
    }
    $base['dry'] = 0;
    $base['written'] = 1;
    $base['fortnox_order'] = trim((string) ($saved['fortnox_order'] ?? ''));
    $clean = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $base) : $base;

    return is_array($clean) ? $clean : $base;
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function af_ordrar_fortnox_rerun_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'action' => 'ordrar.fortnox_rerun', 'status' => 401];
    }

    return af_ordrar_fortnox_rerun_run($store, $input);
}

function af_ordrar_fortnox_row_match_key(array $row): string
{
    $desc = trim((string) ($row['Description'] ?? ''));
    $desc = function_exists('mb_strtolower') ? mb_strtolower($desc, 'UTF-8') : strtolower($desc);
    $price = (int) round((float) ($row['Price'] ?? 0));
    $hw = strtoupper(trim((string) ($row['HouseWorkType'] ?? '')));
    if ($hw === 'EMPTYHOUSEWORK' || $hw === 'NONE') {
        $hw = '';
    }
    $qty = af_ordrar_fortnox_qty_text($row['DeliveredQuantity'] ?? '');
    if ($qty === '') {
        $qty = af_ordrar_fortnox_qty_text($row['OrderedQuantity'] ?? '');
    }
    if ($qty === '') {
        $qty = '1';
    }
    if ($desc === '' && $price === 0 && $hw === '') {
        return '';
    }
    return $hw . '|' . $qty . '|' . $price . '|' . $desc;
}

/** @param list<array<string,mixed>> $orderRows @param list<array<string,mixed>> $formulaRows */
function af_ordrar_fortnox_rows_match(array $orderRows, array $formulaRows): bool
{
    $norm = static function (array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = af_ordrar_fortnox_row_match_key($row);
            if ($key !== '') {
                $out[] = $key;
            }
        }
        sort($out);
        return $out;
    };
    $have = $norm($orderRows);
    $want = $norm($formulaRows);
    return $want !== [] && $have === $want;
}

/**
 * ordrar.fortnox_check. Torr som standard. Läser vilken Fortnox-order som
 * är kopplad och om dess rader stämmer med orderns kalkyl. Skriver aldrig.
 * dry=0 läser Fortnox. Svaret har inget personnummer.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function af_ordrar_fortnox_check_run(FlowStore $store, array $input = []): array
{
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;
    $dry = (af_ordrar_sibling('ordrar_backfill_wants_dry') !== null) ? af_ordrar_sibling_call('ordrar_backfill_wants_dry', $input) : true;
    $id = (int) ($input['id'] ?? $input['order_id'] ?? 0);
    $action = 'ordrar.fortnox_check';
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'ange id', 'action' => $action, 'dry' => $dry ? 1 : 0, 'written' => 0, 'mail' => 0, 'status' => 422];
    }
    $row = (af_ordrar_sibling('purchase_get') !== null) ? af_ordrar_sibling_call('purchase_get', $id) : null;
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'order saknas', 'action' => $action, 'order_id' => $id, 'dry' => $dry ? 1 : 0, 'written' => 0, 'mail' => 0, 'status' => 404];
    }
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    $formula = [];
    $formulaError = '';
    try {
        $formula = af_ordrar_fortnox_formula_order_rows($row);
    } catch (Throwable $e) {
        $masked = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $e->getMessage()) : '';
        $formulaError = is_string($masked) ? trim($masked) : '';
        if ($formulaError === '') {
            $formulaError = 'Kalkylrader saknas.';
        }
    }
    $source = is_array($row['fortnox_order_rows'] ?? null) ? $row['fortnox_order_rows'] : [];
    $live = 0;
    if (!$dry && $no !== '') {
        try {
            $source = af_ordrar_fortnox_order_rows(af_ordrar_fortnox_fetch_order($row));
            $live = 1;
        } catch (Throwable $e) {
            $masked = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $e->getMessage()) : '';
            $message = is_string($masked) ? trim($masked) : '';
            if ($message === '') {
                $message = 'Fortnox-ordern kunde inte hämtas.';
            }
            return [
                'ok' => false,
                'error' => $message,
                'action' => $action,
                'dry' => 0,
                'written' => 0,
                'mail' => 0,
                'order_id' => $id,
                'fortnox_order' => $no,
                'rows_match' => 0,
                'live' => 0,
                'status' => 502,
            ];
        }
    }
    $out = [
        'ok' => true,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'mail' => 0,
        'order_id' => $id,
        'fortnox_order' => $no,
        'rows_match' => ($no !== '' && $formulaError === '' && af_ordrar_fortnox_rows_match($source, $formula)) ? 1 : 0,
        'live' => $live,
        'order_rows' => count(array_values(array_filter($source, 'is_array'))),
        'formula_rows' => count($formula),
        'status' => 200,
    ];
    if ($formulaError !== '') {
        $out['formula_error'] = $formulaError;
    }
    $clean = (af_ordrar_sibling('ordrar_scrub_pnr') !== null) ? af_ordrar_sibling_call('ordrar_scrub_pnr', $out) : $out;

    return is_array($clean) ? $clean : $out;
}

/** @param array<string, mixed> $input @return array<string, mixed> */
function af_ordrar_fortnox_check_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'action' => 'ordrar.fortnox_check', 'status' => 401];
    }

    return af_ordrar_fortnox_check_run($store, $input);
}

/** Husarbete-typer som i Fortnox orderrad. */
function af_ordrar_fortnox_housework_choices(): array
{
    return [
        '' => 'Ej husarbete',
        'SOLARCELLS' => 'Solceller',
        'STORAGESELFPRODUCEDELECTRICITY' => 'Lagring egenproducerad el',
        'CHARGINGSTATIONELECTRICVEHICLE' => 'Laddningspunkt elfordon',
        'OTHERCOSTS' => 'Övrig kostnad',
    ];
}

function af_ordrar_fortnox_housework_key(mixed $raw): string
{
    $key = strtoupper(trim((string) $raw));
    $choices = af_ordrar_fortnox_housework_choices();
    if ($key === 'EMPTYHOUSEWORK' || $key === 'NONE') {
        return '';
    }
    return array_key_exists($key, $choices) ? $key : '';
}

/** Sökande för grön teknik-taket. Kalkylens sökande, annars huvudperson plus medsökande. */
function af_ordrar_fx_people(array $row): int
{
    $kalkyl = $row['kalkyl'] ?? null;
    if (is_array($kalkyl) && is_numeric($kalkyl['sokande'] ?? null)) {
        return max(1, (int) round((float) $kalkyl['sokande']));
    }
    $extra = $row['medsokande'] ?? [];
    $n = is_array($extra) ? count($extra) : 0;
    return max(1, 1 + $n);
}

/** Satser och tak till fakturaformuläret. Räknar lokalt, anropar inte Fortnox. */
function af_ordrar_fx_gt_attrs(array $row): string
{
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $rates = json_encode(FortnoxAPI::greenTechRates(), JSON_UNESCAPED_SLASHES);
    if (!is_string($rates)) {
        $rates = '{}';
    }
    return ' data-gt-rates="' . e($rates) . '" data-gt-people="' . af_ordrar_fx_people($row) . '" data-gt-cap="' . FortnoxAPI::greenTechPersonCap() . '"';
}

/**
 * Att betala = radsumma minus möjlig grön teknik.
 * OTHERCOSTS och tom typ (Ej husarbete) ger inget avdrag. ROT/RUT ligger inte i satstabellen.
 *
 * @param list<array<string,mixed>> $rows editorrader eller Fortnox-orderrader
 */
function af_ordrar_fx_lines_att_betala(array $rows, int $people = 1): int
{
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $normalized = [];
    foreach ($rows as $row) {
        if (is_array($row)) {
            $normalized[] = af_ordrar_fx_payable_row($row);
        }
    }
    $sum = 0.0;
    foreach ($normalized as $row) {
        $price = isset($row['Price']) && is_numeric($row['Price']) ? (float) $row['Price'] : 0.0;
        $qtyRaw = $row['DeliveredQuantity'] ?? 1;
        if (is_string($qtyRaw)) {
            $qtyRaw = str_replace(',', '.', trim($qtyRaw));
        }
        $qty = is_numeric($qtyRaw) ? (float) $qtyRaw : 1.0;
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $sum += $price * $qty;
    }
    $deduction = FortnoxAPI::greenTechPossible(FortnoxAPI::houseworkBases($normalized), max(1, $people));
    return (int) round($sum) - $deduction;
}

/** @param array<string,mixed> $row @return array<string,mixed> */
function af_ordrar_fx_payable_row(array $row): array
{
    if (isset($row['Price']) || array_key_exists('HouseWorkType', $row)) {
        return $row;
    }
    $hw = af_ordrar_fortnox_housework_key($row['housework'] ?? '');
    $price = af_ordrar_fortnox_unit_price($row['price'] ?? '');
    $qty = af_ordrar_fortnox_qty_text($row['qty'] ?? '');
    if ($qty === '') {
        $qty = '1';
    }
    return [
        'Price' => $price,
        'DeliveredQuantity' => $qty,
        'HouseWork' => $hw !== '' && $hw !== 'OTHERCOSTS',
        'HouseWorkType' => $hw !== '' ? $hw : 'EMPTYHOUSEWORK',
    ];
}

function af_ordrar_fortnox_money(mixed $value): string
{
    if (!is_numeric($value)) {
        return '';
    }
    $n = round((float) $value, 2);
    if (abs($n - round($n)) < 0.001) {
        return af_ordrar_sibling_call('order_kr', (int) round($n)) . ' kr';
    }
    return number_format($n, 2, ',', ' ') . ' kr';
}

function af_ordrar_fortnox_order_body(array $payload): array
{
    if (isset($payload['Order']) && is_array($payload['Order'])) {
        return $payload['Order'];
    }
    return $payload;
}

/** @return list<array<string,mixed>> */
function af_ordrar_fortnox_order_rows(array $payload): array
{
    $order = af_ordrar_fortnox_order_body($payload);
    $rows = $order['OrderRows'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    return $out;
}

function af_ordrar_fortnox_att_betala(array $payload): string
{
    $order = af_ordrar_fortnox_order_body($payload);
    foreach (['TotalToPay', 'totalToPay', 'Balance'] as $key) {
        if (isset($order[$key]) && is_numeric($order[$key])) {
            return af_ordrar_fortnox_money($order[$key]);
        }
    }
    if (isset($order['Total']) && is_numeric($order['Total'])) {
        $total = (float) $order['Total'];
        $tax = isset($order['TaxReduction']) && is_numeric($order['TaxReduction']) ? (float) $order['TaxReduction'] : 0.0;
        return af_ordrar_fortnox_money($total - $tax);
    }
    return '';
}

function af_ordrar_fortnox_invoice_reference(array $payload): string
{
    $order = af_ordrar_fortnox_order_body($payload);
    $ref = trim((string) ($order['InvoiceReference'] ?? ''));
    if ($ref !== '' && $ref !== '0') {
        return $ref;
    }
    $invoice = $payload['Invoice'] ?? null;
    if (is_array($invoice)) {
        $no = trim((string) ($invoice['DocumentNumber'] ?? ''));
        if ($no !== '') {
            return $no;
        }
    }
    return '';
}

/**
 * Alla orderrader. Tomma platshållare fylls inte på.
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array{row_id:string,article:string,description:string,housework:string,qty:string,price:string,role:string}>
 */
function af_ordrar_fortnox_editor_lines(array $rows): array
{
    $lines = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $price = $row['Price'] ?? '';
        $priceText = is_numeric($price) ? (string) (0 + $price) : trim((string) $price);
        if ($priceText !== '' && is_numeric($priceText)) {
            $num = (float) $priceText;
            $priceText = abs($num - round($num)) < 0.001
                ? (string) (int) round($num)
                : rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');
        }
        $hw = af_ordrar_fortnox_housework_key($row['HouseWorkType'] ?? '');
        if ($hw === '' && !empty($row['HouseWork'])) {
            $hw = af_ordrar_fortnox_housework_key($row['HouseWorkType'] ?? '');
        }
        $qty = af_ordrar_fortnox_qty_text($row['DeliveredQuantity'] ?? '');
        if ($qty === '') {
            $qty = af_ordrar_fortnox_qty_text($row['OrderedQuantity'] ?? '');
        }
        $role = '';
        if (!array_key_exists('Price', $row) && $priceText === '' && trim((string) ($row['Description'] ?? '')) !== '') {
            $role = 'text';
        }
        $lines[] = [
            'row_id' => trim((string) ($row['RowId'] ?? '')),
            'article' => trim((string) ($row['ArticleNumber'] ?? '')),
            'description' => trim((string) ($row['Description'] ?? '')),
            'housework' => $hw,
            'qty' => $role === 'text' ? '' : $qty,
            'price' => $role === 'text' ? '' : $priceText,
            'role' => $role,
        ];
    }
    return $lines;
}

function af_ordrar_fortnox_qty_text(mixed $value): string
{
    if (is_string($value)) {
        $value = str_replace(',', '.', trim($value));
    }
    if ($value === '' || $value === null || !is_numeric($value)) {
        return '';
    }
    $n = (float) $value;
    if ($n <= 0) {
        return '';
    }
    if (abs($n - round($n)) < 0.001) {
        return (string) (int) round($n);
    }
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

function af_ordrar_fortnox_line_sum_text(array $line): string
{
    $priceRaw = trim((string) ($line['price'] ?? ''));
    if ($priceRaw === '') {
        return '';
    }
    $price = af_ordrar_fortnox_unit_price($priceRaw);
    $qty = (float) (af_ordrar_fortnox_qty_text($line['qty'] ?? '') !== '' ? af_ordrar_fortnox_qty_text($line['qty'] ?? '') : '1');
    return af_ordrar_fortnox_money($price * $qty);
}

/** À-pris i ören. Samma avrundning i sammanfattningen och i Fortnox-raden. */
function af_ordrar_fortnox_unit_price(mixed $value): float
{
    if (af_ordrar_sibling('purchase_amount') === null) {
        return 0.0;
    }
    $amount = af_ordrar_sibling_call('purchase_amount', $value);
    if (!is_finite($amount)) {
        return 0.0;
    }

    return round($amount, 2);
}

function af_ordrar_fortnox_qty_is_negative(mixed $value): bool
{
    if (is_string($value)) {
        $value = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($value));
        $value = str_replace(',', '.', $value);
    }

    return is_numeric($value) && (float) $value < 0;
}

function af_ordrar_fortnox_line_blank(array $line): bool
{
    return trim((string) ($line['article'] ?? '')) === ''
        && trim((string) ($line['description'] ?? '')) === ''
        && trim((string) ($line['price'] ?? '')) === '';
}

/** @param list<array<string,mixed>> $rows @return array<string,bool> */
function af_ordrar_fortnox_live_row_ids(array $rows): array
{
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['RowId'] ?? ''));
        if ($id !== '' && $id !== '0') {
            $ids[$id] = true;
        }
    }
    return $ids;
}

/**
 * Samma RowId är samma Fortnox-rad som råkat ligga två gånger (till exempel
 * två identiska Schablon). Den första behålls, med sitt pris. Tomt id är en
 * egen rad och lämnas. Olika id behålls även när text och pris är lika.
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_dedupe_row_ids(array $rows): array
{
    $seen = [];
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['RowId'] ?? ''));
        if ($id === '' || $id === '0') {
            $out[] = $row;
            continue;
        }
        if (isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $out[] = $row;
    }

    return $out;
}

/**
 * Samma regel som FortnoxAPI::cleanOrderRows: RowId följer med bara när
 * raden finns på dokumentet som ska skrivas. Annars tas id:t bort före PUT.
 *
 * @param list<array<string,mixed>> $rows
 * @param list<array<string,mixed>> $liveRows
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_drop_stale_row_ids(array $rows, array $liveRows): array
{
    $liveIds = af_ordrar_fortnox_live_row_ids($liveRows);
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['RowId'] ?? ''));
        if ($id === '' || $id === '0' || !isset($liveIds[$id])) {
            unset($row['RowId'], $row['row_id']);
        }
        $out[] = $row;
    }
    return $out;
}

/** Rad-id från en låst order får inte följa med till nästa dokument. */
function af_ordrar_fortnox_forget_row_ids(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        unset($row['RowId'], $row['row_id']);
        $out[] = $row;
    }
    return $out;
}

function af_ordrar_fortnox_row_content_key(array $row): string
{
    $desc = trim((string) ($row['Description'] ?? ''));
    $desc = function_exists('mb_strtolower') ? mb_strtolower($desc, 'UTF-8') : strtolower($desc);
    $hw = strtoupper(trim((string) ($row['HouseWorkType'] ?? '')));
    if ($hw === 'EMPTYHOUSEWORK' || $hw === 'NONE') {
        $hw = '';
    }
    if ($desc === '' && $hw === '') {
        return '';
    }
    return $hw . "\n" . $desc;
}

/**
 * Lägg tillbaka kalkylrader som saknas, utan rad-id.
 *
 * @param list<array<string,mixed>> $rows
 * @param list<array<string,mixed>> $formula
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_complete_with_formula(array $rows, array $formula): array
{
    $have = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = af_ordrar_fortnox_row_content_key($row);
        if ($key !== '') {
            $have[$key] = true;
        }
    }
    foreach ($formula as $row) {
        if (!is_array($row)) {
            continue;
        }
        $key = af_ordrar_fortnox_row_content_key($row);
        if ($key === '' || isset($have[$key])) {
            continue;
        }
        unset($row['RowId'], $row['row_id'], $row['Total'], $row['ContributionPercent'], $row['ContributionValue']);
        $rows[] = $row;
        $have[$key] = true;
    }
    return $rows;
}

/**
 * Ny order efter en låst: behåll dokumentets egna rader, skriv över med
 * formuläret, och ta aldrig ett rad-id som inte finns på det nya dokumentet.
 *
 * @param list<array<string,mixed>> $existing
 * @param list<array<string,mixed>> $edited
 * @param list<array<string,mixed>> $formula
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_merge_fresh_rows(array $existing, array $edited, array $formula): array
{
    $liveIds = af_ordrar_fortnox_live_row_ids($existing);
    $edited = array_values($edited);
    $out = [];
    $n = max(count($existing), count($edited));
    for ($i = 0; $i < $n; $i++) {
        $old = isset($existing[$i]) && is_array($existing[$i]) ? $existing[$i] : [];
        $line = isset($edited[$i]) && is_array($edited[$i]) ? $edited[$i] : null;
        if ($line !== null && !af_ordrar_fortnox_line_blank($line)) {
            $out[] = af_ordrar_fortnox_editor_to_row($line, $old, $liveIds);
            continue;
        }
        if ($old === []) {
            continue;
        }
        $id = trim((string) ($old['RowId'] ?? ''));
        if ($id === '' || $id === '0' || !isset($liveIds[$id])) {
            unset($old['RowId']);
        }
        $out[] = $old;
    }
    return af_ordrar_fortnox_drop_stale_row_ids(
        af_ordrar_fortnox_dedupe_row_ids(af_ordrar_fortnox_complete_with_formula($out, $formula)),
        $existing
    );
}

/**
 * @param list<array<string,mixed>> $existing
 * @param list<array{row_id?:string,article?:string,description?:string,housework?:string,price?:string}> $edited
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_merge_order_rows(array $existing, array $edited): array
{
    $out = [];
    $liveIds = af_ordrar_fortnox_live_row_ids($existing);
    $edited = array_values($edited);
    foreach ($edited as $i => $line) {
        if (!is_array($line) || af_ordrar_fortnox_line_blank($line)) {
            continue;
        }
        $old = isset($existing[$i]) && is_array($existing[$i]) ? $existing[$i] : [];
        $out[] = af_ordrar_fortnox_editor_to_row($line, $old, $liveIds);
    }
    return af_ordrar_fortnox_drop_stale_row_ids(af_ordrar_fortnox_dedupe_row_ids($out), $existing);
}

/**
 * @param array<string,mixed> $line
 * @param array<string,mixed> $old
 * @param array<string,bool>|null $liveIds rad-id som finns på dokumentet som skrivs
 */
function af_ordrar_fortnox_editor_to_row(array $line, array $old = [], ?array $liveIds = null): array
{
    $desc = trim((string) ($line['description'] ?? ''));
    if (($line['role'] ?? '') === 'text') {
        $row = ['Description' => $desc];
        $postedId = trim((string) ($line['row_id'] ?? ''));
        $fromOld = trim((string) ($old['RowId'] ?? ''));
        $rowId = '';
        foreach ([$postedId, $fromOld] as $candidate) {
            if ($candidate === '' || $candidate === '0' || $candidate === $rowId) {
                continue;
            }
            if ($liveIds !== null && !isset($liveIds[$candidate])) {
                continue;
            }
            $rowId = $candidate;
            break;
        }
        if ($rowId !== '') {
            $row = ['RowId' => is_numeric($rowId) ? (int) $rowId : $rowId] + $row;
        }

        return $row;
    }
    $row = $old;
    unset($row['Total'], $row['ContributionPercent'], $row['ContributionValue']);
    $article = trim((string) ($line['article'] ?? ''));
    af_ordrar_fortnox_assert_extra_line($line);
    $price = af_ordrar_fortnox_unit_price($line['price'] ?? 0);
    $price = abs($price - round($price)) < 0.001 ? (int) round($price) : $price;
    $qtyText = af_ordrar_fortnox_qty_text($line['qty'] ?? '');
    if ($qtyText === '') {
        $qtyText = '1';
    }
    $hw = af_ordrar_fortnox_housework_key($line['housework'] ?? '');
    if ($article !== '') {
        $row['ArticleNumber'] = $article;
    } else {
        unset($row['ArticleNumber']);
    }
    $row['Description'] = $desc;
    $row['Price'] = $price;
    $row['DeliveredQuantity'] = $qtyText;
    $row['OrderedQuantity'] = $qtyText;
    $postedId = trim((string) ($line['row_id'] ?? ''));
    $fromOld = trim((string) ($old['RowId'] ?? ''));
    $oldDesc = af_ordrar_fortnox_fold((string) ($old['Description'] ?? ''));
    $newDesc = af_ordrar_fortnox_fold($desc);
    if ($postedId === '' && $oldDesc !== '' && $newDesc !== '' && $oldDesc !== $newDesc) {
        $fromOld = '';
    }
    $rowId = '';
    foreach ([$postedId, $fromOld] as $candidate) {
        if ($candidate === '' || $candidate === '0' || $candidate === $rowId) {
            continue;
        }
        if ($liveIds !== null && !isset($liveIds[$candidate])) {
            continue;
        }
        $rowId = $candidate;
        break;
    }
    if ($rowId !== '') {
        $row['RowId'] = is_numeric($rowId) ? (int) $rowId : $rowId;
    } else {
        unset($row['RowId']);
    }
    if ($hw === '') {
        $row['HouseWork'] = false;
        $row['HouseWorkType'] = 'EMPTYHOUSEWORK';
        unset($row['HouseWorkHoursToReport']);
    } else {
        $row['HouseWork'] = $hw !== 'OTHERCOSTS';
        $row['HouseWorkType'] = $hw;
        $hours = 0;
        if (class_exists('FortnoxAPI')) {
            $hours = FortnoxAPI::houseWorkHoursFor($hw);
        }
        if ($hours > 0) {
            $row['HouseWorkHoursToReport'] = $hours;
        } else {
            unset($row['HouseWorkHoursToReport']);
        }
    }
    return $row;
}

/** @return list<array{row_id:string,article:string,description:string,housework:string,qty:string,price:string,role:string}> */
function af_ordrar_fortnox_posted_lines(array $input): array
{
    $articles = is_array($input['fx_article'] ?? null) ? $input['fx_article'] : [];
    $descs = is_array($input['fx_desc'] ?? null) ? $input['fx_desc'] : [];
    $hws = is_array($input['fx_hw'] ?? null) ? $input['fx_hw'] : [];
    $qtys = is_array($input['fx_qty'] ?? null) ? $input['fx_qty'] : [];
    $prices = is_array($input['fx_price'] ?? null) ? $input['fx_price'] : [];
    $ids = is_array($input['fx_rowid'] ?? null) ? $input['fx_rowid'] : [];
    $roles = is_array($input['fx_role'] ?? null) ? $input['fx_role'] : [];
    $n = max(count($articles), count($descs), count($hws), count($qtys), count($prices), count($ids), count($roles));
    if ($n === 0) {
        $n = 4;
    }
    $lines = [];
    for ($i = 0; $i < $n; $i++) {
        $role = strtolower(trim((string) ($roles[$i] ?? '')));
        if (!in_array($role, ['product', 'extra', 'text'], true)) {
            $role = '';
        }
        $lines[] = [
            'row_id' => trim((string) ($ids[$i] ?? '')),
            'article' => trim((string) ($articles[$i] ?? '')),
            'description' => trim((string) ($descs[$i] ?? '')),
            'housework' => af_ordrar_fortnox_housework_key($hws[$i] ?? ''),
            'qty' => trim((string) ($qtys[$i] ?? '')),
            'price' => trim((string) ($prices[$i] ?? '')),
            'role' => $role,
        ];
    }
    return $lines;
}

/**
 * Vilka fakturarader användaren har handredigerat i formuläret (fx_touched[]).
 *
 * @return list<bool>
 */
function af_ordrar_fortnox_touched_flags(array $input): array
{
    $raw = $input['fx_touched'] ?? [];
    if (!is_array($raw)) {
        $raw = [];
    }
    $out = [];
    for ($i = 0; $i < 4; $i++) {
        $v = strtolower(trim((string) ($raw[$i] ?? '')));
        $out[] = $v !== '' && $v !== '0' && $v !== 'false' && $v !== 'off';
    }
    return $out;
}

/**
 * Tidigare sparade handredigerade rader (index 0–3).
 *
 * @return list<int>
 */
function af_ordrar_fortnox_manual_indexes(array $row): array
{
    $raw = $row['fortnox_manual_rows'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $i) {
        $n = (int) $i;
        if ($n >= 0 && $n < 4) {
            $out[] = $n;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Kalkylens rader för nytt Att betala, men handredigerade rader lämnas.
 *
 * @param list<array{row_id:string,article:string,description:string,housework:string,qty:string,price:string}> $posted
 * @param list<array{row_id:string,article:string,description:string,housework:string,qty:string,price:string}> $formula
 * @param list<bool> $touched
 * @param list<int> $manual
 * @return array{lines:list<array{row_id:string,article:string,description:string,housework:string,qty:string,price:string}>,manual:list<int>}
 */
function af_ordrar_fortnox_keep_manual_editor_lines(array $posted, array $formula, array $touched, array $manual): array
{
    $empty = ['row_id' => '', 'article' => '', 'description' => '', 'housework' => '', 'qty' => '', 'price' => ''];
    $lines = [];
    $kept = [];
    for ($i = 0; $i < 4; $i++) {
        $post = isset($posted[$i]) && is_array($posted[$i]) ? $posted[$i] : $empty;
        $form = isset($formula[$i]) && is_array($formula[$i]) ? $formula[$i] : $empty;
        $keep = (!empty($touched[$i]) || in_array($i, $manual, true))
            && !af_ordrar_fortnox_line_blank($post);
        if ($keep) {
            $lines[] = $post;
            $kept[] = $i;
            continue;
        }
        if (!af_ordrar_fortnox_line_blank($form)) {
            $rid = trim((string) ($post['row_id'] ?? ''));
            if ($rid !== '') {
                $form['row_id'] = $rid;
            }
            $lines[] = $form;
            continue;
        }
        $lines[] = $post;
    }
    return ['lines' => $lines, 'manual' => $kept];
}

/**
 * Produktens rader från Att betala, tillägg och textrader ovanpå.
 * En produktrad får formelns pris och antal. Benämning och rad-id följer med.
 * En rad utan roll som inte matchar en formelrad lämnas. Bara tillägg och textrader ligger kvar ovanpå.
 *
 * @param list<array<string,mixed>> $posted
 * @param list<array<string,mixed>> $formula
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_compose_invoice_lines(array $posted, array $formula): array
{
    $formula = array_values(array_filter($formula, static function ($line): bool {
        return is_array($line) && !af_ordrar_fortnox_line_blank($line);
    }));
    $used = [];
    $rest = [];
    $productQueue = [];
    foreach ($posted as $line) {
        if (!is_array($line) || af_ordrar_fortnox_line_blank($line)) {
            continue;
        }
        $role = (string) ($line['role'] ?? '');
        if ($role === 'text' || ($role === '' && af_ordrar_fortnox_line_is_text($line))) {
            $line['role'] = 'text';
            $rest[] = $line;
            continue;
        }
        if ($role === 'extra') {
            $rest[] = $line;
            continue;
        }
        if ($role === 'product') {
            $productQueue[] = $line;
            continue;
        }
        $hit = af_ordrar_fortnox_match_formula_line($line, $formula, $used);
        if ($hit === null) {
            continue;
        }
        $used[$hit] = $line;
    }
    $out = [];
    $queue = 0;
    foreach ($formula as $i => $form) {
        $src = $used[$i] ?? null;
        if ($src === null && isset($productQueue[$queue])) {
            $src = $productQueue[$queue];
            $queue++;
        }
        if (is_array($src)) {
            $rid = trim((string) ($src['row_id'] ?? ''));
            if ($rid !== '') {
                $form['row_id'] = $rid;
            }
            $desc = trim((string) ($src['description'] ?? ''));
            if ($desc !== '') {
                $form['description'] = $desc;
            }
        }
        $form['role'] = 'product';
        if (trim((string) ($form['qty'] ?? '')) === '') {
            $form['qty'] = '1';
        }
        $out[] = $form;
    }
    foreach ($rest as $line) {
        if ((string) ($line['role'] ?? '') === 'extra' && af_ordrar_fortnox_line_impersonates_product($line, array_merge($formula, $out))) {
            $name = trim((string) ($line['description'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($line['article'] ?? ''));
            }
            if ($name === '') {
                $name = 'raden';
            }
            // Träffen kan vara artikelnumret (t.ex. bolagets batteriartikel på en Bottenplatta-rad). Då hjälper inte ett nytt namn.
            $article = trim((string) ($line['article'] ?? ''));
            $sameName = af_ordrar_fortnox_line_impersonates_product(['description' => (string) ($line['description'] ?? '')], array_merge($formula, $out));
            if (!$sameName && $article !== '') {
                throw new InvalidArgumentException('Tilläggsraden ' . $name . ' är en produktrad: den har samma artikelnummer (' . $article . ') som en produktrad. Byt eller töm artikeln på tilläggsraden, eller ta bort raden.');
            }
            throw new InvalidArgumentException('Tilläggsraden ' . $name . ' är en produktrad. Ändra benämningen eller ta bort raden.');
        }
        $out[] = $line;
    }

    return $out;
}

/** @param array<string,mixed> $line */
function af_ordrar_fortnox_line_is_text(array $line): bool
{
    return trim((string) ($line['description'] ?? '')) !== ''
        && trim((string) ($line['price'] ?? '')) === ''
        && trim((string) ($line['qty'] ?? '')) === ''
        && trim((string) ($line['article'] ?? '')) === '';
}

/**
 * @param array<string,mixed> $line
 * @param list<array<string,mixed>> $formula
 * @param array<int,array<string,mixed>> $used
 */
function af_ordrar_fortnox_match_formula_line(array $line, array $formula, array &$used): ?int
{
    $desc = af_ordrar_fortnox_fold((string) ($line['description'] ?? ''));
    if ($desc === '') {
        return null;
    }
    foreach ($formula as $i => $form) {
        if (isset($used[$i]) || !is_array($form)) {
            continue;
        }
        if (af_ordrar_fortnox_fold((string) ($form['description'] ?? '')) === $desc) {
            $used[$i] = $line;

            return $i;
        }
    }

    return null;
}

function af_ordrar_fortnox_fold(string $value): string
{
    $value = preg_replace('/\p{Cf}+/u', '', $value) ?? $value;
    $value = preg_replace('/\p{Z}+/u', ' ', $value) ?? $value;
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    $value = trim($value);
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($value, 'UTF-8');
    }

    return strtolower($value);
}

/**
 * En tilläggsrad får inte återskapa en produktrad via benämning eller artikelnummer.
 *
 * @param array<string,mixed> $line
 * @param list<array<string,mixed>> $formula
 */
function af_ordrar_fortnox_line_impersonates_product(array $line, array $formula): bool
{
    $desc = af_ordrar_fortnox_fold((string) ($line['description'] ?? ''));
    $article = af_ordrar_fortnox_fold((string) ($line['article'] ?? ''));
    foreach ($formula as $form) {
        if (!is_array($form) || af_ordrar_fortnox_line_blank($form)) {
            continue;
        }
        $formDesc = af_ordrar_fortnox_fold((string) ($form['description'] ?? ''));
        $formArticle = af_ordrar_fortnox_fold((string) ($form['article'] ?? ''));
        if ($desc !== '' && $formDesc !== '' && $desc === $formDesc) {
            return true;
        }
        if ($article !== '' && $formArticle !== '' && $article === $formArticle) {
            return true;
        }
    }

    return false;
}

/**
 * Produktens rader från Att betala. Klientens pris, antal och husarbete används inte.
 *
 * @param array<string,mixed> $row
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_formula_editor_lines(array $row, int $amount): array
{
    $kind = (af_ordrar_sibling('purchase_normalize_kind') !== null)
        ? (string) (af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? '') ?? '')
        : '';
    if (!in_array($kind, ['laddbox', 'batteri', 'sol'], true) || $amount <= 0) {
        throw new InvalidArgumentException('Produktraderna kunde inte räknas fram från Att betala.');
    }
    if (!function_exists('flow_offert_rows_for_payable')) {
        require_once FLOW_ROOT . '/src/offert.php';
    }
    $logical = flow_offert_rows_for_payable($kind, $amount, (string) ($row['install_what'] ?? ''), $row);
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $formula = (new FortnoxAPI(af_ordrar_fortnox_account($row['company'] ?? null)))->kopRowsFromLogical($logical);
    $lines = [];
    foreach (af_ordrar_fortnox_editor_lines($formula) as $line) {
        if (!is_array($line) || af_ordrar_fortnox_line_blank($line)) {
            continue;
        }
        $line['role'] = 'product';
        $lines[] = $line;
    }
    if ($lines === []) {
        throw new InvalidArgumentException('Produktraderna kunde inte räknas fram från Att betala.');
    }

    return $lines;
}

/**
 * Negativt à-pris eller antal är inte en rabatt. Tomt à-pris med husarbete
 * blir inte en nollrad. Tomt à-pris utan husarbete blir en textrad.
 *
 * @param list<array<string,mixed>> $lines
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_normalize_extra_lines(array $lines): array
{
    foreach ($lines as $i => $line) {
        if (!is_array($line) || (string) ($line['role'] ?? '') !== 'extra' || af_ordrar_fortnox_line_blank($line)) {
            continue;
        }
        af_ordrar_fortnox_assert_extra_line($line);
        $priceRaw = trim((string) ($line['price'] ?? ''));
        $qtyRaw = trim((string) ($line['qty'] ?? ''));
        $article = trim((string) ($line['article'] ?? ''));
        $hw = af_ordrar_fortnox_housework_key($line['housework'] ?? '');
        if ($priceRaw === '' && $hw === '' && $article === '' && $qtyRaw === '') {
            $lines[$i]['role'] = 'text';
            $lines[$i]['price'] = '';
            $lines[$i]['qty'] = '';
            $lines[$i]['housework'] = '';
        }
    }

    return $lines;
}

/** @param array<string,mixed> $line */
function af_ordrar_fortnox_assert_extra_line(array $line): void
{
    if ((string) ($line['role'] ?? '') !== 'extra') {
        return;
    }
    $priceRaw = trim((string) ($line['price'] ?? ''));
    $hw = af_ordrar_fortnox_housework_key($line['housework'] ?? '');
    if (af_ordrar_fortnox_qty_is_negative($line['qty'] ?? '')) {
        throw new InvalidArgumentException('Antal på en tilläggsrad kan inte vara negativt.');
    }
    if ($priceRaw !== '' && af_ordrar_fortnox_unit_price($priceRaw) < 0) {
        throw new InvalidArgumentException('À-pris på en tilläggsrad kan inte vara negativt.');
    }
    $unit = $priceRaw === '' ? 0.0 : af_ordrar_fortnox_unit_price($priceRaw);
    if ($hw !== '' && $unit <= 0.0) {
        throw new InvalidArgumentException('En rad med husarbete måste ha ett à-pris större än noll.');
    }
}

/**
 * Märk sparade rader: produkt när benämningen finns i formeln, textrad utan pris, annars tillägg.
 *
 * @param list<array<string,mixed>> $lines
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_classify_lines(array $open, array $lines): array
{
    $stored = $open['fortnox_line_roles'] ?? null;
    if (is_array($stored) && count($stored) === count($lines) && $lines !== []) {
        foreach ($lines as $i => $line) {
            if (!is_array($line)) {
                continue;
            }
            $role = (string) ($stored[$i] ?? '');
            $lines[$i]['role'] = in_array($role, ['product', 'extra', 'text'], true) ? $role : 'extra';
        }

        return $lines;
    }
    $formula = [];
    $kind = (af_ordrar_sibling('purchase_normalize_kind') !== null)
        ? (string) (af_ordrar_sibling_call('purchase_normalize_kind', $open['kind'] ?? '') ?? '')
        : '';
    $price = function_exists('af_ordrar_att_betala_amount') ? af_ordrar_att_betala_amount($open) : 0;
    if ($price > 0 && in_array($kind, ['laddbox', 'batteri', 'sol'], true) && function_exists('flow_offert_rows_for_payable')) {
        try {
            $logical = flow_offert_rows_for_payable($kind, $price, (string) ($open['install_what'] ?? ''), $open);
            if (!class_exists('FortnoxAPI')) {
                require_once FLOW_ROOT . '/src/fortnox.php';
            }
            $formula = af_ordrar_fortnox_editor_lines((new FortnoxAPI(af_ordrar_fortnox_account($open['company'] ?? null)))->kopRowsFromLogical($logical));
        } catch (Throwable) {
            $formula = [];
        }
    }
    $used = [];
    foreach ($lines as $i => $line) {
        if (!is_array($line)) {
            continue;
        }
        if (($line['role'] ?? '') === 'text' || af_ordrar_fortnox_line_is_text($line)) {
            $lines[$i]['role'] = 'text';
            continue;
        }
        if (af_ordrar_fortnox_line_blank($line)) {
            $lines[$i]['role'] = '';
            continue;
        }
        $hit = af_ordrar_fortnox_match_formula_line($line, $formula, $used);
        $lines[$i]['role'] = $hit === null ? 'extra' : 'product';
    }

    return $lines;
}

/**
 * @param list<array<string,mixed>> $lines
 * @return list<string>
 */
function af_ordrar_fortnox_line_roles(array $lines): array
{
    $roles = [];
    foreach ($lines as $line) {
        if (!is_array($line) || af_ordrar_fortnox_line_blank($line)) {
            continue;
        }
        $role = (string) ($line['role'] ?? '');
        $roles[] = in_array($role, ['product', 'extra', 'text'], true) ? $role : 'extra';
    }

    return $roles;
}

/**
 * Kunden betalar = radsumma minus grön teknik, med taket över alla rader.
 * Skär lagring, sedan solceller, sedan laddbox.
 *
 * @param list<array<string,mixed>> $lines
 * @return array{gross:int,by_type:array<string,int>,full_by_type:array<string,int>,deduction:int,full_deduction:int,cap:int,cap_cut:int,customer:int,people:int,splits:list<list<array{WorkType:string,AskedAmount:int}>>}
 */
function af_ordrar_fakturering_quote(array $lines, int $people): array
{
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $people = max(1, $people);
    $normalized = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $row = af_ordrar_fakturering_quote_row($line);
        if ($row !== null) {
            $normalized[] = $row;
        }
    }
    $gross = 0.0;
    foreach ($normalized as $row) {
        $price = isset($row['Price']) && is_numeric($row['Price']) ? (float) $row['Price'] : 0.0;
        $qtyRaw = $row['DeliveredQuantity'] ?? 1;
        if (is_string($qtyRaw)) {
            $qtyRaw = str_replace(',', '.', trim($qtyRaw));
        }
        $qty = is_numeric($qtyRaw) ? (float) $qtyRaw : 1.0;
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $gross += $price * $qty;
    }
    $bases = FortnoxAPI::houseworkBases($normalized);
    $full = FortnoxAPI::greenTechPossibleByType($bases);
    $clamped = FortnoxAPI::greenTechClampToPeopleCap($full, $people);
    $fullSum = (int) array_sum($full);
    $deduction = (int) array_sum($clamped);
    $cap = FortnoxAPI::greenTechPeopleCap($people);

    return [
        'gross' => (int) round($gross),
        'by_type' => $clamped,
        'full_by_type' => $full,
        'deduction' => $deduction,
        'full_deduction' => $fullSum,
        'cap' => $cap,
        'cap_cut' => max(0, $fullSum - $deduction),
        'customer' => (int) round($gross) - $deduction,
        'people' => $people,
        'splits' => FortnoxAPI::greenTechSplitsFromTypes($clamped, $people),
    ];
}

/**
 * Sammanfattningen och raderna som skrivs till Fortnox ska vara samma kronor.
 *
 * @param list<array<string,mixed>> $lines
 * @param list<array<string,mixed>> $payload
 */
function af_ordrar_fakturering_assert_payload_matches(array $lines, array $payload, int $people): void
{
    $left = af_ordrar_fakturering_quote($lines, $people);
    $right = af_ordrar_fakturering_quote($payload, $people);
    if ($left['customer'] !== $right['customer'] || $left['gross'] !== $right['gross'] || $left['deduction'] !== $right['deduction']) {
        throw new InvalidArgumentException(
            'Sammanfattningen och fakturaunderlaget skiljer sig. Kunden betalar '
            . af_ordrar_sibling_call('order_kr', $left['customer']) . ' kr i sammanfattningen och '
            . af_ordrar_sibling_call('order_kr', $right['customer']) . ' kr i underlaget.'
        );
    }
}

/** @param array<string,mixed> $line @return array<string,mixed>|null */
function af_ordrar_fakturering_quote_row(array $line): ?array
{
    if (($line['role'] ?? '') === 'text') {
        return null;
    }
    if (isset($line['Description']) && !array_key_exists('Price', $line) && !array_key_exists('DeliveredQuantity', $line) && !array_key_exists('OrderedQuantity', $line)) {
        return null;
    }
    if (isset($line['Price']) || array_key_exists('HouseWorkType', $line)) {
        if (!isset($line['Price']) || !is_numeric($line['Price'])) {
            return null;
        }

        return $line;
    }
    if (af_ordrar_fortnox_line_blank($line) || trim((string) ($line['price'] ?? '')) === '') {
        return null;
    }

    return af_ordrar_fx_payable_row($line);
}

/**
 * Innan Fortnox anropas: sammanfattningens belopp ska vara det raderna ger.
 *
 * @param list<array<string,mixed>> $lines
 */
/**
 * Formulärets kontroller, innan Fortnox rörs. Exporten har inget formulär
 * och anropar inte den här.
 *
 * @param array<string,mixed> $row
 * @param array<string,mixed> $input
 */
function af_ordrar_fakturering_guard_form(array $row, array $input): void
{
    $edited = af_ordrar_fortnox_posted_lines($input);
    $closed = af_ordrar_sibling_call('ordrar_has_invoice', $row) || !empty($row['allt_klart']);
    $postedPrice = $closed ? null : af_ordrar_att_betala_posted($input);
    $kind = (string) (af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? '') ?? '');
    $amount = ($postedPrice !== null && $postedPrice > 0) ? $postedPrice : af_ordrar_att_betala_amount($row);
    if (in_array($kind, ['laddbox', 'batteri', 'sol'], true) && $amount > 0) {
        $priced = $row;
        $priced['pris'] = $amount;
        $priced['kundpris'] = $amount;
        $edited = af_ordrar_fortnox_compose_invoice_lines(
            $edited,
            af_ordrar_fortnox_formula_editor_lines($priced, $amount)
        );
    }
    $edited = af_ordrar_fortnox_normalize_extra_lines($edited);
    $stored = is_array($row['fortnox_order_rows'] ?? null) ? $row['fortnox_order_rows'] : [];
    $prospective = af_ordrar_fortnox_merge_order_rows($stored, $edited);
    af_ordrar_fakturering_assert_payload_matches($edited, $prospective, af_ordrar_fx_people($row));
    af_ordrar_fakturering_assert_summary($edited, $row, $input);
    if ($prospective !== []) {
        $exportInput = af_ordrar_fortnox_payload($row);
        FortnoxAPI::assertGreenTechPayload($exportInput, $prospective);
    }
}

function af_ordrar_fakturering_assert_summary(array $lines, array $row, array $input): void
{
    $quote = af_ordrar_fakturering_quote($lines, af_ordrar_fx_people($row));
    $pays = af_ordrar_sibling_call('order_kr', $quote['customer']) . ' kr';
    if (!array_key_exists('fx_kund_betalar', $input) || trim((string) $input['fx_kund_betalar']) === '') {
        throw new InvalidArgumentException('Sammanfattningen saknas. Kunden betalar ' . $pays . '.');
    }
    $raw = trim((string) $input['fx_kund_betalar']);
    $want = af_ordrar_att_betala_parse($raw);
    if ($want === null || $want !== $quote['customer']) {
        $shown = $want === null ? $raw : af_ordrar_sibling_call('order_kr', $want) . ' kr';
        throw new InvalidArgumentException('Sammanfattningen stämmer inte. Kunden betalar ' . $pays . ', inte ' . $shown . '.');
    }
}

/**
 * Sammanfattning innan fakturan skapas. Samma quote som servern kontrollerar.
 *
 * @param list<array<string,mixed>> $lines
 */
function af_ordrar_fakturering_summary_html(array $open, array $lines): string
{
    $people = af_ordrar_fx_people($open);
    $quote = af_ordrar_fakturering_quote($lines, $people);
    $choices = af_ordrar_fortnox_housework_choices();
    $rows = '';
    foreach ($lines as $line) {
        if (!is_array($line) || af_ordrar_fortnox_line_blank($line)) {
            continue;
        }
        $name = trim((string) ($line['description'] ?? ''));
        if ($name === '') {
            $name = 'Rad';
        }
        if (($line['role'] ?? '') === 'text' || af_ordrar_fortnox_line_is_text($line)) {
            $rows .= '<li><span>' . e($name) . '</span><span>Textrad</span></li>';
            continue;
        }
        $hw = $choices[(string) ($line['housework'] ?? '')] ?? '';
        $sum = af_ordrar_fortnox_line_sum_text($line);
        $rows .= '<li><span>' . e($name) . ($hw !== '' ? '<small>' . e($hw) . '</small>' : '') . '</span><span>' . e($sum !== '' ? $sum : '–') . '</span></li>';
    }
    $types = '';
    foreach (FortnoxAPI::greenTechRates() as $type => $_rate) {
        $amount = (int) ($quote['by_type'][$type] ?? 0);
        $full = (int) ($quote['full_by_type'][$type] ?? 0);
        if ($amount <= 0 && $full <= 0) {
            continue;
        }
        $label = $choices[$type] ?? $type;
        $types .= '<li><span>' . e($label) . '</span><span>' . e(af_ordrar_sibling_call('order_kr', $amount) . ' kr') . '</span></li>';
    }
    if ($types === '') {
        $types = '<li><span>Ingen grön teknik</span><span>0 kr</span></li>';
    }
    $names = [];
    if (af_ordrar_sibling('ordrar_applicant_people') !== null) {
        foreach (af_ordrar_sibling_call('ordrar_applicant_people', $open) as $person) {
            if (!is_array($person)) {
                continue;
            }
            $name = trim((string) ($person['name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
    }
    while (count($names) < $people) {
        $names[] = 'Sökande ' . (count($names) + 1);
    }
    $persons = '';
    foreach ($quote['splits'] as $i => $split) {
        $bits = [];
        foreach ($split as $amount) {
            if (!is_array($amount)) {
                continue;
            }
            $label = $choices[(string) ($amount['WorkType'] ?? '')] ?? (string) ($amount['WorkType'] ?? '');
            $bits[] = $label . ' ' . af_ordrar_sibling_call('order_kr', (int) ($amount['AskedAmount'] ?? 0)) . ' kr';
        }
        $who = $names[$i] ?? ('Sökande ' . ($i + 1));
        $persons .= '<li><span>' . e($who) . '</span><span>' . e($bits === [] ? '0 kr' : implode(' · ', $bits)) . '</span></li>';
    }
    $capEach = FortnoxAPI::greenTechPersonCap();
    $capText = 'Tak ' . af_ordrar_sibling_call('order_kr', $capEach) . ' kr per sökande';
    if ($people > 1) {
        $capText .= ' · ' . af_ordrar_sibling_call('order_kr', $quote['cap']) . ' kr tillsammans';
    }
    $note = '';
    if ($quote['cap_cut'] > 0) {
        $note = 'Taket ' . af_ordrar_sibling_call('order_kr', $capEach) . ' kr per sökande är nått. Grön teknik sänktes med '
            . af_ordrar_sibling_call('order_kr', $quote['cap_cut']) . ' kr, i ordningen lagring, solceller och laddbox.';
        $productOnly = [];
        foreach ($lines as $line) {
            if (is_array($line) && ($line['role'] ?? '') === 'product') {
                $productOnly[] = $line;
            }
        }
        if ($productOnly !== []) {
            $alone = af_ordrar_fakturering_quote($productOnly, $people);
            if ($alone['cap_cut'] === 0) {
                $note .= ' Tilläggsraderna gör att taket binder.';
            }
        }
    }
    $productPay = function_exists('af_ordrar_att_betala_amount') ? af_ordrar_att_betala_amount($open) : 0;

    return '<div class="v3-fxsum" data-v3-fx-summary>'
        . '<h3>Sammanfattning</h3>'
        . '<p class="v3-help">Fakturan skapas i Fortnox när du bekräftar. Inget skickas till kunden.</p>'
        . '<ul class="v3-fxsum-list" data-v3-fx-rows>' . $rows . '</ul>'
        . '<h4>Grön teknik</h4><ul class="v3-fxsum-list" data-v3-fx-types>' . $types . '</ul>'
        . '<h4>Per sökande</h4><ul class="v3-fxsum-list" data-v3-fx-people>' . $persons . '</ul>'
        . '<p class="v3-help" data-v3-fx-cap>' . e($capText) . '</p>'
        . ($note !== '' ? '<p class="v3-alert" data-v3-fx-capnote>' . e($note) . '</p>' : '<p class="v3-alert" data-v3-fx-capnote hidden></p>')
        . '<p class="v3-fxsum-pay"><span>Att betala, produkt</span><strong data-v3-fx-product>' . e($productPay > 0 ? af_ordrar_sibling_call('order_kr', $productPay) . ' kr' : '–') . '</strong></p>'
        . '<p class="v3-fxsum-pay is-due"><span>Kunden betalar</span><strong data-v3-fx-due>' . e(af_ordrar_sibling_call('order_kr', $quote['customer']) . ' kr') . '</strong></p>'
        . '<input type="hidden" name="fx_kund_betalar" value="' . (int) $quote['customer'] . '" data-v3-kund-hidden>'
        . '</div>';
}

/**
 * Kort text om vilka rader som ändrades (benämning gammalt → nytt pris).
 *
 * @param list<array{row_id?:string,article?:string,description?:string,housework?:string,qty?:string,price?:string}> $before
 * @param list<array{row_id?:string,article?:string,description?:string,housework?:string,qty?:string,price?:string}> $after
 */
function af_ordrar_fortnox_editor_change_text(array $before, array $after): string
{
    $bits = [];
    for ($i = 0; $i < 4; $i++) {
        $b = isset($before[$i]) && is_array($before[$i]) ? $before[$i] : [];
        $a = isset($after[$i]) && is_array($after[$i]) ? $after[$i] : [];
        $bp = trim((string) ($b['price'] ?? ''));
        $ap = trim((string) ($a['price'] ?? ''));
        $bd = trim((string) ($b['description'] ?? ''));
        $ad = trim((string) ($a['description'] ?? ''));
        if ($bp === $ap && $bd === $ad) {
            continue;
        }
        $name = $ad !== '' ? $ad : ($bd !== '' ? $bd : 'Rad ' . ($i + 1));
        if ($bp !== $ap && $bp !== '' && $ap !== '') {
            $bits[] = $name . ' ' . $bp . ' → ' . $ap;
        } elseif ($bd !== $ad) {
            $from = $bd !== '' ? $bd : 'tom';
            $to = $ad !== '' ? $ad : 'tom';
            $bits[] = $from . ' → ' . $to;
        }
    }
    return implode(' · ', $bits);
}

/**
 * @return 'makulera'|'kreditera'|'already'|'booked'
 */
function af_ordrar_faktura_void_plan(array $invoice, string $mode): string
{
    $inv = is_array($invoice['Invoice'] ?? null) ? $invoice['Invoice'] : $invoice;
    if (!empty($inv['Cancelled'])) {
        return 'already';
    }
    if ($mode === 'makulera' && !empty($inv['Booked'])) {
        return 'booked';
    }

    return $mode === 'kreditera' ? 'kreditera' : 'makulera';
}

function af_ordrar_fortnox_credit_number(array $payload): string
{
    $inv = is_array($payload['Invoice'] ?? null) ? $payload['Invoice'] : $payload;
    if (!is_array($inv)) {
        return '';
    }
    foreach (['DocumentNumber', 'InvoiceNumber', 'GivenNumber'] as $key) {
        $value = trim((string) ($inv[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function af_ordrar_faktura_void(array $input, string $mode): array
{
    $row = af_ordrar_sibling_call('order_require', (int) ($input['id'] ?? 0));
    $number = af_ordrar_sibling_call('order_invoice_number', $row);
    if ($number === '') {
        throw new InvalidArgumentException('Ingen faktura att ändra.');
    }
    if ($mode === 'kreditera' && trim((string) ($row['fortnox_credit_invoice'] ?? '')) !== '') {
        throw new InvalidArgumentException('Fakturan är redan krediterad.');
    }
    if ($mode === 'makulera' && !empty($row['fortnox_invoice_cancelled'])) {
        throw new InvalidArgumentException('Fakturan är redan makulerad.');
    }
    $api = af_ordrar_fortnox_api_for($row);
    $plan = af_ordrar_faktura_void_plan($api->getInvoice($number), $mode);
    if ($plan === 'already') {
        throw new InvalidArgumentException('Fakturan är redan makulerad.');
    }
    if ($plan === 'booked') {
        throw new InvalidArgumentException('Fakturan är bokförd. Kreditera i stället.');
    }
    $creditNo = '';
    if ($plan === 'kreditera') {
        $made = $api->creditInvoice($number);
        $omsattning = __DIR__ . '/../kontakter_omsattning.php';
        if (is_file($omsattning)) {
            require_once $omsattning;
            flow_omsattning_note_invoice($row['company'] ?? null, is_array($made) ? $made : []);
        }
        $creditNo = af_ordrar_fortnox_credit_number(is_array($made) ? $made : []);
        if ($creditNo === '' || $creditNo === $number) {
            $ref = '';
            $inv = is_array($made['Invoice'] ?? null) ? $made['Invoice'] : [];
            $ref = trim((string) ($inv['CreditInvoiceReference'] ?? $inv['DocumentNumber'] ?? ''));
            $creditNo = $ref !== '' && $ref !== $number ? $ref : $creditNo;
        }
    } else {
        $api->cancelInvoice($number);
        $omsattning = __DIR__ . '/../kontakter_omsattning.php';
        if (is_file($omsattning)) {
            require_once $omsattning;
            flow_omsattning_note_cancelled($row['company'] ?? null, $number);
        }
    }
    $id = (int) ($row['reminder_id'] ?? 0);
    $text = $plan === 'kreditera'
        ? 'Faktura krediterad' . ($creditNo !== '' ? ' ' . $creditNo : '')
        : 'Faktura makulerad';
    if ($id > 0 && (af_ordrar_sibling('purchase_patch') !== null)) {
        $saved = af_ordrar_sibling_call('purchase_patch', $id, static function (array $current) use ($plan, $creditNo, $text): array {
            if ($plan === 'kreditera') {
                $current['fortnox_credit_invoice'] = $creditNo;
            } else {
                $current['fortnox_invoice_cancelled'] = true;
            }
            if (af_ordrar_sibling('ordrar_activity_append') !== null) {
                $current = af_ordrar_sibling_call('ordrar_activity_append', $current, $text, '', $plan === 'kreditera' ? 'kredit:' . $creditNo : 'makulerad', false);
            }
            $current['updated_at'] = function_exists('flow_now') ? flow_now() : (string) ($current['updated_at'] ?? '');

            return $current;
        });
        if (is_array($saved)) {
            return $saved;
        }
    }
    if ($plan === 'kreditera') {
        $row['fortnox_credit_invoice'] = $creditNo;
    } else {
        $row['fortnox_invoice_cancelled'] = true;
    }

    return (af_ordrar_sibling('purchase_put') !== null) ? af_ordrar_sibling_call('purchase_put', $row) : $row;
}

function af_ordrar_faktura_makulera(array $input): array
{
    return af_ordrar_faktura_void($input, 'makulera');
}

function af_ordrar_faktura_kreditera(array $input): array
{
    return af_ordrar_faktura_void($input, 'kreditera');
}

function af_ordrar_fortnox_api_for(array $row): FortnoxAPI
{
    $apiFile = FLOW_ROOT . '/src/fortnox.php';
    if (!is_file($apiFile)) {
        throw new InvalidArgumentException('Fortnox är inte kopplad på servern.');
    }
    require_once $apiFile;
    if (!is_file(flow_fortnox_config_path()) || !flow_fortnox_tokens_configured()) {
        throw new InvalidArgumentException('Fortnox är inte kopplad på servern.');
    }
    return new FortnoxAPI(af_ordrar_fortnox_account($row['company'] ?? null));
}

/**
 * Order rows for a laddbox/batteri/sol create.
 * Prefer the Fortnox order that was just written. If that read fails, use the
 * same Offert rows as createKopOrder (flow_offert_rows_for_payable via kopOrderRows).
 *
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_capture_rows(array $row): array
{
    $kind = (af_ordrar_sibling('ordrar_ui_kind') !== null) ? af_ordrar_sibling_call('ordrar_ui_kind', $row['kind'] ?? '') : '';
    $captures = $kind === 'laddbox' || $kind === 'batteri' || $kind === 'sol';
    if (!$captures && ((af_ordrar_sibling('ordrar_bekrafta_slutfor') === null) || !af_ordrar_sibling_call('ordrar_bekrafta_slutfor', $row))) {
        return $row;
    }
    $snapshot = [];
    try {
        $snapshot = af_ordrar_fortnox_fetch_order($row);
    } catch (Throwable) {
        $snapshot = [];
    }
    $rows = af_ordrar_fortnox_order_rows($snapshot);
    if ($rows === []) {
        try {
            $rows = af_ordrar_fortnox_formula_order_rows($row);
        } catch (Throwable) {
            return $row;
        }
        $snapshot = ['Order' => ['OrderRows' => $rows]];
    }
    if ($rows === []) {
        return $row;
    }
    $row['fortnox_order_rows'] = $rows;
    $pay = af_ordrar_fortnox_att_betala($snapshot);
    if ($pay !== '') {
        $row['fortnox_att_betala'] = $pay;
    }
    return $row;
}

/**
 * Same stack as Offert → Fortnox. Laddbox: flow_offert_fortnox_kop_rows
 * ((kundpris − 45) × 2 + Framkörning 45). Batteri: h28 + h29 via flow_offert_calc.
 * Sol: Batteri i10, Solpaneler i11, Schablon i15 − i10 − i11.
 *
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_formula_order_rows(array $row): array
{
    $payload = af_ordrar_fortnox_payload($row);
    $kind = (string) ($payload['kind'] ?? '');
    $price = (int) ($payload['price'] ?? 0);
    $what = (string) ($payload['install_what'] ?? '');
    $apiFile = FLOW_ROOT . '/src/fortnox.php';
    if (!class_exists('FortnoxAPI') && is_file($apiFile)) {
        require_once $apiFile;
    }
    if (!class_exists('FortnoxAPI')) {
        throw new InvalidArgumentException('Fortnox-rader saknas.');
    }
    $api = new FortnoxAPI(af_ordrar_fortnox_account($row['company'] ?? null));
    if (!function_exists('flow_offert_rows_for_payable')) {
        require_once FLOW_ROOT . '/src/offert.php';
    }
    $logical = flow_offert_rows_for_payable($kind, $price, $what, $payload);

    return af_fortnox_invoice_lines($api->kopRowsFromLogical($logical), $row);
}

/**
 * Kundens extra eller ändrade fakturarader (krok fortnox_invoice_lines: callable som tar raderna och ordern).
 * Saknas kroken, eller svarar den inte med en lista, gäller raderna som de är.
 *
 * @param list<array<string,mixed>> $rows
 * @param array<string,mixed> $order
 * @return list<array<string,mixed>>
 */
function af_fortnox_invoice_lines(array $rows, array $order): array
{
    if (!flow_ext_has('fortnox_invoice_lines')) {
        return $rows;
    }
    $out = flow_ext('fortnox_invoice_lines', $rows, $order);

    return is_array($out) ? array_values($out) : $rows;
}

function af_ordrar_fortnox_store_rows(array $row, array $orderRows, string $attBetala): void
{
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($id <= 0 || (af_ordrar_sibling('purchase_get') === null) || (af_ordrar_sibling('purchase_put') === null)) {
        return;
    }
    try {
        $current = af_ordrar_sibling_call('purchase_get', $id);
    } catch (Throwable) {
        return;
    }
    if (!is_array($current)) {
        return;
    }
    $current['fortnox_order_rows'] = $orderRows;
    if ($attBetala !== '') {
        $current['fortnox_att_betala'] = $attBetala;
    }
    $current['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    try {
        af_ordrar_sibling_call('purchase_put', $current);
    } catch (Throwable) {
        // Visningen får inte falla om sparningen av hämtade rader misslyckas.
    }
}

function af_ordrar_fortnox_fetch_order(array $row): array
{
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    if ($no === '') {
        return [];
    }
    if (isset($GLOBALS['_FLOW_FORTNOX_ORDER_GET']) && is_callable($GLOBALS['_FLOW_FORTNOX_ORDER_GET'])) {
        $got = ($GLOBALS['_FLOW_FORTNOX_ORDER_GET'])($row);
        return is_array($got) ? $got : [];
    }
    try {
        return af_ordrar_fortnox_api_for($row)->getOrder($no);
    } catch (Throwable $e) {
        $msg = trim($e->getMessage());
        af_ordrar_fortnox_fail($msg, 'Fortnox-ordern kunde inte hämtas.');
    }
}

function af_ordrar_fortnox_formula_rows_or_empty(array $row): array
{
    try {
        return af_ordrar_fortnox_formula_order_rows($row);
    } catch (Throwable) {
        return [];
    }
}

/**
 * @param list<array<string,mixed>> $edited
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_rows_to_write(array $row, array $current, array $edited, bool $fresh): array
{
    $live = af_ordrar_fortnox_order_rows($current);
    if ($fresh) {
        return af_ordrar_fortnox_merge_fresh_rows($live, $edited, af_ordrar_fortnox_formula_rows_or_empty($row));
    }
    return af_ordrar_fortnox_merge_order_rows($live, $edited);
}

function af_ordrar_fortnox_write_lines(array $row, array $edited, bool $fresh = false): array
{
    if (af_ordrar_fortnox_attach_locked($row)) {
        throw new InvalidArgumentException(af_ordrar_fortnox_attach_error());
    }
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    if ($no === '') {
        throw new InvalidArgumentException('Fortnox-order saknas.');
    }
    $blank = true;
    foreach ($edited as $line) {
        if (is_array($line) && !af_ordrar_fortnox_line_blank($line)) {
            $blank = false;
            break;
        }
    }
    if ($blank && !$fresh) {
        return af_ordrar_fortnox_fetch_order($row);
    }
    $current = af_ordrar_fortnox_fetch_order($row);
    $liveRows = af_ordrar_fortnox_order_rows($current);
    $merged = af_ordrar_fortnox_drop_stale_row_ids(
        af_ordrar_fortnox_rows_to_write($row, $current, $edited, $fresh),
        $liveRows
    );
    try {
        if (isset($GLOBALS['_FLOW_FORTNOX_ORDER_PUT']) && is_callable($GLOBALS['_FLOW_FORTNOX_ORDER_PUT'])) {
            $saved = ($GLOBALS['_FLOW_FORTNOX_ORDER_PUT'])($no, $merged, $row);
            return is_array($saved) ? $saved : ['Order' => ['DocumentNumber' => $no, 'OrderRows' => $merged]];
        }
        return af_ordrar_fortnox_api_for($row)->saveOrderRows($no, $merged);
    } catch (Throwable $e) {
        $msg = trim($e->getMessage());
        af_ordrar_fortnox_fail($msg, 'Fortnox-ordern kunde inte uppdateras.', $no);
    }
}

function af_ordrar_fortnox_make_invoice(array $row): array
{
    if (af_ordrar_fortnox_attach_locked($row)) {
        throw new InvalidArgumentException(af_ordrar_fortnox_attach_error());
    }
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    if ($no === '') {
        throw new InvalidArgumentException('Fortnox-order saknas.');
    }
    if (isset($GLOBALS['_FLOW_FORTNOX_INVOICE']) && is_callable($GLOBALS['_FLOW_FORTNOX_INVOICE'])) {
        $made = ($GLOBALS['_FLOW_FORTNOX_INVOICE'])($no, $row);
        $made = is_array($made) ? $made : [];
        $omsattning = __DIR__ . '/../kontakter_omsattning.php';
        if (is_file($omsattning)) {
            require_once $omsattning;
            flow_omsattning_note_invoice($row['company'] ?? null, $made);
        }

        return $made;
    }
    if (isset($GLOBALS['_FLOW_ORDERS_FORTNOX'])) {
        if (!interface_exists('AfOrdersFortnox')) {
            require_once __DIR__ . '/orders/integrations.php';
        }
        $port = $GLOBALS['_FLOW_ORDERS_FORTNOX'];
        if ($port instanceof AfOrdersFortnox) {
            $made = $port->createInvoiceFromOrder($no, $row);
            $made = is_array($made) ? $made : [];
            $omsattning = __DIR__ . '/../kontakter_omsattning.php';
            if (is_file($omsattning)) {
                require_once $omsattning;
                flow_omsattning_note_invoice($row['company'] ?? null, $made);
            }

            return $made;
        }
    }
    try {
        $made = af_ordrar_fortnox_api_for($row)->createInvoiceFromOrder($no);
    } catch (Throwable $e) {
        $msg = trim($e->getMessage());
        af_ordrar_fortnox_fail($msg, 'Fortnox kunde inte skapa fakturan.');
    }
    $made = af_ordrar_fortnox_stamp_delivery($row, is_array($made) ? $made : []);
    $omsattning = __DIR__ . '/../kontakter_omsattning.php';
    if (is_file($omsattning)) {
        require_once $omsattning;
        flow_omsattning_note_invoice($row['company'] ?? null, is_array($made) ? $made : []);
    }

    return $made;
}

/** Fakturan och ordern får bokningens installationsdag som DeliveryDate. */
function af_ordrar_fortnox_stamp_delivery(array $row, array $made): array
{
    $file = __DIR__ . '/../fortnox_leveransdatum.php';
    if (is_file($file)) {
        require_once $file;
    }
    if (function_exists('flow_fortnox_leveransdatum_after_invoice')) {
        $deliveryResult = null;
        try {
            $deliveryResult = flow_fortnox_leveransdatum_after_invoice($row, $made);
        } catch (Throwable $e) {
            $deliveryResult = $e;
        }
        if (af_ordrar_sibling('ordrar_remember_leveransdatum') !== null) {
            af_ordrar_sibling_call('ordrar_remember_leveransdatum', $row, $deliveryResult);
        }
    }
    return $made;
}

/**
 * Beslut för grön teknik när rader ändras.
 * Obegränsad ansökan följer möjlig skattereduktion. Ett lägre belopp som
 * användaren satt lämnas, utom när det nya underlaget inte räcker.
 *
 * @param list<array<string,mixed>> $beforeRows
 * @param list<array<string,mixed>> $afterRows
 * @return array{update:bool,capped:bool,asked:int,mojlig:int,splits:list<list<array{WorkType:string,AskedAmount:int}>>}
 */
function af_ordrar_gt_sync_plan(
    array $beforeRows,
    array $afterRows,
    int $currentAsked,
    int $people,
    bool $hasApplication,
    bool $explicitCap,
    int $storedAsked = 0,
    bool $followsKalkyl = false
): array {
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $people = max(1, $people);
    $beforeBases = FortnoxAPI::houseworkBases($beforeRows);
    $afterBases = FortnoxAPI::houseworkBases($afterRows);
    $beforePossible = FortnoxAPI::greenTechPossible($beforeBases, $people);
    $possible = FortnoxAPI::greenTechPossible($afterBases, $people);
    $slack = max(15, $people * 3);
    $tracksStored = $storedAsked > 0 && abs($currentAsked - $storedAsked) <= $slack;
    $tracksPossible = $hasApplication && $currentAsked + $slack >= $beforePossible && $currentAsked <= $beforePossible + $slack;
    if ($explicitCap && $possible > 0 && $currentAsked + $slack >= $possible && $currentAsked <= $possible + $slack) {
        $explicitCap = false;
    }
    // Raderna är Kalkylens: Att betala = Kundpris kräver hela möjliga
    // skattereduktionen. En gammal lägre ansökan är inget tak.
    if ($followsKalkyl) {
        $explicitCap = false;
    }
    $tracking = $followsKalkyl || !$explicitCap && (
        !$hasApplication
        || $tracksPossible
        || $tracksStored
        || ($beforePossible === 0 && $currentAsked === 0)
    );
    if ($tracking) {
        $target = $possible;
        // Kalkylens Att betala är radsumman minus hela möjliga skattereduktionen.
        // En ansökan en eller ett par kronor under (kronan som drogs per person)
        // ska upp till det beloppet. Exakt träff skrivs inte om.
        $atTarget = $hasApplication && $currentAsked === $possible;
        $update = !$atTarget;
        if (!$hasApplication && $possible <= 0) {
            $update = false;
        }
        $capped = false;
    } else {
        $target = min($currentAsked, $possible);
        $update = $hasApplication && $currentAsked > $possible;
        $capped = true;
    }
    // Nollmål medan grön-teknik-rader finns kvar: behåll ansökan.
    // Annars går synken mot DELETE och Fortnox/UI svarar «kan inte tas bort».
    if ($target <= 0 && $hasApplication && FortnoxAPI::rowsHaveGreenTechHouseWork($afterRows)) {
        return [
            'update' => false,
            'capped' => $capped,
            'asked' => $currentAsked,
            'mojlig' => $possible,
            'splits' => [],
        ];
    }
    return [
        'update' => $update,
        'capped' => $capped,
        'asked' => $target,
        'mojlig' => $possible,
        'splits' => FortnoxAPI::greenTechSplits($afterBases, $people, $target),
    ];
}

/**
 * Kalkylen för ordern, med Kalkylens egna funktioner: raderna
 * (flow_offert_fortnox_kop_rows), sökande och Att betala
 * (flow_offert_rows_att_betala = rader − hela grön teknik).
 * Fakturering räknar inte själv: den jämför och rättar mot detta.
 *
 * @return array{rows:list<array<string,mixed>>,people:int,att_betala:int}|null
 */
function af_ordrar_kalkyl_logical(array $row): ?array
{
    try {
        if (!function_exists('flow_offert_fortnox_kop_rows')) {
            require_once FLOW_ROOT . '/src/offert.php';
        }
        if (!class_exists('FortnoxAPI')) {
            require_once FLOW_ROOT . '/src/fortnox.php';
        }
        $payload = af_ordrar_fortnox_payload($row);
        $kind = (string) ($payload['kind'] ?? '');
        $price = (int) ($payload['price'] ?? 0);
        $rows = flow_offert_fortnox_kop_rows($kind, $price, (string) ($payload['install_what'] ?? ''), $payload);
        $input = flow_offert_input_from_purchase($payload + ['kundpris' => $price], $kind);
        $people = max(1, (int) round((float) ($input['sokande'] ?? 1)));
    } catch (Throwable) {
        return null;
    }
    if ($rows === []) {
        return null;
    }
    return ['rows' => $rows, 'people' => $people, 'att_betala' => flow_offert_rows_att_betala($rows, $people)];
}

/**
 * Fortnox-rader i Kalkylens radformat (price = à-pris × antal, hw bara för
 * grön teknik med husarbete på).
 *
 * @param list<array<string,mixed>> $rows
 * @return list<array{article:string,desc:string,price:int,hw:?string,hours:int}>
 */
function af_ordrar_fortnox_logical_rows(array $rows): array
{
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $rates = FortnoxAPI::greenTechRates();
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r) || !isset($r['Price']) || !is_numeric($r['Price'])) {
            continue;
        }
        $qty = $r['DeliveredQuantity'] ?? $r['OrderedQuantity'] ?? 1;
        $qty = is_string($qty) ? str_replace(',', '.', trim($qty)) : $qty;
        $qty = is_numeric($qty) && (float) $qty > 0 ? (float) $qty : 1.0;
        $type = (string) ($r['HouseWorkType'] ?? '');
        $flag = $r['HouseWork'] ?? true;
        $on = !($flag === false || $flag === 0 || (is_string($flag) && in_array(strtolower(trim($flag)), ['0', 'false', 'no'], true)));
        $out[] = [
            'article' => (string) ($r['ArticleNumber'] ?? ''),
            'desc' => (string) ($r['Description'] ?? ''),
            'price' => (int) round((float) $r['Price'] * $qty),
            'hw' => $on && isset($rates[$type]) ? $type : null,
            'hours' => 0,
        ];
    }
    return $out;
}

/**
 * Följer orderraderna Kalkylen? Att betala på raderna med hela grön teknik
 * (Kalkylens flow_offert_rows_att_betala, Kalkylens sökande) är Kalkylens
 * Att betala ±2 kr (Schablonens avrundning). Då ska ansökan vara hela möjliga
 * beloppet. Hässelby strandväg 47 / 1872 låg kvar på en gammal ansökan
 * 81 706 fast raderna var Kalkylens med möjligt 90 208.
 *
 * @param list<array<string,mixed>> $rows
 */
function af_ordrar_gt_follows_kalkyl(array $row, array $rows): bool
{
    if (af_ordrar_gt_kalkyl_delta($row, $rows) !== null) {
        return true;
    }
    $amount = af_ordrar_att_betala_amount($row);
    if ($amount <= 0 || $rows === []) {
        return false;
    }
    $kalkyl = af_ordrar_kalkyl_logical($row);
    $people = is_array($kalkyl) ? (int) ($kalkyl['people'] ?? 1) : 1;
    if ($people < 1) {
        $people = 1;
    }
    if (!function_exists('flow_offert_rows_match_payable')) {
        require_once FLOW_ROOT . '/src/offert.php';
    }

    return flow_offert_rows_match_payable(af_ordrar_fortnox_logical_rows($rows), $amount, $people);
}

/**
 * Kronor som raderna ligger över Kalkylens Att betala (−2…2), eller null när
 * raderna inte är Kalkylens.
 *
 * @param list<array<string,mixed>> $rows
 */
function af_ordrar_gt_kalkyl_delta(array $row, array $rows): ?int
{
    if ($rows === []) {
        return null;
    }
    $kalkyl = af_ordrar_kalkyl_logical($row);
    if ($kalkyl === null) {
        return null;
    }
    $logical = af_ordrar_fortnox_logical_rows($rows);
    $green = array_filter($logical, static fn ($r) => $r['hw'] !== null && $r['price'] > 0);
    if ($green === []) {
        return null;
    }
    $delta = flow_offert_rows_att_betala($logical, $kalkyl['people']) - $kalkyl['att_betala'];
    return abs($delta) <= 2 ? $delta : null;
}

/**
 * Raderna är Kalkylens men Schablonen (rad utan grön teknik) är en eller två
 * kronor fel, till exempel 7 295 från äldre avrundning mot Kalkylens 7 296.
 * Samma rättning som Kalkylen gör (flow_offert_align_rows_to_att_betala):
 * resten läggs på sista raden utan grön teknik.
 *
 * @param list<array<string,mixed>> $beforeRows
 * @param list<array<string,mixed>> $edited
 * @return list<array<string,mixed>>
 */
function af_ordrar_fortnox_align_edited_to_kalkyl(array $row, array $beforeRows, array $edited): array
{
    $prospective = af_ordrar_fortnox_merge_order_rows($beforeRows, $edited);
    $delta = af_ordrar_gt_kalkyl_delta($row, $prospective);
    if ($delta === null || $delta === 0) {
        return $edited;
    }
    if (!class_exists('FortnoxAPI')) {
        require_once FLOW_ROOT . '/src/fortnox.php';
    }
    $rates = FortnoxAPI::greenTechRates();
    for ($i = count($edited) - 1; $i >= 0; $i--) {
        $line = $edited[$i];
        $price = str_replace([' ', "\u{00a0}", "\u{202f}", ','], ['', '', '', '.'], (string) ($line['price'] ?? ''));
        if ($price === '' || !is_numeric($price) || isset($rates[(string) ($line['housework'] ?? '')])) {
            continue;
        }
        $qty = str_replace(',', '.', (string) ($line['qty'] ?? '1'));
        if ($qty !== '' && (!is_numeric($qty) || abs((float) $qty - 1.0) > 0.0001)) {
            return $edited;
        }
        $edited[$i]['price'] = (string) ((int) round((float) $price) - $delta);
        return $edited;
    }
    return $edited;
}

/**
 * Att betala följer Fortnox. Om skattereduktionen på ordern ännu är den gamla
 * dras skillnaden i ansökt belopp av från TotalToPay.
 *
 * @param array<string,mixed> $order
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_with_asked(array $order, int $previousAsked, int $nextAsked): array
{
    if ($nextAsked === $previousAsked) {
        return $order;
    }
    $wrapped = isset($order['Order']) && is_array($order['Order']);
    $body = af_ordrar_fortnox_order_body($order);
    $tax = isset($body['TaxReduction']) && is_numeric($body['TaxReduction'])
        ? (int) round((float) $body['TaxReduction'])
        : $previousAsked;
    if ($tax === $nextAsked) {
        return $order;
    }
    if (isset($body['TotalToPay']) && is_numeric($body['TotalToPay'])) {
        $body['TotalToPay'] = round((float) $body['TotalToPay'] - ($nextAsked - $previousAsked), 2);
    }
    $body['TaxReduction'] = $nextAsked;
    if ($wrapped) {
        $order['Order'] = $body;
        return $order;
    }
    return $body;
}

/**
 * @param list<array<string,mixed>> $beforeRows
 * @param list<array<string,mixed>> $afterRows
 * @param array<string,mixed> $order
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_sync_gt(array $row, array $beforeRows, array $afterRows, array $order): array
{
    if (isset($GLOBALS['_FLOW_FORTNOX_GT_SYNC']) && is_callable($GLOBALS['_FLOW_FORTNOX_GT_SYNC'])) {
        $out = ($GLOBALS['_FLOW_FORTNOX_GT_SYNC'])($row, $beforeRows, $afterRows, $order);
        return is_array($out) ? $out : ['order' => $order];
    }
    try {
        $api = af_ordrar_fortnox_api_for($row);
        $synced = $api->syncKopTaxReduction($row, $beforeRows, $afterRows, $order);
        return is_array($synced) ? $synced : ['order' => $order];
    } catch (Throwable $e) {
        $message = trim($e->getMessage());
        return ['order' => $order, 'error' => $message !== '' ? $message : 'Grön teknik kunde inte uppdateras.'];
    }
}

/**
 * Sänk grön teknik innan orderraderna skrivs. Fortnox avvisar radskrivningen
 * om ansökan fortfarande är högre än det nya underlaget.
 *
 * @param list<array<string,mixed>> $beforeRows
 * @param list<array<string,mixed>> $afterRows
 * @param array<string,mixed> $order
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_lower_gt_before_write(array $row, array $beforeRows, array $afterRows, array $order): array
{
    if (isset($GLOBALS['_FLOW_FORTNOX_GT_LOWER']) && is_callable($GLOBALS['_FLOW_FORTNOX_GT_LOWER'])) {
        $out = ($GLOBALS['_FLOW_FORTNOX_GT_LOWER'])($row, $beforeRows, $afterRows, $order);
        return is_array($out) ? $out : ['order' => $order, 'update' => false];
    }
    if (!is_file(flow_fortnox_config_path()) || !flow_fortnox_tokens_configured()) {
        return ['order' => $order, 'update' => false];
    }
    try {
        $api = af_ordrar_fortnox_api_for($row);
        $lowered = $api->lowerKopTaxReduction($row, $beforeRows, $afterRows, $order);
        return is_array($lowered) ? $lowered : ['order' => $order, 'update' => false];
    } catch (Throwable $e) {
        $message = trim($e->getMessage());
        return ['order' => $order, 'error' => $message !== '' ? $message : 'Grön teknik kunde inte sänkas.', 'update' => false];
    }
}

/**
 * Skriv hela radlistan till Fortnox-ordern (samma PUT som Spara).
 *
 * @param list<array<string,mixed>> $rows
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_put_rows(array $row, array $rows): array
{
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    if ($no === '') {
        throw new InvalidArgumentException('Fortnox-order saknas.');
    }
    $clean = [];
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        unset($r['Total'], $r['ContributionPercent'], $r['ContributionValue']);
        $clean[] = $r;
    }
    $liveRows = [];
    try {
        $liveRows = af_ordrar_fortnox_order_rows(af_ordrar_fortnox_fetch_order($row));
    } catch (Throwable) {
        $liveRows = [];
    }
    $clean = af_ordrar_fortnox_drop_stale_row_ids($clean, $liveRows);
    try {
        if (isset($GLOBALS['_FLOW_FORTNOX_ORDER_PUT']) && is_callable($GLOBALS['_FLOW_FORTNOX_ORDER_PUT'])) {
            $saved = ($GLOBALS['_FLOW_FORTNOX_ORDER_PUT'])($no, $clean, $row);
            return is_array($saved) ? $saved : ['Order' => ['DocumentNumber' => $no, 'OrderRows' => $clean]];
        }
        return af_ordrar_fortnox_api_for($row)->saveOrderRows($no, $clean);
    } catch (Throwable $e) {
        $msg = trim($e->getMessage());
        af_ordrar_fortnox_fail($msg, 'Fortnox-ordern kunde inte uppdateras.', $no);
    }
}

/**
 * Ny grön teknik-typ (till exempel laddbox på en batteriorder) på en order
 * som redan har ansökan. FortnoxAPI tar bort ansökan, skriver raderna och
 * skapar ansökan igen per person och typ. applies=false när inget behövs.
 *
 * @param list<array<string,mixed>> $afterRows
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_rewrite_new_gt_types(array $row, array $afterRows): array
{
    if (isset($GLOBALS['_FLOW_FORTNOX_GT_REWRITE']) && is_callable($GLOBALS['_FLOW_FORTNOX_GT_REWRITE'])) {
        $out = ($GLOBALS['_FLOW_FORTNOX_GT_REWRITE'])($row, $afterRows);
        return is_array($out) ? $out : ['applies' => false];
    }
    // Tester som stubbar ordernivån (radskrivning eller grön teknik) går den vanliga vägen.
    foreach (['_FLOW_FORTNOX_ORDER_PUT', '_FLOW_FORTNOX_GT_LOWER', '_FLOW_FORTNOX_GT_SYNC'] as $hook) {
        if (isset($GLOBALS[$hook]) && is_callable($GLOBALS[$hook])) {
            return ['applies' => false];
        }
    }
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    if ($no === '' || !is_file(flow_fortnox_config_path()) || !flow_fortnox_tokens_configured()) {
        return ['applies' => false];
    }
    $owners = [];
    try {
        $owners = af_ordrar_fortnox_owners($row);
    } catch (Throwable) {
        $owners = [];
    }
    try {
        return af_ordrar_fortnox_api_for($row)->rewriteRowsWithNewGreenTechTypes($no, $afterRows, $owners, [], trim((string) ($row['fastighetsbeteckning'] ?? '')));
    } catch (Throwable $e) {
        $msg = trim($e->getMessage());
        af_ordrar_fortnox_fail($msg, 'Fortnox-ordern kunde inte uppdateras.', $no);
    }
}

/**
 * Kontroll av Fortnox-ordern (bara läsning): summor, rader och ansökan per person.
 *
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_kontroll(array $row): array
{
    $no = trim((string) ($row['fortnox_order'] ?? ''));
    if ($no === '') {
        return ['ok' => false, 'error' => 'Fortnox-order saknas.'];
    }
    try {
        $api = af_ordrar_fortnox_api_for($row);
        $out = ['ok' => true, 'fortnox_order' => $no] + $api->greenTechReadout($no) + ['ordrar' => af_ordrar_fortnox_kontroll_ordrar($row)];
        $inv = trim((string) ($out['order']['InvoiceReference'] ?? ''));
        if ($inv !== '' && $inv !== '0') {
            try {
                $out['faktura'] = $api->invoiceGreenTechReadout($inv);
            } catch (Throwable $e) {
                $out['faktura'] = ['error' => $e->getMessage()];
            }
        }
        return $out;
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Ordrars sida av kontrollen: det appen har sparat om grön teknik och vad
 * Kalkylen ger för rader. Inga personnummer.
 *
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_kontroll_ordrar(array $row): array
{
    $owners = [];
    try {
        $owners = af_ordrar_fortnox_owners($row);
    } catch (Throwable) {
        $owners = [];
    }
    $out = [
        'kind' => (string) ($row['kind'] ?? ''),
        'pris' => (int) ($row['pris'] ?? 0),
        'kundpris' => (int) ($row['kundpris'] ?? 0),
        'fortnox_price' => af_ordrar_fortnox_price($row),
        'fortnox_gt_asked' => $row['fortnox_gt_asked'] ?? null,
        'fortnox_gt_capped' => !empty($row['fortnox_gt_capped']),
        'fortnox_att_betala' => (string) ($row['fortnox_att_betala'] ?? ''),
        'kalkyl' => is_array($row['kalkyl'] ?? null) ? $row['kalkyl'] : [],
        'vaxelriktare' => (string) ($row['vaxelriktare'] ?? ''),
        'kwh' => (string) ($row['kwh'] ?? ''),
        'owners' => array_map(static fn ($o) => is_array($o) ? (string) ($o['name'] ?? '') : '', $owners),
        'stored_rows' => array_map(static fn ($r) => is_array($r) ? array_intersect_key($r, array_flip(['RowId', 'Description', 'Price', 'HouseWorkType'])) : [], is_array($row['fortnox_order_rows'] ?? null) ? $row['fortnox_order_rows'] : []),
    ];
    try {
        $out['kalkyl_rows'] = array_map(static fn ($r) => is_array($r) ? array_intersect_key($r, array_flip(['Description', 'Price', 'HouseWorkType'])) : [], af_ordrar_fortnox_formula_order_rows($row));
    } catch (Throwable $e) {
        $out['kalkyl_rows_error'] = $e->getMessage();
    }
    return $out;
}

/** Kundpriset som både Bekräfta och Fakturera visar. Ett lagrat belopp. */
function af_ordrar_att_betala_amount(array $row): int
{
    $pris = (int) ($row['pris'] ?? 0);
    if ($pris > 0) {
        return $pris;
    }
    $kund = (int) ($row['kundpris'] ?? 0);
    if ($kund > 0) {
        return $kund;
    }
    return max(0, af_ordrar_fortnox_price($row));
}

function af_ordrar_att_betala_parse(mixed $raw): ?int
{
    if ($raw === null) {
        return null;
    }
    $text = trim((string) $raw);
    if ($text === '') {
        return null;
    }
    if (af_ordrar_sibling('purchase_amount') === null) {
        return null;
    }
    $amount = af_ordrar_sibling_call('purchase_amount', $text);
    if (!is_finite($amount)) {
        return null;
    }
    return (int) round($amount);
}

/**
 * Fältet heter pris i båda stegen. Saknas nyckeln är beloppet orört.
 *
 * @param array<string,mixed> $input
 */
function af_ordrar_att_betala_posted(array $input): ?int
{
    if (!array_key_exists('pris', $input)) {
        return null;
    }
    return af_ordrar_att_betala_parse($input['pris']);
}

/** Tom sträng när beloppet kan faktureras. Annars texten som blockerar Fakturera. */
function af_ordrar_att_betala_error(array $row): string
{
    $kind = (af_ordrar_sibling('purchase_normalize_kind') !== null)
        ? (string) (af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? '') ?? '')
        : '';
    if (!in_array($kind, ['laddbox', 'batteri', 'sol'], true)) {
        return '';
    }
    $amount = af_ordrar_att_betala_amount($row);
    if ($amount <= 0) {
        return '';
    }
    if (!function_exists('flow_offert_rows_for_payable')) {
        require_once FLOW_ROOT . '/src/offert.php';
    }
    try {
        flow_offert_rows_for_payable($kind, $amount, (string) ($row['install_what'] ?? ''), $row);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
}

/** UI: fakturan skapas bara efter att belopp och rader bekräftats. */
function af_ordrar_faktura_confirmed(array $input): bool
{
    $raw = $input['faktura_bekrafta'] ?? '';
    $values = is_array($raw) ? $raw : [$raw];
    foreach ($values as $value) {
        if (in_array(strtolower(trim((string) $value)), ['1', 'ja', 'true'], true)) {
            return true;
        }
    }

    return false;
}

/**
 * Spara är utkast (intent saknas eller save) även om faktura också följer med.
 * Bara ett ensamt intent=faktura skapar faktura.
 */
function af_ordrar_fakturering_intent(array $input): string
{
    $raw = $input['intent'] ?? '';
    $values = is_array($raw) ? $raw : [$raw];
    $sawInvoice = false;
    foreach ($values as $value) {
        $intent = strtolower(trim((string) $value));
        if ($intent === 'save') {
            return 'save';
        }
        if ($intent === 'faktura') {
            $sawInvoice = true;
        }
    }
    if ($sawInvoice || af_ordrar_faktura_confirmed($input)) {
        return 'faktura';
    }

    return '';
}

/**
 * Formuläret i Ordrar skickar rader och sammanfattning. Bokmallens export
 * skickar bara id och intent, och ska fakturera de rader servern redan räknat.
 */
function af_ordrar_fakturering_from_form(array $input): bool
{
    foreach ([
        'faktura_bekrafta',
        'fx_kund_betalar',
        'fx_desc',
        'fx_price',
        'fx_article',
        'fx_role',
        'fx_hw',
        'fx_qty',
        'fx_rowid',
        'fx_touched',
        'pris',
    ] as $key) {
        if (array_key_exists($key, $input)) {
            return true;
        }
    }

    return false;
}

/** Kastar innan någon faktura skapas. Spara går alltid förbi. */
function af_ordrar_fakturering_gate(array $input): void
{
    if (af_ordrar_fakturering_intent($input) !== 'faktura') {
        return;
    }
    if (!af_ordrar_faktura_confirmed($input)) {
        throw new InvalidArgumentException('Bekräfta belopp och rader innan fakturan skapas.');
    }
}

/**
 * En faktura per påminnelse även om två bekräftelser når servern samtidigt.
 * Finns numret redan anropas inte Fortnox igen.
 *
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_make_invoice_once(array $row, bool $forceNew): array
{
    $rid = (int) ($row['reminder_id'] ?? 0);
    $ran = false;
    $run = static function () use ($row, $forceNew, $rid, &$ran): array {
        $ran = true;
        FlowOrdrarLascache::glom(); // efter en eventuell låsväntan: en annan begäran kan ha skapat fakturan
        if (!$forceNew && $rid > 0 && (af_ordrar_sibling('purchase_get') !== null) && (af_ordrar_sibling('order_invoice_number') !== null)) {
            $fresh = af_ordrar_sibling_call('purchase_get', $rid);
            $have = is_array($fresh) ? af_ordrar_sibling_call('order_invoice_number', $fresh) : '';
            if ($have !== '') {
                return ['Invoice' => ['DocumentNumber' => $have], 'Order' => ['InvoiceReference' => $have]];
            }
        }
        $made = af_ordrar_fortnox_make_invoice($row);
        $no = af_ordrar_fortnox_invoice_reference(is_array($made) ? $made : []);
        if ($no !== '' && $rid > 0 && (af_ordrar_sibling('purchase_get') !== null) && (af_ordrar_sibling('purchase_put') !== null)) {
            $stamp = af_ordrar_sibling_call('purchase_get', $rid);
            if (is_array($stamp) && af_ordrar_sibling_call('order_invoice_number', $stamp) === '') {
                $stamp['fortnox_invoice'] = $no;
                if (af_ordrar_sibling('ordrar_stamp_today') !== null) {
                    $stamp = af_ordrar_sibling_call('ordrar_stamp_today', $stamp, 'faktura_skapad');
                }
                $stamp['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
                af_ordrar_sibling_call('purchase_put', $stamp);
            }
        }

        return is_array($made) ? $made : [];
    };
    if ($rid > 0 && (af_ordrar_sibling('ordrar_reminder_effect_lock') !== null)) {
        $made = af_ordrar_sibling_call('ordrar_reminder_effect_lock', $rid, $run);
        if (!$ran) {
            FlowOrdrarLascache::glom(); // låset gav upp utan att köra $run: läsningar före väntan är inte färska
        }

        return is_array($made) ? $made : [];
    }

    return $run();
}

/**
 * Fortnox-order med samma ärendenummer i YourOrderNumber eller ExternalInvoiceReference.
 * Tom sträng om ingen träff. Skapar ingen order.
 */
function af_ordrar_fortnox_find_external_order(array $row): string
{
    if (isset($GLOBALS['_FLOW_FORTNOX_ORDER_FIND']) && is_callable($GLOBALS['_FLOW_FORTNOX_ORDER_FIND'])) {
        return trim((string) ($GLOBALS['_FLOW_FORTNOX_ORDER_FIND'])($row));
    }
    // Skapandet skriver inte ärendenumret i YourOrderNumber, och andra kunders
    // ordrar (t.ex. utbetalningar) kan ha samma siffror. Live-matchning kunde
    // därför koppla och skriva rader på fel kunds order. Avstängd.
    if (empty($GLOBALS['_FLOW_FORTNOX_ORDER_FIND_LIVE'])) {
        return '';
    }
    $needle = (string) (int) ($row['reminder_id'] ?? 0);
    if ($needle === '0') {
        return '';
    }
    try {
        $api = af_ordrar_fortnox_api_for($row);
        if (!method_exists($api, 'listOrders')) {
            return '';
        }
        $list = $api->listOrders(['limit' => 50]);
    } catch (Throwable) {
        return '';
    }
    $seen = 0;
    foreach ($list as $item) {
        if (!is_array($item)) {
            continue;
        }
        if ($seen >= 20) {
            break;
        }
        $seen++;
        $doc = trim((string) ($item['DocumentNumber'] ?? ''));
        if ($doc === '') {
            continue;
        }
        $refs = [
            (string) ($item['YourOrderNumber'] ?? ''),
            (string) ($item['ExternalInvoiceReference1'] ?? ''),
            (string) ($item['ExternalInvoiceReference2'] ?? ''),
        ];
        $hasRef = false;
        foreach ($refs as $ref) {
            if (trim($ref) !== '') {
                $hasRef = true;
            }
            if (trim($ref) === $needle) {
                return $doc;
            }
        }
        if ($hasRef || !method_exists($api, 'getOrder')) {
            continue;
        }
        try {
            $full = $api->getOrder($doc);
        } catch (Throwable) {
            continue;
        }
        $body = isset($full['Order']) && is_array($full['Order']) ? $full['Order'] : $full;
        foreach (['YourOrderNumber', 'ExternalInvoiceReference1', 'ExternalInvoiceReference2'] as $key) {
            if (trim((string) ($body[$key] ?? '')) === $needle) {
                return $doc;
            }
        }
    }

    return '';
}

/** Finns numret lokalt eller i Fortnox med samma referens: återanvänd, skapa inte. */
function af_ordrar_fakturering_reuse_order(array $row): array
{
    if (trim((string) ($row['fortnox_order'] ?? '')) !== '') {
        return $row;
    }
    $found = af_ordrar_fortnox_find_external_order($row);
    if ($found === '') {
        return $row;
    }
    $id = (int) ($row['reminder_id'] ?? 0);
    $row['fortnox_order'] = $found;
    if ($id <= 0 || (af_ordrar_sibling('purchase_patch') === null)) {
        return $row;
    }
    $saved = af_ordrar_sibling_call('purchase_patch', $id, static function (array $fresh) use ($found): array {
        if (trim((string) ($fresh['fortnox_order'] ?? '')) !== '') {
            return $fresh;
        }
        $fresh['fortnox_order'] = $found;

        return $fresh;
    });

    return is_array($saved) ? $saved : $row;
}

/**
 * Formulärets ifyllda rader är redan Kalkylens ordern.
 * Tomma rader och rad-id ingår inte i jämförelsen.
 *
 * @param list<array<string,mixed>> $posted
 * @param list<array<string,mixed>> $kalkyl
 */
function af_ordrar_fortnox_posted_is_kalkyl(array $posted, array $kalkyl, bool $prices = true): bool
{
    $sig = static function (array $lines) use ($prices): array {
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line) || af_ordrar_fortnox_line_blank($line)) {
                continue;
            }
            $price = str_replace([' ', "\u{00a0}", "\u{202f}"], '', trim((string) ($line['price'] ?? '')));
            $qty = trim((string) ($line['qty'] ?? ''));
            if ($qty === '') {
                $qty = '1';
            }
            $hw = af_ordrar_fortnox_housework_key($line['housework'] ?? '');
            // Schablon i formuläret är OTHERCOSTS. Kalkylraden har inget husarbete.
            if ($hw === 'OTHERCOSTS') {
                $hw = '';
            }
            $part = $hw . '|' . $qty . '|' . trim((string) ($line['description'] ?? ''));
            if ($prices) {
                $part .= '|' . $price;
            }
            $out[] = $part;
        }

        return $out;
    };
    $want = $sig($kalkyl);

    return $want !== [] && $sig($posted) === $want;
}

/**
 * Spara/Fakturera. Fortnox-läsningar återanvänds under anropet (FlowOrdrarLascache, src/ordrar_lascache.php, tömd vid varje skrivning):
 * samma order, ansökan och faktura hämtas annars om flera gånger i följd utan skrivning emellan (#1411).
 * Första inträdet lägger sig i cache-scopet och anropar sig själv (ingen ny funktion: fasad- och kedjetesterna räknar dem).
 */
function af_ordrar_save_fakturering(array $input): array
{
    $apiFile = FLOW_ROOT . '/src/fortnox.php';
    if (is_file($apiFile)) {
        require_once $apiFile;
        static $inne = false; // kor() lägger ingen cache när Fortnox inte är live; flaggan hindrar då en andra inpackning
        if (!$inne) {
            $inne = true;
            try {
                return FlowOrdrarLascache::kor(static fn (): array => af_ordrar_save_fakturering($input));
            } finally {
                $inne = false;
            }
        }
    }
    $row = af_ordrar_sibling_call('order_require', (int) ($input['id'] ?? 0));
    if (af_ordrar_fortnox_attach_locked($row)) {
        throw new InvalidArgumentException(af_ordrar_fortnox_attach_error());
    }
    $createInvoice = af_ordrar_fakturering_intent($input) === 'faktura';
    $fromForm = af_ordrar_fakturering_from_form($input);
    if ((af_ordrar_sibling('ordrar_payouts_posted') !== null) && af_ordrar_sibling_call('ordrar_payouts_posted', $input)) {
        $row = af_ordrar_sibling_call('ordrar_payouts_merge', $row, $input);
        $row = af_ordrar_sibling_call('purchase_put', $row);
    }
    if ($createInvoice && $fromForm) {
        af_ordrar_fakturering_guard_form($row, $input);
    }
    $orderId = (int) ($row['reminder_id'] ?? $input['id'] ?? 0);
    $ran = false;
    $ensureOrder = static function () use ($input, $createInvoice, $orderId, &$ran): array {
        $ran = true;
        FlowOrdrarLascache::glom(); // efter en eventuell låsväntan: en annan begäran kan ha skrivit
        if (af_ordrar_sibling('purchase_cache_forget') !== null) {
            af_ordrar_sibling_call('purchase_cache_forget');
        }
        $current = af_ordrar_sibling_call('order_require', $orderId > 0 ? $orderId : (int) ($input['id'] ?? 0));
        // Numret får inte rensas här. En låst eller återställd order ska återanvändas,
        // inte bli en ny Fortnox-order vid varje Spara.
        $current = af_ordrar_fakturering_reuse_order($current);
        if (trim((string) ($current['fortnox_order'] ?? '')) !== '') {
            return $current;
        }
        if (!$createInvoice) {
            return $current;
        }
        if (af_ordrar_sibling('purchase_cache_forget') !== null) {
            af_ordrar_sibling_call('purchase_cache_forget');
        }
        $again = af_ordrar_fakturering_reuse_order(af_ordrar_sibling_call('order_require', (int) ($current['reminder_id'] ?? $orderId)));
        if (trim((string) ($again['fortnox_order'] ?? '')) !== '') {
            return $again;
        }

        return af_ordrar_create_fortnox(['id' => (int) ($again['reminder_id'] ?? $orderId)]);
    };
    if ($orderId > 0 && (af_ordrar_sibling('ordrar_reminder_effect_lock') !== null)) {
        $ensured = af_ordrar_sibling_call('ordrar_reminder_effect_lock', $orderId, $ensureOrder);
        $row = is_array($ensured) ? $ensured : $row;
        if (!$ran) {
            FlowOrdrarLascache::glom(); // som ovan: låset gav upp utan att köra $ensureOrder
        }
    } else {
        $row = $ensureOrder();
    }
    $fresh = false;
    $beforeSnap = [];
    try {
        $beforeSnap = af_ordrar_fortnox_fetch_order($row);
    } catch (Throwable) {
        $stored = is_array($row['fortnox_order_rows'] ?? null) ? $row['fortnox_order_rows'] : [];
        if ($fresh) {
            $stored = af_ordrar_fortnox_forget_row_ids($stored);
        }
        $beforeSnap = ['Order' => ['OrderRows' => $stored]];
    }
    $beforeRows = af_ordrar_fortnox_order_rows($beforeSnap);
    $edited = af_ordrar_fortnox_posted_lines($input);
    $editedPosted = $edited;
    $touched = af_ordrar_fortnox_touched_flags($input);
    $manualIdx = af_ordrar_fortnox_manual_indexes($row);
    $closed = af_ordrar_sibling_call('ordrar_has_invoice', $row) || !empty($row['allt_klart']);
    $postedPrice = $closed ? null : af_ordrar_att_betala_posted($input);
    $rebuilt = false;
    $kind = (string) (af_ordrar_sibling_call('purchase_normalize_kind', $row['kind'] ?? '') ?? '');
    $amount = ($postedPrice !== null && $postedPrice > 0) ? $postedPrice : af_ordrar_att_betala_amount($row);
    if ($fromForm && in_array($kind, ['laddbox', 'batteri', 'sol'], true) && $amount > 0) {
        $priced = $row;
        $priced['pris'] = $amount;
        $priced['kundpris'] = $amount;
        $edited = af_ordrar_fortnox_compose_invoice_lines(
            $editedPosted,
            af_ordrar_fortnox_formula_editor_lines($priced, $amount)
        );
        $rebuilt = true;
        if ($postedPrice !== null && $postedPrice > 0) {
            $row['pris'] = $postedPrice;
            $row['kundpris'] = $postedPrice;
        }
        $changeText = af_ordrar_fortnox_editor_change_text($editedPosted, $edited);
        if ($changeText !== '') {
            $GLOBALS['_FLOW_FAKTURA_CHANGES'] = $changeText . ' Tilläggsrader ligger kvar.';
        }
    } elseif ($postedPrice !== null && $postedPrice > 0 && $postedPrice !== af_ordrar_att_betala_amount($row)) {
        $row['pris'] = $postedPrice;
        $row['kundpris'] = $postedPrice;
    }
    $edited = af_ordrar_fortnox_normalize_extra_lines($edited);
    foreach ($touched as $i => $on) {
        if ($on && $on === true) {
            $manualIdx[] = (int) $i;
        }
    }
    $row['fortnox_manual_rows'] = array_values(array_unique(array_map('intval', $manualIdx)));
    if (!$rebuilt) {
        $edited = af_ordrar_fortnox_align_edited_to_kalkyl($row, $beforeRows, $edited);
    }
    $row['fortnox_line_roles'] = af_ordrar_fortnox_line_roles($edited);
    $prospective = $fresh
        ? af_ordrar_fortnox_merge_fresh_rows($beforeRows, $edited, af_ordrar_fortnox_formula_rows_or_empty($row))
        : af_ordrar_fortnox_merge_order_rows($beforeRows, $edited);
    $prospective = af_ordrar_fortnox_drop_stale_row_ids($prospective, $beforeRows);
    af_ordrar_fakturering_assert_payload_matches($edited, $prospective, af_ordrar_fx_people($row));
    if ($createInvoice && $fromForm) {
        af_ordrar_fakturering_assert_summary($edited, $row, $input);
        if ($prospective !== []) {
            try {
                $exportInput = af_ordrar_fortnox_payload($row);
                FortnoxAPI::assertGreenTechPayload($exportInput, $prospective);
            } catch (InvalidArgumentException $e) {
                throw $e;
            } catch (Throwable $e) {
                $msg = trim($e->getMessage());
                throw new InvalidArgumentException($msg !== '' ? $msg : 'Ordern har grön teknik men underlaget saknar skattereduktion.');
            }
        }
    }
    $rewritten = false;
    if ($prospective !== []) {
        $rewrite = af_ordrar_fortnox_rewrite_new_gt_types($row, $prospective);
        if (!empty($rewrite['applies']) && is_array($rewrite['order'] ?? null)) {
            $rewritten = true;
            $row['fortnox_gt_capped'] = false;
            $row['fortnox_gt_asked'] = (int) ($rewrite['asked'] ?? 0);
        }
    }
    if ($prospective !== [] && !$rewritten) {
        $lowered = af_ordrar_fortnox_lower_gt_before_write($row, $beforeRows, $prospective, $beforeSnap);
        $lowerError = trim((string) ($lowered['error'] ?? ''));
        if ($lowerError !== '') {
            throw new InvalidArgumentException($lowerError);
        }
        if (!empty($lowered['update'])) {
            if (!empty($lowered['capped'])) {
                $row['fortnox_gt_capped'] = true;
            } else {
                $row['fortnox_gt_capped'] = false;
            }
            if (isset($lowered['asked']) && is_numeric($lowered['asked'])) {
                $row['fortnox_gt_asked'] = (int) $lowered['asked'];
            }
        }
    }
    if ($rewritten) {
        // Raderna och ansökan är redan skrivna. Synken jämför mot samma rader.
        $snapshot = $rewrite['order'];
        $afterRows = af_ordrar_fortnox_order_rows($snapshot);
        if ($afterRows === []) {
            $afterRows = $prospective;
        }
        $beforeRows = $afterRows;
    } else {
        $snapshot = af_ordrar_fortnox_write_lines($row, $edited, $fresh);
        $afterRows = af_ordrar_fortnox_order_rows($snapshot);
        if ($afterRows === []) {
            $afterRows = $fresh
                ? af_ordrar_fortnox_merge_fresh_rows($beforeRows, $edited, af_ordrar_fortnox_formula_rows_or_empty($row))
                : af_ordrar_fortnox_merge_order_rows($beforeRows, $edited);
            $body = af_ordrar_fortnox_order_body($snapshot);
            $body['OrderRows'] = $afterRows;
            $snapshot = ['Order' => $body];
        }
    }
    $synced = af_ordrar_fortnox_sync_gt($row, $beforeRows, $afterRows, $snapshot);
    $gtError = trim((string) ($synced['error'] ?? ''));
    if (is_array($synced['order'] ?? null)) {
        $snapshot = $synced['order'];
        $syncedRows = af_ordrar_fortnox_order_rows($snapshot);
        if ($syncedRows !== []) {
            $afterRows = $syncedRows;
        }
    }
    if (!empty($synced['capped'])) {
        $row['fortnox_gt_capped'] = true;
    } else {
        $row['fortnox_gt_capped'] = false;
    }
    if (isset($synced['asked']) && is_numeric($synced['asked'])) {
        $row['fortnox_gt_asked'] = (int) $synced['asked'];
    }
    if ($afterRows !== []) {
        $row['fortnox_order_rows'] = $afterRows;
    }
    $pay = af_ordrar_fortnox_att_betala($snapshot);
    if ($pay !== '') {
        $row['fortnox_att_betala'] = $pay;
    }
    $invoiceNo = af_ordrar_fortnox_invoice_reference($snapshot);
    if ($invoiceNo === '') {
        $invoiceNo = af_ordrar_sibling_call('order_invoice_number', $row);
    }
    $forceNew = !empty($input['force_new']);
    $madeInvoice = false;
    if ($createInvoice && ($invoiceNo === '' || $forceNew)) {
        $guardRows = $afterRows;
        try {
            $exportInput = af_ordrar_fortnox_payload($row);
            if ($guardRows === []) {
                $plan = af_ordrar_fortnox_api_for($row)->kopExportPlan($exportInput);
                $guardRows = is_array($plan['order']['OrderRows'] ?? null) ? $plan['order']['OrderRows'] : [];
            }
            FortnoxAPI::assertGreenTechPayload($exportInput, $guardRows);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            $msg = trim($e->getMessage());
            throw new InvalidArgumentException($msg !== '' ? $msg : 'Ordern har grön teknik men underlaget saknar skattereduktion.');
        }
        $made = af_ordrar_fortnox_make_invoice_once($row, $forceNew);
        $invoiceNo = af_ordrar_fortnox_invoice_reference($made);
        if ($invoiceNo === '') {
            $again = af_ordrar_fortnox_fetch_order($row);
            $invoiceNo = af_ordrar_fortnox_invoice_reference($again);
        }
        if ($invoiceNo === '') {
            throw new InvalidArgumentException('Fortnox skapade ingen faktura.');
        }
        $madeInvoice = true;
    }
    if ($madeInvoice && function_exists('flow_snapshots_capture_sent') && !flow_snapshots_has_local($row, 'invoice')) {
        $painted = af_ordrar_fortnox_customer_row($row);
        $row = flow_snapshots_capture_sent($row, 'invoice', $painted, 'send');
    }
    if ($invoiceNo !== '') {
        // Fakturan ska ha samma sökande som ordern (medsökande från Bekräfta).
        $invSync = af_ordrar_fortnox_sync_invoice_owners($row, $invoiceNo, true);
        $invError = trim((string) ($invSync['error'] ?? ''));
        if ($invError !== '' && $gtError === '') {
            $gtError = $invError;
        }
        $row['fortnox_invoice'] = $invoiceNo;
        $row = af_ordrar_sibling_call('ordrar_stamp_today', $row, 'faktura_skapad');
        $row = af_ordrar_sibling_call('ordrar_stamp_today', $row, 'fardiganmald');
    }
    $row['updated_at'] = flow_now();
    unset($row['fortnox_gt_error']);
    if ($createInvoice && $invoiceNo !== '' && (af_ordrar_sibling('ordrar_payouts_credit_locked') !== null)) {
        try {
            $saved = af_ordrar_sibling_call('ordrar_payouts_credit_locked', $row);
        } catch (Throwable) {
            $fresh = af_ordrar_sibling_call('purchase_get', (int) ($row['reminder_id'] ?? 0));
            if (is_array($fresh)) {
                $row['payouts'] = af_ordrar_sibling_call('ordrar_payouts_preserve_credits',
                    af_ordrar_sibling_call('ordrar_payouts', $row),
                    af_ordrar_sibling_call('ordrar_payouts', $fresh)
                );
            }
            $saved = af_ordrar_sibling_call('purchase_put', $row);
        }
    } else {
        $saved = af_ordrar_sibling_call('purchase_put', $row);
    }
    if ($gtError !== '') {
        $saved['fortnox_gt_error'] = $gtError;
    }
    return $saved;
}


/**
 * Fakturans sökande följer orderns (huvudsökande + medsökande, samma belopp).
 * Låst (bokförd/makulerad) faktura ändras inte, då returneras planen med locked.
 *
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_sync_invoice_owners(array $row, string $invoiceNo, bool $apply): array
{
    $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
    $invoiceNo = trim($invoiceNo);
    if ($orderNo === '' || $invoiceNo === '' || $invoiceNo === '0') {
        return ['skipped' => true];
    }
    try {
        if (isset($GLOBALS['_FLOW_FORTNOX_INVOICE_SYNC']) && is_callable($GLOBALS['_FLOW_FORTNOX_INVOICE_SYNC'])) {
            $res = ($GLOBALS['_FLOW_FORTNOX_INVOICE_SYNC'])($orderNo, $invoiceNo, $apply, $row);
            return is_array($res) ? $res : [];
        }
        $res = af_ordrar_fortnox_api_for($row)->syncInvoiceTaxReductionsFromOrder($orderNo, $invoiceNo, $apply);
        if (!empty($res['locked']) && empty($res['in_sync'])) {
            $res['error'] = 'Fakturan ' . $invoiceNo . ' är bokförd och saknar sökande från ordern. Den måste krediteras och göras om.';
        }
        return $res;
    } catch (Throwable $e) {
        $msg = trim($e->getMessage());
        return ['error' => 'Fakturans sökande kunde inte uppdateras' . ($msg !== '' ? ': ' . $msg : '.')];
    }
}

/**
 * Åtgärd: rätta fakturans sökande efter ordern. apply=0 är torrkörning.
 *
 * @return array<string,mixed>
 */
function af_ordrar_fortnox_invoice_owners(array $input): array
{
    $row = af_ordrar_sibling_call('order_require', (int) ($input['id'] ?? 0));
    $invoiceNo = af_ordrar_sibling_call('order_invoice_number', $row);
    if ($invoiceNo === '') {
        try {
            $invoiceNo = af_ordrar_fortnox_invoice_reference(af_ordrar_fortnox_fetch_order($row));
        } catch (Throwable) {
            $invoiceNo = '';
        }
    }
    if ($invoiceNo === '') {
        return ['ok' => false, 'error' => 'Ingen faktura på ordern.'];
    }
    $apply = in_array(strtolower(trim((string) ($input['apply'] ?? ''))), ['1', 'true', 'ja'], true);
    return ['ok' => true, 'id' => (int) ($row['id'] ?? 0)] + af_ordrar_fortnox_sync_invoice_owners($row, $invoiceNo, $apply);
}
