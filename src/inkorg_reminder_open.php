<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Öppna inkorgsärenden som redan har en påminnelse.
 * Listan är bara id, datum och orsak. Inga namn och inga adresser.
 *
 * Graph sätter thread_key till konversations-id, så ett nytt Wix-formulär
 * blir ett eget ärende. flow_lead_process och flow_create_reminder kopplade
 * påminnelsen till en tråd och stängde inte syskonen. close_quoted kräver
 * dessutom offert på just det ärendet. Den här filen stänger alla öppna
 * träffar när en påminnelse skapas eller kopplas, utom ett kundsvar som
 * just öppnat ärendet (reopened_at). Hooken inbox.close_with_reminder
 * stänger även de, med confirm=CONFIRM.
 */

function flow_inkorg_reminder_company_key(array $rem): string
{
    $raw = (string) ($rem['company'] ?? '');
    if (function_exists('flow_normalize_company')) {
        $norm = flow_normalize_company($raw);
        return is_string($norm) ? $norm : '';
    }

    return in_array($raw, flow_company_scan_ids(), true) ? $raw : '';
}

function flow_inkorg_reminder_email_usable(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }
    if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return false;
    }
    if (function_exists('flow_lead_platform') && flow_lead_platform($email) !== '') {
        return false;
    }
    if (function_exists('flow_auto_service_recipient') && flow_auto_service_recipient($email)) {
        return false;
    }

    return true;
}

function flow_inkorg_hs_like_id(string $id): bool
{
    return preg_match('/^hs[-_]/i', $id) === 1;
}

/** Kundadressen på ärendet. Tom om den inte går att använda. */
function flow_inkorg_open_thread_email(array $thread): string
{
    $lead = is_array($thread['lead_customer'] ?? null) ? $thread['lead_customer'] : [];
    if (!function_exists('flow_contacts_inbox_contact_email')) {
        require_once __DIR__ . '/contacts_strict.php';
    }
    $candidates = [
        flow_contacts_inbox_contact_email($thread),
        (string) ($thread['customer_email'] ?? ''),
        (string) ($lead['email'] ?? ''),
    ];
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    if ($first !== [] && function_exists('flow_lead_customer')) {
        try {
            $cust = flow_lead_customer($first);
            if (is_array($cust)) {
                $candidates[] = (string) ($cust['email'] ?? '');
            }
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $candidates[] = (string) ($first['from'] ?? '');
    foreach ($candidates as $raw) {
        $email = mb_strtolower(trim($raw));
        if (flow_inkorg_reminder_email_usable($email)) {
            return $email;
        }
    }

    return '';
}

function flow_inkorg_open_view_status(array $thread): bool
{
    if (!empty($thread['deleted'])) {
        return false;
    }
    $status = function_exists('flow_inkorg_thread_status')
        ? flow_inkorg_thread_status($thread)
        : (string) ($thread['status'] ?? '');

    return in_array($status, ['', 'open', 'waiting_customer', 'waiting_supplier'], true);
}

/**
 * $threadEmail: valfritt minne per tråd (null = inte räknat än). Räknas lat, högst en gång,
 * bara när påminnelsens e-post är användbar och tråd-id inte redan gav träff (klass-fart D).
 */
function flow_inkorg_open_reminder_match(array $thread, array $rem, ?string &$threadEmail = null): bool
{
    $tid = (string) ($thread['id'] ?? '');
    if ($tid !== '' && function_exists('flow_inkorg_reminder_links_thread') && flow_inkorg_reminder_links_thread($rem, $tid)) {
        return true;
    }
    $remEmail = mb_strtolower(trim((string) ($rem['email'] ?? '')));
    if (flow_inkorg_reminder_email_usable($remEmail)) {
        $threadEmail ??= flow_inkorg_open_thread_email($thread);
        if ($threadEmail !== '' && $remEmail === $threadEmail) {
            return true;
        }
    }
    $cid = trim((string) ($thread['contact_id'] ?? ''));
    $remCid = trim((string) ($rem['contact_id'] ?? ''));

    return $cid !== '' && $cid === $remCid;
}

function flow_inkorg_open_reminder_date(array $thread, array $rem): string
{
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    $raw = (string) ($first['received_at'] ?? $first['date'] ?? '');
    $ts = strtotime($raw);
    if ($ts === false || $ts <= 0) {
        $raw = (string) ($rem['created_at'] ?? $rem['due_at'] ?? '');
        $ts = strtotime($raw);
    }
    if ($ts === false || $ts <= 0) {
        return '';
    }

    return date('Y-m-d', $ts);
}

/**
 * other_thread: påminnelsen pekar på ett annat ärende, eller bara på kundmejl/kontakt.
 * hs_twin: ena id:t är hs-…
 * not_closed: påminnelsen är kopplad hit och ärendet är ändå öppet.
 * reopened_mail: ett nytt mejl satte reopened_at.
 * reopened_hook: inbox.reopen.
 * import_open: Help Scout-import eller promote lämnade det kopplade ärendet öppet.
 */
function flow_inkorg_open_reminder_cause(array $thread, array $rem): string
{
    $tid = (string) ($thread['id'] ?? '');
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if (trim((string) ($meta['reopened_at'] ?? '')) !== '') {
        return 'reopened_mail';
    }
    if (trim((string) ($meta['hook_reopened_at'] ?? '')) !== '') {
        return 'reopened_hook';
    }
    $linked = $tid !== '' && function_exists('flow_inkorg_reminder_links_thread') && flow_inkorg_reminder_links_thread($rem, $tid);
    $remTid = trim((string) ($rem['thread_id'] ?? ''));
    $noteTid = function_exists('flow_reminder_thread_from_text')
        ? flow_reminder_thread_from_text((string) ($rem['note'] ?? ''))
        : '';
    if (!$linked && (flow_inkorg_hs_like_id($tid) || flow_inkorg_hs_like_id($remTid) || flow_inkorg_hs_like_id($noteTid))) {
        return 'hs_twin';
    }
    if (!$linked) {
        return 'other_thread';
    }
    $import = (string) ($meta['import_source'] ?? '') === 'helpscout_import'
        || !empty($meta['helpscout_import'])
        || (string) ($thread['import_source'] ?? '') === 'helpscout_import'
        || (string) ($thread['source'] ?? '') === 'helpscout_import';
    if ($import) {
        return 'import_open';
    }

    return 'not_closed';
}

/**
 * Öppna ärenden i bolaget där kontakt, kundmejl eller tråd-id träffar en påminnelse.
 *
 * $onlyThreads: färdiga trådrader att loopa i stället för hela inkorgen (intag av ett mejl, #1316/#1318).
 * $onlyReminderId: bara den påminnelsens rader (samma rader som i hela svaret, filtrerade på reminder_id).
 *
 * @param list<array>|null $onlyThreads
 * @return list<array{thread_id:string,reminder_id:int,date:string,cause:string}>
 */
function flow_inkorg_open_with_reminder_rows(string $co, ?array $onlyThreads = null, ?int $onlyReminderId = null): array
{
    if (!in_array($co, flow_company_scan_ids(), true)) {
        return [];
    }
    if (!function_exists('flow_store') || !function_exists('flow_inkorg_threads')) {
        return [];
    }
    $reminders = [];
    try {
        $all = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), false);
    } catch (Throwable $e) {
        unset($e);
        return [];
    }
    foreach ($all as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        // Anroparen vill bara ha raderna för en påminnelse (syskonstängningen): övriga påminnelsers rader kastades förut.
        if ($onlyReminderId !== null && (int) ($rem['id'] ?? 0) !== $onlyReminderId) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($rem)) {
            continue;
        }
        $rc = flow_inkorg_reminder_company_key($rem);
        if ($rc !== '' && $rc !== $co) {
            continue;
        }
        $reminders[] = $rem;
    }
    $rows = [];
    if ($onlyThreads === null) {
        $GLOBALS['_FLOW_OPEN_REMINDER_FULL'] = (int) ($GLOBALS['_FLOW_OPEN_REMINDER_FULL'] ?? 0) + 1;
    }
    foreach ($onlyThreads ?? flow_inkorg_threads() as $thread) {
        if (!is_array($thread) || !flow_inkorg_open_view_status($thread)) {
            continue;
        }
        $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : (string) ($thread['company'] ?? '');
        if ($company !== $co) {
            continue;
        }
        $threadEmail = null;
        foreach ($reminders as $rem) {
            if (!flow_inkorg_open_reminder_match($thread, $rem, $threadEmail)) {
                continue;
            }
            $rows[] = [
                'thread_id' => (string) ($thread['id'] ?? ''),
                'reminder_id' => (int) ($rem['id'] ?? 0),
                'date' => flow_inkorg_open_reminder_date($thread, $rem),
                'cause' => flow_inkorg_open_reminder_cause($thread, $rem),
            ];
        }
    }
    usort($rows, static function (array $a, array $b): int {
        $byDate = strcmp((string) $b['date'], (string) $a['date']);
        if ($byDate !== 0) {
            return $byDate;
        }
        $byThread = strcmp((string) $a['thread_id'], (string) $b['thread_id']);
        if ($byThread !== 0) {
            return $byThread;
        }

        return ((int) $a['reminder_id']) <=> ((int) $b['reminder_id']);
    });

    return $rows;
}

/** inbox.open_with_reminder. Bara läsning. co krävs. */
function flow_inkorg_open_with_reminder(array $in): array
{
    $co = function_exists('flow_normalize_company') ? flow_normalize_company($in['co'] ?? $in['company'] ?? null) : null;
    if (!in_array($co, flow_company_scan_ids(), true)) {
        return ['ok' => false, 'error' => 'co saknas'];
    }

    return [
        'ok' => true,
        'co' => $co,
        'would_send' => false,
        'rows' => flow_inkorg_open_with_reminder_rows($co),
    ];
}

/**
 * Nytt lead som flow_lead_hook ännu inte har behandlat.
 * Syskonstängning får inte ta det förrän kroken har skrivit lead_customer eller lead_hook_at.
 */
function flow_inkorg_thread_awaits_lead_hook(array $thread): bool
{
    if (trim((string) ($thread['lead_hook_at'] ?? '')) !== '') {
        return false;
    }
    $cust = $thread['lead_customer'] ?? null;
    if (is_array($cust) && (trim((string) ($cust['email'] ?? '')) !== '' || trim((string) ($cust['name'] ?? '')) !== '')) {
        return false;
    }
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    $labels = (array) ($first['labels'] ?? $thread['labels'] ?? []);
    if ((string) ($labels['type'] ?? '') === 'Ny lead') {
        return true;
    }

    return function_exists('flow_inkorg_wix_known_product_offer') && flow_inkorg_wix_known_product_offer($first) !== '';
}

function flow_inkorg_open_thread_awaits_lead_hook(string $tid): bool
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_threads')) {
        return false;
    }
    $thread = function_exists('flow_inkorg_thread_one') ? flow_inkorg_thread_one($tid) : null;
    if (!is_array($thread)) {
        return false;
    }

    return flow_inkorg_thread_awaits_lead_hook($thread);
}

/** Kroken har sett tråden. Senare syskonstängning får ta den. */
function flow_inkorg_mark_lead_hook(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    try {
        flow_inkorg_thread_write($tid, static function (array $t): array {
            if (trim((string) ($t['lead_hook_at'] ?? '')) === '') {
                $t['lead_hook_at'] = date('c');
            }

            return $t;
        });
    } catch (Throwable $e) {
        unset($e);
    }
}

/** BRF, företag med flera laddare, eller utlandet. Samma håll som «BRF/företag – ring». */
function flow_inkorg_reminder_phone_hold(array $thread): bool
{
    foreach ((array) ($thread['drafts'] ?? []) as $draft) {
        if (!is_array($draft) || (string) ($draft['kind'] ?? '') !== 'note') {
            continue;
        }
        if (str_contains((string) ($draft['body'] ?? ''), 'BRF/företag – ring')) {
            return true;
        }
    }
    if (!function_exists('flow_auto_phone_only_kind')) {
        return false;
    }
    $msg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    $name = '';
    $lead = $thread['lead_customer'] ?? null;
    if (is_array($lead)) {
        $name = (string) ($lead['name'] ?? '');
    }
    $blob = trim(
        (string) ($msg['subject'] ?? '') . "\n"
        . (string) ($msg['body'] ?? '') . "\n"
        . (string) ($msg['body_text'] ?? '') . "\n"
        . $name
    );

    return $blob !== '' && flow_auto_phone_only_kind($blob) !== '';
}

/**
 * Lead med känd offertprodukt som ännu inte fått offert.
 * Sådana lämnas öppna tills offerten skickats. Övriga ärenden stängs som förut.
 */
/**
 * Ett ärende, utan att bygga om hela trådlistan.
 * Varm cache används. Annars en SQL-rad. JSON-läge faller tillbaka till listan.
 */
function flow_inkorg_thread_for_close(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '') {
        return null;
    }
    $memo = $GLOBALS['_FLOW_THREAD_FOR_CLOSE'] ?? null;
    if (is_array($memo) && array_key_exists($tid, $memo)) {
        $hit = $memo[$tid];

        return is_array($hit) ? $hit : null;
    }
    $thread = null;
    if (isset($GLOBALS['_FLOW_INKORG_THREADS']) && is_array($GLOBALS['_FLOW_INKORG_THREADS'])) {
        $fp = function_exists('flow_inkorg_messages_fp') && function_exists('flow_inkorg_threads_fp')
            ? flow_inkorg_messages_fp() . '|' . flow_inkorg_threads_fp()
            : null;
        if ($fp === null || (string) ($GLOBALS['_FLOW_INKORG_THREADS_FP'] ?? '') === $fp) {
            foreach ($GLOBALS['_FLOW_INKORG_THREADS'] as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $tid) {
                    $thread = $row;
                    break;
                }
            }
        }
    }
    if ($thread === null && function_exists('flow_inkorg_sql_store_live') && function_exists('flow_inkorg_sql_open_row')) {
        $store = flow_inkorg_sql_store_live();
        if ($store instanceof FlowPdoInkorgStore) {
            $row = flow_inkorg_sql_open_row($store, $tid);
            $thread = is_array($row) ? $row : null;
        }
    }
    if ($thread === null && function_exists('flow_auto_thread_by_id')) {
        $live = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
        if (!$live instanceof FlowPdoInkorgStore) {
            $thread = flow_auto_thread_by_id($tid);
        }
    }
    if (!isset($GLOBALS['_FLOW_THREAD_FOR_CLOSE']) || !is_array($GLOBALS['_FLOW_THREAD_FOR_CLOSE'])) {
        $GLOBALS['_FLOW_THREAD_FOR_CLOSE'] = [];
    }
    $GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid] = $thread;

    return $thread;
}

function flow_inkorg_reminder_quote_still_open(string $tid): bool
{
    $tid = trim($tid);
    if ($tid === '') {
        return false;
    }
    $thread = flow_inkorg_thread_for_close($tid);
    if (!is_array($thread) || flow_inkorg_reminder_phone_hold($thread)) {
        return false;
    }
    $msg = function_exists('flow_auto_quote_lead_message')
        ? flow_auto_quote_lead_message($thread)
        : (array) ($thread['first'] ?? []);
    if ($msg === [] || !function_exists('flow_lead_is_lead') || !flow_lead_is_lead($thread, $msg)) {
        return false;
    }
    if (!function_exists('flow_lead_infer_offer') || !function_exists('flow_auto_offer_is')) {
        return false;
    }
    $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    if (!flow_auto_offer_is($offer) || !function_exists('flow_inkorg_quote_was_sent')) {
        return false;
    }
    try {
        return !flow_inkorg_quote_was_sent($thread);
    } catch (Throwable $e) {
        unset($e);

        return false;
    }
}

function flow_inkorg_open_reminder_for_thread(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_open_with_reminder_rows') || !function_exists('flow_store')) {
        return null;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $co = is_array($thread) && function_exists('flow_inkorg_thread_company')
        ? flow_inkorg_thread_company($thread)
        : '';
    if (!in_array($co, flow_company_scan_ids(), true)) {
        return null;
    }
    $id = 0;
    // Bara den här trådens rader behövs. Hela trådlistan byggdes och matchades mot alla påminnelser (akut 10/12, 10 s p=inkorg).
    // thread_one ger samma rad som listan (SQL); utan SQL-lager eller om tråden saknas där: hela listan som förut.
    $only = null;
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (is_array($thread) && (string) ($thread['id'] ?? '') === $tid && $store instanceof FlowPdoInkorgStore) {
        $only = [$thread];
    }
    foreach (flow_inkorg_open_with_reminder_rows($co, $only) as $row) {
        if ((string) ($row['thread_id'] ?? '') !== $tid) {
            continue;
        }
        $id = (int) ($row['reminder_id'] ?? 0);
        if ($id > 0) {
            break;
        }
    }
    if ($id < 1) {
        return null;
    }
    try {
        $row = flow_store()->getReminder($id);
    } catch (Throwable $e) {
        unset($e);

        return null;
    }

    return is_array($row) && (int) ($row['id'] ?? 0) > 0 ? $row : null;
}

/**
 * Offerten är skickad. Stäng om en påminnelse redan finns, antingen den som
 * skickades in eller en öppen påminnelse kopplad till ärendet.
 */
function flow_inkorg_close_open_after_sent_quote(string $tid, ?array $rem = null): void
{
    $tid = trim($tid);
    if ($tid === '') {
        return;
    }
    if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
        $rem = null;
        if (function_exists('flow_lead_find_reminder')) {
            $found = flow_lead_find_reminder($tid, '');
            if (is_array($found) && (int) ($found['id'] ?? 0) > 0) {
                $rem = $found;
            }
        }
    }
    if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
        $rem = flow_inkorg_open_reminder_for_thread($tid);
    }
    if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
        return;
    }
    try {
        flow_inkorg_close_open_for_reminder($rem, true);
    } catch (Throwable $e) {
        unset($e);
    }
}

/**
 * Kör en skrivning som ändrar inkorgens trådar och lämnar liststämpeln i synk om den var färsk före (se
 * FlowPdoInkorgStore::withListStampSync). Utan SQL-lager körs skrivningen som den är.
 *
 * @param callable(): mixed $write
 */
function flow_inkorg_list_stamp_sync(callable $write): mixed
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;

    return $store instanceof FlowPdoInkorgStore ? $store->withListStampSync($write) : $write();
}

/**
 * Stänger bara den här tråden. Läser inte alla påminnelser eller alla trådar.
 * Samma regler: återöppnad, Kim, väntande offert och skrivskyddat bolag lämnas.
 *
 * @return list<string>
 */
function flow_inkorg_close_reminder_thread(array $rem, string $tid, bool $skipReopened = true): array
{
    $tid = trim($tid);
    $id = (int) ($rem['id'] ?? 0);
    if (!empty($GLOBALS['_FLOW_REMINDER_OPEN_CLOSING'])) {
        return [];
    }
    $key = $id . '|' . $tid;
    if ($id > 0 && $tid !== '' && isset($GLOBALS['_FLOW_REMINDER_CLOSE_DID'][$key])) {
        $cached = $GLOBALS['_FLOW_REMINDER_CLOSE_DID'][$key];

        return is_array($cached) ? $cached : [];
    }
    $GLOBALS['_FLOW_REMINDER_CLOSE_ONE'] = (int) ($GLOBALS['_FLOW_REMINDER_CLOSE_ONE'] ?? 0) + 1;
    $GLOBALS['_FLOW_REMINDER_OPEN_CLOSING'] = true;
    try {
        $closed = flow_inkorg_close_reminder_thread_work($rem, $tid, $skipReopened);
    } finally {
        unset($GLOBALS['_FLOW_REMINDER_OPEN_CLOSING']);
    }
    if ($id > 0 && $tid !== '') {
        if (!isset($GLOBALS['_FLOW_REMINDER_CLOSE_DID']) || !is_array($GLOBALS['_FLOW_REMINDER_CLOSE_DID'])) {
            $GLOBALS['_FLOW_REMINDER_CLOSE_DID'] = [];
        }
        $GLOBALS['_FLOW_REMINDER_CLOSE_DID'][$key] = $closed;
    }

    return $closed;
}

/** @return list<string> */
function flow_inkorg_close_reminder_thread_work(array $rem, string $tid, bool $skipReopened): array
{
    $tid = trim($tid);
    $id = (int) ($rem['id'] ?? 0);
    if ($tid === '' || $id < 1 || !function_exists('flow_inkorg_thread_write')) {
        return [];
    }
    if (function_exists('flow_inkorg_klassning_no_send') && flow_inkorg_klassning_no_send()) {
        return [];
    }
    if ($skipReopened && function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid)) {
        return [];
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if ($skipReopened && (trim((string) ($meta['reopened_at'] ?? '')) !== '' || trim((string) ($meta['hook_reopened_at'] ?? '')) !== '')) {
        return [];
    }
    if (flow_inkorg_reminder_quote_still_open($tid)) {
        return [];
    }
    $thread = flow_inkorg_thread_for_close($tid);
    if (!is_array($thread)) {
        return [];
    }
    $open = function_exists('flow_inkorg_open_view_status')
        ? flow_inkorg_open_view_status($thread)
        : in_array((string) ($meta['status'] ?? 'open'), ['', 'open', 'waiting_customer', 'waiting_supplier'], true);
    if (!$open) {
        return [];
    }
    $company = is_array($thread) && function_exists('flow_inkorg_thread_company')
        ? flow_inkorg_thread_company($thread)
        : (string) ($meta['company'] ?? '');
    if ($company !== '' && function_exists('flow_inkorg_company_live') && !flow_inkorg_company_live($company)) {
        return [];
    }
    $already = (string) ($meta['status'] ?? '') === 'closed';
    if ($already) {
        return [];
    }
    try {
        if (function_exists('flow_inkorg_mark_hook_closed')) {
            flow_inkorg_mark_hook_closed($tid, 'reminder');
        } else {
            flow_inkorg_thread_write($tid, static function (array $t): array {
                $t['status'] = 'closed';
                $t['hook_closed'] = 'reminder';
                unset($t['hook_reopened_at']);
                $t['updated_at'] = date('c');

                return $t;
            });
        }
    } catch (Throwable $e) {
        unset($e);

        return [];
    }
    unset($GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid]);
    $prev = $GLOBALS['_FLOW_REMINDER_CLOSED_THREADS'] ?? [];
    $GLOBALS['_FLOW_REMINDER_CLOSED_THREADS'] = array_values(array_unique(array_merge(
        is_array($prev) ? $prev : [],
        [$tid]
    )));

    return [$tid];
}

/**
 * Kontakt-id för påminnelsens telefon, via kontakter.index på owner_phone.
 * Högst fem träffar.
 *
 * @return array<string, true>
 */
function flow_inkorg_reminder_phone_contact_ids(array $rem): array
{
    $raw = trim((string) ($rem['phone'] ?? ''));
    if ($raw === '' || !function_exists('flow_norm_phone') || !function_exists('flow_contacts_inbox_by_phone')) {
        return [];
    }
    $phone = flow_norm_phone($raw);
    if ($phone === '') {
        return [];
    }
    $ids = [];
    foreach (flow_contacts_inbox_by_phone([$phone]) as $contact) {
        if (!is_array($contact)) {
            continue;
        }
        $id = trim((string) ($contact['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $ids[$id] = true;
        if (count($ids) >= 5) {
            break;
        }
    }

    return $ids;
}

/**
 * Ärenden för samma kontakt, kundmejl eller telefon. Listindex, inte hela inkorgen.
 * Högst 40 id.
 *
 * @param array<string, true> $phoneContacts
 * @return list<string>
 */
function flow_inkorg_reminder_party_thread_ids(array $rem, array $phoneContacts = []): array
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return [];
    }
    $ids = [];
    $push = static function (array $rows) use (&$ids): void {
        foreach ($rows as $row) {
            if (!is_array($row) || count($ids) >= 40) {
                return;
            }
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '' || isset($ids[$id])) {
                continue;
            }
            $ids[$id] = true;
        }
    };
    $cid = trim((string) ($rem['contact_id'] ?? ''));
    if ($cid !== '') {
        try {
            $push($store->listForContact($cid, 40));
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $email = mb_strtolower(trim((string) ($rem['email'] ?? '')));
    if (flow_inkorg_reminder_email_usable($email)) {
        try {
            $push($store->listForCustomer($email, 40));
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $seen = $cid !== '' ? [$cid => true] : [];
    foreach ($phoneContacts as $id => $_) {
        $id = trim((string) $id);
        if ($id === '' || isset($seen[$id]) || count($ids) >= 40) {
            continue;
        }
        $seen[$id] = true;
        try {
            $push($store->listForContact($id, 40));
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $own = trim((string) ($rem['thread_id'] ?? ''));
    if ($own !== '' && !isset($ids[$own]) && count($ids) < 40) {
        $ids[$own] = true;
    }

    return array_keys($ids);
}

/**
 * Stänger den angivna tråden och öppna syskon med samma kontakt, mejl eller telefon.
 * SQL använder listindex. Utan SQL-lager kastar den.
 *
 * @return list<string>
 */
function flow_inkorg_close_reminder_indexed(array $rem, string $primary, bool $skipReopened = true): array
{
    $primary = trim($primary);
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        flow_inkorg_sql_fail('inkorg');
    }
    $phoneContacts = flow_inkorg_reminder_phone_contact_ids($rem);
    $ids = [];
    if ($primary !== '') {
        $ids[$primary] = true;
    }
    foreach (flow_inkorg_reminder_party_thread_ids($rem, $phoneContacts) as $id) {
        $ids[$id] = true;
        if (count($ids) >= 40) {
            break;
        }
    }
    $closed = [];
    foreach (array_keys($ids) as $tid) {
        if ($tid !== $primary) {
            $thread = flow_inkorg_thread_for_close($tid);
            if (!is_array($thread)) {
                continue;
            }
            $threadCid = trim((string) ($thread['contact_id'] ?? ''));
            $phoneHit = $threadCid !== '' && isset($phoneContacts[$threadCid]);
            if (!$phoneHit && !flow_inkorg_open_reminder_match($thread, $rem)) {
                continue;
            }
            $cause = flow_inkorg_open_reminder_cause($thread, $rem);
            if ($skipReopened && in_array($cause, ['other_thread', 'hs_twin'], true) && flow_inkorg_thread_awaits_lead_hook($thread)) {
                continue;
            }
        }
        foreach (flow_inkorg_close_reminder_thread($rem, $tid, $skipReopened) as $one) {
            $closed[$one] = true;
        }
    }

    return array_keys($closed);
}

/**
 * Stänger öppna träffar för påminnelsen. Hoppar över reopened_at och hook_reopened_at
 * när $skipReopened är sant, så ett kundsvar inte stängs i samma veva.
 * Under sparning från inkorgen är `_FLOW_CLOSE_ONLY_THREAD` satt, och då stängs bara den tråden.
 * Syskon stängs av flow_inkorg_close_reminder_indexed innan den flaggan begränsar det här anropet.
 * $onlyThreads: färdiga kandidatrader i stället för hela inkorgen (intag, #1322). null = hela listan.
 *
 * @param list<array>|null $onlyThreads
 * @return list<string>
 */
function flow_inkorg_close_open_for_reminder(array $rem, bool $skipReopened = true, ?array $onlyThreads = null): array
{
    // Mätning (spans=close_open:ms/n): syskonstängningen är det största delsteget kvar i lead-steget (bänken).
    if (function_exists('flow_auto_span')) {
        return flow_auto_span('close_open', static fn (): array => flow_inkorg_close_open_for_reminder_run($rem, $skipReopened, $onlyThreads));
    }

    return flow_inkorg_close_open_for_reminder_run($rem, $skipReopened, $onlyThreads);
}

function flow_inkorg_close_open_for_reminder_run(array $rem, bool $skipReopened, ?array $onlyThreads): array
{
    $only = trim((string) ($GLOBALS['_FLOW_CLOSE_ONLY_THREAD'] ?? ''));
    if ($only !== '') {
        return flow_inkorg_close_reminder_thread($rem, $only, $skipReopened);
    }
    // Offertkön har sekunder kvar. Syskonstängningen läser hela inkorgen och körs inte i den här ticken.
    if (function_exists('flow_quote_drain_tick_deadline') && flow_quote_drain_tick_deadline() !== null) {
        return [];
    }
    if (!empty($GLOBALS['_FLOW_REMINDER_OPEN_CLOSING'])) {
        return [];
    }
    // Manuell offertsändning och påminnelsekoppling (inte tick): kandidaterna ur listindexet i stället för hela trådlistan,
    // samma urval som intaget (#1327). null (inget SQL-lager, tak nått, fel) = hela listan som förut.
    if ($onlyThreads === null && function_exists('flow_inkorg_reminder_candidate_threads')) {
        $own = null;
        $remTid = trim((string) ($rem['thread_id'] ?? ''));
        if ($remTid !== '' && function_exists('flow_inkorg_thread_one')) {
            $own = flow_inkorg_thread_one($remTid);
        }
        // Saknas påminnelsens tråd (eller thread_id tomt): ['id' => ''] ger own = '' och kandidatfunktionen lägger inte
        // till någon egen rad ($rows = $own !== '' ? [$thread] : []).
        $onlyThreads = flow_inkorg_reminder_candidate_threads($rem, is_array($own) ? $own : ['id' => '']);
    }
    if ($onlyThreads === null) {
        $GLOBALS['_FLOW_REMINDER_CLOSE_FULL'] = (int) ($GLOBALS['_FLOW_REMINDER_CLOSE_FULL'] ?? 0) + 1;
    }
    // Omklassning får lämna påminnelsen, men inte stänga det öppna ärendet.
    if (function_exists('flow_inkorg_klassning_no_send') && flow_inkorg_klassning_no_send()) {
        return [];
    }
    $id = (int) ($rem['id'] ?? 0);
    if ($id < 1 || !function_exists('flow_inkorg_mark_hook_closed')) {
        return [];
    }
    $co = flow_inkorg_reminder_company_key($rem);
    $companies = $co !== '' ? [$co] : flow_company_scan_ids();
    $GLOBALS['_FLOW_REMINDER_OPEN_CLOSING'] = true;
    $closed = [];
    try {
        $targets = [];
        foreach ($companies as $one) {
            foreach (flow_inkorg_open_with_reminder_rows($one, $onlyThreads, $id) as $row) {
                if ((int) ($row['reminder_id'] ?? 0) !== $id) {
                    continue;
                }
                $cause = (string) ($row['cause'] ?? '');
                if ($skipReopened && ($cause === 'reopened_mail' || $cause === 'reopened_hook')) {
                    continue;
                }
                $tid = (string) ($row['thread_id'] ?? '');
                if ($tid !== '' && in_array($cause, ['other_thread', 'hs_twin'], true) && flow_inkorg_open_thread_awaits_lead_hook($tid)) {
                    continue;
                }
                if ($tid === '') {
                    continue;
                }
                // Kims aktiva Filial-ärende styrs av branch_hs_close. Automatiken lämnar det öppet.
                if ($skipReopened && function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid)) {
                    continue;
                }
                // Lead med offertprodukt väntar tills offerten är skickad. Då stänger send_quote.
                // Utan produkt, BRF/företag – ring, kundsvar och Kim träffas inte här.
                if (flow_inkorg_reminder_quote_still_open($tid)) {
                    continue;
                }
                $targets[$tid] = true;
            }
        }
        foreach (array_keys($targets) as $tid) {
            try {
                flow_inkorg_mark_hook_closed($tid, 'reminder');
                $closed[] = $tid;
            } catch (Throwable $e) {
                unset($e);
            }
        }
    } finally {
        unset($GLOBALS['_FLOW_REMINDER_OPEN_CLOSING']);
    }
    if ($closed !== []) {
        $prev = $GLOBALS['_FLOW_REMINDER_CLOSED_THREADS'] ?? [];
        $GLOBALS['_FLOW_REMINDER_CLOSED_THREADS'] = array_values(array_unique(array_merge(
            is_array($prev) ? $prev : [],
            $closed
        )));
    }

    return $closed;
}

/**
 * Kandidatrader för syskonstängning vid intag (#1322, #1327): trådens egen rad plus de ärenden som
 * flow_inkorg_open_reminder_match kan träffa via påminnelsen: listindexets träffar (samma urval som
 * flow_inkorg_close_reminder_indexed, max 40), ärenden där något mejl nämner påminnelsens e-post (inkl. lead-parsad
 * e-post i brödtexten, max 100) och ärenden som påminnelsens anteckning länkar. null = hela listan: inget SQL-lager,
 * fel, tomt, e-post med udda tecken, något tak nått (40/40/100) eller över 100 id totalt.
 *
 * @return list<array>|null
 */
function flow_inkorg_reminder_candidate_threads(array $rem, array $thread): ?array
{
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return null;
    }
    try {
        $own = trim((string) ($thread['id'] ?? ''));
        $ids = [];
        $party = flow_inkorg_reminder_party_thread_ids($rem, flow_inkorg_reminder_phone_contact_ids($rem));
        if (count($party) >= 40) {
            return null;
        }
        foreach ($party as $id) {
            $ids[$id] = true;
        }
        $ids[trim((string) ($rem['thread_id'] ?? ''))] = true;
        $email = mb_strtolower(trim((string) ($rem['email'] ?? '')));
        if (flow_inkorg_reminder_email_usable($email)) {
            if (preg_match('/^[a-z0-9._+@-]+$/', $email) !== 1) {
                return null;
            }
            if (!function_exists('flow_inbox_messages')) {
                require_once __DIR__ . '/Inbox/Repository/MessageRepository.php';
            }
            $men = flow_inbox_messages($store->pdo())->threadIdsMentioningAny($email, 100);
            if (count($men) >= 100) {
                return null;
            }
            foreach ($men as $id) {
                $ids[$id] = true;
            }
        }
        // Länkade ärenden i anteckningen: «id=<tråd>» (flow_lead_mail_url). Samma gräns som flow_lead_reminder_has_thread.
        if (preg_match_all('/\bid=([^\s&#"\'<>]+)/', (string) ($rem['note'] ?? ''), $mm) > 0) {
            foreach ($mm[1] as $raw) {
                $raw = rtrim($raw, '.,;)');
                $pre = preg_match('/^[A-Za-z0-9_%-]+/', $raw, $pm) === 1 ? $pm[0] : '';
                foreach ([$raw, rawurldecode($raw), $pre, rawurldecode($pre)] as $c) {
                    $ids[$c] = true;
                }
            }
        }
        unset($ids[''], $ids[$own]);
        if (count($ids) > 100) {
            return null;
        }
        $rows = $own !== '' ? [$thread] : [];
        foreach (array_keys($ids) as $id) {
            $row = flow_inkorg_thread_for_close((string) $id);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
    } catch (Throwable $e) {
        unset($e);
        return null;
    }

    return $rows === [] ? null : $rows;
}

/** Nytt ärende: stäng det och syskonen om en påminnelse redan finns. Kundsvar med reopened_at lämnas. */
function flow_inkorg_close_open_for_thread(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || !empty($GLOBALS['_FLOW_REMINDER_OPEN_CLOSING']) || !function_exists('flow_inkorg_threads')) {
        return;
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if (trim((string) ($meta['reopened_at'] ?? '')) !== '' || trim((string) ($meta['hook_reopened_at'] ?? '')) !== '') {
        return;
    }
    $thread = function_exists('flow_inkorg_thread_one') ? flow_inkorg_thread_one($tid) : null;
    if ($thread === null) {
        return;
    }
    $co = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    if (!in_array($co, flow_company_scan_ids(), true)) {
        return;
    }
    $reminderId = 0;
    // Bara den här tråden behövs; hela listan byggs om vid varje intag och slog 9 s-taket (#1316/#1318).
    $only = (string) ($thread['id'] ?? '') === $tid ? [$thread] : null;
    foreach (flow_inkorg_open_with_reminder_rows($co, $only) as $row) {
        if ((string) ($row['thread_id'] ?? '') === $tid) {
            $reminderId = (int) ($row['reminder_id'] ?? 0);
            break;
        }
    }
    if ($reminderId < 1 || !function_exists('flow_get_reminder')) {
        return;
    }
    $rem = flow_get_reminder(flow_store(), $reminderId);
    if (is_array($rem)) {
        flow_inkorg_close_open_for_reminder($rem, true, flow_inkorg_reminder_candidate_threads($rem, $thread));
    }
}

/**
 * inbox.close_with_reminder. dry=1 är standard. dry=0 kräver confirm=CONFIRM.
 * Skickar inget.
 */
function flow_inkorg_close_with_reminder(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry')
        ? flow_auto_send_quote_is_dry($in)
        : (!array_key_exists('dry', $in) || !in_array($in['dry'], [0, '0', false], true));
    $co = function_exists('flow_normalize_company') ? flow_normalize_company($in['co'] ?? $in['company'] ?? null) : null;
    if (!in_array($co, flow_company_scan_ids(), true)) {
        return ['ok' => false, 'error' => 'co saknas'];
    }
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'dry' => 0, 'co' => $co, 'error' => 'confirm', 'would_send' => false];
    }
    $rows = flow_inkorg_open_with_reminder_rows($co);
    $closed = 0;
    if (!$dry) {
        $GLOBALS['_FLOW_REMINDER_OPEN_CLOSING'] = true;
        try {
            $seen = [];
            foreach ($rows as $i => $row) {
                $tid = (string) ($row['thread_id'] ?? '');
                if ($tid === '' || isset($seen[$tid])) {
                    $rows[$i]['closed'] = isset($seen[$tid]) ? 1 : 0;
                    continue;
                }
                try {
                    flow_inkorg_mark_hook_closed($tid, 'reminder');
                    $seen[$tid] = true;
                    $rows[$i]['closed'] = 1;
                    $closed++;
                } catch (Throwable $e) {
                    unset($e);
                    $rows[$i]['closed'] = 0;
                }
            }
        } finally {
            unset($GLOBALS['_FLOW_REMINDER_OPEN_CLOSING']);
        }
    } else {
        foreach ($rows as $i => $row) {
            unset($row);
            $rows[$i]['closed'] = 0;
        }
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'co' => $co,
        'would_send' => false,
        'closed' => $closed,
        'rows' => $rows,
    ];
}

function flow_inkorg_service_scan_dry(array $in): bool
{
    if (!array_key_exists('dry', $in)) {
        return true;
    }
    $dry = $in['dry'];
    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

function flow_inkorg_service_reminder_seller(array $rem): string
{
    $assignee = trim((string) ($rem['assignee'] ?? ''));
    if ($assignee !== '') {
        return $assignee;
    }
    $names = $rem['assignees'] ?? [];
    if (is_array($names) && $names !== []) {
        $out = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                $out[] = $name;
            }
        }
        if ($out !== []) {
            return implode(', ', $out);
        }
    }
    return trim((string) ($rem['person'] ?? ''));
}

function flow_inkorg_service_reminder_date(array $rem): string
{
    $raw = (string) ($rem['due_at'] ?? $rem['created_at'] ?? '');
    $ts = strtotime($raw);
    if ($ts === false || $ts <= 0) {
        return '';
    }
    return date('Y-m-d', $ts);
}

function flow_inkorg_service_thread_hit(array $thread): bool
{
    $messages = (array) ($thread['messages'] ?? []);
    $first = is_array($thread['first'] ?? null) ? $thread['first'] : (is_array($messages[0] ?? null) ? $messages[0] : []);
    $labels = (array) ($first['labels'] ?? $thread['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    if (in_array($type, ['Service', 'Support'], true)) {
        return true;
    }
    if (!function_exists('flow_inkorg_service_keywords') || !function_exists('flow_inkorg_message_blob')) {
        return false;
    }
    $blob = flow_inkorg_message_blob($first);
    foreach ($messages as $message) {
        if (is_array($message)) {
            $blob .= "\n" . flow_inkorg_message_blob($message);
        }
    }
    return flow_inkorg_service_keywords($blob);
}

/**
 * inbox.service_reminders_scan. Bara dry=1. Läser öppna påminnelser och stänger inget.
 *
 * @return list<array{id:int,address:string,seller:string,date:string}>
 */
function flow_inkorg_service_reminder_rows(): array
{
    if (!function_exists('flow_store')) {
        return [];
    }
    try {
        $all = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), false);
    } catch (Throwable $e) {
        unset($e);
        return [];
    }
    $rows = [];
    foreach ($all as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        if (!empty($rem['completed_at'])) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($rem)) {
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
        if (!is_array($thread) || !flow_inkorg_service_thread_hit($thread)) {
            continue;
        }
        $rows[] = [
            'id' => (int) $rem['id'],
            'address' => trim((string) ($rem['address'] ?? '')),
            'seller' => flow_inkorg_service_reminder_seller($rem),
            'date' => flow_inkorg_service_reminder_date($rem),
        ];
    }
    usort($rows, static function (array $a, array $b): int {
        $byDate = strcmp((string) $b['date'], (string) $a['date']);
        return $byDate !== 0 ? $byDate : ((int) $a['id']) <=> ((int) $b['id']);
    });
    return $rows;
}

/** inbox.service_reminders_scan. dry=1 är det enda läget. Inget stängs. */
function flow_inkorg_service_reminders_scan(array $in): array
{
    if (!flow_inkorg_service_scan_dry($in)) {
        return ['ok' => false, 'dry' => 0, 'error' => 'bara läsning', 'would_send' => false, 'closed' => 0, 'rows' => []];
    }
    return [
        'ok' => true,
        'dry' => 1,
        'would_send' => false,
        'closed' => 0,
        'rows' => flow_inkorg_service_reminder_rows(),
    ];
}
