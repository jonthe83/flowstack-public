<?php

declare(strict_types=1);

/**
 * Namnjämförelse och kanalkompatibilitet för grupper.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Samma person när efternamnet är lika och den enas förnamn är en delmängd av den andras.
 * «S N» och «K F S N», «J K» och «E J K».
 * Dubbelt efternamn: «D O» och «D O C» när förnamnen är lika och det kortare efternamnet
 * finns bland det längres efternamn.
 * Ett ensamt förnamn («U» mot «U H») avgörs inte här.
 * Versaler och diakriter spelar ingen roll.
 * Har båda personnummer avgör numret, inte namnet. Det sköts av anroparen.
 */
function flow_kontakt_names_same(string $a, string $b): bool
{
    $left = flow_kontakt_name_tokens($a);
    $right = flow_kontakt_name_tokens($b);
    if ($left === [] || $right === []) {
        return false;
    }
    if ($left === $right) {
        return true;
    }
    if (count($left) < 2 || count($right) < 2) {
        return false;
    }
    $leftCopy = $left;
    $rightCopy = $right;
    $leftSurname = array_pop($leftCopy);
    $rightSurname = array_pop($rightCopy);
    if ($leftSurname === $rightSurname && $leftCopy !== [] && $rightCopy !== []) {
        $short = count($leftCopy) <= count($rightCopy) ? $leftCopy : $rightCopy;
        $long = count($leftCopy) <= count($rightCopy) ? $rightCopy : $leftCopy;
        $counts = array_count_values($long);
        $subset = true;
        foreach ($short as $token) {
            if (($counts[$token] ?? 0) < 1) {
                $subset = false;
                break;
            }
            $counts[$token]--;
        }
        if ($subset) {
            return true;
        }
    }
    return flow_kontakt_double_surname_same($left, $right);
}

/** @param list<string> $left @param list<string> $right */
function flow_kontakt_double_surname_same(array $left, array $right): bool
{
    if (count($left) < 2 || count($right) < 2 || count($left) === count($right)) {
        return false;
    }
    $short = count($left) < count($right) ? $left : $right;
    $long = count($left) < count($right) ? $right : $left;
    $shortSurname = array_pop($short);
    if ($short === []) {
        return false;
    }
    if (array_slice($long, 0, count($short)) !== $short) {
        return false;
    }
    return in_array($shortSurname, array_slice($long, count($short)), true);
}

/** «U» och «U H». Bara förnamnet, och bara när anroparen redan vet att adress eller kanal är samma. */
function flow_kontakt_firstname_only_same(string $a, string $b): bool
{
    $left = flow_kontakt_name_tokens($a);
    $right = flow_kontakt_name_tokens($b);
    if (count($left) === 1 && count($right) >= 2) {
        return $left[0] === $right[0];
    }
    if (count($right) === 1 && count($left) >= 2) {
        return $right[0] === $left[0];
    }
    return false;
}

function flow_kontakt_group_place(string $key): string
{
    if (str_starts_with($key, 'email:') || str_starts_with($key, 'phone:')) {
        return 'channel';
    }
    if (str_starts_with($key, 'name:') || str_starts_with($key, 'loose:')) {
        return 'name';
    }
    return 'address';
}

function flow_kontakt_surname(string $name): string
{
    $tokens = flow_kontakt_name_tokens($name);
    if (count($tokens) < 2) {
        return '';
    }
    return $tokens[count($tokens) - 1];
}

/**
 * Samma person, eller samma efternamn. Olika efternamn på en kanal slås inte ihop.
 * Tomt namn är inte ett skäl att vägra; anroparen har redan samma kanal.
 */
function flow_kontakt_names_channel_compatible(string $a, string $b): bool
{
    $a = trim($a);
    $b = trim($b);
    if ($a === '' || $b === '') {
        return true;
    }
    if (flow_kontakt_names_same($a, $b) || flow_kontakt_firstname_only_same($a, $b)) {
        return true;
    }
    $left = flow_kontakt_surname($a);
    $right = flow_kontakt_surname($b);
    return $left !== '' && $left === $right;
}

/** @param array<string, mixed> $left @param array<string, mixed> $right */
function flow_kontakt_records_channel_compatible(array $left, array $right): bool
{
    $leftNames = flow_kontakt_record_names($left);
    $rightNames = flow_kontakt_record_names($right);
    if ($leftNames === [] || $rightNames === []) {
        return true;
    }
    foreach ($leftNames as $a) {
        foreach ($rightNames as $b) {
            if (!flow_kontakt_names_channel_compatible($a, $b)) {
                return false;
            }
        }
    }
    return true;
}
