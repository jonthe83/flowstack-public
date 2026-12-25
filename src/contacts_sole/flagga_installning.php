<?php

declare(strict_types=1);

/**
 * Flaggan CONTACTS_SOLE: läge, lagrad inställning, torrkörning och inställningsåtgärden.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_contacts_sole_stored(): string
{
    if (array_key_exists('_FLOW_CONTACTS_SOLE_STORED', $GLOBALS)) {
        return (string) $GLOBALS['_FLOW_CONTACTS_SOLE_STORED'];
    }
    if (!empty($GLOBALS['_FLOW_STORE_OPENING'])) {
        return '';
    }
    $value = '';
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if ($pdo instanceof PDO && function_exists('flow_settings_value')) {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
        $got = flow_settings_value($pdo, $driver, FLOW_CONTACTS_SOLE_KEY);
        $got = strtolower(trim($got ?? ''));
        if ($got === '1' || $got === '0') {
            $value = $got;
        }
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_STORED'] = $value;

    return $value;
}

function flow_contacts_sole_wants_dry(array $input): bool
{
    if (function_exists('flow_kontakt_dry')) {
        return flow_kontakt_dry($input);
    }
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $value = $input['dry'];

    return !($value === false || $value === 0 || $value === '0' || $value === 'false');
}

function flow_contacts_sole_setting_put(bool $on): bool
{
    $pdo = function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO || !function_exists('flow_settings_put')) {
        return false;
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $ok = flow_settings_put($pdo, $driver, FLOW_CONTACTS_SOLE_KEY, $on ? '1' : '0');
    unset($GLOBALS['_FLOW_CONTACTS_SOLE_STORED']);

    return $ok;
}

function flow_contacts_sole(): bool
{
    $explicit = flow_flag_explicit('CONTACTS_SOLE');
    if ($explicit !== null) {
        return $explicit;
    }
    $stored = flow_contacts_sole_stored();
    if ($stored === '1' || $stored === '0') {
        return $stored === '1';
    }

    return flow_flag('CONTACTS_SOLE');
}

/**
 * settings.contacts_sole. dry=1 visar current och would utan att skriva.
 * on=false skriver contacts_sole=0 så flaggan kan slås av igen.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_contacts_sole_setting_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $dry = flow_contacts_sole_wants_dry($input);
    $on = $input['on'] ?? null;
    $want = null;
    if ($on === true || $on === 1 || $on === '1' || $on === 'true') {
        $want = true;
    } elseif ($on === false || $on === 0 || $on === '0' || $on === 'false') {
        $want = false;
    }
    $current = flow_contacts_sole_stored() === '1' ? '1' : '0';
    if ($want === null) {
        return [
            'ok' => false,
            'error' => 'on ska vara true eller false.',
            'status' => 400,
            'dry' => $dry,
            'written' => false,
            'current' => $current,
            'would' => null,
        ];
    }
    $would = $want ? '1' : '0';
    if ($dry) {
        return [
            'ok' => true,
            'dry' => true,
            'written' => false,
            'current' => $current,
            'would' => $would,
            'status' => 200,
        ];
    }
    if (!flow_contacts_sole_setting_put($want)) {
        return [
            'ok' => false,
            'error' => 'Inställningen kunde inte sparas.',
            'status' => 400,
            'dry' => false,
            'written' => false,
            'current' => $current,
            'would' => $would,
        ];
    }

    return [
        'ok' => true,
        'dry' => false,
        'written' => true,
        'current' => $current,
        'would' => $would,
        'value' => flow_contacts_sole_stored(),
        'status' => 200,
    ];
}
