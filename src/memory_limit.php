<?php

declare(strict_types=1);

/**
 * Höj PHP:s memory_limit på webben (Loopia: 96M som standard, paketet tillåter 256M).
 * Sänker aldrig. -1 (obegränsat) och okänt värde lämnas orört. Ingen hemlighet.
 */

/** Byte för ett ini-värde som 96M, 1G, 512K eller 1048576. -1 = obegränsat, null = okänt. */
function flow_memory_limit_bytes(string $raw): ?int
{
    $raw = strtolower(trim($raw));
    if (preg_match('/\A(-?\d+)([kmg]?)\z/', $raw, $m) !== 1) {
        return null;
    }
    $n = (int) $m[1];
    if ($n < 0) {
        return -1;
    }

    return $n * ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824][$m[2]];
}

/** Höj till $target om nuvarande gräns är lägre. Returnerar effektiv gräns. */
function flow_raise_memory_limit(string $target = '256M'): string
{
    $current = (string) ini_get('memory_limit');
    $have = flow_memory_limit_bytes($current);
    $want = flow_memory_limit_bytes($target);
    if ($have !== null && $want !== null && $want > 0 && $have !== -1 && $have < $want) {
        @ini_set('memory_limit', $target);
    }

    return (string) ini_get('memory_limit');
}
