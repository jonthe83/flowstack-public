<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tenant_config.php';
require_once __DIR__ . '/tenant_secrets/TenantSecretsRepository.php';

/**
 * Krypterade hemligheter per tenant i SQL (tenant_secrets). libsodium secretbox, slumpad nonce per skrivning.
 * Huvudnyckeln ligger i en fil utanför webbroten och utanför databasen (config secrets_master_key_file,
 * annars <privat>/secrets-master.key). Nyckeln följer med vid flytt av servern: utan den går raderna inte att läsa.
 *
 * flow_secret_get/put ger null/false när SQL, nyckeln eller ext-sodium saknas. Då använder anroparen sin fil som förut.
 * Nyckel och klartext loggas, skrivs ut eller returneras aldrig i felsvar.
 */

/** Reserverad nyckel i det krypterade värdet: sha256 av filen vid importen. */
const FLOW_SECRET_FILE_FP = '__file_sha256';

/** Läsminne per request för flow_secret_get_or_import (ok, missing och error; inte unavailable). */
function &flow_secret_cache_store(): array
{
    static $cache = [];

    return $cache;
}

/**
 * Sant när tenant_secrets inte går att använda i den här requesten (tabellen saknas eller ext-sodium saknas).
 * Då öppnar flow_secret_reopen_pdo() inte en släppt anslutning igen: filen gäller. Nollställs när tabellen
 * finns eller skapas, och av flow_secret_cache_reset() utan namn.
 */
function &flow_secret_unusable(): bool
{
    static $flag = false;

    return $flag;
}

/** Tömmer läsminnet, för ett namn eller helt. Tester som behöver färsk läsning anropar den. */
function flow_secret_cache_reset(?string $name = null): void
{
    if ($name === null) {
        $u = &flow_secret_unusable();
        $u = false;
    }
    $c = &flow_secret_cache_store();
    foreach (array_keys($c) as $k) {
        if ($name === null || str_starts_with((string) $k, $name . "\0")) {
            unset($c[$k]);
        }
    }
}

function flow_secret_name_ok(string $name): bool
{
    return preg_match('/^[a-z0-9_]{1,64}$/', $name) === 1;
}

function flow_secret_master_key_path(): string
{
    // Testförspelet (tests/flow_test_sqlite.php) pekar ut en tempfil så inget test skapar nyckeln i <privat>.
    $set = (string) ($GLOBALS['_FLOW_SECRETS_MASTER_KEY_FILE'] ?? '');
    if ($set === '') {
        $set = flow_config_path('secrets_master_key_file');
    }

    return $set !== '' ? $set : flow_outside_privat_dir() . '/secrets-master.key';
}

function flow_secret_log(string $why): void
{
    static $seen = [];
    if (!isset($seen[$why])) {
        $seen[$why] = true;
        error_log('tenant_secrets: ' . $why);
    }
}

/** Nyckelfilen om den finns och är giltig (64 hextecken), annars null. Skapar inget. */
function flow_secret_master_key_read(): ?string
{
    $path = flow_secret_master_key_path();
    if (!is_file($path)) {
        return null;
    }
    $hex = trim((string) @file_get_contents($path));
    if (strlen($hex) !== 64 || !ctype_xdigit($hex)) {
        flow_secret_log('huvudnyckeln har fel format: ' . $path);

        return null;
    }
    $key = hex2bin($hex);

    return is_string($key) ? $key : null;
}

/** Läser nyckeln. $create: skapa den (0600) om den saknas och schemat får ändras. Anroparen sätter $create bara när tabellen är tom. */
function flow_secret_master_key(bool $create): ?string
{
    $key = flow_secret_master_key_read();
    if ($key !== null || !$create || !flow_schema_ddl_allowed()) {
        return $key;
    }
    $path = flow_secret_master_key_path();
    if (is_file($path)) {
        return null;
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        flow_secret_log('kan inte skapa katalogen för huvudnyckeln: ' . $dir);

        return null;
    }
    $new = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $old = umask(0077);
    // 'x' misslyckas om en annan process hann före: då läser vi dess nyckel.
    $fh = @fopen($path, 'x');
    umask($old);
    if ($fh === false) {
        return flow_secret_master_key_read();
    }
    $ok = fwrite($fh, bin2hex($new) . "\n") !== false;
    fclose($fh);
    @chmod($path, 0600);
    if (!$ok) {
        @unlink($path);
        flow_secret_log('kunde inte skriva huvudnyckeln: ' . $path);

        return null;
    }

    return $new;
}

/**
 * Öppnar butikens anslutning igen när den har släppts i requesten (flow_pdo_release_if_idle). Bara för hemligheter
 * där SQL är facit (m365, m365_token, fortnox_tokens). Inte under flow_tenant_config_busy(), inte i json-läge. Fel sväljs:
 * då svarar uppslaget unavailable som förut.
 */
function flow_secret_reopen_pdo(): void
{
    if (flow_secret_unusable() || flow_tenant_config_busy() || !function_exists('flow_store') || !function_exists('flow_driver')) {
        return;
    }
    try {
        if (flow_driver() === 'json') {
            return;
        }
        $store = flow_store();
        if ($store instanceof FlowPdoStore && !$store->hasPdo()) {
            $store->pdo();
        }
    } catch (Throwable) {
        // Ingen anslutning: anroparen får unavailable.
    }
}

/** Repository när SQL, tabellen och ext-sodium finns. Tabellen skapas bara när $ddl och DDL får köras nu. */
function flow_secret_repo(bool $ddl = true): ?FlowTenantSecretsRepository
{
    $unusable = &flow_secret_unusable();
    if (!function_exists('sodium_crypto_secretbox')) {
        $unusable = true;
        flow_secret_log('ext-sodium saknas, hemligheter läses från fil');

        return null;
    }
    $pdo = flow_tenant_config_busy() ? null : flow_tenant_config_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    $repo = new FlowTenantSecretsRepository($pdo);
    $ready = flow_pdo_cache('tenant_secrets_ready');
    $noDdl = static fn (): bool => !$ddl || !flow_schema_ddl_allowed() || flow_schema_request_skips_ddl() || flow_pdo_tx_busy($pdo);
    if (isset($ready[$pdo])) {
        // false = tabellen saknades på den här anslutningen: ingen ny fråga förrän den får skapas.
        if ($ready[$pdo] === true) {
            $unusable = false;

            return $repo;
        }
        if ($noDdl()) {
            return null;
        }
    }
    try {
        $repo->find(flow_tenant_config_tenant(), '-');
        // schema_ddl av sväljer «no such table» (tom träff): katalogen avgör att tabellen finns.
        if (!$repo->tableExists()) {
            throw new RuntimeException('tenant_secrets saknas');
        }
        $ready[$pdo] = true;
        $unusable = false;

        return $repo;
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        // Tabellen saknas. En sidvisning, en torrkörning och flow live (schema_ddl av) skapar den inte.
        $ready[$pdo] = false;
        $unusable = true;
        if ($noDdl()) {
            return null;
        }
    }
    try {
        flow_ensure_tenant_secrets($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
        $repo->find(flow_tenant_config_tenant(), '-');
        $ready[$pdo] = true;
        $unusable = false;

        return $repo;
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        return null;
    }
}

/**
 * @return array{status: 'ok'|'missing'|'unavailable'|'error', value: array<string, mixed>|null, fp?: string|null}
 *         missing = SQL fungerar och raden saknas. error = raden finns men går inte att läsa (fel nyckel, skadad).
 */
function flow_secret_lookup(string $name, bool $ddl = true): array
{
    $none = static fn (string $status): array => ['status' => $status, 'value' => null];
    if (!flow_secret_name_ok($name)) {
        return $none('unavailable');
    }
    $repo = flow_secret_repo($ddl);
    if ($repo === null) {
        return $none('unavailable');
    }
    try {
        $row = $repo->find(flow_tenant_config_tenant(), $name);
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        return $none('unavailable');
    }
    if ($row === null) {
        return $none('missing');
    }
    $key = flow_secret_master_key(false);
    if ($key === null) {
        flow_secret_log('huvudnyckeln saknas, kan inte läsa ' . $name);

        return $none('error');
    }
    $nonce = base64_decode($row['nonce'], true);
    $cipher = base64_decode($row['ciphertext'], true);
    $plain = is_string($nonce) && is_string($cipher) && strlen($nonce) === SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
        ? sodium_crypto_secretbox_open($cipher, $nonce, $key)
        : false;
    if (!is_string($plain)) {
        flow_secret_log('dekryptering misslyckades för ' . $name);

        return $none('error');
    }
    $env = json_decode($plain, true);
    sodium_memzero($plain);
    // Raden är bunden till sin tenant och sitt namn: en kopierad rad under annat namn avvisas.
    if (!is_array($env) || ($env['t'] ?? null) !== flow_tenant_config_tenant() || ($env['n'] ?? null) !== $name || !is_array($env['v'] ?? null)) {
        flow_secret_log('raden hör inte till ' . $name);

        return $none('error');
    }

    // Filens fingeravtryck hör till importen, inte till värdet: det tas bort här så ingen anropare ser det.
    $fp = $env['v'][FLOW_SECRET_FILE_FP] ?? null;
    unset($env['v'][FLOW_SECRET_FILE_FP]);

    return ['status' => 'ok', 'value' => $env['v'], 'fp' => is_string($fp) ? $fp : null];
}

/**
 * flow_secret_lookup med läsminne per request (ok, missing och error; inte unavailable). Ingen import från fil,
 * och tabellen skapas inte.
 * flow_secret_put, flow_secret_delete och flow_secret_cache_reset tömmer det.
 *
 * @return array{status: 'ok'|'missing'|'unavailable'|'error', value: array<string, mixed>|null, fp?: string|null}
 */
function flow_secret_lookup_cached(string $name): array
{
    $ck = $name . "\0lookup\0" . flow_tenant_config_tenant();
    $cache = &flow_secret_cache_store();
    if (isset($cache[$ck])) {
        return $cache[$ck]['r'];
    }
    // Släppt anslutning (t.ex. efter en Graph-GET) ska inte ge unavailable när SQL är facit.
    flow_secret_reopen_pdo();
    // Läsning skapar aldrig tabellen (ddl=false): saknas den gäller filen.
    $r = flow_secret_lookup($name, false);
    if ($r['status'] !== 'unavailable') {
        $cache[$ck] = ['r' => $r];
    }

    return $r;
}

/** Tar bort raden. Sant när raden inte finns efteråt; false när SQL saknas eller borttagningen misslyckas. */
function flow_secret_delete(string $name): bool
{
    if (!flow_secret_name_ok($name)) {
        return false;
    }
    flow_secret_cache_reset($name);
    $repo = flow_secret_repo(false);
    if ($repo === null) {
        return false;
    }
    try {
        $repo->delete(flow_tenant_config_tenant(), $name);

        return $repo->find(flow_tenant_config_tenant(), $name) === null;
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        flow_secret_log('borttagning misslyckades för ' . $name);

        return false;
    }
}

/**
 * Bara läsning: skapar varken tabell eller nyckel. Inga värden, bara om delarna finns.
 *
 * @return array{sodium: bool, sql: bool, table_exists: bool, master_key_exists: bool, master_key_valid: bool, has_rows: bool}
 */
function flow_secret_probe(): array
{
    $out = [
        'sodium' => function_exists('sodium_crypto_secretbox'),
        'sql' => false,
        'table_exists' => false,
        'master_key_exists' => is_file(flow_secret_master_key_path()),
        'master_key_valid' => false,
        'has_rows' => false,
    ];
    $out['master_key_valid'] = $out['master_key_exists'] && flow_secret_master_key_read() !== null;
    $pdo = flow_tenant_config_busy() ? null : flow_tenant_config_pdo();
    if (!$pdo instanceof PDO) {
        return $out;
    }
    $out['sql'] = true;
    try {
        $repo = new FlowTenantSecretsRepository($pdo);
        $out['table_exists'] = $repo->tableExists();
        $out['has_rows'] = $out['table_exists'] && $repo->hasRows();
    } catch (Throwable) {
        // Katalogen går inte att läsa: räknas som att tabellen saknas.
    }

    return $out;
}

/** @return array<string, mixed>|null null när hemligheten, SQL eller nyckeln saknas, eller dekryptering misslyckas. */
function flow_secret_get(string $name): ?array
{
    return flow_secret_lookup($name)['value'];
}

/** Krypterar och sparar (ersätter). false när SQL, nyckeln eller ext-sodium saknas eller skrivningen misslyckas. */
function flow_secret_put(string $name, array $value): bool
{
    if (!flow_secret_name_ok($name)) {
        return false;
    }
    flow_secret_cache_reset($name);
    $repo = flow_secret_repo();
    if ($repo === null) {
        return false;
    }
    try {
        $empty = !$repo->hasRows();
    } catch (Throwable) {
        return false;
    }
    // Ny nyckel bara när inga rader finns: en saknad nyckel ovanpå krypterade rader får inte ersättas tyst.
    $key = flow_secret_master_key($empty);
    if ($key === null) {
        if (!$empty) {
            flow_secret_log('huvudnyckeln saknas men tenant_secrets har rader, skriver inte');
        }

        return false;
    }
    $plain = json_encode(['t' => flow_tenant_config_tenant(), 'n' => $name, 'v' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($plain)) {
        return false;
    }
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = sodium_crypto_secretbox($plain, $nonce, $key);
    sodium_memzero($plain);
    try {
        $repo->upsert(flow_tenant_config_tenant(), $name, base64_encode($nonce), base64_encode($cipher), (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d H:i:s'));
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        flow_secret_log('skrivning misslyckades för ' . $name);

        return false;
    }

    // Läs tillbaka: false om raden inte finns efter skrivningen.
    try {
        return $repo->find(flow_tenant_config_tenant(), $name) !== null;
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        return false;
    }
}

/** Hemlighetsfilerna i den delade datakatalogen är flows (tenant 1). Andra kunder läser och skriver bara sina rader. */
function flow_secret_file_fallback(): bool
{
    return flow_tenant_config_tenant() === 1;
}

/**
 * SQL först. Saknas raden och filen finns importeras filen (krypterat, med sha256 av filen i värdet). Finns raden och
 * filen importeras den om när sha256 skiljer sig (billigt och oberoende av klocka, tidszon och mtime). Rad utan
 * fingeravtryck (äldre import) importeras om en gång när filen finns; saknas filen behålls raden. Att ta bort eller tömma
 * filen drar inte in raden. Filen skrivs aldrig. Null = anroparen använder filen som förut, och ges bara för tenant 1 (SQL, nyckel eller sodium saknas,
 * eller raden går inte att läsa: då skrivs raden aldrig över av filen). Andra tenants får aldrig null: raden om den är ok,
 * annars [] (tom konfiguration, även vid unavailable), så att anroparna aldrig läser flows delade fil. Misslyckas importen ges filens värde. Svar utom unavailable cachas per request (namn, sökväg, mtime
 * och storlek, tenant); flow_secret_put och flow_secret_cache_reset rensar.
 *
 * @return array<string, mixed>|null
 */
function flow_secret_get_or_import(string $name, string $file): ?array
{
    clearstatcache(true, $file);
    $st = is_file($file) ? @stat($file) : false;
    $ck = $name . "\0" . $file . "\0" . ($st ? (int) $st['mtime'] . '/' . (int) $st['size'] : '0/0') . "\0" . flow_tenant_config_tenant();
    $cache = &flow_secret_cache_store();
    // Värdet ligger i en ruta så att null (missing, error) går att skilja från "inget i läsminnet".
    if (isset($cache[$ck])) {
        return $cache[$ck]['v'];
    }
    $r = flow_secret_lookup($name);
    $res = null;
    $cacheable = $r['status'] !== 'unavailable';
    // Filen i den delade datakatalogen är flows (tenant 1). Andra kunder läser bara sin egen rad, aldrig filen.
    if (!flow_secret_file_fallback()) {
        $res = $r['status'] === 'ok' ? $r['value'] : [];
        if ($cacheable) {
            $cache[$ck] = ['v' => $res];
        }

        return $res;
    }
    // Filens innehåll som array, utan reserverat fält. Tom fil (0 byte) loggas inte.
    $parse = static function (mixed $contents) use ($name): ?array {
        $raw = is_string($contents) ? json_decode($contents, true) : null;
        if (is_array($raw) && $raw !== []) {
            unset($raw[FLOW_SECRET_FILE_FP]);
        }
        if (!is_array($raw) || $raw === []) {
            if ($contents !== '') {
                flow_secret_log('filen för ' . $name . ' går inte att tolka');
            }

            return null;
        }

        return $raw;
    };
    if ($r['status'] === 'ok') {
        $res = $r['value'];
        $contents = $st ? @file_get_contents($file) : false;
        if (is_string($contents) && ($r['fp'] ?? null) !== hash('sha256', $contents)) {
            $raw = $parse($contents);
            if ($raw !== null) {
                // Filen vinner även när skrivningen misslyckas: en utbytt (indragen) nyckel får inte leva kvar i raden.
                flow_secret_put($name, $raw + [FLOW_SECRET_FILE_FP => hash('sha256', $contents)]);
                $res = $raw;
            }
        }
    } elseif ($r['status'] === 'missing' && $st) {
        $contents = @file_get_contents($file);
        $raw = $parse($contents);
        if ($raw !== null) {
            // Misslyckas importen (schema_ddl av, ingen tabell) gäller filen, och svaret cachas: ingen fråga per anrop.
            flow_secret_put($name, $raw + [FLOW_SECRET_FILE_FP => hash('sha256', (string) $contents)]);
            $res = $raw;
        }
    } elseif ($r['status'] === 'unavailable' && !$st && function_exists('flow_driver') && flow_driver() !== 'json' && !flow_tenant_config_busy()) {
        // SQL är valt men svarar inte. Butiken öppnas inte igen här (flow_tenant_config_pdo gör det medvetet inte): bara logg.
        flow_secret_log('SQL otillgängligt och filen saknas, ingen hemlighet för ' . $name);
    }
    if ($cacheable) {
        $cache[$ck] = ['v' => $res];
    }

    return $res;
}
