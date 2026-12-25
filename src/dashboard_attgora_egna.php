<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Att göra: egna uppgifter, en rad per uppgift i attgora_tasks (src/attgora/TaskRepository.php) för tenant och inloggad användare.
 * Den gamla listan i json_docs_t (attgora_<uid>, {v:1, items:[...]}) flyttas vid första läsning och ligger sedan kvar orörd.
 * Uppgift: {id, title, due, done_at}. due = «Y-m-d» eller «Y-m-d H:i»; done_at = '' (öppen) eller tid.
 * Valfria fält (finns bara när de används): star (true = Viktigt), my_day (dagen uppgiften lades till i Min dag; gäller bara den dagen), created_at, from_booking (int, bokningen en
 * «Följ upp»-uppgift kom från), assignee {id, name, at} (skrivs bara av dashboard_attgora_tilldela.php), rep (se dashboard_attgora_rep.php,
 * done_n räknar avbockade tillfällen) och prev {due, done_n} (läget före senaste avbockningen av en återkommande uppgift, för en enda Ångra;
 * nollas av Skjut upp).
 * Återkommande uppgift: Klar flyttar due till nästa tillfälle (rep_next, done_n räknas inklusive tillfället som just blev klart);
 * är serien slut sätts done_at som vanligt. Ångra återställer due/done_n ur prev.
 * Tenant kommer ur flow_tenant_param() i doc-funktionerna, användaren ur inloggningen (flow_egna_me_id()), aldrig ur requesten.
 * Utan känd användare finns ingen lista och inget skrivs. Id från requesten används bara om det finns i den egna listan.
 * Inkluderas bara av dashboard_attgora.php och dashboard.php (grinden). Inga utskick.
 */

const DASHBOARD_ATTGORA_EGNA_TITLE_MAX = 200;
const DASHBOARD_ATTGORA_EGNA_OPEN_MAX = 200;

require_once __DIR__ . '/dashboard_attgora_rep.php';
require_once __DIR__ . '/attgora/TaskRepository.php';

/** Dokumentnyckel «<prefix><uid>» (kolumnen är VARCHAR(64)). Id med udda tecken eller för långt id hashas. */
function dashboard_attgora_egna_doc_key(string $prefix, string $uid): string
{
    $uid = trim($uid);
    if ($uid === '') {
        return '';
    }

    return $prefix . (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uid) === 1 && strlen($prefix . $uid) <= 64 ? $uid : 'h' . substr(sha1($uid), 0, 24));
}

/** Giltig förfallotid «Y-m-d» eller «Y-m-d H:i», annars ''. */
function dashboard_attgora_egna_due_ok(string $raw): string
{
    $raw = trim($raw);
    foreach (['!Y-m-d' => 'Y-m-d', '!Y-m-d H:i' => 'Y-m-d H:i'] as $in => $out) {
        $dt = DateTimeImmutable::createFromFormat($in, $raw);
        $err = DateTimeImmutable::getLastErrors();
        if ($dt instanceof DateTimeImmutable && ($err === false || ($err['warning_count'] === 0 && $err['error_count'] === 0)) && $dt->format($out) === $raw) {
            return $raw;
        }
    }

    return '';
}

/** Användarens id i attgora_tasks (samma normalisering som dokumentnyckeln), '' om användaren inte är känd. */
function dashboard_attgora_egna_user(): string
{
    return dashboard_attgora_egna_doc_key('', function_exists('flow_egna_me_id') ? flow_egna_me_id() : '');
}

/** Den inloggades uppgifter: öppna och nyligen avbockade. @return list<array<string,mixed>> */
function dashboard_attgora_egna_load(?PDO $pdo = null): array
{
    $pdo ??= dashboard_pdo();

    return $pdo instanceof PDO ? dashboard_attgora_egna_for($pdo, function_exists('flow_egna_me_id') ? flow_egna_me_id() : '') : [];
}

/**
 * Uppgifterna för användaren $uid i aktuell tenant, för visning. $uid kommer från inloggningen eller, för en tilldelad uppgift, från mottagarens
 * egen ref. Går tabellen inte att läsa visas den gamla listan. Skrivningar använder dashboard_attgora_egna_rows(), som ger felet vidare.
 *
 * @return list<array<string,mixed>>
 */
function dashboard_attgora_egna_for(PDO $pdo, string $uid): array
{
    try {
        return dashboard_attgora_egna_rows($pdo, $uid);
    } catch (PDOException $e) { // tabellen saknas under en pågående deploy: visa den gamla listan hellre än en tom
        error_log('attgora_tasks: ' . substr($e->getMessage(), 0, 200));

        return dashboard_attgora_egna_legacy($pdo, $uid);
    }
}

/**
 * Raderna i attgora_tasks. Har användaren inga rader flyttas den gamla JSON-listan hit först (dokumentet ändras inte).
 * Kastar PDOException: en skrivning efter en misslyckad flytt skulle annars dölja de gamla uppgifterna för gott.
 *
 * @return list<array<string,mixed>>
 */
function dashboard_attgora_egna_rows(PDO $pdo, string $uid): array
{
    $user = dashboard_attgora_egna_doc_key('', $uid);
    if ($user === '') {
        return [];
    }
    $repo = flow_attgora_tasks($pdo);
    $items = $repo->listFor($user);
    if ($items !== [] || $repo->hasAny($user)) {
        return $items;
    }
    $old = dashboard_attgora_egna_legacy($pdo, $uid);
    if ($old === []) {
        return [];
    }
    $repo->insert($user, $old);

    return $repo->listFor($user);
}

/** Den gamla listan i json_docs_t (attgora_<uid>). Läser bara. @return list<array<string,mixed>> */
function dashboard_attgora_egna_legacy(PDO $pdo, string $uid): array
{
    $key = dashboard_attgora_egna_doc_key('attgora_', $uid);
    $items = [];
    foreach ((array) (flow_sql_doc_get($pdo, $key)['items'] ?? []) as $it) {
        if (!is_array($it) || !is_string($it['id'] ?? null) || trim((string) ($it['title'] ?? '')) === '') {
            continue;
        }
        $row = ['id' => $it['id'], 'title' => (string) $it['title'], 'due' => (string) ($it['due'] ?? ''), 'done_at' => (string) ($it['done_at'] ?? '')];
        if (is_string($it['created_at'] ?? null) && $it['created_at'] !== '') {
            $row['created_at'] = $it['created_at'];
        }
        if (is_int($it['from_booking'] ?? null) && $it['from_booking'] > 0) {
            $row['from_booking'] = $it['from_booking'];
        }
        $as = $it['assignee'] ?? null;
        if (is_array($as) && is_string($as['id'] ?? null) && $as['id'] !== '') {
            $row['assignee'] = ['id' => $as['id'], 'name' => (string) ($as['name'] ?? ''), 'at' => (string) ($as['at'] ?? '')];
        }
        $rep = is_array($it['rep'] ?? null) ? dashboard_attgora_rep_ok($it['rep']) : null;
        if ($rep !== null) {
            $row['rep'] = $rep;
            if (is_array($it['prev'] ?? null) && is_string($it['prev']['due'] ?? null)) {
                $row['prev'] = ['due' => $it['prev']['due'], 'done_n' => max(0, (int) ($it['prev']['done_n'] ?? 0))];
            }
        }
        $items[] = $row;
    }

    return $items;
}

/**
 * Fyller i ankaret som saknas i en återkommande uppgifts POST (veckodag ur $due för vecka, dag i månaden för månad och eget intervall i månader)
 * och validerar. Null = ingen upprepning (eller ogiltig: anroparen kontrollerar rep_freq först).
 *
 * @param array<string,mixed> $post
 */
function dashboard_attgora_egna_rep_from_post(array $post, string $due): ?array
{
    $date = substr(trim($due), 0, 10);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($dt instanceof DateTimeImmutable) {
        $freq = (string) ($post['rep_freq'] ?? '');
        if ($freq === 'week' && trim((string) ($post['rep_wd'] ?? '')) === '') {
            $post['rep_wd'] = $dt->format('N');
        }
        if (($freq === 'month' || ($freq === 'custom' && ($post['rep_unit'] ?? '') === 'm')) && trim((string) ($post['rep_dom'] ?? '')) === '') {
            $post['rep_dom'] = $dt->format('j');
        }
    }

    return dashboard_attgora_rep_from_post($post);
}

/** Nytt id. En uppgift ur Interna anteckningar bär anteckningens nummer i id:t («n12-<hex>»), så att raden kan länka tillbaka utan en ny kolumn. */
function dashboard_attgora_egna_new_id(int $note): string
{
    return ($note > 0 ? 'n' . $note . '-' : '') . bin2hex(random_bytes(6));
}

/** Anteckningen som uppgiften kom från, 0 om ingen. */
function dashboard_attgora_egna_note(string $id): int
{
    return preg_match('/^n(\d{1,9})-[0-9a-f]{12}$/', $id, $m) === 1 ? (int) $m[1] : 0;
}

/**
 * Lägger till en uppgift. Kastar InvalidArgumentException vid tom/för lång text, ogiltigt datum eller full lista.
 * $rep (redan validerad med dashboard_attgora_rep_ok) och $fromBooking är valfria. Tilldelning görs efteråt med dashboard_attgora_tilldela_assign().
 *
 * @param array<string,mixed>|null $rep
 * @return string id
 */
function dashboard_attgora_egna_add(string $title, string $due, ?PDO $pdo = null, ?array $rep = null, int $fromBooking = 0, int $fromNote = 0): string
{
    $pdo ??= dashboard_pdo();
    $user = dashboard_attgora_egna_user();
    $title = trim((string) preg_replace('/\s+/u', ' ', $title));
    if (!$pdo instanceof PDO || $user === '') {
        throw new InvalidArgumentException('Ingen användare.');
    }
    if ($title === '') {
        throw new InvalidArgumentException('Namnet saknas.');
    }
    if (mb_strlen($title) > DASHBOARD_ATTGORA_EGNA_TITLE_MAX) {
        throw new InvalidArgumentException('Texten är för lång.');
    }
    if (dashboard_attgora_egna_due_ok($due) === '') {
        throw new InvalidArgumentException('Tiden är ogiltig.');
    }
    if (count(array_filter(dashboard_attgora_egna_rows($pdo, flow_egna_me_id()), static fn (array $i): bool => $i['done_at'] === '')) >= DASHBOARD_ATTGORA_EGNA_OPEN_MAX) {
        throw new InvalidArgumentException('För många uppgifter.');
    }
    $id = dashboard_attgora_egna_new_id($fromNote);
    $row = ['id' => $id, 'title' => $title, 'due' => trim($due), 'done_at' => '', 'created_at' => date('Y-m-d H:i:s')];
    if ($rep !== null) {
        $rep = dashboard_attgora_rep_ok($rep);
        if ($rep === null) {
            throw new InvalidArgumentException('Upprepningen är ogiltig.');
        }
        $rep['done_n'] = 0;
        $row['rep'] = $rep;
    }
    if ($fromBooking > 0) {
        $row['from_booking'] = $fromBooking;
    }
    flow_attgora_tasks($pdo)->insert($user, [$row]);

    return $id;
}

/** Bockar av ($done=true) eller öppnar igen (Ångra). Falskt om id saknas i den egna listan. */
function dashboard_attgora_egna_done(string $id, bool $done = true, ?PDO $pdo = null): bool
{
    return dashboard_attgora_egna_change($id, static function (array $i) use ($done): array {
        if (!isset($i['rep'])) {
            $i['done_at'] = $done ? date('Y-m-d H:i:s') : '';

            return $i;
        }
        if (!$done) { // Ångra: tillbaka till läget före senaste avbockningen (utan prev finns inget att ångra)
            if (isset($i['prev'])) {
                $i['due'] = $i['prev']['due'];
                $i['rep']['done_n'] = $i['prev']['done_n'];
                $i['done_at'] = '';
                unset($i['prev']);
            }

            return $i;
        }
        if ($i['done_at'] !== '') { // redan avslutad serie
            return $i;
        }
        $i['prev'] = ['due' => $i['due'], 'done_n' => (int) $i['rep']['done_n']];
        unset($i['my_day']); // gällde det här tillfället
        $i['rep']['done_n']++;
        $next = dashboard_attgora_rep_next($i['rep'], $i['due'], date('Y-m-d'));
        if ($next === '') {
            $i['done_at'] = date('Y-m-d H:i:s');
        } else {
            $i['due'] = $next;
        }

        return $i;
    }, $pdo);
}

/** Skjuter upp till ett nytt datum/tid. Kastar InvalidArgumentException vid ogiltigt värde. Falskt om id saknas. */
function dashboard_attgora_egna_snooze(string $id, string $due, ?PDO $pdo = null): bool
{
    $due = trim($due);
    if (dashboard_attgora_egna_due_ok($due) === '') {
        throw new InvalidArgumentException('Tiden är ogiltig.');
    }

    return dashboard_attgora_egna_change($id, static function (array $i) use ($due): array {
        $i['due'] = $due;
        unset($i['prev'], $i['my_day']); // en uppskjuten uppgift kan inte ångras tillbaka till gammalt tillfälle, och den lämnar Min dag

        return $i;
    }, $pdo);
}

/** Stjärna (Viktigt) av eller på. Falskt om id saknas. */
function dashboard_attgora_egna_star(string $id, bool $on, ?PDO $pdo = null): bool
{
    return dashboard_attgora_egna_change($id, static fn (array $i): array => ['star' => $on] + $i, $pdo);
}

/** Lägger till i eller tar bort ur Min dag. Gäller dagens datum, så listan börjar om av sig själv nästa dag. Falskt om id saknas. */
function dashboard_attgora_egna_my_day(string $id, bool $on, ?PDO $pdo = null): bool
{
    return dashboard_attgora_egna_change($id, static fn (array $i): array => ['my_day' => $on ? date('Y-m-d') : null] + $i, $pdo);
}

/** Flyttar alla mina försenade uppgifter till idag. Ger antalet. */
function dashboard_attgora_egna_late_today(?PDO $pdo = null): int
{
    $pdo ??= dashboard_pdo();
    $user = dashboard_attgora_egna_user();
    if (!$pdo instanceof PDO || $user === '') {
        return 0;
    }
    dashboard_attgora_egna_rows($pdo, flow_egna_me_id()); // flyttar den gamla listan först om det inte är gjort

    return flow_attgora_tasks($pdo)->moveLateTo($user, date('Y-m-d'));
}

/** Ändrar en av mina uppgifter med $fn och skriver bara den raden. Falskt om id inte finns i min lista. */
function dashboard_attgora_egna_change(string $id, callable $fn, ?PDO $pdo): bool
{
    $pdo ??= dashboard_pdo();
    $user = dashboard_attgora_egna_user();
    if (!$pdo instanceof PDO || $user === '' || $id === '') {
        return false;
    }
    foreach (dashboard_attgora_egna_rows($pdo, flow_egna_me_id()) as $i) {
        if ($i['id'] === $id) {
            flow_attgora_tasks($pdo)->update($user, $fn($i));

            return true;
        }
    }

    return false;
}
