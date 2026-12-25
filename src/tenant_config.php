<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/tenant_config/TenantConfigRepository.php';
require_once __DIR__ . '/test_lead_address.php';

/**
 * Personer, bolag och tre skalära värden (platform_domain, shared_login_emails, test_lead_address)
 * läses från SQL (people, companies, tenant_settings). Tenant 1 är flow. Tenant kommer från flow_tenant_config_tenant() (src/tenant.php när brytaren är på).
 *
 * Tills en redigeringssida finns är config källan och SQL en spegel: en hash av config-värdena sparas i
 * tenant_settings (config_hash). Skiljer den sig ersätts tenant 1:s rader i en transaktion. SQL blir facit först
 * när det finns en redigeringssida.
 * Saknas SQL (json-läge, tabellerna finns inte, schema_ddl av) läser anroparna config som förut.
 * Seedningen skriver bara när schema_ddl är på: på flow live (schema_ddl av) rörs databasen inte.
 * Config är flows: den speglas bara till tenant 1, aldrig till en annan tenant.
 */

/**
 * Strömbrytaren: config `tenant_mode` (standard false). Av: flow_tenant_config_tenant() ger 1 direkt, src/tenant.php och
 * src/tenants/ laddas aldrig, flow_tenant_boot() körs inte och inga tabeller skapas, alltså som före fas 3.
 * Självtestet slår på den tillfälligt (torrt).
 */
function flow_tenant_mode(): bool
{
    // Single-tenant open-source edition: locked to tenant 1.
    return false;
}

/** Tenant för den här förfrågan. Med brytaren av: 1, utan att något tenant-kod laddas. */
function flow_tenant_config_tenant(): int
{
    if (!flow_tenant_mode()) {
        return 1;
    }
    require_once __DIR__ . '/tenant.php';

    return flow_tenant_id();
}

/**
 * Flows egna nycklar (config, privat/, data/secrets, scoped-hasharna) gäller bara tenant 1 (fas 6 punkt 5).
 * Brytaren av: null utan att tenant-kod laddas, alltså som förut. null: tenant 1, anroparens vanliga kontroll gäller.
 * false: en annan tenant än 1. Aldrig true: kundens token öppnar inget här (flow_incoming_token_ok, scoped-åtgärder).
 */
function flow_tenant_webhook_auth(): ?bool
{
    if (!flow_tenant_mode()) {
        return null;
    }
    require_once __DIR__ . '/tenant.php';

    return flow_tenant_id() === 1 ? null : false;
}

/**
 * Som flow_tenant_webhook_auth(), men true när anropet bär kundens egen token för förfrågans tenant.
 * Anropas uttryckligen bara av den generella vägen i hook.php, flow_webshop_webhook_key_ok() och flow_omtago_handle().
 */
function flow_tenant_webhook_customer_auth(): ?bool
{
    if (!flow_tenant_mode()) {
        return null;
    }
    require_once __DIR__ . '/tenant.php';
    if (flow_tenant_webhook_token_ok()) {
        return true;
    }

    return flow_tenant_webhook_auth();
}

/** Sant medan butiken öppnas eller SQL läses. Då är ett svar preliminärt och får inte cachas. */
function flow_tenant_config_busy(): bool
{
    return !empty($GLOBALS['_FLOW_STORE_OPENING']) || !empty($GLOBALS['_FLOW_TENANT_CONFIG_LOADING']);
}

function flow_tenant_config_pdo(): ?PDO
{
    if (!function_exists('flow_store') || !function_exists('flow_driver')) {
        return null;
    }
    try {
        if (flow_driver() === 'json') {
            return null;
        }
        // En ren läsning av kundens config (varumärke på inloggningssidan, csrf) får inte skapa sqlite-filen.
        // Då gäller config. flow_data_pdo skapar filen när databasen behövs på riktigt.
        if (function_exists('flow_sqlite_file_missing') && flow_sqlite_file_missing()) {
            return null;
        }
        $store = flow_store();

        // Efter flow_stores_disconnect() saknar butiken PDO. Öppna den inte igen för en läsning av config: då gäller config.
        return $store instanceof FlowPdoStore && $store->hasPdo() ? $store->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

/** Tömmer läsminnet. För tester och för en framtida redigeringssida. */
function flow_tenant_config_reset(): void
{
    flow_pdo_cache('tenant_config_data', true);
    unset($GLOBALS['_FLOW_TEST_LEAD_ADDRESS_MEMO']); // testleadsadressen (flow_test_lead_address)
    unset($GLOBALS['_FLOW_ADMIN_PERSON_IDS']); // adminrollerna per person (flow_admin_person_ids)
}

/**
 * @return array{people: list<array<string, string>>, companies: array<string, array<string, string>>, settings: array<string, string>}|null
 *         null när SQL inte kan nås just nu. Tomma listor betyder att SQL saknar rader: anroparen läser config.
 */
function flow_tenant_config_load(): ?array
{
    if (flow_tenant_config_busy()) {
        return null;
    }
    $pdo = flow_tenant_config_pdo();
    if (!$pdo instanceof PDO) {
        return null;
    }
    $cache = flow_pdo_cache('tenant_config_data');
    if (isset($cache[$pdo])) {
        return $cache[$pdo];
    }
    $data = ['people' => [], 'companies' => [], 'settings' => []];
    $GLOBALS['_FLOW_TENANT_CONFIG_LOADING'] = true;
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $repo = new FlowTenantConfigRepository($pdo);
        $tenant = flow_tenant_config_tenant();
        try {
            $data = $repo->read($tenant);
            $missing = false;
        } catch (Throwable) {
            $missing = true;
        }
        $seed = flow_tenant_config_seed_values();
        $hash = flow_tenant_config_hash($seed);
        if ($tenant === 1 && ($missing || ($data['settings']['config_hash'] ?? '') !== $hash)) {
            // Config är källan tills en redigeringssida finns. SQL är en spegel som följer config.
            $data = ['people' => [], 'companies' => [], 'settings' => []];
            if (flow_tenant_config_mirror($pdo, $repo, $driver, $missing, $seed, $hash)) {
                $data = $repo->read($tenant);
            }
        }
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        $data = ['people' => [], 'companies' => [], 'settings' => []];
    } finally {
        unset($GLOBALS['_FLOW_TENANT_CONFIG_LOADING']);
    }
    $cache[$pdo] = $data;

    return $data;
}

/** @param array<string, mixed> $seed */
function flow_tenant_config_hash(array $seed): string
{
    return hash('sha256', serialize([$seed['people'], $seed['companies'], $seed['settings']]));
}

/**
 * Skapar tabellerna (om DDL får köras nu) och ersätter tenant 1:s rader med config.
 * Skriver ingenting när schema_ddl är av (flow live): då gäller config direkt.
 *
 * @param array{people: list<array<string, string>>, companies: array<string, array<string, string>>, settings: array<string, string>} $seed
 * @return bool sant om speglingen skrevs och en ny läsning är motiverad
 */
function flow_tenant_config_mirror(PDO $pdo, FlowTenantConfigRepository $repo, string $driver, bool $tablesMissing, array $seed, string $hash): bool
{
    if (!empty($GLOBALS['_FLOW_TENANT_DRY']) || !flow_schema_ddl_allowed() || flow_pdo_tx_busy($pdo)) {
        return false;
    }
    if (flow_schema_request_skips_ddl()) {
        // En sidvisning skapar inget schema. Saknas tabellerna får tick eller migrate göra det.
        if ($tablesMissing) {
            return false;
        }
    } else {
        flow_ensure_tenant_config($pdo, $driver);
    }
    $seed['settings']['config_hash'] = $hash;
    $repo->replace(flow_tenant_config_tenant(), $seed['people'], $seed['companies'], $seed['settings']);

    return true;
}

/**
 * Det som gäller nu enligt config (eller demovärdena), i tabellernas form.
 * Läser config direkt, aldrig via SQL-läsarna.
 *
 * @return array{people: list<array<string, string>>, companies: array<string, array<string, string>>, settings: array<string, string>}
 */
function flow_tenant_config_seed_values(): array
{
    $cfg = flow_config();
    $rawPeople = $cfg['people'] ?? null;
    $people = [];
    foreach (flow_people_normalize(is_array($rawPeople) && $rawPeople !== [] ? $rawPeople : flow_default_people()) as $p) {
        $aliases = [];
        foreach ([$p['alias'] ?? null, $p['aliases'] ?? null] as $value) {
            foreach (is_array($value) ? $value : [$value] as $part) {
                $part = trim((string) $part);
                if ($part !== '') {
                    $aliases[] = $part;
                }
            }
        }
        $people[] = [
            'id' => (string) $p['id'],
            'email' => (string) $p['email'],
            'name' => (string) $p['name'],
            'company' => (string) $p['company'],
            'job' => (string) ($p['job'] ?? ''),
            'username' => (string) $p['username'],
            'aliases' => implode(',', $aliases),
        ];
    }
    $companies = [];
    foreach (flow_company_catalog_build($cfg['companies'] ?? null) as $id => $fields) {
        foreach ($fields as $name => $value) {
            $companies[(string) $id][(string) $name] = (string) $value;
        }
    }

    return [
        'people' => $people,
        'companies' => $companies,
        'settings' => [
            'platform_domain' => flow_platform_domain_clean($cfg['platform_domain'] ?? null),
            'shared_login_emails' => implode(',', flow_shared_login_emails_clean($cfg['shared_login_emails'] ?? null)),
            'test_lead_address' => flow_test_lead_address_clean(flow_test_lead_address_from_config()),
        ],
    ];
}
