<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, flödesstatus för Inkorgen och xAI-probe.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Gränserna FLOW_CLASSIFY_RETRY_SINCE och FLOW_CLASSIFY_TIMEOUT_SINCE som ren läsning. Ingen import,
 * inget lås och ingen skrivning: sidoraden läses om den är importerad, annars filen. 0 när nyckeln saknas.
 *
 * @return array{retry: int, timeout: int}
 */
function flow_inbox_classify_status_since(): array
{
    $doc = [];
    try {
        $read = false;
        if (function_exists('flow_inkorg_side_sql') && flow_inkorg_side_sql() && function_exists('flow_inkorg_side_pdo') && class_exists('SideRepository')) {
            $pdo = flow_inkorg_side_pdo();
            $row = $pdo instanceof PDO ? SideRepository::on($pdo)->row('settings.json') : null;
            if ($row !== null && $row['imported'] === 1) {
                $decoded = json_decode($row['payload'], true);
                $doc = is_array($decoded) ? $decoded : [];
                $read = true;
            }
        }
        $path = function_exists('flow_data_dir') ? flow_data_dir() . '/inkorg/settings.json' : '';
        if (!$read && $path !== '' && is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            $doc = is_array($decoded) ? $decoded : [];
        }
    } catch (Throwable) {
        $doc = [];
    }
    $ts = static function (mixed $raw): int {
        return is_numeric($raw) ? max(0, (int) $raw) : (int) (strtotime((string) $raw) ?: 0);
    };

    return ['retry' => $ts($doc['FLOW_CLASSIFY_RETRY_SINCE'] ?? ''), 'timeout' => $ts($doc['FLOW_CLASSIFY_TIMEOUT_SINCE'] ?? '')];
}

/**
 * Hook inbox.classify_status. Bara läsning: siffror och korta koder, aldrig mejltext, adresser,
 * namn eller tråd-id. Hooken skriver inget själv och anropar varken xAI eller Graph. Den öppnar
 * inkorgens SQL-butik (`flow_inkorg_sql_store_live()`) som övriga inkorgshookar: på en databas där
 * butiken aldrig öppnats importeras `settings.json` då en gång till `inkorg_side_doc` (på live redan gjort). Läser högst 400 Oklassade meddelanden med en avgränsad fråga,
 * trådarnas val i en batch och gränserna en gång. `eligible` är det flow_auto_classify_requeue_failed
 * skulle köa av de lästa. Bara typen Oklassad eller tom typ räknas.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_classify_status(array $in): array
{
    unset($in);
    $now = flow_auto_classify_clock();
    $queue = [];
    try {
        $doc = function_exists('flow_remain_doc_get') ? flow_remain_doc_get('classify_pending') : null;
        $queue = is_array($doc) && is_array($doc['items'] ?? null) ? $doc['items'] : [];
    } catch (Throwable) {
    }
    $due = 0;
    foreach ($queue as $item) {
        if ((int) (is_array($item) ? ($item['next_at'] ?? 0) : 0) <= $now) {
            $due++;
        }
    }
    $backoffUntil = 0;
    $streak = 0;
    $pdo = null;
    try {
        $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
        if ($pdo instanceof PDO && function_exists('flow_mail_queue_repo')) {
            $repo = flow_mail_queue_repo($pdo);
            $backoffUntil = (int) $repo->stateGet('classify_xai_backoff_until');
            $streak = (int) $repo->stateGet('classify_xai_timeout_streak');
        }
    } catch (Throwable) {
    }
    $since = flow_inbox_classify_status_since();
    $out = [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'pending' => count($queue),
        'pending_due' => $due,
        'backoff_left_s' => max(0, $backoffUntil - $now),
        'timeout_streak' => max(0, $streak),
        'retry_since_age_s' => $since['retry'] > 0 ? max(0, $now - $since['retry']) : -1,
        'unclassified' => 0,
        'in_queue' => 0,
        'capped' => 0,
        'exhausted' => 0,
        'hand_sorted' => 0,
        'no_error_label' => 0,
        'out_of_window' => 0,
        'not_queueable' => 0,
        'timeout_label' => 0,
        'real_attempt_not_lead' => 0,
        'eligible' => 0,
    ];
    $msgs = [];
    $store = null;
    try {
        $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
        if ($store instanceof FlowPdoInkorgStore) {
            if (!function_exists('flow_inbox_messages')) {
                require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
            }
            $msgs = flow_inbox_messages($store->pdo())->unclassifiedRows(400);
        } elseif (function_exists('flow_inkorg_messages')) {
            foreach (flow_inkorg_messages() as $msg) {
                $type = is_array($msg) ? trim((string) ($msg['labels']['type'] ?? '')) : 'x';
                if ($type === '' || $type === 'Oklassad') {
                    $msgs[] = $msg;
                }
                if (count($msgs) >= 400) {
                    break;
                }
            }
        }
    } catch (Throwable) {
        $msgs = [];
    }
    $hand = [];
    $tids = [];
    foreach ($msgs as $msg) {
        $tid = trim((string) ($msg['thread_id'] ?? ''));
        if ($tid !== '') {
            $tids[$tid] = true;
        }
    }
    $tids = array_map('strval', array_keys($tids));
    // Minnet sätts bara i SQL-läge. I JSON-läge läser flow_auto_classify_hand_sorted tråden själv.
    if ($tids !== [] && $store instanceof FlowPdoInkorgStore) {
        foreach ($tids as $tid) {
            $hand[$tid] = false;
        }
        try {
            foreach ($store->threadsByIds($tids) as $tid => $meta) {
                if (is_array($meta) && (trim((string) ($meta['panel_choice'] ?? '')) !== '' || !empty($meta['offer_manual']))) {
                    $hand[(string) $tid] = true;
                }
            }
        } catch (Throwable) {
        }
        try {
            $ostore = function_exists('flow_store') ? flow_store() : null;
            foreach ($ostore instanceof FlowPdoStore ? InboxRestRepository::threadOverrideManualIds($ostore->pdo(), $tids) : [] as $tid) {
                $hand[$tid] = true;
            }
        } catch (Throwable) {
        }
    }
    $GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO'] = ['retry' => $since['retry'], 'timeout' => $since['timeout'], 'hand' => $hand];
    try {
        foreach ($msgs as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $labels = (array) ($msg['labels'] ?? []);
            $queued = isset($queue[(string) ($msg['id'] ?? '')]);
            $capped = flow_auto_classify_timeout_capped($labels);
            $exhausted = flow_auto_classify_exhausted($labels);
            $handSorted = flow_auto_classify_hand_sorted($msg);
            $out['unclassified']++;
            $out['in_queue'] += $queued ? 1 : 0;
            $out['capped'] += $capped ? 1 : 0;
            $out['exhausted'] += $exhausted ? 1 : 0;
            $out['hand_sorted'] += $handSorted ? 1 : 0;
            if (!flow_auto_classify_failed($labels)) {
                $out['no_error_label']++;
                continue;
            }
            $timeout = flow_auto_classify_timeout($labels);
            $out['timeout_label'] += $timeout ? 1 : 0;
            $queueable = flow_auto_classify_queueable($msg);
            if (!$queueable && !flow_auto_classify_placeholder($labels) && !$timeout && !flow_auto_classify_imported_information($msg) && !flow_auto_classify_worth($msg)) {
                $out['real_attempt_not_lead']++;
            }
            $inWindow = flow_auto_classify_retry_in_window($msg, $queued);
            if (!$inWindow) {
                $out['out_of_window']++;
            }
            if ($queued || $capped) {
                continue;
            }
            $template = function_exists('flow_lead_classify_timeout_retry') && flow_lead_classify_timeout_retry($msg);
            if ($template || ($inWindow && !$exhausted && !$handSorted && $queueable)) {
                $out['eligible']++;
            } elseif ($inWindow && !$exhausted && !$handSorted) {
                $out['not_queueable']++;
            }
        }
    } finally {
        unset($GLOBALS['_FLOW_CLASSIFY_STATUS_MEMO']);
    }

    return $out;
}

/**
 * Kort orsakskod för en offert som inte gick ut. Läser fri text (auto_quote_manual.why eller
 * köradens reason) och ger en kod ur en fast lista, aldrig själva texten.
 */
function flow_inbox_flow_hold_code(string $why): string
{
    $why = mb_strtolower(trim($why));
    if ($why === '') {
        return 'other_hold';
    }
    if ($why === 'transport') {
        return 'transport';
    }
    // Ordningen avgör: smalare nålar först. Texterna är de som koden sparar (auto_quote_manual.why,
    // auto_skip.why, köradens reason). Okänd text blir other_hold.
    $map = [
        'classify_failed' => ['klassningen misslyckades'],
        'send_failed' => ['utskicket misslyckades'],
        'history_unread' => ['kunde inte läsas', 'kunde inte läsa', 'history_unread'],
        'already_mailed' => ['redan mailad', '30 dagar'],
        'question_sent' => ['frågan är redan'],
        'already_quoted' => ['offert skickad de senaste', 'automatisk offert de senaste', 'redan offert', 'offert finns redan', 'redan skickad'],
        'time_budget_cap' => ['tidsgrans_cap'],
        'time_budget' => ['tidsbudget', 'tidsgrans', 'tidsgräns', 'timeout'],
        'uncertain' => ['osäker', 'sent_uncertain'],
        'send_off' => ['utskicket är av', 'offertutskick är av', 'är inte påslagen', 'pausar utskick'],
        'customer_question' => ['kunden har frågor'],
        'own_mailbox' => ['egen brevlåda'],
        'region' => ['bolaget hanteras', 'filial', 'region', 'adress är i skåne'],
        'import_hold' => ['importerat', 'sammanslagning', 'ingen automatik', 'omklassning'],
        'no_template' => ['mall eller pdf saknas', 'pdf saknas', 'mall saknas', 'ingen offertmall', 'solmallen'],
        'no_product' => ['offertprodukt', 'okänd produkt'],
        // «kundadressen har samma domän som säljaren»: en adress finns men spärras, inte saknad mejl.
        'same_domain' => ['samma domän'],
        'no_email' => ['kundadress', 'e-post'],
        'max_attempts' => ['max_attempts', 'transport_cap'],
        'prior_case' => ['tidigare ärende'],
        'needs_review' => ['behöver granskas'],
        'company_call' => ['brf/företag'],
        'no_rule_price' => ['svarsreglerna', 'qa-regler'],
        'no_mailbox' => ['personbrevlåda'],
        'bad_recipient' => ['mottagaren'],
        'same_product' => ['offert på samma produkt'],
        // Köns reservorsak (flow_quote_outbox_alert_cause) och felloggens «orsak transport». Bara «orsak transport»,
        // så fri text med ordet transport i annat sammanhang inte stjäls. Exakt «transport» tas före loopen.
        'transport' => ['orsak transport'],
    ];
    foreach ($map as $code => $needles) {
        foreach ($needles as $needle) {
            if (str_contains($why, $needle)) {
                return $code;
            }
        }
    }

    return 'other_hold';
}

/**
 * Hook inbox.flow_status. Bara läsning: siffror och korta koder om hur inkorgen flödar, aldrig
 * ämne, avsändare, adresser, namn eller tråd-id. Läser inkorgens listrader (högst 500 öppna och 500
 * från senaste 7 dygnen, två frågor; rows_capped och recent_capped säger om taket nåddes), påminnelser och offertkö i en batch per tabell. Ingen
 * ensure, inget lås, ingen skrivning och inget anrop till Graph, xAI eller Help Scout.
 * Inkorgens SQL-butik öppnas som i inbox.classify_status. Påminnelse räknas via reminders.thread_id eller kontakten (contact_id) på listraden.
 * Åldrar räknas från listradens senaste mejl (öppna) och från första mejlet (leads).
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_flow_status(array $in): array
{
    // step=leads (leads2, leads3 …): bara raderna för leads utan skickad offert, åtta per sida, se flow_inbox_flow_lead_rows.
    $page = preg_match('/^leads([1-9]?)$/', strtolower(trim((string) ($in['step'] ?? ''))), $pm) === 1 ? max(1, (int) $pm[1]) : 0;
    $sample = (string) ($in['sample'] ?? '');
    // step=formaudit (formaudit2 …): formulärleads 7 dygn, fem rader per sida, se flow_inbox_flow_form_audit.
    $audit = preg_match('/^formaudit(\d{0,2})$/', strtolower(trim((string) ($in['step'] ?? ''))), $fm) === 1 ? max(1, (int) $fm[1]) : 0;
    // step=offertlogg (offertlogg2 …): bara offertloggens siffror och tio rader per sida, se flow_inbox_flow_offert_logg.
    if (preg_match('/^offertlogg([1-9]?)$/', strtolower(trim((string) ($in['step'] ?? ''))), $om) === 1) {
        return ['ok' => true, 'read_only' => true, 'sent' => 0, 'would_send' => false, 'offert_logg' => flow_inbox_flow_offert_logg(flow_auto_classify_clock(), max(1, (int) $om[1]))];
    }
    unset($in);
    $limit = 500;
    $windowDays = 7;
    $now = flow_auto_classify_clock();
    $since = $now - $windowDays * 86400;
    $out = ['ok' => true, 'read_only' => true, 'sent' => 0, 'would_send' => false, 'window_days' => $windowDays, 'row_limit' => $limit, 'rows_capped' => false, 'recent_capped' => false];
    $store = null;
    try {
        $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    } catch (Throwable) {
        $store = null;
    }
    if (!$store instanceof FlowPdoInkorgStore) {
        return ['ok' => false, 'error' => 'inkorg_not_sql'] + $out;
    }
    try {
        if (!function_exists('flow_inbox_threads')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
        }
        $read = flow_inbox_threads($store->pdo())->flowStatusRows(gmdate('c', $since - 86400), $limit);
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'list_unreadable'] + $out;
    }
    $out['rows_capped'] = count($read['open']) > $limit;
    $out['recent_capped'] = count($read['recent']) > $limit;
    $rows = [];
    foreach (array_merge(array_slice($read['open'], 0, $limit), array_slice($read['recent'], 0, $limit)) as $dbRow) {
        $id = (string) ($dbRow['id'] ?? '');
        if ($id === '' || isset($rows[$id])) {
            continue;
        }
        $row = json_decode((string) ($dbRow['row_json'] ?? ''), true);
        $listStatus = (string) ($dbRow['list_status'] ?? '');
        if (!is_array($row) || $listStatus === 'deleted' || !empty($row['deleted']) || !empty($row['test_lead'])) {
            continue;
        }
        $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
        $first = is_array($row['first'] ?? null) ? $row['first'] : [];
        $firstLabels = is_array($first['labels'] ?? null) ? $first['labels'] : [];
        $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new(trim((string) ($labels['type'] ?? ''))) : trim((string) ($labels['type'] ?? ''));
        $leadLabel = (string) ($labels['lead'] ?? $firstLabels['lead'] ?? '');
        $listAt = (int) (strtotime((string) ($dbRow['list_at'] ?? '')) ?: 0);
        $arrived = (int) (strtotime((string) ($first['received_at'] ?? $first['date'] ?? '')) ?: $listAt);
        $rows[$id] = [
            'status' => $listStatus,
            'open' => !function_exists('flow_inkorg_status_face') || flow_inkorg_status_face($listStatus) === 'open',
            'face' => function_exists('flow_inkorg_status_face') ? flow_inkorg_status_face($listStatus) : 'open',
            'contact' => trim((string) ($row['contact_id'] ?? '')),
            'class' => match (true) {
                $type === '' || $type === 'Oklassad' => 'unclassified',
                $type === 'Ny lead' => 'lead',
                $type === 'Skräp' => 'spam',
                $type === 'Information' || $type === 'Order' => 'information',
                $type === 'Kräver åtgärd från oss' => 'action',
                default => 'other',
            },
            'company' => in_array((string) ($dbRow['company'] ?? ''), flow_company_scan_ids(), true) ? (string) $dbRow['company'] : 'other',
            'list_at' => $listAt,
            'arrived' => $arrived,
            'is_lead' => $type === 'Ny lead' || ($leadLabel === 'kopt' && !in_array($type, ['Skräp', 'Information'], true)),
            'mark' => is_array($row['quote_sent'] ?? null) ? $row['quote_sent'] : [],
            'why' => trim((string) (($row['auto_quote_manual']['why'] ?? '') ?: ($row['auto_skip']['why'] ?? ''))),
        ];
        if ($page > 0 || $audit > 0) {
            $lead = is_array($row['lead_customer'] ?? null) ? $row['lead_customer'] : [];
            $rows[$id] += [
                'subject' => (string) ($first['subject'] ?? ''),
                'offer' => (string) ($labels['offer'] ?? ''),
                'source' => (string) ($labels['source'] ?? $firstLabels['source'] ?? ''),
                'kopt' => $leadLabel === 'kopt',
                'text' => implode(' ', array_filter(array_merge([(string) ($first['subject'] ?? ''), (string) ($first['from_name'] ?? ''), (string) ($row['customer_name'] ?? '')], array_values($lead)), 'is_string')),
            ];
        }
    }
    $age = static fn (int $at): int => $at > 0 ? max(0, $now - $at) : -1;
    // Öppen som i appens lista: Väntar på kund visas Stängd, väntar på leverantör Parkerad.
    $open = ['total' => 0, 'older_1h' => 0, 'older_24h' => 0, 'waiting_customer' => 0, 'parked' => 0];
    foreach (['unclassified', 'lead', 'spam', 'information', 'action', 'other'] as $key) {
        $open['type_' . $key] = 0;
    }
    foreach (['hq', 'branch', 'other'] as $key) {
        $open['company_' . $key] = 0;
    }
    $open['waiting_customer'] = (int) ($read['waiting']['waiting_customer'] ?? 0);
    $open['parked'] = (int) ($read['waiting']['waiting_supplier'] ?? 0);
    $spam = ['total' => 0, 'older_1h' => 0, 'older_24h' => 0, 'oldest_min' => -1];
    $leads = [];
    foreach ($rows as $id => $r) {
        if ($r['open']) {
            $secs = $age($r['list_at']);
            $open['total']++;
            $open['type_' . $r['class']]++;
            $open['company_' . $r['company']]++;
            $open['older_1h'] += $secs > 3600 ? 1 : 0;
            $open['older_24h'] += $secs > 86400 ? 1 : 0;
            if ($r['class'] === 'spam') {
                $spam['total']++;
                $spam['older_1h'] += $secs > 3600 ? 1 : 0;
                $spam['older_24h'] += $secs > 86400 ? 1 : 0;
                $spam['oldest_min'] = max($spam['oldest_min'], intdiv(max(0, $secs), 60));
            }
        }
        if ($r['is_lead'] && $r['arrived'] >= $since) {
            $leads[(string) $id] = $r;
        }
    }
    $out['inbox_open'] = $open;
    $out['spam_open'] = $spam;

    // Påminnelser och offertkö för leads, en batch per tabell.
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    $tids = array_map('strval', array_keys($leads));
    $withReminder = [];
    $withReminderContact = [];
    $outbox = [];
    if ($pdo instanceof PDO && $tids !== []) {
        try {
            if (!class_exists('ReminderRepository')) {
                require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
            }
            foreach (array_chunk($tids, 200) as $chunk) {
                $stmt = ReminderRepository::prepare($pdo, 're549f7b3c7', implode(',', array_fill(0, count($chunk), '?')) . ')');
                $stmt->execute(array_merge([flow_tenant_param()], $chunk));
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rem) {
                    $withReminder[(string) ($rem['thread_id'] ?? '')] = true;
                }
            }
            // Återkommande kund: påminnelsen kan sitta på ett annat tråd-id men samma kontakt.
            $cids = array_values(array_unique(array_filter(array_map(static fn (array $r): string => (string) $r['contact'], $leads))));
            foreach (array_chunk($cids, 200) as $chunk) {
                $stmt = $pdo->prepare('SELECT contact_id ' . flow_reminder_sql('ra3dd91c2b2') . implode(',', array_fill(0, count($chunk), '?')) . ') AND id > 0');
                $stmt->execute(array_merge([flow_tenant_param()], $chunk));
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
                    $withReminderContact[(string) $cid] = true;
                }
            }
        } catch (Throwable) {
            $out['reminders_readable'] = false;
        }
        try {
            if (!class_exists('QuoteRepository')) {
                require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
            }
            foreach (QuoteRepository::on($pdo)->selectRowsForThreads($tids) as $q) {
                $outbox[(string) ($q['thread_id'] ?? '')][] = $q;
            }
        } catch (Throwable) {
            $out['outbox_readable'] = false;
        }
    }
    $stat = ['total' => count($leads), 'open_now' => 0, 'with_reminder' => 0, 'without_reminder' => 0, 'quote_sent' => 0, 'quote_queued' => 0, 'quote_uncertain' => 0, 'quote_held' => 0, 'no_quote_no_reason' => 0, 'no_quote_oldest_min' => -1, 'no_reason_oldest_min' => -1];
    $held = [];
    $unsent = [];
    foreach ($leads as $tid => $r) {
        $stat['open_now'] += $r['open'] ? 1 : 0;
        if (isset($withReminder[(string) $tid]) || ($r['contact'] !== '' && isset($withReminderContact[$r['contact']]))) {
            $stat['with_reminder']++;
        } else {
            $stat['without_reminder']++;
        }
        $statuses = [];
        $outReason = '';
        foreach ($outbox[(string) $tid] ?? [] as $q) {
            $st = (string) ($q['status'] ?? '');
            $statuses[$st] = true;
            if (!flow_quote_outbox_mail_done($st) && ($st === 'held' || $st === 'skipped') && $outReason === '') {
                $outReason = (string) ($q['reason'] ?? '');
            }
        }
        $tier = function_exists('flow_inkorg_quote_mark_tier') ? flow_inkorg_quote_mark_tier($r['mark']) : 'no';
        $mailDone = false;
        foreach (array_keys($statuses) as $st) {
            $mailDone = $mailDone || flow_quote_outbox_mail_done((string) $st);
        }
        // Skickat går före held/skipped: en gammal skipped-rad ändrar inte att offerten gick ut.
        if ($tier === 'yes' || $mailDone) {
            $stat['quote_sent']++;
            continue;
        }
        $minutes = intdiv(max(0, $now - $r['arrived']), 60);
        if (isset($statuses['pending']) || isset($statuses['retry']) || isset($statuses['sending']) || isset($statuses['waiting'])) {
            $stat['quote_queued']++;
            $unsent[(string) $tid] = ['state' => 'queued', 'code' => 'none'];
            continue;
        }
        $stat['no_quote_oldest_min'] = max($stat['no_quote_oldest_min'], $minutes);
        if ($tier === 'uncertain') {
            $stat['quote_uncertain']++;
            $unsent[(string) $tid] = ['state' => 'uncertain', 'code' => 'none'];
            continue;
        }
        $why = isset($statuses['held']) || isset($statuses['skipped']) ? $outReason : $r['why'];
        if ($why !== '' || isset($statuses['held']) || isset($statuses['skipped'])) {
            $code = flow_inbox_flow_hold_code($why);
            $held[$code] = ($held[$code] ?? 0) + 1;
            $stat['quote_held']++;
            $unsent[(string) $tid] = ['state' => 'held', 'code' => $code];
            continue;
        }
        $unsent[(string) $tid] = ['state' => 'none', 'code' => 'none'];
        $stat['no_quote_no_reason']++;
        $stat['no_reason_oldest_min'] = max($stat['no_reason_oldest_min'], $minutes);
    }
    ksort($held);
    $out['leads_7d'] = $stat + ['held_by_code' => $held];
    if ($page > 0 || $audit > 0) {
        unset($out['inbox_open'], $out['spam_open'], $out['leads_7d']);
        $withRem = [];
        foreach ($unsent as $tid => $u) {
            $withRem[$tid] = isset($withReminder[$tid]) || ($leads[$tid]['contact'] !== '' && isset($withReminderContact[$leads[$tid]['contact']]));
        }

        if ($audit > 0) {
            foreach ($leads as $tid => $r) {
                $withRem[$tid] = isset($withReminder[$tid]) || ($r['contact'] !== '' && isset($withReminderContact[$r['contact']]));
            }

            return $out + flow_inbox_flow_form_audit($store, $pdo instanceof PDO ? $pdo : null, $leads, $unsent, $withRem, $audit, $sample);
        }

        return $out + flow_inbox_flow_lead_rows($store, $pdo instanceof PDO ? $pdo : null, $leads, $unsent, $outbox, $withRem, $page, $sample);
    }

    // Offertkön. Ingen ensure: saknas tabellen blir siffrorna noll.
    $box = ['status_queued' => 0, 'status_sending' => 0, 'status_waiting' => 0, 'status_sent_24h' => 0, 'status_sent_total' => 0, 'status_failed' => 0, 'status_held' => 0, 'oldest_wait_min' => -1, 'table_ok' => false];
    if ($pdo instanceof PDO) {
        try {
            if (!class_exists('QuoteRepository')) {
                require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
            }
            $sum = QuoteRepository::on($pdo)->flowSummary($now - 86400);
            $oldest = 0;
            foreach ($sum['groups'] as $g) {
                $st = (string) ($g['status'] ?? '');
                $n = (int) ($g['n'] ?? 0);
                $box['status_queued'] += in_array($st, ['pending', 'retry'], true) ? $n : 0;
                $box['status_sending'] += $st === 'sending' ? $n : 0;
                $box['status_waiting'] += $st === 'waiting' ? $n : 0;
                $box['status_failed'] += $st === 'skipped' ? $n : 0;
                $box['status_sent_total'] += flow_quote_outbox_mail_done($st) ? $n : 0;
                $box['status_held'] += $st === 'held' ? $n : 0;
                $at = (int) ($g['oldest'] ?? 0);
                if (in_array($st, ['pending', 'retry', 'sending', 'waiting'], true) && $at > 0 && ($oldest === 0 || $at < $oldest)) {
                    $oldest = $at;
                }
            }
            $box['status_sent_24h'] = $sum['sent_since'];
            $box['oldest_wait_min'] = $oldest > 0 ? intdiv(max(0, $now - $oldest), 60) : -1;
            $box['table_ok'] = true;
        } catch (Throwable) {
        }
    }
    $out['quote_outbox'] = $box;
    $out['quote_queue'] = flow_inbox_flow_quote_queue($pdo instanceof PDO ? $pdo : null, $now);
    $out['offert_logg'] = flow_inbox_flow_offert_logg($now, 0);

    return $out;
}

/** Kod ur orsak: gemener, ':' '|' och blanksteg till '_', bara [a-z_], högst 32 tecken. Tom blir none. */
function flow_inbox_flow_logg_code(string $raw): string
{
    // Hela orsaken (även detaljen efter ':' och '|'), skiljetecken till '_', bara [a-z_], högst 32 tecken.
    $code = substr(trim((string) preg_replace('/_+/', '_', (string) preg_replace('/[^a-z_]/', '', (string) preg_replace('/[:|\s]+/', '_', strtolower(trim($raw))))), '_'), 0, 32);

    return $code === '' ? 'none' : $code;
}

/**
 * Offertloggen (tabellen offert_logg) de senaste 48 timmarna för inbox.flow_status. Bara läsning: ingen ensure, ingen DDL.
 * Utan sida (page 0) bara summorna; med sida N högst tio rader (nyast ändrad först). Aldrig adress, ärende-id eller ämne.
 *
 * @return array<string, mixed>
 */
function flow_inbox_flow_offert_logg(int $now, int $page): array
{
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_tenant_param')) {
        return ['is_readable' => false];
    }
    $tenant = flow_tenant_param();
    $since = $now - 48 * 3600;
    $out = ['is_readable' => true, 'since_h' => 48];
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $out['amne_col'] = in_array('amne', flow_inkorg_table_cols_existing($pdo, $driver, 'offert_logg', ['amne']), true) ? 1 : 0;
        $st = $pdo->prepare('SELECT lage, orsak FROM offert_logg WHERE tenant_id = ? AND andrad >= ?');
        $st->execute([$tenant, $since]);
        $lage = [];
        $orsak = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $l = 'lage_' . flow_inbox_flow_logg_code((string) $r['lage']);
            $lage[$l] = ($lage[$l] ?? 0) + 1;
            $o = 'orsak_' . flow_inbox_flow_logg_code((string) $r['orsak']);
            if (isset($orsak[$o]) || count($orsak) < 20) {
                $orsak[$o] = ($orsak[$o] ?? 0) + 1;
            }
        }
        $out['counts_by_lage'] = $lage;
        $out['counts_by_orsak'] = $orsak;
        if ($page > 0) {
            // Fasta SQL-strängar (SQL-regler avsnitt 8): sidan väljs i PHP ur högst 90 rader.
            $st = $pdo->prepare($out['amne_col'] === 1
                ? 'SELECT skapad, andrad, skickad, lage, orsak, forsok, vag, produkt, amne FROM offert_logg WHERE tenant_id = ? AND andrad >= ? ORDER BY andrad DESC, id DESC LIMIT 90'
                : 'SELECT skapad, andrad, skickad, lage, orsak, forsok, vag, produkt FROM offert_logg WHERE tenant_id = ? AND andrad >= ? ORDER BY andrad DESC, id DESC LIMIT 90');
            $st->execute([$tenant, $since]);
            $out['rows'] = [];
            foreach (array_slice($st->fetchAll(PDO::FETCH_ASSOC), ($page - 1) * 10, 10) as $r) {
                $row = [
                    'skapad_dhm' => (int) date('dHi', (int) $r['skapad']),
                    'andrad_dhm' => (int) date('dHi', (int) $r['andrad']),
                    'skickad_dhm' => (int) $r['skickad'] > 0 ? (int) date('dHi', (int) $r['skickad']) : 0,
                    'state' => preg_match('/^[a-z_]{1,32}$/', (string) $r['lage']) === 1 ? (string) $r['lage'] : 'other',
                    'reason_code' => flow_inbox_flow_logg_code((string) $r['orsak']),
                    'mode' => preg_match('/^[a-z_]{1,32}$/', (string) $r['vag']) === 1 ? (string) $r['vag'] : 'other',
                    'n_attempts' => (int) $r['forsok'],
                    'kind' => preg_match('/^[a-z_]{1,32}$/', (string) $r['produkt']) === 1 ? (string) $r['produkt'] : 'other',
                    'is_auto' => (string) $r['vag'] === 'auto',
                ];
                if ($out['amne_col'] === 1) {
                    $row['has_amne'] = trim((string) $r['amne']) !== '' ? 1 : 0;
                }
                $out['rows'][] = $row;
            }
        }
    } catch (Throwable) {
        return ['is_readable' => false];
    }

    return $out;
}

/**
 * Leads utan skickad offert, rad för rad, för inbox.flow_status med step=leads (sida 2: leads2 …). Bara läsning,
 * åtta rader per sida, äldst först. Aldrig namn, adress, ämne eller id: ankomst som dag+klockslag (day_hm, ddHHMM),
 * koder och antal. kind är formulärets sort ur ämnet (fast lista). hit_n pekar ut en rad utan att namnet lämnar servern:
 * sample är kommaseparerade sha256-prefix (10 hex) av ett gement ord (efternamn, gatunamn); hit_n är numret på det
 * prefix som träffar ett ord i radens ämne, namn eller kunduppgift, annars 0. reason_code för rader utan kö-rad läses
 * ur trådens auto_skip eller anteckningen «Offert skickades inte automatiskt» (listraden har inte auto_skip).
 * ev_*: köhändelser för tråden; ev_amb är händelser där ett mejl kan ha lämnat oss (osäker leverans, avbrott, graph 0).
 * t_*: millisekunder ur senaste tidsgrans-händelsen (var tiden tog slut).
 *
 * @param array<string, array<string, mixed>> $leads
 * @param array<string, array{state:string, code:string}> $unsent
 * @param array<string, list<array<string, mixed>>> $outbox
 * @param array<string, bool> $withReminder
 * @return array<string, mixed>
 */
function flow_inbox_flow_lead_rows(FlowPdoInkorgStore $store, ?PDO $pdo, array $leads, array $unsent, array $outbox, array $withReminder, int $page, string $sample): array
{
    $per = 6;
    $ids = array_map('strval', array_keys($unsent));
    usort($ids, static fn (string $a, string $b): int => [$leads[$a]['arrived'], $a] <=> [$leads[$b]['arrived'], $b]);
    $out = ['leads_n' => count($ids), 'page_n' => $page, 'lead_rows' => []];
    $ids = array_slice($ids, ($page - 1) * $per, $per);
    if ($ids === []) {
        return $out;
    }
    $metas = [];
    $msgs = [];
    $events = [];
    try {
        $metas = $store->threadsByIds($ids);
        if (!function_exists('flow_inbox_messages')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
        }
        $msgs = flow_inbox_messages($store->pdo())->countForThreads($ids);
        if ($pdo instanceof PDO) {
            foreach (QuoteRepository::on($pdo)->selectEventsForThreads($ids) as $e) {
                $events[(string) ($e['thread_id'] ?? '')][] = (string) ($e['reason'] ?? '');
            }
        }
    } catch (Throwable) {
        $out['rows_readable'] = false;
    }
    $want = array_values(array_filter(array_map('trim', explode(',', strtolower($sample))), static fn (string $h): bool => preg_match('/^[a-f0-9]{10}$/', $h) === 1));
    $code = static fn (string $s): string => preg_match('/^[a-z_]{1,32}$/', $s) === 1 ? $s : 'other';
    foreach ($ids as $tid) {
        $r = $leads[$tid];
        $q = [];
        foreach ($outbox[$tid] ?? [] as $cand) {
            if ($q === [] || !flow_quote_outbox_mail_done((string) ($cand['status'] ?? ''))) {
                $q = $cand;
            }
        }
        $reason = $unsent[$tid]['code'];
        $heldWhy = trim((string) ($r['why'] ?? ''));
        $whyText = $heldWhy !== '' ? flow_inbox_flow_logg_code($heldWhy) : 'none';
        if ($unsent[$tid]['state'] === 'none') {
            $why = flow_inbox_flow_saved_why(is_array($metas[$tid] ?? null) ? $metas[$tid] : []);
            $reason = $why !== '' ? flow_inbox_flow_hold_code($why) : 'none';
            $whyText = $why !== '' ? flow_inbox_flow_logg_code($why) : 'none';
        }
        $kind = flow_inbox_flow_lead_kind((string) ($r['subject'] ?? ''));
        $hit = 0;
        if ($want !== []) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) ($r['text'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $at = array_search(substr(hash('sha256', $word), 0, 10), $want, true);
                if ($at !== false) {
                    $hit = $at + 1;
                    break;
                }
            }
        }
        $row = [
            'day_hm' => (int) date('dHi', (int) $r['arrived']),
            'state' => $unsent[$tid]['state'],
            'reason_code' => $reason,
            'action' => $whyText, // orsakstexten sanerad; nyckeln action syns i data_omslag.py
            'status' => $q === [] ? 'none' : $code((string) ($q['status'] ?? '')),
            'phase' => $q === [] ? 'none' : flow_inbox_flow_reason_code((string) ($q['reason'] ?? '')),
            'n_attempts' => (int) ($q['attempts'] ?? 0),
            'kind' => $kind,
            'type' => $code(strtolower((string) ($r['offer'] ?? ''))),
            'mode' => $code(strtolower((string) ($r['source'] ?? ''))),
            'is_open' => $r['open'] ? 1 : 0,
            'is_branch' => $r['company'] === 'branch' ? 1 : 0,
            'is_kopt' => !empty($r['kopt']) ? 1 : 0,
            'has_reminder' => !empty($withReminder[$tid]) ? 1 : 0,
            'msgs_n' => (int) ($msgs[$tid] ?? 0),
            'hit_n' => $hit,
            'ev_n' => count($events[$tid] ?? []),
            'ev_tids' => 0,
            'ev_amb' => 0,
        ];
        foreach ($events[$tid] ?? [] as $ev) {
            if ($ev === 'tidsgrans_cap') {
                continue; // slutet, inte ett försök
            }
            if (flow_quote_outbox_tidsgrans_reason($ev)) {
                $row['ev_tids']++;
                foreach (['enter', 'window', 'xai_skip', 'xai_draft', 'pdf', 'render', 'sent', 'gate', 'left'] as $stage) {
                    unset($row['t_' . $stage]);
                    if (preg_match('/\b' . $stage . '=(\d+)/', $ev, $tm) === 1) {
                        $row['t_' . $stage] = (int) $tm[1];
                    }
                }
            } else {
                $row['ev_amb'] += flow_quote_drain_ambiguous_claim($ev) || preg_match('/throw|misslyckades|graph \d/u', mb_strtolower($ev)) === 1 ? 1 : 0;
                // Antal per orsakskod, så det syns vad försöken föll på (graph 0, dead, uncertain …).
                $evKey = 'ev_' . (preg_match('/^graph (\d{1,3})\b/', strtolower($ev), $gm) === 1 ? 'graph_' . $gm[1] : flow_inbox_flow_reason_code($ev));
                $row[$evKey] = ($row[$evKey] ?? 0) + 1;
            }
        }
        $out['lead_rows'][] = $row;
    }

    return $out;
}

/** Sparad orsak på tråden (som flow_auto_skip_reason_of), ingen ny bedömning: auto_skip eller offertloggens anteckning. */
function flow_inbox_flow_saved_why(array $meta): string
{
    $why = trim((string) ($meta['auto_skip']['why'] ?? ''));
    foreach ((array) ($meta['drafts'] ?? []) as $draft) {
        if (is_array($draft) && preg_match('/Offert skickades inte automatiskt:\s*(.+?)\.\s*Ärendet lämnas till er/u', (string) ($draft['body'] ?? ''), $dm) === 1) {
            $why = trim((string) $dm[1]);
        }
    }
    if ($why === '') {
        foreach ((array) ($meta['drafts'] ?? []) as $draft) {
            if (is_array($draft) && ($draft['kind'] ?? '') === 'note' && preg_match('/^Ingen offert skickad:\s*(.+)$/u', trim((string) ($draft['body'] ?? '')), $nm) === 1) {
                $why = trim((string) $nm[1]);
            }
        }
    }

    return $why;
}

/** Formulärets sort ur ämnet (fast lista), aldrig ämnet. */
function flow_inbox_flow_lead_kind(string $subject): string
{
    $subject = mb_strtolower($subject);
    foreach (['sol_lead' => 'solceller lead', 'kontakt_form' => 'kontakt formulär', 'cta' => 'cta', 'batteri_lead' => 'batteri', 'ladd_lead' => 'ladd', 'kalkyl' => 'kalkyl', 'prata_form' => 'vill prata med dig'] as $k => $needle) {
        if (str_contains($subject, $needle)) {
            return $k;
        }
    }

    return 'other';
}

/**
 * Formulärleads 7 dygn (Huvudkontor och Filial) för inbox.flow_status med step=formaudit (sida 2: formaudit2 …).
 * Bara läsning, ingen ensure och inga nätverksanrop. Jämför det som sparades vid skapandet med mejltexten och med vad
 * rättad kod avgör i dag (flow_lead_purchased, flow_lead_customer, säljarspärren, kundfrågorna, rena funktioner på det
 * sparade första mejlet). Aldrig namn, mejl, telefon, ämne, id eller hash: day_hm (ddHHMM), 0/1, -1 = okänt och koder.
 * Formulärlead: kuvertet byttes (envelope_from) eller avsändaren är en leadkälla. Fem rader per sida, misstänkt drabbade
 * (is_hit) först. has_rem: 0 ingen, 1 på tråden, 2 raderad, 3 bara via kontakten. rem_*0: värdet vid skapandet när
 * påminnelsen inte ändrats efter (updated_at − created_at ≤ 120 s), annars -1. sample=ddHHMM pekar ut en lead (±10 min) i form_pick.
 *
 * @param array<string, array<string, mixed>> $leads
 * @param array<string, array{state:string, code:string}> $unsent
 * @param array<string, bool> $withRem
 * @return array<string, mixed>
 */
function flow_inbox_flow_form_audit(FlowPdoInkorgStore $store, ?PDO $pdo, array $leads, array $unsent, array $withRem, int $page, string $sample): array
{
    $per = 5;
    $tids = array_values(array_map('strval', array_keys(array_filter($leads, static fn (array $r): bool => $r['company'] !== 'other'))));
    $sum = ['leads_n' => count($tids), 'form_n' => 0, 'hits_n' => 0, 'held_n' => 0, 'fix_held_n' => 0, 'sms_n' => 0, 'rem_nophone_n' => 0, 'page_n' => $page, 'pages_n' => 0, 'rows_per_page' => $per];
    $out = ['form_audit' => $sum, 'audit_rows' => []];
    if ($tids === []) {
        return $out;
    }
    $first = [];
    $metas = [];
    try {
        // Block om 50 trådar: bara första inkommande mejlet per tråd hålls i minnet, inte alla kroppar.
        foreach (array_chunk($tids, 50) as $chunk) {
            foreach ($store->messagesForThreads($chunk) as $tid => $list) {
                foreach ((array) $list as $one) {
                    $from = is_array($one) ? (string) ($one['from'] ?? '') : '';
                    if ($from !== '' && !str_starts_with((string) ($one['source'] ?? ''), 'outbound') && !(function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from))) {
                        $first[(string) $tid] = $one; // första inkommande mejlet, som det sparades
                        break;
                    }
                }
            }
        }
        $metas = $store->threadsByIds($tids);
    } catch (Throwable) {
        $out['form_audit']['rows_readable'] = false;

        return $out;
    }
    $rems = [];
    if ($pdo instanceof PDO) {
        try {
            if (!class_exists('ReminderRepository')) {
                require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
            }
            foreach (array_chunk($tids, 200) as $chunk) {
                $stmt = ReminderRepository::prepare($pdo, 'rd7b9e94d35', 'thread_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . '))');
                $stmt->execute(array_merge([flow_tenant_param()], $chunk));
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rem) {
                    $t = (string) ($rem['thread_id'] ?? '');
                    if (!isset($rems[$t]) || (int) $rem['id'] > (int) $rems[$t]['id']) {
                        $rems[$t] = $rem; // senaste påminnelsen på tråden
                    }
                }
            }
        } catch (Throwable) {
            $out['form_audit']['reminders_readable'] = false;
        }
    }
    $cpdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
    $contacts = $cpdo instanceof PDO ? ContactRepository::on($cpdo) : null;
    $code = static fn (string $s): string => preg_match('/^[a-z_]{1,32}$/', $s) === 1 ? $s : 'other';
    $dom = static fn (string $a): string => mb_strtolower((string) substr(strrchr($a, '@') ?: '', 1));
    $internal = function_exists('flow_internal_domains') ? flow_internal_domains() : [];
    $ts = static fn (mixed $v): int => (int) (strtotime((string) $v) ?: 0);
    $rows = [];
    $side = [];
    foreach ($tids as $tid) {
        $m = $first[$tid] ?? [];
        $env = mb_strtolower(trim((string) ($m['envelope_from'] ?? '')));
        $src = $m === [] ? '' : flow_lead_source_id(flow_msg_platform_address($m));
        if ($m === [] || ($env === '' && $src === '')) {
            continue;
        }
        $r = $leads[$tid];
        $meta = is_array($metas[$tid] ?? null) ? $metas[$tid] : [];
        $body = (string) ($m['body'] ?? '');
        $m['body'] = $body !== '' ? $body : (string) ($m['body_text'] ?? '');
        $plain = function_exists('flow_lead_customer_plain') ? flow_lead_customer_plain($m['body']) : $m['body'];
        $envDom = $dom($env);
        $txtMails = [];
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $plain, $all);
        foreach ($all[0] ?? [] as $cand) {
            $cand = mb_strtolower((string) $cand);
            $cd = $dom($cand);
            if ($cd !== $envDom && !in_array($cd, $internal, true) && flow_lead_source_id($cand) === '' && !(function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($cand))) {
                $txtMails[$cand] = true;
            }
        }
        $mobile = function_exists('flow_inkorg_find_mobile') ? flow_inkorg_find_mobile($plain) : '';
        // Mobil med etikett («Telefon: …» eller Kund-raden) tolkades även före rättningen.
        $mobLbl = preg_match('/\b(?:tel|telefon|telefonnummer|mobil|mobilnummer|mobilnr|phone)\b\s*[:.]?\s*\+?\d/iu', $plain) === 1
            || (function_exists('flow_lead_kund_line') && (string) (flow_lead_kund_line($plain)['phone'] ?? '') !== '');
        $isOwn = static fn (string $a): bool => $a !== '' && ($dom($a) === $envDom || in_array($dom($a), $internal, true) || flow_lead_source_id($a) !== '');
        $rem = $rems[$tid] ?? null;
        $hasRem = is_array($rem) ? (trim((string) ($rem['deleted_at'] ?? '')) !== '' ? 2 : 1) : (!empty($withRem[$tid]) ? 3 : 0);
        $remMail = is_array($rem) && trim((string) ($rem['email'] ?? '')) !== '' ? 1 : 0;
        $remPhone = is_array($rem) && trim((string) ($rem['phone'] ?? '')) !== '' ? 1 : 0;
        // shortcut: ingen fälthistorik för påminnelsens telefon; ändrad påminnelse ger -1 (okänt vid skapandet).
        $edited = is_array($rem) && $ts($rem['updated_at'] ?? '') - $ts($rem['created_at'] ?? '') > 120 ? 1 : 0;
        $remCid = is_array($rem) ? trim((string) ($rem['contact_id'] ?? '')) : '';
        $cid = trim((string) ($meta['contact_id'] ?? '')) ?: $r['contact'];
        $cid = $cid !== '' ? $cid : $remCid;
        [$state, $cMail, $cPhone, $cMails, $cPhones] = flow_inbox_flow_contact_state($contacts, $cid);
        // Kontaktläget (flow_contacts_copies_hold / strip): kopplad påminnelse och tråd sparar inga kundkopior,
        // mejl och telefon finns bara på kontakten. Då läses kontakten; värdet vid skapandet är okänt (-1).
        $remViaC = $remCid !== '' && $remMail === 0 && $remPhone === 0 ? 1 : 0;
        if ($remViaC === 1) {
            [, $remMail, $remPhone] = $remCid === $cid ? [$state, $cMail, $cPhone] : flow_inbox_flow_contact_state($contacts, $remCid);
            [$remMail, $remPhone] = [max(0, $remMail), max(0, $remPhone)];
        }
        $saved = mb_strtolower(trim((string) ($meta['customer_email'] ?? '')));
        $savedList = $saved !== '' ? [$saved] : ($state === 'active' ? $cMails : []);
        $ownList = array_values(array_filter($savedList, $isOwn));
        $savedOwn = $ownList !== [];
        $mob9 = substr((string) preg_replace('/\D/', '', $mobile), -9);
        $cTxtMail = $state !== 'active' || $txtMails === [] ? -1 : (array_intersect($cMails, array_keys($txtMails)) !== [] ? 1 : 0);
        $cTxtMob = $state !== 'active' || strlen($mob9) !== 9 ? -1 : (in_array($mob9, $cPhones, true) ? 1 : 0);
        $labels = (array) ($m['labels'] ?? []);
        $case = is_array($labels['case_class'] ?? null) ? $labels['case_class'] : (is_array($meta['labels']['case_class'] ?? null) ? $meta['labels']['case_class'] : null);
        $sms = -1;
        if ($pdo instanceof PDO) {
            try {
                $sms = InboxRestRepository::noEmailSeen($pdo, mb_substr($tid, 0, 191)) ? 1 : 0;
            } catch (Throwable) {
                $sms = -1; // tabellen saknas: inget SMS har reserverats
            }
        }
        $status = $unsent[$tid]['state'] ?? 'sent';
        $reason = $unsent[$tid]['code'] ?? 'none';
        if ($status === 'none') {
            $why = flow_inbox_flow_saved_why($meta);
            $reason = $why !== '' ? flow_inbox_flow_hold_code($why) : 'none';
        }
        $held = $status === 'held' || ($status === 'none' && $reason !== 'none'); // none med sparad orsak på tråden
        // Rättad kod på det sparade mejlet: rena funktioner, inga skrivningar (inte flow_lead_send_recipient, den sparar kontakt).
        $fixKopt = $fixHeld = $fixNoEmail = -1;
        try {
            // Köpt portal (HemSol …) räknas som köpt även när Grok säger inte leadförmedlare, som i flow_inkorg_purchased_customer_place.
            $fixKopt = flow_lead_purchased($m) || (function_exists('flow_inkorg_purchase_portal_kind') && flow_inkorg_purchase_portal_kind($m) !== '') ? 1 : 0;
            if ($fixKopt === 1) {
                $mail = (string) (flow_lead_purchased_customer_email($m)['email'] ?? '');
            } else {
                $mail = trim((string) (flow_lead_customer($m)['email'] ?? ''));
                $mail = $mail !== '' ? $mail : ($env !== '' ? trim((string) ($m['from'] ?? '')) : '');
            }
            $fixNoEmail = $mail === '' ? 1 : 0;
            $fixHeld = $mail === '' || flow_auto_quote_seller_guard($m, $mail) !== '' || !empty(flow_auto_lead_questions($m)['has']) ? 1 : 0;
        } catch (Throwable) {
        }
        $kind = flow_inbox_flow_lead_kind((string) ($r['subject'] ?? ''));
        $remPhone0 = ($hasRem === 1 || $hasRem === 2) && !$edited && $remViaC === 0 ? $remPhone : -1;
        $remMail0 = ($hasRem === 1 || $hasRem === 2) && !$edited && $remViaC === 0 ? $remMail : -1;
        $txtMail = $txtMails !== [] ? 1 : 0;
        $savedTxt = array_intersect($savedList, array_keys($txtMails)) !== [] ? 1 : 0;
        $hit = ($sms === 1 && $txtMail === 1)
            || ($mobile !== '' && ($remPhone0 === 0 || ($remPhone0 === -1 && !$mobLbl && ($hasRem === 1 || $hasRem === 2))))
            || ($txtMail === 1 && $remMail0 === 0)
            || ($txtMail === 1 && $savedList !== [] && $savedTxt === 0)
            || $cTxtMail === 0 || $cTxtMob === 0
            || in_array($state, ['deleted', 'merged', 'missing'], true)
            || $savedOwn
            || (!empty($r['kopt']) && $fixKopt === 0 && flow_lead_envelope_own($m)) // eget formulär märkt köpt
            || ($held && $fixHeld === 0 && $kind !== 'kontakt_form'); // Kontakt Formulär är support och hålls med avsikt
        $rows[$tid] = [
            'day_hm' => (int) date('dHi', (int) $r['arrived']),
            'is_branch' => $r['company'] === 'branch' ? 1 : 0,
            'mode' => $code($src !== '' ? $src : 'none'),
            'kind' => $kind,
            'env_swap' => $env !== '' ? 1 : 0,
            'env_own' => $env !== '' && (flow_lead_source_id($env) !== '' || in_array($envDom, $internal, true)) ? 1 : 0,
            'txt_mail' => $txtMail,
            'txt_mob' => $mobile !== '' ? 1 : 0,
            'txt_mob_lbl' => $mobLbl ? 1 : 0,
            'saved_txt' => $savedTxt,
            'saved_own' => $savedOwn ? 1 : 0,
            'has_rem' => $hasRem,
            'rem_mail0' => $remMail0,
            'rem_phone0' => $remPhone0,
            'rem_edited' => $edited,
            'rem_mail' => $remMail,
            'rem_phone' => $remPhone,
            'rem_via_c' => $remViaC,
            'state' => $state,
            'c_mail' => $cMail,
            'c_phone' => $cPhone,
            'c_txt_mail' => $cTxtMail,
            'c_txt_mob' => $cTxtMob,
            'is_seller' => $case === null || !array_key_exists('is_lead_seller', $case) ? -1 : (!empty($case['is_lead_seller']) ? 1 : 0),
            'is_kopt' => !empty($r['kopt']) ? 1 : 0,
            'sms_sent' => $sms,
            'status' => $code($status),
            'reason_code' => $code($reason),
            'fix_kopt' => $fixKopt,
            'fix_held' => $fixHeld,
            'fix_no_email' => $fixNoEmail,
            'is_hit' => $hit ? 1 : 0,
        ];
        $side[$tid] = ['arrived' => (int) $r['arrived'], 'company' => $r['company'], 'cid' => $cid, 'meta_cid' => trim((string) ($meta['contact_id'] ?? '')) !== '' ? 1 : 0,
            'rem_cid' => is_array($rem) && trim((string) ($rem['contact_id'] ?? '')) !== '' ? 1 : 0, 'mails' => array_keys($txtMails), 'env' => $env, 'saved' => (string) ($ownList[0] ?? $savedList[0] ?? ''), 'mobile' => $mobile, 'saved_own' => $savedOwn];
        $out['form_audit']['form_n']++;
        $out['form_audit']['hits_n'] += $hit ? 1 : 0;
        $out['form_audit']['held_n'] += $held ? 1 : 0;
        $out['form_audit']['fix_held_n'] += $fixHeld === 1 ? 1 : 0;
        $out['form_audit']['sms_n'] += $sms === 1 ? 1 : 0;
        $out['form_audit']['rem_nophone_n'] += $mobile !== '' && $remPhone0 === 0 ? 1 : 0;
    }
    $ids = array_keys($rows);
    usort($ids, static fn (string $a, string $b): int => [-$rows[$a]['is_hit'], $side[$a]['arrived'], $a] <=> [-$rows[$b]['is_hit'], $side[$b]['arrived'], $b]);
    $out['form_audit']['pages_n'] = (int) ceil(count($ids) / $per);
    foreach (array_slice($ids, ($page - 1) * $per, $per) as $tid) {
        $out['audit_rows'][] = $rows[$tid];
    }
    if (preg_match('/^(\d{2})(\d{2})(\d{2})$/', trim($sample), $sm) === 1) {
        $out['form_pick'] = flow_inbox_flow_form_pick($contacts, $rows, $side, (int) $sm[1] * 1440 + (int) $sm[2] * 60 + (int) $sm[3]);
    }

    return $out;
}

/**
 * Kontaktens läge: none (inget id), active, deleted (i arkivet eller deleted), merged (merged_into eller arkiverad som sammanslagen),
 * missing (id finns men ingen rad), unknown (gick inte att läsa). Plus om kontakten har mejl och telefon nu (0/1, -1 okänt),
 * och själva adresserna (gemener) och numren (sista nio siffrorna) för jämförelse med leadtexten. Lämnas aldrig ut.
 *
 * @return array{0:string, 1:int, 2:int, 3:list<string>, 4:list<string>}
 */
function flow_inbox_flow_contact_state(?ContactRepository $contacts, string $cid): array
{
    if ($cid === '') {
        return ['none', 0, 0, [], []];
    }
    if ($contacts === null) {
        return ['unknown', -1, -1, [], []];
    }
    try {
        $row = $contacts->selectSoleIds([$cid], false)[0] ?? null;
        if (is_array($row)) {
            $j = json_decode((string) ($row['row_json'] ?? ''), true);
            $j = is_array($j) ? $j : [];
            $ch = $contacts->ownerChannelsForIds([$cid])[$cid] ?? ['owner_email' => '', 'owner_phone' => ''];
            $mails = [mb_strtolower(trim((string) $ch['owner_email']))];
            $phones = [(string) $ch['owner_phone'], (string) ($j['phone'] ?? '')];
            foreach ((array) ($j['owners'] ?? []) as $o) {
                $mails[] = is_array($o) ? mb_strtolower(trim((string) ($o['email'] ?? ''))) : '';
                $phones[] = is_array($o) ? (string) ($o['phone'] ?? '') : '';
            }
            foreach (['email', 'email2', 'email3'] as $k) {
                $mails[] = mb_strtolower(trim((string) ($j[$k] ?? '')));
            }
            $mails = array_values(array_unique(array_filter($mails, static fn (string $m): bool => $m !== '')));
            $phones = array_values(array_unique(array_filter(array_map(static fn (string $p): string => substr((string) preg_replace('/\D/', '', $p), -9), $phones), static fn (string $p): bool => strlen($p) === 9)));
            $state = !empty($j['merged_into']) ? 'merged' : (!empty($j['deleted']) ? 'deleted' : 'active');

            return [$state, $mails !== [] ? 1 : 0, $phones !== [] ? 1 : 0, $mails, $phones];
        }
        $arch = $contacts->deletedContact($cid);
        if (is_array($arch)) {
            $why = mb_strtolower((string) ($arch['reason'] ?? ''));

            return [str_contains($why, 'merg') || str_contains($why, 'samman') || str_contains($why, 'dubblett') ? 'merged' : 'deleted', -1, -1, [], []];
        }

        return ['missing', 0, 0, [], []];
    } catch (Throwable) {
        return ['unknown', -1, -1, [], []];
    }
}

/**
 * Pekar ut en formulärlead (närmast ddHHMM, ±10 min): var kontakten finns och varför den kanske inte syns i kontaktlistan.
 * kind: adressen kontakten hittas under (text_mail, form_addr, phone, none). phase: kontaktens bolag mot leadens
 * (same, empty, other, unknown). col_name/col_mail/col_phone/col_street: kolumnen som listsökningen läser är ifylld (1/0, -1 okänt). reason_code: första skälet att den inte syns (no_contact, deleted, merged, missing,
 * not_list_ready, company_other, company_empty, internal, none). Bara antal och koder.
 *
 * @param array<string, array<string, mixed>> $rows
 * @param array<string, array<string, mixed>> $side
 * @return array<string, int|string>
 */
function flow_inbox_flow_form_pick(?ContactRepository $contacts, array $rows, array $side, int $target): array
{
    $best = '';
    $n = 0;
    $bestDiff = 11;
    foreach ($rows as $tid => $row) {
        $hm = $row['day_hm'];
        $diff = abs(intdiv($hm, 10000) * 1440 + intdiv($hm % 10000, 100) * 60 + $hm % 100 - $target);
        if ($diff <= 10) {
            $n++;
            if ($diff < $bestDiff) {
                [$best, $bestDiff] = [(string) $tid, $diff];
            }
        }
    }
    $out = ['n_match' => $n];
    if ($best === '') {
        return $out;
    }
    $s = $side[$best];
    $ids = static function (array $mails) use ($contacts): array {
        $found = [];
        foreach ($mails as $mail) {
            foreach ($contacts === null ? [] : array_merge($contacts->idsByContactEmail($mail), $contacts->idsByOwnerEmail($mail)) as $id) {
                $found[(string) $id] = true;
            }
        }

        return array_keys($found);
    };
    $byTxt = $byEnv = $byPhone = [];
    try {
        $byTxt = $ids($s['mails']);
        $byEnv = $ids(array_values(array_filter([$s['env'], $s['saved_own'] ? $s['saved'] : ''])));
        $norm = function_exists('flow_reminder_phone_from_text') ? (string) (flow_reminder_phone_from_text($s['mobile']) ?? '') : '';
        $phones = array_values(array_unique(array_filter([$norm, (string) $s['mobile']])));
        $byPhone = $contacts === null || $phones === [] ? [] : array_column($contacts->selectByOwnerPhone($phones), 'id');
    } catch (Throwable) {
        $out['lookup_readable'] = false;
    }
    $cid = $s['cid'] !== '' ? $s['cid'] : (string) ($byTxt[0] ?? $byEnv[0] ?? $byPhone[0] ?? '');
    [$state] = flow_inbox_flow_contact_state($contacts, $cid);
    $phase = 'unknown';
    $ready = -1;
    // Listsökningen (ContactRepository::searchClause) läser bara dessa kolumner, inte owners i row_json.
    $cols = ['col_name' => -1, 'col_mail' => -1, 'col_phone' => -1, 'col_street' => -1];
    if ($contacts !== null && $cid !== '' && $state === 'active') {
        try {
            $c = $contacts->select('contacts', ['company', 'list_ready', 'owner_name_fold', 'owner_email', 'owner_phone', 'street_key'], 'id = ?', [$cid])[0] ?? [];
            $co = trim((string) ($c['company'] ?? ''));
            $phase = $co === '' ? 'empty' : ((flow_normalize_company($co) ?? $co) === $s['company'] ? 'same' : 'other');
            $ready = array_key_exists('list_ready', $c) ? ((int) $c['list_ready'] === 1 ? 1 : 0) : -1;
            foreach (['col_name' => 'owner_name_fold', 'col_mail' => 'owner_email', 'col_phone' => 'owner_phone', 'col_street' => 'street_key'] as $k => $col) {
                $cols[$k] = $c === [] ? -1 : (trim((string) ($c[$col] ?? '')) !== '' ? 1 : 0);
            }
        } catch (Throwable) {
        }
    }
    $internal = $s['saved'] !== '' && function_exists('flow_follow_internal_address') && flow_follow_internal_address($s['saved']);

    return $out + [
        'day_hm' => $rows[$best]['day_hm'],
        'is_branch' => $rows[$best]['is_branch'],
        'is_hit' => $rows[$best]['is_hit'],
        'has_cid' => $s['meta_cid'],
        'rem_cid' => $s['rem_cid'],
        'state' => $state,
        'n_by_txt' => count($byTxt),
        'n_by_env' => count($byEnv),
        'n_by_phone' => count($byPhone),
        'kind' => $byTxt !== [] ? 'text_mail' : ($byEnv !== [] ? 'form_addr' : ($byPhone !== [] ? 'phone' : 'none')),
        'phase' => $phase,
        'list_ready' => $ready,
    ] + $cols + [
        'reason_code' => match (true) {
            $cid === '' => 'no_contact',
            in_array($state, ['deleted', 'merged', 'missing'], true) => $state,
            $ready === 0 => 'not_list_ready',
            $phase === 'other' => 'company_other',
            $phase === 'empty' => 'company_empty',
            $internal => 'internal',
            default => 'none',
        },
    ];
}

/** Kort kod för en köads reason: en kod som redan är kort behålls, fri text blir en kod ur flow_inbox_flow_hold_code. */
function flow_inbox_flow_reason_code(string $reason): string
{
    $flat = str_replace(' ', '_', strtolower(trim($reason)));
    if ($flat === '') {
        return 'none';
    }

    return preg_match('/^[a-z_]{1,32}$/', $flat) === 1 ? $flat : flow_inbox_flow_hold_code($reason);
}

/**
 * Offertkön rad för rad och vem som tömmer den, för inbox.flow_status. Bara läsning, ingen ensure, ingen kunddata:
 * - rows: köade rader (högst 10, äldst först) med status, försök, ålder, minuter till nästa försök och reason som kod.
 * - tick_runs: tickens senaste quote_drain (högst 8, ur tickloggen) med ålder, ms och hopporsak (skipped/err).
 * - job: jobbet `offertko` ur job_state (läge, utfall, minuter sedan slut, om ticken körde senast).
 *
 * @return array<string, mixed>
 */
function flow_inbox_flow_quote_queue(?PDO $pdo, int $now): array
{
    $out = ['rows' => [], 'tick_runs' => [], 'job' => []];
    if ($pdo instanceof PDO) {
        try {
            if (!class_exists('QuoteRepository')) {
                require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
            }
            foreach (QuoteRepository::on($pdo)->flowQueued() as $q) {
                $next = (int) ($q['next_attempt_at'] ?? 0);
                $queued = (int) ($q['queued_at'] ?? 0);
                $out['rows'][] = [
                    'status' => (string) ($q['status'] ?? ''),
                    'n_attempts' => (int) ($q['attempts'] ?? 0),
                    'age_min' => $queued > 0 ? intdiv(max(0, $now - $queued), 60) : -1,
                    'next_in_min' => $next > $now ? intdiv($next - $now, 60) : 0,
                    'reason_code' => flow_inbox_flow_reason_code((string) ($q['reason'] ?? '')),
                ];
            }
        } catch (Throwable) {
            $out['rows_readable'] = false;
        }
    }
    if (!function_exists('flow_tick_jobs_recent')) {
        require_once dirname(__DIR__) . '/tick.php';
    }
    foreach (flow_tick_jobs_recent(8) as $tick) {
        foreach ((array) ($tick['jobs'] ?? []) as $job) {
            if (!is_array($job) || ($job['name'] ?? '') !== 'quote_drain') {
                continue;
            }
            $at = strtotime((string) ($tick['at'] ?? ''));
            $row = ['age_min' => $at !== false ? intdiv(max(0, time() - $at), 60) : -1, 'ms' => (int) ($job['ms'] ?? 0)];
            if (isset($job['skipped'])) {
                $row['skipped'] = (string) $job['skipped'];
            }
            if (isset($job['error'])) {
                $row['err'] = (string) $job['error'];
            }
            $out['tick_runs'][] = $row;
        }
    }
    try {
        $mode = function_exists('flow_job_mode') ? flow_job_mode('offertko') : '';
        $out['job'] = ['mode' => $mode];
        $jobPdo = flow_store()->pdo();
        $state = (new FlowJobStateRepository($jobPdo))->find(function_exists('flow_job_tenant') ? flow_job_tenant() : 1, 'offertko');
        if (is_array($state)) {
            $end = strtotime((string) ($state['last_end_at'] ?? ''));
            $out['job'] += [
                'state' => (string) ($state['last_outcome'] ?? ''),
                'end_min' => $end !== false ? intdiv(max(0, time() - $end), 60) : -1,
                'by_tick' => str_starts_with((string) ($state['run_id'] ?? ''), 'tick-'),
                'fails_in_row' => (int) ($state['fails_in_row'] ?? 0),
                'last_ms' => (int) ($state['last_ms'] ?? 0),
            ];
        }
    } catch (Throwable) {
        $out['job']['job_readable'] = false;
    }

    return $out;
}

/**
 * En kunds Grok-status för hooken inkorg.xai_status: finns nyckel och varifrån, antal xAI-anrop och antal mejl klassade av modellen.
 * Bara siffror och korta koder, aldrig nyckel, längd, prefix eller hash. Inga nätanrop.
 *
 * @return array<string, mixed>
 */
function flow_inbox_xai_status_row(): array
{
    $st = flow_xai_status();
    // Källan som flaggor (data-omslaget skriver ut bara tal och bool, inte fritext).
    $row = [
        'key_present' => $st['connected'],
        'key_from_sql' => $st['source'] === 'sql',
        'key_from_file' => $st['source'] === 'fil',
        'key_from_env' => $st['source'] === 'env',
        'old_file_ignored' => $st['old_file_ignored'],
        'calls_24h' => flow_xai_calls_since(24),
        'calls_7d' => flow_xai_calls_since(24 * 7),
        'llm_labelled_24h' => 0,
        'llm_labelled_7d' => 0,
    ];
    try {
        $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
        if ($store instanceof FlowPdoInkorgStore) {
            if (!function_exists('flow_inbox_messages')) {
                require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
            }
            $repo = flow_inbox_messages($store->pdo());
            $row['llm_labelled_24h'] = $repo->countLabelSourceUpdatedSince('llm', date('Y-m-d H:i:s', time() - 86400));
            $row['llm_labelled_7d'] = $repo->countLabelSourceUpdatedSince('llm', date('Y-m-d H:i:s', time() - 7 * 86400));
        }
    } catch (Throwable) {
        // Siffrorna blir 0 när inkorgens SQL inte går att läsa.
    }

    return $row;
}

/**
 * Hook inkorg.xai_status (data-omslaget, dry/check). Bara läsning, per kund: tenant_N med key_present, key_from_sql/file/env, old_file_ignored, calls_24h/7d och
 * llm_labelled_24h/7d (mejl med labels.source=llm ändrade i fönstret; ett tal, inte exakt antal klassningar). Kunderna är samma som tickens.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_xai_status(array $in): array
{
    unset($in);
    $out = ['ok' => true, 'read_only' => true, 'sent' => 0];
    $ids = function_exists('flow_cron_tenant_ids') ? flow_cron_tenant_ids() : null;
    if ($ids === null) {
        $out['tenant_' . flow_tenant_config_tenant()] = flow_inbox_xai_status_row();

        return $out;
    }
    foreach ($ids as $id) {
        try {
            $out['tenant_' . $id] = flow_tenant_enter((int) $id, static fn (): array => flow_inbox_xai_status_row());
        } catch (Throwable) {
            $out['tenant_' . $id] = ['error' => 'fel'];
        }
    }

    return $out;
}

/**
 * Hook inbox.xai_probe. Samma token som övriga inbox-hookar.
 * Kör samma korta svar som en torr offert och skickar inget mejl.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inbox_xai_probe(array $in): array
{
    $tid = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    $blank = [
        'ok' => false,
        'read_only' => true,
        'sent' => 0,
        'thread' => $tid,
        'chars' => 0,
        'model' => '',
        'elapsed_ms' => 0,
        'http' => 0,
        'curl_errno' => 0,
        'curl_error' => '',
        'response' => '',
    ];
    if ($tid === '' || !function_exists('flow_auto_thread_by_id') || !function_exists('flow_auto_quote')) {
        $blank['error'] = 'thread_id saknas';

        return $blank;
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread) || !empty($thread['deleted'])) {
        $blank['error'] = 'not_found';

        return $blank;
    }
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    if (!is_array($msg) || $msg === []) {
        $blank['error'] = 'not_found';

        return $blank;
    }
    unset($GLOBALS['_FLOW_AUTO_LLM_TRANSPORT']);
    $res = flow_auto_quote($thread, $msg, flow_auto_settings(), [], [
        'dry' => true,
        'guard_region' => false,
        'guard_sent' => false,
    ]);
    $transport = is_array($GLOBALS['_FLOW_AUTO_LLM_TRANSPORT'] ?? null) ? $GLOBALS['_FLOW_AUTO_LLM_TRANSPORT'] : [];
    $offer = is_array($res) ? (string) ($res['offer'] ?? '') : '';
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : '';
    $response = (string) ($transport['response'] ?? '');
    if ($transport === [] && is_array($res) && (string) ($res['action'] ?? '') === 'dry') {
        $response = 'ingen sakfråga';
    }
    $why = is_array($res) ? (string) ($res['why'] ?? '') : '';
    if (str_contains($why, '@')) {
        $why = '';
    }

    return [
        'ok' => true,
        'read_only' => true,
        'sent' => 0,
        'thread' => (string) ($thread['id'] ?? $tid),
        'offer' => $offer,
        'model' => (string) ($transport['model'] ?? ''),
        'reasoning' => (string) (($GLOBALS['_FLOW_AUTO_LLM_LAST']['reasoning_effort'] ?? '')),
        'qa_rules' => function_exists('flow_auto_qa_rules_apply') && flow_auto_qa_rules_apply($company, $offer) ? 1 : 0,
        'chars' => (int) ($transport['chars'] ?? 0),
        'elapsed_ms' => (int) ($transport['elapsed_ms'] ?? 0),
        'http' => (int) ($transport['http'] ?? 0),
        'curl_errno' => (int) ($transport['curl_errno'] ?? 0),
        'curl_error' => (string) ($transport['curl_error'] ?? ''),
        'blocked' => (int) ($transport['blocked'] ?? 0),
        'response' => $response,
        'ai_notice' => is_array($res) ? (string) ($res['ai_notice'] ?? '') : '',
        'why' => $why,
    ];
}
