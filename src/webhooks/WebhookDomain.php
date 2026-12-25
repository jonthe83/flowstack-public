<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * Regler för utgående och inkommande webhook.
 * Ingen SQL och inget nät. Sidan kontrollerar behörighet innan sparning.
 */

function flow_webhook_save_outgoing(FlowStore $store, string $url): void
{
    $url = trim($url);
    if ($url !== '' && !preg_match('#^https://#i', $url)) {
        throw new InvalidArgumentException('Webhook-URL måste vara https.');
    }
    flow_set_setting($store, flow_tenant_settings_key('outgoing_webhook_url'), $url);
}

/** Skriver en ny token. Returnerar den inte, så anroparen inte kan rita ut den. */
function flow_webhook_rotate_incoming(FlowStore $store): void
{
    $previous = flow_incoming_token_current($store);
    $token = '';
    for ($i = 0; $i < 5; $i++) {
        $token = bin2hex(random_bytes(24));
        if ($previous === '' || $token !== $previous) {
            break;
        }
    }
    flow_set_setting($store, flow_tenant_settings_key('incoming_webhook_token'), $token);
    flow_set_setting($store, flow_tenant_settings_key('incoming_webhook_rotated'), '1');
    // privat/incoming-token.txt är kund 1:s fil. Andra kunder skriver bara sin egen settings-rad.
    if (flow_tenant_param() === 1) {
        flow_write_incoming_token_privat($token);
        flow_delete_legacy_incoming_token_files(flow_incoming_token_privat_file());
    }
}

/**
 * Kundfälten i en utgående payload. Flaggan av lämnar radens värden, även null.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_webhook_shown_row(array $row): array
{
    if (!function_exists('flow_contacts_sole_recipient_apply')) {
        return $row;
    }

    return flow_contacts_sole_recipient_apply($row);
}

function flow_reminder_payload(array $row): array
{
    if (function_exists('flow_contacts_strict_block')) {
        $block = flow_contacts_strict_block($row, 'webhook');
        if ($block !== '') {
            return ['_strict_blocked' => 1, 'id' => (int) ($row['id'] ?? 0)];
        }
    }
    $note = flow_reminder_notes_text($row);
    if ($note !== '' && function_exists('flow_ordrar_payout_mask_note')) {
        $note = flow_ordrar_payout_mask_note($note);
    }
    $shown = flow_webhook_shown_row($row);
    return [
        'id' => (int) $row['id'],
        'title' => $row['title'],
        'customer' => $shown['customer_name'] ?? null,
        'email' => $shown['email'] ?? null,
        'phone' => $shown['phone'] ?? null,
        'address' => $shown['address'] ?? null,
        'assignees' => flow_assignees_from_row($row),
        'assignee' => flow_assignees_from_row($row) ? flow_assignees_join(flow_assignees_from_row($row)) : null,
        'flagged' => !empty($row['flagged']),
        'tags' => flow_parse_tags($row['tags'] ?? []),
        'note' => $note !== '' ? $note : null,
        'due_at' => $row['due_at'] ? flow_iso($row['due_at']) : null,
        'completed' => !empty($row['completed_at']),
        'completed_at' => $row['completed_at'] ? flow_iso($row['completed_at']) : null,
        'booking_id' => $row['booking_id'] !== null ? (int) $row['booking_id'] : null,
    ];
}

function flow_booking_payload(array $row): array
{
    // Bokning utan contact_id: ingen utgående webhook, och ingen strict-blockloggning.
    if (function_exists('flow_contacts_strict_booking_unlinked') && flow_contacts_strict_booking_unlinked($row)) {
        return ['_strict_blocked' => 1, 'id' => (int) ($row['id'] ?? 0)];
    }
    if (function_exists('flow_contacts_strict_block')) {
        $block = flow_contacts_strict_block($row, 'webhook');
        if ($block !== '') {
            return ['_strict_blocked' => 1, 'id' => (int) ($row['id'] ?? 0)];
        }
    }
    $shown = flow_webhook_shown_row($row);
    return [
        'id' => (int) $row['id'],
        'customer' => $shown['customer_name'],
        'email' => $shown['email'] ?? null,
        'phone' => $shown['phone'] ?? null,
        'address' => $shown['address'] ?? null,
        'notes' => $row['notes'] ?? null,
        'assignees' => flow_assignees_from_row($row),
        'assignee' => flow_assignees_join(flow_assignees_from_row($row)),
        'job_type' => function_exists('flow_job_types_join')
            ? flow_job_types_join(flow_job_types_from_row($row))
            : ($row['job_type'] ?: null),
        'job_types' => function_exists('flow_job_types_from_row')
            ? flow_job_types_from_row($row)
            : [],
        'starts_at' => flow_iso($row['starts_at']),
        'ends_at' => flow_iso($row['ends_at']),
        'status' => $row['status'],
    ];
}

function flow_parse_incoming(array $input): array
{
    $type = strtolower(trim((string) ($input['type'] ?? $input['event'] ?? '')));
    $nested = is_array($input['data'] ?? null) ? $input['data'] : [];
    $smsTypes = ['sms', 'sms.sent', 'suresms', 'calendar.sms', 'skickade sms'];
    $mailTypes = ['mail', 'mail.sent', 'email', 'email.sent', 'helpscout', 'calendar.mail', 'skickade mail'];
    if (in_array($type, $smsTypes, true) || in_array($type, $mailTypes, true)) {
        $bookingId = (int) ($input['booking_id'] ?? $input['id'] ?? $nested['booking_id'] ?? $nested['id'] ?? 0);
        if ($bookingId <= 0) {
            throw new InvalidArgumentException('Skickat sms/mail behöver booking_id.');
        }
        $occurred = $input['occurred_at'] ?? $input['sent_at'] ?? $input['at'] ?? $nested['occurred_at'] ?? $nested['sent_at'] ?? null;
        return [
            'type' => in_array($type, $mailTypes, true) ? 'mail' : 'sms',
            'booking_id' => $bookingId,
            'occurred_at' => is_string($occurred) || $occurred === null ? $occurred : null,
        ];
    }
    if (str_starts_with($type, 'reminder') || $type === 'create_reminder') {
        $type = 'reminder';
    } elseif (str_starts_with($type, 'booking') || $type === 'create_booking') {
        $type = 'booking';
    } elseif ($type === '' && isset($input['title']) && !isset($input['customer']) && !isset($input['assignee']) && !isset($input['assignees'])) {
        $type = 'reminder';
    } elseif ($type === '' && (isset($input['customer']) || isset($input['assignee']) || isset($input['assignees']))) {
        $type = 'booking';
    }

    $testSubmission = function_exists('flow_test_submission_marked') && flow_test_submission_marked($input);
    if ($type === 'reminder') {
        $title = trim((string) ($input['title'] ?? $input['name'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('Påminnelse behöver title.');
        }
        $tags = flow_parse_tags($input['tags'] ?? []);
        if ($testSubmission && !in_array('test', $tags, true)) {
            $tags[] = 'test';
        }
        return array_merge([
            'type' => 'reminder',
            'title' => $title,
            'note' => flow_text_or_null($input['notes'] ?? $input['note'] ?? null),
            'due_at' => flow_parse_datetime(isset($input['due_at']) ? (string) $input['due_at'] : null),
            'customer' => flow_text_or_null($input['customer'] ?? $input['customer_name'] ?? null),
            'email' => flow_text_or_null($input['email'] ?? null),
            'phone' => flow_text_or_null($input['phone'] ?? null),
            'address' => flow_text_or_null($input['address'] ?? null),
            'assignees' => flow_assignees_from_input($input),
            'flagged' => !empty($input['flagged']),
            'tags' => $tags,
            'is_test' => $testSubmission,
        ], flow_reminder_hs_payload_fields($input));
    }

    if ($type === 'booking') {
        $customer = trim((string) ($input['customer'] ?? $input['customer_name'] ?? $input['name'] ?? ''));
        $who = $input;
        if (!isset($who['assignees']) && !isset($who['assignee']) && isset($who['who'])) {
            $who['assignee'] = $who['who'];
        }
        $names = flow_assignees_from_input($who);
        $starts = flow_parse_datetime(isset($input['starts_at']) ? (string) $input['starts_at'] : (isset($input['when']) ? (string) $input['when'] : null));
        if ($customer === '' || !$names || !$starts) {
            throw new InvalidArgumentException('Bokning behöver customer, vem åker (Roberto, Sam, Elin eller Niman) och starts_at.');
        }
        $ends = flow_parse_datetime(isset($input['ends_at']) ? (string) $input['ends_at'] : null);
        if (!$ends) {
            $ends = (new DateTimeImmutable($starts, new DateTimeZone(date_default_timezone_get())))
                ->modify('+60 minutes')
                ->format('Y-m-d H:i:s');
        }
        $jobs = function_exists('flow_parse_job_types')
            ? flow_parse_job_types($input['job_types'] ?? $input['job_type'] ?? null)
            : [];
        if ($jobs === []) {
            $job = strtolower(trim((string) ($input['job_type'] ?? '')));
            if ($job !== '' && isset(flow_job_types()[$job])) {
                $jobs = [$job];
            }
        }
        return [
            'type' => 'booking',
            'customer' => $customer,
            'assignees' => $names,
            'assignee' => flow_assignees_join($names),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'job_type' => function_exists('flow_job_types_join')
                ? flow_job_types_join($jobs)
                : ($jobs[0] ?? null),
            'email' => flow_text_or_null($input['email'] ?? null),
            'phone' => flow_text_or_null($input['phone'] ?? null),
            'address' => flow_text_or_null($input['address'] ?? null),
            'notes' => flow_text_or_null($input['notes'] ?? $input['note'] ?? null),
            'company' => flow_normalize_company($input['company'] ?? $input['co'] ?? null),
            'is_test' => $testSubmission,
            'test' => $testSubmission,
        ];
    }

    throw new InvalidArgumentException('Okänd type. Använd reminder, booking, sms eller mail.');
}
