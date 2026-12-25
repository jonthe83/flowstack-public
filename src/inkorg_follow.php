<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Svar efter första kontakten (Huvudkontor och Filial-ärenden som redan är i pipelinen).
 * Ingen ny automatisk offert. Stängd påminnelse öppnas hos samma ansvarig.
 * Köp, fråga eller kontaktbegäran får en kvittens från den personens brevlåda.
 */

function flow_follow_receipt_default(): string
{
    return 'Tack för ditt svar! Vi hörs på telefon de närmaste dagarna. Slå gärna en signal när du ser detta.';
}

function flow_follow_receipt_enabled(): bool
{
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    return !empty($set['follow_receipt_enabled']);
}

function flow_follow_receipt_text(): string
{
    $d = function_exists('flow_inkorg_json_file') ? flow_inkorg_json_file('settings.json') : null;
    $text = trim((string) (is_array($d) ? ($d['follow_receipt'] ?? '') : ''));
    return $text !== '' ? $text : flow_follow_receipt_default();
}

/**
 * @param array<string, mixed> $thread
 */
function flow_follow_in_pipeline(array $thread): bool
{
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : flow_company_fallback();
    if ($company !== 'branch' && in_array($company, flow_company_scan_ids(), true) && (!function_exists('flow_inkorg_company_live') || flow_inkorg_company_live($company))) {
        return true;
    }
    $tid = (string) ($thread['id'] ?? '');
    return $company === 'branch' && function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid);
}

/**
 * @param array<string, mixed> $thread
 */
function flow_follow_customer_count(array $thread): int
{
    $n = 0;
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m) || !empty($m['internal_note'])) {
            continue;
        }
        if (str_starts_with((string) ($m['source'] ?? ''), 'outbound')) {
            continue;
        }
        $from = (string) ($m['from'] ?? '');
        if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from)) {
            continue;
        }
        $n++;
    }
    return $n;
}

function flow_follow_signature_has_mobile(string $sig): bool
{
    return preg_match('/(?:\+46|0)\s*7(?:[\s\-]*\d){7,}/u', $sig) === 1;
}

function flow_follow_selftest_mode(): bool
{
    return !empty($GLOBALS['_FLOW_AUTO_SELFTEST'])
        || trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? '')) !== '';
}

/** Sams adresser, samma lista som självtestets deliver_to. */
function flow_follow_internal_address(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (function_exists('flow_auto_selftest_deliver_to') && flow_auto_selftest_deliver_to($email) !== '') {
        return true;
    }
    return function_exists('flow_auto_selftest_addresses') && in_array($email, flow_auto_selftest_addresses(), true);
}

/** Intern adress. Utanför självtestet får den inget automatiskt mejl, bara en anteckning. */
function flow_follow_quiet_address(string $email): bool
{
    if (flow_follow_selftest_mode()) {
        return false;
    }
    return flow_follow_internal_address($email);
}

/** Testadress ska inte få kvittens. Nya testlead går den vanliga håll-vägen. */
function flow_follow_receipt_address_blocked(string $email): bool
{
    if (flow_follow_selftest_mode()) {
        return false;
    }
    $email = mb_strtolower(trim($email));
    if (flow_follow_quiet_address($email)) {
        return true;
    }
    return function_exists('flow_auto_test_email') && flow_auto_test_email($email);
}

function flow_follow_platform_address(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (function_exists('flow_lead_platform') && flow_lead_platform($email) !== '') {
        return true;
    }
    if (function_exists('flow_inkorg_reply_blocked') && flow_inkorg_reply_blocked($email)) {
        return true;
    }
    return function_exists('flow_auto_service_recipient') && flow_auto_service_recipient($email);
}

/** Kundens adress. Formulärets avsändare (Wix m.fl.) är inte kunden. */
function flow_follow_party_email(string $parsed, string $from): string
{
    $parsed = mb_strtolower(trim($parsed));
    if ($parsed !== '' && !flow_follow_platform_address($parsed)) {
        return $parsed;
    }
    $from = mb_strtolower(trim($from));
    if ($from !== '' && !flow_follow_platform_address($from) && filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return $from;
    }
    return '';
}

/** Test- eller autotestpåminnelse, eller en påminnelse på en intern adress. */
function flow_follow_reminder_blocked(array $rem): bool
{
    if (flow_follow_selftest_mode()) {
        return !str_starts_with(trim((string) ($rem['thread_id'] ?? '')), 'autotest-');
    }
    if (function_exists('flow_inkorg_reminder_is_test') && flow_inkorg_reminder_is_test($rem)) {
        return true;
    }
    $tid = trim((string) ($rem['thread_id'] ?? ''));
    if ($tid !== '' && str_starts_with($tid, 'autotest-')) {
        return true;
    }
    if (preg_match('/\bautotest-/u', (string) ($rem['note'] ?? '')) === 1) {
        return true;
    }
    return flow_follow_internal_address(mb_strtolower(trim((string) ($rem['email'] ?? ''))));
}

/** @param array<string, mixed> $thread */
function flow_follow_thread_blocked(array $thread): bool
{
    if (flow_follow_selftest_mode()) {
        return false;
    }
    if (str_starts_with((string) ($thread['id'] ?? ''), 'autotest-')) {
        return true;
    }
    return function_exists('flow_inkorg_thread_is_test') && flow_inkorg_thread_is_test($thread);
}

function flow_follow_note_once(string $tid, string $text): void
{
    if ($tid === '' || $text === '' || !function_exists('flow_auto_note')) {
        return;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    foreach ((array) (is_array($thread) ? ($thread['drafts'] ?? []) : []) as $draft) {
        if (is_array($draft) && str_contains((string) ($draft['body'] ?? ''), $text)) {
            return;
        }
    }
    flow_auto_note($tid, $text);
}

/** Personens egen mall. Produkten väljer inte signatur. */
function flow_follow_signature_person(string $id, string $email, string $name, string $company): string
{
    $id = trim($id);
    $email = mb_strtolower(trim($email));
    $name = trim($name);
    $company = flow_company_pick($company);
    $people = function_exists('flow_people') ? flow_people() : [];
    foreach ($people as $person) {
        if (!is_array($person)) {
            continue;
        }
        $pid = (string) ($person['id'] ?? '');
        $pemail = mb_strtolower((string) ($person['email'] ?? ''));
        if ($id !== '' && $pid === $id) {
            return $pid;
        }
        if ($email !== '' && $pemail !== '' && $pemail === $email) {
            return $pid;
        }
    }
    foreach ($people as $person) {
        if (!is_array($person) || (string) ($person['company'] ?? '') !== $company) {
            continue;
        }
        if ($name !== '' && strcasecmp((string) ($person['name'] ?? ''), $name) === 0) {
            return (string) ($person['id'] ?? '');
        }
    }
    return '';
}

function flow_follow_signature_key(string $personId): string
{
    $map = flow_ext_template('inkorg_signature_keys');

    return is_array($map) ? (string) ($map[$personId] ?? '') : '';
}

/**
 * Signatur för den som skickar. $offer används inte.
 * Tom sträng när personen saknar en signatur med mobilnummer.
 */
function flow_follow_seller_signature(string $name, string $offer, string $company, string $email = '', string $id = ''): string
{
    unset($offer);
    $personId = flow_follow_signature_person($id, $email, $name, $company);
    $key = flow_follow_signature_key($personId);
    if ($key === '' || !function_exists('flow_auto_answer_signature')) {
        return '';
    }
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    $sig = flow_auto_answer_signature($key, $set, '', $company);
    if ($sig === '' || !flow_follow_signature_has_mobile($sig)) {
        return '';
    }
    return $sig;
}

/**
 * @return list<array{name:string,has_mobile:bool}>
 */
function flow_follow_signature_rows(): array
{
    $rows = flow_ext_template('inkorg_signature_rows');
    $rows = is_array($rows) ? $rows : [];
    $out = [];
    foreach ($rows as $row) {
        $sig = flow_follow_seller_signature($row['name'], $row['offer'], $row['company']);
        $out[] = [
            'name' => $row['name'],
            'has_mobile' => flow_follow_signature_has_mobile($sig),
        ];
    }
    return $out;
}

/** inbox.signatures_check. Bara namn och om signaturen har ett mobilnummer. */
function flow_follow_signatures_check(): array
{
    return ['ok' => true, 'sellers' => flow_follow_signature_rows()];
}

/**
 * @param array<string, mixed> $msg
 */
function flow_follow_wants_receipt(array $msg): bool
{
    if (function_exists('flow_inkorg_sales_block_reason') && flow_inkorg_sales_block_reason($msg) !== '') {
        return false;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $intent = (string) ($labels['intent'] ?? '');
    if ($intent === 'kop') {
        return true;
    }
    $case = (string) ($labels['case_intent'] ?? '');
    if ($case === '' && is_array($labels['case_class'] ?? null)) {
        $case = (string) ($labels['case_class']['intent'] ?? '');
    }
    if ($case === 'kopintresse') {
        return true;
    }
    if (trim((string) ($labels['question'] ?? '')) !== '') {
        return true;
    }
    $blob = mb_strtolower(trim((string) ($labels['reason'] ?? '')));
    return $blob !== '' && preg_match('/ring|kontakt|hör av|hor av|återkom|aterkom|signal/u', $blob) === 1;
}

/**
 * @param array<string, mixed> $msg
 */
function flow_follow_summary(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $text = trim((string) ($labels['question'] ?? ''));
    if ($text === '') {
        $text = trim((string) ($labels['reason'] ?? ''));
    }
    if ($text === '') {
        $text = trim((string) ($msg['body'] ?? ''));
    }
    $text = trim((string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $text));
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    if ($text === '') {
        return 'svar';
    }
    if (mb_strlen($text) > 80) {
        return rtrim(mb_substr($text, 0, 77)) . '…';
    }
    return $text;
}

/**
 * @param array<string, mixed> $msg
 */
function flow_follow_day(array $msg): string
{
    $raw = trim((string) (($msg['received_at'] ?? '') ?: ($msg['date'] ?? '')));
    try {
        $dt = new DateTimeImmutable($raw !== '' ? $raw : 'now');
    } catch (Throwable $e) {
        unset($e);
        $dt = new DateTimeImmutable('now');
    }
    return $dt->setTimezone(new DateTimeZone('Europe/Stockholm'))->format('d/m');
}

/**
 * @param array<string, mixed> $msg
 */
function flow_follow_line(array $msg): string
{
    return 'Kunden svarade ' . flow_follow_day($msg) . ': ' . flow_follow_summary($msg) . ', ring.';
}

/**
 * @param array<string, mixed> $rem
 */
function flow_follow_reminder_is_this_case(array $rem, string $tid): bool
{
    if ($tid === '') {
        return false;
    }
    if (trim((string) ($rem['thread_id'] ?? '')) === $tid) {
        return true;
    }
    return function_exists('flow_lead_reminder_has_thread')
        && flow_lead_reminder_has_thread((string) ($rem['note'] ?? ''), $tid);
}

/**
 * Kontakt-id för samma e-post, eller samma telefon när namnen inte säger emot varandra.
 *
 * @param array<string, mixed> $cust
 * @return list<string>
 */
function flow_follow_contact_ids(array $cust): array
{
    if (!function_exists('flow_kontakter_load')) {
        return [];
    }
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    $phone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($cust['phone'] ?? '')) : '';
    $name = (string) ($cust['name'] ?? '');
    try {
        $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
        if ($sql instanceof FlowPdoContactStore && function_exists('flow_inkorg_party_phone_forms')) {
            // Het väg (klassning av uppföljning): bara kontakter som index pekar ut, aldrig hela registret.
            $contacts = $sql->partyCandidates(
                array_values(array_filter([$email, function_exists('flow_kontakt_email') ? flow_kontakt_email($email) : ''], static fn (string $v): bool => $v !== '')),
                flow_inkorg_party_phone_forms((string) ($cust['phone'] ?? ''), $phone),
                []
            );
        } else {
            $contacts = flow_kontakter_load();
        }
    } catch (Throwable $e) {
        unset($e);
        return [];
    }
    if (!is_array($contacts)) {
        return [];
    }
    $ids = [];
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowEmail = function_exists('flow_kontakt_row_email') ? mb_strtolower(flow_kontakt_row_email($row)) : '';
        $rowPhone = function_exists('flow_kontakt_row_phone') ? flow_inkorg_party_phone(flow_kontakt_row_phone($row)) : '';
        $rowName = (string) ($row['name'] ?? '');
        $byEmail = $email !== '' && $rowEmail !== '' && $email === $rowEmail;
        $byPhone = $phone !== '' && $rowPhone !== '' && $phone === $rowPhone
            && trim($name) !== '' && trim($rowName) !== ''
            && function_exists('flow_inkorg_party_names_agree')
            && flow_inkorg_party_names_agree($name, $rowName);
        if ($byEmail || $byPhone) {
            $ids[] = (string) $id;
        }
    }
    return $ids;
}

/**
 * @param array<string, mixed> $rem
 * @param array<string, mixed> $cust
 * @param list<string> $contactIds
 */
function flow_follow_reminder_rank(array $rem, array $cust, array $contactIds, string $email, string $phone): int
{
    $rank = 0;
    $known = trim((string) ($cust['contact_id'] ?? ''));
    if ($known !== '' && !in_array($known, $contactIds, true)) {
        $contactIds[] = $known;
    }
    $remContact = trim((string) ($rem['contact_id'] ?? ''));
    if ($remContact !== '' && in_array($remContact, $contactIds, true)) {
        $rank = 1;
    }
    $party = function_exists('flow_follow_reminder_party') ? flow_follow_reminder_party($rem) : [
        'name' => (string) ($rem['customer_name'] ?? ''),
        'email' => (string) ($rem['email'] ?? ''),
        'phone' => (string) ($rem['phone'] ?? ''),
    ];
    $remPhone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($party['phone'] ?? '')) : '';
    $remName = (string) ($party['name'] ?? '');
    $custName = trim((string) ($cust['name'] ?? ''));
    $namesOk = $custName !== '' && trim($remName) !== ''
        && function_exists('flow_inkorg_party_names_agree')
        && flow_inkorg_party_names_agree($custName, $remName);
    if ($phone !== '' && $remPhone !== '' && $phone === $remPhone && $namesOk) {
        $rank = 2;
    }
    $remEmail = mb_strtolower(trim((string) ($party['email'] ?? '')));
    if ($email !== '' && $remEmail !== '' && $email === $remEmail) {
        $rank = 3;
    }
    return $rank;
}

/**
 * @param array<string, mixed> $cust
 * @return array<string, mixed>|null
 */
function flow_follow_find_reminder(array $cust, string $skipTid): ?array
{
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if (flow_follow_internal_address($email) || (function_exists('flow_auto_test_email') && flow_auto_test_email($email))) {
        $email = '';
    }
    $phone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($cust['phone'] ?? '')) : '';
    $contactIds = flow_follow_contact_ids($cust);
    $rows = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), true);
    $preload = [];
    foreach ($rows as $rem) {
        if (!is_array($rem)) {
            continue;
        }
        $cid = trim((string) ($rem['contact_id'] ?? ''));
        if ($cid !== '') {
            $preload[$cid] = $cid;
        }
    }
    if ($preload !== [] && function_exists('flow_contacts_sole_load_ids')) {
        flow_contacts_sole_load_ids(array_values($preload));
    }
    $best = null;
    $bestRank = 0;
    foreach ($rows as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($rem)) {
            continue;
        }
        if (flow_follow_reminder_blocked($rem)) {
            continue;
        }
        if ($skipTid !== '' && flow_follow_reminder_is_this_case($rem, $skipTid)) {
            continue;
        }
        $rank = flow_follow_reminder_rank($rem, $cust, $contactIds, $email, $phone);
        if ($rank === 0) {
            continue;
        }
        $open = empty($rem['completed_at']);
        $bestOpen = is_array($best) && empty($best['completed_at']);
        $newer = !is_array($best) || (int) $rem['id'] > (int) $best['id'];
        if ($best === null || $rank > $bestRank || ($rank === $bestRank && $open && !$bestOpen) || ($rank === $bestRank && $open === $bestOpen && $newer)) {
            $best = $rem;
            $bestRank = $rank;
        }
    }
    return $best;
}

/** Bara påminnelsen som hör till just detta autotest-ärende. */
function flow_follow_reminder_for_autotest(string $tid): ?array
{
    if ($tid === '' || !str_starts_with($tid, 'autotest-')) {
        return null;
    }
    $rows = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), true);
    foreach ($rows as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($rem)) {
            continue;
        }
        if (trim((string) ($rem['thread_id'] ?? '')) !== $tid) {
            continue;
        }
        return $rem;
    }
    return null;
}

/**
 * Kandidatärenden för dubblettspärren: de där «offert skickad» kan stå (anteckning, offertmejl, quote_sent, mail_queue, sent-logg).
 * En övermängd av ärendena som kan ge träff; kundmatchen görs sedan av flow_follow_prior_quote_scan som förut.
 * Null = ingen säker mängd (inget SQL-lager, kolumner saknas, fel, över taket): anroparen tar hela flow_inkorg_threads().
 *
 * @return list<string>|null
 */
function flow_follow_prior_quote_candidate_ids(string $tid): ?array
{
    $cap = 600;
    if (!empty($GLOBALS['_FLOW_FOLLOW_PRIOR_FULL']) || !empty($GLOBALS['_FLOW_INKORG_OPENING']) || !function_exists('flow_inkorg_sql_store_live') || !function_exists('flow_inbox_messages')) {
        return null;
    }
    try {
        $store = flow_inkorg_sql_store_live();
        if (!$store instanceof FlowPdoInkorgStore) {
            return null;
        }
        $set = flow_inbox_messages($store->pdo())->quotedThreadCandidates($cap);
        $queue = function_exists('flow_mail_queue_pdo') ? flow_mail_queue_pdo() : null;
        if ($set === null || !$queue instanceof PDO) {
            return null;
        }
        $set = array_merge($set, flow_mail_queue_sent_offer_all_thread_ids($queue, $cap));
        if (!function_exists('flow_inbox_sent_load')) {
            return null;
        }
        foreach (flow_inbox_sent_load() as $row) {
            if (is_array($row) && function_exists('flow_inkorg_resend_row_is_sent_quote') && flow_inkorg_resend_row_is_sent_quote($row)) {
                $set[] = (string) ($row['thread_id'] ?? '');
            } elseif (is_array($row) && !function_exists('flow_inkorg_resend_row_is_sent_quote')) {
                return null;
            }
        }
        $set = array_values(array_diff(array_unique(array_filter(array_map('strval', $set), static fn (string $id): bool => $id !== '')), [$tid]));

        return count($set) > $cap ? null : $set;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Finns i $threads ett annat, ej raderat, ej blockerat ärende med skickad offert till samma kund (e-post, telefon + namn eller kontakt)?
 *
 * @param iterable<mixed> $threads
 * @param array<string, mixed> $cust
 * @param list<string> $contactIds
 */
function flow_follow_prior_quote_scan(iterable $threads, string $tid, string $want, array $cust, string $email, string $phone, array $contactIds): bool
{
    foreach ($threads as $other) {
        if (!is_array($other) || (string) ($other['id'] ?? '') === $tid || !empty($other['deleted'])) {
            continue;
        }
        if (flow_follow_thread_blocked($other)) {
            continue;
        }
        $has = function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($other, $want);
        if (!$has) {
            continue;
        }
        $old = function_exists('flow_lead_customer') ? flow_lead_customer((array) ($other['first'] ?? [])) : [];
        $oldEmail = flow_follow_party_email((string) ($old['email'] ?? ''), (string) ($other['first']['from'] ?? ''));
        $oldPhone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($old['phone'] ?? '')) : '';
        $oldName = (string) ($old['name'] ?? ($other['first']['from_name'] ?? ''));
        $namesOk = !function_exists('flow_inkorg_party_names_agree') || flow_inkorg_party_names_agree((string) ($cust['name'] ?? ''), $oldName);
        $oldContact = trim((string) ($other['contact_id'] ?? ''));
        $same = ($email !== '' && $oldEmail !== '' && $email === $oldEmail)
            || ($phone !== '' && $oldPhone !== '' && $phone === $oldPhone && $namesOk)
            || ($oldContact !== '' && in_array($oldContact, $contactIds, true));
        if ($same) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $cust
 */
function flow_follow_prior_quote(array $thread, array $cust, bool $reply): bool
{
    $tid = (string) ($thread['id'] ?? '');
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if (flow_follow_internal_address($email)) {
        $email = '';
    }
    $phone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($cust['phone'] ?? '')) : '';
    $contactIds = flow_follow_contact_ids($cust);
    $want = function_exists('flow_auto_thread_classified_offer') ? flow_auto_thread_classified_offer($thread) : '';
    if ($reply && !flow_follow_thread_blocked($thread) && function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread, $want)) {
        return true;
    }
    $args = [$tid, $want, $cust, $email, $phone, $contactIds];
    $ids = flow_follow_prior_quote_candidate_ids($tid);
    if ($ids === null) {
        if (flow_follow_prior_quote_scan(flow_inkorg_threads(), ...$args)) {
            return true;
        }
    } else {
        foreach (array_chunk($ids, 100) as $chunk) {
            // Som hela listan: ärenden utan mejl (bara trådmeta) räknas inte.
            $open = array_filter(flow_inkorg_sql_store_live()->openThreads($chunk), static fn ($t): bool => is_array($t) && !empty($t['messages']));
            if (flow_follow_prior_quote_scan($open, ...$args)) {
                return true;
            }
        }
    }
    $rows = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), true);
    foreach ($rows as $rem) {
        if (!is_array($rem)) {
            continue;
        }
        if (flow_follow_reminder_blocked($rem)) {
            continue;
        }
        if (!$reply && flow_follow_reminder_is_this_case($rem, $tid)) {
            continue;
        }
        $note = (string) ($rem['note'] ?? '');
        $remOffer = function_exists('flow_inkorg_reminder_offer') ? flow_inkorg_reminder_offer($rem) : '';
        $mark = is_array($rem['quote_sent'] ?? null) ? $rem['quote_sent'] : [];
        $marked = function_exists('flow_quote_mark_matches_offer') && flow_quote_mark_matches_offer($mark, $want, $remOffer);
        $noted = function_exists('flow_quote_note_matches_offer') && flow_quote_note_matches_offer($note, $want, $remOffer);
        if (!$marked && !$noted) {
            continue;
        }
        if (flow_follow_reminder_rank($rem, $cust, $contactIds, $email, $phone) > 0) {
            return true;
        }
    }
    return false;
}

/**
 * @param array<string, mixed> $rem
 * @return array{name:string,email:string,company:string,id:string}
 */
function flow_follow_owner(array $rem): array
{
    $company = function_exists('flow_reminder_company') ? flow_reminder_company($rem) : (string) ($rem['company'] ?? flow_company_fallback());
    if (!in_array($company, flow_company_scan_ids(), true)) {
        $company = flow_company_scan_ids()[0] ?? '';
    }
    $personId = trim((string) ($rem['person'] ?? ''));
    foreach (flow_people() as $person) {
        if ($personId !== '' && (string) ($person['id'] ?? '') === $personId) {
            return [
                'name' => (string) ($person['name'] ?? ''),
                'email' => (string) ($person['email'] ?? ''),
                'company' => $company,
                'id' => $personId,
            ];
        }
    }
    $assignee = trim((string) ($rem['assignee'] ?? ''));
    if ($assignee === '' && is_array($rem['assignees'] ?? null)) {
        $assignee = trim((string) ($rem['assignees'][0] ?? ''));
    }
    $email = function_exists('flow_gp_person_email') ? flow_gp_person_email($assignee, $company) : '';
    return ['name' => $assignee, 'email' => $email, 'company' => $company, 'id' => $personId];
}

/**
 * @param array<string, mixed> $rem
 * @return array<string, mixed>
 */
function flow_follow_reopen(array $rem): array
{
    $id = (int) ($rem['id'] ?? 0);
    if ($id < 1 || empty($rem['completed_at'])) {
        return $rem;
    }
    try {
        $saved = flow_toggle_reminder(flow_store(), $id, false);
        return is_array($saved) ? $saved : $rem;
    } catch (Throwable $e) {
        unset($e);
        return $rem;
    }
}

function flow_follow_receipt_allowed(string $tid, string $msgId): bool
{
    if ($tid === '' || $msgId === '') {
        return false;
    }
    $meta = flow_inkorg_thread_meta($tid);
    $ids = array_map('strval', (array) ($meta['follow_receipt_msgs'] ?? []));
    if (in_array($msgId, $ids, true)) {
        return false;
    }
    $at = (int) ($meta['follow_receipt_at'] ?? 0);
    return $at < 1 || (time() - $at) >= 86400;
}

function flow_follow_receipt_stamp(string $tid, string $msgId): void
{
    flow_inkorg_thread_write($tid, static function (array $t) use ($msgId): array {
        $ids = array_values(array_filter(array_map('strval', (array) ($t['follow_receipt_msgs'] ?? []))));
        $ids[] = $msgId;
        $t['follow_receipt_msgs'] = array_slice($ids, -20);
        $t['follow_receipt_at'] = time();
        return $t;
    });
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $rem
 * @param array{name:string,email:string,company:string,id:string} $owner
 */
function flow_follow_send_receipt(array $thread, array $msg, array $rem, array $owner): bool
{
    if (function_exists('flow_inkorg_send_held') && flow_inkorg_send_held()) {
        return false;
    }
    $tid = (string) ($thread['id'] ?? '');
    $msgId = (string) ($msg['id'] ?? '');
    if (!flow_follow_receipt_allowed($tid, $msgId)) {
        return false;
    }
    $from = mb_strtolower(trim($owner['email']));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $override = trim((string) ($GLOBALS['_FLOW_AUTO_DELIVER_TO'] ?? ''));
    if ($override !== '') {
        $rcpt = function_exists('flow_auto_selftest_deliver_to') ? flow_auto_selftest_deliver_to($override) : '';
        if ($rcpt === '') {
            return false;
        }
    } else {
        if (function_exists('flow_lead_send_recipient')) {
            $resolved = flow_lead_send_recipient($msg, $thread);
            if (!empty($resolved['lead']) && (string) ($resolved['email'] ?? '') === '') {
                flow_follow_note_once($tid, 'Kvittens skickades inte: kundens e-post saknas i leaden.');
                return false;
            }
            $rcpt = mb_strtolower(trim((string) ($resolved['email'] ?? '')));
        } else {
            $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
            $rcpt = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        }
        if ($rcpt === '') {
            $rcpt = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        }
        if ($rcpt === '' || !filter_var($rcpt, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        if (function_exists('flow_auto_service_recipient') && flow_auto_service_recipient($rcpt)) {
            return false;
        }
        if (flow_follow_receipt_address_blocked($rcpt)) {
            flow_follow_note_once($tid, 'Kvittens skickades inte: adressen är intern eller ett test.');
            return false;
        }
    }
    $company = $owner['company'];
    $sig = flow_follow_seller_signature((string) $owner['name'], '', $company, $from, (string) $owner['id']);
    if ($sig === '') {
        flow_follow_note_once($tid, 'Kvittens skickades inte: avsändaren saknar signatur med mobilnummer.');
        return false;
    }
    $text = flow_follow_receipt_text() . "\n\n" . $sig;
    $html = function_exists('flow_auto_answer_html') ? flow_auto_answer_html($text) : nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    $subject = function_exists('flow_auto_reply_subject') ? flow_auto_reply_subject((string) ($msg['subject'] ?? '')) : (string) ($msg['subject'] ?? '');
    $firm = flow_company_name($company);
    $sendOpts = [
        'from_name' => trim($owner['name']) !== '' ? $owner['name'] . ', ' . $firm : $firm,
        'person_email' => $from,
        'branch_hs_kim' => $company === 'branch',
        'reply_to_graph_id' => trim((string) ($msg['graph_id'] ?? '')),
        'in_reply_to' => function_exists('flow_auto_reply_message_id') ? flow_auto_reply_message_id($msg) : '',
        'keep_subject' => true,
        'answer_only' => true,
        'guard_seller' => true,
        'seller_msg' => $msg,
    ];
    $send = static function () use ($company, $rcpt, $subject, $html, $sendOpts): array {
        $sent = flow_outbound_graph_send($company, $rcpt, $subject, $html, true, [], [], $sendOpts);
        if (empty($sent['ok'])) {
            if (class_exists('FlowSendOnceMiss')) {
                throw new FlowSendOnceMiss();
            }

            return ['ok' => false];
        }

        return $sent;
    };
    if (function_exists('flow_send_once')) {
        // Krav innan Graph. Misslyckat utskick släpper raden så nästa tick får försöka.
        $claimKey = hash('sha256', $tid . "\nkvittens\n" . $msgId);
        $once = flow_send_once('kvittens', $claimKey, 86400, $send);
        if (!empty($once['duplicate']) || !empty($once['miss']) || empty($once['result']['ok'])) {
            return false;
        }
        $sent = $once['result'];
    } else {
        try {
            $sent = $send();
        } catch (FlowSendOnceMiss) {
            return false;
        }
        if (empty($sent['ok'])) {
            return false;
        }
    }
    if (function_exists('flow_inbox_sent_record')) {
        $loggedFrom = trim((string) ($sent['from'] ?? ''));
        flow_inbox_sent_record($tid, 'auto', 'system', 'kvittens', ['from' => $loggedFrom !== '' ? $loggedFrom : $from]);
    }
    flow_follow_receipt_stamp($tid, $msgId);
    if (function_exists('flow_auto_note')) {
        $shown = trim((string) ($sent['from'] ?? ''));
        if ($shown === '') {
            $shown = $from;
        }
        flow_auto_note($tid, 'Kvittens skickad från ' . $shown . '.');
    }
    return true;
}

/** Test, självtest och autotest får inte skriva i en påminnelse. */
function flow_follow_may_touch_reminder(array $thread, array $msg, array $rem): bool
{
    $tid = (string) ($thread['id'] ?? '');
    if (flow_follow_selftest_mode() || str_starts_with($tid, 'autotest-')) {
        return false;
    }
    if (flow_follow_reminder_blocked($rem)) {
        return false;
    }
    $emails = [
        (string) ($msg['from'] ?? ''),
        (string) ($rem['email'] ?? ''),
    ];
    if (function_exists('flow_lead_customer')) {
        $cust = flow_lead_customer($msg);
        $emails[] = (string) ($cust['email'] ?? '');
    }
    foreach ($emails as $email) {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            continue;
        }
        if (flow_follow_internal_address($email)) {
            return false;
        }
        if (function_exists('flow_auto_test_email') && flow_auto_test_email($email)) {
            return false;
        }
    }
    return true;
}

function flow_follow_reminder_audit_path(): string
{
    return flow_inkorg_dir() . '/reminder-follow.jsonl';
}

/** @param array<string, mixed> $before */
function flow_follow_reminder_audit_write(array $before): void
{
    $id = (int) ($before['id'] ?? 0);
    if ($id < 1) {
        return;
    }
    $line = json_encode([
        'at' => date('c'),
        'id' => $id,
        'status' => empty($before['completed_at']) ? 'open' : 'closed',
        'completed_at' => (string) ($before['completed_at'] ?? ''),
        'person' => (string) ($before['person'] ?? ''),
        'assignee' => (string) ($before['assignee'] ?? ''),
        'note' => (string) ($before['note'] ?? ''),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line) || $line === '') {
        return;
    }
    if (function_exists('flow_log_line_append_raw') && flow_log_line_append_raw('reminder_follow', $line)) {
        return;
    }
    @file_put_contents(flow_follow_reminder_audit_path(), $line . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * @return list<array<string, mixed>>
 */
function flow_follow_reminder_audit_read(int $id, int $sinceTs): array
{
    if (function_exists('flow_log_reminder_read')) {
        $sql = flow_log_reminder_read('reminder_follow', $id, $sinceTs);
        if (is_array($sql)) {
            return $sql;
        }
    }
    $path = flow_follow_reminder_audit_path();
    if ($id < 1 || !is_file($path)) {
        return [];
    }
    $out = [];
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return [];
    }
    while (($line = fgets($fh)) !== false) {
        $row = json_decode(trim($line), true);
        if (!is_array($row) || (int) ($row['id'] ?? 0) !== $id) {
            continue;
        }
        $at = strtotime((string) ($row['at'] ?? '')) ?: 0;
        if ($sinceTs > 0 && $at < $sinceTs) {
            continue;
        }
        $out[] = $row;
    }
    fclose($fh);
    usort($out, static function (array $a, array $b): int {
        return strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? ''));
    });
    return $out;
}

function flow_follow_handle(array $thread, array $msg, array $rem, bool $reply): array
{
    $tid = (string) ($thread['id'] ?? '');
    $ownerBefore = flow_follow_owner($rem);
    $wasClosed = !empty($rem['completed_at']);
    $touch = flow_follow_may_touch_reminder($thread, $msg, $rem);
    if ($touch) {
        flow_follow_reminder_audit_write($rem);
        $rem = flow_follow_reopen($rem);
    }
    $owner = flow_follow_owner($rem);
    if ($owner['id'] === '' && $ownerBefore['id'] !== '') {
        $owner = $ownerBefore;
    }
    $wants = flow_follow_wants_receipt($msg);
    if ($touch && $wants && function_exists('flow_lead_reminder_append')) {
        $saved = flow_lead_reminder_append($rem, $tid, flow_follow_line($msg));
        if (is_array($saved)) {
            $rem = $saved;
        }
    }
    $receipt = false;
    if ($wants) {
        $msgId = (string) ($msg['id'] ?? '');
        if ($msgId !== '') {
            flow_inkorg_update($msgId, static function (array $row): array {
                $labels = (array) ($row['labels'] ?? []);
                $labels['type'] = 'Kräver åtgärd från oss';
                $labels['action'] = 'åtgärda';
                $labels['follow'] = 'atgard';
                $row['labels'] = $labels;
                return $row;
            });
        }
        if ($tid !== '') {
            try {
                flow_inkorg_thread_set($tid, 'open', null);
            } catch (Throwable $e) {
                unset($e);
            }
        }
        if (flow_follow_receipt_enabled()) {
            $receipt = flow_follow_send_receipt($thread, $msg, $rem, $owner);
        } elseif ($tid !== '') {
            flow_follow_note_once($tid, 'Kvittens skickades inte: kvittensutskick är av.');
        }
    } elseif ($reply && $tid !== '') {
        try {
            flow_inkorg_thread_set($tid, 'open', null);
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $fresh = flow_get_reminder(flow_store(), (int) ($rem['id'] ?? 0));
    if (is_array($fresh)) {
        $rem = $fresh;
    }
    return [
        'action' => 'follow',
        'quoted' => false,
        'reminder' => (int) ($rem['id'] ?? 0),
        'reopened' => $wasClosed && empty($rem['completed_at']) ? 1 : 0,
        'open' => empty($rem['completed_at']) ? 1 : 0,
        'owner' => $owner['id'] !== '' ? $owner['id'] : $ownerBefore['id'],
        'from' => $receipt ? $owner['email'] : '',
        'receipt' => $receipt ? 1 : 0,
    ];
}

/**
 * null = första kontakten, den vanliga offerten får köras.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array<string, mixed>|null
 */
function flow_follow_try(array $thread, array $msg): ?array
{
    if (isset($GLOBALS['FLOW_FOLLOW_TRY_WATCH']) && is_callable($GLOBALS['FLOW_FOLLOW_TRY_WATCH'])) {
        ($GLOBALS['FLOW_FOLLOW_TRY_WATCH'])();
    }
    if (!empty($thread['deleted']) || !flow_follow_in_pipeline($thread)) {
        return null;
    }
    $tidEarly = (string) ($thread['id'] ?? '');
    $selftestCase = flow_follow_selftest_mode() || str_starts_with($tidEarly, 'autotest-');
    if ($selftestCase && flow_follow_customer_count($thread) <= 1) {
        return null;
    }
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    if (empty($set['quote_enabled'])) {
        return null;
    }
    if (function_exists('flow_hs_import_frozen') && (flow_hs_import_frozen($msg) || flow_hs_import_frozen($thread))) {
        return null;
    }
    if (function_exists('flow_hs_import_no_auto') && (flow_hs_import_no_auto($msg) || flow_hs_import_no_auto($thread))) {
        return null;
    }
    if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg)) {
        return null;
    }
    if (function_exists('flow_inkorg_sales_block_reason')) {
        $salesBlock = flow_inkorg_sales_block_reason($msg);
        if ($salesBlock !== '') {
            if (flow_follow_customer_count($thread) <= 1) {
                return null;
            }
            $tidBlock = (string) ($thread['id'] ?? '');
            if (function_exists('flow_inkorg_sales_skip_log')) {
                flow_inkorg_sales_skip_log($tidBlock, (string) (($msg['labels']['type'] ?? '')), $salesBlock, 'kvitto');
            }
            return [
                'action' => 'skip',
                'why' => $salesBlock,
                'quoted' => false,
                'reminder' => 0,
                'reopened' => 0,
                'open' => 0,
                'owner' => '',
                'from' => '',
                'receipt' => 0,
            ];
        }
    }
    if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
        return null;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $junk = (string) ($labels['intent'] ?? '') === 'skrap' || (string) ($labels['type'] ?? '') === 'Skräp';
    $reply = flow_follow_customer_count($thread) > 1;
    if ($junk && !$reply) {
        return null;
    }
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $cust['email'] = flow_follow_party_email((string) ($cust['email'] ?? ''), (string) ($msg['from'] ?? ''));
    $tid = (string) ($thread['id'] ?? '');
    if ($selftestCase && $reply && str_starts_with($tid, 'autotest-')) {
        $own = flow_follow_reminder_for_autotest($tid);
        return is_array($own) ? flow_follow_handle($thread, $msg, $own, true) : null;
    }
    if (flow_follow_internal_address((string) $cust['email'])) {
        $cust['email'] = '';
    }
    if (function_exists('flow_follow_resolve_party')) {
        $cust = flow_follow_resolve_party($thread, $cust);
    }
    $fromAddr = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    $partyAddr = mb_strtolower(trim((string) $cust['email']));
    $testParty = function_exists('flow_auto_test_email') && (flow_auto_test_email($partyAddr) || flow_auto_test_email($fromAddr));
    $testMatch = function_exists('flow_test_lead_fields') ? flow_test_lead_fields($msg, $thread) : ['test' => false];
    if (!$selftestCase && ($testParty || !empty($testMatch['test']))) {
        if (flow_follow_customer_count($thread) > 1 && function_exists('flow_test_lead_log')) {
            flow_test_lead_log(
                'kvitto',
                (string) ($testMatch['reason'] ?? ($testParty ? 'test i mejl' : 'test')),
                (string) ($testMatch['email'] ?? $partyAddr),
                (string) ($testMatch['phone'] ?? '')
            );
            return [
                'action' => 'note',
                'quoted' => false,
                'reminder' => 0,
                'reopened' => 0,
                'open' => 0,
                'owner' => '',
                'from' => '',
                'receipt' => 0,
                'why' => 'testlead',
            ];
        }
        return null;
    }
    if (flow_follow_quiet_address((string) $cust['email']) || flow_follow_quiet_address($fromAddr)) {
        flow_follow_note_once($tid, 'Inget automatiskt mejl: intern eller självtest-adress.');
        return [
            'action' => 'note',
            'quoted' => false,
            'reminder' => 0,
            'reopened' => 0,
            'open' => 0,
            'owner' => '',
            'from' => '',
            'receipt' => 0,
            'why' => 'ingen kvittens till intern adress',
        ];
    }
    $rem = flow_follow_find_reminder($cust, $reply ? '' : $tid);
    $newForm = !$reply && function_exists('flow_lead_wix_kalkyl_sol') && flow_lead_wix_kalkyl_sol($msg);
    if ($rem === null && $newForm) {
        return null;
    }
    // Första kontakten. Uppföljning (flow_follow_handle) bara när offerten redan är skickad
    // i det här ärendet. En påminnelse utan offert får den första offerten.
    if (!$reply) {
        $quotedHere = function_exists('flow_quote_chain_thread_quoted') && flow_quote_chain_thread_quoted($tid);
        if (!$quotedHere) {
            return null;
        }
        $own = is_array($rem) ? $rem : (function_exists('flow_quote_chain_reminder_row') ? flow_quote_chain_reminder_row($thread) : null);
        if (is_array($own)) {
            return flow_follow_handle($thread, $msg, $own, false);
        }
        return [
            'action' => 'follow',
            'quoted' => false,
            'reminder' => 0,
            'reopened' => 0,
            'open' => 0,
            'owner' => '',
            'from' => '',
            'receipt' => 0,
            'why' => 'offerten är redan skickad',
        ];
    }
    // Först här: bygger hela trådlistan, behövs inte vid första kontakten (blocket ovan returnerar alltid).
    $priorQuote = flow_follow_prior_quote($thread, $cust, $reply);
    if (is_array($rem) && function_exists('flow_quote_chain_reminder_has_offer') && !flow_quote_chain_reminder_has_offer($rem) && !$priorQuote) {
        return null;
    }
    if ($rem === null) {
        if ($reply || !$priorQuote) {
            return null;
        }
        if (flow_follow_wants_receipt($msg)) {
            $msgId = (string) ($msg['id'] ?? '');
            if ($msgId !== '') {
                flow_inkorg_update($msgId, static function (array $row): array {
                    $labels = (array) ($row['labels'] ?? []);
                    $labels['type'] = 'Kräver åtgärd från oss';
                    $labels['action'] = 'åtgärda';
                    $labels['follow'] = 'atgard';
                    $row['labels'] = $labels;
                    return $row;
                });
            }
            if ($tid !== '') {
                try {
                    flow_inkorg_thread_set($tid, 'open', null);
                } catch (Throwable $e) {
                    unset($e);
                }
            }
        }
        return [
            'action' => 'follow',
            'quoted' => false,
            'reminder' => 0,
            'reopened' => 0,
            'open' => 0,
            'owner' => '',
            'from' => '',
            'receipt' => 0,
            'why' => 'offerten är redan skickad',
        ];
    }
    return flow_follow_handle($thread, $msg, $rem, $reply);
}

/**
 * inbox.reminder_get. Status, ägare och de sista raderna i loggen. Ingen kundlista.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_reminder_get(array $in): array
{
    $id = (int) ($in['id'] ?? 0);
    if ($id < 1) {
        return ['ok' => false, 'error' => 'id saknas'];
    }
    $row = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), $id) : null;
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'id' => $id];
    }
    $text = function_exists('flow_reminder_notes_text') ? flow_reminder_notes_text($row) : trim((string) ($row['note'] ?? ''));
    $lines = preg_split('/\R/u', $text) ?: [];
    $lines = array_values(array_filter(array_map(static fn($line): string => trim((string) $line), $lines), static fn(string $line): bool => $line !== ''));
    $shown = function_exists('flow_reminder_shown_customer') ? flow_reminder_shown_customer($row) : [];
    return [
        'ok' => true,
        'id' => $id,
        'status' => empty($row['completed_at']) ? 'open' : 'closed',
        'owner' => (string) ($row['person'] ?? ''),
        'email' => (string) ($shown['email'] ?? ''),
        'contact_name' => (string) ($shown['name'] ?? ''),
        'title' => (string) ($row['title'] ?? ''),
        'tags' => function_exists('flow_parse_tags') ? flow_parse_tags($row['tags'] ?? []) : [],
        'address' => [
            'street' => (string) ($shown['street'] ?? ''),
            'zip' => (string) ($shown['postal'] ?? ''),
            'city' => (string) ($shown['city'] ?? ''),
        ],
        'list_id' => (int) ($row['list_id'] ?? 0),
        'created' => (string) ($row['created_at'] ?? ''),
        'log' => array_slice($lines, -8),
    ];
}

/**
 * inbox.reminder_restore. dry=1 är standard.
 * Tar bort «Kunden svarade …» som följningen lade till efter since,
 * och lägger tillbaka status och ägare från historiken.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_reminder_restore(array $in): array
{
    $dry = !array_key_exists('dry', $in) || !($in['dry'] === 0 || $in['dry'] === '0' || $in['dry'] === false);
    $id = (int) ($in['id'] ?? 0);
    if ($id < 1) {
        return ['ok' => false, 'error' => 'id saknas'];
    }
    $since = trim((string) ($in['since'] ?? ''));
    $sinceTs = $since === '' ? 0 : (strtotime($since) ?: 0);
    if ($since !== '' && $sinceTs <= 0) {
        return ['ok' => false, 'error' => 'ogiltigt since'];
    }
    $row = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), $id) : null;
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'id' => $id];
    }
    $history = flow_follow_reminder_audit_read($id, $sinceTs);
    $prior = $history[0] ?? null;
    $priorNote = is_array($prior) ? (string) ($prior['note'] ?? '') : '';
    $text = function_exists('flow_reminder_notes_text') ? flow_reminder_notes_text($row) : trim((string) ($row['note'] ?? ''));
    $lines = preg_split('/\R/u', $text) ?: [];
    $kept = [];
    $removed = [];
    foreach ($lines as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        $followLine = preg_match('/^Kunden svarade\b/u', $line) === 1;
        if ($followLine && ($prior === null || !str_contains($priorNote, $line))) {
            $removed[] = $line;
            continue;
        }
        $kept[] = $line;
    }
    $note = trim(implode("\n", $kept));
    $status = is_array($prior) ? (string) ($prior['status'] ?? '') : (empty($row['completed_at']) ? 'open' : 'closed');
    if ($status !== 'open' && $status !== 'closed') {
        $status = empty($row['completed_at']) ? 'open' : 'closed';
    }
    $owner = is_array($prior) ? (string) ($prior['person'] ?? '') : (string) ($row['person'] ?? '');
    $completed = is_array($prior) ? (string) ($prior['completed_at'] ?? '') : (string) ($row['completed_at'] ?? '');
    $out = [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'status' => $status,
        'owner' => $owner,
        'removed' => $removed,
        'history' => is_array($prior) ? 1 : 0,
        'would_send' => false,
    ];
    if ($dry) {
        return $out;
    }
    $fields = [
        'note' => $note !== '' ? $note : null,
        'updated_at' => function_exists('flow_now') ? flow_now() : date('c'),
    ];
    if (is_array($prior)) {
        $fields['person'] = $owner !== '' ? $owner : null;
        $fields['completed_at'] = $status === 'closed'
            ? ($completed !== '' ? $completed : (function_exists('flow_now') ? flow_now() : date('c')))
            : null;
    }
    flow_store()->saveReminder($id, $fields);
    $fresh = flow_inbox_reminder_get(['id' => $id]);
    $out['status'] = (string) ($fresh['status'] ?? $status);
    $out['owner'] = (string) ($fresh['owner'] ?? $owner);
    $out['log'] = (array) ($fresh['log'] ?? []);
    return $out;
}

function flow_inbox_reminder_hook_dry(array $in): bool
{
    if (!array_key_exists('dry', $in)) {
        return true;
    }
    return !($in['dry'] === 0 || $in['dry'] === '0' || $in['dry'] === false);
}

function flow_inbox_reminder_hook_audit_path(): string
{
    return flow_inkorg_dir() . '/reminder-hook.jsonl';
}

/** @param array<string, mixed> $before @param array<string, mixed> $after */
function flow_inbox_reminder_hook_audit(string $action, array $before, array $after): void
{
    $line = json_encode([
        'at' => date('c'),
        'action' => $action,
        'id' => (int) ($before['id'] ?? 0),
        'before' => [
            'status' => empty($before['completed_at']) ? 'open' : 'closed',
            'completed_at' => (string) ($before['completed_at'] ?? ''),
            'person' => (string) ($before['person'] ?? ''),
            'note' => (string) ($before['note'] ?? ''),
        ],
        'after' => [
            'status' => empty($after['completed_at']) ? 'open' : 'closed',
            'completed_at' => (string) ($after['completed_at'] ?? ''),
            'person' => (string) ($after['person'] ?? ''),
            'note' => (string) ($after['note'] ?? ''),
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line) || $line === '') {
        return;
    }
    if (function_exists('flow_log_line_append_raw') && flow_log_line_append_raw('reminder_hook', $line)) {
        return;
    }
    @file_put_contents(flow_inbox_reminder_hook_audit_path(), $line . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * inbox.reminder_close. dry=1 är standard. Stänger påminnelsen. Skickar inget.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_reminder_close(array $in): array
{
    $dry = flow_inbox_reminder_hook_dry($in);
    $id = (int) ($in['id'] ?? 0);
    if ($id < 1) {
        return ['ok' => false, 'error' => 'id saknas'];
    }
    $row = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), $id) : null;
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'id' => $id];
    }
    $already = !empty($row['completed_at']);
    $out = [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'status' => 'closed',
        'changed' => $already ? 0 : 1,
        'would_send' => false,
    ];
    if ($dry || $already) {
        return $out;
    }
    $stamp = function_exists('flow_now') ? flow_now() : date('c');
    $saved = flow_store()->saveReminder($id, [
        'completed_at' => $stamp,
        'updated_at' => $stamp,
    ]);
    flow_inbox_reminder_hook_audit('close', $row, is_array($saved) ? $saved : array_merge($row, ['completed_at' => $stamp]));
    $out['status'] = 'closed';
    return $out;
}

/**
 * Bara två säkra mönster. Okända mönster skrivs inte.
 *
 * @param array<string, mixed> $in
 * @return array{ok: bool, error?: string, pattern?: string, patterns: list<string>}
 */
function flow_inbox_reminder_clean_patterns(array $in): array
{
    $raw = $in['patterns'] ?? ['offert_skipped', 'autotest'];
    if (is_string($raw)) {
        $raw = preg_split('/[\s,;]+/u', $raw) ?: [];
    }
    if (!is_array($raw)) {
        return ['ok' => false, 'error' => 'okänt mönster', 'patterns' => []];
    }
    $want = [];
    foreach ($raw as $item) {
        $token = trim((string) $item);
        if ($token === '') {
            continue;
        }
        $key = mb_strtolower($token);
        if ($key === 'offert_skipped' || str_starts_with($token, 'Offert skickades inte automatiskt:')) {
            $want['offert_skipped'] = true;
            continue;
        }
        if ($key === 'autotest' || $key === 'autotest-*') {
            $want['autotest'] = true;
            continue;
        }
        return ['ok' => false, 'error' => 'okänt mönster', 'pattern' => $token, 'patterns' => []];
    }
    return ['ok' => true, 'patterns' => array_keys($want)];
}

function flow_inbox_reminder_clean_line(string $line, array $patterns): ?string
{
    if (isset($patterns['offert_skipped']) && preg_match('/^Offert skickades inte automatiskt\s*:/u', $line) === 1) {
        return null;
    }
    if (!isset($patterns['autotest'])) {
        return $line;
    }
    $next = preg_replace('~https?://\S*autotest-[A-Za-z0-9_-]+\S*~iu', '', $line);
    $next = preg_replace('/\bautotest-[A-Za-z0-9_-]+\b/u', '', is_string($next) ? $next : $line);
    $next = preg_replace('/[ \t]{2,}/u', ' ', is_string($next) ? $next : $line);
    $next = trim(is_string($next) ? $next : $line, " \t|:-");
    if ($next === '' || preg_match('/^(mail|länk|link)\s*:?\s*$/iu', $next) === 1) {
        return null;
    }
    return $next;
}

/**
 * inbox.reminder_clean. dry=1 är standard.
 * Tar bort rader som börjar med «Offert skickades inte automatiskt:»
 * och länkar eller rader som pekar på autotest-*. Skickar inget.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_reminder_clean(array $in): array
{
    $dry = flow_inbox_reminder_hook_dry($in);
    $id = (int) ($in['id'] ?? 0);
    if ($id < 1) {
        return ['ok' => false, 'error' => 'id saknas'];
    }
    $parsed = flow_inbox_reminder_clean_patterns($in);
    if (empty($parsed['ok'])) {
        return ['ok' => false, 'error' => (string) ($parsed['error'] ?? 'okänt mönster'), 'pattern' => (string) ($parsed['pattern'] ?? ''), 'would_send' => false];
    }
    $patterns = array_fill_keys($parsed['patterns'], true);
    $row = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), $id) : null;
    if (!is_array($row)) {
        return ['ok' => false, 'error' => 'not_found', 'id' => $id];
    }
    $text = function_exists('flow_reminder_notes_text') ? flow_reminder_notes_text($row) : trim((string) ($row['note'] ?? ''));
    $lines = preg_split('/\R/u', $text) ?: [];
    $kept = [];
    $removed = [];
    foreach ($lines as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        $next = $patterns === [] ? $line : flow_inbox_reminder_clean_line($line, $patterns);
        if ($next === null || $next !== $line) {
            $removed[] = $line;
        }
        if ($next !== null && $next !== '') {
            $kept[] = $next;
        }
    }
    $note = trim(implode("\n", $kept));
    $changed = $removed !== [];
    $out = [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'id' => $id,
        'status' => empty($row['completed_at']) ? 'open' : 'closed',
        'patterns' => $parsed['patterns'],
        'removed' => $removed,
        'changed' => $changed ? 1 : 0,
        'would_send' => false,
    ];
    if ($dry || !$changed) {
        return $out;
    }
    $stamp = function_exists('flow_now') ? flow_now() : date('c');
    $saved = flow_store()->saveReminder($id, [
        'note' => $note !== '' ? $note : null,
        'updated_at' => $stamp,
    ]);
    flow_inbox_reminder_hook_audit('clean', $row, is_array($saved) ? $saved : array_merge($row, ['note' => $note]));
    return $out;
}
