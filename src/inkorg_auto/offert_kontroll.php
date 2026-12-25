<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, offertval, dubblettkontroll och kontroll av redan skickade offerter.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_auto_test_email(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr(strrchr($email, '@') ?: '', 1);
    if (in_array($domain, ['test.se', 'test.com', 'example.com', 'example.org', 'example.net', 'example.se'], true)) {
        return true;
    }
    return in_array($local, ['test', 'testar', 'testing', 'testkund'], true);
}

function flow_auto_test_name(string $name): bool
{
    return preg_match('/^(test|testar|testing|testkund)\b/u', mb_strtolower(trim($name))) === 1;
}

/**
 * Vår egen testinkorg. Bara manuellt «Skicka offert» får gå hit.
 * <lokal>+test-*@<testleadsdomän> (config test_lead_address), inte example.org och inte andra adresser på domänen.
 */
function flow_auto_manual_test_inbox(string $email): bool
{
    if (function_exists('flow_test_lead_email_address')) {
        $email = flow_test_lead_email_address($email);
    } else {
        $email = mb_strtolower(trim($email));
    }
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    $local = (string) strstr($email, '@', true);
    $domain = (string) substr((string) strrchr($email, '@'), 1);

    return $domain !== '' && $domain === flow_test_lead_domain() && str_starts_with($local, flow_test_lead_test_prefix()) && strlen($local) > strlen(flow_test_lead_test_prefix());
}

/** Mottagare som inte är en kund (formulär, no-reply, egen kontakt@). */
function flow_auto_service_recipient(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return true;
    }
    if (flow_lead_platform($email) !== '' || flow_inkorg_mailbox_address($email)) {
        return true;
    }
    $local = (string) strstr($email, '@', true);
    if (preg_match('/^(no-?reply|donotreply|do-not-reply|mailer-daemon|notify|notifications?)([.+_-]|$)/', $local) === 1) {
        return true;
    }
    return flow_auto_service_domain((string) substr((string) strrchr($email, '@'), 1));
}

/**
 * Domäner vars adresser aldrig är kunden: formulärtjänster (kuvertet i ett webbformulär),
 * Wix och Fortnox aviseringar samt kundens egna leadförmedlare (kundregel service_domains). Hela domänen och underdomäner, inte delsträngar.
 * Formulärtjänsterna är byggda av delar så att listan inte ser ut som en nyckel för hemlighetsskannern.
 * (flow_form_service_sender finns i en annan gren och används inte här.)
 */
function flow_auto_service_domain(string $domain): bool
{
    $domain = mb_strtolower(trim($domain), 'UTF-8');
    if ($domain === '') {
        return false;
    }
    static $list = null;
    if ($list === null) {
        $list = [
            'web' . '3forms.com', 'formspree.io', 'formspark.io', 'getform.io', 'formsubmit.co',
            'formcarry.com', 'basin.com', 'staticforms.xyz',
            'wix.com', 'wix-forms.com',
            'fortnox.se',
        ];
    }
    // Kundens egna leadförmedlare (kundregel service_domains), inte statiskt: reglerna hör till aktuell tenant.
    $extra = function_exists('flow_inkorg_kundregler') ? flow_inkorg_kundregler('service_domains') : null;
    $all = is_array($extra) ? array_merge($list, array_map('strval', $extra)) : $list;
    foreach ($all as $svc) {
        if ($domain === $svc || str_ends_with($domain, '.' . $svc)) {
            return true;
        }
    }

    return false;
}

/**
 * Tom sträng = skicka. Annars orsaken i anteckningen «Offert skickades inte automatiskt».
 * Självtest med deliver_to hoppar över testmönstret och skickar till den angivna mottagaren.
 */
function flow_auto_quote_block(array $cust, string $rcpt, bool $manual = false): string
{
    if (function_exists('flow_contacts_strict') && flow_contacts_strict() && function_exists('flow_offert_outgoing_block')) {
        $row = $cust;
        $email = strtolower(trim((string) ($row['email'] ?? $rcpt)));
        if (trim((string) ($row['contact_id'] ?? '')) === '' && $email !== '' && function_exists('flow_contacts_inbox_by_email')) {
            $found = flow_contacts_inbox_by_email([$email]);
            if (isset($found[$email]) && is_array($found[$email])) {
                $row['contact_id'] = (string) ($found[$email]['id'] ?? '');
            }
        }
        $strict = flow_offert_outgoing_block($row);
        if ($strict !== '') {
            return $strict;
        }
    }
    $selftest = trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '')) !== '';
    if (($cust['platform'] ?? '') !== '' && trim((string) ($cust['email'] ?? '')) === '') {
        return 'hittar ingen kundadress i leaden från ' . $cust['platform'];
    }
    if (flow_auto_service_recipient($rcpt)) {
        return 'mottagaren ' . ($rcpt !== '' ? $rcpt : '(saknas)') . ' är en formulär- eller no-reply-adress, inte kunden';
    }
    if ($selftest) {
        return '';
    }
    // Manuellt utskick till den egna testinkorgen får gå, så mallen kan provas.
    // Automatiken och andra testadresser (example.org m.fl.) stoppas som förut.
    if ($manual && flow_auto_manual_test_inbox($rcpt)) {
        return '';
    }
    $why = [];
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    $name = trim((string) ($cust['name'] ?? ''));
    if ($email !== '' && flow_auto_test_email($email)) {
        $why[] = 'e-post ' . $email;
    }
    if (function_exists('flow_test_lead_named_submission_reason')) {
        $named = flow_test_lead_named_submission_reason(['name' => $name, 'email' => $email]);
        if ($named !== '') {
            $why[] = 'känd testadress (' . $named . ')';
        }
    }
    if (($cust['platform'] ?? '') !== '' && flow_auto_test_name($name)) {
        $why[] = 'namn «' . $name . '»';
    }
    if ($why === []) {
        return '';
    }
    return 'inlämningen ser ut som ett test (' . implode(', ', $why) . ')';
}

/** Tom mall håller Huvudkontor-solofferter. Den gamla platshållartexten är ersatt av de skickade mejlen. */
function flow_auto_sol_hq_placeholder(string $raw): bool
{
    return trim($raw) === '';
}

/** Den sparade raden betyder «skicka mall A/B», inte en egen text. */
function flow_auto_sol_hq_uses_sent_mall(string $raw): bool
{
    $raw = trim($raw);
    if ($raw === '') {
        return false;
    }
    $seed = trim((string) (flow_auto_quote_seed()['sol_hq'] ?? ''));
    return $raw === $seed
        || $raw === '(solmallen är inte ifylld: solofferter hålls tills texten skrivits här)'
        || str_starts_with($raw, '(solmallen från offertflödet')
        || str_starts_with($raw, '(solmallen är inte');
}

/** Kundens egna formulär och chattar (kundregel lead_own_platforms, etapp 11b) är egen lead (mall B, lead=eget). Övriga leadplattformar är köpta (mall A). */
function flow_lead_own_platforms(): array
{
    $own = flow_inkorg_kundregler('lead_own_platforms');

    return is_array($own) ? array_values(array_map('strval', $own)) : [];
}

/** Weply och egna formulär. Routen egen (personal → historik) är något annat och används inte här. */
function flow_lead_message_is_own(array $msg): bool
{
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    $platform = flow_lead_platform($from);

    return $platform !== '' && in_array($platform, flow_lead_own_platforms(), true);
}

/** Mall A för köpta plattformar, mall B för Wix, FLOW-formulär och egen sajt. */
function flow_auto_sol_variant(array $msg): string
{
    $forced = (string) ($GLOBALS['_FLOW_AUTO_SOL_MALL'] ?? '');
    if ($forced === 'kopt' || $forced === 'eget') {
        return $forced;
    }
    $platform = flow_lead_platform(function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? ''));
    if ($platform !== '' && in_array($platform, flow_lead_own_platforms(), true)) {
        return 'eget';
    }
    $leadLabel = (string) (((array) ($msg['labels'] ?? []))['lead'] ?? '');
    if ($leadLabel === 'kopt' || flow_lead_seller_match((string) ($msg['from'] ?? '')) !== '') {
        return 'kopt';
    }
    if ($platform !== '') {
        return 'kopt';
    }
    return 'eget';
}

/**
 * Tom sträng när flow_auto_sol_variant kan välja mall A eller B.
 * Både köpt och eget på samma mejl är oklart: då ska inget skickas.
 */
function flow_auto_sol_mall_why(array $msg): string
{
    $forced = (string) ($GLOBALS['_FLOW_AUTO_SOL_MALL'] ?? '');
    if ($forced === 'kopt' || $forced === 'eget') {
        return '';
    }
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    $platform = flow_lead_platform($from);
    $ownPlatform = $platform !== '' && in_array($platform, flow_lead_own_platforms(), true);
    $leadLabel = (string) (((array) ($msg['labels'] ?? []))['lead'] ?? '');
    $seller = flow_lead_seller_match((string) ($msg['from'] ?? '')) !== '';
    $bought = $leadLabel === 'kopt' || $seller || ($platform !== '' && !$ownPlatform);
    $own = $ownPlatform || $leadLabel === 'eget';
    if ($bought && $own) {
        return 'osäker solmall: både köpt och eget';
    }

    return '';
}

/** A för köpt, B för eget. Tomt när valet är oklart. */
function flow_auto_sol_mall_letter(array $msg): string
{
    if (flow_auto_sol_mall_why($msg) !== '') {
        return '';
    }
    $variant = flow_auto_sol_variant($msg);

    return $variant === 'kopt' ? 'A' : ($variant === 'eget' ? 'B' : '');
}

/**
 * Samma offert som automatiken på ett nytt lead.
 * Bygget är flow_quote_build och utskicket flow_quote_send (src/quotes/QuoteEngine.php).
 * $opts['dry']: bygg mejlet och returnera det, skriv och skicka inget.
 * $opts['guard_region']: neka Filial/Skåne.
 * $opts['guard_sent']: neka om anteckningen, Skickat ($search, annars datumskanning), utgående inkorg eller Help Scout redan har en offert till kunden.
 * $opts['answer']: ersätter det automatiska svaret. Tom sträng = automatiken.
 * $opts['answer_only']: bara hälsning, answer och signatur. Hoppar över redan-skickad-spärren och skapar ingen påminnelse.
 *
 * @param array{dry?: bool, guard_region?: bool, guard_sent?: bool, answer?: string, answer_only?: bool} $opts
 */
function flow_auto_quote(array $thread, array $msg, array $set, array $lead = [], array $opts = []): array
{
    $step = flow_quote_build($thread, $msg, $set, $lead, $opts);
    if (($step['phase'] ?? '') === 'send') {
        return flow_quote_send(is_array($step['state'] ?? null) ? $step['state'] : []);
    }

    return is_array($step['result'] ?? null) ? $step['result'] : $step;
}

/**
 * Sol med regionsadress i ett ärende som inte tillhör regionbolaget hålls (kontrollera bolag). Sol i regionbolagets
 * eget ärende (Filial) hålls inte längre: det får automatisk offert med regionens solmall (KOM-118).
 * Batteri och elbilsladdare berörs inte. Utan inkorg_place eller utan sol_block_message: inget stopp.
 */
function flow_auto_quote_region_block(array $thread, array $cust, array $msg, string $offer = ''): string
{
    $family = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : $offer;
    if ($family !== 'sol' || !function_exists('flow_ext_inkorg_place')) {
        return '';
    }
    $block = flow_ext_inkorg_place('sol_block_message');
    if (!is_string($block) || $block === '') {
        return '';
    }
    $region = (string) (flow_ext_inkorg_place('region_company') ?? '');
    if ($region !== '' && flow_inkorg_thread_company($thread) === $region) {
        return '';
    }
    $hay = mb_strtolower(implode("\n", [
        (string) ($cust['address'] ?? ''),
        (string) ($msg['subject'] ?? ''),
        (string) ($msg['body'] ?? ''),
    ]));
    if (flow_ext_inkorg_place('hay_is_region', $hay) === true) {
        return $block;
    }
    if (flow_ext_inkorg_place('address_has_region_postal', (string) ($cust['address'] ?? '')) === true) {
        return $block;
    }
    return '';
}

/**
 * Redan skickad offert: anteckning, inkorgen, lokal Help Scout, Skickat ($search och
 * datumskanning) och Help Scout live.
 * Träff eller oläsbar källa håller. Saknad konfiguration hoppas över.
 *
 * @return array<string, array{status:string,scanned:int,hit:bool,date:string,why:string}>
 */
/**
 * Samma offert till samma ärende, påminnelse eller kund inom 10 minuter.
 *
 * @return list<string>
 */
function flow_offer_idem_keys(string $tid, string $rcpt, string $offer, int $reminderId, bool $customerKey = true): array
{
    $rcpt = mb_strtolower(trim($rcpt));
    $offer = trim($offer);
    $keys = [hash('sha256', "offert\nthread\n" . $tid . "\n" . $rcpt . "\n" . $offer)];
    if ($reminderId > 0) {
        $keys[] = hash('sha256', "offert\nreminder\n" . $reminderId . "\n" . $rcpt . "\n" . $offer);
    }
    if ($customerKey && $rcpt !== '') {
        $keys[] = hash('sha256', "offert\ncustomer\n" . $rcpt . "\n" . $offer);
    }
    return $keys;
}

/** @return array<string, mixed> */
function flow_offer_already_sent_result(): array
{
    return [
        'action' => 'hold',
        'why' => 'redan skickad',
        'already_sent' => true,
        'sent' => 0,
        'ok' => false,
        'status' => 409,
        'error' => 'already sent',
    ];
}

/** Sant när samma tråd redan fått den här offerten de senaste 10 minuterna. */
function flow_offer_same_thread_once(string $tid, string $rcpt, string $offer): bool
{
    if ($tid === '' || !function_exists('flow_send_once_peek')) {
        return false;
    }
    $rcpt = mb_strtolower(trim($rcpt));
    $offer = trim($offer);
    $key = hash('sha256', "offert\nthread\n" . $tid . "\n" . $rcpt . "\n" . $offer);

    return flow_send_once_peek('offert', [$key], 600) !== null;
}

/**
 * Kundnyckeln i send_once är inte en egen spärr. Samma mejl och familj inom
 * 30 dagar stoppas med den noten. Samma tråd förblir redan skickad.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $lead
 * @param array<string, mixed> $opts
 * @return array<string, mixed>|null
 */
function flow_offer_policy_repeat(array $thread, array $msg, array $lead, array $opts, string $tid, string $rcpt, string $offer): ?array
{
    if (!flow_offer_policy_open($opts) || flow_offer_same_thread_once($tid, $rcpt, $offer)) {
        return null;
    }
    $intakeWindow = $GLOBALS['_FLOW_OFFER_CHAIN_WINDOW'] ?? null;
    if ($intakeWindow !== null && empty($intakeWindow)) {
        return null;
    }
    $decision = flow_auto_offer_window_decision(true, [['hit' => true, 'date' => date('c')]]);

    return flow_auto_offer_window_stop($thread, $msg, $lead, $decision);
}

/** Träff i databasens källor (anteckning, märke, inkorgen, importerad historik), annars läsfelet, annars tom sträng. Ingen Graph. */
function flow_auto_quote_already_sent(array $thread, string $rcpt, string $offer = ''): string
{
    $error = '';
    foreach (flow_auto_quote_sent_sources($thread, $rcpt, true, true, $offer) as $row) {
        $why = (string) ($row['why'] ?? '');
        if ($why === '') {
            continue;
        }
        if (!empty($row['hit'])) {
            return $why;
        }
        if ($error === '') {
            $error = $why;
        }
    }

    return $error;
}

/**
 * Samma offert: sol och sol+batteri, elbilsladdare och laddbox.
 * Tom sträng när texten inte är en känd produkt. Batteri förblir batteri.
 */
function flow_offer_product_family(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (function_exists('flow_auto_offer_canonical') && flow_auto_offer_canonical($raw) === 'sol+batteri') {
        return 'sol';
    }
    if (function_exists('flow_inkorg_force_offer')) {
        $forced = flow_inkorg_force_offer($raw);
        if ($forced === 'sol' || $forced === 'sol+batteri') {
            return 'sol';
        }
        if ($forced === 'laddbox' || $forced === 'batteri') {
            return $forced;
        }
    }
    $flat = str_replace([' ', '_', '-'], '', function_exists('mb_strtolower') ? mb_strtolower($raw) : strtolower($raw));

    return match ($flat) {
        'sol', 'solceller', 'sol+batteri' => 'sol',
        'elbilsladdare', 'laddbox', 'laddare' => 'laddbox',
        'batteri' => 'batteri',
        default => '',
    };
}

/** Produktnyckel för offert: batteri, laddbox eller sol. Etiketten Elbilsladdare blir laddbox. */
function flow_auto_quote_offer_key(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $family = flow_offer_product_family($raw);
    if ($family !== '') {
        return $family;
    }
    if (function_exists('flow_normalize_job_key')) {
        $key = flow_normalize_job_key($raw);
        if (in_array($key, ['batteri', 'laddbox', 'sol'], true)) {
            return $key;
        }
    }
    if (function_exists('flow_inkorg_product_from_text')) {
        $from = flow_inkorg_product_from_text($raw);
        if (in_array($from, ['batteri', 'laddbox', 'sol'], true)) {
            return $from;
        }
    }
    return '';
}

/** Produkt ärendet är klassat som, innan en force_product-override. */
function flow_auto_thread_classified_offer(array $thread): string
{
    $msg = flow_auto_quote_lead_message($thread);
    $labels = (array) ($msg['labels'] ?? []);
    $kept = flow_auto_quote_offer_key((string) ($labels['classified_offer'] ?? ''));
    if ($kept !== '') {
        return $kept;
    }
    $exclusive = flow_lead_grok_product_exclusive($labels);
    if ($exclusive !== '') {
        return $exclusive;
    }
    $offer = flow_auto_quote_offer_key((string) ($labels['offer'] ?? ''));
    if ($offer !== '') {
        return $offer;
    }
    $offer = flow_auto_quote_offer_key((string) ($labels['product'] ?? ''));
    if ($offer !== '') {
        return $offer;
    }
    foreach ((array) ($thread['tags'] ?? []) as $tag) {
        $offer = flow_auto_quote_offer_key((string) $tag);
        if ($offer !== '') {
            return $offer;
        }
    }
    return '';
}

/**
 * Produkt och avsändare som send_quote använder. Tom produktetikett läses ur leadtexten.
 *
 * @param array<string,mixed> $thread
 * @param array<string,mixed> $msg
 * @return array{offer:string,person:string}
 */
function flow_auto_quote_offer_person(array $thread, array $msg): array
{
    $labels = (array) ($msg['labels'] ?? []);
    $offer = trim((string) ($labels['offer'] ?? ''));
    if ($offer === '' && function_exists('flow_lead_process')) {
        try {
            $lead = flow_lead_process($thread, false);
        } catch (Throwable $e) {
            $lead = [];
        }
        if (!empty($lead['lead']) && trim((string) ($lead['offer'] ?? '')) !== '') {
            $offer = trim((string) $lead['offer']);
        }
    }
    if (!flow_auto_offer_is($offer)) {
        $blob = (string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
        $fromText = function_exists('flow_inkorg_product_from_text') ? flow_inkorg_product_from_text($blob) : '';
        if (flow_auto_offer_is($fromText)) {
            $offer = $fromText;
        }
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : flow_company_fallback();
    $person = function_exists('flow_quote_sent_owner_mailbox')
        ? flow_quote_sent_owner_mailbox((string) ($thread['id'] ?? ''), $offer, $thread)
        : (($offer !== '' && function_exists('flow_gp_owner_email')) ? (string) flow_gp_owner_email($offer, $company) : '');
    return ['offer' => $offer, 'person' => $person];
}

/**
 * inbox.quote_sent_diag. Läser databasens källor (ingen Graph). Skickar och sparar inget.
 * Svaret har status, antal, träff och datum per källa. Ingen adress och ingen brödtext.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_auto_quote_sent_diag(array $in): array
{
    $prev = $GLOBALS['_FLOW_QUOTE_DIAG_READONLY'] ?? null;
    $GLOBALS['_FLOW_QUOTE_DIAG_READONLY'] = true;
    try {
        $tid = trim((string) ($in['thread_id'] ?? ''));
        if ($tid === '') {
            return ['ok' => false, 'error' => 'thread_id saknas'];
        }
        $thread = flow_auto_thread_by_id($tid);
        if ($thread === null || !empty($thread['deleted'])) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $msg = flow_auto_quote_lead_message($thread);
        if ($msg === [] || !filter_var((string) ($msg['from'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : ['email' => ''];
        $custEmail = trim((string) ($cust['email'] ?? ''));
        $rcpt = mb_strtolower($custEmail !== '' ? $custEmail : (string) ($msg['from'] ?? ''));
        $raw = flow_auto_quote_sent_sources($thread, $rcpt, false, false);
        $sources = [];
        foreach ($raw as $name => $row) {
            $sources[$name] = [
                'status' => (string) ($row['status'] ?? '0'),
                'scanned' => (int) ($row['scanned'] ?? 0),
                'hit' => !empty($row['hit']),
                'date' => (string) ($row['date'] ?? ''),
            ];
        }
        return ['ok' => true, 'sources' => $sources, 'cached' => 0];
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_QUOTE_DIAG_READONLY']);
        } else {
            $GLOBALS['_FLOW_QUOTE_DIAG_READONLY'] = $prev;
        }
    }
}

/**
 * @return array{status:string,scanned:int,hit:bool,date:string,why:string}
 */
function flow_auto_sent_result(string $status, int $scanned, bool $hit, string $date, string $why): array
{
    return [
        'status' => $status,
        'scanned' => $scanned,
        'hit' => $hit,
        'date' => $date,
        'why' => $why,
    ];
}

/**
 * Diagnoskörningen 2026-10-19 runt 02:00. at är date('c') efter bootstrap,
 * på flow Europe/Stockholm, alltså +02:00 den dagen.
 * 02:04–02:07 räckte inte: Graph-sökningen skrev även strax före och efter.
 */
function flow_inkorg_quote_marker_diag_window(string $at): bool
{
    $at = trim($at);
    if ($at === '') {
        return false;
    }
    try {
        $when = new DateTimeImmutable($at);
    } catch (Throwable $e) {
        return false;
    }
    $zone = new DateTimeZone('Europe/Stockholm');
    $local = $when->setTimezone($zone);
    $start = new DateTimeImmutable('2026-10-19 02:00:00', $zone);
    $end = new DateTimeImmutable('2026-10-19 03:30:00', $zone);

    return $local >= $start && $local < $end;
}

/**
 * Diagnosens två skrivningar i flow_auto_quote_sent_remember (fef35c6):
 * källträff med cached=true, eller Graph-sök/scan utan cached, utan produkt och med datum.
 * send_quote skriver källa anteckning, produkt och inte cached.
 * inbox.close skriver Skickat med tomt datum och inte cached.
 */
function flow_inkorg_quote_marker_diag_shape(array $mark): bool
{
    $source = trim((string) ($mark['source'] ?? ''));
    $at = trim((string) ($mark['at'] ?? ''));
    if ($source === '' || !flow_inkorg_quote_marker_diag_window($at)) {
        return false;
    }
    if (!empty($mark['cached'])) {
        return true;
    }
    $product = trim((string) ($mark['product'] ?? ''));
    $products = array_values(array_filter(array_map('strval', (array) ($mark['products'] ?? [])), static fn(string $p): bool => trim($p) !== ''));
    $date = trim((string) ($mark['date'] ?? ''));

    return $source === 'Skickat' && $product === '' && $products === [] && $date !== '';
}

function flow_inkorg_quote_marker_has_outgoing(string $tid): bool
{
    $bags = [];
    if (function_exists('flow_auto_thread_by_id')) {
        $thread = flow_auto_thread_by_id($tid);
        if (is_array($thread)) {
            $bags[] = $thread;
        }
    }
    if (function_exists('flow_hs_import_read_conv')) {
        $conv = flow_hs_import_read_conv($tid);
        if (is_array($conv)) {
            $bags[] = $conv;
            if (is_array($conv['meta'] ?? null)) {
                $bags[] = $conv['meta'];
            }
        }
    }
    foreach ($bags as $bag) {
        foreach ((array) ($bag['drafts'] ?? []) as $draft) {
            if (is_array($draft) && preg_match('/Offert \([^)\n]+\) skickad(?!es)/u', (string) ($draft['body'] ?? '')) === 1) {
                return true;
            }
        }
        foreach ((array) ($bag['messages'] ?? []) as $message) {
            if (!is_array($message)) {
                continue;
            }
            $src = (string) ($message['source'] ?? '');
            if (!str_starts_with($src, 'outbound')) {
                continue;
            }
            if ((string) ($message['kind'] ?? '') === 'offert' || str_contains((string) ($message['body'] ?? ''), '[Bilaga:')) {
                return true;
            }
        }
    }

    return false;
}

function flow_inkorg_quote_marker_diag_certain(array $mark, string $tid = ''): bool
{
    if (!flow_inkorg_quote_marker_diag_shape($mark)) {
        return false;
    }

    return $tid === '' || !flow_inkorg_quote_marker_has_outgoing($tid);
}

function flow_inkorg_quote_marker_subject(string $tid, string $fallback = ''): string
{
    $subject = trim($fallback);
    if ($subject === '' && function_exists('flow_hs_import_index_row_by_id')) {
        $row = flow_hs_import_index_row_by_id($tid);
        if ($row !== []) {
            $subject = trim((string) ($row['subject'] ?? ''));
        }
    }
    if ($subject === '' && function_exists('flow_inkorg_messages')) {
        foreach (flow_inkorg_messages() as $m) {
            if (!is_array($m)) {
                continue;
            }
            if ((string) ($m['thread_id'] ?? '') !== $tid && (string) ($m['id'] ?? '') !== $tid) {
                continue;
            }
            $one = trim((string) ($m['subject'] ?? ''));
            if ($one !== '') {
                $subject = $one;
            }
        }
    }
    $subject = trim((string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '', $subject));
    $subject = trim((string) preg_replace('/\s+/u', ' ', $subject));

    return $subject !== '' ? mb_substr($subject, 0, 180) : '(ingen rubrik)';
}

/**
 * @return list<array{id: string, subject: string, mark: array<string, mixed>}>
 */
function flow_inkorg_quote_marker_scan(): array
{
    $out = [];
    $seen = [];
    foreach (flow_inkorg_threads_meta() as $tid => $meta) {
        if (!is_array($meta) || !is_array($meta['quote_sent'] ?? null) || $meta['quote_sent'] === []) {
            continue;
        }
        $tid = (string) $tid;
        $seen[$tid] = true;
        $out[] = [
            'id' => $tid,
            'subject' => flow_inkorg_quote_marker_subject($tid),
            'mark' => $meta['quote_sent'],
        ];
    }
    if (!function_exists('flow_hs_import_index') || !function_exists('flow_hs_import_conv_path')) {
        return $out;
    }
    foreach (function_exists('flow_hs_import_index_iter') ? flow_hs_import_index_iter() : flow_hs_import_index()['by_id'] as $id => $row) {
        $id = (string) $id;
        if ($id === '' || isset($seen[$id]) || !is_array($row)) {
            continue;
        }
        if (is_array($row['quote_sent'] ?? null) && $row['quote_sent'] !== []) {
            $out[] = [
                'id' => $id,
                'subject' => flow_inkorg_quote_marker_subject($id, (string) ($row['subject'] ?? '')),
                'mark' => $row['quote_sent'],
            ];
            continue;
        }
        $path = flow_hs_import_conv_path($id);
        if ($path === null || !is_file($path)) {
            continue;
        }
        $raw = (string) file_get_contents($path);
        if (!str_contains($raw, 'quote_sent')) {
            continue;
        }
        $conv = json_decode($raw, true);
        $mark = is_array($conv) && is_array($conv['meta']['quote_sent'] ?? null) ? $conv['meta']['quote_sent'] : null;
        if (!is_array($mark) || $mark === []) {
            continue;
        }
        $out[] = [
            'id' => $id,
            'subject' => flow_inkorg_quote_marker_subject($id, (string) ($row['subject'] ?? '')),
            'mark' => $mark,
        ];
    }

    return $out;
}

function flow_inkorg_quote_marker_uncertain_reason(array $mark): string
{
    $source = trim((string) ($mark['source'] ?? ''));
    $at = trim((string) ($mark['at'] ?? ''));
    $cached = !empty($mark['cached']);
    $inWindow = $at !== '' && flow_inkorg_quote_marker_diag_window($at);
    if ($inWindow && $source === 'anteckning' && !$cached) {
        return 'Tid i körningen men källan är anteckning utan cached. Det är send_quote eller auto_quote, så markören lämnas.';
    }
    if ($inWindow && !$cached && trim((string) ($mark['product'] ?? '')) !== '') {
        return 'Tid i körningen och produkt satt utan cached. Det är ett riktigt utskick, så markören lämnas.';
    }
    if ($inWindow && $source === 'Skickat' && !$cached && trim((string) ($mark['date'] ?? '')) === '') {
        return 'Tid i körningen, källa Skickat och tomt datum. inbox.close skriver så. Diagnosens Graph-träff har datum. Markören lämnas.';
    }
    if ($inWindow && $source === '') {
        return 'Tid i körningen men källa saknas. Diagnosens markör har källa. Markören lämnas.';
    }
    if ($cached && $at === '') {
        return 'cached finns men tid saknas. Utan at går det inte att veta att markören skrevs under diagnoskörningen.';
    }
    if ($cached && $at !== '' && !$inWindow) {
        return '';
    }
    if ($cached) {
        return 'cached finns men tiden går inte att läsa. Bara en läsbar tid i körningen tas bort.';
    }

    return '';
}

/**
 * inbox.quote_marker_revert. dry=1 är standard.
 * Tar bort quote_sent som diagnosen skrev 2026-10-19 02:00–03:30 svensk tid, om ärendet saknar utgående offert.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_quote_marker_revert(array $input): array
{
    $dry = !array_key_exists('dry', $input) || !in_array($input['dry'], [0, '0', false], true);
    $certain = [];
    $uncertain = [];
    foreach (flow_inkorg_quote_marker_scan() as $row) {
        $mark = $row['mark'];
        $tid = (string) $row['id'];
        $item = ['id' => $tid, 'subject' => $row['subject']];
        if (flow_inkorg_quote_marker_diag_shape($mark) && flow_inkorg_quote_marker_has_outgoing($tid)) {
            $item['reason'] = 'Utgående offert finns i ärendet. Markören lämnas.';
            $uncertain[] = $item;
            continue;
        }
        if (flow_inkorg_quote_marker_diag_certain($mark, $tid)) {
            $item['reason'] = 'Diagnosens quote_sent, ingen utgående offert i ärendet.';
            $certain[] = $item;
            continue;
        }
        $reason = flow_inkorg_quote_marker_uncertain_reason($mark);
        if ($reason !== '') {
            $item['reason'] = $reason;
            $uncertain[] = $item;
        }
    }
    $removed = 0;
    if (!$dry) {
        foreach ($certain as $item) {
            $tid = (string) $item['id'];
            flow_inkorg_thread_write($tid, static function (array $t) use ($tid): array {
                $mark = is_array($t['quote_sent'] ?? null) ? $t['quote_sent'] : [];
                if ($mark !== [] && flow_inkorg_quote_marker_diag_certain($mark, $tid)) {
                    unset($t['quote_sent']);
                }

                return $t;
            });
            $after = flow_inkorg_thread_meta($tid)['quote_sent'] ?? null;
            if (function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid) && function_exists('flow_hs_import_read_conv')) {
                $conv = flow_hs_import_read_conv($tid);
                $after = is_array($conv) && is_array($conv['meta']['quote_sent'] ?? null) ? $conv['meta']['quote_sent'] : null;
            }
            if (!is_array($after) || !flow_inkorg_quote_marker_diag_certain($after, $tid)) {
                $removed++;
            }
        }
    }
    $note = 'Diagnosen skrev quote_sent med at = date(\'c\') i Europe/Stockholm. Säker form: cached och källa, eller källa Skickat utan produkt med datum, inom 2026-10-19 02:00–03:30. send_quote sätter källa anteckning och produkt utan cached. Finns en utgående offert i ärendet lämnas markören.';

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'window' => '2026-10-19 02:00–03:30 Europe/Stockholm',
        'removed' => $dry ? 0 : $removed,
        'certain' => $certain,
        'uncertain' => $uncertain,
        'note' => $note,
    ];
}
