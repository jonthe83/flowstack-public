<?php

declare(strict_types=1);

require_once __DIR__ . '/../../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/../ordrar_parts.php';

/**
 * Administrativt flöde: ordrarnas SQL ligger kvar i kunder/flow/orders/ (layer-gränsen tillåter SQL för ordrar bara där).
 * Kopian har ingen egen SQL. Varje anrop går till det delade repositoryt, med samma frågor och tenantfilter.
 */
final class AfOrderRepository
{
    /**
     * Schemanamn (13 st: DDL, flaggor, restore-logg, sqlite-settings och index). Delegeras till det delade repositoryt
     * bara när kunden har delen order_schema (af_ordrar_order_schema()). Utan delen ger anropen null utan att röra
     * databasen. Övriga metoder delegeras alltid.
     */
    private const SCHEMA = [
        'ensureOrderDeleteUndo', 'ensureDeletedJsonDocs', 'ensureListOrderIndex', 'pageListJsonColumn', 'createBase',
        'contactIndexBackfill', 'listIndexBackfill', 'listJsonBackfill',
        'ensureOrderRestoreLog', 'ensureRestoreLogColumns', 'ensureOrderStateRestoreLog', 'ensureSqliteSettings',
        'listIndexes',
    ];

    public function __call(string $name, array $arguments): mixed
    {
        if (in_array($name, self::SCHEMA, true)) {
            return af_ordrar_order_schema() ? flow_order_repository()->{$name}(...$arguments) : null;
        }

        return flow_order_repository()->{$name}(...$arguments);
    }
}

function af_order_repository(): AfOrderRepository
{
    static $repo = null;
    if (!$repo instanceof AfOrderRepository) {
        $repo = new AfOrderRepository();
    }

    return $repo;
}
