<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, leadens kunduppgifter: tolkning, dubbletter, bindning till påminnelse och val av produkt.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Plockar kundens namn, e-post, telefon och adress ur leadens text. Mäter antal och tid (spans=lead_customer:ms/n).
 *
 * Minne per intagsvarv (akut klass_drain): bara medan flow_auto_on_message har öppnat $GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO']
 * (en array, stängs i finally). Svepen över alla trådar tolkade samma mejl 3–6 gånger per meddelande (bänken).
 * Nyckel: tenant och hash av hela meddelandet (id, received_at, text och övriga fält), så ett ändrat mejl får egen nyckel.
 * Postnummerfyllningen kan slå upp ort mot Lantmäteriet och bero på uppslagsbudget: ett svar där ett uppslag nekades
 * (tidsbudget, tak) sparas aldrig, så det prövas om som förut. Flaggan _FLOW_LM_TIME_LOW_HIT är klibbig under requesten:
 * bara ett svar som själv fick den satt (falsk före, sann efter) eller lade till ett nekat uppslag undantas, inte senare svar.
 * Antagande: inställningar och leadsäljarlistan ändras inte under ett intag (flow_lead_seller_learn_from_labels körs bara
 * i klassningen, före intaget). Flyttas inlärningen in i intaget blir minnet inaktuellt för andra mejl från samma domän.
 */
function flow_lead_customer(array $msg): array
{
    $memo = $GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO'] ?? null;
    $key = null;
    if (is_array($memo)) {
        try {
            $key = (function_exists('flow_tenant_param') ? flow_tenant_param() : 0) . '|' . md5(serialize($msg));
        } catch (\Throwable) {
            $key = null; // kan inte serialiseras: kör utan minne
        }
        if ($key !== null && isset($memo[$key])) {
            $GLOBALS['_FLOW_LEAD_CUSTOMER_HITS'] = (int) ($GLOBALS['_FLOW_LEAD_CUSTOMER_HITS'] ?? 0) + 1;

            return $memo[$key];
        }
    }
    $t0 = microtime(true);
    $lmHitBefore = !empty($GLOBALS['_FLOW_LM_TIME_LOW_HIT']);
    if (isset($GLOBALS['FLOW_LEAD_CUSTOMER_WATCH']) && is_callable($GLOBALS['FLOW_LEAD_CUSTOMER_WATCH'])) {
        ($GLOBALS['FLOW_LEAD_CUSTOMER_WATCH'])();
    }
    $deniedBefore = count((array) ($GLOBALS['_FLOW_LEAD_LM_DENIED'] ?? []));
    try {
        $res = flow_lead_customer_parse($msg);
        if ($key !== null && ($lmHitBefore || empty($GLOBALS['_FLOW_LM_TIME_LOW_HIT']))
            && count((array) ($GLOBALS['_FLOW_LEAD_LM_DENIED'] ?? [])) === $deniedBefore
            && count($GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO']) < 5000) {
            $GLOBALS['_FLOW_LEAD_CUSTOMER_MEMO'][$key] = $res;
        }

        return $res;
    } finally {
        if (function_exists('flow_timing_count')) {
            flow_timing_add('lead_customer', microtime(true) - $t0);
            flow_timing_count('lead_customer');
        }
    }
}

function flow_lead_customer_parse(array $msg): array
{
    $rawBody = (string) ($msg['body'] ?? '');
    $body = flow_lead_customer_plain($rawBody);
    $extra = flow_lead_msg_text($msg);
    if ($extra !== '' && !str_contains($body, $extra)) {
        $body .= "\n" . $extra;
    }
    $body = flow_lead_drop_partner_footer($body);
    $field = function (array $labels) use ($body): string {
        $alt = implode('|', $labels);
        $lineRe = '/^\s*(?:kundens\s+)?\**\s*(?:' . $alt . ')\s*\**\s*[:：\-–]?\s*\**[ ]*(.*)$/imu';
        if (preg_match_all($lineRe, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($matches as $m) {
                $v = trim((string) $m[1][0], " *\t");
                // \s* efter etiketten går över radbrytningen: börjar «värdet» med nästa etikett är fältet tomt.
                if (preg_match('/^(?:' . flow_lead_form_cut_labels() . ')\s*[:：]/iu', $v) === 1) {
                    continue;
                }
                if ($v === '') {
                    $tail = substr($body, (int) $m[0][1]);
                    if (preg_match('/^\s*(?:kundens\s+)?\**\s*(?:' . $alt . ')\s*\**\s*[:：\-–]?\s*\n\s*([^\n]+)/iu', $tail, $m2)) {
                        $v = trim((string) $m2[1], " *\t");
                    }
                }
                $v = flow_lead_form_value($v);
                if ($v !== '') {
                    return $v;
                }
            }
        }
        // «och ort:» är resten av etiketten «Adress och ort», inte ett ortfält.
        $inline = '/(?<![\p{L}\p{N}])(?<!och )(?<!eller )(?<!and )(?:' . $alt . ')\s*[:：]\s*([^\n]{1,180})/iu';
        if (preg_match_all($inline, $body, $found)) {
            foreach ($found[1] as $raw) {
                if (preg_match('/^(?:' . flow_lead_form_cut_labels() . ')\s*[:：]/iu', trim((string) $raw)) === 1) {
                    continue; // \s* efter kolonet gick över radbrytningen till nästa etikett
                }
                $v = flow_lead_form_value((string) $raw);
                if ($v !== '') {
                    return $v;
                }
            }
        }
        return '';
    };
    $platformFrom = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    $platform = flow_lead_platform($platformFrom);
    if ($platform === '' && flow_lead_seller_match((string) ($msg['from'] ?? '')) !== '') {
        $platform = flow_lead_seller_match((string) ($msg['from'] ?? ''));
    }
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg) : [];
    if ($platform === '' && $case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'is_lead_seller') && !empty($case['is_lead_seller'])) {
        $platform = flow_lead_email_domain((string) ($msg['from'] ?? ''));
    }
    if ($platform === '' && flow_lead_partner_address((string) ($msg['from'] ?? ''))) {
        $platform = flow_lead_email_domain((string) ($msg['from'] ?? ''));
    }
    $email = '';
    $emailFrom = '';
    // «x [at] example.test» och «x(at)example.test» är e-post.
    $e = preg_replace('/\s*[\[(]\s*at\s*[\])]\s*/i', '@', $field(['e-?post(?:adress)?', 'e-?mail', 'mail'])) ?? '';
    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $e, $m)) {
        $email = mb_strtolower($m[0]);
        $emailFrom = 'field';
    }
    if ($email !== '' && (flow_lead_partner_address($email) || flow_lead_seller_match($email) !== '' || flow_lead_platform($email) !== '' || flow_inkorg_own_address($email))) {
        $email = '';
        $emailFrom = '';
    }
    $kundLine = function_exists('flow_lead_kund_line') ? flow_lead_kund_line($body) : ['name' => '', 'email' => '', 'phone' => ''];
    if ($email === '' && (string) ($kundLine['email'] ?? '') !== ''
        && !flow_lead_partner_address((string) $kundLine['email'])
        && flow_lead_seller_match((string) $kundLine['email']) === ''
        && !(function_exists('flow_lead_source_blocked') && flow_lead_source_blocked((string) $kundLine['email']))) {
        $email = (string) $kundLine['email'];
        $emailFrom = 'field';
    }
    if ($email === '' && preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $body, $all)) {
        foreach ($all[0] as $cand) {
            $cand = mb_strtolower($cand);
            if (!flow_inkorg_own_address($cand) && !flow_lead_partner_address($cand) && flow_lead_platform($cand) === '' && flow_lead_seller_match($cand) === '' && !preg_match('/@(hq-demo|branch-demo)\.se$/', $cand)) {
                $email = $cand;
                $emailFrom = 'body';
                break;
            }
        }
    }
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'customer_email')) {
        $fromCase = mb_strtolower(trim((string) ($case['customer_email'] ?? '')));
        if ($fromCase !== '' && flow_lead_seller_match($fromCase) === '' && !flow_lead_partner_address($fromCase) && !flow_inkorg_own_address($fromCase)) {
            $email = $fromCase;
            $emailFrom = 'field';
        }
    }
    $name = '';
    foreach (flow_lead_name_candidates($body) as $cand) {
        if (flow_auto_company_name($cand) || flow_auto_unresolved_name($cand)) {
            continue;
        }
        $name = $cand;
        break;
    }
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'customer_name')) {
        $fromCaseName = trim((string) ($case['customer_name'] ?? ''));
        if ($fromCaseName !== '' && !flow_auto_company_name($fromCaseName) && !flow_auto_unresolved_name($fromCaseName)) {
            $name = $fromCaseName;
        }
    }
    if ($name === '') {
        $fn = $field(['förnamn', 'first ?name']);
        $ln = $field(['efternamn', 'last ?name']);
        $name = trim($fn . ' ' . $ln);
    }
    if ($name === '' && preg_match('/^(.+?)\s+vill\s+(?:prata|ha|komma)/iu', (string) ($msg['subject'] ?? ''), $m)) {
        $name = trim($m[1]);
    }
    $phone = $field(['telefon(?:nummer|\s*nr)?', 'mobiltelefon', 'mobil(?:nummer|nr)?', 'tel(?:\.?\s*nr)?', 'phone']);
    $phone = function_exists('flow_phone_swedish_span') ? flow_phone_swedish_span($phone) : (preg_match('/\+?[0-9][0-9 \-]{6,}[0-9]/', $phone, $m) ? trim($m[0]) : '');
    $addr = $field(['adress och ort', 'ort och adress', 'ort ?\/ ?adress', 'adress ?\/ ?ort', 'fastighetsadress', 'gatuadress', 'postadress', 'besöksadress', 'besoksadress', 'adress', 'address', 'street', 'gata']);
    if (flow_lead_address_reject($addr)) {
        $addr = '';
    }
    if ($addr !== '') {
        $addr = flow_lead_address_with_following($body, $addr);
    }
    if ($addr === '') {
        $addr = flow_lead_street_near_postal($body);
    }
    $zip = $field(['postnummer', 'postnr', 'postal code', 'zip code', 'zip']);
    $ort = $addr !== '' && preg_match('/^\s*\**\s*(?:ort ?\/ ?adress|adress ?\/ ?ort)/imu', $body) ? '' : $field(['ort(?! ?\/)', 'postort', 'stad', 'city', 'kommun']);
    if ($ort === '' || flow_lead_address_reject($ort)) {
        $ort = flow_lead_subject_ort((string) ($msg['subject'] ?? ''));
    }
    if ($ort === '' && $zip !== '' && function_exists('flow_name_address_postal_city')) {
        $ort = flow_name_address_postal_city($zip);
    }
    $zipDigits = preg_replace('/\D+/', '', $zip) ?? '';
    $addrDigits = preg_replace('/\D+/', '', $addr) ?? '';
    $addZip = ($zip !== '' && ($zipDigits === '' || !str_contains($addrDigits, $zipDigits))) ? $zip : '';
    $addOrt = ($ort !== '' && mb_stripos($addr, $ort) === false) ? $ort : '';
    $tail = trim($addZip . ' ' . $addOrt);
    $full = trim($addr . ($tail !== '' ? ', ' . $tail : ''), ' ,');
    if (function_exists('flow_address_strip_leading_filler')) {
        $full = flow_address_strip_leading_filler($full);
    }
    $subjectAddr = flow_lead_subject_address((string) ($msg['subject'] ?? ''));
    if (flow_lead_is_hemsol($msg, $platform) && ($full === '' || flow_lead_is_hemsol_office($full))) {
        $full = $subjectAddr;
    } elseif (flow_lead_is_hemsol_office($full) && $subjectAddr !== '') {
        $full = $subjectAddr;
    }
    if (function_exists('flow_lead_classify_apply_postal')) {
        $full = flow_lead_classify_apply_postal($full, $msg);
    } else {
        $full = flow_lead_address_fill_postal($full);
    }
    if (function_exists('flow_address_repair_number')) {
        $full = flow_address_repair_number($full);
    }
    $fromEmail = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    if (
        $platform === ''
        && flow_lead_notify_local($fromEmail)
        && $email !== ''
        && $emailFrom !== ''
        && $emailFrom !== 'from'
        && !flow_lead_partner_address($email)
    ) {
        $platform = flow_lead_email_domain($fromEmail);
    }
    $fieldDom = flow_lead_email_domain($email);
    $keepField = $emailFrom === 'field' && $fieldDom !== ''
        && !flow_auto_domain_aligned($fieldDom, flow_lead_email_domain($fromEmail))
        && flow_lead_seller_match($email) === ''
        && flow_lead_sender_is_seller($msg);
    if ($platform === '' && $keepField) {
        // Köpt lead: E-post/Mejl i texten, på en annan domän än avsändaren. From byter inte mottagare.
        $platform = flow_lead_email_domain($fromEmail);
    } elseif ($platform === '') {
        // Vanligt mejl: kunden är avsändaren. En adress i brödtexten byter inte mottagare.
        $caseEmail = $case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'customer_email') && $email !== '';
        $caseName = $case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'customer_name') && $name !== '';
        if (!$caseEmail) {
            if ($fromEmail !== '' && filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                $email = $fromEmail;
                $emailFrom = 'from';
            } else {
                $email = '';
                $emailFrom = '';
            }
        }
        if (!$caseName) {
            $name = flow_customer_ordinary_name($msg, $name);
        }
    }
    if ($platform !== '' && $name === '' && (string) ($kundLine['name'] ?? '') !== '') {
        $name = (string) $kundLine['name'];
    }
    if ($platform !== '' && $phone === '' && (string) ($kundLine['phone'] ?? '') !== '') {
        $phone = (string) $kundLine['phone'];
    }
    // Eget formulär (Weply) utan «Telefon:»: kundens mobil står ensam på en rad.
    // Inte köpta leads: första 07x kan vara säljarens. Bolagets egna nummer räknas aldrig.
    if ($platform !== '' && $phone === '' && function_exists('flow_inkorg_find_mobile') && flow_lead_envelope_own($msg)) {
        $phone = flow_inkorg_find_mobile($body);
        if ($phone !== '' && function_exists('flow_kontakt_own_phones') && in_array($phone, flow_kontakt_own_phones(), true)) {
            $phone = '';
        }
    }
    if ($full !== '' && function_exists('flow_name_address_split_trailing_name')) {
        $addrSplit = flow_name_address_split_trailing_name($full);
        if ($addrSplit['name'] !== '' && ($name === '' || strcasecmp($name, $addrSplit['name']) === 0)) {
            $name = $addrSplit['name'];
            $full = $addrSplit['rest'];
        }
    }
    if ($name === '') {
        $fromSubject = flow_lead_subject_name((string) ($msg['subject'] ?? ''));
        if ($fromSubject !== '' && !flow_auto_company_name($fromSubject) && !flow_auto_unresolved_name($fromSubject)) {
            $name = $fromSubject;
        }
    }
    if ($email !== '' && flow_lead_bought_partner($email)) {
        $email = '';
        $emailFrom = '';
    }
    return ['name' => $name, 'email' => $email, 'phone' => $phone, 'address' => $full, 'platform' => $platform, 'email_from' => $emailFrom];
}

/** Produkt för ett lead: offer (laddbox/batteri/sol) ur Groks etiketter eller ärendets taggar. */
/**
 * Grok-fältet product när det är en enda produkt.
 * Bara batteri får inte bli sol för att ämnet eller HemSol nämner solceller.
 */
function flow_lead_grok_product_exclusive(array $labels): string
{
    $product = mb_strtolower(trim((string) ($labels['product'] ?? '')));
    if ($product === '' || $product === 'sol+batteri') {
        return '';
    }
    $parts = [];
    foreach (preg_split('/\s*,\s*/u', $product) ?: [] as $part) {
        $part = trim((string) $part);
        if ($part === 'batteri') {
            $parts[] = 'batteri';
        } elseif ($part === 'elbilsladdare' || $part === 'laddbox') {
            $parts[] = 'laddbox';
        } elseif ($part === 'solceller' || $part === 'sol') {
            $parts[] = 'sol';
        }
    }
    $parts = array_values(array_unique($parts));
    if (count($parts) !== 1) {
        return '';
    }

    return $parts[0];
}

/** Samma kund inom det här fönstret får ingen andra offert och ingen andra påminnelse. */
function flow_lead_duplicate_days(): int
{
    return 30;
}

/**
 * Öppen eller klar påminnelse för samma e-post eller telefon, skapad inom fönstret.
 * Den här trådens egen påminnelse räknas inte.
 *
 * @return array<string, mixed>|null
 */
function flow_lead_recent_customer_reminder(string $email, string $phone, string $exceptTid = ''): ?array
{
    $email = mb_strtolower(trim($email));
    if ($email !== '' && function_exists('flow_inkorg_reminder_email_ok') && !flow_inkorg_reminder_email_ok($email)) {
        $email = '';
    }
    $phoneKey = function_exists('flow_reminder_phone_key') ? flow_reminder_phone_key($phone) : '';
    if ($email === '' && $phoneKey === '') {
        return null;
    }
    if (!function_exists('flow_list_reminders') || !function_exists('flow_store')) {
        return null;
    }
    $cut = time() - (flow_lead_duplicate_days() * 86400);
    $best = null;
    foreach (flow_list_reminders(flow_store(), true) as $row) {
        if (!is_array($row) || (int) ($row['id'] ?? 0) < 1) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($row)) {
            continue;
        }
        $rowTid = trim((string) ($row['thread_id'] ?? ''));
        if ($exceptTid !== '' && $rowTid === $exceptTid) {
            continue;
        }
        $created = strtotime((string) ($row['created_at'] ?? ''));
        if ($created === false || $created < $cut) {
            continue;
        }
        $rowEmail = mb_strtolower(trim((string) ($row['email'] ?? '')));
        $rowPhone = function_exists('flow_reminder_phone_key') ? flow_reminder_phone_key((string) ($row['phone'] ?? '')) : '';
        $byEmail = $email !== '' && $rowEmail !== '' && $rowEmail === $email;
        $byPhone = $phoneKey !== '' && $rowPhone !== '' && $rowPhone === $phoneKey;
        if (!$byEmail && !$byPhone) {
            continue;
        }
        if ($best === null) {
            $best = $row;
            continue;
        }
        $bestOpen = empty($best['completed_at']);
        $rowOpen = empty($row['completed_at']);
        if ($rowOpen && !$bestOpen) {
            $best = $row;
            continue;
        }
        if ($rowOpen === $bestOpen && (int) ($row['id'] ?? 0) > (int) ($best['id'] ?? 0)) {
            $best = $row;
        }
    }

    return $best;
}

/**
 * Ärende pekar på påminnelsen. thread_id sätts när den saknas eller inte är ett levande ärende.
 * En riktig tråd skrivs inte över. En återanvänd påminnelse utan mail-rad får en.
 */
function flow_lead_bind_thread_reminder(string $tid, int $rid, bool $claimThread): void
{
    if ($tid === '' || $rid < 1 || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $store = function_exists('flow_store') ? flow_store() : null;
    $row = null;
    if ($store instanceof FlowStore) {
        $row = function_exists('flow_get_reminder') ? flow_get_reminder($store, $rid) : $store->getReminder($rid);
    }
    $contactId = is_array($row) ? trim((string) ($row['contact_id'] ?? '')) : '';
    if ($contactId !== '' && function_exists('flow_inkorg_lead_contact_apply')) {
        flow_inkorg_lead_contact_apply($tid, $contactId);
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($rid, $contactId): array {
        $t['reminder_id'] = $rid;
        $cur = trim((string) ($t['contact_id'] ?? ''));
        if ($contactId !== '' && $cur === '') {
            $t['contact_id'] = $contactId;
        }
        $t['updated_at'] = date('c');

        return $t;
    });
    if ($contactId !== '' && function_exists('flow_inkorg_lead_contact_list')) {
        flow_inkorg_lead_contact_list($tid, $contactId);
    }
    if (!$store instanceof FlowStore || !is_array($row)) {
        return;
    }
    $current = trim((string) ($row['thread_id'] ?? ''));
    $liveThread = $current !== '' && function_exists('flow_auto_thread_by_id') && is_array(flow_auto_thread_by_id($current));
    if (!$liveThread) {
        if ($claimThread && $current === '' && function_exists('flow_reminder_remember_thread')) {
            flow_reminder_remember_thread($store, $rid, $tid);
        } else {
            try {
                $store->saveReminder($rid, ['thread_id' => $tid]);
            } catch (Throwable $e) {
                unset($e);
            }
        }
    }
    $note = (string) ($row['note'] ?? '');
    // Ny påminnelse i samma steg får ingen mail-rad. En återanvänd utan rad får en.
    if (!$claimThread && !$liveThread && !preg_match('/(^|\n)mail:\s+\S/u', $note)) {
        flow_lead_reminder_append($row, $tid);
    }
}

/**
 * Grok-produkt vinner över offer=sol från HemSol-ämne eller köptext.
 *
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $thread
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function flow_auto_align_grok_offer(array $msg, array $thread): array
{
    $l = (array) ($msg['labels'] ?? []);
    if (!empty($l['needs_review'])) {
        return [$msg, $thread];
    }
    $exclusive = flow_lead_grok_product_exclusive($l);
    if ($exclusive === '' || (string) ($l['offer'] ?? '') === $exclusive) {
        return [$msg, $thread];
    }
    $l['offer'] = $exclusive;
    $msg['labels'] = $l;
    $mid = (string) ($msg['id'] ?? '');
    if ($mid !== '' && function_exists('flow_inkorg_update')) {
        flow_inkorg_update($mid, static function (array $message) use ($exclusive): array {
            $stored = (array) ($message['labels'] ?? []);
            $stored['offer'] = $exclusive;
            $message['labels'] = $stored;

            return $message;
        });
    }
    foreach ((array) ($thread['messages'] ?? []) as $i => $one) {
        if (is_array($one) && (string) ($one['id'] ?? '') === $mid) {
            $thread['messages'][$i]['labels'] = $l;
        }
    }
    if (is_array($thread['first'] ?? null)) {
        $thread['first']['labels'] = $l;
    }

    return [$msg, $thread];
}

function flow_lead_offer(array $labels, array $tags = []): string
{
    $exclusive = flow_lead_grok_product_exclusive($labels);
    if ($exclusive !== '') {
        return $exclusive;
    }
    $o = (string) ($labels['offer'] ?? '');
    if (flow_auto_offer_canonical($o) === 'sol+batteri') {
        return 'sol+batteri';
    }
    if (in_array($o, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
        return $o;
    }
    $txt = mb_strtolower((string) ($labels['product'] ?? '') . ' ' . implode(' ', $tags));
    if (preg_match('/sol/u', $txt)) {
        return 'sol';
    }
    if (preg_match('/batter/u', $txt)) {
        return 'batteri';
    }
    if (preg_match('/elbil|laddbox|laddare/u', $txt)) {
        return 'laddbox';
    }
    return '';
}

/**
 * Påminnelseägare från ansvarstabellen, roll owner. Aldrig den inloggade.
 * Bolag hq/branch eller region stockholm/skane. [person-id, visningsnamn]
 *
 * @return array{0:string,1:string}
 */
function flow_lead_reminder_owner(string $offer, string $companyOrRegion): array
{
    $raw = trim($offer);
    if (!in_array($raw, ['batteri', 'laddbox', 'sol', 'sol+batteri'], true) && function_exists('flow_inkorg_product_token')) {
        $token = flow_inkorg_product_token($raw);
        if (in_array($token, ['batteri', 'laddbox', 'sol'], true)) {
            $raw = $token;
        }
    }
    if (function_exists('flow_lead_owner')) {
        return flow_lead_owner($raw, $companyOrRegion === '' ? 'hq' : $companyOrRegion);
    }
    if (!function_exists('flow_quote_sender_for')) {
        return ['', ''];
    }
    $region = mb_strtolower(trim($companyOrRegion));
    $s = flow_quote_sender_for($raw, $region === '' ? 'stockholm' : $region);
    if ($s['reminder_owner_id'] === '') {
        return ['', ''];
    }

    return [$s['reminder_owner_id'], $s['reminder_owner_name']];
}

function flow_lead_reminder_product_label(string $offer): string
{
    if ($offer === 'sol+batteri' || (function_exists('flow_auto_offer_canonical') && flow_auto_offer_canonical($offer) === 'sol+batteri')) {
        return 'Sol+batteri';
    }

    return ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri'][$offer] ?? '';
}

/** Titeln eller anteckningen är fortfarande den tillfälliga «okänd produkt»-påminnelsen. */
function flow_lead_reminder_is_unknown_product(array $rem): bool
{
    $title = trim((string) ($rem['title'] ?? ''));
    if (preg_match('/okänd produkt\s*$/iu', $title) === 1 || preg_match('/okand produkt\s*$/iu', $title) === 1) {
        return true;
    }
    if (flow_lead_reminder_title_offer($title) !== '') {
        return false;
    }

    return str_contains((string) ($rem['note'] ?? ''), 'klassningen misslyckades');
}

/** Produkt som titeln redan namnger. Tom när titeln är okänd eller saknar produkt. */
function flow_lead_reminder_title_offer(string $title): string
{
    $fold = mb_strtolower(trim($title));
    if ($fold === '' || preg_match('/okänd produkt\s*$/iu', $fold) === 1 || preg_match('/okand produkt\s*$/iu', $fold) === 1) {
        return '';
    }
    if (str_contains($fold, 'sol+batteri') || str_contains($fold, 'solceller med batteri') || preg_match('/(?<![\p{L}\p{N}])sol(?![\p{L}\p{N}])/u', $fold) === 1) {
        return 'sol';
    }
    if (str_contains($fold, 'elbilsladdare') || str_contains($fold, 'laddbox')) {
        return 'laddbox';
    }
    if (str_contains($fold, 'batteri')) {
        return 'batteri';
    }

    return '';
}

function flow_lead_reminder_current_owner(array $rem): string
{
    $assignee = trim((string) ($rem['assignee'] ?? ''));
    if ($assignee !== '') {
        return $assignee;
    }
    if (is_array($rem['assignees'] ?? null)) {
        $first = trim((string) ($rem['assignees'][0] ?? ''));
        if ($first !== '') {
            return $first;
        }
    }
    $person = trim((string) ($rem['person'] ?? ''));
    if ($person !== '') {
        return $person;
    }

    return trim((string) ($rem['who'] ?? ''));
}

function flow_lead_reminder_same_person(string $have, string $wantId, string $wantName): bool
{
    $have = trim($have);
    if ($have === '') {
        return false;
    }
    if ($wantId !== '' && strcasecmp($have, $wantId) === 0) {
        return true;
    }
    if ($wantName !== '' && strcasecmp($have, $wantName) === 0) {
        return true;
    }
    $haveCompact = preg_replace('/\s+/u', '', $have) ?? $have;
    $wantCompact = preg_replace('/\s+/u', '', $wantName) ?? $wantName;

    return $wantCompact !== '' && strcasecmp($haveCompact, $wantCompact) === 0;
}

/**
 * En person har flyttat påminnelsen och flytten gäller fortfarande.
 * Källan är anteckningen eller senaste raden i inkorg_assignee_undo.
 */
function flow_lead_reminder_moved_by_person(array $rem, string $tid = ''): bool
{
    $note = (string) ($rem['note'] ?? '');
    if (preg_match('/flyttad av\s+\p{L}/u', $note) === 1 || preg_match('/ansvarig satt av\s+\p{L}/u', $note) === 1) {
        return true;
    }
    $rid = (int) ($rem['id'] ?? 0);
    $tid = trim($tid);
    if (($rid < 1 && $tid === '') || !function_exists('flow_inkorg_resend_pdo')) {
        return false;
    }
    $pdo = flow_inkorg_resend_pdo();
    if (!$pdo instanceof PDO) {
        return false;
    }
    try {
        $row = InboxRestRepository::assigneeUndoLatest($pdo, $rid, $tid);
    } catch (Throwable) {
        return false;
    }
    if (!is_array($row)) {
        return false;
    }
    $beforeName = trim((string) ($row['reminder_assignee'] ?? ''));
    $beforePerson = trim((string) ($row['reminder_person'] ?? ''));
    if ($beforeName === '' && $beforePerson === '') {
        return false;
    }
    $current = flow_lead_reminder_current_owner($rem);

    return $current !== '' && !flow_lead_reminder_same_person($current, $beforePerson, $beforeName);
}

/**
 * Känd produkt: rätt titel på en «okänd produkt»-påminnelse och rätt ägare.
 * En medveten flytt lämnas, utom när titeln fortfarande är okänd produkt.
 *
 * @param array<string,mixed> $rem
 * @return array<string,mixed>
 */
function flow_lead_reminder_apply_owner(array $rem, string $offer, string $company, string $tid = ''): array
{
    if (!function_exists('flow_auto_offer_is') || !flow_auto_offer_is($offer)) {
        return $rem;
    }
    $id = (int) ($rem['id'] ?? 0);
    if ($id < 1 || !function_exists('flow_update_reminder') || !function_exists('flow_store')) {
        return $rem;
    }
    [$pid, $who] = flow_lead_reminder_owner($offer, $company);
    $unknown = flow_lead_reminder_is_unknown_product($rem);
    $titleOffer = flow_lead_reminder_title_offer((string) ($rem['title'] ?? ''));
    $offerFamily = $offer === 'sol+batteri' ? 'sol' : $offer;
    if (!$unknown && $titleOffer !== '' && $titleOffer !== $offerFamily && $titleOffer !== $offer) {
        return $rem;
    }
    $fields = [];
    if ($unknown) {
        $promoteLabel = flow_lead_reminder_product_label($offer);
        $holdTitle = (string) ($rem['title'] ?? '');
        if ($promoteLabel !== '') {
            $nextTitle = preg_match('/okänd produkt\s*$/iu', $holdTitle) === 1
                ? (preg_replace('/okänd produkt\s*$/iu', $promoteLabel, $holdTitle) ?? ($holdTitle . ' – ' . $promoteLabel))
                : ($holdTitle . ' – ' . $promoteLabel);
            if ($nextTitle !== $holdTitle) {
                $fields['title'] = $nextTitle;
            }
        }
    }
    $moved = !$unknown && flow_lead_reminder_moved_by_person($rem, $tid);
    if ($moved) {
        $current = flow_lead_reminder_current_owner($rem);
        if ($tid !== '' && function_exists('flow_auto_note')) {
            $shown = $current !== '' ? $current : 'nuvarande ägare';
            flow_auto_note($tid, 'Påminnelsen lämnas hos ' . $shown . '. Den är flyttad av en person.');
        }
    } elseif ($who !== '') {
        $current = flow_lead_reminder_current_owner($rem);
        if (!flow_lead_reminder_same_person($current, $pid, $who)) {
            $fields['who'] = $who;
            $fields['assignee'] = $who;
            $office = function_exists('flow_resp_region') && flow_resp_region($company) === 'skane' ? 'branch' : $company;
            if ($office === 'branch' || $office === 'hq') {
                $fields['company'] = $office;
            }
        }
    }
    if ($fields === []) {
        return $rem;
    }
    try {
        $updated = flow_update_reminder(flow_store(), $id, $fields);
        if (is_array($updated)) {
            return $updated;
        }
    } catch (Throwable) {
    }

    return $rem;
}

/**
 * Kontakthinten ur ett leadmeddelande. Enda byggaren: lead_process (intag) och lead.contact_repair använder den.
 *
 * @param array<string,mixed> $msg
 * @param array<string,mixed> $cust flow_lead_customer($msg)
 * @return array<string,mixed>
 */
function flow_lead_intake_hint(array $msg, array $cust, string $tid, string $company): array
{
    $phoneStored = '';
    if ((string) ($cust['phone'] ?? '') !== '') {
        $phoneStored = (string) (flow_reminder_phone_from_text((string) $cust['phone']) ?? '');
        if (preg_match('/^\+467\d{8}$/', $phoneStored) !== 1) {
            $phoneStored = '';
        }
    }
    $emailStored = flow_inkorg_reminder_customer_email($msg);
    if ($emailStored === '') {
        $fallback = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        if ($fallback !== '' && flow_inkorg_reminder_email_ok($fallback)) {
            $emailStored = $fallback;
        }
    }
    $place = flow_inkorg_reminder_place_fields((string) ($cust['address'] ?? ''));
    $contactHint = function_exists('flow_name_address_contact_hint_from_lead')
        ? flow_name_address_contact_hint_from_lead($msg, $cust, $place)
        : [
            'name' => (string) ($cust['name'] ?? ''),
            'address' => (string) ($cust['address'] ?? ''),
            'city' => (string) ($place['ort'] ?? ''),
            'postal_code' => (string) ($place['postal'] ?? ''),
        ];
    $address = trim((string) ($contactHint['address'] ?? ''));
    if ($address === '') {
        $address = (string) ($cust['address'] ?? '');
    }
    if (function_exists('flow_name_address_product_title') && flow_name_address_product_title($address)) {
        $address = '';
    }
    $city = trim((string) ($contactHint['city'] ?? ''));
    if ($city === '') {
        $city = (string) ($place['ort'] ?? '');
    }
    $postal = trim((string) ($contactHint['postal_code'] ?? ''));
    if ($postal === '') {
        $postal = (string) ($place['postal'] ?? '');
    }
    $hint = [
        'name' => trim((string) ($contactHint['name'] ?? '')),
        'email' => $emailStored,
        'phone' => $phoneStored !== '' ? $phoneStored : (string) ($cust['phone'] ?? ''),
        'address' => $address,
        'city' => $city,
        'postal_code' => $postal,
        'company' => function_exists('flow_name_address_company_for_place')
            ? flow_name_address_company_for_place($company, $postal, $city)
            : $company,
        'require_postal' => true,
        'thread_id' => $tid,
    ];

    return function_exists('flow_lead_classify_contact_hint') ? flow_lead_classify_contact_hint($hint, $msg) : $hint;
}
