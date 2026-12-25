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

require_once __DIR__ . '/FullmaktRepository.php';

/**
 * Regler för ett fullmaktsdokument. Sidor och SQL anropar den här modulen.
 * Personnummer, belopp och mängder lämnas orörda. Maskning sker i svaret, inte här.
 */

/**
 * Stämplar signering på ett redan kontrollerat dokument.
 * $sql sätter token och signed_notified=false, samma fält som SQL-vägen skrev.
 *
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function flow_fullmakt_domain_stamp_signed(array $doc, string $token, bool $sql): array
{
    if ($sql) {
        $doc['token'] = $token;
    }
    $doc['status'] = 'signed';
    $now = function_exists('fullmakt_now')
        ? fullmakt_now()
        : new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm'));
    $doc['signed_at'] = $now->format(DateTimeInterface::ATOM);
    $doc['ip'] = function_exists('fullmakt_client_ip') ? fullmakt_client_ip() : '';
    $doc['pdf'] = $token . '.pdf';
    if ($sql) {
        $doc['signed_notified'] = false;
    }

    return $doc;
}

/** @return list<array<string, mixed>>|null */
function flow_fullmakt_domain_catalog_page(PDO $pdo, int $limit, int $offset): ?array
{
    return FullmaktRepository::on($pdo)->selectCatalogPage($limit, $offset);
}

/** @return list<array<string, mixed>> */
function flow_fullmakt_domain_probe_rows(PDO $pdo): array
{
    return FullmaktRepository::on($pdo)->selectProbeRows();
}

/** @return list<mixed>|null */
function flow_fullmakt_domain_signed_tokens(PDO $pdo): ?array
{
    return FullmaktRepository::on($pdo)->selectTokensByStatus('signed');
}
