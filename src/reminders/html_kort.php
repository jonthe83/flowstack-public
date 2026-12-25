<?php

declare(strict_types=1);

/**
 * Format och HTML för kortets kontaktrader, chips och formulär.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_format_phone_display(string $phone): string
{
    $raw = trim($phone);
    if ($raw === '') {
        return '';
    }
    $digits = preg_replace('/\D+/', '', $raw) ?? '';
    if (str_starts_with($digits, '46') && strlen($digits) === 11) {
        $digits = '0' . substr($digits, 2);
    }
    if (strlen($digits) === 10) {
        return substr($digits, 0, 3) . ' ' . substr($digits, 3, 3) . ' ' . substr($digits, 6, 2) . ' ' . substr($digits, 8);
    }
    return $raw;
}

function flow_reminder_card_due(array $row, bool $open = false): string
{
    if (!empty($row['completed_at'])) {
        $short = flow_format_due_short($row['due_at'] ?? $row['completed_at'] ?? null);
        return $short !== '' ? $short : 'klar';
    }
    return flow_format_due($row['due_at'] ?? null);
}

function flow_format_due_short(?string $dueAt): string
{
    if (!$dueAt) {
        return '';
    }
    static $tz = null;
    static $tzName = '';
    $name = date_default_timezone_get();
    if (!$tz instanceof DateTimeZone || $tzName !== $name) {
        $tz = new DateTimeZone($name);
        $tzName = $name;
    }
    $dt = new DateTimeImmutable($dueAt, $tz);
    return $dt->format('j') . '/' . $dt->format('n');
}

function flow_tel_href(string $phone): string
{
    return 'tel:' . flow_phone_href_number($phone);
}

function flow_short_email(string $email, int $max = 20): string
{
    $email = trim($email);
    if ($email === '') {
        return '';
    }
    $len = function_exists('mb_strlen') ? mb_strlen($email, 'UTF-8') : strlen($email);
    if ($len <= $max) {
        return $email;
    }
    $at = strrpos($email, '@');
    if ($at === false) {
        $cut = function_exists('mb_substr') ? mb_substr($email, 0, max(1, $max - 1), 'UTF-8') : substr($email, 0, max(1, $max - 1));
        return $cut . '…';
    }
    $local = substr($email, 0, $at);
    $domain = substr($email, $at + 1);
    $keep = max(1, $max - strlen($domain) - 2);
    if (strlen($local) > $keep) {
        $slice = function_exists('mb_substr') ? mb_substr($local, 0, max(1, $keep - 1), 'UTF-8') : substr($local, 0, max(1, $keep - 1));
        $local = $slice . '…';
    }
    $out = $local . '@' . $domain;
    $outLen = function_exists('mb_strlen') ? mb_strlen($out, 'UTF-8') : strlen($out);
    if ($outLen > $max) {
        $start = function_exists('mb_substr') ? mb_substr($email, 0, 2, 'UTF-8') : substr($email, 0, 2);
        return $start . '@…';
    }
    return $out;
}

/**
 * E-post och telefon för kortets rad. Kontaktens värde går först: kontaktpersonen (flaggad ägare),
 * sedan första ägare som har uppgiften. Saknas den på kontakten visas påminnelsens egen.
 * flow_kontakt_row_email/phone ger tomt när kontaktpersonen saknar uppgiften, även om en annan
 * ägare på samma kontakt har den. Bara för visning: utskick och shown_customer ändras inte.
 *
 * @param array<string, mixed> $row
 * @param array{email:string,phone:string} $view
 * @return array{email:string,phone:string}
 */
function flow_reminder_contact_line_values(array $row, array $view): array
{
    $email = (string) $view['email'];
    $phone = (string) $view['phone'];
    $contact = flow_reminder_linked_contact($row);
    if (!is_array($contact)) {
        return ['email' => $email, 'phone' => $phone];
    }
    $contactEmail = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    $contactPhone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '';
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        if ($contactEmail === '') {
            $contactEmail = flow_kontakt_email((string) ($owner['email'] ?? ''));
        }
        if ($contactPhone === '') {
            $contactPhone = flow_kontakt_phone((string) ($owner['phone'] ?? ''));
        }
    }

    return [
        'email' => $contactEmail !== '' ? $contactEmail : $email,
        'phone' => $contactPhone !== '' ? $contactPhone : $phone,
    ];
}

function flow_contact_line_html(array $row, bool $open = false): string
{
    $view = flow_reminder_shown_customer($row);
    $values = flow_reminder_contact_line_values($row, $view);
    $phone = $values['phone'];
    $email = $values['email'];
    // Formuläret förifylls med påminnelsens visade värden, inte kontaktens: Spara ska inte kopiera in kontaktens uppgifter.
    $formPhone = (string) $view['phone'];
    $formEmail = (string) $view['email'];
    if ($phone === '' && $email === '' && !$open) {
        return '';
    }
    $id = (int) ($row['id'] ?? 0);
    $listAction = flow_reminders_url(['open' => $id > 0 ? $id : null]);
    $short = $email !== '' ? flow_short_email($email) : '';
    ob_start();
    ?>
    <div class="contact-line" x-apple-data-detectors="false">
        <div class="contact-show">
            <div class="contact-phone">
                <a class="contact-digits" href="<?= $phone !== '' ? e(flow_tel_href($phone)) : '#' ?>" data-js="tel"<?= $phone === '' ? ' hidden' : '' ?>><?= e($phone !== '' ? flow_format_phone_display($phone) : $phone) ?></a>
            </div>
            <button type="button" class="contact-pen" data-js="contact-edit" aria-label="Redigera kontakt"<?= $open ? '' : ' hidden' ?>>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/>
                    <path d="m15 5 4 4"/>
                </svg>
            </button>
            <span class="contact-epost"<?= $email === '' ? ' hidden' : '' ?>><span class="contact-epost-label">E-post</span> <a class="contact-mail" href="<?= $email !== '' ? e(flow_mailto_href($email)) : '#' ?>" data-js="mail"><?= e($email) ?></a></span>
        </div>
        <form class="contact-edit-form" method="post" action="<?= e($listAction) ?>" data-js="contact-form" novalidate hidden>
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="reminder.update">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input class="contact-edit-phone" type="tel" name="phone" value="<?= e($formPhone) ?>" placeholder="Telefon" autocomplete="tel" inputmode="tel">
            <input class="contact-edit-email" type="email" name="email" value="<?= e($formEmail) ?>" placeholder="E-post" autocomplete="email">
            <button type="submit" class="contact-edit-save">Spara</button>
            <p class="contact-edit-error" data-js="contact-error" role="alert" hidden></p>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

function flow_reminder_due_chip(array $row, string $actionUrl): string
{
    $id = (int) ($row['id'] ?? 0);
    $due = flow_format_due($row['due_at'] ?? null);
    $overdue = empty($row['completed_at']) && !empty($row['due_at']) && $row['due_at'] < flow_now();
    ob_start();
    ?>
    <form class="due-form item-due<?= $overdue ? ' is-late' : '' ?>" method="post" action="<?= e($actionUrl) ?>" data-js="due">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="reminder.due">
        <input type="hidden" name="id" value="<?= $id ?>">
        <span class="due<?= $due === '' ? ' is-empty' : '' ?>"><?= e($due) ?></span>
        <span class="due-pick">
        <button type="button" class="due-clock" aria-label="Välj tid">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="5" width="18" height="16" rx="2"/>
                <path d="M16 3v4M8 3v4M3 11h18"/>
            </svg>
            <span class="due-clock-t">Välj tid</span>
        </button>
        <input class="due-input" type="date" name="due_at" value="<?= e(flow_due_input_value($row['due_at'] ?? null)) ?>">
        </span>
    </form>
    <?php
    return ob_get_clean();
}

function flow_snooze_forms(int $id, string $actionUrl, array $row = []): string
{
    $buttons = [
        '2h' => '2 tim',
        '2d' => '2 dagar',
        '1w' => '1 vecka',
    ];
    ob_start();
    echo '<div class="snooze">';
    foreach ($buttons as $by => $label) {
        ?>
        <form method="post" action="<?= e($actionUrl) ?>" data-js="snooze">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="reminder.snooze">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="by" value="<?= e($by) ?>">
            <button type="submit"><?= e($label) ?></button>
        </form>
        <?php
    }
    if ($row !== []) {
        echo flow_reminder_due_chip($row, $actionUrl);
    }
    echo '</div>';
    return ob_get_clean();
}

function flow_reminder_who_current(array $row): string
{
    $names = flow_assignees_from_row($row);
    return trim((string) ($names[0] ?? ''));
}

function flow_reminder_who_html(array $row, string $listAction): string
{
    $company = flow_normalize_company($row['company'] ?? null) ?? flow_selected_company();
    $names = flow_company_names($company);
    $otherOffice = flow_company_other($company);
    foreach ($otherOffice === '' ? [] : flow_company_names($otherOffice) as $otherName) {
        if (!in_array($otherName, $names, true)) {
            $names[] = $otherName;
        }
    }
    $current = flow_reminder_who_current($row);
    $id = (int) ($row['id'] ?? 0);
    if ($names === []) {
        return '';
    }
    ob_start();
    $person = ($current !== '' && function_exists('flow_person_by_name'))
        ? flow_person_by_name($current, $company)
        : null;
    $resolved = is_array($person) ? trim((string) ($person['name'] ?? $current)) : $current;
    echo '<p class="item-who-label">Ansvarig</p>';
    echo '<div class="item-who-row" role="group" aria-label="Ansvarig">';
    foreach ($names as $name) {
        $on = $resolved !== '' && strcasecmp($resolved, $name) === 0;
        ?>
        <form class="item-who-form" method="post" action="<?= e($listAction) ?>" data-js="who">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="reminder.who">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="company" value="<?= e((string) $company) ?>">
            <input type="hidden" name="who" value="<?= e($name) ?>">
            <input type="hidden" name="assignee" value="<?= e($name) ?>">
            <button type="submit" class="item-who-chip<?= $on ? ' is-on' : '' ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"><?= e($name) ?></button>
        </form>
        <?php
    }
    echo '</div>';
    return ob_get_clean();
}

function flow_reminder_tag_form_html(array $row, string $listAction, string $tag, string $idPrefix = ''): string
{
    $tags = flow_parse_tags($row['tags'] ?? []);
    $id = (int) ($row['id'] ?? 0);
    $on = in_array($tag, $tags, true);
    $need = '';
    if ($tag === 'vunnen' && function_exists('flow_ordrar_vunnen_need_label')) {
        $need = flow_ordrar_vunnen_need_label($row, $on);
    }
    $blocked = $need !== '';
    $refusal = '';
    if ($blocked) {
        $refusal = str_starts_with($need, 'Ordern skapades inte') ? $need : 'Ordern skapades inte. ' . $need;
    }
    $formId = $idPrefix . 'tagf-' . substr(hash('sha256', $tag), 0, 8) . '-' . $id;
    ob_start();
    ?>
    <form id="<?= e($formId) ?>" class="tag-toggle" method="post" action="<?= e($listAction) ?>"<?= $tag === 'vunnen' ? ' data-js="vunnen"' : ' data-js="tag"' ?><?php if ($blocked): ?> data-vunnen-need="<?= e($refusal) ?>"<?php endif; ?>>
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="reminder.tag">
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="tag" value="<?= e($tag) ?>">
        <button type="submit" form="<?= e($formId) ?>" class="tag-chip<?= $tag === 'vunnen' ? ' is-primary' : '' ?><?= $on ? ' is-on' : '' ?>"<?php if ($blocked): ?> title="<?= e($refusal) ?>" aria-describedby="<?= e($idPrefix) ?>vunnen-need-<?= $id ?>"<?php endif; ?>>#<?= e($tag) ?></button>
        <?php if ($blocked): ?>
            <p class="vunnen-need" id="<?= e($idPrefix) ?>vunnen-need-<?= $id ?>" role="alert"><?= e($refusal) ?></p>
        <?php endif; ?>
    </form>
    <?php
    return ob_get_clean();
}

function flow_reminder_tags_html(array $row, string $listAction, bool $hidden = false, array $skip = [], string $idPrefix = ''): string
{
    $id = (int) ($row['id'] ?? 0);
    ob_start();
    echo '<div class="tag-chips tag-pick" id="' . e($idPrefix) . 'tag-pick-' . $id . '"' . ($hidden ? ' hidden' : '') . '>';
    foreach (flow_reminder_tag_choices() as $tag) {
        if (in_array($tag, $skip, true)) {
            continue;
        }
        echo flow_reminder_tag_form_html($row, $listAction, $tag, $idPrefix);
    }
    echo '</div>';
    return ob_get_clean();
}

function flow_reminder_booking_hit(array $row): array
{
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole()) {
        $view = flow_reminder_shown_customer($row);
        $address = trim((string) ($view['display'] ?? ''));
        if ($address === '' && function_exists('flow_reminder_address_source')) {
            $address = flow_reminder_address_source($row);
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'name' => $view['name'],
            'email' => $view['email'],
            'phone' => $view['phone'],
            'address' => $address,
            'notes' => flow_reminder_display_note($row),
            'assignee' => flow_reminder_who_current($row),
        ];
    }
    $linked = function_exists('flow_reminder_linked_contact') ? flow_reminder_linked_contact($row) : null;
    if (is_array($linked) && function_exists('flow_adress_region_placeholder_kind') && flow_adress_region_placeholder_kind(
        (string) ($linked['postal_code'] ?? ''),
        (string) ($linked['city'] ?? ''),
        (string) ($linked['street'] ?? ''),
        $linked
    ) !== '') {
        $view = flow_reminder_shown_customer($row);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'contact_id' => trim((string) ($row['contact_id'] ?? '')),
            'name' => $view['name'],
            'email' => $view['email'],
            'phone' => $view['phone'],
            'address' => flow_reminder_placeholder_sheet_address($row),
            'postal' => '',
            'city' => '',
            'notes' => flow_reminder_display_note($row),
            'assignee' => flow_reminder_who_current($row),
        ];
    }
    $view = flow_reminder_shown_customer($row);
    $street = (string) ($view['street'] ?? '');
    $postal = (string) ($view['postal'] ?? '');
    $city = (string) ($view['city'] ?? '');
    if ($street === '' && function_exists('flow_adress_region_pair_kind') && flow_adress_region_pair_kind($postal, $city) !== '') {
        $postal = '';
        $city = '';
    } elseif ($postal !== '' && function_exists('flow_ordrar_format_postnummer')) {
        $postal = flow_ordrar_format_postnummer($postal);
    } elseif (preg_match('/^\d{5}$/', $postal) === 1) {
        $postal = substr($postal, 0, 3) . ' ' . substr($postal, 3);
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        'name' => $view['name'],
        'email' => $view['email'],
        'phone' => $view['phone'],
        'address' => $street,
        'postal' => $postal,
        'city' => $city,
        'notes' => flow_reminder_display_note($row),
        'assignee' => flow_reminder_who_current($row),
    ];
}

function flow_reminder_calendar_btn_html(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !function_exists('flow_bookings_url')) {
        return '';
    }
    $href = flow_bookings_url(['from_reminder' => $id]);
    return '<div class="item-cal-row"><a class="item-cal-btn tap44" href="' . e($href) . '" data-js="reminder-book">' . e(flow_copy('boka tid i kalendern', 'Boka tid i kalendern')) . '</a></div>';
}

function flow_reminder_more_html(array $row, string $listAction, string $created = '', string $due = ''): string
{
    $id = (int) ($row['id'] ?? 0);
    $panelId = 'item-more-' . $id;
    // Inkomstdatumet är .item-arrived under knapparna. Samma d/m här blev en andra
    // rad nere till höger på det öppna kortet.
    unset($created);
    ob_start();
    ?>
    <div class="item-foot">
        <div class="item-tags-head">
            <button type="button" class="item-tags-toggle tap44" data-js="toggle-tags" aria-expanded="false" aria-controls="<?= e($panelId) ?>"><span>Visa mer</span><svg class="item-tags-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
            <p class="item-created" hidden></p>
        </div>
        <div class="item-more-panel" id="<?= e($panelId) ?>" hidden>
            <?php // Verktygen ligger i panelen bakom Visa mer på både mobil och dator. Under 920 px ligger kundkortet kvar under dem i samma panel. ?>
            <div class="item-more-tools">
                <?= flow_reminder_calendar_btn_html($row) ?>
                <?php // Mobil (≤ 600 px): kundkortet läses först när man trycker här. Dold på dator. ?>
                <button type="button" class="item-kk-link tap44" data-js="show-kk" aria-expanded="false" aria-controls="<?= e($panelId) ?>-kk"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg><span>Visa kontaktkort</span></button>
                <?= flow_reminder_tags_html($row, $listAction, false) ?>
                <?= flow_reminder_who_html($row, $listAction) ?>
                <?php // window.confirm: fältet name="confirm" skuggar confirm() i inline-handlern. ?>
                <form class="item-trash" method="post" action="<?= e($listAction) ?>" data-js="reminder-trash" onsubmit="return window.confirm('Radera den här påminnelsen? Den flyttas till papperskorgen och kan återställas.');">
                    <?= flow_csrf_field() ?>
                    <input type="hidden" name="action" value="reminder.trash">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="confirm" value="1">
                    <button type="submit" class="item-trash-btn"><svg class="item-trash-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/></svg><span>Radera påminnelse</span></button>
                </form>
            </div>
            <?php // Mobil: kundkortet (samma block som lagret på dator) läses hit när Visa mer öppnas. ?>
            <div class="item-more-kk" id="<?= e($panelId) ?>-kk" data-js="item-kk" data-id="<?= $id ?>">
                <h3 class="kk-mhead"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><?= e(flow_copy('Kundkort', 'Kontaktkort')) ?></h3>
                <div class="kk-mbody" data-js="item-kk-body"></div>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

function flow_reminder_call_link(string $phone, bool $done): string
{
    if ($phone === '' || $done) {
        return '';
    }
    return '<a class="item-call" href="' . e(flow_tel_href($phone)) . '" data-js="tel" aria-label="Ring ' . e(flow_format_phone_display($phone)) . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384"/></svg></a>';
}

/**
 * Produktkod från rubrik och taggar. Samma ordning som flow_inkorg_reminder_offer.
 * Påminnelser laddar inte inkorg_auto, så träffen räknas här.
 */
function flow_reminder_desk_offer(array $row): string
{
    if (function_exists('flow_inkorg_reminder_offer')) {
        return flow_inkorg_reminder_offer($row);
    }
    $direct = trim((string) ($row['product'] ?? ''));
    if ($direct !== '') {
        $code = flow_reminder_product_code($direct);
        if (in_array($code, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            return $code;
        }
    }
    $tags = $row['tags'] ?? '';
    if (is_array($tags)) {
        $tags = implode(' ', array_map('strval', $tags));
    }
    $hay = mb_strtolower(trim((string) ($row['title'] ?? '') . ' ' . (string) $tags));
    $flat = str_replace([' ', '_', '-'], '', $hay);
    if (str_contains($flat, 'sol+batteri') || preg_match('/sol(?:celler)?\s*(?:\+|och|plus)\s*batter/u', $hay) === 1) {
        return 'sol+batteri';
    }
    if (preg_match('/solcell/u', $hay) === 1) {
        return 'sol';
    }
    if (preg_match('/batter/u', $hay) === 1) {
        return 'batteri';
    }
    if (preg_match('/elbil|laddbox|laddare/u', $hay) === 1) {
        return 'laddbox';
    }

    return '';
}

/** Skrivbordets listrad, samma uppställning som inkorgen. Dold under 900px. */
function flow_reminder_desk_badge(array $row): string
{
    $offer = flow_reminder_desk_offer($row);
    if ($offer === 'sol+batteri') {
        return 'Sol+batteri';
    }
    if (function_exists('flow_inkorg_list_offer_label')) {
        return flow_inkorg_list_offer_label($offer);
    }

    return '';
}

function flow_reminder_desk_face_html(array $row): string
{
    $view = function_exists('flow_reminder_shown_customer') ? flow_reminder_shown_customer($row) : [];
    $name = flow_reminder_trim_sep(trim((string) ($view['name'] ?? '')));
    $street = flow_reminder_trim_sep(trim((string) ($view['street'] ?? '')));
    $city = flow_reminder_trim_sep(trim((string) ($view['city'] ?? '')));
    $place = function_exists('flow_inkorg_fast_place_line')
        ? flow_inkorg_fast_place_line($street, $city)
        : trim($street . ($street !== '' && $city !== '' ? ', ' : '') . $city);
    $subject = trim((string) ($row['title'] ?? ''));
    $failCase = flow_reminder_contact_fail_case($row);
    if ($failCase !== null) {
        $name = $name !== '' ? $name : $failCase['name'];
        $subject = $failCase['subject'] !== '' ? $failCase['subject'] : $subject;
    }
    $preview = trim((string) preg_replace('/\s+/u', ' ', strip_tags(flow_reminder_notes_text($row))));
    if (mb_strlen($preview) > 280) {
        $preview = rtrim(mb_substr($preview, 0, 280));
    }
    if ($subject !== '' && $name !== '' && function_exists('flow_name_address_split_trailing_name')) {
        $subjectSplit = flow_name_address_split_trailing_name($subject);
        if ($subjectSplit['name'] !== '' && strcasecmp($subjectSplit['name'], $name) === 0) {
            $subject = $subjectSplit['rest'];
        }
    }
    // Titeln som bara upprepar adressen visas inte en gång till under adressraden.
    if ($subject !== '' && $place !== '' && strcasecmp(flow_reminder_trim_sep($subject), $place) === 0) {
        $subject = '';
    }
    $badge = flow_reminder_desk_badge($row);
    $done = !empty($row['completed_at']);
    $when = $done && function_exists('flow_reminder_card_due')
        ? flow_reminder_card_due($row, false)
        : (function_exists('flow_format_due_short') ? flow_format_due_short($row['due_at'] ?? null) : '');
    $html = '<div class="pam-ix">';
    $html .= '<div class="pam-ix-l1"><span class="pam-ix-nm">' . e($name !== '' ? $name : '(okänd)') . '</span>';
    if ($when !== '') {
        $over = !$done && function_exists('flow_reminder_is_late') && flow_reminder_is_late($row);
        $html .= '<span class="pam-ix-dt"' . ($over ? ' data-over="1"' : '') . '>' . e($when) . '</span>';
    }
    $html .= '</div>';
    if ($place !== '') {
        $html .= '<div class="pam-ix-addr">' . e($place) . '</div>';
    }
    if ($badge !== '' || $subject !== '') {
        $html .= '<div class="pam-ix-l2">';
        if ($badge !== '') {
            $html .= '<span class="pam-ix-prod">' . e($badge) . '</span>';
        }
        if ($subject !== '') {
            $html .= '<span class="pam-ix-sub">' . e($subject) . '</span>';
        }
        $html .= '</div>';
    }
    if ($preview !== '') {
        $html .= '<div class="pam-ix-pre">' . e($preview) . '</div>';
    }
    $html .= '</div>';

    return $html;
}
