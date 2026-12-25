<?php

declare(strict_types=1);

/**
 * Räknecache och Mina-diagnostik.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_reminders_count_cache_ttl(): int
{
    if (isset($GLOBALS['_FLOW_REMINDER_COUNT_TTL'])) {
        return max(0, (int) $GLOBALS['_FLOW_REMINDER_COUNT_TTL']);
    }

    return FLOW_REMINDER_COUNT_TTL;
}

function flow_reminders_count_cache_dir(): string
{
    return rtrim(sys_get_temp_dir(), '/') . '/flow-reminder-counts';
}

function flow_reminders_count_cache_scope(PDO $pdo): string
{
    $cache = flow_pdo_cache('reminder_count_scope');
    $tenant = ':t' . flow_tenant_param(); // räknarna är per kund (fas 4)
    if (isset($cache[$pdo]) && is_string($cache[$pdo])) {
        return $cache[$pdo] . $tenant;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $scope = $driver;
    try {
        $scope .= ':' . ReminderRepository::databaseScopeName($pdo);
    } catch (Throwable) {
        $scope .= ':' . spl_object_id($pdo); // reservnamn, inte cachenyckel
    }
    $cache[$pdo] = $scope;

    return $scope . $tenant;
}

function flow_reminders_count_cache_file(string $scope): string
{
    return flow_reminders_count_cache_dir() . '/' . hash('sha256', $scope) . '.json';
}

/** @return array<string, array{t:int,counts:array<string,int>,who:array<string,int>}> */
function flow_reminders_count_cache_bag(string $scope): array
{
    if (isset($GLOBALS['_FLOW_REMINDER_COUNT_LOADED'][$scope])) {
        $mem = $GLOBALS['_FLOW_REMINDER_COUNT_MEM'][$scope] ?? [];

        return is_array($mem) ? $mem : [];
    }
    if (!isset($GLOBALS['_FLOW_REMINDER_COUNT_LOADED']) || !is_array($GLOBALS['_FLOW_REMINDER_COUNT_LOADED'])) {
        $GLOBALS['_FLOW_REMINDER_COUNT_LOADED'] = [];
    }
    $GLOBALS['_FLOW_REMINDER_COUNT_LOADED'][$scope] = true;
    $bag = [];
    $file = flow_reminders_count_cache_file($scope);
    $raw = is_file($file) ? @file_get_contents($file) : false;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($data)) {
        foreach ($data as $key => $row) {
            if (!is_string($key) || !is_array($row) || !is_array($row['counts'] ?? null)) {
                continue;
            }
            $bag[$key] = $row;
        }
    }
    if (!isset($GLOBALS['_FLOW_REMINDER_COUNT_MEM']) || !is_array($GLOBALS['_FLOW_REMINDER_COUNT_MEM'])) {
        $GLOBALS['_FLOW_REMINDER_COUNT_MEM'] = [];
    }
    $GLOBALS['_FLOW_REMINDER_COUNT_MEM'][$scope] = $bag;

    return $bag;
}

/** @param array<string, array{t:int,counts:array<string,int>,who:array<string,int>}> $bag */
function flow_reminders_count_cache_store(string $scope, array $bag): void
{
    if (!isset($GLOBALS['_FLOW_REMINDER_COUNT_MEM']) || !is_array($GLOBALS['_FLOW_REMINDER_COUNT_MEM'])) {
        $GLOBALS['_FLOW_REMINDER_COUNT_MEM'] = [];
    }
    $GLOBALS['_FLOW_REMINDER_COUNT_MEM'][$scope] = $bag;
    if (!isset($GLOBALS['_FLOW_REMINDER_COUNT_LOADED']) || !is_array($GLOBALS['_FLOW_REMINDER_COUNT_LOADED'])) {
        $GLOBALS['_FLOW_REMINDER_COUNT_LOADED'] = [];
    }
    $GLOBALS['_FLOW_REMINDER_COUNT_LOADED'][$scope] = true;
    $dir = flow_reminders_count_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return;
    }
    ReminderTallyCache::writeFile(flow_reminders_count_cache_file($scope), (string) json_encode($bag, JSON_UNESCAPED_UNICODE));
}

/** Tömmer räknarcachen. Anropas när en påminnelse skrivs. */
function flow_reminders_count_cache_forget(?PDO $pdo = null): void
{
    if ($pdo instanceof PDO) {
        ReminderTallyCache::queueRefresh($pdo, flow_reminders_count_cache_scope($pdo));
    }
    $GLOBALS['_FLOW_REMINDER_COUNT_MEM'] = [];
    $GLOBALS['_FLOW_REMINDER_COUNT_LOADED'] = [];
    if ($pdo instanceof PDO) {
        $file = flow_reminders_count_cache_file(flow_reminders_count_cache_scope($pdo));
        if (is_file($file)) {
            @unlink($file);
        }

        return;
    }
    $dir = flow_reminders_count_cache_dir();
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        if (is_string($file) && is_file($file)) {
            @unlink($file);
        }
    }
}

/** Namnet på den inloggades Mina-knapp, eller tomt. */
function flow_reminders_sql_mina_name(string $company): string
{
    $company = flow_normalize_company($company) ?? flow_company_first();
    $names = flow_reminder_who_options($company, []);
    // Samma person som Egna i Inkorg: inloggningen, annars sessionens kodperson.
    $me = trim((string) (flow_reminder_mina_person()['name'] ?? ''));
    if ($me === '') {
        $fallback = flow_reminder_who_me_name($company);
        $me = $fallback !== null ? trim($fallback) : '';
    }
    foreach ($names as $name) {
        if ($me !== '' && strcasecmp($name, $me) === 0) {
            return $name;
        }
    }
    if ($me === '') {
        return '';
    }
    $record = flow_reminder_person_record($me, $company);
    if (!is_array($record)) {
        $record = flow_reminder_person_record($me, null);
    }
    if (is_array($record)) {
        $canon = trim((string) ($record['name'] ?? ''));
        if ($canon !== '') {
            return $canon;
        }
    }

    return $me;
}

/**
 * diag.mina. Identitet, Mina-namn och träffar per fält. Ingen e-post, inget påminnelseinnehåll
 * och högst nio tecken av en kampanjkod.
 *
 * @param array<string, mixed> $input person eller email simulerar inloggningen
 * @return array<string, mixed>
 */
function flow_diag_mina(array $input = []): array
{
    $prevForce = $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] ?? null;
    $prevIdent = $GLOBALS['_FLOW_LOGIN_IDENTITY'] ?? null;
    if (($input['person'] ?? '') !== '' || ($input['person_id'] ?? '') !== '' || ($input['email'] ?? '') !== '') {
        if (function_exists('flow_login_identity_simulate')) {
            flow_login_identity_simulate($input);
        }
    }
    try {
        return flow_diag_mina_body();
    } finally {
        if ($prevForce === null) {
            unset($GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE']);
        } else {
            $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] = $prevForce;
        }
        if ($prevIdent === null) {
            unset($GLOBALS['_FLOW_LOGIN_IDENTITY']);
        } else {
            $GLOBALS['_FLOW_LOGIN_IDENTITY'] = $prevIdent;
        }
    }
}

/** @return array<string, mixed> */
function flow_diag_mina_body(): array
{
    $identity = function_exists('flow_login_identity')
        ? flow_login_identity(true, false)
        : ['certain' => false, 'person' => null, 'reason' => 'none'];
    $person = is_array($identity['person'] ?? null) ? $identity['person'] : null;
    $who = function_exists('flow_who_me_name') ? trim(flow_who_me_name()) : '';
    $mina = [];
    foreach (flow_company_ids() as $company) {
        $mina[$company] = flow_reminders_sql_mina_name($company);
    }
    $needles = [];
    $add = static function (string $value) use (&$needles): void {
        $value = trim($value);
        if ($value === '' || count($needles) >= 8) {
            return;
        }
        foreach ($needles as $have) {
            if (strcasecmp($have, $value) === 0) {
                return;
            }
        }
        $needles[] = $value;
    };
    if (is_array($person)) {
        $add((string) ($person['id'] ?? ''));
        $add((string) ($person['name'] ?? ''));
        flow_diag_mina_add_configured($person, $add);
    }
    $add($who);
    foreach ($mina as $name) {
        $add($name);
    }
    $hits = [];
    $pdo = null;
    if (function_exists('flow_store')) {
        try {
            $store = flow_store();
            if (is_object($store) && method_exists($store, 'pdo')) {
                $got = $store->pdo();
                $pdo = $got instanceof PDO ? $got : null;
            }
        } catch (Throwable) {
            $pdo = null;
        }
    }
    if (!$pdo instanceof PDO && function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
    }
    $aliases = is_array($person) && function_exists('flow_person_aliases') ? flow_person_aliases($person) : [];
    foreach (flow_company_ids() as $company) {
        $hits[$company] = [];
        foreach ($needles as $needle) {
            $hits[$company][$needle] = $pdo instanceof PDO
                ? flow_diag_mina_hit($pdo, $company, $needle)
                : ['person' => 0, 'assignee' => 0, 'assignees' => 0, 'ms' => 0, 'error' => 'Ingen SQL-databas.'];
        }
    }
    $stored = [];
    $page = [];
    foreach (flow_company_ids() as $company) {
        $page[$company] = $pdo instanceof PDO
            ? flow_diag_mina_page_count($pdo, $company, (string) ($mina[$company] ?? ''))
            : 0;
        $stored[$company] = $pdo instanceof PDO
            ? flow_diag_mina_stored($pdo, $company, $aliases)
            : [];
    }

    return [
        'ok' => true,
        'identity' => [
            'certain' => !empty($identity['certain']),
            'reason' => (string) ($identity['reason'] ?? 'none'),
            'person_id' => is_array($person) ? trim((string) ($person['id'] ?? '')) : '',
            'name' => is_array($person) ? trim((string) ($person['name'] ?? '')) : '',
        ],
        'who_me_name' => $who,
        'mina_name' => $mina,
        'aliases' => array_values(array_filter($aliases, static fn (string $alias): bool => !str_contains($alias, '@'))),
        'page_mina' => $page,
        'stored' => $stored,
        'hits' => $hits,
    ];
}

/**
 * Samma villkor som chippet Mina. Inget påminnelseinnehåll.
 */
function flow_diag_mina_page_count(PDO $pdo, string $company, string $mina): int
{
    $mina = trim($mina);
    if ($mina === '' || !function_exists('flow_reminder_assignee_sql') || !function_exists('flow_reminder_company_sql')) {
        return 0;
    }
    try {
        [$whoSql, $whoArgs] = flow_reminder_assignee_sql($pdo, $mina, $company);
        [$companySql, $companyArgs] = flow_reminder_company_sql($company);
        $stmt = ReminderRepository::prepare($pdo, 'r754d633896', $companySql . ' AND (' . $whoSql . ')');
        $stmt->execute(array_merge([flow_tenant_param()], $companyArgs, $whoArgs));

        return (int) $stmt->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Värden i person, assignee och assignees som delar alias med den inloggade.
 * En e-postadress visas som «email», inte som adressen.
 *
 * @param list<string> $aliases
 * @return list<array{field:string,value:string,n:int}>
 */
function flow_diag_mina_stored(PDO $pdo, string $company, array $aliases): array
{
    $tokens = [];
    foreach ($aliases as $alias) {
        $alias = trim((string) $alias);
        if ($alias === '' || str_contains($alias, '@') || mb_strlen($alias) < 3) {
            continue;
        }
        $tokens[mb_strtolower($alias)] = true;
    }
    if ($tokens === []) {
        return [];
    }
    $companies = flow_company_match_ids($company);
    $marks = implode(',', array_fill(0, count($companies), '?'));
    $out = [];
    $push = static function (string $field, string $value, int $n) use (&$out, $tokens): void {
        if (count($out) >= 12 || $value === '' || $n <= 0) {
            return;
        }
        $shown = str_contains($value, '@') ? 'email' : mb_substr($value, 0, 80);
        $fold = mb_strtolower($value);
        $hit = false;
        foreach (array_keys($tokens) as $token) {
            if ($fold === $token || str_contains($fold, $token)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return;
        }
        foreach ($out as $have) {
            if ($have['field'] === $field && strcasecmp($have['value'], $shown) === 0) {
                return;
            }
        }
        $out[] = ['field' => $field, 'value' => $shown, 'n' => $n];
    };
    try {
        foreach (['person', 'assignee'] as $field) {
            $stmt = ReminderRepository::prepareLiteral(
                $pdo,
                'SELECT ' . $field . flow_reminder_sql('r1b56d46dcc') . $marks . ') AND TRIM(IFNULL(' . $field . ", '')) <> '' GROUP BY " . $field . ' ORDER BY n DESC LIMIT 40'
            );
            $stmt->execute(array_merge([flow_tenant_param()], $companies));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $push($field, trim((string) ($row['v'] ?? '')), (int) ($row['n'] ?? 0));
            }
        }
        $stmt = ReminderRepository::prepare(
            $pdo,
            'rad18ed06ca',
            $marks . ") AND TRIM(IFNULL(assignees, '')) <> '' GROUP BY assignees ORDER BY n DESC LIMIT 40"
        );
        $stmt->execute(array_merge([flow_tenant_param()], $companies));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $raw = trim((string) ($row['v'] ?? ''));
            $decoded = json_decode($raw, true);
            $parts = is_array($decoded) ? $decoded : preg_split('/\s*,\s*/', $raw);
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $part) {
                if (is_string($part)) {
                    $push('assignees', trim($part), (int) ($row['n'] ?? 0));
                }
            }
        }
    } catch (Throwable) {
        return $out;
    }

    return $out;
}

/** @param array<string, mixed> $row @param callable(string): void $add */
function flow_diag_mina_add_configured(array $row, callable $add): void
{
    foreach (['alias', 'aliases'] as $field) {
        $value = $row[$field] ?? null;
        $parts = is_array($value) ? $value : preg_split('/\s*,\s*/', (string) $value);
        if (!is_array($parts)) {
            continue;
        }
        foreach ($parts as $part) {
            $add((string) $part);
        }
    }
}

/** @return array{person:int, assignee:int, assignees:int, ms:int, error:string} */
function flow_diag_mina_hit(PDO $pdo, string $company, string $needle): array
{
    $t0 = microtime(true);
    $companies = flow_company_match_ids($company);
    $marks = implode(',', array_fill(0, count($companies), '?'));
    $fail = static function (string $error) use ($t0): array {
        return [
            'person' => 0,
            'assignee' => 0,
            'assignees' => 0,
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'error' => mb_substr($error, 0, 180),
        ];
    };
    try {
        $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if ($mysql) {
            $person = "LOWER(IFNULL(person, '')) = LOWER(?)";
            $assignee = "INSTR(LOWER(CONCAT(',', REPLACE(IFNULL(assignee, ''), ', ', ','), ',')), CONCAT(',', LOWER(?), ',')) > 0";
            $assignees = "INSTR(LOWER(IFNULL(assignees, '')), LOWER(?)) > 0";
        } else {
            $person = "lower(IFNULL(person, '')) = lower(?)";
            $assignee = "instr(lower(',' || replace(IFNULL(assignee, ''), ', ', ',') || ','), ',' || lower(?) || ',') > 0";
            $assignees = "instr(lower(IFNULL(assignees, '')), lower(?)) > 0";
        }
        $stmt = ReminderRepository::prepareLiteral(
            $pdo,
            'SELECT
                SUM(CASE WHEN ' . $person . ' THEN 1 ELSE 0 END) AS person,
                SUM(CASE WHEN ' . $assignee . ' THEN 1 ELSE 0 END) AS assignee,
                SUM(CASE WHEN ' . $assignees . flow_reminder_sql('r2b5b860309') . $marks . ')'
        );
        $stmt->execute(array_merge([$needle, $needle, '"' . $needle . '"', flow_tenant_param()], $companies));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $row = is_array($row) ? $row : [];

        return [
            'person' => (int) ($row['person'] ?? 0),
            'assignee' => (int) ($row['assignee'] ?? 0),
            'assignees' => (int) ($row['assignees'] ?? 0),
            'ms' => (int) round((microtime(true) - $t0) * 1000),
            'error' => '',
        ];
    } catch (Throwable $e) {
        $message = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';

        return $fail(trim($message));
    }
}
