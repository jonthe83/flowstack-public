<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Läscache för Fortnox under Spara/Fakturera (#1411), utan att röra src/fortnox/ (skyddad, byte för byte orörd).
 *
 * Samma GET (konto + sökväg inkl. querystring) svaras en gång. Varje skrivning (POST, PUT, DELETE) tömmer cachen före och
 * efter. Ett fel cachas inte. Av utanför kor().
 *
 * Fångar GET genom FortnoxAPI:s befintliga testsöm $GLOBALS['_FLOW_FORTNOX_REQUEST'] (anropas i FortnoxAPI::request efter
 * normalisering av body, testlead-skydd, GET-spärr och scope-spärr). Kroken ligger bara under kor() och återställs i finally.
 * Fanns en krok redan (test) anropas den vidare. Annars går anropet till FortnoxAPI:s eget request via reflektion, med kroken
 * borttagen och retried=true: omförsök vid 429 sker då i det yttre request(), som förut, och ett anrop försöks lika många gånger.
 *
 * Kroken räknas av flow_fortnox_leveransdatum_may_call() som "får anropa". Därför läggs den bara när den funktionen redan
 * svarar ja (live och tokens finns); annars körs $fn utan cache.
 *
 * Kroken läses också av af_ordrar_payout_api (ordrar_payout.php), som Spara/Fakturera når via ordrar_payouts_credit_locked.
 * Med kroken satt tar den då grenen new FortnoxAPI(fortnox_account(company)) i stället för fortnox_api_for($row). Det är
 * likvärdigt: båda ger samma konto (flow_ordrar_fortnox_account delegerar till af_ordrar_fortnox_account), och förkontrollerna
 * i fortnox_api_for (konfigurationsfil och tokens) är samma som may_call() redan krävt innan kroken lades.
 */
final class FlowOrdrarLascache
{
    /** @var array<string, mixed>|null GET-svar (nyckel konto + sökväg). null = av. */
    private static ?array $cache = null;

    /** Släng cachade läsningar när något annat kan ha skrivit under tiden (till exempel efter en låsväntan). */
    public static function glom(): void
    {
        if (self::$cache !== null) {
            self::$cache = [];
        }
    }

    public static function kor(callable $fn): mixed
    {
        if (self::$cache !== null || !class_exists('FortnoxAPI', false)) {
            return $fn();
        }
        $key = '_FLOW_FORTNOX_REQUEST';
        $prev = isset($GLOBALS[$key]) && is_callable($GLOBALS[$key]) ? $GLOBALS[$key] : null;
        if ($prev === null && !(function_exists('flow_fortnox_leveransdatum_may_call') && flow_fortnox_leveransdatum_may_call())) {
            return $fn();
        }
        $hadKey = array_key_exists($key, $GLOBALS);
        $orig = $GLOBALS[$key] ?? null;
        $hook = null;
        $hook = static function (string $method, string $path, ?array $body = null) use ($prev, $key, &$hook): mixed {
            $api = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['object'] ?? null;
            $call = static function () use ($prev, $key, &$hook, $api, $method, $path, $body): mixed {
                if ($prev !== null) {
                    return $prev($method, $path, $body);
                }
                if (!$api instanceof FortnoxAPI) {
                    throw new LogicException('FlowOrdrarLascache: kroken får bara anropas från FortnoxAPI::request.');
                }
                unset($GLOBALS[$key]);
                try {
                    return (new ReflectionMethod(FortnoxAPI::class, 'request'))->invoke($api, $method, $path, $body, true);
                } finally {
                    $GLOBALS[$key] = $hook;
                }
            };
            if (!$api instanceof FortnoxAPI) {
                return $call();
            }
            if ($method !== 'GET') {
                self::$cache = [];
                try {
                    return $call();
                } finally {
                    self::$cache = [];
                }
            }
            $account = (new ReflectionProperty(FortnoxAPI::class, 'account'))->getValue($api);
            $id = $account . ' ' . $path;
            if (array_key_exists($id, self::$cache ?? [])) {
                return self::$cache[$id];
            }
            $res = $call();
            if (self::$cache !== null) {
                self::$cache[$id] = $res;
            }

            return $res;
        };
        self::$cache = [];
        $GLOBALS[$key] = $hook;
        try {
            return $fn();
        } finally {
            self::$cache = null;
            if (($GLOBALS[$key] ?? null) === $hook) {
                if ($hadKey) {
                    $GLOBALS[$key] = $orig;
                } else {
                    unset($GLOBALS[$key]);
                }
            }
        }
    }
}
