<?php

declare(strict_types=1);

/**
 * Anteckningens rader, länkar, ärendets ursprung och telefonnummer.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_find_emails(string $text): array
{
    if ($text === '' || !preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text, $matches)) {
        return [];
    }
    $out = [];
    foreach ($matches[0] as $email) {
        $key = function_exists('mb_strtolower') ? mb_strtolower($email, 'UTF-8') : strtolower($email);
        if (!isset($out[$key])) {
            $out[$key] = $email;
        }
    }
    return array_values($out);
}

function flow_mailto_href(string $email): string
{
    $email = flow_reminder_email_address($email);
    return $email === '' ? '' : 'mailto:' . $email;
}

/**
 * Tel / E-post / Adress i anteckningen. Tomma etiketter och «mail:»-länken räknas inte.
 * Bara ett riktigt nummer, en e-postadress eller en adressrad.
 *
 * @return array{phone:string,email:string,address:string}
 */
function flow_reminder_note_labeled_values(string $note): array
{
    $out = ['phone' => '', 'email' => '', 'address' => ''];
    if ($note === '' || preg_match_all('/(Tel|E-post|Adress)\s*:\s*(.*?)(?=\s*(?:Tel|E-post|Adress)\s*:|\s*mail:\s*https?:\/\/|$)/imu', $note, $matches, PREG_SET_ORDER) < 1) {
        return $out;
    }
    foreach ($matches as $row) {
        $label = function_exists('mb_strtolower') ? mb_strtolower((string) $row[1], 'UTF-8') : strtolower((string) $row[1]);
        $val = trim((string) $row[2]);
        $val = preg_replace('/,\s*Sverige\s*$/iu', '', $val) ?? $val;
        $val = trim($val, " \t\n\r,");
        if ($val === '' || preg_match('/^mail:\s*https?:\/\//iu', $val) === 1) {
            continue;
        }
        if ($label === 'tel' && $out['phone'] === '') {
            $phones = flow_find_phones($val);
            if ($phones !== []) {
                $out['phone'] = $phones[0];
            }
        } elseif ($label === 'e-post' && $out['email'] === '') {
            $email = flow_reminder_email_address($val);
            if ($email !== '') {
                $out['email'] = $email;
            }
        } elseif ($label === 'adress' && $out['address'] === '') {
            $out['address'] = $val;
        }
    }
    return $out;
}

/** Etikett utan värde, dubblett som redan ligger i ett fält, eller bara inkorgslänken. */
function flow_reminder_label_line_is_droppable(string $line): bool
{
    if (preg_match_all('/(Tel|E-post|Adress)\s*:\s*(.*?)(?=\s*(?:Tel|E-post|Adress)\s*:|\s*mail:\s*https?:\/\/|$)/imu', $line, $matches, PREG_SET_ORDER) < 1) {
        return preg_match('/mail:\s*https?:\/\/\S*inkorg/iu', $line) === 1;
    }
    foreach ($matches as $row) {
        $label = function_exists('mb_strtolower') ? mb_strtolower((string) $row[1], 'UTF-8') : strtolower((string) $row[1]);
        $val = trim((string) $row[2]);
        $val = preg_replace('/,\s*Sverige\s*$/iu', '', $val) ?? $val;
        $val = trim($val, " \t\n\r,");
        if ($val === '' || preg_match('/^mail:\s*https?:\/\//iu', $val) === 1) {
            continue;
        }
        if ($label === 'tel' && flow_find_phones($val) !== []) {
            continue;
        }
        if ($label === 'e-post' && flow_reminder_email_address($val) !== '') {
            continue;
        }
        if ($label === 'adress') {
            continue;
        }
        return false;
    }
    return true;
}

/** En egen rad «mail:» plus inkorgsadress. Den länkar ett ärende och får stå kvar i anteckningen. */
function flow_reminder_note_is_mail_link(string $line): bool
{
    return preg_match('/^\s*mail:\s*https?:\/\/(?:www\.)?flow\.eu\/\S*?p=inkorg(?:&|&amp;)id=[A-Za-z0-9_%.\-]+\s*$/iu', trim($line)) === 1;
}

/** Tar bort flyttade eller tomma etiketter. En egen mail-rad står kvar. Övrig text står kvar. */
function flow_reminder_note_without_moved_labels(string $note): string
{
    $lines = preg_split("/\r\n|\n|\r/", $note) ?: [];
    $keep = [];
    foreach ($lines as $line) {
        if (flow_reminder_note_is_mail_link($line)) {
            $keep[] = trim($line);
            continue;
        }
        if (preg_match('/(?:Tel|E-post|Adress)\s*:|mail:\s*https?:\/\/\S*inkorg/iu', $line) === 1 && flow_reminder_label_line_is_droppable($line)) {
            $rest = preg_replace('/(?:Tel|E-post|Adress)\s*:\s*(?:(?!(?:Tel|E-post|Adress)\s*:|mail:\s*https?:).)*/iu', ' ', $line) ?? $line;
            $rest = preg_replace('/\s*mail:\s*https?:\/\/(?:www\.)?flow\.eu\/\S*?p=inkorg(?:&|&amp;)id=[A-Za-z0-9_%.\-]+/iu', ' ', $rest) ?? $rest;
            $rest = preg_replace('/,\s*Sverige\b/iu', '', $rest) ?? $rest;
            $rest = trim(preg_replace('/\s{2,}/', ' ', $rest) ?? $rest, " \t,");
            if ($rest === '') {
                continue;
            }
            $keep[] = $rest;
            continue;
        }
        $line = preg_replace('/\s*mail:\s*https?:\/\/(?:www\.)?flow\.eu\/\S*?p=inkorg(?:&|&amp;)id=[A-Za-z0-9_%.\-]+/iu', ' ', $line) ?? $line;
        $keep[] = rtrim($line);
    }
    $text = trim(implode("\n", $keep));
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
}

/** Anteckning som visas. E-post och inkorgslänken har egna rader, så de tas ur texten. */
function flow_reminder_view_note(string $note): string
{
    if (function_exists('flow_text_drop_duplicate_via_lines')) {
        $note = flow_text_drop_duplicate_via_lines($note);
    }
    if ($note === '') {
        return '';
    }
    // Samma resultat som radloopen när ingen etikett eller inkorgsrad finns.
    if (stripos($note, 'Tel') === false && stripos($note, 'E-post') === false && stripos($note, 'Adress') === false && stripos($note, 'mail:') === false) {
        if (!str_contains($note, "\r") && !str_contains($note, "\n\n\n")) {
            return trim($note);
        }
        $text = str_replace(["\r\n", "\r"], ["\n", "\n"], $note);
        $text = preg_replace("/\n{3,}/", "\n\n", trim($text)) ?? trim($text);

        return trim($text);
    }
    $lines = preg_split("/\r\n|\n|\r/", $note) ?: [];
    $keep = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*(?:Tel|E-post|Adress)\s*:/iu', $line) === 1) {
            continue;
        }
        if (preg_match('/^\s*mail:\s*https?:\/\/flow\.eu\/index\.php\?p=inkorg&id=/iu', $line) === 1) {
            continue;
        }
        $keep[] = $line;
    }
    $text = trim(implode("\n", $keep));
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
}

/**
 * http/https i anteckningen blir länkar. Övrig text är escapad.
 * javascript: och taggar blir text.
 */
function flow_reminder_note_html(string $note): string
{
    $escaped = htmlspecialchars(flow_reminder_view_note($note), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($escaped === '' || stripos($escaped, 'http') === false) {
        return $escaped;
    }
    $linked = preg_replace_callback(
        '~https?://[^\s<]+~i',
        static function (array $m): string {
            $url = htmlspecialchars_decode($m[0], ENT_QUOTES);
            $url = rtrim($url, '.,);');
            if (preg_match('#^https?://#i', $url) !== 1) {
                return $m[0];
            }
            $safe = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return '<a href="' . $safe . '">' . $safe . '</a>';
        },
        $escaped
    );
    return is_string($linked) ? $linked : $escaped;
}

/** Direktlänk till kontakten när påminnelsen har contact_id. */
function flow_reminder_contact_link_html(array $row): string
{
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '') {
        return '';
    }
    $href = flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $id]));
    return '<a class="item-kontakt" href="' . e($href) . '">Kontakt</a>';
}

function flow_reminder_inkorg_link_html(array $row): string
{
    $tid = trim((string) ($row['thread_id'] ?? ''));
    if ($tid === '') {
        $tid = flow_reminder_thread_from_text(flow_reminder_notes_text($row));
    }
    $href = flow_reminder_case_href($tid);
    if ($href === '') {
        return '';
    }
    $href = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<a class="item-inkorg" href="' . $href . '">Öppna ärendet</a>';
}

/**
 * Länk till ärendet i inkorgen. Relativ när förfrågan redan kommer från kundens egen domän
 * (eller saknar Host). På den delade värden (app.example.com) blir den absolut https mot
 * kundens första egna värd ur tenant_domains. app.example.com canonicaliseras till https://app.example.com.
 * Saknas egen domän blir den relativ, aldrig en gissad värd. $ownHosts stubbar värdnamnen i tester.
 */
function flow_reminder_case_href(string $tid, ?array $ownHosts = null): string
{
    if ($tid === '' || preg_match('/^[A-Za-z0-9_%.\-]+$/', $tid) !== 1) {
        return '';
    }
    $path = flow_url('index.php?p=inkorg&id=' . rawurlencode($tid));
    $origin = flow_reminder_case_origin($ownHosts);

    return $origin === '' ? $path : $origin . $path;
}

/** Https-bas för kundens egen domän när förfrågan ligger på den delade värden, annars ''. Cachas per request. */
function flow_reminder_case_origin(?array $ownHosts = null): string
{
    static $cached = null;
    if ($ownHosts === null && is_string($cached)) {
        return $cached;
    }
    if (!function_exists('flow_public_host_normalize')) {
        require_once dirname(__DIR__) . '/public_host.php';
    }
    $origin = '';
    $host = flow_public_host_normalize(strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? ''))));
    if ($host !== '' && flow_reminder_host_is_shared($host)) {
        $candidates = $ownHosts ?? (function_exists('flow_integ_own_hosts') ? flow_integ_own_hosts() : []);
        foreach ($candidates as $candidate) {
            $name = flow_public_host_normalize((string) $candidate);
            if ($name === '' || flow_reminder_host_is_shared_name($name) || flow_public_host_is_mail_only($name)) {
                continue;
            }
            $origin = flow_public_allowlist()[$name] ?? 'https://' . $name;
            break;
        }
    }
    if ($ownHosts === null) {
        $cached = $origin;
    }

    return $origin;
}

function flow_reminder_host_is_shared(string $host): bool
{
    if (function_exists('flow_host_is_shared')) {
        return flow_host_is_shared($host);
    }

    return flow_reminder_host_is_shared_name($host);
}

function flow_reminder_host_is_shared_name(string $name): bool
{
    return defined('FLOW_SHARED_HOSTS') && in_array($name, FLOW_SHARED_HOSTS, true);
}

/**
 * Anteckningen som sparas. Tomma etiketter och värden som flyttats till fält tas bort.
 * Text som inte är telefon, e-post eller adress får stå kvar.
 */
function flow_reminder_restore_hidden_lines(string $previous, ?string $next): ?string
{
    $text = trim((string) $next);
    $lines = preg_split("/\r\n|\n|\r/", $previous) ?: [];
    $keep = [];
    foreach ($lines as $line) {
        $trim = trim($line);
        if ($trim === '') {
            continue;
        }
        if (preg_match('/(?:Tel|E-post|Adress)\s*:|mail:\s*https?:\/\/\S*inkorg/iu', $trim) !== 1) {
            continue;
        }
        if (flow_reminder_label_line_is_droppable($trim)) {
            continue;
        }
        if ($text !== '' && str_contains($text, $trim)) {
            continue;
        }
        $keep[] = $trim;
    }
    if ($keep !== []) {
        $text = trim($text . "\n" . implode("\n", $keep));
    }
    $text = flow_reminder_note_without_moved_labels($text);
    return $text === '' ? null : $text;
}

function flow_find_phones(string $text): array
{
    if ($text === '') {
        return [];
    }
    $pattern = '/(?<!\d)(?:\+|00\s*)?46[\s\-.]*\d(?:[\s\-.]*\d){7,11}|(?<!\d)0[1-9](?:[\s\-.]*\d){6,11}(?!\d)/u';
    if (!preg_match_all($pattern, $text, $matches)) {
        return [];
    }
    $found = [];
    $seen = [];
    foreach ($matches[0] as $raw) {
        $raw = trim($raw);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            continue;
        }
        if (isset($seen[$digits])) {
            continue;
        }
        $seen[$digits] = true;
        $found[] = $raw;
    }
    return $found;
}

function flow_phone_href_number(string $phone): string
{
    $norm = flow_norm_phone($phone);
    if ($norm !== '') {
        return $norm;
    }
    $digits = preg_replace('/[^\d+]/', '', trim($phone)) ?? '';
    if (str_starts_with($digits, '00')) {
        $digits = '+' . substr($digits, 2);
    }
    if (str_starts_with($digits, '+')) {
        return '+' . (preg_replace('/\D/', '', $digits) ?? '');
    }
    $only = preg_replace('/\D/', '', $digits) ?? '';
    if (str_starts_with($only, '46') && strlen($only) >= 10) {
        return '+' . $only;
    }
    if (str_starts_with($only, '0') && strlen($only) >= 8) {
        return '+46' . substr($only, 1);
    }
    return $only;
}

/** Påminnelsens telefon: sparas alltid (svenskt +46 utan nolla, övrigt rensat). Null bara när det inte finns några siffror. */
/** Påminnelsens telefon från formulär: ingen textextraktion, bara lagringsformen. */
function flow_normalize_reminder_phone(mixed $value): ?string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }
    return flow_normalize_phone_store($raw);
}

/** Telefon ur fri text (mejl, webshop, lead): första svenska numret i texten, sedan lagringsformen. */
function flow_reminder_phone_from_text(mixed $value): ?string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }
    $span = function_exists('flow_phone_swedish_span') ? flow_phone_swedish_span($raw) : '';
    return flow_normalize_phone_store($span !== '' ? $span : $raw);
}
