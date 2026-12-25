<?php

declare(strict_types=1);

/**
 * Inlärningskön och statistik.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_learn_pdo(): ?PDO
{
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }

    return $store instanceof FlowPdoStore ? $store->pdo() : null;
}

function flow_inkorg_learn_skip(string $why): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $why = trim(str_replace(["\r", "\n"], ' ', $why));
    if (strlen($why) > 180) {
        $why = substr($why, 0, 180);
    }
    flow_log_app_error('inkorg', 'inlärningen köades inte' . ($why !== '' ? ': ' . $why : ''));
}

function flow_inkorg_learn_ensure(PDO $pdo): void
{
    $done = flow_pdo_cache('inkorg_learn_ensure');
    if (isset($done[$pdo]) || flow_pdo_tx_busy($pdo)) {
        return;
    }
    InboxRestRepository::createLearnQueue($pdo);
    $done[$pdo] = true;
}

/**
 * Lägger inlärningen i kö. Modellen anropas inte här.
 *
 * @param array<string, mixed> $job
 * @return array<string, mixed>
 */
function flow_inkorg_learn_busy_error(Throwable $e): bool
{
    $msg = strtolower($e->getMessage());
    foreach (['database is locked', 'database is busy', 'database schema is locked', 'lock wait timeout', 'deadlock', '[1205]', '[1213]'] as $needle) {
        if (str_contains($msg, $needle)) {
            return true;
        }
    }

    return false;
}

/** Sant när raden ligger i kön. Upptagen databas ger false utan att kasta. */
function flow_inkorg_learn_insert(PDO $pdo, string $id, string $line): bool
{
    if (flow_pdo_tx_busy($pdo)) {
        return false;
    }
    flow_inkorg_learn_ensure($pdo);
    if (flow_pdo_tx_busy($pdo)) {
        return false;
    }
    InboxRestRepository::learnInsert($pdo, $id, $line);

    return true;
}

/** @param array<string, string> $held */
function flow_inkorg_learn_held(?array $set = null): array
{
    if ($set !== null) {
        $GLOBALS['_FLOW_INKORG_LEARN_HELD'] = $set;

        return $set;
    }
    $held = $GLOBALS['_FLOW_INKORG_LEARN_HELD'] ?? [];

    return is_array($held) ? $held : [];
}

function flow_inkorg_learn_hold(string $id, string $line): void
{
    $held = flow_inkorg_learn_held();
    $held[$id] = $line;
    flow_inkorg_learn_held($held);
    if (!empty($GLOBALS['_FLOW_INKORG_LEARN_HELD_ARM'])) {
        return;
    }
    $GLOBALS['_FLOW_INKORG_LEARN_HELD_ARM'] = true;
    register_shutdown_function(static function (): void {
        flow_inkorg_learn_flush_held();
    });
}

/** Försöker skriva köade rättelser när transaktionen är slut. Annars till felloggen. */
function flow_inkorg_learn_flush_held(): void
{
    $held = flow_inkorg_learn_held();
    if ($held === []) {
        return;
    }
    foreach ($held as $id => $line) {
        if (!is_string($line) || $line === '') {
            unset($held[$id]);
            continue;
        }
        try {
            $pdo = flow_inkorg_learn_pdo();
            if (!$pdo instanceof PDO) {
                flow_inkorg_learn_skip('ingen databas');
                unset($held[$id]);
                continue;
            }
            if (flow_inkorg_learn_insert($pdo, (string) $id, $line)) {
                unset($held[$id]);
                continue;
            }
        } catch (Throwable $e) {
            if (!flow_inkorg_learn_busy_error($e)) {
                flow_inkorg_learn_skip($e->getMessage());
                unset($held[$id]);
                continue;
            }
        }
        flow_inkorg_learn_skip('databasen är upptagen');
    }
    flow_inkorg_learn_held($held);
}

function flow_inkorg_learn_enqueue(array $job): array
{
    $id = trim((string) ($job['id'] ?? ''));
    if ($id === '') {
        $id = 'x-' . bin2hex(random_bytes(4));
    }
    $job['id'] = $id;
    $line = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($line)) {
        flow_inkorg_learn_skip('payload');

        return $job;
    }
    $tries = 3;
    $pause = (int) ($GLOBALS['_FLOW_INKORG_LEARN_RETRY_US'] ?? 20000);
    $last = '';
    for ($try = 1; $try <= $tries; $try++) {
        try {
            $pdo = flow_inkorg_learn_pdo();
            if (!$pdo instanceof PDO) {
                flow_inkorg_learn_skip('ingen databas');

                return $job;
            }
            if (flow_inkorg_learn_insert($pdo, $id, $line)) {
                return $job;
            }
            $last = 'transaktion';
        } catch (Throwable $e) {
            $last = $e->getMessage();
            if (!flow_inkorg_learn_busy_error($e)) {
                flow_inkorg_learn_skip($last);

                return $job;
            }
        }
        if ($try < $tries && $pause > 0) {
            usleep($pause * $try);
        }
    }
    flow_inkorg_learn_hold($id, $line);
    if ($last !== '') {
        flow_inkorg_learn_skip($last);
    }

    return $job;
}

function flow_inkorg_learn_cancel(string $id): void
{
    $id = trim($id);
    if ($id === '') {
        return;
    }
    try {
        $pdo = flow_inkorg_learn_pdo();
        if ($pdo instanceof PDO && !flow_pdo_tx_busy($pdo)) {
            flow_inkorg_learn_ensure($pdo);
            InboxRestRepository::learnDeleteQid($pdo, $id);
        }
    } catch (Throwable $e) {
        flow_inkorg_learn_skip($e->getMessage());
    }
}

/** @return list<array<string, mixed>> */
function flow_inkorg_learn_claim(int $limit): array
{
    $limit = max(1, $limit);
    $out = [];
    try {
        $pdo = flow_inkorg_learn_pdo();
        if ($pdo instanceof PDO && !flow_pdo_tx_busy($pdo)) {
            flow_inkorg_learn_ensure($pdo);
            $ids = [];
            foreach (InboxRestRepository::learnRows($pdo, $limit) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $job = json_decode((string) ($row['payload'] ?? ''), true);
                if (is_array($job)) {
                    $out[] = $job;
                }
                $ids[] = (int) ($row['id'] ?? 0);
            }
            $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
            if ($ids !== []) {
                InboxRestRepository::learnDeleteIds($pdo, $ids);
            }
        }
    } catch (Throwable $e) {
        flow_inkorg_learn_skip($e->getMessage());
    }

    return $out;
}

/** @param array<string, mixed> $job */
function flow_inkorg_learn_run(array $job): void
{
    $kind = (string) ($job['kind'] ?? '');
    if (!in_array($kind, ['type', 'tags', 'flag', 'review'], true)) {
        return;
    }
    $mid = (string) ($job['message'] ?? '');
    $msg = $mid !== '' ? flow_inkorg_get($mid) : null;
    if (!is_array($msg)) {
        $msg = [
            'id' => $mid,
            'from' => (string) ($job['from'] ?? ''),
            'subject' => (string) ($job['subject'] ?? ''),
            'body' => (string) ($job['body'] ?? ''),
            'test' => !empty($job['test']),
            'source' => (string) ($job['source'] ?? ''),
        ];
    }
    foreach (['type', 'product', 'intent', 'seller'] as $key) {
        $val = trim((string) ($job[$key] ?? ''));
        if ($val !== '') {
            $msg[$key] = $val;
        }
    }
    if (!empty($job['closed'])) {
        $msg['closed'] = 1;
    }
    flow_inkorg_example_add($msg, (string) ($job['label'] ?? ''), (string) ($job['by'] ?? ''), (string) ($job['id'] ?? ''));
    if ($kind !== 'flag' || (int) ($job['reclassify'] ?? 0) !== 1) {
        return;
    }
    $current = flow_inkorg_get($mid);
    if (!is_array($current)) {
        return;
    }
    $labels = (array) ($current['labels'] ?? []);
    if ((string) ($labels['source'] ?? '') !== 'manual' || (string) ($labels['reason'] ?? '') !== (string) ($job['reason'] ?? '')) {
        return;
    }
    $llm = null;
    try {
        $llm = flow_inkorg_llm_classify($current);
    } catch (Throwable) {
        $llm = null;
    }
    if ($llm === null || (string) ($llm['type'] ?? '') === 'Skräp') {
        return;
    }
    $next = flow_inkorg_finish_labels($llm, $current);
    $next['source'] = 'manual';
    $next['reason'] = 'Inte skräp (' . (string) ($job['by'] ?? '') . '): ' . (string) ($llm['reason'] ?? '');
    flow_inkorg_update($mid, static function (array $row) use ($next): array {
        $row['labels'] = $next;

        return $row;
    });
    flow_inkorg_list_refresh_thread((string) ($current['thread_id'] ?? $mid));
}

/**
 * inkorg.learn_stats. Bara antal per bolag. Ingen kundtext.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_learn_stats(array $in): array
{
    $since = trim((string) ($in['since'] ?? ''));
    $empty = [
        'ok' => false,
        'error' => 'since',
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'status' => 422,
    ];
    if ($since !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
        return $empty;
    }
    $cut = $since === '' ? 0 : (int) strtotime($since . ' 00:00:00');
    if ($since !== '' && $cut <= 0) {
        return $empty;
    }
    $floor = flow_inkorg_review_min_confidence();
    $blank = static function (): array {
        return [
            'types' => [],
            'needs_review' => 0,
            'manual' => 0,
            'manual_lead' => 0,
            'manual_lead_offer_reminder' => 0,
        ];
    };
    $companies = [];
    foreach (flow_company_scan_ids() as $statId) {
        $companies[$statId] = $blank();
    }
    $inkorg = function_exists('flow_inkorg_store_pdo') ? flow_inkorg_store_pdo() : null;
    $store = flow_inkorg_learn_pdo();
    $offers = $store instanceof PDO ? flow_inkorg_learn_stats_offer_threads($store) : [];
    $reminders = $store instanceof PDO ? flow_inkorg_learn_stats_reminder_threads($store) : [];
    $listCompany = $inkorg instanceof PDO ? flow_inkorg_learn_stats_list_company($inkorg) : [];
    if ($inkorg instanceof PDO && flow_inkorg_learn_stats_table($inkorg, 'inkorg_messages')) {
        $latest = [];
        foreach (flow_inkorg_learn_stats_messages($inkorg) as $row) {
            $at = (int) ($row['at'] ?? 0);
            if ($cut > 0 && ($at <= 0 || $at < $cut)) {
                continue;
            }
            $tid = (string) ($row['thread'] ?? '');
            if ($tid === '') {
                continue;
            }
            $prev = $latest[$tid] ?? null;
            if (is_array($prev) && (int) ($prev['at'] ?? 0) > $at) {
                continue;
            }
            $latest[$tid] = $row;
        }
        foreach ($latest as $tid => $row) {
            $company = flow_inkorg_learn_stats_company(
                (string) ($listCompany[$tid] ?? ''),
                (string) ($row['mailbox_source'] ?? ''),
                (string) ($row['mailbox'] ?? '')
            );
            $type = flow_inkorg_learn_stats_type((string) ($row['type'] ?? ''));
            $manual = (string) ($row['source'] ?? '') === 'manual';
            $lead = $type === 'Ny lead';
            $review = !empty($row['needs_review']) || (isset($row['confidence']) && $row['confidence'] !== null && (int) $row['confidence'] < $floor);
            if ($type !== '') {
                $companies[$company]['types'][$type] = (int) ($companies[$company]['types'][$type] ?? 0) + 1;
            }
            if ($review) {
                $companies[$company]['needs_review']++;
            }
            if ($manual) {
                $companies[$company]['manual']++;
            }
            if ($manual && $lead) {
                $companies[$company]['manual_lead']++;
                if (!empty($offers[$tid]) && !empty($reminders[$tid])) {
                    $companies[$company]['manual_lead_offer_reminder']++;
                }
            }
        }
    }
    foreach ($companies as $key => $bag) {
        ksort($bag['types']);
        $companies[$key] = $bag;
    }
    $examples = 0;
    foreach ((array) (flow_inkorg_settings()['examples'] ?? []) as $example) {
        if (!is_array($example)) {
            continue;
        }
        if ($cut > 0) {
            $at = strtotime((string) ($example['at'] ?? ''));
            if ($at === false || $at < $cut) {
                continue;
            }
        }
        $examples++;
    }

    return [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'would_send' => false,
        'since' => $since,
        'review_min_confidence' => $floor,
        'examples' => $examples,
        'learn_queue' => $store instanceof PDO ? flow_inkorg_learn_stats_queue_rows($store) : 0,
        'companies' => $companies,
    ];
}

function flow_inkorg_learn_stats_type(string $type): string
{
    $type = trim(flow_inkorg_type_new($type));
    if ($type === '' || str_contains($type, '@') || preg_match('/\d{6,}/', $type) === 1) {
        return '';
    }

    return mb_substr($type, 0, 40);
}

function flow_inkorg_learn_stats_company(string $listed, string $source, string $mailbox): string
{
    $listed = mb_strtolower(trim($listed));
    $ids = flow_company_scan_ids();
    if (in_array('branch', $ids, true) && in_array($listed, ['branch', 'branch', 'filial'], true)) {
        return 'branch';
    }
    if (in_array('hq', $ids, true) && ($listed === 'hq' || $listed === 'huvudkontor')) {
        return 'hq';
    }
    $blob = mb_strtolower($source . ' ' . $mailbox);
    if (in_array('branch', $ids, true) && (str_contains($blob, 'branch') || str_contains($blob, 'filial'))) {
        return 'branch';
    }

    return flow_company_fallback();
}

function flow_inkorg_learn_stats_table(PDO $pdo, string $table): bool
{
    return InboxRestRepository::tableVisible($pdo, $table);
}

/** @return list<array<string, mixed>> */
function flow_inkorg_learn_stats_messages(PDO $pdo): array
{
    if (!function_exists('flow_inbox_messages')) {
        require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
    }
    $out = [];
    foreach (flow_inbox_messages($pdo)->learnLabelRows() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $note = $row['is_note'] ?? 0;
        if ($note === 1 || $note === '1' || $note === true) {
            continue;
        }
        $rawAt = trim((string) ($row['received_at'] ?? ''));
        $at = $rawAt === '' ? 0 : (int) strtotime($rawAt);
        $conf = $row['conf'] ?? null;
        if ($conf === null || $conf === '' || $conf === 'null') {
            $confidence = null;
        } else {
            $confidence = (int) $conf;
        }
        $review = strtolower(trim((string) ($row['review'] ?? '')));
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($tid === '') {
            $tid = trim((string) ($row['id'] ?? ''));
        }
        $out[] = [
            'thread' => $tid,
            'at' => $at,
            'type' => (string) ($row['typ'] ?? ''),
            'source' => trim((string) ($row['src'] ?? '')),
            'confidence' => $confidence,
            'needs_review' => in_array($review, ['1', 'true', 'yes'], true),
            'mailbox_source' => (string) ($row['mailbox_source'] ?? ''),
            'mailbox' => (string) ($row['mailbox'] ?? ''),
        ];
    }

    return $out;
}

/** @return array<string, string> */
function flow_inkorg_learn_stats_list_company(PDO $pdo): array
{
    if (!flow_inkorg_learn_stats_table($pdo, 'inkorg_list')) {
        return [];
    }
    if (!function_exists('flow_inbox_threads')) {
        require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
    }
    try {
        $rows = flow_inbox_threads($pdo)->idCompanyRows();
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id !== '') {
            $out[$id] = (string) ($row['company'] ?? '');
        }
    }

    return $out;
}

/** @return array<string, true> */
function flow_inkorg_learn_stats_offer_threads(PDO $pdo): array
{
    $ids = [];
    if (function_exists('flow_inbox_quote_queue_load')) {
        try {
            foreach (flow_inbox_quote_queue_load() as $tid => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $tid = trim((string) $tid);
                if ($tid !== '') {
                    $ids[$tid] = true;
                }
            }
        } catch (Throwable) {
        }
    }
    if (!flow_inkorg_learn_stats_table($pdo, 'inbox_sent')) {
        return $ids;
    }
    try {
        $rows = InboxRestRepository::sentThreadKinds($pdo);
    } catch (Throwable) {
        return $ids;
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($tid !== '' && flow_inkorg_learn_stats_offer_kind((string) ($row['kind'] ?? ''))) {
            $ids[$tid] = true;
        }
    }

    return $ids;
}

function flow_inkorg_learn_stats_offer_kind(string $kind): bool
{
    $kind = mb_strtolower(trim($kind));
    if ($kind === '') {
        return false;
    }
    if (str_contains($kind, 'offert') || $kind === 'quote') {
        return true;
    }

    return in_array($kind, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true);
}

/** @return array<string, true> */
function flow_inkorg_learn_stats_reminder_threads(PDO $pdo): array
{
    if (!flow_inkorg_learn_stats_table($pdo, 'reminders')) {
        return [];
    }
    try {
        $stmt = ReminderRepository::query($pdo, 'r03f44b1e08');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable) {
        return [];
    }
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = trim((string) ($row['thread_id'] ?? ''));
        if ($tid !== '') {
            $ids[$tid] = true;
        }
    }

    return $ids;
}

function flow_inkorg_learn_stats_queue_rows(PDO $pdo): int
{
    if (!flow_inkorg_learn_stats_table($pdo, 'inkorg_learn_queue')) {
        return 0;
    }
    try {
        return InboxRestRepository::learnCount($pdo);
    } catch (Throwable) {
        return 0;
    }
}

function flow_inkorg_learn_drain(int $limit = 20): int
{
    flow_inkorg_learn_flush_held();
    $n = 0;
    foreach (flow_inkorg_learn_claim($limit) as $job) {
        try {
            flow_inkorg_learn_run($job);
            $n++;
        } catch (Throwable) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('inkorg', 'learn');
            }
        }
    }

    return $n;
}
