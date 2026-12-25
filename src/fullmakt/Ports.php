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
 * Utbytbara portar för fullmaktens yttre anrop: orderuppslag, notis och mejl.
 * Standard är live, samma väg som tidigare. off och test skickar inget.
 * FLOW_ISOLATION och injicerad port stänger av yttre anrop.
 */

interface FullmaktOrderLookup
{
    public function anlaggningsId(string $token): string;

    /** @return list<array<string, mixed>> */
    public function medParties(string $token): array;

    /**
     * Orderns nuvarande parter (huvudsökande och medsökande) för fullmaktens token.
     * Null när ordern inte hittas.
     *
     * @return array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>}|null
     */
    public function partyBundle(string $token): ?array;
}

final class FullmaktOffOrderLookup implements FullmaktOrderLookup
{
    public function anlaggningsId(string $token): string
    {
        unset($token);

        return '';
    }

    public function medParties(string $token): array
    {
        unset($token);

        return [];
    }

    public function partyBundle(string $token): ?array
    {
        unset($token);

        return null;
    }
}

interface FullmaktNotifier
{
    public function allowsExternal(): bool;
}

final class FullmaktLiveNotifier implements FullmaktNotifier
{
    public function allowsExternal(): bool
    {
        return true;
    }
}

final class FullmaktOffNotifier implements FullmaktNotifier
{
    public function allowsExternal(): bool
    {
        return false;
    }
}

interface FullmaktMailPort
{
    /**
     * @param array<string, mixed> $message
     * @return array{ok:bool,path:string,error:?string,id:string}
     */
    public function dispatch(array $message): array;
}

final class FullmaktOffMailPort implements FullmaktMailPort
{
    public function dispatch(array $message): array
    {
        unset($message);

        return ['ok' => false, 'path' => '', 'error' => 'E-post är avstängd.', 'id' => ''];
    }
}

function flow_fullmakt_external_off(): bool
{
    if (getenv('FLOW_ISOLATION') === '1') {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }
    $forced = $GLOBALS['_FLOW_FULLMAKT_INTEGRATIONS'] ?? null;
    if ($forced === 'off' || $forced === 'test') {
        return true;
    }
    if (!function_exists('flow_config')) {
        return false;
    }
    try {
        $cfg = flow_config();
    } catch (Throwable) {
        return false;
    }
    $block = is_array($cfg['fullmakt'] ?? null) ? $cfg['fullmakt'] : [];
    $provider = trim((string) ($block['integrations'] ?? 'live'));

    return $provider === 'off' || $provider === 'test';
}

function flow_fullmakt_notifier(): FullmaktNotifier
{
    $injected = $GLOBALS['_FLOW_FULLMAKT_NOTIFIER'] ?? null;
    if ($injected instanceof FullmaktNotifier) {
        return $injected;
    }
    if (flow_fullmakt_external_off()) {
        return new FullmaktOffNotifier();
    }

    return new FullmaktLiveNotifier();
}
