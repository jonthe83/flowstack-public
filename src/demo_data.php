<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/demo_open.php';
require_once __DIR__ . '/demo_data_doc.php';
require_once __DIR__ . '/demo_notiser.php';

/**
 * Demodata för den öppna demon (docs/DEMO.md, avsnittet Återställ demodata). Knappen «Återställ demodata» på Övrigt
 * raderar demo-tenantens affärsdata och lägger tillbaka samma exempeldata. Bara tenanten i serverns config
 * (`demo_open.tenant`, aldrig 1 eller 2) och bara när användaren är inloggad i den öppna demon.
 *
 * Allt är fiktivt: e-post på @example.com, telefon i 070-174 06 xx (PTS-serien för böcker och film), inga personnummer, neutrala branscher.
 * Inga utskick, inget nätverk. Data skrivs bara i SQL, med tenant_id bundet som parameter.
 */

/**
 * Affärsdata som «Återställ demodata» raderar för demo-tenanten och sedan seedar om. Ordningen är barn före förälder
 * (logg- och ångertabeller först, sedan trådar, ordrar, bokningar och kontakter). Inga FK-constraints finns i appen,
 * så ordningen är en läsregel, inte en förutsättning.
 *
 * Medvetet INTE med, och varför:
 * - inbox_sent: utskickstaket för demon räknas där (demo:send). En reset får inte nollställa taket.
 * - settings, auth_users, auth_login_emails och andra inloggningstabeller: gästkontot och inställningarna ska leva kvar.
 * - reminder_lists: seeden återanvänder listan «Påminnelser».
 * - send_queue, mail_queue, mail_*, send_guard*, send_once, login_throttle: köer, spärrar och räknare. Ett utskick
 *   som väntar får inte försvinna tyst, och en reset får inte öppna en spärr.
 * - notis_*, app_error_webhook, data_jobs: driftsdata, inte demo-affärsdata. Undantaget är demons egna påminnelsemallar
 *   (notis_id som börjar på `demo-`, src/demo_notiser.php): de rensas och seedas i flow_demo_data_clear och
 *   flow_demo_data_notiser. Övriga notis_*-rader rörs inte.
 * - tenants, tenant_domains och andra tenant-tabeller: själva uppsättningen av demo-tenanten.
 * - esign_templates, esign_template_signers, esign_template_fields: mallar som användaren byggt, inte exempeldata.
 * - inkorg_resend_jobs, inbox_close_retry, inkorg_learn_queue, esign_reminders, esign_otp, esign_nonce, inbox_no_email_sms:
 *   köer för återförsök och påminnelser, och signeringsspärrar (OTP och nonce). Ett väntande jobb eller en spärr får inte
 *   försvinna tyst, och en reset får inte nollställa en spärr.
 * Jonathans regel (27/11): data döljs eller arkiveras, den raderas aldrig. Demon är undantaget: den är en fiktiv
 * tenant som återställs på knappen, och allt som rensas här är fiktivt eller besökares försök i demon.
 */
const FLOW_DEMO_DATA_TABLES = [
    // Ångerloggar och granskningar: barn till trådar, ordrar, bokningar och kontakter. Köer, återförsök och signeringsspärrar ligger utanför (se nedan).
    'inbox_link_contacts_undo', 'inbox_lead_party', 'inbox_thread_override', 'inbox_klassning_log', 'inbox_misclass',
    'inbox_service_skip', 'inbox_rebook_pending', 'inbox_undo_contact',
    'inbox_undo_data', 'inbox_wix_reclassify',
    'inkorg_side_correction', 'inkorg_side_doc', 'inkorg_side_flag', 'inkorg_assignee_undo', 'inkorg_views', 'inkorg_views_t',
    'inkorg_corrections',
    'inkorg_messages', 'inkorg_threads', 'inkorg_list', 'inkorg_count_cache', 'inkorg_import_cache',
    'inkorg_contacts',
    'esign_events', 'esign_fields', 'esign_links', 'esign_signers', 'esign_meta',
    'esign_sent_check', 'fullmakt_docs',
    'offert_logg', 'record_delete_audit',
    'order_delete_audit', 'order_delete_undo', 'order_mobil_audit', 'order_owner_audit', 'order_restore_log',
    'order_state_restore_log',
    'reminder_admin_audit', 'reminder_dedupe_log', 'reminder_restore_log',
    'purchases', 'reminders', 'booking_company_audit', 'booking_order_link_log', 'booking_outlook_events',
    'booking_resource_audit', 'booking_delete_undo', 'bookings', 'customers',
    'contact_emails', 'contact_email_audit', 'contacts_sole_undo', 'contact_conflict_undo',
    'contact_omsattning', 'contact_omsattning_customer', 'contact_omsattning_invoice', 'contact_omsattning_state',
    'contact_omsattning_t', 'contact_omsattning_invoice_t', 'contact_omsattning_customer_t', 'contact_omsattning_state_t', 'customers_t',
    'contacts_merge_undo', 'contacts_deleted', 'contact_relation', 'contacts', 'notes', 'notes_t', 'notes_history', 'notes_sections',
    'search_doc', // kopia som byggs om efter commit (flow_demo_data_reset), annars pekar den på borttagna rader
];

/** Takten: högst en återställning per tenant och 60 sekunder. */
const FLOW_DEMO_DATA_RATE_SECONDS = 60;

/** Tiden i sekunder, injicerbar i tester via $GLOBALS['_FLOW_DEMO_DATA_NOW']. */
function flow_demo_data_now(): int
{
    return isset($GLOBALS['_FLOW_DEMO_DATA_NOW']) ? (int) $GLOBALS['_FLOW_DEMO_DATA_NOW'] : time();
}

/** Demo-tenantens id ur serverns config. 0 när config saknas. */
function flow_demo_data_tenant(): int
{
    try {
        return flow_demo_open_config_tenant();
    } catch (Throwable) {
        return 0;
    }
}

/** Sant bara i den öppna demon, för demo-tenanten och en inloggad användare. Fail-closed. */
function flow_demo_data_allowed(): bool
{
    try {
        $tenant = flow_demo_data_tenant();

        return $tenant > 0 && $tenant !== 1 && $tenant !== 2
            && flow_tenant_id() === $tenant
            && flow_demo_open_active()
            && flow_auth_ok();
    } catch (Throwable) {
        return false;
    }
}

/** Stoppar alla skrivningar om tenanten inte är demo-tenanten i config och den aktiva tenanten. */
function flow_demo_data_guard(int $tenant): void
{
    if ($tenant < 3 || $tenant !== flow_demo_data_tenant() || $tenant !== flow_tenant_id()) {
        throw new RuntimeException('Demodata kan bara skrivas för demo-tenanten.');
    }
}

function flow_demo_data_ident(string $name): string
{
    if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
        throw new RuntimeException('ogiltigt identifierarnamn');
    }

    return $name;
}

function flow_demo_data_q(PDO $pdo, string $name): string
{
    flow_demo_data_ident($name);
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    return $driver === 'mysql' ? '`' . $name . '`' : '"' . $name . '"';
}

function flow_demo_data_table_exists(PDO $pdo, string $table): bool
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);

        return $stmt->fetchColumn() !== false;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
    $stmt->execute([$table]);

    return $stmt->fetchColumn() !== false;
}

/** @return list<string> */
function flow_demo_data_columns(PDO $pdo, string $table): array
{
    // Cachen nycklas på anslutningen. Den hålls levande (pins), så att ett nytt PDO aldrig får samma object-id.
    static $cache = [];
    static $pins = [];
    $key = spl_object_id($pdo) . '|' . $table;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $cols = [];
    if ($driver === 'mysql') {
        foreach ($pdo->query('SHOW COLUMNS FROM ' . flow_demo_data_q($pdo, $table))->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[] = (string) ($row['Field'] ?? '');
        }
    } else {
        foreach ($pdo->query('PRAGMA table_info(' . flow_demo_data_q($pdo, $table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[] = (string) ($row['name'] ?? '');
        }
    }

    $cols = array_values(array_filter($cols, static fn (string $c): bool => $c !== ''));
    if ($cols !== []) {
        $pins[spl_object_id($pdo)] = $pdo;
        $cache[$key] = $cols;
    }

    return $cols;
}

/** Fiktiva namn när demo-tenantens roster saknar namn. */
const FLOW_DEMO_DATA_FALLBACK_NAMES = ['Anna Bergström', 'Erik Lund', 'Maria Holm', 'Oskar Dahl', 'Sara Ek'];

/** Bokningar (slot-index i flow_demo_data_booking_defs) som gästen äger. Ger minst 6 Mina-bokningar, några idag och imorgon. */
const FLOW_DEMO_DATA_GUEST_BOOKING_SLOTS = [0, 5, 7, 12, 22, 27];

/** Påminnelser (index i reminderDefs) som gästen äger: försenad, idag, framåt. Resten får de andra namnen. */
const FLOW_DEMO_DATA_GUEST_REMINDERS = [0, 2, 5, 8, 11];

/** Ordrarna (purchases) i demodatan: en per kontakt. Slagen roteras i den här ordningen (af_purchase_kinds). */
const FLOW_DEMO_DATA_ORDER_KINDS = ['sol', 'batteri', 'laddbox'];

/** Kontaktnummer (1–30) vars order är klar (manual_done). Övriga 24 är öppna. */
const FLOW_DEMO_DATA_DONE_ORDER_NRS = [6, 12, 18, 23, 28, 30];

/**
 * Kontakter med Information-tråd: 21 (Klart) och 24–27 (öppna). Deras ordrar får tom e-post och tom applicant.email, så att
 * köpintresse-kartan (flow_inkorg_purchase_kind_map) inte matchar trådens avsändare och flyttar Information-mejlen till Att göra.
 */
const FLOW_DEMO_DATA_INFORMATION_ORDER_NRS = [21, 24, 25, 26, 27];

/**
 * reminder_id för de 14 ordrarna utan påminnelse: 2 000 000 000 + kontaktnummer. purchases.reminder_id är global PK,
 * och reminders.id är en auto-increment som alla tenanter delar. Ett id ur MAX(reminders.id) skulle krocka när en riktig
 * påminnelse senare får samma nummer, och då hamnar demo-ordern på den. Värdet ligger under gränsen för signerad INT
 * (2 147 483 647) och så högt att auto-increment inte hinner dit.
 * Bara en demo-tenant använder det här området. Fler demo-tenanter kräver en tenantspecifik offset, annars krockar id:na
 * (samma skäl som suffixet «(demo)» på customers i docs/DEMO.md).
 */
const FLOW_DEMO_DATA_ORDER_ID_BASE = 2000000000;

/**
 * Fem ansvariga för demodatan. Första är gästen: demo-tenantens första person (flow_demo_person), som gästens
 * inloggning i den öppna demon har (flow_demo_open_guest_person). Resten är roster i ordning, fyllda med fiktiva namn.
 * Samma lista används för ärenden, påminnelser och bokningar, så att Mig och Mina i Inkorg, Påminnelser och Kalender träffar.
 *
 * @param list<string> $roster
 * @return list<string>
 */
function flow_demo_data_assignee_list(array $roster): array
{
    $names = [];
    foreach ([...$roster, ...FLOW_DEMO_DATA_FALLBACK_NAMES] as $raw) {
        $name = trim((string) $raw);
        if ($name === '' || in_array($name, $names, true)) {
            continue;
        }
        $names[] = $name;
        if (count($names) === 5) {
            break;
        }
    }

    return $names;
}

/**
 * Demo-tenantens roster ur people-configen (flow_people, samma källa som Kalendern och påminnelserna). Tom roster ger
 * fiktiva namn. Seedern skriver inga inställningar eller config.
 *
 * @return list<string>
 */
function flow_demo_data_assignees(): array
{
    $roster = [];
    try {
        // Gästen först: den första personen i rostern (samma som flow_demo_open_guest_person).
        $guest = function_exists('flow_demo_person') ? flow_demo_person() : null;
        if (is_array($guest)) {
            $roster[] = (string) ($guest['name'] ?? '');
        }
        foreach (flow_people() as $row) {
            $roster[] = (string) ($row['name'] ?? '');
        }
    } catch (Throwable) {
        $roster = [];
    }

    return flow_demo_data_assignee_list($roster);
}

/**
 * Raderar demo-tenantens rader i allowlisten. Varje DELETE har formen «WHERE tenant_id = ?» med tenanten bunden.
 * Tabeller som saknas, eller saknar tenant_id, hoppas över. Returnerar antal raderade rader per tabell.
 * Filerna tas inte bort här: $tokens får demo-tenantens gamla tokens, och flow_demo_data_reset tar bort filerna först
 * efter lyckad commit, så en rullad transaktion lämnar både rader och filer kvar.
 *
 * @param list<string> $tokens Fylls med de gamla tokens som raderades
 * @return array<string, int>
 */
function flow_demo_data_clear(PDO $pdo, int $tenant, array &$tokens = []): array
{
    flow_demo_data_guard($tenant);
    // Tokens läses före radernas borttagning. Bara demo-tenantens egna fullmakt_docs-rader styr vilka filer som tas bort.
    $tokens = flow_demo_data_tokens($pdo, $tenant);
    $removed = [];
    foreach (FLOW_DEMO_DATA_TABLES as $table) {
        if (!flow_demo_data_table_exists($pdo, $table) || !in_array('tenant_id', flow_demo_data_columns($pdo, $table), true)) {
            continue;
        }
        $stmt = $pdo->prepare('DELETE FROM ' . flow_demo_data_q($pdo, $table) . ' WHERE tenant_id = ?');
        $stmt->execute([$tenant]);
        $removed[$table] = $stmt->rowCount();
    }
    // Demons egna påminnelsemallar (`demo-`-id). Övriga notis-rader för tenanten lämnas orörda.
    foreach (['notis_sends', 'notis_history', 'notis_switches'] as $table) {
        if (!flow_demo_data_table_exists($pdo, $table) || !in_array('tenant_id', flow_demo_data_columns($pdo, $table), true)) {
            continue;
        }
        $stmt = $pdo->prepare('DELETE FROM ' . flow_demo_data_q($pdo, $table) . ' WHERE tenant_id = ? AND notis_id LIKE ?');
        $stmt->execute([$tenant, 'demo-%']);
        $removed[$table] = $stmt->rowCount();
    }

    return $removed;
}

/**
 * Tokens för demo-tenantens fullmakt_docs-rader. Tom lista om tabellen saknas.
 *
 * @return list<string>
 */
function flow_demo_data_tokens(PDO $pdo, int $tenant): array
{
    if (!flow_demo_data_table_exists($pdo, 'fullmakt_docs') || !in_array('tenant_id', flow_demo_data_columns($pdo, 'fullmakt_docs'), true)) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT token FROM ' . flow_demo_data_q($pdo, 'fullmakt_docs') . ' WHERE tenant_id = ?');
    $stmt->execute([$tenant]);

    return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

/**
 * En rad i en tabell för demo-tenanten. Bara kolumner som finns i tabellen, och tenant_id sätts alltid till $tenant.
 *
 * @param array<string, mixed> $row
 */
function flow_demo_data_insert(PDO $pdo, string $table, array $row, int $tenant): void
{
    $have = flow_demo_data_columns($pdo, $table);
    if (!in_array('tenant_id', $have, true)) {
        throw new RuntimeException('tabellen saknar tenant_id: ' . $table);
    }
    $data = ['tenant_id' => $tenant];
    $dropped = [];
    foreach ($row as $key => $value) {
        if ($key === 'tenant_id') {
            continue;
        }
        if (in_array((string) $key, $have, true)) {
            $data[(string) $key] = $value;
        } else {
            $dropped[] = (string) $key;
        }
    }
    if ($dropped !== []) {
        // Bara antal och namn på kolumnerna, aldrig värdena (de kan innehålla kunduppgifter).
        error_log('demo_data_insert: ' . count($dropped) . ' kolumner bortfiltrerade i ' . $table . ': ' . implode(',', $dropped));
    }
    $cols = array_keys($data);
    $quoted = array_map(static fn (string $c): string => flow_demo_data_q($pdo, $c), $cols);
    $sql = 'INSERT INTO ' . flow_demo_data_q($pdo, $table) . ' (' . implode(', ', $quoted) . ') VALUES ('
        . implode(', ', array_fill(0, count($cols), '?')) . ')';
    $pdo->prepare($sql)->execute(array_values($data));
}

/** @param list<string> $names */
function flow_demo_data_json_list(array $names): string
{
    return (string) json_encode(array_values($names), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** @param array<string, mixed> $document */
function flow_demo_data_json(array $document): string
{
    return (string) json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Etiketter som Inkorgen läser (src/inkorg_view_logic.php, flow_inkorg_view_row_type och flow_inkorg_view_mode_ok).
 * - Service, Information och Skräp: typ i labels.type. Ingen seed-rad får typ Support (äldre Support visas som Service).
 * - Test: taggen «test» (flow_inkorg_seed_tags). Ingen typ, så ärendet räknas som oklassat men har etiketten.
 * - Utan etikett: ingen typ och inga taggar.
 * Läget ur status och typ: Att göra = öppen, inte Skräp, inte Information. Väntar = waiting_customer.
 * Klart = closed. Information = öppen Information. Skräp = öppen Skräp (typ).
 *
 * @return array{labels: array<string, mixed>, tags: list<string>}
 */
function flow_demo_data_thread_label(string $label): array
{
    return match ($label) {
        'test' => ['labels' => [], 'tags' => ['test']],
        'Service', 'Information', 'Skräp' => ['labels' => ['type' => $label], 'tags' => []],
        default => ['labels' => [], 'tags' => []],
    };
}

/**
 * Exempeldata: 30 kontakter (22 personer, 8 företag), 30 inkorgstrådar (ett ärende per kontakt), 16 påminnelser på
 * 16 olika kontakter, 30 ordrar (en per kontakt, se flow_demo_data_order_defs), 30 bokningar (en per kontakt) och 30 e-signeringar
 * (en per kontakt). Allt relativt $now, så att demon alltid ser färsk ut.
 *
 * @return array{contacts: list<array<string, string>>, threads: list<array<string, mixed>>, reminders: list<array<string, mixed>>, orders: list<array{nr: int, contact_id: string, row: array<string, mixed>}>, bookings: list<array<string, mixed>>, esign: list<array<string, mixed>>}
 */
function flow_demo_data_fixtures(int $now, ?array $assignees = null): array
{
    $assignees ??= flow_demo_data_assignee_list([]);
    $others = array_slice($assignees, 1); // allt utom gästen (index 0)
    // [nr, ägare 1 (för företag: kontaktpersonen), kind, företagets namn (tomt för personer), e-post, gata och nummer, postnummer, ort]
    $contactDefs = [
        ['01', 'Lena Berg', 'person', '', 'lena.berg@example.com', 'Ekvägen 4', '75332', 'Uppsala'],
        ['02', 'Anna Lundgren', 'company', 'Grönska Trädgård AB', 'kontor.gronska@example.com', 'Verkstadsgatan 12', '72211', 'Västerås'],
        ['03', 'Mats Eriksson', 'person', '', 'mats.eriksson@example.com', 'Bokgatan 7', '70219', 'Örebro'],
        ['04', 'Karin Holmqvist', 'person', '', 'karin.holmqvist@example.com', 'Kyrkogatan 2', '58224', 'Linköping'],
        ['05', 'Sara Lind', 'person', '', 'sara.lind@example.com', 'Smedjevägen 9', '63222', 'Eskilstuna'],
        ['06', 'Henrik Nyberg', 'company', 'Nybergs VVS och El AB', 'kontor.nybergs@example.com', 'Industrigatan 3', '80322', 'Gävle'],
        ['07', 'Oskar Holm', 'person', '', 'oskar.holm@example.com', 'Skogsstigen 5', '65226', 'Karlstad'],
        ['08', 'Lisa Wallin', 'person', '', 'lisa.wallin@example.com', 'Ängsvägen 14', '70354', 'Örebro'],
        ['09', 'Amanda Sjöberg', 'person', '', 'amanda.sjoberg@example.com', 'Parkvägen 8', '58273', 'Linköping'],
        ['10', 'Peter Dahl', 'company', 'Kvarnens Bilverkstad AB', 'kontor.kvarnen@example.com', 'Kvarnvägen 6', '63231', 'Eskilstuna'],
        ['11', 'Jonas Ekström', 'person', '', 'jonas.ekstrom@example.com', 'Hagavägen 11', '80229', 'Gävle'],
        ['12', 'Eva Nilsson', 'person', '', 'eva.nilsson@example.com', 'Storgatan 21', '85230', 'Sundsvall'],
        ['13', 'Torsten Åberg', 'company', 'Åbergs Bageri HB', 'kontor.abergs@example.com', 'Tallgatan 2', '75321', 'Uppsala'],
        ['14', 'Maria Ström', 'person', '', 'maria.strom@example.com', 'Björkvägen 17', '72213', 'Västerås'],
        ['15', 'Gustav Forsberg', 'person', '', 'gustav.forsberg@example.com', 'Älvgatan 6', '60221', 'Norrköping'],
        ['16', 'Ida Bergqvist', 'person', '', 'ida.bergqvist@example.com', 'Lilla Hamngatan 3', '65342', 'Karlstad'],
        ['17', 'Stefan Mörk', 'company', 'Mörks Fastighetsservice AB', 'kontor.morks@example.com', 'Malmgatan 8', '58221', 'Linköping'],
        ['18', 'Elin Sandström', 'person', '', 'elin.sandstrom@example.com', 'Ängbyvägen 4', '70350', 'Örebro'],
        ['19', 'Johan Ek', 'person', '', 'johan.ek@example.com', 'Rådhusgatan 5', '63221', 'Eskilstuna'],
        ['20', 'Helena Rask', 'person', '', 'helena.rask@example.com', 'Bäckvägen 12', '80256', 'Gävle'],
        ['21', 'Daniel Lindgren', 'company', 'Lindgrens Tryckeri AB', 'kontor.lindgrens@example.com', 'Repslagargatan 9', '72215', 'Västerås'],
        ['22', 'Sofia Wennberg', 'person', '', 'sofia.wennberg@example.com', 'Stationsvägen 14', '75322', 'Uppsala'],
        ['23', 'Erik Sandberg', 'person', '', 'erik.sandberg@example.com', 'Hamngatan 7', '85233', 'Sundsvall'],
        ['24', 'Maja Lindqvist', 'person', '', 'maja.lindqvist@example.com', 'Nygatan 18', '60225', 'Norrköping'],
        ['25', 'Robert Engström', 'company', 'Vikingaby Städ AB', 'kontor.vikingaby@example.com', 'Fabriksgatan 4', '65341', 'Karlstad'],
        ['26', 'Ingrid Falk', 'person', '', 'ingrid.falk@example.com', 'Lövängsvägen 3', '70356', 'Örebro'],
        ['27', 'Olof Strand', 'person', '', 'olof.strand@example.com', 'Västra Vallgatan 10', '58223', 'Linköping'],
        ['28', 'Carina Blom', 'person', '', 'carina.blom@example.com', 'Ekbacken 6', '63225', 'Eskilstuna'],
        ['29', 'Bertil Hagström', 'company', 'Hagströms Musik HB', 'kontor.hagstrom@example.com', 'Torggatan 2', '80231', 'Gävle'],
        ['30', 'Tobias Ahlgren', 'person', '', 'tobias.ahlgren@example.com', 'Åsgatan 15', '75324', 'Uppsala'],
    ];
    $contactRows = [];
    foreach ($contactDefs as [$n, $name, $kind, $companyName, $email, $street, $postal, $city]) {
        $contactRows[] = ['id' => 'ktdemo3-' . $n, 'name' => $name, 'kind' => $kind, 'company_name' => $companyName,
            'email' => $email, 'street' => $street, 'postal_code' => $postal, 'city' => $city,
            'phone' => sprintf('070-174 06 %02d', (int) $n + 4)];
    }

    // [kontakt-nr, etikett (Service|Information|Skräp|test|tom), status (open|waiting_customer|closed), ansvarig ('' = ingen), dagar sedan, ämne, text]
    $threadDefs = [
        ['01', 'Service', 'open', 'me', 1, 'Reklamation på två stolar', 'Hej! Två av stolarna vi fick i förra veckan har spruckit i sitsen redan. Kan ni ta tillbaka dem eller skicka reservdelar? Vi vill helst få det ordnat innan helgen.'],
        ['02', 'Service', 'open', 'rot', 3, 'Begäran om offert på stenläggning', 'Hej! Vi har handlat hos er tidigare och behöver nu ny stenläggning på gården, ungefär 60 kvadratmeter. Kan någon komma och titta under nästa vecka? Vi är flexibla med tid.'],
        ['03', 'Service', 'open', 'rot', 2, 'Fel glasskärm i lampan', 'Hej, lampan vi fick häromdagen har en spräcka i glasskärmen. Paketet var oskadat när det kom, så det måste ha hänt på vägen. Kan ni skicka en ny skärm eller en ny lampa?'],
        ['04', 'test', 'open', 'rot', 4, 'Fråga om leveranstid via webbformuläret', 'Hej, vi skickade en fråga via webbformuläret om leveranstiden till vår adress. Svara gärna här i mejlet när ni vet mer. Ingen brådska.'],
        ['05', 'Service', 'open', 'rot', 2, 'Frågor om kundportalen', 'Hej! Jag kan inte logga in i kundportalen sedan jag bytte telefon i somras. Behöver jag göra något särskilt på den nya telefonen? Tack på förhand.'],
        ['06', '', 'open', '', 5, 'Bokning av hembesök i december', 'Hej, vi skulle vilja boka ett hembesök i början av december om det finns en tid på förmiddagen. Hör gärna av er med vad som passar.'],
        ['07', 'Service', 'open', 'me', 6, 'Ny fakturaadress för kontoret', 'Hej! Vi har flyttat kontoret och vill att fakturorna skickas dit från och med nästa månad. Kan ni uppdatera adressen i kundregistret?'],
        ['08', 'test', 'open', 'rot', 7, 'Vem betalar returfrakten?', 'Hej, vi undrar vem som betalar returfrakten när en vara byts. Det går bra att svara när ni har kollat med lagret.'],
        ['09', '', 'open', '', 8, 'Fråga om öppettider i juli', 'Hej! Har ni öppet under sommaren, och vilka dagar är ni stängda? Vi vill komma in och titta på ett par produkter innan vi bestämmer oss.'],
        ['10', 'Service', 'open', 'rot', 9, 'Kopplingsdelen passar inte', 'Hej, kopplingsdelen vi fick i förra veckan passar inte till modellen i bilen. Vi behöver byta den så snart som möjligt och kan skicka fakturanumret.'],
        ['11', '', 'open', 'rot', 10, 'Kontaktuppgifter till inköpsansvarig', 'Hej! Vi vill gärna få kontaktuppgifterna till er inköpsansvariga så att vi kan diskutera ett ramavtal. Tack för hjälpen!'],
        ['12', 'Service', 'waiting_customer', 'me', 11, 'Vilken modell gäller?', 'Hej! Vi har svarat på er fråga om leveranstiden och väntar nu på besked om vilken modell ni vill ha. Hör av er när ni har bestämt er.'],
        ['13', 'Service', 'waiting_customer', 'rot', 3, 'Reservdelen är beställd', 'Hej, kan ni höra av er när reservdelen är här? Vi har ingen brådska men vill gärna veta när den kommer.'],
        ['14', 'test', 'waiting_customer', 'rot', 12, 'Dubbel bokning i kalendern', 'Hej, vi fick två bekräftelser för samma tid. Kan ni kontrollera vilken som gäller? Vi väntar på återkoppling från er.'],
        ['15', 'Service', 'waiting_customer', '', 4, 'Fråga om faktura från i våras', 'Hej, kan ni skicka en kopia på fakturan från i våras? Vi har tappat bort vår. Hör av er när den är skickad.'],
        ['16', '', 'waiting_customer', 'rot', 6, 'Prisuppgift på två modeller', 'Hej! Vi överväger två modeller och skulle gärna se vad de kostar inklusive installation. Vi återkommer när vi har stämt av internt.'],
        ['17', '', 'waiting_customer', '', 7, 'Kontaktforum för leverantörer', 'Hej, vi vill gärna veta om ni har ett kontaktforum för leverantörer. Vi återkommer efter att vi stämt av internt.'],
        ['18', 'Service', 'closed', 'rot', 14, 'Bekräftelse på ombokning', 'Hej, tack för hjälpen med att flytta tiden. Allt känns bra nu och vi har fått bekräftelsen. Ha en fin dag!'],
        ['19', 'Service', 'closed', 'me', 15, 'Leveransen är framme', 'Hej! Leveransen kom fram igår och allt stämmer. Tack för snabb hjälp med spårningen.'],
        ['20', 'Service', 'closed', 'rot', 16, 'Garantifrågan är löst', 'Hej, tack för svaret om garantin. Vi har nu fått det vi behövde och ärendet kan avslutas. Ha det bra!'],
        ['21', 'Information', 'closed', 'rot', 17, 'Tack för bekräftelsen', 'Hej! Tack för bekräftelsen på bokningen. Vi har ingen mer fråga just nu.'],
        ['22', 'Skräp', 'closed', '', 18, 'Vårrea med 50 procent', 'Hej! Missa inte vår vårrea, med upp till 50 procent på utvalda produkter. Svara STOPP om ni inte vill få mer post från oss.'],
        ['23', '', 'closed', 'me', 19, 'Ny ansvarig för avtalet', 'Hej, vi har fått en ny ansvarig för avtalet och uppdaterat det hos oss. Kan ni också ändra kontaktpersonen i ert system?'],
        ['24', 'Information', 'open', 'rot', 2, 'Signerat dokument är på väg tillbaka', 'Hej! Vi har signerat dokumentet och skickat det tillbaka. Det här är bara en bekräftelse, inget mer behövs från er just nu.'],
        ['25', 'Information', 'open', 'me', 3, 'Bekräftelse på avbokning', 'Hej! Vi bekräftar att vi har tagit emot avbokningen av tisdagens möte. Ingen åtgärd behövs från er.'],
        ['26', 'Information', 'open', 'me', 4, 'Kvitto på betalningen', 'Hej! Vi har betalat faktura F-1041 idag. Här kommer bara ett kvitto för vår egen del. Ha en fin dag!'],
        ['27', 'Information', 'open', '', 5, 'Tack för offerten', 'Hej, tack för offerten. Vi har tagit emot den och återkommer om det blir något beslut. Ingen åtgärd behövs just nu.'],
        ['28', 'Skräp', 'open', '', 1, 'Din faktura är förfallen', 'Hej! Din faktura är förfallen och måste betalas inom 24 timmar. Logga in via länken nedan för att bekräfta betalningen, annars stängs kontot.'],
        ['29', 'Skräp', 'open', 'rot', 2, 'Nyhetsbrev med rabatt', 'Hej! Vi har nya rabatter på utvalda produkter den här veckan. Svara STOPP om du inte vill få mer post från oss.'],
        ['30', 'Skräp', 'open', 'rot', 3, 'Gratis lånetest för ditt företag', 'Hej! Vi kan erbjuda ett gratis lånetest av vår nya utrustning. Det kostar ingenting att prova och du binds inte av något. Hör av dig!'],
    ];
    $threads = [];
    foreach ($threadDefs as $i => [$nr, $label, $status, $assignee, $days, $subject, $text]) {
        $contact = $contactRows[(int) $nr - 1];
        $tid = 'demo3-t' . $nr;
        $at = $now - $days * 86400 - (8 + $i % 5) * 3600;
        $lbl = flow_demo_data_thread_label($label);
        $threads[] = [
            'id' => $tid, 'status' => $status, 'contact_id' => $contact['id'], 'labels' => $lbl['labels'], 'tags' => $lbl['tags'],
            // Ärenden utan ansvarig förblir utan. «me» är gästens (Mig), «rot» får de övriga namnen i rotation.
            'assignee' => match ($assignee) { '' => '', 'me' => $assignees[0], default => $others[$i % count($others)] }, 'customer_name' => $contact['name'], 'customer_email' => $contact['email'],
            'subject' => $subject, 'body' => $text, 'updated_at' => date('Y-m-d H:i:s', $at),
            'received_at' => date('Y-m-d H:i:s', $at), 'from_name' => $contact['name'], 'from' => $contact['email'],
            'message_id' => $tid . '@example.com',
        ];
    }

    // [titel, kontakt-nr, när: 'late' (dagar sedan) | 'today' (klockslag idag) | 'future' (dagar framåt), värde, anteckning]
    // Kontakter med påminnelse hamnar i köpintresse-kartan (flow_inkorg_purchase_kind_map), och då blir deras Information-mejl
    // «köpintresse» i Att göra. Därför ligger Information-ärendena (kontakt 24–27) på kontakter utan påminnelse.
    $reminderDefs = [
        ['Ring om stolar och matbord', '01', 'late', 7, 'Vill köpa nu, men jämför två alternativ först.'],
        ['Följ upp leveranstiden', '02', 'late', 1, 'Frågade om leveranstid, ringa före 15.'],
        ['Svara om momsen på fakturan', '04', 'today', '09:30', 'Kolla momsen mot ordern innan svar.'],
        ['Ring om garantitiden', '05', 'today', '11:45', 'Trevlig, ska återkomma efter lunch.'],
        ['Stäm av kvittot', '07', 'today', '13:15', 'Fakturan är betald enligt kunden, kolla bankutdrag.'],
        ['Skicka offert på två alternativ', '09', 'today', '14:30', 'Vill ha offert på två alternativ.'],
        ['Ring om inloggningen', '11', 'today', '16:00', 'Har bytt telefon, kolla kundportalen.'],
        ['Påminn om besiktningen', '16', 'future', 1, 'Vill ha tid på förmiddagen.'],
        ['Boka hembesök', '18', 'future', 2, 'Vill ha besök nästa vecka.'],
        ['Skicka prisjämförelse', '19', 'future', 3, 'Vill jämföra två modeller före beslut.'],
        ['Kolla garantifallet', '20', 'future', 4, 'Kvittot finns, skicka bild.'],
        ['Ring om matbordet', '23', 'future', 5, 'Vill hämta i butiken på lördag.'],
        ['Svara på reklamationen', '08', 'future', 6, 'Väntar på besked från leverantören.'],
        ['Bekräfta bokningen', '12', 'future', 7, 'Bekräftar tiden per telefon.'],
        ['Följ upp nyhetsbrevet', '03', 'future', 8, 'Vill inte få fler utskick.'],
        ['Ring om fakturan', '30', 'future', 9, 'Har inte fått påminnelsen, skicka ny.'],
    ];
    $reminders = [];
    $rotation = array_slice($assignees, 1); // gästen är $assignees[0]; övriga går i rotation
    $k = 0;
    foreach ($reminderDefs as $idx => [$title, $nr, $when, $value, $note]) {
        $contact = $contactRows[(int) $nr - 1];
        $owner = in_array($idx, FLOW_DEMO_DATA_GUEST_REMINDERS, true) ? $assignees[0] : $rotation[$k++ % count($rotation)];
        $due = match ($when) {
            'late' => $now - (int) $value * 86400,
            'future' => $now + (int) $value * 86400,
            default => strtotime(date('Y-m-d', $now) . ' ' . $value . ':00'),
        };
        $reminders[] = [
            'title' => $title, 'customer_name' => $contact['name'], 'email' => $contact['email'],
            'phone' => $contact['phone'], 'address' => $contact['street'] . ', ' . $contact['postal_code'] . ' ' . $contact['city'],
            'ort' => $contact['city'], 'postal' => $contact['postal_code'], 'contact_id' => $contact['id'],
            'thread_id' => 'demo3-t' . $nr, 'note' => $note, 'assignee' => $owner,
            'due_at' => date('Y-m-d H:i:s', $due), 'completed_at' => null,
            'created_at' => date('Y-m-d H:i:s', $now - 7 * 86400), 'updated_at' => date('Y-m-d H:i:s', $now),
        ];
    }

    // Ett e-signeringsdokument per kontakt (30). Gamla (60–200 dagar sedan) är v1: bara fullmakt_docs-payload.
    // Nya (0–10 dagar sedan) är v2: payload med esign_v2, samt esign_signers, esign_events och esign_meta.
    // [titel, filnamn, status, kontakt-nr, skapad (dagar sedan), skickad|null, visad|null, klar|null (signerad, avböjd eller
    // återkallad; för delvis signerad: första signeraren), v2]. Status «ersatt» visas inte som kolumn i tavlan, så den finns inte.
    $esignDefs = [
        ['Samarbetsavtal 2026', 'samarbetsavtal-2026.pdf', 'signed', '01', 120, 119, 118, 117, false],
        ['Leveransvillkor', 'leveransvillkor.pdf', 'signed', '02', 95, 94, 94, 93, false],
        ['Hyresavtal lokal', 'hyresavtal-lokal.pdf', 'signed', '03', 80, 79, 79, 78, false],
        ['Integritetsavtal', 'integritetsavtal.pdf', 'signed', '04', 70, 69, 68, 66, false],
        ['Konsultavtal', 'konsultavtal.pdf', 'declined', '05', 140, 139, 138, 137, false],
        ['Sekretessavtal', 'sekretessavtal.pdf', 'declined', '06', 100, 99, null, 98, false],
        ['Offertbekräftelse', 'offertbekraftelse.pdf', 'revoked', '07', 110, 109, 108, 105, false],
        ['Beställningsbekräftelse', 'bestallningsbekraftelse.pdf', 'revoked', '08', 90, 89, null, 85, false],
        ['Anställningsavtal', 'anstallningsavtal.pdf', 'expired', '09', 150, 149, null, null, false],
        ['Samarbetsavtal 2025', 'samarbetsavtal-2025.pdf', 'expired', '10', 200, 199, 190, null, false],
        ['Nyårslöfte', 'nyarslofte.pdf', 'expired', '11', 75, 74, 70, null, false],
        ['Leveransvillkor 2025', 'leveransvillkor-2025.pdf', 'expired', '12', 62, 61, null, null, false],
        ['Konsultavtal', 'konsultavtal.pdf', 'draft', '13', 1, null, null, null, true],
        ['Anställningsavtal', 'anstallningsavtal.pdf', 'draft', '14', 0, null, null, null, true],
        ['Offertbekräftelse', 'offertbekraftelse.pdf', 'draft', '15', 0, null, null, null, true],
        ['Samarbetsavtal 2026', 'samarbetsavtal-2026.pdf', 'pending', '16', 6, 5, null, null, true],
        ['Leveransvillkor', 'leveransvillkor.pdf', 'pending', '17', 4, 3, null, null, true],
        ['Sekretessavtal', 'sekretessavtal.pdf', 'pending', '18', 8, 7, null, null, true],
        ['Beställningsbekräftelse', 'bestallningsbekraftelse.pdf', 'pending', '19', 2, 1, null, null, true],
        ['Hyresavtal lokal', 'hyresavtal-lokal.pdf', 'opened', '20', 9, 8, 7, null, true],
        ['Integritetsavtal', 'integritetsavtal.pdf', 'opened', '21', 5, 4, 2, null, true],
        ['Konsultavtal', 'konsultavtal.pdf', 'opened', '22', 3, 2, 1, null, true],
        ['Samtycke till kontakt', 'samtycke-till-kontakt.pdf', 'opened', '23', 7, 6, 5, null, true],
        ['Samarbetsavtal 2026', 'samarbetsavtal-2026.pdf', 'partial', '24', 9, 8, 8, 6, true],
        ['Leveransvillkor', 'leveransvillkor.pdf', 'partial', '25', 5, 4, 3, 2, true],
        ['Anställningsavtal', 'anstallningsavtal.pdf', 'partial', '26', 10, 9, 8, 7, true],
        ['Hyresavtal lokal', 'hyresavtal-lokal.pdf', 'signed', '27', 6, 5, 4, 3, true],
        ['Offertbekräftelse', 'offertbekraftelse.pdf', 'signed', '28', 4, 3, 2, 1, true],
        ['Integritetsavtal', 'integritetsavtal.pdf', 'signed', '29', 9, 8, 8, 7, true],
        ['Konsultavtal', 'konsultavtal.pdf', 'signed', '30', 2, 2, 1, 0, true],
    ];
    $ago = static fn (?int $days): string => $days === null ? '' : date('c', $now - $days * 86400);
    $esign = [];
    foreach ($esignDefs as [$title, $file, $status, $cn, $created, $sent, $viewed, $done, $v2]) {
        $contact = $contactRows[(int) $cn - 1];
        $sentAt = $ago($sent);
        $viewedAt = $ago($viewed);
        $doneAt = $ago($done);
        $ip = '192.0.2.' . (100 + (int) $cn);
        // Händelser för v2 (esign_events). Signerarindex 0 är kontakten, 1 är medundertecknaren vid delvis signerad.
        $events = [['created', null, $ago($created), '']];
        if ($sent !== null) {
            $events[] = ['sent', 0, $sentAt, ''];
        }
        if ($viewed !== null) {
            $events[] = ['opened', 0, $viewedAt, $ip];
        }
        if ($status === 'partial') {
            $events[] = ['signed', 0, $doneAt, $ip];
            $events[] = ['sent', 1, $sentAt, ''];
        } elseif (in_array($status, ['signed', 'declined'], true)) {
            $events[] = [$status, 0, $doneAt, $ip];
        }
        // Signerare: kontaktens namn och e-post. Delvis signerad har en medundertecknare till (fiktiv adress).
        $signerStatus = match ($status) {
            'draft', 'pending', 'opened', 'signed', 'declined' => $status,
            'partial' => 'signed',
            default => 'pending',
        };
        $signers = [[
            'name' => $contact['name'], 'email' => $contact['email'], 'status' => $signerStatus,
            'sent_at' => $sentAt, 'opened_at' => $viewedAt, 'signed_at' => $status === 'signed' || $status === 'partial' ? $doneAt : '',
            'declined_at' => $status === 'declined' ? $doneAt : '', 'decline_reason' => $status === 'declined' ? 'Passar inte just nu.' : '',
        ]];
        if ($status === 'partial') {
            $signers[] = [
                'name' => 'Medundertecknare', 'email' => 'medundertecknare.' . $cn . '@example.com', 'status' => 'pending',
                'sent_at' => $sentAt, 'opened_at' => '', 'signed_at' => '', 'declined_at' => '', 'decline_reason' => '',
            ];
        }
        $esign[] = [
            'title' => $title, 'source_name' => $file, 'status' => $status, 'namn' => $contact['name'], 'contact_id' => $contact['id'],
            'epost' => $contact['email'], 'created_at' => $ago($created), 'sent_at' => $sentAt, 'viewed_at' => $viewedAt,
            // Klar-tiden: signed_at, declined_at eller revoked_at beroende på status (se flow_demo_data_esign_doc).
            'done_at' => $doneAt, 'expires_at' => $v2 ? date('c', $now + 30 * 86400) : date('c', $now - $created * 86400 + 30 * 86400),
            'v2' => $v2, 'signers' => $v2 ? $signers : [], 'events' => $v2 ? $events : [], 'ip' => $ip,
        ];
    }

    $bookings = flow_demo_data_booking_defs($now, $contactRows, $assignees);
    $orders = flow_demo_data_order_defs($now, $contactRows, $assignees);

    return ['contacts' => $contactRows, 'threads' => $threads, 'reminders' => $reminders, 'orders' => $orders,
        'bookings' => $bookings, 'esign' => $esign];
}

/**
 * 00:00 dagen efter den n:te vardagen från och med $startsAt (helg hoppas över). Samma regel som flow_booking_add_weekdays i
 * src/bookings/domain.php, men utan beroende av bookings.php: resetten körs från sidan Övrigt, som inte laddar kalendern.
 */
function flow_demo_data_add_weekdays(string $startsAt, int $days): string
{
    $cursor = (new DateTimeImmutable($startsAt))->setTime(0, 0);
    $seen = 0;
    while (true) {
        if ((int) $cursor->format('N') <= 5 && ++$seen === $days) {
            return $cursor->modify('+1 day')->format('Y-m-d 00:00:00');
        }
        $cursor = $cursor->modify('+1 day');
    }
}

/**
 * Kalendern: 30 bokningar, en per kontakt (kontakt 01…30). Tider relativa till idag (dag 0).
 * - 5 bakåt: dag −9, −7, −5, −3, −1 (kontakt 01–05).
 * - 20 under 10 dagar: 2 per dag, dag 0…+9, kl. 09:00 och 13:00 (kontakt 06–25).
 * - 5 framåt: dag +11, +13, +15, +17, +19 (kontakt 26–30).
 * Längder: 12 × 1 timme, 8 × 4 timmar, 6 × heldag, 4 × tre dagar. Heldag = 00:00 till 00:00 nästa dag (så kalendern
 * känner igen den, se flow_booking_is_all_day). Tre dagar = heldag från dag X 00:00 till 00:00 efter tredje vardagen
 * (samma regel som flow_booking_add_weekdays), så appens formulär visar «Antal dagar» och dagvyn ritar den på alla dagar.
 * Ansvarig väljs så att samma person aldrig har två överlappande bokningar. Bara rader i SQL, inga Outlook-händelser.
 *
 * @param list<array<string, string>> $contacts
 * @return list<array{contact: array<string, string>, starts_at: string, ends_at: string, assignee: string, job_type: string, notes: string}>
 */
function flow_demo_data_booking_defs(int $now, array $contacts, ?array $names = null): array
{
    $names ??= flow_demo_data_assignee_list([]);
    $guest = $names[0];
    $others = array_slice($names, 1);
    // Längdmönster i ordning: 12 h1, 8 h4, 6 all (heldag), 4 d3. Ordningen är bara en blandning.
    $kinds = ['h1', 'h4', 'all', 'h1', 'd3', 'h1', 'h4', 'all', 'h1', 'h1', 'h4', 'all', 'h1', 'd3', 'h1',
        'h4', 'all', 'h1', 'h4', 'h1', 'all', 'h1', 'h4', 'd3', 'h1', 'h4', 'all', 'h1', 'h4', 'd3'];
    $slots = [];
    foreach ([-9, -7, -5, -3, -1] as $d) {
        $slots[] = [$d, '09:00'];
    }
    for ($d = 0; $d < 10; $d++) {
        $slots[] = [$d, '09:00'];
        $slots[] = [$d, '13:00'];
    }
    foreach ([11, 13, 15, 17, 19] as $d) {
        $slots[] = [$d, '09:00'];
    }
    $activities = ['Besök', 'Möte', 'Uppföljning', 'Leveransgenomgång', 'Utbildning', 'Servicebesök', 'Utvärdering', 'Kundmöte'];
    $notes = ['ring innan ankomst.', 'ta med protokollet från förra gången.', 'kunden vill ha förmiddagen.', 'nyckel finns hos portvakten.',
        'bekräfta tiden per telefon dagen innan.', 'ta med två exemplar av broschyren.', 'kunden är flexibel med tid.',
        'mejla sammanfattningen efteråt.', 'parkering på gårdsplanen.', 'be om underskrift på plats.'];
    $jobs = ['flytt', 'packning', 'ovrigt'];
    $base = strtotime(date('Y-m-d', $now) . ' 00:00:00');
    $busy = array_fill_keys($names, []);
    $out = [];
    foreach ($slots as $i => [$offset, $hhmm]) {
        $day = date('Y-m-d', strtotime(sprintf('%+d day', $offset), $base));
        $kind = $kinds[$i];
        $start = match ($kind) {
            'all', 'd3' => $day . ' 00:00:00',
            default => $day . ' ' . $hhmm . ':00',
        };
        $end = match ($kind) {
            'h1' => date('Y-m-d H:i:s', strtotime($start) + 3600),
            'h4' => date('Y-m-d H:i:s', strtotime($start) + 4 * 3600),
            'all' => date('Y-m-d 00:00:00', strtotime('+1 day', strtotime($start))),
            // Heldag över tre vardagar, samma modell som appens «Antal dagar» (egen räkning: sidan Övrigt laddar inte bookings.php).
            default => flow_demo_data_add_weekdays($start, 3),
        };
        $s = strtotime($start);
        $e = strtotime($end);
        // Gästens platser först där de är utpekade, annars de övriga i rotation och gästen sist.
        $rot = [];
        for ($k = 0; $k < count($others); $k++) {
            $rot[] = $others[($i + $k) % count($others)];
        }
        $cands = in_array($i, FLOW_DEMO_DATA_GUEST_BOOKING_SLOTS, true) ? [$guest, ...$rot] : [...$rot, $guest];
        $who = null;
        foreach ($cands as $cand) {
            $free = true;
            foreach ($busy[$cand] as [$bs, $be]) {
                if ($s < $be && $bs < $e) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                $who = $cand;
                break;
            }
        }
        if ($who === null) {
            throw new RuntimeException('ingen ledig ansvarig för demobokning ' . $i);
        }
        $busy[$who][] = [$s, $e];
        $out[] = [
            'contact' => $contacts[$i], 'starts_at' => $start, 'ends_at' => $end, 'assignee' => $who,
            'job_type' => $jobs[$i % 3], 'notes' => $activities[$i % 8] . ': ' . $notes[$i % 10],
        ];
    }

    return $out;
}

/**
 * Ordrarna i demodatan (purchases): en per kontakt (30). Sex är klara (manual_done) och 24 öppna i olika steg. En öppen order
 * har högst tre steg ifyllda och ingen faktura, färdiganmälan eller stängning, så den uppfyller inte Allt klart. Ingen order
 * har personnummer, lm_*- eller fortnox-fält, och ingen anropar Lantmäteriet eller Fortnox. reminder_id sätts i seeden.
 *
 * @param list<array<string, string>> $contactRows
 * @param list<string> $assignees
 * @return list<array{nr: int, contact_id: string, row: array<string, mixed>}>
 */
function flow_demo_data_order_defs(int $now, array $contactRows, array $assignees): array
{
    $openSteps = ['kund_bestallt', 'fatt_alla_uppgifter', 'foranmald'];
    $doneSteps = ['kund_bestallt', 'fatt_alla_uppgifter', 'foranmald', 'bokad_tid', 'bestalld'];
    $out = [];
    foreach (array_values($contactRows) as $i => $c) {
        $nr = $i + 1;
        $done = in_array($nr, FLOW_DEMO_DATA_DONE_ORDER_NRS, true);
        $email = in_array($nr, FLOW_DEMO_DATA_INFORMATION_ORDER_NRS, true) ? '' : (string) $c['email'];
        $filled = $done ? $doneSteps : array_slice($openSteps, 0, $i % 4);
        $steps = ['kund_bestallt' => '', 'fatt_alla_uppgifter' => '', 'foranmald' => '', 'bokad_tid' => '', 'bestalld' => '',
            'order_skriven' => '', 'faktura_skapad' => ''];
        foreach ($filled as $k => $key) {
            $steps[$key] = date('Y-m-d', $now - (12 - 2 * $k) * 86400);
        }
        $name = (string) $c['name'];
        $phone = (string) $c['phone'];
        $row = [
            'kind' => FLOW_DEMO_DATA_ORDER_KINDS[$i % count(FLOW_DEMO_DATA_ORDER_KINDS)], 'name' => $name,
            'email' => $email, 'phone' => $phone,
            'address' => $c['street'] . ', ' . $c['postal_code'] . ' ' . $c['city'],
            'contact_id' => (string) $c['id'], 'person' => $assignees[$i % count($assignees)],
            'applicant' => ['name' => $name, 'email' => $email, 'phone' => $phone],
            'coapplicant' => ['name' => '', 'email' => '', 'phone' => ''],
            'lines' => [], 'steps' => $steps, 'step' => $done ? 7 : count($filled) + 1, 'done' => $done,
            'activity' => [], 'log' => [], 'source' => 'demo',
            'created_at' => date('Y-m-d H:i:s', $now - (30 - $i) * 86400),
            'updated_at' => date('Y-m-d H:i:s', $now - (1 + $i % 5) * 3600),
        ];
        $row['seller'] = $row['person'];
        if ($done) {
            $row['manual_done'] = ['by' => 'Demo', 'at' => date('c', $now - 86400)];
        }
        $out[] = ['nr' => $nr, 'contact_id' => (string) $c['id'], 'row' => $row];
    }

    return $out;
}

/**
 * Kontaktraden som i tools/synthetic_load.php: kontakt-json plus indexkolumnerna, så att Kontakter-listan
 * visar raden. Använder appens indexfunktioner när de finns.
 *
 * @param array<string, string> $c
 * @return array<string, mixed>
 */
function flow_demo_data_contact_row(array $c, string $company, int $now): array
{
    $name = $c['name'];
    $email = $c['email'];
    $street = $c['street'];
    $postal = $c['postal_code'];
    $city = $c['city'];
    $phone = $c['phone'];
    $stamp = date('Y-m-d H:i:s', $now);
    $isCompany = $c['kind'] === 'company';
    $document = [
        'id' => $c['id'], 'street' => $street, 'postal_code' => $postal, 'city' => $city,
        'owners' => [['name' => $name, 'personnummer' => '', 'contact' => true, 'email' => $email, 'phone' => $phone]],
        'kind' => $isCompany ? 'company' : 'person', 'ovrigt' => $isCompany ? 'Företag: ' . $c['company_name'] : '',
        'company' => $company, 'source' => 'demo', 'created_at' => $stamp, 'updated_at' => $stamp,
    ];
    if ($isCompany) {
        // Företagskontakter: orgnr-fältet finns men är tomt (fiktiva bolag, inget org.nr).
        $document['orgnr'] = '';
    }
    $index = function_exists('flow_contact_store_index_fields') ? flow_contact_store_index_fields($document) : [];
    $list = function_exists('flow_contact_store_list_fields') ? flow_contact_store_list_fields($document) : [];
    if (function_exists('flow_kontakt_street_key') && $street !== '') {
        $document['street_key'] = flow_kontakt_street_key($street);
        $index['street_key'] = $document['street_key'];
    }

    return [
        'id' => $c['id'], 'row_json' => flow_demo_data_json($document),
        'street_key' => (string) ($index['street_key'] ?? ''), 'postal_code' => (string) ($index['postal_code'] ?? $postal),
        'owner_email' => (string) ($index['owner_email'] ?? strtolower($email)),
        'owner_phone' => (string) ($index['owner_phone'] ?? $phone),
        'owner_name_fold' => (string) ($index['owner_name_fold'] ?? $name),
        'email2' => '', 'email3' => '', 'company' => (string) ($list['company'] ?? $company),
        'city_fold' => (string) ($list['city_fold'] ?? $city), 'sort_key' => (string) ($list['sort_key'] ?? $street),
        'sort_city' => (string) ($list['sort_city'] ?? $city), 'list_ready' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
    ];
}

/**
 * Meddelandet i inkorg_messages (samma form som ett inkommande mejl), som också är ärendets first och last i row_json.
 *
 * @param array<string, mixed> $t ärendefixturen från flow_demo_data_fixtures
 * @return array<string, mixed>
 */
function flow_demo_data_inbox_message(array $t, string $company): array
{
    return [
        'id' => 'demo3-m' . substr((string) $t['id'], -2), 'thread_id' => $t['id'], 'message_id' => $t['message_id'],
        'from' => $t['from'], 'from_name' => $t['from_name'], 'to' => 'kundtjanst@example.com',
        'subject' => $t['subject'], 'body' => "Hej\n\n" . $t['body'] . "\n\nMvh\n" . $t['from_name'],
        'received_at' => $t['received_at'], 'company' => $company, 'source' => 'demo',
        'labels' => $t['labels'], 'internal_note' => false, 'handled' => false,
    ];
}

/** Kort förhandsvisning för listan: en rad, högst $max tecken, klippt vid mellanslag. */
function flow_demo_data_snippet(string $text, int $max): string
{
    $flat = trim((string) preg_replace('/\s+/u', ' ', $text));
    if (mb_strlen($flat) <= $max) {
        return $flat;
    }
    $cut = mb_substr($flat, 0, $max - 1);
    $space = mb_strrpos($cut, ' ');

    return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut) . '…';
}

/** fullmakt_docs och e-signeringens tabeller skapas lazy. En färsk databas har dem inte ännu. */
function flow_demo_data_ensure_tables(PDO $pdo): void
{
    if (!flow_demo_data_table_exists($pdo, 'fullmakt_docs') && function_exists('flow_migrate_find') && function_exists('flow_migrate_ensure')) {
        $module = flow_migrate_find('fullmakt');
        if (is_array($module)) {
            flow_migrate_ensure($pdo, $module);
        }
    }
    // Påminnelsemallarnas tabeller. Skapas bara om de saknas, som ovan (CREATE IF NOT EXISTS i db.php).
    foreach (['notis_switches' => 'flow_ensure_notis_switches', 'notis_sends' => 'flow_ensure_notis_sends', 'notis_history' => 'flow_ensure_notis_history'] as $table => $ensure) {
        if (!flow_demo_data_table_exists($pdo, $table) && function_exists($ensure)) {
            $ensure($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
        }
    }
    if (!flow_demo_data_table_exists($pdo, 'esign_links')) {
        flow_ensure_esign_links($pdo, (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
    }
    if (!flow_demo_data_table_exists($pdo, 'esign_signers')) {
        require_once __DIR__ . '/esign_store.php';
    }
    if (!flow_demo_data_table_exists($pdo, 'esign_signers') && function_exists('flow_esign_store_ensure')) {
        flow_esign_store_ensure($pdo);
    }
}

/**
 * Lägger in exempeldatan för $tenant. Anropar inga utskicks- eller nätverksfunktioner. Tenant-spärren gäller.
 *
 * @return array{kontakter:int, trådar:int, påminnelser:int, ordrar:int, bokningar:int, esign:int, mallar:int}
 */
function flow_demo_data_seed(PDO $pdo, int $tenant): array
{
    flow_demo_data_guard($tenant);
    flow_demo_data_ensure_tables($pdo);
    $now = flow_demo_data_now();
    $company = function_exists('flow_company_ids') ? (string) (flow_company_ids()[0] ?? '') : '';
    $assignees = flow_demo_data_assignees();
    $fx = flow_demo_data_fixtures($now, $assignees);

    foreach ($fx['contacts'] as $c) {
        flow_demo_data_insert($pdo, 'contacts', flow_demo_data_contact_row($c, $company, $now), $tenant);
    }

    foreach ($fx['threads'] as $t) {
        // Listan läser first/last ur row_json (som ett riktigt ärende från mejlmottagningen), så meddelandet ligger där.
        $message = flow_demo_data_inbox_message($t, $company);
        $doc = $t;
        $doc['company'] = $company;
        $doc['history'] = [['at' => $t['updated_at'], 'status' => $t['status']]];
        $doc['source'] = 'demo';
        $doc['first'] = $message;
        $doc['last'] = $message;
        $doc['list_snippet'] = flow_demo_data_snippet((string) $t['body'], 140);
        flow_demo_data_insert($pdo, 'inkorg_threads', [
            'id' => $t['id'], 'status' => $t['status'], 'updated_at' => $t['updated_at'],
            'row_json' => flow_demo_data_json($doc),
        ], $tenant);
        flow_demo_data_insert($pdo, 'inkorg_list', [
            'id' => $t['id'], 'company' => $company, 'customer_email' => $t['customer_email'], 'list_at' => $t['updated_at'],
            'list_status' => $t['status'], 'contact_id' => $t['contact_id'], 'row_json' => flow_demo_data_json($doc),
        ], $tenant);
        flow_demo_data_insert($pdo, 'inkorg_messages', [
            'id' => $message['id'], 'thread_id' => $t['id'], 'received_at' => $t['received_at'],
            'from_addr' => $t['from'], 'is_note' => 0, 'updated_at' => $t['received_at'],
            'row_json' => flow_demo_data_json($message),
        ], $tenant);
    }

    $listId = flow_demo_data_reminder_list($pdo, $tenant, $now);
    foreach ($fx['reminders'] as $r) {
        flow_demo_data_insert($pdo, 'reminders', [
            'list_id' => $listId, 'title' => $r['title'], 'customer_name' => $r['customer_name'],
            'email' => $r['email'], 'phone' => $r['phone'], 'address' => $r['address'], 'ort' => $r['ort'],
            'postal' => $r['postal'], 'assignee' => $r['assignee'], 'assignees' => flow_demo_data_json_list([$r['assignee']]),
            'company' => $company, 'person' => $r['assignee'], 'flagged' => 0, 'tags' => flow_demo_data_json_list([]),
            'note' => $r['note'], 'due_at' => $r['due_at'], 'completed_at' => $r['completed_at'], 'booking_id' => null,
            'contact_id' => $r['contact_id'], 'thread_id' => $r['thread_id'], 'created_at' => $r['created_at'],
            'updated_at' => $r['updated_at'], 'ringt' => 0, 'pratat' => 0, 'mailat' => 0, 'smsat' => 0,
        ], $tenant);
    }

    // Ordrarna efter påminnelserna: en per kontakt. Den med påminnelse får dess id (reminders är skrivna ovan, och
    // reminder_id är samma id). Övriga 14 får ett reserverat id (FLOW_DEMO_DATA_ORDER_ID_BASE), och ingen påminnelse skapas.
    $remIds = flow_reminder_repository($pdo)->idsByContactForTenant($tenant);
    $purchaseCols = flow_demo_data_columns($pdo, 'purchases');
    foreach ($fx['orders'] as $o) {
        $row = $o['row'];
        $row['company'] = $company;
        $rid = $remIds[$o['contact_id']] ?? FLOW_DEMO_DATA_ORDER_ID_BASE + $o['nr'];
        $row['reminder_id'] = $rid;
        // Index räknas med appens egen funktion. Inget går via af_purchase_put.
        $idx = flow_sql_purchases_index_values($row);
        $cols = [
            'reminder_id' => $rid, 'payload' => flow_demo_data_json($row), 'updated_at' => (string) $row['updated_at'],
            'company' => $idx['company'], 'kind' => $idx['kind'], 'seller' => $idx['seller'],
            // flow_ordrar_allt_klart är inte laddad i POST demo.reset (lazy boot), och en öppen demo-order uppfyller aldrig Allt klart.
            'klart' => !empty($row['manual_done']) ? 1 : 0,
            'created_at' => $idx['created_at'],
            // flow_ordrar_board_record är inte laddad i POST demo.reset. Då används fallback-kopian, och af_ordrar_visible_shape räknar om listan vid läsning.
            'list_json' => flow_sql_purchases_list_json($row),
            'contact_id' => $o['contact_id'], 'contact_indexed' => 1,
        ];
        // Bara kolumner som finns i tabellen (en testdatabas kan sakna index- och list-kolumnerna).
        flow_demo_data_insert($pdo, 'purchases', array_intersect_key($cols, array_flip($purchaseCols)), $tenant);
    }

    $stamp = date('Y-m-d H:i:s', $now);
    foreach ($fx['bookings'] as $b) {
        $c = $b['contact'];
        // Kunden får eget id i customers_t (namnet unikt per kund); före migreringen i gamla customers, där namnet är unikt över
        // alla tenanter, därför suffixet «(demo)».
        $customerId = (new CustomerRepository($pdo))->allocateId(); // fritt över gamla customers och customers_t; 0 före migreringen
        if ($customerId > 0) {
            flow_demo_data_insert($pdo, 'customers_t', ['id' => $customerId, 'name' => $c['name'] . ' (demo)', 'created_at' => $stamp], $tenant);
            // Spegling till gamla customers med samma id: bookings_customer_fk pekar dit, så bokningen fäller annars med 1452.
            flow_demo_data_insert($pdo, 'customers', ['id' => $customerId, 'name' => $c['name'] . ' (demo)', 'created_at' => $stamp], $tenant);
        } else {
            flow_demo_data_insert($pdo, 'customers', ['name' => $c['name'] . ' (demo)', 'created_at' => $stamp], $tenant);
            $customerId = (int) $pdo->lastInsertId();
        }
        flow_demo_data_insert($pdo, 'bookings', [
            'customer_id' => $customerId, 'customer_name' => $c['name'], 'email' => $c['email'], 'phone' => $c['phone'],
            'address' => $c['street'] . ', ' . $c['postal_code'] . ' ' . $c['city'], 'notes' => $b['notes'],
            'assignee' => $b['assignee'], 'assignees' => flow_demo_data_json_list([$b['assignee']]), 'company' => $company,
            'job_type' => $b['job_type'], 'starts_at' => $b['starts_at'], 'ends_at' => $b['ends_at'], 'status' => 'booked',
            'contact_id' => $c['id'], 'created_at' => $stamp, 'updated_at' => $stamp,
        ], $tenant);
    }

    $pdf = flow_demo_data_pdf_set(date('Y-m-d', $now));
    foreach ($fx['esign'] as $e) {
        flow_demo_data_esign_doc($pdo, $tenant, $e, $now, $pdf);
    }

    $mallar = flow_demo_data_notiser($pdo, $tenant, $now);

    return ['kontakter' => count($fx['contacts']), 'trådar' => count($fx['threads']),
        'påminnelser' => count($fx['reminders']), 'ordrar' => count($fx['orders']),
        'bokningar' => count($fx['bookings']), 'esign' => count($fx['esign']),
        'mallar' => $mallar];
}

/**
 * Demons påminnelsemallar: på/av i notis_switches och ett «senast»-utskick för de påslagna i notis_sends och
 * notis_history. Skickar ingenting, bara rader. notis_sends är den som ticken inte bygger om. notis_history byggs om
 * av ticken (replaceHistory), så där försvinner raden först vid nästa tick och då finns notis_sends kvar.
 *
 * @return int antal mallar
 */
function flow_demo_data_notiser(PDO $pdo, int $tenant, int $now): int
{
    $stamp = static fn (int $offset): string => date('Y-m-d H:i:s', $now + $offset);
    $defs = flow_demo_notiser_defs();
    foreach ($defs as $d) {
        flow_demo_data_insert($pdo, 'notis_switches', [
            'notis_id' => $d['id'], 'enabled' => $d['on'] ? 1 : 0, 'updated_at' => $stamp(0), 'updated_by' => 'demo',
        ], $tenant);
        if ($d['senast'] === null) {
            continue;
        }
        $row = ['notis_id' => $d['id'], 'sent_at' => $stamp($d['senast']), 'ok' => 1, 'is_test' => 0, 'why' => ''];
        flow_demo_data_insert($pdo, 'notis_sends', $row, $tenant);
        flow_demo_data_insert($pdo, 'notis_history', $row, $tenant);
    }

    return count($defs);
}

/** Listan «Påminnelser» för tenanten. Skapas om den saknas. Id:t är auto-increment. */
function flow_demo_data_reminder_list(PDO $pdo, int $tenant, int $now): int
{
    $id = flow_reminder_repository($pdo)->listIdByNameForTenant($tenant, 'Påminnelser');
    if ($id !== null) {
        return $id;
    }
    flow_demo_data_insert($pdo, 'reminder_lists', ['name' => 'Påminnelser', 'created_at' => date('Y-m-d H:i:s', $now)], $tenant);

    return (int) $pdo->lastInsertId();
}

/**
 * Ett e-signeringsdokument i samma form som fullmakt_sql_put skriver: en rad i fullmakt_docs med JSON-payload, och en
 * signerrad i esign_signers. PDF:en skrivs på modulens plats (originals/ och signed/ för signerade), se demo_data_doc.php.
 *
 * @param array<string, mixed> $e
 * @param array{orig: string, signed: string, upload_sha: string, normalized_sha: string, signed_sha: string} $pdf
 */
function flow_demo_data_esign_doc(PDO $pdo, int $tenant, array $e, int $now, array $pdf): void
{
    $token = bin2hex(random_bytes(16));
    $status = (string) $e['status'];
    $payload = [
        'type' => 'overlay', 'status' => $status, 'namn' => $e['namn'], 'epost' => $e['epost'],
        'invite_epost' => $e['epost'], 'invite_namn' => $e['namn'], 'title' => $e['title'],
        'button' => 'Signera dokumentet', 'lead' => 'Kontrollera dokumentet och signera.',
        'source_name' => $e['source_name'], 'page_count' => 1, 'kundmeddelande' => '',
        'expires_at' => (string) $e['expires_at'], 'esign' => true, 'uploaded_by' => FLOW_DEMO_OPEN_GUEST_EMAIL, 'uploaded_by_email' => FLOW_DEMO_OPEN_GUEST_EMAIL, 'uploaded_by_name' => 'Gäst',
        'upload_sha256' => $pdf['upload_sha'], 'normalized_sha256' => $pdf['normalized_sha'],
        'source_pdf' => $token . '.pdf',
        'created_at' => $e['created_at'], 'token' => $token, 'source' => 'demo',
    ];
    if ($e['v2']) {
        $payload['esign_v2'] = true;
    }
    flow_demo_data_pdf_write($token, $pdf['orig'], false);
    if ($status === 'signed') {
        flow_demo_data_pdf_write($token, $pdf['signed'], true);
    }
    if ((string) $e['sent_at'] !== '') {
        $payload['sent_at'] = $e['sent_at'];
    }
    if ((string) $e['viewed_at'] !== '') {
        $payload['viewed_at'] = $e['viewed_at'];
    }
    // Klar-tiden hör till statusen: signerad, avböjd eller återkallad. Delvis signerad har signed_at per signerare.
    $done = (string) $e['done_at'];
    if ($status === 'signed') {
        $payload['signed_at'] = $done;
        $payload['signed_sha256'] = $pdf['signed_sha']; // v1 har ingen esign_meta, så sha:n ligger i payloaden
    } elseif ($status === 'declined') {
        $payload['declined_at'] = $done;
        $payload['decline_reason'] = 'Passar inte just nu.';
    } elseif ($status === 'revoked') {
        $payload['revoked_at'] = $done;
    }
    flow_demo_data_insert($pdo, 'fullmakt_docs', [
        'token' => $token, 'status' => $status, 'created_at' => date('Y-m-d H:i:s', strtotime((string) $e['created_at'])),
        'payload' => flow_demo_data_json($payload),
    ], $tenant);
    if (!$e['v2']) {
        return; // v1: ingen esign_signers-modell, bara payloaden.
    }
    $signerIds = [];
    foreach ($e['signers'] as $i => $s) {
        flow_demo_data_insert($pdo, 'esign_signers', [
            'doc_token' => $token, 'order_no' => $i + 1, 'name' => $s['name'], 'email' => $s['email'], 'phone' => '',
            'role' => 'signer', 'status' => $s['status'], 'token' => bin2hex(random_bytes(16)),
            'sent_at' => $s['sent_at'], 'opened_at' => $s['opened_at'], 'viewed_at' => $s['opened_at'],
            'signed_at' => $s['signed_at'], 'declined_at' => $s['declined_at'], 'decline_reason' => $s['decline_reason'],
            'ip' => $i === 0 ? (string) $e['ip'] : '', 'created_at' => (string) $e['created_at'],
        ], $tenant);
        $signerIds[$i] = (int) $pdo->lastInsertId();
    }
    flow_demo_data_insert($pdo, 'esign_links', [
        'doc_token' => $token, 'signer_id' => $signerIds[0], 'contact_id' => (string) $e['contact_id'], 'created_at' => date('Y-m-d H:i:s', $now),
    ], $tenant);
    foreach ($e['events'] as [$event, $signer, $at, $ip]) {
        flow_demo_data_insert($pdo, 'esign_events', [
            'doc_token' => $token, 'signer_id' => $signer === null ? null : ($signerIds[$signer] ?? null), 'event' => $event,
            'at' => (string) $at, 'ip' => (string) $ip, 'actor' => $event === 'created' ? 'Demoanvändare' : '',
        ], $tenant);
    }
    flow_demo_data_insert($pdo, 'esign_meta', [
        'doc_token' => $token, 'upload_sha256' => $payload['upload_sha256'], 'normalized_sha256' => $payload['normalized_sha256'],
        'signed_sha256' => $status === 'signed' ? $pdf['signed_sha'] : '',
        'company' => '', 'page_count' => 1, 'v2' => 1,
    ], $tenant);
}

/**
 * Rensar och seedar i en transaktion. Returnerar raderade och skapade antal.
 *
 * @return array{raderat: array<string, int>, skapat: array{kontakter:int, trådar:int, påminnelser:int, ordrar:int, esign:int}}
 */
function flow_demo_data_reset(PDO $pdo, int $tenant): array
{
    flow_demo_data_guard($tenant);
    // Gamla filer tas bort först efter commit, och det kräver att reset själv äger transaktionen.
    if ($pdo->inTransaction()) {
        throw new LogicException('Demodata: reset måste köras utan yttre transaktion.');
    }
    // DDL (skapa en saknad tabell) före transaktionen: i MySQL avslutar DDL en pågående transaktion.
    flow_demo_data_ensure_tables($pdo);
    $pdo->beginTransaction();
    flow_demo_data_pdf_written(); // töm listan från tidigare körningar
    $oldTokens = [];
    try {
        $removed = flow_demo_data_clear($pdo, $tenant, $oldTokens);
        $made = flow_demo_data_seed($pdo, $tenant);
        $pdo->commit();
        flow_demo_data_pdf_written(); // nya filer är nu permanenta
        flow_demo_data_search_rebuild($pdo);
        flow_demo_data_list_stamp();
        // Efter commit: annars visar påminnelsernas sidomeny gamla antal upp till cachens TTL (#1439).
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget($pdo);
        }
        // Efter commit: en katalog som byggts under transaktionen får inte ligga kvar i cachen.
        if (function_exists('flow_notiser_catalog_forget')) {
            flow_notiser_catalog_forget();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Rullas raden tillbaka: nya filer bort, gamla rader och filer kvar (de gamla tas bara bort efter commit).
        flow_demo_data_pdf_remove(flow_demo_data_pdf_written());
        throw $e;
    }
    // Först efter lyckad commit: de gamla demofilerna, bara för demo-tenantens gamla tokens.
    $fel = 0;
    $removed['demofiler'] = flow_demo_data_pdf_remove($oldTokens, $fel);
    $removed['demofiler_fel'] = $fel;

    return ['raderat' => $removed, 'skapat' => $made];
}

/**
 * Seeden skriver inkorg_list direkt och går förbi stämpeln, och rensningen tog bort stämpeln (inkorg_count_cache).
 * Utan stämpel räknar sidmenyn på arbetsraderna i PHP medan listan läser inkorg_list: Mig, Att göra, Väntar och
 * Information visade 0 mot listans 2 i demon (#1381). Listan är komplett direkt efter seeden, så stämpeln sätts till
 * dess fingerprint, som efter en vanlig ombyggnad.
 */
function flow_demo_data_list_stamp(): void
{
    try {
        // POST demo.reset körs före de lata modulerna: utan det här fanns flow_inkorg_pdo_store inte och stämpeln sattes aldrig.
        if (!function_exists('flow_inkorg_pdo_store') && is_file(__DIR__ . '/inkorg_store.php')) {
            require_once __DIR__ . '/inkorg_store.php';
        }
        $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
        if ($store instanceof FlowPdoInkorgStore) {
            $store->setListStamp($store->listFingerprint());
        }
    } catch (Throwable $e) {
        error_log('demo_data: listans stämpel kunde inte sättas (' . get_class($e) . ')');
    }
}

/**
 * Seeden skriver rader direkt i tabellerna och går förbi sökkrokarna. Efter commit byggs search_doc därför om för
 * aktuell kund (samma backfill som en vanlig kund, utanför transaktionen eftersom den kan skapa tabellen).
 */
function flow_demo_data_search_rebuild(PDO $pdo): void
{
    if (!function_exists('flow_search_doc_backfill')) {
        require_once __DIR__ . '/search/search_doc_hooks.php';
    }
    foreach (['inkorg', 'esign'] as $module) {
        try {
            flow_search_doc_backfill($pdo, $module);
        } catch (Throwable $e) {
            error_log('demo_data: search_doc-ombyggnad misslyckades (' . get_class($e) . ')');
        }
    }
}

/**
 * Takt per tenant: reserverar tiden atomärt innan något raderas, så två samtidiga klick inte båda kör.
 * Lagras i settings under nyckeln demo_data_reset_at_<tenant>, aldrig i en fil.
 */
function flow_demo_data_rate_ok(PDO $pdo, int $tenant): bool
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $key = 'demo_data_reset_at_' . $tenant;
    $now = flow_demo_data_now();
    if ($driver === 'mysql') {
        $pdo->prepare('INSERT IGNORE INTO settings (`key`, value) VALUES (?, ?)')->execute([$key, '0']);
        $stmt = $pdo->prepare('UPDATE settings SET value = ? WHERE `key` = ? AND CAST(value AS SIGNED) <= ?');
    } else {
        $pdo->prepare('INSERT OR IGNORE INTO settings ("key", value) VALUES (?, ?)')->execute([$key, '0']);
        $stmt = $pdo->prepare('UPDATE settings SET value = ? WHERE "key" = ? AND CAST(value AS INTEGER) <= ?');
    }
    $stmt->execute([(string) $now, $key, $now - FLOW_DEMO_DATA_RATE_SECONDS]);

    return $stmt->rowCount() === 1;
}

/**
 * POST-svaret för «Återställ demodata». Ren: returnerar status och antingen location (302) eller text.
 *
 * @return array{status:int, location?:string, text?:string}
 */
function flow_demo_data_reset_response(?FlowStore $store = null): array
{
    if (!flow_demo_data_allowed()) {
        return ['status' => 404, 'text' => 'Finns inte.'];
    }
    $tenant = flow_demo_data_tenant();
    // Butiken som index.php redan öppnat först. flow_data_pdo() ger null i webbförfrågan, så den är reserv.
    $pdo = $store instanceof FlowPdoStore ? $store->pdo() : null;
    if (!$pdo instanceof PDO && function_exists('flow_data_pdo')) {
        $pdo = flow_data_pdo();
    }
    if (!$pdo instanceof PDO) {
        error_log('demo_data_reset: ingen databasanslutning (' . (is_object($store) ? $store::class : gettype($store)) . ')');

        return ['status' => 503, 'text' => 'Databasen är inte tillgänglig.'];
    }
    if (!flow_demo_data_rate_ok($pdo, $tenant)) {
        return ['status' => 429, 'text' => 'Vänta en minut innan nästa återställning.'];
    }
    try {
        $result = flow_demo_data_reset($pdo, $tenant);
    } catch (Throwable $e) {
        error_log('demo_data_reset misslyckades: ' . $e::class);

        return ['status' => 500, 'text' => 'Återställningen misslyckades. Inget ändrades.'];
    }
    $made = $result['skapat'];
    $query = http_build_query([
        'p' => 'links', 'demodata' => 'ok', 'kontakter' => $made['kontakter'], 'traddar' => $made['trådar'],
        'paminnelser' => $made['påminnelser'], 'ordrar' => $made['ordrar'], 'esign' => $made['esign'], 'mallar' => $made['mallar'],
    ]);

    return ['status' => 302, 'location' => flow_url('index.php?' . $query)];
}

/** Anropas från index.php för POST med action demo.reset. Avslutar alltid. */
function flow_demo_data_handle_reset(?FlowStore $store = null): never
{
    $r = flow_demo_data_reset_response($store);
    http_response_code($r['status']);
    if (isset($r['location'])) {
        header('Location: ' . $r['location']);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $r['text'] ?? '';
    }
    exit;
}

/**
 * Kortet på Övrigt: bara i den öppna demon för demo-tenanten. Läser bara validerade heltal från query-strängen.
 */
function flow_demo_data_card_html(): string
{
    if (!flow_demo_data_allowed()) {
        return '';
    }
    $flash = '';
    if ((string) ($_GET['demodata'] ?? '') === 'ok') {
        $flash = '<p class="ovrigt-demo-flash" role="status">Demodata återställd: '
            . (int) ($_GET['kontakter'] ?? 0) . ' kontakter, ' . (int) ($_GET['traddar'] ?? 0) . ' trådar, '
            . (int) ($_GET['paminnelser'] ?? 0) . ' påminnelser, ' . (int) ($_GET['ordrar'] ?? 0) . ' ordrar och '
            . (int) ($_GET['esign'] ?? 0) . ' e-signeringar, '
            . (int) ($_GET['mallar'] ?? 0) . ' påminnelsemallar.</p>';
    }

    return '<section class="ovrigt-card" aria-labelledby="ovrigt-demo-title">'
        . '<h2 id="ovrigt-demo-title" class="ovrigt-kicker">Demodata</h2>'
        . '<p>Raderar allt i demon och lägger tillbaka samma exempeldata.</p>' . $flash
        . '<form method="post" action="' . e(flow_url('index.php')) . '" '
        . 'onsubmit="return confirm(\'Radera allt i demon och återskapa exempeldatan?\')">'
        . flow_csrf_field()
        . '<input type="hidden" name="action" value="demo.reset">'
        . '<button class="btn btn-danger" type="submit">Återställ demodata</button>'
        . '</form></section>';
}
