<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/InboxSentRepository.php';

/**
 * Skickat-loggen. Via, aktör, idempotens och matchning mot offertmejl.
 * SQL ligger i InboxSentRepository. Inget utskick.
 * Negativa belopp och personnummer i kopian lämnas.
 */

/**
 * Fryst kopia av ett manuellt svar eller systemmejl: mottagare, ämne, text och tid.
 * Samma kodning som offertens snapshot (flow_snapshots_encode). Tomma fält fylls inte i efteråt
 * om raden redan har en kopia.
 *
 * @return array<string, mixed>
 */
function flow_inbox_sent_mail_snapshot(string $recipient, string $subject, string $body, string $at = ''): array
{
    $at = trim($at);
    if ($at === '') {
        $at = function_exists('flow_snapshots_now') ? flow_snapshots_now() : date('c');
    }
    $snap = [
        'name' => '',
        'address' => '',
        'email' => trim($recipient),
        'phone' => '',
        'owners' => [],
        'at' => $at,
        'source' => 'send',
        'recipient' => trim($recipient),
        'subject' => trim($subject),
        'body' => $body,
    ];
    if (function_exists('flow_snapshots_normalize')) {
        return flow_snapshots_normalize($snap);
    }

    return $snap;
}

/**
 * Sparar via, actor och den From-adress som faktiskt användes. Ingen mottagaradress i kolumnerna.
 * idem gör samma utskick till en rad: ett senare anrop med samma nyckel skriver inte en till.
 * En kopia som redan ligger på raden skrivs inte om. Saknas den fylls snapshot_json en gång.
 *
 * @param array{from?:string,idem?:string,outcome?:string,channel?:string,snapshot?:array<string,mixed>} $extra
 */
function flow_inbox_sent_record(string $threadId, string $via, string $actor, string $kind = '', array $extra = []): void
{
    if ($via !== 'auto' && $via !== 'manual') {
        $via = 'manual';
    }
    $actor = trim($actor);
    if ($via === 'auto') {
        $actor = 'system';
    } elseif ($actor === '') {
        $actor = flow_inbox_sent_actor('manual');
    }
    $from = mb_substr(trim((string) ($extra['from'] ?? '')), 0, 191);
    $idem = trim((string) ($extra['idem'] ?? ''));
    $bodyHash = '';
    if ($idem !== '') {
        $bodyHash = preg_match('/^[a-f0-9]{64}$/', $idem) === 1 ? $idem : hash('sha256', $idem);
    }
    $outcome = mb_substr(trim((string) ($extra['outcome'] ?? '')), 0, 32);
    $channel = mb_substr(trim((string) ($extra['channel'] ?? '')), 0, 16);
    $snapJson = '';
    if (isset($extra['snapshot']) && is_array($extra['snapshot']) && function_exists('flow_snapshots_encode')) {
        $snapJson = flow_snapshots_encode($extra['snapshot']);
    }
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable $e) {
        unset($e);
        return;
    }
    if (!$store instanceof FlowPdoStore || !function_exists('flow_ensure_inbox_sent')) {
        return;
    }
    $repo = flow_inbox_sent_repo($store->pdo());
    $repo->ensure();
    $threadId = mb_substr($threadId, 0, 191);
    $kind = mb_substr($kind, 0, 32);
    // Kontroll och insert under lås per kund och utskick (CLA-35 33d). Ingen unik nyckel i schemat.
    // Får vi inte låset loggas utskicket ändå: en dubblett är ofarligare än en saknad rad.
    $lock = $bodyHash !== '' && $threadId !== '' ? flow_inbox_sent_lock_name($threadId, $kind, $bodyHash) : '';
    if ($lock !== '' && !flow_inbox_sent_lock_wait($store->pdo(), $lock)) {
        $lock = '';
    }
    try {
        if ($bodyHash !== '' && $threadId !== '') {
            $row = $repo->findIdem($threadId, $kind, $bodyHash);
            if (is_array($row)) {
                $id = (int) ($row['id'] ?? 0);
                if ($from !== '' && trim((string) ($row['from_addr'] ?? '')) === '') {
                    $repo->updateFromAddr($id, $from);
                    $GLOBALS['_FLOW_INBOX_SENT_CACHE'] = null;
                }
                if ($snapJson !== '' && trim((string) ($row['snapshot_json'] ?? '')) === '') {
                    $repo->updateSnapshot($id, $snapJson);
                    $GLOBALS['_FLOW_INBOX_SENT_CACHE'] = null;
                }
                return;
            }
        }
        $repo->insertRow(
            date('c'),
            $threadId,
            $via,
            mb_substr($actor, 0, 191),
            $kind,
            $outcome,
            $channel,
            $bodyHash,
            $from,
            $snapJson
        );
        $GLOBALS['_FLOW_INBOX_SENT_CACHE'] = null;
    } finally {
        if ($lock !== '') {
            flow_db_release_lock($store->pdo(), $lock);
        }
    }
}

/** Lås per kund och utskick: samma tråd, kind och idem ger samma namn. */
function flow_inbox_sent_lock_name(string $threadId, string $kind, string $bodyHash): string
{
    return 'inbox_sent_' . flow_tenant_param() . '_' . substr(hash('sha256', $threadId . "\n" . $kind . "\n" . $bodyHash), 0, 32);
}

/** Väntar kort på låset (ca 2 s). Returnerar false när det inte gick, utan att något annat hänt. */
function flow_inbox_sent_lock_wait(PDO $pdo, string $name): bool
{
    for ($i = 0; $i < 20; $i++) {
        if (flow_db_get_lock($pdo, $name)) {
            return true;
        }
        usleep(100000);
    }

    return false;
}

/** Inloggad användare, eller hook när utskicket kommer utan session. */
function flow_inbox_sent_actor(string $via, string $named = ''): string
{
    if ($via === 'auto') {
        return 'system';
    }
    $email = function_exists('flow_auth_user_email') ? trim((string) flow_auth_user_email()) : '';
    if ($email !== '') {
        return mb_substr($email, 0, 191);
    }
    $named = trim($named);
    if ($named !== '' && !in_array(mb_strtolower($named), ['personal', 'hook', 'system'], true) && !str_starts_with($named, 'Grok')) {
        return mb_substr($named, 0, 191);
    }
    return 'hook';
}

/**
 * @return list<array{id:int,created_at:string,thread_id:string,via:string,actor:string,kind:string,used:bool}>
 */
function flow_inbox_sent_load(): array
{
    if (isset($GLOBALS['_FLOW_INBOX_SENT_CACHE']) && is_array($GLOBALS['_FLOW_INBOX_SENT_CACHE'])) {
        return $GLOBALS['_FLOW_INBOX_SENT_CACHE'];
    }
    $rows = [];
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable $e) {
        unset($e);
        $store = null;
    }
    if ($store instanceof FlowPdoStore && function_exists('flow_ensure_inbox_sent')) {
        $repo = flow_inbox_sent_repo($store->pdo());
        $repo->ensure();
        foreach ($repo->listChronological() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'id' => (int) ($row['id'] ?? 0),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'thread_id' => (string) ($row['thread_id'] ?? ''),
                'via' => (string) ($row['via'] ?? ''),
                'actor' => (string) ($row['actor'] ?? ''),
                'kind' => (string) ($row['kind'] ?? ''),
                'outcome' => (string) ($row['outcome'] ?? ''),
                'channel' => (string) ($row['channel'] ?? ''),
                'from_addr' => (string) ($row['from_addr'] ?? ''),
                'used' => false,
            ];
        }
    }
    $GLOBALS['_FLOW_INBOX_SENT_CACHE'] = $rows;
    return $rows;
}

/** Bara en lyckad offert räknas som skickad. Samma filter som flow_inkorg_quote_sent_log_matches: fråga-mejl och misslyckade utskick räknas inte. Ligger här, inte i inkorg_resend.php: work-page för p=inkorg laddar inte resend-modulen. */
function flow_inkorg_resend_row_is_sent_quote(array $row): bool
{
    $kind = mb_strtolower(trim((string) ($row['kind'] ?? '')));
    $outcome = mb_strtolower(trim((string) ($row['outcome'] ?? '')));

    return in_array($kind, ['offert', 'offer', 'quote'], true) && ($outcome === '' || $outcome === 'sent');
}

/**
 * @param array<string, mixed> $thread
 * @return array{via:string,actor:string}
 */
function flow_inbox_sent_for_message(string $threadId, string $when, array $thread): array
{
    $rows = flow_inbox_sent_load();
    $best = -1;
    $bestGap = PHP_INT_MAX;
    $stamp = strtotime($when) ?: 0;
    foreach ($rows as $i => $row) {
        if (!empty($row['used']) || (string) $row['thread_id'] !== $threadId) {
            continue;
        }
        $at = strtotime((string) $row['created_at']) ?: 0;
        $gap = $stamp === 0 || $at === 0 ? 0 : abs($stamp - $at);
        if ($gap < $bestGap) {
            $best = $i;
            $bestGap = $gap;
        }
    }
    if ($best >= 0) {
        $GLOBALS['_FLOW_INBOX_SENT_CACHE'][$best]['used'] = true;
        return [
            'via' => (string) $rows[$best]['via'],
            'actor' => (string) $rows[$best]['actor'],
        ];
    }
    return flow_inbox_sent_infer($thread, $when);
}

/**
 * Gamla utskick utan SQL-rad. Äldre «skickad automatiskt» skrevs av både auto och manuell Skicka offert och räknas inte.
 *
 * @param array<string, mixed> $thread
 * @return array{via:string,actor:string}
 */
function flow_inbox_sent_infer(array $thread, string $when): array
{
    $unknown = ['via' => 'unknown', 'actor' => 'unknown'];
    $stamp = strtotime($when) ?: 0;
    foreach ((array) ($thread['drafts'] ?? []) as $d) {
        if (!is_array($d)) {
            continue;
        }
        $at = strtotime((string) ($d['sent_at'] ?? $d['created_at'] ?? '')) ?: 0;
        if ($stamp !== 0 && $at !== 0 && abs($stamp - $at) > 600) {
            continue;
        }
        $body = (string) ($d['body'] ?? '');
        $author = trim((string) ($d['author'] ?? ''));
        $src = (string) ($d['source'] ?? '');
        if (($d['kind'] ?? '') === 'reply' && !empty($d['sent']) && $author !== '' && !str_starts_with($author, 'Grok')) {
            return ['via' => 'manual', 'actor' => $author];
        }
        if ($src === 'grok-rebook') {
            return ['via' => 'auto', 'actor' => 'system'];
        }
        if (str_contains($body, 'Kvittens skickad') || str_contains($body, 'Fråga om produkt skickad')) {
            return ['via' => 'auto', 'actor' => 'system'];
        }
        if (str_contains($body, 'kort svar skickat')) {
            return ['via' => 'manual', 'actor' => 'unknown'];
        }
    }
    return $unknown;
}

/**
 * SQL-rader som inte hör till en offertmejl i sent_log. Ingen adress.
 *
 * @return list<array<string, mixed>>
 */
function flow_inbox_sent_unmatched(): array
{
    $out = [];
    foreach (flow_inbox_sent_load() as $row) {
        if (!empty($row['used'])) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}
