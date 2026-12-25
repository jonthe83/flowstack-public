<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/SearchDocRepository.php';

/**
 * Skrivkrokar och backfill för search_doc. En krok får aldrig fälla den ordinarie skrivningen: alla fel fångas och loggas
 * (klassnamn, ingen text). Saknas tabellen (ej migrerad) hoppar kroken tyst över.
 */

function flow_search_doc_guard(PDO $pdo, callable $fn): void
{
    try {
        $repo = SearchDocRepository::on($pdo);
        if ($repo->exists()) {
            $fn($repo);
        }
    } catch (Throwable $e) {
        error_log('search_doc: krok misslyckades (' . get_class($e) . ')');
    }
}

/** Egenskap från en inkorgsrad (row_json) till search_doc-rad. @param array<string, mixed> $row @return array<string, mixed> */
function flow_search_doc_inkorg_row(array $row, string $status): array
{
    $first = is_array($row['first'] ?? null) ? $row['first'] : [];
    $at = trim((string) ($row['updated_at'] ?? ''));
    $ts = $at === '' ? false : strtotime($at);
    $subject = (string) ($first['subject'] ?? $row['subject'] ?? '');
    $name = (string) ($row['customer_name'] ?? $row['name'] ?? '');
    $email = (string) ($row['customer_email'] ?? $row['email'] ?? '');
    $text = flow_search_build([
        'names' => [$name, (string) ($row['contact_name'] ?? '')],
        'emails' => array_merge([$email], (array) ($row['emails'] ?? []), (array) ($row['extra_emails'] ?? [])),
        'phones' => [(string) ($row['customer_phone'] ?? $row['phone'] ?? ''), (string) ($row['mobile'] ?? '')],
        'properties' => [(string) ($row['fastighet'] ?? $row['property'] ?? '')],
        'addresses' => [(string) ($row['address'] ?? ''), (string) ($row['city'] ?? '')],
        'extra' => [$subject],
        'note' => (string) ($row['note'] ?? $row['ovrigt'] ?? ''),
    ]);

    return $text + [
        'module' => 'inkorg',
        'record_id' => (string) ($row['id'] ?? ''),
        'company' => (string) ($row['company'] ?? ''),
        'owner_id' => (string) ($row['assignee'] ?? ''),
        'is_open' => !in_array($status, ['closed', 'deleted'], true),
        'status' => $status,
        'updated_at' => $ts === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $ts),
        'title' => $subject !== '' ? $subject : $name,
        'subtitle' => $email !== '' ? $email : $name,
    ];
}

/** @param array<string, mixed> $row */
function flow_search_doc_inkorg_upsert(PDO $pdo, array $row, string $status): void
{
    flow_search_doc_guard($pdo, static function (SearchDocRepository $repo) use ($row, $status): void {
        $repo->upsert(flow_search_doc_inkorg_row($row, $status));
    });
}

/** @param list<string> $ids */
function flow_search_doc_delete(PDO $pdo, string $module, array $ids): void
{
    flow_search_doc_guard($pdo, static function (SearchDocRepository $repo) use ($module, $ids): void {
        foreach ($ids as $id) {
            $repo->delete($module, $id);
        }
    });
}

/** @param array<string, mixed> $doc E-signeringsdokumentets payload @return array<string, mixed> */
function flow_search_doc_esign_row(string $token, array $doc, string $status): array
{
    $at = trim((string) ($doc['created_at'] ?? ''));
    $ts = $at === '' ? false : strtotime($at);
    $name = (string) ($doc['namn'] ?? $doc['invite_namn'] ?? '');
    $email = (string) ($doc['epost'] ?? $doc['invite_epost'] ?? '');
    $title = (string) ($doc['title'] ?? $doc['source_name'] ?? '');
    $text = flow_search_build([
        'names' => [$name, (string) ($doc['invite_namn'] ?? '')],
        'emails' => [$email, (string) ($doc['invite_epost'] ?? '')],
        'phones' => [(string) ($doc['telefon'] ?? $doc['mobil'] ?? '')],
        'properties' => [(string) ($doc['fastighet'] ?? '')],
        'addresses' => [(string) ($doc['adress'] ?? $doc['address'] ?? ''), (string) ($doc['ort'] ?? '')],
        'extra' => [$title, (string) ($doc['source_name'] ?? '')],
    ]);
    $owner = (string) ($doc['uploaded_by_id'] ?? $doc['uploaded_by_email'] ?? $doc['uploaded_by'] ?? '');

    return $text + [
        'module' => 'esign',
        'record_id' => $token,
        'company' => (string) ($doc['company'] ?? ''),
        'owner_id' => $owner,
        'is_open' => in_array($status, ['draft', 'pending', 'opened', 'partial'], true),
        'status' => $status,
        'updated_at' => $ts === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $ts),
        'title' => $title,
        'subtitle' => $name !== '' ? $name : $email,
    ];
}

/** @param array<string, mixed> $doc */
function flow_search_doc_esign_upsert(PDO $pdo, string $token, array $doc, string $status): void
{
    flow_search_doc_guard($pdo, static function (SearchDocRepository $repo) use ($token, $doc, $status): void {
        $repo->upsert(flow_search_doc_esign_row($token, $doc, $status));
    });
}

/**
 * Idempotent backfill för aktuell kund och en modul ('inkorg' eller 'esign'): upsert på PK, så körning flera gånger ger inga
 * dubbletter. Läser sidor om 500. Sätter markören först när alla sidor är klara. Returnerar antal skrivna rader.
 */
function flow_search_doc_backfill(PDO $pdo, string $module): int
{
    $repo = SearchDocRepository::on($pdo);
    $repo->ensure();
    $n = 0;
    $after = '';
    do {
        $rows = $module === 'inkorg'
            ? (new ThreadRepository($pdo))->listRowsAfter($after, 500)
            : FullmaktRepository::on($pdo)->rowsAfter($after, 500);
        foreach ($rows as $r) {
            $after = (string) $r['id'];
            $payload = json_decode((string) $r['row_json'], true);
            $payload = is_array($payload) ? $payload : [];
            if ($module === 'inkorg') {
                $payload['id'] = $after;
                $repo->upsert(flow_search_doc_inkorg_row($payload, (string) $r['status']));
            } elseif (trim((string) ($payload['esign_deleted_at'] ?? '')) !== '') {
                $repo->delete('esign', $after); // mjukraderat: aldrig sökbart, rensa rester vid omkörning
                continue;
            } else {
                $repo->upsert(flow_search_doc_esign_row($after, $payload, (string) $r['status']));
            }
            $n++;
        }
    } while (count($rows) === 500);
    $repo->markBackfilled($module);

    return $n;
}
