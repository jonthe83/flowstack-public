<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/notiser/NotisRepository.php';
require_once __DIR__ . '/quotes/QuoteRepository.php';

/**
 * En sändväg för offerten. Tillståndet är
 * queued (pending/retry) -> sending -> sent -> reminder_created -> done.
 * Påminnelse, quote_sent och stängning skrivs i samma transaktion som sent.
 * Tidsbudget och transport blir aldrig held. Vakten skickar inget.
 */

function flow_quote_deliver(array $in): array
{
    if (function_exists('flow_offer_force_strip')) {
        $in = flow_offer_force_strip($in);
    }
    $pushed = function_exists('flow_offer_force_push_in') && flow_offer_force_push_in($in);
    try {
        if (function_exists('flow_auto_send_quote_is_dry') && flow_auto_send_quote_is_dry($in)) {
            return flow_quote_deliver_call_inner($in, false);
        }
        if (function_exists('flow_auto_send_quote_is_answer_only') && flow_auto_send_quote_is_answer_only($in)) {
            return flow_quote_deliver_call_inner($in, false);
        }
        $sender = $in['sender'] ?? null;
        if (is_callable($sender)) {
            unset($in['sender']);

            return flow_quote_deliver_via_sender($in, $sender);
        }
        $tidPre = trim((string) ($in['thread_id'] ?? ''));
        $preRem = $tidPre !== '' && function_exists('flow_quote_deliver_reminder_id')
            ? flow_quote_deliver_reminder_id($tidPre) : 0;
        $res = flow_quote_deliver_call_inner($in, true);
        $res = flow_quote_deliver_after($in, $res);
        // Intake may already have created the reminder in lead_process.
        // Only rewrite hook/manual notes when the reminder existed before this send.
        if ($preRem > 0 && $tidPre !== '' && (string) ($in['via'] ?? '') !== 'intake') {
            flow_quote_deliver_note_existing_reminder($tidPre);
        }

        return $res;
    } finally {
        if ($pushed && function_exists('flow_offer_force_pop')) {
            flow_offer_force_pop();
        }
    }
}

/** @param callable(mixed): array<string, mixed> $sender */
function flow_quote_deliver_via_sender(array $in, callable $sender): array
{
    if (function_exists('flow_offer_force_strip')) {
        $in = flow_offer_force_strip($in);
    }
    $pushed = function_exists('flow_offer_force_push_in') && flow_offer_force_push_in($in);
    try {
        return flow_quote_deliver_via_sender_run($in, $sender);
    } finally {
        if ($pushed && function_exists('flow_offer_force_pop')) {
            flow_offer_force_pop();
        }
    }
}

/** @param callable(mixed): array<string, mixed> $sender */
function flow_quote_deliver_via_sender_run(array $in, callable $sender): array
{
    $tid = trim((string) ($in['thread_id'] ?? ''));
    $product = flow_quote_deliver_product($in, []);
    $via = (string) ($in['via'] ?? '');
    $idem = $tid !== '' && $product !== '' ? flow_quote_deliver_ensure($tid, $product) : '';
    $row = $idem !== '' && function_exists('flow_quote_outbox_idem_row') ? flow_quote_outbox_idem_row($idem) : null;
    $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
    // mail_queue har redan ett färdigt jobb per rad. Spela alltid upp det.
    if ($via !== 'mail_queue' && in_array($status, ['done', 'reminder_created'], true)) {
        return [
            'ok' => true,
            'sent' => 0,
            'already_sent' => true,
            'state' => $status,
            'state_owned' => 1,
            'action' => 'closed',
        ];
    }
    if ($via !== 'mail_queue' && $status === 'sent') {
        return flow_quote_deliver_after($in + ['product' => $product], [
            'action' => 'quoted',
            'already_sent' => true,
            'settle_only' => 1,
            'sent' => 0,
            'offer' => $product,
        ]);
    }
    $inflight = is_array($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'] ?? null)
        ? ($GLOBALS['_FLOW_QUOTE_OUTBOX_INFLIGHT'][$idem] ?? null)
        : null;
    if ($status === 'sending' && !is_array($inflight)) {
        $next = (int) (is_array($row) ? ($row['next_attempt_at'] ?? 0) : 0);
        if ($next > time()) {
            return ['ok' => false, 'sent' => 0, 'action' => 'retry', 'why' => 'sending'];
        }
    }
    if ($idem !== '' && $status !== 'sending' && function_exists('flow_quote_outbox_claim')) {
        flow_quote_outbox_claim($idem);
    }
    try {
        $sent = $sender();
    } catch (Throwable $e) {
        $sent = ['ok' => false, 'error' => $e->getMessage()];
    }
    if (!is_array($sent)) {
        $sent = ['ok' => false, 'error' => 'tomt svar'];
    }
    $ok = !empty($sent['ok']) || !empty($sent['sent']) || !empty($sent['already_sent']);
    if (!$ok) {
        $why = trim((string) ($sent['error'] ?? $sent['why'] ?? 'transport'));
        if ($idem !== '' && function_exists('flow_quote_outbox_after_send')) {
            flow_quote_outbox_after_send($tid, $product, $idem, ['action' => 'retry', 'why' => $why], false, 'retry');
        }

        return ['ok' => false, 'sent' => 0, 'action' => 'retry', 'why' => $why, 'state_owned' => 1];
    }
    $duplicate = !empty($sent['already_sent']) && empty($sent['sent']);

    return flow_quote_deliver_after($in + ['product' => $product], [
        'ok' => true,
        'action' => 'quoted',
        'already_sent' => $duplicate,
        'settle_only' => $duplicate ? 1 : 0,
        'sent' => $duplicate ? 0 : 1,
        'from' => (string) ($sent['from'] ?? ''),
        'to' => (string) ($sent['to'] ?? ''),
        'offer' => $product,
        'company' => (string) ($in['company'] ?? ''),
        'via' => $via,
        'reminder' => (int) ($sent['reminder'] ?? 0),
    ]);
}

function flow_quote_deliver_call_inner(array $in, bool $defer): array
{
    $GLOBALS['_FLOW_QUOTE_DELIVER_INNER'] = true;
    if ($defer) {
        $GLOBALS['_FLOW_QUOTE_SETTLE_DEFER'] = true;
    }
    try {
        $res = function_exists('flow_auto_send_quote') ? flow_auto_send_quote($in) : ['ok' => false, 'error' => 'saknas'];
    } finally {
        unset($GLOBALS['_FLOW_QUOTE_DELIVER_INNER'], $GLOBALS['_FLOW_QUOTE_SETTLE_DEFER']);
    }

    return is_array($res) ? $res : ['ok' => false, 'error' => 'tomt svar'];
}

/** @param array<string, mixed> $res */
function flow_quote_deliver_succeeded(array $res): bool
{
    if (!empty($res['dry']) || !empty($res['queued']) || ($res['action'] ?? '') === 'queued') {
        return false;
    }
    if (!empty($res['already_sent']) || !empty($res['settle_only'])) {
        return true;
    }
    $action = (string) ($res['action'] ?? '');
    if (in_array($action, ['hold', 'skip', 'retry', 'defer', 'waiting', 'blocked_duplicate'], true)) {
        return false;
    }
    if ($action === 'quoted') {
        return true;
    }

    return !empty($res['ok']) && !empty($res['sent']);
}

/** @param array<string, mixed> $in
 *  @param array<string, mixed> $res
 *  @return array<string, mixed>
 */
function flow_quote_deliver_after(array $in, array $res): array
{
    if (!flow_quote_deliver_succeeded($res)) {
        return $res;
    }
    $tid = trim((string) ($in['thread_id'] ?? ''));
    $product = flow_quote_deliver_product($in, $res);
    // Redan skickad utan kö-rad ska inte skriva en ny sent-logg.
    if (!empty($res['already_sent']) && empty($res['settle_only']) && empty($res['sent'])) {
        $idem = $tid !== '' && $product !== '' && function_exists('flow_quote_outbox_idem')
            ? flow_quote_outbox_idem($tid, $product) : '';
        $row = $idem !== '' && function_exists('flow_quote_outbox_idem_row') ? flow_quote_outbox_idem_row($idem) : null;
        $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
        if (!in_array($status, ['pending', 'queued', 'retry', 'sending', 'sent', 'reminder_created'], true)) {
            return $res;
        }
    }
    if ($tid === '' || $product === '') {
        return $res;
    }
    $given = trim((string) ($in['name'] ?? $in['customer_name'] ?? ''));
    $have = trim((string) ($res['name'] ?? ''));
    if ($given !== '' && !str_contains($given, '@') && ($have === '' || str_contains($have, '@'))) {
        $res['name'] = $given;
    }
    $GLOBALS['_FLOW_OFFERT_LOGG_BOKFOR'] = true; // bokföring av ett utskick som redan gjorts, ingen ny rad i offertloggens kö
    try {
        $idem = flow_quote_deliver_ensure($tid, $product);
    } finally {
        unset($GLOBALS['_FLOW_OFFERT_LOGG_BOKFOR']);
    }
    try {
        $settled = flow_quote_deliver_settle($tid, $product, $idem, $res);
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'quote-deliver-no-pdo') {
            return $res;
        }
        if ($e->getMessage() !== 'quote-deliver-crash') {
            throw $e;
        }

        return [
            'ok' => false,
            'action' => 'retry',
            'why' => 'avbrott',
            'sent' => 0,
            'offer' => $product,
        ];
    }
    $duplicate = !empty($res['already_sent']) || !empty($res['settle_only']);
    // Ett utskick som inte kom från kön (knappen, hook) loggas, så att automatiken ser det.
    if (!$duplicate && empty($GLOBALS['_FLOW_OFFERT_LOGG_RAD']) && function_exists('flow_offert_logg_pa') && flow_offert_logg_pa()) {
        try {
            flow_offert_logg_manuellt_skickad($tid, flow_offert_logg_arende_adress($tid), $product, function_exists('flow_inbox_sent_actor') ? (string) flow_inbox_sent_actor('manual') : '', (string) ($res['subject'] ?? ''));
        } catch (Throwable) {
        }
    }

    return $res + [
        'ok' => true,
        'state_owned' => 1,
        'state' => 'done',
        'action' => $duplicate ? 'closed' : 'quoted',
        'sent' => $duplicate ? 0 : 1,
        'already_sent' => $duplicate ? true : ($res['already_sent'] ?? false),
        'reminder' => (int) ($settled['reminder_id'] ?? 0),
    ];
}

function flow_quote_deliver_product(array $in, array $res): string
{
    foreach ([$res['offer'] ?? '', $in['product'] ?? '', $in['offer'] ?? ''] as $raw) {
        $text = trim((string) $raw);
        if ($text === '') {
            continue;
        }
        $key = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($text) : $text;
        if ($key !== '') {
            return function_exists('flow_offer_product_family') ? (flow_offer_product_family($key) ?: $key) : $key;
        }
    }
    $tid = trim((string) ($in['thread_id'] ?? ''));
    if ($tid !== '' && function_exists('flow_quote_outbox_classified_offer')) {
        $classified = flow_quote_outbox_classified_offer($tid);

        return function_exists('flow_offer_product_family') ? (flow_offer_product_family($classified) ?: $classified) : $classified;
    }

    return '';
}

function flow_quote_deliver_ensure(string $tid, string $product): string
{
    $idem = function_exists('flow_quote_outbox_idem') ? flow_quote_outbox_idem($tid, $product) : ($tid . '|' . $product);
    $row = function_exists('flow_quote_outbox_idem_row') ? flow_quote_outbox_idem_row($idem) : null;
    $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
    if ($status !== '' && $status !== 'absent') {
        return $idem;
    }
    if (function_exists('flow_quote_outbox_enqueue_one')) {
        $wrote = flow_quote_outbox_enqueue_one($tid, $product);
        if ($wrote !== '') {
            return $wrote;
        }
    }

    return $idem;
}

/**
 * sent, påminnelse och quote_sent i en transaktion. Kastar quote-deliver-crash
 * om testet bryter efter sent och före påminnelsen. Då rullas den här transaktionen
 * tillbaka. Utskicket själv committas tidigare, i flow_quote_outbox_commit_sent,
 * så ett långsamt efterarbete inte lämnar raden i sending.
 *
 * @param array<string, mixed> $res
 * @return array{reminder_id:int,status:string}
 */
function flow_quote_deliver_settle(string $tid, string $product, string $idem, array $res): array
{
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO || $idem === '') {
        throw new RuntimeException('quote-deliver-no-pdo');
    }
    $driver = function_exists('flow_quote_outbox_driver') ? flow_quote_outbox_driver($pdo) : 'sqlite';
    if (function_exists('flow_ensure_quote_outbox')) {
        flow_ensure_quote_outbox($pdo, $driver);
    }

    $done = flow_quote_outbox_locked($pdo, static function (PDO $pdo) use ($tid, $product, $idem, $res): array {
        $nowSql = function_exists('flow_quote_outbox_now') ? flow_quote_outbox_now() : date('Y-m-d H:i:s');
        $stamp = time();
        $repo = flow_quote_repo($pdo);
        if ((string) ($GLOBALS['_FLOW_QUOTE_DELIVER_CRASH'] ?? '') === 'after_sent') {
            $repo->markDeliverCrash($idem, $nowSql);
            throw new RuntimeException('quote-deliver-crash');
        }
        // Även via spärrens kö: offerten har gått ut, så påminnelsen skapas här. flow_quote_deliver_reminder
        // återanvänder en befintlig påminnelse för tråden, så inga dubbletter uppstår.
        $reminderId = flow_quote_deliver_reminder($tid, $product, $res);
        if ($reminderId > 0) {
            flow_quote_deliver_ensure_mail_note($reminderId, $tid);
            flow_quote_deliver_clear_fail_note($reminderId);
        }
        $repo->markDeliverStep('sent', 'sent', $reminderId, $stamp, $nowSql, $idem);
        flow_quote_deliver_mark_thread($tid, $product, $res);
        $repo->markDeliverStep('reminder_created', 'reminder', $reminderId, $stamp, $nowSql, $idem);
        $repo->markDeliverStep('done', 'done', $reminderId, $stamp, $nowSql, $idem);
        if (function_exists('flow_quote_outbox_log')) {
            flow_quote_outbox_log($tid, $product, 'done', 'done', function_exists('flow_quote_outbox_attempts') ? flow_quote_outbox_attempts($idem) : 0);
        }
        unset($GLOBALS['_FLOW_QUOTE_QUEUE_MEM']);

        return ['reminder_id' => $reminderId, 'status' => 'done'];
    });
    // Offertloggen rättas av kön själv (MailQueueDomain efter markSent, med köradens created_at som gräns).

    return $done;
}

/** Rader som stannat på sent. Skickar inget mejl. $minAge hoppar över ett färskt sent. */
function flow_quote_deliver_finish_open(int $limit = 5, int $minAge = 0): int
{
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO) {
        return 0;
    }
    $limit = max(1, min(20, $limit));
    $cut = date('Y-m-d H:i:s', time() - max(0, $minAge));
    try {
        $rows = flow_quote_repo($pdo)->selectFinishOpen($cut, $limit);
    } catch (Throwable) {
        return 0;
    }
    $n = 0;
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        $product = (string) ($row['product'] ?? '');
        $idem = (string) ($row['idem_key'] ?? '');
        if ($tid === '' || $idem === '') {
            continue;
        }
        try {
            flow_quote_deliver_settle($tid, $product, $idem, [
                'offer' => $product,
                'settle_only' => 1,
                'already_sent' => true,
            ]);
            $n++;
        } catch (Throwable) {
        }
    }

    return $n;
}

/** @param array<string, mixed> $res */
function flow_quote_deliver_note_existing_reminder(string $tid): void
{
    if ($tid === '' || !function_exists('flow_inkorg_thread_write')) {
        return;
    }
    try {
        flow_inkorg_thread_write($tid, static function (array $t): array {
            $drafts = (array) ($t['drafts'] ?? []);
            for ($i = count($drafts) - 1; $i >= 0; $i--) {
                if (!is_array($drafts[$i]) || ($drafts[$i]['kind'] ?? '') !== 'note') {
                    continue;
                }
                $body = (string) ($drafts[$i]['body'] ?? '');
                if (!str_contains($body, 'Påminnelse skapad')) {
                    continue;
                }
                $drafts[$i]['body'] = str_replace('Påminnelse skapad', 'Påminnelse fanns redan', $body);
                $t['drafts'] = $drafts;
                break;
            }

            return $t;
        });
    } catch (Throwable) {
    }
}

function flow_quote_deliver_reminder(string $tid, string $product, array $res): int
{
    $email = trim((string) ($res['email'] ?? $res['to'] ?? ''));
    $name = trim((string) ($res['name'] ?? ''));
    if ($name === '' || str_contains($name, '@')) {
        $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : null;
        $better = is_array($meta) ? trim((string) ($meta['customer_name'] ?? '')) : '';
        if (($better === '' || str_contains($better, '@')) && is_array($meta) && is_array($meta['lead_customer'] ?? null)) {
            $better = trim((string) ($meta['lead_customer']['name'] ?? ''));
        }
        if ($better !== '' && !str_contains($better, '@')) {
            $name = $better;
        }
    }
    if ($name === '') {
        $name = $email !== '' ? $email : 'Kund';
    }
    $existing = flow_quote_deliver_reminder_id($tid);
    if ($existing > 0) {
        flow_quote_deliver_apply_owner($existing, $tid, $product, $res);
        // Lead skapar ofta påminnelsen först utan mail:-rad; den hör hemma efter offert.
        flow_quote_deliver_ensure_mail_note($existing, $tid);
        if (!str_contains($name, '@') && function_exists('flow_update_reminder') && function_exists('flow_store')) {
            try {
                $row = flow_store()->getReminder($existing);
                $current = is_array($row) ? trim((string) ($row['customer_name'] ?? '')) : '';
                if ($current === '' || str_contains($current, '@')) {
                    flow_update_reminder(flow_store(), $existing, ['customer' => $name]);
                }
            } catch (Throwable) {
            }
        }

        return $existing;
    }
    if (!function_exists('flow_create_reminder') || !function_exists('flow_store')) {
        return 0;
    }
    $company = flow_quote_deliver_company($tid, $res);
    $offer = $product;
    [$pid, $who] = function_exists('flow_lead_reminder_owner') ? flow_lead_reminder_owner($offer, $company) : ['', ''];
    unset($pid);
    $label = trim((string) ($res['label'] ?? ''));
    if ($label === '' && function_exists('flow_lead_reminder_product_label')) {
        $label = flow_lead_reminder_product_label($offer);
    }
    if ($label === '') {
        $label = $offer;
    }
    $url = flow_tenant_public_url('index.php?p=inkorg&id=') . rawurlencode($tid);
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $thread = is_array($thread) ? $thread : [];
    $msg = function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
    $msg = is_array($msg) ? $msg : [];
    $note = function_exists('flow_inkorg_reminder_seed_note')
        ? flow_inkorg_reminder_seed_note($msg, $thread, 'mail: ' . $url)
        : ('mail: ' . $url);
    $address = trim((string) ($res['address'] ?? ''));
    try {
        $rem = flow_create_reminder(flow_store(), $name . ' – ' . $label, function_exists('flow_today_start') ? flow_today_start() : null, null, null, [
            'customer' => $name,
            'email' => $email,
            'company' => $company,
            'who' => $who,
            'phone' => function_exists('flow_inkorg_auto_reminder_phone') ? flow_inkorg_auto_reminder_phone((string) ($res['phone'] ?? '')) : (string) ($res['phone'] ?? ''),
            'address' => $address,
            'thread_id' => $tid,
            'require_postal' => $address !== '',
            'note' => $note,
        ]);
    } catch (Throwable) {
        $again = flow_quote_deliver_reminder_id($tid);
        if ($again > 0) {
            flow_quote_deliver_apply_owner($again, $tid, $product, $res);
            flow_quote_deliver_ensure_mail_note($again, $tid);
        }

        return $again;
    }
    $id = is_array($rem) ? (int) ($rem['id'] ?? 0) : 0;
    if ($id > 0) {
        flow_quote_deliver_apply_owner($id, $tid, $product, $res + ['company' => $company]);
        flow_quote_deliver_ensure_mail_note($id, $tid);
        if (empty($rem['reused']) && function_exists('flow_inkorg_auto_reminder_after_quote')) {
            flow_inkorg_auto_reminder_after_quote($tid, $id);
        }
    }

    return $id;
}


/**
 * Tar bort felmeningen på raden. Text före och efter lämnas kvar.
 * Saknas «Ärendet lämnas till er.» och raden bara är felmeningen tas hela raden.
 */
function flow_quote_deliver_fail_line(string $line): string
{
    $start = 'Offert skickades inte automatiskt';
    $end = 'Ärendet lämnas till er.';
    $pos = mb_strpos($line, $start);
    if ($pos === false) {
        return $line;
    }
    $endAt = mb_strpos($line, $end, $pos);
    if ($endAt !== false) {
        $before = rtrim(mb_substr($line, 0, $pos));
        $after = ltrim(mb_substr($line, $endAt + mb_strlen($end)));
        if ($before === '') {
            return $after;
        }
        if ($after === '') {
            return $before;
        }

        return $before . ' ' . $after;
    }
    if (str_starts_with(trim($line), $start)) {
        return '';
    }

    return rtrim(mb_substr($line, 0, $pos));
}

/**
 * Tar bort felmeningen «Offert skickades inte automatiskt» … «Ärendet lämnas till er.».
 * Samma raduppdelning som reminder.add_note. Övrig text på raden lämnas.
 */
function flow_quote_deliver_clear_fail_note(int $id): void
{
    if ($id < 1 || !function_exists('flow_store') || !function_exists('flow_update_reminder')) {
        return;
    }
    try {
        $rem = flow_store()->getReminder($id);
    } catch (Throwable) {
        return;
    }
    if (!is_array($rem)) {
        return;
    }
    $before = function_exists('flow_reminder_notes_text')
        ? flow_reminder_notes_text($rem)
        : trim((string) ($rem['note'] ?? ''));
    $canon = str_replace(["\r\n", "\r"], "\n", $before);
    $lines = $canon === '' ? [] : preg_split('/\R/u', $canon);
    if (!is_array($lines)) {
        return;
    }
    $kept = [];
    $changed = false;
    foreach ($lines as $line) {
        $line = (string) $line;
        $next = $line;
        for ($n = 0; $n < 5 && mb_strpos($next, 'Offert skickades inte automatiskt') !== false; $n++) {
            $stripped = flow_quote_deliver_fail_line($next);
            if ($stripped === $next) {
                break;
            }
            $next = $stripped;
        }
        if ($next !== $line) {
            $changed = true;
        }
        if (trim($next) === '') {
            continue;
        }
        $kept[] = $next;
    }
    if (!$changed) {
        return;
    }
    while ($kept !== [] && trim((string) $kept[array_key_last($kept)]) === '') {
        array_pop($kept);
    }
    $after = implode("\n", $kept);
    try {
        flow_update_reminder(flow_store(), $id, ['note' => $after]);
    } catch (Throwable) {
    }
}

/** Se till att påminnelsen har kortlänken mail: till ärendet. */
function flow_quote_deliver_ensure_mail_note(int $id, string $tid): void
{
    if ($id < 1 || $tid === '') {
        return;
    }
    if (function_exists('flow_auto_reminder_ensure_mail') && function_exists('flow_store')) {
        try {
            $rem = flow_store()->getReminder($id);
        } catch (Throwable) {
            $rem = null;
        }
        if (!is_array($rem)) {
            $rem = ['id' => $id, 'note' => ''];
        }
        flow_auto_reminder_ensure_mail($rem, $tid);

        return;
    }
    $url = function_exists('flow_lead_mail_url')
        ? flow_lead_mail_url($tid)
        : (flow_tenant_public_url('index.php?p=inkorg&id=') . rawurlencode($tid));
    $line = 'mail: ' . $url;
    if (!function_exists('flow_store') || !function_exists('flow_update_reminder')) {
        return;
    }
    try {
        $rem = flow_store()->getReminder($id);
    } catch (Throwable) {
        return;
    }
    if (!is_array($rem)) {
        return;
    }
    $note = (string) ($rem['note'] ?? '');
    // Andra villkoret är historisk matchning: äldre anteckningar har den hårdkodade app.example.com-raden.
    // Det är ingen länk som skickas; det hindrar bara en dubblettrad efter bytet av public_base.
    // Tredje matchningen: raden som skrevs mot flow före kundvärden (flow_tenant_public_url).
    if (str_contains($note, $line) || str_contains($note, 'mail: https://app.example.com/index.php?p=inkorg&id=')
        || str_contains($note, 'mail: ' . flow_public_url('index.php?p=inkorg&id=') . rawurlencode($tid))) {
        return;
    }
    $note = rtrim($note);
    $note = $note === '' ? $line : $note . "\n" . $line;
    try {
        flow_update_reminder(flow_store(), $id, ['note' => $note]);
    } catch (Throwable) {
    }
}

function flow_quote_deliver_reminder_id(string $tid): int
{
    if ($tid === '') {
        return 0;
    }
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if ($pdo instanceof PDO) {
        try {
            $id = flow_reminders_latest_id_for_thread($pdo, $tid);
            if ($id > 0) {
                return $id;
            }
        } catch (Throwable) {
        }
    }
    if (function_exists('flow_lead_find_reminder')) {
        $email = '';
        if (function_exists('flow_auto_thread_by_id') && function_exists('flow_auto_quote_lead_message') && function_exists('flow_lead_customer')) {
            $thread = flow_auto_thread_by_id($tid);
            if (is_array($thread)) {
                $email = mb_strtolower(trim((string) (flow_lead_customer(flow_auto_quote_lead_message($thread))['email'] ?? '')));
            }
        }
        $found = flow_lead_find_reminder($tid, $email);
        if (is_array($found) && (int) ($found['id'] ?? 0) > 0) {
            return (int) $found['id'];
        }
    }

    return 0;
}

/**
 * Byter bara en avslutande «okänd produkt» i titeln mot produktetiketten. Fristående: offertko-jobbet har inte alltid
 * lead_kund.php laddad, och då gör flow_lead_reminder_apply_owner ingenting (tyst), så titeln blev kvar.
 */
function flow_quote_deliver_fix_unknown_title(int $id, string $product): void
{
    if ($id < 1 || !function_exists('flow_update_reminder') || !function_exists('flow_store')) {
        return;
    }
    $p = str_replace([' ', '_', '-'], '', mb_strtolower(trim($product)));
    $label = ['laddbox' => 'Elbilsladdare', 'elbilsladdare' => 'Elbilsladdare', 'laddare' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Solceller med batteri', 'solceller' => 'Solceller med batteri', 'sol+batteri' => 'Sol+batteri'][$p] ?? '';
    if ($label === '') {
        return;
    }
    try {
        $row = flow_store()->getReminder($id);
        $title = is_array($row) ? trim((string) ($row['title'] ?? '')) : '';
        if ($title !== '' && preg_match('/okänd produkt\s*$/iu', $title) === 1) {
            $next = preg_replace('/okänd produkt\s*$/iu', $label, $title);
            if (is_string($next) && $next !== $title) {
                flow_update_reminder(flow_store(), $id, ['title' => $next]);
            }
        }
    } catch (Throwable) {
    }
}

/** @param array<string, mixed> $res */
function flow_quote_deliver_apply_owner(int $id, string $tid, string $product, array $res): void
{
    if ($id < 1 || !function_exists('flow_store')) {
        return;
    }
    if (function_exists('flow_lead_reminder_apply_owner')) {
        try {
            $rem = flow_store()->getReminder($id);
        } catch (Throwable) {
            $rem = null;
        }
        if (!is_array($rem)) {
            $rem = ['id' => $id];
        }
        $company = flow_quote_deliver_company($tid, $res);
        try {
            flow_lead_reminder_apply_owner($rem, $product, $company, $tid);
        } catch (Throwable) {
        }
    }
    flow_quote_deliver_fix_unknown_title($id, $product);
}

/** @param array<string, mixed> $res */
function flow_quote_deliver_company(string $tid, array $res): string
{
    $company = trim((string) ($res['company'] ?? ''));
    if ($company !== '') {
        return $company;
    }
    if ($tid !== '' && function_exists('flow_auto_thread_by_id') && function_exists('flow_inkorg_thread_company')) {
        $thread = flow_auto_thread_by_id($tid);
        if (is_array($thread)) {
            $company = (string) flow_inkorg_thread_company($thread);
        }
    }

    return $company !== '' ? $company : 'hq';
}

/** @param array<string, mixed> $res */
function flow_quote_deliver_mark_thread(string $tid, string $product, array $res): void
{
    $from = trim((string) ($res['from'] ?? ''));
    try {
        if (function_exists('flow_quote_send_commit')) {
            flow_quote_send_commit($tid, $from, 'auto', 'system', $product, $tid . '|' . $product, 'offert', []);
        }
        if (function_exists('flow_auto_quote_sent_remember')) {
            $stamp = function_exists('flow_auto_sent_stamp') ? flow_auto_sent_stamp(date('c')) : date('Y-m-d H:i');
            flow_auto_quote_sent_remember($tid, 'note', ['hit' => true, 'date' => $stamp], $product);
        }
    } catch (Throwable) {
    }
    if ($tid === '') {
        return;
    }
    if ((string) ($res['via'] ?? '') === 'mail_queue') {
        return;
    }
    if (!function_exists('flow_inkorg_thread_set')) {
        return;
    }
    try {
        flow_inkorg_thread_set($tid, 'closed', null);
    } catch (Throwable) {
    }
}

/**
 * En gång per dygn, första ticken från 07:00 Stockholm. Skickar inget.
 *
 * @return array<string, mixed>
 */
function flow_quote_watchdog_tick(?int $now = null): array
{
    $now = $now ?? time();
    try {
        $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Stockholm'));
    } catch (Throwable) {
        return ['ok' => true, 'ran' => 0, 'skipped' => 'klocka'];
    }
    if ((int) $local->format('G') < 7) {
        return ['ok' => true, 'ran' => 0, 'skipped' => 'fore-07'];
    }
    $day = $local->format('Y-m-d');
    if (!flow_quote_watchdog_claim($day, $now)) {
        return ['ok' => true, 'ran' => 0, 'skipped' => 'redan'];
    }

    return flow_quote_watchdog($now);
}

function flow_quote_watchdog_claim(string $day, int $now): bool
{
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_ensure_quote_watchdog')) {
        return false;
    }
    $driver = function_exists('flow_quote_outbox_driver') ? flow_quote_outbox_driver($pdo) : 'sqlite';
    try {
        flow_ensure_quote_watchdog($pdo, $driver);
        // quote_watchdog_t har nyckel (tenant_id, day) när migreringen skapat den; i gamla tabellen ger en annan kunds dag nyckelfel (ingen körning)
        $tbl = flow_kt_name('quote_watchdog', $pdo);
        $sql = 'INSERT INTO ' . $tbl . ' (tenant_id, day, ran_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?)';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$day, $now]);
    } catch (Throwable) {
        return false;
    }

    return true;
}

/**
 * Larm, inget utskick. Inte klar efter 30 min, sent utan påminnelse,
 * klassat lead utan kö-rad.
 *
 * @return array<string, mixed>
 */
function flow_quote_watchdog(int $now): array
{
    $late = 0;
    $bare = 0;
    $missing = 0;
    $seenBare = [];
    $cut = $now - 1800;
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if ($pdo instanceof PDO) {
        try {
            $rows = flow_quote_repo($pdo)->selectWatchdogLate($cut);
        } catch (Throwable) {
            $rows = [];
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = (string) ($row['thread_id'] ?? '');
            $product = (string) ($row['product'] ?? '');
            $status = (string) ($row['status'] ?? '');
            if (flow_quote_outbox_mail_done($status) && flow_quote_deliver_reminder_id($tid) < 1) {
                flow_quote_watchdog_alert('utan-paminnelse', $tid, $product, 'Offert skickad utan påminnelse. tråd ' . $tid . ', produkt ' . $product . '.');
                $bare++;
                $seenBare[$tid . '|' . $product] = true;
                continue;
            }
            if ($status === 'done') {
                continue;
            }
            flow_quote_watchdog_alert('inte-klar', $tid, $product, 'Offert inte klar efter 30 min. tråd ' . $tid . ', produkt ' . $product . ', status ' . $status . '.');
            $late++;
        }
        try {
            $openRows = flow_quote_repo($pdo)->selectWatchdogOpen();
        } catch (Throwable) {
            $openRows = [];
        }
        foreach ($openRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = (string) ($row['thread_id'] ?? '');
            $product = (string) ($row['product'] ?? '');
            if (isset($seenBare[$tid . '|' . $product]) || flow_quote_deliver_reminder_id($tid) > 0) {
                continue;
            }
            flow_quote_watchdog_alert('utan-paminnelse', $tid, $product, 'Offert skickad utan påminnelse. tråd ' . $tid . ', produkt ' . $product . '.');
            $bare++;
        }
    }
    $seen = flow_quote_watchdog_seen();
    foreach (flow_quote_watchdog_leads($now) as $lead) {
        if (flow_quote_watchdog_alert('saknar-ko', (string) $lead['thread_id'], (string) $lead['product'], 'Ny lead utan offertkö. tråd ' . $lead['thread_id'] . ', produkt ' . $lead['product'] . '.', $seen)) {
            $missing++;
        }
    }

    return ['ok' => true, 'ran' => 1, 'sent' => 0, 'would_send' => false, 'late' => $late, 'bare' => $bare, 'missing' => $missing];
}

/**
 * Nya leads som kön borde ha tagit men inte har. Samma prövning som kön (flow_auto_quote_admit_eligible), bara läsning.
 * Filial (mhs-, branch_hs_kim), trådar med en rad i offertloggen och lead utan påminnelse som inte är formulärlead
 * (kön tar dem aldrig) hoppas över. Offertloggen läses i ett svep efter loopen.
 *
 * @return list<array{thread_id:string,product:string}>
 */
function flow_quote_watchdog_leads(?int $now = null): array
{
    if (!function_exists('flow_inkorg_threads') || !function_exists('flow_auto_quote_admit_eligible')) {
        return [];
    }
    $cand = [];
    $days = function_exists('flow_auto_offer_window_days') ? flow_auto_offer_window_days() : 7;
    $cut = ($now ?? time()) - $days * 86400;
    foreach (flow_inkorg_threads() as $thread) {
        if (count($cand) >= 150) {
            break;
        }
        if (!is_array($thread) || !empty($thread['deleted'])) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        if ($tid === '' || str_starts_with($tid, 'mhs-') || !empty($thread['branch_hs_kim'])) {
            continue;
        }
        $first = is_array($thread['first'] ?? null) ? $thread['first'] : (is_array($thread['messages'][0] ?? null) ? $thread['messages'][0] : []);
        $when = 0;
        foreach ([$first['date'] ?? '', $first['received_at'] ?? '', $thread['created_at'] ?? '', $thread['updated_at'] ?? ''] as $raw) {
            $when = strtotime((string) $raw) ?: 0;
            if ($when > 0) {
                break;
            }
        }
        if ($when > 0 && $when < $cut) {
            continue;
        }
        $offer = flow_auto_quote_admit_eligible($thread);
        if ($offer === '') {
            continue;
        }
        // Kön tar bara lead med påminnelse, eller formulärlead (som den skapar påminnelsen för).
        $rem = function_exists('flow_lead_find_reminder') ? flow_lead_find_reminder($tid, '') : null;
        $hasRem = is_array($rem) && (int) ($rem['id'] ?? 0) > 0;
        if (!$hasRem && !(function_exists('flow_auto_form_lead_msg') && flow_auto_form_lead_msg($first))) {
            continue;
        }
        $row = function_exists('flow_quote_outbox_idem_row')
            ? flow_quote_outbox_idem_row(flow_quote_outbox_idem($tid, $offer))
            : null;
        $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
        if ($status !== '' && $status !== 'absent') {
            continue;
        }
        $cand[] = ['thread_id' => $tid, 'product' => $offer];
    }
    $logged = flow_quote_watchdog_logged(array_column($cand, 'thread_id'));

    return array_values(array_filter($cand, static fn (array $c): bool => !isset($logged[$c['thread_id'] . '|' . $c['product']])));
}

/**
 * Trådar och produktfamiljer som har en rad i offertloggen, ett uppslag för alla kandidater.
 *
 * @param list<string> $tids
 * @return array<string, true>
 */
function flow_quote_watchdog_logged(array $tids): array
{
    $out = [];
    $pdo = $tids !== [] && function_exists('flow_offert_logg_pdo') ? flow_offert_logg_pdo() : null;
    if (!$pdo instanceof PDO) {
        return $out;
    }
    try {
        $ph = implode(',', array_fill(0, count($tids), '?'));
        // Bara ?-platshållare byggs in, värdena binds i execute.
        $sql = 'SELECT arende, produkt FROM offert_logg WHERE tenant_id = ? AND arende IN (' . $ph . ')';
        $q = $pdo->prepare($sql);
        $q->execute([flow_tenant_param(), ...$tids]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['arende'] . '|' . flow_offert_logg_familj((string) $r['produkt'])] = true;
        }
    } catch (Throwable) {
    }

    return $out;
}

/**
 * Vaktens tidigare saknar-ko-rader i notis_history, ett uppslag. Bara läsning.
 *
 * @return array<string, true>
 */
function flow_quote_watchdog_seen(): array
{
    $out = [];
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO) {
        return $out;
    }
    try {
        foreach (flow_notis_repo($pdo)->whySeenLike('offert-vakt', 'Ny lead utan offertkö.') as $why) {
            $out[$why] = true;
        }
    } catch (Throwable) {
        // tabellen saknas ännu: första larmet skapar den
    }

    return $out;
}

function flow_quote_watchdog_window_days(): int
{
    return function_exists('flow_auto_offer_window_days') ? flow_auto_offer_window_days() : 7;
}

function flow_quote_watchdog_alert(string $kind, string $tid, string $product, string $message, array &$seen = []): bool
{
    $why = function_exists('mb_substr') ? mb_substr($message, 0, 180, 'UTF-8') : substr($message, 0, 180);
    if ($kind === 'saknar-ko') {
        if (isset($seen[$why])) {
            return false; // en tråd och produkt larmas högst en gång
        }
        $seen[$why] = true;
    }
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('offert', $message, [
            'fingerprint' => hash('sha256', 'quote-watch|' . $kind . '|' . $tid . '|' . $product),
            'dedupe_seconds' => $kind === 'saknar-ko' ? (flow_quote_watchdog_window_days() + 1) * 86400 : 86400,
            'skip_request' => true,
            'level' => 'info',
        ]);
    }
    $pdo = function_exists('flow_quote_outbox_pdo') ? flow_quote_outbox_pdo() : null;
    if (!$pdo instanceof PDO) {
        return true;
    }
    $driver = function_exists('flow_quote_outbox_driver') ? flow_quote_outbox_driver($pdo) : 'sqlite';
    if (function_exists('flow_ensure_notis_history')) {
        try {
            flow_ensure_notis_history($pdo, $driver === 'mysql' ? 'mysql' : 'sqlite');
        } catch (Throwable) {
        }
    }
    try {
        flow_notis_repo($pdo)->insertHistory('offert-vakt', date('Y-m-d H:i:s'), 0, 0, $why);
    } catch (Throwable) {
    }

    return true;
}

