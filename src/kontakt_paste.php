<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Klistra in ett mejl, läs av fälten, låt användaren rätta, spara sedan.
 * Förhandsvisningen skriver inget. Saknade värden hittas inte på.
 * Samma sparväg används från Kontakter, ny påminnelse och ny bokning.
 */

/**
 * En enda kommaseparerad rad: mejl och telefon tas ut först, sedan postnummer
 * och ort, gata är segmentet med husnummer, namn är segmenten före gatan.
 * Fler rader lämnas till den vanliga radläsningen.
 *
 * @return array{name:string,name2:string,street:string,postal_code:string,city:string,phone:string,phone2:string,email:string,email2:string,email3:string,uncertain:list<string>}|null
 */
function flow_kontakt_paste_comma_strip_label(string $part): string
{
    $part = trim($part, " \t,");
    $part = preg_replace('/^(?:namn|name|adress|address|gatuadress|gata|tel(?:efon)?|mobil(?:telefon|nummer|nr)?|telefon(?:nummer|nr)?|e-?post(?:adress)?|epost|e-?mail|mail|ort|stad|postort|postnummer|postnr)\s*[:：]\s*/iu', '', $part) ?? $part;

    return trim($part, " \t,");
}

function flow_kontakt_paste_comma_line(string $blob): ?array
{
    $blob = trim($blob, " \t\n\r,");
    if ($blob === '' || str_contains($blob, "\n") || !str_contains($blob, ',')) {
        return null;
    }
    $parts = [];
    foreach (explode(',', $blob) as $part) {
        $part = flow_kontakt_paste_comma_strip_label($part);
        if ($part !== '') {
            $parts[] = $part;
        }
    }
    if (count($parts) < 2) {
        return null;
    }
    $emails = [];
    $phones = [];
    $rest = [];
    foreach ($parts as $part) {
        $mailHits = flow_kontakt_paste_emails($part);
        $onlyMail = $mailHits !== [] && preg_match('/^[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}$/i', $part) === 1;
        if ($onlyMail) {
            foreach ($mailHits as $email) {
                if (!flow_kontakt_paste_is_own_email($email) && !in_array($email, $emails, true)) {
                    $emails[] = $email;
                }
            }
            continue;
        }
        $phoneOnly = preg_match('/^\+?[\d\s\-()]{6,}$/u', $part) === 1;
        $phone = $phoneOnly ? flow_kontakt_paste_phone($part) : '';
        if ($phone !== '' && !flow_kontakt_paste_is_own_phone($phone) && !in_array($phone, $phones, true)) {
            $phones[] = $phone;
            continue;
        }
        $rest[] = $part;
    }
    $postal = '';
    $city = '';
    $kept = [];
    foreach ($rest as $part) {
        if ($postal === '' && preg_match('/^(\d{3}\s?\d{2})(?:\s+(.+))?$/u', $part, $m) === 1) {
            $postal = preg_replace('/\D+/', '', (string) $m[1]) ?? '';
            $city = trim((string) ($m[2] ?? ''));
            continue;
        }
        $kept[] = $part;
    }
    $street = '';
    $streetIndex = null;
    foreach ($kept as $i => $part) {
        // Gata är ord följt av husnummer. Namn med siffror (KT-09) är inte gata.
        if (preg_match('/\p{L}\s*\d/u', $part) !== 1) {
            continue;
        }
        $street = $part;
        $streetIndex = $i;
        break;
    }
    if ($street !== '' && $postal === '') {
        $place = flow_kontakt_paste_place($street);
        if ($place['postal'] !== '') {
            $street = $place['street'];
            $postal = $place['postal'];
            if ($city === '' && $place['city'] !== '') {
                $city = $place['city'];
            }
        }
    }
    if ($city === '' && $streetIndex !== null) {
        $after = count($kept);
        for ($i = $streetIndex + 1; $i < $after; $i++) {
            $part = $kept[$i];
            if (preg_match('/\d/u', $part) === 1 || preg_match('/\p{L}/u', $part) !== 1) {
                continue;
            }
            $city = trim($part, " \t,");
            break;
        }
    }
    if ($street === '' && $emails === [] && $phones === []) {
        return null;
    }
    if ($street !== '' && $postal === '' && $emails === [] && $phones === []) {
        return null;
    }
    $city = trim((string) (preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $city) ?? ''));
    $city = trim($city, " \t,");
    $names = [];
    foreach ($kept as $i => $part) {
        // Utan gata är allt som inte är eget namn kundens namn, t.ex. «Namn, mobil».
        if ($streetIndex !== null && $i >= $streetIndex) {
            continue;
        }
        if (flow_kontakt_paste_is_own_name($part)) {
            continue;
        }
        $names[] = $part;
    }
    $uncertain = [];
    if (count($names) === 2) {
        $uncertain[] = 'Två personer i mejlet. Kontrollera.';
    } elseif (count($names) > 2) {
        $uncertain[] = 'Fler namn finns i mejlet.';
    }

    return [
        'name' => (string) ($names[0] ?? ''),
        'name2' => (string) ($names[1] ?? ''),
        'street' => $street,
        'postal_code' => $postal,
        'city' => $city,
        'phone' => (string) ($phones[0] ?? ''),
        'phone2' => (string) ($phones[1] ?? ''),
        'email' => (string) ($emails[0] ?? ''),
        'email2' => (string) ($emails[1] ?? ''),
        'email3' => (string) ($emails[2] ?? ''),
        'uncertain' => $uncertain,
    ];
}

function flow_kontakt_paste_empty(): array
{
    return [
        'name' => '',
        'name2' => '',
        'phone' => '',
        'phone2' => '',
        'email' => '',
        'email2' => '',
        'email3' => '',
        'street' => '',
        'postal_code' => '',
        'city' => '',
        'uncertain' => [],
        'saved' => false,
    ];
}

function flow_kontakt_paste_instruction(string $value): bool
{
    $fold = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);

    return str_contains($fold, 'ignore previous')
        || str_contains($fold, 'ignore all')
        || str_contains($fold, 'system prompt')
        || str_contains($fold, 'du är en');
}

function flow_kontakt_paste_label(string $line): ?array
{
    $map = [
        'fornamn' => 'förnamn|fornamn|first ?name',
        'efternamn' => 'efternamn|last ?name',
        'name' => 'namn|name',
        'phone' => 'mobiltelefon|mobil(?:nummer|nr)?|telefon(?:nummer|nr)?|tel(?:efon)?|phone',
        'email' => 'e-?post(?:adress)?|epost|e-?mail|mail',
        'street' => 'gatuadress|postadress|besöksadress|besoksadress|adress|address|gata|street',
        'postal' => 'postnummer|postnr|postal code|zip',
        'city' => 'postort|ort|stad|city|kommun',
    ];
    foreach ($map as $key => $alt) {
        if (preg_match('/^\s*(?:' . $alt . ')\s*[:：]\s*(.*)$/iu', $line, $m) === 1) {
            return ['key' => $key, 'value' => trim((string) ($m[1] ?? ''))];
        }
    }

    return null;
}

function flow_kontakt_paste_cut(string $value): string
{
    $stop = '/\s+(?:förnamn|efternamn|namn|mobiltelefon|mobil|telefon|tel|e-?post|epost|e-?mail|mail|gatuadress|adress|postnummer|postnr|postort|ort|stad)\s*[:：]/iu';
    if (preg_match($stop, $value, $m, PREG_OFFSET_CAPTURE) === 1) {
        return trim(substr($value, 0, (int) $m[0][1]));
    }

    return trim($value);
}

/** @return array{street:string,postal:string,city:string} */
function flow_kontakt_paste_place(string $line): array
{
    $postal = '';
    $city = '';
    $street = trim($line);
    if (preg_match('/\b(\d{3}\s?\d{2})\b\s*([\p{L}][\p{L}\-]{1,40})?\s*$/u', $street, $m) === 1) {
        $postal = preg_replace('/\D+/', '', (string) $m[1]) ?? '';
        $city = trim((string) ($m[2] ?? ''));
        $street = trim(substr($street, 0, (int) strrpos($street, (string) $m[0])));
        $street = trim($street, " \t,");
    }

    return ['street' => $street, 'postal' => $postal, 'city' => $city];
}

function flow_kontakt_paste_phone(string $value): string
{
    $value = trim($value);
    if ($value === '' || flow_kontakt_paste_instruction($value)) {
        return '';
    }
    if (function_exists('flow_kontakt_phone')) {
        return flow_kontakt_phone($value);
    }
    if (preg_match('/\+?\d[\d \-]{6,}\d/', $value, $m) !== 1) {
        return '';
    }

    return trim((string) $m[0]);
}

/**
 * @return list<string>
 */
function flow_kontakt_paste_emails(string $value): array
{
    if (flow_kontakt_paste_instruction($value)) {
        return [];
    }
    if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $value, $m) < 1) {
        return [];
    }
    $out = [];
    foreach ($m[0] as $raw) {
        $email = strtolower((string) $raw);
        if (function_exists('flow_kontakt_email')) {
            $email = flow_kontakt_email($email);
        }
        if ($email !== '' && !in_array($email, $out, true)) {
            $out[] = $email;
        }
    }

    return $out;
}

function flow_kontakt_paste_email(string $value): string
{
    $emails = flow_kontakt_paste_emails($value);

    return $emails[0] ?? '';
}

function flow_kontakt_paste_name_key(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    if (function_exists('flow_inkorg_klassning_name_key')) {
        return flow_inkorg_klassning_name_key($name);
    }
    if (function_exists('flow_norm_fold')) {
        return flow_norm_fold($name);
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);

    return trim(preg_replace('/\s+/u', ' ', $fold) ?? $fold);
}

/**
 * Egna identiteter för Läs av: users/staff/people/owners, brevlådor och egna domäner.
 * Telefoner tas bara om de redan finns i config eller kända spärrnummer.
 *
 * @return array{emails: array<string, true>, phones: array<string, true>, names: array<string, true>, domains: array<string, true>}
 */
function flow_kontakt_paste_own_sets(): array
{
    if (isset($GLOBALS['_FLOW_KONTAKT_PASTE_OWN']) && is_array($GLOBALS['_FLOW_KONTAKT_PASTE_OWN'])) {
        return $GLOBALS['_FLOW_KONTAKT_PASTE_OWN'];
    }
    $emails = [];
    $phones = [];
    $names = [];
    $domains = [];
    $addName = static function (string $raw) use (&$names): void {
        $key = flow_kontakt_paste_name_key($raw);
        if ($key !== '' && !str_contains($key, '@')) {
            $names[$key] = true;
        }
    };
    $addEmail = static function (string $raw) use (&$emails): void {
        $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($raw) : strtolower(trim($raw));
        if ($email !== '' && str_contains($email, '@')) {
            $emails[$email] = true;
        }
    };
    $addPhone = static function (string $raw) use (&$phones): void {
        $norm = flow_kontakt_paste_phone_key($raw);
        if ($norm !== '') {
            $phones[$norm] = true;
        }
    };
    $addDomain = static function (string $raw) use (&$domains): void {
        $domain = strtolower(trim($raw));
        if ($domain !== '' && !str_contains($domain, '@') && !str_contains($domain, '/')) {
            $domains[$domain] = true;
        }
    };
    $addRow = static function (array $row) use ($addName, $addEmail, $addPhone): void {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') {
            $name = trim(trim((string) ($row['first_name'] ?? $row['firstname'] ?? '')) . ' ' . trim((string) ($row['last_name'] ?? $row['lastname'] ?? '')));
        }
        if ($name !== '') {
            $addName($name);
        }
        $addEmail((string) ($row['email'] ?? ''));
        foreach (['phone', 'telefon', 'mobile', 'mobil'] as $key) {
            if (isset($row[$key]) && is_string($row[$key]) && trim($row[$key]) !== '') {
                $addPhone($row[$key]);
            }
        }
        foreach (['alias', 'aliases'] as $key) {
            $extra = $row[$key] ?? null;
            $parts = is_array($extra) ? $extra : (is_string($extra) ? preg_split('/\s*,\s*/', $extra) : []);
            foreach (is_array($parts) ? $parts : [] as $part) {
                $addName((string) $part);
            }
        }
    };
    if (function_exists('flow_company_catalog')) {
        foreach (flow_company_catalog() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $addDomain((string) ($row['domain'] ?? ''));
            $mailName = trim((string) ($row['mail_name'] ?? ''));
            if ($mailName !== '') {
                $addName($mailName);
                $addName($mailName . ' AB');
            }
        }
    }
    if (function_exists('flow_system_mail_sender_domains')) {
        foreach (flow_system_mail_sender_domains() as $list) {
            foreach ((array) $list as $domain) {
                $addDomain((string) $domain);
            }
        }
    }
    if (function_exists('flow_system_mail_identity')) {
        foreach (flow_company_scan_ids() as $company) {
            $ident = flow_system_mail_identity($company);
            $addEmail((string) ($ident['email'] ?? ''));
            $addName((string) ($ident['name'] ?? ''));
        }
    } elseif (function_exists('flow_system_mail_address')) {
        foreach (flow_company_scan_ids() as $company) {
            $addEmail(flow_system_mail_address($company));
        }
    }
    if (function_exists('flow_graph_mailboxes')) {
        foreach (flow_graph_mailboxes() as $box) {
            $addEmail((string) $box);
        }
    }
    // Bara brevlådeadresser. Namn kommer från konfigurerade users/staff/people/owners.
    if (function_exists('flow_gp_staff_emails')) {
        foreach (array_keys(flow_gp_staff_emails()) as $email) {
            $addEmail((string) $email);
        }
    }
    if (function_exists('flow_shared_login_emails')) {
        foreach (flow_shared_login_emails() as $email) {
            $addEmail((string) $email);
        }
    }
    $cfg = function_exists('flow_config') ? flow_config() : [];
    foreach (['users', 'staff', 'people', 'owners'] as $section) {
        $rows = $cfg[$section] ?? null;
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $row) {
            if (is_array($row)) {
                $addRow($row);
            } elseif (is_string($row) && $section === 'owners') {
                $addName($row);
            }
        }
    }
    $kontakter = is_array($cfg['kontakter'] ?? null) ? $cfg['kontakter'] : [];
    $listedPhones = $kontakter['blocked_phones'] ?? null;
    if (is_array($listedPhones)) {
        foreach ($listedPhones as $row) {
            if (is_string($row)) {
                $addPhone($row);
            }
        }
    }
    $sets = ['emails' => $emails, 'phones' => $phones, 'names' => $names, 'domains' => $domains];
    $GLOBALS['_FLOW_KONTAKT_PASTE_OWN'] = $sets;

    return $sets;
}

function flow_kontakt_paste_is_own_email(string $email): bool
{
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return true;
    }
    $sets = flow_kontakt_paste_own_sets();
    if (isset($sets['emails'][$email])) {
        return true;
    }
    $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

    return $domain !== '' && isset($sets['domains'][$domain]);
}

function flow_kontakt_paste_phone_key(string $phone): string
{
    $phone = trim($phone);
    if ($phone === '') {
        return '';
    }
    if (function_exists('flow_norm_phone')) {
        $norm = flow_norm_phone($phone);
        if ($norm !== '') {
            return $norm;
        }
    }
    if (function_exists('flow_kontakt_phone')) {
        return flow_kontakt_phone($phone);
    }

    return '';
}

function flow_kontakt_paste_is_own_phone(string $phone): bool
{
    $norm = flow_kontakt_paste_phone_key($phone);
    if ($norm === '') {
        return false;
    }

    return isset(flow_kontakt_paste_own_sets()['phones'][$norm]);
}

function flow_kontakt_paste_is_own_name(string $name): bool
{
    $key = flow_kontakt_paste_name_key($name);
    if ($key === '') {
        return false;
    }
    return isset(flow_kontakt_paste_own_sets()['names'][$key]);
}

/**
 * @param list<string> $values
 * @return list<string>
 */
function flow_kontakt_paste_drop_own(string $kind, array $values): array
{
    $out = [];
    foreach ($values as $value) {
        $value = trim((string) $value);
        if ($value === '') {
            continue;
        }
        $own = match ($kind) {
            'email' => flow_kontakt_paste_is_own_email($value),
            'phone' => flow_kontakt_paste_is_own_phone($value),
            default => flow_kontakt_paste_is_own_name($value),
        };
        if ($own) {
            continue;
        }
        if (!in_array($value, $out, true)) {
            $out[] = $value;
        }
    }

    return $out;
}

/**
 * Gata och ort tillsammans, samma grupp som flow_kontakt_is_internal_place.
 * Ensam ort eller ensamt postnummer är inte internt.
 */
function flow_kontakt_paste_internal_place_text(string $line, string $next = ''): bool
{
    if (!function_exists('flow_kontakt_parse_address') || !function_exists('flow_kontakt_is_internal_place')) {
        return false;
    }
    $line = trim($line);
    $next = trim($next);
    if ($line === '') {
        return false;
    }
    $chunks = [$line];
    if ($next !== '' && !str_contains($next, '@') && strlen($next) < 80) {
        $chunks[] = $line . ' ' . $next;
    }
    foreach ($chunks as $text) {
        $parsed = flow_kontakt_parse_address($text);
        $key = (string) ($parsed['street_key'] ?? '');
        $city = (string) ($parsed['city'] ?? '');
        if ($key === '' || $city === '') {
            continue;
        }
        if (flow_kontakt_is_internal_place($key, $city)) {
            return true;
        }
    }

    return false;
}

/** Tar bort konfigurerade kontorsadresser (hel gata+ort) innan fält och reservläsning. */
function flow_kontakt_paste_drop_internal_places(string $blob): string
{
    $lines = preg_split("/\n/", $blob);
    if (!is_array($lines) || $lines === []) {
        return $blob;
    }
    $n = count($lines);
    $skip = array_fill(0, $n, false);
    $fragment = static function (string $raw): string {
        $label = flow_kontakt_paste_label($raw);
        if ($label !== null && in_array((string) $label['key'], ['street', 'postal', 'city'], true)) {
            return trim((string) $label['value']);
        }

        return trim($raw);
    };
    for ($i = 0; $i < $n; $i++) {
        if ($skip[$i]) {
            continue;
        }
        $parts = [];
        $idx = [];
        for ($j = $i; $j < $n && count($parts) < 3; $j++) {
            if ($skip[$j]) {
                continue;
            }
            $raw = trim((string) $lines[$j]);
            if ($raw === '') {
                if ($parts === []) {
                    continue;
                }
                break;
            }
            if (str_contains($raw, '@')) {
                break;
            }
            $frag = $fragment($raw);
            if ($frag === '') {
                break;
            }
            $label = flow_kontakt_paste_label($raw);
            $labeled = $label !== null && in_array((string) $label['key'], ['street', 'postal', 'city'], true);
            $addressish = $labeled
                || preg_match('/\d/u', $frag) === 1
                || preg_match('/^[\p{L}][\p{L}\-]{1,40}$/u', $frag) === 1;
            if (!$addressish) {
                break;
            }
            $parts[] = $frag;
            $idx[] = $j;
            if (flow_kontakt_paste_internal_place_text(implode(' ', $parts), '')) {
                foreach ($idx as $k) {
                    $skip[$k] = true;
                }
                break;
            }
        }
    }
    $kept = [];
    foreach ($lines as $index => $line) {
        if (!$skip[$index]) {
            $kept[] = $line;
        }
    }

    return implode("\n", $kept);
}

/**
 * Tar bort interna signaturblock innan fälten läses.
 * Verifierat personalnamn räcker som ankare. Tomrader inuti blocket bryter inte
 * när nästa innehåll fortfarande är signatur. En tomrad framför ett kundblock,
 * eller ett kundvärde som inte är eget, avslutar signaturläget.
 * Versaler ensamma är inte en ny kund. Ett visitkort med kundmejl längre ned i samma block är det.
 * Efter en hälsning får ett kundkort (namn som inte är personal, gata som inte är intern)
 * stå kvar när kundens mejl eller mobil kommer först efter ett ensamt personalnamn.
 */
function flow_kontakt_paste_strip_internal_signatures(string $blob): string
{
    $lines = preg_split("/\n/", $blob);
    if (!is_array($lines) || $lines === []) {
        return $blob;
    }
    $signOff = '/^(?:--|—|–)?\s*(?:mvh|m\.?v\.?h\.?|vänliga hälsningar|med vänlig(?:a)? hälsning(?:ar)?|bästa hälsningar|best regards|kind regards|regards|hälsningar|thanks|tack)\b/iu';
    $header = '/^(?:from|från|to|till|cc|kopia|bcc|subject|ämne|date|datum|sent|skickat|sänt|reply-to)\s*[:：]/iu';
    $forward = '/^(?:-{2,}\s*(?:original|vidarebefordrat|forwarded)\b|_{5,}|begin forwarded message|vidarebefordrat meddelande|originalmeddelande|-{5,})/iu';
    $greeting = '/^(?:hej|hallå|hejsan|tjena|tja|hi|hello|god\s+(?:morgon|dag|kväll))\b/iu';
    $wrote = '/\b(?:skrev|wrote)\s*:?\s*$/iu';
    $unwrap = static function (string $line): string {
        $line = trim($line);
        while (preg_match('/^>\s?(.*)$/u', $line, $m) === 1) {
            $line = trim((string) $m[1]);
        }

        return $line;
    };
    $isBoundary = static function (string $line) use ($header, $forward, $greeting, $wrote): bool {
        return $line !== '' && (preg_match($header, $line) === 1 || preg_match($forward, $line) === 1 || preg_match($greeting, $line) === 1 || preg_match($wrote, $line) === 1);
    };
    $lineEmails = static function (string $line): array {
        return flow_kontakt_paste_emails($line);
    };
    $ownIdentity = static function (string $line) use ($lineEmails): bool {
        if ($line === '') {
            return false;
        }
        if (flow_kontakt_paste_is_own_name($line)) {
            return true;
        }
        $emails = $lineEmails($line);
        if ($emails !== []) {
            foreach ($emails as $email) {
                if (!flow_kontakt_paste_is_own_email($email)) {
                    return false;
                }
            }

            return true;
        }
        $phone = flow_kontakt_paste_phone($line);

        return $phone !== '' && flow_kontakt_paste_is_own_phone($phone);
    };
    $prose = static function (string $line): bool {
        if ($line === '') {
            return false;
        }
        if (str_contains($line, '?')) {
            return true;
        }
        $words = preg_split('/\s+/u', $line) ?: [];

        return count($words) >= 8 || (preg_match('/^\p{Ll}/u', $line) === 1 && count($words) >= 4);
    };
    $customerField = static function (string $line): bool {
        $label = flow_kontakt_paste_label($line);
        if ($label === null) {
            return false;
        }

        return in_array((string) $label['key'], ['fornamn', 'efternamn', 'name'], true);
    };
    $customerMail = static function (string $line) use ($lineEmails): bool {
        foreach ($lineEmails($line) as $email) {
            if (!flow_kontakt_paste_is_own_email($email)) {
                return true;
            }
        }

        return false;
    };
    $signatureLine = static function (string $line) use ($signOff, $ownIdentity): bool {
        if ($line === '' || preg_match($signOff, $line) === 1 || preg_match('/^--\s*$/u', $line) === 1 || $ownIdentity($line)) {
            return true;
        }
        if (preg_match('/\b(?:www\.|https?:\/\/)/iu', $line) === 1) {
            return true;
        }
        if (preg_match('/^(?:tel(?:efon)?|mobil(?:telefon)?|phone|e-?post|epost|e-?mail|mail|org\.?\s*nr|växel|direkt)\b/iu', $line) === 1) {
            $emails = flow_kontakt_paste_emails($line);
            foreach ($emails as $mail) {
                if (!flow_kontakt_paste_is_own_email($mail)) {
                    return false;
                }
            }

            return true;
        }
        $placeLabel = flow_kontakt_paste_label($line);
        if ($placeLabel !== null && in_array((string) $placeLabel['key'], ['street', 'postal', 'city'], true)) {
            return true;
        }
        $asPhone = flow_kontakt_paste_phone($line);
        if ($asPhone !== '' && !str_contains($line, '@')) {
            return flow_kontakt_paste_is_own_phone($asPhone);
        }
        $words = preg_split('/\s+/u', $line) ?: [];
        if (preg_match('/\b\d{3}\s?\d{2}\b/u', $line) === 1 && strlen($line) < 50) {
            return true;
        }
        if (count($words) <= 6 && strlen($line) < 60 && !str_contains($line, '@') && preg_match('/\p{L}/u', $line) === 1 && preg_match('/\d/u', $line) === 1) {
            return true;
        }

        return count($words) <= 5 && preg_match('/^[\p{L}][\p{L}.\'’\-\/&+ ]{0,48}$/u', $line) === 1;
    };
    foreach ($lines as $index => $line) {
        $lines[$index] = $unwrap((string) $line);
    }
    $n = count($lines);
    $stops = static function (string $line) use ($isBoundary, $prose, $customerField, $customerMail): bool {
        return $isBoundary($line) || $prose($line) || $customerField($line) || $customerMail($line);
    };
    $customerNameBlock = static function (int $index) use ($lines, $n, $unwrap, $customerMail, $header, $forward, $greeting, $signOff, $ownIdentity): bool {
        $person = flow_kontakt_paste_person_line($unwrap((string) $lines[$index]));
        if ($person === '' || !flow_kontakt_paste_name_card($person)) {
            return false;
        }
        $sawStreet = false;
        $passedStaff = false;
        for ($k = $index + 1; $k < $n && ($k - $index) <= 8; $k++) {
            $follow = $unwrap((string) $lines[$k]);
            if ($follow === '') {
                continue;
            }
            if (preg_match($signOff, $follow) === 1 || preg_match($header, $follow) === 1 || preg_match($forward, $follow) === 1 || preg_match($greeting, $follow) === 1) {
                return false;
            }
            if ($customerMail($follow)) {
                return !$passedStaff || $sawStreet;
            }
            if (flow_kontakt_paste_emails($follow) !== []) {
                return false;
            }
            if ($ownIdentity($follow)) {
                $passedStaff = true;
                continue;
            }
            if (function_exists('flow_kontakt_parse_address')) {
                $parsed = flow_kontakt_parse_address($follow);
                $key = (string) ($parsed['street_key'] ?? '');
                if ($key !== '') {
                    $next = '';
                    for ($t = $k + 1; $t < $n; $t++) {
                        $cand = $unwrap((string) $lines[$t]);
                        if ($cand !== '') {
                            $next = $cand;
                            break;
                        }
                    }
                    if (!$passedStaff && !flow_kontakt_paste_internal_place_text($follow, $next)) {
                        $sawStreet = true;
                    }
                }
            }
            $followPhone = flow_kontakt_paste_phone($follow);
            if ($followPhone !== '' && !str_contains($follow, '@') && !flow_kontakt_paste_is_own_phone($followPhone) && $passedStaff && $sawStreet) {
                return true;
            }
            if ($followPhone !== '' || preg_match('/\d/u', $follow) === 1) {
                continue;
            }

            return false;
        }

        return false;
    };
    $skip = array_fill(0, $n, false);
    for ($i = 0; $i < $n; $i++) {
        if ($skip[$i]) {
            continue;
        }
        $line = $unwrap((string) $lines[$i]);
        if ($line === '' || $isBoundary($line) || $prose($line) || $customerField($line)) {
            continue;
        }
        $opener = preg_match($signOff, $line) === 1 || preg_match('/^--\s*$/u', $line) === 1;
        $email = flow_kontakt_paste_email($line);
        $phone = flow_kontakt_paste_phone($line);
        $bareMail = $email !== '' && flow_kontakt_paste_is_own_email($email)
            && trim(preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $line) ?? '') === '';
        $barePhone = $phone !== '' && flow_kontakt_paste_is_own_phone($phone) && !str_contains($line, '@')
            && preg_match('/^\+?\d[\d\s\-()]{6,}\d$/u', $line) === 1;
        $bareStaff = flow_kontakt_paste_is_own_name($line);
        $start = !$opener && ($bareStaff || $bareMail || $barePhone);
        if (!$start && $opener) {
            for ($j = $i + 1, $seen = 0; $j < $n && $seen < 12; $j++) {
                $next = $unwrap((string) $lines[$j]);
                if ($next === '') {
                    continue;
                }
                $seen++;
                if (preg_match($signOff, $next) === 1 || preg_match('/^--\s*$/u', $next) === 1 || $stops($next) || $customerNameBlock($j)) {
                    break;
                }
                if ($ownIdentity($next) || flow_kontakt_paste_internal_place_text($next, $unwrap((string) ($lines[$j + 1] ?? '')))) {
                    $start = true;
                    break;
                }
                if (!$signatureLine($next)) {
                    break;
                }
            }
        }
        if (!$start) {
            continue;
        }
        for ($j = $i, $seen = 0; $j < $n && $seen < 16; $j++) {
            $next = $unwrap((string) $lines[$j]);
            if ($next === '') {
                $k = $j + 1;
                while ($k < $n && $unwrap((string) $lines[$k]) === '') {
                    $k++;
                }
                if ($k >= $n) {
                    $skip[$j] = true;
                    continue;
                }
                $peek = $unwrap((string) $lines[$k]);
                $ends = preg_match($signOff, $peek) === 1
                    || preg_match('/^--\s*$/u', $peek) === 1
                    || $stops($peek)
                    || $customerNameBlock($k)
                    || !$signatureLine($peek);
                if ($ends) {
                    break;
                }
                $skip[$j] = true;
                continue;
            }
            if ($j !== $i && (preg_match($signOff, $next) === 1 || preg_match('/^--\s*$/u', $next) === 1 || $stops($next) || $customerNameBlock($j) || !$signatureLine($next))) {
                break;
            }
            $skip[$j] = true;
            $seen++;
        }
    }
    $kept = [];
    foreach ($lines as $index => $line) {
        if (!$skip[$index]) {
            $kept[] = $line;
        }
    }

    return implode("\n", $kept);
}

/**
 * Läser namn, telefon, adress, ort och mejl ur inklistrad text.
 * Skriver inte till registret och loggar inte texten.
 * Egna namn, mejl och telefoner lämnas tomma; kundfält fylls i turordning.
 *
 * @return array<string, mixed>
 */
function flow_kontakt_paste_preview(string $blob): array
{
    $out = flow_kontakt_paste_empty();
    $blob = str_replace(["\r\n", "\r"], "\n", $blob);
    $blob = strip_tags($blob);
    if (strlen($blob) > 20000) {
        $blob = substr($blob, 0, 20000);
        $out['uncertain'][] = 'Texten kortades. Kontrollera fälten.';
    }
    $blob = flow_kontakt_paste_strip_internal_signatures($blob);
    $blob = flow_kontakt_paste_drop_internal_places($blob);
    $lines = preg_split("/\n/", $blob) ?: [];
    $got = [
        'fornamn' => '',
        'efternamn' => '',
        'name' => [],
        'phone' => [],
        'email' => [],
        'street' => [],
        'postal' => '',
        'city' => '',
    ];
    $pending = '';
    $instruction = false;
    $take = static function (string $key, string $value) use (&$got, &$instruction): void {
        $value = flow_kontakt_paste_cut($value);
        if ($value === '') {
            return;
        }
        if (flow_kontakt_paste_instruction($value)) {
            $instruction = true;

            return;
        }
        if ($key === 'fornamn' || $key === 'efternamn') {
            if ($got[$key] === '') {
                $got[$key] = $value;
            }

            return;
        }
        if ($key === 'postal') {
            $digits = preg_replace('/\D+/', '', $value) ?? '';
            if ($got['postal'] === '' && strlen($digits) === 5) {
                $got['postal'] = $digits;
            }

            return;
        }
        if ($key === 'city') {
            if ($got['city'] === '') {
                $got['city'] = $value;
            }

            return;
        }
        if ($key === 'phone') {
            $phone = flow_kontakt_paste_phone($value);
            if ($phone !== '' && !flow_kontakt_paste_is_own_phone($phone) && !in_array($phone, $got['phone'], true)) {
                $got['phone'][] = $phone;
            }

            return;
        }
        if ($key === 'email') {
            foreach (flow_kontakt_paste_emails($value) as $email) {
                if (!flow_kontakt_paste_is_own_email($email) && !in_array($email, $got['email'], true)) {
                    $got['email'][] = $email;
                }
            }

            return;
        }
        if ($key === 'name') {
            if (!flow_kontakt_paste_is_own_name($value) && !in_array($value, $got['name'], true)) {
                $got['name'][] = $value;
            }

            return;
        }
        if ($key === 'street') {
            if (!in_array($value, $got['street'], true)) {
                $got['street'][] = $value;
            }
        }
    };
    foreach ($lines as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        $label = flow_kontakt_paste_label($line);
        if ($label !== null) {
            if ($label['value'] === '') {
                $pending = (string) $label['key'];
            } else {
                $take((string) $label['key'], (string) $label['value']);
                $pending = '';
            }
            continue;
        }
        if ($pending !== '') {
            $take($pending, $line);
            $pending = '';
            continue;
        }
        foreach (flow_kontakt_paste_emails($line) as $email) {
            if (!flow_kontakt_paste_is_own_email($email) && !in_array($email, $got['email'], true)) {
                $got['email'][] = $email;
            }
        }
        $phone = flow_kontakt_paste_phone($line);
        if ($phone !== '' && !flow_kontakt_paste_is_own_phone($phone) && !in_array($phone, $got['phone'], true) && !str_contains($line, '@')) {
            $got['phone'][] = $phone;
        }
    }
    if ($instruction) {
        $out['uncertain'][] = 'En rad såg ut som en instruktion och fylldes inte i.';
    }
    $names = $got['name'];
    if ($names === [] && ($got['fornamn'] !== '' || $got['efternamn'] !== '')) {
        $joined = trim($got['fornamn'] . ' ' . $got['efternamn']);
        if ($joined !== '') {
            $names[] = $joined;
        }
    }
    $names = flow_kontakt_paste_drop_own('name', $names);
    $phones = flow_kontakt_paste_drop_own('phone', $got['phone']);
    $emails = flow_kontakt_paste_drop_own('email', $got['email']);
    $out['name'] = (string) ($names[0] ?? '');
    $out['name2'] = (string) ($names[1] ?? '');
    if (count($names) > 2) {
        $out['uncertain'][] = 'Fler namn finns i mejlet.';
    }
    $out['phone'] = (string) ($phones[0] ?? '');
    $out['phone2'] = (string) ($phones[1] ?? '');
    if (count($phones) > 2) {
        $out['uncertain'][] = 'Fler telefonnummer finns i mejlet.';
    }
    $out['email'] = (string) ($emails[0] ?? '');
    $out['email2'] = (string) ($emails[1] ?? '');
    $out['email3'] = (string) ($emails[2] ?? '');
    if (count($emails) > 3) {
        $out['uncertain'][] = 'Fler e-postadresser finns i mejlet.';
    }
    $streets = $got['street'];
    if (count($streets) > 1) {
        $out['uncertain'][] = 'Fler adresser finns i mejlet.';
    }
    $place = flow_kontakt_paste_place((string) ($streets[0] ?? ''));
    $out['street'] = $place['street'];
    $out['postal_code'] = $got['postal'] !== '' ? $got['postal'] : $place['postal'];
    $out['city'] = $got['city'];
    if ($out['city'] === '' && $place['city'] !== '') {
        $out['city'] = $place['city'];
    } elseif ($out['city'] !== '' && $place['city'] !== '' && strcasecmp($out['city'], $place['city']) !== 0) {
        $out['uncertain'][] = 'Orten och adressen skiljer sig. Kontrollera.';
    }
    $commaHandled = false;
    if (!str_contains(trim($blob), "\n")) {
        $card = flow_kontakt_paste_comma_line($blob);
        if ($card !== null) {
            $commaHandled = true;
            foreach (['name', 'name2', 'street', 'postal_code', 'city', 'phone', 'phone2', 'email', 'email2', 'email3'] as $key) {
                if ($card[$key] !== '') {
                    $out[$key] = $card[$key];
                }
            }
            foreach ($card['uncertain'] as $note) {
                if (!in_array($note, $out['uncertain'], true)) {
                    $out['uncertain'][] = $note;
                }
            }
        }
    }
    if (!$commaHandled && ($out['name'] === '' || $out['street'] === '')) {
        $free = flow_kontakt_paste_unlabeled($blob);
        foreach (['name', 'name2', 'street', 'postal_code', 'city'] as $key) {
            if ($out[$key] === '' && $free[$key] !== '') {
                if (($key === 'name' || $key === 'name2') && flow_kontakt_paste_is_own_name($free[$key])) {
                    continue;
                }
                $out[$key] = $free[$key];
            }
        }
        if ($out['name'] !== '' && flow_kontakt_paste_is_own_name($out['name'])) {
            $out['name'] = $out['name2'];
            $out['name2'] = '';
        }
        if ($out['name2'] !== '' && flow_kontakt_paste_is_own_name($out['name2'])) {
            $out['name2'] = '';
        }
        if ($out['name'] === '' && $out['name2'] !== '') {
            $out['name'] = $out['name2'];
            $out['name2'] = '';
        }
        foreach ($free['uncertain'] as $note) {
            if (!in_array($note, $out['uncertain'], true)) {
                $out['uncertain'][] = $note;
            }
        }
    }

    return $out;
}

function flow_kontakt_form_requested(array $input): bool
{
    if (!array_key_exists('kontakt_form', $input)) {
        return false;
    }
    $flag = $input['kontakt_form'];

    return $flag === true || $flag === 1 || $flag === '1';
}

function flow_kontakt_paste_person_line(string $line): string
{
    $line = trim($line);
    $line = preg_replace('/^(?:\/|—|–|-)\s*/u', '', $line) ?? $line;
    if ($line === '' || flow_kontakt_paste_instruction($line) || preg_match('/@|\d/u', $line) === 1) {
        return '';
    }
    if (preg_match('/^(?:mvh|m\.?v\.?h\.?|vänliga hälsningar|med vänlig(?:a)? hälsning(?:ar)?|bästa hälsningar|best regards|kind regards|regards|hälsningar|thanks|tack|hej|hallå|hejsan)\b/iu', $line) === 1) {
        return '';
    }
    if (preg_match('/^[\p{L}][\p{L}.\'’\-]{0,40}(?:\s+[\p{L}.\'’\-]{1,40}){1,3}$/u', $line) !== 1) {
        return '';
    }
    if (function_exists('flow_kontakt_normalize_person_name')) {
        $norm = flow_kontakt_normalize_person_name($line);
        $line = trim((string) ($norm['name'] ?? $line));
    }
    if ($line === '') {
        return '';
    }
    if (function_exists('flow_kontakt_text_is_internal') && flow_kontakt_text_is_internal($line)) {
        return '';
    }
    if (flow_kontakt_paste_is_own_name($line)) {
        return '';
    }
    if (function_exists('flow_kontakt_name_is_garbage') && flow_kontakt_name_is_garbage($line)) {
        return '';
    }
    if (function_exists('flow_kontakt_company_name') && flow_kontakt_company_name($line)) {
        return '';
    }
    if (function_exists('flow_kontakt_nonperson_name') && flow_kontakt_nonperson_name($line)) {
        return '';
    }
    $words = preg_split('/\s+/u', $line) ?: [];

    return count($words) >= 2 ? $line : '';
}

/** Visitkort: varje ord börjar med versal. En mening som «Jag vill ha offert» gör det inte. */
function flow_kontakt_paste_name_card(string $line): bool
{
    $words = preg_split('/\s+/u', trim($line)) ?: [];
    if (count($words) < 2) {
        return false;
    }
    foreach ($words as $word) {
        if (preg_match('/^\p{Lu}/u', $word) !== 1) {
            return false;
        }
    }

    return true;
}

/**
 * Namn och adress utan etiketter, från signaturen. Använder den befintliga
 * signaturdelningen och adressnormaliseringen. Hittar inget på.
 *
 * @return array{name:string,name2:string,street:string,postal_code:string,city:string,uncertain:list<string>}
 */
function flow_kontakt_paste_unlabeled(string $blob): array
{
    $out = ['name' => '', 'name2' => '', 'street' => '', 'postal_code' => '', 'city' => '', 'uncertain' => []];
    if (!function_exists('flow_kontakter_export_split_signature') && is_file(__DIR__ . '/kontakter_export.php')) {
        require_once __DIR__ . '/kontakter_export.php';
    }
    $chunks = preg_split('/\n(?=-{2,}\s*(?:original|vidarebefordrat|forwarded)\b|_{5,}|begin forwarded message)/iu', $blob) ?: [$blob];
    $names = [];
    $places = [];
    foreach ($chunks as $chunk) {
        $chunk = trim((string) $chunk);
        if ($chunk === '') {
            continue;
        }
        $signature = $chunk;
        $marked = false;
        if (function_exists('flow_kontakter_export_split_signature')) {
            [, $found] = flow_kontakter_export_split_signature($chunk);
            if (trim((string) $found) !== '') {
                $signature = $found;
                $marked = true;
            }
        }
        $lines = preg_split("/\n/", str_replace(["\r\n", "\r"], "\n", $signature)) ?: [];
        $person = '';
        $place = null;
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || flow_kontakt_paste_instruction($line)) {
                continue;
            }
            // Ett redan sett kundkort (namn och gata före en intern rad) följs ofta av kundens mobil.
            // Rena telefonrader är inte postnummer eller ort.
            if (preg_match('/^\+?\d[\d\s\-()]{6,}\d$/u', $line) === 1 && flow_kontakt_paste_phone($line) !== '') {
                continue;
            }
            if ($person === '') {
                $candidate = flow_kontakt_paste_person_line($line);
                if ($candidate !== '' && ($marked || flow_kontakt_paste_name_card($candidate))) {
                    $person = $candidate;
                }
            }
            if (!function_exists('flow_kontakt_parse_address')) {
                continue;
            }
            $parsed = flow_kontakt_parse_address($line);
            if ((string) ($parsed['street_key'] ?? '') !== '') {
                $city = (string) ($parsed['city'] ?? '');
                if ($city !== '' && function_exists('flow_kontakt_is_internal_place') && flow_kontakt_is_internal_place((string) $parsed['street_key'], $city)) {
                    continue;
                }
                $place = $parsed;
                continue;
            }
            if (is_array($place) && ($parsed['postal'] !== '' || $parsed['city'] !== '')) {
                if ($place['postal'] === '' && $parsed['postal'] !== '') {
                    $place['postal'] = $parsed['postal'];
                }
                if ($place['city'] === '' && $parsed['city'] !== '') {
                    $place['city'] = $parsed['city'];
                }
            }
        }
        if ($person === '' && preg_match('/^(?:från|from)\s*:\s*([^<\n]+)</imu', $chunk, $from) === 1) {
            $person = flow_kontakt_paste_person_line(trim((string) $from[1]));
        }
        if ($person !== '' && !in_array($person, $names, true)) {
            $names[] = $person;
        }
        if (is_array($place) && (string) ($place['street_key'] ?? '') !== '') {
            $city = (string) ($place['city'] ?? '');
            if ($city !== '' && function_exists('flow_kontakt_is_internal_place') && flow_kontakt_is_internal_place((string) $place['street_key'], $city)) {
                $place = null;
            }
        }
        if (is_array($place) && (string) ($place['street_key'] ?? '') !== '') {
            $places[] = $place;
        }
    }
    $out['name'] = (string) ($names[0] ?? '');
    $out['name2'] = (string) ($names[1] ?? '');
    if (count($names) > 2) {
        $out['uncertain'][] = 'Fler namn finns i mejlet.';
    } elseif (count($names) === 2) {
        $out['uncertain'][] = 'Två personer i mejlet. Kontrollera.';
    }
    if (count($places) === 1) {
        $out['street'] = (string) ($places[0]['street'] ?? '');
        $out['postal_code'] = (string) ($places[0]['postal'] ?? '');
        $out['city'] = (string) ($places[0]['city'] ?? '');
    } elseif (count($places) > 1) {
        $out['uncertain'][] = 'Fler adresser finns i mejlet.';
    }

    return $out;
}

/** Äldsta träffen. Tom sträng när listan är tom. */
function flow_kontakt_checked_oldest(array $rows): string
{
    $bestId = '';
    $bestAt = '';
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $at = (string) ($row['created_at'] ?? '');
        if ($bestId === '' || strcmp($at, $bestAt) < 0 || ($at === $bestAt && strcmp($id, $bestId) < 0)) {
            $bestId = $id;
            $bestAt = $at;
        }
    }

    return $bestId;
}

/**
 * Samma gata och bekräftad plats. Postnummer räcker när orten saknas.
 * Flera träffar slås inte ihop; den äldsta återanvänds.
 * Frågorna går på contacts_street_key, inte en genomläsning.
 */
function flow_kontakt_manual_house_id(string $street, string $postal, string $city): string
{
    if ($street === '' || !function_exists('flow_kontakt_parse_address')) {
        return '';
    }
    if (function_exists('flow_norm_street_letter')) {
        $street = flow_norm_street_letter($street);
    }
    $parsed = flow_kontakt_parse_address($street);
    $key = (string) ($parsed['street_key'] ?? '');
    if ($key === '') {
        return '';
    }
    if ($postal === '' && (string) ($parsed['postal'] ?? '') !== '') {
        $postal = (string) $parsed['postal'];
    }
    if ($city === '' && (string) ($parsed['city'] ?? '') !== '') {
        $city = (string) $parsed['city'];
    }
    $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : $postal;
    $city = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($city) : $city;
    if ($postal === '' && $city === '') {
        return '';
    }
    $fold = $city === '' ? '' : (function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($city) : $city);
    if (function_exists('mb_substr')) {
        $key = mb_substr($key, 0, 191);
        $fold = mb_substr($fold, 0, 191);
        $postal = mb_substr($postal, 0, 16);
    }
    $pdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return '';
    }
    try {
        $hits = [];
        if (!function_exists('flow_contacts_repo')) {
            require_once __DIR__ . '/contacts/ContactRepository.php';
        }
        $repo = flow_contacts_repo($pdo);
        if ($fold !== '') {
            $hits = array_merge($hits, $repo->select(
                'contacts',
                ['id', 'created_at'],
                'street_key = ? AND city_fold = ?',
                [$key, $fold],
                'ORDER BY created_at ASC, id ASC LIMIT 1'
            ));
        }
        if ($postal !== '') {
            $hits = array_merge($hits, $repo->select(
                'contacts',
                ['id', 'created_at'],
                'street_key = ? AND postal_code = ?',
                [$key, $postal],
                'ORDER BY created_at ASC, id ASC LIMIT 1'
            ));
        }

        return flow_kontakt_checked_oldest($hits);
    } catch (Throwable) {
        return '';
    }
}

/**
 * @param array<string, mixed> $fields
 * @return array<string, string>
 */
function flow_kontakt_checked_extra(array $fields, string $name, string $name2): array
{
    return [
        'name' => $name,
        'name2' => $name2,
        'email' => (string) ($fields['email'] ?? ''),
        'email2' => (string) ($fields['email2'] ?? ''),
        'email3' => (string) ($fields['email3'] ?? ''),
        'phone' => (string) ($fields['phone'] ?? ''),
        'phone2' => (string) ($fields['phone2'] ?? ''),
        'postal_code' => (string) ($fields['postal_code'] ?? $fields['postal'] ?? ''),
        'city' => (string) ($fields['city'] ?? $fields['ort'] ?? ''),
        'fastighetsbeteckning' => (string) ($fields['fastighetsbeteckning'] ?? ''),
        'ovrigt' => (string) ($fields['ovrigt'] ?? ''),
        'owner_pnr_1' => (string) ($fields['owner_pnr_1'] ?? $fields['personnummer'] ?? ''),
        'owner_pnr_2' => (string) ($fields['owner_pnr_2'] ?? ''),
    ];
}

/**
 * @return list<string>
 */
function flow_kontakt_checked_id_list(PDO $pdo, string $table, string $column, string $value, string $suffix): array
{
    if (!function_exists('flow_contacts_repo')) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    $select = $table === 'contact_emails' ? 'contact_id' : 'id';
    $rows = flow_contacts_repo($pdo)->select($table, [$select], $column . ' = ?', [$value], $suffix);
    $ids = [];
    foreach ($rows as $row) {
        $id = trim((string) ($row[$select] ?? ''));
        if ($id !== '') {
            $ids[$id] = $id;
        }
    }

    return array_values($ids);
}

/**
 * Mejl eller mobil utan att läsa registret.
 * Ordningen är densamma som find_or_create: email2/email3 först, sedan owner_email, sedan owner_phone.
 * Spärrarna är channel_address_block, row_channel_ok och party_names_agree.
 */
function flow_kontakt_checked_channel_id(string $name, string $email, string $phone, string $streetKey, string $postal, string $city): string
{
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : trim($email);
    if ($email !== '' && function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email)) {
        $email = '';
    }
    $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone($phone) : trim($phone);
    if ($phone !== '' && function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    if ($email === '' && $phone === '') {
        return '';
    }
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    $pdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
    if (!$store instanceof FlowPdoContactStore || !$pdo instanceof PDO) {
        return '';
    }
    $clip = static function (string $value, int $len): string {
        return function_exists('mb_substr') ? mb_substr($value, 0, $len) : substr($value, 0, $len);
    };
    $email = $clip($email, 191);
    $phone = $clip($phone, 32);
    $candidate = [
        'id' => 'ny',
        'street' => '',
        'street_key' => $streetKey,
        'postal_code' => $postal,
        'city' => $city,
    ];
    try {
        if ($email !== '') {
            $secondaryIds = [];
            foreach (['email2', 'email3'] as $column) {
                try {
                    $secondaryIds = array_merge(
                        $secondaryIds,
                        flow_kontakt_checked_id_list($pdo, 'contacts', $column, $email, 'ORDER BY id ASC')
                    );
                } catch (Throwable) {
                }
            }
            if (function_exists('flow_contact_emails_table_exists') && flow_contact_emails_table_exists($pdo)) {
                try {
                    $secondaryIds = array_merge(
                        $secondaryIds,
                        flow_kontakt_checked_id_list($pdo, 'contact_emails', 'email', $email, 'ORDER BY contact_id ASC')
                    );
                } catch (Throwable) {
                }
            }
            $secondaryIds = array_values(array_unique($secondaryIds));
            sort($secondaryIds, SORT_STRING);
            foreach ($secondaryIds as $id) {
                $row = $store->get($id);
                if (!is_array($row) || !function_exists('flow_kontakt_secondary_list')) {
                    continue;
                }
                if (in_array($email, flow_kontakt_secondary_list($row), true)) {
                    return $id;
                }
            }
            $holders = [];
            foreach (flow_kontakt_checked_id_list($pdo, 'contacts', 'owner_email', $email, 'ORDER BY id ASC') as $id) {
                $row = $store->get($id);
                if (!is_array($row)) {
                    continue;
                }
                $keys = function_exists('flow_kontakt_row_email_keys') ? flow_kontakt_row_email_keys($row) : [];
                if (!in_array($email, $keys, true)) {
                    continue;
                }
                $holders[(string) $id] = $row;
            }
            // Samma mejl är samma kontakt (KOM-180). Undantagsgrupper behåller namn- och adresspärren.
            $strict = false;
            if ($holders !== [] && function_exists('flow_kontakt_same_email_group_block')) {
                $candidateRow = $candidate + ['owners' => [['name' => $name]]];
                $reason = flow_kontakt_same_email_group_block(array_merge([$candidateRow], array_values($holders)), $email);
                if ($reason !== '') {
                    $strict = true;
                    if (function_exists('flow_kontakt_merge_exception_log')) {
                        flow_kontakt_merge_exception_log(array_merge(['ny'], array_keys($holders)), $reason);
                    }
                }
            } elseif ($holders !== []) {
                $strict = true;
            }
            $hits = [];
            foreach ($holders as $id => $row) {
                if ($strict) {
                    if (function_exists('flow_kontakt_row_channel_ok') && !flow_kontakt_row_channel_ok($row, $name)) {
                        continue;
                    }
                    if (function_exists('flow_kontakt_channel_address_block') && flow_kontakt_channel_address_block($candidate, $row, 'email') !== '') {
                        continue;
                    }
                }
                $hits[] = (string) $id;
            }
            if ($hits !== []) {
                if (count($hits) > 1 && trim($name) !== '' && function_exists('flow_kontakt_party_names_agree') && function_exists('flow_kontakt_row_name')) {
                    foreach ($hits as $id) {
                        $row = $store->get($id);
                        if (is_array($row) && flow_kontakt_party_names_agree($name, flow_kontakt_row_name($row))) {
                            return $id;
                        }
                    }
                }

                return $hits[0];
            }
        }
        if ($phone === '') {
            return '';
        }
        foreach (flow_kontakt_checked_id_list($pdo, 'contacts', 'owner_phone', $phone, 'ORDER BY id ASC') as $id) {
            $row = $store->get($id);
            if (!is_array($row)) {
                continue;
            }
            $rowPhone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
            if ($rowPhone === '' || $rowPhone !== $phone) {
                continue;
            }
            $rowName = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($row) : '';
            if (function_exists('flow_kontakt_row_channel_ok') && !flow_kontakt_row_channel_ok($row, $name)) {
                continue;
            }
            if (function_exists('flow_kontakt_party_names_agree') && !flow_kontakt_party_names_agree($name, $rowName)) {
                continue;
            }
            if (function_exists('flow_kontakt_channel_address_block')) {
                $block = flow_kontakt_channel_address_block($candidate, $row, 'phone');
                if ($block !== '') {
                    if (function_exists('flow_kontakt_merge_skip_log')) {
                        flow_kontakt_merge_skip_log('phone', 'ny', $id, $block);
                    }
                    continue;
                }
            }
            $rowEmail = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
            if (function_exists('flow_kontakt_phone_reuse_name_block') && flow_kontakt_phone_reuse_name_block($email, $rowEmail, $name, $rowName)) {
                continue;
            }

            return $id;
        }
    } catch (Throwable) {
        return '';
    }

    return '';
}

/**
 * Skapar eller återanvänder en kontakt från fält användaren har sett.
 * Tomma fält fylls. Ifyllda fält på en träff skrivs inte över.
 * Träff är gata + ort, gata + postnummer, owner_email, email2/email3 eller owner_phone.
 * Varje träff är en indexerad fråga. Registret läses inte in.
 */
function flow_kontakt_ensure_from_fields(array $fields): string
{
    $id = trim((string) ($fields['contact_id'] ?? $fields['id'] ?? ''));
    if ($id !== '' && function_exists('flow_kontakt_get') && is_array(flow_kontakt_get($id))) {
        return $id;
    }
    $name = trim((string) ($fields['name'] ?? $fields['customer'] ?? $fields['customer_name'] ?? $fields['owner_name_1'] ?? ''));
    $name2 = trim((string) ($fields['name2'] ?? $fields['owner_name_2'] ?? ''));
    $street = trim((string) ($fields['address'] ?? $fields['street'] ?? ''));
    $postal = trim((string) ($fields['postal_code'] ?? $fields['postal'] ?? ''));
    $city = trim((string) ($fields['city'] ?? $fields['ort'] ?? ''));
    $extra = flow_kontakt_checked_extra($fields, $name, $name2);
    // «Spara ändå» (dubblett_ok=1) ska ge en ny kontakt. Annars återanvänds dubblettens rad och svaret pekar dit.
    $existing = (string) ($fields['dubblett_ok'] ?? '') === '1' ? '' : flow_kontakt_checked_existing_id($fields);
    if ($existing !== '') {
        flow_kontakt_fill_checked_extras($existing, $extra);

        return $existing;
    }

    return flow_kontakt_insert_checked($fields, $street, $name, $extra);
}

/**
 * Befintlig kontakt som en inskickning utan kontakt-id återanvänder: adress först, sedan kanal.
 * Tom sträng när den skulle skapa en ny. Skriver ingenting.
 */
function flow_kontakt_checked_existing_id(array $fields): string
{
    $name = trim((string) ($fields['name'] ?? $fields['customer'] ?? $fields['customer_name'] ?? $fields['owner_name_1'] ?? ''));
    $name2 = trim((string) ($fields['name2'] ?? $fields['owner_name_2'] ?? ''));
    $street = trim((string) ($fields['address'] ?? $fields['street'] ?? ''));
    $postal = trim((string) ($fields['postal_code'] ?? $fields['postal'] ?? ''));
    $city = trim((string) ($fields['city'] ?? $fields['ort'] ?? ''));
    $extra = flow_kontakt_checked_extra($fields, $name, $name2);
    $houseId = flow_kontakt_manual_house_id($street, $postal, $city);
    if ($houseId !== '') {
        return $houseId;
    }
    $key = '';
    if (function_exists('flow_norm_street_letter')) {
        $streetKeySrc = flow_norm_street_letter($street);
    } else {
        $streetKeySrc = $street;
    }
    if (function_exists('flow_kontakt_street_key')) {
        $key = flow_kontakt_street_key($streetKeySrc);
    }

    return flow_kontakt_checked_channel_id($name, (string) ($extra['email'] ?? ''), (string) ($extra['phone'] ?? ''), $key, $postal, $city);
}

/**
 * Ny kontakt som en enda upsert. Ingen genomläsning av registret.
 *
 * @param array<string, mixed> $fields
 * @param array<string, string> $extra
 */
function flow_kontakt_insert_checked(array $fields, string $street, string $name, array $extra): string
{
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$store instanceof FlowPdoContactStore || !function_exists('flow_kontakt_blank') || !function_exists('flow_kontakt_parse_address')) {
        return '';
    }
    if (function_exists('flow_kontakt_address_placeholder') && flow_kontakt_address_placeholder($street)) {
        $street = '';
    }
    if (function_exists('flow_norm_street_letter')) {
        $street = flow_norm_street_letter($street);
    }
    $parsed = flow_kontakt_parse_address($street);
    if ($parsed['street'] === '' && $street !== '') {
        $parsed['street'] = $street;
        $parsed['street_key'] = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($street) : '';
    }
    if ($parsed['postal'] === '' && trim((string) ($extra['postal_code'] ?? '')) !== '') {
        $parsed['postal'] = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) $extra['postal_code']) : trim((string) $extra['postal_code']);
    }
    if ($parsed['city'] === '') {
        $parsed['city'] = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name(trim((string) ($extra['city'] ?? ''))) : trim((string) ($extra['city'] ?? ''));
    } else {
        $parsed['city'] = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name((string) $parsed['city']) : (string) $parsed['city'];
    }
    if (function_exists('flow_kontakt_platform_name') && flow_kontakt_platform_name($name)) {
        $name = '';
    }
    if (function_exists('flow_kontakt_normalize_person_name')) {
        $norm = flow_kontakt_normalize_person_name($name, (string) $parsed['city']);
        $name = (string) ($norm['name'] ?? $name);
        if ($parsed['city'] === '' && (string) ($norm['city'] ?? '') !== '') {
            $parsed['city'] = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name((string) $norm['city']) : (string) $norm['city'];
        }
    }
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) ($extra['email'] ?? '')) : trim((string) ($extra['email'] ?? ''));
    if ($email !== '' && function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email)) {
        $email = '';
    }
    $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone((string) ($extra['phone'] ?? '')) : trim((string) ($extra['phone'] ?? ''));
    if ($phone !== '' && function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    $streetKey = (string) ($parsed['street_key'] ?? '');
    if (
        (function_exists('flow_kontakt_text_is_internal') && flow_kontakt_text_is_internal($name))
        || (function_exists('flow_kontakt_is_internal_place') && flow_kontakt_is_internal_place($streetKey, (string) $parsed['city']))
        || (function_exists('flow_kontakt_is_po_box') && flow_kontakt_is_po_box((string) $parsed['street']))
        || (function_exists('flow_kontakt_nonperson_name') && flow_kontakt_nonperson_name($name))
    ) {
        return '';
    }
    if ($name === '' && $email === '') {
        return '';
    }
    if ($streetKey === '' && $email === '' && $phone === '') {
        return '';
    }
    $hint = [
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'phone2' => (string) ($extra['phone2'] ?? ''),
        'street' => (string) $parsed['street'],
        'street_key' => $streetKey,
        'postal_code' => (string) $parsed['postal'],
        'city' => (string) $parsed['city'],
        'fastighetsbeteckning' => trim((string) ($extra['fastighetsbeteckning'] ?? '')),
        'company' => (string) ($fields['company'] ?? ''),
        'kind' => function_exists('flow_kontakt_company_name') && flow_kontakt_company_name($name) ? 'company' : 'person',
    ];
    $row = flow_kontakt_blank($hint);
    $ovrigt = trim((string) ($extra['ovrigt'] ?? ''));
    if ($ovrigt !== '') {
        $row['ovrigt'] = function_exists('mb_substr') ? mb_substr($ovrigt, 0, 4000, 'UTF-8') : substr($ovrigt, 0, 4000);
    }
    $row = flow_kontakt_apply_checked_extras($row, $extra);
    $slot = (string) ($fields['contact_person'] ?? '1');
    if ($slot === '2' && isset($row['owners'][1]) && is_array($row['owners'][1]) && isset($row['owners'][0]) && is_array($row['owners'][0])) {
        $row['owners'][0]['contact'] = false;
        $row['owners'][1]['contact'] = true;
        if (trim((string) ($row['owners'][1]['email'] ?? '')) === '') {
            $row['owners'][1]['email'] = (string) ($row['owners'][0]['email'] ?? '');
            $row['owners'][0]['email'] = '';
        }
        if (trim((string) ($row['owners'][1]['phone'] ?? '')) === '') {
            $row['owners'][1]['phone'] = (string) ($row['owners'][0]['phone'] ?? '');
            $row['owners'][0]['phone'] = '';
        }
    }
    if (function_exists('flow_idnr_normalize_row')) {
        $row = flow_idnr_normalize_row($row);
    }
    $id = trim((string) ($row['id'] ?? ''));
    if ($id === '') {
        return '';
    }
    $store->upsert($id, $row);
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }

    return $id;
}

/** @param array<string, string> $extra */
function flow_kontakt_fill_checked_extras(string $id, array $extra): void
{
    if ($id === '') {
        return;
    }
    $store = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$store instanceof FlowPdoContactStore) {
        return;
    }
    $row = $store->get($id);
    if (!is_array($row)) {
        return;
    }
    $next = flow_kontakt_apply_checked_extras($row, $extra);
    if (function_exists('flow_idnr_normalize_row')) {
        $next = flow_idnr_normalize_row($next);
    }
    $store->upsert($id, $next);
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget($id);
    }
}

/**
 * Fyller tomma fält på en rad. Ifyllda namn, mejl och telefoner ligger kvar.
 *
 * @param array<string, mixed> $row
 * @param array<string, string> $extra
 * @return array<string, mixed>
 */
function flow_kontakt_apply_checked_extras(array $row, array $extra): array
{
        $cleanMail = static function (string $value): string {
            return function_exists('flow_kontakt_email') ? flow_kontakt_email($value) : trim($value);
        };
        $cleanPhone = static function (string $value): string {
            return function_exists('flow_kontakt_phone') ? flow_kontakt_phone($value) : trim($value);
        };
        $haveName = function_exists('flow_kontakt_row_name') ? trim(flow_kontakt_row_name($row)) : '';
        $name = trim((string) ($extra['name'] ?? ''));
        $agree = $haveName === '' || $name === '' || !function_exists('flow_kontakt_party_names_agree') || flow_kontakt_party_names_agree($haveName, $name);
        if ($agree && function_exists('flow_kontakt_fill_owner_blanks')) {
            $row = flow_kontakt_fill_owner_blanks($row, [
                'name' => $name,
                'email' => (string) ($extra['email'] ?? ''),
                'phone' => (string) ($extra['phone'] ?? ''),
            ]);
        }
        $owners = is_array($row['owners'] ?? null) ? array_values($row['owners']) : [];
        $primary = is_array($owners[0] ?? null) ? $owners[0] : ['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => ''];
        $mails = [];
        foreach ([$primary['email'] ?? '', $row['email2'] ?? '', $row['email3'] ?? ''] as $have) {
            $have = $cleanMail((string) $have);
            if ($have !== '') {
                $mails[$have] = true;
            }
        }
        $incomingMails = [];
        foreach (['email', 'email2', 'email3'] as $key) {
            $mail = $cleanMail((string) ($extra[$key] ?? ''));
            if ($mail !== '' && !isset($mails[$mail]) && !in_array($mail, $incomingMails, true)) {
                $incomingMails[] = $mail;
            }
        }
        if ($incomingMails !== [] && trim((string) ($primary['email'] ?? '')) === '') {
            $primary['email'] = array_shift($incomingMails);
        }
        if ($incomingMails !== [] && trim((string) ($row['email2'] ?? '')) === '') {
            $row['email2'] = array_shift($incomingMails);
        }
        if ($incomingMails !== [] && trim((string) ($row['email3'] ?? '')) === '') {
            $row['email3'] = array_shift($incomingMails);
        }
        $phones = [];
        foreach ([$primary['phone'] ?? '', $row['phone2'] ?? ''] as $have) {
            $have = $cleanPhone((string) $have);
            if ($have !== '') {
                $phones[$have] = true;
            }
        }
        $incomingPhones = [];
        foreach (['phone', 'phone2'] as $key) {
            $phone = $cleanPhone((string) ($extra[$key] ?? ''));
            if ($phone !== '' && !isset($phones[$phone]) && !in_array($phone, $incomingPhones, true)) {
                $incomingPhones[] = $phone;
            }
        }
        if ($incomingPhones !== [] && trim((string) ($primary['phone'] ?? '')) === '') {
            $primary['phone'] = array_shift($incomingPhones);
        }
        if ($incomingPhones !== [] && trim((string) ($row['phone2'] ?? '')) === '') {
            $row['phone2'] = array_shift($incomingPhones);
        }
        $name2 = trim((string) ($extra['name2'] ?? ''));
        if (!$agree && $name !== '' && $name2 === '') {
            $name2 = $name;
        }
        $second = is_array($owners[1] ?? null) ? $owners[1] : null;
        $secondName = trim((string) ($second['name'] ?? ''));
        if ($name2 !== '' && $secondName === '' && !($haveName !== '' && function_exists('flow_kontakt_party_names_agree') && flow_kontakt_party_names_agree($haveName, $name2))) {
            $second = [
                'name' => $name2,
                'personnummer' => '',
                'contact' => false,
                'email' => '',
                'phone' => '',
            ];
        }
        $owners[0] = $primary;
        if (is_array($second)) {
            $owners[1] = $second;
        }
        $row['owners'] = $owners;
        $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($extra['postal_code'] ?? '')) : trim((string) ($extra['postal_code'] ?? ''));
        $city = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name((string) ($extra['city'] ?? '')) : trim((string) ($extra['city'] ?? ''));
        $streetIn = trim((string) ($extra['street'] ?? $extra['address'] ?? ''));
        if (function_exists('flow_kontakt_fill_blanks') && ($streetIn !== '' || $postal !== '' || $city !== '')) {
            $row = flow_kontakt_fill_blanks($row, [
                'street' => $streetIn,
                'postal_code' => $postal,
                'city' => $city,
            ]);
        }
        if (trim((string) ($row['postal_code'] ?? '')) === '' && $postal !== '') {
            $row['postal_code'] = $postal;
        }
        if (trim((string) ($row['city'] ?? '')) === '' && $city !== '') {
            $row['city'] = $city;
        }
        $fast = trim((string) ($extra['fastighetsbeteckning'] ?? ''));
        if ($fast !== '' && trim((string) ($row['fastighetsbeteckning'] ?? '')) === '') {
            $row['fastighetsbeteckning'] = function_exists('mb_substr') ? mb_substr($fast, 0, 120, 'UTF-8') : substr($fast, 0, 120);
        }
        $note = trim((string) ($extra['ovrigt'] ?? ''));
        if ($note !== '' && trim((string) ($row['ovrigt'] ?? '')) === '') {
            $row['ovrigt'] = function_exists('mb_substr') ? mb_substr($note, 0, 4000, 'UTF-8') : substr($note, 0, 4000);
        }
        $storePnr = static function (string $raw): string {
            if ($raw === '' || !function_exists('flow_kontakt_pnr_store')) {
                return '';
            }
            $stored = flow_kontakt_pnr_store($raw);
            if ($stored === '' && function_exists('flow_kontakt_pnr_is_masked') && !flow_kontakt_pnr_is_masked($raw)) {
                throw new InvalidArgumentException('Personnumret är ogiltigt.');
            }

            return $stored;
        };
        $pnr1 = $storePnr(trim((string) ($extra['owner_pnr_1'] ?? '')));
        if ($pnr1 !== '' && trim((string) ($primary['personnummer'] ?? '')) === '') {
            $primary['personnummer'] = $pnr1;
            $owners[0] = $primary;
        }
        $pnr2 = $storePnr(trim((string) ($extra['owner_pnr_2'] ?? '')));
        if ($pnr2 !== '') {
            if (!isset($owners[1]) || !is_array($owners[1])) {
                throw new InvalidArgumentException('Skriv namn på ägaren.');
            }
            if (trim((string) ($owners[1]['personnummer'] ?? '')) === '') {
                $owners[1]['personnummer'] = $pnr2;
            }
        }
        $row['owners'] = $owners;

        return $row;
}

/** @return array<string, string> */
function flow_kontakt_fill_for_form(array $row): array
{
    $name = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($row) : '';
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';

    return [
        'contact_id' => trim((string) ($row['id'] ?? '')),
        'customer' => $name,
        'email' => $email,
        'phone' => $phone,
        'address' => trim((string) ($row['street'] ?? '')),
        'city' => trim((string) ($row['city'] ?? '')),
        'postal' => trim((string) ($row['postal_code'] ?? '')),
    ];
}

/**
 * Annan kontakt i samma tenant med samma normaliserade e-post (primär, e-post 2/3 eller ägare).
 * Null när ingen finns eller adressen är spärrad. Ett indexerat uppslag när index finns.
 *
 * @return array{id:string,name:string}|null
 */
function flow_kontakt_email_holder(string $email, string $exceptId = ''): ?array
{
    $norm = flow_kontakt_email($email);
    if ($norm === '' || flow_kontakt_address_blocked($norm)) {
        return null;
    }
    $sql = flow_kontakter_pdo_store();
    $ids = $sql instanceof FlowPdoContactStore ? $sql->candidateIds($norm, '', '') : null;
    $rows = $ids !== null ? $sql->getMany($ids) : flow_kontakter_load();
    foreach ($rows as $id => $row) {
        if ((string) $id === $exceptId || !is_array($row)) {
            continue;
        }
        if (in_array($norm, flow_kontakt_row_email_keys($row), true)) {
            return ['id' => (string) $id, 'name' => flow_kontakt_row_name($row)];
        }
    }

    return null;
}

function flow_kontakt_checked_save(array $input): array
{
    // Samma e-post ska vara en kontakt. Varna alltid före sparning när en annan kontakt har adressen (#1346):
    // «samma efternamn» räckte tidigare för att tyst återanvända raden och lägga det nya namnet som Ägare 2.
    // «Spara ändå» skickar dubblett_ok=1. Redigering av kontakten själv (id) varnar inte mot sig själv.
    $own = trim((string) ($input['contact_id'] ?? $input['id'] ?? ''));
    // Samla träffarna (olika kontakter per adress): visa den första och ange hur många fler, så dialogen kan säga det.
    $holders = [];
    foreach (['email', 'email2', 'email3'] as $key) {
        $h = flow_kontakt_email_holder((string) ($input[$key] ?? ''), $own);
        if ($h !== null) {
            $holders[$h['id']] = $h;
        }
    }
    if ($holders !== [] && (string) ($input['dubblett_ok'] ?? '') !== '1') {
        $holder = reset($holders);
        $holder['more'] = count($holders) - 1;

        return ['saved' => false, 'dubblett' => $holder];
    }
    $id = flow_kontakt_ensure_from_fields($input);
    if ($id === '' || !function_exists('flow_kontakt_get')) {
        throw new InvalidArgumentException('Skriv e-post eller gata och nummer.');
    }
    $row = flow_kontakt_get($id);
    if (!is_array($row)) {
        throw new InvalidArgumentException('Kontakten kunde inte sparas.');
    }
    $public = function_exists('flow_kontakt_public') ? flow_kontakt_public($row) : $row;
    $public['fill'] = flow_kontakt_fill_for_form($row);
    $public['saved'] = true;

    return $public;
}

function flow_kontakt_create_dialog(string $returnTo, bool $openNow = false): string
{
    $returnTo = in_array($returnTo, ['kontakter', 'booking', 'reminder'], true) ? $returnTo : 'kontakter';
    $company = function_exists('flow_selected_company') ? flow_selected_company() : flow_company_fallback();
    $action = function_exists('flow_url') ? flow_url('index.php?p=' . ($returnTo === 'booking' ? 'bookings' : ($returnTo === 'reminder' ? 'reminders' : 'kontakter'))) : 'index.php';
    $csrf = function_exists('flow_csrf_field') ? flow_csrf_field() : '';
    $html = '<dialog class="kontakt-skapa" data-kontakt-skapa data-return="' . e($returnTo) . '"' . ($openNow ? ' data-open-now="1"' : '') . '>';
    $html .= '<form class="kontakt-skapa-form" method="post" action="' . e($action) . '" data-js="kontakt-skapa-form">';
    $html .= $csrf;
    $html .= '<input type="hidden" name="company" value="' . e($company) . '">';
    $core = function_exists('flow_copy_core') && flow_copy_core();
    if ($core) {
        require_once __DIR__ . '/ikk_ui.php';
    }
    $bransch = !$core || flow_ikk_bransch_on();
    $html .= '<h2>' . ($core ? 'Ny kontakt' : 'Skapa kontakt') . '</h2>';
    // Kärnkund: fritext + Läs av som en hopfälld rad (bara synlighet, samma tolkning).
    $html .= $core ? '<details class="kontakt-paste"><summary>Klistra in fritext</summary>' : '';
    $html .= '<label class="field"><span>Klistra in fritext</span>';
    $html .= '<textarea data-js="kontakt-blob" rows="8" placeholder="Klistra in fritext"></textarea></label>';
    $html .= '<p class="kontakt-skapa-actions"><button type="button" class="btn" data-js="kontakt-read">Läs av</button></p>';
    $html .= $core ? '</details>' : '';
    $html .= '<p class="kontakt-skapa-note" data-js="kontakt-uncertain" hidden></p>';
    $html .= '<label class="field"><span>' . ($core ? 'Namn' : 'Ägare 1') . '</span><input type="text" name="owner_name_1" autocomplete="name" maxlength="120"></label>';
    if ($bransch) {
        $html .= '<label class="field"><span>Personnummer</span><input type="text" name="owner_pnr_1" autocomplete="off" inputmode="numeric" maxlength="20"></label>';
    }
    $html .= '<label class="field"><span>' . ($core ? 'Namn 2' : 'Ägare 2') . '</span><input type="text" name="owner_name_2" autocomplete="name" maxlength="120"></label>';
    if ($bransch) {
        $html .= '<label class="field"><span>Personnummer</span><input type="text" name="owner_pnr_2" autocomplete="off" inputmode="numeric" maxlength="20"></label>';
    }
    $html .= '<p class="reminder-create-label">Kontaktperson</p>';
    $html .= '<div class="chips" role="radiogroup" aria-label="Kontaktperson">';
    $html .= '<label class="chip-opt"><input type="radio" name="contact_person" value="1" checked><span>' . ($core ? 'Namn 1' : 'Ägare 1') . '</span></label>';
    $html .= '<label class="chip-opt"><input type="radio" name="contact_person" value="2"><span>' . ($core ? 'Namn 2' : 'Ägare 2') . '</span></label>';
    $html .= '</div>';
    $html .= '<label class="field"><span>Mobil</span><input type="tel" name="phone" autocomplete="tel" inputmode="tel" maxlength="32"></label>';
    $html .= '<label class="field"><span>Mobil 2</span><input type="tel" name="phone2" autocomplete="off" inputmode="tel" maxlength="32"></label>';
    $html .= '<label class="field"><span>E-post</span><input type="email" name="email" autocomplete="email" inputmode="email" maxlength="191"></label>';
    $html .= '<label class="field"><span>E-post 2</span><input type="email" name="email2" autocomplete="off" inputmode="email" maxlength="191"></label>';
    $html .= '<label class="field"><span>E-post 3</span><input type="email" name="email3" autocomplete="off" inputmode="email" maxlength="191"></label>';
    $html .= '<label class="field"><span>Gata och nummer</span><input type="text" name="street" autocomplete="street-address" maxlength="200"></label>';
    $html .= '<label class="field"><span>Postnummer</span><input type="text" name="postal_code" inputmode="numeric" autocomplete="postal-code" maxlength="6"></label>';
    $html .= '<label class="field"><span>Ort</span><input type="text" name="city" autocomplete="address-level2" maxlength="80"></label>';
    if ($bransch) {
        $html .= '<label class="field"><span>Fastighetsbeteckning</span><input type="text" name="fastighetsbeteckning" maxlength="120"></label>';
    }
    $html .= '<label class="field"><span>Övrigt</span><textarea name="ovrigt" rows="3" maxlength="4000"></textarea></label>';
    $html .= '<p class="field-error" data-js="kontakt-error" role="alert" hidden></p>';
    $html .= '<div class="kontakt-skapa-actions">';
    $html .= '<button type="button" class="btn btn-ghost" data-js="kontakt-close">Avbryt</button>';
    $html .= '<button type="submit" class="btn" data-js="kontakt-save">Spara</button>';
    $html .= '</div></form>';
    $html .= '</dialog>';
    $html .= '<script>(function(){window.flowKontaktOpen=function(ev){if(ev){if(ev.preventDefault){ev.preventDefault();}if(ev.stopPropagation){ev.stopPropagation();}}var d=document.querySelector("[data-kontakt-skapa]");if(!d||!d.showModal||d.open){return;}var err=d.querySelector("[data-js=\\"kontakt-error\\"]");if(err){err.hidden=true;err.textContent="";}d.showModal();};if(document.querySelector("[data-kontakt-skapa][data-open-now=\\"1\\"]")){window.flowKontaktOpen();}})();</script>';

    return $html;
}

function flow_kontakt_plus_button(): string
{
    return '<button type="button" class="kontakt-plus" onclick="flowKontaktOpen(event)" data-js="kontakt-open" aria-label="Skapa kontakt">+</button>';
}
