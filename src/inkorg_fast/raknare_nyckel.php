<?php

declare(strict_types=1);

/**
 * Räknarcache: lås, nyckel, läge, spår, header och lagring.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** GET_LOCK gäller hela servern: namnet har kunden i sig. Punkten bort, annars blir namnet `flow_lock`. */
function flow_inkorg_list_lock(): string
{
    return str_replace('.', '_', flow_tenant_settings_key('flow_inkorg_list'));
}

/**
 * @param list<array<string, mixed>> $menu
 */
function flow_inkorg_fast_count_key(array $menu, string $box, string $me): string
{
    $bits = [];
    foreach ($menu as $v) {
        if (!is_array($v)) {
            continue;
        }
        $bits[] = (string) ($v['id'] ?? '') . ':' . (string) json_encode($v['filter'] ?? []);
    }

    $scope = function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : 'allas';

    // Lagringsläget ingår. En påse räknad på JSON-vägen får inte ritas när sidan läser SQL.
    $key = md5('count-same|' . FLOW_INKORG_COUNT_VER . '|' . flow_inkorg_count_mode() . '|' . $box . '|' . $me . '|' . $scope . '|' . implode(',', $bits));

    return flow_tenant_settings_key(md5($key . '|' . flow_inkorg_view_count_key_extra()));
}

/** Version på räknarpåsen. Höjs när påsens innehåll eller nyckel ändras. */
if (!defined('FLOW_INKORG_COUNT_VER')) {
    define('FLOW_INKORG_COUNT_VER', 'v3');
}

/** sql eller json. Samma svar som sidans väg (flow_inkorg_use_sql). */
function flow_inkorg_count_mode(): string
{
    return function_exists('flow_inkorg_use_sql') && flow_inkorg_use_sql() ? 'sql' : 'json';
}

/**
 * Spår för proben: vilka räknarnycklar som lästes och varifrån (apcu, sql, miss).
 *
 * @param array<string, mixed> $row
 */
function flow_inkorg_count_trace(array $row): void
{
    $from = preg_replace('/[^a-z0-9_]/i', '', (string) ($row['from'] ?? ''));
    if ($from !== '') {
        flow_inkorg_trace_source('counts_' . $from . (!empty($row['rejected']) ? '_rejected' : ''));
    }
    $GLOBALS['_FLOW_IX_COUNT_LAST'] = $row;
    if (empty($GLOBALS['_FLOW_IXC_TRACE_ON'])) {
        return;
    }
    $cur = $GLOBALS['_FLOW_IXC_TRACE'] ?? [];
    if (!is_array($cur)) {
        $cur = [];
    }
    if (count($cur) < 40) {
        $cur[] = $row;
    }
    $GLOBALS['_FLOW_IXC_TRACE'] = $cur;
}

function flow_inkorg_compute_mark(string $what): void
{
    $cur = $GLOBALS['_FLOW_IX_COMPUTE'] ?? [];
    if (!is_array($cur)) {
        $cur = [];
    }
    if (!in_array($what, $cur, true)) {
        $cur[] = $what;
    }
    $GLOBALS['_FLOW_IX_COMPUTE'] = $cur;
}

function flow_inkorg_compute_header_value(): string
{
    $cur = $GLOBALS['_FLOW_IX_COMPUTE'] ?? [];

    return is_array($cur) && $cur !== [] ? implode(',', $cur) : '0';
}

function flow_inkorg_compute_header(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    if (function_exists('flow_inkorg_diag_ok') && !flow_inkorg_diag_ok()) {
        return;
    }
    header('X-Ix-Compute: ' . flow_inkorg_compute_header_value());
    flow_inkorg_counts_header();
}

function flow_inkorg_counts_header_value(): string
{
    $bag = $GLOBALS['_FLOW_IX_COUNTS_HDR'] ?? null;
    if (!is_array($bag)) {
        return '';
    }
    $branch = (string) ($bag['branch'] ?? '');
    if (!in_array($branch, ['warm', 'cold', 'discard'], true)) {
        $branch = 'cold';
    }
    $from = (string) ($bag['from'] ?? '');
    if (!in_array($from, ['apcu', 'sql', 'mem', 'miss'], true)) {
        $from = 'miss';
    }
    $rejected = preg_replace('/[^a-z0-9_.:-]/i', '', (string) ($bag['rejected'] ?? '')) ?? '';

    return 'branch=' . $branch . ', from=' . $from . ', rejected=' . $rejected;
}

function flow_inkorg_counts_header(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    if (function_exists('flow_inkorg_diag_ok') && !flow_inkorg_diag_ok()) {
        return;
    }
    $value = flow_inkorg_counts_header_value();
    if ($value === '') {
        return;
    }
    header('X-Ix-Counts: ' . $value);
    $dbg = preg_replace('/[^a-z0-9_=\/ -]/i', '', (string) ($GLOBALS['_FLOW_IX_COUNTS_DBG'] ?? '')) ?? '';
    if ($dbg !== '') {
        header('X-Ix-Counts-Dbg: ' . $dbg);
    }
}

/** @param array<string, mixed> $ready */
function flow_inkorg_counts_note(string $branch, array $ready): void
{
    $last = $GLOBALS['_FLOW_IX_COUNT_LAST'] ?? null;
    $last = is_array($last) ? $last : [];
    $from = (string) ($last['from'] ?? 'miss');
    $rejected = (string) ($last['rejected'] ?? '');
    if ($branch === 'discard' && $rejected === '') {
        $rejected = 'zeros-open';
    } elseif ($branch === 'cold' && $rejected === '') {
        if ((int) ($ready['at'] ?? 0) === 0) {
            $rejected = 'no-bag';
        } elseif (!is_array($ready['counts'] ?? null) || $ready['counts'] === []) {
            $rejected = 'empty';
        } elseif (function_exists('flow_inkorg_counts_all_zero') && flow_inkorg_counts_all_zero($ready)) {
            $rejected = 'zeros';
        } else {
            $rejected = 'stale';
        }
    }
    $GLOBALS['_FLOW_IX_COUNTS_HDR'] = ['branch' => $branch, 'from' => $from, 'rejected' => $rejected];
}

function flow_inkorg_sql_may_rebuild(): bool
{
    if (!empty($GLOBALS['_FLOW_INKORG_ALLOW_REBUILD'])) {
        return true;
    }
    $part = (string) ($GLOBALS['_FLOW_INKORG_PART'] ?? '');
    if ($part === '' && function_exists('flow_inkorg_ix_part')) {
        $part = flow_inkorg_ix_part();
    }

    return $part === 'counts';
}

/** Släpp sessionen så nästa klick (bolagsbyte, Historik) inte väntar på den här listan. */
function flow_inkorg_release_session(): void
{
    if (PHP_SAPI === 'cli' && empty($GLOBALS['_FLOW_RELEASE_SESSION_TEST'])) {
        return;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return;
    }
    session_write_close();
}

function flow_inkorg_fast_count_store(): ?FlowPdoInkorgStore
{
    if (!function_exists('flow_inkorg_use_sql') || !flow_inkorg_use_sql()) {
        return null;
    }
    $store = flow_inkorg_pdo_store();

    return $store instanceof FlowPdoInkorgStore ? $store : null;
}
