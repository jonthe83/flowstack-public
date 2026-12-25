<?php

declare(strict_types=1);

/**
 * Inkorgens kontaktvy: godkänn kontakt, import, vy, panel och synkspar.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_contacts_sole_view_has_customer(array $view): bool
{
    foreach (['email', 'phone', 'street', 'city', 'postal'] as $key) {
        if (trim((string) ($view[$key] ?? '')) !== '') {
            return true;
        }
    }

    return false;
}

/**
 * Första kontakten som har e-post, telefon eller adress. En namnrad utan de
 * fälten behålls bara när ingen senare kandidat har dem.
 *
 * @param list<string> $ids
 * @param array{emails?:list<string>,phones?:list<string>,internal_sender?:bool} $signals
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_inbox_accept_contact(array $ids, bool $internal, array $signals): ?array
{
    $hollow = null;
    foreach ($ids as $id) {
        $id = trim($id);
        if ($id === '' || !function_exists('flow_kontakt_get')) {
            continue;
        }
        $found = flow_kontakt_get($id);
        if (!is_array($found)) {
            continue;
        }
        if (function_exists('flow_contacts_inbox_contact_is_internal') && flow_contacts_inbox_contact_is_internal($found)) {
            continue;
        }
        if ($internal && function_exists('flow_contacts_inbox_contact_matches') && !flow_contacts_inbox_contact_matches($found, $signals)) {
            continue;
        }
        $view = flow_contacts_sole_view_from_contact($found);
        if (flow_contacts_sole_view_has_customer($view)) {
            return $found;
        }
        if ($hollow === null) {
            $hollow = $found;
        }
    }

    return $hollow;
}

/**
 * contact_id på Help Scout-arkivet för samma konversation. Läser bara.
 *
 * @param array<string, mixed> $thread
 * @return list<string>
 */
function flow_contacts_sole_inbox_import_contact_ids(array $thread): array
{
    if (!function_exists('flow_hs_import_index_stream') || !function_exists('flow_hs_import_thread_key')) {
        return [];
    }
    $want = [];
    $keys = [];
    $addDigits = static function (string $raw) use (&$want, &$keys): void {
        if (preg_match('/^(?:hs-|#)?(\d+)$/i', trim($raw), $m) !== 1) {
            return;
        }
        $want[$m[1]] = true;
        $keys[flow_hs_import_thread_key($m[1])] = true;
    };
    $addDigits((string) ($thread['id'] ?? ''));
    $hsi = trim((string) ($thread['hsi_id'] ?? ''));
    if (preg_match('/^hsi-[a-f0-9]{16}$/', $hsi) === 1) {
        $keys[$hsi] = true;
    }
    $hs = is_array($thread['hs'] ?? null) ? $thread['hs'] : [];
    $addDigits((string) ($hs['id'] ?? ''));
    $addDigits((string) ($hs['number'] ?? ''));
    $addDigits((string) ($thread['hs_conversation_id'] ?? ''));
    if ($keys === [] && $want === []) {
        return [];
    }
    $direct = [];
    if (function_exists('flow_hs_import_read_conv')) {
        foreach (array_keys($keys) as $key) {
            $conv = flow_hs_import_read_conv($key);
            if (!is_array($conv)) {
                continue;
            }
            $cid = trim((string) ($conv['contact_id'] ?? ''));
            if ($cid === '' && is_array($conv['meta'] ?? null)) {
                $cid = trim((string) ($conv['meta']['contact_id'] ?? ''));
            }
            if ($cid !== '' && !in_array($cid, $direct, true)) {
                $direct[] = $cid;
            }
        }
    }
    $picked = flow_contacts_sole_inbox_accept_contact($direct, false, ['emails' => [], 'phones' => []]);
    if (is_array($picked) && flow_contacts_sole_view_has_customer(flow_contacts_sole_view_from_contact($picked))) {
        return $direct;
    }
    $ids = [];
    $push = static function (string $id) use (&$ids): void {
        $id = trim($id);
        if ($id !== '' && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    };
    foreach (array_keys($keys) as $key) {
        $row = flow_hs_import_index_row_by_id((string) $key);
        if ($row !== []) {
            $push((string) ($row['contact_id'] ?? ''));
        }
    }
    // Hela arkivet läses bara när något ska letas upp på ärendenummer, och då rad för rad.
    foreach ($want === [] ? [] : flow_hs_import_index_stream() as $key => $row) {
        if (!is_array($row) || isset($keys[(string) $key])) {
            continue;
        }
        $convId = trim((string) ($row['hs_conversation_id'] ?? ''));
        $number = trim((string) ($row['hs_number'] ?? ''));
        if (($convId !== '' && isset($want[$convId])) || ($number !== '' && isset($want[$number]))) {
            $push((string) ($row['contact_id'] ?? ''));
        }
    }

    return $ids;
}

function flow_contacts_sole_inbox_reminder_contact_id(array $thread): string
{
    $tid = trim((string) ($thread['id'] ?? ''));
    if ($tid === '' || !function_exists('flow_contacts_inbox_reminder_contacts')) {
        return '';
    }
    $map = flow_contacts_inbox_reminder_contacts([$tid]);

    return trim((string) ($map[$tid] ?? ''));
}

/**
 * @param array<string, mixed> $thread
 * @return array{linked:bool,id:string,name:string,email:string,phone:string,street:string,postal:string,postal_fmt:string,city:string,display:string}
 */
function flow_contacts_sole_inbox_view(array $thread): array
{
    $view = flow_contacts_sole_empty_view();
    if (!flow_contacts_sole() || !function_exists('flow_kontakt_get')) {
        return $view;
    }
    $signals = function_exists('flow_contacts_inbox_thread_signals')
        ? flow_contacts_inbox_thread_signals($thread)
        : ['emails' => [], 'phones' => [], 'internal_sender' => false];
    $internal = !empty($signals['internal_sender']);
    $contact = null;
    $candidates = [];
    $threadId = trim((string) ($thread['contact_id'] ?? ''));
    if ($threadId !== '') {
        $candidates[] = $threadId;
    }
    if ($threadId !== '' && function_exists('flow_inkorg_contact_record')) {
        $inbox = flow_inkorg_contact_record($threadId);
        if (is_array($inbox)) {
            $central = trim((string) ($inbox['contact_id'] ?? ''));
            if ($central !== '' && !in_array($central, $candidates, true)) {
                $candidates[] = $central;
            }
        }
    }
    $found = flow_contacts_sole_inbox_accept_contact($candidates, $internal, $signals);
    if (is_array($found)) {
        $contact = $found;
        $view = flow_contacts_sole_view_from_contact($found);
    }
    if (!flow_contacts_sole_view_has_customer($view)) {
        $extra = flow_contacts_sole_inbox_import_contact_ids($thread);
        if ($threadId === '') {
            $remId = flow_contacts_sole_inbox_reminder_contact_id($thread);
            if ($remId !== '') {
                $extra[] = $remId;
            }
        }
        $better = flow_contacts_sole_inbox_accept_contact($extra, $internal, $signals);
        if (is_array($better)) {
            $betterView = flow_contacts_sole_view_from_contact($better);
            if (flow_contacts_sole_view_has_customer($betterView)) {
                $contact = $better;
                $view = $betterView;
            }
        }
    }
    if (!is_array($contact) && $internal && function_exists('flow_contacts_inbox_pick')) {
        $byEmail = function_exists('flow_contacts_inbox_by_email')
            ? flow_contacts_inbox_by_email($signals['emails'])
            : [];
        $byPhone = function_exists('flow_contacts_inbox_by_phone')
            ? flow_contacts_inbox_by_phone($signals['phones'])
            : [];
        $picked = flow_contacts_inbox_pick(null, $thread, $byEmail, $byPhone);
        if (is_array($picked)) {
            $contact = $picked;
            $view = flow_contacts_sole_view_from_contact($picked);
        }
    }
    if (!is_array($contact) && $internal) {
        return flow_contacts_sole_empty_view();
    }
    if (is_array($contact) && $internal) {
        return $view;
    }
    if (is_array($contact) && flow_contacts_sole_name_is_real((string) $view['name'], flow_contacts_sole_contact_emails($contact))) {
        return $view;
    }
    if (!empty($GLOBALS['_FLOW_CONTACTS_SOLE_INBOX_VIEW'])) {
        return $view;
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_INBOX_VIEW'] = true;
    try {
        $stored = [];
        $emails = [(string) $view['email']];
        $stored[] = trim((string) ($thread['customer_name'] ?? ''));
        $emails[] = trim((string) ($thread['customer_email'] ?? ''));
        $lead = is_array($thread['lead_customer'] ?? null) ? $thread['lead_customer'] : [];
        $stored[] = trim((string) ($lead['name'] ?? ''));
        $emails[] = trim((string) ($lead['email'] ?? ''));
        if (function_exists('flow_inkorg_party')) {
            $party = flow_inkorg_party($thread);
            $stored[] = trim((string) ($party['name'] ?? ''));
            $emails[] = trim((string) ($party['email'] ?? ''));
        }
        $rem = function_exists('flow_inkorg_thread_reminder') ? flow_inkorg_thread_reminder($thread) : null;
        if (is_array($rem)) {
            foreach (flow_contacts_sole_row_stored_names($rem) as $name) {
                $stored[] = $name;
            }
            foreach (flow_contacts_sole_row_emails($rem) as $email) {
                $emails[] = $email;
            }
            if (function_exists('flow_purchase_get')) {
                $order = flow_purchase_get((int) ($rem['id'] ?? 0));
                if (is_array($order)) {
                    foreach (flow_contacts_sole_row_stored_names($order) as $name) {
                        $stored[] = $name;
                    }
                    foreach (flow_contacts_sole_row_emails($order) as $email) {
                        $emails[] = $email;
                    }
                }
            }
        }
        $view['name'] = flow_contacts_sole_resolve_display_name(
            $contact,
            (string) $view['name'],
            $stored,
            $emails,
            true,
            (string) $view['id']
        );

        return $view;
    } finally {
        unset($GLOBALS['_FLOW_CONTACTS_SOLE_INBOX_VIEW']);
    }
}

/**
 * @param array<string, mixed> $thread
 * @return array<string, mixed>
 */
function flow_contacts_sole_inbox_panel(array $thread): array
{
    $view = flow_contacts_sole_inbox_view($thread);
    $internal = function_exists('flow_contacts_inbox_thread_signals')
        && !empty(flow_contacts_inbox_thread_signals($thread)['internal_sender']);
    if ($internal && $view['id'] === '') {
        return [
            'id' => '',
            'contact_id' => '',
            'sole' => true,
            'name' => '',
            'emails' => [],
            'mobile' => '',
            'address' => '',
            'town' => '',
            'notes' => '',
        ];
    }
    $notes = '';
    $inboxId = trim((string) ($thread['contact_id'] ?? ''));
    if ($inboxId !== '' && function_exists('flow_inkorg_contact_record')) {
        $inbox = flow_inkorg_contact_record($inboxId);
        if (is_array($inbox)) {
            $notes = trim((string) ($inbox['notes'] ?? ''));
            if ($view['id'] === '' && trim((string) ($inbox['contact_id'] ?? '')) !== '') {
                $central = flow_kontakt_get(trim((string) $inbox['contact_id']));
                if (is_array($central)) {
                    $fresh = flow_contacts_sole_view_from_contact($central);
                    $fresh['name'] = flow_contacts_sole_resolve_display_name(
                        $central,
                        (string) $fresh['name'],
                        [(string) $view['name']],
                        [(string) $fresh['email'], (string) $view['email']],
                        true,
                        (string) $fresh['id']
                    );
                    $view = $fresh;
                }
            }
        }
    }
    if ($internal && $view['id'] !== '' && $inboxId !== $view['id']) {
        $notes = '';
        $inboxId = $view['id'];
    }

    return [
        'id' => $inboxId,
        'contact_id' => $view['id'],
        'sole' => true,
        'name' => $view['name'],
        'emails' => $view['email'] !== '' ? [$view['email']] : [],
        'mobile' => $view['phone'],
        'address' => $view['street'],
        'town' => $view['city'],
        'notes' => $notes,
    ];
}

/**
 * @param array<string, mixed> $saved
 * @param array<string, mixed> $input
 */
function flow_contacts_sole_sync_inbox_save(array $saved, array $input): void
{
    if (!flow_contacts_sole() || !function_exists('flow_reminder_save_contact_customer') || !function_exists('flow_kontakt_get')) {
        return;
    }
    $id = trim((string) ($saved['contact_id'] ?? $input['contact_id'] ?? ''));
    if ($id === '' || !is_array(flow_kontakt_get($id))) {
        return;
    }
    $emails = is_array($saved['emails'] ?? null) ? $saved['emails'] : [];
    $email = trim((string) ($emails[0] ?? ''));
    flow_reminder_save_contact_customer($id, [
        'name' => trim((string) ($saved['name'] ?? '')),
        'email' => $email,
        'phone' => trim((string) ($saved['mobile'] ?? '')),
        'street' => trim((string) ($saved['address'] ?? '')),
        'city' => trim((string) ($saved['town'] ?? '')),
    ]);
}
