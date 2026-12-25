<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../sms/SmsRepository.php';

/**
 * data/sms-sent.json → sms_sent. Nyckel är boknings-id, payload är flaggobjektet.
 */

function flow_migrate_sms_sent_module(): array
{
    return flow_migrate_declare(
        'sms_sent',
        'sms_sent',
        'data/sms-sent.json',
        'booking_id',
        ['booking_id', 'payload'],
        FlowSmsRepository::migrateMysqlSql(),
        FlowSmsRepository::migrateSqliteSql()
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_sms_sent_rows(array $source): array
{
    $map = $source;
    if (isset($source['rows']) && is_array($source['rows']) && array_is_list($source['rows'])) {
        $map = $source['rows'];
    }
    $rows = [];
    foreach ($map as $key => $row) {
        if (!is_array($row) || array_is_list($row)) {
            continue;
        }
        $id = (int) ($row['booking_id'] ?? $key);
        if ($id < 0) {
            continue;
        }
        // Payload som appen skriver (flow_sms_store_upsert) saknar booking_id; id ligger i kolumnen.
        // Lägg inte till nyckeln här, annars ser snabbkollen booking_id som saknat i SQL.
        $rows[] = ['booking_id' => $id, 'payload' => flow_migrate_payload($row)];
    }
    return flow_migrate_project($rows, 'booking_id', flow_migrate_sms_sent_module()['columns']);
}

function flow_migrate_sms_sent_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_sms_sent_rows($source));
}
