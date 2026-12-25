<?php

declare(strict_types=1);
require_once __DIR__ . '/contacts_maint/MaintRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/hook_scoped_tokens.php';

/**
 * E-post som kontaktens nyckel (PR C, steg 1).
 *
 * Normalisering: flow_kontakt_email() i kontakter.php är det enda stället (trim, gemener,
 * «Namn <a@b>» och mailto: skalas, tomt/ogiltigt blir ''). Matchning (flow_kontakt_find):
 * mejl först, sedan gata med krav på att mejl, telefon eller namn stämmer, sedan telefon+namn.
 * Kontakter utan mejl har ingen unik nyckel och matchas vidare på telefon+namn.
 *
 * Hookar:
 *  - kontakter.email_dupes        Skrivskyddad. Dubblettgrupper per normaliserat mejl.
 *  - kontakter.email_merge        write=1 + groups. Backup-zip och före-bild, radantal före/efter.
 *                                 Slår ihop via flow_contacts_merge_pair (ånger: contacts.merge_duplicates_undo).
 *  - kontakter.email_unique_index Dry som standard. write=1 skapar unikt index på contact_emails(tenant_id, email)
 *                                 bara när inga dubbletter finns. Körs först när grupperna är lösta.
 * Hushåll (olika namn på samma mejl) slås aldrig ihop automatiskt. De kräver household_ok:1 i gruppen.
 * Inga JSON-filer raderas. Inga utskick.
 */

/** Per kund: UNIQUE (tenant_id, email). Det gamla globala namnet `contact_emails_email_unique` byts av flow_ensure_tenant_pk. */
const FLOW_EMAIL_KEY_INDEX = 'contact_emails_tenant_email_unique';
const FLOW_EMAIL_KEY_SAME = 'trolig samma person';
const FLOW_EMAIL_KEY_HOUSEHOLD = 'hushåll (olika namn)';

function flow_email_key_authorized(string $action): bool
{
    if (function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized()) {
        return true;
    }
    return flow_hook_scoped_authorized($action);
}

/** @param array<string, mixed> $input */
function flow_email_key_wants_write(array $input): bool
{
    $w = $input['write'] ?? null;
    return $w === 1 || $w === '1' || $w === true;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_email_key_dispatch(string $action, array $input): array
{
    if (!flow_email_key_authorized($action)) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    try {
        $result = match ($action) {
            'kontakter.email_dupes' => flow_email_key_dupes($input),
            'kontakter.email_merge' => flow_email_key_merge($input),
            'kontakter.email_unique_index' => flow_email_key_unique_index($input),
            default => ['ok' => false, 'error' => 'Okänd åtgärd.'],
        };
    } catch (Throwable $e) {
        error_log($action . ': ' . $e::class . ': ' . $e->getMessage());
        $result = ['ok' => false, 'error' => 'Avbröts. Se loggen.'];
    }
    if (!isset($result['status'])) {
        $result['status'] = !empty($result['ok']) ? 200 : 400;
    }
    return $result;
}

function flow_email_key_pdo(): ?PDO
{
    $store = function_exists('flow_store') ? flow_store() : null;
    return $store instanceof FlowPdoStore ? $store->pdo() : null;
}

/**
 * Grupper med samma normaliserade mejl på fler än en kontakt.
 *
 * @param array<string, array<string, mixed>> $contacts
 * @return array<string, list<string>> mejl => kontakt-id
 */
function flow_email_key_groups(array $contacts): array
{
    $by = [];
    foreach ($contacts as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        foreach (flow_kontakt_row_email_keys($row) as $email) {
            if (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email)) {
                continue;
            }
            $by[$email][(string) $id] = true;
        }
    }
    $out = [];
    foreach ($by as $email => $ids) {
        if (count($ids) > 1) {
            $list = array_map('strval', array_keys($ids));
            sort($list, SORT_STRING);
            $out[(string) $email] = $list;
        }
    }
    ksort($out, SORT_STRING);
    return $out;
}

/** @param list<array<string, mixed>> $rows */
function flow_email_key_classify(array $rows): string
{
    $names = [];
    foreach ($rows as $row) {
        $n = trim(flow_kontakt_row_name($row));
        if ($n !== '' && !flow_kontakt_name_is_garbage($n) && !flow_kontakt_name_is_email($n)) {
            $names[] = $n;
        }
    }
    for ($i = 0; $i < count($names); $i++) {
        for ($j = $i + 1; $j < count($names); $j++) {
            if (!flow_kontakt_party_names_agree($names[$i], $names[$j])) {
                return FLOW_EMAIL_KEY_HOUSEHOLD;
            }
        }
    }
    return FLOW_EMAIL_KEY_SAME;
}

/**
 * Påminnelser, ordrar och bokningar per kontakt. Läser bara.
 * Aktiv påminnelse = ej slutförd. Snoozad (förfaller senare än nu) och parkerad
 * (lista eller tagg med "parker") räknas också som aktiva men visas separat.
 * Ordrar: purchases.contact_id, contact_id/kontakt-id i orderns payload eller
 * orderns påminnelse (purchases.reminder_id) med contact_id. Går en läsning inte
 * att göra blir orders_unknown true, och merge vägrar då gruppen.
 *
 * @param list<string> $ids
 * @return array<string, array<string, mixed>>
 */
function flow_email_key_activity(?PDO $pdo, array $ids, ?int $now = null): array
{
    $now = $now ?? time();
    $nowStr = date('Y-m-d H:i:s', $now);
    $out = [];
    foreach ($ids as $id) {
        $out[$id] = [
            'reminders' => 0, 'reminders_open' => 0, 'reminders_snoozed' => 0, 'reminders_parked' => 0,
            'reminder_last' => '', 'booking_last' => '', 'bookings' => 0,
            'orders' => 0, 'order_last' => '', 'orders_unknown' => false, 'reminders_unknown' => false,
        ];
    }
    if ($ids === []) {
        return $out;
    }
    if (!$pdo instanceof PDO) {
        foreach ($out as $id => $_) {
            $out[$id]['orders_unknown'] = true;
            $out[$id]['reminders_unknown'] = true;
        }
        return $out;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = flow_contacts_maint_repo($pdo)->prepare(flow_reminder_sql('remailkey01') . $in . ')');
        $tenant = flow_tenant_param();
        $st->execute(array_merge([$tenant, $tenant], $ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cid = (string) ($r['contact_id'] ?? '');
            if (!isset($out[$cid])) {
                continue;
            }
            $out[$cid]['reminders']++;
            $out[$cid]['reminder_last'] = max($out[$cid]['reminder_last'], (string) ($r['updated_at'] ?? ''), (string) ($r['created_at'] ?? ''));
            if (trim((string) ($r['completed_at'] ?? '')) !== '') {
                continue;
            }
            $out[$cid]['reminders_open']++;
            $due = trim((string) ($r['due_at'] ?? ''));
            if ($due !== '' && $due > $nowStr) {
                $out[$cid]['reminders_snoozed']++;
            }
            $tagList = mb_strtolower((string) ($r['tags'] ?? '') . ' ' . (string) ($r['list_name'] ?? ''), 'UTF-8');
            if (str_contains($tagList, 'parker')) {
                $out[$cid]['reminders_parked']++;
            }
        }
    } catch (Throwable) {
        foreach ($out as $id => $_) {
            $out[$id]['reminders_unknown'] = true;
        }
    }
    try {
        foreach (flow_booking_repository($pdo)->groupedByContacts($ids) as $r) {
            $cid = (string) ($r['contact_id'] ?? '');
            if (isset($out[$cid])) {
                $out[$cid]['bookings'] = (int) $r['n'];
                $out[$cid]['booking_last'] = (string) ($r['u'] ?? '');
            }
        }
    } catch (Throwable) {
    }
    // Ordrar: en order räknas en gång per kontakt även om flera vägar träffar.
    $seen = [];
    $hit = static function (string $cid, string $orderId, string $updated) use (&$out, &$seen): void {
        if (!isset($out[$cid]) || isset($seen[$cid][$orderId])) {
            return;
        }
        $seen[$cid][$orderId] = true;
        $out[$cid]['orders']++;
        $out[$cid]['order_last'] = max($out[$cid]['order_last'], $updated);
    };
    $cols = [];
    try {
        $cols = flow_order_repository()->probeColumnNames($pdo);
        if (isset($cols['contact_id'])) {
            foreach (flow_order_repository()->rowsForContacts($pdo, $ids) as $r) {
                $hit((string) $r['contact_id'], (string) $r['reminder_id'], (string) ($r['updated_at'] ?? ''));
            }
        }
        foreach (flow_order_repository()->rowsJoinedReminders($pdo, $ids) as $r) {
            $hit((string) $r['contact_id'], (string) $r['reminder_id'], (string) ($r['updated_at'] ?? ''));
        }
        // Kontaktreferenser i orderdata. Id:n är hashar, så LIKE ger inga falska träffar på delsträngar av namn.
        // Tenantens ordrar läses i bitar (minne), LIKE '%id%' tolkas i PHP. Bara träffarna sparas mellan bitarna.
        $found = [];
        foreach (flow_email_key_order_chunks($pdo) as $orders) {
            foreach (flow_email_key_order_hits($ids, $orders) as $cid => $list) {
                foreach ($list as $oi) {
                    $found[$cid][] = [(string) $orders[$oi]['reminder_id'], (string) ($orders[$oi]['updated_at'] ?? '')];
                }
            }
        }
        foreach ($ids as $cid) {
            foreach ($found[(string) $cid] ?? [] as [$rid, $upd]) {
                $hit($cid, $rid, $upd);
            }
        }
    } catch (Throwable) {
        foreach ($out as $id => $_) {
            $out[$id]['orders_unknown'] = true;
        }
    }
    return $out;
}

/**
 * Tenantens ordrar i bitar om 500 (reminder_id stigande), samma urval som payloadLike(%): tenant_id och live, ej NULL-payload.
 * SQL ligger i orderlagret (FlowOrderQueries::payloadChunk).
 *
 * @return Generator<int,list<array<string,mixed>>>
 */
function flow_email_key_order_chunks(PDO $pdo): Generator
{
    $after = null; // första biten utan nedre gräns, så reminder_id 0 kommer med
    while (true) {
        $rows = flow_order_repository()->payloadChunk($pdo, $after);
        if ($rows === []) {
            return;
        }
        yield $rows;
        if (count($rows) < 500) {
            return;
        }
        $after = (int) end($rows)['reminder_id'];
    }
}

/** Id av [A-Za-z0-9_-] med minst ett bokstavligt tecken (snabbspåret i order_hits). */
function flow_email_key_plain_id(string $cid): bool
{
    return preg_match('/^[A-Za-z0-9_-]+$/D', $cid) === 1 && trim($cid, '_') !== '';
}

/**
 * Vilka ordrar (index, stigande) som matchar LIKE '%id%' per kontakt-id.
 * Id av [A-Za-z0-9_-] med minst ett bokstavligt tecken: index över id:ts längsta segment (delat på _),
 * så varje payload skannas en gång per segmentlängd. Övriga id (%, icke-ASCII, tomt) går via regex.
 * Flerbytetecken i payload blir ett tecken (\x01) så att _ matchar ett tecken som i SQL.
 *
 * @param list<string> $ids
 * @param list<array<string,mixed>> $orders
 * @return array<string,list<int>>
 */
function flow_email_key_order_hits(array $ids, array $orders): array
{
    $found = [];
    $map = []; // [segmentlängd][gemener][] = [id, segment, offset, id-längd]
    foreach ($ids as $cid) {
        $cid = (string) $cid;
        $found[$cid] = [];
        if (!flow_email_key_plain_id($cid)) {
            continue;
        }
        $low = strtolower($cid);
        $segs = explode('_', $low);
        $best = 0;
        $offs = [];
        $o = 0;
        foreach ($segs as $k => $sg) {
            $offs[$k] = $o;
            $o += strlen($sg) + 1;
            if (strlen($sg) > strlen($segs[$best])) {
                $best = $k;
            }
        }
        $map[strlen($segs[$best])][$segs[$best]][] = [$cid, $segs, $offs, strlen($low), $best];
    }
    $re = [];
    foreach ($ids as $cid) {
        $cid = (string) $cid;
        if (!isset($re[$cid]) && !flow_email_key_plain_id($cid)) {
            $re[$cid] = flow_email_key_like_regex($cid);
        }
    }
    foreach ($orders as $oi => $r) {
        $p = (string) ($r['payload'] ?? '');
        if ($map !== []) {
            $q = preg_match('/[\x80-\xff]/', $p) ? (preg_replace('/[^\x00-\x7f]/su', "\x01", $p) ?? preg_replace('/[\x80-\xff]/', "\x01", $p)) : $p;
            $q = strtolower($q);
            $n = strlen($q);
            foreach ($map as $len => $byseg) {
                for ($pos = 0, $last = $n - $len; $pos <= $last; $pos++) {
                    if (!isset($byseg[$sub = substr($q, $pos, $len)])) {
                        continue;
                    }
                    foreach ($byseg[$sub] as [$cid, $segs, $offs, $idlen, $best]) {
                        $start = $pos - $offs[$best];
                        if ($start < 0 || $start + $idlen > $n) {
                            continue;
                        }
                        foreach ($segs as $k => $sg) {
                            if ($k !== $best && $sg !== '' && substr_compare($q, $sg, $start + $offs[$k], strlen($sg)) !== 0) {
                                continue 2;
                            }
                        }
                        $found[$cid][$oi] = true;
                    }
                }
            }
        }
        foreach ($re as $cid => $rx) {
            if (flow_email_key_like_match($rx, $p)) {
                $found[$cid][$oi] = true;
            }
        }
    }
    return array_map(static function (array $f): array {
        ksort($f);
        return array_keys($f);
    }, $found);
}

/** SQL LIKE '%$needle%' som regex: % = valfri text, _ = ett tecken, skiftlägesokänsligt, punkt tar radbrytning. */
function flow_email_key_like_regex(string $needle): string
{
    $body = '';
    foreach (preg_split('//u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($needle) as $ch) {
        $body .= $ch === '%' ? '.*' : ($ch === '_' ? '.' : preg_quote($ch, '/'));
    }
    return '/' . $body . '/is';
}

function flow_email_key_like_match(string $re, string $payload): bool
{
    $m = @preg_match($re . 'u', $payload);
    if ($m === false && preg_last_error() === PREG_BAD_UTF8_ERROR) {
        $m = @preg_match($re, $payload); // ogiltig UTF-8 i payload: bytevis
    }
    if ($m === false) {
        throw new RuntimeException('LIKE-matchning misslyckades: ' . preg_last_error_msg());
    }
    return $m === 1;
}

/**
 * Varför en kontakt stoppar merge. Tom lista = inget hinder.
 *
 * @param array<string, mixed> $a
 * @return list<string>
 */
function flow_email_key_blockers(array $a): array
{
    $why = [];
    if (($a['orders'] ?? 0) > 0) {
        $why[] = 'order';
    }
    if (($a['reminders_open'] ?? 0) > 0) {
        $why[] = 'aktiv påminnelse';
    }
    if (!empty($a['orders_unknown'])) {
        $why[] = 'ordrar gick inte att läsa';
    }
    if (!empty($a['reminders_unknown'])) {
        $why[] = 'påminnelser gick inte att läsa';
    }
    return $why;
}

/**
 * kontakter.email_dupes. Ändrar inget, oavsett write.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_email_key_dupes(array $input): array
{
    $now = isset($input['now']) && is_string($input['now']) && strtotime($input['now']) !== false ? strtotime($input['now']) : time();
    $remSince = date('Y-m-d H:i:s', $now - 31 * 86400);
    $actSince = date('Y-m-d H:i:s', $now - 92 * 86400);
    $contacts = flow_kontakter_load();
    $groups = flow_email_key_groups($contacts);
    $allIds = [];
    foreach ($groups as $ids) {
        foreach ($ids as $id) {
            $allIds[$id] = true;
        }
    }
    $activity = flow_email_key_activity(flow_email_key_pdo(), array_keys($allIds), $now);
    $onlyActive = !empty($input['active_only']);
    $out = [];
    $counts = ['groups' => 0, 'contacts' => 0, 'active_groups' => 0, 'households' => 0, 'mergeable_groups' => 0];
    foreach ($groups as $email => $ids) {
        $rows = [];
        $members = [];
        $groupActive = false;
        $groupBlock = [];
        foreach ($ids as $id) {
            $row = $contacts[$id];
            $rows[] = $row;
            $a = $activity[$id];
            // contacts.updated_at räknas inte: bara påminnelser, bokningar och ordrar.
            $last = max($a['reminder_last'], $a['booking_last'], $a['order_last']);
            $blockers = flow_email_key_blockers($a);
            $active = $blockers !== []
                || ($a['reminder_last'] !== '' && $a['reminder_last'] >= $remSince)
                || ($last !== '' && $last >= $actSince);
            $groupActive = $groupActive || $active;
            foreach ($blockers as $why) {
                $groupBlock[$why] = true;
            }
            $members[] = [
                'id' => $id,
                'name' => flow_kontakt_row_name($row),
                'address' => trim(implode(', ', array_filter([
                    trim((string) ($row['street'] ?? '')),
                    trim(trim((string) ($row['postal_code'] ?? '')) . ' ' . trim((string) ($row['city'] ?? ''))),
                ], static fn(string $s): bool => $s !== ''))),
                'company' => (string) ($row['company'] ?? ''),
                'last_activity' => $last,
                'reminders' => $a['reminders'],
                'reminders_open' => $a['reminders_open'],
                'reminders_snoozed' => $a['reminders_snoozed'],
                'reminders_parked' => $a['reminders_parked'],
                'reminder_last' => $a['reminder_last'],
                'orders' => $a['orders'],
                'orders_unknown' => $a['orders_unknown'],
                'bookings' => $a['bookings'],
                'active' => $active,
                'blockers' => $blockers,
            ];
        }
        if ($onlyActive && !$groupActive) {
            continue;
        }
        $class = flow_email_key_classify($rows);
        $counts['groups']++;
        $counts['contacts'] += count($ids);
        $counts['active_groups'] += $groupActive ? 1 : 0;
        $counts['households'] += $class === FLOW_EMAIL_KEY_HOUSEHOLD ? 1 : 0;
        $counts['mergeable_groups'] += $groupBlock === [] ? 1 : 0;
        $out[] = ['email' => $email, 'class' => $class, 'active' => $groupActive, 'mergeable' => $groupBlock === [], 'blockers' => array_keys($groupBlock), 'contacts' => $members];
    }
    usort($out, static fn(array $a, array $b): int => [$b['active'], $a['email']] <=> [$a['active'], $b['email']]);
    return [
        'ok' => true,
        'action' => 'kontakter.email_dupes',
        'dry' => true,
        'written' => false,
        'active_rule' => 'order eller öppen påminnelse, eller påminnelse senaste 31 dagar, eller påminnelse/bokning/order senaste 92 dagar (contacts.updated_at räknas inte)',
        'merge_rule' => 'grupp kan slås ihop bara om ingen kontakt har order eller öppen påminnelse',
        'counts' => $counts,
        'groups' => $out,
    ];
}

/** @return array<string, int> */
function flow_email_key_row_counts(?PDO $pdo, array $ids): array
{
    $out = ['contacts' => -1, 'contact_emails' => -1, 'reminders' => -1, 'orders' => -1, 'bookings' => -1, 'reminders_linked' => -1, 'bookings_linked' => -1];
    if (!$pdo instanceof PDO) {
        return $out;
    }
    foreach (['contacts' => 'contacts', 'contact_emails' => 'contact_emails', 'reminders' => 'reminders', 'purchases' => 'orders', 'bookings' => 'bookings'] as $t => $k) {
        try {
            $out[$k] = flow_table_count($pdo, $t);
        } catch (Throwable) {
        }
    }
    if ($ids !== []) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (['reminders' => 'reminders_linked', 'bookings' => 'bookings_linked'] as $t => $k) {
            try {
                $tenant = in_array($t, FLOW_TENANT_TABLES, true); // fas 4: bara den aktuella kundens rader
                $tSql = 'SELECT COUNT(*) FROM ' . $t . ' WHERE ' . ($tenant ? 'tenant_id = ? AND ' : '') . 'contact_id IN (' . $in . ')';
                $st = flow_contacts_maint_repo($pdo)->prepare($tSql);
                $st->execute($tenant ? array_merge([flow_tenant_param()], $ids) : $ids);
                $out[$k] = (int) $st->fetchColumn();
            } catch (Throwable) {
            }
        }
    }
    return $out;
}

/**
 * Granskade grupper. Varje grupp: {email, keep, merge:[id,…], household_ok?:1}.
 * Id:n måste ligga i dagens dubblettgrupp för mejlet. Hushåll kräver household_ok:1.
 *
 * @param array<string, mixed> $input
 * @return array{plan: list<array{email:string, keep:string, merge:list<string>}>, errors: list<string>}
 */
function flow_email_key_merge_plan(array $input, array $contacts): array
{
    $groups = flow_email_key_groups($contacts);
    $plan = [];
    $errors = [];
    $used = [];
    $raw = $input['groups'] ?? null;
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw) || $raw === []) {
        return ['plan' => [], 'errors' => ['groups saknas.']];
    }
    foreach (array_values($raw) as $i => $g) {
        if (!is_array($g)) {
            $errors[] = "grupp $i: ogiltig";
            continue;
        }
        $email = flow_kontakt_email((string) ($g['email'] ?? ''));
        $keep = trim((string) ($g['keep'] ?? ''));
        $merge = array_values(array_unique(array_filter(array_map(static fn($v): string => trim((string) $v), is_array($g['merge'] ?? null) ? $g['merge'] : []), static fn(string $v): bool => $v !== '')));
        $current = $groups[$email] ?? [];
        if ($email === '' || $current === []) {
            $errors[] = "grupp $i: mejlet är ingen dubblettgrupp nu";
            continue;
        }
        if ($keep === '' || !in_array($keep, $current, true) || $merge === [] || in_array($keep, $merge, true)) {
            $errors[] = "grupp $i: keep/merge stämmer inte med gruppen";
            continue;
        }
        foreach ($merge as $m) {
            if (!in_array($m, $current, true)) {
                $errors[] = "grupp $i: $m ingår inte i gruppen";
                continue 2;
            }
        }
        $rows = array_map(static fn(string $id): array => $contacts[$id], array_merge([$keep], $merge));
        $okHousehold = ($g['household_ok'] ?? null) === 1 || ($g['household_ok'] ?? null) === '1' || ($g['household_ok'] ?? null) === true;
        if (flow_email_key_classify($rows) === FLOW_EMAIL_KEY_HOUSEHOLD && !$okHousehold) {
            $errors[] = "grupp $i: hushåll (olika namn) kräver household_ok:1";
            continue;
        }
        foreach (array_merge([$keep], $merge) as $id) {
            if (isset($used[$id])) {
                $errors[] = "grupp $i: $id finns i flera grupper";
                continue 2;
            }
            $used[$id] = true;
        }
        $plan[] = ['email' => $email, 'keep' => $keep, 'merge' => $merge];
    }
    return ['plan' => $plan, 'errors' => $errors];
}

/**
 * kontakter.email_merge. Utan write=1 visas bara planen.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_email_key_merge(array $input): array
{
    $write = flow_email_key_wants_write($input);
    $base = ['action' => 'kontakter.email_merge', 'dry' => !$write, 'written' => false];
    $contacts = flow_kontakter_load();
    $p = flow_email_key_merge_plan($input, $contacts);
    if ($p['errors'] !== []) {
        return ['ok' => false, 'error' => 'Grupperna stämmer inte. Inget ändrat.', 'errors' => $p['errors']] + $base;
    }
    $pdo = flow_email_key_pdo();
    // Vakt per grupp: order eller aktiv påminnelse på någon kontakt i gruppen (hela dagens grupp) lämnar den.
    $groupsNow = flow_email_key_groups($contacts);
    $allIds = [];
    foreach ($p['plan'] as $g) {
        foreach ($groupsNow[$g['email']] ?? [] as $id) {
            $allIds[$id] = true;
        }
    }
    $activity = flow_email_key_activity($pdo, array_keys($allIds));
    $plan = [];
    $left = [];
    foreach ($p['plan'] as $g) {
        $why = [];
        foreach ($groupsNow[$g['email']] ?? [] as $id) {
            foreach (flow_email_key_blockers($activity[$id] ?? ['orders_unknown' => true]) as $w) {
                $why[$w][] = $id;
            }
        }
        if ($why !== []) {
            $reasons = [];
            foreach ($why as $w => $wIds) {
                $reasons[] = $w . ' (' . implode(', ', $wIds) . ')';
            }
            $left[] = ['email' => $g['email'], 'keep' => $g['keep'], 'merge' => $g['merge'], 'reason' => implode('; ', $reasons)];
            continue;
        }
        $plan[] = $g;
    }
    $base['left'] = $left;
    if ($plan === []) {
        return ['ok' => true, 'plan' => [], 'merged_groups' => [], 'would_merge' => 0, 'merged' => 0, 'note' => 'Alla grupper lämnades. Inget ändrat.'] + $base;
    }
    $ids = [];
    foreach ($plan as $g) {
        foreach (array_merge([$g['keep']], $g['merge']) as $id) {
            $ids[] = $id;
        }
    }
    $before = flow_email_key_row_counts($pdo, $ids);
    if (!$write) {
        return ['ok' => true, 'plan' => $plan, 'counts_before' => $before, 'would_merge' => count($ids) - count($plan), 'would_merge_groups' => array_column($plan, 'email')] + $base;
    }
    if (!function_exists('flow_contacts_merge_pair')) {
        require_once __DIR__ . '/contacts_merge_duplicates.php';
    }
    $sqlRequired = flow_contacts_merge_sql_store('kontakter.email_merge');
    if ($sqlRequired !== null || !$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'sql_store_required', 'status' => 409] + $base;
    }
    // Backup först: en färsk migrate.backup (backup_dir) eller den delade zipen, sedan före-bild av raderna. Inga JSON-filer raderas.
    $backupDir = trim((string) ($input['backup_dir'] ?? ''));
    if ($backupDir !== '') {
        $chk = flow_email_key_backup_dir_check($backupDir);
        if (empty($chk['ok'])) {
            return ['ok' => false, 'error' => (string) $chk['error'] . ' Inget ändrat.', 'status' => 409] + $base;
        }
        $zipPath = (string) $chk['dir'];
    } else {
        if (!function_exists('flow_cutover_ensure_tree_zip')) {
            require_once __DIR__ . '/data_cutover_all.php';
        }
        $zip = function_exists('flow_cutover_ensure_tree_zip') ? flow_cutover_ensure_tree_zip(true) : ['ok' => false];
        $zipPath = !empty($zip['ok']) ? (string) ($zip['path'] ?? '') : '';
        if ($zipPath === '') {
            return ['ok' => false, 'error' => 'Backup-zipen saknas. Inget ändrat.'] + $base;
        }
    }
    $dir = rtrim(flow_data_dir(), '/') . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = $dir . '/kontakter-email-merge-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json';
    $dump = [];
    foreach ($ids as $id) {
        $dump[$id] = $contacts[$id] ?? null;
    }
    $json = json_encode(['plan' => $plan, 'contacts' => $dump, 'counts_before' => $before], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || @file_put_contents($file, $json, LOCK_EX) === false) {
        return ['ok' => false, 'error' => 'Före-bilden gick inte att skriva. Inget ändrat.'] + $base;
    }
    flow_contacts_merge_ensure($pdo);
    if (!flow_contacts_merge_run_lock($pdo)) {
        return ['ok' => false, 'error' => 'busy', 'status' => 409, 'backup' => basename($file), 'backup_zip' => basename($zipPath)] + $base;
    }
    $undoId = bin2hex(random_bytes(8));
    $merged = 0;
    $failed = [];
    try {
        foreach ($plan as $g) {
            foreach ($g['merge'] as $dup) {
                try {
                    flow_pdo_transaction($pdo, static fn(PDO $tx): array => flow_contacts_merge_pair($tx, $undoId, $g['keep'], $dup));
                    flow_contacts_merge_forget($dup);
                    $merged++;
                } catch (Throwable $e) {
                    flow_contacts_merge_forget();
                    $failed[] = ['id' => $dup, 'reason' => $e instanceof FlowContactsMergePairException ? $e->getMessage() : 'error'];
                }
            }
        }
    } finally {
        if (function_exists('flow_db_release_lock')) {
            flow_db_release_lock($pdo, 'flow_contacts_merge');
        }
    }
    $after = flow_email_key_row_counts($pdo, $ids);
    $out = [
        'ok' => $failed === [],
        'written' => $merged > 0,
        'dry' => false,
        'action' => 'kontakter.email_merge',
        'undo_id' => $undoId,
        'undo' => 'contacts.merge_duplicates_undo',
        'merged' => $merged,
        'failed' => $failed,
        'plan' => $plan,
        'merged_groups' => array_values(array_map(static fn(array $g): string => $g['email'], array_filter($plan, static fn(array $g): bool => !in_array(true, array_map(static fn(string $d): bool => in_array($d, array_column($failed, 'id'), true), $g['merge']), true)))),
        'left' => $left,
        'counts_before' => $before,
        'counts_after' => $after,
        'backup' => basename($file),
        'backup_zip' => $backupDir !== '' ? '' : basename($zipPath),
        'backup_dir' => $backupDir !== '' ? $zipPath : '',
    ];
    $audit = json_encode(['at' => date('c')] + $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($audit)) {
        @file_put_contents(rtrim(flow_data_dir(), '/') . '/kontakter-email-merge.jsonl', $audit . "\n", FILE_APPEND | LOCK_EX);
    }
    return $out;
}

/** Högsta ålder för backup_dir i sekunder. */
const FLOW_EMAIL_KEY_BACKUP_MAX_AGE = 6 * 3600;

/**
 * backup_dir ska vara en migrate.backup under privat/backups (privat/backups/ÅÅÅÅMMDD-HHMMSS),
 * med manifest version 1 där contacts, reminders, purchases och bookings finns, och yngre än 6 h.
 *
 * @return array{ok:bool, error?:string, dir?:string, age_s?:int}
 */
function flow_email_key_backup_dir_check(string $backupDir, ?int $now = null): array
{
    if (!function_exists('flow_migrate_backup_stamp_dir')) {
        require_once __DIR__ . '/migrate/backup.php';
    }
    $raw = trim(str_replace('\\', '/', $backupDir), '/');
    if (preg_match('#^privat/backups/(\d{8}-\d{6})$#', $raw, $m) !== 1) {
        return ['ok' => false, 'error' => 'backup_dir ska vara privat/backups/ÅÅÅÅMMDD-HHMMSS.'];
    }
    $dir = flow_migrate_backup_stamp_dir($raw);
    if ($dir === '') {
        return ['ok' => false, 'error' => 'backup_dir finns inte under privat/backups.'];
    }
    $manifestFile = $dir . '/manifest.json';
    $json = is_file($manifestFile) && !is_link($manifestFile) ? file_get_contents($manifestFile) : false;
    $manifest = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($manifest) || (int) ($manifest['version'] ?? 0) !== 1) {
        return ['ok' => false, 'error' => 'backup_dir saknar giltigt manifest.'];
    }
    $have = [];
    foreach (is_array($manifest['tables'] ?? null) ? $manifest['tables'] : [] as $t) {
        if (is_array($t) && !empty($t['exists'])) {
            $have[(string) ($t['table'] ?? '')] = true;
        }
    }
    foreach (['contacts', 'reminders', 'purchases', 'bookings'] as $need) {
        if (!isset($have[$need])) {
            return ['ok' => false, 'error' => "backup_dir saknar tabellen $need."];
        }
    }
    $tz = new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm');
    $stampAt = DateTimeImmutable::createFromFormat('!Ymd-His', $m[1], $tz);
    $mtime = @filemtime($manifestFile);
    $at = $stampAt instanceof DateTimeImmutable ? $stampAt->getTimestamp() : 0;
    if (is_int($mtime) && $mtime > 0) {
        $at = $at > 0 ? min($at, $mtime) : $mtime;
    }
    $age = ($now ?? time()) - $at;
    if ($at <= 0 || $age > FLOW_EMAIL_KEY_BACKUP_MAX_AGE || $age < -300) {
        return ['ok' => false, 'error' => 'backup_dir är äldre än 6 h. Ta en ny migrate.backup.'];
    }
    return ['ok' => true, 'dir' => flow_migrate_backup_public_dir(basename($dir)), 'age_s' => $age];
}

/** SQL för det unika indexet. Samma kolumn och namn i SQLite och MySQL. Inget i schema/*.php (pinen rörs inte). */
function flow_email_key_index_sql(string $driver): string
{
    return ContactRepository::emailKeyIndexSql($driver);
}

function flow_email_key_index_exists(PDO $pdo, string $driver): bool
{
    try {
        if ($driver === 'mysql') {
            return flow_contacts_repo($pdo)->emailKeyIndexExists($driver, FLOW_EMAIL_KEY_INDEX);
        }
        $st = flow_contacts_maint_repo($pdo)->prepare("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ?");
        $st->execute([FLOW_EMAIL_KEY_INDEX]);
        return $st->fetchColumn() !== false;
    } catch (Throwable) {
        return false;
    }
}

/**
 * kontakter.email_unique_index. Dry visar dubbletter i contact_emails. write=1 skapar indexet
 * bara när dubbletterna är noll och contact_emails är ifylld (contact_emails_v1 = ok).
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_email_key_unique_index(array $input): array
{
    $write = flow_email_key_wants_write($input);
    $base = ['action' => 'kontakter.email_unique_index', 'dry' => !$write, 'written' => false, 'index' => FLOW_EMAIL_KEY_INDEX];
    $pdo = flow_email_key_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_contact_emails_table_exists') || !flow_contact_emails_table_exists($pdo)) {
        return ['ok' => false, 'error' => 'contact_emails saknas.'] + $base;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $exists = flow_email_key_index_exists($pdo, $driver);
    $dupes = flow_contacts_repo($pdo)->countDuplicateEmails();
    $backfilled = function_exists('flow_settings_value') && flow_settings_value($pdo, $driver, 'contact_emails_v1') === 'ok';
    $out = ['ok' => true, 'exists' => $exists, 'duplicate_emails' => $dupes, 'backfilled' => $backfilled, 'sql' => flow_email_key_index_sql($driver)] + $base;
    if (!$write || $exists) {
        return $out;
    }
    if ($dupes > 0) {
        return ['ok' => false, 'error' => 'Dubbletter finns kvar. Lös dem först (kontakter.email_dupes).'] + $out;
    }
    if (!$backfilled) {
        return ['ok' => false, 'error' => 'contact_emails är inte ifylld än (contact_emails_v1).'] + $out;
    }
    flow_contacts_maint_repo($pdo)->exec(flow_email_key_index_sql($driver));
    $out['exists'] = flow_email_key_index_exists($pdo, $driver);
    $out['written'] = $out['exists'];
    return $out;
}
