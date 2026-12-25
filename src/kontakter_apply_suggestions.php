<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/kontakter_set_region.php';

/**
 * kontakter.apply_suggestions
 *
 * Skriver externt föreslagna kontaktfält. dry=1 är standard. lm_verify=1
 * slår adressen i det fria LM-uppslaget. Tomma fält fylls, ifyllda rörs inte.
 * Samma adress+ort slås ihop med backfillens master/take_rows. Pågående order
 * skrivs bara när LM ger exakt en träff som inte krockar med befintlig adress.
 * Inget kundutskick och ingen bokföring. Körningen journalförs som bfr_ så
 * kontakter.backfill_undo kan ta tillbaka den.
 * En giltig e-post som inte redan finns, och som inte är vår egen eller
 * no-reply/mailer-daemon, skapar en kontakt även utan namn och adress.
 * Samma e-post i samma körning skapar en kontakt. Under 0,5 skrivs bara
 * e-post och telefon, men en sådan rad får ändå skapa kontakten.
 */

/** @param array<string, mixed> $input @return array<string, mixed> */
function flow_kontakter_apply_suggestions(array $input): array
{
    $pdo = flow_kontakter_backfill_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'status' => 400];
    }
    flow_kontakter_backfill_ensure($pdo);
    if (function_exists('flow_kontakter_pdo_store')) {
        flow_kontakter_pdo_store();
    }
    $rows = flow_kontakter_suggestions_rows($input);
    if (isset($rows['error'])) {
        return ['ok' => false, 'error' => (string) $rows['error'], 'status' => 400];
    }
    $list = $rows['rows'];
    $dry = flow_kontakter_backfill_dry($input);
    $lmVerify = flow_kontakter_suggestions_flag($input, 'lm_verify', true);
    $source = flow_kontakter_suggestions_source($input);
    $offset = max(0, (int) ($input['offset'] ?? 0));
    $limit = flow_kontakter_backfill_limit($input);
    $page = array_slice($list, $offset, $limit);
    $runId = $dry ? '' : ('bfr_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)));
    $counts = [
        'created' => 0,
        'updated' => 0,
        'merged' => 0,
        'filled_fields' => 0,
        'skipped' => 0,
        'uncertain' => 0,
        'uncertain_open_order' => 0,
        'created_email_only' => 0,
    ];
    $outRows = [];
    $seenEmails = [];
    foreach ($page as $row) {
        if (!is_array($row)) {
            $counts['skipped']++;
            $outRows[] = flow_kontakter_suggestions_result('', '', 'skipped', 'invalid', 'skipped', [], 0);
            continue;
        }
        try {
            $one = flow_kontakter_suggestions_one($pdo, $row, $dry, $lmVerify, $source, $runId, $seenEmails);
        } catch (Throwable) {
            $one = flow_kontakter_suggestions_result(
                trim((string) ($row['case_id'] ?? '')),
                trim((string) ($row['contact_id'] ?? '')),
                'uncertain',
                'error',
                'unconfirmed',
                [],
                0
            );
        }
        $result = (string) ($one['result'] ?? 'skipped');
        if ($result === 'created') {
            $counts['created']++;
            if ((string) ($one['reason'] ?? '') === 'created_email_only') {
                $counts['created_email_only']++;
            }
        } elseif ($result === 'updated') {
            $counts['updated']++;
        } elseif ($result === 'merged') {
            $counts['merged'] += max(1, (int) ($one['merged'] ?? 1));
            if ((array) ($one['fields'] ?? []) !== []) {
                $counts['updated']++;
            }
        } elseif ($result === 'uncertain_open_order') {
            $counts['uncertain_open_order']++;
        } elseif ($result === 'uncertain') {
            $counts['uncertain']++;
        } else {
            $counts['skipped']++;
        }
        $counts['filled_fields'] += count((array) ($one['fields'] ?? []));
        $outRows[] = $one;
    }

    return [
        'ok' => true,
        'dry' => $dry,
        'run_id' => $runId,
        'source' => $source,
        'lm_verify' => $lmVerify,
        'counts' => $counts,
        'rows' => $outRows,
        'next_offset' => $offset + count($page),
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array{rows:list<array<string,mixed>>}|array{error:string}
 */
function flow_kontakter_suggestions_rows(array $input): array
{
    $rows = $input['rows'] ?? null;
    if (is_string($rows)) {
        $trim = trim($rows);
        if ($trim === '') {
            return ['rows' => []];
        }
        if (str_starts_with($trim, '[')) {
            $decoded = json_decode($trim, true);
            $rows = is_array($decoded) ? $decoded : null;
        } else {
            $list = [];
            foreach (preg_split('/\r\n|\n|\r/', $trim) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                if (!is_array($decoded)) {
                    return ['error' => 'rows ska vara en lista.'];
                }
                $list[] = $decoded;
            }
            return ['rows' => $list];
        }
    }
    if (!is_array($rows) || !array_is_list($rows)) {
        return ['error' => 'rows ska vara en lista.'];
    }
    return ['rows' => $rows];
}

/** @param array<string, mixed> $input */
function flow_kontakter_suggestions_flag(array $input, string $key, bool $default): bool
{
    if (!array_key_exists($key, $input)) {
        return $default;
    }
    $value = $input[$key];
    if ($value === false || $value === 0 || $value === '0' || $value === 'false') {
        return false;
    }
    return true;
}

/** @param array<string, mixed> $input */
function flow_kontakter_suggestions_source(array $input): string
{
    $source = trim((string) ($input['source'] ?? ''));
    $source = preg_replace('/\s+/u', ' ', $source) ?? $source;
    if ($source === '') {
        $source = 'suggestions';
    }
    return mb_substr($source, 0, 64);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_kontakter_suggestions_one(PDO $pdo, array $row, bool $dry, bool $lmVerify, string $source, string $runId, array &$seenEmails): array
{
    $caseId = trim((string) ($row['case_id'] ?? $row['thread_id'] ?? ''));
    $givenId = trim((string) ($row['contact_id'] ?? ''));
    $confidence = $row['confidence'] ?? null;
    if (!is_numeric($confidence)) {
        return flow_kontakter_suggestions_result($caseId, $givenId, 'skipped', 'invalid', 'skipped', [], 0);
    }
    $confidence = (float) $confidence;
    if ($confidence < 0 || $confidence > 1) {
        return flow_kontakter_suggestions_result($caseId, $givenId, 'skipped', 'invalid', 'skipped', [], 0);
    }
    $cand = flow_kontakter_suggestions_candidate($row, $source);
    $lm = flow_kontakter_suggestions_lm($cand, $lmVerify);
    $cand = $lm['cand'];
    $lmState = (string) $lm['lm'];
    $low = $confidence < 0.5;
    $resolved = flow_kontakter_suggestions_resolve($pdo, $givenId, $caseId, $cand, $low);
    $email = (string) ($cand['emails'][0] ?? '');
    if (($resolved['stop'] ?? '') === '' && !is_array($resolved['target'] ?? null) && $email !== '' && isset($seenEmails[$email]) && is_array($seenEmails[$email])) {
        $resolved['target'] = $seenEmails[$email];
        $resolved['create'] = false;
        $resolved['email_only'] = false;
    }
    if (($resolved['stop'] ?? '') !== '') {
        return flow_kontakter_suggestions_result($caseId, $givenId, (string) $resolved['result'], (string) $resolved['stop'], $lmState, [], 0);
    }
    $target = is_array($resolved['target'] ?? null) ? $resolved['target'] : null;
    $group = flow_kontakter_suggestions_group($pdo, $target, $cand, $low);
    $ids = [];
    foreach ($group as $id => $member) {
        $ids[] = (string) $id;
        unset($member);
    }
    if ($target === null && $group === []) {
        if (empty($resolved['create'])) {
            $reason = $low ? 'low_confidence' : 'no_target';
            $kind = $low ? 'skipped' : 'uncertain';
            return flow_kontakter_suggestions_result($caseId, '', $kind, $reason, $lmState, [], 0);
        }
    }
    $open = flow_kontakter_suggestions_open_orders($pdo, $ids);
    if ($open !== []) {
        $blocked = $lmState !== 'confirmed';
        if (!$blocked) {
            foreach ($open as $have) {
                if (flow_kontakter_suggestions_conflict($cand, $have)) {
                    $blocked = true;
                    break;
                }
            }
            if (!$blocked && is_array($target)) {
                $blocked = flow_kontakter_suggestions_conflict($cand, [
                    'street' => (string) ($target['street'] ?? ''),
                    'postal' => (string) ($target['postal_code'] ?? ''),
                    'city' => (string) ($target['city'] ?? ''),
                ]);
            }
        }
        if ($blocked) {
            $reason = $lmState === 'confirmed' ? 'address_conflict' : 'lm_unconfirmed';
            $id = is_array($target) ? (string) ($target['id'] ?? '') : (string) (array_key_first($group) ?? '');
            return flow_kontakter_suggestions_result($caseId, $id, 'uncertain_open_order', $reason, $lmState, [], 0);
        }
    }
    $plan = flow_kontakter_suggestions_plan($group, $target, $cand, $runId, $low, (bool) $resolved['create'], !empty($resolved['email_only']));
    if (($plan['result'] ?? '') === 'skipped') {
        $id = (string) ($plan['contact_id'] ?? '');
        return flow_kontakter_suggestions_result($caseId, $id, 'skipped', 'unchanged', $lmState, [], 0);
    }
    if (!$dry) {
        flow_kontakter_suggestions_commit($pdo, $plan, $runId, $caseId, $source);
    }
    if (is_array($plan['after'] ?? null)) {
        flow_kontakter_suggestions_remember($seenEmails, $plan['after']);
    }
    return flow_kontakter_suggestions_result(
        $caseId,
        (string) ($plan['contact_id'] ?? ''),
        (string) $plan['result'],
        (string) ($plan['reason'] ?? ''),
        $lmState,
        (array) ($plan['fields'] ?? []),
        (int) ($plan['merged'] ?? 0)
    );
}

/**
 * @param list<string> $fields
 * @return array<string, mixed>
 */
function flow_kontakter_suggestions_result(string $caseId, string $contactId, string $result, string $reason, string $lm, array $fields, int $merged): array
{
    return [
        'case_id' => $caseId,
        'contact_id' => $contactId,
        'result' => $result,
        'reason' => $reason,
        'lm' => $lm,
        'fields' => array_values($fields),
        'merged' => $merged,
    ];
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_kontakter_suggestions_candidate(array $row, string $source): array
{
    $street = trim((string) ($row['street'] ?? ''));
    $number = trim((string) ($row['number'] ?? ''));
    if ($number !== '') {
        $folded = function_exists('mb_strtolower') ? mb_strtolower(flow_norm_street_letter($street), 'UTF-8') : strtolower(flow_norm_street_letter($street));
        $num = function_exists('mb_strtolower') ? mb_strtolower(flow_norm_street_letter($number), 'UTF-8') : strtolower(flow_norm_street_letter($number));
        if ($folded === '' || $num === '' || !str_ends_with($folded, $num)) {
            $street = trim($street . ' ' . $number);
        }
    }
    $street = flow_norm_street_letter($street);
    $email = flow_kontakt_email((string) ($row['email'] ?? ''));
    $phone = flow_norm_phone((string) ($row['phone'] ?? ''));
    return [
        'name' => trim((string) ($row['name'] ?? '')),
        'street' => $street,
        'postal' => flow_kontakt_postal((string) ($row['postnr'] ?? $row['postal'] ?? '')),
        'city' => flow_kontakt_city_name((string) ($row['ort'] ?? $row['city'] ?? '')),
        'emails' => $email !== '' ? [$email] : [],
        'phones' => $phone !== '' ? [$phone] : [],
        'source' => $source,
        'mark_source' => $source,
        'note' => trim((string) ($row['note'] ?? '')),
    ];
}

/**
 * @param array<string, mixed> $cand
 * @return array{cand:array<string,mixed>,lm:string}
 */
function flow_kontakter_suggestions_lm(array $cand, bool $lmVerify): array
{
    if (!$lmVerify) {
        return ['cand' => $cand, 'lm' => 'off'];
    }
    if (flow_adress_region_is_placeholder((string) ($cand['postal'] ?? ''), (string) ($cand['city'] ?? ''), (string) ($cand['street'] ?? ''), $cand)) {
        return ['cand' => $cand, 'lm' => 'skipped'];
    }
    if (trim((string) $cand['street']) === '') {
        return ['cand' => $cand, 'lm' => 'skipped'];
    }
    $hit = flow_kontakter_backfill_lm_address_free_call(
        (string) $cand['street'],
        (string) $cand['postal'],
        (string) $cand['city']
    );
    $clear = !empty($hit['ok']) && empty($hit['ambiguous']) && trim((string) ($hit['street'] ?? '')) !== '';
    if (!$clear) {
        return ['cand' => $cand, 'lm' => 'unconfirmed'];
    }
    $cand['street'] = flow_norm_street_letter((string) $hit['street']);
    $postal = flow_kontakt_postal((string) ($hit['postal'] ?? ''));
    if ($postal !== '') {
        $cand['postal'] = $postal;
    }
    $city = trim((string) ($hit['city'] ?? ''));
    if ($city !== '') {
        $cand['city'] = flow_kontakt_city_name($city);
    }
    return ['cand' => $cand, 'lm' => 'confirmed'];
}

/**
 * @param array<string, mixed> $cand
 * @return array{target:?array<string,mixed>,create:bool,email_only:bool,stop:string,result:string}
 */
function flow_kontakter_suggestions_resolve(PDO $pdo, string $givenId, string $caseId, array $cand, bool $low): array
{
    $empty = ['target' => null, 'create' => false, 'email_only' => false, 'stop' => '', 'result' => ''];
    if ($givenId !== '') {
        $row = flow_kontakter_backfill_load($pdo, $givenId);
        if (!is_array($row)) {
            return ['target' => null, 'create' => false, 'stop' => 'contact_missing', 'result' => 'uncertain'];
        }
        $row['id'] = $givenId;
        return ['target' => $row, 'create' => false, 'stop' => '', 'result' => ''];
    }
    $case = flow_kontakter_suggestions_case_contact($pdo, $caseId);
    if (!empty($case['ambiguous'])) {
        return ['target' => null, 'create' => false, 'stop' => 'case_ambiguous', 'result' => 'uncertain'];
    }
    if (($case['id'] ?? '') !== '') {
        $row = flow_kontakter_backfill_load($pdo, (string) $case['id']);
        if (is_array($row)) {
            $row['id'] = (string) $case['id'];
            return ['target' => $row, 'create' => false, 'stop' => '', 'result' => ''];
        }
    }
    $key = flow_kontakt_match_address_key((string) $cand['street'], (string) $cand['city'], (string) ($cand['postal'] ?? ''), $cand);
    if ($key !== '') {
        $found = flow_kontakter_backfill_find_key($pdo, $key, (string) $cand['street'], (string) $cand['city']);
        if ($found !== []) {
            $master = flow_kontakter_backfill_master($found);
            if ($master !== []) {
                return ['target' => $master, 'create' => false, 'stop' => '', 'result' => ''];
            }
        }
    }
    $email = (string) (($cand['emails'][0] ?? ''));
    $phone = (string) (($cand['phones'][0] ?? ''));
    $channel = flow_kontakter_suggestions_by_channel($pdo, $email, $phone);
    if (count($channel) > 1) {
        return ['target' => null, 'create' => false, 'stop' => 'ambiguous', 'result' => 'uncertain'];
    }
    if (count($channel) === 1) {
        $row = flow_kontakter_backfill_load($pdo, $channel[0]);
        if (is_array($row)) {
            $row['id'] = $channel[0];
            return ['target' => $row, 'create' => false, 'stop' => '', 'result' => ''];
        }
    }
    $hasAddress = trim((string) $cand['street']) !== '';
    $hasName = trim((string) $cand['name']) !== '';
    $hasNameEmail = $hasName && $email !== '';
    $strong = !$low && ($hasAddress || $hasNameEmail);
    $refused = flow_kontakter_suggestions_email_refused($email);
    $bare = !$hasName && !$hasAddress;
    $emailOnly = $email !== '' && !$refused && !$strong && (!$low || $bare);
    if (!$strong && !$emailOnly && $email !== '' && $refused && (!$low || $bare)) {
        return ['target' => null, 'create' => false, 'email_only' => false, 'stop' => 'refused_email', 'result' => 'skipped'];
    }
    $empty['create'] = $strong || $emailOnly;
    $empty['email_only'] = $emailOnly;
    return $empty;
}

/** Egen adress, no-reply eller mailer-daemon ska inte bli en ny kontakt. */
function flow_kontakter_suggestions_email_refused(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '') {
        return false;
    }
    if (function_exists('flow_kontakter_mailbox_own_sender') && flow_kontakter_mailbox_own_sender($email)) {
        return true;
    }
    if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return true;
    }
    if (function_exists('flow_lead_noreply_local') && flow_lead_noreply_local($email)) {
        return true;
    }
    if (function_exists('flow_inkorg_purchase_noreply') && flow_inkorg_purchase_noreply($email)) {
        return true;
    }
    $local = (string) strstr($email, '@', true);

    return preg_match('/^(no-?reply|donotreply|do-not-reply|mailer-daemon|notifications?)([.+_-]|$)/', $local) === 1;
}

/** @param array<string, array<string, mixed>> $seen @param array<string, mixed> $row */
function flow_kontakter_suggestions_remember(array &$seen, array $row): void
{
    $emails = function_exists('flow_kontakt_row_email_keys') ? flow_kontakt_row_email_keys($row) : [];
    foreach ($emails as $email) {
        if ($email !== '') {
            $seen[$email] = $row;
        }
    }
}

/** @return array{id:string,ambiguous:bool} */
function flow_kontakter_suggestions_case_contact(PDO $pdo, string $caseId): array
{
    $caseId = trim($caseId);
    if ($caseId === '') {
        return ['id' => '', 'ambiguous' => false];
    }
    $ids = [];
    if (flow_kontakter_suggestions_table($pdo, 'inkorg_list')) {
        try {
            if (!function_exists('flow_inbox_threads')) {
                require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
            }
            foreach (flow_inbox_threads($pdo)->selectListColumns(['id', 'contact_id']) as $row) {
                if (!is_array($row) || (string) ($row['id'] ?? '') !== $caseId) {
                    continue;
                }
                $id = trim((string) ($row['contact_id'] ?? ''));
                if ($id !== '' && flow_kontakter_backfill_load($pdo, $id) !== null) {
                    $ids[$id] = true;
                }
            }
        } catch (Throwable) {
        }
    }
    if (flow_kontakter_suggestions_table($pdo, 'reminders')) {
        try {
            if (!class_exists('ReminderRepository', false)) {
                require_once __DIR__ . '/reminders/ReminderRepository.php';
            }
            $stmt = ReminderRepository::prepare($pdo, 'r4ec341d95c');
            $stmt->execute([flow_tenant_param(), $caseId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['contact_id'] ?? ''));
                if ($id !== '' && flow_kontakter_backfill_load($pdo, $id) !== null) {
                    $ids[$id] = true;
                }
            }
        } catch (Throwable) {
        }
    }
    if (count($ids) > 1) {
        return ['id' => '', 'ambiguous' => true];
    }
    return ['id' => (string) (array_key_first($ids) ?? ''), 'ambiguous' => false];
}

/** @return list<string> */
function flow_kontakter_suggestions_by_channel(PDO $pdo, string $email, string $phone): array
{
    $ids = [];
    if (!function_exists('flow_contacts_repo')) {
        require_once __DIR__ . '/contacts/ContactRepository.php';
    }
    $repo = flow_contacts_repo($pdo);
    if ($email !== '') {
        try {
            foreach ($repo->selectColumn('contact_emails', 'contact_id', 'email = ?', [$email]) as $id) {
                $id = trim((string) $id);
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
        } catch (Throwable) {
        }
        try {
            $found = $repo->selectColumn('contacts', 'id', 'owner_email = ? OR email2 = ? OR email3 = ?', [$email, $email, $email]);
        } catch (Throwable) {
            try {
                $found = $repo->selectColumn('contacts', 'id', 'owner_email = ?', [$email]);
            } catch (Throwable) {
                $found = [];
            }
        }
        foreach ($found as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
    }
    if ($phone !== '') {
        try {
            foreach ($repo->selectColumn('contacts', 'id', 'owner_phone = ?', [$phone]) as $id) {
                $id = trim((string) $id);
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
        } catch (Throwable) {
        }
        $safe = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
        try {
            $foundRows = $repo->select('contacts', ['id', 'row_json'], "row_json LIKE ? ESCAPE '!'", ['%' . $safe . '%'], 'LIMIT 8');
            foreach ($foundRows as $db) {
                if (!is_array($db)) {
                    continue;
                }
                $loaded = json_decode((string) ($db['row_json'] ?? ''), true);
                if (!is_array($loaded)) {
                    continue;
                }
                $values = flow_kontakter_backfill_values($loaded);
                if ($values['phone'] === $phone || $values['phone2'] === $phone) {
                    $id = trim((string) ($db['id'] ?? ''));
                    if ($id !== '') {
                        $ids[$id] = true;
                    }
                }
            }
        } catch (Throwable) {
        }
    }
    return array_keys($ids);
}

/**
 * @param array<string, mixed>|null $target
 * @param array<string, mixed> $cand
 * @return array<string, array<string, mixed>>
 */
function flow_kontakter_suggestions_group(PDO $pdo, ?array $target, array $cand, bool $low): array
{
    if ($low) {
        if (!is_array($target)) {
            return [];
        }
        $id = (string) ($target['id'] ?? '');
        return $id === '' ? [] : [$id => $target];
    }
    $key = flow_kontakt_match_address_key((string) $cand['street'], (string) $cand['city'], (string) ($cand['postal'] ?? ''), $cand);
    $found = $key === '' ? [] : flow_kontakter_backfill_find_key($pdo, $key, (string) $cand['street'], (string) $cand['city']);
    if (!is_array($target)) {
        return $found;
    }
    $id = (string) ($target['id'] ?? '');
    $own = flow_kontakt_match_address_key((string) ($target['street'] ?? ''), (string) ($target['city'] ?? ''), (string) ($target['postal_code'] ?? ''), $target);
    if ($key !== '' && ($own === '' || $own === $key)) {
        if ($id !== '') {
            $found[$id] = $target;
        }
        return $found;
    }
    return $id === '' ? [] : [$id => $target];
}

/**
 * @param list<string> $ids
 * @return list<array{street:string,postal:string,city:string}>
 */
function flow_kontakter_suggestions_open_orders(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_unique(array_map('strval', $ids)), static fn (string $id): bool => $id !== ''));
    if ($ids === [] || !flow_kontakter_suggestions_table($pdo, 'purchases')) {
        return [];
    }
    $open = [];
    $seen = [];
    foreach ($ids as $id) {
        $modes = [false];
        if (flow_kontakter_suggestions_table($pdo, 'reminders')) {
            $modes[] = true;
        }
        foreach ($modes as $viaReminder) {
            try {
                if (!function_exists('flow_order_repository')) {
                    require_once __DIR__ . '/orders/OrderRepository.php';
                }
                foreach (flow_order_repository()->payloadAndKlartForContact($pdo, $id, $viaReminder) as $db) {
                    if (!is_array($db)) {
                        continue;
                    }
                    $rid = (string) ($db['reminder_id'] ?? '');
                    if ($rid !== '' && isset($seen[$rid])) {
                        continue;
                    }
                    if ($rid !== '') {
                        $seen[$rid] = true;
                    }
                    $payload = json_decode((string) ($db['payload'] ?? ''), true);
                    if (!is_array($payload)) {
                        $payload = [];
                    }
                    if (!flow_kontakter_suggestions_order_open($payload, $db['klart'] ?? 0)) {
                        continue;
                    }
                    $open[] = flow_kontakter_suggestions_order_address($payload);
                }
            } catch (Throwable) {
            }
        }
    }
    return $open;
}

/** @param array<string, mixed> $payload */
function flow_kontakter_suggestions_order_open(array $payload, mixed $klart): bool
{
    if ((int) $klart === 1 || !empty($payload['allt_klart']) || !empty($payload['done'])) {
        return false;
    }
    if (trim((string) ($payload['closed_at'] ?? '')) !== '') {
        return false;
    }
    $status = strtolower(trim((string) ($payload['status'] ?? $payload['order_status'] ?? $payload['bestallning_status'] ?? '')));
    if (in_array($status, ['cancelled', 'canceled', 'avbruten', 'annullerad', 'makulerad'], true)) {
        return false;
    }
    if (!empty($payload['cancelled']) || !empty($payload['avbruten'])) {
        return false;
    }
    return true;
}

/** @param array<string, mixed> $payload @return array{street:string,postal:string,city:string} */
function flow_kontakter_suggestions_order_address(array $payload): array
{
    $street = '';
    foreach (['gata', 'address', 'huvudsokande_address'] as $key) {
        $street = trim((string) ($payload[$key] ?? ''));
        if ($street !== '') {
            break;
        }
    }
    return [
        'street' => $street,
        'postal' => (string) ($payload['postnummer'] ?? $payload['postnr'] ?? ''),
        'city' => (string) ($payload['ort'] ?? $payload['city'] ?? ''),
    ];
}

/** @param array<string, mixed> $cand @param array{street:string,postal:string,city:string} $have */
function flow_kontakter_suggestions_conflict(array $cand, array $have): bool
{
    $wantStreet = flow_contact_address_part((string) ($cand['street'] ?? ''), true);
    $gotStreet = flow_contact_address_part((string) ($have['street'] ?? ''), true);
    if ($wantStreet !== '' && $gotStreet !== '' && $wantStreet !== $gotStreet) {
        return true;
    }
    $wantCity = flow_kontakter_backfill_city_fold((string) ($cand['city'] ?? ''));
    $gotCity = flow_kontakter_backfill_city_fold((string) ($have['city'] ?? ''));
    if ($wantCity !== '' && $gotCity !== '' && $wantCity !== $gotCity) {
        return true;
    }
    $wantPost = flow_kontakt_postal((string) ($cand['postal'] ?? ''));
    $gotPost = flow_kontakt_postal((string) ($have['postal'] ?? ''));
    return $wantPost !== '' && $gotPost !== '' && $wantPost !== $gotPost;
}

/**
 * @param array<string, array<string, mixed>> $group
 * @param array<string, mixed>|null $target
 * @param array<string, mixed> $cand
 * @return array<string, mixed>
 */
function flow_kontakter_suggestions_plan(array $group, ?array $target, array $cand, string $runId, bool $low, bool $create, bool $emailOnly = false): array
{
    $address = !$low;
    if ($group === []) {
        if (!$create) {
            return ['result' => 'skipped', 'contact_id' => ''];
        }
        $seed = $cand;
        if ($low) {
            $seed['name'] = '';
            $seed['street'] = '';
            $seed['postal'] = '';
            $seed['city'] = '';
        }
        $created = flow_kontakter_suggestions_new_row($seed, $runId);
        $fields = array_keys(flow_kontakter_suggestions_diff([], $created));
        return [
            'result' => 'created',
            'reason' => $emailOnly ? 'created_email_only' : 'created',
            'contact_id' => (string) ($created['id'] ?? ''),
            'before' => null,
            'after' => $created,
            'drops' => [],
            'fields' => $fields,
            'merged' => 0,
        ];
    }
    $master = flow_kontakter_backfill_master($group);
    $before = $master;
    $merged = 0;
    $drops = [];
    foreach ($group as $id => $row) {
        if (!is_array($master) || (string) $id === (string) ($master['id'] ?? '')) {
            continue;
        }
        $master = flow_kontakter_suggestions_retag(flow_kontakter_backfill_take_rows($master, $row), $master, $cand, $runId);
        $drops[(string) $id] = $row;
        $merged++;
    }
    if (!is_array($master) || $master === []) {
        return ['result' => 'skipped', 'contact_id' => ''];
    }
    $ownStreet = flow_contact_address_part((string) ($before['street'] ?? ''), true);
    $inStreet = flow_contact_address_part((string) $cand['street'], true);
    $streetConflict = $ownStreet !== '' && $inStreet !== '' && $ownStreet !== $inStreet;
    $filled = flow_kontakter_suggestions_fill($master, $cand, $runId, $address && !$streetConflict);
    $master = $filled['row'];
    $diff = flow_kontakter_suggestions_diff($before, $master);
    if ($diff === [] && $merged === 0) {
        return ['result' => 'skipped', 'contact_id' => (string) ($master['id'] ?? '')];
    }
    unset($target);
    return [
        'result' => $merged > 0 ? 'merged' : 'updated',
        'reason' => $merged > 0 ? 'merged' : 'filled',
        'contact_id' => (string) ($master['id'] ?? ''),
        'before' => $before,
        'after' => $master,
        'drops' => $drops,
        'fields' => array_keys($diff),
        'merged' => $merged,
    ];
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $beforeMerge
 * @param array<string, mixed> $cand
 * @return array<string, mixed>
 */
function flow_kontakter_suggestions_retag(array $row, array $beforeMerge, array $cand, string $runId): array
{
    $before = flow_kontakter_backfill_values($beforeMerge);
    $after = flow_kontakter_backfill_values($row);
    $source = (string) ($cand['mark_source'] ?? 'suggestions');
    foreach ($after as $field => $value) {
        if ($value !== '' && $value !== (string) ($before[$field] ?? '')) {
            $row = flow_kontakter_backfill_mark($row, (string) $field, (string) $value, $source, $runId);
        }
    }
    return $row;
}

/** @param array<string, mixed> $cand @return array<string, mixed> */
function flow_kontakter_suggestions_new_row(array $cand, string $runId): array
{
    $blank = flow_kontakt_blank([
        'name' => (string) $cand['name'],
        'email' => (string) (($cand['emails'][0] ?? '')),
        'phone' => (string) (($cand['phones'][0] ?? '')),
        'street' => (string) $cand['street'],
        'postal_code' => (string) $cand['postal'],
        'city' => (string) $cand['city'],
        'source' => 'suggestion',
    ]);
    $blank['street'] = flow_norm_street_letter((string) ($blank['street'] ?? ''));
    $blank['street_key'] = flow_kontakt_street_key((string) $blank['street']);
    $source = (string) ($cand['mark_source'] ?? 'suggestions');
    foreach (flow_kontakter_backfill_values($blank) as $field => $value) {
        if ($value !== '') {
            $blank = flow_kontakter_backfill_mark($blank, (string) $field, (string) $value, $source, $runId);
        }
    }
    return $blank;
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $cand
 * @return array{row:array<string,mixed>,fields:list<string>}
 */
function flow_kontakter_suggestions_fill(array $row, array $cand, string $runId, bool $address): array
{
    $before = flow_kontakter_backfill_values($row);
    $open = $before;
    $placeholder = flow_adress_region_is_placeholder((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''), (string) ($row['street'] ?? ''), $row);
    if ($address && $placeholder) {
        $open['postal_code'] = '';
        $open['city'] = '';
    }
    $source = (string) ($cand['mark_source'] ?? 'suggestions');
    $wroteAddress = false;
    if ($address) {
        $map = [
            'name' => trim((string) ($cand['name'] ?? '')),
            'street' => flow_norm_street_letter((string) ($cand['street'] ?? '')),
            'postal_code' => flow_kontakt_postal((string) ($cand['postal'] ?? '')),
            'city' => flow_kontakt_city_name((string) ($cand['city'] ?? '')),
        ];
        $incomingPlaceholder = flow_adress_region_is_placeholder((string) $map['postal_code'], (string) $map['city'], (string) ($cand['street'] ?? ''), $cand);
        foreach ($map as $field => $incoming) {
            if ($incomingPlaceholder && ($field === 'postal_code' || $field === 'city')) {
                continue;
            }
            if ($incoming === '' || ($open[$field] ?? '') !== '') {
                continue;
            }
            $row = flow_kontakter_backfill_put_value($row, $field, $incoming);
            $row = flow_kontakter_backfill_mark($row, $field, $incoming, $source, $runId);
            if ($field === 'street' || $field === 'postal_code' || $field === 'city') {
                $wroteAddress = true;
            }
        }
    }
    if ($placeholder && $wroteAddress) {
        $row = flow_kontakt_region_clear_marker($row);
    }
    foreach ((array) ($cand['emails'] ?? []) as $email) {
        $row = flow_kontakter_backfill_add_channel($row, 'email', (string) $email, $source, $runId);
    }
    foreach ((array) ($cand['phones'] ?? []) as $phone) {
        $row = flow_kontakter_backfill_add_channel($row, 'phone', (string) $phone, $source, $runId);
    }
    $fields = array_keys(flow_kontakter_suggestions_diff_values($before, flow_kontakter_backfill_values($row)));
    if ($fields !== []) {
        $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $row['street_key'] = flow_kontakt_street_key((string) ($row['street'] ?? ''));
    }
    return ['row' => $row, 'fields' => $fields];
}

/**
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 * @return array<string, array{before:string,after:string}>
 */
function flow_kontakter_suggestions_diff(array $before, array $after): array
{
    $was = $before === [] ? [] : flow_kontakter_backfill_values($before);
    return flow_kontakter_suggestions_diff_values($was, flow_kontakter_backfill_values($after));
}

/**
 * @param array<string, string> $before
 * @param array<string, string> $after
 * @return array<string, array{before:string,after:string}>
 */
function flow_kontakter_suggestions_diff_values(array $before, array $after): array
{
    $diff = [];
    foreach ($after as $field => $value) {
        $was = (string) ($before[$field] ?? '');
        if ((string) $value !== $was) {
            $diff[(string) $field] = ['before' => $was, 'after' => (string) $value];
        }
    }
    return $diff;
}

/** @param array<string, mixed> $plan */
function flow_kontakter_suggestions_commit(PDO $pdo, array $plan, string $runId, string $caseId, string $source): void
{
    $after = is_array($plan['after'] ?? null) ? $plan['after'] : null;
    if ($after === null) {
        return;
    }
    $before = is_array($plan['before'] ?? null) ? $plan['before'] : null;
    $drops = is_array($plan['drops'] ?? null) ? $plan['drops'] : [];
    $key = flow_contact_address_key((string) ($after['street'] ?? ''), (string) ($after['city'] ?? ''));
    $diff = flow_kontakter_suggestions_diff($before ?? [], $after);
    $extra = [
        'source' => $source,
        'case_id' => $caseId,
        'fields' => $diff,
    ];
    flow_kontakter_backfill_tx($pdo, static function (PDO $tx) use ($after, $before, $drops, $runId, $key, $extra): void {
        if ($key !== '') {
            flow_kontakter_suggestions_lock($tx, $key);
        }
        flow_kontakter_backfill_journal($tx, $runId, 'upsert', (string) ($after['id'] ?? ''), $key, $before, $after, $extra);
        flow_kontakter_backfill_save($tx, $after);
        foreach ($drops as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            flow_kontakter_backfill_journal($tx, $runId, 'delete', (string) $id, $key, $row, null, null);
            flow_kontakter_backfill_delete($tx, (string) $id);
        }
        if ($key !== '') {
            flow_kontakter_backfill_addr_sync($tx, $key);
        }
    });
    foreach ($drops as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        flow_kontakter_follow_links((string) $id, (string) ($after['id'] ?? ''), 'apply_suggestions', 'apply_suggestions');
    }
}

function flow_kontakter_suggestions_lock(PDO $pdo, string $key): void
{
    $hash = hash('sha256', $key);
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $table = flow_kt_name('kontakter_backfill_addr', $pdo); // _t: adresslåset är per kund
    if ($driver === 'mysql') {
        $ins = 'INSERT INTO ' . $table . ' (tenant_id, key_hash, address_key, contact_id) VALUES (' . flow_tenant_sql_id() . ', ?, ?, \'\') ON DUPLICATE KEY UPDATE address_key = address_key';
        $pdo->prepare($ins)->execute([$hash, mb_substr($key, 0, 191)]);
        $sel = 'SELECT contact_id FROM ' . $table . ' WHERE tenant_id = ? AND key_hash = ? FOR UPDATE';
    } else {
        $ins = 'INSERT OR IGNORE INTO ' . $table . ' (tenant_id, key_hash, address_key, contact_id) VALUES (' . flow_tenant_sql_id() . ', ?, ?, \'\')';
        $pdo->prepare($ins)->execute([$hash, $key]);
        $sel = 'SELECT contact_id FROM ' . $table . ' WHERE tenant_id = ? AND key_hash = ?';
    }
    $lock = $pdo->prepare($sel);
    $lock->execute([flow_tenant_param(), $hash]);
    $lock->fetchColumn();
}

function flow_kontakter_suggestions_table(PDO $pdo, string $table): bool
{
    if (!in_array($table, ['purchases', 'reminders', 'inkorg_list', 'contacts', 'contact_emails'], true)) {
        return false;
    }
    try {
        flow_table_probe($pdo, $table);
        return true;
    } catch (Throwable) {
        return false;
    }
}
