<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/mailings (Utskick, nyhetsbrev). Läser och skriver bara via Utskicks core-funktioner (flow_nyhetsbrev_create/save/block,
 * flow_nyhetsbrev_campaign, flow_utskick_report, flow_utskick_action utskick.confirm), som alla filtrerar på nyckelns kund.
 * Kunden kommer alltid ur nyckeln. Bara utkast (och ännu obekräftade schemalagda) kan ändras. Inget raderas.
 *
 * Skicka (POST /mailings/{id}/send) är samma flöde som knappen «Skicka» i Utskick (utskick.confirm): kampanjutskick påslaget för kunden,
 * massutskick på, SES konfigurerat, målgruppstak, adminspärr över tröskeln, dubblettspärr (redan bekräftad kampanj skickas inte igen)
 * och send_guard i själva sändningen gäller oförändrat. Skicka kräver uttryckligt {"confirm": "SKICKA"}.
 * Svaren innehåller aldrig mottagarlistor, adresser eller designens HTML.
 */

const FLOW_API_MAILING_STATUSES = ['draft', 'scheduled', 'sending', 'paused', 'stopped', 'cancelled', 'sent', 'archived'];
const FLOW_API_MAILING_STATUS_MAP = [
    'utkast' => 'draft', 'schemalagd' => 'scheduled', 'skickar' => 'sending', 'pausad' => 'paused',
    'stoppad' => 'stopped', 'avbruten' => 'cancelled', 'skickad' => 'sent', 'arkiverad' => 'archived',
];

function flow_api_mailing_boot(): void
{
    // Webben laddar bara kärnlistan; målgrupps- och kampanjfunktionerna behöver kontakter, datastore och filter.
    flow_api_load_core(['datastore.php', 'flags.php', 'filters.php', 'contacts_sole.php', 'snapshots.php', 'kontakter.php', 'kontakter_name_address.php']);
    require_once dirname(__DIR__, 2) . '/nyhetsbrev.php';
    require_once dirname(__DIR__, 2) . '/utskick_actions.php';
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_api_mailing_view(array $row): array
{
    $str = static fn (mixed $v): ?string => trim((string) ($v ?? '')) !== '' ? trim((string) $v) : null;

    return [
        'id' => (int) $row['id'],
        'name' => (string) ($row['name'] ?? ''),
        'subject' => (string) ($row['subject'] ?? ''),
        'status' => FLOW_API_MAILING_STATUS_MAP[(string) ($row['status'] ?? '')] ?? 'draft',
        'scheduled_at' => $str($row['scheduled_at'] ?? null),
        'created_at' => $str($row['created_at'] ?? null),
        'updated_at' => $str($row['updated_at'] ?? null),
    ];
}

/** Utskicket i nyckelns kund, annars 404. @return array<string, mixed> */
function flow_api_mailing_load(string $id): array
{
    flow_api_mailing_boot();
    if (preg_match('/\A[1-9]\d{0,9}\z/', $id) !== 1) {
        throw flow_api_not_found('Utskicket');
    }
    $row = flow_nyhetsbrev_campaign((int) $id); // WHERE tenant_id = nyckelns kund
    if ($row === null) {
        throw flow_api_not_found('Utskicket');
    }

    return $row;
}

/** @param array<string, mixed> $row @return array<string, mixed> */
function flow_api_mailing_detail(array $row): array
{
    $id = (int) $row['id'];
    $out = flow_api_mailing_view($row);
    $out['preheader'] = trim((string) ($row['preheader'] ?? '')) !== '' ? (string) $row['preheader'] : null;
    $out['audience'] = flow_utskick_audience_from_campaign($row);
    $out['from_email'] = trim((string) ($row['from_email'] ?? '')) !== '' ? (string) $row['from_email'] : null;
    $out['editor'] = (string) ($row['editor'] ?? '') === 'design' ? 'design' : 'blocks';
    $out['confirmed'] = (int) ($row['confirmed'] ?? 0) === 1;
    $out['blocks'] = array_map(static fn (array $b): array => [
        'kind' => (string) $b['kind'],
        'body' => (string) $b['body'],
        'href' => (string) $b['href'] !== '' ? (string) $b['href'] : null,
        'alt_text' => (string) $b['alt_text'] !== '' ? (string) $b['alt_text'] : null,
    ], flow_nyhetsbrev_blocks($id));
    $rep = flow_utskick_report($id);
    $out['stats'] = array_intersect_key($rep, array_flip(['sent', 'delivered', 'bounce_hard', 'bounce_soft', 'unique_opens', 'unique_clicks', 'unsub', 'complaint', 'failed', 'pending']));

    return $out;
}

/** Kampanjen går att ändra: utkast, eller schemalagd men ännu inte bekräftad. @param array<string, mixed> $row */
function flow_api_mailing_editable(array $row): bool
{
    return in_array((string) ($row['status'] ?? ''), ['utkast', 'schemalagd'], true) && (int) ($row['confirmed'] ?? 0) !== 1;
}

/**
 * Blocken ur kroppen. Fel läggs i $err.
 *
 * @param array<string, mixed> $body
 * @param list<array{field: string, message: string}> $err
 * @return list<array{kind: string, body: string, href: string, alt_text: string}>|null
 */
function flow_api_mailing_body_blocks(array $body, array &$err): ?array
{
    if (!array_key_exists('blocks', $body)) {
        return null;
    }
    $raw = $body['blocks'];
    if (!is_array($raw) || ($raw !== [] && !array_is_list($raw)) || count($raw) > 40) {
        $err[] = ['field' => 'blocks', 'message' => 'Lista med högst 40 block.'];

        return null;
    }
    $out = [];
    foreach ($raw as $i => $b) {
        $p = 'blocks.' . $i;
        if (!is_array($b) || ($b !== [] && array_is_list($b))) {
            $err[] = ['field' => $p, 'message' => 'Måste vara ett objekt.'];
            continue;
        }
        foreach (flow_api_unknown_fields($b, ['kind', 'body', 'href', 'alt_text'], $p . '.') as $e) {
            $err[] = $e;
        }
        $kind = $b['kind'] ?? null;
        if (!in_array($kind, ['text', 'image', 'button', 'divider'], true)) {
            $err[] = ['field' => $p . '.kind', 'message' => 'text, image, button eller divider.'];
            continue;
        }
        $local = [];
        $text = flow_api_body_str($b, 'body', 8000, $local);
        $alt = flow_api_body_str($b, 'alt_text', 200, $local);
        $href = flow_api_body_str($b, 'href', 500, $local);
        foreach ($local as $e) {
            $err[] = ['field' => $p . '.' . $e['field'], 'message' => $e['message']];
        }
        if ($href !== null && $href !== '' && flow_nyhetsbrev_href($href) === false) {
            $err[] = ['field' => $p . '.href', 'message' => 'Länken ska börja med https://.'];
        }
        $out[] = ['kind' => (string) $kind, 'body' => (string) $text, 'href' => (string) $href, 'alt_text' => (string) $alt];
    }

    return $out;
}

/** Sätter blocken på ett utkast (ersätter alla) via core. @param list<array{kind: string, body: string, href: string, alt_text: string}> $blocks */
function flow_api_mailing_apply_blocks(int $id, array $blocks): void
{
    foreach (flow_nyhetsbrev_blocks($id) as $old) {
        flow_nyhetsbrev_block(['id' => $id, 'op' => 'delete', 'block_id' => (int) $old['id']]);
    }
    foreach ($blocks as $b) {
        $msg = flow_nyhetsbrev_block(['id' => $id, 'op' => 'add', 'kind' => $b['kind']]);
        $all = flow_nyhetsbrev_blocks($id);
        $new = $all === [] ? null : end($all);
        if ($msg !== 'Sparad.' || !is_array($new)) {
            throw flow_api_invalid([['field' => 'blocks', 'message' => $msg]]);
        }
        $msg = flow_nyhetsbrev_block(['id' => $id, 'op' => 'save', 'block_id' => (int) $new['id']] + $b);
        if ($msg !== 'Sparad.') {
            throw flow_api_invalid([['field' => 'blocks', 'message' => $msg]]);
        }
    }
}

/**
 * Sparar namn, ämne, förhandstext, målgrupp, avsändare och tid via core (flow_nyhetsbrev_save).
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $over
 */
function flow_api_mailing_save(array $row, array $over): void
{
    $aud = array_key_exists('audience', $over) ? $over['audience'] : flow_utskick_audience_from_campaign($row);
    $msg = flow_nyhetsbrev_save([
        'id' => (int) $row['id'],
        'name' => $over['name'] ?? $row['name'],
        'subject' => $over['subject'] ?? $row['subject'],
        'preheader' => $over['preheader'] ?? ($row['preheader'] ?? ''),
        'scheduled_at' => array_key_exists('scheduled_at', $over) ? (string) $over['scheduled_at'] : (string) ($row['scheduled_at'] ?? ''),
        'from_email' => $over['from_email'] ?? ($row['from_email'] ?? ''),
        'aud_kind' => $aud['kind'] ?? 'all',
        'aud_company' => $aud['company'] ?? '',
        'aud_product' => $aud['product'] ?? '',
        'aud_q' => $aud['q'] ?? '',
        'seg' => $aud['seg'] ?? null, // segment väljs i appen, en ändring via API:t får inte tappa villkoren
    ]);
    if ($msg !== 'Sparad.') {
        $field = match (true) {
            str_contains($msg, 'Namnet') => 'name',
            str_contains($msg, 'Tiden') => 'scheduled_at',
            str_contains($msg, 'Avsändaren') => 'from_email',
            default => 'body',
        };
        throw flow_api_invalid([['field' => $field, 'message' => $msg]]);
    }
}

/** @param array<string, mixed> $body @param list<array{field: string, message: string}> $err @return array<string, mixed> */
function flow_api_mailing_body_fields(array $body, array &$err): array
{
    $over = [];
    $name = flow_api_body_str($body, 'name', 120, $err, false);
    if ($name !== null) {
        $over['name'] = $name;
    }
    foreach (['subject' => 180, 'preheader' => 180, 'from_email' => 190] as $f => $max) {
        $v = flow_api_body_str($body, $f, $max, $err);
        if ($v !== null) {
            $over[$f] = $v;
        }
    }
    if (array_key_exists('scheduled_at', $body)) {
        $s = $body['scheduled_at'];
        $parsed = $s === null ? '' : (is_string($s) ? flow_api_parse_datetime($s) : null);
        if ($parsed === null) {
            $err[] = ['field' => 'scheduled_at', 'message' => 'Datum och tid (YYYY-MM-DD HH:MM) eller null.'];
        } else {
            $over['scheduled_at'] = $s === null ? '' : substr($parsed, 0, 19);
        }
    }
    if (array_key_exists('audience', $body)) {
        $a = $body['audience'];
        if (!is_array($a) || ($a !== [] && array_is_list($a))) {
            $err[] = ['field' => 'audience', 'message' => 'Måste vara ett objekt.'];
        } else {
            foreach (flow_api_unknown_fields($a, ['kind', 'company', 'product', 'q'], 'audience.') as $e) {
                $err[] = $e;
            }
            if (isset($a['kind']) && !in_array($a['kind'], ['all', 'company', 'product', 'custom'], true)) {
                $err[] = ['field' => 'audience.kind', 'message' => 'all, company, product eller custom.'];
            }
            foreach (['company', 'product', 'q'] as $f) {
                if (isset($a[$f]) && (!is_string($a[$f]) || mb_strlen($a[$f]) > 40)) {
                    $err[] = ['field' => 'audience.' . $f, 'message' => 'Text, högst 40 tecken.'];
                }
            }
            $over['audience'] = flow_utskick_audience_spec(['kind' => $a['kind'] ?? 'all', 'company' => $a['company'] ?? '', 'product' => $a['product'] ?? '', 'q' => $a['q'] ?? '']);
        }
    }

    return $over;
}

const FLOW_API_MAILING_FIELDS = ['name', 'subject', 'preheader', 'from_email', 'scheduled_at', 'audience', 'blocks'];

flow_api_register('GET', '/mailings', static function (array $ctx, array $params, array $req): array {
    flow_api_mailing_boot();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $status = flow_api_query_str($q, 'status', 12);
    if ($status !== '' && !in_array($status, FLOW_API_MAILING_STATUSES, true)) {
        throw flow_api_invalid([['field' => 'status', 'message' => 'En av: ' . implode(', ', FLOW_API_MAILING_STATUSES) . '.']]);
    }
    $text = flow_api_query_str($q, 'q', 100);
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return flow_api_list_response([], $page, 0, false);
    }
    [$pdo] = $read;
    $dbStatus = $status !== '' ? (string) array_search($status, FLOW_API_MAILING_STATUS_MAP, true) : '';
    // ESCAPE '!' (samma mönster som flow_kontakt_like_bang): fungerar likadant i MySQL och SQLite. '\\' som ESCAPE är ett syntaxfel i MySQL.
    $like = $text !== '' ? '%' . strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%' : '';
    $args = [flow_tenant_param(), $dbStatus, $dbStatus, $like, $like, $like];
    $count = $pdo->prepare(
        "SELECT COUNT(*) FROM newsletter_campaigns WHERE tenant_id = ? AND (status = ? OR (? = '' AND status <> 'arkiverad'))"
        . " AND (? = '' OR name LIKE ? ESCAPE '!' OR subject LIKE ? ESCAPE '!')"
    );
    $count->execute($args);
    $total = (int) $count->fetchColumn();
    $stmt = $pdo->prepare(
        "SELECT id, name, subject, status, scheduled_at, created_at, updated_at FROM newsletter_campaigns WHERE tenant_id = ? AND (status = ? OR (? = '' AND status <> 'arkiverad'))"
        . " AND (? = '' OR name LIKE ? ESCAPE '!' OR subject LIKE ? ESCAPE '!')"
        . ' ORDER BY id DESC LIMIT ' . (int) $page['limit'] . ' OFFSET ' . (int) $page['offset']
    );
    $stmt->execute($args);
    $rows = array_map('flow_api_mailing_view', $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

    return flow_api_list_response($rows, $page, $total, $total > $page['offset'] + $page['limit']);
}, ['scope' => 'read']);

flow_api_register('GET', '/mailings/templates', static function (): array {
    flow_api_mailing_boot();
    $read = flow_nyhetsbrev_read();
    $out = [];
    if ($read !== null) {
        try {
            $stmt = $read[0]->prepare('SELECT id, name, created_at, updated_at FROM newsletter_templates WHERE tenant_id = ? AND archived = 0 ORDER BY id DESC LIMIT 100');
            $stmt->execute([flow_tenant_param()]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
                $out[] = ['id' => (int) $t['id'], 'name' => (string) $t['name'], 'created_at' => (string) $t['created_at'], 'updated_at' => (string) $t['updated_at']];
            }
        } catch (Throwable) {
            $out = []; // tabellen finns inte ännu
        }
    }

    return flow_api_ok($out, ['count' => count($out)]);
}, ['scope' => 'read']);

flow_api_register('GET', '/mailings/{id}', static function (array $ctx, array $params): array {
    return flow_api_ok(flow_api_mailing_detail(flow_api_mailing_load(flow_api_id_param($params))));
}, ['scope' => 'read']);

flow_api_register('POST', '/mailings', static function (array $ctx, array $params, array $req): array {
    flow_api_mailing_boot();
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, FLOW_API_MAILING_FIELDS);
    $over = flow_api_mailing_body_fields($body, $err);
    $blocks = flow_api_mailing_body_blocks($body, $err);
    if (!array_key_exists('name', $body)) {
        $err[] = ['field' => 'name', 'message' => 'Namnet krävs.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    $msg = flow_nyhetsbrev_create(['name' => $over['name'], 'subject' => $over['subject'] ?? '']);
    $id = (int) ($GLOBALS['_FLOW_NEWS_ID'] ?? 0);
    if ($msg !== 'Utkast skapat.' || $id < 1) {
        throw flow_api_invalid([['field' => 'body', 'message' => $msg]]);
    }
    $row = flow_api_mailing_load((string) $id);
    if ($blocks !== null) {
        flow_api_mailing_apply_blocks($id, $blocks);
    }
    if (array_diff_key($over, ['name' => 1, 'subject' => 1]) !== []) {
        flow_api_mailing_save($row, $over);
    }
    $res = flow_api_created(flow_api_mailing_detail(flow_api_mailing_load((string) $id)));
    $res['target'] = ['type' => 'mailing', 'id' => (string) $id];

    return $res;
});

flow_api_register('PATCH', '/mailings/{id}', static function (array $ctx, array $params, array $req): array {
    $row = flow_api_mailing_load(flow_api_id_param($params));
    $id = (int) $row['id'];
    $body = flow_api_body($req);
    $err = flow_api_unknown_fields($body, FLOW_API_MAILING_FIELDS);
    $over = flow_api_mailing_body_fields($body, $err);
    $blocks = flow_api_mailing_body_blocks($body, $err);
    if ($over === [] && $blocks === null && $err === []) {
        $err[] = ['field' => 'body', 'message' => 'Inga fält att ändra.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }
    if (!flow_api_mailing_editable($row)) {
        throw new FlowApiException(409, 'conflict', 'Bara utkast kan ändras. Utskicket är redan bekräftat, skickat eller arkiverat.');
    }
    if ($blocks !== null && (string) ($row['editor'] ?? '') === 'design') {
        throw new FlowApiException(409, 'conflict', 'Utskicket har en visuell design. Blocken kan inte ändras via API:t.');
    }
    if ($blocks !== null) {
        flow_api_mailing_apply_blocks($id, $blocks);
    }
    if ($over !== []) {
        flow_api_mailing_save($row, $over);
    }
    $res = flow_api_ok(flow_api_mailing_detail(flow_api_mailing_load((string) $id)));
    $res['target'] = ['type' => 'mailing', 'id' => (string) $id];

    return $res;
});

flow_api_register('POST', '/mailings/{id}/send', static function (array $ctx, array $params, array $req): array {
    $row = flow_api_mailing_load(flow_api_id_param($params));
    $id = (int) $row['id'];
    $body = flow_api_body($req);
    flow_api_reject_unknown($body, ['confirm']);
    if (($body['confirm'] ?? null) !== 'SKICKA') {
        throw flow_api_invalid([['field' => 'confirm', 'message' => 'Skicka kräver {"confirm": "SKICKA"}.']]);
    }
    if (!flow_api_mailing_editable($row)) {
        throw new FlowApiException(409, 'conflict', 'Utskicket är redan bekräftat, skickat, pausat eller arkiverat och skickas inte igen.');
    }
    if (trim((string) ($row['subject'] ?? '')) === '') {
        throw flow_api_invalid([['field' => 'subject', 'message' => 'Ämnet saknas.']]);
    }
    if ((string) ($row['editor'] ?? '') !== 'design' && flow_nyhetsbrev_blocks($id) === []) {
        throw flow_api_invalid([['field' => 'blocks', 'message' => 'Utskicket har inget innehåll.']]);
    }
    $flash = flow_utskick_action('utskick.confirm', ['id' => $id, 'confirm_word' => 'SKICKA', 'confirm_check' => '1']); // samma flöde som knappen
    $after = flow_nyhetsbrev_campaign($id) ?? $row;
    $ok = !str_contains($flash, 'Redan bekräftat') && (int) ($after['confirmed'] ?? 0) === 1 && in_array((string) ($after['status'] ?? ''), ['skickar', 'schemalagd'], true);
    if (!$ok) {
        $why = trim(preg_replace('/\A\s*Utskick\.\s*/u', '', $flash) ?? $flash);
        if (str_contains($flash, 'Bara admin')) {
            throw new FlowApiException(403, 'forbidden', 'Målgruppen är större än tröskeln: bara admin kan skicka. ' . $why);
        }
        throw new FlowApiException(409, 'send_unavailable', $why !== '' ? $why : 'Utskicket kunde inte skickas.');
    }
    $res = flow_api_ok(['mailing' => flow_api_mailing_detail($after), 'queued' => (string) $after['status'] === 'skickar', 'message' => 'Utskicket är bekräftat och köat.']);
    $res['target'] = ['type' => 'mailing', 'id' => (string) $id];

    return $res;
});
