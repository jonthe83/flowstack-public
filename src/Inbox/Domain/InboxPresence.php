<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

require_once dirname(__DIR__) . '/Repository/InboxPresenceRepository.php';

/** Best-effort heartbeat — errors are swallowed. */
function flow_inbox_presence_heartbeat(string $threadId, string $activity = 'viewing'): void
{
    try {
        $repo = flow_inbox_presence_repo();
        if ($repo === null) {
            return;
        }
        $tenant = (int) flow_tenant_id();
        $me = flow_inbox_presence_me();
        if ($me['id'] === '') {
            return;
        }
        $repo->heartbeat($tenant, $threadId, $me['id'], $me['name'], $activity);
    } catch (Throwable) {
    }
}

function flow_inbox_presence_leave(string $threadId): void
{
    try {
        $repo = flow_inbox_presence_repo();
        if ($repo === null) {
            return;
        }
        $tenant = (int) flow_tenant_id();
        $me = flow_inbox_presence_me();
        if ($me['id'] === '') {
            return;
        }
        $repo->leave($tenant, $threadId, $me['id']);
    } catch (Throwable) {
    }
}

/** @return list<array{name: string, composing: bool}> */
function flow_inbox_presence_query(string $threadId): array
{
    try {
        $repo = flow_inbox_presence_repo();
        if ($repo === null) {
            return [];
        }
        $tenant = (int) flow_tenant_id();
        $me = flow_inbox_presence_me();
        $rows = $repo->activeInThread($tenant, $threadId, $me['id']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['name' => $r['person_name'], 'composing' => $r['activity'] === 'composing'];
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}

/** JSON endpoint called from inkorg.php when ix_part=presence. */
function flow_inbox_presence_respond(): never
{
    $threadId = trim((string) ($_GET['thread'] ?? ''));
    if ($threadId === '') {
        flow_json(['ok' => false, 'error' => 'missing_thread']);
    }
    if (($_GET['activity'] ?? '') === 'leave') {
        flow_inbox_presence_leave($threadId);
        flow_json(['ok' => true, 'others' => [], 'new_messages' => 0]);
    }
    $activity = in_array((string) ($_GET['activity'] ?? ''), ['composing', 'viewing'], true)
        ? (string) $_GET['activity']
        : 'viewing';
    flow_inbox_presence_heartbeat($threadId, $activity);

    $others = flow_inbox_presence_query($threadId);

    $newMessages = 0;
    $since = trim((string) ($_GET['since'] ?? ''));
    if ($since !== '') {
        $newMessages = flow_inbox_presence_new_mail_count($threadId, $since);
    }

    flow_json(['ok' => true, 'others' => $others, 'new_messages' => $newMessages]);
}

function flow_inbox_presence_new_mail_count(string $threadId, string $since): int
{
    if ($threadId === '' || $since === '') {
        return 0;
    }
    try {
        if (!function_exists('flow_inkorg_thread_one')) {
            return 0;
        }
        $thread = flow_inkorg_thread_one($threadId);
        if (!is_array($thread)) {
            return 0;
        }
        $count = 0;
        foreach ((array) ($thread['messages'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $at = (string) ($m['received_at'] ?? '');
            if ($at > $since) {
                $count++;
            }
        }

        return $count;
    } catch (Throwable) {
        return 0;
    }
}

/** @return array{id: string, name: string} */
function flow_inbox_presence_me(): array
{
    $person = function_exists('flow_who_me_person') ? flow_who_me_person() : null;
    if (is_array($person) && trim((string) ($person['id'] ?? '')) !== '') {
        return ['id' => (string) $person['id'], 'name' => trim((string) ($person['name'] ?? ''))];
    }

    return ['id' => '', 'name' => ''];
}

function flow_inbox_presence_repo(): ?FlowInboxPresenceRepository
{
    static $repo = null;
    if ($repo instanceof FlowInboxPresenceRepository) {
        return $repo;
    }
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $store = flow_store();
    } catch (Throwable) {
        return null;
    }
    if (!($store instanceof FlowPdoStore)) {
        return null;
    }
    $pdo = $store->pdo();
    $repo = new FlowInboxPresenceRepository($pdo);
    $repo->ensure();

    return $repo;
}
