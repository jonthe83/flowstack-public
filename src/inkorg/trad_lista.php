<?php

declare(strict_types=1);

/**
 * Tråd-listan, parkering, stängningsstämplar och Help Scout-markörer.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Datum i listan: raderingsdatum, annars stängningsdatum, annars senaste mejlet.
 * Importtid används inte.
 */
function flow_inkorg_thread_list_at(array $meta, string $mailAt): string
{
    $deleted = trim((string) ($meta['deleted_at'] ?? ''));
    if ($deleted !== '') {
        return $deleted;
    }
    foreach (['closed_at', 'closedAt', 'hs_closed_at'] as $key) {
        $closed = trim((string) ($meta[$key] ?? ''));
        if ($closed !== '') {
            return $closed;
        }
    }

    return $mailAt;
}

/** Ett ärende av mejl (äldst först) och trådmeta, utan SQL-overrid. */
function flow_inkorg_thread_row_stored(string $tid, array $msgs, array $meta): array
{
    $last = $msgs === [] ? [] : (array) $msgs[array_key_last($msgs)];
    $first = $msgs === [] ? [] : (array) $msgs[array_key_first($msgs)];
    $brand = flow_inkorg_brand($msgs);
    $storedBrand = (string) ($meta['brand'] ?? '');
    if (in_array($storedBrand, flow_company_scan_ids(), true)) {
        $brand = $storedBrand;
    }

    $row = [
        'id' => $tid, 'messages' => $msgs, 'last' => $last, 'first' => $first,
        'labels' => flow_inkorg_labels_with_type((array) ($last['labels'] ?? []), $msgs),
        'needs_review' => (bool) array_filter($msgs, fn($m) => !empty($m['labels']['needs_review'])),
        'status' => (string) ($meta['status'] ?? 'open'), 'tags' => (array) ($meta['tags'] ?? []),
        'test_lead' => !empty($meta['test_lead']),
        'manual_tags' => array_values(array_map('strval', (array) ($meta['manual_tags'] ?? []))),
        'assignee' => (string) ($meta['assignee'] ?? ''), 'drafts' => array_values((array) ($meta['drafts'] ?? [])),
        'custom_subject' => (string) ($meta['custom_subject'] ?? ''),
        'contact_switch' => is_array($meta['contact_switch'] ?? null) ? $meta['contact_switch'] : [],
        'updated_at' => flow_inkorg_thread_list_at($meta, (string) ($last['received_at'] ?? '')),
        'deleted_at' => (string) ($meta['deleted_at'] ?? ''),
        'source' => (string) ($last['source'] ?? ''),
        'brand' => $brand,
        'company' => flow_company_thread_shown($meta, flow_inkorg_thread_company([
            'id' => $tid,
            'brand' => $brand,
            'messages' => $msgs,
            'assignee' => (string) ($meta['assignee'] ?? ''),
            'drafts' => array_values((array) ($meta['drafts'] ?? [])),
        ])),
        'read' => (array) ($meta['read'] ?? []),
        'deleted' => (string) ($meta['deleted_at'] ?? '') !== '',
        'same_customer' => array_values(array_map('strval', (array) ($meta['same_customer'] ?? []))),
        'duplicate_of' => (string) ($meta['duplicate_of'] ?? ''),
        'lead_customer' => flow_inkorg_linked_lead_customer((array) ($meta['lead_customer'] ?? []), (string) ($meta['contact_id'] ?? '')),
        'customer_email' => flow_inkorg_linked_customer_text((string) ($meta['customer_email'] ?? ''), (string) ($meta['contact_id'] ?? '')),
        'customer_name' => flow_inkorg_linked_customer_text((string) ($meta['customer_name'] ?? ''), (string) ($meta['contact_id'] ?? '')),
        'customer_source' => (string) ($meta['customer_source'] ?? ''),
        'case_class' => (array) ($meta['case_class'] ?? []),
        'panel_choice' => (string) ($meta['panel_choice'] ?? ''),
        'contact_id' => (string) ($meta['contact_id'] ?? ''),
        'import_source' => (string) ($meta['import_source'] ?? ''),
        'park_until' => (string) ($meta['park_until'] ?? $meta['waiting_until'] ?? ''),
        'quote_sent' => flow_inkorg_quote_sent_public((array) ($meta['quote_sent'] ?? [])),
        'auto_quote_manual' => is_array($meta['auto_quote_manual'] ?? null) ? $meta['auto_quote_manual'] : [],
        'missed_resend_at' => (string) ($meta['missed_resend_at'] ?? ''),
        'resend_job' => (string) ($meta['resend_job'] ?? ''),
        'branch_hs_kim' => !empty($meta['branch_hs_kim']),
        'backfilled' => !empty($meta['backfilled']) ? 1 : (int) ($meta['backfilled'] ?? 0),
    ] + flow_inkorg_closed_fields($meta);
    foreach (['customer', 'primaryCustomer', 'hs_customer'] as $hsKey) {
        if (is_array($meta[$hsKey] ?? null) && $meta[$hsKey] !== []) {
            $row[$hsKey] = $meta[$hsKey];
        }
    }

    return $row;
}

function flow_inkorg_thread_row(string $tid, array $msgs, array $meta): array
{
    return function_exists('flow_inkorg_thread_apply_override')
        ? flow_inkorg_thread_apply_override(flow_inkorg_thread_row_stored($tid, $msgs, $meta))
        : flow_inkorg_thread_row_stored($tid, $msgs, $meta);
}

/** Ärenden: senaste mejlet bär typ/prio; granska om något mejl i ärendet behöver granskas. */
function flow_inkorg_threads(): array
{
    $GLOBALS['_FLOW_INKORG_THREADS_CALLS'] = (int) ($GLOBALS['_FLOW_INKORG_THREADS_CALLS'] ?? 0) + 1;
    $fp = flow_inkorg_messages_fp() . '|' . flow_inkorg_threads_fp();
    if (isset($GLOBALS['_FLOW_INKORG_THREADS']) && is_array($GLOBALS['_FLOW_INKORG_THREADS']) && ($GLOBALS['_FLOW_INKORG_THREADS_FP'] ?? '') === $fp) {
        return $GLOBALS['_FLOW_INKORG_THREADS'];
    }
    $buildT0 = microtime(true);
    if (isset($GLOBALS['FLOW_THREADS_BUILD_WATCH']) && is_callable($GLOBALS['FLOW_THREADS_BUILD_WATCH'])) {
        ($GLOBALS['FLOW_THREADS_BUILD_WATCH'])();
    }
    if (function_exists('flow_inkorg_thread_overrides')) {
        flow_inkorg_thread_overrides();
    }
    $meta = flow_inkorg_threads_meta();
    $by = [];
    foreach (array_reverse(flow_inkorg_messages()) as $m) {
        $tid = (string) ($m['thread_id'] ?? $m['id']);
        $by[$tid][] = $m;
    }
    $out = [];
    foreach ($by as $tid => $msgs) {
        $out[] = flow_inkorg_thread_row((string) $tid, $msgs, (array) ($meta[$tid] ?? []));
    }
    usort($out, fn($a, $b) => strcmp($b['updated_at'], $a['updated_at']));
    $GLOBALS['_FLOW_INKORG_THREADS'] = $out;
    $GLOBALS['_FLOW_INKORG_THREADS_FP'] = $fp;
    // Mätning: ombyggen av hela trådlistan (spans=threads_build:ms/n). Varje skrivning tömmer minnet.
    $GLOBALS['_FLOW_INKORG_THREADS_BUILDS'] = (int) ($GLOBALS['_FLOW_INKORG_THREADS_BUILDS'] ?? 0) + 1;
    if (function_exists('flow_timing_count')) {
        flow_timing_add('threads_build', microtime(true) - $buildT0);
        flow_timing_count('threads_build');
    }

    return $out;
}

/**
 * Ett ärende på id. Varm lista används om den redan är byggd.
 * Annars ett direkt uppslag. JSON-läge utan SQL läser listan som förut.
 */
function flow_inkorg_thread_one(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '') {
        return null;
    }
    if (isset($GLOBALS['_FLOW_INKORG_THREADS']) && is_array($GLOBALS['_FLOW_INKORG_THREADS'])
        && function_exists('flow_inkorg_messages_fp') && function_exists('flow_inkorg_threads_fp')
        && (string) ($GLOBALS['_FLOW_INKORG_THREADS_FP'] ?? '') === flow_inkorg_messages_fp() . '|' . flow_inkorg_threads_fp()) {
        foreach ($GLOBALS['_FLOW_INKORG_THREADS'] as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $tid) {
                return $row;
            }
        }

        return null;
    }
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($store instanceof FlowPdoInkorgStore) {
        $row = $store->openThread($tid);

        return is_array($row) && (string) ($row['id'] ?? '') === $tid ? $row : null;
    }
    foreach (flow_inkorg_threads() as $t) {
        if (is_array($t) && (string) ($t['id'] ?? '') === $tid) {
            return $t;
        }
    }

    return null;
}

/** Datumet ett parkerat ärende ska tillbaka. Tomt = ligger kvar i Parkerat. */
function flow_inkorg_park_until(array $t): string
{
    foreach (['park_until', 'waiting_until'] as $key) {
        $value = trim((string) ($t[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

/** Icke-tomt stängningsmärke på själva raden. meta läses bara när den följer med. */
function flow_inkorg_closed_stamp(array $bag): string
{
    foreach (['closed_at', 'closedAt', 'hs_closed_at'] as $key) {
        $value = trim((string) ($bag[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

/** @return array{closed_at?: string} */
function flow_inkorg_closed_fields(array $bag): array
{
    $stamp = flow_inkorg_closed_stamp($bag);
    if ($stamp === '' && is_array($bag['meta'] ?? null)) {
        $stamp = flow_inkorg_closed_stamp($bag['meta']);
    }

    return $stamp === '' ? [] : ['closed_at' => $stamp];
}

/**
 * Stängt för parkering: lagrad status, stängningsmärke eller beräknad status.
 * Väntar på kund är inte stängd här. Den visas som Stängd men är en väntestatus.
 */
function flow_inkorg_case_is_closed(array $t): bool
{
    $stored = mb_strtolower(trim((string) ($t['status'] ?? '')));
    if (in_array($stored, ['closed', 'spam', 'stängd', 'stangd'], true)) {
        return true;
    }
    if (flow_inkorg_hs_closed_marker($t)) {
        return true;
    }

    return flow_inkorg_thread_status($t) === 'closed';
}

/** Parkerad räknas som aktiv först dagen efter datumet (Europe/Stockholm). */
function flow_inkorg_park_date_passed(array $t, ?int $now = null): bool
{
    $until = flow_inkorg_park_until($t);
    if ($until === '') {
        return false;
    }
    $ts = strtotime($until);
    if ($ts === false) {
        return false;
    }
    $zone = new DateTimeZone('Europe/Stockholm');
    $due = (new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format('Y-m-d');
    $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($zone)->format('Y-m-d');

    return $today > $due;
}

function flow_inkorg_park_box(array $t): string
{
    $company = (string) ($t['company'] ?? '');
    if ($company === 'branch') {
        $company = 'branch';
    }
    $ids = flow_company_scan_ids();
    if (in_array($company, $ids, true)) {
        return $company;
    }
    $brand = (string) ($t['brand'] ?? '');

    return in_array($brand, $ids, true) ? $brand : '';
}

/**
 * Stängda ärenden som fortfarande har parkering. Bara id och bolag.
 *
 * @return list<array{id: string, box: string}>
 */
function flow_inkorg_park_closed_rows(): array
{
    $byId = [];
    foreach (flow_inkorg_threads() as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        $id = (string) ($thread['id'] ?? '');
        if ($id !== '') {
            $byId[$id] = $thread;
        }
    }
    foreach (flow_inkorg_threads_meta() as $id => $meta) {
        if (!is_array($meta)) {
            continue;
        }
        $id = (string) $id;
        $row = $byId[$id] ?? ['id' => $id];
        foreach (['status', 'park_until', 'waiting_until', 'closed_at', 'closedAt', 'hs_closed_at', 'import_source', 'company', 'brand'] as $key) {
            if (!array_key_exists($key, $meta)) {
                continue;
            }
            $value = $meta[$key];
            if ($value === '' || $value === []) {
                continue;
            }
            $row[$key] = $value;
        }
        $byId[$id] = $row;
    }
    if (function_exists('flow_hs_import_index')) {
        foreach (function_exists('flow_hs_import_index_iter') ? flow_hs_import_index_iter() : flow_hs_import_index()['by_id'] as $id => $indexRow) {
            if (!is_array($indexRow)) {
                continue;
            }
            $id = (string) $id;
            $thread = function_exists('flow_hs_import_row_thread') ? flow_hs_import_row_thread($indexRow) : $indexRow;
            $thread['id'] = $id;
            $status = (string) ($thread['status'] ?? '');
            $readConv = in_array($status, ['waiting_customer', 'waiting_supplier'], true)
                || flow_inkorg_park_until($thread) !== ''
                || (isset($byId[$id]) && flow_inkorg_park_until($byId[$id]) !== '');
            if ($readConv && function_exists('flow_hs_import_read_conv')) {
                $conv = flow_hs_import_read_conv($id);
                if (is_array($conv)) {
                    $meta = is_array($conv['meta'] ?? null) ? $conv['meta'] : [];
                    $metaStatus = trim((string) ($meta['status'] ?? ''));
                    if ($metaStatus !== '') {
                        $thread['status'] = $metaStatus;
                    }
                    $stamp = flow_inkorg_closed_stamp($meta);
                    if ($stamp === '') {
                        $stamp = flow_inkorg_closed_stamp($conv);
                    }
                    if ($stamp !== '') {
                        $thread['closed_at'] = $stamp;
                    }
                    $park = trim((string) ($meta['park_until'] ?? $meta['waiting_until'] ?? ''));
                    if ($park !== '') {
                        $thread['park_until'] = $park;
                    }
                    $company = (string) ($conv['company'] ?? '');
                    if ($company !== '' && flow_inkorg_park_box($thread) === '') {
                        $thread['company'] = $company;
                    }
                    $thread['import_source'] = 'helpscout_import';
                }
            }
            if (isset($byId[$id])) {
                foreach (['status', 'park_until', 'waiting_until', 'closed_at', 'import_source', 'company', 'brand'] as $key) {
                    if ((string) ($thread[$key] ?? '') !== '') {
                        $byId[$id][$key] = $thread[$key];
                    }
                }
            } else {
                $byId[$id] = $thread;
            }
        }
    }
    $out = [];
    foreach ($byId as $id => $thread) {
        if (!is_array($thread) || flow_inkorg_park_until($thread) === '' || !flow_inkorg_case_is_closed($thread)) {
            continue;
        }
        $box = flow_inkorg_park_box($thread);
        if ($box === '') {
            continue;
        }
        $out[] = ['id' => (string) $id, 'box' => $box];
    }
    usort($out, static function (array $a, array $b): int {
        if ($a['box'] !== $b['box']) {
            return $a['box'] <=> $b['box'];
        }

        return $a['id'] <=> $b['id'];
    });

    return $out;
}

/**
 * inkorg.park_cleanup. dry=1 är standard och listar antal och tråd-id per bolag.
 * dry=0 kräver confirm=CONFIRM och tar bort parkeringen på stängda ärenden.
 * Ingenting skickas.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_park_cleanup(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry')
        ? flow_auto_send_quote_is_dry($in)
        : (!array_key_exists('dry', $in) || !in_array($in['dry'], [0, '0', false], true));
    $boxes = [];
    foreach (flow_company_scan_ids() as $boxId) {
        $boxes[$boxId] = ['count' => 0, 'threads' => []];
    }
    foreach (flow_inkorg_park_closed_rows() as $row) {
        $box = (string) $row['box'];
        if (!isset($boxes[$box])) {
            continue;
        }
        $boxes[$box]['threads'][] = (string) $row['id'];
        $boxes[$box]['count']++;
    }
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'dry' => 0, 'error' => 'confirm', 'sent' => 0, 'boxes' => $boxes];
    }
    if (!$dry) {
        foreach ($boxes as $box) {
            foreach ($box['threads'] as $id) {
                flow_inkorg_thread_write((string) $id, static function (array $t): array {
                    unset($t['park_until'], $t['waiting_until']);

                    return $t;
                });
            }
        }
    }

    return ['ok' => true, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'boxes' => $boxes];
}

/** Etiketter som styr produktvyer. Information bär dem inte in i de vyerna. */
function flow_inkorg_product_view_tags(): array
{
    return ['sol', 'batteri', 'elbilsladdare', 'servicejobb'];
}

/** @return list<string> */
function flow_inkorg_effective_tags(array $t): array
{
    $tags = array_values(array_map('strval', (array) ($t['tags'] ?? [])));
    if ((string) ($t['labels']['type'] ?? '') !== 'Information') {
        return $tags;
    }

    return array_values(array_filter($tags, static fn(string $tag): bool => !in_array($tag, flow_inkorg_product_view_tags(), true)));
}

function flow_inkorg_filter_has_kind(array $f): bool
{
    if ((string) ($f['type'] ?? '') !== '' || (array) ($f['types'] ?? []) !== [] || (string) ($f['tag'] ?? '') !== '') {
        return true;
    }
    foreach ((array) ($f['tags_any'] ?? []) as $tag) {
        if ((string) $tag !== '' && (string) $tag !== 'ingen') {
            return true;
        }
    }
    if (!array_key_exists('show', $f)) {
        return false;
    }
    foreach ((array) $f['show'] as $item) {
        if (is_array($item) && (string) ($item[0] ?? '') !== '' && (string) ($item[1] ?? '') !== '') {
            return true;
        }
    }

    return false;
}

/** Parkerat: bara väntestatus, inget typ- eller produktkrav. */
function flow_inkorg_filter_is_park_view(array $f): bool
{
    if (!empty($f['historik']) || !empty($f['deleted']) || array_key_exists('show', $f) || flow_inkorg_filter_has_kind($f)) {
        return false;
    }
    $want = array_values(array_map('strval', (array) ($f['status'] ?? [])));
    if ($want === []) {
        return false;
    }
    foreach ($want as $status) {
        if (!in_array($status, ['waiting_customer', 'waiting_supplier'], true)) {
            return false;
        }
    }

    return true;
}

function flow_inkorg_is_hs_import(array $t): bool
{
    $src = (string) ($t['import_source'] ?? '');
    if ($src === '' && (string) ($t['source'] ?? '') === 'helpscout_import') {
        $src = 'helpscout_import';
    }
    if ($src === 'helpscout_import') {
        return true;
    }
    $id = (string) ($t['id'] ?? '');

    return $id !== '' && function_exists('flow_hs_import_is_stored') && flow_hs_import_is_stored($id);
}

/** Icke-tomt stängningsmärke. Saknas det är statusen inte belagd som stängd. */
function flow_inkorg_hs_closed_marker(array $t): bool
{
    $bags = [$t];
    if (is_array($t['meta'] ?? null)) {
        $bags[] = $t['meta'];
    }
    foreach ($bags as $bag) {
        foreach (['closed_at', 'closedAt', 'hs_closed_at'] as $key) {
            if (trim((string) ($bag[$key] ?? '')) !== '') {
                return true;
            }
        }
    }

    return false;
}

/**
 * Importerad tråd utan säker status. Explicit stängd, parkerad eller manuellt satt räknas.
 * Öppen, tom eller okänd status utan stängningsmärke är osäker.
 */
function flow_inkorg_hs_status_uncertain(array $t): bool
{
    if (!flow_inkorg_is_hs_import($t) || !empty($t['deleted'])) {
        return false;
    }
    if (flow_inkorg_hs_closed_marker($t)) {
        return false;
    }
    $status = mb_strtolower(trim((string) ($t['status'] ?? '')));
    // Help Scout «active» lagras ibland rått. Den är inte en belagd Öppen.
    if (in_array($status, ['closed', 'spam', 'stängd', 'stangd'], true)) {
        return false;
    }
    if (in_array($status, ['waiting_customer', 'waiting_supplier'], true)) {
        return false;
    }
    $source = (string) ($t['status_source'] ?? '');
    if ($source === 'manual' || $source === 'helpscout') {
        return false;
    }

    return true;
}

/**
 * Bara de fält open_cap-slingan, status_uncertain, closed_marker och is_hs_import läser, med samma värden som
 * flow_hs_import_row_thread ger men utan override-uppslag (4 SQL-frågor per rad). Override ändrar bara labels,
 * assignee, offer_override och case_class, aldrig status eller stängning.
 */
function flow_inkorg_hs_cap_thread(array $row): array
{
    return [
        'id' => (string) ($row['id'] ?? ''),
        'deleted' => !empty($row['deleted']),
        'company' => (string) ($row['company'] ?? ''),
        'status' => (string) ($row['status'] ?? 'open'),
        'import_source' => (string) ($row['import_source'] ?? (defined('FLOW_HS_IMPORT_SOURCE') ? FLOW_HS_IMPORT_SOURCE : 'helpscout_import')),
        'source' => 'helpscout_import',
    ] + (function_exists('flow_inkorg_closed_fields') ? flow_inkorg_closed_fields($row) : []);
}

/** Senaste mejlets tid i konversationen. Importens updated_at används inte. */
function flow_inkorg_hs_conv_facts(string $tid, ?array $conv = null): array
{
    if (!function_exists('flow_hs_import_read_conv')) {
        return ['mail' => 0, 'closed' => false];
    }
    $conv ??= flow_hs_import_read_conv($tid);
    if (!is_array($conv)) {
        return ['mail' => 0, 'closed' => false];
    }
    $mail = 0;
    foreach ((array) ($conv['messages'] ?? []) as $message) {
        if (!is_array($message)) {
            continue;
        }
        $ts = strtotime((string) ($message['received_at'] ?? ''));
        if ($ts !== false && $ts > $mail) {
            $mail = $ts;
        }
    }

    return ['mail' => $mail, 'closed' => flow_inkorg_hs_closed_marker($conv)];
}

/**
 * Högst 20 osäkra importer per bolag räknas som öppna.
 * Ordningen är senaste mejldatum i tråden, aldrig importdatum.
 * Mejldatum cachas per ärende. Indexets storlek ändras under importen och får inte
 * tvinga en omläsning av alla konversationer, för då hinner sidan inte bli klar
 * och taket tillämpas aldrig. Osäkra utan känt mejldatum räknas inte som öppna.
 *
 * @return array{open: array<string, true>, closed: array<string, true>}
 */
function flow_inkorg_hs_open_cap(): array
{
    $GLOBALS['_FLOW_INKORG_HS_OPEN_CAP_CALLS'] = (int) ($GLOBALS['_FLOW_INKORG_HS_OPEN_CAP_CALLS'] ?? 0) + 1;
    if (!empty($GLOBALS['_FLOW_INKORG_SETTINGS_COUNTS']) || !empty($GLOBALS['_FLOW_INKORG_SKIP_IMPORT'])) {
        return ['open' => [], 'closed' => []];
    }
    static $mem = null;
    $indexPath = function_exists('flow_hs_import_root') ? flow_hs_import_root() . '/index.jsonl' : '';
    $stamp = ($indexPath !== '' && is_file($indexPath)) ? ((string) filemtime($indexPath) . ':' . (string) filesize($indexPath)) : '0';
    // Minnet gäller en tenant: samma process får aldrig ge tenant A:s mängder till tenant B.
    $stamp .= '#' . (function_exists('flow_tenant_param') ? flow_tenant_param() : 0);
    if (is_array($mem) && (string) ($mem['stamp'] ?? '') === $stamp) {
        return ['open' => (array) $mem['open'], 'closed' => (array) $mem['closed']];
    }
    $t0 = microtime(true);
    $cachePath = flow_inkorg_dir() . '/hs-uncertain-open.json';
    $facts = flow_inkorg_hs_cap_facts_load($cachePath);
    $open = [];
    $closed = [];
    $groups = [];
    $reads = 0;
    $dirty = false;
    $workRows = function_exists('flow_hs_import_work_rows') ? flow_hs_import_work_rows(false, '') : [];
    if ($workRows === [] && !function_exists('flow_hs_import_work_rows') && function_exists('flow_hs_import_index')) {
        foreach (flow_hs_import_index()['by_id'] as $id => $row) {
            if (is_array($row)) {
                $row['id'] = (string) ($row['id'] ?? $id);
                $workRows[] = $row;
            }
        }
    }
    // Förhämtning: conv för alla rader som saknar fakta i några IN-frågor (inte en SELECT per rad). Missar läses per id nedan.
    $prefetch = [];
    if ($workRows !== [] && function_exists('flow_hs_import_store_pdo')) {
        $need = [];
        foreach ($workRows as $row) {
            if (!is_array($row) || count($need) >= 2000) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            $thread = function_exists('flow_hs_import_row_thread') ? flow_inkorg_hs_cap_thread($row) : ['id' => $id, 'import_source' => 'helpscout_import', 'status' => (string) ($row['status'] ?? '')];
            if (!flow_inkorg_hs_status_uncertain($thread) || flow_inkorg_hs_closed_marker($row)) {
                continue;
            }
            $status = mb_strtolower(trim((string) ($row['status'] ?? $thread['status'] ?? '')));
            $known = is_array($facts[$id] ?? null) ? $facts[$id] : null;
            if (!(is_array($known) && (string) ($known['status'] ?? '') === $status && array_key_exists('mail', $known))) {
                $need[] = $id;
            }
        }
        $pdo = $need === [] ? null : flow_hs_import_store_pdo(false);
        if ($pdo instanceof PDO) {
            try {
                require_once __DIR__ . '/ConvFactsRepository.php';
                $prefetch = ConvFactsRepository::factsByIds($pdo, $need, static fn (array $conv): array => flow_inkorg_hs_conv_facts('', $conv));
            } catch (Throwable) {
                $prefetch = [];
            }
        }
    }
    if ($workRows !== []) {
        foreach ($workRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            $thread = function_exists('flow_hs_import_row_thread') ? flow_inkorg_hs_cap_thread($row) : ['id' => $id, 'import_source' => 'helpscout_import', 'status' => (string) ($row['status'] ?? '')];
            if (!flow_inkorg_hs_status_uncertain($thread)) {
                continue;
            }
            $status = mb_strtolower(trim((string) ($row['status'] ?? $thread['status'] ?? '')));
            if (flow_inkorg_hs_closed_marker($row)) {
                $closed[$id] = true;
                continue;
            }
            $known = is_array($facts[$id] ?? null) ? $facts[$id] : null;
            $same = is_array($known) && (string) ($known['status'] ?? '') === $status && array_key_exists('mail', $known);
            if ($same) {
                $mail = (int) $known['mail'];
                $isClosed = !empty($known['closed']);
            } elseif ($reads >= 2000) {
                continue;
            } else {
                $read = $prefetch[$id] ?? flow_inkorg_hs_conv_facts($id);
                $reads++;
                $mail = (int) $read['mail'];
                $isClosed = !empty($read['closed']);
                $facts[$id] = ['mail' => $mail, 'closed' => $isClosed ? 1 : 0, 'status' => $status];
                $dirty = true;
                if ($reads % 100 === 0) {
                    flow_inkorg_hs_open_cap_store($cachePath, $facts);
                    $dirty = false;
                }
            }
            if ($isClosed) {
                $closed[$id] = true;
                continue;
            }
            $company = (string) ($row['company'] ?? $thread['company'] ?? '');
            if ($company === 'branch') {
                $company = 'branch';
            }
            $groups[$company][] = ['id' => $id, 'mail' => $mail];
        }
    }
    if ($dirty) {
        flow_inkorg_hs_open_cap_store($cachePath, $facts);
    }
    foreach ($groups as $rows) {
        usort($rows, static function (array $a, array $b): int {
            if ($a['mail'] !== $b['mail']) {
                return $b['mail'] <=> $a['mail'];
            }

            return strcmp($b['id'], $a['id']);
        });
        foreach (array_slice($rows, 0, 20) as $row) {
            $open[$row['id']] = true;
        }
    }
    $mem = ['stamp' => $stamp, 'open' => $open, 'closed' => $closed];
    if (microtime(true) - $t0 > 0.5) {
        // Diagnostik för långsam-request-raden: anroparens funktionsnamn och antal rader, ingen söktext.
        $caller = (string) (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[1]['function'] ?? '');
        $GLOBALS['_FLOW_OPEN_CAP_SLOW'] = preg_replace('/[^a-z0-9_]/i', '', $caller) . ':' . count($workRows) . ':' . (int) round((microtime(true) - $t0) * 1000) . 'ms';
    }

    return ['open' => $open, 'closed' => $closed];
}

/**
 * LEGACY_JSON_WRITES av, eller typen verifierad i SQL: ingen json-fil.
 * data/inkorg/hs-uncertain-open.json är cachen när flaggan är på och inkorgen
 * inte ligger i SQL.
 */
function flow_inkorg_hs_cap_skip_json(): bool
{
    if (function_exists('flow_legacy_json_skip') && flow_legacy_json_skip('hs_uncertain_open')) {
        return true;
    }

    return function_exists('flow_legacy_json_writes') && !flow_legacy_json_writes();
}

/** @return array<string, mixed> */
function flow_inkorg_hs_cap_facts_load(string $cachePath): array
{
    if (flow_inkorg_side_sql()) {
        try {
            $saved = flow_inkorg_side_peek('hs-uncertain-open');

            return is_array($saved['facts'] ?? null) ? $saved['facts'] : [];
        } catch (Throwable) {
            return [];
        }
    }
    if (flow_inkorg_hs_cap_skip_json()) {
        try {
            $saved = flow_inkorg_side_hs_read(true);

            return is_array($saved['facts'] ?? null) ? $saved['facts'] : [];
        } catch (Throwable) {
            return [];
        }
    }
    if (!is_file($cachePath)) {
        return [];
    }
    $saved = json_decode((string) file_get_contents($cachePath), true);
    if (is_array($saved) && is_array($saved['facts'] ?? null)) {
        return $saved['facts'];
    }

    return [];
}
