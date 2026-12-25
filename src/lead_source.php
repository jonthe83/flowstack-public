<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/datarest/DataRestRepository.php';
require_once __DIR__ . '/datarest/integrations.php';
require_once __DIR__ . '/inbox_sent/InboxSentApi.php';
require_once __DIR__ . '/snapshots.php';
require_once __DIR__ . '/contacts_strict.php';
require_once __DIR__ . '/contacts_inbox_strip.php';

/**
 * Kundens värde ur kroken `templates` (callable anropas), annars $default.
 *
 * @return mixed
 */
function flow_lead_ext(string $key, mixed $default = null): mixed
{
    $v = function_exists('flow_ext_template') ? flow_ext_template($key) : null;
    if ($v === null) {
        return $default;
    }

    return $v instanceof Closure ? $v() : $v;
}

/**
 * Kundens egna leadkällor ur inställningen `lead_sources` (JSON-lista, per kund). Ogiltiga rader hoppas över.
 * Rad: id, domains, addresses, seed, parser (valfritt) samt flaggorna purchased, transport, envelope och markers (lista text).
 *
 * @return list<array<string, mixed>>
 */
function flow_lead_sources_setting(): array
{
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if (!$store instanceof FlowPdoStore) {
            return [];
        }
        $raw = flow_settings_value($store->pdo(), flow_driver() === 'mysql' ? 'mysql' : 'sqlite', flow_tenant_settings_key('lead_sources'));
        $rows = $raw === null || $raw === '' ? [] : json_decode($raw, true);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row) || !is_string($row['id'] ?? null) || trim($row['id']) === '') {
            continue;
        }
        $row['id'] = trim($row['id']);
        $out[] = $row;
    }

    return $out;
}

/**
 * Kundens leadkällor: kroken `templates[lead_sources]` (Flow: kunder/flow/lead_sources.php) följt av inställningen `lead_sources`.
 * Kärnan har ingen egen lista. Domäner, kända adresser och no-reply. Wix-butiksorder ingår inte.
 *
 * @return list<array{id:string,domains:list<string>,addresses:list<string>,seed:list<string>}>
 */
function flow_lead_sources(): array
{
    $hook = flow_lead_ext('lead_sources', []);
    $list = array_merge(is_array($hook) ? array_values($hook) : [], flow_lead_sources_setting());
    foreach ($list as $i => $src) {
        $list[$i]['domains'] = array_values(array_map('strval', (array) ($src['domains'] ?? [])));
        $list[$i]['addresses'] = array_values(array_map('strval', (array) ($src['addresses'] ?? [])));
        $list[$i]['seed'] = array_values(array_map('strval', (array) ($src['seed'] ?? [])));
    }

    return $list;
}

/**
 * Källid med en flagga (purchased, transport, envelope): kundens lista ur kroken `lead_<flagga>_ids`, sedan flaggade rader i källistan.
 *
 * @return list<string>
 */
function flow_lead_source_ids_flagged(string $flag, string $hookKey): array
{
    $hook = flow_lead_ext($hookKey, []);
    $ids = is_array($hook) ? array_values(array_map('strval', $hook)) : [];
    foreach (flow_lead_sources() as $src) {
        if (!empty($src[$flag]) && !in_array($src['id'], $ids, true)) {
            $ids[] = $src['id'];
        }
    }

    return $ids;
}

/** @return list<string> */
function flow_lead_source_domains(): array
{
    $out = [];
    foreach (flow_lead_sources() as $src) {
        foreach ($src['domains'] as $dom) {
            if (!in_array($dom, $out, true)) {
                $out[] = $dom;
            }
        }
    }
    return $out;
}

/** @return list<string> */
function flow_lead_source_seed_domains(): array
{
    $have = [];
    foreach (flow_lead_sources() as $src) {
        foreach ($src['seed'] as $dom) {
            $have[$dom] = true;
        }
    }
    $order = array_values(array_map('strval', (array) flow_lead_ext('lead_seed_order', [])));
    $out = [];
    foreach ($order as $dom) {
        if (isset($have[$dom])) {
            $out[] = $dom;
        }
    }
    foreach (array_keys($have) as $dom) {
        if (!in_array($dom, $out, true)) {
            $out[] = $dom;
        }
    }
    return $out;
}

function flow_lead_source_local_blocked(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if (!str_contains($email, '@')) {
        return false;
    }
    if (function_exists('flow_lead_noreply_local') && flow_lead_noreply_local($email)) {
        return true;
    }
    $local = (string) strstr($email, '@', true);
    return preg_match('/^(no-?reply|donotreply|do-not-reply)([.+_-]|$)/', $local) === 1;
}

/** Tom sträng = inte en leadkälla. */
function flow_lead_source_id(string $emailOrDomain): string
{
    $raw = mb_strtolower(trim($emailOrDomain));
    if ($raw === '') {
        return '';
    }
    $email = str_contains($raw, '@') ? $raw : '';
    $dom = $email !== '' && function_exists('flow_lead_email_domain')
        ? flow_lead_email_domain($email)
        : trim($raw, " \t.<>");
    if ($email !== '') {
        foreach (flow_lead_sources() as $src) {
            if (in_array($email, $src['addresses'], true)) {
                return $src['id'];
            }
        }
    }
    if ($dom !== '') {
        foreach (flow_lead_sources() as $src) {
            foreach ($src['domains'] as $one) {
                $aligned = function_exists('flow_auto_domain_aligned')
                    ? flow_auto_domain_aligned($dom, $one)
                    : ($dom === $one || str_ends_with($dom, '.' . $one));
                if ($aligned) {
                    return $src['id'];
                }
            }
        }
        if ($email !== '' && flow_lead_source_local_blocked($email) && ($dom === 'wix.com' || str_ends_with($dom, '.wix.com'))) {
            return 'wix';
        }
    }
    if ($email !== '' && flow_lead_source_local_blocked($email)) {
        return 'noreply';
    }
    return '';
}

function flow_lead_source_blocked(string $email): bool
{
    return flow_lead_source_id($email) !== '';
}

/**
 * Formulärkuvert: no-reply, kundens kuvertkällor (Flow: Wix, kalkyl) och andra leadkällor i flow_lead_sources()
 * när avsändaren är no-reply eller ett aviseringsnamn. Köpta leadsäljare med egen adress ingår inte.
 */
/** Avsändare är en formulärtjänst (Web3Forms, Formspree, Formspark …): kundens adress står i formuläret, inte i avsändaren. */
function flow_form_service_sender(string $email): bool
{
    $email = mb_strtolower(trim($email));
    $dom = (string) substr((string) strrchr($email, '@'), 1);
    if ($dom === '') {
        return false;
    }
    return preg_match('/(?:^|\.)(?:web3forms\.com|formspree\.io|formspark\.io|getform\.io|formsubmit\.co|formcarry\.com|basin\.com|staticforms\.xyz)$/', $dom) === 1;
}

function flow_form_envelope_is(string $email, string $fromName = ''): bool
{
    if (flow_form_service_sender($email)) {
        return true;
    }
    $id = flow_lead_source_id($email);
    if ($id === '') {
        return false;
    }
    if ($id === 'noreply' || in_array($id, flow_lead_source_ids_flagged('envelope', 'lead_envelope_ids'), true) || flow_lead_source_local_blocked($email)) {
        return true;
    }
    return function_exists('flow_auto_unresolved_name') && flow_auto_unresolved_name($fromName);
}

/**
 * Adressen som avgör leadkälla. Efter att kuvertet bytts mot kunden ligger originalet i envelope_from.
 *
 * @param array<string, mixed> $msg
 */
function flow_msg_platform_address(array $msg): string
{
    $envelope = mb_strtolower(trim((string) ($msg['envelope_from'] ?? '')));
    if ($envelope !== '' && flow_lead_source_id($envelope) !== '') {
        return $envelope;
    }
    return mb_strtolower(trim((string) ($msg['from'] ?? '')));
}

/**
 * Köpta leadförmedlare ur kundens lista (kroken `lead_purchased_ids` och rader med purchased). Weply, Wix, kalkyl, no-reply och mejlrelä (Drip, Mandrill) ingår inte hos Flow.
 *
 * @return list<string>
 */
function flow_lead_purchased_source_ids(): array
{
    return flow_lead_source_ids_flagged('purchased', 'lead_purchased_ids');
}

/**
 * Transportavsändare som kan bära både köpt leadmaterial och vanlig post.
 *
 * @return list<string>
 */
function flow_lead_transport_source_ids(): array
{
    return flow_lead_source_ids_flagged('transport', 'lead_transport_ids');
}

/**
 * Formulärmarkörer för köpt leadmaterial. Ett löst portalnamn räcker inte.
 * Inte Weply, Wix eller kalkyl.
 *
 * @param array<string, mixed> $msg
 */
function flow_lead_purchased_content_markers(array $msg): bool
{
    $blob = mb_strtolower(trim(
        (string) ($msg['from_name'] ?? '') . "\n"
        . (string) ($msg['subject'] ?? '') . "\n"
        . (string) ($msg['body'] ?? '') . "\n"
        . (string) ($msg['body_text'] ?? '')
    ));
    if ($blob === '') {
        return false;
    }

    $parts = [];
    $hook = (string) flow_lead_ext('lead_content_markers', '');
    if ($hook !== '') {
        $parts[] = $hook;
    }
    foreach (flow_lead_sources() as $src) {
        foreach ((array) ($src['markers'] ?? []) as $one) {
            if (is_string($one) && trim($one) !== '') {
                $parts[] = preg_quote(mb_strtolower(trim($one)), '/');
            }
        }
    }

    return $parts !== [] && preg_match('/' . implode('|', $parts) . '/u', $blob) === 1;
}

/**
 * Befintlig dmarc=fail-markering i Authentication-Results.
 * Saknad rubrik räknas inte. Plattformen tas från kuvertet när det finns.
 *
 * @param array<string, mixed> $msg
 */
function flow_lead_purchased_dmarc_fail(array $msg): bool
{
    if (!function_exists('flow_auto_auth_result_lines') || !function_exists('flow_auto_platform_auth_why') || !function_exists('flow_lead_platform_lead_only')) {
        return false;
    }
    $platformAddr = function_exists('flow_msg_platform_address')
        ? flow_msg_platform_address($msg)
        : mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $platform = flow_lead_platform_lead_only($platformAddr);
    if ($platform === '') {
        return false;
    }
    $failed = false;
    foreach (flow_auto_auth_result_lines($msg) as $line) {
        if (preg_match('/\bdmarc\s*=\s*fail\b/i', $line) === 1) {
            $failed = true;
            break;
        }
    }
    if (!$failed) {
        return false;
    }

    return flow_auto_platform_auth_why($msg, $platform) !== '';
}

/**
 * Inkommande underlag från en känd köpt leadkälla, inklusive via Drip/Mandrill
 * när texten har leadmarkörer. Reläet utan markör, och en annan avsändare
 * som bara nämner portalen, räknas inte. dmarc=fail är inte köpt underlag.
 *
 * @param array<string, mixed> $msg
 */
function flow_lead_purchased_material(array $msg): bool
{
    $platform = function_exists('flow_msg_platform_address')
        ? flow_msg_platform_address($msg)
        : mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $id = flow_lead_source_id($platform);
    if ($id === 'noreply') {
        return false;
    }
    $bought = false;
    if (in_array($id, flow_lead_purchased_source_ids(), true)) {
        $bought = true;
    } elseif (in_array($id, flow_lead_transport_source_ids(), true)) {
        $bought = flow_lead_purchased_content_markers($msg);
    }
    if (!$bought || flow_lead_purchased_dmarc_fail($msg)) {
        return false;
    }

    return true;
}

/**
 * Formulär: trådens avsändare blir kunden i texten. Kuvertet sparas i envelope_from.
 * Saknas en användbar kundadress lämnas mejlet orört.
 *
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_form_sender_apply(array $msg): array
{
    if ((string) ($msg['envelope_from'] ?? '') !== '') {
        return $msg;
    }
    $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $fromName = trim((string) ($msg['from_name'] ?? ''));
    if (!flow_form_envelope_is($from, $fromName)) {
        return $msg;
    }
    $party = function_exists('flow_inkorg_resolve_customer')
        ? flow_inkorg_resolve_customer($msg)
        : ['email' => '', 'name' => ''];
    $email = mb_strtolower(trim((string) ($party['email'] ?? '')));
    $name = trim((string) ($party['name'] ?? ''));
    if ($email === '' && function_exists('flow_inkorg_body_lone_email')) {
        // Kalkylator och CTA: kundens adress står ensam i meddelandet, utan etikett.
        $email = flow_inkorg_body_lone_email($msg);
    }
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || flow_lead_source_blocked($email) || flow_form_service_sender($email)) {
        return $msg;
    }
    if (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($email)) {
        return $msg;
    }
    $msg['envelope_from'] = $from;
    $msg['envelope_from_name'] = mb_substr($fromName, 0, 120);
    $msg['from'] = $email;
    $msg['lead_source'] = flow_lead_source_id($from);
    if ($name !== '') {
        $msg['from_name'] = mb_substr($name, 0, 120);
    }
    if (function_exists('flow_contacts_sole') && flow_contacts_sole()) {
        $phone = trim((string) ($party['phone'] ?? ''));
        if ($phone === '') {
            $body = (string) ($msg['body'] ?? '');
            if ($body === '') {
                $body = (string) ($msg['body_text'] ?? '');
            }
            $phone = (string) (flow_lead_kund_line($body)['phone'] ?? '');
        }
        $address = trim((string) ($party['address'] ?? ''));
        $place = function_exists('flow_inkorg_reminder_place_fields')
            ? flow_inkorg_reminder_place_fields($address)
            : ['address' => $address, 'ort' => '', 'postal' => ''];
        $hint = [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'address' => $address,
            'company' => trim((string) ($msg['company'] ?? '')),
        ];
        if (function_exists('flow_name_address_contact_hint_from_lead')) {
            $parsed = flow_name_address_contact_hint_from_lead($msg, [
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
            ], is_array($place) ? $place : []);
            if (trim((string) ($parsed['name'] ?? '')) !== '') {
                $hint['name'] = (string) $parsed['name'];
            }
            if (trim((string) ($parsed['address'] ?? '')) !== '') {
                $hint['address'] = (string) $parsed['address'];
                $hint['street'] = (string) ($parsed['street'] ?? $parsed['address']);
            }
            if (trim((string) ($parsed['postal_code'] ?? '')) !== '') {
                $hint['postal_code'] = (string) $parsed['postal_code'];
            }
            if (trim((string) ($parsed['city'] ?? '')) !== '') {
                $hint['city'] = (string) $parsed['city'];
            }
        }
        if (function_exists('flow_name_address_company_for_place')) {
            $hint['company'] = flow_name_address_company_for_place(
                (string) ($hint['company'] ?? ''),
                (string) ($hint['postal_code'] ?? ''),
                (string) ($hint['city'] ?? '')
            );
        }
        $hint['require_postal'] = true;
        $formThread = trim((string) ($msg['thread_id'] ?? ''));
        if ($formThread !== '') {
            $hint['thread_id'] = $formThread;
        }
        if (function_exists('flow_lead_classify_contact_hint')) {
            $hint = flow_lead_classify_contact_hint($hint, $msg);
        }
        // remind=false: lead_process skapar påminnelsen (med produktetikett) och anropar sole_upsert igen; en fallback här skulle ta platsen.
        flow_lead_sole_upsert($hint, false);
        if (trim((string) ($msg['phone'] ?? '')) === '' && $phone !== '') {
            $msg['phone'] = $phone;
        }
    }
    return $msg;
}

/**
 * «Kund: Namn · mejl · telefon», plus en ensam mejladress på raden.
 *
 * @return array{name:string,email:string,phone:string}
 */
function flow_lead_kund_line(string $body): array
{
    static $memo = [];
    $empty = ['name' => '', 'email' => '', 'phone' => ''];
    // Kundraden ligger i mejlets början; en lång kropp kapas så regexen aldrig skannar en hel tråd (#1294).
    $body = mb_strcut($body, 0, 60000, 'UTF-8');
    $key = md5($body);
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    if (count($memo) >= 16) {
        $memo = [];
    }
    // [^\S\r\n]* i stället för \s*: med /m är varje rad en radstart, och \s* över långa blankföljder var kvadratiskt utan JIT.
    if (preg_match('/(?:^|\R)[^\S\r\n]*kund\s*[:\-–]\s*(.+)$/imu', $body, $m) !== 1
        && preg_match('/(?:^|\s)kund\s*[:\-–]\s*(.{1,400}?)(?=\s+(?:namn|e-?post|telefon|adress|postnummer|ort|sammanfattning|profil|källa|lead-id)\s*[:\-–]|$)/iu', $body, $m) !== 1) {
        return $memo[$key] = $empty;
    }
    $parts = preg_split('/\s*[·•|]\s*/u', trim((string) $m[1])) ?: [];
    $name = '';
    $email = '';
    $phone = '';
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        if ($email === '' && preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $part, $em) === 1) {
            $email = mb_strtolower($em[0]);
            continue;
        }
        if ($phone === '' && function_exists('flow_phone_swedish_span')) {
            $span = flow_phone_swedish_span($part);
            if ($span !== '') {
                $phone = $span;
                continue;
            }
        }
        if ($phone === '' && preg_match('/\+?[0-9][0-9 \-]{6,}[0-9]/', $part, $ph) === 1) {
            $phone = trim($ph[0]);
            continue;
        }
        if ($name === '' && !str_contains($part, '@')) {
            $name = $part;
        }
    }

    return $memo[$key] = ['name' => $name, 'email' => $email, 'phone' => $phone];
}

/**
 * Kontakt vid lead. Flaggan av skriver inget.
 *
 * @param array<string, mixed> $hint
 * @return array<string, mixed>|null
 */
function flow_lead_sole_upsert(array $hint, bool $remind = true): ?array
{
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole() || !function_exists('flow_contacts_sole_inflow_upsert')) {
        return null;
    }
    $GLOBALS['_FLOW_LEAD_CONTACT_WATCH'] = true;
    $GLOBALS['_FLOW_LEAD_CONTACT_LAST_ERROR'] = null;
    try {
        $row = null;
        $thrown = null;
        try {
            $row = flow_contacts_sole_inflow_upsert($hint);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        if ($thrown instanceof Throwable || !is_array($row) || trim((string) ($row['id'] ?? '')) === '') {
            $stashed = $GLOBALS['_FLOW_LEAD_CONTACT_LAST_ERROR'] ?? null;
            $err = $thrown instanceof Throwable ? $thrown : ($stashed instanceof Throwable ? $stashed : null);
            $code = (string) ($GLOBALS['_FLOW_KONTAKT_SKIP_REASON'] ?? 'mutate_null');
            // Avsiktliga skäl (intern, icke_person, testlead) är ingen felsituation: info, ingen påminnelse.
            $quiet = $err === null && (in_array($code, ['intern', 'icke_person'], true)
                || (function_exists('flow_kontakt_hint_is_test_lead') && flow_kontakt_hint_is_test_lead($hint)));
            // Skäl där inget finns att skapa en kontakt av: info (grönt), men säljaren får fortfarande påminnelsen.
            $info = $quiet || ($err === null && in_array($code, ['tom_hint', 'saknar_namn_epost', 'saknar_kanal', 'boxadress'], true));
            // $remind=false: läsvägen (flow_lead_send_recipient) skapar kontakten men ingen påminnelse.
            flow_lead_contact_create_failed(flow_lead_contact_thread_id($hint), $err, $code, $info, !$quiet && $remind, $hint);

            return null;
        }

        // Läsvägen ($remind=false) skriver inget: stängning bara när anroparen också får skapa påminnelse.
        $closeTid = $remind ? flow_lead_contact_thread_id($hint) : '';
        if ($closeTid !== '') {
            flow_lead_contact_fail_close($closeTid, trim((string) $row['id']));
        }

        return $row;
    } finally {
        unset($GLOBALS['_FLOW_LEAD_CONTACT_WATCH'], $GLOBALS['_FLOW_LEAD_CONTACT_LAST_ERROR']);
    }
}

function flow_lead_contact_thread_id(array $hint): string
{
    $tid = trim((string) ($hint['thread_id'] ?? ''));
    if ($tid === '' || preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $tid) !== 1) {
        return '';
    }

    return $tid;
}

/**
 * Synliggör att leadets kontakt inte blev sparad i felloggen (ingen webhook till Einstein).
 * En påminnelse per ärende till ansvarig säljare. Inget till kunden.
 */
function flow_lead_contact_create_failed(string $threadId, ?Throwable $e, string $code = 'mutate_null', bool $info = false, bool $remind = true, array $hint = []): void
{
    static $seen = [];
    $threadId = flow_lead_contact_thread_id(['thread_id' => $threadId]);
    // Samma tråd och skäl loggas en gång per körning (lead_source och lead_process anropar båda).
    $once = $threadId . '|' . $code . '|' . ($e === null ? '' : $e::class);
    $logged = isset($seen[$once]);
    $seen[$once] = true;
    $message = 'kontakt kunde inte skapas';
    if ($threadId !== '') {
        $message .= ' thread=' . $threadId;
    }
    if ($e instanceof Throwable) {
        $class = $e::class;
        $pos = strrpos($class, '\\');
        $class = $pos === false ? $class : substr($class, $pos + 1);
        $class = preg_replace('/[^A-Za-z0-9_]/', '', $class) ?? '';
        if ($class === '') {
            $class = 'Throwable';
        }
        $code = 'undantag:' . $class;
        $reason = trim(preg_replace('/\s+/u', ' ', $e->getMessage()) ?? '');
        if (function_exists('flow_log_mask_text')) {
            $reason = flow_log_mask_text($reason);
        }
        $reason = function_exists('mb_substr') ? mb_substr($reason, 0, 160, 'UTF-8') : substr($reason, 0, 160);
    } else {
        $code = preg_replace('/[^a-z_]/', '', $code) ?? '';
        $reason = '';
    }
    $message .= ' skäl=' . ($code !== '' ? $code : 'mutate_null');
    if ($reason !== '') {
        $message .= ' ' . $reason;
    }
    try {
        if (!$logged && function_exists('flow_log_app_error')) {
            $context = [
                'skip_request' => true,
                // Fast fingerprint och tidsfönster: upprepade ticks på samma tråd räknas upp i stället för nya rader.
                'fingerprint' => hash('sha256', 'lead|' . $message),
                'dedupe_seconds' => 3600,
            ];
            if ($info) {
                $context['level'] = 'info';
            }
            if ($threadId !== '' && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $threadId) === 1) {
                $context['ref'] = $threadId;
            }
            flow_log_app_error('lead', $message, $context);
        }
    } catch (Throwable) {
    }
    if (!$remind || $threadId === '') {
        return;
    }
    try {
        flow_lead_contact_fail_reminder($threadId, $hint, $code);
    } catch (Throwable) {
    }
}

function flow_lead_contact_fail_text(): string
{
    return 'Kontakten kunde inte skapas och måste läggas till manuellt i Kontakter.';
}

/**
 * @return array{who:string,company:string}
 */
function flow_lead_contact_fail_seller(string $threadId): array
{
    $company = flow_company_fallback();
    $thread = ['id' => $threadId, 'assignee' => ''];
    if (function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($threadId);
        if (is_array($meta)) {
            $thread = $meta;
            $thread['id'] = $threadId;
        }
    }
    if (function_exists('flow_inkorg_thread_company')) {
        $picked = flow_inkorg_thread_company($thread);
        if ($picked !== '') {
            $company = $picked;
        }
    }
    $who = '';
    if (function_exists('flow_reminder_case_assignee')) {
        $who = flow_reminder_case_assignee($thread, $company);
    }
    if ($who === '') {
        $id = trim((string) ($thread['assignee'] ?? ''));
        $staff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
        $name = trim((string) ($staff[$id] ?? ''));
        if ($name !== '' && function_exists('flow_resolve_person_name')) {
            $resolved = flow_resolve_person_name($name, $company);
            $who = is_string($resolved) ? $resolved : '';
        }
    }

    return ['who' => $who, 'company' => $company];
}

/** lead_source kan laddas utan reminders.php: saknas funktionerna gäller raden som vanlig och inte borttagen. */
function flow_lead_row_is_fail(array $row): bool
{
    return function_exists('flow_reminder_is_contact_fail') && flow_reminder_is_contact_fail($row);
}

function flow_lead_row_is_trashed(array $row): bool
{
    return function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($row);
}

/**
 * Trådens påminnelser (id, title, note), en fråga. Frågan döljer INTE papperskorgade; kontrollera flow_lead_row_is_trashed vid behov. För snabb kontroll före det tyngre flow_lead_thread_reminders.
 *
 * @return list<array<string, mixed>>
 */
function flow_lead_thread_basic(FlowStore $store, string $threadId): array
{
    if ($store instanceof FlowPdoStore) {
        $stmt = ReminderRepository::prepare($store->pdo(), 'rc1e99fbadc');
        $stmt->execute([flow_tenant_param(), $threadId]);
        $rows = $stmt->fetchAll();

        return array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    }

    return array_values(array_filter(flow_lead_thread_reminders($store, $threadId), static fn (array $r): bool => !flow_lead_row_is_trashed($r)));
}

/**
 * Alla påminnelser på tråden, även papperskorgade (deleted_at satt via overlay).
 *
 * @return list<array<string, mixed>>
 */
function flow_lead_thread_reminders(FlowStore $store, string $threadId): array
{
    $out = [];
    if ($store instanceof FlowPdoStore) {
        $stmt = ReminderRepository::prepare($store->pdo(), 'r4ec341d95c');
        $stmt->execute([flow_tenant_param(), $threadId]);
        $rows = $stmt->fetchAll();
        foreach (is_array($rows) ? $rows : [] as $r) {
            $id = is_array($r) ? (int) ($r['id'] ?? 0) : 0;
            $row = $id > 0 ? $store->getReminder($id) : null;
            if (is_array($row)) {
                $out[] = function_exists('flow_reminder_overlay_trash') ? flow_reminder_overlay_trash($store, $row, $id) : $row;
            }
        }

        return $out;
    }
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row) && trim((string) ($row['thread_id'] ?? '')) === $threadId) {
            $out[] = $row;
        }
    }

    return $out;
}

/** Id på en GAMMAL felpåminnelse («Kontakt kunde inte skapas») för tråden; papperskorgade räknas som träff. */
function flow_lead_contact_fail_reminder_id(FlowStore $store, string $threadId, bool $withTrashed = true): int
{
    foreach (flow_lead_thread_reminders($store, $threadId) as $row) {
        if (!flow_lead_row_is_fail($row) || (!$withTrashed && flow_lead_row_is_trashed($row))) {
            continue;
        }

        return (int) ($row['id'] ?? 0);
    }

    return 0;
}

/** Finns redan någon påminnelse för tråden? Alla rader räknas (öppen eller papperskorgad, felpåminnelse eller vanlig): ingen ny fallback bredvid, ingen omskapad efter bortstädning. */
function flow_lead_thread_has_plain_reminder(FlowStore $store, string $threadId): bool
{
    if ($store instanceof FlowPdoStore) {
        $stmt = ReminderRepository::prepare($store->pdo(), 'r4ec341d95c'); // alla rader, även papperskorgade
        $stmt->execute([flow_tenant_param(), $threadId]);
        $any = $stmt->fetchAll() !== [];
    } else {
        $any = flow_lead_thread_reminders($store, $threadId) !== [];
    }

    return $any || (function_exists('flow_lead_find_reminder') && flow_lead_find_reminder($threadId, '') !== null);
}

/** Fältetikett eller avisering är ingen kund: «Namn», «E-post», «(okänd)», formulärnamn. */
function flow_lead_contact_fail_label_ok(string $value): bool
{
    $v = mb_strtolower(trim($value));
    if ($v === '' || in_array($v, ['namn', 'name', 'e-post', 'epost', 'e-mail', 'email', 'mail', 'telefon', 'tel', 'mobil', 'adress', 'address', 'kund', 'kunden', 'förnamn', 'efternamn', 'ort', 'postnummer', '(okänd)', 'okänd', 'noreply', 'no-reply', 'no_reply', 'donotreply', 'do-not-reply', 'info', 'kontakt', 'hej', 'post', 'support', 'kundservice', 'order'], true)) {
        return false;
    }

    return !function_exists('flow_auto_unresolved_name') || !flow_auto_unresolved_name($value);
}

/**
 * Etikett för en påminnelse utan kontakt: hintens namn, e-postens lokaldel, avsändarens visningsnamn, ämnet, «Okänd avsändare».
 * is_name: etiketten är ett riktigt kundnamn från hinten/raden (inte lokaldel, avsändarens visningsnamn, ämne eller «Okänd avsändare»);
 * bara då får customer_name sättas.
 *
 * @param array<string, mixed> $hint
 * @param array{name?:string,subject?:string} $sender
 * @return array{label:string,is_subject:bool,is_name:bool}
 */
function flow_lead_contact_fail_label(array $hint, array $sender): array
{
    $clean = static fn (string $v): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v)), 0, 80, 'UTF-8');
    $email = trim((string) ($hint['email'] ?? ''));
    $local = str_contains($email, '@') ? substr($email, 0, (int) strpos($email, '@')) : '';
    $subject = $clean((string) ($sender['subject'] ?? ''));
    foreach ([(string) ($hint['name'] ?? ''), $local, (string) ($sender['name'] ?? '')] as $i => $cand) {
        $cand = $clean($cand);
        if ($cand !== '' && flow_lead_contact_fail_label_ok($cand)) {
            $same = static fn (string $o): bool => $o !== '' && mb_strtolower($o) === mb_strtolower($cand);
            $isName = $i === 0 && !$same($clean((string) ($sender['name'] ?? ''))) && !$same($subject);

            return ['label' => $cand, 'is_subject' => false, 'is_name' => $isName];
        }
    }
    if ($subject !== '' && !flow_lead_row_is_fail(['title' => $subject])) {
        return ['label' => $subject, 'is_subject' => true, 'is_name' => false];
    }

    return ['label' => 'Okänd avsändare', 'is_subject' => false, 'is_name' => false];
}

/** Skäl i klartext (svenska) per skälskod. */
function flow_lead_contact_fail_reason_text(string $code): string
{
    if (in_array($code, ['saknar_kanal', 'tom_hint'], true)) {
        return 'Mejlet innehåller varken e-postadress, telefonnummer eller adress, så ingen kontakt kunde läggas upp. Svara via ärendet och lägg till kontakten när uppgifterna finns.';
    }
    if ($code === 'boxadress') {
        return 'Bara en boxadress fanns, så ingen kontakt kunde läggas upp.';
    }
    if (str_starts_with($code, 'undantag:') || $code === 'mutate_null') {
        return 'Kontakten kunde inte sparas på grund av ett tekniskt fel.';
    }

    return 'Uppgifterna i mejlet räckte inte för att lägga upp en kontakt. Svara via ärendet och lägg till kontakten när uppgifterna finns.';
}

/**
 * Kontakten kunde inte läggas upp: säkerställ att tråden har en VANLIG påminnelse utan kontakt, med avsändare/ämne och skäl.
 * Finns redan en påminnelse för tråden (även papperskorgad) görs inget. Aldrig titeln «Kontakt kunde inte skapas».
 *
 * @param array<string, mixed> $hint
 */
function flow_lead_contact_fail_reminder(string $threadId, array $hint = [], string $code = ''): void
{
    if (!function_exists('flow_store')) {
        return;
    }
    $store = flow_store();
    if (!$store instanceof FlowStore || flow_lead_thread_has_plain_reminder($store, $threadId)) {
        return;
    }
    $seller = flow_lead_contact_fail_seller($threadId);
    $who = $seller['who'];
    $company = $seller['company'] !== '' ? $seller['company'] : flow_company_fallback();
    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $due = function_exists('flow_today_start') ? flow_today_start() : $now;
    $note = flow_lead_contact_fail_reason_text($code);
    if (function_exists('flow_lead_mail_url')) {
        $note .= "\n" . flow_lead_mail_url($threadId);
    }
    $sender = function_exists('flow_reminder_case_sender_lookup') ? flow_reminder_case_sender_lookup([$threadId]) : [];
    $label = flow_lead_contact_fail_label($hint, (array) ($sender[$threadId] ?? []));
    $made = $store->insertReminder([
        'title' => $label['label'] . ' – Ny förfrågan',
        'customer_name' => $label['is_name'] ? $label['label'] : null,
        'email' => null,
        'phone' => null,
        'address' => null,
        'assignees' => $who !== '' ? [$who] : [],
        'company' => $company,
        'note' => $note,
        'due_at' => $due,
        'thread_id' => $threadId,
        'created_at' => $now,
        'updated_at' => $now,
        'tags' => [],
    ]);
    // Två samtidiga anrop: kontrollera igen. Den med högst id (när en annan påminnelse finns före) papperskorgas.
    $mine = (int) ($made['id'] ?? 0);
    foreach (flow_lead_thread_reminders($store, $threadId) as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($mine > 0 && $id > 0 && $id < $mine && !flow_lead_row_is_fail($row)) {
            flow_reminders_trash_system($store, [$mine]);
            return;
        }
    }
}

/**
 * Kontakten finns nu: gamla felpåminnelser på tråden knyts till den. Finns en annan aktiv vanlig påminnelse på tråden
 * läggs felpåminnelsen i papperskorgen; annars skrivs den om till en vanlig påminnelse (leadet ska inte försvinna ur listan).
 * Inget raderas. Normalfallet (inga felpåminnelser) kostar en fråga.
 *
 * @return int antal stängda (papperskorgade eller omskrivna)
 */
function flow_lead_contact_fail_close(string $tid, string $contactId): int
{
    $tid = flow_lead_contact_thread_id(['thread_id' => $tid]);
    $contactId = trim($contactId);
    $closed = 0;
    if ($tid === '' || $contactId === '' || !function_exists('flow_store')) {
        return 0;
    }
    try {
        $store = flow_store();
        if (!$store instanceof FlowStore) {
            return 0;
        }
        $hasFail = false;
        foreach (flow_lead_thread_basic($store, $tid) as $row) {
            if (flow_lead_row_is_fail($row)) {
                $hasFail = true;
                break;
            }
        }
        if (!$hasFail) {
            return 0;
        }
        $rows = flow_lead_thread_reminders($store, $tid);
        $plainActive = false;
        foreach ($rows as $row) {
            if (!flow_lead_row_is_fail($row) && !flow_lead_row_is_trashed($row)) {
                $plainActive = true;
            }
        }
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1 || !flow_lead_row_is_fail($row) || flow_lead_row_is_trashed($row)) {
                continue;
            }
            try {
                if (trim((string) ($row['contact_id'] ?? '')) === '') {
                    flow_contacts_sole_inflow_link($store, $id, $contactId, false);
                }
                if ($plainActive) {
                    $closed += flow_reminders_trash_system($store, [$id]);
                } else {
                    $closed += flow_lead_contact_fail_rewrite($store, $id, $row, $tid) ? 1 : 0;
                    $plainActive = true;
                }
            } catch (Throwable) {
            }
        }
    } catch (Throwable) {
    }

    return $closed;
}

/**
 * En vanlig påminnelse har skapats på tråden: öppna gamla felpåminnelser (utom den nya) knyts till den nya radens kontakt
 * och läggs i papperskorgen. Inget raderas. Normalfallet (ingen felpåminnelse) kostar en fråga. Kastar aldrig.
 *
 * @return int antal papperskorgade
 */
function flow_lead_contact_fail_supersede(string $tid, int $newReminderId): int
{
    $tid = flow_lead_contact_thread_id(['thread_id' => $tid]);
    if ($tid === '' || $newReminderId < 1 || !function_exists('flow_store')) {
        return 0;
    }
    $n = 0;
    try {
        $store = flow_store();
        if (!$store instanceof FlowStore) {
            return 0;
        }
        $old = [];
        foreach (flow_lead_thread_basic($store, $tid) as $row) {
            if ((int) ($row['id'] ?? 0) !== $newReminderId && flow_lead_row_is_fail($row)) {
                $old[] = (int) ($row['id'] ?? 0);
            }
        }
        if ($old === []) {
            return 0;
        }
        $new = $store->getReminder($newReminderId);
        if (is_array($new) && function_exists('flow_reminder_overlay_trash')) {
            $new = flow_reminder_overlay_trash($store, $new, $newReminderId);
        }
        if (!is_array($new) || flow_lead_row_is_trashed($new)) {
            return 0; // papperskorgad ny rad ersätter ingen felrad
        }
        $cid = trim((string) ($new['contact_id'] ?? ''));
        foreach ($old as $id) {
            try {
                $row = $store->getReminder($id);
                if (is_array($row) && function_exists('flow_reminder_overlay_trash')) {
                    $row = flow_reminder_overlay_trash($store, $row, $id);
                }
                if (!is_array($row) || flow_lead_row_is_trashed($row)) {
                    continue;
                }
                if ($cid !== '' && is_array($row) && trim((string) ($row['contact_id'] ?? '')) === '') {
                    flow_contacts_sole_inflow_link($store, $id, $cid, false);
                }
                $n += flow_reminders_trash_system($store, [$id]);
            } catch (Throwable) {
            }
        }
    } catch (Throwable) {
    }

    return $n;
}

/**
 * Skriver en gammal felpåminnelse om till en vanlig («<etikett> – Ny förfrågan»); inkorgslänken i noten behålls.
 * saveReminder skickar inget (ren radskrivning).
 *
 * @param array<string, mixed> $row
 */
function flow_lead_contact_fail_rewrite(FlowStore $store, int $id, array $row, string $tid): bool
{
    $sender = function_exists('flow_reminder_case_sender_lookup') ? flow_reminder_case_sender_lookup([$tid]) : [];
    $name = trim((string) ($row['customer_name'] ?? ''));
    $label = flow_lead_contact_fail_label(['name' => $name], (array) ($sender[$tid] ?? []));
    $neutral = 'Kontakt kopplad till ärendet.';
    $note = str_replace(flow_lead_contact_fail_text(), $neutral, (string) ($row['note'] ?? ''));
    $fields = ['title' => $label['label'] . ' – Ny förfrågan', 'note' => $note];
    if (!$label['is_name']) {
        $fields['customer_name'] = null; // etiketten är inget kundnamn (t.ex. «(okänd)», ämne, avsändare)
    }
    if (flow_lead_row_is_fail($fields)) {
        $fields['note'] = $neutral . (function_exists('flow_lead_mail_url') ? "\n" . flow_lead_mail_url($tid) : '');
    }
    if (flow_lead_row_is_fail($fields)) {
        return false;
    }
    $store->saveReminder($id, $fields);

    return true;
}

/**
 * Mottagare för utskick. Leadkälla ger kunden i texten. Saknas mejlen blir why satt och email tom.
 *
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $thread
 * @return array{email:string,name:string,phone:string,why:string,lead:bool,source:string}
 */
function flow_lead_send_recipient(array $msg, array $thread = []): array
{
    $blank = ['email' => '', 'name' => '', 'phone' => '', 'why' => '', 'lead' => false, 'source' => ''];
    $platformOf = static function (array $one): string {
        if (function_exists('flow_msg_platform_address')) {
            return flow_msg_platform_address($one);
        }
        return mb_strtolower(trim((string) ($one['from'] ?? '')));
    };
    $probe = $msg;
    if ($thread !== [] && function_exists('flow_auto_quote_lead_message')) {
        $leadMsg = flow_auto_quote_lead_message($thread);
        if ($leadMsg !== [] && flow_lead_source_id($platformOf($leadMsg)) !== '') {
            $probe = $leadMsg;
        }
    }
    $from = $platformOf($probe);
    $source = flow_lead_source_id($from);
    if ($source === '' && (string) ($thread['lead_source'] ?? '') !== '') {
        $source = (string) $thread['lead_source'];
    }
    $purchased = function_exists('flow_lead_purchased') && flow_lead_purchased($probe);
    $lead = $source !== '' || $purchased;
    $body = (string) ($probe['body'] ?? '');
    if ($body === '') {
        $body = (string) ($probe['body_text'] ?? '');
    }
    $plain = function_exists('flow_lead_customer_plain') ? flow_lead_customer_plain($body) : $body;
    $kund = flow_lead_kund_line($plain);
    $cust = function_exists('flow_lead_customer')
        ? flow_lead_customer($probe + ['body' => $body !== '' ? $body : (string) ($probe['body'] ?? '')])
        : ['name' => '', 'email' => '', 'phone' => '', 'email_from' => '', 'platform' => ''];
    $name = $kund['name'] !== '' ? $kund['name'] : trim((string) ($cust['name'] ?? ''));
    $phone = $kund['phone'] !== '' ? $kund['phone'] : trim((string) ($cust['phone'] ?? ''));
    $soleLead = static function (string $email) use ($lead, $name, $phone, $cust, $probe, $thread): void {
        if (!$lead) {
            return;
        }
        $sendThread = trim((string) ($thread['id'] ?? ''));
        $soleHint = [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'address' => trim((string) ($cust['address'] ?? '')),
            'company' => trim((string) ($probe['company'] ?? $thread['company'] ?? '')),
            'thread_id' => $sendThread,
        ];
        if (function_exists('flow_lead_classify_contact_hint')) {
            $soleHint = flow_lead_classify_contact_hint($soleHint, $probe);
        }
        // Läsfunktion: kontakten får skapas men ingen felpåminnelse (intaget gör den).
        flow_lead_sole_upsert($soleHint, false);
    };
    if (!$lead) {
        $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        if ($email === '' || (string) ($cust['email_from'] ?? '') === 'from' || (string) ($cust['platform'] ?? '') === '') {
            $fromNow = mb_strtolower(trim((string) ($msg['from'] ?? $from)));
            if ($fromNow !== '') {
                $email = $fromNow;
            }
        }
        if (flow_form_service_sender($email)) {
            return array_merge($blank, ['why' => 'hittar ingen kundadress i formuläret (avsändaren är en formulärtjänst)', 'lead' => true, 'name' => $name, 'phone' => $phone]);
        }
        if (flow_lead_source_blocked($email)) {
            return array_merge($blank, ['why' => 'mottagaren är en leadkälla', 'lead' => true, 'source' => flow_lead_source_id($email), 'name' => $name, 'phone' => $phone]);
        }
        return array_merge($blank, ['email' => $email, 'name' => trim((string) ($cust['name'] ?? '')), 'phone' => trim((string) ($cust['phone'] ?? ''))]);
    }
    $usable = static function (string $addr) use ($probe): bool {
        $addr = mb_strtolower(trim($addr));
        if ($addr === '' || filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        if (flow_lead_source_blocked($addr) || flow_form_service_sender($addr)) {
            return false;
        }
        if (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($addr)) {
            return false;
        }
        if (function_exists('flow_auto_quote_seller_guard') && flow_auto_quote_seller_guard($probe, $addr) !== '') {
            return false;
        }
        return true;
    };
    $email = '';
    $pickedWhy = '';
    if ($kund['email'] !== '' && $usable($kund['email'])) {
        $email = $kund['email'];
    }
    if ($email === '' && function_exists('flow_lead_purchased_customer_email')) {
        $picked = flow_lead_purchased_customer_email($probe);
        $pickedEmail = mb_strtolower(trim((string) ($picked['email'] ?? '')));
        if ($pickedEmail !== '' && $usable($pickedEmail)) {
            $email = $pickedEmail;
        } elseif ((string) ($picked['why'] ?? '') !== '') {
            $pickedWhy = (string) $picked['why'];
        }
    }
    if ($email === '') {
        $parsed = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        if ($parsed !== '' && $usable($parsed) && (string) ($cust['email_from'] ?? '') !== 'from') {
            $email = $parsed;
        }
    }
    // Länkad tråd under hold: leadets frysta kopia går före trådens customer_email,
    // sedan trådens egen customer_email. display_email (kontaktens) läses aldrig här.
    $linkedHold = trim((string) ($thread['contact_id'] ?? '')) !== ''
        && flow_contacts_inbox_hold();
    $fromParty = static function () use ($thread, $usable): string {
        // Sparad kopia: leadets mottagare i inbox_lead_party (fryst vid inläsning). Inte kontaktens mejl.
        $party = flow_lead_party_get(trim((string) ($thread['id'] ?? '')));
        $partyEmail = mb_strtolower(trim((string) ($party['email'] ?? '')));
        return $usable($partyEmail) ? $partyEmail : '';
    };
    if ($email === '' && $linkedHold) {
        $email = $fromParty();
    }
    if ($email === '') {
        $stored = mb_strtolower(trim((string) ($thread['customer_email'] ?? '')));
        if ($usable($stored)) {
            $email = $stored;
        }
    }
    if ($email === '' && !$linkedHold) {
        $email = $fromParty();
    }
    // Kontaktens mejl fyller inte en lead utan kundadress. Den kan höra till ett annat ärende.
    if ($email === '' && function_exists('flow_inkorg_reply_to_email')) {
        $reply = mb_strtolower(trim(flow_inkorg_reply_to_email($probe)));
        $withoutReply = $probe;
        unset($withoutReply['reply_to']);
        if (isset($withoutReply['headers']) && is_array($withoutReply['headers'])) {
            foreach (array_keys($withoutReply['headers']) as $headerName) {
                if (strcasecmp((string) $headerName, 'Reply-To') === 0) {
                    unset($withoutReply['headers'][$headerName]);
                }
            }
        }
        $replyOk = $reply !== '' && !flow_lead_source_blocked($reply) && !flow_form_service_sender($reply)
            && !(function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($reply))
            && !(function_exists('flow_auto_quote_seller_guard') && flow_auto_quote_seller_guard($withoutReply, $reply) !== '');
        if ($replyOk) {
            $email = $reply;
        }
    }
    if ($email !== '' && function_exists('flow_lead_bought_partner') && flow_lead_bought_partner($email)) {
        $pickedWhy = 'mottagaren ' . $email . ' är en leadplattform, inte kunden';
        $email = '';
    }
    if ($email === '' || flow_lead_source_blocked($email) || flow_form_service_sender($email)) {
        $why = $pickedWhy !== '' ? $pickedWhy : 'hittar ingen kundadress i leadtexten';
        if (function_exists('flow_lead_bought_partner') && flow_lead_bought_partner($from) && !str_contains($why, 'kundadress') && !str_contains($why, '@')) {
            $why = 'hittar ingen kundadress i leadtexten';
        }
        $soleLead('');
        return array_merge($blank, ['why' => $why, 'lead' => true, 'source' => $source, 'name' => $name, 'phone' => $phone]);
    }
    $soleLead($email);
    return array_merge($blank, ['email' => $email, 'name' => $name, 'phone' => $phone, 'lead' => true, 'source' => $source]);
}

function flow_ensure_lead_mail_tables(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    flow_datarest_repo($pdo)->ensureLeadTables($driver);
}

function flow_lead_sql(): ?PDO
{
    try {
        if (!function_exists('flow_driver') || flow_driver() === 'json') {
            return null;
        }
        if (!function_exists('flow_store')) {
            return null;
        }
        $store = flow_store();
        if (!$store instanceof FlowPdoStore) {
            return null;
        }
        $pdo = $store->pdo();
        flow_ensure_lead_mail_tables($pdo, flow_driver() === 'mysql' ? 'mysql' : 'sqlite');
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

/** Leadets sparade mottagare för tråden. Tom array när raden eller SQL saknas. */
function flow_lead_party_get(string $tid): array
{
    $tid = trim($tid);
    if ($tid === '') {
        return [];
    }
    $pdo = flow_lead_sql();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $row = flow_datarest_repo($pdo)->leadParty(mb_substr($tid, 0, 191));
    } catch (Throwable) {
        return [];
    }

    return is_array($row) ? $row : [];
}

function flow_lead_party_remember(string $tid, string $email, string $name, string $phone, string $source): void
{
    $tid = trim($tid);
    if ($tid === '') {
        return;
    }
    $pdo = flow_lead_sql();
    if (!$pdo instanceof PDO) {
        return;
    }
    $at = date('c');
    flow_datarest_repo($pdo)->leadPartyUpsert(flow_driver() === 'mysql', [
        mb_substr($tid, 0, 191),
        mb_substr(mb_strtolower(trim($email)), 0, 191),
        mb_substr(trim($name), 0, 191),
        mb_substr(trim($phone), 0, 64),
        mb_substr($source, 0, 64),
        $at,
    ]);
}

/** Blockerad händelse utan personuppgifter. */
function flow_lead_block_log(string $path, string $source = ''): void
{
    $pdo = flow_lead_sql();
    if (!$pdo instanceof PDO) {
        return;
    }
    flow_datarest_repo($pdo)->leadBlock(date('c'), mb_substr($source, 0, 64), mb_substr($path, 0, 32));
}

/** Tom sträng = mottagaren får användas. Annars ett fel utan adress. */
function flow_lead_refuse_send(string $to, array $cc, string $path): string
{
    $hit = '';
    $seller = false;
    foreach (array_merge([$to], $cc) as $addr) {
        $addr = trim((string) $addr);
        if ($addr === '' || !flow_lead_source_blocked($addr)) {
            continue;
        }
        $hit = flow_lead_source_id($addr);
        if (function_exists('flow_lead_seller_match') && flow_lead_seller_match($addr) !== '') {
            $seller = true;
        }
        break;
    }
    if ($hit === '' && !flow_lead_source_blocked($to)) {
        return '';
    }
    if ($hit === '') {
        $hit = flow_lead_source_id($to);
    }
    flow_lead_block_log($path, $hit);
    return $seller ? 'mottagaren är en leadsäljare' : 'mottagaren är en leadkälla';
}

/**
 * @param array<string, mixed> $msg
 * @return list<string>
 */
function flow_lead_sent_pdf_names(array $msg): array
{
    $names = [];
    $blob = (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
    if (preg_match_all('/\[Bilaga(?:or)?:\s*([^\]]+)\]/u', $blob, $m) > 0) {
        foreach ($m[1] as $raw) {
            foreach (preg_split('/\s*,\s*/', (string) $raw) ?: [] as $one) {
                $one = trim((string) $one);
                if ($one !== '' && !in_array($one, $names, true)) {
                    $names[] = $one;
                }
            }
        }
    }
    foreach ((array) ($msg['attachments'] ?? []) as $att) {
        if (!is_array($att)) {
            continue;
        }
        $one = trim((string) ($att['filename'] ?? $att['name'] ?? ''));
        if ($one !== '' && !in_array($one, $names, true)) {
            $names[] = $one;
        }
    }
    return $names;
}

/** @return list<string> */
function flow_lead_price_lines(string $text): array
{
    $out = [];
    $plain = function_exists('flow_lead_customer_plain') ? flow_lead_customer_plain($text) : $text;
    foreach (preg_split("/\n/", $plain) ?: [] as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/\d[\d\s\x{00A0}]{0,12}(?:kr|:-)/iu', $line) !== 1 && preg_match('/\bpris\b/iu', $line) !== 1) {
            continue;
        }
        $out[] = mb_substr($line, 0, 180);
        if (count($out) >= 12) {
            break;
        }
    }
    return $out;
}

/**
 * @param array<string, mixed> $thread
 * @return list<array<string, mixed>>
 */
function flow_lead_quote_messages(array $thread): array
{
    $rows = [];
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        $blob = (string) ($m['subject'] ?? '') . "\n" . (string) ($m['body'] ?? '') . "\n" . (string) ($m['body_text'] ?? '');
        $pdf = flow_lead_sent_pdf_names($m);
        $outbound = str_starts_with($src, 'outbound');
        $quote = $outbound && ($pdf !== [] || preg_match('/offert|solceller med batteri/iu', $blob) === 1);
        if ($quote) {
            $rows[] = $m;
        }
    }
    foreach ((array) ($thread['drafts'] ?? []) as $d) {
        if (!is_array($d) || empty($d['sent'])) {
            continue;
        }
        $rows[] = $d + ['received_at' => (string) ($d['sent_at'] ?? $d['created_at'] ?? ''), 'source' => 'draft'];
    }
    return $rows;
}

/**
 * Sent-logg och quote_sent direkt efter ett lyckat offertutskick, innan resten av ärendet skrivs.
 * Samma idem-nyckel en gång till lägger ingen ny rad och rör inte en befintlig markör mer än remember redan gör.
 */
function flow_quote_send_commit(string $tid, string $from, string $via, string $actor, string $offer, string $idem, string $kind = 'offert', array $party = []): void
{
    $from = trim($from);
    if ($idem === '') {
        $idem = $tid . '|' . $kind . '|' . $offer . '|' . mb_strtolower($from);
    }
    $replace = !empty($GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION']);
    $snap = [];
    if (function_exists('flow_snapshots_normalize')) {
        $snap = flow_snapshots_normalize($party);
    }
    try {
        flow_inbox_sent_record($tid, $via, $actor, $kind, [
            'from' => $from,
            'idem' => $idem,
            'outcome' => 'sent',
            'channel' => 'email',
            'snapshot' => $snap,
        ]);
    } catch (Throwable $e) {
        unset($e);
    }
    if (function_exists('flow_snapshots_commit_offert')) {
        try {
            flow_snapshots_commit_offert($tid, $party, $replace);
        } catch (Throwable $e) {
            unset($e);
        }
    }
    if ($tid === '' || !function_exists('flow_auto_quote_sent_remember')) {
        return;
    }
    $stamp = function_exists('flow_auto_sent_stamp') ? flow_auto_sent_stamp(date('c')) : date('Y-m-d H:i');
    try {
        flow_auto_quote_sent_remember($tid, 'note', ['hit' => true, 'date' => $stamp], $offer);
    } catch (Throwable $e) {
        unset($e);
    }
}

function flow_lead_pdf_file(string $name): string
{
    if ($name === '' || !function_exists('flow_auto_quote_seed') || !function_exists('flow_auto_pdf_name') || !function_exists('flow_auto_pdf_path')) {
        return '';
    }
    foreach (array_keys(flow_auto_quote_seed()) as $key) {
        $key = (string) $key;
        if ($key === 'sol_hq' && function_exists('flow_notiser_sol_hq_repo_pdf') && flow_notiser_sol_hq_repo_pdf()) {
            $path = function_exists('flow_auto_quote_pdf_file') ? flow_auto_quote_pdf_file($key) : flow_auto_pdf_path($key);
            if ($path === '' || !is_file($path)) {
                continue;
            }
            $raw = (string) file_get_contents($path);
            $titled = function_exists('flow_notiser_pdf_filename') ? flow_notiser_pdf_filename($key, $raw) : '';
            if ($name !== flow_auto_pdf_name($key) && $name !== $titled) {
                continue;
            }

            return $path;
        }
        if (flow_auto_pdf_name($key) !== $name) {
            continue;
        }
        $path = flow_auto_pdf_path($key);
        return is_file($path) ? $path : '';
    }
    return '';
}

/**
 * offer.resend. dry=1 är standard och skickar inget. dry=0 kräver confirm=CONFIRM.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_offer_resend(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : true;
    $tid = trim((string) ($in['thread_id'] ?? ''));
    if ($tid === '') {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'stop', 'why' => 'thread_id saknas'];
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (!is_array($thread)) {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'stop', 'why' => 'not_found'];
    }
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : (array) ($thread['first'] ?? []);
    $resolved = flow_lead_send_recipient($msg, $thread);
    $email = (string) ($resolved['email'] ?? '');
    if ($email === '' || (string) ($resolved['why'] ?? '') !== '') {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'stop', 'why' => (string) ($resolved['why'] ?: 'kundens e-post saknas i leaden')];
    }
    $wantsNew = function_exists('flow_snapshots_wants_new') && flow_snapshots_wants_new($in);
    if ($wantsNew) {
        $GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION'] = true;
    }
    try {
    if ($wantsNew) {
        return [
            'ok' => false,
            'dry' => $dry ? 1 : 0,
            'action' => 'stop',
            'why' => 'ny version kan inte skapas. Offert-PDF:en byggs inte om från den nya kunden, så varken bilaga eller mejltext skickas.',
        ];
    }
    if (function_exists('flow_snapshots_resend_email')) {
        $email = flow_snapshots_resend_email($thread, $email, $in);
    }
    if (flow_lead_source_blocked($email)) {
        flow_lead_block_log('resend', flow_lead_source_id($email));
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'stop', 'why' => 'mottagaren är en leadkälla'];
    }
    $quotes = flow_lead_quote_messages($thread);
    $quote = $quotes === [] ? [] : (array) $quotes[array_key_last($quotes)];
    $tos = [];
    foreach ($quotes as $m) {
        $blob = (string) ($m['to'] ?? '');
        $found = function_exists('flow_auto_emails_in') ? flow_auto_emails_in($blob) : [];
        if ($found === [] && str_contains($blob, '@')) {
            $found = [mb_strtolower(trim($blob))];
        }
        foreach ($found as $addr) {
            $tos[] = $addr;
        }
    }
    if (in_array($email, $tos, true)) {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'action' => 'stop', 'why' => 'kunden har redan fått offerten'];
    }
    $pdfs = $quote !== [] ? flow_lead_sent_pdf_names($quote) : [];
    $pdf = $pdfs[0] ?? '';
    $sender = trim((string) ($quote['from'] ?? ''));
    $body = (string) ($quote['body'] ?? $quote['body_text'] ?? '');
    $prices = flow_lead_price_lines($body);
    $preview = [
        'ok' => true,
        'dry' => 1,
        'action' => 'preview',
        'recipient' => $email,
        'sender' => $sender,
        'pdf' => $pdf,
        'prices' => $prices,
        'sent' => 0,
    ];
    if ($dry) {
        return $preview;
    }
    if ((string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'dry' => 0, 'action' => 'stop', 'why' => 'confirm saknas'];
    }
    if ($pdf === '' || $sender === '') {
        return ['ok' => false, 'dry' => 0, 'action' => 'stop', 'why' => 'offerten saknas'];
    }
    $path = flow_lead_pdf_file($pdf);
    if ($path === '') {
        return ['ok' => false, 'dry' => 0, 'action' => 'stop', 'why' => 'pdf saknas'];
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : flow_company_fallback();
    $subject = trim((string) ($quote['subject'] ?? ''));
    if ($subject === '') {
        $subject = 'Offert';
    }
    $party = [];
    $attachments = [[
        'filename' => $pdf,
        'content_type' => 'application/pdf',
        'content' => (string) file_get_contents($path),
        'ref' => ['kind' => 'lead_pdf', 'name' => $pdf],
    ]];
    $sendOpts = [
        'person_email' => $sender,
        'guard_seller' => true,
        'seller_msg' => $msg,
    ];
    $sentBody = $body !== '' ? $body : $subject;
    $sent = null;
    if (isset($GLOBALS['FLOW_GRAPH_SEND']) && is_callable($GLOBALS['FLOW_GRAPH_SEND'])) {
        $sent = flow_outbound_graph_send($company, $email, $subject, $sentBody, true, $attachments, [], $sendOpts);
    }
    if ($sent === null) {
        $sent = flow_datarest_mail()->send($company, $email, $subject, $sentBody, true, $attachments, [], $sendOpts);
    }
    if (empty($sent['ok'])) {
        return ['ok' => false, 'dry' => 0, 'action' => 'stop', 'why' => (string) ($sent['error'] ?? 'utskicket misslyckades')];
    }
    $from = trim((string) ($sent['from'] ?? ''));
    if ($from === '') {
        $from = $sender;
    }
    $resendOffer = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key((string) ($quote['subject'] ?? '') . ' ' . $pdf) : '';
    if ($party === [] && function_exists('flow_snapshots_quote_party')) {
        $party = flow_snapshots_quote_party($thread, $email, [
            'name' => (string) ($resolved['name'] ?? ''),
            'phone' => (string) ($resolved['phone'] ?? ''),
            'address' => (string) ($resolved['address'] ?? ''),
        ]);
    }
    flow_quote_send_commit($tid, $from, 'manual', flow_inbox_sent_actor('manual'), $resendOffer, hash('sha256', "resend\n" . $tid . "\n" . $pdf), 'resend', $party);
    if ($resendOffer !== '' && function_exists('flow_notiser_record_send') && function_exists('flow_notiser_quote_notice_id')) {
        flow_notiser_record_send(flow_notiser_quote_notice_id($resendOffer, $company, '', false), true, false, '');
    }
    if (function_exists('flow_outbound_record')) {
        flow_outbound_record($company, $sent, $email, $subject, $body . "\n\n[Bilaga: " . $pdf . ']', [
            'thread_id' => $tid,
            'kind' => 'offert',
            'status_after' => (string) ($thread['status'] ?? 'closed'),
            'from_name' => (string) ($quote['from_name'] ?? ''),
        ]);
    }
    $pdo = flow_lead_sql();
    if ($pdo instanceof PDO) {
        flow_datarest_repo($pdo)->leadResend(
            date('c'),
            mb_substr($tid, 0, 191),
            mb_substr($from, 0, 191),
            mb_substr($pdf, 0, 191),
            mb_substr((string) ($resolved['source'] ?? ''), 0, 64)
        );
    }
    return ['ok' => true, 'dry' => 0, 'action' => 'resent', 'sent' => 1, 'sender' => $from, 'pdf' => $pdf];
    } finally {
        unset($GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION']);
    }
}

/**
 * inbox.lead_recipients. dry=1 listar maskerat. dry=0 uppdaterar mottagare i SQL. Inget utskick.
 *
 * @param array<string, mixed> $in
 * @return array{ok:bool,dry:int,rows:list<array<string,mixed>>,updated:int}
 */
function flow_lead_recipients_hook(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : true;
    $rows = [];
    $updated = 0;
    $threads = function_exists('flow_inkorg_threads') ? flow_inkorg_threads() : [];
    foreach ($threads as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        $msg = function_exists('flow_inkorg_thread_form_message') ? flow_inkorg_thread_form_message($thread) : (array) ($thread['first'] ?? []);
        $source = flow_lead_source_id((string) ($msg['from'] ?? ''));
        if ($source === '') {
            $source = (string) ($thread['lead_source'] ?? '');
        }
        if ($source === '') {
            continue;
        }
        $resolved = flow_lead_send_recipient($msg, $thread);
        $email = (string) ($resolved['email'] ?? '');
        $rows[] = [
            'thread_id' => $tid,
            'source' => $source,
            'suggested' => function_exists('flow_lead_mask_email') ? flow_lead_mask_email($email) : '',
            'has_customer' => $email !== '' && !flow_lead_source_blocked($email),
        ];
        if ($dry || $email === '' || flow_lead_source_blocked($email)) {
            continue;
        }
        $name = (string) ($resolved['name'] ?? '');
        $phone = (string) ($resolved['phone'] ?? '');
        if (function_exists('flow_inkorg_thread_write')) {
            flow_inkorg_thread_write($tid, static function (array $t) use ($email, $name, $phone, $source): array {
                $linked = flow_contacts_inbox_strip_flags_on()
                    && trim((string) ($t['contact_id'] ?? '')) !== '';
                if (!$linked) {
                    $t['customer_email'] = $email;
                    $t['customer_name'] = $name;
                    $t['customer_source'] = 'body';
                    if ($phone !== '') {
                        $t['customer_phone'] = $phone;
                    }
                }
                $t['lead_source'] = $source;
                $t['updated_at'] = date('c');
                return $t;
            });
        }
        flow_lead_party_remember($tid, $email, $name, $phone, $source);
        if (function_exists('flow_inkorg_contact_ensure')) {
            flow_inkorg_contact_ensure([
                'email' => $email,
                'name' => $name,
                'phone' => $phone,
                'address' => '',
                'platform' => $source,
                'source' => 'body',
            ], $msg);
        }
        $updated++;
    }
    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'rows' => $rows, 'updated' => $updated];
}
