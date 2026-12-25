<?php

declare(strict_types=1);

/**
 * Skapa och uppdatera påminnelse samt förfallotid.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_create_reminder(
    FlowStore $store,
    string $title,
    ?string $dueAt = null,
    ?string $note = null,
    ?int $bookingId = null,
    array $details = []
): array {
    $ownsTiming = empty($GLOBALS['_FLOW_REMINDER_CREATE_TIMING']);
    if ($ownsTiming) {
        flow_reminder_create_timing_begin();
        $GLOBALS['_FLOW_REMINDER_CREATE_TIMING'] = 1;
    }
    $stepAt = microtime(true);
    try {
    if (function_exists('flow_inkorg_reclassify_locked') && flow_inkorg_reclassify_locked()) {
        throw new RuntimeException('omklassning skapar ingen påminnelse');
    }
    $title = trim($title);
    if ($title === '') {
        throw new InvalidArgumentException('Skriv en påminnelse.');
    }
    $postalIn = trim((string) ($details['postal'] ?? ''));
    $ortIn = array_key_exists('ort', $details) ? trim((string) $details['ort']) : '';
    $hsIds = $bookingId !== null && $bookingId > 0
        ? []
        : flow_reminder_hs_ids_for_create($note, $details);
    $ownOrder = !empty($details['webshop_order']);
    $contactId = trim((string) ($details['contact_id'] ?? ''));
    $threadId = trim((string) ($details['thread_id'] ?? ''));
    $threadIdExplicit = $threadId;
    $requirePostal = !empty($details['require_postal']);
    $lookup = !array_key_exists('lookup', $details)
        || !($details['lookup'] === false || $details['lookup'] === 0 || (string) $details['lookup'] === '0');
    $testSubmission = !empty($details['is_test']) || !empty($details['test'])
        || (function_exists('flow_test_submission_marked') && flow_test_submission_marked($details));
    $details = flow_reminder_details_from_input($details);
    if (function_exists('flow_name_address_split_trailing_name') && trim((string) ($details['link_customer_name'] ?? '')) !== '') {
        $titleSplit = flow_name_address_split_trailing_name($title);
        if ($titleSplit['name'] !== '' && strcasecmp($titleSplit['name'], trim((string) $details['link_customer_name'])) === 0) {
            $title = $titleSplit['rest'];
        }
    }
    if ($contactId !== '') {
        $details['contact_id'] = $contactId;
    }
    if ($note !== null && $note !== '' && $details['note'] === null) {
        $details['note'] = $note;
    }
    $blockedHs = $hsIds !== []
        && function_exists('flow_ordrar_deleted_blocks_hs')
        && flow_ordrar_deleted_blocks_hs($hsIds);
    if ($blockedHs && function_exists('flow_ordrar_tags_without_vunnen')) {
        $details['tags'] = flow_ordrar_tags_without_vunnen($details['tags'] ?? []);
    }
    $details['note'] = flow_reminder_note_for_save($details['note'], $hsIds);
    if ($hsIds !== []) {
        $existing = flow_reminder_find_open_by_hs($store, $hsIds);
        if ($existing) {
            $existingId = (int) ($existing['id'] ?? 0);
            if ($existingId > 0
                && function_exists('flow_ordrar_deleted_blocks')
                && function_exists('flow_ordrar_tags_without_vunnen')
                && flow_ordrar_deleted_blocks($existingId, $existing)
                && in_array('vunnen', flow_parse_tags($existing['tags'] ?? []), true)
            ) {
                $existing = flow_update_reminder($store, $existingId, [
                    'tags' => flow_ordrar_tags_without_vunnen($existing['tags'] ?? []),
                ]);
            }
            return flow_reminder_reuse_open_hs($store, $existing, $details['note']);
        }
    }
    if ($threadId === '') {
        $threadId = flow_reminder_thread_from_text((string) ($details['note'] ?? ''));
    }
    if (($bookingId === null || $bookingId <= 0) && $threadIdExplicit !== '') {
        $byThread = flow_reminder_for_thread($threadIdExplicit);
        if (!is_array($byThread) && function_exists('flow_lead_find_reminder')) {
            $byThread = flow_lead_find_reminder($threadId, '');
        }
        if (is_array($byThread) && (int) ($byThread['id'] ?? 0) > 0 && !flow_reminder_is_trashed($byThread)) {
            $byThread['reused'] = true;

            return $byThread;
        }
    }
    // En ny betald order är ett eget köp, även när kunden redan har samma produkt.
    if (!$ownOrder && ($bookingId === null || $bookingId <= 0)) {
        $same = flow_reminder_find_customer_product($store, $title, $details);
        if (is_array($same) && (int) ($same['id'] ?? 0) > 0 && $requirePostal && !flow_reminder_same_party($same, $details, $postalIn, (string) ($details['address'] ?? ''))) {
            $same = null;
        }
        if (is_array($same) && (int) ($same['id'] ?? 0) > 0) {
            $tid = flow_reminder_thread_from_text((string) ($details['note'] ?? ''));
            if ($tid !== '' && function_exists('flow_lead_reminder_append')) {
                $linked = flow_lead_reminder_append($same, $tid);
                if (is_array($linked)) {
                    $same = $linked;
                }
            } elseif ($tid !== '') {
                flow_reminder_remember_thread($store, (int) $same['id'], $tid);
            }
            $same['reused'] = true;
            flow_reminder_domain_close_inbox_case($same);
            return $same;
        }
    }
    if ($dueAt === null || trim($dueAt) === '') {
        $dueAt = flow_today_start();
    }
    $place = flow_address_parts((string) ($details['address'] ?? ''));
    if ($ortIn === '') {
        $ortIn = $place['city'];
    } else {
        $ortIn = flow_address_town($ortIn);
    }
    if ($postalIn === '') {
        $postalIn = $place['postal'];
    } elseif (function_exists('flow_kontakt_postal')) {
        $normalizedPostal = flow_kontakt_postal($postalIn);
        if ($normalizedPostal !== '') {
            $postalIn = $normalizedPostal;
        }
    }
    if (function_exists('flow_contacts_strict_prepare_link')) {
        $contactId = flow_contacts_strict_prepare_link('reminder', $contactId, [
            'customer_name' => (string) ($details['link_customer_name'] ?? $details['customer_name'] ?? ''),
            'email' => (string) ($details['link_email'] ?? $details['email'] ?? ''),
            'phone' => (string) ($details['link_phone'] ?? $details['phone'] ?? ''),
            'address' => (string) ($details['link_address'] ?? $details['address'] ?? ''),
            'ort' => $ortIn,
            'postal' => $postalIn,
            'company' => (string) ($details['company'] ?? ''),
            'thread_id' => $threadId,
            'lookup' => $lookup,
            'require_postal' => $requirePostal,
        ]);
    }
    $storeName = $details['customer_name'];
    $storeEmail = $details['email'];
    $storePhone = $details['phone'];
    $storeAddress = $details['address'];
    $storeOrt = $ortIn !== '' ? $ortIn : null;
    $storePostal = $postalIn !== '' ? $postalIn : null;
    if (function_exists('flow_contacts_copies_hold') && flow_contacts_copies_hold() && $contactId !== '') {
        $storeName = null;
        $storeEmail = null;
        $storePhone = null;
        $storeAddress = null;
        $storeOrt = null;
        $storePostal = null;
    }
    $stepAt = flow_reminder_create_mark('dup', $stepAt);
    $now = flow_now();
    $row = $store->insertReminder([
        'title' => $title,
        'customer_name' => $storeName,
        'email' => $storeEmail,
        'phone' => $storePhone,
        'address' => $storeAddress,
        'ort' => $storeOrt,
        'postal' => $storePostal,
        'contact_id' => $contactId !== '' ? $contactId : null,
        'assignees' => $details['assignees'],
        'assignee' => $details['assignees'] ? flow_assignees_join($details['assignees']) : null,
        'company' => $details['company'],
        'person' => $details['person'],
        'flagged' => !empty($details['flagged']),
        'tags' => $details['tags'],
        'note' => $details['note'],
        'due_at' => $dueAt,
        'completed_at' => null,
        'booking_id' => $bookingId,
        'thread_id' => $threadId !== '' ? $threadId : null,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    unset($GLOBALS['_FLOW_PURCHASE_KIND_MAP']);
    $row = flow_reminder_domain_link_contact($store, $row, [
        'contact_id' => $contactId,
        'name' => (string) ($details['link_customer_name'] ?? $details['customer_name'] ?? ''),
        'email' => (string) ($details['link_email'] ?? $details['email'] ?? ''),
        'phone' => (string) ($details['link_phone'] ?? $details['phone'] ?? ''),
        'address' => (string) ($details['link_address'] ?? $details['address'] ?? ''),
        'city' => $ortIn,
        'postal_code' => $postalIn,
        'company' => (string) ($details['company'] ?? ''),
        'thread_id' => $threadId,
        'lookup' => $lookup,
        'require_postal' => $requirePostal,
    ]);
    if (trim((string) ($row['contact_id'] ?? '')) === '' && function_exists('flow_contacts_strict_assert_link') && flow_contacts_strict() && function_exists('flow_contacts_sole') && flow_contacts_sole()) {
        $newId = (int) ($row['id'] ?? 0);
        if ($newId > 0) {
            try {
                flow_reminders_trash_system($store, [$newId]);
            } catch (Throwable) {
            }
        }
        flow_contacts_strict_assert_link('reminder', '');
    }
    if ($details['assignees']) {
        flow_remember_assignees($details['assignees']);
    }
    if (!$testSubmission) {
        $hookRow = $row;
        if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_paint_reminder')) {
            $hookRow = flow_contacts_sole_paint_reminder($row);
        }
        flow_fire_webhook($store, 'reminder.created', flow_reminder_payload($hookRow));
    }
    $stepAt = flow_reminder_create_mark('hook', $stepAt);
    flow_reminder_domain_close_inbox_case($row);
    flow_reminder_create_mark('close', $stepAt);

    return $row;
    } finally {
        if ($ownsTiming) {
            flow_reminder_create_timing_finish();
            unset($GLOBALS['_FLOW_REMINDER_CREATE_TIMING']);
        }
    }
}

/**
 * Datum från due-formuläret. Ett angivet datum, även ett som redan passerat,
 * sparas som det är. Tomt fält rensar tiden. Idag ersätter aldrig ett gammalt datum.
 */
/**
 * Väggklocka som servern redan lagrat (Europe/Stockholm), utan att ett Z eller
 * en offset flyttar timmarna. «2026-10-23T12:54:00.000Z» förblir 12:54.
 */
function flow_reminder_due_wall(string $raw): string
{
    $raw = trim(str_replace('T', ' ', $raw));
    if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})(?::(\d{2}))?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $raw, $m) === 1) {
        return $m[1] . ' ' . $m[2] . ':' . ($m[3] ?? '00');
    }
    return trim($raw);
}

function flow_reminder_due_posted(string $raw): ?string
{
    $raw = flow_reminder_due_wall($raw);
    if ($raw === '') {
        return null;
    }
    $parsed = flow_parse_reminder_due($raw);
    if ($parsed === null) {
        throw new InvalidArgumentException('Ogiltigt datum.');
    }
    return $parsed;
}

/**
 * type=date skickar bara dagen och skulle nollställa en 2h-knuff.
 * Klockslaget från den sparade tiden följer med till det nya datumet.
 */
function flow_reminder_due_keep_clock(?string $posted, ?string $previous): ?string
{
    if ($posted === null || $previous === null) {
        return $posted;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2} 00:00:00$/', $posted)) {
        return $posted;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2} (\d{2}:\d{2}:\d{2})$/', trim($previous), $clock)) {
        return $posted;
    }
    if ($clock[1] === '00:00:00') {
        return $posted;
    }
    return substr($posted, 0, 10) . ' ' . $clock[1];
}

/** keep_clock=0 betyder att den skickade tiden ska sparas som den är. */
function flow_reminder_keep_clock_skipped(array $post): bool
{
    return array_key_exists('keep_clock', $post) && (string) $post['keep_clock'] === '0';
}

/**
 * Datumfältet behåller klockslaget. En knuff skickar keep_clock=0 så 02:00
 * inte klistras tillbaka på midnatt.
 */
function flow_reminder_due_from_post(?string $posted, ?string $previous, array $post): ?string
{
    if (flow_reminder_keep_clock_skipped($post)) {
        return $posted;
    }

    return flow_reminder_due_keep_clock($posted, $previous);
}

/**
 * reminder.due. Bara due_at. completed_at ignoreras (H-REM-1).
 *
 * @param array<string, mixed> $post
 * @param array<string, mixed>|null $existing
 * @return array{due_at:?string}
 */
function flow_reminder_due_fields(array $post, ?array $existing): array
{
    $duePosted = flow_reminder_due_posted((string) ($post['due_at'] ?? ''));
    $duePosted = flow_reminder_due_from_post(
        $duePosted,
        is_array($existing) ? (string) ($existing['due_at'] ?? '') : null,
        $post
    );

    return ['due_at' => $duePosted];
}

/** Tom sträng = öppen. Annars exakt den completed_at som skickades. */
function flow_reminder_completed_posted(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $parsed = flow_parse_datetime($raw);
    if ($parsed === null) {
        throw new InvalidArgumentException('Ogiltig status.');
    }
    return $parsed;
}

function flow_update_reminder(FlowStore $store, int $id, array $fields, bool $overwriteContact = false): array
{
    $row = $store->getReminder($id);
    if (!$row) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    flow_reminder_require_actor($row);
    if (array_key_exists('company', $fields) || array_key_exists('co', $fields)) {
        $nextCompany = flow_normalize_company($fields['company'] ?? $fields['co'] ?? null) ?? flow_reminder_company($row);
        if (function_exists('flow_company_allowed') && !flow_company_allowed($nextCompany)) {
            throw new InvalidArgumentException('Inte behörig.');
        }
    }

    $title = array_key_exists('title', $fields) ? trim((string) $fields['title']) : $row['title'];
    if ($title === '') {
        throw new InvalidArgumentException('Skriv en påminnelse.');
    }
    $details = flow_reminder_details_from_input($fields);
    $lift = ['phone' => '', 'email' => '', 'address' => ''];
    if (array_key_exists('note', $fields) || array_key_exists('notes', $fields)) {
        $lift = flow_reminder_note_labeled_values((string) ($row['note'] ?? ''));
        $fromNext = flow_reminder_note_labeled_values((string) ($details['note'] ?? ''));
        foreach (['phone', 'email', 'address'] as $key) {
            if ($lift[$key] === '' && $fromNext[$key] !== '') {
                $lift[$key] = $fromNext[$key];
            }
        }
    }
    $note = array_key_exists('note', $fields) || array_key_exists('notes', $fields)
        ? flow_reminder_restore_hidden_lines((string) ($row['note'] ?? ''), flow_reminder_note_for_save($details['note']))
        : ($row['note'] ?? null);
    $phoneNow = array_key_exists('phone', $fields) ? trim((string) ($details['link_phone'] ?? $details['phone'] ?? '')) : trim((string) ($row['phone'] ?? ''));
    $emailNow = array_key_exists('email', $fields) ? trim((string) ($details['link_email'] ?? $details['email'] ?? '')) : trim((string) ($row['email'] ?? ''));
    $addressNow = array_key_exists('address', $fields) ? trim((string) ($details['link_address'] ?? $details['address'] ?? '')) : trim((string) ($row['address'] ?? ''));
    if ($phoneNow === '' && $lift['phone'] !== '') {
        try {
            $phoneNow = (string) (flow_reminder_phone_from_text($lift['phone']) ?? $lift['phone']);
        } catch (InvalidArgumentException) {
            $phoneNow = $lift['phone'];
        }
    }
    if (flow_reminder_email_address($emailNow) === '') {
        if ($lift['email'] !== '') {
            $emailNow = $lift['email'];
        } elseif (preg_match('/mail:\s*https?:|inkorg/iu', $emailNow) === 1) {
            $emailNow = '';
        }
    }
    if ($addressNow === '' && $lift['address'] !== '') {
        $addressNow = $lift['address'];
    }
    $dueAt = array_key_exists('due_at', $fields) ? $fields['due_at'] : $row['due_at'];
    if (array_key_exists('assignees', $fields) || array_key_exists('assignee', $fields)) {
        $names = $details['assignees'];
    } else {
        $names = flow_assignees_from_row($row);
    }
    $linkedContact = flow_reminder_linked_contact($row);
    $freezeCustomer = is_array($linkedContact);
    if ($freezeCustomer) {
        $patch = [];
        if (array_key_exists('customer', $fields) || array_key_exists('customer_name', $fields)) {
            $patch['name'] = trim((string) ($details['link_customer_name'] ?? $details['customer_name'] ?? ''));
        }
        if (array_key_exists('email', $fields)) {
            $patch['email'] = $emailNow;
        } elseif ($lift['email'] !== '' && function_exists('flow_kontakt_row_email') && flow_kontakt_row_email($linkedContact) === '') {
            $patch['email'] = $lift['email'];
        }
        if (array_key_exists('phone', $fields)) {
            $patch['phone'] = $phoneNow;
        } elseif ($lift['phone'] !== '' && function_exists('flow_kontakt_row_phone') && flow_kontakt_row_phone($linkedContact) === '') {
            try {
                $patch['phone'] = (string) (flow_reminder_phone_from_text($lift['phone']) ?? '');
            } catch (InvalidArgumentException) {
                $patch['phone'] = $lift['phone'];
            }
        }
        if (array_key_exists('address', $fields)) {
            $parsed = flow_address_parts($addressNow);
            $patch['street'] = $parsed['street'] !== '' ? $parsed['street'] : $addressNow;
            if ($parsed['city'] !== '') {
                $patch['city'] = $parsed['city'];
            }
            if ($parsed['postal'] !== '') {
                $patch['postal'] = $parsed['postal'];
            }
        } elseif ($lift['address'] !== '' && trim((string) ($linkedContact['street'] ?? '')) === '') {
            $parsed = flow_address_parts($lift['address']);
            if ($parsed['street'] !== '') {
                $patch['street'] = $parsed['street'];
            }
            if ($parsed['city'] !== '') {
                $patch['city'] = $parsed['city'];
            }
            if ($parsed['postal'] !== '') {
                $patch['postal'] = $parsed['postal'];
            }
        }
        if (array_key_exists('ort', $fields)) {
            $patch['city'] = flow_address_town(trim((string) $fields['ort']));
        }
        if (array_key_exists('postal', $fields)) {
            $patch['postal'] = trim((string) $fields['postal']);
        }
        // Automatisk krok (overwriteContact=false) skriver inte gatan på kontakten, även i kontakt-läget (CONTACTS_SOLE).
        // Bara formuläret (domain.php) med overwriteContact=true skriver kontakten.
        $writeContact = $overwriteContact;
        $patch = flow_reminder_contact_fill_patch($linkedContact, $patch, $writeContact);
        if ($patch !== []) {
            flow_reminder_save_contact_customer((string) ($linkedContact['id'] ?? ''), $patch);
        }
    }

    $payload = [
        'title' => $title,
        'customer_name' => array_key_exists('customer', $fields) || array_key_exists('customer_name', $fields)
            ? $details['customer_name']
            : ($row['customer_name'] ?? null),
        'email' => $emailNow !== '' ? $emailNow : null,
        'phone' => $phoneNow !== '' ? $phoneNow : null,
        'address' => $addressNow !== '' ? $addressNow : null,
        'ort' => array_key_exists('ort', $fields)
            ? ($fields['ort'] === null ? null : trim((string) $fields['ort']))
            : ($row['ort'] ?? null),
        'postal' => array_key_exists('postal', $fields)
            ? (trim((string) $fields['postal']) !== '' ? trim((string) $fields['postal']) : null)
            : ($row['postal'] ?? null),
        'assignees' => $names,
        'assignee' => $names ? flow_assignees_join($names) : null,
        'company' => array_key_exists('company', $fields) || array_key_exists('co', $fields)
            ? $details['company']
            : flow_reminder_company($row),
        'person' => array_key_exists('person', $fields) || array_key_exists('who', $fields) || array_key_exists('assignee', $fields) || array_key_exists('assignees', $fields)
            ? ($details['person'] ?? null)
            : ($row['person'] ?? null),
        'flagged' => array_key_exists('flagged', $fields) ? !empty($details['flagged']) : !empty($row['flagged']),
        'tags' => array_key_exists('tags', $fields) ? $details['tags'] : flow_parse_tags($row['tags'] ?? []),
        'note' => $note,
        'due_at' => $dueAt,
        'updated_at' => flow_now(),
        ...flow_reminder_tap_counts(array_merge($row, $fields)),
    ];
    if (!$freezeCustomer && !array_key_exists('ort', $fields) && (array_key_exists('address', $fields) || array_key_exists('customer', $fields) || array_key_exists('customer_name', $fields))) {
        $probe = array_merge($row, $payload);
        unset($probe['ort']);
        $city = flow_reminder_city_for_save($probe);
        if ($city !== '') {
            $payload['ort'] = $city;
            $last = $GLOBALS['_FLOW_ADDRESS_EXTRACT_LAST'] ?? null;
            if (is_array($last) && trim((string) ($payload['postal'] ?? '')) === '' && (string) ($last['postal'] ?? '') !== '' && (string) ($last['city'] ?? '') === $city) {
                $payload['postal'] = (string) $last['postal'];
            }
        }
    }
    if ($freezeCustomer) {
        $postedName = trim((string) ($details['link_customer_name'] ?? ''));
        $keptName = trim((string) ($row['customer_name'] ?? ''));
        $payload['customer_name'] = ($postedName !== '' && !str_contains($postedName, '@') && ($keptName === '' || str_contains($keptName, '@')))
            ? $postedName
            : ($row['customer_name'] ?? null);
        $payload['email'] = $row['email'] ?? null;
        $payload['phone'] = $row['phone'] ?? null;
        $payload['address'] = $row['address'] ?? null;
        $payload['ort'] = $row['ort'] ?? null;
        $payload['postal'] = $row['postal'] ?? null;
    }
    if (trim((string) ($row['thread_id'] ?? '')) === '' && trim((string) ($payload['thread_id'] ?? '')) === '') {
        $tid = flow_reminder_thread_from_text((string) ($row['note'] ?? ''));
        if ($tid !== '') {
            $payload['thread_id'] = $tid;
        }
    }
    if (array_key_exists('completed_at', $fields)) {
        $done = $fields['completed_at'];
        $payload['completed_at'] = ($done === null || trim((string) $done) === '') ? null : (string) $done;
    }
    $beforeCompany = flow_reminder_company($row);
    $assignTouch = array_key_exists('assignees', $fields) || array_key_exists('assignee', $fields) || array_key_exists('who', $fields);
    $row = $store->saveReminder($id, $payload);
    if ($assignTouch && $beforeCompany !== flow_reminder_company($row)) {
        if (!function_exists('flow_company_sync_after_reminder_assign')) {
            require_once dirname(__DIR__) . '/company_realign.php';
        }
        if (function_exists('flow_company_sync_after_reminder_assign')) {
            flow_company_sync_after_reminder_assign($row);
        }
    }
    unset($GLOBALS['_FLOW_PURCHASE_KIND_MAP']);
    if ($names) {
        flow_remember_assignees($names);
    }
    flow_fire_webhook($store, 'reminder.updated', flow_reminder_payload($row));
    if ((array_key_exists('note', $fields) || array_key_exists('notes', $fields))
        && function_exists('flow_purchase_get')
        && function_exists('flow_ordrar_refresh_linked_booking_notes')
    ) {
        $purchase = flow_purchase_get((int) $row['id']);
        if (is_array($purchase)) {
            flow_ordrar_refresh_linked_booking_notes($purchase);
        }
    }
    return $row;
}
