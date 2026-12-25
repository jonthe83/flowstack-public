<?php

declare(strict_types=1);

/**
 * Adresser, indata vid skapande, produktetiketter och kontaktögonblick.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_reminders_url(array $extra = []): string
{
    $cacheKey = json_encode([
        $extra,
        $GLOBALS['_FLOW_REMINDER_WHO_FOR_URL'] ?? null,
        (string) ($_GET['v'] ?? ''),
        (string) ($_GET['tag'] ?? ''),
        (string) ($_GET['q'] ?? ''),
        (string) ($_GET['co'] ?? ''),
        (string) ($_GET['open'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);
    if (is_string($cacheKey)) {
        $hit = $GLOBALS['_FLOW_REM_URL'][$cacheKey] ?? null;
        if (is_string($hit)) {
            return $hit;
        }
    }
    $q = [
        'p' => 'reminders',
        'v' => array_key_exists('v', $extra) ? (string) $extra['v'] : flow_reminder_view(),
    ];
    if ($q['v'] === '') {
        $q['v'] = flow_reminder_view();
    }
    if (array_key_exists('tag', $extra)) {
        $rawTag = $extra['tag'];
        if (is_array($rawTag)) {
            $q['tag'] = flow_reminder_tag_query($rawTag);
        } else {
            $rawTag = trim((string) ($rawTag ?? ''));
            if (flow_reminder_tag_is_all($rawTag)) {
                $q['tag'] = 'all';
            } elseif ($rawTag === '' || flow_reminder_tag_is_none($rawTag)) {
                $q['tag'] = 'none';
            } else {
                $q['tag'] = flow_normalize_tag($rawTag) ?? 'none';
            }
        }
    } else {
        $q['tag'] = flow_reminder_tag_query();
    }
    $search = array_key_exists('q', $extra) ? $extra['q'] : ($_GET['q'] ?? '');
    $search = trim((string) ($search ?? ''));
    if ($search !== '') {
        $q['q'] = $search;
    }
    $open = array_key_exists('open', $extra) ? $extra['open'] : flow_reminder_open_id();
    $open = (int) ($open ?? 0);
    if ($open > 0) {
        $q['open'] = $open;
    }
    $whoFromExtra = array_key_exists('who', $extra);
    if ($whoFromExtra) {
        $who = $extra['who'];
    } elseif (array_key_exists('_FLOW_REMINDER_WHO_FOR_URL', $GLOBALS)) {
        $who = $GLOBALS['_FLOW_REMINDER_WHO_FOR_URL'];
    } else {
        $who = flow_reminder_who_filter();
    }
    $company = array_key_exists('co', $extra) ? $extra['co'] : flow_selected_company();
    unset($extra['v'], $extra['tag'], $extra['q'], $extra['open'], $extra['who'], $extra['co']);
    if (is_string($who) && flow_reminder_who_is_all($who)) {
        $q['who'] = 'all';
    } elseif (is_string($who) && $who !== '') {
        $q['who'] = $who;
    } elseif (!$whoFromExtra && flow_reminder_who_all_requested()) {
        $q['who'] = 'all';
    }
    $q['co'] = flow_normalize_company($company) ?? flow_selected_company();
    if (isset($q['who'])) {
        // Stämpel: ett val i adressen gäller bara medan man arbetar (se flow_who_url_fresh).
        $q['ws'] = (string) time();
    }
    foreach ($extra as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $q[$key] = $value;
    }
    $url = flow_url('index.php?' . http_build_query($q));
    if (is_string($cacheKey)) {
        if (!isset($GLOBALS['_FLOW_REM_URL']) || !is_array($GLOBALS['_FLOW_REM_URL'])) {
            $GLOBALS['_FLOW_REM_URL'] = [];
        }
        $GLOBALS['_FLOW_REM_URL'][$cacheKey] = $url;
    }

    return $url;
}

function flow_reminder_details_from_input(array $input): array
{
    $company = flow_normalize_company($input['company'] ?? $input['co'] ?? null) ?? flow_selected_company();
    $loose = static function (mixed $raw, string $office): array {
        $names = flow_parse_assignees($raw, null);
        if ($names === []) {
            $names = flow_parse_assignees($raw, $office);
        }

        return $names;
    };
    $names = [];
    if (array_key_exists('assignees', $input) || array_key_exists('assignee', $input)) {
        $names = $loose(flow_assignees_from_input($input), $company);
    }
    $who = trim((string) ($input['who'] ?? ''));
    if ($who !== '') {
        foreach ($loose($who, $company) as $name) {
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
    }
    if (!function_exists('flow_company_for_assignee_names')) {
        $realign = dirname(__DIR__) . '/company_realign.php';
        if (is_file($realign)) {
            require_once $realign;
        }
    }
    if ($names !== [] && function_exists('flow_company_for_assignee_names')) {
        $follow = flow_company_for_assignee_names($names);
        if ($follow !== null) {
            $company = $follow;
            $names = flow_parse_assignees($names, $company);
        }
    }
    $person = $who !== '' ? flow_person_by_name($who, $company) : null;
    if ($person === null && count($names) === 1) {
        $person = flow_person_by_name($names[0], $company);
    }
    $customerName = flow_text_or_null($input['customer'] ?? $input['customer_name'] ?? null);
    $email = flow_text_or_null($input['email'] ?? null);
    $phone = flow_normalize_reminder_phone($input['phone'] ?? null);
    $address = flow_text_or_null($input['address'] ?? null);
    // Ett namn sist i adressen («Gata 4, Ort, Sara Exempel») är kundnamnet när det fältet är tomt.
    if ($address !== null && $customerName === null && function_exists('flow_name_address_split_trailing_name')) {
        $split = flow_name_address_split_trailing_name($address);
        if ($split['name'] !== '') {
            $customerName = $split['name'];
            $address = $split['rest'];
        }
    }
    $storeCopy = !function_exists('flow_contacts_copies_hold')
        || !flow_contacts_copies_hold()
        || trim((string) ($input['contact_id'] ?? '')) === '';
    return [
        'customer_name' => $storeCopy ? $customerName : null,
        'email' => $storeCopy ? $email : null,
        'phone' => $storeCopy ? $phone : null,
        'address' => $storeCopy ? $address : null,
        'link_customer_name' => $customerName,
        'link_email' => $email,
        'link_phone' => $phone,
        'link_address' => $address,
        'note' => flow_text_or_null($input['notes'] ?? $input['note'] ?? null),
        'assignees' => $names,
        'company' => $company,
        'person' => $person['id'] ?? null,
        'tags' => flow_parse_tags($input['tags'] ?? []),
        'flagged' => !empty($input['flagged']),
    ];
}

function flow_reminder_placeholder_name(string $value): bool
{
    $value = trim($value);
    if ($value === '') {
        return false;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    return $fold === 'namn';
}

function flow_reminder_input_text(array $input, array $keys): string
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $input) || is_array($input[$key])) {
            continue;
        }
        $text = trim((string) $input[$key]);
        if ($text !== '') {
            return $text;
        }
    }
    return '';
}

function flow_reminder_has_input(array $input, array $keys): bool
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $input)) {
            return true;
        }
    }
    return false;
}

function flow_reminder_bot_request(array $input): bool
{
    // Formuläret i gränssnittet skickar ui=1. JSON-svaret ska inte göra om det till en bot.
    if ((string) ($input['ui'] ?? '') === '1') {
        return false;
    }
    if (function_exists('flow_wants_json') && flow_wants_json()) {
        return true;
    }
    $botKeys = [
        'name', 'namn', 'comment', 'kommentar', 'anteckning', 'bolag', 'due', 'datum',
        'assignee', 'assignees', 'ansvarig', 'telefon', 'tel', 'mobil', 'epost', 'e-post',
        'mail', 'taggar', 'adress',
    ];
    return flow_reminder_has_input($input, $botKeys);
}

function flow_reminder_who_text(array $input): string
{
    foreach (['assignee', 'assignees', 'who', 'ansvarig'] as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $value = $input[$key];
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_array($item)) {
                    continue;
                }
                $text = trim((string) $item);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
            if ($parts !== []) {
                return implode(', ', $parts);
            }
            continue;
        }
        $text = trim((string) $value);
        if ($text !== '') {
            return $text;
        }
    }
    return '';
}

function flow_reminder_who_parts(string $who): array
{
    $who = trim($who);
    if ($who === '') {
        return [];
    }
    $decoded = json_decode($who, true);
    if (is_array($decoded)) {
        $bits = [];
        foreach ($decoded as $item) {
            if (is_array($item)) {
                continue;
            }
            $text = trim((string) $item);
            if ($text !== '') {
                $bits[] = $text;
            }
        }
        return $bits;
    }
    $parts = [];
    foreach (preg_split('/\s*,\s*/', $who) ?: [] as $part) {
        $part = trim((string) $part);
        if ($part !== '') {
            $parts[] = $part;
        }
    }
    return $parts;
}

function flow_reminder_due_from_create(array $input, bool $bot): ?string
{
    $raw = null;
    foreach (['due', 'due_at', 'datum'] as $key) {
        if (!array_key_exists($key, $input) || is_array($input[$key])) {
            continue;
        }
        $text = trim((string) $input[$key]);
        if ($text === '') {
            continue;
        }
        $raw = $text;
        break;
    }
    if ($raw !== null) {
        $parsed = flow_parse_reminder_due($raw);
        if ($parsed === null) {
            if ($bot) {
                throw new InvalidArgumentException('Ogiltigt datum.');
            }
            return null;
        }
        return $parsed;
    }
    if ($bot) {
        return flow_tomorrow_start();
    }
    return null;
}

/** Produktkod → samma rubrik som leadflödet. */
function flow_reminder_product_labels(): array
{
    return [
        'laddbox' => 'Elbilsladdare',
        'batteri' => 'Batteri',
        'sol' => 'Solceller med batteri',
        'sol+batteri' => 'Sol+batteri',
        'okand' => 'okänd produkt',
    ];
}

function flow_reminder_product_code(string $raw): string
{
    $fold = function_exists('mb_strtolower') ? mb_strtolower(trim($raw), 'UTF-8') : strtolower(trim($raw));
    $fold = strtr($fold, ['ä' => 'a', 'ö' => 'o', 'å' => 'a']);
    $map = [
        'laddbox' => 'laddbox',
        'elbilsladdare' => 'laddbox',
        'elbil' => 'laddbox',
        'batteri' => 'batteri',
        'sol' => 'sol',
        'solceller' => 'sol',
        'solceller med batteri' => 'sol',
        'sol+batteri' => 'sol+batteri',
        'okand' => 'okand',
        'okand produkt' => 'okand',
    ];

    return $map[$fold] ?? 'okand';
}

function flow_reminder_product_label(string $code): string
{
    $labels = flow_reminder_product_labels();

    return $labels[$code] ?? $labels['okand'];
}

/**
 * Kundfält från kontakten. Trådens egna kopior används inte.
 *
 * @param array<string, mixed>|null $contact
 * @return array{contact_id:string,name:string,address:string,phone:string,email:string,postal:string,city:string}
 */
function flow_reminder_contact_snapshot(?array $contact): array
{
    $empty = ['contact_id' => '', 'name' => '', 'address' => '', 'phone' => '', 'email' => '', 'postal' => '', 'city' => ''];
    if (!is_array($contact)) {
        return $empty;
    }
    if (function_exists('flow_contacts_sole_view_from_contact')) {
        $view = flow_contacts_sole_view_from_contact($contact);
        $street = trim((string) ($view['street'] ?? ''));
        $display = trim((string) ($view['display'] ?? ''));

        return [
            'contact_id' => trim((string) ($view['id'] ?? $contact['id'] ?? '')),
            'name' => trim((string) ($view['name'] ?? '')),
            'address' => $street !== '' ? $street : $display,
            'phone' => trim((string) ($view['phone'] ?? '')),
            'email' => trim((string) ($view['email'] ?? '')),
            'postal' => trim((string) ($view['postal'] ?? '')),
            'city' => trim((string) ($view['city'] ?? '')),
        ];
    }
    $street = trim((string) ($contact['street'] ?? ''));
    $postal = function_exists('flow_kontakt_postal')
        ? flow_kontakt_postal((string) ($contact['postal_code'] ?? ''))
        : trim((string) ($contact['postal_code'] ?? ''));
    $city = function_exists('flow_address_town')
        ? flow_address_town((string) ($contact['city'] ?? ''))
        : trim((string) ($contact['city'] ?? ''));

    return [
        'contact_id' => trim((string) ($contact['id'] ?? '')),
        'name' => function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($contact) : '',
        'address' => $street,
        'phone' => function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '',
        'email' => function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '',
        'postal' => $postal,
        'city' => $city,
    ];
}
