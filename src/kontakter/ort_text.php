<?php

declare(strict_types=1);

/**
 * Text- och ortshjälpare: postnummer, ortsnamn, kontor och platser.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_kontakt_fold_text(string $value): string
{
    return flow_norm_fold($value);
}

/**
 * Postnummer i en text.
 * «17770 9» (fem siffror och en lös siffra) blir 17770.
 * Ett hopklistrat eller annars trasigt nummer blir tomt och ogiltigt, och får inte användas som nyckel.
 *
 * @return array{postal:string,invalid:bool,offset:int,length:int}
 */
function flow_kontakt_postal_scan(string $raw): array
{
    $empty = ['postal' => '', 'invalid' => false, 'offset' => -1, 'length' => 0];
    if ($raw === '') {
        return $empty;
    }
    if (preg_match('/(?<!\d)(\d{3})\s?(\d{2})(?:\s+\d)?(?!\d)/u', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
        return [
            'postal' => $m[1][0] . $m[2][0],
            'invalid' => false,
            'offset' => (int) $m[0][1],
            'length' => strlen($m[0][0]),
        ];
    }
    if (preg_match('/(?<!\d)\d{6,}(?!\d)/u', $raw, $m, PREG_OFFSET_CAPTURE) === 1) {
        return [
            'postal' => '',
            'invalid' => true,
            'offset' => (int) $m[0][1],
            'length' => strlen($m[0][0]),
        ];
    }
    return $empty;
}

function flow_kontakt_postal(string $raw): string
{
    $found = flow_kontakt_postal_scan($raw);
    return $found['invalid'] ? '' : $found['postal'];
}

/** Tar bort «, Sverige» och liknande landssvans från en ort. */
function flow_kontakt_city_name(string $city): string
{
    $city = trim(preg_replace('/\s+/u', ' ', $city) ?? $city);
    $prev = null;
    while ($city !== '' && $city !== $prev) {
        $prev = $city;
        $city = preg_replace('/\s*,?\s*(?:sverige|sweden|suede|suède)\s*$/iu', '', $city) ?? $city;
        $city = preg_replace('/\s*,\s*se\s*$/iu', '', $city) ?? $city;
        $city = preg_replace('/\s+kommun\s*$/iu', '', $city) ?? $city;
        $city = trim($city, " ,");
    }
    if ($city === '') {
        return '';
    }
    $canon = flow_kontakt_place_canon($city);
    if ($canon !== '') {
        return $canon;
    }
    return mb_convert_case($city, MB_CASE_TITLE, 'UTF-8');
}

/** Kontakter-sidan med co=alla visar varje rad, oavsett bolag. */
function flow_kontakter_all_offices(): bool
{
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) ($_GET['co'] ?? '')), 'UTF-8')
        : strtolower(trim((string) ($_GET['co'] ?? '')));

    if (!in_array($raw, ['alla', 'all'], true)) {
        return false;
    }
    if (!function_exists('flow_actor_companies')) {
        return true;
    }
    $actor = flow_actor_companies();
    if ($actor === null) {
        return true;
    }

    $ids = flow_company_ids();

    return $ids !== [] && array_diff($ids, $actor) === [];
}

/**
 * Svenska kommuner och vanliga orter, plus förkortningar som har en hel ort.
 *
 * @return array<string, string>
 */
function flow_kontakt_places(): array
{
    static $map = null;
    if (is_array($map)) {
        return $map;
    }
    $names = [
        'Ale', 'Alingsås', 'Alvesta', 'Aneby', 'Arboga', 'Arjeplog', 'Arvidsjaur', 'Arvika', 'Askersund', 'Avesta',
        'Bengtsfors', 'Berg', 'Bjurholm', 'Bjuv', 'Boden', 'Bollebygd', 'Bollnäs', 'Borgholm', 'Borlänge', 'Borås',
        'Botkyrka', 'Boxholm', 'Bromölla', 'Bräcke', 'Burlöv', 'Båstad', 'Dals-Ed', 'Danderyd', 'Degerfors', 'Dorotea',
        'Eda', 'Ekerö', 'Eksjö', 'Emmaboda', 'Enköping', 'Eskilstuna', 'Eslöv', 'Essunga', 'Fagersta', 'Falkenberg',
        'Falköping', 'Falun', 'Färgelanda', 'Filipstad', 'Finspång', 'Flen', 'Forshaga', 'Gagnef', 'Gällivare', 'Gävle',
        'Gislaved', 'Gnesta', 'Gnosjö', 'Göteborg', 'Götene', 'Gotland', 'Grästorp', 'Grums', 'Gullspång', 'Habo',
        'Hagfors', 'Hallsberg', 'Hallstahammar', 'Halmstad', 'Hammarö', 'Haninge', 'Haparanda', 'Heby', 'Hedemora',
        'Helsingborg', 'Herrljunga', 'Hjo', 'Hofors', 'Huddinge', 'Hudiksvall', 'Hultsfred', 'Hylte', 'Håbo',
        'Hällefors', 'Härjedalen', 'Härnösand', 'Härryda', 'Hässleholm', 'Höganäs', 'Högsby', 'Höör', 'Hörby',
        'Jokkmokk', 'Huvudkontor', 'Jönköping', 'Kalix', 'Kalmar', 'Karlsborg', 'Karlshamn', 'Karlskoga', 'Karlskrona',
        'Karlstad', 'Katrineholm', 'Kil', 'Kinda', 'Kiruna', 'Klippan', 'Knivsta', 'Kramfors', 'Kristianstad',
        'Kristinehamn', 'Krokom', 'Kumla', 'Kungsbacka', 'Kungsör', 'Kungälv', 'Köping', 'Laholm', 'Landskrona',
        'Laxå', 'Lekeberg', 'Leksand', 'Lerum', 'Lessebo', 'Lidingö', 'Lidköping', 'Lilla Edet', 'Lindesberg',
        'Linköping', 'Ljungby', 'Ljusdal', 'Ljusnarsberg', 'Lomma', 'Ludvika', 'Luleå', 'Lund', 'Lycksele', 'Lysekil',
        'Filial', 'Malung-Sälen', 'Malå', 'Mariestad', 'Mark', 'Markaryd', 'Mellerud', 'Mjölby', 'Mora', 'Motala',
        'Mullsjö', 'Munkedal', 'Munkfors', 'Mölndal', 'Mönsterås', 'Mörbylånga', 'Nacka', 'Nora', 'Norberg',
        'Nordanstig', 'Nordmaling', 'Norrköping', 'Norrtälje', 'Norsjö', 'Nybro', 'Nyköping', 'Nykvarn', 'Nynäshamn',
        'Nässjö', 'Ockelbo', 'Olofström', 'Orsa', 'Orust', 'Osby', 'Oskarshamn', 'Ovanåker', 'Oxelösund', 'Pajala',
        'Partille', 'Perstorp', 'Piteå', 'Ragunda', 'Robertsfors', 'Ronneby', 'Rättvik', 'Sala', 'Salem', 'Sandviken',
        'Sigtuna', 'Simrishamn', 'Sjöbo', 'Skara', 'Skellefteå', 'Skinnskatteberg', 'Skurup', 'Skövde', 'Smedjebacken',
        'Sollefteå', 'Sollentuna', 'Solna', 'Sorsele', 'Sotenäs', 'Staffanstorp', 'Stenungsund', 'Stockholm', 'Storfors',
        'Storuman', 'Strängnäs', 'Strömstad', 'Strömsund', 'Sundbyberg', 'Sundsvall', 'Sunne', 'Surahammar', 'Svalöv',
        'Svedala', 'Svenljunga', 'Säffle', 'Säter', 'Sävsjö', 'Söderhamn', 'Söderköping', 'Södertälje', 'Sölvesborg',
        'Tanum', 'Tibro', 'Tidaholm', 'Tierp', 'Timrå', 'Tingsryd', 'Tjörn', 'Tomelilla', 'Torsby', 'Torsås', 'Tranemo',
        'Tranås', 'Trelleborg', 'Trollhättan', 'Trosa', 'Tyresö', 'Täby', 'Uddevalla', 'Ulricehamn', 'Umeå', 'Upplands-Bro',
        'Upplands Väsby', 'Uppsala', 'Uppvidinge', 'Vadstena', 'Vaggeryd', 'Valdemarsvik', 'Vallentuna', 'Vansbro', 'Vara',
        'Varberg', 'Vaxholm', 'Vellinge', 'Vetlanda', 'Vilhelmina', 'Vimmerby', 'Vindeln', 'Vingåker', 'Vårgårda',
        'Vänersborg', 'Vännäs', 'Värmdö', 'Värnamo', 'Västerås', 'Växjö', 'Ydre', 'Ystad', 'Åmål', 'Ånge', 'Åre',
        'Årjäng', 'Åsele', 'Åstorp', 'Åtvidaberg', 'Älmhult', 'Älvdalen', 'Älvkarleby', 'Älvsbyn', 'Ängelholm',
        'Öckerö', 'Ödeshög', 'Örebro', 'Örkelljunga', 'Örnsköldsvik', 'Östersund', 'Österåker', 'Östhammar', 'Östra Göinge',
        'Överkalix', 'Övertorneå',
    ];
    $map = [
        'hbg' => 'Helsingborg',
        'sthlm' => 'Stockholm',
        'gbg' => 'Göteborg',
        'mlm' => 'Filial',
    ];
    foreach ($names as $name) {
        $fold = flow_kontakt_fold_text($name);
        if ($fold !== '') {
            $map[$fold] = $name;
        }
    }
    return $map;
}

/** Känd ort i platslistan. Tom sträng om texten inte är en ort. Hela ortnamnet, inte förkortningen. */
function flow_kontakt_place_canon(string $text): string
{
    $fold = flow_kontakt_fold_text(trim($text, " \t."));
    if ($fold === '') {
        return '';
    }
    if ($fold === 'habo' && mb_strtolower(trim($text, " \t."), 'UTF-8') === 'habo') {
        return 'Habo'; // Habo och Håbo är två kommuner med samma vikta namn, listan rymmer bara den ena.
    }
    $places = flow_kontakt_places();
    return $places[$fold] ?? '';
}

/** Bara förkortningarna Hbg, Sthlm, Gbg och Mlm. En kommun i listan är inte en förkortning. */
function flow_kontakt_place_abbrev(string $token): string
{
    $fold = flow_kontakt_fold_text(trim($token, " \t."));
    return match ($fold) {
        'hbg' => 'Helsingborg',
        'sthlm' => 'Stockholm',
        'gbg' => 'Göteborg',
        'mlm' => 'Filial',
        default => '',
    };
}

/**
 * Orten som redan står i kontaktens adress eller postort. Träffar bara exakt samma ord.
 */
function flow_kontakt_known_city_match(string $text, string $knownCity): string
{
    $fold = flow_kontakt_fold_text(trim($text, " \t."));
    $knownFold = flow_kontakt_fold_text($knownCity);
    if ($fold === '' || $knownFold === '' || $fold !== $knownFold) {
        return '';
    }
    $canon = flow_kontakt_place_canon($knownCity);
    return $canon !== '' ? $canon : trim($knownCity);
}
