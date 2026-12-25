<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SMS, mejl, Wix och kalender/Graph som bokningar anropar.
 * Standard är av (inget nät, inget utskick). Appen sätter live i bootstrap.
 * Satt FLOW_ISOLATION, även yes och 0, och isoleringens runtime låser porten.
 * Live vägrar själv då, så new FlowBookingPortsLive() inte anropar utskick.
 * En injicerad port som inte är live får ligga kvar. Tester utan isolering
 * använder samma live-flagga som förut, så teststämpeln i kalendersynken består.
 */
interface FlowBookingPorts
{
    /** @param array<string, mixed> $row */
    public function webhook(FlowStore $store, string $event, array $row): void;

    /** @param array<string, mixed> $row */
    public function syncCalendar(FlowStore $store, array $row): void;

    /** @param array<string, mixed> $row */
    public function queueMoveMail(int $id, string $startsAt, array $row): void;

    /** @return array<string, mixed> */
    public function graphGet(string $path): array;

    /** @param array<string, mixed> $opts
     *  @return array<string, mixed>
     */
    public function sendMail(array $opts): array;

    /** @param array<string, mixed> $opts
     *  @return array<string, mixed>
     */
    public function sendSms(string $to, string $text, ?string $company, ?string $from, array $opts): array;

    /** @return array<string, mixed>|null */
    public function wixOrder(string $company, string $number): ?array;
}

final class FlowBookingPortsOff implements FlowBookingPorts
{
    public function webhook(FlowStore $store, string $event, array $row): void
    {
        unset($store, $event, $row);
    }

    public function syncCalendar(FlowStore $store, array $row): void
    {
        unset($store, $row);
    }

    public function queueMoveMail(int $id, string $startsAt, array $row): void
    {
        unset($id, $startsAt, $row);
    }

    public function graphGet(string $path): array
    {
        unset($path);

        return ['ok' => false, 'code' => 0, 'skipped' => true, 'reason' => 'off'];
    }

    public function sendMail(array $opts): array
    {
        unset($opts);

        return ['sent' => false, 'skipped' => true, 'error' => null, 'reason' => 'off'];
    }

    public function sendSms(string $to, string $text, ?string $company, ?string $from, array $opts): array
    {
        unset($to, $text, $company, $from, $opts);

        return ['sent' => false, 'skipped' => true, 'error' => null, 'reason' => 'off'];
    }

    public function wixOrder(string $company, string $number): ?array
    {
        unset($company, $number);

        return null;
    }
}

final class FlowBookingPortsLive implements FlowBookingPorts
{
    public function webhook(FlowStore $store, string $event, array $row): void
    {
        if (flow_booking_ports_locked()) {
            unset($store, $event, $row);

            return;
        }
        if (function_exists('flow_fire_webhook') && function_exists('flow_booking_payload')) {
            flow_fire_webhook($store, $event, flow_booking_payload($row));
        }
    }

    public function syncCalendar(FlowStore $store, array $row): void
    {
        if (flow_booking_ports_locked()) {
            unset($store, $row);

            return;
        }
        if (function_exists('flow_calendar_sync_outlook')) {
            flow_calendar_sync_outlook($store, $row);
        }
    }

    public function queueMoveMail(int $id, string $startsAt, array $row): void
    {
        if (flow_booking_ports_locked()) {
            unset($id, $startsAt, $row);

            return;
        }
        if (function_exists('flow_booking_mark_move_mail')) {
            flow_booking_mark_move_mail($id, $startsAt, $row);
        }
    }

    public function graphGet(string $path): array
    {
        if (flow_booking_ports_locked() || !function_exists('flow_graph_api')) {
            unset($path);

            return ['ok' => false, 'code' => 0, 'skipped' => true, 'reason' => 'off'];
        }

        return flow_graph_api('GET', $path);
    }

    public function sendMail(array $opts): array
    {
        if (flow_booking_ports_locked() || !function_exists('flow_system_mail_send')) {
            unset($opts);

            return ['sent' => false, 'skipped' => true, 'error' => null, 'reason' => 'off'];
        }

        return flow_system_mail_send($opts);
    }

    public function sendSms(string $to, string $text, ?string $company, ?string $from, array $opts): array
    {
        if (flow_booking_ports_locked() || !function_exists('flow_sms_send')) {
            unset($to, $text, $company, $from, $opts);

            return ['sent' => false, 'skipped' => true, 'error' => null, 'reason' => 'off'];
        }

        return flow_sms_send($to, $text, $company, $from, $opts);
    }

    public function wixOrder(string $company, string $number): ?array
    {
        if (flow_booking_ports_locked() || !function_exists('flow_webshop_wix_lookup_number')) {
            unset($company, $number);

            return null;
        }

        return flow_webshop_wix_lookup_number($company, $number);
    }
}

function flow_booking_env_present(string $name): bool
{
    $value = getenv($name);

    return is_string($value) && trim($value) !== '';
}

/**
 * Satt FLOW_ISOLATION och isoleringens runtime. Inte vanliga testskript:
 * de ska fortfarande nå live-flaggan från bootstrap.
 */
function flow_booking_ports_locked(): bool
{
    if (flow_booking_env_present('FLOW_ISOLATION')) {
        return true;
    }

    return function_exists('flow_isolation_active') && flow_isolation_active();
}

function flow_booking_ports(): FlowBookingPorts
{
    $set = $GLOBALS['_FLOW_BOOKING_PORTS'] ?? null;
    if (flow_booking_ports_locked()) {
        if ($set instanceof FlowBookingPorts && !($set instanceof FlowBookingPortsLive)) {
            return $set;
        }

        return new FlowBookingPortsOff();
    }
    if ($set instanceof FlowBookingPorts) {
        return $set;
    }
    $mode = getenv('FLOW_BOOKING_INTEGRATIONS');
    if ($mode === 'live' || !empty($GLOBALS['_FLOW_BOOKING_PORTS_LIVE'])) {
        $ports = new FlowBookingPortsLive();
    } else {
        $ports = new FlowBookingPortsOff();
    }
    $GLOBALS['_FLOW_BOOKING_PORTS'] = $ports;

    return $ports;
}

function flow_booking_ports_use(FlowBookingPorts $ports): void
{
    $GLOBALS['_FLOW_BOOKING_PORTS'] = $ports;
}
