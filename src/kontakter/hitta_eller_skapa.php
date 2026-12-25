<?php

declare(strict_types=1);

/**
 * Hitta eller skapa kontakt.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skälskod när find_or_create returnerar null (intern, boxadress, icke_person, tom_hint,
 * saknar_namn_epost, saknar_kanal, mutate_null). Bara koder, aldrig persondata.
 */
function flow_kontakt_skip(string $code): ?array
{
    $GLOBALS['_FLOW_KONTAKT_SKIP_REASON'] = $code;

    return null;
}

/**
 * Skapar eller återanvänder en kontakt.
 * En träff på e-post eller telefon följer adresspärren: två satta adresser som skiljer sig blir inte samma kontakt.
 * Anropet rör bara den här kontakten. Andra dubbletter slås ihop via kontakter.dedupe.
 *
 * @param array<string, mixed> $hint name, email, phone, address, personnummer, city, postal_code, fastighetsbeteckning
 * @param bool $dedupe false hoppar över den extra träffen som kan fästa hinten på en annan kontakt. Automatiska anrop skickar false och slår inte ihop kontakter.
 * @param bool $dry true skriver inget: svarar med skäl (null) eller ['id' => 'dry'] om en kontakt skulle skapas. Ignorerar träffar på befintliga kontakter.
 * @return array<string, mixed>|null
 */
function flow_kontakt_find_or_create(array $hint, bool $lookup = true, bool $dedupe = true, bool $fillBlanksOnly = false, bool $dry = false): ?array
{
    unset($GLOBALS['_FLOW_KONTAKT_SKIP_REASON']);
    $parsed = flow_kontakt_parse_address((string) ($hint['address'] ?? ''));
    if ($parsed['street'] === '' && trim((string) ($hint['street'] ?? '')) !== '') {
        $parsed['street'] = trim((string) $hint['street']);
        $parsed['street_key'] = flow_kontakt_street_key($parsed['street']);
    }
    if ($parsed['postal'] === '' && trim((string) ($hint['postal_code'] ?? '')) !== '') {
        $scan = flow_kontakt_postal_scan((string) $hint['postal_code']);
        if ($scan['invalid']) {
            $parsed['postal_invalid'] = true;
        } elseif ($scan['postal'] !== '') {
            $parsed['postal'] = $scan['postal'];
        }
    }
    if ($parsed['city'] === '') {
        $parsed['city'] = flow_kontakt_city_name(trim((string) ($hint['city'] ?? '')));
    } else {
        $parsed['city'] = flow_kontakt_city_name($parsed['city']);
    }
    $email = flow_kontakt_email((string) ($hint['email'] ?? ''));
    $testHint = $hint;
    $testHint['email'] = $email;
    $testLead = flow_kontakt_hint_is_test_lead($testHint);
    if (flow_kontakt_address_blocked($email) && !($testLead && flow_kontakt_test_email_kept($email))) {
        $email = '';
    }
    $phone = flow_kontakt_phone((string) ($hint['phone'] ?? ''));
    if (flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    $norm = flow_kontakt_normalize_person_name(trim((string) ($hint['name'] ?? '')), $parsed['city']);
    $name = $norm['name'];
    if ($parsed['city'] === '' && $norm['city'] !== '') {
        $parsed['city'] = flow_kontakt_city_name($norm['city']);
    }
    // Boxadress är ingen gata, men en köpare med mejl eller telefon ska ändå få en kontakt (utan gata).
    if (flow_kontakt_is_po_box($parsed['street']) && ($email !== '' || $phone !== '')) {
        $parsed['street'] = '';
        $parsed['street_key'] = '';
    }
    if (flow_kontakt_text_is_internal($name) || flow_kontakt_is_internal_place($parsed['street_key'], $parsed['city'])) {
        return flow_kontakt_skip('intern');
    }
    if (flow_kontakt_is_po_box($parsed['street'])) {
        return flow_kontakt_skip('boxadress');
    }
    if (flow_kontakt_nonperson_name($name)) {
        return flow_kontakt_skip('icke_person');
    }
    if (flow_kontakt_platform_name($name)) {
        $name = '';
    }
    if ($parsed['street_key'] === '' && $email === '' && $phone === '' && $name === '') {
        return flow_kontakt_skip('tom_hint');
    }
    if ($dry) {
        // shortcut: ignorerar träffar på befintliga kontakter, räcker för skäl (status/repair), se vid behov mutatorn.
        if ($name === '' && $email === '' && $phone === '') {
            return flow_kontakt_skip('saknar_namn_epost');
        }
        if ($parsed['street_key'] === '' && $email === '' && $phone === '') {
            return flow_kontakt_skip('saknar_kanal');
        }

        return ['id' => 'dry'];
    }
    if (!empty($parsed['postal_invalid'])) {
        $parsed['street_key'] = '';
    }
    $extractCompany = function_exists('flow_address_company') ? flow_address_company((string) ($hint['company'] ?? '')) : '';
    $lmDenied = false;
    $deferredIn = null; // inkorgssidan: ArcGIS/Grok-uppslaget körs efter svaret
    $givenPostal = (string) $parsed['postal'];
    $givenCity = (string) $parsed['city'];
    $cityKind = $extractCompany !== '' && function_exists('flow_address_city_kind') ? flow_address_city_kind($extractCompany, (string) $parsed['city']) : 'unknown';
    $postalKind = $extractCompany !== '' && function_exists('flow_address_postal_kind') ? flow_address_postal_kind($extractCompany, (string) $parsed['postal']) : 'unknown';
    if ($lookup && $extractCompany !== '' && $parsed['street'] !== '' && function_exists('flow_address_extract') && (
        $parsed['city'] === ''
        || $cityKind === 'outside'
        || ($cityKind === 'inside' && ($parsed['postal'] === '' || $postalKind === 'outside'))
    )) {
        $extracted = flow_address_extract([
            'company' => $extractCompany,
            'street' => (string) $parsed['street'],
            'city' => (string) $parsed['city'],
            'postal' => (string) $parsed['postal'],
            'name' => $name,
            'thread_id' => (string) ($hint['thread_id'] ?? ''),
        ]);
        if (!empty($extracted['deferred'])) {
            $deferredIn = ['company' => $extractCompany, 'street' => (string) $parsed['street'], 'city' => (string) $parsed['city'], 'postal' => (string) $parsed['postal'], 'name' => $name, 'thread_id' => (string) ($hint['thread_id'] ?? '')];
        }
        if (!empty($extracted['lm_denied'])) {
            $lmDenied = true; // nekat Lantmäteriet-uppslag: kontakten köas nedan när id är känt
        }
        if (!empty($extracted['review'])) {
            $hint['address_review'] = true;
        } elseif (!empty($extracted['certain'])) {
            $lookPostal = (string) ($extracted['postal'] ?? '');
            $lookCity = (string) ($extracted['city'] ?? '');
            $normPostal = static function (string $value): string {
                return flow_kontakt_postal($value);
            };
            $foldCity = static function (string $value): string {
                if (function_exists('flow_kontakt_city_key')) {
                    return flow_kontakt_city_key($value);
                }

                return function_exists('flow_lead_town_key') ? flow_lead_town_key($value) : mb_strtolower(trim($value));
            };
            $postalConflict = $givenPostal !== '' && $lookPostal !== '' && $normPostal($givenPostal) !== $normPostal($lookPostal);
            $cityConflict = $givenCity !== '' && $lookCity !== '' && $foldCity($givenCity) !== '' && $foldCity($givenCity) !== $foldCity($lookCity);
            if (!$postalConflict && !$cityConflict) {
                if ($parsed['postal'] === '' && $lookPostal !== '') {
                    $parsed['postal'] = $lookPostal;
                }
                if ($parsed['city'] === '' && $lookCity !== '') {
                    $parsed['city'] = $lookCity;
                }
            }
        }
    }
    $legacyLookup = is_callable($GLOBALS['_FLOW_KONTAKT_POSTORT_LOOKUP'] ?? null);
    if (!$legacyLookup && function_exists('flow_config')) {
        $cfg = flow_config();
        $block = is_array($cfg['kontakter'] ?? null) ? $cfg['kontakter'] : [];
        $legacyLookup = trim((string) ($block['lookup_provider'] ?? 'rot')) === 'static';
    }
    if ($lookup && $legacyLookup && empty($parsed['postal_invalid']) && ($parsed['postal'] === '' || $parsed['city'] === '' || trim((string) ($hint['fastighetsbeteckning'] ?? '')) === '') && $parsed['street'] !== '') {
        $found = flow_kontakt_lookup_postort($parsed['street'], $parsed['postal']);
        if ($parsed['postal'] === '' && $found['postal_code'] !== '') {
            $parsed['postal'] = $found['postal_code'];
        }
        if ($parsed['city'] === '' && $found['city'] !== '') {
            $parsed['city'] = $found['city'];
        }
        if (trim((string) ($hint['fastighetsbeteckning'] ?? '')) === '' && $found['fastighetsbeteckning'] !== '') {
            $hint['fastighetsbeteckning'] = $found['fastighetsbeteckning'];
        }
    }
    if ($extractCompany !== '' && $parsed['city'] !== '' && function_exists('flow_address_city_kind') && flow_address_city_kind($extractCompany, (string) $parsed['city']) === 'outside') {
        $parsed['city'] = '';
        if (function_exists('flow_address_postal_kind') && flow_address_postal_kind($extractCompany, (string) $parsed['postal']) !== 'inside') {
            $parsed['postal'] = '';
        }
        $hint['address_review'] = true;
    } elseif ($parsed['city'] !== '') {
        unset($hint['address_review']);
    }
    $hintOut = [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'personnummer' => (string) ($hint['personnummer'] ?? ''),
        'street' => $parsed['street'],
        'street_key' => $parsed['street_key'],
        'postal_code' => $parsed['postal'],
        'city' => $parsed['city'],
        'fastighetsbeteckning' => trim((string) ($hint['fastighetsbeteckning'] ?? '')),
        'kind' => flow_kontakt_company_name($name) ? 'company' : 'person',
        'address_review' => !empty($hint['address_review']),
        'company' => $extractCompany,
        'test_lead' => $testLead,
    ];
    // $dedupe false: bara e-post, telefon och adressuppslag. Ingen extra hopslagningsträff.
    $allowStreet = empty($parsed['postal_invalid']);
    $requirePostal = !empty($hint['require_postal']) || !empty($GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL']);
    $emailDespiteAddress = !empty($hint['email_link']);
    $reusedId = '';
    $reusedRule = '';
    $skip = '';
    // Utan dedupe läser uppslaget bara e-post, telefon och adress: då räcker de kontakter som index pekar ut.
    // Id:n räknas fram i skrivtransaktionen (mutateIds), och null därifrån betyder hela registret.
    // Med dedupe jämförs hela registret, så den vägen läser allt som förut.
    $scope = null;
    if (!$dedupe) {
        $sqlStore = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
        if ($sqlStore instanceof FlowPdoContactStore) {
            $scope = static fn (): ?array => $sqlStore->candidateIds($email, $phone, $allowStreet ? (string) $hintOut['street_key'] : '', (string) $hintOut['postal_code'], (string) $hintOut['city']);
        }
    }
    $mutator = function (array &$contacts) use ($hintOut, $email, $phone, $allowStreet, $fillBlanksOnly, $extractCompany, $testLead, $requirePostal, $emailDespiteAddress, $dedupe, &$reusedId, &$reusedRule, &$skip): ?array {
        $id = null;
        $matchedRule = '';
        if ($email !== '' && function_exists('flow_kontakt_secondary_holder')) {
            $secId = flow_kontakt_secondary_holder($contacts, $email);
            if ($secId !== '' && isset($contacts[$secId]) && is_array($contacts[$secId])) {
                $reusedId = $secId;
                $reusedRule = 'secondary';
                $contacts[$secId]['id'] = $secId;

                return $contacts[$secId];
            }
        }
        if ($testLead) {
            if ($email !== '') {
                // Kontakten på samma gata prövas först, så valet mellan flera med samma mejl (KOM-180)
                // inte hänger på id-ordningen. Annars flyttas fel kontakts adress.
                $emailOrder = $contacts;
                if ((string) $hintOut['street_key'] !== '') {
                    $sameStreet = [];
                    $otherStreet = [];
                    foreach ($contacts as $cid => $row) {
                        $haveKey = is_array($row) ? flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? '')) : '';
                        if ($haveKey !== '' && flow_kontakt_street_keys_equal($haveKey, (string) $hintOut['street_key'])) {
                            $sameStreet[$cid] = $row;
                        } else {
                            $otherStreet[$cid] = $row;
                        }
                    }
                    $emailOrder = $sameStreet + $otherStreet;
                }
                foreach ($emailOrder as $cid => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $rowEmail = flow_kontakt_row_email($row);
                    if ($rowEmail === '' || $rowEmail !== $email) {
                        continue;
                    }
                    if (!$emailDespiteAddress && !flow_kontakt_party_names_agree((string) $hintOut['name'], flow_kontakt_row_name($row))) {
                        continue;
                    }
                    if (!$emailDespiteAddress && function_exists('flow_kontakt_merge_address_block')) {
                        $candidate = [
                            'id' => 'ny',
                            'street' => (string) $hintOut['street'],
                            'street_key' => (string) $hintOut['street_key'],
                            'postal_code' => (string) $hintOut['postal_code'],
                            'city' => (string) $hintOut['city'],
                        ];
                        $block = flow_kontakt_merge_address_block($candidate, $row, 'email');
                        if ($block !== '') {
                            flow_kontakt_merge_skip_log('email', 'ny', (string) $cid, $block);
                            continue;
                        }
                    }
                    $id = (string) $cid;
                    $matchedRule = 'email';
                    break;
                }
            }
        } else {
            $id = flow_kontakt_find($contacts, (string) $hintOut['street_key'], (string) $hintOut['postal_code'], $email, $phone, $allowStreet, (string) $hintOut['name'], (string) $hintOut['city'], $requirePostal, $emailDespiteAddress);
            if ($id !== null && isset($contacts[$id]) && is_array($contacts[$id])) {
                $matchedRule = flow_kontakt_reuse_rule($contacts[$id], (string) $hintOut['street_key'], (string) $hintOut['postal_code'], $email, $phone, (string) $hintOut['name'], (string) $hintOut['city'], $allowStreet);
            }
        }
        if ($id === null && $testLead && $phone !== '') {
            foreach ($contacts as $cid => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowPhone = flow_kontakt_row_phone($row);
                $rowEmail = flow_kontakt_row_email($row);
                $rowIsTest = function_exists('flow_test_lead_email_reason') && flow_test_lead_email_reason($rowEmail) !== '';
                if ($rowPhone === '' || $rowPhone !== $phone || !$rowIsTest || !flow_kontakt_row_channel_ok($row, (string) $hintOut['name']) || !flow_kontakt_party_names_agree((string) $hintOut['name'], flow_kontakt_row_name($row))) {
                    continue;
                }
                if (function_exists('flow_kontakt_channel_address_block')) {
                    $candidate = [
                        'id' => 'ny',
                        'street' => (string) $hintOut['street'],
                        'street_key' => (string) $hintOut['street_key'],
                        'postal_code' => (string) $hintOut['postal_code'],
                        'city' => (string) $hintOut['city'],
                    ];
                    $block = flow_kontakt_channel_address_block($candidate, $row, 'phone');
                    if ($block !== '') {
                        flow_kontakt_merge_skip_log('phone', 'ny', (string) $cid, $block);
                        continue;
                    }
                }
                if (flow_kontakt_phone_reuse_name_block($email, $rowEmail, (string) $hintOut['name'], flow_kontakt_row_name($row))) {
                    continue;
                }
                $id = (string) $cid;
                $matchedRule = 'phone';
                break;
            }
        }
        if ($id === null && $dedupe && !$testLead && function_exists('flow_kontakt_dedupe_match_contact')) {
            $virtual = [
                'street' => (string) $hintOut['street'],
                'street_key' => (string) $hintOut['street_key'],
                'postal_code' => (string) $hintOut['postal_code'],
                'city' => (string) $hintOut['city'],
                'kind' => (string) $hintOut['kind'],
                'owners' => [[
                    'name' => (string) $hintOut['name'],
                    'personnummer' => '',
                    'contact' => true,
                    'email' => $email,
                    'phone' => $phone,
                ]],
            ];
            $id = flow_kontakt_dedupe_match_contact($contacts, $virtual);
            if ($id !== null && isset($contacts[$id]) && is_array($contacts[$id])) {
                $haveEmails = function_exists('flow_kontakt_row_emails') ? flow_kontakt_row_emails($contacts[$id]) : [];
                $matchedRule = ($email !== '' && in_array($email, $haveEmails, true)) ? 'email' : 'address';
                if ($matchedRule === 'address' && flow_kontakt_address_reuse_conflict($contacts[$id], (string) $hintOut['name'], $email, $phone)) {
                    flow_kontakt_merge_skip_log('address', 'ny', (string) $id, 'annan person');
                    $id = null;
                    $matchedRule = '';
                }
                if ($requirePostal && $matchedRule === 'address') {
                    $havePostal = flow_kontakt_postal((string) ($contacts[$id]['postal_code'] ?? ''));
                    $wantPostal = flow_kontakt_postal((string) $hintOut['postal_code']);
                    if ($havePostal === '' || $wantPostal === '' || $havePostal !== $wantPostal) {
                        $id = null;
                        $matchedRule = '';
                    }
                }
            }
        }
        if ($id !== null && isset($contacts[$id]) && is_array($contacts[$id])) {
            $reusedId = (string) $id;
            $reusedRule = $matchedRule !== '' ? $matchedRule : 'address';
            if ($fillBlanksOnly) {
                $contacts[$id] = flow_kontakt_fill_owner_blanks($contacts[$id], $hintOut);
            } else {
                $contacts[$id] = flow_kontakt_fill_blanks($contacts[$id], $hintOut);
                $contacts[$id] = flow_kontakt_fill_owner_blanks($contacts[$id], $hintOut);
                if (function_exists('flow_kontakt_take_latest_address')) {
                    $contacts[$id] = flow_kontakt_take_latest_address($contacts[$id], $hintOut);
                }
            }
            $contacts[$id]['id'] = $id;
            if (!empty($hintOut['address_review'])) {
                $contacts[$id]['address_review'] = true;
            }
            if ($extractCompany !== '' && function_exists('flow_address_company') && flow_address_company((string) ($contacts[$id]['company'] ?? '')) === '') {
                $contacts[$id]['company'] = $extractCompany;
            }
            $made = $contacts[$id];
        } else {
            // E-post räcker för en ny kontakt. Utan e-post krävs namn som förut.
            // Giltig telefon räcker också: ett lead utan namn (t.ex. plattformsnamn) ska inte tappa kontakten.
            if (trim((string) $hintOut['name']) === '' && $email === '' && $phone === '') {
                $skip = 'saknar_namn_epost';

                return null;
            }
            if ((string) $hintOut['street_key'] === '' && $email === '' && $phone === '') {
                $skip = 'saknar_kanal';

                return null;
            }
            $made = flow_kontakt_blank($hintOut);
            if (!empty($hintOut['address_review'])) {
                $made['address_review'] = true;
            }
            $contacts[$made['id']] = $made;
            $reusedId = '';
            $reusedRule = '';
        }
        return $made;
    };
    $row = flow_kontakter_mutate_ids($scope, $mutator);
    // Samma mejl är samma kontakt (KOM-180): finns flera med mejlet slås just den gruppen ihop, på skrivvägen.
    if (is_array($row) && $reusedId !== '' && $email !== '' && !$testLead && function_exists('flow_kontakt_email_group_autofold')) {
        $folded = flow_kontakt_email_group_autofold($email);
        if ($folded['winner'] !== '' && in_array((string) ($row['id'] ?? ''), $folded['losers'], true)) {
            $fresh = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($folded['winner']) : null;
            if (is_array($fresh)) {
                $row = $fresh;
                $reusedId = $folded['winner'];
            }
        }
    }
    if (is_array($row) && $reusedId !== '' && $reusedRule !== '' && function_exists('flow_kontakt_dedupe_log')) {
        flow_kontakt_dedupe_log('ny', $reusedId, $reusedRule, 'återanvänd', flow_kontakt_reuse_caller());
    }
    if (is_array($row) && isset($row['id']) && ($lmDenied || (function_exists('flow_lead_lm_denied_street') && flow_lead_lm_denied_street((string) $parsed['street']))) && trim((string) ($row['postal_code'] ?? '')) === '' && function_exists('flow_kontaktort_queue_add')) {
        // Bara kort utan postnummer köas (annars finns inget att fylla). Kön fyller bara tomma fält senare (jobbet lm_lookup); utan postnummer och ort ligger kontakten kvar i granskning.
        flow_kontaktort_queue_add((string) $row['id']);
    }
    if (is_array($row) && isset($row['id']) && $deferredIn !== null && (trim((string) ($row['postal_code'] ?? '')) === '' || trim((string) ($row['city'] ?? '')) === '') && function_exists('flow_address_inkorg_defer_register')) {
        flow_address_inkorg_defer_register($deferredIn, (string) $row['id']);
    }
    if (is_array($row) && function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }
    if (!is_array($row)) {
        return flow_kontakt_skip($skip !== '' ? $skip : 'mutate_null');
    }

    return $row;
}
