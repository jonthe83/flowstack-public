<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/SmsDomain.php';

/**
 * SMS-API: import av sms-sent och förhandsvisning.
 * Hooken sköter inloggningen. Förhandsvisningen tvingar dry och skickar inget.
 */

/** @param array<string, mixed> $input
 *  @return array<string, mixed>
 */
function flow_sms_import_dispatch(array $input): array
{
    $dry = flow_sms_import_is_dry($input);
    $pdo = flow_sms_store_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'SQL saknas.', 'dry' => $dry ? 1 : 0, 'status' => 400];
    }
    flow_sms_store_ensure($pdo);
    $json = flow_sms_json_read();
    if (flow_sms_store_is_imported($pdo)) {
        return [
            'ok' => true,
            'dry' => $dry ? 1 : 0,
            'inserted' => 0,
            'skipped' => count($json),
            'json_rows' => count($json),
        ];
    }
    if ($dry) {
        $have = flow_sms_store_read_sql($pdo);
        $inserted = 0;
        $skipped = 0;
        foreach ($json as $key => $row) {
            unset($row);
            $id = (int) $key;
            if ($id < 0 || isset($have[(string) $id])) {
                $skipped++;
                continue;
            }
            $inserted++;
        }
        return [
            'ok' => true,
            'dry' => 1,
            'inserted' => $inserted,
            'skipped' => $skipped,
            'json_rows' => count($json),
        ];
    }
    try {
        $copied = flow_pdo_transaction($pdo, static function (PDO $pdo): array {
            $copied = flow_sms_store_copy_json($pdo);
            flow_sms_store_mark_imported($pdo);

            return $copied;
        });
    } catch (Throwable) {
        return ['ok' => false, 'error' => 'Importen stoppades.', 'dry' => 0, 'status' => 400];
    }
    return [
        'ok' => true,
        'dry' => 0,
        'inserted' => $copied['inserted'],
        'skipped' => $copied['skipped'],
        'json_rows' => $copied['json_rows'],
    ];
}

/**
 * Hook sms.reminder_preview. dry tvingas på oavsett indata.
 * Läser samma bokningsurval som påminnelse-SMS, över ett datumspann.
 * Anropar inte flow_sms_send, skriver inte sms_sent, ingen tabell och ingen JSON-fil.
 *
 * @return array<string, mixed>
 */
function flow_sms_reminder_preview_dispatch(FlowStore $store, array $input): array
{
    $input['dry'] = 1;
    $fail = static function (string $error, int $status = 400): array {
        return [
            'ok' => false,
            'error' => $error,
            'dry' => 1,
            'read_only' => true,
            'status' => $status,
        ];
    };
    $from = flow_sms_reminder_preview_day(trim((string) ($input['from'] ?? '')));
    $to = flow_sms_reminder_preview_day(trim((string) ($input['to'] ?? '')));
    if ($from === null || $to === null) {
        return $fail('Ange from och to som YYYY-MM-DD.');
    }
    if ($from > $to) {
        return $fail('from är efter to.');
    }
    $days = (int) $from->diff($to)->days + 1;
    if ($days > flow_sms_reminder_preview_max_days()) {
        return $fail('Högst 21 dagar.');
    }
    $fromSql = $from->format('Y-m-d') . ' 00:00:00';
    $toSql = $to->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    try {
        $rows = flow_sms_reminder_select($store, $fromSql, $toSql);
    } catch (Throwable) {
        return $fail('Bokningarna gick inte att läsa.');
    }
    $items = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $items[] = flow_sms_reminder_preview_row($row);
    }
    return [
        'ok' => true,
        'dry' => 1,
        'read_only' => true,
        'from' => $from->format('Y-m-d'),
        'to' => $to->format('Y-m-d'),
        'days' => $days,
        'count' => count($items),
        'bookings' => $items,
    ];
}
