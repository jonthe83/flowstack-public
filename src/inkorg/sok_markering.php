<?php

declare(strict_types=1);

/**
 * Sök, kundvy, regeltest, listkategori och påminnelsemarkering.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_thread_search(array $t, string $q): bool
{
    $q = mb_strtolower(trim($q));
    if ($q === '') {
        return true;
    }
    if (preg_match('/(?:^|\s)(?:från|till|ämne|har|före|efter|etikett|är):/ui', $q) === 1) {
        require_once dirname(__DIR__) . '/Inbox/Domain/InboxSearch.php';
        $parsed = flow_inbox_search_parse($q);
        $me = function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '';
        return flow_inbox_search_matches($t, $parsed, $me);
    }
    $bits = [
        (string) ($t['search_hay'] ?? ''),
        (string) ($t['list_snippet'] ?? ''),
        (string) ($t['customer_name'] ?? ''),
        (string) ($t['customer_email'] ?? ''),
    ];
    $lead = is_array($t['lead_customer'] ?? null) ? $t['lead_customer'] : [];
    $bits[] = (string) ($lead['name'] ?? '');
    $bits[] = (string) ($lead['email'] ?? '');
    $case = is_array($t['case_class'] ?? null) ? $t['case_class'] : [];
    $bits[] = (string) ($case['customer_name'] ?? '');
    $bits[] = (string) ($case['customer_email'] ?? '');
    foreach (['first', 'last'] as $key) {
        $m = is_array($t[$key] ?? null) ? $t[$key] : [];
        $bits[] = (string) ($m['subject'] ?? '');
        $bits[] = (string) ($m['from'] ?? '');
        $bits[] = (string) ($m['from_name'] ?? '');
        $bits[] = (string) ($m['customer_name'] ?? '');
        $bits[] = (string) ($m['customer_email'] ?? '');
    }
    if (function_exists('flow_inkorg_fast_who')) {
        $bits[] = flow_inkorg_fast_who($t);
    }
    if (function_exists('flow_inkorg_party')) {
        $party = flow_inkorg_party($t);
        $bits[] = (string) ($party['name'] ?? '');
        $bits[] = (string) ($party['email'] ?? '');
    }
    $contactId = trim((string) ($t['contact_id'] ?? ''));
    if ($contactId !== '' && function_exists('flow_inkorg_contact_record')) {
        $contact = flow_inkorg_contact_record($contactId);
        if (is_array($contact)) {
            $bits[] = (string) ($contact['name'] ?? '');
            $bits[] = (string) ($contact['email'] ?? '');
            foreach ((array) ($contact['emails'] ?? []) as $em) {
                if (is_scalar($em)) {
                    $bits[] = (string) $em;
                }
            }
        }
    }
    if (str_contains(mb_strtolower(implode("\n", $bits)), $q)) {
        return true;
    }
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $hay = mb_strtolower(implode("\n", [(string) ($m['subject'] ?? ''), (string) ($m['from'] ?? ''), (string) ($m['from_name'] ?? ''), (string) ($m['body'] ?? '')]));
        if (str_contains($hay, $q)) {
            return true;
        }
    }

    return false;
}

/** Kundpanel: namn, e-post, telefon och kundens andra ärenden (samma kund-e-post, inte plattformens From). */
function flow_inkorg_customer(array $open, array $threads): array
{
    $party = function_exists('flow_inkorg_party') ? flow_inkorg_party($open) : ['email' => mb_strtolower((string) ($open['first']['from'] ?? '')), 'name' => (string) ($open['first']['from_name'] ?? ''), 'phone' => '', 'form' => false, 'source' => 'from'];
    $email = mb_strtolower((string) ($party['email'] ?? ''));
    $name = (string) ($party['name'] ?? '');
    $phone = (string) ($party['phone'] ?? '');
    if (empty($party['form'])) {
        $scanned = 0;
        foreach (is_array($open['messages'] ?? null) ? $open['messages'] : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            if (++$scanned > 12) {
                break;
            }
            $from = mb_strtolower((string) ($m['from'] ?? ''));
            if ($email !== '' && $from !== $email) {
                continue;
            }
            $name = $name !== '' ? $name : (string) ($m['from_name'] ?? '');
            $blob = (string) ($m['body'] ?? '');
            if (strlen($blob) > 8000) {
                $blob = substr($blob, 0, 8000);
            }
            if ($phone === '' && preg_match('/(?<![\d+])(\+46|0046|0)\s?(7\d|[1-9]\d{0,2})[\s\-]?\d{2,3}[\s\-]?\d{2}[\s\-]?\d{2,3}(?!\d)/', $blob, $mm)) {
                $phone = trim($mm[0]);
            }
        }
    }
    $other = [];
    if ($email !== '') {
        foreach ($threads as $t) {
            if ($t['id'] === $open['id']) {
                continue;
            }
            $otherEmail = function_exists('flow_inkorg_party') ? (string) flow_inkorg_party($t)['email'] : '';
            if ($otherEmail === $email) {
                $other[] = $t;
            }
        }
    }
    if (flow_inbox_contact_name_rejected($name, $email !== '' ? [$email] : [])) {
        $name = '';
    }

    return ['name' => $name, 'email' => $email, 'phone' => $phone, 'cases' => $other, 'source' => (string) ($party['source'] ?? '')];
}

/** Testa regel: kör villkoren mot befintliga mejl utan att spara något. */
function flow_inkorg_rule_test(array $in): array
{
    $conds = [];
    foreach ((array) ($in['conditions'] ?? []) as $c) {
        $c = is_array($c) ? flow_inkorg_cond_clean($c) : null;
        if ($c !== null) {
            $conds[] = $c;
        }
    }
    if (!$conds) {
        throw new InvalidArgumentException('Ange minst ett villkor.');
    }
    $rule = ['id' => 'test', 'enabled' => true, 'match' => ($in['match'] ?? 'all') === 'any' ? 'any' : 'all', 'conditions' => $conds, 'type' => 'Information', 'action' => 'arkivera'];
    $hits = [];
    $total = 0;
    foreach (flow_inkorg_messages() as $m) {
        $total++;
        if (flow_inkorg_rule_matches($rule, $m)) {
            $hits[] = ['id' => (string) $m['id'], 'thread' => (string) ($m['thread_id'] ?? $m['id']), 'from' => (string) $m['from'], 'subject' => (string) ($m['subject'] ?? ''), 'type' => (string) ($m['labels']['type'] ?? '')];
        }
    }
    return ['total' => $total, 'count' => count($hits), 'hits' => array_slice(array_reverse($hits), 0, 50)];
}

/** Visningsnamn för den typ klassningen redan satt. Ny lead visas som Lead. */
function flow_inkorg_list_category(string $type): string
{
    $type = flow_inkorg_type_new(trim($type));
    return match ($type) {
        '' => '',
        'Ny lead' => 'Lead',
        default => $type,
    };
}

function flow_inkorg_list_category_class(string $label): string
{
    return match ($label) {
        'Lead' => ' is-lead',
        'Skräp' => ' is-skrap',
        'Information' => ' is-info',
        'Support', 'Service' => ' is-support',
        'Kräver åtgärd från oss' => ' is-atgard',
        'Påminnelse' => ' is-reminder',
        default => '',
    };
}

/** Etikett när typ finns. 14-dagarsgränsen används inte. $now lämnas kvar åt anropare. */
function flow_inkorg_list_category_mark(array $t, ?int $now = null): string
{
    unset($now);
    $label = flow_inkorg_list_category((string) ($t['labels']['type'] ?? ''));
    // Chippen och Informationsmappen ska säga samma sak. En kund som ligger kvar i Inkorgen får inte chippen Information.
    if (
        $label === 'Information'
        && !(function_exists('flow_inkorg_in_historik') && flow_inkorg_in_historik($t))
        && function_exists('flow_inkorg_folder_thread')
        && !flow_inkorg_folder_thread($t, 'information')
    ) {
        return '';
    }

    return $label;
}

function flow_inkorg_reminder_note_bit_sql(string $driver): string
{
    if ($driver === 'mysql') {
        $note = 'note COLLATE utf8mb4_bin';
        $q = "LOCATE('?id=', " . $note . ')';
        $a = "LOCATE('&id=', " . $note . ')';
        $start = 'SUBSTRING(' . $note . ", 1, 3) = 'id='";

        return 'CASE
            WHEN note IS NULL OR note = \'\' THEN \'\'
            WHEN ' . $start . ' AND (' . $q . ' = 0 OR 1 <= ' . $q . ') AND (' . $a . ' = 0 OR 1 <= ' . $a . ') THEN SUBSTRING(note, 1, 400)
            WHEN ' . $q . ' > 0 AND (' . $a . ' = 0 OR ' . $q . ' <= ' . $a . ') THEN SUBSTRING(note, ' . $q . ', 400)
            WHEN ' . $a . ' > 0 THEN SUBSTRING(note, ' . $a . ', 400)
            ELSE \'\'
        END';
    }

    return "CASE
        WHEN ifnull(note, '') = '' THEN ''
        WHEN substr(note, 1, 3) = 'id=' AND (instr(note, '?id=') = 0 OR 1 <= instr(note, '?id=')) AND (instr(note, '&id=') = 0 OR 1 <= instr(note, '&id=')) THEN substr(note, 1, 400)
        WHEN instr(note, '?id=') > 0 AND (instr(note, '&id=') = 0 OR instr(note, '?id=') <= instr(note, '&id=')) THEN substr(note, instr(note, '?id='), 400)
        WHEN instr(note, '&id=') > 0 THEN substr(note, instr(note, '&id='), 400)
        ELSE ''
    END";
}

function flow_inkorg_reminder_has_deleted_column(PDO $pdo): bool
{
    if (array_key_exists('_FLOW_REMINDER_HAS_DELETED', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_REMINDER_HAS_DELETED'];
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        $GLOBALS['_FLOW_REMINDER_HAS_DELETED'] = 1;

        return true;
    }
    try {
        if ($driver === 'mysql') {
            $stmt = $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reminders' AND COLUMN_NAME = 'deleted_at' LIMIT 1");
        } else {
            $stmt = $pdo->query("SELECT 1 FROM pragma_table_info('reminders') WHERE name = 'deleted_at' LIMIT 1");
        }
        $has = $stmt !== false && $stmt->fetchColumn() !== false;
    } catch (Throwable) {
        $has = false;
    }
    $GLOBALS['_FLOW_REMINDER_HAS_DELETED'] = $has ? 1 : 0;

    return $has;
}

/** @return array<string, true> */
function flow_inkorg_reminder_thread_narrow(PDO $pdo): array
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $bits = [$driver === 'mysql' ? flow_inkorg_reminder_note_bit_sql('mysql') : flow_inkorg_reminder_note_bit_sql('sqlite')];
    if ($driver === 'mysql') {
        $bits[] = flow_inkorg_reminder_note_bit_sql('sqlite');
    }
    $deleted = flow_inkorg_reminder_has_deleted_column($pdo) ? ', deleted_at' : '';
    $rows = null;
    $last = null;
    foreach ($bits as $bit) {
        try {
            $noteBitSql = 'SELECT thread_id, ' . $bit . ' AS note_bit' . $deleted . flow_reminder_sql('r6b4d88b409');
            $stmt = $pdo->prepare($noteBitSql);
            $rows = $stmt && $stmt->execute([flow_tenant_param()]) ? $stmt->fetchAll() : [];
            break;
        } catch (Throwable $e) {
            $last = $e;
            $rows = null;
        }
    }
    if (!is_array($rows)) {
        throw $last ?? new RuntimeException('Påminnelserna kunde inte läsas.');
    }
    $set = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (trim((string) ($row['deleted_at'] ?? '')) !== '') {
            continue;
        }
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($tid !== '') {
            $set[$tid] = true;
        }
        $fromNote = flow_inbox_reminder_thread_from_note((string) ($row['note_bit'] ?? ''));
        if ($fromNote !== '') {
            $set[$fromNote] = true;
        }
    }

    return $set;
}

/** @return array<string, true> */
function flow_inkorg_reminder_thread_set(bool $forget = false): array
{
    static $set = null;
    if ($forget) {
        // Tester: mängden cachas per request och måste kunna läsas om efter nya påminnelser.
        $set = null;

        return [];
    }
    if (is_array($set)) {
        return $set;
    }
    $set = [];
    if (!function_exists('flow_store')) {
        return $set;
    }
    try {
        $store = flow_store();
    } catch (Throwable $e) {
        unset($e);
        return $set;
    }
    if ($store instanceof FlowPdoStore) {
        try {
            $set = flow_inkorg_reminder_thread_narrow($store->pdo());
            $GLOBALS['_FLOW_REMINDER_THREAD_NARROW'] = 1;

            return $set;
        } catch (Throwable $e) {
            unset($e);
            $set = [];
        }
    }
    if (!function_exists('flow_reminders_every')) {
        return $set;
    }
    try {
        $rows = flow_reminders_every($store);
    } catch (Throwable $e) {
        unset($e);
        return $set;
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (flow_inbox_reminder_is_trashed($row)) {
            continue;
        }
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($tid !== '') {
            $set[$tid] = true;
        }
        $fromNote = flow_inbox_reminder_thread_from_note((string) ($row['note'] ?? ''));
        if ($fromNote !== '') {
            $set[$fromNote] = true;
        }
    }

    return $set;
}

function flow_inkorg_thread_has_reminder(string $tid): bool
{
    return $tid !== '' && isset(flow_inkorg_reminder_thread_set()[$tid]);
}

function flow_inkorg_shows_test(array $t): bool
{
    if (!empty($t['test_lead'])) {
        return true;
    }
    foreach ((array) ($t['tags'] ?? []) as $tag) {
        if ((string) $tag === 'test') {
            return true;
        }
    }

    return false;
}

function flow_inkorg_test_chip_html(array $t, string $class = 'ix-cat is-test'): string
{
    if (!flow_inkorg_shows_test($t)) {
        return '';
    }
    $class = trim($class);
    if ($class === '') {
        $class = 'ix-cat is-test';
    }

    return '<span class="' . e($class) . '">Test</span>';
}

/** Markeringen när automatiken lämnade offerten. Tom när den saknas. */
function flow_inkorg_quote_manual_text(array $t): string
{
    $bag = is_array($t['auto_quote_manual'] ?? null) ? $t['auto_quote_manual'] : [];
    $line = trim((string) ($bag['line'] ?? ''));
    if ($line !== '') {
        return $line;
    }
    $why = trim((string) ($bag['why'] ?? ''));
    if ($why === '') {
        return '';
    }

    return 'Offert ej skickad automatiskt – kräver manuell åtgärd: ' . $why;
}

/** @return list<string> */
function flow_inkorg_list_marks(array $t, ?int $now = null): array
{
    $out = [];
    $cat = flow_inkorg_list_category_mark($t, $now);
    if ($cat !== '') {
        $out[] = $cat;
    }
    if (!empty($t['offer_override'])) {
        $product = trim((string) ($t['labels']['product'] ?? ''));
        if ($product !== '' && !in_array($product, $out, true)) {
            $out[] = $product;
        }
    }
    if (flow_inkorg_thread_has_reminder((string) ($t['id'] ?? ''))) {
        $out[] = 'Påminnelse';
    }
    if (flow_inkorg_quote_manual_text($t) !== '') {
        $out[] = 'Offert ej skickad';
    }

    return $out;
}

/**
 * Fyller reminders.thread_id från mail-länken i anteckningen. dry=1 är standard.
 * Rapporten är bara antal.
 */
function flow_inkorg_reminder_label_backfill(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry')
        ? flow_auto_send_quote_is_dry($in)
        : (!array_key_exists('dry', $in) || !in_array($in['dry'], [0, '0', false], true));
    $linked = 0;
    $would = 0;
    $filled = 0;
    if (!function_exists('flow_store') || !function_exists('flow_reminders_every')) {
        return ['ok' => false, 'error' => 'not_found'];
    }
    foreach (flow_reminders_every(flow_store()) as $row) {
        if (!is_array($row) || flow_inbox_reminder_is_trashed($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        $stored = trim((string) ($row['thread_id'] ?? ''));
        if ($stored !== '') {
            $linked++;
            continue;
        }
        $fromNote = flow_inbox_reminder_thread_from_note((string) ($row['note'] ?? ''));
        if ($fromNote === '' || $id < 1) {
            continue;
        }
        $would++;
        if ($dry) {
            continue;
        }
        try {
            flow_store()->saveReminder($id, ['thread_id' => $fromNote]);
            $filled++;
        } catch (Throwable $e) {
            unset($e);
        }
    }

    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'linked' => $linked, 'would_fill' => $would, 'filled' => $filled];
}

/** Listtid som i Help Scout: klockslag i dag, annars «4 nov». */
function flow_inkorg_list_time(string $iso, ?int $now = null): string
{
    $ts = strtotime($iso) ?: 0;
    $now = $now ?? time();
    if ($ts === 0) {
        return '';
    }
    if (date('Y-m-d', $ts) === date('Y-m-d', $now)) {
        return date('H:i', $ts);
    }
    $mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'][(int) date('n', $ts) - 1];
    return (int) date('j', $ts) . ' ' . $mon . (date('Y', $ts) !== date('Y', $now) ? ' ' . date('Y', $ts) : '');
}

// ---------- Grok-instruktion, exempel (Skräp / Inte skräp) och regelstädning ----------

/** Datum för den sektion som just sparades. Övriga section_saved-nycklar lämnas. */
function flow_inkorg_section_mark(array &$d, string $section): void
{
    $saved = is_array($d['section_saved'] ?? null) ? $d['section_saved'] : [];
    $saved[$section] = date('Y-m-d');
    $d['section_saved'] = $saved;
}

function flow_inkorg_section_saved_label(string $section): string
{
    $d = flow_inkorg_json_file('settings.json');
    $day = is_array($d) ? (string) ($d['section_saved'][$section] ?? '') : '';
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? ' · senast ändrad ' . $day : '';
}
