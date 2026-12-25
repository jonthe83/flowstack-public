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
 * JSON-reserven för who-picks och en nätport som är av.
 * Identiteten anropar inte Fortnox, Wix, SMS eller mejl.
 * Nätporten går inte att slå på. Filen är den lokala reserven och byts bara via $GLOBALS.
 */

interface FlowWhoPicksFiles
{
    /** @return array<string, mixed> */
    public function read(string $path): array;

    /** @param array<string, mixed> $map */
    public function write(string $path, array $map): bool;
}

interface FlowIdentityRemote
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function notify(string $channel, array $payload): array;
}

final class FlowWhoPicksFilesLive implements FlowWhoPicksFiles
{
    public function read(string $path): array
    {
        if ($path === '' || !is_file($path)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    public function write(string $path, array $map): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $json = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            return false;
        }
        $tmp = $path . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }

        return @rename($tmp, $path);
    }
}

final class FlowWhoPicksFilesOff implements FlowWhoPicksFiles
{
    public function read(string $path): array
    {
        unset($path);

        return [];
    }

    public function write(string $path, array $map): bool
    {
        unset($path, $map);

        return false;
    }
}

final class FlowIdentityRemoteOff implements FlowIdentityRemote
{
    public function notify(string $channel, array $payload): array
    {
        unset($channel, $payload);

        return ['off' => true, 'sent' => false];
    }
}

function flow_who_picks_files(): FlowWhoPicksFiles
{
    $injected = $GLOBALS['_FLOW_WHO_PICKS_FILES'] ?? null;
    if ($injected instanceof FlowWhoPicksFiles) {
        return $injected;
    }

    return new FlowWhoPicksFilesLive();
}

function flow_identity_remote(): FlowIdentityRemote
{
    $injected = $GLOBALS['_FLOW_IDENTITY_REMOTE'] ?? null;
    if ($injected instanceof FlowIdentityRemote && !($injected instanceof FlowIdentityRemoteOff)) {
        if (getenv('FLOW_ISOLATION') === '1' || (function_exists('flow_isolation_active') && flow_isolation_active())) {
            return new FlowIdentityRemoteOff();
        }
    }
    if ($injected instanceof FlowIdentityRemote) {
        return $injected;
    }

    return new FlowIdentityRemoteOff();
}
