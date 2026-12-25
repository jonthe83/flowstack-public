<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/canon.php';
require_once __DIR__ . '/../contacts/ContactRepository.php';

/**
 * data/kontakter.json → contacts.
 * flow_migrate_contacts_module / _rows / _checksum.
 * Läsning och skrivning går via kontaktlagret.
 */

function flow_migrate_contacts_module(): array
{
    return flow_migrate_module(
        'contacts',
        'contacts',
        'data/kontakter.json',
        'id',
        ['id', 'row_json', 'street_key', 'postal_code', 'owner_email', 'owner_phone', 'owner_name_fold', 'created_at', 'updated_at'],
        ContactRepository::migrateContactsMysqlSql(),
        ContactRepository::migrateContactsSqliteSql()
    );
}

/**
 * Tom SQL fylls fortfarande från JSON. När tabellen redan har rader är SQL
 * facit för alla typer i flow_migrate_copy: saknade id läggs till, inget
 * skrivs över och inget raderas. preserve_sql finns kvar som markör.
 */
function flow_migrate_contacts_authoritative_sql(): bool
{
    return false;
}

function flow_migrate_contacts_preserve_sql(): bool
{
    return true;
}

/** @param array<string, mixed> $source */
function flow_migrate_contacts_rows(array $source): array
{
    $rows = [];
    $stamp = '1970-01-01 00:00:00';
    foreach (flow_migrate_list($source, 'contacts') as $row) {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $index = function_exists('flow_contact_store_index_fields')
            ? flow_contact_store_index_fields($row)
            : ['street_key' => '', 'postal_code' => '', 'owner_email' => '', 'owner_phone' => '', 'owner_name_fold' => ''];
        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows[] = [
            'id' => $id,
            'row_json' => is_string($json) ? $json : '{}',
            'street_key' => (string) ($index['street_key'] ?? ''),
            'postal_code' => (string) ($index['postal_code'] ?? ''),
            'owner_email' => (string) ($index['owner_email'] ?? ''),
            'owner_phone' => (string) ($index['owner_phone'] ?? ''),
            'owner_name_fold' => (string) ($index['owner_name_fold'] ?? ''),
            'created_at' => flow_migrate_text(isset($row['created_at']) ? (string) $row['created_at'] : null) ?? $stamp,
            'updated_at' => flow_migrate_text(isset($row['updated_at']) ? (string) $row['updated_at'] : null) ?? $stamp,
        ];
    }
    return flow_migrate_project($rows, 'id', flow_migrate_contacts_module()['columns']);
}

function flow_migrate_contacts_checksum(array $source): string
{
    return flow_migrate_checksum(flow_migrate_contacts_rows($source));
}

/** @return array<string, array<string, mixed>> */
function flow_migrate_contacts_read(): array
{
    return function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
}

/** @param array<string, mixed> $rows */
function flow_migrate_contacts_write(array $rows): void
{
    if (function_exists('flow_data_write_guard')) {
        flow_data_write_guard();
    }
    if (!function_exists('flow_kontakter_mutate')) {
        throw new RuntimeException('Kontaktlagret saknas.');
    }
    flow_kontakter_mutate(static function (array &$contacts) use ($rows): void {
        $contacts = $rows;
    });
}
