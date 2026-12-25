<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

/*
 * Ordrar v3 – ny vy för ett öppet ärende (skiss v3, godkänd av Sam).
 *
 * Vyn för alla produkter som v3 stöder. Gamla v=2/v=old landar här (se af_ordrar_v3_mode).
 * Samma POST-åtgärder som den gamla vyn (ordrar.spara, ordrar.slutfor, ordrar.fortnox_utan_bokning, ordrar.pick,
 * ordrar.objekt, ordrar.fakturering, ordrar.stang, ordrar.manual_done, ordrar.delete). Bara presentationen
 * och stegens läge (Låst / Att göra / Klar) är nya. Läget räknas ur ordern, inte URL:en.
 *
 * Elbilsladdare: Bekräfta → Fakturering → Stäng. Batteri och sol: Bekräfta → Föranmälan →
 * (Boka) → Beställ → Fakturering → Stäng.
 */

const AF_ORDRAR_V3_SESSION = 'af_ordrar_view';

/**
 * Vilken vy ett öppet ärende ritas i: alltid nya vyn (v3). Gamla vyn är inte längre ett val.
 *
 * Alias: ?v=2, ?v=old, ?v=3 och ett sparat sessionsval (med eller utan old_until) ger v3.
 * Ett gammalt val i sessionen rensas när sessionen är skrivbar, så ingen fastnar i gamla vyn.
 * $get och $now behålls bara så att anropare och tester kan lämna dem kvar.
 */
function af_ordrar_v3_mode(?array $get = null, ?int $now = null): bool
{
    // session_write_close lämnar värdet. Är sessionen släppt går det inte att rensa, men svaret är ändå v3.
    if (session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION[AF_ORDRAR_V3_SESSION]);
    }
    return true;
}

/** Vilka ärenden v3 ritar: elbilsladdare, batteri, sol, servicejobb och ärenden utan vald produkt. */
function af_ordrar_v3_supports(array $row): bool
{
    return in_array(af_ordrar_v3_kind($row), af_ordrar_v3_kinds(), true);
}

/**
 * Produkt i v3. servicejobb är ett eget slag här (ui_kind känner bara sol, batteri och laddbox).
 */
function af_ordrar_v3_kind(array $row): string
{
    $ui = af_ordrar_ui_kind($row['kind'] ?? '');
    if ($ui !== '') {
        return $ui;
    }
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) ($row['kind'] ?? '')), 'UTF-8')
        : strtolower(trim((string) ($row['kind'] ?? '')));
    if ($raw === 'servicejobb' || str_contains($raw, 'servicejobb')) {
        return 'servicejobb';
    }
    return '';
}

/** Produkter med ny vy. */
function af_ordrar_v3_kinds(): array
{
    return ['', 'laddbox', 'batteri', 'sol', 'servicejobb'];
}

/** Batteri och sol har det långa flödet (Föranmälan, Beställ). */
function af_ordrar_v3_long(array $row): bool
{
    $kind = af_ordrar_ui_kind($row['kind'] ?? '');
    return $kind === 'batteri' || $kind === 'sol';
}

function af_ordrar_v3_products(): array
{
    return af_purchase_product_labels();
}

/** Visningsnamn. Servicejobb finns i föranmälan men inte som valbar produkt i Bekräfta. */
function af_ordrar_v3_kind_label(string $kind): string
{
    if ($kind === 'servicejobb') {
        return 'Servicejobb';
    }
    return af_ordrar_v3_products()[$kind] ?? 'Produkt saknas';
}

/** Svenskt kort datum: "4 nov". Med år: "4 nov 2026". Med tid: "21 sep 09:12". */
function af_ordrar_v3_date(string $raw, bool $year = false, bool $time = false): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($raw, new DateTimeZone('Europe/Stockholm'));
    } catch (Exception) {
        return '';
    }
    $months = [1 => 'jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $out = (int) $dt->format('j') . ' ' . $months[(int) $dt->format('n')];
    if ($year) {
        $out .= ' ' . $dt->format('Y');
    }
    if ($time && preg_match('/\d{1,2}:\d{2}/', $raw) === 1 && $dt->format('H:i') !== '00:00') {
        $out .= ' ' . $dt->format('H:i');
    }
    return $out;
}

function af_ordrar_v3_step_raw(array $row, string $key): string
{
    $steps = is_array($row['steps'] ?? null) ? $row['steps'] : [];
    return trim((string) ($steps[$key] ?? ''));
}

function af_ordrar_v3_kr(int|float $amount): string
{
    return af_ordrar_kr((int) round($amount)) . ' kr';
}

/**
 * Länk till kundfakturan i Fortnox (samma app-id som ordern). Tom om fakturan eller app-id saknas.
 * Fortnox webbapp: modul/post/nr. Ordern är order/order/{nr} (listan order/orderlist), kundfakturor
 * ligger i modulen kf (listan kf/invoicelist), så fakturan är kf/invoice/{nr}
 * (jfr lf/supplierinvoice/{nr} och bf/voucher/{serie}-{nr} i Fortnox egen kod).
 */
function af_ordrar_fortnox_invoice_url(array $row): string
{
    $no = af_ordrar_invoice_number($row);
    $app = function_exists('af_ordrar_fortnox_app_id') ? af_ordrar_fortnox_app_id($row['company'] ?? null) : '';
    if ($no === '' || $app === '') {
        return '';
    }
    return 'https://' . af_ordrar_fortnox_app_host($row['company'] ?? null) . '/app/' . $app . '/kf/invoice/' . rawurlencode($no);
}

/**
 * Bekräfta är klar när «Skapa order och boka» har gjort sitt: tiden är bokad
 * eller Fortnox-ordern finns. Autospar eller Spara räknas inte.
 * Personnummer, fastighet och ägare krävs inte (Fastighet & ägare är borta ur det administrativa flödet).
 */
function af_ordrar_v3_bekrafta_klar(array $row, ?FlowStore $store = null): bool
{
    return af_ordrar_v3_bekraftad($row, $store) && af_ordrar_v3_fortnox_missing($row) === [];
}

/**
 * Uppgifter som saknas för Fortnox-ordern när ordern inte finns än. Personnummer, fastighetsbeteckning och ägare
 * krävs inte längre (Fastighet & ägare är borta ur det administrativa flödet), så listan är alltid tom.
 *
 * @return list<string>
 */
function af_ordrar_v3_fortnox_missing(array $row): array
{
    return [];
}

/** «Skapa order och boka» är gjort: bokad tid, Fortnox-order eller faktura. Låser upp stegen efter. */
function af_ordrar_v3_bekraftad(array $row, ?FlowStore $store = null): bool
{
    $ui = af_ordrar_ui_kind($row['kind'] ?? '');
    if ($ui === '' && af_ordrar_v3_kind($row) !== 'servicejobb') {
        return false;
    }
    if (trim((string) ($row['fortnox_order'] ?? '')) !== '' || af_ordrar_order_lokal($row)) {
        return true;
    }
    if ((int) ($row['booking_id'] ?? 0) > 0 && af_ordrar_is_booked($row, $store)) {
        return true;
    }
    return af_ordrar_has_invoice($row);
}

/** Fakturering är klar först när fakturan finns. Fortnox-ordern räcker inte (gäller även laddbox). */
function af_ordrar_v3_faktura_klar(array $row): bool
{
    return af_ordrar_has_invoice($row);
}

/**
 * Föranmälan är klar enligt samma regel som gamla vyn: Automatiskt när AgentApi
 * tagit emot (eller Ellevio-fullmakten startats), utkast och Manuellt/ingen när sparat.
 */
function af_ordrar_v3_foranmalan_klar(array $row): bool
{
    return af_ordrar_foranmalan_wizard_done($row);
}

/**
 * Beställ är klar först när beställningen är lagd (steps.bestalld). Autosparad
 * inköpslista (orderrader_saved) räknas inte – annars blev bocken grön av autosparet.
 */
function af_ordrar_v3_bestall_klar(array $row): bool
{
    return af_ordrar_bestalld($row);
}

/**
 * Avtryck av fälten stegen och listcellerna läser. Anteckning, adress och
 * råtext ingår inte. En sparning i samma request höjer generationen.
 */
function af_ordrar_v3_row_stamp(array $row): string
{
    static $skip = [
        'install_note' => true,
        'install_note_rev' => true,
        'note' => true,
        'notes' => true,
        'lookup' => true,
        'lookup_raw' => true,
        'raw' => true,
        'html' => true,
        'body' => true,
        'message' => true,
        'pdf' => true,
        'base64' => true,
        'address' => true,
        'huvudsokande_address' => true,
        'gata' => true,
        'ort' => true,
        'email' => true,
        'phone' => true,
        'postnummer' => true,
        'postnr' => true,
        'postal' => true,
        'street' => true,
        'customer' => true,
        'display' => true,
        'name' => true,
        'customer_name' => true,
    ];
    $parts = [];
    foreach ($row as $key => $value) {
        $name = (string) $key;
        if (isset($skip[$name]) || str_ends_with($name, '_raw') || str_ends_with($name, '_html') || str_ends_with($name, '_pdf') || str_ends_with($name, '_body')) {
            continue;
        }
        if (is_array($value)) {
            if ($name === 'applicant') {
                $parts[] = 'applicant=' . (string) ($value['name'] ?? '') . '|' . (string) ($value['email'] ?? '') . '|' . (string) ($value['phone'] ?? '');
                continue;
            }
            if ($name === 'owners') {
                foreach ($value as $person) {
                    if (!is_array($person)) {
                        continue;
                    }
                    $parts[] = 'owner=' . (string) ($person['name'] ?? $person['namn'] ?? '') . '/' . (string) ($person['personnummer'] ?? $person['pnr'] ?? '');
                }
                continue;
            }
            if ($name === 'inkop_lines' || $name === 'supplier_lines') {
                $parts[] = $name . '=' . count($value);
                foreach ($value as $line) {
                    if (!is_array($line)) {
                        continue;
                    }
                    $parts[] = (string) ($line['shop'] ?? '')
                        . '/' . (string) ($line['order'] ?? $line['order_no'] ?? $line['ordernummer'] ?? '')
                        . '/' . (string) ($line['leverans'] ?? $line['leveransdatum'] ?? $line['delivery'] ?? '')
                        . '/' . (string) ($line['qty'] ?? $line['antal'] ?? '');
                }
                continue;
            }
            foreach ($value as $subKey => $subValue) {
                if (is_scalar($subValue) || $subValue === null) {
                    $parts[] = $name . '.' . $subKey . '=' . (string) $subValue;
                }
            }
            continue;
        }
        if (is_bool($value)) {
            $parts[] = $name . '=' . ($value ? '1' : '0');
            continue;
        }
        if (is_scalar($value) || $value === null) {
            $parts[] = $name . '=' . (string) $value;
        }
    }

    return implode("\n", $parts);
}

function af_ordrar_v3_row_stamp_hash(array $row): string
{
    return substr(hash('sha256', af_ordrar_v3_row_stamp($row)), 0, 16);
}

/**
 * Nyckel för stegcachen. Hela raden ingår inte: ett fält som stegen läser
 * räcker, plus en generation som höjs när ordern sparas i samma request.
 */
function af_ordrar_v3_steps_key(array $row, ?FlowStore $store = null): string
{
    return (int) ($row['reminder_id'] ?? 0)
        . '|' . (int) ($GLOBALS['_FLOW_V3_STEPS_GEN'] ?? 0)
        . '|' . af_ordrar_v3_row_stamp_hash($row)
        . '|' . ($store instanceof FlowStore ? '1' : '0');
}

/** Tömmer stegcachen. Anropas när ordern eller bokningen skrivs. */
function af_ordrar_v3_steps_forget(): void
{
    unset($GLOBALS['_FLOW_V3_STEPS'], $GLOBALS['_FLOW_LISTA_CELLS'], $GLOBALS['_FLOW_ORDRAR_BOOKING'], $GLOBALS['_FLOW_ORDRAR_PNR'], $GLOBALS['_FLOW_ORDRAR_PROJECT']);
    $GLOBALS['_FLOW_V3_STEPS_GEN'] = (int) ($GLOBALS['_FLOW_V3_STEPS_GEN'] ?? 0) + 1;
}

/**
 * Stegen i v3 med läge per steg. Läget följer ordern, aldrig URL:en.
 * Elbilsladdare: Bekräfta → Fakturering → Stäng.
 * Batteri och sol: Bekräfta → Föranmälan → Beställ → Fakturering → Stäng.
 * Installationen bokas i Beställ. Boka visas bara när Beställ är klar och tiden saknas.
 *
 * @return list<array{id:string,title:string,short:string,state:string,reason:string,n:int}>
 */
function af_ordrar_v3_steps(array $row, ?FlowStore $store = null): array
{
    $stepId = (int) ($row['reminder_id'] ?? 0);
    $stepKey = af_ordrar_v3_steps_key($row, $store);
    if ($stepId > 0 && isset($GLOBALS['_FLOW_V3_STEPS'][$stepKey]) && is_array($GLOBALS['_FLOW_V3_STEPS'][$stepKey])) {
        return $GLOBALS['_FLOW_V3_STEPS'][$stepKey];
    }
    $manualOn = function_exists('af_ordrar_manual_done_on') && af_ordrar_manual_done_on($row);
    $bekraftad = af_ordrar_v3_bekraftad($row, $store);
    $bekrafta = af_ordrar_v3_bekrafta_klar($row, $store);
    $faktura = af_ordrar_v3_faktura_klar($row);
    // Stäng-knappen och auto-Allt klart är stängda på riktigt. Klarmarkeringen
    // gör samma gröna läge utan att låtsas att de stegen är utförda.
    $closedWithoutManual = af_ordrar_manuellt_stangt($row) || af_ordrar_auto_allt_klart($row);
    $stang = $closedWithoutManual || $manualOn;
    $needBek = 'Kräver att Bekräfta är klar';
    $steps = [];
    $steps[] = [
        'id' => 'bekrafta',
        'title' => 'Bekräfta',
        'short' => 'Bekräfta',
        'state' => $bekrafta ? 'klar' : 'todo',
        'reason' => '',
    ];
    if (af_ordrar_v3_long($row)) {
        $foran = af_ordrar_v3_foranmalan_klar($row);
        $steps[] = [
            'id' => 'foranmalan',
            'title' => 'Föranmälan',
            'short' => 'Föranmälan',
            'state' => $foran ? 'klar' : ($bekraftad ? 'todo' : 'locked'),
            'reason' => $bekraftad ? '' : $needBek,
        ];
        $booked = af_ordrar_is_booked($row, $store);
        $bestall = af_ordrar_v3_bestall_klar($row);
        // Bolag som inte beställer (Filial, katalogfältet no_purchase): inget Beställ-steg. Boka visas när Föranmälan är klar.
        $noPurchase = af_ordrar_no_purchase($row);
        if ($bekraftad && !$booked && !$stang && ($noPurchase ? $foran : $bestall)) {
            $steps[] = [
                'id' => 'boka',
                'title' => 'Boka',
                'short' => 'Boka',
                'state' => 'todo',
                'reason' => '',
            ];
        }
        if (!$noPurchase) {
            $steps[] = [
                'id' => 'bestall',
                'title' => 'Beställ',
                'short' => 'Beställ',
                'state' => $bestall ? 'klar' : ($bekraftad && $foran ? 'todo' : 'locked'),
                'reason' => $bestall ? '' : (!$bekraftad ? $needBek : ($foran ? '' : 'Kräver att Föranmälan är klar')),
            ];
        }
    }
    $fakturaReady = $bekraftad;
    $fakturaReason = $bekraftad ? '' : $needBek;
    if (!af_ordrar_v3_long($row) && !$faktura && trim((string) ($row['fortnox_order'] ?? '')) === '') {
        $fakturaReady = false;
        $fakturaReason = $bekraftad ? 'Kräver en Fortnox-order' : $needBek;
    }
    if (af_ordrar_v3_long($row) && !$faktura) {
        $foranDone = af_ordrar_v3_foranmalan_klar($row);
        $bestallDone = af_ordrar_v3_bestall_klar($row) || af_ordrar_no_purchase($row);
        if (!$bekraftad) {
            $fakturaReady = false;
            $fakturaReason = $needBek;
        } elseif (!$foranDone) {
            $fakturaReady = false;
            $fakturaReason = 'Kräver att Föranmälan är klar';
        } elseif (!$bestallDone) {
            $fakturaReady = false;
            $fakturaReason = 'Kräver att Beställ är klar';
        }
    }
    $steps[] = [
        'id' => 'faktura',
        'title' => 'Fakturering',
        'short' => 'Faktura',
        'state' => $faktura ? 'klar' : ($fakturaReady ? 'todo' : 'locked'),
        'reason' => $faktura ? '' : $fakturaReason,
    ];
    $steps[] = [
        'id' => 'stang',
        'title' => 'Stäng ärendet',
        'short' => 'Stäng',
        'state' => $stang ? 'klar' : ($faktura ? 'todo' : 'locked'),
        'reason' => $faktura ? '' : 'Kräver att fakturan är skapad',
        'manual' => $manualOn && !$closedWithoutManual,
    ];
    if ($manualOn) {
        foreach ($steps as $i => $step) {
            if (($step['state'] ?? '') === 'klar') {
                continue;
            }
            $steps[$i]['state'] = 'klar';
            $steps[$i]['reason'] = '';
            $steps[$i]['manual'] = true;
        }
    }
    foreach ($steps as $i => $step) {
        $steps[$i]['n'] = $i + 1;
        if (!array_key_exists('manual', $steps[$i])) {
            $steps[$i]['manual'] = false;
        }
    }
    if ($stepId > 0) {
        if (!isset($GLOBALS['_FLOW_V3_STEPS']) || !is_array($GLOBALS['_FLOW_V3_STEPS'])) {
            $GLOBALS['_FLOW_V3_STEPS'] = [];
        }
        $GLOBALS['_FLOW_V3_STEPS'][$stepKey] = $steps;
    }

    return $steps;
}

function af_ordrar_v3_step_state(array $steps, string $id): string
{
    foreach ($steps as $step) {
        if ($step['id'] === $id) {
            return $step['state'];
        }
    }
    return 'locked';
}

/**
 * Fakturaraderna som i den gamla vyn. Vanlig öppning läser sparade rader
 * (tomma om kopian saknas). Fortnox hämtas bara på Uppdatera (?refresh=1).
 * Sparade rader, eller Kalkylens produktrader när ordern saknas.
 *
 * @return array{lines:list<array>,pay:string,error:string,source:string,invoice:string}
 */
function af_ordrar_v3_fakturering_data(array $open): array
{
    $out = [
        'lines' => [],
        'pay' => '',
        'error' => '',
        'source' => '',
        'invoice' => af_ordrar_invoice_number($open),
    ];
    $orderNo = trim((string) ($open['fortnox_order'] ?? ''));
    if ($orderNo === '') {
        return af_ordrar_v3_fakturering_from_kalkyl($open, $out);
    }
    $stored = is_array($open['fortnox_order_rows'] ?? null) ? $open['fortnox_order_rows'] : [];
    $live = af_ordrar_external_live();
    if (!$live) {
        if ($stored !== []) {
            $out['lines'] = af_ordrar_fortnox_classify_lines($open, af_ordrar_fortnox_editor_lines($stored));
            $out['source'] = 'snapshot';
        }
        $out['pay'] = trim((string) ($open['fortnox_att_betala'] ?? ''));
        return $out;
    }
    try {
        $snapshot = af_ordrar_fortnox_fetch_order($open);
        $rows = af_ordrar_fortnox_order_rows($snapshot);
        $out['lines'] = af_ordrar_fortnox_classify_lines($open, af_ordrar_fortnox_editor_lines($rows));
        $out['pay'] = af_ordrar_fortnox_att_betala($snapshot);
        $ref = af_ordrar_fortnox_invoice_reference($snapshot);
        if ($ref !== '') {
            $out['invoice'] = $ref;
        }
        $out['source'] = 'fortnox';
        if ($live) {
            af_ordrar_fortnox_store_rows($open, $rows, $out['pay']);
        }
    } catch (Throwable $e) {
        $reason = trim($e->getMessage());
        $out['error'] = $reason !== '' ? $reason : 'Fortnox-ordern kunde inte hämtas.';
        if ($stored !== []) {
            $out['lines'] = af_ordrar_fortnox_classify_lines($open, af_ordrar_fortnox_editor_lines($stored));
            $out['pay'] = trim((string) ($open['fortnox_att_betala'] ?? ''));
            $out['source'] = 'snapshot';
        }
    }
    return $out;
}

/**
 * Ingen Fortnox-order ännu: förifyll raderna från Kalkylen med Kalkylens egna
 * formler (af_ordrar_kalkyl_logical → samma rader som Bekräfta skriver,
 * med artikelnummer och husarbete/grön teknik). Att betala = Kalkylens.
 * Skriver ingenting till Fortnox.
 */
function af_ordrar_v3_fakturering_from_kalkyl(array $open, array $out): array
{
    try {
        if (!function_exists('flow_offert_fortnox_kop_rows')) {
            require_once FLOW_ROOT . '/src/offert.php';
        }
        if (!class_exists('FortnoxAPI')) {
            require_once FLOW_ROOT . '/src/fortnox.php';
        }
        // Samma fält som af_ordrar_fortnox_payload, men utan krav på
        // personnummer/fastighet: förifyllningen ska synas ändå.
        $kind = (string) (af_purchase_normalize_kind($open['kind'] ?? '') ?? '');
        $price = af_ordrar_fortnox_price($open);
        if ($kind === '' || $price <= 0) {
            return $out;
        }
        $payload = [
            'company' => trim((string) ($open['company'] ?? '')),
            'kind' => $kind,
            'price' => $price,
            'kundpris' => $price,
            'install_what' => trim((string) ($open['install_what'] ?? '')),
            'kwh' => trim((string) ($open['kwh'] ?? '')),
            'vaxelriktare' => trim((string) ($open['vaxelriktare'] ?? '')),
            'kalkyl' => is_array($open['kalkyl'] ?? null) ? $open['kalkyl'] : [],
        ];
        $logical = flow_offert_fortnox_kop_rows($kind, $price, $payload['install_what'], $payload);
        $input = flow_offert_input_from_purchase($payload, $kind);
        $people = max(1, (int) round((float) ($input['sokande'] ?? 1)));
        $attBetala = flow_offert_rows_att_betala($logical, $people);
        $api = new FortnoxAPI(af_ordrar_fortnox_account($open['company'] ?? null));
        if (!flow_offert_rows_match_payable($logical, $price, $people)) {
            $logical = flow_offert_rows_for_payable($kind, $price, $payload['install_what'], $payload);
            $attBetala = flow_offert_rows_att_betala($logical, $people);
            $rows = $api->kopRowsFromLogical($logical);
        } else {
            $rows = $api->kopOrderRows($kind, $price, $payload['install_what'], $payload);
        }
    } catch (Throwable) {
        return $out;
    }
    if ($rows === []) {
        return $out;
    }
    $lines = af_ordrar_fortnox_editor_lines($rows);
    foreach ($lines as $i => $line) {
        if (trim((string) ($line['description'] ?? '')) === '' && trim((string) ($line['price'] ?? '')) === '') {
            continue;
        }
        $lines[$i]['role'] = 'product';
    }
    $out['lines'] = $lines;
    $out['pay'] = af_ordrar_fortnox_money((int) $attBetala);
    $out['source'] = 'kalkyl';
    return $out;
}

/** SVG-ikoner från skissen. */
function af_ordrar_v3_icon(string $name): string
{
    return match ($name) {
        'check' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7"/></svg>',
        'lock' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="3.5" y="7" width="9" height="6.5" rx="1.5"/><path d="M5.5 7V5a2.5 2.5 0 015 0v2"/></svg>',
        'dots' => '<svg viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="8" r="1.3"/><circle cx="8" cy="8" r="1.3"/><circle cx="12.5" cy="8" r="1.3"/></svg>',
        'ext' => '<svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4.5 2.5h5v5M9.5 2.5l-6.5 6.5"/></svg>',
        'home' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M2.5 7.5L8 3l5.5 4.5V13h-11z"/></svg>',
        'list' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M5.5 4.5h8M5.5 8h8M5.5 11.5h8M2.5 4.5h.1M2.5 8h.1M2.5 11.5h.1"/></svg>',
        'info' => '<svg viewBox="0 0 16 16" width="13" height="13" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="8" cy="8" r="6"/><path d="M8 7.2v3.6M8 5.2v.1"/></svg>',
        'refresh' => '<svg viewBox="0 0 16 16" width="15" height="15" style="width:15px;height:15px" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><path d="M13 8a5 5 0 11-1.5-3.6M13 2.5v3h-3"/></svg>',
        'cal' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="2.5" y="3.5" width="11" height="10" rx="1.5"/><path d="M2.5 6.5h11M5.5 2v3M10.5 2v3"/></svg>',
        'copy' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="5.5" y="5.5" width="8" height="8" rx="1.5"/><path d="M10.5 5.5v-2a1 1 0 00-1-1h-6a1 1 0 00-1 1v6a1 1 0 001 1h2"/></svg>',
        default => '',
    };
}

function af_ordrar_v3_step_icon(string $state, int $n): string
{
    if ($state === 'klar') {
        return '<span class="v3-ic is-klar">' . af_ordrar_v3_icon('check') . '</span>';
    }
    if ($state === 'locked') {
        return '<span class="v3-ic is-locked">' . af_ordrar_v3_icon('lock') . '</span>';
    }
    return '<span class="v3-ic is-todo">' . $n . '</span>';
}

/** «…»-menyn. $items: [[act, label, danger?], '-', …]. */
function af_ordrar_v3_kebab(array $items, string $label = 'Fler åtgärder'): string
{
    $html = '<div class="v3-kebab"><button type="button" class="v3-kebab-btn" data-v3="kebab" title="' . e($label) . '" aria-label="' . e($label) . '" aria-haspopup="true" aria-expanded="false">' . af_ordrar_v3_icon('dots') . '</button><div class="v3-pop" role="menu">';
    foreach ($items as $item) {
        if ($item === '-') {
            $html .= '<hr>';
            continue;
        }
        $danger = !empty($item[2]) ? ' is-danger' : '';
        $html .= '<button type="button" role="menuitem" class="v3-pop-item' . $danger . '" data-v3="act" data-act="' . e((string) $item[0]) . '">' . e((string) $item[1]) . '</button>';
    }
    return $html . '</div></div>';
}

/** Kortets skal (sektion) som i skissen. */
function af_ordrar_v3_shell(string $id, int $n, string $state, string $title, string $sub, string $body, string $menu = ''): string
{
    $cls = $state === 'klar' ? 'is-done' : ($state === 'locked' ? 'is-locked' : 'is-todo');
    $badge = '';
    if ($state === 'klar') {
        $badge = '<span class="v3-state is-klar">Klar</span>';
    } elseif ($state === 'todo') {
        $badge = '<span class="v3-state">Att göra</span>';
    }
    return '<section class="v3-card ' . $cls . '" id="steg-' . e($id) . '" data-step="' . e($id) . '" data-state="' . e($state) . '">'
        . '<div class="v3-chead">' . af_ordrar_v3_step_icon($state, $n)
        . '<div class="v3-grow"><h2>' . $title . '</h2>' . ($sub !== '' ? '<div class="v3-sub">' . $sub . '</div>' : '') . '</div>'
        . $badge . $menu . '</div>' . $body . '</section>';
}

/**
 * En grön knapp per steg med verbet, plus ev. sekundärknapp. Under arbete
 * visas en snurra i samma knapp (aldrig grön → grå → grön).
 */
function af_ordrar_v3_actions(string $step, string $label, string $working, string $what, string $formId, string $action, string $secondary = '', string $intent = '', bool $disabled = false, string $below = '', bool $hold = false): string
{
    $intentAttr = $intent !== '' ? ' name="intent" value="' . e($intent) . '"' : ' name="action" value="' . e($action) . '"';
    $disabledAttr = $disabled ? ' disabled' : '';
    $holdAttr = $hold ? ' data-v3-hold="1"' : '';
    $html = '<div class="v3-actrow">' . $secondary
        . '<button type="submit" form="' . e($formId) . '" class="v3-btn is-primary" data-v3-primary="' . e($step) . '" data-working="' . e($working) . '"' . $intentAttr . $holdAttr . $disabledAttr . '>' . e($label) . '</button>'
        . $below
        . '</div>'
        . '<div class="v3-reason" data-v3-reason="' . e($step) . '" data-what="' . e($what) . '">' . e($what) . '</div>'
        . '<div class="v3-err" data-v3-err="' . e($step) . '" role="alert" hidden></div>';
    return $html;
}

/** Själva sidan för ett öppet ärende. */
function af_ordrar_v3_html(array $open, string $company, int $openId, ?FlowStore $store = null, ?string $error = null, ?string $flash = null, ?array $reminder = null): string
{
    if (function_exists('af_ordrar_bekrafta_prepare')) {
        $prepared = af_ordrar_bekrafta_prepare($open, $reminder);
        $open = is_array($prepared['row'] ?? null) ? $prepared['row'] : $open;
        if (is_array($prepared['suggest'] ?? null)) {
            $GLOBALS['_FLOW_ORDRAR_SUGGEST'][$openId] = $prepared['suggest'];
        }
    }
    $kind = af_ordrar_v3_kind($open);
    $kindLabel = af_ordrar_v3_kind_label($kind);
    $steps = af_ordrar_v3_steps($open, $store);
    // Samma räkning som listan: Bekräfta, Föranmälan, Beställ, Fakturering.
    $progress = af_ordrar_v3_progress($open, $store, $steps);
    $doneCount = $progress['done'];
    $total = $progress['total'];
    $next = $progress['next'];
    $place = af_ordrar_board_place($open);
    $name = af_ordrar_name($open);
    $title = $place !== '' ? $place : ($name !== '' ? $name : 'Order');
    $nat = flow_ordrar_status_natbolag($open);
    $context = function_exists('af_ordrar_context_params') ? af_ordrar_context_params($company) : [];
    $selfUrl = af_ordrar_url(['co' => $company, 'id' => $openId] + $context);
    $refreshUrl = af_ordrar_url(['co' => $company, 'id' => $openId, 'refresh' => '1'] + $context);
    $backUrl = af_ordrar_url(['co' => $company] + $context);
    $listUrl = $backUrl;
    $activity = af_ordrar_activity_sorted($open);

    $menu = '<div class="v3-mh">Ärende</div>'
        . '<a class="v3-mi" href="#steg-status" data-nav="status"><span class="v3-ic is-tag">' . af_ordrar_v3_icon('home') . '</span><em class="v3-sn">Objekt</em><span class="v3-mt"><b>Objekt &amp; läge</b><small>' . e($kindLabel) . ' · ' . e($nat !== '' ? $nat : 'nätägare saknas') . '</small></span></a>'
        . '<div class="v3-msep"></div>';
    foreach ($steps as $step) {
        if ($step['id'] === 'faktura' && !af_ordrar_v3_long($open) && af_ordrar_v3_plomb_applies($open)) {
            $menu .= '<a class="v3-mi" href="#steg-foranmalan" data-nav="foranmalan"><span class="v3-ic is-tag">' . af_ordrar_v3_icon('info') . '</span><em class="v3-sn">Föranmälan</em><span class="v3-mt"><b>Föranmälan</b><small>Plombbrytning</small></span></a>';
        }
        $tip = $step['state'] === 'locked' ? ' data-tip="' . e($step['reason']) . '" title="' . e($step['reason']) . '" aria-disabled="true"' : '';
        $menu .= '<a class="v3-mi is-' . e($step['state']) . '" href="#steg-' . e($step['id']) . '" data-nav="' . e($step['id']) . '"' . $tip . '>'
            . af_ordrar_v3_step_icon($step['state'], $step['n'])
            . '<em class="v3-sn">' . e($step['short']) . '</em><span class="v3-mt"><b>' . e($step['title']) . '</b><small>' . e(af_ordrar_v3_menu_sub($open, $step, $store)) . '</small></span></a>';
    }
    $menu .= '<div class="v3-msep"></div><a class="v3-mi" href="#steg-aktivitet" data-nav="aktivitet"><span class="v3-ic is-tag">' . af_ordrar_v3_icon('list') . '</span><em class="v3-sn">Aktivitet</em><span class="v3-mt"><b>Aktivitet</b><small>' . count($activity) . ' händelser</small></span></a>'
        . '<div class="v3-menu-foot">' . $doneCount . ' av ' . $total . ' klara</div>';

    $seg = '';
    foreach ($progress['steps'] as $step) {
        $seg .= '<i class="' . ($progress['closed'] || $step['state'] === 'klar' ? 'is-d' : '') . '"></i>';
    }
    $head = '<div class="v3-ohead" id="v3-ohead"><div class="v3-ohead-main"><h1>' . e($title) . '</h1><div class="v3-meta">'
        . ($name !== '' ? '<span class="v3-kname">' . e($name) . '</span><span class="v3-dot"></span>' : '')
        . '<span class="v3-badge">' . e($kindLabel) . '</span><span class="v3-dot"></span>'
        . '<span class="v3-prog"><span class="v3-segbar">' . $seg . '</span><span>' . $doneCount . ' av ' . $total . ' klara</span></span>'
        . ($next !== null
            ? '<span class="v3-dot"></span><span class="v3-nextwrap">Nästa: <a class="v3-nextlink" href="#steg-' . e($next['id']) . '" data-nav="' . e($next['id']) . '">' . e($next['title']) . '</a></span>'
            : '<span class="v3-dot"></span><span class="v3-closedtag">Allt klart</span>')
        . '</div></div><div class="v3-hright">'
        . af_ordrar_staff_owner_html($open, $company, $openId)
        . '<a class="v3-iconbtn" href="' . e($refreshUrl) . '" data-v3="refresh" title="Uppdatera – läser Fortnox. AgentApis läge är det senast mottagna." aria-label="Uppdatera">' . af_ordrar_v3_icon('refresh') . '</a>'
        . af_ordrar_v3_header_kebab($open)
        . '</div></div>';

    $main = '';
    $plombShort = !af_ordrar_v3_long($open) && af_ordrar_v3_plomb_applies($open);
    $banner = trim((string) ($error ?? ''));
    if ($banner !== '') {
        $main .= '<div class="v3-banner" role="alert" data-v3-banner><span>' . e(af_ordrar_save_fail_text($banner)) . '</span><button type="button" data-v3="close-banner" aria-label="Stäng">×</button></div>';
    }
    $levErr = trim((string) ($open['fortnox_leverans_error'] ?? ''));
    // Sparad text från innan vantar_order. Utan order- och fakturanummer är det inget fel.
    if ($levErr !== '' && !af_ordrar_stale_leverans_missing_order($open)) {
        $levErr = is_string(af_ordrar_scrub_pnr($levErr)) ? (string) af_ordrar_scrub_pnr($levErr) : $levErr;
        $main .= '<div class="v3-banner" role="alert" data-v3-leverans><span>Fortnox tog inte emot leveransdatum. ' . e($levErr) . '</span></div>';
    }
    $main .= af_ordrar_v3_sigen_warn_html($open);
    $main .= af_ordrar_v3_overview_html($open, $company, $openId, $store);
    foreach ($steps as $step) {
        if ($plombShort && $step['id'] === 'faktura') {
            $main .= af_ordrar_v3_plomb_section($open, $company, $openId);
        }
        if (!empty($step['manual'])) {
            $main .= af_ordrar_v3_manual_done_card($step);
            continue;
        }
        $main .= match ($step['id']) {
            'bekrafta' => af_ordrar_v3_bekrafta_html($open, $company, $openId, $step, $store, $reminder),
            'foranmalan' => af_ordrar_v3_foranmalan_html($open, $company, $openId, $step),
            'boka' => af_ordrar_v3_boka_html($open, $company, $openId, $step, $store),
            'bestall' => af_ordrar_v3_bestall_html($open, $company, $openId, $step, $store),
            'faktura' => af_ordrar_v3_faktura_html($open, $company, $openId, $step),
            'stang' => af_ordrar_v3_stang_html($open, $company, $openId, $step),
            default => '',
        };
    }
    $main .= af_ordrar_v3_activity_html($activity);
    $main .= '<div class="v3-spacer"></div>';

    $deleteForm = '<form id="v3-f-delete" method="post" action="' . e($listUrl) . '" hidden>' . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.delete"><input type="hidden" name="id" value="' . $openId . '"></form>';
    $manualForm = '<form id="v3-f-manual-done" method="post" action="' . e($selfUrl) . '" hidden>' . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.manual_done"><input type="hidden" name="id" value="' . $openId . '">'
        . '<input type="hidden" name="undo" value="0"></form>';
    $bookingId = (int) ($open['booking_id'] ?? 0);
    $cancelForm = $bookingId > 0
        ? '<form id="v3-f-avboka" method="post" action="' . e($selfUrl) . '" hidden>' . flow_csrf_field()
            . '<input type="hidden" name="action" value="booking.cancel"><input type="hidden" name="id" value="' . $bookingId . '"></form>'
        : '';

    $flashHtml = '';
    $flash = trim((string) ($flash ?? ''));
    if ($flash !== '') {
        $flashHtml = '<div class="v3-toast is-show" data-v3-toast role="status">' . e($flash) . '</div>';
    } else {
        $flashHtml = '<div class="v3-toast" data-v3-toast role="status"></div>';
    }

    return '<section class="ov3" data-v3-root data-id="' . $openId . '" data-kind="' . e($kind) . '" data-booking-id="' . $bookingId . '" data-self="' . e($selfUrl) . '" data-list="' . e($listUrl) . '" data-next="' . e($next['id'] ?? 'stang') . '">'
        . '<a class="v3-back" href="' . e($backUrl) . '">← Tillbaka</a>'
        . $head
        . '<div class="v3-grid"><aside class="v3-aside"><nav class="v3-menu" id="v3-menu" aria-label="Steg">' . $menu . '</nav></aside>'
        . '<div class="v3-main" id="v3-main">' . $main . '</div></div>'
        . '<div class="v3-mbar" id="v3-mbar" hidden><div class="v3-mbar-step" id="v3-mbar-step"></div><div class="v3-mbar-reason" id="v3-mbar-reason"></div><div class="v3-mbar-utanwrap" id="v3-mbar-utanwrap" hidden><button type="button" class="v3-btn is-sec" id="v3-mbar-utan"></button></div><div class="v3-mbar-row"><button type="button" class="v3-btn is-sec" id="v3-mbar-sec" hidden></button><button type="button" class="v3-btn is-primary" id="v3-mbar-pri"></button></div></div>'
        . $flashHtml
        . '<div class="v3-modal-bg" id="v3-modal" hidden><div class="v3-modal" role="dialog" aria-modal="true" aria-labelledby="v3-m-title"><h3 id="v3-m-title"></h3><p id="v3-m-text"></p><div class="v3-modal-row"><button type="button" class="v3-btn is-sec" data-v3="modal-cancel">Avbryt</button><button type="button" class="v3-btn is-sec" id="v3-m-ok"></button></div></div></div>'
        . $deleteForm
        . $manualForm
        . $cancelForm
        . '</section>';
}

/** ⋯ i sidhuvudet: klarmarkera, radera. */
function af_ordrar_v3_header_kebab(array $row): string
{
    $mark = af_ordrar_manual_done_on($row)
        ? ['manual-undo', 'Ångra klarmarkering']
        : ['manual-done', 'Klarmarkera ordern…'];

    return af_ordrar_v3_kebab([
        $mark,
        '-',
        ['radera', 'Radera ärendet…', true],
    ]);
}

/** Grönt steg utan att påstå att arbetet är gjort. */
function af_ordrar_v3_manual_done_card(array $step): string
{
    return af_ordrar_v3_shell(
        (string) $step['id'],
        (int) $step['n'],
        'klar',
        (string) $step['title'],
        'Manuellt klarmarkerad',
        '<div class="v3-summary"><div class="v3-sline"><b>Manuellt klarmarkerad</b> · inget har skickats</div></div>'
    );
}

function af_ordrar_v3_menu_sub(array $row, array $step, ?FlowStore $store = null): string
{
    $state = $step['state'];
    if ($state === 'locked') {
        return 'Låst';
    }
    if (!empty($step['manual'])) {
        return 'Manuellt klarmarkerad';
    }
    $id = $step['id'];
    if ($state === 'todo') {
        if ($id === 'faktura' && trim((string) ($row['fortnox_order'] ?? '')) !== '') {
            return 'Order skriven';
        }
        if ($id === 'bekrafta' && af_ordrar_v3_bekraftad($row, $store)) {
            return 'Saknas för Fortnox';
        }
        if ($id === 'bestall' && af_ordrar_orderrader_saved($row)) {
            return 'Inköpslista sparad';
        }
        return 'Att göra';
    }
    if ($id === 'foranmalan') {
        $parts = [];
        $date = af_ordrar_v3_step_raw($row, 'foranmald');
        if ($date === '') {
            $date = trim((string) ($row['fullmakt_start_at'] ?? ''));
        }
        if ($date === '') {
            $date = trim((string) ($row['seom_sam_sent_at'] ?? ''));
        }
        if ($date === '') {
            $date = af_ordrar_v3_step_raw($row, 'spec');
        }
        if ($date !== '') {
            $parts[] = af_ordrar_v3_date($date);
        }
        $parts[] = af_ordrar_v3_foranmalan_short($row);
        return implode(' · ', array_filter($parts, static fn($v) => $v !== ''));
    }
    if ($id === 'bestall') {
        $date = af_ordrar_v3_bestall_when($row);
        return 'Beställd' . ($date !== '' ? ' ' . af_ordrar_v3_date($date) : '');
    }
    if ($id === 'bekrafta') {
        $date = af_ordrar_v3_bekrafta_when($row);
        $booked = af_ordrar_install_start($row, $store);
        $parts = [];
        if ($date !== '') {
            $parts[] = af_ordrar_v3_date($date);
        }
        if ($booked !== '') {
            $parts[] = 'Bokad ' . af_ordrar_v3_date($booked);
        } elseif (trim((string) ($row['fortnox_order'] ?? '')) !== '') {
            $parts[] = 'Order skapad';
        }
        return implode(' · ', $parts);
    }
    if ($id === 'faktura') {
        $date = af_ordrar_v3_step_raw($row, 'faktura_skapad');
        $no = af_ordrar_invoice_number($row);
        return trim(($date !== '' ? af_ordrar_v3_date($date) . ' · ' : '') . 'Faktura ' . ($no !== '' ? $no : 'skapad'));
    }
    if ($id === 'stang') {
        $date = trim((string) ($row['closed_at'] ?? ''));
        return ($date !== '' ? af_ordrar_v3_date($date) . ' · ' : '') . 'Stängt';
    }
    return '';
}

/** När Bekräfta gjordes: bekräftad, annars order skriven eller bokningen. */
function af_ordrar_v3_bekrafta_when(array $row): string
{
    foreach (['bekraftad', 'order_lokal', 'order_skriven', 'fatt_alla_uppgifter'] as $key) {
        $raw = af_ordrar_v3_step_raw($row, $key);
        if ($raw !== '') {
            return $raw;
        }
    }
    return '';
}

function af_ordrar_v3_tile(string $kicker, string $value, string $tone, string $note = ''): string
{
    $valueHtml = e($value);
    return '<div class="v3-tile"><span class="v3-tdot is-' . e($tone) . '"></span><div class="v3-k">' . e($kicker) . '</div><div class="v3-v">' . $valueHtml . '</div>'
        . ($note !== '' ? '<div class="v3-n">' . $note . '</div>' : '') . '</div>';
}

/** Kortet «Objekt & läge»: samma fält som Status i den gamla vyn (ordrar.objekt). */
function af_ordrar_v3_overview_html(array $open, string $company, int $openId, ?FlowStore $store = null): string
{
    $address = af_ordrar_status_address_lines($open);
    $nat = flow_ordrar_status_natbolag($open);
    $contact = af_ordrar_status_contact($open, $openId);
    $postnrShown = $address['postnummer'];
    $phoneShown = $contact['phone'];
    $emailShown = $contact['email'];
    if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_paint_order')) {
        $painted = flow_contacts_sole_paint_order($open);
        $fromPaint = trim((string) ($painted['postnr'] ?? ''));
        if ($fromPaint === '' && function_exists('af_ordrar_format_postnummer')) {
            $fromPaint = af_ordrar_format_postnummer((string) ($painted['postnummer'] ?? ''));
        }
        if ($fromPaint === '') {
            $fromPaint = trim((string) ($painted['postnummer'] ?? ''));
        }
        if ($fromPaint !== '') {
            $postnrShown = $fromPaint;
        }
        $paintedCity = trim((string) ($painted['ort'] ?? ''));
        if ($address['place'] === '' && $paintedCity !== '') {
            $address['place'] = $paintedCity;
        }
        $phoneShown = trim((string) ($painted['phone'] ?? ''));
        $emailShown = trim((string) ($painted['email'] ?? ''));
    }
    $identity = af_ordrar_status_identity($open, $openId);
    $action = af_ordrar_url(['co' => $company, 'id' => $openId]);
    $bookedRaw = af_ordrar_install_start($open, $store);
    $booked = af_ordrar_status_date_label($bookedRaw);
    $calUrl = $booked !== '' ? af_ordrar_booking_cal_url($open, $store) : '';
    $kind = af_ordrar_ui_kind($open['kind'] ?? '');

    // data-v3-no-lm: adminflödet har inget Lantmäteriet-uppslag vid adressändring (ordrar-v3.js läser attributet).
    $f = '<form class="v3-objekt" id="v3-f-objekt" method="post" action="' . e($action) . '" data-v3-form="objekt" data-v3-no-lm>'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.objekt"><input type="hidden" name="id" value="' . $openId . '">';
    if (($identity['fastighetsbeteckning_forslag'] ?? '') !== '') {
        $f .= '<input type="hidden" name="objekt_fastighetsbeteckning_forslag" value="' . e((string) $identity['fastighetsbeteckning_forslag']) . '">';
    }
    $f .= '<p class="v3-kick">Objekt</p>'
        . '<div class="v3-orow has-cp"><span><label for="v3-o-namn">Namn</label></span><div class="v3-ofield"><input type="text" id="v3-o-namn" value="' . e(af_ordrar_name($open)) . '" readonly autocomplete="off" data-v3-namn><button type="button" class="v3-cp v3-ocp" data-v3="copy" title="Kopiera namn" aria-label="Kopiera namn">' . af_ordrar_v3_icon('copy') . '</button><span class="v3-cpok" role="status" aria-live="polite"></span></div></div>'
        . '<div class="v3-orow has-cp"><span><label for="v3-o-adress">Adress</label></span><div class="v3-ofield"><input id="v3-o-adress" type="text" name="objekt_adress" value="' . e($address['street']) . '" placeholder="Adress" autocomplete="street-address" data-v3-addr><button type="button" class="v3-cp v3-ocp" data-v3="copy" title="Kopiera adress" aria-label="Kopiera adress">' . af_ordrar_v3_icon('copy') . '</button><span class="v3-cpok" role="status" aria-live="polite"></span></div></div>'
        . '<div class="v3-orow is-addr"><span>Postnr / ort</span><input type="text" name="objekt_postnummer" value="' . e($postnrShown) . '" placeholder="123 45" maxlength="7" inputmode="numeric" autocomplete="postal-code" aria-label="Postnummer"><input type="text" name="objekt_postort" value="' . e($address['place']) . '" placeholder="Ort" autocomplete="address-level2" aria-label="Ort"></div>'
        . '<div class="v3-orow has-cp"><span><label for="v3-o-mobil">Mobil</label></span><div class="v3-ofield"><input id="v3-o-mobil" type="tel" name="phone" value="' . e($phoneShown) . '" placeholder="07…" autocomplete="tel" inputmode="tel" data-v3-check="mobil"><button type="button" class="v3-cp v3-ocp" data-v3="copy" title="Kopiera mobil" aria-label="Kopiera mobil">' . af_ordrar_v3_icon('copy') . '</button><span class="v3-cpok" role="status" aria-live="polite"></span></div></div><div class="v3-ferr v3-warn" data-v3-ferr="mobil" hidden>Numret ser ovanligt ut</div>'
        . '<div class="v3-orow has-cp"><span><label for="v3-o-epost">E-post</label></span><div class="v3-ofield"><input id="v3-o-epost" type="email" name="email" value="' . e($emailShown) . '" placeholder="namn@example.com" autocomplete="email" inputmode="email" data-v3-check="epost"><button type="button" class="v3-cp v3-ocp" data-v3="copy" title="Kopiera e-post" aria-label="Kopiera e-post">' . af_ordrar_v3_icon('copy') . '</button><span class="v3-cpok" role="status" aria-live="polite"></span></div></div><div class="v3-ferr" data-v3-ferr="epost" hidden>Ogiltig e-postadress.</div>'
        . '<label class="v3-orow"><span>Fastighet</span><input type="text" name="objekt_fastighetsbeteckning" value="' . e((string) ($identity['fastighetsbeteckning'] ?? '')) . '" placeholder="Fastighetsbeteckning" autocomplete="off"></label>'
        . '<label class="v3-orow"><span>Nätägare</span><select name="natbolag">' . ($nat === '' ? '<option value="" selected>Välj</option>' : '');
    foreach (flow_ordrar_natbolag_options() as $option) {
        $f .= '<option value="' . e($option) . '"' . ($nat === $option ? ' selected' : '') . '>' . e($option) . '</option>';
    }
    $f .= '</select></label>'
        . '<div class="v3-orow"><span></span><div class="v3-rowbtns"><button type="submit" class="v3-btn is-sec" data-v3-sec="objekt" data-working="Sparar…">Spara</button><span class="v3-help is-inline">Sparar bara ordern. Ingen bokning, mejl, sms eller Fortnox.</span></div></div>'
        . '<div class="v3-orow"><span></span><div class="v3-err" data-v3-err="objekt" role="alert" hidden></div></div>'
        . '</form>';

    $rows = [];
    if ($booked !== '') {
        $cal = $calUrl !== ''
            ? '<a class="v3-calbtn" href="' . e($calUrl) . '" title="Öppna bokningen i kalendern" aria-label="Öppna bokningen i kalendern">' . af_ordrar_v3_icon('cal') . '</a>'
            : '';
        $rows[] = '<div class="v3-drow"><span>Bokat installationsdatum</span><b>' . e($booked) . $cal . '</b></div>';
    }
    if ($kind === 'sol' || $kind === 'batteri') {
        $wanted = af_ordrar_status_date_label(af_ordrar_onskad_leverans($open, $store));
        if ($wanted !== '') {
            $rows[] = '<div class="v3-drow"><span>Önskat leveransdatum</span><b>' . e($wanted) . '</b></div>';
        }
    }
    foreach (['Aprilice' => af_ordrar_shop_order_no($open, [], 'aprilice'), 'Lightleap' => af_ordrar_shop_order_no($open, [], 'lightleap'), 'Fortnox' => trim((string) ($open['fortnox_order'] ?? ''))] as $label => $no) {
        if ($no !== '') {
            $rows[] = '<div class="v3-drow"><span>' . e($label) . '</span><b>' . e($no) . '</b></div>';
        }
    }
    $datum = '<p class="v3-kick">Datum &amp; order</p>' . ($rows !== [] ? implode('', $rows) : '<p class="v3-help2">Inget bokat eller beställt än.</p>');

    // Läge-korten: samma källor som Status i den gamla vyn.
    $tiles = [];
    if ($kind === 'sol' && function_exists('flow_solkoll_status_for_row')) {
        $doc = flow_solkoll_status_for_row($open);
        $docLabel = trim((string) ($doc['label'] ?? ''));
        $tone = match ((string) ($doc['key'] ?? '')) {
            'slutford' => 'ok',
            'paborjad' => 'warn',
            'ny' => 'brand',
            default => 'muted',
        };
        $tiles[] = af_ordrar_v3_tile('Dokumentation (Solkoll)', $docLabel !== '' ? $docLabel : '–', $tone);
    } elseif ($kind !== 'batteri') {
        $tiles[] = af_ordrar_v3_tile('Dokumentation', '–', 'muted');
    }
    $full = function_exists('af_ordrar_fullmakt_lage')
        ? af_ordrar_fullmakt_lage($open, '#steg-foranmalan')
        : ['label' => '', 'tone' => 'muted', 'href' => ''];
    $fullNote = $full['href'] !== ''
        ? '<a href="' . e($full['href']) . '">Öppna SEOM-fullmakt</a>'
        : '';
    $tiles[] = af_ordrar_v3_tile('E-signering',$full['label'] !== '' ? $full['label'] : '–', $full['tone'], $fullNote);
    $foranKey = af_ordrar_foranmalan_case_status($open);
    $foranLabel = af_ordrar_foranmalan_case_label($open);
    $foranTone = match ($foranKey) {
        'fardiganmald' => 'ok',
        'godkand', 'skickad' => 'brand',
        'nekad' => 'danger',
        default => 'muted',
    };
    $comment = af_ordrar_status_comment($open);
    $foranArende = trim((string) ($open['foranmalan_arende'] ?? ''));
    $foranSent = af_ordrar_v3_step_raw($open, 'foranmald');
    if ($foranLabel !== '' && $foranSent !== '') {
        $foranLabel .= ' ' . af_ordrar_v3_date($foranSent);
    }
    $foranSub = trim(($foranArende !== '' ? 'Ärende ' . $foranArende : '') . ($foranArende !== '' && $comment !== '' ? ' · ' : '') . $comment);
    $tiles[] = af_ordrar_v3_tile('Föranmälan', $foranLabel !== '' ? $foranLabel : '–', $foranTone, e($foranSub !== '' ? $foranSub : 'Ingen kommentar'));
    if ($kind === 'sol' || $kind === 'batteri') {
        $bestalld = af_ordrar_bestalld($open);
        $orderNos = af_ordrar_v3_shop_numbers($open);
        $tiles[] = af_ordrar_v3_tile(
            'Beställning',
            $bestalld ? 'Beställd' : (af_ordrar_orderrader_saved($open) ? 'Inköpslista sparad' : '–'),
            $bestalld ? 'ok' : (af_ordrar_orderrader_saved($open) ? 'warn' : 'muted'),
            $orderNos !== [] ? e(implode(' · ', $orderNos)) : ''
        );
    }
    $fx = af_ordrar_fakturera_status($open);
    $fxErrTile = af_ordrar_admin_fortnox_error($open);
    $fxLabel = match ($fx) {
        'faktura_skapad' => 'Faktura skapad',
        'order_skapad' => 'Order skriven',
        default => '–',
    };
    $fxTone = match ($fx) {
        'faktura_skapad' => 'ok',
        'order_skapad' => 'warn',
        default => 'muted',
    };
    $fxNote = '';
    if ($fx === '' && $fxErrTile !== '') {
        $fxLabel = 'Fortnox-fel';
        $fxTone = 'danger';
        $fxNote = e(af_ordrar_save_fail_text($fxErrTile));
        if (function_exists('af_ordrar_fortnox_pnr_gap') && af_ordrar_fortnox_pnr_gap($fxErrTile)) {
            $fxNote .= af_ordrar_fortnox_pnr_next_html($open, $openId);
        }
    }
    $tiles[] = af_ordrar_v3_tile('Fakturering', $fxLabel, $fxTone, $fxNote);

    return '<section class="v3-card" id="steg-status" data-step="status">'
        . '<div class="v3-chead"><span class="v3-ic is-tag">' . af_ordrar_v3_icon('home') . '</span><div class="v3-grow"><h2>Objekt &amp; läge</h2><div class="v3-sub">Kunduppgifter och var ordern står. Läget läses från AgentApi' . ($kind === 'sol' ? ', Solkoll' : '') . ' och Fortnox.</div></div></div>'
        . '<div class="v3-ov"><div>' . $f . '</div><div>' . $datum . '</div></div>'
        . '<p class="v3-kick v3-kick-lage">Läge</p><div class="v3-tiles">' . implode('', $tiles) . '</div>'
        . '</section>';
}

/** Anteckningen läses från samma orderlager som sparningen, inte från en tidigare kopia i minnet. */
function af_ordrar_v3_install_note(array $open, int $openId): string
{
    $id = (int) ($open['reminder_id'] ?? 0);
    if ($id <= 0) {
        $id = $openId;
    }
    if ($id > 0 && function_exists('af_purchase_get')) {
        // Bara den här ordern. Listans cache och stämpel hör till tavlan.
        if (function_exists('af_purchase_cache_forget_id')) {
            af_purchase_cache_forget_id($id);
        }
        $fresh = af_purchase_get($id);
        if (is_array($fresh)) {
            return trim((string) ($fresh['install_note'] ?? ''));
        }
    }

    return trim((string) ($open['install_note'] ?? ''));
}

/** Bekräfta-formuläret: samma fältnamn som den gamla vyn (ordrar.spara / ordrar.slutfor / ordrar.pick). */
function af_ordrar_v3_bekrafta_form(array $open, string $company, int $openId, ?array $reminder, bool $forceEdit = false): array
{
    $cachedSuggest = $GLOBALS['_FLOW_ORDRAR_SUGGEST'][$openId] ?? null;
    if (is_array($cachedSuggest)) {
        $suggest = $cachedSuggest;
        unset($GLOBALS['_FLOW_ORDRAR_SUGGEST'][$openId]);
    } else {
        $prepared = function_exists('af_ordrar_bekrafta_prepare')
            ? af_ordrar_bekrafta_prepare($open, $reminder)
            : ['row' => $open, 'suggest' => af_ordrar_confirm_suggest($open, $reminder)];
        $open = is_array($prepared['row'] ?? null) ? $prepared['row'] : $open;
        $suggest = is_array($prepared['suggest'] ?? null) ? $prepared['suggest'] : af_ordrar_confirm_suggest($open, $reminder);
    }
    $huvud = (string) ($suggest['huvudsokande'] ?? '');
    $ownerCards = af_ordrar_owner_cards($suggest);
    $kind = af_ordrar_ui_kind($open['kind'] ?? '');

    // Fastighet och ägare ingår inte i det administrativa flödet. Inga ägar- eller fastighetsfält skickas med,
    // så ordrar.spara lämnar sparade ägare, personnummer och fastighetsbeteckning orörda (af_ordrar_apply_confirm_fields).
    $hidden = flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.spara">'
        . '<input type="hidden" name="id" value="' . $openId . '">';

    $block = function_exists('af_ordrar_bekrafta_block_message') ? af_ordrar_bekrafta_block_message($open) : '';
    if ($block === '' && af_ordrar_ui_kind($open['kind'] ?? '') === '') {
        $block = 'Välj produkt.';
    }
    $body = ($block !== '' ? '<p class="v3-alert" data-v3-missing>' . e($block) . '</p>' : '')
        . '<span class="v3-lbl" id="v3-prod-lbl">Produkt</span><div class="v3-seg" role="radiogroup" aria-labelledby="v3-prod-lbl" aria-required="true" data-v3-kind>';
    foreach (af_ordrar_v3_products() as $key => $label) {
        $on = $kind === $key;
        $body .= '<label class="v3-seg-opt' . ($on ? ' is-on' : '') . '"><input type="radio" name="kind" value="' . e($key) . '" required' . ($on ? ' checked' : '') . '><span>' . e($label) . '</span></label>';
    }
    $body .= '</div><div class="v3-help">Sparas direkt vid byte. Menyn och stegen ändras efter produkten.</div>'
        . '<p class="v3-alert" data-v3-kind-req hidden>Detta är obligatoriskt.</p>';
    if ($kind === 'sol') {
        $body .= af_ordrar_v3_kalkyl_html($open);
    } elseif ($kind === 'batteri') {
        $body .= af_ordrar_v3_sigen_kalkyl_html($open);
    }
    $price = af_ordrar_att_betala_amount($open);
    $autoAttr = '';
    if ($kind === 'batteri' && function_exists('af_ordrar_battery_calc') && function_exists('flow_offert_kalkyl_att_betala')) {
        $batteryCalc = af_ordrar_battery_calc($open);
        $suggestedAmount = $batteryCalc === [] ? 0 : (int) flow_offert_kalkyl_att_betala($batteryCalc, 'batteri');
        // Jämför med den sparade kalkylen. Ägarnas antal skrivs i det dolda fältet
        // och skriptet räknar om Att betala när data-auto är 1, även i Fakturera.
        $auto = ($price <= 0 || ($suggestedAmount > 0 && $price === $suggestedAmount)) ? '1' : '0';
        $autoAttr = ' data-auto="' . $auto . '"';
    }
    $body .= '<div class="v3-fgrid">'
        . '<div class="v3-f is-full"><label for="v3-what">Vad som ska installeras</label><input id="v3-what" type="text" name="install_what" value="' . e((string) ($open['install_what'] ?? '')) . '" autocomplete="off"><div class="v3-help">Detta blir specifikationen på fakturan och följer med i kalenderbokningen.</div></div>'
        . '<div class="v3-f"><label for="v3-pris">Att betala</label><input id="v3-pris" type="text" name="pris" inputmode="numeric" value="' . ($price > 0 ? e(af_ordrar_kr($price)) : '') . '" autocomplete="off" data-v3-need="pris"' . $autoAttr . ($price > 0 ? '' : ' aria-invalid="true"') . '><div class="v3-help">Det kunden betalar efter grön teknik. Samma belopp som i Fakturera.</div>'
        . ($price > 0 ? '' : '<p class="v3-alert" data-v3-missing-pris>Saknas: pris.</p>')
        . '</div>'
        . af_ordrar_v3_att_betala_error_html($open)
        . '<div class="v3-f"><label for="v3-note">Anteckning till installation</label><div class="v3-fieldline"><textarea id="v3-note" name="install_note" rows="3" data-v3-autosave-action="ordrar.install_note">' . e(af_ordrar_v3_install_note($open, $openId)) . '</textarea><p class="v3-autosave" data-v3-field-status role="status"></p></div><div class="v3-help">Syns inte för kunden. Följer med i bokningen i kalendern till installatören.</div></div>'
        . '</div>'
        . af_ordrar_payouts_html($open);
    $form = '<form id="v3-f-bekrafta" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="bekrafta" data-v3-no-identity>' . $hidden . '<fieldset class="v3-cbody">' . $body . '</fieldset></form>';
    return ['html' => $form, 'huvud' => $huvud, 'owners' => $ownerCards];
}

function af_ordrar_v3_bekrafta_html(array $open, string $company, int $openId, array $step, ?FlowStore $store, ?array $reminder): string
{
    $state = $step['state'];
    $n = (int) $step['n'];
    $kind = af_ordrar_ui_kind($open['kind'] ?? '');
    $form = af_ordrar_v3_bekrafta_form($open, $company, $openId, $reminder);
    if ($state === 'klar') {
        $orderNo = trim((string) ($open['fortnox_order'] ?? ''));
        $fxUrl = af_ordrar_fortnox_order_url($open);
        $bookedRaw = af_ordrar_install_start($open, $store);
        $calUrl = $bookedRaw !== '' ? af_ordrar_booking_cal_url($open, $store) : '';
        $price = af_ordrar_fortnox_price($open);
        $owners = $form['owners'];
        $med = max(0, count($owners) - 1);
        $when = af_ordrar_v3_bekrafta_when($open);
        $facts = [af_ordrar_v3_products()[$kind] ?? ''];
        $facts[] = e($form['huvud'] !== '' ? $form['huvud'] : af_ordrar_name($open)) . ($med > 0 ? ' + ' . $med . ' medsökande' : '');
        if ($price > 0) {
            $facts[] = e(af_ordrar_v3_kr($price)) . ' efter grön teknik';
        }
        $sigenFact = function_exists('flow_sigen_summary_label') ? flow_sigen_summary_label($open) : '';
        if ($sigenFact !== '') {
            $facts[] = e($sigenFact);
        }
        if ($when !== '') {
            $facts[] = e(af_ordrar_v3_date($when));
        }
        $links = [];
        if ($orderNo !== '') {
            $links[] = $fxUrl !== ''
                ? '<a class="v3-lnk" href="' . e($fxUrl) . '" target="_blank" rel="noopener">Fortnox-order ' . e($orderNo) . ' ' . af_ordrar_v3_icon('ext') . '</a>'
                : '<span class="v3-lnk is-plain">Fortnox-order ' . e($orderNo) . '</span>';
        }
        if ($bookedRaw !== '') {
            $links[] = '<a class="v3-lnk" href="' . e($calUrl) . '">Bokad tid i kalendern: ' . e(af_ordrar_v3_date($bookedRaw)) . ' ' . af_ordrar_v3_icon('ext') . '</a>';
        }
        $open = function_exists('flow_webshop_view_sync') ? flow_webshop_view_sync($open) : $open;
        $fxErr = af_ordrar_admin_fortnox_error($open);
        $summary = '<div class="v3-summary" data-v3-summary><div class="v3-sline"><b>' . ($orderNo !== '' ? 'Fortnox-order skapad' : 'Bekräftad') . '</b> · '
            . ($bookedRaw !== '' ? 'Installation ' . e(af_ordrar_v3_date($bookedRaw)) : 'Ingen tid bokad') . '</div>'
            . '<div class="v3-sfacts">' . implode(' · ', array_filter($facts, static fn($v) => $v !== '')) . '</div>'
            . ($orderNo === '' && $fxErr !== '' ? '<p class="v3-alert">' . e(af_ordrar_save_fail_text($fxErr)) . ' Bokningen gjordes ändå. Fakturering kan skapa ordern.</p>'
                . (function_exists('af_ordrar_fortnox_pnr_gap') && af_ordrar_fortnox_pnr_gap($fxErr) ? af_ordrar_fortnox_pnr_next_html($open, $openId) : '') : '')
            . ($links !== [] ? '<div class="v3-links">' . implode('', $links) . '</div>' : '')
            . ($bookedRaw !== '' ? '<p class="v3-help2" data-v3-kundmail>' . e(af_ordrar_v3_kundbekraftelse_status($open, $store)) . '</p>' : '')
            . af_ordrar_payouts_summary_html($open)
            . ($orderNo === '' ? '<p class="v3-under"><button type="submit" form="v3-f-bekrafta" class="v3-btn is-primary" name="action" value="ordrar.fortnox_utan_bokning" data-v3-primary="bekrafta" data-working="Skapar order…">Skapa Fortnox-order</button></p>' : '')
            . '</div>';
        $edit = '<div class="v3-editbox" data-v3-edit="bekrafta" hidden>' . $form['html']
            . '<div class="v3-rowbtns v3-edit-actions"><button type="submit" form="v3-f-bekrafta" class="v3-btn is-sec" name="action" value="ordrar.spara" data-v3-sec="bekrafta" data-working="Sparar…">Spara</button><button type="button" class="v3-btn is-ghost" data-v3="close-edit">Stäng</button></div>'
            . '<div class="v3-err" data-v3-err="bekrafta" role="alert" hidden></div></div>';
        return af_ordrar_v3_shell('bekrafta', $n, 'klar', 'Bekräfta', '', $summary . $edit, af_ordrar_v3_kebab([['edit-bekrafta', 'Ändra uppgifter…']]));
    }
    $secondary = '<button type="submit" form="v3-f-bekrafta" class="v3-btn is-sec" name="action" value="ordrar.spara" data-v3-sec="bekrafta" data-working="Sparar…">Spara</button>';
    $utanBokning = '<p class="v3-under"><button type="submit" form="v3-f-bekrafta" class="v3-textlink" name="action" value="ordrar.fortnox_utan_bokning" data-v3-utan-bokning="1" data-working="Skapar order…" title="Skriver ordern i Fortnox. Ingen tid bokas och inget skickas till kunden.">Skapa Fortnox-order (utan bokning)</button></p>';
    $block = function_exists('af_ordrar_bekrafta_block_message') ? af_ordrar_bekrafta_block_message($open) : '';
    $fxErrTodo = af_ordrar_admin_fortnox_error($open);
    $pnrNext = $fxErrTodo !== '' && function_exists('af_ordrar_fortnox_pnr_gap') && af_ordrar_fortnox_pnr_gap($fxErrTodo)
        ? af_ordrar_fortnox_pnr_next_html($open, $openId)
        : '';
    if (af_ordrar_v3_bekraftad($open, $store)) {
        // Tiden är bokad men Fortnox-ordern kunde inte skrivas: uppgifter saknas.
        $bookedRaw = af_ordrar_install_start($open, $store);
        $actions = af_ordrar_v3_actions(
            'bekrafta',
            'Skapa Fortnox-order',
            'Skapar order…',
            'Tiden är redan bokad. Ordern skrivs i Fortnox när uppgifterna är kompletta.',
            'v3-f-bekrafta',
            'ordrar.fortnox_utan_bokning',
            $secondary,
            '',
            $block !== ''
        );
        $sub = ($bookedRaw !== '' ? 'Bokad ' . e(af_ordrar_v3_date($bookedRaw)) . '. ' : '') . 'Fyll i det som saknas så skrivs ordern i Fortnox.';
        return af_ordrar_v3_shell('bekrafta', $n, 'todo', 'Bekräfta', $sub, $form['html'] . $pnrNext . $actions);
    }
    $booksLater = af_ordrar_books_at_bestall($open);
    $actions = af_ordrar_v3_actions(
        'bekrafta',
        $booksLater ? 'Skapa order' : 'Skapa order och boka',
        'Skapar order…',
        $block !== '' ? $block : ($booksLater
            ? 'När ärendet slutförs skrivs ordern i Fortnox. Installationen bokas i Beställ när du bekräftar förslaget.'
            : 'När ärendet slutförs skrivs ordern i Fortnox och den föreslagna installationstiden bokas. Ändrar du inget ovan bokas förslaget.'),
        'v3-f-bekrafta',
        'ordrar.slutfor',
        $secondary,
        '',
        $block !== '',
        $utanBokning
    );
    $slotHtml = '';
    if (!$booksLater && $store instanceof FlowStore) {
        $slotHtml = af_ordrar_proposed_slot_html($store, $open, 'v3-help2');
        if ($slotHtml !== '') {
            $slotHtml .= '<p class="v3-help" data-v3-install-only>Bara installation bokas. Laddboxar finns på lager, så ingen leverans planeras.</p>'
                . af_ordrar_v3_install_date_html($open, $store, 'v3-bekrafta-install', 'v3-f-bekrafta', af_ordrar_proposed_slot($store, $open))
                . af_ordrar_warnings_html(af_ordrar_bekrafta_warnings($store, $open));
        }
    }
    return af_ordrar_v3_shell(
        'bekrafta',
        $n,
        'todo',
        'Bekräfta',
        $booksLater
            ? 'Kontrollera uppgifterna. Ordern skapas i Fortnox. Installationen bokas senare i Beställ.'
            : 'Kontrollera uppgifterna. Ordern skapas i Fortnox och den föreslagna installationstiden bokas. Ändra datum eller klockslag om du vill ha en annan tid.',
        $form['html'] . $slotHtml . $pnrNext . $actions,
        af_ordrar_v3_kebab([['utan-bokning', 'Skapa Fortnox-order (utan bokning)']])
    );
}

/** Läser om kundbekräftelsen redan gått. Skickar inget mejl och ingen sms. */
function af_ordrar_v3_kundbekraftelse_status(array $row, ?FlowStore $store = null): string
{
    $bookingId = (int) ($row['booking_id'] ?? 0);
    if ($bookingId <= 0 || !function_exists('flow_sms_sent_row')) {
        return '';
    }
    $start = function_exists('af_ordrar_install_start') ? af_ordrar_install_start($row, $store) : '';
    $booking = null;
    if ($store instanceof FlowStore && function_exists('af_ordrar_linked_booking')) {
        $linked = af_ordrar_linked_booking($row, $store);
        $booking = is_array($linked) ? $linked : null;
    }
    if (!is_array($booking)) {
        $booking = [
            'id' => $bookingId,
            'starts_at' => $start,
            'status' => 'booked',
            'updated_at' => (string) ($row['updated_at'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }
    if (($booking['status'] ?? 'booked') === 'cancelled') {
        return '';
    }
    $sent = flow_sms_sent_row($bookingId, (string) ($booking['starts_at'] ?? $start));
    $emailAt = trim((string) ($sent['email_at'] ?? ''));
    if (!empty($sent['email']) || $emailAt !== '') {
        return 'Kundbekräftelse skickad' . ($emailAt !== '' ? ' ' . af_ordrar_v3_date($emailAt) : '') . '.';
    }
    if (function_exists('flow_sol_calendar_customer_mail_blocked') && flow_sol_calendar_customer_mail_blocked($booking)) {
        return 'Ingen kundbekräftelse skickas för den här bokningen.';
    }
    if (function_exists('flow_booking_mail_age_ready') && !flow_booking_mail_age_ready($booking, flow_now())) {
        return 'Kundbekräftelse tidigast två timmar efter senaste ändring.';
    }
    return 'Kundbekräftelse kan skickas. Inget har gått än.';
}

function af_ordrar_v3_fx_rows_html(array $lines, bool $readonly): string
{
    $choices = af_ordrar_fortnox_housework_choices();
    if ($readonly) {
        $html = '<table class="v3-tbl is-ro"><thead><tr><th>Artikelnr</th><th>Benämning</th><th>Husarbete</th><th>Antal</th><th>À-pris</th><th class="is-num">Summa</th></tr></thead><tbody>';
        $mlist = '<div class="v3-mlist">';
        foreach ($lines as $line) {
            if (trim((string) $line['description']) === '' && trim((string) $line['article']) === '' && trim((string) $line['price']) === '') {
                continue;
            }
            $text = (($line['role'] ?? '') === 'text');
            $hw = $text ? 'Textrad' : ($choices[(string) $line['housework']] ?? (string) $line['housework']);
            $sum = $text ? '' : af_ordrar_fortnox_line_sum_text($line);
            $html .= '<tr><td>' . e((string) $line['article']) . '</td><td>' . e((string) $line['description']) . '</td><td>' . e($hw) . '</td><td>' . e($text ? '' : (string) $line['qty']) . '</td><td>' . e($text ? '' : (string) $line['price']) . '</td><td class="is-num">' . e($sum) . '</td></tr>';
            $mlist .= '<div class="v3-li"><span class="v3-mn">' . e((string) $line['description']) . '<small>' . e($text ? 'Textrad' : ((string) ($line['qty'] !== '' ? $line['qty'] : '1')) . ' × ' . (string) $line['price'] . ' · ' . $hw) . '</small></span><span class="v3-ma">' . e($sum) . '</span></div>';
        }
        return $html . '</tbody></table>' . $mlist . '</div>';
    }
    $head = '<div class="v3-fxhead" aria-hidden="true"><span>Artikelnr</span><span>Benämning</span><span>Husarbete</span><span>Antal</span><span>À-pris</span><span class="is-num">Summa</span><span></span></div>';
    $rows = '';
    foreach ($lines as $i => $line) {
        if (trim((string) ($line['description'] ?? '')) === '' && trim((string) ($line['article'] ?? '')) === '' && trim((string) ($line['price'] ?? '')) === '' && trim((string) ($line['role'] ?? '')) === '') {
            continue;
        }
        $rows .= af_ordrar_v3_fx_row_html($line, (int) $i, $choices);
    }
    $tools = '<div class="v3-fxadd"><button type="button" class="v3-btn is-sec" data-v3-fx-add="extra">+ Lägg till rad</button>'
        . '<button type="button" class="v3-btn is-sec" data-v3-fx-add="text">+ Textrad</button></div>';
    $tpl = '<template data-v3-fx-tpl="extra">' . af_ordrar_v3_fx_row_html([
        'row_id' => '', 'article' => '', 'description' => '', 'housework' => '', 'qty' => '1', 'price' => '', 'role' => 'extra',
    ], 0, $choices) . '</template>'
        . '<template data-v3-fx-tpl="text">' . af_ordrar_v3_fx_row_html([
            'row_id' => '', 'article' => '', 'description' => '', 'housework' => '', 'qty' => '', 'price' => '', 'role' => 'text',
        ], 0, $choices) . '</template>';

    return '<div class="v3-fxlines">' . $head . $rows . '</div>' . $tools . $tpl;
}

/** @param array<string,mixed> $line @param array<string,string> $choices */
function af_ordrar_v3_fx_row_html(array $line, int $i, array $choices): string
{
    $role = (string) ($line['role'] ?? '');
    if (!in_array($role, ['product', 'extra', 'text'], true)) {
        $role = 'extra';
    }
    $text = $role === 'text';
    $locked = $role === 'product';
    $sum = $text ? '' : af_ordrar_fortnox_line_sum_text($line);
    $desc = (string) ($line['description'] ?? '');
    $qty = (string) ($line['qty'] ?? '');
    $cls = 'v3-fxrow' . ($text ? ' is-text' : '') . ($locked ? ' is-product' : '');
    $lock = ($locked || $text) ? ' readonly' : '';
    $hw = af_ordrar_v3_fx_hw_select('fx_hw[' . $i . ']', $choices, (string) ($line['housework'] ?? ''), $locked || $text);
    $remove = $locked ? '<span class="v3-fx-remove"></span>' : '<button type="button" class="v3-fx-remove" data-v3-fx-remove aria-label="Ta bort rad">Ta bort</button>';
    $title = $desc !== '' ? $desc : ($text ? 'Textrad' : 'Ny rad');

    return '<details class="' . $cls . '" open data-rowid="' . e((string) ($line['row_id'] ?? '')) . '" data-v3-fxrow data-v3-fx-role="' . e($role) . '">'
        . '<summary><span class="v3-mn' . ($desc === '' ? ' is-empty' : '') . '" data-v3-fxn>' . e($title) . '</span><span class="v3-mq" data-v3-fxq>' . e($text || $qty === '' ? '' : $qty . ' st') . '</span><span class="v3-ma" data-v3-fxsum>' . e($sum !== '' ? $sum : '–') . '</span></summary>'
        . '<div class="v3-fxbody">'
        . '<input type="hidden" name="fx_rowid[]" value="' . e((string) ($line['row_id'] ?? '')) . '">'
        . '<input type="hidden" name="fx_role[]" value="' . e($role) . '">'
        . '<input type="hidden" name="fx_touched[]" value="0" data-v3-fx-touched>'
        . '<label class="v3-fx-art"><span>Artikelnr</span><input type="text" name="fx_article[]" value="' . e((string) ($line['article'] ?? '')) . '" inputmode="numeric" autocomplete="off"' . $lock . '></label>'
        . '<label class="v3-fx-desc"><span>Benämning</span><input type="text" name="fx_desc[]" value="' . e($desc) . '" autocomplete="off"></label>'
        . $hw
        . '<label class="v3-fx-qty"><span>Antal</span><input type="text" name="fx_qty[]" inputmode="decimal" value="' . e($qty) . '" autocomplete="off"' . $lock . '></label>'
        . '<label class="v3-fx-price"><span>À-pris</span><input type="text" name="fx_price[]" inputmode="decimal" value="' . e((string) ($line['price'] ?? '')) . '" autocomplete="off"' . $lock . '></label>'
        . '<span class="v3-fx-sum is-num" data-v3-fxsum>' . e($sum !== '' ? $sum : '–') . '</span>'
        . $remove
        . '</div></details>';
}

/** Husarbete på fakturaraden. Samma koder som Fortnox HouseWorkType. Etiketten syns i kolumnhuvudet, och på mobil via label > span. */
function af_ordrar_v3_fx_hw_select(string $name, array $choices, string $current, bool $locked = false): string
{
    $html = '<label class="v3-fx-hw"><span>Husarbete</span>';
    if ($locked) {
        $html .= '<input type="hidden" name="' . e($name) . '" value="' . e($current) . '">';
        $html .= '<select data-v3-fx-hw disabled aria-disabled="true">';
    } else {
        $html .= '<select name="' . e($name) . '" data-v3-fx-hw>';
    }
    foreach ($choices as $value => $label) {
        $selected = (string) $value === $current ? ' selected' : '';
        $html .= '<option value="' . e((string) $value) . '"' . $selected . '>' . e((string) $label) . '</option>';
    }
    return $html . '</select></label>';
}

function af_ordrar_v3_att_betala_error_html(array $open): string
{
    $error = af_ordrar_att_betala_error($open);
    if ($error === '') {
        return '';
    }
    return '<p class="v3-alert" data-v3-pay-error>' . e($error) . '</p>';
}

/** Samma kundpris som Bekräfta. Ett lagrat belopp, två fält. */
function af_ordrar_v3_att_betala_field(array $open): string
{
    $amount = af_ordrar_att_betala_amount($open);
    $value = $amount > 0 ? af_ordrar_kr($amount) : '';
    return '<div class="v3-fxpay"><label for="v3-faktura-att-betala">Att betala</label>'
        . '<input id="v3-faktura-att-betala" name="pris" inputmode="numeric" autocomplete="off" value="' . e($value) . '">'
        . '<p class="v3-help">Bara produkten, efter grön teknik. Tilläggsrader läggs ovanpå.</p></div>';
}

function af_ordrar_v3_faktura_html(array $open, string $company, int $openId, array $step): string
{
    $open = function_exists('af_ordrar_display_row') ? af_ordrar_display_row($open) : $open;
    $customer = function_exists('af_ordrar_fakturering_customer')
        ? af_ordrar_fakturering_customer($open)
        : ['name' => '', 'email' => '', 'phone' => '', 'address' => ''];
    $state = $step['state'];
    $n = (int) $step['n'];
    if ($state === 'locked') {
        return af_ordrar_v3_shell('faktura', $n, 'locked', 'Fakturering', e($step['reason']), '');
    }
    $orderNo = trim((string) ($open['fortnox_order'] ?? ''));
    $fxUrl = af_ordrar_fortnox_order_url($open);
    $data = af_ordrar_v3_fakturering_data($open);
    $orderLink = $orderNo !== ''
        ? ($fxUrl !== '' ? '<a class="v3-lnk" href="' . e($fxUrl) . '" target="_blank" rel="noopener">' . e($orderNo) . ' ' . af_ordrar_v3_icon('ext') . '</a>' : e($orderNo))
        : '';
    if ($state === 'klar') {
        $invoice = $data['invoice'] !== '' ? $data['invoice'] : af_ordrar_invoice_number($open);
        $row = $open;
        if ($invoice !== '' && af_ordrar_invoice_number($row) === '') {
            $row['fortnox_invoice'] = $invoice;
        }
        $invUrl = af_ordrar_fortnox_invoice_url($row);
        $date = af_ordrar_v3_step_raw($open, 'faktura_skapad');
        $pay = $data['pay'] !== '' ? $data['pay'] : trim((string) ($open['fortnox_att_betala'] ?? ''));
        $links = [];
        if ($invUrl !== '') {
            $links[] = '<a class="v3-lnk" href="' . e($invUrl) . '" target="_blank" rel="noopener">Öppna faktura ' . e($invoice) . ' ' . af_ordrar_v3_icon('ext') . '</a>';
        }
        if ($orderNo !== '' && $fxUrl !== '') {
            $links[] = '<a class="v3-lnk" href="' . e($fxUrl) . '" target="_blank" rel="noopener">Fortnox-order ' . e($orderNo) . ' ' . af_ordrar_v3_icon('ext') . '</a>';
        }
        $facts = [];
        if ($date !== '') {
            $facts[] = e(af_ordrar_v3_date($date));
        }
        if ($orderNo !== '') {
            $facts[] = 'Fortnox-order ' . e($orderNo);
        }
        $facts[] = 'belopp hämtat från Fortnox';
        $count = 0;
        foreach ($data['lines'] as $line) {
            if (trim((string) $line['description']) !== '' || trim((string) $line['price']) !== '') {
                $count++;
            }
        }
        $creditNo = trim((string) ($open['fortnox_credit_invoice'] ?? ''));
        $cancelled = !empty($open['fortnox_invoice_cancelled']);
        if ($creditNo !== '') {
            $creditRow = $open;
            $creditRow['fortnox_invoice'] = $creditNo;
            $creditUrl = af_ordrar_fortnox_invoice_url($creditRow);
            $links[] = $creditUrl !== ''
                ? '<a class="v3-lnk" href="' . e($creditUrl) . '" target="_blank" rel="noopener">Kreditfaktura ' . e($creditNo) . ' ' . af_ordrar_v3_icon('ext') . '</a>'
                : '<span class="v3-lnk is-plain">Kreditfaktura ' . e($creditNo) . '</span>';
        }
        $void = '';
        if ($invoice !== '' && !$cancelled && $creditNo === '') {
            $post = e(af_ordrar_url(['co' => $company, 'id' => $openId]));
            $void = '<form id="v3-f-makulera" method="post" action="' . $post . '" data-v3-form="faktura-void" hidden>' . flow_csrf_field()
                . '<input type="hidden" name="action" value="ordrar.faktura_makulera"><input type="hidden" name="id" value="' . $openId . '"></form>'
                . '<form id="v3-f-kreditera" method="post" action="' . $post . '" data-v3-form="faktura-void" hidden>' . flow_csrf_field()
                . '<input type="hidden" name="action" value="ordrar.faktura_kreditera"><input type="hidden" name="id" value="' . $openId . '"></form>'
                . '<div class="v3-actrow"><button type="submit" form="v3-f-makulera" class="v3-btn is-sec" data-v3-hold="1">Makulera</button>'
                . '<button type="submit" form="v3-f-kreditera" class="v3-btn is-sec" data-v3-hold="1">Kreditera</button></div>'
                . '<p class="v3-help">Makulera och kreditera skickas direkt till Fortnox. En bokförd faktura makuleras inte, den krediteras.</p>';
        } elseif ($cancelled) {
            $void = '<p class="v3-help">Fakturan är makulerad.</p>';
        }
        $summary = '<div class="v3-summary"><div class="v3-sline"><b>Faktura ' . e($invoice !== '' ? $invoice : '') . ' skapad</b>' . ($pay !== '' ? ' · Att betala ' . e($pay) : '') . '</div>'
            . '<div class="v3-sfacts">' . implode(' · ', $facts) . '</div>'
            . ($links !== [] ? '<div class="v3-links">' . implode('', $links) . '</div>' : '')
            . ($count > 0 ? '<details class="v3-sub-d" data-sub="fx_ro"><summary><span class="v3-chev">▶</span><span class="v3-t">Fakturarader</span><span class="v3-s">' . $count . ' rader</span></summary><div class="v3-subbody">' . af_ordrar_v3_fx_rows_html($data['lines'], true) . '</div></details>' : '')
            . af_ordrar_payouts_summary_html($open)
            . af_ordrar_payout_retry_html($open, $company, $openId)
            . $void
            . '</div>';
        return af_ordrar_v3_shell('faktura', $n, 'klar', 'Fakturering', '', $summary);
    }

    $errors = '';
    if ($data['error'] !== '') {
        $errors .= '<p class="v3-alert">' . e(af_ordrar_save_fail_text($data['error'])) . ($data['source'] === 'snapshot' ? ' Visar senast sparade rader.' : '') . '</p>';
    }
    $gtError = trim((string) ($open['fortnox_gt_error'] ?? ''));
    if ($gtError !== '') {
        $errors .= '<p class="v3-alert">' . e(af_ordrar_save_fail_text($gtError)) . '</p>';
    }
    $open = function_exists('flow_webshop_view_sync') ? flow_webshop_view_sync($open) : $open;
    $fxErr = af_ordrar_admin_fortnox_error($open);
    if ($orderNo === '' && $fxErr !== '') {
        $errors .= '<p class="v3-alert">' . e(af_ordrar_save_fail_text($fxErr)) . '</p>';
        if (function_exists('af_ordrar_fortnox_pnr_gap') && af_ordrar_fortnox_pnr_gap($fxErr)) {
            $errors .= af_ordrar_fortnox_pnr_next_html($open, $openId);
        }
    }
    // Eget formulär utanför v3-f-faktura (formulär får inte nästlas); knappen pekar hit med form-attributet.
    $fxUpdId = 'v3-f-fx-uppdatera-' . $openId;
    $fxUpdForm = '';
    $fxUpdBtn = '';
    $fxErsId = 'v3-f-fx-ersatt-' . $openId;
    $fxErsForm = '';
    if ($orderNo !== '') {
        $fxInvoiced = $data['invoice'] !== '' || af_ordrar_invoice_number($open) !== '';
        $fxUpdForm = '<form id="' . e($fxUpdId) . '" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="faktura" hidden>'
            . flow_csrf_field()
            . '<input type="hidden" name="action" value="ordrar.fortnox_uppdatera"><input type="hidden" name="id" value="' . $openId . '"></form>';
        $fxUpdBtn = $fxInvoiced
            ? '<p class="v3-help2 v3-fx-uppdatera"><button type="submit" form="' . e($fxUpdId) . '" class="v3-btn is-sec" data-js="fx-uppdatera" disabled aria-disabled="true">Uppdatera order i Fortnox</button> Ordern är fakturerad – kan inte uppdateras.</p>'
            : '<p class="v3-help2 v3-fx-uppdatera"><button type="submit" form="' . e($fxUpdId) . '" class="v3-btn is-sec" data-js="fx-uppdatera" data-working="Uppdaterar…">Uppdatera order i Fortnox</button> Skickar om ägare, fastighet och belopp till samma Fortnox-order.</p>';
        if (!$fxInvoiced) {
            // Låst i lagret kan Fortnox inte ändra. Enda vägen är att makulera och skapa en ny order, efter bekräftelse.
            $fxErsForm = '<form id="' . e($fxErsId) . '" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="faktura" hidden>'
                . flow_csrf_field()
                . '<input type="hidden" name="action" value="ordrar.fortnox_ersatt"><input type="hidden" name="id" value="' . $openId . '"></form>';
            $fxUpdBtn .= '<details class="v3-fx-ersatt"><summary>Ordern är låst i lagret?</summary>'
                . '<p class="v3-help2">Fortnox kan inte ändra en order som är låst i lagret. Då makuleras ordern och en ny order skapas med ändringarna.</p>'
                . '<p class="v3-help2"><label><input type="checkbox" name="confirm" value="1" form="' . e($fxErsId) . '" required> Jag förstår att Fortnox-order ' . e($orderNo) . ' makuleras och ersätts av en ny order</label></p>'
                . '<p class="v3-help2"><button type="submit" form="' . e($fxErsId) . '" class="v3-btn is-sec" data-js="fx-ersatt" data-working="Ersätter…">Makulera och skapa ny order</button></p></details>';
        }
    }
    $payError = af_ordrar_att_betala_error($open);
    $head = $orderNo !== ''
        ? '<p class="v3-help2 is-first">Fortnox-order: ' . $orderLink . '</p>' . $fxUpdBtn
        : '<p class="v3-help2 is-first">Ingen Fortnox-order ännu.' . ($data['source'] === 'kalkyl' ? ' Raderna är förifyllda från Kalkylen.' : '') . ' Spara skapar ordern och skriver raderna.</p>';
    $form = '<form id="v3-f-faktura" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="faktura"' . af_ordrar_fx_gt_attrs($open) . ' data-sole-name="' . e($customer['name']) . '" data-sole-email="' . e($customer['email']) . '" data-sole-phone="' . e($customer['phone']) . '" data-sole-address="' . e($customer['address']) . '">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.fakturering"><input type="hidden" name="id" value="' . $openId . '">'
        . '<fieldset class="v3-cbody">' . $errors . $head
        . ($payError !== '' ? '<p class="v3-alert" data-v3-pay-error>' . e($payError) . '</p>' : '')
        . af_ordrar_v3_fx_rows_html($data['lines'], false)
        . af_ordrar_v3_att_betala_field($open)
        . '<div class="v3-stale" data-v3-stale hidden>Ändrat. Spara räknar om produktens rader från Att betala. Tilläggsrader ligger kvar.</div>'
        . '<p class="v3-note">Att betala är bara produkten. Tilläggsrader läggs ovanpå, efter sin grön teknik. Pris och antal på produktraderna följer Att betala.</p>'
        . af_ordrar_v3_faktura_confirm_html($open, $data['lines'])
        . af_ordrar_payouts_html($open)
        . '</fieldset></form>';
    $blocked = $payError !== '';
    $secondary = '<button type="submit" form="v3-f-faktura" class="v3-btn is-sec" name="intent" value="save" data-v3-sec="faktura" data-working="Sparar…"' . ($blocked ? ' disabled' : '') . '>Spara</button>';
    $what = $payError !== '' ? $payError : 'Öppnar sammanfattningen. Fakturan skapas i Fortnox när du bekräftar. Inget skickas till kunden.';
    $actions = af_ordrar_v3_actions('faktura', 'Skapa faktura', 'Skapar faktura…', $what, 'v3-f-faktura', 'ordrar.fakturering', $secondary, '', $blocked, '', false);
    $actions = str_replace(
        '<button type="submit" form="v3-f-faktura" class="v3-btn is-primary" data-v3-primary="faktura"',
        '<button type="button" class="v3-btn is-primary" data-v3-primary="faktura" data-v3-fx-open',
        $actions
    );
    return af_ordrar_v3_shell('faktura', $n, 'todo', 'Fakturering', 'Att betala är produktens belopp. Tillägg läggs ovanpå.', $form . $fxUpdForm . $fxErsForm . $actions);
}

function af_ordrar_v3_faktura_confirm_html(array $open, array $lines): string
{
    return '<details class="v3-fx-confirm" data-v3-faktura-confirm>'
        . '<summary>Visa sammanfattning</summary>'
        . af_ordrar_fakturering_summary_html($open, $lines)
        . '<p class="v3-help">Raderna nedan är de som skrivs till Fortnox.</p>'
        . '<button type="submit" class="v3-btn is-primary v3-fx-go" name="faktura_bekrafta" value="1" data-v3-faktura-go="1" data-v3-hold="1" data-working="Skapar faktura…">Bekräfta och skapa faktura</button>'
        . '</details>';
}

function af_ordrar_v3_stang_html(array $open, string $company, int $openId, array $step): string
{
    $state = $step['state'];
    $n = (int) $step['n'];
    if ($state === 'locked') {
        return af_ordrar_v3_shell('stang', $n, 'locked', 'Stäng ärendet', e($step['reason']), '');
    }
    if ($state === 'klar') {
        $date = trim((string) ($open['closed_at'] ?? ''));
        return af_ordrar_v3_shell('stang', $n, 'klar', 'Stäng ärendet', '', '<div class="v3-summary"><div class="v3-sline"><b>Ärendet stängt</b>' . ($date !== '' ? ' ' . e(af_ordrar_v3_date($date)) : '') . ' · ligger under Allt klart</div></div>');
    }
    $kind = af_ordrar_ui_kind($open['kind'] ?? '');
    $checks = [['Riktig Fortnox-faktura finns', af_ordrar_has_invoice($open)]];
    if ($kind === 'sol' || $kind === 'batteri') {
        $checks[] = ['Föranmälan Färdiganmäld', af_ordrar_fardiganmalan_klar($open)];
    }
    if ($kind === 'sol') {
        $checks[] = ['Solkoll Slutförd eller 4/4', af_ordrar_solkoll_dokumentation_klar($open)];
    }
    $list = '<ul class="v3-checklist">';
    foreach ($checks as $c) {
        $list .= '<li class="' . ($c[1] ? 'is-y' : 'is-n') . '">' . e($c[0]) . '</li>';
    }
    $list .= '</ul>';
    $form = '<form id="v3-f-stang" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="stang">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.stang"><input type="hidden" name="id" value="' . $openId . '"><input type="hidden" name="v3" value="1"></form>';
    $sub = $kind === 'laddbox'
        ? 'Fakturan finns. Stäng ärendet så flyttas ordern till Allt klart.'
        : 'Ordern flyttas till Allt klart automatiskt när allt nedan är uppfyllt. Du kan också stänga själv.';
    $actions = af_ordrar_v3_actions('stang', 'Allt är fakturerat och klart, stäng ärendet', 'Stänger…', 'Ordern flyttas till Allt klart.', 'v3-f-stang', 'ordrar.stang');
    return af_ordrar_v3_shell('stang', $n, 'todo', 'Stäng ärendet', e($sub), $list . $form . $actions);
}

/* ================= Batteri och sol: Föranmälan, Boka, Beställ ================= */

/** Segmentväljare med radioknappar (samma utseende som Produkt). */
function af_ordrar_v3_seg(string $name, array $choices, string $current, string $label, string $attr = ''): string
{
    $id = 'v3-seg-' . preg_replace('/[^a-z0-9_-]/i', '', $name);
    $html = '<span class="v3-lbl" id="' . e($id) . '">' . e($label) . '</span><div class="v3-seg" role="radiogroup" aria-labelledby="' . e($id) . '"' . $attr . '>';
    foreach ($choices as $value => $text) {
        $on = (string) $value === $current;
        $html .= '<label class="v3-seg-opt' . ($on ? ' is-on' : '') . '"><input type="radio" name="' . e($name) . '" value="' . e((string) $value) . '"' . ($on ? ' checked' : '') . '><span>' . e((string) $text) . '</span></label>';
    }
    return $html . '</div>';
}

/** Kort läge för menyn: Skickad / Godkänd / Fullmakt skickad / Utkast / Manuell. */
function af_ordrar_v3_foranmalan_short(array $row): string
{
    $status = af_ordrar_foranmalan_status($row);
    if ($status === 'C') {
        return 'Manuell';
    }
    if ($status === 'B') {
        return 'Utkast';
    }
    $case = af_ordrar_foranmalan_case_label($row);
    if ($case !== '') {
        return $case;
    }
    if (function_exists('flow_ellevio_fullmakt_applies') && flow_ellevio_fullmakt_applies($row)) {
        return !empty($row['fullmakt_signed']) ? 'E-signering signerad' : 'E-signering skickad';
    }
    if (flow_ext_catalog_has('fullmakt_automatik') && function_exists('flow_seom_fullmakt_applies') && flow_seom_fullmakt_applies($row)) {
        return match (flow_seom_fullmakt_status($row)) {
            'kund_signerad' => 'Kund signerad',
            'kund_skickad' => 'Skickad till kund',
            'sam_skickad' => 'Till Sam',
            default => 'SEOM',
        };
    }
    return 'Skickad';
}

/** När beställningen lades (tid om den finns). */
function af_ordrar_v3_bestall_when(array $row): string
{
    $at = trim((string) ($row['bestalld_at'] ?? ''));
    return $at !== '' ? $at : af_ordrar_v3_step_raw($row, 'bestalld');
}

/** Ordernummer hos webshopparna: ["Aprilice 2026104078", "Lightleap KO9"]. */
function af_ordrar_v3_shop_numbers(array $row): array
{
    $out = [];
    foreach (['aprilice' => 'Aprilice', 'lightleap' => 'Lightleap'] as $shop => $label) {
        $no = af_ordrar_shop_order_no($row, [], $shop);
        if ($no !== '') {
            $out[] = $label . ' ' . $no;
        }
    }
    return $out;
}

/**
 * Kostnad för beställningen (kr) om AgentApi skickat den. 0 = okänd.
 * Finns supplier_lines är summan deras belopp exkl. moms (Aprilice oförändrat,
 * Lightleap omräknat från inkl. moms). Annars bestall_kostnad som den sparats.
 */
function af_ordrar_v3_bestall_kostnad(array $row): int
{
    if (function_exists('af_ordrar_supplier_cost_sum')) {
        $sum = af_ordrar_supplier_cost_sum($row);
        if ($sum > 0) {
            return $sum;
        }
    }
    foreach (['bestall_kostnad', 'shop_kostnad'] as $key) {
        $raw = $row[$key] ?? null;
        if (is_int($raw) || is_float($raw)) {
            return (int) round((float) $raw);
        }
        if (is_string($raw)) {
            $clean = str_replace(["\u{00A0}", "\u{202F}", ' ', 'kr'], '', $raw);
            $clean = str_replace(',', '.', $clean);
            if (is_numeric($clean)) {
                return (int) round((float) $clean);
            }
        }
    }
    return 0;
}

/** Läget hos nätbolaget som AgentApi rapporterat (Skickad, Nekad, Godkänd, Färdiganmäld). */
function af_ordrar_v3_case_pills(array $row): string
{
    $current = af_ordrar_foranmalan_case_status($row);
    $html = '<div class="v3-pills" role="list" aria-label="Läge hos nätbolaget">';
    foreach (af_ordrar_foranmalan_case_statuses() as $value => $label) {
        $on = $current === $value;
        $tone = $on ? match ($value) {
            'fardiganmald' => 'ok',
            'nekad' => 'danger',
            default => 'brand',
        } : 'muted';
        $html .= '<span class="v3-pill is-' . e($tone) . ($on ? ' is-on' : '') . '" role="listitem"' . ($on ? ' aria-current="true"' : '') . '>' . e($label) . '</span>';
    }
    return $html . '</div>';
}

/** Ellevio: fullmaktens läge och ev. «Skicka igen» (ordrar.fullmakt_resend, samma som gamla vyn). */
function af_ordrar_v3_fullmakt_html(array $open, string $company, int $openId, bool $idleHint): string
{
    if (!function_exists('flow_ellevio_fullmakt_state') || !flow_ellevio_fullmakt_applies($open)) {
        return '';
    }
    $f = flow_ellevio_fullmakt_state($open);
    $err = trim((string) ($f['error'] ?? ''));
    $started = trim((string) ($f['token'] ?? '')) !== '' || $err !== '' || !empty($f['sent']) || !empty($f['signed']);
    if (!$started && !$idleHint) {
        return '';
    }
    if (!empty($f['signed'])) {
        $text = 'E-signeringen är signerad.';
    } elseif (!empty($f['viewed'])) {
        $text = 'Kunden har öppnat e-signeringen. Vi väntar på signering.';
    } elseif (!empty($f['handed_off'])) {
        $text = 'E-signeringen är startad hos AgentApi. Vi väntar på signering.';
    } elseif (!empty($f['sent'])) {
        $via = function_exists('flow_system_mail_path_label') ? flow_system_mail_path_label(trim((string) ($open['fullmakt_mail_path'] ?? ''))) : '';
        $text = 'E-signeringen är skickad till kunden' . ($via !== '' ? ' via ' . $via : '') . '. Vi väntar på signering.';
    } elseif ($err !== '') {
        $text = '';
    } else {
        $text = 'Ellevio: kunden signerar via e-signering. AgentApi gör föranmälan när den är signerad.';
    }
    $html = '<div class="v3-fullmakt">' . ($text !== '' ? '<p class="v3-help2">' . e($text) . '</p>' : '')
        . ($err !== '' ? '<p class="v3-alert">' . e(af_ordrar_save_fail_text($err)) . '</p>' : '');
    $retry = function_exists('flow_ellevio_fullmakt_should_resend') && flow_ellevio_fullmakt_should_resend($open) && empty($f['viewed']);
    if ($retry) {
        $html .= '<form id="v3-f-fullmakt" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="fullmakt">'
            . flow_csrf_field()
            . '<input type="hidden" name="action" value="ordrar.fullmakt_resend"><input type="hidden" name="from" value="eon"><input type="hidden" name="id" value="' . $openId . '">'
            . '<button type="submit" class="v3-btn is-sec" data-v3-sec="fullmakt" data-working="Skickar…" aria-busy="false">Skicka e-signeringen igen</button></form>';
    }
    if (function_exists('flow_ellevio_fullmakt_show_new') && flow_ellevio_fullmakt_show_new($open)) {
        $html .= flow_ellevio_fullmakt_new_form_html(af_ordrar_url(['co' => $company, 'id' => $openId]), $openId, 'eon', true);
    }
    return $html . '</div>';
}

function af_ordrar_v3_plomb_applies(array $row): bool
{
    return in_array(af_ordrar_v3_kind($row), ['sol', 'batteri', 'laddbox', 'servicejobb'], true);
}

function af_ordrar_v3_plomb_status(string $sentAt): string
{
    $sentAt = trim($sentAt);
    if ($sentAt === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($sentAt, new DateTimeZone('Europe/Stockholm'));
    } catch (Exception) {
        return 'Plombbrytning begärd';
    }
    return 'Plombbrytning begärd ' . $dt->format('d/m');
}

/** Knapp i föranmälan för sol, batteri, elbilsladdare och servicejobb. Efter skick ersätts den av status. */
function af_ordrar_v3_plomb_html(array $open, string $company, int $openId): string
{
    $sentAt = trim((string) ($open['plombbrytning_sent_at'] ?? ''));
    if ($sentAt !== '') {
        $status = af_ordrar_v3_plomb_status($sentAt);
        return '<p class="v3-plomb-status" data-v3-plomb-status>' . e($status !== '' ? $status : 'Plombbrytning begärd') . '</p>';
    }
    $closed = af_ordrar_allt_klart($open);
    $button = '<button type="submit" class="v3-btn is-sec v3-plomb-btn" data-working="Skickar…"'
        . ($closed ? ' disabled' : '')
        . '>Plombbrytning</button>';
    if ($closed) {
        return '<div class="v3-plomb">' . $button . '</div>';
    }
    $action = af_ordrar_url(['co' => $company, 'id' => $openId]);
    return '<form class="v3-plomb" method="post" action="' . e($action) . '" data-v3-form="plomb">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.plombbrytning"><input type="hidden" name="id" value="' . $openId . '">'
        . '<input type="hidden" name="plombbrytning" value="1">'
        . $button
        . '<span class="v3-help">Föranmäler plombbrytning hos nätägaren via AgentApi.</span>'
        . '<div class="v3-err" data-v3-err="plomb" role="alert" hidden></div>'
        . '</form>';
}

/** Föranmälan-kortet för elbilsladdare och servicejobb: bara plombrutan. */
function af_ordrar_v3_plomb_section(array $open, string $company, int $openId): string
{
    $sentAt = trim((string) ($open['plombbrytning_sent_at'] ?? ''));
    $sub = $sentAt !== '' ? 'Plombbrytning är begärd hos nätägaren.' : 'Föranmäl plombbrytning på mätartavlan hos nätägaren.';
    return '<section class="v3-card" id="steg-foranmalan" data-step="foranmalan">'
        . '<div class="v3-chead"><div class="v3-grow"><h2>Föranmälan</h2><div class="v3-sub">' . e($sub) . '</div></div></div>'
        . af_ordrar_v3_plomb_html($open, $company, $openId)
        . '</section>';
}

/** Följdfrågorna (samma fält som gamla Föranmälan: ordrar.batterisol). */
function af_ordrar_v3_foranmalan_fields(array $open): string
{
    $vaxel = trim((string) ($open['vaxelriktare'] ?? ''));
    $nat = flow_ordrar_status_natbolag($open);
    $aid = af_ordrar_anlaggnings_id_digits((string) ($open['anlaggnings_id'] ?? ''));
    $natChoices = [];
    foreach (flow_ordrar_natbolag_options() as $opt) {
        $natChoices[$opt] = $opt;
    }
    return '<div class="v3-fgrid">'
        . '<div class="v3-f"><label for="v3-vaxel">Växelriktare</label><input id="v3-vaxel" type="text" name="vaxelriktare" value="' . e($vaxel) . '" placeholder="Välj växelriktare" autocomplete="off" data-v3-need="vaxel"></div>'
        . '<div class="v3-f"><label for="v3-kwh">kWh</label><input id="v3-kwh" type="text" name="kwh" value="' . e((string) ($open['kwh'] ?? '')) . '" inputmode="decimal" pattern="[0-9]+([.,][0-9]+)?" title="Tal större än 0, komma eller punkt" autocomplete="off" data-v3-need="kwh"></div>'
        . '<div class="v3-f is-full" data-v3-aid-row><label for="v3-aid">Anläggnings-id</label><input id="v3-aid" type="text" name="anlaggnings_id" value="' . e($aid) . '" inputmode="numeric" spellcheck="false" autocomplete="off" data-v3-need="aid"' . ($nat === 'SEOM' ? ' required aria-required="true"' : '') . '>'
        . '<div class="v3-help" data-v3-aid-help' . ($nat === 'Ellevio' ? ' hidden' : '') . '>Står på elräkningen. 18 siffror.</div>'
        . '<div class="v3-help" data-v3-aid-ellevio' . ($nat === 'Ellevio' ? '' : ' hidden') . '>Ellevio: kunden fyller i anläggnings-id i fullmakten.</div>'
        . '<div class="v3-help" data-v3-aid-seom' . ($nat === 'SEOM' ? '' : ' hidden') . '>SEOM: anläggnings-id krävs innan blanketten skapas.</div></div>'
        . '</div>'
        . af_ordrar_v3_seg('natbolag', $natChoices, $nat, 'Nätbolag', ' data-v3-nat')
        . (trim((string) ($open['natbolag'] ?? '')) === '' && $nat !== ''
            ? '<div class="v3-help" data-v3-nat-prefill>Nätbolag är förifyllt från adressen.</div>'
            : ($nat === '' ? '<div class="v3-help">Ingen säker träff på adressen. Välj nätbolag.</div>' : ''));
}

function af_ordrar_v3_foranmalan_html(array $open, string $company, int $openId, array $step): string
{
    $state = $step['state'];
    $n = (int) $step['n'];
    if ($state === 'locked') {
        return af_ordrar_v3_shell('foranmalan', $n, 'locked', 'Föranmälan', e($step['reason']), af_ordrar_v3_plomb_html($open, $company, $openId));
    }
    $action = af_ordrar_url(['co' => $company, 'id' => $openId]);
    // ALP-bolag (Filial): föranmälan är ALP-signeringen, aldrig AgentApi-formuläret.
    if (af_ordrar_foranmalan_alp($open)
        && function_exists('flow_ext_require') && flow_ext_require('branch_alp.php') === null && function_exists('flow_branch_alp_step_parts')) {
        [$alpSub, $alpBody] = flow_branch_alp_step_parts($open, $action, $state === 'klar');
        return af_ordrar_v3_shell('foranmalan', $n, $state === 'klar' ? 'klar' : 'todo', 'Föranmälan', $alpSub, $alpBody);
    }
    $nat = flow_ordrar_status_natbolag($open);
    $ellevio = $nat === 'Ellevio';
    $seom = $nat === 'SEOM';
    $mode = af_ordrar_foranmalan_status($open);
    if ($mode === '') {
        $mode = 'A';
    }
    $missing = function_exists('flow_ordrar_agent_api_missing') ? flow_ordrar_agent_api_missing($open, 'ordrar.foranmalan') : [];
    $hidden = flow_csrf_field() . '<input type="hidden" name="action" value="ordrar.batterisol"><input type="hidden" name="id" value="' . $openId . '">';

    if ($state === 'klar') {
        $steps = is_array($open['steps'] ?? null) ? $open['steps'] : [];
        $sentAt = trim((string) ($steps['foranmald'] ?? ''));
        $short = af_ordrar_v3_foranmalan_short($open);
        $esignLink = '';
        if ($mode === 'C') {
            $line = '<b>Manuell föranmälan</b> · görs utanför appen';
        } elseif ($mode === 'B') {
            $line = '<b>Sparad som utkast</b> · inget skickat till AgentApi';
        } elseif ($ellevio && $sentAt === '') {
            $line = '<b>' . e($short) . '</b> · AgentApi gör föranmälan hos Ellevio efter signering';
            $token = trim((string) ($open['fullmakt_token'] ?? ''));
            if ($token !== '') {
                // Ordersidan laddar inte esign.php. Tomma filter så ordersidans sökning inte följer med.
                if (!function_exists('flow_esign_query') || !function_exists('flow_fullmakt_signed_public_id')) {
                    require_once __DIR__ . '/../esign.php';
                }
                $href = flow_esign_query([
                    'kort' => flow_fullmakt_signed_public_id($token),
                    'q' => '',
                    'scope' => 'alla',
                    'lage' => '',
                    'n_utkast' => 10,
                    'n_skickat' => 10,
                    'n_signerat' => 10,
                    'n_utganget' => 10,
                ]);
                $esignLink = '<p class="v3-links"><a class="v3-lnk" href="' . e($href) . '">Öppna i E-signering</a></p>';
            }
        } elseif ($seom && $sentAt === '') {
            $line = '<b>' . e($short) . '</b> · blanketten är skickad till Sam';
        } else {
            $line = '<b>Föranmälan skickad' . ($sentAt !== '' ? ' ' . e(af_ordrar_v3_date($sentAt)) : '') . '</b> · AgentApi har ärendet';
        }
        $facts = array_filter([
            $nat,
            trim((string) ($open['anlaggnings_id'] ?? '')) !== '' ? 'Anl.-id ' . af_ordrar_anlaggnings_id_digits((string) $open['anlaggnings_id']) : '',
            trim((string) ($open['kwh'] ?? '')) !== '' ? trim((string) $open['kwh']) . ' kWh' : '',
            trim((string) ($open['vaxelriktare'] ?? '')),
        ], static fn($v) => $v !== '');
        $resent = trim((string) ($open['foranmalan_resent_at'] ?? ''));
        $comment = af_ordrar_status_comment($open);
        $statusAt = trim((string) ($open['foranmalan_status_at'] ?? ''));
        $refreshUrl = af_ordrar_url(['co' => $company, 'id' => $openId]) . '#steg-foranmalan';
        $canResend = $mode === 'A' && !$ellevio && $sentAt !== '' && af_ordrar_foranmalan_can_resend($open);
        $lage = '';
        if ($mode === 'A') {
            $lage = '<p class="v3-kick v3-kick-lage">Läge hos nätbolaget</p>' . af_ordrar_v3_case_pills($open)
                . ($comment !== '' ? '<p class="v3-help2">Kommentar från AgentApi: ' . e($comment) . '</p>' : '')
                . '<div class="v3-links"><a class="v3-lnk is-plain" href="' . e($refreshUrl) . '" data-v3="status-refresh"><span class="v3-ricon">' . af_ordrar_v3_icon('refresh') . '</span> Uppdatera status</a>'
                . '<span class="v3-help is-inline">Senast från AgentApi' . ($statusAt !== '' ? ' ' . e(af_ordrar_v3_date($statusAt, false, true)) : '') . '. Hämtar läget från AgentApi.</span></div>';
        }
        $summary = '<div class="v3-summary" data-v3-summary><div class="v3-sline">' . $line . '</div>'
            . $esignLink
            . af_ordrar_v3_plomb_html($open, $company, $openId)
            . ($facts !== [] ? '<div class="v3-sfacts">' . e(implode(' · ', $facts)) . '</div>' : '')
            . ($resent !== '' ? '<div class="v3-sfacts">Skickad igen ' . e(af_ordrar_v3_date($resent, false, true)) . '</div>' : '')
            . $lage
            . ($canResend
                ? '<div class="v3-actrow"><button type="submit" form="v3-f-resend" class="v3-btn is-sec" data-v3-hold="1" data-v3-resend="1">Skicka igen</button></div><p class="v3-help">Skickas direkt när du trycker.</p>'
                : '')
            . af_ordrar_v3_fullmakt_html($open, $company, $openId, false)
            . (flow_ext_catalog_has('fullmakt_automatik') && function_exists('flow_seom_fullmakt_panel_html') ? flow_seom_fullmakt_panel_html($open, $action) : '')
            . (function_exists('flow_foranmalan_pdf_panel_html') ? flow_foranmalan_pdf_panel_html($open, $company, $openId) : '')
            . '</div>';
        $kebab = [];
        if ($canResend) {
            $case = af_ordrar_foranmalan_case_status($open);
            $kebab[] = ['resend-foranmalan', $case === 'nekad' ? 'Skicka igen…' : 'Skicka föranmälan igen…'];
        }
        $kebab[] = ['edit-foranmalan', 'Ändra följdfrågor…'];
        $resendForm = $canResend
            ? '<form id="v3-f-resend" method="post" action="' . e($action) . '" data-v3-form="foranmalan" hidden>' . flow_csrf_field()
                . '<input type="hidden" name="action" value="ordrar.foranmalan_resend"><input type="hidden" name="id" value="' . $openId . '"></form>'
            : '';
        $statusForm = $mode === 'A'
            ? '<form id="v3-f-status" method="post" action="' . e($action) . '" hidden>' . flow_csrf_field()
                . '<input type="hidden" name="action" value="ordrar.foranmalan_status_live"><input type="hidden" name="id" value="' . $openId . '"></form>'
            : '';
        // Ändra: bara spara (ingen intent=next) – skickar inget.
        $edit = '<div class="v3-editbox" data-v3-edit="foranmalan" hidden><form id="v3-f-foranmalan" method="post" action="' . e($action) . '" data-v3-form="foranmalan">' . $hidden
            . '<input type="hidden" name="foranmalan_status" value="' . e($mode) . '"><fieldset class="v3-cbody">' . af_ordrar_v3_foranmalan_fields($open) . '</fieldset></form>'
            . '<div class="v3-rowbtns v3-edit-actions"><button type="submit" form="v3-f-foranmalan" class="v3-btn is-sec" data-v3-sec="foranmalan" data-working="Sparar…">Spara</button><button type="button" class="v3-btn is-ghost" data-v3="close-edit" data-step="foranmalan">Stäng</button>'
            . '<span class="v3-help is-inline">Sparar bara uppgifterna. Inget skickas.</span></div></div>';
        $err = '<div class="v3-err" data-v3-err="foranmalan" role="alert" hidden></div>';
        return af_ordrar_v3_shell('foranmalan', $n, 'klar', 'Föranmälan', '', $summary . $edit . $resendForm . $statusForm . $err, af_ordrar_v3_kebab($kebab));
    }

    $modes = af_ordrar_foranmalan_choices();
    $sendFailed = $mode === 'A' && !$ellevio && !$seom && af_ordrar_foranmalan_send_failed($open);
    $body = '<fieldset class="v3-cbody">'
        . '<p class="v3-help2" data-v3-foran-idle>Steget är startat. Inget skickas till nätbolaget förrän du trycker på knappen. Ångra inom sex sekunder stoppar skicket.</p>'
        . af_ordrar_v3_foranmalan_fields($open)
        . af_ordrar_v3_seg('foranmalan_status', $modes, $mode, 'Föranmälan', ' data-v3-mode')
        . '<div class="v3-help" data-v3-mode-help></div>'
        . ($missing !== [] ? '<p class="v3-alert" data-v3-bm-missing>Saknas för AgentApi: ' . e(implode(', ', $missing)) . '.</p>' : '')
        . ($sendFailed
            ? '<p class="v3-alert" role="alert" data-v3-foran-fail>' . e(af_ordrar_foranmalan_send_fail_message()) . '</p>'
                . '<p class="v3-help">Status: ' . e(af_ordrar_foranmalan_unsent_status()) . '.</p>'
            : '')
        . '</fieldset>';
    $form = '<form id="v3-f-foranmalan" method="post" action="' . e($action) . '" data-v3-form="foranmalan" data-nat="' . e($nat) . '">' . $hidden . $body . '</form>';
    $label = $mode === 'B' ? 'Spara som utkast' : ($mode === 'C' ? 'Markera som manuell' : ($ellevio ? 'Skicka e-signering' : ($seom ? 'Skapa SEOM-blankett' : ($sendFailed ? 'Skicka igen' : 'Skicka föranmälan'))));
    $saveLink = '<p class="v3-under"><button type="submit" form="v3-f-foranmalan" class="v3-textlink" data-v3-sec="foranmalan" data-working="Sparar…"' . ($mode === 'A' ? '' : ' hidden') . '>Spara utan att skicka</button></p>';
    $actions = af_ordrar_v3_actions(
        'foranmalan',
        $label,
        'Skickar…',
        $ellevio ? 'AgentApi skickar e-signeringen till kunden. Föranmälan görs när den är signerad.' : ($seom ? 'Blanketten skapas ur ordern men mejlas inte automatiskt. Kunden får den inte automatiskt.' : 'Föranmälan skickas till AgentApi som anmäler hos nätbolaget.'),
        'v3-f-foranmalan',
        '',
        '',
        'next',
        false,
        $saveLink,
        $mode === 'A'
    );
    $seomPanel = flow_ext_catalog_has('fullmakt_automatik') && function_exists('flow_seom_fullmakt_panel_html') ? flow_seom_fullmakt_panel_html($open, $action) : '';
    $foranPdf = function_exists('flow_foranmalan_pdf_panel_html') ? flow_foranmalan_pdf_panel_html($open, $company, $openId) : '';
    return af_ordrar_v3_shell('foranmalan', $n, 'todo', 'Föranmälan', 'Följdfrågorna är redo. Inget skickas till nätbolaget förrän du trycker på knappen. Ångra inom sex sekunder stoppar skicket.', $form . af_ordrar_v3_plomb_html($open, $company, $openId) . af_ordrar_v3_fullmakt_html($open, $company, $openId, false) . $seomPanel . $foranPdf . $actions);
}

/** Datumväljare som Boka och Bekräfta använder. Luckan blir första lediga tid den dagen eller senare. */
function af_ordrar_v3_install_date_html(array $open, ?FlowStore $store, string $id, string $formId = '', ?array $slot = null): string
{
    $ymd = af_ordrar_suggest_install_ymd($open, $store);
    $clock = function_exists('af_ordrar_install_clock') ? af_ordrar_install_clock((string) ($open['install_time'] ?? '')) : '';
    $formAttr = $formId !== '' ? ' form="' . e($formId) . '"' : '';
    $hidden = '';
    if ($slot !== null && trim((string) ($slot['starts_at'] ?? '')) !== '') {
        // Förslagets lucka: datum och klockslag förifylls med den. Postas tillbaka så servern ser om något ändrats.
        $ymd = af_ordrar_ymd((string) $slot['starts_at']);
        $clock = af_ordrar_install_clock(substr((string) $slot['starts_at'], 11, 5));
        $hidden = '<input type="hidden" name="proposal_starts"' . $formAttr . ' value="' . e((string) $slot['starts_at']) . '">'
            . '<input type="hidden" name="proposal_ends"' . $formAttr . ' value="' . e((string) ($slot['ends_at'] ?? '')) . '">';
    }
    return $hidden . '<div class="v3-fgrid"><div class="v3-f"><label for="' . e($id) . '">Installation</label>'
        . '<input id="' . e($id) . '" type="date" name="install_date"' . $formAttr . ' value="' . e($ymd) . '"></div>'
        . '<div class="v3-f"><label for="' . e($id) . '-tid">Klockslag</label>'
        . '<input id="' . e($id) . '-tid" type="time" name="install_time"' . $formAttr . ' value="' . e($clock) . '">'
        . '<div class="v3-help">Klockslaget väljer förmiddag eller eftermiddag. Batteri bokas som heldag 07–16. Tomt klockslag tar förmiddagen först.</div>'
        . '<div class="v3-help">' . e(af_ordrar_book_lead_help((string) ($open['kind'] ?? ''))) . '</div></div></div>';
}

function af_ordrar_v3_boka_html(array $open, string $company, int $openId, array $step, ?FlowStore $store): string
{
    $n = (int) $step['n'];
    $slotHtml = $store instanceof FlowStore ? af_ordrar_proposed_slot_html($store, $open, 'v3-help2') : '';
    $form = '<form id="v3-f-boka" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="boka">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.boka"><input type="hidden" name="id" value="' . $openId . '">'
        . '<fieldset class="v3-cbody">' . $slotHtml
        . af_ordrar_v3_install_date_html($open, $store, 'v3-install')
        . '</fieldset></form>';
    $actions = af_ordrar_v3_actions('boka', 'Boka', 'Bokar…', 'Bokar första lediga tiden på eller efter valt datum.', 'v3-f-boka', 'ordrar.boka');
    return af_ordrar_v3_shell('boka', $n, 'todo', 'Boka', 'Ingen tid är bokad. Föreslagen tid visas ovanför datumet.', $form . $actions);
}

/** Varning när fält, kalkyl och inköpslista inte säger samma sak om växelriktare och batteriantal. Beräknas vid visning, skriver inget. */
function af_ordrar_v3_sigen_warn_html(array $open): string
{
    if (!function_exists('flow_sigen_inkop_consistency')) {
        return '';
    }
    $h = '';
    foreach (flow_sigen_inkop_consistency($open)['issues'] as $issue) {
        $h .= '<p class="v3-alert" role="alert" data-v3-sigen-mismatch="' . e($issue['code']) . '">' . e($issue['text']) . '</p>';
    }
    $ch = is_array($open['inkop_sigen_change'] ?? null) ? $open['inkop_sigen_change'] : [];
    if ($ch !== [] && trim((string) ($ch['to'] ?? '')) !== '') {
        $h .= '<p class="v3-help" data-v3-sigen-change>Inköpslistan uppdaterades från kalkylen: '
            . e((string) ($ch['from'] ?? '')) . ' ersatt med ' . e((string) $ch['to'])
            . (trim((string) ($ch['at'] ?? '')) !== '' ? ' (' . e((string) $ch['at']) . ')' : '')
            . (trim((string) ($ch['by'] ?? '')) !== '' ? ' av ' . e((string) $ch['by']) : '') . '.'
            . (is_array($ch['kept'] ?? null) && $ch['kept'] !== [] ? ' Lämnades kvar (kontrollera): ' . e(implode(', ', array_map('strval', $ch['kept']))) . '.' : '')
            . '</p>';
    }
    return $h;
}

/** En inköpsrad räknas om den har artikelnr, namn eller antal över 0 (mallens tomma rader har antal 0). */
function af_ordrar_v3_ink_row_has(array $line): bool
{
    if (trim((string) ($line['sku'] ?? $line['artikelnummer'] ?? '')) !== '' || trim((string) ($line['title'] ?? $line['artikelnamn'] ?? '')) !== '') {
        return true;
    }
    $qty = str_replace(',', '.', trim((string) ($line['qty'] ?? $line['antal'] ?? '')));
    return is_numeric($qty) && (float) $qty > 0;
}

/** Inköpslistan (samma fält och mall-JS som gamla vyn: ordrar.orderrader + ordrar-mall). Sparas automatiskt. */
function af_ordrar_v3_inkop_html(array $open, string $company, int $openId, bool $readonly): string
{
    $kind = af_ordrar_ui_kind($open['kind'] ?? '');
    $lines = af_ordrar_inkop_pad(is_array($open['inkop_lines'] ?? null) ? $open['inkop_lines'] : []);
    if ($readonly) {
        $used = array_values(array_filter($lines, static fn(array $l): bool => af_ordrar_v3_ink_row_has($l)));
        if ($used === []) {
            return '';
        }
        $tbl = '<table class="v3-tbl is-ro"><thead><tr><th>Artikelnr</th><th>Artikelnamn</th><th class="is-num">Antal</th></tr></thead><tbody>';
        $ml = '<div class="v3-mlist">';
        foreach ($used as $l) {
            $tbl .= '<tr><td>' . e((string) $l['sku']) . '</td><td>' . e((string) $l['title']) . '</td><td class="is-num">' . e(af_ordrar_inkop_qty_input($l['qty'] ?? '')) . '</td></tr>';
            $ml .= '<div class="v3-li"><span class="v3-mn">' . e((string) ($l['title'] !== '' ? $l['title'] : $l['sku'])) . '<small>' . e((string) $l['sku']) . '</small></span><span class="v3-ma">' . e(af_ordrar_inkop_qty_input($l['qty'] ?? '')) . ' st</span></div>';
        }
        return '<details class="v3-sub-d" data-sub="inkop_ro"><summary><span class="v3-chev">▶</span><span class="v3-t">Inköpslista</span><span class="v3-s">' . count($used) . ' rader</span></summary><div class="v3-subbody">' . $tbl . '</tbody></table>' . $ml . '</div></div></details>';
    }
    $mallar = function_exists('flow_inkop_list') ? flow_inkop_list() : [];
    $mallKind = $kind === 'sol' ? 'sol' : 'batteri';
    $mallProducts = af_ordrar_v3_products();
    $used = count(array_filter($lines, static fn(array $l): bool => af_ordrar_v3_ink_row_has($l)));
    $h = '<form id="v3-f-inkop" class="v3-inkop" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-autosave>'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.orderrader"><input type="hidden" name="id" value="' . $openId . '">'
        . '<div class="ordrar-mall v3-mall" data-js="ordrar-mall" data-action="' . e(flow_url('index.php')) . '" data-rows-start="' . (int) af_ordrar_inkop_start_rows() . '" data-rows-step="' . (int) af_ordrar_inkop_more_rows() . '" data-rows-max="' . (int) af_ordrar_inkop_max_rows() . '" data-mallar="' . e((string) json_encode($mallar, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">'
        . '<div class="v3-mallrow"><div class="inkop-kind ordrar-mall-kind v3-seg" role="group" aria-label="Mallens produkt">'
        . (isset($mallProducts['batteri']) ? '<button type="button" class="chip v3-chip' . ($mallKind === 'batteri' ? ' is-on' : '') . '" data-kind="batteri">' . e($mallProducts['batteri']) . '</button>' : '')
        . (isset($mallProducts['sol']) ? '<button type="button" class="chip v3-chip' . ($mallKind === 'sol' ? ' is-on' : '') . '" data-kind="sol">' . e($mallProducts['sol']) . '</button>' : '') . '</div>'
        . '<label class="v3-mallpick"><span class="v3-sr">Mall</span><select class="ordrar-mall-pick" data-js="ordrar-mall-pick" aria-label="Mall"><option value="">Välj mall…</option>';
    foreach ($mallar as $mall) {
        if (!is_array($mall)) {
            continue;
        }
        $h .= '<option value="' . e((string) ($mall['id'] ?? '')) . '">' . e((string) ($mall['name'] ?? '')) . '</option>';
    }
    $h .= '</select></label></div>'
        . '<div class="v3-inkhead" aria-hidden="true"><span>Artikelnr</span><span>Artikelnamn</span><span class="is-num">Antal</span></div>'
        . '<div class="ordrar-lines v3-lines">';
    foreach ($lines as $l) {
        $h .= '<div class="ordrar-line">'
            . '<input type="text" name="line_sku[]" value="' . e((string) $l['sku']) . '" placeholder="Artikelnummer" autocomplete="off" aria-label="Artikelnummer">'
            . '<input type="text" name="line_title[]" value="' . e((string) $l['title']) . '" placeholder="Artikelnamn" autocomplete="off" aria-label="Artikelnamn">'
            . '<input type="number" name="line_qty[]" value="' . e(af_ordrar_inkop_qty_input($l['qty'] ?? '')) . '" placeholder="Antal" min="0" step="1" inputmode="numeric" aria-label="Antal">'
            . '</div>';
    }
    $h .= '</div>'
        . '<div class="v3-mlines" data-v3-mlines aria-label="Inköpslista"></div>'
        . '<div class="v3-rowbtns"><button type="button" class="v3-btn is-sec" data-js="ordrar-lines-more"' . (count($lines) >= af_ordrar_inkop_max_rows() ? ' hidden' : '') . '>Lägg till 5 rader</button>'
        . '<span class="v3-mallsave"><input class="ordrar-mall-name" data-js="ordrar-mall-name" type="text" maxlength="80" placeholder="Namn på mall" autocomplete="off" aria-label="Namn på mall"><button type="button" class="v3-btn is-sec" data-js="ordrar-mall-save">Spara som mall</button></span>'
        . '<p class="v3-autosave" data-v3-autosave-status role="status">' . ($used > 0 ? 'Sparad.' : 'Sparas automatiskt.') . '</p></div>'
        . '<p class="v3-help" data-js="ordrar-mall-status" role="status"></p>'
        . '</div>'
        . '</form>';
    return '<details class="v3-sub-d" data-sub="inkop" open><summary><span class="v3-chev">▶</span><span class="v3-t">Inköpslista</span><span class="v3-s" data-v3-inkop-sum>' . ($used > 0 ? $used . ($used === 1 ? ' rad' : ' rader') : 'Tom') . ' · sparas automatiskt</span></summary><div class="v3-subbody">' . $h . '</div></details>';
}

function af_ordrar_v3_bestall_html(array $open, string $company, int $openId, array $step, ?FlowStore $store): string
{
    $state = $step['state'];
    $n = (int) $step['n'];
    if ($state === 'locked') {
        return af_ordrar_v3_shell('bestall', $n, 'locked', 'Beställ', e($step['reason']), '');
    }
    $kind = af_ordrar_ui_kind($open['kind'] ?? '');
    $solkoll = $kind === 'sol' ? af_ordrar_v3_solkoll_html($open, $company, $openId) : '';
    if ($state === 'klar') {
        $when = af_ordrar_v3_bestall_when($open);
        $delivery = af_ordrar_actual_delivery($open);
        if ($delivery === '') {
            $delivery = af_ordrar_onskad_leverans($open, $store);
        }
        $nos = af_ordrar_v3_shop_numbers($open);
        $cost = af_ordrar_v3_bestall_kostnad($open);
        $kv = static fn(string $k, string $v): string => '<div class="v3-drow"><span>' . e($k) . '</span><b>' . e($v !== '' ? $v : '–') . '</b></div>';
        $summary = '<div class="v3-summary" data-v3-summary><div class="v3-sumgrid">'
            . $kv('Orderdatum', $when !== '' ? af_ordrar_v3_date($when, true) : '')
            . $kv('Leveransdatum', $delivery !== '' ? af_ordrar_v3_date($delivery, true) : '')
            . $kv('Ordernummer', implode(' · ', $nos))
            . $kv('Kostnad', $cost > 0 ? af_ordrar_v3_kr($cost) : '')
            . '</div></div>';
        return af_ordrar_v3_shell('bestall', $n, 'klar', 'Beställ', '', $summary . af_ordrar_v3_inkop_html($open, $company, $openId, true) . $solkoll);
    }
    $mode = af_ordrar_bestallning_status($open);
    if ($mode === '') {
        $mode = 'A';
    }
    $proposal = $store instanceof FlowStore ? af_ordrar_install_proposal($store, $open) : null;
    $form = '<form id="v3-f-bestall" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="bestall">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.bestall_steg"><input type="hidden" name="id" value="' . $openId . '">'
        . '<fieldset class="v3-cbody v3-bestall-f">'
        . af_ordrar_proposal_block_html($proposal)
        . af_ordrar_v3_seg('bestallning_status', af_ordrar_bestallning_choices(), $mode, 'Beställning', ' data-v3-bmode')
        . '</fieldset></form>';
    $label = $mode === 'B' ? 'Skicka utkast till AgentApi' : ($mode === 'C' ? 'Markera som beställd' : 'Beställ');
    $actions = af_ordrar_v3_actions(
        'bestall',
        $label,
        'Beställer…',
        'AgentApi lägger ordern hos Aprilice/Lightleap med raderna ovan. Installationen bokas med tiden ovan när du beställer. Utkast bokar inte.',
        'v3-f-bestall',
        '',
        '',
        'next'
    );
    return af_ordrar_v3_shell('bestall', $n, 'todo', 'Beställ', 'Inköpslistan sparas automatiskt. Steget blir klart först när beställningen är lagd.', af_ordrar_v3_inkop_html($open, $company, $openId, false) . $solkoll . $form . $actions);
}

/**
 * Sökande i orderns batterikalkyl. Finns ägare används det antalet (grön teknik
 * per person). Sparad kalkyl.sokande får inte ligga kvar på 2 när det bara finns en.
 */
function af_ordrar_v3_battery_sokande(array $open): int
{
    $owners = function_exists('af_ordrar_people_list')
        ? af_ordrar_people_list($open['owners'] ?? [])
        : [];
    if ($owners !== [] && function_exists('flow_offert_sokande_from_purchase')) {
        return max(1, flow_offert_sokande_from_purchase($open));
    }
    $input = function_exists('flow_offert_input_from_purchase')
        ? flow_offert_input_from_purchase($open, 'batteri')
        : [];

    return max(1, (int) round((float) ($input['sokande'] ?? 1)));
}

/**
 * Batteri-kalkyl: först typ (NEO, TP2, EC), sedan storlek för den typen.
 * Antal batterier är samma stegare som övriga Kalkylen. Batteri, bottenplatta
 * och TP2-tillägg läggs till från kunder/flow/sigen_priser.php.
 */
function af_ordrar_v3_sigen_kalkyl_html(array $open): string
{
    if (!function_exists('flow_sigen_catalog') || !function_exists('flow_offert_input_from_purchase')) {
        return '';
    }
    $input = flow_offert_input_from_purchase($open, 'batteri');
    $kalkyl = is_array($open['kalkyl'] ?? null) ? $open['kalkyl'] : [];
    $selectedType = strtolower(trim((string) ($kalkyl['sigen_typ'] ?? '')));
    $selectedKw = flow_sigen_kw_key((string) ($kalkyl['sigen_kw'] ?? ''));
    if (!in_array($selectedKw, flow_sigen_sizes($selectedType), true)) {
        $selectedKw = '';
    }
    $selectedSaved = in_array($selectedType, flow_sigen_types(), true);
    if (!$selectedSaved) {
        $system = function_exists('flow_offert_order_system') ? flow_offert_order_system($kalkyl, $open) : ['sigen_typ' => 'neo', 'sigen_kw' => '12.0'];
        $selectedType = $system['sigen_typ'];
        $selectedKw = flow_sigen_kw_key((string) $system['sigen_kw']);
    }
    $savedQty = $selectedSaved ? (int) round((float) str_replace(',', '.', (string) ($kalkyl['b3'] ?? 0))) : 0;
    $seenModules = function_exists('af_ordrar_battery_modules') ? af_ordrar_battery_modules($open) : 0.0;
    // Sparat antal i kalkylen först, så att ett sparande där ingen rört kalkylen inte ser ut som en ändring.
    $qty = $selectedSaved
        ? max(0, $savedQty)
        : ($seenModules > 0 ? max(0, (int) round($seenModules)) : max(0, (int) round((float) ($input['b3'] ?? 0))));
    $sokande = af_ordrar_v3_battery_sokande($open);
    $choice = $selectedType !== '' ? flow_sigen_resolve($selectedType, $selectedKw, $qty) : null;
    $sum = $choice === null
        ? 'Välj typ'
        : flow_sigen_summary_label($open + ['kalkyl' => $kalkyl + ['b3' => $qty, 'sigen_typ' => $selectedType, 'sigen_kw' => $selectedKw]]);
    $catalog = flow_sigen_client_catalog();
    $json = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $neoSpec = function_exists('flow_offert_neo_battery_price_spec')
        ? json_encode(flow_offert_neo_battery_price_spec(), JSON_UNESCAPED_UNICODE)
        : '{}';
    $laddOn = flow_offert_num($kalkyl['laddare'] ?? 0) > 0;
    $h = '<details class="v3-sub-d v3-sigen" data-sub="sigen" data-sigen="' . e($json !== false ? $json : '{}') . '" data-neo-kundpris="' . e($neoSpec !== false ? $neoSpec : '{}') . '" open>'
        . '<summary><span class="v3-chev">▶</span><span class="v3-t">Kalkyl</span><span class="v3-s" data-v3-sigen-sum>' . e($sum) . '</span></summary>'
        . '<div class="v3-subbody">'
        . '<input type="hidden" name="kalkyl_present" value="1">'
        . '<input type="hidden" name="sokande" value="' . $sokande . '">'
        . '<span class="v3-lbl" id="v3-sigen-typ">1. Typ</span><div class="v3-seg" role="radiogroup" aria-labelledby="v3-sigen-typ" data-sigen-types>';
    foreach (flow_sigen_catalog() as $type => $row) {
        $on = $selectedType === $type;
        $label = (string) ($row['label'] ?? $type);
        $h .= '<label class="v3-seg-opt' . ($on ? ' is-on' : '') . '"><input type="radio" name="sigen_typ" value="' . e($type) . '"' . ($on ? ' checked' : '') . '><span>' . e($label) . '</span></label>';
    }
    $h .= '</div>';
    $step2Hidden = $selectedType === '' ? ' hidden' : '';
    $h .= '<div data-sigen-step2' . $step2Hidden . '><span class="v3-lbl" id="v3-sigen-kw">2. Växelriktare</span><div class="v3-seg" role="radiogroup" aria-labelledby="v3-sigen-kw" data-sigen-sizes>';
    foreach (flow_sigen_catalog() as $type => $row) {
        foreach (is_array($row['sizes'] ?? null) ? $row['sizes'] : [] as $kw => $size) {
            if (!is_array($size)) {
                continue;
            }
            $on = $selectedType === $type && $selectedKw === (string) $kw;
            $show = $selectedType === $type;
            $h .= '<label class="v3-seg-opt' . ($on ? ' is-on' : '') . '" data-sigen-type="' . e($type) . '"' . ($show ? '' : ' hidden') . '>'
                . '<input type="radio" name="sigen_kw" value="' . e((string) $kw) . '"' . ($on ? ' checked' : '') . ($show ? '' : ' disabled') . '>'
                . '<span>' . e((string) $kw) . ' kW</span></label>';
        }
    }
    $h .= '</div></div>';
    $h .= '<label class="offert-field offert-mini"><span>Batterimoduler</span><span class="offert-step">'
        . '<button type="button" data-js="sigen-step" data-delta="-1" aria-label="Minska batterimoduler">−</button>'
        . '<input type="text" inputmode="numeric" name="b3" data-sigen-qty value="' . e(flow_offert_int((float) $qty)) . '">'
        . '<button type="button" data-js="sigen-step" data-delta="1" aria-label="Öka batterimoduler">+</button>'
        . '</span></label>';
    $note = 'Välj typ så läggs batteri och bottenplatta till.';
    if ($choice !== null) {
        $note = flow_sigen_included_text($choice);
    }
    $schablonLine = '';
    if (function_exists('flow_offert_schablon_kronor') && function_exists('af_ordrar_battery_calc')) {
        $forSchablon = $open;
        $schablonKalkyl = is_array($forSchablon['kalkyl'] ?? null) ? $forSchablon['kalkyl'] : [];
        $schablonKalkyl['sokande'] = $sokande;
        $forSchablon['kalkyl'] = $schablonKalkyl;
        $batteryCalc = af_ordrar_battery_calc($forSchablon);
        if ($batteryCalc === [] && function_exists('flow_offert_calc') && function_exists('flow_offert_input_from_purchase')) {
            $batteryCalc = flow_offert_calc(flow_offert_input_from_purchase($forSchablon, 'batteri'));
        }
        $schablon = $batteryCalc === [] ? 0 : flow_offert_schablon_kronor($batteryCalc, 'batteri');
        $schablonLine = '<p class="v3-help" data-out="h29"><span>Schablon</span> <b>' . e(flow_offert_money((float) $schablon)) . '</b></p>';
    }
    $laddRuta = isset(af_purchase_product_labels()['laddbox'])
        ? '<label class="v3-check"><input type="checkbox" name="laddare" value="1"' . ($laddOn ? ' checked' : '') . '> Elbilsladdare</label>'
        : '';
    $h .= $laddRuta
        . '<p class="v3-help" data-sigen-ingår>' . e($note) . '</p>'
        . $schablonLine
        . '</div></details>';
    return $h;
}

/** Kalkylen för sol i Bekräfta (samma fält och räkning som Kalkyl-sidan, flow_offert_*). Pris följer Att betala tills det ändras. */
function af_ordrar_v3_kalkyl_html(array $open): string
{
    if (!function_exists('af_ordrar_kalkyl_html') || !function_exists('flow_offert_calc')) {
        return '';
    }
    $calc = flow_offert_calc(flow_offert_kalkyl_input($open, 'sol'));
    $b14 = (int) round((float) ($calc['b14'] ?? 0));
    $b3 = (int) round((float) ($calc['b3'] ?? 0));
    $sok = max(1, (int) round((float) ($calc['sokande'] ?? 1)));
    $sum = $b14 . ' paneler · ' . $b3 . ' batterimoduler · ' . $sok . ' sökande'
        . (!empty($calc['b15']) ? ' · 12 kW TP2' : '')
        . (!empty($calc['laddare']) ? ' · elbilsladdare' : '')
        . ' · Att betala <span data-out="i14">' . e(flow_offert_money((float) ($calc['i14'] ?? 0))) . '</span>';
    return '<details class="v3-sub-d v3-kalkyl" data-sub="kalkyl"><summary><span class="v3-chev">▶</span><span class="v3-t">Kalkyl</span><span class="v3-s" data-v3-kalk-sum>' . $sum . '</span></summary><div class="v3-subbody">'
        . af_ordrar_kalkyl_html($open)
        . '<p class="v3-help">Kalkylens rader styr Fortnox-raderna och ansökan om grön teknik. Pris följer Att betala tills du ändrar det själv.</p>'
        . '</div></details>';
}

/** Solkoll (bara sol): status och resultat. Beställ skapar/kopplar; knappen ordrar.solkoll gör samma sak igen. */
function af_ordrar_v3_solkoll_html(array $open, string $company, int $openId): string
{
    if (!function_exists('flow_solkoll_applies') || !flow_solkoll_applies($open)) {
        return '';
    }
    $id = trim((string) ($open['solkoll_facility_id'] ?? ''));
    $info = flow_solkoll_status_for_row($open);
    $url = $id !== '' ? flow_solkoll_facility_url($id) : '';
    $added = array_values(array_filter(array_map('strval', is_array($open['solkoll_added'] ?? null) ? $open['solkoll_added'] : [])));
    $unmatched = array_values(array_filter(is_array($open['solkoll_unmatched'] ?? null) ? $open['solkoll_unmatched'] : [], 'is_array'));
    $differs = array_values(array_filter(array_map('strval', is_array($open['solkoll_differs'] ?? null) ? $open['solkoll_differs'] : [])));
    $fixed = array_values(array_filter(array_map('strval', is_array($open['solkoll_fixed'] ?? null) ? $open['solkoll_fixed'] : [])));
    $dupes = (int) ($open['solkoll_duplicates'] ?? 0);
    $err = trim((string) ($open['solkoll_error'] ?? ''));

    if ($id === '') {
        $sum = 'Inte skapad';
        $h = '<p class="v3-help2 is-first">Skapar anläggningen i Solkoll, eller kopplar den som redan finns på adressen, och lägger till paneler, montage och växelriktare från orderraderna. Går att köra igen.</p>';
    } else {
        $sum = e($info['label'] !== '' ? $info['label'] : 'Kopplad');
        $h = '<p class="v3-help2 is-first">' . $sum
            . ($url !== '' ? ' · <a class="v3-lnk" href="' . e($url) . '" target="_blank" rel="noopener">Öppna i Solkoll ' . af_ordrar_v3_icon('ext') . '</a>' : '') . '</p>';
    }
    if ($unmatched !== []) {
        $sum .= ' · <span class="v3-warnmark">' . count($unmatched) . ' lades inte till</span>';
    }
    $res = '';
    if ($added !== []) {
        $res .= '<p><b>Tillagt:</b> ' . e(implode(' · ', $added)) . '</p>';
    }
    if ($fixed !== []) {
        $res .= '<p><b>Rättat efter ordern:</b> ' . e(implode(' ', $fixed)) . '</p>';
    }
    if ($unmatched !== []) {
        $res .= '<p class="v3-alert">Lades inte till i Solkoll:</p><ul>';
        foreach ($unmatched as $miss) {
            $title = trim((string) ($miss['title'] ?? ''));
            $res .= '<li>' . e(trim((string) ($miss['what'] ?? '')) . ($title !== '' ? ' «' . $title . '»' : '') . ': ' . trim((string) ($miss['reason'] ?? ''))) . '</li>';
        }
        $res .= '</ul>';
    }
    if ($differs !== []) {
        $res .= '<p><b>Skiljer sig (ändras inte automatiskt):</b> ' . e(implode(' ', $differs)) . '</p>';
    }
    if ($dupes > 0) {
        $res .= '<p class="v3-alert">Solkoll har ' . ($dupes + 1) . ' anläggningar på adressen. Kopplad till den med mest data.</p>';
    }
    if ($res !== '') {
        $h .= '<div class="v3-skres">' . $res . '</div>';
    }
    $label = $id !== '' ? 'Uppdatera Solkoll' : 'Skapa i Solkoll';
    $h .= '<form id="v3-f-solkoll" method="post" action="' . e(af_ordrar_url(['co' => $company, 'id' => $openId])) . '" data-v3-form="solkoll">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="ordrar.solkoll"><input type="hidden" name="id" value="' . $openId . '">'
        . '<div class="v3-rowbtns"><button type="submit" class="v3-btn is-sec" data-working="Kör Solkoll…">' . e($label) . '</button></div></form>'
        . '<div class="v3-err" data-v3-err="solkoll" role="alert"' . ($err !== '' ? '' : ' hidden') . '>' . ($err !== '' ? e(af_ordrar_save_fail_text($err)) : '') . '</div>';
    return '<details class="v3-sub-d" data-sub="solkoll"' . ($err !== '' || $unmatched !== [] ? ' open' : '') . '><summary><span class="v3-chev">▶</span><span class="v3-t">Solkoll</span><span class="v3-s">' . $sum . '</span></summary><div class="v3-subbody">' . $h . '</div></details>';
}

function af_ordrar_v3_activity_html(array $activity): string
{
    $html = '<section class="v3-card is-plain" id="steg-aktivitet" data-step="aktivitet"><div class="v3-chead"><span class="v3-ic is-tag">' . af_ordrar_v3_icon('list') . '</span><div class="v3-grow"><h2>Aktivitet</h2></div></div>';
    if ($activity === []) {
        return $html . '<p class="v3-help2">Inga händelser än.</p></section>';
    }
    $html .= '<ul class="v3-act">';
    foreach ($activity as $item) {
        $html .= '<li><span>' . e(af_ordrar_activity_when((string) ($item['at'] ?? ''))) . '</span><div>' . e((string) ($item['text'] ?? '')) . '</div></li>';
    }
    return $html . '</ul></section>';
}

/** Upplysning när produkten inte har ny vy än. Ingen länk: det finns inget val att byta till. */
function af_ordrar_v3_fallback_note(int $openId, string $company): string
{
    return '<p class="ordrar-help ordrar-v3-note" role="status">Nya vyn finns inte för den här produkten än. Den visas i den vanliga vyn.</p>';
}

/**
 * Stegen som räknas i «x av N»: Bekräfta, Föranmälan, Beställ, Fakturering
 * (4 för sol och batteri, 2 för elbilsladdare). Boka och Stäng räknas inte.
 */
function af_ordrar_v3_counted_ids(): array
{
    return ['bekrafta', 'foranmalan', 'bestall', 'faktura'];
}

/**
 * Ordens läge för listan OCH v3-huvudet – en källa: af_ordrar_v3_steps.
 *
 * @return array{steps:list<array>,all:list<array>,done:int,total:int,next:?array,current:?array,closed:bool,label:string}
 */
function af_ordrar_v3_progress(array $row, ?FlowStore $store = null, ?array $steps = null): array
{
    $steps ??= af_ordrar_v3_steps($row, $store);
    $ids = af_ordrar_v3_counted_ids();
    $counted = array_values(array_filter($steps, static fn(array $s): bool => in_array($s['id'], $ids, true)));
    $closed = af_ordrar_v3_step_state($steps, 'stang') === 'klar';
    $done = $closed
        ? count($counted)
        : count(array_filter($counted, static fn(array $s): bool => $s['state'] === 'klar'));
    $next = null;
    if (!$closed) {
        foreach ($steps as $s) {
            if ($s['state'] === 'todo') {
                $next = $s;
                break;
            }
        }
    }
    $current = null;
    if (!$closed) {
        foreach ($counted as $s) {
            if ($s['state'] !== 'klar') {
                $current = $s;
                break;
            }
        }
    }
    if ($closed) {
        $label = 'Klart';
    } elseif ($current !== null) {
        $label = (string) $current['title'];
    } else {
        $label = 'Stäng ärendet';
    }
    return [
        'steps' => $counted,
        'all' => $steps,
        'done' => $done,
        'total' => count($counted),
        'next' => $next,
        'current' => $current,
        'closed' => $closed,
        'label' => $label,
    ];
}

/**
 * Nästa åtgärd som verb (samma ord som knappen i v3). wait=true när ordern väntar
 * på kund, bot eller annan part – visas som grå text.
 *
 * @return array{text:string,wait:bool,key:string}
 */
function af_ordrar_v3_next_action(array $row, ?FlowStore $store = null, ?array $progress = null): array
{
    $progress ??= af_ordrar_v3_progress($row, $store);
    if ($progress['closed']) {
        return ['text' => '', 'wait' => false, 'key' => 'klart'];
    }
    $long = af_ordrar_v3_long($row);
    if ($long && af_ordrar_v3_step_state($progress['all'], 'foranmalan') === 'klar'
        && af_ordrar_foranmalan_case_status($row) === 'nekad') {
        return ['text' => 'Skicka föranmälan igen', 'wait' => false, 'key' => 'foranmalan'];
    }
    $next = $progress['next'];
    if ($next === null) {
        return ['text' => '', 'wait' => false, 'key' => ''];
    }
    $id = (string) $next['id'];
    switch ($id) {
        case 'bekrafta':
            if (af_ordrar_v3_bekraftad($row, $store)) {
                return ['text' => 'Skapa Fortnox-order', 'wait' => false, 'key' => $id];
            }
            if ($long && af_ordrar_needs_reply($row)) {
                return ['text' => 'Väntar på kunden', 'wait' => true, 'key' => $id];
            }
            if (af_ordrar_books_at_bestall($row)) {
                return ['text' => 'Skapa order', 'wait' => false, 'key' => $id];
            }
            return ['text' => 'Skapa order och boka', 'wait' => false, 'key' => $id];
        case 'foranmalan':
            if (af_ordrar_foranmalan_alp($row)) {
                // ALP-bolag: nästa steg är ALP-utskicket. Är kundutskicket avstängt väntar det på Jonathans godkännande.
                $alpOn = function_exists('flow_ext_require') && flow_ext_require('branch_alp.php') === null
                    && function_exists('flow_branch_alp_customer_send_enabled') && flow_branch_alp_customer_send_enabled();
                return ['text' => $alpOn ? 'Skicka ALP' : 'Väntar på godkännande av ALP-utskick', 'wait' => !$alpOn, 'key' => $id];
            }
            if (function_exists('af_ordrar_foranmalan_send_failed') && af_ordrar_foranmalan_send_failed($row)) {
                return ['text' => 'Skicka igen', 'wait' => false, 'key' => $id];
            }
            return ['text' => 'Skicka föranmälan', 'wait' => false, 'key' => $id];
        case 'boka':
            return ['text' => 'Boka', 'wait' => false, 'key' => $id];
        case 'bestall':
            return ['text' => 'Beställ', 'wait' => false, 'key' => $id];
        case 'faktura':
            return ['text' => 'Skapa faktura', 'wait' => false, 'key' => $id];
        case 'stang':
            if ($long && !af_ordrar_fardiganmalan_klar($row)) {
                return ['text' => 'Väntar på nätägaren', 'wait' => true, 'key' => $id];
            }
            if (af_ordrar_ui_kind($row['kind'] ?? '') === 'sol' && !af_ordrar_solkoll_dokumentation_klar($row)) {
                return ['text' => 'Väntar på Solkoll', 'wait' => true, 'key' => $id];
            }
            return ['text' => 'Stäng ärendet', 'wait' => false, 'key' => $id];
    }
    return ['text' => '', 'wait' => false, 'key' => $id];
}

/**
 * Slutfas: alla räknade steg är klara och det enda som återstår är att vänta
 * på nätägaren, eller så är fakturering det enda räknade steg som inte är klart.
 * Stängda ärenden, «Väntar på Solkoll» och «Stäng ärendet» stannar utanför.
 */
function af_ordrar_is_slutfas(array $row, ?FlowStore $store = null): bool
{
    if (function_exists('af_ordrar_allt_klart') && af_ordrar_allt_klart($row)) {
        return false;
    }
    $progress = af_ordrar_v3_progress($row, $store);
    if (!empty($progress['closed'])) {
        return false;
    }
    $next = af_ordrar_v3_next_action($row, $store, $progress);
    $text = (string) ($next['text'] ?? '');
    if ($text === 'Väntar på nätägaren') {
        return (int) $progress['total'] > 0 && (int) $progress['done'] === (int) $progress['total'];
    }
    if ($text === 'Skapa faktura' && (string) ($next['key'] ?? '') === 'faktura') {
        $open = [];
        foreach ($progress['steps'] as $step) {
            if (!is_array($step) || ($step['state'] ?? '') === 'klar') {
                continue;
            }
            $open[] = (string) ($step['id'] ?? '');
        }
        return count($open) === 1 && $open[0] === 'faktura';
    }
    return false;
}

/** Datumet «4 nov» (år när det inte är i år). */
function af_ordrar_lista_date(string $raw): string
{
    $day = af_ordrar_day($raw);
    if (!$day instanceof DateTimeImmutable) {
        return '';
    }
    if (!isset($GLOBALS['_FLOW_ORDRAR_YEAR']) || !is_string($GLOBALS['_FLOW_ORDRAR_YEAR'])) {
        $GLOBALS['_FLOW_ORDRAR_YEAR'] = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y');
    }
    $thisYear = $GLOBALS['_FLOW_ORDRAR_YEAR'];
    return af_ordrar_v3_date($day->format('Y-m-d'), $day->format('Y') !== $thisYear);
}

/**
 * Nyckel för cellcachen: id och updated_at, plus ett kort avtryck av raden
 * utan anteckning och råtext. Två versioner i samma anrop med samma stämpel
 * (tester, målad rad) får inte dela celler. Hela payload kodas inte.
 */
function af_ordrar_lista_cells_fp(array $row): string
{
    return af_ordrar_v3_row_stamp_hash($row);
}

/**
 * Listans celler, byggda på samma hjälpare som v3 (menu_sub, bestall_when,
 * shop_facts, foranmalan_short).
 *
 * @return array<string,mixed>
 */
function af_ordrar_lista_cells(array $row, ?FlowStore $store = null): array
{
    $cellId = (int) ($row['reminder_id'] ?? 0);
    $cellKey = $cellId . '|' . trim((string) ($row['updated_at'] ?? '')) . '|' . af_ordrar_lista_cells_fp($row);
    if ($cellId > 0 && isset($GLOBALS['_FLOW_LISTA_CELLS'][$cellKey]) && is_array($GLOBALS['_FLOW_LISTA_CELLS'][$cellKey])) {
        return $GLOBALS['_FLOW_LISTA_CELLS'][$cellKey];
    }
    $progress = af_ordrar_v3_progress($row, $store);
    $next = af_ordrar_v3_next_action($row, $store, $progress);
    $long = af_ordrar_v3_long($row);
    $all = $progress['all'];

    // Föranmälan: datum + läge som i v3-menyn, annars —.
    $foran = ['text' => '', 'sub' => '', 'tone' => ''];
    if ($long) {
        foreach ($all as $s) {
            if ($s['id'] === 'foranmalan' && $s['state'] === 'klar') {
                $date = af_ordrar_v3_step_raw($row, 'foranmald');
                if ($date === '') {
                    $date = trim((string) ($row['fullmakt_start_at'] ?? ''));
                }
                if ($date === '') {
                    $date = trim((string) ($row['seom_sam_sent_at'] ?? ''));
                }
                if ($date === '') {
                    $date = af_ordrar_v3_step_raw($row, 'spec');
                }
                $foran['text'] = $date !== '' ? af_ordrar_lista_date($date) : '✓';
                $foran['sub'] = af_ordrar_v3_foranmalan_short($row);
                $foran['tone'] = match (af_ordrar_foranmalan_case_status($row)) {
                    'skickad' => 'info',
                    'nekad' => 'danger',
                    'godkand', 'fardiganmald' => 'ok',
                    default => '',
                };
            }
        }
    }

    // Installation: bokad tid. Försenad = passerad och ännu inte fakturerad.
    $installRaw = af_ordrar_install_start($row, $store);
    $installDay = af_ordrar_day($installRaw);
    $today = af_ordrar_day(af_ordrar_today());
    $late = $installDay instanceof DateTimeImmutable && $today instanceof DateTimeImmutable
        && $installDay < $today && !$progress['closed']
        && af_ordrar_v3_step_state($all, 'faktura') !== 'klar';
    $install = $installDay instanceof DateTimeImmutable ? af_ordrar_lista_date($installRaw) : '';

    // Beställd: orderdatum (inte leverans) + ordernummer från AgentApi.
    $bestalld = ['text' => '', 'sub' => '', 'wait' => false];
    if ($long && af_ordrar_v3_step_state($all, 'bestall') === 'klar') {
        $when = af_ordrar_v3_bestall_when($row);
        $bestalld['text'] = $when !== '' && af_ordrar_lista_date($when) !== '' ? af_ordrar_lista_date($when) : '✓';
        $nos = af_ordrar_v3_shop_numbers($row);
        if ($nos !== []) {
            $bestalld['sub'] = implode(' · ', $nos);
        } elseif ((af_ordrar_bestallning_lage($row, $store)['key'] ?? '') === 'agent_api') {
            $bestalld['sub'] = 'Väntar på AgentApi';
            $bestalld['wait'] = true;
        } else {
            $bestalld['sub'] = af_ordrar_shop_label($row);
        }
    }

    // Leverans: faktisk (AgentApi/Aprilice), annars önskad.
    $leverans = ['text' => '', 'sub' => ''];
    if ($long) {
        $actual = af_ordrar_actual_delivery($row);
        if ($actual !== '') {
            $leverans['text'] = af_ordrar_lista_date($actual);
            $leverans['sub'] = (string) ($row['leverans_source'] ?? '') === 'shop' ? 'Bekräftad av butik' : '';
            $wantedLimit = $installDay instanceof DateTimeImmutable
                ? af_ordrar_wanted_delivery_ymd($installDay->format('Y-m-d'), (string) ($row['kind'] ?? ''))
                : '';
            $limit = af_ordrar_day($wantedLimit);
            $actDay = af_ordrar_day($actual);
            if ($limit instanceof DateTimeImmutable && $actDay instanceof DateTimeImmutable && $actDay > $limit && !$progress['closed']) {
                $leverans['sub'] = 'För sent: senast ' . af_ordrar_lista_date($limit->format('Y-m-d'));
                $leverans['late'] = true;
            }
        } else {
            $wanted = af_ordrar_onskad_leverans($row, $store);
            if ($wanted !== '' && !$progress['closed'] && af_ordrar_v3_step_state($all, 'faktura') !== 'klar') {
                $leverans['sub'] = 'Önskad ' . af_ordrar_lista_date($wanted);
            }
        }
    }

    $closedSub = '';
    if ($progress['closed']) {
        foreach ($all as $s) {
            if ($s['id'] === 'faktura' && $s['state'] === 'klar') {
                $closedSub = af_ordrar_v3_menu_sub($row, $s, $store);
            }
        }
    }

    $out = [
        'progress' => $progress,
        'next' => $next,
        'foran' => $foran,
        'install' => $install,
        'install_raw' => $installDay instanceof DateTimeImmutable ? $installDay->format('Y-m-d') : '',
        'late' => $late,
        'bestalld' => $bestalld,
        'leverans' => $leverans,
        'closed_sub' => $closedSub,
    ];
    if ($cellId > 0) {
        if (!isset($GLOBALS['_FLOW_LISTA_CELLS']) || !is_array($GLOBALS['_FLOW_LISTA_CELLS'])) {
            $GLOBALS['_FLOW_LISTA_CELLS'] = [];
        }
        $GLOBALS['_FLOW_LISTA_CELLS'][$cellKey] = $out;
    }
    return $out;
}

/** Tunn stegbar: ett segment per räknat steg. */
function af_ordrar_lista_bar_html(array $progress): string
{
    $html = '<span class="ordrar-bar" aria-hidden="true">';
    foreach ($progress['steps'] as $s) {
        $on = $progress['closed'] || $s['state'] === 'klar';
        $html .= '<i' . ($on ? ' class="is-d"' : '') . '></i>';
    }
    return $html . '</span>';
}

/**
 * Sorteringsnyckel för listan. Samma fält som projektionen använder.
 *
 * @return array{day:string,created:string,id:int,i:int|string}
 */
function af_ordrar_lista_sort_key(array $row, ?FlowStore $store, int|string $i): array
{
    $day = af_ordrar_day(af_ordrar_install_start($row, $store));

    return [
        'day' => $day instanceof DateTimeImmutable ? $day->format('Y-m-d') : '',
        'created' => (string) ($row['created_at'] ?? ''),
        'id' => (int) ($row['reminder_id'] ?? 0),
        'i' => $i,
    ];
}

/** Brådskande först: närmaste installation, utan datum sist, sedan nyast. */
function af_ordrar_lista_sort_cmp(array $a, array $b): int
{
    if (($a['day'] === '') !== ($b['day'] === '')) {
        return $a['day'] === '' ? 1 : -1;
    }
    if ($a['day'] !== $b['day']) {
        return strcmp((string) $a['day'], (string) $b['day']);
    }
    $c = strcmp((string) $b['created'], (string) $a['created']);
    if ($c !== 0) {
        return $c;
    }
    $id = ((int) $a['id']) <=> ((int) $b['id']);

    return $id !== 0 ? $id : $a['i'] <=> $b['i'];
}

/**
 * Brådskande först: närmaste installation (passerade först), sedan utan datum
 * (nyast först).
 */
function af_ordrar_lista_sort(array $rows, ?FlowStore $store = null): array
{
    $keyed = [];
    foreach ($rows as $i => $row) {
        if (!is_array($row)) {
            continue;
        }
        $keyed[] = ['row' => $row] + af_ordrar_lista_sort_key($row, $store, $i);
    }
    usort($keyed, 'af_ordrar_lista_sort_cmp');

    return array_map(static fn(array $k): array => $k['row'], $keyed);
}
