<?php

declare(strict_types=1);

/**
 * Taggar, anteckningstext, tapp-räknare, långsamhetslogg och Vunnen-hjälpare.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_parse_tags(mixed $raw): array
{
    $names = [];
    if (is_array($raw)) {
        foreach ($raw as $item) {
            if (is_array($item)) {
                $names = array_merge($names, flow_parse_tags($item));
                continue;
            }
            $one = flow_normalize_tag((string) $item);
            if ($one !== null) {
                $names[] = $one;
            }
        }
    } else {
        $text = trim((string) $raw);
        if ($text !== '') {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                return flow_parse_tags($decoded);
            }
            foreach (preg_split('/[\s,]+/', $text) ?: [] as $item) {
                $one = flow_normalize_tag($item);
                if ($one !== null) {
                    $names[] = $one;
                }
            }
        }
    }
    $out = [];
    foreach ($names as $name) {
        $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if (!isset($out[$key])) {
            $out[$key] = $name;
        }
    }
    return array_values($out);
}

function flow_reminder_tag_hidden(string $tag): bool
{
    $raw = ltrim(trim($tag), '#');
    $raw = function_exists('mb_strtolower') ? mb_strtolower($raw, 'UTF-8') : strtolower($raw);
    $raw = strtr($raw, ['ä' => 'a', 'ö' => 'o', 'å' => 'a', 'Ä' => 'a', 'Ö' => 'o', 'Å' => 'a']);

    return in_array($raw, ['slapp', 'forlorad'], true);
}

/** Taggar som visas som knappar, filter och på kort. Dolda taggar får ligga kvar på raden. */
function flow_reminder_tag_choices(): array
{
    return array_values(array_filter(
        FLOW_REMINDER_TAGS,
        static fn (string $tag): bool => !flow_reminder_tag_hidden($tag)
    ));
}

function flow_normalize_tag(string $raw): ?string
{
    $raw = trim($raw);
    $raw = ltrim($raw, '#');
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (strcasecmp($raw, 'test') === 0) {
        return 'test';
    }
    foreach (FLOW_REMINDER_TAGS as $allowed) {
        if (strcasecmp($raw, $allowed) === 0) {
            return $allowed;
        }
    }
    return null;
}

/** Test-chip på påminnelsen. Syns när taggen test ligger på raden. */
function flow_reminder_test_chip_html(array $row): string
{
    if (!in_array('test', flow_parse_tags($row['tags'] ?? []), true)) {
        return '';
    }

    return '<span class="tag-chip is-on is-test">Test</span>';
}

function flow_tag_catalog(?FlowStore $store = null): array
{
    return FLOW_REMINDER_TAGS;
}

function flow_reminder_notes_text(array $row): string
{
    return trim((string) ($row['note'] ?? $row['notes'] ?? ''));
}

function flow_reminder_display_note(array $row): string
{
    $note = flow_reminder_notes_text($row);
    if ($note === '') {
        return '';
    }
    $view = flow_reminder_shown_customer($row);
    $phone = $view['phone'];
    $email = $view['email'];
    if ($phone !== '') {
        $want = flow_phone_href_number($phone);
        foreach (flow_find_phones($note) as $found) {
            if (flow_phone_href_number($found) === $want) {
                $note = str_replace($found, '', $note);
            }
        }
        $note = str_replace($phone, '', $note);
    }
    if ($email !== '') {
        foreach (flow_find_emails($note) as $found) {
            if (strcasecmp($found, $email) === 0) {
                $note = str_replace($found, '', $note);
            }
        }
    }
    $note = preg_replace("/[ \t]+/u", ' ', $note) ?? $note;
    $note = preg_replace("/\n[ \t]*\n+/", "\n", $note) ?? $note;
    return trim($note);
}

function flow_reminder_tap_keys(): array
{
    return ['ringt', 'pratat', 'mailat', 'smsat'];
}

function flow_reminder_tap_int(mixed $raw): int
{
    $n = (int) $raw;
    return $n < 0 ? 0 : $n;
}

function flow_reminder_tap_counts(array $row): array
{
    $out = [];
    foreach (flow_reminder_tap_keys() as $key) {
        $out[$key] = flow_reminder_tap_int($row[$key] ?? 0);
    }
    return $out;
}

function flow_reminder_tap_total(array $row): int
{
    return array_sum(flow_reminder_tap_counts($row));
}

/** Synlig siffra är summan. Etiketten säger «mail» bara när alla tryck är mail. */
function flow_reminder_tap_total_label(array $row): string
{
    $taps = flow_reminder_tap_counts($row);
    $total = array_sum($taps);
    if ($total <= 0) {
        return '';
    }
    if ((int) $taps['mailat'] === $total) {
        return $total . ' mail';
    }
    $words = ['ringt' => 'ringda', 'pratat' => 'samtal', 'mailat' => 'mail', 'smsat' => 'sms'];
    $parts = [];
    foreach ($words as $key => $word) {
        $n = (int) ($taps[$key] ?? 0);
        if ($n > 0) {
            $parts[] = $n . ' ' . $word;
        }
    }
    return implode(', ', $parts);
}

function flow_reminder_trim_sep(string $text): string
{
    $text = trim($text);
    $text = preg_replace('/^(?:\s*·\s*)+|(?:\s*·\s*)+$/u', '', $text) ?? $text;
    return trim($text);
}

/** Tröskel i millisekunder. `FLOW_REMINDER_SLOW_MS` eller `_FLOW_REMINDER_SLOW_MS`, annars 2000. */
function flow_reminder_slow_threshold_ms(): int
{
    $raw = $GLOBALS['_FLOW_REMINDER_SLOW_MS'] ?? null;
    if ($raw === null) {
        $env = getenv('FLOW_REMINDER_SLOW_MS');
        $raw = $env === false ? null : $env;
    }
    if (is_int($raw) || (is_string($raw) && preg_match('/\A\d+\z/', $raw) === 1)) {
        return max(1, (int) $raw);
    }
    return 2000;
}

/** Sekunder som samma rutt, anrop och sökning delar en felloggrad. Standard 30 minuter. */
function flow_reminder_slow_window_seconds(): int
{
    $raw = $GLOBALS['_FLOW_REMINDER_SLOW_WINDOW'] ?? null;
    if ($raw === null) {
        $env = getenv('FLOW_REMINDER_SLOW_WINDOW');
        $raw = $env === false ? null : $env;
    }
    if (is_int($raw) || (is_string($raw) && preg_match('/\A\d+\z/', $raw) === 1)) {
        return max(1, (int) $raw);
    }
    return 30 * 60;
}

function flow_reminder_slow_route(): string
{
    $page = strtolower(trim((string) ($_GET['p'] ?? 'reminders')));
    $page = preg_replace('/[^a-z0-9_-]/', '', $page) ?? '';
    if ($page === '') {
        $page = 'reminders';
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    $intent = preg_replace('/[^a-z0-9_-]/', '', $intent) ?? '';
    return $intent === '' ? $page : $page . '/' . $intent;
}

/** Samma sökning oavsett skiftläge och extra mellanslag. Texten loggas inte. */
function flow_reminder_slow_norm_query(): string
{
    $q = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));
    $q = preg_replace('/\s+/u', ' ', $q) ?? $q;
    $q = function_exists('mb_strtolower') ? mb_strtolower($q, 'UTF-8') : strtolower($q);
    if (function_exists('mb_substr')) {
        $q = mb_substr($q, 0, 160, 'UTF-8');
    } else {
        $q = substr($q, 0, 160);
    }
    return trim($q);
}

function flow_reminder_slow_fingerprint(string $what, ?string $route = null, ?string $query = null): string
{
    $what = strtolower(preg_replace('/[^a-z0-9_-]/i', '', $what) ?? '');
    if ($what === '') {
        $what = 'reminders';
    }
    $route = $route ?? flow_reminder_slow_route();
    $query = $query ?? flow_reminder_slow_norm_query();
    return hash('sha256', $route . '|' . $what . '|' . $query);
}

/** Långsamma påminnelseanrop loggas utan kundtext. Under tröskeln skrivs inget. */
function flow_reminder_log_slow(string $what, float $seconds, string $mode = 'request'): void
{
    $what = preg_replace('/[^a-z0-9_-]/i', '', $what) ?? '';
    if ($what === '') {
        $what = 'reminders';
    }
    if (function_exists('flow_timing_span')) {
        flow_timing_span($what, $seconds);
    }
    $ms = (int) round(max(0, $seconds) * 1000);
    if ($ms < flow_reminder_slow_threshold_ms() || !function_exists('flow_log_app_error')) {
        return;
    }
    // Bara ett uppslag i sidans request är gult/rött. Efter svaret eller i tick är det bara info.
    $mode = in_array($mode, ['request', 'efter_svar', 'tick'], true) ? $mode : 'request';
    $inRequest = $mode === 'request';
    $level = $ms >= FLOW_LOG_SLOW_RED_MS ? 'rod' : ($ms >= FLOW_LOG_SLOW_YELLOW_MS ? 'gul' : 'gron');
    $context = [
        // Nivån ingår (som i flow_log_slow_request): gul -> röd ger en ny rad med nytt id.
        'fingerprint' => hash('sha256', flow_reminder_slow_fingerprint($what) . '|' . ($inRequest ? $level : $mode)),
        'dedupe_seconds' => flow_reminder_slow_window_seconds(),
    ];
    if (!$inRequest) {
        $context['level'] = 'info';
    }
    // Noten (db=, spans=, sql=) visar var tiden gick. Den ingår aldrig i fingeravtrycket.
    $note = '';
    try {
        if (function_exists('flow_timing_slow_note') && function_exists('flow_log_slow_note_safe')) {
            $note = flow_log_slow_note_safe(flow_timing_slow_note());
        }
    } catch (Throwable $e) {
        $note = '';
    }
    $message = 'långsamt anrop ' . $what . ' ' . $ms . ' ms ' . $mode . ($note !== '' ? ' ' . $note : '');
    flow_log_app_error('reminders', $message, $context);
}

/**
 * Det som hänger på #vunnen: orderunderlag, Lantmäteriet och Filial-bokning.
 *
 * @return list<string>
 */
function flow_reminder_vunnen_related_bits(FlowStore $store, array $row): array
{
    unset($store);
    $id = (int) ($row['id'] ?? 0);
    $bits = [];
    $purchase = ($id > 0 && function_exists('flow_purchase_get')) ? flow_purchase_get($id) : null;
    if (is_array($purchase)) {
        $order = trim((string) ($purchase['fortnox_order'] ?? ''));
        $bits[] = $order !== '' ? 'Fortnox-order ' . $order : 'orderunderlag';
        if (trim((string) ($purchase['fastighetsbeteckning'] ?? '')) !== '') {
            $bits[] = 'Lantmäteriet-uppgifter';
        }
        $booked = (int) ($purchase['booking_id'] ?? 0);
        if ($booked > 0 && flow_company_booking_bit(flow_reminder_company($row)) !== '') {
            $bits[] = flow_company_booking_bit(flow_reminder_company($row));
        }
    }
    $ownBooking = (int) ($row['booking_id'] ?? 0);
    $bookingBit = flow_company_booking_bit(flow_reminder_company($row));
    if ($ownBooking > 0 && $bookingBit !== '' && !in_array($bookingBit, $bits, true)) {
        $bits[] = $bookingBit;
    }

    return $bits;
}

/**
 * #vunnen av och användaren behåller ordern: texten bara visar vad som står kvar.
 * Ingenting raderas på den vägen.
 */
function flow_reminder_vunnen_untag_notice(FlowStore $store, array $row): string
{
    $bits = flow_reminder_vunnen_related_bits($store, $row);
    if ($bits === []) {
        return '';
    }

    return '#vunnen är bort. Kvar finns ' . implode(', ', $bits) . '. Inget av det tas bort.';
}

/**
 * Användaren valde att ta bort ordern när #vunnen tas av.
 * Ordern tombstonas som vanligt Radera. Bokningar avbokas så tiden släpps.
 * Lantmäteriet-uppgifterna ligger på ordern och följer med när den tas bort.
 *
 * @return array{order:bool,bookings:int}
 */
function flow_reminder_vunnen_drop_related(FlowStore $store, array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    $purchase = ($id > 0 && function_exists('flow_purchase_get')) ? flow_purchase_get($id) : null;
    $bookingIds = [];
    $ownBooking = (int) ($row['booking_id'] ?? 0);
    if ($ownBooking > 0) {
        $bookingIds[$ownBooking] = $ownBooking;
    }
    if (is_array($purchase)) {
        $booked = (int) ($purchase['booking_id'] ?? 0);
        if ($booked > 0) {
            $bookingIds[$booked] = $booked;
        }
    }
    $cancelled = 0;
    foreach ($bookingIds as $bookingId) {
        try {
            $booking = method_exists($store, 'getBooking') ? $store->getBooking($bookingId) : null;
            if (!is_array($booking) || (string) ($booking['status'] ?? '') === 'cancelled') {
                continue;
            }
            if (function_exists('flow_cancel_booking')) {
                flow_cancel_booking($store, $bookingId, 'web', ['from' => 'vunnen']);
                $cancelled++;
            }
        } catch (Throwable) {
        }
    }
    $removedOrder = false;
    if (is_array($purchase) && $id > 0 && function_exists('flow_ordrar_delete')) {
        try {
            flow_ordrar_delete(['id' => $id], $store);
            $removedOrder = !is_array(flow_purchase_get($id));
        } catch (Throwable) {
            $removedOrder = function_exists('flow_purchase_get') && !is_array(flow_purchase_get($id));
        }
    }

    return ['order' => $removedOrder, 'bookings' => $cancelled];
}

function flow_reminder_vunnen_drop_message(array $result): string
{
    $order = !empty($result['order']);
    $bookings = (int) ($result['bookings'] ?? 0) > 0;
    if ($order && $bookings) {
        return 'Taggen är bort. Ordern, Lantmäteriet-uppgifterna och bokningen är borttagna.';
    }
    if ($order) {
        return 'Taggen är bort. Ordern och Lantmäteriet-uppgifterna är borttagna.';
    }
    if ($bookings) {
        return 'Taggen är bort. Bokningen är avbokad.';
    }

    return 'Taggen är bort. Det fanns ingen order eller bokning att ta bort.';
}

/** Svep-stäng av ett lead. Hoppar över ärenden som kroken inte skrivit än. Inget kundutskick. */
function flow_reminder_close_linked_lead(array $row): void
{
    if (function_exists('flow_inkorg_close_open_for_reminder')) {
        try {
            flow_inkorg_close_open_for_reminder($row, true);
        } catch (Throwable) {
        }
    }
    $tid = trim((string) ($row['thread_id'] ?? ''));
    if ($tid === '' || !function_exists('flow_inkorg_mark_hook_closed')) {
        return;
    }
    if (function_exists('flow_inkorg_open_thread_awaits_lead_hook') && flow_inkorg_open_thread_awaits_lead_hook($tid)) {
        return;
    }
    if (function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid)) {
        return;
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if (!is_array($meta)) {
        $meta = [];
    }
    if (trim((string) ($meta['reopened_at'] ?? '')) !== '' || trim((string) ($meta['hook_reopened_at'] ?? '')) !== '') {
        return;
    }
    try {
        flow_inkorg_mark_hook_closed($tid, 'reminder');
    } catch (Throwable) {
    }
}
