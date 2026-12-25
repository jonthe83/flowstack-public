<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Lokal JSON-kopia och en nätport som är av.
 * Affärsdokumenten anropar inte Fortnox, Wix, Help Scout, SMS eller mejl.
 * Nätporten går inte att slå på. Filer är den lokala kopian och byts bara via $GLOBALS.
 */

interface FlowBizDocFiles
{
    /** @return array<string, mixed> */
    public function read(string $path): array;

    public function putContents(string $path, string $json): bool;
}

interface FlowBizDocRemote
{
    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function notify(string $channel, array $payload): array;
}

final class FlowBizDocFilesLive implements FlowBizDocFiles
{
    public function read(string $path): array
    {
        if ($path === '' || !is_file($path)) {
            return [];
        }
        $raw = json_decode((string) file_get_contents($path), true);

        return is_array($raw) ? $raw : [];
    }

    public function putContents(string $path, string $json): bool
    {
        return file_put_contents($path, $json, LOCK_EX) !== false;
    }
}

final class FlowBizDocFilesOff implements FlowBizDocFiles
{
    public function read(string $path): array
    {
        unset($path);

        return [];
    }

    public function putContents(string $path, string $json): bool
    {
        unset($path, $json);

        return false;
    }
}

final class FlowBizDocRemoteOff implements FlowBizDocRemote
{
    public function notify(string $channel, array $payload): array
    {
        unset($channel, $payload);

        return ['off' => true, 'sent' => false];
    }
}

function flow_biz_doc_files(): FlowBizDocFiles
{
    $injected = $GLOBALS['_FLOW_BIZ_DOC_FILES'] ?? null;
    if ($injected instanceof FlowBizDocFiles) {
        return $injected;
    }

    return new FlowBizDocFilesLive();
}

function flow_biz_doc_remote(): FlowBizDocRemote
{
    $injected = $GLOBALS['_FLOW_BIZ_DOC_REMOTE'] ?? null;
    if ($injected instanceof FlowBizDocRemote && !($injected instanceof FlowBizDocRemoteOff)) {
        if (getenv('FLOW_ISOLATION') === '1' || (function_exists('flow_isolation_active') && flow_isolation_active())) {
            return new FlowBizDocRemoteOff();
        }
    }
    if ($injected instanceof FlowBizDocRemote) {
        return $injected;
    }

    return new FlowBizDocRemoteOff();
}
