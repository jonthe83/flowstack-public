<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, utgående mejl, senaste träffar, platsen och personen för en lead samt tillgångskontroll.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Maskar en adress till första tecknet, stjärnor och toppdomän. Tom sträng om det inte är en adress. */
function flow_auto_mask_email(string $email): string
{
    $email = mb_strtolower(trim($email));
    $at = strrpos($email, '@');
    if ($at === false || $at < 1) {
        return '';
    }
    $local = substr($email, 0, $at);
    $domain = substr($email, $at + 1);
    $dot = strrpos($domain, '.');
    $host = $dot === false ? $domain : substr($domain, 0, $dot);
    $tld = $dot === false ? '' : substr($domain, $dot);
    if ($local === '' || $host === '') {
        return '';
    }

    return mb_substr($local, 0, 1) . '***@' . mb_substr($host, 0, 1) . '***' . $tld;
}

/** Byter ut varje adress i en text. Övrig text lämnas. */
function flow_auto_mask_text(string $text): string
{
    $masked = preg_replace_callback(
        '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu',
        static fn(array $m): string => flow_auto_mask_email((string) $m[0]),
        $text
    );

    return is_string($masked) ? $masked : $text;
}

/** Kundens adress för offert. Plattform och egen personal blir tomt. */
function flow_auto_customer_email(array $msg): string
{
    $email = '';
    if (function_exists('flow_inkorg_reminder_customer_email')) {
        $email = mb_strtolower(trim(flow_inkorg_reminder_customer_email($msg)));
    }
    if ($email === '' && function_exists('flow_lead_customer')) {
        $cust = flow_lead_customer($msg);
        $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    }
    if ($email === '') {
        $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        $partner = function_exists('flow_lead_bought_partner') && flow_lead_bought_partner($from);
        $own = function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from);
        if ($from !== '' && !$partner && !$own && str_contains($from, '@')) {
            $email = $from;
        }
    }

    return $email;
}

/** True när mejlet är skickat av oss, inte ett inkommande kundmejl. */
function flow_auto_message_is_outgoing(array $msg): bool
{
    $dir = strtolower(trim((string) ($msg['direction'] ?? '')));
    if (in_array($dir, ['out', 'outgoing', 'outbound'], true)) {
        return true;
    }
    $src = (string) ($msg['source'] ?? '');
    if (str_starts_with($src, 'outbound')) {
        return true;
    }
    $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));

    return $from !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from);
}

/**
 * Utgående mejl till adressen de senaste dagarna, i alla trådar i inkorgen (databasen, ingen Graph).
 * Jämförelsen är skiftlägesokänslig. Träff eller oläsbar historik betyder att inget ska skickas.
 *
 * @return array{ok:bool,hit:bool,at:string,thread_id:string,why:string,masked:string}
 */
function flow_auto_outgoing_recent(string $email, int $days): array
{
    $email = mb_strtolower(trim($email));
    $masked = flow_auto_mask_email($email);
    $empty = ['ok' => false, 'hit' => false, 'at' => '', 'thread_id' => '', 'why' => 'utgående historik kunde inte läsas', 'masked' => $masked];
    if ($email === '' || !str_contains($email, '@')) {
        $empty['why'] = 'kundadressen saknas';

        return $empty;
    }
    if (!function_exists('flow_inkorg_threads')) {
        return $empty;
    }
    try {
        $threads = flow_inkorg_threads();
    } catch (Throwable) {
        return $empty;
    }
    if (!is_array($threads)) {
        return $empty;
    }
    $days = max(1, $days);
    $cut = time() - $days * 86400;
    $bestAt = 0;
    $bestStamp = '';
    $bestTid = '';
    foreach ($threads as $thread) {
        if (!is_array($thread) || !empty($thread['deleted'])) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        $messages = [];
        foreach ((array) ($thread['messages'] ?? []) as $one) {
            if (is_array($one)) {
                $messages[] = $one;
            }
        }
        if (is_array($thread['first'] ?? null)) {
            $messages[] = $thread['first'];
        }
        foreach ((array) ($thread['drafts'] ?? []) as $draft) {
            if (!is_array($draft) || empty($draft['sent'])) {
                continue;
            }
            $draft['source'] = (string) ($draft['source'] ?? 'outbound-draft');
            $draft['received_at'] = (string) ($draft['sent_at'] ?? $draft['received_at'] ?? $draft['created_at'] ?? '');
            $messages[] = $draft;
        }
        foreach ($messages as $msg) {
            if (!flow_auto_message_is_outgoing($msg)) {
                continue;
            }
            $blob = trim((string) ($msg['to'] ?? '') . ' ' . (string) ($msg['cc'] ?? ''));
            $tos = function_exists('flow_auto_emails_in') ? flow_auto_emails_in($blob) : [];
            $match = false;
            foreach ($tos as $to) {
                if (mb_strtolower($to) === $email) {
                    $match = true;
                    break;
                }
            }
            if (!$match) {
                continue;
            }
            $rawWhen = trim((string) ($msg['received_at'] ?? $msg['sent_at'] ?? $msg['date'] ?? $msg['created_at'] ?? ''));
            $when = $rawWhen !== '' ? strtotime($rawWhen) : false;
            if ($when === false || $when <= 0) {
                $empty['why'] = 'utgående mejl till kunden saknar datum';
                $empty['thread_id'] = $tid;

                return $empty;
            }
            if ($when < $cut) {
                continue;
            }
            if ($when >= $bestAt) {
                $bestAt = $when;
                $bestStamp = date('c', $when);
                $bestTid = $tid;
            }
        }
    }
    if ($bestAt > 0) {
        return [
            'ok' => true,
            'hit' => true,
            'at' => $bestStamp,
            'thread_id' => $bestTid,
            'why' => 'redan mailad',
            'masked' => $masked,
        ];
    }

    return ['ok' => true, 'hit' => false, 'at' => '', 'thread_id' => '', 'why' => '', 'masked' => $masked];
}

/**
 * När automatisk offert är på: redan utskickat mejl till kunden stoppar nytt utskick,
 * påminnelse och stängning. Avstängd offert rörs inte här.
 *
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $set
 * @return array<string, mixed>|null
 */
function flow_auto_recent_hit_is_quote(string $tid, string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($tid === '' || $email === '' || !function_exists('flow_auto_thread_by_id')) {
        return false;
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread)) {
        return false;
    }
    $messages = (array) ($thread['messages'] ?? []);
    if (is_array($thread['first'] ?? null)) {
        $messages[] = $thread['first'];
    }
    foreach ($messages as $one) {
        if (!is_array($one) || !flow_auto_message_is_outgoing($one)) {
            continue;
        }
        $blob = mb_strtolower((string) ($one['to'] ?? '') . ' ' . (string) ($one['cc'] ?? ''));
        if (!str_contains($blob, $email)) {
            continue;
        }
        $kind = mb_strtolower((string) ($one['kind'] ?? ''));
        $text = (string) ($one['subject'] ?? '') . "\n" . (string) ($one['body'] ?? '') . "\n" . (string) ($one['body_text'] ?? '');
        if (in_array($kind, ['offert', 'offer', 'quote'], true) || str_contains($text, '[Bilaga:')
            || (function_exists('flow_inkorg_text_is_quote') && flow_inkorg_text_is_quote($text))) {
            return true;
        }
    }

    return false;
}

function flow_auto_recent_mail_gate(array $msg, array $set): ?array
{
    if (empty($set['quote_enabled'])) {
        return null;
    }
    if (!empty($GLOBALS['_FLOW_AUTO_SELFTEST']) || trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '')) !== '') {
        return null;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $offer = (string) ($labels['offer'] ?? '');
    if (!flow_auto_offer_is($offer) && function_exists('flow_inkorg_lead_case_offer')) {
        $offer = flow_inkorg_lead_case_offer($msg);
    }
    if (!flow_auto_offer_is($offer)) {
        return null;
    }
    $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $only = array_values(array_filter(array_map('strval', (array) ($set['only_from'] ?? []))));
    if ($only !== [] && !in_array($from, $only, true)) {
        return null;
    }
    $rcpt = flow_auto_customer_email($msg);
    if ($rcpt === '' || (function_exists('flow_lead_bought_partner') && flow_lead_bought_partner($rcpt))) {
        return null;
    }
    $prior = flow_auto_outgoing_recent($rcpt, 30);
    $formSure = function_exists('flow_inkorg_form_offer_sure') && flow_inkorg_form_offer_sure($msg, $labels) !== '';
    if (empty($prior['ok']) && !$formSure) {
        return [
            'action' => 'history_unread',
            'why' => (string) ($prior['why'] ?? 'utgående historik kunde inte läsas'),
            'sent' => 0,
            'mailed_thread' => (string) ($prior['thread_id'] ?? ''),
            'masked' => (string) ($prior['masked'] ?? ''),
        ];
    }
    if (empty($prior['ok'])) {
        return null;
    }
    if (empty($prior['hit'])) {
        return null;
    }
    // En skickad offert lämnas till 30-dagarsstoppet för samma produkt.
    // Ett vanligt utgående mejl stoppar här.
    if (flow_auto_recent_hit_is_quote((string) ($prior['thread_id'] ?? ''), $rcpt)) {
        return null;
    }

    return [
        'action' => 'redan_mailad',
        'why' => 'redan mailad',
        'sent' => 0,
        'mailed_at' => (string) ($prior['at'] ?? ''),
        'mailed_thread' => (string) ($prior['thread_id'] ?? ''),
        'masked' => (string) ($prior['masked'] ?? ''),
    ];
}

/** Ort ur adressfält eller «Villa i …» i ämnet. Ingen adress. */
function flow_auto_lead_place(array $msg): string
{
    $ort = '';
    if (function_exists('flow_lead_customer') && function_exists('flow_inkorg_reminder_place_fields')) {
        $cust = flow_lead_customer($msg);
        $place = flow_inkorg_reminder_place_fields((string) ($cust['address'] ?? ''));
        $ort = trim((string) ($place['ort'] ?? ''));
    }
    if ($ort === '' && preg_match('/villa\s+i\s+(.+)$/iu', (string) ($msg['subject'] ?? ''), $m) === 1) {
        $ort = trim((string) $m[1], " \t.");
    }
    if (str_contains($ort, '@')) {
        return '';
    }

    return mb_substr($ort, 0, 80);
}

/** Visningsnamn utan e-post. */
function flow_auto_lead_person_name(array $msg): string
{
    $name = '';
    if (function_exists('flow_lead_customer')) {
        $cust = flow_lead_customer($msg);
        $name = trim((string) ($cust['name'] ?? ''));
    }
    if ($name === '' || str_contains($name, '@')) {
        $name = trim((string) ($msg['from_name'] ?? ''));
    }
    if (str_contains($name, '@') || (function_exists('flow_auto_company_name') && flow_auto_company_name($name))) {
        return '';
    }

    return mb_substr($name, 0, 80);
}

/**
 * Om mallen och PDF:en som flow_auto_quote skulle bifoga finns.
 *
 * @param array<string, mixed> $set
 * @return array{template:int,pdf:int,why:string}
 */
function flow_auto_quote_assets_ready(string $offer, string $company, array $set): array
{
    $templateOffer = flow_auto_offer_mail($offer);
    $key = $templateOffer . '_' . $company;
    $label = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri', 'sol+batteri' => 'Sol+batteri'][$offer] ?? $offer;
    $raw = trim((string) (($set['templates'][$key] ?? '')));
    $plainId = 'offert-' . $templateOffer . '-' . $company;
    $plainCustom = function_exists('flow_notiser_active_body') ? flow_notiser_active_body($plainId) : '';
    $template = true;
    $why = '';
    if ($key === 'sol_hq') {
        $solA = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-hq-kopt') : '';
        $solB = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-hq-eget') : '';
        if (flow_auto_sol_hq_placeholder($raw) && $plainCustom === '' && $solA === '' && $solB === '') {
            $template = false;
            $why = 'solmallen för Huvudkontor är inte ifylld än';
        }
    }
    $useSol = $key === 'sol_hq' && (flow_auto_sol_hq_uses_sent_mall($raw) || $plainCustom !== '');
    $tplText = $plainCustom !== '' ? $plainCustom : $raw;
    if ($template && !$useSol && trim($tplText) === '') {
        $template = false;
        $why = 'ingen offertmall för ' . $label . ' (' . ($company === 'branch' ? 'Filial' : 'Huvudkontor') . ')';
    }
    $pdfBytes = function_exists('flow_notiser_quote_pdf_bytes') ? flow_notiser_quote_pdf_bytes($key) : null;
    $pdfOk = is_string($pdfBytes) && $pdfBytes !== '';
    if (!$pdfOk) {
        $path = flow_auto_quote_pdf_file($key);
        $pdfOk = $path !== '' && is_file($path) && (int) filesize($path) > 0;
    }
    if (!$pdfOk && function_exists('flow_notiser_quote_pdf_load')) {
        // Samma uppslag som utskicket (flow_notiser_quote_material): sol_hq med repo-PDF pekar på en fil som inte finns i trädet, uppladdningen gäller då.
        $pdfOk = (string) (flow_notiser_quote_pdf_load($key)['bytes'] ?? '') !== '';
    }
    // Fynd 29: har mallen egna bilagor gäller de, inte standard-PDF:en (samma val som utskicket).
    if (!function_exists('flow_offert_mall_id')) {
        require_once dirname(__DIR__) . '/offert_mall_redigera.php';
    }
    $stdOk = $pdfOk;
    $pdfOk = true;
    foreach ($key === 'sol_hq' ? ['kopt', 'eget'] : [''] as $v) {
        $mallId = flow_offert_mall_id($key, $v);
        $mall = $mallId !== '' ? flow_offert_mall_amne_bilagor($mallId, '', '', '') : null;
        $pdfOk = $pdfOk && ($mall !== null && $mall['bilagor'] !== null ? $mall['pdf'] : $stdOk);
    }
    if ($template && !$pdfOk && $why === '') {
        $why = 'offert-PDF saknas för ' . $label;
    }

    return ['template' => $template ? 1 : 0, 'pdf' => $pdfOk ? 1 : 0, 'why' => $why];
}
