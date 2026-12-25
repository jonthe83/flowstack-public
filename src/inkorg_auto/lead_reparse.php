<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, omtolkning av lead: ångra, kontakter och plats.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_lead_reparse_undo_path(): string
{
    $dir = function_exists('flow_data_dir') ? flow_data_dir() : sys_get_temp_dir();

    return rtrim($dir, '/') . '/lead-reparse-undo.json';
}

/** @return list<array<string, mixed>> */
function flow_lead_reparse_undo_load(): array
{
    $path = flow_lead_reparse_undo_path();
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
}

/** @param list<array<string, mixed>> $rows */
function flow_lead_reparse_undo_save(array $rows): void
{
    file_put_contents(
        flow_lead_reparse_undo_path(),
        json_encode(array_values($rows), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );
}

/**
 * Ort och postnummer på påminnelsen och den länkade kontakten.
 *
 * @param array<string, mixed>|null $rem
 * @return array{ort:string,postal:string,contact_id:string,contact_ort:string,contact_postal:string}
 */
function flow_lead_reparse_place_snapshot(?array $rem): array
{
    $ort = trim((string) ($rem['ort'] ?? ''));
    $postal = function_exists('flow_kontakt_postal')
        ? flow_kontakt_postal((string) ($rem['postal'] ?? ''))
        : trim((string) ($rem['postal'] ?? ''));
    $cid = trim((string) ($rem['contact_id'] ?? ''));
    $contact = ($cid !== '' && function_exists('flow_kontakt_get')) ? flow_kontakt_get($cid) : null;
    $contactOrt = is_array($contact) ? trim((string) ($contact['city'] ?? '')) : '';
    $contactPostal = is_array($contact) && function_exists('flow_kontakt_postal')
        ? flow_kontakt_postal((string) ($contact['postal_code'] ?? ''))
        : '';

    return [
        'ort' => $ort,
        'postal' => $postal,
        'contact_id' => $cid,
        'contact_ort' => $contactOrt,
        'contact_postal' => $contactPostal,
    ];
}

/** @return list<int> */
function flow_lead_reparse_reminder_ids(array $in): array
{
    $ids = [];
    foreach (['ids', 'reminder_ids', 'reminders'] as $key) {
        if (!array_key_exists($key, $in)) {
            continue;
        }
        $raw = $in[$key];
        $list = is_array($raw) ? $raw : preg_split('/[,\s]+/', (string) $raw);
        foreach (is_array($list) ? $list : [] as $id) {
            $n = (int) $id;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
    }
    foreach (['reminder', 'reminder_id', 'id'] as $key) {
        if (!array_key_exists($key, $in) || is_array($in[$key])) {
            continue;
        }
        $n = (int) $in[$key];
        if ($n > 0) {
            $ids[$n] = $n;
        }
    }

    return array_values($ids);
}

/** reminder_id som ligger på själva ärendet, samma fält som inbox.leads visar. */
function flow_lead_reparse_thread_reminder_id(string $tid, ?array $thread = null): int
{
    if (is_array($thread) && (int) ($thread['reminder_id'] ?? 0) > 0) {
        return (int) $thread['reminder_id'];
    }
    $tid = trim($tid);
    if ($tid === '') {
        return 0;
    }
    $meta = null;
    if (function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
    } elseif (function_exists('flow_inkorg_threads_meta')) {
        $row = flow_inkorg_threads_meta()[$tid] ?? null;
        $meta = is_array($row) ? $row : null;
    }
    $rid = is_array($meta) ? (int) ($meta['reminder_id'] ?? 0) : 0;

    return $rid > 0 ? $rid : 0;
}

/** Ärende vars reminder_id pekar på påminnelsen, när påminnelsen själv saknar thread_id. */
function flow_lead_reparse_thread_for_reminder(int $id): string
{
    if ($id < 1) {
        return '';
    }
    if (function_exists('flow_inkorg_threads_meta')) {
        foreach (flow_inkorg_threads_meta() as $tid => $meta) {
            if (is_array($meta) && (int) ($meta['reminder_id'] ?? 0) === $id && trim((string) $tid) !== '') {
                return (string) $tid;
            }
        }
    }
    if (function_exists('flow_inkorg_threads')) {
        foreach (flow_inkorg_threads() as $thread) {
            if (!is_array($thread)) {
                continue;
            }
            if ((int) ($thread['reminder_id'] ?? 0) === $id && trim((string) ($thread['id'] ?? '')) !== '') {
                return (string) $thread['id'];
            }
        }
    }

    return '';
}

function flow_lead_reparse_load_reminder(FlowStore $store, int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    $rem = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);

    return is_array($rem) && (int) ($rem['id'] ?? 0) > 0 ? $rem : null;
}

/** Påminnelse via thread_id, mail-länk eller ärendets reminder_id. */
function flow_lead_reparse_reminder_for_thread(FlowStore $store, string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '') {
        return null;
    }
    $rem = function_exists('flow_reminder_for_thread') ? flow_reminder_for_thread($tid) : null;
    if (!is_array($rem) && function_exists('flow_lead_find_reminder')) {
        $rem = flow_lead_find_reminder($tid, '');
    }
    if (is_array($rem) && (int) ($rem['id'] ?? 0) > 0) {
        return $rem;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $rid = flow_lead_reparse_thread_reminder_id($tid, is_array($thread) ? $thread : null);
    if ($rid < 1) {
        return null;
    }

    return flow_lead_reparse_load_reminder($store, $rid);
}

/** @return list<string> */
function flow_lead_reparse_thread_ids(array $in): array
{
    $out = [];
    foreach (['thread', 'thread_id', 'threads'] as $key) {
        if (!array_key_exists($key, $in)) {
            continue;
        }
        $raw = $in[$key];
        $list = is_array($raw) ? $raw : [$raw];
        foreach ($list as $tid) {
            $tid = trim((string) $tid);
            if ($tid !== '') {
                $out[$tid] = $tid;
            }
        }
    }

    return array_values($out);
}

/**
 * Befintlig kontakt med samma e-post, telefon eller gata och postnummer.
 * En kontakt i Örebro används inte när den lästa orten är en annan.
 */
function flow_lead_reparse_find_contact(array $hint): string
{
    if (!function_exists('flow_kontakter_load')) {
        return '';
    }
    $wantPostal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($hint['postal_code'] ?? '')) : '';
    $wantCity = flow_lead_town_key((string) ($hint['city'] ?? ''));
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) ($hint['email'] ?? '')) : mb_strtolower(trim((string) ($hint['email'] ?? '')));
    $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone((string) ($hint['phone'] ?? '')) : '';
    $parsed = function_exists('flow_kontakt_parse_address') ? flow_kontakt_parse_address((string) ($hint['address'] ?? '')) : ['street_key' => ''];
    $streetKey = (string) ($parsed['street_key'] ?? '');
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    // Het väg: bara kontakter som index pekar ut. Saknas index tas hela registret som förut.
    $candidates = $sql instanceof FlowPdoContactStore ? $sql->candidateRows($email, $phone, $wantPostal !== '' ? $streetKey : '', $wantPostal) : null;
    foreach ($candidates ?? flow_kontakter_load() as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $rowCity = flow_lead_town_key((string) ($row['city'] ?? ''));
        if ($rowCity === 'orebro' && $wantCity !== 'orebro') {
            continue;
        }
        $rowEmail = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($row) : '';
        $rowPhone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($row) : '';
        $secondaryHit = $email !== '' && function_exists('flow_kontakt_secondary_list') && in_array($email, flow_kontakt_secondary_list($row), true);
        $rowPostal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($row['postal_code'] ?? '')) : '';
        $rowKey = function_exists('flow_kontakt_effective_street_key')
            ? flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''))
            : '';
        $emailHit = ($email !== '' && $rowEmail !== '' && $rowEmail === $email) || $secondaryHit;
        $phoneHit = $phone !== '' && $rowPhone !== '' && $rowPhone === $phone;
        $streetHit = $streetKey !== '' && $wantPostal !== '' && $rowPostal === $wantPostal
            && function_exists('flow_kontakt_street_keys_equal')
            && flow_kontakt_street_keys_equal($rowKey, $streetKey);
        if ($emailHit || $phoneHit || $streetHit) {
            return (string) $id;
        }
    }

    return '';
}

/** @return array{id:string,created:bool} */
function flow_lead_reparse_ensure_contact(array $hint, bool $create): array
{
    $found = flow_lead_reparse_find_contact($hint);
    if ($found !== '' || !$create) {
        return ['id' => $found, 'created' => false];
    }
    if (!function_exists('flow_kontakt_blank') || !function_exists('flow_kontakter_mutate')) {
        return ['id' => '', 'created' => false];
    }
    $parsed = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address((string) ($hint['address'] ?? ''))
        : ['street' => (string) ($hint['address'] ?? ''), 'street_key' => ''];
    $made = flow_kontakt_blank([
        'name' => (string) ($hint['name'] ?? ''),
        'email' => (string) ($hint['email'] ?? ''),
        'phone' => (string) ($hint['phone'] ?? ''),
        'street' => (string) ($parsed['street'] ?? ''),
        'street_key' => (string) ($parsed['street_key'] ?? ''),
        'postal_code' => (string) ($hint['postal_code'] ?? ''),
        'city' => (string) ($hint['city'] ?? ''),
        'source' => 'leads.reparse_place',
    ]);
    $saved = flow_kontakter_mutate_ids([], static function (array &$contacts) use ($made): ?array {
        $id = trim((string) ($made['id'] ?? ''));
        if ($id === '') {
            return null;
        }
        $contacts[$id] = $made;

        return $made;
    });

    return [
        'id' => is_array($saved) ? trim((string) ($saved['id'] ?? '')) : '',
        'created' => is_array($saved) && trim((string) ($saved['id'] ?? '')) !== '',
    ];
}

function flow_lead_reparse_set_contact(int $id, string $contactId): void
{
    if ($id <= 0 || $contactId === '' || !function_exists('flow_store')) {
        return;
    }
    $store = flow_store();
    if ($store instanceof FlowPdoStore) {
        ReminderRepository::prepare($store->pdo(), 're478168282')->execute([$contactId, flow_tenant_param(), $id]);

        return;
    }
    $store->saveReminder($id, ['contact_id' => $contactId]);
}

function flow_lead_reparse_contact_unused(string $id): bool
{
    if ($id === '' || !function_exists('flow_reminders_every') || !function_exists('flow_store')) {
        return false;
    }
    foreach (flow_reminders_every(flow_store()) as $row) {
        if (is_array($row) && trim((string) ($row['contact_id'] ?? '')) === $id) {
            return false;
        }
    }

    return true;
}

/**
 * Hook leads.reparse_place. dry=1 är standard och skriver inget.
 * dry=0 kräver confirm=CONFIRM. Ångring sparas. Inget mejl eller SMS.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_lead_reparse_place(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : true;
    $base = ['sent' => 0, 'would_send' => false, 'deleted' => 0];
    if (!empty($in['undo'])) {
        return flow_lead_reparse_place_undo($in, $dry) + ['would_send' => false, 'sent' => 0];
    }
    $wanted = flow_lead_reparse_reminder_ids($in);
    $threads = flow_lead_reparse_thread_ids($in);
    $store = function_exists('flow_store') ? flow_store() : null;
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'ingen lagring', 'dry' => $dry ? 1 : 0] + $base;
    }
    $targets = [];
    foreach ($wanted as $id) {
        $rem = flow_lead_reparse_load_reminder($store, $id);
        if (!is_array($rem)) {
            return ['ok' => false, 'error' => 'påminnelse saknas', 'dry' => $dry ? 1 : 0, 'id' => $id] + $base;
        }
        $targets[(int) $rem['id']] = $rem;
    }
    $paired = [];
    if ($wanted !== [] && $threads !== []) {
        $loose = [];
        foreach ($threads as $tid) {
            $rid = flow_lead_reparse_thread_reminder_id($tid);
            if ($rid > 0 && isset($targets[$rid]) && !isset($paired[$rid])) {
                $paired[$rid] = $tid;
                continue;
            }
            $loose[] = $tid;
        }
        foreach ($loose as $tid) {
            $rem = flow_lead_reparse_reminder_for_thread($store, $tid);
            if (is_array($rem)) {
                $rid = (int) $rem['id'];
                $targets[$rid] = $rem;
                if (!isset($paired[$rid])) {
                    $paired[$rid] = $tid;
                }
                continue;
            }
            $open = [];
            foreach (array_keys($targets) as $id) {
                if (!isset($paired[$id])) {
                    $open[] = $id;
                }
            }
            if (count($open) === 1) {
                $paired[$open[0]] = $tid;
                continue;
            }
            return ['ok' => false, 'error' => 'påminnelse saknas', 'dry' => $dry ? 1 : 0, 'thread_id' => $tid] + $base;
        }
    } else {
        foreach ($threads as $tid) {
            $rem = flow_lead_reparse_reminder_for_thread($store, $tid);
            if (!is_array($rem)) {
                return ['ok' => false, 'error' => 'påminnelse saknas', 'dry' => $dry ? 1 : 0, 'thread_id' => $tid] + $base;
            }
            $rid = (int) $rem['id'];
            $targets[$rid] = $rem;
            $paired[$rid] = $tid;
        }
    }
    if ($targets === []) {
        return ['ok' => false, 'error' => 'thread eller reminder krävs', 'dry' => $dry ? 1 : 0] + $base;
    }
    if (!$dry && (string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'dry=0 kräver confirm=CONFIRM', 'dry' => 1, 'written' => 0] + $base;
    }
    $places = [];
    $undoRows = [];
    foreach ($targets as $rem) {
        $id = (int) ($rem['id'] ?? 0);
        $tid = trim((string) ($paired[$id] ?? ''));
        if ($tid === '') {
            $tid = trim((string) ($rem['thread_id'] ?? ''));
        }
        if ($tid === '' && function_exists('flow_reminder_thread_from_text')) {
            $tid = flow_reminder_thread_from_text((string) ($rem['note'] ?? ''));
        }
        if ($tid === '') {
            $tid = flow_lead_reparse_thread_for_reminder($id);
        }
        $before = flow_lead_reparse_place_snapshot($rem);
        $thread = ($tid !== '' && function_exists('flow_auto_thread_by_id')) ? flow_auto_thread_by_id($tid) : null;
        $msg = is_array($thread) && function_exists('flow_auto_quote_lead_message') ? flow_auto_quote_lead_message($thread) : [];
        $cust = $msg !== [] ? flow_lead_customer($msg) : ['name' => '', 'email' => '', 'phone' => '', 'address' => ''];
        $place = function_exists('flow_inkorg_reminder_place_fields')
            ? flow_inkorg_reminder_place_fields((string) ($cust['address'] ?? ''))
            : ['address' => '', 'ort' => '', 'postal' => ''];
        if (trim((string) ($place['ort'] ?? '')) === '' && trim((string) ($place['postal'] ?? '')) === '') {
            return ['ok' => false, 'error' => 'adress saknas i källmejlet', 'dry' => $dry ? 1 : 0, 'id' => $id, 'places' => $places] + $base;
        }
        $hint = [
            'name' => (string) ($cust['name'] ?? ''),
            'email' => (string) ($cust['email'] ?? ''),
            'phone' => (string) ($cust['phone'] ?? ''),
            'address' => (string) ($cust['address'] ?? ''),
            'city' => (string) ($place['ort'] ?? ''),
            'postal_code' => (string) ($place['postal'] ?? ''),
            'require_postal' => true,
        ];
        $linked = flow_lead_reparse_ensure_contact($hint, !$dry);
        $contactId = (string) $linked['id'];
        if (!$dry && $contactId === '') {
            return ['ok' => false, 'error' => 'kontakt kunde inte skapas', 'dry' => 0, 'id' => $id, 'places' => $places] + $base;
        }
        if (!$dry) {
            $patch = [
                'address' => (string) ($place['address'] ?? ''),
                'ort' => (string) ($place['ort'] ?? ''),
                'postal' => (string) ($place['postal'] ?? ''),
            ];
            if ($tid !== '' && trim((string) ($rem['thread_id'] ?? '')) === '') {
                $patch['thread_id'] = $tid;
            }
            $store->saveReminder($id, $patch);
            if ($contactId !== '' && $contactId !== $before['contact_id']) {
                flow_lead_reparse_set_contact($id, $contactId);
            }
            $fresh = function_exists('flow_get_reminder') ? flow_get_reminder($store, $id) : $store->getReminder($id);
            $after = flow_lead_reparse_place_snapshot(is_array($fresh) ? $fresh : $rem);
            $undoRows[] = [
                'id' => $id,
                'address' => (string) ($rem['address'] ?? ''),
                'ort' => (string) ($rem['ort'] ?? ''),
                'postal' => (string) ($rem['postal'] ?? ''),
                'contact_id' => $before['contact_id'],
                'thread_id' => trim((string) ($rem['thread_id'] ?? '')),
                'created_contact' => !empty($linked['created']) ? $contactId : '',
            ];
        } else {
            $shownId = $contactId;
            $shownOrt = (string) ($place['ort'] ?? '');
            $shownPostal = function_exists('flow_kontakt_postal')
                ? flow_kontakt_postal((string) ($place['postal'] ?? ''))
                : trim((string) ($place['postal'] ?? ''));
            if ($shownId !== '') {
                $existing = function_exists('flow_kontakt_get') ? flow_kontakt_get($shownId) : null;
                if (is_array($existing)) {
                    $shownOrt = trim((string) ($existing['city'] ?? $shownOrt));
                    $fromContact = function_exists('flow_kontakt_postal')
                        ? flow_kontakt_postal((string) ($existing['postal_code'] ?? ''))
                        : '';
                    if ($fromContact !== '') {
                        $shownPostal = $fromContact;
                    }
                }
            }
            $after = [
                'ort' => (string) ($place['ort'] ?? ''),
                'postal' => function_exists('flow_kontakt_postal')
                    ? flow_kontakt_postal((string) ($place['postal'] ?? ''))
                    : trim((string) ($place['postal'] ?? '')),
                'contact_id' => $shownId,
                'contact_ort' => $shownOrt,
                'contact_postal' => $shownPostal,
            ];
        }
        $places[] = [
            'id' => $id,
            'thread_id' => $tid,
            'before' => $before,
            'after' => $after,
        ];
    }
    $batch = '';
    if (!$dry) {
        $batch = 'reparse-' . bin2hex(random_bytes(6));
        $all = flow_lead_reparse_undo_load();
        $all[] = ['batch' => $batch, 'at' => date('c'), 'rows' => $undoRows];
        flow_lead_reparse_undo_save($all);
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'written' => $dry ? 0 : count($places),
        'batch' => $batch,
        'places' => $places,
    ] + $base;
}

/**
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_lead_reparse_place_undo(array $in, bool $dry): array
{
    $batch = trim((string) ($in['batch'] ?? ''));
    $base = ['ok' => true, 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0, 'undo' => 1, 'would_send' => false];
    if ($batch === '') {
        return ['ok' => false, 'error' => 'batch krävs', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0];
    }
    $found = null;
    foreach (flow_lead_reparse_undo_load() as $row) {
        if ((string) ($row['batch'] ?? '') === $batch) {
            $found = $row;
        }
    }
    if (!is_array($found)) {
        return ['ok' => false, 'error' => 'not_found', 'dry' => $dry ? 1 : 0, 'sent' => 0, 'deleted' => 0, 'batch' => $batch];
    }
    $rows = is_array($found['rows'] ?? null) ? $found['rows'] : [];
    if ($dry) {
        return $base + ['batch' => $batch, 'rows' => count($rows), 'written' => 0];
    }
    if ((string) ($in['confirm'] ?? '') !== 'CONFIRM') {
        return ['ok' => false, 'error' => 'dry=0 kräver confirm=CONFIRM', 'dry' => 1, 'sent' => 0, 'deleted' => 0, 'batch' => $batch, 'written' => 0];
    }
    $store = flow_store();
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $patch = [
            'address' => (string) ($row['address'] ?? ''),
            'ort' => (string) ($row['ort'] ?? ''),
            'postal' => (string) ($row['postal'] ?? ''),
        ];
        if (array_key_exists('thread_id', $row)) {
            $patch['thread_id'] = trim((string) $row['thread_id']);
        }
        $store->saveReminder($id, $patch);
        flow_lead_reparse_set_contact($id, trim((string) ($row['contact_id'] ?? '')));
        $created = trim((string) ($row['created_contact'] ?? ''));
        if ($created !== '' && flow_lead_reparse_contact_unused($created) && function_exists('flow_kontakt_delete')) {
            try {
                flow_kontakt_delete($created);
            } catch (Throwable) {
            }
        }
    }

    return $base + ['batch' => $batch, 'written' => count($rows)];
}
