<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SLA-klockan för Ärenden: första svar och lösning i arbetstid, måndag till fredag 08–17 (9 h per dag).
 * Klockan står still när status är Väntar på kund eller Löst (sla_paused_at, sla_paused_min på ärendet).
 * Kunden ställer bara in de två tiderna (tenant_settings, nyckeln case_sla). Inget här skickar något.
 */

const FLOW_CASE_SLA_DAY_MIN = 540; // 08–17
const FLOW_CASE_SLA_DEFAULT = ['reply_hours' => 8, 'resolve_days' => 3];
const FLOW_CASE_SLA_MAX = ['reply_hours' => 90, 'resolve_days' => 60];

/** Arbetsminuter från måndag 2024-01-01 till $at. Räknas på väggklockan, så sommartid stör inte. */
function flow_case_sla_abs(string $at): int
{
    $d = new DateTimeImmutable($at);
    $day = (int) floor((gmmktime(0, 0, 0, (int) $d->format('n'), (int) $d->format('j'), (int) $d->format('Y')) - gmmktime(0, 0, 0, 1, 1, 2024)) / 86400);
    $weekday = (($day % 7) + 7) % 7; // 0 = måndag
    $weeks = intdiv($day - $weekday, 7);
    $today = $weekday < 5 ? max(0, min(FLOW_CASE_SLA_DAY_MIN, (int) $d->format('G') * 60 + (int) $d->format('i') - 8 * 60)) : 0;

    return ($weeks * 5 + min($weekday, 5)) * FLOW_CASE_SLA_DAY_MIN + $today;
}

/** Arbetsminuter mellan två tider, aldrig negativt. Helgdagar räknas som vanliga vardagar. */
function flow_case_sla_minutes(string $from, string $to): int
{
    return max(0, flow_case_sla_abs($to) - flow_case_sla_abs($from));
}

/** @return array{reply_hours:int,resolve_days:int} */
function flow_case_sla_config(PDO $pdo): array
{
    try {
        $saved = json_decode((string) (new FlowTenantConfigRepository($pdo))->settingValue(flow_tenant_param(), 'case_sla'), true);
    } catch (Throwable) {
        $saved = null;
    }
    $out = FLOW_CASE_SLA_DEFAULT;
    foreach ($out as $key => $default) {
        $v = is_array($saved) ? (int) ($saved[$key] ?? 0) : 0;
        $out[$key] = $v >= 1 && $v <= FLOW_CASE_SLA_MAX[$key] ? $v : $default;
    }

    return $out;
}

/** @param array<string,mixed> $post */
function flow_case_sla_save(PDO $pdo, array $post): void
{
    $out = [];
    foreach (['reply_hours' => 'Första svar', 'resolve_days' => 'Lösning'] as $key => $label) {
        $raw = is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        if (preg_match('/^\d{1,3}$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > FLOW_CASE_SLA_MAX[$key]) {
            throw new InvalidArgumentException($label . ': skriv ett heltal mellan 1 och ' . FLOW_CASE_SLA_MAX[$key] . '.');
        }
        $out[$key] = (int) $raw;
    }
    (new FlowTenantConfigRepository($pdo))->putSetting(flow_tenant_param(), 'case_sla', (string) json_encode($out));
}

function flow_case_sla_stopped(string $status): bool
{
    return $status === 'vantar' || $status === 'lost';
}

/** «25 min», «3 h» eller «2 dagar» (arbetsdagar). Återstående tid rundas uppåt, försening nedåt. */
function flow_case_sla_span(int $minutes, bool $up): string
{
    if ($minutes < 60) {
        return max(1, $minutes) . ' min';
    }
    $n = static fn (int $unit): int => $up ? (int) ceil($minutes / $unit) : intdiv($minutes, $unit);
    if ($minutes <= FLOW_CASE_SLA_DAY_MIN) {
        return $n(60) . ' h';
    }
    $days = $n(FLOW_CASE_SLA_DAY_MIN);

    return $days . ($days === 1 ? ' dag' : ' dagar');
}

/**
 * Ärendets klocka just nu. Utan första svar gäller den gräns som infaller först, därefter lösningstiden.
 *
 * @param array<string,mixed> $c rad ur cases
 * @param array{reply_hours:int,resolve_days:int} $cfg
 * @return array{state:string,label:string,left:int} state: '' (löst), paused, ok, soon eller late
 */
function flow_case_sla(array $c, array $cfg, string $now): array
{
    $status = (string) $c['status'];
    if ($status === 'lost') {
        return ['state' => '', 'label' => '', 'left' => 0];
    }
    if (flow_case_sla_stopped($status)) {
        return ['state' => 'paused', 'label' => 'Pausad', 'left' => 0];
    }
    $reply = $cfg['reply_hours'] * 60;
    $limit = $cfg['resolve_days'] * FLOW_CASE_SLA_DAY_MIN;
    $what = 'Lösning';
    if (($c['first_reply_at'] ?? null) === null && $reply <= $limit) {
        [$limit, $what] = [$reply, 'Svar'];
    }
    if (in_array((string) $c['priority'], ['hog', 'bradskande'], true)) {
        $limit = intdiv($limit, 2);
    }
    $left = $limit - flow_case_sla_minutes((string) $c['created_at'], $now) + (int) ($c['sla_paused_min'] ?? 0);
    if ($left < 0) {
        return ['state' => 'late', 'label' => 'Försenad ' . flow_case_sla_span(-$left, false), 'left' => $left];
    }

    return ['state' => $left <= 60 ? 'soon' : 'ok', 'label' => $what . ' inom ' . flow_case_sla_span($left, true), 'left' => $left];
}

/** Etiketten på raden och i panelen. @param array{state:string,label:string,left:int} $sla */
function flow_case_sla_badge_html(array $sla): string
{
    return $sla['state'] === '' ? '' : '<span class="cases-sla cases-sla-' . e($sla['state']) . '" title="Arbetstid måndag till fredag 08–17">' . e($sla['label']) . '</span>';
}

/** Kortet under Inställningar → Ärenden. Anroparen har kontrollerat admin och att kunden har Ärenden. */
function flow_case_sla_settings_html(PDO $pdo): string
{
    $cfg = flow_case_sla_config($pdo);
    $field = static fn (string $key, string $label): string => '<label class="u-field"><span>' . $label . '</span>'
        . '<input type="text" inputmode="numeric" pattern="[0-9]{1,3}" maxlength="3" required name="' . $key . '" value="' . $cfg[$key] . '"></label>';

    return '<section class="u-card" id="svarstider"><h2>Svarstider för ärenden</h2>'
        . '<p class="u-lead">Tiden räknas måndag till fredag 08–17 och pausas när ärendet väntar på kund. Hög och Brådskande prioritet halverar tiderna.</p>'
        . '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="installningar.arende_sla">'
        . $field('reply_hours', 'Första svar inom (arbetstimmar)') . $field('resolve_days', 'Lösning inom (arbetsdagar)')
        . '<p class="settings-actions"><button class="btn btn-primary" type="submit">Spara svarstider</button></p></form></section>';
}

/** Åtgärden installningar.arende_sla. Bara admin. */
function flow_case_sla_settings_action(?PDO $pdo, array $post, bool $csrfOk, bool $admin): string
{
    if (!$csrfOk) {
        return 'Sidan var för gammal. Försök igen.';
    }
    if (!$admin || !$pdo instanceof PDO) {
        return 'Bara admin kan ändra.';
    }
    try {
        flow_case_sla_save($pdo, $post);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    } catch (Throwable) {
        return 'Svarstiderna kunde inte sparas.';
    }

    return 'Svarstiderna är sparade.';
}
