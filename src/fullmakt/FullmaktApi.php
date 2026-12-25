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

require_once __DIR__ . '/FullmaktDomain.php';

/**
 * Läsyta för fullmakt.docs_status och den publika proben.
 * Behörighet och maskning ligger kvar hos anroparen. Inget skrivs.
 * Läsningen går genom domänen, inte rakt in i repositoryt.
 */

/** @return list<array<string, mixed>>|null */
function flow_fullmakt_api_catalog_page(PDO $pdo, int $limit, int $offset): ?array
{
    return flow_fullmakt_domain_catalog_page($pdo, $limit, $offset);
}

/** @return list<array<string, mixed>> */
function flow_fullmakt_api_probe_rows(PDO $pdo): array
{
    return flow_fullmakt_domain_probe_rows($pdo);
}

/** @return list<mixed>|null */
function flow_fullmakt_api_signed_tokens(PDO $pdo): ?array
{
    return flow_fullmakt_domain_signed_tokens($pdo);
}
