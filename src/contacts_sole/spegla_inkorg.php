<?php

declare(strict_types=1);

/**
 * Omdirigering av fastighet och spegling av inkorgen.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sparar fastighetsbeteckning och alla ägare på kontakten.
 * Ordern lämnas. Personnummer skrivs bara in i kontaktens ägarlista.
 * Före-bilden av ägare och fastighetsbeteckning skrivs i contacts_sole_undo innan kontakten ändras.
 *
 * @param array<string, mixed> $order
 */
function flow_contacts_sole_divert_property(array $order): void
{
    if (!flow_contacts_sole()) {
        return;
    }
    flow_contacts_sole_pnr_digits_push();
    $ref = '';
    try {
        $id = trim((string) ($order['contact_id'] ?? ''));
        $reminderId = (int) ($order['reminder_id'] ?? 0);
        $ref = $reminderId > 0 ? (string) $reminderId : $id;
        $have = $id !== '' && function_exists('flow_kontakt_get') && is_array(flow_kontakt_get($id));
        if (!$have) {
            $made = flow_contacts_sole_inflow_upsert(flow_contacts_sole_property_hint($order));
            $id = is_array($made) ? trim((string) ($made['id'] ?? '')) : '';
            if ($ref === '') {
                $ref = $id;
            }
            if ($id !== '' && $reminderId > 0 && function_exists('flow_kontakt_stamp_order')) {
                flow_kontakt_stamp_order($reminderId, $id);
            }
        }
        if ($id === '' || !function_exists('flow_kontakt_get') || !function_exists('flow_fastighet_apply_contact_fields') || !function_exists('flow_fastighet_write_contact')) {
            return;
        }
        if ($ref === '') {
            $ref = $id;
        }
        $contact = flow_kontakt_get($id);
        if (!is_array($contact)) {
            return;
        }
        $people = [];
        foreach (is_array($order['owners'] ?? null) ? $order['owners'] : [] as $person) {
            if (!is_array($person)) {
                continue;
            }
            $name = trim((string) ($person['name'] ?? ''));
            $pnr = flow_contacts_sole_pnr_store_value((string) ($person['personnummer'] ?? ''));
            if ($name === '' && $pnr === '') {
                continue;
            }
            $people[] = ['name' => $name, 'personnummer' => $pnr];
        }
        $fast = trim((string) ($order['fastighetsbeteckning'] ?? ''));
        if ($fast === '' && $people === []) {
            return;
        }
        $diff = [];
        if ($fast !== '') {
            $diff['fastighetsbeteckning'] = ['new' => $fast];
        }
        if ($people !== []) {
            $diff['owners'] = ['new' => true];
        }
        $next = flow_fastighet_apply_contact_fields($contact, $diff, $people);
        $slice = ['id' => $id];
        if ($fast !== '') {
            $slice['fastighetsbeteckning'] = (string) ($next['fastighetsbeteckning'] ?? $fast);
        }
        if ($people !== []) {
            $owners = [];
            foreach (is_array($next['owners'] ?? null) ? $next['owners'] : [] as $i => $owner) {
                if (!is_array($owner)) {
                    continue;
                }
                $fromPeople = isset($people[$i]) ? (string) ($people[$i]['personnummer'] ?? '') : (string) ($owner['personnummer'] ?? '');
                $owner['personnummer'] = flow_contacts_sole_pnr_store_value($fromPeople);
                $owners[] = $owner;
            }
            $slice['owners'] = $owners;
        }
        if (array_key_exists('personnummer', $contact)) {
            $slice['personnummer'] = flow_contacts_sole_pnr_store_value((string) $contact['personnummer']);
        }
        $previousOwners = [];
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $previousOwners[] = $owner;
            }
        }
        $before = [
            'fastighetsbeteckning' => (string) ($contact['fastighetsbeteckning'] ?? ''),
            'owners' => $previousOwners,
            'updated_at' => trim((string) ($contact['updated_at'] ?? '')),
        ];
        if (array_key_exists('personnummer', $contact)) {
            $before['personnummer'] = (string) $contact['personnummer'];
        }
        $batch = flow_contacts_sole_batch();
        if (!flow_contacts_sole_undo_add($batch, 1, 'property', 'contact', $id, $before, $slice)) {
            return;
        }
        flow_fastighet_write_contact($id, $slice);
    } catch (Throwable $e) {
        flow_contacts_sole_inflow_fail('contacts_sole.divert_property', $ref, $e);
    } finally {
        flow_contacts_sole_pnr_digits_pop();
    }
}

/**
 * Skriver en inkorgskontakt till registret. dry räknar utan att skriva.
 *
 * @param array<string, mixed> $row
 * @return array{ok:bool,dry:bool,written:int,would:int,contact_id:string,skipped:string}
 */
function flow_contacts_sole_mirror_inbox(string $inboxId, array $row, bool $dry = false): array
{
    $out = ['ok' => true, 'dry' => $dry, 'written' => 0, 'would' => 0, 'contact_id' => '', 'skipped' => ''];
    if (!flow_contacts_sole()) {
        $out['skipped'] = 'flag';

        return $out;
    }
    $emails = is_array($row['emails'] ?? null) ? $row['emails'] : [];
    $email = trim((string) ($emails[0] ?? $row['email'] ?? ''));
    $hint = [
        'name' => trim((string) ($row['name'] ?? '')),
        'email' => $email,
        'phone' => trim((string) ($row['mobile'] ?? $row['phone'] ?? '')),
        'address' => trim((string) ($row['address'] ?? '')),
        'city' => trim((string) ($row['town'] ?? $row['city'] ?? '')),
        'company' => trim((string) ($row['company'] ?? '')),
    ];
    if (function_exists('flow_lead_classify_mirror_hint')) {
        $hint = flow_lead_classify_mirror_hint($hint, $row);
    }
    if ($hint['name'] === '' && $hint['email'] === '' && $hint['phone'] === '' && $hint['address'] === '') {
        $out['skipped'] = 'empty';

        return $out;
    }
    if ($dry) {
        $out['would'] = 1;

        return $out;
    }
    $made = flow_contacts_sole_inflow_upsert($hint);
    $contactId = is_array($made) ? trim((string) ($made['id'] ?? '')) : '';
    $inboxId = trim($inboxId);
    if ($contactId !== '' && $inboxId !== '' && $inboxId !== $contactId && function_exists('flow_kontakt_stamp_inbox')) {
        try {
            flow_kontakt_stamp_inbox($inboxId, $contactId);
        } catch (Throwable) {
        }
    }
    $out['written'] = $contactId !== '' ? 1 : 0;
    $out['contact_id'] = $contactId;

    return $out;
}

/**
 * @return array{ok:bool,dry:bool,seen:int,written:int,would:int,skipped:string}
 */
function flow_contacts_sole_mirror_inbox_all(bool $dry): array
{
    $out = ['ok' => true, 'dry' => $dry, 'seen' => 0, 'written' => 0, 'would' => 0, 'skipped' => ''];
    if (!flow_contacts_sole()) {
        $out['skipped'] = 'flag';

        return $out;
    }
    if (!function_exists('flow_inkorg_contacts')) {
        $out['skipped'] = 'missing';

        return $out;
    }
    foreach (flow_inkorg_contacts() as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $out['seen']++;
        $one = flow_contacts_sole_mirror_inbox((string) ($row['id'] ?? $id), $row, $dry);
        $out['written'] += (int) ($one['written'] ?? 0);
        $out['would'] += (int) ($one['would'] ?? 0);
    }

    return $out;
}
