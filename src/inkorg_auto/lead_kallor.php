<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, utskickstak, plattformsval och rensning av leadtext (etiketter, spårning, adress i ämnet).
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_auto_quote_is_automatic(array $opts): bool
{
    if (empty($opts['automatic'])) {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_AUTO_SELFTEST'])) {
        return false;
    }
    if (trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '')) !== '') {
        return false;
    }
    return true;
}

/** Vem som skickade en manuell offert. Tom sträng när utskicket är automatiskt. */
function flow_auto_quote_sender_label(array $opts): string
{
    if (flow_auto_quote_is_automatic($opts)) {
        return '';
    }
    $name = function_exists('flow_inkorg_me') ? trim(flow_inkorg_me()) : '';
    if ($name !== '' && strcasecmp($name, 'personal') !== 0) {
        return $name;
    }
    if (function_exists('flow_inbox_sent_actor')) {
        return flow_inbox_sent_actor('manual');
    }

    return 'hook';
}

/** «automatiskt» eller «manuellt av Namn». */
function flow_auto_quote_sent_how(array $opts): string
{
    if (flow_auto_quote_is_automatic($opts)) {
        return 'automatiskt';
    }
    $who = flow_auto_quote_sender_label($opts);

    return $who !== '' ? 'manuellt av ' . $who : 'manuellt';
}

function flow_auto_send_cap_key(string $rcpt): string
{
    return hash('sha256', mb_strtolower(trim($rcpt)));
}

/** Tom sträng = under taket. Annars orsaken som håller utskicket. */
function flow_auto_send_cap_why(string $rcpt): string
{
    if (flow_inkorg_side_sql()) {
        try {
            return flow_inkorg_side_cap_why($rcpt);
        } catch (Throwable) {
            return 'taket för automatiska offerter kunde inte läsas';
        }
    }
    $path = flow_inkorg_dir() . '/auto-send-cap.json';
    $d = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    $sends = is_array($d) ? (array) ($d['sends'] ?? []) : [];
    return flow_auto_send_cap_why_in($sends, $rcpt, time());
}

function flow_auto_send_cap_why_in(array $sends, string $rcpt, int $now): string
{
    $set = flow_auto_settings();
    $hour = 0;
    $day = 0;
    $key = flow_auto_send_cap_key($rcpt);
    foreach ($sends as $row) {
        if (!is_array($row)) {
            continue;
        }
        $at = (int) ($row['at'] ?? 0);
        if ($at <= 0) {
            continue;
        }
        if ($at >= $now - 3600) {
            $hour++;
        }
        if ($at >= $now - 86400) {
            $day++;
        }
        if ((string) ($row['rcpt'] ?? '') === $key && $at >= $now - flow_auto_offer_window_days() * 86400) {
            return 'den här adressen har redan fått en automatisk offert de senaste ' . flow_auto_offer_window_days() . ' dagarna';
        }
    }
    if ($hour >= (int) $set['per_hour']) {
        return 'taket för automatiska offerter är nått (' . (int) $set['per_hour'] . ' per timme)';
    }
    if ($day >= (int) $set['per_day']) {
        return 'taket för automatiska offerter är nått (' . (int) $set['per_day'] . ' per dygn)';
    }
    return '';
}

// flow_auto_send_cap_record står kvar i fasaden src/inkorg_auto.php (pensionerad JSON-reserv auto-send-cap.json, no-new-json).

function flow_lead_platform_lead_only(string $from): string
{
    $email = mb_strtolower(trim($from));
    $dom = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    if (isset($GLOBALS['_FLOW_LEAD_PLATFORM_ONLY']) && is_array($GLOBALS['_FLOW_LEAD_PLATFORM_ONLY']) && array_key_exists($dom, $GLOBALS['_FLOW_LEAD_PLATFORM_ONLY'])) {
        return (string) $GLOBALS['_FLOW_LEAD_PLATFORM_ONLY'][$dom];
    }
    $hit = '';
    foreach (flow_lead_platforms() as $p) {
        if ($dom === $p || str_ends_with($dom, '.' . $p)) {
            $hit = $p;
            break;
        }
    }
    $GLOBALS['_FLOW_LEAD_PLATFORM_ONLY'][$dom] = $hit;

    return $hit;
}

function flow_lead_platform(string $from): string
{
    $lead = flow_lead_platform_lead_only($from);
    if ($lead !== '') {
        return $lead;
    }
    return flow_lead_store_sender($from);
}

/** HTML-avisering (Leadkit m.fl.) blir rader så namn, e-post, telefon och adress kan läsas. */
function flow_lead_customer_plain(string $body): string
{
    // Tak före all regex: leadfält ryms i 100 000 tecken, en flera-MB-kropp ska inte regexas (php_fatal 98 s, 27/11).
    if (strlen($body) > 100000) {
        $body = function_exists('mb_strcut') ? mb_strcut($body, 0, 100000, 'UTF-8') : substr($body, 0, 100000);
    }
    $body = flow_auto_llm_utf8(str_replace("\r", '', $body));
    // \b räknar «p.» som tagg-slut: «Namn <p.x@example.test>» är ingen HTML. Kräv blanksteg, > eller / efter taggnamnet.
    if (preg_match('/<(?:html|body|div|p|br|table|td|tr|span|a|b|strong|label)(?=[\s>\/])/i', $body)) {
        // Fält i varsin span («Namn: …</span><span>Adress: …») ska inte klistras ihop till en rad.
        if (preg_match('/(?:intresse|namn|adress|telefon|e-?post|postnummer|ort)\s*[:：]|>\s*(?:namn|adress|telefon|e-?post|postnummer|postnr)\s*<\/\s*(?:span|strong|b|label)\s*>/iu', $body) === 1) {
            $body = preg_replace('/<\/\s*(?:span|strong|b|label)\s*>/i', "\n", $body) ?? $body;
        }
        $body = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $body) ?? $body;
        $body = preg_replace('/<\/\s*(?:p|div|tr|h[1-6]|li)\s*>/i', "\n", $body) ?? $body;
        $body = preg_replace('/<\/\s*t[dh]\s*>/i', "\n", $body) ?? $body;
        $body = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    // NBSP (U+00A0) först till vanligt blanksteg, sedan billig byte-regex utan /u.
    return (string) preg_replace('/[ \t]+/', ' ', str_replace("\xC2\xA0", ' ', $body));
}

/**
 * Meddelandets läsbara text, härledd en gång för intag, repair och diagnos:
 * body_text om den finns, annars HTML-kroppen via flow_inkorg_html_to_text (style/script bort, <br>/<p>/<td> blir rader, entiteter avkodas).
 */
function flow_lead_msg_text(array $msg): string
{
    $raw = (string) ($msg['body'] ?? '');
    $text = (string) ($msg['body_text'] ?? '');
    if (trim($text) !== '' && $text !== $raw) {
        return trim(flow_lead_customer_plain($text));
    }
    if (trim($raw) === '' || !function_exists('flow_inkorg_html_to_text')) {
        return '';
    }
    $plain = flow_inkorg_html_to_text(strlen($raw) > 100000 ? substr($raw, 0, 100000) : $raw);

    return trim(str_replace("\t", "\n", $plain));
}

/** Etiketter som får kapas bort när flera fält ligger på samma rad. */
function flow_lead_form_cut_labels(): string
{
    return 'för- och efternamn|fullständigt namn|gatuadress|postadress|telefonnummer|mobilnummer|mobiltelefon|e-?postadress|e-?post|e-?mail|postnummer|postnr|postal code|zip code|zip|postort|förnamn|efternamn|first name|last name|intresse|adress|address|street|telefon|mobil|phone|email|mail|namn|name|tel|ort|stad|city|kommun|gata|produkt|product';
}

/** Mandrill och liknande spårningslänkar i «<https://…>» får inte räknas in i fältets längd. */
function flow_lead_strip_tracking_urls(string $value): string
{
    $value = preg_replace('/(?:&lt;|<)\s*https?:\/\/[^>\s]*?(?:&gt;|>)/iu', ' ', $value) ?? $value;
    $value = preg_replace('/https?:\/\/\S+/iu', ' ', $value) ?? $value;
    $value = trim($value, " <>");

    return trim(preg_replace('/[ \t]+/u', ' ', $value) ?? $value);
}

/**
 * Partnerns sidfot är inte kundens adress.
 * Klipp vid HemSol Group AB, ett [Hemsol]-block eller en Org.nr-rad.
 */
function flow_lead_drop_partner_footer(string $body): string
{
    $lines = preg_split("/\n/", str_replace("\r", '', $body)) ?: [];
    $kept = [];
    foreach ($lines as $line) {
        $trim = trim((string) $line);
        if (preg_match('/HemSol\s+Group\s+AB/iu', $trim) === 1
            || preg_match('/^\[Hemsol\]/iu', $trim) === 1
            || preg_match('/^Org\.?\s*nr\b/iu', $trim) === 1) {
            break;
        }
        $kept[] = $line;
    }

    return implode("\n", $kept);
}

function flow_lead_town_key(string $city): string
{
    $city = mb_strtolower(trim($city));
    $city = strtr($city, ['ö' => 'o', 'ä' => 'a', 'å' => 'a', 'é' => 'e', 'ü' => 'u']);
    return preg_replace('/[^a-z0-9]/', '', $city) ?? '';
}

function flow_lead_town_is_orebro(string $city): bool
{
    return flow_lead_town_key($city) === 'orebro';
}

/** HemSols kontor, inte kundens gata. */
function flow_lead_is_hemsol_office(string $addr): bool
{
    $fold = flow_lead_town_key($addr);
    if (!str_contains($fold, 'drottninggatan')) {
        return false;
    }

    return preg_match('/111\s*51/', $addr) === 1 || str_contains($fold, 'stockholm');
}

function flow_lead_is_hemsol(array $msg, string $platform): bool
{
    $hay = mb_strtolower($platform . ' ' . (string) ($msg['from'] ?? '') . ' ' . (string) ($msg['subject'] ?? ''));

    return str_contains($hay, 'hemsol');
}

/** «… - Namn - Gata, Postnummer Ort». */
function flow_lead_subject_address(string $subject): string
{
    $parts = preg_split('/\s+[-–—]\s+/u', trim($subject)) ?: [];
    if (count($parts) < 3) {
        return '';
    }
    $last = trim((string) $parts[count($parts) - 1]);
    if ($last === '' || mb_strlen($last) >= 200 || flow_lead_is_hemsol_office($last)) {
        return '';
    }
    if (preg_match('/\d/u', $last) !== 1) {
        return '';
    }
    if (preg_match('/\d{3}\s?\d{2}/', $last) !== 1) {
        // Utan postnummer räcker «Gata 4, Ort» när gatan har husnummer.
        $first = trim((string) strtok($last, ','));
        if (!str_contains($last, ',') || !function_exists('flow_name_address_street_real') || !flow_name_address_street_real($first)) {
            return '';
        }
    }

    return $last;
}

/** Tomt när värdet bara är en annan fältetikett. Klipper vid nästa «Etikett:». */
function flow_lead_form_value(string $value): string
{
    $cut = flow_lead_form_cut_labels();
    $value = flow_lead_strip_tracking_urls(trim($value));
    $value = preg_replace('/\s+(?:' . $cut . ')\s*[:：\-–].*$/iu', '', $value) ?? $value;
    $value = flow_lead_strip_label(trim($value, " *\t"));
    if ($value === '' || mb_strlen($value) >= 200) {
        return '';
    }
    if (preg_match('/^(?:' . $cut . ')\s*[:：\-–]?$/iu', $value) === 1) {
        return '';
    }
    return $value;
}

/**
 * Fältetiketten ska inte följa med värdet («Adress Exempelgatan 1» → «Exempelgatan 1»).
 * Gäller alla källor. Upprepas om etiketten ligger dubbelt.
 */
function flow_lead_strip_label(string $value): string
{
    $value = trim($value);
    $labels = 'för- och efternamn|fullständigt namn|first name|last name|kontaktperson|gatuadress|telefonnummer|mobilnummer|e-?postadress|e-?post|e-?mail|postnummer|postnr|postort|förnamn|efternamn|adress|address|telefon|mobil|phone|email|mail|namn|name|tel|ort|stad|kommun|gata';
    $spaced = 'för- och efternamn|fullständigt namn|kontaktperson|gatuadress|telefonnummer|mobilnummer|e-?postadress|e-?post|e-?mail|postnummer|postnr|postort|förnamn|efternamn|adress|address|telefon|mobil|phone|email|mail|namn|name|tel|ort|stad|kommun';
    $prev = null;
    while ($value !== '' && $value !== $prev) {
        $prev = $value;
        $next = preg_replace('/^(?:kundens\s+)?(?:' . $labels . ')\b\s*[:\-–]\s*/iu', '', $value, 1);
        if (!is_string($next) || $next === $value) {
            $next = preg_replace('/^(?:kundens\s+)?(?:' . $spaced . ')\b\s+/iu', '', $value, 1);
        }
        if (!is_string($next)) {
            break;
        }
        $value = trim($next, " *\t");
    }
    return $value;
}
