<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, trådlistan, påminnelsekrokar, mejllänkar och formulärorder.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param array<string,mixed> $thread
 */
function flow_inkorg_thread_public_name(array $thread): string
{
    $msg = (array) ($thread['first'] ?? []);
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $name = trim((string) ($cust['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($msg['from_name'] ?? ''));
    }
    if ($name === '' || str_contains($name, '@')) {
        return '';
    }
    $clean = trim((string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $name));
    return str_contains($clean, '@') ? '' : $clean;
}

/**
 * @param array<string,mixed> $thread
 * @return array{quote:string,offer:string}
 */
function flow_inkorg_quote_email_of(array $thread): string
{
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    $cust = $msg !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if ($email === '') {
        $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    }

    return $email;
}

function flow_inkorg_thread_outbound_bilaga(array $thread): bool
{
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m) || !str_starts_with((string) ($m['source'] ?? ''), 'outbound')) {
            continue;
        }
        $body = (string) ($m['body'] ?? '') . "\n" . (string) ($m['body_text'] ?? '');
        if (str_contains($body, '[Bilaga:')) {
            return true;
        }
    }

    return false;
}

function flow_inkorg_thread_quote_view(array $thread, bool $deep = false): array
{
    $msg = flow_auto_quote_lead_message($thread);
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    $offer = $msg === [] ? '' : flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    $email = flow_inkorg_quote_email_of($thread);
    $shaped = $msg !== [] && !flow_lead_is_lead($thread, $msg);
    $inThread = function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread);
    $markTier = function_exists('flow_inkorg_quote_mark_tier') && function_exists('flow_inkorg_quote_mark_of')
        ? flow_inkorg_quote_mark_tier(flow_inkorg_quote_mark_of($thread))
        : 'no';
    if (!$inThread && $markTier === 'uncertain') {
        return ['quote' => 'uncertain', 'offer' => $offer];
    }
    if ($offer === '' && $company === 'hq' && $msg !== []) {
        $resolved = flow_inkorg_resolve_unknown_offer($thread, $company, $shaped);
        if ($resolved['state'] === 'known' && ($deep || $inThread)) {
            return ['quote' => 'yes', 'offer' => $resolved['offer']];
        }
        if (!$inThread && $resolved['state'] === 'uncertain' && ($resolved['quote'] ?? '') === 'hit' && flow_inkorg_thread_outbound_bilaga($thread)) {
            return ['quote' => 'yes', 'offer' => ''];
        }
        if (!$inThread && (($resolved['quote'] ?? '') === 'timeout' || $resolved['state'] === 'uncertain')) {
            return ['quote' => 'uncertain', 'offer' => ''];
        }
    }
    if ($inThread) {
        return ['quote' => 'yes', 'offer' => $offer];
    }
    if (!$deep || $offer === '' || $msg === []) {
        return ['quote' => 'no', 'offer' => $offer];
    }
    $state = flow_inkorg_close_quoted_quote($thread, $email)['state'];
    if ($state === 'hit') {
        return ['quote' => 'yes', 'offer' => $offer];
    }
    if ($state === 'error' || $state === 'timeout') {
        return ['quote' => 'uncertain', 'offer' => $offer];
    }
    return ['quote' => 'no', 'offer' => $offer];
}

/**
 * @param array<string,mixed> $thread
 */
function flow_inkorg_thread_list_reminder(array $thread, string $offer, string $email): int
{
    if ($offer !== '') {
        $match = flow_inkorg_close_quoted_reminder($thread, $offer, $email, (string) ($thread['contact_id'] ?? ''));
        if ($match['state'] === 'match') {
            return (int) $match['id'];
        }
    }
    $tid = (string) ($thread['id'] ?? '');
    $found = 0;
    $emails = [];
    foreach (flow_list_reminders(flow_store(), true) as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        $note = (string) ($rem['note'] ?? '');
        $remEmail = mb_strtolower(trim((string) ($rem['email'] ?? '')));
        $byThread = $tid !== '' && flow_lead_reminder_has_thread($note, $tid);
        $byEmail = $email !== '' && $remEmail !== '' && $email === $remEmail;
        if (!$byThread && !$byEmail) {
            continue;
        }
        if ($remEmail !== '') {
            $emails[$remEmail] = true;
        }
        if ($found === 0) {
            $found = (int) $rem['id'];
        }
    }
    if (count($emails) > 1) {
        return 0;
    }
    return $found;
}

/**
 * inbox.threads. mailbox är hq eller branch, owner är ett personnamn.
 * status är open, closed eller all. limit och offset paginerar.
 * Svaret har ärende, namn, status, produkt, ägare, offert, påminnelse och datum. Ingen adress.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_threads_list_hook(array $in): array
{
    $status = mb_strtolower(trim((string) ($in['status'] ?? 'all')));
    if (!in_array($status, ['open', 'closed', 'all'], true)) {
        return ['ok' => false, 'error' => 'status'];
    }
    $boxRaw = trim((string) ($in['mailbox'] ?? ''));
    $ownerRaw = trim((string) ($in['owner'] ?? ''));
    $company = '';
    $owner = '';
    $apply = static function (string $raw) use (&$company, &$owner): bool {
        if ($raw === '') {
            return true;
        }
        if (str_contains($raw, '@')) {
            $email = function_exists('flow_normalize_person_email') ? (flow_normalize_person_email($raw) ?? '') : '';
            $info = $email !== '' && function_exists('flow_gp_staff_emails') ? (flow_gp_staff_emails()[$email] ?? null) : null;
            if (!is_array($info)) {
                return false;
            }
            $company = $company !== '' ? $company : (string) ($info['company'] ?? '');
            $owner = $owner !== '' ? $owner : (string) ($info['name'] ?? '');
            return $owner !== '';
        }
        $norm = function_exists('flow_normalize_company') ? (flow_normalize_company($raw) ?? '') : '';
        if ($norm === 'hq' || $norm === 'branch' || $raw === 'hq' || $raw === 'branch') {
            $company = $norm !== '' ? $norm : $raw;
            return true;
        }
        $owner = $raw;
        return true;
    };
    if (!$apply($boxRaw) || !$apply($ownerRaw)) {
        return ['ok' => false, 'error' => 'okänd brevlåda'];
    }
    $limit = array_key_exists('limit', $in) && $in['limit'] !== '' && $in['limit'] !== null ? (int) $in['limit'] : 50;
    $limit = max(1, min(100, $limit));
    $offset = max(0, (int) ($in['offset'] ?? 0));
    $deep = flow_inkorg_flag_on($in['deep'] ?? null);
    $viewFilter = mb_strtolower(trim((string) ($in['filter'] ?? '')));
    if ($viewFilter !== '' && $viewFilter !== 'service') {
        return ['ok' => false, 'error' => 'okänt filter'];
    }
    $staff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
    $svc = ['types' => ['Support', 'Bokning/ombokning'], 'status' => ['open']];
    if ($viewFilter === 'service' && function_exists('flow_inkorg_views')) {
        foreach (flow_inkorg_views() as $view) {
            if (!is_array($view)) {
                continue;
            }
            $isService = (string) ($view['id'] ?? '') === 'v-servicekund' || mb_strtolower(trim((string) ($view['name'] ?? ''))) === 'service';
            if ($isService) {
                $svc = (array) ($view['filter'] ?? []);
                break;
            }
        }
    }
    if ($viewFilter === 'service' && $company !== '') {
        $svc['company'] = $company;
    }
    $serviceTypes = $viewFilter === 'service' ? array_values(array_map('strval', (array) ($svc['types'] ?? []))) : [];
    $serviceStatuses = $viewFilter === 'service' ? array_values(array_map('strval', (array) ($svc['status'] ?? []))) : [];
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    $sqlList = $store instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql();
    $total = 0;
    if ($sqlList) {
        $ownerIds = [];
        $ownerOffers = [];
        if ($owner !== '') {
            foreach ($staff as $id => $name) {
                $id = (string) $id;
                $name = (string) $name;
                if (mb_strtolower($name) === mb_strtolower($owner) || mb_strtolower($id) === mb_strtolower($owner)) {
                    $ownerIds[] = $id;
                }
            }
            foreach ($company !== '' ? [$company] : flow_company_scan_ids() as $offerCompany) {
                foreach (['sol', 'batteri', 'laddbox'] as $offer) {
                    if (mb_strtolower(flow_lead_quote_owner_name($offer, $offerCompany)) === mb_strtolower($owner)) {
                        $ownerOffers[] = $offer;
                    }
                }
            }
        }
        try {
            $found = $store->pageInboxThreads($status, $company, $ownerIds, $owner, $ownerOffers, $serviceTypes, $serviceStatuses, $limit, $offset);
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'lista'];
        }
        $total = (int) $found['total'];
        $ids = $found['ids'];
        $metas = $store->threadsByIds($ids);
        $messages = $store->messagesForThreads($ids);
        $page = [];
        foreach ($ids as $id) {
            $page[] = flow_inkorg_thread_row($id, $messages[$id] ?? [], (array) ($metas[$id] ?? []));
        }
    } else {
        $matched = [];
        foreach (flow_inkorg_threads() as $thread) {
            if (!is_array($thread) || !empty($thread['deleted'])) {
                continue;
            }
            $threadCompany = (string) ($thread['company'] ?? '');
            if ($company !== '' && $threadCompany !== $company) {
                continue;
            }
            $threadStatus = (string) ($thread['status'] ?? 'open');
            if ($status !== 'all' && $threadStatus !== $status) {
                continue;
            }
            $lead = flow_auto_quote_lead_message($thread);
            $cheapOffer = $lead === [] ? '' : flow_lead_infer_offer($lead, (array) ($thread['tags'] ?? []));
            $assignee = (string) ($thread['assignee'] ?? '');
            $ownerName = '';
            if ($assignee !== '' && isset($staff[$assignee])) {
                $ownerName = (string) $staff[$assignee];
            } elseif ($assignee !== '') {
                $ownerName = $assignee;
            } elseif ($cheapOffer !== '') {
                $ownerName = flow_lead_quote_owner_name($cheapOffer, $threadCompany);
            }
            if ($owner !== '' && mb_strtolower($ownerName) !== mb_strtolower($owner) && mb_strtolower($assignee) !== mb_strtolower($owner)) {
                continue;
            }
            if ($viewFilter === 'service' && !flow_inkorg_thread_matches($thread, $svc)) {
                continue;
            }
            $matched[] = $thread;
        }
        $total = count($matched);
        $page = array_slice($matched, $offset, $limit);
    }
    if ($deep) {
        $primeEmails = [];
        foreach ($page as $thread) {
            if (is_array($thread)) {
                $primeEmails[] = flow_inkorg_quote_email_of($thread);
            }
        }
        flow_auto_quote_sent_prime($primeEmails);
    }
    $rows = [];
    foreach ($page as $thread) {
        $threadCompany = (string) ($thread['company'] ?? '');
        $threadStatus = (string) ($thread['status'] ?? 'open');
        $view = flow_inkorg_thread_quote_view($thread, $deep);
        $offer = (string) $view['offer'];
        $assignee = (string) ($thread['assignee'] ?? '');
        $ownerName = '';
        if ($assignee !== '' && isset($staff[$assignee])) {
            $ownerName = (string) $staff[$assignee];
        } elseif ($assignee !== '') {
            $ownerName = $assignee;
        } elseif ($offer !== '') {
            $ownerName = flow_lead_quote_owner_name($offer, $threadCompany);
        }
        $msg = flow_auto_quote_lead_message($thread);
        $cust = $msg !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
        $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        if ($email === '') {
            $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        }
        $when = (string) ($thread['updated_at'] ?? '');
        $stamp = flow_auto_sent_stamp($when);
        $rows[] = [
            'thread_id' => (string) ($thread['id'] ?? ''),
            'name' => flow_inkorg_thread_public_name($thread),
            'mailbox' => $threadCompany,
            'status' => $threadStatus,
            'product' => flow_inkorg_offer_label($offer),
            'owner' => str_contains($ownerName, '@') ? '' : $ownerName,
            'quote_sent' => (string) $view['quote'],
            'reminder_id' => flow_inkorg_thread_list_reminder($thread, $offer, $email),
            'date' => $stamp !== '' ? substr($stamp, 0, 10) : '',
        ];
    }
    return [
        'ok' => true,
        'mailbox' => $company,
        'owner' => str_contains($owner, '@') ? '' : $owner,
        'status' => $status,
        'deep' => $deep ? 1 : 0,
        'filter' => $viewFilter,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'threads' => $rows,
    ];
}

/**
 * inbox.link_reminder. Kopplar en befintlig påminnelse till ärendet med mail-raden.
 * dry=1 är standard. Olika produkter länkas inte. Filial blir 403.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_link_reminder_hook(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $tid = trim((string) ($in['thread_id'] ?? ''));
    $rid = (int) ($in['reminder_id'] ?? 0);
    if ($tid === '' || $rid < 1) {
        return ['ok' => false, 'error' => 'thread_id och reminder_id krävs'];
    }
    $thread = flow_auto_thread_by_id($tid);
    if ($thread === null || !empty($thread['deleted'])) {
        return ['ok' => false, 'error' => 'not_found', 'thread_id' => $tid];
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    if ($company !== '' && !flow_inkorg_company_manual($company)) {
        return [
            'ok' => false,
            'dry' => $dry ? 1 : 0,
            'thread_id' => $tid,
            'reminder_id' => $rid,
            'status' => 403,
            'reason' => 'skrivskyddad',
        ];
    }
    $rem = flow_store()->getReminder($rid);
    if (!is_array($rem)) {
        return ['ok' => false, 'error' => 'not_found', 'thread_id' => $tid, 'reminder_id' => $rid];
    }
    $msg = flow_auto_quote_lead_message($thread);
    $offer = $msg === [] ? '' : flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    $remOffer = flow_inkorg_reminder_offer($rem);
    if ($offer !== '' && $remOffer !== '' && $offer !== $remOffer) {
        return [
            'ok' => false,
            'dry' => $dry ? 1 : 0,
            'thread_id' => $tid,
            'reminder_id' => $rid,
            'reason' => 'påminnelsen gäller annan produkt',
        ];
    }
    $note = (string) ($rem['note'] ?? '');
    $linked = flow_inkorg_reminder_links_thread($rem, $tid);
    if ($linked && ($offer !== '' || $remOffer !== '')) {
        return [
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'thread_id' => $tid,
            'reminder_id' => $rid,
            'linked' => 1,
            'reason' => 'redan länkad',
        ];
    }
    if ($dry) {
        return [
            'ok' => true,
            'dry' => 1,
            'thread_id' => $tid,
            'reminder_id' => $rid,
            'linked' => 0,
            'reason' => 'skulle länkas',
        ];
    }
    if ($offer === '' && $remOffer !== '') {
        flow_inkorg_stamp_offer($tid, $remOffer);
        $offer = $remOffer;
    }
    if (!$linked) {
        flow_lead_reminder_append($rem, $tid);
    }
    if ($offer !== '' && $remOffer === '') {
        $label = flow_inkorg_offer_label($offer);
        $title = trim((string) ($rem['title'] ?? ''));
        if ($label !== 'okänd produkt' && flow_inkorg_product_from_text($title) === '') {
            $next = $title === '' ? $label : $title . ' – ' . $label;
            flow_update_reminder(flow_store(), $rid, ['title' => $next]);
        }
    }
    return [
        'ok' => true,
        'dry' => 0,
        'thread_id' => $tid,
        'reminder_id' => $rid,
        'linked' => 1,
        'reason' => 'länkad',
    ];
}

function flow_inkorg_reminder_is_test(array $rem): bool
{
    if (flow_auto_test_name((string) ($rem['title'] ?? '')) || flow_auto_test_name((string) ($rem['customer_name'] ?? ''))) {
        return true;
    }
    $email = mb_strtolower(trim((string) ($rem['email'] ?? '')));
    if ($email === '') {
        return false;
    }
    return flow_auto_test_email($email) || flow_auto_selftest_deliver_to($email) !== '';
}

/**
 * Billiga testmärken. Läser inte mejlbrödtexten.
 *
 * @param array<string,mixed> $t
 */
function flow_inkorg_thread_test_mark(array $t): bool
{
    if (!empty($t['test_lead']) || !empty($t['is_test'])) {
        return true;
    }
    $labels = is_array($t['labels'] ?? null) ? $t['labels'] : [];
    if (!empty($labels['is_test'])) {
        return true;
    }
    $tid = (string) ($t['id'] ?? '');
    if ($tid !== '' && str_starts_with($tid, 'autotest-')) {
        return true;
    }
    $msgs = [];
    foreach (['first', 'last'] as $key) {
        if (is_array($t[$key] ?? null)) {
            $msgs[] = $t[$key];
        }
    }
    foreach (is_array($t['messages'] ?? null) ? $t['messages'] : [] as $m) {
        if (is_array($m)) {
            $msgs[] = $m;
        }
    }
    foreach ($msgs as $msg) {
        if (!empty($msg['test']) || !empty($msg['is_test'])) {
            return true;
        }
        $msgLabels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
        if (!empty($msgLabels['is_test'])) {
            return true;
        }
        $name = trim((string) ($msg['from_name'] ?? ''));
        if ($name !== '' && flow_auto_test_name($name)) {
            return true;
        }
        $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        if ($email === '') {
            continue;
        }
        if (flow_auto_test_email($email) || flow_auto_selftest_deliver_to($email) !== '') {
            return true;
        }
    }

    return false;
}

/** @param array<string,mixed> $t */
function flow_inkorg_thread_is_test(array $t): bool
{
    if (flow_inkorg_thread_test_mark($t)) {
        return true;
    }
    // Trådrutan får inte vänta på en brödtextparsning. Märket räcker.
    if (function_exists('flow_inkorg_ix_part') && flow_inkorg_ix_part() === 'thread') {
        return false;
    }
    $msg = is_array($t['first'] ?? null) ? $t['first'] : [];
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $name = trim((string) ($cust['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($msg['from_name'] ?? ''));
    }
    if (flow_auto_test_name($name)) {
        return true;
    }
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if ($email === '') {
        $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    }
    if ($email === '') {
        return false;
    }

    return flow_auto_test_email($email) || flow_auto_selftest_deliver_to($email) !== '';
}

function flow_inkorg_note_is_mail_line(string $line): bool
{
    return preg_match('/^\s*mail:\s+\S/iu', $line) === 1;
}

/** «mail: https://flowstack.example.test/…p=inkorg&id=…» var som helst, även med &amp;. */
function flow_inkorg_reminder_mail_url(string $text): string
{
    if (preg_match('/mail:\s*(https?:\/\/(?:www\.)?(?:flow\.eu|flowstack\.example\.test)\/\S*?p=inkorg(?:&|&amp;)id=[A-Za-z0-9_%.\-]+)/iu', $text, $m) !== 1) {
        return '';
    }
    $url = str_replace('&amp;', '&', (string) $m[1]);
    return rtrim($url, '.,);');
}

function flow_inkorg_reminder_field_is_inkorg_mail(string $value): bool
{
    $value = trim($value);
    if ($value === '') {
        return false;
    }
    if (flow_inkorg_reminder_mail_url($value) !== '') {
        return true;
    }
    return preg_match('/https?:\/\/(?:www\.)?(?:flow\.eu|flowstack\.example\.test)\/\S*p=inkorg/iu', $value) === 1;
}

/** Tom Tel/E-post/Adress var som helst på raden, inte bara ensamma på en egen rad. */
function flow_inkorg_reminder_has_empty_labels(string $note): bool
{
    return preg_match('/(?:Tel|E-post|Adress)\s*:\s*(?=\s*(?:(?:Tel|E-post|Adress)\s*:|mail:|$))/imu', $note) === 1;
}

/**
 * Trasig inkorgsanteckning: tomma etiketter var som helst, «mail:» plus inkorgsadress
 * var som helst, eller «, Sverige» tillsammans med en adressrad.
 *
 * @return array{url:string,address:string,phone:string,email:string,hit:bool}
 */
function flow_inkorg_reminder_note_issue(string $note): array
{
    $empty = ['url' => '', 'address' => '', 'phone' => '', 'email' => '', 'hit' => false];
    $url = flow_inkorg_reminder_mail_url($note);
    $labels = function_exists('flow_reminder_note_labeled_values')
        ? flow_reminder_note_labeled_values($note)
        : ['phone' => '', 'email' => '', 'address' => ''];
    $emptyLabels = flow_inkorg_reminder_has_empty_labels($note);
    $sverige = preg_match('/,\s*Sverige\b/iu', $note) === 1
        && preg_match('/(?:Adress\s*:|mail:\s*https?:|(?<!\d)2\d{2}\s?\d{2}(?!\d))/iu', $note) === 1;
    $hit = $url !== '' || $emptyLabels || $sverige;
    if (!$hit) {
        return $empty;
    }
    return [
        'url' => $url,
        'address' => (string) ($labels['address'] ?? ''),
        'phone' => (string) ($labels['phone'] ?? ''),
        'email' => (string) ($labels['email'] ?? ''),
        'hit' => true,
    ];
}

function flow_inkorg_reminder_note_strip(string $note): string
{
    $text = function_exists('flow_reminder_note_without_moved_labels')
        ? flow_reminder_note_without_moved_labels($note)
        : trim($note);
    $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
    $keep = [];
    foreach ($lines as $line) {
        if (function_exists('flow_reminder_note_is_mail_link') && flow_reminder_note_is_mail_link($line)) {
            continue;
        }
        $line = preg_replace('/\s*mail:\s*https?:\/\/(?:www\.)?(?:flow\.eu|flowstack\.example\.test)\/\S*?p=inkorg(?:&|&amp;)id=[A-Za-z0-9_%.\-]+/iu', ' ', $line) ?? $line;
        $line = trim(preg_replace('/\s{2,}/', ' ', $line) ?? $line);
        if ($line !== '') {
            $keep[] = $line;
        }
    }
    $text = trim(implode("\n", $keep));
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
}

/** Order, bokad tid eller Fortnox. De rörs inte av rättningskrokarnas skrivning. */
function flow_inkorg_reminder_fix_blocked(array $row): bool
{
    if ((int) ($row['booking_id'] ?? 0) > 0) {
        return true;
    }
    if (function_exists('flow_parse_tags') && in_array('vunnen', flow_parse_tags($row['tags'] ?? []), true)) {
        return true;
    }
    if (!function_exists('flow_purchase_get')) {
        return false;
    }
    $purchase = flow_purchase_get((int) ($row['id'] ?? 0));
    return is_array($purchase);
}

/** Kundens e-post från ärendet (Grok eller formulär) eller kontakten. Aldrig en säljare. */
function flow_inkorg_reminder_lookup_email(array $rem): string
{
    $tid = trim((string) ($rem['thread_id'] ?? ''));
    if ($tid === '') {
        $tid = function_exists('flow_reminder_thread_from_text')
            ? flow_reminder_thread_from_text((string) ($rem['note'] ?? ''))
            : '';
    }
    if ($tid !== '' && function_exists('flow_auto_thread_by_id')) {
        $thread = flow_auto_thread_by_id($tid);
        if (is_array($thread)) {
            $msg = function_exists('flow_inkorg_thread_form_message')
                ? flow_inkorg_thread_form_message($thread)
                : [];
            if ($msg === []) {
                $msg = (array) ($thread['first'] ?? []);
            }
            $email = $msg !== [] ? flow_inkorg_reminder_customer_email($msg) : '';
            $storedEmail = flow_norm_email((string) ($thread['customer_email'] ?? ''));
            $hook = (string) ($thread['customer_source'] ?? '') === 'hook';
            if (flow_inkorg_reminder_email_ok($storedEmail) && ($email === '' || $hook || !flow_inkorg_reminder_email_ok($email))) {
                return $storedEmail;
            }
            if ($email === '') {
                $stored = (array) ($thread['lead_customer'] ?? []);
                $email = (string) ($stored['email'] ?? '');
            }
            if (flow_inkorg_reminder_email_ok($email)) {
                return mb_strtolower($email);
            }
        }
    }
    $cid = trim((string) ($rem['contact_id'] ?? ''));
    if ($cid !== '' && function_exists('flow_kontakt_get') && function_exists('flow_kontakt_row_email')) {
        $contact = flow_kontakt_get($cid);
        if (is_array($contact)) {
            $email = flow_kontakt_row_email($contact);
            if (flow_inkorg_reminder_email_ok($email)) {
                return mb_strtolower($email);
            }
        }
    }
    $own = (string) ($rem['email'] ?? '');
    if (flow_inkorg_reminder_email_ok($own)) {
        return mb_strtolower($own);
    }
    return '';
}

/**
 * inbox.reminder_epost. inkorg.reminder_epost och inbox.reminder_notes är samma anrop.
 * dry=1 är standard. Listar id för trasiga anteckningar, ingen kunddata.
 * dry=0 tar bort Tel, E-post, Adress och mail-raden, sätter e-post, ärende, postnummer och ort.
 * Hittas ingen e-post lämnas anteckningen. Ordrar, bokade tider och Fortnox rörs inte.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_reminder_epost_hook(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : !isset($in['dry']);
    $only = (int) ($in['id'] ?? 0);
    $ids = [];
    $unchanged = [];
    foreach (flow_list_reminders(flow_store(), true) as $rem) {
        if (!is_array($rem)) {
            continue;
        }
        $id = (int) ($rem['id'] ?? 0);
        if ($id < 1 || ($only > 0 && $id !== $only)) {
            continue;
        }
        $note = (string) ($rem['note'] ?? '');
        $issue = flow_inkorg_reminder_note_issue($note);
        $customer = function_exists('flow_reminder_automation_customer')
            ? flow_reminder_automation_customer($rem)
            : [
                'email' => (string) ($rem['email'] ?? ''),
                'address' => (string) ($rem['address'] ?? ''),
                'ort' => (string) ($rem['ort'] ?? ''),
                'postal' => (string) ($rem['postal'] ?? ''),
            ];
        $emailBroken = flow_inkorg_reminder_field_is_inkorg_mail((string) ($customer['email'] ?? ''));
        if (empty($issue['hit']) && !$emailBroken) {
            continue;
        }
        if (flow_inkorg_reminder_fix_blocked($rem)) {
            continue;
        }
        $ids[] = $id;
        if ($dry) {
            continue;
        }
        $email = flow_inkorg_reminder_lookup_email($rem);
        if ($email === '' && (string) ($issue['email'] ?? '') !== '') {
            $email = (string) $issue['email'];
        }
        $hasContact = $email !== '' || $emailBroken || (string) ($issue['phone'] ?? '') !== '' || (string) ($issue['address'] ?? '') !== '';
        if (!$hasContact) {
            $unchanged[] = ['id' => $id, 'reason' => 'no_email'];
            continue;
        }
        $url = (string) $issue['url'];
        if ($url === '' && $emailBroken) {
            $url = flow_inkorg_reminder_mail_url((string) ($rem['email'] ?? ''));
        }
        $tid = '';
        if ($url !== '' && function_exists('flow_reminder_thread_from_text')) {
            $tid = flow_reminder_thread_from_text(str_replace('&amp;', '&', $url));
        }
        if ($tid === '' && function_exists('flow_reminder_thread_from_text')) {
            $tid = flow_reminder_thread_from_text(str_replace('&amp;', '&', $note));
        }
        $fields = ['note' => flow_inkorg_reminder_note_strip($note)];
        if (!flow_inkorg_reminder_email_ok((string) ($customer['email'] ?? ''))) {
            $fields['email'] = $email;
        }
        if (trim((string) ($rem['phone'] ?? '')) === '' && (string) ($issue['phone'] ?? '') !== '') {
            $fields['phone'] = (string) $issue['phone'];
        }
        $place = flow_inkorg_reminder_place_fields((string) $issue['address']);
        $currentAddress = trim((string) ($customer['address'] ?? ''));
        if ($place['address'] !== '' && ($currentAddress === '' || preg_match('/,\s*Sverige\b/iu', $currentAddress) === 1)) {
            $fields['address'] = $place['address'];
        }
        if ($place['ort'] !== '' && trim((string) ($customer['ort'] ?? '')) === '') {
            $fields['ort'] = $place['ort'];
        }
        if ($place['postal'] !== '' && trim((string) ($customer['postal'] ?? '')) === '') {
            $fields['postal'] = $place['postal'];
        }
        flow_update_reminder(flow_store(), $id, $fields);
        if ($tid !== '' && function_exists('flow_reminder_remember_thread')) {
            flow_reminder_remember_thread(flow_store(), $id, $tid);
        }
    }
    sort($ids);
    return [
        'ok' => true,
        'action' => 'inbox.reminder_epost',
        'dry' => $dry ? 1 : 0,
        'count' => count($ids),
        'ids' => $ids,
        'unchanged' => $unchanged,
    ];
}

function flow_inkorg_mail_line_thread_id(string $line): string
{
    if (preg_match('/(?:^|[?&])id=([^&\s]+)/', $line, $m) !== 1) {
        return '';
    }
    return rawurldecode($m[1]);
}

/**
 * Hook inbox.mail_links. inkorg.mail_links är samma anrop. dry=1 är standard.
 * Lägger bara till en saknad mail-rad på en öppen, riktig påminnelse. Högst en rad per ärende.
 * Klara påminnelser, testpåminnelser och testärenden rörs inte. Inget annat fält rörs.
 * Importerade Help Scout-ärenden får ingen länk.
 */
function flow_inkorg_mail_links_hook(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : !isset($in['dry']);
    $reminders = flow_list_reminders(flow_store(), true);
    $threads = flow_inkorg_threads();
    $changes = [];
    foreach ($reminders as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        if (!empty($rem['completed_at']) || flow_inkorg_reminder_is_test($rem)) {
            continue;
        }
        $note = (string) ($rem['note'] ?? '');
        $remEmail = mb_strtolower(trim((string) ($rem['email'] ?? '')));
        $remContact = trim((string) ($rem['contact_id'] ?? ''));
        $add = [];
        foreach ($threads as $t) {
            if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($t)) {
                continue;
            }
            if (flow_inkorg_thread_is_test($t)) {
                continue;
            }
            $tid = (string) ($t['id'] ?? '');
            if ($tid === '' || flow_lead_reminder_has_thread($note, $tid)) {
                continue;
            }
            $msg = (array) ($t['first'] ?? []);
            $cust = flow_lead_customer($msg);
            $custEmail = mb_strtolower(trim((string) ($cust['email'] ?? '')));
            $fromEmail = mb_strtolower(trim((string) ($msg['from'] ?? '')));
            $matchEmail = $custEmail !== '' ? $custEmail : ($cust['platform'] === '' ? $fromEmail : '');
            $byNote = str_contains($note, 'id=' . $tid) || ($tid !== '' && str_contains($note, rawurlencode($tid)));
            $byEmail = $remEmail !== '' && $matchEmail !== '' && $remEmail === $matchEmail;
            $byContact = $remContact !== '' && $remContact === (string) ($t['contact_id'] ?? '');
            if ($byNote || $byEmail || $byContact) {
                $add[$tid] = true;
            }
        }
        if ($add === []) {
            continue;
        }
        $cur = $rem;
        $added = 0;
        foreach (array_keys($add) as $tid) {
            $line = 'mail: ' . flow_lead_mail_url((string) $tid);
            if (str_contains((string) ($cur['note'] ?? ''), $line)) {
                continue;
            }
            $added++;
            if ($dry) {
                $noteNow = rtrim((string) ($cur['note'] ?? ''));
                $cur['note'] = $noteNow === '' ? $line : $noteNow . "\n" . $line;
                continue;
            }
            $cur = flow_auto_reminder_ensure_mail($cur, (string) $tid);
        }
        if ($added === 0) {
            continue;
        }
        $changes[] = ['id' => (int) $rem['id'], 'added' => $added];
    }
    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'changed' => count($changes), 'reminders' => $changes];
}

/**
 * inbox.mail_links_dedupe. inkorg.mail_links_dedupe är samma anrop. dry=1 är standard.
 * Bara klara testpåminnelser. Tar bort dubbletter av mail-rader och rader som pekar på testärenden.
 * dry=1 skriver inget. Svaret har id och antal borttagna rader. Ingen adress.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_mail_links_dedupe(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : !isset($in['dry']);
    $threads = [];
    foreach (flow_inkorg_threads() as $t) {
        $threads[(string) ($t['id'] ?? '')] = $t;
    }
    $changes = [];
    foreach (flow_list_reminders(flow_store(), true) as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        if (empty($rem['completed_at']) || !flow_inkorg_reminder_is_test($rem)) {
            continue;
        }
        $lines = preg_split('/\R/', (string) ($rem['note'] ?? ''));
        if (!is_array($lines)) {
            continue;
        }
        $seen = [];
        $kept = [];
        $removed = 0;
        foreach ($lines as $line) {
            if (!flow_inkorg_note_is_mail_line($line)) {
                $kept[] = $line;
                continue;
            }
            $tid = flow_inkorg_mail_line_thread_id($line);
            $isTest = ($tid !== '' && str_starts_with($tid, 'autotest-'))
                || ($tid !== '' && isset($threads[$tid]) && flow_inkorg_thread_is_test($threads[$tid]));
            if ($isTest) {
                $removed++;
                continue;
            }
            $key = $tid !== '' ? $tid : trim($line);
            if (isset($seen[$key])) {
                $removed++;
                continue;
            }
            $seen[$key] = true;
            $kept[] = $line;
        }
        if ($removed === 0) {
            continue;
        }
        $changes[] = ['id' => (int) $rem['id'], 'removed' => $removed];
        if ($dry) {
            continue;
        }
        $next = implode("\n", $kept);
        try {
            flow_update_reminder(flow_store(), (int) $rem['id'], ['note' => $next]);
        } catch (Throwable $e) {
        }
    }
    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'changed' => count($changes), 'reminders' => $changes];
}

/** Hook inbox.trash_leads. inkorg.trash_leads är samma anrop. Bara läsning: ärende, produkt, när och vem. Ingen kundtext. */
function flow_inkorg_trash_leads_hook(array $in = []): array
{
    unset($in);
    $meta = function_exists('flow_inkorg_threads_meta') ? flow_inkorg_threads_meta() : [];
    $rows = [];
    foreach (flow_inkorg_threads() as $t) {
        if (empty($t['deleted']) || !flow_lead_trash_protected($t)) {
            continue;
        }
        $m = (array) ($meta[$t['id']] ?? []);
        $rows[] = [
            'thread' => (string) $t['id'],
            'offer' => flow_lead_infer_offer((array) ($t['first'] ?? []), (array) ($t['tags'] ?? [])),
            'deleted_at' => (string) ($m['deleted_at'] ?? ''),
            'deleted_by' => (string) ($m['deleted_by'] ?? ''),
            'status' => (string) ($t['status'] ?? ''),
        ];
    }
    return ['ok' => true, 'count' => count($rows), 'leads' => $rows];
}



// flow_offer_branch_sent_record står kvar i fasaden src/inkorg_auto.php (pensionerad JSON-reserv branch-offer-sends.json, no-new-json).

function flow_form_order_hook(FlowStore $store, array $in): array
{
    if (!function_exists('flow_form_order_match') || !function_exists('flow_form_order_parse')) {
        return ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'orders' => []];
    }
    $skipFortnox = function_exists('flow_webshop_fortnox_param_off') && flow_webshop_fortnox_param_off($in);
    $pushed = function_exists('flow_webshop_fortnox_skip_push')
        ? flow_webshop_fortnox_skip_push($skipFortnox)
        : ['depth' => 0, 'on' => false];
    try {
        return flow_form_order_hook_run($store, $in, $skipFortnox);
    } finally {
        if (function_exists('flow_webshop_fortnox_skip_pop')) {
            flow_webshop_fortnox_skip_pop($pushed);
        }
    }
}

function flow_form_order_hook_run(FlowStore $store, array $in, bool $skipFortnox): array
{
    $stamp = static function (array $row) use ($skipFortnox): array {
        if (!$skipFortnox) {
            return $row;
        }
        $row['fortnox'] = 'skipped_param';
        if (isset($row['orders']) && is_array($row['orders'])) {
            foreach ($row['orders'] as $i => $order) {
                if (is_array($order)) {
                    $order['fortnox'] = 'skipped_param';
                    $row['orders'][$i] = $order;
                }
            }
        }
        if (isset($row['applied']) && is_array($row['applied'])) {
            foreach ($row['applied'] as $i => $order) {
                if (is_array($order)) {
                    $order['fortnox'] = 'skipped_param';
                    $row['applied'][$i] = $order;
                }
            }
        }

        return $row;
    };
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : true;
    $order = trim((string) ($in['order'] ?? ''));
    $rows = [];
    foreach (flow_inkorg_messages() as $msg) {
        if (!is_array($msg) || !flow_form_order_match($msg)) {
            continue;
        }
        $parsed = flow_form_order_parse($msg);
        $number = (string) ($parsed['number'] ?? '');
        if ($order !== '' && $number !== $order) {
            continue;
        }
        $rid = $number !== '' ? flow_form_order_existing($store, (string) ($parsed['company'] ?? flow_company_fallback()), $number) : 0;
        $row = [
            'id' => (string) ($msg['id'] ?? ''),
            'thread_id' => (string) ($msg['thread_id'] ?? ''),
            'subject' => (string) ($msg['subject'] ?? ''),
            'number' => $number,
            'offer' => (string) ($parsed['offer'] ?? ''),
            'reminder_id' => $rid,
            'would_create' => $rid === 0 && $number !== '',
        ];
        $refresh = function_exists('flow_webshop_flag_on') && flow_webshop_flag_on($in['refresh'] ?? null);
        if ($refresh && $rid > 0 && $order !== '' && function_exists('flow_webshop_refresh_from_mail')) {
            $row['refresh'] = flow_webshop_refresh_from_mail($store, $rid, $msg, true);
        }
        $rows[] = $row;
    }
    if ($dry) {
        return $stamp(['ok' => true, 'dry' => 1, 'sent' => 0, 'orders' => $rows]);
    }
    if ($order === '') {
        return $stamp(['ok' => false, 'dry' => 0, 'error' => 'ange order', 'sent' => 0, 'orders' => $rows]);
    }
    $applied = [];
    foreach (flow_inkorg_messages() as $msg) {
        if (!is_array($msg) || !flow_form_order_match($msg)) {
            continue;
        }
        $parsed = flow_form_order_parse($msg);
        if ((string) ($parsed['number'] ?? '') !== $order) {
            continue;
        }
        $done = flow_form_order_act($msg);
        $refresh = function_exists('flow_webshop_flag_on') && flow_webshop_flag_on($in['refresh'] ?? null);
        $rid = (int) ($done['reminder_id'] ?? 0);
        if ($refresh && $rid > 0 && function_exists('flow_webshop_refresh_from_mail')) {
            $done['refresh'] = flow_webshop_refresh_from_mail($store, $rid, $msg, false);
        }
        $applied[] = $done;
    }

    return $stamp(['ok' => true, 'dry' => 0, 'sent' => 0, 'orders' => $rows, 'applied' => $applied]);
}
