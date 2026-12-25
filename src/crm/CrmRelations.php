<?php

declare(strict_types=1);

/** CRM-relationer (docs/crm.md). Etikettstext per värde; «okänd» är också det en kontakt utan rad visas som. */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

const CRM_RELATIONS = [
    'kund' => 'Kund',
    'lead' => 'Lead',
    'kollega' => 'Kollega',
    'leverantör' => 'Leverantör',
    'partner' => 'Partner',
    'privat' => 'Privat',
    'okänd' => 'Okänd',
];

function crm_relation_valid(string $relation): bool
{
    return isset(CRM_RELATIONS[$relation]);
}

function crm_relation_label(string $relation): string
{
    return CRM_RELATIONS[$relation] ?? CRM_RELATIONS['okänd'];
}
