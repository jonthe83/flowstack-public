<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/../normalize.php';

/**
 * Gemensam sökform för alla listsökningar: fold (å/ä/ö viks), telefonsiffror i nationell form,
 * sökart och kompakt fastighetsbeteckning ("vibblaby 1:23" → "vibblaby1:23").
 * Samma regler som JS-komponenten assets/js/flow-search.js (FlowSearch.fold).
 */

/**
 * @return array{fold:string,digits:string,kind:string,compact:string}
 */
function flow_search_norm(string $q): array
{
    $fold = flow_norm_fold($q);
    $compactRaw = preg_replace('/[\s().\-]/u', '', trim($q)) ?? '';
    $bare = preg_replace('/\D/', '', $q) ?? '';

    if (trim($q) === '') {
        $kind = 'empty';
    } elseif (str_contains($q, '@') && preg_match('/\s/u', $q) !== 1 && !str_starts_with(trim($q), '@')) {
        $kind = 'email';
    } elseif (preg_match('/^\+?\d+$/', $compactRaw) === 1 && strlen($bare) >= 4
        && (strlen($bare) >= 6 || str_starts_with($compactRaw, '+') || str_starts_with($bare, '0')
            || (str_starts_with($bare, '46') && strlen($bare) >= 9))) {
        $kind = 'phone';
    } else {
        $kind = 'text';
    }

    $digits = $bare;
    if ($kind === 'phone') {
        // Nationell form: +46 och 0046 blir 0…, så samma nummer ger samma nyckel oavsett skrivsätt.
        if (str_starts_with($digits, '0046')) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '46') && strlen($digits) >= 9) {
            $digits = '0' . substr($digits, 2);
        }
    }

    return [
        'fold' => $fold,
        'digits' => $digits,
        'kind' => $kind,
        'compact' => flow_search_compact($fold),
    ];
}

/** Fastighetsbeteckning: blanksteg runt ':' och före 'nummer:' bort ("vibblaby 1:23" → "vibblaby1:23"). */
function flow_search_compact(string $fold): string
{
    $s = preg_replace('/\s*:\s*/', ':', $fold) ?? $fold;

    return preg_replace('/\s+(?=\d+:)/', '', $s) ?? $s;
}

/**
 * LIKE-mönster med ! som escape. Returnerar bara den escapade texten: lägg % runt den i anropet
 * och använd `LIKE ? ESCAPE '!'`. Ett bakstreck som escape ger PDOException i MySQL.
 */
function flow_search_like(string $q): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
}

/** Siffror och e-post räcker med ett tecken, övrig text kräver två. */
function flow_search_min_len(string $q): int
{
    $n = flow_search_norm($q);
    if ($n['kind'] === 'email') {
        return 1;
    }
    if ($n['digits'] !== '' && preg_match('/^[\d\s+().\-]+$/u', trim($q)) === 1) {
        return 1;
    }

    return 2;
}
