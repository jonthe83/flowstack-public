<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Delar «Gata Nr[, ][postnr] Ort» till gata, postnummer och ort.
 * Kontakten är källan. En ensam bokstav efter husnumret blir «38A».
 * Två eller fler bokstäver efter numret är ort när ortfältet är tomt
 * Postnummer sparas bara när det redan står i adressen. Saknas det lämnas
 * fältet tomt. Inget uppslag görs här. Lantmäteriet körs när ordern skapas.
 * En platshållare är bara tom gata, paret 11111 Stockholm eller 22222 Skåne,
 * och region-markören. Den raden och markören rörs inte. En riktig
 * 111 11 Stockholm visas. Komplett data skrivs inte över.
 *
 * kontakter.split_city är torr som standard. dry=0 kräver confirm=CONFIRM.
 * Ångra: kontakter.split_city_undo, eller samma hook med undo=1 och batch.
 */

/**
 * @return array{street:string,postal:string,city:string,status:string,moved:bool,trimmed:bool,postal_filled:bool,letter:bool,reason:string}
 */
function flow_kontakt_split_place(string $street, string $postal, string $city): array
{
    $streetIn = trim(preg_replace('/\s+/u', ' ', $street) ?? $street);
    $postalNorm = function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : trim($postal);
    $cityNorm = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($city) : trim($city);
    $postalWas = $postalNorm;
    $cityWas = $cityNorm;

    $base = [
        'street' => $streetIn,
        'postal' => $postalNorm,
        'city' => $cityNorm,
        'status' => 'already',
        'moved' => false,
        'trimmed' => false,
        'postal_filled' => false,
        'letter' => false,
        'reason' => '',
    ];
    if ($streetIn === '') {
        return $base;
    }

    $parsed = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address($streetIn)
        : ['street' => $streetIn, 'postal' => '', 'city' => '', 'postal_invalid' => false];
    if (!empty($parsed['postal_invalid'])) {
        $base['status'] = 'uncertain';
        $base['reason'] = 'ogiltigt_postnummer';

        return $base;
    }
    $nextStreet = trim((string) ($parsed['street'] ?? $streetIn));
    $nextPostal = trim((string) ($parsed['postal'] ?? ''));
    $nextCity = function_exists('flow_kontakt_city_name')
        ? flow_kontakt_city_name((string) ($parsed['city'] ?? ''))
        : trim((string) ($parsed['city'] ?? ''));
    if ($nextPostal === '') {
        $nextPostal = $postalWas;
    }
    if ($nextCity === '' && $cityWas !== '') {
        $nextCity = $cityWas;
    }

    if ($nextCity === '' || ($cityWas !== '' && flow_kontakt_split_same_city($nextCity, $cityWas) && flow_kontakt_split_tail_left($nextStreet, $nextCity))) {
        $peeled = flow_kontakt_split_peel($nextStreet);
        if ($peeled['reason'] !== '') {
            $base['status'] = 'uncertain';
            $base['reason'] = $peeled['reason'];

            return $base;
        }
        if ($peeled['city'] !== '') {
            if ($nextCity !== '' && !flow_kontakt_split_same_city($nextCity, $peeled['city'])) {
                $base['status'] = 'uncertain';
                $base['reason'] = 'annan_ort';

                return $base;
            }
            $nextStreet = $peeled['street'];
            if ($nextCity === '') {
                $nextCity = $peeled['city'];
            }
        }
    }

    if ($cityWas !== '' && $nextCity !== '' && !flow_kontakt_split_same_city($cityWas, $nextCity)) {
        $base['status'] = 'uncertain';
        $base['reason'] = 'annan_ort';

        return $base;
    }
    if ($postalWas !== '' && $nextPostal !== '' && $postalWas !== $nextPostal) {
        $base['status'] = 'uncertain';
        $base['reason'] = 'annat_postnummer';

        return $base;
    }
    if ($nextCity !== '' && $cityWas === '' && preg_match('/\d/u', $nextStreet) !== 1) {
        $base['status'] = 'uncertain';
        $base['reason'] = 'ingen_siffra';

        return $base;
    }
    if (($postalNorm === '11111' || $postalNorm === '22222') && $nextCity !== '' && !flow_kontakt_split_same_city($nextCity, $cityNorm)) {
        $base['status'] = 'uncertain';
        $base['reason'] = 'platshallare';

        return $base;
    }

    $cut = $nextStreet !== $streetIn;
    $letterStreet = function_exists('flow_norm_street_letter') ? flow_norm_street_letter($nextStreet) : $nextStreet;
    $letter = $letterStreet !== $nextStreet;
    $nextStreet = $letterStreet;

    $moved = $cityWas === '' && $nextCity !== '' && $nextCity !== $cityNorm;
    $trimmed = $cut && !$moved && (
        ($cityWas !== '' && flow_kontakt_split_same_city($nextCity, $cityWas))
        || $postalWas !== ''
    );
    $postalFilled = $postalWas === '' && $nextPostal !== '' && $nextPostal !== $postalNorm;
    $status = 'already';
    if ($moved) {
        $status = 'moved';
    } elseif ($postalFilled) {
        $status = 'postal_filled';
    } elseif ($trimmed) {
        $status = 'trimmed';
    } elseif ($letter) {
        $status = 'letter';
    }
    if (!$moved && !$trimmed && !$postalFilled && !$letter) {
        $nextStreet = $streetIn;
        $nextPostal = $postalNorm;
        $nextCity = $cityNorm;
    } else {
        if (!$moved && !$trimmed && !$letter && !$cut) {
            $nextStreet = $streetIn;
        }
        if (!$postalFilled) {
            $nextPostal = $postalNorm;
        }
        if (!$moved && $cityNorm !== '') {
            $nextCity = $cityNorm;
        }
    }

    return [
        'street' => $nextStreet,
        'postal' => $nextPostal,
        'city' => $nextCity,
        'status' => $status,
        'moved' => $moved,
        'trimmed' => $trimmed,
        'postal_filled' => $postalFilled,
        'letter' => $letter,
        'reason' => '',
    ];
}

function flow_kontakt_split_writes(array $split): bool
{
    return ($split['status'] ?? '') !== 'uncertain'
        && (!empty($split['moved']) || !empty($split['trimmed']) || !empty($split['postal_filled']));
}

function flow_kontakt_split_same_city(string $a, string $b): bool
{
    $a = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($a) : trim($a);
    $b = function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($b) : trim($b);
    if (function_exists('flow_kontakt_city_key')) {
        $ka = flow_kontakt_city_key($a);
        $kb = flow_kontakt_city_key($b);

        return $ka !== '' && $ka === $kb;
    }
    $fold = static function (string $value): string {
        return function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($value) : mb_strtolower($value, 'UTF-8');
    };

    return $a !== '' && $fold($a) === $fold($b);
}

/** Ort sitter kvar efter husnumret även när fältet redan har samma ort. */
function flow_kontakt_split_tail_left(string $street, string $city): bool
{
    $street = trim($street);
    $city = trim($city);
    if ($street === '' || $city === '') {
        return false;
    }
    $foldStreet = function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($street) : mb_strtolower($street, 'UTF-8');
    $foldCity = function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($city) : mb_strtolower($city, 'UTF-8');

    return str_ends_with($foldStreet, $foldCity);
}

/**
 * @return array{street:string,city:string,reason:string}
 */
function flow_kontakt_split_peel(string $street): array
{
    $street = trim($street);
    $keep = ['street' => $street, 'city' => '', 'reason' => ''];
    if ($street === '' || preg_match('/\d/u', $street) !== 1) {
        return $keep;
    }
    if (function_exists('flow_kontakt_is_po_box') && flow_kontakt_is_po_box($street)) {
        return $keep;
    }
    if (preg_match('/^(.+?\d+(?:\s*-\s*\d+)?\s*\p{L}?)\s+(\p{L}[\p{L}\s-]*)$/u', $street, $m) !== 1) {
        if (preg_match('/\d\s+\S/u', $street) === 1) {
            return ['street' => $street, 'city' => '', 'reason' => 'oklar_svans'];
        }

        return $keep;
    }
    $head = trim((string) $m[1]);
    $tail = trim((string) $m[2]);
    $words = preg_split('/\s+/u', $tail) ?: [];
    if ($words === []) {
        return $keep;
    }
    $units = ['lgh', 'lagenhet', 'trappa', 'tr', 'vaning', 'van', 'nb', 'bv', 'nedre', 'ovre', 'norra', 'sodra', 'ostra', 'vastra', 'uppg', 'hus'];
    $cityWords = [];
    foreach ($words as $i => $word) {
        $fold = function_exists('flow_kontakt_fold_text')
            ? flow_kontakt_fold_text($word)
            : (function_exists('mb_strtolower') ? mb_strtolower($word, 'UTF-8') : strtolower($word));
        if (in_array($fold, $units, true) || preg_match('/\d/u', $word) === 1) {
            return ['street' => $street, 'city' => '', 'reason' => 'oklar_svans'];
        }
        if (preg_match('/^\p{L}$/u', $word) === 1) {
            if ($i === 0 && $cityWords === []) {
                $head = trim($head . ' ' . $word);
                continue;
            }

            return ['street' => $street, 'city' => '', 'reason' => 'oklar_svans'];
        }
        // Gemener efter husnumret är fritext («… 1 redigerad»), inte en ort. Ortnamn börjar med versal.
        if (preg_match('/^\p{L}{2,}(?:-\p{L}{2,})*$/u', $word) !== 1 || preg_match('/^\p{Lu}/u', $word) !== 1) {
            return ['street' => $street, 'city' => '', 'reason' => 'oklar_svans'];
        }
        $cityWords[] = $word;
    }
    if ($cityWords === []) {
        return $keep;
    }
    $city = function_exists('flow_kontakt_city_name')
        ? flow_kontakt_city_name(implode(' ', $cityWords))
        : implode(' ', $cityWords);
    if ($city === '') {
        return $keep;
    }
    $fold = static function (string $value): string {
        return function_exists('flow_kontakt_fold_text') ? flow_kontakt_fold_text($value) : mb_strtolower($value, 'UTF-8');
    };
    $prefixTokens = preg_split('/\s+/u', $fold($head)) ?: [];
    $seenInStreet = true;
    foreach ($cityWords as $word) {
        if (!in_array($fold($word), $prefixTokens, true)) {
            $seenInStreet = false;
            break;
        }
    }
    if ($seenInStreet) {
        return $keep;
    }

    return ['street' => $head, 'city' => $city, 'reason' => ''];
}

/**
 * Visning. En riktig 111 11 Stockholm lämnas. Bara text som redan innehåller
 * gata och ort delas. Platshållare med markör sköts av flow_adress_region_placeholder_kind.
 *
 * @return array{street:string,postal:string,city:string}
 */
function flow_kontakt_read_place(string $street, string $postal, string $city): array
{
    // Minne med tenant i nyckeln (försiktighet: kedjan läser i dag bara globala, konstanta ortlistor).
    static $memo = [];
    $key = (function_exists('flow_tenant_id') ? flow_tenant_id() : 0) . "\0" . $street . "\0" . $postal . "\0" . $city;
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    if (count($memo) >= 50000) {
        $memo = [];
    }

    return $memo[$key] = flow_kontakt_read_place_uncached($street, $postal, $city);
}

/** @return array{street:string,postal:string,city:string} */
function flow_kontakt_read_place_uncached(string $street, string $postal, string $city): array
{
    $split = flow_kontakt_split_place($street, $postal, $city);
    if (($split['status'] ?? '') !== 'uncertain' && (!empty($split['moved']) || !empty($split['trimmed']) || !empty($split['postal_filled']))) {
        $street = (string) $split['street'];
        $postal = (string) $split['postal'];
        $city = (string) $split['city'];
    }

    return [
        'street' => trim($street),
        'postal' => function_exists('flow_kontakt_postal') ? flow_kontakt_postal($postal) : trim($postal),
        'city' => function_exists('flow_kontakt_city_name') ? flow_kontakt_city_name($city) : trim($city),
    ];
}

function flow_kontakt_place_display(string $street, string $city): string
{
    $street = trim($street);
    $city = trim($city);
    if ($street !== '' && $city !== '') {
        return $street . ', ' . $city;
    }

    return $street !== '' ? $street : $city;
}

/**
 * @param array<string, mixed> $row
 * @return array{row:array<string,mixed>,split:array<string,mixed>}
 */
function flow_kontakt_split_apply_row(array $row): array
{
    $street = trim((string) ($row['street'] ?? ''));
    $postal = trim((string) ($row['postal_code'] ?? ''));
    $city = trim((string) ($row['city'] ?? ''));
    if (function_exists('flow_adress_region_placeholder_kind')
        && flow_adress_region_placeholder_kind($postal, $city, $street, $row['identity_source'] ?? null) !== '') {
        return [
            'row' => $row,
            'split' => [
                'street' => $street,
                'postal' => $postal,
                'city' => $city,
                'status' => 'already',
                'moved' => false,
                'trimmed' => false,
                'postal_filled' => false,
                'letter' => false,
                'reason' => '',
            ],
        ];
    }
    $split = flow_kontakt_split_place($street, $postal, $city);
    if (!flow_kontakt_split_writes($split)) {
        return ['row' => $row, 'split' => $split];
    }
    $row['street'] = (string) $split['street'];
    if (function_exists('flow_kontakt_street_key')) {
        $row['street_key'] = flow_kontakt_street_key((string) $split['street']);
    }
    $row['postal_code'] = (string) $split['postal'];
    $row['city'] = (string) $split['city'];
    $marks = is_array($row['identity_source'] ?? null) ? $row['identity_source'] : [];
    $streetMark = function_exists('flow_kontakter_backfill_mark_value')
        ? flow_kontakter_backfill_mark_value('street', (string) $row['street'])
        : (string) $row['street'];
    if (is_array($marks['street'] ?? null)) {
        $marks['street']['value'] = $streetMark;
    } else {
        $marks['street'] = ['src' => 'split_city', 'value' => $streetMark];
    }
    $row['identity_source'] = $marks;
    if (function_exists('flow_now')) {
        $row['updated_at'] = flow_now();
    }

    return ['row' => $row, 'split' => $split];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_split_city_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401, 'action' => 'kontakter.split_city'];
    }
    $action = trim((string) ($input['action'] ?? 'kontakter.split_city'));
    $undo = $action === 'kontakter.split_city_undo' || flow_kontakter_split_city_flag($input['undo'] ?? null);
    if ($undo) {
        return flow_kontakter_split_city_undo($input);
    }

    return flow_kontakter_split_city($input);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_split_city(array $input): array
{
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $id = trim((string) ($input['id'] ?? ''));
    $all = flow_kontakter_split_city_flag($input['all'] ?? null);
    if ($id === '' && !$all) {
        return flow_kontakter_split_city_fail('Skriv id eller all=1.', 422, $dry);
    }
    if (!function_exists('flow_kontakter_load') || !function_exists('flow_kontakter_mutate')) {
        return flow_kontakter_split_city_fail('Kontakter saknas.', 409, $dry);
    }
    $contacts = flow_kontakter_load();
    if ($id !== '') {
        if (!isset($contacts[$id]) || !is_array($contacts[$id])) {
            return flow_kontakter_split_city_fail('Kontakten finns inte.', 404, $dry);
        }
        $contacts = [$id => $contacts[$id]];
    }
    $plan = flow_kontakter_split_city_plan($contacts);
    $batch = '';
    $written = 0;
    if ($dry || $plan['changes'] === []) {
        return flow_kontakter_split_city_report($dry, $plan, $written, $batch);
    }
    if ((string) ($input['confirm'] ?? '') !== 'CONFIRM') {
        return flow_kontakter_split_city_fail('dry=0 kräver confirm=CONFIRM', 422, false);
    }
    $undoPdo = function_exists('flow_contacts_sole_undo_pdo') ? flow_contacts_sole_undo_pdo() : null;
    if (!$undoPdo instanceof PDO || !function_exists('flow_contacts_sole_undo_json')) {
        return flow_kontakter_split_city_fail('Ångringshjälpen saknas.', 409, false);
    }
    $batch = function_exists('flow_contacts_sole_batch') ? flow_contacts_sole_batch() : bin2hex(random_bytes(8));
    $byId = [];
    foreach ($plan['changes'] as $change) {
        $byId[(string) $change['id']] = $change;
    }
    try {
        flow_kontakter_mutate(static function (array &$live) use ($byId, $batch, $undoPdo): bool {
            if (!$undoPdo->inTransaction()) {
                throw new RuntimeException('Ångringen ligger utanför transaktionen.');
            }
            $seq = 0;
            foreach ($byId as $cid => $change) {
                if (!isset($live[$cid]) || !is_array($live[$cid]) || !is_array($change)) {
                    continue;
                }
                $before = is_array($change['before'] ?? null) ? $change['before'] : [];
                $after = is_array($change['after'] ?? null) ? $change['after'] : [];
                if (!flow_kontakter_split_city_same($live[$cid], $before)) {
                    continue;
                }
                $seq++;
                $logged = flow_kontakter_split_city_undo_insert($undoPdo, $batch, $seq, (string) $cid, $before, $after);
                if (!$logged) {
                    throw new RuntimeException('Kunde inte spara ångringen.');
                }
                foreach (['street', 'street_key', 'postal_code', 'city'] as $field) {
                    $live[$cid][$field] = $after[$field] ?? '';
                }
                if (array_key_exists('identity_source', $after)) {
                    if ($after['identity_source'] === null) {
                        unset($live[$cid]['identity_source']);
                    } else {
                        $live[$cid]['identity_source'] = $after['identity_source'];
                    }
                }
                if (function_exists('flow_now')) {
                    $live[$cid]['updated_at'] = flow_now();
                }
            }
            if ($seq < 1) {
                throw new RuntimeException('Ingen kontakt att skriva.');
            }

            return true;
        });
    } catch (Throwable $e) {
        return flow_kontakter_split_city_fail(
            $e instanceof RuntimeException ? $e->getMessage() : 'Kontakten kunde inte skrivas.',
            409,
            false
        );
    }
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }
    $written = 0;
    foreach (flow_kontakter_split_city_undo_rows($batch) as $row) {
        if ((int) ($row['undone'] ?? 0) === 0) {
            $written++;
        }
    }

    return flow_kontakter_split_city_report(false, $plan, $written, $batch);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_split_city_undo(array $input): array
{
    $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
    $batch = trim((string) ($input['batch'] ?? ''));
    if ($batch === '' || preg_match('/^[a-f0-9]{16}$/', $batch) !== 1) {
        return flow_kontakter_split_city_fail('Skriv batch.', 422, $dry, 'kontakter.split_city_undo');
    }
    $stored = flow_kontakter_split_city_undo_rows($batch);
    if ($stored === []) {
        return flow_kontakter_split_city_fail('Ångra-loggen finns inte.', 404, $dry, 'kontakter.split_city_undo');
    }
    $plans = [];
    $skipped = [];
    foreach ($stored as $row) {
        $cid = trim((string) ($row['entity_id'] ?? ''));
        $before = json_decode((string) ($row['before_json'] ?? ''), true);
        $after = json_decode((string) ($row['after_json'] ?? ''), true);
        if ($cid === '' || !is_array($before) || !is_array($after)) {
            continue;
        }
        $live = function_exists('flow_kontakt_get') ? flow_kontakt_get($cid) : null;
        if (!is_array($live)) {
            $skipped[] = ['id' => $cid];
            continue;
        }
        if (!flow_kontakter_split_city_same($live, $after)) {
            $skipped[] = ['id' => $cid];
            continue;
        }
        $plans[] = ['id' => $cid, 'before' => $before];
    }
    if ($dry) {
        return [
            'ok' => true,
            'action' => 'kontakter.split_city_undo',
            'dry' => 1,
            'written' => 0,
            'batch' => $batch,
            'would' => count($plans),
            'skipped' => $skipped,
            'status' => 200,
        ];
    }
    if ((string) ($input['confirm'] ?? '') !== 'CONFIRM') {
        return flow_kontakter_split_city_fail('dry=0 kräver confirm=CONFIRM', 422, false, 'kontakter.split_city_undo');
    }
    if (!function_exists('flow_kontakter_mutate')) {
        return flow_kontakter_split_city_fail('Kontakter saknas.', 409, false, 'kontakter.split_city_undo');
    }
    $written = 0;
    if ($plans !== []) {
        flow_kontakter_mutate(static function (array &$live) use ($plans, &$written): bool {
            foreach ($plans as $plan) {
                $cid = (string) $plan['id'];
                $before = is_array($plan['before'] ?? null) ? $plan['before'] : [];
                if (!isset($live[$cid]) || !is_array($live[$cid])) {
                    continue;
                }
                foreach (['street', 'street_key', 'postal_code', 'city'] as $field) {
                    $live[$cid][$field] = $before[$field] ?? '';
                }
                if (array_key_exists('identity_source', $before)) {
                    if ($before['identity_source'] === null) {
                        unset($live[$cid]['identity_source']);
                    } else {
                        $live[$cid]['identity_source'] = $before['identity_source'];
                    }
                }
                $written++;
            }

            return true;
        });
        $pdo = flow_contacts_sole_undo_pdo();
        if ($pdo instanceof PDO && $written > 0) {
            $mark = $pdo->prepare('UPDATE contacts_sole_undo SET undone = 1 WHERE tenant_id = ? AND batch_id = ? AND kind = ? AND entity_id = ?');
            foreach ($plans as $plan) {
                $mark->execute([flow_tenant_param(), $batch, 'split_city', (string) $plan['id']]);
            }
        }
    }
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }

    return [
        'ok' => true,
        'action' => 'kontakter.split_city_undo',
        'dry' => 0,
        'written' => $written,
        'batch' => $batch,
        'would' => count($plans),
        'skipped' => $skipped,
        'status' => 200,
    ];
}

/**
 * @param array<string, array<string, mixed>> $contacts
 * @return array{moved:int,trimmed:int,postal_filled:int,already:int,uncertain:int,uncertain_rows:list<array{id:string,reason:string}>,changes:list<array<string,mixed>>}
 */
function flow_kontakter_split_city_plan(array $contacts): array
{
    $plan = [
        'moved' => 0,
        'trimmed' => 0,
        'postal_filled' => 0,
        'already' => 0,
        'uncertain' => 0,
        'uncertain_rows' => [],
        'changes' => [],
    ];
    foreach ($contacts as $key => $row) {
        if (!is_array($row)) {
            continue;
        }
        $cid = trim((string) ($row['id'] ?? ''));
        if ($cid === '' && is_string($key)) {
            $cid = trim($key);
        }
        if ($cid === '') {
            continue;
        }
        $row['id'] = $cid;
        $applied = flow_kontakt_split_apply_row($row);
        $split = is_array($applied['split'] ?? null) ? $applied['split'] : [];
        if (($split['status'] ?? '') === 'uncertain') {
            $plan['uncertain']++;
            if (count($plan['uncertain_rows']) < 100) {
                $plan['uncertain_rows'][] = [
                    'id' => $cid,
                    'reason' => (string) ($split['reason'] ?? ''),
                ];
            }
            continue;
        }
        if (!flow_kontakt_split_writes($split)) {
            $plan['already']++;
            continue;
        }
        if (!empty($split['moved'])) {
            $plan['moved']++;
        }
        if (!empty($split['trimmed'])) {
            $plan['trimmed']++;
        }
        if (!empty($split['postal_filled'])) {
            $plan['postal_filled']++;
        }
        $after = is_array($applied['row'] ?? null) ? $applied['row'] : $row;
        $plan['changes'][] = [
            'id' => $cid,
            'before' => flow_kontakter_split_city_snap($row),
            'after' => flow_kontakter_split_city_snap($after),
        ];
    }

    return $plan;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_kontakter_split_city_snap(array $row): array
{
    return [
        'street' => (string) ($row['street'] ?? ''),
        'street_key' => (string) ($row['street_key'] ?? ''),
        'postal_code' => (string) ($row['postal_code'] ?? ''),
        'city' => (string) ($row['city'] ?? ''),
        'identity_source' => $row['identity_source'] ?? null,
    ];
}

/**
 * @param array{moved:int,trimmed:int,postal_filled:int,already:int,uncertain:int,uncertain_rows:list<array{id:string,reason:string}>,changes:list<array<string,mixed>>} $plan
 * @return array<string, mixed>
 */
function flow_kontakter_split_city_report(bool $dry, array $plan, int $written, string $batch): array
{
    return [
        'ok' => true,
        'action' => 'kontakter.split_city',
        'dry' => $dry ? 1 : 0,
        'written' => $written,
        'batch' => $batch,
        'moved' => (int) $plan['moved'],
        'trimmed' => (int) $plan['trimmed'],
        'postal_filled' => (int) $plan['postal_filled'],
        'already' => (int) $plan['already'],
        'uncertain' => (int) $plan['uncertain'],
        'uncertain_rows' => $plan['uncertain_rows'],
        'status' => 200,
    ];
}

/**
 * @return array<string, mixed>
 */
function flow_kontakter_split_city_fail(string $error, int $status, bool $dry, string $action = 'kontakter.split_city'): array
{
    return [
        'ok' => false,
        'error' => $error,
        'status' => $status,
        'action' => $action,
        'dry' => $dry ? 1 : 0,
        'written' => 0,
    ];
}

function flow_kontakter_split_city_flag(mixed $value): bool
{
    return $value === true || $value === 1 || $value === '1' || $value === 'true';
}

/** @param array<string, mixed> $live @param array<string, mixed> $snap */
function flow_kontakter_split_city_same(array $live, array $snap): bool
{
    foreach (['street', 'street_key', 'postal_code', 'city'] as $field) {
        if ((string) ($live[$field] ?? '') !== (string) ($snap[$field] ?? '')) {
            return false;
        }
    }
    $liveMark = array_key_exists('identity_source', $live) ? $live['identity_source'] : null;
    $snapMark = array_key_exists('identity_source', $snap) ? $snap['identity_source'] : null;

    return json_encode($liveMark) === json_encode($snapMark);
}

/** @param array<string, mixed> $before @param array<string, mixed> $after */
function flow_kontakter_split_city_undo_insert(PDO $pdo, string $batch, int $seq, string $id, array $before, array $after): bool
{
    if ($batch === '' || !$pdo->inTransaction()) {
        return false;
    }
    $beforeJson = flow_contacts_sole_undo_json($before);
    $afterJson = flow_contacts_sole_undo_json($after);
    $at = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO contacts_sole_undo (tenant_id, batch_id, seq, kind, entity, entity_id, before_json, after_json, created_at, undone) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, 0)')
        ->execute([$batch, $seq, 'split_city', 'contact', $id, $beforeJson, $afterJson, $at]);

    return true;
}

/** @return list<array<string, mixed>> */
function flow_kontakter_split_city_undo_rows(string $batch): array
{
    if ($batch === '' || !function_exists('flow_contacts_sole_undo_pdo')) {
        return [];
    }
    $pdo = flow_contacts_sole_undo_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    try {
        $stmt = $pdo->prepare('SELECT id, batch_id, seq, kind, entity, entity_id, before_json, after_json, created_at, undone FROM contacts_sole_undo WHERE tenant_id = ? AND batch_id = ? AND kind = ? AND undone = 0 ORDER BY seq ASC, id ASC');
        $stmt->execute([flow_tenant_param(), $batch, 'split_city']);
        $rows = $stmt->fetchAll();
    } catch (Throwable) {
        return [];
    }

    return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
}
