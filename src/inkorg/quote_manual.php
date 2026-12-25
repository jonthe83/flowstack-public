<?php

declare(strict_types=1);

/**
 * Manuella utskick i panelen, utdrag, token och hjälpare för kroken.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Avsändare som knappen «Skicka offert» visar och använder.
 * Filial batteri och elbilsladdare är alltid saljare.syd@branch.example.com.
 */
function flow_inkorg_quote_manual_sender(array $thread, string $productKey): string
{
    $offer = function_exists('flow_inkorg_force_offer') ? flow_inkorg_force_offer($productKey) : '';
    if ($offer === '') {
        $offer = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($productKey) : '';
    }
    $family = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer !== '' ? $offer : $productKey) : $offer;
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : flow_company_fallback();
    if ($company === 'branch' && in_array($family, ['batteri', 'laddbox'], true)) {
        return flow_company_sender_email('branch');
    }
    $mail = function_exists('flow_auto_offer_mail') ? flow_auto_offer_mail($family !== '' ? $family : $offer) : $family;
    if ($mail !== '' && function_exists('flow_gp_owner_email')) {
        $email = flow_gp_owner_email($mail, $company);
        if ($email !== '') {
            return $email;
        }
    }
    if ($mail !== '' && function_exists('flow_quote_sender_email')) {
        return flow_quote_sender_email($mail, $company, '');
    }

    return '';
}

/**
 * Mottagaren som offertknapparna visar och som utskicket väljer (KOM-181). Speglar QuoteEngine:
 * samma meddelande (flow_auto_quote_lead_message) och samma upplösning (flow_lead_send_recipient).
 * Till skillnad från flow_inkorg_reply_recipient (senaste avsändaren, svarsrutan) blir ett formulärmejl
 * (t.ex. notify@ hos en formulärtjänst) kundens adress ur formuläret, före och efter att offerten skickats.
 * Tom sträng = ingen giltig kundadress: formulärtjänst, no-reply, bolagets egen eller spärrad adress.
 *
 * flow_lead_send_recipient kan skapa kontakten för en lead (flow_lead_sole_upsert, idempotent, ingen påminnelse).
 * Samma anrop görs redan vid sidvisning av flow_inkorg_reply_recipient och utskicket, så en egen
 * skrivfri variant skulle duplicera leadlogiken. Sidan anropar funktionen en gång per ärende.
 *
 * @param array<string, mixed> $thread
 */
function flow_inkorg_quote_recipient(array $thread): string
{
    $ok = static function (string $addr): bool {
        $addr = mb_strtolower(trim($addr));
        if ($addr === '' || filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        if (function_exists('flow_auto_service_recipient') && flow_auto_service_recipient($addr)) {
            return false;
        }
        if (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($addr)) {
            return false;
        }
        // Bolagets egna adresser är aldrig kunden. Den egna testinkorgen (+test-) får ta emot ett manuellt prov.
        if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($addr)
            && !(function_exists('flow_auto_manual_test_inbox') && flow_auto_manual_test_inbox($addr))) {
            return false;
        }

        return !(function_exists('flow_inkorg_reply_blocked') && flow_inkorg_reply_blocked($addr));
    };
    $to = '';
    $isLead = false;
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    if (function_exists('flow_lead_send_recipient') && $msg !== []) {
        $resolved = flow_lead_send_recipient($msg, $thread);
        $isLead = !empty($resolved['lead']);
        if ((string) ($resolved['why'] ?? '') === '') {
            $to = mb_strtolower(trim((string) ($resolved['email'] ?? '')));
            if ($to === '' && !$isLead) {
                $to = mb_strtolower(trim((string) ($msg['from'] ?? '')));
            }
        }
        if ($to !== '' && !$ok($to)) {
            $to = '';
        }
    }
    // Ett vanligt ärende utan avsändare i tråden (t.ex. nytt ärende): samma mottagare som svarsrutan.
    if ($to === '' && !$isLead && ($msg === [] || trim((string) ($msg['from'] ?? '')) === '') && function_exists('flow_inkorg_reply_recipient')) {
        $fallback = mb_strtolower(trim(flow_inkorg_reply_recipient($thread)));
        $to = $ok($fallback) ? $fallback : '';
    }

    return $to;
}

/** Produkt på senaste quote_sent, eller ur anteckningen «Offert (Produkt) skickad». */
function flow_inkorg_quote_sent_label(array $thread): string
{
    $mark = [];
    if (is_array($thread['quote_sent'] ?? null)) {
        $mark = $thread['quote_sent'];
    } elseif (function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta((string) ($thread['id'] ?? ''));
        $mark = is_array($meta['quote_sent'] ?? null) ? $meta['quote_sent'] : [];
    }
    $product = trim((string) ($mark['product'] ?? ''));
    if ($product === '' && isset($mark['products']) && is_array($mark['products']) && $mark['products'] !== []) {
        $last = $mark['products'][array_key_last($mark['products'])];
        $product = trim((string) $last);
    }
    if ($product !== '' && function_exists('flow_inkorg_product_ui')) {
        $ui = flow_inkorg_product_ui($product);
        if ($ui !== '') {
            return $ui;
        }
    }
    foreach ((array) ($thread['drafts'] ?? []) as $draft) {
        if (!is_array($draft)) {
            continue;
        }
        if (preg_match('/Offert \(([^)\n]+)\) skickad/u', (string) ($draft['body'] ?? ''), $hit) === 1) {
            return trim((string) $hit[1]);
        }
    }

    return '';
}

/** «1/4 kl 13.32» (Europe/Stockholm). Bara datum när klockslag saknas, tomt när tiden inte går att läsa. */
function flow_inkorg_quote_dup_when(string $stamp): string
{
    $stamp = trim($stamp);
    if ($stamp === '') {
        return '';
    }
    try {
        $tz = new DateTimeZone('Europe/Stockholm');
        $dateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/', $stamp) === 1;
        $at = new DateTimeImmutable($stamp, $tz);
        $at = $dateOnly ? $at : $at->setTimezone($tz);
    } catch (Throwable) {
        return '';
    }

    return $dateOnly ? $at->format('j/n') : $at->format('j/n \k\l H.i');
}

/** Varningen före ett nytt manuellt utskick. Aldrig ett påhittat datum: saknas tiden sägs bara att offerten redan skickats. */
function flow_inkorg_quote_dup_text(string $label, string $when): string
{
    $label = trim($label);
    $what = $label !== '' ? 'En offert med rubriken ' . $label : 'En offert';
    $head = $when !== '' ? $what . ' skickades ' . $when . '.' : $what . ' har redan skickats.';

    return $head . ' Vill du verkligen skicka offerten igen?';
}

/**
 * Utskick som varningen kan bygga på: trådens markering, sent_log och quote_outbox.
 * Bara lokala läsningar, aldrig Graph.
 *
 * @return list<array{stamp:string,label:string,rank:int}>
 */
function flow_inkorg_quote_dup_sources(array $thread, string $fallbackProduct): array
{
    $tid = trim((string) ($thread['id'] ?? ''));
    $ui = static fn(string $key): string => $key !== '' && function_exists('flow_inkorg_product_ui') ? flow_inkorg_product_ui($key) : '';
    $out = [];
    // 1. Trådens markering. Datumet är utskicket; «at» är när markeringen skrevs och används bara när datumet saknar klockslag.
    if (function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread)) {
        $mark = [];
        if (is_array($thread['quote_sent'] ?? null)) {
            $mark = $thread['quote_sent'];
        } elseif (function_exists('flow_inkorg_thread_meta')) {
            $meta = flow_inkorg_thread_meta($tid);
            $mark = is_array($meta['quote_sent'] ?? null) ? $meta['quote_sent'] : [];
        }
        $date = trim((string) ($mark['date'] ?? ''));
        $at = trim((string) ($mark['at'] ?? ''));
        $out[] = [
            'stamp' => $date !== '' && preg_match('/\d{2}:\d{2}/', $date) === 1 ? $date : ($at !== '' ? $at : $date),
            'label' => flow_inkorg_quote_sent_label($thread),
            'rank' => 1,
        ];
    }
    // 2. sent_log: lyckad offert på tråden.
    if ($tid !== '' && function_exists('flow_inbox_sent_load') && function_exists('flow_inkorg_resend_row_is_sent_quote')) {
        try {
            foreach (flow_inbox_sent_load() as $row) {
                if (is_array($row) && (string) ($row['thread_id'] ?? '') === $tid && flow_inkorg_resend_row_is_sent_quote($row)) {
                    $out[] = ['stamp' => trim((string) ($row['created_at'] ?? '')), 'label' => '', 'rank' => 2];
                }
            }
        } catch (Throwable) {
            // Läsfel i loggen ger ingen varning härifrån; övriga källor gäller.
        }
    }
    // 3. quote_outbox: skickad rad för tråden och vald produkt.
    $offer = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($fallbackProduct) : '';
    if ($tid !== '' && $offer !== '' && function_exists('flow_quote_outbox_idem_row') && function_exists('flow_quote_outbox_mail_done')) {
        try {
            $row = flow_quote_outbox_idem_row(flow_quote_outbox_idem($tid, $offer));
            $sentAt = is_array($row) ? (int) ($row['quote_sent_at'] ?? 0) : 0;
            if ($sentAt > 0 && flow_quote_outbox_mail_done((string) ($row['status'] ?? ''))) {
                $out[] = ['stamp' => gmdate('c', $sentAt), 'label' => $ui($fallbackProduct), 'rank' => 3];
            }
        } catch (Throwable) {
            // Läsfel i kön ger ingen varning härifrån.
        }
    }
    return $out;
}

/** Dubblettvarning för tråden (tom när ingen offert gått). Senaste kända utskick ur markering, sent_log eller quote_outbox. */
function flow_inkorg_quote_dup_note(array $thread, string $fallbackProduct): string
{
    $hits = flow_inkorg_quote_dup_sources($thread, $fallbackProduct);
    if ($hits === [] && function_exists('flow_inkorg_quote_was_sent') && flow_inkorg_quote_was_sent($thread)) {
        $hits = [['stamp' => '', 'label' => flow_inkorg_quote_sent_label($thread), 'rank' => 1]];
    }
    if ($hits === []) {
        return '';
    }
    // Källorna står i prioritetsordning: första träffen med läsbar tid vinner, annars första träffen.
    usort($hits, static fn(array $x, array $y): int => $x['rank'] <=> $y['rank']);
    $best = $hits[0];
    foreach ($hits as $h) {
        if ($h['stamp'] !== '' && flow_inkorg_quote_dup_when($h['stamp']) !== '') {
            $best = $h;
            break;
        }
    }
    $label = $best['label'];
    if ($label === '') {
        foreach ($hits as $h) {
            if ($h['label'] !== '') {
                $label = $h['label'];
                break;
            }
        }
    }
    if ($label === '' && $fallbackProduct !== '' && function_exists('flow_inkorg_product_ui')) {
        $label = flow_inkorg_product_ui($fallbackProduct);
    }
    if ($label === '') {
        $label = 'offert';
    }

    return flow_inkorg_quote_dup_text($label, flow_inkorg_quote_dup_when($best['stamp']));
}

function flow_inkorg_quote_manual_confirm(string $productLabel, string $recipient, string $sender, bool $sent, string $previous): string
{
    $text = 'Skicka offert';
    if ($productLabel !== '') {
        $text .= ' ' . $productLabel;
    }
    if ($recipient !== '') {
        $text .= ' till ' . $recipient;
    }
    if ($sender !== '') {
        $text .= ' från ' . $sender;
    }
    $text .= '?';
    if ($sent) {
        $lead = 'En offert är redan skickad';
        if ($previous !== '') {
            $lead .= ' (tidigare produkt: ' . $previous . ')';
        }
        $text = $lead . '. ' . $text;
    }

    return $text;
}

/**
 * Avsändaren som bekräftelsen visar, «Namn (adress)». Samma val som utskicket (flow_inkorg_quote_manual_sender); namnet ur
 * ansvarsmatrisen när brevlådan är produktens säljare, annars bara adressen.
 */
function flow_inkorg_quote_manual_sender_label(array $thread, string $productKey): string
{
    $mail = flow_inkorg_quote_manual_sender($thread, $productKey);
    if ($mail === '') {
        return '';
    }
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : flow_company_fallback();
    $s = function_exists('flow_quote_sender_for') ? flow_quote_sender_for($productKey, $company) : [];
    $name = strcasecmp((string) ($s['mailbox'] ?? ''), $mail) === 0 ? trim((string) ($s['name'] ?? '')) : '';

    return $name !== '' ? $name . ' (' . $mail . ')' : $mail;
}

/** @return array<string, string> */
function flow_inkorg_quote_manual_senders(array $thread): array
{
    $out = [];
    foreach (['sol' => 'sol', 'batteri' => 'batteri', 'elbilsladdare' => 'laddbox'] as $ui => $offer) {
        $out[$ui] = flow_inkorg_quote_manual_sender_label($thread, $offer);
    }

    return $out;
}

/**
 * Manuell Skicka: assets/js/inkorg-quote-send.js tar över (preventDefault, fetch med tidsgräns, svar under knappen).
 * Utan skriptet faller formuläret tillbaka på en vanlig post. $syncSelect läser produktlistan i ärendet.
 */
function flow_inkorg_quote_manual_onsubmit(bool $syncSelect): string
{
    return 'if (window.flowQuoteSubmit) { return window.flowQuoteSubmit(this, event, {syncSelect: ' . ($syncSelect ? 'true' : 'false') . '}); } return true;';
}

/** Sant när knappen ska varna: osäker offertmarkering på tråden, eller ett osäkert tidigare utskick i offertloggen (mjuk varning). */
function flow_inkorg_quote_risk(string $tid, string $product): bool
{
    if (function_exists('flow_quote_offer_maybe_out') && flow_quote_offer_maybe_out($tid)) {
        return true;
    }

    return $product !== '' && function_exists('flow_offert_logg_spar_arende') && flow_offert_logg_spar_arende($tid, $product, true) !== '';
}

/**
 * Kända affärsvarningar och rekommendationer för manuell Skicka offert, samlade i en text (tom = inga). Knappen är aldrig
 * avstängd för dem: formuläret får data-warn och JS frågar «Skicka ändå» eller «Avbryt». Servern frågar också (needs_confirm)
 * om något här missats. Tekniska omöjligheter (saknad e-post, leadplattform, saknad mall) tas inte med: de stoppar fortfarande.
 */
function flow_inkorg_quote_manual_warn(array $thread, string $productKey = ''): string
{
    return implode('; ', flow_inkorg_quote_manual_warn_list($thread, $productKey));
}

/** data-warn (läsbar text) och data-warn-reasons (de exakta orsakerna, '||'-separerade) för formulär; tom sträng utan varning. */
function flow_inkorg_quote_manual_warn_attrs(array $thread, string $productKey = ''): string
{
    $list = flow_inkorg_quote_manual_warn_list($thread, $productKey);

    return $list === [] ? '' : ' data-warn="' . e(implode('; ', $list)) . '" data-warn-reasons="' . e(implode('||', $list)) . '"';
}

/** @return list<string> exakt de orsaker motorn (flow_quote_build) frågar om, så en bekräftelse kan matchas per orsak */
function flow_inkorg_quote_manual_warn_list(array $thread, string $productKey = ''): array
{
    $why = [];
    try {
        $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : (array) ($thread['first'] ?? []);
        $add = static function (string $w) use (&$why): void {
            if ($w !== '' && !in_array($w, $why, true)) {
                $why[] = $w;
            }
        };
        if (function_exists('flow_inkorg_quote_class_block')) {
            $add(flow_inkorg_quote_class_block($thread));
        }
        if (function_exists('flow_inkorg_sales_block_reason')) {
            $add(flow_inkorg_sales_block_reason($msg));
        }
        if (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($msg) || flow_hs_import_frozen($thread))) {
            $add('importerat ärende');
        }
        if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg)) {
            $add('butiksorder är redan ett köp');
        }
        $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
        if (function_exists('flow_auto_phone_only_kind')) {
            $blob = trim((string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '') . "\n" . (string) ($cust['name'] ?? ''));
            if (flow_auto_phone_only_kind($blob) !== '') {
                $add('BRF/företag – ring');
            }
        }
        $offer = $productKey === 'elbilsladdare' ? 'laddbox' : $productKey;
        $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
        // flow_auto_quote_region_block avgör själv om tråden tillhör regionbolaget (flow_ext_inkorg_place('region_company')).
        if (function_exists('flow_auto_quote_region_block')) {
            $add(flow_auto_quote_region_block($thread, $cust, $msg, $offer));
        }
        if (function_exists('flow_inkorg_case_hold_why') && function_exists('flow_inkorg_case_of')) {
            $caseWhy = flow_inkorg_case_hold_why(flow_inkorg_case_of($msg, $thread));
            if (!str_starts_with($caseWhy, 'Grok är osäker')) {
                $add($caseWhy);
            }
        }
        if (function_exists('flow_auto_quote_company_shift') && $offer !== '' && $company !== '') {
            if (flow_auto_quote_company_shift((string) ($thread['id'] ?? ''), $offer, $company, true) !== null) {
                $add('bolaget ändrades efter förhandsvisningen');
            }
        }
        if (function_exists('flow_lead_platform_lead_only') && function_exists('flow_auto_platform_auth_why') && function_exists('flow_auto_auth_result_lines')) {
            $platformOnly = flow_lead_platform_lead_only(function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? ''));
            if ($platformOnly !== '' && flow_auto_auth_result_lines($msg) !== []) {
                $add(flow_auto_platform_auth_why($msg, $platformOnly));
            }
        }
        if (function_exists('flow_auto_quote_block')) {
            $b = flow_auto_quote_block($cust, (string) ($cust['email'] ?? ''), true);
            if (str_starts_with($b, 'inlämningen ser ut som ett test')) {
                $add($b);
            }
        }
    } catch (Throwable $e) {
        unset($e);
    }

    return $why;
}

/** Kontaktpanelens val och de två knapparna. Skicka offert postar mallvägen utan modell. */
function flow_inkorg_panel_box_html(array $open, string $choice, string $replyTo, bool $readonly, string $reminderHref, string $prefix): string
{
    $tid = (string) ($open['id'] ?? '');
    $choices = flow_inkorg_panel_choices();
    $sent = function_exists('flow_inkorg_quote_was_sent') && flow_inkorg_quote_was_sent($open);
    $product = isset($choices[$choice]) && !empty($choices[$choice]['product']);
    $noMail = trim($replyTo) === '';
    $quoteOff = $readonly || $sent || $noMail || !$product;
    $warnAttrs = flow_inkorg_quote_manual_warn_attrs($open, $product ? $choice : '');
    $prevLabel = $sent ? flow_inkorg_quote_sent_label($open) : '';
    $dupNote = $sent ? flow_inkorg_quote_dup_note($open, (string) ($choices[$choice]['product'] ?? '')) : '';
    $senderAttr = e((string) json_encode(flow_inkorg_quote_manual_senders($open), JSON_UNESCAPED_UNICODE));
    $post = e(flow_url('index.php?p=inkorg'));
    $csrf = flow_csrf_field();
    $view = e((string) ($_GET['view'] ?? ''));
    $idPrefix = preg_replace('/[^a-z]/', '', $prefix) ?? 'p';
    $h = '<div class="ix-panel" data-panel-root="' . e($idPrefix) . '">';
    $h .= '<form method="post" action="' . $post . '" data-autosave data-panel-class>';
    $h .= $csrf;
    $h .= '<input type="hidden" name="view" value="' . $view . '">';
    $h .= '<input type="hidden" name="action" value="inkorg.panel_choice">';
    $h .= '<input type="hidden" name="thread" value="' . e($tid) . '">';
    $h .= '<div class="ix-k">Klassning</div>';
    $h .= '<div role="radiogroup" aria-label="Klassning">';
    foreach ($choices as $key => $spec) {
        $checked = $choice === $key ? ' checked' : '';
        $dis = $readonly ? ' disabled' : '';
        $h .= '<label class="ix-opt"><input type="radio" name="panel_class" value="' . e($key) . '"' . $checked . $dis . '><span>' . e((string) $spec['label']) . '</span></label>';
    }
    $h .= '</div>';
    $h .= '<span class="ix-saved" data-saved aria-live="polite"></span>';
    $h .= '<noscript><button class="ix-btn" type="submit">Spara klassning</button></noscript>';
    $h .= '</form>';
    $h .= '<form method="post" action="' . $post . '" data-panel-quote data-manual-quote="1" data-to="' . e($replyTo) . '" data-senders="' . $senderAttr . '"' . ($noMail ? ' data-no-mail="1"' : '') . $warnAttrs . ($sent ? ' data-sent="1"' : '') . (!$sent && flow_inkorg_quote_risk($tid, (string) ($choices[$choice]['product'] ?? '')) ? ' data-risk="1"' : '') . ($prevLabel !== '' ? ' data-prev="' . e($prevLabel) . '"' : '') . ($dupNote !== '' ? ' data-dup="' . e($dupNote) . '"' : '') . ' onsubmit="' . e(flow_inkorg_quote_manual_onsubmit(false)) . '">';
    $h .= $csrf;
    $h .= '<input type="hidden" name="view" value="' . $view . '">';
    $h .= '<input type="hidden" name="action" value="inkorg.send_quote">';
    $h .= '<input type="hidden" name="thread" value="' . e($tid) . '">';
    $h .= '<input type="hidden" name="dry" value="0">';
    $h .= '<input type="hidden" name="manual_now" value="1">';
    $h .= '<input type="hidden" name="confirm_risk" value="0">';
    $h .= '<input type="hidden" name="confirm_override" value="0">';
    $h .= '<input type="hidden" name="confirm_reason" value="">';
    $h .= '<input type="hidden" name="send_key" value="' . e(bin2hex(random_bytes(8))) . '">';
    $h .= '<input type="hidden" name="template_only" value="1">';
    $h .= '<input type="hidden" name="force_product" value="1">';
    $h .= '<input type="hidden" name="product" value="' . e($product ? $choice : '') . '">';
    $label = $sent ? 'Offert skickad' : 'Skicka offert';
    $h .= '<button class="ix-btn is-primary" type="submit"' . ($quoteOff ? ' disabled' : '') . '>' . e($label) . '</button>';
    $h .= '</form>';
    $h .= '<p class="ix-quote-status" data-quote-status role="status" aria-live="polite" hidden></p>';
    $h .= '<a class="ix-btn" href="' . e($reminderHref) . '">Skapa påminnelse</a>';
    $h .= '</div>';

    return $h;
}

function flow_inkorg_set_handled(string $id, bool $handled): array
{
    flow_inkorg_history_locked(flow_inkorg_message_thread($id));
    $row = flow_inkorg_update($id, function (array $m) use ($handled) {
        $m['handled'] = $handled;
        return $m;
    });
    if ($row === null) {
        throw new InvalidArgumentException('Mejlet finns inte.');
    }
    return $row;
}

/** Förslag på regel efter manuell ändring: samma avsändare, eller hela domänen. */
function flow_inkorg_rule_suggestions(array $msg): array
{
    $l = (array) ($msg['labels'] ?? []);
    $from = (string) ($msg['from'] ?? '');
    $domain = (string) substr(strrchr($from, '@') ?: '', 1);
    $base = ['type' => $l['type'] ?? '', 'action' => $l['action'] ?? '', 'priority' => $l['priority'] ?? 3];
    $out = [];
    if ($from !== '') {
        $out[] = $base + ['label' => 'Alla från den här avsändaren?', 'field' => 'from', 'op' => 'equals', 'value' => $from, 'name' => 'Från ' . $from];
    }
    $free = ['gmail.com', 'hotmail.com', 'outlook.com', 'live.se', 'yahoo.com', 'icloud.com', 'hotmail.se', 'telia.com', 'live.com', 'me.com', 'bredband.net', 'spray.se'];
    if ($domain !== '' && !in_array($domain, $free, true)) {
        $out[] = $base + ['label' => 'Alla från domänen ' . $domain . '?', 'field' => 'domain', 'op' => 'equals', 'value' => $domain, 'name' => 'Domän ' . $domain];
    }
    return $out;
}

function flow_inkorg_snippet(string $body, int $len = 160): string
{
    if (function_exists('flow_text_drop_duplicate_via_lines')) {
        $body = flow_text_drop_duplicate_via_lines($body);
    }
    $t = trim(preg_replace('/\s+/u', ' ', $body) ?? '');
    return mb_strlen($t) > $len ? mb_substr($t, 0, $len - 1) . '…' : $t;
}

/** Förhandsvisning av ett mejl: rensad text, originalet ligger kvar i lagringen. */
function flow_inkorg_message_snippet(array $msg, int $len = 160): string
{
    $body = function_exists('flow_inkorg_clean_message') ? flow_inkorg_clean_message($msg) : (string) ($msg['body'] ?? '');
    return flow_inkorg_snippet($body, $len);
}

/** Exemplets utdrag är kundens formulärsvar, inte de första tecknen i Wix-mallen. */
function flow_inkorg_example_snippet(array $msg, int $len = 200): string
{
    $chunks = [(string) ($msg['body'] ?? ''), (string) ($msg['body_text'] ?? '')];
    $answer = '';
    if (function_exists('flow_inkorg_form_selected_answer')) {
        $answer = flow_inkorg_form_selected_answer(implode("\n", $chunks));
    }
    if ($answer === '' && function_exists('flow_inkorg_form_product_raw')) {
        $answer = flow_inkorg_form_product_raw($msg);
    }
    if ($answer !== '') {
        return flow_inkorg_snippet($answer, $len);
    }

    return flow_inkorg_message_snippet($msg, $len);
}

function flow_inkorg_public(array $m, bool $withBody = false): array
{
    $out = ['id' => $m['id'], 'message_id' => $m['message_id'], 'from' => $m['from'], 'from_name' => $m['from_name'] ?? '',
        'subject' => $m['subject'], 'received_at' => $m['received_at'], 'labels' => $m['labels'] ?? [],
        'handled' => !empty($m['handled']), 'test' => !empty($m['test']), 'snippet' => flow_inkorg_message_snippet($m)];
    if ($withBody) {
        $out['body'] = $m['body'] ?? '';
        $out['to'] = $m['to'] ?? '';
    }
    return $out;
}

/** Obesvarade prioritet 1 för bryggan (utkast senare, aldrig utskick härifrån). */
function flow_inkorg_pending_p1(): array
{
    $out = [];
    foreach (flow_inkorg_messages() as $m) {
        $l = (array) ($m['labels'] ?? []);
        $th = flow_inkorg_thread_meta((string) ($m['thread_id'] ?? $m['id']));
        if ((int) ($l['priority'] ?? 9) === 1 && empty($m['handled']) && ($th['status'] ?? 'open') === 'open' && empty($l['needs_review'])) {
            $out[] = flow_inkorg_public($m, true);
        }
    }
    return $out;
}

// ---------- hook ----------

function flow_inkorg_token_path(): string
{
    return flow_data_dir() . '/secrets/inkorg-ingest.json';
}

function flow_inkorg_token(): string
{
    $path = flow_inkorg_token_path();
    $d = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    return is_array($d) ? trim((string) ($d['key'] ?? '')) : '';
}

/** Skapas av inloggad Sam (inkorg.token). Returnerar befintlig om den finns. */
function flow_inkorg_token_ensure(): string
{
    $t = flow_inkorg_token();
    if ($t !== '') {
        return $t;
    }
    $dir = dirname(flow_inkorg_token_path());
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $t = 'ink_' . bin2hex(random_bytes(24));
    file_put_contents(flow_inkorg_token_path(), json_encode(['key' => $t, 'created_at' => date('c')]), LOCK_EX);
    @chmod(flow_inkorg_token_path(), 0600);
    return $t;
}

function flow_inkorg_hook_authorized(): bool
{
    $t = flow_inkorg_token();
    return $t !== '' && function_exists('flow_incoming_token_ok') && flow_incoming_token_ok($t);
}

/** Personnummer tas bort. Mejl, telefon och övrig text lämnas. */
function flow_inkorg_text_hide_pnr(string $text): string
{
    $out = preg_replace(
        '/(?<!\d)(?:(?:19|20)\d{6}[-+]?\d{4}|\d{6}[-+]\d{4})(?!\d)/',
        '••••',
        $text
    );

    return is_string($out) ? $out : $text;
}

/** g- + 16 hex av konversation, Graph-id eller Message-ID, när ärendet lagts under ett annat id. */
function flow_inkorg_graph_alias(string $token): string
{
    if (preg_match('/^g-[a-f0-9]{16}$/', $token) !== 1) {
        return '';
    }
    $match = static function (string $value) use ($token): bool {
        $value = trim($value);

        return $value !== '' && 'g-' . substr(hash('sha256', $value), 0, 16) === $token;
    };
    if (function_exists('flow_graph_state')) {
        $state = flow_graph_state();
        foreach ((array) ($state['conv'] ?? []) as $conv => $tid) {
            if ($match((string) $conv)) {
                return (string) $tid;
            }
        }
    }
    if (function_exists('flow_inkorg_messages')) {
        foreach (flow_inkorg_messages() as $message) {
            if (!is_array($message)) {
                continue;
            }
            $hit = $match((string) ($message['graph_conversation_id'] ?? ''))
                || $match((string) ($message['graph_id'] ?? ''))
                || $match((string) ($message['message_id'] ?? ''));
            if ($hit) {
                return (string) ($message['thread_id'] ?? '');
            }
        }
    }

    return '';
}

/**
 * Live-ärende, stängt ärende, Graph-alias eller Help Scout-import (hs- och hsi-).
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_thread_resolve(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $load = static function (string $tid): ?array {
        if ($tid === '') {
            return null;
        }
        if (function_exists('flow_auto_thread_by_id')) {
            $live = flow_auto_thread_by_id($tid);
            if (is_array($live)) {
                return $live;
            }
        }
        if (function_exists('flow_hs_import_read_conv') && function_exists('flow_hs_import_thread_from_conv')) {
            $conv = flow_hs_import_read_conv($tid);
            if (is_array($conv)) {
                $thread = flow_hs_import_thread_from_conv($conv);
                if (is_array($thread)) {
                    return $thread;
                }
            }
        }

        return null;
    };
    $direct = $load($token);
    if (is_array($direct)) {
        return $direct;
    }
    $alias = flow_inkorg_graph_alias($token);
    if ($alias !== '' && $alias !== $token) {
        $aliased = $load($alias);
        if (is_array($aliased)) {
            return $aliased;
        }
    }
    $digits = function_exists('flow_hs_import_id_digits') ? flow_hs_import_id_digits($token) : '';
    if ($digits !== '' && function_exists('flow_hs_import_present_threads')) {
        foreach (flow_hs_import_present_threads($digits) as $tid) {
            $found = $load((string) $tid);
            if (is_array($found)) {
                return $found;
            }
        }
    }

    return null;
}

/**
 * inbox.body / inkorg.body. Bara läsning. Texterna i ärendet, även stängt och Help Scout-import.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_body_hook(array $in): array
{
    $id = trim((string) ($in['id'] ?? $in['thread_id'] ?? ''));
    if ($id === '') {
        return ['ok' => false, 'error' => 'id saknas'];
    }
    $thread = flow_inkorg_thread_resolve($id);
    if ($thread === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $messages = [];
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        if (!is_array($message)) {
            continue;
        }
        $messages[] = [
            'id' => (string) ($message['id'] ?? ''),
            'from' => (string) ($message['from'] ?? ''),
            'subject' => flow_inkorg_text_hide_pnr((string) ($message['subject'] ?? '')),
            'body' => flow_inkorg_text_hide_pnr((string) ($message['body'] ?? $message['body_text'] ?? '')),
            'received_at' => (string) ($message['received_at'] ?? ''),
        ];
    }

    return [
        'ok' => true,
        'thread_id' => (string) ($thread['id'] ?? ''),
        'status' => (string) ($thread['status'] ?? ''),
        'messages' => $messages,
    ];
}

/**
 * inbox.thread / inbox.read. Bara läsning. Skriver inte status och markerar inte läst.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_thread_read_hook(array $in): array
{
    $id = trim((string) ($in['id'] ?? $in['thread_id'] ?? ''));
    if ($id === '') {
        return ['ok' => false, 'error' => 'id saknas'];
    }
    $thread = flow_inkorg_thread_resolve($id);
    if ($thread === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $view = function_exists('flow_inkorg_thread_quote_view')
        ? flow_inkorg_thread_quote_view($thread, false)
        : ['quote' => 'no'];
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];

    return [
        'ok' => true,
        'thread_id' => (string) ($thread['id'] ?? ''),
        'id' => (string) ($thread['id'] ?? ''),
        'status' => (string) ($thread['status'] ?? ''),
        'company' => (string) ($thread['company'] ?? ''),
        'subject' => flow_inkorg_text_hide_pnr((string) ($first['subject'] ?? '')),
        'quote_sent' => (string) ($view['quote'] ?? 'no'),
        'message_count' => count((array) ($thread['messages'] ?? [])),
        'queried' => $id,
    ];
}
