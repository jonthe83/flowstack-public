<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/NotesTeamRepository.php';
require_once __DIR__ . '/NotesLinks.php';

/**
 * Interna anteckningar som delade teamnotiser. Bara kunder (flow_copy_core(), tenant ≥ 2); Flow går aldrig in här.
 * Extra fält i anteckningens payload, alla valfria så att äldre anteckningar är oförändrade tills någon ändrar dem:
 * version (saknas = 0), created_by och updated_by {id, name}, pinned, tags, deleted_at (papperskorgen), removed_photos,
 * booking {id, series, occ}, contact_name samt text_by och text_at (vem som senast skrev texten och när; saknas = updated_by och updated_at) och history_at (senaste raden i historiken, saknas = created_at). version räknas upp när titel, text eller tid ändras, inte av fäst, etiketter, avsnitt eller bilder.
 * private (bara författaren, created_by, ser den; regeln sitter i flow_notes_team_visible), thread och deal {id, name} och mentions [person-id], se NotesLinks.php.
 * Texten är ren text, aldrig HTML: en punkt per rad. Raden kan börja med FLOW_NOTES_MARK och ☐, ☑ eller # (kryssruta, avbockad, rubrik), och
 * FLOW_NOTES_BOLD slår på och av fetstil. Tecknen är osynliga och går inte att skriva, så gamla anteckningar kan aldrig tolkas om.
 * Inget raderas och inget skickas.
 */
const FLOW_NOTES_MARK = "\u{2063}";
const FLOW_NOTES_BOLD = "\u{2064}";
const FLOW_NOTES_TEAM_KEYS = ['version', 'created_by', 'updated_by', 'text_by', 'text_at', 'history_at', 'pinned', 'tags', 'deleted_at', 'removed_photos', 'booking', 'contact_name', 'private', 'thread', 'deal', 'mentions'];
const FLOW_NOTES_SECTION_DEFAULT = 'faltnoteringar';
const FLOW_NOTES_SECTIONS_MAX = 50;
const FLOW_NOTES_TAGS_MAX = 10;
const FLOW_NOTES_HISTORY_SHOWN = 20;
/** Sidan sparar medan man skriver: samma person ger högst en version i historiken per så här många sekunder. */
const FLOW_NOTES_HISTORY_GAP = 600;

const FLOW_NOTES_TRASHED = 'Anteckningen ligger i papperskorgen. Återställ den först.';

/** Någon annan har sparat eller slängt anteckningen sedan sidan läste den. $row är den sparade versionen. */
final class FlowNotesConflictException extends InvalidArgumentException
{
    /** @param array<string,mixed> $row */
    public function __construct(public readonly array $row)
    {
        $who = (string) ($row['updated_by_name'] ?? '');
        parent::__construct(!empty($row['deleted_at']) ? FLOW_NOTES_TRASHED : ($who !== '' ? $who : 'Någon') . ' ändrade anteckningen. Ladda om sidan för att se ändringen.');
    }
}

/** @return array{id:string,name:string} */
function flow_notes_team_me(): array
{
    $p = function_exists('flow_who_me_person') ? flow_who_me_person() : null;

    return ['id' => trim((string) ($p['id'] ?? '')), 'name' => trim((string) ($p['name'] ?? ''))];
}

/** En privat anteckning syns bara för den som skrev den, inte ens för admin. Utan känd inloggning syns ingen privat anteckning. @param array<string,mixed> $row */
function flow_notes_team_visible(array $row): bool
{
    if (empty($row['private'])) {
        return true;
    }
    $me = flow_notes_team_me()['id'];

    return $me !== '' && $me === (string) ($row['created_by']['id'] ?? '');
}

/** Texten som sparas: ingen styrkod, och märket bara först på en rad före ett tillåtet tecken. HTML är vanlig text och ritas aldrig som HTML. */
function flow_notes_team_clean(string $body): string
{
    $body = mb_scrub(str_replace("\r\n", "\n", $body), 'UTF-8');

    return (string) preg_replace(['/[\x00-\x08\x0B-\x1F\x7F]/u', '/(?<!^)\x{2063}|^\x{2063}(?![☐☑#])/mu'], '', $body);
}

/** Texten utan formatering, för listor och sök utanför sidan. */
function flow_notes_team_plain(string $body): string
{
    return str_replace([FLOW_NOTES_MARK . '☐', FLOW_NOTES_MARK . '☑', FLOW_NOTES_MARK . '#', FLOW_NOTES_BOLD], ['☐ ', '☑ ', '', ''], $body);
}

function flow_notes_team_pdo(): PDO
{
    $pdo = flow_notes_store_pdo();

    return $pdo instanceof PDO ? $pdo : throw new RuntimeException('Kunde inte spara anteckningen.');
}

/** Teamets avsnitt, även arkiverade. «Fältnoteringar» finns alltid och är ett vanligt avsnitt. @return list<array{id:string,name:string,archived:bool}> */
function flow_notes_team_sections(): array
{
    try {
        $rows = flow_notes_team_repo(flow_notes_team_pdo())->sections(FLOW_NOTES_SECTION_DEFAULT);
    } catch (PDOException $e) { // tabellen saknas under en pågående deploy: anteckningarna ska ändå synas
        error_log('notes_sections: ' . substr($e->getMessage(), 0, 200));
        $rows = [];
    }
    $out = array_map(static fn (array $r): array => ['id' => (string) $r['id'], 'name' => (string) $r['name'], 'archived' => (string) $r['archived_at'] !== ''], $rows);
    if (!in_array(FLOW_NOTES_SECTION_DEFAULT, array_column($out, 'id'), true)) {
        array_unshift($out, ['id' => FLOW_NOTES_SECTION_DEFAULT, 'name' => 'Fältnoteringar', 'archived' => false]);
    }

    return $out;
}

/** Ett avsnitt som går att lägga en anteckning i. Okänt eller arkiverat kastar; tomt ger första avsnittet. */
function flow_notes_team_section_ok(string $id): string
{
    $open = array_column(array_filter(flow_notes_team_sections(), static fn (array $s): bool => !$s['archived']), 'id');
    if ($id === '') {
        return $open[0] ?? FLOW_NOTES_SECTION_DEFAULT;
    }
    if (!in_array($id, $open, true)) {
        throw new InvalidArgumentException('Avsnittet finns inte.');
    }

    return $id;
}

/** Skapar ($id tomt) eller byter namn på ett avsnitt. @return array{id:string,name:string,archived:bool} */
function flow_notes_team_section_save(string $id, string $name): array
{
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));
    if ($name === '' || mb_strlen($name) > 60) {
        throw new InvalidArgumentException($name === '' ? 'Skriv ett namn på avsnittet.' : 'Namnet är för långt.');
    }
    $sections = array_column(flow_notes_team_sections(), null, 'id');
    if ($id !== '' && !isset($sections[$id])) {
        throw new InvalidArgumentException('Avsnittet finns inte.');
    }
    if ($id === '' && count($sections) >= FLOW_NOTES_SECTIONS_MAX) {
        throw new InvalidArgumentException('Högst ' . FLOW_NOTES_SECTIONS_MAX . ' avsnitt.');
    }
    foreach ($sections as $s) {
        if ($s['id'] !== $id && mb_strtolower($s['name']) === mb_strtolower($name)) {
            throw new InvalidArgumentException($s['archived'] ? 'Det finns ett arkiverat avsnitt med samma namn.' : 'Det finns redan ett avsnitt med det namnet.');
        }
    }
    $row = ['id' => $id !== '' ? $id : bin2hex(random_bytes(8)), 'name' => $name, 'archived' => $sections[$id]['archived'] ?? false];
    flow_notes_team_repo(flow_notes_team_pdo())->saveSection($row['id'], $name, $row['archived'] ? flow_now() : null, flow_now());

    return $row;
}

/** Arkiverar eller tar tillbaka ett avsnitt. Anteckningarna ligger kvar och syns under Alla. Ett avsnitt är alltid öppet, så att nya anteckningar har någonstans att hamna. @return array{id:string,name:string,archived:bool} */
function flow_notes_team_section_archive(string $id, bool $archive): array
{
    $sections = array_column(flow_notes_team_sections(), null, 'id');
    $row = $sections[$id] ?? throw new InvalidArgumentException('Avsnittet finns inte.');
    unset($sections[$id]);
    if ($archive && !in_array(false, array_column($sections, 'archived'), true)) {
        throw new InvalidArgumentException('Minst ett avsnitt måste vara öppet.');
    }
    flow_notes_team_repo(flow_notes_team_pdo())->saveSection($id, $row['name'], $archive ? flow_now() : null, flow_now());

    return ['archived' => $archive] + $row;
}

/** Etiketter ur ett kommaseparerat fält: utan #, dubbletter och tomma. @return list<string> */
function flow_notes_team_tags(string $raw): array
{
    $out = [];
    foreach (explode(',', $raw) as $tag) {
        $tag = mb_substr(trim((string) preg_replace('/\s+/u', ' ', ltrim(trim($tag), '#'))), 0, 30);
        if ($tag !== '') {
            $out[mb_strtolower($tag)] ??= $tag;
        }
    }
    if (count($out) > FLOW_NOTES_TAGS_MAX) {
        throw new InvalidArgumentException('Högst ' . FLOW_NOTES_TAGS_MAX . ' etiketter per anteckning.');
    }

    return array_values($out);
}

/** Fälten som en ny anteckning får utöver de vanliga. Med booking_id fylls titel, tid och kund från bokningen. @return array<string,mixed> */
function flow_notes_team_new(array $input): array
{
    if (mb_strlen((string) ($input['body'] ?? '')) > 50000) {
        throw new InvalidArgumentException('Anteckningen är för lång.');
    }
    $me = flow_notes_team_me();
    $out = ['section' => flow_notes_team_section_ok(trim((string) ($input['section'] ?? ''))), 'version' => 1, 'created_by' => $me, 'updated_by' => $me];
    if ((string) ($input['private'] ?? '') === '1') {
        $out += flow_notes_team_private($out, true);
    }
    $contactId = trim((string) ($input['contact_id'] ?? ''));
    if ($contactId !== '') { // «Ny anteckning» på kontaktkortet
        return $out + flow_notes_link_fields('contact', $contactId);
    }
    $id = (int) ($input['booking_id'] ?? 0);
    $series = (int) ($input['series_id'] ?? 0);
    if ($id <= 0 && $series <= 0) {
        return $out;
    }
    flow_bootstrap_load_files(flow_bootstrap_reminders_files()); // notes.create laddar annars varken bokningar eller kontakter
    require_once dirname(__DIR__) . '/calendar/smart.php';
    $occ = $series > 0 ? (string) ($input['occ'] ?? '') : '';
    $row = flow_calendar_prep_row(flow_store(), $id, $series, $occ) ?? throw new InvalidArgumentException('Bokningen finns inte.');
    $contact = $row['contact_id'] !== '' ? flow_kontakt_get($row['contact_id']) : null;
    $name = $contact !== null ? trim((string) (flow_contacts_sole_view_from_contact($contact)['name'] ?? '')) : '';
    $who = trim((string) ($row['customer_name'] ?? '')) ?: $name;
    $allDay = flow_booking_is_all_day((string) $row['starts_at'], (string) $row['ends_at']);

    return $out + [
        'title' => $who !== '' ? 'Möte med ' . $who : 'Mötesanteckning',
        'event_at' => (string) $row['starts_at'],
        'event_end' => $allDay ? null : (string) $row['ends_at'],
        'booking' => $series > 0 ? ['id' => 0, 'series' => $series, 'occ' => $occ] : ['id' => $id, 'series' => 0, 'occ' => ''],
    ] + ($contact !== null ? ['contact_id' => $row['contact_id'], 'contact_name' => $name ?: $who] : []);
}

/** Anteckningen som redan hör till bokningen (inte i papperskorgen), så att knappen aldrig ger två. @param list<mixed> $notes @param array<string,mixed> $booking */
function flow_notes_team_for_booking(array $notes, array $booking): ?array
{
    foreach ($notes as $row) {
        if (is_array($row) && ($row['booking'] ?? null) == $booking && empty($row['deleted_at']) && flow_notes_team_visible($row)) {
            return $row;
        }
    }

    return null;
}

/** Stämplar vem som ändrade och behåller vem som skrev texten (en bild ändrar inte det). En anteckning i papperskorgen går inte att ändra. */
function flow_notes_team_touch(array $cur): array
{
    if (!flow_notes_team_visible($cur)) {
        throw new InvalidArgumentException('Anteckningen saknas.');
    }
    if (!empty($cur['deleted_at'])) {
        throw new InvalidArgumentException(FLOW_NOTES_TRASHED);
    }

    return ['updated_by' => flow_notes_team_me(), 'updated_at' => flow_now()] + $cur + ['text_by' => $cur['updated_by'] ?? ['id' => '', 'name' => ''], 'text_at' => $cur['updated_at']];
}

/** Ändrar en anteckning med $fn(rad, pdo) i en låst transaktion. */
function flow_notes_team_change(int $id, callable $fn): array
{
    flow_notes_team_repo(flow_notes_team_pdo()); // tabellerna före transaktionen (DDL stänger den annars i MySQL)

    return flow_notes_mutate(static function (array &$data, PDO $pdo) use ($id, $fn): array {
        foreach ($data['notes'] as $i => $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) === $id && $id > 0 && flow_notes_team_visible($row)) {
                $data['notes'][$i] = $fn(flow_notes_normalize($row), $pdo);

                return flow_notes_public($data['notes'][$i]);
            }
        }
        throw new InvalidArgumentException('Anteckningen saknas.');
    });
}

/**
 * Sparar titel, text och tid. version i $input är den som sidan läste: är den gammal kastas FlowNotesConflictException och inget skrivs.
 * «Spara ändå» skickar den nya versionen och keep=1, så att den andras text alltid hamnar i historiken.
 */
function flow_notes_team_update(int $id, array $input): array
{
    return flow_notes_team_change($id, static function (array $cur, PDO $pdo) use ($input): array {
        if (!empty($cur['deleted_at'])) { // raden följer med, så att sidan kan visa att den är slängd
            throw new FlowNotesConflictException(flow_notes_public($cur));
        }
        $new = flow_notes_team_touch($cur);
        if (array_key_exists('title', $input)) {
            $new['title'] = mb_substr(trim((string) $input['title']), 0, 200);
        }
        if (array_key_exists('body', $input)) {
            $new['body'] = flow_notes_team_clean((string) $input['body']);
            if (mb_strlen($new['body']) > 50000) {
                throw new InvalidArgumentException('Anteckningen är för lång.');
            }
        }
        if (array_key_exists('event_at', $input)) {
            $new['event_at'] = flow_notes_parse_local($input['event_at']) ?? $cur['event_at'];
        }
        if (array_key_exists('event_end', $input)) {
            $new['event_end'] = flow_notes_parse_local($input['event_end']);
        }
        if (flow_notes_team_same($cur, $new)) {
            return $cur;
        }
        if ((int) ($input['version'] ?? 0) !== (int) ($cur['version'] ?? 0)) {
            throw new FlowNotesConflictException(flow_notes_public(['updated_by' => $new['text_by'], 'updated_at' => $new['text_at']] + $cur));
        }

        return flow_notes_team_next($pdo, $cur, $new, !empty($input['keep']));
    });
}

function flow_notes_team_same(array $a, array $b): bool
{
    return $a['title'] === $b['title'] && $a['body'] === $b['body'] && $a['event_at'] === $b['event_at'] && $a['event_end'] === $b['event_end'];
}

/** Nästa version. $new kommer från flow_notes_team_touch() och bär den gamla textens text_by och text_at. Den gamla läggs i historiken när någon annan skrev den, när det gått en stund sedan förra raden i historiken eller när $keep är satt. */
function flow_notes_team_next(PDO $pdo, array $cur, array $new, bool $keep): array
{
    if ($keep || $new['text_by']['id'] !== $new['updated_by']['id'] || strtotime($new['updated_at']) - (int) strtotime($cur['history_at'] ?? $cur['created_at']) >= FLOW_NOTES_HISTORY_GAP) {
        flow_notes_team_repo($pdo)->addHistory(['text_by' => $new['text_by'], 'text_at' => $new['text_at']] + $cur);
        $new['history_at'] = $new['updated_at'];
    }
    $new['text_by'] = $new['updated_by'];
    $new['text_at'] = $new['updated_at'];
    $new['version'] = (int) ($cur['version'] ?? 0) + 1;

    return $new;
}

/** Fälten när en anteckning blir privat eller delad. Bara författaren får byta, och en privat anteckning nämner ingen. @param array<string,mixed> $cur @return array<string,mixed> */
function flow_notes_team_private(array $cur, bool $on): array
{
    $me = flow_notes_team_me()['id'];
    if ($me === '' || $me !== (string) ($cur['created_by']['id'] ?? '')) {
        throw new InvalidArgumentException('Bara den som skrev anteckningen kan göra den privat.');
    }

    return $on ? ['private' => true, 'mentions' => []] : ['private' => false];
}

/** Fäst, etiketter (tag_add, tag_remove), avsnitt och privat. Bara det som skickas ändras, och ingen annans pågående text störs. */
function flow_notes_team_meta(int $id, array $input): array
{
    $set = [];
    if (array_key_exists('pinned', $input)) {
        $set['pinned'] = (string) $input['pinned'] === '1';
    }
    if (array_key_exists('section', $input)) {
        $set['section'] = flow_notes_team_section_ok(trim((string) $input['section']));
    }

    return flow_notes_team_change($id, static function (array $cur) use ($set, $input): array {
        flow_notes_team_touch($cur); // stoppar en anteckning i papperskorgen
        // Listan räknas på den låsta raden, annars försvinner en etikett som en kollega nyss lade till.
        if (array_key_exists('tag_add', $input)) {
            $set['tags'] = flow_notes_team_tags(implode(',', [...$cur['tags'] ?? [], (string) $input['tag_add']]));
        }
        if (array_key_exists('tag_remove', $input)) {
            $gone = mb_strtolower((string) $input['tag_remove']);
            $set['tags'] = array_values(array_filter($set['tags'] ?? $cur['tags'] ?? [], static fn (string $t): bool => mb_strtolower($t) !== $gone));
        }

        if (array_key_exists('private', $input)) {
            $set += flow_notes_team_private($cur, (string) $input['private'] === '1');
        }

        return $set + $cur;
    });
}

/** Till papperskorgen ($trash) eller tillbaka. Text, bilder och historik är orörda. */
function flow_notes_team_trash(int $id, bool $trash): array
{
    return flow_notes_team_change($id, static fn (array $cur): array => ['deleted_at' => $trash ? (($cur['deleted_at'] ?? '') ?: flow_now()) : ''] + $cur);
}

/** De senaste versionerna för visning, nyast först. @return list<array<string,mixed>> */
function flow_notes_team_history(int $id): array
{
    if (flow_notes_get($id) === null) { // saknas eller någon annans privata
        return [];
    }
    return array_map(static fn (array $r): array => [
        'version' => (int) $r['version'],
        'title' => (string) $r['title'],
        'body' => (string) $r['body'],
        'by' => (string) $r['saved_by'],
        'at' => (string) $r['saved_at'] !== '' ? flow_notes_sv_date((string) $r['saved_at']) . ', ' . flow_notes_sv_time((string) $r['saved_at']) : '',
    ], flow_notes_team_repo(flow_notes_team_pdo())->history($id, FLOW_NOTES_HISTORY_SHOWN));
}

/** Återställer en tidigare version som en ny version. Den nuvarande läggs alltid i historiken först. */
function flow_notes_team_version_restore(int $id, int $version): array
{
    return flow_notes_team_change($id, static function (array $cur, PDO $pdo) use ($id, $version): array {
        $old = flow_notes_team_repo($pdo)->historyVersion($id, $version) ?? throw new InvalidArgumentException('Versionen finns inte.');
        $new = [
            'title' => (string) $old['title'],
            'body' => (string) $old['body'],
            'event_at' => flow_notes_parse_local($old['event_at']) ?? $cur['event_at'],
            'event_end' => flow_notes_parse_local($old['event_end']),
        ] + flow_notes_team_touch($cur);

        return flow_notes_team_same($cur, $new) ? $cur : flow_notes_team_next($pdo, $cur, $new, true);
    });
}

/** Fälten som sidan får utöver de vanliga. @param array<string,mixed> $norm @return array<string,mixed> */
function flow_notes_team_public(array $norm): array
{
    $by = (string) ($norm['updated_by']['name'] ?? '');
    $b = $norm['booking'] ?? null;
    $contact = (string) ($norm['contact_id'] ?? '');
    $me = flow_notes_team_me()['id'];
    $at = flow_notes_sv_date($norm['updated_at']) . ', ' . flow_notes_sv_time($norm['updated_at']);

    return [
        'version' => (int) ($norm['version'] ?? 0),
        'pinned' => !empty($norm['pinned']),
        'tags' => $norm['tags'] ?? [],
        'private' => !empty($norm['private']),
        'mine' => $me !== '' && $me === (string) ($norm['created_by']['id'] ?? ''),
        'mentions_me' => $me !== '' && in_array($me, $norm['mentions'] ?? [], true),
        'deleted_at' => (string) ($norm['deleted_at'] ?? ''),
        'created_by_name' => (string) ($norm['created_by']['name'] ?? ''),
        'created_label' => flow_notes_sv_date($norm['created_at']),
        'updated_by_name' => $by,
        'updated_time' => flow_notes_sv_time($norm['updated_at']),
        'updated_label' => ($by !== '' ? 'Ändrad av ' . $by . ' ' : 'Senast ändrad ') . $at,
        'booking_href' => !is_array($b) ? '' : flow_url('index.php?' . http_build_query(['p' => 'bookings'] + ((int) $b['series'] > 0 ? ['series_id' => (int) $b['series'], 'occ' => $b['occ'], 'monday' => $b['occ']] : ['open' => (int) $b['id']]))),
        'contact_name' => (string) ($norm['contact_name'] ?? '') ?: ($contact !== '' ? 'Kontakt' : ''),
        'contact_href' => $contact !== '' ? flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $contact])) : '',
        'thread_name' => (string) ($norm['thread']['name'] ?? ''),
        'thread_href' => isset($norm['thread']) ? flow_url('index.php?' . http_build_query(['p' => 'inkorg', 'id' => $norm['thread']['id']])) : '',
        'deal_name' => (string) ($norm['deal']['name'] ?? ''),
        'deal_href' => isset($norm['deal']) ? flow_url('index.php?' . http_build_query(['p' => 'affarer', 'f' => 'all', 'open' => $norm['deal']['id']])) : '',
    ];
}
