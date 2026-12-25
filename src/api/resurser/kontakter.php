<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/v1/contacts (Fas 1B). Läser ur kontaktregistret (tabellen contacts, alltid filtrerad på nyckelns kund) och skriver
 * bara via flow_kontakt_save_input (samma väg som kontaktformuläret). Inga utskick. Personnummer, ägarlista, interna flaggor
 * och fritext («ovrigt») exponeras aldrig; svaret är en vit lista av fält.
 */

/**
 * Kärnfilerna kontakt-API:t behöver. Webben laddar bara flow_bootstrap_core_files() på /api/v1 och /api/mcp (ingen kaka), så
 * kontaktmodulerna måste laddas här, efter autentisering och tenantbindning.
 */
function flow_api_contact_boot(): void
{
    flow_api_load_core([
        'datastore.php', 'flags.php', 'filters.php', 'contacts_sole.php', 'snapshots.php',
        'kontakter.php', 'kontakter_name_address.php', 'kontakt_store.php', 'kontakter_email_key.php',
        'kontakter_set_place.php', 'contacts_set_phone.php', 'contacts_field_source.php',
    ]);
}

/** Publik form av en kontaktrad. @param array<string, mixed> $row @return array<string, mixed> */
function flow_api_contact_view(array $row): array
{
    flow_api_contact_boot();
    $name = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($row) : '';

    return [
        'id' => (string) ($row['id'] ?? ''),
        'name' => $name,
        'kind' => (string) ($row['kind'] ?? 'person') === 'company' ? 'company' : 'person',
        'email' => flow_kontakt_row_email($row),
        'phone' => flow_kontakt_row_phone($row),
        'address' => [
            'street' => (string) ($row['street'] ?? ''),
            'postal_code' => (string) ($row['postal_code'] ?? ''),
            'city' => (string) ($row['city'] ?? ''),
        ],
        'created_at' => (string) ($row['created_at'] ?? '') ?: null,
        'updated_at' => (string) ($row['updated_at'] ?? '') ?: null,
    ];
}

function flow_api_contact_repo(): ContactRepository
{
    flow_api_contact_boot();
    $pdo = flow_contact_store_pdo();
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Kontaktregistret saknas.');
    }

    return ContactRepository::on($pdo);
}

/** Hämtar en kontakt i nyckelns kund. Annan kund (eller okänd, eller annat kontor) ger 404. */
function flow_api_contact_load(string $id): array
{
    flow_api_contact_boot();
    $row = $id === '' ? null : flow_kontakt_get($id); // store->get filtrerar på tenant_id
    if (!is_array($row)) {
        throw flow_api_not_found('Kontakten');
    }

    return $row;
}

/**
 * Validerar och normaliserar kroppen (POST/PATCH). Okända fält ger 400.
 *
 * @param array<string, mixed> $body
 * @return array<string, string> bara de fält som skickades: name, email, phone, street, postal_code, city
 */
function flow_api_contact_input(array $body, bool $create): array
{
    flow_api_contact_boot();
    $addr = $body['address'] ?? null;
    if ($addr !== null && (!is_array($addr) || ($addr !== [] && array_is_list($addr)))) {
        throw flow_api_invalid([['field' => 'address', 'message' => 'Måste vara ett objekt med street, postal_code, city.']]);
    }
    $err = array_merge(
        flow_api_unknown_fields($body, ['name', 'email', 'phone', 'address']),
        flow_api_unknown_fields(is_array($addr) ? $addr : [], ['street', 'postal_code', 'city'], 'address.')
    );
    $in = [];
    foreach (['name' => 200, 'email' => 254, 'phone' => 40] as $f => $max) {
        $v = flow_api_body_str($body, $f, $max, $err);
        if ($v !== null) {
            $in[$f] = $v;
        }
    }
    foreach (['street' => 200, 'postal_code' => 10, 'city' => 100] as $f => $max) {
        $sub = flow_api_body_str(is_array($addr) ? $addr : [], $f, $max, $err);
        if ($sub !== null) {
            $in[$f] = $sub;
        }
    }
    foreach ($err as &$e) {
        if (in_array($e['field'], ['street', 'postal_code', 'city'], true)) {
            $e['field'] = 'address.' . $e['field'];
        }
    }
    unset($e);
    if (isset($in['email']) && $in['email'] !== '' && filter_var($in['email'], FILTER_VALIDATE_EMAIL) === false) {
        $err[] = ['field' => 'email', 'message' => 'Ogiltig e-postadress.'];
    }
    if (isset($in['postal_code']) && $in['postal_code'] !== '' && flow_kontakt_postal($in['postal_code']) === '') {
        $err[] = ['field' => 'address.postal_code', 'message' => 'Postnumret ska vara fem siffror.'];
    }
    if ($create && ($in['email'] ?? '') === '' && ($in['street'] ?? '') === '') {
        $err[] = ['field' => 'email', 'message' => 'Ange e-post, eller adress med street.'];
    }
    if (!$create && $in === []) {
        $err[] = ['field' => 'body', 'message' => 'Inga fält att ändra.'];
    }
    if ($err !== []) {
        throw flow_api_invalid($err);
    }

    return $in;
}

/**
 * Annan kontakt (i kunden) med samma e-post eller telefon än $selfId. Samma nycklar som kontaktlogikens återanvändning
 * (owner_email, owner_phone). Returnerar id eller null.
 */
function flow_api_contact_duplicate(array $in, string $selfId = ''): ?array
{
    flow_api_contact_boot();
    $store = flow_kontakter_pdo_store();
    if (!$store instanceof FlowPdoContactStore) {
        return null;
    }
    $hits = [];
    if (($in['email'] ?? '') !== '') {
        $hits['email'] = $store->findByEmail($in['email']);
    }
    if (($in['phone'] ?? '') !== '') {
        $hits['phone'] = $store->findByPhone($in['phone']);
    }
    foreach ($hits as $field => $rows) {
        foreach ($rows as $r) {
            $rid = (string) ($r['id'] ?? '');
            if ($rid !== '' && $rid !== $selfId) {
                return ['field' => $field, 'id' => $rid];
            }
        }
    }

    return null;
}

/** Sparar via kontaktformulärets väg och översätter valideringsfel till 400. @param array<string, mixed> $input */
function flow_api_contact_save(array $input): array
{
    flow_api_contact_boot();
    try {
        return flow_kontakt_save_input($input);
    } catch (InvalidArgumentException $e) {
        if ($e->getMessage() === 'Inte behörig.') {
            throw new FlowApiException(403, 'forbidden', 'Inte behörig.');
        }
        $f = str_contains($e->getMessage(), 'Postnummer') ? 'address.postal_code' : (str_contains($e->getMessage(), 'E-post') ? 'email' : 'body');
        throw flow_api_invalid([['field' => $f, 'message' => $e->getMessage()]]);
    }
}

const FLOW_API_CONTACTS_SCAN_MAX = 5000; // högst så många rader skannas per anrop när bolagsfilter prövas i PHP

flow_api_register('GET', '/contacts', static function (array $ctx, array $params, array $req): array {
    flow_api_contact_boot();
    $q = (array) ($req['query'] ?? []);
    $page = flow_api_page_params($q);
    $search = flow_api_query_str($q, 'q', 100);
    $since = flow_api_query_str($q, 'updated_since', 40);
    $where = '1=1';
    $args = [];
    if ($search !== '') {
        $sc = ContactRepository::searchClause($search);
        $where .= $sc['sql'];
        $args = array_merge($args, $sc['args']);
    }
    if ($since !== '') {
        $dt = flow_api_parse_datetime($since);
        if ($dt === null) {
            throw flow_api_invalid([['field' => 'updated_since', 'message' => 'Datum eller tidpunkt (YYYY-MM-DD eller YYYY-MM-DD HH:MM:SS).']]);
        }
        $where .= ' AND updated_at >= ?';
        $args[] = $dt;
    }
    $repo = flow_api_contact_repo();
    $order = 'ORDER BY updated_at DESC, id ASC';
    // Bolagsbehörighet prövas i PHP (ingen kolumn): då skannas i omgångar tills sidan är full,
    // och total räknas av det som faktiskt är tillåtet (null om skanningstaket nås före slutet).
    $filtering = function_exists('flow_record_company_allowed')
        && (!function_exists('flow_actor_companies') || flow_actor_companies() !== null);
    $out = [];
    if (!$filtering) {
        $total = $repo->countWhere('contacts', $where, $args);
        $dbRows = $repo->select('contacts', ['id', 'row_json'], $where, $args, $order . flow_sql_limit_clause($page['limit'] + 1, $page['offset']));
        $hasMore = count($dbRows) > $page['limit'];
        foreach (array_slice($dbRows, 0, $page['limit']) as $dbRow) {
            $row = json_decode((string) ($dbRow['row_json'] ?? ''), true);
            if (!is_array($row)) {
                continue;
            }
            $row['id'] = (string) $dbRow['id'];
            $out[] = flow_api_contact_view($row);
        }

        return flow_api_list_response($out, $page, $total, $hasMore);
    }
    $allowed = 0;
    $skip = $page['offset'];
    $scanned = 0;
    $hasMore = false;
    $complete = false;
    $batch = 200;
    for ($dbOffset = 0; $scanned < FLOW_API_CONTACTS_SCAN_MAX; $dbOffset += $batch) {
        $dbRows = $repo->select('contacts', ['id', 'row_json'], $where, $args, $order . flow_sql_limit_clause($batch, $dbOffset));
        foreach ($dbRows as $dbRow) {
            $scanned++;
            $row = json_decode((string) ($dbRow['row_json'] ?? ''), true);
            if (!is_array($row)) {
                continue;
            }
            $row['id'] = (string) $dbRow['id'];
            if (!flow_record_company_allowed($row['company'] ?? null)) {
                continue; // kontor som kontot inte får se
            }
            $allowed++;
            if ($skip > 0) {
                $skip--;
                continue;
            }
            if (count($out) >= $page['limit']) {
                $hasMore = true;
                continue;
            }
            $out[] = flow_api_contact_view($row);
        }
        if (count($dbRows) < $batch) {
            $complete = true;
            break;
        }
    }
    $total = $complete ? $allowed : null;

    return flow_api_list_response($out, $page, $total, $hasMore);
}, ['scope' => 'read']);

flow_api_register('GET', '/contacts/{id}', static function (array $ctx, array $params): array {
    return flow_api_ok(flow_api_contact_view(flow_api_contact_load(flow_api_id_param($params))));
}, ['scope' => 'read']);

flow_api_register('POST', '/contacts', static function (array $ctx, array $params, array $req): array {
    $in = flow_api_contact_input(flow_api_body($req), true);
    $dup = flow_api_contact_duplicate($in);
    if ($dup !== null) {
        $res = flow_api_error(409, 'duplicate_contact', 'En kontakt med samma ' . ($dup['field'] === 'email' ? 'e-post' : 'telefon') . ' finns redan.', [['field' => $dup['field'], 'message' => 'Dubblett av kontakt ' . $dup['id'] . '.']]);
        $res['body']['error']['existing_id'] = $dup['id'];

        return $res;
    }
    $saved = flow_api_contact_save([
        'street' => $in['street'] ?? '',
        'postal_code' => $in['postal_code'] ?? '',
        'city' => $in['city'] ?? '',
        'email' => $in['email'] ?? '',
        'phone' => $in['phone'] ?? '',
        'owner_name_1' => $in['name'] ?? '',
        'contact_person' => '1',
    ]);
    $res = flow_api_created(flow_api_contact_view($saved));
    $res['target'] = ['type' => 'contact', 'id' => (string) ($saved['id'] ?? '')];

    return $res;
});

flow_api_register('PATCH', '/contacts/{id}', static function (array $ctx, array $params, array $req): array {
    $id = flow_api_id_param($params);
    $row = flow_api_contact_load($id);
    $in = flow_api_contact_input(flow_api_body($req), false);
    $dup = flow_api_contact_duplicate(array_intersect_key($in, ['email' => 1, 'phone' => 1]), $id);
    if ($dup !== null) {
        $res = flow_api_error(409, 'duplicate_contact', 'En annan kontakt med samma ' . ($dup['field'] === 'email' ? 'e-post' : 'telefon') . ' finns redan.', [['field' => $dup['field'], 'message' => 'Dubblett av kontakt ' . $dup['id'] . '.']]);
        $res['body']['error']['existing_id'] = $dup['id'];
        $res['target'] = ['type' => 'contact', 'id' => $id];

        return $res;
    }
    // Hela raden skrivs om av formulärvägen: börja från befintliga värden. Autospar bevarar personnummer och övriga ägare.
    $owners = array_values(is_array($row['owners'] ?? null) ? $row['owners'] : []);
    $slot = 1;
    foreach (array_slice($owners, 0, 2) as $i => $o) {
        if (is_array($o) && !empty($o['contact'])) {
            $slot = $i + 1;
        }
    }
    $input = [
        'id' => $id,
        'kt_autosave' => true,
        'contact_person' => (string) $slot,
        'street' => (string) ($in['street'] ?? $row['street'] ?? ''),
        'postal_code' => (string) ($in['postal_code'] ?? $row['postal_code'] ?? ''),
        'city' => (string) ($in['city'] ?? $row['city'] ?? ''),
        'email' => (string) ($in['email'] ?? flow_kontakt_row_email($row)),
        'phone' => (string) ($in['phone'] ?? flow_kontakt_row_phone($row)),
    ];
    foreach (['1', '2'] as $s) {
        $o = $owners[(int) $s - 1] ?? null;
        $input['owner_name_' . $s] = is_array($o) ? (string) ($o['name'] ?? '') : '';
    }
    if (isset($in['name']) && $in['name'] !== '') {
        $input['owner_name_' . $slot] = $in['name'];
    }
    $saved = flow_api_contact_save($input);
    $res = flow_api_ok(flow_api_contact_view($saved));
    $res['target'] = ['type' => 'contact', 'id' => $id];

    return $res;
});
