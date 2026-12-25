<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/esign_store.php';
require_once __DIR__ . '/esign_events.php';
require_once __DIR__ . '/esign_notify.php';
require_once __DIR__ . '/fullmakt/FullmaktRepository.php';

/**
 * Tickens enda ingång för e-signering v2.
 * Budget i millisekunder. Högst några påminnelser, utgångar och Skickat-kollar.
 * Kastar inte. Anropar inte send_guard_drain.
 */
function flow_esign_tick(int $budgetMs = 800): void
{
    $deadline = microtime(true) + (max(50, min(2000, $budgetMs)) / 1000);
    try {
        $pdo = flow_esign_store_pdo();
        if ($pdo instanceof PDO) {
            flow_esign_store_ensure($pdo);
        }
        flow_esign_expire_due($deadline, 5);
        flow_esign_remind_due($deadline, 3);
        flow_esign_verify_sent_due($deadline, 2);
    } catch (Throwable) {
    }
}

function flow_esign_reminders_tick(?PDO $pdo = null): void
{
    unset($pdo);
    flow_esign_tick(800);
}

function flow_esign_expire_due(float $deadline, int $max): void
{
    if (microtime(true) >= $deadline || $max < 1) {
        return;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO || !function_exists('flow_migrate_ident') || !function_exists('fullmakt_load_doc')) {
        return;
    }
    try {
        $rows = flow_fullmakt_expire_rows($pdo, flow_esign_clock()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    } catch (Throwable) {
        return;
    }
    $now = flow_esign_clock();
    $done = 0;
    foreach ($rows as $row) {
        if ($done >= $max || microtime(true) >= $deadline || !is_array($row)) {
            break;
        }
        $token = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($row['token'] ?? '')) ?? '';
        if ($token === '') {
            continue;
        }
        $doc = fullmakt_load_doc($token);
        if (!is_array($doc) || !flow_esign_is_v2($doc)) {
            continue;
        }
        $status = strtolower(trim((string) ($doc['status'] ?? '')));
        if (in_array($status, ['signed', 'revoked', 'expired', 'declined', 'draft'], true)) {
            continue;
        }
        $exp = function_exists('fullmakt_expires_at') ? fullmakt_expires_at($doc) : null;
        if (!$exp instanceof DateTimeImmutable || $now <= $exp) {
            continue;
        }
        $doc['status'] = 'expired';
        $doc['expired_at'] = $now->format(DateTimeInterface::ATOM);
        try {
            if (function_exists('fullmakt_save_pending')) {
                fullmakt_save_pending($doc);
            }
            if (function_exists('flow_esign_sync_expires_column')) {
                flow_esign_sync_expires_column($token, (string) $doc['expires_at']);
            }
        } catch (Throwable) {
            continue;
        }
        flow_esign_event_once($token, null, 'expired', ['actor' => 'system', 'detail' => 'giltighet']);
        $done++;
    }
}

function flow_esign_remind_due(float $deadline, int $max): void
{
    if (microtime(true) >= $deadline || $max < 1) {
        return;
    }
    $pdo = flow_esign_store_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    try {
        $table = flow_esign_sql_ident($pdo, 'esign_signers');
        // Bara signerare skickade inom 30 dagar. Gamla rader tar annars alltid platsen i LIMIT 40.
        // Datumprefixet är en grov SQL-gräns; exakt ålder kontrolleras i PHP nedan.
        $nowTs = flow_esign_clock()->getTimestamp();
        $cutoff = gmdate('Y-m-d', $nowTs - 31 * 86400);
        // Signerare som ännu inte nått dag 2, och de som redan fått påminnelse 2, tar inte platserna (fynd 13).
        $twoDaysAgo = gmdate('Y-m-d\TH:i:s\Z', $nowTs - 2 * 86400);
        $reminders = flow_esign_sql_ident($pdo, 'esign_reminders');
        $stmt = $pdo->prepare(
            'SELECT * FROM ' . $table
            . ' WHERE tenant_id = ? AND role = \'signer\' AND sent_at <> \'\' AND sent_at >= ? AND sent_at <= ? AND signed_at = \'\' AND declined_at = \'\''
            . ' AND status NOT IN (\'signed\', \'declined\')'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $reminders . ' WHERE tenant_id = ? AND signer_id = ' . $table . '.id AND reminder_no = 2)'
            . ' ORDER BY sent_at LIMIT 40'
        );
        $stmt->execute([flow_tenant_param(), $cutoff, $twoDaysAgo, flow_tenant_param()]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return;
    }
    $sent = 0;
    $docs = [];
    foreach ($rows as $signer) {
        if ($sent >= $max || microtime(true) >= $deadline || !is_array($signer)) {
            break;
        }
        $sentAt = strtotime((string) ($signer['sent_at'] ?? ''));
        if ($sentAt === false) {
            continue;
        }
        $age = $nowTs - $sentAt;
        if ($age > 30 * 86400) {
            continue;
        }
        $want = 0;
        if ($age >= 5 * 86400) {
            $want = 2;
        } elseif ($age >= 2 * 86400) {
            $want = 1;
        }
        if ($want < 1) {
            continue;
        }
        $docToken = (string) ($signer['doc_token'] ?? '');
        if (!isset($docs[$docToken]) && function_exists('fullmakt_load_doc')) {
            $loaded = fullmakt_load_doc($docToken);
            $docs[$docToken] = is_array($loaded) ? $loaded : null;
        }
        $doc = $docs[$docToken] ?? null;
        if (!is_array($doc) || !flow_esign_is_v2($doc)) {
            continue;
        }
        $status = strtolower(trim((string) ($doc['status'] ?? '')));
        if (in_array($status, ['signed', 'revoked', 'expired', 'declined', 'draft'], true)) {
            continue;
        }
        $exp = function_exists('fullmakt_expires_at') ? fullmakt_expires_at($doc) : null;
        if ($exp instanceof DateTimeImmutable && flow_esign_clock() > $exp) {
            continue;
        }
        $number = 0;
        for ($n = 1; $n <= $want; $n++) {
            if (!flow_esign_reminder_claimed((int) ($signer['id'] ?? 0), $n)) {
                $number = $n;
                break;
            }
        }
        if ($number < 1) {
            continue;
        }
        if (!flow_esign_remind_one($doc, $signer, $number, 'auto')) {
            continue;
        }
        $sent++;
    }
}

/**
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $signer
 */
function flow_esign_remind_one(array $doc, array $signer, int $number, string $mode): bool
{
    $id = (int) ($signer['id'] ?? 0);
    $token = (string) ($doc['token'] ?? '');
    $email = trim((string) ($signer['email'] ?? ''));
    $personal = (string) ($signer['token'] ?? '');
    if ($id < 1 || $email === '' || $personal === '' || !function_exists('fullmakt_sign_url')) {
        return false;
    }
    $claimed = false;
    if ($mode !== 'manual') {
        if (!flow_esign_reminder_claim($id, $number, $token)) {
            return false;
        }
        $claimed = true;
    }
    $title = trim((string) ($doc['title'] ?? 'Dokument'));
    if ($title === '') {
        $title = 'Dokument';
    }
    $name = trim((string) ($signer['name'] ?? ''));
    $hello = $name !== '' ? 'Hej ' . $name . ',' : 'Hej,';
    $url = fullmakt_sign_url($personal);
    $body = $hello . "\n\nDokumentet \"" . $title . "\" väntar på din underskrift.\n\nLänk: " . $url . "\n";
    $result = flow_esign_mail_send($email, 'Påminnelse: ' . $title, $body, $mode === 'manual' ? 'manual' : 'auto', null, null, $token);
    $queued = flow_esign_mail_queued($result);
    $ok = !empty($result['ok']) && !$queued;
    if (!$ok && !$queued) {
        if ($claimed) {
            flow_esign_reminder_finish($id, $number, 'drop', '');
        }

        return false;
    }
    if ($claimed) {
        flow_esign_reminder_finish($id, $number, $queued ? 'queued' : 'sent', (string) ($result['id'] ?? ''));
    }
    $detail = $mode === 'manual' ? 'manuell' : ('dag ' . ($number === 2 ? '5' : '2'));
    if ($queued) {
        flow_esign_event($token, $id, 'reminder_queued', [
            'actor' => $mode === 'manual' ? flow_esign_event_actor() : 'system',
            'detail' => $detail,
        ]);

        return true;
    }
    if (!empty($result['sent_unverified'])) {
        $detail .= ' verifieras';
    }
    flow_esign_event($token, $id, 'reminded', [
        'actor' => $mode === 'manual' ? flow_esign_event_actor() : 'system',
        'detail' => $detail,
    ]);
    if (!empty($result['ref'])) {
        flow_esign_sent_check_add((string) $result['ref'], $token, $id, (string) ($result['from'] ?? ''));
    }

    return true;
}

/**
 * Personalens "Påmin nu". Returnerar skickad, koad, mejl eller nyss.
 *
 * @param array<string, mixed> $doc
 */
function flow_esign_remind_now(array $doc, int $signerId): string
{
    if (!flow_esign_is_v2($doc) || $signerId < 1) {
        return 'hittades';
    }
    $status = strtolower(trim((string) ($doc['status'] ?? '')));
    // Giltigheten kan ha passerat före ticken markerat dokumentet som utgånget.
    if (in_array($status, ['signed', 'revoked', 'expired', 'declined', 'draft'], true) || (function_exists('fullmakt_is_expired') && fullmakt_is_expired($doc))) {
        return 'hittades';
    }
    $signer = flow_esign_signer_by_id($signerId);
    if (!is_array($signer) || (string) ($signer['doc_token'] ?? '') !== (string) ($doc['token'] ?? '')) {
        return 'hittades';
    }
    $signerStatus = strtolower((string) ($signer['status'] ?? ''));
    if (in_array($signerStatus, ['signed', 'declined'], true)) {
        return 'hittades';
    }
    if (flow_esign_remind_recent($signerId, (string) ($doc['token'] ?? ''))) {
        return 'nyss';
    }
    $ok = flow_esign_remind_one($doc, $signer, 0, 'manual');
    if (!$ok) {
        return 'mejl';
    }
    $events = flow_esign_events((string) ($doc['token'] ?? ''));
    $last = $events === [] ? [] : $events[count($events) - 1];
    if ((string) ($last['event'] ?? '') === 'reminder_queued') {
        if (session_status() === PHP_SESSION_ACTIVE && function_exists('flow_esign_queue_note')) {
            $_SESSION['flow_esign_queue_note'] = 'Påminnelsen är köad och skickas tidigast om 5 minuter. Kortet visar Köad tills den har gått.';
        }

        return 'koad';
    }

    return 'pamind';
}

function flow_esign_remind_recent(int $signerId, string $docToken): bool
{
    $now = flow_esign_clock()->getTimestamp();
    foreach (flow_esign_events($docToken) as $event) {
        if ((int) ($event['signer_id'] ?? 0) !== $signerId) {
            continue;
        }
        if ((string) ($event['event'] ?? '') !== 'reminded' && (string) ($event['event'] ?? '') !== 'reminder_queued') {
            continue;
        }
        if (!str_starts_with((string) ($event['detail'] ?? ''), 'manuell')) {
            continue;
        }
        $at = strtotime((string) ($event['at'] ?? ''));
        if ($at !== false && ($now - $at) < 60) {
            return true;
        }
    }

    return false;
}

function flow_esign_verify_sent_due(float $deadline, int $max): void
{
    if (microtime(true) >= $deadline || $max < 1) {
        return;
    }
    $lookup = $GLOBALS['FLOW_ESIGN_SENT_LOOKUP'] ?? null;
    $stub = is_callable($lookup);
    if (!$stub) {
        if (!empty($GLOBALS['FLOW_TEST']) || getenv('FLOW_TEST') === '1' || getenv('FULLMAKT_DISABLE_MAIL') === '1') {
            return;
        }
        if (!function_exists('flow_graph_configured') || !flow_graph_configured() || !function_exists('flow_graph_api')) {
            return;
        }
    }
    foreach (flow_esign_sent_check_pending($max) as $row) {
        if (microtime(true) >= $deadline || !is_array($row)) {
            break;
        }
        $ref = (string) ($row['ref'] ?? '');
        if ($ref === '') {
            continue;
        }
        // Rader som inte hittas inom ett dygn ger upp, annars fastnar de två äldsta i kön för alltid (fynd 12).
        $createdAt = strtotime((string) ($row['created_at'] ?? ''));
        if ($createdAt !== false && flow_esign_clock()->getTimestamp() - $createdAt > 86400) {
            flow_esign_sent_check_done($ref, 'timeout');
            continue;
        }
        $found = false;
        if ($stub) {
            $found = (bool) $lookup($row);
        } else {
            $box = trim((string) ($row['mailbox'] ?? ''));
            if ($box === '') {
                continue;
            }
            $q = 'users/' . rawurlencode($box) . '/mailFolders/sentitems/messages?$top=15&$orderby=sentDateTime%20desc&$select=internetMessageHeaders';
            try {
                $list = flow_graph_api('GET', $q);
            } catch (Throwable) {
                continue;
            }
            foreach ((array) ($list['body']['value'] ?? []) as $message) {
                foreach ((array) ($message['internetMessageHeaders'] ?? []) as $header) {
                    if (flow_ext_ref_header_match([$header], $ref)) {
                        $found = true;
                        break 2;
                    }
                }
            }
        }
        if (!$found) {
            continue;
        }
        flow_esign_sent_check_done($ref, 'verified');
        $signerId = (int) ($row['signer_id'] ?? 0);
        flow_esign_event((string) ($row['doc_token'] ?? ''), $signerId > 0 ? $signerId : null, 'delivered', [
            'actor' => 'system',
            'detail' => 'sent_verified',
        ]);
    }
}
