<?php

declare(strict_types=1);

/**
 * Direktoffert-grind: statisk kontroll av ett formulärlead FÖRE Grok (flow_inkorg_classify).
 * Passerar bara när leadet entydigt gäller EN produkt (laddbox eller batteri), har ett användbart postnummer,
 * en läsbar kundadress, ingen offert de senaste 7 dagarna och ingen fråga eller avvikelse i kundens egen text.
 * Annars stannar leadet för Grok och manuell hantering (utfallet sparas i labels['gate']).
 *
 * Kärnan har inga ordlistor. Formulärnamn, URL-sökvägar och produktord kommer från kundens regler
 * (flow_inkorg_kundregler('direct_gate'), Flow: kunder/flow/inkorg_flow_regler.php). Saknas de returneras
 * pass=false och why='ingen grind', så en annan kund beter sig som förut.
 * Inget skickas och inget skrivs. send_guard rörs inte.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Kundens grindregler, eller null när kunden saknar dem. */
function flow_inkorg_direct_gate_config(): ?array
{
    if (!function_exists('flow_inkorg_kundregler')) {
        return null;
    }
    $cfg = flow_inkorg_kundregler('direct_gate');
    if (!is_array($cfg) || !is_array($cfg['forms'] ?? null) || !is_array($cfg['words'] ?? null)) {
        return null;
    }

    return $cfg;
}

/** Ordgräns som klarar åäö. $fragment är ett regexfragment utan avgränsare. */
function flow_inkorg_direct_gate_word_re(string $fragment): string
{
    return '/(?<!\p{L})(?:' . $fragment . ')(?!\p{L})/iu';
}

/**
 * Produkterna som nämns i texten, ur kundens produktord. $weak tar även med svaga ord («laddare»).
 *
 * @param array<string, mixed> $cfg
 * @return list<string>
 */
function flow_inkorg_direct_gate_products(string $text, array $cfg, bool $weak = false): array
{
    $found = [];
    foreach ((array) ($cfg['words'] ?? []) as $product => $fragment) {
        if (is_string($fragment) && $fragment !== '' && preg_match(flow_inkorg_direct_gate_word_re($fragment), $text) === 1) {
            $found[(string) $product] = true;
        }
    }
    if ($weak) {
        foreach ((array) ($cfg['weak_words'] ?? []) as $product => $fragment) {
            if (is_string($fragment) && $fragment !== '' && preg_match(flow_inkorg_direct_gate_word_re($fragment), $text) === 1) {
                $found[(string) $product] = true;
            }
        }
    }

    return array_keys($found);
}

/** Rå mejltext (ämne, brödtext) innan flow_inkorg_clean_message rensar bort länkar och spårfält. */
function flow_inkorg_direct_gate_raw(array $msg): string
{
    $body = function_exists('flow_inkorg_wix_body_text')
        ? flow_inkorg_wix_body_text($msg)
        : trim((string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? ''));

    // Begränsar texten som reguljära uttryck läser (ReDoS).
    return mb_substr($body, 0, 20000);
}

/**
 * Verifierat Wix-formulär: Wix-avsändare, inte svar, inte annan leadkälla och formulärmarkören i brödtexten.
 * Som flow_inkorg_wix_kontakt_original men utan krav på rubriken Kontakt Formulär. Bara ett sådant mejl ger formulär-,
 * URL- och valsignaler.
 */
function flow_inkorg_direct_gate_verified_form(array $msg): bool
{
    if (!function_exists('flow_inkorg_wix_sender') || !function_exists('flow_inkorg_wix_is_reply') || !function_exists('flow_inkorg_wix_foreign_lead')) {
        return false;
    }
    if (flow_inkorg_wix_is_reply($msg) || flow_inkorg_wix_foreign_lead($msg) || !flow_inkorg_wix_sender($msg)) {
        return false;
    }
    // Adressdelen (inte visningsnamnet) måste vara Wix formulärdomän.
    $fromWix = false;
    foreach (['from', 'envelope_from'] as $field) {
        $addr = mb_strtolower(trim((string) ($msg[$field] ?? '')));
        if (preg_match('/<([^<>]+)>\s*$/u', $addr, $m) === 1) {
            $addr = trim($m[1]);
        }
        if (preg_match('/@(?:[a-z0-9-]+\.)*(?:wix-forms\.com|wixforms\.com)$/u', $addr) === 1) {
            $fromWix = true;
        }
    }
    if (!$fromWix) {
        return false;
    }

    return mb_stripos(flow_inkorg_direct_gate_raw($msg), 'a site visitor just submitted your form') !== false;
}

/** Formulärblocket: texten från formulärmarkören och framåt. Tom när markören saknas. */
function flow_inkorg_direct_gate_block(string $raw): string
{
    $at = mb_stripos($raw, 'a site visitor just submitted your form');

    return $at === false ? '' : mb_substr($raw, $at);
}

/** Formulärnamn i normaliserad form: gemener, utan FLOW/BRANCH-prefix och osynliga tecken. */
function flow_inkorg_direct_gate_form_key(string $name): string
{
    $name = preg_replace('/[\x{200E}\x{200F}\x{2060}\x{FEFF}]/u', '', $name) ?? $name;
    $name = mb_strtolower(trim($name));
    $name = preg_replace('/^(?:flow|branch)\s+/u', '', $name) ?? $name;
    $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

    return trim($name, " \t:.");
}

/**
 * Sidans sökväg (utan query) ur länken efter formulärnamnet, och raderna landing_url, landing_path, Sidans URL och Page URL.
 *
 * @return list<string>
 */
function flow_inkorg_direct_gate_paths(string $raw): array
{
    // Bara inom formulärblocket: en rad längre upp i ett vanligt mejl räknas inte.
    $raw = flow_inkorg_direct_gate_block($raw);
    $values = [];
    if ($raw !== '' && preg_match_all('/a site visitor just submitted your form[^\n<>]{0,200}?<(https?:\/\/[^>\s]{1,500})>/iu', $raw, $m) > 0) {
        foreach ($m[1] as $one) {
            $values[] = (string) $one;
        }
    }
    if ($raw !== '' && preg_match_all('/(?<![\p{L}_])(?:landing_url|landing_path|sidans\s+url|page\s+url)\s*[:=]\s*(https?:\/\/[^\s<>"\']{1,500}|\/[^\s<>"\']{0,500})/iu', $raw, $m) > 0) {
        foreach ($m[1] as $one) {
            $values[] = (string) $one;
        }
    }
    $paths = [];
    foreach ($values as $value) {
        $path = str_starts_with($value, '/') ? $value : (string) (parse_url($value, PHP_URL_PATH) ?? '');
        $path = (string) (preg_split('/[?#]/u', $path)[0] ?? '');
        $path = rtrim(mb_strtolower($path), '/');
        if ($path !== '') {
            $paths[] = $path;
        }
    }

    return array_values(array_unique($paths));
}

/**
 * Postnumret (fem siffror) ur postnummerfältet eller adressfältet (etiketten först på raden). Aldrig första träffen
 * var som helst i mejlet. Tomt när det saknas.
 */
function flow_inkorg_direct_gate_postal(string $raw): string
{
    $five = '/(?<!\d)(\d{3})\s?(\d{2})(?!\d)/u';
    $lines = array_values(array_filter(array_map('trim', preg_split("/\r\n|\n|\r/", $raw) ?: []), static fn (string $l): bool => $l !== ''));
    $n = count($lines);
    $value = static function (int $i, string $label) use ($lines, $n): string {
        $rest = trim((string) preg_replace('/^' . $label . '\b\s*[:：\-–]?\s*/iu', '', $lines[$i]));
        if ($rest === '' && $i + 1 < $n) {
            $next = $lines[$i + 1];
            if (preg_match('/^[\p{L}_ ]{1,30}\s*[:：]\s*$/u', $next) !== 1) {
                $rest = $next;
            }
        }

        return $rest;
    };
    foreach (['(?:postnummer|postnr|postal\s+code|zip\s+code|zip)', '(?:adress\s+och\s+ort|gatuadress|postadress|fastighetsadress|adress|address)'] as $label) {
        for ($i = 0; $i < $n; $i++) {
            if (preg_match('/^' . $label . '\b/iu', $lines[$i]) !== 1) {
                continue;
            }
            if (preg_match($five, $value($i, $label), $m) === 1) {
                return $m[1] . $m[2];
            }
        }
    }

    return '';
}

/**
 * Valet i rullistan: produktraderna, om de bara är en produkt, och om valet är Annat/Vet inte/Support.
 *
 * @param array<string, mixed> $cfg
 * @return array{lines: list<string>, open: bool, support: bool, product: string, weak: bool}
 */
function flow_inkorg_direct_gate_choice(array $msg, string $raw, array $cfg): array
{
    $lines = [];
    if (function_exists('flow_inkorg_wix_kontakt_parts')) {
        $lines = array_values(array_filter(array_map('trim', (array) (flow_inkorg_wix_kontakt_parts($msg)['interest'] ?? [])), static fn (string $l): bool => $l !== ''));
    }
    if ($lines === [] && function_exists('flow_inkorg_form_selected_answer')) {
        $picked = trim(flow_inkorg_form_selected_answer($raw));
        if ($picked !== '') {
            $lines = [$picked];
        }
    }
    $offert = array_values(array_filter($lines, static fn (string $l): bool => preg_match('/^offert på\s+\S+/iu', $l) === 1));
    if (count($offert) === 1) {
        $lines = $offert;
    }
    $open = false;
    $support = false;
    $strong = [];
    $weakFound = [];
    $openRe = (string) ($cfg['open_choice_re'] ?? '');
    foreach ($lines as $line) {
        if ($openRe !== '' && preg_match($openRe, $line) === 1) {
            $open = true;
            if (preg_match('/^support/iu', $line) === 1) {
                $support = true;
            }
        }
        foreach (flow_inkorg_direct_gate_products($line, $cfg) as $p) {
            $strong[$p] = true;
        }
        foreach (flow_inkorg_direct_gate_products($line, $cfg, true) as $p) {
            $weakFound[$p] = true;
        }
    }
    $all = $weakFound;
    $product = '';
    $weak = false;
    if (count($all) > 1) {
        $product = 'flera';
    } elseif (count($all) === 1) {
        $product = (string) array_key_first($all);
        $weak = !isset($strong[$product]);
    }

    return ['lines' => $lines, 'open' => $open, 'support' => $support, 'product' => $product, 'weak' => $weak];
}

/**
 * Kundens egen fritext för frågekontrollen: rensad text utan formulärets etiketter, valda alternativ och spårrester.
 * Negerade frågeord («har ingen fråga», «inga frågor») tas bort så de inte räknas som en fråga.
 *
 * @param array<string, mixed> $cfg
 */
function flow_auto_lead_gate_freetext(array $msg, array $cfg): string
{
    $clean = function_exists('flow_inkorg_clean_message') ? flow_inkorg_clean_message($msg) : (string) ($msg['body'] ?? '');
    $free = trim(flow_auto_customer_freetext($clean));
    if ($free === '') {
        return '';
    }
    $chrome = [];
    $raw = flow_inkorg_direct_gate_raw($msg);
    if (function_exists('flow_inkorg_wix_kontakt_parts')) {
        foreach ((array) (flow_inkorg_wix_kontakt_parts($msg)['interest'] ?? []) as $one) {
            $chrome[mb_strtolower(trim((string) $one))] = true;
        }
    }
    if (function_exists('flow_inkorg_form_selected_answer')) {
        $picked = mb_strtolower(trim(flow_inkorg_form_selected_answer($raw)));
        if ($picked !== '') {
            $chrome[$picked] = true;
        }
    }
    $negRe = '/(?<!\p{L})(?:(?:har|finns)\s+)?(?:ingen|inga|inget|utan)\s+(?:(?:fler|några|andra)\s+)?(?:fråga|frågor|frågetecken|funderingar)(?!\p{L})/iu';
    $keep = [];
    foreach (preg_split("/\r\n|\n|\r/", $free) ?: [] as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        // En rad som slutar med kolon är en formuläretikett, utom när den innehåller ett frågeord («Jag undrar en sak:»).
        if (preg_match('/[:：]\s*$/u', $line) === 1 && preg_match('/(?<!\p{L})(?:undrar|fråga|frågor|funderar|funderingar|vet\s+ni|kan\s+ni|kan\s+man)(?!\p{L})/iu', $line) !== 1) {
            continue;
        }
        if (isset($chrome[mb_strtolower($line)]) || (function_exists('flow_inkorg_wix_interest_choice') && flow_inkorg_wix_interest_choice($line))) {
            continue;
        }
        $keep[] = trim((string) (preg_replace($negRe, ' ', $line) ?? $line));
    }

    return trim(implode("\n", $keep));
}

/**
 * Frågekontrollen som grinden och QuoteEngine delar: flow_auto_lead_questions (på fritext utan formulärets etiketter och negerade
 * frågeord) plus kundens extra ord (frågeord, avvikelser, befintligt/byte, annan produkt än $offer).
 * Saknar kunden grindregler är den exakt flow_auto_lead_questions.
 *
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $thread
 * @return array{has: bool, items: list<string>, why: string}
 */
function flow_auto_lead_questions_checked(array $msg, array $thread = [], string $offer = ''): array
{
    $cfg = flow_inkorg_direct_gate_config();
    if ($cfg === null) {
        return flow_auto_lead_questions($msg, $thread);
    }
    $free = flow_auto_lead_gate_freetext($msg, $cfg);
    $base = flow_auto_lead_questions($msg, $thread, $free);
    $items = $base['items'];
    $extraRe = (string) ($cfg['question_extra'] ?? '') !== '' ? flow_inkorg_direct_gate_word_re((string) $cfg['question_extra']) : '';
    $mine = $offer === '' ? [] : array_map('trim', explode('+', $offer));
    $hit = false;
    foreach (flow_auto_lead_sentences($free) as $sentence) {
        $flag = $extraRe !== '' && preg_match($extraRe, $sentence) === 1;
        if (!$flag && $mine !== []) {
            // En nekad produkt («inget batteri») räknas inte. Otydlig nekning håller.
            // «Batteri till solcellerna» är batteriprodukten själv, inte en andra produkt.
            $strip = (string) ($cfg['other_strip_re'] ?? '');
            $own = in_array('batteri', $mine, true) && $strip !== '' ? (string) (preg_replace($strip, ' ', $sentence) ?? $sentence) : $sentence;
            $text = function_exists('flow_inkorg_wix_drop_negated_products') ? flow_inkorg_wix_drop_negated_products($own) : $own;
            if ($text === null) {
                $flag = true;
            } else {
                foreach (flow_inkorg_direct_gate_products($text, $cfg, true) as $product) {
                    if (!in_array($product, $mine, true)) {
                        $flag = true;
                        break;
                    }
                }
            }
        }
        if ($flag) {
            $items[] = $sentence;
            $hit = true;
        }
    }
    if (!$hit) {
        return $base;
    }
    $items = array_values(array_unique($items));
    if (count($items) > 8) {
        $items = array_slice($items, 0, 8);
        $items[] = '(fler frågor i mejlet)';
    }

    return ['has' => true, 'items' => $items, 'why' => $base['has'] ? $base['why'] : 'fråga i kundens text'];
}

/**
 * Är leadet ett Filial-lead? Filial-formulär (cfg branch_form_re på formulärnamnet) eller flow_inkorg_branch_lead_decision.
 *
 * @param array<string, mixed> $cfg
 * @param list<string> $titles formulärnamn i originalskrivning
 */
function flow_inkorg_direct_gate_is_branch(array $msg, array $cfg, array $titles): bool
{
    $re = (string) ($cfg['branch_form_re'] ?? '');
    if ($re !== '') {
        foreach ($titles as $title) {
            if ($title !== '' && preg_match($re, $title) === 1) {
                return true;
            }
        }
    }
    if (!function_exists('flow_inkorg_branch_lead_decision')) {
        return false;
    }
    try {
        return !empty(flow_inkorg_branch_lead_decision(['first' => $msg, 'messages' => [$msg]])['switch']);
    } catch (\Throwable) {
        return false;
    }
}

/**
 * Direktoffert-grinden. Ren funktion: ingen skrivning, inget utskick, inget xAI-anrop.
 * Formulär-, URL- och valsignaler räknas bara i ett verifierat Wix-formulär (flow_inkorg_direct_gate_verified_form);
 * en köpt källa gäller bara via flow_lead_purchased_material. Annars är resultatet «produkt saknas» utan signaler.
 *
 * @param array<string, mixed> $msg
 * @return array{pass: bool, offer: string, why: string, lead_source: bool, signals: array<string, string>, questions: list<string>}
 */
function flow_inkorg_direct_quote_gate(array $msg): array
{
    $out = ['pass' => false, 'offer' => '', 'why' => 'ingen grind', 'lead_source' => false, 'signals' => [], 'questions' => []];
    $cfg = flow_inkorg_direct_gate_config();
    if ($cfg === null) {
        return $out;
    }
    // dmarc=fail på en köpt källa: grinden kringgår aldrig dmarc-stoppet.
    if (function_exists('flow_lead_purchased_dmarc_fail') && flow_lead_purchased_dmarc_fail($msg)) {
        $out['why'] = 'dmarc';

        return $out;
    }
    $raw = flow_inkorg_direct_gate_raw($msg);
    $subject = (string) ($msg['subject'] ?? '');
    $signals = [];
    $leadSource = false;
    $bought = function_exists('flow_lead_purchased_material') && flow_lead_purchased_material($msg);
    $verified = !$bought && flow_inkorg_direct_gate_verified_form($msg);
    if (!$verified && !$bought) {
        $out['why'] = 'produkt saknas';

        return $out;
    }

    // Formulärnamn (Wix-rubriken i brödtexten och ämnet).
    $forms = (array) $cfg['forms'];
    $formProducts = [];
    $rawTitles = [$subject];
    if (function_exists('flow_inkorg_wix_form_title')) {
        $rawTitles[] = flow_inkorg_wix_form_title($msg);
    }
    if ($verified) {
        foreach (array_unique(array_map('flow_inkorg_direct_gate_form_key', $rawTitles)) as $title) {
            if ($title !== '' && isset($forms[$title])) {
                $leadSource = true;
                $formProducts[(string) $forms[$title]] = true;
            }
        }
    }
    if ($formProducts !== []) {
        $signals['form'] = count($formProducts) > 1 ? 'flera' : (string) array_key_first($formProducts);
    }

    // URL-sökväg (landing_url, landing_path, Sidans URL, länken efter formulärnamnet), bara inom formulärblocket.
    $urlProducts = [];
    foreach ($verified ? flow_inkorg_direct_gate_paths($raw) : [] as $path) {
        foreach ((array) ($cfg['paths'] ?? []) as $prefix => $product) {
            $prefix = (string) $prefix;
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                $urlProducts[(string) $product] = true;
                $leadSource = true;
                break;
            }
        }
    }
    if ($urlProducts !== []) {
        $signals['url'] = count($urlProducts) > 1 ? 'flera' : (string) array_key_first($urlProducts);
    }

    // Köpt källa med fasta fält (Omtago, Nordsolen). Annan köpt källa går till manuell hantering.
    $boughtKnown = false;
    if ($bought) {
        $leadSource = true;
        $platform = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : mb_strtolower(trim((string) ($msg['from'] ?? '')));
        $sourceId = function_exists('flow_lead_source_id') ? flow_lead_source_id($platform) : '';
        $boughtKnown = $sourceId !== '' && in_array($sourceId, (array) ($cfg['bought_known'] ?? []), true);
        if ($boughtKnown && is_callable($cfg['bought_product'] ?? null)) {
            $product = (string) ($cfg['bought_product'])($sourceId, $msg, $raw);
            if ($product !== '') {
                $signals['source'] = $product;
            }
        }
    }

    // Valet i rullistan (bara i ett verifierat Wix-formulär).
    $choice = ['lines' => [], 'open' => false, 'support' => false, 'product' => '', 'weak' => false];
    if ($verified) {
        $choice = flow_inkorg_direct_gate_choice($msg, $raw, $cfg);
        if ($choice['product'] !== '') {
            $signals['choice'] = $choice['product'];
        }
    }
    $out['signals'] = $signals;
    $out['lead_source'] = $leadSource && !$choice['support'];

    // Svar i tråden är inte ett nytt formulär.
    if (preg_match('/^\s*(?:re|sv|aw|fwd|fw|vb|wg)\s*:/iu', $subject) === 1) {
        $out['lead_source'] = false;
        $out['why'] = 'svar';

        return $out;
    }
    // Support till befintlig kund och kontakta-oss-formuläret är support, aldrig direktoffert.
    if ($verified && ((function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg))
        || (function_exists('flow_inkorg_wix_support_form') && flow_inkorg_wix_support_form($msg)))) {
        $out['lead_source'] = false;
        $out['why'] = 'support';

        return $out;
    }
    // Utan någon formulär-, URL-, val- eller köpsignal är mejlet inget formulärlead: inget mer att kontrollera.
    if ($signals === [] && !$bought && !$choice['open']) {
        $out['why'] = 'produkt saknas';

        return $out;
    }
    if (function_exists('flow_test_lead_fields') && !empty(flow_test_lead_fields($msg)['test'])) {
        $out['why'] = 'test';

        return $out;
    }
    if ($bought && !$boughtKnown) {
        $out['why'] = 'okänd köpt källa';

        return $out;
    }
    $products = array_values(array_unique(array_values($signals)));
    if (count($products) > 1 || in_array('flera', $products, true)) {
        $out['why'] = 'motstridiga signaler';

        return $out;
    }
    if ($choice['open']) {
        $out['why'] = 'val annat';

        return $out;
    }
    $strongSignals = array_filter($signals, static fn (string $v, string $k): bool => !($k === 'choice' && $choice['weak']), ARRAY_FILTER_USE_BOTH);
    if ($products === [] || $strongSignals === []) {
        $out['why'] = 'produkt saknas';

        return $out;
    }
    // Ett val ensamt räcker inte: mejlet måste komma från ett känt formulär, en känd landningssida eller en köpt källa.
    if (!$out['lead_source']) {
        $out['why'] = 'leadkälla saknas';

        return $out;
    }
    $product = $products[0];
    if (!in_array($product, (array) ($cfg['direct_offers'] ?? ['laddbox', 'batteri']), true)) {
        $out['why'] = 'sol';

        return $out;
    }
    $out['offer'] = $product;

    $postal = flow_inkorg_direct_gate_postal($raw);
    if ($postal === '' && $bought && function_exists('flow_lead_parse_nordsolen')) {
        $parsed = flow_lead_parse_nordsolen($msg);
        $postal = is_array($parsed) ? preg_replace('/\D+/', '', (string) ($parsed['postal'] ?? '')) : '';
    }
    // Postnummerprefix → bolag och bolagsnamnen kommer helt från kundens config (postal_region, company_branch, company_default).
    // Saknas något av dem stoppar grinden.
    $region = (array) ($cfg['postal_region'] ?? []);
    $want = strlen($postal) === 5 ? (string) ($region[$postal[0]] ?? '') : '';
    $coBranch = (string) ($cfg['company_branch'] ?? '');
    $coDefault = (string) ($cfg['company_default'] ?? '');
    if ($want === '' || $coBranch === '' || $coDefault === '') {
        $out['why'] = 'postnummer';

        return $out;
    }
    if ((flow_inkorg_direct_gate_is_branch($msg, $cfg, $rawTitles) ? $coBranch : $coDefault) !== $want) {
        $out['why'] = 'postnummer';

        return $out;
    }

    $email = function_exists('flow_auto_customer_email') ? flow_auto_customer_email($msg) : '';
    // Samma mottagarkontroll som offertflödet: formulär-, no-reply- och leadplattformsadresser är inte kunden.
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        || (function_exists('flow_auto_service_recipient') && flow_auto_service_recipient($email))) {
        $out['why'] = 'e-post';

        return $out;
    }

    // Service på en befintlig anläggning i kundens egen text är inte en köpförfrågan.
    if (function_exists('flow_inkorg_service_keywords') && flow_inkorg_service_keywords(flow_auto_lead_gate_freetext($msg, $cfg))) {
        $out['why'] = 'service';

        return $out;
    }

    $asked = flow_auto_lead_questions_checked($msg, [], $product);
    if (!empty($asked['has'])) {
        $out['why'] = 'fråga';
        $out['questions'] = array_values(array_map('strval', $asked['items']));

        return $out;
    }

    // Sist: kräver läsning av inkorgen. Samma 7-dagarskontroll som offertflödet.
    if (function_exists('flow_auto_offer_window_for')) {
        $tid = (string) ($msg['thread_id'] ?? $msg['id'] ?? '');
        $window = flow_auto_offer_window_for(['id' => $tid], $msg, [], $product);
        if ((string) ($window['action'] ?? '') === 'blocked') {
            $out['why'] = 'offert redan skickad';

            return $out;
        }
    }
    $out['pass'] = true;
    $out['why'] = '';

    return $out;
}
