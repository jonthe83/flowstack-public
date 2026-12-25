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
 * Lokal filreserv för sidodokumenten och en nätport som är av.
 * Sidolagret anropar inte Fortnox, Wix, SMS eller mejl.
 * Nätporten går inte att slå på under FLOW_ISOLATION.
 */

interface FlowInkorgSideFiles
{
    public function read(string $path): string|false;

    public function write(string $path, string $body): bool;
}

interface FlowInkorgSideRemote
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function notify(string $channel, array $payload): array;
}

final class FlowInkorgSideFilesLive implements FlowInkorgSideFiles
{
    public function read(string $path): string|false
    {
        $raw = file_get_contents($path);

        return $raw === false ? false : $raw;
    }

    public function write(string $path, string $body): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        return file_put_contents($path, $body, LOCK_EX) !== false;
    }
}

final class FlowInkorgSideFilesOff implements FlowInkorgSideFiles
{
    public function read(string $path): string|false
    {
        unset($path);

        return false;
    }

    public function write(string $path, string $body): bool
    {
        unset($path, $body);

        return false;
    }
}

final class FlowInkorgSideRemoteOff implements FlowInkorgSideRemote
{
    public function notify(string $channel, array $payload): array
    {
        unset($channel, $payload);

        return ['off' => true, 'sent' => false];
    }
}

function flow_inkorg_side_files(): FlowInkorgSideFiles
{
    $injected = $GLOBALS['_FLOW_INKORG_SIDE_FILES'] ?? null;
    if ($injected instanceof FlowInkorgSideFiles) {
        return $injected;
    }

    return new FlowInkorgSideFilesLive();
}

function flow_inkorg_side_remote(): FlowInkorgSideRemote
{
    $injected = $GLOBALS['_FLOW_INKORG_SIDE_REMOTE'] ?? null;
    if ($injected instanceof FlowInkorgSideRemote && !($injected instanceof FlowInkorgSideRemoteOff)) {
        if (getenv('FLOW_ISOLATION') === '1' || (function_exists('flow_isolation_active') && flow_isolation_active())) {
            return new FlowInkorgSideRemoteOff();
        }
    }
    if ($injected instanceof FlowInkorgSideRemote) {
        return $injected;
    }

    return new FlowInkorgSideRemoteOff();
}
