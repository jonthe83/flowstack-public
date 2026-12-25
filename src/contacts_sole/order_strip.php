<?php

declare(strict_types=1);

/**
 * Orderns kundfält: dubblettnycklar, avskalning, loggning och målning från kontakten.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kundfält som ordern inte ska lagra när kontakten är källan.
 * Personnummer och Fortnox hör inte hit.
 *
 * @return list<string>
 */
function flow_contacts_sole_order_duplicate_keys(): array
{
    return [
        'name', 'huvudsokande', 'customer_name',
        'email', 'phone',
        'address', 'huvudsokande_address',
        'gata', 'ort', 'postnummer', 'postnr',
        'street', 'city', 'postal',
    ];
}

/** Ett loggfält per grupp så samma lucka inte blir flera rader. */
function flow_contacts_sole_order_only_field(string $key): string
{
    $key = strtolower(trim($key));

    return match ($key) {
        'name', 'huvudsokande', 'customer_name', 'applicant.name' => 'name',
        'email', 'applicant.email' => 'email',
        'phone', 'applicant.phone' => 'phone',
        'address', 'huvudsokande_address', 'gata', 'ort', 'postnummer', 'postnr', 'street', 'city', 'postal' => 'address',
        default => $key,
    };
}

/**
 * Kontakt finns och flaggan är på: ordern ska bara peka med contact_id.
 */
function flow_contacts_sole_order_should_strip(array $row): bool
{
    if (!flow_contacts_sole()) {
        return false;
    }
    $id = trim((string) ($row['contact_id'] ?? ''));
    if ($id === '') {
        return false;
    }

    return is_array(flow_contacts_sole_linked_contact($id));
}

/**
 * Tar bort namn, e-post, telefon och adress från orderraden.
 * contact_id, personnummer och Fortnox-fält lämnas.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_order_strip_customer(array $row): array
{
    if (!flow_contacts_sole_order_should_strip($row)) {
        return $row;
    }
    foreach (flow_contacts_sole_order_duplicate_keys() as $key) {
        $fold = strtolower($key);
        if (str_contains($fold, 'personnummer') || str_contains($fold, 'pnr') || str_starts_with($fold, 'fortnox')) {
            continue;
        }
        unset($row[$key]);
    }
    if (isset($row['applicant']) && is_array($row['applicant'])) {
        unset($row['applicant']['name'], $row['applicant']['email'], $row['applicant']['phone']);
    }

    return $row;
}

/**
 * Samma lucka loggas högst en gång per dygn, även när felloggens egen spärr
 * inte hittar raden bland de senaste felen. Skriver ingen kunddata.
 */
function flow_contacts_sole_gap_log_allow(string $seenKey): bool
{
    $seenKey = trim($seenKey);
    if ($seenKey === '') {
        return false;
    }
    $path = rtrim(sys_get_temp_dir(), '/') . '/flow-sole-gap-log.json';
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        return true;
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return true;
        }
        $raw = stream_get_contents($fh);
        $map = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($map)) {
            $map = [];
        }
        $now = time();
        $seenAt = (int) ($map[$seenKey] ?? 0);
        if ($seenAt > 0 && ($now - $seenAt) < 86400) {
            return false;
        }
        $map[$seenKey] = $now;
        foreach ($map as $key => $at) {
            if (!is_string($key) || ($now - (int) $at) > 86400 * 2) {
                unset($map[$key]);
            }
        }
        $encoded = json_encode($map);
        if (!is_string($encoded)) {
            return true;
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, $encoded);

        return true;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Värdet fanns bara på ordern. En rad per order och fält, utan värdet och utan personnummer.
 *
 * @param array<string, mixed> $row
 */
function flow_contacts_sole_log_order_only(array $row, string $key, string $kind = 'order'): void
{
    if (!flow_contacts_sole()) {
        return;
    }
    $field = flow_contacts_sole_order_only_field($key);
    $fold = strtolower($field);
    if ($field === '' || str_contains($fold, 'personnummer') || $fold === 'pnr' || str_contains($fold, 'pnr')) {
        return;
    }
    $kind = in_array($kind, ['order', 'reminder', 'booking'], true) ? $kind : 'order';
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($id <= 0) {
        $id = (int) ($row['id'] ?? 0);
    }
    $seenKey = $kind . '|' . $id . '|' . $field;
    if (!isset($GLOBALS['_FLOW_CONTACTS_SOLE_ORDER_ONLY_LOG']) || !is_array($GLOBALS['_FLOW_CONTACTS_SOLE_ORDER_ONLY_LOG'])) {
        $GLOBALS['_FLOW_CONTACTS_SOLE_ORDER_ONLY_LOG'] = [];
    }
    if (isset($GLOBALS['_FLOW_CONTACTS_SOLE_ORDER_ONLY_LOG'][$seenKey])) {
        return;
    }
    $GLOBALS['_FLOW_CONTACTS_SOLE_ORDER_ONLY_LOG'][$seenKey] = true;
    if (!flow_contacts_sole_gap_log_allow($seenKey)) {
        return;
    }
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $fingerprint = hash('sha256', 'contacts_sole_order_only|' . $seenKey);
    $label = match ($kind) {
        'reminder' => 'Påminnelse',
        'booking' => 'Bokning',
        default => 'Order',
    };
    $where = $kind === 'order' ? 'ordern' : 'raden';
    flow_log_app_error(
        'contacts_sole',
        $label . ' ' . $id . ' fält ' . $field . ' finns bara på ' . $where . ' och saknas på kontakten. Värdet skulle ha migrerats.',
        [
            'fingerprint' => $fingerprint,
            'dedupe_seconds' => 86400 * 365,
            'no_webhook' => true,
            'skip_request' => true,
        ]
    );
}

/**
 * Icke-tomt kontaktvärde skrivs. För en order med flaggan på vinner även tomt:
 * orderns kopia visas inte, och en lucka som bara finns på ordern loggas en gång.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed>|null $logRow
 */
function flow_contacts_sole_paint_keep(array &$row, string $key, string $value, bool $blankWins = false, ?array $logRow = null, string $kind = 'order'): void
{
    if (trim($value) !== '') {
        $row[$key] = $value;

        return;
    }
    if (!$blankWins || !flow_contacts_sole()) {
        return;
    }
    $prev = trim((string) ($row[$key] ?? ''));
    $row[$key] = '';
    if ($prev === '') {
        return;
    }
    $context = is_array($logRow) ? $logRow : $row;
    flow_contacts_sole_log_order_only($context, $key, $kind);
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_contacts_sole_paint_order(array $row): array
{
    $view = flow_contacts_sole_view_for($row);
    // Flaggan av: orderns egen kopia gäller. Saknad kontakt: kopian gäller och flaggas.
    if ($view === null) {
        return $row;
    }
    if (empty($view['linked'])) {
        $row['contact_link_missing'] = true;

        return $row;
    }
    unset($row['contact_link_missing']);
    $paintName = (string) ($view['name'] ?? '');
    $chosen = function_exists('af_ordrar_named_huvud') ? trim(af_ordrar_named_huvud($row)) : '';
    if ($chosen === '' && function_exists('flow_contacts_sole_linked_contact')) {
        $linked = flow_contacts_sole_linked_contact(trim((string) ($row['contact_id'] ?? '')));
        if (is_array($linked)) {
            $chosen = trim((string) ($linked['huvudsokande'] ?? ''));
        }
    }
    if ($chosen !== '') {
        $paintName = $chosen;
    }
    flow_contacts_sole_paint_keep($row, 'name', $paintName, true, $row);
    flow_contacts_sole_paint_keep($row, 'huvudsokande', $paintName, true, $row);
    flow_contacts_sole_paint_keep($row, 'customer_name', $paintName, true, $row);
    flow_contacts_sole_paint_keep($row, 'email', $view['email'], true, $row);
    flow_contacts_sole_paint_keep($row, 'phone', $view['phone'], true, $row);
    flow_contacts_sole_paint_keep($row, 'address', $view['display'], true, $row);
    flow_contacts_sole_paint_keep($row, 'huvudsokande_address', $view['display'], true, $row);
    flow_contacts_sole_paint_keep($row, 'gata', $view['street'], true, $row);
    flow_contacts_sole_paint_keep($row, 'ort', $view['city'], true, $row);
    flow_contacts_sole_paint_keep($row, 'postnummer', $view['postal'], true, $row);
    flow_contacts_sole_paint_keep($row, 'postnr', $view['postal_fmt'], true, $row);
    if (is_array($row['applicant'] ?? null)) {
        flow_contacts_sole_paint_keep($row['applicant'], 'name', $paintName, true, $row);
        flow_contacts_sole_paint_keep($row['applicant'], 'email', $view['email'], true, $row);
        flow_contacts_sole_paint_keep($row['applicant'], 'phone', $view['phone'], true, $row);
    }

    return $row;
}

/**
 * Kontakt utan mejl, telefon och adress. Ett namn räcker inte.
 *
 * @param array<string, mixed>|null $contact
 */
function flow_contacts_sole_contact_hollow(?array $contact): bool
{
    if (!is_array($contact)) {
        return false;
    }
    $view = flow_contacts_sole_view_from_contact($contact);

    return trim((string) $view['email']) === ''
        && trim((string) $view['phone']) === ''
        && trim((string) $view['street']) === ''
        && trim((string) $view['display']) === '';
}
