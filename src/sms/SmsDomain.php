<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SMS-regler: anspråk, importens torrkörning och förhandsvisningens urval.
 * Ingen SQL och inget utskick. Texten till kunden ligger kvar i sms.php.
 */

function flow_sms_claim_ttl(): int
{
    return 600;
}

/**
 * @param array<string, mixed> $prev
 */
function flow_sms_channel_claim_decision(array $prev, string $startsAt, string $channel): string
{
    if ($channel === 'email') {
        if (!empty($prev['email'])) {
            return 'sent';
        }
    } elseif (!empty($prev['sms']) && (string) ($prev['starts_at'] ?? '') === $startsAt) {
        return 'sent';
    }
    // Spärren har köat en påminnelse för bokningen (fynd 28): ingen ny kö, varken ny tid eller nytt nummer,
    // så länge den köade tiden inte passerat.
    if ($channel === 'sms' && (string) ($prev['sms_queued_starts'] ?? '') !== '' && strtotime((string) $prev['sms_queued_starts']) > time()) {
        return 'held';
    }
    $at = (int) ($prev[$channel . '_claim_at'] ?? 0);
    $claimStarts = (string) ($prev[$channel . '_claim_starts'] ?? '');
    $sameSlot = $channel !== 'sms' || $claimStarts === $startsAt;
    if ($at > 0 && $sameSlot && (time() - $at) < flow_sms_claim_ttl()) {
        return 'held';
    }

    return 'send';
}

function flow_sms_import_is_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];
    return !($dry === 0 || $dry === '0' || $dry === false);
}

function flow_sms_reminder_preview_max_days(): int
{
    return 21;
}

function flow_sms_reminder_preview_day(string $value): ?DateTimeImmutable
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return null;
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
    if (!$day instanceof DateTimeImmutable || $day->format('Y-m-d') !== $value) {
        return null;
    }
    return $day;
}

/**
 * Gata utan krav på husnummer. Namn, telefon och personnummer följer inte med.
 */
function flow_sms_reminder_preview_street(array $row): string
{
    $address = isset($row['address']) ? (string) $row['address'] : '';
    if (function_exists('flow_kontakt_region_export_place')) {
        $exported = flow_kontakt_region_export_place(
            (string) ($row['postal'] ?? $row['postnummer'] ?? $row['postnr'] ?? $row['postal_code'] ?? ''),
            (string) ($row['ort'] ?? $row['city'] ?? ''),
            (string) ($row['gata'] ?? $row['street'] ?? ''),
            $row,
            false
        );
        $shown = trim($address);
        $shownFold = function_exists('mb_strtolower') ? mb_strtolower($shown, 'UTF-8') : strtolower($shown);
        if ($exported['placeholder'] || $shownFold === 'gissad region' || ($exported['label'] !== '' && $shownFold === $exported['label'])) {
            return '';
        }
    }
    $shownFold = function_exists('mb_strtolower') ? mb_strtolower(trim($address), 'UTF-8') : strtolower(trim($address));
    if ($shownFold === 'gissad region') {
        return '';
    }
    if (trim($address) !== '' && function_exists('flow_kontakt_query_region_placeholder') && flow_kontakt_query_region_placeholder($address, $row) !== '') {
        return '';
    }
    if (function_exists('flow_booking_street')) {
        return flow_booking_street($address);
    }
    $address = trim($address);
    if ($address === '') {
        return '';
    }
    if (str_contains($address, ',')) {
        return trim((string) explode(',', $address, 2)[0]);
    }
    return $address;
}

/**
 * sms kommer från flow_booking_sms_allowed, som redan tar med
 * flow_booking_confirm_skips_sms. Anledningarna är de korta skälen.
 *
 * @return array{sms: bool, reason: string, job_types: list<string>}
 */
function flow_sms_reminder_preview_decision(array $row): array
{
    $jobs = function_exists('flow_job_types_from_row') ? flow_job_types_from_row($row) : [];
    if (flow_booking_confirm_skips_sms($row)) {
        return ['sms' => false, 'reason' => 'branch sol', 'job_types' => $jobs];
    }
    if (!flow_sms_addon_enabled()) {
        return ['sms' => false, 'reason' => 'sms av', 'job_types' => $jobs];
    }
    if (flow_booking_sms_allowed($row)) {
        foreach (flow_sms_reminder_job_types() as $job) {
            if (in_array($job, $jobs, true)) {
                return ['sms' => true, 'reason' => 'ok ' . $job, 'job_types' => $jobs];
            }
        }
    }
    if (in_array('service', $jobs, true)) {
        return ['sms' => false, 'reason' => 'service', 'job_types' => $jobs];
    }
    return ['sms' => false, 'reason' => 'ingen produkt', 'job_types' => $jobs];
}

/**
 * En rad till förhandsvisningen. Bara id, datum, gata, produkter, bolag, sms och anledning.
 *
 * @return array{id: int, date: string, street: string, job_types: list<string>, company: string, sms: bool, reason: string}
 */
function flow_sms_reminder_preview_row(array $row): array
{
    $decision = flow_sms_reminder_preview_decision($row);
    // Kund 1: hq eller branch som förut. Andra kunder: det egna bolaget, annars deras första.
    $company = flow_company_pick(function_exists('flow_calendar_mail_company') ? flow_calendar_mail_company($row) : '');
    $starts = trim((string) ($row['starts_at'] ?? ''));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}/', $starts) === 1 ? substr($starts, 0, 10) : '';
    return [
        'id' => (int) ($row['id'] ?? 0),
        'date' => $date,
        'street' => flow_sms_reminder_preview_street($row),
        'job_types' => $decision['job_types'],
        'company' => $company,
        'sms' => $decision['sms'],
        'reason' => $decision['reason'],
    ];
}
