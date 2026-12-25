<?php

declare(strict_types=1);
require_once __DIR__ . '/contacts_maint/MaintRepository.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';
require_once __DIR__ . '/utskick/RecipientRepository.php';
require_once __DIR__ . '/quotes/QuoteRepository.php';
require_once __DIR__ . '/deals/repository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/esign_links.php';
require_once __DIR__ . '/kundkort.php'; // gemensamt kundblock (kundkortet), använder funktionerna här

/**
 * Moduler där kontakten förekommer. Läser bara contact_id och
 * datum/status. Namn, e-post, telefon, adress och personnummer kopieras inte.
 */

/** Kärnans moduler. Kundens moduler (krok kontakt_modules) kommer efter dem, se flow_kontakt_module_custom(). @return array<string, string> */
function flow_kontakt_module_core_labels(): array
{
    // Affärer (Sälj & drift) står först och finns bara för kund med Sälj & drift; Flow och begränsad roll ser kortet som förut.
    $deals = function_exists('flow_tenant_is_known_customer') && flow_tenant_is_known_customer()
        && (!function_exists('flow_restricted_is_limited') || !flow_restricted_is_limited())
        && (!function_exists('flow_app_module_on') || flow_app_module_on('reminders'));

    return ($deals ? ['affarer' => 'Affärer'] : []) + [
        'inkorg' => 'Inkorg',
        'paminnelse' => 'Påminnelse',
        'kalender' => 'Kalender',
        'order' => 'Administrativt flöde',
        'fullmakt' => 'E-signering',
        'utskick' => 'Utskick',
        'offertko' => 'Offertkö',
    ];
}

/** @return array<string, string> */
function flow_kontakt_module_labels(): array
{
    $out = flow_kontakt_module_core_labels();
    foreach (flow_kontakt_module_custom() as $key => $def) {
        $out[$key] = $def['label'];
    }

    return $out;
}

/**
 * Kundens moduler ur krok kontakt_modules: [nyckel => ['label', 'counts', 'rows']]. Kärnans nycklar vinner och ogiltiga poster hoppas över tyst.
 * Kroken läses bara för aktuell tenant. Fel i kroken ger tomt, aldrig ett fel.
 *
 * @return array<string, array{label:string,counts:callable,rows:callable}>
 */
function flow_kontakt_module_custom(): array
{
    try {
        $defs = function_exists('flow_ext_has') && flow_ext_has('kontakt_modules') ? flow_ext('kontakt_modules') : null;
    } catch (Throwable) {
        return [];
    }
    if (!is_array($defs)) {
        return [];
    }
    $core = flow_kontakt_module_core_labels();
    $out = [];
    foreach ($defs as $key => $def) {
        // Startar med bokstav eller siffra: nycklar med _ är metadata (_totals), inte moduler.
        if (!is_string($key) || preg_match('/^[a-z0-9][a-z0-9_]*$/', $key) !== 1 || isset($core[$key]) || !is_array($def)) {
            continue;
        }
        $label = is_string($def['label'] ?? null) ? trim($def['label']) : '';
        if ($label === '' || !is_callable($def['counts'] ?? null) || !is_callable($def['rows'] ?? null)) {
            continue;
        }
        $out[$key] = ['label' => $label, 'counts' => $def['counts'], 'rows' => $def['rows']];
    }

    return $out;
}

function flow_kontakt_module_utskick_status(string $status): string
{
    return match (strtolower(trim($status))) {
        'pending', 'retry', 'schemalagd' => 'Väntar',
        'sending', 'skickar' => 'Skickar',
        'sent', 'skickad' => 'Skickad',
        'failed' => 'Misslyckad',
        'suppressed' => 'Spärrad',
        'skipped' => 'Hoppad över',
        'avbruten', 'stoppad' => 'Stoppad',
        default => 'Övrigt',
    };
}

/** Vad kontakten gjort med brevet, efter statusen. Tomt för Flow (kolumnerna läses inte) och för brev som inte gått iväg. @param array<string,mixed> $row */
function flow_kontakt_module_utskick_result(array $row): string
{
    $did = ((int) ($row['open_count'] ?? 0) > 0 ? ' · Öppnat' : '') . ((int) ($row['click_count'] ?? 0) > 0 ? ' · Klickat' : '');

    return $did === '' && isset($row['sent_at']) && $row['status'] === 'sent' ? ' · Inte öppnat' : $did;
}

function flow_kontakt_module_offertko_status(string $status): string
{
    return match (strtolower(trim($status))) {
        'pending', 'retry', 'waiting' => 'Väntar',
        'sending' => 'Skickar',
        'sent', 'reminder_created', 'done' => 'Skickad',
        'held' => 'Hållen',
        'skipped' => 'Hoppad över',
        default => 'Övrigt',
    };
}

/**
 * Utskick: mottagarrader för kontakten (newsletter_recipients.contact_id). Fel ger tom modul.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_utskick_capped(PDO $pdo, string $contactId, int $cap): array
{
    try {
        return UtskickRecipientRepository::on($pdo)->rowsForContact($contactId, $cap, flow_tenant_param() > 1); // Flows kort är oförändrat
    } catch (Throwable) {
        return ['total' => 0, 'rows' => []];
    }
}

/**
 * Offertkön via tråden (quote_outbox -> inkorg_list.contact_id). Fel ger tom modul.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_offertko_capped(PDO $pdo, string $contactId, int $cap): array
{
    try {
        $threads = flow_inbox_threads($pdo)->threadIdsByContact([$contactId])[$contactId] ?? [];
    } catch (Throwable) {
        return ['total' => 0, 'rows' => []];
    }

    return $threads === [] ? ['total' => 0, 'rows' => []] : (flow_quote_repo($pdo)->offertkoRowsByThreads($threads, $cap) ?? ['total' => 0, 'rows' => []]);
}

/**
 * Boknings-id som har en post i sms_sent (SMS skickat). En fråga för alla visade id. Fel ger tomt: ingen markering, aldrig ett fel.
 *
 * @param list<mixed> $ids
 * @return array<string, true>
 */
function flow_kontakt_module_sms_sent(PDO $pdo, array $ids): array
{
    $ids = array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $ids), static fn (string $v): bool => $v !== '' && $v !== '0'));
    if ($ids === []) {
        return [];
    }
    try {
        if (!function_exists('flow_sms_repo')) {
            require_once __DIR__ . '/sms/SmsRepository.php';
        }

        return flow_sms_repo($pdo)->sentBookingIdsIn($ids);
    } catch (Throwable) {
        return [];
    }
}

/**
 * Kundens rader ur krok. Kastat fel, fel form eller tomt id ger tomt (total 0), aldrig ett fel.
 *
 * @param array{label:string,counts:callable,rows:callable} $def
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_custom_rows(PDO $pdo, array $def, string $contactId, int $cap): array
{
    try {
        $res = ($def['rows'])($pdo, $contactId, $cap);
    } catch (Throwable) {
        return ['total' => 0, 'rows' => []];
    }
    if (!is_array($res) || !is_int($res['total'] ?? null) || !is_array($res['rows'] ?? null)) {
        return ['total' => 0, 'rows' => []];
    }
    $rows = [];
    foreach (array_slice($res['rows'], 0, $cap) as $row) {
        $id = is_array($row) ? trim((string) ($row['id'] ?? '')) : '';
        if ($id === '' || $id === '0') {
            continue;
        }
        $rows[] = flow_kontakt_module_row(
            $id,
            (string) ($row['date'] ?? ''),
            (string) ($row['status'] ?? ''),
            (string) ($row['href'] ?? ''),
            (string) ($row['label'] ?? '')
        );
    }

    return ['total' => max(0, $res['total']), 'rows' => $rows];
}

/**
 * Högst så många rader visas per modul i kortet. Samma tak som kopplade rader i kontaktkortet.
 */
function flow_kontakt_module_cap(): int
{
    return defined('FLOW_KONTAKT_LINK_CAP') ? max(1, (int) FLOW_KONTAKT_LINK_CAP) : 24;
}

/**
 * Nycklar som börjar med _ är metadata, inte moduler. _totals[nyckel] = hela antalet rader.
 *
 * @return array<string, list<array{id:string,date:string,status:string,href:string,label:string}>|array<string,int>>
 */
function flow_kontakt_module_groups_empty(): array
{
    $out = [];
    foreach (flow_kontakt_module_labels() as $key => $label) {
        unset($label);
        $out[$key] = [];
    }
    $out['_totals'] = [];

    return $out;
}

function flow_kontakt_module_date(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $raw, $m) === 1) {
        return $m[1] . ' ' . $m[2];
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw, $m) === 1) {
        return $m[0];
    }

    return '';
}

function flow_kontakt_module_url(string $page, array $query): string
{
    $query = ['p' => $page] + $query;
    $built = 'index.php?' . http_build_query($query);

    return function_exists('flow_url') ? flow_url($built) : $built;
}

/** Länk till en order. Ordrar (p=ordrar) finns bara när kunden har order_flow, annars 404 (index.php). Då öppnas samma order i Administrativt flöde. */
function flow_kontakt_module_order_href(string $id): string
{
    $sida = function_exists('flow_ext_has') && flow_ext_has('order_flow') ? 'ordrar' : 'flode';

    return flow_kontakt_module_url($sida, ['id' => $id]);
}

function flow_kontakt_module_label(string $raw): string
{
    $raw = trim($raw, "\" \t\n\r");
    if (strlen($raw) > 180) {
        $raw = substr($raw, 0, 180);
    }

    return $raw;
}

/**
 * @return array{id:string,date:string,status:string,href:string,label:string}
 */
function flow_kontakt_module_row(string $id, string $date, string $status, string $href, string $label = ''): array
{
    return [
        'id' => $id,
        'date' => flow_kontakt_module_date($date),
        'status' => $status,
        'href' => $href,
        'label' => flow_kontakt_module_label($label),
    ];
}

function flow_kontakt_module_inkorg_status(string $status): string
{
    return match (strtolower(trim($status))) {
        '', 'open' => 'Öppen',
        'closed' => 'Stängd',
        'deleted' => 'Raderad',
        'waiting_customer' => 'Väntar på kund',
        'waiting_supplier' => 'Väntar på leverantör',
        default => 'Öppen',
    };
}

function flow_kontakt_module_booking_status(string $status): string
{
    return match (strtolower(trim($status))) {
        'cancelled' => 'Avbokad',
        'done', 'completed' => 'Klar',
        default => 'Bokad',
    };
}

function flow_kontakt_module_fullmakt_status(string $signed, string $sentAt, string $seom): string
{
    $seom = strtolower(trim($seom));
    $signedFlag = $signed === '1' || strtolower($signed) === 'true' || $seom === 'kund_signerad';
    if ($signedFlag) {
        return 'Signerad';
    }
    if ($seom === 'kund_skickad') {
        return 'Skickad';
    }
    if ($seom === 'sam_skickad') {
        return 'Skickad till Sam';
    }
    if (trim($sentAt) !== '') {
        return 'Skickad';
    }

    return 'Ej påbörjad';
}

function flow_kontakt_module_fullmakt_href(string $token, string $status, string $orderId): string
{
    if ($status === 'Signerad' && $token !== '') {
        $vis = substr(hash('sha256', 'flow-signed-v1:' . $token), 0, 24);

        return flow_kontakt_module_url('fullmakter', ['vis' => $vis]);
    }
    if ($orderId !== '') {
        return flow_kontakt_module_order_href($orderId);
    }

    return flow_kontakt_module_url('fullmakter', []);
}

/** @return list<array<string, mixed>>|null */
function flow_kontakt_module_query(PDO $pdo, string $sql, array $args): ?array
{
    try {
        $stmt = flow_contacts_maint_repo($pdo)->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    } catch (Throwable) {
        return null;
    }
}

function flow_kontakt_module_json(bool $mysql, string $expr, string $path): string
{
    return $mysql
        ? "JSON_UNQUOTE(JSON_EXTRACT(" . $expr . ", '" . $path . "'))"
        : "json_extract(" . $expr . ", '" . $path . "')";
}

/** Antal för en COUNT-fråga. Null om frågan kastar. */
function flow_kontakt_module_count(PDO $pdo, string $sql, array $args): ?int
{
    try {
        $stmt = flow_contacts_maint_repo($pdo)->prepare($sql);
        $stmt->execute($args);

        return (int) $stmt->fetchColumn();
    } catch (Throwable) {
        return null;
    }
}

/**
 * Hela antalet (COUNT) plus raderna från första listfrågan som lyckas.
 * Listfrågorna har LIMIT inklistrat. Null om COUNT eller alla listfrågor kastar.
 *
 * @param list<string> $listSqls
 * @return array{total:int,rows:list<array<string,mixed>>}|null
 */
function flow_kontakt_module_capped(PDO $pdo, string $countSql, array $countArgs, array $listSqls, array $listArgs): ?array
{
    $total = flow_kontakt_module_count($pdo, $countSql, $countArgs);
    if ($total === null) {
        return null;
    }
    foreach ($listSqls as $sql) {
        $rows = flow_kontakt_module_query($pdo, $sql, $listArgs);
        if ($rows !== null) {
            return ['total' => $total, 'rows' => $rows];
        }
    }

    return null;
}

/**
 * Inkorg: samma tabell och villkor som ThreadRepository::rowsForContact, men begränsat.
 * Fallback till rowsForContact + array_slice bara om COUNT eller listfrågan kastar.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_inkorg_capped(PDO $pdo, string $contactId, int $cap, bool $mysql): array
{
    $capped = flow_inbox_threads($pdo)->moduleRowsForContact($contactId, $cap, $mysql);
    if ($capped !== null) {
        return $capped;
    }
    $rows = flow_inbox_threads($pdo)->rowsForContact($contactId) ?? [];

    return ['total' => count($rows), 'rows' => array_slice($rows, 0, $cap)];
}

/**
 * Påminnelser: samma SQL-nycklar som tidigare, LIMIT läggs på anropsplatsen.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_reminders_capped(PDO $pdo, string $contactId, int $cap): array
{
    $args = [flow_tenant_param(), $contactId];
    $capped = flow_kontakt_module_capped(
        $pdo,
        flow_reminder_sql('r5d499f1ff2'),
        $args,
        [
            flow_reminder_sql('r6dd06e5ea7') . ' LIMIT ' . $cap,
            flow_reminder_sql('reab1cdc45a') . ' LIMIT ' . $cap,
        ],
        $args
    );
    if ($capped !== null) {
        return $capped;
    }
    $rows = flow_kontakt_module_query($pdo, flow_reminder_sql('r6dd06e5ea7'), $args)
        ?? flow_kontakt_module_query($pdo, flow_reminder_sql('reab1cdc45a'), $args)
        ?? [];

    return ['total' => count($rows), 'rows' => array_slice($rows, 0, $cap)];
}

/**
 * Bokningar: countForContact är hela träffen, moduleRows är begränsad.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_bookings_capped(PDO $pdo, string $contactId, int $cap): array
{
    try {
        $repo = flow_booking_repository($pdo);

        return ['total' => $repo->countForContact($contactId), 'rows' => $repo->moduleRows($contactId, $cap)];
    } catch (Throwable) {
        return ['total' => 0, 'rows' => []];
    }
}

/**
 * Ordrar (purchases) för kontakten, nyast först. Fallback till repo + array_slice om frågan kastar.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_orders_capped(PDO $pdo, string $contactId, int $cap): array
{
    $args = [flow_tenant_param(), $contactId];
    $where = 'FROM purchases WHERE tenant_id = ? AND contact_id = ?' . flow_order_repository()->liveSql($pdo);
    $capped = flow_kontakt_module_capped(
        $pdo,
        'SELECT COUNT(*) ' . $where,
        $args,
        ['SELECT reminder_id, created_at, updated_at, klart ' . $where . ' ORDER BY created_at DESC, reminder_id DESC LIMIT ' . $cap],
        $args
    );
    if ($capped !== null) {
        return $capped;
    }
    try {
        $rows = flow_order_repository()->ordersForContact($pdo, $contactId);
    } catch (Throwable) {
        $rows = [];
    }

    return ['total' => count($rows), 'rows' => array_slice($rows, 0, $cap)];
}

/** Fullmaktsvillkoret (token, signerad eller seom) på purchases.payload. Delas av kortet och modulräknaren, så siffrorna stämmer. */
function flow_kontakt_module_fullmakt_cond(bool $mysql): string
{
    $token = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_token');
    $signed = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_signed');
    $seom = flow_kontakt_module_json($mysql, 'payload', '$.seom_fullmakt_status');

    return "COALESCE(" . $token . ", '') <> '' OR COALESCE(" . $seom . ", '') <> '' OR COALESCE(" . $signed . ", '') NOT IN ('', '0', 'false')";
}

/**
 * Fullmakter: samma villkor som fullmaktSelect (token, signerad eller seom). Fallback som för ordrar.
 *
 * @return array{total:int,rows:list<array<string,mixed>>}
 */
function flow_kontakt_module_fullmakt_capped(PDO $pdo, string $contactId, int $cap, bool $mysql): array
{
    $token = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_token');
    $signed = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_signed');
    $sent = flow_kontakt_module_json($mysql, 'payload', '$.fullmakt_sent_at');
    $seom = flow_kontakt_module_json($mysql, 'payload', '$.seom_fullmakt_status');
    $args = [flow_tenant_param(), $contactId];
    $where = 'FROM purchases WHERE tenant_id = ? AND contact_id = ?' . flow_order_repository()->liveSql($pdo) . ' AND (' . flow_kontakt_module_fullmakt_cond($mysql) . ')';
    $capped = flow_kontakt_module_capped(
        $pdo,
        'SELECT COUNT(*) ' . $where,
        $args,
        [
            'SELECT reminder_id, created_at, updated_at, '
                . $token . ' AS token, ' . $signed . ' AS signed, ' . $sent . ' AS sent_at, ' . $seom . ' AS seom '
                . $where . ' ORDER BY created_at DESC, reminder_id DESC LIMIT ' . $cap,
        ],
        $args
    );
    if ($capped !== null) {
        return $capped;
    }
    try {
        $rows = flow_order_repository()->fullmaktRows(
            $pdo,
            $contactId,
            flow_order_repository()->fullmaktSelect($token, $signed, $sent, $seom, flow_order_repository()->liveSql($pdo))
        );
    } catch (Throwable) {
        $rows = [];
    }

    return ['total' => count($rows), 'rows' => array_slice($rows, 0, $cap)];
}

/**
 * @return array<string, list<array{id:string,date:string,status:string,href:string,label:string}>|array<string,int>>
 *   Modulnycklarna är listor. _totals är hela antalet per modul (kortet visar högst cap rader).
 */
function flow_kontakt_modules(PDO $pdo, string $contactId): array
{
    $out = flow_kontakt_module_groups_empty();
    $contactId = trim($contactId);
    if ($contactId === '') {
        return $out;
    }
    $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $cap = flow_kontakt_module_cap();
    if (!function_exists('flow_inbox_threads')) {
        require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
    }
    if (isset($out['affarer'])) {
        // Affärer: bara kontaktens egna, tenant-scopat i repot. Steget visas i datumkolumnen (date_text).
        require_once __DIR__ . '/deals/domain.php';
        $deals = flow_deal_contact_card_rows($pdo, $contactId, $cap);
        $out['_totals']['affarer'] = $deals['total'];
        foreach ($deals['rows'] as $d) {
            $row = flow_kontakt_module_row((string) $d['id'], '', 'Öppna', flow_url('index.php?' . http_build_query(['p' => 'affarer', 'f' => 'all', 'open' => (string) $d['id']])),
                (string) $d['name'] . ($d['amount_ore'] !== null ? ' · ' . flow_deal_amount_text((int) $d['amount_ore']) : ''));
            $row['date_text'] = flow_deal_step_label((string) $d['step'], (string) $d['status']);
            $out['affarer'][] = $row;
        }
    }
    $inkorg = flow_kontakt_module_inkorg_capped($pdo, $contactId, $cap, $mysql);
    $out['_totals']['inkorg'] = $inkorg['total'];
    foreach ($inkorg['rows'] as $row) {
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $status = flow_kontakt_module_inkorg_status((string) ($row['list_status'] ?? ''));
        $label = flow_kontakt_module_label((string) ($row['subject'] ?? ''));
        if ($label === '') {
            $label = flow_kontakt_module_label((string) ($row['first_subject'] ?? ''));
        }
        $out['inkorg'][] = flow_kontakt_module_row(
            $id,
            (string) ($row['list_at'] ?? ''),
            $status,
            flow_kontakt_module_url('inkorg', ['id' => $id]),
            $label
        );
    }
    $reminders = flow_kontakt_module_reminders_capped($pdo, $contactId, $cap);
    $out['_totals']['paminnelse'] = $reminders['total'];
    foreach ($reminders['rows'] as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || $id === '0') {
            continue;
        }
        $done = trim((string) ($row['completed_at'] ?? '')) !== '';
        $out['paminnelse'][] = flow_kontakt_module_row(
            $id,
            (string) ($row['due_at'] ?? ''),
            $done ? 'Klar' : 'Öppen',
            flow_kontakt_module_url('reminders', ['open' => $id]),
            (string) ($row['title'] ?? '')
        );
    }
    $bookings = flow_kontakt_module_bookings_capped($pdo, $contactId, $cap);
    $smsSent = flow_kontakt_module_sms_sent($pdo, array_column($bookings['rows'], 'id'));
    $out['_totals']['kalender'] = $bookings['total'];
    foreach ($bookings['rows'] as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || $id === '0') {
            continue;
        }
        $status = flow_kontakt_module_booking_status((string) ($row['status'] ?? ''));
        if (isset($smsSent[$id])) {
            $status .= ' · SMS skickat';
        }
        $out['kalender'][] = flow_kontakt_module_row(
            $id,
            (string) ($row['starts_at'] ?? ''),
            $status,
            flow_kontakt_module_url('bookings', ['open' => $id])
        );
    }
    $orders = flow_kontakt_module_orders_capped($pdo, $contactId, $cap);
    $out['_totals']['order'] = $orders['total'];
    foreach ($orders['rows'] as $row) {
        $id = (string) ($row['reminder_id'] ?? '');
        if ($id === '' || $id === '0') {
            continue;
        }
        $when = trim((string) ($row['created_at'] ?? ''));
        if ($when === '') {
            $when = (string) ($row['updated_at'] ?? '');
        }
        $out['order'][] = flow_kontakt_module_row(
            $id,
            $when,
            ((int) ($row['klart'] ?? 0)) === 1 ? 'Klar' : 'Öppen',
            flow_kontakt_module_order_href($id)
        );
    }
    $fullmakt = flow_kontakt_module_fullmakt_capped($pdo, $contactId, $cap, $mysql);
    $out['_totals']['fullmakt'] = $fullmakt['total'];
    foreach ($fullmakt['rows'] as $row) {
        $id = (string) ($row['reminder_id'] ?? '');
        $tokenValue = trim((string) ($row['token'] ?? ''), "\" \t\n\r");
        $sentAt = trim((string) ($row['sent_at'] ?? ''), "\" \t\n\r");
        $status = flow_kontakt_module_fullmakt_status(
            trim((string) ($row['signed'] ?? ''), "\" \t\n\r"),
            $sentAt,
            trim((string) ($row['seom'] ?? ''), "\" \t\n\r")
        );
        $when = $sentAt !== '' ? $sentAt : (string) ($row['created_at'] ?? $row['updated_at'] ?? '');
        $out['fullmakt'][] = flow_kontakt_module_row(
            $id !== '' ? $id : $tokenValue,
            $when,
            $status,
            flow_kontakt_module_fullmakt_href($tokenValue, $status, $id)
        );
    }
    $esignDocs = flow_esign_contact_docs([$contactId])[$contactId] ?? [];
    $out['_totals']['fullmakt'] += count($esignDocs);
    foreach (flow_esign_link_rows(array_slice($esignDocs, 0, $cap)) as $row) {
        $out['fullmakt'][] = flow_kontakt_module_row($row['id'], $row['date'], $row['status'] . ($row['wait'] !== '' ? ' · ' . $row['wait'] : ''), $row['href'], $row['title']);
    }
    $utskick = flow_kontakt_module_utskick_capped($pdo, $contactId, $cap);
    $out['_totals']['utskick'] = $utskick['total'];
    foreach ($utskick['rows'] as $row) {
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || $id === '0') {
            continue;
        }
        $report = isset($row['campaign_id'], $row['campaign_name']) ? ['vy' => 'statistik', 'id' => (string) $row['campaign_id']] : [];
        $out['utskick'][] = flow_kontakt_module_row(
            $id,
            (string) ($row['sent_at'] ?? $row['created_at'] ?? ''),
            flow_kontakt_module_utskick_status((string) ($row['status'] ?? '')) . flow_kontakt_module_utskick_result($row),
            flow_kontakt_module_url('utskick', ['flik' => 'nyhetsbrev'] + $report),
            (string) ($row['campaign_name'] ?? '')
        );
    }
    $offertko = flow_kontakt_module_offertko_capped($pdo, $contactId, $cap);
    $out['_totals']['offertko'] = $offertko['total'];
    foreach ($offertko['rows'] as $row) {
        $id = (string) ($row['idem_key'] ?? '');
        if ($id === '') {
            continue;
        }
        $out['offertko'][] = flow_kontakt_module_row(
            $id,
            (string) ($row['updated_at'] ?? ''),
            flow_kontakt_module_offertko_status((string) ($row['status'] ?? '')),
            flow_kontakt_module_url('inkorg', ['id' => (string) ($row['thread_id'] ?? '')]),
            (string) ($row['product'] ?? '')
        );
    }
    foreach (flow_kontakt_module_custom() as $key => $def) {
        $res = flow_kontakt_module_custom_rows($pdo, $def, $contactId, $cap);
        $out['_totals'][$key] = $res['total'];
        $out[$key] = $res['rows'];
    }

    return $out;
}

/**
 * @param array<string, list<array{id:string,date:string,status:string,href:string,label:string}>|array<string,int>> $groups
 *   _totals[nyckel] ger hela antalet. Saknas nyckeln räknas bara de rader som finns.
 */
function flow_kontakt_modules_html(array $groups): string
{
    $html = '<section class="kt-modules" aria-label="Moduler">';
    foreach (flow_kontakt_module_labels() as $key => $label) {
        $rows = is_array($groups[$key] ?? null) ? $groups[$key] : [];
        $html .= '<article class="kt-module"><h3 class="crm-section-title">' . e($label) . '</h3>';
        if ($rows === []) {
            $html .= '<p class="muted kt-module-empty">Inga</p>';
        } else {
            $html .= '<ul class="kt-module-rows">';
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $date = trim((string) ($row['date_text'] ?? $row['date'] ?? ''));
                $status = trim((string) ($row['status'] ?? ''));
                $itemLabel = trim((string) ($row['label'] ?? ''));
                $href = (string) ($row['href'] ?? '');
                $html .= '<li><a class="kt-module-row"' . ($href !== '' ? ' href="' . e($href) . '"' : '') . '>';
                if ($itemLabel !== '') {
                    $html .= '<span class="kt-module-label">' . e($itemLabel) . '</span>';
                }
                $html .= '<span class="kt-module-date">' . e($date !== '' ? $date : '–') . '</span>'
                    . '<span class="kt-module-status">' . e($status !== '' ? $status : '–') . '</span>'
                    . '</a></li>';
            }
            $total = (int) ($groups['_totals'][$key] ?? count($rows));
            $extra = $total - count($rows);
            if ($extra > 0) {
                $html .= '<li class="muted kt-module-more">och ' . $extra . ' till</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</article>';
    }
    $html .= '</section>';

    return $html;
}

/**
 * Antal per modul för flera kontakter: en fråga per modul för alla id, aldrig en per kontakt (N+1).
 * Samma villkor som kortets räkningar (flow_kontakt_modules), så sök och kort visar samma tal. Högst 10 id.
 * Tabell som saknas eller ett fel ger 0, aldrig ett fel.
 *
 * @param list<mixed> $ids
 * @return array<string, array<string,int>> kontakt-id => inkorg, paminnelse, kalender, order, fullmakt
 */
function flow_kontakt_module_counts(PDO $pdo, array $ids): array
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string) $v), $ids), static fn (string $v): bool => $v !== ''))), 0, 10);
    $out = [];
    foreach ($ids as $id) {
        $out[$id] = array_fill_keys(array_keys(flow_kontakt_module_labels()), 0);
    }
    if ($ids === []) {
        return $out;
    }
    $mysql = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    // Repositoryn laddas före användning, så ett laddningsfel inte tyst blir 0 i räknaren.
    if (!class_exists('ReminderRepository', false)) {
        require_once __DIR__ . '/reminders/ReminderRepository.php';
    }
    if (!function_exists('flow_inbox_threads')) {
        require_once __DIR__ . '/Inbox/Repository/ThreadRepository.php';
    }
    if (!function_exists('flow_booking_repository')) {
        require_once __DIR__ . '/bookings/repository.php';
    }
    if (!function_exists('flow_order_repository')) {
        require_once __DIR__ . '/orders/OrderRepository.php';
    }
    // SQL ligger i respektive repository. Ett fel i en modul ger 0 för just den modulen.
    $maps = [
        'inkorg' => static fn (): array => flow_inbox_threads($pdo)->countsForContacts($ids),
        'paminnelse' => static fn (): array => ReminderRepository::countsForContacts($pdo, $ids),
        'kalender' => static fn (): array => flow_booking_repository($pdo)->countsForContacts($ids),
        'order' => static fn (): array => flow_order_repository()->countsForContacts($pdo, $ids),
        'fullmakt' => static fn (): array => flow_order_repository()->countsForContacts($pdo, $ids, flow_kontakt_module_fullmakt_cond($mysql)),
        'utskick' => static fn (): array => UtskickRecipientRepository::on($pdo)->countsForContacts($ids),
        'affarer' => static fn (): array => isset(flow_kontakt_module_labels()['affarer']) ? flow_deal_repo($pdo)->countsForContacts($ids) : [],
        'offertko' => static function () use ($pdo, $ids): array {
            $byContact = flow_inbox_threads($pdo)->threadIdsByContact($ids);
            $perThread = flow_quote_repo($pdo)->offertkoCountsByThread(array_merge([], ...array_values($byContact)));
            $out = [];
            foreach ($byContact as $cid => $tids) {
                $n = array_sum(array_map(static fn (string $t): int => $perThread[$t] ?? 0, $tids));
                if ($n > 0) {
                    $out[(string) $cid] = $n;
                }
            }

            return $out;
        },
    ];
    foreach (flow_kontakt_module_custom() as $key => $def) {
        $maps[$key] = static fn (): array => ($def['counts'])($pdo, $ids);
    }
    foreach ($maps as $key => $count) {
        try {
            $rows = $count();
        } catch (Throwable) {
            continue;
        }
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $id => $n) {
            if (isset($out[(string) $id])) {
                $out[(string) $id][$key] = (int) $n;
            }
        }
    }
    foreach (flow_esign_contact_docs($ids) as $id => $docs) {
        $out[$id]['fullmakt'] += count($docs);
    }

    return $out;
}
