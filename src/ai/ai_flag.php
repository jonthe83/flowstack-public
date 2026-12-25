<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Flaggan för AI-medarbetaren. Egen mekanism (src/flags.php har en sluten lista). Källan är konfignyckeln
 * `ai_medarbetare_tenants`: en lista med tenant-id (heltal). Default är att nyckeln saknas, alltså av för alla.
 * Nyckeln står i ingen incheckad fil: lokalt läggs den i den ogitade config.php (docs/ai-medarbetare.md).
 * Ingen miljövariabel, ingen $GLOBALS-väg och aldrig i den öppna demon. Ingen DB-kontakt.
 */
function flow_ai_enabled(?int $tenant = null): bool
{
    if (!function_exists('flow_config')) {
        return false;
    }
    if (function_exists('flow_demo_open_active') && flow_demo_open_active()) {
        return false;
    }
    $list = flow_config()['ai_medarbetare_tenants'] ?? null;
    if (!is_array($list) || !array_is_list($list)) {
        return false;
    }
    foreach ($list as $id) {
        if (!is_int($id)) {
            return false; // fel typ i listan: hellre av än gissa
        }
    }
    $tenant ??= function_exists('flow_tenant_param') ? flow_tenant_param() : 1;

    return $tenant > 0 && in_array($tenant, $list, true);
}
