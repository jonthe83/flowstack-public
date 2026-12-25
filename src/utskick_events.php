<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_suppress.php';

function flow_utskick_audit(PDO $pdo, string $action, int $campaignId, string $detail): void
{
    $detail = str_replace(["\r", "\n"], ' ', $detail);
    if (strlen($detail) > 180) {
        $detail = substr($detail, 0, 180);
    }
    $actor = flow_utskick_actor();
    if (strlen($actor) > 191) {
        $actor = substr($actor, 0, 191);
    }
    try {
        $pdo->prepare(
            'INSERT INTO utskick_audit (tenant_id, actor, action, campaign_id, detail, happened_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
        )->execute([$actor, substr($action, 0, 40), $campaignId, $detail, flow_utskick_now()]);
    } catch (Throwable) {
    }
}

function flow_utskick_event(
    PDO $pdo,
    int $campaignId,
    int $recipientId,
    string $email,
    string $type,
    ?int $linkIndex,
    string $providerId,
    string $reason
): void {
    if (strlen($reason) > 180) {
        $reason = substr($reason, 0, 180);
    }
    if (strlen($providerId) > 191) {
        $providerId = substr($providerId, 0, 191);
    }
    try {
        $pdo->prepare(
            'INSERT INTO mail_events (tenant_id, campaign_id, recipient_id, email, event_type, link_index, happened_at, provider_message_id, raw_reason)
             VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $campaignId,
            $recipientId,
            flow_utskick_email($email),
            substr($type, 0, 20),
            $linkIndex,
            flow_utskick_now(),
            $providerId,
            $reason,
        ]);
    } catch (Throwable) {
    }
}

/**
 * @return array<string, mixed>|null
 */
function flow_utskick_recipient_row(PDO $pdo, int $recipientId, string $providerId, int $campaignId, string $email): ?array
{
    if ($recipientId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM newsletter_recipients WHERE tenant_id = ? AND id = ?');
        $stmt->execute([flow_tenant_param(), $recipientId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
    }
    if ($providerId !== '') {
        $stmt = $pdo->prepare('SELECT * FROM newsletter_recipients WHERE tenant_id = ? AND provider_message_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([flow_tenant_param(), substr($providerId, 0, 191)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
    }
    $email = flow_utskick_email($email);
    if ($campaignId > 0 && $email !== '') {
        $stmt = $pdo->prepare('SELECT * FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ? AND email = ?');
        $stmt->execute([flow_tenant_param(), $campaignId, $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
    }

    return null;
}

/**
 * @param array{type:string,email:string,provider_message_id:string,campaign_id:int,recipient_id:int,at:string,raw_reason:string} $event
 */
function flow_utskick_ingest_event(PDO $pdo, array $event): void
{
    $type = (string) ($event['type'] ?? '');
    $email = flow_utskick_email((string) ($event['email'] ?? ''));
    if ($type === '' || $email === '') {
        return;
    }
    $campaignId = (int) ($event['campaign_id'] ?? 0);
    $recipientId = (int) ($event['recipient_id'] ?? 0);
    $providerId = (string) ($event['provider_message_id'] ?? '');
    $reason = (string) ($event['raw_reason'] ?? '');
    $row = flow_utskick_recipient_row($pdo, $recipientId, $providerId, $campaignId, $email);
    if (is_array($row)) {
        $campaignId = (int) ($row['campaign_id'] ?? $campaignId);
        $recipientId = (int) ($row['id'] ?? $recipientId);
        if ($email === '') {
            $email = (string) ($row['email'] ?? '');
        }
    }
    $link = null;
    flow_utskick_event($pdo, $campaignId, $recipientId, $email, $type, $link, $providerId, $reason);
    if (!is_array($row)) {
        if ($type === 'complaint') {
            flow_utskick_suppress($email, 'complaint', $campaignId > 0 ? $campaignId : null, 'webhook');
        } elseif ($type === 'bounce_hard') {
            flow_utskick_suppress($email, 'hard_bounce', $campaignId > 0 ? $campaignId : null, 'webhook');
        } elseif ($type === 'unsubscribe') {
            flow_utskick_suppress($email, 'unsub', $campaignId > 0 ? $campaignId : null, 'webhook');
        }

        return;
    }
    $now = flow_utskick_now();
    $id = (int) $row['id'];
    if ($type === 'open') {
        $pdo->prepare(
            'UPDATE newsletter_recipients
             SET open_count = open_count + 1,
                 first_open_at = CASE WHEN first_open_at IS NULL OR first_open_at = \'\' THEN ? ELSE first_open_at END,
                 updated_at = ?
             WHERE tenant_id = ? AND id = ?'
        )->execute([$now, $now, flow_tenant_param(), $id]);

        return;
    }
    if ($type === 'click') {
        $pdo->prepare('UPDATE newsletter_recipients SET click_count = click_count + 1, updated_at = ? WHERE tenant_id = ? AND id = ?')->execute([$now, flow_tenant_param(), $id]);

        return;
    }
    if ($type === 'delivered') {
        return;
    }
    if ($type === 'bounce_hard' || $type === 'complaint' || $type === 'unsubscribe') {
        $reasonName = $type === 'complaint' ? 'complaint' : ($type === 'unsubscribe' ? 'unsub' : 'hard_bounce');
        flow_utskick_suppress($email, $reasonName, $campaignId, 'webhook');
        $pdo->prepare("UPDATE newsletter_recipients SET status = 'suppressed', updated_at = ? WHERE tenant_id = ? AND id = ?")->execute([$now, flow_tenant_param(), $id]);

        return;
    }
    if ($type === 'bounce_soft') {
        $soft = (int) ($row['soft_bounces'] ?? 0) + 1;
        if ($soft >= 3) {
            flow_utskick_suppress($email, 'hard_bounce', $campaignId, 'soft_bounce_3');
            $pdo->prepare(
                "UPDATE newsletter_recipients SET status = 'suppressed', soft_bounces = ?, updated_at = ? WHERE tenant_id = ? AND id = ?"
            )->execute([$soft, $now, flow_tenant_param(), $id]);

            return;
        }
        $attempts = (int) ($row['attempts'] ?? 0) + 1;
        $delay = min(3600, 2 ** max(1, $attempts));
        $retryAt = flow_utskick_format_unix(flow_utskick_unix() + $delay);
        $pdo->prepare(
            "UPDATE newsletter_recipients
             SET status = 'retry', soft_bounces = ?, attempts = ?, retry_at = ?, updated_at = ?
             WHERE tenant_id = ? AND id = ?"
        )->execute([$soft, $attempts, $retryAt, $now, flow_tenant_param(), $id]);
    }
}
