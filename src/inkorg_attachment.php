<?php

declare(strict_types=1);

require_once __DIR__ . '/inkorg/bilaga_s3.php';

/**
 * Bilagor i Inkorgen: bara metadata på disk/SQL.
 * Innehållet läses ur privat S3 när det finns där (src/inkorg/bilaga_s3.php), annars live från Microsoft Graph, SES eller en redan sparad fil.
 */

const FLOW_INKORG_ATTACHMENT_MAX_BYTES = 26214400;

function flow_inkorg_attachment_max_bytes(): int
{
    if (defined('FLOW_HS_IMPORT_MAX_BYTES')) {
        return (int) FLOW_HS_IMPORT_MAX_BYTES;
    }

    return FLOW_INKORG_ATTACHMENT_MAX_BYTES;
}

function flow_inkorg_attachment_safe_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = str_replace(["\0", "\r", "\n", '"', '\\'], '', $name);
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return 'bilaga';
    }

    return mb_substr($name, 0, 180);
}

function flow_inkorg_attachment_safe_mime(string $mime): string
{
    $mime = strtolower(trim(explode(';', $mime, 2)[0]));
    if ($mime === 'image/jpg' || $mime === 'image/pjpeg') {
        $mime = 'image/jpeg';
    }
    if (preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) !== 1) {
        return 'application/octet-stream';
    }

    return $mime;
}

/** Inline bara för png, jpeg, gif, webp, pdf och ren text. Html, svg och allt annat laddas ner. */
function flow_inkorg_attachment_inline_ok(string $mime, string $name): bool
{
    $mime = flow_inkorg_attachment_safe_mime($mime);
    $ext = strtolower(pathinfo(flow_inkorg_attachment_safe_name($name), PATHINFO_EXTENSION));
    $blockedExt = ['html', 'htm', 'svg', 'xhtml', 'js', 'mjs', 'xml', 'shtml', 'svgz'];
    if (in_array($ext, $blockedExt, true)) {
        return false;
    }
    $blockedMime = [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'application/javascript',
        'text/javascript',
    ];
    if (in_array($mime, $blockedMime, true)) {
        return false;
    }
    $safe = [
        'image/png' => ['png'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'application/pdf' => ['pdf'],
        'text/plain' => ['txt', 'text'],
    ];
    if (!isset($safe[$mime])) {
        return false;
    }
    if ($ext === '') {
        return true;
    }

    return in_array($ext, $safe[$mime], true);
}

function flow_inkorg_attachment_size_label(int $bytes): string
{
    $bytes = max(0, $bytes);
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        $n = $bytes / 1024;
        $decimals = $n >= 10 ? 0 : 1;

        return number_format($n, $decimals, ',', '') . ' kB';
    }
    $n = $bytes / 1048576;
    $decimals = $n >= 10 ? 0 : 1;

    return number_format($n, $decimals, ',', '') . ' MB';
}

/**
 * Fil som redan ligger under data/inkorg. Ny post skapar ingen sådan fil.
 */
function flow_inkorg_attachment_local_file(string $path): ?string
{
    $path = str_replace("\0", '', trim($path));
    if ($path === '') {
        return null;
    }
    foreach (preg_split('#[\\\\/]+#', $path) ?: [] as $part) {
        if ($part === '..') {
            return null;
        }
    }
    if (!function_exists('flow_inkorg_dir')) {
        return null;
    }
    $root = realpath(flow_inkorg_dir());
    if ($root === false) {
        return null;
    }
    $candidate = $path;
    if (!str_starts_with($path, '/')) {
        $candidate = $root . '/' . ltrim(str_replace('\\', '/', $path), '/');
    }
    $real = realpath($candidate);
    if ($real === false || !is_file($real)) {
        return null;
    }
    if ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $real;
}

/**
 * Metadata som får sparas. Inget innehåll.
 *
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>|null
 */
function flow_inkorg_attachment_meta_from(array $att, array $ctx = []): ?array
{
    $rawName = trim((string) ($att['name'] ?? $att['filename'] ?? $att['fileName'] ?? ''));
    $name = flow_inkorg_attachment_safe_name($rawName);
    $mimeGiven = isset($att['mime']) || isset($att['content_type']) || isset($att['contentType']) || isset($att['mimeType']);
    $mime = flow_inkorg_attachment_safe_mime((string) ($att['mime'] ?? $att['content_type'] ?? $att['contentType'] ?? $att['mimeType'] ?? ''));
    $sizeGiven = array_key_exists('size', $att);
    $size = max(0, (int) ($att['size'] ?? 0));
    $graphAid = trim((string) ($att['graph_attachment_id'] ?? ''));
    $rawId = trim((string) ($att['id'] ?? ''));
    if ($graphAid === '' && $rawId !== '' && preg_match('/^\d+$/', $rawId) !== 1) {
        $graphAid = $rawId;
    }
    if ($graphAid === '' && !empty($ctx['from_graph']) && $rawId !== '') {
        $graphAid = $rawId;
    }
    $graphMid = trim((string) ($att['graph_message_id'] ?? $ctx['graph_message_id'] ?? ''));
    $mailbox = trim((string) ($att['mailbox'] ?? $att['graph_mailbox'] ?? $ctx['mailbox'] ?? ''));
    $hsAid = trim((string) ($att['hs_attachment_id'] ?? ''));
    $pathIn = trim((string) ($att['path'] ?? ''));
    if ($pathIn === '' && isset($att['file']) && is_string($att['file'])) {
        $pathIn = trim($att['file']);
    }
    $local = $pathIn !== '' ? flow_inkorg_attachment_local_file($pathIn) : null;
    if ($rawName === '' && $graphAid === '' && $hsAid === '' && $local === null) {
        return null;
    }
    $item = [
        'name' => $rawName !== '' ? $name : 'bilaga',
        'filename' => $rawName !== '' ? $name : 'bilaga',
        'mime' => $mimeGiven || $rawName !== '' || $graphAid !== '' || $hsAid !== '' ? $mime : 'application/octet-stream',
        'size' => $sizeGiven ? $size : 0,
    ];
    if ($graphAid !== '') {
        $item['graph_attachment_id'] = mb_substr($graphAid, 0, 300);
    }
    if ($graphMid !== '') {
        $item['graph_message_id'] = mb_substr($graphMid, 0, 400);
    }
    if ($mailbox !== '') {
        $item['mailbox'] = mb_substr($mailbox, 0, 200);
    }
    foreach (['hs_conversation_id', 'hs_thread_id', 'hs_attachment_id', 'internet_message_id'] as $key) {
        $value = trim((string) ($att[$key] ?? ''));
        if ($value !== '') {
            $item[$key] = mb_substr($value, 0, 300);
        }
    }
    $company = (string) ($att['company'] ?? '');
    if (!in_array($company, flow_company_scan_ids(), true)) {
        $company = (string) ($ctx['company'] ?? '');
    }
    if (in_array($company, flow_company_scan_ids(), true)) {
        $item['company'] = $company;
    }
    if (array_key_exists('isInline', $att) || array_key_exists('is_inline', $att)) {
        $item['is_inline'] = (!empty($att['isInline']) || !empty($att['is_inline'])) ? 1 : 0;
    }
    $odata = strtolower((string) ($att['@odata.type'] ?? $att['odata_type'] ?? ''));
    $kind = strtolower(trim((string) ($att['kind'] ?? '')));
    $type = $odata !== '' ? $odata : $kind;
    if (str_contains($type, 'referenceattachment') || $type === 'reference') {
        $item['kind'] = 'reference';
        $item['openable'] = 0;
    } elseif (str_contains($type, 'itemattachment') || $type === 'item') {
        $item['kind'] = 'item';
        $item['openable'] = 0;
    } elseif ($odata !== '' && str_contains($odata, 'fileattachment')) {
        $item['kind'] = 'file';
    }
    if (array_key_exists('openable', $att) && empty($att['openable'])) {
        $item['openable'] = 0;
    }
    $cid = trim((string) ($att['contentId'] ?? $att['content_id'] ?? ''), "<> \t");
    if ($cid !== '') {
        $item['content_id'] = mb_substr($cid, 0, 200);
    }
    if (isset($att['ses_part']) && is_numeric($att['ses_part']) && (int) $att['ses_part'] >= 0) {
        $item['ses_part'] = (int) $att['ses_part']; // SES-mejl: bilagans index i råmejlet (src/inkorg/ses_bilaga.php)
    }
    if ($local !== null && function_exists('flow_inkorg_dir')) {
        $root = realpath(flow_inkorg_dir());
        if ($root !== false && str_starts_with($local, $root . DIRECTORY_SEPARATOR)) {
            $item['path'] = ltrim(substr($local, strlen($root)), '/');
            if (!$sizeGiven) {
                $item['size'] = (int) filesize($local);
            }
        }
    }

    return $item;
}

/**
 * @param list<mixed> $rows
 * @param array<string, mixed> $ctx
 * @return list<array<string, mixed>>
 */
function flow_inkorg_attachment_meta_list(array $rows, array $ctx = []): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $meta = flow_inkorg_attachment_meta_from($row, $ctx);
        if ($meta !== null) {
            $out[] = $meta;
        }
    }

    return $out;
}

function flow_inkorg_attachment_log(string $why, string $detail = ''): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $detail = str_replace(["\r", "\n"], ' ', $detail);
    $detail = preg_replace('/Bearer\s+\S+/i', 'Bearer [borttagen]', $detail) ?? $detail;
    $detail = preg_replace('/(access_token|client_secret|refresh_token)(["\'\s:=]+)[^\s"\'&]+/i', '$1$2[borttagen]', $detail) ?? $detail;
    if (function_exists('flow_log_mask_text')) {
        $detail = flow_log_mask_text($detail);
    }
    if (strlen($detail) > 160) {
        $detail = substr($detail, 0, 160);
    }
    $line = 'Bilaga: ' . trim($why);
    if (trim($detail) !== '') {
        $line .= ' ' . trim($detail);
    }
    flow_log_app_error('inkorg', $line, ['level' => 'info', 'no_webhook' => true]);
}

/**
 * Lista från Graph. ok är false vid fel (då ska inget skrivas över).
 * Inline-bilder och item/reference tas med. Inget contentBytes.
 *
 * @return array{ok:bool, rows:list<array<string, mixed>>}
 */
function flow_inkorg_graph_attachment_query(string $mailbox, string $messageId): array
{
    if ($mailbox === '' || $messageId === '' || !function_exists('flow_graph_api')) {
        return ['ok' => false, 'rows' => []];
    }
    try {
        $list = flow_graph_api(
            'GET',
            'users/' . rawurlencode($mailbox) . '/messages/' . rawurlencode($messageId) . '/attachments?$select=id,name,size,contentType,isInline'
        );
    } catch (Throwable $e) {
        flow_inkorg_attachment_log('listan misslyckades', $e->getMessage());

        return ['ok' => false, 'rows' => []];
    }
    $code = (int) ($list['code'] ?? 0);
    $body = $list['body'] ?? null;
    if ($code !== 200 || !is_array($body) || !array_key_exists('value', $body) || !is_array($body['value'])) {
        if ($code !== 200) {
            $blocked = !empty($list['blocked'])
                || ($code === 0 && function_exists('flow_page_blocks_external') && flow_page_blocks_external());
            flow_inkorg_attachment_log('listan misslyckades', $blocked ? 'blockerad (HTML-sida)' : ('graph ' . $code));
        }

        return ['ok' => false, 'rows' => []];
    }
    $rows = [];
    foreach ($body['value'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (!array_key_exists('name', $row) && !array_key_exists('filename', $row)) {
            continue;
        }
        unset($row['contentBytes'], $row['content'], $row['data'], $row['bytes']);
        $rows[] = $row;
    }

    return [
        'ok' => true,
        'rows' => flow_inkorg_attachment_meta_list($rows, [
            'graph_message_id' => $messageId,
            'mailbox' => $mailbox,
            'from_graph' => true,
        ]),
    ];
}

function flow_inkorg_message_graph_box(array $msg): string
{
    $box = trim((string) ($msg['graph_mailbox'] ?? ''));
    if ($box !== '') {
        return $box;
    }
    foreach ((array) ($msg['attachments'] ?? []) as $att) {
        if (!is_array($att)) {
            continue;
        }
        $one = trim((string) ($att['mailbox'] ?? $att['graph_mailbox'] ?? ''));
        if ($one !== '') {
            return $one;
        }
    }
    $company = function_exists('flow_inkorg_message_company') ? flow_inkorg_message_company($msg) : '';
    if ($company !== '' && function_exists('flow_graph_mailboxes')) {
        return trim((string) (flow_graph_mailboxes()[$company] ?? ''));
    }

    return '';
}

/**
 * Hämtar bara metadata och sparar den på mejlet. Inget bilageinnehåll.
 *
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_inkorg_message_attachments_pull(array $msg): array
{
    $id = trim((string) ($msg['id'] ?? ''));
    $gid = trim((string) ($msg['graph_id'] ?? ''));
    $box = flow_inkorg_message_graph_box($msg);
    if ($id === '' || $gid === '' || $box === '' || (int) ($msg['attachments_listed'] ?? 0) === 1) {
        return $msg;
    }
    if (!function_exists('flow_inkorg_update')) {
        return $msg;
    }
    $q = flow_inkorg_graph_attachment_query($box, $gid);
    if (empty($q['ok'])) {
        return $msg;
    }
    $rows = $q['rows'];
    try {
        $saved = flow_inkorg_update($id, static function (array $row) use ($rows): array {
            $kept = [];
            foreach ((array) ($row['attachments'] ?? []) as $att) {
                if (!is_array($att)) {
                    continue;
                }
                $aid = trim((string) ($att['graph_attachment_id'] ?? ''));
                if ($aid !== '') {
                    foreach ($rows as $i => $new) {
                        if (isset($att['s3']) && ($new['graph_attachment_id'] ?? '') === $aid) {
                            $rows[$i]['s3'] = $att['s3']; // redan sparad i S3: referensen följer med till den nya listan
                        }
                    }
                    continue;
                }
                $kept[] = $att;
            }
            $row['attachments'] = array_values(array_merge($rows, $kept));
            $row['attachments_listed'] = 1;

            return $row;
        });
    } catch (Throwable $e) {
        flow_inkorg_attachment_log('listan sparades inte', $e->getMessage());

        return $msg;
    }
    if (is_array($saved)) {
        return $saved;
    }
    $msg['attachments'] = $rows;
    $msg['attachments_listed'] = 1;

    return $msg;
}

/**
 * När tråden öppnas: metadata för mejl som ännu inte listats. Tak så sidan inte väntar på hela historiken.
 *
 * @param list<array<string, mixed>> $msgs
 * @return list<array<string, mixed>>
 */
function flow_inkorg_thread_attachments_fill(array $msgs, int $budget = 6): array
{
    $out = [];
    $left = max(0, $budget);
    foreach ($msgs as $m) {
        if (!is_array($m)) {
            continue;
        }
        $needs = trim((string) ($m['graph_id'] ?? '')) !== '' && (int) ($m['attachments_listed'] ?? 0) !== 1;
        if ($needs && $left > 0) {
            $left--;
            $m = flow_inkorg_message_attachments_pull($m);
        }
        $out[] = $m;
    }

    return $out;
}

function flow_inkorg_attachment_icon_svg(): string
{
    return '<svg class="ix-att-ico" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M16.5 6.5v9.2a4.5 4.5 0 1 1-9 0V6.2a3 3 0 1 1 6 0v8.6a1.5 1.5 0 0 1-3 0V7.4h-1.5v7.4a3 3 0 0 0 6 0V6.2a4.5 4.5 0 0 0-9 0v9.5a6 6 0 0 0 12 0V6.5h-1.5z"/></svg>';
}

/** @param array<string, mixed> $msg */
function flow_inkorg_attachment_needs_list(array $msg): bool
{
    if (trim((string) ($msg['graph_id'] ?? '')) === '' || (int) ($msg['attachments_listed'] ?? 0) === 1) {
        return false;
    }

    return flow_inkorg_message_graph_box($msg) !== '';
}

/**
 * Redan känd metadata ritas direkt. Olistad Outlook-rad får en platshållare.
 * Själva Graph-anropet sker i ix_part=attachments, inte i HTML-renderingen.
 *
 * @param array<string, mixed> $msg
 */
function flow_inkorg_attachment_slot_html(array $msg): string
{
    $links = flow_inkorg_attachment_links_html($msg);
    if ($links !== '') {
        return $links;
    }
    if (!flow_inkorg_attachment_needs_list($msg)) {
        return '';
    }
    $id = htmlspecialchars((string) ($msg['id'] ?? ''), ENT_QUOTES, 'UTF-8');
    $thread = htmlspecialchars((string) ($msg['thread_id'] ?? ''), ENT_QUOTES, 'UTF-8');

    return '<div class="ix-atts" data-ix-atts="' . $id . '" data-ix-thread="' . $thread . '" aria-busy="true">'
        . '<p class="ix-att ix-att-wait">Hämtar bilagor…</p></div>';
}

/**
 * Kort Graph-budget för bilagelistan. Anroparen måste redan vara inloggad.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function flow_inkorg_attachment_external(callable $fn): mixed
{
    $hadTimeout = array_key_exists('_FLOW_GRAPH_HTTP_TIMEOUT', $GLOBALS);
    $prevTimeout = $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] ?? null;
    $hadConnect = array_key_exists('_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT', $GLOBALS);
    $prevConnect = $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] ?? null;
    $hadBudget = array_key_exists('_FLOW_GRAPH_BUDGET_CAP', $GLOBALS);
    $prevBudget = $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] ?? null;
    unset($GLOBALS['_FLOW_GRAPH_BUDGET_CAP']); // fast tak, inte budget
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = 4;
    $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] = 4;
    try {
        return $fn();
    } finally {
        if ($hadBudget) {
            $GLOBALS['_FLOW_GRAPH_BUDGET_CAP'] = $prevBudget;
        } else {
            unset($GLOBALS['_FLOW_GRAPH_BUDGET_CAP']);
        }
        if ($hadTimeout) {
            $GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT'] = $prevTimeout;
        } else {
            unset($GLOBALS['_FLOW_GRAPH_HTTP_TIMEOUT']);
        }
        if ($hadConnect) {
            $GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT'] = $prevConnect;
        } else {
            unset($GLOBALS['_FLOW_GRAPH_HTTP_CONNECT_TIMEOUT']);
        }
    }
}

/**
 * Tråden för bilagelistan. SQL-öppning först. JSON-indexet kan sakna brev efter en listsida.
 *
 * @return ?array<string, mixed>
 */
function flow_inkorg_attachment_thread(string $threadId): ?array
{
    $threadId = trim($threadId);
    if ($threadId === '') {
        return null;
    }
    if (!function_exists('flow_inkorg_use_sql') || !flow_inkorg_use_sql()) {
        unset(
            $GLOBALS['_FLOW_INKORG_PROJ'],
            $GLOBALS['_FLOW_INKORG_PROJ_FP'],
            $GLOBALS['_FLOW_INKORG_PROJ_BODIES'],
            $GLOBALS['_FLOW_INKORG_PROJ_OFF'],
            $GLOBALS['_FLOW_INKORG_PROJ_MID']
        );
    }
    $seed = function_exists('flow_inkorg_get') ? flow_inkorg_get($threadId) : null;
    $open = function_exists('flow_inkorg_fast_open') ? flow_inkorg_fast_open($threadId) : null;
    $messages = is_array($open) ? (array) ($open['messages'] ?? []) : [];
    if ($messages !== []) {
        return $open;
    }
    $tid = is_array($seed) ? (string) ($seed['thread_id'] ?? $threadId) : $threadId;
    if ($tid !== $threadId && function_exists('flow_inkorg_fast_open')) {
        $again = flow_inkorg_fast_open($tid);
        if (is_array($again) && (array) ($again['messages'] ?? []) !== []) {
            return $again;
        }
    }
    $msgs = [];
    if (function_exists('flow_inkorg_messages')) {
        foreach (flow_inkorg_messages() as $m) {
            if (!is_array($m)) {
                continue;
            }
            if ((string) ($m['thread_id'] ?? '') === $tid || (string) ($m['id'] ?? '') === $tid) {
                $msgs[] = $m;
            }
        }
    }
    if ($msgs === [] && is_array($seed)) {
        $msgs = [$seed];
    }
    if ($msgs === []) {
        return null;
    }
    $row = function_exists('flow_inkorg_thread_row')
        ? flow_inkorg_thread_row($tid, $msgs, [])
        : ['id' => $tid, 'messages' => $msgs, 'company' => (string) ($msgs[0]['company'] ?? '')];
    if (function_exists('flow_inkorg_thread_row_allowed') && !flow_inkorg_thread_row_allowed($row)) {
        return null;
    }

    return $row;
}

/**
 * ix_part=attachments. Sparar bara metadata och lämnar HTML-raden per mejl.
 *
 * @return array{ok:bool, rows?:array<string, string>, error?:string}
 */
function flow_inkorg_attachments_payload(string $threadId): array
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        return ['ok' => false, 'error' => 'Logga in.'];
    }
    $threadId = trim($threadId);
    $open = flow_inkorg_attachment_thread($threadId);
    if (!is_array($open)) {
        return ['ok' => false, 'error' => 'Ärende saknas.'];
    }
    $msgs = function_exists('flow_inkorg_thread_view_messages')
        ? flow_inkorg_thread_view_messages((array) ($open['messages'] ?? []))
        : array_values(array_filter((array) ($open['messages'] ?? []), 'is_array'));
    $cap = function_exists('flow_inkorg_thread_message_cap') ? flow_inkorg_thread_message_cap() : 200;
    if ((string) ($_GET['alla'] ?? '') !== '1' && count($msgs) > $cap) {
        $msgs = array_slice($msgs, 0, $cap);
    }
    $rows = [];
    flow_inkorg_attachment_external(static function () use ($msgs, &$rows): void {
        $filled = flow_inkorg_thread_attachments_fill($msgs, 6);
        foreach ($filled as $m) {
            if (!is_array($m)) {
                continue;
            }
            $id = (string) ($m['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $rows[$id] = flow_inkorg_attachment_links_html($m);
        }
    });

    return ['ok' => true, 'rows' => $rows];
}

function flow_inkorg_attachments_respond(): void
{
    $payload = flow_inkorg_attachments_payload((string) ($_GET['id'] ?? ''));
    $code = !empty($payload['ok']) ? 200 : (((string) ($payload['error'] ?? '') === 'Logga in.') ? 403 : 404);
    if (function_exists('flow_json')) {
        flow_json($payload, $code);
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * index.php?p=inkorg-bilaga. Behörighet först, sedan Graph.
 */
function flow_inkorg_attachment_dispatch(string $messageId, int $index, string $aid = '', string $threadId = ''): void
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        flow_inkorg_attachment_fail(403, "Logga in.\n");

        return;
    }
    $msg = (function_exists('flow_inkorg_get') ? flow_inkorg_get($messageId) : null) ?? flow_inkorg_sent_attachment_message($messageId, $threadId);
    if (!is_array($msg)) {
        flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

        return;
    }
    if (function_exists('flow_inkorg_may_fetch_attachment') && !flow_inkorg_may_fetch_attachment($msg)) {
        flow_inkorg_attachment_fail(403, "Inte behörig.\n");

        return;
    }
    $GLOBALS['_FLOW_EXTERNAL_ALLOW'] = true;
    flow_inkorg_attachment_send($messageId, $index, $aid, $threadId);
}

/**
 * SES-mejl med nedladdningsbara bilagor: raden «[Bilagor: …]» sist i den VISADE texten är dubblett av bilageraden och tas bort.
 * Lagrad body ändras inte. Andra mejl lämnas orörda.
 *
 * @param array<string, mixed> $msg
 */
function flow_inkorg_attachment_strip_listing(array $msg, string $text): string
{
    foreach ((array) ($msg['attachments'] ?? []) as $att) {
        if (is_array($att) && isset($att['ses_part'])) {
            // Linjär strängkod (ingen regex: ReDoS och null vid ogiltig UTF-8). Allt annat än en sista «[Bilagor: …]»-rad lämnas orört.
            $t = rtrim($text);
            $p = strrpos($t, '[Bilagor: ');
            if ($p === false || !str_ends_with($t, ']') || str_contains(substr($t, $p), "\n") || substr_count($t, ']', $p) !== 1) {
                return $text;
            }

            return rtrim(substr($t, 0, $p));
        }
    }

    return $text;
}

/**
 * Rad under mejlet. Syns i både Tvättad och Original eftersom den ligger utanför de två brödtexterna.
 *
 * @param array<string, mixed> $msg
 */
function flow_inkorg_attachment_links_html(array $msg): string
{
    $rows = [];
    foreach ((array) ($msg['attachments'] ?? []) as $index => $att) {
        if (!is_array($att)) {
            continue;
        }
        $name = trim((string) ($att['name'] ?? $att['filename'] ?? ''));
        if ($name === '') {
            $name = 'Bilaga';
        }
        $size = (int) ($att['size'] ?? 0);
        $sizeLabel = $size > 0 ? flow_inkorg_attachment_size_label($size) : '';
        $openable = !array_key_exists('openable', $att) || !empty($att['openable']);
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeSize = htmlspecialchars($sizeLabel, ENT_QUOTES, 'UTF-8');
        $icon = flow_inkorg_attachment_icon_svg();
        if (!$openable) {
            $rows[] = '<p class="ix-att ix-att-dead">' . $icon
                . '<span class="ix-att-name">' . $safeName . '</span>'
                . ($sizeLabel !== '' ? '<span class="ix-att-size">' . $safeSize . '</span>' : '')
                . '<span class="ix-att-no">kan inte öppnas här</span></p>';
            continue;
        }
        $query = [
            'p' => 'inkorg-bilaga',
            'm' => (string) ($msg['id'] ?? ''),
            'n' => (int) $index,
            't' => (string) ($msg['thread_id'] ?? ''),
        ];
        $aid = trim((string) ($att['graph_attachment_id'] ?? $att['hs_attachment_id'] ?? ''));
        if ($aid !== '') {
            $query['a'] = $aid;
        }
        $href = 'index.php?' . http_build_query($query);
        if (function_exists('flow_url')) {
            $href = flow_url($href);
        }
        $safeHref = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
        $rows[] = '<a class="ix-att" href="' . $safeHref . '" target="_blank" rel="noopener">' . $icon
            . '<span class="ix-att-name">' . $safeName . '</span>'
            . ($sizeLabel !== '' ? '<span class="ix-att-size">' . $safeSize . '</span>' : '')
            . '</a>';
    }
    if ($rows === []) {
        return '';
    }

    return '<div class="ix-atts">' . implode('', $rows) . '</div>';
}

/**
 * @return array{ok:bool, bytes?:string, error?:string, code?:int}
 */
function flow_inkorg_attachment_decode_graph_body(string $raw, int $max): array
{
    if ($raw === '') {
        return ['ok' => false, 'error' => 'miss'];
    }
    $trim = ltrim($raw);
    if ($trim !== '' && $trim[0] === '{') {
        $json = json_decode($raw, true);
        if (is_array($json) && isset($json['contentBytes']) && is_string($json['contentBytes'])) {
            $bin = base64_decode($json['contentBytes'], true);
            if (!is_string($bin) || $bin === '') {
                return ['ok' => false, 'error' => 'miss'];
            }
            if (strlen($bin) > $max) {
                return ['ok' => false, 'error' => 'too_big'];
            }

            return ['ok' => true, 'bytes' => $bin];
        }

        return ['ok' => false, 'error' => 'miss'];
    }
    if (strlen($raw) > $max) {
        return ['ok' => false, 'error' => 'too_big'];
    }

    return ['ok' => true, 'bytes' => $raw];
}

/**
 * GET .../attachments/{id}/$value. Buffert i minnet, tak 25 MB, inget skrivs till disk.
 *
 * @return array{ok:bool, bytes?:string, error?:string, code?:int}
 */
function flow_inkorg_graph_attachment_fetch(string $mailbox, string $messageId, string $attachmentId, int $maxBytes): array
{
    if ($mailbox === '' || $messageId === '' || $attachmentId === '' || !function_exists('flow_graph_token')) {
        return ['ok' => false, 'error' => 'miss'];
    }
    if ($maxBytes < 1) {
        $maxBytes = flow_inkorg_attachment_max_bytes();
    }
    $token = flow_graph_token();
    if ($token === null || $token === '') {
        return ['ok' => false, 'error' => 'miss', 'code' => 0];
    }
    $url = 'https://graph.microsoft.com/v1.0/users/' . rawurlencode($mailbox)
        . '/messages/' . rawurlencode($messageId)
        . '/attachments/' . rawurlencode($attachmentId) . '/$value';
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/octet-stream'];
    if (function_exists('flow_page_blocks_external') && flow_page_blocks_external()) {
        return ['ok' => false, 'error' => 'miss', 'code' => 0, 'blocked' => true];
    }
    if (isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP'])) {
        $res = ($GLOBALS['_FLOW_GRAPH_HTTP'])('GET', $url, null, $headers);

        return flow_inkorg_attachment_result_from_http(is_array($res) ? $res : [], $maxBytes);
    }

    return flow_inkorg_graph_attachment_curl($url, $headers, $maxBytes);
}

/**
 * @param array<string, mixed> $res
 * @return array{ok:bool, bytes?:string, error?:string, code?:int}
 */
function flow_inkorg_attachment_result_from_http(array $res, int $maxBytes): array
{
    $code = (int) ($res['code'] ?? 0);
    if ($code !== 200) {
        return ['ok' => false, 'error' => 'miss', 'code' => $code];
    }
    if (!empty($res['raw']) && is_string($res['raw'])) {
        $decoded = flow_inkorg_attachment_decode_graph_body($res['raw'], $maxBytes);
        $decoded['code'] = $code;

        return $decoded;
    }
    $body = $res['body'] ?? null;
    if (is_string($body)) {
        $decoded = flow_inkorg_attachment_decode_graph_body($body, $maxBytes);
        $decoded['code'] = $code;

        return $decoded;
    }
    if (is_array($body) && isset($body['contentBytes']) && is_string($body['contentBytes'])) {
        $decoded = flow_inkorg_attachment_decode_graph_body((string) json_encode(['contentBytes' => $body['contentBytes']]), $maxBytes);
        $decoded['code'] = $code;

        return $decoded;
    }
    if ($code !== 200) {
        return ['ok' => false, 'error' => 'miss', 'code' => $code];
    }

    return ['ok' => false, 'error' => 'miss', 'code' => $code];
}

/**
 * @param list<string> $headers
 * @return array{ok:bool, bytes?:string, error?:string, code?:int}
 */
function flow_inkorg_graph_attachment_curl(string $url, array $headers, int $maxBytes): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'error' => 'miss', 'code' => 0];
    }
    $timeout = function_exists('flow_inkorg_external_timeout') ? flow_inkorg_external_timeout(25) : 25;
    $buf = '';
    $tooBig = false;
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout < 25 ? min(4, $timeout) : 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use ($maxBytes, &$tooBig): int {
            unset($curl);
            if (stripos($header, 'Content-Length:') === 0) {
                $n = (int) trim(substr($header, 15));
                if ($n > $maxBytes) {
                    $tooBig = true;
                }
            }

            return strlen($header);
        },
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buf, &$tooBig, $maxBytes): int {
            unset($curl);
            if ($tooBig || strlen($buf) + strlen($chunk) > $maxBytes) {
                $tooBig = true;

                return 0;
            }
            $buf .= $chunk;

            return strlen($chunk);
        },
    ]);
    flow_isolation_curl_exec($ch, 'graph');
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($tooBig) {
        return ['ok' => false, 'error' => 'too_big', 'code' => $code];
    }
    if ($code !== 200) {
        return ['ok' => false, 'error' => 'miss', 'code' => $code];
    }

    return flow_inkorg_attachment_decode_graph_body($buf, $maxBytes) + ['code' => $code];
}

/** @return ?string råa byte från en redan sparad rad. Ny post skriver inte sådana fält. */
function flow_inkorg_attachment_legacy_bytes(array $att): ?string
{
    if (isset($att['content']) && is_string($att['content']) && $att['content'] !== '') {
        return $att['content'];
    }
    foreach (['contentBytes', 'data'] as $key) {
        if (!isset($att[$key]) || !is_string($att[$key]) || $att[$key] === '') {
            continue;
        }
        $bin = base64_decode($att[$key], true);
        if (is_string($bin) && $bin !== '') {
            return $bin;
        }
    }

    return null;
}

function flow_inkorg_attachment_fail(int $code, string $text): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $text;
}

/** @return list<string> */
function flow_inkorg_attachment_header_lines(string $mime, string $name, ?int $length = null, bool $forceAttachment = false): array
{
    $name = flow_inkorg_attachment_safe_name($name);
    $mime = flow_inkorg_attachment_safe_mime($mime);
    $disp = !$forceAttachment && flow_inkorg_attachment_inline_ok($mime, $name) ? 'inline' : 'attachment';
    $lines = ['Content-Type: ' . $mime];
    if ($length !== null && $length >= 0) {
        $lines[] = 'Content-Length: ' . (string) $length;
    }
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'bilaga';
    $ascii = str_replace(['"', '\\'], '', $ascii);
    if ($ascii === '' || $ascii === '.' || $ascii === '..') {
        $ascii = 'bilaga';
    }
    $star = rawurlencode($name);
    $lines[] = 'Content-Disposition: ' . $disp . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . $star;
    $lines[] = 'X-Content-Type-Options: nosniff';
    $lines[] = 'Cache-Control: private, no-store';

    return $lines;
}

function flow_inkorg_attachment_headers(string $mime, string $name, ?int $length = null, bool $forceAttachment = false): void
{
    foreach (flow_inkorg_attachment_header_lines($mime, $name, $length, $forceAttachment) as $line) {
        header($line);
    }
}

function flow_inkorg_attachment_emit(string $bytes, string $mime, string $name, bool $forceAttachment = false): void
{
    flow_inkorg_attachment_headers($mime, $name, strlen($bytes), $forceAttachment);
    echo $bytes;
}

function flow_inkorg_attachment_too_big(): void
{
    flow_inkorg_attachment_fail(413, "Bilagan är för stor.\n");
}

function flow_inkorg_attachment_miss(string $detail = ''): void
{
    if ($detail !== '') {
        flow_inkorg_attachment_log('kunde inte hämtas', $detail);
    }
    flow_inkorg_attachment_fail(502, "Bilagan kunde inte hämtas.\n");
}

/**
 * Inloggad personal. Samma sida som index.php?p=inkorg-bilaga.
 * Gamla filer och inbäddade byte serveras fortfarande. Ny post hämtas från Graph.
 */
function flow_inkorg_attachment_send(string $messageId, int $index, string $aid = '', string $threadId = ''): void
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        flow_inkorg_attachment_fail(403, "Logga in.\n");

        return;
    }
    $msg = (function_exists('flow_inkorg_get') ? flow_inkorg_get($messageId) : null) ?? flow_inkorg_sent_attachment_message($messageId, $threadId);
    if (!is_array($msg)) {
        flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

        return;
    }
    if (function_exists('flow_inkorg_may_fetch_attachment') && !flow_inkorg_may_fetch_attachment($msg)) {
        flow_inkorg_attachment_fail(403, "Inte behörig.\n");

        return;
    }
    $threadId = trim($threadId);
    if ($threadId !== '' && (string) ($msg['thread_id'] ?? '') !== $threadId) {
        flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

        return;
    }
    $att = $msg['attachments'][$index] ?? null;
    if (!is_array($att)) {
        flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

        return;
    }
    $aid = trim($aid);
    if ($aid !== '') {
        $known = trim((string) ($att['graph_attachment_id'] ?? ''));
        $hs = trim((string) ($att['hs_attachment_id'] ?? ''));
        if ($aid !== $known && $aid !== $hs) {
            flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

            return;
        }
    }
    $attGid = trim((string) ($att['graph_message_id'] ?? ''));
    $msgGid = trim((string) ($msg['graph_id'] ?? ''));
    if ($attGid !== '' && $msgGid !== '' && $attGid !== $msgGid) {
        flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

        return;
    }
    if (array_key_exists('openable', $att) && empty($att['openable'])) {
        flow_inkorg_attachment_fail(404, "kan inte öppnas här.\n");

        return;
    }
    $name = (string) ($att['name'] ?? $att['filename'] ?? 'bilaga');
    $mime = (string) ($att['mime'] ?? $att['content_type'] ?? $att['contentType'] ?? 'application/octet-stream');
    $s3 = flow_inkorg_s3_read($att);
    if ($s3['state'] === 'ok') {
        flow_inkorg_attachment_emit($s3['bytes'], $mime, $name, isset($att['ses_part'])); // SES-bilagor visas aldrig inline

        return;
    }
    if (!empty($msg['sent_reply'])) { // skickat svar: S3 är enda källan
        $s3['state'] === 'down' ? flow_inkorg_attachment_miss() : flow_inkorg_attachment_fail(404, "Bilagan finns inte.\n");

        return;
    }
    if (isset($att['ses_part']) && (string) ($msg['source'] ?? '') === 'ses') { // SES-mejl: råmejlet ligger i S3, bilagan plockas ut on demand
        require_once __DIR__ . '/inkorg/ses_bilaga.php';
        flow_inkorg_attachment_send_ses($msg, $att, $index);

        return;
    }
    $max = flow_inkorg_attachment_max_bytes();
    $storedSize = (int) ($att['size'] ?? 0);
    $local = flow_inkorg_attachment_local_file((string) ($att['path'] ?? ''));
    if ($local === null && isset($att['file']) && is_string($att['file'])) {
        $local = flow_inkorg_attachment_local_file($att['file']);
    }
    if ($local !== null) {
        $bytes = filesize($local);
        if ($bytes === false || $bytes > $max) {
            flow_inkorg_attachment_too_big();

            return;
        }
        $fh = fopen($local, 'rb');
        if ($fh === false) {
            flow_inkorg_attachment_miss('fil');

            return;
        }
        flow_inkorg_attachment_headers($mime, $name, (int) $bytes);
        fpassthru($fh);
        fclose($fh);

        return;
    }
    if ($storedSize > $max) {
        flow_inkorg_attachment_too_big();

        return;
    }
    $legacy = flow_inkorg_attachment_legacy_bytes($att);
    if ($legacy !== null) {
        if (strlen($legacy) > $max) {
            flow_inkorg_attachment_too_big();

            return;
        }
        flow_inkorg_attachment_emit($legacy, $mime, $name);

        return;
    }
    $gid = trim((string) ($att['graph_attachment_id'] ?? ''));
    $box = trim((string) ($att['mailbox'] ?? $att['graph_mailbox'] ?? $msg['graph_mailbox'] ?? ''));
    $mid = trim((string) ($att['graph_message_id'] ?? $msg['graph_id'] ?? ''));
    $graphDetail = '';
    if ($gid !== '' && $box !== '' && $mid !== '') {
        $got = flow_inkorg_graph_attachment_fetch($box, $mid, $gid, $max);
        if (!empty($got['ok']) && isset($got['bytes']) && is_string($got['bytes'])) {
            if (strlen($got['bytes']) > $max) {
                flow_inkorg_attachment_too_big();

                return;
            }
            flow_inkorg_attachment_emit($got['bytes'], $mime, $name);
            flow_inkorg_s3_fill($msg, $index, $got['bytes']);

            return;
        }
        if (($got['error'] ?? '') === 'too_big') {
            flow_inkorg_attachment_too_big();

            return;
        }
        $graphDetail = !empty($got['blocked'])
            ? 'blockerad (HTML-sida)'
            : ('graph ' . (int) ($got['code'] ?? 0));
    }
    if (trim((string) ($att['hs_attachment_id'] ?? '')) !== '' || str_starts_with($messageId, 'hs-')) {
        flow_inkorg_attachment_fail(410, "Bilagan fanns i Help Scout, som inte längre används.\n");

        return;
    }
    flow_inkorg_attachment_miss($graphDetail !== '' ? $graphDetail : 'ingen källa');
}
