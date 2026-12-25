<?php

declare(strict_types=1);

/**
 * Tilldelning, utkast, godkännande, olästa, papperskorg och märkning.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/xai_key.php';

function flow_inkorg_staff(): array
{
    $out = [];
    foreach (flow_people() as $p) {
        $out[(string) $p['id']] = (string) ($p['name'] ?? $p['id']);
    }
    return $out;
}

/**
 * Tilldelningslistan för ett ärende. Ärendets kontor först, sedan det andra.
 * Båda kontorens personal får väljas oavsett vem som tittar.
 *
 * @return array<string, string>
 */
function flow_inkorg_assign_staff(?string $company = null): array
{
    $company = function_exists('flow_normalize_company') ? flow_normalize_company($company) : null;
    $first = [];
    $rest = [];
    foreach (flow_people() as $p) {
        $id = (string) ($p['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $name = (string) ($p['name'] ?? $id);
        if ($company !== null && (string) ($p['company'] ?? '') === $company) {
            $first[$id] = $name;
        } else {
            $rest[$id] = $name;
        }
    }

    return $first + $rest;
}

function flow_inkorg_assign(string $tid, string $person, bool $hand = false): array
{
    flow_inkorg_require_thread_company($tid);
    flow_inkorg_history_locked($tid);
    if ($person !== '' && !isset(flow_inkorg_staff()[$person])) {
        throw new InvalidArgumentException('Okänd person.');
    }
    $beforeAssignee = (string) (flow_inkorg_thread_meta($tid)['assignee'] ?? '');
    if (!function_exists('flow_company_of_person_token')) {
        require_once dirname(__DIR__) . '/company_realign.php';
    }
    $officeBefore = function_exists('flow_company_case_company') ? flow_company_case_company($tid) : '';
    $officeNext = $person !== '' && function_exists('flow_company_of_person_token')
        ? flow_company_of_person_token($person)
        : '';
    $saved = flow_inkorg_thread_write($tid, function (array $t) use ($person, $officeBefore, $officeNext) {
        $t['assignee'] = $person;
        if ($person !== '' && $officeNext !== '' && $officeBefore !== '' && $officeNext !== $officeBefore) {
            $t['company'] = $officeNext;
        }
        $t['updated_at'] = date('c');
        return $t;
    });
    if ($person !== '' && $officeNext !== '' && $officeBefore !== '' && $officeNext !== $officeBefore && function_exists('flow_company_sync_after_thread_assign')) {
        flow_company_sync_after_thread_assign($tid, $person, $officeNext);
    }
    if ($hand && $beforeAssignee !== $person) {
        flow_inkorg_review_assigned($tid, $person);
    }

    return $saved;
}

/**
 * Visat bolag. Mottagaren bestämmer vid ankomst. Ett sparat bolag som är samma
 * som ansvarigs bolag vinner sedan, så ärendet följer personen.
 */
function flow_company_thread_shown(array $meta, string $mailbox): string
{
    if (!function_exists('flow_company_thread_display')) {
        $path = dirname(__DIR__) . '/company_realign.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
    if (function_exists('flow_company_thread_display')) {
        return flow_company_thread_display($meta, $mailbox);
    }

    return $mailbox;
}

function flow_inkorg_can_approve(): bool
{
    return function_exists('flow_is_admin') && flow_is_admin();
}

/**
 * Svar eller anteckning. Svar blir alltid utkast «Väntar på godkännande» (inget skickas).
 * Anteckning sparas direkt och sätter status. Grok Bot-utkast: idempotent per ärende + mejl.
 */
function flow_inkorg_add_draft(string $tid, array $in, string $author, string $source = 'manual'): array
{
    flow_inkorg_history_locked($tid);
    $kind = ($in['kind'] ?? 'reply') === 'note' ? 'note' : 'reply';
    // Förenklad hantering: automatik sparar aldrig ett svarsutkast. Bara en människa (source manual), hooken inbox.save_draft
    // (ett uttryckligt anrop, explicit_hook) och interna anteckningar.
    if ($kind !== 'note' && $source !== 'manual' && empty($in['explicit_hook']) && flow_inkorg_auto_minimal()) {
        return ['id' => '', 'kind' => $kind, 'state' => 'skipped', 'source' => $source, 'author' => $author, 'body' => '', 'skipped' => 'auto_minimal'];
    }
    $body = trim((string) ($in['body'] ?? ''));
    if ($body === '') {
        throw new InvalidArgumentException('Skriv ett svar.');
    }
    $statusAfter = $kind === 'note' ? '' : (string) ($in['status_after'] ?? 'waiting_customer');
    if ($statusAfter !== '' && !isset(flow_inkorg_statuses()[$statusAfter])) {
        throw new InvalidArgumentException('Okänd status.');
    }
    $cc = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) ($in['cc'] ?? '')) ?: []), fn($x) => $x !== ''));
    foreach ($cc as $a) {
        if (!filter_var($a, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Ogiltig CC-adress.');
        }
    }
    $known = false;
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($store instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_sql_open_row')) {
        $known = flow_inkorg_sql_open_row($store, $tid) !== null;
    } else {
        foreach (flow_inkorg_threads() as $t) {
            if ($t['id'] === $tid) {
                $known = true;
            }
        }
    }
    if (!$known && function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid)) {
        $known = true;
    }
    if (!$known) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    $forMsg = (string) ($in['for_message'] ?? '');
    $key = $source === 'grok' ? hash('sha256', $tid . '|' . $forMsg) : '';
    $draft = [
        'id' => $key !== '' ? 'd-' . substr($key, 0, 12) : 'd-' . bin2hex(random_bytes(6)),
        'kind' => $kind, 'body' => mb_substr($body, 0, 20000), 'cc' => $cc,
        'status_after' => $statusAfter, 'author' => $author, 'source' => $source,
        'state' => $kind === 'note' ? 'note' : 'pending', 'for_message' => $forMsg,
        'created_at' => date('c'),
    ];
    $out = flow_inkorg_thread_write($tid, function (array $t) use ($draft, $kind, $statusAfter) {
        $drafts = array_values((array) ($t['drafts'] ?? []));
        $replaced = false;
        foreach ($drafts as $i => $d) {
            if (($d['id'] ?? '') === $draft['id']) {
                if (($d['state'] ?? '') === 'approved') {
                    $draft = $d; // godkänt utkast skrivs inte över
                } else {
                    $draft['created_at'] = $d['created_at'] ?? $draft['created_at'];
                    $drafts[$i] = $draft;
                }
                $replaced = true;
            }
        }
        if (!$replaced) {
            $drafts[] = $draft;
        }
        $t['drafts'] = $drafts;
        // Anteckning ändrar aldrig status; den sparas bara.
        $t['updated_at'] = date('c');
        return $t;
    });
    foreach ((array) $out['drafts'] as $d) {
        if ($d['id'] === $draft['id']) {
            return $d;
        }
    }
    return $draft;
}

/** Godkänn: bara Sam. Markeras «godkänd, ej skickad». Inget skickas och status ändras inte. */
function flow_inkorg_approve(string $tid, string $draftId, string $by): array
{
    flow_inkorg_history_locked($tid);
    $found = null;
    flow_inkorg_thread_write($tid, function (array $t) use ($draftId, $by, &$found) {
        foreach ((array) ($t['drafts'] ?? []) as $i => $d) {
            if (($d['id'] ?? '') === $draftId && ($d['kind'] ?? '') === 'reply') {
                $t['drafts'][$i]['state'] = 'approved';
                $t['drafts'][$i]['approved_by'] = $by;
                $t['drafts'][$i]['approved_at'] = date('c');
                $t['drafts'][$i]['sent'] = false;
                $found = $t['drafts'][$i];
            }
        }
        return $t;
    });
    if ($found === null) {
        throw new InvalidArgumentException('Utkastet finns inte.');
    }
    return $found;
}

function flow_inkorg_draft_delete(string $tid, string $draftId): ?array
{
    flow_inkorg_history_locked($tid);
    $removed = null;
    flow_inkorg_thread_write($tid, function (array $t) use ($draftId, &$removed) {
        $keep = [];
        foreach ((array) ($t['drafts'] ?? []) as $d) {
            if (!is_array($d)) {
                continue;
            }
            if ((string) ($d['id'] ?? '') === $draftId && (string) ($d['state'] ?? '') !== 'approved') {
                $removed = $d;
                continue;
            }
            $keep[] = $d;
        }
        $t['drafts'] = array_values($keep);
        return $t;
    });

    return is_array($removed) ? $removed : null;
}

function flow_inkorg_draft_undo_bag(?array $set = null): array
{
    $key = 'flow_inkorg_draft_undo';
    if ($set !== null) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[$key] = $set;
        } else {
            $GLOBALS['_FLOW_INKORG_DRAFT_UNDO'] = $set;
        }

        return $set;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $bag = $_SESSION[$key] ?? [];

        return is_array($bag) ? $bag : [];
    }
    $bag = $GLOBALS['_FLOW_INKORG_DRAFT_UNDO'] ?? [];

    return is_array($bag) ? $bag : [];
}

function flow_inkorg_draft_undo_remember(string $tid, array $draft): string
{
    $token = bin2hex(random_bytes(8));
    $bag = flow_inkorg_draft_undo_bag();
    $now = time();
    foreach ($bag as $old => $row) {
        if (!is_array($row) || (int) ($row['until'] ?? 0) < $now) {
            unset($bag[$old]);
        }
    }
    $bag[$token] = ['thread' => $tid, 'draft' => $draft, 'until' => $now + 15];
    if (count($bag) > 8) {
        $bag = array_slice($bag, -8, null, true);
    }
    flow_inkorg_draft_undo_bag($bag);

    return $token;
}

function flow_inkorg_draft_undo_pull(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $bag = flow_inkorg_draft_undo_bag();
    $snap = $bag[$token] ?? null;
    unset($bag[$token]);
    flow_inkorg_draft_undo_bag($bag);
    if (!is_array($snap) || (int) ($snap['until'] ?? 0) < time()) {
        return null;
    }

    return $snap;
}

/** Synligt Ångra i högst 15 sekunder efter att utkastet togs bort. */
function flow_inkorg_draft_undo_for(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '') {
        return null;
    }
    $bag = flow_inkorg_draft_undo_bag();
    $now = time();
    $hit = null;
    $dirty = false;
    foreach ($bag as $token => $row) {
        if (!is_array($row) || (int) ($row['until'] ?? 0) < $now) {
            unset($bag[$token]);
            $dirty = true;
            continue;
        }
        if ((string) ($row['thread'] ?? '') === $tid) {
            $hit = ['token' => (string) $token] + $row;
        }
    }
    if ($dirty) {
        flow_inkorg_draft_undo_bag($bag);
    }

    return $hit;
}

function flow_inkorg_thread_message_cap(): int
{
    return 200;
}

function flow_inkorg_trim_sep(string $text): string
{
    $trimmed = preg_replace('/^(?:\s*·\s*)+|(?:\s*·\s*)+$/u', '', $text);

    return trim(is_string($trimmed) ? $trimmed : $text);
}

function flow_inkorg_thread_public(array $t): array
{
    $last = $t['last'];
    return [
        'thread_id' => $t['id'], 'status' => $t['status'], 'assignee' => $t['assignee'], 'tags' => $t['tags'],
        'labels' => $t['labels'], 'test' => !empty($last['test']), 'last_message_id' => $last['message_id'],
        'messages' => array_map(fn($m) => ['message_id' => $m['message_id'], 'from' => $m['from'], 'from_name' => $m['from_name'] ?? '', 'subject' => $m['subject'], 'date' => $m['date'] ?: $m['received_at'], 'body' => $m['body']], $t['messages']),
        'drafts' => array_map(fn($d) => array_intersect_key($d, array_flip(['id', 'kind', 'state', 'source', 'body', 'created_at'])), $t['drafts']),
    ];
}

function flow_inkorg_needs_reply(array $t): bool
{
    if ($t['status'] !== 'open') {
        return false;
    }
    $lastAt = (string) ($t['last']['received_at'] ?? '');
    foreach ($t['drafts'] as $d) {
        if (($d['kind'] ?? '') === 'reply' && empty($d['forward']) && (string) ($d['created_at'] ?? '') >= $lastAt) {
            return false; // redan utkast efter senaste mejlet
        }
    }
    return in_array((string) ($t['labels']['action'] ?? ''), ['svara', 'svara och eskalera', 'följ upp'], true)
        && !in_array((string) ($t['labels']['type'] ?? ''), ['Information', 'Skräp'], true);
}

/** För bryggan: ärenden som behöver svar. $p1 = bara prioritet 1, annars övriga. */
function flow_inkorg_pending_threads(bool $p1, int $limit = 25): array
{
    $out = [];
    foreach (flow_inkorg_threads() as $t) {
        $prio = (int) ($t['labels']['priority'] ?? 9);
        if (!flow_inkorg_needs_reply($t) || ($p1 ? $prio !== 1 : $prio === 1) || ($p1 && !empty($t['needs_review']))) {
            continue;
        }
        $out[] = flow_inkorg_thread_public($t);
        if (count($out) >= $limit) {
            break;
        }
    }
    return $out;
}

function flow_inkorg_save_draft_hook(array $in): array
{
    $tid = trim((string) ($in['thread_id'] ?? ''));
    $mid = trim((string) ($in['message_id'] ?? ''), '<> ');
    if ($tid === '' && $mid !== '') {
        $m = flow_inkorg_get(substr(hash('sha256', $mid), 0, 16));
        $tid = $m ? (string) ($m['thread_id'] ?? $m['id']) : '';
    }
    if ($tid === '') {
        return ['ok' => false, 'error' => 'not_found'];
    }
    if ($mid === '') {
        foreach (flow_inkorg_threads() as $t) {
            if ($t['id'] === $tid) {
                $mid = (string) $t['last']['message_id'];
            }
        }
    }
    $d = flow_inkorg_add_draft($tid, ['kind' => 'reply', 'body' => $in['body'] ?? '', 'cc' => $in['cc'] ?? '', 'status_after' => $in['status_after'] ?? 'waiting_customer', 'for_message' => $mid, 'explicit_hook' => true], 'Grok Bot', 'grok');
    return ['ok' => true, 'thread_id' => $tid, 'draft_id' => $d['id'], 'state' => $d['state']];
}

/** Sparar kundens Grok-nyckel krypterat i SQL (flow_xai_key_save). Samma väg för kortet och åtgärden inkorg.llm_key. */
function flow_inkorg_llm_key_save(string $key, string $model): void
{
    flow_xai_key_save($key, $model);
}

// ---------- UX-runda: mejlbox, läst/oläst, papperskorg, sök, kund, testa regel ----------

/** Mejlbox per ärende: ord i mottagaradressen (listorna mejlbox-branch / mejlbox-hq på Regler). */
function flow_inkorg_brand(array $msgs): string
{
    foreach ($msgs as $m) {
        $co = (string) ($m['company'] ?? '');
        if (in_array($co, flow_company_scan_ids(), true)) {
            return $co;
        }
    }
    $lists = flow_inkorg_lists();
    foreach ($msgs as $m) {
        $to = mb_strtolower((string) ($m['to'] ?? '') . ' ' . (string) (flow_inkorg_header((array) ($m['headers'] ?? []), 'Delivered-To') ?? ''));
        foreach (flow_inkorg_known_boxes() as $co) {
            foreach ((array) ($lists['mejlbox-' . $co]['entries'] ?? []) as $w) {
                if ($w !== '' && str_contains($to, mb_strtolower((string) $w))) {
                    return $co;
                }
            }
        }
    }
    return '';
}

function flow_inkorg_me_id(): string
{
    $me = function_exists('flow_who_me_person') ? flow_who_me_person() : null;
    return is_array($me) ? (string) ($me['id'] ?? '') : '';
}

function flow_inkorg_is_unread(array $t, string $me = ''): bool
{
    $me = $me !== '' ? $me : flow_inkorg_me_id();
    $seen = (string) (($t['read'] ?? [])[$me] ?? '');
    return $seen === '' || $seen < (string) ($t['updated_at'] ?? '');
}

function flow_inkorg_mark_read(string $tid, string $me = '', string $updatedAt = ''): void
{
    $me = $me !== '' ? $me : flow_inkorg_me_id();
    if ($me === '' || $tid === '') {
        return;
    }
    try {
        flow_inkorg_require_thread_company($tid);
    } catch (InvalidArgumentException) {
        return;
    }
    $meta = flow_inkorg_thread_meta($tid);
    $seen = (string) (($meta['read'] ?? [])[$me] ?? '');
    $cmp = $updatedAt !== '' ? $updatedAt : (string) ($meta['updated_at'] ?? '');
    if ($seen !== '' && ($cmp === '' || strcmp($seen, $cmp) >= 0)) {
        return;
    }
    flow_inkorg_thread_write($tid, function (array $t) use ($me) {
        $t['read'][$me] = date('c');
        return $t;
    });
}

/** Läst eller oläst för en person. Fältet är trådens read-karta. updated_at rörs inte, så oläst inte tänds av själva markeringen. */
function flow_inkorg_set_seen(string $tid, bool $seen, string $me = ''): array
{
    $tid = trim($tid);
    flow_inkorg_require_thread_company($tid);
    $me = $me !== '' ? $me : flow_inkorg_me_id();
    if ($me === '') {
        throw new InvalidArgumentException('Inte behörig.');
    }
    if ($tid === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    $meta = flow_inkorg_threads_meta();
    $import = function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid);
    if (!isset($meta[$tid]) && !$import) {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    $row = flow_inkorg_thread_write($tid, function (array $t) use ($me, $seen): array {
        $read = is_array($t['read'] ?? null) ? $t['read'] : [];
        if ($seen) {
            $read[$me] = date('c');
        } else {
            unset($read[$me]);
        }
        $t['read'] = $read;

        return $t;
    });
    if (!$import && flow_inkorg_writes_sql_only()) {
        $store = flow_inkorg_pdo_store();
        if ($store instanceof FlowPdoInkorgStore) {
            $store->touchThreadClock($tid);
        }
    }

    return $row;
}

/**
 * Sparat oläst-tal från vykorten. null när cachen saknas.
 * Bygger inte trådar.
 */
function flow_inkorg_unread_cached(): ?int
{
    if (!function_exists('flow_inkorg_fast_counts_ready') || !function_exists('flow_inkorg_fast_scope_menu')) {
        return null;
    }
    $box = function_exists('flow_inkorg_box') ? flow_inkorg_box() : '';
    $me = function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '';
    $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';
    if ($scope === 'egna' && function_exists('flow_egna_me_id')) {
        $me = flow_egna_me_id();
    }
    $menu = flow_inkorg_fast_scope_menu($scope);
    $ready = flow_inkorg_fast_counts_ready($menu, $box, $me);
    if ((int) ($ready['at'] ?? 0) <= 0) {
        return null;
    }

    return (int) ($ready['unread'] ?? 0);
}

/** Olästa ärenden i Att göra-vyn. Samma urval, bolag och Egna/Allas som märket i menyn. */
function flow_inkorg_unread_count(): int
{
    if (isset($GLOBALS['_FLOW_INKORG_UNREAD'])) {
        return (int) $GLOBALS['_FLOW_INKORG_UNREAD'];
    }
    $cached = flow_inkorg_unread_cached();
    if ($cached !== null) {
        $GLOBALS['_FLOW_INKORG_UNREAD'] = $cached;

        return $cached;
    }
    // Regler och Vyer får inte läsa hela mejlboxen för märket i menyn.
    if (function_exists('flow_inkorg_settings_request') && flow_inkorg_settings_request()) {
        $GLOBALS['_FLOW_INKORG_UNREAD'] = 0;

        return 0;
    }
    $me = flow_inkorg_me_id();
    $box = function_exists('flow_inkorg_box') ? flow_inkorg_box() : '';
    $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';
    if ($scope === 'egna' && function_exists('flow_egna_me_id')) {
        $me = flow_egna_me_id();
    }
    // Samma urval som Att göra-vyn (och märket i fast-räknaren).
    $unreadPlan = flow_inkorg_view_plan_from_filter(flow_inkorg_view_att_gora_filter($box, $me));
    $n = 0;
    foreach (flow_inkorg_threads() as $t) {
        if (!is_array($t) || !flow_inkorg_view_plan_matches($t, $unreadPlan) || !flow_inkorg_is_unread($t, $me)) {
            continue;
        }
        $n++;
    }

    return $n;
}

/** Radera = papperskorg (mjuk radering, kan återställas), som i Help Scout. */
function flow_inkorg_trash(string $tid, bool $trash, string $by): array
{
    if ($tid === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    flow_inkorg_require_thread_company($tid);
    flow_inkorg_history_locked($tid);
    if ($trash && in_array($by, ['Grok', 'graph-cutover'], true) && function_exists('flow_lead_trash_protected')) {
        $full = flow_inkorg_thread_one($tid);
        if (is_array($full) && flow_lead_trash_protected($full)) {
            return $full;
        }
    }
    return flow_inkorg_thread_write($tid, function (array $t) use ($trash, $by) {
        if ($trash) {
            $t['deleted_at'] = date('c');
            $t['deleted_by'] = $by;
        } else {
            unset($t['deleted_at'], $t['deleted_by']);
            if ((string) ($t['status'] ?? '') === 'spam') {
                $t['status'] = 'open';
            }
        }
        $t['updated_at'] = date('c');
        return $t;
    });
}

/** Egen rubrik på ärendet: kontrolltecken bort, blanksteg ihop, högst 200 tecken. Tom text betyder originalämnet. */
function flow_inkorg_custom_subject_clean(string $title): string
{
    $title = (string) preg_replace('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $title);
    $title = trim((string) preg_replace('/\s+/u', ' ', $title));

    return trim(mb_substr($title, 0, 200));
}

/** Rubriken som visas i vyn: egen rubrik om den finns, annars originalämnet. Originalämnet i meddelandena ändras aldrig. */
function flow_inkorg_display_subject(array $thread): string
{
    $custom = flow_inkorg_custom_subject_clean((string) ($thread['custom_subject'] ?? ''));
    if ($custom !== '') {
        return $custom;
    }

    return trim((string) ($thread['first']['subject'] ?? ''));
}

/** Sparar egen rubrik i ärendets meta (per tenant och tråd). Tom text tar bort den. @return array<string, mixed> */
function flow_inkorg_set_custom_subject(string $tid, string $title): array
{
    if ($tid === '') {
        throw new InvalidArgumentException('Ärende saknas.');
    }
    flow_inkorg_require_thread_company($tid);
    flow_inkorg_history_locked($tid);
    $clean = flow_inkorg_custom_subject_clean($title);
    flow_inkorg_thread_write($tid, static function (array $t) use ($clean): array {
        if ($clean === '') {
            unset($t['custom_subject']);
        } else {
            $t['custom_subject'] = $clean;
        }
        $t['updated_at'] = date('c');

        return $t;
    });

    return ['id' => $tid, 'custom_subject' => $clean];
}
