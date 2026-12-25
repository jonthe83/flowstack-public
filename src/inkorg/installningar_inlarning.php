<?php

declare(strict_types=1);

/**
 * Inställningar, exempel, inlärningsväska, flagga och skräphantering.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_settings(): array
{
    $stamp = flow_inkorg_settings_cache_stamp();
    if (
        ($GLOBALS['_FLOW_INKORG_SETTINGS_STAMP'] ?? null) === $stamp
        && isset($GLOBALS['_FLOW_INKORG_SETTINGS_MEM'])
        && is_array($GLOBALS['_FLOW_INKORG_SETTINGS_MEM'])
    ) {
        return $GLOBALS['_FLOW_INKORG_SETTINGS_MEM'];
    }
    $seed = flow_inkorg_seed_settings();
    $d = flow_inkorg_json_file('settings.json');
    $d = is_array($d) ? $d : [];
    $reviewRaw = $d['review_min_confidence'] ?? null;
    $reviewMin = ($reviewRaw === null || $reviewRaw === '')
        ? FLOW_INKORG_REVIEW_BELOW
        : max(50, min(100, (int) $reviewRaw));

    $out = [
        'intent' => trim((string) ($d['intent'] ?? '')) !== '' ? (string) $d['intent'] : $seed['intent'],
        'product_tags' => (array) ($d['product_tags'] ?? $seed['product_tags']),
        'examples' => array_values((array) ($d['examples'] ?? [])),
        'review_min_confidence' => $reviewMin,
    ];
    $GLOBALS['_FLOW_INKORG_SETTINGS_STAMP'] = $stamp;
    $GLOBALS['_FLOW_INKORG_SETTINGS_MEM'] = $out;

    return $out;
}

function flow_inkorg_settings_save(string $intent, array $productTags): array
{
    unset($GLOBALS['_FLOW_INKORG_PTAGS'], $GLOBALS['_FLOW_INKORG_SETTINGS_MEM'], $GLOBALS['_FLOW_INKORG_SETTINGS_STAMP']);
    $intent = trim(mb_substr($intent, 0, 4000));
    if ($intent === '') {
        throw new InvalidArgumentException('Skriv en instruktion.');
    }
    $tags = array_keys(flow_inkorg_tags());
    $map = [];
    foreach (flow_inkorg_products() as $prod) {
        $t = (string) ($productTags[$prod] ?? '');
        $map[$prod] = in_array($t, $tags, true) ? $t : '';
    }
    return flow_inkorg_locked('settings.json', function (?array $d) use ($intent, $map) {
        $d = $d ?? [];
        $d['intent'] = $intent;
        $d['product_tags'] = $map;
        flow_inkorg_section_mark($d, 'instruktion');
        return [$d, $d];
    });
}

function flow_inkorg_example_add(array $msg, string $label, string $by, string $id = ''): array
{
    $ex = [
        'id' => $id !== '' ? $id : 'x-' . bin2hex(random_bytes(4)),
        'from' => mb_substr((string) ($msg['from'] ?? ''), 0, 120),
        'subject' => mb_substr((string) ($msg['subject'] ?? ''), 0, 150),
        'snippet' => flow_inkorg_example_snippet($msg, 200),
        'label' => $label,
        'by' => $by,
        'at' => date('c'),
        'test' => !empty($msg['test']),
        'source' => (string) ($msg['source'] ?? ''),
        'message' => (string) ($msg['id'] ?? ''),
    ];
    foreach (['type' => 80, 'product' => 120, 'intent' => 40, 'seller' => 80] as $key => $len) {
        $val = trim((string) ($msg[$key] ?? ''));
        if ($val !== '') {
            $ex[$key] = mb_substr($val, 0, $len);
        }
    }
    if (!empty($msg['closed'])) {
        $ex['closed'] = 1;
    }
    $replaced = null;
    $saved = flow_inkorg_locked('settings.json', function (?array $d) use ($ex, &$replaced) {
        $d = $d ?? [];
        // Ett exempel per mejl: en ny markering ersätter den gamla.
        $keep = [];
        foreach ((array) ($d['examples'] ?? []) as $e) {
            if (is_array($e) && ($e['message'] ?? '') === $ex['message']) {
                $replaced = $e;
                continue;
            }
            $keep[] = $e;
        }
        $keep[] = $ex;
        $d['examples'] = array_slice($keep, -200);
        flow_inkorg_section_mark($d, 'exempel');
        return [$ex, $d];
    });
    $saved['replaced'] = is_array($replaced) ? $replaced : null;

    return $saved;
}

function flow_inkorg_learn_take(): ?array
{
    $learn = $GLOBALS['_FLOW_INKORG_LEARN'] ?? null;
    unset($GLOBALS['_FLOW_INKORG_LEARN']);

    return is_array($learn) ? $learn : null;
}

/** Senaste rättelsen, så trådvyn kan ångra den. Ligger i sessionen, inte i en ny fil. */
function flow_inkorg_learn_remember(array $snap): string
{
    $token = bin2hex(random_bytes(8));
    $bag = flow_inkorg_learn_bag();
    $bag[$token] = $snap;
    if (count($bag) > 8) {
        $bag = array_slice($bag, -8, null, true);
    }
    flow_inkorg_learn_bag($bag);

    return $token;
}

function flow_inkorg_learn_pull(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $bag = flow_inkorg_learn_bag();
    $snap = $bag[$token] ?? null;
    unset($bag[$token]);
    flow_inkorg_learn_bag($bag);

    return is_array($snap) ? $snap : null;
}

function flow_inkorg_learn_bag(?array $set = null): array
{
    $key = 'flow_inkorg_learn';
    if ($set !== null) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[$key] = $set;
        } else {
            $GLOBALS['_FLOW_INKORG_LEARN_BAG'] = $set;
        }

        return $set;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $bag = $_SESSION[$key] ?? [];

        return is_array($bag) ? $bag : [];
    }
    $bag = $GLOBALS['_FLOW_INKORG_LEARN_BAG'] ?? [];

    return is_array($bag) ? $bag : [];
}

/** Ångrar en klassning eller etikett och exemplet den skapade. */
function flow_inkorg_learn_undo_apply(array $snap): array
{
    flow_inkorg_learn_cancel((string) ($snap['example_added'] ?? ''));
    $kind = (string) ($snap['kind'] ?? '');
    if ($kind === 'type') {
        $mid = (string) ($snap['message'] ?? '');
        $labels = $snap['labels'] ?? null;
        if ($mid === '' || !is_array($labels)) {
            throw new InvalidArgumentException('Inget att ångra.');
        }
        flow_inkorg_history_locked(flow_inkorg_message_thread($mid));
        $row = flow_inkorg_update($mid, function (array $m) use ($labels) {
            $m['labels'] = $labels;
            return $m;
        });
        if ($row === null) {
            throw new InvalidArgumentException('Mejlet finns inte.');
        }
    } elseif ($kind === 'tags') {
        $tid = (string) ($snap['thread'] ?? '');
        $tags = $snap['tags'] ?? null;
        $status = (string) ($snap['status'] ?? 'open');
        if ($tid === '' || !is_array($tags) || !isset(flow_inkorg_statuses()[$status])) {
            throw new InvalidArgumentException('Inget att ångra.');
        }
        flow_inkorg_thread_set($tid, $status, $tags, false);
    } else {
        throw new InvalidArgumentException('Inget att ångra.');
    }
        flow_inkorg_example_restore($snap);

    $out = ['ok' => true, 'thread' => (string) ($snap['thread'] ?? ''), 'kind' => $kind];
    if ($kind === 'type') {
        $out['message'] = (string) ($snap['message'] ?? '');
        $out['labels'] = is_array($snap['labels'] ?? null) ? $snap['labels'] : [];
    } elseif ($kind === 'tags') {
        $out['tags'] = is_array($snap['tags'] ?? null) ? array_values($snap['tags']) : [];
        $out['status'] = (string) ($snap['status'] ?? 'open');
    }

    return $out;
}

function flow_inkorg_example_restore(array $snap): void
{
    $added = (string) ($snap['example_added'] ?? '');
    $before = is_array($snap['example_before'] ?? null) ? $snap['example_before'] : null;
    flow_inkorg_locked('settings.json', function (?array $d) use ($added, $before) {
        $d = $d ?? [];
        $examples = [];
        foreach ((array) ($d['examples'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            if ($added !== '' && (string) ($e['id'] ?? '') === $added) {
                continue;
            }
            if ($before !== null && (string) ($before['message'] ?? '') !== '' && (string) ($e['message'] ?? '') === (string) $before['message']) {
                continue;
            }
            $examples[] = $e;
        }
        if ($before !== null && (string) ($before['id'] ?? '') !== '') {
            $examples[] = $before;
        }
        $d['examples'] = array_slice($examples, -200);
        flow_inkorg_section_mark($d, 'exempel');

        return [null, $d];
    });
}

function flow_inkorg_example_delete(string $id): void
{
    flow_inkorg_locked('settings.json', function (?array $d) use ($id) {
        $d = $d ?? [];
        $d['examples'] = array_values(array_filter((array) ($d['examples'] ?? []), fn($e) => ($e['id'] ?? '') !== $id));
        flow_inkorg_section_mark($d, 'exempel');
        return [null, $d];
    });
}

function flow_inkorg_example_label_text(string $label): string
{
    if ($label === 'skrap') {
        return 'SKRÄP';
    }
    if ($label === 'inte_skrap') {
        return 'INTE SKRÄP';
    }
    if (str_starts_with($label, 'typ:')) {
        return 'typ ' . substr($label, 4);
    }
    if (str_starts_with($label, 'etiketter:')) {
        return 'etiketter ' . (substr($label, 10) !== '' ? substr($label, 10) : '(inga)');
    }
    return $label;
}

/** Typ, produkt och övriga fält som exemplet ska räknas som. */
function flow_inkorg_example_buckets(array $example): array
{
    $out = [];
    $label = (string) ($example['label'] ?? '');
    $type = trim((string) ($example['type'] ?? ''));
    if ($type === '' && str_starts_with($label, 'typ:')) {
        $type = trim(substr($label, 4));
    }
    if ($type === '' && ($label === 'skrap' || $label === 'inte_skrap')) {
        $type = $label;
    }
    if ($type !== '') {
        $out[] = 'typ:' . mb_strtolower($type);
    }
    $product = trim((string) ($example['product'] ?? ''));
    if ($product === '' && str_starts_with($label, 'etiketter:')) {
        $product = trim(substr($label, 10));
    }
    foreach (preg_split('/\s*,\s*/u', $product) ?: [] as $part) {
        $part = trim((string) $part);
        if ($part !== '') {
            $out[] = 'produkt:' . mb_strtolower($part);
        }
    }
    if ($out === []) {
        $out[] = 'ovrigt:' . ($label !== '' ? mb_strtolower($label) : 'tom');
    }

    return array_values(array_unique($out));
}

function flow_inkorg_example_prompt_text(array $example): string
{
    $text = flow_inkorg_example_label_text((string) ($example['label'] ?? ''));
    $product = trim((string) ($example['product'] ?? ''));
    if ($product !== '') {
        $text .= ' | produkt ' . $product;
    }
    $intent = trim((string) ($example['intent'] ?? ''));
    if ($intent !== '') {
        $text .= ' | avsikt ' . $intent;
    }
    $seller = trim((string) ($example['seller'] ?? ''));
    if ($seller !== '') {
        $text .= ' | säljare ' . $seller;
    }
    if (!empty($example['closed'])) {
        $text .= ' | stängd';
    }

    return $text;
}

/**
 * Exempel till prompten. Samma avsändardomän först.
 * De senaste fyra per typ och per produkt följer med även när taket är fyllt av nyare rader.
 */
function flow_inkorg_examples_for(array $msg, int $cap = 20): array
{
    $cap = max(1, $cap);
    $per = 4;
    $all = [];
    foreach (array_reverse(flow_inkorg_settings()['examples']) as $example) {
        if (!is_array($example)) {
            continue;
        }
        $snippet = (string) ($example['snippet'] ?? '');
        $mid = (string) ($example['message'] ?? '');
        if ($mid !== '' && ($snippet === '' || preg_match('/submitted your form/iu', $snippet) === 1) && function_exists('flow_inkorg_get')) {
            $row = flow_inkorg_get($mid);
            if (is_array($row)) {
                $better = flow_inkorg_example_snippet($row, 200);
                if ($better !== '' && preg_match('/submitted your form/iu', $better) !== 1) {
                    $example['snippet'] = $better;
                }
            }
        }
        $all[] = $example;
    }
    $dom = strtolower((string) substr(strrchr((string) ($msg['from'] ?? ''), '@') ?: '', 1));
    $same = [];
    $rest = [];
    foreach ($all as $example) {
        $from = strtolower((string) ($example['from'] ?? ''));
        if ($dom !== '' && str_ends_with($from, '@' . $dom)) {
            $same[] = $example;
        } else {
            $rest[] = $example;
        }
    }
    $ordered = array_merge($same, $rest);
    $buckets = [];
    foreach ($ordered as $i => $example) {
        foreach (flow_inkorg_example_buckets($example) as $name) {
            $buckets[$name][] = $i;
        }
    }
    $keep = [];
    for ($round = 0; $round < $per && count($keep) < $cap; $round++) {
        $added = false;
        foreach ($buckets as $idxs) {
            if (!isset($idxs[$round]) || isset($keep[$idxs[$round]])) {
                continue;
            }
            $keep[$idxs[$round]] = true;
            $added = true;
            if (count($keep) >= $cap) {
                break;
            }
        }
        if (!$added) {
            break;
        }
    }
    $out = [];
    $seen = [];
    $push = static function (array $example) use (&$out, &$seen, $cap): void {
        if (count($out) >= $cap) {
            return;
        }
        $key = (string) ($example['id'] ?? '') . '|' . (string) ($example['message'] ?? '') . '|' . (string) ($example['label'] ?? '');
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $out[] = $example;
    };
    foreach ($ordered as $i => $example) {
        if (isset($keep[$i])) {
            $push($example);
        }
    }
    foreach ($ordered as $example) {
        $push($example);
    }

    return $out;
}

/** Skräp / Inte skräp: sparas som exempel och ändrar ärendets klassning. */
function flow_inkorg_flag(string $tid, string $label, string $by): array
{
    flow_inkorg_history_locked($tid);
    if (!in_array($label, ['skrap', 'inte_skrap'], true)) {
        throw new InvalidArgumentException('Okänd markering.');
    }
    $t = null;
    foreach (flow_inkorg_threads() as $x) {
        if ($x['id'] === $tid) {
            $t = $x;
        }
    }
    if ($t === null) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    $last = $t['last'];
    if ($label === 'skrap') {
        $labels = ['type' => 'Skräp', 'action' => 'radera', 'priority' => 4, 'confidence' => 100, 'source' => 'manual', 'reason' => 'Markerad som skräp av ' . $by, 'needs_review' => false];
    } else {
        $labels = ['type' => 'Oklassad', 'action' => 'svara', 'priority' => 3, 'confidence' => 0, 'source' => 'manual', 'reason' => 'Markerad som inte skräp av ' . $by . '. Välj typ.', 'needs_review' => true];
    }
    flow_inkorg_update((string) $last['id'], function (array $m) use ($labels) {
        $m['labels'] = $labels;
        return $m;
    });
    flow_inkorg_list_refresh_thread($tid);
    flow_inkorg_learn_enqueue([
        'kind' => 'flag',
        'message' => (string) ($last['id'] ?? ''),
        'from' => (string) ($last['from'] ?? ''),
        'subject' => (string) ($last['subject'] ?? ''),
        'body' => (string) ($last['body'] ?? ''),
        'label' => $label,
        'by' => $by,
        'test' => !empty($last['test']),
        'source' => (string) ($last['source'] ?? ''),
        'reclassify' => $label === 'inte_skrap' ? 1 : 0,
        'reason' => (string) ($labels['reason'] ?? ''),
    ]);
    if ($label === 'skrap') {
        try {
            flow_inkorg_facit_remember(is_array($last) ? $last : [], 'Skräp');
        } catch (Throwable $e) {
            // Typen är redan sparad; facit är bara en bonus.
        }
        flow_inkorg_spam_finish($tid, 'flag');
    } else {
        flow_inkorg_spam_reopen($tid);
    }

    return $labels;
}

/** Skräp stänger ärendet och klarmarkerar öppen påminnelse. Skickar inget. Andra gången lämnas stämpeln. */
function flow_inkorg_spam_finish(string $tid, string $via = 'skrap'): void
{
    unset($via);
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    $already = (string) ($meta['status'] ?? '') === 'closed' && (string) ($meta['spam_closed'] ?? '') === '1';
    $listOpen = false;
    if ($already && function_exists('flow_inkorg_pdo_store') && function_exists('flow_inbox_list_status')) {
        $store = flow_inkorg_pdo_store();
        if ($store instanceof FlowPdoInkorgStore) {
            $col = flow_inbox_list_status($store->pdo(), $tid);
            $listOpen = $col !== null && $col !== 'closed' && $col !== 'deleted';
        }
    }
    if ($already && $listOpen && function_exists('flow_inkorg_list_refresh_thread')) {
        flow_inkorg_list_refresh_thread($tid);
    } elseif (!$already) {
        flow_inkorg_thread_write($tid, static function (array $t): array {
            if ((string) ($t['status'] ?? '') !== 'closed') {
                $t['status'] = 'closed';
                if (trim((string) ($t['closed_at'] ?? '')) === '') {
                    $t['closed_at'] = date('c');
                }
            }
            $t['spam_closed'] = '1';
            $t['updated_at'] = date('c');

            return $t;
        });
    }
    if (!function_exists('flow_list_reminders') || !function_exists('flow_store')) {
        return;
    }
    try {
        $store = flow_store();
        $rows = flow_list_reminders($store, true);
    } catch (Throwable) {
        return;
    }
    if (!is_array($rows)) {
        return;
    }
    $stamp = function_exists('flow_now') ? flow_now() : date('c');
    foreach ($rows as $rem) {
        if (!is_array($rem) || trim((string) ($rem['thread_id'] ?? '')) !== $tid) {
            continue;
        }
        if (trim((string) ($rem['completed_at'] ?? '')) !== '') {
            continue;
        }
        $id = (int) ($rem['id'] ?? 0);
        if ($id < 1 || !method_exists($store, 'saveReminder')) {
            continue;
        }
        try {
            $store->saveReminder($id, ['completed_at' => $stamp, 'updated_at' => $stamp]);
        } catch (Throwable) {
        }
    }
}

/** Öppnar bara ett ärende som skräpmarkeringen själv stängde. */
function flow_inkorg_spam_reopen(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_inkorg_thread_write') || !function_exists('flow_inkorg_thread_meta')) {
        return;
    }
    $meta = flow_inkorg_thread_meta($tid);
    if ((string) ($meta['spam_closed'] ?? '') !== '1') {
        return;
    }
    flow_inkorg_thread_write($tid, static function (array $t): array {
        if ((string) ($t['spam_closed'] ?? '') !== '1') {
            return $t;
        }
        $t['status'] = 'open';
        unset($t['spam_closed'], $t['closed_at']);
        $t['updated_at'] = date('c');

        return $t;
    });
}

/** @param array<string, mixed> $t */
function flow_inkorg_thread_is_spam(array $t): bool
{
    $labels = is_array($t['labels'] ?? null) ? $t['labels'] : [];
    $last = is_array($t['last'] ?? null) ? $t['last'] : [];
    if (is_array($last['labels'] ?? null)) {
        $labels = $last['labels'];
    }
    $type = function_exists('flow_inkorg_type_new')
        ? flow_inkorg_type_new((string) ($labels['type'] ?? ''))
        : (string) ($labels['type'] ?? '');

    return $type === 'Skräp';
}

/**
 * Label för ⋯-menyns skräpåtgärd: i skräp visas «Inte skräp» (inte_skrap), annars «Markera som skräp» (skrap).
 *
 * @param array<string, mixed> $t
 */
function flow_inkorg_flag_menu_label(array $t): string
{
    return flow_inkorg_thread_is_spam($t) ? 'inte_skrap' : 'skrap';
}

/** @return list<string> */
function flow_inkorg_spam_repair_ids(): array
{
    $ids = [];
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    $pdo = $store instanceof FlowPdoInkorgStore ? $store->pdo() : null;
    foreach (flow_inkorg_threads() as $t) {
        if (!is_array($t) || !flow_inkorg_thread_is_spam($t)) {
            continue;
        }
        $tid = (string) ($t['id'] ?? '');
        if ($tid === '') {
            continue;
        }
        $open = (string) ($t['status'] ?? '') !== 'closed';
        $listOpen = false;
        if ($pdo instanceof PDO) {
            $col = flow_inbox_list_status($pdo, $tid);
            $listOpen = $col !== null && $col !== 'closed' && $col !== 'deleted';
        }
        if ($open || $listOpen) {
            $ids[] = $tid;
        }
    }

    return $ids;
}

/**
 * Torrkörning listar öppen skräp. Skrivning kräver confirm=CONFIRM. Skickar inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_spam_close_hook(array $input): array
{
    $dryIn = $input['dry'] ?? 1;
    $dry = !($dryIn === 0 || $dryIn === '0' || $dryIn === false);
    $ids = flow_inkorg_spam_repair_ids();
    if ($dry) {
        return ['ok' => true, 'dry' => 1, 'sent' => 0, 'threads' => $ids, 'count' => count($ids)];
    }
    if ((string) ($input['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'confirm', 'dry' => 0, 'sent' => 0];
    }
    foreach ($ids as $tid) {
        flow_inkorg_spam_finish($tid, 'repair');
    }

    return ['ok' => true, 'dry' => 0, 'sent' => 0, 'threads' => $ids, 'count' => count($ids)];
}

function flow_inkorg_list_refresh_thread(string $tid): void
{
    if ($tid === '' || !function_exists('flow_inkorg_pdo_store') || !function_exists('flow_inkorg_sql_refresh_thread')) {
        return;
    }
    $store = flow_inkorg_pdo_store();
    if (!$store instanceof FlowPdoInkorgStore) {
        return;
    }
    try {
        flow_inkorg_sql_refresh_thread($store, $tid);
    } catch (Throwable) {
    }
}

/** @return array<string, mixed>|null */
function flow_inkorg_example_for_message(string $messageId): ?array
{
    if ($messageId === '') {
        return null;
    }
    foreach (flow_inkorg_settings()['examples'] as $example) {
        if (is_array($example) && (string) ($example['message'] ?? '') === $messageId) {
            return $example;
        }
    }

    return null;
}
