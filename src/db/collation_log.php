<?php

declare(strict_types=1);

/**
 * Ärende #1486: «Illegal mix of collations» (MySQL 1267/1270/1271) sa inte vilken fråga eller vilken kod som körde den.
 * Db-omslagen anropar flow_collation_note() innan felet kastas vidare (oförändrat). Posten (normaliserad SQL och anropare)
 * hänger vid undantagsobjektet och läses av flow_log_uncaught(). Parametervärden sparas aldrig. Inga databasfrågor, inga filer.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Fel 1267, 1270 och 1271 är «Illegal mix of collations». Kollar MySQL-koden, SQLSTATE-koden och texten. */
function flow_collation_error(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $code = is_array($e->errorInfo ?? null) ? (int) ($e->errorInfo[1] ?? 0) : 0;
    if (in_array($code, [1267, 1270, 1271], true)) {
        return true;
    }

    return stripos($e->getMessage(), 'Illegal mix of collations') !== false;
}

/**
 * SQL utan värden: strängar, hex (X'09', 0x..), tal och kommentarer blir ?. Identifierare, `backticks`, nyckelord och
 * platshållare står kvar. Ett oavslutat citat eller en oavslutad kommentar maskar resten. Kapas vid 600 tecken.
 */
function flow_collation_sql_norm(string $sql): string
{
    $out = '';
    $n = strlen($sql);
    $i = 0;
    while ($i < $n) {
        $c = $sql[$i];
        $next = $i + 1 < $n ? $sql[$i + 1] : '';
        if ($c === '`') { // identifierare: behålls, `` är ett citerat backtick
            $end = $i + 1;
            while ($end < $n) {
                if ($sql[$end] === '`') {
                    if (($sql[$end + 1] ?? '') === '`') {
                        $end += 2;
                        continue;
                    }
                    break;
                }
                $end++;
            }
            $out .= $end < $n ? substr($sql, $i, $end - $i + 1) : '`?'; // oavslutad: inget läcker
            $i = $end + 1;
            continue;
        }
        if ($c === "'" || $c === '"' || (($c === 'x' || $c === 'X' || $c === 'b' || $c === 'B') && $next === "'" && !flow_collation_ident_before($sql, $i))) {
            $q = $c === "'" || $c === '"' ? $c : "'";
            $j = $i + ($q === $c ? 1 : 2);
            while ($j < $n) {
                if ($sql[$j] === '\\') {
                    // Escaped citattecken eller dubbelt snedstreck är en del av strängen. Annars (t.ex. \ före mellanslag, NO_BACKSLASH_ESCAPES) är snedstrecket bara ett tecken.
                    $nx = $sql[$j + 1] ?? '';
                    $j += ($nx === $q || $nx === '\\') ? 2 : 1;
                    continue;
                }
                if ($sql[$j] === $q) {
                    if (($sql[$j + 1] ?? '') === $q) { // '' är ett citattecken i strängen
                        $j += 2;
                        continue;
                    }
                    break;
                }
                $j++;
            }
            $out .= '?';
            $i = $j + 1; // oavslutat: $j >= $n, resten är maskad
            continue;
        }
        if (($c === '-' && $next === '-') || $c === '#') {
            $nl = strpos($sql, "\n", $i);
            $out .= ' ';
            $i = $nl === false ? $n : $nl;
            continue;
        }
        if ($c === '/' && $next === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $out .= ' ';
            $i = $end === false ? $n : $end + 2;
            continue;
        }
        if ($c === '0' && ($next === 'x' || $next === 'X') && !flow_collation_ident_before($sql, $i)
            && preg_match('/\G0[xX][0-9A-Fa-f]*/', $sql, $m, 0, $i) === 1) {
            $out .= '?';
            $i += strlen($m[0]);
            continue;
        }
        if (ctype_digit($c) && !flow_collation_ident_before($sql, $i)) {
            // Hela talet med eventuell bokstavssvans (0b1010, 12abc, 5.e2) blir ett ?: inget av värdet står kvar.
            preg_match('/\G\d+(?:\.\d*)?(?:[eE][+-]?\d+)?[A-Za-z0-9_]*/', $sql, $m, 0, $i);
            $out .= '?';
            $i += max(1, strlen($m[0] ?? ''));
            continue;
        }
        $out .= $c;
        $i++;
    }
    $out = trim(preg_replace('/\s+/', ' ', $out) ?? '');

    return strlen($out) > 600 ? substr($out, 0, 600) . '…' : $out;
}

/** Tecknet före $i hör till ett ord (t.ex. tabell2, a1): då är siffran eller x inte en literal. */
function flow_collation_ident_before(string $sql, int $i): bool
{
    return $i > 0 && (ctype_alnum($sql[$i - 1]) || $sql[$i - 1] === '_' || $sql[$i - 1] === '$');
}

/** Första ramen utanför db-omslagen och felloggen: fil:rad (relativt roten) där frågan startades. */
function flow_collation_caller(Throwable $e): string
{
    $root = dirname(__DIR__, 2); // FLOW_ROOT är «src/..» och passar inte mot ramarnas sökvägar
    $skip = [$root . '/src/db.php', $root . '/src/security.php', $root . '/src/db/'];
    foreach ($e->getTrace() as $f) { // ramens fil:rad är anropsstället, så första ramen utanför omslagen är anroparen
        $file = (string) ($f['file'] ?? '');
        if ($file === '') {
            continue;
        }
        $in = false;
        foreach ($skip as $s) {
            if ($file === $s || (str_ends_with($s, '/') && str_starts_with($file, $s))) {
                $in = true;
                break;
            }
        }
        if (!$in) {
            return (str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : basename($file)) . ':' . (int) ($f['line'] ?? 0);
        }
    }

    return '';
}

/** Anropas i omslagens catch-block. Kastar aldrig, ändrar inget och sparar högst 8 poster åt gången. */
function flow_collation_note(Throwable $e, string $sql): void
{
    try {
        if (!flow_collation_error($e)) {
            return;
        }
        $map = $GLOBALS['_FLOW_COLLATION_NOTES'] ?? null;
        if (!$map instanceof WeakMap) {
            $map = $GLOBALS['_FLOW_COLLATION_NOTES'] = new WeakMap();
        }
        if (isset($map[$e]) || count($map) >= 8) {
            return;
        }
        $map[$e] = ['sql_norm' => flow_collation_sql_norm($sql), 'sql_caller' => flow_collation_caller($e)];
    } catch (Throwable) {
    }
}

/** @return array{sql_norm?:string,sql_caller?:string} Posten för undantaget eller något i dess previous-kedja, annars tomt. */
function flow_collation_context(Throwable $e): array
{
    try {
        $map = $GLOBALS['_FLOW_COLLATION_NOTES'] ?? null;
        for ($depth = 0; $e !== null && $map instanceof WeakMap && $depth < 5; $depth++, $e = $e->getPrevious()) {
            if (isset($map[$e])) {
                return $map[$e];
            }
        }
    } catch (Throwable) {
    }

    return [];
}
