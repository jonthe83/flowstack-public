<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Calstack: jobbtyper, standardtider och ledtider är kundinställningar (etapp 10c).
 *
 * Ett jobb är `nyckel => [label, span, start, mid, end, lead_days, lead_weekdays, legend, search]`:
 * - span: `halvdag` (start–mid / mid–end), `dag` (start–end), `vecka` (måndag–lördag) eller `none`,
 * - lead_days / lead_weekdays: ledtid i dagar, eller vardagar när lead_weekdays är sant,
 * - legend: plats i kalenderns teckenförklaring (0 = inte med), search: ord som kalendersökningen matchar.
 * Källor, i ordning: kundens inställning `job_types` (per kund via flow_tenant_settings_key), kundens katalog
 * (`catalog['job_types']`, se kunder/<mapp>/) och kärnans neutrala standard. Kärnan har inga branschjobb.
 */

/** Neutral standard för en kund utan egna jobbtyper. */
function flow_job_config_default(): array
{
    return flow_job_config_normalize([
        'flytt' => ['label' => 'Flytt', 'span' => 'dag'],
        'packning' => ['label' => 'Packning', 'span' => 'halvdag'],
        'ovrigt' => ['label' => 'Övrigt', 'span' => 'dag'],
    ]);
}

/**
 * Städar en jobblista: ogiltig nyckel eller tom etikett hoppas över, övrigt får standardvärden.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_job_config_normalize(mixed $raw): array
{
    $out = [];
    $rank = 0;
    foreach (is_array($raw) ? $raw : [] as $key => $job) {
        $key = is_string($key) ? $key : '';
        $label = is_array($job) ? trim((string) ($job['label'] ?? '')) : '';
        if (preg_match('/^[a-z][a-z0-9_]{0,23}$/', $key) !== 1 || $label === '') {
            continue;
        }
        $rank++;
        $span = (string) ($job['span'] ?? 'dag');
        $time = static fn (string $name, string $def): string => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($job[$name] ?? '')) === 1 ? (string) $job[$name] : $def;
        $search = trim((string) preg_replace('/[^\p{L}\p{N} _-]+/u', '', (string) ($job['search'] ?? '')));
        $out[$key] = [
            'label' => mb_substr($label, 0, 40),
            'span' => in_array($span, ['halvdag', 'dag', 'vecka', 'none'], true) ? $span : 'dag',
            'start' => $time('start', '07:00'),
            'mid' => $time('mid', '12:00'),
            'end' => $time('end', '16:00'),
            'lead_days' => max(0, min(365, (int) ($job['lead_days'] ?? 0))),
            'lead_weekdays' => !empty($job['lead_weekdays']),
            'legend' => array_key_exists('legend', $job) ? max(0, (int) $job['legend']) : $rank,
            'search' => $search !== '' ? mb_strtolower($search) : mb_strtolower($label) . ($key !== mb_strtolower($label) ? ' ' . $key : ''),
        ];
    }

    return $out;
}

/**
 * Inställningstexten: en rad per jobb, `nyckel|Etikett|tid|ledtid`. Tid är halvdag, dag eller vecka (standard dag).
 * Ledtid är ett tal i dagar, eller tal + v för vardagar (`6v`).
 *
 * @return array<string, array<string, mixed>>
 */
function flow_job_config_parse(string $text): array
{
    $raw = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) < 2 || isset($raw[$parts[0]])) {
            continue;
        }
        $lead = (string) ($parts[3] ?? '');
        $raw[$parts[0]] = [
            'label' => $parts[1],
            'span' => $parts[2] ?? 'dag',
            'lead_days' => (int) $lead,
            'lead_weekdays' => str_ends_with(strtolower($lead), 'v'),
        ];
    }

    return flow_job_config_normalize($raw);
}

/** Glöm minnet (test, och efter att inställningen sparats). */
function flow_job_config_reset(): void
{
    $GLOBALS['_FLOW_JOB_CONFIG'] = [];
}

/**
 * Jobben för aktuell kund. Minnet nycklas på kunden, eftersom cron växlar kund i samma process.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_job_config(): array
{
    $tenant = flow_tenant_param();
    $memo = $GLOBALS['_FLOW_JOB_CONFIG'][$tenant] ?? null;
    if (is_array($memo)) {
        return $memo;
    }
    $config = [];
    $pdo = function_exists('flow_app_settings_pdo') ? flow_app_settings_pdo() : null;
    if ($pdo !== null && class_exists('SettingsRepository')) {
        try {
            $text = SettingsRepository::on($pdo)->read(flow_tenant_settings_key('job_types'));
            $config = is_string($text) ? flow_job_config_parse($text) : [];
        } catch (Throwable) {
            $config = [];
        }
    }
    if ($config === []) {
        $catalog = flow_ext('catalog');
        $config = flow_job_config_normalize(is_array($catalog) ? ($catalog['job_types'] ?? null) : null);
    }
    if ($config === []) {
        $config = flow_job_config_default();
    }
    $GLOBALS['_FLOW_JOB_CONFIG'][$tenant] = $config;

    return $config;
}

/** @return array<string, string> nyckel => etikett, i kundens ordning */
function flow_job_types(): array
{
    return array_map(static fn (array $job): string => (string) $job['label'], flow_job_config());
}

/** Första bokningsbara dag för jobbet från $from, enligt ledtiden. Vardagar hoppar över lördag och söndag. */
function flow_booking_earliest_day(string $job, DateTimeImmutable $from): DateTimeImmutable
{
    $cfg = flow_job_config()[$job] ?? null;
    $day = $from->setTime(0, 0);
    if ($cfg === null) {
        return $day;
    }
    if (!$cfg['lead_weekdays']) {
        return $day->modify('+' . (int) $cfg['lead_days'] . ' days');
    }
    for ($left = (int) $cfg['lead_days']; $left > 0;) {
        $day = $day->modify('+1 day');
        if ((int) $day->format('N') < 6) {
            $left--;
        }
    }

    return $day;
}
