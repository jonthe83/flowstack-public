<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
require_once __DIR__ . '/ordrar_parts.php';
flow_deny_if_direct(__FILE__);

/**
 * Goodwill / Inbyte på en order.
 *
 * Fortnox-metod (kreditfaktura, efter att den vanliga fakturan skapats):
 * 1. Läs debetfakturans Booked. En nyskapad faktura är inte bokförd, och
 *    Fortnox krediterar bara bokförda fakturor. Obokad faktura går därför
 *    direkt till den fristående krediten (steg 3). Ingen faktura bokförs
 *    automatiskt.
 * 2. Bokförd faktura, första utbetalningen: PUT /3/invoices/{debet}/credit.
 *    Det skapar en kopia och sätter CreditInvoiceReference. Fortnox tillåter
 *    en sådan kredit per debetfaktura. Därefter tas kreditfakturans
 *    skattereduktioner bort (DELETE /taxreductions/{id} där ReferenceNumber
 *    är kreditfakturan) innan raderna skrivs om till en negativ rad.
 *    Debetfakturan och dess ROT/grön teknik rörs inte.
 * 3. Obokad faktura, och varje ytterligare utbetalning på en bokförd faktura,
 *    skapas med POST /3/invoices: samma negativa rad,
 *    ExternalInvoiceReference1 = debetfakturan. Inget dokument bokförs.
 * Raden läser debetfakturan (GET /3/invoices/{n}) och kopierar konto, moms
 * och artikel från huvudprodukten (Batteri, Solceller eller Laddbox).
 * Framkörning, ROT och andra tjänsterader används inte. Beloppet är
 * utbetalningen inklusive moms, uttryckt på samma sätt som produktadens pris.
 * Kontonummer skickas inte till Fortnox.
 *
 * Idempotens: kreditnumret sparas med af_purchase_patch innan raderna
 * justeras. Det är en databastransaktion med radlås (MySQL: SELECT … FOR
 * UPDATE) eller orderlagrets lås i JSON-läge. Ett nytt försök eller Försök
 * igen ser det sparade numret och anropar inte PUT /credit igen. Om
 * debetfakturan redan har en CreditInvoiceReference som inte hör till en
 * annan utbetalning adopteras den i stället för att skapa en ny.
 */

function af_ordrar_payout_types(): array
{
    return [
        'inbyte' => 'Inbyte',
        'goodwill' => 'Goodwill',
    ];
}

function af_ordrar_payout_digits(string $value): string
{
    return preg_replace('/\D+/', '', $value) ?? '';
}

function af_ordrar_payout_safe_error(string $message): string
{
    $message = trim($message);
    if ($message === '') {
        return '';
    }
    $message = af_ordrar_payout_mask_note($message);
    if (function_exists('flow_fortnox_mask_log_text')) {
        $message = flow_fortnox_mask_log_text($message);
    } elseif (function_exists('flow_log_mask_text')) {
        $message = flow_log_mask_text($message);
        $message = preg_replace('/"(AccountNumber|account|konto)"\s*:\s*"?\d{3,12}"?/i', '"$1":"****"', $message) ?? $message;
        $message = preg_replace('/\b(AccountNumber|account|konto)\b\s*[:=]?\s*\d{3,12}\b/i', '$1 ****', $message) ?? $message;
        $message = preg_replace('/\d{7,}/', '****', $message) ?? $message;
    }
    if (function_exists('mb_substr')) {
        return mb_substr($message, 0, 240);
    }
    return substr($message, 0, 240);
}

/** @return array<string,mixed> */
function af_ordrar_payout_normalize(array $payout): array
{
    $type = strtolower(trim((string) ($payout['type'] ?? '')));
    if (!isset(af_ordrar_payout_types()[$type])) {
        $type = '';
    }
    $status = trim((string) ($payout['status'] ?? 'sparad'));
    if (!in_array($status, ['sparad', 'krediterad', 'kreditering misslyckades'], true)) {
        $status = 'sparad';
    }
    $via = trim((string) ($payout['fortnox_credit_via'] ?? ''));
    if ($via !== 'credit' && $via !== 'post') {
        $via = '';
    }
    $out = [
        'id' => trim((string) ($payout['id'] ?? '')),
        'type' => $type,
        'amount' => (int) round((float) ($payout['amount'] ?? 0)),
        'clearing' => af_ordrar_payout_digits((string) ($payout['clearing'] ?? '')),
        'account' => af_ordrar_payout_digits((string) ($payout['account'] ?? '')),
        'status' => $status,
        'fortnox_credit' => trim((string) ($payout['fortnox_credit'] ?? '')),
        'fortnox_credit_via' => $via,
        'error' => af_ordrar_payout_safe_error((string) ($payout['error'] ?? '')),
        'inbyte_objekt' => $type === 'inbyte' ? af_ordrar_payout_objekt_text((string) ($payout['inbyte_objekt'] ?? '')) : '',
    ];
    // Utbetalningssätt (swish | konto). Nyckeln finns bara när den är satt, så kunder utan Swish får samma rader som förut.
    $method = af_ordrar_payout_method_clean((string) ($payout['method'] ?? ''));
    if ($method !== '') {
        $out['method'] = $method;
    }

    return $out;
}

/** Köpeobjektet för Inbyte (fritext): styrtecken bort, högst 60 tecken. Tomt förblir tomt (standardvärdet sätts av af_ordrar_payout_clean_objekt). */
function af_ordrar_payout_objekt_text(string $value): string
{
    $value = trim(preg_replace('/[\x00-\x1f\x7f]/u', ' ', $value) ?? '');
    $value = function_exists('mb_substr') ? mb_substr($value, 0, 60, 'UTF-8') : substr($value, 0, 60);

    return trim($value);
}

/** Köpeobjektet med standardvärdet «Laddbox» när fältet är tomt. */
function af_ordrar_payout_clean_objekt(string $value): string
{
    $value = af_ordrar_payout_objekt_text($value);

    return $value !== '' ? $value : 'Laddbox';
}

/**
 * Swish för Inbyte (del payout_swish, bara kunder som registrerar den; i dag Flow). Utan delen: sant aldrig, Inbyte är kreditfaktura som förut.
 */
function af_ordrar_payout_swish_enabled(): bool
{
    return af_ordrar_swish_part('enabled') === true;
}

/** Utbetalningssättet som ett giltigt värde: 'swish', 'konto' eller '' (inte satt). */
function af_ordrar_payout_method_clean(string $value): string
{
    $value = strtolower(trim($value));

    return in_array($value, ['swish', 'konto'], true) ? $value : '';
}

/**
 * Utbetalningssättet för raden i formuläret: 'swish' (förval) eller 'konto'. Kund utan Swish och Goodwill: alltid 'konto'
 * (kontofältet visas som förut). Rad utan sparat sätt: konto om den har kontonummer, annars Swish.
 */
function af_ordrar_payout_method(array $payout): string
{
    if (!af_ordrar_payout_swish_enabled() || (string) ($payout['type'] ?? '') === 'goodwill') {
        return 'konto';
    }
    $method = af_ordrar_payout_method_clean((string) ($payout['method'] ?? ''));
    if ($method !== '') {
        return $method;
    }

    return (trim((string) ($payout['clearing'] ?? '')) !== '' || trim((string) ($payout['account'] ?? '')) !== '') ? 'konto' : 'swish';
}

/** Betalas den här utbetalningen ut med Swish (Inbyte hos kund med delen)? Goodwill aldrig, och inte heller «Utbetalning till konto». */
function af_ordrar_payout_uses_swish(array $payout): bool
{
    if ((string) ($payout['type'] ?? '') !== 'inbyte') {
        return false;
    }
    if (af_ordrar_payout_method_clean((string) ($payout['method'] ?? '')) === 'konto') {
        return false;
    }
    // Äldre Inbyte som redan hanterats med kreditfaktura i Fortnox (krediterad, misslyckad kreditering eller kreditnummer) ligger kvar
    // i kreditflödet. Annars skulle Swish betala ut samma Inbyte en gång till. Swish-flödet ändrar aldrig payoutens status.
    if (trim((string) ($payout['fortnox_credit'] ?? '')) !== ''
        || in_array((string) ($payout['status'] ?? ''), ['krediterad', 'kreditering misslyckades'], true)) {
        return false;
    }

    return af_ordrar_payout_swish_enabled();
}

/**
 * Skickar orderns Inbyte-utbetalningar med Swish (i stället för kreditfaktura). Kastar aldrig: utfallet, även fel och
 * valideringsfel, loggas på orderns Swish-post (status ERROR med svensk orsak) av kundens del. onlyId '' = alla.
 */
function af_ordrar_payouts_swish_dispatch(array $row, string $onlyId): void
{
    if (!af_ordrar_payout_swish_enabled()) {
        return;
    }
    foreach (af_ordrar_payouts($row) as $payout) {
        if ($onlyId !== '' && (string) ($payout['id'] ?? '') !== $onlyId) {
            continue;
        }
        if ((int) ($payout['amount'] ?? 0) <= 0 || !af_ordrar_payout_uses_swish($payout)) {
            continue;
        }
        try {
            af_ordrar_swish_part('send', $row, $payout);
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('ordrar', 'Swish-utbetalning misslyckades: ' . af_ordrar_payout_safe_error($e->getMessage()));
            }
        }
    }
}

/** Fritextrutan för köpeobjektet (visas bara för Inbyte, standard Laddbox). Tom för kund utan Swish. */
function af_ordrar_payout_swish_objekt_html(string $idx, array $payout, bool $locked): string
{
    if (!af_ordrar_payout_swish_enabled()) {
        return '';
    }
    $isInbyte = (string) ($payout['type'] ?? '') === 'inbyte';
    $value = af_ordrar_payout_clean_objekt((string) ($payout['inbyte_objekt'] ?? ''));

    return '<label class="flow-pay-objekt" data-flow-pay-objekt' . ($isInbyte ? '' : ' style="display:none"') . '><span>Köpeobjekt (Inbyte)</span>'
        . '<input type="text" maxlength="60" autocomplete="off" spellcheck="false" name="payout_objekt[' . e($idx) . ']" value="' . e($value) . '"' . ($locked ? ' readonly' : '') . '></label>';
}

/**
 * Valet «Betala ut via Swish» / «Utbetalning till konto» (samma segment som Typ). Tomt för kund utan Swish.
 * Dolt för Goodwill (betalas aldrig med Swish). Raden får Swish som förval.
 */
function af_ordrar_payout_method_html(string $idx, array $payout, bool $locked): string
{
    if (!af_ordrar_payout_swish_enabled()) {
        return '';
    }
    $current = af_ordrar_payout_method($payout);
    $hide = (string) ($payout['type'] ?? '') === 'goodwill';
    $html = '<div class="flow-pay-method" data-flow-pay-method' . ($hide ? ' style="display:none"' : '') . '><span class="v3-lbl">Utbetalning</span>'
        . '<div class="v3-seg flow-pay-mseg" role="radiogroup" aria-label="Utbetalningssätt">';
    foreach (['swish' => 'Betala ut via Swish', 'konto' => 'Utbetalning till konto'] as $value => $label) {
        $on = $current === $value;
        $name = $locked ? '' : ' name="payout_method[' . e($idx) . ']"';
        $html .= '<label class="v3-seg-opt' . ($on ? ' is-on' : '') . '"><input type="radio"' . $name . ' value="' . e($value) . '"' . ($on ? ' checked' : '') . ($locked ? ' disabled' : '') . '><span>' . e($label) . '</span></label>';
    }

    return $html . '</div></div>';
}

/**
 * Kontofältet för raden. Kund med Swish: dolt (och inte postat) när «Betala ut via Swish» gäller, visas när
 * «Utbetalning till konto» väljs. Kund utan Swish: som förut.
 */
function af_ordrar_payout_konto_row_field(string $idx, array $payout, bool $reveal): string
{
    $html = af_ordrar_payout_konto_field('payout_konto[' . $idx . ']', $payout, $reveal);
    if (!af_ordrar_payout_swish_enabled()) {
        return $html;
    }
    $hidden = af_ordrar_payout_method($payout) === 'swish';
    $html = preg_replace('/^<label>/', '<label data-flow-pay-konto' . ($hidden ? ' style="display:none"' : '') . '>', $html, 1) ?? $html;

    return $hidden ? preg_replace('/<input /', '<input disabled ', $html, 1) ?? $html : $html;
}

/** @return list<array<string,mixed>> */
function af_ordrar_payouts(array $row): array
{
    $raw = $row['payouts'] ?? null;
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $payout) {
        if (!is_array($payout)) {
            continue;
        }
        $norm = af_ordrar_payout_normalize($payout);
        if ($norm['id'] === '') {
            continue;
        }
        // Äldre Inbyte utan sparat sätt: med kontonummer är det «Utbetalning till konto», annars Swish. Har ordern redan en
        // aktiv Swish-utbetalning (låst) ligger raden kvar på Swish så att den aldrig betalas en gång till via kreditflödet.
        if (!isset($norm['method']) && $norm['type'] === 'inbyte' && af_ordrar_payout_swish_enabled()) {
            $hasKonto = $norm['clearing'] !== '' || $norm['account'] !== '';
            $norm['method'] = ($hasKonto && af_ordrar_swish_part('locked', $row, $norm) !== true) ? 'konto' : 'swish';
        }
        $out[] = $norm;
    }
    return $out;
}

function af_ordrar_payouts_posted(array $input): bool
{
    if (array_key_exists('payouts_form', $input)) {
        return true;
    }
    foreach (['payout_id', 'payout_type', 'payout_amount', 'payout_clearing', 'payout_account', 'payout_konto'] as $key) {
        if (array_key_exists($key, $input)) {
            return true;
        }
    }
    return false;
}

function af_ordrar_payout_account_error(string $clearing, string $account): string
{
    if ($clearing === '' && $account === '') {
        return '';
    }
    if ($clearing === '' || $account === '') {
        return 'Fyll i både clearingnummer och kontonummer, eller lämna båda tomma.';
    }
    $clearingLen = strlen($clearing);
    if ($clearingLen < 4 || $clearingLen > 5) {
        return 'Clearingnummer ska vara 4–5 siffror. Swedbank är 5 siffror och börjar med 8.';
    }
    if ($clearingLen === 5 && !str_starts_with($clearing, '8')) {
        return 'Ett clearingnummer med 5 siffror ska börja med 8 (Swedbank).';
    }
    $accountLen = strlen($account);
    if ($accountLen < 7 || $accountLen > 12) {
        return 'Kontonummer ska vara 7–12 siffror.';
    }
    return '';
}

/**
 * Ett fält «Clearing- och kontonummer» till clearing + konto.
 * Första kommatecknet eller mellanslaget skiljer. Swedbank skrivs 8xxx-x.
 * Mellanslag och bindestreck i kontot räknas inte som siffror.
 *
 * @return array{clearing:string,account:string}
 */
function af_ordrar_payout_parse_konto(string $raw): array
{
    $raw = str_replace("\xc2\xa0", ' ', trim($raw));
    if ($raw === '') {
        return ['clearing' => '', 'account' => ''];
    }
    $comma = strpos($raw, ',');
    $space = strpos($raw, ' ');
    $split = null;
    if ($comma !== false && ($space === false || $comma < $space)) {
        $split = $comma;
    } elseif ($space !== false) {
        $split = $space;
    }
    if ($split !== null) {
        return [
            'clearing' => af_ordrar_payout_digits(substr($raw, 0, $split)),
            'account' => af_ordrar_payout_digits(substr($raw, $split + 1)),
        ];
    }
    if (preg_match('/^(8\d{3})-(\d)(?:[^0-9](.*))?$/', $raw, $swed) === 1) {
        return [
            'clearing' => $swed[1] . $swed[2],
            'account' => af_ordrar_payout_digits($swed[3] ?? ''),
        ];
    }
    $hyphen = strpos($raw, '-');
    if ($hyphen !== false) {
        return [
            'clearing' => af_ordrar_payout_digits(substr($raw, 0, $hyphen)),
            'account' => af_ordrar_payout_digits(substr($raw, $hyphen + 1)),
        ];
    }
    $digits = af_ordrar_payout_digits($raw);
    $len = strlen($digits);
    $candidates = [];
    if ($len >= 11 && $len <= 16) {
        $account = substr($digits, 4);
        $clearing = substr($digits, 0, 4);
        if (strlen($account) >= 7 && strlen($account) <= 12 && af_ordrar_payout_account_error($clearing, $account) === '') {
            $candidates[] = ['clearing' => $clearing, 'account' => $account];
        }
    }
    if (str_starts_with($digits, '8') && $len >= 12 && $len <= 17) {
        $account = substr($digits, 5);
        $clearing = substr($digits, 0, 5);
        if (strlen($account) >= 7 && strlen($account) <= 12 && af_ordrar_payout_account_error($clearing, $account) === '') {
            $candidates[] = ['clearing' => $clearing, 'account' => $account];
        }
    }
    if (count($candidates) === 1) {
        return $candidates[0];
    }
    if (count($candidates) > 1) {
        throw new InvalidArgumentException('Skriv clearing och konto med kommatecken eller mellanslag emellan.');
    }
    if ($len <= 5) {
        return ['clearing' => $digits, 'account' => ''];
    }
    return ['clearing' => '', 'account' => $digits];
}

function af_ordrar_payout_konto_text(array $payout): string
{
    $clearing = af_ordrar_payout_digits((string) ($payout['clearing'] ?? ''));
    $account = af_ordrar_payout_digits((string) ($payout['account'] ?? ''));
    if ($clearing === '' && $account === '') {
        return '';
    }
    if (strlen($clearing) === 5 && str_starts_with($clearing, '8')) {
        $clearing = substr($clearing, 0, 4) . '-' . substr($clearing, 4, 1);
    }
    if ($account === '') {
        return $clearing;
    }
    if ($clearing === '') {
        return $account;
    }
    return $clearing . ', ' . $account;
}

function af_ordrar_payout_konto_field(string $name, array $payout, bool $reveal): string
{
    $clearing = (string) ($payout['clearing'] ?? '');
    $account = (string) ($payout['account'] ?? '');
    $placeholder = 't.ex. 8327-9, 123 456 789-0';
    $value = '';
    if (!$reveal && ($clearing !== '' || $account !== '')) {
        $placeholder = af_ordrar_payout_mask($account !== '' ? $account : $clearing);
    } else {
        $value = af_ordrar_payout_konto_text($payout);
    }
    return '<label><span>Clearing- och kontonummer</span><input type="text" inputmode="text" autocomplete="off" spellcheck="false" data-lpignore="true" name="' . e($name) . '" value="' . e($value) . '" placeholder="' . e($placeholder) . '"></label>';
}

function af_ordrar_payout_mask(string $account): string
{
    $digits = af_ordrar_payout_digits($account);
    if ($digits === '') {
        return '';
    }
    return '****' . substr($digits, -4);
}

function af_ordrar_payout_mask_note(string $text): string
{
    $masked = preg_replace_callback(
        '/\b(\d{4,5})[-\s](\d{7,12})\b/',
        static function (array $match): string {
            return '****' . substr($match[2], -4);
        },
        $text
    );
    return $masked ?? $text;
}

function af_ordrar_payout_reveal(): bool
{
    if (!empty($GLOBALS['_FLOW_PAYOUT_REVEAL'])) {
        return true;
    }
    return function_exists('flow_auth_ok') && flow_auth_ok();
}

function af_ordrar_payout_display_account(array $payout, ?bool $reveal = null): string
{
    $clearing = (string) ($payout['clearing'] ?? '');
    $account = (string) ($payout['account'] ?? '');
    if ($clearing === '' && $account === '') {
        return '';
    }
    $show = $reveal ?? af_ordrar_payout_reveal();
    if ($show) {
        if ($clearing !== '' && $account !== '') {
            return $clearing . '-' . $account;
        }
        return $clearing !== '' ? $clearing : $account;
    }
    return af_ordrar_payout_mask($account !== '' ? $account : $clearing);
}

function af_ordrar_payout_line_unit_price(array $line): float
{
    if (isset($line['Price']) && is_numeric($line['Price'])) {
        return (float) $line['Price'];
    }
    if (isset($line['price']) && is_numeric(str_replace(',', '.', (string) $line['price']))) {
        return (float) str_replace(',', '.', (string) $line['price']);
    }
    return 0.0;
}

function af_ordrar_payout_line_qty(array $line): float
{
    $qty = 1.0;
    $qtyRaw = $line['DeliveredQuantity'] ?? $line['OrderedQuantity'] ?? $line['qty'] ?? null;
    if ($qtyRaw !== null && $qtyRaw !== '') {
        $parsed = af_purchase_amount($qtyRaw);
        if ($parsed != 0.0) {
            $qty = $parsed;
        }
    }
    return $qty;
}

/**
 * Discount: negative unit price and quantity that is not negative.
 * A credit/payout row has positive price and quantity -1. That stays allowed
 * and does not lower the debit cap.
 */
function af_ordrar_payout_line_is_discount(array $line): bool
{
    return af_ordrar_payout_line_unit_price($line) < 0.0
        && af_ordrar_payout_line_qty($line) >= 0.0;
}

/**
 * Signed line amount for the payout cap.
 *
 * Discount rows: negative Price, positive quantity. They lower the invoice net.
 * Credit/payout rows (af_ordrar_payout_plain_row): positive Price and
 * DeliveredQuantity -1 on a separate credit invoice. Those must not change
 * the debit cap; payouts are summed on their own.
 */
function af_ordrar_payout_line_signed_amount(array $line): int
{
    $price = af_ordrar_payout_line_unit_price($line);
    $qty = af_ordrar_payout_line_qty($line);
    if ($qty < 0.0) {
        return 0;
    }
    if ($price == 0.0 && isset($line['Total']) && is_numeric($line['Total'])) {
        return (int) round((float) $line['Total']);
    }
    return (int) round($price * $qty);
}

function af_ordrar_payout_lines_gross(array $rows): int
{
    $sum = 0;
    foreach ($rows as $line) {
        if (!is_array($line)) {
            continue;
        }
        $sum += af_ordrar_payout_line_signed_amount($line);
    }
    return max(0, $sum);
}

/**
 * Signed net of a line list when it contains a discount, otherwise null.
 * Zero and negative nets are returned as-is. Credit rows contribute nothing.
 *
 * @param list<mixed> $rows
 */
function af_ordrar_payout_lines_discount_net(array $rows): ?int
{
    $hasDiscount = false;
    $sum = 0;
    foreach ($rows as $line) {
        if (!is_array($line)) {
            continue;
        }
        if (af_ordrar_payout_line_is_discount($line)) {
            $hasDiscount = true;
        }
        $sum += af_ordrar_payout_line_signed_amount($line);
    }
    return $hasDiscount ? $sum : null;
}

/**
 * Posted invoice lines from the order form. Empty price slots are skipped.
 *
 * @param array<string,mixed> $input
 * @return list<array{Price:float,DeliveredQuantity:mixed}>
 */
function af_ordrar_payout_posted_lines(array $input): array
{
    $prices = is_array($input['fx_price'] ?? null) ? $input['fx_price'] : [];
    $qtys = is_array($input['fx_qty'] ?? null) ? $input['fx_qty'] : [];
    $lines = [];
    foreach ($prices as $i => $rawPrice) {
        if (!is_scalar($rawPrice) || trim((string) $rawPrice) === '') {
            continue;
        }
        $price = af_purchase_amount($rawPrice);
        if ($price == 0.0) {
            continue;
        }
        $qtyRaw = $qtys[$i] ?? 1;
        if (!is_scalar($qtyRaw) || trim((string) $qtyRaw) === '') {
            $qtyRaw = 1;
        }
        $lines[] = ['Price' => $price, 'DeliveredQuantity' => $qtyRaw];
    }
    return $lines;
}

/**
 * Signed invoice net when a discount row is present. Null when there is none.
 * A posted form that itself contains a discount wins over stored rows and over pris.
 * Stored rows are used when the form has no discount line.
 */
function af_ordrar_payout_discount_net(array $row, array $input = []): ?int
{
    $posted = af_ordrar_payout_posted_lines($input);
    if ($posted !== []) {
        $postedNet = af_ordrar_payout_lines_discount_net($posted);
        if ($postedNet !== null) {
            return $postedNet;
        }
    }
    $stored = is_array($row['fortnox_order_rows'] ?? null) ? $row['fortnox_order_rows'] : [];
    return af_ordrar_payout_lines_discount_net($stored);
}

/**
 * @return array{max:int,hard:bool}
 */
function af_ordrar_payout_cap_state(array $row, array $input = []): array
{
    $discount = af_ordrar_payout_discount_net($row, $input);
    if ($discount !== null) {
        // 0 is a real cap: a fully discounted invoice cannot pay out.
        return ['max' => max(0, $discount), 'hard' => true];
    }
    $candidates = [];
    $stored = is_array($row['fortnox_order_rows'] ?? null) ? $row['fortnox_order_rows'] : [];
    $fromRows = af_ordrar_payout_lines_gross($stored);
    if ($fromRows > 0) {
        $candidates[] = $fromRows;
    }
    $fn = af_ordrar_sibling('fortnox_price');
    if ($fn !== null) {
        $price = $fn($row);
        if ($price > 0) {
            $candidates[] = $price;
        }
    }
    $pris = (int) round(af_purchase_amount($row['pris'] ?? 0));
    if ($pris > 0) {
        $candidates[] = $pris;
    }
    $posted = 0;
    $prices = is_array($input['fx_price'] ?? null) ? $input['fx_price'] : [];
    $qtys = is_array($input['fx_qty'] ?? null) ? $input['fx_qty'] : [];
    foreach ($prices as $i => $rawPrice) {
        $price = af_purchase_amount($rawPrice);
        if ($price == 0.0) {
            continue;
        }
        $qty = af_purchase_amount($qtys[$i] ?? 1);
        if ($qty < 0.0) {
            continue;
        }
        if ($qty == 0.0) {
            $qty = 1.0;
        }
        $posted += (int) round($price * $qty);
    }
    if ($posted > 0) {
        $candidates[] = $posted;
    }
    return ['max' => $candidates === [] ? 0 : max($candidates), 'hard' => false];
}

function af_ordrar_payout_max(array $row, array $input = []): int
{
    return af_ordrar_payout_cap_state($row, $input)['max'];
}

/**
 * @param list<array<string,mixed>> $memory
 * @param list<array<string,mixed>> $fresh
 * @return list<array<string,mixed>>
 */
function af_ordrar_payouts_preserve_credits(array $memory, array $fresh): array
{
    $byId = [];
    foreach ($fresh as $payout) {
        $id = (string) ($payout['id'] ?? '');
        if ($id !== '') {
            $byId[$id] = $payout;
        }
    }
    $seen = [];
    $out = [];
    foreach ($memory as $payout) {
        $id = (string) ($payout['id'] ?? '');
        if ($id !== '' && isset($byId[$id])) {
            $disk = $byId[$id];
            $diskNo = trim((string) ($disk['fortnox_credit'] ?? ''));
            if ($diskNo !== '') {
                $payout['fortnox_credit'] = $diskNo;
                $payout['fortnox_credit_via'] = (string) ($disk['fortnox_credit_via'] ?? '');
                $payout['type'] = (string) ($disk['type'] ?? $payout['type']);
                $payout['amount'] = (int) ($disk['amount'] ?? $payout['amount']);
                if ((string) ($disk['status'] ?? '') === 'krediterad') {
                    $payout['status'] = 'krediterad';
                    $payout['error'] = '';
                }
            }
        }
        if ($id !== '') {
            $seen[$id] = true;
        }
        $out[] = af_ordrar_payout_normalize($payout);
    }
    foreach ($byId as $id => $disk) {
        if (isset($seen[$id])) {
            continue;
        }
        if (trim((string) ($disk['fortnox_credit'] ?? '')) === '') {
            continue;
        }
        $out[] = $disk;
    }
    return $out;
}

/** @return array<string,mixed> */
function af_ordrar_payouts_merge(array $row, array $input): array
{
    $existing = [];
    foreach (af_ordrar_payouts($row) as $payout) {
        $existing[(string) $payout['id']] = $payout;
    }
    $ids = is_array($input['payout_id'] ?? null) ? $input['payout_id'] : [];
    $types = is_array($input['payout_type'] ?? null) ? $input['payout_type'] : [];
    $amounts = is_array($input['payout_amount'] ?? null) ? $input['payout_amount'] : [];
    $clearings = is_array($input['payout_clearing'] ?? null) ? $input['payout_clearing'] : [];
    $accounts = is_array($input['payout_account'] ?? null) ? $input['payout_account'] : [];
    $kontos = is_array($input['payout_konto'] ?? null) ? $input['payout_konto'] : [];
    $objekts = is_array($input['payout_objekt'] ?? null) ? $input['payout_objekt'] : [];
    $methods = is_array($input['payout_method'] ?? null) ? $input['payout_method'] : [];
    $swish = af_ordrar_payout_swish_enabled();
    $indexes = array_unique(array_merge(
        array_keys($ids),
        array_keys($types),
        array_keys($amounts),
        array_keys($clearings),
        array_keys($accounts),
        array_keys($kontos)
    ));
    sort($indexes);
    $cap = af_ordrar_payout_cap_state($row, $input);
    $max = $cap['max'];
    $hardCap = $cap['hard'];
    $next = [];
    $seen = [];
    $sum = 0;
    foreach ($indexes as $index) {
        $rawId = trim((string) ($ids[$index] ?? ''));
        $previous = ($rawId !== '' && isset($existing[$rawId])) ? $existing[$rawId] : null;
        $type = strtolower(trim((string) ($types[$index] ?? '')));
        $amountText = trim((string) ($amounts[$index] ?? ''));
        // Utbetalningssätt (bara kund med Swish): Goodwill är alltid konto. Saknas valet används det sparade sättet, annars konto om
        // ett kontonummer skickades och Swish om inte. Vid Swish ignoreras ett kontonummer från det dolda fältet helt.
        $method = '';
        if ($swish) {
            $posted = af_ordrar_payout_method_clean((string) ($methods[$index] ?? ''));
            $sentKonto = trim((string) ($kontos[$index] ?? '')) !== '' || trim((string) ($clearings[$index] ?? '')) !== '' || trim((string) ($accounts[$index] ?? '')) !== '';
            if ($type === 'goodwill') {
                $method = 'konto';
            } elseif ($posted !== '') {
                $method = $posted;
            } elseif (is_array($previous) && (string) ($previous['method'] ?? '') !== '') {
                $method = (string) $previous['method'];
            } else {
                $method = $sentKonto ? 'konto' : 'swish';
            }
        }
        if ($method === 'swish') {
            $clearing = '';
            $account = '';
        } elseif (array_key_exists($index, $kontos)) {
            $parsed = af_ordrar_payout_parse_konto((string) $kontos[$index]);
            $clearing = $parsed['clearing'];
            $account = $parsed['account'];
        } else {
            $clearing = af_ordrar_payout_digits((string) ($clearings[$index] ?? ''));
            $account = af_ordrar_payout_digits((string) ($accounts[$index] ?? ''));
        }
        $accountError = af_ordrar_payout_account_error($clearing, $account);
        if ($accountError !== '') {
            throw new InvalidArgumentException($accountError);
        }
        $locked = is_array($previous) && trim((string) ($previous['fortnox_credit'] ?? '')) !== '';
        $swishLocked = $swish && is_array($previous) && af_ordrar_swish_part('locked', $row, $previous) === true;
        if ($locked || $swishLocked) {
            $item = $previous;
            if (!$swishLocked || (string) ($previous['method'] ?? '') !== 'swish') {
                $item['clearing'] = $clearing;
                $item['account'] = $account;
            }
            $next[] = af_ordrar_payout_normalize($item);
            $seen[(string) $previous['id']] = true;
            $sum += (int) $item['amount'];
            continue;
        }
        $blank = $amountText === '' && $type === '' && $clearing === '' && $account === '';
        if ($blank) {
            continue;
        }
        $amount = 0;
        if ($amountText !== '') {
            $amount = (int) round(af_purchase_amount($amountText));
            if ($amount <= 0) {
                throw new InvalidArgumentException('Utbetalningens belopp ska vara ett positivt belopp i kronor.');
            }
        }
        if ($amount > 0 && !isset(af_ordrar_payout_types()[$type])) {
            throw new InvalidArgumentException('Välj Inbyte eller Goodwill.');
        }
        if ($type !== '' && !isset(af_ordrar_payout_types()[$type])) {
            throw new InvalidArgumentException('Välj Inbyte eller Goodwill.');
        }
        if ($amount > 0 && ($hardCap || $max > 0) && $amount > $max) {
            throw new InvalidArgumentException('Utbetalningen kan högst vara fakturans total (' . af_ordrar_sibling_call('order_kr', $max) . ' kr).');
        }
        $id = is_array($previous) ? (string) $previous['id'] : bin2hex(random_bytes(4));
        $status = is_array($previous) ? (string) $previous['status'] : 'sparad';
        $objekt = '';
        if ($swish && $type === 'inbyte') {
            $objekt = af_ordrar_payout_clean_objekt((string) ($objekts[$index] ?? ($previous['inbyte_objekt'] ?? '')));
        }
        $next[] = af_ordrar_payout_normalize([
            'id' => $id,
            'type' => $type,
            'amount' => $amount,
            'clearing' => $clearing,
            'account' => $account,
            'status' => $status,
            'fortnox_credit' => is_array($previous) ? (string) $previous['fortnox_credit'] : '',
            'fortnox_credit_via' => is_array($previous) ? (string) $previous['fortnox_credit_via'] : '',
            'error' => is_array($previous) ? (string) $previous['error'] : '',
            'inbyte_objekt' => $objekt,
            'method' => $method,
        ]);
        $seen[$id] = true;
        $sum += $amount;
    }
    foreach ($existing as $id => $previous) {
        if (isset($seen[$id])) {
            continue;
        }
        if (trim((string) ($previous['fortnox_credit'] ?? '')) === '' && !($swish && af_ordrar_swish_part('locked', $row, $previous) === true)) {
            continue;
        }
        $next[] = $previous;
        $sum += (int) $previous['amount'];
    }
    if (($hardCap || $max > 0) && $sum > $max) {
        throw new InvalidArgumentException('Utbetalningarna kan tillsammans högst vara fakturans total (' . af_ordrar_sibling_call('order_kr', $max) . ' kr).');
    }
    $row['payouts'] = $next;
    foreach ($next as $payout) {
        try {
            af_ordrar_payout_reminder_sync($row, $payout);
        } catch (Throwable $e) {
            // Påminnelsen får inte hindra att ordern sparas. Kreditnumret ligger kvar.
            af_ordrar_payout_reminder_fail($e, $row, $payout);
        }
    }
    return $row;
}

function af_ordrar_payout_order_label(array $row): string
{
    $orderNo = trim((string) ($row['fortnox_order'] ?? ''));
    if ($orderNo !== '') {
        return $orderNo;
    }
    $id = (int) ($row['reminder_id'] ?? 0);
    return $id > 0 ? (string) $id : '';
}

function af_ordrar_payout_label(array $payout): string
{
    $type = (string) ($payout['type'] ?? '');
    return af_ordrar_payout_types()[$type] ?? 'Utbetalning';
}

function af_ordrar_payout_row_text(array $line): string
{
    $text = trim((string) ($line['Description'] ?? '')) . ' ' . trim((string) ($line['ArticleNumber'] ?? ''));
    $fold = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    return strtr($fold, ['ö' => 'o', 'ä' => 'a', 'å' => 'a', 'é' => 'e']);
}

function af_ordrar_payout_row_is_service(array $line): bool
{
    $hw = strtoupper(trim((string) ($line['HouseWorkType'] ?? '')));
    if (in_array($hw, ['OTHERCOSTS', 'ROT', 'RUT', 'CONSTRUCTION'], true)) {
        return true;
    }
    return (bool) preg_match('/framkorning|schablon|\brot\b|\brut\b|montage|service|administration|ovrigt|ovriga/', af_ordrar_payout_row_text($line));
}

function af_ordrar_payout_row_is_product(array $line): bool
{
    if (af_ordrar_payout_row_is_service($line)) {
        return false;
    }
    $hw = strtoupper(trim((string) ($line['HouseWorkType'] ?? '')));
    if (in_array($hw, ['STORAGESELFPRODUCEDELECTRICITY', 'SOLARCELLS', 'CHARGINGSTATIONELECTRICVEHICLE'], true)) {
        return true;
    }
    return (bool) preg_match('/batteri|solcell|solpanel|laddbox|elbilsladd/', af_ordrar_payout_row_text($line));
}

function af_ordrar_payout_row_amount(array $line): float
{
    if (isset($line['Total']) && is_numeric($line['Total'])) {
        return abs((float) $line['Total']);
    }
    $price = is_numeric($line['Price'] ?? null) ? (float) $line['Price'] : 0.0;
    $qty = 1.0;
    $raw = $line['DeliveredQuantity'] ?? $line['OrderedQuantity'] ?? null;
    if ($raw !== null && $raw !== '' && is_numeric($raw) && (float) $raw != 0.0) {
        $qty = abs((float) $raw);
    }
    return abs($price * $qty);
}

/**
 * Huvudprodukten på debetfakturan: Batteri, Solceller eller Laddbox.
 * Framkörning, ROT och andra tjänsterader hoppas över. Flera produktrader
 * avgörs av störst belopp.
 *
 * @return array<string,mixed>
 */
function af_ordrar_payout_product_row(array $invoice): array
{
    $rows = is_array($invoice['InvoiceRows'] ?? null) ? $invoice['InvoiceRows'] : [];
    $products = [];
    $rest = [];
    foreach ($rows as $line) {
        if (!is_array($line)) {
            continue;
        }
        if (af_ordrar_payout_row_is_service($line)) {
            continue;
        }
        if (af_ordrar_payout_row_is_product($line)) {
            $products[] = $line;
            continue;
        }
        $rest[] = $line;
    }
    $pool = $products !== [] ? $products : $rest;
    if ($pool === []) {
        throw new RuntimeException('Fakturan saknar en produktrad.');
    }
    $best = $pool[0];
    $bestAmount = af_ordrar_payout_row_amount($best);
    foreach ($pool as $line) {
        $amount = af_ordrar_payout_row_amount($line);
        if ($amount > $bestAmount) {
            $best = $line;
            $bestAmount = $amount;
        }
    }
    return $best;
}

function af_ordrar_payout_price_includes_vat(array $invoice, array $product): bool
{
    $flag = $invoice['VATIncluded'] ?? null;
    if (is_bool($flag)) {
        return $flag;
    }
    if (is_int($flag) || is_float($flag)) {
        return (int) $flag === 1;
    }
    if (is_string($flag) && trim($flag) !== '') {
        $text = strtolower(trim($flag));
        if ($text === '1' || $text === 'true') {
            return true;
        }
        if ($text === '0' || $text === 'false') {
            return false;
        }
    }
    $price = is_numeric($product['Price'] ?? null) ? (float) $product['Price'] : 0.0;
    $ex = $product['PriceExcludingVAT'] ?? null;
    return is_numeric($ex) && $price > (float) $ex + 0.009;
}

/** Utbetalningen är inklusive moms. Priset skrivs på samma sätt som produktaden. */
function af_ordrar_payout_line_price(int $amount, float $vatPercent, bool $priceIncludesVat): int|float
{
    if ($priceIncludesVat || $vatPercent <= 0) {
        return $amount;
    }
    $net = round($amount / (1 + ($vatPercent / 100)), 2);
    if (abs($net - round($net)) < 0.001) {
        return (int) round($net);
    }
    return $net;
}

/**
 * Negativ rad med samma försäljningskonto, moms och artikel som huvudprodukten.
 * Ingen husarbetstyp, så raden inte blir ROT/grön teknik.
 *
 * @param array<string,mixed> $product
 * @param array<string,mixed> $invoice
 * @return array<string,mixed>
 */
function af_ordrar_payout_plain_row(array $row, array $payout, array $product, array $invoice): array
{
    $vatRaw = $product['VAT'] ?? $product['VATPercent'] ?? null;
    if (!is_numeric($vatRaw)) {
        throw new RuntimeException('Produktraden saknar moms.');
    }
    $article = trim((string) ($product['ArticleNumber'] ?? ''));
    $account = trim((string) ($product['AccountNumber'] ?? ''));
    if ($article === '' && $account === '') {
        throw new RuntimeException('Produktraden saknar konto och artikel.');
    }
    $vat = (float) $vatRaw;
    $label = af_ordrar_payout_order_label($row);
    $line = [
        'Description' => trim(af_ordrar_payout_label($payout) . ' order ' . $label),
        'DeliveredQuantity' => '-1',
        'Price' => af_ordrar_payout_line_price((int) ($payout['amount'] ?? 0), $vat, af_ordrar_payout_price_includes_vat($invoice, $product)),
        'VAT' => abs($vat - round($vat)) < 0.001 ? (int) round($vat) : $vat,
        'HouseWork' => false,
    ];
    if ($article !== '') {
        $line['ArticleNumber'] = $article;
    }
    if ($account !== '') {
        $line['AccountNumber'] = ctype_digit($account) ? (int) $account : $account;
    }
    return $line;
}

function af_ordrar_payout_api(array $row): FortnoxAPI
{
    require_once __DIR__ . '/../fortnox.php';
    if (isset($GLOBALS['_FLOW_FORTNOX_REQUEST']) && is_callable($GLOBALS['_FLOW_FORTNOX_REQUEST'])) {
        return new FortnoxAPI(af_ordrar_sibling_call('fortnox_account', $row['company'] ?? null));
    }
    return af_ordrar_sibling_call('fortnox_api_for', $row);
}

function af_ordrar_payout_invoice_body(array $response): array
{
    $invoice = $response['Invoice'] ?? null;
    return is_array($invoice) ? $invoice : $response;
}

function af_ordrar_payout_credit_reference(array $response, string $debit): string
{
    $invoice = af_ordrar_payout_invoice_body($response);
    $ref = trim((string) ($invoice['CreditInvoiceReference'] ?? ''));
    if ($ref === '' || $ref === '0' || $ref === $debit) {
        return '';
    }
    return $ref;
}

function af_ordrar_payout_invoice_booked(array $invoice): bool
{
    $flag = $invoice['Booked'] ?? $invoice['booked'] ?? false;
    if (is_bool($flag)) {
        return $flag;
    }
    if (is_int($flag) || is_float($flag)) {
        return (int) $flag === 1;
    }
    $text = strtolower(trim((string) $flag));
    return $text === '1' || $text === 'true';
}

function af_ordrar_payout_credit_number(array $response, string $debit): string
{
    $invoice = af_ordrar_payout_invoice_body($response);
    $doc = trim((string) ($invoice['DocumentNumber'] ?? ''));
    $flag = $invoice['Credit'] ?? false;
    $isCredit = $flag === true || $flag === 1 || (is_string($flag) && strtolower($flag) === 'true');
    if ($isCredit && $doc !== '' && $doc !== $debit) {
        return $doc;
    }
    $ref = af_ordrar_payout_credit_reference($response, $debit);
    if ($ref !== '') {
        return $ref;
    }
    if ($doc !== '' && $doc !== $debit) {
        return $doc;
    }
    return '';
}

/** @param list<array<string,mixed>> $payouts */
function af_ordrar_payout_credit_taken(array $payouts, string $number, string $exceptId = ''): bool
{
    $number = trim($number);
    if ($number === '') {
        return false;
    }
    foreach ($payouts as $payout) {
        if ($exceptId !== '' && (string) ($payout['id'] ?? '') === $exceptId) {
            continue;
        }
        if (trim((string) ($payout['fortnox_credit'] ?? '')) === $number) {
            return true;
        }
    }
    return false;
}

/** @param list<array<string,mixed>> $payouts */
function af_ordrar_payout_credit_slot_used(array $payouts, string $exceptId, string $debitRef): bool
{
    if ($debitRef !== '') {
        return true;
    }
    foreach ($payouts as $payout) {
        if ($exceptId !== '' && (string) ($payout['id'] ?? '') === $exceptId) {
            continue;
        }
        if ((string) ($payout['fortnox_credit_via'] ?? '') === 'credit' && trim((string) ($payout['fortnox_credit'] ?? '')) !== '') {
            return true;
        }
    }
    return false;
}

/**
 * @param list<array<string,mixed>> $siblings
 * @return array{number:string,via:string}
 */
function af_ordrar_payout_open_credit(FortnoxAPI $api, array $row, array $payout, array $siblings): array
{
    $debit = af_ordrar_sibling_call('order_invoice_number', $row);
    if ($debit === '') {
        throw new RuntimeException('Fakturan saknas.');
    }
    $have = trim((string) ($payout['fortnox_credit'] ?? ''));
    if ($have !== '') {
        $via = (string) ($payout['fortnox_credit_via'] ?? '');
        return ['number' => $have, 'via' => $via !== '' ? $via : 'credit'];
    }
    $debitResponse = $api->getInvoice($debit);
    $debitInvoice = af_ordrar_payout_invoice_body($debitResponse);
    $existingRef = af_ordrar_payout_credit_reference($debitResponse, $debit);
    $id = (string) ($payout['id'] ?? '');
    if ($existingRef !== '' && !af_ordrar_payout_credit_taken($siblings, $existingRef, $id)) {
        return ['number' => $existingRef, 'via' => 'credit'];
    }
    // Tappat POST-svar: en redan skapad kredit med debetnumret som referens återanvänds i stället för en ny.
    // Fel i sökningen kastas vidare: hellre "kreditering misslyckades" än en dubbel faktura.
    $post = static function () use ($api, $row, $payout, $debit, $debitInvoice, $siblings, $id): array {
        $customer = trim((string) ($debitInvoice['CustomerNumber'] ?? ''));
        if ($customer !== '') {
            foreach ($api->listInvoicesForCustomer($customer) as $found) {
                $nr = trim((string) ($found['DocumentNumber'] ?? ''));
                if ($nr === '' || $nr === $debit || filter_var($found['Cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    || (isset($found['Total']) && (float) $found['Total'] > 0)
                    || af_ordrar_payout_credit_taken($siblings, $nr, $id)) {
                    continue;
                }
                if (array_key_exists('ExternalInvoiceReference1', $found)) {
                    $ref = trim((string) $found['ExternalInvoiceReference1']);
                } else {
                    $full = af_ordrar_payout_invoice_body($api->getInvoice($nr));
                    if (filter_var($full['Cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                        continue;
                    }
                    $ref = trim((string) ($full['ExternalInvoiceReference1'] ?? ''));
                }
                if ($ref === $debit) {
                    return ['number' => $nr, 'via' => 'post'];
                }
            }
        }
        return af_ordrar_payout_post_credit($api, $row, $payout, $debit, $debitInvoice);
    };
    // Obokad faktura kan inte krediteras med PUT /credit. Ingen bokföring görs.
    if (!af_ordrar_payout_invoice_booked($debitInvoice)) {
        return $post();
    }
    if (af_ordrar_payout_credit_slot_used($siblings, $id, $existingRef)) {
        return $post();
    }
    try {
        $created = $api->creditInvoice($debit);
        $omsattning = __DIR__ . '/../kontakter_omsattning.php';
        if (is_file($omsattning)) {
            require_once $omsattning;
            flow_omsattning_note_invoice($row['company'] ?? null, is_array($created) ? $created : []);
        }
        $number = af_ordrar_payout_credit_number($created, $debit);
        if ($number === '') {
            $again = $api->getInvoice($debit);
            $number = af_ordrar_payout_credit_reference($again, $debit);
        }
        if ($number === '' || $number === $debit) {
            throw new RuntimeException('Fortnox skapade ingen kreditfaktura.');
        }
        return ['number' => $number, 'via' => 'credit'];
    } catch (Throwable $e) {
        try {
            $after = $api->getInvoice($debit);
        } catch (Throwable) {
            throw $e;
        }
        $ref = af_ordrar_payout_credit_reference($after, $debit);
        if ($ref !== '' && !af_ordrar_payout_credit_taken($siblings, $ref, $id)) {
            return ['number' => $ref, 'via' => 'credit'];
        }
        throw $e;
    }
}

/**
 * @param array<string,mixed> $debitInvoice
 * @return array{number:string,via:string}
 */
function af_ordrar_payout_post_credit(FortnoxAPI $api, array $row, array $payout, string $debit, array $debitInvoice): array
{
    $customer = trim((string) ($debitInvoice['CustomerNumber'] ?? ''));
    if ($customer === '') {
        throw new RuntimeException('Fortnox-kunden saknas på fakturan.');
    }
    $created = $api->createInvoice(af_ordrar_payout_post_body($row, $payout, $debit, $customer, $debitInvoice));
    $omsattning = __DIR__ . '/../kontakter_omsattning.php';
    if (is_file($omsattning)) {
        require_once $omsattning;
        flow_omsattning_note_invoice($row['company'] ?? null, is_array($created) ? $created : []);
    }
    $number = af_ordrar_payout_credit_number($created, $debit);
    if ($number === '' || $number === $debit) {
        throw new RuntimeException('Fortnox skapade ingen kreditfaktura.');
    }
    return ['number' => $number, 'via' => 'post'];
}

/**
 * @param array<string,mixed> $debitInvoice
 * @return array<string,mixed>
 */
function af_ordrar_payout_post_body(array $row, array $payout, string $debit, string $customer, array $debitInvoice): array
{
    $product = af_ordrar_payout_product_row($debitInvoice);
    $label = af_ordrar_payout_order_label($row);
    return [
        'CustomerNumber' => $customer,
        'InvoiceRows' => [af_ordrar_payout_plain_row($row, $payout, $product, $debitInvoice)],
        'HouseWork' => false,
        'Freight' => 0,
        'AdministrationFee' => 0,
        'VATIncluded' => af_ordrar_payout_price_includes_vat($debitInvoice, $product),
        'Comments' => trim(af_ordrar_payout_label($payout) . ' order ' . $label),
        'YourOrderNumber' => $label,
        'ExternalInvoiceReference1' => $debit,
    ];
}

function af_ordrar_payout_adjust_credit(FortnoxAPI $api, array $row, array $payout, string $creditNo, string $debit): void
{
    if ($creditNo === '' || $creditNo === $debit) {
        throw new RuntimeException('Kreditfakturan saknar ett eget fakturanummer.');
    }
    $debitInvoice = af_ordrar_payout_invoice_body($api->getInvoice($debit));
    $product = af_ordrar_payout_product_row($debitInvoice);
    $label = af_ordrar_payout_order_label($row);
    // Skattereduktionen måste bort innan ROT-raderna tas bort, annars avvisar Fortnox omskrivningen.
    $api->deleteInvoiceTaxReductions($creditNo);
    $api->updateInvoice($creditNo, [
        'InvoiceRows' => [af_ordrar_payout_plain_row($row, $payout, $product, $debitInvoice)],
        'HouseWork' => false,
        'Freight' => 0,
        'AdministrationFee' => 0,
        'VATIncluded' => af_ordrar_payout_price_includes_vat($debitInvoice, $product),
        'Comments' => trim(af_ordrar_payout_label($payout) . ' order ' . $label),
    ]);
}

/** @param array<string,mixed> $payout */
function af_ordrar_payout_note_failure(array $payout, Throwable $e): array
{
    $payout['status'] = 'kreditering misslyckades';
    $payout['error'] = af_ordrar_payout_safe_error($e->getMessage());
    $message = 'Kreditering misslyckades';
    if ($payout['error'] !== '') {
        $message .= ': ' . $payout['error'];
    }
    if (function_exists('flow_log_mask_text')) {
        $message = flow_log_mask_text($message);
    }
    $message = preg_replace('/\d{7,}/', '****', $message) ?? $message;
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('ordrar', $message);
    }
    return $payout;
}

function af_ordrar_payout_replace(array $row, array $payout): array
{
    $payouts = af_ordrar_payouts($row);
    $found = false;
    foreach ($payouts as $i => $current) {
        if ((string) ($current['id'] ?? '') === (string) ($payout['id'] ?? '')) {
            $payouts[$i] = af_ordrar_payout_normalize($payout);
            $found = true;
            break;
        }
    }
    if (!$found) {
        $payouts[] = af_ordrar_payout_normalize($payout);
    }
    $row['payouts'] = $payouts;
    return $row;
}

/** @return list<array<string,mixed>> */
function af_ordrar_payouts_pending(array $row, string $onlyId): array
{
    $pending = [];
    foreach (af_ordrar_payouts($row) as $payout) {
        if ($onlyId !== '' && (string) ($payout['id'] ?? '') !== $onlyId) {
            continue;
        }
        if ((int) ($payout['amount'] ?? 0) <= 0) {
            continue;
        }
        if ((string) ($payout['status'] ?? '') === 'krediterad' && trim((string) ($payout['fortnox_credit'] ?? '')) !== '') {
            continue;
        }
        if (af_ordrar_payout_uses_swish($payout)) {
            continue; // Inbyte med Swish: ingen kundkreditfaktura i Fortnox
        }
        $pending[] = $payout;
    }
    return $pending;
}

/**
 * Under orderradens lås: slå ihop med det som redan är sparat och hämta
 * kreditnummer från Fortnox. Numret skrivs när patchen committar, innan
 * raderna på kreditfakturan justeras.
 *
 * @return array<string,mixed>
 */
function af_ordrar_payouts_store_credit_numbers(array $row, array $fresh, string $onlyId): array
{
    $memory = af_ordrar_payouts($row);
    $disk = af_ordrar_payouts($fresh);
    if ($memory !== [] || $disk !== []) {
        $row['payouts'] = af_ordrar_payouts_preserve_credits($memory, $disk);
    }
    $pending = af_ordrar_payouts_pending($row, $onlyId);
    if ($pending === []) {
        $row['updated_at'] = flow_now();
        return $row;
    }
    if (af_ordrar_sibling_call('order_invoice_number', $row) === '') {
        throw new RuntimeException('Fakturan saknas.');
    }
    $api = af_ordrar_payout_api($row);
    foreach ($pending as $payout) {
        if (trim((string) ($payout['fortnox_credit'] ?? '')) !== '') {
            continue;
        }
        try {
            $opened = af_ordrar_payout_open_credit($api, $row, $payout, af_ordrar_payouts($row));
            $payout['fortnox_credit'] = $opened['number'];
            $payout['fortnox_credit_via'] = $opened['via'];
        } catch (Throwable $e) {
            $payout = af_ordrar_payout_note_failure($payout, $e);
        }
        $row = af_ordrar_payout_replace($row, $payout);
    }
    $row['updated_at'] = flow_now();
    return $row;
}

/**
 * Kreditnumret ligger redan på ordern. Justera raderna och markera status.
 * Ett misslyckande här behåller numret så nästa försök inte skapar en ny kredit.
 *
 * @return array<string,mixed>
 */
function af_ordrar_payouts_finish_credits(array $row, string $onlyId): array
{
    $pending = af_ordrar_payouts_pending($row, $onlyId);
    if ($pending === []) {
        return $row;
    }
    $api = null;
    $touched = false;
    foreach ($pending as $payout) {
        $number = trim((string) ($payout['fortnox_credit'] ?? ''));
        if ($number === '') {
            $touched = true;
            continue;
        }
        try {
            if (!$api instanceof FortnoxAPI) {
                $api = af_ordrar_payout_api($row);
            }
            af_ordrar_payout_adjust_credit($api, $row, $payout, $number, af_ordrar_sibling_call('order_invoice_number', $row));
            $payout['status'] = 'krediterad';
            $payout['error'] = '';
        } catch (Throwable $e) {
            $payout = af_ordrar_payout_note_failure($payout, $e);
        }
        $row = af_ordrar_payout_replace($row, $payout);
        $touched = true;
    }
    if (!$touched) {
        return $row;
    }
    $id = (int) ($row['reminder_id'] ?? 0);
    $row['updated_at'] = flow_now();
    if ($id > 0 && af_ordrar_sibling('purchase_patch') !== null) {
        $saved = af_ordrar_sibling_call('purchase_patch', $id, static function (array $fresh) use ($row): array {
            $memory = af_ordrar_payouts($row);
            $disk = af_ordrar_payouts($fresh);
            if ($memory !== [] || $disk !== []) {
                $row['payouts'] = af_ordrar_payouts_preserve_credits($memory, $disk);
            }
            $row['updated_at'] = flow_now();
            return $row;
        });
        if (is_array($saved)) {
            $row = $saved;
        }
    } else {
        $row = af_ordrar_sibling_call('purchase_put', $row);
    }
    foreach (af_ordrar_payouts($row) as $payout) {
        if ($onlyId !== '' && (string) ($payout['id'] ?? '') !== $onlyId) {
            continue;
        }
        if ((int) ($payout['amount'] ?? 0) <= 0) {
            continue;
        }
        try {
            af_ordrar_payout_reminder_sync($row, $payout);
        } catch (Throwable $e) {
            // Kreditnumret är redan sparat.
            af_ordrar_payout_reminder_fail($e, $row, $payout);
        }
    }
    return $row;
}

/** @return array<string,mixed> */
function af_ordrar_payouts_credit_locked(array $row, string $onlyId = ''): array
{
    // Inbyte hos kund med Swish skickas som Swish-utbetalning (hårt dubbelutbetalningsskydd per order i kundens del).
    // Goodwill, och Inbyte hos kund utan Swish, går vidare till kreditfakturan nedan.
    af_ordrar_payouts_swish_dispatch($row, $onlyId);
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($id <= 0 || af_ordrar_sibling('purchase_patch') === null) {
        return af_ordrar_sibling_call('purchase_put', $row);
    }
    $stored = af_ordrar_sibling_call('purchase_patch', $id, static function (array $fresh) use ($row, $onlyId): array {
        return af_ordrar_payouts_store_credit_numbers($row, $fresh, $onlyId);
    });
    if (!is_array($stored)) {
        $stored = af_ordrar_sibling_call('purchase_put', $row);
    }
    return af_ordrar_payouts_finish_credits($stored, $onlyId);
}

function af_ordrar_payout_any_failed(array $row): bool
{
    foreach (af_ordrar_payouts($row) as $payout) {
        if ((string) ($payout['status'] ?? '') === 'kreditering misslyckades') {
            return true;
        }
    }
    return false;
}

function af_ordrar_payout_failed_errors(array $row): string
{
    $parts = [];
    foreach (af_ordrar_payouts($row) as $payout) {
        if ((string) ($payout['status'] ?? '') !== 'kreditering misslyckades') {
            continue;
        }
        $error = trim((string) ($payout['error'] ?? ''));
        if ($error !== '') {
            $parts[] = $error;
        }
    }
    return implode(' ', $parts);
}

function af_ordrar_payout_reminder_line(array $row, array $payout): string
{
    $date = substr(flow_today_start(), 0, 10);
    $name = af_ordrar_sibling_call('order_name', $row);
    if ($name === '') {
        $name = 'Kund';
    }
    $account = af_ordrar_payout_display_account($payout, true);
    if ($account === '') {
        $account = 'saknas';
    }
    $invoice = af_ordrar_sibling_call('order_invoice_number', $row);
    if ($invoice === '') {
        $invoice = 'saknas';
    }
    $parts = [
        $date,
        $name,
        af_ordrar_payout_label($payout),
        af_ordrar_sibling_call('order_kr', (int) ($payout['amount'] ?? 0)) . ' kr',
        'order ' . af_ordrar_payout_order_label($row),
        'faktura ' . $invoice,
        'konto ' . $account,
    ];
    if ((string) ($payout['status'] ?? '') === 'kreditering misslyckades') {
        $parts[] = 'kreditering misslyckades';
    }
    $credit = trim((string) ($payout['fortnox_credit'] ?? ''));
    if ($credit !== '') {
        $parts[] = 'kreditfaktura ' . $credit;
    }
    $parts[] = '[payout:' . (string) ($payout['id'] ?? '') . ']';
    return implode(' · ', $parts);
}

function af_ordrar_payout_upsert_line(string $notes, string $line, string $token): string
{
    $rows = preg_split("/\r\n|\n|\r/", $notes) ?: [];
    $found = false;
    foreach ($rows as $i => $existing) {
        if ($token !== '' && str_contains((string) $existing, $token)) {
            $rows[$i] = $line;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $rows[] = $line;
    }
    $kept = [];
    foreach ($rows as $existing) {
        if (trim((string) $existing) !== '') {
            $kept[] = trim((string) $existing);
        }
    }
    return implode("\n", $kept);
}

function af_ordrar_payout_find_reminder(FlowStore $store): ?array
{
    return af_ordrar_payout_pick_reminder($store->listReminders(false), false);
}

/**
 * Öppen påminnelse med katalogens ägare, och den första öppna utan ägare.
 *
 * @return array{owned:?array<string,mixed>,bare:?array<string,mixed>}
 */
function af_ordrar_payout_open_targets(FlowStore $store): array
{
    $who = af_ordrar_payout_assignee();
    $owned = null;
    $bare = null;
    foreach ($store->listReminders(false) as $reminder) {
        if (!is_array($reminder) || trim((string) ($reminder['title'] ?? '')) !== 'Utbetalningar') {
            continue;
        }
        $names = flow_assignees_from_row($reminder);
        if ($who !== '' && in_array($who, $names, true)) {
            if ($owned === null) {
                $owned = $reminder;
            }
            continue;
        }
        if ($names === [] && $bare === null) {
            $bare = $reminder;
        }
    }

    return ['owned' => $owned, 'bare' => $bare];
}

/**
 * Flyttar [payout:id]-rader från en ägarlös påminnelse. Markören som redan finns lämnas.
 *
 * @return array{from:string,into:string,tokens:list<string>}
 */
function af_ordrar_payout_strip_tokens(string $from, string $into): array
{
    $rows = preg_split("/\r\n|\n|\r/", $from) ?: [];
    $kept = [];
    $tokens = [];
    foreach ($rows as $existing) {
        $text = trim((string) $existing);
        if ($text === '') {
            continue;
        }
        if (preg_match('/\[payout:([^\]\s]+)\]/', $text, $match) === 1) {
            $token = '[payout:' . $match[1] . ']';
            if (!str_contains($into, $token)) {
                $into = af_ordrar_payout_upsert_line($into, $text, $token);
            }
            $tokens[] = $match[1];
            continue;
        }
        $kept[] = $text;
    }

    return ['from' => implode("\n", $kept), 'into' => $into, 'tokens' => $tokens];
}

/** Sparad eller misslyckad utbetalning är öppen. Krediterad med nummer är inte det. */
function af_ordrar_payout_is_open(array $payout): bool
{
    if ((int) ($payout['amount'] ?? 0) <= 0) {
        return false;
    }
    if ((string) ($payout['status'] ?? '') === 'krediterad' && trim((string) ($payout['fortnox_credit'] ?? '')) !== '') {
        return false;
    }
    if (af_ordrar_payout_uses_swish($payout)) {
        return false; // Swish-utbetalningen är automatisk; utfallet visas som Swish-status på ordern
    }

    return true;
}

/**
 * @param list<mixed> $reminders
 */
function af_ordrar_payout_pick_reminder(array $reminders, bool $completed): ?array
{
    $fallback = null;
    $who = af_ordrar_payout_assignee();
    foreach ($reminders as $reminder) {
        if (!is_array($reminder)) {
            continue;
        }
        if (trim((string) ($reminder['title'] ?? '')) !== 'Utbetalningar') {
            continue;
        }
        $done = trim((string) ($reminder['completed_at'] ?? '')) !== '';
        if ($done !== $completed) {
            continue;
        }
        $names = flow_assignees_from_row($reminder);
        if ($who !== '' && in_array($who, $names, true)) {
            return $reminder;
        }
        if ($names === [] && $fallback === null) {
            $fallback = $reminder;
        }
    }

    return $fallback;
}

/** @return list<array<string,mixed>> */
function af_ordrar_payout_titled_reminders(FlowStore $store, int $limit = 30): array
{
    if ($store instanceof FlowPdoStore) {
        try {
            $pdo = $store->pdo();
            $stmt = ReminderRepository::query($pdo, 'r757afa825b');
            $listId = $stmt instanceof PDOStatement ? (int) $stmt->fetchColumn() : 0;
            if ($listId > 0) {
                return ReminderRepository::remindersWithTitle($pdo, $listId, 'Utbetalningar', $limit);
            }
        } catch (Throwable) {
            // Titelfrågan är en genväg. Listan nedan är samma urval när den inte går.
        }
    }
    $out = [];
    foreach ($store->listReminders(true) as $reminder) {
        if (is_array($reminder) && trim((string) ($reminder['title'] ?? '')) === 'Utbetalningar') {
            $out[] = $reminder;
        }
    }

    return $out;
}

function af_ordrar_payout_reminder_writable(array $reminder): bool
{
    if (!function_exists('flow_company_allowed') || !function_exists('flow_reminder_company')) {
        return true;
    }

    return flow_company_allowed(flow_reminder_company($reminder));
}

function af_ordrar_payout_reminder_fail(Throwable $e, array $row, array $payout): void
{
    $message = af_ordrar_payout_safe_error($e->getMessage());
    if ($message === '') {
        $message = 'okänt fel';
    }
    $line = 'Utbetalningspåminnelse order ' . (int) ($row['reminder_id'] ?? 0)
        . ' payout ' . trim((string) ($payout['id'] ?? ''))
        . ': ' . $e::class . ' ' . $message;
    error_log($line);
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('ordrar.payout', $line);
    }
}

/**
 * @param array<string,mixed> $reminder
 * @return array{fields:array<string,mixed>,changes:list<string>}
 */
function af_ordrar_payout_reminder_fields(array $reminder, string $before, string $after, array $payout, bool $setOwner): array
{
    $fields = [];
    $changes = [];
    if (trim($after) !== trim($before)) {
        $fields['note'] = $after;
        $changes[] = 'line';
    }
    $who = af_ordrar_payout_assignee();
    if ($setOwner && $who !== '' && flow_assignees_from_row($reminder) === []) {
        // who ensamt lämnar assignees tomma i flow_update_reminder. assignee är fältet som sparas.
        $fields['assignee'] = $who;
        $changes[] = 'owner';
    }
    if (trim((string) ($reminder['completed_at'] ?? '')) !== '' && af_ordrar_payout_is_open($payout)) {
        $fields['completed_at'] = null;
        $changes[] = 'reopen';
    }

    return ['fields' => $fields, 'changes' => $changes];
}

/**
 * Vad synken skulle skriva. Skriver inget.
 *
 * @return array{writes:list<array<string,mixed>>,changes:list<array<string,mixed>>}
 */
function af_ordrar_payout_reminder_plan(array $row, array $payout): array
{
    $id = trim((string) ($payout['id'] ?? ''));
    $orderId = (int) ($row['reminder_id'] ?? 0);
    if ($id === '' || (int) ($payout['amount'] ?? 0) <= 0) {
        return ['writes' => [], 'changes' => []];
    }
    $store = flow_store();
    $line = af_ordrar_payout_reminder_line($row, $payout);
    $token = '[payout:' . $id . ']';
    $changes = [];
    $add = static function (string $change, string $payoutId = '') use (&$changes, $orderId, $id): void {
        $changes[] = [
            'order_id' => $orderId,
            'payout_id' => $payoutId !== '' ? $payoutId : $id,
            'change' => $change,
        ];
    };
    $pair = af_ordrar_payout_open_targets($store);
    $target = is_array($pair['owned']) ? $pair['owned'] : null;
    $bare = is_array($pair['bare']) ? $pair['bare'] : null;
    $writes = [];
    if ($target === null && is_array($bare) && af_ordrar_payout_reminder_writable($bare)) {
        $target = $bare;
        $bare = null;
    }
    if ($target === null) {
        $done = af_ordrar_payout_pick_reminder(af_ordrar_payout_titled_reminders($store), true);
        if (is_array($done) && af_ordrar_payout_reminder_writable($done)) {
            $target = $done;
        }
    }
    if (is_array($target)) {
        $notes = (string) ($target['note'] ?? '');
        $merged = $notes;
        $bareWrite = null;
        if (is_array($bare) && (int) ($bare['id'] ?? 0) !== (int) ($target['id'] ?? 0) && af_ordrar_payout_reminder_writable($bare)) {
            $moved = af_ordrar_payout_strip_tokens((string) ($bare['note'] ?? ''), $merged);
            if ($moved['tokens'] !== []) {
                $merged = $moved['into'];
                $bareWrite = ['op' => 'update', 'id' => (int) $bare['id'], 'fields' => ['note' => $moved['from']]];
                foreach ($moved['tokens'] as $tokenId) {
                    $add('move', $tokenId);
                }
            }
        }
        $movedNote = $merged;
        $merged = af_ordrar_payout_upsert_line($merged, $line, $token);
        $built = af_ordrar_payout_reminder_fields($target, $movedNote, $merged, $payout, true);
        if (trim($movedNote) !== trim($notes) && !in_array('line', $built['changes'], true)) {
            $built['fields']['note'] = $merged;
            $built['changes'][] = 'line';
        }
        foreach ($built['changes'] as $change) {
            $add($change);
        }
        if ($built['fields'] !== []) {
            $writes[] = ['op' => 'update', 'id' => (int) $target['id'], 'fields' => $built['fields']];
        }
        if (is_array($bareWrite)) {
            $writes[] = $bareWrite;
        }

        return ['writes' => $writes, 'changes' => $changes];
    }
    $details = ['company' => flow_company_fallback()];
    $who = af_ordrar_payout_assignee();
    if ($who !== '') {
        $details = ['who' => $who] + $details;
    }
    $writes[] = ['op' => 'create', 'title' => 'Utbetalningar', 'note' => $line, 'details' => $details];
    $add('create');
    if ($who !== '') {
        $add('owner');
    }

    return ['writes' => $writes, 'changes' => $changes];
}

/** @param array{writes:list<array<string,mixed>>,changes:list<array<string,mixed>>} $plan */
function af_ordrar_payout_reminder_apply(array $plan, bool $dry): array
{
    if (!$dry) {
        $store = flow_store();
        foreach ($plan['writes'] as $write) {
            if (($write['op'] ?? '') === 'create') {
                flow_create_reminder($store, (string) $write['title'], flow_today_start(), (string) $write['note'], null, is_array($write['details'] ?? null) ? $write['details'] : []);
                continue;
            }
            flow_update_reminder($store, (int) $write['id'], is_array($write['fields'] ?? null) ? $write['fields'] : []);
        }
    }

    return $plan['changes'];
}

function af_ordrar_payout_reminder_sync(array $row, array $payout): void
{
    try {
        af_ordrar_payout_reminder_sweep_saved($row);
    } catch (Throwable $e) {
        af_ordrar_payout_reminder_fail($e, $row, $payout);
    }
    af_ordrar_payout_reminder_apply(af_ordrar_payout_reminder_plan($row, $payout), false);
}

/** Saknade sparade rader på en order. Markörer som redan finns i $note hoppas över. */
function af_ordrar_payout_reminder_sweep_order(array $order, string $note): void
{
    foreach (af_ordrar_payouts($order) as $payout) {
        if ((string) ($payout['status'] ?? '') !== 'sparad' || (int) ($payout['amount'] ?? 0) <= 0) {
            continue;
        }
        $id = trim((string) ($payout['id'] ?? ''));
        if ($id === '' || str_contains($note, '[payout:' . $id . ']')) {
            continue;
        }
        try {
            af_ordrar_payout_reminder_apply(af_ordrar_payout_reminder_plan($order, $payout), false);
        } catch (Throwable $e) {
            af_ordrar_payout_reminder_fail($e, $order, $payout);
        }
    }
}

/** Andra ordrar läses från disk. Ordern som sparas tas från $fresh, inte från den gamla versionen. */
function af_ordrar_payout_reminder_sweep_saved(array $fresh = []): void
{
    if (!empty($GLOBALS['_FLOW_PAYOUT_REMINDER_SWEPT'])) {
        return;
    }
    $GLOBALS['_FLOW_PAYOUT_REMINDER_SWEPT'] = true;
    $store = flow_store();
    $notes = [];
    foreach (af_ordrar_payout_titled_reminders($store, 0) as $reminder) {
        if (is_array($reminder)) {
            $notes[] = (string) ($reminder['note'] ?? '');
        }
    }
    $note = implode("\n", $notes);
    $skipOrderId = (int) ($fresh['reminder_id'] ?? 0);
    try {
        $orders = af_ordrar_sibling_call('purchase_all');
    } catch (Throwable $e) {
        af_ordrar_payout_reminder_fail($e, $fresh, ['id' => '']);
        $orders = [];
    }
    if (is_array($orders)) {
        foreach ($orders as $key => $order) {
            if (!is_array($order)) {
                continue;
            }
            $orderId = (int) ($order['reminder_id'] ?? $key);
            if ($orderId <= 0 || $orderId === $skipOrderId) {
                continue;
            }
            $order['reminder_id'] = $orderId;
            af_ordrar_payout_reminder_sweep_order($order, $note);
        }
    }
    if ($skipOrderId > 0) {
        $fresh['reminder_id'] = $skipOrderId;
        af_ordrar_payout_reminder_sweep_order($fresh, $note);
    }
}

/** Personen påminnelsen Utbetalningar tilldelas (krok catalog, payout_reminder_assignee). Kärnan har ingen: tomt = ingen tilldelning. */
function af_ordrar_payout_assignee(): string
{
    $name = function_exists('flow_customer_catalog') ? flow_customer_catalog('payout_reminder_assignee') : null;
    return is_string($name) ? trim($name) : '';
}

/** @return array<string,mixed> */
function af_ordrar_payout_retry(array $input): array
{
    $row = af_ordrar_sibling_call('order_require', (int) ($input['id'] ?? 0));
    $payoutId = trim((string) ($input['payout_id'] ?? ''));
    if ($payoutId === '') {
        throw new InvalidArgumentException('Utbetalningen saknas.');
    }
    $found = false;
    $payouts = af_ordrar_payouts($row);
    foreach ($payouts as $i => $payout) {
        if ((string) ($payout['id'] ?? '') !== $payoutId) {
            continue;
        }
        $found = true;
        if (af_ordrar_payout_uses_swish($payout) && !empty($input['swish_refresh'])) {
            af_ordrar_swish_part('refresh', $row);
            return $row;
        }
        if (af_ordrar_payout_uses_swish($payout) && !empty($input['swish_post_rerun'])) {
            af_ordrar_swish_part('post_rerun', $row);
            return $row;
        }
        if (array_key_exists('payout_konto', $input) || array_key_exists('payout_clearing', $input) || array_key_exists('payout_account', $input)) {
            if (array_key_exists('payout_konto', $input)) {
                $parsed = af_ordrar_payout_parse_konto((string) $input['payout_konto']);
                $clearing = $parsed['clearing'];
                $account = $parsed['account'];
            } else {
                $clearing = af_ordrar_payout_digits((string) ($input['payout_clearing'] ?? $payout['clearing']));
                $account = af_ordrar_payout_digits((string) ($input['payout_account'] ?? $payout['account']));
            }
            $accountError = af_ordrar_payout_account_error($clearing, $account);
            if ($accountError !== '') {
                throw new InvalidArgumentException($accountError);
            }
            $payouts[$i]['clearing'] = $clearing;
            $payouts[$i]['account'] = $account;
        }
        break;
    }
    if (!$found) {
        throw new InvalidArgumentException('Utbetalningen saknas.');
    }
    $row['payouts'] = $payouts;
    if (af_ordrar_sibling_call('order_invoice_number', $row) === '') {
        throw new InvalidArgumentException('Fakturan saknas. Utbetalningen kan krediteras först när fakturan finns.');
    }
    return af_ordrar_payouts_credit_locked($row, $payoutId);
}

function af_ordrar_payout_retry_flash(array $row, string $payoutId): string
{
    foreach (af_ordrar_payouts($row) as $payout) {
        if ((string) ($payout['id'] ?? '') !== $payoutId) {
            continue;
        }
        if (af_ordrar_payout_uses_swish($payout)) {
            $text = af_ordrar_swish_part('flash', $row, $payout, '');
            return is_string($text) && $text !== '' ? $text : 'Swish-utbetalningen är inte skickad ännu.';
        }
        if ((string) ($payout['status'] ?? '') === 'krediterad') {
            return 'Utbetalningen krediterad.';
        }
        $error = trim((string) ($payout['error'] ?? ''));
        return 'Kreditering misslyckades.' . ($error !== '' ? ' ' . $error : '');
    }
    return 'Utbetalningen saknas.';
}

function af_ordrar_payout_script(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    return '<script>(function(){if(window.flowPayBound){return;}window.flowPayBound=true;function sync(root){var help=root.querySelector("[data-flow-pay-help]");var list=root.querySelector("[data-flow-pay-list]");if(!help||!list){return;}help.hidden=list.querySelector("[data-flow-pay]")===null;}document.addEventListener("click",function(ev){var t=ev.target;if(!t||!t.closest){return;}var add=t.closest("[data-flow-pay-add]");if(add){ev.preventDefault();var root=add.closest("[data-flow-pays]");if(!root){return;}var tpl=root.querySelector("template");var list=root.querySelector("[data-flow-pay-list]");if(!tpl||!list){return;}var n=list.querySelectorAll("[data-flow-pay]").length;list.insertAdjacentHTML("beforeend",tpl.innerHTML.split("__N__").join(String(n)));sync(root);return;}var rm=t.closest("[data-flow-pay-remove]");if(!rm){return;}ev.preventDefault();var row=rm.closest("[data-flow-pay]");if(!row||row.hasAttribute("data-flow-pay-locked")){return;}var root=row.closest("[data-flow-pays]");row.remove();if(root){sync(root);}});function konto(row){var m=row.querySelector("[data-flow-pay-method]");var k=row.querySelector("[data-flow-pay-konto]");if(!m||!k){return;}var gw=row.querySelector(".flow-pay-seg input[value=goodwill]:checked")!==null;var sw=!gw&&row.querySelector(".flow-pay-mseg input[value=swish]:checked")!==null;m.style.display=gw?"none":"";k.style.display=sw?"none":"";var i=k.querySelector("input");if(i){i.disabled=sw;}}document.addEventListener("change",function(ev){var t=ev.target;if(!t||!t.closest){return;}var ms=t.closest(".flow-pay-mseg");if(ms){var mrow=ms.closest("[data-flow-pay]");if(mrow){var mo=ms.querySelectorAll(".v3-seg-opt");for(var j=0;j<mo.length;j++){mo[j].classList.toggle("is-on",mo[j].contains(t));}konto(mrow);}return;}var seg=t.closest(".flow-pay-seg");if(!seg){return;}var row=seg.closest("[data-flow-pay]");if(!row){return;}konto(row);var o=row.querySelector("[data-flow-pay-objekt]");if(!o){return;}o.style.display=t.value==="inbyte"?"":"none";if(t.value==="inbyte"){var i=o.querySelector("input");if(i&&i.value===""){i.value="Laddbox";}}});})();</script>';
}

function af_ordrar_payout_row_html(int|string $index, array $payout, bool $blank): string
{
    $locked = trim((string) ($payout['fortnox_credit'] ?? '')) !== '' || !empty($payout['swish_locked']);
    $type = (string) ($payout['type'] ?? '');
    $amount = (int) ($payout['amount'] ?? 0);
    $reveal = af_ordrar_payout_reveal();
    $idx = (string) $index;
    $html = '<div class="flow-pay" data-flow-pay' . ($locked ? ' data-flow-pay-locked' : '') . '>';
    $html .= '<input type="hidden" name="payout_id[' . e($idx) . ']" value="' . e((string) ($payout['id'] ?? '')) . '">';
    if ($locked) {
        $html .= '<input type="hidden" name="payout_type[' . e($idx) . ']" value="' . e($type) . '">';
        $html .= '<input type="hidden" name="payout_amount[' . e($idx) . ']" value="' . e((string) $amount) . '">';
    }
    $html .= '<div class="flow-pay-top"><span class="v3-lbl">Typ</span><div class="v3-seg flow-pay-seg" role="radiogroup" aria-label="Typ av utbetalning">';
    foreach (af_ordrar_payout_types() as $value => $label) {
        $on = $type === $value;
        $name = $locked ? '' : ' name="payout_type[' . e($idx) . ']"';
        $html .= '<label class="v3-seg-opt' . ($on ? ' is-on' : '') . '"><input type="radio"' . $name . ' value="' . e($value) . '"' . ($on ? ' checked' : '') . ($locked ? ' disabled' : '') . '><span>' . e($label) . '</span></label>';
    }
    $html .= '</div>';
    if (!$locked && !$blank) {
        $html .= '<button type="button" class="flow-pay-remove" data-flow-pay-remove>Ta bort</button>';
    } elseif (!$locked && $blank) {
        $html .= '<button type="button" class="flow-pay-remove" data-flow-pay-remove>Ta bort</button>';
    }
    $html .= '</div>';
    $html .= af_ordrar_payout_method_html($idx, $payout, $locked);
    $amountValue = $amount > 0 ? af_ordrar_sibling_call('order_kr', $amount) : '';
    $html .= '<div class="flow-pay-fields">';
    $html .= '<label><span>Belopp (kr)</span><input type="text" inputmode="numeric" autocomplete="off" spellcheck="false" data-lpignore="true"' . ($locked ? ' readonly' : ' name="payout_amount[' . e($idx) . ']"') . ' value="' . e($amountValue) . '"></label>';
    $html .= af_ordrar_payout_konto_row_field($idx, $payout, $reveal);
    $html .= af_ordrar_payout_swish_objekt_html($idx, $payout, $locked);
    $html .= '</div>';
    $status = (string) ($payout['status'] ?? '');
    if ($status === 'krediterad') {
        $credit = trim((string) ($payout['fortnox_credit'] ?? ''));
        $html .= '<p class="flow-pay-status">Krediterad' . ($credit !== '' ? ' · kreditfaktura ' . e($credit) : '') . '</p>';
    } elseif ($status === 'kreditering misslyckades') {
        $error = trim((string) ($payout['error'] ?? ''));
        $html .= '<p class="flow-pay-status is-bad">Kreditering misslyckades' . ($error !== '' ? ' · ' . e($error) : '') . '</p>';
    }
    $html .= '</div>';
    return $html;
}

/** Hjälptexten ovanför raderna. Kund med Swish: Swish är förval och kontonummer behövs bara för «Utbetalning till konto». */
function af_ordrar_payout_help_text(): string
{
    if (af_ordrar_payout_swish_enabled()) {
        return 'Inbyte eller Goodwill. Inbyte betalas ut via Swish som standard; välj Utbetalning till konto för att ange clearing- och kontonummer. Belopp och konto är inte obligatoriska. Flera utbetalningar går bra.';
    }

    return 'Inbyte eller Goodwill. Belopp och konto är inte obligatoriska. Flera utbetalningar går bra.';
}

function af_ordrar_payouts_html(array $row): string
{
    $payouts = af_ordrar_payouts($row);
    $html = '<div class="flow-pays" data-flow-pays><input type="hidden" name="payouts_form" value="1">';
    $html .= '<div class="flow-pay-head"><span>Utbetalningar</span><button type="button" class="flow-pay-add" data-flow-pay-add>+ Lägg till utbetalning</button></div>';
    $html .= '<p class="flow-pay-help" data-flow-pay-help' . ($payouts === [] ? ' hidden' : '') . '>' . af_ordrar_payout_help_text() . '</p>';
    $html .= '<div data-flow-pay-list>';
    foreach ($payouts as $i => $payout) {
        if (af_ordrar_payout_uses_swish($payout) && af_ordrar_swish_part('locked', $row, $payout) === true) {
            $payout['swish_locked'] = true;
        }
        $html .= af_ordrar_payout_row_html($i, $payout, trim((string) ($payout['id'] ?? '')) === '');
        if (af_ordrar_payout_uses_swish($payout)) {
            $html .= (string) af_ordrar_swish_part('status_html', $row, $payout);
        }
    }
    $html .= '</div><template>' . af_ordrar_payout_row_html('__N__', ['id' => '', 'type' => '', 'amount' => 0, 'clearing' => '', 'account' => '', 'status' => 'sparad', 'fortnox_credit' => ''], true) . '</template></div>';
    return $html . af_ordrar_payout_script();
}

function af_ordrar_payouts_summary_html(array $row): string
{
    $payouts = af_ordrar_payouts($row);
    if ($payouts === []) {
        return '';
    }
    $html = '<div class="flow-pays is-summary" data-flow-pays-summary><div class="flow-pay-head"><span>Utbetalningar</span></div>';
    foreach ($payouts as $payout) {
        $account = af_ordrar_payout_display_account($payout);
        $status = (string) ($payout['status'] ?? 'sparad');
        $statusText = $status === 'krediterad' ? 'Krediterad' : ($status === 'kreditering misslyckades' ? 'Kreditering misslyckades' : 'Sparad');
        $viaSwish = af_ordrar_payout_uses_swish($payout);
        if ($viaSwish) {
            $statusText = 'via Swish';
        }
        $credit = trim((string) ($payout['fortnox_credit'] ?? ''));
        $html .= '<p class="flow-pay-line"><b>' . e(af_ordrar_payout_label($payout)) . '</b> · ' . e(af_ordrar_sibling_call('order_kr', (int) ($payout['amount'] ?? 0))) . ' kr';
        if ($account !== '') {
            $html .= ' · konto ' . e($account);
        }
        $html .= ' · ' . e($statusText);
        if ($status === 'kreditering misslyckades') {
            $error = trim((string) ($payout['error'] ?? ''));
            if ($error !== '') {
                $html .= ' · ' . e($error);
            }
        }
        if ($credit !== '') {
            $html .= ' · kreditfaktura ' . e($credit);
        }
        $html .= '</p>';
        if ($viaSwish) {
            $html .= (string) af_ordrar_swish_part('status_html', $row, $payout);
        }
    }
    return $html . '</div>';
}

function af_ordrar_payout_retry_html(array $row, string $company, int $openId): string
{
    $html = '';
    $action = af_ordrar_sibling_call('order_url', ['co' => $company, 'id' => $openId, 'stop' => 'fakturering']);
    foreach (af_ordrar_payouts($row) as $payout) {
        if (af_ordrar_payout_uses_swish($payout)) {
            $buttons = af_ordrar_swish_part('buttons', $row, $payout);
            foreach (is_array($buttons) ? $buttons : [] as $button) {
                $field = (string) ($button['field'] ?? '');
                if (!in_array($field, ['swish_refresh', 'swish_retry', 'swish_post_rerun'], true)) {
                    continue;
                }
                $html .= '<form method="post" class="flow-pay-retry flow-swish-actions" action="' . e($action) . '" data-v3-form="payout">';
                $html .= flow_csrf_field();
                $html .= '<input type="hidden" name="action" value="ordrar.payout_retry">';
                $html .= '<input type="hidden" name="v3" value="1">';
                $html .= '<input type="hidden" name="id" value="' . (int) $openId . '">';
                $html .= '<input type="hidden" name="payout_id" value="' . e((string) ($payout['id'] ?? '')) . '">';
                $html .= '<input type="hidden" name="' . e($field) . '" value="1">';
                $html .= '<button class="ordrar-secondary v3-btn is-sec" type="submit" data-working="Vänta…">' . e((string) ($button['label'] ?? '')) . '</button></form>';
            }
            continue;
        }
        if ((string) ($payout['status'] ?? '') !== 'kreditering misslyckades') {
            continue;
        }
        $reveal = af_ordrar_payout_reveal();
        $html .= '<form method="post" class="flow-pay-retry" action="' . e($action) . '" data-v3-form="payout">';
        $html .= flow_csrf_field();
        $html .= '<input type="hidden" name="action" value="ordrar.payout_retry">';
        $html .= '<input type="hidden" name="v3" value="1">';
        $html .= '<input type="hidden" name="id" value="' . (int) $openId . '">';
        $html .= '<input type="hidden" name="payout_id" value="' . e((string) ($payout['id'] ?? '')) . '">';
        $error = trim((string) ($payout['error'] ?? ''));
        $html .= '<p class="flow-pay-line"><b>' . e(af_ordrar_payout_label($payout)) . '</b> · ' . e(af_ordrar_sibling_call('order_kr', (int) ($payout['amount'] ?? 0))) . ' kr · kreditering misslyckades' . ($error !== '' ? ' · ' . e($error) : '') . '</p>';
        $html .= '<div class="flow-pay-fields">';
        $html .= af_ordrar_payout_konto_field('payout_konto', $payout, $reveal);
        $html .= '</div><button class="ordrar-secondary v3-btn is-sec" type="submit" data-working="Försöker…">Försök igen</button></form>';
    }
    return $html;
}
