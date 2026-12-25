<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Ångerfiler på disk och en nätport som är av.
 * Snapshot-lagret anropar inte Fortnox, Wix, SMS eller mejl.
 * Nätporten går inte att slå på under FLOW_ISOLATION.
 */

interface FlowSnapshotsFiles
{
    public function undoDir(): string;

    public function isDir(string $path): bool;

    public function isFile(string $path): bool;

    public function write(string $path, string $json): bool;

    public function read(string $path): ?string;
}

interface FlowSnapshotsRemote
{
    /** @param array<string, mixed> $payload
     *  @return array<string, mixed>
     */
    public function notify(string $channel, array $payload): array;
}

final class FlowSnapshotsFilesLive implements FlowSnapshotsFiles
{
    public function undoDir(): string
    {
        $dir = flow_data_dir() . '/snapshots-backfill';
        if (!is_dir($dir) && !is_file($dir)) {
            mkdir($dir, 0775, true);
        }

        return $dir;
    }

    public function isDir(string $path): bool
    {
        return is_dir($path);
    }

    public function isFile(string $path): bool
    {
        return is_file($path);
    }

    public function write(string $path, string $json): bool
    {
        return file_put_contents($path, $json, LOCK_EX) !== false;
    }

    public function read(string $path): ?string
    {
        $raw = file_get_contents($path);

        return is_string($raw) ? $raw : null;
    }
}

final class FlowSnapshotsFilesOff implements FlowSnapshotsFiles
{
    public function undoDir(): string
    {
        return '';
    }

    public function isDir(string $path): bool
    {
        unset($path);

        return false;
    }

    public function isFile(string $path): bool
    {
        unset($path);

        return false;
    }

    public function write(string $path, string $json): bool
    {
        unset($path, $json);

        return false;
    }

    public function read(string $path): ?string
    {
        unset($path);

        return null;
    }
}

final class FlowSnapshotsRemoteOff implements FlowSnapshotsRemote
{
    public function notify(string $channel, array $payload): array
    {
        unset($channel, $payload);

        return ['off' => true, 'sent' => false];
    }
}

function flow_snapshots_files(): FlowSnapshotsFiles
{
    $injected = $GLOBALS['_FLOW_SNAPSHOTS_FILES'] ?? null;
    if ($injected instanceof FlowSnapshotsFiles) {
        return $injected;
    }

    return new FlowSnapshotsFilesLive();
}

function flow_snapshots_remote(): FlowSnapshotsRemote
{
    $injected = $GLOBALS['_FLOW_SNAPSHOTS_REMOTE'] ?? null;
    if ($injected instanceof FlowSnapshotsRemote && !($injected instanceof FlowSnapshotsRemoteOff)) {
        if (getenv('FLOW_ISOLATION') === '1' || (function_exists('flow_isolation_active') && flow_isolation_active())) {
            return new FlowSnapshotsRemoteOff();
        }
    }
    if ($injected instanceof FlowSnapshotsRemote) {
        return $injected;
    }

    return new FlowSnapshotsRemoteOff();
}

function flow_snapshots_undo_dir(): string
{
    return flow_snapshots_files()->undoDir();
}
