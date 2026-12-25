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
 * SQL för appens inställningsdokument (nyckel app.settings) i tabellen settings.
 * Ingen ny tabell. Raden byts med delete och insert, som tidigare.
 */
final class SettingsRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function keyColumn(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`key`' : '"key"';
    }

    public function read(string $key): mixed
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE ' . $this->keyColumn() . ' = ?');
        $stmt->execute([$key]);
        $raw = $stmt->fetchColumn();

        return $raw === false ? null : $raw;
    }

    public function replace(string $key, string $value): void
    {
        $col = $this->keyColumn();
        $this->pdo->prepare('DELETE FROM settings WHERE ' . $col . ' = ?')->execute([$key]);
        $this->pdo->prepare('INSERT INTO settings (' . $col . ', value) VALUES (?, ?)')->execute([$key, $value]);
    }
}
