<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/test_lead_address.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contacts_inbox_strip.php';
require_once __DIR__ . '/inkorg_history_export.php';
require_once __DIR__ . '/inkorg_seed.php';
require_once __DIR__ . '/inkorg_contacts.php';
require_once __DIR__ . '/inkorg_views.php';
require_once __DIR__ . '/inkorg_facit.php';
require_once __DIR__ . '/Inbox/Domain/InboxCase.php';
require_once __DIR__ . '/Inbox/Http/InboxHttp.php';
require_once __DIR__ . '/Inbox/Integration/Transports.php';
require_once __DIR__ . '/Inbox/Access/ContactAccess.php';
require_once __DIR__ . '/Inbox/Access/ReminderAccess.php';
require_once __DIR__ . '/Inbox/Ingest/InboxIngest.php';
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';
require_once __DIR__ . '/inkorg/typer.php'; // uppdelning
// ---------- lagring ----------

require_once __DIR__ . '/inkorg_store.php';
require_once __DIR__ . '/inkorg_sql_migrate.php';
require_once __DIR__ . '/inkorg_side_store.php';
require_once __DIR__ . '/inkorg_attachment.php';
require_once __DIR__ . '/inkorg/lagring.php'; // uppdelning
require_once __DIR__ . '/inkorg/regler.php'; // uppdelning
require_once __DIR__ . '/inkorg/llm.php'; // uppdelning
require_once __DIR__ . '/inkorg/klassning.php'; // uppdelning
require_once __DIR__ . '/inkorg/direktgrind.php'; // direktoffert-grind före Grok
require_once __DIR__ . '/inkorg/lank_text.php'; // uppdelning
require_once __DIR__ . '/inkorg/skrappost.php'; // brevlådans skräppostmapp
require_once __DIR__ . '/inkorg/ingest.php'; // uppdelning

/**
 * Korrigering till SQL när LEGACY_JSON_WRITES är av eller flow_legacy_json_skip
 * säger att corrections är verifierad SQL. Annars jsonl.
 * Inkorgens sql-läge använder sidotabellen, som redan är SQL.
 */
function flow_inkorg_correction_write(string $line): void
{
    $line = rtrim($line, "\r\n");
    if ($line === '') {
        return;
    }
    $legacy = !function_exists('flow_legacy_json_writes') || flow_legacy_json_writes();
    $skip = function_exists('flow_legacy_json_skip') && flow_legacy_json_skip('corrections');
    if ((!$legacy || $skip) && flow_inkorg_correction_sql_add($line)) {
        return;
    }
    if (flow_inkorg_side_sql()) {
        flow_inkorg_side_correction_add($line);

        return;
    }
    if (!$legacy || $skip) {
        return;
    }
    @file_put_contents(flow_inkorg_dir() . '/corrections.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
}

require_once __DIR__ . '/inkorg/relabel.php'; // uppdelning
require_once __DIR__ . '/inkorg/quote_manual.php'; // uppdelning
require_once __DIR__ . '/inkorg/hook.php'; // uppdelning
require_once __DIR__ . '/inkorg/action.php'; // uppdelning
require_once __DIR__ . '/inkorg/status_trad.php'; // uppdelning
require_once __DIR__ . '/inkorg/trad.php'; // uppdelning

function flow_inkorg_thread_write(string $tid, callable $fn): array
{
    $fn = static function (array $t) use ($fn): array {
        $next = $fn($t);

        return flow_inkorg_thread_drop_park_if_closed(is_array($next) ? $next : $t);
    };
    if (function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($tid)) {
        $saved = flow_hs_import_thread_write($tid, $fn);
        flow_inkorg_list_refresh_thread($tid);
        unset($GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid]);

        return $saved;
    }
    $store = flow_inkorg_sql_store_live();
    if (!$store instanceof FlowPdoInkorgStore) {
        if (!flow_inkorg_sql_absent_ok()) {
            flow_inkorg_sql_fail();
        }
        $cur = flow_inkorg_threads_meta()[$tid] ?? ['status' => 'open', 'tags' => []];
        if (!is_array($cur)) {
            $cur = ['status' => 'open', 'tags' => []];
        }
        $next = $fn($cur);
        if (!is_array($next)) {
            $next = $cur;
        }
        $file = defined('FLOW_INKORG_THREADS_FILE') ? FLOW_INKORG_THREADS_FILE : 'threads.json';
        flow_inkorg_locked($file, static function (?array $d) use ($tid, $next): array {
            $d = is_array($d) ? $d : ['threads' => []];
            if (!isset($d['threads']) || !is_array($d['threads'])) {
                $d['threads'] = [];
            }
            $d['threads'][$tid] = $next;

            return [$next, $d];
        });
        unset($GLOBALS['_FLOW_INKORG_META'], $GLOBALS['_FLOW_INKORG_META_FP'], $GLOBALS['_FLOW_INKORG_THREADS'], $GLOBALS['_FLOW_INKORG_THREADS_FP'], $GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid]);

        return $next;
    }
    $saved = $store->updateThread($tid, $fn);
    // updateThread byggde redan om listraden efter commit; en andra ombyggnad ger samma rad (N+1 i offertkön, #quote_drain).
    if (!$store->listTouchedByUpdate()) {
        flow_inkorg_list_refresh_thread($tid);
    }
    unset($GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid]);

    return $saved;
}

require_once __DIR__ . '/inkorg/trad_kopplad.php'; // uppdelning
require_once __DIR__ . '/inkorg/trad_lista.php'; // uppdelning

/** @param array<string, mixed> $facts */
function flow_inkorg_hs_open_cap_store(string $path, array $facts): void
{
    if (flow_inkorg_side_sql()) {
        try {
            flow_inkorg_side_hs_save($facts);
        } catch (Throwable) {
        }
        return;
    }
    if (flow_inkorg_hs_cap_skip_json()) {
        try {
            flow_inkorg_side_hs_save($facts, true);
        } catch (Throwable) {
        }
        return;
    }
    $json = json_encode(['facts' => $facts], JSON_UNESCAPED_UNICODE);
    if (is_string($json)) {
        @file_put_contents($path, $json, LOCK_EX);
    }
}

require_once __DIR__ . '/inkorg/vyer_status.php'; // uppdelning
require_once __DIR__ . '/inkorg/quote_vy.php'; // uppdelning

function flow_inkorg_delete_test_body(array $input): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($input) : true;
    $only = trim((string) ($input['thread_id'] ?? $input['thread'] ?? ''));
    if ($only !== '' && !str_starts_with($only, 'autotest-')) {
        return ['ok' => false, 'dry' => $dry ? 1 : 0, 'error' => 'bara autotest-ärenden', 'threads' => [], 'deleted' => 0];
    }
    $ids = [];
    foreach (flow_inkorg_messages() as $m) {
        if (!is_array($m)) {
            continue;
        }
        $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
        if (str_starts_with($tid, 'autotest-')) {
            $ids[$tid] = true;
        }
    }
    foreach (array_keys(flow_inkorg_threads_meta()) as $tid) {
        $tid = (string) $tid;
        if (str_starts_with($tid, 'autotest-')) {
            $ids[$tid] = true;
        }
    }
    if ($only !== '') {
        $ids = isset($ids[$only]) ? [$only => true] : [];
    }
    $threads = array_keys($ids);
    sort($threads);
    if ($dry) {
        return ['ok' => true, 'dry' => 1, 'threads' => $threads, 'deleted' => 0];
    }
    $deleted = flow_inkorg_locked('messages', function (?array $d) use ($ids) {
        $d = $d ?? ['messages' => []];
        $before = count((array) ($d['messages'] ?? []));
        $d['messages'] = array_values(array_filter((array) ($d['messages'] ?? []), static function ($m) use ($ids): bool {
            if (!is_array($m)) {
                return false;
            }
            $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
            return !isset($ids[$tid]);
        }));
        return [$before - count($d['messages']), $d];
    });
    // Uttrycklig radering av testärenden: tillåten via trådspärren.
    $GLOBALS['_FLOW_THREAD_DELETE_LOCK'] = 1;
    try {
        flow_inkorg_locked('threads', function (?array $d) use ($ids) {
            $d = $d ?? ['threads' => []];
            foreach (array_keys($ids) as $tid) {
                unset($d['threads'][$tid]);
            }
            return [true, $d];
        });
    } finally {
        unset($GLOBALS['_FLOW_THREAD_DELETE_LOCK']);
    }
    return ['ok' => true, 'dry' => 0, 'threads' => $threads, 'deleted' => (int) $deleted];
}

require_once __DIR__ . '/inkorg/quote_preview.php'; // uppdelning

function flow_inkorg_quote_preview_save(string $tid, string $html): void
{
    $text = trim(html_entity_decode(strip_tags(str_replace(['</div>', '</p>', '<br>', '<br/>', '<br />'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
    $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    $text = mb_substr($text, 0, 4000);
    if (flow_inkorg_side_sql()) {
        flow_inkorg_side_quote_save($tid, $text);
        return;
    }
    $path = flow_inkorg_quote_preview_path();
    $d = [];
    if (is_file($path)) {
        $prev = json_decode((string) file_get_contents($path), true);
        $d = is_array($prev) ? $prev : [];
    }
    file_put_contents($path, json_encode(flow_inkorg_quote_preview_doc_put($d, $tid, $text), JSON_UNESCAPED_UNICODE));
}

require_once __DIR__ . '/inkorg/vyer_taggar.php'; // uppdelning
require_once __DIR__ . '/inkorg/svar.php'; // färdiga svar
require_once __DIR__ . '/inkorg/paminnelse.php'; // påminn mig om inget svar
require_once __DIR__ . '/inkorg/tilldela_utkast.php'; // uppdelning
require_once __DIR__ . '/inkorg/kontaktperson.php'; // KOM-173
require_once __DIR__ . '/inkorg/sok_markering.php'; // uppdelning
require_once __DIR__ . '/inkorg/installningar_inlarning.php'; // uppdelning
require_once __DIR__ . '/inkorg/inlarning_ko.php'; // uppdelning
require_once __DIR__ . '/inkorg/dubbletter_avsandare.php'; // uppdelning
require_once __DIR__ . '/inkorg/mottagare_sok.php'; // uppdelning
require_once __DIR__ . '/inkorg/nytt_arende.php'; // uppdelning
require_once __DIR__ . '/inkorg/nytt_arende_vy.php'; // uppdelning
require_once __DIR__ . '/inkorg/skicka.php'; // uppdelning
require_once __DIR__ . '/inkorg/sla_ihop.php'; // slå ihop ärenden för hand
require_once __DIR__ . '/inkorg/vidarebefordra.php'; // vidarebefordra ett mejl
require_once __DIR__ . '/inkorg_case.php';
require_once __DIR__ . '/inkorg/stang_quote.php'; // uppdelning
