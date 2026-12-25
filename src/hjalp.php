<?php

declare(strict_types=1);

/**
 * Hjälpavsnittets innehåll och logik. Ren PHP, ingen databas.
 * Artiklar med status 'utkast' syns bara för admin (flow_is_admin()). De 15 artiklarna är publicerade (godkända 2026-12-17).
 * Sidan skriver aldrig något; allt är läsning.
 */

function hjalp_sektioner(): array
{
    return [
        'kom-igang' => ['titel' => 'Kom igång', 'under' => null],
        'attgora' => ['titel' => 'Att göra', 'under' => null],
        'inkorg' => ['titel' => 'Inkorg', 'under' => null],
        'kontakter' => ['titel' => 'Kontakter', 'under' => null],
        'salj' => ['titel' => 'Sälj & drift', 'under' => null],
        'offerter' => ['titel' => 'Offerter', 'under' => 'salj'],
        'kalender' => ['titel' => 'Kalender', 'under' => null],
        'bokningar' => ['titel' => 'Bokningar', 'under' => 'kalender'],
    ];
}

function hjalp_steg(string $rubrik, string $text, ?string $bild = null, string $bildtext = ''): array
{
    return ['rubrik' => $rubrik, 'text' => $text, 'bild' => $bild, 'bildtext' => $bildtext];
}

/** Artiklarna. Alla är publicerade (godkända av chefen 2026-12-17). Text med <b> är det enda som får vara HTML. */
function hjalp_artiklar(): array
{
    return [
        [
            'slug' => 'hitta-i-menyn',
            'titel' => 'Hitta rätt i Flowstack',
            'sektion' => 'kom-igang',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Så ser menyn till vänster ut och var du hittar det du söker.',
            'video' => null,
            'steg' => [
                hjalp_steg('Öppna menyn', 'Menyn till vänster innehåller Översikt, Inkorg, Kalender, Kontakter, Att göra, Sälj & drift, Flowstack och Övrigt.', 'oversikt.webp', 'Menyn till vänster i Flowstack.'),
                hjalp_steg('Sök högst upp', 'Sök kontakter och mejl i sökfältet högst upp i menyn.'),
            ],
            'tips' => null,
            'relaterade' => ['felanmalan'],
            'nyckelord' => ['meny', 'översikt', 'navigera', 'start'],
        ],
        [
            'slug' => 'felanmalan',
            'titel' => 'Anmäl ett fel eller en bugg',
            'sektion' => 'kom-igang',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Hittade du ett fel? Så skickar du en felanmälan till oss.',
            'video' => null,
            'steg' => [
                hjalp_steg('Öppna Fel och buggar', 'Klicka på <b>Övrigt</b> i menyn och välj <b>Fel och buggar</b>. Du kommer dit även från länken <b>Kontakta support</b> längst ner i hjälpen. Välj fliken <b>Felanmälan</b>.', 'felanmalan.webp', 'Fliken Felanmälan under Fel och buggar.'),
                hjalp_steg('Beskriv felet', 'Skriv en <b>Beskrivning</b> av vad som hände och vad du försökte göra.'),
                hjalp_steg('Skicka', 'Bifoga en skärmdump om det hjälper och klicka på <b>Skicka</b>.'),
            ],
            'tips' => null,
            'relaterade' => ['hitta-i-menyn'],
            'nyckelord' => ['fel', 'bugg', 'felanmälan', 'support', 'problem'],
        ],
        [
            'slug' => 'lagg-till-uppgift',
            'titel' => 'Lägg till en uppgift i Att göra',
            'sektion' => 'attgora',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Skriv en uppgift, välj när den ska göras och bocka av den när den är klar.',
            'video' => ['fil' => 'attgora.mp4', 'langd' => '0:33', 'poster' => 'attgora.webp'],
            'steg' => [
                hjalp_steg('Öppna Att göra', 'Klicka på <b>Att göra</b> i menyn.'),
                hjalp_steg('Skriv uppgiften', 'Skriv uppgiften i rutan <b>Ny uppgift</b> högst upp.', 'attgora_ny.webp', 'Rutan Ny uppgift högst upp i Att göra.'),
                hjalp_steg('Välj när och lägg till', 'Välj när uppgiften ska göras, till exempel <b>Idag</b>, och klicka på <b>Lägg till</b>.'),
                hjalp_steg('Bocka av när den är klar', 'Bocka i rutan när uppgiften är klar. Listan delas i Försenat, Idag och Kommande. <b>Min dag</b> överst räknar det som är försenat och det som ska göras idag. Med stjärnan samlas uppgiften under <b>Viktigt</b>.', 'attgora.webp', 'Listan delas i Försenat, Idag och Kommande.'),
            ],
            'tips' => 'Finns det förslag från kalendern visas de i rutan <b>Fångat från kalendern</b>, och blir en uppgift först när du klickar på <b>Lägg till</b>. Fliken <b>Affärer</b> visar dina affärer, och knapparna <b>Svara</b>, <b>Boka</b> och <b>Ring</b> finns på rader med en kontakt.',
            'relaterade' => ['bocka-av'],
            'nyckelord' => ['uppgift', 'att göra', 'lägg till', 'ny uppgift', 'påminnelse', 'todo'],
        ],
        [
            'slug' => 'bocka-av',
            'titel' => 'Bocka av och följ upp uppgifter',
            'sektion' => 'attgora',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Filtrera uppgifterna efter var de kommer från och ångra en avbockning.',
            'video' => null,
            'steg' => [
                hjalp_steg('Använd filtren', 'Välj <b>Alla</b>, <b>Egna</b>, <b>Inkorg</b>, <b>Kalender</b>, <b>Affärer</b>, <b>E-signering</b>, <b>Tilldelat mig</b> eller <b>Tilldelat andra</b> för att se uppgifter från olika håll. <b>Affärer</b> visar dina affärer och affärer som ingen har tagit. Affärer utan ansvarig märks med <b>Ingen ansvarig</b> på raden.', 'attgora.webp', 'Filtren ovanför listan i Att göra.'),
                hjalp_steg('Svara, boka eller ring', 'Har en rad en kontakt visas knapparna <b>Svara</b>, <b>Boka</b> och <b>Ring</b>. <b>Svara</b> öppnar ärendet i Inkorgen, eller ett nytt ärende för kontakten. <b>Boka</b> öppnar en ny bokning i Kalendern med kontakten vald. <b>Ring</b> visas bara när kontakten har ett telefonnummer. Inget skickas av sig självt.'),
                hjalp_steg('Påminn om signering', 'Avtal som väntar på signatur, snart går ut eller har nekats visas med etiketten <b>E-signering</b>. Klicka på <b>Påminn</b> och sedan på <b>Skicka påminnelse</b> för att mejla mottagaren. Inget skickas förrän du bekräftat.'),
                hjalp_steg('Inget svar sedan', 'Ett ärende från Inkorgen som kommit tillbaka av en påminnelse visar <b>Inget svar sedan</b> och datumet på raden, till exempel <b>Inget svar sedan 17 dec</b>. Svara kunden eller hantera ärendet i Inkorgen.'),
                hjalp_steg('Bocka av', 'Bocka i rutan när uppgiften är klar.'),
                hjalp_steg('Ångra', 'Efter att du bockat av visas en ruta med <b>Ångra</b>. Klicka där om du bockade av fel, så är uppgiften öppen igen.'),
            ],
            'tips' => null,
            'relaterade' => ['lagg-till-uppgift'],
            'nyckelord' => ['bocka av', 'klar', 'filter', 'uppgift', 'följ upp'],
        ],
        [
            'slug' => 'svara-pa-ett-mejl',
            'titel' => 'Svara på ett mejl i Inkorgen',
            'sektion' => 'inkorg',
            'status' => 'publicerad',
            'minuter' => 2,
            'ingress' => 'Så hittar du ett ärende som väntar på svar och skickar ditt svar.',
            'video' => ['fil' => 'inkorg.mp4', 'langd' => '0:29', 'poster' => 'inkorg_lista.webp'],
            'steg' => [
                hjalp_steg('Öppna Inkorgen', 'Klicka på <b>Inkorg</b> i menyn. Under <b>Behöver svar</b> ser du ärendena som väntar på dig.', 'inkorg_lista.webp', 'Listan Behöver svar i Inkorgen.'),
                hjalp_steg('Öppna ärendet', 'Klicka på ärendet i listan.', 'inkorg_oppet.webp', 'Ett öppnat ärende.'),
                hjalp_steg('Skriv svaret', 'Klicka i rutan <b>Svara …</b> längst ner och skriv ditt svar.', 'inkorg_svar.webp', 'Svarsrutan längst ner i ärendet.'),
                hjalp_steg('Välj en påminnelse (valfritt)', 'Under svaret kan du välja <b>Påminn mig om inget svar</b>: <b>2 dagar</b>, <b>3 dagar</b>, <b>1 vecka</b> eller <b>Eget datum…</b>. Standard är <b>Ingen</b>, och du kan ångra ett val genom att välja <b>Ingen</b> igen. Påminnelsen sätts när svaret skickas, inte när du sparar ett utkast. Skickar du ett nytt svar utan påminnelse ligger den tidigare påminnelsen kvar tills kunden svarar eller du tar bort den. Påminnelsen skickar inget till kunden.'),
                hjalp_steg('Skicka', 'Kontrollera svaret och klicka på <b>Skicka och stäng</b>.'),
                hjalp_steg('Om kunden inte svarar', 'Inget skickas till kunden av påminnelsen. Om kunden inte har svarat när datumet har kommit, kommer ärendet tillbaka till <b>Behöver svar</b> och syns i <b>Att göra</b> med texten <b>Inget svar sedan</b> och datumet. Om kunden svarar före datumet händer ingenting: kundens svar tar bort påminnelsen.'),
                hjalp_steg('Ändra eller ta bort påminnelsen', 'Det skickade svaret visar märket <b>Påminnelse</b> med datumet. Klicka på <b>Ändra</b> för att byta datum, eller på <b>Ta bort påminnelsen</b>.'),
            ],
            'tips' => 'Vill du lämna över ärendet till en kollega? Välj namnet under <b>Ansvarig</b> högst upp i ärendet.',
            'relaterade' => ['fardiga-svar', 'klart'],
            'nyckelord' => ['svara', 'mejl', 'svar', 'skicka', 'behöver svar', 'ärende', 'inkorg'],
        ],
        [
            'slug' => 'fardiga-svar',
            'titel' => 'Använd färdiga svar',
            'sektion' => 'inkorg',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Infoga en färdig mall i svarsrutan i stället för att skriva från början.',
            'video' => null,
            'steg' => [
                hjalp_steg('Öppna svarsrutan', 'Öppna ett ärende och klicka i svarsrutan längst ner.'),
                hjalp_steg('Välj en mall', 'Klicka på <b>Färdiga svar</b> nere till höger och välj en mall. Skriv i rutan <b>Sök bland färdiga svar</b> för att hitta rätt.', 'inkorg_svar.webp', 'Knappen Färdiga svar nere till höger i svarsrutan.'),
                hjalp_steg('Kontrollera förhandsvisningen', 'Förhandsvisningen visar mallen med värdena ifyllda, och de markeras. <b>{förnamn}</b> och <b>{namn}</b> är kundens namn, <b>{företag}</b> är kundens företag, <b>{ansvarig}</b> är ärendets ansvariga och <b>{avsändare}</b> är du som svarar.'),
                hjalp_steg('Infoga eller avbryt', 'Klicka på <b>Infoga i svaret</b> för att lägga in mallen i svarsrutan. Klicka på <b>Avbryt</b> om du inte vill använda någon mall. Inget skickas av det här. Du skickar själv, som vanligt.'),
            ],
            'tips' => null,
            'relaterade' => ['svara-pa-ett-mejl'],
            'nyckelord' => ['mall', 'färdiga svar', 'svar', 'mejl'],
        ],
        [
            'slug' => 'klart',
            'titel' => 'Flytta ett ärende till Klart',
            'sektion' => 'inkorg',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'När ett ärende är avklarat flyttar du det till Klart.',
            'video' => null,
            'steg' => [
                hjalp_steg('Öppna ärendet', 'Klicka på ärendet i listan.'),
                hjalp_steg('Klicka på Klart', 'Klicka på knappen <b>Klart</b> högst upp i ärendet.', 'inkorg_oppet.webp', 'Knappen Klart högst upp i ärendet.'),
                hjalp_steg('Hitta det i Klart', 'Ärendet finns sedan i listan <b>Klart</b> till vänster.'),
            ],
            'tips' => null,
            'relaterade' => ['svara-pa-ett-mejl'],
            'nyckelord' => ['klart', 'avsluta', 'stäng', 'ärende'],
        ],
        [
            'slug' => 'lagg-till-kontakt',
            'titel' => 'Lägg till en ny kontakt',
            'sektion' => 'kontakter',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Skapa en kontakt från början, utan att importera någon fil.',
            'video' => ['fil' => 'kontakt.mp4', 'langd' => '0:31', 'poster' => 'kontakt.webp'],
            'steg' => [
                hjalp_steg('Klicka på Ny kontakt', 'Klicka på knappen <b>Ny kontakt</b> uppe till höger.', 'kontakter_lista.webp', 'Kontaktlistan med knappen Ny kontakt.'),
                hjalp_steg('Fyll i formuläret', 'Fyll i uppgifterna om kontakten.', 'kontakter_ny.webp', 'Formuläret för en ny kontakt.'),
                hjalp_steg('Spara', 'Klicka på <b>Spara</b>.'),
            ],
            'tips' => null,
            'relaterade' => ['hitta-kontakt', 'importera-csv'],
            'nyckelord' => ['kontakt', 'ny', 'lägg till', 'skapa', 'person', 'kund'],
        ],
        [
            'slug' => 'hitta-kontakt',
            'titel' => 'Hitta och öppna en kontakt',
            'sektion' => 'kontakter',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Sök fram en kontakt, se senaste händelse och tidslinje.',
            'video' => null,
            'steg' => [
                hjalp_steg('Sök', 'Skriv namn eller mejl i sökfältet högst upp.'),
                hjalp_steg('Öppna kontakten', 'Klicka på kontakten i listan.', 'kontakter_oppen.webp', 'En öppen kontakt.'),
                hjalp_steg('Senast i kontakt', 'Under varje kontakt i listan visas när du senast hade kontakt och vilken typ: mejl, bokning, påminnelse, affär eller anteckning. Kontakter utan kontakt på 30 dagar markeras med rött.'),
                hjalp_steg('Snabbval', 'Under listan finns snabbval: <b>Har öppen affär</b> och <b>Inte hörts av på 30 dagar</b>. Klicka för att filtrera listan.'),
                hjalp_steg('Tidslinje', 'Öppna en kontakt och klicka på fliken <b>Tidslinje</b> för att se alla händelser i datumordning. Filtrera per typ med knapparna, och klicka <b>Visa äldre</b> för att ladda fler.'),
            ],
            'tips' => null,
            'relaterade' => ['lagg-till-kontakt'],
            'nyckelord' => ['hitta', 'sök', 'kontakt', 'öppna', 'senast', 'tidslinje', 'inte hörts av'],
        ],
        [
            'slug' => 'importera-csv',
            'titel' => 'Importera kontakter från en CSV-fil',
            'sektion' => 'kontakter',
            'status' => 'publicerad',
            'minuter' => 2,
            'ingress' => 'Ta in en lista med kontakter från en CSV-fil.',
            'video' => null,
            'steg' => [
                hjalp_steg('Öppna importen', 'Klicka på <b>Importera CSV</b> i Kontakter.', 'kontakter_csv.webp', 'Knappen Importera CSV.'),
                hjalp_steg('Välj fil', 'Välj den CSV-fil du vill importera.'),
                hjalp_steg('Följ stegen', 'Följ stegen på skärmen.'),
            ],
            'tips' => null,
            'relaterade' => ['lagg-till-kontakt'],
            'nyckelord' => ['import', 'csv', 'fil', 'kontakter', 'excel'],
        ],
        [
            'slug' => 'affarer',
            'titel' => 'Håll koll på affärerna i Sälj & drift',
            'sektion' => 'salj',
            'status' => 'publicerad',
            'minuter' => 2,
            'ingress' => 'Affärerna visas som en lista, och du kan växla till en tavla med en kolumn per steg.',
            'video' => ['fil' => 'affar.mp4', 'langd' => '0:38', 'poster' => 'affar.webp'],
            'steg' => [
                hjalp_steg('Öppna Sälj & drift', 'Klicka på <b>Sälj & drift</b> i menyn.'),
                hjalp_steg('Välj flik', 'Flikarna <b>Affärer</b> och <b>Påminnelser</b> visar olika vyer. Affärer öppnas som en lista. Byt till tavlan med växlaren <b>Lista</b> | <b>Tavla</b>.', 'salj_lista.webp', 'Affärer som lista, med växlaren Lista | Tavla.'),
                hjalp_steg('Se affärerna per steg', 'Klicka på <b>Tavla</b> för att se en kolumn per steg, till exempel Ny och Offert skickad. Klicka på <b>Lista</b> för att komma tillbaka.', 'salj.webp', 'Tavlan med en kolumn per steg.'),
                hjalp_steg('Lägg till en affär', 'Klicka på <b>Ny affär</b> och fyll i uppgifterna.', 'salj_ny_affar.webp', 'Formuläret för en ny affär.'),
            ],
            'tips' => null,
            'relaterade' => ['paminnelser', 'offerter-folja'],
            'nyckelord' => ['affär', 'affärer', 'sälj', 'drift', 'kolumn', 'ny affär', 'lista', 'tavla'],
        ],
        [
            'slug' => 'paminnelser',
            'titel' => 'Påminnelser: vem du ska kontakta',
            'sektion' => 'salj',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Se vilka du ska höra av dig till och när det förfaller.',
            'video' => null,
            'steg' => [
                hjalp_steg('Öppna fliken Påminnelser', 'Klicka på fliken <b>Påminnelser</b> i Sälj & drift. Listan visar förfallodatum.', 'salj_paminnelser.webp', 'Listan över påminnelser med förfallodatum.'),
                hjalp_steg('Börja med det som förfaller först', 'Titta på förfallodatumet för att se vem du ska kontakta först.'),
                hjalp_steg('Logga kontakten', 'Logga kontakten i påminnelsen när du har hört av dig.'),
            ],
            'tips' => null,
            'relaterade' => ['affarer'],
            'nyckelord' => ['påminnelse', 'förfaller', 'kontakta', 'logga', 'ring'],
        ],
        [
            'slug' => 'offerter-folja',
            'titel' => 'Följ offerter i Sälj & drift',
            'sektion' => 'offerter',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Hitta de offerter som är skickade och se hur det går.',
            'video' => null,
            'steg' => [
                hjalp_steg('Hitta offerten', 'Under Affärer ser du varje affärs steg i listan. Byt till <b>Tavla</b> med växlaren <b>Lista</b> | <b>Tavla</b> för att se offerterna samlade i kolumnen <b>Offert skickad</b>.', 'salj.webp', 'Kolumnen Offert skickad på tavlan.'),
                hjalp_steg('Följ upp', 'Öppna affären för att se status och nästa steg.'),
            ],
            'tips' => null,
            'relaterade' => ['affarer', 'paminnelser'],
            'nyckelord' => ['offert', 'offerter', 'följ', 'skickad', 'godkänd'],
        ],
        [
            'slug' => 'kalender-vyer',
            'titel' => 'Se kalendern i vecka eller månad',
            'sektion' => 'kalender',
            'status' => 'publicerad',
            'minuter' => 1,
            'ingress' => 'Växla mellan veckovy och månadsvy och bläddra mellan perioderna.',
            'video' => null,
            'steg' => [
                hjalp_steg('Välj vy', 'Använd knapparna för att växla mellan vy för vecka och vy för månad.', 'kalender_vecka.webp', 'Kalendern i veckovy.'),
                hjalp_steg('Bläddra framåt och bakåt', 'Använd pilarna för att gå framåt eller bakåt i tiden.', 'kalender_manad.webp', 'Kalendern i månadsvy.'),
            ],
            'tips' => null,
            'relaterade' => ['boka-tid'],
            'nyckelord' => ['kalender', 'vecka', 'månad', 'vy', 'pil', 'bläddra'],
        ],
        [
            'slug' => 'boka-tid',
            'titel' => 'Boka en ny tid i kalendern',
            'sektion' => 'bokningar',
            'status' => 'publicerad',
            'minuter' => 2,
            'ingress' => 'Lägg in en bokning med dag, tid och kund.',
            'video' => ['fil' => 'boka.mp4', 'langd' => '0:27', 'poster' => 'boka.webp'],
            'steg' => [
                hjalp_steg('Klicka på Boka ny tid', 'Klicka på knappen <b>Boka ny tid</b>.'),
                hjalp_steg('Fyll i dag, tid och kund', 'Välj dag och tid och vilken kund bokningen gäller.', 'kalender_boka.webp', 'Formuläret för att boka en ny tid.'),
                hjalp_steg('Spara', 'Klicka på <b>Spara</b>.'),
            ],
            'tips' => null,
            'relaterade' => ['kalender-vyer'],
            'nyckelord' => ['boka', 'bokning', 'tid', 'ny tid', 'kalender', 'möte'],
        ],
    ];
}

/** Startsidans populära artiklar, i den ordningen. Bara synliga visas. */
function hjalp_populara(): array
{
    return ['svara-pa-ett-mejl', 'importera-csv', 'boka-tid', 'lagg-till-uppgift', 'offerter-folja', 'fardiga-svar'];
}

/**
 * Sidan visar admin utkast. Icke-admin och saknad flow_is_admin() ger false.
 */
function hjalp_admin(): bool
{
    return function_exists('flow_is_admin') && (bool) flow_is_admin();
}

function hjalp_synlig(array $artikel): bool
{
    return $artikel['status'] === 'publicerad' || hjalp_admin();
}

/** @return list<array> artiklar som den inloggade användaren får se */
function hjalp_synliga(): array
{
    return array_values(array_filter(hjalp_artiklar(), 'hjalp_synlig'));
}

/** Oavsett synlighet. Används för att hitta sektion för en artikel. */
function hjalp_rad(string $slug): ?array
{
    foreach (hjalp_artiklar() as $artikel) {
        if ($artikel['slug'] === $slug) {
            return $artikel;
        }
    }
    return null;
}

function hjalp_artikel(string $slug): ?array
{
    $artikel = hjalp_rad($slug);
    return $artikel !== null && hjalp_synlig($artikel) ? $artikel : null;
}

function hjalp_sektion_finns(string $key): bool
{
    return isset(hjalp_sektioner()[$key]);
}

function hjalp_sektion_titel(string $key): string
{
    return hjalp_sektioner()[$key]['titel'] ?? $key;
}

/** Sektionsnyckeln själv följt av dess underavsnitt. */
function hjalp_sektion_nycklar(string $key): array
{
    $nycklar = [$key];
    foreach (hjalp_sektioner() as $k => $sektion) {
        if ($sektion['under'] === $key) {
            $nycklar[] = $k;
        }
    }
    return $nycklar;
}

/** Synliga artiklar i exakt denna sektion (inte underavsnitt). */
function hjalp_sektion_direkt(string $key): array
{
    return array_values(array_filter(hjalp_synliga(), static fn (array $a): bool => $a['sektion'] === $key));
}

/** Synliga artiklar i sektionen och dess underavsnitt, föräldern först. */
function hjalp_sektion_artiklar(string $key): array
{
    $ut = [];
    foreach (hjalp_sektion_nycklar($key) as $nyckel) {
        foreach (hjalp_sektion_direkt($nyckel) as $artikel) {
            $ut[] = $artikel;
        }
    }
    return $ut;
}

/** Synliga relaterade artiklar. */
function hjalp_relaterade(array $artikel): array
{
    $ut = [];
    foreach ($artikel['relaterade'] as $slug) {
        $rel = hjalp_artikel($slug);
        if ($rel !== null) {
            $ut[] = $rel;
        }
    }
    return $ut;
}

function hjalp_populara_synliga(): array
{
    $ut = [];
    foreach (hjalp_populara() as $slug) {
        $artikel = hjalp_artikel($slug);
        if ($artikel !== null) {
            $ut[] = $artikel;
        }
    }
    return $ut;
}

function hjalp_utkast_antal(): int
{
    return count(array_filter(hjalp_artiklar(), static fn (array $a): bool => $a['status'] === 'utkast'));
}

/** Texten får bara innehålla <b> och </b> som HTML. Allt annat escapas. */
function hjalp_html(string $text): string
{
    return str_replace(
        ['&lt;b&gt;', '&lt;/b&gt;'],
        ['<b>', '</b>'],
        htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
    );
}

function hjalp_plural(int $antal, string $en, string $flera): string
{
    return $antal . ' ' . ($antal === 1 ? $en : $flera);
}

/**
 * Sök i titel, ingress, nyckelord och stegtext. Alla ord måste finnas (skiftlägesokänsligt).
 * $sektion begränsar till en sektion med underavsnitt.
 */
function hjalp_sok(string $q, ?string $sektion = null): array
{
    $ord = preg_split('/\s+/u', mb_strtolower(trim(mb_substr($q, 0, 100, 'UTF-8')), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($ord === []) {
        return [];
    }
    $nycklar = $sektion === null ? null : hjalp_sektion_nycklar($sektion);
    $ut = [];
    foreach (hjalp_synliga() as $artikel) {
        if ($nycklar !== null && !in_array($artikel['sektion'], $nycklar, true)) {
            continue;
        }
        if (hjalp_matchar($artikel, $ord)) {
            $ut[] = $artikel;
        }
    }
    return $ut;
}

function hjalp_matchar(array $artikel, array $ord): bool
{
    $text = $artikel['titel'] . ' ' . $artikel['ingress'] . ' ' . implode(' ', $artikel['nyckelord']);
    foreach ($artikel['steg'] as $steg) {
        $text .= ' ' . $steg['rubrik'] . ' ' . strip_tags($steg['text']);
    }
    $text = mb_strtolower($text, 'UTF-8');
    foreach ($ord as $o) {
        if (mb_strpos($text, $o, 0, 'UTF-8') === false) {
            return false;
        }
    }
    return true;
}

/** Hjälpens video och undertexter. Bara namn härledda ur artiklarnas video-fält, aldrig användarens sökväg. */
function hjalp_media_namn(): array
{
    $ut = [];
    foreach (hjalp_synliga() as $a) { // utkast bara för admin, som i sidan
        if (is_array($a['video'])) {
            $ut[] = $a['video']['fil'];
            $ut[] = preg_replace('/\.mp4$/', '.vtt', $a['video']['fil']);
        }
    }
    return $ut;
}

/** Sökväg till tillåten mediafil, annars null. */
function hjalp_media_fil(string $namn): ?string
{
    if ($namn === '' || $namn !== basename($namn) || !in_array($namn, hjalp_media_namn(), true)) {
        return null;
    }
    $rot = realpath(__DIR__ . '/../assets/hjalp');
    $fil = realpath(__DIR__ . '/../assets/hjalp/' . $namn);
    if ($rot === false || $fil === false || strpos($fil, $rot . DIRECTORY_SEPARATOR) !== 0 || !is_file($fil)) {
        return null;
    }
    return $fil;
}

/** @return array{0:int,1:int}|null [från, till] inklusive; null vid ogiltig range. Bara en range stöds. */
function hjalp_media_range(string $header, int $size): ?array
{
    if ($size < 1 || !preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
        return null;
    }
    if ($m[1] === '') {
        $n = (int) $m[2];
        return $n < 1 ? null : [max(0, $size - $n), $size - 1];
    }
    $a = (int) $m[1];
    $b = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
    return $a > $b ? null : [$a, $b];
}

function hjalp_media_send(string $namn): never
{
    $metod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $fil = $metod === 'GET' || $metod === 'HEAD' ? hjalp_media_fil($namn) : null;
    $size = $fil === null ? false : filesize($fil);
    if ($fil === null || $size === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Hittas inte';
        exit;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $from = 0;
    $to = $size - 1;
    $rangeHdr = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($rangeHdr !== '') {
        $r = hjalp_media_range($rangeHdr, $size);
        if ($r === null) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        [$from, $to] = $r;
        http_response_code(206);
        header('Content-Range: bytes ' . $from . '-' . $to . '/' . $size);
    }
    header('Content-Type: ' . (substr($namn, -4) === '.vtt' ? 'text/vtt; charset=utf-8' : 'video/mp4'));
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . ($to - $from + 1));
    $h = $metod === 'GET' ? fopen($fil, 'rb') : false;
    if ($h !== false) {
        fseek($h, $from);
        $kvar = $to - $from + 1;
        while ($kvar > 0 && !feof($h)) {
            $buf = (string) fread($h, min(65536, $kvar));
            if ($buf === '') {
                break;
            }
            echo $buf;
            flush();
            $kvar -= strlen($buf);
        }
        fclose($h);
    }
    exit;
}

/** JSON-svar för chattrutans live-sökning. Returnerar populära artiklar utan q, sökresultat med q. */
function hjalp_json_sok(): never
{
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $artiklar = $q !== '' ? hjalp_sok($q) : hjalp_populara_synliga();
    $ut = [];
    foreach ($artiklar as $a) {
        $ut[] = ['slug' => $a['slug'], 'titel' => $a['titel'], 'ingress' => $a['ingress'], 'sektion' => hjalp_sektion_titel($a['sektion'])];
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, max-age=60');
    echo json_encode($ut, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Appens sid-slug (från ?-knappen, p=...) -> artikel-slug. null om appen saknar hjälpartikel.
 */
function hjalp_fran_artikel(string $pslug): ?string
{
    if (strpos($pslug, 'inkorg') === 0) {
        return 'svara-pa-ett-mejl';
    }
    return [
        'attgora' => 'lagg-till-uppgift',
        'kontakter' => 'hitta-kontakt',
        'bookings' => 'boka-tid',
        'reminders' => 'affarer',
        'affarer' => 'affarer',
        'oversikt' => 'hitta-i-menyn',
        'links' => 'hitta-i-menyn',
    ][$pslug] ?? null;
}

/**
 * Mål för ?-knappen: synlig artikel, annars dess sektion, annars startsidan.
 * @return array{typ: string, slug?: string, key?: string}
 */
function hjalp_fran(string $pslug): array
{
    $slug = hjalp_fran_artikel($pslug);
    $rad = $slug === null ? null : hjalp_rad($slug);
    if ($rad === null) {
        return ['typ' => 'start'];
    }
    if (hjalp_artikel($slug) !== null) {
        return ['typ' => 'artikel', 'slug' => $slug];
    }
    if (hjalp_sektion_artiklar($rad['sektion']) !== []) {
        return ['typ' => 'sektion', 'key' => $rad['sektion']];
    }
    return ['typ' => 'start'];
}
