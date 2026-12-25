<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Tunna läsningar mot kontakter och ordrar. Bokningar äger inte deras SQL.
 */
function flow_booking_load_contacts_copies(): void
{
    $file = dirname(__DIR__) . '/contacts_copies.php';
    if (!function_exists('flow_contacts_copies_hold') && is_file($file)) {
        require_once $file;
    }
}

function flow_booking_contacts_hold_copy(): bool
{
    flow_booking_load_contacts_copies();

    return function_exists('flow_contacts_copies_hold')
        && flow_contacts_copies_hold()
        && function_exists('flow_contacts_copies_placeholder_customer');
}

/** @return array<string, mixed> */
function flow_booking_customer_for_contact(FlowStore $store, string $contactId): array
{
    flow_booking_load_contacts_copies();
    if (!function_exists('flow_customer_for_contact')) {
        require_once dirname(__DIR__) . '/customers_contact_key.php';
    }

    return flow_customer_for_contact($store, $contactId);
}

function flow_booking_reminder_contact(FlowStore $store, int $reminderId): string
{
    if ($reminderId <= 0) {
        return '';
    }
    $row = $store->getReminder($reminderId);
    if (!is_array($row)) {
        return '';
    }

    return trim((string) ($row['contact_id'] ?? ''));
}

/** @param array<string, mixed> $row */
function flow_booking_order_sync_time(array $row): void
{
    if (function_exists('flow_ordrar_sync_bokad_tid_from_booking')) {
        flow_ordrar_sync_bokad_tid_from_booking($row);
    }
}

/** @param array<string, mixed> $row */
function flow_booking_order_clear_time(array $row): void
{
    if (function_exists('flow_ordrar_clear_bokad_tid_from_booking')) {
        flow_ordrar_clear_bokad_tid_from_booking($row);
    }
}
