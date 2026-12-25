<?php

declare(strict_types=1);

/**
 * Inkorg: deterministisk spamkontroll före Grok (KOM-113).
 * Poäng per signalgrupp, tröskel 3. Veto först: en veto blir aldrig skräp.
 * Ingen modell, inget nätverk. Signalerna och orden bor här, inte i flow_inkorg_classify.
 */

function flow_inkorg_spam_threshold(): int
{
    return 3;
}

/** Nyhetsbrevs- och ESP-etiketter. Matchar som egen etikett i avsändarens domän, så underdomäner räknas. */
function flow_inkorg_spam_esp_labels(): array
{
    return ['newslettertogo', 'mailchimp', 'mcsv', 'sendgrid', 'rapidmail', 'cleverreach', 'klaviyo', 'mailgun', 'sendinblue', 'brevo', 'constantcontact', 'campaign-archive', 'campaignmonitor', 'createsend', 'mailjet', 'mailerlite', 'list-manage'];
}

function flow_inkorg_spam_header(array $msg, string $name): string
{
    $want = mb_strtolower($name);
    foreach ((array) ($msg['headers'] ?? []) as $key => $value) {
        if (mb_strtolower((string) $key) !== $want) {
            continue;
        }

        return is_array($value) ? trim(implode(' ', array_map('strval', $value))) : trim((string) $value);
    }

    return '';
}

function flow_inkorg_spam_host(array $msg): string
{
    $from = trim((string) ($msg['from'] ?? ''));
    $at = strrpos($from, '@');

    return $at === false ? '' : strtolower(rtrim(trim(substr($from, $at + 1)), "> .\t"));
}

function flow_inkorg_spam_tokens(string $text): array
{
    return preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/** Svenska, tyska och engelska funktionsord. Räknas per ord i texten. */
function flow_inkorg_spam_language_counts(array $tokens): array
{
    $sv = ['och', 'att', 'det', 'som', 'med', 'för', 'är', 'inte', 'jag', 'vi', 'ni', 'du', 'hej', 'mvh', 'hälsningar', 'kan', 'eller', 'från', 'till', 'våra', 'vår', 'har', 'vill', 'ett', 'detta'];
    $foreign = ['und', 'der', 'die', 'das', 'ist', 'nicht', 'mit', 'für', 'auf', 'sie', 'wir', 'ihre', 'ihr', 'jetzt', 'zum', 'zur', 'bei', 'sich', 'gewinnen', 'oder', 'von', 'dem', 'den', 'ein', 'eine', 'im', 'sind', 'nur', 'alle', 'unser', 'unsere', 'mehr', 'heute', 'kaufen', 'sichern', 'bis', 'the', 'and', 'with', 'you', 'your', 'for', 'are', 'our', 'this', 'now', 'click', 'here', 'from', 'dear', 'get', 'free', 'offer', 'sale', 'win', 'today', 'we', 'not', 'of'];
    $svHits = 0;
    $foreignHits = 0;
    foreach ($tokens as $t) {
        if (in_array($t, $sv, true)) {
            $svHits++;
        } elseif (in_array($t, $foreign, true)) {
            $foreignHits++;
        }
    }

    return ['sv' => $svHits, 'foreign' => $foreignHits];
}

/** Ord som visar svenskt produktämne. «Solar» och tyska «Batterie» räknas inte. */
function flow_inkorg_spam_has_product(string $text): bool
{
    return preg_match('/(?<!\p{L})(?:sol|solcell\w*|solpanel\w*|batteri(?:et|er|ets|erna|lager|backup)?|elbilsladdare\w*|laddbox\w*)(?!\p{L})/iu', $text) === 1;
}

/** Standardorter (svenska). Kan ersättas under Regler (spam_english.places). */
function flow_inkorg_spam_default_places(): array
{
    return ['stockholm', 'göteborg', 'filial', 'huvudkontor', 'uppsala', 'västerås', 'örebro', 'linköping', 'helsingborg', 'jönköping', 'norrköping', 'lund', 'umeå', 'gävle', 'sundsvall', 'solna', 'sollentuna', 'huddinge', 'södertälje', 'nacka', 'täby', 'lidingö', 'sigtuna', 'kalmar', 'karlstad', 'halmstad', 'eskilstuna', 'trollhättan', 'borås', 'växjö', 'luleå', 'östersund', 'falun', 'visby', 'sundbyberg', 'botkyrka', 'haninge', 'nyköping', 'kristianstad', 'varberg', 'skövde'];
}

/** Standardsignaler för engelsk-regeln: engelska funktionsord, svenska orter och adressord. */
function flow_inkorg_spam_english_defaults(): array
{
    return [
        'function_words' => ['the', 'and', 'with', 'you', 'your', 'for', 'are', 'our', 'this', 'that', 'from', 'have', 'will', 'price', 'prices', 'valid', 'until', 'offers', 'offer', 'special', 'dear', 'best', 'regards'],
        'places' => flow_inkorg_spam_default_places(),
        'address_words' => ['gatan', 'vägen', 'gränd', 'allén', 'torg', 'torget', 'plan', 'stigen', 'backen'],
    ];
}

/** Gör en lista av fritext (komma eller radbrytning). Små bokstäver, bara bokstäver och bindestreck, högst 200 poster. */
function flow_inkorg_spam_signal_list(mixed $raw): array
{
    $parts = is_array($raw) ? $raw : (preg_split('/[,\n\r;]+/u', (string) $raw) ?: []);
    $out = [];
    foreach ($parts as $p) {
        $w = mb_strtolower(trim((string) $p));
        if ($w !== '' && mb_strlen($w) <= 40 && preg_match('/^[\p{L}\- ]+$/u', $w) === 1) {
            $out[$w] = true;
        }
    }

    return array_slice(array_keys($out), 0, 200);
}

/**
 * Engelsk-regelns inställning ur settings.json (nyckel spam_english). Saknas nyckeln gäller kodens standard:
 * på för Huvudkontor och Filial, signaler från koden. Tom lista = kodens standard.
 *
 * @return array{enabled: array<string, bool>, signals: array<string, list<string>>, custom: array<string, bool>}
 */
function flow_inkorg_spam_english_settings(): array
{
    $d = function_exists('flow_inkorg_json_file') ? flow_inkorg_json_file('settings.json') : null;
    $cfg = is_array($d) && is_array($d['spam_english'] ?? null) ? $d['spam_english'] : [];
    $defaults = flow_inkorg_spam_english_defaults();
    $enabled = [];
    foreach (['hq', 'branch'] as $c) {
        $v = $cfg[$c] ?? null;
        $enabled[$c] = $v === null ? true : ($v === true || $v === 1 || $v === '1' || $v === 'true');
    }
    $signals = [];
    $custom = [];
    foreach ($defaults as $key => $def) {
        $own = flow_inkorg_spam_signal_list($cfg[$key] ?? []);
        $signals[$key] = $own !== [] ? $own : $def;
        $custom[$key] = $own !== [];
    }

    return ['enabled' => $enabled, 'signals' => $signals, 'custom' => $custom];
}

/** Sparar bara nyckeln spam_english i settings.json. Övriga nycklar lämnas. */
function flow_inkorg_spam_english_save(array $in): array
{
    $new = [];
    foreach (['hq', 'branch'] as $c) {
        $new[$c] = !empty($in['english_' . $c]);
    }
    foreach (['function_words', 'places', 'address_words'] as $key) {
        $new[$key] = flow_inkorg_spam_signal_list($in['english_' . $key] ?? '');
    }

    return flow_inkorg_locked('settings.json', function (?array $d) use ($new) {
        $d = $d ?? [];
        $d['spam_english'] = $new;
        flow_inkorg_section_mark($d, 'spam_english');

        return [$d, $d];
    });
}

/** Svensk ort eller svenskt telefonnummer. Enkel träff, ingen adressvalidering. $places ersätter standardorterna. */
function flow_inkorg_spam_has_swedish_place_or_phone(string $text, ?array $places = null): bool
{
    $list = $places !== null && $places !== [] ? $places : flow_inkorg_spam_default_places();
    $towns = implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $list));
    if (preg_match('/(?<!\p{L})(?:' . $towns . ')(?!\p{L})/iu', $text) === 1) {
        return true;
    }

    return preg_match('/(?<!\d)(?:\+46|0)[\s\-]?\d(?:[\s\-]?\d){6,9}(?!\d)/', $text) === 1;
}

/** Svensk adress: gatuord (gatan, vägen, gränd, allén, torg) eller svenskt postnummer (123 45). */
function flow_inkorg_spam_has_swedish_address(string $text, ?array $words = null): bool
{
    $list = $words !== null && $words !== [] ? $words : flow_inkorg_spam_english_defaults()['address_words'];
    $alt = implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), $list));
    if (preg_match('/(?<!\p{L})\p{L}*(?:' . $alt . ')(?!\p{L})/iu', $text) === 1) {
        return true;
    }

    return preg_match('/(?<!\d)\d{3}\s?\d{2}(?!\d)/', $text) === 1;
}

/** Engelsk text: engelska funktionsord väger tyngre än svenska och tyska. Tyska mejl träffas inte. */
function flow_inkorg_spam_is_english(string $text, ?array $words = null): bool
{
    $en = $words !== null && $words !== [] ? $words : flow_inkorg_spam_english_defaults()['function_words'];
    $de = ['und', 'der', 'die', 'das', 'ist', 'nicht', 'mit', 'für', 'auf', 'sie', 'wir', 'ihre', 'ihr', 'jetzt', 'zum', 'zur', 'bei', 'sich', 'oder', 'von', 'dem', 'den', 'ein', 'eine', 'sind', 'nur', 'alle', 'unser', 'unsere', 'mehr', 'heute'];
    $tokens = flow_inkorg_spam_tokens($text);
    $counts = flow_inkorg_spam_language_counts($tokens);
    $enHits = 0;
    $deHits = 0;
    foreach ($tokens as $t) {
        if (in_array($t, $en, true)) {
            $enHits++;
        } elseif (in_array($t, $de, true)) {
            $deHits++;
        }
    }

    return $enHits >= 4 && $enHits > $deHits * 2 && $enHits > $counts['sv'] * 2;
}

/** Bolag för ett mejl: mejlbox (graph_mailbox, mailbox, to) mot bolagens domän eller id, annars standardbolaget. */
function flow_inkorg_spam_company(array $msg): string
{
    $ids = function_exists('flow_company_scan_ids') ? flow_company_scan_ids() : [];
    $box = mb_strtolower(implode(' ', [(string) ($msg['graph_mailbox'] ?? ''), (string) ($msg['mailbox'] ?? ''), implode(' ', array_map('strval', (array) ($msg['to'] ?? [])))]));
    $source = (string) ($msg['source'] ?? '');
    foreach ($ids as $id) {
        if ($source === 'graph-' . $id || ($box !== '' && (flow_inkorg_mailbox_in_company_domain($box, $id) || str_contains($box, $id)))) {
            return (string) $id;
        }
    }

    return function_exists('flow_company_fallback') ? flow_company_fallback() : '';
}

/** Engelsk-regeln: engelskt mejl utan svensk ort, adress eller telefon. Returnerar orsak eller ''. Gäller bara när bolagets brytare är på. */
function flow_inkorg_spam_english_reason(array $msg, string $text): string
{
    $cfg = flow_inkorg_spam_english_settings();
    $company = flow_inkorg_spam_company($msg);
    if (empty($cfg['enabled'][$company])) {
        return '';
    }
    $sig = $cfg['signals'];
    if (!flow_inkorg_spam_is_english($text, $sig['function_words'])) {
        return '';
    }
    if (flow_inkorg_spam_has_swedish_place_or_phone($text, $sig['places']) || flow_inkorg_spam_has_swedish_address($text, $sig['address_words'])) {
        return '';
    }

    return 'Spam: engelska utan svensk ort, adress eller telefon';
}

/** Tydligt transaktionellt. Samma anda som transaktionsordlistan i klassningen, men smalare. */
function flow_inkorg_spam_transactional(string $text): bool
{
    return preg_match('/(?<!\p{L})(?:order(?:bekr\p{L}*|nr|nummer)?|kvitto\p{L}*|faktura\p{L}*|föranmälan\p{L}*|rma|invoice|receipt|shipment|payment)(?!\p{L})/iu', $text) === 1;
}

/**
 * Verksamhetsmejl som kräver åtgärd, även på engelska eller tyska: en uttrycklig begäran (please confirm, bitte)
 * tillsammans med ett eget order-, ärende- eller fakturanummer. «Please confirm your order» utan nummer räcker inte.
 */
function flow_inkorg_spam_action_request(string $text): bool
{
    $ask = preg_match('/(?<!\p{L})(?:please (?:confirm|reply|respond|send|provide|advise|update|check|arrange)|kindly (?:confirm|reply|send|advise)|we need you to|bitte (?:bestätigen|senden|antworten|prüfen))(?!\p{L})/iu', $text) === 1;
    $ref = preg_match('/(?<!\p{L})(?:order|invoice|po|ticket|case|rma|bestellung|rechnung)\s?(?:no\.?|nr\.?|number|#)?\s?[A-Z]{0,3}-?\d{3,}(?!\p{L})/iu', $text) === 1;

    return $ask && $ref;
}

/** Vetoregler. Returnerar en orsak, eller '' när inget veto gäller. */
function flow_inkorg_spam_veto(array $msg, string $text): string
{
    if (function_exists('flow_inkorg_klassning_lead_sender') && flow_inkorg_klassning_lead_sender($msg)) {
        return 'köpt lead';
    }
    if (function_exists('flow_inkorg_klassning_own') && flow_inkorg_klassning_own($msg)) {
        return 'egen avsändare';
    }
    if (flow_inkorg_spam_transactional($text)) {
        return 'transaktionellt';
    }
    if (flow_inkorg_spam_action_request($text)) {
        return 'verksamhetsmejl som kräver åtgärd';
    }
    $counts = flow_inkorg_spam_language_counts(flow_inkorg_spam_tokens($text));
    $swedishSender = str_ends_with(flow_inkorg_spam_host($msg), '.se') || flow_inkorg_spam_host($msg) === 'se';
    $question = preg_match('/\?|(?<!\p{L})(?:kan ni|hur|vad|vilka|vilket|undrar|kostar|offert)(?!\p{L})/iu', $text) === 1;
    if (flow_inkorg_spam_has_product($text) && $question && ($swedishSender || $counts['sv'] >= 2)) {
        return 'svensk fråga om sol, batteri eller laddning';
    }

    return '';
}

/**
 * Poängsätter ett mejl. Returnerar null när det inte är skräp, annars labels (type Skräp).
 * Anropas bara från flow_inkorg_classify efter regler och lead-klassning, och i inbox.spam_precheck.
 */
function flow_inkorg_spam_precheck(array $msg): ?array
{
    $subject = (string) ($msg['subject'] ?? '');
    $body = mb_substr((string) ($msg['body'] ?? $msg['body_text'] ?? ''), 0, 4000);
    $text = $subject . "\n" . $body;
    if (trim($text) === '') {
        return null;
    }
    if (flow_inkorg_spam_veto($msg, $text) !== '') {
        return null;
    }

    // Engelsk-regeln (redigerbar under Regler): efter veto, oberoende av poängtröskeln.
    $english = flow_inkorg_spam_english_reason($msg, $text);
    if ($english !== '') {
        return [
            'type' => 'Skräp',
            'action' => flow_inkorg_derived_action('Skräp'),
            'priority' => flow_inkorg_default_priority('Skräp'),
            'confidence' => 95,
            'intent' => 'skrap',
            'source' => 'precheck',
            'reason' => $english,
            'needs_review' => false,
        ];
    }

    $score = 0;
    $hits = [];
    $kinds = [];

    // Mejlhuvud (en grupp, 2 poäng).
    if (flow_inkorg_spam_header($msg, 'List-Unsubscribe') !== '' || flow_inkorg_spam_header($msg, 'List-Unsubscribe-Post') !== '' || flow_inkorg_spam_header($msg, 'List-Id') !== '') {
        $score += 2;
        $hits[] = 'List-Unsubscribe';
        $kinds['nyhetsbrev'] = true;
    } elseif (preg_match('/\bbulk\b/iu', flow_inkorg_spam_header($msg, 'Precedence')) === 1) {
        $score += 2;
        $hits[] = 'Precedence bulk';
        $kinds['nyhetsbrev'] = true;
    }

    // Känd nyhetsbrevs- eller ESP-domän, även underdomän (2 poäng).
    $labels = explode('.', flow_inkorg_spam_host($msg));
    if (array_intersect($labels, flow_inkorg_spam_esp_labels()) !== []) {
        $score += 2;
        $hits[] = 'ESP-domän';
        $kinds['nyhetsbrev'] = true;
    }

    // Länk till webbversion (1 poäng).
    if (preg_match('/webbversion|web[- ]version|view (?:this (?:email|mail|message) )?in (?:your )?browser|im browser (?:an)?sehen|(?:visa|öppna) i webbl[äa]saren/iu', $text) === 1) {
        $score += 1;
        $hits[] = 'webbversion';
        $kinds['nyhetsbrev'] = true;
    }

    // Främmande språk utan svenskt produktord, svensk ort eller telefon (2 poäng).
    $counts = flow_inkorg_spam_language_counts(flow_inkorg_spam_tokens($text));
    $foreign = $counts['foreign'] >= 3 && $counts['foreign'] > $counts['sv'] * 2;
    if ($foreign && !flow_inkorg_spam_has_product($text) && !flow_inkorg_spam_has_swedish_place_or_phone($text)) {
        $score += 2;
        $hits[] = 'främmande språk';
    }

    // Tävling, vinster och grossistrabatt (2 poäng). Svenskt «tävling» räknas bara med kampanjord eller i främmande språk.
    $strongPromo = preg_match('/gewinn|verlos|tombola|(?<!\p{L})win (?:a|an|your)(?!\p{L})|\d{1,3}\s?%\s?(?:auf|off)(?!\p{L})/iu', $text) === 1;
    $svPromo = preg_match('/(?<!\p{L})tävling\p{L}*/iu', $text) === 1
        && ($foreign || preg_match('/(?<!\p{L})(?:rabatt\p{L}*|erbjud\p{L}*|kampanj\p{L}*|gratis)(?!\p{L})/iu', $text) === 1);
    if ($strongPromo || $svPromo) {
        $score += 2;
        $hits[] = 'tävling eller rabatt';
    }

    if ($score < flow_inkorg_spam_threshold() || $hits === []) {
        return null;
    }
    $kind = isset($kinds['nyhetsbrev']) ? 'nyhetsbrev' : 'reklam';

    return [
        'type' => 'Skräp',
        'action' => flow_inkorg_derived_action('Skräp'),
        'priority' => flow_inkorg_default_priority('Skräp'),
        'confidence' => 95,
        'intent' => 'skrap',
        'source' => 'precheck',
        'reason' => 'Spam: ' . $kind . ' (' . implode(', ', array_slice($hits, 0, 3)) . ')',
        'needs_review' => false,
    ];
}

/** Regelraderna på Regler-sidan. Icke-redigerbara och samma för båda bolagen. */
function flow_inkorg_spam_precheck_lines(): array
{
    return [
        'Kontrollen körs före Grok. En träff ger typen Skräp med en kort orsak, och Grok anropas inte.',
        'Poäng: List-Unsubscribe, List-Unsubscribe-Post, List-Id eller Precedence: bulk ger 2.',
        'Poäng: avsändare på känd nyhetsbrevs- eller ESP-domän, även underdomän, ger 2.',
        'Poäng: länk till webbversion («view in browser», «im Browser ansehen», «visa i webbläsaren») ger 1.',
        'Poäng: främmande språk utan svenskt produktord (sol, solcell, batteri, elbilsladdare), utan svensk ort eller telefon, ger 2.',
        'Poäng: tävling, vinst eller grossistrabatt («Gewinnen», «iPad gewinnen», «% auf», «win a») ger 2. Svenskt «tävling» räknas bara med rabatt, erbjudande, kampanj eller gratis, eller i främmande språk.',
        'Tröskeln är 3 poäng. En enda signal räcker inte.',
        'Engelska: ett engelskt mejl utan svensk ort, adress (gatan, vägen, gränd, allén, torg, postnummer) eller telefon blir Skräp oavsett poäng. På/av per bolag och signallistorna redigeras nedan.',
        'Veto, aldrig skräp: köpt lead, egen avsändare, transaktionella mejl (order, kvitto, faktura, föranmälan, RMA), och svensk fråga om sol, solcell, batteri eller elbilsladdare från svensk avsändare.',
    ];
}

/** Ämne till dry-svaret: e-postadresser och telefonnummer ersätts, högst 120 tecken. Ett ämne som inte går att rensa blir tomt. */
function flow_inkorg_spam_clean_subject(string $subject): string
{
    $clean = preg_replace('/[\p{L}\d._%+\-]+@[\p{L}\d.\-]+\.\p{L}{2,}/u', '[e-post]', $subject) ?? '';
    $clean = preg_replace('/(?<!\d)(?:\+46|0)[\s\-]?\d(?:[\s\-]?\d){6,9}(?!\d)/', '[telefon]', $clean) ?? '';

    return mb_substr($clean, 0, 120);
}

/**
 * inbox.spam_precheck. dry=1 är standard: listar ärenden (30 dagar, högst) som kontrollen skulle flytta till Skräp.
 * Varje post har thread_id, subject, type och reason. Ämnet är kvar men med e-post och telefon ersatta; namn i ämnet rensas inte.
 * dry=0 kräver thread_id och confirm=CONFIRM och flyttar bara det ärendet. Svaret innehåller ingen adress, text eller ämne.
 */
function flow_inkorg_spam_precheck_hook(array $input): array
{
    $raw = $input['dry'] ?? 1;
    $dry = !($raw === false || in_array(strtolower(trim((string) $raw)), ['0', 'false', 'no'], true));
    $tid = trim((string) ($input['thread_id'] ?? ''));

    if (!$dry) {
        if ($tid === '' || ($input['confirm'] ?? '') !== 'CONFIRM') {
            return ['ok' => false, 'error' => 'dry=0 kräver thread_id och confirm=CONFIRM.'];
        }
        $target = null;
        foreach (flow_inkorg_threads() as $t) {
            if ((string) $t['id'] === $tid) {
                $target = $t;
            }
        }
        if ($target === null) {
            return ['ok' => false, 'error' => 'Ärendet finns inte.'];
        }
        $last = (array) $target['last'];
        $hit = flow_inkorg_spam_precheck($last);
        if ($hit === null) {
            return ['ok' => true, 'moved' => false, 'thread_id' => $tid, 'reason' => 'Ingen spamträff.'];
        }
        if ((string) ($last['labels']['type'] ?? '') === 'Skräp') {
            return ['ok' => true, 'moved' => false, 'thread_id' => $tid, 'reason' => 'Redan Skräp.'];
        }
        $labels = flow_inkorg_finish_labels($hit, $last);
        flow_inkorg_history_locked($tid);
        flow_inkorg_update((string) $last['id'], function (array $m) use ($labels) {
            $m['labels'] = $labels;

            return $m;
        });
        flow_inkorg_list_refresh_thread($tid);
        flow_inkorg_spam_finish($tid, 'precheck');

        return ['ok' => true, 'moved' => true, 'thread_id' => $tid, 'type' => 'Skräp', 'reason' => (string) $labels['reason']];
    }

    $days = max(1, min(30, (int) ($input['days'] ?? 30)));
    $cutoff = time() - $days * 86400;
    $items = [];
    foreach (flow_inkorg_threads() as $t) {
        $last = (array) $t['last'];
        $current = (string) ($last['labels']['type'] ?? '');
        if ($current === 'Skräp' || strtotime((string) ($last['received_at'] ?? '')) < $cutoff) {
            continue;
        }
        $hit = flow_inkorg_spam_precheck($last);
        if ($hit === null) {
            continue;
        }
        $items[] = [
            'thread_id' => (string) $t['id'],
            'subject' => flow_inkorg_spam_clean_subject((string) ($last['subject'] ?? '')),
            'type' => $current,
            'reason' => (string) $hit['reason'],
        ];
    }

    return ['ok' => true, 'dry' => true, 'days' => $days, 'count' => count($items), 'items' => $items];
}
