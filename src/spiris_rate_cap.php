<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Appens gemensamma anropstak mot Spiris: alla kunder delar en klient, och Spiris tillåter 600 anrop/min per klient och endpoint.
 * Taket är 500/min totalt (glidande 60 s), i en fil med flock (ingen DB, ingen tenant_id: det är ett faktum om hela klienten).
 * Fail closed: går katalogen, filen eller låset inte att få nekas anropet. 429/ErrorCode 4010 blockerar alla kunder i Retry-After
 * sekunder (flow_spiris_rate_block). Token-endpointen (identity.vismaonline.com) räknas inte.
 * shortcut: taket gäller per webbserver (filen ligger i flow_data_dir()/spiris-rate; flow_data_dir() är redan data/.private), uppgradera till en DB-tabell vid fler än en webbserver.
 * Test: $GLOBALS['_FLOW_SPIRIS_RATE_DIR'] pekar på en egen katalog.
 */

const FLOW_SPIRIS_RATE_CAP = 500;
const FLOW_SPIRIS_RATE_WINDOW = 60;
const FLOW_SPIRIS_RATE_BLOCK_MAX = 900;
const FLOW_SPIRIS_RATE_TEXT = 'Spiris tar inte emot fler anrop just nu. Försök igen om en minut.';

function flow_spiris_rate_dir(): string
{
    $d = $GLOBALS['_FLOW_SPIRIS_RATE_DIR'] ?? null;

    return is_string($d) && $d !== '' ? $d : flow_data_dir() . '/spiris-rate';
}

/**
 * Läs-ändra-skriv under LOCK_EX. null = otillgängligt (fail closed). $fn tar tillståndet och returnerar [nytt tillstånd, resultat].
 *
 * @param callable(array{t:list<int>,until:int}):array{0:array{t:list<int>,until:int},1:mixed} $fn
 */
function flow_spiris_rate_locked(callable $fn): mixed
{
    $dir = flow_spiris_rate_dir();
    $fh = false;
    if ((is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir)) && is_writable($dir)) {
        $fh = @fopen($dir . '/rate.json', 'c+');
    }
    if ($fh === false || !flock($fh, LOCK_EX)) {
        if (is_resource($fh)) {
            fclose($fh);
        }
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('spiris', 'Spiris anropstak otillgängligt (anropet nekas)');
        }

        return null;
    }
    try {
        @chmod($dir . '/rate.json', 0600);
        $j = json_decode((string) stream_get_contents($fh), true);
        $state = ['t' => [], 'until' => 0];
        if (is_array($j)) {
            // En trasig fil nollställs (vi håller låset); bara heltal i tillståndet.
            $state['t'] = array_values(array_filter(is_array($j['t'] ?? null) ? $j['t'] : [], 'is_int'));
            $state['until'] = (int) ($j['until'] ?? 0);
        }
        [$new, $result] = $fn($state);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($new));
        fflush($fh);

        return $result;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/** Tar ett anrop ur taket. Falskt = nekat (taket nått, blockerat av Spiris eller otillgängligt): inget HTTP-anrop får göras. */
function flow_spiris_rate_take(?int $now = null): bool
{
    $now ??= time();

    return flow_spiris_rate_locked(static function (array $s) use ($now): array {
        $s['t'] = array_values(array_filter($s['t'], static fn (int $t): bool => $t > $now - FLOW_SPIRIS_RATE_WINDOW));
        if ($s['until'] > $now || count($s['t']) >= FLOW_SPIRIS_RATE_CAP) {
            return [$s, false];
        }
        $s['t'][] = $now;

        return [$s, true];
    }) === true;
}

/** Spiris sa stopp (429/4010): alla kunder pausar $seconds (1-900). Slår klampen till loggas bara siffrorna. */
function flow_spiris_rate_block(int $seconds, ?int $now = null): void
{
    $clamped = max(1, min(FLOW_SPIRIS_RATE_BLOCK_MAX, $seconds));
    if ($clamped !== $seconds && function_exists('flow_log_app_error')) {
        flow_log_app_error('spiris', 'Spiris Retry-After ' . $seconds . ' s klampad till ' . $clamped . ' s');
    }
    $until = ($now ?? time()) + $clamped;
    flow_spiris_rate_locked(static function (array $s) use ($until): array {
        $s['until'] = max($s['until'], $until);

        return [$s, true];
    });
}
