<?php

declare(strict_types=1);

/**
 * Validerar datum från ett vanligt <input type="date"> (YYYY-MM-DD), valfritt med T HH:MM.
 * Ingen fri tolkning här: svenska uttryck tolkas i webbläsaren (assets/js/datum_sv.js), servern tar bara emot ISO.
 * Returnerar normaliserad sträng eller null.
 */
function flow_datum_iso_giltigt(string $s): ?string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?$/D', $s, $m)) {
        return null;
    }
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    $dag = $m[1] . '-' . $m[2] . '-' . $m[3];
    if (($m[4] ?? '') === '') {
        return $dag;
    }
    if ((int) $m[4] > 23 || (int) $m[5] > 59) {
        return null;
    }
    return $dag . 'T' . $m[4] . ':' . $m[5];
}
