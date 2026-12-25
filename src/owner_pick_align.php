<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Matchar befintliga ägarrutor mot Lantmäteriets ägare innan en ny ruta skapas.
 * Ett namn matchar när det är likt eller ett token-delmängd av Lantmäteriets namn.
 * Tom ruta, e-post eller platshållare matchar bara när den är den enda omatchade rutan.
 * Tvetydighet ändrar inget. Ett annat giltigt personnummer skrivs inte över.
 * dry=1 är standard. dry=0 kräver confirm=CONFIRM. Ångring sparas först.
 * Svaret har bara maskerade personnummer.
 */

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_owner_pick_align_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return [
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'ordrar.owner_pick_align',
            'status' => 401,
        ];
    }

    return flow_owner_pick_align_run($store, $input);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_owner_pick_align_run(FlowStore $store, array $input): array
{
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;
    $action = 'ordrar.owner_pick_align';
    $dry = function_exists('flow_fastighet_refresh_wants_dry')
        ? flow_fastighet_refresh_wants_dry($input)
        : true;
    $undo = trim((string) ($input['undo'] ?? ''));
    if ($undo !== '') {
        if ($dry) {
            return [
                'ok' => true,
                'action' => $action,
                'dry' => 1,
                'written' => 0,
                'batch_id' => $undo,
                'status' => 200,
            ];
        }
        if (trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
            return flow_owner_pick_fail('dry=0 kräver confirm=CONFIRM', 422, $action);
        }
        if (!function_exists('flow_order_fastighet_undo')) {
            return flow_owner_pick_fail('Ångringen saknas.', 503, $action);
        }

        return flow_order_fastighet_undo($store, ['batch_id' => $undo]);
    }
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    if ($orderId <= 0) {
        return flow_owner_pick_fail('ange order_id', 422, $action, $dry);
    }
    $order = function_exists('flow_purchase_get') ? flow_purchase_get($orderId) : null;
    if (!is_array($order)) {
        return flow_owner_pick_fail('order saknas', 404, $action, $dry, $orderId);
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
    $pool = flow_owner_pick_collect(is_array($contact) ? $contact : [], $order);
    $strong = [];
    foreach ($pool as $person) {
        if (flow_owner_pick_pnr($person) !== '') {
            $strong[] = $person;
        }
    }
    $emails = flow_owner_pick_email_trio(is_array($contact) ? $contact : []);
    $plan = flow_owner_pick_align_existing($pool, $strong, $emails, flow_owner_pick_confirmed_map($input));
    $next = flow_owner_pick_repair_next($plan, $strong);
    $beforeOwners = flow_owner_pick_public_list($pool);
    $afterOwners = flow_owner_pick_public_list($next ?? $pool);
    $base = [
        'ok' => true,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'order_id' => $orderId,
        'written' => 0,
        'warnings' => $plan['warnings'],
        'matches' => is_array($plan['matches'] ?? null) ? $plan['matches'] : [],
        'before' => ['owners' => $beforeOwners, 'emails' => $emails],
        'after' => [
            'owners' => $afterOwners,
            'emails' => $plan['emails'],
        ],
        'status' => 200,
    ];
    if ($plan['ambiguous'] || $next === null) {
        $base['after'] = ['owners' => $beforeOwners, 'emails' => $emails];

        return $base;
    }
    $sameOwners = flow_owner_pick_same_people($pool, $next);
    $sameEmails = $plan['emails'] === $emails;
    if ($sameOwners && $sameEmails) {
        return $base;
    }
    if ($dry) {
        return $base;
    }
    if (trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
        return flow_owner_pick_fail('dry=0 kräver confirm=CONFIRM', 422, $action, false, $orderId);
    }
    if (!function_exists('flow_fastighet_order_slice') || !function_exists('flow_fastighet_undo_add') || !function_exists('flow_purchase_patch')) {
        return flow_owner_pick_fail('Kunde inte spara ångringen.', 503, $action, false, $orderId);
    }
    $orderSlice = flow_fastighet_order_slice($order);
    $contactSlice = null;
    if (is_array($contact)) {
        $contactSlice = flow_owner_pick_contact_before($contact);
    }
    $batch = function_exists('flow_fastighet_batch_id') ? flow_fastighet_batch_id() : bin2hex(random_bytes(8));
    if (!flow_fastighet_undo_add($batch, $orderId, $contactId, $orderSlice, $contactSlice)) {
        return flow_owner_pick_fail('Kunde inte spara ångringen.', 503, $action, false, $orderId);
    }
    $nextStored = flow_owner_pick_stored_people($next);
    $previousOwners = [];
    if (is_array($contact)) {
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $previousOwners[] = $owner;
            }
        }
    }
    $display = flow_owner_pick_display_owner($previousOwners, $next);
    if (is_array($contact) && $contactId !== '') {
        $payload = [
            'owners' => flow_owner_pick_contact_owners($previousOwners, $next),
            'name' => $display,
            'huvudsokande' => $display,
            'email' => $plan['emails'][0],
            'email2' => $plan['emails'][1],
            'email3' => $plan['emails'][2],
        ];
        if (!flow_owner_pick_write_contact($contactId, $payload)) {
            return flow_owner_pick_fail('Kontakten kunde inte skrivas.', 503, $action, false, $orderId);
        }
    }
    $patched = flow_purchase_patch($orderId, static function (array $fresh) use ($nextStored, $contact): array {
        if (function_exists('flow_ordrar_replace_lm_owners') && $nextStored !== []) {
            $fresh = flow_ordrar_replace_lm_owners($fresh, $nextStored, is_array($contact) ? $contact : null);
        }
        $fresh['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');

        return $fresh;
    });
    if (!is_array($patched)) {
        if (is_array($contactSlice) && $contactId !== '') {
            flow_owner_pick_write_contact($contactId, $contactSlice);
        }

        return flow_owner_pick_fail('order saknas', 404, $action, false, $orderId);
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

    return $base;
}

/**
 * @param array<string, mixed> $plan
 * @param list<array<string, mixed>> $strong
 * @return list<array<string, mixed>>|null
 */
function flow_owner_pick_repair_next(array $plan, array $strong): ?array
{
    if (!empty($plan['ambiguous'])) {
        return null;
    }
    if (!empty($plan['use_merge'])) {
        return is_array($plan['slots'] ?? null) ? array_values($plan['slots']) : [];
    }
    if ($strong === []) {
        return null;
    }
    $out = [];
    foreach ($strong as $person) {
        if (!is_array($person)) {
            continue;
        }
        $name = trim((string) ($person['name'] ?? $person['namn'] ?? ''));
        if ($name === '') {
            continue;
        }
        $out[] = flow_owner_pick_apply_person($person, $person, $name);
        if (count($out) >= 2) {
            break;
        }
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $existing
 * @param list<array<string, mixed>> $lm
 * @param list<string> $emails
 * @return array{slots: list<array<string, mixed>>, warnings: list<string>, ambiguous: bool, use_merge: bool, emails: list<string>}
 */
function flow_owner_pick_align_existing(array $existing, array $lm, array $emails, array $confirmed = []): array
{
    $slots = [];
    foreach ($existing as $person) {
        if (is_array($person)) {
            $slots[] = $person;
        }
    }

    return flow_owner_pick_align($slots, $lm, $emails, $confirmed);
}

/**
 * @param list<array<string, mixed>> $slots
 * @param list<array<string, mixed>> $lm
 * @param list<string> $emails
 * @return array{slots: list<array<string, mixed>>, warnings: list<string>, ambiguous: bool, use_merge: bool, emails: list<string>}
 */
function flow_owner_pick_align(array $slots, array $lm, array $emails = [], array $confirmed = []): array
{
    $slots = flow_owner_pick_people($slots);
    $lm = flow_owner_pick_people($lm);
    $emails = flow_owner_pick_email_list($emails);
    foreach ($slots as $si => $slot) {
        // collect() sätter _from till radens plats i kontaktens owners (eller -1). Annars platsen i listan.
        if (!array_key_exists('_from', $slot)) {
            $slots[$si]['_from'] = $si;
        }
    }
    $original = $slots;
    $warnings = [];
    $matches = [];
    $claims = [];
    $kinds = [];
    $conflict = false;
    $clashLm = [];
    foreach ($slots as $si => $slot) {
        $name = flow_owner_pick_person_name($slot);
        if (flow_owner_pick_is_soft($name)) {
            continue;
        }
        $hits = [];
        $pnrClash = false;
        $slotPnrKey = flow_owner_pick_pnr($slot);
        if ($slotPnrKey !== '') {
            foreach ($lm as $li => $person) {
                if (flow_owner_pick_pnr($person) !== $slotPnrKey) {
                    continue;
                }
                // Radens namn hör till en annan LM-ägare: numret ligger fel (gammal platssynk). Raden lämnas orörd.
                $other = flow_owner_pick_pnr_name_clash($name, $person, $lm);
                if ($other !== null) {
                    $clashLm[$other] = true;
                    $warnings[] = 'Ägaren har ett annat personnummer och lämnas.';
                    $conflict = true;
                    $pnrClash = true;
                    continue;
                }
                // Numret stämmer men namnet ger ingen träff mot LM-personen: obekräftad fråga, inte automatisk träff.
                $hits[] = ['lm' => $li, 'kind' => flow_owner_pick_match_kind($name, flow_owner_pick_person_name($person)) === '' ? 'pnr_name' : 'pnr'];
            }
        }
        if ($hits === [] && empty($pnrClash)) {
            $clash = false;
            foreach ($lm as $li => $person) {
                $kind = flow_owner_pick_match_kind($name, flow_owner_pick_person_name($person));
                if ($kind === '') {
                    continue;
                }
                $personPnr = flow_owner_pick_pnr($person);
                // Ett annat personnummer är en annan person med samma namn: raden lämnas orörd.
                if ($slotPnrKey !== '' && $personPnr !== '' && $personPnr !== $slotPnrKey) {
                    $clash = true;
                    $clashLm[$li] = true;
                    continue;
                }
                $hits[] = ['lm' => $li, 'kind' => $kind];
            }
            if ($clash && $hits === []) {
                $warnings[] = 'Ägaren har ett annat personnummer och lämnas.';
                $conflict = true;
            }
        }
        if (count($hits) > 1) {
            return flow_owner_pick_ambiguous_result($original, $emails);
        }
        if (count($hits) === 1) {
            $claims[$si] = $hits[0]['lm'];
            $kinds[$si] = $hits[0]['kind'];
        }
    }
    $grouped = [];
    foreach ($claims as $si => $li) {
        $grouped[$li][] = $si;
    }
    // Flera rutor för samma LM-person är samma person skriven två gånger. Rutan som inte är
    // ett exakt namn eller personnummer (oftast kontaktens egen) behålls och tar över det
    // som saknas från de andra. Utan en säker träff (exakt namn eller personnummer) eller med
    // två olika personnummer är det tvetydigt.
    $keeper = [];
    foreach ($grouped as $li => $indexes) {
        if (count($indexes) < 2) {
            continue;
        }
        $sure = [];
        $pnrs = [];
        foreach ($indexes as $si) {
            if (in_array($kinds[$si] ?? '', ['exact', 'pnr'], true)) {
                $sure[] = $si;
            }
            $key = flow_owner_pick_pnr($slots[$si]);
            if ($key !== '') {
                $pnrs[$key] = true;
            }
        }
        if ($sure === [] || count($pnrs) > 1) {
            return flow_owner_pick_ambiguous_result($original, $emails);
        }
        $keeper[$li] = $indexes[0];
        foreach ($indexes as $si) {
            if (!in_array($kinds[$si] ?? '', ['exact', 'pnr'], true)) {
                $keeper[$li] = $si;
                break;
            }
        }
    }
    // LM-personen med ett annat personnummer läggs inte till i align (som förut), planen för Spara tar den ändå.
    $usedLm = $clashLm;
    $updated = false;
    $pending = false;
    foreach ($claims as $si => $li) {
        $usedLm[$li] = true;
        if (isset($keeper[$li]) && $keeper[$li] !== $si) {
            continue;
        }
        $typed = flow_owner_pick_person_name($slots[$si]);
        $lmName = flow_owner_pick_person_name($lm[$li]);
        $kind = $kinds[$si] ?? '';
        // Samma efternamn ihop/isär godkänns bara när första förnamnet är detsamma, annars frågar vi.
        $sameFirst = $kind === 'surname'
            && (flow_owner_pick_fold_tokens($typed)[0] ?? '#') === (flow_owner_pick_fold_tokens($lmName)[0] ?? '');
        $accepted = in_array($kind, ['exact', 'pnr'], true) || $sameFirst
            || (isset($confirmed[$si]) && (int) $confirmed[$si] === (int) $li);
        if (!$accepted) {
            $prompt = 'Matcha ' . $typed . ' med ' . $lmName . '?';
            $warnings[] = $prompt;
            $matches[] = [
                'slot' => $si,
                'from' => (int) ($slots[$si]['_from'] ?? -1),
                'lm' => $li,
                'typed' => $typed,
                'lm_name' => $lmName,
                'prompt' => $prompt,
            ];
            $pending = true;
            continue;
        }
        $slotPnr = flow_owner_pick_pnr($slots[$si]);
        $lmPnr = flow_owner_pick_pnr($lm[$li]);
        if ($slotPnr !== '' && $lmPnr !== '' && $slotPnr !== $lmPnr) {
            $warnings[] = 'Ägaren har ett annat personnummer och lämnas.';
            $conflict = true;
            continue;
        }
        $slots[$si] = flow_owner_pick_apply_person(
            $slots[$si],
            $lm[$li],
            flow_owner_pick_display_name($typed, $lmName)
        );
        $slots[$si]['_lm'] = true;
        foreach ($grouped[$li] ?? [] as $other) {
            if ($other === $si) {
                continue;
            }
            $slots[$si] = flow_owner_pick_merge_fields($slots[$si], $slots[$other]);
            $slots[$other]['_drop'] = true;
        }
        $updated = true;
    }
    $unmatchedSlots = [];
    foreach ($slots as $si => $_slot) {
        if (!isset($claims[$si])) {
            $unmatchedSlots[] = $si;
        }
    }
    $unmatchedLm = [];
    foreach ($lm as $li => $_person) {
        if (!isset($usedLm[$li])) {
            $unmatchedLm[] = $li;
        }
    }
    $softSlots = [];
    foreach ($unmatchedSlots as $si) {
        if (flow_owner_pick_is_soft(flow_owner_pick_person_name($slots[$si]))) {
            $softSlots[] = $si;
        }
    }
    if (count($softSlots) >= 2 && $unmatchedLm !== [] && count($unmatchedSlots) === count($softSlots)) {
        $warnings[] = 'Flera tomma rutor. Ingen ägare ändrades.';
        $pending = true;
    } elseif (count($unmatchedSlots) === 1 && count($softSlots) === 1 && $unmatchedLm !== []) {
        if (count($unmatchedLm) > 1) {
            return flow_owner_pick_ambiguous_result($original, $emails);
        }
        if (count($unmatchedLm) === 1) {
            $si = $softSlots[0];
            $li = $unmatchedLm[0];
            $typed = flow_owner_pick_person_name($slots[$si]);
            $room = flow_owner_pick_email_room($emails, $typed);
            if (flow_owner_pick_is_email($typed) && $room === 'full') {
                $warnings[] = 'E-posten får inte plats. Namnet lämnas.';
                $pending = true;
            } else {
                if ($room === 'placed') {
                    $emails = flow_owner_pick_place_email($emails, $typed);
                }
                $slots[$si] = flow_owner_pick_apply_person(
                    $slots[$si],
                    $lm[$li],
                    flow_owner_pick_display_name($typed, flow_owner_pick_person_name($lm[$li]))
                );
                $usedLm[$li] = true;
                $updated = true;
                $unmatchedLm = [];
            }
        }
    } elseif ($unmatchedLm === [] && $softSlots !== [] && $claims !== []) {
        $drop = [];
        foreach ($softSlots as $si) {
            $typed = flow_owner_pick_person_name($slots[$si]);
            if (flow_owner_pick_is_email($typed)) {
                $room = flow_owner_pick_email_room($emails, $typed);
                if ($room === 'full') {
                    $warnings[] = 'E-posten får inte plats. Namnet lämnas.';
                    $pending = true;
                    continue;
                }
                if ($room === 'placed') {
                    $emails = flow_owner_pick_place_email($emails, $typed);
                }
            }
            $drop[$si] = true;
            $updated = true;
        }
        if ($drop !== []) {
            $kept = [];
            foreach ($slots as $si => $slot) {
                if (!isset($drop[$si])) {
                    $kept[] = $slot;
                }
            }
            $slots = $kept;
        }
    }
    if ($updated || $conflict) {
        while ($unmatchedLm !== []) {
            $emptyAt = null;
            foreach ($slots as $si => $slot) {
                if (trim(flow_owner_pick_person_name($slot)) === '' && flow_owner_pick_pnr($slot) === '') {
                    $emptyAt = $si;
                    break;
                }
            }
            $li = array_shift($unmatchedLm);
            if (!is_int($li)) {
                break;
            }
            $lmName = flow_owner_pick_person_name($lm[$li]);
            if ($lmName === '') {
                continue;
            }
            if ($emptyAt !== null) {
                $slots[$emptyAt] = flow_owner_pick_apply_person($slots[$emptyAt], $lm[$li], $lmName);
                $slots[$emptyAt]['_lm'] = true;
            } else {
                $slots[] = ['_lm' => true] + flow_owner_pick_apply_person([], $lm[$li], $lmName);
            }
            $updated = true;
        }
    }
    if ($pending && !$updated && !$conflict) {
        $slots = $original;
    } else {
        $kept = [];
        foreach ($slots as $slot) {
            if (!empty($slot['_drop'])) {
                continue;
            }
            $kept[] = $slot;
        }
        $slots = flow_owner_pick_cap(flow_owner_pick_filled($kept), max(2, count($lm)));
    }
    $useMerge = $updated || $conflict || $pending;
    if (!$useMerge) {
        foreach ($original as $slot) {
            $typed = flow_owner_pick_person_name($slot);
            if (!flow_owner_pick_is_email($typed)) {
                continue;
            }
            if (flow_owner_pick_email_room($emails, $typed) === 'placed') {
                $emails = flow_owner_pick_place_email($emails, $typed);
            }
        }
    }

    return [
        'slots' => $useMerge ? $slots : $original,
        'warnings' => array_values(array_unique($warnings)),
        'matches' => $matches,
        'ambiguous' => false,
        'use_merge' => $useMerge,
        'emails' => $emails,
    ];
}

/**
 * Fler än max rutor: rutor som inte kommer från Lantmäteriet och inte är kontaktpersonen
 * går först, bakifrån. En LM-ägare eller kontaktpersonen tappas aldrig.
 *
 * @param list<array<string, mixed>> $slots
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_cap(array $slots, int $max): array
{
    for ($i = count($slots) - 1; $i >= 0 && count($slots) > $max; $i--) {
        if (empty($slots[$i]['_lm']) && empty($slots[$i]['contact']) && !flow_owner_pick_has_details($slots[$i])) {
            array_splice($slots, $i, 1);
        }
    }
    foreach ($slots as $i => $slot) {
        unset($slots[$i]['_lm']);
    }

    return array_values($slots);
}

/** Rad med mobil, mejl eller kontaktroll: den tappar aldrig sina uppgifter. */
function flow_owner_pick_has_details(array $slot): bool
{
    return trim((string) ($slot['phone'] ?? '')) !== '' || trim((string) ($slot['email'] ?? '')) !== '' || !empty($slot['contact']);
}

/**
 * Radens namn hör till en annan LM-ägare än den som har radens personnummer. Ger den andra ägarens
 * plats, annars null. Helt annan stavning som inte liknar någon LM-ägare (samma pnr) räknas inte.
 *
 * @param array<string, mixed> $owner
 * @param list<array<string, mixed>> $lm
 */
function flow_owner_pick_pnr_name_clash(string $slotName, array $owner, array $lm): ?int
{
    if (flow_owner_pick_is_soft($slotName) || flow_owner_pick_match_kind($slotName, flow_owner_pick_person_name($owner)) !== '') {
        return null;
    }
    $key = flow_owner_pick_pnr($owner);
    foreach ($lm as $li => $person) {
        if (flow_owner_pick_pnr($person) !== $key && flow_owner_pick_match_kind($slotName, flow_owner_pick_person_name($person)) !== '') {
            return (int) $li;
        }
    }

    return null;
}

/**
 * Fyller i det som saknas på rutan från en annan ruta för samma person. Namn, personnummer
 * och LM-fält (adress, andel, lagfart) kommer från Lantmäteriet och rörs inte.
 *
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $other
 * @return array<string, mixed>
 */
function flow_owner_pick_merge_fields(array $keep, array $other): array
{
    foreach ($other as $key => $value) {
        if (in_array($key, ['name', 'namn', 'personnummer', 'pnr', 'address', 'andel', 'lagfart', '_from', '_kind', '_drop', '_lm'], true)) {
            continue;
        }
        $empty = !array_key_exists($key, $keep) || $keep[$key] === '' || $keep[$key] === null || $keep[$key] === false || $keep[$key] === [];
        if ($empty && $value !== '' && $value !== null && $value !== false && $value !== []) {
            $keep[$key] = $value;
        }
    }

    return $keep;
}

function flow_owner_pick_display_name(string $typed, string $lm): string
{
    $typed = trim(preg_replace('/\s+/u', ' ', $typed) ?? $typed);
    $lm = trim(preg_replace('/\s+/u', ' ', $lm) ?? $lm);
    if ($lm === '') {
        return $typed;
    }
    if ($typed === '' || flow_owner_pick_is_email($typed) || flow_owner_pick_is_placeholder($typed)) {
        return $lm;
    }
    $lmRaw = preg_split('/\s+/u', $lm) ?: [];
    $lmFold = [];
    foreach ($lmRaw as $i => $raw) {
        $lmFold[$i] = flow_owner_pick_token_fold((string) $raw);
    }
    $typedRaw = preg_split('/\s+/u', $typed) ?: [];
    $used = [];
    $lastIndex = -1;
    $given = [];
    foreach ($typedRaw as $raw) {
        $raw = trim((string) $raw);
        $fold = flow_owner_pick_token_fold($raw);
        if ($fold === '') {
            continue;
        }
        $found = null;
        foreach ($lmFold as $i => $token) {
            if (isset($used[$i]) || $token !== $fold) {
                continue;
            }
            $found = $i;
            break;
        }
        if ($found === null) {
            return $lm;
        }
        $used[$found] = true;
        $given[] = $raw;
        if ($found > $lastIndex) {
            $lastIndex = $found;
        }
    }
    if ($given === []) {
        return $lm;
    }
    $surnames = [];
    foreach ($lmRaw as $i => $raw) {
        if ($i > $lastIndex) {
            $surnames[] = (string) $raw;
        }
    }
    $name = trim(implode(' ', array_merge($given, $surnames)));

    return $name !== '' ? $name : $lm;
}

function flow_owner_pick_match_kind(string $typed, string $lm): string
{
    $left = flow_owner_pick_fold_tokens($typed);
    $right = flow_owner_pick_fold_tokens($lm);
    if ($left === [] || $right === []) {
        return '';
    }
    if (flow_owner_pick_fold($typed) === flow_owner_pick_fold($lm)) {
        return 'exact';
    }
    $given = count($right) > 1 ? array_slice($right, 0, -1) : [];
    if (!in_array($left[0], $given, true)) {
        return flow_owner_pick_surname_kind($left, $right);
    }
    $bag = $right;
    foreach ($left as $part) {
        $at = array_search($part, $bag, true);
        if ($at === false) {
            return flow_owner_pick_surname_kind($left, $right);
        }
        unset($bag[$at]);
    }

    return 'subset';
}

/**
 * Samma efternamn skrivet ihop eller isär ("Ekberg" mot "Ek Berg") och minst ett förnamn
 * som träffar. Tokenlistorna är redan versalfria och utan bindestreck.
 *
 * @param list<string> $left
 * @param list<string> $right
 */
function flow_owner_pick_surname_kind(array $left, array $right): string
{
    foreach ([[$left, $right], [$right, $left]] as [$short, $long]) {
        if (count($short) < 2 || count($long) < 3) {
            continue;
        }
        $surname = $short[count($short) - 1];
        $givenShort = array_slice($short, 0, -1);
        for ($k = 2; $k <= min(3, count($long) - 1); $k++) {
            if (implode('', array_slice($long, -$k)) !== $surname) {
                continue;
            }
            $givenLong = array_slice($long, 0, -$k);
            foreach ($givenShort as $part) {
                if (in_array($part, $givenLong, true)) {
                    return 'surname';
                }
            }
        }
    }

    return '';
}

function flow_owner_pick_is_soft(string $name): bool
{
    $name = trim($name);

    return $name === '' || flow_owner_pick_is_email($name) || flow_owner_pick_is_placeholder($name);
}

function flow_owner_pick_is_email(string $name): bool
{
    return function_exists('flow_kontakt_name_is_email') && flow_kontakt_name_is_email($name);
}

function flow_owner_pick_is_placeholder(string $name): bool
{
    if (function_exists('flow_contacts_sole_name_is_placeholder') && flow_contacts_sole_name_is_placeholder($name)) {
        return true;
    }

    return function_exists('flow_reminder_placeholder_name') && flow_reminder_placeholder_name($name);
}

/**
 * @param array<string, mixed> $person
 */
function flow_owner_pick_pnr(array $person): string
{
    $raw = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
    if ($raw === '' || !function_exists('flow_norm_pnr')) {
        return '';
    }

    return flow_norm_pnr($raw);
}

/**
 * @param array<string, mixed> $slot
 * @param array<string, mixed> $lm
 * @return array<string, mixed>
 */
function flow_owner_pick_apply_person(array $slot, array $lm, string $display): array
{
    $out = $slot;
    $out['name'] = $display;
    $pnr = flow_owner_pick_pnr($lm);
    if ($pnr !== '') {
        $shown = function_exists('flow_ordrar_format_pnr') ? flow_ordrar_format_pnr($pnr) : $pnr;
        $out['personnummer'] = $shown !== '' ? $shown : $pnr;
    }
    foreach (['address', 'andel', 'lagfart'] as $key) {
        $value = trim((string) ($lm[$key] ?? ''));
        if ($value !== '') {
            $out[$key] = $value;
        }
    }

    return $out;
}

/**
 * @param array<string, mixed> $contact
 * @param array<string, mixed> $order
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_collect(array $contact, array $order, array $lm = []): array
{
    $pool = [];
    // _from = radens plats i kontaktens owners (före dedupe), så rätt rad hittas igen vid skrivning.
    $at = 0;
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $pool[] = $owner + ['_from' => $at];
        }
        $at++;
    }
    // Ordrarnas rader som bara är Lantmäteriets egna (samma personnummer, ingen mobil, mejl eller roll)
    // säger inget nytt och ställer bara till det när Spara körs en gång till.
    $lmKeys = [];
    foreach ($lm as $person) {
        if (is_array($person) && flow_owner_pick_pnr($person) !== '') {
            $lmKeys[flow_owner_pick_pnr($person)] = true;
        }
    }
    foreach ([$order['owners'] ?? [], $order['medsokande'] ?? []] as $list) {
        if (!is_array($list)) {
            continue;
        }
        foreach ($list as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $key = flow_owner_pick_pnr($owner);
            if ($key !== '' && isset($lmKeys[$key]) && empty($owner['phone']) && empty($owner['email']) && empty($owner['contact'])) {
                continue;
            }
            $pool[] = $owner + ['_from' => -1];
        }
    }
    $names = [
        (string) ($contact['name'] ?? ''),
        (string) ($contact['huvudsokande'] ?? ''),
        (string) ($order['huvudsokande'] ?? ''),
        (string) ($order['name'] ?? ''),
    ];
    foreach ($names as $name) {
        $name = trim($name);
        if ($name === '' || flow_owner_pick_pool_has_name($pool, $name)) {
            continue;
        }
        $covered = false;
        foreach ($pool as $person) {
            if (flow_owner_pick_match_kind($name, flow_owner_pick_person_name($person)) !== '') {
                $covered = true;
                break;
            }
        }
        if ($covered) {
            continue;
        }
        if (flow_owner_pick_is_soft($name)) {
            $pool[] = ['name' => $name, 'personnummer' => '', '_from' => -1];
        }
    }

    return flow_owner_pick_dedupe($pool);
}

/**
 * @param list<array<string, mixed>> $previous
 * @param list<array<string, mixed>> $next
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_contact_owners(array $previous, array $next): array
{
    $out = [];
    foreach (array_values($next) as $slot) {
        if (!is_array($slot)) {
            continue;
        }
        $from = array_key_exists('_from', $slot) ? (int) $slot['_from'] : -1;
        $prev = $from >= 0 && is_array($previous[$from] ?? null) ? $previous[$from] : [];
        $row = $prev !== [] ? $prev : $slot;
        $row['name'] = flow_owner_pick_person_name($slot);
        $prevPnr = flow_owner_pick_pnr($prev);
        $nextPnr = flow_owner_pick_pnr($slot);
        if ($prevPnr !== '' && $nextPnr !== '' && $prevPnr !== $nextPnr) {
            $row['personnummer'] = (string) ($prev['personnummer'] ?? $prev['pnr'] ?? '');
        } elseif (trim((string) ($slot['personnummer'] ?? '')) !== '') {
            $row['personnummer'] = (string) $slot['personnummer'];
        }
        foreach (['address', 'andel', 'lagfart'] as $key) {
            $value = trim((string) ($slot[$key] ?? ''));
            if ($value !== '') {
                $row[$key] = $value;
            }
        }
        // Mobil, mejl, kontaktroll och övriga fält behålls och skrivs aldrig över med tomt.
        $row = flow_owner_pick_merge_fields($row, $slot);
        unset($row['_from'], $row['_kind'], $row['_drop'], $row['_lm']);
        $out[] = $row;
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $people
 * @return list<array{name: string, pnr_mask: string}>
 */
function flow_owner_pick_public_list(array $people): array
{
    $out = [];
    foreach (flow_owner_pick_filled($people) as $person) {
        $out[] = [
            'name' => flow_owner_pick_person_name($person),
            'pnr_mask' => function_exists('flow_mask_pnr')
                ? flow_mask_pnr((string) ($person['personnummer'] ?? $person['pnr'] ?? ''))
                : '',
        ];
        if (count($out) >= 2) {
            break;
        }
    }

    return $out;
}

/**
 * LM-personen som är kontaktpersonen (rutan med kontaktroll, annars kontaktens namn) flyttas först
 * och blir huvudsökande. Ingen säker träff eller flera träffar lämnar ordningen.
 *
 * @param array<string, mixed> $row
 * @param list<array<string, mixed>> $people
 * @param array<string, mixed>|null $contact
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_contact_person_first(array $row, array $people, ?array $contact = null): array
{
    if (count($people) < 2) {
        return $people;
    }
    // Anroparen läser kontakten före flow_purchase_patch. Utan den läses den här (bara för äldre anropare).
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    if ($contact === null) {
        if ($contactId === '' || !function_exists('flow_kontakt_get')) {
            return $people;
        }
        try {
            $contact = flow_kontakt_get($contactId);
        } catch (Throwable) {
            return $people;
        }
    }
    if (!is_array($contact)) {
        return $people;
    }
    $want = null;
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner) && !empty($owner['contact'])) {
            $want = $owner;
            break;
        }
    }
    if ($want === null) {
        $name = trim((string) ($contact['huvudsokande'] ?? $contact['name'] ?? ''));
        if ($name === '') {
            return $people;
        }
        $want = ['name' => $name];
    }
    $hit = [];
    $key = flow_owner_pick_pnr($want);
    $wantName = flow_owner_pick_person_name($want);
    foreach ($people as $i => $person) {
        $personPnr = flow_owner_pick_pnr($person);
        if ($key !== '' && $personPnr === $key) {
            // Samma regel som align: numret räknas bara när namnet också ger träff.
            if (flow_owner_pick_pnr_name_clash($wantName, $person, $people) !== null
                || flow_owner_pick_match_kind($wantName, flow_owner_pick_person_name($person)) === '') {
                continue;
            }
            $hit = [$i];
            break;
        }
        // Raden har ett annat personnummer: en namnträff är en annan person, ingen flytt.
        if ($key !== '' && $personPnr !== '') {
            continue;
        }
        // Bara en godkänd träff flyttar (exakt, eller samma första förnamn), som align.
        $kind = flow_owner_pick_match_kind($wantName, flow_owner_pick_person_name($person));
        if ($kind === 'exact' || ($kind !== '' && (flow_owner_pick_fold_tokens($wantName)[0] ?? '#') === (flow_owner_pick_fold_tokens(flow_owner_pick_person_name($person))[0] ?? ''))) {
            $hit[] = $i;
        }
    }
    if (count($hit) !== 1 || $hit[0] === 0) {
        return $people;
    }
    $first = $people[$hit[0]];
    unset($people[$hit[0]]);

    return array_merge([$first], array_values($people));
}

/**
 * Planen för Spara och omhämtning: ordern får Lantmäteriets ägare (slots) när matchningen är säker, matchade
 * rader berikade med mobil, mejl och roll från den befintliga raden. En rad som inte matchar någon
 * ägare läggs aldrig på ordern. Vid tvetydigt (flera träffar) lämnas orderns ägare orörda (Spara), och en
 * bekräftad delträff behåller det inskrivna kortnamnet (flow_owner_pick_display_name). Matchar ingen rad rörs kontaktens owners inte (use_merge=false) och
 * svaret varnar. Matchar minst en är kontaktens owners (contact_slots) LM-ägarna, kontaktpersonen
 * först, följt av icke-matchande rader som har mobil, mejl eller roll (de tappar aldrig sina
 * uppgifter, och blir på så vis kvar likadant vid nästa körning). Samma indata ger samma utdata.
 *
 * @param array<string, mixed> $contact
 * @param array<string, mixed> $order
 * @param list<array<string, mixed>> $lm
 * @param array<int, int> $confirmed
 * @return array<string, mixed>
 */
function flow_owner_pick_lm_plan(array $contact, array $order, array $lm, array $confirmed = []): array
{
    $lm = flow_owner_pick_people($lm);
    $emails = flow_owner_pick_email_trio($contact);
    $plan = flow_owner_pick_align_existing(flow_owner_pick_collect($contact, $order, $lm), $lm, $emails, $confirmed);
    $plan['contact_slots'] = [];
    if (!empty($plan['ambiguous']) || $lm === []) {
        return $plan;
    }
    $existing = is_array($plan['slots'] ?? null) ? array_values($plan['slots']) : [];
    // Obekräftad träff: LM-personen får ingen ny kontaktrad och kontaktraden står orörd tills frågan besvaras.
    $pendingFrom = [];
    $pendingLm = [];
    foreach (is_array($plan['matches'] ?? null) ? $plan['matches'] : [] as $m) {
        $pendingLm[(int) ($m['lm'] ?? -1)] = true;
        $pendingFrom[(int) ($m['from'] ?? -1)] = true;
    }
    $used = [];
    $rows = [];
    $matched = 0;
    foreach ($lm as $li => $person) {
        $name = flow_owner_pick_person_name($person);
        $key = flow_owner_pick_pnr($person);
        $hit = null;
        foreach ($existing as $si => $slot) {
            if (isset($used[$si])) {
                continue;
            }
            $same = $key !== ''
                ? !isset($pendingFrom[(int) ($slot['_from'] ?? -2)]) && flow_owner_pick_pnr($slot) === $key && flow_owner_pick_pnr_name_clash(flow_owner_pick_person_name($slot), $person, $lm) === null
                : flow_owner_pick_pnr($slot) === '' && flow_owner_pick_fold(flow_owner_pick_person_name($slot)) === flow_owner_pick_fold($name);
            if ($same) {
                $hit = $si;
                break;
            }
        }
        if ($hit !== null && array_key_exists('_from', $existing[$hit])) {
            $used[$hit] = true;
            $matched++;
            $rows[] = $existing[$hit];
        } else {
            if ($hit !== null) {
                $used[$hit] = true;
            }
            $fresh = flow_owner_pick_apply_person([], $person, $name);
            if (isset($pendingLm[$li])) {
                $fresh['_pending'] = true;
            }
            $rows[] = $fresh;
        }
    }
    if ($matched === 0) {
        $plan['use_merge'] = false;
        $plan['slots'] = [];
        if (($plan['matches'] ?? []) === []) {
            foreach (flow_owner_pick_collect($contact, $order, $lm) as $person) {
                if (!flow_owner_pick_is_soft(flow_owner_pick_person_name($person))) {
                    $plan['warnings'][] = 'Kontaktpersonen matchar ingen ägare hos Lantmäteriet.';
                    break;
                }
            }
        }
        $plan['warnings'] = array_values(array_unique($plan['warnings']));

        return $plan;
    }
    $first = [];
    $rest = [];
    foreach ($rows as $row) {
        if (!empty($row['contact'])) {
            $first[] = $row;
        } else {
            $rest[] = $row;
        }
    }
    $rows = array_merge($first, $rest);
    $extras = [];
    foreach ($existing as $si => $slot) {
        if (isset($used[$si]) || !array_key_exists('_from', $slot) || (int) $slot['_from'] < 0) {
            continue;
        }
        if (isset($pendingFrom[(int) $slot['_from']]) || flow_owner_pick_has_details($slot)) {
            $extras[] = $slot;
        }
    }
    $contactRows = [];
    foreach ($rows as $row) {
        if (empty($row['_pending'])) {
            $contactRows[] = $row;
        }
    }
    foreach ($rows as $i => $row) {
        unset($rows[$i]['_pending']);
    }
    $plan['slots'] = array_values($rows);
    $plan['contact_slots'] = array_merge($contactRows, $extras);
    $plan['use_merge'] = true;

    return $plan;
}

/**
 * Efter en omhämtning som lagt Lantmäteriets ägare på ordern: samma plan som Spara i
 * fastighetsdialogen mot kontaktens ägare. Samma ägare en gång till ger ingen skrivning.
 * Matchar ingen rad lämnas kontakten orörd och svaret varnar. Tvetydigt rör inget.
 *
 * @param array<string, mixed> $order
 * @return array{written: bool, warnings: list<string>}
 */
function flow_owner_pick_sync_contact_from_order(array $order): array
{
    $none = ['written' => false, 'warnings' => []];
    $contactId = trim((string) ($order['contact_id'] ?? ''));
    if ($contactId === '' || !function_exists('flow_kontakt_get') || !function_exists('flow_fastighet_stored_people')) {
        return $none;
    }
    try {
        $contact = flow_kontakt_get($contactId);
    } catch (Throwable) {
        return $none;
    }
    $lm = flow_fastighet_stored_people($order);
    if (!is_array($contact) || $lm === []) {
        return $none;
    }
    $plan = flow_owner_pick_lm_plan($contact, $order, $lm);
    $warnings = is_array($plan['warnings'] ?? null) ? $plan['warnings'] : [];
    if (!empty($plan['ambiguous']) || empty($plan['use_merge'])) {
        return ['written' => false, 'warnings' => $warnings];
    }
    $slots = is_array($plan['contact_slots'] ?? null) ? $plan['contact_slots'] : [];
    $previous = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $previous[] = $owner;
        }
    }
    $owners = flow_owner_pick_contact_owners($previous, $slots);
    if (json_encode($owners) === json_encode($previous)) {
        return ['written' => false, 'warnings' => $warnings];
    }
    $display = flow_owner_pick_display_owner($previous, $slots);

    return [
        'written' => flow_owner_pick_write_contact($contactId, [
            'owners' => $owners,
            'name' => $display,
            'huvudsokande' => $display,
        ]),
        'warnings' => $warnings,
    ];
}

/**
 * Det omhämtningen skriver på kontakten och därför det ångra lägger tillbaka: ägare och namn.
 * Mejl och mobil ingår aldrig, så ångra kan inte tömma något som lagts in efteråt.
 *
 * @param array<string, mixed> $contact
 * @return array<string, mixed>
 */
function flow_owner_pick_contact_undo_slice(array $contact): array
{
    $before = flow_owner_pick_contact_before($contact);

    return [
        'owners' => $before['owners'],
        'name' => $before['name'],
        'huvudsokande' => $before['huvudsokande'],
    ];
}

/**
 * Efter synken: skrev den stämplas ångringen mot kontakten (ångra svarar 409 om kontakten ändrats
 * sedan). Skrev den inte tas kontaktdelen bort ur ångringen, så ångra inte rör kontakten alls.
 */
function flow_owner_pick_undo_contact_done(string $batch, string $contactId, bool $wrote): void
{
    if (!$wrote) {
        if (function_exists('flow_fastighet_undo_drop_contact')) {
            flow_fastighet_undo_drop_contact($batch);
        }

        return;
    }
    if (!function_exists('flow_fastighet_undo_stamp') || !function_exists('flow_kontakt_get')) {
        return;
    }
    try {
        $now = flow_kontakt_get($contactId);
    } catch (Throwable) {
        $now = null;
    }
    if (is_array($now)) {
        flow_fastighet_undo_stamp($batch, '', trim((string) ($now['updated_at'] ?? '')), '', flow_fastighet_undo_contact_hash($now));
    }
}

/**
 * @param array<string, mixed> $contact
 * @return array<string, mixed>
 */
function flow_owner_pick_contact_before(array $contact): array
{
    $owners = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }

    return [
        'owners' => $owners,
        'name' => trim((string) ($contact['name'] ?? '')),
        'huvudsokande' => trim((string) ($contact['huvudsokande'] ?? '')),
        'personnummer' => trim((string) ($contact['personnummer'] ?? '')),
        'email' => trim((string) ($contact['email'] ?? '')),
        'email2' => trim((string) ($contact['email2'] ?? '')),
        'email3' => trim((string) ($contact['email3'] ?? '')),
        'fastighetsbeteckning' => (string) ($contact['fastighetsbeteckning'] ?? ''),
    ];
}

/**
 * @param list<array<string, mixed>> $people
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_stored_people(array $people): array
{
    $out = [];
    foreach ($people as $person) {
        if (!is_array($person)) {
            continue;
        }
        unset($person['_from'], $person['_kind'], $person['_drop'], $person['_lm']);
        $out[] = $person;
    }

    return $out;
}

/**
 * @param array<string, mixed> $input
 * @return array<int, int>
 */
function flow_owner_pick_confirmed_map(array $input): array
{
    $raw = $input['match'] ?? [];
    if (is_string($raw)) {
        $parsed = [];
        foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $pair) {
            if (preg_match('/^(\d+)\s*=\s*(\d+)$/', trim($pair), $m) === 1) {
                $parsed[(int) $m[1]] = (int) $m[2];
            }
        }
        $raw = $parsed;
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $slot => $lm) {
        if (is_array($lm) || is_array($slot)) {
            continue;
        }
        $out[(int) $slot] = (int) $lm;
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $previous
 * @param list<array<string, mixed>> $next
 */
function flow_owner_pick_display_owner(array $previous, array $next): string
{
    foreach ($next as $slot) {
        if (!is_array($slot)) {
            continue;
        }
        $from = array_key_exists('_from', $slot) ? (int) $slot['_from'] : -1;
        $prev = $from >= 0 && is_array($previous[$from] ?? null) ? $previous[$from] : [];
        if (!empty($prev['contact'])) {
            return flow_owner_pick_person_name($slot);
        }
    }
    foreach ($next as $slot) {
        if (is_array($slot) && flow_owner_pick_person_name($slot) !== '') {
            return flow_owner_pick_person_name($slot);
        }
    }

    return '';
}

function flow_owner_pick_write_contact(string $contactId, array $payload): bool
{
    if (!empty($GLOBALS['_FLOW_FASTIGHET_CONTACT_WRITE_FAIL'])) {
        return false;
    }
    if (!function_exists('flow_fastighet_write_contact')) {
        return false;
    }
    $GLOBALS['_FLOW_IDNR_KEEP_OWNER_PNR'] = true;
    try {
        return flow_fastighet_write_contact($contactId, $payload);
    } finally {
        unset($GLOBALS['_FLOW_IDNR_KEEP_OWNER_PNR']);
    }
}

/**
 * @param list<array<string, mixed>> $left
 * @param list<array<string, mixed>> $right
 */
function flow_owner_pick_same_people(array $left, array $right): bool
{
    $a = [];
    $b = [];
    foreach (flow_owner_pick_filled($left) as $person) {
        $a[] = flow_owner_pick_person_name($person) . '|' . flow_owner_pick_pnr($person);
    }
    foreach (flow_owner_pick_filled($right) as $person) {
        $b[] = flow_owner_pick_person_name($person) . '|' . flow_owner_pick_pnr($person);
    }

    return $a === $b;
}

/**
 * @param list<string> $emails
 * @return list<string>
 */
function flow_owner_pick_email_room(array $emails, string $email): string
{
    if (!flow_owner_pick_is_email($email)) {
        return 'skip';
    }
    $emails = flow_owner_pick_email_list($emails);
    $norm = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : strtolower(trim($email));
    if ($norm === '') {
        return 'skip';
    }
    foreach ($emails as $have) {
        $key = function_exists('flow_kontakt_email') ? flow_kontakt_email($have) : strtolower(trim($have));
        if ($key !== '' && $key === $norm) {
            return 'have';
        }
    }
    foreach ($emails as $have) {
        if (trim($have) === '') {
            return 'placed';
        }
    }

    return 'full';
}

/**
 * @param list<string> $emails
 * @return list<string>
 */
function flow_owner_pick_place_email(array $emails, string $email): array
{
    $emails = flow_owner_pick_email_list($emails);
    if (flow_owner_pick_email_room($emails, $email) !== 'placed') {
        return $emails;
    }
    $norm = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : strtolower(trim($email));
    foreach ($emails as $i => $have) {
        if (trim($have) === '') {
            $emails[$i] = $norm;

            return $emails;
        }
    }

    return $emails;
}

/**
 * @param array<string, mixed> $contact
 * @return list<string>
 */
function flow_owner_pick_email_trio(array $contact): array
{
    return flow_owner_pick_email_list([
        (string) ($contact['email'] ?? ''),
        (string) ($contact['email2'] ?? ''),
        (string) ($contact['email3'] ?? ''),
    ]);
}

/**
 * @param list<mixed> $emails
 * @return list<string>
 */
function flow_owner_pick_email_list(array $emails): array
{
    $out = [];
    foreach (array_values($emails) as $email) {
        if (count($out) >= 3) {
            break;
        }
        $out[] = trim((string) $email);
    }
    while (count($out) < 3) {
        $out[] = '';
    }

    return $out;
}

/**
 * @param list<mixed> $people
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_people(array $people): array
{
    $out = [];
    foreach ($people as $person) {
        if (is_array($person)) {
            $out[] = $person;
        }
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $people
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_filled(array $people): array
{
    $out = [];
    foreach ($people as $person) {
        if (!is_array($person)) {
            continue;
        }
        if (flow_owner_pick_person_name($person) === '' && flow_owner_pick_pnr($person) === '') {
            continue;
        }
        $out[] = $person;
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $pool
 * @return list<array<string, mixed>>
 */
function flow_owner_pick_dedupe(array $pool): array
{
    $out = [];
    $seen = [];
    foreach ($pool as $person) {
        $name = implode(' ', flow_owner_pick_fold_tokens(flow_owner_pick_person_name($person)));
        $pnr = flow_owner_pick_pnr($person);
        $key = $name . '|' . $pnr;
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $person;
    }

    return $out;
}

/**
 * @param list<array<string, mixed>> $pool
 */
function flow_owner_pick_pool_has_name(array $pool, string $name): bool
{
    $want = implode(' ', flow_owner_pick_fold_tokens($name));
    if ($want === '') {
        return false;
    }
    foreach ($pool as $person) {
        $have = implode(' ', flow_owner_pick_fold_tokens(flow_owner_pick_person_name($person)));
        if ($have === $want) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $person
 */
function flow_owner_pick_person_name(array $person): string
{
    return trim((string) ($person['name'] ?? $person['namn'] ?? ''));
}

function flow_owner_pick_fold(string $name): string
{
    if (function_exists('flow_snapshots_fold_name')) {
        return flow_snapshots_fold_name($name);
    }
    $fold = function_exists('flow_ordrar_name_fold') ? flow_ordrar_name_fold($name) : strtolower(trim($name));

    return trim(preg_replace('/\s+/u', ' ', str_replace('-', ' ', $fold)) ?? $fold);
}

/** @return list<string> */
function flow_owner_pick_fold_tokens(string $name): array
{
    $fold = flow_owner_pick_fold($name);
    if ($fold === '') {
        return [];
    }
    $parts = preg_split('/\s+/u', $fold) ?: [];

    return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
}

function flow_owner_pick_token_fold(string $token): string
{
    $parts = flow_owner_pick_fold_tokens($token);

    return $parts[0] ?? '';
}

/**
 * @param list<array<string, mixed>> $slots
 * @param list<string> $emails
 * @return array{slots: list<array<string, mixed>>, warnings: list<string>, ambiguous: bool, use_merge: bool, emails: list<string>}
 */
function flow_owner_pick_ambiguous_result(array $slots, array $emails): array
{
    return [
        'slots' => $slots,
        'warnings' => ['Tvetydigt ägarnamn. Ingen ägare ändrades.'],
        'matches' => [],
        'ambiguous' => true,
        'use_merge' => true,
        'emails' => flow_owner_pick_email_list($emails),
    ];
}

/**
 * @return array<string, mixed>
 */
function flow_owner_pick_fail(string $error, int $status, string $action, bool $dry = false, int $orderId = 0): array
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
