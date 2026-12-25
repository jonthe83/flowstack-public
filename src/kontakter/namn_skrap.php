<?php

declare(strict_types=1);

/**
 * Spärrade adresser, plattformsnamn, företagsnamn, skräpnamn och testkällor.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Egna adresser, plattformar, Fortnox och kurs-/nyhetsbrevsavsändare är aldrig en kontaktnyckel.
 * Samma filter som inkorgen, plus domänerna som torrkörningen slog ihop på.
 */
function flow_kontakt_address_blocked(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($email)) {
        return true;
    }
    $dom = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    $blocked = [
        'flowstack.example.test', 'mail.example.test',
        'wix-forms.com', 'wix.com', 'stores-emails.com',
        'leadkit.com', 'nettbureau.no', 'nettbureau.se',
        'weply.se', 'weply.dk',
        'drip.se', 'getdrip.com', 'drip.com',
        'hemsol.se', 'mandrillapp.com',
        'fortnox.se',
        'mailchimp.com', 'list-manage.com', 'mcsv.net',
        'sendgrid.net', 'sendgrid.com',
        'teachable.com', 'kajabi.com', 'thinkific.com', 'learnworlds.com',
        'substack.com', 'beehiiv.com',
        'mailerlite.com', 'convertkit.com', 'klaviyo.com',
        'campaignmonitor.com', 'createsend.com', 'cmail1.com',
        'constantcontact.com',
        'getresponse.com', 'activecampaign.com',
        'hubspot.com', 'hubspotemail.net',
        'mailgun.org', 'mailgun.com',
    ];
    foreach (flow_internal_domains() as $own) {
        $blocked[] = $own;
    }
    // Kundens egna exempel- och kalkyldomäner (Flow: kunder/flow/kontakter.php).
    foreach ((array) flow_kontakt_ext('kontakt_blocked_domains', []) as $own) {
        $blocked[] = (string) $own;
    }
    foreach ($blocked as $domain) {
        if ($dom === $domain || str_ends_with($dom, '.' . $domain)) {
            return true;
        }
    }
    if (str_contains($dom, 'crm.wix')) {
        return true;
    }
    $local = (string) strstr($email, '@', true);
    return preg_match('/^(?:newsletter|nyhetsbrev|kurs|course|courses|utbildning|unsubscribe)(?:[.+_-]|$)/', $local) === 1;
}

/** Visningsnamn som hör till en plattform, inte till en kund. «Elias på HemSol» ingår. */
function flow_kontakt_platform_name(string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    if (function_exists('flow_auto_unresolved_name') && flow_auto_unresolved_name($name)) {
        return true;
    }
    $fold = flow_kontakt_fold_text($name);
    if (preg_match('/\b(?:pa|via|fran|from)\s+(?:hemsol|wix|leadkit|nettbureau|weply|drip|mandrill|fortnox|offerta|mailchimp|sendgrid)\b/u', $fold) === 1) {
        return true;
    }
    if (preg_match('/\b(?:hemsol|leadkit|weply|wix|nettbureau|mandrill|mailchimp|sendgrid|drip|fortnox|offerta)\b/u', $fold) === 1) {
        return true;
    }
    return preg_match('/^(?:hemsol|wix(?:\s+forms?)?|leadkit|nettbureau|weply|drip|mandrill|fortnox|offerta|mailchimp|sendgrid|formul[aä]r|formular|form|crm|nyhetsbrev|newsletter|kurs|course|courses|utbildning)(?:\s|$)/u', $fold) === 1;
}

/** Kurs och nyhetsbrev är inte en person. Bolag (AB, BRF, HB) är en företagskontakt, inte ett hopp. */
function flow_kontakt_nonperson_name(string $name): bool
{
    $fold = flow_kontakt_fold_text($name);
    if ($fold === '') {
        return false;
    }
    return preg_match('/utbildning|kompetens|onlinestudier/u', $fold) === 1;
}

/** BRF, AB, HB, bostadsrättsförening eller samfällighet. Ordet ska vara ett eget ord. */
function flow_kontakt_company_name(string $name): bool
{
    if (flow_kontakt_name_is_email($name)) {
        return false;
    }
    $fold = flow_kontakt_fold_text($name);
    if ($fold === '') {
        return false;
    }
    if (str_contains($fold, 'bostadsrattsforening') || str_contains($fold, 'samfallighet')) {
        return true;
    }
    foreach (flow_kontakt_name_tokens($name) as $token) {
        if (in_array($token, ['brf', 'ab', 'hb', 'samfallighet'], true)) {
            return true;
        }
    }
    return false;
}

/**
 * Bolag utan person: AB/HB, produktord eller ett hopskrivet varumärke.
 * Samfällighet och BRF är kunder. En e-postadress är inte ett bolag.
 */
function flow_kontakt_obvious_company_name(string $name): bool
{
    $name = trim($name);
    if ($name === '' || flow_kontakt_name_is_email($name) || flow_kontakt_customer_company_name($name)) {
        return false;
    }
    if (flow_kontakt_company_name($name)) {
        return true;
    }
    $fold = flow_kontakt_fold_text($name);
    if ($fold !== '' && !preg_match('/\s/u', $name) && preg_match('/\p{Ll}\p{Lu}/u', $name) === 1) {
        foreach (['solar', 'erbjud', 'vaxel', 'inverter', 'montage'] as $stem) {
            if (str_contains($fold, $stem)) {
                return true;
            }
        }
    }
    $tokens = flow_kontakt_name_tokens($name);
    if ($tokens === []) {
        return false;
    }
    $words = ['vaxelriktare', 'inverter', 'montage', 'solar', 'erbjudande', 'erbjudanden'];
    foreach ($tokens as $token) {
        $hit = false;
        foreach ($words as $word) {
            if ($token === $word || str_contains($token, $word)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }
    return true;
}

/** Samfällighet och BRF är en kund, inte en leverantör. AB och HB räknas inte hit. */
function flow_kontakt_customer_company_name(string $name): bool
{
    $fold = flow_kontakt_fold_text($name);
    if ($fold === '') {
        return false;
    }
    if (str_contains($fold, 'bostadsrattsforening') || str_contains($fold, 'samfallighet')) {
        return true;
    }
    foreach (flow_kontakt_name_tokens($name) as $token) {
        if (in_array($token, ['brf', 'samfallighet'], true)) {
            return true;
        }
    }
    return false;
}

/** Längsta bolagsnamnet bland posterna. Tomt när ingen ägare är ett bolag. */
function flow_kontakt_company_label(array $members): string
{
    $best = '';
    $consider = static function (string $name) use (&$best): void {
        $name = trim($name);
        if ($name === '' || !flow_kontakt_company_name($name)) {
            return;
        }
        if ($best === '' || mb_strlen($name) > mb_strlen($best)) {
            $best = $name;
        }
    };
    foreach ($members as $member) {
        if (!is_array($member)) {
            continue;
        }
        $consider((string) ($member['name'] ?? ''));
        foreach ((array) ($member['extra_owners'] ?? []) as $extra) {
            if (is_array($extra)) {
                $consider((string) ($extra['name'] ?? ''));
            }
        }
    }
    return $best;
}

/** «Box 123» och postbox är ingen gatuadress. */
function flow_kontakt_is_po_box(string $street): bool
{
    $fold = flow_kontakt_fold_text($street);
    $fold = str_replace(['.', ','], ' ', $fold);
    $fold = preg_replace('/\s+/u', ' ', trim($fold)) ?? trim($fold);
    return $fold !== '' && preg_match('/\b(?:box|postbox|postfack|pobox)\s*\d+/u', $fold) === 1;
}

/**
 * Apostrof, bindestreck och annan skiljetecken jämförs som mellanslag.
 * «O'C», «O C» och «O-C» blir samma teckenföljd.
 *
 * @return list<string>
 */
function flow_kontakt_name_tokens(string $name): array
{
    $folded = flow_kontakt_fold_text($name);
    $folded = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $folded) ?? $folded;
    $out = [];
    foreach (preg_split('/\s+/u', trim($folded)) ?: [] as $word) {
        $token = preg_replace('/[^a-z0-9]+/u', '', (string) $word) ?? '';
        if ($token !== '') {
            $out[] = $token;
        }
    }
    return $out;
}

function flow_kontakt_name_longer(string $candidate, string $current): bool
{
    $next = flow_kontakt_name_tokens($candidate);
    $have = flow_kontakt_name_tokens($current);
    if (count($next) !== count($have)) {
        return count($next) > count($have);
    }
    return mb_strlen(trim($candidate)) > mb_strlen(trim($current));
}

function flow_kontakt_pnr_digits(string $raw): string
{
    return preg_replace('/\D+/', '', $raw) ?? '';
}

function flow_kontakt_test_email(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '') {
        return false;
    }
    if (function_exists('flow_auto_test_email') && flow_auto_test_email($email)) {
        return true;
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr(strrchr($email, '@') ?: '', 1);
    if (in_array($domain, ['example.com', 'example.org', 'example.net', 'example.se', 'test.com', 'test.se'], true)) {
        return true;
    }
    return preg_match('/^(?:test|testar|testing|testkund)(?:[.+_-]|$)/', $local) === 1;
}

function flow_kontakt_has_test_word(string $value): bool
{
    $fold = flow_kontakt_fold_text($value);
    return $fold !== '' && str_contains($fold, 'test');
}

/** «gatan 5» och «gatan vägen 5» saknar ett riktigt gatunamn. Ordens mellanrum räknas, inte den hopslagna nyckeln. */
function flow_kontakt_street_placeholder(string $street): bool
{
    $text = flow_kontakt_fold_text($street);
    $text = str_replace([',', ';', '.'], ' ', $text);
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
    $name = preg_replace('/\s+\d+\s*[a-z]?(?:\s+(?:lgh|tr|nb|bv|van).*)?$/u', '', $text) ?? $text;
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    $words = array_values(array_filter(preg_split('/\s+/u', $name) ?: [], static fn(string $word): bool => $word !== ''));
    if ($words === []) {
        return false;
    }
    foreach ($words as $word) {
        if (!in_array($word, ['gata', 'gatan', 'vag', 'vagen', 'road', 'street'], true)) {
            return false;
        }
    }
    return true;
}

/**
 * «t.», «t. 2.», «l.», «f.», «0.» och «1.» är testdata.
 * Ett ensamt förnamn utan punkt, till exempel «U» eller «Bo», kan vara en initial.
 */
function flow_kontakt_name_is_junk(string $name): bool
{
    $folded = flow_kontakt_fold_text($name);
    $compact = preg_replace('/\s+/u', '', $folded) ?? '';
    if ($compact !== '' && preg_match('/^[a-z0-9]{1,2}\.+$/u', $compact) === 1) {
        return true;
    }
    if ($compact !== '' && preg_match('/^[0-9]{1,2}$/u', $compact) === 1) {
        return true;
    }
    $tokens = flow_kontakt_name_tokens($name);
    if ($tokens === []) {
        return false;
    }
    if (count($tokens) === 1 && $tokens[0] === 't') {
        return true;
    }
    return count($tokens) === 2 && strlen($tokens[0]) === 1 && preg_match('/^\d+$/', $tokens[1]) === 1;
}

/** Testbokningar: «T S A/B/C» och «T B A/B/C». */
function flow_kontakt_name_is_test_booking(string $name): bool
{
    $tokens = flow_kontakt_name_tokens($name);
    if (count($tokens) !== 3 || $tokens[0] !== 't' || !in_array($tokens[1], ['s', 'b'], true)) {
        return false;
    }
    return in_array($tokens[2], ['a', 'b', 'c'], true);
}

function flow_kontakt_token_has_vowel(string $token): bool
{
    return preg_match('/[aeiouy]/', $token) === 1;
}

/** Tangentbordsgång på en rad, till exempel «asdf», «qwer» och «sdfg». Kortare än fyra tecken räknas inte. */
function flow_kontakt_token_is_keyboard(string $token): bool
{
    if (strlen($token) < 4) {
        return false;
    }
    $rows = ['qwertyuiop', 'asdfghjkl', 'zxcvbnm', 'poiuytrewq', 'lkjhgfdsa', 'mnbvcxz'];
    foreach ($rows as $row) {
        if (str_contains($row, $token)) {
            return true;
        }
    }
    return false;
}

/**
 * Lång tangentbordsmos, till exempel «qwrtzpkxvbn» och «asdgasdg».
 * Ett vanligt efternamn med vokaler lämnas kvar.
 */
function flow_kontakt_token_is_keyboard_mash(string $token): bool
{
    if (strlen($token) < 8 || preg_match('/[^a-z]/', $token) === 1) {
        return false;
    }
    if (flow_kontakt_token_is_keyboard($token)) {
        return true;
    }
    if (preg_match('/^(.{3,6})\1+$/', $token) === 1) {
        return true;
    }
    $rows = ['qwertyuiop', 'asdfghjkl', 'zxcvbnm'];
    $pos = [];
    foreach ($rows as $ri => $row) {
        $n = strlen($row);
        for ($i = 0; $i < $n; $i++) {
            $pos[$row[$i]] = [$ri, $i];
        }
    }
    $adjacent = 0;
    $pairs = 0;
    $len = strlen($token);
    for ($i = 1; $i < $len; $i++) {
        $left = $pos[$token[$i - 1]] ?? null;
        $right = $pos[$token[$i]] ?? null;
        if ($left === null || $right === null) {
            continue;
        }
        $pairs++;
        $sameRow = $left[0] === $right[0] && abs($left[1] - $right[1]) <= 1;
        if ($sameRow) {
            $adjacent++;
        }
    }
    if ($pairs >= 7 && ($adjacent / $pairs) >= 0.55) {
        return true;
    }
    $vowels = preg_match_all('/[aeiouy]/', $token);
    return $len >= 10 && is_int($vowels) && ($vowels * 5) < $len;
}

/** Platshållare som sol, batteri, laddare, fjärde, namn2. Bara hela ordet. */
function flow_kontakt_token_is_placeholder(string $token): bool
{
    if (in_array($token, [
        'kund', 'kundnamn', 'test', 'hej', 'testperson', 'testkund',
        'fornamn', 'efternamn', 'namn', 'xxx', 'abc',
        'asdf', 'qwer', 'qwerty', 'sdfg', 'zxcv',
        'sol', 'batteri', 'batterier', 'laddare', 'laddbox', 'fjarde',
        'solcell', 'solceller', 'inverter', 'produkt', 'produkter', 'asdgasdg',
    ], true)) {
        return true;
    }
    return preg_match('/^(?:namn|test)\d+$/', $token) === 1;
}

/**
 * Kort nonsens som «Ff har»: ett upprepat tecken och inget ord som ser ut som ett namn.
 * «Bo Ek» och «Ng Li» lämnas kvar. Initialer («S N») lämnas kvar.
 *
 * @param list<string> $tokens
 */
function flow_kontakt_name_is_short_nonsense(array $tokens): bool
{
    if ($tokens === [] || count($tokens) > 4) {
        return false;
    }
    $letters = 0;
    $suspicious = false;
    foreach ($tokens as $token) {
        $letters += strlen($token);
        if (strlen($token) >= 2 && preg_match('/^(.)\1+$/', $token) === 1) {
            $suspicious = true;
        }
    }
    if (!$suspicious || $letters > 8) {
        return false;
    }
    $fillers = ['har', 'hej', 'test', 'xxx', 'foo', 'bar', 'baz', 'abc', 'kund', 'namn', 'asdf', 'qwer', 'sdfg'];
    foreach ($tokens as $token) {
        if (strlen($token) === 1 || in_array($token, $fillers, true)) {
            continue;
        }
        if (flow_kontakt_token_has_vowel($token) && preg_match('/^(.)\1+$/', $token) !== 1) {
            return false;
        }
    }
    return true;
}

/**
 * Platshållare och tangentbordsskräp. Hellre släppa igenom ett kort riktigt namn än att kasta det.
 * «Kund», «Kundnamn», «Test», «hej», «sdfg», «asdf», «qwer», «Ff har».
 */
function flow_kontakt_name_is_garbage(string $name): bool
{
    // Ren funktion av texten (bara kodtabeller, inga flaggor, ingen DB). Visningsbygget frågar samma namn ca 7 gånger per rad (#1413).
    // Minnet gäller en request och töms över 5000 poster; flow_kontakt_name_is_garbage_reset() nollar det.
    $mem = &$GLOBALS['_FLOW_NAME_GARBAGE'];
    if (!is_array($mem) || count($mem) > 5000) {
        $mem = [];
    }
    if (!isset($mem[$name])) {
        $mem[$name] = flow_kontakt_name_is_garbage_uncached($name);
    }

    return $mem[$name];
}

function flow_kontakt_name_is_garbage_reset(): void
{
    unset($GLOBALS['_FLOW_NAME_GARBAGE']);
}

function flow_kontakt_name_is_garbage_uncached(string $name): bool
{
    $name = flow_kontakt_normalize_person_name($name)['name'];
    if (flow_kontakt_name_is_junk($name)) {
        return true;
    }
    $tokens = flow_kontakt_name_tokens($name);
    if ($tokens === []) {
        return false;
    }
    $onlyPlaceholder = true;
    foreach ($tokens as $token) {
        if (!flow_kontakt_token_is_placeholder($token)) {
            $onlyPlaceholder = false;
            break;
        }
    }
    if ($onlyPlaceholder) {
        return true;
    }
    foreach ($tokens as $token) {
        if (flow_kontakt_token_is_keyboard($token) || flow_kontakt_token_is_keyboard_mash($token)) {
            return true;
        }
        if (strlen($token) >= 4 && !flow_kontakt_token_has_vowel($token)) {
            return true;
        }
    }
    return flow_kontakt_name_is_short_nonsense($tokens);
}

/** @param array<string, mixed> $item */
function flow_kontakt_source_is_test(array $item): bool
{
    $norm = flow_kontakt_normalize_person_name((string) ($item['name'] ?? ''), trim((string) ($item['city'] ?? '')));
    $item['name'] = $norm['name'];
    if (flow_kontakt_test_email((string) ($item['email'] ?? ''))) {
        return true;
    }
    if (flow_kontakt_has_test_word((string) ($item['street'] ?? '')) || flow_kontakt_has_test_word((string) ($item['name'] ?? ''))) {
        return true;
    }
    foreach ((array) ($item['extra_owners'] ?? []) as $extra) {
        if (is_array($extra) && flow_kontakt_has_test_word((string) ($extra['name'] ?? ''))) {
            return true;
        }
    }
    $name = (string) ($item['name'] ?? '');
    if (flow_kontakt_street_placeholder((string) ($item['street'] ?? ''))) {
        return true;
    }
    if (flow_kontakt_name_is_garbage($name) || flow_kontakt_name_is_test_booking($name)) {
        return true;
    }
    foreach ((array) ($item['extra_owners'] ?? []) as $extra) {
        if (!is_array($extra)) {
            continue;
        }
        $extraName = (string) ($extra['name'] ?? '');
        if (flow_kontakt_name_is_garbage($extraName) || flow_kontakt_name_is_test_booking($extraName)) {
            return true;
        }
    }
    return false;
}
