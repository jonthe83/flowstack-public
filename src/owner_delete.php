<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Tar bort en ägare från ordern och den länkade kontakten.
 * Listan är samma som ordrar.owner_pick_align skriver: kontaktens ägare när
 * ordern redan har ägarkort, med telefon och mejl från kontakten.
 * Kontakten skrivs först. Misslyckas den rörs inte ordern.
 * Hook: dry=1 är standard, dry=0 kräver confirm=CONFIRM.
 * Inloggad session (session=1, bara från index) sparar direkt.
 * Inget Fortnox, inget mejl, inga fullmaktsfält.
 */

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_owner_delete_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return [
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'ordrar.owner_delete',
            'status' => 401,
        ];
    }
    unset($input['session']);

    return flow_owner_delete_run($store, $input);
}

/**
 * Inloggad order-sida. Knappen har redan frågat. Ingen confirm=CONFIRM.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_owner_delete_session(FlowStore $store, array $input): array
{
    $input['session'] = 1;

    return flow_owner_delete_run($store, $input);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_owner_delete_run(FlowStore $store, array $input): array
{
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;
    $action = 'ordrar.owner_delete';
    $session = !empty($input['session']);
    $dry = $session
        ? false
        : (function_exists('flow_fastighet_refresh_wants_dry')
            ? flow_fastighet_refresh_wants_dry($input)
            : true);
    $undo = trim((string) ($input['undo'] ?? ''));
    if ($undo !== '') {
        if (!$session && $dry) {
            return [
                'ok' => true,
                'action' => $action,
                'dry' => 1,
                'written' => 0,
                'batch_id' => $undo,
                'status' => 200,
            ];
        }
        if (!$session && trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
            return flow_owner_delete_fail('dry=0 kräver confirm=CONFIRM', 422, $action);
        }
        if (!function_exists('flow_order_fastighet_undo')) {
            return flow_owner_delete_fail('Ångringen saknas.', 503, $action);
        }

        return flow_order_fastighet_undo($store, ['batch_id' => $undo]);
    }
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    if ($orderId <= 0) {
        return flow_owner_delete_fail('ange order_id', 422, $action, $dry);
    }
    if (!array_key_exists('owner_index', $input) || is_array($input['owner_index'])) {
        return flow_owner_delete_fail('ange owner_index', 422, $action, $dry, $orderId);
    }
    $index = (int) $input['owner_index'];
    $order = function_exists('flow_purchase_get') ? flow_purchase_get($orderId) : null;
    if (!is_array($order)) {
        return flow_owner_delete_fail('order saknas', 404, $action, $dry, $orderId);
    }
    $contactId = trim((string) ($order['contact_id'] ?? ''));
    $contact = null;
    if ($contactId !== '' && function_exists('flow_kontakt_get')) {
        try {
            $loaded = flow_kontakt_get($contactId);
            $contact = is_array($loaded) ? $loaded : null;
        } catch (Throwable) {
            $contact = null;
        }
    }
    $pairs = flow_owner_delete_pairs($order, is_array($contact) ? $contact : []);
    $people = [];
    foreach ($pairs as $pair) {
        $people[] = $pair['row'];
    }
    if ($index < 0 || $index >= count($people)) {
        return flow_owner_delete_fail('ägaren finns inte', 422, $action, $dry, $orderId);
    }
    if (count($people) < 2) {
        return flow_owner_delete_fail('Minst en ägare måste finnas kvar', 422, $action, $dry, $orderId);
    }
    $victim = $people[$index];
    $haveName = function_exists('flow_owner_pick_person_name')
        ? flow_owner_pick_person_name($victim)
        : trim((string) ($victim['name'] ?? ''));
    $huvudIndex = flow_owner_delete_huvud_index($people, $order);
    $removedHuvud = $index === $huvudIndex;
    $nextPairs = [];
    foreach ($pairs as $i => $pair) {
        if ($i === $index) {
            continue;
        }
        $nextPairs[] = $pair;
    }
    $next = [];
    foreach ($nextPairs as $pair) {
        $next[] = $pair['row'];
    }
    $newHuvud = $removedHuvud ? 0 : ($huvudIndex > $index ? $huvudIndex - 1 : $huvudIndex);
    $next = flow_owner_delete_with_roles($next, $newHuvud, $removedHuvud);
    $base = [
        'ok' => true,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'order_id' => $orderId,
        'written' => 0,
        'index' => $index,
        'removed' => $haveName,
        'before' => ['owners' => flow_owner_delete_public($people, $huvudIndex)],
        'after' => ['owners' => flow_owner_delete_public($next, $newHuvud)],
        'status' => 200,
    ];
    if ($dry) {
        return flow_owner_delete_scrub($base);
    }
    if (!$session && trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
        return flow_owner_delete_fail('dry=0 kräver confirm=CONFIRM', 422, $action, false, $orderId);
    }
    $postedName = trim((string) ($input['owner_name'] ?? ''));
    $postedMask = trim((string) ($input['pnr_mask'] ?? ''));
    if ($postedName === '' && $postedMask === '') {
        return flow_owner_delete_fail('ange owner_name eller pnr_mask', 422, $action, false, $orderId);
    }
    $rawPnr = trim((string) ($victim['personnummer'] ?? $victim['pnr'] ?? ''));
    if (($postedName !== '' && $postedName !== $haveName) || ($postedMask !== '' && !flow_owner_delete_mask_ok($postedMask, $rawPnr))) {
        return flow_owner_delete_fail('Ägarlistan har ändrats sedan sidan öppnades.', 409, $action, false, $orderId);
    }
    if (!function_exists('flow_fastighet_order_slice') || !function_exists('flow_fastighet_undo_add') || !function_exists('flow_purchase_patch')) {
        return flow_owner_delete_fail('Kunde inte spara ångringen.', 503, $action, false, $orderId);
    }
    $orderSlice = flow_fastighet_order_slice($order);
    $contactSlice = null;
    if (is_array($contact)) {
        $contactSlice = function_exists('flow_owner_pick_contact_before')
            ? flow_owner_pick_contact_before($contact)
            : ['owners' => is_array($contact['owners'] ?? null) ? $contact['owners'] : []];
    }
    $batch = function_exists('flow_fastighet_batch_id') ? flow_fastighet_batch_id() : bin2hex(random_bytes(8));
    if (!flow_fastighet_undo_add($batch, $orderId, $contactId, $orderSlice, $contactSlice)) {
        return flow_owner_delete_fail('Kunde inte spara ångringen.', 503, $action, false, $orderId);
    }
    $display = $newHuvud >= 0 && is_array($next[$newHuvud] ?? null)
        ? (function_exists('flow_owner_pick_person_name')
            ? flow_owner_pick_person_name($next[$newHuvud])
            : trim((string) ($next[$newHuvud]['name'] ?? '')))
        : '';
    if (is_array($contact) && $contactId !== '') {
        $pool = [];
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $pool[] = $owner;
            }
        }
        $newHuvudContact = $newHuvud >= 0 ? ($nextPairs[$newHuvud]['contact_index'] ?? null) : null;
        $payload = [
            'owners' => flow_owner_delete_contact_remaining(
                $pool,
                $pairs[$index]['contact_index'] ?? null,
                is_int($newHuvudContact) ? $newHuvudContact : null,
                $removedHuvud
            ),
        ];
        if ($removedHuvud) {
            $payload['name'] = $display;
            $payload['huvudsokande'] = $display;
            $nextPerson = is_array($next[$newHuvud] ?? null) ? $next[$newHuvud] : [];
            $payload['personnummer'] = flow_owner_delete_person_pnr($nextPerson);
        }
        $wrote = function_exists('flow_owner_pick_write_contact')
            ? flow_owner_pick_write_contact($contactId, $payload)
            : false;
        if (!$wrote) {
            return flow_owner_delete_fail('Kontakten kunde inte skrivas.', 503, $action, false, $orderId);
        }
    }
    $goneEntry = [
        'name' => $haveName,
        'pnr' => flow_owner_delete_pnr_digits($rawPnr),
    ];
    $patched = flow_purchase_patch($orderId, static function (array $fresh) use ($next, $newHuvud, $removedHuvud, $goneEntry): array {
        $fresh = flow_owner_delete_apply_order($fresh, $next, $newHuvud, $removedHuvud);
        $fresh['owners_removed'] = flow_owner_delete_register($fresh['owners_removed'] ?? null, $goneEntry);
        $fresh['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');

        return $fresh;
    });
    if (!is_array($patched)) {
        if (is_array($contactSlice) && $contactId !== '' && function_exists('flow_owner_pick_write_contact')) {
            flow_owner_pick_write_contact($contactId, $contactSlice);
        }

        return flow_owner_delete_fail('order saknas', 404, $action, false, $orderId);
    }
    if (function_exists('flow_fastighet_undo_stamp')) {
        $orderNow = function_exists('flow_purchase_get') ? flow_purchase_get($orderId) : null;
        $contactAfter = null;
        if (is_array($contact) && $contactId !== '' && function_exists('flow_kontakt_get')) {
            try {
                $loadedAfter = flow_kontakt_get($contactId);
                $contactAfter = is_array($loadedAfter) ? $loadedAfter : null;
            } catch (Throwable) {
                $contactAfter = null;
            }
        }
        flow_fastighet_undo_stamp(
            $batch,
            is_array($orderNow) ? trim((string) ($orderNow['updated_at'] ?? '')) : '',
            is_array($contactAfter) ? trim((string) ($contactAfter['updated_at'] ?? '')) : '',
            is_array($orderNow) && function_exists('flow_fastighet_undo_order_hash') ? flow_fastighet_undo_order_hash($orderNow) : '',
            is_array($contactAfter) && function_exists('flow_fastighet_undo_contact_hash') ? flow_fastighet_undo_contact_hash($contactAfter) : ''
        );
    }
    $base['dry'] = 0;
    $base['written'] = 1;
    $base['batch_id'] = $batch;

    return flow_owner_delete_scrub($base);
}

/**
 * Ägarkortens ordning: orderns owners när de finns, annars kontakten.
 * Orderns rad behålls. Bara telefon och mejl fylls på från kontakten.
 * Varje kontaktrad används högst en gång.
 *
 * @param array<string, mixed> $order
 * @param array<string, mixed> $contact
 * @return list<array{row: array<string, mixed>, contact_index: int|null}>
 */
function flow_owner_delete_pairs(array $order, array $contact): array
{
    $cards = [];
    foreach (is_array($order['owners'] ?? null) ? $order['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? $owner['namn'] ?? ''));
        $pnr = function_exists('flow_owner_pick_pnr') ? flow_owner_pick_pnr($owner) : trim((string) ($owner['personnummer'] ?? ''));
        if ($name === '' && $pnr === '') {
            continue;
        }
        $cards[] = $owner;
    }
    $fromContact = $cards === [];
    if ($fromContact) {
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $cards[] = $owner;
            }
        }
    }
    if ($cards === []) {
        foreach (is_array($order['medsokande'] ?? null) ? $order['medsokande'] : [] as $owner) {
            if (is_array($owner)) {
                $cards[] = $owner;
            }
        }
    }
    $pool = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $pool[] = $owner;
        }
    }
    $used = [];
    $out = [];
    foreach ($cards as $at => $card) {
        $claim = $fromContact ? (is_array($pool[$at] ?? null) ? $at : null) : flow_owner_delete_claim($card, $pool, $used);
        if ($claim !== null) {
            $used[$claim] = true;
        }
        $match = $claim !== null && is_array($pool[$claim] ?? null) ? $pool[$claim] : null;
        $out[] = [
            'row' => flow_owner_delete_fill_contact($card, $match),
            'contact_index' => $claim,
        ];
    }

    return $out;
}

/**
 * @param array<string, mixed> $card
 * @param array<string, mixed>|null $match
 * @return array<string, mixed>
 */
function flow_owner_delete_fill_contact(array $card, ?array $match): array
{
    $row = $card;
    unset($row['_from'], $row['_kind']);
    if (!is_array($match)) {
        return $row;
    }
    foreach (['phone', 'email'] as $key) {
        $value = trim((string) ($match[$key] ?? ''));
        if ($value !== '' && trim((string) ($row[$key] ?? '')) === '') {
            $row[$key] = $value;
        }
    }

    return $row;
}

/**
 * @param list<array<string, mixed>> $pool
 * @param array<int, true> $used
 */
function flow_owner_delete_claim(array $person, array $pool, array $used): ?int
{
    $pnr = function_exists('flow_owner_pick_pnr') ? flow_owner_pick_pnr($person) : '';
    $name = function_exists('flow_owner_pick_fold')
        ? flow_owner_pick_fold(function_exists('flow_owner_pick_person_name') ? flow_owner_pick_person_name($person) : '')
        : '';
    $nameHit = null;
    foreach ($pool as $i => $other) {
        if (!is_array($other) || isset($used[$i])) {
            continue;
        }
        $otherPnr = function_exists('flow_owner_pick_pnr') ? flow_owner_pick_pnr($other) : '';
        if ($pnr !== '' && $otherPnr === $pnr) {
            return $i;
        }
        if ($nameHit === null && $name !== '') {
            $otherName = function_exists('flow_owner_pick_fold')
                ? flow_owner_pick_fold(function_exists('flow_owner_pick_person_name') ? flow_owner_pick_person_name($other) : '')
                : '';
            if ($otherName === $name) {
                $nameHit = $i;
            }
        }
    }

    return $nameHit;
}

/**
 * Tar bara bort den matchade raden. Övriga kontaktrader, även de som inte
 * ligger på ordern, behåller ordning, pnr, telefon och mejl.
 *
 * @param list<array<string, mixed>> $pool
 * @return list<array<string, mixed>>
 */
function flow_owner_delete_contact_remaining(array $pool, ?int $removeIndex, ?int $newHuvudIndex, bool $removedHuvud): array
{
    $out = [];
    foreach ($pool as $i => $owner) {
        if (!is_array($owner) || ($removeIndex !== null && $i === $removeIndex)) {
            continue;
        }
        unset($owner['_from'], $owner['_kind']);
        if ($removedHuvud) {
            $owner['contact'] = $newHuvudIndex !== null && $i === $newHuvudIndex;
        }
        $out[] = $owner;
    }

    return $out;
}

/** Personnummer som siffror (sista 10) för registret owners_removed. */
function flow_owner_delete_pnr_digits(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';

    return strlen($digits) >= 10 ? substr($digits, -10) : '';
}

/**
 * Lägger den raderade ägaren i orderns register owners_removed (utan dubbletter).
 *
 * @return list<array{name: string, pnr: string}>
 */
function flow_owner_delete_register(mixed $current, array $entry): array
{
    $out = [];
    foreach (is_array($current) ? $current : [] as $old) {
        if (!is_array($old)) {
            continue;
        }
        $same = ($entry['pnr'] !== '' && flow_owner_delete_pnr_digits((string) ($old['pnr'] ?? '')) === $entry['pnr'])
            || ($entry['pnr'] === '' && trim((string) ($old['name'] ?? '')) === $entry['name']);
        if (!$same) {
            $out[] = ['name' => trim((string) ($old['name'] ?? '')), 'pnr' => flow_owner_delete_pnr_digits((string) ($old['pnr'] ?? ''))];
        }
    }
    $out[] = ['name' => $entry['name'], 'pnr' => $entry['pnr']];

    return $out;
}

function flow_owner_delete_mask_source(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (function_exists('flow_ordrar_format_pnr')) {
        $formatted = flow_ordrar_format_pnr($raw);
        if ($formatted !== '') {
            return $formatted;
        }
    }

    return $raw;
}

function flow_owner_delete_mask_ok(string $posted, string $raw): bool
{
    $posted = trim($posted);
    if ($posted === '') {
        return false;
    }
    $source = flow_owner_delete_mask_source($raw);
    $candidates = [];
    if (function_exists('flow_ordrar_v3_mask')) {
        $candidates[] = flow_ordrar_v3_mask($source);
    }
    if (function_exists('flow_mask_pnr')) {
        $candidates[] = flow_mask_pnr($source);
    }
    foreach ($candidates as $candidate) {
        if ($candidate !== '' && $posted === $candidate) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<array<string, mixed>> $people
 */
function flow_owner_delete_huvud_index(array $people, array $order): int
{
    if ($people === []) {
        return -1;
    }
    $wantPnr = function_exists('flow_owner_pick_pnr')
        ? flow_owner_pick_pnr(['personnummer' => (string) ($order['personnummer'] ?? '')])
        : '';
    if ($wantPnr !== '') {
        foreach ($people as $i => $person) {
            if (!is_array($person)) {
                continue;
            }
            $pnr = function_exists('flow_owner_pick_pnr') ? flow_owner_pick_pnr($person) : '';
            if ($pnr !== '' && $pnr === $wantPnr) {
                return $i;
            }
        }
    }
    $wantName = trim((string) ($order['huvudsokande'] ?? ''));
    if ($wantName !== '') {
        foreach ($people as $i => $person) {
            if (!is_array($person)) {
                continue;
            }
            $name = function_exists('flow_owner_pick_person_name')
                ? flow_owner_pick_person_name($person)
                : trim((string) ($person['name'] ?? ''));
            if ($name === $wantName) {
                return $i;
            }
        }
    }
    foreach ($people as $i => $person) {
        if (is_array($person) && !empty($person['contact'])) {
            return $i;
        }
    }

    return 0;
}

/**
 * Raderas huvudsökanden flyttas rollen till första kvarvarande.
 * Övriga behåller sin contact-flagga, telefon och mejl.
 *
 * @param list<array<string, mixed>> $people
 * @return list<array<string, mixed>>
 */
function flow_owner_delete_with_roles(array $people, int $huvudIndex, bool $removedHuvud): array
{
    $out = [];
    foreach (array_values($people) as $i => $person) {
        if (!is_array($person)) {
            continue;
        }
        $row = $person;
        unset($row['_from'], $row['_kind']);
        if ($removedHuvud) {
            $row['contact'] = $i === $huvudIndex;
        }
        $out[] = $row;
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $people
 * @return list<array<string, mixed>>
 */
function flow_owner_delete_stored(array $people): array
{
    $out = [];
    foreach ($people as $person) {
        if (!is_array($person)) {
            continue;
        }
        unset($person['_from'], $person['_kind']);
        $out[] = $person;
    }

    return $out;
}

/**
 * Bara ägarfälten. Fullmakt, Fortnox och övriga nycklar lämnas.
 *
 * @param array<string, mixed> $row
 * @param list<array<string, mixed>> $people
 * @return array<string, mixed>
 */
function flow_owner_delete_person_pnr(array $person): string
{
    $raw = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
    if ($raw === '') {
        return '';
    }
    $formatted = function_exists('flow_ordrar_format_pnr') ? flow_ordrar_format_pnr($raw) : $raw;

    return $formatted !== '' ? $formatted : $raw;
}

function flow_owner_delete_apply_order(array $row, array $people, int $huvudIndex, bool $removedHuvud = false): array
{
    $stored = flow_owner_delete_stored($people);
    if ($stored === [] || $huvudIndex < 0 || $huvudIndex >= count($stored)) {
        return $row;
    }
    $med = [];
    foreach ($stored as $i => $person) {
        if ($i !== $huvudIndex) {
            $med[] = $person;
        }
    }
    $huvud = $stored[$huvudIndex];
    $row['owners'] = $stored;
    $row['medsokande'] = $med;
    $name = trim((string) ($huvud['name'] ?? ''));
    $row['huvudsokande'] = $name;
    $row['personnummer'] = flow_owner_delete_person_pnr($huvud);
    if ($removedHuvud) {
        $row['huvudsokande_address'] = trim((string) ($huvud['address'] ?? ''));
        $row['huvudsokande_andel'] = trim((string) ($huvud['andel'] ?? ''));
        $row['huvudsokande_lagfart'] = trim((string) ($huvud['lagfart'] ?? ''));
    }

    return $row;
}

/**
 * @param list<array<string, mixed>> $people
 * @return list<array{name: string, pnr_mask: string, role: string}>
 */
function flow_owner_delete_public(array $people, int $huvudIndex): array
{
    $out = [];
    foreach (array_values($people) as $i => $person) {
        if (!is_array($person)) {
            continue;
        }
        $raw = (string) ($person['personnummer'] ?? $person['pnr'] ?? '');
        $out[] = [
            'name' => function_exists('flow_owner_pick_person_name')
                ? flow_owner_pick_person_name($person)
                : trim((string) ($person['name'] ?? '')),
            'pnr_mask' => function_exists('flow_mask_pnr') ? flow_mask_pnr($raw) : '',
            'role' => $i === $huvudIndex ? 'huvud' : 'med',
        ];
    }

    return $out;
}

/**
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function flow_owner_delete_scrub(array $payload): array
{
    if (function_exists('flow_fastighet_scrub_public')) {
        $scrubbed = flow_fastighet_scrub_public($payload);
        if (is_array($scrubbed)) {
            $payload = $scrubbed;
        }
    }
    if (function_exists('flow_ordrar_scrub_pnr')) {
        $scrubbed = flow_ordrar_scrub_pnr($payload);
        if (is_array($scrubbed)) {
            return $scrubbed;
        }
    }

    return $payload;
}

/**
 * @return array<string, mixed>
 */
function flow_owner_delete_fail(string $error, int $status, string $action, bool $dry = false, int $orderId = 0): array
{
    $out = [
        'ok' => false,
        'error' => $error,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'status' => $status,
    ];
    if ($orderId > 0) {
        $out['order_id'] = $orderId;
    }

    return $out;
}
