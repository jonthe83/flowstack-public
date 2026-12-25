<?php

declare(strict_types=1);

/**
 * Läsande kontroll av köernas storlek (mail_queue, send_queue). Bara SELECT och bara siffror:
 * antal rader, rader med job, summa och största längd på job i byte, per status och typ
 * (mail_queue) eller status, kanal och mall (send_queue), samt per tenant_id (bara den anropande kundens id).
 * Svaret gäller bara den anropande kunden (flow_tenant_param()); andra kunders köer läses aldrig.
 * Aldrig mottagare, ämnen, tråd-id, job-innehåll eller loggtext. Namn utanför ^[a-z0-9_]{1,40}$ blir «annat».
 * Tabellnivå bara för tenant 1 (information_schema, MySQL); i SQLite och för andra kunder är de fyra talen null.
 */

/** Fasta namn får skrivas ut; allt annat blir «annat». */
function flow_queue_size_name(mixed $v): string
{
    $s = is_scalar($v) ? (string) $v : '';

    return preg_match('/\A[a-z0-9_]{1,40}\z/', $s) === 1 ? $s : 'annat';
}

/**
 * @param list<string> $dims kolumner att gruppera på efter tenant_id (status, type | status, channel, template)
 * @param list<int> $tenantIds bara den egna kunden (flow_tenant_param())
 * @return array{by:array<string,mixed>,tenants:array<string,mixed>}
 */
function flow_queue_size_groups(PDO $pdo, string $table, array $dims, array $tenantIds): array
{
    // Tabell och kolumner kommer ur fasta listor i anroparna, aldrig ur indata.
    $cols = implode(', ', $dims);
    $sql = 'SELECT tenant_id, ' . $cols . ', COUNT(*) AS n, SUM(CASE WHEN job IS NOT NULL THEN 1 ELSE 0 END) AS jobs,'
        . ' COALESCE(SUM(LENGTH(job)), 0) AS bytes, COALESCE(MAX(LENGTH(job)), 0) AS max_bytes FROM ' . $table
        . ' WHERE tenant_id = ? GROUP BY tenant_id, ' . $cols;
    $by = [];
    $tenants = [];
    $add = static function (array &$tree, array $path, array $m): void {
        $node = &$tree;
        foreach ($path as $p) {
            $node[$p] ??= [];
            $node = &$node[$p];
        }
        $node['rows'] = ($node['rows'] ?? 0) + $m['n'];
        $node['jobs'] = ($node['jobs'] ?? 0) + $m['jobs'];
        $node['bytes'] = ($node['bytes'] ?? 0) + $m['bytes'];
        $node['max_bytes'] = max($node['max_bytes'] ?? 0, $m['max_bytes']);
    };
    $st = $pdo->prepare($sql);
    $rows = [];
    foreach ($tenantIds as $tid) {
        $st->execute([$tid]);
        $rows = array_merge($rows, $st->fetchAll(PDO::FETCH_ASSOC));
    }
    foreach ($rows as $r) {
        $m = ['n' => (int) $r['n'], 'jobs' => (int) $r['jobs'], 'bytes' => (int) $r['bytes'], 'max_bytes' => (int) $r['max_bytes']];
        $path = [];
        foreach ($dims as $d) {
            $path[] = flow_queue_size_name($r[$d] ?? '');
        }
        $add($by, $path, $m);
        $add($tenants, array_merge([(string) (int) $r['tenant_id']], $path), $m);
    }

    return ['by' => $by, 'tenants' => $tenants];
}

/** @return array{rows:?int,data_bytes:?int,index_bytes:?int,free_bytes:?int} */
function flow_queue_size_table_level(PDO $pdo, string $table): array
{
    $none = ['rows' => null, 'data_bytes' => null, 'index_bytes' => null, 'free_bytes' => null];
    if (flow_tenant_param() !== 1) {
        return $none; // tabellen delas av alla kunder: bara kund 1 får se den
    }
    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return $none;
    }
    $st = $pdo->prepare('SELECT TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, DATA_FREE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $st->execute([$table]);
    $r = $st->fetch(PDO::FETCH_NUM);
    if (!is_array($r)) {
        return $none;
    }

    return ['rows' => (int) $r[0], 'data_bytes' => (int) $r[1], 'index_bytes' => (int) $r[2], 'free_bytes' => (int) $r[3]];
}

/** @return array<string,mixed> */
function flow_queue_size_status(): array
{
    $specs = [
        'mail_queue' => [function_exists('flow_mail_queue_pdo') ? 'flow_mail_queue_pdo' : null, ['status', 'type']],
        'send_queue' => [function_exists('flow_send_guard_pdo') ? 'flow_send_guard_pdo' : null, ['status', 'channel', 'template']],
    ];
    $out = ['ok' => true, 'read_only' => true];
    $tenantIds = [flow_tenant_param()]; // bara den anropande kunden, aldrig andra kunders köer
    foreach ($specs as $table => [$getPdo, $dims]) {
        try {
            $pdo = $getPdo !== null ? $getPdo() : null;
            if (!$pdo instanceof PDO) {
                $out[$table] = ['ok' => false];
                continue;
            }
            $out[$table] = ['ok' => true, 'table' => flow_queue_size_table_level($pdo, $table)] + flow_queue_size_groups($pdo, $table, $dims, $tenantIds);
        } catch (Throwable) {
            $out[$table] = ['ok' => false];
        }
    }

    return $out;
}

/** @param array<string,mixed> $input @return array<string,mixed> */
function flow_queue_size_status_dispatch(array $input): array
{
    unset($input);
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_queue_size_status();
    $result['status'] = 200;

    return $result;
}
