<?php

declare(strict_types=1);

/**
 * Ren vikning för söktabellen search_doc. Ingen databas, inga globaler.
 * Återanvänder flow_norm_fold (å/ä → a, ö → o, é → e, gemener, ett blanksteg).
 */
require_once dirname(__DIR__) . '/normalize.php';

/** Vikt text, tom sträng för tomt. */
function flow_search_fold(string $value): string
{
    return flow_norm_fold($value);
}

/** Fastighetsbeteckning utan blanksteg ('vibblaby 1:23' och 'vibblaby 1 : 23' → 'vibblaby1:23'). Bara när texten har ett kolon. */
function flow_search_compact_property(string $folded): string
{
    if (!str_contains($folded, ':')) {
        return '';
    }

    return (string) preg_replace('/\s+/u', '', $folded);
}

/**
 * Telefon som rena siffror i flera former: 46701234567, 0701234567, 701234567. Färre än 7 siffror ger inget (ingen telefon).
 *
 * @return list<string>
 */
function flow_search_phone_forms(string $raw): array
{
    $d = (string) preg_replace('/\D+/', '', $raw);
    if (str_starts_with($d, '00')) {
        $d = substr($d, 2);
    }
    if (str_starts_with($d, '46')) {
        $d = ltrim(substr($d, 2), '0');
    } else {
        $d = ltrim($d, '0');
    }
    if (strlen($d) < 7 || strlen($d) > 12) {
        return [];
    }

    return ['46' . $d, '0' . $d, $d];
}

/**
 * Bygger de två söktexterna.
 * $parts: names, emails, phones, properties, addresses (listor av text), note (fritext, första 500 tecknen), extra (listor).
 *
 * @param array<string, mixed> $parts
 * @return array{folded_text:string, phone_digits:string}
 */
function flow_search_build(array $parts): array
{
    $words = [];
    $phones = [];
    foreach (['names', 'emails', 'addresses', 'extra', 'properties', 'phones'] as $key) {
        foreach ((array) ($parts[$key] ?? []) as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $fold = flow_search_fold($value);
            if ($key === 'phones') {
                foreach (flow_search_phone_forms($value) as $form) {
                    $phones[$form] = true;
                }
            }
            if ($key === 'properties' && ($compact = flow_search_compact_property($fold)) !== '') {
                $words[$compact] = true;
            }
            if ($key !== 'phones') {
                $words[$fold] = true;
            }
        }
    }
    $note = trim((string) ($parts['note'] ?? ''));
    if ($note !== '') {
        $words[flow_search_fold(mb_substr($note, 0, 500))] = true;
    }
    $text = mb_substr(implode(' ', array_keys($words)), 0, 1000);
    $digits = mb_substr(implode(' ', array_keys($phones)), 0, 255);

    return ['folded_text' => $text, 'phone_digits' => $digits];
}

/** LIKE-mönster med '!' som escape (ESCAPE '!'), omgivet av %. Samma mönster som SokRepository. */
function flow_search_doc_like(string $q): string
{
    return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
}
