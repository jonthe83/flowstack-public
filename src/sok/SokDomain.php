<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/SokRepository.php';
require_once dirname(__DIR__) . '/kontakt_modules.php';

/*
 * Globalt sök: ett sökfält i menyn som söker kundens kontakter, inkorgstrådar och bokningar.
 * Bara läsning. Vyn gäller kund utan egen meny (reglaget module_sok); Flow har den av och ser sin layout som förut.
 */

const SOK_MIN = 2;
const SOK_MAX = 64;
const SOK_LIMIT = 10;
/** Antal senaste rader som PHP söker i när SQL-LIKE inte räcker (å/ä/ö-vikning). shortcut: äldre rader hittas bara på e-post, uppgradera med folkad söktextkolumn när Jonathan säger ja till schema. */
const SOK_SCAN = 400;
/** Moduler som utom=<modul> kan utesluta i «övriga träffar». Allt annat ignoreras. */
const SOK_UTOM = ['inkorg', 'paminnelse', 'kalender', 'order', 'fullmakt', 'kontakter'];
/** Tecken som vikts till grundbokstav. Samma resultat som flow_norm_fold för svenska tecken. */
const SOK_FOLD = [
    'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c',
    'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
    'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u',
    'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
];

/** Söktexten: trimmad, enkla blanksteg, högst 64 tecken. Under 2 tecken ger tom sträng (ingen sökning). */
function sok_normalize(string $q): string
{
    $q = trim((string) preg_replace('/[\x00-\x1f\x7f\s]+/u', ' ', $q));
    $q = mb_substr($q, 0, SOK_MAX);

    return mb_strlen($q) < SOK_MIN ? '' : $q;
}

/**
 * Vikt text för jämförelse: gemener, utan å/ä/ö och accenter (å→a, ä→a, ö→o).
 * Vikningen görs i PHP, inte i SQL, eftersom LIKE i MySQL och SQLite inte viker å/ä/ö lika.
 */
function sok_fold(string $s): string
{
    return strtr(mb_strtolower(trim($s), 'UTF-8'), SOK_FOLD);
}

/** Alla strängvärden i en avkodad rad, slagna ihop. Nycklar hoppas över. */
function sok_flat_text(mixed $v): string
{
    if (is_string($v)) {
        return $v;
    }
    if (!is_array($v)) {
        return '';
    }
    $out = [];
    foreach ($v as $x) {
        $out[] = sok_flat_text($x);
    }

    return implode("\n", $out);
}

/** Modulnyckeln från utom=, eller tom sträng. Ogiltigt värde ignoreras. */
function sok_utom(string $raw): string
{
    return in_array($raw, SOK_UTOM, true) ? $raw : '';
}

/** Valt bolag, som Kontakter (?co= eller sessionen). Tomt = hela kunden (alla bolag, eller kunden utan bolag). */
function sok_office(): string
{
    if (function_exists('flow_kontakter_all_offices') && flow_kontakter_all_offices()) {
        return '';
    }

    return function_exists('flow_selected_company') ? (string) flow_selected_company() : '';
}

function sok_contact_href(string $id): string
{
    return flow_url('index.php?p=kontakter&id=' . rawurlencode($id));
}

function sok_inkorg_href(string $id): string
{
    return flow_url('index.php?p=inkorg&id=' . rawurlencode($id));
}

/**
 * Råa träffar för Sök-sidan och steg 3: kontakter (valt bolag), mejl och bokningar (hela kunden).
 * Bara läsning. Kontakter får modulräknare via sok_attach_counts().
 *
 * @return array{contacts:list<array<string,mixed>>,threads:list<array<string,mixed>>,bookings:list<array<string,mixed>>}
 */
function sok_collect(string $q, string $office = ''): array
{
    $q = sok_normalize($q);
    $empty = ['contacts' => [], 'threads' => [], 'bookings' => []];
    if ($q === '') {
        return $empty;
    }
    $repo = SokRepository::on(flow_store()->pdo());

    return [
        'contacts' => $repo->contactHits($q, SOK_LIMIT, $office),
        'threads' => $repo->threadHits($q, SOK_LIMIT),
        'bookings' => $repo->bookingHits($q, SOK_LIMIT),
    ];
}

/**
 * Lägger modulräknarna på kontakterna. Räknaren anropas en gång för alla, aldrig per kontakt.
 *
 * @param list<array<string,mixed>> $contacts
 * @return list<array<string,mixed>>
 */
function sok_attach_counts(PDO $pdo, array $contacts): array
{
    $counts = flow_kontakt_module_counts($pdo, array_column($contacts, 'id'));
    foreach ($contacts as $i => $c) {
        $contacts[$i]['moduler'] = $counts[(string) $c['id']] ?? [];
    }

    return $contacts;
}

/** En kontaktträff i steg 3-formen. */
function sok_contact_out(array $c): array
{
    $name = (string) ($c['name'] ?? '');

    return [
        'id' => (string) $c['id'],
        'titel' => $name !== '' ? $name : 'Utan namn',
        'rad2' => trim((string) ($c['email'] ?? '') . ' ' . (string) ($c['phone'] ?? '')),
        'href' => sok_contact_href((string) $c['id']),
        'moduler' => [],
        'tradar' => [],
    ];
}

/**
 * Steg 3 (intent=search): kontakter först, sedan övriga träffar.
 * Inkorgstråd utan contact_id med exakt kontaktmejl i valt bolag hamnar under den kontakten. Träffar med contact_id som redan syns som kontakt tas bort ur övriga.
 *
 * @return array{steg:int,kontakter:list<array<string,mixed>>,ovriga:list<array<string,mixed>>,finnsFler:bool}
 */
function sok_search_json(string $q, string $utom, string $office): array
{
    $pdo = flow_store()->pdo();
    $res = sok_collect($q, $office);
    $repo = SokRepository::on($pdo);
    $kontakter = [];
    $idx = [];
    foreach ($res['contacts'] as $c) {
        $idx[(string) $c['id']] = count($kontakter);
        $kontakter[] = sok_contact_out($c);
    }

    // Mejl utan contact_id: exakt e-post mot kontakt i valt bolag. Kontakten läggs till om det finns plats.
    $mails = [];
    foreach ($res['threads'] as $t) {
        if ($t['contact'] === '' && $t['email'] !== '') {
            $mails[] = mb_strtolower(trim($t['email']), 'UTF-8');
        }
    }
    $byMail = [];
    foreach ($mails === [] ? [] : $repo->contactsByEmail(array_values(array_unique($mails)), $office) as $m) {
        $mail = (string) $m['mail'];
        $cid = (string) $m['id'];
        if (!isset($idx[$cid])) {
            if (count($kontakter) >= SOK_LIMIT) {
                continue;
            }
            $idx[$cid] = count($kontakter);
            $kontakter[] = sok_contact_out($m);
        }
        $byMail[$mail] ??= $cid;
    }

    // Valt bolag: en tråd eller bokning som hör till en kontakt utanför bolaget visas inte (kontakters namn läcker inte).
    $ovriga = [];
    foreach ($res['threads'] as $t) {
        $cid = (string) $t['contact'];
        $mail = mb_strtolower(trim((string) $t['email']), 'UTF-8');
        $titel = $t['subject'] !== '' ? $t['subject'] : 'Utan ämne';
        if ($cid !== '' && (isset($idx[$cid]) || $office !== '')) {
            continue;
        }
        if ($cid === '' && isset($byMail[$mail], $idx[$byMail[$mail]])) {
            $kontakter[$idx[$byMail[$mail]]]['tradar'][] = ['id' => (string) $t['id'], 'titel' => $titel, 'href' => sok_inkorg_href((string) $t['id'])];
            continue;
        }
        $ovriga[] = ['modul' => 'inkorg', 'id' => (string) $t['id'], 'titel' => $titel, 'href' => sok_inkorg_href((string) $t['id']), 'marke' => $cid === '' ? 'Ingen kopplad kontakt' : null];
    }
    foreach ($res['bookings'] as $b) {
        $cid = (string) $b['contact'];
        if ($cid !== '' && (isset($idx[$cid]) || $office !== '')) {
            continue;
        }
        $titel = $b['customer'] !== '' ? $b['customer'] : 'Bokning';
        $ovriga[] = ['modul' => 'kalender', 'id' => (string) $b['id'], 'titel' => $titel, 'href' => flow_bookings_url(), 'marke' => $cid === '' ? 'Ingen kopplad kontakt' : null];
    }
    if ($utom !== '') {
        $ovriga = array_values(array_filter($ovriga, static fn (array $o): bool => $o['modul'] !== $utom));
    }
    $kontakter = sok_attach_counts($pdo, $kontakter);

    return [
        'steg' => 3,
        'kontakter' => $kontakter,
        'ovriga' => $ovriga,
        'finnsFler' => count($res['contacts']) >= SOK_LIMIT || count($res['threads']) >= SOK_LIMIT || count($res['bookings']) >= SOK_LIMIT,
    ];
}
