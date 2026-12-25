<?php

declare(strict_types=1);

/**
 * Rubrik, tapp-ikoner, telefon, e-post och kopplad kontakt.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

// Med taket 300 tömdes cachen vid varje rad i sök över fler än 300 rader (0 % träff).
const FLOW_REMINDER_SHOWN_CACHE_MAX = 20000;

function flow_reminder_heading(array $row): string
{
    return flow_reminder_heading_from_view($row, flow_reminder_shown_customer($row));
}

function flow_reminder_heading_from_view(array $row, array $view): string
{
    $street = (string) ($view['street'] ?? '');
    $city = (string) ($view['city'] ?? '');
    $name = (string) ($view['name'] ?? '');
    $parts = [];
    if ($street !== '') {
        $parts[] = $street;
    }
    if ($city !== '' && strcasecmp($city, $street) !== 0 && strcasecmp($city, $name) !== 0) {
        $parts[] = $city;
    }
    if ($name !== '') {
        $parts[] = $name;
    }
    if ($street === '') {
        $label = flow_reminder_contact_fail_label($row);
        if ($label !== '') {
            return $label;
        }
    }
    if ($parts !== []) {
        return implode(', ', $parts);
    }
    $title = trim((string) ($row['title'] ?? ''));
    if (function_exists('flow_name_address_product_title') && flow_name_address_product_title($title)) {
        return '';
    }

    return $title;
}

function flow_reminder_title_html(array $row): string
{
    return flow_reminder_title_html_from_view($row, flow_reminder_shown_customer($row), flow_reminder_tap_total($row));
}

/** Samma HTML som flow_reminder_title_html, utan att läsa kunden en gång till. */
function flow_reminder_title_html_from_view(array $row, array $view, int $tapTotal): string
{
    $heading = flow_reminder_heading_from_view($row, $view);
    $html = '<span class="item-title-row"><span class="item-title">' . e($heading) . '</span>';
    if ($tapTotal > 0) {
        $html .= '<span class="item-tap-total">' . $tapTotal . '</span>';
    }

    return $html . '</span>';
}

function flow_reminder_tap_meta(): array
{
    return [
        'smsat' => ['Smsat', 'reminder-sms.png'],
        'mailat' => ['Mailat', 'reminder-mail.png'],
        'pratat' => ['Samtal', 'reminder-samtal.png'],
        'ringt' => ['Ringt', 'reminder-ringt.png'],
    ];
}

function flow_reminder_tap_icon_svg(string $key): string
{
    $paths = [
        'smsat' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'mailat' => '<circle cx="12" cy="12" r="4"/><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/>',
        'pratat' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
        'ringt' => '<path d="M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384"/>',
    ];
    $d = $paths[$key] ?? '';
    if ($d === '') {
        return '';
    }
    $class = $key === 'mailat' ? 'item-tap-svg item-tap-at' : 'item-tap-svg';
    return '<svg class="' . $class . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

function flow_reminder_taps_html(array $row, string $listAction): string
{
    $taps = flow_reminder_tap_counts($row);
    $id = (int) ($row['id'] ?? 0);
    ob_start();
    echo '<div class="item-taps" role="group" aria-label="Kontakter">';
    $req = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '0');
    if (($GLOBALS['_FLOW_TAP_ICON_REQ'] ?? '') !== $req) {
        $GLOBALS['_FLOW_TAP_ICON_VER'] = [];
        $GLOBALS['_FLOW_TAP_ICON_REQ'] = $req;
    }
    foreach (flow_reminder_tap_meta() as $key => $meta) {
        $src = flow_url('assets/img/' . $meta[1]);
        $file = FLOW_ROOT . '/assets/img/' . $meta[1];
        if (!isset($GLOBALS['_FLOW_TAP_ICON_VER'][$file])) {
            $GLOBALS['_FLOW_TAP_ICON_VER'][$file] = is_file($file) ? (int) filemtime($file) : 0;
        }
        $ver = (int) $GLOBALS['_FLOW_TAP_ICON_VER'][$file];
        ?>
        <form class="item-tap-form" method="post" action="<?= e($listAction) ?>" data-js="tap">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="reminder.tap">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="field" value="<?= e($key) ?>">
            <button class="item-tap" type="submit" aria-label="<?= e($meta[0]) ?>">
                <img class="item-tap-ico" src="<?= e($src) ?>?v=<?= $ver ?>" alt="" width="32" height="32">
                <?= flow_reminder_tap_icon_svg($key) ?>
                <span class="item-tap-t"><?= e($meta[0]) ?></span>
                <?php if ((int) $taps[$key] > 0): ?>
                    <span class="item-tap-n" data-tap="<?= e($key) ?>"><?= (int) $taps[$key] ?></span>
                <?php else: ?>
                    <span class="item-tap-n" data-tap="<?= e($key) ?>" hidden></span>
                <?php endif; ?>
            </button>
        </form>
        <?php
    }
    echo '</div>';
    return ob_get_clean();
}

function flow_tap_reminder(FlowStore $store, int $id, string $field): array
{
    $field = trim($field);
    if (!in_array($field, flow_reminder_tap_keys(), true)) {
        throw new InvalidArgumentException('Okänd knapp.');
    }
    $existing = $store->getReminder($id);
    if (is_array($existing)) {
        flow_reminder_require_actor($existing);
    }
    // En kolumn: UPDATE … SET fält = fält + 1. Ingen helrad, ingen kontaktifyllnad, ingen webhook.
    return $store->incrementReminderTap($id, $field);
}

function flow_reminder_phone(array $row): string
{
    $phone = trim((string) ($row['phone'] ?? ''));
    if ($phone !== '') {
        return $phone;
    }
    $found = flow_find_phones(flow_reminder_notes_text($row));
    return $found[0] ?? '';
}

function flow_reminder_email_address(string $email): string
{
    $email = trim($email);
    if ($email === '' || preg_match('/\s|mail:|https?:|inkorg/iu', $email) === 1) {
        return '';
    }
    if (preg_match('/^[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}$/i', $email) !== 1) {
        return '';
    }
    return $email;
}

function flow_reminder_email(array $row): string
{
    $email = flow_reminder_email_address((string) ($row['email'] ?? ''));
    if ($email !== '') {
        return $email;
    }
    foreach (flow_find_emails(flow_reminder_notes_text($row)) as $found) {
        $ok = flow_reminder_email_address($found);
        if ($ok !== '') {
            return $ok;
        }
    }
    return '';
}

function flow_reminder_contacts_bump(): void
{
    $GLOBALS['_FLOW_REMINDER_CONTACT_GEN'] = (int) ($GLOBALS['_FLOW_REMINDER_CONTACT_GEN'] ?? 0) + 1;
    unset($GLOBALS['_FLOW_REMINDER_CONTACT_INDEX'], $GLOBALS['_FLOW_REMINDER_CONTACT_SIG'], $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'], $GLOBALS['_FLOW_REMINDER_PRELOADED']);
}

/** Kontakten som påminnelsen pekar på, en rad via get($id). Saknas id eller raden är den borta. */
function flow_reminder_linked_contact(array $row): ?array
{
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '' || !function_exists('flow_kontakt_get')) {
        return null;
    }
    $gen = (int) ($GLOBALS['_FLOW_REMINDER_CONTACT_GEN'] ?? 0);
    if (($GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID_GEN'] ?? -1) !== $gen || !is_array($GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'] ?? null)) {
        $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'] = [];
        $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID_GEN'] = $gen;
    }
    if (array_key_exists($id, $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'])) {
        $hit = $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'][$id];
        return is_array($hit) ? $hit : null;
    }
    $found = flow_reminder_contacts()->get($id);
    $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'][$id] = is_array($found) ? $found : null;
    return is_array($found) ? $found : null;
}

/** Ett anrop för kontaktuppgifterna på de synliga korten, i stället för en SELECT per rad. */
function flow_reminder_preload_contacts(array $rows): void
{
    flow_reminder_contact_fail_preload($rows);
    // Rader som redan förladdats i denna request hoppas över. Minnet gäller en tenant och en generation;
    // det nollas också av flow_reminder_contacts_bump och flow_contacts_sole_cache_forget.
    $scope = (function_exists('flow_tenant_id') ? flow_tenant_id() : 0) . '|' . (int) ($GLOBALS['_FLOW_REMINDER_CONTACT_GEN'] ?? 0);
    $mem = $GLOBALS['_FLOW_REMINDER_PRELOADED'] ?? null;
    if (!is_array($mem) || ($mem['scope'] ?? null) !== $scope || count($mem['seen']) >= 50000) {
        $mem = ['scope' => $scope, 'seen' => []];
    }
    $ids = [];
    $fresh = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['contact_id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $key = ($row['id'] ?? '') . "\0" . ($row['updated_at'] ?? '') . "\0" . $id;
        $keyed = trim((string) ($row['id'] ?? '')) !== ''; // utan rad-id finns ingen säker nyckel: läs alltid
        if ($keyed && isset($mem['seen'][$key])) {
            continue;
        }
        if ($keyed) {
            $mem['seen'][$key] = true;
        }
        $ids[$id] = $id;
        $fresh[] = $row;
    }
    $GLOBALS['_FLOW_REMINDER_PRELOADED'] = $mem;
    if ($ids === []) {
        return;
    }
    $rows = $fresh;
    if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_load_ids')) {
        $loaded = flow_reminder_contacts()->loadIds(array_values($ids));
        $gen = (int) ($GLOBALS['_FLOW_REMINDER_CONTACT_GEN'] ?? 0);
        if (($GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID_GEN'] ?? -1) !== $gen || !is_array($GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'] ?? null)) {
            $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'] = [];
            $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID_GEN'] = $gen;
        }
        foreach ($ids as $id) {
            $hit = $loaded[$id] ?? null;
            $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'][$id] = is_array($hit) ? $hit : null;
        }
        if (function_exists('flow_contacts_sole_prefetch_reminder_names')) {
            flow_contacts_sole_prefetch_reminder_names($rows);
        }

        return;
    }
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!is_object($store) || !method_exists($store, 'getMany')) {
        return;
    }
    $found = flow_reminder_contacts()->many(array_values($ids));
    $gen = (int) ($GLOBALS['_FLOW_REMINDER_CONTACT_GEN'] ?? 0);
    if (($GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID_GEN'] ?? -1) !== $gen || !is_array($GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'] ?? null)) {
        $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'] = [];
        $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID_GEN'] = $gen;
    }
    foreach ($ids as $id) {
        $row = $found[$id] ?? null;
        $GLOBALS['_FLOW_REMINDER_CONTACT_BY_ID'][$id] = is_array($row) ? $row : null;
    }
    if (function_exists('flow_contacts_sole_prefetch_reminder_names')) {
        flow_contacts_sole_prefetch_reminder_names($rows);
    }
}

/**
 * Kunduppgifter som listan, kortet och formuläret visar.
 * Har påminnelsen en kontakt läses namn, gata, postnummer, ort, telefon och e-post där.
 * Den egna kopian används bara när kontakten saknar värdet, eller när contact_id saknas.
 * «Sverige» visas inte.
 *
 * @return array{linked:bool,name:string,email:string,phone:string,street:string,postal:string,city:string,display:string}
 */
function flow_reminder_shown_customer(array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    $sig = '';
    if ($id > 0) {
        $sig = (function_exists('flow_tenant_id') ? flow_tenant_id() : 0) . '|' . $id . '|' . (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '0') . '|' . (string) ($GLOBALS['_FLOW_SHOWN_GEN'] ?? 0) . '|' . md5(
            (string) ($row['updated_at'] ?? '')
            . "\n" . (string) ($row['customer_name'] ?? '')
            . "\n" . (string) ($row['address'] ?? '')
            . "\n" . (string) ($row['email'] ?? '')
            . "\n" . (string) ($row['phone'] ?? '')
            . "\n" . (string) ($row['ort'] ?? '')
            . "\n" . (string) ($row['postal'] ?? '')
            . "\n" . (string) ($row['contact_id'] ?? '')
            . "\n" . (string) ($row['note'] ?? '')
        );
        $shownCache = $GLOBALS['_FLOW_SHOWN_CUSTOMER'] ?? null;
        $hit = is_array($shownCache) ? ($shownCache[$sig] ?? null) : null;
        if (is_array($hit)) {
            return $hit;
        }
    }
    $shown = flow_reminder_shown_customer_build($row);
    if ($sig !== '') {
        if (!isset($GLOBALS['_FLOW_SHOWN_CUSTOMER']) || !is_array($GLOBALS['_FLOW_SHOWN_CUSTOMER'])) {
            $GLOBALS['_FLOW_SHOWN_CUSTOMER'] = [];
        }
        if (count($GLOBALS['_FLOW_SHOWN_CUSTOMER']) > FLOW_REMINDER_SHOWN_CACHE_MAX) {
            $GLOBALS['_FLOW_SHOWN_CUSTOMER'] = [];
        }
        $GLOBALS['_FLOW_SHOWN_CUSTOMER'][$sig] = $shown;
    }

    return $shown;
}

function flow_reminder_shown_customer_build(array $row): array
{
    if (function_exists('flow_timing_count')) {
        flow_timing_count('rem_shown_build');
    }
    $rawRow = $row;
    $finish = static function (array $shown) use ($rawRow): array {
        if (function_exists('flow_name_address_finish_shown')) {
            $done = flow_name_address_finish_shown($shown, $rawRow);
            if (is_array($done)) {
                $shown = $done;
            }
        }
        if (!function_exists('flow_contacts_sole') || !flow_contacts_sole() || !function_exists('flow_kontakt_read_place')) {
            return $shown;
        }
        $beforeStreet = trim((string) ($shown['street'] ?? ''));
        $beforePostal = trim((string) ($shown['postal'] ?? ''));
        $beforeCity = trim((string) ($shown['city'] ?? ''));
        $place = flow_kontakt_read_place($beforeStreet, $beforePostal, $beforeCity);
        $postalSame = $place['postal'] === $beforePostal
            || (function_exists('flow_kontakt_postal') && flow_kontakt_postal($beforePostal) === $place['postal'] && $place['postal'] !== '');
        if ($place['street'] === $beforeStreet && $place['city'] === $beforeCity && $postalSame) {
            return $shown;
        }
        $shown['street'] = $place['street'];
        $shown['postal'] = $place['postal'];
        $shown['city'] = $place['city'];
        $shown['display'] = flow_kontakt_place_display($place['street'], $place['city']);

        return $shown;
    };
    $linkedOverride = null;
    if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_paint_reminder')) {
        $row = flow_contacts_sole_paint_reminder($row);
        $linkedOverride = empty($row['contact_link_missing']) && trim((string) ($row['contact_id'] ?? '')) !== '';
        if ($linkedOverride) {
            $linked = flow_reminder_linked_contact($rawRow);
            if (is_array($linked) && function_exists('flow_kontakt_read_place')) {
                $linkedStreet = (string) ($linked['street'] ?? '');
                $linkedPostal = (string) ($linked['postal_code'] ?? '');
                $linkedCity = (string) ($linked['city'] ?? '');
                $placeholder = function_exists('flow_adress_region_placeholder_kind')
                    && flow_adress_region_placeholder_kind($linkedPostal, $linkedCity, $linkedStreet, $linked) !== '';
                if ($placeholder) {
                    $row['address'] = flow_address_town('gissad region');
                    $row['ort'] = '';
                    $row['postal'] = '';
                } else {
                    $place = flow_kontakt_read_place($linkedStreet, $linkedPostal, $linkedCity);
                    $row['address'] = flow_kontakt_place_display($place['street'], $place['city']);
                    $row['ort'] = $place['city'];
                    if ($place['street'] === '' && $place['city'] === '') {
                        $own = flow_reminder_own_place($rawRow);
                        $row['address'] = $own['street'] !== ''
                            ? flow_kontakt_place_display($own['street'], $own['city'])
                            : trim((string) ($rawRow['address'] ?? ''));
                        $row['ort'] = $own['city'];
                        $row['postal'] = $own['postal'] !== '' ? $own['postal'] : (string) ($place['postal'] ?? '');
                    } elseif ($place['postal'] !== '') {
                        $row['postal'] = $place['postal'];
                    } else {
                        $own = flow_reminder_own_place($rawRow);
                        $row['postal'] = flow_reminder_postal_if_same_place(
                            $place['street'],
                            $place['city'],
                            $own['street'],
                            $own['city'],
                            $own['postal']
                        );
                    }
                }
            }
        }
        $contact = null;
    } else {
        $contact = flow_reminder_linked_contact($row);
    }
    $ownName = trim((string) ($row['customer_name'] ?? ''));
    $ownAddress = trim((string) ($row['address'] ?? ''));
    $source = flow_reminder_address_source($row);
    $parts = flow_address_parts($source !== '' ? $source : $ownAddress);
    $ownStreet = $parts['street'] !== '' ? $parts['street'] : ($source !== '' ? flow_reminder_street($source) : '');
    $ownCity = $parts['city'] !== '' ? $parts['city'] : flow_address_town(flow_reminder_resolve_city($row, false));
    $ownPostal = $parts['postal'] !== '' ? $parts['postal'] : trim((string) ($row['postal'] ?? ''));
    $ownDisplay = $parts['display'] !== '' ? $parts['display'] : ($ownStreet !== '' ? $ownStreet : $ownAddress);
    $addressName = (string) ($parts['name'] ?? '');
    if ($addressName !== '' && (function_exists('flow_name_address_name_real') ? !flow_name_address_name_real($ownName) : $ownName === '')) {
        $ownName = $addressName;
    }
    if ($ownCity !== '' && $ownDisplay !== '' && stripos($ownDisplay, $ownCity) === false) {
        $ownDisplay .= ', ' . $ownCity;
    }
    if ($contact === null) {
        $email = flow_reminder_email($row);
        if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_finish_display_name')) {
            $ownName = flow_contacts_sole_finish_display_name($ownName, [$email, (string) ($row['email'] ?? '')]);
        }
        return $finish([
            'linked' => $linkedOverride ?? false,
            'name' => $ownName,
            'email' => $email,
            'phone' => flow_reminder_phone($row),
            'street' => $ownStreet,
            'postal' => $ownPostal,
            'city' => $ownCity,
            'display' => $ownDisplay,
        ]);
    }
    $name = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($contact) : '';
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '';
    $street = trim((string) ($contact['street'] ?? ''));
    $postal = function_exists('flow_kontakt_postal')
        ? flow_kontakt_postal((string) ($contact['postal_code'] ?? ''))
        : trim((string) ($contact['postal_code'] ?? ''));
    $city = flow_address_town((string) ($contact['city'] ?? ''));
    if ($street === '') {
        $street = $ownStreet;
    }
    if ($postal === '') {
        $postal = $ownPostal;
    }
    if ($city === '') {
        $city = $ownCity;
    }
    $composed = flow_address_parts(trim($street . ($city !== '' ? ', ' . $city : '')));
    if ($composed['street'] !== '') {
        $street = $composed['street'];
    }
    if ($composed['city'] !== '') {
        $city = $composed['city'];
    }
    $display = $composed['display'] !== '' ? $composed['display'] : ($street !== '' ? $street : $ownDisplay);
    if ($city !== '' && $display !== '' && stripos($display, $city) === false) {
        $display .= ', ' . $city;
    }
    // Namnet har hamnat i adressen: visa det som namn om kontakten saknar ett riktigt namn. Ingen DB-skrivning.
    $addressName = (string) ($composed['name'] ?? '');
    if ($addressName === '') {
        $addressName = (string) ($parts['name'] ?? '');
    }
    $nameReal = function_exists('flow_name_address_name_real') ? flow_name_address_name_real($name) : $name !== '';
    if ($addressName !== '' && !$nameReal) {
        $name = $addressName;
        $ownName = '';
    }
    return $finish([
        'linked' => true,
        'name' => $name !== '' ? $name : $ownName,
        'email' => $email !== '' ? $email : flow_reminder_email($row),
        'phone' => $phone !== '' ? $phone : flow_reminder_phone($row),
        'street' => $street,
        'postal' => $postal,
        'city' => $city,
        'display' => $display,
    ]);
}
