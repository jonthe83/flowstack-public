<?php

declare(strict_types=1);

/**
 * Vem-filter, personval, sök och sack-sökning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_reminder_company(array $row): string
{
    return flow_normalize_company($row['company'] ?? null) ?? flow_company_first();
}

function flow_reminder_person_id(array $row): ?string
{
    $raw = trim((string) ($row['person'] ?? ''));
    if ($raw === '') {
        return null;
    }
    $company = flow_reminder_company($row);
    $key = $company . "\0" . $raw;
    $cache = $GLOBALS['_FLOW_PERSON_ID_CACHE'] ?? null;
    if (is_array($cache) && array_key_exists($key, $cache)) {
        $hit = $cache[$key];

        return is_string($hit) ? $hit : null;
    }
    $person = flow_person_by_name($raw, $company);
    $id = null;
    if ($person) {
        $id = (string) $person['id'];
    } else {
        foreach (flow_people() as $one) {
            if (strcasecmp((string) $one['id'], $raw) === 0) {
                $id = (string) $one['id'];
                break;
            }
        }
        if ($id === null) {
            $id = $raw;
        }
    }
    if (!is_array($cache)) {
        $cache = [];
    }
    $cache[$key] = $id;
    $GLOBALS['_FLOW_PERSON_ID_CACHE'] = $cache;

    return $id;
}

function flow_reminder_who_is_all(string $who): bool
{
    return strcasecmp(trim($who), 'all') === 0;
}

function flow_reminder_who_all_requested(): bool
{
    $raw = flow_reminder_who_raw();
    return $raw !== null && flow_reminder_who_is_all($raw);
}

function flow_reminder_who_me_name(?string $company = null): ?string
{
    $person = function_exists('flow_who_me_person') ? flow_who_me_person() : flow_auth_user_person();
    $name = trim((string) ($person['name'] ?? ''));
    if ($name === '') {
        return null;
    }
    $company = flow_normalize_company($company) ?? flow_selected_company();
    return flow_resolve_person_name($name, $company);
}

/**
 * Mina-personen i Påminnelser. Samma identitet som Egna i Inkorg (flow_egna_person):
 * den inloggades e-postadress i personregistret. Okänd adress = okänd.
 * Bara Mina-räknaren, Mina-filtret och chippet. Förvald ansvarig vid nya påminnelser rörs inte.
 *
 * @return array<string, mixed>|null
 */
function flow_reminder_mina_person(): ?array
{
    if (function_exists('flow_egna_person')) {
        $person = flow_egna_person();
    } else {
        $person = function_exists('flow_who_me_person') ? flow_who_me_person() : null;
    }

    return is_array($person) && trim((string) ($person['name'] ?? '')) !== '' ? $person : null;
}

/** Mina-personens namn i bolaget, eller null när personen är okänd. */
function flow_reminder_mina_me_name(?string $company = null): ?string
{
    $person = flow_reminder_mina_person();
    if (!is_array($person)) {
        return null;
    }
    $company = flow_normalize_company($company) ?? flow_selected_company();

    return flow_resolve_person_name(trim((string) $person['name']), $company);
}

/** Sidor där ?who= betyder Påminnelsers personfilter (inköpssidan bär samma val). */
function flow_reminder_who_page(): bool
{
    $page = strtolower(trim((string) ($_GET['p'] ?? 'reminders')));
    return in_array($page, ['', 'reminders', 'reminder', 'purchase'], true);
}

/**
 * Öppnad från menyn: p=reminders utan något arbetsläge i adressen.
 * Då gäller förvalet (inloggad person) och ett sparat val glöms.
 */
function flow_reminder_menu_open(): bool
{
    $page = strtolower(trim((string) ($_GET['p'] ?? 'reminders')));
    if (!in_array($page, ['', 'reminders'], true) || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        return false;
    }
    foreach (['who', 'v', 'tag', 'q', 'open', 'n', 'flash', 'intent'] as $key) {
        if (array_key_exists($key, $_GET)) {
            return false;
        }
    }
    return true;
}

/** Hur länge ett sparat personval (t.ex. Alla) gäller utan att användas. Sedan gäller förvalet igen. */
const FLOW_REMINDER_WHO_TTL = 30 * 60;

function flow_reminder_who_save(string $company, ?string $raw): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    if ($raw === null || trim($raw) === '') {
        unset($_SESSION['flow_reminder_who'][$company]);
        return;
    }
    $_SESSION['flow_reminder_who'][$company] = ['who' => trim($raw), 'at' => time()];
}

/** Sparat val om det är färskt; äldre format (bara en sträng) och gamla val glöms. */
function flow_reminder_who_saved(string $company): ?string
{
    $saved = $_SESSION['flow_reminder_who'][$company] ?? null;
    if (!is_array($saved)) {
        if ($saved !== null) {
            unset($_SESSION['flow_reminder_who'][$company]);
        }
        return null;
    }
    $who = trim((string) ($saved['who'] ?? ''));
    $at = (int) ($saved['at'] ?? 0);
    if ($who === '' || $at <= 0 || time() - $at > FLOW_REMINDER_WHO_TTL) {
        unset($_SESSION['flow_reminder_who'][$company]);
        return null;
    }
    $_SESSION['flow_reminder_who'][$company]['at'] = time();
    return $who;
}

/**
 * Aktivt personval: ?who= först, annars valet som sparats i sessionen medan man arbetar
 * (bläddring, Visa fler, sök, tillbaka från en påminnelse). Menyn nollställer, och ett
 * sparat val glöms efter FLOW_REMINDER_WHO_TTL utan användning.
 * null = inget aktivt val, förvalet (inloggad person) gäller.
 */
function flow_reminder_who_raw(): ?string
{
    $company = flow_selected_company();
    $session = session_status() === PHP_SESSION_ACTIVE;
    $onPage = flow_reminder_who_page();
    $scope = $onPage ? mb_strtolower(trim((string) ($_GET['scope'] ?? ''))) : '';
    // scope=alla är hela listan. scope=mina är den inloggade, samma person som Inkorgens Egna.
    if ($scope === 'alla' || $scope === 'allas' || $scope === 'all') {
        flow_reminder_who_save($company, 'all');
        $GLOBALS['_FLOW_WHO_SRC'] = 'scope-alla';

        return 'all';
    }
    if ($scope === 'mina' || $scope === 'egna') {
        $me = flow_reminder_mina_me_name($company);
        if ($me === null || $me === '') {
            flow_reminder_who_save($company, 'all');
            $GLOBALS['_FLOW_WHO_SRC'] = 'scope-mina-unknown';

            return 'all';
        }
        flow_reminder_who_save($company, $me);
        $GLOBALS['_FLOW_WHO_SRC'] = 'scope-mina';

        return $me;
    }
    if ($onPage && array_key_exists('who', $_GET)) {
        $raw = trim((string) $_GET['who']);
        if ($raw === '') {
            // Tomt who= (bolagsbyte utan val som passar där) = förvalet gäller i det bolaget.
            flow_reminder_who_save($company, null);
            $GLOBALS['_FLOW_WHO_SRC'] = 'url-empty';
            return null;
        }
        if (function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($raw)) {
            flow_reminder_who_save($company, null);
            $GLOBALS['_FLOW_WHO_SRC'] = 'other-sam';
            return null;
        }
        $saved = $session ? flow_reminder_who_saved($company) : null;
        $me = flow_reminder_mina_me_name($company);
        $loginName = function_exists('flow_who_me_name') ? flow_who_me_name() : '';
        $minaName = trim((string) (flow_reminder_mina_person()['name'] ?? ''));
        $isMe = ($me !== null && strcasecmp($raw, $me) === 0)
            || ($loginName !== '' && strcasecmp($raw, $loginName) === 0)
            || ($minaName !== '' && strcasecmp($raw, $minaName) === 0);
        // Sök bär det valda namnet även när ws hunnit bli gammal (fliken har stått öppen).
        // Utan q gäller den gamla adressen inte: förvalet tar över.
        $searching = trim((string) ($_GET['q'] ?? '')) !== '';
        $fresh = (function_exists('flow_who_url_fresh') && flow_who_url_fresh()) || $searching;
        if ($isMe || $fresh || ($saved !== null && strcasecmp($saved, $raw) === 0)) {
            flow_reminder_who_save($company, $raw);
            $GLOBALS['_FLOW_WHO_SRC'] = $isMe ? 'url-me' : ($fresh ? 'url' : 'url+session');
            return $raw;
        }
        // Gammal adress (bokmärke, öppen flik, historik, hemskärm) med t.ex. who=all:
        // gäller inte längre, förvalet tar över.
        flow_reminder_who_save($company, null);
        $GLOBALS['_FLOW_WHO_SRC'] = 'url-stale-ignored';
        return null;
    }
    if (!$session) {
        $GLOBALS['_FLOW_WHO_SRC'] = 'default';
        return null;
    }
    if (flow_reminder_menu_open()) {
        flow_reminder_who_save($company, null);
        $GLOBALS['_FLOW_WHO_SRC'] = 'menu';
        return null;
    }
    $saved = flow_reminder_who_saved($company);
    if ($saved !== null && function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($saved)) {
        flow_reminder_who_save($company, null);
        $GLOBALS['_FLOW_WHO_SRC'] = 'other-sam';
        return null;
    }
    $GLOBALS['_FLOW_WHO_SRC'] = $saved !== null ? 'session' : 'default';
    return $saved;
}

/**
 * Personval som följer med vid byte Filial/Huvudkontor: Alla följer alltid med, en person
 * bara om hen finns i det andra bolaget. Annars null = det bolagets eget val/förval.
 */
function flow_reminder_who_for_company(string $company): ?string
{
    $raw = flow_reminder_who_raw();
    if ($raw === null) {
        return null;
    }
    if (flow_reminder_who_is_all($raw)) {
        return 'all';
    }
    if (function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($raw)) {
        return null;
    }
    $from = flow_resolve_person_name($raw, flow_selected_company()) ?? $raw;
    if (function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($from)) {
        return null;
    }
    $to = flow_resolve_person_name($from, $company);
    if ($to !== null && function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($to)) {
        return null;
    }
    return $to;
}

function flow_reminder_who_filter_sig(): string
{
    $session = '';
    if (isset($_SESSION['flow_reminder_who'])) {
        $encoded = json_encode($_SESSION['flow_reminder_who']);
        $session = is_string($encoded) ? $encoded : '';
    }
    $fp = function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '';
    $email = function_exists('flow_auth_user_email') ? (string) flow_auth_user_email() : '';
    $parts = [$fp, $email, $session];
    foreach (['who', 'ws', 'co', 'p', 'v', 'tag', 'q', 'open', 'n', 'flash', 'intent', 'scope'] as $key) {
        $parts[] = array_key_exists($key, $_GET) ? '1' . (string) $_GET[$key] : '0';
    }

    return implode("\0", $parts);
}

/** Samma personval under en request. Räknas om när adressen eller sessionen ändras. */
function flow_reminder_who_filter(): ?string
{
    $prior = flow_reminder_who_filter_sig();
    $memo = $GLOBALS['_FLOW_REMINDER_WHO_MEMO'] ?? null;
    if (is_array($memo) && ($memo['sig'] ?? null) === $prior && array_key_exists('who', $memo)) {
        return $memo['who'];
    }
    $who = flow_reminder_who_filter_compute();
    $GLOBALS['_FLOW_REMINDER_WHO_MEMO'] = [
        'sig' => flow_reminder_who_filter_sig(),
        'who' => $who,
    ];

    return $who;
}

/** Bara den inloggades egen person (adressen i personregistret) får släppa förvalet. */
function flow_reminder_default_who_allowed(?string $who): bool
{
    if ($who === null || $who === '') {
        return true;
    }
    $email = function_exists('flow_auth_identity_email') ? flow_auth_identity_email() : null;
    if (!is_string($email) || trim($email) === '') {
        return false;
    }
    $by = function_exists('flow_person_by_email') ? flow_person_by_email($email) : null;
    if (!is_array($by)) {
        return false;
    }
    $name = trim((string) ($by['name'] ?? ''));
    $id = trim((string) ($by['id'] ?? ''));

    return ($name !== '' && strcasecmp($who, $name) === 0)
        || ($id !== '' && strcasecmp($who, $id) === 0);
}

function flow_reminder_who_filter_compute(): ?string
{
    $raw = flow_reminder_who_raw();
    $src = (string) ($GLOBALS['_FLOW_WHO_SRC'] ?? '');
    if ($raw === null) {
        $who = null;
        if (function_exists('flow_filter_login_preset')) {
            $presetWho = flow_filter_login_preset()['who'] ?? null;
            if (is_string($presetWho) && $presetWho !== '') {
                $who = $presetWho;
            }
        }
        // Ingen koppling inloggning -> person ger null, alltså Alla. Ingen fråga.
        $who = $who ?? flow_reminder_mina_me_name();
        if (!flow_reminder_default_who_allowed($who)) {
            $who = null;
        }
        flow_reminder_who_diag($who, $src . '>default:' . (function_exists('flow_who_me_source') ? flow_who_me_source() : '?'));
        return $who;
    }
    $who = flow_reminder_who_is_all($raw) ? null : flow_resolve_person_name($raw, flow_selected_company());
    if ($who === null && $raw !== null && !flow_reminder_who_is_all($raw) && function_exists('flow_who_me_name')
        && strcasecmp(flow_who_me_name(), $raw) === 0) {
        $who = flow_who_me_name();
    }
    if ($who === null && $raw !== null && !flow_reminder_who_is_all($raw)) {
        $who = flow_reminder_mina_me_name(flow_selected_company());
    }
    $blocked = ($raw !== null && function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($raw))
        || ($who !== null && function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($who));
    if ($blocked) {
        flow_reminder_who_save(flow_selected_company(), null);
        $who = flow_reminder_mina_me_name();
        $src = 'other-sam';
    }
    flow_reminder_who_diag($who, $src);
    return $who;
}

function flow_reminder_who_diag(?string $who, string $src): void
{
    if (function_exists('flow_who_diag_note') && flow_reminder_who_page()) {
        flow_who_diag_note('reminders', $who, $src);
    }
}

/** Personen i bolaget, annars den enda träffen i hela personalen. */
function flow_reminder_person_record(string $name, ?string $company = null): ?array
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    if ($company !== null) {
        $hit = flow_person_by_name($name, $company);
        if (is_array($hit)) {
            return $hit;
        }
    }
    $hits = [];
    foreach (flow_people() as $row) {
        if (flow_person_alias_matches($row, $name) || strcasecmp((string) ($row['id'] ?? ''), $name) === 0) {
            $hits[] = $row;
        }
    }
    return count($hits) === 1 ? $hits[0] : null;
}

function flow_reminder_matches_who(array $row, ?string $who): bool
{
    if ($who === null || $who === '') {
        return true;
    }
    $company = flow_reminder_company($row);
    $wantKey = $company . "\0" . $who;
    $wantCache = $GLOBALS['_FLOW_WHO_WANT'] ?? null;
    if (!is_array($wantCache) || !array_key_exists($wantKey, $wantCache)) {
        if (!is_array($wantCache)) {
            $wantCache = [];
        }
        $wantCache[$wantKey] = flow_reminder_person_record($who, $company);
        $GLOBALS['_FLOW_WHO_WANT'] = $wantCache;
    }
    $wantPerson = $wantCache[$wantKey];
    if (!is_array($wantPerson)) {
        return false;
    }
    $want = (string) $wantPerson['name'];
    $aliases = function_exists('flow_person_aliases') ? flow_person_aliases($wantPerson) : [$want, (string) $wantPerson['id']];
    $personId = trim((string) ($row['person'] ?? ''));
    foreach ($aliases as $alias) {
        if ($personId !== '' && strcasecmp($personId, $alias) === 0) {
            return true;
        }
    }
    if (in_array($want, flow_assignees_from_row($row), true)) {
        return true;
    }
    $parts = [];
    if (is_array($row['assignees'] ?? null)) {
        foreach ($row['assignees'] as $part) {
            if (is_string($part) && trim($part) !== '') {
                $parts[] = trim($part);
            }
        }
    }
    $blob = trim((string) ($row['assignee'] ?? ''));
    if ($blob !== '') {
        foreach (preg_split('/\s*,\s*/', $blob) ?: [] as $part) {
            if (trim((string) $part) !== '') {
                $parts[] = trim((string) $part);
            }
        }
    }
    foreach ($parts as $part) {
        foreach ($aliases as $alias) {
            if (strcasecmp($part, $alias) === 0) {
                return true;
            }
        }
    }

    return false;
}

function flow_filter_reminders_scope(array $rows, ?string $company = null, ?string $who = null): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    if ($who !== null) {
        $person = flow_reminder_person_record($who, $company);
        $who = is_array($person) ? (string) ($person['name'] ?? '') : '';
        if ($who === '') {
            return [];
        }
    } else {
        $who = flow_reminder_who_filter();
    }
    return array_values(array_filter(
        $rows,
        static function (array $row) use ($company, $who): bool {
            if (flow_reminder_company($row) !== $company) {
                return false;
            }
            return flow_reminder_matches_who($row, $who);
        }
    ));
}

/**
 * Personvalen för det valda bolaget. Andra kontorets personal visas inte.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<string>
 */
function flow_reminder_who_options(string $company, array $rows): array
{
    unset($rows);
    $company = flow_normalize_company($company) ?? flow_selected_company();

    return flow_company_names($company);
}

/**
 * Antal per person med samma vy, tagg, sök och exakta personmatchning som listan.
 * Nyckeln all är hela bolaget. En person kan inte bli fler än all.
 *
 * @param list<array<string, mixed>> $rows
 * @return array<string, int>
 */
function flow_reminder_who_counts(array $rows, string $company, string $view, string|array|null $tag, string $query): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $companyRows = [];
    foreach ($rows as $row) {
        if (is_array($row) && flow_reminder_company($row) === $company) {
            $companyRows[] = $row;
        }
    }
    $started = microtime(true);
    // Samma predikat som förr (person, sedan vy/tagg/sök). Vyfiltret är oberoende av person,
    // så ett svep räcker och varje person räknas på den redan filtrerade mängden.
    $matched = flow_filter_reminders($companyRows, $view, $tag, $query);
    $out = ['all' => count($matched)];
    $names = flow_reminder_who_options($company, $companyRows);
    foreach ($names as $name) {
        $out[$name] = 0;
    }
    if ($names !== []) {
        foreach ($matched as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($names as $name) {
                if (flow_reminder_matches_who($row, $name)) {
                    $out[$name]++;
                }
            }
        }
    }
    flow_reminder_list_diag_note('who', microtime(true) - $started, count($matched));

    return $out;
}

/**
 * Raderna i $all som inte ingår i $scoped. Egna träffar är redan filtrerade och gav inga träffar,
 * så fallbacken behöver bara gå igenom resten. Filtret är per rad, så resultatet blir detsamma.
 *
 * @return list<mixed>
 */
function flow_reminder_rows_outside_scope(array $all, array $scoped): array
{
    $ids = [];
    foreach ($scoped as $row) {
        if (is_array($row) && isset($row['id'])) {
            $ids[(int) $row['id']] = true;
        }
    }

    return array_values(array_filter(
        $all,
        static fn ($r): bool => !is_array($r) || !isset($r['id']) || !isset($ids[(int) $r['id']])
    ));
}

/** Sökträffar bland alla personer i valt bolag (används när de egna saknar träff). */
function flow_reminder_search_fallback(array $rows, string $view, string|array|null $tag, string $search, ?string $company = null): array
{
    if (trim($search) === '') {
        return [];
    }
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $rows = array_values(array_filter($rows, static fn ($r): bool => is_array($r) && flow_reminder_company($r) === $company));
    return flow_filter_reminders($rows, $view, $tag, $search);
}

function flow_search_reminder_names(FlowStore $store, string $query, ?string $company = null): array
{
    $query = trim($query);
    $len = function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') : strlen($query);
    if ($len < 3) {
        return [];
    }
    $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $hits = [];
    foreach ($store->listReminders(true) as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (flow_reminder_company($row) !== $company) {
            continue;
        }
        $name = flow_reminder_shown_customer($row)['name'];
        if ($name === '') {
            continue;
        }
        $hay = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        if (!str_contains($hay, $needle)) {
            continue;
        }
        $shownHit = flow_reminder_shown_customer($row);
        if (!function_exists('flow_contacts_sole') || !flow_contacts_sole()) {
            $hits[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => $name,
                'email' => $shownHit['email'],
                'phone' => $shownHit['phone'],
                'address' => (string) ($shownHit['display'] ?? ''),
                'notes' => flow_reminder_display_note($row),
            ];
            continue;
        }
        $linked = function_exists('flow_reminder_linked_contact') ? flow_reminder_linked_contact($row) : null;
        $placeholder = is_array($linked) && function_exists('flow_adress_region_placeholder_kind') && flow_adress_region_placeholder_kind(
            (string) ($linked['postal_code'] ?? ''),
            (string) ($linked['city'] ?? ''),
            (string) ($linked['street'] ?? ''),
            $linked
        ) !== '';
        if ($placeholder) {
            $label = flow_reminder_placeholder_sheet_address($row);
            $hits[] = [
                'id' => (int) ($row['id'] ?? 0),
                'contact_id' => trim((string) ($row['contact_id'] ?? '')),
                'name' => $name,
                'email' => $shownHit['email'],
                'phone' => $shownHit['phone'],
                'address' => $label,
                'postal' => '',
                'city' => '',
                'display' => $label,
                'notes' => flow_reminder_display_note($row),
            ];
            continue;
        }
        $hitStreet = (string) ($shownHit['street'] ?? '');
        $hitPostal = (string) ($shownHit['postal'] ?? '');
        $hitCity = (string) ($shownHit['city'] ?? '');
        $hitDisplay = (string) ($shownHit['display'] ?? '');
        if ($hitStreet === '' && function_exists('flow_adress_region_pair_kind') && flow_adress_region_pair_kind($hitPostal, $hitCity) !== '') {
            $hitPostal = '';
            $hitCity = '';
            $hitDisplay = '';
        }
        $hits[] = [
            'id' => (int) ($row['id'] ?? 0),
            'contact_id' => trim((string) ($row['contact_id'] ?? '')),
            'name' => $name,
            'email' => $shownHit['email'],
            'phone' => $shownHit['phone'],
            'address' => $hitStreet,
            'postal' => $hitPostal,
            'city' => $hitCity,
            'display' => $hitDisplay,
            'notes' => flow_reminder_display_note($row),
        ];
    }
    // #1344: kontakter utan påminnelse (och utan adress) föreslås också, och kopplas via contact_id.
    foreach (flow_booking_name_contact_hits($store, $query, $company, $hits) as $hit) {
        $hits[] = $hit;
    }
    usort($hits, static function (array $a, array $b): int {
        $cmp = strcasecmp((string) $a['name'], (string) $b['name']);
        return $cmp !== 0 ? $cmp : ((int) $a['id'] <=> (int) $b['id']);
    });
    return $hits;
}

/**
 * Kontaktträffar till bokningsformulärets namnförslag (även när kontakter inte är ensam källa). SQL-sidan som kontaktsidan använder,
 * en sida om högst $limit rader hos aktuell kund. Kontakter som redan finns som påminnelseträff (samma contact_id) hoppas över.
 *
 * @param list<array<string, mixed>> $have
 * @return list<array<string, mixed>>
 */
function flow_booking_name_contact_hits(FlowStore $store, string $query, string $company, array $have, int $limit = 8): array
{
    if (!function_exists('flow_kontakter_list_ready_store') || !function_exists('flow_kontakt_fold_text')
        || !function_exists('flow_contacts_sole_view_from_contact')) {
        return [];
    }
    $seen = [];
    foreach ($have as $h) {
        if (($h['contact_id'] ?? '') !== '') {
            $seen[(string) $h['contact_id']] = true;
        }
    }
    $out = [];
    try {
        // SQL-sida direkt (namn/e-post/adress hos aktuell kund). Aldrig flow_kontakter_load(): hela registret per tangenttryck.
        $sql = flow_kontakter_list_ready_store();
        if (!$sql instanceof FlowPdoContactStore) {
            return [];
        }
        $rows = $sql->page(flow_kontakt_fold_text($query), 'alla', $company, $limit, !flow_kontakter_sql_is_sole_source())['rows'];
    } catch (Throwable) {
        return []; // kontaktlagret nere: bara kontaktträffarna faller bort, påminnelseträffarna påverkas inte
    }
    foreach ($rows as $id => $contact) {
        $id = (string) $id;
        if (!is_array($contact) || isset($seen[$id])) {
            continue;
        }
        $view = flow_contacts_sole_view_from_contact($contact);
        $name = trim((string) ($view['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $street = trim((string) ($view['street'] ?? ''));
        $out[] = [
            'id' => 0,
            'contact_id' => $id,
            'name' => $name,
            'email' => (string) ($view['email'] ?? ''),
            'phone' => (string) ($view['phone'] ?? ''),
            'address' => $street !== '' ? $street : (string) ($view['display'] ?? ''),
            'postal' => (string) ($view['postal'] ?? ''),
            'city' => (string) ($view['city'] ?? ''),
            'display' => (string) ($view['display'] ?? ''),
            'notes' => '',
        ];
    }

    return $out;
}

/**
 * Autocomplete for sack pickup: match name or address (≥3 chars).
 *
 * @return list<array{id:int,name:string,phone:string,address:string,street:string,city:string,label:string}>
 */
function flow_search_reminders_for_sack(FlowStore $store, string $query, ?string $company = null, int $limit = 12): array
{
    $query = trim($query);
    $len = function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') : strlen($query);
    if ($len < 3) {
        return [];
    }
    $needle = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $limit = max(1, min(30, $limit));
    $hits = [];
    $seen = [];
    // Bolagets påminnelser först, sedan kontakterna i ett svep per 200 rader (i stället för en fråga per träff).
    $rows = [];
    foreach ($store->listReminders(true) as $row) {
        if (is_array($row) && flow_reminder_company($row) === $company) {
            $rows[] = $row;
        }
    }
    if (function_exists('flow_reminder_preload_contacts')) {
        foreach (array_chunk($rows, 200) as $chunk) {
            flow_reminder_preload_contacts($chunk);
        }
    }
    foreach ($rows as $row) {
        $view = flow_reminder_shown_customer($row);
        $name = $view['name'];
        $address = $view['display'] !== '' ? $view['display'] : flow_reminder_address_source($row);
        if ($name === '' && $address === '') {
            continue;
        }
        $hay = function_exists('mb_strtolower')
            ? mb_strtolower($name . ' ' . $address, 'UTF-8')
            : strtolower($name . ' ' . $address);
        if (!str_contains($hay, $needle)) {
            continue;
        }
        $street = $view['street'] !== '' ? $view['street'] : ($address !== '' ? flow_reminder_street($address) : '');
        $city = $view['city'];
        $key = function_exists('mb_strtolower')
            ? mb_strtolower($name . '|' . $street . '|' . $city, 'UTF-8')
            : strtolower($name . '|' . $street . '|' . $city);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $labelParts = array_values(array_filter([$name, $street !== '' ? $street : $address, $city], static fn(string $p): bool => $p !== ''));
        $hits[] = [
            'id' => (int) ($row['id'] ?? 0),
            'name' => $name,
            'phone' => $view['phone'],
            'address' => $address,
            'street' => $street !== '' ? $street : $address,
            'city' => $city,
            'label' => implode(' · ', $labelParts),
        ];
        if (count($hits) >= $limit) {
            break;
        }
    }
    usort($hits, static function (array $a, array $b): int {
        $cmp = strcasecmp((string) $a['name'], (string) $b['name']);
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcasecmp((string) $a['street'], (string) $b['street']);
        return $cmp !== 0 ? $cmp : ((int) $a['id'] <=> (int) $b['id']);
    });
    return $hits;
}
