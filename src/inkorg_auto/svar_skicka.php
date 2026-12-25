<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, HubSpot-svar och förberedelser inför att skicka offert.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Signaturen sist i produktens mall. Sol använder mallens avslut, inte pristexten. */
function flow_auto_answer_signature(string $key, array $set, string $offer, string $company): string
{
    if ($key === 'sol_hq') {
        $sg = flow_company_signer();
        return $sg['name'] . "\nElektriker\n" . flow_company_name('hq') . "\n\n" . $sg['phone'] . "\n" . $sg['email'] . "\n" . flow_company_web('hq');
    }
    if ($key === 'sol_branch') {
        $custom = flow_inkorg_kundregler('sol_branch_signature');
        if (is_string($custom)) {
            return $custom;
        }
    }
    $raw = trim((string) ($set['templates'][$key] ?? ''));
    if ($raw === '' && str_ends_with($key, '_branch') && function_exists('flow_auto_branch_template')) {
        $raw = flow_auto_branch_template($key);
    }
    $raw = flow_auto_text_fix($raw);
    $body = trim((string) preg_replace('/^(\{\{HELLO\}\}|Hej[^\n]*)\n+/u', '', $raw, 1));
    $paras = preg_split("/\n{2,}/", $body) ?: [];
    for ($i = count($paras) - 1; $i >= 0; $i--) {
        $p = trim((string) $paras[$i]);
        if ($p === '') {
            continue;
        }
        $lines = preg_split("/\n/", $p) ?: [];
        if (count($lines) >= 2 && count($lines) <= 8 && preg_match('/(?:Energi AB|' . preg_quote(flow_company_name('hq'), '/') . '|' . preg_quote(flow_company_name('branch'), '/') . ')\s*$/u', $p) === 1 && mb_strlen($p, 'UTF-8') <= 240) {
            return $p;
        }
        break;
    }
    $who = trim(explode(',', flow_auto_from_name($offer, $company))[0]);
    $firm = flow_company_name($company);
    return ($who !== '' ? $who : flow_company_signer()['name']) . "\nElektriker\n" . $firm;
}

/** Hälsning, svar och signatur. Ingen kundrad och ingen teambild. */
function flow_auto_answer_html(string $text): string
{
    $esc = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $link = static fn(string $x): string => (string) preg_replace('~(https?://[^\s<]+)~u', '<a href="$1">$1</a>', $esc($x));
    $div = static fn(string $inner): string => '<div style="font-family:inherit; font-size:inherit; color:inherit">' . $inner . '</div>';
    $paras = preg_split("/\n{2,}/", trim(str_replace("\r\n", "\n", $text))) ?: [];
    $out = [];
    foreach ($paras as $para) {
        if (trim($para) === '') {
            continue;
        }
        $out[] = $div(implode('<br>', array_map($link, explode("\n", $para))));
    }
    return implode($div('<br>'), $out);
}

function flow_auto_reply_subject(string $subject): string
{
    $subject = trim($subject);
    if (preg_match('/^sv\s*:/iu', $subject) === 1) {
        return $subject;
    }
    if (preg_match('/^(?:re|aw|vs)\s*:\s*(.*)$/iu', $subject, $m) === 1) {
        return 'Sv: ' . trim((string) $m[1]);
    }
    return $subject === '' ? 'Sv:' : 'Sv: ' . $subject;
}

function flow_auto_reply_message_id(array $msg): string
{
    $id = trim((string) ($msg['internet_message_id'] ?? ''), '<> ');
    if ($id === '') {
        $id = trim((string) ($msg['message_id'] ?? ''), '<> ');
    }
    return $id;
}

/**
 * Kort svar utan mall: hälsning, answer och produktens signatur.
 * Samma avsändare som offerten. Inget bilaga. Redan-skickad-spärren körs inte.
 * dry=0 stänger ärendet, antecknar «kort svar skickat» och skapar ingen påminnelse.
 *
 * @param callable(string): array $hold
 * @param array{hello: string, offer: string, label: string, key: string, company: string, rcpt: string, cust: array, dry: bool, tid: string} $ctx
 */
function flow_auto_answer_only(array $thread, array $msg, array $set, array $opts, callable $hold, array $ctx): array
{
    $answer = trim((string) ($opts['answer'] ?? ''));
    if ($answer === '') {
        return $hold('answer saknas');
    }
    $dry = !empty($ctx['dry']);
    $tid = (string) $ctx['tid'];
    $offer = (string) $ctx['offer'];
    $label = (string) $ctx['label'];
    $company = (string) $ctx['company'];
    $key = (string) $ctx['key'];
    $rcpt = (string) $ctx['rcpt'];
    $hello = (string) $ctx['hello'];
    $cust = (array) $ctx['cust'];
    $purchased = !empty($ctx['purchased']);
    $kimThread = $company === 'branch' && function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid);
    if ($kimThread) {
        $GLOBALS['_FLOW_BRANCH_HS_KIM_QUOTE'] = true;
    }
    $person = function_exists('flow_gp_owner_email') ? flow_gp_owner_email($offer, $company) : '';
    unset($GLOBALS['_FLOW_BRANCH_HS_KIM_QUOTE']);
    if ($person === '' && function_exists('flow_quote_sender_email')) {
        $person = flow_quote_sender_email($offer, $company, '');
    }
    $mockSend = (isset($GLOBALS['FLOW_GRAPH_SEND']) && is_callable($GLOBALS['FLOW_GRAPH_SEND']))
        || (isset($GLOBALS['FLOW_SYSTEM_MAIL']) && is_callable($GLOBALS['FLOW_SYSTEM_MAIL']));
    if ($company === 'hq' && $person === '') {
        return $hold('ingen personbrevlåda för ' . $label);
    }
    if ($company === 'hq' && !$mockSend && function_exists('flow_gp_mail_on') && !flow_gp_mail_on()) {
        return $hold('personens brevlåda ' . $person . ' är inte påslagen, så inget skickas från kontakt@');
    }
    $text = $hello . "\n\n" . $answer . "\n\n" . flow_auto_answer_signature($key, $set, $offer, $company);
    $html = flow_auto_answer_html($text);
    $subject = flow_auto_reply_subject((string) ($msg['subject'] ?? ''));
    $fromAddr = $person !== '' ? $person : flow_inkorg_sender($company);
    if ($dry) {
        return [
            'action' => 'dry',
            'key' => $key,
            'template' => $label,
            'sender' => $fromAddr,
            'recipient' => $rcpt,
            'subject' => $subject,
            'attachments' => [],
            'body' => $html,
        ];
    }
    $sent = flow_outbound_graph_send($company, $rcpt, $subject, $html, true, [], [], [
        'from_name' => flow_auto_from_name($offer, $company),
        'person_email' => $person,
        'branch_hs_kim' => $kimThread,
        'reply_to_graph_id' => $purchased ? '' : trim((string) ($msg['graph_id'] ?? '')),
        'in_reply_to' => $purchased ? '' : flow_auto_reply_message_id($msg),
        'keep_subject' => true,
        'answer_only' => true,
        'strip_cc' => $purchased,
        'guard_seller' => true,
        'seller_msg' => $msg,
    ]);
    if (empty($sent['ok'])) {
        if (flow_auto_quote_send_pause($sent) !== '') {
            return ['action' => 'retry', 'why' => 'tidsgrans', 'sent' => 0];
        }
        return $hold('utskicket misslyckades (' . (string) ($sent['error'] ?? '') . ')');
    }
    $fromAddr = trim((string) ($sent['from'] ?? '')) ?: $fromAddr;
    if (function_exists('flow_inbox_sent_record')) {
        $answerExtra = ['from' => $fromAddr];
        if (function_exists('flow_inbox_sent_mail_snapshot')) {
            $answerExtra['snapshot'] = flow_inbox_sent_mail_snapshot($rcpt, $subject, $html);
        }
        flow_inbox_sent_record($tid, 'manual', flow_inbox_sent_actor('manual'), 'svar', $answerExtra);
    }
    if (function_exists('flow_auto_link_contact_before_close')) {
        flow_auto_link_contact_before_close($tid);
    }
    flow_offer_close_unlock(static function () use ($company, $sent, $rcpt, $subject, $text, $tid, $offer): void {
        flow_outbound_record($company, $sent, $rcpt, $subject, $text, [
            'thread_id' => $tid,
            'kind' => 'svar',
            'status_after' => 'closed',
            'from_name' => flow_auto_from_name($offer, $company),
        ]);
    });
    $rem = flow_lead_find_reminder($tid, (string) ($cust['email'] ?? ''));
    if (is_array($rem)) {
        flow_auto_reminder_ensure_mail($rem, $tid);
    }
    if (function_exists('flow_auto_link_contact_before_close')) {
        flow_auto_link_contact_before_close($tid);
    }
    flow_offer_close_unlock(static function () use ($tid): void {
        flow_inkorg_thread_set($tid, 'closed', null);
    });
    flow_auto_note($tid, 'kort svar skickat från ' . $fromAddr . ' till ' . $rcpt . '. Ärendet stängt.');
    return ['action' => 'quoted', 'key' => $key, 'reminder' => is_array($rem) ? (int) ($rem['id'] ?? 0) : 0, 'from' => $fromAddr, 'to' => $rcpt, 'sent' => 1];
}

/** dry saknas eller är 1: förhandsvisning. dry=0 skickar. */
function flow_auto_send_quote_is_dry(array $in): bool
{
    if (!array_key_exists('dry', $in)) {
        return true;
    }
    $d = $in['dry'];
    if ($d === false || $d === 0 || $d === 0.0 || $d === '0') {
        return false;
    }
    if (is_string($d) && strtolower(trim($d)) === 'false') {
        return false;
    }

    return true;
}

/** force_product=1: product får byta den produkt ärendet är klassat som. */
function flow_auto_send_quote_is_force_product(array $in): bool
{
    if (!array_key_exists('force_product', $in)) {
        return false;
    }
    $v = $in['force_product'];
    if ($v === true || $v === 1 || $v === 1.0) {
        return true;
    }
    return is_string($v) && in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'ja'], true);
}

/** Byter offertens produkt bara när force_product är satt och product är en känd offert. */
function flow_auto_send_quote_apply_force(array $msg, array $in): array
{
    if (!flow_auto_send_quote_is_force_product($in)) {
        return $msg;
    }
    $forced = flow_auto_quote_offer_key((string) ($in['product'] ?? ''));
    if (!in_array($forced, ['batteri', 'laddbox', 'sol'], true)) {
        return $msg;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $labels['offer'] = $forced;
    if (trim((string) ($labels['intent'] ?? '')) === '') {
        $labels['intent'] = 'kop';
    }
    $msg['labels'] = $labels;
    return $msg;
}

/** answer_only=1: bara hälsning, answer och signatur. */
function flow_auto_send_quote_is_answer_only(array $in): bool
{
    if (!array_key_exists('answer_only', $in)) {
        return false;
    }
    $v = $in['answer_only'];
    if ($v === true || $v === 1 || $v === 1.0) {
        return true;
    }
    return is_string($v) && in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'ja'], true);
}

function flow_auto_thread_by_id(string $tid): ?array
{
    // Hela inkorgen laddades om för ett id (13–23 s per rad på flow i offertkön). Direkt uppslag för alla anrop.
    return function_exists('flow_inkorg_thread_one') ? flow_inkorg_thread_one($tid) : null;
}

/** Kundens lead, inte ett utgående offertmejl som lagts i samma ärende. */
function flow_auto_quote_lead_message(array $thread): array
{
    $text = flow_auto_quote_lead_text($thread);
    if ($text !== null) {
        return $text;
    }
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        if (str_starts_with((string) ($m['source'] ?? ''), 'outbound')) {
            continue;
        }
        $from = (string) ($m['from'] ?? '');
        if ($from === '' || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from))) {
            continue;
        }
        return $m;
    }
    return (array) ($thread['first'] ?? []);
}

/**
 * Leadtexten med ett E-post/Mejl-fält på en annan domän än avsändaren.
 * Tråden ligger nyast först, så ett senare mejl från säljarens kontakt får inte vinna.
 *
 * @return array<string, mixed>|null
 */
function flow_auto_quote_lead_text(array $thread): ?array
{
    $rows = [];
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m) || str_starts_with((string) ($m['source'] ?? ''), 'outbound')) {
            continue;
        }
        $from = (string) ($m['from'] ?? '');
        if ($from === '' || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from))) {
            continue;
        }
        $rows[] = $m;
    }
    usort($rows, static function (array $a, array $b): int {
        return strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? ''));
    });
    foreach ($rows as $m) {
        if (!flow_lead_sender_is_seller($m)) {
            continue;
        }
        $fromDom = flow_lead_email_domain((string) ($m['from'] ?? ''));
        $labeled = flow_lead_labeled_emails($m);
        if (function_exists('flow_lead_kund_line')) {
            $kundEmail = (string) (flow_lead_kund_line(flow_lead_customer_plain((string) ($m['body'] ?? '')))['email'] ?? '');
            if ($kundEmail !== '') {
                $labeled[] = $kundEmail;
            }
        }
        foreach ($labeled as $email) {
            $dom = flow_lead_email_domain($email);
            if ($dom === '' || flow_auto_domain_aligned($dom, $fromDom) || flow_lead_seller_match($email) !== '') {
                continue;
            }
            return $m;
        }
    }
    return null;
}

/** Påminnelse som redan fanns: lägg mail-raden en gång om den saknas. */
function flow_auto_reminder_ensure_mail(array $rem, string $tid): array
{
    $id = (int) ($rem['id'] ?? 0);
    $line = 'mail: ' . flow_lead_mail_url($tid);
    $note = (string) ($rem['note'] ?? '');
    // Raden som skrevs mot flow före kundvärden (serves_web=1) räknas som samma rad; för tenant 1 är den identisk med $line.
    $flowLine = 'mail: ' . flow_public_url('index.php?p=inkorg&id=') . rawurlencode($tid);
    if ($id <= 0 || str_contains($note, $line) || str_contains($note, $flowLine)) {
        if ($id > 0 && function_exists('flow_reminder_remember_thread')) {
            flow_reminder_remember_thread(flow_store(), $id, $tid);
        }
        return $rem;
    }
    $note = rtrim($note);
    $note = $note === '' ? $line : $note . "\n" . $line;
    try {
        $saved = flow_update_reminder(flow_store(), $id, ['note' => $note]);
        if (function_exists('flow_reminder_remember_thread')) {
            flow_reminder_remember_thread(flow_store(), $id, $tid);
            $fresh = flow_store()->getReminder($id);
            if (is_array($fresh)) {
                return $fresh;
            }
        }
        return $saved;
    } catch (Throwable $e) {
        return $rem;
    }
}

/**
 * Hook inbox.send_quote. Samma token som inbox.gp_probe.
 * thread_id krävs. dry=1 (standard) returnerar mallen utan att skicka.
 * dry=0 från webben lägger tråden i offertkön och svarar köad. Cron skickar sedan.
 * dry=0 från cron kör samma utskick som en automatisk offert på ett nytt lead.
 * answer, om den är satt: ren text efter trim, max 500 tecken, ersätter det automatiska svaret.
 * answer_only=1 kräver answer och skickar bara hälsning, svar och signatur.
 * product byter produkt bara tillsammans med force_product=1. Utan den gäller klassningen.
 * Redan skickad offert stoppar samma produkt. En annan produkt i samma ärende får skickas.
 */
function flow_auto_offer_canonical(string $raw): string
{
    $raw = str_replace([' ', '_', '-'], '', mb_strtolower(trim($raw)));
    return match ($raw) {
        'sol+batteri', 'solbatteri', 'solochbatteri', 'solcellerochbatteri', 'solcellermedbatteri' => 'sol+batteri',
        default => '',
    };
}

function flow_auto_offer_is(string $offer): bool
{
    return in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true);
}

/** Mall, PDF och brevlåda. sol och sol+batteri använder samma solmall. Elbilsladdare använder laddbox. */
function flow_auto_offer_mail(string $offer): string
{
    $family = flow_offer_product_family($offer);
    if ($family !== '') {
        return $family;
    }

    return $offer === 'sol+batteri' ? 'sol' : $offer;
}

function flow_inkorg_force_offer(string $raw): string
{
    if (flow_auto_offer_canonical($raw) === 'sol+batteri') {
        return 'sol+batteri';
    }
    $raw = str_replace([' ', '_', '-'], '', mb_strtolower(trim($raw)));
    return match ($raw) {
        'elbilsladdare', 'laddbox', 'laddare' => 'laddbox',
        'batteri' => 'batteri',
        'sol', 'solceller' => 'sol',
        default => '',
    };
}

function flow_inkorg_force_actor(): string
{
    $name = '';
    if (function_exists('flow_auth_user_person')) {
        $person = flow_auth_user_person();
        if (is_array($person)) {
            $name = trim((string) ($person['name'] ?? ''));
        }
    }
    if ($name === '' || str_contains($name, '@')) {
        return 'hook';
    }
    return $name;
}

/**
 * @param array<string, mixed> $thread
 * @return array<string, mixed>
 */
function flow_inkorg_thread_force_offer(array $thread, string $offer): array
{
    $patch = static function (array $m) use ($offer): array {
        $labels = (array) ($m['labels'] ?? []);
        if (trim((string) ($labels['classified_offer'] ?? '')) === '') {
            $prev = flow_auto_quote_offer_key((string) ($labels['offer'] ?? ''));
            if ($prev === '') {
                $prev = flow_auto_quote_offer_key((string) ($labels['product'] ?? ''));
            }
            if ($prev !== '' && $prev !== $offer) {
                $labels['classified_offer'] = $prev;
            }
        }
        $labels['offer'] = $offer;
        $labels['confidence'] = max(100, (int) ($labels['confidence'] ?? 0));
        if (trim((string) ($labels['intent'] ?? '')) === '') {
            $labels['intent'] = 'kop';
        }
        $m['labels'] = $labels;
        return $m;
    };
    foreach (['first', 'last'] as $key) {
        if (isset($thread[$key]) && is_array($thread[$key])) {
            $thread[$key] = $patch($thread[$key]);
        }
    }
    $messages = [];
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        $messages[] = is_array($message) ? $patch($message) : $message;
    }
    $thread['messages'] = $messages;
    return $thread;
}

/** Sparar omklassning och kundnamn från en manuell send_quote. Skickar inget. */
function flow_inkorg_send_quote_remember(string $tid, string $offer, string $name, array $msg): void
{
    if ($offer !== '' && function_exists('flow_inkorg_update')) {
        $mid = trim((string) ($msg['id'] ?? ''));
        if ($mid !== '') {
            flow_inkorg_update($mid, static function (array $m) use ($offer): array {
                $labels = (array) ($m['labels'] ?? []);
                if (trim((string) ($labels['classified_offer'] ?? '')) === '') {
                    $prev = flow_auto_quote_offer_key((string) ($labels['offer'] ?? ''));
                    if ($prev === '') {
                        $prev = flow_auto_quote_offer_key((string) ($labels['product'] ?? ''));
                    }
                    if ($prev !== '' && $prev !== $offer) {
                        $labels['classified_offer'] = $prev;
                    }
                }
                $labels['offer'] = $offer;
                $labels['intent'] = trim((string) ($labels['intent'] ?? '')) !== '' ? (string) $labels['intent'] : 'kop';
                if ($offer === 'sol+batteri') {
                    $labels['product'] = 'sol+batteri';
                    $tags = array_map('strval', (array) ($labels['add_tags'] ?? []));
                    $labels['add_tags'] = array_values(array_unique(array_merge($tags, ['sol', 'batteri'])));
                }
                $m['labels'] = $labels;
                return $m;
            });
        }
        if (function_exists('flow_inkorg_thread_override_save')) {
            $primary = $offer === 'batteri' ? 'Batteri' : ($offer === 'laddbox' ? 'Elbilsladdare' : 'Sol');
            $product = $offer === 'sol+batteri' ? 'sol+batteri' : (['sol' => 'solceller', 'batteri' => 'batteri', 'laddbox' => 'elbilsladdare'][$offer] ?? $offer);
            // Solens ägare ur ansvarstabellen (samma uppslag som avsändaren), inte ett hårdkodat namn.
            $assignee = ($offer === 'sol' || $offer === 'sol+batteri') ? flow_quote_sender_for('sol', 'hq')['reminder_owner_id'] : '';
            // Förenklad hantering: ärendet tilldelas inte automatiskt.
            if (function_exists('flow_inkorg_auto_minimal') ? flow_inkorg_auto_minimal() : true) {
                $assignee = '';
            }
            flow_inkorg_thread_override_save($tid, ['offer' => $offer, 'product' => $product, 'primary' => $primary], 'Ny lead', 'manuell offert', $assignee);
        }
    }
    if (function_exists('flow_inkorg_thread_write') && ($offer === 'sol+batteri' || $offer === 'sol' || ($name !== '' && !flow_auto_company_name($name)))) {
        $solOwner = flow_quote_sender_for('sol', 'hq')['reminder_owner_id'];
        flow_inkorg_thread_write($tid, static function (array $t) use ($name, $offer, $solOwner): array {
            $linked = flow_contacts_inbox_strip_flags_on() && trim((string) ($t['contact_id'] ?? '')) !== '';
            if (!$linked && $name !== '' && !flow_auto_company_name($name)) {
                $lead = (array) ($t['lead_customer'] ?? []);
                $lead['name'] = $name;
                $t['lead_customer'] = $lead;
                $t['customer_name'] = $name;
            }
            if ($offer === 'sol+batteri' || $offer === 'sol') {
                if ($solOwner !== '' && !(function_exists('flow_inkorg_auto_minimal') ? flow_inkorg_auto_minimal() : true)) {
                    $t['assignee'] = $solOwner;
                }
                $t['tags'] = array_values(array_unique(array_merge((array) ($t['tags'] ?? []), ['sol', 'batteri'])));
            }
            return $t;
        });
    }
    if ($name === '' || flow_auto_company_name($name)) {
        return;
    }
    $thread = flow_auto_thread_by_id($tid);
    if (is_array($thread) && function_exists('flow_inkorg_contact_for_thread') && function_exists('flow_inkorg_contact_save')) {
        $contact = flow_inkorg_contact_for_thread($thread);
        if (is_array($contact) && trim((string) ($contact['id'] ?? '')) !== '') {
            $current = trim((string) ($contact['name'] ?? ''));
            if ($current === '' || str_contains($current, '@') || flow_auto_company_name($current)) {
                try {
                    flow_inkorg_contact_save([
                        'id' => (string) $contact['id'],
                        'name' => $name,
                        'emails' => implode(' ', array_map('strval', (array) ($contact['emails'] ?? []))),
                        'mobile' => (string) ($contact['mobile'] ?? ''),
                        'address' => (string) ($contact['address'] ?? ''),
                        'town' => (string) ($contact['town'] ?? ''),
                        'notes' => (string) ($contact['notes'] ?? ''),
                    ]);
                } catch (Throwable $e) {
                    unset($e);
                }
            }
        }
    }
    if (function_exists('flow_lead_find_reminder') && function_exists('flow_update_reminder')) {
        $email = function_exists('flow_lead_customer') ? (string) (flow_lead_customer($msg)['email'] ?? '') : '';
        $rem = flow_lead_find_reminder($tid, $email);
        if (is_array($rem) && (int) ($rem['id'] ?? 0) > 0) {
            $current = trim((string) ($rem['customer_name'] ?? ''));
            if ($current === '' || str_contains($current, '@') || flow_auto_company_name($current)) {
                try {
                    flow_update_reminder(flow_store(), (int) $rem['id'], ['customer' => $name]);
                } catch (Throwable $e) {
                    unset($e);
                }
            }
        }
    }
}
