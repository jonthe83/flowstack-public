<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Inkorgens bilagor i privat S3 (docs/hetzner-s3.md). Bilagans metadata får fältet s3 = {key, size, sha256}; innehållet ligger
 * under tenants/<kund>/inkorg/<in|ut>/<id>/<slump>. Mottagna sparas första gången någon öppnar dem, skickade efter lyckad sändning.
 * Är S3 av eller nere gäller vägen via Graph, SES eller lokal fil. Inget här kastar: ett S3-fel fäller aldrig en visning eller sändning.
 */

/** Hårt tak för alla bilagor på ett svar tillsammans, även pågående uppladdning. Resten lämnas utan S3-referens. */
const FLOW_INKORG_S3_SENT_SECONDS = 6;
/** Senast så här långt efter requestens start: Loopia dödar PHP vid 17–25 s, och påminnelsen och svaret till användaren ska hinna efteråt. */
const FLOW_INKORG_S3_SENT_WALL_SECONDS = 15;

/** Null när S3 är av: ingen nyckelfil, öppen demo eller okänd kund. */
function flow_inkorg_s3_storage(): ?FlowObjectStorage
{
    if (!is_file(flow_data_dir() . '/secrets/hetzner-s3.json')) {
        return null;
    }
    require_once dirname(__DIR__) . '/storage/ObjectStorage.php';
    try {
        if (function_exists('flow_demo_open_tenant_locked') && flow_demo_open_tenant_locked()) {
            return null; // öppna demon: okända gäster ska inte kunna lagra filer
        }

        return flow_object_storage(FLOW_S3_ATTACHMENTS);
    } catch (Throwable) {
        return null;
    }
}

/** @return array{key:string, size:int, sha256:string}|null referensen som sparas i bilagans metadata */
function flow_inkorg_s3_save(string $direction, string $ownerId, string $bytes, float $until = INF): ?array
{
    $storage = flow_inkorg_s3_storage();
    if ($storage === null || $bytes === '' || strlen($bytes) > flow_inkorg_attachment_max_bytes()) {
        return null;
    }
    if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $ownerId) !== 1) {
        $ownerId = substr(hash('sha256', $ownerId), 0, 32);
    }
    try {
        $key = $storage->newKey('inkorg', $direction, $ownerId);
        if ($storage->put($key, $bytes, $until)) {
            return ['key' => $key, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
    } catch (Throwable) {
    }
    flow_inkorg_attachment_log('sparades inte i S3');

    return null;
}

/**
 * Bilagan ur S3. Storlek och sha256 måste stämma. none = ingen referens eller S3 av, missing = borta, trasig eller annan kunds
 * nyckel, down = S3 svarar inte.
 *
 * @param array<string, mixed> $att
 * @return array{state:'ok'|'none'|'missing'|'down', bytes:string}
 */
function flow_inkorg_s3_read(array $att): array
{
    $ref = $att['s3'] ?? null;
    $storage = is_array($ref) ? flow_inkorg_s3_storage() : null;
    if ($storage === null) {
        return ['state' => 'none', 'bytes' => ''];
    }
    $key = (string) ($ref['key'] ?? '');
    if (!$storage->keyOk($key)) {
        flow_inkorg_attachment_log('ogiltig S3-nyckel avvisad');

        return ['state' => 'missing', 'bytes' => ''];
    }
    try {
        $got = $storage->get($key, flow_inkorg_attachment_max_bytes());
    } catch (Throwable) {
        $got = ['state' => 'down', 'bytes' => ''];
    }
    if ($got['state'] === 'ok' && (strlen($got['bytes']) !== (int) ($ref['size'] ?? -1) || !hash_equals((string) ($ref['sha256'] ?? ''), hash('sha256', $got['bytes'])))) {
        $got = ['state' => 'missing', 'bytes' => ''];
    }
    if ($got['state'] !== 'ok') {
        flow_inkorg_attachment_log($got['state'] === 'down' ? 'S3 svarar inte' : 'saknas eller är trasig i S3');
    }

    return $got;
}

/**
 * Mottagen bilaga som just visats från Graph eller SES sparas i S3, så att nästa öppning läser därifrån.
 * Körs efter att filen skickats till webbläsaren och efter att sessionen släppts.
 *
 * @param array<string, mixed> $msg
 */
function flow_inkorg_s3_fill(array $msg, int $index, string $bytes): void
{
    $att = $msg['attachments'][$index] ?? null;
    if (!is_array($att) || flow_inkorg_s3_storage() === null) {
        return;
    }
    if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0 && @ob_end_flush()) {
            }
            flush();
        }
    }
    if (function_exists('flow_pdo_release_if_idle')) {
        flow_pdo_release_if_idle(); // ingen databasanslutning under uppladdningen
    }
    $id = (string) ($msg['id'] ?? '');
    $ref = flow_inkorg_s3_save('in', $id, $bytes);
    if ($ref === null) {
        return;
    }
    $face = static fn (array $a): array => [$a['graph_attachment_id'] ?? null, $a['ses_part'] ?? null, $a['name'] ?? null, $a['s3'] ?? null];
    $saved = false;
    try {
        flow_inkorg_update($id, static function (array $row) use ($index, $att, $ref, $face, &$saved): array {
            $cur = $row['attachments'][$index] ?? null;
            // Listan ändrad eller referensen redan satt av en samtidig öppning: den vinner.
            $saved = is_array($cur) && $face($cur) === $face($att);
            if ($saved) {
                $row['attachments'][$index]['s3'] = $ref;
            }

            return $row;
        });
    } catch (Throwable) {
        $saved = false;
    }
    if (!$saved) {
        try {
            flow_inkorg_s3_storage()?->delete($ref['key']); // bara objektet vi själva just skrev och som inget pekar på
        } catch (Throwable) {
        }
    }
}

/**
 * Bilagorna på ett skickat svar. Körs efter lyckad sändning och efter att den skickade raden sparats.
 *
 * @param list<array<string, mixed>> $files
 */
function flow_inkorg_s3_save_sent(string $tid, string $draftId, array $files): void
{
    if (flow_inkorg_s3_storage() === null) {
        return;
    }
    $now = microtime(true);
    $started = $GLOBALS['_FLOW_TICK_REQUEST_STARTED'] ?? (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) ? $now : ($_SERVER['REQUEST_TIME_FLOAT'] ?? $now));
    $until = min($now + FLOW_INKORG_S3_SENT_SECONDS, (float) $started + FLOW_INKORG_S3_SENT_WALL_SECONDS);
    $rows = [];
    $any = false;
    foreach ($files as $file) {
        $bytes = (string) ($file['content'] ?? '');
        $name = flow_inkorg_attachment_safe_name((string) ($file['filename'] ?? ''));
        $row = ['name' => $name, 'filename' => $name, 'mime' => flow_inkorg_attachment_safe_mime((string) ($file['content_type'] ?? '')), 'size' => strlen($bytes)];
        $ref = flow_inkorg_s3_save('ut', $draftId, $bytes, $until);
        $any = $any || $ref !== null;
        $rows[] = $row + ($ref !== null ? ['s3' => $ref] : ['openable' => 0]);
    }
    if (!$any) {
        return;
    }
    try {
        flow_inkorg_thread_write($tid, static function (array $t) use ($draftId, $rows): array {
            foreach ((array) ($t['drafts'] ?? []) as $i => $d) {
                if (is_array($d) && ($d['id'] ?? '') === $draftId) {
                    $t['drafts'][$i]['attachments'] = $rows;
                }
            }

            return $t;
        });
    } catch (Throwable) {
        flow_inkorg_attachment_log('S3-referensen på det skickade svaret sparades inte');
    }
}

/**
 * Ett skickat svar i samma form som ett meddelande, så att dess bilagor går genom samma kontroller och samma väg.
 * Ärendet läses i den inloggade kunden och måste vara synligt för personen.
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_sent_attachment_message(string $draftId, string $threadId): ?array
{
    $threadId = trim($threadId);
    if ($threadId === '' || preg_match('/^(?:d|mg)-[0-9a-f]{12,24}$/D', $draftId) !== 1) {
        return null;
    }
    $t = flow_inkorg_thread_one($threadId);
    if (!is_array($t) || !flow_inkorg_thread_row_allowed($t)) {
        return null;
    }
    foreach ((array) ($t['drafts'] ?? []) as $d) {
        if (is_array($d) && ($d['id'] ?? '') === $draftId && ($d['state'] ?? '') === 'sent') {
            return [
                'id' => $draftId,
                'thread_id' => (string) ($t['id'] ?? ''),
                'company' => trim((string) ($t['company'] ?? '')) ?: flow_inkorg_thread_company($t),
                'sent_reply' => true,
                'attachments' => array_values((array) ($d['attachments'] ?? [])),
            ];
        }
    }

    return null;
}
