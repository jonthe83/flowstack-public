<?php

declare(strict_types=1);

/**
 * Byt kontaktperson på ärendet (KOM-173).
 *
 * Ett verkligt byte: kontaktens ägare får owner['contact'] (samma semantik som kontaktsidan, så kundrutan,
 * flow_contacts_sole_recipient, offert/order-mottagare och kundunderlag följer den nya personen), en person
 * från påminnelsen/ordern läggs till som ägare när kontakten har plats, eller så kopplas ärendet om till en
 * annan befintlig kontakt (trådens contact_id; e-post flyttas aldrig). Före varje byte sparas en ångrapost i
 * trådens meta («contact_switch»). Personnummer visas aldrig. Inget mejl, SMS, Fortnox/Spiris-, Graph- eller
 * externt anrop. Svarsmottagaren (flow_inkorg_reply_recipient) styrs inte av kontaktpersonen.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_contact_person_norm(string $text): string
{
    return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text, 'UTF-8')));
}

/** Nyckel som kan räknas om på servern: källa + id + index + normaliserat namn. */
function flow_inkorg_contact_person_key(string $source, string $id, string $index, string $name): string
{
    return substr(hash('sha256', $source . '|' . $id . '|' . $index . '|' . flow_inkorg_contact_person_norm($name)), 0, 20);
}

/** @return array{name:string,email:string,phone:string} */
function flow_inkorg_contact_person_fields(array $p): array
{
    $clean = static fn($v): string => trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_scalar($v) ? (string) $v : ''));
    $phone = $clean($p['phone'] ?? $p['mobile'] ?? $p['telefon'] ?? '');

    return [
        'name' => mb_substr($clean($p['name'] ?? $p['namn'] ?? ''), 0, 120),
        'email' => mb_substr(mb_strtolower($clean($p['email'] ?? '')), 0, 190),
        'phone' => mb_substr($phone, 0, 40),
    ];
}

/** Kontaktens id för panelens kontakt (central kontakt). */
function flow_inkorg_contact_person_panel_id(?array $panelContact): string
{
    if (!is_array($panelContact)) {
        return '';
    }

    return trim((string) ($panelContact['contact_id'] ?? $panelContact['id'] ?? ''));
}

/** Index för kontaktpersonen bland ägarna (flaggan contact, annars första). */
function flow_inkorg_contact_person_index(array $owners): int
{
    foreach ($owners as $i => $o) {
        if (is_array($o) && !empty($o['contact'])) {
            return (int) $i;
        }
    }

    return 0;
}

/** Kontakten som valen gäller: panelens centrala kontakt, om den får ändras av den här användaren. */
function flow_inkorg_contact_person_row(string $panelId, string $tid = ''): ?array
{
    if ($panelId === '' || !function_exists('flow_kontakt_get')) {
        return null;
    }
    $row = flow_kontakt_get($panelId);
    if (!is_array($row) || !empty($row['deleted_at'])) {
        return null;
    }
    // Samma bolag som tråden (flow_kontakt_get har redan kontrollerat användarens behörighet).
    $rowCo = (string) (flow_normalize_company($row['company'] ?? null) ?? '');
    $threadCo = $tid !== '' ? (string) (flow_normalize_company(flow_inkorg_thread_company_of($tid)) ?? '') : '';
    if ($rowCo !== '' && $tid !== '' && $rowCo !== $threadCo) {
        return null;
    }

    return $row;
}

/** Samma person? Normaliserat namn, eller samma personnummer när båda har ett. */
function flow_inkorg_contact_person_same(array $a, array $b): bool
{
    $pa = function_exists('flow_norm_pnr') ? (string) flow_norm_pnr((string) ($a['pnr'] ?? '')) : '';
    $pb = function_exists('flow_norm_pnr') ? (string) flow_norm_pnr((string) ($b['pnr'] ?? '')) : '';
    if ($pa !== '' && $pb !== '') {
        return $pa === $pb;
    }
    $na = flow_inkorg_contact_person_norm((string) $a['name']);

    return $na !== '' && $na === flow_inkorg_contact_person_norm((string) $b['name']);
}

/**
 * Alla val med intern data (inkl. personnummer, bara för servern).
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_contact_person_collect(array $open, ?array $panelContact): array
{
    $panelId = flow_inkorg_contact_person_panel_id($panelContact);
    $row = flow_inkorg_contact_person_row($panelId, (string) ($open['id'] ?? ''));
    if ($row === null) {
        return [];
    }
    $owners = is_array($row['owners'] ?? null) ? array_values($row['owners']) : [];
    $cur = flow_inkorg_contact_person_index($owners);
    $out = [];
    $have = [];
    foreach ($owners as $i => $o) {
        if (!is_array($o)) {
            continue;
        }
        $f = flow_inkorg_contact_person_fields($o);
        if ($f['name'] === '') {
            continue; // personer utan namn visas inte
        }
        $p = $f + ['pnr' => trim((string) ($o['personnummer'] ?? ''))];
        $have[] = $p;
        $out[] = $p + [
            'key' => flow_inkorg_contact_person_key('owner', $panelId, 'o:' . $i, $f['name']),
            'kind' => 'owner', 'label' => 'Ägare ' . ($i + 1), 'idx' => $i, 'contact_id' => $panelId,
            'current' => $i === $cur, 'disabled' => false, 'reason' => '',
        ];
    }
    $full = count($owners) >= 2;
    $rem = function_exists('flow_inkorg_thread_reminder') ? flow_inkorg_thread_reminder($open) : null;
    $holders = [];
    if (is_array($rem)) {
        $holders[] = ['r' . (int) ($rem['id'] ?? 0), $rem];
        $pid = (int) ($rem['id'] ?? 0);
        if ($pid > 0 && function_exists('flow_purchase_get')) {
            $purchase = flow_purchase_get($pid);
            if (is_array($purchase)) {
                $holders[] = ['p' . $pid, $purchase];
            }
        }
    }
    foreach ($holders as [$hid, $holder]) {
        $cands = [];
        foreach (['owners' => 'Från ordern', 'medsokande' => 'Sökande'] as $listKey => $label) {
            $list = $holder[$listKey] ?? null;
            foreach (is_array($list) ? array_values($list) : [] as $n => $person) {
                if (is_array($person)) {
                    $cands[] = [$label, $listKey . ':' . $n, $person];
                }
            }
        }
        if (is_scalar($holder['huvudsokande'] ?? null) && trim((string) $holder['huvudsokande']) !== '') {
            $cands[] = ['Sökande', 'huvudsokande', ['name' => (string) $holder['huvudsokande']]];
        }
        foreach ($cands as [$label, $idx, $person]) {
            $f = flow_inkorg_contact_person_fields($person);
            if ($f['name'] === '') {
                continue;
            }
            $p = $f + ['pnr' => trim((string) ($person['personnummer'] ?? ''))];
            foreach ($have as $h) {
                if (flow_inkorg_contact_person_same($h, $p)) {
                    continue 2;
                }
            }
            $have[] = $p;
            $out[] = $p + [
                'key' => flow_inkorg_contact_person_key('order', $hid, $idx, $f['name']),
                'kind' => 'order', 'label' => $label, 'idx' => -1, 'contact_id' => $panelId,
                'current' => false, 'disabled' => $full,
                'reason' => $full ? 'Kontakten har redan två ägare – ändra på kontaktkortet' : '',
            ];
        }
    }

    return $out;
}

/**
 * Val som erbjuds för ärendet (utan personnummer).
 *
 * @return list<array{key:string,label:string,name:string,email:string,phone:string,kind:string,contact_id:string,current:bool,disabled:bool,reason:string}>
 */
function flow_inkorg_contact_person_choices(array $open, ?array $panelContact): array
{
    $out = [];
    foreach (flow_inkorg_contact_person_collect($open, $panelContact) as $c) {
        unset($c['pnr'], $c['idx']);
        $out[] = $c;
    }

    return $out;
}

/** Ångraposten som kundrutan och menyn visar, eller null. @return array<string, mixed>|null */
function flow_inkorg_contact_person_view(array $open): ?array
{
    $cs = $open['contact_switch'] ?? null;

    return is_array($cs) && isset($cs['kind'], $cs['contact_id']) ? $cs : null; // tom array = ingen post
}

/** Ärenderaden för tråden (samma lager som listan). */
function flow_inkorg_contact_person_thread(string $tid): ?array
{
    foreach (flow_inkorg_threads() as $t) {
        if ((string) ($t['id'] ?? '') === $tid) {
            return $t;
        }
    }

    return null;
}

function flow_inkorg_contact_person_hash_owners(mixed $owners): string
{
    return hash('sha256', (string) json_encode(is_array($owners) ? array_values($owners) : [], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
}

/** Hash av det som faktiskt ligger sparat på kontakten. */
function flow_inkorg_contact_person_owners_hash(string $cid): string
{
    $row = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($cid) : null;

    return flow_inkorg_contact_person_hash_owners(is_array($row) ? ($row['owners'] ?? []) : []);
}

/**
 * Flyttar contact-flaggan på kontakten (eventuellt efter att ha lagt till en ägare).
 *
 * @param array<string, mixed>|null $add person som ska läggas till (name, email, phone, pnr)
 * @return array{prev:int,new:int,added:bool,new_prev_email:string,new_prev_phone:string,flags:array<int,?bool>}
 */
function flow_inkorg_contact_person_apply_owner(string $cid, int $idx, string $name, ?array $add): array
{
    $res = flow_kontakter_mutate_ids([$cid], static function (array &$contacts) use ($cid, $idx, $name, $add): array {
        $row = $contacts[$cid] ?? null;
        if (!is_array($row)) {
            throw new InvalidArgumentException('Kontakten finns inte.');
        }
        $owners = is_array($row['owners'] ?? null) ? array_values($row['owners']) : [];
        $prev = flow_inkorg_contact_person_index($owners);
        $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
        $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
        $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        if ($add !== null) {
            if (count($owners) >= 2) {
                throw new InvalidArgumentException('Kontakten har redan två ägare – ändra på kontaktkortet.');
            }
            $pnr = '';
            if ((string) $add['pnr'] !== '' && function_exists('flow_kontakt_pnr_valid') && flow_kontakt_pnr_valid((string) $add['pnr'])) {
                $pnr = function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_pnr_store_value')
                    ? (string) flow_contacts_sole_pnr_store_value((string) $add['pnr'])
                    : flow_pnr_normalize((string) $add['pnr']);
            }
            $owners[] = ['name' => (string) $add['name'], 'personnummer' => $pnr, 'contact' => false,
                'email' => (string) $add['email'], 'phone' => (string) $add['phone'], 'saved_at' => $now];
            $idx = count($owners) - 1;
        } elseif (!is_array($owners[$idx] ?? null)
            || flow_inkorg_contact_person_norm((string) ($owners[$idx]['name'] ?? '')) !== flow_inkorg_contact_person_norm($name)) {
            throw new InvalidArgumentException('Kontakten har ändrats. Ladda om sidan.');
        }
        if ($idx === $prev) {
            throw new InvalidArgumentException('Redan kontaktperson.');
        }
        $newPrevEmail = trim((string) ($owners[$idx]['email'] ?? ''));
        $newPrevPhone = trim((string) ($owners[$idx]['phone'] ?? ''));
        $flags = [];
        foreach ($owners as $i => $o) {
            $flags[$i] = array_key_exists('contact', $o) ? (bool) $o['contact'] : null;
            $owners[$i]['contact'] = $i === $idx;
        }
        // Som kontaktsidan: den nya kontaktpersonen behåller egna värden, annars får den kontaktens nuvarande.
        if ($newPrevEmail === '') {
            $owners[$idx]['email'] = $email;
        }
        if ($newPrevPhone === '') {
            $owners[$idx]['phone'] = $phone;
        }
        $row['owners'] = $owners;
        $row['updated_at'] = $now;
        $contacts[$cid] = $row;

        return ['prev' => $prev, 'new' => $idx, 'added' => $add !== null, 'new_prev_email' => $newPrevEmail, 'new_prev_phone' => $newPrevPhone, 'flags' => $flags];
    });
    if (!is_array($res)) {
        throw new RuntimeException('Kontakten kunde inte sparas.');
    }

    return $res;
}

/**
 * Sparar ett byte (ägare, tillagd ägare eller omkoppling) eller ångrar det senaste.
 *
 * @param array<string, mixed> $post thread, choice | contact_id | undo
 * @return array{id:string,flash:string,name:string}
 */
function flow_inkorg_set_contact_person(string $tid, array $post, string $by): array
{
    if ($tid === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    flow_inkorg_require_thread_company($tid);
    flow_inkorg_history_locked($tid);
    if (function_exists('flow_inkorg_box_readonly') && flow_inkorg_box_readonly()) {
        throw new InvalidArgumentException('Inkorgen är skrivskyddad.');
    }
    $open = flow_inkorg_contact_person_thread($tid);
    if (!is_array($open)) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    $choice = trim((string) ($post['choice'] ?? ''));
    $searchId = trim((string) ($post['contact_id'] ?? ''));
    $now = date('c');
    $threadCid = trim((string) ($open['contact_id'] ?? ''));

    if (!empty($post['undo'])) {
        return flow_inkorg_contact_person_undo($tid, $open);
    }

    if ($choice !== '') {
        $panel = function_exists('flow_inkorg_panel_contact') ? flow_inkorg_panel_contact($open) : null;
        $hit = null;
        foreach (flow_inkorg_contact_person_collect($open, $panel) as $c) {
            if (hash_equals((string) $c['key'], $choice)) {
                $hit = $c;
                break;
            }
        }
        if ($hit === null) {
            throw new InvalidArgumentException('Okänt val av kontaktperson.');
        }
        if (!empty($hit['disabled'])) {
            throw new InvalidArgumentException((string) $hit['reason']);
        }
        $cid = (string) $hit['contact_id'];
        $oldSwitch = is_array($open['contact_switch'] ?? null) && ($open['contact_switch'] ?? []) !== [] ? $open['contact_switch'] : null;
        // 1. Ångraposten som 'pending' före kontaktskrivningen. Ingen synkkrok: kontakten är källan.
        flow_inkorg_contact_person_put($tid, ['kind' => $hit['kind'] === 'order' ? 'added_owner' : 'owner', 'status' => 'pending', 'contact_id' => $cid,
            'prev_thread_contact_id' => $threadCid, 'name' => (string) $hit['name'], 'by' => $by, 'at' => $now], $oldSwitch);
        try {
            $r = flow_inkorg_contact_person_apply_owner($cid, (int) $hit['idx'], (string) $hit['name'], $hit['kind'] === 'order' ? $hit : null);
        } catch (Throwable $e) {
            flow_inkorg_contact_person_put($tid, null, $oldSwitch);
            throw $e;
        }
        $entry = ['kind' => $r['added'] ? 'added_owner' : 'owner', 'status' => 'done', 'contact_id' => $cid, 'prev_index' => $r['prev'], 'new_index' => $r['new'],
            'added' => $r['added'], 'prev_thread_contact_id' => $threadCid, 'new_prev_email' => $r['new_prev_email'], 'new_prev_phone' => $r['new_prev_phone'], 'flags' => $r['flags'],
            'after' => flow_inkorg_contact_person_owners_hash($cid), 'name' => (string) $hit['name'], 'by' => $by, 'at' => $now];
        try {
            flow_inkorg_contact_person_put($tid, $entry, null);
        } catch (Throwable $e) {
            try {
                flow_inkorg_contact_person_restore_owners($cid, $entry);
                flow_inkorg_contact_person_put($tid, null, $oldSwitch);
            } catch (Throwable $e2) {
                error_log('inkorg.contact_person återställning: ' . $e2->getMessage());
            }
            throw $e;
        }

        return ['id' => $tid, 'flash' => 'Kontaktperson ändrad till ' . $hit['name'] . '.', 'name' => (string) $hit['name']];
    }

    if ($searchId !== '') {
        $row = flow_inkorg_contact_person_row_for_relink($tid, $searchId);
        $view = function_exists('flow_contacts_sole_view_from_contact') ? flow_contacts_sole_view_from_contact($row) : [];
        $name = flow_inkorg_contact_person_fields(['name' => $view['name'] ?? $row['name'] ?? ''])['name'];
        if ($name === '') {
            throw new InvalidArgumentException('Kontakten saknar namn.');
        }
        $entry = ['kind' => 'relink', 'status' => 'done', 'contact_id' => $searchId, 'prev_index' => -1, 'new_index' => -1, 'added' => false,
            'prev_thread_contact_id' => $threadCid, 'name' => $name, 'by' => $by, 'at' => $now];
        flow_inkorg_contact_person_store($tid, $entry, $searchId);

        return ['id' => $tid, 'flash' => 'Ärendet kopplat till ' . $name . '.', 'name' => $name];
    }

    throw new InvalidArgumentException('Välj en kontaktperson.');
}

/**
 * #1788: testkontakten hör till ärendet: dess e-post är avsändarens, eller den var ärendets kontakt före senaste bytet.
 */
function flow_inkorg_contact_person_test_is_own(string $tid, string $searchId, array $row): bool
{
    $thread = flow_inkorg_contact_person_thread($tid);
    if (!is_array($thread)) {
        return false;
    }
    $sw = is_array($thread['contact_switch'] ?? null) ? $thread['contact_switch'] : [];
    $prev = trim((string) ($sw['prev_thread_contact_id'] ?? ''));
    if ($prev !== '' && $prev === $searchId) {
        return true;
    }
    $sender = function_exists('flow_inkorg_thread_sender_email') ? flow_inkorg_thread_sender_email($thread) : '';
    if ($sender === '' || !function_exists('flow_inkorg_contact_emails_of')) {
        return false;
    }

    return in_array($sender, flow_inkorg_contact_emails_of($row), true);
}

/** Kontrollerar en sökt kontakt: samma bolags-, tenant- och testkontroller som tidigare. */
function flow_inkorg_contact_person_row_for_relink(string $tid, string $searchId): array
{
    $row = function_exists('flow_kontakt_get') ? flow_kontakt_get($searchId) : null;
    // #1788: en testkontakt som är ärendets egen kund (samma e-post som avsändaren) eller som ärendet var kopplat till
    // före senaste bytet får väljas, så att kopplingen går att byta tillbaka. Demons kontakter har @example.com och räknas som test.
    $testOnly = is_array($row) && empty($row['deleted_at'])
        && (!empty($row['is_test']) || (function_exists('flow_inkorg_contact_is_test') && flow_inkorg_contact_is_test($row)))
        && (function_exists('flow_inkorg_contact_in_scope') ? flow_inkorg_contact_in_scope($row) : true)
        && flow_inkorg_contact_person_test_is_own($tid, $searchId, $row);
    if (!is_array($row) || !empty($row['deleted_at'])
        || (!$testOnly && (!empty($row['is_test']) || (function_exists('flow_inkorg_contact_is_test') && flow_inkorg_contact_is_test($row))))
        || (function_exists('flow_inkorg_contact_in_scope') && !flow_inkorg_contact_in_scope($row))) {
        throw new InvalidArgumentException('Kontakten kan inte väljas.');
    }
    $rowCo = (string) (flow_normalize_company($row['company'] ?? null) ?? '');
    $threadCo = (string) (flow_normalize_company(flow_inkorg_thread_company_of($tid)) ?? '');
    if ($rowCo !== '' && $rowCo !== $threadCo) {
        throw new InvalidArgumentException('Kontakten kan inte väljas.');
    }

    return $row;
}

/** Skriver (eller, med null, tar bort/återställer) ångraposten på tråden. */
function flow_inkorg_contact_person_put(string $tid, ?array $entry, ?array $fallback): void
{
    $value = $entry ?? $fallback;
    flow_inkorg_thread_write($tid, static function (array $t) use ($value): array {
        if ($value === null) {
            unset($t['contact_switch']);
        } else {
            $t['contact_switch'] = $value;
        }
        $t['updated_at'] = date('c');

        return $t;
    });
}

/** Skriver ångraposten och (vid omkoppling) trådens contact_id + listspegeln. */
function flow_inkorg_contact_person_store(string $tid, array $entry, ?string $newThreadContact): void
{
    flow_inkorg_thread_write($tid, static function (array $t) use ($entry, $newThreadContact): array {
        $t['contact_switch'] = $entry;
        if ($newThreadContact !== null) {
            $t['contact_id'] = $newThreadContact;
        }
        $t['updated_at'] = date('c');

        return $t;
    });
    if ($newThreadContact !== null) {
        flow_inkorg_contact_person_mirror($tid, $newThreadContact);
    }
}

function flow_inkorg_contact_person_mirror(string $tid, string $cid): void
{
    if (!function_exists('flow_kontakter_relink_case_list_mirror') && is_file(dirname(__DIR__) . '/kontakter_relink_case.php')) {
        require_once dirname(__DIR__) . '/kontakter_relink_case.php';
    }
    // Tomt id skrivs som tomt på listraden, som relink_case-spegeln.
    if (function_exists('flow_kontakter_relink_case_list_mirror')) {
        flow_kontakter_relink_case_list_mirror($tid, $cid);
    }
}

/** Återställer exakt det senaste bytet, eller nekar när kontakten ändrats sedan dess. @return array{id:string,flash:string,name:string} */
function flow_inkorg_contact_person_undo(string $tid, array $open): array
{
    $sw = flow_inkorg_contact_person_view($open);
    if ($sw === null) {
        throw new InvalidArgumentException('Det finns inget byte att ångra.');
    }
    if ((string) ($sw['status'] ?? 'done') !== 'done') {
        throw new InvalidArgumentException('Bytet är inte klart. Det går inte att ångra just nu.');
    }
    $cid = (string) $sw['contact_id'];
    $kind = (string) $sw['kind'];
    $prevThread = (string) ($sw['prev_thread_contact_id'] ?? '');
    if ($kind === 'relink') {
        if (trim((string) ($open['contact_id'] ?? '')) !== $cid) {
            throw new InvalidArgumentException('Ärendet har kopplats om sedan bytet. Det går inte att ångra.');
        }
    } else {
        if (!in_array($kind, ['owner', 'added_owner'], true) || flow_inkorg_contact_person_row($cid, $tid) === null) {
            throw new InvalidArgumentException('Kontakten har ändrats sedan bytet. Det går inte att ångra.');
        }
        // Hash- och namnkontrollen sker inne i låset; ingen kontroll utanför avgör ensam.
        flow_inkorg_contact_person_restore_owners($cid, $sw);
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($kind, $prevThread): array {
        unset($t['contact_switch']);
        if ($kind === 'relink') {
            $t['contact_id'] = $prevThread;
        }
        $t['updated_at'] = date('c');

        return $t;
    });
    if ($kind === 'relink') {
        flow_inkorg_contact_person_mirror($tid, $prevThread);
    }

    return ['id' => $tid, 'flash' => 'Bytet ångrat.', 'name' => ''];
}

/**
 * Återställer ägarlistan till före bytet, i kontaktlåset. Nekar (utan skrivning) om ägarlistan inte längre är den som bytet skrev.
 *
 * @param array<string, mixed> $sw ångraposten
 */
function flow_inkorg_contact_person_restore_owners(string $cid, array $sw): void
{
    $prev = (int) ($sw['prev_index'] ?? 0);
    $new = (int) ($sw['new_index'] ?? 0);
    $added = !empty($sw['added']);
    $oldEmail = (string) ($sw['new_prev_email'] ?? '');
    $oldPhone = (string) ($sw['new_prev_phone'] ?? '');
    $flags = is_array($sw['flags'] ?? null) ? $sw['flags'] : [];
    $after = (string) ($sw['after'] ?? '');
    $deny = static fn() => new InvalidArgumentException('Kontakten har ändrats sedan bytet. Det går inte att ångra.');
    flow_kontakter_mutate_ids([$cid], static function (array &$contacts) use ($cid, $prev, $new, $added, $oldEmail, $oldPhone, $flags, $after, $sw, $deny): void {
        $row = $contacts[$cid] ?? null;
        if (!is_array($row) || $after === '' || !hash_equals($after, flow_inkorg_contact_person_hash_owners($row['owners'] ?? []))) {
            throw $deny();
        }
        $owners = array_values((array) $row['owners']);
        if (!is_array($owners[$new] ?? null) || !is_array($owners[$prev] ?? null)
            || flow_inkorg_contact_person_norm((string) ($owners[$new]['name'] ?? '')) !== flow_inkorg_contact_person_norm((string) ($sw['name'] ?? ''))
            || ($added && $new !== count($owners) - 1)) {
            throw $deny();
        }
        if ($added) {
            array_pop($owners);
        } else {
            $owners[$new]['email'] = $oldEmail;
            $owners[$new]['phone'] = $oldPhone;
        }
        foreach ($owners as $i => $o) {
            $was = array_key_exists($i, $flags) ? $flags[$i] : ($i === $prev);
            if ($was === null) {
                unset($owners[$i]['contact']);
            } else {
                $owners[$i]['contact'] = (bool) $was;
            }
        }
        $row['owners'] = $owners;
        $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
        $contacts[$cid] = $row;
    });
}
