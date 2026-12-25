<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dwd.php';
require_once dirname(__DIR__) . '/platform_status/PlatformStatusDomain.php';

/**
 * Nyckelprov för Google DWD (Mejlkonton, beslut 10/12): verifierar tjänstekontots nyckel med ENBART ett token-utbyte mot oauth2.googleapis.com/token.
 * Ingen data läses, inget API-anrop och inget `sub` (ingen impersonering). Svarets access_token kastas direkt: den sparas, cachas, loggas och
 * returneras aldrig. Resultatet är bara {ok, code, at}; code är `ok` eller en kort felkod, aldrig token, nyckel, key_id eller svarskropp.
 * Resultatet loggas i felloggen (ytan google_nyckelprov) och i platform_status_events (kind google_key, tenant_id 0), som Driftstatus visar för plattformsadmin på flow.
 * Körs av dygnsjobbet i ticken (flow_google_key_probe_daily) och av knappen i Driftstatus (flow_google_key_probe_handle).
 */

const FLOW_GOOGLE_KEY_PROBE_SCOPE = 'https://www.googleapis.com/auth/cloud-platform';
const FLOW_GOOGLE_KEY_PROBE_BUTTON_PER_HOUR = 10;

/** @return array{ok: bool, code: string, at: string} */
function flow_google_dwd_key_probe(): array
{
    $res = static fn (string $code): array => ['ok' => $code === 'ok', 'code' => $code, 'at' => date('Y-m-d H:i:s')];
    $cfg = flow_google_dwd_config();
    if ($cfg === null) {
        return $res('no_config'); // inget HTTP
    }
    $now = time();
    try {
        $jwt = flow_google_jwt_sign(['iss' => $cfg['client_email'], 'scope' => FLOW_GOOGLE_KEY_PROBE_SCOPE, 'aud' => FLOW_GOOGLE_DWD_TOKEN_URL, 'iat' => $now, 'exp' => $now + 3300], $cfg['private_key']);
    } catch (InvalidArgumentException) {
        return $res('sign_failed');
    }
    $r = flow_google_http('POST', FLOW_GOOGLE_DWD_TOKEN_URL, http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt], '', '&', PHP_QUERY_RFC3986), ['Content-Type: application/x-www-form-urlencoded']);
    $ok = $r['code'] === 200 && is_string($r['body']['access_token'] ?? null) && $r['body']['access_token'] !== '';
    $err = is_string($r['body']['error'] ?? null) ? substr((string) preg_replace('/[^a-z_]/', '', (string) $r['body']['error']), 0, 40) : '';
    unset($r['body']['access_token']); // token kastas direkt

    return $res($ok ? 'ok' : ($r['code'] === 0 ? 'network' : ($err !== '' ? $err : 'http_' . $r['code'])));
}

/**
 * Loggar felloggsraden och skriver plattformsposten (conclusion success|failure|pending). Aldrig något annat än kod och tid. Fel i SQL sväljs: provet är inte kritiskt.
 * Fel loggas som warning (gul), inte error: felloggen räknar kund 1 som plattformen, och app.example.com:s kundvy visar bara röda rader, så flows admins ser aldrig raden.
 * Felloggsraden skrivs bara i plattformsscope (knappen): dygnsjobbet kör i en kunds tick och raden skulle då hamna hos den kunden. Dygnsresultatet syns i Driftstatus (tenant 0).
 *
 * @return bool true när plattformsposten skrevs
 */
function flow_google_key_probe_record(string $conclusion, string $code): bool
{
    $code = preg_replace('/[^a-z0-9_]/', '', strtolower($code)) ?? '';
    if ($conclusion !== 'pending' && function_exists('flow_log_app_error') && flow_status_scope()['platform']) {
        flow_log_app_error('google_nyckelprov', $conclusion === 'success' ? 'Google-nyckelprov: ok' : 'Google-nyckelprov: fel ' . $code, ['level' => $conclusion === 'success' ? 'info' : 'warning']);
    }
    try {
        $pdo = flow_status_pdo();
        if ($pdo instanceof PDO) {
            FlowPlatformStatusRepository::on($pdo)->insert(0, [
                'kind' => 'google_key', 'workflow' => 'google_nyckelprov', 'run_id' => '', 'run_url' => '', 'branch' => '', 'sha' => '', 'conclusion' => $conclusion,
                'domain' => null, 'http_code' => null, 'response_ms' => null, 'failed_jobs' => $code,
            ]);

            return true;
        }
    } catch (Throwable) {
        // tabellen saknas: loggraden finns ändå
    }

    return false;
}

/** Kör provet och skriver logg och post. @return array{ok: bool, code: string, at: string} */
function flow_google_key_probe_run(): array
{
    $r = flow_google_dwd_key_probe();
    flow_google_key_probe_record($r['ok'] ? 'success' : 'failure', $r['code']);

    return $r;
}

/** Texten Driftstatus visar för senaste posten ur flow_drift_status_for()['google_key']. */
function flow_google_key_probe_line(array $row): string
{
    $at = (string) ($row['created_at'] ?? '');
    $code = (string) ($row['failed_jobs'] ?? '');

    return match ((string) ($row['conclusion'] ?? '')) {
        'success' => 'Google-nyckel: OK (' . $at . ')',
        'pending' => 'Google-nyckel: provet avbröts (' . $at . ')',
        default => 'Google-nyckel: fel ' . $code . ' (' . $at . ')',
    };
}

/**
 * Dygnsjobbet: högst en gång per dygn (tidszonen ur config, samma som created_at) och bara när nyckelfilen finns på delad värd. Dygnet stämplas FÖRE
 * anropet (en pending-rad), så ett fel eller en avbruten tick inte ger omförsök i varje tick. Stämpeln är global (tenant 0): första kundticken tar den.
 * Anropas bara ur kundgrenen av ticken (flow_tick_tenant_jobs); tenant 1:s egen tick rör aldrig detta.
 *
 * @return array{ok: bool, count: int, skipped?: string}
 */
function flow_google_key_probe_daily(): array
{
    return flow_google_dwd_tick(static function (): array {
        if (!flow_google_dwd_file_present()) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'av'];
        }
        $pdo = flow_status_pdo();
        if (!$pdo instanceof PDO) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'ingen_db'];
        }
        $last = FlowPlatformStatusRepository::on($pdo)->newestAll(1, 'google_key')[0] ?? null;
        if (is_array($last) && str_starts_with((string) ($last['created_at'] ?? ''), date('Y-m-d'))) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'redan_idag'];
        }
        // shortcut: kontrollen ovan och stämpeln är två steg, så två parallella kundtickar kan i värsta fall göra två token-utbyten samma dygn (ett extra anrop, ingen data); upgrade: en unik dagsnyckel.
        if (!flow_google_key_probe_record('pending', '')) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'stampel_misslyckades']; // utan stämpel inget anrop, annars ett prov i varje tick
        }
        $r = flow_google_key_probe_run();

        return ['ok' => $r['ok'], 'count' => 1];
    });
}

/**
 * Dygnsjobbet med egen deadline: flow_google_http kortar sitt 20 s-tak mot $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] (samma mekanism som offertkön),
 * så anropet får aldrig ta mer än jobbets budget eller tickens deadline. Globalen återställs efteråt.
 *
 * @return array{ok: bool, count: int, skipped?: string}
 */
function flow_google_key_probe_tick(float $deadline): array
{
    $prev = $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] ?? null;
    $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = min($deadline, microtime(true) + (function_exists('flow_tick_job_budgets') ? (flow_tick_job_budgets()['google_key_probe'] ?? 5.0) : 5.0));
    try {
        return flow_google_key_probe_daily();
    } finally {
        if ($prev === null) {
            unset($GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE']);
        } else {
            $GLOBALS['_FLOW_QUOTE_DRAIN_DEADLINE'] = $prev;
        }
    }
}

/** Texten efter ett knapptryck ur koden som handlern gav: ok, rate_limited eller en felkod. Tom för okänd/ogiltig kod. */
function flow_google_key_probe_flash(string $code): string
{
    if (preg_match('/\A[a-z0-9_]{1,40}\z/', $code) !== 1) {
        return '';
    }

    return match ($code) {
        'ok' => 'Google-nyckel: OK',
        'rate_limited' => 'För många tester just nu (högst ' . FLOW_GOOGLE_KEY_PROBE_BUTTON_PER_HOUR . ' per timme). Försök igen senare.',
        default => 'Google-nyckel: fel ' . $code,
    };
}

/**
 * Knappen «Testa Google-nyckel» (POST efter CSRF i index.php, action fel.google_nyckel): bara plattformsadmin på flow, högst 10 tryck per timme.
 * Allt annat ger code '' och inget anrop. @return array{ran: bool, code: string}
 */
function flow_google_key_probe_handle(string $method): array
{
    if ($method !== 'POST' || !flow_status_scope()['platform']) {
        return ['ran' => false, 'code' => ''];
    }
    if (!flow_mail_proof_rate_ok(max(1, flow_tenant_id()), 'gkey_probe', FLOW_GOOGLE_KEY_PROBE_BUTTON_PER_HOUR)) {
        return ['ran' => false, 'code' => 'rate_limited'];
    }

    return ['ran' => true, 'code' => flow_google_key_probe_run()['code']];
}
