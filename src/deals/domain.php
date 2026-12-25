<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/repository.php';

/**
 * Affärer (Sälj & drift): regler. Tenant ur servern (flow_tenant_param), aldrig ur indata. Kontakt, ansvarig och kopplade
 * objekt kontrolleras mot samma tenant före varje skrivning. Domänen skickar ingenting: inga mejl, SMS, webhooks eller
 * Outlook-inbjudningar när en affär skapas, ändras eller tas bort (tests/affar_inga_utskick_test.php).
 */

/** Stegen i ordning. Förlorad är inget steg: status 'lost' och steget behålls så att «Öppna igen» kan återställa det. */
const FLOW_DEAL_STEPS = ['ny' => 'Ny', 'offert' => 'Offert skickad', 'forhandling' => 'Förhandling', 'vunnen' => 'Vunnen'];
const FLOW_DEAL_NOTE_MAX = 4000;
const FLOW_DEAL_AMOUNT_MAX_KR = 100000000;
/** Kopplingsslag => etikett. ref_id är tråd-id, påminnelse-id, boknings-id respektive offertköns idem_key. */
const FLOW_DEAL_LINK_KINDS = ['inkorg' => 'Inkorg', 'quote' => 'Offert', 'reminder' => 'Påminnelse', 'booking' => 'Kalender'];

/** Sälj & drift-kund (tenant ≥ 2) med modulen på och utan begränsad roll. Annars finns varken sidan eller rutan på kontaktkortet. */
function flow_deals_enabled(): bool
{
    if (!function_exists('flow_tenant_is_known_customer') || !flow_tenant_is_known_customer()) {
        return false;
    }
    if (function_exists('flow_app_module_on') && !flow_app_module_on('reminders')) {
        return false;
    }

    return !(function_exists('flow_restricted_is_limited') && flow_restricted_is_limited());
}

function flow_deal_now(): string
{
    return date('Y-m-d H:i:s');
}

/** Författaren till en händelse: inloggad persons namn, aldrig något klienten skickar. */
function flow_deal_author(): string
{
    $name = function_exists('flow_chrome_user_name') ? flow_chrome_user_name() : '';
    if ($name === '' && function_exists('flow_auth_user_email')) {
        $name = trim((string) flow_auth_user_email());
    }

    return mb_substr($name, 0, 191);
}

function flow_deal_step_label(string $step, string $status = 'open'): string
{
    return $status === 'lost' ? 'Förlorad' : (FLOW_DEAL_STEPS[$step] ?? FLOW_DEAL_STEPS['ny']);
}

/** Belopp i kronor exkl. moms (`42 000`, `42000,50`, `42000.5`) till ören utan flyttal. Tomt ger null. */
function flow_deal_parse_amount(string $raw): ?int
{
    $raw = trim(str_replace(["\u{00A0}", ' '], '', preg_replace('/kr\.?$/iu', '', trim($raw)) ?? $raw));
    if ($raw === '') {
        return null;
    }
    $raw = str_replace(',', '.', $raw);
    if (preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $raw, $m) !== 1) {
        throw new InvalidArgumentException('Belopp: skriv kronor, till exempel 42 000.');
    }
    $kr = (int) $m[1];
    if ($kr > FLOW_DEAL_AMOUNT_MAX_KR) {
        throw new InvalidArgumentException('Beloppet är för stort.');
    }

    return $kr * 100 + (int) str_pad($m[2] ?? '', 2, '0');
}

function flow_deal_amount_text(?int $ore): string
{
    if ($ore === null) {
        return '–';
    }
    $kr = intdiv($ore, 100);
    $rest = $ore % 100;

    return number_format($kr, 0, ',', "\u{00A0}") . ($rest > 0 ? ',' . str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '') . ' kr';
}

function flow_deal_pdo(): ?PDO
{
    return function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
}

/** Kontaktrad ur aktuell tenant och tillåtet bolag, annars null. Kontakt-id från klienten litas aldrig på. @return array<string,mixed>|null */
function flow_deal_contact_row(PDO $pdo, string $contactId): ?array
{
    $contactId = trim($contactId);
    if ($contactId === '' || mb_strlen($contactId) > 64) {
        return null;
    }
    $found = flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json'], 'id = ?', [$contactId]);
    $row = $found === [] ? null : json_decode((string) ($found[0]['row_json'] ?? ''), true);
    if ($found === [] || !is_array($row)) {
        return null;
    }
    if (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($row['company'] ?? null)) {
        return null;
    }

    return $row;
}

/** «Lena Ek · Solna» ur en kontaktrad. Bara namn och ort, inget annat lämnas ut. @param array<string,mixed> $row */
function flow_deal_contact_label(array $row): string
{
    $view = function_exists('flow_contacts_sole_view_from_contact') ? flow_contacts_sole_view_from_contact($row) : [];
    $name = trim((string) ($view['name'] ?? (function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($row) : '')));
    $place = trim((string) ($view['city'] ?? $row['city'] ?? ''));
    $street = trim((string) ($view['street'] ?? $row['street'] ?? ''));
    $head = $name !== '' ? $name : $street;

    return mb_substr($head . ($head !== '' && $place !== '' ? ' · ' : '') . $place, 0, 191);
}

/**
 * Namn och ort för flera kontakter, en fråga för alla id (aldrig en per rad). Okänd kontakt eller annat bolag ger ingen post.
 *
 * @param list<string> $ids
 * @return array<string, string> kontakt-id => etikett
 */
function flow_deal_contact_labels(PDO $pdo, array $ids): array
{
    $ids = array_slice(array_values(array_unique(array_filter($ids, static fn ($v): bool => is_string($v) && $v !== ''))), 0, 500);
    if ($ids === []) {
        return [];
    }
    $out = [];
    foreach (flow_contacts_repo($pdo)->select('contacts', ['id', 'row_json'], 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $found) {
        $row = json_decode((string) ($found['row_json'] ?? ''), true);
        if (is_array($row) && (!function_exists('flow_record_company_allowed') || flow_record_company_allowed($row['company'] ?? null))) {
            $out[(string) $found['id']] = flow_deal_contact_label($row);
        }
    }

    return $out;
}

function flow_deal_contact_email(PDO $pdo, string $contactId): string
{
    if ($contactId === '') {
        return '';
    }
    try {
        $rows = flow_contacts_repo($pdo)->select('contacts', ['row_json'], 'id = ?', [$contactId]);
    } catch (Throwable) {
        return '';
    }
    if ($rows === []) {
        return '';
    }
    $row = json_decode((string) ($rows[0]['row_json'] ?? ''), true);

    return is_array($row) ? trim((string) ($row['email'] ?? '')) : '';
}

/**
 * Kontaktsök till dialogen: samma söklogik som Kontakter, tenant-scopat, högst 8. Bara id, namn och plats lämnas ut
 * (ingen e-post, telefon eller personnummer).
 *
 * @return list<array{id:string,name:string,place:string}>
 */
function flow_deal_contact_search(string $q, int $limit = 8): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2 || !function_exists('flow_kontakter_list_ready_store') || !function_exists('flow_contacts_sole_view_from_contact')) {
        return [];
    }
    try {
        $store = flow_kontakter_list_ready_store();
        if (!$store instanceof FlowPdoContactStore) {
            return [];
        }
        $rows = $store->page(flow_kontakt_fold_text($q), 'alla', flow_selected_company(), $limit + 1, !flow_kontakter_sql_is_sole_source())['rows'];
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $id => $contact) {
        if (!is_array($contact) || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($contact['company'] ?? null))) {
            continue;
        }
        $view = flow_contacts_sole_view_from_contact($contact);
        $name = trim((string) ($view['name'] ?? ''));
        $street = trim((string) ($view['street'] ?? ''));
        $place = trim($street . (($street !== '' && ($view['city'] ?? '') !== '') ? ', ' : '') . (string) ($view['city'] ?? ''));
        if ($name === '' && $place === '') {
            continue;
        }
        $out[] = ['id' => (string) $id, 'name' => mb_substr($name !== '' ? $name : $place, 0, 120), 'place' => mb_substr($place, 0, 120)];
        if (count($out) >= $limit) {
            break;
        }
    }

    return $out;
}

/**
 * Validerar och normaliserar dialogens fält. Läser bara $post, aldrig tenant, författare eller tid.
 * Kontakten måste finnas i tenanten och ansvarig i personlistan; annars kastas InvalidArgumentException och inget skrivs.
 *
 * @param array<string,mixed> $post
 * @return array<string,mixed> name, contact_id, amount_ore, step, assignee, expected_close, note, company
 */
function flow_deal_validate(PDO $pdo, array $post): array
{
    $name = trim((string) ($post['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 191) {
        throw new InvalidArgumentException('Skriv ett namn på affären.');
    }
    $contactId = trim((string) ($post['contact_id'] ?? ''));
    if ($contactId === '') {
        throw new InvalidArgumentException('Välj en kontakt.');
    }
    $contact = flow_deal_contact_row($pdo, $contactId);
    if ($contact === null) {
        throw new InvalidArgumentException('Kontakten finns inte.');
    }
    $company = flow_normalize_company($contact['company'] ?? null) ?? flow_selected_company();
    $step = (string) ($post['step'] ?? 'ny');
    $step = isset(FLOW_DEAL_STEPS[$step]) ? $step : 'ny';
    $assignee = trim((string) ($post['assignee'] ?? ''));
    if ($assignee !== '') {
        $match = null;
        foreach (flow_filter_staff($company) as $person) {
            if (mb_strtolower((string) $person) === mb_strtolower($assignee)) {
                $match = (string) $person;
                break;
            }
        }
        if ($match === null) {
            throw new InvalidArgumentException('Välj en person i listan.');
        }
        $assignee = $match;
    }
    $close = trim((string) ($post['expected_close'] ?? ''));
    if ($close !== '') {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $close);
        if ($d === false || $d->format('Y-m-d') !== $close) {
            throw new InvalidArgumentException('Förväntat avslut: skriv ett datum, till exempel 2027-01-15.');
        }
    }
    $note = trim(str_replace("\r\n", "\n", (string) ($post['note'] ?? '')));
    if (mb_strlen($note) > FLOW_DEAL_NOTE_MAX) {
        throw new InvalidArgumentException('Anteckningen är för lång (högst 4000 tecken).');
    }

    $nextText = trim((string) ($post['next_step_text'] ?? ''));
    if (mb_strlen($nextText) > 255) {
        throw new InvalidArgumentException('Nästa steg: högst 255 tecken.');
    }
    $nextDate = trim((string) ($post['next_step_date'] ?? ''));
    if ($nextDate !== '') {
        $nd = DateTimeImmutable::createFromFormat('!Y-m-d', $nextDate);
        if ($nd === false || $nd->format('Y-m-d') !== $nextDate) {
            throw new InvalidArgumentException('Nästa steg: skriv ett datum, till exempel 2027-01-15.');
        }
    }

    return [
        'name' => $name,
        'contact_id' => $contactId,
        'amount_ore' => flow_deal_parse_amount((string) ($post['amount'] ?? '')),
        'step' => $step,
        'assignee' => $assignee,
        'expected_close' => $close === '' ? null : $close,
        'note' => $note === '' ? null : $note,
        'next_step_text' => $nextText === '' ? null : $nextText,
        'next_step_date' => $nextDate === '' ? null : $nextDate,
        'company' => $company,
    ];
}

/** Affären i aktuell tenant och tillåtet bolag, annars «Affären finns inte.». @return array<string,mixed> */
function flow_deal_load(PDO $pdo, int $id): array
{
    $deal = flow_deal_repo($pdo)->find($id);
    if ($deal === null || (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($deal['company'] ?? null))) {
        throw new InvalidArgumentException('Affären finns inte.');
    }

    return $deal;
}

/** Skapar en affär. Bara åtgärden deal.create anropar den: inga affärer skapas av leads, Inkorg eller bakgrundsjobb. */
function flow_deal_create(PDO $pdo, array $post): int
{
    $f = flow_deal_validate($pdo, $post);
    $f['status'] = 'open';
    $f['created_by'] = flow_deal_author();
    $f['now'] = flow_deal_now();

    return flow_deal_repo($pdo)->createWithEvent($f, $f['created_by']);
}

/** Ändrar fälten (och steget om dialogen skickat ett annat). Byte av kontakt tillåts, kopplingarna ligger kvar. */
function flow_deal_update(PDO $pdo, int $id, array $post): void
{
    $deal = flow_deal_load($pdo, $id);
    $f = flow_deal_validate($pdo, $post);
    $f['now'] = flow_deal_now();
    $stepChange = $f['step'] !== (string) $deal['step'] && isset($post['step'])
        ? ['step' => $f['step'], 'author' => flow_deal_author(), 'eventBody' => 'Steg ändrat från ' . flow_deal_step_label((string) $deal['step'], (string) $deal['status']) . ' till ' . FLOW_DEAL_STEPS[$f['step']] . '.']
        : null;
    flow_deal_repo($pdo)->update($id, $f, $stepChange);
}

/** $to: ny | offert | forhandling | vunnen | forlorad | oppna. Samma läge igen skriver ingenting. */
function flow_deal_set_step(PDO $pdo, int $id, string $to): string
{
    $deal = flow_deal_load($pdo, $id);
    $step = (string) $deal['step'];
    $lost = (string) $deal['status'] === 'lost';
    $repo = flow_deal_repo($pdo);
    $author = flow_deal_author();
    $now = flow_deal_now();
    if (isset(FLOW_DEAL_STEPS[$to])) {
        if (!$lost && $step === $to) {
            return 'Affären är redan i det steget.';
        }
        $repo->setStepWithEvent($id, $to, 'open', 'step', 'Steg ändrat från ' . flow_deal_step_label($step, (string) $deal['status']) . ' till ' . FLOW_DEAL_STEPS[$to] . '.', $author, $now);

        return 'Steg ändrat.';
    }
    if ($to === 'forlorad') {
        if (!$lost) {
            $repo->setStepWithEvent($id, $step, 'lost', 'lost', 'Markerad som förlorad.', $author, $now);
        }

        return 'Markerad som förlorad.';
    }
    if ($to === 'oppna') {
        if ($lost) {
            $repo->setStepWithEvent($id, $step, 'open', 'reopen', 'Öppnad igen.', $author, $now);
        }

        return 'Affären är öppen igen.';
    }
    throw new InvalidArgumentException('Okänt steg.');
}

function flow_deal_note_add(PDO $pdo, int $id, string $body): void
{
    $body = trim(str_replace("\r\n", "\n", $body));
    if ($body === '') {
        throw new InvalidArgumentException('Skriv en anteckning.');
    }
    if (mb_strlen($body) > FLOW_DEAL_NOTE_MAX) {
        throw new InvalidArgumentException('Anteckningen är för lång (högst 4000 tecken).');
    }
    flow_deal_load($pdo, $id);
    if (!flow_deal_repo($pdo)->noteWithEvent($id, $body, flow_deal_author(), flow_deal_now())) {
        throw new InvalidArgumentException('Affären finns inte.');
    }
}

/** «Ta bort» = dölj (deleted_at). Raden finns kvar och syns inte i listor, räknare eller på kontaktkortet. */
function flow_deal_delete(PDO $pdo, int $id): void
{
    flow_deal_load($pdo, $id);
    if (!flow_deal_repo($pdo)->softDeleteWithEvent($id, flow_deal_author(), flow_deal_now())) {
        throw new InvalidArgumentException('Affären finns inte.');
    }
}

/** Sätter eller tar bort nästa steg (text + valfritt datum). */
function flow_deal_set_next_step(PDO $pdo, int $id, array $post): string
{
    flow_deal_load($pdo, $id);
    $text = trim((string) ($post['next_step_text'] ?? ''));
    if (mb_strlen($text) > 255) {
        throw new InvalidArgumentException('Nästa steg: högst 255 tecken.');
    }
    $date = trim((string) ($post['next_step_date'] ?? ''));
    if ($date !== '') {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Datum: skriv ett datum, till exempel 2027-01-15.');
        }
    }
    $body = $text !== '' ? 'Nästa steg: ' . $text . ($date !== '' ? ' (' . $date . ')' : '') : 'Nästa steg borttaget.';
    flow_deal_repo($pdo)->setNextStep($id, $text !== '' ? $text : null, $date !== '' ? $date : null, $body, flow_deal_author(), flow_deal_now());

    return $text !== '' ? 'Nästa steg sparat.' : 'Nästa steg borttaget.';
}

/** Affären har inte ändrats (updated_at) på 7 dagar. Vunna och förlorade räknas inte. */
function flow_deal_is_stagnant(array $deal, ?string $today = null): bool
{
    if (($deal['status'] ?? '') === 'lost' || ($deal['step'] ?? '') === 'vunnen') {
        return false;
    }
    $today = $today ?? date('Y-m-d');
    $updated = substr((string) ($deal['updated_at'] ?? ''), 0, 10);
    if ($updated === '' || $updated === '0000-00-00') {
        return false;
    }

    return (strtotime($today) - strtotime($updated)) >= 7 * 86400;
}

// ---------------------------------------------------------------------------------------------------------------
// Kopplat: ärende, offert, påminnelse, bokning. En ren pekare, inget i målet ändras och inget skickas.
// ---------------------------------------------------------------------------------------------------------------

function flow_deal_load_link_repos(): void
{
    require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
    require_once dirname(__DIR__) . '/reminders/ReminderRepository.php';
    require_once dirname(__DIR__) . '/bookings/repository.php';
    require_once dirname(__DIR__) . '/quotes/QuoteRepository.php';
    require_once dirname(__DIR__) . '/kontakt_modules.php';
}

/**
 * Slår upp kopplingsmål i samma tenant, ett svep per slag. Med $contactId måste målet höra till den kontakten.
 * Id som saknas, tillhör en annan tenant eller en annan kontakt finns inte i svaret.
 *
 * @param list<string> $refIds
 * @return array<string, array<string,mixed>> ref_id => rad (kind-specifika fält)
 */
function flow_deal_link_targets(PDO $pdo, string $kind, array $refIds, ?string $contactId): array
{
    flow_deal_load_link_repos();
    $out = [];
    switch ($kind) {
        case 'inkorg':
            foreach (flow_inbox_threads($pdo)->rowsForDealLinks($refIds, $contactId) as $r) {
                $out[(string) $r['id']] = $r;
            }
            break;
        case 'reminder':
            foreach (ReminderRepository::rowsForDealLinks($pdo, $refIds, $contactId) as $r) {
                $out[(string) $r['id']] = $r;
            }
            break;
        case 'booking':
            foreach (flow_booking_repository($pdo)->rowsForDealLinks($refIds, $contactId) as $r) {
                $out[(string) $r['id']] = $r;
            }
            break;
        case 'quote':
            $rows = flow_quote_repo($pdo)->rowsForDealLinks($refIds);
            if ($contactId !== null && $rows !== []) {
                // Offertens kontakt är trådens kontakt: en andra tenant-scopad fråga.
                $threads = flow_inbox_threads($pdo)->rowsForDealLinks(array_map(static fn (array $r): string => (string) $r['thread_id'], $rows), $contactId);
                $ok = array_flip(array_map(static fn (array $t): string => (string) $t['id'], $threads));
                $rows = array_values(array_filter($rows, static fn (array $r): bool => isset($ok[(string) $r['thread_id']])));
            }
            foreach ($rows as $r) {
                $out[(string) $r['idem_key']] = $r;
            }
            break;
    }

    return $out;
}

function flow_deal_link(PDO $pdo, int $dealId, string $kind, string $refId): void
{
    $deal = flow_deal_load($pdo, $dealId);
    $refId = trim($refId);
    if (!isset(FLOW_DEAL_LINK_KINDS[$kind]) || $refId === '' || mb_strlen($refId) > 191) {
        throw new InvalidArgumentException('Det du ville koppla finns inte.');
    }
    $contactId = trim((string) ($deal['contact_id'] ?? ''));
    if ($contactId === '') {
        throw new InvalidArgumentException('Affären saknar kontakt.');
    }
    // Exakt samma id tillbaka: «501 OR 1=1» blir inte 501 bara för att databasen läser talet.
    if (!isset(flow_deal_link_targets($pdo, $kind, [$refId], $contactId)[$refId])) {
        throw new InvalidArgumentException('Det du ville koppla finns inte.');
    }
    flow_deal_repo($pdo)->linkWithEvent($dealId, $kind, $refId, 'Kopplade ' . mb_strtolower(FLOW_DEAL_LINK_KINDS[$kind]) . '.', flow_deal_author(), flow_deal_now());
}

function flow_deal_unlink(PDO $pdo, int $dealId, int $linkId): void
{
    flow_deal_load($pdo, $dealId);
    $repo = flow_deal_repo($pdo);
    $link = $repo->findLink($dealId, $linkId);
    if ($link === null) {
        throw new InvalidArgumentException('Kopplingen finns inte.');
    }
    $label = mb_strtolower(FLOW_DEAL_LINK_KINDS[(string) $link['kind']] ?? 'koppling');
    $repo->unlinkWithEvent($dealId, $linkId, 'Tog bort koppling (' . $label . ').', flow_deal_author(), flow_deal_now());
}

/**
 * Det som redan är kopplat, med etikett, datum, status och länk. Mål som försvunnit visas som «(finns inte längre)».
 * Slås upp utan kontaktvillkor, så en godkänd koppling syns även om affärens kontakt bytts.
 *
 * @return list<array{link_id:int,kind:string,kind_label:string,label:string,date:string,status:string,href:string,missing:bool}>
 */
function flow_deal_links_view(PDO $pdo, int $dealId): array
{
    $links = flow_deal_repo($pdo)->links($dealId);
    $byKind = [];
    foreach ($links as $l) {
        $byKind[(string) $l['kind']][] = (string) $l['ref_id'];
    }
    $found = [];
    foreach ($byKind as $kind => $ids) {
        $found[$kind] = isset(FLOW_DEAL_LINK_KINDS[$kind]) ? flow_deal_link_targets($pdo, $kind, $ids, null) : [];
    }
    $out = [];
    foreach ($links as $l) {
        $kind = (string) $l['kind'];
        $ref = (string) $l['ref_id'];
        $row = $found[$kind][$ref] ?? null;
        $item = ['link_id' => (int) $l['id'], 'kind' => $kind, 'kind_label' => FLOW_DEAL_LINK_KINDS[$kind] ?? $kind, 'label' => '(finns inte längre)', 'date' => '', 'status' => '', 'href' => '', 'missing' => true];
        if (is_array($row)) {
            $item = array_merge($item, flow_deal_link_row_view($kind, $ref, $row), ['missing' => false]);
        }
        $out[] = $item;
    }

    return $out;
}

/** @param array<string,mixed> $row @return array{label:string,date:string,status:string,href:string} */
function flow_deal_link_row_view(string $kind, string $ref, array $row): array
{
    switch ($kind) {
        case 'inkorg':
            $label = flow_kontakt_module_label((string) ($row['subject'] ?? ''));
            $label = $label !== '' ? $label : flow_kontakt_module_label((string) ($row['first_subject'] ?? ''));

            return ['label' => $label !== '' ? $label : 'Ärende', 'date' => flow_kontakt_module_date((string) ($row['list_at'] ?? '')),
                'status' => flow_kontakt_module_inkorg_status((string) ($row['list_status'] ?? '')), 'href' => flow_kontakt_module_url('inkorg', ['id' => $ref])];
        case 'reminder':
            $done = trim((string) ($row['completed_at'] ?? '')) !== '';

            return ['label' => trim((string) ($row['title'] ?? '')) ?: 'Påminnelse', 'date' => flow_kontakt_module_date((string) ($row['due_at'] ?? '')),
                'status' => $done ? 'Klar' : 'Öppen', 'href' => flow_kontakt_module_url('reminders', ['open' => $ref])];
        case 'booking':
            return ['label' => 'Bokning', 'date' => flow_kontakt_module_date((string) ($row['starts_at'] ?? '')),
                'status' => flow_kontakt_module_booking_status((string) ($row['status'] ?? '')), 'href' => flow_kontakt_module_url('bookings', ['open' => $ref])];
        default:
            return ['label' => trim((string) ($row['product'] ?? '')) ?: 'Offert', 'date' => flow_kontakt_module_date((string) ($row['updated_at'] ?? '')),
                'status' => flow_kontakt_module_offertko_status((string) ($row['status'] ?? '')), 'href' => flow_kontakt_module_url('inkorg', ['id' => (string) ($row['thread_id'] ?? '')])];
    }
}

/**
 * Kandidater att koppla: affärens kontakts ärenden, offerter, påminnelser och bokningar (samma funktioner som kontaktkortet),
 * minus det som redan är kopplat. Listan är bara ett urval; servern kontrollerar om valet i flow_deal_link().
 *
 * @param array<string,mixed> $deal
 * @return list<array{kind:string,kind_label:string,ref_id:string,label:string,date:string,status:string}>
 */
function flow_deal_link_candidates(PDO $pdo, array $deal): array
{
    $contactId = trim((string) ($deal['contact_id'] ?? ''));
    if ($contactId === '') {
        return [];
    }
    flow_deal_load_link_repos();
    $have = [];
    foreach (flow_deal_repo($pdo)->links((int) $deal['id']) as $l) {
        $have[$l['kind'] . '|' . $l['ref_id']] = true;
    }
    $groups = flow_kontakt_modules($pdo, $contactId);
    $out = [];
    foreach (['inkorg' => 'inkorg', 'offertko' => 'quote', 'paminnelse' => 'reminder', 'kalender' => 'booking'] as $group => $kind) {
        foreach (is_array($groups[$group] ?? null) ? $groups[$group] : [] as $row) {
            $ref = (string) ($row['id'] ?? '');
            if ($ref === '' || isset($have[$kind . '|' . $ref])) {
                continue;
            }
            $out[] = ['kind' => $kind, 'kind_label' => FLOW_DEAL_LINK_KINDS[$kind], 'ref_id' => $ref,
                'label' => (string) ($row['label'] ?? '') !== '' ? (string) $row['label'] : FLOW_DEAL_LINK_KINDS[$kind],
                'date' => (string) ($row['date'] ?? ''), 'status' => (string) ($row['status'] ?? '')];
        }
    }

    return $out;
}

// ---------------------------------------------------------------------------------------------------------------
// Läsning för sidan och kontaktkortet.
// ---------------------------------------------------------------------------------------------------------------

/** @param array<string,mixed> $deal @return array<string,mixed> */
function flow_deal_row_view(array $deal, array $contactLabels): array
{
    $step = (string) $deal['step'];
    $status = (string) $deal['status'];

    return [
        'id' => (int) $deal['id'],
        'name' => (string) $deal['name'],
        'note' => (string) ($deal['note'] ?? ''),
        'contact_id' => (string) ($deal['contact_id'] ?? ''),
        'contact' => $contactLabels[(string) ($deal['contact_id'] ?? '')] ?? '',
        'amount' => flow_deal_amount_text($deal['amount_ore'] === null ? null : (int) $deal['amount_ore']),
        'amount_ore' => $deal['amount_ore'] === null ? null : (int) $deal['amount_ore'],
        'step' => $step,
        'status' => $status,
        'step_label' => flow_deal_step_label($step, $status),
        'assignee' => (string) $deal['assignee'],
        'expected_close' => (string) ($deal['expected_close'] ?? ''),
        'next_step_text' => (string) ($deal['next_step_text'] ?? ''),
        'next_step_date' => (string) ($deal['next_step_date'] ?? ''),
        'stagnant' => flow_deal_is_stagnant($deal),
        'created_at' => (string) $deal['created_at'],
        'updated_at' => (string) $deal['updated_at'],
    ];
}

/**
 * Listan för sidan. $filter open|won|lost|all, $who ett namn ur personlistan (annars alla), $q söker i namn och kontakt.
 * Bolag utanför användarens lista filtreras bort i PHP (flow_record_company_allowed).
 *
 * @return list<array<string,mixed>>
 */
function flow_deal_list(PDO $pdo, string $filter, string $who, string $q): array
{
    $contactIds = [];
    if (trim($q) !== '') {
        $contactIds = array_map(static fn (array $c): string => $c['id'], flow_deal_contact_search($q, 8));
    }
    $deals = array_values(array_filter(
        flow_deal_repo($pdo)->listFor($filter, $who, $q, $contactIds),
        static fn (array $d): bool => !function_exists('flow_record_company_allowed') || flow_record_company_allowed($d['company'] ?? null)
    ));
    $labels = flow_deal_contact_labels($pdo, array_map(static fn (array $d): string => (string) ($d['contact_id'] ?? ''), $deals));

    return array_map(static fn (array $d): array => flow_deal_row_view($d, $labels), $deals);
}

/**
 * Räknare till filterchipsen och «Öppna affärer tillsammans» (vunna och förlorade räknas inte in).
 *
 * @return array{open:int,won:int,lost:int,all:int,open_sum_ore:int}
 */
function flow_deal_counts(PDO $pdo, string $who): array
{
    $out = ['open' => 0, 'won' => 0, 'lost' => 0, 'all' => 0, 'open_sum_ore' => 0];
    foreach (flow_deal_repo($pdo)->counts($who) as $r) {
        $out['all'] += $r['n'];
        if ($r['status'] === 'lost') {
            $out['lost'] += $r['n'];
        } elseif ($r['step'] === 'vunnen') {
            $out['won'] += $r['n'];
        } else {
            $out['open'] += $r['n'];
            $out['open_sum_ore'] += $r['sum_ore'];
        }
    }

    return $out;
}

/**
 * Öppnad affär med kontakt, tidslinje (anteckningen först) och kopplingar, eller null.
 *
 * @return array<string,mixed>|null
 */
function flow_deal_detail(PDO $pdo, int $id): ?array
{
    try {
        $deal = flow_deal_load($pdo, $id);
    } catch (InvalidArgumentException) {
        return null;
    }
    $labels = flow_deal_contact_labels($pdo, [(string) ($deal['contact_id'] ?? '')]);
    $view = flow_deal_row_view($deal, $labels);
    $view['events'] = flow_deal_repo($pdo)->events($id);
    $view['links'] = flow_deal_links_view($pdo, $id);
    $view['candidates'] = flow_deal_link_candidates($pdo, $deal);
    $view['contact_email'] = flow_deal_contact_email($pdo, (string) ($deal['contact_id'] ?? ''));

    return $view;
}

/** Rader till rutan Affärer på kontaktkortet (kontaktens egna affärer i egen tenant). @return array{total:int,rows:list<array<string,mixed>>} */
function flow_deal_contact_card_rows(PDO $pdo, string $contactId, int $cap): array
{
    $repo = flow_deal_repo($pdo);
    $rows = array_values(array_filter(
        $repo->forContact($contactId, $cap),
        static fn (array $d): bool => !function_exists('flow_record_company_allowed') || flow_record_company_allowed($d['company'] ?? null)
    ));

    return ['total' => $repo->countForContact($contactId), 'rows' => $rows];
}
