<?php

declare(strict_types=1);

/**
 * Synkstämplar och SQL-hjälpare för listor och sidor.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Stamp for soft-sync: changes when visible set or any row payload changes.
 *
 * @param list<array<string, mixed>> $rows
 */
function flow_reminder_list_stamp(array $rows): string
{
    $parts = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $parts[] = $id . ':' . (string) ($row['updated_at'] ?? '') . ':' . (string) ($row['completed_at'] ?? '')
            . ':' . (string) ($row['due_at'] ?? '') . ':' . (string) ($row['flagged'] ?? '')
            . ':' . md5((string) json_encode($row['tags'] ?? [], JSON_UNESCAPED_UNICODE));
    }
    return hash('sha256', implode('|', $parts));
}

/** Klientens liststämpel mot raderna. Tom eller annan längd räknas som skillnad. */
function flow_reminder_sync_stamp_matches(string $clientStamp, array $rows): bool
{
    $clientStamp = trim($clientStamp);
    if ($clientStamp === '') {
        return false;
    }
    $serverStamp = flow_reminder_list_stamp($rows);
    if (strlen($clientStamp) !== strlen($serverStamp)) {
        return false;
    }

    return hash_equals($serverStamp, $clientStamp);
}

/** Stämpel för ett kort. Byggs av fälten, inte av HTML, så sync kan hoppa över oförändrade rader. */
function flow_reminder_row_stamp(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $part = $id . ':' . (string) ($row['updated_at'] ?? '') . ':' . (string) ($row['completed_at'] ?? '')
        . ':' . (string) ($row['due_at'] ?? '') . ':' . (string) ($row['flagged'] ?? '')
        . ':' . md5((string) json_encode($row['tags'] ?? [], JSON_UNESCAPED_UNICODE));

    return substr(hash('sha256', $part), 0, 16);
}

/**
 * Klientens kortstämplar från rst=id.stamp,id.stamp. Bara id och 16 hex.
 *
 * @return array<int, string>
 */
function flow_reminder_client_row_stamps(?string $raw = null): array
{
    $raw = $raw ?? (string) ($_GET['rst'] ?? '');
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 20000) {
        return [];
    }
    $out = [];
    foreach (explode(',', $raw) as $piece) {
        $piece = trim($piece);
        if (preg_match('/\A(\d{1,12})\.([0-9a-f]{16})\z/', $piece, $m) !== 1) {
            continue;
        }
        $out[(int) $m[1]] = $m[2];
    }

    return $out;
}

/**
 * Soft-sync payload for the current reminders view (no full page).
 *
 * @param list<array<string, mixed>> $visible
 * @param array{today?:int,scheduled?:int,all?:int,waiting?:int,done?:int} $counts
 * @return array{ok:bool,stamp:string,counts:array,items:list<array{id:int,stamp:string,html:string}>}
 */
function flow_reminder_sync_payload(array $visible, array $counts, ?int $total = null, ?int $next = null): array
{
    flow_reminder_arrived_preload($visible);
    $client = flow_reminder_client_row_stamps();
    $items = [];
    $drawn = 0;
    foreach ($visible as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $stamp = flow_reminder_row_stamp($row);
        $item = [
            'id' => $id,
            'stamp' => $stamp,
        ];
        $known = $client[$id] ?? '';
        $same = $known !== '' && hash_equals($known, $stamp);
        // Oförändrat kort ritas inte om. Nya och ändrade ritas, högst en sida.
        if (!$same && $drawn < FLOW_REMINDER_DONE_PAGE) {
            $item['html'] = flow_reminder_row($row, false);
            $drawn++;
        }
        $items[] = $item;
    }

    return [
        'ok' => true,
        'stamp' => flow_reminder_list_stamp($visible),
        'total' => $total ?? count($items),
        'next' => $next,
        'counts' => [
            'today' => (int) ($counts['today'] ?? 0),
            'scheduled' => (int) ($counts['scheduled'] ?? 0),
            'all' => (int) ($counts['all'] ?? 0),
            'waiting' => (int) ($counts['waiting'] ?? 0),
            'done' => (int) ($counts['done'] ?? 0),
        ],
        'items' => $items,
    ];
}

/**
 * Bolagsvillkor som listan redan använder. Tomt bolag räknas som Huvudkontor.
 *
 * @return array{0:string,1:list<string>}
 */
function flow_reminder_company_sql(string $company): array
{
    $company = flow_normalize_company($company) ?? flow_company_first();
    if ($company === flow_company_first()) {
        return ["(company = ? OR company IS NULL OR company = '')", [$company]];
    }

    return ['company = ?', [$company]];
}

/**
 * Vypredikatet är samma som flow_filter_reminders utan sök.
 *
 * @return array{0:string,1:list<string>}
 */
function flow_reminder_view_sql(string $view, string $today, string $now): array
{
    $open = "(completed_at IS NULL OR completed_at = '')";
    $due = "(due_at IS NOT NULL AND due_at != '')";

    return match ($view) {
        // due_at <= nu räcker: ett senare datum är också senare än nu. substr() kan inte använda index.
        'today' => [$open . ' AND ' . $due . ' AND due_at <= ?', [$now]],
        'scheduled' => [$open . ' AND ' . $due, []],
        'waiting', 'flagged' => [$open . ' AND ' . $due . ' AND due_at > ?', [$now]],
        'done' => ['NOT ' . $open, []],
        default => ['1', []],
    };
}

/**
 * @param array{mode?:string,tag?:string|null} $tag
 * @return array{0:string,1:list<string>}
 */
function flow_reminder_tag_sql(PDO $pdo, array $tag): array
{
    $mode = flow_reminder_tag_mode($tag);
    if ($mode['mode'] === 'all') {
        return ['1', []];
    }
    if ($mode['mode'] === 'none') {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $emptyJson = $driver === 'mysql'
            ? "(JSON_VALID(tags) AND JSON_LENGTH(tags) = 0)"
            : "(json_valid(tags) AND NOT EXISTS (SELECT 1 FROM json_each(tags)))";

        return ['(tags IS NULL OR TRIM(tags) = \'\' OR tags = \'[]\' OR ' . $emptyJson . ')', []];
    }
    $want = (string) ($mode['tag'] ?? '');
    if ($want === '') {
        return ['1', []];
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $sql = "JSON_SEARCH(LOWER(IF(JSON_VALID(tags), tags, '[]')), 'one', LOWER(?), NULL, '$') IS NOT NULL";
    } else {
        $sql = "EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(tags) THEN tags ELSE '[]' END) WHERE lower(value) = lower(?))";
    }

    return [$sql, [$want]];
}

/** Samma ordning som flow_filter_reminders efter listans grundordning. */
function flow_reminder_page_order_sql(string $view): string
{
    $open = "(completed_at IS NULL OR completed_at = '')";
    $base = 'CASE WHEN completed_at IS NULL THEN 0 ELSE 1 END,
            CASE WHEN due_at IS NULL THEN 1 ELSE 0 END,
            due_at ASC,
            created_at DESC';
    if ($view === 'done') {
        return 'completed_at DESC, id DESC';
    }
    if ($view === 'today' || $view === 'scheduled' || $view === 'waiting' || $view === 'flagged') {
        // WHERE har redan tagit bort klara rader och rader utan due_at.
        // CASE i ORDER BY tvingar filsortering även när reminders_tally
        // eller reminders_list_open kan leverera due_at-ordningen.
        return 'due_at ASC, created_at DESC';
    }
    if ($view === 'all') {
        return 'CASE WHEN ' . $open . ' THEN 0 ELSE 1 END,
            CASE WHEN ' . $open . ' THEN CASE WHEN due_at IS NULL THEN 1 ELSE 0 END ELSE 0 END,
            CASE WHEN ' . $open . ' THEN due_at ELSE NULL END ASC,
            CASE WHEN ' . $open . ' THEN created_at ELSE NULL END DESC,
            CASE WHEN ' . $open . ' THEN NULL ELSE completed_at END DESC,
            CASE WHEN ' . $open . ' THEN 0 ELSE id END DESC';
    }

    return $base;
}

/**
 * WHERE för bolag, vy, person och tagg. Sök ingår inte: den läser kontaktens namn.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return array{0:string,1:list<string>}
 */
function flow_reminders_sql_where(PDO $pdo, int $listId, string $company, ?string $who, string $view, array $tag, string $today, string $now): array
{
    [$companySql, $companyArgs] = flow_reminder_company_sql($company);
    [$viewSql, $viewArgs] = flow_reminder_view_sql($view, $today, $now);
    [$tagSql, $tagArgs] = flow_reminder_tag_sql($pdo, $tag);
    $sql = 'list_id = ? AND id > 0 AND ' . $companySql . ' AND (' . $viewSql . ') AND (' . $tagSql . ')';
    $args = array_merge([$listId], $companyArgs, $viewArgs, $tagArgs);
    if ($who !== null && $who !== '') {
        [$whoSql, $whoArgs] = flow_reminder_assignee_sql($pdo, $who, $company);
        $sql .= ' AND (' . $whoSql . ')';
        array_push($args, ...$whoArgs);
    }
    $sql .= ReminderRepository::liveClause($pdo);

    return [$sql, $args];
}

function flow_reminders_sql_list_id(PDO $pdo): int
{
    $cache = flow_pdo_cache('reminder_list_id');
    $tenant = flow_tenant_param(); // listan är per kund (fas 4)
    $known = $cache[$pdo] ?? [];
    if (isset($known[$tenant])) {
        return (int) $known[$tenant];
    }
    $id = ReminderRepository::query($pdo, 'r757afa825b')->fetchColumn();
    $id = (int) $id;
    if ($id > 0) {
        $known[$tenant] = $id;
        $cache[$pdo] = $known;
    }

    return $id;
}

/**
 * Alla träffande id i samma ordning som PHP-filtret. Används av testet och
 * när ett öppet kort ligger längre ner än första sidan.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return list<int>
 */
function flow_reminders_sql_ids(FlowPdoStore $store, string $company, ?string $who, string $view, array $tag, ?string $today = null, ?string $now = null): array
{
    $pdo = $store->pdo();
    $listId = flow_reminders_sql_list_id($pdo);
    if ($listId <= 0) {
        return [];
    }
    $today ??= (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $now ??= flow_now();
    [$where, $args] = flow_reminders_sql_where($pdo, $listId, $company, $who, $view, $tag, $today, $now);
    $order = flow_reminder_page_order_sql($view);
    $stmt = ReminderRepository::prepare($pdo, 'r1bcd9dab43', $where . ' ORDER BY ' . $order);
    $stmt->execute(array_merge([flow_tenant_param()], $args));
    $ids = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = (int) (is_array($row) ? ($row['id'] ?? 0) : 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    return $ids;
}

/**
 * Öppna rader för vyn Alla, samma ordning som listan. null när sidan också
 * behöver klara rader: då får den vanliga frågan ta vid.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return list<int>|null
 */
function flow_reminders_sql_open_page_ids(FlowPdoStore $store, string $company, ?string $who, array $tag, int $offset, int $limit, ?string $today = null, ?string $now = null): ?array
{
    if ($limit <= 0) {
        return null;
    }
    $pdo = $store->pdo();
    $listId = flow_reminders_sql_list_id($pdo);
    if ($listId <= 0) {
        return null;
    }
    $today ??= (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $now ??= flow_now();
    [$where, $args] = flow_reminders_sql_where($pdo, $listId, $company, $who, 'all', $tag, $today, $now);
    $where .= " AND (completed_at IS NULL OR completed_at = '')";
    $order = 'CASE WHEN due_at IS NULL THEN 1 ELSE 0 END, due_at ASC, created_at DESC';
    $sql = flow_reminder_sql('r1bcd9dab43') . $where . ' ORDER BY ' . $order
        . flow_sql_limit_clause($limit, max(0, $offset));
    $stmt = ReminderRepository::prepareLiteral($pdo, $sql);
    $stmt->execute(array_merge([flow_tenant_param()], $args));
    $ids = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = (int) (is_array($row) ? ($row['id'] ?? 0) : 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    if (count($ids) < $limit) {
        return null;
    }

    return $ids;
}

/**
 * Första sidan (eller Visa fler) med LIMIT. Samma id och ordning som
 * array_slice av flow_reminders_sql_ids.
 *
 * @param array{mode?:string,tag?:string|null} $tag
 * @return list<int>
 */
function flow_reminders_sql_page_ids(FlowPdoStore $store, string $company, ?string $who, string $view, array $tag, int $offset, int $limit, ?string $today = null, ?string $now = null): array
{
    if ($limit <= 0) {
        return [];
    }
    if ($view === 'all') {
        $openPage = flow_reminders_sql_open_page_ids($store, $company, $who, $tag, $offset, $limit, $today, $now);
        if ($openPage !== null) {
            return $openPage;
        }
    }
    $pdo = $store->pdo();
    $listId = flow_reminders_sql_list_id($pdo);
    if ($listId <= 0) {
        return [];
    }
    $today ??= (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $now ??= flow_now();
    [$where, $args] = flow_reminders_sql_where($pdo, $listId, $company, $who, $view, $tag, $today, $now);
    $order = flow_reminder_page_order_sql($view);
    $sql = flow_reminder_sql('r1bcd9dab43') . $where . ' ORDER BY ' . $order
        . flow_sql_limit_clause($limit, max(0, $offset));
    $stmt = ReminderRepository::prepareLiteral($pdo, $sql);
    $stmt->execute(array_merge([flow_tenant_param()], $args));
    $ids = [];
    foreach ($stmt->fetchAll() as $row) {
        $id = (int) (is_array($row) ? ($row['id'] ?? 0) : 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    return $ids;
}

/**
 * @param list<int> $ids
 * @return list<array<string, mixed>>
 */
function flow_reminders_sql_rows_for_ids(FlowPdoStore $store, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $found = $store->reminderRowsByIds($ids);
    $out = [];
    foreach ($ids as $id) {
        $row = $found[$id] ?? null;
        if (!is_array($row)) {
            continue;
        }
        unset($row['note']);
        $row['_flow_list_slim'] = true;
        $out[] = $row;
    }

    return $out;
}
