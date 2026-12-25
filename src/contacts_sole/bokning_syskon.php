<?php

declare(strict_types=1);

/**
 * Bokningar: syskonkarta, kanaluppslag, val av namn och rader.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Namn utan mejl, telefon och gata ska inte bli en ny kontakt.
 * En bokning från en order har ofta bara namnet kvar på raden.
 *
 * @param array{email?:string,phone?:string,street_key?:string} $hint
 */
function flow_contacts_sole_booking_link_skips_create(array $hint): bool
{
    return trim((string) ($hint['email'] ?? '')) === ''
        && trim((string) ($hint['phone'] ?? '')) === ''
        && trim((string) ($hint['street_key'] ?? '')) === '';
}

/**
 * booking_id → mängd av contact_id på ordern och påminnelser som redan pekar på bokningen.
 * En fråga per lager och request. Kalendern läser inte hela kontaktregistret för det här.
 *
 * @return array<int, array<string, true>>
 */
function flow_contacts_sole_booking_sibling_map(): array
{
    if (isset($GLOBALS['_FLOW_BOOKING_SIBLING_MAP']) && is_array($GLOBALS['_FLOW_BOOKING_SIBLING_MAP'])) {
        /** @var array<int, array<string, true>> $cached */
        $cached = $GLOBALS['_FLOW_BOOKING_SIBLING_MAP'];

        return $cached;
    }
    $map = [];
    $add = static function (int $bookingId, string $contactId) use (&$map): void {
        $contactId = trim($contactId);
        if ($bookingId <= 0 || $contactId === '') {
            return;
        }
        if (!isset($map[$bookingId]) || !is_array($map[$bookingId])) {
            $map[$bookingId] = [];
        }
        $map[$bookingId][$contactId] = true;
    };
    $ordersRead = false;
    $pdo = function_exists('flow_purchase_sql_live') ? flow_purchase_sql_live() : null;
    if ($pdo instanceof PDO) {
        try {
            $byReminder = [];
            foreach (flow_order_repository()->linkedContactIds($pdo) as $dbRow) {
                if (!is_array($dbRow)) {
                    continue;
                }
                $byReminder[(int) ($dbRow['reminder_id'] ?? 0)] = (string) ($dbRow['contact_id'] ?? '');
            }
            $bookingMap = function_exists('flow_purchase_booking_ids') ? flow_purchase_booking_ids() : [];
            foreach ($bookingMap as $bookingId => $reminderId) {
                $add((int) $bookingId, (string) ($byReminder[(int) $reminderId] ?? ''));
            }
            $ordersRead = true;
        } catch (Throwable) {
            $ordersRead = false;
        }
    }
    if (!$ordersRead && function_exists('flow_purchase_all')) {
        try {
            foreach (flow_purchase_all() as $purchase) {
                if (!is_array($purchase)) {
                    continue;
                }
                $add((int) ($purchase['booking_id'] ?? 0), (string) ($purchase['contact_id'] ?? ''));
            }
        } catch (Throwable) {
            // Orderlagret kan saknas. Bokningen visas ändå.
        }
    }
    $store = function_exists('flow_store') ? flow_store() : null;
    $remindersRead = false;
    if ($store instanceof FlowPdoStore) {
        try {
            $stmt = ReminderRepository::query($store->pdo(), 'rea373b951e');
            if ($stmt !== false) {
                $remindersRead = true;
                foreach ($stmt as $dbRow) {
                    if (!is_array($dbRow)) {
                        continue;
                    }
                    $add((int) ($dbRow['booking_id'] ?? 0), (string) ($dbRow['contact_id'] ?? ''));
                }
            }
        } catch (Throwable) {
            $remindersRead = false;
        }
    }
    if (!$remindersRead && $store instanceof FlowStore) {
        foreach ($store->listReminders(true) as $reminder) {
            if (!is_array($reminder)) {
                continue;
            }
            $add((int) ($reminder['booking_id'] ?? 0), (string) ($reminder['contact_id'] ?? ''));
        }
    }
    $GLOBALS['_FLOW_BOOKING_SIBLING_MAP'] = $map;

    return $map;
}

/**
 * Kontakt-id som redan sitter på ordern eller en påminnelse med samma booking_id.
 * Fler än ett id betyder att de pekar åt olika håll: då väljs inget.
 *
 * @return list<string>
 */
function flow_contacts_sole_booking_sibling_ids(int $bookingId): array
{
    if ($bookingId <= 0) {
        return [];
    }
    $map = flow_contacts_sole_booking_sibling_map();
    $ids = $map[$bookingId] ?? null;
    if (!is_array($ids) || $ids === []) {
        return [];
    }

    return array_keys($ids);
}

/**
 * @return array<string, mixed>|false|null false när träffen är tvetydig
 */
function flow_contacts_sole_channel_lookup(string $kind, string $value): array|false|null
{
    if ($value === '' || ($kind !== 'email' && $kind !== 'phone')) {
        return null;
    }
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'] = [];
    }
    // Per kund: samma e-post i en annan tenant får aldrig träffa en cachad kontakt härifrån (#1120).
    $cacheKey = (function_exists('flow_tenant_id') ? flow_tenant_id() : 0) . "\n" . $kind . "\n" . $value;
    if (array_key_exists($cacheKey, $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'])) {
        $cached = $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'][$cacheKey];

        return is_array($cached) || $cached === false ? $cached : null;
    }
    $ids = [];
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if ($sql instanceof FlowPdoContactStore) {
        $rows = $kind === 'email' ? $sql->findByEmail($value) : $sql->findByPhone($value);
        foreach ($rows as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $id = trim((string) ($hit['id'] ?? ''));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
    } elseif ($kind === 'email') {
        $pdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
        if ($pdo instanceof PDO) {
            try {
                foreach (flow_contacts_repo($pdo)->distinctContactIdsByEmail(mb_substr($value, 0, 191), 3) as $dbRow) {
                    if (!is_array($dbRow)) {
                        continue;
                    }
                    $id = trim((string) ($dbRow['contact_id'] ?? ''));
                    if ($id !== '') {
                        $ids[$id] = true;
                    }
                }
            } catch (Throwable) {
                $ids = [];
            }
        }
    }
    $soleSql = function_exists('flow_kontakter_sql_is_sole_source') && flow_kontakter_sql_is_sole_source();
    if ($ids === [] && !$soleSql) {
        // Sidan avkodar inte hela JSON-registret för ett mejl eller ett nummer.
        if (function_exists('flow_schema_request_skips_ddl') && flow_schema_request_skips_ddl()) {
            $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'][$cacheKey] = null;

            return null;
        }
        $index = flow_contacts_sole_json_channel_index();
        $mapped = $index[$kind][$value] ?? null;
        if ($mapped === '') {
            $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'][$cacheKey] = false;

            return false;
        }
        if (is_string($mapped) && $mapped !== '') {
            $ids[$mapped] = true;
        }
    }
    if (count($ids) > 1) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'][$cacheKey] = false;

        return false;
    }
    if (count($ids) === 1) {
        $contact = flow_contacts_sole_linked_contact((string) array_key_first($ids));
        $result = is_array($contact) ? $contact : null;
        $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'][$cacheKey] = $result;

        return $result;
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_HITS'][$cacheKey] = null;

    return null;
}

/**
 * Mejl- och telefonindex för JSON-registret. Byggs en gång per request,
 * och bara när en olänkad bokning saknar syskon och SQL-indexet inte svarar.
 *
 * @return array{email:array<string, string>,phone:array<string, string>}
 */
function flow_contacts_sole_json_channel_index(): array
{
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_INDEX']) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_INDEX'])) {
        /** @var array{email:array<string, string>,phone:array<string, string>} $cached */
        $cached = $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_INDEX'];

        return $cached;
    }
    $index = ['email' => [], 'phone' => []];
    $rows = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
        if ($email !== '') {
            $index['email'][$email] = !isset($index['email'][$email]) || $index['email'][$email] === $id ? $id : '';
        }
        $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
        if ($phone !== '') {
            $index['phone'][$phone] = !isset($index['phone'][$phone]) || $index['phone'][$phone] === $id ? $id : '';
        }
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_CHANNEL_INDEX'] = $index;

    return $index;
}

/**
 * Exakt en kontakt med mejlet eller telefonen. Namn används inte.
 * Tvetydig mejlträff lämnas, även om telefonen skulle träffa en.
 *
 * @return array<string, mixed>|null
 */
function flow_contacts_sole_unique_channel_contact(string $email, string $phone): ?array
{
    if (function_exists('flow_kontakt_email')) {
        $email = flow_kontakt_email($email);
    } else {
        $email = strtolower(trim($email));
    }
    if ($email !== '' && function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email)) {
        $email = '';
    }
    if (function_exists('flow_kontakt_phone')) {
        $phone = flow_kontakt_phone($phone);
    } else {
        $phone = trim($phone);
    }
    if ($phone !== '' && function_exists('flow_kontakt_phone_blocked') && flow_kontakt_phone_blocked($phone)) {
        $phone = '';
    }
    if ($email !== '') {
        $found = flow_contacts_sole_channel_lookup('email', $email);
        if ($found === false) {
            return null;
        }
        if (is_array($found)) {
            return $found;
        }
    }
    if ($phone !== '') {
        $found = flow_contacts_sole_channel_lookup('phone', $phone);
        if (is_array($found)) {
            return $found;
        }
    }

    return null;
}

/**
 * Kontakten kalendern ska visa, och om Spara får byta bokningens contact_id.
 * En riktig länk vinner. Saknas den, eller är den bara ett namn, används
 * orderns eller påminnelsens contact_id när exakt ett id finns.
 * Skriver inte.
 *
 * @param array<string, mixed> $row
 * @return array{contact:array<string, mixed>,view:array<string, mixed>,id:string,repoint:bool}|null
 */
function flow_contacts_sole_booking_pick(array $row): ?array
{
    if (!flow_contacts_sole()) {
        return null;
    }
    $storedId = trim((string) ($row['contact_id'] ?? ''));
    $stored = $storedId !== '' ? flow_contacts_sole_linked_contact($storedId) : null;
    if (is_array($stored) && !flow_contacts_sole_contact_hollow($stored)) {
        return flow_contacts_sole_booking_pack($stored, $row, false);
    }
    $siblings = flow_contacts_sole_booking_sibling_ids((int) ($row['id'] ?? 0));
    if (count($siblings) === 1) {
        $sibling = flow_contacts_sole_linked_contact($siblings[0]);
        if (is_array($sibling)) {
            $siblingId = trim((string) ($sibling['id'] ?? ''));

            return flow_contacts_sole_booking_pack($sibling, $row, $siblingId !== '' && $siblingId !== $storedId);
        }
    }
    if (count($siblings) > 1) {
        return is_array($stored) ? flow_contacts_sole_booking_pack($stored, $row, false) : null;
    }
    if (is_array($stored)) {
        return flow_contacts_sole_booking_pack($stored, $row, false);
    }
    $channel = flow_contacts_sole_unique_channel_contact(
        (string) ($row['email'] ?? ''),
        (string) ($row['phone'] ?? '')
    );
    if (is_array($channel)) {
        return flow_contacts_sole_booking_pack($channel, $row, true);
    }

    return null;
}

/**
 * @param array<string, mixed> $contact
 * @param array<string, mixed> $row
 * @return array{contact:array<string, mixed>,view:array<string, mixed>,id:string,repoint:bool}
 */
function flow_contacts_sole_booking_pack(array $contact, array $row, bool $repoint): array
{
    $view = flow_contacts_sole_view_from_contact($contact);
    $id = trim((string) ($contact['id'] ?? $view['id'] ?? ''));
    $view['id'] = $id;
    $view['name'] = flow_contacts_sole_resolve_display_name(
        $contact,
        (string) $view['name'],
        flow_contacts_sole_row_stored_names($row),
        array_merge([(string) $view['email']], flow_contacts_sole_row_emails($row)),
        false,
        $id
    );

    return [
        'contact' => $contact,
        'view' => $view,
        'id' => $id,
        'repoint' => $repoint && $id !== '',
    ];
}

/**
 * Namn och väg för en bokning. Samma funktion målar kalendern och
 * contacts.name_source. Kontaktens riktiga namn vinner. Annars används
 * ett riktigt namn på ordern eller påminnelsen som hör till booking_id.
 * Saknas båda och CONTACTS_NAME_CANDIDATE_DISPLAY är på, och det finns
 * exakt ett distinkt kandidatnamn, blir vägen candidate. Flaggan är av
 * som standard: då körs inget kandidatuppslag och vägen blir som utan
 * den reserven. Annars none och paint lämnar kopian som förut.
 * Order-JSON läses bara som reserv. Kandidater slås upp bara när flaggan
 * är på och de behövs, med request-cache per bokning och kontakt.
 * Skriver inte.
 *
 * @param array<string, mixed> $row
 * @return array{name:string,path:string,source_id:?int,contact_id:string,contact_name_real:bool,picked:?array}
 */
function flow_contacts_sole_booking_name_choice(array $row): array
{
    $base = [
        'name' => '',
        'path' => 'none',
        'source_id' => null,
        'contact_id' => '',
        'contact_name_real' => false,
        'picked' => null,
    ];
    if (!flow_contacts_sole()) {
        return $base;
    }
    $picked = flow_contacts_sole_booking_pick($row);
    if ($picked === null) {
        return $base;
    }
    $contact = is_array($picked['contact'] ?? null) ? $picked['contact'] : [];
    $contactId = trim((string) ($picked['id'] ?? ''));
    $emails = flow_contacts_sole_contact_emails($contact);
    $best = flow_contacts_sole_best_owner_name($contact, $emails);
    $real = $best !== '' && flow_contacts_sole_name_is_real($best, $emails);
    $base['picked'] = $picked;
    $base['contact_id'] = $contactId;
    $base['contact_name_real'] = $real;
    if ($real) {
        // Riktigt namn är inte en reserv. Orderns JSON läses inte.
        $base['name'] = $best;
        $base['path'] = 'contact';

        return $base;
    }
    $linked = flow_contacts_sole_linked_stored_names($contactId, (int) ($row['id'] ?? 0), $emails);
    $path = (string) ($linked['path'] ?? 'none');
    $linkedName = trim((string) ($linked['name'] ?? ''));
    $sourceId = (int) ($linked['source_id'] ?? 0);
    if (($path === 'linked_order' || $path === 'linked_reminder') && $linkedName !== '' && $sourceId > 0) {
        $base['name'] = $linkedName;
        $base['path'] = $path;
        $base['source_id'] = $sourceId;

        return $base;
    }
    // Flaggan av: inget kandidatuppslag och ingen require. Vägen är som utan reserven.
    if (flow_contacts_name_candidate_display()) {
        if (!function_exists('flow_contacts_name_candidates_unique_name')) {
            require_once dirname(__DIR__) . '/contacts_name_candidates.php';
        }
        if (function_exists('flow_contacts_name_candidates_unique_name')) {
            $cand = flow_contacts_name_candidates_unique_name($row);
            if ($cand !== '') {
                $base['name'] = $cand;
                $base['path'] = 'candidate';

                return $base;
            }
        }
    }
    $view = is_array($picked['view'] ?? null) ? $picked['view'] : [];
    $base['name'] = trim((string) ($view['name'] ?? ''));

    return $base;
}

/**
 * Riktigt namn på ordern eller påminnelsen som pekar på booking_id.
 * Order före påminnelse när båda har ett fullständigt namn. Ett
 * fullständigt namn vinner över ett ensamt ord, i id-ordning.
 * Läser namnfält, inte orderns payload. Orderraderna hämtas en gång
 * per kontakt och bokning i requesten.
 *
 * @param list<string> $emails
 * @return array{names:list<string>,emails:list<string>,name:string,path:string,source_id:?int}
 */
function flow_contacts_sole_booking_linked_names(int $bookingId, array $emails = [], string $contactId = ''): array
{
    $empty = ['names' => [], 'emails' => [], 'name' => '', 'path' => 'none', 'source_id' => null];
    if ($bookingId <= 0) {
        return $empty;
    }
    $packed = [];
    foreach (flow_contacts_sole_booking_order_cached_rows($contactId, $bookingId) as $row) {
        $packed[] = ['path' => 'linked_order', 'id' => (int) $row['id'], 'names' => $row['names'], 'emails' => $row['emails']];
    }
    foreach (flow_contacts_sole_booking_reminder_rows($bookingId) as $row) {
        $packed[] = ['path' => 'linked_reminder', 'id' => (int) $row['id'], 'names' => $row['names'], 'emails' => $row['emails']];
    }
    $choose = static function (bool $fullOnly) use ($packed, $emails): ?array {
        foreach ($packed as $row) {
            if ((int) $row['id'] <= 0) {
                continue;
            }
            $rowEmails = flow_contacts_sole_clean_emails(array_merge($emails, is_array($row['emails']) ? $row['emails'] : []));
            $name = flow_contacts_sole_first_real_name(is_array($row['names']) ? $row['names'] : [], $rowEmails, $fullOnly);
            if ($name === '') {
                continue;
            }

            return [
                'names' => is_array($row['names']) ? $row['names'] : [],
                'emails' => $rowEmails,
                'name' => $name,
                'path' => (string) $row['path'],
                'source_id' => (int) $row['id'],
            ];
        }

        return null;
    };
    $hit = $choose(true) ?? $choose(false);

    return $hit ?? $empty;
}

/** CONTACTS_NAME_CANDIDATE_DISPLAY. Standard av, samma källor som övriga flaggor. */
function flow_contacts_name_candidate_display(): bool
{
    if (!function_exists('flow_flag_effective')) {
        return false;
    }
    $flag = flow_flag_effective('CONTACTS_NAME_CANDIDATE_DISPLAY');

    return (int) ($flag['value'] ?? 0) === 1;
}

/**
 * Orderrader för en bokning, cachade på contact_id under requesten.
 * Bokningens id ligger inuti kontakten så två bokningar inte delar namn.
 *
 * @return list<array{id:int,names:list<string>,emails:list<string>}>
 */
function flow_contacts_sole_booking_order_cached_rows(string $contactId, int $bookingId): array
{
    $contactId = trim($contactId);
    if ($contactId !== '' && $bookingId > 0) {
        $bag = $GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'] ?? null;
        if (is_array($bag) && isset($bag[$contactId]) && is_array($bag[$contactId]) && array_key_exists($bookingId, $bag[$contactId]) && is_array($bag[$contactId][$bookingId])) {
            return $bag[$contactId][$bookingId];
        }
    }
    $rows = flow_contacts_sole_booking_order_rows($bookingId);
    if ($contactId === '' || $bookingId <= 0) {
        return $rows;
    }
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'] = [];
    }
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'][$contactId]) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'][$contactId])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'][$contactId] = [];
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER'][$contactId][$bookingId] = $rows;

    return $rows;
}

/**
 * @return list<array{id:int,names:list<string>,emails:list<string>}>
 */
function flow_contacts_sole_booking_order_rows(int $bookingId): array
{
    if ($bookingId <= 0 || !function_exists('flow_purchase_sql_live')) {
        return [];
    }
    try {
        $pdo = flow_purchase_sql_live();
        if (!$pdo instanceof PDO) {
            return [];
        }
        if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER_CALLS'])) {
            $GLOBALS['_FLOW_CONTACTS_SOLE_BOOKING_ORDER_CALLS']++;
        }
        $mysql = function_exists('flow_sql_purchases_is_mysql')
            ? flow_sql_purchases_is_mysql($pdo)
            : $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $text = static function (string $path) use ($mysql): string {
            if ($mysql) {
                $extract = "JSON_UNQUOTE(JSON_EXTRACT(payload, '" . $path . "'))";

                return "IF(JSON_VALID(payload), NULLIF(" . $extract . ", 'null'), NULL)";
            }
            $extract = "json_extract(payload, '" . $path . "')";

            return "CASE WHEN JSON_VALID(payload) THEN NULLIF(" . $extract . ", 'null') END";
        };
        $bookingExpr = $mysql
            ? "CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.booking_id')) AS UNSIGNED)"
            : "CAST(json_extract(payload, '$.booking_id') AS INTEGER)";
        $select = 'reminder_id, '
            . $text('$.huvudsokande') . ' AS huvudsokande, '
            . $text('$.customer_name') . ' AS customer_name, '
            . $text('$.name') . ' AS name, '
            . $text('$.applicant.name') . ' AS applicant_name, '
            . $text('$.email') . ' AS email, '
            . $text('$.applicant.email') . ' AS applicant_email';
        $out = [];
        foreach (flow_order_repository()->nameRowsForBooking($pdo, $select, $bookingExpr, $bookingId) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['reminder_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $names = [];
            foreach (['huvudsokande', 'customer_name', 'name', 'applicant_name'] as $key) {
                $name = flow_contacts_sole_linked_text($row[$key] ?? null);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
            $mail = [];
            foreach (['email', 'applicant_email'] as $key) {
                $email = flow_contacts_sole_linked_text($row[$key] ?? null);
                if ($email !== '') {
                    $mail[] = $email;
                }
            }
            $out[] = ['id' => $id, 'names' => $names, 'emails' => $mail];
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}
