<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * «Senast i kontakt» och snabbvalen i kontaktlistan. Bara läsning, ingen SQL här: frågorna ligger i repositoryna
 * (ThreadRepository, ReminderRepository, bookings/repository, deals/repository, ContactNotes) och körs med tenant_id.
 *
 * Vad som räknas som kontakt (samma villkor som kortets moduler):
 *  - mejl: en tråd (inkorg_list.list_at), utan riktning in/ut
 *  - påminnelse: bara klarmarkerad (completed_at), papperskorgen räknas inte
 *  - bokning: starts_at som redan varit, inte raderad eller avbokad
 *  - affär: deals.updated_at (rörs av redigering, stegbyte, anteckning och borttagning; inte av länkning), bara när affärsmodulen finns
 *  - anteckning: contact_notes.created_at
 */

/** Typ → ordning vid lika tid (första vinner). */
const FLOW_KONTAKT_SENAST_TYPER = ['mejl', 'bokning', 'paminnelse', 'affar', 'anteckning'];

/** Högst så många kontakter får «senast» per anrop; resten får ingen text i stället för fler frågor. */
const FLOW_KONTAKT_SENAST_MAX_ID = 250;

function flow_kontakt_senast_load(): void
{
    if (!class_exists('ReminderRepository', false)) {
        require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
    }
    if (!function_exists('flow_inbox_threads')) {
        require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
    }
    if (!function_exists('flow_booking_repository')) {
        require_once dirname(__DIR__) . '/bookings/repository.php';
    }
    if (!function_exists('flow_deal_repo')) {
        require_once dirname(__DIR__) . '/deals/repository.php';
    }
    if (!function_exists('flow_kontakt_notes_last')) {
        require_once dirname(__DIR__) . '/contacts/ContactNotes.php';
    }
}

/** Finns affärsmodulen för den här användaren (samma regel som kortets Affärer-ruta). */
function flow_kontakter_affar_on(): bool
{
    return function_exists('flow_kontakt_module_labels') && isset(flow_kontakt_module_labels()['affarer']);
}

/** Tid som Y-m-d H:i:s, eller '' för tomt/ogiltigt (T-separator och tidszon i list_at klipps). */
function flow_kontakt_senast_norm(string $at): string
{
    $at = str_replace('T', ' ', substr(trim($at), 0, 19));

    return preg_match('/^(?!0000)\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) === 1 ? $at : '';
}

/**
 * Senaste kontakt per kontakt-id för en sida, i ett svep: högst en fråga per källa (fem) oavsett antal kontakter, aldrig en per rad.
 * Fel i en källa (saknad tabell) ger bara att källan inte räknas. Kontakter utan aktivitet saknas i svaret.
 *
 * @param list<string> $ids
 * @return array<string,array{at:string,typ:string}> kontakt-id => tid (Y-m-d H:i:s) och typ (mejl, bokning, paminnelse, affar, anteckning)
 */
function flow_kontakt_senast_map(PDO $pdo, array $ids, ?string $now = null): array
{
    $ids = array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string) $v), $ids), static fn (string $v): bool => $v !== '')));
    $ids = array_slice($ids, 0, FLOW_KONTAKT_SENAST_MAX_ID);
    if ($ids === []) {
        return [];
    }
    flow_kontakt_senast_load();
    $now ??= flow_now();
    $sources = [
        'mejl' => static fn (): array => flow_inbox_threads($pdo)->lastActivityForContacts($ids),
        'bokning' => static fn (): array => flow_booking_repository($pdo)->lastStartForContacts($ids, $now),
        'paminnelse' => static fn (): array => ReminderRepository::lastDoneForContacts($pdo, $ids),
        'affar' => static fn (): array => flow_kontakter_affar_on() ? flow_deal_repo($pdo)->lastUpdateForContacts($ids) : [],
        'anteckning' => static fn (): array => flow_kontakt_notes_last($pdo, $ids),
    ];
    $out = [];
    foreach ($sources as $typ => $load) {
        try {
            $rows = $load();
        } catch (Throwable) {
            continue;
        }
        foreach ($rows as $id => $at) {
            $at = flow_kontakt_senast_norm((string) $at);
            if ($at !== '' && $at > ($out[(string) $id]['at'] ?? '')) {
                $out[(string) $id] = ['at' => $at, 'typ' => $typ];
            }
        }
    }

    return $out;
}

/**
 * Svaret för ?intent=senast (listan hämtar «Senast i kontakt» efter sidladdningen när ett kort är öppet). $idsCsv: kontakt-id kommaseparerade,
 * högst 50, bara tillåtna tecken. Läsning, tenant-scopat; ger bara tid och typ, ingen text ur posterna.
 *
 * @return array<string,array{at:string,typ:string}>
 */
function flow_kontakt_senast_request(PDO $pdo, string $idsCsv): array
{
    $ids = [];
    foreach (explode(',', $idsCsv) as $id) {
        $id = trim($id);
        if (preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', $id) === 1) {
            $ids[$id] = $id;
        }
        if (count($ids) >= 50) {
            break;
        }
    }

    return flow_kontakt_senast_map($pdo, array_values($ids));
}

/** Snabbvalen som kan ha SQL-villkor, i visningsordning (Alla/Kunder/Leads är relationslänkar och ingår inte). @return list<string> */
function flow_kontakter_snabbval_keys(): array
{
    return flow_kontakter_affar_on() ? ['affar', 'tyst30'] : ['tyst30'];
}

/** Okänt eller otillgängligt snabbval ger ''. */
function flow_kontakter_snabbval_norm(string $sv): string
{
    $sv = trim($sv);

    return in_array($sv, flow_kontakter_snabbval_keys(), true) ? $sv : '';
}

/**
 * Första tidpunkt som räknas som «nyligen»: början av dagen 29 dagar före idag. Aktivitet från och med den tidpunkten
 * betyder att kontakten hörts av de senaste 30 dagarna; en kontakt vars senaste aktivitet är 30 dagar gammal eller äldre är «tyst».
 * Samma gräns som texten «för 30 dagar sedan» (rött från 30).
 */
function flow_kontakter_tyst30_from(?string $now = null): string
{
    $tz = new DateTimeZone(date_default_timezone_get());
    $day = (new DateTimeImmutable($now ?? flow_now(), $tz))->setTime(0, 0, 0)->modify('-29 days');

    return $day->format('Y-m-d H:i:s');
}

/**
 * WHERE-fragment mot contacts (okvalificerat id/created_at, som crm_list_where) för snabbvalet. Läggs till contactFilter.
 *  - tyst30: kontakter som INTE har kontakt de senaste 30 dagarna. Kontakter skapade de senaste 30 dagarna räknas inte
 *    (de har inte hunnit bli tysta), kontakter utan någon aktivitet som är äldre räknas. Varje underfråga har eget tenant_id och
 *    filtrerar bort NULL/tomt contact_id, annars gör en enda NULL att NOT IN aldrig matchar någon.
 *  - affar: kontakter med minst en öppen, ej raderad affär.
 * Okänt snabbval ger tomt fragment. Alla värden är bundna.
 *
 * @return array{sql:string,args:list<mixed>}
 */
function flow_kontakter_snabbval_where(PDO $pdo, string $sv, ?string $now = null): array
{
    $sv = flow_kontakter_snabbval_norm($sv);
    if ($sv === '') {
        return ['sql' => '', 'args' => []];
    }
    flow_kontakt_senast_load();
    if ($sv === 'affar') {
        $open = flow_deal_repo($pdo)->openContactsSql();

        // Saknad dealstabell: inga öppna affärer finns, alltså ingen träff.
        return $open['sql'] === '' ? ['sql' => ' AND 1 = 0', 'args' => []] : ['sql' => ' AND id IN (' . $open['sql'] . ')', 'args' => $open['args']];
    }
    $now ??= flow_now();
    $from = flow_kontakter_tyst30_from($now);
    $fragments = [
        flow_inbox_threads($pdo)->recentContactsSql($from),
        ReminderRepository::doneContactsSql($pdo, $from),
        flow_booking_repository($pdo)->pastContactsSql($from, $now),
        flow_kontakt_notes_recent_sql($pdo, $from),
    ];
    if (flow_kontakter_affar_on()) {
        $fragments[] = flow_deal_repo($pdo)->updatedContactsSql($from);
    }
    $sql = ' AND created_at < ?';
    $args = [$from];
    foreach ($fragments as $f) {
        if ($f['sql'] === '') {
            continue;
        }
        $sql .= ' AND id NOT IN (' . $f['sql'] . ')';
        $args = array_merge($args, $f['args']);
    }

    return ['sql' => $sql, 'args' => $args];
}

/** Typnamn på svenska (för «Senast i kontakt: … · mejl»). */
function flow_kontakt_senast_typ_label(string $typ): string
{
    return match ($typ) {
        'mejl' => 'mejl',
        'bokning' => 'bokning',
        'paminnelse' => 'påminnelse',
        'affar' => 'affär',
        'anteckning' => 'anteckning',
        default => '',
    };
}

/**
 * Visningstext för «Senast i kontakt» i listraden. Returnerar [text, red].
 * Text: «idag · mejl», «igår · affär», «för 12 dagar sedan · bokning», «för över ett år sedan · mejl», «Ingen kontakt än».
 * Rött (red=true): 30 dagar eller mer, eller «Ingen kontakt än».
 *
 * @param array{at:string,typ:string}|null $entry
 * @return array{text:string,red:bool}
 */
function flow_kontakt_senast_text(?array $entry, ?string $now = null): array
{
    if ($entry === null || ($entry['at'] ?? '') === '') {
        return ['text' => 'Ingen kontakt än', 'red' => true];
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    $today = (new DateTimeImmutable($now ?? flow_now(), $tz))->setTime(0, 0, 0);
    $at = (new DateTimeImmutable($entry['at'], $tz))->setTime(0, 0, 0);
    $days = (int) $today->diff($at)->days;
    if ($at > $today) {
        $days = 0;
    }
    $label = flow_kontakt_senast_typ_label($entry['typ']);
    $suffix = $label !== '' ? ' · ' . $label : '';
    if ($days === 0) {
        return ['text' => 'idag' . $suffix, 'red' => false];
    }
    if ($days === 1) {
        return ['text' => 'igår' . $suffix, 'red' => false];
    }
    $red = $days >= 30;
    if ($days > 365) {
        return ['text' => 'för över ett år sedan' . $suffix, 'red' => true];
    }

    return ['text' => 'för ' . $days . ' dagar sedan' . $suffix, 'red' => $red];
}
