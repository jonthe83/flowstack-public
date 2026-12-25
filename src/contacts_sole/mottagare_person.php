<?php

declare(strict_types=1);

/**
 * Mottagare ur order: personer, namnjämförelse, ägare och kontakt.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Ordens ägare. owners om den har poster, annars medsokande.
 * Samma person i båda listorna räknas en gång.
 *
 * @param array<string, mixed> $row
 * @return list<array<string, mixed>>
 */
function flow_contacts_sole_order_people(array $row): array
{
    foreach (['owners', 'medsokande'] as $key) {
        $list = $row[$key] ?? null;
        if (!is_array($list)) {
            continue;
        }
        $people = [];
        foreach ($list as $person) {
            if (is_array($person)) {
                $people[] = $person;
            }
        }
        if ($people !== []) {
            return $people;
        }
    }

    return [];
}

/** Första och sista namnet. Mellannamn ingår inte. Tomt när namnet saknar båda. */
function flow_contacts_sole_name_first_last_same(string $a, string $b): bool
{
    if (!function_exists('flow_ordrar_name_parts')) {
        return false;
    }
    $left = flow_ordrar_name_parts($a);
    $right = flow_ordrar_name_parts($b);
    if (count($left) < 2 || count($right) < 2) {
        return false;
    }

    return $left[0] === $right[0] && $left[count($left) - 1] === $right[count($right) - 1];
}

/**
 * Kontaktens första namn är något av orderpersonens förnamn, och efternamnen är lika.
 * Bindestreck delas. Jämförelsen loggar inget nummer.
 */
function flow_contacts_sole_name_given_last_same(string $slotName, string $orderName): bool
{
    if (!function_exists('flow_ordrar_name_parts')) {
        return false;
    }
    $slot = flow_ordrar_name_parts($slotName);
    $order = flow_ordrar_name_parts($orderName);
    if (count($slot) < 2 || count($order) < 2) {
        return false;
    }
    if ($slot[count($slot) - 1] !== $order[count($order) - 1]) {
        return false;
    }
    $first = $slot[0];
    $given = [];
    foreach (array_slice($order, 0, -1) as $part) {
        $given[] = $part;
        foreach (explode('-', $part) as $sub) {
            if ($sub !== '') {
                $given[] = $sub;
            }
        }
    }

    return in_array($first, $given, true);
}

/**
 * Personer på ordern med samma för- och efternamn som $name.
 *
 * @param array<string, mixed> $row
 * @return list<array<string, mixed>>
 */
function flow_contacts_sole_first_last_hits(array $row, string $name): array
{
    if (!flow_contacts_sole_name_first_last_same($name, $name)) {
        return [];
    }
    $hits = [];
    foreach (flow_contacts_sole_order_people($row) as $person) {
        $personName = (string) ($person['name'] ?? $person['namn'] ?? '');
        if (flow_contacts_sole_name_first_last_same($name, $personName)) {
            $hits[] = $person;
        }
    }

    return $hits;
}

/**
 * Personen på ordern när för- och efternamn ger exakt en träff.
 * Mellannamn ignoreras. Flera träffar ger null.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_recipient_order_person_first_last(array $row, string $name): ?array
{
    $hits = flow_contacts_sole_first_last_hits($row, $name);

    return count($hits) === 1 ? $hits[0] : null;
}

/**
 * Kod för en olöst ägarplats. Tom text när numret saknas, annars ogiltig form,
 * namn som skiljer sig mer än mellannamn, eller flera personer med samma
 * för- och efternamn. Inget nummer ingår.
 */
function flow_contacts_sole_pnr_ambiguous_reason_code(array $row, string $name, string $pnrText, string $pnrRaw): string
{
    $valid = function_exists('flow_kontakt_pnr_valid') && flow_kontakt_pnr_valid($pnrRaw);
    if (!$valid) {
        return trim($pnrRaw) === '' && $pnrText === '' ? 'pnr_missing' : 'pnr_invalid';
    }
    if (count(flow_contacts_sole_first_last_hits($row, $name)) >= 2) {
        return 'name_multiple';
    }

    return 'name_mismatch';
}

function flow_contacts_sole_pnr_ambiguous_reason_text(string $code): string
{
    $text = match ($code) {
        'pnr_missing' => 'Personnumret saknas.',
        'pnr_invalid' => 'Personnumret har fel format.',
        'name_mismatch' => 'Namnet skiljer sig mer än mellannamn.',
        'name_multiple' => 'Flera personer har samma för- och efternamn.',
        default => 'Orsaken saknas.',
    };
    $safe = flow_contacts_sole_pnr_list_text($text);

    return $safe !== '' ? $safe : 'Orsaken saknas.';
}

/**
 * Kontakten sparades i Kontakter efter ordern.
 * Lantmäteriets egen skrivning räknas inte. Saknad ordertid räknas inte.
 *
 * @param array<string, mixed> $owner
 * @param array<string, mixed> $contact
 * @param array<string, mixed> $row
 */
function flow_contacts_sole_owner_saved_after_order(array $owner, array $contact, array $row): bool
{
    $orderTs = flow_contacts_sole_paint_order_ts($row);
    if ($orderTs === '') {
        return false;
    }
    $saved = trim((string) ($owner['saved_at'] ?? ''));
    if ($saved === '') {
        if (trim((string) ($contact['owner_stamp'] ?? '')) === 'lantmateriet') {
            return false;
        }
        $saved = trim((string) ($contact['updated_at'] ?? ''));
    }
    if ($saved === '') {
        return false;
    }

    return flow_contacts_sole_paint_ts_cmp($saved, $orderTs) > 0;
}

/**
 * Personen på ordern när det normaliserade namnet ger exakt en träff.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_recipient_order_person(array $row, string $name): ?array
{
    $nameKey = flow_contacts_sole_name_key($name);
    if ($nameKey === '') {
        return null;
    }
    $hits = [];
    foreach (flow_contacts_sole_order_people($row) as $person) {
        $personName = (string) ($person['name'] ?? $person['namn'] ?? '');
        if (flow_contacts_sole_name_key($personName) === $nameKey) {
            $hits[] = $person;
        }
    }

    return count($hits) === 1 ? $hits[0] : null;
}

/**
 * Exakt namn först. Annars tilltalsnamn: första namnet på platsen finns bland
 * orderpersonens förnamn och efternamnen är lika.
 * Finns ett nummer på platsen måste det vara samma som orderpersonens.
 * Tom plats kräver exakt ett nummer bland träffarna. Numret loggas inte.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_order_person_for_owner(array $row, string $name, string $pnrRaw): ?array
{
    $exact = flow_contacts_sole_recipient_order_person($row, $name);
    if (is_array($exact)) {
        return $exact;
    }
    $hits = [];
    foreach (flow_contacts_sole_order_people($row) as $person) {
        $personName = (string) ($person['name'] ?? $person['namn'] ?? '');
        if (flow_contacts_sole_name_given_last_same($name, $personName)) {
            $hits[] = $person;
        }
    }
    if ($hits === []) {
        return null;
    }
    $slotKey = flow_contacts_sole_pnr_key($pnrRaw);
    if ($slotKey !== '') {
        $matched = [];
        foreach ($hits as $person) {
            $personKey = flow_contacts_sole_pnr_key((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
            if ($personKey !== '' && strlen($personKey) === strlen($slotKey) && hash_equals($personKey, $slotKey)) {
                $matched[] = $person;
            }
        }

        return count($matched) === 1 ? $matched[0] : null;
    }
    $distinct = [];
    foreach ($hits as $person) {
        $raw = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
        $key = flow_contacts_sole_pnr_distinct_key($raw);
        if ($key === '') {
            continue;
        }
        $distinct[$key] = $person;
    }

    return count($distinct) === 1 ? array_values($distinct)[0] : null;
}

/**
 * Kontaktens ägare när listan har minst en person. Tom lista: null, så kopian gäller.
 * Tomt personnummer eller tom adress fylls bara när namnet ger exakt en person.
 * Noll eller flera träffar lämnar fältet tomt och sätter ambiguous.
 * Giltigt personnummer och samma för- och efternamn (mellannamn ignoreras) är löst.
 * Samma sak när ägarplatsen sparats i Kontakter efter ordern.
 * $reasons fylls med index och orsak för varje olöst plats. Värdet skrivs inte i logg.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $contact
 * @param list<array{index:int,reason:string}>|null $reasons
 * @return list<array<string, mixed>>|null
 */
function flow_contacts_sole_recipient_owners_from(array $row, array $contact, ?bool &$ambiguous = null, ?array &$reasons = null): ?array
{
    $ambiguous = false;
    if (is_array($reasons)) {
        $reasons = [];
    }
    $raw = $contact['owners'] ?? null;
    if (!is_array($raw)) {
        return null;
    }
    $built = [];
    foreach ($raw as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        $email = trim((string) ($owner['email'] ?? ''));
        $phone = trim((string) ($owner['phone'] ?? ''));
        $pnr = flow_contacts_sole_pnr_text((string) ($owner['personnummer'] ?? ''));
        $address = trim((string) ($owner['address'] ?? $owner['adress'] ?? ''));
        if ($name === '' && $email === '' && $phone === '' && $pnr === '') {
            continue;
        }
        if ($pnr === '' || $address === '') {
            $match = flow_contacts_sole_order_person_for_owner($row, $name, (string) ($owner['personnummer'] ?? ''));
            if (is_array($match)) {
                if ($pnr === '') {
                    $pnr = flow_contacts_sole_pnr_text((string) ($match['personnummer'] ?? ''));
                }
                if ($address === '') {
                    $address = trim((string) ($match['address'] ?? $match['adress'] ?? ''));
                }
            } else {
                $pnrValid = function_exists('flow_kontakt_pnr_valid')
                    ? flow_kontakt_pnr_valid((string) ($owner['personnummer'] ?? ''))
                    : false;
                $loose = $pnrValid ? flow_contacts_sole_recipient_order_person_first_last($row, $name) : null;
                if (is_array($loose)) {
                    if ($address === '') {
                        $address = trim((string) ($loose['address'] ?? $loose['adress'] ?? ''));
                    }
                } elseif ($pnrValid && flow_contacts_sole_owner_saved_after_order($owner, $contact, $row)) {
                    // Platsen är redan sparad i Kontakter. Orderns korta namn lämnas.
                } else {
                    $ambiguous = true;
                    if (is_array($reasons)) {
                        $reasons[] = [
                            'index' => (int) $i,
                            'reason' => flow_contacts_sole_pnr_ambiguous_reason_text(
                                flow_contacts_sole_pnr_ambiguous_reason_code(
                                    $row,
                                    $name,
                                    $pnr,
                                    (string) ($owner['personnummer'] ?? '')
                                )
                            ),
                        ];
                    }
                }
            }
        }
        if (!$ambiguous && $pnr !== '' && flow_contacts_sole_recipient_order_person($row, $name) === null) {
            $slotKey = flow_contacts_sole_pnr_key((string) ($owner['personnummer'] ?? ''));
            if ($slotKey !== '') {
                $conflict = false;
                $same = false;
                foreach (flow_contacts_sole_order_people($row) as $person) {
                    $personName = (string) ($person['name'] ?? $person['namn'] ?? '');
                    if (!flow_contacts_sole_name_given_last_same($name, $personName)) {
                        continue;
                    }
                    $personKey = flow_contacts_sole_pnr_key((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
                    if ($personKey === '') {
                        continue;
                    }
                    if (strlen($personKey) === strlen($slotKey) && hash_equals($personKey, $slotKey)) {
                        $same = true;
                    } else {
                        $conflict = true;
                    }
                }
                if ($conflict && !$same) {
                    $ambiguous = true;
                    if (is_array($reasons)) {
                        $reasons[] = [
                            'index' => (int) $i,
                            'reason' => flow_contacts_sole_pnr_ambiguous_reason_text('name_mismatch'),
                        ];
                    }
                }
            }
        }
        $built[] = [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'address' => $address,
            'personnummer' => $pnr,
        ];
    }

    return $built === [] ? null : $built;
}

/**
 * @param list<array<string, mixed>> $owners
 * @return list<array<string, mixed>>
 */
function flow_contacts_sole_recipient_med_owners(array $owners, string $huvud): array
{
    $huvud = trim($huvud);
    $out = [];
    foreach ($owners as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($huvud !== '' && flow_contacts_sole_recipient_same_name($huvud, $name)) {
            continue;
        }
        $out[] = $owner;
    }

    return $out;
}

/**
 * Kontakten för raden. Flaggan av eller saknat id ger null och gör inget uppslag.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_recipient_contact(array $row): ?array
{
    if (!flow_contacts_sole()) {
        return null;
    }
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '') {
        return null;
    }
    $contact = flow_contacts_sole_linked_contact($id);
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'] = [];
    }
    if (!array_key_exists($id, $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id] = is_array($contact) ? $contact : null;
    }

    return is_array($contact) ? $contact : null;
}

/**
 * Mottagare för utgående flöden.
 * Flaggan av: radens kopia, utan kontaktuppslag.
 * Flaggan på: kontaktens icke-tomma värden, annars kopian.
 * Saknad kontakt lämnar kopian. Tomma kontaktfält målar inte över.
 * Produkt, nätägare, fastighet och pris ingår inte.
 *
 * @param array<string, mixed> $row
 * @return array{name:string,email:string,phone:string,street:string,postal:string,city:string,display:string,owners:list<array<string,mixed>>}
 */
function flow_contacts_sole_recipient(array $row): array
{
    $copy = flow_contacts_sole_recipient_copy($row);
    $contact = flow_contacts_sole_recipient_contact($row);
    if (!is_array($contact)) {
        return $copy;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $strict = flow_contacts_strict();
    foreach (['name', 'email', 'phone', 'street', 'postal', 'city', 'display'] as $key) {
        $value = trim((string) ($view[$key] ?? ''));
        if ($strict || $value !== '') {
            $copy[$key] = $value;
        }
    }
    if ($strict && function_exists('flow_contacts_strict_owners')) {
        $copy['owners'] = flow_contacts_strict_owners($contact);
    } else {
        $owners = flow_contacts_sole_recipient_owners_from($row, $contact);
        if ($owners !== null) {
            $copy['owners'] = $owners;
        }
    }

    return $copy;
}
