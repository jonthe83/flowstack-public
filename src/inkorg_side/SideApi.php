<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

/**
 * API för sidodokumenten. Sidor och övrig inkorg anropar de här namnen.
 * Ingen SQL. Repositoryt nås via domänen.
 */

function flow_inkorg_side_cap_why(string $rcpt): string
{
    $doc = flow_inkorg_side_doc('auto-send-cap');

    return flow_auto_send_cap_why_in((array) ($doc['sends'] ?? []), $rcpt, time());
}

function flow_inkorg_side_cap_record(string $key, int $now): void
{
    flow_inkorg_side_update('auto-send-cap', static function (array $doc) use ($key, $now): array {
        $cut = $now - 30 * 86400;
        $sends = array_values(array_filter((array) ($doc['sends'] ?? []), static fn ($row): bool => is_array($row) && (int) ($row['at'] ?? 0) >= $cut));
        $sends[] = ['at' => $now, 'rcpt' => $key];
        $doc['sends'] = $sends;

        return [true, $doc];
    });
}

/** @return list<array<string, mixed>> */
function flow_inkorg_side_branch_rows(): array
{
    $doc = flow_inkorg_side_doc('branch-offer-sends');
    $out = [];
    foreach ((array) ($doc['sends'] ?? []) as $row) {
        if (is_array($row)) {
            $out[] = $row;
        }
    }

    return $out;
}

/** @param array<string, mixed> $row */
function flow_inkorg_side_branch_record(array $row, int $now): void
{
    flow_inkorg_side_update('branch-offer-sends', static function (array $doc) use ($row, $now): array {
        $cut = $now - 30 * 86400;
        $sends = [];
        foreach ((array) ($doc['sends'] ?? []) as $old) {
            if (!is_array($old)) {
                continue;
            }
            $at = strtotime((string) ($old['at'] ?? ''));
            if ($at !== false && $at >= $cut) {
                unset($old['email'], $old['to'], $old['customer_name'], $old['address']);
                $sends[] = $old;
            }
        }
        $sends[] = $row;
        $doc['sends'] = $sends;

        return [true, $doc];
    });
}

function flow_inkorg_side_quote_save(string $tid, string $text): void
{
    flow_inkorg_side_update('quote-preview', static function (array $doc) use ($tid, $text): array {
        $doc = flow_inkorg_quote_preview_doc_put($doc, $tid, $text);

        return [true, $doc];
    });
}

/** @param array<string, mixed> $facts */
function flow_inkorg_side_hs_save(array $facts, bool $allowWithoutStorage = false): void
{
    flow_inkorg_side_update('hs-uncertain-open', static function (array $doc) use ($facts): array {
        $base = is_array($doc['facts'] ?? null) ? $doc['facts'] : [];
        foreach ($facts as $id => $row) {
            if (is_array($row)) {
                $base[(string) $id] = $row;
            }
        }

        return [true, ['facts' => $base]];
    }, $allowWithoutStorage);
}

/**
 * @return array<string, mixed>
 */
function flow_inkorg_side_hs_read(bool $allowWithoutStorage = false): array
{
    return flow_inkorg_side_hs_read_stored($allowWithoutStorage);
}

/** @param array<string, mixed> $row */
function flow_inkorg_side_rebook_log(string $msgId, array $row): void
{
    flow_inkorg_side_update('rebook-log', static function (array $doc) use ($msgId, $row): array {
        $done = is_array($doc['done'] ?? null) ? $doc['done'] : [];
        $done[$msgId] = $row + ['at' => date('c')];
        if (count($done) > 2000) {
            $done = array_slice($done, -2000, null, true);
        }
        $doc['done'] = $done;

        return [true, $doc];
    });
}

function flow_inkorg_side_rebook_forget(string $msgId): void
{
    if ($msgId === '') {
        return;
    }
    flow_inkorg_side_update('rebook-log', static function (array $doc) use ($msgId): array {
        $done = is_array($doc['done'] ?? null) ? $doc['done'] : [];
        unset($done[$msgId]);
        $doc['done'] = $done;

        return [true, $doc];
    });
}

function flow_inkorg_side_export(string $name): bool
{
    return flow_inkorg_side_export_stored($name);
}

function flow_inkorg_side_correction_add(string $line): void
{
    flow_inkorg_side_correction_store($line);
}
