<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/orders/OrderRepository.php';
require_once __DIR__ . '/bookings/repository.php';
require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
flow_deny_if_direct(__FILE__);

/**
 * Det gemensamma kundblocket i kundkortet (docs/design.md, «Kundkort»).
 * Samma HTML i Inkorg och Påminnelser. Modulens egen topp ligger ovanför (`.kk-mod-top`).
 * Blocket visar: Kontakt, (senare: Skapa ny), sektioner där personen finns, Visa historik.
 * Bara läsning. Id:n finns i href men syns aldrig som text.
 */

/** @return array<string, string> sektionsnyckel => rubrik, i visningsordning */
function flow_kundkort_section_labels(): array
{
    return [
        'arenden' => 'Ärenden',
        'paminnelser' => flow_reminders_app_name(),
        'esign' => 'E-signering',
        'kalender' => 'Kalender',
        'ordrar' => 'Ordrar',
    ];
}

/** Svensk kortdatum: «29 nov», med klockslag «2 dec 08:00». Tomt när datumet inte går att läsa. */
function flow_kundkort_date(string $raw, bool $withTime = false): string
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}))?/', trim($raw), $m) !== 1) {
        return '';
    }
    $months = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $mon = (int) $m[2];
    if ($mon < 1 || $mon > 12) {
        return '';
    }
    $out = (int) $m[3] . ' ' . $months[$mon - 1];
    if ($withTime && ($m[4] ?? '') !== '') {
        $out .= ' ' . $m[4];
    }

    return $out;
}

function flow_kundkort_product_name(string $key): string
{
    return match ($key) {
        'sol' => 'Sol',
        'batteri' => 'Batteri',
        'elbilsladdare' => 'Elbilsladdare',
        default => '',
    };
}

/**
 * @param list<string> $meta
 * @return array{title:string,dot:string,meta:list<string>,href:string}
 */
function flow_kundkort_row(string $title, string $fallback, string $href, array $meta = [], string $dot = ''): array
{
    $title = trim($title);

    return [
        'title' => $title !== '' ? $title : $fallback,
        'dot' => $dot,
        'meta' => array_values(array_filter(array_map('trim', $meta), static fn (string $p): bool => $p !== '')),
        'href' => $href,
    ];
}

/** @return array<string, array{open:list<array<string,mixed>>,hist:list<array<string,mixed>>}> */
function flow_kundkort_sections_empty(): array
{
    $out = [];
    foreach (flow_kundkort_section_labels() as $key => $label) {
        unset($label);
        $out[$key] = ['open' => [], 'hist' => []];
    }

    return $out;
}

/** Orderns senaste steg som mänsklig status. Samma etiketter som af_ordrar_step_labels (ordrarlistan; där är texten låst av paritetstestet kunder_flow_ordrar_test). */
function flow_kundkort_order_status(array $payload, bool $done): string
{
    if ($done) {
        return 'Klar';
    }
    $labels = [
        'kund_bestallt' => flow_copy('Kund beställt', 'Kontakten beställde'),
        'fatt_alla_uppgifter' => 'Bekräftad',
        'foranmald' => 'Föranmäld',
        'bokad_tid' => 'Bokad tid',
        'bestalld' => 'Beställd',
        'order_skriven' => 'Order skriven',
        'faktura_skapad' => 'Faktura skapad',
    ];
    $steps = is_array($payload['steps'] ?? null) ? $payload['steps'] : [];
    $last = '';
    foreach ($labels as $key => $label) {
        if (trim((string) ($steps[$key] ?? '')) !== '') {
            $last = $label;
        }
    }

    return $last !== '' ? $last : 'Pågår';
}

function flow_kundkort_esign_meta(string $status): string
{
    return match ($status) {
        'Skickad' => 'Skickad, väntar på signering',
        'Skickad till Sam' => 'Skickad till Sam, väntar på signering',
        'Signerad' => 'Signerad',
        default => 'Inte skickad än',
    };
}

/**
 * Raderna för en kontakt, delade i öppet och historik. Bara läsning via contact_id.
 * $skip: id som inte ska listas (sidans egen sak), per sektion, t.ex. ['arenden' => tråd-id, 'paminnelser' => '12'].
 *
 * @return array<string, array{open:list<array<string,mixed>>,hist:list<array<string,mixed>>}>
 */
function flow_kundkort_sections(PDO $pdo, string $contactId, ?string $now = null, array $skip = []): array
{
    $out = flow_kundkort_sections_empty();
    $contactId = trim($contactId);
    if ($contactId === '') {
        return $out;
    }
    $now = $now ?? date('Y-m-d H:i:s');
    $tenant = flow_tenant_param();

    // Ärenden: stängda och raderade är historik.
    $rows = flow_inbox_threads($pdo)->listRowsForContact($tenant, $contactId) ?? [];
    foreach ($rows as $row) {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '' || $id === (string) ($skip['arenden'] ?? '')) {
            continue;
        }
        $json = json_decode((string) ($row['row_json'] ?? ''), true);
        $json = is_array($json) ? $json : [];
        $first = is_array($json['first'] ?? null) ? $json['first'] : [];
        $subject = trim((string) ($json['subject'] ?? '')) !== '' ? (string) $json['subject'] : (string) ($first['subject'] ?? '');
        $product = '';
        foreach (['sol', 'batteri', 'elbilsladdare'] as $key) {
            if (in_array($key, array_map('strval', (array) ($json['tags'] ?? [])), true)) {
                $product = $key;
                break;
            }
        }
        $closed = in_array(strtolower(trim((string) ($row['list_status'] ?? ''))), ['closed', 'deleted'], true);
        $out['arenden'][$closed ? 'hist' : 'open'][] = flow_kundkort_row(
            $subject,
            'Ärende',
            flow_kontakt_module_url('inkorg', ['id' => $id]),
            [flow_kundkort_product_name($product), (string) ($json['assignee'] ?? '')],
            $product
        );
    }

    // Påminnelser: klara och raderade är historik (raderade visas inte alls).
    $rows = ReminderRepository::forContact($pdo, $tenant, $contactId) ?? [];
    foreach ($rows as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || $id === '0' || $id === (string) ($skip['paminnelser'] ?? '')) {
            continue;
        }
        $done = trim((string) ($row['completed_at'] ?? '')) !== '';
        $out['paminnelser'][$done ? 'hist' : 'open'][] = flow_kundkort_row(
            (string) ($row['title'] ?? ''),
            'Påminnelse',
            flow_kontakt_module_url('reminders', ['open' => $id]),
            [flow_kundkort_date((string) ($row['due_at'] ?? '')), (string) ($row['assignee'] ?? '')]
        );
    }

    // Kalender: kommande och inte avbokade/klara är öppet.
    $rows = flow_booking_repository($pdo)->kundkortRowsForContact($tenant, $contactId);
    foreach ($rows as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || $id === '0') {
            continue;
        }
        $start = str_replace('T', ' ', trim((string) ($row['starts_at'] ?? '')));
        $state = flow_kontakt_module_booking_status((string) ($row['status'] ?? ''));
        $upcoming = $state === 'Bokad' && $start !== '' && strcmp(substr($start, 0, 19), $now) >= 0;
        $kind = trim((string) ($row['job_type'] ?? ''));
        $kind = $kind !== '' ? mb_strtoupper(mb_substr($kind, 0, 1)) . mb_substr($kind, 1) : 'Bokning';
        $when = flow_kundkort_date($start, true);
        $meta = [(string) ($row['assignee'] ?? '')];
        if (!$upcoming && $state !== 'Bokad') {
            $meta[] = $state;
        }
        $out['kalender'][$upcoming ? 'open' : 'hist'][] = flow_kundkort_row(
            trim($kind . ' ' . $when),
            'Bokning',
            flow_kontakt_module_url('bookings', ['open' => $id]),
            $meta
        );
    }

    // Ordrar och e-signering läses ur samma rader (purchases) via OrderRepository. Orderns rubrik är påminnelsens.
    try {
        $rows = flow_order_repository()->ordersForContact($pdo, $contactId);
    } catch (Throwable) {
        $rows = [];
    }
    $titles = [];
    $ids = [];
    foreach ($rows as $row) {
        $rid = (int) ($row['reminder_id'] ?? 0);
        if ($rid > 0) {
            $ids[] = $rid;
        }
    }
    if ($ids !== []) {
        foreach (ReminderRepository::titlesByIds($pdo, $tenant, $ids) ?? [] as $t) {
            $titles[(int) ($t['id'] ?? 0)] = trim((string) ($t['title'] ?? ''));
        }
    }
    foreach ($rows as $row) {
        $rid = (int) ($row['reminder_id'] ?? 0);
        if ($rid < 1) {
            continue;
        }
        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        $done = ((int) ($row['klart'] ?? 0)) === 1;
        $out['ordrar'][$done ? 'hist' : 'open'][] = flow_kundkort_row(
            $titles[$rid] ?? '',
            'Order',
            flow_kontakt_module_url('ordrar', ['id' => $rid]),
            [flow_kundkort_order_status($payload, $done)]
        );
        $plain = static fn (string $key): string => trim((string) ($payload[$key] ?? ''), "\" \t\n\r");
        $token = $plain('fullmakt_token');
        $sentAt = $plain('fullmakt_sent_at');
        $seom = $plain('seom_fullmakt_status');
        $signedRaw = $payload['fullmakt_signed'] ?? '';
        $signedRaw = is_bool($signedRaw) ? ($signedRaw ? '1' : '') : trim((string) $signedRaw);
        if ($token === '' && $seom === '' && in_array(strtolower($signedRaw), ['', '0', 'false'], true)) {
            continue;
        }
        $status = flow_kontakt_module_fullmakt_status($signedRaw, $sentAt, $seom);
        $nat = $plain('natbolag');
        $out['esign'][$status === 'Signerad' ? 'hist' : 'open'][] = flow_kundkort_row(
            $nat !== '' ? 'Fullmakt ' . $nat : 'Fullmakt',
            'Fullmakt',
            flow_kontakt_module_fullmakt_href($token, $status, (string) $rid),
            [flow_kundkort_esign_meta($status)]
        );
    }

    return $out;
}

/**
 * Kontaktfälten ur en kontakt (Kontakter är källan). Tomma fält fylls bara ur $fallback.
 *
 * @param array<string, mixed>|null $kontakt
 * @param array<string, string> $fallback name, address, phone, email
 * @return array{id:string,linked:bool,name:string,address:string,phone:string,email:string}
 */
function flow_kundkort_contact(?array $kontakt, array $fallback = []): array
{
    $k = is_array($kontakt) ? $kontakt : [];
    $name = $k !== [] && function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($k) : '';
    $email = $k !== [] && function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($k) : '';
    $phone = $k !== [] && function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($k) : '';
    $street = trim((string) ($k['street'] ?? ''));
    $postal = trim((string) ($k['postal_code'] ?? ''));
    if ($postal !== '' && function_exists('flow_kontakt_postal')) {
        $postal = flow_kontakt_postal($postal);
    }
    $city = trim((string) ($k['city'] ?? ''));
    $address = $street;
    $place = trim($postal . ' ' . $city);
    if ($place !== '') {
        $address = $address !== '' ? $address . ', ' . $place : $place;
    }
    $out = [
        'id' => trim((string) ($k['id'] ?? $k['contact_id'] ?? '')),
        'company' => trim((string) ($k['company'] ?? '')),
        'linked' => $k !== [],
        'name' => trim($name),
        'address' => $address,
        'phone' => trim($phone),
        'email' => trim($email),
    ];
    foreach (['name', 'address', 'phone', 'email'] as $field) {
        if ($out[$field] === '') {
            $out[$field] = trim((string) ($fallback[$field] ?? ''));
        }
    }

    return $out;
}

/**
 * Länk «Nytt ärende» (index.php?p=inkorg&box=…&nytt=<id>) för kontaktsidan och kundkortet. Ligger här, i en fil som
 * alltid är laddad där kontakter ritas. Inkorgens tre små filer laddas först när länken efterfrågas (hela inkorg.php
 * dras aldrig in). Tom sträng när användaren inte får skapa ärenden eller kontakten saknar id.
 */
function flow_kundkort_newcase_url(string $cid, string $company = ''): string
{
    $cid = trim($cid);
    if ($cid === '') {
        return '';
    }
    foreach (['hook', 'vyer_taggar', 'nytt_arende_vy'] as $f) {
        require_once __DIR__ . '/inkorg/' . $f . '.php';
    }

    return flow_inkorg_newcase_url($cid, (string) (function_exists('flow_normalize_company') ? (flow_normalize_company($company) ?? '') : $company));
}

/**
 * «Skapa ny»: + Ärende, + Påminnelse, + Bokning, + Order, + E-signering. Länkar (GET) till befintliga
 * skapa-ytor, aldrig en skrivning. Förifyllning bara där ytan redan stöder den; en knapp utan flöde är
 * avstängd med förklaring (se PR-texten för luckorna). Anropas mellan Kontakt och sektionerna.
 *
 * @param array{id:string,linked:bool,name:string,address:string,phone:string,email:string} $contact
 */
function flow_kundkort_create_html(array $contact): string
{
    $url = static fn (array $q): string => function_exists('flow_url')
        ? flow_url('index.php?' . http_build_query($q))
        : 'index.php?' . http_build_query($q);
    $id = trim((string) ($contact['id'] ?? ''));
    $reminder = ['p' => 'reminders', 'ny' => '1'];
    if ($id !== '' && !empty($contact['linked'])) {
        $reminder['kontakt'] = $id;
    } else {
        foreach (['kn' => 'name', 'ka' => 'address', 'kt' => 'phone', 'ke' => 'email'] as $param => $field) {
            $value = trim((string) ($contact[$field] ?? ''));
            if ($value !== '') {
                $reminder[$param] = $value;
            }
        }
    }
    $buttons = [
        $id !== '' && !empty($contact['linked'])
            ? ['+ Ärende', flow_kundkort_newcase_url($id, (string) ($contact['company'] ?? '')), 'Du kan inte skapa ärenden här.']
            : ['+ Ärende', '', 'Välj en kontakt först. Ett ärende skapas från en kontakt.'],
        ['+ Påminnelse', $url($reminder), ''],
        ['+ Bokning', $url(['p' => 'bookings']), ''],
        ['+ Order', '', 'Ordrar skapas från en påminnelse med taggen #vunnen. Det finns inget eget flöde härifrån ännu.'],
        flow_app_module_on('fullmakter')
            ? ['+ E-signering', $url(['p' => 'fullmakter'] + ($id !== '' && !empty($contact['linked']) ? ['kontakt' => $id] : [])), '']
            : ['+ E-signering', '', 'E-signering är avstängd.'],
    ];
    $html = '<section class="kk-sec kk-create-sec"><h3 class="kk-h">Skapa ny</h3><div class="kk-create">';
    foreach ($buttons as [$label, $href, $why]) {
        $html .= $href !== ''
            ? '<a class="kk-create-btn" href="' . e($href) . '" data-kk-create>' . e($label) . '</a>'
            : '<button type="button" class="kk-create-btn" disabled title="' . e($why) . '">' . e($label) . '</button>';
    }

    return $html . '</div></section>';
}

function flow_kundkort_chevron(): string
{
    return '<svg class="kk-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>';
}

/** @param list<array<string,mixed>> $rows */
function flow_kundkort_rows_html(array $rows): string
{
    $html = '<div class="kk-block">';
    foreach ($rows as $row) {
        $meta = '';
        if (($row['dot'] ?? '') !== '') {
            $meta .= '<i class="kk-dot" data-prod="' . e((string) $row['dot']) . '" aria-hidden="true"></i>';
        }
        $meta .= e(implode(' · ', (array) ($row['meta'] ?? [])));
        $html .= '<a class="kk-row" href="' . e((string) ($row['href'] ?? '')) . '"><span class="kk-row-main">'
            . '<span class="kk-row-title">' . e((string) ($row['title'] ?? '')) . '</span>'
            . ($meta !== '' ? '<span class="kk-row-meta">' . $meta . '</span>' : '')
            . '</span>' . flow_kundkort_chevron() . '</a>';
    }

    return $html . '</div>';
}

/**
 * Det gemensamma kundblocket.
 *
 * @param array{id:string,linked:bool,name:string,address:string,phone:string,email:string} $contact
 * @param array<string, array{open:list<array<string,mixed>>,hist:list<array<string,mixed>>}> $sections
 * @param array{contact_href?:string,note?:string} $opts contact_href: länk på namnet, note: liten text under kontaktfälten
 */
function flow_kundkort_html(array $contact, array $sections, array $opts = []): string
{
    $labels = flow_kundkort_section_labels();
    $html = '<div class="kk" data-kundkort>';
    $html .= '<section class="kk-sec kk-contact"><h3 class="kk-h">Kontakt</h3>';
    if (empty($contact['linked'])) {
        $html .= '<p class="kk-empty">Ingen kopplad kontakt.</p>';
    }
    $fields = [];
    $name = (string) ($contact['name'] ?? '');
    if ($name !== '' || !empty($contact['linked'])) {
        $label = $name !== '' ? e($name) : '—';
        $href = (string) ($opts['contact_href'] ?? '');
        $fields[] = ['Namn', $href !== '' ? '<a href="' . e($href) . '">' . $label . '</a>' : $label];
    }
    $address = (string) ($contact['address'] ?? '');
    if ($address !== '') {
        $fields[] = ['Adress', e($address)];
    }
    $phone = (string) ($contact['phone'] ?? '');
    if ($phone !== '') {
        $shown = function_exists('flow_format_phone_display') ? flow_format_phone_display($phone) : $phone;
        $tel = function_exists('flow_tel_href') ? flow_tel_href($phone) : 'tel:' . rawurlencode($phone);
        $fields[] = ['Telefon', '<a href="' . e($tel) . '">' . e($shown) . '</a>'];
    }
    $email = (string) ($contact['email'] ?? '');
    if ($email !== '') {
        $fields[] = ['E-post', '<a href="mailto:' . e($email) . '">' . e($email) . '</a>'];
    }
    foreach ($fields as [$k, $v]) {
        $html .= '<div class="kk-kv"><span class="k">' . e($k) . '</span><span class="v">' . $v . '</span></div>';
    }
    $note = trim((string) ($opts['note'] ?? ''));
    if ($note !== '') {
        $html .= '<p class="kk-note">' . e($note) . '</p>';
    }
    $html .= '</section>';
    $html .= flow_kundkort_create_html($contact);

    $hist = '';
    foreach ($labels as $key => $label) {
        $open = is_array($sections[$key]['open'] ?? null) ? $sections[$key]['open'] : [];
        $old = is_array($sections[$key]['hist'] ?? null) ? $sections[$key]['hist'] : [];
        if ($open !== []) {
            $html .= '<section class="kk-sec" data-kk="' . e($key) . '"><h3 class="kk-h">' . e($label) . '</h3>' . flow_kundkort_rows_html($open) . '</section>';
        }
        if ($old !== []) {
            $hist .= '<section class="kk-sec" data-kk="' . e($key) . '"><h3 class="kk-h">' . e($label) . '</h3>' . flow_kundkort_rows_html($old) . '</section>';
        }
    }
    if ($hist !== '') {
        $html .= '<details class="kk-hist"><summary>Visa historik<svg class="kk-hist-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>' . $hist . '</details>';
    }

    return $html . '</div>';
}

/**
 * Hela blocket för en kontakt-id. Saknas kontakten visas bara tomtexten (och ev. radens egna uppgifter).
 *
 * @param array<string, string> $fallback name, address, phone, email från sidans egen rad
 * @param array{contact_href?:string,note?:string,skip?:array<string,string>} $opts skip: se flow_kundkort_sections
 */
function flow_kundkort_block(?PDO $pdo, string $contactId, array $fallback = [], array $opts = []): string
{
    $contactId = trim($contactId);
    $kontakt = null;
    if ($contactId !== '' && function_exists('flow_kontakt_get')) {
        try {
            $kontakt = flow_kontakt_get($contactId);
        } catch (Throwable) {
            $kontakt = null;
        }
    }
    $contact = flow_kundkort_contact(is_array($kontakt) ? $kontakt : null, $fallback);
    if ($contact['id'] === '' && is_array($kontakt)) {
        $contact['id'] = $contactId;
    }
    if ($pdo === null && function_exists('flow_store')) {
        $store = flow_store();
        $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
    }
    $sections = is_array($kontakt) && $pdo !== null ? flow_kundkort_sections($pdo, $contactId, null, (array) ($opts['skip'] ?? [])) : flow_kundkort_sections_empty();

    return flow_kundkort_html($contact, $sections, $opts);
}
