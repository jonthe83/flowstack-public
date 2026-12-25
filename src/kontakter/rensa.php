<?php

declare(strict_types=1);

/**
 * Pekade id, företagsgranskning, rensning och avslöjande av personnummer.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kontakt-id som ett importerat Help Scout-ärende, en inkorgstråd,
 * en påminnelse, en order eller en bokning pekar på.
 *
 * @return array<string, true>
 */
function flow_kontakt_pointed_ids(FlowStore $store): array
{
    $ids = [];
    $add = static function (string $id) use (&$ids): void {
        $id = trim($id);
        if ($id !== '') {
            $ids[$id] = true;
        }
    };
    foreach (flow_kontakt_collect_sources($store) as $item) {
        if (is_array($item)) {
            $add((string) ($item['contact_id'] ?? ''));
        }
    }
    if (function_exists('flow_inkorg_threads')) {
        foreach (flow_inkorg_threads() as $thread) {
            if (is_array($thread)) {
                $add((string) ($thread['contact_id'] ?? ''));
            }
        }
    }
    if (flow_kontakt_hs_enabled() && function_exists('flow_hs_import_index')) {
        foreach (function_exists('flow_hs_import_index_iter') ? flow_hs_import_index_iter() : flow_hs_import_index()['by_id'] as $row) {
            if (is_array($row) && empty($row['deleted'])) {
                $add((string) ($row['contact_id'] ?? ''));
            }
        }
    }
    return $ids;
}

/**
 * Bolag utan person som något redan pekar på. De lämnas kvar och listas här.
 *
 * @return list<array{id:string,reason:string}>
 */
function flow_kontakter_company_review(FlowStore $store): array
{
    $pointed = flow_kontakt_pointed_ids($store);
    $out = [];
    foreach (flow_kontakter_load() as $id => $row) {
        $id = (string) $id;
        if (!is_array($row) || !isset($pointed[$id]) || !flow_kontakt_row_company_without_person($row)) {
            continue;
        }
        $out[] = ['id' => $id, 'reason' => 'company?'];
    }
    return $out;
}

/**
 * Kontakter vars alla källor är skräp, test, personal eller bara skipped_internal.
 * Leverantörer, nyhetsbrev, egna varumärken, formulär, interna händelser och
 * bolag utan person föreslås när inget pekar på dem och de saknar personnummer.
 * Ett importerat ärende, en inkorgstråd, en påminnelse, en order eller en bokning
 * som pekar på kontakten lämnar den kvar, oavsett skäl.
 *
 * @return list<array{id:string,name:string,sources:list<array{kind:string,id:string}>,reason:string}>
 */
function flow_kontakter_prune_candidates(FlowStore $store): array
{
    $byContact = [];
    foreach (flow_kontakt_collect_sources($store) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $cid = trim((string) ($item['contact_id'] ?? ''));
        if ($cid === '') {
            continue;
        }
        $byContact[$cid][] = $item;
    }
    $pointed = flow_kontakt_pointed_ids($store);
    $out = [];
    foreach (flow_kontakter_load() as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) $id;
        if (flow_kontakt_row_has_personnummer($row) || isset($pointed[$id])) {
            continue;
        }
        $sources = $byContact[$id] ?? [];
        $listed = [];
        $disposableOnly = $sources !== [];
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            if (!flow_kontakt_source_is_disposable($source) && !flow_kontakt_source_is_skipped_internal($source)) {
                $disposableOnly = false;
            }
            $listed[] = [
                'kind' => (string) ($source['kind'] ?? ''),
                'id' => (string) ($source['id'] ?? ''),
            ];
        }
        $name = flow_kontakt_row_display_name($row);
        $reason = flow_kontakt_noncustomer_reason($row);
        if ($reason === '' && flow_kontakt_row_company_without_person($row)) {
            $reason = 'company';
        }
        $staff = flow_kontakt_named_staff($name) || flow_kontakt_row_is_staff($row);
        $staffInternal = $staff && flow_kontakt_sources_are_internal($sources);
        $sourcelessStaff = $sources === [] && $staff;
        if (!$disposableOnly && $reason === '' && !$staffInternal && !$sourcelessStaff) {
            continue;
        }
        if ($sources === [] && !$staff && $reason === '') {
            continue;
        }
        if (flow_kontakt_name_is_email($name)) {
            $name = '';
        }
        $out[] = ['id' => $id, 'name' => $name, 'sources' => $listed, 'reason' => $reason !== '' ? $reason : ($staff ? 'staff' : 'junk')];
    }
    return $out;
}

/** Tar bort contact_id på en inkorgskontakt om fältet finns. Övriga fält lämnas. */
function flow_kontakt_clear_inbox(string $id): bool
{
    $id = trim($id);
    if (function_exists('flow_inkorg_contacts_archived') && flow_inkorg_contacts_archived()) {
        return false;
    }
    if ($id === '' || !function_exists('flow_inkorg_contacts') || !function_exists('flow_inkorg_locked')) {
        return false;
    }
    $row = flow_inkorg_contacts()[$id] ?? null;
    if (!is_array($row) || trim((string) ($row['contact_id'] ?? '')) === '') {
        return false;
    }
    flow_kontakt_inbox_locked(function (?array $data) use ($id): array {
        $data = is_array($data) ? $data : ['contacts' => []];
        $contacts = is_array($data['contacts'] ?? null) ? $data['contacts'] : [];
        if (!isset($contacts[$id]) || !is_array($contacts[$id]) || trim((string) ($contacts[$id]['contact_id'] ?? '')) === '') {
            return [false, null];
        }
        unset($contacts[$id]['contact_id']);
        $data['contacts'] = $contacts;
        return [true, $data];
    });
    return true;
}

/**
 * Hook kontakter.prune. dry=1 är standard och skriver inget.
 * dry=0 tar bort kontakten och nollar contact_id. Källposternas övriga fält rörs inte.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_prune(array $input, ?FlowStore $store = null): array
{
    $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
    if (!$store instanceof FlowStore) {
        return ['ok' => false, 'error' => 'Ingen lagring.'];
    }
    $dry = flow_kontakt_dry($input);
    $allowMass = flow_kontakt_allow_mass($input);
    $candidates = flow_kontakter_prune_candidates($store);
    $ids = [];
    foreach ($candidates as $candidate) {
        $ids[] = (string) $candidate['id'];
    }
    $total = count(flow_kontakter_load());
    $drop = count($ids);
    $blocked = flow_kontakter_mass_delete_blocked($total, $drop);
    $summary = [];
    foreach ($candidates as $candidate) {
        $summary[] = [
            'id' => (string) ($candidate['id'] ?? ''),
            'reason' => (string) ($candidate['reason'] ?? ''),
        ];
    }
    if (!$dry && $blocked && !$allowMass) {
        return flow_kontakt_strip_secrets([
            'ok' => false,
            'dry' => false,
            'error' => flow_kontakter_mass_delete_error($total, $drop),
            'blocked' => true,
            'contacts' => $candidates,
            'summary' => $summary,
            'removed' => 0,
            'would_remove' => $drop,
        ]);
    }
    $removed = 0;
    if (!$dry && $candidates !== []) {
        foreach ($candidates as $candidate) {
            foreach ($candidate['sources'] as $source) {
                $kind = (string) ($source['kind'] ?? '');
                $sid = (string) ($source['id'] ?? '');
                if ($kind === 'reminder') {
                    flow_kontakt_clear_reminder($store, (int) $sid);
                } elseif ($kind === 'booking') {
                    flow_kontakt_clear_booking($store, (int) $sid);
                } elseif ($kind === 'order') {
                    flow_kontakt_clear_order((int) $sid);
                } elseif ($kind === 'inbox') {
                    flow_kontakt_clear_inbox($sid);
                }
            }
        }
        flow_kontakter_mutate(function (array &$contacts) use ($ids): void {
            foreach ($ids as $id) {
                unset($contacts[$id]);
            }
        }, $allowMass);
        $removed = count($ids);
    }
    return flow_kontakt_strip_secrets([
        'ok' => true,
        'dry' => $dry,
        'blocked' => $blocked,
        'contacts' => $candidates,
        'summary' => $summary,
        'removed' => $dry ? 0 : $removed,
        'would_remove' => $drop,
    ]);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_prune_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_kontakter_prune($input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;
    return $result;
}

/**
 * Hela personnumret till inloggad personal. Anropas bara från Visa.
 * Numret får inte hamna i logg, feltext eller sidans källkod.
 */
function flow_kontakt_reveal_personnummer(string $id, string $slot): string
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        throw new InvalidArgumentException('Logga in.');
    }
    $row = flow_kontakt_get($id);
    if (!is_array($row)) {
        throw new InvalidArgumentException('Kontakten saknas.');
    }
    $index = $slot === '2' ? 1 : ($slot === '1' ? 0 : -1);
    if ($index < 0) {
        throw new InvalidArgumentException('Välj en ägare.');
    }
    $owners = array_values(is_array($row['owners'] ?? null) ? $row['owners'] : []);
    $owner = $owners[$index] ?? null;
    $pnr = is_array($owner) ? trim((string) ($owner['personnummer'] ?? '')) : '';
    if ($pnr === '') {
        throw new InvalidArgumentException('Inget personnummer sparat.');
    }
    return $pnr;
}
