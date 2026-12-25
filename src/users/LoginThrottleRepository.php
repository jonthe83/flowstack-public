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
 * Schemat för login_throttle. Själva läsningen och skrivningen går genom cutover,
 * med samma text som migrate hade. Inga nya spärrar och inget tak på fails.
 */
final class LoginThrottleRepository
{
    public static function mysqlSchemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS login_throttle (
    ip_key VARCHAR(191) NOT NULL,
    tenant_id INT NOT NULL,
    fails INT NOT NULL,
    until BIGINT NOT NULL,
    payload LONGTEXT NOT NULL,
    PRIMARY KEY (ip_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;
    }

    public static function sqliteSchemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS login_throttle (
    ip_key TEXT PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    fails INTEGER NOT NULL,
    until INTEGER NOT NULL,
    payload TEXT NOT NULL
)
SQL;
    }

}
