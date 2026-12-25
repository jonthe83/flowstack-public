<?php

declare(strict_types=1);

/**
 * Normalisering av personnamn, gatuadress och adresstolkning.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * «Efternamn, Förnamn» blir «Förnamn Efternamn». Efter vändningen skalas inget mer av.
 * Hela platslistan används bara efter « / » eller efter ett andra komma.
 * Ett avslutande ord utan skiljetecken lämnar namnet bara om det är Hbg/Sthlm/Gbg/Mlm
 * eller exakt samma ort som redan står i adressen. En kommun i listan räcker inte,
 * och resultatet får inte bli ett ensamt förnamn (förkortningarna är undantaget).
 * Ett dubbelt förnamn lämnar hela namnet: «Anna Maria Lund» när postorten är Lund
 * behåller Lund som efternamn. «Anna Berg Sala» skalas fortfarande, för Berg är en ort.
 * Körs innan skräp- och namnfilter.
 *
 * @return array{name:string,city:string}
 */
function flow_kontakt_normalize_person_name(string $name, string $knownCity = ''): array
{
    $name = trim($name);
    $name = preg_replace('/^[\s"\'`«»“”‘’]+|[\s"\'`«»“”‘’]+$/u', '', $name) ?? $name;
    $name = trim($name);
    $original = $name;
    $listedPlace = static function (string $text) use ($knownCity): string {
        $canon = flow_kontakt_place_canon($text);
        return $canon !== '' ? $canon : flow_kontakt_known_city_match($text, $knownCity);
    };
    $words = static fn (string $text): int => count(flow_kontakt_name_tokens($text));
    if (preg_match('/^(.+?)\s+\/\s+(.+)$/u', $name, $m) === 1) {
        $left = trim((string) $m[1], " \t\"'`«»“”‘’");
        $right = trim((string) $m[2], " \t\"'`«»“”‘’");
        $place = $listedPlace($right);
        if ($left !== '' && $place !== '' && $words($left) >= 2) {
            return ['name' => $left, 'city' => $place];
        }
        return ['name' => $original, 'city' => ''];
    }
    $parts = preg_split('/\s*,\s*/u', $name) ?: [];
    $parts = array_values(array_filter(array_map(static function (string $part): string {
        return trim($part, " \t\"'`«»“”‘’");
    }, $parts), static fn (string $part): bool => $part !== ''));
    if (count($parts) >= 3) {
        $place = $listedPlace(implode(', ', array_slice($parts, 2)));
        $left = $parts[0];
        $right = $parts[1];
        $flipped = ($left !== '' && $right !== '' && preg_match('/\d/u', $left . $right) !== 1)
            ? trim($right . ' ' . $left)
            : '';
        if ($place !== '' && $flipped !== '' && $words($flipped) >= 2) {
            return ['name' => $flipped, 'city' => $place];
        }
        return ['name' => $original, 'city' => ''];
    }
    if (count($parts) === 2) {
        $abbrev = flow_kontakt_place_abbrev($parts[1]);
        if ($abbrev !== '' && $parts[0] !== '') {
            return ['name' => $parts[0], 'city' => $abbrev];
        }
        $left = $parts[0];
        $right = $parts[1];
        if ($left !== '' && $right !== '' && preg_match('/\d/u', $left . $right) !== 1) {
            return ['name' => trim($right . ' ' . $left), 'city' => ''];
        }
        return ['name' => $original, 'city' => ''];
    }
    if (preg_match('/^(.*\S)\s+(\S+)\.?$/u', $name, $m) === 1) {
        $bare = trim((string) $m[1]);
        $token = (string) $m[2];
        $abbrev = flow_kontakt_place_abbrev($token);
        if ($abbrev !== '' && $bare !== '') {
            return ['name' => $bare, 'city' => $abbrev];
        }
        $known = flow_kontakt_known_city_match($token, $knownCity);
        if ($known !== '' && $bare !== '' && $words($bare) >= 2) {
            if (flow_kontakt_double_first_name($bare)) {
                return ['name' => trim($name), 'city' => ''];
            }
            return ['name' => $bare, 'city' => $known];
        }
    }
    return ['name' => trim($name), 'city' => ''];
}

function flow_kontakt_strip_country(string $raw): string
{
    $raw = trim($raw);
    $prev = null;
    while ($raw !== '' && $raw !== $prev) {
        $prev = $raw;
        $raw = preg_replace('/\s*,?\s*(?:sverige|sweden|suede|suède)\s*$/iu', '', $raw) ?? $raw;
        $raw = preg_replace('/\s*,\s*se\s*$/iu', '', $raw) ?? $raw;
        $raw = trim($raw, " ,");
    }
    return $raw;
}

/**
 * Lägenhet eller våning efter husnumret. Tom sträng om svansen inte är en enhet.
 * «lgh 1101», «lägenhet 1101», «3 tr» och «vån 2» blir kvar i nyckeln.
 */
function flow_kontakt_street_unit(string $tail): string
{
    $tail = trim($tail);
    if ($tail === '') {
        return '';
    }
    $kind = '';
    $num = '';
    if (preg_match('/^(\d+)\s*(trappa|tr|vaning|van|lgh|lagenhet)(?![a-z])/u', $tail, $m) === 1) {
        $kind = (string) $m[2];
        $num = (string) $m[1];
    } elseif (preg_match('/^(lgh|lagenhet|trappa|tr|nb|bv|vaning|van)(?![a-z])\s*(\d+\s*[a-z]?)?/u', $tail, $m) === 1) {
        $kind = (string) $m[1];
        $num = (string) ($m[2] ?? '');
    } else {
        return '';
    }
    $kind = match ($kind) {
        'lagenhet' => 'lgh',
        'trappa', 'tr' => 'tr',
        'vaning', 'van' => 'van',
        default => $kind,
    };
    $num = preg_replace('/\s+/u', '', $num) ?? '';
    return $num !== '' ? $kind . ' ' . $num : $kind;
}

/**
 * Gata + nummer + lägenhet eller våning.
 * Mellanslag och bindestreck inne i gatunamnet ignoreras
 * («Testköping huvuds väg 23» = «Testköpinghuvudsväg 23»).
 * «12a» och «12 a» är samma nyckel. «12» och «12 a» är inte det.
 * «lgh 1101» och «lgh 1102» är inte samma nyckel. «tr» och «vån» stannar i nyckeln.
 * Utan nummer blir nyckeln tom (då gäller e-post eller telefon).
 */
function flow_kontakt_street_key(string $streetLine): string
{
    $text = flow_kontakt_fold_text($streetLine);
    $text = str_replace([',', ';'], ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (preg_match('/^(.+?)\s+(\d+)\s*([a-z])?(?:\s+(.+))?$/u', $text, $m) !== 1) {
        return '';
    }
    $name = preg_replace('/[^a-z0-9]+/u', '', (string) $m[1]) ?? '';
    if ($name === '') {
        return '';
    }
    $base = $name . ' ' . $m[2] . ($m[3] ?? '');
    $tail = trim((string) ($m[4] ?? ''));
    if ($tail === '') {
        return $base;
    }
    $unit = flow_kontakt_street_unit($tail);
    if ($unit === '') {
        return '';
    }
    return $base . ' ' . $unit;
}

/** Nyckel från gatutexten. Sparad nyckel används bara när texten saknar nummer. */
function flow_kontakt_effective_street_key(string $street, string $storedKey = ''): string
{
    $fromStreet = flow_kontakt_street_key($street);
    if ($fromStreet !== '') {
        return $fromStreet;
    }
    $storedKey = trim($storedKey);
    if ($storedKey === '') {
        return '';
    }
    $fromStored = flow_kontakt_street_key($storedKey);
    return $fromStored !== '' ? $fromStored : $storedKey;
}

/**
 * Samma gata och nummer räcker inte. Samma postnummer eller samma ort krävs.
 * Saknat postnummer på ena sidan och olika eller saknad ort är ingen träff.
 */
function flow_kontakt_place_confirmed(string $postalA, string $cityA, string $postalB, string $cityB): bool
{
    $postalA = flow_kontakt_postal($postalA);
    $postalB = flow_kontakt_postal($postalB);
    if ($postalA !== '' && $postalA === $postalB) {
        return true;
    }
    $town = static function (string $city): string {
        if (function_exists('flow_kontakt_city_key')) {
            return flow_kontakt_city_key($city);
        }
        return flow_kontakt_fold_text(flow_kontakt_city_name($city));
    };
    $townA = $town($cityA);
    $townB = $town($cityB);
    return $townA !== '' && $townA === $townB;
}

/** Samma adressnyckel även om en sparad nyckel fortfarande har mellanslag i gatunamnet. */
function flow_kontakt_street_keys_equal(string $a, string $b): bool
{
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    $left = flow_kontakt_street_key($a);
    $right = flow_kontakt_street_key($b);
    return $left !== '' && $left === $right;
}

/**
 * @return array{street:string,street_key:string,postal:string,city:string,postal_invalid:bool}
 */
/** «Ingen adress», «Saknar adress», «-» och liknande platshållare är en tom adress. */
function flow_kontakt_address_placeholder(string $raw): bool
{
    $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $raw) ?? $raw), 'UTF-8');
    $t = trim($t, " .,:;-–—");

    return $t === '' || preg_match('/^(ingen|saknar|utan|okänd|okand)( (gatu)?adress)?$|^(adress )?(saknas|okänd|okand)$|^n\/?a$/u', $t) === 1;
}

function flow_kontakt_parse_address(string $raw): array
{
    if (flow_kontakt_address_placeholder($raw)) {
        $raw = '';
    }
    $raw = trim(preg_replace('/\s+/u', ' ', str_replace(["\r", "\n"], ' ', $raw)) ?? $raw);
    $raw = flow_kontakt_strip_country($raw);
    $name = '';
    if (function_exists('flow_name_address_split_trailing_name')) {
        $split = flow_name_address_split_trailing_name($raw);
        if ($split['name'] !== '') {
            $name = $split['name'];
            $raw = $split['rest'];
        }
    }
    $street = $raw;
    $postal = '';
    $city = '';
    $invalid = false;
    $scan = flow_kontakt_postal_scan($raw);
    if ($scan['offset'] >= 0) {
        $street = trim(substr($raw, 0, $scan['offset']), " ,");
        $city = trim(substr($raw, $scan['offset'] + $scan['length']), " ,");
        if ($scan['invalid']) {
            $invalid = true;
        } else {
            $postal = $scan['postal'];
        }
    }
    if ($city === '' && str_contains($street, ',')) {
        $parts = array_values(array_filter(array_map('trim', explode(',', $street)), static fn(string $p): bool => $p !== ''));
        $last = $parts !== [] ? (string) $parts[count($parts) - 1] : '';
        if ($last !== '' && preg_match('/\d/u', $last) !== 1 && count($parts) > 1) {
            array_pop($parts);
            $city = $last;
            $street = implode(', ', $parts);
        }
    }
    return [
        'street' => $street,
        'street_key' => flow_kontakt_street_key($street),
        'postal' => $postal,
        'city' => flow_kontakt_city_name($city),
        'postal_invalid' => $invalid,
        'name' => $name,
    ];
}
