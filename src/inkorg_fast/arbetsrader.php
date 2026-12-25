<?php

declare(strict_types=1);

/**
 * Arbetsrader, bolagsrader och importernas cache.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Arbetsraderna listan visar. Help Scout-bolag får även kopiorna från importarkivet,
 * samma filter som vykorten. Ett levande bolag läser inte arkivet.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_fast_working_light(string $box): array
{
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    $sql = $store instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql();
    if (!$sql) {
        if (function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql()) {
            flow_inkorg_trace_event('working_light.sql_store_null_light');
        }

        return flow_inkorg_fast_with_imports(flow_inkorg_fast_company_rows(flow_inkorg_fast_light(), $box), $box);
    }
    flow_inkorg_sql_list_sync($store, '');
    $rows = $store->listWorking($box);
    flow_inkorg_trace_source('sql_working_light');
    if ($rows === [] && $store->listStamp() === '') {
        flow_inkorg_trace_event('working_light.empty_no_stamp_light');
        $rows = flow_inkorg_fast_company_rows(flow_inkorg_fast_light(), $box);
    }

    return flow_inkorg_fast_with_imports(flow_inkorg_fast_normalize_company($rows, $box), $box);
}

/** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
function flow_inkorg_fast_company_rows(array $rows, string $box): array
{
    if ($box === '') {
        return $rows;
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $company = (string) ($row['company'] ?? '');
        if ($company === 'branch') {
            $company = 'branch';
        }
        if ($company === $box) {
            $out[] = $row;
        }
    }

    return $out;
}

/** @param list<array<string, mixed>> $rows @return list<array<string, mixed>> */
function flow_inkorg_fast_normalize_company(array $rows, string $box): array
{
    if ($box !== 'branch') {
        return $rows;
    }
    foreach ($rows as $i => $row) {
        if (is_array($row) && (string) ($row['company'] ?? '') === 'branch') {
            $rows[$i]['company'] = 'branch';
        }
    }

    return $rows;
}

/** Bara en lagrad status som är exakt open. Saknad status blir inte open. */
function flow_inkorg_fast_import_open(array $row): bool
{
    return array_key_exists('status', $row) && (string) $row['status'] === 'open';
}

/**
 * Samma Filial-regel som flow_branch_hs_decision: bara batteri eller elbilsladdare till Kim.
 * Sol, sol+batteri, support och osäker klassning stannar i Historik.
 * Läser inte konversationen.
 */
function flow_inkorg_fast_import_kim(array $row): bool
{
    if (!empty($row['deleted'])) {
        return false;
    }
    $fold = static function (array $values): array {
        $out = [];
        foreach ($values as $value) {
            $text = mb_strtolower(trim((string) $value));
            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    };
    $tags = $fold((array) ($row['tags'] ?? []));
    $jobs = $fold((array) ($row['jobs'] ?? []));
    $labels = is_array($row['labels'] ?? null) ? $row['labels'] : [];
    $type = trim((string) ($labels['type'] ?? ''));
    $offer = mb_strtolower(trim((string) ($labels['offer'] ?? $row['offer'] ?? '')));
    $target = mb_strtolower(trim((string) ($row['target'] ?? '')));
    $solar = in_array('sol', $tags, true) || in_array('sol', $jobs, true) || $offer === 'sol' || $offer === 'sol+batteri' || str_contains($offer, 'solcell');
    if ($solar || $target === 'historik' || $type === 'Support') {
        return false;
    }
    if (!empty($row['branch_hs_kim']) || $target === 'kim') {
        return true;
    }
    $battery = in_array('batteri', $tags, true) || in_array('batteri', $jobs, true) || $offer === 'batteri';
    $charger = in_array('elbilsladdare', $tags, true) || in_array('laddbox', $jobs, true) || $offer === 'laddbox' || $offer === 'elbilsladdare';

    return $battery || $charger;
}

function flow_inkorg_import_cache_key(string $box): string
{
    $box = preg_replace('/[^a-z]/', '', $box) ?? '';

    return 'import:' . $box;
}

/** Filstämpel utan processens generation. Samma mellan sidträffar. */
function flow_inkorg_import_file_stamp(): string
{
    $path = function_exists('flow_hs_import_root') ? flow_hs_import_root() . '/index.jsonl' : '';

    return ($path !== '' && is_file($path)) ? ((string) filesize($path) . ':' . (string) filemtime($path)) : '0';
}

/** @return array{rows: list<array<string, mixed>>, gen: int}|null */
function flow_inkorg_import_cache_read(string $box, string $fileStamp, int $gen): ?array
{
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return null;
    }
    $data = $store->importCacheGet(flow_inkorg_import_cache_key($box));
    if (!is_array($data) || (string) ($data['stamp'] ?? '') !== $fileStamp || !is_array($data['rows'] ?? null)) {
        return null;
    }
    $storedGen = (int) ($data['gen'] ?? 0);
    if ($gen > 0 && $storedGen !== $gen) {
        return null;
    }
    $rows = [];
    foreach ($data['rows'] as $row) {
        if (is_array($row)) {
            $rows[] = $row;
        }
    }

    return ['rows' => $rows, 'gen' => $storedGen];
}

/** @param list<array<string, mixed>> $rows */
function flow_inkorg_import_cache_write(string $box, string $fileStamp, int $gen, array $rows): void
{
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return;
    }
    $store->importCachePut(flow_inkorg_import_cache_key($box), [
        'stamp' => $fileStamp,
        'gen' => $gen,
        'rows' => $rows,
    ]);
}

function flow_inkorg_import_cached(string $box): bool
{
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return false;
    }
    $data = $store->importCacheGet(flow_inkorg_import_cache_key($box));

    return is_array($data) && is_array($data['rows'] ?? null);
}

/** Sidan och listklicket läser cachen. Indexet läses av tick och ix_part=counts. */
function flow_inkorg_import_may_scan(): bool
{
    if (!empty($GLOBALS['_FLOW_INKORG_ALLOW_REBUILD'])) {
        return true;
    }
    $part = (string) ($GLOBALS['_FLOW_INKORG_PART'] ?? '');
    if ($part === '' && function_exists('flow_inkorg_ix_part')) {
        $part = flow_inkorg_ix_part();
    }

    return $part === 'counts' || $part === 'tick';
}

/**
 * Öppna Kim-kopior för ett Help Scout-bolag. Cachas på indexets stämpel.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_fast_import_threads(string $box): array
{
    static $mem = [];
    $fileStamp = flow_inkorg_import_file_stamp();
    $gen = (int) ($GLOBALS['_FLOW_HS_IMPORT_INDEX_GEN'] ?? 0);
    // Kunden ingår i nyckeln: utan den får två kunder utan index.jsonl samma minnespost.
    $stamp = flow_tenant_param() . '|' . $fileStamp . '|' . $box . '|' . $gen;
    if (isset($mem[$stamp]) && is_array($mem[$stamp])) {
        return $mem[$stamp];
    }
    $cached = flow_inkorg_import_cache_read($box, $fileStamp, $gen);
    if (is_array($cached)) {
        $mem[$stamp] = $cached['rows'];

        return $cached['rows'];
    }
    $out = [];
    if ($box === '' || !flow_inkorg_import_may_scan() || !function_exists('flow_hs_import_index') || !function_exists('flow_hs_import_row_thread')) {
        $GLOBALS['_FLOW_INKORG_IMPORT_SCAN_SKIP'] = (int) ($GLOBALS['_FLOW_INKORG_IMPORT_SCAN_SKIP'] ?? 0) + 1;

        return $out;
    }
    $GLOBALS['_FLOW_INKORG_IMPORT_SCAN'] = (int) ($GLOBALS['_FLOW_INKORG_IMPORT_SCAN'] ?? 0) + 1;
    $scanRows = function_exists('flow_hs_import_work_rows')
        ? flow_hs_import_work_rows(true, $box)
        : array_values(flow_hs_import_index()['by_id']);
    foreach ($scanRows as $row) {
        if (!is_array($row) || !flow_inkorg_fast_import_open($row) || !flow_inkorg_fast_import_kim($row)) {
            continue;
        }
        $company = (string) ($row['company'] ?? '');
        if ($company === 'branch') {
            $company = 'branch';
        }
        if ($company !== $box) {
            continue;
        }
        $thread = flow_hs_import_row_thread($row);
        $thread['status'] = 'open';
        $thread['company'] = $company;
        $face = [
            'subject' => (string) ($row['subject'] ?? ''),
            'from' => (string) ($row['from'] ?? ''),
            'from_name' => (string) ($row['from_name'] ?? ''),
        ];
        $thread['first'] = $face;
        $thread['last'] = $face;
        if ((string) ($thread['list_snippet'] ?? '') === '') {
            $thread['list_snippet'] = (string) ($row['snippet'] ?? '');
        }
        if ((string) ($thread['updated_at'] ?? '') === '') {
            $thread['updated_at'] = (string) ($row['updated_at'] ?? '');
        }
        $out[] = $thread;
    }
    flow_inkorg_import_cache_write($box, $fileStamp, $gen, $out);
    $mem[$stamp] = $out;

    return $out;
}
