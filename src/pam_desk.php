<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/kontakt_modules.php'; // laddar även kundkort.php

/**
 * Skrivbordets högerpanel. Anropas bara med intent=side, inte när listan ritas.
 * Läser kontakt, bokning och en rad i inkorg_list. Rör inte Inkorg-koden.
 */

function flow_pam_desk_pin(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    if ($id <= 0 || !function_exists('flow_reminder_shown_customer')) {
        return '';
    }
    $view = flow_reminder_shown_customer($row);
    $href = function_exists('flow_reminders_url') ? flow_reminders_url(['open' => $id]) : '#';
    $phone = trim((string) ($view['phone'] ?? ''));
    $call = function_exists('flow_reminder_call_link') ? flow_reminder_call_link($phone, !empty($row['completed_at'])) : '';
    $face = function_exists('flow_reminder_desk_face_html') ? flow_reminder_desk_face_html($row) : '';

    return '<li class="pam-desk-pin is-selected" data-desk-pin="' . $id . '">'
        . '<span class="pam-desk-pin-mark" aria-hidden="true"></span>'
        . '<a class="pam-desk-pin-main" href="' . e($href) . '">'
        . $face
        . '</a>'
        . $call
        . '</li>';
}

function flow_pam_side_payload(FlowStore $store): array
{
    $id = function_exists('flow_reminder_open_id') ? flow_reminder_open_id() : (int) ($_GET['open'] ?? 0);
    if (function_exists('flow_release_session') && session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
        flow_release_session();
    }
    if ($id <= 0) {
        return ['ok' => true, 'id' => 0, 'html' => '<p class="pam-side-empty">Öppna en påminnelse.</p>'];
    }
    $row = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : null;
    if (!is_array($row) || (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($row))) {
        return ['ok' => false, 'id' => $id, 'html' => ''];
    }
    if (function_exists('flow_reminder_preload_contacts')) {
        flow_reminder_preload_contacts([$row]);
    }
    $view = function_exists('flow_reminder_shown_customer') ? flow_reminder_shown_customer($row) : [];
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    // Radens egna uppgifter används bara där Kontakter saknar fältet.
    $postal = trim((string) ($view['postal'] ?? ''));
    $city = trim((string) ($view['city'] ?? ''));
    $place = trim($postal . ' ' . $city);
    $street = trim((string) ($view['street'] ?? ''));
    $address = $street !== '' && $place !== '' ? $street . ', ' . $place : ($street !== '' ? $street : $place);
    $fallback = [
        'name' => trim((string) ($view['name'] ?? '')),
        'address' => $address,
        'phone' => trim((string) ($view['phone'] ?? '')),
        'email' => trim((string) ($view['email'] ?? '')),
    ];
    $contactHref = $contactId !== '' && function_exists('flow_kontakt_page_url') ? flow_kontakt_page_url($contactId) : '';

    // Bara det gemensamma kundblocket (src/kundkort.php). Taggar, ansvarig, boka tid och radera ligger kvar i huvudvyn.
    $html = flow_kundkort_block(
        $store->pdo(),
        $contactId,
        $fallback,
        ['contact_href' => $contactHref, 'skip' => ['paminnelser' => (string) $id]]
    );

    return ['ok' => true, 'id' => $id, 'html' => $html];
}
