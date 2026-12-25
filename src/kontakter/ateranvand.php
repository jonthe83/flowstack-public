<?php

declare(strict_types=1);

/**
 * Regler för återanvändning av befintlig kontakt.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Vilken regel som träffade den här raden, i samma ordning som flow_kontakt_find.
 * Tom sträng när raden inte är en e-post-, telefon- eller adressträff.
 *
 * @param array<string, mixed> $row
 */
function flow_kontakt_reuse_rule(array $row, string $streetKey, string $postal, string $email, string $phone, string $name, string $city, bool $allowStreet): string
{
    if ($allowStreet && $streetKey !== '') {
        $haveKey = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        if (flow_kontakt_street_keys_equal($haveKey, $streetKey)) {
            $havePostal = (string) ($row['postal_code'] ?? '');
            $haveCity = (string) ($row['city'] ?? '');
            $wantPostal = flow_kontakt_postal($postal);
            $havePostalNorm = flow_kontakt_postal($havePostal);
            $postalConflict = $wantPostal !== '' && $havePostalNorm !== '' && $wantPostal !== $havePostalNorm;
            if (!$postalConflict && flow_kontakt_place_confirmed($postal, $city, $havePostal, $haveCity)) {
                return 'address';
            }
        }
    }
    $channelCandidate = [
        'id' => 'ny',
        'street' => '',
        'street_key' => $streetKey,
        'postal_code' => $postal,
        'city' => $city,
    ];
    if ($email !== '' && !flow_kontakt_address_blocked($email)) {
        $rowEmail = flow_kontakt_row_email($row);
        if ($rowEmail !== '' && !flow_kontakt_address_blocked($rowEmail) && $rowEmail === $email && flow_kontakt_row_channel_ok($row, $name)) {
            $block = function_exists('flow_kontakt_merge_address_block')
                ? flow_kontakt_merge_address_block($channelCandidate, $row, 'email')
                : '';
            if ($block === '') {
                return 'email';
            }
        }
    }
    $wantPhone = flow_kontakt_phone($phone);
    if ($wantPhone !== '' && !flow_kontakt_phone_blocked($wantPhone)) {
        $rowPhone = flow_kontakt_row_phone($row);
        $rowEmail = flow_kontakt_row_email($row);
        if (
            $rowPhone !== ''
            && !flow_kontakt_phone_blocked($rowPhone)
            && $rowPhone === $wantPhone
            && flow_kontakt_row_channel_ok($row, $name)
            && flow_kontakt_party_names_agree($name, flow_kontakt_row_name($row))
        ) {
            $block = function_exists('flow_kontakt_channel_address_block')
                ? flow_kontakt_channel_address_block($channelCandidate, $row, 'phone')
                : '';
            if ($block === '' && !flow_kontakt_phone_reuse_name_block($email, $rowEmail, $name, flow_kontakt_row_name($row))) {
                return 'phone';
            }
        }
    }

    return '';
}

function flow_kontakt_reuse_caller(): string
{
    $skip = [
        'flow_kontakt_reuse_caller' => true,
        'flow_kontakt_find_or_create' => true,
        'flow_kontakt_dedupe_log' => true,
    ];
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) {
        $fn = (string) ($frame['function'] ?? '');
        if ($fn === '' || isset($skip[$fn]) || str_contains($fn, '{closure')) {
            continue;
        }
        if (str_starts_with($fn, 'flow_')) {
            return $fn;
        }
    }

    return 'flow_kontakt_find_or_create';
}
