<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Att göra: upprepning (rep) för egna uppgifter. Rena funktioner: ingen DB, inga skrivningar, inga nätanrop.
 * rep = {freq: day|weekday|week|month|custom, every: 1-99 (custom), unit: d|w|m (custom), wd: 1-7 (week, ISO-veckodag),
 *        dom: 1-31 (month; custom m valfritt), end: none|count|until, end_n: 1-999 (count), end_until: Y-m-d (until), done_n: >=0}.
 * done_n räknas av anroparen inklusive tillfället som nu är klart, innan dashboard_attgora_rep_next() anropas.
 * Inkluderas bara av dashboard_attgora.php och tester.
 */

/** Validerar och normaliserar en rep. Null om något fält är ogiltigt. Irrelevanta fält får sina standardvärden. */
function dashboard_attgora_rep_ok(array $in): ?array
{
    $freq = $in['freq'] ?? null;
    if (!is_string($freq) || !in_array($freq, ['day', 'weekday', 'week', 'month', 'custom'], true)) {
        return null;
    }
    $rep = ['freq' => $freq, 'every' => 1, 'unit' => '', 'wd' => 0, 'dom' => 0, 'end' => 'none', 'end_n' => 0, 'end_until' => '', 'done_n' => 0];

    $done = dashboard_attgora_rep_int($in['done_n'] ?? 0, 0, 100000);
    if ($done === null) {
        return null;
    }
    $rep['done_n'] = $done;

    if ($freq === 'custom') {
        $every = dashboard_attgora_rep_int($in['every'] ?? null, 1, 99);
        $unit = $in['unit'] ?? null;
        if ($every === null || !is_string($unit) || !in_array($unit, ['d', 'w', 'm'], true)) {
            return null;
        }
        $rep['every'] = $every;
        $rep['unit'] = $unit;
        if ($unit === 'm' && !in_array($in['dom'] ?? null, ['', 0, null], true)) { // '', 0 och null = ingen ankardag (rep_ok är idempotent)
            // Valfri ankardag för månadsserien, så att en serie som startat den 31:a inte driver till den 28:e.
            $dom = dashboard_attgora_rep_int($in['dom'], 1, 31);
            if ($dom === null) {
                return null;
            }
            $rep['dom'] = $dom;
        }
    } elseif ($freq === 'week') {
        $wd = dashboard_attgora_rep_int($in['wd'] ?? null, 1, 7);
        if ($wd === null) {
            return null;
        }
        $rep['wd'] = $wd;
    } elseif ($freq === 'month') {
        $dom = dashboard_attgora_rep_int($in['dom'] ?? null, 1, 31);
        if ($dom === null) {
            return null;
        }
        $rep['dom'] = $dom;
    }

    $end = $in['end'] ?? 'none';
    if ($end === 'count') {
        $n = dashboard_attgora_rep_int($in['end_n'] ?? null, 1, 999);
        if ($n === null) {
            return null;
        }
        $rep['end'] = 'count';
        $rep['end_n'] = $n;
    } elseif ($end === 'until') {
        $until = $in['end_until'] ?? '';
        if (!is_string($until) || !dashboard_attgora_rep_date_ok($until)) {
            return null;
        }
        $rep['end'] = 'until';
        $rep['end_until'] = $until;
    } elseif ($end !== 'none') {
        return null;
    }

    return $rep;
}

/**
 * Nästa tillfälle efter $due (Y-m-d eller Y-m-d H:i, klockslaget behålls), aldrig före $today (Y-m-d).
 * '' om serien är slut (antal eller slutdatum nått) eller om rep/datum är ogiltiga.
 * Månad: den 31:a klipps till sista dagen i månaden, men ankaret är fast så serien driver inte.
 * Vardag hoppar över lör/sön. shortcut: steg för steg från $due, så en mycket gammal serie kostar ett varv per missat tillfälle.
 */
function dashboard_attgora_rep_next(array $rep, string $due, string $today): string
{
    $r = dashboard_attgora_rep_ok($rep);
    $date = substr($due, 0, 10);
    $time = substr($due, 10);
    if ($r === null || !dashboard_attgora_rep_date_ok($date) || !dashboard_attgora_rep_date_ok($today)
        || ($time !== '' && preg_match('/^ ([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1)) {
        return '';
    }
    if ($r['end'] === 'count' && $r['done_n'] >= $r['end_n']) {
        return '';
    }

    $utc = new DateTimeZone('UTC');
    $anchor = $r['dom'] > 0 ? $r['dom'] : (int) substr($date, 8, 2);
    $step = static function (DateTimeImmutable $x) use ($r, $anchor): DateTimeImmutable {
        switch ($r['freq']) {
            case 'day':
                return $x->modify('+1 day');
            case 'weekday':
                do {
                    $x = $x->modify('+1 day');
                } while ((int) $x->format('N') > 5);

                return $x;
            case 'week':
                // Nästa dag med rätt veckodag, strikt efter $x; aligned tillfälle ger +7 dagar.
                return $x->modify('+' . ((($r['wd'] - (int) $x->format('N')) + 6) % 7 + 1) . ' days');
            case 'month':
            case 'custom':
                if ($r['freq'] === 'custom' && $r['unit'] !== 'm') {
                    return $x->modify('+' . ($r['unit'] === 'w' ? 7 * $r['every'] : $r['every']) . ' days');
                }
                $months = $r['freq'] === 'month' ? 1 : $r['every'];
                $first = $x->modify('first day of this month')->modify('+' . $months . ' months');

                return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($anchor, (int) $first->format('t')));
        }

        return $x;
    };

    $c = $step(DateTimeImmutable::createFromFormat('!Y-m-d', $date, $utc));
    for ($laps = 0; $c->format('Y-m-d') < $today; $laps++) {
        if ($laps >= 5000) { // gammalt startdatum: avbryt i stället för hundratusentals varv; serien är slut
            return '';
        }
        $c = $step($c);
    }
    $next = $c->format('Y-m-d');
    if ($r['end'] === 'until' && $next > $r['end_until']) {
        return '';
    }

    return $next . $time;
}

/** Svensk text för upprepningen, t.ex. «Varje månad den 18:e». '' om rep är ogiltig. */
function dashboard_attgora_rep_label(array $rep): string
{
    $r = dashboard_attgora_rep_ok($rep);
    if ($r === null) {
        return '';
    }
    $ord = static fn (int $n): string => $n . (in_array($n % 100, [11, 12], true) ? ':e' : (in_array($n % 10, [1, 2], true) ? ':a' : ':e'));
    $days = [1 => 'måndag', 2 => 'tisdag', 3 => 'onsdag', 4 => 'torsdag', 5 => 'fredag', 6 => 'lördag', 7 => 'söndag'];

    if ($r['freq'] === 'day') {
        return 'Varje dag';
    }
    if ($r['freq'] === 'weekday') {
        return 'Varje vardag';
    }
    if ($r['freq'] === 'week') {
        return 'Varje ' . $days[$r['wd']];
    }
    if ($r['freq'] === 'month') {
        return 'Varje månad den ' . $ord($r['dom']);
    }

    $noun = ['d' => 'dag', 'w' => 'vecka', 'm' => 'månad'][$r['unit']];
    $text = match (true) {
        $r['every'] === 1 => 'Varje ' . $noun,
        $r['every'] === 2 => 'Varannan ' . $noun,
        default => 'Var ' . $ord($r['every']) . ' ' . $noun,
    };
    if ($r['unit'] === 'm' && $r['dom'] > 0) {
        $text .= ' den ' . $ord($r['dom']);
    }

    return $text;
}

/** Läser rep ur ett POST-formulär. rep_freq tomt eller 'none' ger null (ingen upprepning). */
function dashboard_attgora_rep_from_post(array $post): ?array
{
    $freq = $post['rep_freq'] ?? '';
    if (!is_string($freq) || $freq === '' || $freq === 'none') {
        return null;
    }

    return dashboard_attgora_rep_ok([
        'freq' => $freq,
        'every' => $post['rep_every'] ?? 1,
        'unit' => $post['rep_unit'] ?? '',
        'wd' => $post['rep_wd'] ?? null,
        'dom' => $post['rep_dom'] ?? null,
        'end' => $post['rep_end'] ?? 'none',
        'end_n' => $post['rep_end_n'] ?? null,
        'end_until' => $post['rep_end_until'] ?? '',
        'done_n' => 0,
    ]);
}

/** Heltal (int eller sträng med bara siffror) inom [min, max], annars null. */
function dashboard_attgora_rep_int(mixed $v, int $min, int $max): ?int
{
    if (is_int($v)) {
        $n = $v;
    } elseif (is_string($v) && preg_match('/^\d{1,6}$/', trim($v)) === 1) {
        $n = (int) trim($v);
    } else {
        return null;
    }

    return $n >= $min && $n <= $max ? $n : null;
}

/** Giltigt datum Y-m-d (kalenderkontroll: 2026-02-31 är ogiltigt). */
function dashboard_attgora_rep_date_ok(string $d): bool
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1) {
        return false;
    }

    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}
