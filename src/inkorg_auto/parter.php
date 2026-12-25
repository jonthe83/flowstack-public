<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, samma part: telefon, adress, kontakt, namn och återinskickade formulär.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_party_phone(string $phone): string
{
    if (function_exists('flow_reminder_phone_key')) {
        return flow_reminder_phone_key($phone);
    }
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '46') && strlen($digits) > 9) {
        $digits = substr($digits, 2);
    }
    return ltrim($digits, '0');
}

function flow_inkorg_party_address(string $address): string
{
    $address = trim($address);
    if ($address === '' || !function_exists('flow_kontakt_parse_address') || !function_exists('flow_norm_street_key')) {
        return '';
    }
    $parsed = flow_kontakt_parse_address($address);
    return flow_norm_street_key(
        (string) ($parsed['street'] ?? ''),
        (string) ($parsed['postal'] ?? ''),
        (string) ($parsed['city'] ?? '')
    );
}

/**
 * Kontakt-id:n för e-post, telefon eller adress. null om uppslaget inte gick att läsa.
 *
 * @param array<string, mixed> $cust
 * @return list<string>|null
 */
function flow_inkorg_party_contact_ids(array $cust): ?array
{
    if (!function_exists('flow_kontakter_load')) {
        return [];
    }
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    $rawPhone = (string) ($cust['phone'] ?? '');
    $phone = flow_inkorg_party_phone($rawPhone);
    $address = flow_inkorg_party_address((string) ($cust['address'] ?? ''));
    try {
        $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
        if ($sql instanceof FlowPdoContactStore) {
            // Het väg (klassning): bara kontakter som index pekar ut, aldrig hela registret.
            $contacts = $sql->partyCandidates(
                array_values(array_filter([$email, function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : ''], static fn (string $v): bool => $v !== '')),
                flow_inkorg_party_phone_forms($rawPhone, $phone),
                flow_inkorg_party_street_keys((string) ($cust['address'] ?? ''), $address)
            );
        } else {
            $contacts = flow_kontakter_load();
        }
    } catch (Throwable $e) {
        unset($e);
        return null;
    }
    if (!is_array($contacts)) {
        return [];
    }
    $ids = [];
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowEmail = function_exists('flow_kontakt_row_email') ? mb_strtolower(flow_kontakt_row_email($row)) : '';
        $rowPhone = function_exists('flow_kontakt_row_phone') ? flow_inkorg_party_phone(flow_kontakt_row_phone($row)) : '';
        $rowAddress = flow_inkorg_party_address(trim((string) ($row['street'] ?? '') . ' ' . (string) ($row['postal_code'] ?? '') . ' ' . (string) ($row['city'] ?? '')));
        $addressOk = $address !== '' && preg_match('/\|\d{5}$/', $address) === 1;
        $rowAddressOk = $rowAddress !== '' && preg_match('/\|\d{5}$/', $rowAddress) === 1;
        $rowName = trim((string) ($row['name'] ?? ''));
        if ($rowName === '' && function_exists('flow_kontakt_row_name')) {
            $rowName = flow_kontakt_row_name($row);
        }
        $addressSame = $addressOk && $rowAddressOk && $address === $rowAddress
            && flow_inkorg_party_names_agree((string) ($cust['name'] ?? ''), $rowName);
        $same = ($email !== '' && $rowEmail !== '' && $email === $rowEmail)
            || ($phone !== '' && $rowPhone !== '' && $phone === $rowPhone)
            || $addressSame;
        if ($same) {
            $ids[] = (string) $id;
        }
    }
    return $ids;
}

/**
 * Skrivformer av ett telefonnummer som kan stå i kolumnen owner_phone: normaliserad (+46…) och nyckeln med och utan prefix.
 *
 * @return list<string>
 */
function flow_inkorg_party_phone_forms(string $raw, string $key): array
{
    if ($key === '') {
        return [];
    }
    $forms = ['+46' . $key, '+460' . $key, '0' . $key, '46' . $key, $key];
    if (function_exists('flow_kontakt_phone')) {
        $forms[] = flow_kontakt_phone($raw);
    }

    return array_values(array_filter(array_unique($forms), static fn (string $v): bool => $v !== ''));
}

/**
 * Gatunycklar i kolumnen street_key som kan höra till samma adress som $address (flow_inkorg_party_address).
 *
 * @return list<string>
 */
function flow_inkorg_party_street_keys(string $rawAddress, string $partyAddress): array
{
    if ($partyAddress === '' || !function_exists('flow_kontakt_parse_address')) {
        return [];
    }
    $keys = [(string) strstr($partyAddress . '|', '|', true)];
    $parsed = flow_kontakt_parse_address($rawAddress);
    $keys[] = (string) ($parsed['street_key'] ?? '');
    if (function_exists('flow_kontakt_street_key')) {
        $keys[] = flow_kontakt_street_key((string) ($parsed['street'] ?? ''));
    }

    return array_values(array_filter(array_unique($keys), static fn (string $v): bool => $v !== ''));
}

function flow_inkorg_party_name_key(string $name): string
{
    $name = mb_strtolower(trim($name));
    $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;
    return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
}

/** Samma person, eller ett namn som saknas. Olika namn räknas inte som samma kund. */
function flow_inkorg_party_names_agree(string $a, string $b): bool
{
    $a = flow_inkorg_party_name_key($a);
    $b = flow_inkorg_party_name_key($b);
    if ($a === '' || $b === '') {
        return true;
    }
    return $a === $b || str_contains($a, $b) || str_contains($b, $a);
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $cust
 * @param list<string> $contactIds
 */
function flow_inkorg_same_party(array $thread, array $cust, array $contactIds): bool
{
    $threadContact = trim((string) ($thread['contact_id'] ?? ''));
    if ($threadContact !== '' && in_array($threadContact, $contactIds, true)) {
        return true;
    }
    $msg = (array) ($thread['first'] ?? []);
    $old = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $stored = (array) ($thread['lead_customer'] ?? []);
    $emails = array_filter([
        mb_strtolower(trim((string) ($cust['email'] ?? ''))),
    ]);
    $wantEmail = $emails[0] ?? '';
    foreach ([$old, $stored] as $row) {
        $one = mb_strtolower(trim((string) ($row['email'] ?? '')));
        if ($wantEmail !== '' && $one !== '' && $one === $wantEmail) {
            return true;
        }
    }
    $wantName = (string) ($cust['name'] ?? '');
    $names = array_filter([
        (string) ($old['name'] ?? ''),
        (string) ($stored['name'] ?? ''),
        (string) ($msg['from_name'] ?? ''),
    ], static fn(string $name): bool => trim($name) !== '');
    $namesAgree = $names === [];
    foreach ($names as $name) {
        if (flow_inkorg_party_names_agree($wantName, $name)) {
            $namesAgree = true;
            break;
        }
    }
    if (!$namesAgree) {
        return false;
    }
    $wantPhone = flow_inkorg_party_phone((string) ($cust['phone'] ?? ''));
    if ($wantPhone !== '') {
        foreach ([$old, $stored] as $row) {
            if (flow_inkorg_party_phone((string) ($row['phone'] ?? '')) === $wantPhone) {
                return true;
            }
        }
    }
    $wantAddress = flow_inkorg_party_address((string) ($cust['address'] ?? ''));
    if ($wantAddress !== '') {
        foreach ([$old, $stored] as $row) {
            $one = flow_inkorg_party_address((string) ($row['address'] ?? ''));
            if ($one !== '' && $one === $wantAddress) {
                return true;
            }
        }
    }
    return false;
}

/** @param array<string, mixed> $mark */
function flow_inkorg_quote_within_days(array $mark, int $days): bool
{
    if ($mark === []) {
        return false;
    }
    $raw = trim((string) ($mark['date'] ?? ''));
    if ($raw === '') {
        $raw = trim((string) ($mark['at'] ?? ''));
    }
    if ($raw === '') {
        return true;
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return true;
    }
    return $ts >= time() - ($days * 86400);
}

/**
 * Nytt lead: samma kund och produkt har redan en offert inom 90 dagar.
 * Öppen påminnelse länkas och ärendet stängs. Utan påminnelse hålls offerten.
 * null = ingen träff, skicka som vanligt.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $cust
 * @return array<string, mixed>|null
 */
function flow_inkorg_resubmitted_form(array $thread, array $msg, array $cust, string $offer, bool $dry, int $ignoreReminderId = 0): ?array
{
    if (!in_array($offer, ['laddbox', 'batteri', 'sol'], true)) {
        return null;
    }
    if (function_exists('flow_inkorg_thread_company') && flow_inkorg_thread_company($thread) !== 'hq') {
        return null;
    }
    $contactIds = flow_inkorg_party_contact_ids($cust);
    if ($contactIds === null) {
        return ['action' => 'hold', 'why' => 'kunduppslaget gick inte att läsa'];
    }
    $tid = (string) ($thread['id'] ?? '');
    $hits = [];
    foreach (flow_inkorg_threads() as $other) {
        if (!is_array($other) || (string) ($other['id'] ?? '') === $tid || !empty($other['deleted'])) {
            continue;
        }
        $mark = (array) ($other['quote_sent'] ?? []);
        if ($mark === []) {
            continue;
        }
        $oldOffer = flow_lead_infer_offer((array) ($other['first'] ?? []), (array) ($other['tags'] ?? []));
        $oldFamily = flow_offer_product_family($oldOffer);
        $wantFamily = flow_offer_product_family($offer);
        $sameOffer = ($oldFamily !== '' && $oldFamily === $wantFamily) || $oldOffer === $offer;
        if (!$sameOffer || !flow_inkorg_quote_within_days($mark, 90)) {
            continue;
        }
        if (!flow_inkorg_same_party($other, $cust, $contactIds)) {
            continue;
        }
        $hits[] = $other;
    }
    if ($hits === []) {
        return null;
    }
    $wantPhone = flow_inkorg_party_phone((string) ($cust['phone'] ?? ''));
    $wantEmail = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    $open = null;
    $rows = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), false);
    foreach ($rows as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1 || !empty($rem['completed_at'])) {
            continue;
        }
        if ((int) $rem['id'] === $ignoreReminderId) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($rem)) {
            continue;
        }
        $remOffer = flow_inkorg_reminder_offer($rem);
        $remFamily = flow_offer_product_family($remOffer);
        $wantFamily = flow_offer_product_family($offer);
        if (!(($remFamily !== '' && $remFamily === $wantFamily) || $remOffer === $offer)) {
            continue;
        }
        $remContact = trim((string) ($rem['contact_id'] ?? ''));
        $remEmail = mb_strtolower(trim((string) ($rem['email'] ?? '')));
        $remPhone = flow_inkorg_party_phone((string) ($rem['phone'] ?? ''));
        $remName = (string) ($rem['customer_name'] ?? '');
        $byContact = $remContact !== '' && in_array($remContact, $contactIds, true);
        $byEmail = $wantEmail !== '' && $remEmail !== '' && $wantEmail === $remEmail;
        $byPhone = $wantPhone !== '' && $remPhone !== '' && $wantPhone === $remPhone
            && flow_inkorg_party_names_agree((string) ($cust['name'] ?? ''), $remName);
        $byHit = false;
        foreach ($hits as $hit) {
            if (flow_inkorg_reminder_links_thread($rem, (string) ($hit['id'] ?? ''))) {
                $byHit = true;
                break;
            }
        }
        $rank = 0;
        if ($byPhone) {
            $rank = 1;
        }
        if ($byContact) {
            $rank = 2;
        }
        if ($byEmail) {
            $rank = 3;
        }
        if ($byHit) {
            $rank = 4;
        }
        if ($rank === 0) {
            continue;
        }
        $openRank = (int) ($open['_rank'] ?? 0);
        if ($open === null || $rank > $openRank || ($rank === $openRank && (int) $rem['id'] < (int) $open['id'])) {
            $rem['_rank'] = $rank;
            $open = $rem;
        }
    }
    if ($open === null) {
        return ['action' => 'hold', 'why' => 'offert skickad de senaste 90 dagarna utan öppen påminnelse'];
    }
    if ($dry) {
        return ['action' => 'hold', 'why' => 'offert finns redan för samma produkt och en påminnelse är öppen'];
    }
    $rawWhen = (string) (($msg['date'] ?? '') ?: ($msg['received_at'] ?? ''));
    $ts = strtotime($rawWhen);
    $day = $ts !== false ? date('Y-m-d', $ts) : date('Y-m-d');
    flow_lead_reminder_append($open, $tid, 'nytt formulär ' . $day);
    try {
        flow_inkorg_mark_hook_closed($tid, 'resubmit');
    } catch (FlowInkorgWriteException $e) {
        unset($e);
        return ['action' => 'hold', 'why' => 'skrivskyddad'];
    }
    return [
        'action' => 'closed',
        'why' => 'nytt formulär kopplat till befintlig påminnelse',
        'reminder' => (int) $open['id'],
        'sent' => 0,
    ];
}
