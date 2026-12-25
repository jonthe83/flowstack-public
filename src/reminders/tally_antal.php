<?php

declare(strict_types=1);

/**
 * Räkningar, puls, kortets innehåll och öppning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Fem flikar, och vid behov Alla plus Mina, i ett svep.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return array{counts:array<string,int>,who:array<string,int>}
 */
function flow_reminders_sql_tally(FlowPdoStore $store, string $company, ?string $who, string $view, array $tag, ?string $today = null, ?string $now = null, bool $withWho = false): array
{
    $company = flow_normalize_company($company) ?? flow_company_first();
    $who = $who !== null ? trim($who) : '';
    $tag = flow_reminder_tag_mode($tag);
    $today ??= (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $now ??= flow_now();
    $empty = [
        'counts' => ['today' => 0, 'scheduled' => 0, 'all' => 0, 'waiting' => 0, 'done' => 0],
        'who' => [],
    ];
    $mina = flow_reminders_sql_mina_name($company);
    $emptyWho = ['all' => 0];
    if ($mina !== '') {
        $emptyWho[$mina] = 0;
    }
    $empty['who'] = $withWho ? $emptyWho : [];
    $pdo = $store->pdo();
    // Vyn ingår inte. Filterbyte och öppet kort läser samma post.
    $cacheKey = implode("\0", [
        $company,
        $who,
        (string) $tag['mode'],
        (string) ($tag['tag'] ?? ''),
        $mina,
        $today,
        'v2',
    ]);
    $scope = flow_reminders_count_cache_scope($pdo);
    $ttl = flow_reminders_count_cache_ttl();
    $fromBundle = static function (array $hit) use ($empty, $view, $withWho, $mina): array {
        $counts = $empty['counts'];
        foreach ($counts as $name => $_) {
            $counts[$name] = (int) ($hit['counts'][$name] ?? 0);
        }
        $whoOut = $withWho ? ['all' => 0] : [];
        if ($withWho && $mina !== '') {
            $whoOut[$mina] = 0;
        }
        $byView = is_array($hit['who_by_view'] ?? null) ? $hit['who_by_view'] : [];
        $lookup = $view === 'flagged' ? 'waiting' : $view;
        $one = is_array($byView[$lookup] ?? null) ? $byView[$lookup] : [];
        if ($withWho) {
            $whoOut['all'] = (int) ($one['all'] ?? 0);
            if ($mina !== '') {
                $whoOut[$mina] = (int) ($one[$mina] ?? 0);
            }
        }

        return ['counts' => $counts, 'who' => $whoOut];
    };
    if ($ttl > 0) {
        $bag = flow_reminders_count_cache_bag($scope);
        $hit = $bag[$cacheKey] ?? null;
        if (is_array($hit) && (time() - (int) ($hit['t'] ?? 0)) < $ttl && is_array($hit['counts'] ?? null) && is_array($hit['who_by_view'] ?? null)) {
            return $fromBundle($hit);
        }
    }
    $listId = flow_reminders_sql_list_id($pdo);
    if ($listId <= 0) {
        return $empty;
    }
    [$companySql, $companyArgs] = flow_reminder_company_sql($company);
    [$tagSql, $tagArgs] = flow_reminder_tag_sql($pdo, $tag);
    $whoSql = '1';
    $whoArgs = [];
    if ($who !== '') {
        [$whoSql, $whoArgs] = flow_reminder_assignee_sql($pdo, $who, $company);
    }
    $minaSql = '0';
    $minaArgs = [];
    if ($mina !== '') {
        [$minaSql, $minaArgs] = flow_reminder_assignee_sql($pdo, $mina, $company);
    }
    $flags = [];
    $args = [];
    foreach (array_keys($empty['counts']) as $oneView) {
        [$viewSql, $viewArgs] = flow_reminder_view_sql($oneView, $today, $now);
        $flags[] = 'CASE WHEN (' . $viewSql . ') THEN 1 ELSE 0 END AS v_' . $oneView;
        array_push($args, ...$viewArgs);
    }
    $flags[] = 'CASE WHEN (' . $whoSql . ') THEN 1 ELSE 0 END AS who_hit';
    array_push($args, ...$whoArgs);
    $minaSame = $mina !== '' && $minaSql === $whoSql && $minaArgs === $whoArgs;
    if ($mina !== '' && !$minaSame) {
        $flags[] = 'CASE WHEN (' . $minaSql . ') THEN 1 ELSE 0 END AS mina_hit';
        array_push($args, ...$minaArgs);
    }
    $inner = 'SELECT ' . implode(', ', $flags)
        . flow_reminder_sql('rd0791a4bb8') . $companySql . ' AND (' . $tagSql . ')' . ReminderRepository::liveClause($pdo);
    array_push($args, flow_tenant_param(), $listId, ...$companyArgs, ...$tagArgs);
    $outer = [];
    foreach (array_keys($empty['counts']) as $oneView) {
        $outer[] = 'COALESCE(SUM(CASE WHEN v_' . $oneView . ' = 1 AND who_hit = 1 THEN 1 ELSE 0 END), 0) AS c_' . $oneView;
        $outer[] = 'COALESCE(SUM(CASE WHEN v_' . $oneView . ' = 1 THEN 1 ELSE 0 END), 0) AS w_' . $oneView . '_all';
        if ($mina !== '') {
            $minaCol = $minaSame ? 'who_hit' : 'mina_hit';
            $outer[] = 'COALESCE(SUM(CASE WHEN v_' . $oneView . ' = 1 AND ' . $minaCol . ' = 1 THEN 1 ELSE 0 END), 0) AS w_' . $oneView . '_mina';
        }
    }
    $sql = 'SELECT ' . implode(', ', $outer) . ' FROM (' . $inner . ') flow_tally';
    $GLOBALS['_FLOW_REMINDER_TALLY_LAST_SQL'] = $sql;
    $started = microtime(true);
    $stmt = ReminderRepository::prepareLiteral($pdo, $sql);
    $stmt->execute($args);
    if (function_exists('flow_timing_span')) {
        flow_timing_span('rem_tally', microtime(true) - $started);
    }
    $GLOBALS['_FLOW_REMINDER_TALLY_SQL'] = (int) ($GLOBALS['_FLOW_REMINDER_TALLY_SQL'] ?? 0) + 1;
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $row = is_array($row) ? $row : [];
    $whoByView = [];
    foreach ($empty['counts'] as $name => $_) {
        $empty['counts'][$name] = (int) ($row['c_' . $name] ?? 0);
        $whoByView[$name] = ['all' => (int) ($row['w_' . $name . '_all'] ?? 0)];
        if ($mina !== '') {
            $whoByView[$name][$mina] = (int) ($row['w_' . $name . '_mina'] ?? 0);
        }
    }
    if ($ttl > 0) {
        $bag = flow_reminders_count_cache_bag($scope);
        $bag[$cacheKey] = [
            't' => time(),
            'counts' => $empty['counts'],
            'who_by_view' => $whoByView,
            'spec' => ReminderTallyCache::spec($company, $who, $tag, $today),
        ];
        flow_reminders_count_cache_store($scope, $bag);
    }

    return $fromBundle([
        'counts' => $empty['counts'],
        'who_by_view' => $whoByView,
    ]);
}

/**
 * @param array{mode?:string,tag?:string|null} $tag
 * @return array<string, int>
 */
function flow_reminders_sql_counts(FlowPdoStore $store, string $company, ?string $who, array $tag, ?string $today = null, ?string $now = null): array
{
    return flow_reminders_sql_tally($store, $company, $who, 'today', $tag, $today, $now, false)['counts'];
}

/**
 * Alla och den inloggades Mina. Övriga personer målas inte, så de räknas inte.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return array<string, int>
 */
function flow_reminders_sql_who_counts(FlowPdoStore $store, string $company, string $view, array $tag, ?string $today = null, ?string $now = null): array
{
    return flow_reminders_sql_tally($store, $company, null, $view, $tag, $today, $now, true)['who'];
}

/**
 * Finns id i samma urval som sidan? Primärnyckel, inget listsvep.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 */
function flow_reminders_sql_has_id(FlowPdoStore $store, int $id, string $company, ?string $who, string $view, array $tag, string $today, string $now): bool
{
    if ($id <= 0) {
        return false;
    }
    $pdo = $store->pdo();
    $listId = flow_reminders_sql_list_id($pdo);
    if ($listId <= 0) {
        return false;
    }
    [$where, $args] = flow_reminders_sql_where($pdo, $listId, $company, $who, $view, $tag, $today, $now);
    $stmt = ReminderRepository::prepare($pdo, 'r0640bbffde', $where . ' LIMIT 1');
    $stmt->execute(array_merge([flow_tenant_param(), $id], $args));

    return (int) $stmt->fetchColumn() === 1;
}

/**
 * Sidan utan sök. LIMIT sitter i SQL. Ett öppet kort utanför sidan hämtas
 * för sig och läggs sist, så sidan inte växer till kortets plats.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return array{rows:list<array<string,mixed>>,total:int,offset:int,next:?int,counts:array<string,int>,who:array<string,int>}
 */
function flow_reminders_sql_pack(FlowPdoStore $store, string $company, ?string $who, string $view, array $tag, int $offset, int $limit, int $openId = 0, bool $withWho = true): array
{
    $today = (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $now = flow_now();
    $offset = max(0, $offset);
    $limit = max(FLOW_REMINDER_DONE_PAGE, min($limit, 1000));
    $tally = flow_reminders_sql_tally($store, $company, $who, $view, $tag, $today, $now, $withWho);
    $counts = $tally['counts'];
    $total = (int) ($counts[$view] ?? 0);
    $pageIds = flow_reminders_sql_page_ids($store, $company, $who, $view, $tag, $offset, $limit, $today, $now);
    $end = $offset + count($pageIds);
    $pageCount = count($pageIds);
    if ($openId > 0 && $offset === 0 && !in_array($openId, $pageIds, true)
        && flow_reminders_sql_has_id($store, $openId, $company, $who, $view, $tag, $today, $now)) {
        $pageIds[] = $openId;
    }
    $rows = flow_reminders_sql_rows_for_ids($store, $pageIds);
    if (count($pageIds) > $pageCount && $rows !== []) {
        $rows[count($rows) - 1]['_flow_open_extra'] = true;
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'offset' => $offset,
        'next' => $end < $total ? $end : null,
        'counts' => $counts,
        'who' => $withWho ? $tally['who'] : [],
    ];
}

/**
 * Billig synk: samma stämpel och siffror som listan, utan kort-HTML.
 *
 * @param list<array<string, mixed>> $rows
 * @param array{today?:int,scheduled?:int,all?:int,waiting?:int,done?:int} $counts
 * @return array{ok:bool,stamp:string,total:int,next:?int,counts:array<string,int>}
 */
function flow_reminder_pulse_payload(array $rows, array $counts, ?int $total = null, ?int $next = null): array
{
    return [
        'ok' => true,
        'stamp' => flow_reminder_list_stamp($rows),
        'total' => $total ?? count($rows),
        'next' => $next,
        'counts' => [
            'today' => (int) ($counts['today'] ?? 0),
            'scheduled' => (int) ($counts['scheduled'] ?? 0),
            'all' => (int) ($counts['all'] ?? 0),
            'waiting' => (int) ($counts['waiting'] ?? 0),
            'done' => (int) ($counts['done'] ?? 0),
        ],
    ];
}

/** Siffrorna i flikarna för den vy som redan är öppen. Samma urval som listan. */
function flow_reminder_view_counts(FlowStore $store): array
{
    $company = flow_selected_company();
    $who = flow_reminder_who_filter();
    $all = flow_list_reminders($store, true, $company, null);
    $scoped = flow_filter_reminders_scope($all, $company, $who);
    $search = trim((string) ($_GET['q'] ?? ''));
    $tag = $search !== '' ? ['mode' => 'all', 'tag' => null] : flow_reminder_tag_filter();

    return flow_reminder_counts($scoped, $tag, $search);
}

function flow_reminder_due_with_clock(string $label, ?string $dueAt): string
{
    if ($label === '' || $dueAt === null || trim($dueAt) === '' || !flow_due_has_clock($dueAt)) {
        return $label;
    }
    try {
        $clock = (new DateTimeImmutable($dueAt, new DateTimeZone(date_default_timezone_get())))->format('H:i');
    } catch (Throwable) {
        return $label;
    }
    if (preg_match('/\d{2}:\d{2}$/', $label) === 1) {
        return $label;
    }

    return $label . ' ' . $clock;
}

function flow_reminder_counts(array $rows, string|array|null $tag = null, string $query = ''): array
{
    $query = trim($query);
    if ($query !== '') {
        // Samma sök- och taggfilter som listan. Klara räknas inte som väntande.
        $rows = flow_filter_reminders($rows, 'all', $tag, $query);
    } elseif ($tag !== null) {
        $rows = flow_filter_reminders_by_tag($rows, $tag);
    }
    $today = (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $counts = ['today' => 0, 'scheduled' => 0, 'all' => 0, 'waiting' => 0, 'done' => 0];
    $now = flow_now();
    foreach ($rows as $row) {
        if (flow_reminder_is_trashed($row)) {
            continue;
        }
        $done = !empty($row['completed_at']);
        $due = $row['due_at'] ?? null;
        if ($done) {
            $counts['done']++;
            $counts['all']++;
            continue;
        }
        $counts['all']++;
        if ($due) {
            $counts['scheduled']++;
        }
        if (flow_reminder_in_today($row, $today)) {
            $counts['today']++;
        }
        if (flow_reminder_is_waiting($row, $now)) {
            $counts['waiting']++;
        }
    }
    return $counts;
}

function flow_reminder_open_id(): int
{
    return max(0, (int) ($_GET['open'] ?? 0));
}

/**
 * Ett öppet kort. Listan och räknarna rörs inte.
 *
 * @return array{ok:bool,html:string,id:int}
 */
function flow_reminder_card_payload(FlowStore $store): array
{
    $id = flow_reminder_open_id();
    if (function_exists('flow_csrf_token')) {
        flow_csrf_token();
    }
    if (PHP_SAPI !== 'cli' && function_exists('flow_release_session') && session_status() === PHP_SESSION_ACTIVE) {
        flow_release_session();
    }
    $GLOBALS['_FLOW_PAGE_REQUEST'] = true;
    if (function_exists('flow_ordrar_external_live')) {
        flow_ordrar_external_live(false);
    }
    $row = $id > 0 ? flow_get_reminder($store, $id) : null;
    if (!is_array($row) || flow_reminder_is_trashed($row)) {
        return ['ok' => false, 'html' => '', 'id' => $id];
    }
    if (!empty($row['_flow_list_slim']) || !array_key_exists('note', $row)) {
        $filled = flow_reminders_fill_bodies($store, [$row]);
        $row = is_array($filled[0] ?? null) ? $filled[0] : $row;
    }
    flow_reminder_preload_contacts([$row]);
    flow_reminder_arrived_preload([$row]);
    $html = flow_reminder_row($row, true);

    return ['ok' => $html !== '', 'html' => $html, 'id' => $id];
}

/** Fliken där en direktlänk (?open=) hör hemma: Idag, Väntar, Klara eller Alla. */
function flow_reminder_open_tab(array $row): string
{
    if (!empty($row['completed_at'])) {
        return 'done';
    }
    if (flow_reminder_in_today($row)) {
        return 'today';
    }
    if (flow_reminder_is_waiting($row)) {
        return 'waiting';
    }
    return 'all';
}

/**
 * ?open= som personen eller fliken gömmer visas ändå.
 * co i adressen vinner över påminnelsens kontor. Utan co byts kontoret så raden syns.
 */
function flow_reminders_apply_open(FlowStore $store): void
{
    $openId = flow_reminder_open_id();
    if ($openId <= 0) {
        return;
    }
    $row = flow_get_reminder($store, $openId);
    if (!is_array($row) || flow_reminder_is_trashed($row)) {
        return;
    }
    $company = flow_selected_company();
    $rowCompany = flow_reminder_company($row);
    $urlCo = flow_normalize_company($_GET['co'] ?? null);
    // co i adressen vinner över påminnelsens kontor och sessionen.
    if ($urlCo !== null && $urlCo !== $rowCompany) {
        return;
    }
    $who = flow_reminder_who_filter();
    $search = trim((string) ($_GET['q'] ?? ''));
    $scope = flow_reminder_list_scope(flow_reminder_view(), flow_reminder_tag_filter(), $search);
    $shown = $rowCompany === $company
        && flow_reminder_matches_who($row, $who)
        && flow_filter_reminders([$row], (string) $scope['view'], $scope['tag'], $search) !== [];
    if ($shown) {
        return;
    }
    $_GET['co'] = $rowCompany;
    $_GET['who'] = 'all';
    $_GET['ws'] = (string) time();
    $_GET['v'] = flow_reminder_open_tab($row);
    unset($GLOBALS['_FLOW_WHO_SRC']);
    if (flow_filter_reminders([$row], (string) $_GET['v'], flow_reminder_tag_filter(), '') === []) {
        $_GET['tag'] = 'all';
    }
    if ($search !== '' && flow_filter_reminders([$row], 'all', ['mode' => 'all', 'tag' => null], $search) === []) {
        unset($_GET['q']);
    }
}
