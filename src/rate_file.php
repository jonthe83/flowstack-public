<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Anropstak med fasta fönster i en liten textfil under flow_data_dir()/rate/, alltså data/.private/rate/ (flock). Ingen SQL, ingen JSON, ingen ny tabell.
 * Används av fellogg-API:t (som inte får skriva i SQL) och av GitHub-taket för buggrapporter.
 * Filen har en rad per fönster: «fönstersekunder fönsternummer antal».
 *
 * @param array<int, int> $limits fönster i sekunder => högsta antal i fönstret
 * @param bool $take sant: räkna anropet när det ryms. falskt: bara titta.
 * @return bool sant om anropet ryms i alla fönster. Går filen inte att låsa är svaret falskt (stängt, aldrig öppet).
 */
function flow_rate_file_take(string $name, array $limits, bool $take = true, ?int $now = null): bool
{
    if (preg_match('/\A[a-z0-9_-]{1,64}\z/', $name) !== 1) {
        return false;
    }
    $now ??= function_exists('flow_fellogg_now') ? flow_fellogg_now() : time(); // test styr klockan med $GLOBALS['_FLOW_NOW']
    $dir = flow_data_dir() . '/rate';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $fh = @fopen($dir . '/' . $name . '.cnt', 'c+');
    if ($fh === false) {
        return false;
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);

        return false;
    }
    try {
        $seen = [];
        foreach (explode("\n", (string) stream_get_contents($fh)) as $line) {
            if (preg_match('/\A(\d+) (\d+) (\d+)\z/', trim($line), $m) === 1) {
                $seen[(int) $m[1]] = [(int) $m[2], (int) $m[3]];
            }
        }
        $next = [];
        foreach ($limits as $window => $max) {
            $bucket = intdiv($now, max(1, (int) $window));
            $count = ($seen[$window][0] ?? -1) === $bucket ? $seen[$window][1] : 0;
            if ($count >= $max) {
                return false;
            }
            $next[] = $window . ' ' . $bucket . ' ' . ($count + 1);
        }
        if ($take) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, implode("\n", $next) . "\n");
            fflush($fh);
        }

        return true;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Hur många anrop som räknats i det nuvarande fönstret per fönster (bara läsning, inget skapas). Samma fil som flow_rate_file_take.
 *
 * @param list<int> $windows fönster i sekunder
 * @return array<int, int> fönster => antal
 */
function flow_rate_file_counts(string $name, array $windows, ?int $now = null): array
{
    $now ??= function_exists('flow_fellogg_now') ? flow_fellogg_now() : time();
    $out = array_fill_keys($windows, 0);
    $path = flow_data_dir() . '/rate/' . $name . '.cnt';
    if (preg_match('/\A[a-z0-9_-]{1,64}\z/', $name) !== 1 || !is_file($path)) {
        return $out;
    }
    foreach (explode("\n", (string) @file_get_contents($path)) as $line) {
        if (preg_match('/\A(\d+) (\d+) (\d+)\z/', trim($line), $m) === 1 && isset($out[(int) $m[1]]) && intdiv($now, max(1, (int) $m[1])) === (int) $m[2]) {
            $out[(int) $m[1]] = (int) $m[3];
        }
    }

    return $out;
}
