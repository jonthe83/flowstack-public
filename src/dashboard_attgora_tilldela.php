<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard_attgora_egna.php';

/**
 * Att göra: tilldela en egen uppgift till en kollega i samma tenant (högrisk: användare till användare, skrivningar i delat lager).
 * Ingen notis och inga utskick. Uppgifterna ligger i attgora_tasks, referenserna i json_docs_t (tenant ur flow_tenant_param(), aldrig ur requesten).
 *
 * Datamodell:
 *  - Skaparen äger uppgiften på sin egen rad i attgora_tasks med assignee {id, name, at}. Titel, förfallotid och «klar» ändras bara där.
 *  - Mottagaren har referenser i attgora.in.<uid>: {v:1, refs:[{by, id, at, done_at}]}. by = skaparens id, id = uppgiftens id.
 *    Titel och tid kopieras inte; de läses live ur skaparens rad (Skjut upp och ny titel slår igenom).
 *  - Mottagaren bockar av genom att skriva done_at i sin egen ref (dashboard_attgora_tilldela_incoming_done). Det ändrar aldrig skaparens rad.
 *    Skaparen ser «klar» genom att läsa mottagarens ref (dashboard_attgora_tilldela_recipient_refs).
 *  - En ref gäller bara om skaparens item har assignee.id == mottagaren och är öppet. Tas tilldelningen bort ignoreras refen.
 *  - Skrivordning vid Tilldela: mottagarens ref först, skaparens assignee sist. Avbryts det mitt i blir resultatet en ignorerad ref.
 * Mottagaren måste finnas i flow_people() (tenantens egen kollegalista, samma källa som inloggningens person, flow_egna_me_id()), annars nekas
 * allt utan skrivning (fail-closed). Utan känd identitet finns inga kollegor, inga tilldelningar och inga skrivningar.
 * Återkommande uppgifter kan inte tilldelas (InvalidArgumentException).
 *
 * Struktur som collect/vyn får (se dashboard_attgora_tilldela_incoming): lista av
 *   {ref «<by>|<id>», by, by_name, id, title, due, assigned_at, done_at}
 * och för skaparen: item.assignee {id,name,at} samt dashboard_attgora_tilldela_recipient_refs($recipientId).
 * Inkluderas bara av dashboard_attgora.php och dashboard_attgora_post.php (via dashboard_attgora.php).
 */

const DASHBOARD_ATTGORA_TILLDELA_REFS_MAX = 300;
const DASHBOARD_ATTGORA_TILLDELA_DONE_DAYS = 30;

/** @return array{id:string,name:string}|array{} Inloggad person (id ur personregistret), tom om identiteten inte är känd. */
function dashboard_attgora_tilldela_me(): array
{
    $p = function_exists('flow_egna_person') ? flow_egna_person() : null;
    $id = is_array($p) ? trim((string) ($p['id'] ?? '')) : '';

    return $id === '' ? [] : ['id' => $id, 'name' => trim((string) ($p['name'] ?? '')) ?: $id];
}

/** Kollegor i tenantens personregister (flow_people()), utan mig. Okänd identitet ger tom lista. @return list<array{id:string,name:string,email:string}> */
function dashboard_attgora_tilldela_colleagues(): array
{
    $me = dashboard_attgora_tilldela_me();
    if ($me === [] || !function_exists('flow_people')) {
        return [];
    }
    $out = [];
    foreach (flow_people() as $p) {
        $id = trim((string) ($p['id'] ?? ''));
        $name = trim((string) ($p['name'] ?? ''));
        if ($id === '' || $name === '' || $id === $me['id'] || isset($out[$id])) {
            continue;
        }
        $out[$id] = ['id' => $id, 'name' => $name, 'email' => (string) ($p['email'] ?? '')];
    }

    return array_values($out);
}

/** Namn för ett person-id ur registret, annars id:t. */
function dashboard_attgora_tilldela_name(string $id): string
{
    foreach (function_exists('flow_people') ? flow_people() : [] as $p) {
        if (trim((string) ($p['id'] ?? '')) === $id && trim((string) ($p['name'] ?? '')) !== '') {
            return trim((string) $p['name']);
        }
    }

    return $id;
}

/** Nyckeln för en användares mottagna referenser. */
function dashboard_attgora_tilldela_key(string $uid): string
{
    return dashboard_attgora_egna_doc_key('attgora.in.', $uid);
}

/** @return list<array{by:string,id:string,at:string,done_at:string}> */
function dashboard_attgora_tilldela_refs_load(PDO $pdo, string $key): array
{
    $refs = [];
    foreach ($key === '' ? [] : (array) (flow_sql_doc_get($pdo, $key)['refs'] ?? []) as $r) {
        if (is_array($r) && is_string($r['by'] ?? null) && $r['by'] !== '' && is_string($r['id'] ?? null) && $r['id'] !== '') {
            $refs[] = ['by' => $r['by'], 'id' => $r['id'], 'at' => (string) ($r['at'] ?? ''), 'done_at' => (string) ($r['done_at'] ?? '')];
        }
    }

    return $refs;
}

/**
 * Avbockade refar äldre än 30 dygn rensas; över taket tas avbockade bort äldst först. Öppna refar tas aldrig bort (kan ge fler än taket).
 *
 * @param list<array<string,string>> $refs
 * @return list<array<string,string>>
 */
function dashboard_attgora_tilldela_refs_prune(array $refs): array
{
    $cut = date('Y-m-d H:i:s', time() - DASHBOARD_ATTGORA_TILLDELA_DONE_DAYS * 86400);
    $refs = array_values(array_filter($refs, static fn (array $r): bool => $r['done_at'] === '' || $r['done_at'] >= $cut));
    foreach ($refs as $n => $r) {
        if (count($refs) <= DASHBOARD_ATTGORA_TILLDELA_REFS_MAX) {
            break;
        }
        if ($r['done_at'] !== '') {
            unset($refs[$n]);
        }
    }

    return array_values($refs);
}

/** @param list<array<string,string>> $refs */
function dashboard_attgora_tilldela_refs_save(PDO $pdo, string $key, array $refs): void
{
    flow_sql_doc_put($pdo, $key, ['v' => 1, 'refs' => dashboard_attgora_tilldela_refs_prune($refs)]);
}

/** Mottagarens refar (läses bara; skaparen använder det för att se «klar»). Bara om jag är en känd person. @return list<array{by:string,id:string,at:string,done_at:string}> */
function dashboard_attgora_tilldela_recipient_refs(string $recipientId, ?PDO $pdo = null): array
{
    $pdo ??= dashboard_pdo();
    $me = dashboard_attgora_tilldela_me();
    if (!$pdo instanceof PDO || $me === [] || $recipientId === '') {
        return [];
    }

    return array_values(array_filter(
        dashboard_attgora_tilldela_refs_load($pdo, dashboard_attgora_tilldela_key($recipientId)),
        static fn (array $r): bool => $r['by'] === $me['id'],
    ));
}

/**
 * Tilldelar min egen uppgift $taskId till kollegan $personId. '' eller mitt eget id tar bort tilldelningen.
 * Ger mottagarens namn ('' när tilldelningen togs bort) eller null om något nekas (okänd uppgift, uppgiften är klar, okänd kollega, okänd identitet):
 * då skrivs ingenting. Kastar InvalidArgumentException för återkommande uppgift.
 */
function dashboard_attgora_tilldela_assign(string $taskId, string $personId, ?PDO $pdo = null): ?string
{
    $pdo ??= dashboard_pdo();
    $me = dashboard_attgora_tilldela_me();
    $personId = trim($personId);
    if (!$pdo instanceof PDO || $me === [] || $taskId === '') {
        return null;
    }
    $items = dashboard_attgora_egna_rows($pdo, flow_egna_me_id());
    $at = null;
    foreach ($items as $n => $i) {
        if ($i['id'] === $taskId) {
            $at = $n;
        }
    }
    if ($at === null || $items[$at]['done_at'] !== '') {
        return null;
    }
    if (isset($items[$at]['rep'])) {
        throw new InvalidArgumentException('Återkommande uppgifter kan inte tilldelas.');
    }
    if ($personId === '' || $personId === $me['id']) { // ta bort: mottagarens ref lämnas orörd och ignoreras
        dashboard_attgora_egna_change($taskId, static fn (array $i): array => array_diff_key($i, ['assignee' => 1]), $pdo);

        return '';
    }
    $to = null;
    foreach (dashboard_attgora_tilldela_colleagues() as $c) {
        if ($c['id'] === $personId) {
            $to = $c;
        }
    }
    if ($to === null) {
        return null;
    }
    $now = date('Y-m-d H:i:s');
    // 1) mottagarens ref (ignoreras tills 2 är skriven). shortcut: läs-ändra-skriv i någon annans dokument, mottagarens egen avbockning kan
    // krocka vid exakt samtidig skrivning; uppgradera till rad-per-ref om det blir vanligt.
    $rkey = dashboard_attgora_tilldela_key($to['id']);
    // Mina inaktuella refar (avbockad/borttagen/omtilldelad uppgift) rensas här; bara de som fortfarande pekar på en öppen uppgift hos mottagaren behålls.
    $open = [];
    foreach ($items as $i) {
        if ($i['done_at'] === '' && ($i['assignee']['id'] ?? '') === $to['id']) {
            $open[$i['id']] = true;
        }
    }
    $refs = array_values(array_filter(dashboard_attgora_tilldela_refs_load($pdo, $rkey), static fn (array $r): bool => $r['by'] !== $me['id'] || ($r['id'] !== $taskId && isset($open[$r['id']]))));
    $refs[] = ['by' => $me['id'], 'id' => $taskId, 'at' => $now, 'done_at' => ''];
    $refs = dashboard_attgora_tilldela_refs_prune($refs);
    if (count($refs) > DASHBOARD_ATTGORA_TILLDELA_REFS_MAX) { // mottagaren har för många öppna: släpp ingen levande tilldelning
        return null;
    }
    dashboard_attgora_tilldela_refs_save($pdo, $rkey, $refs);
    // 2) skaparens assignee
    dashboard_attgora_egna_change($taskId, static fn (array $i): array => ['assignee' => ['id' => $to['id'], 'name' => $to['name'], 'at' => $now]] + $i, $pdo);

    return $to['name'];
}

/**
 * Uppgifter tilldelade till mig, med skaparens aktuella titel och tid. Bara refar där skaparens item finns, är öppet och har assignee.id == jag.
 * Klara (done_at satt) tas med bara om $withDone. Äldst tilldelad först.
 *
 * @return list<array{ref:string,by:string,by_name:string,id:string,title:string,due:string,assigned_at:string,done_at:string}>
 */
function dashboard_attgora_tilldela_incoming(?PDO $pdo = null, bool $withDone = false): array
{
    $pdo ??= dashboard_pdo();
    $me = dashboard_attgora_tilldela_me();
    if (!$pdo instanceof PDO || $me === []) {
        return [];
    }
    $out = [];
    $docs = [];
    foreach (dashboard_attgora_tilldela_refs_load($pdo, dashboard_attgora_tilldela_key($me['id'])) as $r) {
        if ($r['done_at'] !== '' && !$withDone) {
            continue;
        }
        if (!isset($docs[$r['by']])) {
            $docs[$r['by']] = array_column(dashboard_attgora_egna_for($pdo, $r['by']), null, 'id');
        }
        $it = $docs[$r['by']][$r['id']] ?? null;
        if (!is_array($it) || trim((string) ($it['title'] ?? '')) === '' || (string) ($it['done_at'] ?? '') !== ''
            || (string) ($it['assignee']['id'] ?? '') !== $me['id'] || isset($it['rep'])) {
            continue;
        }
        $out[] = [
            'ref' => $r['by'] . '|' . $r['id'], 'by' => $r['by'], 'by_name' => dashboard_attgora_tilldela_name($r['by']), 'id' => $r['id'],
            'title' => trim((string) $it['title']), 'due' => (string) ($it['due'] ?? ''), 'assigned_at' => $r['at'], 'done_at' => $r['done_at'],
        ];
    }
    usort($out, static fn (array $a, array $b): int => [$a['assigned_at'], $a['ref']] <=> [$b['assigned_at'], $b['ref']]);

    return $out;
}

/**
 * Bockar av ($done) eller öppnar igen min tilldelade uppgift. $ref = «<by>|<id>» (id:t är hex, by är allt före sista «|»).
 * Ändrar bara mitt eget dokument. Falskt om refen inte finns eller inte längre gäller (skaparen har tagit bort tilldelningen).
 */
function dashboard_attgora_tilldela_incoming_done(string $ref, bool $done = true, ?PDO $pdo = null): bool
{
    $pdo ??= dashboard_pdo();
    $me = dashboard_attgora_tilldela_me();
    $cut = strrpos($ref, '|');
    if (!$pdo instanceof PDO || $me === [] || $cut === false || $cut === 0) {
        return false;
    }
    $by = substr($ref, 0, $cut);
    $id = substr($ref, $cut + 1);
    $valid = false;
    foreach (dashboard_attgora_tilldela_incoming($pdo, true) as $in) {
        $valid = $valid || ($in['by'] === $by && $in['id'] === $id);
    }
    if (!$valid) {
        return false;
    }
    $key = dashboard_attgora_tilldela_key($me['id']);
    $refs = dashboard_attgora_tilldela_refs_load($pdo, $key);
    foreach ($refs as $n => $r) {
        if ($r['by'] === $by && $r['id'] === $id) {
            $refs[$n]['done_at'] = $done ? date('Y-m-d H:i:s') : '';
        }
    }
    dashboard_attgora_tilldela_refs_save($pdo, $key, $refs);

    return true;
}

/** Notis till en kollega: en egen uppgift i kollegans lista med datum idag. Mottagaren måste finnas i kundens personlista, annars skrivs inget. */
function dashboard_attgora_tilldela_notify(string $personId, string $title, int $note): bool
{
    $pdo = dashboard_pdo();
    if (!$pdo instanceof PDO || !in_array($personId, array_column(dashboard_attgora_tilldela_colleagues(), 'id'), true)) {
        return false;
    }
    dashboard_attgora_egna_rows($pdo, $personId); // flyttar kollegans gamla lista först: en rad i tabellen döljer den annars
    flow_attgora_tasks($pdo)->insert(dashboard_attgora_egna_doc_key('', $personId), [[
        'id' => dashboard_attgora_egna_new_id($note), 'title' => mb_substr($title, 0, DASHBOARD_ATTGORA_EGNA_TITLE_MAX), 'due' => date('Y-m-d'), 'done_at' => '', 'created_at' => date('Y-m-d H:i:s'),
    ]]);

    return true;
}
