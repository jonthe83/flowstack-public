<?php

declare(strict_types=1);

/**
 * Kundfrågor i automatiska leads (CLA-128 steg 1): ska en automatisk offert hållas för att kunden frågar eller vill ha något utöver standardpaketet?
 * Ren klassning utan sidoeffekter: ingen databas, ingen xAI, inget utskick. Utskickskoden använder den i steg 2.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Klassar leadets fritext. has = true betyder att kunden ställer en fråga eller avviker från standardpaketet.
 * Hålls vid «?»-mening (ej formuläretikett «?:»), trigger-ord, önskemål/avvikelse (vill ha + avvikelse, tal+enhet, önskar annat än offert/kontakt), xAI-etikett eller kundens avvikelsekrok. Gränsen är inte textlängd.
 * «Fråga om pris/offert» är själva offertönskan och räknas inte.
 *
 * @return array{has: bool, items: list<string>, why: string}
 */
function flow_auto_lead_questions(array $msg, array $thread = [], ?string $freeOverride = null): array
{
    // $freeOverride: färdig fritext (flow_auto_lead_questions_checked tar bort formulärets etiketter och negerade frågeord först).
    if ($freeOverride !== null) {
        $free = trim($freeOverride);
    } else {
        $clean = function_exists('flow_inkorg_clean_message') ? flow_inkorg_clean_message($msg) : (string) ($msg['body'] ?? '');
        $free = trim(flow_auto_customer_freetext($clean));
    }
    $labels = (array) ($msg['labels'] ?? []);
    $xai = trim((string) ($labels['question'] ?? ($thread['labels']['question'] ?? '')));

    $items = [];
    $flat = $free === '' ? '' : mb_strtolower((string) preg_replace('/\s+/u', ' ', $free));
    foreach (flow_auto_lead_sentences($free) as $sentence) {
        // «Etikett?: värde» är en etikett, inte en kundfråga; trigger-orden får ändå träffa meningen.
        $isQuestion = str_contains($sentence, '?') && preg_match('/\?\s*:/u', $sentence) !== 1;
        // Önskemål gäller inte korta formulärfält («Antal: 10 st»). «Meddelande:» stryks redan i fritexten.
        // En rad med vill/behöver/önskar i etikett eller värde («Jag vill ha: 10 m kabel») är inte en etikett.
        $isLabel = preg_match('/\?\s*:/u', $sentence) === 1
            || (preg_match('/^(\p{Lu}[\p{L}\s\/]{0,40}):\s*(.+)$/u', $sentence, $lm) === 1
                && preg_match('/\b(?:vill|vilja|behöver|önskar)\b/iu', $lm[1] . ' ' . $lm[2]) !== 1);
        $wish = !$isLabel && preg_match(flow_auto_lead_wish_re(), $sentence, $m) === 1
            // kW i en pris-/offertönskan («offert på 10 kW batteri») är produktstorlek och håller inte.
            // «10 m kabel» håller även i en offertmening («önskar offert … med 10 m kabel»).
            && !(($m['tal'] ?? '') !== '' && preg_match('/\d+(?:[.,]\d+)?\s*kw\b/iu', $sentence) === 1
                && preg_match('/\b(?:offert|pris)\p{L}*/iu', $sentence) === 1
                && preg_match('/\d+(?:[.,]\d+)?\s*(?:m|meter|st)\b/iu', $sentence) !== 1);
        if ($isQuestion || $wish || preg_match(flow_auto_lead_trigger_re(), $sentence) === 1) {
            $items[] = $sentence;
        }
    }
    $kund = flow_inkorg_kundregler('lead_question_extra', $free, $msg);
    $kundHit = false;
    if (is_array($kund)) {
        foreach ($kund as $sentence) {
            if (is_string($sentence) && trim($sentence) !== '') {
                $items[] = trim($sentence);
                $kundHit = true;
            }
        }
    }
    $xaiFound = $xai !== '' && str_contains($flat, mb_strtolower((string) preg_replace('/\s+/u', ' ', $xai)));
    if ($xai !== '' && !$xaiFound) {
        $items[] = $xai;
    }
    // Vid tvekan räknas det som fråga (Jonathan): «?»-mening, trigger-ord, xAI-etikett och kundkrok håller. Ingen längdgräns:
    // fritext utan något av dessa (t.ex. «Hej, jag hör av mig.») ger inte hållning.
    $has = $xai !== '' || $kundHit || $items !== [];

    $items = array_values(array_unique($items));
    if (count($items) > 8) {
        $items = array_slice($items, 0, 8);
        $items[] = '(fler frågor i mejlet)';
    }

    $why = match (true) {
        !$has => 'ingen fråga: bara önskan om offert eller tomt',
        $kundHit => 'avvikelse från standardpaketet',
        $xai !== '' => 'xAI-klassningen hittade en fråga',
        default => 'fråga i kundens text',
    };

    return ['has' => $has, 'items' => $items, 'why' => $why];
}

/**
 * Meningar i fritexten, ordagranna (trimmade). Delas vid radbyte och efter . ! ? följt av blanksteg.
 *
 * @return list<string>
 */
function flow_auto_lead_sentences(string $text): array
{
    $parts = preg_split('/(?<=[.!?])\s+|\s*\n+\s*/u', trim($text)) ?: [];

    return array_values(array_filter(array_map('trim', $parts), static fn(string $s): bool => $s !== ''));
}

/** Ord som visar en fråga eller avvikelse (sats med sådant ord pekas ut som item). */
function flow_auto_lead_trigger_re(): string
{
    return '/\b(?:går\s+det|kan\s+(?:ni|man|vi|jag)|hur\s+(?:lång|länge|mycket|många)\p{L}*|vad\s+kostar|kostnad\p{L}*|extra\s*(?:kostnad|avgift|pris|kabel|längd|lång)\p{L}*|extrakostnad\p{L}*|tillägg\p{L}*|i?\s*stället\b|annan|annat\s+än|andra\s+(?:modell|kabel|alternativ|lösning|storlek)\p{L}*|längre|kortare|alternativ\p{L}*|är\s+det\s+möjligt|möjligt\s+att|möjligheten\s+att|undr\p{L}*|fråg(?:a(?!\s+om\s+(?:pris|offert)(?:uppgift|förslag|\b))|or|eställning\p{L}*|etecken)\p{L}*|installationstid\p{L}*|tid\s+för\s+installation\p{L}*)\b/iu';
}

/**
 * Önskemål och avvikelser (CLA-132 återinförd smalare): «vill ha» / «vill att», «behöver», «önskar» + annat än offert/kontakt,
 * tal + enhet (m, meter, kW, st; inte m²). Ren köpönskan («vill ha en laddbox», «behöver offert») träffar inte.
 * Pris-guarden (tal i offert-/prisönskan) sker i flow_auto_lead_questions; gruppen «tal» markerar den branchen.
 */
function flow_auto_lead_wish_re(): string
{
    $ren = '(?:(?:en|ett|er)\s+)?(?:laddbox|elbilsladdare|batteri|solceller|solcellspaket|värmepump)\p{L}*(?:\s+(?:till|på|för|i|hemma)\b[\p{L}\s]*)?\s*[.!,]?\s*(?:tack\p{L}*\s*[.!]?\s*)?$';
    $vill = '(?:vill|vilja)\s+(?:gärna\s+)?ha\s*[:：]?\s+(?!(?:(?:en|ett)\s+)?(?:offert|kontakt|pris|prisuppgift|information|mailoffert)\b)(?!' . $ren . ')';
    $behov = 'behöver\s*[:：]?\s+(?!(?:offert|kontakt)\b)(?!' . $ren . ')';
    $onskar = 'önskar\s*[:：]?\s+(?!(?:offert|kontakt|pris|prisuppgift|prisförslag)\b)';
    $tal = '(?<![\p{L}\d])(?<tal>\d+(?:[.,]\d+)?\s*(?:m|meter|kw|st)(?![\p{L}²³\d]))';

    return '/\b(?:' . $vill . '|' . $behov . '|' . $onskar . '|vill\s+att)\b|' . $tal . '/iu';
}

/**
 * Håller en automatisk offert för att kunden har frågor (CLA-128 steg 2). Ingen sändning, ingen utgående rad, inget send_guard-anrop.
 * Ärendet ligger kvar öppet med anteckning och påminnelse (och, när flow_inkorg_auto_minimal() är av, ett väntande Grok-utkast; annars inget utkast). Säljaren svarar och skickar
 * (Skicka offert / manual_direct med answer, eller det vanliga svarsutkastet). Idempotent: samma fråga ger inga dubbletter.
 *
 * Hållningen är samma ärendemarkering som flow_auto_hold_case (auto_quote_manual): nästa automatiska tick ser den
 * i flow_auto_quote_manual_stop_why och hoppar över raden tills en människa agerat, så ingen loop och inga bränna försök.
 *
 * Utkastet innehåller hälsning, en rad «[Besvara: «…»]» per fråga och mallens brödtext, så säljaren ser vad som ska
 * ersättas. Det blir aldrig automatiskt skickat (state pending, ingen godkännare).
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $lead
 * @param string $to mottagaren offerten hade gått till (QuoteEngine $rcpt), aldrig From (formulärleads har företagets egen adress där)
 * @param string $mailbox säljarens brevlåda enligt QuoteEngine (samma som utskicket)
 * @param array{has: bool, items: list<string>, why: string} $q
 * @return array<string, mixed>
 */
function flow_auto_hold_questions(array $thread, array $msg, array $lead, array $q, string $offer, string $company, bool $dry, string $draftBody = '', string $to = '', string $mailbox = ''): array
{
    $why = 'kunden har frågor';
    $items = array_values(array_filter(array_map('trim', (array) ($q['items'] ?? [])), static fn($s): bool => $s !== ''));
    if ($dry) {
        return ['action' => 'hold', 'why' => $why, 'questions' => $items];
    }
    $tid = (string) ($thread['id'] ?? '');
    $quoted = array_map(static fn(string $s): string => '«' . $s . '»', $items);
    $reminderText = "Kunden har frågor som behöver svar:\n- " . implode("\n- ", $quoted);
    $noteBody = "Ligger kvar eftersom kunden har frågor som behöver svar.\nKundens frågor:\n- " . implode("\n- ", $quoted);
    $minimal = function_exists('flow_inkorg_auto_minimal') ? flow_inkorg_auto_minimal() : true;
    if ($minimal) {
        // Förenklad hantering: öppet ärende, ingen offert, inget utkast, ingen tilldelning. Frågan hanteras manuellt.
        $noteBody .= "\nKunden har en fråga – hanteras manuellt.";
    }
    if ($tid !== '') {
        // flow_auto_note hoppar över en anteckning med exakt samma text, så en andra körning ger ingen dubblett.
        flow_auto_note($tid, $noteBody);
        try {
            flow_inkorg_thread_write($tid, static function (array $t) use ($why): array {
                $t['auto_skip'] = flow_auto_sent_hold_with_source(['why' => $why, 'at' => date('c')], $why);
                $t['auto_quote_manual'] = flow_auto_sent_hold_with_source([
                    'why' => $why,
                    'line' => flow_auto_quote_manual_phrase($why),
                    'at' => date('c'),
                ], $why);
                $t['updated_at'] = date('c');

                return $t;
            });
        } catch (Throwable) {
            flow_auto_quote_manual_remember($tid, $why);
        }
        $draftBody = $minimal ? '' : trim($draftBody);
        if ($draftBody !== '') {
            try {
                // Idempotent per ärende och mejl: samma nyckel skriver över det väntande utkastet.
                flow_inkorg_add_draft($tid, [
                    'kind' => 'reply',
                    'body' => $draftBody,
                    'status_after' => 'waiting_customer',
                    'for_message' => (string) ($msg['id'] ?? ''),
                ], 'Grok Bot', 'grok');
            } catch (Throwable) {
                flow_auto_note($tid, 'Offertutkastet kunde inte sparas. Svara kunden manuellt.');
            }
            if (function_exists('flow_svarsutkast_for_hold')) {
                flow_svarsutkast_for_hold($thread, $msg, $draftBody, $to, $mailbox, $lead, $dry);
            }
        }
    }
    flow_auto_hold_reminder($thread, $msg, $lead, $reminderText, true);

    return ['action' => 'hold', 'why' => $why, 'sent' => 0, 'lead' => $lead, 'questions' => $items];
}
