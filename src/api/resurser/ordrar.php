<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/orders (Fas 1B). Läser ordrar via orderlagrets core-funktioner (af_purchase_all, af_ordrar_visible_get, alltid
 * filtrerade på nyckelns kund och bolagsbehörighet) och skriver bara säkra fält: klarmarkering (af_ordrar_manual_done, bara flaggan
 * och en rad i aktivitetsloggen) och intern anteckning (flow_onote_save, utan bilder). Ingen faktura, Fortnox, Swish-utbetalning,
 * mejl eller SMS. Svaret är en vit lista: personnummer, kontonummer, utbetalningar och Fortnox-fält finns aldrig med, och all text
 * går genom personnummerrensning (af_ordrar_scrub_pnr).
 */

/**
 * Kärnfilerna order-API:t behöver (webben laddar bara kärnlistan, se flow_api_contact_boot). Orderlagret (af_*) ligger i kärnan
 * och gäller alla kunder; allt filtreras på nyckelns kund. Kundens egna orderanteckningar (flow_onote_*) laddas bara om
 * kundens kod har registrerat modulen (kroken modules), aldrig på namn.
 */
function flow_api_order_boot(): void
{
    flow_api_load_core([
        'datastore.php', 'flags.php', 'filters.php', 'reminders.php', 'bookings.php', 'contacts_sole.php',
        'snapshots.php', 'kontakter.php', 'kontakter_name_address.php', 'adminflode/AdminFlodePage.php',
    ]);
    if (!function_exists('flow_onote_save') && function_exists('flow_ext_require_module_file')) {
        flow_ext_require_module_file('anteckningar/anteckningar.php', 'ordrar_v3.php'); // tyst false för kunder utan modulen
    }
}

function flow_api_order_available(): void
{
    flow_api_order_boot();
    foreach (['af_purchase_all', 'af_ordrar_visible_get', 'af_ordrar_allt_klart', 'af_ordrar_manual_done', 'af_orders_line_money'] as $fn) {
        if (!function_exists($fn)) {
            throw new FlowApiException(503, 'unavailable', 'Ordrar är inte tillgängliga via API:t för den här kunden.');
        }
    }
}

function flow_api_order_text(mixed $v, int $max = 300): string
{
    flow_api_order_boot();
    $t = trim((string) af_ordrar_scrub_pnr((string) $v));

    return mb_strlen($t) > $max ? mb_substr($t, 0, $max) : $t;
}

/**
 * Kundnamnet som ordersidan visar (af_ordrar_name, från den kopplade kontakten). Lagret har sällan customer/customer_name,
 * så de är bara reserv. Texten går genom personnummerrensning.
 *
 * @param array<string, mixed> $row
 */
function flow_api_order_customer_name(array $row): string
{
    $candidates = [];
    if (function_exists('af_ordrar_name')) {
        $candidates[] = af_ordrar_name($row);
    }
    foreach (['name', 'huvudsokande', 'customer', 'customer_name'] as $k) {
        $candidates[] = $row[$k] ?? '';
    }
    foreach ($candidates as $c) {
        if (is_string($c) || is_numeric($c)) {
            $t = flow_api_order_text($c, 200);
            if ($t !== '') {
                return $t;
            }
        }
    }

    return '';
}

/** @param array<string, mixed> $row */
function flow_api_order_view(array $row): array
{
    $lines = [];
    $total = 0;
    foreach ((array) ($row['lines'] ?? []) as $l) {
        if (!is_array($l)) {
            continue;
        }
        $title = flow_api_order_text($l['title'] ?? '');
        $amount = af_orders_line_money($l['amount'] ?? '');
        if ($title === '' && $amount === 0) {
            continue; // paddningsrader (af_purchase_pad_lines fyller ut med tom titel och belopp 0)
        }
        $total += $amount;
        $lines[] = ['title' => $title, 'amount' => $amount];
    }

    return [
        'id' => (int) ($row['reminder_id'] ?? 0),
        'status' => af_ordrar_allt_klart($row) ? 'done' : 'open',
        'kind' => (string) ($row['kind'] ?? '') !== '' ? (string) $row['kind'] : null,
        'customer_name' => flow_api_order_customer_name($row),
        'contact_id' => (string) ($row['contact_id'] ?? '') !== '' ? (string) $row['contact_id'] : null,
        'lines' => $lines,
        'totals' => ['customer' => $total, 'currency' => 'SEK'],
        'created_at' => (string) ($row['created_at'] ?? '') ?: null,
        'updated_at' => (string) ($row['updated_at'] ?? '') ?: null,
    ];
}

/** Interna anteckningar, nyast först, utan bilder. @return list<array<string, mixed>> */
function flow_api_order_notes(int $id): array
{
    flow_api_order_boot();
    if (!function_exists('flow_onote_list') || !function_exists('flow_onote_pdo')) {
        return [];
    }
    $pdo = flow_onote_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $out = [];
    foreach (flow_onote_list($pdo, $id, 100) as $n) {
        $out[] = [
            'id' => (int) $n['id'],
            'body' => flow_api_order_text($n['body'] ?? '', 4000),
            'author' => flow_api_order_text($n['author_name'] ?? '', 200),
            'created_at' => (string) ($n['created_at'] ?? '') ?: null,
        ];
    }

    return $out;
}

/** Ordern i nyckelns kund (och tillåtet bolag), annars 404. @return array<string, mixed> */
function flow_api_order_load(string $id): array
{
    flow_api_order_available();
    if (preg_match('/\A[1-9]\d{0,9}\z/', $id) !== 1) {
        throw flow_api_not_found('Ordern');
    }
    $row = af_ordrar_visible_get((int) $id); // purchase_get filtrerar på tenant_id, bolagsspärr i af_ordrar_require
    if (!is_array($row)) {
        throw flow_api_not_found('Ordern');
    }

    return $row;
}

flow_api_register('GET', '/orders', static function (array $ctx, array $params, array $req): array {
    flow_api_order_available();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $status = flow_api_query_str($q, 'status', 10);
    if ($status !== '' && !in_array($status, ['open', 'done'], true)) {
        throw flow_api_invalid([['field' => 'status', 'message' => 'open eller done.']]);
    }
    $contactId = flow_api_query_str($q, 'contact_id', 64);
    $match = [];
    foreach (af_purchase_all() as $row) {
        if (!is_array($row) || (int) ($row['reminder_id'] ?? 0) < 1) {
            continue;
        }
        $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
        if (function_exists('flow_company_allowed') && !flow_company_allowed($company)) {
            continue;
        }
        if ($contactId !== '' && (string) ($row['contact_id'] ?? '') !== $contactId) {
            continue;
        }
        if ($status !== '' && (af_ordrar_allt_klart($row) ? 'done' : 'open') !== $status) {
            continue;
        }
        $match[] = $row;
    }
    usort($match, static fn (array $a, array $b): int => (int) $b['reminder_id'] <=> (int) $a['reminder_id']);
    $slice = array_slice($match, $page['offset'], $page['limit']);

    return flow_api_list_response(
        array_map('flow_api_order_view', $slice),
        $page,
        count($match),
        count($match) > $page['offset'] + $page['limit']
    );
}, ['scope' => 'read']);

flow_api_register('GET', '/orders/{id}', static function (array $ctx, array $params): array {
    $row = flow_api_order_load(flow_api_id_param($params));
    $view = flow_api_order_view($row);
    $view['notes'] = flow_api_order_notes($view['id']);

    return flow_api_ok($view);
}, ['scope' => 'read']);

flow_api_register('PATCH', '/orders/{id}', static function (array $ctx, array $params, array $req): array {
    $row = flow_api_order_load(flow_api_id_param($params));
    $id = (int) $row['reminder_id'];
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, ['status', 'internal_note']);
    $status = null;
    if (array_key_exists('status', $body)) {
        if (!is_string($body['status']) || !in_array($body['status'], ['open', 'done'], true)) {
            $err[] = ['field' => 'status', 'message' => 'open eller done.'];
        } else {
            $status = $body['status'];
        }
    }
    $note = flow_api_body_str($body, 'internal_note', 4000, $err, false);
    if ($status === null && $note === null && $err === []) {
        $err[] = ['field' => 'body', 'message' => 'Ange status och/eller internal_note.'];
    }
    flow_api_order_boot();
    if ($note !== null && !function_exists('flow_onote_save')) {
        throw new FlowApiException(503, 'unavailable', 'Interna anteckningar är inte tillgängliga för den här kunden.');
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    try {
        if ($status !== null && $status !== (af_ordrar_allt_klart($row) ? 'done' : 'open')) {
            // Bara klarflaggan (manual_done). Rör inte faktura, Fortnox, utbetalning, mejl eller SMS.
            $saved = af_ordrar_manual_done($status === 'done' ? ['id' => $id] : ['id' => $id, 'undo' => '1']);
            if (($status === 'done') !== af_ordrar_allt_klart($saved)) {
                throw new FlowApiException(409, 'conflict', 'Ordern är klar på annat sätt än klarmarkering och kan inte öppnas via API:t.');
            }
        }
        if ($note !== null) {
            flow_onote_save(['id' => $id, 'body' => $note]); // text utan bilder
        }
    } catch (InvalidArgumentException $e) {
        if ($e->getMessage() === 'Ordern finns inte.') {
            throw flow_api_not_found('Ordern');
        }
        if ($e->getMessage() === 'Inte behörig.') {
            throw new FlowApiException(403, 'forbidden', 'Inte behörig.');
        }
        throw flow_api_invalid([['field' => 'body', 'message' => $e->getMessage()]]);
    }
    $view = flow_api_order_view(flow_api_order_load((string) $id));
    $view['notes'] = flow_api_order_notes($id);
    $res = flow_api_ok($view);
    $res['target'] = ['type' => 'order', 'id' => (string) $id];

    return $res;
});
