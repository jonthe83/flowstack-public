<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/tenant_config.php';
/** Kundens egna katalogdata (krok `catalog`): bolag, personer, alias, admin-id. Kund utan katalog eller nyckel: null. */
function flow_customer_catalog(string $key): mixed
{
    if (!function_exists('flow_ext')) {
        return null;
    }
    $catalog = flow_ext('catalog');
    $value = is_array($catalog) ? ($catalog[$key] ?? null) : null;

    return is_callable($value) ? $value() : $value;
}

/** Kundens standardbolag (id => fält). Kärnan har inga: bara kunder med bolag i sin katalog har standardvärden. */
function flow_default_companies(): array
{
    $rows = flow_customer_catalog('companies');
    if (is_array($rows) && $rows !== []) {
        return $rows;
    }

    return ['hq' => ['label' => 'Huvudkontor']];
}

/** Kunden har config som källa (tenant 1). Andra kunder har bara sina egna rader i SQL, aldrig config eller standardvärden. */
function flow_people_config_is_source(): bool
{
    return flow_tenant_config_tenant() === 1;
}

/**
 * Bolagen. Samma mönster som flow_people(): config först, demovärden som standard.
 * Valfria fält i config: contact_email (annars kontakt@domän), sender_email (sydliga
 * säljaren, standard saljare.syd@domän), web (annars www.domän), calc_domain (kalkylformulärets värd).
 */
function flow_company_catalog(): array
{
    $sql = flow_tenant_config_load()['companies'] ?? [];
    if (!flow_people_config_is_source()) {
        return flow_company_catalog_own($sql);
    }
    if ($sql !== []) {
        return flow_company_catalog_build($sql);
    }
    return flow_company_catalog_build(function_exists('flow_config') ? (flow_config()['companies'] ?? null) : null);
}

/**
 * Bolagen för en kund utan standardvärden: bara de egna raderna, aldrig kund 1:s bolag.
 *
 * @param mixed $raw bolag => fält => värde
 * @return array<string, array<string, string>>
 */
function flow_company_catalog_own(mixed $raw): array
{
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $id => $row) {
        if (!is_string($id) || preg_match('/^[a-z0-9_-]{1,32}$/', $id) !== 1 || !is_array($row)) {
            continue;
        }
        $label = is_string($row['label'] ?? null) && trim($row['label']) !== '' ? trim($row['label']) : $id;
        $out[$id] = ['id' => $id, 'label' => $label, 'domain' => '', 'mail_name' => $label];
    }

    return flow_company_catalog_overlay($out, $raw);
}

/**
 * Demovärdena med bolagsfält från SQL eller config lagda ovanpå fält för fält.
 *
 * @param mixed $raw bolag => fält => värde
 * @return array<string, array<string, string>>
 */
function flow_company_catalog_build(mixed $raw): array
{
    return flow_company_catalog_overlay(flow_default_companies(), $raw);
}

/**
 * Lägger fälten i $raw ovanpå $out för de bolag som redan finns i $out.
 *
 * @param array<string, array<string, string>> $out
 * @return array<string, array<string, string>>
 */
function flow_company_catalog_overlay(array $out, mixed $raw): array
{
    if (!is_array($raw)) {
        return $out;
    }
    foreach ($raw as $id => $row) {
        if (!is_string($id) || !isset($out[$id]) || !is_array($row)) {
            continue;
        }
        foreach ($row as $key => $value) {
            $value = is_string($value) ? trim($value) : '';
            if ($value !== '' && is_string($key) && $key !== 'id') {
                // Adress- och domänfält jämförs med gemener i inkorgen.
                $out[$id][$key] = in_array($key, ['domain', 'contact_email', 'sender_email', 'web', 'calc_domain', 'signer_email', 'alp_signed_copy_to', 'campaign_sender', 'campaign_senders', 'quote_sender_sol', 'quote_sender_batteri', 'quote_sender_laddbox'], true)
                    ? strtolower($value) : $value;
            }
        }
    }
    return $out;
}

/** Ett fält ur bolagskatalogen. Okänt bolag blir Huvudkontor. */
function flow_company_field(?string $company, string $field): string
{
    $cat = flow_company_catalog();
    // Okänt bolag blir kundens första bolag (kund 1: Huvudkontor). Kund utan bolag: tomt.
    $first = (string) (array_key_first($cat) ?? '');
    $row = $cat[flow_normalize_company($company) ?? $first] ?? ($cat[$first] ?? []);
    return (string) ($row[$field] ?? '');
}

/**
 * Bolagsinställning ur katalogen, exakt för bolaget: okänt bolag eller saknat fält ger '' (till skillnad från
 * flow_company_field som faller tillbaka på kundens första bolag). Sätts i kundens katalog (companies) eller i config.
 */
function flow_company_setting(mixed $company, string $field): string
{
    $id = flow_normalize_company($company);
    if ($id === null) {
        return '';
    }
    $row = flow_company_catalog()[$id] ?? null;

    return is_array($row) ? trim((string) ($row[$field] ?? '')) : '';
}

/** Bolagsinställning som av/på: 1, true, ja eller on är på. */
function flow_company_flag(mixed $company, string $field): bool
{
    return in_array(strtolower(flow_company_setting($company, $field)), ['1', 'true', 'ja', 'on', 'yes'], true);
}

/** Bolaget beställer aldrig ordrar hos leverantör (katalogfältet no_purchase). Filial (BRANCH). */
function flow_company_no_purchase(mixed $company): bool
{
    return flow_company_flag($company, 'no_purchase');
}

/** Bolagets föranmälan görs med ALP-blanketten och aldrig av AgentApi (katalogfältet foranmalan_via = alp). */
function flow_company_foranmalan_alp(mixed $company): bool
{
    return strtolower(flow_company_setting($company, 'foranmalan_via')) === 'alp';
}

/** «Demo Energi Huvudkontor». Avsändarnamn och signatur. */
function flow_company_name(?string $company): string
{
    return flow_company_field($company, 'mail_name');
}

/** Bolagets gemensamma avsändare (kontakt@). */
function flow_company_contact_email(?string $company): string
{
    $set = flow_company_field($company, 'contact_email');
    $domain = flow_company_field($company, 'domain');

    return $set !== '' ? $set : ($domain === '' ? '' : 'kontakt@' . $domain);
}

/** Bolagets domän, till exempel company.example.com. */
function flow_company_domain(?string $company): string
{
    return flow_company_field($company, 'domain');
}

/** Webbadress utan https://, till exempel www.company.example.com. */
function flow_company_web(?string $company): string
{
    $set = flow_company_field($company, 'web');
    $domain = flow_company_field($company, 'domain');

    return $set !== '' ? $set : ($domain === '' ? '' : 'www.' . $domain);
}

/** Kalkylformulärets värd (kalkyl.company.example.com). */
function flow_company_calc_domain(?string $company = null): string
{
    $set = flow_company_field($company, 'calc_domain');
    $domain = flow_company_field($company, 'domain');

    return $set !== '' ? $set : ($domain === '' ? '' : 'kalkyl.' . $domain);
}

/** Sydliga säljarens adress. Utan argument: kundens säljarbolag (katalogen `sender_company`), annars kundens första bolag. */
function flow_company_sender_email(?string $company = null): string
{
    if ($company === null && func_num_args() === 0) {
        $sender = flow_customer_catalog('sender_company');
        $company = is_string($sender) && $sender !== '' ? $sender : null;
    }
    $set = flow_company_field($company, 'sender_email');
    $domain = flow_company_field($company, 'domain');

    return $set !== '' ? $set : ($domain === '' ? '' : 'saljare.syd@' . $domain);
}

/**
 * Valfritt bolagsfält med eget standardvärde (demovärdet). Fält utöver katalogens:
 * legal_name, org_nr, address, postal_code, city, phone (installatörsblocket i fullmakten),
 * signer_name, signer_phone, signer_email (säljarsignatur i offert, kampanj och fullmakt),
 * sack_signature_fallback (namn och mobil i säckhämtningens signatur),
 * campaign_sender (solkampanjens avsändare), quote_sender_sol/_batteri/_laddbox (offertavsändare).
 * Organisationsuppgifter (valfria, fria text, ingen standard): org_nr, vat_nr (momsnummer, ex. SE559442649501),
 * address, postal_code och city (postadressen). campaign_senders: kommaseparerade massutskicksavsändare, se
 * flow_company_campaign_senders(). Fälten finns i config.example.php.
 */
function flow_company_value(?string $company, string $field, string $default): string
{
    $set = flow_company_field($company, $field);
    return $set !== '' ? $set : $default;
}

/**
 * Bolagets valbara avsändare i massutskick (companies.<bolag>.campaign_senders, kommaseparerad sträng).
 * Unika, gemener och giltiga adresser. campaign_sender står först när den är giltig och satt (även om den saknas i
 * listan). Saknas campaign_senders eller är den tom: tom lista, aldrig en implicit lista av contact_email eller personer.
 *
 * @return list<string>
 */
function flow_company_campaign_senders(?string $company = null): array
{
    $raw = flow_company_field($company, 'campaign_senders');
    if (trim($raw) === '') {
        return [];
    }
    $list = [];
    foreach (explode(',', $raw) as $part) {
        $email = strtolower(trim($part));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !in_array($email, $list, true)) {
            $list[] = $email;
        }
    }
    if ($list === []) {
        return [];
    }
    $first = strtolower(trim(flow_company_field($company, 'campaign_sender')));
    if ($first !== '' && filter_var($first, FILTER_VALIDATE_EMAIL) !== false) {
        $list = array_values(array_unique(array_merge([$first], $list)));
    }

    return $list;
}

/** Kundens standardvärde för ett bolagsfält (katalogen `company_defaults`: fält => värde). Kund utan katalog: tomt. */
function flow_company_default(string $field): string
{
    $rows = flow_customer_catalog('company_defaults');

    return is_array($rows) && is_string($rows[$field] ?? null) ? $rows[$field] : '';
}

/** Säljarsignaturen i offert-, kampanj- och inkorgsmallar. @return array{name:string,phone:string,email:string} */
function flow_company_signer(?string $company = null): array
{
    return [
        'name' => flow_company_value($company, 'signer_name', flow_company_default('signer_name')),
        'phone' => flow_company_value($company, 'signer_phone', flow_company_default('signer_phone')),
        'email' => flow_company_value($company, 'signer_email', flow_company_default('signer_email')),
    ];
}

/** Namn och mobil i säcksignaturen. people och auth_users har inget telefonfält. */
function flow_sack_signature_who(?string $company = null): string
{
    $set = trim(flow_company_value($company, 'sack_signature_fallback', ''));
    if ($set !== '') {
        return $set;
    }
    $signer = flow_company_signer($company);
    $digits = preg_replace('/\D+/', '', $signer['phone']) ?? '';

    return trim($signer['name'] . ($digits !== '' ? ' ' . $digits : ''));
}

/** Offertavsändare per produkt (sol, batteri, laddbox). Annars tom. */
function flow_company_quote_sender(string $offer, ?string $company = null): string
{
    if (!in_array($offer, ['sol', 'batteri', 'laddbox'], true)) {
        return '';
    }

    return flow_company_value($company, 'quote_sender_' . $offer, flow_company_default('quote_sender_' . $offer));
}

/** Solkampanjens avsändaradress. */
function flow_company_campaign_sender(?string $company = null): string
{
    return flow_company_value($company, 'campaign_sender', flow_company_default('campaign_sender'));
}

/** Alla bolagsdomäner. */
function flow_company_domains(): array
{
    return array_values(array_filter(array_map(static fn (array $r): string => (string) $r['domain'], flow_company_catalog()), static fn (string $d): bool => $d !== ''));
}

/** Plattformens egen domän. SQL (tenant_settings), annars config `platform_domain` (app.example.com), annars demovärdet. */
function flow_platform_domain(): string
{
    $sql = flow_tenant_config_load()['settings']['platform_domain'] ?? null;
    return flow_platform_domain_clean($sql ?? (function_exists('flow_config') ? (flow_config()['platform_domain'] ?? null) : null));
}

function flow_platform_domain_clean(mixed $raw): string
{
    $raw = is_string($raw) ? strtolower(trim($raw)) : '';
    return $raw !== '' && !str_contains($raw, '@') && !str_contains($raw, '/') ? $raw : 'flowstack.example.test';
}

/** Interna domäner: bolagsdomänerna och plattformsdomänen. */
function flow_internal_domains(): array
{
    return array_values(array_unique(array_merge(flow_company_domains(), [flow_platform_domain()])));
}

/** Kundens standardpersoner. Kärnan har inga: bara kunder med personer i sin katalog har standardvärden. */
function flow_default_people(): array
{
    $rows = flow_customer_catalog('people');

    return is_array($rows) ? $rows : [];
}

function flow_normalize_person_email(?string $email): ?string
{
    $email = flow_norm_email((string) $email);
    if ($email === '' || !str_contains($email, '@')) {
        return null;
    }
    return $email;
}

function flow_normalize_company(mixed $raw): ?string
{
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) $raw), 'UTF-8')
        : strtolower(trim((string) $raw));
    if ($raw === '') {
        return null;
    }
    $raw = strtr($raw, ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    // Kundens äldre namn för sina bolag (kund 1: flow, branch) ur katalogen. Andra kunder har inga alias.
    $aliases = flow_customer_catalog('company_aliases');
    if (is_array($aliases) && isset($aliases[$raw]) && is_string($aliases[$raw])) {
        return $aliases[$raw];
    }
    // Kundens egna bolag-id (companies). Kund 1: standardbolagen ur katalogen (hq, branch), utan att kräva
    // app_settings.php (smala vägar laddar bara people.php). Allt annat är okänt.
    if (preg_match('/^[a-z0-9_-]{1,32}$/', $raw) !== 1) {
        return null;
    }
    if (!function_exists('flow_tenant_param') || flow_tenant_param() === 1) {
        return isset(flow_default_companies()[$raw]) ? $raw : null;
    }

    return function_exists('flow_app_company_catalog') && isset(flow_app_company_catalog()[$raw]) ? $raw : null;
}

/**
 * Kundens bolag, id => etikett, i bolagsväljarens ordning. Kund 1: standardbolagen ur kundkatalogen. Kund utan bolag: tomt.
 *
 * @return array<string, string>
 */
function flow_company_labels(): array
{
    if (function_exists('flow_app_company_catalog')) {
        return flow_app_company_catalog();
    }
    $out = [];
    foreach (flow_default_companies() as $id => $fields) {
        $out[(string) $id] = (string) ($fields['label'] ?? $id);
    }

    return $out;
}

/**
 * Etiketten för ett bolag i gränssnittet: kundens egen etikett (kund 1 som förut), tomt när id:t inte är kundens bolag
 * (då visas inget bolagsnamn).
 */
function flow_company_label_for_ui(string $id): string
{
    // Kund 1:s etiketter (Huvudkontor, Filial) kommer ur kundens katalog (kunder/flow/bolag_personer.php), inte ur kärnan.
    return flow_company_labels()[$id] ?? '';
}

/** @return list<string> Kundens bolag-id i väljarens ordning. */
function flow_company_ids(): array
{
    return array_map('strval', array_keys(flow_company_labels()));
}

/**
 * Bolagen som inkorgen, kontakterna och Ordrar läser per bolag. Kund 1 får alltid Flows två i samma ordning som
 * förut, även när kundkoden inte är laddad (samma skäl som flow_inkorg_known_boxes). Övriga kunder får sina egna.
 * shortcut: kund 1:s två id är hårdkodade för bakåtkompatibilitet, ta bort när kund 1:s bolag ligger i companies.
 *
 * @return list<string>
 */
function flow_company_scan_ids(): array
{
    if (!function_exists('flow_tenant_param') || flow_tenant_param() === 1) {
        return ['hq', 'branch'];
    }

    return flow_company_ids();
}

/**
 * Bolag för ett indatavärde. Kund 1: branch annars hq, som förut. Andra kunder: värdet om det är kundens bolag,
 * annars kundens första bolag.
 */
function flow_company_pick(mixed $raw): string
{
    $raw = is_string($raw) ? $raw : '';
    if (!function_exists('flow_tenant_param') || flow_tenant_param() === 1) {
        return in_array($raw, ['branch'], true) ? 'branch' : 'hq';
    }
    $ids = flow_company_scan_ids();

    return in_array($raw, $ids, true) ? $raw : ($ids[0] ?? '');
}

/** Standardbolaget när ingen annan uppgift finns: kund 1 hq (som förut), andra kunder sitt första bolag. */
function flow_company_fallback(): string
{
    return flow_company_scan_ids()[0] ?? '';
}

/** Kundens första bolag: det som tomt eller okänt bolag räknas som. Kund utan bolag: tomt. */
function flow_company_first(): string
{
    return flow_company_ids()[0] ?? '';
}

/** Sant när $company är ett av kundens bolag-id. */
function flow_company_is(mixed $company): bool
{
    return is_string($company) && in_array($company, flow_company_ids(), true);
}

/** Det andra kontoret för ett bolag (första id som inte är $company), eller tomt när kunden bara har ett. */
function flow_company_other(string $company): string
{
    foreach (flow_company_ids() as $id) {
        if ($id !== $company) {
            return $id;
        }
    }

    return '';
}

/**
 * Bolag-id som hör ihop med $company i SQL-matchning: bolaget självt plus kundens äldre id (katalogen `company_legacy_ids`).
 *
 * @return list<string>
 */
function flow_company_match_ids(string $company): array
{
    $legacy = flow_customer_catalog('company_legacy_ids');
    $extra = is_array($legacy) && is_array($legacy[$company] ?? null) ? $legacy[$company] : [];

    return array_values(array_unique(array_merge([$company], array_map('strval', $extra))));
}

/** Kundens text för bolagets bokning i vunnen-texten (katalogen `company_booking_bits`), eller tomt. */
function flow_company_booking_bit(string $company): string
{
    $bits = flow_customer_catalog('company_booking_bits');

    return is_array($bits) && is_string($bits[$company] ?? null) ? $bits[$company] : '';
}

function flow_normalize_job_key(mixed $raw): ?string
{
    $raw = function_exists('mb_strtolower')
        ? mb_strtolower(trim((string) $raw), 'UTF-8')
        : strtolower(trim((string) $raw));
    if ($raw === '') {
        return null;
    }
    if (isset(flow_job_types()[$raw])) {
        return $raw;
    }
    foreach (flow_job_types() as $key => $label) {
        $labelKey = function_exists('mb_strtolower') ? mb_strtolower($label, 'UTF-8') : strtolower($label);
        if ($raw === $labelKey) {
            return $key;
        }
    }
    return null;
}

function flow_company_from_email(?string $email): ?string
{
    $email = flow_normalize_person_email($email);
    if ($email === null) {
        return null;
    }
    $domain = substr(strrchr($email, '@') ?: '', 1);
    foreach (flow_company_catalog() as $id => $row) {
        if ($domain === $row['domain']) {
            return $id;
        }
    }
    return null;
}

function flow_people(): array
{
    static $cache = [];
    $tenant = flow_tenant_config_tenant(); // fas 6: tick och sms-cron byter kund i samma process
    if (isset($cache[$tenant])) {
        return $cache[$tenant];
    }
    $rows = flow_tenant_config_load()['people'] ?? [];
    if ($rows === [] && flow_people_config_is_source()) {
        $raw = flow_config()['people'] ?? null;
        $rows = is_array($raw) && $raw !== [] ? $raw : flow_default_people();
    }
    $out = flow_people_normalize($rows);
    $out = $out !== [] || !flow_people_config_is_source() ? $out : flow_default_people();
    // Under uppstart (butiken öppnas, SQL läses) är svaret preliminärt och sparas inte.
    if (!flow_tenant_config_busy()) {
        $cache[$tenant] = $out;
    }
    return $out;
}

/** @param array<int, mixed> $rows @return list<array<string, mixed>> */
function flow_people_normalize(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $email = flow_normalize_person_email($row['email'] ?? null);
        $name = trim((string) ($row['name'] ?? ''));
        $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_from_email($email);
        if ($email === null || $name === '' || $company === null) {
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            $id = preg_replace('/\s+/', '', $name) ?: $name;
        }
        $person = [
            'id' => $id,
            'email' => $email,
            'name' => $name,
            'company' => $company,
            'job' => flow_normalize_job_key($row['job'] ?? null),
            'username' => strtolower(trim((string) ($row['username'] ?? ''))),
        ];
        if (isset($row['alias'])) {
            $person['alias'] = $row['alias'];
        }
        if (isset($row['aliases']) && $row['aliases'] !== '') {
            $person['aliases'] = $row['aliases'];
        }
        $out[] = $person;
    }
    return $out;
}

function flow_company_people(?string $company = null): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    return array_values(array_filter(
        flow_people(),
        static function (array $row) use ($company): bool {
            if ($row['company'] !== $company) {
                return false;
            }
            // Id som inte är kontorspersonal vid automatisk tilldelning på jobbtyp (flow_job_person).
            // Styr inte användarväljarna: de går via flow_office_people.
            $notStaff = flow_customer_catalog('people_not_staff');

            return !in_array((string) ($row['id'] ?? ''), is_array($notStaff) ? $notStaff : [], true);
        }
    ));
}

/**
 * Aktiva personer på kontoret, i katalogens ordning. Den enda listan för användarväljare
 * (Ansvarig, tilldela, filter, flikar, kalender). Jonathan L/W ingår.
 *
 * @return list<array<string, mixed>>
 */
function flow_office_people(?string $company = null): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $out = [];
    $seen = [];
    foreach (flow_people() as $row) {
        if (($row['company'] ?? '') !== $company) {
            continue;
        }
        $name = (string) ($row['name'] ?? '');
        if ($name === '' || isset($seen[$name])) {
            continue;
        }
        $seen[$name] = true;
        $out[] = $row;
    }
    return $out;
}

function flow_company_names(?string $company = null): array
{
    return array_values(array_map(static fn(array $row): string => (string) $row['name'], flow_office_people($company)));
}

/** Kalenderkortets montörer: samma lista som alla andra användarväljare. */
function flow_booking_assignee_names(?string $company = null): array
{
    return flow_company_names($company);
}

function flow_known_installer_names(): array
{
    $names = [];
    foreach (flow_people() as $row) {
        if (!in_array($row['name'], $names, true)) {
            $names[] = $row['name'];
        }
    }
    $fallback = flow_customer_catalog('installer_names');

    return $names !== [] ? $names : (is_array($fallback) ? $fallback : []);
}

/** Första personen med adressen. Med $company går personens rad i det bolaget före: namnet kan skilja mellan bolagen. */
function flow_person_by_email(?string $email, ?string $company = null): ?array
{
    $email = flow_normalize_person_email($email);
    if ($email === null) {
        return null;
    }
    $first = null;
    foreach (flow_people() as $row) {
        if ($row['email'] !== $email) {
            continue;
        }
        if ($company === null || $row['company'] === $company) {
            return $row;
        }
        $first ??= $row;
    }
    return $first;
}

/**
 * Adminadresserna. SQL (tenant_settings), annars config `shared_login_emails`, styr listan (standard agenter@flowstack.example.test).
 * Ett e-postkonto med en adress i listan är admin (flow_is_admin()). En gammal delad kod (rad utan e-postkonto) är det inte.
 *
 * @return list<string>
 */
function flow_shared_login_emails(): array
{
    $sql = flow_tenant_config_load()['settings']['shared_login_emails'] ?? null;
    if (is_string($sql)) {
        return flow_shared_login_emails_clean(explode(',', $sql));
    }
    return flow_shared_login_emails_clean(function_exists('flow_config') ? (flow_config()['shared_login_emails'] ?? null) : null);
}

/** @return list<string> */
function flow_shared_login_emails_clean(mixed $raw): array
{
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $email) {
        $email = is_string($email) ? flow_normalize_person_email($email) : null;
        if ($email !== null) {
            $out[$email] = $email;
        }
    }
    return $out !== [] ? array_values($out) : ['agenter@flowstack.example.test'];
}

function flow_is_shared_login_email(?string $email): bool
{
    $email = flow_normalize_person_email($email);
    return $email !== null && in_array($email, flow_shared_login_emails(), true);
}

/**
 * Delad agentkod (QA, Kundtjänst, AgentApi) får båda kontoren.
 * Admin är separat: flow_is_admin() är sann för den här adressen.
 *
 * @return list<string>
 */
function flow_shared_identity_companies(): array
{
    return array_keys(flow_app_company_catalog());
}

/**
 * Har kundens rollhantering gått över till enbart konton? Roll = inloggningsadressen i tenant_settings.shared_login_emails, inget annat.
 * Kund >= 2 har alltid varit så. Kund 1 (Flow) gick över första gången någon sparade en roll på Användare (user.role): då seedas dagens
 * admin-personers adresser in i listan och tenant_settings.admin_roles_unified = 1 sätts. Före det gäller de gamla admin_person_ids som
 * engångs-seed så att ingen tappar sin adminroll (noll utelåsning).
 */
function flow_admin_roles_unified(): bool
{
    if (function_exists('flow_tenant_id') && flow_tenant_id() !== 1) {
        return true;
    }
    $load = function_exists('flow_tenant_config_load') ? flow_tenant_config_load() : null;

    return is_array($load) && ($load['settings']['admin_roles_unified'] ?? null) === '1';
}

/**
 * Bara övergångsbryggan för kund 1 före första roll-sparningen: sann när admin_person_ids fortfarande får ge adminroll som seed.
 * Aldrig någon egen rollregim: efter övergången (flow_admin_roles_unified) styr kontots adress i shared_login_emails helt.
 */
function flow_admin_by_person_applies(): bool
{
    return !flow_admin_roles_unified();
}

/**
 * Adresserna till de personer som är admin enligt de gamla admin_person_ids (katalog eller sparad rad). Tom efter övergången.
 * Bara seed för kund 1 tills första user.role.
 *
 * @return list<string>
 */
function flow_legacy_admin_person_emails(): array
{
    if (!flow_admin_by_person_applies()) {
        return [];
    }
    $ids = array_map('strtolower', flow_admin_person_ids());
    $out = [];
    foreach (flow_people() as $p) {
        $id = is_array($p) ? strtolower((string) ($p['id'] ?? '')) : '';
        $mail = is_array($p) ? flow_normalize_person_email((string) ($p['email'] ?? '')) : null;
        if ($id !== '' && $mail !== null && in_array($id, $ids, true)) {
            $out[$mail] = $mail;
        }
    }

    return array_values($out);
}

/**
 * Alla adresser som är admin i kunden: shared_login_emails, plus (bara före övergången på kund 1) de gamla admin-personernas adresser.
 *
 * @return list<string>
 */
function flow_admin_login_emails(): array
{
    return array_values(array_unique([...flow_shared_login_emails(), ...flow_legacy_admin_person_emails()]));
}

/**
 * Användarnamnet som kampanjkoden börjar med. Eget «username» i personlistan,
 * annars standardlistans, annars id med gemener (Roberto → roberto, SamW → samw).
 */
function flow_person_username(array $row): string
{
    $u = strtolower(trim((string) ($row['username'] ?? '')));
    if ($u === '') {
        foreach (flow_default_people() as $d) {
            if (strcasecmp((string) $d['id'], (string) ($row['id'] ?? '')) === 0) {
                $u = strtolower(trim((string) ($d['username'] ?? '')));
                break;
            }
        }
    }
    if ($u === '') {
        $u = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($row['id'] ?? '')));
    }
    return $u;
}

/** Orsak till senaste identitetsbeslutet. Tomt tills någon resolver körts. */
function flow_who_identity_reason(?string $set = null): string
{
    if ($set !== null) {
        $GLOBALS['_FLOW_WHO_REASON'] = $set;
        if (in_array($set, ['ambiguous-no-email', 'ambiguous-stored', 'conflict'], true)
            && empty($GLOBALS['_FLOW_WHO_REASON_LOGGED'])) {
            $GLOBALS['_FLOW_WHO_REASON_LOGGED'] = true;
            error_log('flow identity: ' . $set);
        }
    }

    return (string) ($GLOBALS['_FLOW_WHO_REASON'] ?? '');
}

/**
 * Person-id, visningsnamn eller användarnamn. Ett token som träffar flera personer träffar ingen.
 */
function flow_person_by_token(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $compact = preg_replace('/\s+/u', '', $token) ?? $token;
    $hits = [];
    foreach (flow_people() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['id'] ?? '');
        $name = trim((string) ($row['name'] ?? ''));
        $nameCompact = preg_replace('/\s+/u', '', $name) ?? $name;
        $user = flow_person_username($row);
        $match = strcasecmp($id, $token) === 0
            || ($name !== '' && strcasecmp($name, $token) === 0)
            || ($nameCompact !== '' && strcasecmp($nameCompact, $compact) === 0)
            || ($user !== '' && strcasecmp($user, $token) === 0);
        if ($match && $id !== '') {
            $hits[$id] = $row;
        }
    }

    return count($hits) === 1 ? array_values($hits)[0] : null;
}

/**
 * E-posten på lösenordsraden för den här kakan. null = ingen rad (då gäller sessionens
 * e-post). Tom sträng = raden finns men saknar e-post, och en gammal session får inte
 * fylla i någon annans adress.
 */
function flow_auth_row_email(): ?string
{
    $fp = function_exists('flow_auth_user_fingerprint') ? flow_auth_user_fingerprint() : null;
    if (!is_string($fp) || $fp === '' || !function_exists('flow_auth_entry_by_fingerprint')) {
        return null;
    }
    $entry = flow_auth_entry_by_fingerprint($fp);
    if (!is_array($entry)) {
        return null;
    }

    return flow_normalize_person_email((string) ($entry['email'] ?? '')) ?? '';
}

/** E-posten som identiteten får använda. Raden slår sessionen. Staden läses inte. */
function flow_auth_identity_email(): ?string
{
    $row = flow_auth_row_email();
    if ($row !== null) {
        return $row === '' ? null : $row;
    }

    return function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
}

/** Sant när $who är den andra Sam än den inloggade. Delad kod och övrig personal rörs inte. */
function flow_who_is_other_sam(string $who): bool
{
    $who = trim($who);
    if ($who === '' || flow_reminder_who_is_all_token($who)) {
        return false;
    }
    $me = function_exists('flow_who_me_person') ? flow_who_me_person() : null;
    if (!is_array($me)) {
        return false;
    }
    // Kundens parade personer (katalogen `person_peers`: person-id => [id, etikett] för den andra i paret). Kund utan par: aldrig.
    $peers = flow_customer_catalog('person_peers');
    $peer = is_array($peers) ? ($peers[(string) ($me['id'] ?? '')] ?? null) : null;
    $other = is_array($peer) ? (string) ($peer['id'] ?? '') : '';
    if ($other === '') {
        return false;
    }
    if (strcasecmp($who, $other) === 0) {
        return true;
    }
    if (strcasecmp($who, (string) ($peer['label'] ?? '')) === 0) {
        return true;
    }
    $hit = flow_person_by_token($who);

    return is_array($hit) && strcasecmp((string) ($hit['id'] ?? ''), $other) === 0;
}

/** who=all utan att dra in påminnelsemodulen. */
function flow_reminder_who_is_all_token(string $who): bool
{
    return strcasecmp(trim($who), 'all') === 0;
}

/** Varifrån personen kom: «email» när identiteten är säker (adressen finns i personregistret), annars tomt. */
function flow_auth_user_person_source(): string
{
    flow_auth_user_person();

    return (string) ($GLOBALS['_FLOW_WHO_REASON'] ?? '') === 'email' ? 'email' : '';
}

/**
 * Inloggad kaka: identiteten är e-postadressen. Finns adressen i personregistret är personen säker, annars ingen person.
 * $configFingerprint och $persist finns kvar för anroparna och påverkar inget.
 *
 * @return array{certain:bool,person:?array,reason:string}
 */
function flow_login_identity(bool $configFingerprint = true, bool $persist = true): array
{
    unset($configFingerprint, $persist);
    $forced = $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] ?? null;
    if (is_array($forced) && array_key_exists('certain', $forced)) {
        return [
            'certain' => !empty($forced['certain']),
            'person' => is_array($forced['person'] ?? null) ? $forced['person'] : null,
            'reason' => (string) ($forced['reason'] ?? 'sim'),
        ];
    }
    $fp = function_exists('flow_auth_user_fingerprint') ? (string) flow_auth_user_fingerprint() : '';
    $email = function_exists('flow_auth_identity_email') ? (string) flow_auth_identity_email() : '';
    $key = $fp . '|' . $email;
    $memo = $GLOBALS['_FLOW_LOGIN_IDENTITY'] ?? null;
    if (is_array($memo) && isset($memo[$key]) && is_array($memo[$key])) {
        flow_who_identity_reason((string) ($memo[$key]['reason'] ?? 'none'));

        return $memo[$key];
    }
    $result = flow_login_identity_resolve();
    flow_who_identity_reason($result['reason']);
    if (!isset($GLOBALS['_FLOW_LOGIN_IDENTITY']) || !is_array($GLOBALS['_FLOW_LOGIN_IDENTITY'])) {
        $GLOBALS['_FLOW_LOGIN_IDENTITY'] = [];
    }
    $GLOBALS['_FLOW_LOGIN_IDENTITY'][$key] = $result;

    return $result;
}

/**
 * @return array{certain:bool,person:?array,reason:string}
 */
function flow_login_identity_resolve(): array
{
    // Gästen i den öppna demon (tenant 3, spärren aktiv) är demo-tenantens första person.
    if (function_exists('flow_demo_open_guest_person')) {
        $openGuest = flow_demo_open_guest_person();
        if (is_array($openGuest)) {
            return ['certain' => true, 'person' => $openGuest, 'reason' => 'email'];
        }
    }
    $email = flow_auth_identity_email();
    $person = flow_person_by_email($email);
    if (is_array($person)) {
        return ['certain' => true, 'person' => $person, 'reason' => 'email'];
    }
    if (flow_is_shared_login_email($email)) {
        return ['certain' => false, 'person' => null, 'reason' => 'shared']; // adminadress utan egen person
    }

    return ['certain' => false, 'person' => null, 'reason' => flow_auth_row_email() === '' ? 'no-email' : 'none'];
}

/**
 * Hook-parameter person (id) eller email simulerar inloggningen för diag.mina och inkorg-proben.
 * E-posten sparas inte i svaret. Utan träff rörs inte den riktiga identiteten.
 *
 * @param array<string, mixed> $input
 * @return array{certain:bool,person:?array,reason:string}
 */
function flow_login_identity_simulate(array $input): array
{
    $personId = trim((string) ($input['person'] ?? $input['person_id'] ?? ''));
    $email = flow_normalize_person_email((string) ($input['email'] ?? ''));
    $person = null;
    $reason = 'none';
    if ($personId !== '') {
        foreach (flow_people() as $row) {
            if (strcasecmp((string) ($row['id'] ?? ''), $personId) === 0) {
                $person = $row;
                $reason = 'sim-person';
                break;
            }
        }
    }
    if (!is_array($person) && $email !== null) {
        $by = flow_person_by_email($email);
        if (is_array($by)) {
            $person = $by;
            $reason = 'sim-email';
        }
    }
    if (!is_array($person)) {
        return ['certain' => false, 'person' => null, 'reason' => $personId !== '' || $email !== null ? 'sim-miss' : 'none'];
    }
    $pack = ['certain' => true, 'person' => $person, 'reason' => $reason];
    $GLOBALS['_FLOW_LOGIN_IDENTITY_FORCE'] = $pack;
    unset($GLOBALS['_FLOW_LOGIN_IDENTITY']);

    return $pack;
}

function flow_auth_user_person(): ?array
{
    $id = flow_login_identity(true);

    return is_array($id['person'] ?? null) ? $id['person'] : null;
}

/** Personen bakom inloggningen: adressen finns i personregistret. */
function flow_personal_login_person(): ?array
{
    $id = flow_login_identity(false);

    return !empty($id['certain']) && is_array($id['person'] ?? null) ? $id['person'] : null;
}

/**
 * Katalogens (kunder/<kund>/…) admin_person_ids. Seed och reserv tills någon sparat rollerna på Användare.
 *
 * @return list<string>
 */
function flow_admin_person_ids_catalog(): array
{
    $ids = flow_customer_catalog('admin_person_ids');

    return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
}

/**
 * Person-id som är admin när inloggningen är just den personen.
 * Identiteten är lösenordsradens e-post, eller en personlig kod med unikt prefix
 * (SamL…, ett ensamt Sam…, en gammal gissning och stadsväljaren räknas inte).
 * Listan sätts av admin på Användare (tenant_settings.admin_person_ids, kommaseparerad).
 * Saknas raden, är den tom eller går den inte att läsa gäller katalogen (dagens beteende).
 * Läses en gång per förfrågan och kund; flow_tenant_config_reset() nollställer.
 *
 * @return list<string>
 */
function flow_admin_person_ids(): array
{
    $tenant = function_exists('flow_tenant_config_tenant') ? flow_tenant_config_tenant() : 1;
    $cache = $GLOBALS['_FLOW_ADMIN_PERSON_IDS'][$tenant] ?? null;
    if (is_array($cache)) {
        return $cache;
    }
    $ids = [];
    try {
        $pdo = function_exists('flow_tenant_config_pdo') && !flow_tenant_config_busy() ? flow_tenant_config_pdo() : null;
        if ($pdo instanceof PDO) {
            require_once __DIR__ . '/tenant_config/TenantConfigRepository.php';
            $raw = (new FlowTenantConfigRepository($pdo))->settingValue($tenant, 'admin_person_ids');
            $ids = flow_admin_person_ids_parse($raw);
        }
    } catch (Throwable) {
        $ids = [];
    }
    if ($ids === []) {
        $ids = flow_admin_person_ids_catalog();
    }
    if (!flow_tenant_config_busy()) {
        $GLOBALS['_FLOW_ADMIN_PERSON_IDS'][$tenant] = $ids;
    }

    return $ids;
}

/** @return list<string> */
function flow_admin_person_ids_parse(?string $raw): array
{
    $out = [];
    foreach (explode(',', (string) $raw) as $id) {
        $id = trim($id);
        if ($id !== '') {
            $out[$id] = $id;
        }
    }

    return array_values($out);
}

/**
 * Admin är e-postkonton vars adress står i kundens shared_login_emails (samma regel i alla kunder). Kund 1 före första roll-sparningen:
 * även personerna i de gamla admin_person_ids (seed, se flow_admin_roles_unified). Efter övergången styr kontots egen roll helt.
 */
function flow_is_admin(): bool
{
    if (function_exists('flow_demo_open_active') && flow_demo_open_active()) {
        return false; // öppna demon: besökaren är aldrig admin
    }
    if (function_exists('flow_sfa_session') && flow_sfa_session() !== null) {
        return true; // Super Flow Admin «Logga in»: full admin i kunden, aldrig flow_is_platform_admin() (src/sfa_logga_in.php)
    }
    $email = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
    if (flow_is_shared_login_email($email)) {
        return flow_auth_session_is_account(); // en gammal delad kod utan e-postkonto är inte admin
    }
    if (!flow_admin_by_person_applies()) {
        return false; // enhetlig roll: bara kontots adress i shared_login_emails ger admin
    }
    $person = flow_personal_login_person();
    if (!is_array($person)) {
        return false;
    }
    $id = (string) ($person['id'] ?? '');
    foreach (flow_admin_person_ids() as $adminId) {
        if ($id !== '' && strcasecmp($id, $adminId) === 0) {
            return true;
        }
    }

    return false;
}

/** Zapier och utgående webhook. Bara admin får spara den. */
function flow_may_edit_webhook(): bool
{
    return flow_is_admin();
}

function flow_person_aliases(array $row): array
{
    $out = [];
    $email = trim((string) ($row['email'] ?? ''));
    $local = '';
    if ($email !== '' && str_contains($email, '@')) {
        $local = trim(explode('@', $email, 2)[0]);
    }
    foreach ([$row['name'] ?? '', $row['id'] ?? '', $email, $local] as $value) {
        $value = trim((string) $value);
        if ($value !== '' && !in_array($value, $out, true)) {
            $out[] = $value;
        }
    }
    $name = trim((string) ($row['name'] ?? ''));
    $compact = preg_replace('/\s+/', '', $name);
    if (is_string($compact) && $compact !== '' && !in_array($compact, $out, true)) {
        $out[] = $compact;
    }
    if (str_contains($name, ' ')) {
        $first = trim(explode(' ', $name, 2)[0]);
        if ($first !== '' && !in_array($first, $out, true)) {
            $out[] = $first;
        }
    }
    $extra = [];
    if (isset($row['alias'])) {
        $extra[] = $row['alias'];
    }
    if (isset($row['aliases'])) {
        $extra[] = $row['aliases'];
    }
    foreach ($extra as $value) {
        $parts = is_array($value) ? $value : preg_split('/\s*,\s*/', (string) $value);
        if (!is_array($parts)) {
            continue;
        }
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '' && !in_array($part, $out, true)) {
                $out[] = $part;
            }
        }
    }

    return $out;
}

function flow_person_alias_matches(array $row, string $given): bool
{
    $given = trim($given);
    if ($given === '') {
        return false;
    }
    foreach (flow_person_aliases($row) as $alias) {
        if (strcasecmp($alias, $given) === 0) {
            return true;
        }
    }
    return false;
}

function flow_resolve_person_name(string $given, ?string $company = null): ?string
{
    $given = trim($given);
    if ($given === '') {
        return null;
    }
    $company = flow_normalize_company($company);
    $fold = function_exists('mb_strtolower') ? mb_strtolower($given, 'UTF-8') : strtolower($given);
    $key = ($company ?? '') . "\0" . $fold;
    $cache = $GLOBALS['_FLOW_PERSON_NAME_CACHE'] ?? null;
    if (is_array($cache) && array_key_exists($key, $cache)) {
        $hit = $cache[$key];

        return is_string($hit) ? $hit : null;
    }
    if ($company !== null) {
        $found = flow_person_by_name($given, $company)['name'] ?? null;
        $result = is_string($found) && $found !== '' ? $found : null;
    } else {
        $hits = [];
        foreach (flow_people() as $row) {
            if (flow_person_alias_matches($row, $given)) {
                $hits[$row['email']] = $row['name'];
            }
        }
        $only = count($hits) === 1 ? array_values($hits)[0] : null;
        $result = is_string($only) && $only !== '' ? $only : null;
    }
    if (!is_array($cache)) {
        $cache = [];
    }
    $cache[$key] = $result;
    $GLOBALS['_FLOW_PERSON_NAME_CACHE'] = $cache;

    return $result;
}

function flow_person_by_name(string $name, ?string $company = null): ?array
{
    $name = trim($name);
    $company = flow_normalize_company($company) ?? flow_selected_company();
    if ($name === '') {
        return null;
    }
    $fold = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
    $key = $company . "\0" . $fold;
    $cache = $GLOBALS['_FLOW_PERSON_BY_NAME'] ?? null;
    if (is_array($cache) && array_key_exists($key, $cache)) {
        $hit = $cache[$key];

        return is_array($hit) ? $hit : null;
    }
    $found = null;
    // Hela kontorets katalog, inte flow_company_people: Jonathan L/W ska gå att spara på bokningen.
    foreach (flow_people() as $row) {
        if (($row['company'] ?? '') !== $company) {
            continue;
        }
        if (flow_person_alias_matches($row, $name)) {
            $found = $row;
            break;
        }
    }
    if (!is_array($cache)) {
        $cache = [];
    }
    $cache[$key] = $found;
    $GLOBALS['_FLOW_PERSON_BY_NAME'] = $cache;

    return $found;
}

function flow_person_job(string $name, ?string $company = null): ?string
{
    return flow_person_by_name($name, $company)['job'] ?? null;
}

function flow_infer_company_from_names(array $names): ?string
{
    $votes = [];
    foreach ($names as $name) {
        $name = trim((string) $name);
        if ($name === '') {
            continue;
        }
        $hits = [];
        foreach (flow_people() as $row) {
            if (flow_person_alias_matches($row, $name)) {
                $hits[$row['company']] = true;
            }
        }
        if (count($hits) === 1) {
            $votes[array_key_first($hits)] = true;
        }
    }
    return count($votes) === 1 ? array_key_first($votes) : null;
}

function flow_job_person(string $job, ?string $company = null): ?string
{
    $job = flow_normalize_job_key($job);
    if ($job === null) {
        return null;
    }
    foreach (flow_company_people($company) as $row) {
        if ($row['job'] === $job) {
            return $row['name'];
        }
    }
    return null;
}

function flow_remember_company(string $company): void
{
    $company = flow_normalize_company($company);
    if ($company === null) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['flow_company'] = $company;
    }
}

/**
 * Bolag den inloggade personen får läsa och skriva, och som väljaren visar.
 * null = ingen inloggning (cron, CLI, okopplad kod) och då gäller ingen spärr.
 * flow_is_admin() (Sam L och agenter@flowstack.example.test) får båda kontoren, Huvudkontor först.
 * Gästen i den öppna demon (flow_demo_open_active()) får tenantens egna bolag (katalogen), aldrig Flows kontor.
 * Annars kopplad person, sedan flow_personal_login_person().
 * En person med hemma-kontor får båda kontoren, hemma först, så förvalet stannar där.
 * Inloggad utan person: e-postens domän ger hemma-kontoret och båda kontoren.
 * Domänen väljer inte person och inte admin. Utan känd domän är listan tom.
 *
 * @return list<string>|null
 */
function flow_actor_companies(): ?array
{
    static $depth = 0;
    if ($depth > 0) {
        return null;
    }
    $depth++;
    try {
        if (flow_is_admin()) {
            return flow_staff_both_offices(array_keys(flow_app_company_catalog()));
        }
        // Öppna demon: gästen är ingen person med bolagsdomän, men ska kunna det en vanlig användare kan i tenanten.
        // Bara tenantens egna bolag, inte flow_staff_both_offices (som lägger till Flows kontor). Övriga tenanter oförändrade.
        if (function_exists('flow_demo_open_active') && flow_demo_open_active()) {
            return array_keys(flow_app_company_catalog());
        }
        if (!function_exists('flow_inkorg_linked_person') || !function_exists('flow_inkorg_person_companies')) {
            return null;
        }
        $person = flow_inkorg_linked_person();
        if (!is_array($person)) {
            $person = flow_personal_login_person();
        }
        if (is_array($person)) {
            $home = flow_inkorg_person_companies($person);
            return $home === [] ? [] : flow_staff_both_offices($home);
        }
        $email = function_exists('flow_auth_user_email') ? flow_auth_user_email() : null;
        if (flow_is_shared_login_email($email)) {
            return flow_staff_both_offices(flow_shared_identity_companies());
        }
        $loggedIn = (is_string($email) && $email !== '')
            || (function_exists('flow_auth_ok') && flow_auth_ok());
        if ($loggedIn) {
            // Osäker Sam (inget kodhuvud) är ingen person, men Filial-adressen
            // ska fortfarande öppna Filial. Samma för Huvudkontor. Okänd domän får inget.
            $home = function_exists('flow_company_from_email') ? flow_company_from_email(is_string($email) ? $email : null) : null;
            if ($home !== null) {
                return flow_staff_both_offices([$home]);
            }

            return [];
        }

        return null;
    } finally {
        $depth--;
    }
}

/**
 * Båda kontoren, med personens hemma-kontor först.
 *
 * @param list<string> $home
 * @return list<string>
 */
function flow_staff_both_offices(array $home): array
{
    $all = array_keys(flow_app_company_catalog());
    $ordered = [];
    foreach (array_merge($home, $all) as $id) {
        if (!is_string($id) || !in_array($id, $all, true) || in_array($id, $ordered, true)) {
            continue;
        }
        $ordered[] = $id;
    }

    return $ordered;
}

/** Sant när bolaget ingår i den inloggades lista. Utan inloggning släpps båda bolagen igenom. Inloggad utan person och utan känd domän släpper inget. */
function flow_company_allowed(?string $company): bool
{
    $company = flow_normalize_company($company);
    if ($company === null) {
        return false;
    }
    $actor = flow_actor_companies();
    if ($actor === null) {
        return true;
    }

    return in_array($company, $actor, true);
}

/**
 * Kontakt utan sparat bolag följer listan (syns i båda kontoren tills ett bolag satts).
 * Ett satt bolag måste ingå i personens lista.
 */
function flow_record_company_allowed(mixed $company): bool
{
    $actor = flow_actor_companies();
    if ($actor === null) {
        return true;
    }
    $company = flow_normalize_company($company);
    if ($company === null) {
        return $actor !== [];
    }

    return in_array($company, $actor, true);
}

function flow_selected_company(): string
{
    $forced = function_exists('flow_app_forced_company') ? flow_app_forced_company() : null;
    if ($forced !== null) {
        return $forced;
    }
    $fromGet = flow_normalize_company($_GET['co'] ?? null);
    if ($fromGet && flow_company_allowed($fromGet)) {
        flow_remember_company($fromGet);
        return $fromGet;
    }
    // session_write_close lämnar värdet kvar. Kalender-HTML släpper låset innan den ritar.
    $sessionReadable = session_status() === PHP_SESSION_ACTIVE || !empty($GLOBALS['_FLOW_SESSION_RELEASED']);
    if ($sessionReadable && isset($_SESSION['flow_company'])) {
        $fromSession = flow_normalize_company($_SESSION['flow_company']);
        if ($fromSession && flow_company_allowed($fromSession)) {
            return $fromSession;
        }
    }
    $fromUser = flow_company_from_email(function_exists('flow_auth_user_email') ? flow_auth_user_email() : null);
    if ($fromUser && flow_company_allowed($fromUser)) {
        flow_remember_company($fromUser);
        return $fromUser;
    }
    $actor = flow_actor_companies();
    if (is_array($actor) && $actor !== []) {
        $pick = (string) $actor[0];
        flow_remember_company($pick);
        return $pick;
    }
    // Kundens första bolag (kund 1: Huvudkontor). Kund utan bolag: tomt.
    return (string) (array_key_first(flow_app_company_catalog()) ?? '');
}

function flow_booking_company(array $row): string
{
    return flow_normalize_company($row['company'] ?? null) ?? (string) (array_key_first(flow_app_company_catalog()) ?? '');
}

function flow_filter_bookings_for_company(array $rows, ?string $company = null): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    return array_values(array_filter(
        $rows,
        static fn(array $row): bool => flow_booking_company($row) === $company
    ));
}

function flow_visible_company_names(?string $company = null): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $all = function_exists('flow_filter_staff') ? flow_filter_staff($company) : flow_company_names($company);
    $me = flow_auth_user_person();
    if ($me === null) {
        $actor = function_exists('flow_actor_companies') ? flow_actor_companies() : null;
        if (is_array($actor) && $actor === []) {
            return [];
        }

        return $all;
    }
    $id = (string) ($me['id'] ?? '');
    // Person-id som ser all personal som en admin (katalogen `staff_view_all_ids`).
    $viewAll = flow_customer_catalog('staff_view_all_ids');
    foreach (is_array($viewAll) ? $viewAll : [] as $viewId) {
        if (is_string($viewId) && strcasecmp($id, $viewId) === 0) {
            return $all;
        }
    }
    if (flow_is_admin()) {
        return $all;
    }
    return in_array($me['name'], $all, true) ? [$me['name']] : [];
}

function flow_default_sheet_assignees(): array
{
    $company = flow_selected_company();
    $allowed = flow_company_names($company);
    $identity = flow_login_identity(false);
    $me = is_array($identity['person'] ?? null) ? $identity['person'] : null;
    if ($me && $me['company'] === $company && in_array($me['name'], $allowed, true)) {
        return [$me['name']];
    }
    $cookie = flow_parse_assignees($_COOKIE['flow_me'] ?? '', $company);
    return $cookie;
}

/**
 * Who is allowed on a job in the southern office. Calendar, orders and staff assignment
 * all use this list: the responsibility matrix, otherwise the customer's `job_crew` (kind => names).
 *
 * @return list<string>
 */
function flow_branch_job_crew(string $kind): array
{
    $kind = flow_normalize_job_key($kind) ?? '';
    $crew = flow_customer_catalog('job_crew');
    $region = (string) (flow_booking_rules()['crew_region'] ?? '');
    $kinds = is_array($crew) ? array_map('strval', array_keys($crew)) : [];
    if ($region !== '' && function_exists('flow_user_responsibility_people_for') && in_array($kind, $kinds, true)) {
        $ids = flow_user_responsibility_people_for($kind, $region, 'install');
        if ($ids !== []) {
            return array_map('flow_user_responsibility_name', $ids);
        }
    }
    $names = is_array($crew) ? ($crew[$kind] ?? []) : [];

    return in_array($kind, $kinds, true) && is_array($names) ? array_values($names) : [];
}

/** True when the half-open span covers a Wednesday. Midnight end is exclusive. */
function flow_branch_span_hits_wednesday(string $start, string $end): bool
{
    try {
        $tz = new DateTimeZone('Europe/Stockholm');
        $from = (new DateTimeImmutable($start, $tz))->setTime(0, 0);
        $to = new DateTimeImmutable($end, $tz);
    } catch (Exception) {
        return false;
    }
    $endDay = $to->setTime(0, 0);
    if ($to->format('H:i:s') !== '00:00:00') {
        $endDay = $endDay->modify('+1 day');
    }
    if ($endDay <= $from) {
        $endDay = $from->modify('+1 day');
    }
    for ($day = $from; $day < $endDay; $day = $day->modify('+1 day')) {
        if ((int) $day->format('N') === 3) {
            return true;
        }
    }
    return false;
}
