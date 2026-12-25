<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/*
 * Neutral startdata för Inkorgens regler och listor. Kundens egen (krok templates, nyckel inkorg_seed) ersätter den.
 * Skrivs EN gång och redigeras sedan på Regler-sidan. Utvärderaren (inkorg.php) läser bara data, aldrig den här filen.
 */

/** Service = support och befintliga kunder (Grok sätter typen utifrån instruktionen). */
function flow_inkorg_seed_service_types(): array
{
    return ['Support', 'Bokning/ombokning'];
}

/** Osorterat visar inte service, information eller skräp (de har egna vyer). */
function flow_inkorg_seed_unsorted_skip(): array
{
    return array_merge(flow_inkorg_seed_service_types(), ['Information', 'Skräp']);
}

/** Kundens startdata (krok templates, nyckel inkorg_seed: lists|rules|tags|views|settings|menu), eller null när kunden saknar den. */
function flow_inkorg_seed_ext(string $part): mixed
{
    $custom = flow_ext_template('inkorg_seed');

    return is_callable($custom) ? $custom($part) : null;
}

function flow_inkorg_seed_lists(): array
{
    $ext = flow_inkorg_seed_ext('lists');

    return is_array($ext) ? $ext : [];
}

function flow_inkorg_seed_rules(): array
{
    $ext = flow_inkorg_seed_ext('rules');

    return is_array($ext) ? $ext : [];
}

function flow_inkorg_seed_tags(): array
{
    $ext = flow_inkorg_seed_ext('tags');

    return is_array($ext) ? $ext : ['test' => ['name' => 'Test'], 'service' => ['name' => 'Service'], 'skrap' => ['name' => 'Skräp'], 'support' => ['name' => 'Support']];
}

function flow_inkorg_seed_views(): array
{
    $ext = flow_inkorg_seed_ext('views');
    if (is_array($ext)) {
        return $ext;
    }
    $v = fn(string $id, string $name, array $f) => ['id' => $id, 'name' => $name, 'owner' => '', 'company' => '', 'filter' => $f + ['tag' => '', 'status' => [], 'type' => '', 'priority' => 0, 'review' => false, 'assignee' => '']];

    return [
        $v('v-mig', 'Tilldelade mig', ['assignee' => 'me', 'status' => ['open', 'waiting_customer', 'waiting_supplier']]),
        $v('v-otilldelade', 'Otilldelade', ['assignee' => 'none', 'status' => ['open']]),
        $v('v-servicekund', 'Service', ['types' => flow_inkorg_seed_service_types(), 'status' => ['open']]),
        $v('v-allt', 'Allt', ['status' => ['open']]),
        $v('v-oppna', 'Öppna', ['status' => ['open']]),
        $v('v-leads', 'Leads – öppna', ['type' => 'Ny lead', 'status' => ['open']]),
        $v('v-vantar', 'Väntar', ['status' => ['waiting_customer', 'waiting_supplier']]),
        $v('v-vantar-offert', 'Väntar på offert', ['status' => ['open'], 'awaiting_quote' => true]),
        $v('v-granska', 'Behöver granskas', ['review' => true, 'status' => ['open']]),
        $v('v-stangda', 'Stängda', ['status' => ['closed']]),
        $v('v-historik', 'Historik', ['historik' => true]),
        $v('v-skrap', 'Skräp', ['types' => ['Skräp']]),
        $v('v-atgard', 'Kräver åtgärd från oss', ['types' => ['Kräver åtgärd från oss'], 'status' => ['open']]),
        $v('v-information', 'Information', ['types' => ['Information'], 'status' => ['open']]),
        $v('v-papperskorg', 'Papperskorg', ['deleted' => true]),
    ];
}

/**
 * Vilka vyer som visas i menyn när rules.json byggs första gången (views_v4), [vy-id => namn] i menyordning. Övriga vyer döljs
 * med «Visa i menyn» (ändras på Vyer). Kundens egen lista (inkorg_seed, del menu) eller kärnans neutrala, med vyerna ovan.
 *
 * @return array<string,string>
 */
function flow_inkorg_seed_menu(): array
{
    $ext = flow_inkorg_seed_ext('menu');
    if (is_array($ext)) {
        return $ext;
    }

    return ['v-mig' => 'Tilldelade mig', 'v-otilldelade' => 'Otilldelade', 'v-servicekund' => 'Service', 'v-vantar' => 'Väntar', 'v-information' => 'Information', 'v-papperskorg' => 'Papperskorg'];
}

/** Grok-instruktionen (redigeras på Regler och inställningar). Kundens egen kommer ur kroken, annars den neutrala. */
function flow_inkorg_seed_settings(): array
{
    $ext = flow_inkorg_seed_ext('settings');
    if (is_array($ext)) {
        return $ext;
    }

    return [
        'intent' => "Avgör vad avsändaren vill. All styrning står här; det finns inga fasta regler i koden.\n"
            . "- Testmejl är typ Information med etikett Test.\n"
            . "- Erbjuder avsändaren oss något (försäljning, tjänster, SEO, leads, finansiering, samarbeten) → Skräp. Nyhetsbrev, reklam, nätfiske och bedrägeri → Skräp.\n"
            . "- Köpintresse är alltid Ny lead: offert, pris, eller att någon vill köpa eller beställa. Aldrig Information.\n"
            . "- Den som vill sälja eller samarbeta med oss, eller skriver till många mottagare, är inte Ny lead.\n"
            . "- En tråd som personal startat är inte Ny lead, även ett Re:-svar.\n"
            . "- Ber avsändaren om vår hjälp eller våra produkter → Ny lead om det är en ny förfrågan, annars Support (frågor, ärenden och klagomål från befintliga kunder) eller Bokning/ombokning. Signering och dokument → Information.\n"
            . "- Information till oss som inte kräver något (orderbekräftelser, kvitton, aviseringar) → Information.\n"
            . "- Leverantör, nätägare eller myndighet som ber oss göra något eller återkomma → Kräver åtgärd från oss.\n"
            . "- Är du osäker, sätt säkerhet under " . FLOW_INKORG_REVIEW_BELOW . ".",
        'product_tags' => [],
        'examples' => [],
    ];
}


