<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/calendar (Kalender, bokningar). Läser och skriver bara via bokningsmodulens core-funktioner (flow_store()->bookingsBetween,
 * flow_get_booking, flow_create_booking, flow_update_booking, flow_cancel_booking), som filtrerar på nyckelns kund och bolagsbehörighet.
 * Kunden kommer alltid ur nyckeln, aldrig ur parametrar eller kropp. Ingen hårdradering: en bokning avbokas (status cancelled).
 * Ändringar görs tysta (flow_update_booking med silent), så API:t köar inga flyttmejl till kunden. Inga mejl eller SMS skickas härifrån.
 */

const FLOW_API_CALENDAR_RANGE_DAYS = 366;
const FLOW_API_CALENDAR_STATUSES = ['booked', 'cancelled'];

/** Kärnfilerna kalender-API:t behöver (webben laddar bara kärnlistan, se flow_api_contact_boot). */
function flow_api_calendar_boot(): void
{
    flow_api_load_core([
        'datastore.php', 'flags.php', 'filters.php', 'bookings.php', 'reminders.php', 'contacts_sole.php',
        'snapshots.php', 'kontakter.php', 'kontakter_name_address.php',
    ]);
    // POST/PATCH kontrollerar och kopierar kontakten (flow_kontakt_get) ur kontaktregistret.
    flow_api_load_core(['kontakt_store.php', 'kontakter_email_key.php']);
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_api_calendar_view(array $row): array
{
    $name = trim((string) ($row['customer_name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($row['heading'] ?? ''));
    }
    $str = static fn (mixed $v): ?string => trim((string) ($v ?? '')) !== '' ? trim((string) $v) : null;

    return [
        'id' => (int) $row['id'],
        'customer' => $name !== '' ? $name : null,
        'contact_id' => $str($row['contact_id'] ?? null),
        'email' => $str($row['email'] ?? null),
        'phone' => $str($row['phone'] ?? null),
        'address' => $str($row['address'] ?? null),
        'notes' => $str($row['notes'] ?? null),
        'assignees' => array_values(array_map('strval', (array) ($row['assignees'] ?? []))),
        'job_type' => $str($row['job_type'] ?? null),
        'company' => $str($row['company'] ?? null),
        'starts_at' => (string) ($row['starts_at'] ?? ''),
        'ends_at' => (string) ($row['ends_at'] ?? ''),
        'status' => ($row['status'] ?? 'booked') === 'cancelled' ? 'cancelled' : 'booked',
        'created_at' => $str($row['created_at'] ?? null),
        'updated_at' => $str($row['updated_at'] ?? null),
    ];
}

/** Bokningen i nyckelns kund (och tillåtet bolag), annars 404. @return array<string, mixed> */
function flow_api_calendar_load(string $id): array
{
    flow_api_calendar_boot();
    if (preg_match('/\A[1-9]\d{0,9}\z/', $id) !== 1) {
        throw flow_api_not_found('Bokningen');
    }
    if (function_exists('flow_booking_cache_forget')) {
        flow_booking_cache_forget(); // processminnet är inte kundnyckelat
    }
    $row = flow_get_booking(flow_store(), (int) $id); // getBooking filtrerar på tenant_id
    if (!is_array($row)) {
        throw flow_api_not_found('Bokningen');
    }

    return $row;
}

/** Översätter core-undantag till API-fel. */
function flow_api_calendar_write(callable $fn): mixed
{
    flow_api_calendar_boot();
    try {
        return $fn();
    } catch (InvalidArgumentException $e) {
        $m = $e->getMessage();
        if ($m === 'Bokningen finns inte.') {
            throw flow_api_not_found('Bokningen');
        }
        if ($m === 'Inte behörig.') {
            throw new FlowApiException(403, 'forbidden', 'Inte behörig.');
        }
        if ($m === 'Bokningen är avbokad.') {
            throw new FlowApiException(409, 'conflict', 'Bokningen är avbokad och kan inte ändras.');
        }
        if ($m === 'Vem åker?') {
            throw flow_api_invalid([['field' => 'assignees', 'message' => 'Minst ett känt namn krävs (namn ur kundens personlista).']]);
        }
        throw flow_api_invalid([['field' => 'body', 'message' => $m]]);
    }
}

/** Tidpunkt ur kroppen («Y-m-d H:i:s»), eller null och ett fel i $errors. @param array<string, mixed> $body @param list<array{field: string, message: string}> $errors */
function flow_api_calendar_body_time(array $body, string $field, array &$errors): ?string
{
    $v = $body[$field] ?? null;
    $t = is_string($v) ? flow_api_parse_datetime($v) : null;
    if ($t === null) {
        $errors[] = ['field' => $field, 'message' => 'Datum eller tidpunkt (YYYY-MM-DD HH:MM eller ISO 8601).'];
    }

    return $t;
}

/** Namnlistan ur kroppen (lista eller text). @param array<string, mixed> $body @param list<array{field: string, message: string}> $errors @return list<string>|null */
function flow_api_calendar_body_assignees(array $body, array &$errors): ?array
{
    if (!array_key_exists('assignees', $body)) {
        return null;
    }
    $raw = $body['assignees'];
    $list = is_string($raw) ? [$raw] : (is_array($raw) && array_is_list($raw) ? $raw : null);
    $names = [];
    foreach ($list ?? [] as $n) {
        if (!is_string($n) || mb_strlen(trim($n)) > 100) {
            $list = null;
            break;
        }
        if (trim($n) !== '') {
            $names[] = trim($n);
        }
    }
    if ($list === null || count($names) > 10) {
        $errors[] = ['field' => 'assignees', 'message' => 'Lista med högst 10 namn (text, högst 100 tecken).'];

        return null;
    }

    return $names;
}

const FLOW_API_CALENDAR_FIELDS = ['customer', 'contact_id', 'assignees', 'starts_at', 'ends_at', 'job_type', 'notes', 'email', 'phone', 'address'];

flow_api_register('GET', '/calendar', static function (array $ctx, array $params, array $req): array {
    flow_api_calendar_boot();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $text = mb_strtolower(flow_api_query_str($q, 'q', 100));
    $status = flow_api_query_str($q, 'status', 12);
    if ($status !== '' && !in_array($status, FLOW_API_CALENDAR_STATUSES, true)) {
        throw flow_api_invalid([['field' => 'status', 'message' => 'booked (förval) eller cancelled.']]);
    }
    $type = mb_strtolower(flow_api_query_str($q, 'type', 64));
    $err = [];
    $fromRaw = flow_api_query_str($q, 'from', 40);
    $toRaw = flow_api_query_str($q, 'to', 40);
    $from = $fromRaw === '' ? date('Y-m-d 00:00:00') : flow_api_parse_datetime($fromRaw);
    $to = $toRaw === '' ? null : flow_api_parse_datetime($toRaw);
    if ($from === null) {
        $err[] = ['field' => 'from', 'message' => 'Datum eller tidpunkt (YYYY-MM-DD).'];
    }
    if ($toRaw !== '' && $to === null) {
        $err[] = ['field' => 'to', 'message' => 'Datum eller tidpunkt (YYYY-MM-DD).'];
    }
    if ($err === [] && $to === null) {
        $to = (new DateTimeImmutable((string) $from))->modify('+90 days')->format('Y-m-d H:i:s');
    }
    if ($err === [] && $to !== null && $from !== null) {
        if ($to <= $from) {
            $err[] = ['field' => 'to', 'message' => 'Måste vara efter from.'];
        } elseif ((new DateTimeImmutable($to))->getTimestamp() - (new DateTimeImmutable($from))->getTimestamp() > FLOW_API_CALENDAR_RANGE_DAYS * 86400) {
            $err[] = ['field' => 'to', 'message' => 'Högst ' . FLOW_API_CALENDAR_RANGE_DAYS . ' dagar mellan from och to.'];
        }
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    if (function_exists('flow_booking_cache_forget')) {
        flow_booking_cache_forget();
    }
    $match = [];
    $store = flow_store();
    if ($status === 'cancelled') {
        // Fönsterfrågan i core ger bara aktiva bokningar. Avbokade läses ur kundens bokningslista (högst 5000 rader per anrop).
        $source = [];
        for ($off = 0; $off < 5000; $off += 1000) {
            $chunk = $store->listAllBookings(1000, $off); // tenant-filtrerad
            foreach ($chunk as $row) {
                if (is_array($row) && ($row['status'] ?? '') === 'cancelled' && (string) $row['starts_at'] < (string) $to && (string) ($row['ends_at'] ?: $row['starts_at']) > (string) $from) {
                    $source[] = $row;
                }
            }
            if (count($chunk) < 1000) {
                break;
            }
        }
    } else {
        $source = $store->bookingsBetween((string) $from, (string) $to); // tenant-filtrerad, bara aktiva
    }
    foreach ($source as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (function_exists('flow_company_allowed') && !flow_company_allowed(flow_booking_company($row))) {
            continue;
        }
        $view = flow_api_calendar_view($row);
        if ($status !== '' && $view['status'] !== $status) {
            continue;
        }
        if ($type !== '' && !str_contains(mb_strtolower((string) ($view['job_type'] ?? '')), $type)) {
            continue;
        }
        if ($text !== '' && !str_contains(mb_strtolower(implode("\n", [
            (string) $view['customer'], (string) $view['address'], (string) $view['notes'], (string) $view['email'], (string) $view['phone'], implode(' ', $view['assignees']),
        ])), $text)) {
            continue;
        }
        $match[] = $view;
    }
    usort($match, static fn (array $a, array $b): int => [$a['starts_at'], $a['id']] <=> [$b['starts_at'], $b['id']]);
    $slice = array_slice($match, $page['offset'], $page['limit']);

    return flow_api_list_response($slice, $page, count($match), count($match) > $page['offset'] + $page['limit']);
}, ['scope' => 'read']);

flow_api_register('GET', '/calendar/{id}', static function (array $ctx, array $params): array {
    return flow_api_ok(flow_api_calendar_view(flow_api_calendar_load(flow_api_id_param($params))));
}, ['scope' => 'read']);

flow_api_register('POST', '/calendar', static function (array $ctx, array $params, array $req): array {
    flow_api_calendar_boot();
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, FLOW_API_CALENDAR_FIELDS);
    $customer = flow_api_body_str($body, 'customer', 200, $err);
    $contactId = flow_api_body_str($body, 'contact_id', 64, $err);
    $jobType = flow_api_body_str($body, 'job_type', 64, $err);
    $notes = flow_api_body_str($body, 'notes', 4000, $err);
    $email = flow_api_body_str($body, 'email', 190, $err);
    $phone = flow_api_body_str($body, 'phone', 40, $err);
    $address = flow_api_body_str($body, 'address', 250, $err);
    $names = flow_api_calendar_body_assignees($body, $err);
    if ($names === null || $names === []) {
        if (!array_key_exists('assignees', $body)) {
            $err[] = ['field' => 'assignees', 'message' => 'Minst en person krävs.'];
        } elseif (array_filter($err, static fn (array $e): bool => $e['field'] === 'assignees') === []) {
            $err[] = ['field' => 'assignees', 'message' => 'Minst en person krävs.'];
        }
    }
    $starts = null;
    if (!array_key_exists('starts_at', $body)) {
        $err[] = ['field' => 'starts_at', 'message' => 'Starttiden krävs.'];
    } else {
        $starts = flow_api_calendar_body_time($body, 'starts_at', $err);
    }
    $ends = array_key_exists('ends_at', $body) ? flow_api_calendar_body_time($body, 'ends_at', $err) : null;
    if ($starts !== null && $ends !== null && $ends <= $starts) {
        $err[] = ['field' => 'ends_at', 'message' => 'Måste vara efter starts_at.'];
    }
    $hasContact = $contactId !== null && $contactId !== '';
    if (!$hasContact && ($customer === null || $customer === '')) {
        $err[] = ['field' => 'customer', 'message' => 'customer eller contact_id krävs.'];
    }
    if ($hasContact && flow_kontakt_get($contactId) === null) { // tenant-filtrerad
        $err[] = ['field' => 'contact_id', 'message' => 'Kontakten finns inte.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    $details = array_filter([
        'notes' => $notes,
        'email' => $email,
        'phone' => $phone,
        'address' => $address,
        'contact_id' => $hasContact ? $contactId : null,
    ], static fn ($v): bool => $v !== null && $v !== '');
    $row = flow_api_calendar_write(static fn (): array => flow_create_booking(
        flow_store(),
        (string) $customer,
        (array) $names,
        (string) $starts,
        $ends,
        $jobType !== null && $jobType !== '' ? $jobType : null,
        $details,
        false // ingen kundnotis
    ));
    $res = flow_api_created(flow_api_calendar_view($row));
    $res['target'] = ['type' => 'calendar', 'id' => (string) (int) $row['id']];

    return $res;
});

flow_api_register('PATCH', '/calendar/{id}', static function (array $ctx, array $params, array $req): array {
    flow_api_calendar_boot();
    $row = flow_api_calendar_load(flow_api_id_param($params));
    $id = (int) $row['id'];
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, [...array_diff(FLOW_API_CALENDAR_FIELDS, ['contact_id']), 'status']);
    $fields = [];
    $customer = flow_api_body_str($body, 'customer', 200, $err);
    if ($customer !== null) {
        $fields['customer'] = $customer;
    }
    foreach (['job_type' => 64, 'notes' => 4000, 'email' => 190, 'phone' => 40, 'address' => 250] as $f => $max) {
        $v = flow_api_body_str($body, $f, $max, $err);
        if ($v !== null) {
            $fields[$f] = $v;
        }
    }
    $names = flow_api_calendar_body_assignees($body, $err);
    if (array_key_exists('assignees', $body) && ($names === null || $names === [])) {
        if (array_filter($err, static fn (array $e): bool => $e['field'] === 'assignees') === []) {
            $err[] = ['field' => 'assignees', 'message' => 'Minst en person krävs.'];
        }
    } elseif ($names !== null) {
        $fields['assignees'] = $names;
    }
    foreach (['starts_at', 'ends_at'] as $f) {
        if (array_key_exists($f, $body)) {
            $t = flow_api_calendar_body_time($body, $f, $err);
            if ($t !== null) {
                $fields[$f] = $t;
            }
        }
    }
    if (isset($fields['starts_at'], $fields['ends_at']) && $fields['ends_at'] <= $fields['starts_at']) {
        $err[] = ['field' => 'ends_at', 'message' => 'Måste vara efter starts_at.'];
    }
    $cancel = false;
    if (array_key_exists('status', $body)) {
        if ($body['status'] !== 'cancelled') {
            $err[] = ['field' => 'status', 'message' => 'Bara cancelled (avboka) kan sättas. Bokningar raderas inte.'];
        } else {
            $cancel = true;
        }
    }
    if ($fields === [] && !$cancel && $err === []) {
        $err[] = ['field' => 'body', 'message' => 'Inga fält att ändra.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    $out = flow_api_calendar_write(static function () use ($id, $fields, $cancel, $row): array {
        $store = flow_store();
        $cur = $row;
        if ($fields !== []) {
            $cur = flow_update_booking($store, $id, $fields, true); // tyst: inget flyttmejl i kön
        }
        if ($cancel && ($cur['status'] ?? '') !== 'cancelled') {
            $cur = flow_cancel_booking($store, $id, 'api');
        }

        return $cur;
    });
    $res = flow_api_ok(flow_api_calendar_view($out));
    $res['target'] = ['type' => 'calendar', 'id' => (string) $id];

    return $res;
});
