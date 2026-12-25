<?php

declare(strict_types=1);

/**
 * Ägarnummer och fastighetsbeteckning från order och fullmakt.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Fullmakten för en order. Saknad token eller oläsbar fil ger null.
 *
 * @return array<string, mixed>|null
 */
function flow_contacts_owner_pnr_fill_doc(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    if (!function_exists('fullmakt_load_doc')) {
        $boot = dirname(__DIR__, 2) . '/fullmakt/lib/bootstrap.php';
        if (is_file($boot) && !defined('FULLMAKT_ROOT')) {
            require_once $boot;
        }
        $file = dirname(__DIR__, 2) . '/fullmakt/lib/store.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
    if (!function_exists('fullmakt_load_doc')) {
        return null;
    }
    try {
        $doc = fullmakt_load_doc($token);
    } catch (Throwable) {
        return null;
    }

    return is_array($doc) ? $doc : null;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed>|null $doc
 * @return list<array<string, mixed>>
 */
function flow_contacts_owner_pnr_fill_people(array $row, ?array $doc): array
{
    $people = [];
    foreach (flow_contacts_sole_order_people($row) as $person) {
        $people[] = $person;
    }
    $topName = trim((string) ($row['huvudsokande'] ?? $row['name'] ?? $row['customer_name'] ?? ''));
    $topPnr = trim((string) ($row['personnummer'] ?? ''));
    if ($topName !== '' && $topPnr !== '') {
        $people[] = ['name' => $topName, 'personnummer' => $topPnr];
    }
    if (!is_array($doc)) {
        return $people;
    }
    $docName = trim((string) ($doc['namn'] ?? ''));
    $docPnr = trim((string) ($doc['personnummer'] ?? ''));
    if ($docName !== '' && $docPnr !== '') {
        $people[] = ['name' => $docName, 'personnummer' => $docPnr];
    }
    $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
    $huvud = is_array($parter['huvudsokande'] ?? null) ? $parter['huvudsokande'] : [];
    $huvudName = trim((string) ($huvud['namn'] ?? ''));
    $huvudPnr = trim((string) ($huvud['personnummer'] ?? ''));
    if ($huvudName !== '' && $huvudPnr !== '') {
        $people[] = ['name' => $huvudName, 'personnummer' => $huvudPnr];
    }
    $med = $parter['medsokande'] ?? null;
    if (is_array($med)) {
        foreach ($med as $party) {
            if (!is_array($party)) {
                continue;
            }
            $name = trim((string) ($party['namn'] ?? $party['name'] ?? ''));
            $pnr = trim((string) ($party['personnummer'] ?? ''));
            if ($name !== '' && $pnr !== '') {
                $people[] = ['name' => $name, 'personnummer' => $pnr];
            }
        }
    }

    return $people;
}

/**
 * Ett personnummer när namnet ger exakt ett nummer. Flera olika nummer ger tomt.
 * Returen är lagringsform och lämnar inte funktionen via svar eller logg.
 *
 * @param list<array<string, mixed>> $people
 */
function flow_contacts_owner_pnr_fill_pick(array $people, string $nameKey): string
{
    if ($nameKey === '') {
        return '';
    }
    $collect = static function (array $people, callable $match) : array {
        $distinct = [];
        foreach ($people as $person) {
            if (!is_array($person)) {
                continue;
            }
            $personName = (string) ($person['name'] ?? $person['namn'] ?? '');
            if (!$match($personName)) {
                continue;
            }
            $pnr = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
            $key = flow_contacts_sole_pnr_distinct_key($pnr);
            if ($key === '') {
                continue;
            }
            $distinct[$key] = $pnr;
        }

        return $distinct;
    };
    $exact = $collect($people, static function (string $personName) use ($nameKey): bool {
        return flow_contacts_sole_name_key($personName) === $nameKey;
    });
    if (count($exact) === 1) {
        return flow_contacts_sole_pnr_owner_store((string) array_values($exact)[0]);
    }
    if ($exact !== []) {
        return '';
    }
    $loose = $collect($people, static function (string $personName) use ($nameKey): bool {
        return flow_contacts_sole_name_given_last_same($nameKey, $personName);
    });
    if (count($loose) !== 1) {
        return '';
    }

    return flow_contacts_sole_pnr_owner_store((string) array_values($loose)[0]);
}

function flow_contacts_owner_pnr_fill_blocked(FlowStore $store): string
{
    if (!function_exists('flow_kontakter_sql_is_sole_source') || !flow_kontakter_sql_is_sole_source()) {
        return 'Kontakterna måste ligga i SQL. Inget skrevs.';
    }
    if (!flow_contacts_sole_undo_pdo($store) instanceof PDO) {
        return 'Ångerloggen kräver SQL. Inget skrevs.';
    }
    if (!function_exists('flow_fastighet_write_contact')) {
        return 'Kontaktlagret saknas. Inget skrevs.';
    }

    return '';
}

/**
 * Fyller tomt personnummer på ägare och tom fastighetsbeteckning från order och fullmakt.
 * Tilltalsnamn räcker när efternamnet stämmer och numret är samma.
 * En saknad andra ägare läggs till när ordern har ett giltigt nummer och kontakten har en ledig plats.
 * Ifyllda värden skrivs inte över. Ordrar som är pnr_name_ambiguous hoppas över
 * och listas med id. Torr som standard. Svaret har bara antal och id.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_owner_pnr_fill(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'dry' => true, 'written' => false];
    }
    $dry = flow_contacts_sole_wants_dry($input);
    if (!$dry) {
        $block = flow_contacts_owner_pnr_fill_blocked($store);
        if ($block !== '') {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => false,
                'error' => $block,
                'counts' => ['contacts' => 0, 'owners' => 0, 'fastighet' => 0],
                'ids' => [],
                'pnr_name_ambiguous' => [],
            ]);
        }
    }
    $orders = [];
    if (function_exists('flow_purchase_all')) {
        foreach (flow_purchase_all() as $row) {
            if (is_array($row)) {
                $orders[] = $row;
            }
        }
    }
    $ambiguous = [];
    $usable = [];
    foreach ($orders as $row) {
        $orderId = (int) ($row['reminder_id'] ?? 0);
        if ($orderId <= 0) {
            $orderId = (int) ($row['id'] ?? 0);
        }
        if (flow_contacts_sole_row_pnr_name_ambiguous($row)) {
            if ($orderId > 0) {
                $ambiguous[$orderId] = $orderId;
            }
            continue;
        }
        $usable[] = $row;
    }
    $ambiguousIds = array_values($ambiguous);
    sort($ambiguousIds);
    $byContact = [];
    foreach ($usable as $row) {
        $contactId = trim((string) ($row['contact_id'] ?? ''));
        if ($contactId === '') {
            continue;
        }
        $byContact[$contactId][] = $row;
    }
    $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    $ids = [];
    $pnrCount = 0;
    $fastCount = 0;
    $jobs = [];
    foreach ($byContact as $contactId => $rows) {
        $contact = isset($contacts[$contactId]) && is_array($contacts[$contactId]) ? $contacts[$contactId] : null;
        if (!is_array($contact) && function_exists('flow_kontakt_get')) {
            $contact = flow_kontakt_get((string) $contactId);
        }
        if (!is_array($contact)) {
            continue;
        }
        $people = [];
        $fastighets = [];
        foreach ($rows as $row) {
            $doc = flow_contacts_owner_pnr_fill_doc(trim((string) ($row['fullmakt_token'] ?? '')));
            foreach (flow_contacts_owner_pnr_fill_people($row, $doc) as $person) {
                $people[] = $person;
            }
            $fast = trim((string) ($row['fastighetsbeteckning'] ?? ''));
            if ($fast !== '') {
                $fastighets[$fast] = $fast;
            }
            if (is_array($doc)) {
                $docFast = trim((string) ($doc['fastighetsbeteckning'] ?? ''));
                if ($docFast !== '') {
                    $fastighets[$docFast] = $docFast;
                }
            }
        }
        $owners = [];
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $owners[] = $owner;
            }
        }
        $beforeOwners = $owners;
        $pnrHere = 0;
        foreach ($owners as $index => $owner) {
            if (trim((string) ($owner['personnummer'] ?? '')) !== '') {
                continue;
            }
            $nameKey = flow_contacts_sole_name_key((string) ($owner['name'] ?? ''));
            $pnr = flow_contacts_owner_pnr_fill_pick($people, $nameKey);
            if ($pnr === '') {
                continue;
            }
            $beforeOwners[$index]['pnr_clear'] = 1;
            $owners[$index]['personnummer'] = $pnr;
            $pnrHere++;
        }
        $free = max(0, 2 - count($owners));
        if ($free > 0) {
            $missing = [];
            foreach ($people as $person) {
                if (!is_array($person)) {
                    continue;
                }
                $personName = trim((string) ($person['name'] ?? $person['namn'] ?? ''));
                $rawPnr = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
                if ($personName === '' || $rawPnr === '') {
                    continue;
                }
                if (!function_exists('flow_kontakt_pnr_valid') || !flow_kontakt_pnr_valid($rawPnr)) {
                    continue;
                }
                $pnrKey = flow_contacts_sole_pnr_key($rawPnr);
                if ($pnrKey === '') {
                    continue;
                }
                $stored = flow_contacts_sole_pnr_owner_store($rawPnr);
                if ($stored === '') {
                    continue;
                }
                $taken = false;
                foreach ($owners as $owner) {
                    if (!is_array($owner)) {
                        continue;
                    }
                    $ownerName = trim((string) ($owner['name'] ?? ''));
                    if ($ownerName !== '') {
                        if (flow_contacts_sole_name_key($ownerName) === flow_contacts_sole_name_key($personName)) {
                            $taken = true;
                            break;
                        }
                        if (flow_contacts_sole_name_given_last_same($ownerName, $personName)
                            || flow_contacts_sole_name_given_last_same($personName, $ownerName)) {
                            $taken = true;
                            break;
                        }
                    }
                    $ownerKey = flow_contacts_sole_pnr_key((string) ($owner['personnummer'] ?? ''));
                    if ($ownerKey !== '' && strlen($ownerKey) === strlen($pnrKey) && hash_equals($ownerKey, $pnrKey)) {
                        $taken = true;
                        break;
                    }
                }
                if ($taken || isset($missing[$pnrKey])) {
                    continue;
                }
                $missing[$pnrKey] = [
                    'name' => $personName,
                    'personnummer' => $stored,
                    'contact' => false,
                    'email' => '',
                    'phone' => '',
                ];
            }
            if ($missing !== [] && count($missing) <= $free) {
                foreach ($missing as $extra) {
                    $owners[] = $extra;
                    $pnrHere++;
                }
            }
        }
        $beforeFast = trim((string) ($contact['fastighetsbeteckning'] ?? ''));
        $nextFast = $beforeFast;
        if ($beforeFast === '' && count($fastighets) === 1) {
            $nextFast = (string) array_values($fastighets)[0];
        }
        $fastHere = $nextFast !== $beforeFast ? 1 : 0;
        if ($pnrHere === 0 && $fastHere === 0) {
            continue;
        }
        $ids[] = (string) $contactId;
        $pnrCount += $pnrHere;
        $fastCount += $fastHere;
        $jobs[] = [
            'id' => (string) $contactId,
            'owners' => $owners,
            'before_owners' => $beforeOwners,
            'fastighetsbeteckning' => $nextFast,
            'before_fast' => $beforeFast,
            'updated_at' => trim((string) ($contact['updated_at'] ?? '')),
            'pnr' => $pnrHere,
            'fastighet' => $fastHere,
        ];
    }
    sort($ids);
    $counts = ['contacts' => count($ids), 'owners' => $pnrCount, 'fastighet' => $fastCount];
    if ($dry) {
        return flow_contacts_sole_public([
            'ok' => true,
            'dry' => true,
            'written' => false,
            'counts' => $counts,
            'ids' => $ids,
            'pnr_name_ambiguous' => $ambiguousIds,
        ]);
    }
    $batch = '';
    $seq = 1;
    $writtenIds = [];
    $writtenPnr = 0;
    $writtenFast = 0;
    foreach ($jobs as $job) {
        if (!is_array($job)) {
            continue;
        }
        $contactId = (string) $job['id'];
        if ($batch === '') {
            $batch = flow_contacts_sole_batch();
        }
        $before = [
            'owners' => $job['before_owners'],
            'fastighetsbeteckning' => (string) $job['before_fast'],
            'updated_at' => (string) $job['updated_at'],
        ];
        $after = [
            'owners' => $job['owners'],
            'fastighetsbeteckning' => (string) $job['fastighetsbeteckning'],
        ];
        if (!flow_contacts_sole_undo_add($batch, $seq, 'property', 'contact', $contactId, $before, $after)) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => $writtenIds !== [],
                'batch_id' => $batch,
                'error' => 'Ångerloggen kunde inte skrivas. Inget mer skrevs.',
                'counts' => ['contacts' => count($writtenIds), 'owners' => $writtenPnr, 'fastighet' => $writtenFast],
                'ids' => $writtenIds,
                'pnr_name_ambiguous' => $ambiguousIds,
            ]);
        }
        $seq++;
        if (flow_contacts_sole()) {
            flow_contacts_sole_pnr_digits_push();
        }
        try {
            $wrote = flow_fastighet_write_contact($contactId, [
                'owners' => $job['owners'],
                'fastighetsbeteckning' => (string) $job['fastighetsbeteckning'],
            ]);
        } catch (Throwable) {
            $wrote = false;
        } finally {
            if (flow_contacts_sole()) {
                flow_contacts_sole_pnr_digits_pop();
            }
        }
        if (!$wrote) {
            return flow_contacts_sole_public([
                'ok' => false,
                'dry' => false,
                'written' => $writtenIds !== [],
                'batch_id' => $batch,
                'error' => 'Kontakten kunde inte skrivas. Inget mer skrevs.',
                'counts' => ['contacts' => count($writtenIds), 'owners' => $writtenPnr, 'fastighet' => $writtenFast],
                'ids' => $writtenIds,
                'pnr_name_ambiguous' => $ambiguousIds,
            ]);
        }
        $writtenIds[] = $contactId;
        $writtenPnr += (int) $job['pnr'];
        $writtenFast += (int) $job['fastighet'];
        flow_contacts_sole_cache_forget($contactId);
    }
    sort($writtenIds);

    return flow_contacts_sole_public([
        'ok' => true,
        'dry' => false,
        'written' => $writtenIds !== [],
        'batch_id' => $batch,
        'counts' => ['contacts' => count($writtenIds), 'owners' => $writtenPnr, 'fastighet' => $writtenFast],
        'ids' => $writtenIds,
        'pnr_name_ambiguous' => $ambiguousIds,
    ]);
}
