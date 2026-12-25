<?php

declare(strict_types=1);

/**
 * Länkade namn och visningsnamn för påminnelser och inköp.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sant när ett riktigt namn fortfarande kan ligga på en order eller en
 * annan påminnelse. Ett redan fullständigt namn behöver inget uppslag:
 * namn med mellanslag slås inte ut av fler e-postadresser.
 *
 * @param array<string, mixed>|null $contact
 * @param list<string> $stored
 * @param list<string> $emails
 */
function flow_contacts_sole_needs_linked_names(?array $contact, string $contactName, array $stored, array $emails, bool $allowStoredWhenEmpty, string $contactId): bool
{
    [$contactName, $emails, $contactId, $candidates] = flow_contacts_sole_display_parts($contact, $contactName, $stored, $emails, $contactId);
    if ($contactId === '') {
        return false;
    }
    if ($contactName !== '' && flow_contacts_sole_name_is_real($contactName, $emails)) {
        return false;
    }
    if ($contactName === '' && !$allowStoredWhenEmpty) {
        return false;
    }
    if (flow_contacts_sole_first_real_name($candidates, $emails, true) !== '') {
        return false;
    }

    return true;
}

/**
 * Synliga kort. En fråga för de kontakter som fortfarande saknar namn.
 *
 * @param list<array<string, mixed>> $rows
 */
function flow_contacts_sole_prefetch_reminder_names(array $rows): void
{
    if (!flow_contacts_sole()) {
        return;
    }
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = trim((string) ($row['contact_id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $contact = flow_contacts_sole_linked_contact($id);
        if (!is_array($contact)) {
            continue;
        }
        $view = flow_contacts_sole_view_from_contact($contact);
        if (!flow_contacts_sole_needs_linked_names(
            $contact,
            (string) $view['name'],
            flow_contacts_sole_row_stored_names($row),
            array_merge([(string) $view['email']], flow_contacts_sole_row_emails($row)),
            false,
            $id
        )) {
            continue;
        }
        $ids[$id] = $id;
    }
    if ($ids === []) {
        return;
    }
    flow_contacts_sole_prefetch_linked_names(array_values($ids));
}

/**
 * @param list<string> $contactIds
 */
function flow_contacts_sole_prefetch_linked_names(array $contactIds): void
{
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'] = [];
    }
    $need = [];
    foreach ($contactIds as $id) {
        $id = trim((string) $id);
        if (function_exists('mb_substr')) {
            $id = mb_substr($id, 0, 64);
        } else {
            $id = substr($id, 0, 64);
        }
        if ($id === '' || isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id])) {
            continue;
        }
        $need[$id] = ['names' => [], 'emails' => []];
    }
    if ($need === []) {
        return;
    }
    foreach ($need as $id => $pack) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id] = $pack;
    }
    $ids = array_keys($need);
    foreach (array_chunk($ids, 80) as $chunk) {
        flow_contacts_sole_linked_names_purchases($chunk);
        flow_contacts_sole_linked_names_reminders($chunk);
    }
}

/**
 * @param list<string> $contactIds
 */
function flow_contacts_sole_linked_names_purchases(array $contactIds): void
{
    if ($contactIds === [] || !function_exists('flow_purchase_sql_live')) {
        return;
    }
    try {
        $pdo = flow_purchase_sql_live();
        if (!$pdo instanceof PDO) {
            return;
        }
        $mysql = function_exists('flow_sql_purchases_is_mysql')
            ? flow_sql_purchases_is_mysql($pdo)
            : $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        // MySQL: JSON_UNQUOTE av JSON null är texten "null", så Påminnelser
        // kan måla det ordet. IF/CASE hoppar över trasig JSON (fel 3141) så
        // en rad inte fäller hela bunten. WHERE JSON_VALID tar bort raden.
        $text = static function (string $path) use ($mysql): string {
            if ($mysql) {
                $extract = "JSON_UNQUOTE(JSON_EXTRACT(payload, '" . $path . "'))";

                return "IF(JSON_VALID(payload), NULLIF(" . $extract . ", 'null'), NULL)";
            }
            $extract = "json_extract(payload, '" . $path . "')";

            return "CASE WHEN JSON_VALID(payload) THEN NULLIF(" . $extract . ", 'null') END";
        };
        $select = 'reminder_id, contact_id, '
            . $text('$.huvudsokande') . ' AS huvudsokande, '
            . $text('$.customer_name') . ' AS customer_name, '
            . $text('$.name') . ' AS name, '
            . $text('$.applicant.name') . ' AS applicant_name, '
            . $text('$.email') . ' AS email, '
            . $text('$.applicant.email') . ' AS applicant_email';
        $stmtRows = flow_order_repository()->nameRowsForContacts($pdo, $select, array_values($contactIds));
        $GLOBALS['_FLOW_CONTACTS_SOLE_PURCHASE_NAME_SQL'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_PURCHASE_NAME_SQL'] ?? 0) + 1;
        foreach ($stmtRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['contact_id'] ?? ''));
            if ($id === '' || !isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id]) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id])) {
                continue;
            }
            flow_contacts_sole_linked_take_row($id, $row, ['huvudsokande', 'customer_name', 'name', 'applicant_name'], ['email', 'applicant_email']);
        }
    } catch (Throwable) {
        // Orderlagret kan saknas i ett test. Visningen fortsätter utan det.
    }
}

/**
 * @param list<string> $contactIds
 */
function flow_contacts_sole_linked_names_reminders(array $contactIds): void
{
    if ($contactIds === []) {
        return;
    }
    $t0 = microtime(true);
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if (!$store instanceof FlowPdoStore) {
            return;
        }
        if (!empty($GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAMES_NO_WINDOW'])) {
            throw new RuntimeException('window');
        }
        $marks = implode(', ', array_fill(0, count($contactIds), '?'));
        $copy = flow_copy_select($store->pdo(), 'reminders', ['customer_name', 'email']);
        $sql = 'SELECT contact_id, customer_name, email FROM ('
            . 'SELECT contact_id, ' . $copy . ', ROW_NUMBER() OVER (PARTITION BY contact_id ORDER BY id) AS flow_n '
            . flow_reminder_sql('ra3dd91c2b2') . $marks . ') AND id > 0'
            . ') flow_named WHERE flow_n <= 40 ORDER BY contact_id, flow_n';
        $stmt = $store->pdo()->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($contactIds)));
        $GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAME_SQL'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAME_SQL'] ?? 0) + 1;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['contact_id'] ?? ''));
            if ($id === '' || !isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id])) {
                continue;
            }
            flow_contacts_sole_linked_take_row($id, $row, ['customer_name'], ['email']);
        }
    } catch (Throwable) {
        flow_contacts_sole_linked_names_reminders_batch($contactIds);
    } finally {
        if (function_exists('flow_timing_span')) {
            flow_timing_span('sole_reminders', microtime(true) - $t0);
        }
    }
}

/**
 * En fråga för alla kontakter när fönsterfunktionen saknas (MySQL 5.7).
 * Högst 40 rader per kontakt, samma gräns som fönstret. Per-kontakt-loopen
 * används bara om den här frågan också faller.
 *
 * @param list<string> $contactIds
 */
function flow_contacts_sole_linked_names_reminders_batch(array $contactIds): void
{
    if ($contactIds === []) {
        return;
    }
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if (!$store instanceof FlowPdoStore) {
            return;
        }
        $marks = implode(', ', array_fill(0, count($contactIds), '?'));
        $sql = 'SELECT contact_id, ' . flow_copy_select($store->pdo(), 'reminders', ['customer_name', 'email']) . flow_reminder_sql('raa9b48f275')
            . $marks . ') AND id > 0 ORDER BY contact_id, id';
        $stmt = $store->pdo()->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], array_values($contactIds)));
        $GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAME_SQL'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAME_SQL'] ?? 0) + 1;
        $seen = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['contact_id'] ?? ''));
            if ($id === '' || !isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id])) {
                continue;
            }
            $seen[$id] = ($seen[$id] ?? 0) + 1;
            if ($seen[$id] > 40) {
                continue;
            }
            flow_contacts_sole_linked_take_row($id, $row, ['customer_name'], ['email']);
        }
    } catch (Throwable) {
        flow_contacts_sole_linked_names_reminders_each($contactIds);
    }
}

/**
 * Samma gräns som den tidigare per-kontakt-frågan när fönsterfunktionen saknas.
 *
 * @param list<string> $contactIds
 */
function flow_contacts_sole_linked_names_reminders_each(array $contactIds): void
{
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
        if (!$store instanceof FlowPdoStore) {
            return;
        }
        $stmt = $store->pdo()->prepare('SELECT ' . flow_copy_select($store->pdo(), 'reminders', ['customer_name', 'email']) . flow_reminder_sql('ra1aa54a8cd'));
        foreach ($contactIds as $id) {
            if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$id])) {
                continue;
            }
            $stmt->execute([flow_tenant_param(), $id]);
            $GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAME_SQL'] = (int) ($GLOBALS['_FLOW_CONTACTS_SOLE_REMINDER_NAME_SQL'] ?? 0) + 1;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                flow_contacts_sole_linked_take_row($id, $row, ['customer_name'], ['email']);
            }
        }
    } catch (Throwable) {
        // Saknad tabell lämnar de namn som redan samlats.
    }
}

/**
 * @param array<string, mixed> $row
 * @param list<string> $nameKeys
 * @param list<string> $emailKeys
 */
function flow_contacts_sole_linked_take_row(string $contactId, array $row, array $nameKeys, array $emailKeys): void
{
    $pack = $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$contactId] ?? null;
    if (!is_array($pack)) {
        return;
    }
    $names = is_array($pack['names'] ?? null) ? $pack['names'] : [];
    $emails = is_array($pack['emails'] ?? null) ? $pack['emails'] : [];
    foreach ($nameKeys as $key) {
        $name = flow_contacts_sole_linked_text($row[$key] ?? null);
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    foreach ($emailKeys as $key) {
        $email = flow_contacts_sole_linked_text($row[$key] ?? null);
        if ($email !== '') {
            $emails[] = $email;
        }
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$contactId] = [
        'names' => $names,
        'emails' => flow_contacts_sole_clean_emails($emails),
    ];
}

/** JSON-objekt och listor är inte namn. En sträng lämnas trimmad. */
function flow_contacts_sole_linked_text(mixed $value): string
{
    if (is_int($value) || is_float($value)) {
        $value = (string) $value;
    }
    if (!is_string($value)) {
        return '';
    }
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '{') || str_starts_with($value, '[')) {
        return '';
    }

    return $value;
}

/**
 * Namn och e-post på ordrar och påminnelser som pekar på samma kontakt.
 * Anropas bara när kontakten och raden själv saknar ett fullständigt namn.
 * Läser namnfält, inte orderns payload.
 * Med bookingId slås bara den bokningens order och påminnelse upp, och
 * svaret får path och source_id. Orderraderna cachas per contact_id i
 * requesten. Påminnelsen läses varje gång.
 *
 * @param list<string> $emails
 * @return array{names:list<string>,emails:list<string>,name?:string,path?:string,source_id?:int|null}
 */
function flow_contacts_sole_linked_stored_names(string $contactId, int $bookingId = 0, array $emails = []): array
{
    if ($bookingId > 0) {
        return flow_contacts_sole_booking_linked_names($bookingId, $emails, $contactId);
    }
    $contactId = trim($contactId);
    $empty = ['names' => [], 'emails' => []];
    if ($contactId === '') {
        return $empty;
    }
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'] = [];
    }
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$contactId]) && is_array($GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$contactId])) {
        return $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$contactId];
    }
    flow_contacts_sole_prefetch_linked_names([$contactId]);
    $pack = $GLOBALS['_FLOW_CONTACTS_SOLE_LINKED_NAMES'][$contactId] ?? $empty;

    return is_array($pack) ? $pack : $empty;
}

/**
 * Visningsnamn. Kontaktpersonens eller ägarens riktiga namn, sedan sparat
 * namn på order eller påminnelse. «Kund» och en e-postlokaldel visas inte
 * när ett riktigt namn finns. Saknas namn blir det e-posten, eller tomt.
 * Ett riktigt kontaktnamn vinner alltid före radens kopia och före länkade
 * namn. Tomt kontaktnamn när reserven är av lämnar visningen tom, så en
 * bokningskopia kan stå kvar. Bokningens reserv från just den bokningens
 * order eller påminnelse väljs i flow_contacts_sole_booking_name_choice.
 *
 * @param array<string, mixed>|null $contact
 * @param list<string> $stored
 * @param list<string> $emails
 */
function flow_contacts_sole_resolve_display_name(?array $contact, string $contactName, array $stored, array $emails, bool $allowStoredWhenEmpty, string $contactId = ''): string
{
    [$contactName, $emails, $contactId, $candidates] = flow_contacts_sole_display_parts($contact, $contactName, $stored, $emails, $contactId);
    if ($contactName !== '' && flow_contacts_sole_name_is_real($contactName, $emails)) {
        return $contactName;
    }
    if ($contactName === '' && !$allowStoredWhenEmpty) {
        return '';
    }
    $full = flow_contacts_sole_first_real_name($candidates, $emails, true);
    if ($full !== '') {
        return $full;
    }
    if ($contactId !== '') {
        $linked = flow_contacts_sole_linked_stored_names($contactId);
        foreach ($linked['names'] as $name) {
            $candidates[] = $name;
        }
        foreach ($linked['emails'] as $email) {
            $emails[] = $email;
        }
        $emails = flow_contacts_sole_clean_emails($emails);
    }
    $full = flow_contacts_sole_first_real_name($candidates, $emails, true);
    if ($full !== '') {
        return $full;
    }
    $single = flow_contacts_sole_first_real_name($candidates, $emails, false);
    if ($single !== '') {
        return $single;
    }

    return flow_contacts_sole_public_email($emails);
}

/**
 * @param list<string> $emails
 */
function flow_contacts_sole_public_email(array $emails): string
{
    foreach (flow_contacts_sole_clean_emails($emails) as $email) {
        return $email;
    }

    return '';
}

/**
 * Sista steget i en ruta. Ett riktigt namn lämnas. Annars e-posten, inte «Kund».
 *
 * @param list<string> $emails
 */
function flow_contacts_sole_finish_display_name(string $name, array $emails): string
{
    $name = trim($name);
    $emails = flow_contacts_sole_clean_emails($emails);
    if ($name !== '' && flow_contacts_sole_name_is_real($name, $emails)) {
        return $name;
    }
    if ($name !== '' && str_contains($name, '@')) {
        return $name;
    }
    $email = flow_contacts_sole_public_email($emails);

    return $email !== '' ? $email : '';
}
