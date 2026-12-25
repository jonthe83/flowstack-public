<?php

declare(strict_types=1);

/**
 * Sökning av befintlig kontakt: e-post, adress, kanal och namn.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Träff på normaliserat mejl, före gata. Samma mejl är samma kontakt (KOM-180): adress och namn
 * hindrar inte, hushåll slås ihop. Undantag (formulärtjänst, noreply, egen domän, personal, fler än fem,
 * gemensam företagsadress) behåller de gamla spärrarna (namn och kanal-adress) och loggas som info.
 * Finns flera kontakter med mejlet väljs den vars namn stämmer, annars den första.
 * Själva hopslagningen av gruppen görs på skrivvägen (flow_kontakt_email_group_autofold), aldrig här.
 *
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_kontakt_find_by_email(array $contacts, string $email, string $streetKey, string $postal, string $city, string $name, bool $emailDespiteAddress): ?string
{
    $email = flow_kontakt_email($email);
    if ($email === '' || flow_kontakt_address_blocked($email)) {
        return null;
    }
    $candidate = ['id' => 'ny', 'street' => '', 'street_key' => $streetKey, 'postal_code' => $postal, 'city' => $city, 'owners' => [['name' => $name]]];
    $holders = [];
    foreach ($contacts as $id => $row) {
        if (is_array($row) && in_array($email, flow_kontakt_row_email_keys($row), true)) {
            $holders[(string) $id] = $row;
        }
    }
    if ($holders === []) {
        return null;
    }
    $strict = false;
    if (!$emailDespiteAddress && function_exists('flow_kontakt_same_email_group_block')) {
        $reason = flow_kontakt_same_email_group_block(array_merge([$candidate], array_values($holders)), $email);
        if ($reason !== '') {
            $strict = true;
            if (function_exists('flow_kontakt_merge_exception_log')) {
                flow_kontakt_merge_exception_log(array_merge(['ny'], array_keys($holders)), $reason);
            }
        }
    } elseif (!$emailDespiteAddress) {
        $strict = true;
    }
    $hits = [];
    foreach ($holders as $id => $row) {
        if ($strict) {
            if (!flow_kontakt_row_channel_ok($row, $name)) {
                continue;
            }
            if (function_exists('flow_kontakt_channel_address_block') && flow_kontakt_channel_address_block($candidate, $row, 'email') !== '') {
                continue;
            }
        }
        $hits[] = (string) $id;
    }
    if ($hits === []) {
        return null;
    }
    if (count($hits) > 1 && trim($name) !== '') {
        foreach ($hits as $id) {
            if (flow_kontakt_party_names_agree($name, flow_kontakt_row_name($contacts[$id]))) {
                return $id;
            }
        }
    }
    return $hits[0];
}

/**
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_kontakt_find(array $contacts, string $streetKey, string $postal, string $email, string $phone, bool $allowStreet = true, string $name = '', string $city = '', bool $requirePostal = false, bool $emailDespiteAddress = false): ?string
{
    if (!$requirePostal && !empty($GLOBALS['_FLOW_LEAD_REQUIRE_POSTAL'])) {
        $requirePostal = true;
    }
    // Mejl är nyckeln och prövas först. Gatan avgör aldrig ensam (Ekholm-fallet).
    $email = flow_kontakt_email($email);
    $byEmail = flow_kontakt_find_by_email($contacts, $email, $streetKey, $postal, $city, $name, $emailDespiteAddress);
    if ($byEmail !== null) {
        return $byEmail;
    }
    if ($allowStreet && $streetKey !== '') {
        $hits = [];
        foreach ($contacts as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $haveKey = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
            if (!flow_kontakt_street_keys_equal($haveKey, $streetKey)) {
                continue;
            }
            $havePostal = (string) ($row['postal_code'] ?? '');
            $haveCity = (string) ($row['city'] ?? '');
            $wantPostal = flow_kontakt_postal($postal);
            $havePostalNorm = flow_kontakt_postal($havePostal);
            if ($requirePostal) {
                if ($wantPostal === '' || $havePostalNorm === '' || $wantPostal !== $havePostalNorm) {
                    continue;
                }
            } else {
                if ($wantPostal !== '' && $havePostalNorm !== '' && $wantPostal !== $havePostalNorm) {
                    if (function_exists('flow_kontakt_merge_skip_log')) {
                        flow_kontakt_merge_skip_log('address', 'ny', (string) $id, 'olika adress');
                    }
                    continue;
                }
                if (!flow_kontakt_place_confirmed($postal, $city, $havePostal, $haveCity)) {
                    continue;
                }
            }
            if (flow_kontakt_address_reuse_conflict($row, $name, $email, $phone)) {
                if (function_exists('flow_kontakt_merge_skip_log')) {
                    flow_kontakt_merge_skip_log('address', 'ny', (string) $id, 'annan person');
                }
                continue;
            }
            $hits[] = (string) $id;
        }
        if ($hits !== []) {
            if ($postal !== '') {
                foreach ($hits as $id) {
                    if ((string) ($contacts[$id]['postal_code'] ?? '') === $postal) {
                        return $id;
                    }
                }
            }
            if (count($hits) === 1) {
                return $hits[0];
            }
            // Flera adresser: fortsätt med e-post och telefon. Samma mejl ska återanvändas
            // även när gatan också finns på en annan kontakt.
        }
    }
    $channelCandidate = [
        'id' => 'ny',
        'street' => '',
        'street_key' => $streetKey,
        'postal_code' => $postal,
        'city' => $city,
    ];
    if ($email !== '' && !flow_kontakt_address_blocked($email)) {
        foreach ($contacts as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowEmail = flow_kontakt_row_email($row);
            if ($rowEmail === '' || flow_kontakt_address_blocked($rowEmail) || $rowEmail !== $email) {
                continue;
            }
            if (!$emailDespiteAddress && !flow_kontakt_row_channel_ok($row, $name)) {
                continue;
            }
            if (!$emailDespiteAddress && function_exists('flow_kontakt_channel_address_block')) {
                $block = flow_kontakt_channel_address_block($channelCandidate, $row, 'email');
                if ($block !== '') {
                    flow_kontakt_merge_skip_log('email', 'ny', (string) $id, $block);
                    continue;
                }
            }
            return (string) $id;
        }
    }
    $wantPhone = flow_kontakt_phone($phone);
    if ($wantPhone !== '' && !flow_kontakt_phone_blocked($wantPhone)) {
        foreach ($contacts as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowPhone = flow_kontakt_row_phone($row);
            if ($rowPhone === '' || flow_kontakt_phone_blocked($rowPhone) || $rowPhone !== $wantPhone || !flow_kontakt_row_channel_ok($row, $name) || !flow_kontakt_party_names_agree($name, flow_kontakt_row_name($row))) {
                continue;
            }
            if (function_exists('flow_kontakt_channel_address_block')) {
                $block = flow_kontakt_channel_address_block($channelCandidate, $row, 'phone');
                if ($block !== '') {
                    flow_kontakt_merge_skip_log('phone', 'ny', (string) $id, $block);
                    continue;
                }
            }
            $rowEmail = flow_kontakt_row_email($row);
            if (flow_kontakt_phone_reuse_name_block($email, $rowEmail, $name, flow_kontakt_row_name($row))) {
                continue;
            }
            return (string) $id;
        }
    }
    return null;
}

/**
 * Bara adressen stämmer: en annan person på samma adress blir inte samma kontakt.
 * Konflikt när kontakten har en annan e-post, eller ett namn som inte stämmer med namnet in.
 * Samma e-post eller telefon är ingen konflikt.
 *
 * @param array<string, mixed> $row
 */
function flow_kontakt_address_reuse_conflict(array $row, string $name, string $email, string $phone): bool
{
    $email = flow_kontakt_email($email);
    $emails = function_exists('flow_kontakt_row_emails') ? flow_kontakt_row_emails($row) : [];
    $one = flow_kontakt_row_email($row);
    if ($one !== '' && !in_array($one, $emails, true)) {
        $emails[] = $one;
    }
    $emails = array_values(array_filter($emails, static fn($e): bool => is_string($e) && $e !== '' && !flow_kontakt_address_blocked($e)));
    if ($email !== '' && in_array($email, $emails, true)) {
        return false;
    }
    $wantPhone = flow_kontakt_phone($phone);
    if ($wantPhone !== '' && !flow_kontakt_phone_blocked($wantPhone) && flow_kontakt_row_phone($row) === $wantPhone) {
        return false;
    }
    if ($email !== '' && !flow_kontakt_address_blocked($email) && $emails !== []) {
        return true;
    }
    $name = trim($name);
    if ($name === '' || flow_kontakt_name_is_garbage($name) || flow_kontakt_name_is_email($name)) {
        // Inget mejl, ingen telefon och inget namn som stämmer: bara adressen. Det räcker inte.
        return true;
    }
    $names = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        $n = is_array($owner) ? trim((string) ($owner['name'] ?? '')) : '';
        if ($n !== '' && !flow_kontakt_name_is_garbage($n) && !flow_kontakt_name_is_email($n)) {
            $names[] = $n;
        }
    }
    $rowName = flow_kontakt_row_name($row);
    if ($rowName !== '' && !flow_kontakt_name_is_garbage($rowName) && !flow_kontakt_name_is_email($rowName)) {
        $names[] = $rowName;
    }
    if ($names === []) {
        return true;
    }
    foreach ($names as $n) {
        if (flow_kontakt_party_names_agree($name, $n)) {
            return false;
        }
    }

    return true;
}

/**
 * Samma telefon med olika e-post återanvänds när adressen saknas, om båda namnen är personer.
 * Platshållaren Kund och en e-postadress som namn räknas inte.
 */
function flow_kontakt_phone_reuse_name_block(string $email, string $rowEmail, string $name, string $rowName): bool
{
    if ($email === '' || $rowEmail === '' || $email === $rowEmail) {
        return false;
    }
    if (flow_kontakt_name_is_garbage($name) || flow_kontakt_name_is_garbage($rowName)) {
        return true;
    }

    return flow_kontakt_name_is_email($name) || flow_kontakt_name_is_email($rowName);
}

/**
 * Okänd ort. Samma gata och nummer återanvänds bara när e-post eller telefon stämmer.
 * Annars blir det en egen kontakt, som link_audit listar.
 *
 * @param array<string, array<string, mixed>> $contacts
 */
function flow_kontakt_find_same_street_channel(array $contacts, string $streetKey, string $email, string $phone, string $postal = '', string $street = ''): ?string
{
    $streetKey = trim($streetKey);
    $postal = flow_kontakt_postal($postal);
    $email = flow_kontakt_email($email);
    if ($email === '' || flow_kontakt_address_blocked($email)) {
        $email = '';
    }
    $phone = flow_kontakt_phone($phone);
    if ($phone === '' || flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    if ($streetKey === '' || ($email === '' && $phone === '')) {
        return null;
    }
    $ranked = [];
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $have = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        if (!flow_kontakt_street_keys_equal($have, $streetKey)) {
            continue;
        }
        $rowEmail = flow_kontakt_row_email($row);
        $rowPhone = flow_kontakt_row_phone($row);
        $emailHit = $email !== '' && $rowEmail !== '' && $rowEmail === $email;
        $phoneHit = $phone !== '' && $rowPhone !== '' && $rowPhone === $phone;
        if (!$emailHit && !$phoneHit) {
            continue;
        }
        if (function_exists('flow_kontakt_channel_address_block')) {
            $candidate = [
                'id' => 'ny',
                'street' => $street,
                'street_key' => $streetKey,
                'postal_code' => $postal,
            ];
            $block = flow_kontakt_channel_address_block($candidate, $row, $emailHit ? 'email' : 'phone');
            if ($block !== '') {
                flow_kontakt_merge_skip_log($emailHit ? 'email' : 'phone', 'ny', (string) $id, $block);
                continue;
            }
        }
        $ranked[] = [
            'id' => (string) $id,
            'rank' => ($emailHit ? 2 : 0) + ($phoneHit ? 1 : 0),
        ];
    }
    if ($ranked === []) {
        return null;
    }
    usort($ranked, static function (array $left, array $right): int {
        if ($left['rank'] !== $right['rank']) {
            return $right['rank'] <=> $left['rank'];
        }
        return strcmp((string) $left['id'], (string) $right['id']);
    });
    return (string) $ranked[0]['id'];
}

/**
 * Namn utan gata, e-post och telefon. Träffar bara kontakter som fanns före körningen
 * och som själva saknar gata och kanal, så två nya namn inte slås ihop i samma körning.
 *
 * @param array<string, array<string, mixed>> $contacts
 * @param array<string, true> $priorIds
 * @return list<string>
 */
function flow_kontakt_bare_name_hits(array $contacts, array $priorIds, string $name, string $streetKey, string $email, string $phone): array
{
    if ($streetKey !== '' || $email !== '' || $phone !== '') {
        return [];
    }
    $want = flow_kontakt_name_tokens($name);
    if ($want === []) {
        return [];
    }
    $hits = [];
    foreach ($contacts as $id => $row) {
        $id = (string) $id;
        if (!isset($priorIds[$id]) || !is_array($row)) {
            continue;
        }
        if (trim((string) ($row['street_key'] ?? '')) !== '') {
            continue;
        }
        if (flow_kontakt_row_email($row) !== '' || flow_kontakt_row_phone($row) !== '') {
            continue;
        }
        $ownerName = '';
        foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $candidate = trim((string) ($owner['name'] ?? ''));
            if ($candidate === '') {
                continue;
            }
            if ($ownerName === '' || !empty($owner['contact'])) {
                $ownerName = $candidate;
            }
        }
        if ($ownerName !== '' && flow_kontakt_name_tokens($ownerName) === $want) {
            $hits[] = $id;
        }
    }
    return $hits;
}

/**
 * Samma person, eller ett namn som saknas. Olika namn är inte samma kund.
 * Samma regel som flow_inkorg_party_names_agree: ett namn får rymmas i det andra.
 */
function flow_kontakt_party_names_agree(string $a, string $b): bool
{
    if (function_exists('flow_inkorg_party_names_agree')) {
        return flow_inkorg_party_names_agree($a, $b);
    }
    $norm = static function (string $name): string {
        $name = mb_strtolower(trim($name));
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;

        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    };
    $a = $norm($a);
    $b = $norm($b);
    if ($a === '' || $b === '') {
        return true;
    }

    return $a === $b || str_contains($a, $b) || str_contains($b, $a);
}

/** Testleadsdomänen (test_lead_address) är kundens adress på ett testlead. Övriga spärrade domäner är det inte. */
function flow_kontakt_test_email_kept(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    $dom = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));

    $local = (string) strstr($email, '@', true);

    return flow_test_lead_domain_match($dom) && str_starts_with($local, flow_test_lead_local() . '+');
}

/** <lokal>+…@<testleadsdomän>. <lokal>@ utan plus är den egna inkorgen. */
function flow_kontakt_known_test_address(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    $local = (string) strstr($email, '@', true);
    $dom = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    if (!flow_test_lead_domain_match($dom)) {
        return false;
    }

    return str_starts_with($local, flow_test_lead_local() . '+') && strlen($local) > strlen(flow_test_lead_local()) + 1;
}
