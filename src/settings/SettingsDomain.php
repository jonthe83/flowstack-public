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

require_once __DIR__ . '/SettingsRepository.php';

/*
 * Generella inställningar (inte demo-specifika): bolagsväljare och moduler.
 * Sparas i tabellen settings (nyckel app.settings, JSON). Ingen ny tabell.
 */

const FLOW_APP_SETTINGS_KEY = 'app.settings';

/** Raden är per kund: tenant 1 behåller `app.settings`, övriga får `app.settings.t{id}` (aldrig kund 1:s värden). */
function flow_app_settings_key(): string
{
    return flow_tenant_settings_key(FLOW_APP_SETTINGS_KEY);
}

/**
 * Bolagen för aktuell kund: id => etikett. Kund 1 har alltid Huvudkontor och Filial (som förut). Kund > 1 har bara de bolag
 * som finns som rader i `companies` (inget standardbolag). Id:t måste vara ett kort slug.
 *
 * @return array<string, string>
 */
function flow_app_company_catalog(): array
{
    if (!function_exists('flow_tenant_param') || flow_tenant_param() === 1) {
        // Kund 1 har alltid sina standardbolag (kundens katalog, kunder/flow/bolag_personer.php), som förut.
        $builtin = [];
        foreach (function_exists('flow_default_companies') ? flow_default_companies() : [] as $id => $fields) {
            $builtin[(string) $id] = (string) ($fields['label'] ?? $id);
        }

        return $builtin;
    }
    $out = [];
    try {
        $rows = function_exists('flow_tenant_config_load') ? (flow_tenant_config_load()['companies'] ?? []) : [];
    } catch (FlowTenantRequired | FlowTenantUnknownHost $e) {
        throw $e;
    } catch (Throwable) {
        $rows = [];
    }
    foreach (is_array($rows) ? $rows : [] as $id => $fields) {
        $id = (string) $id;
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $id) !== 1) {
            continue;
        }
        $label = trim((string) (is_array($fields) ? ($fields['label'] ?? '') : ''));
        $out[$id] = $label !== '' ? $label : $id;
    }

    return $out;
}

/** @return array<string, array{0:string,1:bool}> nyckel => [etikett, standard] */
function flow_app_settings_schema(): array
{
    $out = [];
    foreach (flow_app_company_catalog() as $id => $label) {
        $out['company_' . $id] = [$label, false];
    }
    $stacks = flow_app_stack_toggles_offered() ? [
        'module_sok' => ['Globalt sök (sökfält i menyn)', true],
        'module_team' => ['Teamstack (Användare)', true],
        'module_whatsapp' => ['WhatsApp Business', false], // vilande: bara kund utan egen meny, Flow oförändrad
    ] : [];

    return $out + [
        'module_inkorg' => ['Inkorg', true],
        'module_reminders' => [flow_reminders_app_name(), true],
        'module_bookings' => ['Kalender (bokningar)', true],
        'module_notes' => ['Interna anteckningar', true],
        'module_fullmakter' => ['E-signering', true],
    ] + $stacks;
}

/**
 * Reglagen (sök, Användare) och märket visas och gäller bara för kund utan egen meny (kroken menu_items).
 * Schemat har dem därför bara för sådan kund. En kund med egen meny, Flow, har ett oförändrat schema, alla stackar på och ser sin sida som förut.
 */
function flow_app_stack_toggles_offered(): bool
{
    return !function_exists('flow_ext_has') || !flow_ext_has('menu_items');
}

/** Globalt sökfält: på för kund utan egen meny (reglaget module_sok, standard på). Kund med egen meny, Flow, har det av. */
function flow_sok_on(): bool
{
    return flow_app_stack_toggles_offered() && flow_app_module_on('sok');
}

/**
 * Finns en databas att läsa app.settings ur.
 * Saknas sqlite-filen ska sidan inte öppna lagret: första öppningen bygger hela schemat
 * och det spräcker fel-sidans en-sekundsgräns. Utan sparade rader gäller ändå standardvärdena.
 */
function flow_app_settings_db_present(): bool
{
    if (!function_exists('flow_driver') || !function_exists('flow_config')) {
        return false;
    }
    $driver = flow_driver();
    if ($driver === 'mysql') {
        return true;
    }
    $path = (string) (flow_config()['db']['sqlite_path'] ?? '');
    if ($driver === 'sqlite') {
        return $path !== '' && is_file($path);
    }
    if ($driver === 'json' && function_exists('flow_store_pdo_override')) {
        return $path !== '' && is_file($path);
    }

    return false;
}

function flow_app_settings_pdo(bool $create = false): ?PDO
{
    try {
        if (!function_exists('flow_store')) {
            return null;
        }
        if (!$create && !flow_app_settings_db_present()) {
            return null;
        }
        $store = flow_store();

        return (class_exists('FlowPdoStore') && $store instanceof FlowPdoStore) ? $store->pdo() : null;
    } catch (Throwable) {
        return null;
    }
}

/** @return array<string, bool> */
function flow_app_settings(): array
{
    // Cachen märks med kunden den lästes för (en handsatt cache utan märke, som i tester, gäller alla).
    $mark = $GLOBALS['_FLOW_APP_SETTINGS_TENANT'] ?? null;
    if (isset($GLOBALS['_FLOW_APP_SETTINGS']) && is_array($GLOBALS['_FLOW_APP_SETTINGS']) && ($mark === null || $mark === flow_tenant_param())) {
        return $GLOBALS['_FLOW_APP_SETTINGS'];
    }
    $saved = [];
    $pdo = flow_app_settings_pdo();
    if ($pdo !== null) {
        try {
            $raw = SettingsRepository::on($pdo)->read(flow_app_settings_key());
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $saved = is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            $saved = [];
        }
    }
    $out = [];
    foreach (flow_app_settings_schema() as $key => [, $default]) {
        $out[$key] = array_key_exists($key, $saved) ? (bool) $saved[$key] : $default;
    }
    $GLOBALS['_FLOW_APP_SETTINGS'] = $out;
    $GLOBALS['_FLOW_APP_SETTINGS_TENANT'] = flow_tenant_param();

    return $out;
}

/** @param array<string, bool> $values */
function flow_app_settings_save(array $values): bool
{
    $pdo = flow_app_settings_pdo(true);
    if ($pdo === null) {
        return false;
    }
    $clean = [];
    foreach (array_keys(flow_app_settings_schema()) as $key) {
        $clean[$key] = (bool) ($values[$key] ?? false);
    }
    $json = json_encode($clean);
    if (!is_string($json)) {
        return false;
    }
    try {
        SettingsRepository::on($pdo)->replace(flow_app_settings_key(), $json);
    } catch (Throwable) {
        return false;
    }
    unset($GLOBALS['_FLOW_APP_SETTINGS'], $GLOBALS['_FLOW_APP_SETTINGS_TENANT']);

    return true;
}

function flow_app_module_on(string $module): bool
{
    $s = flow_app_settings();

    return $s['module_' . $module] ?? true;
}

/** @return list<string> påslagna bolag för väljaren */
function flow_app_companies_on(): array
{
    $s = flow_app_settings();
    $out = [];
    foreach (array_keys(flow_app_company_catalog()) as $co) {
        if (!empty($s['company_' . $co])) {
            $out[] = $co;
        }
    }

    return $out;
}

/** Bolag som appen ska låsas till, eller null om fritt val (båda på). */
function flow_app_forced_company(): ?string
{
    $on = flow_app_companies_on();
    $all = flow_app_company_catalog();
    if (count($all) > 1 && count($on) === count($all)) {
        return null;
    }

    // Kund 1: första bolaget (Huvudkontor) när inget är på, som förut. Kund > 1 har inget standardbolag.
    return $on[0] ?? (flow_tenant_param() === 1 ? (array_key_first($all) === null ? null : (string) array_key_first($all)) : null);
}

/** Vilken modul en sida hör till, eller null. */
function flow_app_page_module(string $page): ?string
{
    $map = [
        'inkorg' => 'inkorg', 'inkorg-regler' => 'inkorg', 'inkorg-vyer' => 'inkorg', 'inkorg-bilaga' => 'inkorg',
        'reminders' => 'reminders', 'reminder' => 'reminders', 'affarer' => 'reminders',
        'bookings' => 'bookings',
        'notes' => 'notes',
        'fullmakter' => 'fullmakter', 'fullmakt' => 'fullmakter',
        'ordrar' => 'ordrar', 'inloggdiag' => 'team',
    ];

    return $map[$page] ?? null;
}

function flow_app_home_slug(): string
{
    foreach (['reminders', 'inkorg', 'bookings'] as $m) {
        if (flow_app_module_on($m)) {
            return $m;
        }
    }

    // Kund med egen orderkod (Flow) landar på Ordrar som förut. Annars på Inställningar (alltid på), så att startsidan aldrig pekar på en avstängd sida eller en sida som själv skickar vidare hit.
    return function_exists('flow_ext_has') && flow_ext_has('order_flow') && flow_app_module_on('ordrar') ? 'ordrar' : 'installningar';
}
