<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * kontakter.owner_replace byter namn och personnummer på en ägarplats.
 * Numret tas från exakt ett namn på orderns Lantmäteriet-ägarlista.
 * dry=1 är standard och skriver inget. dry=0 kräver confirm=CONFIRM.
 * Ångring sparas först. Svaret och loggen har bara maskerade nummer.
 */

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_owner_replace_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return [
            'ok' => false,
            'error' => 'Fel token.',
            'action' => 'kontakter.owner_replace',
            'status' => 401,
        ];
    }

    return flow_kontakter_owner_replace_run($store, $input);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_owner_replace_run(FlowStore $store, array $input): array
{
    flow_kontakter_owner_replace_load();
    $GLOBALS['_FLOW_ACTIVE_STORE'] = $store;
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $action = 'kontakter.owner_replace';
    if (flow_kontakter_owner_replace_flag($input['undo'] ?? null)) {
        return flow_kontakter_owner_replace_undo($input, $dry);
    }
    foreach (['personnummer', 'pnr', 'owner_pnr', 'owner_pnr_1', 'owner_pnr_2'] as $banned) {
        if (array_key_exists($banned, $input)) {
            return flow_kontakter_owner_replace_fail('Personnumret tas från orderns ägarlista.', 422, $dry);
        }
    }
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    $contactId = trim((string) ($input['contact_id'] ?? ''));
    $name = trim((string) ($input['name'] ?? ''));
    $slot = (int) ($input['slot'] ?? 0);
    if ($orderId <= 0) {
        return flow_kontakter_owner_replace_fail('ange order_id', 422, $dry);
    }
    if ($contactId === '') {
        return flow_kontakter_owner_replace_fail('ange contact_id', 422, $dry);
    }
    if ($name === '') {
        return flow_kontakter_owner_replace_fail('ange name', 422, $dry);
    }
    if ($slot < 1) {
        return flow_kontakter_owner_replace_fail('ange slot', 422, $dry);
    }
    $order = function_exists('flow_purchase_get') ? flow_purchase_get($orderId) : null;
    if (!is_array($order)) {
        return flow_kontakter_owner_replace_fail('order saknas', 404, $dry, $orderId);
    }
    $linked = trim((string) ($order['contact_id'] ?? ''));
    if ($linked === '' || $linked !== $contactId) {
        return flow_kontakter_owner_replace_fail('kontakten är inte orderns kontakt', 409, $dry, $orderId, $contactId);
    }
    $contact = function_exists('flow_kontakt_get') ? flow_kontakt_get($contactId) : null;
    if (!is_array($contact)) {
        return flow_kontakter_owner_replace_fail('kontakten finns inte', 404, $dry, $orderId, $contactId);
    }
    $owners = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }
    $index = $slot - 1;
    if (!isset($owners[$index])) {
        return flow_kontakter_owner_replace_fail('ägarplatsen finns inte', 404, $dry, $orderId, $contactId, $slot);
    }
    $hits = flow_kontakter_owner_replace_lm_hits($order, $name);
    if ($hits === []) {
        return flow_kontakter_owner_replace_fail('namnet finns inte på orderns ägarlista', 404, $dry, $orderId, $contactId, $slot);
    }
    if (count($hits) > 1) {
        return flow_kontakter_owner_replace_fail('flera namnträffar på ordern', 409, $dry, $orderId, $contactId, $slot);
    }
    $source = $hits[0];
    $sourceName = trim((string) ($source['name'] ?? $source['namn'] ?? ''));
    $sourcePnr = trim((string) ($source['personnummer'] ?? $source['pnr'] ?? ''));
    if ($sourceName === '' || $sourcePnr === '') {
        return flow_kontakter_owner_replace_fail('ägaren saknar personnummer', 422, $dry, $orderId, $contactId, $slot);
    }
    $current = $owners[$index];
    $beforeName = trim((string) ($current['name'] ?? ''));
    $beforePnr = trim((string) ($current['personnummer'] ?? ''));
    $shape = flow_kontakter_owner_replace_pnr_shape($beforePnr);
    if ($shape === []) {
        foreach ($owners as $i => $owner) {
            if ($i === $index) {
                continue;
            }
            $shape = flow_kontakter_owner_replace_pnr_shape((string) ($owner['personnummer'] ?? ''));
            if ($shape !== []) {
                break;
            }
        }
    }
    $nextPnr = flow_kontakter_owner_replace_pnr_like($shape, $sourcePnr);
    if ($nextPnr === '') {
        return flow_kontakter_owner_replace_fail('personnumret har fel format', 422, $dry, $orderId, $contactId, $slot);
    }
    $diff = [
        'before' => flow_kontakter_owner_replace_slot_view($slot, $beforeName, $beforePnr),
        'after' => flow_kontakter_owner_replace_slot_view($slot, $sourceName, $nextPnr),
    ];
    $base = [
        'ok' => true,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'order_id' => $orderId,
        'contact_id' => $contactId,
        'slot' => $slot,
        'undo_id' => '',
        'diff' => $diff,
        'status' => 200,
    ];
    if ($dry) {
        return $base;
    }
    if (trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
        return [
            'ok' => false,
            'error' => 'dry=0 kräver confirm=CONFIRM',
            'action' => $action,
            'dry' => 0,
            'written' => 0,
            'order_id' => $orderId,
            'contact_id' => $contactId,
            'slot' => $slot,
            'undo_id' => '',
            'diff' => $diff,
            'status' => 422,
        ];
    }
    if ($beforePnr !== '' && flow_kontakter_owner_replace_seal($beforePnr) === '') {
        return flow_kontakter_owner_replace_fail('Ångringen kan inte spara det tidigare numret.', 409, false, $orderId, $contactId, $slot);
    }
    if (!function_exists('flow_contacts_sole_undo_add') || !function_exists('flow_contacts_sole_batch')) {
        return flow_kontakter_owner_replace_fail('Ångringshjälpen saknas.', 503, false, $orderId, $contactId, $slot);
    }
    $beforeOwners = [];
    foreach ($owners as $owner) {
        $copy = $owner;
        $sealed = flow_kontakter_owner_replace_seal((string) ($owner['personnummer'] ?? ''));
        if ($sealed !== '') {
            $copy['pnr_sealed'] = $sealed;
        }
        $beforeOwners[] = $copy;
    }
    $seenAt = trim((string) ($contact['updated_at'] ?? ''));
    $batch = flow_contacts_sole_batch();
    $nextHmac = function_exists('flow_contacts_sole_pnr_hmac') ? flow_contacts_sole_pnr_hmac($nextPnr) : '';
    $logged = flow_contacts_sole_undo_add($batch, 1, 'owner', 'contact', $contactId, [
        'owners' => $beforeOwners,
        'updated_at' => $seenAt,
        'slot' => $slot,
        'name' => $beforeName,
        'pnr_sealed' => flow_kontakter_owner_replace_seal($beforePnr),
    ], [
        'slot' => $slot,
        'name' => $sourceName,
        'pnr_hmac' => $nextHmac,
        'result' => 'wrote',
    ]);
    if (!$logged) {
        return flow_kontakter_owner_replace_fail('Kunde inte spara ångringen.', 503, false, $orderId, $contactId, $slot);
    }
    if (isset($GLOBALS['_FLOW_OWNER_REPLACE_TOUCH']) && is_callable($GLOBALS['_FLOW_OWNER_REPLACE_TOUCH'])) {
        ($GLOBALS['_FLOW_OWNER_REPLACE_TOUCH'])();
    }
    $fresh = function_exists('flow_kontakt_get') ? flow_kontakt_get($contactId) : null;
    $freshAt = is_array($fresh) ? trim((string) ($fresh['updated_at'] ?? '')) : '';
    if (!is_array($fresh) || $freshAt !== $seenAt) {
        if (function_exists('flow_contacts_sole_undo_mark')) {
            flow_contacts_sole_undo_mark($batch);
        }

        return flow_kontakter_owner_replace_fail('Kontakten har ändrats. Bytet gjordes inte.', 409, false, $orderId, $contactId, $slot);
    }
    $owners[$index]['name'] = $sourceName;
    $owners[$index]['personnummer'] = $nextPnr;
    if (!function_exists('flow_fastighet_write_contact') || !flow_kontakter_owner_replace_write($contactId, $owners)) {
        if (function_exists('flow_contacts_sole_undo_mark')) {
            flow_contacts_sole_undo_mark($batch);
        }

        return flow_kontakter_owner_replace_fail('Numret kunde inte sparas på kontakten.', 503, false, $orderId, $contactId, $slot);
    }
    flow_kontakter_owner_replace_log($orderId, $contactId, $slot, $beforeName, $sourceName, $beforePnr, $nextPnr);
    $base['dry'] = 0;
    $base['written'] = 1;
    $base['undo_id'] = $batch;

    return $base;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_owner_replace_undo(array $input, bool $dry): array
{
    $action = 'kontakter.owner_replace';
    $batch = trim((string) ($input['undo_id'] ?? $input['batch_id'] ?? ''));
    if ($batch === '') {
        return flow_kontakter_owner_replace_fail('ange undo_id', 422, $dry);
    }
    $row = null;
    if (function_exists('flow_contacts_sole_undo_all')) {
        foreach (flow_contacts_sole_undo_all() as $item) {
            if ((string) ($item['batch_id'] ?? '') === $batch && (string) ($item['kind'] ?? '') === 'owner' && (int) ($item['undone'] ?? 0) === 0) {
                $row = $item;
                break;
            }
        }
    }
    if (!is_array($row)) {
        return flow_kontakter_owner_replace_fail('Ingen ångring att läsa.', 404, $dry);
    }
    $before = json_decode((string) ($row['before_json'] ?? ''), true);
    $after = json_decode((string) ($row['after_json'] ?? ''), true);
    $contactId = trim((string) ($row['entity_id'] ?? ''));
    $base = [
        'ok' => true,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'undo_id' => $batch,
        'contact_id' => $contactId,
        'status' => 200,
    ];
    if ($dry) {
        return $base;
    }
    if (trim((string) ($input['confirm'] ?? '')) !== 'CONFIRM') {
        return [
            'ok' => false,
            'error' => 'dry=0 kräver confirm=CONFIRM',
            'action' => $action,
            'dry' => 0,
            'written' => 0,
            'undo_id' => $batch,
            'status' => 422,
        ];
    }
    $live = $contactId !== '' && function_exists('flow_kontakt_get') ? flow_kontakt_get($contactId) : null;
    $currentOwners = [];
    if (is_array($live)) {
        foreach (is_array($live['owners'] ?? null) ? $live['owners'] : [] as $owner) {
            if (is_array($owner)) {
                $currentOwners[] = $owner;
            }
        }
    }
    $beforeOwners = is_array($before) && is_array($before['owners'] ?? null) ? $before['owners'] : [];
    $slot = (int) (is_array($before) ? ($before['slot'] ?? 0) : 0);
    if ($slot < 1 && is_array($after)) {
        $slot = (int) ($after['slot'] ?? 0);
    }
    $index = $slot - 1;
    if ($contactId === '' || $beforeOwners === [] || !isset($currentOwners[$index]) || !function_exists('flow_fastighet_write_contact')) {
        return flow_kontakter_owner_replace_fail('Ångringen kunde inte läsas.', 409, false);
    }
    $expectedName = trim((string) (is_array($after) ? ($after['name'] ?? '') : ''));
    $expectedHmac = trim((string) (is_array($after) ? ($after['pnr_hmac'] ?? '') : ''));
    $liveSlot = $currentOwners[$index];
    $liveName = trim((string) ($liveSlot['name'] ?? ''));
    $livePnr = trim((string) ($liveSlot['personnummer'] ?? ''));
    $nameSame = $expectedName !== '' && $liveName === $expectedName;
    $pnrSame = $expectedHmac !== '' && function_exists('flow_contacts_sole_pnr_hmac_matches') && flow_contacts_sole_pnr_hmac_matches($livePnr, $expectedHmac);
    if (!$nameSame || !$pnrSame) {
        return flow_kontakter_owner_replace_fail('ägarplatsen har ändrats sedan bytet.', 409, false, 0, $contactId, $slot);
    }
    $listed = array_values(array_filter($beforeOwners, 'is_array'));
    $prior = $listed[$index] ?? null;
    if (!is_array($prior)) {
        return flow_kontakter_owner_replace_fail('Ångringen kunde inte läsas.', 409, false);
    }
    $sealed = trim((string) (is_array($before) ? ($before['pnr_sealed'] ?? '') : ''));
    if ($sealed === '') {
        $sealed = trim((string) ($prior['pnr_sealed'] ?? ''));
    }
    $priorName = trim((string) (is_array($before) ? ($before['name'] ?? '') : ''));
    if ($priorName === '') {
        $priorName = trim((string) ($prior['name'] ?? ''));
    }
    $priorPnr = $sealed !== '' ? flow_kontakter_owner_replace_unseal($sealed) : '';
    if ($sealed !== '' && $priorPnr === '') {
        return flow_kontakter_owner_replace_fail('Ångringen kunde inte läsa det tidigare numret.', 409, false, 0, $contactId, $slot);
    }
    $currentOwners[$index]['name'] = $priorName;
    $currentOwners[$index]['personnummer'] = $priorPnr;
    if (!flow_kontakter_owner_replace_write($contactId, $currentOwners)) {
        return flow_kontakter_owner_replace_fail('Ångringen kunde inte skrivas.', 503, false);
    }
    if (function_exists('flow_contacts_sole_undo_mark')) {
        flow_contacts_sole_undo_mark($batch);
    }
    $base['dry'] = 0;
    $base['written'] = 1;

    return $base;
}

/**
 * @param list<array<string, mixed>> $owners
 */
function flow_kontakter_owner_replace_write(string $contactId, array $owners): bool
{
    $GLOBALS['_FLOW_IDNR_KEEP_OWNER_PNR'] = true;
    try {
        return flow_fastighet_write_contact($contactId, ['owners' => $owners]);
    } finally {
        unset($GLOBALS['_FLOW_IDNR_KEEP_OWNER_PNR']);
    }
}

function flow_kontakter_owner_replace_load(): void
{
    foreach (['kontakter.php', 'contacts_sole.php', 'fastighet_refresh.php'] as $name) {
        $file = __DIR__ . '/' . $name;
        if (is_file($file)) {
            require_once $file;
        }
    }
}

function flow_kontakter_owner_replace_flag(mixed $value): bool
{
    return $value === true || $value === 1 || $value === '1' || $value === 'true';
}

function flow_kontakter_owner_replace_name_key(string $name): string
{
    if (function_exists('flow_contacts_sole_name_key')) {
        return flow_contacts_sole_name_key($name);
    }
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}

/**
 * @param array<string, mixed> $order
 * @return list<array<string, mixed>>
 */
function flow_kontakter_owner_replace_lm_hits(array $order, string $name): array
{
    $key = flow_kontakter_owner_replace_name_key($name);
    if ($key === '') {
        return [];
    }
    $hits = [];
    foreach (is_array($order['owners'] ?? null) ? $order['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $ownerName = trim((string) ($owner['name'] ?? $owner['namn'] ?? ''));
        if ($ownerName !== '' && flow_kontakter_owner_replace_name_key($ownerName) === $key) {
            $hits[] = $owner;
        }
    }

    return $hits;
}

/**
 * @return array{width:int,dash:bool}|array{}
 */
function flow_kontakter_owner_replace_pnr_shape(string $existing): array
{
    $digits = preg_replace('/\D+/', '', $existing) ?? '';
    if (strlen($digits) !== 10 && strlen($digits) !== 12) {
        return [];
    }

    return ['width' => strlen($digits), 'dash' => str_contains($existing, '-')];
}

/**
 * @param array{width:int,dash:bool}|array{} $shape
 */
function flow_kontakter_owner_replace_pnr_like(array $shape, string $source): string
{
    $digits = function_exists('flow_norm_pnr_digits') ? flow_norm_pnr_digits($source) : '';
    if (strlen($digits) !== 12) {
        return '';
    }
    if ($shape === []) {
        return $digits;
    }
    $body = $shape['width'] === 10 ? substr($digits, 2) : $digits;
    if (!empty($shape['dash'])) {
        $cut = $shape['width'] === 10 ? 6 : 8;

        return substr($body, 0, $cut) . '-' . substr($body, $cut);
    }

    return $body;
}

/** @return array{slot:int,name:string,personnummer:string} */
function flow_kontakter_owner_replace_slot_view(int $slot, string $name, string $pnr): array
{
    $masked = function_exists('flow_kontakt_pnr_mask') ? flow_kontakt_pnr_mask($pnr) : '';

    return [
        'slot' => $slot,
        'name' => $name,
        'personnummer' => $masked,
    ];
}

function flow_kontakter_owner_replace_seal(string $pnr): string
{
    $pnr = trim($pnr);
    if ($pnr === '' || !function_exists('openssl_encrypt')) {
        return '';
    }
    $key = function_exists('flow_contacts_sole_pnr_hmac_key') ? flow_contacts_sole_pnr_hmac_key() : '';
    if ($key === '') {
        return '';
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($pnr, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv, $tag);
    if (!is_string($cipher) || strlen($tag) !== 16) {
        return '';
    }

    return base64_encode($iv . $tag . $cipher);
}

function flow_kontakter_owner_replace_unseal(string $sealed): string
{
    $sealed = trim($sealed);
    if ($sealed === '' || !function_exists('openssl_decrypt')) {
        return '';
    }
    $key = function_exists('flow_contacts_sole_pnr_hmac_key') ? flow_contacts_sole_pnr_hmac_key() : '';
    if ($key === '') {
        return '';
    }
    $raw = base64_decode($sealed, true);
    if (!is_string($raw) || strlen($raw) < 29) {
        return '';
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('sha256', $key, true), OPENSSL_RAW_DATA, $iv, $tag);

    return is_string($plain) ? $plain : '';
}

function flow_kontakter_owner_replace_log(int $orderId, string $contactId, int $slot, string $beforeName, string $afterName, string $beforePnr, string $afterPnr): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $beforeMask = function_exists('flow_kontakt_pnr_mask') ? flow_kontakt_pnr_mask($beforePnr) : '';
    $afterMask = function_exists('flow_kontakt_pnr_mask') ? flow_kontakt_pnr_mask($afterPnr) : '';
    $message = 'kontakter.owner_replace order ' . $orderId
        . ' plats ' . $slot
        . ' ' . $beforeName . ' → ' . $afterName
        . ' ' . $beforeMask . ' → ' . $afterMask;
    try {
        flow_log_app_error('kontakter', $message, ['level' => 'info']);
    } catch (Throwable) {
    }
}

/**
 * @return array<string, mixed>
 */
function flow_kontakter_owner_replace_fail(string $error, int $status, bool $dry, int $orderId = 0, string $contactId = '', int $slot = 0): array
{
    $out = [
        'ok' => false,
        'error' => $error,
        'action' => 'kontakter.owner_replace',
        'dry' => $dry ? 1 : 0,
        'written' => 0,
        'undo_id' => '',
        'status' => $status,
    ];
    if ($orderId > 0) {
        $out['order_id'] = $orderId;
    }
    if ($contactId !== '') {
        $out['contact_id'] = $contactId;
    }
    if ($slot > 0) {
        $out['slot'] = $slot;
    }

    return $out;
}
