<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Utbytbar Graph-klient för kalendern. I produktion är standard den
 * befintliga klienten, så läsning och synk beter sig som tidigare.
 * Av väljs med FLOW_CALENDAR_INTEGRATIONS=off, med FLOW_ISOLATION=1,
 * när isoleringens runtime är aktiv, eller när skriptet är ett test.
 * FLOW_CALENDAR_INTEGRATIONS=live går inte före den spärren.
 * En injicerad adapter i $GLOBALS vinner. En anropbar HTTP-mock
 * (_FLOW_GRAPH_HTTP) går före av-läget så att tester träffar stubben.
 * Ingen kundpost, inget mejl och inget SMS skickas härifrån.
 */

interface FlowCalendarGraph
{
    /**
     * @param array<string, mixed>|null $body
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, ?array $body = null, array $headers = []): array;

    /** @param array<string, mixed> $row */
    public function upsertEvent(string $email, array $row): bool;

    public function canPatchEventDetails(): bool;

    /** @param array<string, mixed> $row */
    public function patchEventDetails(string $email, string $eventId, array $row): bool;

    public function canSyncBooking(): bool;

    /** @param array<string, mixed> $row */
    public function syncBooking(array $row, ?string $keepEmail = null): void;
}

final class FlowCalendarGraphOff implements FlowCalendarGraph
{
    public function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        unset($method, $path, $body, $headers);

        return ['code' => 0, 'body' => null, 'off' => true, 'sent' => false];
    }

    public function upsertEvent(string $email, array $row): bool
    {
        unset($email, $row);

        return false;
    }

    public function canPatchEventDetails(): bool
    {
        return false;
    }

    public function patchEventDetails(string $email, string $eventId, array $row): bool
    {
        unset($email, $eventId, $row);

        return false;
    }

    public function canSyncBooking(): bool
    {
        return false;
    }

    public function syncBooking(array $row, ?string $keepEmail = null): void
    {
        unset($row, $keepEmail);
    }
}

final class FlowCalendarGraphLive implements FlowCalendarGraph
{
    private function transportOpen(): bool
    {
        if (flow_calendar_graph_mocked()) {
            return true;
        }

        return !flow_calendar_graph_locked();
    }

    public function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        if (!$this->transportOpen()) {
            unset($method, $path, $body, $headers);

            return ['code' => 0, 'body' => null, 'off' => true, 'sent' => false];
        }
        if (!function_exists('flow_graph_api')) {
            return ['code' => 0, 'body' => null];
        }
        $res = flow_graph_api($method, $path, $body, $headers);

        return is_array($res) ? $res : ['code' => 0, 'body' => null];
    }

    public function upsertEvent(string $email, array $row): bool
    {
        if (!$this->transportOpen()) {
            unset($email, $row);

            return false;
        }

        return function_exists('flow_gp_upsert_event') && flow_gp_upsert_event($email, $row);
    }

    public function canPatchEventDetails(): bool
    {
        if (!$this->transportOpen()) {
            return false;
        }

        return function_exists('flow_gp_patch_event_details');
    }

    public function patchEventDetails(string $email, string $eventId, array $row): bool
    {
        if (!$this->canPatchEventDetails()) {
            return false;
        }

        return flow_gp_patch_event_details($email, $eventId, $row);
    }

    public function canSyncBooking(): bool
    {
        if (!$this->transportOpen()) {
            return false;
        }

        return function_exists('flow_gp_sync_booking');
    }

    public function syncBooking(array $row, ?string $keepEmail = null): void
    {
        if (!$this->canSyncBooking()) {
            return;
        }
        flow_gp_sync_booking($row, $keepEmail);
    }
}

function flow_calendar_graph_mocked(): bool
{
    return isset($GLOBALS['_FLOW_GRAPH_HTTP']) && is_callable($GLOBALS['_FLOW_GRAPH_HTTP']);
}

/** Samma skriptregel som flow_integration_script_is_test. */
function flow_calendar_script_is_test(): bool
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($script !== '' && !str_starts_with($script, '/')) {
        $cwd = str_replace('\\', '/', (string) getcwd());
        if ($cwd !== '') {
            $script = rtrim($cwd, '/') . '/' . $script;
        }
    }

    return preg_match('#(?:^|/)tests/[^/]+_test\.php$#', $script) === 1;
}

/**
 * Test, FLOW_ISOLATION=1 och isoleringens runtime låser klienten.
 * live och tomt läge blir av. Samma regel som flow_integration_locked.
 */
function flow_calendar_graph_locked(): bool
{
    if (getenv('FLOW_ISOLATION') === '1') {
        return true;
    }
    if (function_exists('flow_isolation_active') && flow_isolation_active()) {
        return true;
    }

    return flow_calendar_script_is_test();
}

function flow_calendar_graph(): FlowCalendarGraph
{
    $injected = $GLOBALS['_FLOW_CALENDAR_GRAPH'] ?? null;
    if ($injected instanceof FlowCalendarGraph) {
        return $injected;
    }
    if (flow_calendar_graph_mocked()) {
        return new FlowCalendarGraphLive();
    }
    if (getenv('FLOW_CALENDAR_INTEGRATIONS') === 'off' || flow_calendar_graph_locked()) {
        return new FlowCalendarGraphOff();
    }

    return new FlowCalendarGraphLive();
}
