<?php

declare(strict_types=1);

/**
 * Korrigeringar, granskning, ommärkning och panelval.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_correction_sql_add(string $line): bool
{
    if (!function_exists('flow_data_pdo') || !function_exists('flow_migrate_find') || !function_exists('flow_migrate_ensure') || !function_exists('flow_migrate_upsert')) {
        return false;
    }
    try {
        $pdo = flow_data_pdo();
        if (!$pdo instanceof PDO) {
            return false;
        }
        $module = flow_migrate_find('corrections');
        if (!is_array($module)) {
            return false;
        }
        flow_migrate_ensure($pdo, $module);
        flow_migrate_upsert($pdo, $module, [[
            'line_hash' => hash('sha256', $line),
            'line' => $line,
        ]]);

        return true;
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'korrigering');
        }
        unset($e);

        return false;
    }
}

/** @param array<string, mixed> $info */
function flow_inkorg_correction_line(array $msg, array $info): void
{
    $line = json_encode([
        'at' => date('c'),
        'id' => (string) ($msg['id'] ?? ''),
        'by' => (string) ($info['by'] ?? ''),
        'from' => (string) ($msg['from'] ?? ''),
        'subject' => (string) ($msg['subject'] ?? ''),
        'before' => $info['before'] ?? null,
        'after' => $info['after'] ?? null,
        'how' => (string) ($info['how'] ?? ''),
        'test' => !empty($msg['test']),
    ], JSON_UNESCAPED_UNICODE);
    if (!is_string($line)) {
        return;
    }
    flow_inkorg_correction_write($line);
}

function flow_inkorg_review_message(string $tid): ?array
{
    if ($tid === '') {
        return null;
    }
    foreach (array_reverse(flow_inkorg_messages()) as $msg) {
        if (!is_array($msg) || (string) ($msg['thread_id'] ?? $msg['id'] ?? '') !== $tid) {
            continue;
        }
        if (flow_inkorg_message_needs_review($msg)) {
            return $msg;
        }
    }

    return null;
}

/** @param array<string, mixed> $job */
function flow_inkorg_review_example(array $msg, array $job): void
{
    flow_inkorg_learn_enqueue([
        'kind' => 'review',
        'message' => (string) ($msg['id'] ?? ''),
        'from' => (string) ($msg['from'] ?? ''),
        'subject' => (string) ($msg['subject'] ?? ''),
        'body' => (string) ($msg['body'] ?? ''),
        'label' => (string) ($job['label'] ?? 'stängd'),
        'by' => (string) ($job['by'] ?? ''),
        'test' => !empty($msg['test']),
        'source' => (string) ($msg['source'] ?? ''),
        'type' => (string) ($job['type'] ?? ''),
        'product' => (string) ($job['product'] ?? ''),
        'intent' => (string) ($job['intent'] ?? ''),
        'seller' => (string) ($job['seller'] ?? ''),
        'closed' => !empty($job['closed']) ? 1 : 0,
    ]);
}

function flow_inkorg_review_closed(string $tid): void
{
    $msg = flow_inkorg_review_message($tid);
    if (!is_array($msg)) {
        return;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = (string) ($labels['type'] ?? '');
    $intent = trim((string) ($labels['intent'] ?? ''));
    if ($intent === '') {
        $intent = flow_inkorg_type_intent($type);
    }
    $product = flow_inkorg_thread_product_label($tid);
    $sellerId = (string) (flow_inkorg_thread_meta($tid)['assignee'] ?? '');
    $seller = (string) (flow_inkorg_staff()[$sellerId] ?? '');
    $by = flow_inkorg_me();
    flow_inkorg_correction_line($msg, [
        'how' => 'close',
        'by' => $by,
        'before' => $labels,
        'after' => ['status' => 'closed', 'type' => $type, 'product' => $product, 'intent' => $intent, 'seller' => $seller],
    ]);
    flow_inkorg_review_example($msg, [
        'label' => $type !== '' ? 'typ:' . $type : 'stängd',
        'by' => $by,
        'type' => $type,
        'product' => $product,
        'intent' => $intent,
        'seller' => $seller,
        'closed' => 1,
    ]);
}

function flow_inkorg_review_assigned(string $tid, string $person): void
{
    $msg = flow_inkorg_review_message($tid);
    if (!is_array($msg)) {
        return;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = (string) ($labels['type'] ?? '');
    $intent = trim((string) ($labels['intent'] ?? ''));
    if ($intent === '') {
        $intent = flow_inkorg_type_intent($type);
    }
    $product = flow_inkorg_thread_product_label($tid);
    $seller = (string) (flow_inkorg_staff()[$person] ?? $person);
    $by = flow_inkorg_me();
    flow_inkorg_correction_line($msg, [
        'how' => 'seller',
        'by' => $by,
        'before' => $labels,
        'after' => ['seller' => $seller, 'type' => $type, 'product' => $product, 'intent' => $intent],
    ]);
    flow_inkorg_review_example($msg, [
        'label' => $type !== '' ? 'typ:' . $type : 'säljare',
        'by' => $by,
        'type' => $type,
        'product' => $product,
        'intent' => $intent,
        'seller' => $seller,
    ]);
}

/** Manuell Service lärs som övriga typer. Ärendevyn kräver lär-toasten. */
function flow_inkorg_service_skips_learn(string $type): bool
{
    unset($type);

    return false;
}

function flow_inkorg_relabel(string $id, array $in, string $by): array
{
    flow_inkorg_history_locked(flow_inkorg_message_thread($id));
    $type = flow_inkorg_type_new((string) ($in['type'] ?? ''));
    $prior = flow_inkorg_get($id);
    if ($type === 'Ny lead' && is_array($prior) && flow_inkorg_form_is_existing_support($prior)) {
        $type = 'Kräver åtgärd från oss';
    }
    if (!in_array($type, flow_inkorg_type_store_list(), true)) {
        throw new InvalidArgumentException('Välj typ.');
    }
    $action = flow_inkorg_derived_action($type);
    $prio = flow_inkorg_default_priority($type);
    $before = null;
    $row = flow_inkorg_update($id, function (array $m) use ($type, $action, $prio, $by, &$before) {
        $before = $m['labels'] ?? [];
        $labels = ['type' => $type, 'action' => $action, 'priority' => $prio, 'confidence' => 100,
            'source' => 'manual', 'reason' => 'Ändrad av ' . $by, 'needs_review' => false];
        $priorType = flow_inkorg_type_new((string) (is_array($before) ? ($before['type'] ?? '') : ''));
        if ($type === 'Ny lead' && is_array($before)) {
            $keptOffer = trim((string) ($before['offer'] ?? ''));
            $keptProduct = trim((string) ($before['product'] ?? ''));
            $knownProduct = false;
            if (function_exists('flow_inkorg_force_offer')) {
                $knownProduct = flow_inkorg_force_offer($keptOffer) !== '' || flow_inkorg_force_offer($keptProduct) !== '';
            } elseif (function_exists('flow_auto_offer_is')) {
                $knownProduct = flow_auto_offer_is($keptOffer) || flow_auto_offer_is($keptProduct);
            }
            if ($priorType === 'Ny lead' || $knownProduct) {
                foreach (['offer', 'product', 'intent'] as $keep) {
                    $kept = trim((string) ($before[$keep] ?? ''));
                    if ($kept !== '') {
                        $labels[$keep] = $before[$keep];
                    }
                }
            }
        }
        $m['labels'] = $labels;
        return $m;
    });
    if ($row === null) {
        throw new InvalidArgumentException('Mejlet finns inte.');
    }
    $skipLearn = flow_inkorg_service_skips_learn($type);
    if ($skipLearn) {
        unset($GLOBALS['_FLOW_INKORG_LEARN']);
    } else {
        flow_inkorg_correction_line($row, [
            'how' => 'relabel',
            'by' => $by,
            'before' => $before,
            'after' => $row['labels'],
        ]);
    }
    flow_inkorg_list_refresh_thread((string) ($row['thread_id'] ?? $id));
    if (!$skipLearn && (string) ($before['type'] ?? '') !== $type) {
        $mid = (string) ($row['id'] ?? $id);
        $replaced = flow_inkorg_example_for_message($mid);
        $tidLearn = (string) ($row['thread_id'] ?? $id);
        $sellerId = (string) (flow_inkorg_thread_meta($tidLearn)['assignee'] ?? '');
        $queued = flow_inkorg_learn_enqueue([
            'kind' => 'type',
            'message' => $mid,
            'from' => (string) ($row['from'] ?? ''),
            'subject' => (string) ($row['subject'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'label' => 'typ:' . $type,
            'by' => $by,
            'test' => !empty($row['test']),
            'source' => (string) ($row['source'] ?? ''),
            'type' => $type,
            'intent' => flow_inkorg_type_intent($type),
            'product' => flow_inkorg_thread_product_label($tidLearn),
            'seller' => (string) (flow_inkorg_staff()[$sellerId] ?? ''),
        ]);
        try {
            flow_inkorg_facit_remember($row, $type);
        } catch (Throwable $e) {
            // Typen är redan sparad; facit är bara en bonus.
        }
        $GLOBALS['_FLOW_INKORG_LEARN'] = [
            'kind' => 'type',
            'thread' => (string) ($row['thread_id'] ?? $id),
            'message' => $id,
            'labels' => is_array($before) ? $before : [],
            'example_before' => $replaced,
            'example_added' => (string) ($queued['id'] ?? ''),
        ];
    }
    if (is_array($prior) && flow_inkorg_form_is_existing_support($prior) && (string) ($row['labels']['type'] ?? '') === 'Support' && function_exists('flow_inkorg_support_act') && function_exists('flow_auto_thread_by_id')) {
        $tid = (string) ($row['thread_id'] ?? $row['id'] ?? '');
        $thread = flow_auto_thread_by_id($tid);
        if (is_array($thread)) {
            try {
                flow_inkorg_support_act($thread, $row);
            } catch (Throwable) {
            }
        }
    }
    $priorType = flow_inkorg_type_new((string) (is_array($before) ? ($before['type'] ?? '') : ''));
    if ($type === 'Ny lead' && $priorType !== 'Ny lead' && function_exists('flow_inkorg_relabel_offer_apply')) {
        try {
            flow_inkorg_relabel_offer_apply((string) ($row['thread_id'] ?? $row['id'] ?? $id));
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('offert', $e->getMessage());
            }
        }
    }
    $relabelTid = (string) ($row['thread_id'] ?? $id);
    if ($type === 'Skräp') {
        flow_inkorg_spam_finish($relabelTid, 'relabel');
    } else {
        flow_inkorg_spam_reopen($relabelTid);
    }
    return $row;
}

/** Ett val i kontaktpanelen. Produktnycklarna kan få offert. Övriga sparas bara. */
function flow_inkorg_panel_choices(): array
{
    return [
        'sol' => ['label' => 'Solceller', 'type' => 'Ny lead', 'tag' => 'sol', 'offer' => 'sol', 'product' => true],
        'batteri' => ['label' => 'Batteri', 'type' => 'Ny lead', 'tag' => 'batteri', 'offer' => 'batteri', 'product' => true],
        'elbilsladdare' => ['label' => 'Elbilsladdare', 'type' => 'Ny lead', 'tag' => 'elbilsladdare', 'offer' => 'laddbox', 'product' => true],
        'service' => ['label' => 'Service', 'type' => 'Service', 'tag' => '', 'offer' => '', 'product' => false],
        'information' => ['label' => 'Information', 'type' => 'Information', 'tag' => '', 'offer' => '', 'product' => false],
        'spam' => ['label' => 'Spam', 'type' => 'Skräp', 'tag' => '', 'offer' => '', 'product' => false],
    ];
}

function flow_inkorg_panel_choice_of(array $thread): string
{
    $choices = flow_inkorg_panel_choices();
    $stored = trim((string) ($thread['panel_choice'] ?? ''));
    if (isset($choices[$stored])) {
        return $stored;
    }
    $labels = (array) ($thread['labels'] ?? []);
    $last = $thread['last'] ?? null;
    if (is_array($last) && is_array($last['labels'] ?? null)) {
        $labels = (array) $last['labels'];
    }
    $fromLabel = trim((string) ($labels['panel_choice'] ?? ''));
    if (isset($choices[$fromLabel])) {
        return $fromLabel;
    }
    $type = flow_inkorg_type_new(trim((string) ($labels['type'] ?? '')));
    if ($type === 'Service') {
        return 'service';
    }
    if ($type === 'Information') {
        return 'information';
    }
    if ($type === 'Skräp') {
        return 'spam';
    }
    $tags = array_map('strval', (array) ($thread['tags'] ?? []));
    foreach (['sol', 'batteri', 'elbilsladdare'] as $tag) {
        if (in_array($tag, $tags, true)) {
            return $tag;
        }
    }
    $offer = function_exists('flow_inkorg_force_offer')
        ? flow_inkorg_force_offer((string) ($labels['offer'] ?? $labels['product'] ?? ''))
        : '';

    return match ($offer) {
        'sol', 'sol+batteri' => 'sol',
        'batteri' => 'batteri',
        'laddbox' => 'elbilsladdare',
        default => '',
    };
}

/**
 * Sparar ett val. Skickar inget mejl och anropar ingen modell.
 * En produktklass (Ny lead + känd produkt) köar samma automatiska offert som ett inkommande lead.
 * Tick skickar den. Samma tråd köas inte två gånger.
 *
 * @return array{id:string,panel_choice:string,sent:int}
 */
function flow_inkorg_panel_choice_save(string $tid, string $choice, string $by): array
{
    $choices = flow_inkorg_panel_choices();
    if (!isset($choices[$choice])) {
        throw new InvalidArgumentException('Välj en klassning.');
    }
    $tid = trim($tid);
    if ($tid === '') {
        throw new InvalidArgumentException('Ärendet saknas.');
    }
    flow_inkorg_history_locked($tid);
    $spec = $choices[$choice];
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (!is_array($thread)) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
    $known = array_keys(flow_inkorg_tags());
    $productTags = ['sol', 'batteri', 'elbilsladdare'];
    $tags = [];
    foreach (array_map('strval', (array) ($thread['tags'] ?? [])) as $tag) {
        if (!in_array($tag, $productTags, true) && in_array($tag, $known, true)) {
            $tags[] = $tag;
        }
    }
    if ($spec['tag'] !== '' && in_array((string) $spec['tag'], $known, true)) {
        $tags[] = (string) $spec['tag'];
    }
    $tags = array_values(array_unique($tags));
    flow_inkorg_thread_write($tid, static function (array $t) use ($tags, $choice): array {
        $t['tags'] = $tags;
        $t['panel_choice'] = $choice;
        $t['updated_at'] = date('c');

        return $t;
    });
    $type = (string) $spec['type'];
    $msg = is_array($thread['last'] ?? null) ? $thread['last'] : [];
    $mid = trim((string) ($msg['id'] ?? ''));
    $updated = null;
    $beforeLabels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
    if ($mid !== '') {
        $updated = flow_inkorg_update($mid, static function (array $m) use ($type, $spec, $choice, $by): array {
            $labels = (array) ($m['labels'] ?? []);
            $labels['type'] = $type;
            $labels['action'] = flow_inkorg_derived_action($type);
            $labels['priority'] = flow_inkorg_default_priority($type);
            $labels['source'] = 'manual';
            $labels['confidence'] = 100;
            $labels['needs_review'] = false;
            $labels['reason'] = 'Klassad av ' . $by;
            $labels['panel_choice'] = $choice;
            if ((string) $spec['offer'] !== '') {
                $labels['offer'] = (string) $spec['offer'];
                $labels['intent'] = 'kop';
                $labels['product'] = (string) $spec['tag'];
            } else {
                $labels['offer'] = '';
                $labels['product'] = '';
                $labels['intent'] = flow_inkorg_type_intent($type);
            }
            $m['labels'] = $labels;

            return $m;
        });
    }
    if (is_array($updated) && (string) ($beforeLabels['type'] ?? '') !== $type && !flow_inkorg_service_skips_learn($type)) {
        flow_inkorg_correction_line($updated, [
            'how' => 'panel',
            'by' => $by,
            'before' => $beforeLabels,
            'after' => $updated['labels'] ?? [],
        ]);
        $sellerId = (string) (flow_inkorg_thread_meta($tid)['assignee'] ?? '');
        $queued = flow_inkorg_learn_enqueue([
            'kind' => 'type',
            'message' => $mid,
            'from' => (string) ($updated['from'] ?? ''),
            'subject' => (string) ($updated['subject'] ?? ''),
            'body' => (string) ($updated['body'] ?? ''),
            'label' => 'typ:' . $type,
            'by' => $by,
            'test' => !empty($updated['test']),
            'source' => (string) ($updated['source'] ?? ''),
            'type' => $type,
            'intent' => flow_inkorg_type_intent($type),
            'product' => flow_inkorg_thread_product_label($tid),
            'seller' => (string) (flow_inkorg_staff()[$sellerId] ?? ''),
        ]);
        flow_inkorg_learn_run($queued);
        $GLOBALS['_FLOW_INKORG_LEARN'] = [
            'kind' => 'type',
            'thread' => $tid,
            'message' => $mid,
            'labels' => $beforeLabels,
            'example_added' => (string) ($queued['id'] ?? ''),
        ];
    } elseif (flow_inkorg_service_skips_learn($type)) {
        unset($GLOBALS['_FLOW_INKORG_LEARN']);
    }
    if (function_exists('flow_inkorg_list_refresh_thread')) {
        flow_inkorg_list_refresh_thread($tid);
    }
    if ((string) $spec['offer'] !== '' && function_exists('flow_inkorg_relabel_offer_apply')) {
        try {
            flow_inkorg_relabel_offer_apply($tid);
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('offert', $e->getMessage());
            }
        }
    }
    if ($choice === 'spam') {
        flow_inkorg_spam_finish($tid, 'panel');
    } else {
        flow_inkorg_spam_reopen($tid);
    }

    return ['id' => $tid, 'panel_choice' => $choice, 'sent' => 0];
}

/** Produktvalet i kundkolumnen. Skriver etiketten och lär Grok. Skickar inget. */
function flow_inkorg_case_product_labels(string $tid, array $tags): void
{
    $map = ['sol' => 'sol', 'batteri' => 'batteri', 'elbilsladdare' => 'laddbox'];
    $names = ['sol' => 'Sol', 'batteri' => 'Batteri', 'elbilsladdare' => 'Elbilsladdare'];
    $tag = '';
    $offer = '';
    foreach ($map as $id => $off) {
        if (in_array($id, array_map('strval', $tags), true)) {
            $tag = $id;
            $offer = $off;
            break;
        }
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $msg = is_array($thread) && is_array($thread['last'] ?? null) ? $thread['last'] : [];
    $mid = trim((string) ($msg['id'] ?? ''));
    $beforeTag = trim((string) (is_array($msg['labels'] ?? null) ? ($msg['labels']['product'] ?? '') : ''));
    if ($mid !== '') {
        flow_inkorg_update($mid, static function (array $m) use ($tag, $offer, $names): array {
            $labels = (array) ($m['labels'] ?? []);
            $labels['product'] = $tag;
            $labels['offer'] = $offer;
            $labels['source'] = 'manual';
            $case = is_array($labels['case_class'] ?? null) ? $labels['case_class'] : [];
            $case['primary_product'] = $tag !== '' ? ($names[$tag] ?? $tag) : '';
            $labels['case_class'] = $case;
            $m['labels'] = $labels;

            return $m;
        });
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($tag): array {
        $t['panel_choice'] = $tag;

        return $t;
    });
    if ($tag !== '' && $tag !== $beforeTag && function_exists('flow_inkorg_relabel_offer_apply')) {
        try {
            flow_inkorg_relabel_offer_apply($tid);
        } catch (Throwable $e) {
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('offert', $e->getMessage());
            }
        }
    }
    if ($tag !== '' && $tag !== $beforeTag && $mid !== '') {
        $fresh = flow_inkorg_get($mid);
        if (is_array($fresh)) {
            $type = flow_inkorg_type_new((string) (($fresh['labels']['type'] ?? '')));
            $sellerId = (string) (flow_inkorg_thread_meta($tid)['assignee'] ?? '');
            if (!flow_inkorg_service_skips_learn($type)) {
            flow_inkorg_learn_enqueue([
                'kind' => 'type',
                'message' => $mid,
                'from' => (string) ($fresh['from'] ?? ''),
                'subject' => (string) ($fresh['subject'] ?? ''),
                'body' => (string) ($fresh['body'] ?? ''),
                'label' => $type !== '' ? 'typ:' . $type : 'produkt:' . $tag,
                'by' => flow_inkorg_me(),
                'test' => !empty($fresh['test']),
                'source' => (string) ($fresh['source'] ?? ''),
                'type' => $type,
                'intent' => flow_inkorg_type_intent($type),
                'product' => flow_inkorg_thread_product_label($tid),
                'seller' => (string) (flow_inkorg_staff()[$sellerId] ?? ''),
            ]);
            }
        }
    }
}
