<?php

declare(strict_types=1);

/**
 * Koppla kontakt från Inkorgen, ångerspar och ärendeförifyllning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** dry saknas eller är 1. dry=0 skriver. */
function flow_inkorg_link_contact_is_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $d = $input['dry'];
    if ($d === false || $d === 0 || $d === 0.0 || $d === '0') {
        return false;
    }
    if (is_string($d) && in_array(strtolower(trim($d)), ['false', 'no', 'nej', 'off'], true)) {
        return false;
    }

    return true;
}

/**
 * Vad flow_reminder_case_link_contact skulle göra, utan att skriva.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $input
 * @return array{result:string,contact_id:string,would_link:int,would_create:int}
 */
function flow_inkorg_link_contact_plan(string $tid, array $thread, array $input): array
{
    $blank = ['result' => 'skip', 'contact_id' => '', 'would_link' => 0, 'would_create' => 0];
    $hint = flow_reminder_case_link_hint($tid, $thread, $input);
    if ($hint === null || !function_exists('flow_kontakter_load') || !function_exists('flow_kontakt_find')) {
        return $blank;
    }
    $email = function_exists('flow_kontakt_email') ? flow_kontakt_email((string) $hint['email']) : mb_strtolower(trim((string) $hint['email']));
    $phone = function_exists('flow_kontakt_phone') ? flow_kontakt_phone((string) $hint['phone']) : trim((string) $hint['phone']);
    $street = (string) $hint['street'];
    if (function_exists('flow_kontakt_address_placeholder') && flow_kontakt_address_placeholder($street)) {
        $street = '';
    }
    $streetKey = function_exists('flow_kontakt_street_key') ? flow_kontakt_street_key($street) : '';
    $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) $hint['postal_code']) : trim((string) $hint['postal_code']);
    $name = trim((string) $hint['name']);
    $found = flow_kontakt_find(flow_kontakter_load(), $streetKey, $postal, $email, $phone, true, $name, (string) $hint['city']);
    if (is_string($found) && $found !== '') {
        return ['result' => 'link', 'contact_id' => $found, 'would_link' => 1, 'would_create' => 0];
    }
    if (($name === '' && $email === '') || ($streetKey === '' && $email === '' && $phone === '')) {
        return $blank;
    }

    return ['result' => 'create', 'contact_id' => '', 'would_link' => 0, 'would_create' => 1];
}

/** @return array<string, true> */
function flow_inkorg_link_contact_ids(): array
{
    if (!function_exists('flow_kontakter_load')) {
        return [];
    }
    $ids = [];
    foreach (flow_kontakter_load() as $id => $row) {
        $cid = is_array($row) ? trim((string) ($row['id'] ?? $id)) : trim((string) $id);
        if ($cid !== '') {
            $ids[$cid] = true;
        }
    }

    return $ids;
}

function flow_inkorg_link_contact_undo_dir(): string
{
    $root = function_exists('flow_data_dir') ? flow_data_dir() : '';
    if ($root === '') {
        return '';
    }

    return rtrim(str_replace('\\', '/', $root), '/') . '/.private/inkorg-link-contact';
}

function flow_inkorg_link_contact_undo_save(string $tid, string $contactId, bool $created): string
{
    $dir = flow_inkorg_link_contact_undo_dir();
    if ($dir === '' || $tid === '' || $contactId === '') {
        return '';
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return '';
    }
    @chmod($dir, 0700);
    $undoId = 'lc_' . bin2hex(random_bytes(8));
    $path = $dir . '/' . $undoId . '.json';
    $payload = [
        'undo_id' => $undoId,
        'thread_id' => $tid,
        'contact_id' => $contactId,
        'created' => $created ? 1 : 0,
        'at' => date('c'),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return '';
    }
    $tmp = $dir . '/.' . $undoId . '.tmp';
    if (file_put_contents($tmp, $json . "\n") === false) {
        @unlink($tmp);

        return '';
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);

        return '';
    }
    @chmod($path, 0600);

    return $undoId;
}

/**
 * inbox.link_contact. Ett ärende. dry=1 är standard och skriver inget.
 * dry=0 anropar flow_reminder_case_link_contact och sparar undo_id.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_inkorg_link_contact(array $input): array
{
    $dry = flow_inkorg_link_contact_is_dry($input);
    $tid = trim((string) ($input['thread_id'] ?? $input['thread'] ?? ''));
    $base = [
        'ok' => false,
        'action' => 'inbox.link_contact',
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
        'thread_id' => $tid,
        'contact_id' => '',
        'linked' => 0,
        'created' => 0,
        'would_link' => 0,
        'would_create' => 0,
        'result' => '',
        'undo_id' => '',
    ];
    if ($tid === '') {
        return array_merge($base, ['error' => 'ärende saknas']);
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (!is_array($thread) || !function_exists('flow_inkorg_thread_stored') || !flow_inkorg_thread_stored($tid)) {
        return array_merge($base, ['error' => 'ärende saknas']);
    }
    $existing = trim((string) ($thread['contact_id'] ?? ''));
    if ($existing === '' && function_exists('flow_inkorg_thread_meta')) {
        $existing = trim((string) (flow_inkorg_thread_meta($tid)['contact_id'] ?? ''));
    }
    if ($existing !== '') {
        return array_merge($base, [
            'ok' => true,
            'contact_id' => $existing,
            'result' => 'already',
        ]);
    }
    if ($dry) {
        $plan = flow_inkorg_link_contact_plan($tid, $thread, $input);

        return array_merge($base, $plan, ['ok' => $plan['result'] !== 'skip']);
    }
    $before = flow_inkorg_link_contact_ids();
    $contact = flow_reminder_case_link_contact($tid, $thread, $input);
    $cid = is_array($contact) ? trim((string) ($contact['id'] ?? '')) : '';
    if ($cid === '') {
        return array_merge($base, ['error' => 'ingen kontakt', 'result' => 'skip']);
    }
    $created = isset($before[$cid]) ? 0 : 1;
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    $linked = trim((string) ($meta['contact_id'] ?? '')) === $cid ? 1 : 0;
    $undoId = flow_inkorg_link_contact_undo_save($tid, $cid, $created === 1);

    return array_merge($base, [
        'ok' => true,
        'contact_id' => $cid,
        'linked' => $linked,
        'created' => $created,
        'result' => $created === 1 ? 'create' : 'link',
        'undo_id' => $undoId,
    ]);
}

/**
 * Innan automatiken stänger ett ärende efter utskick. CONTACTS_STRICT kräver
 * contact_id när en påminnelse pekar på raden.
 */
function flow_auto_link_contact_before_close(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_reminder_case_link_contact') || !function_exists('flow_inkorg_thread_stored') || !flow_inkorg_thread_stored($tid)) {
        return;
    }
    $have = function_exists('flow_inkorg_thread_meta') ? trim((string) (flow_inkorg_thread_meta($tid)['contact_id'] ?? '')) : '';
    if ($have !== '') {
        return;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (!is_array($thread)) {
        return;
    }
    try {
        flow_reminder_case_link_contact($tid, $thread, []);
    } catch (Throwable) {
    }
}

/**
 * Stängning efter offert får inte falla på CONTACTS_STRICT. Kontakten länkas först.
 *
 * @template T
 * @param callable(): T $write
 * @return T
 */
function flow_offer_close_unlock(callable $write): mixed
{
    $had = array_key_exists('_FLOW_OFFER_CLOSE', $GLOBALS);
    $prev = $GLOBALS['_FLOW_OFFER_CLOSE'] ?? null;
    $GLOBALS['_FLOW_OFFER_CLOSE'] = 1;
    try {
        return $write();
    } finally {
        if ($had) {
            $GLOBALS['_FLOW_OFFER_CLOSE'] = $prev;
        } else {
            unset($GLOBALS['_FLOW_OFFER_CLOSE']);
        }
    }
}

/**
 * Förifyllning från ärendet. Namn, e-post och telefon kommer från avsändaren; kontakten
 * (bara vid träff på e-post eller telefon) fyller tomma fält och adressen. Saknas kontakt
 * skapas och kopplas den när påminnelsen sparas.
 *
 * @return array<string, mixed>
 */
function flow_reminder_case_prefill(string $tid): array
{
    $thread = flow_reminder_case_bundle($tid);
    $snap = flow_reminder_case_fields($thread, flow_reminder_case_contact($thread));
    $company = flow_normalize_company($thread['company'] ?? null) ?? '';
    if ($company === '' && function_exists('flow_inkorg_thread_company')) {
        $company = flow_normalize_company(flow_inkorg_thread_company($thread)) ?? '';
    }
    if ($company === '') {
        $company = flow_selected_company();
    }
    $assignee = flow_reminder_case_assignee($thread, $company);
    if ($assignee === '') {
        $me = flow_reminder_who_me_name($company);
        $assignee = $me ?? '';
    }
    $existing = flow_reminder_case_existing($tid);

    return $snap + [
        'thread_id' => trim($tid),
        'company' => $company,
        'product' => flow_reminder_case_offer($thread),
        'assignee' => $assignee,
        'note' => flow_reminder_case_note($thread),
        'reminder_id' => is_array($existing) ? (int) ($existing['id'] ?? 0) : 0,
    ];
}

/** @return array{href:string,label:string,id:int} */
function flow_inkorg_case_reminder_link(string $tid, string $company = ''): array
{
    $tid = trim($tid);
    $existing = $tid !== '' ? flow_reminder_case_existing($tid) : null;
    if (is_array($existing) && (int) ($existing['id'] ?? 0) > 0) {
        return [
            'href' => flow_reminders_url(flow_reminder_saved_query($existing)),
            'label' => 'Påminnelse',
            'id' => (int) $existing['id'],
        ];
    }
    $company = flow_normalize_company($company) ?? '';
    $q = ['p' => 'reminders', 'ny' => '1', 'thread' => $tid];
    if ($company !== '') {
        $q['co'] = $company;
    }

    return [
        'href' => flow_url('index.php?' . http_build_query($q)),
        'label' => 'Skapa påminnelse',
        'id' => 0,
    ];
}

function flow_inkorg_case_reminder_anchor(string $tid, string $company = '', string $class = ''): string
{
    $link = flow_inkorg_case_reminder_link($tid, $company);
    $class = $class === 'ix-chip' ? 'ix-chip' : '';
    $classAttr = $class !== '' ? ' class="' . $class . '"' : '';

    return '<a' . $classAttr . ' href="' . e($link['href']) . '">' . e($link['label']) . '</a>';
}

/** Om ny=1 redan har en påminnelse: adressen som öppnar den. */
function flow_reminder_ny_existing_url(): string
{
    if ((string) ($_GET['ny'] ?? '') !== '1') {
        return '';
    }
    $tid = trim((string) ($_GET['thread'] ?? ''));
    if ($tid === '') {
        return '';
    }
    $row = flow_reminder_case_existing($tid);
    if (!is_array($row) || (int) ($row['id'] ?? 0) < 1) {
        return '';
    }

    return flow_reminders_url(flow_reminder_saved_query($row));
}

/**
 * @param array<string, mixed> $row
 */
function flow_reminder_case_reuse(FlowStore $store, array $row, string $tid): array
{
    $id = (int) ($row['id'] ?? 0);
    $tid = trim($tid);
    if ($id > 0 && $tid !== '' && trim((string) ($row['thread_id'] ?? '')) === '') {
        try {
            $saved = $store->saveReminder($id, ['thread_id' => $tid]);
            if (is_array($saved)) {
                $row = $saved;
            }
        } catch (Throwable) {
        }
    }
    if ($id > 0 && trim((string) ($row['contact_id'] ?? '')) === '') {
        $bundle = flow_reminder_case_bundle($tid);
        $contact = flow_reminder_contact_from_thread_meta($bundle);
        if (is_array($contact) && !flow_reminder_case_contact_matches($contact, flow_reminder_case_thread_customer($bundle), flow_reminder_case_has_sender($bundle))) {
            $contact = null;
        }
        $cid = is_array($contact) ? trim((string) ($contact['id'] ?? '')) : '';
        if ($cid !== '' && function_exists('flow_kontakt_stamp_reminder')) {
            flow_kontakt_stamp_reminder($store, $id, $cid);
            $fresh = $store->getReminder($id);
            if (is_array($fresh)) {
                $row = $fresh;
            }
        }
    }
    $row['reused'] = true;

    return $row;
}
