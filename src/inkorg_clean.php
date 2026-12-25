<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/inkorg/lank_text.php';

/*
 * Rensad brödtext för visning och förhandsvisning. Originalet i SQL rörs inte.
 * Kända leadkällor har egna mönster. Övrigt lärs: en rad som finns i minst tre mejl
 * från samma källa är standardtext, om den inte ser ut som kunduppgift.
 *
 * Tre nivåer, samma två ingångar (flow_inkorg_clean_scrub_line och
 * flow_inkorg_open_message_text). Lätt är dagens regler och behåller fältetiketter.
 * Mellan är den tvättade vyn. Där och på hård tas länkar bort, även korta och
 * nakna domäner, tillsammans med fristående mallrader (partnerportal, visa i
 * webbläsare, Wix-sidfot). En mening som bara nämner orden lämnas. Godkända
 * formuläretiketter faller bort och värdet stannar. Hård lämnar bara kärntexten,
 * kortad. Originalet i SQL rörs inte.
 */

/** lätt, mellan eller hård. Okänt värde är lätt, så gamla anrop beter sig som förut. */
function flow_inkorg_clean_level_name(string $level): string
{
    $level = mb_strtolower(trim($level));
    return match ($level) {
        'mellan', 'medium' => 'mellan',
        'hård', 'hard' => 'hård',
        default => 'lätt',
    };
}

function flow_inkorg_clean_level_rank(string $level): int
{
    return match (flow_inkorg_clean_level_name($level)) {
        'hård' => 2,
        'mellan' => 1,
        default => 0,
    };
}

/**
 * Generation för härledd tvättcache. Visningen läser alltid det lagrade mejlet,
 * även sådant som importerades innan regeln. Originalet skrivs inte om.
 * En äldre cache utan den här generationen används inte.
 */
function flow_inkorg_clean_rev(): string
{
    return '4';
}

/**
 * Tar bort Help Scout-länkar (nöjdhet, notis, konversation) och {#HS:…}-koder.
 * Samma text en gång till ändras inte. Kundens egen text lämnas kvar.
 */
function flow_inkorg_strip_hs_junk(string $text): string
{
    if ($text === '') {
        return '';
    }
    if (stripos($text, 'helpscout.') === false && stripos($text, '{#HS:') === false) {
        return $text;
    }
    $text = preg_replace('~<a\b[^>]*helpscout\.(?:net|com)[^>]*>.*?</a>~isu', '', $text) ?? $text;
    $text = preg_replace('/\{#HS:[^{}]{0,80}\}/iu', '', $text) ?? $text;
    $text = preg_replace('~(?<![\w@./])(?:(?:https?:)?//)?(?:[a-z0-9-]+\.)*helpscout\.(?:net|com)\b[^\s<>"\']*~iu', '', $text) ?? $text;
    $text = preg_replace('/[ \t]{2,}/u', ' ', $text) ?? $text;
    $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

    return trim($text);
}

function flow_inkorg_html_to_text(string $body): string
{
    $body = str_replace("\r", '', $body);
    $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!preg_match('/<(?:html|head|body|div|p|br|table|td|tr|span|a|style|script|li|img|font|center|blockquote|h[1-6]|meta|!doctype)\b/i', $body)) {
        return $body;
    }
    $body = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $body) ?? $body;
    $body = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $body) ?? $body;
    $body = preg_replace('/<\/\s*(?:p|div|tr|h[1-6]|li|table|blockquote)\s*>/i', "\n", $body) ?? $body;
    $body = preg_replace('/<\/\s*t[dh]\s*>/i', "\t", $body) ?? $body;
    $body = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $body = flow_inkorg_clean_invisibles($body);
    $body = preg_replace('/[ \t]*\t[ \t]*/', "\t", $body) ?? $body;
    $body = preg_replace('/[ ]{2,}/', ' ', $body) ?? $body;
    return $body;
}

function flow_inkorg_clean_platform(array $msg): string
{
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    return function_exists('flow_lead_platform') ? flow_lead_platform($from) : '';
}

/** Nyckel för «samma källa»: leadplattform, annars avsändaradressen. */
function flow_inkorg_clean_source_key(array $msg): string
{
    $platform = flow_inkorg_clean_platform($msg);
    if ($platform !== '') {
        return 'platform:' . $platform;
    }
    return 'from:' . mb_strtolower(trim((string) ($msg['from'] ?? '')));
}

/** @return list<string> */
function flow_inkorg_clean_patterns(string $platform): array
{
    $common = [
        '/^[-_=*·.•]{3,}$/u',
        '/^©/',
        '/^(?:unsubscribe|avregistrera(?:\s+dig)?(?:\s+här)?|avprenumerera|avsluta prenumeration|opt[- ]?out|e-?postinställningar|hantera prenumeration|email preferences)\b[.!?]*\s*(?::\s*\S+)?\s*$/iu',
        '/^[\p{L}0-9][\p{L}0-9.\'’\-]*(?:\s+[\p{L}0-9.\'’\-]+)*\s*[·•|]\s*villkor\s*[·•|]\s*integritet[.!?]*\s*$/iu',
        '/^(?:view in browser|visa i webbläsaren?|öppna i webbläsaren?|view this (?:e-?mail|message) in your browser)[.!?]*\s*$/iu',
        '/^(?:detta är en notis från weply\.?\s*)?svara inte på detta mejl[.!?]*\s*$/iu',
        '/^do not reply[.!?]*\s*$/iu',
        '/^don\'t want to receive these emails\?(?:\s+unsubscribe\b\s*:?\s*\S*)?[.!?]*\s*$/iu',
        '/^detta är ett automatiskt meddelande[.!?]*\s*$/iu',
        '/^automatiskt meddelande[.!?]*\s*$/iu',
        '/^this (?:e-?mail|message) was sent(?: to you)?(?: via \S+)?(?:\.\s*create your own (?:free )?website(?: on(?: \S+)?)?)?[.!?]*\s*$/iu',
        '/^(?:integritetspolicy|privacy policy|all rights reserved|alla rättigheter(?: förbehållna)?|användarvillkor|terms of service)[.!?]*\s*$/iu',
        '/^(org\.?\s*nr|organisationsnummer)\b/iu',
        '/^(?:skickat från min |sent from my )\S/',
        '/^(?:följ oss|follow us)[.!?]*\s*$/iu',
        '/^(?:läs mer|klicka här|logga in|se (?:förfrågan|lead|ärendet)|open (?:the )?lead|view (?:the )?lead).{0,80}https?:\/\//iu',
        '/^>+/',
        '/^(?:https?:\/\/)?(?:[\w.-]+\.)?(?:list-manage\.com|trk\.|track\.|click\.)\S*$/i',
        '/^(?:mailchimp|getdrip\.com\/unsubscribe)[.!?]*\s*$/i',
    ];
    $wix = [
        '/^submission summary\s*:?\s*$/i',
        '/^you can view this submission(?: in your site dashboard)?[.!?]*\s*$/i',
        '/^form (name|id)$/i',
        '/^page url$/i',
        '/^powered by wix(?:\.\s*privacy policy)?(?:\.\s*unsubscribe)?[.!?]*\s*$/i',
        '/^create your own (?:free )?website(?: on(?: wix\.com)?)?[.!?]*\s*$/i',
        '/^wix\.com$/i',
        '/^this email was sent(?: to you)? via wix(?:\. create your own (?:free )?website(?: on(?: wix\.com)?)?)?[.!?]*\s*$/i',
        '/^new form submission[.!?]*\s*$/i',
        '/^kan du inte se meddelandet\??\s*visa i en webbläsare[.!?]*\s*$/iu',
        '/^view submissions[.!?]*\s*$/i',
        '/^if you think this submission is suspicious, report it as spam[.!?]*\s*$/i',
        '/^det här mejl(?:at|et) har skickats som en avisering\b/iu',
        '/^kontakt\s+formulär$/iu',
    ];
    $by = [
        'wix-forms.com' => $wix,
        'crm.wix.com' => $wix,
        'wix.com' => $wix,
        'stores-emails.com' => $wix,
        'weply.se' => $weply = [
            '/^via weply\b/iu',
            '/^weply(\s+ab)?$/iu',
            '/^detta är en notis från weply\b/iu',
            '/^ny förfrågan via weply/iu',
            '/weply\.(?:se|dk)\/(?:leads|unsubscribe|avregistrera)/i',
            '/,\s*weply\s*$/iu',
            '/^du fick det här e-?mailet eftersom/iu',
            '/^id\s*#/iu',
            '/^kontakta oss\s+0\d/iu',
            '/^den här chatten bemannas av människor/iu',
            '/^vad händer nu\?\s*$/iu',
            '/^ring leadet!?\s*$/iu',
            '/^om du inte är den avsedda mottagaren/iu',
        ],
        'weply.dk' => $weply,
        'brabyggfirmor.se' => [
            '/^bra byggfirmor(?:\.se)?\s*$/iu',
            '/^(?:https?:\/\/)?(?:www\.)?brabyggfirmor\.se\S*$/i',
            '/^logga in för att se förfrågan/iu',
        ],
        'leadkit.com' => $leadkit = [
            '/^ny lead från leadkit/iu',
            '/leadkit\b.{0,40}(fler leads|more leads|till ditt företag)/iu',
            '/leadkit\.com\/(app|unsubscribe|leads)/i',
            '/^leadkit$/iu',
            '/leadkit-(?:lead-id|field-)/i',
            '/\[leadkit inbox\]/i',
            '/hantera i leadkit inbox/iu',
            '/^färska leads förfaller fort\b/iu',
            '/^ring\s+e-post\s*$/iu',
        ],
        'nettbureau.no' => $leadkit,
        'nettbureau.se' => $leadkit,
        'drip.se' => $drip = [
            '/\[drip logo\]/i',
            '/^lycka till!?\s*mvh gustav/iu',
            '/^lycka till!?\s*$/iu',
            '/^mvh[,!]?\s*$/iu',
            '/^gustav\s*(?:&|och)\s*alex\b/iu',
            '/^hitta-?solceller(?:\.se)?\s*$/iu',
            '/^to make sure you keep getting these emails\b/i',
            '/^minneapolis,\s*mn\b/i',
            '/^401\s+N\s+Washington\s+Ave\b/i',
            '/^(?:https?:\/\/)?(?:[\w.-]+\.)?(?:getdrip\.com|sendgrid\.net)\S*$/i',
        ],
        'getdrip.com' => $drip,
        'drip.com' => $drip,
        'hitta-solceller.se' => [
            '/^hitta-?solceller(?:\.se)?\s*$/iu',
            '/^du får detta mejl eftersom\b/iu',
            '/^lycka till!?\s*$/iu',
            '/^mvh[,!]?\s*$/iu',
            '/^gustav\s*(?:&|och)\s*alex\b/iu',
        ],
        'hittasolceller.se' => [
            '/^hitta-?solceller(?:\.se)?\s*$/iu',
            '/^lycka till!?\s*$/iu',
            '/^mvh[,!]?\s*$/iu',
            '/^gustav\s*(?:&|och)\s*alex\b/iu',
        ],
        'solceller.nu' => array_merge([
            '/^(?:https?:\/\/)?(?:www\.)?solceller\.nu\S*$/iu',
            '/^ny offertförfrågan\b/iu',
            '/^du får detta mejl för att du är ansluten till solceller/iu',
            '/^klicka inte på länkarna\b/iu',
        ], $leadkit),
        'hemsol.se' => [
            '/^(?:https?:\/\/)?(?:[\w.-]+\.)?mandrillapp\.com\S*$/i',
            '/^(?:https?:\/\/)?(?:www\.)?hemsol\.se\/track\S*$/i',
        ],
        'mandrillapp.com' => [
            '/^(?:https?:\/\/)?(?:[\w.-]+\.)?mandrillapp\.com\S*$/i',
        ],
        'offerta.se' => [
            '/^nytt uppdrag via offerta\b/iu',
            '/^svara kunden direkt[.!?]*\s*$/iu',
            '/^(?:https?:\/\/)?(?:www\.)?offerta\.se\S*$/i',
        ],
    ];
    return array_merge($common, $by[$platform] ?? []);
}

/**
 * Osynliga utfyllnadstecken och NBSP-sviter. Namn, pris och fri text lämnas.
 * U+200C är Wix utfyllnad efter aviseringsraden och tas bort.
 * U+200D (emoji-ZWJ), variationstecken och taggtecken lämnas. De är inte utfyllnad.
 * Vanligt mellanslag, NBSP och smalt mellanslag fogas inte ihop: «2 10kW» och «1 500 kr» ska gå att läsa.
 */
function flow_inkorg_clean_invisibles(string $text): string
{
    $text = preg_replace('/[\x{00AD}\x{034F}\x{180E}\x{200B}\x{200C}\x{200E}\x{200F}\x{2060}-\x{2064}\x{FEFF}]/u', '', $text) ?? $text;

    return preg_replace('/\x{00A0}+/u', ' ', $text) ?? $text;
}

/**
 * Vinkelparenteslänkar, spårnings-URL:er och spårnings-id inne i en rad. Kundtexten runt omkring stannar.
 * Synlig e-post och telefon före en mailto- eller tel-länk lämnas som text.
 * Lätt tar bort långa och inbäddade länkar. Mellan och hård tar bort alla länkar, även korta.
 */
function flow_inkorg_clean_scrub_line(string $line, string $level = 'lätt'): string
{
    $line = html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $line = flow_inkorg_clean_invisibles($line);
    // «a@example.test<mailto:a@example.test>» blir «a@example.test». En ensam mailto- eller tel-länk blir adressen eller numret.
    $line = preg_replace('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})\s*<\s*mailto:\s*\1\s*>/iu', '$1', $line) ?? $line;
    $line = preg_replace('/([^\s<])<\s*mailto:\s*([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})\s*>/iu', '$1 $2', $line) ?? $line;
    $line = preg_replace('/<\s*mailto:\s*([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})\s*>/iu', '$1', $line) ?? $line;
    $line = preg_replace('/(?<![\w@.])mailto:\s*([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/iu', '$1', $line) ?? $line;
    $line = preg_replace('/((?:\+|00)?\d[\d \t().\-]{5,}\d)\s*<\s*tel:\s*[^<>]*>/iu', '$1', $line) ?? $line;
    $line = preg_replace('/([^\s<])<\s*tel:\s*(\+?[0-9][0-9 \t().\-]{5,})\s*>/iu', '$1 $2', $line) ?? $line;
    $line = preg_replace('/<\s*tel:\s*(\+?[0-9][0-9 \t().\-]{5,})\s*>/iu', '$1', $line) ?? $line;
    // Graph ber om textläge. Nyhetsbrev blir då «rubrik <https://…safelinks…>» och «[https://bild]».
    // Länken kan sakna avslutande > på samma rad när den är radbruten.
    $line = preg_replace('/<\s*(?:https?|tel|mailto)\s*:[^<>]*>/iu', '', $line) ?? $line;
    $line = preg_replace('/<\s*(?:https?|tel|mailto)\s*:\S*/iu', '', $line) ?? $line;
    $line = preg_replace('/\[[^\]\r\n]{0,4000}https?:\/\/[^\]\r\n]{0,4000}\]/iu', '', $line) ?? $line;
    $line = preg_replace('/\[(?:bild-?url|image-?url)\]/iu', '', $line) ?? $line;
    $line = preg_replace('#https?://[^\s<>]*(?:safelinks\.protection\.outlook\.com|sendgrid\.net|mandrillapp\.com|list-manage\.com|trk\.|track\.|click\.|ct\.sendgrid|utm_|gclid|fbclid|fb\.1\.|EAIaIQ|wix\.com/(?:store|orders|track|dashboard)|stores\.wix|manage\.wix\.com)[^\s<>]*#iu', '', $line) ?? $line;
    $line = preg_replace('#https?://\S{60,}#iu', '', $line) ?? $line;
    $line = preg_replace('/\bfb\.1\.[A-Za-z0-9._\-]{6,}/', '', $line) ?? $line;
    $line = preg_replace('/\bEAIaIQ[A-Za-z0-9_\-]{6,}/', '', $line) ?? $line;
    $line = preg_replace('/\bCj[0-9A-Za-z][A-Za-z0-9_\-]{10,}/', '', $line) ?? $line;
    $line = preg_replace('/\b(?:gclid|fbclid|wbraid|gbraid|gclsrc|msclkid|dclid|ttclid|utm_[a-z0-9_]+)\s*[:=]\s*\S+/iu', '', $line) ?? $line;
    $line = preg_replace('/\b(?:gclid|fbclid)=[^\s&]{4,}/i', '', $line) ?? $line;
    if (flow_inkorg_clean_level_rank($level) >= 1) {
        $line = preg_replace('/!\[[^\]]{0,200}\]\([^)]*\)/u', '', $line) ?? $line;
        $line = preg_replace('/\[([^\]\r\n]{0,200})\]\(\s*(?:https?:\/\/|www\.|mailto:|tel:)[^)]*\)/iu', '$1', $line) ?? $line;
        $keepTail = static function (array $m): string {
            $url = rtrim($m[0], '.,;:!?');

            return substr($m[0], strlen($url));
        };
        /* Wix sätter ofta ett osynligt tecken mellan ordet och länken. Det tas bort ovan,
           så «webbläsare» och «www.…» sitter ihop. @ / . - före värden lämnar e-post och 12.500. */
        $line = preg_replace_callback('#(?<![@/])(?:https?://|www\.)[^\s<>\[\]()]+#iu', $keepTail, $line) ?? $line;
        $line = preg_replace('#(?<![@/])(?:[a-z0-9-]+\.)*(?:mandrillapp\.com|list-manage\.com|sendgrid\.net|safelinks\.protection\.outlook\.com|ct\.sendgrid\.net)(?:/[^\s<>]*)?#iu', '', $line) ?? $line;
        /* Naket värdnamn, med eller utan sökväg, även när det sitter ihop med ordet före.
           Bara länkdelen tas bort. Mitt i @gmail.com rörs inte. 12.500 är inget värdnamn. */
        $count = 0;
        $line = preg_replace_callback(
            '#(?<![@./-])(?:[a-z0-9]{2,}(?:-[a-z0-9]{2,})*\.)+(?:se|com|nu|net|org|eu|dk|no|io|info|app)(?:/[^\s<>\[\]()]*)?#iu',
            static function (array $m) use ($line): string {
                $text = (string) ($m[0][0] ?? '');
                $pos = (int) ($m[0][1] ?? 0);
                if (preg_match('/@[A-Z0-9._%+\-]*$/iu', substr($line, 0, $pos)) === 1) {
                    return $text;
                }
                /* «sven.no» i «sven.norman@…» är lokaldelen, inte en värd. */
                $after = substr($line, $pos + strlen($text));
                if (preg_match('/^[A-Z0-9._%+\-]*@/iu', $after) === 1) {
                    return $text;
                }
                $url = rtrim($text, '.,;:!?');

                return substr($text, strlen($url));
            },
            $line,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        ) ?? $line;
        $line = preg_replace('/\(\s*\)|\[\s*\]|<\s*>/u', '', $line) ?? $line;
        $line = preg_replace('/(?:[?&](?:utm_[a-z0-9_]+|gclid|fbclid|wbraid|gbraid|gclsrc|msclkid|dclid|ttclid|mc_eid|mc_cid|igshid|mkt_tok|_hsenc|_hsmi|vero_id)=[^&\s]*)+/iu', '', $line) ?? $line;
        $line = preg_replace('/\b(?:landing_url|landing_path|referrer|utm_campaign|utm_source|utm_medium|gad_source)\s*[:=]\s*\S+/iu', '', $line) ?? $line;
    }
    $line = preg_replace('/[ ]{2,}/', ' ', $line) ?? $line;
    return rtrim($line);
}

/** Formulärfält. Värdet får ligga på samma rad. De här raderna rörs inte. */
function flow_inkorg_clean_is_form_field(string $line): bool
{
    return preg_match('/^(?:kundens\s+)?(?:namn|name|förnamn|efternamn|e-?post(?:adress)?|e-?mail|mail|telefon(?:nummer)?|tel|mobil(?:nummer)?|phone|adress|address|gatuadress|ort|postnummer|postnr|postort|stad|kommun|meddelande|message|produkt|product|tjänst|kategori|beskrivning|förfrågan|önskemål|övrigt|intresse|vad gäller det)\s*:/iu', trim($line)) === 1;
}

/** Hälsningsfras som ensam rad i en sidfot. En mening som börjar så lämnas. */
function flow_inkorg_clean_footer_greeting(string $line): bool
{
    $t = trim($line);
    if ($t === '' || mb_strlen($t) > 48) {
        return false;
    }

    return preg_match('/^(?:med\s+vänliga?\s+hälsningar|vänliga\s+hälsningar|bästa\s+hälsningar|med\s+vänlig\s+hälsning|vänlig\s+hälsning|best\s+regards|kind\s+regards|warm\s+regards|regards|mvh|m\.v\.h\.|hälsningar|thanks|thank\s+you|tack(?:\s+på\s+förhand)?|ha en (?:bra|fin) dag)\s*[,!.]?\s*$/iu', $t) === 1;
}

/** Bildrad: bara en bildmarkör, ett filnamn eller en hakparentes med bildlänk. */
function flow_inkorg_clean_image_line(string $line): bool
{
    $t = trim($line);
    if ($t === '' || flow_inkorg_clean_is_form_field($t)) {
        return false;
    }
    if (preg_match('/^\[(?:bild-?url|image-?url|bild|image|img|logo)\]$/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/^\[[^\]]{0,300}\]$/u', $t) === 1 && preg_match('/https?:\/\/|\.(?:png|jpe?g|gif|webp|svg)\b|\bcid:/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/^[\w.\- ]{1,80}\.(?:png|jpe?g|gif|webp|svg)$/iu', $t) === 1) {
        return true;
    }

    return preg_match('/^(?:\[)?(?:bild|image|logo|img)(?:\])?$/iu', $t) === 1;
}

/**
 * Namn, gata, telefon och e-post i en kundsignatur. De stannar även under hälsningsfrasen.
 */
function flow_inkorg_clean_customer_signature_line(string $line): bool
{
    $t = trim($line);
    if ($t === '' || flow_inkorg_clean_footer_greeting($t) || flow_inkorg_clean_stop_line($t)) {
        return false;
    }
    if (flow_inkorg_line_is_customer_data($t)) {
        return true;
    }

    return preg_match('/^[\p{L}][\p{L}.\'’\-]{0,40}(?:\s+[\p{L}.\'’\-]{1,40}){0,3}$/u', $t) === 1;
}

/**
 * Kort rad efter en hälsningsfras som inte är kundens kontaktuppgift.
 * En mening med punkt eller frågetecken är kundens text och stannar.
 */
function flow_inkorg_clean_signature_line(string $line): bool
{
    $t = trim($line);
    if ($t === '' || flow_inkorg_clean_is_form_field($t) || mb_strlen($t) > 60) {
        return false;
    }
    if (flow_inkorg_clean_quote_header($t) || preg_match('/^\s*>/', $t) === 1) {
        return false;
    }
    $words = preg_match_all('/\p{L}{2,}/u', $t);
    if ($words >= 3 && preg_match('/[.?!]/u', $t) === 1) {
        return false;
    }

    return $words < 6;
}

/** Wix-banderoll och liknande krom. En rad som också har ett formulärfält stannar. */
function flow_inkorg_clean_chrome_line(string $line): bool
{
    $t = trim($line);
    if ($t === '' || flow_inkorg_clean_is_form_field($t) || flow_inkorg_clean_keep_uncertain($t)) {
        return false;
    }
    if (preg_match('/\b(?:namn|name|e-?post|e-?mail|telefon|tel|mobil|adress|address|meddelande|message|produkt|product)\s*:/iu', $t) === 1) {
        return false;
    }

    return flow_inkorg_clean_link_chrome_line($t);
}

/** Produktvärde ur ett Wix-fält. Formulärnamnet Kontakt Formulär är inte en produkt. */
function flow_inkorg_clean_wix_product_value(string $value): string
{
    $value = flow_inkorg_clean_field($value);
    $value = trim($value, " \t:.");
    if ($value === '' || mb_strlen($value) > 120) {
        return '';
    }
    if (preg_match('/kontakt\s*formul|kontakta[-\s]?oss|submitted your form|^https?:\/\//iu', $value) === 1) {
        return '';
    }

    return $value;
}

/** Formulärnamnet i «submitted your form», utan sajtnamn. Kontakt Formulär ger tomt. */
function flow_inkorg_clean_wix_form_title(string $line): string
{
    if (preg_match('/submitted your form[:\s]+(.+)$/iu', $line, $m) !== 1) {
        return '';
    }
    $title = flow_inkorg_clean_field(trim((string) $m[1]));
    $title = preg_replace('/\s+on\s+.*/u', '', $title) ?? $title;

    return flow_inkorg_clean_wix_product_value($title);
}

function flow_inkorg_clean_wix_title_is_product(string $title): bool
{
    if ($title === '' || preg_match('/kontakt\s*formul|kontakta[-\s]?oss/iu', $title) === 1) {
        return false;
    }

    return preg_match('/batteri|solcell|laddbox|ladbox|elbilsladd|(?<![\p{L}])sol(?![\p{L}])/iu', $title) === 1;
}

/**
 * Kundens produkt i ett Wix-mejl.
 * Först fältet (Produkt, Tjänst, «Välj vad du vill ha …»). Formulärnamnet används bara
 * när det själv är en produkt, till exempel Batteri lead. Kontakt Formulär används aldrig.
 *
 * @param list<string> $lines
 */
function flow_inkorg_clean_wix_picked_product(array $lines): string
{
    $label = '/^(?:(?:kundens\s+)?(?:produkt|product|tjänst|tjanst|kategori|intresse|behov|önskemål|onskemal)|vad gäller det|vad galler det|vad är du intresserad av|vad ar du intresserad av|välj vad du vill ha\b[^:\n]{0,100})(?:\s*[:：]\s*(.*))?$/iu';
    $stop = '/^(?:namn|name|förnamn|efternamn|e-?post|e-?mail|mail|telefon|tel|mobil|phone|adress|address|gatuadress|ort|postnummer|postnr|postort|stad|kommun|meddelande|message|submission)\b/iu';
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $t = trim((string) $lines[$i]);
        if (preg_match($label, $t, $m) !== 1) {
            continue;
        }
        $inline = flow_inkorg_clean_wix_product_value(trim((string) ($m[1] ?? '')));
        if ($inline !== '') {
            return $inline;
        }
        $opts = [];
        $offert = '';
        for ($k = $i + 1; $k < $n; $k++) {
            $next = trim((string) $lines[$k]);
            if ($next === '') {
                continue;
            }
            if (preg_match($stop, $next) === 1 || preg_match($label, $next) === 1) {
                break;
            }
            if (preg_match('/^https?:\/\//iu', $next) === 1 || flow_inkorg_clean_image_line($next)) {
                continue;
            }
            if (preg_match('/^offert på\s+\S+/iu', $next) === 1) {
                $offert = $next;
                continue;
            }
            if (mb_strlen($next) > 120) {
                break;
            }
            $opts[] = $next;
            if (count($opts) > 6) {
                break;
            }
        }
        if ($offert !== '') {
            $val = flow_inkorg_clean_wix_product_value($offert);
            if ($val !== '') {
                return $val;
            }
        }
        if (count($opts) === 1) {
            $val = flow_inkorg_clean_wix_product_value($opts[0]);
            if ($val !== '') {
                return $val;
            }
        }
    }

    return '';
}

/**
 * Visningsnamn när formuläret heter «Kontakt Formulär on …».
 * Bara den raden. Enbart «Kontakt Formulär» är ingen produkt.
 */
function flow_inkorg_clean_wix_form_display_name(string $line): string
{
    if (preg_match('/submitted your form[:\s]+(.+)$/iu', $line, $m) !== 1) {
        return '';
    }
    $title = flow_inkorg_clean_field(trim((string) $m[1]));
    $title = trim((string) (preg_replace('/\s*<https?:\/\/[^>]*>/iu', '', $title) ?? $title));
    if ($title === '' || mb_strlen($title) > 120) {
        return '';
    }
    if (preg_match('/^kontakt\s+formulär\s+on\s+\S/iu', $title) !== 1) {
        return '';
    }

    return $title;
}

/** @param list<string> $lines */
function flow_inkorg_clean_wix_product(array $lines): string
{
    $picked = flow_inkorg_clean_wix_picked_product($lines);
    if ($picked !== '') {
        return $picked;
    }
    foreach ($lines as $line) {
        $title = flow_inkorg_clean_wix_form_title((string) $line);
        if (flow_inkorg_clean_wix_title_is_product($title)) {
            return $title;
        }
    }
    foreach ($lines as $line) {
        $display = flow_inkorg_clean_wix_form_display_name((string) $line);
        if ($display !== '') {
            return $display;
        }
    }

    return '';
}

function flow_inkorg_clean_solceller_heading(string $line): bool
{
    return preg_match('/^nytt lead från solceller\.(?:nu|se)(?:\s*\/\s*(?:nu|se))?\s*$/iu', trim($line)) === 1;
}

/** Utdraget fält (produkt m.m.) efter att länkar och osynliga tecken är borta. */
function flow_inkorg_clean_field(string $value): string
{
    return trim(flow_inkorg_clean_scrub_line($value));
}

/**
 * Wix-aviseringen är en egen rad med ett kort formulärnamn, med eller utan kolon.
 * Raden under, och en mening på samma rad, lämnas.
 */
function flow_inkorg_clean_wix_form_notice_line(string $line): bool
{
    $t = trim($line);
    if (preg_match('/^a site visitor just submitted your form\s*:?\s+(\S.*?)\s*$/iu', $t, $m) !== 1) {
        return false;
    }
    $rest = trim((string) $m[1]);
    if ($rest === '' || mb_strlen($rest) > 80) {
        return false;
    }
    if (preg_match('/[.!?]/u', $rest) === 1) {
        return false;
    }
    if (preg_match('/\b(?:vill|offert|quote|ring|beh[oö]ver|please|want|need|önskar|tack)\b/iu', $rest) === 1) {
        return false;
    }

    return true;
}

function flow_inkorg_clean_drop_line(string $line, string $platform): bool
{
    $t = trim($line);
    if ($t === '') {
        return false;
    }
    if (flow_inkorg_clean_solceller_heading($t)) {
        return false;
    }
    if (preg_match('#^https?://\S+$#i', $t) === 1) {
        return true;
    }
    if (preg_match('#^/[a-z0-9][a-z0-9_\-/]*$#i', $t) === 1) {
        return true;
    }
    if (preg_match('/^(?:gclid|fbclid|wbraid|gbraid|gclsrc|msclkid|dclid|ttclid|utm_[a-z0-9_]+)\s*[:=]/iu', $t) === 1) {
        return true;
    }
    if ($t === '>' || $t === '<') {
        return true;
    }
    if (preg_match('/^\[[^\]]{0,4000}\]\s*$/u', $t) === 1 && preg_match('/https?:\/\/|\b(?:bild-?url|image-?url|bild|image|img|logo|cid:)\b/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/^\[[^\]]{0,4000}$/u', $t) === 1 && preg_match('/https?:\/\//i', $t) === 1) {
        return true;
    }
    if (flow_inkorg_clean_wix_form_notice_line($t)) {
        return true;
    }
    $bare = preg_replace('/[>\]\s]+$/u', '', $t) ?? $t;
    if (preg_match('#^[A-Za-z0-9%_./?&=:+-]{48,}$#', $bare) === 1 && (str_contains($bare, '%') || stripos($bare, 'safelink') !== false || stripos($bare, 'http') !== false)) {
        return true;
    }
    if (mb_strlen($t) <= 160 && preg_match('/^(?:öppna|visa|läs|view|open|click)\b.{0,80}\b(?:webbläsare|webbläsaren|browser)\b/iu', $t) === 1 && !flow_inkorg_line_is_customer_data($t)) {
        return true;
    }
    foreach (flow_inkorg_clean_patterns($platform) as $re) {
        if (preg_match($re, $t) === 1) {
            return true;
        }
    }
    return false;
}

/** Sidfot, signaturavgränsare eller avregistrering. Allt under raden är standardtext. */
function flow_inkorg_clean_stop_line(string $line): bool
{
    $t = trim($line);
    if ($t === '' || mb_strlen($t) > 160) {
        return false;
    }
    if (preg_match('/^--\s*$/u', $t) === 1) {
        return true;
    }
    if (preg_match('/^(?:skickat från min |sent from my |hämtad från outlook|get outlook for )/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/^©/u', $t) === 1 || preg_match('/^(?:org\.?\s*nr|organisationsnummer)\b/iu', $t) === 1) {
        return true;
    }

    return preg_match('/^(?:unsubscribe|avregistrera(?:\s+dig)?(?:\s+här)?|avprenumerera|avsluta prenumeration|opt[- ]?out)[.!?]*\s*$/iu', $t) === 1;
}

/**
 * Samma radfilter som den tvättade vyn, utan citatklipp. Används på den nya
 * svarstexten så ett nyhetsbrev med «Från:» inte visas som rå spårningstext.
 */
function flow_inkorg_wash_text(string $text, string $platform): string
{
    $text = flow_inkorg_html_to_text($text);
    $text = flow_inkorg_strip_hs_junk($text);
    $out = [];
    $kept = false;
    foreach (preg_split("/\n/", $text) ?: [] as $line) {
        $line = flow_inkorg_clean_scrub_line(rtrim((string) $line));
        $trim = trim($line);
        if (flow_inkorg_clean_stop_line($trim)) {
            if ($kept) {
                break;
            }
            continue;
        }
        if ($trim !== '' && flow_inkorg_clean_drop_line($line, $platform)) {
            continue;
        }
        $out[] = $line;
        if ($trim !== '') {
            $kept = true;
        }
    }

    return flow_inkorg_clean_collapse(implode("\n", $out));
}

/** Ser raden ut som kunddata (namn-fält, e-post, telefon, adress) som inte får läras bort. */
function flow_inkorg_line_is_customer_data(string $line): bool
{
    $t = trim($line);
    if ($t === '') {
        return false;
    }
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $t) === 1) {
        return true;
    }
    if (preg_match('/(?:\+46|0046|0)\s?[1-9][\d\s\-]{6,}\d/', $t) === 1) {
        return true;
    }
    if (preg_match('/\b\d{3}\s?\d{2}\b/', $t) === 1) {
        return true;
    }
    if (preg_match('/\b[\p{L}]{2,}(?:\s+[\p{L}\.\-]+){0,4}\s+\d{1,4}[A-Za-z]?\b/u', $t) === 1) {
        return true;
    }
    return preg_match('/^(?:kundens\s+)?(?:namn|name|förnamn|efternamn|e-?post(?:adress)?|e-?mail|mail|telefon(?:nummer)?|tel|mobil(?:nummer)?|phone|adress|address|gatuadress|ort|postnummer|postnr|postort|stad|kommun|meddelande|message|produkt|product|tjänst|kategori|beskrivning|förfrågan|önskemål|övrigt)\b/iu', $t) === 1;
}

function flow_inkorg_clean_norm_line(string $line): string
{
    $t = mb_strtolower(trim($line));
    $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
    return $t;
}

/**
 * Bara raden «Namn, Weply» är agentens egen signatur och tas bort.
 * Rader ovanför den saknar avsändare och lämnas, även när de står direkt över signaturen.
 * Upprepade namnrader blir en. Kundens fält lämnas kvar.
 *
 * @param list<string> $lines
 * @return list<string>
 */
function flow_inkorg_clean_weply_agents(array $lines): array
{
    $sig = '/^[\p{L}][\p{L}.\'’\-]{0,40}(?:\s+[\p{L}.\'’\-]{1,40}){0,3},\s*weply\s*$/iu';
    $n = count($lines);
    $names = [];
    $remember = static function (string $value) use (&$names): void {
        $value = trim((string) (preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value)));
        if ($value === '' || mb_strlen($value) > 80 || str_contains($value, '@')) {
            return;
        }
        $names[mb_strtolower($value)] = true;
    };
    for ($i = 0; $i < $n; $i++) {
        $t = trim((string) $lines[$i]);
        if (preg_match('/^(?:kundens\s+)?(?:namn|name|kontaktperson)\s*:\s*(.*)$/iu', $t, $m) !== 1) {
            continue;
        }
        $v = trim((string) $m[1]);
        if ($v === '') {
            for ($k = $i + 1; $k < $n; $k++) {
                $nxt = trim((string) $lines[$k]);
                if ($nxt !== '') {
                    $v = $nxt;
                    break;
                }
            }
        }
        $remember($v);
    }
    $isCustomerName = static function (string $t) use ($names): bool {
        $t = trim($t);
        $t = preg_replace('/\s*:\s*$/u', '', $t) ?? $t;
        $t = trim((string) (preg_replace('/\s+/u', ' ', $t) ?? $t));
        return $t !== '' && isset($names[mb_strtolower($t)]);
    };
    $drop = array_fill(0, $n, false);
    for ($i = 0; $i < $n; $i++) {
        if (preg_match($sig, trim((string) $lines[$i])) !== 1) {
            continue;
        }
        $drop[$i] = true;
    }
    $out = [];
    $seenName = false;
    foreach ($lines as $i => $line) {
        if (!empty($drop[$i])) {
            continue;
        }
        if ($isCustomerName(trim((string) $line))) {
            if ($seenName) {
                continue;
            }
            $seenName = true;
        }
        $out[] = $line;
    }
    return $out;
}

/**
 * Sidfotens kontaktblock som hör till plattformens egen domän (Hemsol m.fl.).
 * Nakna etiketter, «[Hemsol]» och «HemSol Group AB» ovanför leverantörens mejl räknas med.
 * Under mejlet tas bara adressraderna Drottninggatan 32 och 111 51 Stockholm. Telefonnummer lämnas.
 * En gata, ett postnummer eller «Kontakta oss» efter det blocket lämnas.
 * Kundomdömen och Trustpilot direkt efter blocket tas bort. Annan text lämnas.
 *
 * @param list<string> $lines
 * @return list<string>
 */
function flow_inkorg_clean_platform_footer(array $lines, string $platform): array
{
    $platform = mb_strtolower(trim($platform));
    if ($platform === '' || !str_contains($platform, '.')) {
        return $lines;
    }
    $dom = preg_quote($platform, '/');
    $n = count($lines);
    $hit = -1;
    for ($i = $n - 1; $i >= 0; $i--) {
        if (preg_match('/[A-Z0-9._%+\-]+@(?:[A-Z0-9.\-]+\.)?' . $dom . '\b/i', (string) $lines[$i]) === 1) {
            $hit = $i;
            break;
        }
    }
    if ($hit < 0) {
        return $lines;
    }
    $brand = preg_replace('/\.(?:se|com|nu|dk|no|net|org)$/i', '', $platform) ?? $platform;
    $brandQ = preg_quote((string) $brand, '/');
    $field = '/^(?:kundens\s+)?(?:namn|name|förnamn|efternamn|e-?post(?:adress)?|e-?mail|mail|telefon(?:nummer)?|tel|mobil(?:nummer)?|phone|adress|address|gatuadress|ort|postnummer|postnr|postort|stad|kommun|meddelande|message|produkt|product|tjänst|kategori|beskrivning|förfrågan|önskemål|övrigt)\s*:/iu';
    $looks = static function (string $line, bool $down) use ($dom, $brandQ, $field): bool {
        $t = trim($line);
        if ($t === '') {
            return true;
        }
        if (preg_match($field, $t) === 1) {
            return false;
        }
        if (preg_match('/[A-Z0-9._%+\-]+@(?:[A-Z0-9.\-]+\.)?' . $dom . '\b/i', $t) === 1) {
            return true;
        }
        if ($brandQ !== '' && preg_match('/^\[?\s*' . $brandQ . '\b/iu', $t) === 1) {
            return true;
        }
        if (!$down && preg_match('/^kontakta oss\s*$/iu', $t) === 1) {
            return true;
        }
        if (preg_match('/^(?:e-?post|telefon|adress|hemsida|tel|mobil)\s*$/iu', $t) === 1) {
            return true;
        }
        if (preg_match('/^(?:https?:\/\/)?(?:www\.)?' . $dom . '\s*$/iu', $t) === 1) {
            return true;
        }
        return false;
    };
    $trailer = static function (string $line): bool {
        $t = trim($line);
        if ($t === '') {
            return true;
        }
        if (preg_match('/kundomdömen|kundomdomen|trustpilot|trustscore|se vad våra kunder säger/iu', $t) === 1) {
            return true;
        }
        if (preg_match('/^(?:https?:\/\/)?(?:www\.)?(?:facebook|instagram|linkedin|youtube|tiktok|twitter|x)\.com(?:\/\S*)?$/iu', $t) === 1) {
            return true;
        }
        if (preg_match('/^(?:facebook|instagram|linkedin|youtube|tiktok|twitter)$/iu', $t) === 1) {
            return true;
        }
        return false;
    };
    $drop = array_fill(0, $n, false);
    $drop[$hit] = true;
    $lo = $hit;
    $steps = 0;
    while ($lo > 0 && $steps < 40 && $looks((string) $lines[$lo - 1], false)) {
        $lo--;
        $steps++;
        $drop[$lo] = true;
    }
    $steps = 0;
    $seenStreet = false;
    $seenPost = false;
    $lastSupplier = $hit;
    $i = $hit;
    while ($i + 1 < $n && $steps < 40) {
        $i++;
        $steps++;
        $nextTrim = trim((string) $lines[$i]);
        if ($nextTrim === '') {
            $drop[$i] = true;
            continue;
        }
        $norm = mb_strtolower((string) (preg_replace('/\s+/u', ' ', $nextTrim) ?? $nextTrim));
        $norm = trim((string) (preg_replace('/[\s.!?…]+$/u', '', $norm) ?? $norm));
        $street = preg_match('/^drottninggatan\s*32$/u', $norm) === 1;
        $post = preg_match('/^111\s*51\s+stockholm$/u', $norm) === 1;
        if (!$seenStreet && $street) {
            $drop[$i] = true;
            $seenStreet = true;
            $lastSupplier = $i;
            continue;
        }
        if (!$seenPost && $post) {
            $drop[$i] = true;
            $seenPost = true;
            $lastSupplier = $i;
            continue;
        }
        if ($looks((string) $lines[$i], true)) {
            $drop[$i] = true;
            $lastSupplier = $i;
            continue;
        }
        $digits = preg_replace('/\D+/', '', $nextTrim) ?? '';
        $phoneLike = preg_match('/^[\d\s+\-()]{6,}$/', $nextTrim) === 1 && strlen($digits) >= 7;
        if ($phoneLike && !($seenStreet && $seenPost)) {
            continue;
        }
        break;
    }
    $j = $lastSupplier;
    while ($j + 1 < $n && $trailer((string) $lines[$j + 1])) {
        $j++;
        $drop[$j] = true;
    }
    $out = [];
    foreach ($lines as $idx => $line) {
        if (empty($drop[$idx])) {
            $out[] = $line;
        }
    }
    return $out;
}

/** Citatrubrik: svensk eller engelsk svarshistorik, eller Outlooks ursprungliga meddelande. */
function flow_inkorg_clean_quote_header(string $line): bool
{
    $t = trim($line);
    if ($t === '') {
        return false;
    }
    if (preg_match('/^-{3,}\s*(?:ursprungligt meddelande|original message|forwarded message|vidarebefordrat meddelande)\s*-{0,}$/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/\d{1,2}\s+\p{L}{2,12}\.?\s+\d{4}\s+kl\.?\s+\d{1,2}[:.]\d{2}.+\bskrev\b/iu', $t) === 1) {
        return true;
    }
    if (preg_match('/^den\s+\d{1,2}\s+\p{L}{2,12}\.?\s+\d{4}.+\bskrev\b/iu', $t) === 1) {
        return true;
    }
    return preg_match('/^on\s+.{0,180}\bwrote\s*:?\s*$/iu', $t) === 1;
}

/**
 * Första raden i citerad historik. $n när mejlet inte har ett citat.
 *
 * @param list<string> $lines
 */
function flow_inkorg_quote_start(array $lines): int
{
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $t = trim((string) $lines[$i]);
        if (flow_inkorg_clean_quote_header($t)) {
            return $i;
        }
        if (preg_match('/^(?:från|from)\s*:/iu', $t) !== 1) {
            continue;
        }
        $window = '';
        for ($j = $i + 1; $j < min($n, $i + 7); $j++) {
            $window .= "\n" . trim((string) $lines[$j]);
        }
        if (preg_match('/^(?:skickat|sent|till|to|ämne|subject|datum|date)\s*:/imu', $window) === 1) {
            return $i;
        }
    }

    return $n;
}

/**
 * Klipper citerad historik. Rader som börjar med «>» faller bort.
 * «Från:» klipps bara när en följande rad är Skickat, Till, Ämne eller Datum,
 * så ett formulärfält «Från: Anna» lämnas kvar.
 *
 * @param list<string> $lines
 * @return list<string>
 */
function flow_inkorg_clean_cut_quotes(array $lines): array
{
    $cut = flow_inkorg_quote_start($lines);
    $out = [];
    for ($i = 0; $i < $cut; $i++) {
        if (preg_match('/^\s*>/', (string) $lines[$i]) === 1) {
            continue;
        }
        $out[] = (string) $lines[$i];
    }

    return $out;
}

/** Samma text som ett äldre mejl, så den inte får ersätta ett nytt svar. */
function flow_inkorg_text_repeats_older(string $text, array $older): bool
{
    $norm = function_exists('flow_inkorg_body_norm') ? flow_inkorg_body_norm($text) : mb_strtolower(trim($text));
    if ($norm === '' || mb_strlen($norm) < 12) {
        return false;
    }
    foreach ($older as $old) {
        $have = function_exists('flow_inkorg_body_norm') ? flow_inkorg_body_norm((string) $old) : mb_strtolower(trim((string) $old));
        if ($have === '') {
            continue;
        }
        if ($norm === $have || (mb_strlen($have) >= 12 && str_contains($have, $norm)) || (mb_strlen($norm) >= 40 && str_contains($norm, $have))) {
            return true;
        }
    }

    return false;
}

/**
 * Ny text i ett svar. Text före citatet vinner. Saknas den behålls stycken efter citatet
 * som inte är det äldre mejlet.
 *
 * @param list<string> $older
 */
function flow_inkorg_fresh_reply_text(string $raw, array $older = []): string
{
    $lines = preg_split("/\n/", str_replace("\r", '', $raw)) ?: [];
    $cut = flow_inkorg_quote_start($lines);
    $prefix = [];
    for ($i = 0; $i < $cut; $i++) {
        if (preg_match('/^\s*>/', (string) $lines[$i]) === 1) {
            continue;
        }
        $prefix[] = (string) $lines[$i];
    }
    $pre = trim(implode("\n", $prefix));
    if ($cut >= count($lines)) {
        return $pre;
    }
    $paras = [];
    $buf = [];
    $flush = static function () use (&$buf, &$paras): void {
        $text = trim(implode("\n", $buf));
        $buf = [];
        if ($text !== '') {
            $paras[] = $text;
        }
    };
    $n = count($lines);
    for ($i = $cut; $i < $n; $i++) {
        $line = (string) $lines[$i];
        $t = trim($line);
        if ($t === '') {
            $flush();
            continue;
        }
        if (preg_match('/^\s*>/', $line) === 1 || flow_inkorg_clean_quote_header($t) || preg_match('/^(?:från|from|skickat|sent|till|to|ämne|subject|datum|date|cc)\s*:/iu', $t) === 1) {
            $flush();
            continue;
        }
        $buf[] = $line;
    }
    $flush();
    $kept = [];
    foreach ($paras as $para) {
        if (!flow_inkorg_text_repeats_older($para, $older)) {
            $kept[] = $para;
        }
    }
    $parts = [];
    if ($pre !== '' && !flow_inkorg_text_repeats_older($pre, $older)) {
        $parts[] = $pre;
    }
    foreach ($kept as $para) {
        $parts[] = $para;
    }
    if ($parts !== []) {
        return trim(implode("\n\n", $parts));
    }

    return $pre;
}

/**
 * Text vid öppning. Bara senaste inkommande mejlet rensas mot tidigare svar.
 * Äldre meddelanden klipps så en lång tråd inte blockerar öppningen.
 * Utan nivå är det mellan. Samma tvätt körs på mejl som redan ligger i inkorgen.
 * Det lagrade originalet rörs inte. Lätt lämnar www- och nakna spårningslänkar.
 *
 * @param list<string> $older
 * @return array{clean: string, raw: string}
 */
function flow_inkorg_open_message_text(array $msg, bool $latest, array $older = [], string $level = 'mellan'): array
{
    $level = flow_inkorg_clean_level_name($level);
    $body = str_replace("\r", '', (string) ($msg['body'] ?? ''));
    if (strlen($body) > 20000) {
        $body = substr($body, 0, 20000);
    }
    $note = !empty($msg['internal_note']) || (string) ($msg['hs_thread_type'] ?? '') === 'note';
    $own = !$note && (str_starts_with((string) ($msg['source'] ?? ''), 'outbound-') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address((string) ($msg['from'] ?? ''))));
    if (!$latest) {
        $plain = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</tr>'], "\n", $body)));
        $plain = trim((string) preg_replace('/[ \t]+/u', ' ', $plain));
        $plain = trim((string) preg_replace("/(\s*\n){3,}/", "\n\n", $plain));
        // Original (raw): hela texten med `<https://…>` kvar (tak 20000: body kapas överst i funktionen). Bara clean kapas till 280.
        $rawFull = str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</tr>'], "\n", $body);
        $rawFull = trim(flow_inkorg_strip_tags_keep_links($rawFull));
        $rawFull = trim(preg_replace('/[ \t]+/u', ' ', $rawFull) ?? $rawFull); // null (ogiltig UTF-8): behåll föregående, aldrig tomt Original
        $rawShort = trim(preg_replace("/(\s*\n){3,}/", "\n\n", $rawFull) ?? $rawFull);
        $clean = $plain;
        if (!$note && !$own) {
            $platform = flow_inkorg_clean_platform($msg);
            $clean = flow_inkorg_wash_text($plain, $platform);
            if ($level !== 'lätt') {
                $harder = flow_inkorg_clean_level_pass($clean !== '' ? $clean : $plain, $level, $platform);
                if (trim($harder) !== '') {
                    $clean = $harder;
                }
            }
            if ($clean === '') {
                $clean = $plain;
            }
        }
        if (mb_strlen($clean) > 280) {
            $clean = rtrim(mb_substr($clean, 0, 280)) . '…';
        }

        return ['clean' => $clean, 'raw' => $rawShort];
    }
    $msg['body'] = $body;
    $shown = function_exists('flow_inkorg_strip_hs_junk')
        ? flow_inkorg_strip_hs_junk(trim((string) preg_replace("/(\s*\n){3,}/", "\n\n", $body)))
        : $body;
    if ($note || $own || !function_exists('flow_inkorg_message_visible')) {
        return ['clean' => $shown, 'raw' => $body];
    }
    $snips = [];
    foreach ($older as $old) {
        if (count($snips) >= 6) {
            break;
        }
        $snips[] = mb_substr(trim(strip_tags((string) $old)), 0, 400);
    }

    $clean = flow_inkorg_message_visible($msg, $snips, $level);
    if (function_exists('flow_text_drop_duplicate_via_lines')) {
        $clean = flow_text_drop_duplicate_via_lines($clean);
    }

    return ['clean' => $clean, 'raw' => $body];
}

/**
 * Texten som ska synas. Rensning får inte byta ut det nya svaret mot citatet,
 * och ett tomt resultat faller tillbaka på den nya texten.
 *
 * @param list<string> $older
 */
function flow_inkorg_message_visible(array $msg, array $older = [], string $level = 'lätt'): string
{
    $level = flow_inkorg_clean_level_name($level);
    $raw = flow_inkorg_strip_hs_junk(trim((string) preg_replace("/(\s*\n){3,}/", "\n\n", str_replace("\r", '', (string) ($msg['body'] ?? '')))));
    $note = !empty($msg['internal_note']) || (string) ($msg['hs_thread_type'] ?? '') === 'note';
    $own = !$note && (str_starts_with((string) ($msg['source'] ?? ''), 'outbound-') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address((string) ($msg['from'] ?? ''))));
    if ($note || $own) {
        return $raw;
    }
    $clean = trim(flow_inkorg_clean_message($msg, $level));
    $lines = preg_split("/\n/", str_replace("\r", '', $raw)) ?: [];
    $hasQuote = flow_inkorg_quote_start($lines) < count($lines);
    if (!$hasQuote) {
        return $clean !== '' ? $clean : $raw;
    }
    $fresh = trim(flow_inkorg_fresh_reply_text($raw, $older));
    if ($fresh !== '' && !flow_inkorg_text_repeats_older($fresh, $older)) {
        $platform = flow_inkorg_clean_platform($msg);
        $washed = flow_inkorg_wash_text($fresh, $platform);
        if ($level !== 'lätt') {
            $harder = flow_inkorg_clean_level_pass($washed !== '' ? $washed : $fresh, $level, $platform);
            if (trim($harder) !== '') {
                $washed = $harder;
            }
        }

        return $washed !== '' ? $washed : $fresh;
    }
    if ($clean !== '' && !flow_inkorg_text_repeats_older($clean, $older)) {
        return $clean;
    }

    return $fresh !== '' ? $fresh : ($clean !== '' ? $clean : $raw);
}

/** HTML bort, tabellceller till «Etikett: värde», plattformens standardrader bort. */
function flow_inkorg_clean_prepared(array $msg): string
{
    $platform = flow_inkorg_clean_platform($msg);
    $text = flow_inkorg_html_to_text((string) ($msg['body'] ?? ''));
    $text = flow_inkorg_strip_hs_junk($text);
    $text = flow_inkorg_clean_invisibles($text);
    // Filial «Kontakt Formulär» klistras på e-posten. Dela dem så adressen går att läsa.
    $text = preg_replace('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})(Kontakt\s+Formulär)/iu', "$1\n$2", $text) ?? $text;
    $text = preg_replace('/(Kontakt\s+Formulär)([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/iu', "$1\n$2", $text) ?? $text;
    $rawLines = [];
    foreach (preg_split("/\n/", $text) ?: [] as $line) {
        $rawLines[] = flow_inkorg_clean_scrub_line(rtrim((string) $line));
    }
    $product = '';
    if (in_array($platform, ['wix-forms.com', 'crm.wix.com', 'wix.com', 'stores-emails.com'], true)) {
        $product = flow_inkorg_clean_wix_product($rawLines);
    }
    if (in_array($platform, ['weply.se', 'weply.dk'], true)) {
        $rawLines = flow_inkorg_clean_weply_agents($rawLines);
    }
    $rawLines = flow_inkorg_clean_cut_quotes($rawLines);
    $out = [];
    $seenSolHeading = false;
    $cutParagraph = false;
    $kept = false;
    $leadkit = in_array($platform, ['leadkit.com', 'nettbureau.no', 'nettbureau.se', 'solceller.nu'], true);
    $weply = in_array($platform, ['weply.se', 'weply.dk'], true);
    foreach ($rawLines as $line) {
        $line = (string) $line;
        if (str_contains($line, "\t")) {
            $parts = array_values(array_filter(array_map(static fn(string $p): string => flow_inkorg_clean_field($p), explode("\t", $line)), static fn(string $p): bool => $p !== ''));
            if (count($parts) >= 2) {
                $line = $parts[0] . ': ' . implode(' ', array_slice($parts, 1));
            } else {
                $line = $parts[0] ?? '';
            }
        }
        $trim = trim($line);
        if ($cutParagraph) {
            if ($trim === '') {
                $cutParagraph = false;
            }
            continue;
        }
        if ($weply && preg_match('/^den här chatten bemannas av människor/iu', $trim) === 1) {
            $cutParagraph = true;
            continue;
        }
        if ($weply && preg_match('/^om du inte är den avsedda mottagaren/iu', $trim) === 1) {
            break;
        }
        if ($leadkit && preg_match('/^vad är leadkit inbox\??\s*$/iu', $trim) === 1) {
            break;
        }
        if (flow_inkorg_clean_solceller_heading($trim)) {
            if ($seenSolHeading) {
                continue;
            }
            $seenSolHeading = true;
            $out[] = $trim;
            $kept = true;
            continue;
        }
        if (flow_inkorg_clean_stop_line($trim)) {
            if ($kept) {
                break;
            }
            continue;
        }
        if (flow_inkorg_clean_drop_line($line, $platform)) {
            continue;
        }
        $out[] = $line;
        if ($trim !== '') {
            $kept = true;
        }
    }
    $out = flow_inkorg_clean_platform_footer($out, $platform);
    $text = implode("\n", $out);
    if ($product !== '' && preg_match('/^produkt\s*:/imu', $text) !== 1) {
        $text = 'Produkt: ' . $product . "\n" . $text;
    }
    return $text;
}

/** @return array<string, int> */
function flow_inkorg_boilerplate_counts(string $key): array
{
    static $cache = [];
    try {
        $fp = function_exists('flow_inkorg_messages_fp') ? flow_inkorg_messages_fp() : '0';
    } catch (Throwable) {
        $fp = 'nosql';
    }
    $rev = flow_inkorg_clean_rev();
    $ck = $key . '|' . $fp . '|' . $rev;
    if (isset($cache[$ck])) {
        return $cache[$ck];
    }
    $disk = function_exists('flow_inkorg_dir') ? flow_inkorg_dir() . '/.cache/boilerplate.json' : '';
    $saved = $disk !== '' && is_file($disk) ? json_decode((string) file_get_contents($disk), true) : null;
    $savedOk = is_array($saved) && (string) ($saved['rev'] ?? '') === $rev && (string) ($saved['fp'] ?? '') === $fp;
    if ($savedOk && isset($saved['counts'][$key]) && is_array($saved['counts'][$key])) {
        return $cache[$ck] = $saved['counts'][$key];
    }
    $opening = function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() === 'thread';
    if ($opening) {
        $stale = $savedOk && isset($saved['counts'][$key]) && is_array($saved['counts'][$key])
            ? $saved['counts'][$key]
            : [];

        return $cache[$ck] = $stale;
    }
    $counts = [];
    if ($fp === 'nosql' || !function_exists('flow_inkorg_messages')) {
        return $cache[$ck] = [];
    }
    if (function_exists('flow_quote_drain_tick_deadline') && flow_quote_drain_tick_deadline() !== null) {
        $stale = is_array($saved) && isset($saved['counts'][$key]) && is_array($saved['counts'][$key])
            ? $saved['counts'][$key]
            : [];

        return $cache[$ck] = $stale;
    }
    foreach (flow_inkorg_messages() as $m) {
        if (!is_array($m) || flow_inkorg_clean_source_key($m) !== $key) {
            continue;
        }
        $seen = [];
        foreach (preg_split("/\n/", flow_inkorg_clean_prepared($m)) ?: [] as $line) {
            $norm = flow_inkorg_clean_norm_line((string) $line);
            if ($norm === '' || isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $counts[$norm] = ($counts[$norm] ?? 0) + 1;
        }
    }
    $cache[$ck] = $counts;
    if ($disk !== '') {
        $dir = dirname($disk);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $all = $savedOk ? (array) ($saved['counts'] ?? []) : [];
        $all[$key] = $counts;
        @file_put_contents($disk, json_encode(['fp' => $fp, 'rev' => $rev, 'counts' => $all], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    return $counts;
}

function flow_inkorg_clean_repeated(string $text, array $msg): string
{
    $counts = flow_inkorg_boilerplate_counts(flow_inkorg_clean_source_key($msg));
    $out = [];
    foreach (preg_split("/\n/", $text) ?: [] as $line) {
        $norm = flow_inkorg_clean_norm_line((string) $line);
        if ($norm !== '' && ($counts[$norm] ?? 0) >= 3 && !flow_inkorg_line_is_customer_data((string) $line)) {
            continue;
        }
        $out[] = (string) $line;
    }
    return implode("\n", $out);
}

/** «Formulär via …» och «Köpt lead via …» ska stå en gång, även på samma rad. */
function flow_text_drop_duplicate_via_lines(string $text): string
{
    $pattern = '/(?:Formulär|Köpt lead) via(?:\s+\S+)?/u';
    $seen = false;
    $out = [];
    foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
        if (preg_match($pattern, $line) !== 1) {
            $out[] = $line;
            continue;
        }
        $line = preg_replace_callback($pattern, static function (array $m) use (&$seen): string {
            if ($seen) {
                return '';
            }
            $seen = true;

            return $m[0];
        }, $line) ?? $line;
        $line = preg_replace('/[ \t]{2,}/u', ' ', $line) ?? $line;
        if (trim($line) === '') {
            continue;
        }
        $out[] = $line;
    }

    return implode("\n", $out);
}

function flow_inkorg_clean_collapse(string $text): string
{
    $lines = preg_split("/\n/", str_replace("\r", '', $text)) ?: [];
    $out = [];
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $line = trim((string) $lines[$i]);
        if (preg_match('/^(?:kundens\s+)?(?:namn|name|förnamn|efternamn|e-?post(?:adress)?|e-?mail|telefon(?:nummer)?|tel|mobil(?:nummer)?|phone|adress|address|gatuadress|ort|postnummer|postnr|meddelande|message|produkt|product|tjänst|kategori|beskrivning|förfrågan|övrigt)\s*:\s*$/iu', $line) === 1) {
            $j = $i + 1;
            while ($j < $n && trim((string) $lines[$j]) === '') {
                $j++;
            }
            $next = $j < $n ? trim((string) $lines[$j]) : '';
            if ($next !== '' && preg_match('/:\s*$/', $next) !== 1) {
                $out[] = $line . ' ' . $next;
                $i = $j;
                continue;
            }
        }
        $out[] = $line;
    }
    $text = implode("\n", $out);
    $text = flow_text_drop_duplicate_via_lines($text);
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
    return trim($text);
}

/**
 * Bara läsning. threads = id-lista. Returnerar rensad text och kundens e-post.
 */
function flow_inkorg_clean_preview(array $input): array
{
    $ids = $input['threads'] ?? $input['ids'] ?? $input['thread'] ?? [];
    if (is_string($ids)) {
        $ids = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $ids) ?: [])));
    }
    if (!is_array($ids)) {
        $ids = [];
    }
    $ids = array_values(array_unique(array_map('strval', $ids)));
    if ($ids === []) {
        return ['ok' => false, 'error' => 'Ange tråd-id i threads.'];
    }
    $want = array_fill_keys($ids, true);
    $out = [];
    $seen = [];
    foreach (function_exists('flow_inkorg_threads') ? flow_inkorg_threads() : [] as $t) {
        $tid = (string) $t['id'];
        $msgIds = array_map(static fn($m) => (string) ($m['id'] ?? ''), (array) $t['messages']);
        if (!isset($want[$tid]) && array_intersect(array_keys($want), $msgIds) === []) {
            continue;
        }
        $seen[$tid] = true;
        foreach ($msgIds as $mid) {
            $seen[$mid] = true;
        }
        $cust = function_exists('flow_inkorg_resolve_thread_customer')
            ? flow_inkorg_resolve_thread_customer($t)
            : ['email' => '', 'source' => 'none'];
        $messages = [];
        foreach ($t['messages'] as $m) {
            if (str_starts_with((string) ($m['source'] ?? ''), 'outbound-')) {
                continue;
            }
            $messages[] = ['id' => (string) ($m['id'] ?? ''), 'clean' => flow_inkorg_clean_message($m)];
        }
        $out[] = [
            'thread' => $tid,
            'customer_email' => (string) ($cust['email'] ?? ''),
            'source' => (string) ($cust['source'] ?? ''),
            'clean' => (string) ($messages[0]['clean'] ?? ''),
            'messages' => $messages,
        ];
    }
    $missing = [];
    foreach ($ids as $id) {
        if (!isset($seen[$id])) {
            $missing[] = $id;
        }
    }
    return ['ok' => true, 'read_only' => true, 'threads' => $out, 'missing' => $missing];
}

/** Rensad text för visning. Lagrad brödtext lämnas orörd. Nivå lätt är dagens regler. */
function flow_inkorg_clean_message(array $msg, string $level = 'lätt'): string
{
    $level = flow_inkorg_clean_level_name($level);
    $text = flow_inkorg_clean_prepared($msg);
    $text = flow_inkorg_clean_repeated($text, $msg);
    $text = flow_inkorg_clean_collapse($text);
    if ($level === 'lätt') {
        return $text;
    }
    $harder = flow_inkorg_clean_level_pass($text, $level, flow_inkorg_clean_platform($msg));

    return trim($harder) !== '' ? $harder : $text;
}

/**
 * Tvätt av en ensam text, utan att läsa andra mejl. Förhandsraden använder hård.
 * Tom hård text faller tillbaka på mellan, så en kundmening inte försvinner.
 */
function flow_inkorg_clean_for_level(string $text, string $level = 'hård', string $from = ''): string
{
    $level = flow_inkorg_clean_level_name($level);
    if (strlen($text) > 12000) {
        $text = substr($text, 0, 12000);
    }
    $platform = function_exists('flow_lead_platform') ? (string) flow_lead_platform($from) : '';
    $plain = flow_inkorg_html_to_text($text);
    $plain = flow_inkorg_strip_hs_junk($plain);
    $rawLines = [];
    foreach (preg_split("/\n/", $plain) ?: [] as $line) {
        $rawLines[] = flow_inkorg_clean_scrub_line(rtrim((string) $line), $level);
    }
    $washed = flow_inkorg_wash_text($plain, $platform);
    if (in_array($platform, ['wix-forms.com', 'crm.wix.com', 'wix.com', 'stores-emails.com'], true)) {
        $product = flow_inkorg_clean_wix_product($rawLines);
        if ($product !== '' && preg_match('/^produkt\s*:/imu', $washed) !== 1) {
            $washed = 'Produkt: ' . $product . "\n" . $washed;
        }
    }
    if ($level === 'lätt') {
        return trim($washed);
    }
    $harder = flow_inkorg_clean_level_pass($washed !== '' ? $washed : $plain, $level, $platform);
    if (trim($harder) !== '') {
        return $harder;
    }
    if ($level === 'hård') {
        $mid = flow_inkorg_clean_level_pass($washed !== '' ? $washed : $plain, 'mellan', $platform);
        if (trim($mid) !== '') {
            return $mid;
        }
    }

    return trim($washed);
}

/** Kärnan i en fältetikett, utan «Kundens», kolon eller avslutande frågetecken. */
function flow_inkorg_clean_label_core(string $line): string
{
    $t = trim($line);
    $t = preg_replace('/^[-*•]\s+/u', '', $t) ?? $t;
    $t = preg_replace('/^(?:kundens|din|ditt|dina|your)\s+/iu', '', $t) ?? $t;
    $t = preg_replace('/[\s*_:：?？]+$/u', '', $t) ?? $t;

    return trim((string) (preg_replace('/\s+/u', ' ', $t) ?? $t));
}

/** Godkända etiketter, även när de är längre än den korta listan. */
function flow_inkorg_clean_approved_form_label(string $line): bool
{
    $core = mb_strtolower(flow_inkorg_clean_label_core($line));
    if ($core === '') {
        return false;
    }

    return in_array($core, [
        'namn',
        'e-post',
        'epost',
        'email',
        'adress',
        'postnummer',
        'ort',
        'telefon',
        'adress och ort',
        'övrig information (valfritt)',
        'övrig information',
        'välj vad du vill ha av oss i nästa steg',
        'välj vad du vill ha information och mailoffert på',
    ], true);
}

/**
 * Hemsol-fält som bara är etiketter när ett värde följer.
 * En ensam rad med ordet är inte mall och lämnas.
 */
function flow_inkorg_clean_hemsol_form_label(string $line): bool
{
    $core = mb_strtolower(flow_inkorg_clean_label_core($line));

    return in_array($core, [
        'taklutning',
        'takriktning',
        'taktyp',
        'takmaterial',
        'hustyp',
        'uppvärmning',
        'elförbrukning',
        'fastighetstyp',
        'fastighetsbeteckning',
    ], true);
}

/** Namn, e-post, telefon, adress och de engelska motsvarigheterna. Inte en fri fråga. */
function flow_inkorg_clean_obvious_field_label(string $line): bool
{
    $core = flow_inkorg_clean_label_core($line);
    if ($core === '') {
        return false;
    }
    if (flow_inkorg_clean_approved_form_label($line)) {
        return true;
    }
    if (mb_strlen($core) > 40) {
        return false;
    }

    return preg_match('/^(?:för- och efternamn|fullständigt namn|full name|first name|last name|phone number|mobile number|email address|gatuadress|postadress|adress och ort|address and (?:city|town)|telefonnummer|mobilnummer|mobiltelefon|e-?postadress|e-?post|epost|e-?mail|email|postal code|zip code|postnummer|postnr|postort|förnamn|efternamn|telefon|mobil|phone|adress|address|street|ort|stad|city|town|kommun|meddelande|message|beskrivning|description|förfrågan|önskemål|övrigt|kommentar|comment|produkt|product|tjänst|service|kategori|category|intresse|interest|företag|company|namn|name|tel|mail|zip)$/iu', $core) === 1;
}

/** Rubrik som hör till mallen, till exempel «Leadinformation». Inte kundens text. */
function flow_inkorg_clean_boilerplate_heading(string $line): bool
{
    $t = trim($line);
    $t = preg_replace('/^[*_#\s]+|[*_\s]+$/u', '', $t) ?? $t;
    $t = preg_replace('/\s*[:：.]+\s*$/u', '', trim($t)) ?? trim($t);

    return preg_match('/^(?:leadinformation|lead information|ny leadinformation|information om leadet|submission summary|new form submission|form submission|formulärinformation|formuläruppgifter|kunduppgifter|kontaktuppgifter|contact details|your details|lead details|formulär flow)$/iu', $t) === 1;
}

/** Osäkra ensamma rader som inte är godkänd mall. */
function flow_inkorg_clean_keep_uncertain(string $line): bool
{
    $n = flow_inkorg_clean_norm_phrase($line);

    return in_array($n, [
        'elektriker',
        'kontakta oss',
        'företaget ab',
        'stockholms län',
        'test inskick kevin',
        'offert på batteri',
        'solcellsbatteri',
        'nej (eller ej definierat)',
        'privatperson',
    ], true);
}

/** Jämförelse utan versaler, extra blanksteg och avslutande skiljetecken. */
function flow_inkorg_clean_norm_phrase(string $line): string
{
    $t = mb_strtolower(trim($line));
    $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
    $t = preg_replace('/[\s.!?…:：]+$/u', '', $t) ?? $t;

    return trim($t);
}

/**
 * Fristående mallrad. En längre mening som råkar innehålla samma ord är kundtext.
 */
function flow_inkorg_clean_standalone_boilerplate(string $line): bool
{
    $n = flow_inkorg_clean_norm_phrase($line);
    if ($n === '' || flow_inkorg_clean_keep_uncertain($line)) {
        return false;
    }
    static $exact = [
        'öppna i partnerportal',
        'öppna formuläret',
        'kan du inte se meddelandet? visa i en webbläsare',
        'visa i en webbläsare',
        'visa i webbläsare',
        'visa i webbläsaren',
        'öppna i webbläsare',
        'öppna i webbläsaren',
        'view in browser',
        'view this email in your browser',
        'view this message in your browser',
        'submission summary',
        'view submissions',
        'if you think this submission is suspicious, report it as spam',
        'det här mejlat har skickats som en avisering från den här sidan',
        'det här mejlet har skickats som en avisering från den här sidan',
        'you can view this submission',
        'you can view this submission in your site dashboard',
        'this email was sent via wix',
        'this email was created with wix',
        'created with wix',
        'this email was created using wix',
        'create your own free website on wix.com',
        'create your own website on wix.com',
        'powered by wix',
        'new form submission',
        'this email was sent via wix. create your own free website on wix.com',
        'this email was sent via wix. create your own website on wix.com',
    ];
    if (in_array($n, $exact, true)) {
        return true;
    }
    if (flow_inkorg_line_is_customer_data($line)) {
        return false;
    }
    /* Bara aviseringsraden med formulärnamn. En fortsättning på samma rad är kundtext. */
    if (flow_inkorg_clean_wix_form_notice_line($line)) {
        return true;
    }
    /* Sidfot som kan ha tappat wix.com. Annan fortsättning efter mallen stannar. */
    if (preg_match('/^this email was sent via wix(?:\. create your own (?:free )?website(?: on(?: wix\.com)?)?)?$/iu', $n) === 1) {
        return true;
    }
    if (preg_match('/^(?:this email was )?created with wix$/iu', $n) === 1) {
        return true;
    }
    if (preg_match('/^create your own (?:free )?website(?: on(?: wix\.com)?)?$/iu', $n) === 1) {
        return true;
    }
    if (preg_match('/^powered by wix$/iu', $n) === 1) {
        return true;
    }

    return false;
}

/**
 * Spårningsfält och dess värde. En mening som bara nämner namnet lämnas.
 *
 * @return array{value: string}|null
 */
function flow_inkorg_clean_tracking_field(string $line): ?array
{
    $t = trim($line);
    if (preg_match('/^(landing_url|landing_path|referrer|utm_campaign|utm_source|utm_medium|gad_source)\b\s*[:=]?\s*(.*)$/iu', $t, $m) !== 1) {
        return null;
    }

    return ['value' => trim((string) $m[2])];
}

function flow_inkorg_clean_tracking_token(string $value): bool
{
    $value = trim($value);
    if ($value === '') {
        return false;
    }
    if (preg_match('/\s/u', $value) === 1 && preg_match('#^https?://\S+$#iu', $value) !== 1) {
        return false;
    }

    return preg_match('/[.?!]/u', $value) !== 1 || preg_match('#^https?://#iu', $value) === 1;
}

/**
 * @param list<string> $lines
 * @return list<string>
 */
function flow_inkorg_clean_drop_tracking_lines(array $lines): array
{
    $n = count($lines);
    $drop = array_fill(0, $n, false);
    for ($i = 0; $i < $n; $i++) {
        $field = flow_inkorg_clean_tracking_field((string) $lines[$i]);
        if ($field === null) {
            continue;
        }
        $value = $field['value'];
        if ($value === '') {
            $drop[$i] = true;
            $j = $i + 1;
            while ($j < $n && trim((string) $lines[$j]) === '') {
                $j++;
            }
            if ($j < $n && flow_inkorg_clean_tracking_token(trim((string) $lines[$j]))) {
                $drop[$j] = true;
            }
            continue;
        }
        if (flow_inkorg_clean_tracking_token($value)) {
            $drop[$i] = true;
        }
    }
    $out = [];
    foreach ($lines as $i => $line) {
        if (empty($drop[$i])) {
            $out[] = $line;
        }
    }

    return $out;
}

/**
 * Rad som bara är en länk eller en fristående mallrad.
 * En mening som nämner partnerportal eller meddelandet lämnas.
 */
function flow_inkorg_clean_link_chrome_line(string $line): bool
{
    $t = trim($line);
    if ($t === '' || flow_inkorg_clean_is_form_field($t) || flow_inkorg_clean_keep_uncertain($t)) {
        return false;
    }
    if (preg_match('#^(?:https?://|www\.)\S+$#iu', $t) === 1) {
        return true;
    }
    if (flow_inkorg_line_is_customer_data($t)) {
        return false;
    }
    if (flow_inkorg_clean_standalone_boilerplate($t)) {
        return true;
    }

    return preg_match('#^(?:[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?\.)+(?:se|com|nu|net|org|eu|dk|no|io|info|app)(?:/\S+)?$#iu', $t) === 1;
}

/**
 * Etikett utan värde, till exempel «Namn» eller «Namn:». Frågor som slutar med kolon
 * räknas också, så «Välj vad du vill ha:» kan bli «Välj vad du vill ha: svar».
 *
 * @return array{obvious: bool, text: string}|null
 */
function flow_inkorg_clean_standalone_label(string $line): ?array
{
    $t = trim($line);
    if ($t === '' || mb_strlen($t) > 180) {
        return null;
    }
    if (flow_inkorg_clean_obvious_field_label($t)) {
        return ['obvious' => true, 'text' => flow_inkorg_clean_label_core($t)];
    }
    if (flow_inkorg_clean_hemsol_form_label($t)) {
        return ['obvious' => false, 'text' => flow_inkorg_clean_label_core($t)];
    }
    if (preg_match('/[:：]\s*$/u', $t) !== 1 || mb_strlen($t) > 160) {
        return null;
    }
    $bare = trim((string) (preg_replace('/\s*[:：]+\s*$/u', '', $t) ?? $t));
    if ($bare === '' || flow_inkorg_clean_footer_greeting($bare) || flow_inkorg_clean_stop_line($bare) || flow_inkorg_clean_quote_header($t)) {
        return null;
    }
    if (preg_match('/^(?:från|from|skickat|sent|till|to|ämne|subject|datum|date|cc)\b/iu', $bare) === 1) {
        return null;
    }
    if (preg_match('/https?:\/\//iu', $t) === 1) {
        return null;
    }

    return ['obvious' => false, 'text' => $bare];
}

/** «Namn: Sara» på en rad. Bara uppenbara fält. Frågor som redan är «Fråga: svar» lämnas. */
function flow_inkorg_clean_split_obvious_field(string $line): ?string
{
    $t = trim($line);
    if (preg_match('/^(.{1,80}?)\s*[:：]\s*(\S.*?)\s*$/u', $t, $m) !== 1) {
        return null;
    }
    $label = trim((string) $m[1]);
    $value = trim((string) $m[2]);
    if ($value === '' || (!flow_inkorg_clean_obvious_field_label($label) && !flow_inkorg_clean_hemsol_form_label($label))) {
        return null;
    }

    return $value;
}

/**
 * Formulär med etikett, tomrad och värde. Uppenbar etikett faller bort.
 * Annan etikett blir «Fråga: svar» på en rad. Tomma rader mellan fält faller bort.
 *
 * @param list<string> $lines
 * @return array{lines: list<string>, keep: array<string, true>}
 */
function flow_inkorg_clean_compact_form_lines(array $lines): array
{
    $n = count($lines);
    $out = [];
    $keep = [];
    $pendingBlank = false;
    $lastWasField = false;
    $emit = static function (string $text, bool $field) use (&$out, &$keep, &$pendingBlank, &$lastWasField): void {
        if ($text === '') {
            return;
        }
        if ($pendingBlank && $out !== [] && !($field && $lastWasField)) {
            $out[] = '';
        }
        $pendingBlank = false;
        $out[] = $text;
        if ($field) {
            $keep[flow_inkorg_clean_norm_line($text)] = true;
        }
        $lastWasField = $field;
    };
    for ($i = 0; $i < $n; $i++) {
        $t = trim((string) $lines[$i]);
        if ($t === '') {
            $pendingBlank = true;
            continue;
        }
        if (flow_inkorg_clean_boilerplate_heading($t) || flow_inkorg_clean_link_chrome_line($t)) {
            continue;
        }
        $split = flow_inkorg_clean_split_obvious_field($t);
        if ($split !== null) {
            $emit($split, true);
            $k = $i + 1;
            $extra = 0;
            while ($k < $n && $extra < 12) {
                $v = trim((string) $lines[$k]);
                if ($v === '') {
                    break;
                }
                if (flow_inkorg_clean_link_chrome_line($v) || flow_inkorg_clean_boilerplate_heading($v)) {
                    $k++;
                    continue;
                }
                if (
                    flow_inkorg_clean_footer_greeting($v)
                    || flow_inkorg_clean_stop_line($v)
                    || flow_inkorg_clean_quote_header($v)
                    || flow_inkorg_clean_standalone_label($v) !== null
                    || flow_inkorg_clean_split_obvious_field($v) !== null
                ) {
                    break;
                }
                $emit($v, true);
                $extra++;
                $k++;
            }
            $i = $k - 1;
            continue;
        }
        $label = flow_inkorg_clean_standalone_label($t);
        if ($label === null) {
            $emit($t, false);
            continue;
        }
        $j = $i + 1;
        while ($j < $n && trim((string) $lines[$j]) === '') {
            $j++;
        }
        if ($j >= $n) {
            if (!$label['obvious']) {
                $emit($t, false);
            }
            break;
        }
        $next = trim((string) $lines[$j]);
        if (
            flow_inkorg_clean_standalone_label($next) !== null
            || flow_inkorg_clean_split_obvious_field($next) !== null
            || flow_inkorg_clean_boilerplate_heading($next)
        ) {
            if (!$label['obvious']) {
                $emit($t, false);
            }
            continue;
        }
        $vals = [];
        $k = $j;
        while ($k < $n && count($vals) < 40) {
            $v = trim((string) $lines[$k]);
            if ($v === '') {
                break;
            }
            if (flow_inkorg_clean_link_chrome_line($v) || flow_inkorg_clean_boilerplate_heading($v)) {
                $k++;
                continue;
            }
            if (
                flow_inkorg_clean_footer_greeting($v)
                || flow_inkorg_clean_stop_line($v)
                || flow_inkorg_clean_quote_header($v)
                || flow_inkorg_clean_standalone_label($v) !== null
                || flow_inkorg_clean_split_obvious_field($v) !== null
            ) {
                break;
            }
            $vals[] = $v;
            $k++;
        }
        if ($vals === []) {
            if (!$label['obvious']) {
                $emit($t, false);
            }
            continue;
        }
        if ($label['obvious'] || flow_inkorg_clean_hemsol_form_label($label['text'])) {
            foreach ($vals as $v) {
                $emit($v, true);
            }
        } else {
            $q = trim((string) (preg_replace('/[\s.:：?？]+$/u', '', $label['text']) ?? $label['text']));
            if ($q === '') {
                $q = $label['text'];
            }
            $emit($q . ': ' . $vals[0], true);
            foreach (array_slice($vals, 1) as $v) {
                $emit($v, true);
            }
        }
        $i = $k - 1;
    }

    return ['lines' => $out, 'keep' => $keep];
}

/** Jämför kWh-uttryck utan att röra andra siffror. */
function flow_inkorg_clean_omtago_norm(string $text): string
{
    $text = mb_strtolower($text);
    $text = str_replace(['–', '—', '−'], '-', $text);
    $text = preg_replace('/\s+/u', '', $text) ?? $text;

    return $text;
}

/** Profilraden är samma förbrukning som redan står i sammanfattningen. */
function flow_inkorg_clean_omtago_consumption_duplicate(string $summary, string $line): bool
{
    if (preg_match_all('/\d[\d\s]*(?:[–—−-]\s*\d[\d\s]*)?\+?\s*kWh(?:\/år)?/iu', $line, $found) < 1) {
        return false;
    }
    $rest = $line;
    $summaryNorm = flow_inkorg_clean_omtago_norm($summary);
    foreach ($found[0] as $expr) {
        $norm = flow_inkorg_clean_omtago_norm($expr);
        $bare = preg_replace('#/år$#u', '', $norm) ?? $norm;
        if (!str_contains($summaryNorm, $norm) && !str_contains($summaryNorm, $bare)) {
            return false;
        }
        $rest = str_replace($expr, '', $rest);
    }
    $rest = preg_replace('/^[^:]+:/u', '', $rest) ?? $rest;
    $rest = preg_replace('/[^\p{L}]+/u', '', $rest) ?? '';

    return $rest === '';
}

/**
 * Visningstid i svensk tid. Ogiltig eller okänd form lämnas som den står.
 * Timme, minut, sekund och kalender prövas innan DateTime, så en omöjlig
 * klocka varken kastar eller flyttas till ett annat dygn.
 */
function flow_inkorg_clean_omtago_when(string $raw): string
{
    $raw = trim($raw);
    if (preg_match('/^(?<y>\d{4})-(?<m>\d{2})-(?<d>\d{2})T(?<h>\d{2}):(?<i>\d{2}):(?<s>\d{2})Z$/', $raw, $p) !== 1) {
        return $raw;
    }
    $year = (int) $p['y'];
    $month = (int) $p['m'];
    $day = (int) $p['d'];
    $hour = (int) $p['h'];
    $minute = (int) $p['i'];
    $second = (int) $p['s'];
    if ($hour > 23 || $minute > 59 || $second > 59 || !checkdate($month, $day, $year)) {
        return $raw;
    }
    try {
        $utc = new DateTimeImmutable($raw);
    } catch (Throwable) {
        return $raw;
    }
    if ($utc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') !== $raw) {
        return $raw;
    }
    $local = $utc->setTimezone(new DateTimeZone('Europe/Stockholm'));
    $months = [
        1 => 'januari', 2 => 'februari', 3 => 'mars', 4 => 'april',
        5 => 'maj', 6 => 'juni', 7 => 'juli', 8 => 'augusti',
        9 => 'september', 10 => 'oktober', 11 => 'november', 12 => 'december',
    ];
    $month = $months[(int) $local->format('n')] ?? '';
    if ($month === '') {
        return $raw;
    }

    return $local->format('j') . ' ' . $month . ' ' . $local->format('Y')
        . ' kl. ' . $local->format('H:i') . ' svensk tid';
}

/**
 * Tar bort postnumret sist i gatufältet bara när det är samma sträng som
 * fältet Postnummer och har formen «NNN NN». Andra siffror lämnas.
 */
function flow_inkorg_clean_omtago_street(string $street, string $postal): string
{
    $postal = trim($postal);
    if (preg_match('/^\d{3} \d{2}$/', $postal) !== 1) {
        return $street;
    }
    $suffix = ' ' . $postal;
    if (!str_ends_with($street, $suffix)) {
        return $street;
    }
    $cut = rtrim(substr($street, 0, -strlen($suffix)));

    return $cut !== '' ? $cut : $street;
}

/**
 * Omtago-lead som ligger på en rad. Bara visningen: källa, svensk tid och produkt,
 * sedan namn, e-post, telefon, gata och ort, sedan behovet.
 * Postnumret visas inte på egen rad. Lead-id, den dubbla kundraden och en profilrad
 * som bara upprepar förbrukningen tas bort. Okänd form lämnas.
 */
function flow_inkorg_clean_omtago_present(string $text): string
{
    $flat = trim(preg_replace('/[ \t]*\n[ \t]*/', ' ', $text) ?? $text);
    if (!str_contains($flat, 'Källa: Omtago') || !str_contains($flat, 'Sammanfattning:')) {
        return $text;
    }
    $pattern = '/^Källa:\s*(?<kalla>\S.*?)\s+Lead-id:\s*(?<id>\S+)\s+Skapad:\s*(?<skapad>\S+)\s+Typ:\s*(?<typ>\S.*?)\s+Fastighet:\s*(?<fast>\S.*?)\s+Kund:\s*\S.*?\s+Namn:\s*(?<namn>\S.*?)\s+E-post:\s*(?<epost>\S+)\s+Telefon:\s*(?<tel>\S+)\s+Adress:\s*(?<adress>\S.*?)\s+Postnummer:\s*(?<post>\S.*?)\s+Ort:\s*(?<ort>\S.*?)\s+Sammanfattning:\s*(?<sum>\S.*?)(?:\s+Profil:\s*(?<profil>\S.*?))?$/u';
    if (preg_match($pattern, $flat, $m) !== 1) {
        return $text;
    }
    $street = trim($m['adress']);
    $postal = trim($m['post']);
    $ortRaw = trim($m['ort']);
    $city = $ortRaw;
    $dup = $street . ', ' . $postal . ' ';
    if ($street !== '' && $postal !== '' && str_contains($ortRaw, $dup)) {
        $pieces = explode($dup, $ortRaw, 2);
        $head = trim($pieces[0]);
        $city = $head !== '' ? $head : trim($pieces[1] ?? $ortRaw);
    }
    $street = flow_inkorg_clean_omtago_street($street, $postal);
    $lines = [trim($m['kalla']), flow_inkorg_clean_omtago_when(trim($m['skapad'])), trim($m['typ'])];
    $property = trim($m['fast']);
    if ($property !== '') {
        $lines[] = $property;
    }
    $lines[] = '';
    foreach ([trim($m['namn']), trim($m['epost']), trim($m['tel']), $street, trim($city)] as $row) {
        if ($row !== '') {
            $lines[] = $row;
        }
    }
    $lines[] = '';
    $summary = trim($m['sum']);
    if ($summary !== '') {
        $lines[] = $summary;
    }
    $profile = trim((string) ($m['profil'] ?? ''));
    $facts = [];
    if ($profile !== '') {
        $broken = preg_replace('/\s+(?=(?:Årlig förbrukning|Har hybridväxelriktare idag|Växelriktarmärke|Vill ha stödtjänster)\s*:)/u', "\n", $profile) ?? $profile;
        $parts = preg_split("/\n/", $broken) ?: [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part === '' || flow_inkorg_clean_omtago_consumption_duplicate($summary, $part)) {
                continue;
            }
            $facts[] = $part;
        }
    }
    if ($facts !== []) {
        $lines[] = '';
        foreach ($facts as $fact) {
            $lines[] = $fact;
        }
    }

    return implode("\n", $lines);
}

/**
 * Mellan och hård ovanpå en redan lättvättad text.
 * Alla länkar tas bort. Uppenbara formuläretiketter faller bort, övriga frågor
 * blir «Fråga: svar». Kundens meningar lämnas. Tomma rader i rad blir högst en.
 */
function flow_inkorg_clean_level_pass(string $text, string $level, string $platform = ''): string
{
    $level = flow_inkorg_clean_level_name($level);
    if ($level === 'lätt') {
        return trim($text);
    }
    $lines = preg_split("/\n/", str_replace("\r", '', $text)) ?: [];
    $lines = flow_inkorg_clean_cut_quotes($lines);
    $scrubbed = [];
    foreach ($lines as $line) {
        $scrubbed[] = flow_inkorg_clean_scrub_line((string) $line, $level);
    }
    $scrubbed = flow_inkorg_clean_drop_tracking_lines($scrubbed);
    if ($platform !== '') {
        $scrubbed = flow_inkorg_clean_platform_footer($scrubbed, $platform);
    }
    $compact = flow_inkorg_clean_compact_form_lines($scrubbed);
    /** @var array<string, true> $keepNorms */
    $keepNorms = $compact['keep'];
    $lines = $compact['lines'];
    $out = [];
    $kept = false;
    $inSig = false;
    $blank = false;
    foreach ($lines as $line) {
        $line = flow_inkorg_clean_scrub_line((string) $line, $level);
        $trim = trim($line);
        if ($trim === '') {
            if ($kept && !$blank && $level !== 'hård') {
                $out[] = '';
                $blank = true;
            }
            continue;
        }
        $blank = false;
        if (flow_inkorg_clean_keep_uncertain($trim)) {
            $inSig = false;
            $out[] = $trim;
            $kept = true;
            continue;
        }
        if (flow_inkorg_clean_boilerplate_heading($trim) || flow_inkorg_clean_link_chrome_line($trim)) {
            continue;
        }
        if (flow_inkorg_clean_is_form_field($trim) || isset($keepNorms[flow_inkorg_clean_norm_line($trim)])) {
            $inSig = false;
            $out[] = $trim;
            $kept = true;
            continue;
        }
        if (flow_inkorg_clean_chrome_line($trim) || flow_inkorg_clean_image_line($trim)) {
            continue;
        }
        if (flow_inkorg_clean_footer_greeting($trim) || flow_inkorg_clean_stop_line($trim)) {
            if ($kept) {
                $inSig = true;
                continue;
            }
            if (flow_inkorg_clean_stop_line($trim)) {
                continue;
            }
        }
        if ($inSig && flow_inkorg_clean_signature_line($trim) && !flow_inkorg_clean_customer_signature_line($trim)) {
            continue;
        }
        $inSig = false;
        if (flow_inkorg_clean_quote_header($trim) || preg_match('/^\s*>/', $line) === 1) {
            break;
        }
        if (flow_inkorg_clean_drop_line($line, $platform)) {
            continue;
        }
        $out[] = $trim;
        $kept = true;
    }
    $text = flow_inkorg_clean_collapse(implode("\n", $out));
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
    if ($level === 'mellan') {
        $text = flow_inkorg_clean_omtago_present($text);
    }
    if ($level === 'hård') {
        $text = flow_inkorg_clean_hard_shorten($text, 240, $keepNorms);
    }

    return trim($text);
}

/**
 * Hård är kort. Formulärfält och värden som kom från ett formulär får stå kvar hela.
 * Resten klipps i slutet.
 *
 * @param array<string, true> $keepNorms
 */
function flow_inkorg_clean_hard_shorten(string $text, int $max = 240, array $keepNorms = []): string
{
    $lines = [];
    foreach (preg_split("/\n/", $text) ?: [] as $line) {
        $line = trim((string) $line);
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    if ($lines === []) {
        return '';
    }
    $kept = [];
    $len = 0;
    $cut = false;
    foreach ($lines as $line) {
        $field = flow_inkorg_clean_is_form_field($line) || isset($keepNorms[flow_inkorg_clean_norm_line($line)]);
        if (!$field && $kept === [] && mb_strlen($line) > $max) {
            $kept[] = rtrim(mb_substr($line, 0, max(1, $max - 1)));
            $len = $max;
            $cut = true;
            continue;
        }
        $add = ($kept === [] ? 0 : 1) + mb_strlen($line);
        if (!$field && $len + $add > $max && $kept !== []) {
            $cut = true;
            continue;
        }
        $kept[] = $line;
        $len += $add;
    }
    $out = implode("\n", $kept);
    if ($cut) {
        $out = rtrim($out, " \t.…") . '…';
    }

    return $out;
}
