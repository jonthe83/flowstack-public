<?php

declare(strict_types=1);

/**
 * Åtgärdsväxeln för contacts_sole.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $action = (string) ($input['action'] ?? '');
    $store = function_exists('flow_store') ? flow_store() : null;
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.', 'status' => 400];
    }
    if ($action === 'kontakter.sole_verify') {
        $result = flow_contacts_sole_verify($store);
    } elseif ($action === 'kontakter.gap_fill') {
        $result = function_exists('flow_contacts_gap_fill')
            ? flow_contacts_gap_fill($input, $store)
            : ['ok' => false, 'error' => 'Okänd åtgärd.'];
    } elseif ($action === 'kontakter.restore_contact_from_backup') {
        $result = function_exists('flow_contacts_restore_contact_from_backup')
            ? flow_contacts_restore_contact_from_backup($input, $store)
            : ['ok' => false, 'error' => 'Okänd åtgärd.'];
    } elseif ($action === 'kontakter.strict_report') {
        $result = function_exists('flow_contacts_strict_report')
            ? flow_contacts_strict_report($store, $input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.'];
    } elseif ($action === 'kontakter.sole_undo') {
        $result = flow_contacts_sole_undo($input, $store);
    } elseif ($action === 'kontakter.sole_undo_rows') {
        $result = flow_contacts_sole_undo_rows($input, $store);
    } elseif ($action === 'kontakter.link_compare') {
        $result = flow_contacts_sole_link_compare($input, $store);
    } elseif ($action === 'kontakter.sole_paint_resolve') {
        $result = flow_contacts_sole_paint_resolve($input, $store);
    } elseif ($action === 'kontakter.sole_fill_empty') {
        $result = flow_contacts_sole_fill_empty($input, $store);
    } elseif ($action === 'kontakter.sole_resnapshot') {
        $result = flow_contacts_sole_resnapshot($input, $store);
    } elseif ($action === 'kontakter.sole_snapshot_diff') {
        $result = flow_contacts_sole_snapshot_diff($store);
    } elseif ($action === 'kontakter.pnr_ambiguous_resolve') {
        $result = flow_contacts_sole_pnr_ambiguous_resolve($input, $store);
    } elseif ($action === 'kontakter.pnr_ambiguous_list') {
        $result = flow_contacts_sole_pnr_ambiguous_list($input, $store);
    } elseif ($action === 'kontakter.pnr_fix') {
        $result = flow_contacts_sole_pnr_fix($input, $store);
    } elseif ($action === 'snapshots.audit' || $action === 'snapshots.backfill' || $action === 'snapshots.backfill_undo' || $action === 'snapshots.counts') {
        $result = function_exists('flow_snapshots_handle')
            ? flow_snapshots_handle($input)
            : ['ok' => false, 'error' => 'Okänd åtgärd.'];
    } elseif ($action === 'contacts.sole_audit') {
        $result = flow_contacts_sole_audit($store);
    } elseif ($action === 'contacts.link_diag') {
        require_once dirname(__DIR__) . '/contacts_link_diag.php';
        $result = flow_contacts_link_diag($input, $store);
    } elseif ($action === 'contacts.link_by_email' || $action === 'contacts.link_by_email_undo') {
        require_once dirname(__DIR__) . '/contacts_link_by_email.php';
        $result = $action === 'contacts.link_by_email'
            ? flow_contacts_link_by_email($input, $store)
            : flow_contacts_link_by_email_undo($input, $store);
    } elseif ($action === 'contacts.link_backfill' || $action === 'contacts.link_backfill_undo') {
        require_once dirname(__DIR__) . '/contacts_link_backfill.php';
        $result = $action === 'contacts.link_backfill'
            ? flow_contacts_link_backfill($input, $store)
            : flow_contacts_link_backfill_undo($input, $store);
    } elseif ($action === 'contacts.link_missing_core' || $action === 'contacts.link_missing_core_undo') {
        require_once dirname(__DIR__) . '/contacts_link_missing_core.php';
        $result = $action === 'contacts.link_missing_core'
            ? flow_contacts_link_missing_core($input, $store)
            : flow_contacts_link_missing_core_undo($input, $store);
    } elseif ($action === 'contacts.copies_strip' || $action === 'contacts.copies_strip_undo') {
        require_once dirname(__DIR__) . '/contacts_copies.php';
        $result = $action === 'contacts.copies_strip'
            ? flow_contacts_copies_strip($input, $store)
            : flow_contacts_copies_strip_undo($input, $store);
    } elseif ($action === 'contacts.drop_customer_fields_undo') {
        // DROP-verktyget är borta (engångsverktyg); ångra ligger kvar så länge journalen gäller.
        require_once dirname(__DIR__) . '/contacts_drop_customer_fields.php';
        $result = flow_contacts_drop_customer_fields_undo($input, $store);
        // Annars skriver slutet om 409 till 400.
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'contacts.customers_contact_key' || $action === 'contacts.customers_contact_key_undo') {
        require_once dirname(__DIR__) . '/customers_contact_key.php';
        $result = $action === 'contacts.customers_contact_key'
            ? flow_customers_contact_key($input, $store)
            : flow_customers_contact_key_undo($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'contacts.solkampanj_link') {
        flow_ext_require('solkampanj.php');
        $result = function_exists('flow_solkampanj_link_contacts') && flow_ext('catalog') !== null
            ? flow_solkampanj_link_contacts(flow_contacts_copies_dry($input))
            : ['ok' => false, 'error' => 'Okänd åtgärd.', 'status' => 400];
    } elseif ($action === 'contacts.inbox_strip' || $action === 'contacts.inbox_strip_undo') {
        require_once dirname(__DIR__) . '/contacts_inbox_strip.php';
        $result = $action === 'contacts.inbox_strip'
            ? flow_contacts_inbox_strip($input, $store)
            : flow_contacts_inbox_strip_undo($input, $store);
    } elseif ($action === 'contacts.link_inkorg_from_reminder' || $action === 'contacts.link_inkorg_from_reminder_undo') {
        require_once dirname(__DIR__) . '/contacts_link_inkorg_from_reminder.php';
        $result = $action === 'contacts.link_inkorg_from_reminder'
            ? flow_contacts_link_inkorg_from_reminder($input, $store)
            : flow_contacts_link_inkorg_from_reminder_undo($input, $store);
    } elseif ($action === 'contacts.name_source') {
        require_once dirname(__DIR__) . '/contacts_name_source.php';
        $result = flow_contacts_name_source($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'contacts.name_candidates') {
        require_once dirname(__DIR__) . '/contacts_name_candidates.php';
        $result = flow_contacts_name_candidates($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'contacts.fill_name' || $action === 'contacts.fill_name_undo') {
        require_once dirname(__DIR__) . '/contacts_name_candidates.php';
        $undo = $action === 'contacts.fill_name_undo' || flow_contacts_name_candidates_wants_undo($input);
        $result = $undo
            ? flow_contacts_fill_name_undo($input, $store)
            : flow_contacts_fill_name($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'inbox.link_contacts' || $action === 'inbox.link_contacts_undo') {
        require_once dirname(__DIR__) . '/inbox_link_contacts.php';
        $undo = $action === 'inbox.link_contacts_undo' || flow_inbox_link_contacts_wants_undo($input);
        $result = $undo
            ? flow_inbox_link_contacts_undo($input, $store)
            : flow_inbox_link_contacts($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'inbox.link_verify') {
        require_once dirname(__DIR__) . '/inbox_link_verify.php';
        $result = flow_inbox_link_verify($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'inbox.contacts_from_threads' || $action === 'inbox.contacts_from_threads_undo') {
        require_once dirname(__DIR__) . '/inbox_contacts_from_threads.php';
        $undo = $action === 'inbox.contacts_from_threads_undo' || flow_inbox_contacts_from_threads_wants_undo($input);
        $result = $undo
            ? flow_inbox_contacts_from_threads_undo($input, $store)
            : flow_inbox_contacts_from_threads($input, $store);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif (
        $action === 'contacts.merge_duplicates'
        || $action === 'contacts.merge_duplicates_undo'
        || $action === 'contacts.normalize_addresses'
        || $action === 'contacts.normalize_addresses_undo'
    ) {
        require_once dirname(__DIR__) . '/contacts_merge_duplicates.php';
        $result = flow_contacts_merge_dispatch($input);
        if (!isset($result['status'])) {
            $result['status'] = !empty($result['ok']) ? 200 : 400;
        }

        return flow_contacts_sole_public($result);
    } elseif ($action === 'kontakter.prune_orphan') {
        $result = function_exists('flow_contacts_prune_orphan')
            ? flow_contacts_prune_orphan($input, $store)
            : ['ok' => false, 'error' => 'Okänd åtgärd.'];
    } elseif ($action === 'kontakter.owner_pnr_fill') {
        $result = flow_contacts_owner_pnr_fill($input, $store);
    } else {
        $result = flow_contacts_sole_migrate($input, $store);
    }
    $result['status'] = !empty($result['ok']) ? 200 : 400;

    return flow_contacts_sole_public($result);
}
