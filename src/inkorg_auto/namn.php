<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, namn och adress ur leadtext: jämförelse, signatur, ort och postnummer.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Bokstäver utan accenter, så «Mårten» och «marten» är samma person. */
function flow_fold_person(string $s): string
{
    $s = mb_strtolower(trim($s));
    if ($s === '') {
        return '';
    }
    if (class_exists('Normalizer')) {
        $d = Normalizer::normalize($s, Normalizer::FORM_D);
        if (is_string($d)) {
            $stripped = preg_replace('/\p{M}+/u', '', $d);
            if (is_string($stripped)) {
                $s = $stripped;
            }
        }
    }
    $s = strtr($s, [
        'å' => 'a', 'ä' => 'a', 'ö' => 'o', 'ø' => 'o', 'æ' => 'ae',
        'é' => 'e', 'ü' => 'u', 'á' => 'a', 'à' => 'a', 'è' => 'e',
        'ë' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
    ]);
    return preg_replace('/[^a-z0-9]+/u', '', $s) ?? '';
}

/** Kortare namnet är samma person när det är början av det längre. */
function flow_name_same_person(string $a, string $b): bool
{
    $words = static function (string $name): array {
        $out = [];
        foreach (preg_split('/\s+/u', trim($name)) ?: [] as $w) {
            $f = flow_fold_person($w);
            if ($f !== '') {
                $out[] = $f;
            }
        }
        return $out;
    };
    $wa = $words($a);
    $wb = $words($b);
    if ($wa === [] || $wb === []) {
        return false;
    }
    if ($wa === $wb) {
        return true;
    }
    $short = count($wa) <= count($wb) ? $wa : $wb;
    $long = count($wa) <= count($wb) ? $wb : $wa;
    if (mb_strlen($short[0]) < 3) {
        return false;
    }
    return array_slice($long, 0, count($short)) === $short;
}

/** «Mårten Ekström» mot local-delen marten.ekstrom. */
function flow_name_matches_local(string $name, string $local): bool
{
    $words = [];
    foreach (preg_split('/\s+/u', trim($name)) ?: [] as $w) {
        $f = flow_fold_person($w);
        if ($f !== '') {
            $words[] = $f;
        }
    }
    if ($words === [] || mb_strlen($words[0]) < 3) {
        return false;
    }
    $segs = [];
    foreach (preg_split('/[._+\-]+/', mb_strtolower($local)) ?: [] as $seg) {
        $f = flow_fold_person((string) $seg);
        if ($f !== '') {
            $segs[] = $f;
        }
    }
    if ($segs === []) {
        return false;
    }
    $si = 0;
    foreach ($words as $w) {
        $found = false;
        while ($si < count($segs)) {
            if ($segs[$si] === $w) {
                $found = true;
                $si++;
                break;
            }
            $si++;
        }
        if (!$found) {
            return false;
        }
    }
    return true;
}

/**
 * Sista namnraden före citerad text, när den motsvarar avsändarens local-del.
 */
function flow_customer_signature_name(string $body, string $email): string
{
    $local = mb_strtolower((string) strstr($email, '@', true));
    if ($local === '') {
        return '';
    }
    $text = function_exists('flow_lead_customer_plain') ? flow_lead_customer_plain($body) : $body;
    $lines = preg_split("/\n/", str_replace("\r", '', $text)) ?: [];
    $cut = count($lines);
    foreach ($lines as $i => $line) {
        $t = trim((string) $line);
        if ($t === '') {
            continue;
        }
        if (
            str_starts_with($t, '>')
            || preg_match('/^-{2,}\s*(?:original|vidarebefordrat|forwarded)/iu', $t) === 1
            || preg_match('/^(?:from|skickat|sent|till|to|ämne|subject|datum|date)\s*:/iu', $t) === 1
            || preg_match('/\b(?:skrev|wrote)\s*:/iu', $t) === 1
        ) {
            $cut = (int) $i;
            break;
        }
    }
    $seen = 0;
    for ($i = $cut - 1; $i >= 0 && $seen < 12; $i--) {
        $t = trim((string) $lines[$i]);
        if ($t === '') {
            continue;
        }
        $seen++;
        if (preg_match('/^(?:mvh|m\.?v\.?h\.?|vänliga hälsningar|med vänlig(?:a)? hälsning(?:ar)?|bästa hälsningar|best regards|kind regards|regards|hälsningar|thanks|tack)\b/iu', $t) === 1) {
            continue;
        }
        if (preg_match('/@|\b(?:tel|mobil|telefon|phone)\b|^\+?\d[\d\s\-()]{5,}\d$/iu', $t) === 1) {
            continue;
        }
        if (preg_match('/^[\p{L}][\p{L}.\'’\-]{0,40}(?:\s+[\p{L}.\'’\-]{1,40}){0,3}$/u', $t) !== 1) {
            continue;
        }
        if (flow_name_matches_local($t, $local)) {
            return $t;
        }
    }
    return '';
}

/** Byt ASCII-namnet mot samma person med å/ä/ö när signaturen eller From har det. */
function flow_customer_prefer_diacritics(string $chosen, array $candidates): string
{
    if ($chosen === '' || preg_match('/[^\x00-\x7F]/u', $chosen) === 1) {
        return $chosen;
    }
    foreach ($candidates as $cand) {
        $cand = trim((string) $cand);
        if ($cand === '' || preg_match('/[^\x00-\x7F]/u', $cand) !== 1) {
            continue;
        }
        if (flow_name_same_person($chosen, $cand)) {
            return $cand;
        }
    }
    return $chosen;
}

/**
 * Vanligt kundmejl: formulärets namn, sedan From, sedan signaturen, sist local-delen.
 * Samma person med accenter vinner över ASCII.
 */
function flow_customer_ordinary_name(array $msg, string $parsedName): string
{
    $parsedName = trim($parsedName);
    if ($parsedName !== '' && flow_auto_unresolved_name($parsedName)) {
        $parsedName = '';
    }
    $fromName = trim((string) ($msg['from_name'] ?? ''));
    if ($fromName === '' || str_contains($fromName, '@') || flow_auto_unresolved_name($fromName)) {
        $fromName = '';
    }
    $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $local = str_contains($email, '@') ? (string) strstr($email, '@', true) : '';
    $sig = $local !== '' ? flow_customer_signature_name((string) ($msg['body'] ?? ''), $email) : '';
    $chosen = '';
    if ($parsedName !== '') {
        $chosen = $parsedName;
    } elseif ($fromName !== '') {
        $chosen = $fromName;
    } elseif ($sig !== '') {
        $chosen = $sig;
    } elseif ($local !== '') {
        $first = (string) (preg_split('/[._+\-]+/', $local)[0] ?? '');
        $chosen = $first !== '' ? mb_convert_case($first, MB_CASE_TITLE, 'UTF-8') : '';
        if ($chosen !== '' && flow_auto_unresolved_name($chosen)) {
            $chosen = '';
        }
    }
    return flow_customer_prefer_diacritics($chosen, [$sig, $fromName, $parsedName]);
}

/**
 * Alla «Namn:»-värden i formuläret, även när flera fält ligger på samma rad.
 *
 * @return list<string>
 */
function flow_lead_name_candidates(string $body): array
{
    $out = [];
    $push = static function (string $raw) use (&$out): void {
        $v = flow_lead_form_value($raw);
        if ($v !== '' && !in_array($v, $out, true)) {
            $out[] = $v;
        }
    };
    $lineRe = '/^\s*(?:kundens\s+)?\**\s*(?:namn|name|kontaktperson|för- och efternamn|fullständigt namn)\s*\**\s*[:：\-–]?\s*\**[ ]*(.*)$/imu';
    if (preg_match_all($lineRe, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($matches as $m) {
            $v = trim((string) $m[1][0], " *\t");
            // \s* efter etiketten går över radbrytningen: börjar «värdet» med nästa etikett är namnfältet tomt.
            if (preg_match('/^(?:' . flow_lead_form_cut_labels() . ')\s*[:：]/iu', $v) === 1) {
                continue;
            }
            if ($v === '') {
                $tail = substr($body, (int) $m[0][1]);
                if (preg_match('/^\s*(?:kundens\s+)?\**\s*(?:namn|name|kontaktperson|för- och efternamn|fullständigt namn)\s*\**\s*[:：\-–]?\s*\n\s*([^\n]+)/iu', $tail, $m2)) {
                    $v = trim((string) $m2[1], " *\t");
                }
            }
            $push($v);
        }
    }
    $cut = flow_lead_form_cut_labels();
    $inline = '/(?<![\p{L}\p{N}])(?:för- och efternamn|fullständigt namn|kontaktperson|namn|name)\s*[:：]\s*(.*?)\s*(?=\s+(?:' . $cut . ')\s*[:：]|$)/iu';
    if (preg_match_all($inline, $body, $found)) {
        foreach ($found[1] as $raw) {
            if (preg_match('/^(?:' . $cut . ')\s*[:：]/iu', trim((string) $raw)) === 1) {
                continue; // \s* efter kolonet gick över radbrytningen till nästa etikett
            }
            $push((string) $raw);
        }
    }
    return $out;
}

/**
 * Rader under gatan som hör till samma adress: postnummer, ort eller land.
 * Nästa fältetikett avbryter. Tom rad hoppas över.
 */
function flow_lead_address_following_line(string $line): string
{
    $line = trim($line);
    if ($line === '') {
        return '';
    }
    if (preg_match('/^(?:postnummer|postnr|postnr\.|postal\s*code|zip(?:\s*code)?|ort|postort|stad|city|kommun|land|country)\s*[:：\-–]\s*(.*)$/iu', $line, $m) === 1) {
        return trim((string) $m[1]);
    }
    if (preg_match('/^(?:sverige|sweden)$/iu', $line) === 1) {
        return $line;
    }
    if (preg_match('/^\d{3}\s?\d{2}$/', $line) === 1) {
        return $line;
    }
    if (preg_match('/^(\d{3}\s?\d{2})\s+(\p{L}[\p{L}.\'’\-]{1,30}(?:\s+\p{L}[\p{L}.\'’\-]{1,30}){0,2})$/u', $line, $m) === 1) {
        return trim($m[1] . ' ' . $m[2]);
    }
    if (preg_match('/^[\p{L}][\p{L}.\'’\-]{0,30}(?:\s+[\p{L}.\'’\-]{1,30}){0,2}$/u', $line) !== 1 || mb_strlen($line) > 40) {
        return '';
    }
    // En namnrad efter adressen är kundens namn, inte en ort.
    if (function_exists('flow_name_address_split_trailing_name')
        && flow_name_address_split_trailing_name('Gata 1, ' . $line)['name'] !== '') {
        return '';
    }
    $cut = flow_lead_form_cut_labels();
    if (preg_match('/^(?:' . $cut . ')$/iu', $line) === 1) {
        return '';
    }

    return $line;
}

/** Lägger postnummer och ort som står på egna rader efter gatans värde. */
function flow_lead_address_with_following(string $body, string $addr): string
{
    $addr = trim($addr);
    if ($addr === '') {
        return '';
    }
    $lines = preg_split("/\n/", str_replace("\r", '', $body)) ?: [];
    $at = -1;
    foreach ($lines as $i => $line) {
        if (trim((string) $line) === $addr) {
            $at = (int) $i;
            break;
        }
    }
    if ($at < 0) {
        return $addr;
    }
    $extra = [];
    $n = count($lines);
    for ($k = $at + 1; $k < $n && count($extra) < 4; $k++) {
        $line = trim((string) $lines[$k]);
        if ($line === '') {
            continue;
        }
        $keep = flow_lead_address_following_line($line);
        if ($keep === '') {
            break;
        }
        $extra[] = $keep;
    }
    if ($extra === []) {
        return $addr;
    }

    return trim($addr . ', ' . implode(', ', $extra), ' ,');
}

/**
 * Postnummer ur adressraden. Saknas det, och gata och ort finns, används samma
 * uppslag som övriga formulär (stub, statisk karta eller befintligt adressuppslag).
 */
function flow_lead_address_fill_postal(string $full): string
{
    $full = trim($full);
    if ($full === '' || !function_exists('flow_kontakt_parse_address') || !function_exists('flow_kontakt_lookup_postort')) {
        return $full;
    }
    $parsed = flow_kontakt_parse_address($full);
    $street = trim((string) ($parsed['street'] ?? ''));
    $city = trim((string) ($parsed['city'] ?? ''));
    if ((string) ($parsed['postal'] ?? '') !== '' || $street === '' || $city === '') {
        return $full;
    }
    // Memo per request (träff och miss), per tenant. Inte när tidsbudgeten stoppade uppslaget: då ska kontakten köas som förut.
    $key = (function_exists('flow_tenant_param') ? flow_tenant_param() : 0) . '|' . $street . '|' . $city;
    $found = $GLOBALS['_FLOW_POSTAL_FILL_MEMO'][$key] ?? null;
    if (!is_array($found)) {
        $found = flow_kontakt_lookup_postort(trim($street . ', ' . $city));
        if (!empty($GLOBALS['_FLOW_LM_TIME_LOW_HIT'])) {
            // Nekat (tak, deadline, tidsbudget): ingen kontakt-id finns här. Gatan noteras, och flow_kontakt_find_or_create
            // köar kontakten (flow_kontaktort_queue_add) när den skapas. Loggas (info, högst en per timme), aldrig tyst.
            $GLOBALS['_FLOW_LEAD_LM_DENIED'][flow_lead_lm_denied_key($street)] = true;
            if (function_exists('flow_rot_lookup_log')) {
                flow_rot_lookup_log('adressuppslag nekat', 'Lantmäteriet nekades för leadets adress, kontakten köas när den skapas', ['level' => 'info', 'dedupe_seconds' => 3600]);
            }
        } else {
            if (count($GLOBALS['_FLOW_POSTAL_FILL_MEMO'] ?? []) >= 200) {
                $GLOBALS['_FLOW_POSTAL_FILL_MEMO'] = []; // tak: långlivade processer ska inte växa obegränsat
            }
            $GLOBALS['_FLOW_POSTAL_FILL_MEMO'][$key] = $found;
        }
    }
    $zip = trim((string) ($found['postal_code'] ?? ''));
    if ($zip === '') {
        return $full;
    }

    return trim($street . ', ' . $zip . ' ' . $city);
}

/** Nyckel per kund och normaliserad gata (gemener, ett blanksteg, utan kantskiljetecken), lika i fill_postal och find_or_create. */
function flow_lead_lm_denied_key(string $street): string
{
    $norm = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $street), " \t,."));

    return (function_exists('flow_tenant_param') ? flow_tenant_param() : 0) . '|' . $norm;
}

/** Nekades Lantmäteriet-uppslaget för den här gatan (och kunden) i requesten (flow_lead_address_fill_postal)? */
function flow_lead_lm_denied_street(string $street): bool
{
    return !empty($GLOBALS['_FLOW_LEAD_LM_DENIED'][flow_lead_lm_denied_key($street)]);
}

/** «Ny lead: Namn · Villa i Ort» — namnet före första punkten. */
function flow_lead_subject_name(string $subject): string
{
    // «Nytt lead (HemSol) – Namn – Gata 4, Ort»: namnet är delen före adressen.
    if (preg_match('/^\s*nytt?\s+lead\b/iu', $subject) === 1 && function_exists('flow_name_address_name_real')) {
        $parts = preg_split('/\s+[-–—]\s+/u', trim($subject)) ?: [];
        if (count($parts) >= 3) {
            $cand = trim((string) $parts[count($parts) - 2], " \t.");
            if ($cand !== '' && mb_strlen($cand) <= 80 && preg_match('/\d|@/u', $cand) !== 1
                && !flow_lead_is_hemsol_office($cand) && flow_name_address_name_real($cand)) {
                return $cand;
            }
        }
    }
    if (preg_match('/^\s*ny\s+lead\s*:\s*(.+?)\s*(?:·|\||$)/iu', $subject, $m) !== 1) {
        return '';
    }
    $name = trim((string) $m[1], " \t.");
    if ($name === '' || mb_strlen($name) > 80 || preg_match('/\d{3,}/u', $name) === 1) {
        return '';
    }

    return $name;
}

/** Ort ur «Villa i Huvudkontor», även när resten av ämnet har namnet före. */
function flow_lead_subject_ort(string $subject): string
{
    if (preg_match('/\bvilla\s+i\s+([^·\|\n]+)/iu', $subject, $m) !== 1) {
        return '';
    }
    $ort = trim((string) $m[1], " \t.");
    if ($ort === '' || mb_strlen($ort) > 40 || preg_match('/\d/u', $ort) === 1) {
        return '';
    }

    return $ort;
}

/** Värdet är en etikettrest, inte en gata. */
function flow_lead_address_reject(string $addr): bool
{
    $fold = mb_strtolower(trim($addr));
    $fold = preg_replace('/\s+/u', ' ', $fold) ?? $fold;

    return in_array($fold, ['till fastigheten', 'till bostaden', 'saknas', 'okänd', 'okand', 'villa', '-', '–'], true);
}

/** Gata på raden närmast före postnumret när etiketten inte gav ett värde. */
function flow_lead_street_near_postal(string $body): string
{
    $lines = preg_split("/\n/", str_replace("\r", '', $body)) ?: [];
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $line = trim((string) $lines[$i]);
        $isZip = preg_match('/^(?:postnummer|postnr|postal\s*code|zip(?:\s*code)?)\b/iu', $line) === 1
            || preg_match('/^\d{3}\s?\d{2}\b/u', $line) === 1;
        if (!$isZip) {
            continue;
        }
        for ($k = $i - 1; $k >= 0 && $k >= $i - 4; $k--) {
            $prev = trim((string) $lines[$k]);
            if ($prev === '') {
                continue;
            }
            if (preg_match('/^(?:gatuadress|fastighetsadress|postadress|besöksadress|besoksadress|adress|address|street|gata)\s*[:：\-–]?\s*$/iu', $prev) === 1) {
                continue;
            }
            if (preg_match('/\d/u', $prev) !== 1 || preg_match('/\p{L}/u', $prev) !== 1) {
                continue;
            }
            if (preg_match('/@|telefon|mobil|e-?post|phone/iu', $prev) === 1) {
                continue;
            }
            $prev = flow_lead_form_value($prev);
            if ($prev === '' || flow_lead_address_reject($prev)) {
                continue;
            }

            return $prev;
        }
    }

    return '';
}
