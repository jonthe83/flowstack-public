<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/tenant_config.php';
require_once __DIR__ . '/mail_queue/AttachmentRefs.php';
flow_deny_if_direct(__FILE__);

/**
 * Personbrevlådor via Microsoft Graph (Sam 2026-10-15).
 * Samma Entra-app som Inkorgen (data/.private/secrets/m365.json, applikationsbehörighet).
 * Kräver Mail.Send/Mail.ReadWrite + Calendars.ReadWrite och att personens brevlåda ligger i
 * flow-inkorg-scope (ApplicationAccessPolicy). Allt är AV tills flaggorna slås på i
 * inkorg/settings.json: graph_person_mail, graph_person_calendar (bool, standard false).
 * Filial kundmejl ligger kvar i Help Scout; detta rör bara personalens brevlådor/kalendrar.
 */

function flow_gp_flag(string $key): bool
{
    if (isset($GLOBALS['_FLOW_GP_FLAGS'][$key])) {
        return (bool) $GLOBALS['_FLOW_GP_FLAGS'][$key];
    }
    if (!function_exists('flow_inkorg_json_file')) {
        return false;
    }
    $d = flow_inkorg_json_file('settings.json');
    return is_array($d) && !empty($d[$key]);
}

function flow_gp_mail_on(): bool
{
    return flow_gp_flag('graph_person_mail') && function_exists('flow_graph_configured') && flow_graph_configured();
}

function flow_gp_calendar_on(): bool
{
    return flow_gp_flag('graph_person_calendar') && function_exists('flow_graph_configured') && flow_graph_configured();
}

function flow_gp_flags_save(array $in): array
{
    return flow_inkorg_locked('settings.json', function (?array $d) use ($in) {
        $next = is_array($d) ? $d : [];
        foreach (['graph_person_mail', 'graph_person_calendar'] as $k) {
            if (array_key_exists($k, $in)) {
                $next[$k] = !empty($in[$k]) && $in[$k] !== '0';
            }
        }
        $out = [
            'graph_person_mail' => !empty($next['graph_person_mail']),
            'graph_person_calendar' => !empty($next['graph_person_calendar']),
        ];

        return [$out, $next];
    });
}

/** Namn för person-id när ansvarsmatrisen saknas (kundens katalog `person_name_fallback`). Okänd person ger id:t. */
function flow_gp_name_fallback(string $pid): string
{
    $names = function_exists('flow_customer_catalog') ? flow_customer_catalog('person_name_fallback') : null;
    $name = is_array($names) ? ($names[$pid] ?? null) : null;

    return is_string($name) ? $name : $pid;
}

/** Personalens brevlådor (alla bolag), från people-listan. */
function flow_gp_staff_emails(): array
{
    if (function_exists('flow_graph_tenant_ready')) {
        flow_graph_tenant_ready();
    }
    $out = [];
    foreach (flow_people() as $p) {
        $e = flow_normalize_person_email($p['email'] ?? '');
        if ($e !== null) {
            $out[$e] = ['name' => (string) ($p['name'] ?? ''), 'company' => (string) ($p['company'] ?? '')];
        }
    }
    return $out;
}

/** @return list<string> kundens bolag-id (tom när kundens bolagslista inte är laddad) */
function flow_gp_company_ids(): array
{
    return function_exists('flow_system_mail_company_ids') ? flow_system_mail_company_ids() : [];
}

/**
 * Produkt, bolag och region för ett uppslag i ansvarsmatrisen. Bolag eller region in, region ur bolaget ut.
 *
 * @return array{product:string,company:string,region:string}
 */
function flow_quote_matrix_key(string $product, string $companyOrRegion): array
{
    $p = function_exists('flow_resp_product')
        ? flow_resp_product($product)
        : (['sol' => 'sol', 'sol+batteri' => 'sol', 'batteri' => 'batteri', 'laddbox' => 'laddbox', 'elbilsladdare' => 'laddbox'][mb_strtolower(trim($product))] ?? '');
    $raw = mb_strtolower(trim($companyOrRegion));
    $company = flow_ext_mail_part('quote_company', $raw);
    if (!is_string($company)) {
        // Utan kundens krok: bara kundens egna bolag-id (ingen aliaslista).
        $company = in_array($raw, flow_gp_company_ids(), true) ? $raw : '';
    }
    $region = flow_ext_mail_part('queue_region', $company);
    $region = is_string($region) && $region !== '' ? $region : 'stockholm';

    return ['product' => $p, 'company' => $company, 'region' => $region];
}

/**
 * Tom sträng när ansvarsmatrisen har både offertägare (quote) och offert-avsändare (sender) för produkt+region.
 * Annars orsaken. Då skickas ingen automatisk offert, den köas inte och ärendet markeras inte manuellt.
 * Okänd produkt eller okänt bolag är inte matrisens sak (tomt).
 */
function flow_quote_matrix_gap(string $product, string $companyOrRegion): string
{
    $k = flow_quote_matrix_key($product, $companyOrRegion);
    if ($k['product'] === '' || $k['company'] === '' || !function_exists('flow_user_responsibility_for')) {
        return '';
    }
    foreach (['quote' => 'ingen offertägare', 'sender' => 'ingen offert-avsändare'] as $role => $why) {
        if (flow_user_responsibility_for($k['product'], $k['region'], $role) === '') {
            return $why . ' i ansvarsmatrisen för ' . $k['product'] . '/' . $k['region'];
        }
    }

    return '';
}

/** En tyst loggrad per ärende och orsak, så en tick inte fyller loggen. */
function flow_quote_matrix_gap_log(string $threadId, string $why): void
{
    static $seen = [];
    $key = $threadId . '|' . $why;
    if (isset($seen[$key])) {
        return;
    }
    $seen[$key] = true;
    error_log('auto-offert: ' . $why . ($threadId !== '' ? ' (tråd ' . $threadId . ')' : '') . ', ingen offert skickas');
}

/**
 * Offertens avsändare för en produkt, ur ansvarstabellen. Det enda uppslaget: brevlåda, visat namn och påminnelseägare
 * kommer härifrån, med samma produktnyckel. Sol+batteri är sol (solmallen «Solceller med batteri», solsäljaren).
 * Roll sender ger brevlåda och namn, roll owner påminnelseägaren. Tom cell i matrisen = ok=false, ingen reserv och ingen dold person.
 *
 * @return array{product:string,company:string,person_id:string,name:string,mailbox:string,from_name:string,reminder_owner_id:string,reminder_owner_name:string,ok:bool,why:string}
 */
function flow_quote_sender_for(string $product, string $companyOrRegion): array
{
    $k = flow_quote_matrix_key($product, $companyOrRegion);
    $p = $k['product'];
    $company = $k['company'];
    $region = $k['region'];
    $out = ['product' => $p, 'company' => $company, 'person_id' => '', 'name' => '', 'mailbox' => '', 'from_name' => '',
        'reminder_owner_id' => '', 'reminder_owner_name' => '', 'ok' => false, 'why' => ''];
    if ($p === '' || $company === '') {
        $out['why'] = $p === '' ? 'okänd produkt' : 'okänt bolag';

        return $out;
    }
    $table = function_exists('flow_user_responsibility_for') && function_exists('flow_user_responsibility_name');
    $lookup = static fn (string $role): string => $table ? flow_user_responsibility_for($p, $region, $role) : '';
    $name = static function (string $pid) use ($table): string {
        if ($pid === '') {
            return '';
        }
        $n = $table ? flow_user_responsibility_name($pid) : flow_gp_name_fallback($pid);

        return $n !== '' ? $n : $pid;
    };
    $owner = $lookup('owner');
    $out['reminder_owner_id'] = $owner;
    $out['reminder_owner_name'] = $name($owner);
    $hold = flow_ext_mail_part('quote_hold', $company, $p);
    if (is_string($hold) && $hold !== '') {
        $out['why'] = $hold;

        return $out;
    }
    $pid = $lookup('sender');
    if ($pid === '') {
        $out['why'] = 'ingen offert-avsändare i ansvarstabellen för ' . $p . '/' . $region;

        return $out;
    }
    $mailbox = function_exists('flow_resp_person_email') ? flow_resp_person_email($pid, $company) : flow_gp_person_email($name($pid), $company);
    $out['person_id'] = $pid;
    $out['name'] = $name($pid);
    $out['from_name'] = $out['name'] . ', ' . flow_company_name($company);
    $out['mailbox'] = (string) (flow_normalize_person_email($mailbox) ?? '');
    $out['ok'] = $out['mailbox'] !== '';
    if (!$out['ok']) {
        $out['why'] = 'ingen brevlåda för ' . $out['name'];
    }

    return $out;
}

/**
 * Tom sträng när brevlådan är produktens säljare enligt flow_quote_sender_for. Annars orsaken: då skickas inget.
 */
function flow_quote_sender_mismatch(string $mailbox, string $product, string $company): string
{
    $seller = flow_quote_sender_for($product, $company);
    $box = (string) (flow_normalize_person_email($mailbox) ?? '');
    if ($box !== '' && $seller['ok'] && $box === $seller['mailbox']) {
        return '';
    }

    return 'avsändaren är inte säljare för produkten (' . ($seller['product'] !== '' ? $seller['product'] : $product)
        . ($seller['name'] !== '' ? ', säljare ' . $seller['name'] : '') . ')';
}

/** Offertavsändarens brevlåda per produkt. Sol i Filial hålls. Är Filial av och inte ett Kim-ärende finns ingen personavsändare. */
function flow_gp_owner_email(string $offer, string $company): string
{
    // Kroken mail_company, del owner_gate (Flow: Filial bara när bolaget är live eller ett Kim-ärende, Huvudkontor alltid); utan krok kundens egna bolag.
    $gate = flow_ext_mail_part('owner_gate', $company);
    if (!(is_bool($gate) ? $gate : in_array($company, flow_gp_company_ids(), true))) {
        return '';
    }

    return flow_quote_sender_for($offer, $company)['mailbox'];
}

/**
 * Automatik-texten i Inkorgen. Adresserna kommer från flow_gp_owner_email,
 * samma funktion som utskicket, så texten inte kan glida isär från avsändaren.
 * Solceller markeras pausad bara när Huvudkontor-mallen är tom.
 * De skickade mejlen (mall A/B) är den riktiga mallen och pausar inte.
 */
function flow_gp_auto_sender_phrase(): string
{
    $labels = [
        'batteri' => 'Batteri',
        'laddbox' => 'Elbilsladdare',
        'sol' => 'Solceller med batteri',
    ];
    $solHeld = flow_auto_sol_hq_placeholder((string) (flow_auto_settings()['templates']['sol_hq'] ?? ''));
    $bits = [];
    foreach ($labels as $offer => $label) {
        $email = flow_gp_owner_email($offer, 'hq');
        if ($email === '') {
            continue;
        }
        $bit = $label . ' från ' . $email;
        if ($offer === 'sol' && $solHeld) {
            $bit .= ' (pausad tills solmallen är ifylld)';
        }
        $bits[] = $bit;
    }
    $lead = 'offert från personens egen brevlåda (Graph)';
    if ($bits === []) {
        return $lead;
    }
    $last = array_pop($bits);
    $list = $bits === [] ? $last : implode(', ', $bits) . ' och ' . $last;
    return $lead . ' — ' . $list . ' —';
}

function flow_gp_person_email(string $who, ?string $company = null): string
{
    $who = trim($who);
    if (str_contains($who, '@')) {
        $e = flow_normalize_person_email($who);
        return $e !== null && isset(flow_gp_staff_emails()[$e]) ? $e : '';
    }
    $p = flow_person_by_name($who, $company);
    if (!$p && $company !== null) {
        $p = flow_person_by_name($who, null);
    }
    return $p ? (string) (flow_normalize_person_email($p['email'] ?? '') ?? '') : '';
}

/**
 * Brevlådan för den person som kundens katalog pekar ut med nyckeln (värdet är [namn, bolag], t.ex. branch_contact_person).
 * Kund utan nyckel, eller utan personen, får tom sträng, samma som flow_gp_person_email när personen saknas.
 */
function flow_gp_catalog_person_email(string $key): string
{
    $p = function_exists('flow_customer_catalog') ? flow_customer_catalog($key) : null;
    if (!is_array($p) || !isset($p[0], $p[1]) || !is_string($p[0]) || !is_string($p[1])) {
        return '';
    }

    return flow_gp_person_email($p[0], $p[1]);
}

/** Person-id för katalognyckeln [namn, bolag] (t.ex. branch_contact_person). Kund utan nyckel: ''. */
function flow_gp_catalog_person_name(string $key): string
{
    $p = function_exists('flow_customer_catalog') ? flow_customer_catalog($key) : null;

    return is_array($p) && is_string($p[0] ?? null) ? $p[0] : '';
}

/**
 * Ansvarig för Filial-ärendena i inkorgsreglerna: Filial-jobbets ägare, sedan katalogens Filial-person, annars neutralt ord.
 * Tomt i kundens katalog ger «ansvarig» (ingen personlig reserv i kärnan).
 */
function flow_inkorg_branch_owner_label(string $job = 'laddbox'): string
{
    $name = function_exists('flow_branch_hs_owner_name') ? flow_branch_hs_owner_name($job) : '';
    if ($name === '') {
        $name = flow_gp_catalog_person_name('branch_contact_person');
    }

    return $name !== '' ? $name : 'ansvarig';
}

/** Sol-personen i bolaget (katalognyckeln sol_person). Kund utan nyckel eller bolag: ''. */
function flow_gp_catalog_sol_person(string $company): string
{
    $m = function_exists('flow_customer_catalog') ? flow_customer_catalog('sol_person') : null;
    $pid = is_array($m) ? ($m[$company] ?? null) : null;

    return is_string($pid) ? $pid : '';
}

/** Avsändarnamnet «Kim, Demo Energi Filial» för bolaget. Utan katalognamnet (branch_contact_person) bara bolagsnamnet. */
function flow_gp_catalog_sender_name(string $company): string
{
    $name = flow_gp_catalog_person_name('branch_contact_person');
    $company = flow_company_name($company);

    return $name !== '' ? $name . ', ' . $company : $company;
}

/** Läser åtkomst per brevlåda (inget skrivs). code 200 = OK, 403 = policy/behörighet saknas. */
function flow_gp_probe(): array
{
    $rows = [];
    foreach (flow_gp_staff_emails() as $e => $info) {
        $u = 'users/' . rawurlencode($e);
        $mail = flow_graph_api('GET', $u . '/mailFolders/sentitems?$select=id');
        $cal = flow_graph_api('GET', $u . '/calendar?$select=id');
        $rows[] = ['email' => $e, 'name' => $info['name'], 'company' => $info['company'], 'mail' => (int) $mail['code'], 'calendar' => (int) $cal['code']];
    }
    return [
        'ok' => true,
        'ai_key_present' => function_exists('flow_auto_ai_key_present') && flow_auto_ai_key_present(),
        'flags' => ['graph_person_mail' => flow_gp_flag('graph_person_mail'), 'graph_person_calendar' => flow_gp_flag('graph_person_calendar')],
        'mailboxes' => $rows,
    ];
}

/**
 * Hook inbox.gp_sent. Senaste N mejlen i Skickat för en vitlistad personbrevlåda.
 * N är 1–10, standard 10. Bara ämne, till, sentDateTime och bilagenamn.
 * body_check=1 hämtar brödtexten med GET och svarar med flaggor och antal, aldrig texten.
 * Samma token som inbox.gp_probe. Bara GET. Brödtext och bilageinnehåll kopieras inte.
 */
function flow_gp_sent(array $in): array
{
    $email = flow_gp_sent_mailbox($in);
    if ($email === '') {
        return ['ok' => false, 'error' => 'Okänd personbrevlåda.'];
    }
    $n = flow_gp_sent_limit($in);
    $check = flow_gp_sent_wants_body_check($in);
    $list = flow_graph_api('GET', 'users/' . rawurlencode($email) . '/mailFolders/sentitems/messages?$top=' . $n . '&$orderby=sentDateTime%20desc&$select=id,subject,toRecipients,sentDateTime,hasAttachments');
    if ((int) $list['code'] !== 200) {
        return ['ok' => false, 'error' => 'graph ' . (int) $list['code'], 'mailbox' => $email];
    }
    $messages = [];
    $counts = ['has_helpscout_link' => 0, 'has_kundens_fraga' => 0, 'has_internal_marker' => 0];
    foreach (array_slice(array_values(array_filter((array) ($list['body']['value'] ?? []), 'is_array')), 0, $n) as $m) {
        $id = trim((string) ($m['id'] ?? ''));
        $names = [];
        $has = array_key_exists('hasAttachments', $m) ? !empty($m['hasAttachments']) : true;
        if ($has) {
            if ($id === '') {
                return ['ok' => false, 'error' => 'graph 0', 'mailbox' => $email];
            }
            $att = flow_graph_api('GET', 'users/' . rawurlencode($email) . '/messages/' . rawurlencode($id) . '/attachments?$select=name');
            if ((int) $att['code'] !== 200) {
                return ['ok' => false, 'error' => 'graph ' . (int) $att['code'], 'mailbox' => $email];
            }
            foreach ((array) ($att['body']['value'] ?? []) as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $name = trim((string) ($a['name'] ?? ''));
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }
        $to = [];
        foreach ((array) ($m['toRecipients'] ?? []) as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $addr = trim((string) ($rec['emailAddress']['address'] ?? ''));
            if ($addr !== '') {
                $to[] = $addr;
            }
        }
        $row = [
            'subject' => (string) ($m['subject'] ?? ''),
            'to' => $to,
            'sentDateTime' => (string) ($m['sentDateTime'] ?? ''),
            'attachments' => $names,
        ];
        if ($check) {
            if ($id === '') {
                return ['ok' => false, 'error' => 'graph 0', 'mailbox' => $email];
            }
            $got = flow_gp_sent_fetch_body($email, $id);
            if ((int) ($got['code'] ?? 0) !== 200) {
                return ['ok' => false, 'error' => 'graph ' . (int) ($got['code'] ?? 0), 'mailbox' => $email];
            }
            $flags = flow_gp_sent_body_flags(flow_gp_sent_body_content($got['body'] ?? null));
            foreach ($flags as $key => $on) {
                $row[$key] = $on;
                if ($on) {
                    $counts[$key]++;
                }
            }
        }
        $messages[] = $row;
    }
    $out = ['ok' => true, 'mailbox' => $email, 'n' => $n, 'messages' => $messages];
    if ($check) {
        $out['body_check'] = 1;
        $out['counts'] = $counts;
    }
    return $out;
}

function flow_gp_sent_wants_body_check(array $in): bool
{
    if (!array_key_exists('body_check', $in)) {
        return false;
    }
    $value = $in['body_check'];
    return $value === 1 || $value === '1' || $value === true;
}

/** Bara GET av brödtexten. Inget skrivs till brevlådan. */
function flow_gp_sent_fetch_body(string $email, string $id): array
{
    return flow_graph_api(
        'GET',
        'users/' . rawurlencode($email) . '/messages/' . rawurlencode($id) . '?$select=body',
        null,
        ['Prefer: outlook.body-content-type="text"']
    );
}

function flow_gp_sent_body_content(mixed $payload): string
{
    if (!is_array($payload)) {
        return '';
    }
    $body = $payload['body'] ?? '';
    if (is_string($body)) {
        return $body;
    }
    if (!is_array($body)) {
        return '';
    }
    return (string) ($body['content'] ?? '');
}

/** @return array{has_helpscout_link: bool, has_kundens_fraga: bool, has_internal_marker: bool} */
function flow_gp_sent_body_flags(string $content): array
{
    $decoded = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags($decoded)) ?? $decoded);
    return [
        'has_helpscout_link' => stripos($content, 'helpscout.net') !== false || stripos($decoded, 'helpscout.net') !== false,
        'has_kundens_fraga' => preg_match('/kundens\s+fråga/iu', $text) === 1,
        'has_internal_marker' => preg_match('/HS\s*:/iu', $decoded) === 1 || preg_match('/\bUtkast\b/iu', $text) === 1,
    ];
}

function flow_gp_sent_mailbox(array $in): string
{
    $raw = $in['mailbox'] ?? '';
    if (!is_string($raw)) {
        return '';
    }
    $email = flow_normalize_person_email($raw) ?? '';
    return $email !== '' && isset(flow_gp_staff_emails()[$email]) ? $email : '';
}

function flow_gp_sent_limit(array $in): int
{
    if (!array_key_exists('n', $in) || $in['n'] === '' || $in['n'] === null) {
        return 10;
    }
    $n = $in['n'];
    $ok = is_int($n) || (is_string($n) && preg_match('/^[1-9]\d*$/', $n) === 1);
    $i = $ok ? (int) $n : 0;
    if (!$ok || $i < 1 || $i > 10) {
        throw new InvalidArgumentException('n ska vara ett heltal mellan 1 och 10.');
    }
    return $i;
}

/** Bygger ett Graph-meddelande (HTML) med bilagor. */
function flow_gp_message(string $to, string $subject, string $html, array $attachments, array $cc = []): array
{
    $msg = [
        'subject' => $subject,
        'body' => ['contentType' => 'HTML', 'content' => $html],
        'toRecipients' => flow_graph_recips([$to]),
    ];
    if ($cc) {
        $msg['ccRecipients'] = flow_graph_recips($cc);
    }
    $files = flow_outbound_graph_attachments($attachments);
    if ($files) {
        $msg['attachments'] = $files;
    }
    return $msg;
}

/**
 * Skickar från personens egen brevlåda (sparas i personens Skickat) och slår upp det skickade mejlet.
 * @return array{ok: bool, error?: string, from?: string, graph_id?: string, conversation_id?: string, message_id?: string, ref?: string, via?: string}
 */
function flow_gp_send(string $email, string $to, string $subject, string $html, array $attachments = [], array $cc = [], array $opts = []): array
{
    // Spelas en köad rad upp har bilagorna bara referens: bygg om till bytes, annars skickas inget.
    $rebuilt = flow_mail_att_rebuild($attachments);
    if (!$rebuilt['ok']) {
        return ['ok' => false, 'error' => 'bilagan ' . $rebuilt['file'] . ' kunde inte byggas om'];
    }
    $attachments = $rebuilt['atts'];
    if (function_exists('flow_test_lead_take_mail')) {
        $mail = flow_test_lead_take_mail($to, $cc, $opts);
        if (!empty($mail['block_to'])) {
            return ['ok' => false, 'error' => 'test lead', 'skipped' => true, 'reason' => 'testlead'];
        }
        $cc = $mail['cc'];
        $opts = $mail['opts'];
    }
    if (function_exists('flow_lead_refuse_send')) {
        $why = flow_lead_refuse_send($to, $cc, 'graph-person');
        if ($why !== '') {
            return ['ok' => false, 'error' => $why];
        }
    }
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return ['ok' => false, 'error' => 'omklassning skickar inte'];
    }
    if (function_exists('flow_outbound_seller_blocked')) {
        $blocked = flow_outbound_seller_blocked($to, $cc, $opts);
        if ($blocked !== '') {
            return ['ok' => false, 'error' => $blocked];
        }
    }
    $email = flow_normalize_person_email($email) ?? '';
    if ($email === '' || !isset(flow_gp_staff_emails()[$email])) {
        return ['ok' => false, 'error' => 'Okänd personbrevlåda.'];
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Fel mottagare.'];
    }
    $to = function_exists('flow_demo_open_email_to') ? flow_demo_open_email_to($to) : $to; // demogäst: sink, före gaten och kön
    $cc = function_exists('flow_demo_open_email_cc') ? flow_demo_open_email_cc($cc) : $cc;
    $gate = ['action' => 'send', 'inner' => true, 'manual_pending' => false, 'ticket' => ''];
    if (function_exists('send_guard_check')) {
        $gate = flow_send_guard_gate('email', $to, $html, [
            'template' => (string) ($opts['guard_template'] ?? 'email'),
            'mode' => (string) ($opts['guard_mode'] ?? 'auto'),
            'via' => (string) ($opts['guard_via'] ?? ''),
            'actor' => (string) ($opts['guard_actor'] ?? ''),
            'body_hash' => (string) ($opts['guard_body_hash'] ?? ''),
            'handler' => 'gp_send',
            'job' => flow_mail_att_strip_job('gp_send', [
                'email' => $email,
                'to' => $to,
                'subject' => $subject,
                'html' => $html,
                'attachments' => $attachments,
                'cc' => $cc,
                'opts' => $opts,
            ]),
        ]);
        if (($gate['action'] ?? '') === 'stop') {
            $stopped = $gate['result'] ?? null;
            return is_array($stopped) ? $stopped : ['ok' => false, 'error' => 'Automatiska utskick är stoppade.'];
        }
    }
    try {
    $msg = flow_gp_message($to, $subject, $html, $attachments, $cc);
    if (!empty($opts['strip_cc'])) {
        $msg['ccRecipients'] = flow_graph_recips($cc);
    }
    $replyTo = trim((string) ($opts['reply_to'] ?? ''));
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $replyName = trim((string) ($opts['reply_to_name'] ?? ''));
        $addr = ['address' => $replyTo];
        if ($replyName !== '') {
            $addr['name'] = $replyName;
        }
        $msg['replyTo'] = [['emailAddress' => $addr]];
    }
    $ref = bin2hex(random_bytes(8));
    $msg['internetMessageHeaders'] = [flow_ext_ref_header($ref)];
    $u = 'users/' . rawurlencode($email);
    $replyId = trim((string) ($opts['reply_to_graph_id'] ?? ''));
    $irt = trim((string) ($opts['in_reply_to'] ?? ''), '<> ');
    $r = ['code' => 0];
    $replied = false;
    if ($replyId !== '') {
        $rm = $msg;
        if (empty($opts['keep_subject'])) {
            unset($rm['subject']);
        }
        $r = flow_graph_api('POST', $u . '/messages/' . rawurlencode($replyId) . '/reply', ['message' => $rm]);
        $replied = (int) ($r['code'] ?? 0) === 202;
        if (!$replied && function_exists('flow_graph_reply_uncertain') && flow_graph_reply_uncertain($r)) {
            $fail = function_exists('flow_graph_reply_uncertain_fail')
                ? flow_graph_reply_uncertain_fail($r)
                : ['ok' => false, 'error' => 'graph ' . (int) ($r['code'] ?? 0), 'transport' => true];

            return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $fail) : $fail;
        }
    }
    if (!$replied) {
        if ($irt !== '') {
            $msg['singleValueExtendedProperties'] = [[
                'id' => 'String 0x1042',
                'value' => '<' . $irt . '>',
            ]];
        }
        $r = flow_graph_api('POST', $u . '/sendMail', ['message' => $msg, 'saveToSentItems' => true]);
        if ((int) $r['code'] !== 202) {
            $fail = ['ok' => false, 'error' => 'graph ' . (int) $r['code']];
            if (!empty($r['blocked'])) {
                $fail['blocked'] = true;
            }

            return $fail;
        }
    }
    $out = ['ok' => true, 'via' => 'graph-person', 'from' => $email, 'graph_id' => '', 'conversation_id' => '', 'message_id' => '', 'ref' => $ref, 'replied' => $replied];
    $q = $u . '/mailFolders/sentitems/messages?$top=15&$orderby=sentDateTime%20desc&$select=id,subject,conversationId,internetMessageId,internetMessageHeaders';
    for ($i = 0; $i < 4; $i++) {
        if (function_exists('flow_auto_quote_web_budget_active') && flow_auto_quote_web_budget_active() && flow_auto_quote_web_remaining_seconds() < 2) {
            break;
        }
        if ($i > 0 && empty($GLOBALS['_FLOW_GRAPH_HTTP'])) {
            // I tick/cron väntar vi inte: mejlet är redan skickat, bara uppslaget i Skickat missar (som inkorg_outbound).
            if ((function_exists('flow_quote_drain_tick_deadline') && flow_quote_drain_tick_deadline() !== null) || !empty($GLOBALS['_FLOW_TICK'])) {
                break;
            }
            $pauseStarted = hrtime(true);
            usleep(1500000);
            if (function_exists('flow_resend_profile_add')) {
                flow_resend_profile_add('graph', (int) round((hrtime(true) - $pauseStarted) / 1e6));
            }
        }
        foreach ((array) (flow_graph_api('GET', $q)['body']['value'] ?? []) as $m) {
            foreach ((array) ($m['internetMessageHeaders'] ?? []) as $h) {
                if (flow_ext_ref_header_match([$h], $ref)) {
                    $out['graph_id'] = (string) ($m['id'] ?? '');
                    $out['conversation_id'] = (string) ($m['conversationId'] ?? '');
                    $out['message_id'] = trim((string) ($m['internetMessageId'] ?? ''), '<> ');
                    $out['in_sent_items'] = true;
                    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
                }
            }
        }
    }
    return function_exists('flow_send_guard_mark') ? flow_send_guard_mark($gate, $out) : $out;
    } finally {
        if (function_exists('flow_send_guard_release')) {
            flow_send_guard_release($gate);
        }
    }
}

/** Utkast i personens egen brevlåda (Utkast-mappen). Skickar inget. */
function flow_gp_create_draft(string $email, string $to, string $subject, string $html, array $attachments = []): array
{
    $email = flow_normalize_person_email($email) ?? '';
    if ($email === '' || !isset(flow_gp_staff_emails()[$email])) {
        return ['ok' => false, 'error' => 'Okänd personbrevlåda.'];
    }
    $r = flow_graph_api('POST', 'users/' . rawurlencode($email) . '/messages', flow_gp_message($to, $subject, $html, $attachments));
    $id = (string) ($r['body']['id'] ?? '');
    return (int) $r['code'] === 201 && $id !== '' ? ['ok' => true, 'id' => $id, 'from' => $email] : ['ok' => false, 'error' => 'graph ' . (int) $r['code']];
}

/* ---------- Kalender ---------- */

function flow_gp_tz(): string
{
    return defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm';
}

/** Upptagna tider i personens kalender (calendarView). */
function flow_gp_busy_events(string $email, DateTimeImmutable $from, DateTimeImmutable $to): array
{
    $tz = new DateTimeZone(flow_gp_tz());
    $q = 'users/' . rawurlencode($email) . '/calendarView?startDateTime=' . rawurlencode($from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'))
        . '&endDateTime=' . rawurlencode($to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'))
        . '&$top=200&$select=start,end,isCancelled,showAs,isAllDay';
    $r = flow_graph_api('GET', $q, null, ['Prefer: outlook.timezone="UTC"']);
    if ((int) $r['code'] !== 200) {
        return [];
    }
    $fromSql = $from->setTimezone($tz)->format('Y-m-d H:i:s');
    $toSql = $to->setTimezone($tz)->format('Y-m-d H:i:s');
    $out = [];
    foreach ((array) ($r['body']['value'] ?? []) as $ev) {
        if (!empty($ev['isCancelled']) || in_array(strtolower((string) ($ev['showAs'] ?? '')), ['free', 'workingelsewhere'], true)) {
            continue;
        }
        try {
            $s = (new DateTimeImmutable((string) ($ev['start']['dateTime'] ?? ''), new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d H:i:s');
            $e = (new DateTimeImmutable((string) ($ev['end']['dateTime'] ?? ''), new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            continue;
        }
        if ($e <= $s || $e <= $fromSql || $s >= $toSql) {
            continue;
        }
        $out[] = ['starts_at' => $s, 'ends_at' => $e];
    }
    return $out;
}

function flow_gp_events_path(): string
{
    return flow_data_dir() . '/graph-person-events.json';
}

/**
 * Kundfälten på en kopia. Resursens e-post rörs inte. Flaggan av lämnar raden.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_gp_shown_booking(array $row): array
{
    if (!function_exists('flow_contacts_sole_paint_booking')) {
        return $row;
    }

    return flow_contacts_sole_paint_booking($row);
}

function flow_gp_redact_pnr(string $text): string
{
    if (function_exists('flow_inkorg_text_hide_pnr')) {
        return flow_inkorg_text_hide_pnr($text);
    }
    $text = preg_replace('/(?<!\d)(?:(?:19|20)\d{6}[-+]?\d{4}|\d{6}[-+]\d{4})(?!\d)/', '', $text) ?? $text;

    return $text;
}

function flow_gp_keep_text(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    return trim(flow_gp_redact_pnr($text));
}

function flow_gp_booking_purchase(array $row): ?array
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    // Redan inläst lista (JSON-fixtur eller cache) slås utan SQL.
    // Annars SQL: en rad via booking_id-kartan. Hela ordertabellen läses inte.
    if (
        array_key_exists('_FLOW_PURCHASE_LIST', $GLOBALS)
        && is_array($GLOBALS['_FLOW_PURCHASE_LIST'])
        && function_exists('flow_purchase_by_booking')
    ) {
        try {
            $purchase = flow_purchase_by_booking($id);

            return is_array($purchase) ? $purchase : null;
        } catch (Throwable) {
            return null;
        }
    }
    $sql = function_exists('flow_purchase_sql_live') ? flow_purchase_sql_live() : null;
    if ($sql instanceof PDO) {
        if (!function_exists('flow_purchase_booking_ids') || !function_exists('flow_purchase_get')) {
            return null;
        }
        try {
            $map = flow_purchase_booking_ids();
            $reminderId = (int) ($map[$id] ?? 0);
            if ($reminderId <= 0) {
                return null;
            }
            $purchase = flow_purchase_get($reminderId);

            return is_array($purchase) ? $purchase : null;
        } catch (Throwable) {
            return null;
        }
    }
    if (!function_exists('flow_purchase_by_booking')) {
        return null;
    }
    try {
        $purchase = flow_purchase_by_booking($id);

        return is_array($purchase) ? $purchase : null;
    } catch (Throwable) {
        return null;
    }
}

function flow_gp_reminder_by_booking(FlowStore $store, int $bookingId): ?array
{
    if ($bookingId <= 0) {
        return null;
    }
    if ($store instanceof FlowPdoStore) {
        $stmt = ReminderRepository::prepare($store->pdo(), 'r33acf9a201');
        $stmt->execute([flow_tenant_param(), $bookingId]);
        $found = $stmt->fetch();
        if (is_array($found) && function_exists('flow_hydrate_reminder')) {
            return flow_hydrate_reminder($found);
        }

        return null;
    }
    $open = $store->findOpenReminderByBooking($bookingId);

    return is_array($open) ? $open : null;
}

function flow_gp_booking_reminder(array $row, ?array $purchase): ?array
{
    $store = null;
    if (function_exists('flow_store')) {
        try {
            $store = flow_store();
        } catch (Throwable) {
            $store = null;
        }
    }
    if (!$store instanceof FlowStore) {
        return null;
    }
    if (is_array($purchase) && function_exists('flow_get_reminder')) {
        $reminder = flow_get_reminder($store, (int) ($purchase['reminder_id'] ?? 0));
        if (is_array($reminder)) {
            return $reminder;
        }
    }
    $linked = flow_gp_reminder_by_booking($store, (int) ($row['id'] ?? 0));

    return is_array($linked) ? $linked : null;
}

/** @param array{street?:string,postnummer?:string,place?:string} $lines */
function flow_gp_format_address_lines(array $lines): string
{
    $street = trim((string) ($lines['street'] ?? ''));
    $post = trim((string) ($lines['postnummer'] ?? ''));
    $place = trim((string) ($lines['place'] ?? ''));
    $tail = trim($post . ($place !== '' ? ' ' . $place : ''));
    if ($street === '') {
        return $tail;
    }
    if ($tail === '') {
        return $street;
    }
    $folded = function_exists('mb_strtolower') ? mb_strtolower($street, 'UTF-8') : strtolower($street);
    $tailFold = function_exists('mb_strtolower') ? mb_strtolower($tail, 'UTF-8') : strtolower($tail);
    if ($tailFold !== '' && str_contains($folded, $tailFold)) {
        return $street;
    }

    return $street . ', ' . $tail;
}

function flow_gp_order_visit_address(array $purchase): string
{
    if (!function_exists('flow_ordrar_status_address_stored')) {
        return '';
    }

    return flow_gp_keep_text(flow_gp_format_address_lines(flow_ordrar_status_address_stored($purchase)));
}

/** Kontaktens visning. Flaggan av ger null. */
function flow_gp_contact_view(array $row): ?array
{
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole()) {
        return null;
    }
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '' || !function_exists('flow_contacts_sole_linked_contact') || !function_exists('flow_contacts_sole_view_from_contact')) {
        return null;
    }
    $contact = flow_contacts_sole_linked_contact($id);
    if (!is_array($contact)) {
        return null;
    }

    return flow_contacts_sole_view_from_contact($contact);
}

/** Besöksadress: kontakten först, sedan ordern, bokningen och påminnelsen. */
function flow_gp_visit_address(array $row): string
{
    $view = flow_gp_contact_view($row);
    if (is_array($view)) {
        $fromContact = flow_gp_keep_text((string) ($view['display'] ?? ''));
        if ($fromContact !== '') {
            return $fromContact;
        }
    }
    $purchase = flow_gp_booking_purchase($row);
    if (is_array($purchase)) {
        $fromOrder = flow_gp_order_visit_address($purchase);
        if ($fromOrder !== '') {
            return $fromOrder;
        }
    }
    $shown = flow_gp_shown_booking($row);
    $fromBooking = flow_gp_keep_text((string) ($shown['address'] ?? ''));
    if ($fromBooking === '') {
        $fromBooking = flow_gp_keep_text((string) ($row['address'] ?? ''));
    }
    if ($fromBooking !== '') {
        return $fromBooking;
    }
    $reminder = flow_gp_booking_reminder($row, $purchase);
    if (!is_array($reminder)) {
        return '';
    }
    if (function_exists('flow_reminder_shown_customer')) {
        $view = flow_reminder_shown_customer($reminder);
        $display = flow_gp_keep_text((string) ($view['display'] ?? ''));
        if ($display !== '') {
            return $display;
        }
    }

    return flow_gp_keep_text((string) ($reminder['address'] ?? ''));
}

function flow_gp_event_phone(array $row, array $shown, ?array $purchase, ?array $reminder): string
{
    $view = flow_gp_contact_view($row);
    $candidates = [
        is_array($view) ? ($view['phone'] ?? '') : '',
        $shown['phone'] ?? '',
        $row['phone'] ?? '',
        is_array($purchase) ? ($purchase['phone'] ?? '') : '',
        is_array($reminder) ? ($reminder['phone'] ?? '') : '',
    ];
    foreach ($candidates as $candidate) {
        $phone = function_exists('flow_normalize_booking_phone')
            ? (flow_normalize_booking_phone($candidate) ?? '')
            : '';
        if ($phone === '') {
            $phone = trim((string) $candidate);
        }
        if ($phone !== '') {
            return flow_gp_keep_text($phone);
        }
    }

    return '';
}

function flow_gp_event_email(array $row, array $shown, ?array $purchase, ?array $reminder): string
{
    $view = flow_gp_contact_view($row);
    $candidates = [
        is_array($view) ? ($view['email'] ?? '') : '',
        $shown['email'] ?? '',
        $row['email'] ?? '',
        is_array($purchase) ? ($purchase['email'] ?? '') : '',
        is_array($reminder) ? ($reminder['email'] ?? '') : '',
    ];
    foreach ($candidates as $candidate) {
        $email = trim((string) $candidate);
        if ($email !== '' && str_contains($email, '@')) {
            return $email;
        }
    }

    return '';
}

function flow_gp_install_text(?array $purchase): string
{
    if (!is_array($purchase)) {
        return '';
    }
    $what = function_exists('flow_ordrar_install_what')
        ? flow_ordrar_install_what($purchase)
        : trim((string) ($purchase['install_what'] ?? ''));
    $note = function_exists('flow_ordrar_install_note')
        ? flow_ordrar_install_note($purchase)
        : trim((string) ($purchase['install_note'] ?? ''));
    $what = flow_gp_keep_text($what);
    $note = flow_gp_keep_text($note);
    if ($what !== '' && $note !== '' && $what !== $note) {
        return $what . "\n\n" . $note;
    }

    return $what !== '' ? $what : $note;
}

function flow_gp_reminder_text(?array $reminder, array $row): string
{
    $text = '';
    if (is_array($reminder) && function_exists('flow_reminder_notes_text')) {
        $text = flow_reminder_notes_text($reminder);
    }
    if ($text === '') {
        $text = trim((string) ($row['reminder_note'] ?? ''));
    }

    return flow_gp_keep_text($text);
}

/** Hela kundtexten för sol, batteri, elbilsladdare och service. Skickar inget. */
function flow_gp_customer_letter(array $row): string
{
    $row = flow_gp_shown_booking($row);
    $job = function_exists('flow_booking_job_type') ? flow_booking_job_type($row) : trim((string) ($row['job_type'] ?? ''));
    try {
        $text = match ($job) {
            'laddbox' => function_exists('flow_email_laddbox_text') ? flow_email_laddbox_text($row) : '',
            'batteri' => function_exists('flow_email_batteri_text') ? flow_email_batteri_text($row) : '',
            'sol' => function_exists('flow_email_sol_text') ? flow_email_sol_text($row) : '',
            default => function_exists('flow_email_text') ? flow_email_text($row) : '',
        };
    } catch (Throwable) {
        $text = '';
    }

    return flow_gp_keep_text($text);
}

function flow_gp_join_blocks(array $parts): string
{
    $out = [];
    $seen = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($part, 'UTF-8') : strtolower($part);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $part;
    }

    return implode("\n\n", $out);
}

function flow_gp_event_title(array $row): string
{
    $row = flow_gp_shown_booking($row);
    $visit = flow_gp_visit_address($row);
    if ($visit !== '') {
        $row['address'] = $visit;
    }
    $job = function_exists('flow_job_types_label')
        ? flow_job_types_label($row)
        : '';
    if ($job === '') {
        $key = (string) ($row['job_type'] ?? '');
        if ($key !== '' && isset(flow_job_types()[$key])) {
            $job = flow_job_types()[$key];
        }
    }
    $address = trim((string) ($row['address'] ?? ''));
    $customer = trim((string) ($row['customer_name'] ?? ''));
    $parts = array_values(array_filter([$job, $address, $customer], static fn(string $part): bool => $part !== ''));
    return $parts !== [] ? implode(', ', $parts) : 'FLOW';
}

function flow_gp_event_location(array $row): string
{
    return flow_gp_visit_address($row);
}

function flow_gp_contact_section(array $row): string
{
    $row = flow_gp_shown_booking($row);
    $phone = function_exists('flow_normalize_booking_phone')
        ? (flow_normalize_booking_phone($row['phone'] ?? null) ?? '')
        : trim((string) ($row['phone'] ?? ''));
    $lines = [];
    foreach ([
        trim((string) ($row['customer_name'] ?? '')),
        trim($phone),
        trim((string) ($row['email'] ?? '')),
        trim((string) ($row['address'] ?? '')),
    ] as $line) {
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    return implode("\n", $lines);
}

function flow_gp_event_description(array $row): string
{
    $shown = flow_gp_shown_booking($row);
    $purchase = flow_gp_booking_purchase($row);
    $reminder = flow_gp_booking_reminder($row, $purchase);
    $sections = [];
    $address = flow_gp_visit_address($row);
    if ($address !== '') {
        $sections[] = "Besöksadress\n" . $address;
    }
    $phone = flow_gp_event_phone($row, $shown, $purchase, $reminder);
    if ($phone !== '') {
        $sections[] = "Telefon\n" . $phone;
    }
    $email = flow_gp_event_email($row, $shown, $purchase, $reminder);
    if ($email !== '') {
        $sections[] = "E-post\n" . $email;
    }
    $install = flow_gp_install_text($purchase);
    if ($install !== '') {
        $sections[] = "Installation\n" . $install;
    }
    $reminderText = flow_gp_join_blocks([
        flow_gp_reminder_text($reminder, $row),
        flow_gp_customer_letter($shown),
    ]);
    if ($reminderText !== '') {
        $sections[] = "Påminnelse\n" . $reminderText;
    }

    return implode("\n\n", $sections);
}

/**
 * Bara plats och brödtext. Ingen rubrik, ingen tid, inga deltagare.
 *
 * @return array<string, mixed>
 */
function flow_gp_event_detail_patch(array $row): array
{
    $patch = [];
    $loc = flow_gp_event_location($row);
    if ($loc !== '') {
        $patch['location'] = ['displayName' => $loc];
    }
    $desc = flow_gp_event_description($row);
    if ($desc !== '') {
        $patch['body'] = ['contentType' => 'Text', 'content' => $desc];
    }

    return $patch;
}

/** PATCH av plats och brödtext. sendUpdates=none. Rör inte tid eller deltagare. */
function flow_gp_patch_event_details(string $email, string $eventId, array $row): bool
{
    $email = function_exists('flow_normalize_person_email') ? (flow_normalize_person_email($email) ?? '') : trim($email);
    $eventId = trim($eventId);
    if ($email === '' || $eventId === '') {
        return false;
    }
    $patch = flow_gp_event_detail_patch($row);
    foreach (array_keys($patch) as $key) {
        if ($key !== 'location' && $key !== 'body') {
            return false;
        }
    }
    if ($patch === [] || isset($patch['subject']) || isset($patch['start']) || isset($patch['end']) || isset($patch['attendees'])) {
        return false;
    }
    $path = 'users/' . rawurlencode($email) . '/events/' . rawurlencode($eventId) . '?sendUpdates=none';
    $r = flow_graph_api('PATCH', $path, $patch);
    if ((int) ($r['code'] ?? 0) === 200) {
        return true;
    }
    flow_gp_log_graph('detaljer', $r, (int) ($row['id'] ?? 0));

    return false;
}

function flow_gp_event_body(array $row): array
{
    $tz = flow_gp_tz();
    $s = new DateTimeImmutable((string) $row['starts_at'], new DateTimeZone($tz));
    $e = new DateTimeImmutable((string) $row['ends_at'], new DateTimeZone($tz));
    $allDay = function_exists('flow_booking_is_all_day') && flow_booking_is_all_day((string) $row['starts_at'], (string) $row['ends_at']);
    $b = [
        'subject' => flow_gp_event_title($row),
        'showAs' => 'busy',
        'isAllDay' => $allDay,
        'start' => ['dateTime' => $allDay ? $s->format('Y-m-d\T00:00:00') : $s->format('Y-m-d\TH:i:s'), 'timeZone' => $tz],
        'end' => ['dateTime' => $allDay ? $e->format('Y-m-d\T00:00:00') : $e->format('Y-m-d\TH:i:s'), 'timeZone' => $tz],
        'isReminderOn' => false,
        'attendees' => [],
    ];
    $loc = flow_gp_event_location($row);
    if ($loc !== '') {
        $b['location'] = ['displayName' => $loc];
    }
    $desc = flow_gp_event_description($row);
    if ($desc !== '') {
        $b['body'] = ['contentType' => 'Text', 'content' => $desc];
    }
    return $b;
}

/** Riktigt Graph-fel. Okonfigurerat och blockerad sidvisning är tysta. */
function flow_gp_graph_failed(array $r): bool
{
    if (!empty($r['blocked'])) {
        return false;
    }
    $code = (int) ($r['code'] ?? 0);
    if (in_array($code, [200, 201, 204], true)) {
        return false;
    }
    $msg = (string) ($r['body']['error']['message'] ?? '');
    if ($code === 0 && $msg === 'Graph ej konfigurerat.') {
        return false;
    }
    return true;
}

function flow_gp_log_graph(string $what, array $r, int $bookingId = 0): void
{
    if (!flow_gp_graph_failed($r) || !function_exists('flow_log_app_error')) {
        return;
    }
    $msg = trim(str_replace(["\r", "\n"], ' ', (string) ($r['body']['error']['message'] ?? '')));
    if (function_exists('flow_log_mask_text')) {
        $msg = trim(flow_log_mask_text($msg));
    }
    if (function_exists('mb_substr')) {
        $msg = mb_substr($msg, 0, 180, 'UTF-8');
    } else {
        $msg = substr($msg, 0, 180);
    }
    $line = 'Outlook ' . $what . ' graph ' . (int) ($r['code'] ?? 0);
    if ($msg !== '') {
        $line .= ': ' . $msg;
    }
    if ($bookingId > 0) {
        $line .= ' bokning ' . $bookingId;
    }
    if (function_exists('flow_graph_http_note')) {
        $line .= flow_graph_http_note($r);
    }
    flow_log_app_error('calendar', $line);
}

function flow_gp_upsert_event(string $email, array $row): bool
{
    if (function_exists('flow_calendar_test_lead') && flow_calendar_test_lead($row)) {
        if (function_exists('flow_booking_stamp_test')) {
            flow_booking_stamp_test($row);
        }

        return true;
    }
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !function_exists('flow_outlook_event_id')) {
        return false;
    }
    $email = flow_normalize_person_email($email) ?? '';
    if ($email === '') {
        return false;
    }
    $resource = flow_outlook_resource_for_email($row, $email);
    $eid = flow_outlook_event_id($id, $email);
    $u = 'users/' . rawurlencode($email) . '/events';
    $body = flow_gp_event_body($row);
    if ($body['attendees'] !== []) {
        return false;
    }
    if ($eid !== '') {
        $r = flow_graph_api('PATCH', $u . '/' . rawurlencode($eid) . '?sendUpdates=none', $body);
        if ((int) $r['code'] === 200) {
            flow_outlook_event_save($id, $resource, $email, $eid, 'busy');
            return true;
        }
        if ((int) $r['code'] !== 404) {
            flow_gp_log_graph('händelse', $r, $id);
            if (flow_gp_graph_failed($r)) {
                $GLOBALS['_FLOW_GP_SYNC_USER_ERROR'] = true;
            }
            return false;
        }
    }
    $r = flow_graph_api('POST', $u . '?sendUpdates=none', $body);
    $new = (string) ($r['body']['id'] ?? '');
    if ((int) $r['code'] !== 201 || $new === '') {
        flow_gp_log_graph('händelse', $r, $id);
        if (flow_gp_graph_failed($r)) {
            $GLOBALS['_FLOW_GP_SYNC_USER_ERROR'] = true;
        }
        return false;
    }
    flow_outlook_event_save($id, $resource, $email, $new, 'busy');
    return true;
}

function flow_gp_delete_event(string $email, int $bookingId): void
{
    if ($bookingId <= 0 || !function_exists('flow_outlook_event_id')) {
        return;
    }
    $email = flow_normalize_person_email($email) ?? '';
    if ($email === '') {
        return;
    }
    $eid = flow_outlook_event_id($bookingId, $email);
    if ($eid === '') {
        return;
    }
    $r = flow_graph_api('DELETE', 'users/' . rawurlencode($email) . '/events/' . rawurlencode($eid));
    if (in_array((int) $r['code'], [204, 404], true)) {
        flow_outlook_event_delete($bookingId, $email);
        return;
    }
    flow_gp_log_graph('radering', $r, $bookingId);
}

/** Bokning → en händelse per resurs. $keepEmail lämnas orörd (Outlook-ändring som redan lästs). */
function flow_gp_sync_booking(array $row, ?string $keepEmail = null): void
{
    if (function_exists('flow_calendar_test_lead') && flow_calendar_test_lead($row)) {
        if (function_exists('flow_booking_stamp_test')) {
            flow_booking_stamp_test($row);
        }

        return;
    }
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !function_exists('flow_outlook_events_for_booking')) {
        return;
    }
    $company = flow_booking_company($row);
    $want = [];
    if (($row['status'] ?? '') !== 'cancelled') {
        foreach (flow_assignees_from_row($row) as $name) {
            $e = flow_gp_person_email((string) $name, $company);
            if ($e !== '') {
                $want[$e] = (string) $name;
            } elseif (trim((string) $name) !== '' && function_exists('flow_log_app_error')) {
                flow_log_app_error('calendar', 'Bokning ' . $id . ' har en resurs utan brevlåda.');
            }
        }
    }
    $existing = flow_outlook_events_for_booking($id);
    foreach ($existing as $link) {
        $email = (string) ($link['email'] ?? '');
        if ($email !== '' && !isset($want[$email])) {
            flow_gp_delete_event($email, $id);
        }
    }
    foreach ($want as $email => $resource) {
        unset($resource);
        if ($keepEmail !== null && strcasecmp((string) $email, $keepEmail) === 0) {
            continue;
        }
        flow_gp_upsert_event((string) $email, $row);
    }
}

/**
 * Skickar ett väntande leadoffert-utkast i Inkorgen EN gång från produktägarens egen brevlåda,
 * med offert-PDF. Kräver graph_person_mail på. Mottagare = utkastets kundadress (aldrig plattformen).
 */
function flow_gp_send_lead_draft(string $tid, string $draftId, string $author): array
{
    if (!flow_gp_mail_on()) {
        return ['ok' => false, 'error' => 'Personavsändare är inte påslaget.'];
    }
    $t = null;
    if (function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql() && function_exists('flow_inkorg_pdo_store')) {
        $store = flow_inkorg_pdo_store();
        if ($store instanceof FlowPdoInkorgStore) {
            $meta = $store->threadsByIds([$tid])[$tid] ?? null;
            if (is_array($meta)) {
                $t = flow_inkorg_thread_row($tid, $store->findMessagesByThread($tid), $meta);
            }
        }
    }
    if ($t === null) {
        foreach (flow_inkorg_threads() as $x) {
            if ($x['id'] === $tid) {
                $t = $x;
            }
        }
    }
    if (!$t) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    $company = flow_inkorg_thread_company($t);
    $d = null;
    foreach ((array) $t['drafts'] as $x) {
        if (($x['id'] ?? '') === $draftId) {
            $d = $x;
        }
    }
    if (!$d || ($d['source'] ?? '') !== 'lead-offert') {
        return ['ok' => false, 'error' => 'Utkastet finns inte.'];
    }
    if (($d['state'] ?? '') !== 'pending') {
        return ['ok' => false, 'error' => 'Utkastet är redan ' . (string) ($d['state'] ?? '') . '.'];
    }
    $key = (string) ($d['quote_key'] ?? '');
    [$offer] = explode('_', $key . '_');
    $from = flow_gp_owner_email($offer, $company);
    $to = (string) ($d['to'] ?? '');
    if ($from === '' || !filter_var($to, FILTER_VALIDATE_EMAIL) || (function_exists('flow_lead_platform') && flow_lead_platform($to) !== '')) {
        return ['ok' => false, 'error' => 'Saknar avsändare eller kundadress.'];
    }
    // Fynd 29: mallens ämne och egna bilagor när mallen finns (batteri, elbilsladdare). Utan anpassning oförändrat.
    if (!function_exists('flow_offert_mall_id')) {
        require_once __DIR__ . '/offert_mall_redigera.php';
    }
    $mallId = flow_offert_mall_id($key, '');
    $mall = $mallId !== '' ? flow_offert_mall_amne_bilagor($mallId, '', 'Hej,', '') : null;
    $egnaBilagor = $mall !== null && $mall['bilagor'] !== null;
    if ($egnaBilagor) {
        if (!$mall['pdf']) {
            return ['ok' => false, 'error' => 'offert-PDF saknas'];
        }
    } else {
        $pdfBytes = function_exists('flow_notiser_quote_pdf_bytes') ? flow_notiser_quote_pdf_bytes($key) : null;
        $pdf = flow_auto_quote_pdf_file($key);
        if (!is_string($pdfBytes) && !is_file($pdf)) {
            return ['ok' => false, 'error' => 'offert-PDF saknas'];
        }
        if (!is_string($pdfBytes)) {
            $pdfBytes = (string) file_get_contents($pdf);
        }
    }
    $label = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri'][$offer] ?? 'Offert';
    $text = (string) ($d['body'] ?? '');
    $isHtml = str_starts_with(ltrim($text), '<');
    $subject = $key === 'sol_hq' ? 'Solceller med batteri' : 'Offert ' . $label . ' – ' . flow_company_name('hq');
    $html = $isHtml ? $text : flow_auto_quote_html($text, $company, (array) $t['first'], false);
    $atts = $egnaBilagor
        ? $mall['bilagor']
        : [['filename' => flow_auto_pdf_name($key), 'content_type' => 'application/pdf', 'content' => $pdfBytes, 'ref' => ['kind' => 'quote_pdf', 'key' => $key]]];
    if ($mall !== null && $mall['amne_anpassat']) {
        $subject = $mall['subject'];
    }
    // Lås: markera som approved innan utskick så ett dubbelanrop inte skickar två gånger.
    $nonce = bin2hex(random_bytes(6));
    $locked = flow_inkorg_thread_write($tid, function (array $x) use ($draftId, $nonce) {
        foreach ((array) ($x['drafts'] ?? []) as $i => $y) {
            if (($y['id'] ?? '') === $draftId && ($y['state'] ?? '') === 'pending') {
                $x['drafts'][$i]['state'] = 'approved';
                $x['_gp_lock'] = $nonce;
            }
        }
        return $x;
    });
    if ((string) ($locked['_gp_lock'] ?? '') !== $nonce) {
        return ['ok' => false, 'error' => 'Utkastet skickas redan.'];
    }
    $sent = flow_gp_send($from, $to, $subject, $html, $atts);
    flow_inkorg_thread_write($tid, function (array $x) use ($draftId, $sent, $from, $to, $author) {
        unset($x['_gp_lock']);
        foreach ((array) ($x['drafts'] ?? []) as $i => $y) {
            if (($y['id'] ?? '') === $draftId) {
                $x['drafts'][$i]['state'] = !empty($sent['ok']) ? 'sent' : 'pending';
                if (!empty($sent['ok'])) {
                    $x['drafts'][$i] += ['sent' => true, 'sent_at' => date('c'), 'from' => $from, 'via' => 'graph-person', 'approved_by' => $author];
                    $x['status'] = 'closed';
                }
            }
        }
        $x['updated_at'] = date('c');
        return $x;
    });
    if (empty($sent['ok'])) {
        return ['ok' => false, 'error' => (string) ($sent['error'] ?? 'okänt')];
    }
    $fromUsed = trim((string) ($sent['from'] ?? ''));
    if ($fromUsed === '') {
        $fromUsed = $from;
    }
    if (function_exists('flow_quote_send_commit')) {
        $actor = function_exists('flow_inbox_sent_actor') ? flow_inbox_sent_actor('manual', $author) : $author;
        $seed = [];
        $frozen = function_exists('flow_snapshots_should_freeze') && flow_snapshots_should_freeze($t, 'offert');
        if (!$frozen && function_exists('flow_offert_kundblock')) {
            $block = flow_offert_kundblock($t);
            $seed = [
                'name' => (string) ($block['name'] ?? ''),
                'phone' => (string) ($block['phone'] ?? ''),
                'address' => (string) ($block['display'] ?? ''),
            ];
        }
        $party = function_exists('flow_snapshots_quote_party') ? flow_snapshots_quote_party($t, $to, $seed) : [];
        flow_quote_send_commit($tid, $fromUsed, 'manual', $actor, $offer, hash('sha256', "draft\n" . $tid . "\n" . $draftId), 'offert', $party);
    }
    flow_auto_note($tid, 'Offert (' . $label . ') skickad från ' . $fromUsed . ' till ' . $to . '.');
    if (function_exists('flow_notiser_record_send') && function_exists('flow_notiser_quote_notice_id')) {
        $variant = $key === 'sol_hq' && function_exists('flow_auto_sol_variant') ? flow_auto_sol_variant((array) ($t['first'] ?? [])) : '';
        $split = $variant === 'kopt' || $variant === 'eget';
        flow_notiser_record_send(flow_notiser_quote_notice_id($offer, $company, $variant, $split), true, false, '');
    }
    return ['ok' => true, 'from' => $fromUsed, 'to' => $to, 'in_sent_items' => !empty($sent['in_sent_items'])];
}

/**
 * Kalendervågens brevlådor: hela kontorets katalog, Jonathan L/W inräknade.
 *
 * @return list<array<string, mixed>>
 */
function flow_gp_week_people(?string $company): array
{
    $company = function_exists('flow_normalize_company')
        ? (flow_normalize_company($company) ?? (function_exists('flow_selected_company') ? flow_selected_company() : 'hq'))
        : ($company !== null && $company !== '' ? $company : 'hq');
    $rows = function_exists('flow_people') ? flow_people() : [];
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row) || (string) ($row['company'] ?? '') !== $company) {
            continue;
        }
        $out[] = $row;
    }

    return $out;
}

function flow_gp_week_targets(?string $company, ?string $whoFilter): array
{
    $out = [];
    foreach (flow_gp_week_people($company) as $p) {
        $name = (string) ($p['name'] ?? '');
        if ($whoFilter !== null && $whoFilter !== '' && strcasecmp($name, $whoFilter) !== 0 && strcasecmp((string) ($p['id'] ?? ''), $whoFilter) !== 0) {
            continue;
        }
        $email = flow_normalize_person_email($p['email'] ?? '');
        if ($email === null || $name === '') {
            continue;
        }
        $out[] = ['name' => $name, 'email' => $email];
    }

    return $out;
}

/**
 * Sekunder för en synlig vecka. En brevlåda behåller tickens sex sekunder.
 * Flera får tre sekunder var, plus en sekunds marginal, högst sexton.
 */
function flow_gp_week_refresh_seconds(?string $company, ?string $whoFilter): int
{
    $n = count(flow_gp_week_targets($company, $whoFilter));
    if ($n <= 1) {
        return 6;
    }

    return min(16, $n * 3 + 1);
}

/** @return array{seen: list<string>, ok: list<string>, failed: int} */
function flow_gp_week_fetch_names(): array
{
    $seen = [];
    foreach (is_array($GLOBALS['_FLOW_GP_WEEK_SEEN'] ?? null) ? $GLOBALS['_FLOW_GP_WEEK_SEEN'] : [] as $name) {
        $name = (string) $name;
        if ($name !== '' && !in_array($name, $seen, true)) {
            $seen[] = $name;
        }
    }
    $ok = [];
    foreach (is_array($GLOBALS['_FLOW_GP_WEEK_OK_NAMES'] ?? null) ? $GLOBALS['_FLOW_GP_WEEK_OK_NAMES'] : [] as $name) {
        $name = (string) $name;
        if ($name !== '' && in_array($name, $seen, true) && !in_array($name, $ok, true)) {
            $ok[] = $name;
        }
    }

    return ['seen' => $seen, 'ok' => $ok, 'failed' => count($seen) - count($ok)];
}

/**
 * Tidigare händelser följer med bara när visningsnamnet är exakt den brevlåda
 * som försöktes och inte svarade. Andra namn lämnas.
 *
 * @param list<array<string, mixed>> $events
 * @param list<array<string, mixed>> $previous
 * @param list<string> $failedNames
 * @return list<array<string, mixed>>
 */
function flow_gp_week_keep_missed(array $events, array $previous, array $failedNames): array
{
    $failed = array_fill_keys($failedNames, true);
    $ids = [];
    foreach ($events as $event) {
        $id = (string) ($event['event_id'] ?? '');
        if ($id !== '') {
            $ids[$id] = true;
        }
    }
    foreach ($previous as $event) {
        if (!is_array($event)) {
            continue;
        }
        $who = (string) ($event['who'] ?? '');
        if ($who === '' || !isset($failed[$who])) {
            continue;
        }
        $id = (string) ($event['event_id'] ?? '');
        if ($id !== '' && isset($ids[$id])) {
            continue;
        }
        $events[] = $event;
    }

    return $events;
}

/**
 * @param list<array<string, mixed>> $events
 * @param list<array<string, mixed>> $previous
 * @return array{saved: bool, failed: int, partial: bool, events: list<array<string, mixed>>}
 */
function flow_gp_week_store_result(string $key, array $events, array $previous): array
{
    $names = flow_gp_week_fetch_names();
    $ok = array_fill_keys($names['ok'], true);
    $failedNames = [];
    foreach ($names['seen'] as $name) {
        if (!isset($ok[$name])) {
            $failedNames[] = $name;
        }
    }
    $events = flow_gp_week_keep_missed($events, $previous, $failedNames);
    $failed = count($failedNames);
    $saved = function_exists('flow_log_graph_week_put') && flow_log_graph_week_put($key, $events, $failed);

    return ['saved' => $saved, 'failed' => $failed, 'partial' => $failed > 0, 'events' => $events];
}

/** Outlook-händelser i personalens kalendrar för Kalender-vyn. Egna bokningshändelser hoppas över. */
function flow_gp_week_events(DateTimeImmutable $monday, ?string $whoFilter, ?DateTimeImmutable $until = null, ?string $company = null): array
{
    $flowCalGraph = function_exists('flow_calendar_perf_route') && flow_calendar_perf_route() !== '';
    $flowGraphStarted = $flowCalGraph ? microtime(true) : 0.0;
    if ($flowCalGraph) {
        $GLOBALS['_FLOW_CAL_GRAPH'] = 1;
    }
    if ($company === null || $company === '') {
        $company = flow_selected_company();
    } elseif (function_exists('flow_normalize_company')) {
        $company = flow_normalize_company($company) ?? flow_selected_company();
    }
    $GLOBALS['_FLOW_GP_WEEK_OK'] = 0;
    $GLOBALS['_FLOW_GP_WEEK_CUT'] = 0;
    $tz = new DateTimeZone(flow_gp_tz());
    $from = $monday->modify('-1 day')->setTime(0, 0);
    $to = ($until ?? $monday->modify('+5 days'))->modify('+1 day')->setTime(0, 0);
    $weekStart = $monday->setTime(0, 0)->format('Y-m-d H:i:s');
    $weekEnd = ($until ?? $monday->modify('+5 days'))->setTime(0, 0)->format('Y-m-d H:i:s');
    $skip = function_exists('flow_outlook_known_event_ids') ? flow_outlook_known_event_ids() : [];
    $targets = flow_gp_week_targets($company, $whoFilter);
    $GLOBALS['_FLOW_GP_WEEK_SEEN'] = [];
    $GLOBALS['_FLOW_GP_WEEK_OK_NAMES'] = [];
    if (empty($GLOBALS['_FLOW_PDO_HOLD']) && function_exists('flow_pdo_release_if_idle')) {
        flow_pdo_release_if_idle();
    }
    $out = [];
    $total = count($targets);
    foreach ($targets as $index => $target) {
        $name = $target['name'];
        $email = $target['email'];
        if (!flow_gp_week_budget_arm($total - $index)) {
            $GLOBALS['_FLOW_GP_WEEK_CUT'] = 1;
            break;
        }
        $GLOBALS['_FLOW_GP_WEEK_SEEN'][] = $name;
        $q = 'users/' . rawurlencode($email) . '/calendarView?startDateTime=' . rawurlencode($from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'))
            . '&endDateTime=' . rawurlencode($to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'))
            . '&$top=200&$select=id,subject,start,end,isCancelled,isAllDay,showAs,categories';
        $r = flow_graph_api('GET', $q, null, ['Prefer: outlook.timezone="UTC"']);
        if ((int) $r['code'] !== 200) {
            $left = flow_gp_week_budget_left();
            if ($left !== null && $left < 1.0) {
                $GLOBALS['_FLOW_GP_WEEK_CUT'] = 1;
                break;
            }
            flow_gp_log_graph('vecka', $r);
            continue;
        }
        $GLOBALS['_FLOW_GP_WEEK_OK'] = (int) ($GLOBALS['_FLOW_GP_WEEK_OK'] ?? 0) + 1;
        $GLOBALS['_FLOW_GP_WEEK_OK_NAMES'][] = $name;
        foreach ((array) ($r['body']['value'] ?? []) as $ev) {
            $id = (string) ($ev['id'] ?? '');
            if ($id === '' || !empty($ev['isCancelled']) || isset($skip[$id]) ) {
                continue;
            }
            try {
                $allDay = !empty($ev['isAllDay']);
                $s = new DateTimeImmutable((string) ($ev['start']['dateTime'] ?? ''), new DateTimeZone('UTC'));
                $e = new DateTimeImmutable((string) ($ev['end']['dateTime'] ?? ''), new DateTimeZone('UTC'));
                if (!$allDay) {
                    $s = $s->setTimezone($tz);
                    $e = $e->setTimezone($tz);
                }
            } catch (Throwable) {
                continue;
            }
            $ss = $s->format('Y-m-d H:i:s');
            $es = $e->format('Y-m-d H:i:s');
            if ($es <= $weekStart || $ss >= $weekEnd) {
                continue;
            }
            $title = trim((string) ($ev['subject'] ?? '')) ?: 'Outlook';
            $out[] = ['who' => $name, 'title' => $title, 'event_id' => $id, 'all_day' => $allDay, 'starts_at' => $ss, 'ends_at' => $es]
                + (in_array(strtolower((string) ($ev['showAs'] ?? '')), ['free', 'workingelsewhere'], true) ? ['free' => true] : []); // «Hitta tid» räknar inte ledig eller arbetar på annan plats
        }
    }
    if ($flowCalGraph && function_exists('flow_calendar_perf_add')) {
        flow_calendar_perf_add('graph', microtime(true) - $flowGraphStarted);
    }
    return $out;
}

/** 90 sekunder cache runt veckans Outlook-händelser. */
function flow_gp_week_events_cache_path(): string
{
    return flow_data_dir() . '/graph-week-cache.json';
}

function flow_gp_week_events_cache_forget(): void
{
    if (function_exists('flow_log_graph_week_forget')) {
        flow_log_graph_week_forget();
    }
    // Filen är kund 1:s. Andra kunder har bara SQL-cachen.
    $path = flow_gp_week_events_cache_path();
    if (flow_tenant_config_tenant() <= 1 && is_file($path)) {
        @unlink($path);
    }
}

function flow_gp_week_events_cache_key(DateTimeImmutable $monday, ?string $whoFilter, ?DateTimeImmutable $until = null, ?string $company = null): string
{
    $t = flow_tenant_config_tenant();
    $company = $company === null || $company === '' ? flow_selected_company() : $company;
    // Bolagets brevlådor skiljer sig, så cacheraden måste veta bolag. Kundens första bolag behåller den gamla nyckeln.
    $companySuffix = $company === flow_gp_week_first_company() ? '' : '|' . $company;

    // Kund > 1 får tenant i nyckeln så två kunder aldrig delar cacherad. Kund 1 oförändrad.
    return ($t > 1 ? 't' . $t . '|' : '') . $monday->format('Y-m-d H:i:s') . '|' . (string) $whoFilter . '|' . ($until instanceof DateTimeImmutable ? $until->format('Y-m-d H:i:s') : '') . $companySuffix;
}

function flow_gp_week_first_company(): string
{
    return (string) (array_key_first(flow_app_company_catalog()) ?? '');
}

/** @return array{monday: DateTimeImmutable, who: ?string, until: ?DateTimeImmutable, company: string}|null */
function flow_gp_week_events_key_parts(string $key): ?array
{
    $key = preg_replace('/^t\d+\|/', '', $key) ?? $key;
    $parts = explode('|', $key, 4);
    if (count($parts) < 2) {
        return null;
    }
    $monday = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $parts[0]);
    if (!$monday instanceof DateTimeImmutable) {
        return null;
    }
    $until = null;
    $untilRaw = (string) ($parts[2] ?? '');
    if ($untilRaw !== '') {
        $until = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $untilRaw);
        if (!$until instanceof DateTimeImmutable) {
            return null;
        }
    }
    $who = (string) ($parts[1] ?? '');
    $company = (string) ($parts[3] ?? '');

    return ['monday' => $monday, 'who' => $who === '' ? null : $who, 'until' => $until, 'company' => $company === '' ? flow_gp_week_first_company() : $company];
}

/** @return array{at: int, events: list<array<string, mixed>>}|null */
function flow_gp_week_events_json_hit(string $key): ?array
{
    $path = flow_gp_week_events_cache_path();
    if (flow_tenant_config_tenant() > 1 || !is_file($path)) {
        return null;
    }
    $all = json_decode((string) file_get_contents($path), true);
    $hit = is_array($all) ? ($all[$key] ?? null) : null;
    if (!is_array($hit) || !is_array($hit['events'] ?? null)) {
        return null;
    }

    return ['at' => (int) ($hit['at'] ?? 0), 'events' => $hit['events']];
}

/**
 * Cachen som den är, även om den är äldre än 90 sekunder. Anropar inte Graph.
 * En SQL-rad vinner alltid över JSON-cachen. JSON används bara när SQL saknas.
 * $want skriver veckan i tickjobbets önskelista.
 *
 * @return array{events: list<array<string, mixed>>, stale: bool, at: int}
 */
function flow_gp_week_events_cache_read(DateTimeImmutable $monday, ?string $whoFilter, ?DateTimeImmutable $until = null, bool $want = true): array
{
    $key = flow_gp_week_events_cache_key($monday, $whoFilter, $until);
    $company = function_exists('flow_selected_company') ? flow_selected_company() : 'hq';
    if ($want && function_exists('flow_log_graph_week_note')) {
        flow_log_graph_week_note($key, $company);
    }
    $now = time();
    $sql = function_exists('flow_log_graph_week_peek') ? flow_log_graph_week_peek($key) : null;
    // Explicit sql-flagga: JSON-cachen läses inte alls (ingen reserv).
    $sqlOnly = function_exists('flow_data_type_forced') && flow_data_type_forced('sql', 'graph_week');
    $json = $sqlOnly ? null : flow_gp_week_events_json_hit($key);
    if (is_array($sql)) {
        $ageStale = (int) ($sql['at'] ?? 0) < 1 || ($now - (int) $sql['at']) >= 90;
        $partial = !$ageStale && !empty($sql['partial']);

        return [
            'events' => $sql['events'],
            'stale' => $ageStale || $partial,
            'partial' => $partial,
            'failed' => $partial ? (int) ($sql['failed'] ?? 0) : 0,
            'age_stale' => $ageStale,
            'at' => (int) ($sql['at'] ?? 0),
        ];
    }
    $jsonFresh = is_array($json) && (int) ($json['at'] ?? 0) > 0 && ($now - (int) $json['at']) < 90;
    if ($jsonFresh) {
        return ['events' => $json['events'], 'stale' => false, 'partial' => false, 'failed' => 0, 'age_stale' => false, 'at' => (int) $json['at']];
    }
    if (is_array($json)) {
        return ['events' => $json['events'], 'stale' => true, 'partial' => false, 'failed' => 0, 'age_stale' => true, 'at' => (int) ($json['at'] ?? 0)];
    }

    return ['events' => [], 'stale' => true, 'partial' => false, 'failed' => 0, 'age_stale' => true, 'at' => 0];
}

function flow_gp_week_events_cached(DateTimeImmutable $monday, ?string $whoFilter, ?DateTimeImmutable $until = null): array
{
    $read = flow_gp_week_events_cache_read($monday, $whoFilter, $until);
    if (!$read['stale']) {
        return $read['events'];
    }
    if (function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
        return $read['events'];
    }
    if (function_exists('flow_pdo_hold_push')) {
        flow_pdo_hold_push();
    } else {
        $GLOBALS['_FLOW_PDO_HOLD'] = true;
    }
    try {
        $events = flow_gp_week_events($monday, $whoFilter, $until);
        $key = flow_gp_week_events_cache_key($monday, $whoFilter, $until);
        if (!(function_exists('flow_log_graph_week_put') && flow_log_graph_week_put($key, $events))) {
            if ((function_exists('flow_data_type_forced') && flow_data_type_forced('sql', 'graph_week')) || flow_tenant_config_tenant() > 1) {
                return $events;
            }
            $path = flow_gp_week_events_cache_path();
            $all = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $all = is_array($all) ? $all : [];
            $all[$key] = ['at' => time(), 'events' => $events];
            @file_put_contents($path, json_encode($all));
        }

        return $events;
    } finally {
        if (function_exists('flow_pdo_hold_pop')) {
            flow_pdo_hold_pop();
        } else {
            unset($GLOBALS['_FLOW_PDO_HOLD']);
        }
    }
}

/**
 * Sekunder kvar av veckojobbets egen deadline. null när anropet inte kommer från tick.
 */
function flow_gp_week_budget_left(): ?float
{
    if (!array_key_exists('_FLOW_GP_WEEK_DEADLINE', $GLOBALS)) {
        return null;
    }
    $deadline = $GLOBALS['_FLOW_GP_WEEK_DEADLINE'];
    if (!is_int($deadline) && !is_float($deadline)) {
        return null;
    }

    return (float) $deadline - microtime(true);
}

/**
 * Nästa Graph-anrop får hela sekunder, högst tiden som är kvar och högst 6.
 * Curl tar sekunder. Under en sekund skulle ett tak på 1 s gå över budgeten,
 * så anropet hoppas över. Utan tick-deadline rörs inte timeouten.
 * Vågen delar tiden: när fler brevlådor återstår får ingen av dem hela budgeten.
 */
function flow_gp_week_budget_arm(int $pending = 1): bool
{
    $left = flow_gp_week_budget_left();
    if ($left === null) {
        return true;
    }
    if ($left < 1.0) {
        return false;
    }
    $cap = (int) floor(min(6.0, $left));
    if (!empty($GLOBALS['_FLOW_GP_WEEK_SHARE']) && $pending > 1) {
        $cap = (int) floor(min(3.0, $left));
    }
    if ($cap < 1) {
        return false;
    }
    $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = $cap;
    $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] = min(4, $cap);

    return true;
}

/**
 * @return array<string, mixed>
 */
function flow_gp_week_budget_push(float $deadline): array
{
    $saved = [
        'deadline' => array_key_exists('_FLOW_GP_WEEK_DEADLINE', $GLOBALS),
        'timeout' => array_key_exists('_FLOW_GRAPH_HTTP_TIMEOUT', $GLOBALS),
        'connect' => array_key_exists('_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT', $GLOBALS),
        'budget' => array_key_exists('_FLOW_GRAPH_BUDGET_CAP', $GLOBALS),
        'budget_value' => $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] ?? null,
        'deadline_value' => $GLOBALS['_FLOW_GP_WEEK_DEADLINE'] ?? null,
        'timeout_value' => $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] ?? null,
        'connect_value' => $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] ?? null,
    ];
    $GLOBALS['_FLOW_GP_WEEK_DEADLINE'] = $deadline;

    return $saved;
}

/** @param array<string, mixed> $saved */
function flow_gp_week_budget_pop(array $saved): void
{
    if (!empty($saved['budget'])) {
        $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = $saved['budget_value'];
    } else {
        unset($GLOBALS['_FLOW_GRAPH_BUDGET_CAP']);
    }
    foreach ([
        'deadline' => '_FLOW_GP_WEEK_DEADLINE',
        'timeout' => '_FLOW_GRAPH_HTTP_TIMEOUT',
        'connect' => '_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT',
    ] as $flag => $key) {
        if (!empty($saved[$flag])) {
            $GLOBALS[$key] = $saved[$flag . '_value'];
        } else {
            unset($GLOBALS[$key]);
        }
    }
}

/**
 * Hämtar exakt den vecka, det filter och det bolag som kalendern visar.
 * Önskelistan väljer inte. Deadline är anroparens. En klippt eller
 * resultatlös hämtning sparas inte. En brevlåda som inte svarade behåller
 * sina tidigare händelser när de andra svarade.
 *
 * @return array{ok: bool, count: int, skipped?: string}
 */
/**
 * Kalendersidan laddar inte Inkorg. Hela kedjan hämtas först: läsaren,
 * sidolagret och inkorg_storage. SQL-raden vinner över filen. En saknad
 * eller falsk flagga är av. Saknas M365-appen är det av. Ingen av dem
 * startar Graph.
 */
function flow_gp_week_refresh_skip(): string
{
    if (!function_exists('flow_inkorg_json_file') || !function_exists('flow_inkorg_side_sql') || !function_exists('flow_inkorg_use_sql')) {
        require_once __DIR__ . '/inkorg.php';
    }
    if (!function_exists('flow_inkorg_side_sql') || !function_exists('flow_inkorg_use_sql') || !function_exists('flow_inkorg_store_pdo')) {
        require_once __DIR__ . '/inkorg_store.php';
        require_once __DIR__ . '/inkorg_sql_migrate.php';
        require_once __DIR__ . '/inkorg_side_store.php';
    }
    if (!flow_gp_flag('graph_person_calendar')) {
        return 'flagga';
    }
    if (!function_exists('flow_graph_configured')) {
        require_once __DIR__ . '/inkorg_graph.php';
    }
    $mocked = isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']);
    if (!$mocked && (!function_exists('flow_graph_configured') || !flow_graph_configured())) {
        return 'av';
    }

    return '';
}

function flow_gp_week_refresh_window(DateTimeImmutable $monday, ?string $whoFilter, ?DateTimeImmutable $until, float $deadline, ?string $company = null): array
{
    $skip = flow_gp_week_refresh_skip();
    if ($skip !== '') {
        return ['ok' => true, 'count' => 0, 'skipped' => $skip];
    }
    if ($company === null || $company === '') {
        $company = function_exists('flow_selected_company') ? flow_selected_company() : 'hq';
    } elseif (function_exists('flow_normalize_company')) {
        $company = flow_normalize_company($company) ?? (function_exists('flow_selected_company') ? flow_selected_company() : 'hq');
    }
    $key = flow_gp_week_events_cache_key($monday, $whoFilter, $until, $company);
    $targets = flow_gp_week_targets($company, $whoFilter);
    $previous = function_exists('flow_log_graph_week_peek') ? flow_log_graph_week_peek($key) : null;
    $saved = flow_gp_week_budget_push($deadline);
    $GLOBALS['_FLOW_GP_WEEK_SHARE'] = count($targets) > 1;
    try {
        if (!flow_gp_week_budget_arm(max(1, count($targets)))) {
            return ['ok' => true, 'count' => 0, 'skipped' => flow_gp_week_refresh_flag(1, 0, 'klippt'), 'people' => count($targets)];
        }
        try {
            $events = flow_gp_week_events($monday, $whoFilter, $until, $company);
        } catch (Throwable $e) {
            error_log('calendar graph refresh ' . $e::class);

            return ['ok' => true, 'count' => 0, 'skipped' => flow_gp_week_refresh_flag(1, 0, 'osparad'), 'people' => count($targets)];
        }
        $cut = (int) ($GLOBALS['_FLOW_GP_WEEK_CUT'] ?? 0) > 0;
        $okCount = (int) ($GLOBALS['_FLOW_GP_WEEK_OK'] ?? 0);
        $names = flow_gp_week_fetch_names();
        if (!$cut && $okCount >= 1) {
            $stored = flow_gp_week_store_result(
                $key,
                $events,
                is_array($previous['events'] ?? null) ? $previous['events'] : []
            );
            if ($stored['saved']) {
                $out = [
                    'ok' => true,
                    'count' => 1,
                    'people' => count($targets),
                    'failed' => $stored['failed'],
                    'partial' => $stored['partial'],
                ];
                if ($stored['partial']) {
                    $out['skipped'] = 'delvis';
                }

                return $out;
            }
        }

        return [
            'ok' => true,
            'count' => 0,
            'skipped' => flow_gp_week_refresh_flag(1, 0, $cut ? 'klippt' : 'osparad'),
            'people' => count($targets),
            'failed' => $names['failed'],
            'partial' => false,
        ];
    } finally {
        unset($GLOBALS['_FLOW_GP_WEEK_SHARE']);
        flow_gp_week_budget_pop($saved);
    }
}

/**
 * Tick fyller veckor som kalendern just bett om. Klicket själv anropar inte Graph.
 * Deadline är veckojobbets egen gräns. En vecka som hinner klippas mitt i personalen
 * sparas inte. Svarade bara några brevlådor sparas raden med hur många som saknas.
 *
 * skipped sätts bara när veckan inte blev sparad: d{önskade}s{sparade}
 * plus tom, klippt, osparad eller ogiltig. En färdig hämtning lämnar fältet tomt,
 * eftersom tickloggen annars visar varje lyckad vecka som överhoppad och
 * då döljer ett samtidigt fel.
 *
 * @return array{ok: bool, count: int, skipped?: string}
 */
function flow_gp_week_refresh_flag(int $due, int $saved, string $reason): string
{
    $due = max(0, min(9, $due));
    $saved = max(0, min(9, $saved));
    if (!in_array($reason, ['tom', 'klippt', 'osparad', 'ogiltig'], true)) {
        $reason = '';
    }

    return 'd' . $due . 's' . $saved . $reason;
}

/**
 * @return array{ok: bool, count: int, skipped?: string}
 */
function flow_gp_week_refresh_due(int $limit, float $deadline): array
{
    $mocked = isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']);
    if (!$mocked && (!function_exists('flow_graph_configured') || !flow_graph_configured())) {
        return ['ok' => true, 'count' => 0, 'skipped' => 'av'];
    }
    $saved = flow_gp_week_budget_push($deadline);
    try {
        $due = function_exists('flow_log_graph_week_due') ? flow_log_graph_week_due($limit) : [];
        $dueN = count($due);
        $done = 0;
        $cut = false;
        $tried = false;
        foreach ($due as $item) {
            if (!flow_gp_week_budget_arm()) {
                $cut = true;
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $key = (string) ($item['key'] ?? '');
            $parts = flow_gp_week_events_key_parts($key);
            if ($parts === null) {
                continue;
            }
            $tried = true;
            $previous = function_exists('flow_log_graph_week_peek') ? flow_log_graph_week_peek($key) : null;
            try {
                $events = flow_gp_week_events($parts['monday'], $parts['who'], $parts['until'], $parts['company']);
            } catch (Throwable $e) {
                error_log('calendar graph refresh ' . $e::class);
                continue;
            }
            if ((int) ($GLOBALS['_FLOW_GP_WEEK_CUT'] ?? 0) > 0) {
                $cut = true;
                continue;
            }
            if ((int) ($GLOBALS['_FLOW_GP_WEEK_OK'] ?? 0) < 1) {
                continue;
            }
            $stored = flow_gp_week_store_result(
                $key,
                $events,
                is_array($previous['events'] ?? null) ? $previous['events'] : []
            );
            if ($stored['saved']) {
                $done++;
            }
        }
        $reason = '';
        if ($dueN === 0) {
            $reason = 'tom';
        } elseif ($cut) {
            $reason = 'klippt';
        } elseif ($done < $dueN && !$tried) {
            $reason = 'ogiltig';
        } elseif ($done < $dueN) {
            $reason = 'osparad';
        }

        $out = ['ok' => true, 'count' => $done];
        if ($reason !== '') {
            $out['skipped'] = flow_gp_week_refresh_flag($dueN, $done, $reason);
        }

        return $out;
    } finally {
        flow_gp_week_budget_pop($saved);
    }
}

/**
 * Upptaget i personens kalender. $who är namn eller e-post.
 * Saknas Graph-koppling blir listan tom.
 *
 * @return list<array{starts_at: string, ends_at: string}>
 */
function flow_gp_busy_for_person(string $who, DateTimeImmutable $from, DateTimeImmutable $to, ?string $company = null): array
{
    $email = flow_gp_person_email($who, $company);
    if ($email === '') {
        return [];
    }
    $mocked = isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']);
    if (!$mocked && (!function_exists('flow_graph_configured') || !flow_graph_configured())) {
        return [];
    }
    return flow_gp_busy_events($email, $from, $to);
}

