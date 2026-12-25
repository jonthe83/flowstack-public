<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__, 2) . '/src/fullmakt/Ports.php';

function fullmakt_party_keys(): array
{
    return [
        'namn',
        'personnummer',
        'telefon',
        'epost',
        'adress',
        'postnummer',
        'ort',
        'anlaggningsadress',
        'foretagsnamn',
    ];
}

function fullmakt_snapshot_party(array $source): array
{
    $party = [];
    foreach (fullmakt_party_keys() as $key) {
        $party[$key] = trim((string) ($source[$key] ?? ''));
    }
    return $party;
}

function fullmakt_party_usable(array $party): bool
{
    return trim((string) ($party['namn'] ?? '')) !== ''
        || trim((string) ($party['personnummer'] ?? '')) !== '';
}

function fullmakt_med_parties(array $doc): array
{
    $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
    $list = $parter['medsokande'] ?? [];
    if (!is_array($list) || $list === []) {
        return [];
    }
    $isList = array_keys($list) === range(0, count($list) - 1);
    if (!$isList) {
        $list = [$list];
    }
    $out = [];
    foreach ($list as $party) {
        if (!is_array($party)) {
            continue;
        }
        $snap = fullmakt_snapshot_party($party);
        if (!fullmakt_party_usable($snap)) {
            continue;
        }
        $out[] = $snap;
    }
    return $out;
}

function fullmakt_load_flow(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    $boot = dirname(__DIR__, 2) . '/src/bootstrap.php';
    if (!is_file($boot)) {
        return;
    }
    try {
        require_once $boot;
        // Utan flow_auth laddar bootstrap bara kärnan. datastore.php drar in
        // flow_cutover_sql, annars blir fullmakt_sql_active() falsk och
        // /fullmakt/s/{token} svarar 404 för rader som bara finns i SQL.
        if (!function_exists('flow_cutover_sql')) {
            $store = dirname($boot) . '/datastore.php';
            if (is_file($store)) {
                require_once $store;
            }
        }
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'flow ' . $e->getMessage());
        }
    }
}

function fullmakt_lookup_order_anlaggnings_id(string $token): string
{
    $port = $GLOBALS['_FLOW_FULLMAKT_ORDER_LOOKUP'] ?? null;
    if ($port instanceof FullmaktOrderLookup) {
        return $port->anlaggningsId($token);
    }
    $token = trim($token);
    if ($token === '') {
        return '';
    }
    if (!function_exists('flow_ellevio_fullmakt_anlaggnings_id_for_token')) {
        fullmakt_load_flow();
    }
    if (!function_exists('flow_ellevio_fullmakt_anlaggnings_id_for_token')) {
        return '';
    }
    try {
        return fullmakt_anlaggnings_id_digits(flow_ellevio_fullmakt_anlaggnings_id_for_token($token));
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'anlaggnings-id ' . $e->getMessage());
        }
        return '';
    }
}

function fullmakt_backfill_anlaggnings_id(array $doc): array
{
    if (!fullmakt_anlaggnings_id_required($doc)) {
        return $doc;
    }
    // Nyckeln sätts när fullmakten skapas, även om ordern saknar id.
    // Då slår sidan inte upp ordern (det skulle dra in hela FLOW-appen).
    // Saknas nyckeln, som på äldre dokument, hämtas id:t från ordern en gång.
    // Ett id som fylls i efter utskicket skrivs på dokumentet från Ordrar vid omskick.
    if (array_key_exists('anlaggnings_id', $doc)) {
        $doc['anlaggnings_id'] = fullmakt_anlaggnings_id_digits((string) $doc['anlaggnings_id']);
        return $doc;
    }
    $fromOrder = fullmakt_lookup_order_anlaggnings_id((string) ($doc['token'] ?? ''));
    if ($fromOrder === '') {
        return $doc;
    }
    $doc['anlaggnings_id'] = $fromOrder;
    return $doc;
}

function fullmakt_lookup_med_parties(string $token): array
{
    $port = $GLOBALS['_FLOW_FULLMAKT_ORDER_LOOKUP'] ?? null;
    if ($port instanceof FullmaktOrderLookup) {
        return $port->medParties($token);
    }
    if ($token === '') {
        return [];
    }
    fullmakt_load_flow();
    if (!function_exists('flow_ellevio_fullmakt_med_parties_for_token')) {
        return [];
    }
    try {
        $found = flow_ellevio_fullmakt_med_parties_for_token($token);
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'medsokande ' . $e->getMessage());
        }
        return [];
    }
    return is_array($found) ? $found : [];
}

/**
 * Orderns nuvarande huvudsökande och medsökande för en fullmakts-token (färska fält, samma paket som vid utskick).
 * Null när ordern inte hittas eller FLOW-funktionerna saknas, så att sidan låter dokumentet vara.
 *
 * @return array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>}|null
 */
function fullmakt_order_party_bundle_for_token(string $token): ?array
{
    $token = trim($token);
    if ($token === ''
        || !function_exists('flow_purchase_all')
        || !function_exists('flow_ellevio_fullmakt_party_bundle')) {
        return null;
    }
    foreach (flow_purchase_all() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $matches = trim((string) ($row['fullmakt_token'] ?? '')) === $token;
        if (!$matches && function_exists('flow_agent_api_ellevio_fullmakt_row_has_token')) {
            $matches = flow_agent_api_ellevio_fullmakt_row_has_token($row, $token);
        }
        if (!$matches) {
            continue;
        }
        // Orderns NUVARANDE sökande, inte den frusna ögonblicksbilden (samma ny-version-läge som förhandsvisningen). Bara läsning.
        $hadNew = array_key_exists('_FLOW_SNAPSHOT_NEW_VERSION', $GLOBALS);
        $prevNew = $GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION'] ?? null;
        $GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION'] = true;
        $row['_snapshot_new_version'] = true;
        try {
            $parter = flow_ellevio_fullmakt_party_bundle($row, flow_ellevio_fullmakt_fields($row))['parter'] ?? [];
        } finally {
            if ($hadNew) {
                $GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION'] = $prevNew;
            } else {
                unset($GLOBALS['_FLOW_SNAPSHOT_NEW_VERSION']);
            }
        }

        $bundle = fullmakt_bundle_merge_same_person([
            'huvudsokande' => is_array($parter['huvudsokande'] ?? null) ? $parter['huvudsokande'] : [],
            'medsokande' => is_array($parter['medsokande'] ?? null) ? array_values($parter['medsokande']) : [],
        ]);
        $chosen = fullmakt_order_chosen_huvud($row);
        if ($chosen === '' && fullmakt_party_gone($bundle['huvudsokande'], $row)) {
            // Kontaktens första ägare är borttagen från ordern: orderns egen huvudsökande tar över, men bara när exakt en
            // medsökande är samma person (exakt namn eller samma giltiga personnummer, aldrig lös träff). Annars
            // lämnas paketet som det är (och fullmakt_bundle_fill_pnr_from_order fyller inget i den borttagna).
            $same = [];
            foreach ($bundle['medsokande'] as $med) {
                if (is_array($med) && fullmakt_party_is_order_huvud($med, $row)) {
                    $same[] = trim((string) ($med['namn'] ?? ''));
                }
            }
            if (count($same) === 1) {
                $chosen = $same[0];
            }
        }
        $bundle = fullmakt_bundle_with_chosen_huvud($bundle, $chosen);

        return fullmakt_bundle_fill_pnr_from_order(fullmakt_bundle_drop_gone($bundle, $row), $row);
    }

    return null;
}

/**
 * Orderns valda huvudsökande, samma källa som ordervyn (af_ordrar_named_huvud, som också läser namnet kontakten
 * behåller när orderfältet skalas av). Bara läsning. Tomt när inget val finns.
 *
 * @param array<string, mixed> $row
 */
function fullmakt_order_chosen_huvud(array $row): string
{
    // Samma villkor som ordervyn (ordrar.php, af_ordrar_name): kontaktens huvudsökande gäller bara när kontaktparningen
    // är på och ordern är kopplad till kontakten. Annars gäller bara ett manuellt val på ordern.
    if (!fullmakt_order_contact_linked($row)) {
        return fullmakt_order_manual_huvud($row);
    }
    if (function_exists('af_ordrar_named_huvud')) {
        return trim(af_ordrar_named_huvud($row));
    }

    return fullmakt_order_chosen_huvud_mirror($row);
}

/** @param array<string, mixed> $row Kontaktparning på och ordern kopplad till en kontakt (som ordervyn). */
function fullmakt_order_contact_linked(array $row): bool
{
    if (!function_exists('flow_contacts_sole') || !function_exists('flow_contacts_sole_view_for') || !flow_contacts_sole()) {
        return false;
    }
    $view = flow_contacts_sole_view_for($row);

    return is_array($view) && !empty($view['linked']);
}

/**
 * Manuellt valt namn på ordern (eller det kontakten behållit när orderfältet skalats av), annars tomt. Bara läsning.
 *
 * @param array<string, mixed> $row
 */
function fullmakt_order_manual_huvud(array $row): string
{
    if (empty($row['huvudsokande_manual'])) {
        return '';
    }
    $stored = '';
    $id = (int) ($row['reminder_id'] ?? 0);
    $stash = $GLOBALS['_FLOW_ORDRAR_NAME_STASH'] ?? null;
    $kept = ($id > 0 && is_array($stash) && is_array($stash[(string) $id] ?? null)) ? $stash[(string) $id] : null;
    if (is_array($kept) && array_key_exists(0, $kept)) {
        $stored = trim((string) $kept[0]);
    }
    if ($stored === '') {
        $stored = trim((string) ($row['huvudsokande'] ?? ''));
    }

    return $stored;
}

/**
 * Samma logik som af_ordrar_named_huvud (src/adminflode/ordrar.php) för kundsidan där adminflödet inte är laddat:
 * namnet som kontakten behållit (_FLOW_ORDRAR_NAME_STASH) före orderfältet; manuellt val på ordern; annars kontaktens
 * huvudsokande; manuellt val utan namn ger det lagrade namnet; annars tomt.
 *
 * @param array<string, mixed> $row
 */
function fullmakt_order_chosen_huvud_mirror(array $row): string
{
    $stored = '';
    $id = (int) ($row['reminder_id'] ?? 0);
    $stash = $GLOBALS['_FLOW_ORDRAR_NAME_STASH'] ?? null;
    $kept = ($id > 0 && is_array($stash) && is_array($stash[(string) $id] ?? null)) ? $stash[(string) $id] : null;
    if (is_array($kept) && array_key_exists(0, $kept)) {
        $stored = trim((string) $kept[0]);
    }
    if ($stored === '') {
        $stored = trim((string) ($row['huvudsokande'] ?? ''));
    }
    if (!empty($row['huvudsokande_manual']) && $stored !== '') {
        return $stored;
    }
    $contactId = trim((string) ($row['contact_id'] ?? ''));
    if ($contactId !== '' && function_exists('flow_contacts_sole_linked_contact')) {
        $contact = flow_contacts_sole_linked_contact($contactId);
        if (is_array($contact)) {
            $name = trim((string) ($contact['huvudsokande'] ?? ''));
            if ($name !== '') {
                return $name;
            }
        }
    }
    if (!empty($row['huvudsokande_manual'])) {
        return $stored;
    }

    return '';
}

/** Giltigt, omaskerat personnummer: minst tio siffror och inga x, * eller •. */
function fullmakt_pnr_valid(string $pnr): bool
{
    return preg_match('/[xX*•]/u', $pnr) !== 1 && strlen(fullmakt_pnr_digits($pnr)) >= 10;
}

/**
 * Personerna på orderraden som ordervyns ägarkort (af_ordrar_owner_cards): owners[], medsokande[] och toppnivåns
 * huvudsokande + personnummer. Bara läsning. 'listed' = owners + medsokande, 'huvud' = toppnivåns huvudsökande.
 *
 * @param array<string, mixed> $row
 * @return array{listed:list<array{namn:string,pnr:string}>,huvud:?array{namn:string,pnr:string},readable:bool}
 */
function fullmakt_order_people(array $row): array
{
    $listed = [];
    $readable = false;
    foreach (['owners', 'medsokande'] as $key) {
        if (!is_array($row[$key] ?? null)) {
            continue;
        }
        foreach ($row[$key] as $person) {
            if (is_string($person)) {
                $person = ['name' => $person];
            }
            if (!is_array($person)) {
                continue;
            }
            $name = trim((string) ($person['name'] ?? $person['namn'] ?? ''));
            $pnr = trim((string) ($person['personnummer'] ?? $person['pnr'] ?? ''));
            if ($name === '' && $pnr === '') {
                continue;
            }
            $listed[] = ['namn' => $name, 'pnr' => $pnr];
            $readable = true;
        }
    }
    // Ordervyns ägarkort (uppslagscache + kontakt) är bara EXTRA kandidater: de ger personnummer och «finns kvar», men
    // gör aldrig orderns listor «läsbara» (ingen borttagning på frånvaro bara för att ett kort saknar en person).
    $huvudName = trim((string) ($row['huvudsokande'] ?? ''));
    $huvudPnr = trim((string) ($row['personnummer'] ?? ''));
    $removed = fullmakt_order_removed($row);
    $huvudRemoved = false;
    foreach ($removed as $gone) {
        if (fullmakt_party_matches_removed(['namn' => $huvudName, 'personnummer' => $huvudPnr], $gone)) {
            $huvudRemoved = true;
            break;
        }
    }
    foreach (fullmakt_order_owner_cards($row) as $card) {
        // Ett kort för en person i owners_removed (suggestens huvudsökande filtreras inte mot registret, och
        // uppslagscachen kan fortfarande lista hen) är borttaget och får aldrig påverka 'listed', «finns kvar» eller
        // personnummerifyllnad. Undantag: kortet är strikt orderns egen huvudsökande som inte själv är borttagen.
        $cardParty = ['namn' => $card['namn'], 'personnummer' => $card['pnr']];
        $cardRemoved = false;
        foreach ($removed as $gone) {
            if (fullmakt_party_matches_removed($cardParty, $gone)) {
                $cardRemoved = true;
                break;
            }
        }
        if ($cardRemoved && ($huvudRemoved || !fullmakt_party_is_order_huvud($cardParty, $row))) {
            continue;
        }
        // Kortet som bara ekar orderns egen huvudsökande (samma exakta namn, inget nytt nummer) bär ingen ny
        // uppgift och får inte göra den lösa «finns kvar»-träffen bredare: huvudsökande hanteras strikt via 'huvud'.
        if ($huvudName !== '' && fullmakt_same_person_name($card['namn'], $huvudName)
            && (fullmakt_pnr_valid($huvudPnr) || !fullmakt_pnr_valid($card['pnr']))) {
            continue;
        }
        $listed[] = $card;
    }
    $huvud = $huvudName !== '' || $huvudPnr !== '' ? ['namn' => $huvudName, 'pnr' => $huvudPnr] : null;

    return ['listed' => $listed, 'huvud' => $huvud, 'readable' => $readable];
}

/**
 * Ägarkorten som ordervyn visar (af_ordrar_owner_cards på af_ordrar_confirm_suggest), som {namn, pnr}. Bara läsning:
 * uppslaget tvingas till stängd visning (af_ordrar_external_live=false: bara sparad Lantmäteriet-cache, inget nätanrop,
 * ingen cache-skrivning), ingen af_ordrar_bekrafta_prepare/apply_carry/put_*. Alla fel och saknade funktioner ger [].
 *
 * @param array<string, mixed> $row
 * @return list<array{namn:string,pnr:string}>
 */
function fullmakt_order_owner_cards(array $row): array
{
    static $memo = [];
    if (!function_exists('af_ordrar_confirm_suggest') || !function_exists('af_ordrar_owner_cards')) {
        return [];
    }
    $key = md5((string) json_encode($row, JSON_PARTIAL_OUTPUT_ON_ERROR));
    if (isset($GLOBALS['_FULLMAKT_OWNER_CARDS_RESET'])) {
        unset($GLOBALS['_FULLMAKT_OWNER_CARDS_RESET']);
        $memo = [];
    }
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    $guarded = ['_FLOW_BEKRAFTA_LOOKUP', '_FLOW_LM_FRESH'];
    $saved = [];
    foreach (array_merge($guarded, ['_FLOW_ORDRAR_EXTERNAL_LIVE']) as $name) {
        $saved[$name] = array_key_exists($name, $GLOBALS) ? [$GLOBALS[$name]] : [];
    }
    $out = [];
    try {
        foreach ($guarded as $name) {
            unset($GLOBALS[$name]);
        }
        $GLOBALS['_FLOW_ORDRAR_EXTERNAL_LIVE'] = false;
        $reminder = null;
        if (function_exists('af_ordrar_reminder_for_row')) {
            $found = af_ordrar_reminder_for_row($row);
            $reminder = is_array($found) ? $found : null;
        }
        $suggest = af_ordrar_confirm_suggest($row, $reminder);
        $cards = is_array($suggest) ? af_ordrar_owner_cards($suggest) : [];
        foreach (is_array($cards) ? $cards : [] as $card) {
            if (!is_array($card)) {
                continue;
            }
            $name = trim((string) ($card['name'] ?? ''));
            $pnr = trim((string) ($card['personnummer'] ?? ''));
            if ($name !== '' || $pnr !== '') {
                $out[] = ['namn' => $name, 'pnr' => $pnr];
            }
        }
    } catch (Throwable) {
        $out = [];
    } finally {
        foreach ($saved as $name => $had) {
            if ($had === []) {
                unset($GLOBALS[$name]);
            } else {
                $GLOBALS[$name] = $had[0];
            }
        }
    }
    if (count($memo) > 32) {
        $memo = [];
    }

    return $memo[$key] = $out;
}

/**
 * Samma person som en post på ordern, STRIKT: lika personnummer (båda giltiga) avgör, olika personnummer utesluter,
 * annars exakt namn (fullmakt_same_person_name). Aldrig lös namnträff: används för «borttagen» och orderns huvudsökande.
 *
 * @param array<string, mixed> $party
 * @param array{namn:string,pnr:string} $person
 */
function fullmakt_party_is_person(array $party, array $person): bool
{
    $a = (string) ($party['personnummer'] ?? '');
    $b = $person['pnr'];
    if (fullmakt_pnr_valid($a) && fullmakt_pnr_valid($b)) {
        return fullmakt_pnr_digits($a) === fullmakt_pnr_digits($b);
    }

    return $person['namn'] !== '' && fullmakt_same_person_name((string) ($party['namn'] ?? ''), $person['namn']);
}

/** Sista tio siffrorna, som af_ordrar_removed_pnr_digits. Tomt när färre än tio siffror. */
function fullmakt_pnr_last_ten(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw) ?? '';

    return strlen($digits) >= 10 ? substr($digits, -10) : '';
}

/**
 * Registret owners_removed (skrivs av flow_owner_delete_run: namn och sista tio siffror i personnumret).
 *
 * @param array<string, mixed> $row
 * @return list<array{namn:string,pnr:string}>
 */
function fullmakt_order_removed(array $row): array
{
    $out = [];
    foreach (is_array($row['owners_removed'] ?? null) ? $row['owners_removed'] : [] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $name = trim((string) ($entry['name'] ?? $entry['namn'] ?? ''));
        $pnr = fullmakt_pnr_last_ten((string) ($entry['pnr'] ?? ''));
        if ($name === '' && $pnr === '') {
            continue;
        }
        $out[] = ['namn' => $name, 'pnr' => $pnr];
    }

    return $out;
}

function fullmakt_name_fold(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';

    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}

/**
 * Parten matchar en post i owners_removed, samma regel som af_ordrar_owner_is_removed: har båda ett personnummer
 * (tio siffror) avgör det, annars exakt normaliserat namn. Ingen lös träff.
 *
 * @param array<string, mixed> $party
 * @param array{namn:string,pnr:string} $gone
 */
function fullmakt_party_matches_removed(array $party, array $gone): bool
{
    $pnr = fullmakt_pnr_last_ten((string) ($party['personnummer'] ?? ''));
    if ($pnr !== '' && $gone['pnr'] !== '') {
        return $pnr === $gone['pnr'];
    }
    $name = fullmakt_name_fold((string) ($party['namn'] ?? ''));

    return $name !== '' && $name === fullmakt_name_fold($gone['namn']);
}

/**
 * Orderns nuvarande huvudsökande (huvudsokande, annars name) med toppnivåns personnummer. Samma undantag som
 * af_ordrar_filter_removed_owners: hen tas aldrig bort.
 *
 * @param array<string, mixed> $party
 * @param array<string, mixed> $row
 */
function fullmakt_party_is_order_huvud(array $party, array $row): bool
{
    $name = trim((string) ($row['huvudsokande'] ?? '')) !== '' ? trim((string) $row['huvudsokande']) : trim((string) ($row['name'] ?? ''));
    $huvud = ['namn' => $name, 'pnr' => trim((string) ($row['personnummer'] ?? ''))];
    if ($huvud['namn'] === '' && $huvud['pnr'] === '') {
        return false;
    }

    return fullmakt_party_is_person($party, $huvud);
}

/**
 * Parten står kvar på ordern som en post i owners/medsokande. Hellre behålla än ta bort fel person:
 *  - samma giltiga personnummer, eller exakt namn (fullmakt_party_is_person): samma person;
 *  - båda har giltigt personnummer och de skiljer: två personer, aldrig samma;
 *  - annars exakt eller lös namnträff: samma person;
 *  - ordersidans maskerade/ofullständiga nummer vars synliga del stämmer med partens giltiga nummer: samma person.
 *
 * @param array<string, mixed> $party
 * @param array{namn:string,pnr:string} $person
 */
function fullmakt_party_still_listed(array $party, array $person): bool
{
    $a = (string) ($party['personnummer'] ?? '');
    $b = $person['pnr'];
    if (fullmakt_pnr_valid($a) && fullmakt_pnr_valid($b)) {
        return fullmakt_pnr_digits($a) === fullmakt_pnr_digits($b);
    }
    if ($person['namn'] !== '' && fullmakt_names_may_match((string) ($party['namn'] ?? ''), $person['namn'])) {
        return true;
    }
    if (fullmakt_pnr_valid($a) && $b !== '' && fullmakt_pnr_prefix_matches($b, $a)) {
        return true;
    }

    return fullmakt_pnr_valid($b) && $a !== '' && fullmakt_pnr_prefix_matches($a, $b);
}

/** Parten är orderns huvudsökande (strikt) eller står exakt (namn/giltigt nummer) i orderns listade personer. */
function fullmakt_party_exact_on_order(array $party, array $row): bool
{
    if (fullmakt_party_is_order_huvud($party, $row)) {
        return true;
    }
    foreach (fullmakt_order_people($row)['listed'] as $person) {
        if (fullmakt_party_is_person($party, $person)) {
            return true;
        }
    }

    return false;
}

/** Parten matchar en post i owners_removed (exakt normaliserat namn eller samma nummer). */
function fullmakt_party_in_removed(array $party, array $row): bool
{
    foreach (fullmakt_order_removed($row) as $gone) {
        if (fullmakt_party_matches_removed($party, $gone)) {
            return true;
        }
    }

    return false;
}

/**
 * Parten är borttagen från ordern. Aldrig om hen är orderns nuvarande huvudsökande (strikt, eller samma toleranta
 * jämförelse mot toppnivåns huvudsökande) eller står kvar i orderns listade
 * personer (owners + medsokande; fullmakt_party_still_listed: exakt namn, samma nummer eller lös namnträff där inga
 * två giltiga nummer skiljer). Annars: matchar owners_removed (exakt namn/nummer, ingen lös träff), eller orderns
 * listor är läsbara och parten har ett giltigt personnummer utan någon namn- eller nummerträff på ordern
 * (gäller även medsökande som kommer från kontakten: träff på namn eller nummer räcker för att behålla). Utan giltigt personnummer
 * räcker frånvaro inte. «Radera» (flow_owner_delete_run) för in personen i owners_removed.
 *
 * @param array<string, mixed> $party
 * @param array<string, mixed> $row
 */
function fullmakt_party_gone(array $party, array $row): bool
{
    if (!fullmakt_party_usable($party)) {
        return false;
    }
    if (fullmakt_party_is_order_huvud($party, $row)) {
        return false;
    }
    $people = fullmakt_order_people($row);
    foreach ($people['listed'] as $person) {
        if (fullmakt_party_still_listed($party, $person)) {
            return false;
        }
    }
    if (fullmakt_party_in_removed($party, $row)) {
        return true;
    }
    // Frånvaro räknas bara som borttagen om parten inte heller matchar toppnivåns huvudsökande (tolerant jämförelse).
    if ($people['huvud'] !== null && fullmakt_party_still_listed($party, $people['huvud'])) {
        return false;
    }

    return $people['readable'] && fullmakt_pnr_valid((string) ($party['personnummer'] ?? ''));
}

/**
 * Tar bort medsökande som tagits bort på ordern (se fullmakt_party_gone). Huvudsökande rörs inte här.
 *
 * @param array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>} $bundle
 * @param array<string, mixed> $row
 * @return array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>}
 */
function fullmakt_bundle_drop_gone(array $bundle, array $row): array
{
    $meds = [];
    foreach ($bundle['medsokande'] as $med) {
        if (is_array($med) && fullmakt_party_gone($med, $row)) {
            continue;
        }
        $meds[] = $med;
    }
    $bundle['medsokande'] = $meds;

    return $bundle;
}

/**
 * Partens maskerade/ofullständiga personnummer är en början på, eller stämmer positionsvis med, kandidatens nummer.
 * Tecknen x * • är jokertecken; blanksteg och bindestreck ignoreras. Minst sex siffror måste stå FÖRE första
 * maskeringstecknet. Står siffror efter masken ska partens längd vara 10 eller 12 och varje position utom jokrarna
 * vara lika. Utan siffror efter masken räcker att början stämmer. Utan mask: början på kandidatens 10/12 siffror.
 */
function fullmakt_pnr_prefix_matches(string $partial, string $candidate): bool
{
    $s = preg_replace('/[\s\-]+/u', '', $partial) ?? '';
    if (preg_match('/[^0-9xX*•]/u', $s) === 1) {
        return false;
    }
    $cand = preg_replace('/\D+/', '', $candidate) ?? '';
    if (strlen($cand) !== 10 && strlen($cand) !== 12) {
        return false;
    }
    $cand10 = strlen($cand) === 12 ? substr($cand, 2) : $cand;
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $lead = 0;
    foreach ($chars as $ch) {
        if (!ctype_digit($ch)) {
            break;
        }
        $lead++;
    }
    if ($lead < 6) {
        return false;
    }
    $rest = array_slice($chars, $lead);
    $hasMask = $rest !== [];
    $digitAfterMask = false;
    foreach ($rest as $ch) {
        if (ctype_digit($ch)) {
            $digitAfterMask = true;
        }
    }
    // Århundrade: tolvsiffrig (ÅÅÅÅMMDD...) mot tiosiffrig (ÅÅMMDD...) jämförs på de sista tio positionerna.
    $century = strlen($cand) === 10 && count($chars) === 12;
    if ($century) {
        $chars = array_slice($chars, 2);
        $lead = max(0, $lead - 2);
        if ($lead < 6) {
            return false;
        }
    }
    if (!$hasMask) {
        $visible = implode('', $chars);

        return strncmp($cand, $visible, strlen($visible)) === 0 || strncmp($cand10, $visible, strlen($visible)) === 0;
    }
    if (!$digitAfterMask) {
        $visible = implode('', array_slice($chars, 0, $lead));

        return strncmp($cand, $visible, $lead) === 0 || strncmp($cand10, $visible, $lead) === 0;
    }
    $len = count($chars);
    if ($len === 12 && strlen($cand) === 12) {
        $target = $cand;
    } elseif ($len === 12) {
        return false;
    } elseif ($len === 10) {
        $target = $cand10;
    } else {
        return false;
    }
    foreach ($chars as $k => $ch) {
        if (ctype_digit($ch) && $ch !== $target[$k]) {
            return false;
        }
    }

    return true;
}

/** Namnen kan vara samma person: exakt eller lös träff. */
function fullmakt_names_may_match(string $a, string $b): bool
{
    return fullmakt_same_person_name($a, $b) || fullmakt_same_person_loose($a, $b);
}

/**
 * Fyller personnummer från orderradens egna personer (samma källa som ordervyns ägarkort). Hellre inget än fel
 * person i ett juridiskt dokument. Bara läsning av ordern. Fylls aldrig om:
 *  - parten är borttagen (owners_removed) och inte orderns huvudsökande, eller har ett giltigt nummer redan;
 *  - partens nuvarande nummer är maskerat/ofullständigt och kandidatens siffror inte börjar med de synliga;
 *  - en annan part har samma exakta namn;
 *  - kandidaterna med giltigt nummer har olika nummer;
 *  - numret finns i poolen under ett namn som inte kan vara partens, eller redan tillhör en annan part;
 *  - träffen är bara LÖS (exakt träff väger först) och en kandidat saknar giltigt nummer, eller någon annan part
 *    också kan vara kandidaten (exakt eller lös), t.ex. far och son.
 *
 * @param array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>} $bundle
 * @param array<string, mixed> $row
 * @return array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>}
 */
function fullmakt_bundle_fill_pnr_from_order(array $bundle, array $row): array
{
    $people = fullmakt_order_people($row);
    $pool = $people['listed'];
    if ($people['huvud'] !== null) {
        $pool[] = $people['huvud'];
    }
    if ($pool === []) {
        return $bundle;
    }
    $parties = [];
    if (fullmakt_party_usable($bundle['huvudsokande'])) {
        $parties[] = fullmakt_snapshot_party($bundle['huvudsokande']);
    }
    $offset = count($parties);
    foreach ($bundle['medsokande'] as $med) {
        $parties[] = is_array($med) ? $med : [];
    }
    $changed = false;
    foreach ($parties as $i => $party) {
        $name = trim((string) ($party['namn'] ?? ''));
        $have = trim((string) ($party['personnummer'] ?? ''));
        if ($name === '' || ($have !== '' && fullmakt_pnr_valid($have)) || fullmakt_party_gone($party, $row)
            || (fullmakt_party_in_removed($party, $row) && !fullmakt_party_exact_on_order($party, $row))) {
            continue;
        }
        foreach ($parties as $j => $other) {
            if ($j !== $i && fullmakt_same_person_name($name, (string) ($other['namn'] ?? ''))) {
                continue 2;
            }
        }
        // Poster utan giltigt nummer räknas inte som exakta kandidater (parten själv, t.ex. kontaktens korta namn på
        // toppnivån). Finns ingen exakt med nummer används den lösa vägen med alla spärrar.
        $exact = [];
        $loose = [];
        foreach ($pool as $person) {
            if (fullmakt_same_person_name($name, $person['namn'])) {
                if (fullmakt_pnr_valid($person['pnr'])) {
                    $exact[] = $person;
                }
            } elseif (fullmakt_same_person_loose($name, $person['namn'])) {
                $loose[] = $person;
            }
        }
        $cands = $exact !== [] ? $exact : $loose;
        if ($exact === []) {
            foreach ($cands as $cand) {
                if (!fullmakt_pnr_valid($cand['pnr'])) {
                    continue 2;
                }
                foreach ($parties as $j => $other) {
                    if ($j !== $i && fullmakt_names_may_match((string) ($other['namn'] ?? ''), $cand['namn'])) {
                        continue 3;
                    }
                }
            }
        }
        $numbers = [];
        foreach ($cands as $cand) {
            if (fullmakt_pnr_valid($cand['pnr'])) {
                $numbers[fullmakt_pnr_digits($cand['pnr'])] = $cand['pnr'];
            }
        }
        if (count($numbers) !== 1) {
            continue;
        }
        $digits = (string) array_key_first($numbers);
        $raw = (string) $numbers[$digits];
        if ($have !== '' && !fullmakt_pnr_prefix_matches($have, $raw)) {
            continue;
        }
        foreach ($pool as $person) {
            if (fullmakt_pnr_valid($person['pnr']) && fullmakt_pnr_digits($person['pnr']) === $digits
                && !fullmakt_names_may_match($name, $person['namn'])) {
                continue 2; // numret hör till ett annat namn i orderns lista
            }
        }
        foreach ($parties as $j => $other) {
            $theirs = (string) ($other['personnummer'] ?? '');
            if ($j !== $i && (fullmakt_pnr_digits($theirs) === $digits || fullmakt_pnr_prefix_matches($theirs, $raw))) {
                continue 2; // numret tillhör redan en annan part
            }
        }
        $parties[$i]['personnummer'] = function_exists('flow_contacts_sole_pnr_text') ? flow_contacts_sole_pnr_text($raw) : $raw;
        $changed = true;
    }
    if (!$changed) {
        return $bundle;
    }

    return [
        'huvudsokande' => $offset === 1 ? $parties[0] : $bundle['huvudsokande'],
        'medsokande' => array_values(array_slice($parties, $offset)),
    ];
}

/** @return list<string> Namndelar, gemener utan accenter. Bindestrecksnamn (Anna-Lena) är EN del. */
function fullmakt_name_parts_strict(string $name): array
{
    $name = str_replace(['-', '‐', '‑', '–', '—'], '_', trim($name));
    if (function_exists('flow_snapshots_fold_name')) {
        $name = flow_snapshots_fold_name($name);
    } else {
        $name = mb_strtolower($name, 'UTF-8');
    }
    $parts = preg_split('/[\s,]+/u', $name) ?: [];

    return array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
}

/**
 * RISK (medvetet accepterad): «Erik Svensson» och «Erik Johan Svensson» kan vara två olika personer (t.ex. far och son
 * med samma förnamn), men regeln räknar dem som samma när övriga förnamn i det kortare namnet finns i det längre.
 * Spärrarna minskar risken men tar inte bort den: ihopslagning sker bara när paret är entydigt (ingen annan part
 * matchar löst eller exakt) och personnummer som skiljer stoppar alltid. Har båda personnummer slås de bara ihop
 * när numren är lika.
 *
 * LÖS namnregel, bara för ihopslagning och val av huvudsökande (aldrig för att flytta personnummer ensam):
 * samma efternamn (sista delen), samma FÖRSTA förnamn, och övriga förnamn i det kortare namnet finns i det längre.
 * «Michael Van der Vennet» = «Michael Lieven Daniel Van der Vennet». «Erik Svensson» ≠ «Karl Erik Svensson»,
 * «Anna Svensson» ≠ «Anna-Lena Svensson».
 */
function fullmakt_same_person_loose(string $a, string $b): bool
{
    $pa = fullmakt_name_parts_strict($a);
    $pb = fullmakt_name_parts_strict($b);
    if (count($pa) < 2 || count($pb) < 2) {
        return false;
    }
    if ($pa[count($pa) - 1] !== $pb[count($pb) - 1] || $pa[0] !== $pb[0]) {
        return false;
    }
    [$small, $large] = count($pa) <= count($pb) ? [$pa, $pb] : [$pb, $pa];
    foreach (array_slice($small, 1, -1) as $part) {
        if (!in_array($part, $large, true)) {
            return false;
        }
    }

    return true;
}

/** @param array<string, mixed> $a @param array<string, mixed> $b */
function fullmakt_party_pnr_conflict(array $a, array $b): bool
{
    $pa = fullmakt_pnr_digits((string) ($a['personnummer'] ?? ''));
    $pb = fullmakt_pnr_digits((string) ($b['personnummer'] ?? ''));

    return $pa !== '' && $pb !== '' && $pa !== $pb;
}

/**
 * Kontakten och ordern kan stava samma person olika. Paketet har då personen två gånger.
 * 1) Exakt samma namn slås ihop (aldrig när båda har olika personnummer).
 * 2) Lös namnregel slås bara ihop när paret är entydigt (ingen annan part matchar löst, ingen matchar exakt)
 *    och numren inte skiljer (saknas ett fylls det från den andra; har båda ett måste de vara lika). Annars lämnas båda som de är.
 * Den första parten (huvudsökande först) behåller sina värden; tomma fält fylls från den andra.
 *
 * @param array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>} $bundle
 * @return array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>}
 */
function fullmakt_bundle_merge_same_person(array $bundle): array
{
    $huvud = fullmakt_snapshot_party($bundle['huvudsokande']);
    $meds = [];
    foreach ($bundle['medsokande'] as $med) {
        if (is_array($med)) {
            $meds[] = fullmakt_snapshot_party($med);
        }
    }
    // Steg 1: exakt samma namn. Alla med samma namn räknas först. Har gruppen högst ett personnummer är det en person
    // och den slås ihop (tomma fält fylls från de andra). Har den flera olika personnummer går det inte att avgöra vem
    // en part utan personnummer är: ingen part utan personnummer slås ihop eller får något, bara dubbletter med
    // identiskt personnummer slås ihop. Huvudsökande får bara ett personnummer fyllt (hens övriga fält är kontaktens
    // och orderns egna), medsökande fylls i alla tomma fält.
    $hasHuvud = fullmakt_party_usable($huvud);
    $all = $hasHuvud ? array_merge([$huvud], $meds) : $meds;
    $groups = [];
    foreach ($all as $i => $party) {
        $placed = false;
        foreach ($groups as $g => $members) {
            if (fullmakt_same_person_name((string) $all[$members[0]]['namn'], (string) $party['namn'])) {
                $groups[$g][] = $i;
                $placed = true;
                break;
            }
        }
        if (!$placed) {
            $groups[] = [$i];
        }
    }
    $dropped = [];
    foreach ($groups as $members) {
        if (count($members) < 2) {
            continue;
        }
        $distinct = [];
        foreach ($members as $i) {
            $digits = fullmakt_pnr_digits((string) $all[$i]['personnummer']);
            if ($digits !== '') {
                $distinct[$digits] = true;
            }
        }
        $single = count($distinct) <= 1;
        $first = [];
        foreach ($members as $i) {
            $digits = fullmakt_pnr_digits((string) $all[$i]['personnummer']);
            $key = $single ? 'one' : $digits;
            if ($key === '') {
                continue; // flera personnummer i gruppen: part utan personnummer lämnas som den är
            }
            if (!isset($first[$key])) {
                $first[$key] = $i;
                continue;
            }
            $into = $first[$key];
            foreach ($all[$i] as $field => $value) {
                if ($all[$into][$field] !== '' || $value === '') {
                    continue;
                }
                if ($hasHuvud && $into === 0 && $field !== 'personnummer') {
                    continue;
                }
                $all[$into][$field] = $value;
            }
            $dropped[$i] = true;
        }
    }
    $kept = [];
    foreach ($all as $i => $party) {
        if (isset($dropped[$i])) {
            continue;
        }
        if ($hasHuvud && $i === 0) {
            $huvud = $party;
        } else {
            $kept[] = $party;
        }
    }

    // Steg 2: lös regel, bara entydiga par. Index 0 är huvudsökande (när den är användbar), resten medsökande.
    $all = fullmakt_party_usable($huvud) ? array_merge([$huvud], $kept) : $kept;
    $offset = fullmakt_party_usable($huvud) ? 0 : -1;
    $drop = [];
    $count = count($all);
    for ($i = 0; $i < $count; $i++) {
        $loose = [];
        $exact = false;
        for ($j = 0; $j < $count; $j++) {
            if ($j === $i) {
                continue;
            }
            if (fullmakt_same_person_name((string) $all[$i]['namn'], (string) $all[$j]['namn'])) {
                $exact = true;
            } elseif (fullmakt_same_person_loose((string) $all[$i]['namn'], (string) $all[$j]['namn'])) {
                $loose[] = $j;
            }
        }
        if ($exact || count($loose) !== 1 || $loose[0] < $i) {
            continue;
        }
        $j = $loose[0];
        // Entydigt åt andra hållet: den andra matchar löst bara den här och ingen matchar den exakt.
        $back = 0;
        $backExact = false;
        for ($k = 0; $k < $count; $k++) {
            if ($k === $j) {
                continue;
            }
            if (fullmakt_same_person_name((string) $all[$j]['namn'], (string) $all[$k]['namn'])) {
                $backExact = true;
            } elseif (fullmakt_same_person_loose((string) $all[$j]['namn'], (string) $all[$k]['namn'])) {
                $back++;
            }
        }
        if ($backExact || $back !== 1 || isset($drop[$i]) || isset($drop[$j])) {
            continue;
        }
        if (fullmakt_party_pnr_conflict($all[$i], $all[$j])) {
            continue;
        }
        // Båda med personnummer: olika nummer har redan stoppats av fullmakt_party_pnr_conflict, lika nummer
        // (siffror, tiosiffrigt) är samma person och slås ihop. Saknar en part numret fylls det från den andra.
        foreach ($all[$j] as $key => $value) {
            if ($all[$i][$key] === '' && $value !== '') {
                $all[$i][$key] = $value;
            }
        }
        $drop[$j] = true;
    }
    $out = [];
    foreach ($all as $i => $party) {
        if (!isset($drop[$i])) {
            $out[] = $party;
        }
    }
    if ($offset === 0) {
        $huvud = $out[0];
        $kept = array_slice($out, 1);
    } else {
        $kept = $out;
    }

    return [
        'huvudsokande' => fullmakt_party_usable($huvud) ? $huvud : $bundle['huvudsokande'],
        'medsokande' => array_values($kept),
    ];
}

/**
 * Med kontaktparning på sätter flow_contacts_sole_recipient_apply orderns huvudsökande till kontaktens första ägare,
 * inte till den kunden valt (kontaktens huvudsokande). Paketet byter då plats på valda personen och huvudsökande:
 * vald person blir huvudsökande med sitt eget namn, personnummer och sina egna adressfält (tomma förblir tomma,
 * aldrig tidigare huvudsökandes; undantag anlaggningsadress, fastighetens gemensamma, som behålls när den valda saknar),
 * tidigare huvudsökande ligger kvar som medsökande på valdas plats.
 * Exakt namn väger först (flera exakta träffar lämnar paketet orört). Annars avgör den lösa regeln bara när precis en part matchar; vid flera träffar,
 * eller ingen, lämnas paketet orört. Kontaktuppgifter (telefon, e-post) tillhör kontakten och följer med huvudsökande.
 *
 * @param array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>} $bundle
 * @return array{huvudsokande:array<string, mixed>,medsokande:list<array<string, mixed>>}
 */
function fullmakt_bundle_with_chosen_huvud(array $bundle, string $chosen): array
{
    $chosen = trim($chosen);
    $huvud = fullmakt_snapshot_party($bundle['huvudsokande']);
    if ($chosen === '' || !fullmakt_party_usable($huvud)) {
        return $bundle;
    }
    $meds = array_values($bundle['medsokande']);
    $exactMeds = [];
    $looseMeds = [];
    foreach ($meds as $i => $med) {
        $name = is_array($med) ? (string) ($med['namn'] ?? '') : '';
        if (fullmakt_same_person_name($name, $chosen)) {
            $exactMeds[] = $i;
        } elseif (fullmakt_same_person_loose($name, $chosen)) {
            $looseMeds[] = $i;
        }
    }
    if (fullmakt_same_person_name($huvud['namn'], $chosen)) {
        return $bundle;
    }
    if (count($exactMeds) > 1) {
        return $bundle; // flera exakta träffar (t.ex. samma namn, olika personnummer): ingen kan väljas säkert
    }
    if ($exactMeds !== []) {
        $at = $exactMeds[0];
    } else {
        $looseHuvud = fullmakt_same_person_loose($huvud['namn'], $chosen) ? 1 : 0;
        if ($looseHuvud + count($looseMeds) !== 1 || $looseHuvud === 1) {
            return $bundle;
        }
        $at = $looseMeds[0];
    }
    $picked = fullmakt_snapshot_party($meds[$at]);
    $next = $huvud;
    foreach (['namn', 'personnummer', 'adress', 'postnummer', 'ort', 'foretagsnamn'] as $key) {
        $next[$key] = $picked[$key];
    }
    // Anläggningsadressen är fastighetens och gemensam: tidigare huvudsökandes behålls när den valda saknar egen.
    foreach (['anlaggningsadress', 'telefon', 'epost'] as $key) {
        if ($picked[$key] !== '') {
            $next[$key] = $picked[$key];
        }
    }
    $demoted = $huvud;
    $demoted['telefon'] = '';
    $demoted['epost'] = '';
    $meds[$at] = $demoted;

    return ['huvudsokande' => $next, 'medsokande' => $meds];
}

function fullmakt_lookup_party_bundle(string $token): ?array
{
    $port = $GLOBALS['_FLOW_FULLMAKT_ORDER_LOOKUP'] ?? null;
    if ($port instanceof FullmaktOrderLookup) {
        return $port->partyBundle($token);
    }
    if ($token === '') {
        return null;
    }
    fullmakt_load_flow();
    try {
        $found = fullmakt_order_party_bundle_for_token($token);
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'parter ' . $e->getMessage());
        }
        return null;
    }

    return is_array($found) ? $found : null;
}

function fullmakt_same_person_name(string $a, string $b): bool
{
    $a = trim($a);
    $b = trim($b);
    if ($a === '' || $b === '') {
        return false;
    }
    if (function_exists('flow_ellevio_fullmakt_same_person')) {
        return flow_ellevio_fullmakt_same_person($a, $b);
    }

    return mb_strtolower($a) === mb_strtolower($b);
}

function fullmakt_pnr_digits(string $pnr): string
{
    $digits = preg_replace('/\D+/', '', $pnr) ?? '';

    return strlen($digits) === 12 ? substr($digits, 2) : $digits;
}

/** Samma person, men aldrig när båda har personnummer och numren skiljer: då är det två personer. */
function fullmakt_same_party(array $a, array $b): bool
{
    if (!fullmakt_same_person_name((string) ($a['namn'] ?? ''), (string) ($b['namn'] ?? ''))) {
        return false;
    }
    $pa = fullmakt_pnr_digits((string) ($a['personnummer'] ?? ''));
    $pb = fullmakt_pnr_digits((string) ($b['personnummer'] ?? ''));

    return $pa === '' || $pb === '' || $pa === $pb;
}

/** Exakt eller lös namnträff (bara för att känna igen en redan vald person, aldrig för att flytta personnummer). */
function fullmakt_same_person_any(string $a, string $b): bool
{
    return fullmakt_same_person_name($a, $b) || fullmakt_same_person_loose($a, $b);
}

/**
 * Letar upp en känd person (undertecknare) i det färska paketet. Aldrig en gissning:
 * - 'one' bara när precis en part passar: först medsökande på samma index med exakt samma namn, sedan exakt namn,
 *   sedan lös namnregel (bara när precis en part matchar löst). Personnummer som skiljer utesluter parten.
 * - 'ambiguous' när något matchar men inte entydigt (flera träffar, eller personnummer som krockar). Anroparen ska
 *   då lämna dokumentet orört.
 * - 'none' när varken exakt eller lös träff finns: personen finns inte kvar.
 * at = -1 för huvudsökande, annars index bland medsökande.
 *
 * @param array<string, mixed> $huvud
 * @param list<array<string, mixed>> $meds
 * @return array{kind:string,at:int}
 */
function fullmakt_find_party(string $name, string $pnr, array $huvud, array $meds, int $preferIndex = -2): array
{
    $name = trim($name);
    if ($name === '') {
        return ['kind' => 'ambiguous', 'at' => -1];
    }
    $probe = ['personnummer' => $pnr];
    $cands = [-1 => $huvud];
    foreach ($meds as $i => $med) {
        $cands[(int) $i] = $med;
    }
    $exact = [];
    $loose = [];
    foreach ($cands as $at => $party) {
        $partyName = (string) ($party['namn'] ?? '');
        if (fullmakt_same_person_name($partyName, $name)) {
            $exact[] = $at;
        } elseif (fullmakt_same_person_loose($partyName, $name)) {
            $loose[] = $at;
        }
    }
    if ($preferIndex >= 0 && in_array($preferIndex, $exact, true) && !fullmakt_party_pnr_conflict($probe, $cands[$preferIndex])) {
        return ['kind' => 'one', 'at' => $preferIndex];
    }
    if ($exact !== []) {
        $ok = array_values(array_filter($exact, static fn (int $at): bool => !fullmakt_party_pnr_conflict($probe, $cands[$at])));

        return count($ok) === 1 ? ['kind' => 'one', 'at' => $ok[0]] : ['kind' => 'ambiguous', 'at' => -1];
    }
    if ($loose !== []) {
        if (count($loose) === 1 && !fullmakt_party_pnr_conflict($probe, $cands[$loose[0]])) {
            return ['kind' => 'one', 'at' => $loose[0]];
        }

        return ['kind' => 'ambiguous', 'at' => -1];
    }

    return ['kind' => 'none', 'at' => -1];
}

/**
 * Väntande Ellevio-fullmakt: parterna följer orderns nuvarande sökande, inte ögonblicksbilden från skapandet.
 * Huvudsökande och medsökande byts mot orderns färska paket. Har kunden valt medsökande och personen finns
 * kvar (samma index och namn, annars entydig exakt eller lös träff utan personnummerkrock) behålls valet med den
 * personens egna uppgifter. Är det minsta tvetydigt vem undertecknaren är lämnas dokumentet orört. Bara när personen
 * inte finns kvar alls skriver orderns huvudsökande under.
 * Namn och personnummer kommer alltid från samma person. invite_epost och invite_namn rörs inte.
 * Signerade dokument, andra dokumenttyper och dokument utan hittad order lämnas som de är.
 * Oförändrat resultat returneras som samma array, så sidan skriver bara när något ändrats.
 *
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function fullmakt_refresh_pending_parties(array $doc, ?callable $bundleLookup = null): array
{
    if (($doc['status'] ?? '') === 'signed' || fullmakt_doc_type($doc) !== 'ellevio') {
        return $doc;
    }
    $token = trim((string) ($doc['token'] ?? ''));
    if ($token === '') {
        return $doc;
    }
    try {
        $bundle = $bundleLookup !== null ? $bundleLookup($token) : fullmakt_lookup_party_bundle($token);
        if (!is_array($bundle)) {
            return $doc;
        }
        $huvud = fullmakt_snapshot_party(is_array($bundle['huvudsokande'] ?? null) ? $bundle['huvudsokande'] : []);
        if (!fullmakt_party_usable($huvud)) {
            return $doc;
        }
        $meds = fullmakt_med_parties(['parter' => ['medsokande' => $bundle['medsokande'] ?? []]]);

        $oldMeds = fullmakt_med_parties($doc);
        $oldIndex = (int) ($doc['medsokande_index'] ?? 0);
        $signer = trim((string) ($oldMeds[$oldIndex]['namn'] ?? ''));
        if ($signer === '') {
            $signer = trim((string) ($doc['namn'] ?? ''));
        }
        $found = null;
        $isMed = (string) ($doc['part'] ?? 'huvudsokande') === 'medsokande';
        if ($isMed) {
            $signerPnr = trim((string) ($oldMeds[$oldIndex]['personnummer'] ?? ''));
            if ($signerPnr === '' && fullmakt_same_person_any((string) ($doc['namn'] ?? ''), $signer)) {
                $signerPnr = trim((string) ($doc['personnummer'] ?? ''));
            }
            $match = fullmakt_find_party($signer, $signerPnr, $huvud, array_values($meds), $oldIndex);
            if ($match['kind'] === 'ambiguous') {
                return $doc; // vem som skriver under är inte säkert: byt aldrig undertecknare tyst
            }
            if ($match['kind'] === 'one' && $match['at'] >= 0) {
                $found = $match['at'];
            }
            // 'one' på huvudsökande eller 'none' (personen finns inte kvar): orderns huvudsökande skriver under.
        }

        $next = $doc;
        $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
        $parter['huvudsokande'] = $huvud;
        $parter['medsokande'] = $meds;
        $next['parter'] = $parter;
        if ($found !== null) {
            $next['part'] = 'medsokande';
            $next['medsokande_index'] = $found;
            $next['namn'] = $meds[$found]['namn'];
            // Samma person: ett tomt färskt personnummer (maskerat/tvetydigt) raderar inte ett giltigt på dokumentet.
            if (trim((string) $meds[$found]['personnummer']) === '') {
                $keep = '';
                if (fullmakt_same_person_any((string) ($doc['namn'] ?? ''), (string) $meds[$found]['namn'])) {
                    $keep = trim((string) ($doc['personnummer'] ?? ''));
                }
                if ($keep === '' && isset($oldMeds[$oldIndex]) && fullmakt_same_person_any((string) $oldMeds[$oldIndex]['namn'], (string) $meds[$found]['namn'])) {
                    $keep = trim((string) ($oldMeds[$oldIndex]['personnummer'] ?? ''));
                }
                $meds[$found]['personnummer'] = $keep;
                $next['parter']['medsokande'] = $meds;
            }
            $next['personnummer'] = $meds[$found]['personnummer'];
        } else {
            $next['part'] = 'huvudsokande';
            $next['medsokande_index'] = 0;
            // Samma person som förut: ett tomt färskt värde raderar inte telefon eller e-post på blanketten.
            // Entydig exakt eller lös träff utan personnummerkrock räknas som samma person.
            $sameMatch = fullmakt_find_party((string) ($doc['namn'] ?? ''), (string) ($doc['personnummer'] ?? ''), $huvud, array_values($meds));
            $samePerson = $sameMatch['kind'] === 'one' && $sameMatch['at'] === -1;
            if ($samePerson && trim((string) $huvud['personnummer']) === '' && trim((string) ($doc['personnummer'] ?? '')) !== '') {
                $huvud['personnummer'] = trim((string) $doc['personnummer']);
                $next['parter']['huvudsokande'] = $huvud;
            }
            $next['namn'] = $huvud['namn'];
            $next['personnummer'] = $huvud['personnummer'];
            foreach (['telefon', 'epost'] as $key) {
                if ($huvud[$key] !== '' || !$samePerson) {
                    $next[$key] = $huvud[$key];
                }
            }
            // Ny undertecknare: en annan persons adress ska aldrig ligga kvar. Samma person behåller gammalt värde
            // när det färska är tomt. anlaggningsadress/fastighet är gemensam och rörs inte här.
            foreach (['adress', 'postnummer', 'ort'] as $key) {
                if ($huvud[$key] !== '' || !$samePerson) {
                    $next[$key] = $huvud[$key];
                }
            }
        }
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'parter-uppdatering ' . $e->getMessage());
        }

        return $doc;
    }

    return json_encode($next) === json_encode($doc) ? $doc : $next;
}

function fullmakt_ensure_parties(array $doc, ?callable $medLookup = null): array
{
    $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
    $part = (string) ($doc['part'] ?? 'huvudsokande');
    if ($part !== 'medsokande') {
        if (trim((string) ($doc['invite_epost'] ?? '')) === '') {
            $doc['invite_epost'] = trim((string) ($doc['epost'] ?? ''));
        }
        if (trim((string) ($doc['invite_namn'] ?? '')) === '') {
            $doc['invite_namn'] = trim((string) ($doc['namn'] ?? ''));
        }
        $huvud = is_array($parter['huvudsokande'] ?? null) ? $parter['huvudsokande'] : [];
        if (!fullmakt_party_usable($huvud)) {
            $parter['huvudsokande'] = fullmakt_snapshot_party($doc);
        }
    }
    $doc['parter'] = $parter;
    if (!array_key_exists('medsokande', $parter)) {
        if ($medLookup === null) {
            $medLookup = 'fullmakt_lookup_med_parties';
        }
        $found = $medLookup((string) ($doc['token'] ?? ''));
        $clean = [];
        if (is_array($found)) {
            foreach ($found as $party) {
                if (!is_array($party)) {
                    continue;
                }
                $snap = fullmakt_snapshot_party($party);
                if (fullmakt_party_usable($snap)) {
                    $clean[] = $snap;
                }
            }
        }
        $parter['medsokande'] = $clean;
        $doc['parter'] = $parter;
    }
    if (trim((string) ($doc['part'] ?? '')) === '') {
        $doc['part'] = 'huvudsokande';
    }
    return fullmakt_sole_fill($doc);
}

/**
 * Kontaktägarens personnummer för en part vars namn bara är LÖST samma som ägarens (t.ex. order: «Mikael Lars
 * Testsson Vandeman», kontakt: «Mikael Vandeman»). Exakt namnträff hanteras av flow_contacts_sole_contact_owner_pnr.
 * Hellre inget än fel person: exakt EN lös ägare, med giltigt (omaskerat) personnummer, och ingen annan part
 * ($otherNames, utan den egna parten) som också kan vara ägaren (far och son) ger tomt.
 *
 * @param array<string, mixed> $contact
 * @param list<string> $otherNames namn på övriga parter i paketet
 * @param list<array{0: string, 1: string}> $otherPnrs [namn, personnummer] för övriga parter; har en annan part
 *        (annat namn än parten själv) redan kandidatens giltiga nummer fylls inget
 */
function fullmakt_contact_owner_pnr_loose(array $contact, string $name, array $otherNames, array $otherPnrs = []): string
{
    $name = trim($name);
    if ($name === '') {
        return '';
    }
    $hits = [];
    foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $ownerName = trim((string) ($owner['name'] ?? ''));
        if ($ownerName === '' || strcasecmp($ownerName, $name) === 0 || !fullmakt_same_person_loose($name, $ownerName)) {
            continue;
        }
        $hits[] = [$ownerName, (string) ($owner['personnummer'] ?? '')];
    }
    if (count($hits) !== 1) {
        return '';
    }
    [$ownerName, $raw] = $hits[0];
    if (!fullmakt_pnr_valid($raw)) {
        return '';
    }
    foreach ($otherNames as $other) {
        $other = trim((string) $other);
        if ($other === '' || strcasecmp($other, $name) === 0 || fullmakt_same_person_name($name, $other)) {
            continue; // den egna parten
        }
        if (fullmakt_names_may_match($other, $ownerName)) {
            return '';
        }
    }

    $digits = fullmakt_pnr_digits($raw);
    foreach ($otherPnrs as $pair) {
        $other = trim((string) ($pair[0] ?? ''));
        $otherPnr = (string) ($pair[1] ?? '');
        if ($other === '' || strcasecmp($other, $name) === 0 || fullmakt_same_person_name($name, $other)) {
            continue; // den egna parten
        }
        if (fullmakt_pnr_valid($otherPnr) && fullmakt_pnr_digits($otherPnr) === $digits) {
            return '';
        }
    }

    return function_exists('flow_contacts_sole_pnr_text') ? flow_contacts_sole_pnr_text($raw) : trim($raw);
}

/**
 * Fyller tomma partfält från kontaktens ägare. Redan ifyllda fält lämnas,
 * utom fastighetsbeteckning: den läses från kontakten när CONTACTS_SOLE är på.
 * Personnummer tas från samma person som namnet, aldrig från en annan ägare.
 * Signerat dokument och flaggan av lämnas orörda.
 *
 * @param array<string, mixed> $doc
 * @return array<string, mixed>
 */
function fullmakt_sole_fill(array $doc): array
{
    if (($doc['status'] ?? '') === 'signed') {
        return $doc;
    }
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole()) {
        return $doc;
    }
    fullmakt_load_flow();
    if (!function_exists('flow_contacts_sole_recipient') || !function_exists('flow_purchase_all') || !function_exists('flow_contacts_sole_recipient_contact')) {
        return $doc;
    }
    $token = trim((string) ($doc['token'] ?? ''));
    if ($token === '') {
        return $doc;
    }
    $order = null;
    try {
        foreach (flow_purchase_all() as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (trim((string) ($row['fullmakt_token'] ?? '')) !== $token) {
                continue;
            }
            $order = $row;
            break;
        }
    } catch (Throwable $e) {
        if (function_exists('fullmakt_log')) {
            fullmakt_log('error.log', 'kontakt ' . $e->getMessage());
        }

        return $doc;
    }
    if (!is_array($order)) {
        return $doc;
    }
    $contact = flow_contacts_sole_recipient_contact($order);
    if (!is_array($contact) || !function_exists('flow_contacts_sole_view_from_contact')) {
        return $doc;
    }
    $view = flow_contacts_sole_view_from_contact($contact);
    $rec = flow_contacts_sole_recipient($order);
    $fill = static function (array &$target, string $key, string $value): void {
        if (trim($value) === '' || trim((string) ($target[$key] ?? '')) !== '') {
            return;
        }
        $target[$key] = $value;
    };
    $contactFast = trim((string) ($contact['fastighetsbeteckning'] ?? ''));
    if ($contactFast === '') {
        $contactFast = trim((string) ($doc['fastighetsbeteckning'] ?? ''));
    }
    if ($contactFast === '') {
        $contactFast = trim((string) ($order['fastighetsbeteckning'] ?? ''));
    }
    if ($contactFast !== '') {
        $doc['fastighetsbeteckning'] = $contactFast;
    }
    if (trim((string) ($view['name'] ?? '')) !== '') {
        $fill($doc, 'namn', $rec['name']);
    }
    if (trim((string) ($view['email'] ?? '')) !== '') {
        $fill($doc, 'epost', $rec['email']);
    }
    if (trim((string) ($view['phone'] ?? '')) !== '') {
        $fill($doc, 'telefon', $rec['phone']);
    }
    if (trim((string) ($view['street'] ?? '')) !== '') {
        $fill($doc, 'adress', $rec['street']);
    }
    if (trim((string) ($view['postal'] ?? '')) !== '') {
        $fill($doc, 'postnummer', $rec['postal']);
    }
    if (trim((string) ($view['city'] ?? '')) !== '') {
        $fill($doc, 'ort', $rec['city']);
    }
    $inviteMail = trim((string) ($doc['epost'] ?? ''));
    if ($inviteMail !== '' && trim((string) ($doc['invite_epost'] ?? '')) === '') {
        $doc['invite_epost'] = $inviteMail;
    }
    $inviteName = trim((string) ($doc['namn'] ?? ''));
    if ($inviteName !== '' && trim((string) ($doc['invite_namn'] ?? '')) === '') {
        $doc['invite_namn'] = $inviteName;
    }
    $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
    $hadHuvud = is_array($parter['huvudsokande'] ?? null);
    $huvud = $hadHuvud ? $parter['huvudsokande'] : [];
    if (trim((string) ($view['name'] ?? '')) !== '') {
        $fill($huvud, 'namn', $rec['name']);
    }
    if (trim((string) ($view['email'] ?? '')) !== '') {
        $fill($huvud, 'epost', $rec['email']);
    }
    if (trim((string) ($view['phone'] ?? '')) !== '') {
        $fill($huvud, 'telefon', $rec['phone']);
    }
    if (trim((string) ($view['street'] ?? '')) !== '') {
        $fill($huvud, 'adress', $rec['street']);
    }
    if (trim((string) ($view['postal'] ?? '')) !== '') {
        $fill($huvud, 'postnummer', $rec['postal']);
    }
    if (trim((string) ($view['city'] ?? '')) !== '') {
        $fill($huvud, 'ort', $rec['city']);
    }
    $otherNames = [trim((string) ($huvud['namn'] ?? ''))];
    $otherPnrs = [[trim((string) ($huvud['namn'] ?? '')), trim((string) ($huvud['personnummer'] ?? ''))]];
    foreach (is_array($parter['medsokande'] ?? null) ? $parter['medsokande'] : [] as $medParty) {
        $otherNames[] = is_array($medParty) ? trim((string) ($medParty['namn'] ?? '')) : '';
        $otherPnrs[] = is_array($medParty) ? [trim((string) ($medParty['namn'] ?? '')), trim((string) ($medParty['personnummer'] ?? ''))] : ['', ''];
    }
    $otherNames = array_values(array_filter($otherNames, static fn (string $n): bool => $n !== ''));
    $pairPnr = static function (array &$target) use ($contact, $otherNames, $otherPnrs): void {
        $name = trim((string) ($target['namn'] ?? ''));
        if ($name === '' || !function_exists('flow_contacts_sole_contact_owner_pnr')) {
            return;
        }
        $pnr = flow_contacts_sole_contact_owner_pnr($contact, $name);
        if ($pnr !== '') {
            $target['personnummer'] = $pnr;
            return;
        }
        $current = trim((string) ($target['personnummer'] ?? ''));
        if (!fullmakt_pnr_valid($current)) {
            $loose = fullmakt_contact_owner_pnr_loose($contact, $name, $otherNames, $otherPnrs);
            // Ett maskerat/ofullständigt nummer skrivs bara över när dess synliga siffror stämmer med ägarens.
            if ($loose !== '' && ($current === '' || fullmakt_pnr_prefix_matches($current, $loose))) {
                $target['personnummer'] = $loose;
                return;
            }
        }
        if ($current === '') {
            return;
        }
        $currentKey = function_exists('flow_contacts_sole_pnr_key') ? flow_contacts_sole_pnr_key($current) : $current;
        if ($currentKey === '') {
            return;
        }
        foreach (is_array($contact['owners'] ?? null) ? $contact['owners'] : [] as $owner) {
            if (!is_array($owner)) {
                continue;
            }
            $ownerName = trim((string) ($owner['name'] ?? ''));
            if ($ownerName === '' || strcasecmp($ownerName, $name) === 0 || fullmakt_same_person_any($name, $ownerName)) {
                continue; // samma person (kort/långt namn): numret är partens eget
            }
            $other = function_exists('flow_contacts_sole_pnr_key')
                ? flow_contacts_sole_pnr_key((string) ($owner['personnummer'] ?? ''))
                : trim((string) ($owner['personnummer'] ?? ''));
            if ($other !== '' && $other === $currentKey) {
                $target['personnummer'] = '';
                return;
            }
        }
    };
    $pairPnr($doc);
    $pairPnr($huvud);
    if ($hadHuvud || $huvud !== []) {
        $parter['huvudsokande'] = $huvud;
    }
    $med = $parter['medsokande'] ?? null;
    if (is_array($med)) {
        foreach ($med as $i => $party) {
            if (!is_array($party)) {
                continue;
            }
            $name = trim((string) ($party['namn'] ?? ''));
            if ($name === '') {
                continue;
            }
            $match = null;
            foreach ($rec['owners'] as $owner) {
                if (!is_array($owner)) {
                    continue;
                }
                if (strcasecmp($name, trim((string) ($owner['name'] ?? ''))) === 0) {
                    $match = $owner;
                    break;
                }
            }
            if (!is_array($match)) {
                // Ingen exakt namnträff på mottagarens ägare: bara personnummer, via namnnyckel eller lös träff.
                $pairPnr($party);
                $med[$i] = $party;
                continue;
            }
            $fill($party, 'epost', (string) ($match['email'] ?? ''));
            $fill($party, 'telefon', (string) ($match['phone'] ?? ''));
            $fill($party, 'adress', (string) ($match['address'] ?? ''));
            $pairPnr($party);
            $med[$i] = $party;
        }
        $parter['medsokande'] = $med;
    }
    $doc['parter'] = $parter;

    return $doc;
}

function fullmakt_ellevio_sign_pnr_error(array $doc): string
{
    if (function_exists('fullmakt_doc_type') && fullmakt_doc_type($doc) !== 'ellevio') {
        return '';
    }
    if (!function_exists('fullmakt_doc_type') && (string) ($doc['type'] ?? '') !== 'ellevio') {
        return '';
    }
    if (trim((string) ($doc['personnummer'] ?? '')) !== '') {
        return '';
    }
    $part = (string) ($doc['part'] ?? 'huvudsokande');
    $index = (int) ($doc['medsokande_index'] ?? 0);
    $role = $part === 'medsokande' ? 'medsökande ' . (string) ($index + 1) : 'huvudsökande';

    return 'Saknas för fullmakt: personnummer för ' . $role . '.';
}

function fullmakt_apply_party(array $doc, string $which, int $index = 0): array
{
    if ($which === 'medsokande') {
        $list = fullmakt_med_parties($doc);
        if (!isset($list[$index])) {
            return $doc;
        }
        $party = $list[$index];
        $doc['medsokande_index'] = $index;
        $doc['part'] = 'medsokande';
    } else {
        $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
        $huvud = is_array($parter['huvudsokande'] ?? null) ? fullmakt_snapshot_party($parter['huvudsokande']) : [];
        if (!fullmakt_party_usable($huvud)) {
            return $doc;
        }
        $party = $huvud;
        $doc['part'] = 'huvudsokande';
    }
    // Bytet rör bara vem som skriver under. Adress, anläggning, fastighet,
    // order och bolag ligger kvar oavsett vem som väljs.
    $doc['namn'] = (string) ($party['namn'] ?? '');
    $doc['personnummer'] = (string) ($party['personnummer'] ?? '');
    return $doc;
}

function fullmakt_party_switch_html(array $doc): string
{
    $meds = fullmakt_med_parties($doc);
    if ($meds === []) {
        return '';
    }
    $part = (string) ($doc['part'] ?? 'huvudsokande');
    $onMed = $part === 'medsokande';
    $parter = is_array($doc['parter'] ?? null) ? $doc['parter'] : [];
    $huvud = is_array($parter['huvudsokande'] ?? null) ? fullmakt_snapshot_party($parter['huvudsokande']) : [];
    $huvudNamn = trim((string) ($huvud['namn'] ?? ''));
    $huvudUsable = fullmakt_party_usable($huvud);
    $index = (int) ($doc['medsokande_index'] ?? 0);
    if (!isset($meds[$index])) {
        $index = 0;
    }
    $active = $onMed ? $meds[$index] : $meds[0];
    $medNamn = trim((string) ($active['namn'] ?? ''));

    ob_start();
    ?>
<style>
.part-byte { border: 1px solid #0A84FF; }
.part-byte .part-now { margin: 0 0 8px; }
.part-byte .choices { display: grid; gap: 8px; margin: 0 0 12px; }
.part-byte .choices label { display: flex; gap: 8px; align-items: flex-start; }
.part-byte .primary { margin-top: 4px; }
.part-byte .ghost { display: block; width: 100%; margin-top: 8px; }
</style>
<section class="card part-byte" id="byt-till-medsokande">
    <h2>Vem står på fullmakten?</h2>
    <?php if ($onMed): ?>
        <p class="part-now">Blanketten står på medsökande <strong><?= e($medNamn) ?></strong>.</p>
        <?php if ($huvudUsable): ?>
        <p class="help">Bytet ändrar bara namn och personnummer. Adress, postnummer, ort, anläggnings-id och övriga uppgifter ligger kvar.</p>
        <form method="post" action="">
            <input type="hidden" name="action" value="byt-part">
            <input type="hidden" name="part" value="huvudsokande">
            <button type="submit" class="ghost">Byt tillbaka till huvudsökande<?= $huvudNamn !== '' ? ' ' . e($huvudNamn) : '' ?></button>
        </form>
        <?php endif; ?>
    <?php else: ?>
        <p class="part-now">Blanketten är ifylld med huvudsökande<?= $huvudNamn !== '' ? ' <strong>' . e($huvudNamn) . '</strong>' : '' ?>.</p>
        <?php if (count($meds) === 1): ?>
            <p class="help">Medsökande<?= $medNamn !== '' ? ' ' . e($medNamn) : '' ?> kan stå på elabonnemanget. Byt innan du signerar om den personen ska skriva under.</p>
        <?php else: ?>
            <p class="help">Välj vem som signerar innan du skriver under. Adress, anläggnings-id och övriga uppgifter ligger kvar.</p>
        <?php endif; ?>
        <form method="post" action="">
            <input type="hidden" name="action" value="byt-part">
            <input type="hidden" name="part" value="medsokande">
            <?php if (count($meds) === 1): ?>
                <input type="hidden" name="med_index" value="0">
                <button type="submit" class="primary" id="byt-medsokande">Byt till medsökande<?= $medNamn !== '' ? ' ' . e($medNamn) : '' ?></button>
            <?php else: ?>
                <div class="choices" role="radiogroup" aria-label="Medsökande">
                    <?php foreach ($meds as $i => $med): ?>
                        <label>
                            <input type="radio" name="med_index" value="<?= (int) $i ?>"<?= $i === 0 ? ' checked' : '' ?>>
                            <span><?= e(trim((string) ($med['namn'] ?? '')) !== '' ? (string) $med['namn'] : 'Medsökande ' . ((int) $i + 1)) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="primary" id="byt-medsokande">Byt till medsökande</button>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</section>
    <?php
    return (string) ob_get_clean();
}
