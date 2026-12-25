<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, leadplattformar, säljare, köpta leads, partneradresser och plattformsautentisering.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Leadplattformar (avsändardomän). Kunden står i mejltexten, inte i From. Butiksorder ingår inte. */
function flow_lead_platforms(): array
{
    // Processcachen är per kund: cron byter kund i samma process (etapp 11b).
    $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 0;
    $cache = $GLOBALS['_FLOW_LEAD_PLATFORMS'] ?? null;
    if (is_array($cache) && isset($cache[$tenant]) && is_array($cache[$tenant])) {
        return $cache[$tenant];
    }
    $list = function_exists('flow_lead_source_domains') ? flow_lead_source_domains() : [];
    $GLOBALS['_FLOW_LEAD_PLATFORMS'][$tenant] = $list;

    return $list;
}

/** Kundens kända köpta leadsäljare (källornas seed). Egna formulär (Wix, kalkyl) ingår inte. */
function flow_lead_seller_seed(): array
{
    return function_exists('flow_lead_source_seed_domains') ? flow_lead_source_seed_domains() : [];
}

function flow_lead_email_domain(string $email): string
{
    $email = mb_strtolower(trim($email));
    $dom = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    return trim($dom, " \t.<>");
}

/**
 * Sparad lista, eller frölistan när nyckeln saknas. Skriver inte filen.
 *
 * @return list<array{domain:string,added:string}>
 */
function flow_lead_seller_rows(): array
{
    $path = flow_inkorg_dir() . '/settings.json';
    if (!function_exists('flow_inkorg_side_sql') || !flow_inkorg_side_sql()) {
        clearstatcache(true, $path);
    }
    $stamp = function_exists('flow_inkorg_settings_cache_stamp')
        ? flow_inkorg_settings_cache_stamp()
        : ((is_file($path) ? ((string) filemtime($path) . ':' . (string) filesize($path)) : '0')
            . ':' . (int) ($GLOBALS['_FLOW_LEAD_SELLER_GEN'] ?? 0));
    if (
        isset($GLOBALS['_FLOW_LEAD_SELLER_ROWS'], $GLOBALS['_FLOW_LEAD_SELLER_STAMP'])
        && $GLOBALS['_FLOW_LEAD_SELLER_STAMP'] === $stamp
        && is_array($GLOBALS['_FLOW_LEAD_SELLER_ROWS'])
    ) {
        return $GLOBALS['_FLOW_LEAD_SELLER_ROWS'];
    }
    $d = function_exists('flow_inkorg_json_file') ? flow_inkorg_json_file('settings.json') : null;
    $raw = is_array($d) ? ($d['lead_sellers'] ?? null) : null;
    if (!is_array($raw)) {
        $rows = [];
        foreach (flow_lead_seller_seed() as $dom) {
            $rows[] = ['domain' => $dom, 'added' => ''];
        }
    } else {
        $rows = flow_lead_seller_normalize_rows($raw);
    }
    $domains = [];
    foreach ($rows as $row) {
        $domains[] = $row['domain'];
    }
    $GLOBALS['_FLOW_LEAD_SELLER_STAMP'] = $stamp;
    $GLOBALS['_FLOW_LEAD_SELLER_ROWS'] = $rows;
    $GLOBALS['_FLOW_LEAD_SELLER_DOMAINS'] = $domains;
    unset($GLOBALS['_FLOW_LEAD_SELLER_MATCH']);

    return $rows;
}

/** @return list<string> */
function flow_lead_seller_domains(): array
{
    flow_lead_seller_rows();
    if (isset($GLOBALS['_FLOW_LEAD_SELLER_DOMAINS']) && is_array($GLOBALS['_FLOW_LEAD_SELLER_DOMAINS'])) {
        return $GLOBALS['_FLOW_LEAD_SELLER_DOMAINS'];
    }

    return [];
}

/** @param mixed $raw @return list<array{domain:string,added:string}> */
function flow_lead_seller_normalize_rows(mixed $raw): array
{
    $out = [];
    $seen = [];
    $items = is_array($raw) ? $raw : [];
    foreach ($items as $item) {
        $domain = '';
        $added = '';
        if (is_array($item)) {
            $domain = mb_strtolower(trim((string) ($item['domain'] ?? '')));
            $added = trim((string) ($item['added'] ?? ''));
        } else {
            $domain = mb_strtolower(trim((string) $item));
        }
        $domain = trim($domain, " \t.<>");
        if (str_contains($domain, '@')) {
            $domain = flow_lead_email_domain($domain);
        }
        if ($domain === '' || !str_contains($domain, '.') || isset($seen[$domain])) {
            continue;
        }
        if ($added !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $added) !== 1) {
            $added = '';
        }
        $seen[$domain] = true;
        $out[] = ['domain' => $domain, 'added' => $added];
    }
    return $out;
}

/** @param mixed $input @param array<mixed> $previous @return list<array{domain:string,added:string}> */
function flow_lead_seller_merge_input(mixed $input, array $previous): array
{
    $prev = [];
    foreach (flow_lead_seller_normalize_rows($previous) as $row) {
        $prev[$row['domain']] = $row['added'];
    }
    $text = is_array($input) ? implode("\n", array_map(static fn ($v): string => is_array($v) ? (string) ($v['domain'] ?? '') : (string) $v, $input)) : (string) $input;
    $parts = preg_split('/[\s,;]+/u', mb_strtolower($text)) ?: [];
    $raw = [];
    foreach ($parts as $part) {
        $dom = trim((string) $part, " \t.<>");
        if ($dom === '') {
            continue;
        }
        $raw[] = ['domain' => $dom, 'added' => $prev[$dom] ?? ''];
    }
    return flow_lead_seller_normalize_rows($raw);
}

/** Träff mot listan, inklusive underdomän. Tom sträng = ingen säljare. */
function flow_lead_seller_match(string $emailOrDomain): string
{
    $dom = str_contains($emailOrDomain, '@') ? flow_lead_email_domain($emailOrDomain) : mb_strtolower(trim($emailOrDomain, " \t.<>"));
    if ($dom === '') {
        return '';
    }
    if (isset($GLOBALS['_FLOW_LEAD_SELLER_MATCH']) && is_array($GLOBALS['_FLOW_LEAD_SELLER_MATCH']) && array_key_exists($dom, $GLOBALS['_FLOW_LEAD_SELLER_MATCH'])) {
        return (string) $GLOBALS['_FLOW_LEAD_SELLER_MATCH'][$dom];
    }
    $hit = '';
    foreach (flow_lead_seller_domains() as $seller) {
        if (flow_auto_domain_aligned($dom, $seller)) {
            $hit = $seller;
            break;
        }
    }
    $GLOBALS['_FLOW_LEAD_SELLER_MATCH'][$dom] = $hit;

    return $hit;
}

/** Local-delen är en portal, ett formulär eller no-reply, inte en person. */
function flow_lead_noreply_local(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if (!str_contains($email, '@')) {
        return false;
    }
    $local = (string) strstr($email, '@', true);
    return preg_match('/^(no-?reply|donotreply|do-not-reply|mailer-daemon|notifications?)([.+_-]|$)/', $local) === 1;
}

/** Avisering från en portal, till exempel notify@, när texten har en kundadress. */
function flow_lead_notify_local(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if (!str_contains($email, '@')) {
        return false;
    }
    $local = (string) strstr($email, '@', true);
    return preg_match('/^notify([.+_-]|$)/', $local) === 1;
}

/**
 * Partner, leadportal eller no-reply. Aldrig kundens e-post.
 * Kända portaler ligger i flow_lead_platforms(). Fler domäner kommer från leadsäljlistan.
 */
function flow_lead_partner_address(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if (flow_lead_platform($email) !== '' || flow_lead_seller_match($email) !== '') {
        return true;
    }
    return flow_lead_noreply_local($email);
}

/**
 * Avsändardomän för en köpt leadkälla (Nordsolen, Offerta, Hemsol och övriga i listan).
 * Egna formulär (Wix, kalkyl) och generellt no-reply är inte köpta källor.
 */
function flow_lead_bought_partner(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    $platform = flow_lead_platform($email);
    if ($platform !== '' && in_array($platform, flow_lead_own_platforms(), true)) {
        return false;
    }
    if (flow_lead_seller_match($email) !== '') {
        return true;
    }
    if (!function_exists('flow_lead_source_id')) {
        return false;
    }
    $id = flow_lead_source_id($email);

    return $id !== '' && !in_array($id, flow_lead_not_bought_ids(), true);
}

/**
 * Räknar ärenden och kontakter där kundens e-post är en partner. Bara antal, skriver inget.
 *
 * @return array{ok:bool,threads:int,inbox_contacts:int,contacts:int}
 */
function flow_lead_partner_customer_counts(): array
{
    $threads = 0;
    if (function_exists('flow_inkorg_threads_meta')) {
        foreach (flow_inkorg_threads_meta() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $email = (string) ($row['customer_email'] ?? '');
            if ($email !== '' && flow_lead_partner_address($email)) {
                $threads++;
            }
        }
    }
    $inbox = 0;
    if (function_exists('flow_inkorg_contacts')) {
        foreach (flow_inkorg_contacts(true) as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ((array) ($row['emails'] ?? []) as $email) {
                if (flow_lead_partner_address((string) $email)) {
                    $inbox++;
                    break;
                }
            }
        }
    }
    $contacts = 0;
    if (function_exists('flow_kontakter_load')) {
        foreach (flow_kontakter_load() as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ((array) ($row['owners'] ?? []) as $owner) {
                if (is_array($owner) && flow_lead_partner_address((string) ($owner['email'] ?? ''))) {
                    $contacts++;
                    break;
                }
            }
        }
    }
    return ['ok' => true, 'threads' => $threads, 'inbox_contacts' => $inbox, 'contacts' => $contacts];
}

/**
 * Privatpost och internetleverantörer. Lärs aldrig in som leadsäljare.
 * Stjärna betyder resten av domänen: hotmail.* träffar hotmail.se och hotmail.co.uk.
 *
 * @return list<string>
 */
function flow_lead_personal_domains(): array
{
    return [
        'gmail.com', 'googlemail.com', 'hotmail.*', 'outlook.*', 'live.*', 'msn.com',
        'icloud.com', 'me.com', 'mac.com', 'yahoo.*', 'aol.com', 'protonmail.*', 'proton.me',
        'telia.com', 'bredband.net', 'comhem.se', 'spray.se', 'tele2.se', 'bahnhof.se', 'glocalnet.net',
    ];
}

function flow_lead_personal_domain(string $domain): bool
{
    $domain = mb_strtolower(trim($domain, " \t.<>"));
    if ($domain === '' || !str_contains($domain, '.')) {
        return false;
    }
    foreach (flow_lead_personal_domains() as $pattern) {
        $pattern = mb_strtolower($pattern);
        if (str_ends_with($pattern, '.*')) {
            $stem = substr($pattern, 0, -2);
            if ($stem !== '' && preg_match('/(^|\.)' . preg_quote($stem, '/') . '\./', $domain) === 1) {
                return true;
            }
            continue;
        }
        if ($domain === $pattern || str_ends_with($domain, '.' . $pattern)) {
            return true;
        }
    }
    return false;
}

/**
 * Stödlista. Grok sätter is_lead_seller. Listan styr inte klassningen.
 * Import och omklassning fyller inte på.
 */
function flow_lead_seller_learn_from_labels(array $msg, array $labels): void
{
    if (!empty($GLOBALS['_FLOW_INGEST_DRY']) || !empty($GLOBALS['_FLOW_HS_IMPORTING'])) {
        return;
    }
    if ((string) ($msg['source'] ?? '') === 'helpscout_import' || (string) ($labels['source'] ?? '') === 'import') {
        return;
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($msg)) {
        return;
    }
    // Ett no-reply-relä eller en transportavsändare (Drip, Mandrill …) bär andras post. Dess domän är ingen säljare.
    $sender = flow_lead_sender_address($msg);
    if (function_exists('flow_lead_source_id')
        && (flow_lead_source_local_blocked($sender) || in_array(flow_lead_source_id($sender), flow_lead_transport_source_ids(), true))) {
        return;
    }
    $remember = static function (string $dom): void {
        if ($dom === '' || !str_contains($dom, '.') || flow_lead_personal_domain($dom)) {
            return;
        }
        if (in_array($dom, flow_lead_own_platforms(), true) || flow_lead_seller_match($dom) !== '') {
            return;
        }
        // Ett no-reply-relä på bolagets egen domän är vårt formulär, ingen säljare.
        if (function_exists('flow_internal_domains') && in_array($dom, flow_internal_domains(), true)) {
            return;
        }
        if (preg_match('/(^|\.)(hq-demo|branch-demo)\.se$/', $dom) === 1) {
            return;
        }
        $rows = flow_lead_seller_rows();
        $rows[] = ['domain' => $dom, 'added' => date('Y-m-d')];
        flow_inkorg_locked('settings.json', function (?array $d) use ($rows) {
            $d = $d ?? [];
            $d['lead_sellers'] = flow_lead_seller_normalize_rows($rows);
            return [true, $d];
        });
    };
    if (function_exists('flow_inkorg_case_decides') && flow_inkorg_case_decides()) {
        if (!empty($GLOBALS['_FLOW_INKORG_REPROCESS'])) {
            return;
        }
        $case = (array) ($labels['case_class'] ?? []);
        if (empty($case['is_lead_seller']) || (float) (($case['confidence']['is_lead_seller'] ?? 0)) < 0.8) {
            return;
        }
        $remember(flow_lead_email_domain($sender));
        return;
    }
    $kopt = (string) ($labels['lead'] ?? '') === 'kopt' || !empty($labels['lead_sender']);
    if (!$kopt) {
        return;
    }
    $dom = flow_lead_email_domain($sender);
    $otherField = false;
    foreach (flow_lead_labeled_emails($msg) as $email) {
        $fieldDom = flow_lead_email_domain($email);
        if ($fieldDom !== '' && !flow_auto_domain_aligned($fieldDom, $dom)) {
            $otherField = true;
            break;
        }
    }
    if (!$otherField) {
        return;
    }
    $remember($dom);
}

/** Avsändaren är en känd leadsäljare eller klassad som köpt lead. */
function flow_lead_sender_is_seller(array $msg): bool
{
    $from = flow_lead_sender_address($msg);
    $platform = flow_lead_platform_lead_only($from);
    if ($platform !== '' && in_array($platform, flow_lead_own_platforms(), true)) {
        return false;
    }
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg) : [];
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'is_lead_seller')) {
        return !empty($case['is_lead_seller']);
    }
    if (flow_lead_seller_match($from) !== '') {
        return true;
    }
    $labels = (array) ($msg['labels'] ?? []);
    if ((string) ($labels['lead'] ?? '') === 'kopt' || !empty($labels['lead_sender'])) {
        return true;
    }
    $platform = flow_lead_platform_lead_only($from);
    return $platform !== '' && !in_array($platform, flow_lead_own_platforms(), true);
}

/**
 * Adresser i fält som heter E-post, Mejl eller E-mail. Inte fria adresser i texten.
 *
 * @return list<string>
 */
function flow_lead_labeled_emails(array $msg): array
{
    $body = flow_lead_customer_plain((string) ($msg['body'] ?? ''));
    if (preg_match_all('/^\s*(?:kundens\s+)?\**\s*(?:e-?post(?:adress)?|e-?mail|mejl|mail)\s*\**\s*[:\-–]?\s*\**\s*([^\n]+)/imu', $body, $all) < 1) {
        return [];
    }
    $out = [];
    foreach ($all[1] as $raw) {
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $raw, $m) !== 1) {
            continue;
        }
        $email = mb_strtolower($m[0]);
        if (!in_array($email, $out, true)) {
            $out[] = $email;
        }
    }
    return $out;
}

/** Avsändaren som avgör säljare: kuvertet när ett formulär bytt From mot kunden (flow_form_sender_apply). */
function flow_lead_sender_address(array $msg): string
{
    return function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
}

/** Kuvertet är bolagets eget formulär: egen plattform (Weply, Wix, kalkyl) eller no-reply på bolagets domän. */
function flow_lead_envelope_own(array $msg): bool
{
    $addr = flow_lead_sender_address($msg);
    $platform = flow_lead_platform_lead_only($addr);
    if ($platform !== '' && in_array($platform, flow_lead_own_platforms(), true)) {
        return true;
    }
    return function_exists('flow_lead_source_id') && flow_lead_source_id($addr) !== ''
        && function_exists('flow_internal_domains') && in_array(flow_lead_email_domain($addr), flow_internal_domains(), true);
}

/** @return list<string> */
function flow_lead_header_domains(array $msg): array
{
    // Eget formulär (Weply, bolagets no-reply): From är kunden ur texten (flow_form_sender_apply), bara kuvertet räknas.
    // Köpt plattform, transport (Drip …) och okänt relä: From kan vara säljarens adress ur texten och spärras som på main.
    $sender = flow_lead_sender_address($msg);
    $blobs = [$sender, (string) ($msg['cc'] ?? '')];
    if (!flow_lead_envelope_own($msg)) {
        $blobs[] = (string) ($msg['from'] ?? '');
    }
    $headers = (array) ($msg['headers'] ?? []);
    foreach ($headers as $name => $value) {
        if (!is_string($name) || !preg_match('/^(from|reply-to|cc)$/i', $name)) {
            continue;
        }
        $blobs[] = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;
    }
    $reply = trim((string) ($msg['reply_to'] ?? ''));
    if ($reply !== '') {
        $blobs[] = $reply;
    }
    $out = [];
    foreach ($blobs as $blob) {
        if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $blob, $m) < 1) {
            continue;
        }
        foreach ($m[0] as $email) {
            $dom = flow_lead_email_domain((string) $email);
            if ($dom !== '') {
                $out[$dom] = true;
            }
        }
    }
    return array_keys($out);
}

/** Köpt lead: känd säljare, leadsäljarlistan, eller klassning lead=kopt. Egna formulär är inte köpta. */
function flow_lead_purchased(array $msg): bool
{
    // Eget formulär (Weply, Wix, kalkyl, bolagets no-reply) är aldrig köpt, även när Grok kallar det leadförmedlare.
    if (flow_lead_envelope_own($msg)) {
        return false;
    }
    // Som på main: From efter kuvertbytet. Ett kuvertbytt plattformslead utan lead=kopt är inte köpt.
    $from = (string) ($msg['from'] ?? '');
    $platform = flow_lead_platform_lead_only($from);
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg) : [];
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'is_lead_seller')) {
        return !empty($case['is_lead_seller']);
    }
    if ($platform !== '' || flow_lead_seller_match($from) !== '') {
        return true;
    }
    $leadLabel = (string) (((array) ($msg['labels'] ?? []))['lead'] ?? '');
    return $leadLabel === 'kopt';
}

function flow_lead_domain_blocked(string $domain, array $blocked): bool
{
    foreach ($blocked as $one) {
        if (flow_auto_domain_aligned($domain, (string) $one)) {
            return true;
        }
    }
    return false;
}

/**
 * Kundens e-post i leadtexten. Adresser på säljarens domän eller i From/Reply-To/Cc hoppas över.
 *
 * @return array{email:string,why:string}
 */
function flow_lead_purchased_customer_email(array $msg): array
{
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg) : [];
    if ($case !== [] && !empty($case['is_lead_seller']) && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'is_lead_seller')) {
        $email = trim((string) ($case['customer_email'] ?? ''));
        $caseOk = $email !== '' && flow_inkorg_case_confident($case, 'customer_email');
        if ($caseOk && flow_lead_seller_match($email) === '' && flow_auto_quote_seller_guard($msg, $email) === ''
            && !(function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($email))) {
            return ['email' => $email, 'why' => ''];
        }
    }
    if (function_exists('flow_lead_kund_line')) {
        $kund = flow_lead_kund_line(flow_lead_customer_plain((string) ($msg['body'] ?? '')));
        $kundEmail = (string) ($kund['email'] ?? '');
        if ($kundEmail !== '' && flow_lead_seller_match($kundEmail) === '' && flow_auto_quote_seller_guard($msg, $kundEmail) === ''
            && !(function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($kundEmail))) {
            return ['email' => $kundEmail, 'why' => ''];
        }
    }
    $blocked = array_values(array_unique(array_merge(flow_lead_seller_domains(), flow_lead_header_domains($msg))));
    $body = flow_lead_customer_plain((string) ($msg['body'] ?? ''));
    if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $body, $all) < 1) {
        return ['email' => '', 'why' => 'hittar ingen kundadress i leadtexten'];
    }
    $sawSeller = false;
    $service = '';
    foreach ($all[0] as $cand) {
        $cand = mb_strtolower((string) $cand);
        $dom = flow_lead_email_domain($cand);
        if ($dom === '' || flow_inkorg_own_address($cand)) {
            continue;
        }
        if (flow_lead_platform($cand) !== '' || flow_auto_service_recipient($cand)) {
            $service = $cand;
            continue;
        }
        if (flow_lead_domain_blocked($dom, $blocked)) {
            $sawSeller = true;
            continue;
        }
        return ['email' => $cand, 'why' => ''];
    }
    if ($sawSeller) {
        return ['email' => '', 'why' => 'kundadressen har samma domän som säljaren'];
    }
    if ($service !== '') {
        return ['email' => '', 'why' => 'mottagaren ' . $service . ' är en formulär- eller no-reply-adress, inte kunden'];
    }
    return ['email' => '', 'why' => 'hittar ingen kundadress i leadtexten'];
}

/** Sista spärren i offertutskicket. Tom sträng = mottagaren får användas. */
function flow_auto_quote_seller_guard(array $msg, string $rcpt): string
{
    $dom = flow_lead_email_domain($rcpt);
    if ($dom === '') {
        return '';
    }
    if (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($rcpt)) {
        if (flow_lead_seller_match($rcpt) !== '') {
            return 'mottagaren är en leadsäljare';
        }
        return 'mottagaren är en leadkälla';
    }
    if (flow_lead_seller_match($rcpt) !== '') {
        return 'mottagaren är en leadsäljare';
    }
    if (!flow_lead_purchased($msg)) {
        return '';
    }
    // Bara ett riktigt Omtago-lead får kundens egen privatpost som avsändare.
    // Ett köpt Graph-lead med samma gmail i From och som mottagare stannar i hold.
    $labels = (array) ($msg['labels'] ?? []);
    $omtago = (string) ($msg['source'] ?? '') === 'omtago'
        || (string) ($labels['source'] ?? '') === 'omtago'
        || (string) ($msg['lead_source'] ?? '') === 'omtago';
    if ($omtago) {
        $fromAddr = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        if ($fromAddr !== '' && $fromAddr === mb_strtolower(trim($rcpt)) && flow_lead_personal_domain($dom)) {
            return '';
        }
    }
    foreach (flow_lead_header_domains($msg) as $headerDom) {
        if (flow_auto_domain_aligned($dom, $headerDom)) {
            return 'mottagaren har samma domän som leadsäljaren';
        }
    }
    return '';
}

function flow_lead_mask_email(string $email): string
{
    $email = mb_strtolower(trim($email));
    $dom = flow_lead_email_domain($email);
    if ($dom === '' || !str_contains($email, '@')) {
        return '';
    }
    $local = (string) strstr($email, '@', true);
    $first = $local === '' ? '' : mb_substr($local, 0, 1);
    return $first . '***@' . $dom;
}

/** @param list<string> $emails @return list<string> */
function flow_lead_mask_list(array $emails): array
{
    $out = [];
    foreach ($emails as $email) {
        $masked = flow_lead_mask_email((string) $email);
        if ($masked !== '' && !in_array($masked, $out, true)) {
            $out[] = $masked;
        }
    }
    return $out;
}

/**
 * Till eller kopia som de ligger i mejlet: fältet och rubriken med samma namn.
 *
 * @return list<string>
 */
function flow_lead_message_recipients(array $msg, string $which): array
{
    $which = strtolower($which) === 'cc' ? 'cc' : 'to';
    $blobs = [(string) ($msg[$which] ?? '')];
    foreach ((array) ($msg['headers'] ?? []) as $name => $value) {
        if (!is_string($name) || strcasecmp($name, $which) !== 0) {
            continue;
        }
        $blobs[] = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;
    }
    $out = [];
    foreach ($blobs as $blob) {
        foreach (flow_auto_emails_in($blob) as $addr) {
            if (!in_array($addr, $out, true)) {
                $out[] = $addr;
            }
        }
    }
    return $out;
}

function flow_lead_quote_outbound(array $msg): bool
{
    if (!str_starts_with((string) ($msg['source'] ?? ''), 'outbound-')) {
        return false;
    }
    $reason = mb_strtolower((string) (((array) ($msg['labels'] ?? []))['reason'] ?? ''));
    $subject = (string) ($msg['subject'] ?? '');
    return str_contains($reason, 'offert') || preg_match('/offert|solceller med batteri/iu', $subject) === 1;
}

/**
 * inbox.leadseller_sends_audit. Bara läsning. Inga fullständiga adresser eller namn.
 *
 * @return array{ok:bool,rows:list<array<string,mixed>>}
 */
function flow_lead_seller_sends_audit(): array
{
    $byThread = [];
    foreach (flow_inkorg_messages() as $m) {
        if (!is_array($m)) {
            continue;
        }
        $tid = (string) ($m['thread_id'] ?? '');
        if ($tid === '') {
            continue;
        }
        $byThread[$tid][] = $m;
    }
    $rows = [];
    foreach ($byThread as $tid => $msgs) {
        $inbound = null;
        foreach ($msgs as $m) {
            if (flow_lead_quote_outbound($m)) {
                continue;
            }
            if (str_starts_with((string) ($m['source'] ?? ''), 'outbound-')) {
                continue;
            }
            $inbound = $m;
            break;
        }
        foreach ($msgs as $m) {
            if (!flow_lead_quote_outbound($m)) {
                continue;
            }
            $tos = [];
            foreach (flow_auto_emails_in((string) ($m['to'] ?? '') . ' ' . (string) ($m['cc'] ?? '')) as $addr) {
                $tos[] = $addr;
            }
            $headers = (array) ($m['headers'] ?? []);
            foreach ($headers as $name => $value) {
                if (!is_string($name) || !preg_match('/^cc$/i', $name)) {
                    continue;
                }
                foreach (flow_auto_emails_in(is_array($value) ? implode(' ', $value) : (string) $value) as $addr) {
                    $tos[] = $addr;
                }
            }
            $hitDom = '';
            $seller = is_array($inbound) ? flow_lead_email_domain((string) ($inbound['from'] ?? '')) : '';
            foreach ($tos as $addr) {
                $dom = flow_lead_email_domain($addr);
                $onList = flow_lead_seller_match($addr) !== '';
                $sameSender = $seller !== '' && $dom !== '' && flow_auto_domain_aligned($dom, $seller);
                if ($onList || $sameSender) {
                    $hitDom = $dom;
                    break;
                }
            }
            if ($hitDom === '') {
                continue;
            }
            $leadText = flow_auto_quote_lead_text(['messages' => $msgs]);
            $source = is_array($leadText) ? $leadText : (is_array($inbound) ? $inbound : []);
            $found = $source !== [] ? flow_lead_purchased_customer_email($source) : ['email' => '', 'why' => ''];
            $customer = (string) ($found['email'] ?? '');
            $rows[] = [
                'thread_id' => $tid,
                'date' => (string) ($m['received_at'] ?? $m['date'] ?? ''),
                'template' => (string) ($m['subject'] ?? ''),
                'recipient_domain' => $hitDom,
                'seller' => $seller,
                'to' => flow_lead_mask_list(flow_lead_message_recipients($m, 'to')),
                'cc' => flow_lead_mask_list(flow_lead_message_recipients($m, 'cc')),
                'customer_email' => flow_lead_mask_email($customer),
                'customer_present' => $customer !== '',
            ];
        }
    }
    return ['ok' => true, 'rows' => $rows];
}

/** Bara kundupplösning och rensning. Används aldrig av lead-detektion eller offert. */
function flow_lead_store_domains(): array
{
    return ['stores-emails.com'];
}

/** Tom sträng = inte en butiksavisering. Annars domänen som används vid kundupplösning. */
function flow_lead_store_sender(string $from): string
{
    $email = mb_strtolower(trim($from));
    $dom = mb_strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    foreach (flow_lead_store_domains() as $p) {
        if ($dom === $p || str_ends_with($dom, '.' . $p)) {
            return $p;
        }
    }
    $local = (string) strstr($email, '@', true);
    if (($dom === 'wix.com' || str_ends_with($dom, '.wix.com'))
        && (str_contains($dom, 'store') || preg_match('/store|order|shop/', $local) === 1)) {
        return 'wix.com';
    }
    return '';
}

function flow_lead_is_store_mail(array $msg): bool
{
    return flow_lead_store_sender((string) ($msg['from'] ?? '')) !== '';
}

function flow_auto_domain_aligned(string $domain, string $platform): bool
{
    $domain = mb_strtolower(trim($domain, " \t.<>"));
    $platform = mb_strtolower(trim($platform, " \t."));
    if ($domain === '' || $platform === '' || str_contains($domain, ' ')) {
        return false;
    }
    return $domain === $platform || str_ends_with($domain, '.' . $platform);
}

/** @return list<string> */
function flow_auto_auth_result_lines(array $msg): array
{
    $headers = (array) ($msg['headers'] ?? []);
    $lines = [];
    foreach ($headers as $k => $v) {
        if (strcasecmp((string) $k, 'Authentication-Results') !== 0) {
            continue;
        }
        $parts = is_array($v) ? $v : (preg_split("/\r?\n/", (string) $v) ?: []);
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                $lines[] = $part;
            }
        }
    }
    return $lines;
}

/**
 * Leadplattform får bara bli automatiskt utskick när mottagande server sagt
 * dmarc=pass, eller spf=pass och dkim=pass mot plattformens domän.
 * dmarc=fail i någon Authentication-Results-rad vinner över ett påstått pass.
 * Finns en rad från Outlook används bara sådana rader för pass.
 */
function flow_auto_platform_authenticated(array $msg, string $platform): bool
{
    return flow_auto_platform_auth_why($msg, $platform) === '';
}

function flow_auto_platform_auth_why(array $msg, string $platform): string
{
    $platform = mb_strtolower(trim($platform));
    if ($platform === '') {
        return '';
    }
    $lines = flow_auto_auth_result_lines($msg);
    if ($lines === []) {
        return 'leadplattformen ' . $platform . ' saknar godkänd autentisering (DMARC eller SPF och DKIM)';
    }
    foreach ($lines as $line) {
        if (preg_match('/\bdmarc\s*=\s*fail\b/i', $line)) {
            return 'leadplattformen ' . $platform . ' saknar godkänd autentisering (DMARC eller SPF och DKIM)';
        }
    }
    $trusted = array_values(array_filter($lines, static fn(string $line): bool => preg_match('/(?:protection\.outlook\.com|prod\.outlook\.com|outlook\.com)/i', $line) === 1));
    $use = $trusted !== [] ? $trusted : $lines;
    $dmarc = false;
    $spf = false;
    $dkim = false;
    $spfFail = false;
    $dkimFail = false;
    foreach ($use as $line) {
        if (preg_match('/\bdmarc\s*=\s*pass\b/i', $line)) {
            $fromDom = '';
            if (preg_match('/\bheader\.from\s*=\s*<?(?:[A-Z0-9._%+\-]+@)?([A-Z0-9.-]+)>?/i', $line, $m)) {
                $fromDom = mb_strtolower($m[1]);
            }
            if ($fromDom === '' || flow_auto_domain_aligned($fromDom, $platform)) {
                $dmarc = true;
            }
        }
        if (preg_match('/\bspf\s*=\s*fail\b/i', $line)) {
            $spfFail = true;
        }
        if (preg_match('/\bspf\s*=\s*pass\b/i', $line) && preg_match('/\bsmtp\.mailfrom\s*=\s*<?(?:[A-Z0-9._%+\-]+@)?([A-Z0-9.-]+)>?/i', $line, $m)) {
            if (flow_auto_domain_aligned(mb_strtolower($m[1]), $platform)) {
                $spf = true;
            }
        }
        if (preg_match('/\bdkim\s*=\s*fail\b/i', $line)) {
            $dkimFail = true;
        }
        if (preg_match('/\bdkim\s*=\s*pass\b/i', $line) && preg_match('/\bheader\.d\s*=\s*([A-Z0-9.-]+)/i', $line, $m)) {
            if (flow_auto_domain_aligned(mb_strtolower($m[1]), $platform)) {
                $dkim = true;
            }
        }
    }
    if ($dmarc || (!$spfFail && !$dkimFail && $spf && $dkim)) {
        return '';
    }
    return 'leadplattformen ' . $platform . ' saknar godkänd autentisering (DMARC eller SPF och DKIM)';
}
