<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Hook data.inkorg_contact_create.
 * Hittar inkorgs-id som inte blev kontakter (fellogg, log_lines, inkorg-trace)
 * och skapar en ny kontakt per id. Befintliga kontakter uppdateras inte
 * och slås aldrig ihop. Inget mejl eller sms skickas.
 * Torr körning jämför e-post, svenskt telefonnummer och adress+postnummer
 * mot registret och mot de andra kandidaterna. Träff blir osäker och skapas
 * inte. only_ids begränsar en skarp körning till exakt de id:n.
 * dry saknas betyder dry=1. Flaggan inkorg_contact_create_hold tvingar dry.
 */

require_once __DIR__ . '/inbox_link/CreateDomain.php';

/**
 * Live log_lines har inte alltid kolumnen kind. flow_log_lines_payloads
 * (src/log_store.php) filtrerar bara WHERE kind = 'app_error' och lämnar
 * tillbaka en tom lista när kolumnen saknas eller värdet ligger i type.
 * Den tomma listan är en array, så den gamla grenen i found() slog inte
 * över till json_docs. Datum och co används inte som filter.
 *
 * @param array<string, int> $debug
 * @return list<string>
 */
function flow_inkorg_contact_create_sql_scan(?PDO $also, array &$debug): array
{
    $texts = [];
    $seen = [];
    $prefixes = [];
    $notePrefix = static function (string $text) use (&$prefixes): void {
        $prefix = flow_inkorg_contact_create_message_prefix($text);
        if ($prefix === '') {
            return;
        }
        $prefixes[$prefix] = ($prefixes[$prefix] ?? 0) + 1;
    };
    $keep = static function (string $text) use (&$texts, &$seen, &$debug): void {
        $text = trim($text);
        if ($text === '' || !flow_inkorg_contact_create_failure($text)) {
            return;
        }
        $hash = hash('sha256', $text);
        if (isset($seen[$hash])) {
            return;
        }
        $seen[$hash] = true;
        $debug['failure_text']++;
        $texts[] = $text;
    };
    $cut = date('Y-m-d H:i:s', time() - 90 * 86400);
    foreach (flow_inkorg_contact_create_pdos($also) as $pdo) {
        $cols = flow_inkorg_contact_create_columns($pdo, 'log_lines');
        if ($cols !== []) {
            $debug['log_lines'] += flow_inkorg_contact_create_count($pdo, 'SELECT COUNT(*) FROM log_lines WHERE tenant_id = ?', [flow_tenant_param()]);
            if (in_array('kind', $cols, true)) {
                $debug['kind_app_error'] += flow_inkorg_contact_create_count(
                    $pdo,
                    'SELECT COUNT(*) FROM log_lines WHERE tenant_id = ? AND kind IN (?, ?)',
                    [flow_tenant_param(), 'app_error', 'app_errors']
                );
            }
            if (in_array('type', $cols, true)) {
                $debug['type_app_error'] += flow_inkorg_contact_create_count(
                    $pdo,
                    'SELECT COUNT(*) FROM log_lines WHERE tenant_id = ? AND type IN (?, ?)',
                    [flow_tenant_param(), 'app_error', 'app_errors']
                );
            }
            $payloadCol = '';
            foreach (['payload', 'body', 'line', 'data', 'message'] as $name) {
                if (in_array($name, $cols, true)) {
                    $payloadCol = $name;
                    break;
                }
            }
            $textCols = [];
            foreach (['payload', 'body', 'line', 'data', 'message', 'surface'] as $name) {
                if (in_array($name, $cols, true)) {
                    $textCols[] = $name;
                }
            }
            $where = [];
            $params = [];
            if (in_array('kind', $cols, true)) {
                $where[] = 'kind IN (?, ?)';
                array_push($params, 'app_error', 'app_errors');
            }
            if (in_array('type', $cols, true)) {
                $where[] = 'type IN (?, ?)';
                array_push($params, 'app_error', 'app_errors');
            }
            if ($payloadCol !== '') {
                foreach ([
                    '%Kunde inte spara kontakten%',
                    '%Kontaktregistret kan inte sparas%',
                    '%Inkorgen kan inte sparas%',
                ] as $needle) {
                    $where[] = $payloadCol . ' LIKE ?';
                    $params[] = $needle;
                }
            }
            $select = [];
            foreach (array_merge($textCols, ['ref', 'thread_id', 'contact_id', 'at', 'co', 'company', 'level']) as $name) {
                if ($name !== '' && in_array($name, $cols, true) && !in_array($name, $select, true)) {
                    $select[] = $name;
                }
            }
            $rows = [];
            if ($select !== [] && $where !== []) {
                try {
                    $stmt = flow_inbox_link_repo($pdo)->prepare('SELECT ' . implode(', ', $select) . ' FROM log_lines WHERE tenant_id = ? AND (' . implode(' OR ', $where) . ')');
                    $stmt->execute(array_merge([flow_tenant_param()], $params));
                    $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $rows = is_array($fetched) ? $fetched : [];
                } catch (Throwable) {
                    $rows = [];
                }
            }
            if ($rows === [] && $payloadCol !== '') {
                try {
                    $stmt = flow_inbox_link_repo($pdo)->prepare(
                        'SELECT ' . $payloadCol . ' AS payload FROM log_lines WHERE tenant_id = ? AND (' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ? OR ' . $payloadCol . ' LIKE ?)'
                    );
                    $stmt->execute([flow_tenant_param(), '%inkorg_contact_create%', '%skapades inte%', '%contacts_sole.inflow_link%', '%kunde inte koppla kontakt%', '%kontakten kunde inte sparas%', '%kontakt kunde inte skapas%', '%Kunde inte spara kontakten%', '%Kontaktregistret kan inte sparas%', '%Inkorgen kan inte sparas%']);
                    $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $rows = is_array($fetched) ? $fetched : [];
                } catch (Throwable) {
                    $rows = [];
                }
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $level = strtolower(trim((string) ($row['level'] ?? '')));
                if ($level === '' || $level === 'error') {
                    $debug['level_error']++;
                }
                $at = trim((string) ($row['at'] ?? ''));
                if ($at !== '' && $at < $cut) {
                    $debug['older_than_90d']++;
                }
                $debug['date_window']++;
                $debug['co']++;
                $parts = [];
                foreach (['payload', 'body', 'line', 'data', 'message', 'surface'] as $name) {
                    $part = $row[$name] ?? '';
                    if (is_resource($part)) {
                        $part = stream_get_contents($part);
                    }
                    if (is_string($part) && trim($part) !== '') {
                        $parts[] = $part;
                    }
                }
                $text = implode("\n", $parts);
                foreach (['ref', 'thread_id', 'contact_id'] as $name) {
                    $extra = trim((string) ($row[$name] ?? ''));
                    if ($extra !== '' && !str_contains($text, $extra)) {
                        $text .= ' ' . $extra;
                    }
                }
                $notePrefix($text);
                $keep($text);
            }
        }
        $docCols = flow_inkorg_contact_create_columns($pdo, 'json_docs');
        if (!in_array('payload', $docCols, true) || !in_array('doc_key', $docCols, true)) {
            continue;
        }
        try {
            $docs = [];
            $tbl = flow_kt_name('json_docs', $pdo);
            $seen = [];
            foreach (array_unique([$tbl, 'json_docs']) as $t) { // läsreserv: gamla raden samma kund, _t vinner per nyckel
                $sql = "SELECT doc_key, payload FROM " . $t . " WHERE tenant_id = ? AND doc_key IN ('app_error', 'app_errors', 'app-errors')";
                $stmt = flow_inbox_link_repo($pdo)->prepare($sql);
                $rows = $stmt->execute([flow_tenant_param()]) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($rows as $row) {
                    if (!isset($seen[$row['doc_key']])) {
                        $docs[] = $row['payload'];
                    }
                }
                foreach ($rows as $row) {
                    $seen[$row['doc_key']] = true;
                }
            }
        } catch (Throwable) {
            $docs = [];
        }
        if (!is_array($docs)) {
            continue;
        }
        foreach ($docs as $payload) {
            if (!is_string($payload) || trim($payload) === '') {
                continue;
            }
            $lines = preg_split("/\r\n|\n|\r/", $payload) ?: [];
            $hit = false;
            foreach ($lines as $line) {
                if (flow_inkorg_contact_create_failure((string) $line)) {
                    $debug['json_docs']++;
                    $keep((string) $line);
                    $hit = true;
                }
            }
            if (!$hit) {
                $before = $debug['failure_text'];
                $keep($payload);
                if ($debug['failure_text'] > $before) {
                    $debug['json_docs']++;
                }
            }
        }
    }
    arsort($prefixes, SORT_NUMERIC);
    $top = [];
    foreach ($prefixes as $prefix => $n) {
        $top[] = ['prefix' => (string) $prefix, 'n' => (int) $n];
        if (count($top) >= 10) {
            break;
        }
    }
    $debug['message_prefixes'] = $top;

    return $texts;
}

require_once __DIR__ . '/inbox_link/CreateApi.php';
