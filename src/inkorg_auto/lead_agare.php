<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, Ägare av påminnelse och lead, kundregler, Skåne/BRANCH, testmarkering, LLM-text och omkontroll.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kundens inkorgsregler (krok templates, nyckel inkorg_rules): callable som tar en del och ger kundens värde, eller null.
 * Delar: branch_owner_fallback (bara Help Scout-importen), unknown_owner, branch_sol_person, branch_kim_person, sol_pdf_sender_id, answer_system, sol_branch_signature.
 * Kund utan krok: neutralt, inga säljare och ingen Flow-text.
 */
function flow_inkorg_kundregler(string $part, mixed ...$args): mixed
{
    $rules = flow_ext_template('inkorg_rules');

    return is_callable($rules) ? $rules($part, ...$args) : null;
}

/** Person ur kundens regler: [person-id, påminnelse-namn], tomt när kunden saknar den. */
function flow_inkorg_kundregler_person(string $part): array
{
    $p = flow_inkorg_kundregler($part);

    return is_array($p) ? [(string) ($p[0] ?? ''), (string) ($p[1] ?? '')] : ['', ''];
}

/** Filial-reserv per produkt (sol, batteri, laddbox): [person-id, namn]. */
function flow_inkorg_branch_owner_fallback(string $offer): array
{
    $map = flow_inkorg_kundregler('branch_owner_fallback');
    $p = is_array($map) ? ($map[$offer] ?? null) : null;

    return is_array($p) ? [(string) ($p[0] ?? ''), (string) ($p[1] ?? '')] : ['', ''];
}

/**
 * Påminnelseägaren (roll owner) i ansvarsmatrisen för produkt och bolagets region. Ingen reserv: tom cell ger ['', ''].
 * [person-id, påminnelse-namn]
 */
function flow_lead_owner(string $offer, string $company = 'hq'): array
{
    if (!in_array($offer, ['batteri', 'laddbox', 'sol', 'sol+batteri'], true) || !function_exists('flow_user_responsibility_for')) {
        return ['', ''];
    }
    if (function_exists('flow_quote_matrix_key')) {
        $k = flow_quote_matrix_key($offer, $company);
        $product = $k['product'];
        $region = $k['region'];
    } else {
        // Lazy bootstrap: graph_person är inte laddad. Samma regionnycklar som matrisen.
        $product = $offer === 'sol+batteri' ? 'sol' : $offer;
        $co = mb_strtolower(trim($company));
        $region = in_array($co, ['branch', 'skane', 'skåne', 'branch'], true) ? 'branch' : 'hq';
    }
    if ($product === '') {
        return ['', ''];
    }
    $pid = flow_user_responsibility_for($product, $region, 'owner');

    return $pid === '' ? ['', ''] : [$pid, flow_user_responsibility_name($pid)];
}

/** Personen under «Okänd produkt». [person-id, påminnelse-namn] */
function flow_inkorg_unknown_lead_owner(): array
{
    [$defaultId, $defaultName] = flow_inkorg_kundregler_person('unknown_owner');
    $name = $defaultName;
    if (function_exists('flow_inkorg_unknown_product_config')) {
        $config = flow_inkorg_unknown_product_config();
        $parsed = trim((string) ($config['owner'] ?? ''));
        if ($parsed !== '') {
            $name = $parsed;
        } elseif ((string) ($config['why'] ?? '') === 'ansvarig för okänd produkt saknar brevlåda') {
            return ['', ''];
        }
    }
    $staff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
    foreach ($staff as $id => $shown) {
        if (strcasecmp((string) $shown, $name) === 0) {
            return [(string) $id, (string) $shown];
        }
    }
    $compact = preg_replace('/\s+/u', '', $name) ?? $name;
    if (isset($staff[$compact])) {
        return [$compact, (string) $staff[$compact]];
    }
    if ($defaultName !== '' && strcasecmp($name, $defaultName) === 0) {
        return [$defaultId, $defaultName];
    }

    return ['', ''];
}

/** Offertägarens person-id: matrisens quote-roll för produkt och bolagets region. Tomt när cellen är tom. */
function flow_lead_quote_owner_id(string $offer, string $company): string
{
    if ($offer === 'sol+batteri' || flow_auto_offer_canonical($offer) === 'sol+batteri') {
        $offer = 'sol';
    }
    if (!in_array($offer, ['laddbox', 'batteri', 'sol'], true) && function_exists('flow_inkorg_product_token')) {
        $token = flow_inkorg_product_token($offer);
        if (in_array($token, ['laddbox', 'batteri', 'sol'], true)) {
            $offer = $token;
        }
    }
    if (!in_array($offer, ['laddbox', 'batteri', 'sol'], true) || !function_exists('flow_user_responsibility_for')) {
        return '';
    }
    $k = flow_quote_matrix_key($offer, $company);

    return $k['product'] === '' ? '' : flow_user_responsibility_for($k['product'], $k['region'], 'quote');
}

/** Offertägarens namn ur ansvarsmatrisen (roll quote, bolagets region). Tomt när cellen är tom. Ingen reserv. */
function flow_lead_quote_owner_name(string $offer, string $company): string
{
    $pid = flow_lead_quote_owner_id($offer, $company);

    return $pid === '' ? '' : flow_user_responsibility_name($pid);
}

/**
 * Nytt Wix-formulär «FLOW Solceller kalkyl lead».
 * Samma fält som övriga Wix-formulär. Produkten är sol.
 *
 * @param array<string, mixed> $msg
 */
function flow_lead_wix_kalkyl_sol(array $msg): bool
{
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $platform = flow_lead_platform($from);
    if (!in_array($platform, ['wix-forms.com', 'crm.wix.com'], true)) {
        return false;
    }
    $subject = mb_strtolower((string) ($msg['subject'] ?? ''));
    $body = mb_strtolower((string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? ''));
    $form = $subject . "\n" . $body;
    if (!str_contains($form, 'solceller') || !str_contains($form, 'kalkyl')) {
        return false;
    }
    return str_contains($body, 'a site visitor just submitted your form')
        || str_contains($subject, 'kalkyl lead');
}

/**
 * Produkt som klassningen redan har satt. Källan ger ingen produkt.
 * Saknas ett säkert modellsvar blir det tomt, inte sol.
 */
function flow_lead_infer_offer(array $msg, array $tags = []): string
{
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg) : [];
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'primary_product')) {
        $offer = flow_inkorg_case_offer((string) ($case['primary_product'] ?? ''));
        if (in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            return $offer;
        }
        if ($offer === 'servicejobb') {
            return '';
        }
    }
    $l = (array) ($msg['labels'] ?? []);
    $source = (string) ($l['source'] ?? '');
    $conf = (int) ($l['confidence'] ?? 0);
    if ($source === 'none' || !empty($l['needs_review']) || ($source === 'llm' && $conf < flow_inkorg_review_min_confidence())) {
        return '';
    }

    return flow_lead_offer($l, $tags);
}

/** Lead med produkt, även när klassningen sagt Skräp. Butiksorder och importerade ärenden ingår inte. */
function flow_lead_trash_protected(array $thread): bool
{
    if (!empty($thread['import_source']) && (string) $thread['import_source'] === 'helpscout_import') {
        return false;
    }
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($thread)) {
        return false;
    }
    $msg = (array) ($thread['first'] ?? []);
    if ($msg === [] || flow_lead_is_store_mail($msg)) {
        return false;
    }
    $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    if ($offer === '') {
        return false;
    }
    if (flow_lead_is_lead($thread, $msg)) {
        return true;
    }
    $platformFrom = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    return flow_lead_platform_lead_only($platformFrom) !== '';
}

/** Köpt leadkälla i avsändare, ämne eller brödtext. Solceller.nu räknas även när typen inte är Ny lead. dmarc=fail är inte en köpt källa. */
function flow_lead_partner_signal(array $msg): bool
{
    if (function_exists('flow_lead_purchased_dmarc_fail') && flow_lead_purchased_dmarc_fail($msg)) {
        return false;
    }
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    if (flow_lead_platform_lead_only($from) !== '') {
        return true;
    }
    if (function_exists('flow_inkorg_klassning_lead_sender') && flow_inkorg_klassning_lead_sender($msg)) {
        return true;
    }
    $blob = mb_strtolower(trim(
        (string) ($msg['from'] ?? '') . ' '
        . (string) ($msg['from_name'] ?? '') . ' '
        . (string) ($msg['subject'] ?? '') . ' '
        . (string) ($msg['body'] ?? '') . ' '
        . (string) ($msg['body_text'] ?? '')
    ));
    foreach (flow_lead_blob_needles() as $needle) {
        if (str_contains($blob, $needle)) {
            return true;
        }
    }

    return false;
}

function flow_lead_is_lead(array $thread, array $msg): bool
{
    if (flow_lead_is_store_mail($msg)) {
        return false;
    }
    if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
        return false;
    }
    if (flow_inkorg_sales_block_reason($msg) !== '') {
        return false;
    }
    $l = (array) ($msg['labels'] ?? []);
    $offerNow = (string) ($l['offer'] ?? '');
    if ((string) ($l['type'] ?? '') !== 'Skräp'
        && (flow_auto_offer_is($offerNow) || flow_auto_offer_canonical($offerNow) === 'sol+batteri')
        && flow_lead_partner_signal($msg)) {
        return true;
    }
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg, $thread) : [];
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'intent') && (string) ($case['intent'] ?? '') === 'support') {
        return false;
    }
    if ($case !== [] && (string) ($case['kind'] ?? '') === 'information' && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'kind')) {
        return false;
    }
    $l = (array) ($msg['labels'] ?? []);
    $platformFrom = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    if (flow_lead_platform_lead_only($platformFrom) !== '' && !in_array((string) ($l['type'] ?? ''), ['Skräp', 'Information'], true)) {
        return true;
    }
    return (string) ($l['type'] ?? '') === 'Ny lead' || (string) ($l['intent'] ?? '') === 'kop' || (string) ($l['lead'] ?? '') === 'kopt';
}

function flow_lead_mail_url(string $tid): string
{
    return flow_tenant_public_url('index.php?p=inkorg&id=') . rawurlencode($tid);
}

/** Kundens adress. Inte en länk, inte en leadsäljare, inte vår egen brevlåda. */
function flow_inkorg_reminder_email_ok(string $email): bool
{
    $email = trim($email);
    if (function_exists('flow_reminder_email_address') && flow_reminder_email_address($email) === '') {
        return false;
    }
    if (function_exists('flow_lead_seller_match') && flow_lead_seller_match($email) !== '') {
        return false;
    }
    if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return false;
    }
    if (function_exists('flow_lead_platform') && flow_lead_platform($email) !== '') {
        return false;
    }
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/** E-post till påminnelsen: tråden eller Groks kundadress. Aldrig säljarens domän. */
function flow_inkorg_reminder_customer_email(array $msg): string
{
    if (function_exists('flow_lead_send_recipient')) {
        $resolved = flow_lead_send_recipient($msg);
        if (!empty($resolved['lead'])) {
            $email = flow_norm_email((string) ($resolved['email'] ?? ''));
            if ($email !== '') {
                return flow_inkorg_reminder_email_ok($email) ? $email : '';
            }
        }
    }
    $explicit = flow_norm_email((string) ($msg['customer_email'] ?? ''));
    if ($explicit !== '' && flow_inkorg_reminder_email_ok($explicit)) {
        return $explicit;
    }
    $cust = flow_lead_customer($msg);
    $email = trim((string) ($cust['email'] ?? ''));
    if (!flow_inkorg_reminder_email_ok($email)) {
        return '';
    }
    $seller = (function_exists('flow_lead_sender_is_seller') && flow_lead_sender_is_seller($msg))
        || (function_exists('flow_lead_purchased') && flow_lead_purchased($msg));
    $fromRaw = (string) ($msg['from'] ?? '');
    $bridgeCustomer = function_exists('flow_inkorg_klassning_wix_lead_summary')
        && flow_inkorg_klassning_wix_lead_summary($msg)
        && flow_lead_platform($fromRaw) === ''
        && flow_lead_seller_match($fromRaw) === ''
        && !(function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($fromRaw));
    if (!$bridgeCustomer && $seller && function_exists('flow_auto_domain_aligned') && function_exists('flow_lead_email_domain')) {
        $dom = flow_lead_email_domain($email);
        $fromDom = flow_lead_email_domain($fromRaw);
        if ($dom !== '' && $fromDom !== '' && flow_auto_domain_aligned($dom, $fromDom)) {
            return '';
        }
    }
    return mb_strtolower($email);
}

/** Regionpostnummer enligt kundens inkorg_place. Utan krok: nej. */
function flow_inkorg_skane_postcode(string $text): bool
{
    return function_exists('flow_ext_inkorg_place') && flow_ext_inkorg_place('text_is_postal', $text) === true;
}

/** Regionord eller regionpostnummer. «Filialvägen» räknas inte. Utan krok: nej. */
function flow_inkorg_skane_text(string $text): bool
{
    if (function_exists('flow_ext_inkorg_place') && flow_ext_inkorg_place('text_is_region', $text) === true) {
        return true;
    }
    return flow_inkorg_skane_postcode($text);
}

/**
 * Sol för kundens regionbolag, oavsett ort.
 * Regionbolaget räcker. Annars regionord eller regionpostnummer i adressen.
 */
function flow_inkorg_branch_sol(string $company, string $offer, string $address = ''): bool
{
    if ($offer !== 'sol' && $offer !== 'sol+batteri') {
        return false;
    }
    $region = function_exists('flow_ext_inkorg_place') ? (string) (flow_ext_inkorg_place('region_company') ?? '') : '';
    if ($region !== '' && $company === $region) {
        return true;
    }
    return flow_inkorg_skane_text($address);
}

/**
 * Visningsadress utan Sverige, plus postnummer och ort.
 *
 * @return array{address:string,ort:string,postal:string}
 */
function flow_inkorg_reminder_place_fields(string $raw): array
{
    $parts = function_exists('flow_address_parts')
        ? flow_address_parts($raw)
        : ['display' => trim($raw), 'street' => trim($raw), 'city' => '', 'postal' => ''];
    if (function_exists('flow_name_address_normalize_place')) {
        $norm = flow_name_address_normalize_place(
            (string) ($parts['street'] ?? ''),
            (string) ($parts['postal'] ?? ''),
            (string) ($parts['city'] ?? '')
        );
        $street = $norm['street'];
        $city = $norm['city'];
        $display = $street;
        if ($city !== '') {
            $display = $street === '' ? $city : $street . ', ' . $city;
        }

        return [
            'address' => $display,
            'ort' => $city,
            'postal' => $norm['postal'],
        ];
    }

    return [
        'address' => (string) ($parts['display'] ?? ''),
        'ort' => (string) ($parts['city'] ?? ''),
        'postal' => (string) ($parts['postal'] ?? ''),
    ];
}

/** Stänger en BRANCH-solpåminnelse och sätter Sam W. Bokad tid rörs inte. */
function flow_inkorg_branch_sol_close(array $rem): array
{
    $id = (int) ($rem['id'] ?? 0);
    if ($id < 1) {
        return $rem;
    }
    $meabSolPerson = flow_inkorg_kundregler_person('branch_sol_person');
    $fields = [
        'company' => 'branch',
        'person' => $meabSolPerson[0],
        'assignee' => $meabSolPerson[1],
        'assignees' => [$meabSolPerson[1]],
    ];
    if (trim((string) ($rem['completed_at'] ?? '')) === '') {
        $fields['completed_at'] = function_exists('flow_now') ? flow_now() : date('c');
    }
    try {
        $saved = flow_store()->saveReminder($id, $fields);
        return is_array($saved) ? $saved : $rem;
    } catch (Throwable $e) {
        unset($e);
        return $rem;
    }
}

function flow_lead_reminder_has_thread(string $note, string $tid): bool
{
    if ($tid === '' || $note === '') {
        return false;
    }
    $needles = [flow_lead_mail_url($tid), 'id=' . $tid];
    $enc = rawurlencode($tid);
    if ($enc !== $tid) {
        $needles[] = 'id=' . $enc;
    }
    foreach ($needles as $needle) {
        $from = 0;
        $len = strlen($needle);
        while (($at = strpos($note, $needle, $from)) !== false) {
            $next = $note[$at + $len] ?? '';
            if ($next === '' || preg_match('/[^A-Za-z0-9_%-]/', $next) === 1) {
                return true;
            }
            $from = $at + 1;
        }
    }
    return false;
}

/** Lägger till en textrad och sedan samma mail-rad som övriga utskick. */
function flow_lead_reminder_append(?array $rem, string $tid, string $extra = ''): ?array
{
    if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1 || $tid === '') {
        return $rem;
    }
    $extra = trim($extra);
    if ($extra !== '' && function_exists('flow_inkorg_reminder_is_status_text') && flow_inkorg_reminder_is_status_text($extra)) {
        $extra = '';
    }
    $note = (string) ($rem['note'] ?? '');
    if ($extra !== '' && !str_contains($note, $extra)) {
        $next = rtrim($note);
        $next = $next === '' ? $extra : $next . "\n" . $extra;
        try {
            $saved = flow_update_reminder(flow_store(), (int) $rem['id'], ['note' => $next]);
            if (is_array($saved)) {
                $rem = $saved;
            }
        } catch (Throwable $e) {
        }
    }
    $linked = flow_auto_reminder_ensure_mail($rem, $tid);
    $rid = is_array($linked) ? (int) ($linked['id'] ?? 0) : 0;
    $doneKey = $rid . '|' . $tid;
    if ($rid > 0 && isset($GLOBALS['_FLOW_REMINDER_CLOSE_DID'][$doneKey])) {
        return $linked;
    }
    if (is_array($linked) && function_exists('flow_inkorg_close_open_for_reminder')) {
        try {
            flow_inkorg_close_open_for_reminder($linked, true);
        } catch (Throwable $e) {
            unset($e);
        }
    }

    return $linked;
}

function flow_lead_find_reminder(string $tid, string $email): ?array
{
    foreach (flow_list_reminders(flow_store(), true) as $r) {
        if (function_exists('flow_reminder_is_contact_fail') && flow_reminder_is_contact_fail($r)) {
            continue;
        }
        if ($tid !== '' && trim((string) ($r['thread_id'] ?? '')) === $tid) {
            return $r;
        }
        $note = (string) ($r['note'] ?? '');
        if (flow_lead_reminder_has_thread($note, $tid)) {
            return $r;
        }
    }
    $selftestLead = str_starts_with($tid, 'autotest-') || !empty($GLOBALS['_FLOW_AUTO_SELFTEST']);
    if ($selftestLead || ($email !== '' && function_exists('flow_follow_internal_address') && flow_follow_internal_address($email))) {
        $email = '';
    }
    if ($email !== '') {
        foreach (flow_list_reminders(flow_store(), false) as $r) {
            if (mb_strtolower(trim((string) ($r['email'] ?? ''))) === $email) {
                return $r;
            }
        }
    }
    return null;
}

/** Sätter «Behöver granskas» när ett Ny lead varken fick offert eller påminnelse. */
function flow_auto_mark_needs_review(string $mid): void
{
    if ($mid === '' || !function_exists('flow_inkorg_update')) {
        return;
    }
    flow_inkorg_update($mid, static function (array $m): array {
        $labels = (array) ($m['labels'] ?? []);
        $labels['needs_review'] = true;
        $labels['confidence'] = min((int) ($labels['confidence'] ?? 0), max(0, flow_inkorg_review_min_confidence() - 1));
        $reason = (string) ($labels['reason'] ?? '');
        if (!str_starts_with($reason, 'Regel:') && !str_starts_with($reason, 'Formulär:')) {
            $labels['reason'] = 'Behöver granskas';
        }
        $m['labels'] = $labels;

        return $m;
    });
}

/**
 * Kontakt Formulär och support, känt på formulärnamnet eller ämnet.
 * Ett vanligt Huvudkontor-lead utan produkt ska ändå få påminnelsen «okänd produkt».
 * Ett redan klassat Ny lead hoppas inte över: annars blir fritext som inte är sol, batteri
 * eller laddbox varken offert, påminnelse eller granskning.
 */
function flow_inkorg_productless_form_skips_reminder(array $msg): bool
{
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    if ($type === 'Ny lead' && empty($labels['needs_review']) && (int) ($labels['confidence'] ?? 0) >= $floor) {
        return false;
    }
    if (function_exists('flow_inkorg_form_offer_sure') && flow_inkorg_form_offer_sure($msg, $labels) !== '') {
        return false;
    }
    if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
        return true;
    }
    $titles = [mb_strtolower(trim((string) ($msg['subject'] ?? '')))];
    $text = mb_strtolower((string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? ''));
    if (preg_match('/a site visitor just submitted your form:?\s*([^\n<]{1,160})/iu', $text, $m) === 1) {
        $titles[] = trim((string) $m[1]);
    }
    foreach ($titles as $title) {
        if ($title === '') {
            continue;
        }
        if (preg_match('/kontakt\s+formul[aä]r/u', $title) === 1) {
            return true;
        }
        if (preg_match('/kontakta[-\s]?oss/u', $title) === 1) {
            return true;
        }
        if (preg_match('/\bsupport\b/u', $title) === 1) {
            return true;
        }
    }

    return false;
}

/** Testlead enligt samma regler som spärren. Självtestet räknas inte. */
function flow_inkorg_msg_is_test_lead(array $msg, array $thread = []): bool
{
    if (function_exists('flow_test_lead_selftest_active') && flow_test_lead_selftest_active()) {
        return false;
    }
    if (!empty($thread['test_lead'])) {
        return true;
    }
    foreach ((array) ($thread['tags'] ?? []) as $tag) {
        if ((string) $tag === 'test') {
            return true;
        }
    }
    if (!function_exists('flow_test_lead_fields')) {
        return false;
    }
    $match = flow_test_lead_fields($msg, $thread);

    return !empty($match['test']);
}

/** Taggen test på påminnelsen, så chippen Test syns. Övriga fält lämnas. */
function flow_inkorg_reminder_mark_test(?array $rem): ?array
{
    if (!is_array($rem) || (int) ($rem['id'] ?? 0) <= 0) {
        return $rem;
    }
    $tags = function_exists('flow_parse_tags') ? flow_parse_tags($rem['tags'] ?? []) : [];
    if (in_array('test', $tags, true)) {
        return $rem;
    }
    $tags[] = 'test';
    try {
        $saved = flow_update_reminder(flow_store(), (int) $rem['id'], ['tags' => $tags]);
    } catch (Throwable) {
        return $rem;
    }

    return is_array($saved) ? $saved : $rem;
}

/** HTML bort, så samma brödtext inte skickas två gånger. */
function flow_inkorg_llm_visible(string $text): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (function_exists('flow_lead_customer_plain')) {
        $text = trim(flow_lead_customer_plain($text));
    }

    return $text;
}

function flow_inkorg_llm_fold(string $text): string
{
    $text = mb_strtolower($text);

    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

/** Långa och spårande adresser kortas så de inte tränger ut formulärsvar. */
function flow_inkorg_llm_shorten_urls(string $text): string
{
    $text = preg_replace_callback('#https?://[^\s<>\]]+#iu', static function (array $m): string {
        $url = (string) $m[0];
        $track = preg_match('/utm_|trk=|click\.|track\.|gclid|fbclid|wix\.com|list-manage|mandrill|sendgrid|\/so\/tr\//iu', $url) === 1;
        if (!$track && strlen($url) <= 60) {
            return $url;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);

        return $host !== '' ? '[' . $host . ']' : '';
    }, $text) ?? $text;

    return $text;
}

function flow_inkorg_llm_lead_text(array $msg): string
{
    $body = flow_inkorg_llm_visible((string) ($msg['body'] ?? ''));
    $plain = flow_inkorg_llm_visible((string) ($msg['body_text'] ?? ''));
    $foldBody = flow_inkorg_llm_fold($body);
    $foldPlain = flow_inkorg_llm_fold($plain);
    if ($foldBody !== '' && $foldPlain !== '' && ($foldBody === $foldPlain || str_contains($foldBody, $foldPlain) || str_contains($foldPlain, $foldBody))) {
        $text = mb_strlen($body) >= mb_strlen($plain) ? $body : $plain;
    } elseif ($body !== '' && $plain !== '') {
        $text = $body . "\n" . $plain;
    } else {
        $text = $body !== '' ? $body : $plain;
    }
    $text = flow_inkorg_llm_shorten_urls($text);

    return flow_auto_llm_trim_lead($text);
}

/**
 * Modellens produkt, avsikt och säljare. Osäkert eller tyst svar blir granskning och ingen produkt.
 *
 * @return array{offer:string,intent:string,seller:string,review:bool}
 */
function flow_lead_model_decision(array $msg): array
{
    $blank = ['offer' => '', 'intent' => '', 'seller' => '', 'review' => true];
    if (!function_exists('flow_inkorg_llm_classify')) {
        return $blank;
    }
    $labels = flow_inkorg_llm_classify($msg);
    if (!is_array($labels)) {
        return $blank;
    }
    $conf = (int) ($labels['confidence'] ?? 0);
    $offer = (string) ($labels['offer'] ?? '');
    $case = is_array($labels['case_class'] ?? null) ? $labels['case_class'] : [];
    $seller = trim((string) ($case['seller_name'] ?? ''));
    $intent = (string) ($labels['intent'] ?? '');
    if ($conf < flow_inkorg_review_min_confidence() || !in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true) || !empty($labels['needs_review'])) {
        return ['offer' => '', 'intent' => $intent, 'seller' => '', 'review' => true];
    }

    return ['offer' => $offer, 'intent' => $intent, 'seller' => $seller, 'review' => false];
}

/** Käll-id som aldrig är köpta (kundregel lead_not_bought_ids, etapp 11b). */
function flow_lead_not_bought_ids(): array
{
    $ids = flow_inkorg_kundregler('lead_not_bought_ids');

    return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
}

/** Portalnamn som i fritext visar ett köpt lead (kundregel lead_blob_needles). */
function flow_lead_blob_needles(): array
{
    $n = flow_inkorg_kundregler('lead_blob_needles');

    return is_array($n) ? array_values(array_map('strval', $n)) : [];
}

/** Köpt leadkälla. Egna formulär (Wix, kalkyl) är tomma. */
function flow_lead_bought_source(array $msg): string
{
    $skip = array_merge(flow_lead_not_bought_ids(), ['']);
    $portal = function_exists('flow_inkorg_purchase_portal_kind') ? flow_inkorg_purchase_portal_kind($msg) : '';
    if ($portal === 'hitta-solceller' || $portal === 'hemsol') {
        return $portal;
    }
    $stored = trim((string) ($msg['lead_source'] ?? ''));
    if (!in_array($stored, $skip, true)) {
        return $stored;
    }
    $from = function_exists('flow_msg_platform_address') ? flow_msg_platform_address($msg) : (string) ($msg['from'] ?? '');
    $id = function_exists('flow_lead_source_id') ? flow_lead_source_id($from) : '';
    if (in_array($id, $skip, true) && function_exists('flow_lead_source_id')) {
        $id = flow_lead_source_id((string) ($msg['from'] ?? ''));
    }
    if (in_array($id, $skip, true)) {
        return '';
    }

    return $id;
}

/** Produkt som står på påminnelsens rubrik. */
function flow_lead_reminder_stored_offer(array $rem): string
{
    $title = mb_strtolower(trim((string) ($rem['title'] ?? '')));
    $tail = $title;
    if (preg_match('/[–—\-]\s*([^\n]+)$/u', $title, $m) === 1) {
        $tail = trim((string) $m[1]);
    }
    foreach ([
        'sol+batteri' => 'sol+batteri',
        'solceller med batteri' => 'sol',
        'elbilsladdare' => 'laddbox',
        'laddbox' => 'laddbox',
        'batteri' => 'batteri',
        'solceller' => 'sol',
        'solpaneler' => 'sol',
        'sol' => 'sol',
    ] as $label => $offer) {
        if (str_contains($tail, $label)) {
            return $offer;
        }
    }

    return '';
}

function flow_lead_recheck_plain(string $value): string
{
    $value = preg_replace('/\b(?:19|20)?\d{6}[-+]?\d{4}\b/u', '', $value) ?? $value;
    $value = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $value) ?? $value;
    $value = preg_replace('/\+?\d[\d\s\-]{6,}\d/u', '', $value) ?? $value;

    return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
}

function flow_lead_recheck_days(array $in): int
{
    if (!array_key_exists('days', $in) || $in['days'] === '' || $in['days'] === null) {
        return 30;
    }
    $n = (int) $in['days'];
    if ($n < 1) {
        return 30;
    }

    return min(90, $n);
}

/**
 * Hook leads.product_recheck. Bara läsning. Köpta påminnelser klassas om.
 * Listan är de vars sparade produkt skiljer sig. Inget skrivs, inget skickas.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_lead_product_recheck(array $in): array
{
    $days = flow_lead_recheck_days($in);
    $cut = time() - $days * 86400;
    $diffs = [];
    $checked = 0;
    $rows = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : [];
    foreach ($rows as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        $at = strtotime((string) ($rem['created_at'] ?? ''));
        if ($at === false || $at < $cut) {
            continue;
        }
        $tid = trim((string) ($rem['thread_id'] ?? ''));
        if ($tid === '' && function_exists('flow_reminder_thread_from_text')) {
            $tid = flow_reminder_thread_from_text((string) ($rem['note'] ?? ''));
        }
        if ($tid === '' || !function_exists('flow_auto_thread_by_id')) {
            continue;
        }
        $thread = flow_auto_thread_by_id($tid);
        if (!is_array($thread)) {
            continue;
        }
        $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : (array) ($thread['first'] ?? []);
        if ($msg === []) {
            continue;
        }
        $source = flow_lead_bought_source($msg);
        if ($source === '') {
            continue;
        }
        $checked++;
        $old = flow_lead_reminder_stored_offer($rem);
        $decision = flow_lead_model_decision($msg);
        if (!empty($decision['review'])) {
            continue;
        }
        $new = (string) $decision['offer'];
        if ($old === '' || $new === '' || $old === $new) {
            continue;
        }
        $owner = function_exists('flow_reminder_who_current') ? flow_reminder_who_current($rem) : '';
        if ($owner === '') {
            $owner = trim((string) ($rem['assignee'] ?? ''));
        }
        $diffs[] = [
            'id' => (int) $rem['id'],
            'source' => flow_lead_recheck_plain($source),
            'old' => $old,
            'new' => $new,
            'owner' => flow_lead_recheck_plain($owner),
        ];
    }
    usort($diffs, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

    return [
        'ok' => true,
        'dry' => 1,
        'wrote' => 0,
        'days' => $days,
        'checked' => $checked,
        'diffs' => $diffs,
    ];
}
