<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_events.php';

/**
 * KOM-167: studsmejl (DSN) för ENSKILDA mejl, lästa ur avsändarlådan via Microsoft Graph (tickjobbet «studs_graph»).
 * Nyhetsbrev och kampanjer går via SES och rapporterar studs genom webhooken; det här är bara för mejl som gått från en brevlåda.
 *
 * Bara läsning: GET på inkorgens meddelandelista, filtrerad serverside bara på tid + studsavsändare (enkelt filter, undviker
 * InefficientFilter; resten filtreras i PHP), med $select (metadata + textbrödtext, aldrig $expand=attachments, ingen /attachments).
 * Inget markeras som läst, flyttas eller raderas, ingen fil sparas. Läser bara de egna avsändarlådorna (flow_graph_mailboxes, aldrig
 * flow_graph_poll_mailboxes med kopplade personliga M365-konton). Graph-nycklarna är kundens egna (flow_graph_config, aktiva
 * kundens varv); saknas de hoppas allt över tyst.
 *
 * Förfalskningsskydd: From och Content-Type kan förfalskas. SPÄRR (och mjuk räkning) sker bara om studsen har ett ursprungligt Message-ID
 * som tenanten faktiskt skickat PLUS att den studsande adressen är just det meddelandets mottagare:
 *  - kampanj/nyhetsbrev: newsletter_recipients.provider_message_id (adressen = radens e-post);
 *  - enskilt mejl: Inkorgens utgående meddelande (inkorg_messages, id = Message-ID) och adressen finns i dess to/cc.
 * Annars (inget Message-ID, okänt Message-ID, fel mottagare) loggas bara klassnamn och ingenting spärras. Finns en säker
 * Final-/Original-Recipient testas bara den; övriga adresser i texten används bara när den saknas.
 *
 * Spärrlogiken är webhookens: flow_utskick_ingest_event (hård spärrar direkt, tre mjuka i rad spärrar). Ingen egen spärrlogik här.
 * Idempotens: utskick_bounce_seen (tenant_id, msg_key): meddelandenyckel (internetMessageId) och dedupnyckel (orig_id + adress + typ, 7 dygn).
 * Claim och intag sker i EN transaktion: faller processen eller intaget (även ett svalt händelsefel) rullas allt tillbaka.
 * Förutsättning: ingest/suppress använder samma anslutning (flow_store()->pdo()) och gör ingen egen DDL i transaktionen.
 * Graph-listan har ingen \$orderby: filtret kombinerar tid och avsändar-OR, och orderby ihop med det riskerar InefficientFilter. Meddelanden
 * kommer ändå nyast först (Graphs standardordning är receivedDateTime desc), och idempotensen gör att en omläst sida kostar inget.
 * Backoff: varje försök på en låda stämplas (även vid Graph-fel), högst ett försök per 10 minuter och låda.
 * Schemat ligger i src/db/utskick_tabeller.php (flow_ensure_utskick_tables); flow_studs_schema säkrar det före första varvet.
 */

const FLOW_STUDS_GRAPH_EVERY_SEC = 600;
const FLOW_STUDS_GRAPH_WINDOW_SEC = 259200;
const FLOW_STUDS_GRAPH_TOP = 25;
const FLOW_STUDS_GRAPH_PAGES = 2;
const FLOW_STUDS_DEDUP_SEC = 604800;

/** Tar raden för nyckeln. false = finns redan (eller kunde inte tas): då räknas inget. */
function flow_studs_claim(PDO $pdo, string $key, ?int $now = null): bool
{
    try {
        $pdo->prepare('INSERT INTO utskick_bounce_seen (tenant_id, msg_key, seen_at) VALUES (?, ?, ?)')
            ->execute([flow_tenant_param(), substr($key, 0, 191), gmdate('Y-m-d H:i:s', $now ?? time())]);

        return true;
    } catch (PDOException $e) {
        if (flow_pdo_is_duplicate($e)) {
            return false;
        }
        throw $e; // t.ex. tabellen saknas: ska inte tolkas som «redan räknad»
    }
}

/** Nyckeln för en lådas försök (per låda, så ett fel i en låda inte stoppar de andra). */
function flow_studs_run_key(string $box): string
{
    return '__run:' . substr(hash('sha256', strtolower($box)), 0, 40);
}

/** Är det dags för ett försök på lådan? Bara läsning. Både lyckade och misslyckade försök stämplas (backoff): ett fel pollas inte om varje tick. */
function flow_studs_due(PDO $pdo, int $now, string $box = ''): bool
{
    $pdo = flow_studs_pdo($pdo);
    $st = $pdo->prepare('SELECT seen_at FROM utskick_bounce_seen WHERE tenant_id = ? AND msg_key = ?');
    $st->execute([flow_tenant_param(), flow_studs_run_key($box)]);
    $last = $st->fetchColumn();

    return !(is_string($last) && ($t = strtotime($last . ' UTC')) !== false && $now - $t < FLOW_STUDS_GRAPH_EVERY_SEC);
}

/** Stämplar ett försök på lådan. */
function flow_studs_mark(PDO $pdo, int $now, string $box = ''): void
{
    $pdo = flow_studs_pdo($pdo);
    $key = flow_studs_run_key($box);
    $u = $pdo->prepare('UPDATE utskick_bounce_seen SET seen_at = ? WHERE tenant_id = ? AND msg_key = ?');
    $u->execute([gmdate('Y-m-d H:i:s', $now), flow_tenant_param(), $key]);
    if ($u->rowCount() === 0) {
        flow_studs_claim($pdo, $key, $now);
    }
}

/**
 * Statuskod ur Status:-fältet eller ett SMTP-svar («550 5.1.1»). Aldrig första x.y.z i texten (IP-adresser, versionsnummer).
 */
function flow_studs_status(string $body): string
{
    if (preg_match('/^[ \t]*Status:[ \t]*([245]\.\d{1,3}\.\d{1,3})(?![\d.])/mi', $body, $m)) {
        return $m[1];
    }
    if (preg_match('/(?<![\d.])[245]\d\d[ -]([245]\.\d{1,3}\.\d{1,3})(?![\d.])/', $body, $m)) {
        return $m[1];
    }

    return '';
}

/**
 * Klassning. Hård: 5.1.0–5.1.6, 5.1.10 och 5.4.1 (adressen okänd). Mjuk: övriga 4.x.x samt 5.2.x, 5.3.x, 5.4.2+, 5.7.x.
 * Allt annat (t.ex. 5.1.7–5.1.9 avsändarfel, 5.5.x, 5.6.x) ger null: ingen händelse.
 */
function flow_studs_classify(string $code): ?string
{
    if (preg_match('/^([245])\.(\d{1,3})\.(\d{1,3})$/', $code, $m) !== 1) {
        return null;
    }
    [$c, $s, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    if ($c === 4) {
        return 'bounce_soft';
    }
    if ($c !== 5) {
        return null;
    }
    if ($s === 1 && ($d <= 6 || $d === 10)) {
        return 'bounce_hard';
    }
    if ($s === 4 && $d === 1) {
        return 'bounce_hard';
    }
    if ($s === 2 || $s === 3 || $s === 7 || ($s === 4 && $d >= 2)) {
        return 'bounce_soft';
    }

    return null;
}

/**
 * Känner igen en studs och plockar ut det som behövs. null = inget studsmejl (eller fördröjningsvarning, som ignoreras helt).
 * email är bara satt när den kommer ur en säker källa (Final-/Original-Recipient); candidates är reservvägar som kräver känd mottagare.
 *
 * @param array<string, mixed> $m Graph-meddelande: subject, from.emailAddress.address, body.content (text), internetMessageHeaders
 * @param list<string> $own våra egna avsändaradresser/aliaser (jämförs bort)
 * @return array{type:string,email:string,candidates:list<string>,code:string,orig_id:string,reason:string}|null
 */
function flow_studs_parse(array $m, array $own = []): ?array
{
    $own = array_map(static fn ($a): string => strtolower(trim((string) $a)), $own);
    $from = strtolower(trim((string) ($m['from']['emailAddress']['address'] ?? '')));
    $subject = (string) ($m['subject'] ?? '');
    $body = (string) ($m['body']['content'] ?? '');
    if (strlen($body) > 20000) {
        $body = substr($body, 0, 20000);
    }
    $isDaemon = (bool) preg_match('/^(mailer-daemon|postmaster|mail-daemon|mailerdaemon)@/i', $from) || str_contains($from, 'microsoftexchange');
    $isReport = false;
    foreach (is_array($m['internetMessageHeaders'] ?? null) ? $m['internetMessageHeaders'] : [] as $h) {
        $v = is_array($h) ? (string) ($h['value'] ?? '') : '';
        if (is_array($h) && strtolower((string) ($h['name'] ?? '')) === 'content-type' && preg_match('/multipart\/report/i', $v) && preg_match('/delivery-status/i', $v)) {
            $isReport = true;
        }
    }
    $subjectHit = (bool) preg_match('/undeliverable|delivery status notification|delivery has failed|returned mail|mail delivery (?:failed|subsystem)|failure notice|olevererbart|kunde inte levereras|kunde ej levereras/i', $subject);
    if (!$isReport && !($isDaemon && ($subjectHit || flow_studs_status($body) !== ''))) {
        return null;
    }
    // Fördröjningsvarningar ignoreras helt: Action: delayed, eller ämnesrad om fördröjning utan Action: failed.
    $action = preg_match('/^[ \t]*Action:[ \t]*(\w+)/mi', $body, $am) ? strtolower($am[1]) : '';
    if ($action !== '' && $action !== 'failed') {
        return null;
    }
    if ($action !== 'failed' && preg_match('/\bdelay(?:ed)?\b|\bförsenat\b|\bfördröj/i', $subject)) {
        return null;
    }
    $code = flow_studs_status($body);
    $type = $code !== '' ? flow_studs_classify($code) : null;
    if ($type === null) {
        return null;
    }
    $isOwn = static fn (string $a): bool => $a === '' || $a === $from || in_array($a, $own, true) || (bool) preg_match('/^(mailer-daemon|postmaster)@/', $a);
    $addrRe = '[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}';
    $scan = preg_replace('/\b(?:Message-ID|References|In-Reply-To)\b:[^\n]*/i', '', $body) ?? $body; // id:n liknar adresser
    $email = '';
    if (preg_match('/\b(?:Final|Original)-Recipient:[ \t]*rfc822;[ \t]*<?(' . $addrRe . ')/i', $body, $mm)) {
        $c = flow_utskick_email($mm[1]);
        $email = $isOwn($c) ? '' : $c;
    }
    $candidates = [];
    if (preg_match_all('/\b(?:message to|delivered to|deliver to|recipient)\b[^\n@]{0,20}?<?(' . $addrRe . ')/i', $scan, $all)) {
        foreach ($all[1] as $cand) {
            $candidates[] = flow_utskick_email($cand);
        }
    }
    if (preg_match_all('/' . $addrRe . '/', $scan, $all)) {
        foreach ($all[0] as $cand) {
            $candidates[] = flow_utskick_email($cand);
        }
    }
    $candidates = array_values(array_unique(array_filter($candidates, static fn (string $a): bool => !$isOwn($a))));
    $origId = preg_match('/\bMessage-ID:[ \t]*(<[^>\s]{3,190}>)/i', $body, $mm) ? $mm[1] : '';
    if ($email === '' && $candidates === []) {
        return null;
    }

    return ['type' => $type, 'email' => $email, 'candidates' => $candidates, 'code' => $code, 'orig_id' => $origId, 'reason' => 'dsn ' . $code];
}

/** @return array{email:string,campaign_id:int,recipient_id:int}|null */
function flow_studs_recipient_by_orig(PDO $pdo, string $origId): ?array
{
    foreach (array_unique([$origId, trim($origId, '<>')]) as $id) {
        if ($id === '') {
            continue;
        }
        $st = $pdo->prepare('SELECT id, campaign_id, email FROM newsletter_recipients WHERE tenant_id = ? AND provider_message_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([flow_tenant_param(), substr($id, 0, 191)]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($r)) {
            return ['email' => flow_utskick_email((string) $r['email']), 'campaign_id' => (int) $r['campaign_id'], 'recipient_id' => (int) $r['id']];
        }
    }

    return null;
}

/**
 * Det utgående meddelandets faktiska mottagare (to och cc på raden i inkorg_messages, id = Message-ID). Bara UTGÅENDE rader räknas:
 * avsändaren (from_addr) är en av våra egna lådor, raden är ingen anteckning och källan (row_json.source) är «outbound-…» (sätts av
 * flow_outbound_record/nytt_arende, aldrig av intaget). En inkommande rad med samma id ger null. null = ingen utgående rad hos tenanten.
 *
 * @param list<string> $own våra egna lådor (gemener)
 * @return list<string>|null
 */
function flow_studs_inkorg_recipients(PDO $pdo, string $origId, array $own): ?array
{
    if (!function_exists('flow_inkorg_get')) {
        return null;
    }
    foreach (array_unique([$origId, trim($origId, '<>')]) as $id) {
        if ($id === '') {
            continue;
        }
        try {
            $row = flow_inkorg_get($id); // Inkorgens befintliga läsfunktion, ingen egen SQL (tenant-scopad)
        } catch (Throwable) {
            return null; // tabellen saknas hos kunden: ingen träff
        }
        if (!is_array($row)) {
            continue;
        }
        $from = mb_strtolower(trim((string) ($row['from'] ?? '')), 'UTF-8');
        $ownLower = array_map('strtolower', $own);
        if (flow_inkorg_row_is_note($row) || !in_array($from, $ownLower, true) || !str_starts_with((string) ($row['source'] ?? ''), 'outbound')) {
            return null; // inkommande rad, anteckning eller okänd källa: aldrig underlag för spärr
        }
        $text = json_encode([$row['to'] ?? '', $row['cc'] ?? '']);
        preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', (string) $text, $m);

        return array_values(array_unique(array_map('flow_utskick_email', $m[0])));
    }

    return null;
}

/**
 * Kopplar studsen till något tenanten skickat. null = ingen koppling: logga bara, spärra inte.
 * Spärr kräver träff på ursprungligt Message-ID (kampanj: newsletter_recipients.provider_message_id, enskilt mejl: Inkorgens utgående
 * meddelande) PLUS att den studsande adressen är just det meddelandets mottagare. Finns en säker Final-/Original-Recipient testas bara den;
 * reservvägarna (candidates) används bara när den saknas. Utan Message-ID eller vid miss: ingen reservväg.
 *
 * Kandidatvägen (ingen säker Final-/Original-Recipient) mot ett utgående mejl: spärra bara om exakt EN av meddelandets mottagare nämns
 * bland kandidaterna, eller om meddelandet har exakt en mottagare; annars bara logg.
 *
 * @param array{type:string,email:string,candidates:list<string>,code:string,orig_id:string,reason:string} $p
 * @param list<string> $own våra egna lådor
 * @return array{email:string,campaign_id:int,recipient_id:int}|null
 */
function flow_studs_resolve(PDO $pdo, array $p, array $own = []): ?array
{
    if ($p['orig_id'] === '') {
        return null;
    }
    $addrs = $p['email'] !== '' ? [$p['email']] : $p['candidates'];
    $byOrig = flow_studs_recipient_by_orig($pdo, $p['orig_id']);
    if ($byOrig !== null) {
        return in_array($byOrig['email'], $addrs, true) ? $byOrig : null;
    }
    $rcpts = flow_studs_inkorg_recipients($pdo, $p['orig_id'], $own);
    if ($rcpts === null || $rcpts === []) {
        return null;
    }
    if ($p['email'] !== '') {
        return in_array($p['email'], $rcpts, true) ? ['email' => $p['email'], 'campaign_id' => 0, 'recipient_id' => 0] : null;
    }
    $hits = array_values(array_intersect($rcpts, $p['candidates']));
    if (count($hits) === 1) {
        return ['email' => $hits[0], 'campaign_id' => 0, 'recipient_id' => 0];
    }
    if (count($rcpts) === 1 && $hits === []) {
        return ['email' => $rcpts[0], 'campaign_id' => 0, 'recipient_id' => 0]; // meddelandet har exakt en mottagare
    }

    return null;
}

/**
 * Dedupnyckel per (orig_id, adress, typ). true = redan räknad inom fönstret. Annars stämplas den (i samma transaktion som intaget).
 */
function flow_studs_dedup(PDO $pdo, string $origId, string $email, string $type, int $now): bool
{
    $key = 'd:' . hash('sha256', $origId . '|' . $email . '|' . $type); // adressen alltid med, även när orig_id finns
    $window = FLOW_STUDS_DEDUP_SEC;
    $st = $pdo->prepare('SELECT seen_at FROM utskick_bounce_seen WHERE tenant_id = ? AND msg_key = ?');
    $st->execute([flow_tenant_param(), $key]);
    $last = $st->fetchColumn();
    if (is_string($last)) {
        $t = strtotime($last . ' UTC');
        if ($t !== false && $now - $t < $window) {
            return true;
        }
        $pdo->prepare('UPDATE utskick_bounce_seen SET seen_at = ? WHERE tenant_id = ? AND msg_key = ?')->execute([gmdate('Y-m-d H:i:s', $now), flow_tenant_param(), $key]);

        return false;
    }
    flow_studs_claim($pdo, $key, $now);

    return false;
}

/** Serverside-filter, medvetet enkelt (undviker InefficientFilter): tid + studsavsändare. Resten (ämne, rapport) filtreras i PHP (flow_studs_parse). */
function flow_studs_filter(int $now): string
{
    $since = gmdate('Y-m-d\TH:i:s\Z', $now - FLOW_STUDS_GRAPH_WINDOW_SEC);
    $from = ["startswith(from/emailAddress/address,'mailer-daemon')", "startswith(from/emailAddress/address,'postmaster')", "startswith(from/emailAddress/address,'microsoftexchange')"];

    return 'receivedDateTime ge ' . $since . ' and (' . implode(' or ', $from) . ')';
}

/**
 * Läser en brevlåda och matar in studsar. Returnerar antal nya studsar som räknats, -1 när Graph föll (försöket stämplas, backoff) eller -2 när tidsgränsen avbröt (ingen stämpel, tas nästa tick).
 *
 * @param list<string> $own
 */
function flow_studs_poll_box(PDO $pdo, string $box, int $now, float $deadline, array $own = []): int
{
    $own = array_merge($own, [$box]);
    $path = 'users/' . rawurlencode($box) . '/mailFolders/inbox/messages?$filter=' . rawurlencode(flow_studs_filter($now))
        . '&$top=' . FLOW_STUDS_GRAPH_TOP
        . '&$select=' . rawurlencode('id,internetMessageId,subject,from,receivedDateTime,body,internetMessageHeaders');
    $count = 0;
    for ($page = 0; $page < FLOW_STUDS_GRAPH_PAGES && $path !== ''; $page++) {
        if (microtime(true) >= $deadline) {
            return -2;
        }
        $r = flow_graph_api('GET', $path, null, ['Prefer: outlook.body-content-type="text"']);
        if ((int) ($r['code'] ?? 0) !== 200 || !is_array($r['body']['value'] ?? null)) {
            return -1; // Graph-fel: varvet räknas inte som lyckat
        }
        foreach ($r['body']['value'] as $m) {
            if (!is_array($m)) {
                continue;
            }
            if (microtime(true) >= $deadline) {
                return -2; // avbrutet av tidsgränsen: resten tas nästa tick
            }
            $count += flow_studs_handle($pdo, $m, $own, $now) ? 1 : 0;
        }
        $path = (string) ($r['body']['@odata.nextLink'] ?? '');
    }

    return $count;
}

/** Finns händelsen redan för just det här utskicket (t.ex. webhooken var först)? Då är den räknad, inget omförsök. */
function flow_studs_event_exists(PDO $pdo, string $email, string $type, string $origId): bool
{
    $st = $pdo->prepare('SELECT 1 FROM mail_events WHERE tenant_id = ? AND email = ? AND event_type = ? AND provider_message_id = ? LIMIT 1');
    $st->execute([flow_tenant_param(), $email, substr($type, 0, 20), substr($origId, 0, 191)]);

    return $st->fetchColumn() !== false;
}

/**
 * Säkrar utskickstabellerna FÖRE transaktionen (en gång per kund och process). Kedjan flow_utskick_ingest_event → flow_utskick_event /
 * flow_utskick_suppress / flow_tenant_upsert kör ingen DDL i en pågående transaktion (suppress hoppar över ensure när den pågår).
 */
function flow_studs_prepare(PDO $pdo): void
{
    static $done = [];
    $k = flow_tenant_param();
    if (isset($done[$k]) || !function_exists('flow_ensure_utskick_tables')) {
        return;
    }
    if (!function_exists('flow_schema_ddl_allowed') || flow_schema_ddl_allowed()) {
        flow_ensure_utskick_tables($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    }
    $done[$k] = true;
}

function flow_studs_event_count(PDO $pdo, string $email, string $type): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM mail_events WHERE tenant_id = ? AND email = ? AND event_type = ?');
    $st->execute([flow_tenant_param(), $email, substr($type, 0, 20)]);

    return (int) $st->fetchColumn();
}

/** Butikens aktuella anslutning (Graph-anropet kan ha släppt den tickens), annars den givna. */
function flow_studs_pdo(PDO $fallback): PDO
{
    try {
        return function_exists('flow_store') ? flow_store()->pdo() : $fallback;
    } catch (Throwable) {
        return $fallback;
    }
}

/** Ett meddelande: igenkänning, koppling, dedup och intag i en transaktion. true = en ny studs räknades. */
function flow_studs_handle(PDO $pdo, array $m, array $ownAddr, int $now): bool
{
    $p = flow_studs_parse($m, $ownAddr);
    if ($p === null) {
        return false;
    }
    $key = trim((string) ($m['internetMessageId'] ?? ''));
    $key = $key !== '' ? $key : 'g:' . (string) ($m['id'] ?? '');
    if ($key === 'g:') {
        return false;
    }
    $recv = strtotime((string) ($m['receivedDateTime'] ?? ''));
    $at = gmdate('Y-m-d H:i:s', $recv !== false ? $recv : $now);
    $counted = false;
    // Graph-anropet släpper anslutningen (flow_pdo_release_if_idle): ta butikens aktuella, samma som spärrlogiken (flow_utskick_suppress) använder.
    $pdo = flow_studs_pdo($pdo);
    flow_studs_prepare($pdo); // all DDL före begin
    $own = !$pdo->inTransaction();
    try {
        if ($own) {
            $pdo->beginTransaction();
        }
        if (flow_studs_claim($pdo, $key, $now)) { // annars: samma mejl räknat förut
            $link = flow_studs_resolve($pdo, $p, $ownAddr);
            if ($link === null) {
                error_log('studs_graph okopplad'); // förfalskad eller okänd studs: loggas, spärrar inget (claim behålls, inget omförsök)
            } elseif (!flow_studs_dedup($pdo, $p['orig_id'], $link['email'], $p['type'], $now)) {
                // flow_utskick_event sväljer sina undantag: räkna händelserna före och efter, saknas den rullas allt tillbaka.
                $before = flow_studs_event_count($pdo, $link['email'], $p['type']);
                flow_utskick_ingest_event($pdo, [
                    'type' => $p['type'],
                    'email' => $link['email'],
                    'provider_message_id' => $p['orig_id'],
                    'campaign_id' => $link['campaign_id'],
                    'recipient_id' => $link['recipient_id'],
                    'at' => $at,
                    'raw_reason' => $p['reason'],
                ]);
                if (flow_studs_event_count($pdo, $link['email'], $p['type']) <= $before && !flow_studs_event_exists($pdo, $link['email'], $p['type'], $p['orig_id'])) {
                    throw new RuntimeException('händelsen skrevs inte'); // saknas och fanns inte förut: försök igen nästa varv
                }
                $counted = true;
            }
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack(); // allt rullas tillbaka: studsen försöks igen nästa varv, inget tappat och inget dubbelräknat
        }
        error_log('studs_graph intag ' . $e::class . ' ' . (string) $e->getCode()); // bara klass och kod

        return false;
    }

    return $counted;
}

/**
 * Tabellen finns? Annars skapas den bara om schema_ddl tillåter (flow_ensure_utskick_tables, samma väg som övriga utskickstabeller);
 * migreringen skapar den normalt före första varvet. Skapas den inte hoppas varvet över tyst. Körs före varje transaktion
 * (spärrlogiken gör ingen DDL i en pågående transaktion).
 */
function flow_studs_schema(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1 FROM utskick_bounce_seen WHERE 1 = 0');

        return true;
    } catch (Throwable) {
    }
    try {
        if (function_exists('flow_schema_ddl_allowed') && !flow_schema_ddl_allowed()) {
            return false;
        }
        flow_ensure_utskick_tables($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
        $pdo->query('SELECT 1 FROM utskick_bounce_seen WHERE 1 = 0');

        return true;
    } catch (Throwable $e) {
        error_log('studs_graph schema ' . $e::class . ' ' . (string) $e->getCode());

        return false;
    }
}

/** Avsändarlådorna (flow_graph_mailboxes), aldrig kopplade personliga konton (flow_graph_poll_mailboxes). adress => true */
function flow_studs_boxes(): array
{
    $boxes = [];
    foreach (flow_graph_mailboxes() as $addr) {
        $addr = strtolower(trim((string) $addr));
        if ($addr !== '' && str_contains($addr, '@')) {
            $boxes[$addr] = true;
        }
    }

    return $boxes;
}

/**
 * Tickjobbet. Aktiva kundens egna Graph-nycklar och avsändarlådor. Saknas nycklarna: skipped=ej_konfigurerad, inget HTTP.
 *
 * @return array<string, mixed>
 */
function flow_studs_graph_tick(PDO $pdo, float $deadline, ?int $now = null): array
{
    $now ??= time();
    try {
        if (!function_exists('flow_graph_configured') || !flow_graph_configured()) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'ej_konfigurerad'];
        }
        if (!flow_studs_schema($pdo)) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'schema'];
        }
        $own = array_keys(flow_studs_boxes());
        $count = 0;
        $ran = 0;
        foreach ($own as $box) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if (!flow_studs_due($pdo, $now, $box)) {
                continue; // försökt för mindre än 10 minuter sedan (lyckat eller inte)
            }
            $ran++;
            $n = flow_studs_poll_box($pdo, $box, $now, $deadline, $own);
            if ($n >= 0) {
                $count += $n;
            }
            if ($n !== -2) {
                flow_studs_mark($pdo, $now, $box); // även vid Graph-fel: backoff per låda
            }
        }
        if ($ran === 0 && $own !== []) {
            return ['ok' => true, 'count' => 0, 'skipped' => 'ej_dags'];
        }

        return ['ok' => true, 'count' => $count];
    } catch (Throwable $e) {
        error_log('studs_graph ' . $e::class . ' ' . (string) $e->getCode());

        return ['ok' => true, 'count' => 0, 'error' => 'fel'];
    }
}
