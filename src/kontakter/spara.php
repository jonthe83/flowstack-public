<?php

declare(strict_types=1);

/**
 * Spara, ta bort och publik vy av kontakt.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * En annan kontakt med samma e-post eller telefon, under adresspärren.
 * Träffar inte den rad som sparas, och inte enbart samma gata.
 *
 * @param array<string, array<string, mixed>> $contacts
 * @param array<string, mixed> $saved
 * @return array{id:string,rule:string}|null
 */
function flow_kontakt_save_reuse_match(array $contacts, array $saved): ?array
{
    $self = (string) ($saved['id'] ?? '');
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($saved) : '';
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($saved) : '';
    $name = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($saved) : '';
    $streetKey = (string) ($saved['street_key'] ?? '');
    if ($streetKey === '' && trim((string) ($saved['street'] ?? '')) !== '') {
        $streetKey = flow_kontakt_street_key((string) $saved['street']);
    }
    $postal = (string) ($saved['postal_code'] ?? '');
    $city = (string) ($saved['city'] ?? '');
    foreach ($contacts as $id => $other) {
        if (!is_array($other) || (string) $id === '' || (string) $id === $self) {
            continue;
        }
        $rule = flow_kontakt_reuse_rule($other, $streetKey, $postal, $email, $phone, $name, $city, false);
        if ($rule === 'email' || $rule === 'phone') {
            return ['id' => (string) $id, 'rule' => $rule];
        }
    }

    return null;
}

/**
 * Id:n som flow_kontakt_save_input behöver: den egna raden och varje kontakt som kan ha
 * samma e-post (primär, sekundär, ägare) eller telefon. Det är allt flow_kontakt_save_reuse_match
 * och flow_kontakt_secondary_from_input jämför. Null: inget riktat urval, läs hela registret som förut.
 *
 * @param list<string> $emails
 * @param list<string> $phones
 * @return list<string>|null
 */
function flow_kontakt_save_scope(string $selfId, array $emails, array $phones): ?array
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return null;
    }
    $ids = [];
    if (trim($selfId) !== '') {
        $ids[trim($selfId)] = true;
    }
    $lookups = [];
    foreach ($emails as $email) {
        $norm = flow_kontakt_email((string) $email);
        if ($norm !== '') {
            $lookups['e:' . $norm] = [$norm, ''];
        }
    }
    foreach ($phones as $phone) {
        $norm = flow_kontakt_phone((string) $phone);
        if ($norm !== '') {
            $lookups['p:' . $norm] = ['', $norm];
        }
    }
    foreach ($lookups as [$email, $phone]) {
        $found = $sql->candidateIds($email, $phone, '');
        if ($found === null) {
            return null;
        }
        foreach ($found as $id) {
            $ids[(string) $id] = true;
        }
    }
    $out = array_keys($ids);
    sort($out, SORT_STRING);

    return $out;
}

/**
 * Sparar kontaktformuläret. Återanvänder bara den kontakt som sparas när e-post eller telefon matchar.
 * Andra dubbletter slås ihop via kontakter.dedupe.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakt_save_input(array $input): array
{
    $id = trim((string) ($input['id'] ?? ''));
    $raw = $id !== '' ? flow_kontakt_fetch($id) : null;
    if (is_array($raw) && function_exists('flow_record_company_allowed') && !flow_record_company_allowed($raw['company'] ?? null)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $postedCompany = flow_normalize_company($input['company'] ?? null);
    if ($postedCompany !== null && function_exists('flow_company_allowed') && !flow_company_allowed($postedCompany)) {
        throw new InvalidArgumentException('Inte behörig.');
    }
    $existing = is_array($raw) ? $raw : null;
    $streetRaw = trim((string) ($input['street'] ?? ''));
    $street = flow_kontakt_address_placeholder($streetRaw) ? '' : flow_norm_street_letter($streetRaw);
    $postedEmail = flow_kontakt_email((string) ($input['email'] ?? ''));
    // E-post räcker. Gata krävs bara när kontakten saknar e-post.
    if ($street === '' && $postedEmail === '') {
        throw new InvalidArgumentException('Skriv e-post eller gata och nummer.');
    }
    $postal = flow_kontakt_postal((string) ($input['postal_code'] ?? ''));
    $postedPostal = trim((string) ($input['postal_code'] ?? ''));
    if ($postedPostal !== '' && $postal === '') {
        throw new InvalidArgumentException('Postnumret ska vara fem siffror.');
    }
    $city = flow_kontakt_city_name(trim((string) ($input['city'] ?? '')));
    // Dolt fält (kärnkund utan bransch) skickas inte: då ligger befintligt värde kvar.
    $fastighet = !array_key_exists('fastighetsbeteckning', $input) && function_exists('flow_copy_core') && flow_copy_core()
        ? trim((string) ($existing['fastighetsbeteckning'] ?? ''))
        : trim((string) ($input['fastighetsbeteckning'] ?? ''));
    $email = flow_kontakt_email((string) ($input['email'] ?? ''));
    $prevEmail = is_array($existing) && function_exists('flow_kontakt_row_email')
        ? flow_kontakt_email(flow_kontakt_row_email($existing))
        : '';
    $emailSame = is_array($existing) && $email === $prevEmail;
    $testOk = is_array($existing) && !empty($existing['is_test']) && flow_kontakt_known_test_address($email);
    if (flow_kontakt_address_blocked($email) && !$emailSame && !$testOk) {
        throw new InvalidArgumentException('E-postadressen tillhör inte en kund.');
    }
    $phone = flow_kontakt_phone((string) ($input['phone'] ?? ''));
    $contactSlot = (string) ($input['contact_person'] ?? '1');
    if (!in_array($contactSlot, ['1', '2'], true)) {
        $contactSlot = '1';
    }
    $prevOwners = is_array($existing['owners'] ?? null) ? array_values($existing['owners']) : [];
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $inputStamp = trim((string) ($input['owner_stamp'] ?? ''));
    if ($inputStamp !== 'lantmateriet') {
        $inputStamp = 'kontakter';
    }
    $autosave = ($input['kt_autosave'] ?? null) === true
        || ($input['kt_autosave'] ?? null) === 1
        || (string) ($input['kt_autosave'] ?? '') === '1'
        || (string) ($input['kt_autosave'] ?? '') === 'true';
    $owners = [];
    foreach (['1', '2'] as $slot) {
        $name = trim((string) ($input['owner_name_' . $slot] ?? ''));
        $postedPnr = trim((string) ($input['owner_pnr_' . $slot] ?? ''));
        $prev = is_array($prevOwners[(int) $slot - 1] ?? null) ? $prevOwners[(int) $slot - 1] : [];
        $prevName = trim((string) ($prev['name'] ?? ''));
        $prevPnr = trim((string) ($prev['personnummer'] ?? ''));
        $isContact = $contactSlot === $slot;
        // Formuläret har ett mejl och en telefon, bara på kontaktpersonen.
        // Den andra ägaren har inga sådana fält, så de sparade värdena ska ligga kvar.
        $keptEmail = $isContact ? $email : trim((string) ($prev['email'] ?? ''));
        $keptPhone = $isContact ? $phone : trim((string) ($prev['phone'] ?? ''));
        // Autospar tar bort personnummer ur POST. Ett tomt namn får inte slänga ägaren.
        if ($autosave && $name === '' && ($prevName !== '' || $prevPnr !== '')) {
            $name = $prevName;
            $pnr = $prevPnr;
        } else {
            // Tomt namn på ägare 2 tar bort ägaren. Ett maskerat nummer är formulärets eko, inte ny inmatning.
            $echoedPnr = $slot === '2' && !$autosave && flow_kontakt_pnr_is_masked($postedPnr);
            if ($name === '' && ($postedPnr === '' || $echoedPnr)) {
                continue;
            }
            if ($name === '') {
                throw new InvalidArgumentException('Skriv namn på ägaren.');
            }
            if ($autosave) {
                $pnr = $prevPnr;
            } elseif (!array_key_exists('owner_pnr_' . $slot, $input) && function_exists('flow_copy_core') && flow_copy_core()) {
                // Kärnkund: formuläret kan ha ritats före pnr kom via Lantmäteri-synk. Saknad nyckel rör inte pnr.
                $pnr = $prevPnr;
            } elseif ($postedPnr === '') {
                $pnr = '';
            } elseif (flow_kontakt_pnr_is_masked($postedPnr)) {
                $pnr = $prevPnr;
            } elseif (!flow_kontakt_pnr_valid($postedPnr)) {
                throw new InvalidArgumentException('Personnumret är ogiltigt.');
            } elseif (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_pnr_store_value')) {
                $pnr = flow_contacts_sole_pnr_store_value($postedPnr);
            } else {
                $pnr = flow_pnr_normalize($postedPnr);
            }
        }
        $ownerRow = [
            'name' => $name,
            'personnummer' => $pnr,
            'contact' => $isContact,
            'email' => $keptEmail,
            'phone' => $keptPhone,
        ];
        $savedAt = trim((string) ($prev['saved_at'] ?? ''));
        if ($inputStamp !== 'lantmateriet') {
            $savedAt = $now;
        }
        if ($savedAt !== '') {
            $ownerRow['saved_at'] = $savedAt;
        }
        $owners[] = $ownerRow;
    }
    // Autospar skickar bara två platser. Ägare utanför dem ska inte försvinna.
    if ($autosave) {
        $extraCount = count($prevOwners);
        for ($extra = 2; $extra < $extraCount; $extra++) {
            if (is_array($prevOwners[$extra])) {
                $owners[] = $prevOwners[$extra];
            }
        }
    }
    if ($owners === [] && $email !== '') {
        // Bara e-post: en kontaktperson utan namn.
        $owners[] = ['name' => '', 'personnummer' => '', 'contact' => true, 'email' => $email, 'phone' => $phone, 'saved_at' => $now];
    }
    if ($owners === []) {
        throw new InvalidArgumentException('Skriv minst en ägare.');
    }
    if (!$autosave && count($owners) > 2) {
        throw new InvalidArgumentException('En adress kan ha högst två ägare.');
    }
    $hasContact = false;
    foreach ($owners as $owner) {
        if (!empty($owner['contact'])) {
            $hasContact = true;
        }
    }
    if (!$hasContact) {
        $owners[0]['contact'] = true;
        $owners[0]['email'] = $email;
        $owners[0]['phone'] = $phone;
    }
    $kind = 'person';
    foreach ($owners as $owner) {
        if (flow_kontakt_company_name((string) ($owner['name'] ?? ''))) {
            $kind = 'company';
            break;
        }
    }
    $ovrigt = array_key_exists('ovrigt', $input)
        ? trim((string) $input['ovrigt'])
        : flow_kontakt_ovrigt(is_array($existing) ? $existing : []);
    if (function_exists('mb_substr')) {
        $ovrigt = mb_substr($ovrigt, 0, 4000, 'UTF-8');
    } else {
        $ovrigt = substr($ovrigt, 0, 4000);
    }
    $office = flow_normalize_company(is_array($existing) ? ($existing['company'] ?? null) : null);
    if ($office === null) {
        $office = flow_normalize_company($input['company'] ?? null);
        if ($office === null && function_exists('flow_selected_company')) {
            $office = flow_selected_company();
        }
    }
    $row = [
        'id' => $existing ? (string) ($existing['id'] ?? $id) : flow_kontakt_new_id(),
        'street' => $street,
        'street_key' => flow_kontakt_street_key($street),
        'postal_code' => $postal,
        'city' => $city,
        'fastighetsbeteckning' => $fastighet,
        'kind' => $kind,
        'owners' => $owners,
        'created_at' => (string) ($existing['created_at'] ?? $now),
        'updated_at' => $now,
        'owner_stamp' => $inputStamp,
    ];
    if (is_array($existing)) {
        foreach ($existing as $key => $value) {
            if (!array_key_exists((string) $key, $row)) {
                $row[(string) $key] = $value;
            }
        }
    }
    if ($office !== null) {
        $row['company'] = $office;
    }
    if ($ovrigt !== '') {
        $row['ovrigt'] = $ovrigt;
    } else {
        unset($row['ovrigt']);
    }
    foreach (['vaxelriktare', 'laddbox'] as $brandKey) {
        if (!array_key_exists($brandKey, $input)) {
            continue;
        }
        $brand = mb_substr(trim((string) $input[$brandKey]), 0, 100, 'UTF-8');
        if ($brand === '') {
            unset($row[$brandKey]);
        } else {
            $row[$brandKey] = $brand;
        }
    }
    // Riktat urval (egen rad + samma e-post eller telefon) i stället för hela registret.
    // Null: något index saknas eller en fråga gav för många träffar, då som förut.
    $scope = flow_kontakt_save_scope(
        (string) $row['id'],
        [$email, flow_kontakt_row_email($row), (string) ($input['email2'] ?? ''), (string) ($input['email3'] ?? '')],
        [flow_kontakt_row_phone($row)]
    );
    $scopeStore = $scope !== null ? flow_kontakter_pdo_store() : null;
    $loadScope = static fn (): array => $scopeStore instanceof FlowPdoContactStore ? $scopeStore->getMany($scope ?? []) : flow_kontakter_load();
    $secondaryContacts = $loadScope();
    $pair = flow_kontakt_secondary_from_input(
        $input,
        is_array($existing) ? $existing : null,
        $email,
        $owners,
        $secondaryContacts,
        (string) $row['id']
    );
    if ($pair[0] !== '' || $pair[1] !== '' || array_key_exists('email2', $input) || array_key_exists('email3', $input)) {
        $row['email2'] = $pair[0];
        $row['email3'] = $pair[1];
    }
    if (array_key_exists('phone2', $input)) {
        $row['phone2'] = flow_kontakt_phone((string) $input['phone2']);
    } elseif (isset($row['phone2'])) {
        $row['phone2'] = flow_kontakt_phone((string) $row['phone2']);
    }
    $applied = [];
    $preview = $loadScope();
    $preview[(string) $row['id']] = $row;
    $willMerge = flow_kontakt_save_reuse_match($preview, $preview[(string) $row['id']]) !== null;
    $saved = flow_kontakter_mutate_ids($scopeStore instanceof FlowPdoContactStore ? $scope : null, function (array &$contacts) use ($row, &$applied): array {
        $id = (string) $row['id'];
        $contacts[$id] = $row;
        $match = flow_kontakt_save_reuse_match($contacts, $contacts[$id]);
        if ($match !== null && isset($contacts[$match['id']]) && is_array($contacts[$match['id']]) && function_exists('flow_kontakt_merge_rows')) {
            $from = (string) $match['id'];
            $contacts[$id] = flow_kontakt_merge_rows($contacts[$id], $contacts[$from], (string) $match['rule']);
            $contacts[$id]['id'] = $id;
            unset($contacts[$from]);
            $applied = [[
                'from' => $from,
                'to' => $id,
                'rule' => (string) $match['rule'],
                'reason' => 'återanvänd',
            ]];
        }

        return $contacts[$id];
    }, $willMerge);
    if ($applied !== [] && function_exists('flow_kontakt_repoint') && function_exists('flow_kontakt_dedupe_log')) {
        $merge = $applied[0];
        $from = (string) ($merge['from'] ?? '');
        $to = (string) ($merge['to'] ?? '');
        $store = function_exists('flow_store') ? flow_store() : null;
        $move = static function () use ($store, $from, $to): void {
            flow_kontakt_repoint($store instanceof FlowStore ? $store : null, $from, $to);
        };
        if (function_exists('flow_kontakt_quiet_call')) {
            flow_kontakt_quiet_call($move);
        } else {
            $move();
        }
        flow_kontakt_dedupe_log($from, $to, (string) ($merge['rule'] ?? ''), 'återanvänd', 'save_input');
    }
    return is_array($saved) ? $saved : $row;
}

function flow_kontakt_delete(string $id): void
{
    $id = trim($id);
    if ($id === '' || flow_kontakt_get($id) === null) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    // Mjuk radering: raden och adresserna sparas i arkivet (deleted_at, deleted_by) och döljs, raderas aldrig.
    // Spärren mot massradering gäller en ofullständig ögonblicksbild. Här döljs ett enda känt id.
    flow_kontakter_soft_delete([$id], 'kontakter.delete', true);
}

/** @param array<string, mixed> $row */
function flow_kontakt_public(array $row): array
{
    $copy = $row;
    $owners = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $owner['personnummer'] = flow_kontakt_pnr_mask((string) ($owner['personnummer'] ?? ''));
        $owners[] = $owner;
    }
    $copy['owners'] = $owners;
    return $copy;
}
