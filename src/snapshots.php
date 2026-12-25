<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Skickad offert, Fortnox-dokument, fullmakt och sent_log bär sin egen kopia
 * av namn, adress, e-post, telefon och ägare. Omskick läser kopian.
 * Ny version (new_version=1) tar en ny kopia vid själva skicket.
 * snapshots.audit räknar bara. snapshots.backfill fyller saknade kopior
 * från det som redan ligger på raden, aldrig från kontakten.
 * Svaren har inga personnummer.
 *
 * Fyra lager, samma beteende: SnapshotsApi, SnapshotsDomain,
 * FlowSnapshotsRepository (enda SQL) och integrations.php (filer och nätport).
 * Nätporten är av. Inget utskick.
 */

require_once __DIR__ . '/snapshots/integrations.php';
require_once __DIR__ . '/snapshots/SnapshotsRepository.php';
require_once __DIR__ . '/snapshots/SnapshotsDomain.php';
require_once __DIR__ . '/snapshots/SnapshotsApi.php';

/**
 * @param array<string, mixed> $row
 * @param array{name:string,address:string,email:string,phone:string,owners:list<array{name:string,address:string,email:string,phone:string}>,at:string,source:string} $snap
 * @return array<string, mixed>
 */
function flow_snapshots_store(array $row, string $type, array $snap): array
{
    return flow_snapshots_store_row($row, $type, $snap);
}
