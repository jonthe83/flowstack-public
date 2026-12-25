<?php

/**
 * Förnyelse av Fortnox-token.
 *
 * Flyttat oförändrat ur src/fortnox.php (filuppdelning, KOM-124). Laddas av fasaden src/fortnox.php.
 * Ingen strict_types här: src/fortnox.php har ingen, och flytten ska inte ändra typtvånget.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Ett refresh-anrop i taget, för båda bolagen.
 * Access-token återanvänds tills den är nära utgång. Ett avvisat refresh
 * skickas inte igen: Fortnox drar in hela kopplingen om ett gammalt refresh används.
 *
 * @param callable(string):array $exchange
 */
function flow_fortnox_oauth_refresh(string $account, callable $exchange): string
{
    if (function_exists('flow_kontakt_quiet') && flow_kontakt_quiet()) {
        flow_kontakt_side_effect_note('fortnox');
        throw new LogicException('Fortnox är avstängt under sammanslagning och import.');
    }
    if (!empty($GLOBALS['_FLOW_FORTNOX_SCOPE_DENIED'])) {
        throw new LogicException('Fortnox-scope saknas. Ingen ny inloggning.');
    }
    if ($account === 'App') {
        return flow_fortnox_app_oauth_refresh('flow_fortnox_app_exchange_refresh'); // gemensamma appen: egen rad och eget lås
    }
    $account = flow_fortnox_token_account_key($account);
    return flow_fortnox_tokens_with_lock(static function () use ($account, $exchange): string {
        // Färsk läsning under låset: en annan process kan ha roterat. Ingen import från fil till SQL här.
        $state = flow_fortnox_tokens_state(true);
        $sql = $state['sql'];
        $file = flow_secret_file_fallback();
        if (!$sql && !$file) {
            // Flows filer, markör och gamla sökvägar gäller bara tenant 1. Utan egen rad är kunden inte kopplad.
            throw new Exception('Fortnox-token saknas för ' . $account);
        }
        if (!$sql) {
            if (flow_fortnox_tokens_sql_marked()) {
                // Token ligger i SQL men går inte att läsa nu. tokens.json har ett gammalt refresh: skicka det aldrig.
                if (function_exists('flow_log_app_error')) {
                    flow_log_app_error('fortnox', 'Fortnox OAuth: tenant_secrets svarar inte (' . $state['status'] . '), ingen refresh från fil');
                }
                throw new Exception('Ingen kontakt med Fortnox-token i databasen (' . $state['status'] . ')');
            }
            flow_fortnox_tokens_migrate_unlocked();
            $state['store'] = flow_fortnox_tokens_file_store();
        }
        $store = $state['store'];
        $row = $store[$account] ?? [];
        if (!is_array($row)) {
            $row = ['refresh_token' => flow_fortnox_token_refresh_value($row)];
        }
        $now = time();
        $access = trim((string) ($row['access_token'] ?? ''));
        $expires = (int) ($row['expires_at'] ?? 0);
        if ($access !== '' && $expires > $now + 90) {
            return $access;
        }
        $refresh = flow_fortnox_token_refresh_value($row);
        if ($refresh === '') {
            throw new Exception('Fortnox-token saknas för ' . $account);
        }
        $rejected = (string) ($row['rejected_refresh_sha256'] ?? '');
        if ($rejected !== '' && hash_equals($rejected, hash('sha256', $refresh))) {
            throw new Exception('Fortnox behöver kopplas om för ' . $account);
        }
        $exchanged = $exchange($refresh);
        if (!is_array($exchanged)) {
            $exchanged = ['ok' => false, 'transient' => true, 'status' => 0];
        }
        $status = (int) ($exchanged['status'] ?? 0);
        $transient = !empty($exchanged['transient']) || $status === 0 || $status === 429 || $status >= 500;
        $newAccess = trim((string) ($exchanged['access_token'] ?? ''));
        if (!empty($exchanged['ok']) && $newAccess !== '') {
            $rotated = trim((string) ($exchanged['refresh_token'] ?? ''));
            if ($rotated !== '') {
                $row['refresh_token'] = $rotated;
            }
            $row['access_token'] = $newAccess;
            $ttl = (int) ($exchanged['expires_in'] ?? 3600);
            if ($ttl < 120) {
                $ttl = 3600;
            }
            $row['expires_at'] = $now + $ttl;
            unset($row['rejected_refresh_sha256'], $row['rejected_at']);
            $store[$account] = $row;
            if ($file) {
                $GLOBALS['_FLOW_FORTNOX_TOKENS_MEMORY'] = $store;
            }
            if (!flow_fortnox_tokens_save($sql, $store)) {
                throw new Exception('Fortnox-token kunde inte sparas');
            }
            return $newAccess;
        }
        if ($transient) {
            // Orsaken (curl-fel eller HTTP-kod, aldrig token) visas och loggas.
            $detail = trim((string) ($exchanged['detail'] ?? ('HTTP ' . $status)));
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error('fortnox', 'Fortnox OAuth: ' . $detail);
            }
            throw new Exception('Ingen kontakt med Fortnox OAuth (' . $detail . ')');
        }
        $row['rejected_refresh_sha256'] = hash('sha256', $refresh);
        $row['rejected_at'] = $now;
        $store[$account] = $row;
        flow_fortnox_tokens_save($sql, $store);
        throw new Exception('Fortnox behöver kopplas om för ' . $account);
    });
}
