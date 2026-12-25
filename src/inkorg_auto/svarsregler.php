<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, svarsregler och spärrar för automatiska svar, samt webbens tidsbudget.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** True om kunden har en xAI-nyckel. Nyckeln själv lämnas aldrig ut. */
function flow_auto_ai_key_present(): bool
{
    return flow_xai_key_current() !== null;
}

/** Svarsreglerna ligger hos kunden (krok `svarsregler`, PHP så deployen tar med filen; direktträff svarar 403). Tom sträng: ingen kund-fil. */
function flow_auto_svarsregler_path(): string
{
    $path = flow_ext('svarsregler');

    return is_string($path) ? $path : '';
}

function flow_auto_svarsregler_text(): string
{
    $path = flow_auto_svarsregler_path();
    $file = '';
    if ($path !== '' && is_file($path)) {
        $text = include $path;
        $file = is_string($text) ? trim($text) : '';
    }
    if (function_exists('flow_notiser_text')) {
        return flow_notiser_text('svarsregler', $file);
    }
    return $file;
}

/** Jonathans lärda svarsregler, ordagrant. PHP så filen följer med deploy. src/ är inte nåbar på webben, och direktträff svarar 403. */
function flow_auto_qa_rules_path(): string
{
    return dirname(__DIR__) . '/prompts/qa_rules.php';
}

function flow_auto_qa_rules_text(): string
{
    $path = flow_auto_qa_rules_path();
    if (!is_file($path)) {
        return '';
    }
    $text = include $path;
    return is_string($text) ? trim($text) : '';
}

/** Huvudkontor: laddbox, batteri, sol. Filial: batteri, laddbox. Tomt bolag och tom produkt är samma korta svar. */
function flow_auto_qa_rules_apply(string $company, string $offer): bool
{
    $company = strtolower(trim($company));
    $offer = strtolower(trim($offer));
    if ($company === '' && $offer === '') {
        return true;
    }
    if ($company === 'hq' && in_array($offer, ['laddbox', 'batteri', 'sol'], true)) {
        return true;
    }
    return $company === 'branch' && in_array($offer, ['batteri', 'laddbox'], true);
}

/**
 * Kortsvaret (utkastet). Modell: answer_model i kundens Grok-inställning, annars grok-4.7. Effort: answer_reasoning_effort
 * (none/low/medium/high) i samma fil, annars low på webben och i offertko (8 s curl ryms inte med medium), medium i övrig cron.
 * Oberoende av klassningsmodellen (classify_model). Saknas nycklarna är det som före.
 */
function flow_auto_answer_llm_opts(): array
{
    $cfg = flow_xai_key_current() ?? [];
    $model = trim((string) ($cfg['answer_model'] ?? ''));
    $effort = trim((string) ($cfg['answer_reasoning_effort'] ?? ''));
    if (!in_array($effort, ['none', 'low', 'medium', 'high'], true)) {
        $effort = (flow_auto_llm_is_web_request() || flow_quote_drain_own_job()) ? 'low' : 'medium';
    }

    return [
        'model' => $model !== '' ? $model : 'grok-4.7',
        'reasoning_effort' => $effort,
    ];
}

/**
 * @param list<array{role: string, content: string}> $messages
 * @param array{model?: string, reasoning_effort?: string} $opts
 * @return array<string, mixed>
 */
function flow_auto_llm_payload(array $messages, array $opts = []): array
{
    $payload = [
        'messages' => $messages,
        'temperature' => 0,
        'response_format' => ['type' => 'json_object'],
    ];
    $model = trim((string) ($opts['model'] ?? ''));
    if ($model !== '') {
        $payload['model'] = $model;
    }
    $effort = trim((string) ($opts['reasoning_effort'] ?? ''));
    if ($effort !== '') {
        $payload['reasoning_effort'] = $effort;
    }
    return $payload;
}

/** Belopp som står som kronor i texten. «30 000 kr» och «30.000 kronor» blir 30000. */
function flow_auto_answer_kr_amounts(string $text): array
{
    $out = [];
    if (preg_match_all('/(\d(?:[\d\s\x{00a0}.]*\d)?)\s*(?:kr|kronor|:-)/iu', $text, $m) !== false) {
        foreach ($m[1] as $raw) {
            $d = preg_replace('/\D+/', '', (string) $raw) ?? '';
            if ($d !== '') {
                $out[] = (int) $d;
            }
        }
    }
    return $out;
}

/** Timpris. «1 490 kr per timme», «1 490 kr/h» och «timpris 1 490 kr». */
function flow_auto_answer_hourly_amounts(string $text): array
{
    $out = [];
    $patterns = [
        '/(\d(?:[\d\s\x{00a0}.]*\d)?)\s*(?:kr|kronor)\s*(?:\/\s*h\b|\/\s*tim(?:me)?\b|per\s+timme|i\s+timmen)/iu',
        '/(?:per\s+timme|i\s+timmen|timpris(?:et)?)\s*(?:på|är|av|:)?\s*(\d(?:[\d\s\x{00a0}.]*\d)?)\s*(?:kr|kronor)/iu',
    ];
    foreach ($patterns as $re) {
        if (preg_match_all($re, $text, $m) === false) {
            continue;
        }
        foreach ($m[1] as $raw) {
            $d = preg_replace('/\D+/', '', (string) $raw) ?? '';
            if ($d !== '') {
                $out[] = (int) $d;
            }
        }
    }
    return $out;
}

/**
 * Hårda regler efter modellen. Tom sträng = svaret får följa med.
 * Annars tas hela det korta svaret bort. Offertmallen skickas ändå.
 */
function flow_auto_answer_hard_block(string $answer): string
{
    $raw = trim($answer);
    if ($raw === '') {
        return '';
    }
    $a = mb_strtolower($raw);
    if (preg_match('/dubb(?:el|l)/u', $a) === 1) {
        return 'svaret nämner dubbelt pris';
    }
    $undeducted = preg_match('/utan\s+(?:grön\s+teknik|grönt\s+avdrag|avdrag(?:et)?)|(?:före|innan|exkl(?:usive|\.)?)\s+(?:grön\s+teknik|grönt\s+avdrag|avdrag(?:et)?)|pris(?:et)?\s+utan\s+(?:grön|avdrag)/u', $a) === 1;
    if ($undeducted && flow_auto_answer_kr_amounts($raw) !== []) {
        return 'pris utan grön teknik';
    }
    $parts = preg_split('/(?<=[.!?])\s+|\n+/u', $raw) ?: [$raw];
    foreach ($parts as $part) {
        if (preg_match('/ö[\s-]*drift/ui', $part) !== 1) {
            continue;
        }
        if (!in_array(30000, flow_auto_answer_kr_amounts($part), true)) {
            return 'ö-drift kostar 30 000 kr';
        }
    }
    $material = preg_match('/eget material|egna (?:paneler|montage)|kundköpt|köpt(?:e|a)? (?:själv|panelerna|paneler|panel|material)|(?:ni|du|kunden) (?:har )?köpt/u', $a) === 1;
    if ($material) {
        $hours = flow_auto_answer_hourly_amounts($raw);
        $wrong = array_filter($hours, static fn (int $n): bool => $n !== 1490);
        if ($hours === [] || $wrong !== []) {
            return 'kundköpt material monteras för 1 490 kr per timme';
        }
    }
    return '';
}

/** Kort rad när mallen inte räcker. Inga priser, storlekar eller produktfakta. Offerten är en bilaga. */
function flow_auto_answer_safe_line(): string
{
    return 'Storlek och utformning anpassar vi efter era behov, och det går vi igenom tillsammans utifrån offerten.';
}

/** Frågan kräver ett pris. Tomt grundat svar hålls, den säkra raden räcker inte. */
function flow_auto_answer_needs_unlisted_price(string $question): bool
{
    return preg_match('/vad\s+kostar|hur\s+mycket\s+kostar|vilket\s+pris|\bpriset\b/iu', $question) === 1;
}

/**
 * Kundens kända leadförmedlare som regex-alternativ (kundregel phone_only_broker_re, etapp 11b). Deras bolagsform är inte kundens företag.
 * Kund utan regeln: tom sträng, ingen förmedlare tas bort.
 */
function flow_auto_phone_only_broker_re(): string
{
    return trim((string) flow_inkorg_kundregler('phone_only_broker_re'));
}

/**
 * Tar bort förmedlarens namn och de kända sidfraserna ur texten som BRF/företag-regeln läser.
 * Bara «ditt företag har ett samarbetsavtal med <förmedlare>», «inom ditt företag … avtal med <förmedlare>»
 * och «fler leads till ditt företag». Ord som företag och bolag i kundens egen mening lämnas.
 */
function flow_auto_phone_only_without_broker(string $text): string
{
    $broker = flow_auto_phone_only_broker_re();
    if ($broker === '') {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
    $name = '(?:' . $broker . ')(?:\s+group)?(?:\s+(?:as|ab|hb|kb))?(?:\s+filial(?:\s+\p{L}+)?)?';
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/ditt\s+företag\s+har\s+ett\s+samarbetsavtal\s+med\s+' . $name . '/iu', ' ', $text) ?? $text;
    $text = preg_replace('/inom\s+ditt\s+företag\b[^.\n]{0,80}?avtal\s+med\s+' . $name . '/iu', ' ', $text) ?? $text;
    $text = preg_replace('/fler\s+leads\s+till\s+ditt\s+företag/iu', ' ', $text) ?? $text;
    $text = preg_replace('/\s+(?:från|via|from)\s+(?:' . $broker . ')(?:\.(?:nu|se|com|dk|no))?(?:\/[a-z]{2})?(?:\s*[-–—]\s*' . $name . ')?/iu', ' ', $text) ?? $text;
    $text = preg_replace('/\b(?:' . $broker . ')(?:\s+group)?\s+(?:as|ab|hb|kb)(?:\s+filial(?:\s+\p{L}+)?)?/iu', ' ', $text) ?? $text;
    $text = preg_replace('/\b(?:' . $broker . ')\b/iu', ' ', $text) ?? $text;

    return trim($text);
}

/**
 * BRF, samfällighet, företag med fler än en elbilsladdare, eller utlandet.
 * Tom sträng = vanlig offert. Annars hålls ärendet.
 * Förmedlarens namn och sidfot räknas inte som kundens företag.
 */
function flow_auto_phone_only_kind(string $text): string
{
    $t = mb_strtolower(trim(flow_auto_phone_only_without_broker($text)));
    if ($t === '') {
        return '';
    }
    if (preg_match('/\bbrf\b|bostadsrättsförening|samfällighet/u', $t) === 1) {
        return 'brf';
    }
    if (preg_match('/\b(?:danmark|dansk|norge|norsk|finland|finsk|tyskland|utlandet|utomlands|utanför sverige|köpenhamn|oslo)\b/u', $t) === 1) {
        return 'abroad';
    }
    $company = preg_match('/\b(?:ab|hb|kb)\b|\bföretag\b|\bbolag\b/u', $t) === 1;
    $many = preg_match('/(?:fler\s+än\s+en|flera|två|tre|fyra|\b[2-9]\b).{0,48}(?:elbilsladdare|laddare|laddbox)|(?:elbilsladdare|laddare|laddbox).{0,32}(?:fler|flera|två|tre)/u', $t) === 1;
    if ($company && $many) {
        return 'company';
    }
    return '';
}

/** Fast förslag. Automatiken skickar det inte. */
function flow_auto_phone_only_reply(string $first): string
{
    $hello = $first !== '' ? 'Hej ' . $first . '!' : 'Hej!';
    return $hello . ' Tack, vi hjälper gärna, men jag behöver prata med dig i telefon först. Slå mig en signal så ringer jag upp om jag inte kan svara direkt.';
}

/**
 * Håller ett färdigt svar som bryter mot svarsreglerna. Tom sträng = svaret får följa med mallen.
 * $context är kundens fråga, så taket 50 000 kr bara stoppas när kunden inte själv sagt ensam ägare.
 */
function flow_auto_answer_block(string $answer, string $context = ''): string
{
    $a = mb_strtolower($answer);
    if ($a === '') {
        return '';
    }
    if (preg_match('/19\s*[,.]\s*5\s*k\s*wh/u', $a) === 1) {
        return 'svaret nämner 19,5 kWh';
    }
    if (preg_match('/\b\d+\s*mppt\b|\bmppt\s*\d+\b|(?:två|tre|fyra|fem)\s+mppt/u', $a) === 1) {
        return 'svaret anger antal MPPT';
    }
    if (str_contains($a, 'mppt') && !preg_match('/flera\s+mppt/u', $a)) {
        return 'svaret nämner MPPT';
    }
    foreach (['solis', 'dyness', 'pylontech'] as $brand) {
        if (!str_contains($a, $brand)) {
            continue;
        }
        $parts = preg_split('/(?<=[.!])\s+/u', $a) ?: [$a];
        foreach ($parts as $sentence) {
            if (!str_contains($sentence, $brand)) {
                continue;
            }
            $stopped = preg_match('/säljstopp|\binte\b|\baldrig\b|levde inte upp/u', $sentence) === 1;
            if (!$stopped) {
                return 'svaret rekommenderar ' . $brand;
            }
        }
    }
    if (preg_match('/återkomm/u', $a) === 1) {
        return 'svaret lovar att återkomma';
    }
    if (preg_match('/tyvärr kan (?:vi|jag) inte|tyvärr går det inte/u', $a) === 1) {
        return 'svaret säger nej';
    }
    if (preg_match('/vilket\s+märke.{0,40}växelriktare|vilken\s+växelriktare\s+har|märke\s+på\s+växelriktaren/u', $a) === 1) {
        return 'svaret frågar om växelriktarens märke';
    }
    $sole = preg_match('/ensam\s+ägare|enda\s+ägare/u', mb_strtolower($context)) === 1;
    if (!$sole && preg_match('/50[\s\x{00a0}.]*000/u', $a) === 1) {
        return 'svaret nämner taket 50 000 kr';
    }
    if (preg_match('/från\s*94[\s\x{00a0}.]*000/u', $a) === 1 && preg_match('/\b(?:1[7-9]|[2-9]\d)\s*paneler/u', $a) === 1) {
        return 'från 94 000 kr tillsammans med en större anläggning';
    }
    return '';
}

/** Svaret får bara innehålla siffror, märken och produktord som redan står i mallen. */
function flow_auto_answer_on_facts(string $answer, string $facts): bool
{
    $digits = static function (string $s): array {
        $out = [];
        if (preg_match_all('/\d(?:[\d\s.,]*\d)?/u', $s, $m) !== false) {
            foreach ($m[0] as $num) {
                $d = preg_replace('/\D+/', '', (string) $num) ?? '';
                if ($d !== '') {
                    $out[$d] = true;
                }
            }
        }
        return $out;
    };
    $allowed = $digits($facts);
    foreach (array_keys($digits($answer)) as $d) {
        if (!isset($allowed[$d])) {
            return false;
        }
    }
    $words = ['sigenergy', 'huawei', 'sungrow', 'solaredge', 'powerwall', 'byd', 'pixii', 'ferroamp', 'easee', 'zaptec', 'fox', 'solis', 'pylontech', 'dyness', 'checkwatt', 'tesla', 'enphase', 'elbilsladdare', 'laddbox', 'solceller', 'solpanel', 'solpaneler', 'växelriktare'];
    $a = mb_strtolower($answer);
    $f = mb_strtolower($facts);
    foreach ($words as $w) {
        if (preg_match('/\b' . preg_quote($w, '/') . '\b/u', $a) === 1 && preg_match('/\b' . preg_quote($w, '/') . '\b/u', $f) !== 1) {
            return false;
        }
    }
    return true;
}

/** kWh/kW som texten själv nämner, som siffra utan mellanslag («22 000» → «22000»). */
function flow_auto_answer_capacities(string $text): array
{
    $out = [];
    if (preg_match_all('/(\d(?:[\d\s.,]*\d)?)\s*k\s*w(?:h)?\b/iu', $text, $m) !== false) {
        foreach ($m[1] as $num) {
            $d = preg_replace('/\D+/', '', (string) $num) ?? '';
            $d = ltrim($d, '0');
            if ($d !== '') {
                $out[$d] = true;
            }
        }
    }
    return $out;
}

/** Svaret får inte nämna en annan kapacitet än den kunden själv angett. */
function flow_auto_answer_matches_request(string $answer, string $request): bool
{
    $asked = flow_auto_answer_capacities($request);
    foreach (array_keys(flow_auto_answer_capacities($answer)) as $d) {
        if (!isset($asked[$d])) {
            return false;
        }
    }
    return true;
}

/** Webb (php-fpm) är inte cli/phpdbg. Cron körs som CLI. */
function flow_auto_llm_is_web_request(): bool
{
    $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);

    return $sapi !== 'cli' && $sapi !== 'phpdbg';
}

/** Hela webbens offertförfrågan, inklusive AI och Graph, ska vara klar inom den här tiden. */
function flow_auto_quote_web_budget_seconds(): int
{
    return 30;
}

function flow_auto_quote_begin_web_budget(): void
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !flow_auto_llm_is_web_request()) {
        return;
    }
    if (!isset($GLOBALS['_FLOW_AUTO_QUOTE_BUDGET_START'])) {
        $GLOBALS['_FLOW_AUTO_QUOTE_BUDGET_START'] = hrtime(true);
    }
}

function flow_auto_quote_web_budget_active(): bool
{
    return flow_auto_llm_is_web_request() && isset($GLOBALS['_FLOW_AUTO_QUOTE_BUDGET_START']);
}

function flow_auto_quote_web_remaining_seconds(): int
{
    $budget = flow_auto_quote_web_budget_seconds();
    $start = $GLOBALS['_FLOW_AUTO_QUOTE_BUDGET_START'] ?? null;
    if (!is_int($start)) {
        return $budget;
    }
    $elapsed = (hrtime(true) - $start) / 1e9;

    return max(0, (int) floor($budget - $elapsed));
}
