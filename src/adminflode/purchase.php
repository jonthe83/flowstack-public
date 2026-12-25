<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/../idnr.php';
require_once __DIR__ . '/purchase_store.php';
function af_purchase_path(): string
{
    return flow_data_file('purchases' . '.json');
}

function af_purchase_kinds(): array
{
    return [
        'laddbox' => 'Köpt laddbox',
        'batteri' => 'Köpt batteri',
        'sol' => 'Köpt sol',
    ];
}

/**
 * Orderprodukternas visningsnamn, kind => etikett. Kundens katalog (krok catalog.order_products) bestämmer orden;
 * utan den får kunden neutrala namn. Nycklarna är desamma för alla kunder (af_purchase_kinds).
 *
 * @return array<string, string>
 */
function af_purchase_product_labels(): array
{
    $out = [];
    $own = function_exists('flow_customer_catalog') ? flow_customer_catalog('order_products') : null;
    $own = is_array($own) ? $own : [];
    foreach (array_keys(af_purchase_kinds()) as $kind) {
        if (isset($own[$kind]) && is_string($own[$kind]) && trim($own[$kind]) !== '') {
            $out[$kind] = trim($own[$kind]);
        }
    }

    return $out;
}

/** «A, B eller C» ur produktetiketterna, för felmeddelanden. */
function af_purchase_product_choice_text(): string
{
    $labels = array_values(af_purchase_product_labels());
    if ($labels === []) {
        return '';
    }
    $last = (string) array_pop($labels);

    return $labels === [] ? $last : implode(', ', $labels) . ' eller ' . $last;
}

/** Felet när ingen giltig produkt är vald. Utan produktnamn (kund utan krok) bara «Välj produkt.». */
function af_purchase_product_choice_error(): string
{
    $text = af_purchase_product_choice_text();

    return $text === '' ? 'Välj produkt.' : 'Välj ' . $text . '.';
}

/** Bolagets visningsnamn ur kundens bolagskatalog. Okänt bolag eller kund utan bolag: tomt. */
function af_ordrar_company_label(string $company): string
{
    $labels = function_exists('flow_company_labels') ? flow_company_labels() : [];

    return (string) ($labels[$company] ?? '');
}

/** Ögonbrynet över rubriken i Ordrar. Utan bolagsetikett (kund utan bolag) inget ögonbryn. */
function af_ordrar_eyebrow_html(string $label): string
{
    return $label === '' ? '' : '<p class="ordrar-eyebrow">' . e($label) . '</p>';
}

function af_purchase_normalize_kind(mixed $raw): ?string
{
    $kind = trim((string) $raw);
    return array_key_exists($kind, af_purchase_kinds()) ? $kind : null;
}

function af_purchase_sql_pdo(): ?PDO
{
    return af_purchases_sql_pdo();
}

function af_purchase_cache_all(): ?array
{
    if (!array_key_exists('_FLOW_PURCHASE_LIST', $GLOBALS) || !is_array($GLOBALS['_FLOW_PURCHASE_LIST'])) {
        return null;
    }
    return $GLOBALS['_FLOW_PURCHASE_LIST'];
}

/** @param array<string, mixed> $all */
function af_purchase_cache_replace(array $all): void
{
    $GLOBALS['_FLOW_PURCHASE_LIST'] = $all;
    $GLOBALS['_FLOW_PURCHASE_ROWS'] = [];
    $GLOBALS['_FLOW_ORDRAR_VISIBLE'] = [];
    $GLOBALS['_FLOW_LISTA_CELLS'] = [];
    unset($GLOBALS['_FLOW_PURCHASE_KIND_MAP'], $GLOBALS['_FLOW_ORDRAR_STAMP'], $GLOBALS['_FLOW_ORDRAR_NAME_STASH']);
}

function af_purchase_cache_forget(): void
{
    unset($GLOBALS['_FLOW_PURCHASE_LIST'], $GLOBALS['_FLOW_PURCHASE_ROWS'], $GLOBALS['_FLOW_ORDRAR_VISIBLE'], $GLOBALS['_FLOW_LISTA_CELLS'], $GLOBALS['_FLOW_PURCHASE_KIND_MAP'], $GLOBALS['_FLOW_PURCHASE_JSON'], $GLOBALS['_FLOW_PURCHASE_JSON_REQ'], $GLOBALS['_FLOW_ORDRAR_STAMP'], $GLOBALS['_FLOW_ORDRAR_NAME_STASH']);
}

/** En order ur minnet. Listan och dess stämpel ligger kvar. */
function af_purchase_cache_forget_id(int $id): void
{
    if ($id <= 0) {
        return;
    }
    $key = (string) $id;
    if (isset($GLOBALS['_FLOW_PURCHASE_ROWS']) && is_array($GLOBALS['_FLOW_PURCHASE_ROWS'])) {
        unset($GLOBALS['_FLOW_PURCHASE_ROWS'][$key]);
    }
    if (isset($GLOBALS['_FLOW_PURCHASE_LIST']) && is_array($GLOBALS['_FLOW_PURCHASE_LIST'])) {
        unset($GLOBALS['_FLOW_PURCHASE_LIST'][$key]);
    }
    if (isset($GLOBALS['_FLOW_ORDRAR_NAME_STASH']) && is_array($GLOBALS['_FLOW_ORDRAR_NAME_STASH'])) {
        unset($GLOBALS['_FLOW_ORDRAR_NAME_STASH'][$key]);
    }
}

/** @param array<string, mixed>|null $row */
/**
 * Order utan SQL-läge, i den här processen. Live med läge sql kastar fortfarande.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function af_purchase_memory_write(array $row): array
{
    $id = (int) ($row['reminder_id'] ?? 0);
    $row['reminder_id'] = $id;
    $stored = af_purchase_with_lock(static function () use ($id, $row): array {
        $all = af_purchase_json_read();
        $current = $all[(string) $id] ?? null;
        if (is_array($current)) {
            $incomingSnaps = array_key_exists('snapshots', $row) && is_array($row['snapshots']) ? $row['snapshots'] : null;
            $row = array_replace($current, $row);
            if ($incomingSnaps !== null) {
                $prior = is_array($current['snapshots'] ?? null) ? $current['snapshots'] : [];
                $bag = function_exists('flow_snapshots_overlay_types')
                    ? flow_snapshots_overlay_types($prior, $incomingSnaps)
                    : $incomingSnaps;
                if ($bag === []) {
                    unset($row['snapshots']);
                } else {
                    $row['snapshots'] = $bag;
                }
            }
        }
        $row['reminder_id'] = $id;
        $all[(string) $id] = $row;
        af_purchase_json_write_file($all);

        return $row;
    });
    if (!is_array($stored)) {
        $stored = $row;
    }
    if (!isset($GLOBALS['_FLOW_PURCHASE_LIST']) || !is_array($GLOBALS['_FLOW_PURCHASE_LIST'])) {
        $GLOBALS['_FLOW_PURCHASE_LIST'] = af_purchase_json_read();
    }
    af_purchase_cache_note($id, $stored);

    return $stored;
}

/**
 * Orderns personnummer ska behålla bindestrecket.
 * Flaggan för 12 siffror gäller kontaktlagret och pausas under orderskrivningen.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function af_purchase_without_contact_pnr_digits(callable $fn): mixed
{
    $paused = 0;
    while (!empty($GLOBALS['_FLOW_CONTACTS_SOLE_PNR_DIGITS']) && function_exists('flow_contacts_sole_pnr_digits_pop') && $paused < 8) {
        flow_contacts_sole_pnr_digits_pop();
        $paused++;
    }
    try {
        return $fn();
    } finally {
        if (function_exists('flow_contacts_sole_pnr_digits_push')) {
            for ($i = 0; $i < $paused; $i++) {
                flow_contacts_sole_pnr_digits_push();
            }
        }
    }
}

function af_purchase_sql_required(): bool
{
    return function_exists('af_purchases_storage_mode') && af_purchases_storage_mode() === 'sql';
}

function af_purchase_cache_note(int $id, ?array $row): void
{
    $key = (string) $id;
    if (!isset($GLOBALS['_FLOW_PURCHASE_ROWS']) || !is_array($GLOBALS['_FLOW_PURCHASE_ROWS'])) {
        $GLOBALS['_FLOW_PURCHASE_ROWS'] = [];
    }
    if ($row === null) {
        unset($GLOBALS['_FLOW_PURCHASE_ROWS'][$key]);
    } else {
        $GLOBALS['_FLOW_PURCHASE_ROWS'][$key] = $row;
    }
    $GLOBALS['_FLOW_ORDRAR_VISIBLE'] = [];
    $GLOBALS['_FLOW_LISTA_CELLS'] = [];
    unset($GLOBALS['_FLOW_PURCHASE_KIND_MAP'], $GLOBALS['_FLOW_ORDRAR_STAMP']);
    if (isset($GLOBALS['_FLOW_ORDRAR_NAME_STASH']) && is_array($GLOBALS['_FLOW_ORDRAR_NAME_STASH'])) {
        unset($GLOBALS['_FLOW_ORDRAR_NAME_STASH'][$key]);
    }
    if (array_key_exists('_FLOW_PURCHASE_LIST', $GLOBALS) && is_array($GLOBALS['_FLOW_PURCHASE_LIST'])) {
        if ($row === null) {
            unset($GLOBALS['_FLOW_PURCHASE_LIST'][$key]);
        } else {
            $GLOBALS['_FLOW_PURCHASE_LIST'][$key] = $row;
        }
    }
}

function af_purchase_json_read(): array
{
    $path = af_purchase_path();
    clearstatcache(true, $path);
    $req = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '0');
    $size = is_file($path) ? (int) filesize($path) : 0;
    $mtime = is_file($path) ? (int) filemtime($path) : 0;
    $key = $req . '|' . $mtime . '|' . $size;
    if (
        isset($GLOBALS['_FLOW_PURCHASE_JSON'], $GLOBALS['_FLOW_PURCHASE_JSON_REQ'])
        && is_array($GLOBALS['_FLOW_PURCHASE_JSON'])
        && $GLOBALS['_FLOW_PURCHASE_JSON_REQ'] === $key
    ) {
        return $GLOBALS['_FLOW_PURCHASE_JSON'];
    }
    if (!is_file($path)) {
        $GLOBALS['_FLOW_PURCHASE_JSON'] = [];
        $GLOBALS['_FLOW_PURCHASE_JSON_REQ'] = $key;

        return [];
    }
    $raw = json_decode((string) file_get_contents($path), true);
    $rows = is_array($raw) ? $raw : [];
    $GLOBALS['_FLOW_PURCHASE_JSON'] = $rows;
    $GLOBALS['_FLOW_PURCHASE_JSON_REQ'] = $key;

    return $rows;
}

/** Skriver orderfilen när SQL saknas, så nästa process ser samma rader. */
function af_purchase_json_write_file(array $all): bool
{
    $path = af_purchase_path();
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) {
        return false;
    }
    if ((int) ($GLOBALS['_FLOW_ORDRAR_DELETE_LOCK'] ?? 0) !== 1) {
        foreach (af_purchase_json_read() as $key => $row) {
            $id = (int) (is_array($row) ? ($row['reminder_id'] ?? $key) : $key);
            if ($id <= 0) {
                continue;
            }
            if (!isset($all[(string) $id]) && !isset($all[$id])) {
                throw new RuntimeException('Ordern kan bara raderas via Radera.');
            }
        }
    }
    $json = json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);

        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }
    unset($GLOBALS['_FLOW_PURCHASE_JSON'], $GLOBALS['_FLOW_PURCHASE_JSON_REQ']);

    return true;
}

function af_purchase_sql_live(): ?PDO
{
    $pdo = af_purchase_sql_pdo();
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = function_exists('af_purchases_store_pdo') ? af_purchases_store_pdo() : null;
    if (!$pdo instanceof PDO) {
        return null;
    }
    if (function_exists('af_purchases_store_ensure')) {
        af_purchases_store_ensure($pdo);
    }

    return $pdo;
}

function af_purchase_sql_fail(): never
{
    static $logged = false;
    if (!$logged && function_exists('flow_log_app_error')) {
        $logged = true;
        flow_log_app_error('purchase', 'SQL saknas');
    }
    throw new RuntimeException('SQL saknas');
}

function af_purchase_with_lock(callable $fn): mixed
{
    $path = af_purchase_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $lockPath = $path . '.lock';
    $fh = @fopen($lockPath, 'c');
    if ($fh === false) {
        throw new RuntimeException('Kunde inte låsa orderlagret.');
    }
    @chmod($lockPath, 0600);
    try {
        if (!flock($fh, LOCK_EX)) {
            throw new RuntimeException('Kunde inte låsa orderlagret.');
        }
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function af_purchase_all(): array
{
    $cached = af_purchase_cache_all();
    if (is_array($cached)) {
        return $cached;
    }
    $pdo = af_purchase_sql_live();
    if (!$pdo instanceof PDO) {
        if (!(function_exists('flow_sql_disabled_json') && flow_sql_disabled_json())
            && (!function_exists('af_purchases_storage_mode') || af_purchases_storage_mode() !== 'sql')) {
            $all = af_purchase_json_read();
            af_purchase_cache_replace($all);

            return $all;
        }
        af_purchase_sql_fail();
    }
    $all = flow_sql_purchases_load($pdo);
    af_purchase_cache_replace($all);
    return $all;
}

/**
 * Hela lagret byts inte. Ordrar skrivs rad för rad.
 *
 * @param array<string, mixed> $all
 */
/** Id som finns i orderlagret just nu. En bulkskrivning får inte tappa något av dem. */
function af_purchase_live_ids(): array
{
    $out = [];
    $note = static function (int $id) use (&$out): void {
        if ($id > 0) {
            $out[$id] = true;
        }
    };
    $pdo = af_purchase_sql_live();
    if ($pdo instanceof PDO) {
        try {
            foreach (af_order_repository()->reminderIds($pdo) as $id) {
                $note($id);
            }
        } catch (Throwable) {
        }

        return $out;
    }
    if (!af_purchase_sql_required()) {
        foreach (af_purchase_json_read() as $key => $row) {
            $note((int) (is_array($row) ? ($row['reminder_id'] ?? $key) : $key));
        }
    }

    return $out;
}

function af_purchase_delete_guard(): void
{
    if ((int) ($GLOBALS['_FLOW_ORDRAR_DELETE_LOCK'] ?? 0) !== 1) {
        throw new RuntimeException('Ordern kan bara raderas via Radera.');
    }
}

function af_purchase_get(int $reminderId): ?array
{
    if ($reminderId <= 0) {
        return null;
    }
    $key = (string) $reminderId;
    $list = af_purchase_cache_all();
    if (is_array($list) && isset($list[$key]) && is_array($list[$key])) {
        return $list[$key];
    }
    $rows = $GLOBALS['_FLOW_PURCHASE_ROWS'] ?? null;
    if (is_array($rows) && isset($rows[$key]) && is_array($rows[$key])) {
        return $rows[$key];
    }
    $pdo = af_purchase_sql_live();
    if (!$pdo instanceof PDO) {
        if (!function_exists('af_purchases_storage_mode') || af_purchases_storage_mode() !== 'sql') {
            $all = af_purchase_json_read();
            if (isset($all[$key]) && is_array($all[$key])) {
                af_purchase_cache_note($reminderId, $all[$key]);

                return $all[$key];
            }

            return null;
        }
        af_purchase_sql_fail();
    }
    $row = flow_sql_purchases_get($pdo, $reminderId);
    if (is_array($row)) {
        af_purchase_cache_note($reminderId, $row);
    }

    return $row;
}

function af_purchase_by_booking(int $bookingId): ?array
{
    if ($bookingId <= 0) {
        return null;
    }
    foreach (af_purchase_all() as $row) {
        if (is_array($row) && (int) ($row['booking_id'] ?? 0) === $bookingId) {
            return $row;
        }
    }
    return null;
}

/**
 * booking_id → reminder_id utan att avkoda varje order.
 * Saknas SQL blir listan tom. Kalendern ska ändå rita bokningen.
 *
 * @return array<int, int>
 */
function af_purchase_booking_ids_cache_path(): string
{
    return rtrim(sys_get_temp_dir(), '/') . '/flow-purchase-booking-ids' . (flow_tenant_param() === 1 ? '' : '-t' . flow_tenant_param()) . '.json';
}

function af_purchase_put(array $row, bool $allowDeletedCreate = false): array
{
    if (function_exists('flow_data_write_guard')) {
        flow_data_write_guard();
    }
    $bookingCache = af_purchase_booking_ids_cache_path();
    if (is_file($bookingCache)) {
        @unlink($bookingCache);
    }
    if (function_exists('af_ordrar_v3_steps_forget')) {
        af_ordrar_v3_steps_forget();
    }
    $id = (int) ($row['reminder_id'] ?? 0);
    if ($id <= 0) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    if (
        function_exists('flow_contacts_strict_assert_link')
        && flow_contacts_strict()
        && function_exists('flow_contacts_sole')
        && flow_contacts_sole()
        && !is_array(af_purchase_get($id))
    ) {
        flow_contacts_strict_assert_link('order', (string) ($row['contact_id'] ?? ''));
    }
    return af_purchase_without_contact_pnr_digits(static function () use ($row, $id, $allowDeletedCreate): array {
        $row = flow_idnr_normalize_row($row);
        if (
            !$allowDeletedCreate
            && function_exists('af_ordrar_deleted_blocks')
            && af_ordrar_deleted_blocks($id)
            && !is_array(af_purchase_get($id))
        ) {
            throw new InvalidArgumentException('Ärendet är raderat.');
        }
        $active = $GLOBALS['_FLOW_ACTIVE_STORE'] ?? null;
        if ($active instanceof FlowStore && function_exists('af_ordrar_fill_missing_names')) {
            $row = af_ordrar_fill_missing_names($row, $active);
        }
        $row['reminder_id'] = $id;
        $pdo = af_purchase_sql_live();
        if (!$pdo instanceof PDO) {
            if (!af_purchase_sql_required()) {
                return af_purchase_memory_write($row);
            }
            af_purchase_sql_fail();
        }
        // Kopian rensas i put när kontakten finns. Tomma kontaktfält fylls först.
        if (function_exists('flow_contacts_fill_empty_from_row') && trim((string) ($row['contact_id'] ?? '')) !== '' && !(function_exists('flow_pdo_in_tx') ? flow_pdo_in_tx($pdo) : $pdo->inTransaction())) {
            $storedContact = trim((string) ((af_purchase_get($id) ?: [])['contact_id'] ?? ''));
            // Byte av kontakt: en gammal kopia fyller inte den nya kontakten.
            if ($storedContact === '' || $storedContact === trim((string) $row['contact_id'])) {
                flow_contacts_fill_empty_from_row((string) $row['contact_id'], $row, 'order_save');
            }
        }
        $saved = flow_sql_purchases_put($pdo, $row);
        af_purchase_cache_note($id, $saved);

        return $saved;
    });
}

/**
 * Läser om en order, ändrar bara det mutatorn returnerar och skriver den raden.
 * JSON: hela läs-ändra-skriv under flock. MySQL: transaktion och SELECT … FOR UPDATE.
 * Mutator som returnerar null skriver inget. Saknad rad ger null.
 *
 * @param callable(array<string, mixed>): ?array $mutator
 * @return array<string, mixed>|null
 */
function af_purchase_patch(int $reminderId, callable $mutator): ?array
{
    if ($reminderId <= 0) {
        return null;
    }

    return af_purchase_without_contact_pnr_digits(static function () use ($reminderId, $mutator): ?array {
        $pdo = af_purchase_sql_live();
        if (!$pdo instanceof PDO) {
            if (!af_purchase_sql_required()) {
                $current = af_purchase_get($reminderId);
                if (!is_array($current)) {
                    return null;
                }
                $next = $mutator($current);
                if (!is_array($next)) {
                    return null;
                }
                $next['reminder_id'] = $reminderId;

                return af_purchase_memory_write($next);
            }
            af_purchase_sql_fail();
        }
        $next = flow_sql_purchases_patch($pdo, $reminderId, $mutator);
        if (is_array($next)) {
            af_purchase_cache_note($reminderId, $next);
        }

        return $next;
    });
}

/** Ordrar Radera (ordrar.delete → af_ordrar_delete) depends on this. */
function af_purchase_delete(int $reminderId): array
{
    af_purchase_delete_guard();
    if ($reminderId <= 0) {
        throw new InvalidArgumentException('Ordern finns inte.');
    }
    $pdo = af_purchase_sql_live();
    if (!$pdo instanceof PDO) {
        if (!af_purchase_sql_required()) {
            $row = af_purchase_get($reminderId);
            if (!is_array($row)) {
                return [];
            }
            af_purchase_with_lock(static function () use ($reminderId): void {
                $all = af_purchase_json_read();
                unset($all[(string) $reminderId]);
                af_purchase_json_write_file($all);
            });
            af_purchase_cache_note($reminderId, null);

            return $row;
        }
        af_purchase_sql_fail();
    }
    $row = af_purchase_get($reminderId);
    if (!is_array($row)) {
        return [];
    }
    flow_sql_purchases_delete($pdo, $reminderId);
    af_purchase_cache_note($reminderId, null);

    return $row;
}

function af_purchase_url(array $extra = []): string
{
    $q = ['p' => 'purchase'];
    $id = array_key_exists('id', $extra) ? (int) $extra['id'] : (int) ($_GET['id'] ?? 0);
    $step = array_key_exists('step', $extra) ? (int) $extra['step'] : (int) ($_GET['step'] ?? 1);
    $company = array_key_exists('co', $extra) ? $extra['co'] : ($_GET['co'] ?? flow_selected_company());
    unset($extra['id'], $extra['step'], $extra['co']);
    if ($id > 0) {
        $q['id'] = $id;
    }
    $q['step'] = $step >= 2 ? 2 : 1;
    $q['co'] = flow_normalize_company($company) ?? flow_selected_company();
    $who = array_key_exists('who', $extra) ? $extra['who'] : (function_exists('flow_reminder_who_filter') ? flow_reminder_who_filter() : null);
    unset($extra['who']);
    if (is_string($who) && $who !== '') {
        $q['who'] = $who;
    }
    foreach ($extra as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $q[$key] = $value;
    }
    return flow_url('index.php' . chr(63) . http_build_query($q));
}

function af_purchase_amount(mixed $value): float
{
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }
    $text = trim((string) $value);
    $text = str_replace("\u{2212}", '-', $text);
    $text = preg_replace('/\s*(?:kr|kronor|sek)\.?\s*$/iu', '', $text) ?? $text;
    $text = preg_replace('/\s*:-\s*$/u', '', $text) ?? $text;
    $text = trim($text);
    // number_format i af_ordrar_kr använder smalt hårt mellanslag (U+202F).
    $text = preg_replace('/\p{Z}+/u', '', $text) ?? $text;
    if (str_contains($text, ',') && str_contains($text, '.')) {
        $text = str_replace('.', '', $text);
        $text = str_replace(',', '.', $text);
    } elseif (substr_count($text, '.') > 1) {
        $text = str_replace('.', '', $text);
    } elseif (preg_match('/^-?\d+\.\d{3}$/', $text) === 1) {
        $text = str_replace('.', '', $text);
    } else {
        $text = str_replace(',', '.', $text);
    }
    return is_numeric($text) ? (float) $text : 0.0;
}

function af_purchase_templates(string $kind, ?FlowStore $store = null): array
{
    $loaded = flow_offert_load_standard($store);
    $offert = $loaded['offert'];
    $ev = flow_offert_ev_calc($loaded['ev']);
    $calc = flow_offert_calc($offert);
    $lines = [];
    if ($kind === 'laddbox') {
        $lines = [
            ['title' => '5G6', 'amount' => $ev['c4'] * $ev['d4']],
            ['title' => '5G16', 'amount' => $ev['c5'] * $ev['d5']],
            ['title' => 'Dosa', 'amount' => $ev['c6'] * $ev['d6']],
            ['title' => 'Laddare', 'amount' => $ev['c7'] * $ev['d7']],
            ['title' => 'Säkring', 'amount' => $ev['c8'] * $ev['d8']],
            ['title' => 'Lastbalans', 'amount' => $ev['c9'] * $ev['d9']],
            ['title' => 'Extra material', 'amount' => $ev['c10']],
            ['title' => 'Extra arbetstid', 'amount' => $ev['c11'] * $ev['hourly_extra']],
            ['title' => 'Extra externa', 'amount' => $ev['c12']],
            ['title' => 'Elcentral', 'amount' => $ev['c21'] * $ev['hour_low']],
        ];
    } elseif ($kind === 'batteri') {
        $lines = [
            ['title' => 'Batterimoduler', 'amount' => $calc['b3'] * $calc['c27']],
            ['title' => 'Övrigt batteri', 'amount' => $calc['c4']],
            ['title' => 'Batteriarbete', 'amount' => $calc['c5']],
            ['title' => 'Montage', 'amount' => 1543.0 + 1179.0],
        ];
        if (!empty($calc['laddare'])) {
            $hourly = (float) ($offert['hourly'] ?? 750);
            $lines[] = ['title' => 'Elbilsladdare', 'amount' => (float) ($calc['laddare_unit'] ?? 0)];
            $lines[] = ['title' => 'Laddarearbete', 'amount' => (float) ($calc['laddare_hours'] ?? 0) * $hourly];
        }
    } elseif ($kind === 'sol') {
        $inverter = !empty($calc['b15']) ? $calc['c15'] : $calc['c16'];
        $inverterTitle = !empty($calc['b15']) ? '12 kW TP2' : '12 kW ej TP2';
        $lines = [
            ['title' => 'Paneler', 'amount' => $calc['b14'] * $calc['c28']],
            ['title' => 'Övrigt sol', 'amount' => $calc['c13']],
            ['title' => $inverterTitle, 'amount' => $inverter],
            ['title' => 'Solarbete', 'amount' => $calc['c17']],
        ];
    }
    $out = [];
    foreach (array_slice($lines, 0, 10) as $line) {
        $out[] = [
            'title' => (string) ($line['title'] ?? ''),
            'amount' => round((float) ($line['amount'] ?? 0), 2),
        ];
    }
    return $out;
}

function af_purchase_pad_lines(array $lines): array
{
    $out = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $out[] = [
            'title' => trim((string) ($line['title'] ?? '')),
            'amount' => af_purchase_amount($line['amount'] ?? 0),
        ];
        if (count($out) >= 20) {
            break;
        }
    }
    while (count($out) < 20) {
        $out[] = ['title' => '', 'amount' => 0.0];
    }
    return $out;
}

function af_purchase_reminder_name(array $reminder): string
{
    // Kopian kan vara borttagen: namnet kommer då från kontakten.
    if (trim((string) ($reminder['contact_id'] ?? '')) !== '' && function_exists('flow_contacts_sole_paint_reminder')) {
        $reminder = flow_contacts_sole_paint_reminder($reminder);
    }
    $name = trim((string) ($reminder['customer_name'] ?? ''));
    if ($name !== '' && !(function_exists('flow_contacts_copies_is_placeholder') ? flow_contacts_copies_is_placeholder($name, true) : $name === '·')) {
        return $name;
    }
    return trim((string) ($reminder['title'] ?? ''));
}

function af_purchase_blank(int $reminderId, string $kind, array $reminder, ?FlowStore $store = null): array
{
    $company = flow_reminder_company($reminder);
    $name = af_purchase_reminder_name($reminder);
    $kindNorm = af_purchase_normalize_kind($kind) ?? '';
    $lines = $kindNorm !== ''
        ? af_purchase_pad_lines(af_purchase_templates($kindNorm, $store))
        : af_purchase_pad_lines([]);
    return [
        'reminder_id' => $reminderId,
        'kind' => $kindNorm,
        'name' => $name,
        'company' => $company,
        'email' => trim((string) ($reminder['email'] ?? '')),
        'phone' => flow_normalize_booking_phone($reminder['phone'] ?? '') ?? '',
        'address' => trim((string) ($reminder['address'] ?? '')),
        'reminder_created_at' => trim((string) ($reminder['created_at'] ?? $reminder['created'] ?? $reminder['createdAt'] ?? '')),
        'lines' => $lines,
        'applicant' => [
            'name' => $name,
            'email' => '',
            'phone' => '',
        ],
        'coapplicant' => [
            'name' => '',
            'email' => '',
            'phone' => '',
        ],
        'step' => 1,
        'done' => false,
        'activity' => [],
        'log' => [],
        'created_at' => flow_now(),
        'steps' => [
            'kund_bestallt' => '',
            'fatt_alla_uppgifter' => '',
            'foranmald' => '',
            'bokad_tid' => '',
            'bestalld' => '',
            'order_skriven' => '',
            'faktura_skapad' => '',
        ],
        'updated_at' => flow_now(),
    ];
}

function af_purchase_start(FlowStore $store, int $reminderId, string $kind = '', bool $allowDeletedCreate = false): array
{
    $wanted = af_purchase_normalize_kind($kind);
    $reminder = flow_get_reminder($store, $reminderId);
    if (!$reminder) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    if (!$allowDeletedCreate && function_exists('af_ordrar_deleted_blocks') && af_ordrar_deleted_blocks($reminderId, $reminder)) {
        throw new InvalidArgumentException('Ärendet är raderat.');
    }
    $tags = flow_parse_tags($reminder['tags'] ?? []);
    if (!in_array('vunnen', $tags, true)) {
        throw new InvalidArgumentException('Tagga vunnen först.');
    }
    $prev = af_purchase_get($reminderId);
    $keptAddress = is_array($prev) && trim((string) ($prev['address'] ?? '')) !== '';
    $keepKind = $wanted ?? (is_array($prev) ? (af_purchase_normalize_kind($prev['kind'] ?? '') ?? '') : '');
    $row = af_purchase_blank($reminderId, is_string($keepKind) ? $keepKind : '', $reminder, $store);
    if (is_array($prev)) {
        $prevKind = af_purchase_normalize_kind($prev['kind'] ?? '') ?? '';
        $same = $wanted === null || $prevKind === '' || $prevKind === (string) $keepKind;
        if ($same) {
            foreach ([
                'kind', 'name', 'email', 'phone', 'address', 'personnummer',
                'fastighetsbeteckning', 'huvudsokande', 'huvudsokande_address',
                'huvudsokande_andel', 'huvudsokande_lagfart', 'medsokande', 'owners', 'install_what', 'pris',
                'install_note', 'vaxelriktare', 'kwh', 'kundpris', 'anlaggnings_id',
                'inkop_lines', 'stop3_saved', 'fortnox_order', 'fortnox_customer',
                'fortnox_order_rows', 'fortnox_att_betala', 'fortnox_error', 'fortnox_manual_rows',
                'reminder_created_at', 'booking_id', 'huvudsokande_manual', 'identity_filled_at',
                'activity', 'log', 'natbolag', 'foranmalan_saved', 'orderrader_saved',
                'postnr', 'postnummer', 'ort', 'gata', 'objekt_saved_at', 'identity_source', 'address_edited_at', 'address_previous',
                'fullmakt_token', 'fullmakt_url', 'fullmakt_mailed', 'fullmakt_sent_at',
                'fullmakt_error', 'fullmakt_signed', 'fullmakt_mail_path',
                'fullmakt_start_at', 'fullmakt_channel', 'fullmakt_history', 'fullmakt_new_at',
                'seom_fullmakt_status', 'seom_sam_sent_at', 'seom_sam_resent_at',
                'seom_customer_sent_at', 'seom_customer_signed_at', 'seom_fullmakt_error',
                'seom_mail_path', 'seom_hooks', 'seom_last_hook',
                'seom_esign_token', 'seom_esign_created_at', 'seom_esign_sent_at', 'seom_esign_signed_at', 'seom_esign_test_token', 'seom_esign_test_created_at', 'seom_esign_test_sent_at', 'seom_esign_test_sent_to',
                'bestall_draft', 'shop', 'onskad_leverans', 'önskad_leverans', 'leverans_val',
                'leverans', 'faktisk_leverans', 'bestalld_at', 'bestallning_status',
                'aprilice_order', 'aprilice_ordernr', 'aprilice_order_no', 'aprilice_shop_order',
                'lightleap_order', 'lightleap_ordernr', 'lightleap_order_no', 'lightleap_shop_order',
                'foranmalan_status',
                'foranmalan_draft', 'foranmalan_draft_at',
                'solkoll_facility_id', 'solkoll_status', 'solkoll_products_added', 'solkoll_note',
                'solkoll_added', 'solkoll_unmatched', 'solkoll_differs', 'solkoll_fixed', 'solkoll_duplicates', 'solkoll_synced_at',
                'solkoll_error', 'solkoll_todos_done', 'solkoll_todos_total',
                'kalkyl', 'closed_at', 'allt_klart', 'source', 'webshop', 'webshop_link',
                'assignees', 'assignee',
            ] as $key) {
                if (!array_key_exists($key, $prev)) {
                    continue;
                }
                $row[$key] = $prev[$key];
            }
            $row['lines'] = af_purchase_pad_lines($prev['lines'] ?? $row['lines']);
            $row['applicant'] = is_array($prev['applicant'] ?? null) ? $prev['applicant'] : $row['applicant'];
            $row['coapplicant'] = is_array($prev['coapplicant'] ?? null) ? $prev['coapplicant'] : $row['coapplicant'];
            $row['done'] = !empty($prev['done']);
            if (trim((string) ($prev['created_at'] ?? '')) !== '') {
                $row['created_at'] = (string) $prev['created_at'];
            }
            if (is_array($prev['steps'] ?? null)) {
                foreach ($prev['steps'] as $key => $value) {
                    $row['steps'][(string) $key] = is_string($value) || is_numeric($value) ? trim((string) $value) : '';
                }
            }
        }
    }
    if (trim((string) ($row['name'] ?? '')) === '') {
        $row['name'] = af_purchase_reminder_name($reminder);
    }
    if (!is_array($row['applicant'] ?? null)) {
        $row['applicant'] = ['name' => '', 'email' => '', 'phone' => ''];
    }
    if (trim((string) ($row['applicant']['name'] ?? '')) === '') {
        $row['applicant']['name'] = (string) $row['name'];
    }
    if (trim((string) ($row['address'] ?? '')) === '') {
        $row['address'] = trim((string) ($reminder['address'] ?? ''));
    }
    $savedZip = function_exists('af_ordrar_postnummer_digits')
        ? af_ordrar_postnummer_digits((string) ($row['postnummer'] ?? $row['postnr'] ?? ''))
        : '';
    if (!$keptAddress && $savedZip === '' && function_exists('flow_reminder_strip_postnummer')) {
        $stripped = flow_reminder_strip_postnummer((string) ($row['address'] ?? ''));
        if ($stripped !== '') {
            $row['address'] = $stripped;
        }
    }
    if (trim((string) ($row['steps']['kund_bestallt'] ?? '')) === '') {
        $row['steps']['kund_bestallt'] = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
    }
    if (trim((string) ($row['ort'] ?? '')) === '') {
        $city = trim((string) ($reminder['ort'] ?? ''));
        if ($city === '' && function_exists('flow_reminder_parse_city')) {
            $city = flow_reminder_parse_city(trim((string) ($reminder['address'] ?? '')));
            if ($city === '') {
                $city = flow_reminder_parse_city(trim((string) ($reminder['title'] ?? '')));
            }
        }
        if ($city !== '') {
            $row['ort'] = $city;
        }
    }
    if (function_exists('af_ordrar_apply_reminder_identity')) {
        $row = af_ordrar_apply_reminder_identity($row, $reminder);
    }
    if (function_exists('af_ordrar_apply_reminder_owner')) {
        $row = af_ordrar_apply_reminder_owner($row, $reminder);
    }
    if (function_exists('af_ordrar_vunnen_source') && function_exists('af_ordrar_apply_vunnen_source')) {
        $row = af_ordrar_apply_vunnen_source($row, af_ordrar_vunnen_source($reminder), $reminder);
    }
    // Kontakten är källan. Saknas postnummer där men gata och ort finns, fylls det
    // via Referens Uppslag Adress innan ordern sparas. Webshop och #vunnen går här.
    if (function_exists('af_ordrar_vunnen_ensure_postal')) {
        $row = af_ordrar_vunnen_ensure_postal($row, $reminder);
    }
    if (function_exists('af_ordrar_apply_carried_price')) {
        $row = af_ordrar_apply_carried_price($row, $reminder);
    }
    $row['step'] = 1;
    $saved = af_purchase_put($row, $allowDeletedCreate);
    if (!is_array($prev) && function_exists('af_ordrar_lm_lookup_on_create')) {
        $saved = af_ordrar_lm_lookup_on_create($store, $saved);
    }
    return $saved;
}
