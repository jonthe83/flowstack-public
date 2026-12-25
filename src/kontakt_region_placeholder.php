<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Regionplatshållare 111 11 Stockholm och 222 22 Skåne.
 * Bara det som köpt Nordsolen-lead behöver när tomma fält fylls.
 */

function flow_kontakt_region_pair_kind(string $postal, string $city): string
{
    $digits = preg_replace('/\D+/', '', $postal) ?? '';
    $city = mb_strtolower(trim($city));
    if ($digits === '11111' && $city === 'stockholm') {
        return 'stockholm';
    }
    if ($digits === '22222' && ($city === 'skåne' || $city === 'skane')) {
        return 'skane';
    }

    return '';
}

function flow_kontakt_is_region_placeholder(string $postal, string $city, string $street, array $row = []): bool
{
    return flow_kontakt_region_placeholder_kind($postal, $city, $street, $row) !== '';
}

/** Tom gata och båda markeringarna src=region på ett regionpar. Fjärde argumentet är raden. */
function flow_kontakt_region_placeholder_kind(string $postal, string $city, string $street, array $row = []): string
{
    if (trim($street) !== '') {
        return '';
    }
    $marks = is_array($row['identity_source'] ?? null) ? $row['identity_source'] : [];
    $postalMark = is_array($marks['postal_code'] ?? null) ? $marks['postal_code'] : [];
    $cityMark = is_array($marks['city'] ?? null) ? $marks['city'] : [];
    if ((string) ($postalMark['src'] ?? '') !== 'region' || (string) ($cityMark['src'] ?? '') !== 'region') {
        return '';
    }

    return flow_kontakt_region_pair_kind($postal, $city);
}

/**
 * Annan ort rensar hintens gata. En platshållare töms så hinten får ersätta postnummer och ort.
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function flow_kontakt_region_prepare_fill(array $row, array $hint): array
{
    $pair = flow_kontakt_region_pair_kind((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''));
    $hintPair = flow_kontakt_region_pair_kind((string) ($hint['postal_code'] ?? ''), (string) ($hint['city'] ?? ''));
    $placeholder = flow_kontakt_region_placeholder_kind(
        (string) ($row['postal_code'] ?? ''),
        (string) ($row['city'] ?? ''),
        (string) ($row['street'] ?? ''),
        $row
    );
    $same = $pair !== '' && $pair === $hintPair;
    if ($pair !== '' && !$same && $placeholder === '') {
        $hint['street'] = '';
        $hint['street_key'] = '';
    }
    if ($placeholder !== '') {
        $row['postal_code'] = '';
        $row['city'] = '';
    }

    return [$row, $hint];
}
