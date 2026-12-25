<?php

declare(strict_types=1);

/**
 * Listans cache, initialer, platser och förhandsvisning.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param array<string, mixed> $payload
 */
function flow_inkorg_fast_swr_write(string $key, array $payload): void
{
    if (!isset($GLOBALS['_FLOW_INKORG_SWR']) || !is_array($GLOBALS['_FLOW_INKORG_SWR'])) {
        $GLOBALS['_FLOW_INKORG_SWR'] = [];
    }
    $GLOBALS['_FLOW_INKORG_SWR'][$key] = $payload;
}

function flow_inkorg_fast_swr_read(string $key, string $fp): ?array
{
    $saved = $GLOBALS['_FLOW_INKORG_SWR'][$key] ?? null;
    if (!is_array($saved) || (string) ($saved['fp'] ?? '') !== $fp) {
        return null;
    }
    $age = time() - (int) ($saved['at'] ?? 0);
    if ($age < 0 || $age > FLOW_INKORG_FAST_STALE) {
        return null;
    }
    $saved['_stale'] = $age > FLOW_INKORG_FAST_FRESH ? 1 : 0;

    return $saved;
}

/** Gata och ort som redan ligger på raden. Tomma strängar fylls senare från kontakten. */
function flow_inkorg_fast_place_from_row(array $t): array
{
    $street = trim((string) ($t['list_street'] ?? ''));
    if ($street === '') {
        $street = trim((string) ($t['customer_address'] ?? ''));
    }
    $city = trim((string) ($t['list_city'] ?? ''));
    if ($city === '') {
        $city = trim((string) ($t['customer_city'] ?? $t['ort'] ?? ''));
    }

    return [$street, $city];
}

/** @param array<string, mixed> $contact */
function flow_inkorg_fast_place_from_contact(array $contact): array
{
    if (function_exists('flow_contacts_inbox_contact_is_internal') && flow_contacts_inbox_contact_is_internal($contact)) {
        return ['', ''];
    }
    if (function_exists('flow_contacts_sole_view_from_contact')) {
        $view = flow_contacts_sole_view_from_contact($contact);

        return [trim((string) ($view['street'] ?? '')), trim((string) ($view['city'] ?? ''))];
    }

    return [trim((string) ($contact['street'] ?? '')), trim((string) ($contact['city'] ?? ''))];
}

function flow_inkorg_fast_place_line(string $street, string $city): string
{
    $street = trim($street);
    $city = trim($city);
    if ($street !== '' && $city !== '') {
        $hay = mb_strtolower($street);
        $tail = mb_strtolower($city);
        if (!str_ends_with($hay, $tail) && !str_contains($hay, ', ' . $tail)) {
            return $street . ', ' . $city;
        }
    }

    return $street !== '' ? $street : $city;
}

function flow_inkorg_fast_list_email(array $t): string
{
    $email = strtolower(trim((string) ($t['customer_email'] ?? '')));
    if ($email === '' && is_array($t['lead_customer'] ?? null)) {
        $email = strtolower(trim((string) ($t['lead_customer']['email'] ?? '')));
    }
    if ($email === '' && is_array($t['last'] ?? null)) {
        $email = strtolower(trim((string) ($t['last']['from'] ?? '')));
    }
    if ($email === '' && is_array($t['first'] ?? null)) {
        $email = strtolower(trim((string) ($t['first']['from'] ?? '')));
    }
    if (!str_contains($email, '@')) {
        return '';
    }
    if (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($email)) {
        return '';
    }

    return $email;
}

function flow_inkorg_fast_list_preview(array $t): string
{
    $text = trim((string) ($t['list_snippet'] ?? ''));
    if ($text === '') {
        $text = trim((string) ($t['snippet'] ?? ''));
    }
    if ($text === '') {
        return '';
    }
    if (function_exists('flow_inkorg_clean_for_level')) {
        $from = '';
        $last = is_array($t['last'] ?? null) ? $t['last'] : [];
        $from = (string) ($last['from'] ?? '');
        if ($from === '' && is_array($t['first'] ?? null)) {
            $from = (string) ($t['first']['from'] ?? '');
        }
        $text = flow_inkorg_clean_for_level($text, 'hård', $from);
        $text = flow_inkorg_snippet($text, 160);
    }

    return trim($text);
}

/**
 * Adress och ort för raderna på den här sidan. En kontaktfråga, inte en per rad.
 * Med kontakten som källa läser en rad med contact_id gata och ort från den kontakten.
 * En rad utan contact_id behåller sina egna fält. Utan flaggan fylls bara tomma fält.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function flow_inkorg_fast_list_places(array $rows): array
{
    $sole = function_exists('flow_contacts_sole') && flow_contacts_sole();
    $strict = $sole && function_exists('flow_contacts_strict') && flow_contacts_strict();
    $need = [];
    foreach ($rows as $i => $t) {
        if (!is_array($t)) {
            continue;
        }
        [$street, $city] = flow_inkorg_fast_place_from_row($t);
        $rows[$i]['_list_street'] = $street;
        $rows[$i]['_list_city'] = $city;
        $cid = trim((string) ($t['contact_id'] ?? ''));
        if ($sole) {
            if ($cid !== '') {
                $need[$i] = true;
            }
        } elseif ($street === '' || $city === '') {
            $need[$i] = true;
        }
    }
    if ($need === []) {
        return $rows;
    }
    $ids = [];
    $emails = [];
    $threadIds = [];
    foreach (array_keys($need) as $i) {
        $t = $rows[$i];
        $cid = trim((string) ($t['contact_id'] ?? ''));
        if ($cid !== '') {
            $ids[$cid] = $cid;
        } else {
            $tid = trim((string) ($t['id'] ?? ''));
            if ($tid !== '') {
                $threadIds[$tid] = $tid;
            }
        }
        $email = flow_inkorg_fast_list_email($t);
        if ($email !== '') {
            $emails[$email] = $email;
        }
    }
    $byThread = [];
    if ($threadIds !== [] && function_exists('flow_contacts_inbox_reminder_contacts')) {
        $byThread = flow_contacts_inbox_reminder_contacts(array_keys($threadIds));
        foreach ($byThread as $cid) {
            $cid = trim((string) $cid);
            if ($cid !== '') {
                $ids[$cid] = $cid;
            }
        }
    }
    $byId = ($ids !== [] && function_exists('flow_contacts_sole_load_ids'))
        ? flow_contacts_sole_load_ids(array_values($ids))
        : [];
    $byEmail = ($emails !== [] && function_exists('flow_contacts_inbox_by_email'))
        ? flow_contacts_inbox_by_email(array_values($emails))
        : [];
    foreach (array_keys($need) as $i) {
        $t = $rows[$i];
        $cid = trim((string) ($t['contact_id'] ?? ''));
        if ($cid === '') {
            $cid = trim((string) ($byThread[(string) ($t['id'] ?? '')] ?? ''));
        }
        $contact = ($cid !== '' && isset($byId[$cid]) && is_array($byId[$cid])) ? $byId[$cid] : null;
        if (!is_array($contact)) {
            $email = flow_inkorg_fast_list_email($t);
            $contact = ($email !== '' && isset($byEmail[$email]) && is_array($byEmail[$email])) ? $byEmail[$email] : null;
        }
        if (!is_array($contact)) {
            continue;
        }
        [$street, $city] = flow_inkorg_fast_place_from_contact($contact);
        if ($sole) {
            $ownId = trim((string) ($t['contact_id'] ?? ''));
            if ($ownId === '' || !isset($byId[$ownId]) || !is_array($byId[$ownId])) {
                continue;
            }
            $contact = $byId[$ownId];
            [$street, $city] = flow_inkorg_fast_place_from_contact($contact);
            $fmt = function_exists('flow_contacts_sole_view_from_contact')
                ? (string) (flow_contacts_sole_view_from_contact($contact)['postal_fmt'] ?? '')
                : trim((string) ($contact['postal_code'] ?? ''));
            // Färdig listadress (list_street/list_city) är redan radens plats.
            // Kundkopian (customer_address) byts mot kontakten. Strict byter även en färdig listadress.
            $ownStreet = trim((string) ($t['list_street'] ?? ''));
            $ownCity = trim((string) ($t['list_city'] ?? ''));
            if (($street !== '' || $strict) && ($strict || $ownStreet === '')) {
                $rows[$i]['_list_street'] = $street;
            }
            if (($city !== '' || $strict) && ($strict || $ownCity === '')) {
                $rows[$i]['_list_city'] = $city;
                $rows[$i]['ort'] = $city;
            }
            if ($fmt !== '' || $strict) {
                $rows[$i]['postnr'] = $fmt;
            }
            continue;
        }
        if ((string) $rows[$i]['_list_street'] === '' && $street !== '') {
            $rows[$i]['_list_street'] = $street;
        }
        if ((string) $rows[$i]['_list_city'] === '' && $city !== '') {
            $rows[$i]['_list_city'] = $city;
        }
    }

    return $rows;
}
