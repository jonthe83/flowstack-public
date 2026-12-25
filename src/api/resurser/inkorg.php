<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/inbox (Fas 1B): ärenden (trådar) och interna anteckningar. Läser inkorgens listprojektion (inkorg_list, filtrerad på
 * nyckelns kund) och ett ärende via flow_inkorg_fast_open. Skriver bara status (flow_inkorg_thread_set), kategori (etiketten
 * på senaste mejlet, utan inlärning, offertkö eller omklassningsautomatik) och interna anteckningar (flow_inkorg_add_draft med
 * kind=note). Inga svar, utkast, utskick eller automatisk tilldelning. Bilagor, rubriker och binärdata exponeras aldrig.
 */

const FLOW_API_INBOX_SCAN_MAX = 5000; // högst så många listrader skannas per anrop när kategori filtreras i PHP

/** Kärnfilerna inkorg-API:t behöver (webben laddar bara kärnlistan, se flow_api_contact_boot). */
function flow_api_inbox_boot(): void
{
    flow_api_load_core([
        'datastore.php', 'flags.php', 'filters.php', 'inkorg.php', 'inkorg_spam_precheck.php', 'inkorg_store.php',
        'inkorg_clean.php', 'inkorg_fast.php', 'inkorg_klassning.php', 'inkorg_view_logic.php', 'inkorg_taxonomy.php',
        'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php',
    ]);
}

/**
 * Inkorgen via SQL för nyckelns kund. Sant när kunden kör SQL-inkorgen (flow_inkorg_use_sql). En kund som ännu inte fått
 * inkorg_storage=sql men har SQL-inkorgstabellerna får en tom inkorg (GET) respektive 404 på ett enskilt ärende, aldrig 503 eller
 * 500. Tabellerna läses bara med tenant_id (flow_tenant_param) i frågan, och inget skapas eller skrivs här.
 */
function flow_api_inbox_sql_mode(): bool
{
    flow_api_inbox_boot();
    if (!function_exists('flow_inkorg_use_sql')) {
        throw new FlowApiException(503, 'unavailable', 'Inkorgen är inte tillgänglig via API:t för den här kunden.');
    }
    if (flow_inkorg_use_sql()) {
        return true;
    }
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if ($store === null) {
        throw new FlowApiException(503, 'unavailable', 'Inkorgen är inte tillgänglig via API:t för den här kunden.');
    }
    try {
        $store->apiListCount([]);
    } catch (Throwable) {
        throw new FlowApiException(503, 'unavailable', 'Inkorgen är inte tillgänglig via API:t för den här kunden.');
    }

    return false;
}

/** Status som API:t visar: open, parked eller closed (samma tre ansikten som trådvyn). */
function flow_api_inbox_status(string $stored): string
{
    flow_api_inbox_boot();
    return flow_inkorg_status_face($stored === '' ? 'open' : $stored);
}

/** Lagrade statusvärden för ett API-filter. @return list<string> */
function flow_api_inbox_status_values(string $face): array
{
    return match ($face) {
        'open' => ['open', ''],
        'parked' => ['waiting_supplier'],
        'closed' => ['closed', 'waiting_customer'],
        default => [],
    };
}

function flow_api_inbox_text(string $raw, int $max = 20000): string
{
    $t = str_contains($raw, '<') ? html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $raw;
    $t = trim($t);

    return mb_strlen($t) > $max ? mb_substr($t, 0, $max) : $t;
}

/** Ärendets kategori: etikettens typ med gamla namn omskrivna. @param array<string, mixed> $row */
function flow_api_inbox_category(array $row): string
{
    $type = (string) ($row['labels']['type'] ?? $row['list_type'] ?? '');

    return $type === '' ? '' : flow_inkorg_type_new($type);
}

/** Ärendet utan meddelanden. @param array<string, mixed> $row */
function flow_api_inbox_view(array $row): array
{
    $first = is_array($row['first'] ?? null) ? $row['first'] : [];
    $last = is_array($row['last'] ?? null) ? $row['last'] : [];
    $subject = flow_inkorg_display_subject($row);
    $at = (string) ($row['mail_at'] ?? ($last['received_at'] ?? '')) ?: (string) ($row['updated_at'] ?? '');

    return [
        'id' => (string) ($row['id'] ?? ''),
        'subject' => flow_api_inbox_text($subject, 300),
        'status' => flow_api_inbox_status((string) ($row['status'] ?? 'open')),
        'category' => flow_api_inbox_category($row),
        'customer_email' => (string) ($row['customer_email'] ?? ''),
        'customer_name' => flow_api_inbox_text((string) ($row['customer_name'] ?? ''), 200),
        'contact_id' => (string) ($row['contact_id'] ?? '') ?: null,
        'assignee' => (string) ($row['assignee'] ?? ''),
        'snippet' => flow_api_inbox_text((string) ($row['list_snippet'] ?? ''), 300),
        'message_count' => (int) ($row['message_count'] ?? count((array) ($row['messages'] ?? []))),
        'last_message_at' => $at !== '' ? $at : null,
    ];
}

/** Ett mejl i ärendet: vit lista, aldrig bilagor, headers, html eller graph-id. @param array<string, mixed> $m */
function flow_api_inbox_message_view(array $m): array
{
    return [
        'id' => (string) ($m['id'] ?? ''),
        'from' => (string) ($m['from'] ?? ''),
        'from_name' => flow_api_inbox_text((string) ($m['from_name'] ?? ''), 200),
        'to' => (string) ($m['to'] ?? ''),
        'cc' => (string) (is_array($m['cc'] ?? null) ? implode(', ', array_map('strval', $m['cc'])) : ($m['cc'] ?? '')),
        'subject' => flow_api_inbox_text((string) ($m['subject'] ?? ''), 300),
        'body' => flow_api_inbox_text((string) ($m['body'] ?? $m['body_text'] ?? '')),
        'received_at' => (string) ($m['received_at'] ?? '') ?: null,
        'internal' => flow_inkorg_row_is_note($m),
    ];
}

function flow_api_inbox_note_view(array $d): array
{
    return [
        'id' => (string) ($d['id'] ?? ''),
        'body' => flow_api_inbox_text((string) ($d['body'] ?? '')),
        'author' => flow_api_inbox_text((string) ($d['author'] ?? ''), 200),
        'created_at' => (string) ($d['created_at'] ?? '') ?: null,
    ];
}

/** Ärendet i nyckelns kund, annars 404 (okänt, annan kund, raderat eller bolag som kontot inte får se). @return array<string, mixed> */
function flow_api_inbox_load(string $id): array
{
    if (!flow_api_inbox_sql_mode()) {
        throw flow_api_not_found('Ärendet'); // kunden har ingen SQL-inkorg än: inga ärenden att hitta
    }
    $row = $id === '' ? null : flow_inkorg_fast_open($id); // tenant-filtrerad läsning av just den tråden
    if (!is_array($row) || !empty($row['deleted'])) {
        throw flow_api_not_found('Ärendet');
    }

    return $row;
}

/** Skrivfel från inkorgens funktioner till API-fel. */
function flow_api_inbox_write(callable $fn): mixed
{
    flow_api_inbox_boot();
    try {
        return $fn();
    } catch (FlowInkorgWriteException) {
        throw new FlowApiException(403, 'forbidden', 'Ärendet är skrivskyddat.');
    } catch (InvalidArgumentException $e) {
        if ($e->getMessage() === 'Inte behörig.') {
            throw new FlowApiException(403, 'forbidden', 'Inte behörig.');
        }
        if ($e->getMessage() === 'Ärendet finns inte.') {
            throw flow_api_not_found('Ärendet');
        }
        throw flow_api_invalid([['field' => 'body', 'message' => $e->getMessage()]]);
    }
}

flow_api_register('GET', '/inbox', static function (array $ctx, array $params, array $req): array {
    $sqlMode = flow_api_inbox_sql_mode();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $statusFace = flow_api_query_str($q, 'status', 20);
    if ($statusFace !== '' && flow_api_inbox_status_values($statusFace) === []) {
        throw flow_api_invalid([['field' => 'status', 'message' => 'open, parked eller closed.']]);
    }
    $category = flow_api_query_str($q, 'category', 60);
    if ($category !== '' && !in_array(flow_inkorg_type_new($category), flow_inkorg_type_store_list(), true)) {
        throw flow_api_invalid([['field' => 'category', 'message' => 'Okänd kategori. Giltiga: ' . implode(', ', flow_inkorg_type_store_list()) . '.']]);
    }
    $category = $category === '' ? '' : flow_inkorg_type_new($category);
    if (!$sqlMode) {
        return flow_api_list_response([], $page, 0, false); // ingen SQL-inkorg än för kunden: tom lista
    }
    $store = flow_inkorg_pdo_store();
    if (!$store instanceof FlowPdoInkorgStore) {
        throw new FlowApiException(503, 'unavailable', 'Inkorgen är inte tillgänglig.');
    }
    $statuses = $statusFace !== '' ? flow_api_inbox_status_values($statusFace) : [];
    $total = $category === '' ? $store->apiListCount($statuses) : null;
    // Kategori och bolagsbehörighet prövas i PHP (ingen kolumn): skanna i omgångar tills sidan är full.
    $out = [];
    $skip = $page['offset'];
    $scanned = 0;
    $hasMore = false;
    $batch = 200;
    for ($dbOffset = 0; $scanned < FLOW_API_INBOX_SCAN_MAX && !$hasMore; $dbOffset += $batch) {
        $dbRows = $store->apiListRows($statuses, $batch, $dbOffset);
        foreach ($dbRows as $item) {
            $scanned++;
            $row = $item['row'];
            $row['id'] = $item['id'];
            $row['status'] = $item['list_status'];
            if (!flow_inkorg_thread_row_allowed($row) || ($category !== '' && flow_api_inbox_category($row) !== $category)) {
                continue;
            }
            if ($skip > 0) {
                $skip--;
                continue;
            }
            if (count($out) >= $page['limit']) {
                $hasMore = true;
                break;
            }
            $out[] = flow_api_inbox_view($row);
        }
        if (count($dbRows) < $batch) {
            break;
        }
    }

    return flow_api_list_response($out, $page, $total, $hasMore);
}, ['scope' => 'read']);

flow_api_register('GET', '/inbox/{id}', static function (array $ctx, array $params): array {
    $row = flow_api_inbox_load(flow_api_id_param($params));
    $view = flow_api_inbox_view($row);
    $messages = [];
    foreach ((array) ($row['messages'] ?? []) as $m) {
        if (is_array($m)) {
            $messages[] = flow_api_inbox_message_view($m);
        }
    }
    $notes = [];
    foreach ((array) ($row['drafts'] ?? []) as $d) {
        if (is_array($d) && ($d['kind'] ?? '') === 'note') { // svarsutkast exponeras aldrig
            $notes[] = flow_api_inbox_note_view($d);
        }
    }
    $view['message_count'] = count($messages);
    $view['messages'] = $messages;
    $view['notes'] = $notes;

    return flow_api_ok($view);
}, ['scope' => 'read']);

flow_api_register('PATCH', '/inbox/{id}', static function (array $ctx, array $params, array $req): array {
    $id = flow_api_inbox_load(flow_api_id_param($params))['id'];
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['status', 'category']);
    $status = null;
    $category = null;
    if (array_key_exists('status', $body)) {
        if (!is_string($body['status']) || !in_array($body['status'], ['open', 'closed'], true)) {
            $err[] = ['field' => 'status', 'message' => 'open eller closed.'];
        } else {
            $status = $body['status'];
        }
    }
    if (array_key_exists('category', $body)) {
        $c = is_string($body['category']) ? flow_inkorg_type_new(trim($body['category'])) : '';
        if (!in_array($c, flow_inkorg_type_store_list(), true)) {
            $err[] = ['field' => 'category', 'message' => 'Okänd kategori. Giltiga: ' . implode(', ', flow_inkorg_type_store_list()) . '.'];
        } else {
            $category = $c;
        }
    }
    if ($status === null && $category === null && $err === []) {
        $err[] = ['field' => 'body', 'message' => 'Ange status och/eller category.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    flow_api_inbox_write(static function () use ($id, $status, $category): void {
        flow_inkorg_history_locked($id);
        if ($status !== null) {
            // Ingen inlärning och ingen handgranskning: bara trådens status. Inget skickas, ingenting tilldelas.
            flow_inkorg_thread_set($id, $status, null, false, false);
        }
        if ($category !== null) {
            flow_api_inbox_set_category($id, $category);
        }
    });
    $res = flow_api_ok(flow_api_inbox_view(flow_api_inbox_load($id)));
    $res['target'] = ['type' => 'inbox', 'id' => $id];

    return $res;
});

/** Sätter bara etiketten på ärendets senaste mejl. Ingen omklassningsautomatik (offertkö, inlärning, skräpstängning). */
function flow_api_inbox_set_category(string $tid, string $type): void
{
    flow_api_inbox_boot();
    $row = flow_inkorg_fast_open($tid);
    $msgs = is_array($row) ? array_values(array_filter((array) ($row['messages'] ?? []), static fn ($m): bool => is_array($m) && !flow_inkorg_row_is_note($m))) : [];
    if ($msgs === []) {
        throw flow_api_invalid([['field' => 'category', 'message' => 'Ärendet har inget mejl att klassa.']]);
    }
    $mailId = (string) ($msgs[array_key_last($msgs)]['id'] ?? '');
    $saved = flow_inkorg_update($mailId, static function (array $m) use ($type): array {
        $labels = is_array($m['labels'] ?? null) ? $m['labels'] : [];
        $labels['type'] = $type;
        $labels['action'] = flow_inkorg_derived_action($type);
        $labels['priority'] = flow_inkorg_default_priority($type);
        $labels['source'] = 'api';
        $labels['needs_review'] = false;
        $m['labels'] = $labels;

        return $m;
    });
    if (!is_array($saved)) {
        throw flow_api_not_found('Ärendet');
    }
    flow_inkorg_list_refresh_thread($tid);
}

flow_api_register('POST', '/inbox/{id}/notes', static function (array $ctx, array $params, array $req): array {
    $id = flow_api_inbox_load(flow_api_id_param($params))['id'];
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['body']);
    $text = flow_api_body_str($body, 'body', 10000, $err, false);
    if ($text === null && !array_key_exists('body', $body)) {
        $err[] = ['field' => 'body', 'message' => 'Anteckningen krävs.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    $draft = flow_api_inbox_write(static fn (): array => flow_inkorg_add_draft($id, ['kind' => 'note', 'body' => (string) $text], (string) ($ctx['name'] ?? 'API'), 'api'));
    $res = flow_api_created(flow_api_inbox_note_view($draft));
    $res['target'] = ['type' => 'inbox', 'id' => $id];

    return $res;
});
