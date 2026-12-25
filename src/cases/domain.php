<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/repository.php';
require_once dirname(__DIR__) . '/deals/domain.php';

/**
 * Ärenden (Sälj & drift): regler. Tenant ur servern, aldrig ur indata. Domänen skickar ingenting:
 * publikt svar skapar ett utkast i Inkorg via den vanliga svarsvägen, aldrig här.
 */

const FLOW_CASE_STATUSES = ['ny' => 'Ny', 'oppen' => 'Öppen', 'vantar' => 'Väntar på kund', 'lost' => 'Löst'];
const FLOW_CASE_PRIORITIES = ['lag' => 'Låg', 'normal' => 'Normal', 'hog' => 'Hög', 'bradskande' => 'Brådskande'];
const FLOW_CASE_SOURCES = ['inkorg' => 'Inkorg', 'manuell' => 'Manuellt', 'affar' => 'Affär'];
const FLOW_CASE_NOTE_MAX = 8000;

function flow_cases_enabled(): bool
{
    return flow_deals_enabled();
}

function flow_case_pdo(): ?PDO
{
    return flow_deal_pdo();
}

function flow_case_now(): string
{
    return date('Y-m-d H:i:s');
}

function flow_case_author(): string
{
    return flow_deal_author();
}

function flow_case_status_label(string $status): string
{
    return FLOW_CASE_STATUSES[$status] ?? FLOW_CASE_STATUSES['ny'];
}

function flow_case_priority_label(string $priority): string
{
    return FLOW_CASE_PRIORITIES[$priority] ?? FLOW_CASE_PRIORITIES['normal'];
}

/**
 * @param array<string,mixed> $post
 * @return array<string,mixed>
 */
function flow_case_validate(PDO $pdo, array $post): array
{
    $subject = trim((string) ($post['subject'] ?? ''));
    if ($subject === '' || mb_strlen($subject) > 255) {
        throw new InvalidArgumentException('Skriv ett ämne.');
    }
    $contactId = trim((string) ($post['contact_id'] ?? ''));
    $company = flow_selected_company();
    if ($contactId !== '') {
        $contact = flow_deal_contact_row($pdo, $contactId);
        if ($contact === null) {
            throw new InvalidArgumentException('Kontakten finns inte.');
        }
        $company = flow_normalize_company($contact['company'] ?? null) ?? $company;
    }
    $priority = (string) ($post['priority'] ?? 'normal');
    $priority = isset(FLOW_CASE_PRIORITIES[$priority]) ? $priority : 'normal';
    $assignee = trim((string) ($post['assignee'] ?? ''));
    if ($assignee !== '') {
        $match = null;
        foreach (flow_filter_staff($company) as $person) {
            if (mb_strtolower((string) $person) === mb_strtolower($assignee)) {
                $match = (string) $person;
                break;
            }
        }
        if ($match === null) {
            throw new InvalidArgumentException('Välj en person i listan.');
        }
        $assignee = $match;
    }
    $group = trim((string) ($post['group_name'] ?? ''));
    if (mb_strlen($group) > 191) {
        $group = mb_substr($group, 0, 191);
    }

    return [
        'subject' => $subject,
        'contact_id' => $contactId === '' ? null : $contactId,
        'priority' => $priority,
        'assignee' => $assignee,
        'group_name' => $group,
        'company' => $company,
    ];
}

function flow_case_create(PDO $pdo, array $post): int
{
    $f = flow_case_validate($pdo, $post);
    $f['status'] = 'ny';
    $f['source'] = 'manuell';
    $f['inbox_thread_id'] = null;
    $f['deal_id'] = null;
    $f['created_by'] = flow_case_author();
    $f['now'] = flow_case_now();
    $id = flow_case_repo($pdo)->createWithEvent($f, $f['created_by']);
    $note = trim(str_replace("\r\n", "\n", (string) ($post['description'] ?? '')));
    if ($note !== '' && mb_strlen($note) <= FLOW_CASE_NOTE_MAX) {
        flow_case_repo($pdo)->addEvent($id, 'internal_note', $note, true, $f['created_by'], $f['now']);
    }

    return $id;
}

function flow_case_create_from_inbox(PDO $pdo, string $threadId, string $subject, string $contactId, ?string $firstMessage): int
{
    $subject = trim($subject);
    if ($subject === '') {
        $subject = 'Ärende';
    }
    $contactId = trim($contactId);
    $company = flow_selected_company();
    if ($contactId !== '') {
        $contact = flow_deal_contact_row($pdo, $contactId);
        if ($contact !== null) {
            $company = flow_normalize_company($contact['company'] ?? null) ?? $company;
        } else {
            $contactId = '';
        }
    }
    $f = [
        'subject' => mb_substr($subject, 0, 255),
        'contact_id' => $contactId === '' ? null : $contactId,
        'status' => 'ny',
        'priority' => 'normal',
        'assignee' => '',
        'group_name' => '',
        'source' => 'inkorg',
        'inbox_thread_id' => trim($threadId),
        'deal_id' => null,
        'company' => $company,
        'created_by' => flow_case_author(),
        'now' => flow_case_now(),
    ];
    $id = flow_case_repo($pdo)->createWithEvent($f, $f['created_by']);
    if ($firstMessage !== null && trim($firstMessage) !== '' && mb_strlen($firstMessage) <= FLOW_CASE_NOTE_MAX) {
        flow_case_repo($pdo)->addEvent($id, 'customer_reply', trim($firstMessage), false, '', $f['now']);
    }

    return $id;
}

function flow_case_load(PDO $pdo, int $id): array
{
    $c = flow_case_repo($pdo)->find($id);
    if ($c === null || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($c['company'] ?? null))) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }

    return $c;
}

function flow_case_update(PDO $pdo, int $id, array $post): void
{
    flow_case_load($pdo, $id);
    $f = flow_case_validate($pdo, $post);
    $f['now'] = flow_case_now();
    flow_case_repo($pdo)->update($id, $f);
}

function flow_case_set_status(PDO $pdo, int $id, string $to): string
{
    $c = flow_case_load($pdo, $id);
    if (!isset(FLOW_CASE_STATUSES[$to])) {
        throw new InvalidArgumentException('Okänd status.');
    }
    if ((string) $c['status'] === $to) {
        return 'Ärendet har redan den statusen.';
    }
    flow_case_repo($pdo)->setStatus($id, $to, flow_case_author(), flow_case_now());

    return 'Status ändrad till ' . FLOW_CASE_STATUSES[$to] . '.';
}

function flow_case_take(PDO $pdo, int $id): string
{
    flow_case_load($pdo, $id);
    $me = flow_case_author();
    flow_case_repo($pdo)->setAssignee($id, $me, $me, flow_case_now());

    return 'Ärendet tilldelat.';
}

function flow_case_add_note(PDO $pdo, int $id, string $body, bool $isInternal): void
{
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        throw new InvalidArgumentException('Skriv en text.');
    }
    if (mb_strlen($body) > FLOW_CASE_NOTE_MAX) {
        throw new InvalidArgumentException('Texten är för lång.');
    }
    $c = flow_case_load($pdo, $id);
    $author = flow_case_author();
    $now = flow_case_now();
    $kind = $isInternal ? 'internal_note' : 'public_reply';
    $repo = flow_case_repo($pdo);
    if ($isInternal) {
        $repo->addEvent($id, $kind, $body, true, $author, $now);
    } else {
        $isFirst = ($c['first_reply_at'] ?? null) === null;
        $repo->addReplyEvent($id, $body, $author, $now, $isFirst);
    }
}

function flow_case_delete(PDO $pdo, int $id): void
{
    flow_case_load($pdo, $id);
    if (!flow_case_repo($pdo)->softDeleteWithEvent($id, flow_case_author(), flow_case_now())) {
        throw new InvalidArgumentException('Ärendet finns inte.');
    }
}

/** @return array<string,mixed>|null */
function flow_case_detail(PDO $pdo, int $id): ?array
{
    try {
        $c = flow_case_load($pdo, $id);
    } catch (InvalidArgumentException) {
        return null;
    }
    $labels = flow_deal_contact_labels($pdo, array_filter([(string) ($c['contact_id'] ?? '')]));
    $view = flow_case_row_view($c, $labels, flow_case_sla_config($pdo), flow_case_now());
    $view['events'] = flow_case_repo($pdo)->events($id);

    return $view;
}

/** @return list<array<string,mixed>> */
function flow_case_list(PDO $pdo, string $filter, string $who, string $q): array
{
    $me = flow_case_author();
    $contactIds = [];
    if (trim($q) !== '') {
        $contactIds = array_map(static fn (array $c): string => $c['id'], flow_deal_contact_search($q, 8));
    }
    $cases = array_values(array_filter(
        flow_case_repo($pdo)->listFor($filter, $who !== '' ? $who : null, $me, $q, $contactIds),
        static fn (array $c): bool => !function_exists('flow_record_company_allowed') || flow_record_company_allowed($c['company'] ?? null)
    ));
    $labels = flow_deal_contact_labels($pdo, array_map(static fn (array $c): string => (string) ($c['contact_id'] ?? ''), $cases));

    $sla = flow_case_sla_config($pdo);
    $now = flow_case_now();
    $rows = array_map(static fn (array $c): array => flow_case_row_view($c, $labels, $sla, $now), $cases);
    // Försenade överst, mest försenad först. Övriga som förut: senast ändrad först.
    $late = static fn (array $r): int => $r['sla']['state'] === 'late' ? $r['sla']['left'] : 0;
    usort($rows, static fn (array $a, array $b): int => [$late($a), $b['updated_at'], $b['id']] <=> [$late($b), $a['updated_at'], $a['id']]);

    return $rows;
}

/** @return array{my_open:int,unassigned:int,waiting:int,resolved:int,all:int} */
function flow_case_counts(PDO $pdo, string $who, string $me): array
{
    return flow_case_repo($pdo)->counts($me !== '' ? $me : $who);
}

/** @return array<string,mixed> */
function flow_case_row_view(array $c, array $contactLabels, array $slaConfig, string $now): array
{
    return [
        'sla' => flow_case_sla($c, $slaConfig, $now),
        'id' => (int) $c['id'],
        'case_number' => (int) $c['case_number'],
        'subject' => (string) $c['subject'],
        'contact_id' => (string) ($c['contact_id'] ?? ''),
        'contact' => $contactLabels[(string) ($c['contact_id'] ?? '')] ?? '',
        'status' => (string) $c['status'],
        'status_label' => flow_case_status_label((string) $c['status']),
        'priority' => (string) $c['priority'],
        'priority_label' => flow_case_priority_label((string) $c['priority']),
        'assignee' => (string) $c['assignee'],
        'group_name' => (string) ($c['group_name'] ?? ''),
        'source' => (string) $c['source'],
        'source_label' => FLOW_CASE_SOURCES[(string) $c['source']] ?? (string) $c['source'],
        'inbox_thread_id' => (string) ($c['inbox_thread_id'] ?? ''),
        'deal_id' => $c['deal_id'] !== null ? (int) $c['deal_id'] : null,
        'created_at' => (string) $c['created_at'],
        'updated_at' => (string) $c['updated_at'],
        'first_reply_at' => (string) ($c['first_reply_at'] ?? ''),
        'resolved_at' => (string) ($c['resolved_at'] ?? ''),
    ];
}

/** @return array{total:int,rows:list<array<string,mixed>>} */
function flow_case_contact_card_rows(PDO $pdo, string $contactId, int $cap): array
{
    $repo = flow_case_repo($pdo);
    $rows = array_values(array_filter(
        $repo->forContact($contactId, $cap),
        static fn (array $c): bool => !function_exists('flow_record_company_allowed') || flow_record_company_allowed($c['company'] ?? null)
    ));

    return ['total' => $repo->countForContact($contactId), 'rows' => $rows];
}
