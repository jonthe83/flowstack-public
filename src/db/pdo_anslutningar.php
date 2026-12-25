<?php

declare(strict_types=1);

/**
 * Anslutningsgränser, bakgrundsbudget, anslutningsstatistik och systemhälsa.
 *
 * Flyttat oförändrat ur src/db.php (filuppdelning, KOM-124). Laddas av fasaden src/db.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_pdo_busy_message(): string
{
    return 'Databasen är upptagen. Försök igen om en stund.';
}

/** SQLSTATE 2002: värden tar inte emot fler anslutningar. Försök inte en till. */
function flow_pdo_is_connect_refused(Throwable $e): bool
{
    $msg = $e->getMessage();

    return str_contains($msg, '2002') || str_contains($msg, '[2002]');
}

/** Timeout, inte connection refused. GET får ett extra försök med samma 1 s-tak. */
function flow_pdo_is_connect_timeout(Throwable $e): bool
{
    $msg = strtolower($e->getMessage());
    if (str_contains($msg, 'refused')) {
        return false;
    }

    return str_contains($msg, 'timed out') || str_contains($msg, 'timeout');
}

function flow_pdo_get_may_retry_connect(): bool
{
    if (!empty($GLOBALS['_FLOW_PDO_CONNECT_RETRIED']) || !empty($GLOBALS['_FLOW_TICK'])) {
        return false;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    return $method === 'GET' || $method === 'HEAD';
}

function flow_pdo_is_max_user_connections(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $info = $e->errorInfo ?? null;
    if (is_array($info) && (int) ($info[1] ?? 0) === 1203) {
        return true;
    }
    if ((int) $e->getCode() === 1203) {
        return true;
    }
    $msg = $e->getMessage();

    return str_contains($msg, 'max_user_connections') || str_contains($msg, '[1203]');
}

function flow_pdo_open_count(): int
{
    return (int) ($GLOBALS['_FLOW_PDO_OPENS'] ?? 0);
}

function flow_pdo_live_count(): int
{
    $n = 0;
    foreach ($GLOBALS['_FLOW_PDO_POOL'] ?? [] as $pdo) {
        if ($pdo instanceof PDO) {
            $n++;
        }
    }

    return $n;
}

/**
 * Taket är @@max_user_connections när det är läst (25 på den delade värden).
 * 10 är bara reserv innan första lyckade läsningen. Värdet cachas i
 * data/.db-slots/conn-sample.json och gäller tills nästa läsning.
 */
function flow_pdo_host_limit(): int
{
    $override = (int) ($GLOBALS['_FLOW_PDO_HOST_LIMIT'] ?? 0);
    if ($override > 0) {
        return $override;
    }
    $live = (int) ($GLOBALS['_FLOW_PDO_HOST_LIMIT_LIVE'] ?? 0);
    if ($live > 0) {
        return $live;
    }
    $cached = flow_pdo_cached_limit();

    return $cached > 0 ? $cached : 10;
}

/** Bakgrund, poll och tick får använda taket minus 3. Resten är till klick. */
function flow_pdo_bg_budget(): int
{
    return max(1, flow_pdo_host_limit() - 3);
}

/**
 * Förhämtning, påminnelse-poll, oläst-räknare, tick och cron.
 * Kalendervågen och klick räknas inte: användaren väntar på dem.
 */
function flow_pdo_is_background(): bool
{
    if (!empty($GLOBALS['_FLOW_PDO_FORCE_INTERACTIVE'])) {
        return false;
    }
    if (array_key_exists('_FLOW_PDO_BACKGROUND', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_PDO_BACKGROUND'];
    }
    if (!empty($GLOBALS['_FLOW_TICK'])) {
        return true;
    }
    if (PHP_SAPI !== 'cli' && function_exists('flow_request_is_prefetch') && flow_request_is_prefetch()) {
        return true;
    }
    $intent = strtolower(trim((string) ($_GET['intent'] ?? '')));
    if ($intent === 'sync') {
        return true;
    }
    $part = strtolower(trim((string) ($_GET['ix_part'] ?? '')));
    if ($part === 'counts') {
        return true;
    }
    if ($part === 'all' && trim((string) ($_SERVER['HTTP_X_FLOW_INTERACTIVE'] ?? '')) === '') {
        return true;
    }
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('#/(?:tick|sms-cron|sms-tick)\\.php$#', $script) === 1) {
        return true;
    }

    return false;
}

function flow_pdo_bg_guard(): void
{
    if (!flow_pdo_is_background() || !empty($GLOBALS['_FLOW_PDO_BG_HELD'])) {
        return;
    }
    $own = flow_pdo_own_sample_read();
    if ($own !== null && $own >= flow_pdo_bg_budget()) {
        flow_pdo_bg_deny('own');
    }
    $fh = flow_pdo_bg_lock_once();
    if ($fh === null) {
        flow_pdo_bg_deny('semafor');
    }
    $GLOBALS['_FLOW_PDO_BG_LOCK'] = $fh;
    $GLOBALS['_FLOW_PDO_BG_HELD'] = true;
}

/** @return resource|null */
function flow_pdo_bg_lock_once()
{
    $max = flow_pdo_bg_budget();
    $dir = flow_db_slot_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    for ($i = 0; $i < $max; $i++) {
        $fh = @fopen($dir . '/bg-' . $i . '.lock', 'c');
        if ($fh === false) {
            continue;
        }
        if (flock($fh, LOCK_EX | LOCK_NB)) {
            return $fh;
        }
        fclose($fh);
    }

    return null;
}

function flow_pdo_bg_unlock(): void
{
    $fh = $GLOBALS['_FLOW_PDO_BG_LOCK'] ?? null;
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    unset($GLOBALS['_FLOW_PDO_BG_LOCK'], $GLOBALS['_FLOW_PDO_BG_HELD']);
}

function flow_pdo_bg_deny(string $why): never
{
    unset($why);
    flow_pdo_bg_note_deny();
    flow_pdo_busy_fail(new RuntimeException('semafor'));
}

function flow_pdo_bg_denied_path(): string
{
    return flow_db_slot_dir() . '/bg-denied.json';
}

function flow_pdo_bg_note_deny(): void
{
    $now = time();
    $stamps = flow_pdo_bg_denied_stamps($now);
    $stamps[] = $now;
    $json = json_encode(['at' => $stamps]);
    if (!is_string($json)) {
        return;
    }
    @file_put_contents(flow_pdo_bg_denied_path(), $json, LOCK_EX);
}

function flow_pdo_bg_denied_count(): int
{
    return count(flow_pdo_bg_denied_stamps(time()));
}

/** @return list<int> */
function flow_pdo_bg_denied_stamps(int $now): array
{
    $raw = @file_get_contents(flow_pdo_bg_denied_path());
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $rows = is_array($data) ? ($data['at'] ?? []) : [];
    if (!is_array($rows)) {
        return [];
    }
    $fresh = [];
    foreach ($rows as $stamp) {
        $stamp = (int) $stamp;
        if ($stamp > 0 && ($now - $stamp) < 3600 && count($fresh) < 5000) {
            $fresh[] = $stamp;
        }
    }

    return $fresh;
}

/** @return array{page:string,intent:string,job:string,user:string} */
function flow_pdo_conn_label(): array
{
    $clean = static function (string $raw): string {
        $raw = strtolower(trim($raw));
        $raw = preg_replace('/[^a-z0-9_-]/', '', $raw) ?? '';

        return substr($raw, 0, 40);
    };
    $user = '';
    $id = '';
    if (function_exists('flow_login_identity')) {
        $labeled = flow_login_identity(false, false)['person'] ?? null;
        if (is_array($labeled)) {
            $id = (string) ($labeled['id'] ?? '');
        }
    }
    if ($id !== '' && function_exists('flow_people')) {
        try {
            foreach (flow_people() as $row) {
                if (!is_array($row) || strcasecmp((string) ($row['id'] ?? ''), $id) !== 0) {
                    continue;
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name !== '' && !str_contains($name, '@')) {
                    $parts = preg_split('/\s+/u', $name) ?: [];
                    $user = (string) ($parts[0] ?? '');
                }
                break;
            }
        } catch (Throwable) {
            $user = '';
        }
    }
    $user = preg_replace('/[^\p{L}\p{N}_-]/u', '', $user) ?? '';
    if (function_exists('mb_substr')) {
        $user = mb_substr($user, 0, 40, 'UTF-8');
    } else {
        $user = substr($user, 0, 40);
    }

    return [
        'page' => $clean((string) ($_GET['p'] ?? '')),
        'intent' => $clean((string) ($_GET['intent'] ?? '')),
        'job' => $clean((string) ($_GET['job'] ?? '')),
        'user' => $user,
    ];
}

function flow_pdo_note_connect(PDO $pdo): void
{
    if (!empty($GLOBALS['_FLOW_PDO_SAMPLING'])) {
        return;
    }
    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable) {
        $driver = '';
    }
    if ($driver === 'mysql') {
        // Sidan läser den sparade räkningen. Diagnosen (conn_stats) frågar servern.
        flow_pdo_sample_remembered($pdo);

        return;
    }
    $label = flow_pdo_conn_label();
    $GLOBALS['_FLOW_PDO_CONN_STATS'] = [
        'driver' => $driver,
        'max_user_connections' => flow_pdo_host_limit(),
        'own_connections' => null,
        'page' => $label['page'],
        'intent' => $label['intent'],
        'job' => $label['job'],
        'user' => $label['user'],
    ];
}

/** Senaste conn-sample.json, utan att fråga servern. */
function flow_pdo_sample_remembered(PDO $pdo): void
{
    $data = flow_pdo_sample_file();
    $max = is_array($data) ? max(0, (int) ($data['max_user_connections'] ?? 0)) : 0;
    $own = null;
    if (is_array($data) && array_key_exists('own_connections', $data) && $data['own_connections'] !== null) {
        $at = (int) ($data['at'] ?? 0);
        if ($at > 0 && (time() - $at) <= 30) {
            $own = max(0, (int) $data['own_connections']);
        }
    }
    if ($max <= 0) {
        $max = flow_pdo_cached_limit();
    }
    $label = flow_pdo_conn_label();
    $GLOBALS['_FLOW_PDO_CONN_STATS'] = [
        'driver' => 'mysql',
        'max_user_connections' => $max,
        'own_connections' => $own,
        'page' => $label['page'],
        'intent' => $label['intent'],
        'job' => $label['job'],
        'user' => $label['user'],
    ];
    if ($max > 0 && (int) ($GLOBALS['_FLOW_PDO_HOST_LIMIT'] ?? 0) <= 0) {
        $GLOBALS['_FLOW_PDO_HOST_LIMIT_LIVE'] = $max;
    }
    unset($pdo);
}

function flow_pdo_sample_mysql(PDO $pdo): void
{
    if (!empty($GLOBALS['_FLOW_PDO_SAMPLING'])) {
        return;
    }
    $GLOBALS['_FLOW_PDO_SAMPLING'] = true;
    try {
        $max = 0;
        $own = 0;
        $capped = false;
        try {
            $pdo->exec('SET SESSION MAX_EXECUTION_TIME=1000');
            $capped = true;
        } catch (Throwable) {
            $capped = false;
        }
        try {
            $max = (int) $pdo->query('SELECT @@max_user_connections')->fetchColumn();
        } catch (Throwable) {
            $max = 0;
        }
        try {
            $own = flow_pdo_own_count($pdo);
        } catch (Throwable) {
            $own = 0;
        }
        if ($capped) {
            try {
                $pdo->exec('SET SESSION MAX_EXECUTION_TIME=0');
            } catch (Throwable) {
            }
        }
        $label = flow_pdo_conn_label();
        $GLOBALS['_FLOW_PDO_CONN_STATS'] = [
            'driver' => 'mysql',
            'max_user_connections' => $max,
            'own_connections' => $own,
            'page' => $label['page'],
            'intent' => $label['intent'],
            'job' => $label['job'],
            'user' => $label['user'],
        ];
        if ($max > 0 && (int) ($GLOBALS['_FLOW_PDO_HOST_LIMIT'] ?? 0) <= 0) {
            $GLOBALS['_FLOW_PDO_HOST_LIMIT_LIVE'] = $max;
        }
        flow_pdo_sample_persist($max, $own);
    } finally {
        unset($GLOBALS['_FLOW_PDO_SAMPLING']);
    }
}

/**
 * CURRENT_USER() är konto@värd. PROCESSLIST.USER är bara kontot.
 * Jämförelsen tar kontonamnet så vi räknar våra rader, inte serverns.
 */
function flow_pdo_own_count(PDO $pdo): int
{
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return 0;
    }
    $sql = 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), \'@\', 1)';
    $stmt = $pdo->query($sql);

    return $stmt instanceof PDOStatement ? (int) $stmt->fetchColumn() : 0;
}

function flow_pdo_sample_persist(int $max, int $own): void
{
    $dir = flow_db_slot_dir();
    if (!is_dir($dir)) {
        return;
    }
    if ($max <= 0) {
        $max = flow_pdo_cached_limit();
    }
    $json = json_encode([
        'max_user_connections' => $max,
        'own_connections' => $own,
        'at' => time(),
    ]);
    if (!is_string($json)) {
        return;
    }
    @file_put_contents($dir . '/conn-sample.json', $json, LOCK_EX);
}

/** @return array<string, mixed>|null */
function flow_pdo_sample_file(): ?array
{
    $path = flow_db_slot_dir() . '/conn-sample.json';
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($data) ? $data : null;
}

function flow_pdo_cached_limit(): int
{
    $data = flow_pdo_sample_file();
    if (!is_array($data)) {
        return 0;
    }

    return max(0, (int) ($data['max_user_connections'] ?? 0));
}

/** Senaste räkningen av våra rader. Äldre än 30 s, eller en gammal serverglobal siffra, används inte. */
function flow_pdo_own_sample_read(): ?int
{
    $data = flow_pdo_sample_file();
    if (!is_array($data) || !array_key_exists('own_connections', $data)) {
        return null;
    }
    $at = (int) ($data['at'] ?? 0);
    if ($at <= 0 || (time() - $at) > 30) {
        return null;
    }

    return max(0, (int) $data['own_connections']);
}

function flow_pdo_conn_log_line(): string
{
    $stats = $GLOBALS['_FLOW_PDO_CONN_STATS'] ?? null;
    $stats = is_array($stats) ? $stats : [];
    $label = flow_pdo_conn_label();
    $own = $stats['own_connections'] ?? null;
    $max = (int) ($stats['max_user_connections'] ?? flow_pdo_host_limit());
    $ownText = $own === null ? '-' : (string) (int) $own;
    $page = (string) ($stats['page'] ?? $label['page']);
    $intent = (string) ($stats['intent'] ?? $label['intent']);
    $job = (string) ($stats['job'] ?? $label['job']);
    $user = (string) ($stats['user'] ?? $label['user']);
    if ($page === '') {
        $page = $label['page'];
    }
    if ($intent === '') {
        $intent = $label['intent'];
    }
    if ($job === '') {
        $job = $label['job'];
    }
    if ($user === '') {
        $user = $label['user'];
    }

    return '1203 own=' . $ownText
        . ' max=' . $max
        . ' page=' . ($page !== '' ? $page : '-')
        . ' intent=' . ($intent !== '' ? $intent : '-')
        . ' job=' . ($job !== '' ? $job : '-')
        . ' user=' . ($user !== '' ? $user : '-');
}

function flow_pdo_log_1203(): void
{
    if (!empty($GLOBALS['_FLOW_PDO_1203_LOGGED'])) {
        return;
    }
    $GLOBALS['_FLOW_PDO_1203_LOGGED'] = true;
    if (flow_pdo_is_background()) {
        return;
    }
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    flow_log_app_error('db-conn', flow_pdo_conn_log_line());
}

function flow_pdo_busy_fail(Throwable $e): never
{
    flow_pdo_log_1203();
    throw new FlowDbBusyException(flow_pdo_busy_message(), 0, $e);
}

function flow_pdo_busy_response(Throwable $e): never
{
    unset($e);
    flow_pdo_log_1203();
    $bg = flow_pdo_is_background();
    $public = flow_pdo_busy_message();
    if (!headers_sent()) {
        http_response_code(503);
        if ($bg) {
            header('Retry-After: 3');
        }
    }
    $json = $bg || (function_exists('flow_wants_json') && flow_wants_json());
    if ($json) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        $payload = ['ok' => false, 'error' => $public];
        if ($bg) {
            $payload['busy'] = 1;
            $payload['retry'] = 1;
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><meta charset="utf-8"><title>FLOW</title><p>'
        . htmlspecialchars($public, ENT_QUOTES, 'UTF-8') . '</p>';
    exit;
}

/** @return list<array{source:string,command:string,count:int}> */
function flow_pdo_process_sources(PDO $pdo): array
{
    if (function_exists('flow_schema_probe_allowed') && !flow_schema_probe_allowed()) {
        return [];
    }
    try {
        $stmt = $pdo->query('SELECT COMMAND, HOST FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), \'@\', 1)');
        $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable) {
        return [];
    }
    $counts = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $cmd = strtolower(trim((string) ($row['COMMAND'] ?? $row['Command'] ?? '')));
        $cmd = preg_replace('/[^a-z]/', '', $cmd) ?? '';
        if ($cmd === '') {
            $cmd = 'other';
        }
        $host = (string) ($row['HOST'] ?? $row['Host'] ?? '');
        $host = explode(':', $host, 2)[0];
        $host = preg_replace('/[^0-9a-zA-Z.:_-]/', '', $host) ?? '';
        if ($host === '') {
            $host = 'local';
        }
        $key = $host . '|' . $cmd;
        if (!isset($counts[$key])) {
            $counts[$key] = ['source' => $host, 'command' => $cmd, 'count' => 0];
        }
        $counts[$key]['count']++;
    }

    return array_values($counts);
}

/** @return array<string, mixed> */
function flow_pdo_conn_stats(?PDO $pdo = null): array
{
    if (!$pdo instanceof PDO && function_exists('flow_store')) {
        try {
            $store = flow_store();
            if ($store instanceof FlowPdoStore) {
                $pdo = $store->pdo();
            }
        } catch (Throwable) {
            $pdo = null;
        }
    }
    $driver = '';
    if ($pdo instanceof PDO) {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable) {
            $driver = '';
        }
    }
    $own = null;
    $resolved = false;
    if ($pdo instanceof PDO && $driver === 'mysql') {
        flow_pdo_sample_mysql($pdo);
        $stats = $GLOBALS['_FLOW_PDO_CONN_STATS'] ?? [];
        if (is_array($stats) && array_key_exists('own_connections', $stats) && $stats['own_connections'] !== null) {
            $own = (int) $stats['own_connections'];
        }
        $outMax = (int) (is_array($stats) ? ($stats['max_user_connections'] ?? 0) : 0);
    } else {
        $outMax = 0;
    }
    if ($pdo instanceof PDO && $driver !== '') {
        $resolved = flow_settings_value($pdo, $driver, 'db_busy_resolved_v1') === '1';
    }
    $ceiling = $outMax > 0 ? $outMax : flow_pdo_host_limit();
    $out = [
        'ok' => true,
        'read_only' => true,
        'driver' => $driver,
        'max_user_connections' => $ceiling,
        'own_connections' => $own,
        'db_busy_resolved_v1' => $resolved,
        'semaphore' => [
            'own' => $own,
            'ceiling' => $ceiling,
            'budget' => max(1, $ceiling - 3),
            'denied_background_hour' => flow_pdo_bg_denied_count(),
        ],
        'processlist' => ($pdo instanceof PDO && $driver === 'mysql') ? flow_pdo_process_sources($pdo) : [],
    ];

    return $out;
}

/** @return array<string, mixed> */
function flow_pdo_conn_stats_hook(): array
{
    return flow_pdo_conn_stats();
}

/**
 * Läsning: jobb, flaggor, liststämpel mot SQL-fingerprint och ombyggnader senaste timmen.
 *
 * @return array<string, mixed>
 */
function flow_sys_health(): array
{
    $pdo = null;
    if (function_exists('flow_store')) {
        try {
            $store = flow_store();
            if ($store instanceof FlowPdoStore) {
                $pdo = $store->pdo();
            }
        } catch (Throwable) {
            $pdo = null;
        }
    }
    $driver = $pdo instanceof PDO && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $flag = static function (string $key) use ($pdo, $driver): ?string {
        if (!$pdo instanceof PDO) {
            return null;
        }

        return flow_settings_value($pdo, $driver, $key);
    };
    $jobs = ['running' => [], 'locks' => []];
    if ($pdo instanceof PDO) {
        try {
            require_once dirname(__DIR__) . '/datajobs/DataJobRepository.php';
            $jobs = flow_data_job_health($pdo);
        } catch (Throwable) {
        }
    }
    $stamp = '';
    $fingerprint = '';
    if (class_exists('FlowPdoInkorgStore', false) && function_exists('flow_inkorg_pdo_store')) {
        $box = flow_inkorg_pdo_store();
        if ($box instanceof FlowPdoInkorgStore) {
            try {
                $stamp = $box->listStamp();
                $fingerprint = $box->listFingerprint();
            } catch (Throwable) {
            }
        }
    }
    $unlisted = null;
    if ($pdo instanceof PDO && function_exists('flow_contacts_repo')) {
        try {
            $unlisted = flow_contacts_repo($pdo)->countUnlistedRows();
        } catch (Throwable) {
        }
    }
    $rebuilds = 0;
    $cut = time() - 3600;
    foreach (explode(',', (string) $flag('inkorg_list_rebuilds')) as $part) {
        $t = (int) $part;
        if ($part !== '' && $t >= $cut) {
            $rebuilds++;
        }
    }

    return [
        'ok' => true,
        'read_only' => true,
        'data_jobs' => $jobs,
        'flags' => [
            'contact_emails_v1' => $flag('contact_emails_v1'),
            'contacts_list_cols_v1' => $flag('contacts_list_cols_v1'),
            'contacts_schema' => $flag('contacts_schema_v1'),
        ],
        'contacts_unlisted' => $unlisted,
        'inkorg_list' => [
            'stamp' => $stamp,
            'fingerprint' => $fingerprint,
            'match' => $stamp !== '' && $stamp === $fingerprint,
        ],
        'rebuilds_last_hour' => $rebuilds,
        'wix_spam' => (function_exists('flow_wix_spam_enabled') && flow_wix_spam_enabled()) ? 'på' : 'avstängt',
    ];
}

function flow_pdo_resolve_known_busy(PDO $pdo, string $driver): void
{
    if (flow_settings_value($pdo, $driver, 'db_busy_resolved_v1') === '1') {
        return;
    }
    if (!function_exists('flow_log_app_error_resolved_put')) {
        return;
    }
    $GLOBALS['_FLOW_PDO_RESOLVE_RUNS'] = (int) ($GLOBALS['_FLOW_PDO_RESOLVE_RUNS'] ?? 0) + 1;
    // Flaggan före loggskrivningen. Den öppnar butiken och kan anropa den här
    // funktionen igen innan schemat är stämplat.
    flow_settings_put($pdo, $driver, 'db_busy_resolved_v1', '1');
    foreach (['7c5afc64', '74ae69c5', '42bacec3', 'dbbb737a'] as $fp) {
        try {
            flow_log_app_error_resolved_put($fp, 'einstein', '1203');
        } catch (Throwable) {
        }
    }
}

/** En kalenderladdning håller högst en anslutning. Under Graph är den släppt. */
function flow_calendar_db_peak(): int
{
    return 1;
}
