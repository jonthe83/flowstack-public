<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo "Forbidden\n";
    exit;
}

// POST på Inställningar laddar hela legacy-listan, som saknar appvägen: utan den ger Aktivera «Inte tillgänglig.» och Ta bort tar flows gren.
require_once dirname(__DIR__) . '/fortnox_app_oauth.php';
require_once dirname(__DIR__) . '/spiris_app_oauth.php';

/**
 * Kortet Integrationer på Inställningar (KOM-84 PR 2). Bara admin.
 *
 * Status och skrivning gäller bara den inloggade kunden (flow_tenant_private_id()): kundens egen mapp
 * data/.private/tenants/{id}/ och kundens egna rad i tenant_secrets. Nycklar skrivs aldrig ut i HTML (högst de fyra
 * sista tecknen, «sparad · 1234»). Egen domän är bara läsning (DNS-uppslag): ingen skrivning i DNS eller tenant_domains.
 * Sparvägarna är de som appen redan använder (flow_inkorg_llm_key_save, flow_graph_secret_save, flow_secret_put).
 */

const FLOW_INTEG_KEYS = ['fortnox', 'spiris', 'suresms', 'graph', 'xai', 'lantmateriet', 'domain', 'whatsapp'];

function flow_integ_label(string $key): string
{
    return [
        'fortnox' => 'Fortnox',
        'spiris' => 'Spiris',
        'suresms' => 'SureSMS',
        'graph' => 'Microsoft Graph',
        'xai' => 'Grok (xAI)',
        'lantmateriet' => 'Lantmäteriet',
        'domain' => 'Egen domän',
        'whatsapp' => 'WhatsApp Business',
    ][$key] ?? $key;
}

/** «sparad · 1234» (de fyra sista tecknen) när värdet är långt nog, annars bara «sparad». */
function flow_integ_mask(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    return strlen($value) < 12 ? 'sparad' : 'sparad · ' . substr($value, -4);
}

/** @return array<string, mixed> */
function flow_integ_json_read(string $path): array
{
    $raw = is_file($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;

    return is_array($raw) ? $raw : [];
}

/**
 * Skriver en JSON-fil i den inloggade kundens egen mapp (katalog 0700, atomiskt med lås, fil 0600). Vägrar varje
 * sökväg som inte ligger under tenants/{eget id}/. Ett tomt $data ({}) är «frånkopplat»: filen raderas aldrig.
 *
 * @param array<string, mixed> $data
 */
function flow_integ_file_write(string $path, array $data): bool
{
    $own = '/tenants/' . flow_tenant_private_id() . '/';
    if (!str_contains($path, $own) || str_contains($path, '..')) {
        return false;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    $json = json_encode($data === [] ? new stdClass() : $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }
    $mask = umask(0077);
    $ok = flow_shield_write_file($path, $json);
    umask($mask);
    if ($ok) {
        @chmod($path, 0600);
    }

    return $ok;
}

function flow_integ_isolated(): bool
{
    return function_exists('flow_isolation_active') && flow_isolation_active();
}

/** Tar bort kundens egen rad i tenant_secrets. Finns ingen rad (eller ingen SQL) är det redan frånkopplat. */
function flow_integ_secret_drop(string $name): bool
{
    if (flow_integ_isolated()) {
        return true;
    }
    flow_secret_reopen_pdo();
    $status = flow_secret_lookup($name, false)['status'];

    return in_array($status, ['missing', 'unavailable'], true) || flow_secret_delete($name);
}

/** Lantmäteriets funktioner hör till kundmodulen. Andra kunder får «inte tillgänglig», aldrig ett fel. */
function flow_integ_lm_available(): bool
{
    if (!function_exists('flow_lm_has_oauth') && function_exists('flow_ext_require')) {
        try {
            flow_ext_require('lantmateriet/lm_paid.php');
        } catch (Throwable) {
            return false;
        }
    }

    return function_exists('flow_lm_has_oauth') && function_exists('flow_tenant_private_file');
}

/** Kortet Fortnox visar den gemensamma appens väg (nyckel finns, kunden saknar egen uppsättning). Utan nyckel alltid falskt. */
function flow_integ_fortnox_app(): bool
{
    return function_exists('flow_fortnox_app_mode') && flow_fortnox_app_mode();
}

/** Kortet Spiris finns bara när appnyckeln finns (spiris-app.json). Utan den ritas inget kort och Inställningar är oförändrade. */
function flow_integ_spiris_app(): bool
{
    return function_exists('flow_spiris_app_mode') && flow_spiris_app_mode();
}

/**
 * Status per rad, bara läsning.
 *
 * @return array{state: string, note: string}  state: on (ansluten), off (inte ansluten), na (inte tillgänglig)
 */
function flow_integ_status(string $key): array
{
    switch ($key) {
        case 'spiris':
            if (!flow_integ_spiris_app()) {
                return ['state' => 'na', 'note' => ''];
            }
            if (flow_spiris_app_needs_reconnect()) {
                return ['state' => 'off', 'note' => 'Spiris behöver kopplas om'];
            }

            return ['state' => flow_spiris_app_tokens_present() ? 'on' : 'off', 'note' => ''];
        case 'fortnox':
            if (!function_exists('flow_fortnox_tokens_load') || !function_exists('flow_fortnox_tokens_present')) {
                return ['state' => 'na', 'note' => ''];
            }
            if (flow_integ_fortnox_app()) {
                return ['state' => flow_fortnox_app_tokens_present() ? 'on' : 'off', 'note' => ''];
            }
            $have = flow_fortnox_tokens_present(flow_fortnox_tokens_load());

            return ['state' => $have === [] ? 'off' : 'on', 'note' => ''];
        case 'suresms':
            if (!function_exists('flow_suresms_config')) {
                return ['state' => 'na', 'note' => ''];
            }
            $pw = trim((string) (flow_suresms_config()['password'] ?? ''));

            return ['state' => $pw === '' ? 'off' : 'on', 'note' => flow_integ_mask($pw)];
        case 'graph':
            if (!function_exists('flow_graph_configured')) {
                return ['state' => 'na', 'note' => ''];
            }

            return ['state' => flow_graph_configured() ? 'on' : 'off', 'note' => ''];
        case 'xai':
            if (!function_exists('flow_xai_status')) {
                return ['state' => 'na', 'note' => ''];
            }
            // Aldrig någon del av nyckeln: bara om den finns och när den sparades.
            $x = flow_xai_status();
            if ($x['old_file_ignored']) {
                return ['state' => 'off', 'note' => 'Nyckeln ligger i en gammal fil – spara om den här'];
            }

            return ['state' => $x['connected'] ? 'on' : 'off', 'note' => $x['saved_at'] !== '' ? 'sparad ' . $x['saved_at'] : ''];
        case 'lantmateriet':
            if (!flow_integ_lm_available()) {
                return ['state' => 'na', 'note' => ''];
            }

            return ['state' => flow_lm_has_oauth() ? 'on' : 'off', 'note' => ''];
        case 'domain':
            $hosts = flow_integ_own_hosts();

            return ['state' => $hosts === [] ? 'off' : 'on', 'note' => implode(', ', $hosts)];
        case 'whatsapp':
            if (!function_exists('flow_whatsapp_configured')) {
                return ['state' => 'na', 'note' => ''];
            }

            return ['state' => flow_whatsapp_configured() ? 'on' : 'off', 'note' => ''];
    }

    return ['state' => 'na', 'note' => ''];
}

/** @return list<string> kundens egna (inte delade) värdnamn ur tenant_domains. Bara läsning. */
function flow_integ_own_hosts(): array
{
    $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if (!$pdo instanceof PDO || !class_exists('FlowTenantsRepository')) {
        return [];
    }
    try {
        return (new FlowTenantsRepository($pdo))->ownHosts(flow_tenant_private_id(), defined('FLOW_SHARED_HOSTS') ? FLOW_SHARED_HOSTS : []);
    } catch (Throwable) {
        return [];
    }
}

// ---------- Egen domän (bara uppslag) ----------

/** Ett vanligt värdnamn (FQDN, gemener), annars null. Inga IP-adresser, inga interna eller reserverade namn. */
function flow_integ_domain_host(string $raw): ?string
{
    $h = rtrim(strtolower(trim($raw)), '.');
    if ($h === '' || strlen($h) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $h) !== 1) {
        return null;
    }
    $tld = substr($h, (int) strrpos($h, '.') + 1);
    if (in_array($tld, ['local', 'localhost', 'internal', 'intranet', 'lan', 'corp', 'home', 'arpa', 'test', 'invalid', 'example'], true)) {
        return null;
    }

    return $h;
}

/**
 * DNS-uppslag. Tester byter ut det med $GLOBALS['_FLOW_DNS_LOOKUP'] (callable(host, 'CNAME'|'A') ger lista av
 * ['target' => ..] respektive ['ip' => ..]). Ger bara läsning, inga svar skrivs ut.
 *
 * @return list<string> målvärden (CNAME) eller IP-adresser (A), gemener
 */
function flow_integ_dns(string $host, string $type): array
{
    $hook = $GLOBALS['_FLOW_DNS_LOOKUP'] ?? null;
    if (is_callable($hook)) {
        $rows = $hook($host, $type);
    } else {
        $rows = function_exists('dns_get_record') ? @dns_get_record($host, $type === 'CNAME' ? DNS_CNAME : DNS_A) : [];
    }
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $r) {
        $v = is_array($r) ? ($type === 'CNAME' ? ($r['target'] ?? '') : ($r['ip'] ?? '')) : '';
        if (is_string($v) && $v !== '') {
            $out[] = rtrim(strtolower($v), '.');
        }
    }

    return $out;
}

/** Verifierar att värdnamnet ser ut att peka på plattformens adress. Skriver ingenting. Svaret har inga IP-adresser. */
function flow_integ_domain_verify(string $raw): string
{
    $host = flow_integ_domain_host($raw);
    if ($host === null) {
        return 'Ange ett vanligt värdnamn, till exempel app.dittforetag.se.';
    }
    $target = function_exists('flow_primary_public_host') ? flow_primary_public_host() : 'localhost';
    if ($host === $target || in_array($host, defined('FLOW_SHARED_HOSTS') ? FLOW_SHARED_HOSTS : [], true)) {
        return 'Det är Flowstacks egen adress. Ange kundens egen domän.';
    }
    if (in_array($target, flow_integ_dns($host, 'CNAME'), true)) {
        return $host . ': CNAME pekar rätt (på ' . $target . ').';
    }
    $mine = flow_integ_dns($host, 'A');
    if ($mine === []) {
        return $host . ': hittar ingen DNS-post ännu. Lägg in posten enligt instruktionen och försök igen (det kan ta tid).';
    }
    if (array_intersect($mine, flow_integ_dns($target, 'A')) !== []) {
        return $host . ': A-posten pekar rätt (samma adress som ' . $target . ').';
    }

    return $host . ': posten pekar på något annat. Underdomän: CNAME mot ' . $target . '. Rotdomän: A-post mot samma adress som ' . $target . '.';
}

// ---------- Skrivningar (bara den inloggade kundens egna) ----------

/** @param array<string, mixed> $post */
function flow_integ_save(string $key, array $post): string
{
    $f = static fn (string $n): string => trim((string) ($post[$n] ?? ''));
    $bad = 'Fyll i fälten och försök igen.';
    $failed = 'Kunde inte spara.';
    try {
        switch ($key) {
            case 'xai':
                if (!function_exists('flow_inkorg_llm_key_save')) {
                    return 'Inte tillgänglig.';
                }
                flow_inkorg_llm_key_save($f('key'), $f('model'));

                return 'xAI-nyckeln är sparad.';
            case 'suresms':
                if (!function_exists('flow_suresms_config') || preg_match('/^[\x21-\x7E]{8,200}$/', $f('password')) !== 1) {
                    return $bad;
                }
                $new = flow_suresms_config();
                $new['password'] = $f('password');
                if (preg_match('/^[A-Za-z0-9_.\-]{1,60}$/', $f('login')) === 1) {
                    $new['login'] = $f('login');
                }
                $path = flow_suresms_path();
                $sql = false;
                if (!flow_integ_isolated()) {
                    flow_secret_reopen_pdo();
                    // Kund 1: filens sha256 med, så filen inte importeras över det nya värdet (samma mönster som Graph).
                    $fp = flow_secret_file_fallback() && is_file($path) ? hash_file('sha256', $path) : false;
                    $sql = flow_secret_put('suresms', $new + (is_string($fp) ? [FLOW_SECRET_FILE_FP => $fp] : []));
                }
                if (!$sql && !(flow_secret_file_fallback() || flow_integ_isolated())) {
                    return $failed;
                }
                if (!$sql && !flow_integ_file_write($path, $new)) {
                    return $failed;
                }

                return 'SureSMS-nyckeln är sparad.';
            case 'graph':
                if (!function_exists('flow_graph_secret_save')) {
                    return 'Inte tillgänglig.';
                }
                $in = [];
                foreach (['tenant_id', 'client_id', 'client_secret'] as $n) {
                    if ($f($n) !== '') {
                        $in[$n] = $f($n);
                    }
                }
                $r = flow_graph_secret_save($in);

                return !empty($r['ok']) ? 'Microsoft Graph-nycklarna är sparade.' : (string) ($r['error'] ?? $failed);
            case 'lantmateriet':
                if (!flow_integ_lm_available() || $f('consumer_key') === '' || $f('consumer_secret') === ''
                    || preg_match('/^[\x21-\x7E]{4,200}$/', $f('consumer_key') . $f('consumer_secret')) !== 1) {
                    return $bad;
                }
                $path = flow_tenant_private_file('lantmateriet/lm-uppslag.json', []);
                $cur = flow_integ_json_read($path);
                $cur['consumer_key'] = $f('consumer_key');
                $cur['consumer_secret'] = $f('consumer_secret');

                return flow_integ_file_write($path, $cur) ? 'Lantmäteriets nycklar är sparade.' : $failed;
            case 'whatsapp':
                if (!function_exists('flow_whatsapp_config')) {
                    return 'Inte tillgänglig.';
                }
                $token = $f('access_token');
                $phoneId = $f('phone_number_id');
                $appSecret = $f('app_secret');
                // app_secret är obligatorisk: utan den avvisar webhooken allt med 401.
                if ($token === '' || $phoneId === '' || $appSecret === '') {
                    return $bad;
                }
                if (preg_match('/^[\x21-\x7E]{4,500}$/', $token) !== 1 || preg_match('/^[0-9]{5,30}$/', $phoneId) !== 1
                    || preg_match('/^[\x21-\x7E]{4,500}$/', $appSecret) !== 1) {
                    return $bad;
                }
                $data = [
                    'access_token' => $token,
                    'phone_number_id' => $phoneId,
                    'app_secret' => $appSecret,
                ];
                if ($f('verify_token') !== '') {
                    if (strlen($f('verify_token')) > 256 || preg_match('/^[\x21-\x7E]{1,256}$/', $f('verify_token')) !== 1) {
                        return $bad;
                    }
                    $data['verify_token'] = $f('verify_token');
                }
                if (flow_integ_isolated()) {
                    return 'WhatsApp-nycklarna är sparade.';
                }
                flow_secret_reopen_pdo();

                return flow_secret_put('whatsapp', $data) ? 'WhatsApp-nycklarna är sparade.' : $failed;
        }
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    } catch (Throwable) {
        return $failed;
    }

    return 'Okänd åtgärd.';
}

/** Kopplar från den inloggade kunden. Raderar inga filer: den kanoniska filen i kundens mapp blir tom ({}). */
function flow_integ_remove(string $key): string
{
    $failed = 'Kunde inte ta bort.';
    try {
        switch ($key) {
            case 'spiris':
                return flow_integ_spiris_app() ? flow_spiris_app_disconnect() : 'Inte tillgänglig.';
            case 'fortnox':
                if (!function_exists('flow_fortnox_tokens_state') || !function_exists('flow_fortnox_tokens_canonical_path')) {
                    return 'Inte tillgänglig.';
                }
                if (flow_integ_fortnox_app()) {
                    return flow_fortnox_app_disconnect();
                }
                $sql = !flow_integ_isolated() && flow_fortnox_tokens_sql(true)['status'] === 'ok';
                if ($sql) {
                    flow_secret_reopen_pdo();
                    if (!flow_secret_put(FLOW_FORTNOX_TOKENS_SECRET, [])) {
                        return $failed;
                    }
                }
                // Filsidan (tokens.json, tokens.rotated.json, minnet) är kund 1:s. Andra kunder har ingen filreserv.
                if (flow_secret_file_fallback()) {
                    $ok = flow_fortnox_tokens_with_lock(static function (): bool {
                        $a = flow_fortnox_tokens_write_file(flow_fortnox_tokens_canonical_path(), []);
                        $r = flow_fortnox_tokens_rotated_path();

                        return $a && (!is_file($r) || flow_fortnox_tokens_write_file($r, []));
                    });
                    if (!$ok) {
                        return $failed;
                    }
                } elseif (!$sql) {
                    return $failed;
                }

                return 'Fortnox är frånkopplat.';
            case 'suresms':
                if (!function_exists('flow_suresms_path')) {
                    return 'Inte tillgänglig.';
                }
                if (!flow_integ_secret_drop('suresms')) {
                    return $failed;
                }
                // Kund 1: tom fil i den egna mappen, så den gamla delade filen inte kopieras in igen.
                if ((flow_secret_file_fallback() || flow_integ_isolated()) && !flow_integ_file_write(flow_suresms_path(), [])) {
                    return $failed;
                }

                return 'SureSMS är frånkopplat.';
            case 'graph':
                if (!function_exists('flow_graph_secret_path')) {
                    return 'Inte tillgänglig.';
                }
                if (!flow_integ_secret_drop('m365') || !flow_integ_secret_drop('m365_token')) {
                    return $failed;
                }
                // shortcut: en giltig deploy-fil för kund > 1 (secrets/m365-tenant-N.json) kopieras in igen vid nästa läsning, ta bort den via deployen.
                $own = flow_graph_secret_path('m365.json');
                if ((flow_secret_file_fallback() || flow_integ_isolated()) && !flow_integ_file_write($own, [])) {
                    return $failed;
                }
                @file_exists(flow_graph_secret_path('m365-token.json')) && flow_integ_file_write(flow_graph_secret_path('m365-token.json'), []);
                if (function_exists('flow_graph_token_forget')) {
                    flow_graph_token_forget();
                }

                return 'Microsoft Graph är frånkopplat.';
            case 'xai':
                if (!function_exists('flow_xai_key_remove')) {
                    return 'Inte tillgänglig.';
                }

                return flow_xai_key_remove() ? 'xAI-nyckeln är borttagen.' : $failed;
            case 'lantmateriet':
                if (!flow_integ_lm_available()) {
                    return 'Inte tillgänglig.';
                }
                $path = flow_tenant_private_file('lantmateriet/lm-uppslag.json', []);

                return flow_integ_file_write($path, []) ? 'Lantmäteriets nycklar är borttagna.' : $failed;
            case 'whatsapp':
                if (!flow_integ_secret_drop('whatsapp')) {
                    return $failed;
                }

                return 'WhatsApp är frånkopplat.';
        }
    } catch (Throwable) {
        return $failed;
    }

    return 'Okänd åtgärd.';
}

/**
 * Åtgärderna installningar.integration_save | _remove | _verify. Avvisas utan CSRF eller admin.
 *
 * @param array<string, mixed> $post
 */
function flow_settings_integration_action(array $post, bool $csrfOk, bool $admin): string
{
    if (!$csrfOk || !$admin) {
        return 'Kunde inte spara. Ladda om sidan och försök igen.';
    }
    $action = (string) ($post['action'] ?? '');
    if (str_starts_with($action, 'installningar.integration_google_')) {
        require_once __DIR__ . '/SettingsMailGoogle.php'; // lat, som SettingsM365
        return flow_mail_google_action($post); // Mejlkonton PR8, egen fil (SettingsMailGoogle.php)
    }
    if ($action === 'installningar.integration_fortnox_app_start') {
        // Kunden ur inloggningen, aldrig ur $post. Utan nyckel/delad värd/uppsättning: inget sparas och inget anrop görs.
        $url = function_exists('flow_fortnox_app_begin') ? flow_fortnox_app_begin() : '';

        return $url === '' ? 'Inte tillgänglig.' : flow_redirect($url);
    }
    if ($action === 'installningar.integration_spiris_app_start') {
        // Samma som Fortnox: kunden ur inloggningen, vilande/annan värd ⇒ inget sparas och inget anrop görs.
        $url = function_exists('flow_spiris_app_begin') ? flow_spiris_app_begin() : '';
        if ($url !== '' && flow_spiris_app_continue_html($url) !== '') {
            flow_spiris_app_continue_page($url); // 200 + meta refresh: 303 till extern värd blockeras av CSP form-action
        }

        return flow_spiris_app_mode() ? FLOW_SPIRIS_APP_FLASH_START_FAIL : 'Inte tillgänglig.';
    }
    if (str_starts_with($action, 'installningar.integration_m365_')) {
        require_once __DIR__ . '/SettingsM365.php'; // lat: annars laddar varje sida inkorg_graph.php (calendar_wave_gate_test)
        return flow_integ_m365_action($action, $post); // kund > 1 med delad app; tenant ur inloggningen, aldrig ur $post
    }
    if ($action === 'installningar.integration_verify') {
        return flow_integ_domain_verify((string) ($post['domain_host'] ?? ''));
    }
    $key = (string) ($post['integration'] ?? '');
    if ($action === 'installningar.integration_test' && $key === 'xai') {
        return flow_integ_xai_test_message();
    }
    if (!in_array($key, FLOW_INTEG_KEYS, true) || $key === 'domain' || ($key === 'spiris' && $action === 'installningar.integration_save')) {
        return 'Okänd integration.';
    }
    if ($action === 'installningar.integration_save') {
        return flow_integ_save($key, $post);
    }
    if ($action === 'installningar.integration_remove') {
        return (string) ($post['confirm'] ?? '') === '1' ? flow_integ_remove($key) : 'Bekräfta att du vill ta bort.';
    }

    return 'Okänd åtgärd.';
}

// ---------- Ritning ----------

function flow_integ_form_open(string $action, string $key): string
{
    return '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '#integrationer" class="integ-form">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="integration" value="' . e($key) . '">';
}

/** @return list<array{string, string, string, bool}> fält: namn, etikett, typ, krävs */
function flow_integ_fields(string $key): array
{
    return match ($key) {
        'xai' => [['key', 'API-nyckel', 'password', true], ['model', 'Modell (valfri)', 'text', false]],
        'suresms' => [['password', 'API-nyckel', 'password', true], ['login', 'Användarnamn (valfritt, annars APIKey)', 'text', false]],
        'graph' => [['tenant_id', 'Katalog (tenant) id', 'text', false], ['client_id', 'Klient-id', 'text', false], ['client_secret', 'Klienthemlighet', 'password', false]],
        'lantmateriet' => [['consumer_key', 'Consumer key', 'password', true], ['consumer_secret', 'Consumer secret', 'password', true]],
        'whatsapp' => [['access_token', 'Permanent åtkomsttoken', 'password', true], ['phone_number_id', 'Telefonnummer-id', 'text', true], ['app_secret', 'App-hemlighet (HMAC)', 'password', true], ['verify_token', 'Verifieringstoken (webhook)', 'text', false]],
        default => [],
    };
}

function flow_integ_row_html(string $key): string
{
    $st = flow_integ_status($key);
    $label = e(flow_integ_label($key));
    $dot = $st['state'] === 'on' ? 'Ansluten' : ($st['state'] === 'off' ? 'Inte ansluten' : 'Inte tillgänglig');
    $h = '<div class="integ-card integ-row" id="integ-' . e($key) . '" data-integration="' . e($key) . '" data-state="' . e($st['state']) . '">'
        . '<div class="integ-head"><strong>' . $label . '</strong><span class="integ-pill integ-status is-' . e($st['state']) . '">' . e($dot) . '</span></div>'
        . ($st['note'] !== '' ? '<p class="integ-meta">' . e($st['note']) . '</p>' : '');
    if ($key === 'domain') {
        $target = function_exists('flow_primary_public_host') ? flow_primary_public_host() : 'localhost';
        $h .= '<p class="u-lead">Du lägger själv in posterna hos den som sköter din domän. Flowstack ändrar aldrig din DNS. '
            . 'Underdomän (till exempel app.dittforetag.se): en CNAME-post mot <code>' . e($target) . '</code>. '
            . 'Rotdomän (dittforetag.se): en A-post mot samma adress som <code>' . e($target) . '</code>.</p>'
            . flow_integ_form_open('installningar.integration_verify', 'domain')
            . '<p><label>Värdnamn att verifiera <input type="text" name="domain_host" maxlength="253" placeholder="app.dittforetag.se" autocomplete="off"></label></p>'
            . '<p class="settings-actions"><button class="btn" type="submit">Verifiera</button></p></form></div>';

        return $h;
    }
    if ($st['state'] === 'na') {
        return $h . '<p class="u-lead">Finns inte för den här kunden.</p></div>';
    }
    if ($key === 'spiris') {
        $on = $st['state'] === 'on';
        $reconnect = !$on && $st['note'] !== ''; // rad som Spiris avvisat: Förnya och Ta bort
        $h .= '<p class="u-lead">Spiris Bokföring &amp; Fakturering (tidigare Visma eEkonomi). Kräver funktionen Integration i ert Spiris-abonnemang.</p><div class="settings-actions integ-foot">';
        if (flow_host_is_shared()) {
            $h .= flow_integ_form_open('installningar.integration_spiris_app_start', $key)
                . '<button class="btn' . ($on ? '' : ' btn-primary') . '" type="submit">' . ($on || $reconnect ? 'Förnya' : 'Aktivera') . '</button></form> ';
        } elseif (!$on) {
            $h .= '<span class="hint">Aktivera via app.example.com</span>';
        }

        return $h . ($on || $reconnect ? flow_integ_remove_form($key) : '') . '</div></div>';
    }
    if ($key === 'fortnox' && flow_integ_fortnox_app()) {
        $on = $st['state'] === 'on';
        $h .= '<div class="settings-actions integ-foot">';
        if (flow_host_is_shared()) {
            $h .= flow_integ_form_open('installningar.integration_fortnox_app_start', $key)
                . '<button class="btn' . ($on ? '' : ' btn-primary') . '" type="submit">' . ($on ? 'Förnya' : 'Aktivera') . '</button></form> ';
        } elseif (!$on) {
            $h .= '<span class="hint">Aktivera via app.example.com</span>';
        }

        return $h . ($on ? flow_integ_remove_form($key) : '') . '</div></div>';
    }
    if ($key === 'fortnox') {
        $url = function_exists('flow_fortnox_reconnect_url') ? flow_fortnox_reconnect_url() : null;
        $h .= '<div class="settings-actions integ-foot">';
        if ($url !== null && $st['state'] === 'on') {
            $h .= '<a class="btn" href="' . e($url) . '">Förnya</a> ';
        } elseif ($url !== null) {
            $h .= '<a class="btn btn-primary" href="' . e($url) . '">Aktivera</a> ';
        } elseif ($st['state'] === 'off') {
            $h .= '<span class="hint">Fortnox-uppsättningen saknas för den här kunden. Kontakta Flowstack.</span>';
        }
        if ($st['state'] === 'on') {
            $h .= flow_integ_remove_form($key);
        }

        return $h . '</div></div>';
    }
    $on = $st['state'] === 'on';
    if ($key === 'xai') {
        $h .= '<p class="integ-meta">Anrop senaste 30 dagarna: ' . (function_exists('flow_xai_calls_since') ? flow_xai_calls_since(24 * 30) : 0) . '</p>';
    }
    $h .= '<div class="settings-actions integ-foot">'
        . ($on && $key === 'xai' ? flow_integ_form_open('installningar.integration_test', $key) . '<button class="btn" type="submit">Testa</button></form> ' : '')
        . '<details class="integ-edit"><summary class="btn' . ($on ? '' : ' btn-primary') . '">' . ($on ? 'Förnya' : 'Aktivera') . '</summary>'
        . flow_integ_form_open('installningar.integration_save', $key);
    foreach (flow_integ_fields($key) as [$name, $fl, $type, $req]) {
        $h .= '<p><label>' . e($fl) . ' <input type="' . e($type) . '" name="' . e($name) . '" autocomplete="off"' . ($req ? ' required' : '') . ' placeholder="' . ($on ? 'lämna tomt för att behålla' : '') . '"></label></p>';
    }
    $h .= '<p class="settings-actions"><button class="btn btn-primary" type="submit">Spara</button></p></form></details>'
        . ($on ? flow_integ_remove_form($key) : '') . '</div>';

    return $h . '</div>';
}

function flow_integ_remove_form(string $key): string
{
    $msg = json_encode('Ta bort ' . flow_integ_label($key) . '? Kopplingen för den här kunden försvinner.', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT);

    return flow_integ_form_open('installningar.integration_remove', $key) . '<input type="hidden" name="confirm" value="1">'
        . '<button class="btn btn-danger-ghost" type="submit" onclick="return window.confirm(' . e((string) $msg) . ')">Ta bort</button></form>';
}

/** Kortet. Anroparen visar det bara för admin. */
function flow_integrations_card_html(): string
{
    $h = '<section class="u-card" id="integrationer"><h2>Integrationer</h2><p class="u-lead">Kopplingar för den här kunden. Nycklar visas aldrig i sidan.</p>';
    foreach (FLOW_INTEG_KEYS as $key) {
        if ($key === 'spiris' && !flow_integ_spiris_app()) {
            continue; // vilande: inget Spiris-kort utan appnyckel, Inställningar byte-identiska
        }
        if ($key === 'whatsapp' && !(flow_app_settings()['module_whatsapp'] ?? false)) {
            continue; // vilande: ingen WhatsApp-rad när modulen är av, Inställningar byte-identiska
        }
        $h .= flow_integ_row_html($key);
    }
    require_once __DIR__ . '/SettingsM365.php'; // lat, se nedan
    $h .= flow_integ_m365_row_html(); // '' för kund 1, utan appfil och för kund med egen app: Inställningar byte-identiska
    require_once __DIR__ . '/SettingsMailGoogle.php'; // lat: dwd.php laddas bara när kortet ritas
    $h .= flow_mail_google_card_html(); // Mejlkonton PR8: tomt för kund 1 och utan google-dwd.json

    return $h . '</section>'; // '' för kund 1, utan appfil och för kund med egen app: Inställningar byte-identiska
}

/**
 * Läsande prov av nycklarna för den inloggade kunden. Inga utskick (inget SMS, mejl eller Graph-send),
 * inga värden i svaret, bara ok/fel och en kort orsakskod. Graph kan förnya token-cachen som vid vanlig inläsning.
 *
 * @return array{ok: bool, tenant_id: int, items: array<string, array{ok: bool, detail: string}>}
 */
function flow_integ_probe(): array
{
    $items = [
        'fortnox' => flow_integ_probe_fortnox(),
        'suresms' => flow_integ_probe_suresms(),
        'graph' => flow_integ_probe_graph(),
        'xai' => flow_integ_probe_xai(),
        'solkoll' => flow_integ_probe_solkoll(),
        'lantmateriet' => flow_integ_probe_lantmateriet(),
    ];
    $ok = true;
    foreach ($items as $row) {
        if (empty($row['ok'])) {
            $ok = false;
            break;
        }
    }

    return [
        'ok' => $ok,
        'tenant_id' => function_exists('flow_tenant_private_id') ? flow_tenant_private_id() : 1,
        'items' => $items,
    ];
}

/** JSON-svar för admin-åtgärden installningar.integration_probe. Kastar aldrig ut. */
function flow_integ_probe_respond(bool $csrfOk, bool $admin): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (!$csrfOk || !$admin) {
        http_response_code(403);
        echo '{"ok":false,"error":"forbidden"}';
        exit;
    }
    try {
        $out = flow_integ_probe();
    } catch (Throwable) {
        http_response_code(500);
        echo '{"ok":false,"error":"probe_failed"}';
        exit;
    }
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo is_string($json) ? $json : '{"ok":false,"error":"encode"}';
    exit;
}

/** @return array{ok: bool, detail: string} */
function flow_integ_probe_fortnox(): array
{
    if (!function_exists('flow_fortnox_tokens_load') || !function_exists('flow_fortnox_tokens_present')) {
        return ['ok' => false, 'detail' => 'unavailable'];
    }
    try {
        $store = flow_fortnox_tokens_load();
        $have = flow_fortnox_tokens_present($store);
        if ($have === []) {
            return ['ok' => false, 'detail' => 'token_missing'];
        }
        $valid = 0;
        $now = time();
        foreach (is_array($store) ? $store : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $exp = (int) ($row['expires_at'] ?? 0);
            $access = trim((string) ($row['access_token'] ?? $row['access'] ?? ''));
            if ($access !== '' && $exp > $now) {
                $valid++;
            }
        }

        return ['ok' => true, 'detail' => 'tokens_present:' . count($have) . ',access_valid:' . $valid];
    } catch (Throwable) {
        return ['ok' => false, 'detail' => 'error'];
    }
}

/** @return array{ok: bool, detail: string} */
function flow_integ_probe_suresms(): array
{
    if (!function_exists('flow_suresms_config')) {
        return ['ok' => false, 'detail' => 'unavailable'];
    }
    $pw = trim((string) (flow_suresms_config()['password'] ?? ''));

    return $pw === '' ? ['ok' => false, 'detail' => 'key_missing'] : ['ok' => true, 'detail' => 'key_present'];
}

/** @return array{ok: bool, detail: string} */
function flow_integ_probe_graph(): array
{
    if (!function_exists('flow_graph_configured') || !flow_graph_configured()) {
        return ['ok' => false, 'detail' => 'not_configured'];
    }
    if (!function_exists('flow_graph_token') || !function_exists('flow_graph_api') || !function_exists('flow_graph_poll_mailboxes')) {
        return ['ok' => false, 'detail' => 'unavailable'];
    }
    try {
        $token = flow_graph_token();
        if (!is_string($token) || $token === '') {
            return ['ok' => false, 'detail' => 'token_missing'];
        }
        // Samma anrop som inkorgspollen: en pollad brevlåda, inbox. users-listan ger 403 hos appen (fel rättighet).
        $box = flow_integ_probe_graph_box();
        if ($box === '') {
            return ['ok' => false, 'detail' => 'no_polled_mailbox'];
        }
        $r = flow_graph_api('GET', 'users/' . rawurlencode($box) . "/mailFolders('inbox')/messages?\$top=1&\$select=id,receivedDateTime");
        $code = (int) ($r['code'] ?? 0);
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'detail' => $code === 0 ? 'no_response' : 'http_' . $code];
        }

        return ['ok' => true, 'detail' => 'inbox HTTP ' . $code . ', ' . flow_integ_probe_graph_calendar()];
    } catch (Throwable) {
        return ['ok' => false, 'detail' => 'error'];
    }
}

/** Huvudkontors pollade brevlåda ur flow_graph_poll_mailboxes(), annars den första kvarvarande. Adressen syns aldrig i svaret. */
function flow_integ_probe_graph_box(): string
{
    $boxes = flow_graph_poll_mailboxes();
    $hq = trim((string) ($boxes['hq'] ?? ''));
    if ($hq !== '') {
        return $hq;
    }
    foreach ($boxes as $addr) {
        if (trim((string) $addr) !== '') {
            return trim((string) $addr);
        }
    }

    return '';
}

/** Läsning av en personalkalender (samma GET som flow_gp_probe). Adressen syns aldrig i svaret. */
function flow_integ_probe_graph_calendar(): string
{
    $staff = function_exists('flow_gp_staff_emails') ? array_keys(flow_gp_staff_emails()) : [];
    if ($staff === []) {
        return 'cal_no_staff';
    }
    $r = flow_graph_api('GET', 'users/' . rawurlencode((string) $staff[0]) . '/calendar?$select=id');
    $code = (int) ($r['code'] ?? 0);

    return $code >= 200 && $code < 300 ? 'calendar HTTP ' . $code : 'cal_http_' . $code;
}

/**
 * Chat-prov mot xAI, ett enda anrop med kundens egen nyckel (flow_xai_key_for_tenant, via flow_auto_llm_http_once).
 * ok/detail, model, error_type (bara vid misslyckat HTTP-anrop), keys (om nyckeln finns och varifrån, aldrig något av värdet)
 * och last (tider och orsak för klassningen). Svaret innehåller aldrig nycklar, hashar eller rå body.
 *
 * @return array{ok: bool, detail: string, model: string, error_type: string, keys: array<string, mixed>, last: array<string, string>}
 */
function flow_integ_probe_xai(): array
{
    $out = ['ok' => false, 'detail' => 'unavailable', 'model' => '', 'error_type' => ''];
    try {
        $out = flow_integ_probe_xai_call($out);
    } catch (Throwable) {
        $out['ok'] = false;
        $out['detail'] = 'error';
    }
    $st = function_exists('flow_xai_status') ? flow_xai_status() : ['connected' => false, 'source' => 'none', 'old_file_ignored' => false];
    $out['keys'] = ['connected' => $st['connected'], 'source' => $st['source'], 'old_file_ignored' => $st['old_file_ignored']];
    $out['last'] = flow_integ_probe_xai_last();

    return $out;
}

/**
 * @param array{ok: bool, detail: string, model: string, error_type: string} $res
 * @return array{ok: bool, detail: string, model: string, error_type: string}
 */
function flow_integ_probe_xai_call(array $res): array
{
    if (!function_exists('flow_xai_key_current')) {
        return $res;
    }
    $cfg = flow_xai_key_current();
    // Modellen som skickas i payload: classify_model, annars samma fallback som förut.
    $model = function_exists('flow_inkorg_llm_classify_call') ? (string) (flow_inkorg_llm_classify_call()['model'] ?? '') : '';
    if ($model === '') {
        $model = is_array($cfg) ? (string) ($cfg['model'] ?? '') : '';
    }
    $res['model'] = $model;
    if ($cfg === null) {
        $res['detail'] = 'key_missing';

        return $res;
    }
    if (!function_exists('flow_auto_llm_http_once') && function_exists('flow_ext_require')) {
        try {
            flow_ext_require('inkorg_auto.php');
        } catch (Throwable) {
        }
    }
    if (!function_exists('flow_auto_llm_http_once')) {
        return $res;
    }
    // Samma transport och url som chatten (inkorg_auto), men en liten chat-POST. /v1/models bevisar inte att chat-anropet fungerar.
    $body = json_encode([
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => 'Svara med ett ord: ok']],
        'temperature' => 0,
        'max_tokens' => 16,
    ], JSON_UNESCAPED_UNICODE);
    if (!is_string($body)) {
        $res['detail'] = 'error';

        return $res;
    }
    $once = flow_auto_llm_http_once((string) $cfg['url'], $body);
    $code = (int) ($once['status'] ?? 0);
    $res['detail'] = flow_integ_probe_xai_detail($code);
    $res['ok'] = $code >= 200 && $code < 300;
    if (!$res['ok']) {
        $res['error_type'] = flow_integ_probe_xai_error_type(is_string($once['body'] ?? null) ? $once['body'] : '');
    }

    return $res;
}

/** Kvittensen för Testa-knappen i kortet: ett anrop, bara kundens egen nyckel, inga detaljer om nyckeln. */
function flow_integ_xai_test_message(): string
{
    try {
        $r = flow_integ_probe_xai();
    } catch (Throwable) {
        return 'Kunde inte testa Grok.';
    }
    if ($r['detail'] === 'key_missing') {
        return 'Grok ej ansluten.';
    }
    if ($r['ok']) {
        return 'Grok svarade: nyckeln fungerar.';
    }

    return in_array($r['detail'], ['http_401', 'http_403'], true) ? 'Grok nekade nyckeln. Spara en ny nyckel.' : 'Grok svarade inte (' . $r['detail'] . ').';
}

function flow_integ_probe_xai_detail(int $code): string
{
    if ($code >= 200 && $code < 300) {
        return 'chat HTTP ' . $code;
    }

    return $code === 0 ? 'no_response' : 'http_' . $code;
}

/**
 * Enbart läsning av klassningens job_state och senaste LLM-uppdaterade inkorgsrad. Fel ger tomma fält.
 * Anropar inte flow_job_repo() (som skapar tabeller).
 *
 * @return array<string, string>
 */
function flow_integ_probe_xai_last(): array
{
    $out = [
        'klassning_last_ok_at' => '',
        'klassning_last_error_at' => '',
        'klassning_last_end_at' => '',
        'klassning_last_outcome' => '',
        'klassning_last_error' => '',
        'last_llm_updated_at' => '',
    ];
    try {
        if (!function_exists('flow_store')) {
            return $out;
        }
        $pdo = flow_store()->pdo();
        $tenant = function_exists('flow_job_tenant') ? flow_job_tenant() : (function_exists('flow_tenant_id') ? max(1, flow_tenant_id()) : 1);
        if (class_exists('FlowJobStateRepository')) {
            $row = (new FlowJobStateRepository($pdo))->find($tenant, 'klassning');
            if (is_array($row)) {
                $out['klassning_last_ok_at'] = (string) ($row['last_ok_at'] ?? '');
                $out['klassning_last_error_at'] = (string) ($row['last_error_at'] ?? '');
                $out['klassning_last_end_at'] = (string) ($row['last_end_at'] ?? '');
                $out['klassning_last_outcome'] = (string) ($row['last_outcome'] ?? '');
                $out['klassning_last_error'] = (string) preg_replace('/[^a-z0-9_ .\-]+/i', ' ', flow_integ_probe_xai_scrub((string) ($row['last_error'] ?? ''), 80));
                $out['klassning_last_error'] = substr(trim((string) preg_replace('/\s+/', ' ', $out['klassning_last_error'])), 0, 80);
            }
        }
        $inkTenant = function_exists('flow_tenant_param') ? flow_tenant_param() : $tenant;
        if (!function_exists('flow_inbox_messages')) {
            require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
        }
        $out['last_llm_updated_at'] = flow_inbox_messages($pdo)->maxUpdatedAtForLabelSource($inkTenant, 'llm');
    } catch (Throwable) {
        // Tabell eller kolumn saknas: tomma fält.
    }

    return $out;
}

/**
 * Kort, säker typ ur xAI:s felbody. Bara kända fraser, annars type/code som kort identifierare, annars ''. Returnerar aldrig body eller message.
 */
function flow_integ_probe_xai_error_type(string $body): string
{
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return '';
    }
    $err = $data['error'] ?? null;
    $cands = [
        is_array($err) ? ($err['type'] ?? null) : null,
        is_array($err) ? ($err['code'] ?? null) : null,
        is_array($err) ? ($err['message'] ?? null) : null,
        $data['code'] ?? null,
        is_string($err) ? $err : null,
    ];
    $texts = [];
    foreach ($cands as $c) {
        if (is_string($c) && trim($c) !== '') {
            $s = strtolower(flow_integ_probe_xai_scrub($c, 1000));
            if ($s !== '') {
                $texts[] = $s;
            }
        }
    }
    $snake = ['insufficient_credits' => 'credits exhausted', 'invalid_api_key' => 'invalid api key'];
    $phrases = [
        'credits exhausted' => 'credits exhausted',
        'credit balance' => 'credits exhausted',
        'insufficient credits' => 'credits exhausted',
        'invalid api key' => 'invalid api key',
        'incorrect api key' => 'incorrect api key',
        'model is not permitted' => 'model not permitted',
        'model not permitted' => 'model not permitted',
        'team has been blocked' => 'team blocked',
        'team blocked' => 'team blocked',
        'account suspended' => 'account suspended',
        'model not found' => 'model not found',
        'access denied' => 'access denied',
    ];
    foreach ($texts as $t) {
        foreach ($snake as $needle => $canon) {
            if (str_contains($t, $needle)) {
                return $canon;
            }
        }
        $spaced = str_replace('_', ' ', $t);
        foreach ($phrases as $needle => $canon) {
            if (str_contains($spaced, $needle)) {
                return $canon;
            }
        }
    }
    // Ingen fritext ur message: bara error.type / error.code / code som redan är en kort identifierare.
    $ids = [
        is_array($err) ? ($err['type'] ?? null) : null,
        is_array($err) ? ($err['code'] ?? null) : null,
        is_string($data['code'] ?? null) ? $data['code'] : null,
    ];
    foreach ($ids as $c) {
        if (!is_string($c) || trim($c) === '') {
            continue;
        }
        $id = str_replace(' ', '_', strtolower(flow_integ_probe_xai_scrub($c, 80)));
        if (preg_match('/^[a-z0-9_.-]{1,40}$/', $id) === 1) {
            return str_replace('_', ' ', $id);
        }
    }

    return '';
}

/**
 * Tar bort ASCII-skräp, nyckelliknande strängar, Bearer-token och mejl. Kapas inte här (anroparen kapar).
 */
function flow_integ_probe_xai_scrub(string $text, int $max): string
{
    $text = function_exists('flow_auto_llm_ascii') ? flow_auto_llm_ascii($text) : (string) preg_replace('/[^\x20-\x7E]+/', ' ', $text);
    $text = (string) preg_replace('/xai-[A-Za-z0-9_-]+|sk-[A-Za-z0-9_-]+|bearer\s+\S+|\S+@\S+|[A-Za-z0-9_+\/=-]{24,}/i', ' ', $text);
    $text = trim((string) preg_replace('/\s+/', ' ', $text));

    return substr($text, 0, $max);
}

/** @return array{ok: bool, detail: string} */
function flow_integ_probe_solkoll(): array
{
    if (!function_exists('flow_solkoll_config') && function_exists('flow_ext_require')) {
        try {
            flow_ext_require('solkoll.php');
        } catch (Throwable) {
        }
    }
    if (!function_exists('flow_solkoll_ready') || !function_exists('flow_solkoll_http')) {
        return ['ok' => false, 'detail' => 'unavailable'];
    }
    if (!flow_solkoll_ready()) {
        return ['ok' => false, 'detail' => 'key_missing'];
    }
    try {
        flow_solkoll_http('GET', 'products');

        return ['ok' => true, 'detail' => 'products GET'];
    } catch (Throwable) {
        return ['ok' => false, 'detail' => 'error'];
    }
}

/** @return array{ok: bool, detail: string} */
function flow_integ_probe_lantmateriet(): array
{
    if (!function_exists('flow_integ_lm_available') || !flow_integ_lm_available()) {
        return ['ok' => false, 'detail' => 'unavailable'];
    }
    if (function_exists('flow_lm_key_missing') && flow_lm_key_missing()) {
        return ['ok' => false, 'detail' => 'key_missing'];
    }
    if (function_exists('flow_lm_has_oauth') && flow_lm_has_oauth()) {
        return ['ok' => true, 'detail' => 'oauth_present'];
    }

    return ['ok' => true, 'detail' => 'key_present'];
}

/** SHA-256 av det normaliserade godkända testnumret (E.164). Numret står inte i git (gitleaks swedish-mobile). */
const FLOW_INTEG_SMS_TEST_TO_HASH = '';
const FLOW_INTEG_SMS_TEST_TEXT = 'Test från app.example.com: påminnelse-sms fungerar.';

/** Normalisera till +46… så 070- och 0046-varianter av samma nummer känns igen. */
function flow_integ_sms_test_normalize(string $raw): string
{
    $d = preg_replace('/\D+/', '', $raw) ?? '';
    if (str_starts_with($d, '0046')) {
        $d = '46' . substr($d, 4);
    }
    if (str_starts_with($d, '0')) {
        $d = '46' . substr($d, 1);
    }
    return $d === '' ? '' : '+' . $d;
}

function flow_integ_sms_test_want_hash(): string
{
    $over = $GLOBALS['_FLOW_INTEG_SMS_TEST_TO_HASH'] ?? '';
    if (is_string($over) && ctype_xdigit($over) && strlen($over) === 64) {
        return strtolower($over);
    }

    return FLOW_INTEG_SMS_TEST_TO_HASH;
}

function flow_integ_sms_test_sent_path(): string
{
    // I produktion finns flow_tenant_private_file alltid (shield). Utan den kan flaggan inte sparas.
    return function_exists('flow_tenant_private_file')
        ? flow_tenant_private_file('suresms/sms-test-sent.json', [])
        : '';
}

/**
 * Ett enda test-SMS via flow_sms_send (send_guard orörd). Mottagaren måste matcha hashen, numret kommer från anropet.
 *
 * @return array{ok: bool, detail: string}
 */
function flow_integ_sms_test(string $to): array
{
    $got = flow_integ_sms_test_normalize($to);
    $hash = $got === '' ? '' : hash('sha256', $got);
    if ($hash === '' || !hash_equals(flow_integ_sms_test_want_hash(), $hash)) {
        return ['ok' => false, 'detail' => 'number_not_allowed'];
    }
    $flag = flow_integ_sms_test_sent_path();
    if ($flag !== '' && is_file($flag) && (int) @filesize($flag) > 0) {
        return ['ok' => false, 'detail' => 'already_sent'];
    }
    if (!function_exists('flow_sms_send')) {
        return ['ok' => false, 'detail' => 'unavailable'];
    }
    try {
        $sent = flow_sms_send($got, FLOW_INTEG_SMS_TEST_TEXT, null, null, [
            'sms_purpose' => 'integ_test',
            'guard_mode' => 'manual',
            'guard_template' => 'sms',
            'guard_via' => 'integ_sms_test',
            'guard_actor' => 'admin',
        ]);
    } catch (Throwable) {
        return ['ok' => false, 'detail' => 'error'];
    }
    if (!is_array($sent)) {
        return ['ok' => false, 'detail' => 'error'];
    }
    if (!empty($sent['ok'])) {
        if ($flag !== '') {
            $dir = dirname($flag);
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            $payload = json_encode(['at' => time()], JSON_UNESCAPED_SLASHES);
            if (is_string($payload) && function_exists('flow_shield_write_file')) {
                $mask = umask(0077);
                flow_shield_write_file($flag, $payload);
                umask($mask);
                @chmod($flag, 0600);
            } elseif (is_string($payload)) {
                file_put_contents($flag, $payload);
            }
        }
        $id = trim((string) ($sent['id'] ?? ''));

        return ['ok' => true, 'detail' => $id !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) === 1 ? 'sent id_present' : 'sent'];
    }
    $err = strtolower(trim((string) ($sent['error'] ?? '')));
    $reason = 'send_failed';
    if ($err === 'suresms-nyckel saknas' || str_contains($err, 'nyckel saknas')) {
        $reason = 'key_missing';
    } elseif (str_contains($err, 'ingår inte') || str_contains($err, 'sms-av')) {
        $reason = 'addon_off';
    } elseif (($sent['reason'] ?? '') === 'sms-syfte-av') {
        $reason = 'purpose_off';
    } elseif (str_contains($err, 'stoppade')) {
        $reason = 'guard_stop';
    } elseif (str_contains($err, 'test lead')) {
        $reason = 'testlead';
    } elseif (str_contains($err, 'ingen kontakt')) {
        $reason = 'no_response';
    } elseif (preg_match('/\bhttp\s+(\d{3})\b/i', $err, $m)) {
        $reason = 'http_' . $m[1];
    }

    return ['ok' => false, 'detail' => $reason];
}

/** JSON-svar för admin-åtgärden installningar.integration_sms_test. */
function flow_integ_sms_test_respond(bool $csrfOk, bool $admin): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (!$csrfOk || !$admin) {
        http_response_code(403);
        echo '{"ok":false,"error":"forbidden"}';
        exit;
    }
    $to = (string) ($_POST['to'] ?? '');
    $out = flow_integ_sms_test($to);
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo is_string($json) ? $json : '{"ok":false,"detail":"encode"}';
    exit;
}
