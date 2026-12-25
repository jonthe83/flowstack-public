<?php

declare(strict_types=1);

/**
 * Målning av bokning och påminnelse från kontakten.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kalenderns kundfält. Flaggan av lämnar raden. Flaggan på läser den länkade
 * kontakten. Ett riktigt kontaktnamn vinner över order och påminnelse.
 * Saknas det används namnet på ordern eller påminnelsen med samma booking_id.
 * En bokning utan länk lämnas, och kopian står kvar när ingen reserv finns.
 * Skriver inte och gissar inte på namn.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_paint_booking(array $row): array
{
    // Möte utan kontakt: mötesrubriken (heading) visas där namnet annars står (#1120). En kontakt vinner alltid.
    $heading = trim((string) ($row['heading'] ?? ''));
    if (!flow_contacts_sole()) {
        if ($heading !== '' && trim((string) ($row['customer_name'] ?? '')) === '') {
            $row['customer_name'] = $heading;
        }

        return $row;
    }
    $choice = flow_contacts_sole_booking_name_choice($row);
    $picked = is_array($choice['picked'] ?? null) ? $choice['picked'] : null;
    if ($picked === null) {
        if ($heading !== '' && trim((string) ($row['customer_name'] ?? '')) === '') {
            $row['customer_name'] = $heading;
        }
        $row['contact_link_missing'] = true;

        return $row;
    }
    unset($row['contact_link_missing']);
    $view = is_array($picked['view'] ?? null) ? $picked['view'] : [];
    $blank = flow_contacts_strict();
    $path = (string) ($choice['path'] ?? 'none');
    $name = ($path === 'contact' || $path === 'linked_order' || $path === 'linked_reminder' || $path === 'candidate')
        ? (string) ($choice['name'] ?? '')
        : (string) ($view['name'] ?? '');
    flow_contacts_sole_paint_keep($row, 'customer_name', $name, $blank, $row, 'booking');
    flow_contacts_sole_paint_keep($row, 'email', (string) ($view['email'] ?? ''), $blank, $row, 'booking');
    flow_contacts_sole_paint_keep($row, 'phone', (string) ($view['phone'] ?? ''), $blank, $row, 'booking');
    $regionLabel = trim((string) ($view['region_label'] ?? ''));
    flow_contacts_sole_paint_keep($row, 'address', $regionLabel !== '' ? $regionLabel : (string) ($view['display'] ?? ''), $blank || $regionLabel !== '', $row, 'booking');

    return $row;
}

/**
 * Påminnelsens visning. Flaggan av lämnar raden. Flaggan på och en hittad
 * kontakt målar namn, adress, telefon och e-post. Tomma fält och en saknad
 * länk lämnar kopian. Skriver inte.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_paint_reminder(array $row): array
{
    $view = flow_contacts_sole_view_for($row);
    if ($view === null) {
        return $row;
    }
    if (empty($view['linked'])) {
        $row['contact_link_missing'] = true;

        return $row;
    }
    unset($row['contact_link_missing']);
    $blank = flow_contacts_strict();
    flow_contacts_sole_paint_keep($row, 'customer_name', $view['name'], $blank, $row, 'reminder');
    flow_contacts_sole_paint_keep($row, 'email', $view['email'], $blank, $row, 'reminder');
    flow_contacts_sole_paint_keep($row, 'phone', $view['phone'], $blank, $row, 'reminder');
    $regionLabel = trim((string) ($view['region_label'] ?? ''));
    if ($regionLabel !== '') {
        flow_contacts_sole_paint_keep($row, 'address', $regionLabel, true, $row, 'reminder');
        flow_contacts_sole_paint_keep($row, 'ort', $regionLabel, true, $row, 'reminder');
        flow_contacts_sole_paint_keep($row, 'postal', '', true, $row, 'reminder');
    } else {
        flow_contacts_sole_paint_keep($row, 'address', $view['display'], $blank, $row, 'reminder');
        flow_contacts_sole_paint_keep($row, 'ort', $view['city'], $blank, $row, 'reminder');
        flow_contacts_sole_paint_keep($row, 'postal', $view['postal'], $blank, $row, 'reminder');
    }

    return $row;
}
