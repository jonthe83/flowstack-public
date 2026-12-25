<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Tunt anrop in i påminnelser. Inkorgen läser tråd-id och papperskorg,
 * och skriver inte påminnelsernas egna tabeller.
 */
function flow_inbox_reminder_thread_from_note(string $note): string
{
    if (!function_exists('flow_reminder_thread_from_text')) {
        return '';
    }

    return flow_reminder_thread_from_text($note);
}

/** @param array<string, mixed> $row */
function flow_inbox_reminder_is_trashed(array $row): bool
{
    return function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($row);
}
