<?php

declare(strict_types=1);

/**
 * Utskick: segment ur Kontakter (relation, ort, inte fått utskick, öppnat eller klickat) och sparade segment.
 *
 * Bara kunder (tenant 2 och uppåt), Flow har sina gamla urval. Ett segment utan villkor eller med något som inte går att läsa
 * ger noll mottagare, aldrig alla. Inget här skickar: en kampanj startar bara med kryssruta och SKICKA (utskick.confirm).
 * SQL ligger i src/utskick/SegmentRepository.php, vyn i src/utskick_segment_ui.php.
 */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick/SegmentRepository.php';
require_once __DIR__ . '/utskick/kontaktnamn.php';
require_once __DIR__ . '/crm/CrmRelations.php';
require_once __DIR__ . '/kontakter.php'; // ortsnycklarna: p=utskick laddas lat utan Kontakter

const FLOW_UTSKICK_SEGMENT_DAYS = [7, 14, 30, 60, 90, 180, 365];
const FLOW_UTSKICK_SEGMENT_ENG = ['opened' => 'Öppnade', 'clicked' => 'Klickade i', 'not_opened' => 'Öppnade inte'];
const FLOW_UTSKICK_SEGMENT_MAX = 100;

function flow_utskick_segment_on(): bool
{
    return flow_tenant_param() > 1;
}

/**
 * Tvättar villkoren ur ett formulär eller en sparad rad. Samma villkor ger alltid samma resultat, så en oförändrad
 * kampanj behåller sin bekräftelse.
 *
 * @return array{rel:list<string>,orter:list<string>,ej_dagar:int,eng:string,eng_id:int}
 */
function flow_utskick_segment_norm(mixed $raw): array
{
    $raw = is_array($raw) ? $raw : [];
    $rel = array_values(array_intersect(array_keys(CRM_RELATIONS), array_filter((array) ($raw['rel'] ?? []), 'is_string')));
    $orter = $raw['orter'] ?? [];
    if (!is_array($orter)) {
        $orter = preg_split('/[,;\n]+/', (string) $orter) ?: [];
    }
    $seen = [];
    foreach ($orter as $ort) {
        $ort = is_string($ort) ? trim((string) preg_replace('/\s+/u', ' ', mb_scrub($ort, 'UTF-8'))) : '';
        $ort = trim(mb_substr($ort, 0, 60, 'UTF-8')); // kapas, kastas inte: ett tappat ortsvillkor ger ett bredare urval
        if ($ort !== '' && count($seen) < 30) {
            $seen[flow_utskick_segment_city_key($ort)] ??= $ort;
        }
    }
    if (count($seen) > 1) {
        unset($seen['']); // «Filial, Sverige» är Filial. Ensamt «Sverige» är kvar och träffar ingen.
    }
    $days = is_scalar($raw['ej_dagar'] ?? null) ? (int) $raw['ej_dagar'] : 0;
    $eng = is_string($raw['eng'] ?? null) && isset(FLOW_UTSKICK_SEGMENT_ENG[$raw['eng']]) ? $raw['eng'] : '';

    return [
        'rel' => $rel,
        'orter' => array_values($seen),
        'ej_dagar' => in_array($days, FLOW_UTSKICK_SEGMENT_DAYS, true) ? $days : 0,
        'eng' => $eng,
        'eng_id' => $eng !== '' && is_scalar($raw['eng_id'] ?? null) ? max(0, (int) $raw['eng_id']) : 0,
    ];
}

/** Ortens nyckel med å, ä och ö kvar: Habo och Håbo är olika kommuner. Kända orter får rätt stavning («branch» är Filial). */
function flow_utskick_segment_city_key(string $city): string
{
    return flow_kontakt_sort_key(str_replace(['-', '–', '—'], ' ', flow_kontakt_city_name($city)));
}

/** @param array<string,mixed> $seg */
function flow_utskick_segment_is_empty(array $seg): bool
{
    return $seg['rel'] === [] && $seg['orter'] === [] && $seg['ej_dagar'] === 0 && $seg['eng'] === '';
}

function flow_utskick_segment_since(int $days): string
{
    return flow_utskick_format_unix(flow_utskick_unix() - $days * 86400);
}

/**
 * Villkoren mot contacts. $ownCampaignId: kampanjen som urvalet gäller, dess egna rader räknas inte som «fått utskick». Null = inga mottagare (tomt segment eller saknad källa).
 *
 * @param array<string,mixed> $seg
 * @return array{sql:string,params:list<mixed>}|null
 */
function flow_utskick_segment_where(PDO $pdo, array $seg, int $ownCampaignId = 0): ?array
{
    if (flow_utskick_segment_is_empty($seg)) {
        return null;
    }
    $repo = new UtskickSegmentRepository($pdo);
    $hasMailings = flow_utskick_table_exists($pdo, 'newsletter_recipients');
    $parts = [];
    if ($seg['rel'] !== []) {
        if (!flow_utskick_table_exists($pdo, 'contact_relation')) {
            return null;
        }
        $parts[] = $repo->relationWhere($seg['rel']);
    }
    if ($seg['orter'] !== []) {
        // sort_city sparas som orten skrevs («lund kommun», «lund, sverige», «upplands-väsby»): båda sidor normaliseras lika.
        $wanted = array_filter(array_map('flow_utskick_segment_city_key', $seg['orter']), 'strlen');
        $parts[] = $repo->cityWhere(array_values(array_filter(
            flow_contacts_audience_cities($pdo),
            static fn (string $city): bool => in_array(flow_utskick_segment_city_key(strtr($city, ['{' => 'å', '|' => 'ä', '}' => 'ö'])), $wanted, true)
        )));
    }
    if ($seg['ej_dagar'] > 0 && $hasMailings) {
        $parts[] = $repo->notSentWhere(flow_utskick_segment_since($seg['ej_dagar']), $ownCampaignId);
    }
    if ($seg['eng'] !== '') {
        if (!$hasMailings) {
            return null;
        }
        $parts[] = $repo->engagementWhere($seg['eng'], $seg['eng_id']);
    }

    return [
        'sql' => $parts === [] ? '1 = 1' : implode(' AND ', array_column($parts, 'sql')),
        'params' => array_merge([], ...array_column($parts, 'params')),
    ];
}

/**
 * Prövar en adress. SQL-villkoren gäller kontakten, men två kontakter kan dela adress och en kontakt kan ha tre:
 * «inte fått utskick» och «öppnade inte» kontrolleras därför också per adress. Kastar om historiken inte går att läsa.
 *
 * @param array<string,mixed> $seg
 * @return callable(string):bool
 */
function flow_utskick_segment_email_filter(PDO $pdo, array $seg, int $ownCampaignId = 0): callable
{
    $repo = new UtskickSegmentRepository($pdo);
    try {
        $recent = $seg['ej_dagar'] > 0 ? $repo->emailsSentSince(flow_utskick_segment_since($seg['ej_dagar']), $ownCampaignId) : [];
        $only = $seg['eng'] === 'not_opened' ? $repo->emailsNotOpened($seg['eng_id']) : null;
    } catch (PDOException $e) {
        // Bara en tabell som saknas betyder «ingen historik». Alla andra fel kastas vidare.
        if (!flow_pdo_is_missing_table($e)) {
            throw $e;
        }

        return static fn (string $email): bool => true;
    }

    return static fn (string $email): bool => !isset($recent[$email]) && ($only === null || isset($only[$email]));
}

/** @return array<int,string> */
function flow_utskick_segment_campaigns(): array
{
    $read = flow_nyhetsbrev_read();

    return $read === null ? [] : (new UtskickSegmentRepository($read[0]))->sentCampaigns();
}

/** Villkoren i klartext. @param array<string,mixed> $seg @param array<int,string> $campaigns */
function flow_utskick_segment_text(array $seg, array $campaigns): string
{
    $bits = [];
    if ($seg['rel'] !== []) {
        $bits[] = implode(', ', array_map('crm_relation_label', $seg['rel']));
    }
    if ($seg['orter'] !== []) {
        $bits[] = implode(', ', $seg['orter']);
    }
    if ($seg['ej_dagar'] > 0) {
        $bits[] = 'Inte fått utskick på ' . $seg['ej_dagar'] . ' dagar';
    }
    if ($seg['eng'] !== '') {
        $what = $seg['eng_id'] > 0 ? '«' . ($campaigns[$seg['eng_id']] ?? 'okänd kampanj') . '»' : 'något tidigare utskick';
        $bits[] = FLOW_UTSKICK_SEGMENT_ENG[$seg['eng']] . ' ' . $what;
    }

    return $bits === [] ? 'Inga villkor' : implode(' · ', $bits);
}

/** @return list<array{id:int,name:string,seg:array<string,mixed>}> */
function flow_utskick_segment_list(): array
{
    try {
        $rows = (new UtskickSegmentRepository(flow_store()->pdo()))->all();
    } catch (Throwable) {
        return []; // Tabellen skapas vid första skrivningen.
    }

    return array_map(static fn (array $r): array => [
        'id' => $r['id'],
        'name' => $r['name'],
        'seg' => flow_utskick_audience_from_campaign($r)['seg'] ?? flow_utskick_segment_norm([]),
    ], $rows);
}

/**
 * Segmentet som kampanjformuläret valt: villkor i formuläret, ett sparat segment, eller kampanjens nuvarande urval.
 *
 * @param array<string,mixed> $post
 * @param array<string,mixed> $row
 * @return array<string,mixed>|string segmentet, eller felet
 */
function flow_utskick_segment_from_post(array $post, array $row): array|string
{
    $id = (int) ($post['aud_segment'] ?? 0);
    if (is_array($post['seg'] ?? null)) {
        $seg = flow_utskick_segment_norm($post['seg']);
    } elseif ($id > 0) {
        $seg = array_column(flow_utskick_segment_list(), 'seg', 'id')[$id] ?? null;
        if ($seg === null) {
            return 'Utskick. Segmentet finns inte.';
        }
    } else {
        $seg = flow_utskick_audience_from_campaign($row)['seg'] ?? flow_utskick_segment_norm([]);
    }

    return flow_utskick_segment_is_empty($seg) ? 'Utskick. Välj ett segment med minst ett villkor.' : $seg;
}

/** @param array<string,mixed> $post */
function flow_utskick_segment_action(string $action, array $post): string
{
    if (!flow_utskick_segment_on()) {
        return 'Utskick. Segment är inte tillgängliga för det här kontot.';
    }
    if ($action === 'utskick.segment_archive') {
        [$pdo] = flow_nyhetsbrev_write();

        return (new UtskickSegmentRepository($pdo))->archive((int) ($post['segment_id'] ?? 0), flow_nyhetsbrev_now())
            ? 'Utskick. Segmentet är arkiverat.'
            : 'Utskick. Segmentet finns inte.';
    }
    $seg = flow_utskick_segment_norm($post['seg'] ?? null);
    if (flow_utskick_segment_is_empty($seg)) {
        return 'Utskick. Välj minst ett villkor.';
    }
    if ($action === 'utskick.segment_use') {
        return flow_utskick_segment_use((int) ($post['id'] ?? 0), $seg);
    }
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($post['segment_name'] ?? '')));
    if ($name === '' || mb_strlen($name) > 80) {
        return 'Utskick. Namnet ska vara 1–80 tecken.';
    }
    [$pdo] = flow_nyhetsbrev_write();
    $repo = new UtskickSegmentRepository($pdo);
    if (count($repo->all()) >= FLOW_UTSKICK_SEGMENT_MAX) {
        return 'Utskick. Det finns för många segment. Arkivera några först.';
    }
    $repo->insert($name, flow_nyhetsbrev_audience_json(['aud_kind' => 'segment', 'seg' => $seg]), substr(flow_nyhetsbrev_actor(), 0, 191), flow_nyhetsbrev_now());

    return 'Utskick. Segmentet är sparat.';
}

/** Sätter urvalet på en kampanj via den vanliga sparningen, så att en ändrad målgrupp alltid kräver ny bekräftelse. @param array<string,mixed> $seg */
function flow_utskick_segment_use(int $id, array $seg): string
{
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return 'Kampanjen finns inte.';
    }
    if (!in_array((string) $row['status'], ['utkast', 'schemalagd'], true)) {
        return 'Utskick. Kampanjen är låst och mottagarna kan inte ändras.';
    }
    $msg = flow_nyhetsbrev_save([
        'id' => $id,
        'name' => $row['name'],
        'subject' => $row['subject'],
        'preheader' => $row['preheader'] ?? '',
        'scheduled_at' => (string) ($row['scheduled_at'] ?? ''),
        'from_email' => $row['from_email'] ?? '',
        'aud_kind' => 'segment',
        'seg' => $seg,
    ]);

    return $msg === 'Sparad.' ? 'Utskick. Mottagarna är valda.' : $msg;
}

/**
 * Nytt utkast till dem som fått kampanjen men inte öppnat den. Kräver kryssrutan, skickar inget: utkastet bekräftas
 * sedan som alla andra med kryssruta och SKICKA.
 *
 * @param array<string,mixed> $row
 * @param array<string,mixed> $post
 */
function flow_utskick_action_resend(array $row, array $post): string
{
    if (!flow_utskick_segment_on()) {
        return 'Utskick. Funktionen är inte tillgänglig för det här kontot.';
    }
    if ((string) ($row['status'] ?? '') !== 'skickad') {
        return 'Utskick. Kampanjen är inte skickad ännu.';
    }
    if ((string) ($post['confirm_check'] ?? '') !== '1') {
        return 'Utskick. Bekräfta med kryssrutan först.';
    }
    $audience = flow_nyhetsbrev_audience_json([
        'aud_kind' => 'segment',
        'seg' => ['eng' => 'not_opened', 'eng_id' => (int) $row['id']],
        'sender_company' => flow_utskick_audience_company((string) ($row['audience'] ?? '')), // annars standardavsändaren
    ]);
    $msg = flow_utskick_action_copy($row, $audience, ' till icke-öppnare');

    return $msg === 'Utskick. Kopierad.' ? 'Utskick. Utkast till icke-öppnare skapat. Inget är skickat.' : $msg;
}

/**
 * Lägger en uppföljning av en klickare i användarens egen Att göra-lista. Inget skickas till kontakten.
 *
 * @param array<string,mixed> $row
 * @param array<string,mixed> $post
 */
function flow_utskick_action_followup(array $row, array $post): string
{
    require_once __DIR__ . '/dashboard.php';
    if (!flow_utskick_segment_on() || !flow_dashboard_att_gora_on()) {
        return 'Utskick. Att göra är inte tillgängligt för det här kontot.';
    }
    $hit = array_column(flow_utskick_report_clickers((int) $row['id']), null, 'id')[(int) ($post['recipient_id'] ?? 0)] ?? null;
    if ($hit === null) {
        return 'Utskick. Mottagaren finns inte.';
    }
    try {
        flow_dashboard_att_gora_add(mb_substr('Följ upp ' . $hit['name'] . ', klickade i utskicket ' . $row['name'], 0, 200), substr(flow_nyhetsbrev_now(), 0, 10));
    } catch (InvalidArgumentException $e) {
        return 'Utskick. Uppgiften kunde inte läggas till. ' . $e->getMessage();
    }

    return 'Utskick. Uppföljningen ligger i Att göra.';
}
