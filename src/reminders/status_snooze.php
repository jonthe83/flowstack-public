<?php

declare(strict_types=1);

/**
 * Växla status, snooze och påminnelse från bokning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_toggle_flag(FlowStore $store, int $id): array
{
    $row = $store->getReminder($id);
    if (!$row) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    return flow_update_reminder($store, $id, ['flagged' => empty($row['flagged']) ? '1' : '']);
}

function flow_toggle_reminder(FlowStore $store, int $id, ?bool $completed = null): array
{
    $row = $store->getReminder($id);
    if (!$row) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    flow_reminder_require_actor($row);
    $isDone = !empty($row['completed_at']);
    $shouldComplete = $completed ?? !$isDone;
    $row = $store->saveReminder($id, [
        'completed_at' => $shouldComplete ? flow_now() : null,
        'updated_at' => flow_now(),
    ]);
    $event = $shouldComplete ? 'reminder.completed' : 'reminder.updated';
    flow_fire_webhook($store, $event, flow_reminder_payload($row));
    if ($shouldComplete && (string) ($_POST['close_lead'] ?? '') === '1') {
        flow_reminder_close_linked_lead($row);
    }
    return $row;
}

function flow_snooze_reminder(FlowStore $store, int $id, string $by): array
{
    $map = [
        '2h' => '+2 hours',
        '2d' => '+2 days',
        '1w' => '+1 week',
    ];
    if (!isset($map[$by])) {
        throw new InvalidArgumentException('Okänd knuff.');
    }
    $row = $store->getReminder($id);
    if (!$row) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    flow_reminder_require_actor($row);
    // Väggklocka i Stockholm. date_default_timezone kan vara UTC i en CLI-process.
    $tz = new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm');
    $now = new DateTimeImmutable('now', $tz);
    $base = $now;
    $currentDue = $row['due_at'] ?? null;
    if ($currentDue) {
        $dueDt = new DateTimeImmutable((string) $currentDue, $tz);
        if ($dueDt > $now) {
            $base = $dueDt;
        }
    }
    $dueDt = $base->modify($map[$by]);
    if ($by !== '2h') {
        $dueDt = $dueDt->setTime(0, 0);
    }
    $due = $dueDt->format('Y-m-d H:i:s');

    return flow_update_reminder($store, $id, ['due_at' => $due]);
}

/**
 * reminder.get_due. Bara läsning. Svaret är due_at. Ingen kundtext, inget skickas.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_get_due(FlowStore $store, array $input): array
{
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'id krävs.', 'status' => 422, 'read_only' => true, 'dry' => 1, 'sent' => 0];
    }
    $row = flow_get_reminder($store, $id);
    if (!is_array($row) || flow_reminder_is_trashed($row)) {
        return [
            'ok' => false,
            'error' => flow_reminder_is_trashed(is_array($row) ? $row : []) ? 'Påminnelsen är raderad.' : 'Påminnelsen finns inte.',
            'status' => 404,
            'read_only' => true,
            'dry' => 1,
            'sent' => 0,
            'id' => $id,
            'reminder_status' => is_array($row) && flow_reminder_is_trashed($row) ? 'trashed' : 'missing',
        ];
    }

    return [
        'ok' => true,
        'action' => 'reminder.get_due',
        'read_only' => true,
        'dry' => 1,
        'sent' => 0,
        'id' => $id,
        'due_at' => (string) ($row['due_at'] ?? ''),
        'status' => 200,
    ];
}

/**
 * reminders.snooze_audit. Bara läsning.
 * Knufftiden är updated_at från senaste sparningen, och bara när den dagen är idag.
 * Öppna påminnelser där due_at ligger före den tiden, eller som sparats idag
 * och fortfarande är försenade. En knuff som landar i framtiden listas inte.
 * Svaret är id, due_at och tidpunkt. Ingen kundtext, inget skickas, inget skrivs.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_snooze_audit(FlowStore $store, array $input = []): array
{
    unset($input);
    $tz = new DateTimeZone(defined('FLOW_TZ') ? FLOW_TZ : 'Europe/Stockholm');
    $now = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
    $today = substr($now, 0, 10);
    $rows = [];
    foreach ($store->listReminders(true) as $row) {
        if (!is_array($row) || !empty($row['completed_at']) || flow_reminder_is_trashed($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $due = trim((string) ($row['due_at'] ?? ''));
        $updated = trim((string) ($row['updated_at'] ?? ''));
        $snoozedAt = ($updated !== '' && substr($updated, 0, 10) === $today) ? $updated : '';
        if ($snoozedAt === '' || $due === '') {
            continue;
        }
        $reasons = [];
        if ($due < $snoozedAt) {
            $reasons[] = 'due_before_snooze';
        }
        $snoozedToday = substr($snoozedAt, 0, 10) === $today;
        if ($snoozedToday && $due <= $now) {
            $reasons[] = 'snoozed_today_still_overdue';
        }
        if ($reasons === []) {
            continue;
        }
        $rows[] = [
            'id' => $id,
            'due_at' => $due,
            'snoozed_at' => $snoozedAt,
            'reasons' => $reasons,
        ];
    }
    usort($rows, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));

    return [
        'ok' => true,
        'action' => 'reminders.snooze_audit',
        'read_only' => true,
        'dry' => 1,
        'sent' => 0,
        'now' => $now,
        'count' => count($rows),
        'reminders' => $rows,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_get_due_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_reminder_get_due($store, $input);
    $result['status'] = (int) ($result['status'] ?? (!empty($result['ok']) ? 200 : 400));

    return $result;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_snooze_audit_dispatch(FlowStore $store, array $input = []): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_reminders_snooze_audit($store, $input);
    $result['status'] = 200;

    return $result;
}

function flow_toggle_reminder_tag(FlowStore $store, int $id, string $raw): array
{
    $tag = flow_normalize_tag($raw);
    if ($tag === null) {
        throw new InvalidArgumentException('Ogiltig tagg.');
    }
    $row = flow_get_reminder($store, $id);
    if (!$row) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    $tags = flow_parse_tags($row['tags'] ?? []);
    if (in_array($tag, $tags, true)) {
        $tags = array_values(array_filter($tags, static fn(string $one): bool => $one !== $tag));
    } else {
        $tags[] = $tag;
    }
    return flow_update_reminder($store, $id, ['tags' => $tags]);
}

/**
 * Bokningen lämnar contact_id. Kundfälten följer inte med när kontakten är källan.
 *
 * @param array<string, mixed> $booking
 * @return array<string, mixed>
 */
function flow_reminder_from_booking_details(array $booking, ?string $phone): array
{
    $contactId = trim((string) ($booking['contact_id'] ?? ''));
    $details = [
        'company' => flow_booking_company($booking),
        'assignees' => flow_assignees_from_row($booking),
        'note' => $booking['notes'] ?? null,
    ];
    if ($contactId !== '') {
        $details['contact_id'] = $contactId;
    }
    if ($contactId === '' || !function_exists('flow_contacts_copies_hold') || !flow_contacts_copies_hold()) {
        $details['customer_name'] = $booking['customer_name'] ?? null;
        $details['email'] = $booking['email'] ?? null;
        $details['phone'] = $phone;
        $details['address'] = $booking['address'] ?? null;
    }

    return $details;
}

function flow_reminder_from_booking(FlowStore $store, array $booking): array
{
    $job = function_exists('flow_job_types_label')
        ? flow_job_types_label($booking)
        : null;
    if ($job === '') {
        $job = $booking['job_type'] && isset(flow_job_types()[$booking['job_type']])
            ? flow_job_types()[$booking['job_type']]
            : null;
    }
    $title = $job ?: trim((string) ($booking['customer_name'] ?? ''));
    if ($title === '') {
        $title = 'Bokning';
    }

    $existing = $store->findOpenReminderByBooking((int) $booking['id']);
    if ($existing) {
        return $existing;
    }

    try {
        $phone = flow_reminder_phone_from_text($booking['phone'] ?? null);
    } catch (InvalidArgumentException) {
        $phone = null;
    }

    return flow_create_reminder(
        $store,
        $title,
        $booking['starts_at'],
        null,
        (int) $booking['id'],
        flow_reminder_from_booking_details($booking, $phone)
    );
}
