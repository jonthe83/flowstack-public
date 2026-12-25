<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Anropspunkter för Wix- och Nordsolen-klassning.
 * Själva reglerna ligger i kundens kod (Flow: kunder/flow/wix_kontakt.php, lead_nordsolen.php, purchased_template.php).
 */

function flow_lead_classify_before_model(array $msg, array $extraTags): ?array
{
    if (function_exists('flow_inkorg_wix_kontakt_decision') && function_exists('flow_inkorg_wix_product_labels')) {
        $decision = flow_inkorg_wix_kontakt_decision($msg);
        $offer = (string) ($decision['offer'] ?? '');
        if (!empty($decision['scope']) && (string) ($decision['leave'] ?? '') === '' && $offer !== '') {
            return flow_inkorg_wix_product_labels(['add_tags' => $extraTags], $offer);
        }
    }
    $handsOff = function_exists('flow_auto_classify_hand_sorted') && flow_auto_classify_hand_sorted($msg);
    $bought = !$handsOff && function_exists('flow_lead_purchased_material') && flow_lead_purchased_material($msg);
    if ($bought && function_exists('flow_lead_purchased_parse')) {
        $parsed = flow_lead_purchased_parse($msg);
        if (is_array($parsed) && (string) ($parsed['offer'] ?? '') !== '') {
            return [
                'type' => 'Ny lead',
                'action' => 'svara',
                'priority' => 1,
                'confidence' => 100,
                'source' => 'rule',
                'reason' => 'Mall',
                'add_tags' => $extraTags,
            ];
        }
    }

    return null;
}

/** Köpt källa med parser ska nå Grok när mallen inte räcker. Testspärren hoppas över. */
function flow_lead_classify_skip_test(array $msg): bool
{
    if (function_exists('flow_inkorg_wix_kontakt_decision')) {
        $decision = flow_inkorg_wix_kontakt_decision($msg);
        if (!empty($decision['scope']) && (string) ($decision['offer'] ?? '') === '') {
            return true;
        }
    }
    $handsOff = function_exists('flow_auto_classify_hand_sorted') && flow_auto_classify_hand_sorted($msg);
    $bought = !$handsOff && function_exists('flow_lead_purchased_material') && flow_lead_purchased_material($msg);

    return $bought && function_exists('flow_lead_source_parser') && flow_lead_source_parser($msg) !== '';
}

function flow_lead_classify_finish(array $labels, array $msg): array
{
    if (function_exists('flow_inkorg_wix_kontakt_decision')) {
        $decision = flow_inkorg_wix_kontakt_decision($msg);
        $leave = (string) ($decision['leave'] ?? '');
        $source = (string) ($labels['source'] ?? '');
        if (!empty($decision['scope']) && $leave !== '' && $source !== 'llm' && $source !== 'manual'
            && (string) ($labels['reason'] ?? '') === 'Wix-formulär med känd produkt') {
            $labels['type'] = 'Oklassad';
            $labels['offer'] = '';
            $labels['product'] = '';
            $labels['source'] = 'none';
            $labels['confidence'] = 0;
            $labels['reason'] = 'Modellen svarade inte.';
            unset($labels['intent'], $labels['lead']);
        }
    }
    if (function_exists('flow_purchased_template_apply_labels')) {
        $labels = flow_purchased_template_apply_labels($labels, $msg);
    }

    return $labels;
}

function flow_lead_classify_dispatch(string $action, array $input): ?array
{
    if ($action === 'inbox.reclassify_wix' || $action === 'inkorg.reclassify_wix') {
        return function_exists('flow_inkorg_reclassify_wix')
            ? flow_inkorg_reclassify_wix($input)
            : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
    }
    if ($action === 'inbox.purchased_reclassify') {
        return function_exists('flow_purchased_reclassify')
            ? flow_purchased_reclassify($input)
            : ['ok' => false, 'error' => 'not_found', 'sent' => 0, 'would_send' => false];
    }

    return null;
}

/** @param array<string, mixed> $resolved */
function flow_lead_classify_thread_customer(array $thread, array $msg, array $resolved): array
{
    if (!function_exists('flow_inkorg_wix_kontakt_original') || !flow_inkorg_wix_kontakt_original($msg)) {
        return $thread;
    }
    $phone = function_exists('flow_norm_phone') ? flow_norm_phone((string) ($resolved['phone'] ?? '')) : trim((string) ($resolved['phone'] ?? ''));
    if ($phone !== '' && trim((string) ($thread['customer_phone'] ?? '')) === '') {
        $thread['customer_phone'] = $phone;
    }
    $address = trim((string) ($resolved['address'] ?? ''));
    if ($address !== '' && trim((string) ($thread['customer_address'] ?? '')) === '') {
        $thread['customer_address'] = $address;
    }

    return $thread;
}

function flow_lead_classify_thread_phone(array $thread): string
{
    return trim((string) ($thread['customer_phone'] ?? ''));
}

/** @return array{address: string, town: string} */
function flow_lead_classify_thread_place(array $thread): array
{
    $address = trim((string) ($thread['customer_address'] ?? ''));
    $town = '';
    if ($address !== '' && function_exists('flow_inkorg_reminder_place_fields')) {
        $town = trim((string) (flow_inkorg_reminder_place_fields($address)['ort'] ?? ''));
    }

    return ['address' => $address, 'town' => $town];
}

/** @return list<string> Kundens regelrader för leadklassningen (krok `templates[lead_rule_lines]`); kärnan har inga. */
function flow_lead_classify_rule_lines(): array
{
    $lines = flow_lead_ext('lead_rule_lines', []);

    return is_array($lines) ? array_values($lines) : [];
}

function flow_lead_classify_timeout_retry(array $msg): bool
{
    return function_exists('flow_purchased_template_timeout_retry') && flow_purchased_template_timeout_retry($msg);
}

function flow_lead_classify_owned_postal(array $msg): ?string
{
    if (!function_exists('flow_purchased_template_owned_postal')) {
        return null;
    }

    return flow_purchased_template_owned_postal($msg);
}

function flow_lead_classify_apply_postal(string $address, array $msg): string
{
    $owned = flow_lead_classify_owned_postal($msg);
    if ($owned === null) {
        return function_exists('flow_lead_address_fill_postal') ? flow_lead_address_fill_postal($address) : $address;
    }
    $owned = trim($owned);
    if ($owned === '') {
        return $address;
    }
    $flat = preg_replace('/\s+/', '', $address) ?? $address;
    $digits = preg_replace('/\s+/', '', $owned) ?? $owned;
    if ($digits !== '' && str_contains($flat, $digits)) {
        return $address;
    }

    return trim($address . ' ' . $owned);
}

function flow_lead_classify_contact_hint(array $hint, array $msg): array
{
    if (function_exists('flow_purchased_template_contact_hint')) {
        $hint = flow_purchased_template_contact_hint($hint, $msg);
    }
    $wix = function_exists('flow_inkorg_wix_kontakt_original') && flow_inkorg_wix_kontakt_original($msg);
    if ($wix) {
        $hint['fill_blanks_only'] = true;
        $hint['email_link'] = true;
        $hint['no_address_lookup'] = true;
    }

    return $hint;
}

function flow_lead_classify_stamp_contact_row(array $row, array $msg): array
{
    $purchased = function_exists('flow_purchased_template_matched') && flow_purchased_template_matched($msg);
    $wix = function_exists('flow_inkorg_wix_kontakt_original') && flow_inkorg_wix_kontakt_original($msg);
    if ($purchased || $wix) {
        $row['fill_blanks_only'] = true;
        $row['email_link'] = true;
        $row['no_address_lookup'] = true;
    }

    return $row;
}

function flow_lead_classify_mirror_hint(array $hint, array $row): array
{
    foreach (['fill_blanks_only', 'email_link', 'no_address_lookup'] as $key) {
        if (!empty($row[$key])) {
            $hint[$key] = true;
        }
    }

    return $hint;
}

/** @return array{email_link: bool, lookup: bool, fill_blanks_only: bool} */
function flow_lead_classify_attach_flags(array $hint): array
{
    return [
        'email_link' => array_key_exists('email_link', $hint) ? !empty($hint['email_link']) : true,
        'lookup' => array_key_exists('no_address_lookup', $hint) ? empty($hint['no_address_lookup']) : true,
        'fill_blanks_only' => !empty($hint['fill_blanks_only']),
    ];
}
