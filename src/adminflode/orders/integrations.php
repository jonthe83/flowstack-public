<?php

declare(strict_types=1);

require_once __DIR__ . '/../../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/../ordrar_parts.php';

/**
 * Utbytbar koppling för ordrar. Standard är av: inget nät, inget utskick,
 * ingen skrivning utanför processen. Live väljs med FLOW_ORDERS_INTEGRATIONS=live
 * eller genom att sätta adaptern i $GLOBALS.
 */

interface AfOrdersFortnox
{
    /** @param array<string, mixed> $row @return array<string, mixed> */
    public function createInvoiceFromOrder(string $number, array $row): array;
}

interface AfOrdersWix
{
    /** @param array<string, mixed> $order @return array<string, mixed> */
    public function pushOrder(array $order): array;
}

interface AfOrdersSms
{
    /** @return array<string, mixed> */
    public function send(string $to, string $text, ?string $company = null): array;
}

interface AfOrdersMail
{
    /** @param array<string, mixed> $message @return array<string, mixed> */
    public function send(array $message): array;
}

interface AfOrdersEllevio
{
    /** @param array<string, mixed> $order @return array<string, mixed> */
    public function startFullmakt(array $order): array;
}

final class AfOrdersFortnoxOff implements AfOrdersFortnox
{
    public function createInvoiceFromOrder(string $number, array $row): array
    {
        return ['off' => true, 'number' => $number, 'sent' => false];
    }
}

final class AfOrdersWixOff implements AfOrdersWix
{
    public function pushOrder(array $order): array
    {
        return ['off' => true, 'sent' => false];
    }
}

final class AfOrdersSmsOff implements AfOrdersSms
{
    public function send(string $to, string $text, ?string $company = null): array
    {
        return ['off' => true, 'sent' => false];
    }
}

final class AfOrdersMailOff implements AfOrdersMail
{
    public function send(array $message): array
    {
        return ['off' => true, 'sent' => false];
    }
}

final class AfOrdersEllevioOff implements AfOrdersEllevio
{
    public function startFullmakt(array $order): array
    {
        return ['off' => true, 'sent' => false];
    }
}

final class AfOrdersFortnoxLive implements AfOrdersFortnox
{
    public function createInvoiceFromOrder(string $number, array $row): array
    {
        // Flow har sin version av systerfunktionen fortnox_api_for via delen ordrar_functions (laddas av kunder/flow/ordrar.php).
        // Saknas funktionen kastar sibling_call RuntimeException (stängt, ingen reserv till kärnans
        // ordrar_fortnox.php, som skiljer sig från Flows).
        $made = af_ordrar_sibling_call('fortnox_api_for', $row)->createInvoiceFromOrder($number);

        return is_array($made) ? $made : [];
    }
}

function af_orders_integrations_live(): bool
{
    return getenv('FLOW_ORDERS_INTEGRATIONS') === 'live';
}

function af_orders_fortnox(): AfOrdersFortnox
{
    $injected = $GLOBALS['_FLOW_ORDERS_FORTNOX'] ?? null;
    if ($injected instanceof AfOrdersFortnox) {
        return $injected;
    }
    // Live bara när kunden har delen orders_live (standard av: kärnan kör aldrig Fortnox live).
    if (af_ordrar_orders_live() && af_orders_integrations_live()) {
        return new AfOrdersFortnoxLive();
    }

    return new AfOrdersFortnoxOff();
}

function af_orders_wix(): AfOrdersWix
{
    $injected = $GLOBALS['_FLOW_ORDERS_WIX'] ?? null;

    return $injected instanceof AfOrdersWix ? $injected : new AfOrdersWixOff();
}

function af_orders_sms(): AfOrdersSms
{
    $injected = $GLOBALS['_FLOW_ORDERS_SMS'] ?? null;

    return $injected instanceof AfOrdersSms ? $injected : new AfOrdersSmsOff();
}

function af_orders_mail(): AfOrdersMail
{
    $injected = $GLOBALS['_FLOW_ORDERS_MAIL'] ?? null;

    return $injected instanceof AfOrdersMail ? $injected : new AfOrdersMailOff();
}

function af_orders_ellevio(): AfOrdersEllevio
{
    $injected = $GLOBALS['_FLOW_ORDERS_ELLEVIO'] ?? null;

    return $injected instanceof AfOrdersEllevio ? $injected : new AfOrdersEllevioOff();
}
