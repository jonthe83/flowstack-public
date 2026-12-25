<?php

declare(strict_types=1);

/**
 * Påminnelselistan, laddning av bolag, diagnos och kontaktens produktuppslag.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Klara-listan visar så här många rader först; resten via «Visa fler». */
const FLOW_REMINDER_DONE_PAGE = 50;
/** Sync får känna till så här många redan ritade kort. HTML byggs bara för de som ändrats, högst en sida. */
const FLOW_REMINDER_SYNC_WINDOW = 200;
/** flow_prune_due läser intervallet. Sidan och tick raderar inte klara påminnelser. */
const FLOW_REMINDER_PRUNE_INTERVAL = 600;
/** Högst så här många Lantmäteri-uppslag av ort per sidladdning. */
const FLOW_REMINDER_ORT_LOOKUPS_PER_REQUEST = 1;
/** Ort som inte hittades slås upp igen tidigast efter så här många sekunder. */
const FLOW_REMINDER_ORT_MISS_TTL = 604800;
/** Flik- och personräknare återanvänds så här länge. Skrivning tömmer cachen. Listan själv läses varje gång. */
const FLOW_REMINDER_COUNT_TTL = 600;

function flow_list_reminders(FlowStore $store, bool $includeCompleted = true, ?string $company = null, ?string $person = null, ?int $limit = null, int $offset = 0, bool $withNote = true): array
{
    $company = $company !== null ? (flow_normalize_company($company) ?? null) : null;
    $person = $person !== null ? trim($person) : null;
    if ($person === '') {
        $person = null;
    }
    if ($store instanceof FlowPdoStore && ($company !== null || $person !== null)) {
        $rows = $store->listRemindersFiltered($includeCompleted, $company, $person, $limit, $offset, $withNote);
    } elseif ($store instanceof FlowPdoStore) {
        $rows = $store->listReminders($includeCompleted, $limit, $offset, $withNote);
    } elseif ($store instanceof FlowJsonStore) {
        $rows = $store->listReminders($includeCompleted);
        if ($company !== null || $person !== null) {
            $rows = array_values(array_filter(
                $rows,
                static function (array $row) use ($company, $person): bool {
                    if ($company !== null && flow_reminder_company($row) !== $company) {
                        return false;
                    }
                    return $person === null || flow_reminder_matches_who($row, $person);
                }
            ));
        }
        $rows = flow_rows_limit($rows, $limit, $offset);
    } else {
        $rows = $store->listReminders($includeCompleted);
        if ($company !== null || $person !== null) {
            $rows = array_values(array_filter(
                $rows,
                static function (array $row) use ($company, $person): bool {
                    if ($company !== null && flow_reminder_company($row) !== $company) {
                        return false;
                    }
                    return $person === null || flow_reminder_matches_who($row, $person);
                }
            ));
        }
        if ($limit !== null && $limit > 0) {
            $rows = flow_rows_limit($rows, $limit, $offset);
        }
    }
    $live = [];
    foreach ($rows as $row) {
        if (!is_array($row) || flow_reminder_is_trashed($row)) {
            continue;
        }
        if (!$withNote && $store instanceof FlowPdoStore) {
            $row['_flow_list_slim'] = true;
        }
        $live[] = $row;
    }

    return $live;
}

/**
 * Bolagets lista till Påminnelser. Utan sök hoppas note över i SQL.
 * Anteckningen hämtas sedan bara för raderna som ritas.
 *
 * @return list<array<string, mixed>>
 */
function flow_reminders_load_company(FlowStore $store, ?string $company, string $search): array
{
    $company = flow_normalize_company($company) ?? (function_exists('flow_selected_company') ? flow_selected_company() : flow_company_first());
    $needle = trim($search);
    $started = microtime(true);
    $candidates = $needle !== ''
        && $store instanceof FlowPdoStore
        && flow_reminder_note_search_fast($needle)
        && flow_reminder_note_search_ci($store->pdo());
    $rows = flow_list_reminders($store, true, $company, null, null, 0, $needle !== '' && !$candidates);
    if ($candidates) {
        // Bara de rader SQL pekar ut får anteckning. Övriga rader saknar den, och de kan inte träffa på den.
        $notes = flow_reminder_note_candidates($store->pdo(), $needle);
        foreach ($rows as $i => $row) {
            $id = (int) ($row['id'] ?? 0);
            if (!array_key_exists($id, $notes)) {
                continue;
            }
            $raw = $notes[$id];
            $rows[$i]['note'] = $raw === null || $raw === '' ? null : (string) $raw;
            unset($rows[$i]['_flow_list_slim']);
        }
    }
    flow_reminder_list_diag_note('list', microtime(true) - $started, count($rows));

    return $rows;
}

/**
 * Sök med ett ASCII-ord utan blanksteg. Träffen kan då inte spänna över två fält (fälten skiljs med blanksteg),
 * så anteckningen går att utelämna för rader som inte är kandidater.
 */
function flow_reminder_note_search_fast(string $needle): bool
{
    return $needle !== '' && preg_match('/[\s\x80-\xFF]/', $needle) !== 1;
}

/**
 * Kandidatfrågan (LIKE) får bara användas där ASCII-bokstäver jämförs skiftlägesoberoende.
 * SQLite: LIKE är det för ASCII. MySQL/MariaDB: kollationen på note måste vara _ci. Annars läses alla anteckningar som förr.
 */
function flow_reminder_note_search_ci(PDO $pdo): bool
{
    static $mysqlCi = null;
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        return true;
    }
    if ($driver !== 'mysql') {
        return false;
    }
    if ($mysqlCi === null) {
        try {
            $stmt = ReminderRepository::queryLiteral($pdo, "SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reminders' AND COLUMN_NAME = 'note'");
            $name = $stmt ? $stmt->fetchColumn() : false;
            $mysqlCi = is_string($name) && str_ends_with($name, '_ci');
        } catch (Throwable) {
            $mysqlCi = false;
        }
    }

    return $mysqlCi;
}

/**
 * Anteckningar för kandidaterna. Filtret är överurval: mb_strtolower gör bara K (U+212A) och İ (U+0130) till ASCII-bokstäver,
 * och de två mönstren fångar dem. Fast PHP-filtret avgör träffen.
 *
 * @return array<int, mixed> id => rå note
 */
function flow_reminder_note_candidates(PDO $pdo, string $needle): array
{
    $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle);

    return ReminderRepository::noteCandidates($pdo, '%' . $escaped . '%', "%\u{212A}%", "%\u{0130}%");
}

/**
 * Sätter tillbaka note på de rader listan ritade. Övriga fält och ordning står kvar.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function flow_reminders_fill_bodies(FlowStore $store, array $rows): array
{
    $started = microtime(true);
    $ids = [];
    $slim = false;
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['_flow_list_slim'])) {
            continue;
        }
        $slim = true;
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    $found = [];
    if ($ids !== [] && $store instanceof FlowPdoStore) {
        $found = $store->reminderRowsByIds(array_values($ids));
    }
    if (!$slim) {
        flow_reminder_list_diag_note('fill', microtime(true) - $started, 0);

        return $rows;
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            $out[] = $row;
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        $full = $found[$id] ?? null;
        if (is_array($full)) {
            if (!empty($row['_flow_open_extra'])) {
                $full['_flow_open_extra'] = true;
            }
            $out[] = $full;
            continue;
        }
        unset($row['_flow_list_slim']);
        $out[] = $row;
    }
    flow_reminder_list_diag_note('fill', microtime(true) - $started, count($ids));

    return $out;
}

/** Minnesnotering för listans tider. Skriver ingen fil och skickar inget. */
function flow_reminder_list_diag_note(string $key, float $seconds, int $rows = 0): void
{
    if (empty($GLOBALS['_FLOW_REMINDER_LIST_DIAG'])) {
        return;
    }
    $key = preg_replace('/[^a-z0-9_-]/i', '', $key) ?? '';
    if ($key === '') {
        return;
    }
    if (!isset($GLOBALS['_FLOW_REMINDER_LIST_DIAG_ROWS']) || !is_array($GLOBALS['_FLOW_REMINDER_LIST_DIAG_ROWS'])) {
        $GLOBALS['_FLOW_REMINDER_LIST_DIAG_ROWS'] = [];
    }
    $GLOBALS['_FLOW_REMINDER_LIST_DIAG_ROWS'][$key] = [
        'ms' => round(max(0, $seconds) * 1000, 1),
        'rows' => $rows,
    ];
    if (function_exists('flow_timing_span')) {
        flow_timing_span('rem_' . $key, $seconds);
    }
}

/** @return array<string, array{ms:float,rows:int}> */
function flow_reminder_list_diag(): array
{
    $raw = $GLOBALS['_FLOW_REMINDER_LIST_DIAG_ROWS'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $key => $row) {
        if (!is_string($key) || !is_array($row)) {
            continue;
        }
        $out[$key] = [
            'ms' => (float) ($row['ms'] ?? 0),
            'rows' => (int) ($row['rows'] ?? 0),
        ];
    }

    return $out;
}

/** Alla listor, öppna och klara. Sidvisning i gränssnittet används inte. */
function flow_reminders_every(FlowStore $store, ?int $limit = null, int $offset = 0): array
{
    if ($store instanceof FlowPdoStore || $store instanceof FlowJsonStore) {
        $rows = $store->listEveryReminder($limit, $offset);
        return is_array($rows) ? array_values($rows) : [];
    }
    if (method_exists($store, 'listEveryReminder')) {
        $rows = $store->listEveryReminder();
        return is_array($rows) ? array_values($rows) : [];
    }
    return $store->listReminders(true);
}

function flow_reminder_is_trashed(array $row): bool
{
    if (trim((string) ($row['deleted_at'] ?? '')) !== '') {
        return true;
    }
    return !empty($row['trashed']);
}

/** Synlig rad. Papperskorgen och ett okänt id är inte en befintlig påminnelse. */
function flow_reminder_live_by_id(int $id): ?array
{
    if ($id < 1 || !function_exists('flow_get_reminder') || !function_exists('flow_store')) {
        return null;
    }
    try {
        $row = flow_get_reminder(flow_store(), $id);
    } catch (Throwable) {
        return null;
    }
    if (!is_array($row) || flow_reminder_is_trashed($row)) {
        return null;
    }

    return $row;
}

function flow_reminder_phone_key(string $phone): string
{
    $norm = flow_norm_phone($phone);
    if ($norm !== '') {
        return ltrim(substr($norm, 3), '0');
    }
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '46') && strlen($digits) > 9) {
        $digits = substr($digits, 2);
    }
    return ltrim($digits, '0');
}

/**
 * Nålar för produkt i rubrik och taggar. Samma ordning som flow_inkorg_reminder_offer.
 *
 * @return list<string>
 */
function flow_reminder_offer_needles(string $offer): array
{
    return match ($offer) {
        'sol' => ['solcell'],
        'batteri' => ['batter'],
        'laddbox' => ['elbil', 'laddbox', 'laddare'],
        default => [],
    };
}

/**
 * Uppslag på index reminders_contact_id, sedan produkt i rubrik och taggar.
 * Produkten är ingen kolumn. PHP bekräftar träffen med flow_inkorg_reminder_offer.
 *
 * @return array{0:string,1:list<string>}
 */
function flow_reminder_contact_product_sql(string $driver, string $offer): array
{
    $needles = flow_reminder_offer_needles($offer);
    if ($needles === []) {
        return ['', []];
    }
    $expr = $driver === 'mysql'
        ? "LOWER(CONCAT(IFNULL(title, ''), ' ', IFNULL(tags, '')))"
        : "lower(ifnull(title, '') || ' ' || ifnull(tags, ''))";
    $piece = $driver === 'mysql'
        ? 'LOCATE(?, ' . $expr . ') > 0'
        : 'instr(' . $expr . ', ?) > 0';
    $parts = array_fill(0, count($needles), $piece);

    return [
        flow_reminder_sql('r9fc3ee0ac0') . implode(' OR ', $parts) . ')',
        $needles,
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function flow_reminder_rows_for_contact_product(FlowStore $store, string $contactId, string $offer): array
{
    if ($store instanceof FlowPdoStore) {
        $driver = (string) $store->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        [$sql, $needles] = flow_reminder_contact_product_sql($driver === 'mysql' ? 'mysql' : 'sqlite', $offer);
        if ($sql === '') {
            return [];
        }
        $stmt = ReminderRepository::prepareLiteral($store->pdo(), $sql);
        $stmt->execute(array_merge([flow_tenant_param(), $contactId], $needles));
        $fetched = $stmt->fetchAll();
        $GLOBALS['_FLOW_REMINDER_PRODUCT_SQL'] = (int) ($GLOBALS['_FLOW_REMINDER_PRODUCT_SQL'] ?? 0) + 1;
        $rows = [];
        foreach (is_array($fetched) ? $fetched : [] as $row) {
            if (is_array($row)) {
                $rows[] = flow_hydrate_reminder($row);
            }
        }

        return $rows;
    }
    $GLOBALS['_FLOW_REMINDER_PRODUCT_SCAN'] = (int) ($GLOBALS['_FLOW_REMINDER_PRODUCT_SCAN'] ?? 0) + 1;
    $rows = [];
    foreach (flow_reminders_every($store) as $row) {
        if (!is_array($row) || trim((string) ($row['contact_id'] ?? '')) !== $contactId) {
            continue;
        }
        if (flow_inkorg_reminder_offer($row) !== $offer) {
            continue;
        }
        $rows[] = $row;
    }

    return $rows;
}

/**
 * Öppen rad vinner över en klar. Annars den äldsta.
 *
 * @param array<string, mixed>|null $best
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_reminder_prefer_customer_product(?array $best, array $row): array
{
    if ($best === null) {
        return $row;
    }
    $bestOpen = empty($best['completed_at']);
    $rowOpen = empty($row['completed_at']);
    if ($rowOpen && !$bestOpen) {
        return $row;
    }
    if ($rowOpen === $bestOpen && (int) ($row['id'] ?? 0) < (int) ($best['id'] ?? 0)) {
        return $row;
    }

    return $best;
}

/**
 * Samma kund och samma produkt, i alla påminnelser utom papperskorgen.
 * CONTACTS_SOLE med contact_id matchar bara den kontakten, via index reminders_contact_id.
 * Utan contact_id söks e-post och telefon i alla listor, även klara rader.
 * Träffar som tillhör olika kontakter slås inte ihop. Utan flaggan gäller kontakt, e-post eller telefon.
 * Öppen rad vinner över en klar. Annars den äldsta. Befintlig contact_id skrivs inte om.
 *
 * @param array<string, mixed> $details
 */
function flow_reminder_find_customer_product(FlowStore $store, string $title, array $details): ?array
{
    if (!function_exists('flow_inkorg_reminder_offer')) {
        return null;
    }
    $offer = flow_inkorg_reminder_offer(['title' => $title, 'tags' => $details['tags'] ?? []]);
    if ($offer === '') {
        return null;
    }
    $wantContact = trim((string) ($details['contact_id'] ?? ''));
    $sole = function_exists('flow_contacts_sole') && flow_contacts_sole();
    if ($sole && $wantContact !== '') {
        $best = null;
        foreach (flow_reminder_rows_for_contact_product($store, $wantContact, $offer) as $row) {
            if (!is_array($row) || flow_reminder_is_trashed($row) || (int) ($row['id'] ?? 0) < 1) {
                continue;
            }
            if (trim((string) ($row['contact_id'] ?? '')) !== $wantContact) {
                continue;
            }
            if (flow_inkorg_reminder_offer($row) !== $offer) {
                continue;
            }
            $best = flow_reminder_prefer_customer_product($best, $row);
        }

        return $best;
    }
    $wantEmail = mb_strtolower(trim((string) ($details['email'] ?? '')));
    if ($wantEmail !== '' && function_exists('flow_follow_internal_address') && flow_follow_internal_address($wantEmail)) {
        $wantEmail = '';
    }
    $wantPhone = flow_reminder_phone_key((string) ($details['phone'] ?? ''));
    if ($wantEmail === '' && $wantPhone === '' && $wantContact === '') {
        return null;
    }
    $GLOBALS['_FLOW_REMINDER_PRODUCT_SCAN'] = (int) ($GLOBALS['_FLOW_REMINDER_PRODUCT_SCAN'] ?? 0) + 1;
    $best = null;
    $candidates = [];
    $seenContacts = [];
    foreach (flow_reminders_every($store) as $row) {
        if (!is_array($row) || flow_reminder_is_trashed($row) || (int) ($row['id'] ?? 0) < 1) {
            continue;
        }
        if (flow_inkorg_reminder_offer($row) !== $offer) {
            continue;
        }
        $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
        $phone = flow_reminder_phone_key((string) ($row['phone'] ?? ''));
        $contact = trim((string) ($row['contact_id'] ?? ''));
        $byContact = $wantContact !== '' && $contact !== '' && $contact === $wantContact;
        $byEmail = $wantEmail !== '' && $email !== '' && $email === $wantEmail;
        $byPhone = $wantPhone !== '' && $phone !== '' && $phone === $wantPhone;
        if ($byPhone && !$byEmail && !$byContact && function_exists('flow_inkorg_party_names_agree')) {
            $wantName = (string) ($details['customer_name'] ?? '');
            $rowName = (string) ($row['customer_name'] ?? '');
            if (!flow_inkorg_party_names_agree($wantName, $rowName)) {
                $byPhone = false;
            }
        }
        if (!($byContact || $byEmail || $byPhone)) {
            continue;
        }
        // E-post och telefon får inte slå ihop två olika kontakter.
        if ($sole && $contact !== '') {
            $seenContacts[$contact] = true;
        }
        $candidates[] = $row;
    }
    if ($sole && $wantContact === '' && count($seenContacts) > 1) {
        $candidates = array_values(array_filter(
            $candidates,
            static fn (array $row): bool => trim((string) ($row['contact_id'] ?? '')) === ''
        ));
    }
    foreach ($candidates as $row) {
        $best = flow_reminder_prefer_customer_product($best, $row);
    }

    return $best;
}
