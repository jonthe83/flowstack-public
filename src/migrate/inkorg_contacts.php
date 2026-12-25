<?php

declare(strict_types=1);

require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../contacts/ContactRepository.php';

/**
 * data/inkorg/contacts.json → inkorg_contacts.
 */

/**
 * Inkorgen i SQL är facit när den redan har rader. JSON får inte skriva över dem.
 */
function flow_migrate_inkorg_contacts_preserve_sql(): bool
{
    return true;
}

function flow_migrate_inkorg_contacts_module(): array
{
    return flow_migrate_module(
        'inkorg_contacts',
        'inkorg_contacts',
        'data/inkorg/contacts.json',
        'id',
        ['id', 'row_json', 'email', 'mobile', 'updated_at'],
        ContactRepository::migrateInboxMysqlSql(),
        ContactRepository::migrateInboxSqliteSql(),
        ['contacts']
    );
}

/** @param array<string, mixed> $source */
function flow_migrate_inkorg_contacts_rows(array $source): array
{
    $rows = [];
    $stamp = '1970-01-01 00:00:00';
    foreach (flow_migrate_list($source, 'contacts') as $row) {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $index = function_exists('flow_kontakt_inbox_index_fields')
            ? flow_kontakt_inbox_index_fields($row)
            : ['email' => '', 'mobile' => ''];
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows[] = [
            'id' => $id,
            'row_json' => is_string($json) ? $json : '{}',
            'email' => (string) ($index['email'] ?? ''),
            'mobile' => (string) ($index['mobile'] ?? ''),
            'updated_at' => flow_migrate_text(isset($row['updated_at']) ? (string) $row['updated_at'] : null) ?? $stamp,
        ];
    }
    return flow_migrate_project($rows, 'id', flow_migrate_inkorg_contacts_module()['columns']);
}

function flow_migrate_inkorg_contacts_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_inkorg_contacts_rows($source));
}
