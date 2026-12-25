<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Has the tenant any mail account with calendar enabled? */
function flow_inbox_calendar_available(): bool
{
    if (!function_exists('flow_tenant_id') || !function_exists('flow_store')) {
        return false;
    }
    $tid = (int) flow_tenant_id();
    if ($tid < 2) {
        return false;
    }
    try {
        $pdo = flow_store()->pdo();
        $st = $pdo->prepare('SELECT 1 FROM mail_accounts WHERE tenant_id = ? AND feat_calendar = 1 AND hidden_at IS NULL LIMIT 1');
        $st->execute([$tid]);
        $hit = $st->fetchColumn();
        $st->closeCursor();

        return $hit !== false;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Business-hour slots for the next $days weekdays, skipping existing bookings.
 *
 * @return list<array{date: string, day: string, time: string}>
 */
function flow_inbox_calendar_free_slots(int $days = 5, int $maxSlots = 6, ?DateTimeImmutable $now = null): array
{
    $zone = new DateTimeZone('Europe/Stockholm');
    $now ??= new DateTimeImmutable('now', $zone);
    $dayNames = ['söndag', 'måndag', 'tisdag', 'onsdag', 'torsdag', 'fredag', 'lördag'];
    $hours = [9, 10, 11, 13, 14, 15];

    $busy = flow_inbox_calendar_busy($now, $days, $zone);

    $date = $now->setTimezone($zone)->modify('+1 day')->setTime(0, 0);
    $slots = [];
    $checked = 0;

    while (count($slots) < $maxSlots && $checked < $days + 14) {
        $checked++;
        $dow = (int) $date->format('w');
        if ($dow === 0 || $dow === 6) {
            $date = $date->modify('+1 day');
            continue;
        }
        foreach ($hours as $h) {
            if (count($slots) >= $maxSlots) {
                break;
            }
            $start = $date->setTime($h, 0)->getTimestamp();
            $end = $date->setTime($h + 1, 0)->getTimestamp();
            $conflict = false;
            foreach ($busy as [$bS, $bE]) {
                if ($start < $bE && $end > $bS) {
                    $conflict = true;
                    break;
                }
            }
            if ($conflict) {
                continue;
            }
            $slots[] = [
                'date' => $date->format('Y-m-d'),
                'day' => $dayNames[$dow],
                'time' => sprintf('%02d:00–%02d:00', $h, $h + 1),
            ];
        }
        $date = $date->modify('+1 day');
    }

    return $slots;
}

/** @return list<array{0: int, 1: int}> */
function flow_inbox_calendar_busy(DateTimeImmutable $now, int $days, DateTimeZone $zone): array
{
    $busy = [];
    if (!function_exists('flow_store')) {
        return $busy;
    }
    try {
        $store = flow_store();
        if (!method_exists($store, 'pdo')) {
            return $busy;
        }
        $pdo = $store->pdo();
        require_once dirname(__DIR__, 2) . '/bookings/repository.php';
        $repo = new FlowBookingRepository($pdo);
        $from = $now->setTimezone($zone)->format('Y-m-d');
        $to = $now->setTimezone($zone)->modify('+' . ($days + 2) . ' days')->format('Y-m-d');
        foreach ($repo->between($from, $to, null, false, false) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $s = strtotime((string) ($row['starts_at'] ?? ''));
            $e = strtotime((string) ($row['ends_at'] ?? ''));
            if ($s && $e) {
                $busy[] = [$s, $e];
            }
        }
    } catch (Throwable) {
        // best-effort
    }

    return $busy;
}

function flow_inbox_calendar_suggest_text(array $slots): string
{
    if ($slots === []) {
        return "Jag har tyvärr inga lediga tider just nu.\n";
    }
    $months = ['', 'jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $lines = ["Här är några lediga tider:\n"];
    foreach ($slots as $s) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s['date']);
        $label = $d instanceof DateTimeImmutable
            ? ucfirst($s['day']) . ' ' . (int) $d->format('j') . ' ' . $months[(int) $d->format('n')]
            : $s['date'];
        $lines[] = '• ' . $label . ', ' . $s['time'];
    }
    $lines[] = "\nPassar någon av dessa?\n";

    return implode("\n", $lines);
}

/** JSON endpoint: ?p=inkorg&ix_part=calendar_suggest */
function flow_inbox_calendar_suggest_respond(): never
{
    $slots = flow_inbox_calendar_free_slots();
    flow_json([
        'ok' => true,
        'text' => flow_inbox_calendar_suggest_text($slots),
        'slots' => $slots,
    ]);
}
