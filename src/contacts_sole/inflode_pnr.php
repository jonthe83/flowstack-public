<?php

declare(strict_types=1);

/**
 * Inflöde: plats, personnummerledtrådar, upsert och parter.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Delar en sammanslagen adress i gata, postnummer och ort.
 * address_extract fyller bara saknad ort eller postnummer när bolag och gata finns.
 * Telefonen lämnas orörd.
 *
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_contacts_sole_inflow_place(array $hint, bool $extract = true): array
{
    $phone = trim((string) ($hint['phone'] ?? ''));
    $street = trim((string) ($hint['street'] ?? $hint['gata'] ?? ''));
    $city = trim((string) ($hint['city'] ?? $hint['ort'] ?? ''));
    $postal = trim((string) ($hint['postal_code'] ?? $hint['postal'] ?? $hint['postnr'] ?? $hint['postnummer'] ?? ''));
    $address = trim((string) ($hint['address'] ?? ''));
    if (($street === '' || $city === '' || $postal === '') && $address !== '') {
        $parts = function_exists('flow_address_parts')
            ? flow_address_parts($address)
            : (function_exists('flow_kontakt_parse_address') ? flow_kontakt_parse_address($address) : ['street' => $address, 'city' => '', 'postal' => '']);
        if ($street === '') {
            $street = trim((string) ($parts['street'] ?? ''));
        }
        if ($city === '') {
            $city = trim((string) ($parts['city'] ?? ''));
        }
        if ($postal === '') {
            $postal = trim((string) ($parts['postal'] ?? ''));
        }
    }
    $company = trim((string) ($hint['company'] ?? ''));
    if ($extract && $company !== '' && $street !== '' && ($city === '' || $postal === '') && function_exists('flow_address_extract')) {
        try {
            $extracted = flow_address_extract([
                'company' => $company,
                'street' => $street,
                'city' => $city,
                'postal' => $postal,
                'name' => trim((string) ($hint['name'] ?? '')),
                'thread_id' => trim((string) ($hint['thread_id'] ?? '')),
            ]);
        } catch (Throwable) {
            $extracted = [];
        }
        if (!empty($extracted['deferred'])) {
            // inkorgssidan: uppslaget körs efter svaret, när inflow_upsert vet kontaktens id
            $GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED_INFLOW'] = ['company' => $company, 'street' => $street, 'city' => $city, 'postal' => $postal, 'name' => trim((string) ($hint['name'] ?? '')), 'thread_id' => trim((string) ($hint['thread_id'] ?? ''))];
        }
        if (!empty($extracted['certain']) && empty($extracted['review'])) {
            $extractedCity = trim((string) ($extracted['city'] ?? ''));
            $extractedPostal = trim((string) ($extracted['postal'] ?? ''));
            if ($city === '' && $extractedCity !== '') {
                $city = $extractedCity;
            }
            if ($postal === '' && $extractedPostal !== '') {
                $postal = $extractedPostal;
            }
        }
    }
    $hint['phone'] = $phone;
    $hint['street'] = $street;
    $hint['city'] = $city;
    $hint['postal_code'] = $postal;
    if ($address === '' && $street !== '') {
        $hint['address'] = trim($street . ($postal !== '' || $city !== '' ? ', ' . trim($postal . ' ' . $city) : ''));
    }

    return $hint;
}

/**
 * Hittar eller skapar en kontakt. Flaggan av ger null och skriver inget.
 *
 * @param array<string, mixed> $hint
 * @return array<string, mixed>|null
 */
/**
 * @param array<string, mixed> $hint
 * @return list<array{name:string,pnr:string}>
 */
function flow_contacts_sole_pnr_hint_jobs(array $hint): array
{
    $jobs = [];
    $top = '';
    foreach (['personnummer', 'pnr'] as $key) {
        if (!array_key_exists($key, $hint)) {
            continue;
        }
        $stored = flow_contacts_sole_pnr_store_value((string) $hint[$key]);
        if ($stored !== '') {
            $top = $stored;
        }
    }
    if ($top !== '') {
        $jobs[] = [
            'name' => flow_contacts_sole_name_key((string) ($hint['name'] ?? '')),
            'pnr' => $top,
        ];
    }
    foreach (['owners', 'medsokande'] as $listKey) {
        if (!isset($hint[$listKey]) || !is_array($hint[$listKey])) {
            continue;
        }
        foreach ($hint[$listKey] as $person) {
            if (!is_array($person)) {
                continue;
            }
            $stored = flow_contacts_sole_pnr_store_value((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
            if ($stored === '') {
                continue;
            }
            $jobs[] = [
                'name' => flow_contacts_sole_name_key((string) ($person['name'] ?? $person['namn'] ?? '')),
                'pnr' => $stored,
            ];
        }
    }

    return $jobs;
}

/**
 * @param list<array<string, mixed>> $owners
 */
function flow_contacts_sole_pnr_owner_slot(array $owners, string $nameKey, string $want): ?int
{
    foreach ($owners as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        if (flow_contacts_sole_pnr_store_value((string) ($owner['personnummer'] ?? '')) === $want) {
            return $i;
        }
    }
    if ($nameKey !== '') {
        $hits = [];
        foreach ($owners as $i => $owner) {
            if (!is_array($owner)) {
                continue;
            }
            if (flow_contacts_sole_name_key((string) ($owner['name'] ?? $owner['namn'] ?? '')) === $nameKey) {
                $hits[] = $i;
            }
        }
        if (count($hits) === 1) {
            return $hits[0];
        }
    }
    $empty = [];
    foreach ($owners as $i => $owner) {
        if (!is_array($owner)) {
            continue;
        }
        if (trim((string) ($owner['personnummer'] ?? '')) === '') {
            $empty[] = $i;
        }
    }
    if (count($empty) === 1) {
        return $empty[0];
    }

    return null;
}

/**
 * Skriver hintens personnummer i lagringsform. Tomt skriver inte över ett nummer som finns.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_contacts_sole_pnr_commit_hint(array $row, array $hint): array
{
    $id = trim((string) ($row['id'] ?? ''));
    if ($id === '' || !function_exists('flow_kontakter_mutate') || !function_exists('flow_kontakt_get')) {
        return $row;
    }
    $jobs = flow_contacts_sole_pnr_hint_jobs($hint);
    if ($jobs === []) {
        return $row;
    }
    $fresh = flow_kontakt_get($id);
    if (!is_array($fresh)) {
        return $row;
    }
    $owners = [];
    foreach (is_array($fresh['owners'] ?? null) ? $fresh['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }
    if ($owners === []) {
        $owners[] = ['name' => trim((string) ($hint['name'] ?? '')), 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => ''];
    }
    $changed = false;
    foreach ($jobs as $job) {
        $want = (string) $job['pnr'];
        $idx = flow_contacts_sole_pnr_owner_slot($owners, (string) $job['name'], $want);
        if ($idx === null) {
            continue;
        }
        $current = (string) ($owners[$idx]['personnummer'] ?? '');
        $currentStored = flow_contacts_sole_pnr_store_value($current);
        if ($current !== '' && $currentStored !== $want) {
            continue;
        }
        if ($current !== $want) {
            $owners[$idx]['personnummer'] = $want;
            $changed = true;
        }
    }
    if (array_key_exists('personnummer', $fresh)) {
        $topWant = '';
        foreach (['personnummer', 'pnr'] as $key) {
            if (!array_key_exists($key, $hint)) {
                continue;
            }
            $stored = flow_contacts_sole_pnr_store_value((string) $hint[$key]);
            if ($stored !== '') {
                $topWant = $stored;
            }
        }
        if ($topWant !== '') {
            $cur = (string) $fresh['personnummer'];
            $curStored = flow_contacts_sole_pnr_store_value($cur);
            if (($cur === '' || $curStored === $topWant) && $cur !== $topWant) {
                $fresh['personnummer'] = $topWant;
                $changed = true;
            }
        }
    }
    if (!$changed) {
        return $fresh;
    }
    $top = array_key_exists('personnummer', $fresh) ? (string) $fresh['personnummer'] : null;
    flow_kontakter_mutate_ids([$id], static function (array &$contacts) use ($id, $owners, $top): void {
        if (!isset($contacts[$id]) || !is_array($contacts[$id])) {
            return;
        }
        $contacts[$id]['owners'] = $owners;
        if ($top !== null) {
            $contacts[$id]['personnummer'] = $top;
        }
        $contacts[$id]['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    });
    $again = flow_kontakt_get($id);

    return is_array($again) ? $again : $row;
}

function flow_contacts_sole_inflow_upsert(array $hint): ?array
{
    if (!flow_contacts_sole() || !function_exists('flow_kontakt_find_or_create')) {
        return null;
    }
    flow_contacts_sole_pnr_digits_push();
    unset($GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED_INFLOW']);
    try {
        $hint = flow_contacts_sole_inflow_place($hint);
        $deferredIn = $GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED_INFLOW'] ?? null;
        unset($GLOBALS['_FLOW_INKORG_ADDRESS_DEFERRED_INFLOW']);
        try {
            $row = flow_kontakt_find_or_create($hint, false, false, !empty($hint['fill_blanks_only']));
        } catch (Throwable $e) {
            if (!empty($GLOBALS['_FLOW_LEAD_CONTACT_WATCH'])) {
                $GLOBALS['_FLOW_LEAD_CONTACT_LAST_ERROR'] = $e;
            }
            return null;
        }
        if (is_array($row)) {
            $row = flow_contacts_sole_pnr_commit_hint($row, $hint);
            if (is_array($deferredIn) && isset($row['id']) && (trim((string) ($row['postal_code'] ?? '')) === '' || trim((string) ($row['city'] ?? '')) === '') && function_exists('flow_address_inkorg_defer_register')) {
                flow_address_inkorg_defer_register($deferredIn, (string) $row['id']);
            }
            $writtenId = trim((string) ($row['id'] ?? ''));
            flow_contacts_sole_cache_forget($writtenId !== '' ? $writtenId : null);
        }

        return is_array($row) ? $row : null;
    } finally {
        flow_contacts_sole_pnr_digits_pop();
    }
}

/** Sätter contact_id på påminnelse och, om $order, på ordern. Övriga kolumner rörs inte. */
function flow_contacts_sole_inflow_link(FlowStore $store, int $reminderId, string $contactId, bool $order = true): void
{
    if (!flow_contacts_sole() || $reminderId <= 0 || trim($contactId) === '') {
        return;
    }
    $ref = (string) $reminderId;
    if (function_exists('flow_kontakt_stamp_reminder')) {
        try {
            flow_kontakt_stamp_reminder($store, $reminderId, $contactId);
        } catch (Throwable $e) {
            flow_contacts_sole_inflow_fail('contacts_sole.inflow_link', $ref, $e);
        }
    }
    if ($order && function_exists('flow_kontakt_stamp_order')) {
        try {
            flow_kontakt_stamp_order($reminderId, $contactId);
        } catch (Throwable $e) {
            flow_contacts_sole_inflow_fail('contacts_sole.inflow_link', $ref, $e);
        }
    }
}

/**
 * Uppslag på e-post, sedan telefon. Hopslagningsregeln som kräver gata på båda
 * sidor gäller inte: ett tomt uppslag är inte en andra adress.
 *
 * @param array<string, mixed> $contacts
 */
function flow_contacts_sole_party_match(array $contacts, string $email, string $phone): ?string
{
    if ($email !== '' && !(function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email))) {
        foreach ($contacts as $id => $row) {
            if (!is_array($row) || !function_exists('flow_kontakt_row_email')) {
                continue;
            }
            $rowEmail = flow_kontakt_row_email($row);
            if ($rowEmail === '' || $rowEmail !== $email) {
                continue;
            }
            if (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($rowEmail)) {
                continue;
            }

            return (string) $id;
        }
    }
    if ($phone !== '' && !(function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone))) {
        foreach ($contacts as $id => $row) {
            if (!is_array($row) || !function_exists('flow_kontakt_row_phone')) {
                continue;
            }
            $rowPhone = flow_kontakt_row_phone($row);
            if ($rowPhone === '' || $rowPhone !== $phone) {
                continue;
            }
            if (function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($rowPhone)) {
                continue;
            }

            return (string) $id;
        }
    }

    return null;
}

/**
 * Index på owner_email / owner_phone. Hela registret läses bara när SQL
 * saknas och det här inte är en sidvisning.
 */
function flow_contacts_sole_party_id_lookup(string $email, string $phone): string
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if ($sql instanceof FlowPdoContactStore) {
        if ($email !== '' && !(function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email))) {
            foreach ($sql->findByEmail($email) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowEmail = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
                if ($rowEmail === '' || (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($rowEmail))) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                if ($id !== '') {
                    return $id;
                }
            }
        }
        if ($phone !== '' && !(function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone))) {
            foreach ($sql->findByPhone($phone) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowPhone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
                if ($rowPhone === '' || (function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($rowPhone))) {
                    continue;
                }
                $id = trim((string) ($row['id'] ?? ''));
                if ($id !== '') {
                    return $id;
                }
            }
        }
        if (function_exists('flow_kontakter_sql_is_sole_source') && flow_kontakter_sql_is_sole_source()) {
            return '';
        }
        if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
            return '';
        }
    } elseif (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
        return '';
    }
    if (!function_exists('flow_kontakter_load')) {
        return '';
    }
    $found = flow_contacts_sole_party_match(flow_kontakter_load(), $email, $phone);

    return is_string($found) ? $found : '';
}

/** Central contact_id för e-post eller telefon. Flaggan av ger tom sträng. */
function flow_contacts_sole_party_id(string $email, string $phone = ''): string
{
    if (!flow_contacts_sole()) {
        return '';
    }
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : mb_strtolower(trim($email));
    $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone($phone) : trim($phone);
    if ($email === '' && $phone === '') {
        return '';
    }
    $key = $email . "\n" . $phone;
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_PARTY']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_PARTY']) && array_key_exists($key, $GLOBALS['_FLOW_CONTACTS_SOLE_PARTY'])) {
        return (string) $GLOBALS['_FLOW_CONTACTS_SOLE_PARTY'][$key];
    }
    try {
        $found = flow_contacts_sole_party_id_lookup($email, $phone);
    } catch (Throwable) {
        return '';
    }
    $id = is_string($found) ? $found : '';
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_PARTY']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_PARTY'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_PARTY'] = [];
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_PARTY'][$key] = $id;

    return $id;
}

/**
 * Samma fält som divert_property skickar till find_or_create.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_property_hint(array $row): array
{
    return [
        'name' => (string) ($row['huvudsokande'] ?? $row['name'] ?? $row['customer_name'] ?? ''),
        'email' => (string) ($row['email'] ?? ''),
        'phone' => (string) ($row['phone'] ?? ''),
        'address' => (string) ($row['address'] ?? $row['huvudsokande_address'] ?? ''),
        'street' => (string) ($row['gata'] ?? ''),
        'city' => (string) ($row['ort'] ?? $row['city'] ?? ''),
        'postal_code' => (string) ($row['postnummer'] ?? $row['postnr'] ?? ''),
        'company' => (string) ($row['company'] ?? ''),
        'fastighetsbeteckning' => (string) ($row['fastighetsbeteckning'] ?? ''),
    ];
}
