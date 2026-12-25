<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Påminnelsemallar för den öppna demon (docs/DEMO.md). Neutrala texter: inga Flow-ord (Huvudkontor, Filial, Flow),
 * inga personuppgifter, signatur «Flowstack Demo · demo@example.test».
 *
 * Katalogen (flow_notiser_rows) lägger till raderna bara när flow_demo_open_active() är sant. Seedern
 * (flow_demo_data_notiser i src/demo_data.php) skriver på/av och «senast» som rader med id som börjar på `demo-`.
 * Raderna är inte redigerbara och raderna är seedade mallar och kan inte redigeras. På/av fungerar, så att brytaren syns.
 */

/** Sant bara i den öppna demon. Fail-closed: saknas funktionen är det av. */
function flow_demo_notiser_active(): bool
{
    return function_exists('flow_demo_open_active') && flow_demo_open_active();
}

/**
 * Definitionerna. `senast` är sekunder före «nu» för senaste lyckade utskick (null = inget utskick).
 * `on` är startläget för på/av. `problems` är skälen till Problem-status.
 *
 * @return list<array{id:string, name:string, channel:string, product:string, company_label:string, stage:string,
 *     trigger:string, body:string, on:bool, senast:?int, problems:list<string>}>
 */
function flow_demo_notiser_defs(): array
{
    $sig = "\n\nVänliga hälsningar\nFlowstack Demo · demo@example.test";

    return [
        [
            'id' => 'demo-bekraft-sol-syd', 'name' => 'Bekräftelse Solpaneler Syd', 'channel' => 'mail',
            'product' => 'sol', 'company_label' => 'Syd', 'stage' => 'Bokning',
            'trigger' => 'Skickas när en solcellsinstallation bokas i appen. Ett mejl per bokning.',
            'body' => "Hej [Kundnamn]!\n\nTack för din bokning. Vi kommer [Datum] kl. [Tid] till [Adress] för installation av solpanelerna." . $sig,
            'on' => true, 'senast' => -7200, 'problems' => [],
        ],
        [
            'id' => 'demo-bekraft-sol-nord', 'name' => 'Bekräftelse Solpaneler Nord', 'channel' => 'mail',
            'product' => 'sol', 'company_label' => 'Nord', 'stage' => 'Bokning',
            'trigger' => 'Skickas när en solcellsinstallation bokas i appen. Ett mejl per bokning.',
            'body' => "Hej [Kundnamn]!\n\nDin installation av solpanelerna är bokad [Datum] kl. [Tid] på [Adress]. Behöver du ändra tiden? Svara på detta mejl." . $sig,
            'on' => true, 'senast' => -90000, 'problems' => [],
        ],
        [
            'id' => 'demo-bekraft-batteri-syd', 'name' => 'Bekräftelse Batteri Syd', 'channel' => 'mail',
            'product' => 'batteri', 'company_label' => 'Syd', 'stage' => 'Bokning',
            'trigger' => 'Skickas när en batteriinstallation bokas i appen. Ett mejl per bokning.',
            'body' => "Hej [Kundnamn]!\n\nBatteriet är bokat [Datum] kl. [Tid] på [Adress]. Vi återkommer om något ändras." . $sig,
            'on' => true, 'senast' => -259200, 'problems' => [],
        ],
        [
            'id' => 'demo-uppfoljning-batteri-nord', 'name' => 'Uppföljning Batteri Nord', 'channel' => 'mail',
            'product' => 'batteri', 'company_label' => 'Nord', 'stage' => 'Uppföljning',
            'trigger' => 'Skickas dagen före installationen. Avsändaren är inte vald för den här mallen.',
            'body' => "Hej [Kundnamn]!\n\nVi ville höra om du har några frågor inför installationen av batteriet [Datum] kl. [Tid]." . $sig,
            'on' => true, 'senast' => null, 'problems' => ['avsändare saknas'],
        ],
        [
            'id' => 'demo-servicerad-sol-nord', 'name' => 'Serviceråd Solpaneler Nord', 'channel' => 'mail',
            'product' => 'sol', 'company_label' => 'Nord', 'stage' => 'Service',
            'trigger' => 'Skickas en gång om året, tolv månader efter installationen.',
            'body' => "Hej [Kundnamn]!\n\nDags för årligt serviceråd för solpanelerna på [Adress]. Svara gärna på detta mejl om du vill boka." . $sig,
            'on' => false, 'senast' => null, 'problems' => [],
        ],
        [
            'id' => 'demo-sms-laddbox-syd', 'name' => 'Påminnelse installation Elbilsladdare Syd', 'channel' => 'sms',
            'product' => 'laddbox', 'company_label' => 'Syd', 'stage' => 'Bokning',
            'trigger' => 'Skickas 18 timmar före en bokad installation. Bara bokningar i appen.',
            'body' => 'Hej [Kundnamn]! Påminnelse: vi kommer [Datum] kl. [Tid] för installation av elbilsladdaren. /Flowstack Demo',
            'on' => true, 'senast' => -172800, 'problems' => [],
        ],
        [
            'id' => 'demo-sms-service-syd', 'name' => 'Påminnelse service Syd', 'channel' => 'sms',
            'product' => 'service', 'company_label' => 'Syd', 'stage' => 'Service',
            'trigger' => 'Skickas 18 timmar före en bokad servicetid. Bara bokningar i appen.',
            'body' => 'Hej [Kundnamn]! Påminnelse om service [Datum] kl. [Tid] på [Adress]. /Flowstack Demo',
            'on' => true, 'senast' => -432000, 'problems' => [],
        ],
    ];
}

/** Id:n för demo-mallarna. Tomt utanför den öppna demon. @return list<string> */
function flow_demo_notiser_ids(): array
{
    if (!flow_demo_notiser_active()) {
        return [];
    }

    return array_values(array_map(static fn (array $d): string => $d['id'], flow_demo_notiser_defs()));
}

/**
 * Katalograderna för demon. Byggs med flow_notiser_blank så att alla fält finns. Status, senast och problem
 * räknas i flow_notiser_apply, ur brytaren och historiken.
 *
 * @return list<array<string, mixed>>
 */
function flow_demo_notiser_rows(): array
{
    $rows = [];
    foreach (flow_demo_notiser_defs() as $d) {
        $row = flow_notiser_blank($d['id'], $d['name'], $d['channel'], '', $d['product'], $d['stage']);
        $row['company_label'] = $d['company_label'];
        $row['trigger'] = $d['trigger'];
        $row['body'] = $d['body'];
        $row['sender'] = 'Flowstack Demo · demo@example.test';
        $row['problems'] = $d['problems'];
        $row['editable'] = false;
        $rows[] = $row;
    }

    return $rows;
}
