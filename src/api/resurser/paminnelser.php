<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/reminders (Fas 1B). Läser och skriver bara via påminnelsernas core-funktioner (flow_list_reminders, flow_get_reminder,
 * flow_create_reminder, flow_update_reminder, flow_toggle_reminder), som filtrerar på nyckelns kund och bolagsbehörighet.
 * Inga mejl eller SMS skickas; core skickar bara den vanliga utgående webhooken (flow_fire_webhook) om kunden har en.
 * Kundens kopierade kontaktuppgifter på påminnelsen (e-post, telefon, adress) exponeras inte: de ligger på kontakten.
 */

/** Kärnfilerna påminnelse-API:t behöver (se flow_api_contact_boot: webben laddar bara kärnlistan). */
function flow_api_reminder_boot(): void
{
    flow_api_load_core([
        'datastore.php', 'webhooks.php', 'flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'contacts_sole.php',
        'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'inkorg_klassning.php',
    ]);
    // Skapa-vägen kontrollerar kontakten (flow_kontakt_get) via kontaktregistret.
    flow_api_load_core(['kontakt_store.php', 'kontakter_email_key.php']);
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_api_reminder_view(array $row, bool $withNote = false): array
{
    $done = !empty($row['completed_at']);
    $due = !empty($row['due_at']) ? (string) $row['due_at'] : null;
    $out = [
        'id' => (int) $row['id'],
        'text' => (string) ($row['title'] ?? ''),
        'due_at' => $due,
        'done' => $done,
        'completed_at' => $done ? (string) $row['completed_at'] : null,
        'overdue' => !$done && $due !== null && $due < flow_now(),
        'owner' => (string) ($row['assignee'] ?? '') !== '' ? (string) $row['assignee'] : null,
        'owners' => array_values(array_map('strval', (array) ($row['assignees'] ?? []))),
        'contact_id' => (string) ($row['contact_id'] ?? '') !== '' ? (string) $row['contact_id'] : null,
        'created_at' => (string) ($row['created_at'] ?? '') ?: null,
        'updated_at' => (string) ($row['updated_at'] ?? '') ?: null,
    ];
    if ($withNote) {
        $out['note'] = (string) ($row['note'] ?? '') !== '' ? (string) $row['note'] : null;
    }

    return $out;
}

/** Påminnelsen i nyckelns kund (och tillåtet bolag), annars 404. Papperskorgen räknas som saknad. @return array<string, mixed> */
function flow_api_reminder_load(string $id): array
{
    flow_api_reminder_boot();
    if (preg_match('/\A[1-9]\d{0,9}\z/', $id) !== 1) {
        throw flow_api_not_found('Påminnelsen');
    }
    $row = flow_get_reminder(flow_store(), (int) $id); // getReminder filtrerar på tenant_id
    if (!is_array($row) || flow_reminder_is_trashed($row)) {
        throw flow_api_not_found('Påminnelsen');
    }

    return $row;
}

/** Översätter core-undantag till API-fel. */
function flow_api_reminder_write(callable $fn): mixed
{
    flow_api_reminder_boot();
    try {
        return $fn();
    } catch (InvalidArgumentException $e) {
        if ($e->getMessage() === 'Påminnelsen finns inte.') {
            throw flow_api_not_found('Påminnelsen');
        }
        if ($e->getMessage() === 'Inte behörig.') {
            throw new FlowApiException(403, 'forbidden', 'Inte behörig.');
        }
        throw flow_api_invalid([['field' => 'body', 'message' => $e->getMessage()]]);
    }
}

/** ?flagga=true|false|1|0 → bool, annars null (inte angiven). 400 vid annat värde. @param array<string, mixed> $q */
function flow_api_query_bool(array $q, string $name): ?bool
{
    $v = flow_api_query_str($q, $name, 10);
    if ($v === '') {
        return null;
    }
    $l = strtolower($v);
    if (in_array($l, ['1', 'true'], true)) {
        return true;
    }
    if (in_array($l, ['0', 'false'], true)) {
        return false;
    }
    throw flow_api_invalid([['field' => $name, 'message' => 'true eller false.']]);
}

flow_api_register('GET', '/reminders', static function (array $ctx, array $params, array $req): array {
    flow_api_reminder_boot();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $status = flow_api_query_str($q, 'status', 10);
    if ($status !== '' && !in_array($status, ['open', 'done'], true)) {
        throw flow_api_invalid([['field' => 'status', 'message' => 'open eller done.']]);
    }
    $overdue = flow_api_query_bool($q, 'overdue');
    $owner = flow_api_query_str($q, 'owner', 100);
    $contactId = flow_api_query_str($q, 'contact_id', 64);
    $now = flow_now();
    $rows = flow_list_reminders(flow_store(), $status !== 'open', null, $owner !== '' ? $owner : null);
    $match = [];
    foreach ($rows as $row) {
        $done = !empty($row['completed_at']);
        if ($status === 'done' && !$done) {
            continue;
        }
        $isOverdue = !$done && !empty($row['due_at']) && (string) $row['due_at'] < $now;
        if ($overdue !== null && $overdue !== $isOverdue) {
            continue;
        }
        if ($contactId !== '' && (string) ($row['contact_id'] ?? '') !== $contactId) {
            continue;
        }
        $match[] = $row;
    }
    $slice = array_slice($match, $page['offset'], $page['limit']);

    return flow_api_list_response(
        array_map('flow_api_reminder_view', $slice),
        $page,
        count($match),
        count($match) > $page['offset'] + $page['limit']
    );
}, ['scope' => 'read']);

flow_api_register('GET', '/reminders/{id}', static function (array $ctx, array $params): array {
    return flow_api_ok(flow_api_reminder_view(flow_api_reminder_load(flow_api_id_param($params)), true));
}, ['scope' => 'read']);

flow_api_register('POST', '/reminders', static function (array $ctx, array $params, array $req): array {
    flow_api_reminder_boot();
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['text', 'due_at', 'note', 'contact_id']);
    $text = flow_api_body_str($body, 'text', 255, $err, false);
    if (!array_key_exists('text', $body)) {
        $err[] = ['field' => 'text', 'message' => 'Texten krävs.'];
    }
    $note = flow_api_body_str($body, 'note', 4000, $err);
    $contactId = flow_api_body_str($body, 'contact_id', 64, $err);
    $due = null;
    if (array_key_exists('due_at', $body) && $body['due_at'] !== null) {
        $due = is_string($body['due_at']) ? flow_api_parse_datetime($body['due_at']) : null;
        if ($due === null) {
            $err[] = ['field' => 'due_at', 'message' => 'Datum eller tidpunkt (YYYY-MM-DD eller YYYY-MM-DD HH:MM:SS).'];
        }
    }
    if ($contactId !== null && $contactId !== '' && flow_kontakt_get($contactId) === null) { // tenant-filtrerad
        $err[] = ['field' => 'contact_id', 'message' => 'Kontakten finns inte.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    $details = ($contactId !== null && $contactId !== '') ? ['contact_id' => $contactId] : [];
    $row = flow_api_reminder_write(static fn (): array => flow_create_reminder(flow_store(), (string) $text, $due, $note !== '' ? $note : null, null, $details));
    $res = flow_api_created(flow_api_reminder_view($row, true));
    $res['target'] = ['type' => 'reminder', 'id' => (string) (int) $row['id']];

    return $res;
});

flow_api_register('PATCH', '/reminders/{id}', static function (array $ctx, array $params, array $req): array {
    flow_api_reminder_boot();
    $row = flow_api_reminder_load(flow_api_id_param($params));
    $id = (int) $row['id'];
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['text', 'due_at', 'done']);
    $fields = [];
    $text = flow_api_body_str($body, 'text', 255, $err, false);
    if ($text !== null) {
        $fields['title'] = $text;
    }
    if (array_key_exists('due_at', $body)) {
        $due = is_string($body['due_at']) ? flow_api_parse_datetime($body['due_at']) : null;
        if ($due === null) {
            $err[] = ['field' => 'due_at', 'message' => 'Datum eller tidpunkt (YYYY-MM-DD eller YYYY-MM-DD HH:MM:SS).'];
        } else {
            $fields['due_at'] = $due;
        }
    }
    $done = null;
    if (array_key_exists('done', $body)) {
        if (!is_bool($body['done'])) {
            $err[] = ['field' => 'done', 'message' => 'true eller false.'];
        } else {
            $done = $body['done'];
        }
    }
    if ($fields === [] && $done === null && $err === []) {
        $err[] = ['field' => 'body', 'message' => 'Inga fält att ändra (text, due_at, done).'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    $out = flow_api_reminder_write(static function () use ($id, $fields, $done, $row): array {
        $store = flow_store();
        $cur = $row;
        if ($fields !== []) {
            $cur = flow_update_reminder($store, $id, $fields);
        }
        if ($done !== null && $done !== !empty($cur['completed_at'])) {
            $_POST = []; // flow_toggle_reminder läser close_lead ur $_POST; API:t stänger aldrig lead
            $cur = flow_toggle_reminder($store, $id, $done);
        }

        return $cur;
    });
    $res = flow_api_ok(flow_api_reminder_view($out, true));
    $res['target'] = ['type' => 'reminder', 'id' => (string) $id];

    return $res;
});
