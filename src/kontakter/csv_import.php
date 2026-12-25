<?php

declare(strict_types=1);

/**
 * Kontakter, CSV-import: mellanläge i sessionen (bundet till tenant och användare), mappning mot vit lista,
 * dubbletter FÖRE flow_kontakt_save_input (den slår annars tyst ihop), hoppa över/uppdatera, per rad try/catch.
 * Tenant kommer aldrig ur POST eller filen. Inga utskick och inga mejl.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/csv_fil.php';

const FLOW_KONTAKTER_CSV_SESSION = 'flow_kontakter_csv';
const FLOW_KONTAKTER_CSV_TTL = 1800;
const FLOW_KONTAKTER_CSV_SESSION_BYTES = 1500000;
const FLOW_KONTAKTER_CSV_BUDGET_SECONDS = 20.0; // shortcut: ingen bakgrundskörning, byggs om fler än 5 000 rader behövs

/** Vit lista: målnyckel => [etikett, fält i flow_kontakt_save_input]. Företag saknas (inget fält i kontakten). */
function flow_kontakter_csv_targets(): array
{
    return [
        'namn' => ['Namn', 'owner_name_1'],
        'epost' => ['E-post', 'email'],
        'telefon' => ['Telefon', 'phone'],
        'gata' => ['Gatuadress', 'street'],
        'postnr' => ['Postnummer', 'postal_code'],
        'ort' => ['Ort', 'city'],
        'kommentar' => ['Kommentar', 'ovrigt'],
    ];
}

function flow_kontakter_csv_user(): string
{
    $u = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
    if ($u === null || $u === '') {
        $u = function_exists('flow_auth_user_fingerprint') ? flow_auth_user_fingerprint() : null;
    }

    return (string) $u;
}

/** Förval per kolumn ur rubriken. Okänd rubrik ger '' (hoppa över). Varje mål används högst en gång. */
function flow_kontakter_csv_guess_mapping(array $header): array
{
    $syn = [
        'namn' => ['namn', 'name', 'fullname', 'kontakt', 'kontaktperson'],
        'epost' => ['epost', 'e-post', 'email', 'e-mail', 'mail', 'epostadress'],
        'telefon' => ['telefon', 'tel', 'mobil', 'phone', 'telefonnummer', 'mobilnummer'],
        'gata' => ['adress', 'gata', 'gatuadress', 'street', 'address'],
        'postnr' => ['postnr', 'postnummer', 'postkod', 'zip', 'postalcode'],
        'ort' => ['ort', 'stad', 'postort', 'city'],
        'kommentar' => ['kommentar', 'ovrigt', 'övrigt', 'anteckning', 'notes', 'note'],
    ];
    $map = [];
    $used = [];
    foreach (array_values($header) as $i => $h) {
        $key = str_replace([' ', '_'], '', flow_kontakt_fold_text((string) $h));
        $map[$i] = '';
        foreach ($syn as $target => $words) {
            if (isset($used[$target])) {
                continue;
            }
            foreach ($words as $w) {
                if ($key === str_replace([' ', '_'], '', flow_kontakt_fold_text($w))) {
                    $map[$i] = $target;
                    $used[$target] = true;
                    continue 3;
                }
            }
        }
    }

    return $map;
}

/**
 * Mappning ur POST (map[<kolumn>] = målnyckel). Bara nycklar ur vita listan godtas.
 *
 * @return array{map:array<int,string>,error:string}
 */
function flow_kontakter_csv_mapping_from_post(array $post, int $cols): array
{
    $raw = is_array($post['map'] ?? null) ? $post['map'] : [];
    $targets = flow_kontakter_csv_targets();
    $map = [];
    $used = [];
    $error = '';
    for ($i = 0; $i < $cols; $i++) {
        $v = $raw[$i] ?? '';
        $v = is_string($v) ? $v : '';
        if ($v !== '' && !isset($targets[$v])) {
            $v = '';
        }
        if ($v !== '' && isset($used[$v])) {
            $error = '«' . $targets[$v][0] . '» är vald för mer än en kolumn.';
        }
        if ($v !== '') {
            $used[$v] = true;
        }
        $map[$i] = $v;
    }
    if ($error === '' && !isset($used['epost']) && !isset($used['gata'])) {
        $error = 'Välj en kolumn för e-post eller gatuadress.';
    }

    return ['map' => $map, 'error' => $error];
}

/** @return array<string,mixed>|null Mellanläget om det är giltigt för denna tenant och användare. */
function flow_kontakter_csv_session(): ?array
{
    $s = $_SESSION[FLOW_KONTAKTER_CSV_SESSION] ?? null;
    if (!is_array($s)
        || ($s['tenant'] ?? null) !== flow_tenant_param()
        || ($s['user'] ?? null) !== flow_kontakter_csv_user()
        || time() - (int) ($s['at'] ?? 0) > FLOW_KONTAKTER_CSV_TTL
        || !is_array($s['rows'] ?? null)) {
        return null;
    }

    return $s;
}

function flow_kontakter_csv_session_put(?array $state): void
{
    flow_session_write_once(static function () use ($state): void {
        if ($state === null) {
            unset($_SESSION[FLOW_KONTAKTER_CSV_SESSION]);
        } else {
            $_SESSION[FLOW_KONTAKTER_CSV_SESSION] = $state;
        }
    });
}

/** «Byt fil». */
function flow_kontakter_csv_clear(): void
{
    flow_kontakter_csv_session_put(null);
}

/** Fält ur en CSV-rad via mappningen. @return array<string,string> save-fält => värde */
function flow_kontakter_csv_values(array $cells, array $map): array
{
    $targets = flow_kontakter_csv_targets();
    $out = [];
    foreach ($map as $i => $target) {
        if ($target !== '' && isset($targets[$target])) {
            $out[$targets[$target][1]] = trim((string) ($cells[$i] ?? ''));
        }
    }

    return $out;
}

/**
 * Validerar en rad som en ny kontakt. @return string felmeddelande eller ''.
 *
 * @param array<string,string> $v
 */
function flow_kontakter_csv_validate(array $v): string
{
    $street = trim($v['street'] ?? '');
    if ($street !== '' && flow_kontakt_address_placeholder($street)) {
        $street = '';
    }
    $emailRaw = trim($v['email'] ?? '');
    $email = flow_kontakt_email($emailRaw);
    if ($emailRaw !== '' && $email === '') {
        return 'Ogiltig e-postadress.';
    }
    if ($street === '' && $email === '') {
        return 'Skriv e-post eller gata.';
    }
    $postalRaw = trim($v['postal_code'] ?? '');
    if ($postalRaw !== '' && flow_kontakt_postal($postalRaw) === '') {
        return 'Postnumret ska vara fem siffror.';
    }
    if ($email !== '' && flow_kontakt_address_blocked($email)) {
        return 'E-postadressen tillhör inte en kund.';
    }

    return '';
}

/** Index e-post/telefon => id över kontaktens kontaktperson, samma värden som återanvändningsregeln jämför. */
function flow_kontakter_csv_index_add(array &$idx, string $id, array $row): void
{
    $e = flow_kontakt_row_email($row);
    if ($e !== '') {
        $idx['e'][$e][$id] = true;
    }
    $p = flow_kontakt_row_phone($row);
    if ($p !== '') {
        $idx['p'][$p][$id] = true;
    }
}

/**
 * Det som ska fyllas på en befintlig kontakt: bara fält som är tomma där och har värde i raden.
 * @param array<string,string> $vals @return array<string,mixed>|null save-indata, eller null om inget kan fyllas
 */
function flow_kontakter_csv_fill_input(array $row, array $vals): ?array
{
    $o = flow_contacts_domain_owners($row);
    $cur = [
        'owner_name_1' => trim((string) ($o['owner1']['name'] ?? '')),
        'email' => flow_kontakt_row_email($row),
        'phone' => flow_kontakt_row_phone($row),
        'street' => trim((string) ($row['street'] ?? '')),
        'postal_code' => trim((string) ($row['postal_code'] ?? '')),
        'city' => trim((string) ($row['city'] ?? '')),
        'ovrigt' => flow_kontakt_ovrigt($row),
    ];
    $fill = false;
    foreach ($vals as $k => $v) {
        if ($v !== '' && array_key_exists($k, $cur) && $cur[$k] === '') {
            if ($k === 'email' && flow_kontakt_email($v) === '') {
                continue;
            }
            $cur[$k] = $v;
            $fill = true;
        }
    }
    if (!$fill) {
        return null;
    }

    // Autospar behåller personnummer och extra ägare. Alla fält som bygger om raden skickas med så inget tappas.
    return $cur + [
        'id' => (string) ($row['id'] ?? ''),
        'kt_autosave' => '1',
        'contact_person' => $o['slot'],
        'owner_name_2' => trim((string) ($o['owner2']['name'] ?? '')),
        'fastighetsbeteckning' => trim((string) ($row['fastighetsbeteckning'] ?? '')),
        'company' => $row['company'] ?? null,
    ];
}

/**
 * Planerar varje rad: new | update | skip | error. Läser kontakterna en gång.
 *
 * @return list<array{row:int,action:string,msg:string,match:string,vals:array<string,string>}>
 */
function flow_kontakter_csv_plan(array $state, array $map, string $mode): array
{
    $contacts = flow_kontakter_load();
    $idx = ['e' => [], 'p' => []];
    foreach ($contacts as $id => $row) {
        if (is_array($row)) {
            flow_kontakter_csv_index_add($idx, (string) $id, $row);
        }
    }
    $done = is_array($state['done'] ?? null) ? $state['done'] : [];
    $plan = [];
    foreach ($state['rows'] as $no => $cells) {
        if (isset($done[$no])) {
            continue;
        }
        $vals = flow_kontakter_csv_values((array) $cells, $map);
        $item = ['row' => (int) $no, 'action' => 'new', 'msg' => '', 'match' => '', 'vals' => $vals];
        $err = flow_kontakter_csv_validate($vals);
        if ($err !== '') {
            $item['action'] = 'error';
            $item['msg'] = $err;
            $plan[] = $item;
            continue;
        }
        $email = flow_kontakt_email($vals['email'] ?? '');
        $phone = flow_kontakt_phone($vals['phone'] ?? '');
        $name = $vals['owner_name_1'] ?? '';
        $street = flow_kontakt_address_placeholder($vals['street'] ?? '') ? '' : flow_norm_street_letter(trim($vals['street'] ?? ''));
        $cand = [
            'id' => '',
            'street' => $street,
            'street_key' => $street === '' ? '' : flow_kontakt_street_key($street),
            'postal_code' => flow_kontakt_postal($vals['postal_code'] ?? ''),
            'city' => flow_kontakt_city_name(trim($vals['city'] ?? '')),
            'owners' => [['name' => $name, 'email' => $email, 'phone' => $phone, 'contact' => true]],
        ];
        // Delmängd som delar e-post eller telefon, sedan exakt samma matchning som flow_kontakt_save_input använder.
        $ids = [];
        foreach (array_keys($idx['e'][$email] ?? []) as $id) {
            $ids[(string) $id] = true;
        }
        foreach (array_keys($idx['p'][$phone] ?? []) as $id) {
            $ids[(string) $id] = true;
        }
        $subset = [];
        foreach (array_keys($ids) as $id) {
            if (isset($contacts[$id]) && is_array($contacts[$id])) {
                $subset[$id] = $contacts[$id];
            }
        }
        $first = $subset === [] ? null : flow_kontakt_save_reuse_match($subset, $cand);
        if ($first === null) {
            $contacts['csv#' . $no] = array_merge($cand, ['id' => 'csv#' . $no]);
            flow_kontakter_csv_index_add($idx, 'csv#' . $no, $contacts['csv#' . $no]);
            $plan[] = $item;
            continue;
        }
        unset($subset[$first['id']]);
        $second = $subset === [] ? null : flow_kontakt_save_reuse_match($subset, $cand);
        $item['action'] = 'skip';
        $item['match'] = (string) $first['id'];
        if ($second !== null) {
            $item['msg'] = 'Matchar flera kontakter.';
        } elseif (str_starts_with($first['id'], 'csv#')) {
            $item['msg'] = 'Dublett i filen.';
        } elseif ($mode === 'update' && flow_kontakter_csv_fill_input((array) $contacts[$first['id']], $vals) !== null) {
            $item['action'] = 'update';
        } else {
            $item['msg'] = 'Finns redan.';
        }
        $plan[] = $item;
    }

    return $plan;
}

/**
 * Sammanfattning för vyn. @return array<string,mixed>
 */
function flow_kontakter_csv_summary(array $state, array $map, string $mode, string $mapError): array
{
    $new = $update = $skip = 0;
    $errors = [];
    if ($mapError === '') {
        foreach (flow_kontakter_csv_plan($state, $map, $mode) as $it) {
            if ($it['action'] === 'new') {
                $new++;
            } elseif ($it['action'] === 'update') {
                $update++;
            } elseif ($it['action'] === 'skip') {
                $skip++;
            } else {
                $errors[] = ['row' => $it['row'], 'msg' => $it['msg']];
            }
        }
    }
    $header = array_values((array) $state['header']);
    $first = (array) (reset($state['rows']) ?: []);

    return [
        'ok' => true,
        'error' => '',
        'file' => [
            'name' => (string) ($state['name'] ?? ''),
            'rows' => count($state['rows']),
            'cols' => count($header),
            'delim_label' => (string) ($state['delim_label'] ?? ''),
            'enc' => (string) ($state['enc'] ?? ''),
        ],
        'header' => $header,
        'example' => array_values($first),
        'targets' => array_map(static fn (array $t): string => $t[0], flow_kontakter_csv_targets()),
        'mapping' => $map,
        'mapping_error' => $mapError,
        'mode' => $mode,
        'new' => $new,
        'update' => $update,
        'skip' => $skip,
        'errors' => $errors,
        'nonce' => (string) ($state['nonce'] ?? ''),
    ];
}

/**
 * Steg 1 → 2: tar emot uppladdningen ($_FILES['csv']), parsar och lägger mellanläget i sessionen.
 *
 * @param array<string,mixed> $file
 * @return array<string,mixed> samma form som flow_kontakter_csv_summary, eller ['ok'=>false,'error'=>…]
 */
function flow_kontakter_csv_upload(array $file, bool $requireUploaded = true): array
{
    require_once dirname(__DIR__) . '/contacts/ContactsApi.php';
    flow_contacts_api_authorize();
    $parsed = flow_kontakter_csv_parse($file, $requireUploaded);
    if (!$parsed['ok']) {
        return ['ok' => false, 'error' => $parsed['error']];
    }
    $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? 'kontakter.csv'))), 0, 120, 'UTF-8');
    $state = [
        'tenant' => flow_tenant_param(),
        'user' => flow_kontakter_csv_user(),
        'at' => time(),
        'name' => preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '',
        'header' => $parsed['header'],
        'rows' => $parsed['rows'],
        'delim_label' => $parsed['delim_label'],
        'enc' => $parsed['enc'],
        'nonce' => bin2hex(random_bytes(16)),
        'done' => [],
        'totals' => ['new' => 0, 'update' => 0, 'skip' => 0, 'error' => 0],
    ];
    if (strlen(serialize($state)) > FLOW_KONTAKTER_CSV_SESSION_BYTES) {
        return ['ok' => false, 'error' => 'Filen är för stor att förhandsgranska. Dela upp den.'];
    }
    $map = flow_kontakter_csv_guess_mapping($parsed['header']);
    flow_kontakter_csv_session_put($state);

    return flow_kontakter_csv_summary($state, $map, 'skip', flow_kontakter_csv_mapping_from_post(['map' => $map], count($map))['error']);
}

/**
 * Ny förhandsvisning efter ändrad mappning eller läge ($post['map'], $post['mode'] = skip|update).
 *
 * @return array<string,mixed>
 */
function flow_kontakter_csv_preview(array $post): array
{
    require_once dirname(__DIR__) . '/contacts/ContactsApi.php';
    flow_contacts_api_authorize();
    $state = flow_kontakter_csv_session();
    if ($state === null) {
        return ['ok' => false, 'error' => 'Filen har gått ut, ladda upp igen.'];
    }
    $m = flow_kontakter_csv_mapping_from_post($post, count((array) $state['header']));
    $mode = (string) ($post['mode'] ?? 'skip') === 'update' ? 'update' : 'skip';

    return flow_kontakter_csv_summary($state, $m['map'], $mode, $m['error']);
}

/**
 * Steg 3: skriver. Per rad try/catch, dubbelklicksskydd med nonce, stannar vid tidsbudgeten.
 *
 * @return array{ok:bool,error:string,new:int,update:int,skip:int,errors:list<array{row:int,msg:string}>,remaining:int,done:bool}
 */
function flow_kontakter_csv_import(array $post): array
{
    $res = ['ok' => false, 'error' => '', 'new' => 0, 'update' => 0, 'skip' => 0, 'errors' => [], 'remaining' => 0, 'done' => false];
    require_once dirname(__DIR__) . '/contacts/ContactsApi.php';
    flow_contacts_api_authorize();
    $state = flow_kontakter_csv_session();
    if ($state === null) {
        $res['error'] = 'Filen har gått ut, ladda upp igen.';

        return $res;
    }
    $nonce = (string) ($state['nonce'] ?? '');
    if ($nonce === '' || !hash_equals($nonce, (string) ($post['nonce'] ?? ''))) {
        $res['error'] = 'Importen är redan gjord.';

        return $res;
    }
    $m = flow_kontakter_csv_mapping_from_post($post, count((array) $state['header']));
    if ($m['error'] !== '') {
        $res['error'] = $m['error'];

        return $res;
    }
    $state['nonce'] = ''; // förbrukad innan något skrivs
    flow_kontakter_csv_session_put($state);
    $mode = (string) ($post['mode'] ?? 'skip') === 'update' ? 'update' : 'skip';
    $office = flow_contacts_domain_office()['office'];
    $start = microtime(true);
    $plan = flow_kontakter_csv_plan($state, $m['map'], $mode);
    $handled = [];
    foreach ($plan as $it) {
        if (microtime(true) - $start > FLOW_KONTAKTER_CSV_BUDGET_SECONDS) {
            break;
        }
        $handled[$it['row']] = true;
        if ($it['action'] === 'skip') {
            $res['skip']++;
            continue;
        }
        if ($it['action'] === 'error') {
            $res['errors'][] = ['row' => $it['row'], 'msg' => $it['msg']];
            continue;
        }
        try {
            if ($it['action'] === 'update') {
                $existing = flow_kontakt_fetch($it['match']);
                $input = is_array($existing) ? flow_kontakter_csv_fill_input($existing, $it['vals']) : null;
                if ($input === null) {
                    $res['skip']++;
                    continue;
                }
                flow_contacts_api_save($input);
                $res['update']++;
            } else {
                $input = $it['vals'];
                if ($office !== null) {
                    $input['company'] = $office;
                }
                flow_contacts_api_save($input);
                $res['new']++;
            }
        } catch (Throwable $e) {
            $res['errors'][] = ['row' => $it['row'], 'msg' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Kunde inte sparas.'];
        }
    }
    $res['ok'] = true;
    $res['remaining'] = count($plan) - count($handled);
    $res['done'] = $res['remaining'] === 0;
    if ($res['done']) {
        flow_kontakter_csv_clear();
    } else {
        $state['done'] = (array) ($state['done'] ?? []) + $handled;
        $state['nonce'] = bin2hex(random_bytes(16));
        $state['map'] = $m['map']; // «Kör igen» ritar dialogen med användarens val
        $state['mode'] = $mode;
        flow_kontakter_csv_session_put($state);
    }

    return $res;
}

/** Svensk sammanfattning för flash. @param array<string,mixed> $r */
function flow_kontakter_csv_flash(array $r): string
{
    if (empty($r['ok'])) {
        return (string) ($r['error'] ?? 'Importen misslyckades.');
    }
    $text = (int) $r['new'] . ' importerade, ' . (int) $r['update'] . ' uppdaterade, ' . (int) $r['skip'] . ' hoppades över, ' . count((array) $r['errors']) . ' fel';
    if (empty($r['done'])) {
        $text .= '. ' . (int) $r['remaining'] . ' kvar, kör igen.';
    }

    return $text;
}
