<?php

declare(strict_types=1);

/**
 * Kontaktvyn per kund: tom vy, postadress, uppslag, länkad kontakt och cache.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @return array{linked:bool,missing:bool,id:string,name:string,email:string,phone:string,street:string,postal:string,postal_fmt:string,city:string,display:string}
 */
function flow_contacts_sole_empty_view(): array
{
    return [
        'linked' => false,
        'missing' => false,
        'id' => '',
        'name' => '',
        'email' => '',
        'phone' => '',
        'street' => '',
        'postal' => '',
        'postal_fmt' => '',
        'city' => '',
        'display' => '',
    ];
}

function flow_contacts_sole_postal_fmt(string $postal): string
{
    $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : preg_replace('/\D+/', '', $postal) ?? '';
    if (strlen($postal) !== 5) {
        return $postal;
    }

    return substr($postal, 0, 3) . ' ' . substr($postal, 3);
}

/**
 * Flaggan av: null, och anroparen använder kopian.
 * Flaggan på: kontakten hämtas med get($id). Saknas id eller raden
 * lämnas kopian, med missing så paint kan flagga länken utan att tömma fält.
 *
 * @param array<string, mixed> $row
 * @return array{linked:bool,missing:bool,id:string,name:string,email:string,phone:string,street:string,postal:string,postal_fmt:string,city:string,display:string}|null
 */
function flow_contacts_sole_view_for(array $row): ?array
{
    $started = microtime(true);
    $view = flow_contacts_sole_view_for_uncached($row);
    if (function_exists('flow_timing_add')) {
        flow_timing_add('sole_view', microtime(true) - $started);
    }

    return $view;
}

/**
 * @param array<string, mixed> $row
 * @return array{linked:bool,missing:bool,id:string,name:string,email:string,phone:string,street:string,postal:string,postal_fmt:string,city:string,display:string}|null
 */
function flow_contacts_sole_view_for_uncached(array $row): ?array
{
    if (!flow_contacts_sole()) {
        return null;
    }
    $id = trim((string) ($row['contact_id'] ?? ''));
    $contact = flow_contacts_sole_linked_contact($id);
    if (!is_array($contact)) {
        $view = flow_contacts_sole_unlinked_view($row);
        $view['missing'] = true;

        return $view;
    }

    $view = flow_contacts_sole_view_from_contact($contact);
    $view['name'] = flow_contacts_sole_resolve_display_name(
        $contact,
        (string) $view['name'],
        flow_contacts_sole_row_stored_names($row),
        array_merge([(string) $view['email']], flow_contacts_sole_row_emails($row)),
        false,
        $id
    );

    return $view;
}

/**
 * En rad. get($id) läser inte hela registret.
 *
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_linked_contact(string $id): ?array
{
    $id = trim($id);
    if ($id === '') {
        return null;
    }
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) && array_key_exists($id, $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        $cached = $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id];

        return is_array($cached) ? $cached : null;
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_GETS'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_GETS'] ?? 0) + 1;
    $contact = null;
    if (function_exists('flow_kontakt_get')) {
        $got = flow_kontakt_get($id);
        $contact = is_array($got) ? $got : null;
    } elseif (function_exists('flow_reminder_linked_contact')) {
        $got = flow_reminder_linked_contact(['contact_id' => $id]);
        $contact = is_array($got) ? $got : null;
    }
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'] = [];
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id] = $contact;

    return $contact;
}

/**
 * Glöm en cachad kontakt efter en skrivning, så paint i samma request
 * läser det nya värdet. null eller tom sträng tömmer hela cachen,
 * även ordernamn per bokning.
 */
function flow_contacts_sole_cache_forget(?string $id = null): void
{
    unset(
        $GLOBALS['_FLOW_KONTAKTER_MEM'],
        $GLOBALS['_FLOW_KONTAKTER_MEM_KEY'],
        $GLOBALS['_FLOW_CONTACTS_SOLE_PARTY'],
        $GLOBALS['_FLOW_SHOWN_CUSTOMER'],
        $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'],
        $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_INDEX'],
        $GLOBALS['_FLOW_REMINDER_PRELOADED']
    );
    flow_contacts_sole_booking_order_cache_forget($id);
    if ($id === null || trim($id) === '') {
        unset(
            $GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'],
            $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'],
            $GLOBALS['_FLOW_BOOKING_SIBLING_MAP']
        );

        return;
    }
    $id = trim($id);
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'])) {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_CACHE'][$id]);
    }
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'])) {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id]);
    }
}

/**
 * Glöm cachade orderrader för en bokning. null eller tom sträng tömmer
 * hela requesten. Samma nyckel som de andra sole-cacharna: contact_id.
 */
function flow_contacts_sole_booking_order_cache_forget(?string $id = null): void
{
    if ($id === null || trim($id) === '') {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER']);

        return;
    }
    $id = trim($id);
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'])) {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'][$id]);
    }
}
