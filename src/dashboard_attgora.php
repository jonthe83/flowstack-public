<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dashboard_stats.php';
require_once __DIR__ . '/dashboard_attgora_egna.php';
require_once __DIR__ . '/dashboard_attgora_tilldela.php';
require_once __DIR__ . '/dashboard_attgora_kalender.php';
require_once __DIR__ . '/dashboard_attgora_affarer.php';
require_once __DIR__ . '/dashboard_attgora_esign.php';
require_once __DIR__ . '/dashboard_attgora_kontakt.php';

/**
 * Att göra: data till p=oversikt (steg 2-3 i PLAN.md). Inkluderas bara av src/dashboard.php (grinden)
 * (tests/dashboard_attgora_test.php bevisar det). Ingen HTML, inga skrivningar, inga nätanrop, inga nya tabeller.
 *
 * Källregister: en rad i dashboard_attgora_sources() per källa (Kalender, CRM, Kontakter läggs till så).
 * Varje källa får samma $ctx (bygger dashboard_attgora_ctx) och ger ['items' => list<item>, 'more' => bool, 'more_url' => string].
 * Tenant kommer enbart ur den befintliga mekanismen (flow_tenant_param() i frågorna), aldrig ur requesten.
 * $_GET läses aldrig: de gamla filterbyggarna (flow_reminder_view, flow_inkorg_view_request_filter m.fl.) anropas inte.
 *
 * Item: key, src (källnyckel), src_label, group (late|today|upcoming), title, sub, when (visningstid), at (sorteringsnyckel
 * «Y-m-d H:i:s», lokal tid) och actions: toggle {action,id,done}, snooze {action,id,by[]}, link {href,label}.
 *
 * «Påminnelser Idag» = den inloggades egna påminnelser i vyn Idag (öppna med förfallotid <= nu), samma urval som
 * p=reminders&v=today med förvalet «Mina» och taggvalet «utan tagg» (flow_reminder_tag_filter() utan ?tag=). Datum före idag = Försenat, annars Idag. Okänd person = inga påminnelser.
 * Egna: meta (sträng «Tilldelad Sara Lind · ↻ Varje månad den 18:e»), assignee {id,name,done} och rep_label när de finns; öppen, icke återkommande uppgift
 * har åtgärden {kind: assign, action: attgora.assign, id, current: <person-id|''>, colleagues: [{id,name,email}]} (bara med känd identitet).
 * Tilldelade till mig (src tilldelade_mig, src_label «Egen uppgift»): sub «Tilldelad av <namn> · igår 16:20», meta «Från <namn>», toggle attgora.in_done med id «<by>|<id>».
 * Kalender: se dashboard_attgora_kalender.php (src kalender).
 * collect returnerar även suggestions (förslag till «Fångat från kalendern») och counts {alla, egna, inkorg, kalender, tilldelat_mig, tilldelat_andra, affarer}.
 * Min dag = grupperna late och today: allt försenat och dagens rader från alla källor, plus egna uppgifter med my_day = idag (även om datumet är senare).
 * Egna uppgifter har star (bool). Fältet kund är radens kundnamn när källan har ett; det styr bara den valbara grupperingen per kund (dashboard_attgora_by_customer).
 * E-signering: se dashboard_attgora_esign.php (src esign).
 * Affärer: se dashboard_attgora_affarer.php (src affarer). Rader med kontakt får item.contact {id, phone, company} (dashboard_attgora_kontakt.php, en batch) för knapparna Svara, Boka, Ring.
 * Ångra-parametern klart: egen:<id> (även återkommande; vyn visar «Nästa gång: <dag>» när uppgiften har prev och är öppen, se dashboard_attgora_egna_next_text),
 * inkorg:<id>, kal:<bokningsid>, in:<by>|<id>, tilld:<id> (ångra tilldelning = ta bort den; texten «… är tilldelad <namn>» ur uppgiftens assignee).
 * Inkorg: Mina och Otilldelade ur Att göra-kön. Senaste mejl äldre än 2 dygn = Försenat, annars Idag (Chefen 10/12).
 */

const DASHBOARD_ATTGORA_REMINDERS_LIMIT = 30;
const DASHBOARD_ATTGORA_INKORG_LIMIT = 10;
const DASHBOARD_ATTGORA_INKORG_LATE_SECONDS = 2 * 86400;

/** Inkorgstråden om Inkorg är på, tråden finns hos kunden och hör till valt bolag (fail-closed: okänt bolag nekas), annars null. */
function dashboard_attgora_post_thread(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '' || strlen($tid) > 300 || preg_match('/[\x00-\x1f]/', $tid) === 1
        || (function_exists('flow_app_module_on') && !flow_app_module_on('inkorg'))) {
        return null;
    }
    require_once __DIR__ . '/inkorg.php'; // Inkorgens trådfunktioner laddas lat i en riktig begäran
    $one = flow_inkorg_thread_one($tid); // tenantens egna trådar
    if (!is_array($one) || (string) ($one['id'] ?? '') !== $tid) {
        return null;
    }
    $mine = function_exists('flow_selected_company') ? flow_selected_company() : '';
    $co = flow_inkorg_thread_company_of($tid);
    if ($mine !== '' && $co !== $mine) {
        return null;
    }
    // Som Inkorgens egen kontroll (flow_inkorg_require_thread_company): bolag utanför användarens egna nekas.
    if ($co !== '' && function_exists('flow_actor_companies') && flow_actor_companies() !== null && function_exists('flow_company_allowed') && !flow_company_allowed($co)) {
        return null;
    }

    return $one;
}

/**
 * Registret: källnyckel => modul (flow_app_module_on), etikett, hämtare callable(array $ctx): array.
 *
 * @return array<string, array{module:string, label:string, fetch:callable}>
 */
function dashboard_attgora_sources(): array
{
    return [
        'egna' => ['module' => '', 'label' => 'Egen uppgift', 'fetch' => 'dashboard_attgora_from_egna'],
        'reminders' => ['module' => 'reminders', 'label' => flow_reminders_app_name(), 'fetch' => 'dashboard_attgora_from_reminders'],
        'inkorg_mina' => ['module' => 'inkorg', 'label' => 'Inkorg', 'fetch' => static fn (array $ctx): array => dashboard_attgora_from_inkorg($ctx, 'mig')],
        'inkorg_otilldelade' => ['module' => 'inkorg', 'label' => 'Inkorg', 'fetch' => static fn (array $ctx): array => dashboard_attgora_from_inkorg($ctx, 'otilldelad')],
        'inkorg_parkerade' => ['module' => 'inkorg', 'label' => 'Inkorg', 'fetch' => 'dashboard_attgora_from_inkorg_parked'],
        'kalender' => ['module' => 'bookings', 'label' => 'Kalender', 'fetch' => 'dashboard_attgora_from_kalender'],
        'tilldelade_mig' => ['module' => '', 'label' => 'Egen uppgift', 'fetch' => 'dashboard_attgora_from_tilldelade'],
        'affarer' => ['module' => '', 'label' => 'Affärer', 'fetch' => 'dashboard_attgora_from_affarer'], // grindas av flow_deals_enabled() i källan
        'esign' => ['module' => 'fullmakter', 'label' => 'E-signering', 'fetch' => 'dashboard_attgora_from_esign'],
    ];
}

/** Kör $fn med tom $_GET (så ingen gammal hjälpare kan läsa adressen) och återställer den. */
function dashboard_attgora_without_get(callable $fn): mixed
{
    $saved = $_GET;
    $_GET = [];
    try {
        return $fn();
    } finally {
        $_GET = $saved;
    }
}

/** Sorteringsnyckel «Y-m-d H:i:s» i lokal tid ur en tidsträng (lokal eller med tidszon), annars ''. */
function dashboard_attgora_at(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    $tz = new DateTimeZone(date_default_timezone_get());
    try {
        return (new DateTimeImmutable($raw, $tz))->setTimezone($tz)->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return '';
    }
}

/** Visningstid som i mockupen: idag = klockslag (eller «idag» utan tid), igår, i förrgår, annars d/m. @param bool $clock sant om $at har ett riktigt klockslag */
function dashboard_attgora_when(string $at, DateTimeImmutable $now, bool $clock): string
{
    if ($at === '') {
        return '';
    }
    $day = new DateTimeImmutable(substr($at, 0, 10), $now->getTimezone());
    $days = (int) $day->diff(new DateTimeImmutable($now->format('Y-m-d'), $now->getTimezone()))->format('%r%a');
    if ($days === 0) {
        return $clock ? substr($at, 11, 5) : 'idag';
    }

    return $days === 1 ? 'igår' : ($days === 2 ? 'i förrgår' : $day->format('j/n'));
}

/**
 * Samma underlag till alla källor. Personen och bolaget kommer från inloggning och session, inte från adressen.
 *
 * @return array<string, mixed>
 */
function dashboard_attgora_ctx(?DateTimeImmutable $now = null): array
{
    $store = function_exists('flow_store') ? flow_store() : null;

    return [
        'store' => $store instanceof FlowPdoStore ? $store : null,
        'pdo' => dashboard_pdo(),
        'now' => $now ?? new DateTimeImmutable('now', new DateTimeZone(date_default_timezone_get())),
        'me_id' => dashboard_attgora_without_get(static fn (): string => function_exists('flow_egna_me_id') ? flow_egna_me_id() : ''),
        // Mina-namnet som Påminnelser skriver det; saknas personen i registret gäller den inloggades eget namn (säker identitet).
        'me_name' => dashboard_attgora_without_get(static function (): ?string {
            $name = function_exists('flow_reminder_mina_me_name') ? flow_reminder_mina_me_name() : null;
            $own = function_exists('flow_egna_person') ? trim((string) (flow_egna_person()['name'] ?? '')) : '';

            return $name ?? ($own !== '' ? $own : null);
        }),
        'company' => dashboard_attgora_without_get(static fn (): string => function_exists('flow_selected_company') ? flow_selected_company() : ''),
    ];
}

/**
 * Påminnelser Idag (Försenat + Idag) för den inloggade. Tenant via flow_tenant_param() i SQL:en.
 * Vi läser id och rader med flow_reminders_sql_page_ids/rows_for_ids (LIMIT i SQL), inte via flow_reminders_sql_pack
 * (den skriver räknecache). Adress och kontakt slås inte upp: undertexten är radens egna fält.
 *
 * @param array<string, mixed> $ctx
 * @return array{items:list<array<string,mixed>>, more:bool, more_url:string}
 */
function dashboard_attgora_from_reminders(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => flow_url('index.php?p=reminders&v=today')];
    $store = $ctx['store'] ?? null;
    $me = trim((string) ($ctx['me_name'] ?? ''));
    if (!$store instanceof FlowPdoStore || $me === '') {
        return $out;
    }
    require_once __DIR__ . '/reminders.php';
    try {
        $now = $ctx['now'];
        $today = $now->format('Y-m-d');
        $ids = flow_reminders_sql_page_ids($store, (string) $ctx['company'], $me, 'today', ['mode' => 'none', 'tag' => null], 0, DASHBOARD_ATTGORA_REMINDERS_LIMIT + 1, $today, $now->format('Y-m-d H:i:s'));
        $out['more'] = count($ids) > DASHBOARD_ATTGORA_REMINDERS_LIMIT;
        $rows = flow_reminders_sql_rows_for_ids($store, array_slice($ids, 0, DASHBOARD_ATTGORA_REMINDERS_LIMIT));
    } catch (Throwable) {
        return $out;
    }
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $due = trim((string) ($row['due_at'] ?? ''));
        if ($id <= 0 || $due === '' || !empty($row['completed_at'])) {
            continue;
        }
        $place = array_filter([trim((string) ($row['address'] ?? '')), trim((string) ($row['ort'] ?? '')), trim((string) ($row['customer_name'] ?? ''))], static fn (string $s): bool => $s !== '');
        $out['items'][] = [
            'key' => 'reminders:' . $id,
            'kund' => trim((string) ($row['customer_name'] ?? '')),
            'contact_id' => trim((string) ($row['contact_id'] ?? '')),
            'src' => 'reminders',
            'src_label' => flow_reminders_app_name(),
            'group' => substr($due, 0, 10) < $today ? 'late' : 'today',
            'title' => trim((string) ($row['title'] ?? '')),
            'sub' => implode(', ', array_unique($place)),
            'when' => dashboard_attgora_when(dashboard_attgora_at($due), $now, flow_due_has_clock($due)),
            'at' => dashboard_attgora_at($due),
            'actions' => [
                ['kind' => 'toggle', 'action' => 'reminder.toggle', 'id' => $id, 'done' => 1],
                ['kind' => 'snooze', 'action' => 'reminder.snooze', 'id' => $id, 'by' => ['2h', '2d', '1w']],
            ],
        ];
    }

    return $out;
}

/**
 * Inkorgens Att göra, kön $ansvarig ('mig' = Mina, 'otilldelad'). Planen byggs direkt med flow_inkorg_view_plan
 * (som flow_inkorg_view_queue_plans), aldrig via filterbyggarna som läser $_GET (ansvarig, alder, typ, q).
 * Högst 10 per kö; en rad till hämtas för att veta om det finns fler.
 *
 * @param array<string, mixed> $ctx
 * @return array{items:list<array<string,mixed>>, more:bool, more_url:string}
 */
function dashboard_attgora_from_inkorg(array $ctx, string $ansvarig, string $view = 'att-gora'): array
{
    $mine = $ansvarig === 'mig';
    $parked = $view === 'vantar';
    $out = ['items' => [], 'more' => false, 'more_url' => flow_url('index.php?' . http_build_query(['p' => 'inkorg', 'view' => 'att-gora', 'ansvarig' => $ansvarig]))];
    $pdo = $ctx['pdo'] ?? null;
    $me = (string) ($ctx['me_id'] ?? '');
    if (!$pdo instanceof PDO || ($mine && $me === '')) {
        return $out;
    }
    require_once __DIR__ . '/inkorg_store.php'; // FlowPdoInkorgStore: sidmoduler laddas lat i en riktig begäran
    require_once __DIR__ . '/inkorg_view_logic.php';
    $now = $ctx['now'];
    // Resultatcachen i idsViewPlan köar en skrivning vid sidslut: stängs av här (och återställs) så källan inte skriver.
    $off = $GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL'] ?? null;
    $GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL'] = time() + 60;
    try {
        $store = new FlowPdoInkorgStore($pdo);
        $plan = flow_inkorg_view_plan($view, ['ansvarig' => $ansvarig, 'company' => (string) $ctx['company'], 'me' => $me], $now->getTimestamp());
        $ids = $store->idsViewPlan($plan, DASHBOARD_ATTGORA_INKORG_LIMIT + 1, 0);
        $out['more'] = count($ids) > DASHBOARD_ATTGORA_INKORG_LIMIT;
        $rows = $store->listRowsByIds(array_slice($ids, 0, DASHBOARD_ATTGORA_INKORG_LIMIT));
    } catch (Throwable) {
        return $out;
    } finally {
        if ($off === null) {
            unset($GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL']);
        } else {
            $GLOBALS['_FLOW_IX_RESULT_OFF_UNTIL'] = $off;
        }
    }
    $lateBefore = $now->getTimestamp() - DASHBOARD_ATTGORA_INKORG_LATE_SECONDS;
    // Ärenden som kom tillbaka av «Påminn mig om inget svar»: ett svep, bara läsning (sopningen sker på Inkorgen, Att göra och Översikten).
    $paminFired = [];
    try {
        $paminFired = function_exists('flow_inkorg_pamin_fired_for') ? flow_inkorg_pamin_fired_for(array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $rows), $now->getTimestamp()) : [];
    } catch (Throwable) {
        $paminFired = [];
    }
    foreach ($rows as $row) {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $first = is_array($row['first'] ?? null) ? $row['first'] : [];
        $last = is_array($row['last'] ?? null) ? $row['last'] : [];
        $at = dashboard_attgora_at((string) ($last['received_at'] ?? $row['updated_at'] ?? ''));
        $ts = $at !== '' ? (int) strtotime($at) : 0;
        $from = trim((string) ($last['from_name'] ?? $last['from'] ?? $row['customer_name'] ?? $row['customer_email'] ?? ''));
        $count = (int) ($row['message_count'] ?? 0);
        $day = '';
        if ($parked) { // Parkerad: bara med datum, och hör hemma i Kommande
            $until = trim((string) ($row['park_until'] ?? $row['waiting_until'] ?? '')); // som flow_inkorg_park_until, utan att ladda hela Inkorgen
            $ts = $until !== '' ? strtotime($until) : false;
            if ($ts === false) {
                continue;
            }
            $day = (new DateTimeImmutable('@' . $ts))->setTimezone($now->getTimezone())->format('Y-m-d');
        }
        $actions = [['kind' => 'link', 'href' => flow_url('index.php?' . http_build_query(['p' => 'inkorg', 'id' => $id])), 'label' => 'Öppna']];
        if (!$parked) {
            array_unshift($actions, ['kind' => 'toggle', 'action' => 'attgora.inkorg_done', 'id' => $id, 'done' => 1], ['kind' => 'snooze', 'action' => 'attgora.inkorg_snooze', 'id' => $id, 'by' => ['2h', '1d', '1w']]);
        }
        $out['items'][] = [
            'key' => 'inkorg:' . $id,
            'kund' => trim((string) ($row['customer_name'] ?? '')) ?: $from,
            'contact_id' => trim((string) ($row['contact_id'] ?? '')),
            'src' => 'inkorg',
            'src_label' => 'Inkorg',
            'group' => $parked ? 'upcoming' : ($ts > 0 && $ts < $lateBefore ? 'late' : 'today'), // utan känd tid hellre Idag än Försenat
            'title' => trim((string) ($row['subject'] ?? $first['subject'] ?? $last['subject'] ?? '')),
            'sub' => implode(' · ', array_filter([$paminFired[$id] ?? '', $parked ? 'Skjutet upp till ' . dashboard_attgora_day_label($day) : '', $from, $mine ? 'Mina' : 'Otilldelad', $count > 1 ? $count . ' mejl' : ''], static fn (string $s): bool => $s !== '')),
            'when' => $parked ? dashboard_attgora_day_label($day) : dashboard_attgora_when($at, $now, false),
            'at' => $parked ? $day . ' 00:00:00' : $at,
            'day' => $day,
            'actions' => $actions,
        ];
    }

    return $out;
}

/** Parkerade Inkorgsärenden (waiting_*, datum ej passerat) för Mina och Otilldelade, till Kommande. Tak 10 per kö. */
function dashboard_attgora_from_inkorg_parked(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => flow_url('index.php?' . http_build_query(['p' => 'inkorg', 'view' => 'vantar']))];
    foreach (['mig', 'otilldelad'] as $who) {
        $got = dashboard_attgora_from_inkorg($ctx, $who, 'vantar');
        $out['items'] = array_merge($out['items'], $got['items']);
        $out['more'] = $out['more'] || $got['more'];
    }

    return $out;
}

/** «tors 17 dec» ur «Y-m-d». */
function dashboard_attgora_day_label(string $day): string
{
    $ts = strtotime($day . ' 12:00:00');
    if ($ts === false) {
        return $day;
    }
    $dow = ['sön', 'mån', 'tis', 'ons', 'tors', 'fre', 'lör'][(int) date('w', $ts)];
    $mon = ['jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'][(int) date('n', $ts) - 1];

    return $dow . ' ' . (int) date('j', $ts) . ' ' . $mon;
}

/**
 * Egna uppgifter (öppna): datum före idag = Försenat, idag = Idag, senare = Kommande (med day).
 *
 * @param array<string, mixed> $ctx
 * @return array{items:list<array<string,mixed>>, more:bool, more_url:string}
 */
function dashboard_attgora_from_egna(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => ''];
    $now = $ctx['now'];
    $today = $now->format('Y-m-d');
    $pdo = $ctx['pdo'] instanceof PDO ? $ctx['pdo'] : null;
    $colleagues = dashboard_attgora_tilldela_colleagues();
    $recipient = []; // mottagarens refar, en läsning per mottagare
    foreach (dashboard_attgora_egna_load($pdo) as $it) {
        if ($it['done_at'] !== '') {
            continue;
        }
        $day = substr($it['due'], 0, 10);
        $clock = strlen($it['due']) > 10;
        $at = $day . ' ' . ($clock ? substr($it['due'], 11, 5) . ':00' : '00:00:00');
        $inDay = $day > $today && ($it['my_day'] ?? '') === $today; // tillagd i Min dag i förväg
        $meta = $inDay ? ['Tillagd i Min dag'] : [];
        $assignee = null;
        if (isset($it['assignee'])) {
            $rid = $it['assignee']['id'];
            $recipient[$rid] ??= $pdo instanceof PDO ? dashboard_attgora_tilldela_recipient_refs($rid, $pdo) : [];
            $doneAt = '';
            foreach ($recipient[$rid] as $r) {
                if ($r['id'] === $it['id']) {
                    $doneAt = $r['done_at'];
                }
            }
            $assignee = ['id' => $rid, 'name' => $it['assignee']['name'], 'done' => $doneAt !== ''];
            $meta[] = ($doneAt !== '' ? 'Klar hos ' : 'Tilldelad ') . $it['assignee']['name'];
        }
        $repLabel = isset($it['rep']) ? dashboard_attgora_rep_label($it['rep']) : '';
        if ($repLabel !== '') {
            $meta[] = '↻ ' . $repLabel;
        }
        $star = !empty($it['star']);
        $actions = [
            ['kind' => 'toggle', 'action' => 'attgora.done', 'id' => $it['id'], 'done' => 1],
            ['kind' => 'snooze', 'action' => 'attgora.snooze', 'id' => $it['id'], 'by' => ['2h', '1d', '1w']],
            ['kind' => 'star', 'action' => 'attgora.star', 'id' => $it['id'], 'on' => $star ? 0 : 1],
        ];
        if ($day > $today) { // försenade och dagens uppgifter ligger redan i Min dag
            $actions[] = ['kind' => 'my_day', 'action' => 'attgora.my_day', 'id' => $it['id'], 'on' => $inDay ? 0 : 1];
        }
        if (!isset($it['rep']) && $colleagues !== []) {
            $actions[] = ['kind' => 'assign', 'action' => 'attgora.assign', 'id' => $it['id'], 'current' => $it['assignee']['id'] ?? '', 'colleagues' => $colleagues];
        }
        $note = dashboard_attgora_egna_note($it['id']);
        if ($note > 0) {
            $actions[] = ['kind' => 'link', 'href' => flow_url('index.php?p=notes&id=' . $note), 'label' => 'Anteckning'];
        }
        $out['items'][] = [
            'key' => 'egna:' . $it['id'],
            'src' => 'egna',
            'src_label' => 'Egen uppgift',
            'star' => $star,
            'group' => $day < $today ? 'late' : ($day === $today || $inDay ? 'today' : 'upcoming'),
            'title' => $it['title'],
            'sub' => '',
            'meta' => implode(' · ', $meta),
            'assignee' => $assignee,
            'rep_label' => $repLabel,
            'when' => $day > $today ? dashboard_attgora_day_label($day) : dashboard_attgora_when($at, $now, $clock),
            'at' => $at,
            'day' => $day,
            'actions' => $actions,
        ];
    }

    return $out;
}

/**
 * Uppgifter andra har tilldelat mig (öppna). Titel och tid läses live ur skaparens dokument (dashboard_attgora_tilldela_incoming).
 *
 * @param array<string, mixed> $ctx
 * @return array{items:list<array<string,mixed>>, more:bool, more_url:string}
 */
function dashboard_attgora_from_tilldelade(array $ctx): array
{
    $out = ['items' => [], 'more' => false, 'more_url' => ''];
    $now = $ctx['now'];
    $today = $now->format('Y-m-d');
    foreach (dashboard_attgora_tilldela_incoming($ctx['pdo'] instanceof PDO ? $ctx['pdo'] : null) as $in) {
        $day = substr($in['due'], 0, 10);
        if (dashboard_attgora_egna_due_ok($in['due']) === '') {
            continue;
        }
        $clock = strlen($in['due']) > 10;
        $at = $day . ' ' . ($clock ? substr($in['due'], 11, 5) . ':00' : '00:00:00');
        $given = dashboard_attgora_at($in['assigned_at']);
        $out['items'][] = [
            'key' => 'tilldelade_mig:' . $in['ref'],
            'src' => 'tilldelade_mig',
            'src_label' => 'Egen uppgift',
            'group' => $day < $today ? 'late' : ($day === $today ? 'today' : 'upcoming'),
            'title' => $in['title'],
            'sub' => 'Tilldelad av ' . $in['by_name'] . ($given !== '' ? ' · ' . dashboard_attgora_when($given, $now, false) . ' ' . substr($given, 11, 5) : ''),
            'meta' => 'Från ' . $in['by_name'],
            'when' => $day > $today ? dashboard_attgora_day_label($day) : dashboard_attgora_when($at, $now, $clock),
            'at' => $at,
            'day' => $day,
            'actions' => [['kind' => 'toggle', 'action' => 'attgora.in_done', 'id' => $in['ref'], 'done' => 1]],
        ];
    }

    return $out;
}

/**
 * Samlar alla källor vars modul är på. Källor som kastar ger en tom lista. Grupperna är sorterade:
 * Försenat äldst först, Idag på tid; lika tid ger källnyckel och id (stabil ordning).
 *
 * @return array{groups:array{late:list<array<string,mixed>>,today:list<array<string,mixed>>,upcoming:list<array<string,mixed>>}, more:array<string,array{label:string,url:string}>, sources:list<string>, suggestions:list<array<string,mixed>>, counts:array<string,int>}
 */
function dashboard_attgora_collect(?DateTimeImmutable $now = null): array
{
    $ctx = dashboard_attgora_ctx($now);
    $groups = ['late' => [], 'today' => [], 'upcoming' => []];
    $more = [];
    $used = [];
    foreach (dashboard_attgora_sources() as $key => $src) {
        if ($src['module'] !== '' && function_exists('flow_app_module_on') && !flow_app_module_on($src['module'])) {
            continue;
        }
        if ($key === 'affarer' && !dashboard_attgora_affarer_on()) {
            continue;
        }
        $used[] = $key;
        try {
            $got = ($src['fetch'])($ctx);
        } catch (Throwable) {
            continue;
        }
        foreach ((array) ($got['items'] ?? []) as $item) {
            $groups[isset($groups[$item['group'] ?? '']) ? $item['group'] : 'today'][] = $item;
        }
        if (!empty($got['more'])) {
            $more[$key] = ['label' => $src['label'], 'url' => (string) ($got['more_url'] ?? '')];
        }
    }
    foreach ($groups as $g => $list) {
        usort($list, static fn (array $a, array $b): int => [$a['at'], $a['key']] <=> [$b['at'], $b['key']]);
        $groups[$g] = $list;
    }

    $groups = dashboard_attgora_attach_contacts($groups, $ctx['pdo'] instanceof PDO ? $ctx['pdo'] : null); // en fråga för alla rader
    $all = array_merge(...array_values($groups));
    $n = static fn (string $src): int => count(array_filter($all, static fn (array $i): bool => ($i['src'] ?? '') === $src));
    $counts = [
        'alla' => count($all), 'egna' => $n('egna'), 'inkorg' => $n('inkorg'), 'kalender' => $n('kalender'), 'tilldelat_mig' => $n('tilldelade_mig'), 'affarer' => $n('affarer'), 'esign' => $n('esign'),
        'mindag' => count($groups['late']) + count($groups['today']),
        'viktigt' => count(array_filter($all, static fn (array $i): bool => !empty($i['star']))),
        'tilldelat_andra' => count(array_filter($all, static fn (array $i): bool => ($i['src'] ?? '') === 'egna' && is_array($i['assignee'] ?? null))),
    ];
    $suggestions = [];
    if (in_array('kalender', $used, true)) {
        try {
            $suggestions = dashboard_attgora_kalender_suggestions($ctx);
        } catch (Throwable) {
            $suggestions = [];
        }
    }

    return ['groups' => $groups, 'more' => $more, 'sources' => $used, 'suggestions' => $suggestions, 'counts' => $counts];
}

/**
 * Hela listan i den ordning Att göra visar den: Försenat, Idag, Kommande (varje grupp sorterad av collect).
 * Översikt läser samma lista, så de två sidorna aldrig kan visa olika ordning.
 *
 * @param array<string, list<array<string, mixed>>> $groups groups ur dashboard_attgora_collect
 * @return list<array<string, mixed>>
 */
function dashboard_attgora_ordered(array $groups): array
{
    return array_values(array_merge(...array_map(static fn (string $g): array => (array) ($groups[$g] ?? []), ['late', 'today', 'upcoming'])));
}

/**
 * Raderna grupperade per kund, i den ordning kunderna först dyker upp (den mest brådskande först); rader utan kund sist med namnet ''.
 * Rader med samma kontakt hör ihop. En rad som bara har ett namn går till kontakten med det namnet om det finns exakt en i listan.
 *
 * @param list<array<string,mixed>> $items
 * @return list<array{name:string,items:list<array<string,mixed>>}>
 */
function dashboard_attgora_by_customer(array $items): array
{
    $of = static function (array $i): array {
        $name = trim((string) ($i['contact']['name'] ?? '')) ?: trim((string) ($i['kund'] ?? ''));

        return [$name, mb_strtolower($name), $name !== '' ? (string) ($i['contact_id'] ?? '') : ''];
    };
    $ids = [];
    foreach ($items as $i) {
        [, $low, $cid] = $of($i);
        if ($cid !== '') {
            $ids[$low][$cid] = true;
        }
    }
    $out = [];
    $none = [];
    foreach ($items as $i) {
        [$name, $low, $cid] = $of($i);
        if ($name === '') {
            $none[] = $i;
            continue;
        }
        if ($cid === '' && count($ids[$low] ?? []) === 1) {
            $cid = (string) array_key_first($ids[$low]);
        }
        $key = $cid !== '' ? 'id:' . $cid : 'namn:' . $low;
        $out[$key] ??= ['name' => $name, 'items' => []];
        $out[$key]['items'][] = $i;
    }
    if ($none !== []) {
        $out[] = ['name' => '', 'items' => $none];
    }

    return array_values($out);
}

/**
 * Text i Ångra-rutan för klart-parametern (egen:, kal:, in:, tilld:); '' för inkorg: och okända prefix (vyn hanterar Inkorg själv).
 * Id:t är bara visningsdata: åtgärderna kontrollerar det. Återkommande uppgift som bockats av: «… är klar. Nästa gång: ons 23 dec.».
 */
function dashboard_attgora_undo_text(string $klart): string
{
    if (str_starts_with($klart, 'egen:') || str_starts_with($klart, 'tilld:')) {
        $id = substr($klart, strpos($klart, ':') + 1);
        foreach (dashboard_attgora_egna_load() as $it) {
            if ($it['id'] !== $id) {
                continue;
            }
            if (str_starts_with($klart, 'tilld:')) {
                return $it['title'] . (isset($it['assignee']) ? ' är tilldelad ' . $it['assignee']['name'] . '.' : ' är inte längre tilldelad.');
            }
            $next = isset($it['rep'], $it['prev']) && $it['done_at'] === '' ? ' Nästa gång: ' . dashboard_attgora_day_label(substr($it['due'], 0, 10)) . '.' : '';

            return $it['title'] . ' är klar.' . $next;
        }

        return 'Klart.';
    }
    if (str_starts_with($klart, 'in:')) {
        $ref = substr($klart, 3);
        foreach (dashboard_attgora_tilldela_incoming(null, true) as $in) {
            if ($in['ref'] === $ref) {
                return $in['title'] . ' är klar.';
            }
        }

        return 'Klart.';
    }

    return str_starts_with($klart, 'kal:') ? 'Klart i Kalender.' : '';
}
