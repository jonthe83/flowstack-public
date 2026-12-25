<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/kontakt_ext.php';

/**
 * Dubblettregler för kontakter.
 * Samma normaliserade adress (gata, nummer, ort) eller samma e-post blir en kontakt.
 * Osäkra fall listas och slås inte ihop. Personnummer skrivs inte i loggen.
 * Sammanslagning och import anropar inte Fortnox, skriver inte under /rot/
 * och skickar inte mejl, SMS, offert eller auto_quote.
 */

function flow_kontakt_quiet(): bool
{
    return (int) ($GLOBALS['_FLOW_KONTAKT_QUIET'] ?? 0) > 0;
}

function flow_kontakt_quiet_enter(): void
{
    $GLOBALS['_FLOW_KONTAKT_QUIET'] = (int) ($GLOBALS['_FLOW_KONTAKT_QUIET'] ?? 0) + 1;
}

function flow_kontakt_quiet_leave(): void
{
    $n = (int) ($GLOBALS['_FLOW_KONTAKT_QUIET'] ?? 0) - 1;
    if ($n <= 0) {
        unset($GLOBALS['_FLOW_KONTAKT_QUIET']);
        return;
    }
    $GLOBALS['_FLOW_KONTAKT_QUIET'] = $n;
}

function flow_kontakt_quiet_call(callable $fn): mixed
{
    flow_kontakt_quiet_enter();
    try {
        return $fn();
    } finally {
        flow_kontakt_quiet_leave();
    }
}

function flow_kontakt_side_effect_note(string $kind): void
{
    $bag = $GLOBALS['_FLOW_KONTAKT_SIDE_EFFECTS'] ?? [];
    if (!is_array($bag)) {
        $bag = [];
    }
    $bag[] = $kind;
    $GLOBALS['_FLOW_KONTAKT_SIDE_EFFECTS'] = $bag;
}

/** @return array<string, string> */
function flow_kontakt_external_ref_keys(): array
{
    return [
        'fortnox_customer' => 'Fortnox-kund',
        'fortnox_customer_number' => 'Fortnox-kund',
        'fortnox_kundnummer' => 'Fortnox-kund',
        'CustomerNumber' => 'Fortnox-kund',
        'rot_link' => 'ROT',
        'rot_url' => 'ROT',
        'rot_ansokan' => 'ROT',
        'rot_application' => 'ROT',
    ];
}

/**
 * Text till Övrigt. Själva Fortnox-kunden och ROT-ärendet lämnas orörda.
 *
 * @param array<string, mixed> $row
 * @return list<string>
 */
function flow_kontakt_external_ref_labels(array $row): array
{
    $out = [];
    $seen = [];
    foreach (flow_kontakt_external_ref_keys() as $key => $label) {
        if (!array_key_exists($key, $row) || is_array($row[$key])) {
            continue;
        }
        $value = trim((string) $row[$key]);
        if ($value === '') {
            continue;
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) >= 10 && preg_match('/\d{6}-?\d{4}/', $value) === 1) {
            continue;
        }
        $text = $label . ' ' . $value;
        if (isset($seen[$text])) {
            continue;
        }
        $seen[$text] = true;
        $out[] = $text;
    }
    return $out;
}

/**
 * Kopiera inte Fortnox- eller ROT-pekare från kontakten som tas bort.
 *
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $before
 * @return array<string, mixed>
 */
function flow_kontakt_preserve_external_refs(array $keep, array $before): array
{
    foreach (array_keys(flow_kontakt_external_ref_keys()) as $key) {
        if (array_key_exists($key, $before)) {
            $keep[$key] = $before[$key];
        } else {
            unset($keep[$key]);
        }
    }
    return $keep;
}

/** Postort som inte heter som kommunen. Nyckel är vikt text. */
function flow_kontakt_postal_towns(): array
{
    static $maps = [];
    $tenant = function_exists('flow_tenant_id') ? flow_tenant_id() : 0;
    if (isset($maps[$tenant])) {
        return $maps[$tenant];
    }
    $pairs = function_exists('flow_kontakt_ext') ? flow_kontakt_ext('kontakt_postal_towns', []) : [];
    $pairs = is_array($pairs) ? $pairs : [];
    $map = [];
    foreach ($pairs as $town => $municipality) {
        $key = flow_kontakt_city_fold($town);
        if ($key !== '') {
            $map[$key] = $municipality;
        }
    }
    if (function_exists('flow_config')) {
        $extra = flow_config()['kontakter']['postal_towns'] ?? [];
        if (is_array($extra)) {
            foreach ($extra as $town => $municipality) {
                $key = flow_kontakt_city_fold((string) $town);
                $municipality = trim((string) $municipality);
                if ($key !== '' && $municipality !== '') {
                    $map[$key] = $municipality;
                }
            }
        }
    }
    $maps[$tenant] = $map;

    return $map;
}

function flow_kontakt_city_fold(string $city): string
{
    $city = flow_kontakt_city_name($city);
    $fold = flow_kontakt_fold_text($city);
    $fold = str_replace(['-', '–', '—'], ' ', $fold);
    $fold = preg_replace('/\s+/u', ' ', trim($fold)) ?? trim($fold);
    return $fold;
}

/** Kommunnamn. Postort och «kommun» blir samma nyckel. Tom ort ger tom nyckel. */
function flow_kontakt_city_key(string $city): string
{
    $fold = flow_kontakt_city_fold($city);
    if ($fold === '') {
        return '';
    }
    $canon = flow_kontakt_place_canon(str_replace('-', ' ', flow_kontakt_city_name($city)));
    if ($canon === '') {
        $spaced = str_replace('-', ' ', flow_kontakt_city_name($city));
        $canon = flow_kontakt_place_canon($spaced);
    }
    $base = $canon !== '' ? $canon : flow_kontakt_city_name($city);
    $key = flow_kontakt_city_fold($base);
    $towns = flow_kontakt_postal_towns();
    if (isset($towns[$key])) {
        $key = flow_kontakt_city_fold($towns[$key]);
    } elseif (isset($towns[$fold])) {
        $key = flow_kontakt_city_fold($towns[$fold]);
    }
    return $key;
}

/**
 * Gata, husnummer, bokstav och lägenhet.
 * «väg»/«vägen», «gata»/«gatan», förkortningar, bindestreck och «12A»/«12 a» delar nyckel.
 *
 * @return array{street_key:string,number:string,letter:string,apartment:string}
 */
function flow_kontakt_address_parts(string $street): array
{
    $empty = ['street_key' => '', 'number' => '', 'letter' => '', 'apartment' => ''];
    $text = flow_kontakt_fold_text($street);
    if ($text === '') {
        return $empty;
    }
    $text = preg_replace('/([a-z])v\./u', '$1 vagen ', $text) ?? $text;
    $text = preg_replace('/([a-z])g\./u', '$1 gata ', $text) ?? $text;
    $text = str_replace([',', ';', '.', '–', '—'], ' ', $text);
    $text = str_replace('-', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
    $apartment = '';
    if (preg_match('/(?:^|\s)(?:lgh|lagenhet)\s*(\d+\s*[a-z]?)\b/u', $text, $m) === 1) {
        $apartment = preg_replace('/\s+/u', '', (string) $m[1]) ?? (string) $m[1];
        $text = trim(str_replace($m[0], ' ', $text));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    }
    if (preg_match('/^(.+?)\s+(\d+)\s*([a-z])?$/u', $text, $m) !== 1) {
        return $empty;
    }
    $tokens = preg_split('/\s+/u', trim((string) $m[1])) ?: [];
    $tokens = array_values(array_filter($tokens, static fn(string $token): bool => $token !== ''));
    if ($tokens === []) {
        return $empty;
    }
    $last = (string) array_pop($tokens);
    $type = '';
    if (in_array($last, ['g', 'gt', 'gata', 'gatan'], true)) {
        $type = 'gata';
    } elseif (in_array($last, ['v', 'vg', 'vag', 'vagen'], true)) {
        $type = 'vag';
    } elseif (str_ends_with($last, 'gatan') && strlen($last) > 5) {
        $type = 'gata';
        $tokens[] = substr($last, 0, -5);
    } elseif (str_ends_with($last, 'gata') && strlen($last) > 4) {
        $type = 'gata';
        $tokens[] = substr($last, 0, -4);
    } elseif (str_ends_with($last, 'vagen') && strlen($last) > 5) {
        $type = 'vag';
        $tokens[] = substr($last, 0, -5);
    } elseif (str_ends_with($last, 'vag') && strlen($last) > 3) {
        $type = 'vag';
        $tokens[] = substr($last, 0, -3);
    } else {
        $tokens[] = $last;
    }
    $stem = '';
    foreach ($tokens as $token) {
        $stem .= preg_replace('/[^a-z0-9]+/u', '', $token) ?? '';
    }
    if ($stem === '') {
        return $empty;
    }
    $letter = (string) ($m[3] ?? '');
    return [
        'street_key' => $stem . $type . ' ' . $m[2] . $letter,
        'number' => (string) $m[2],
        'letter' => $letter,
        'apartment' => $apartment,
    ];
}

/**
 * @return array{street_key:string,number:string,letter:string,apartment:string,city:string,key:string}
 */
function flow_kontakt_address_identity(string $street, string $city): array
{
    $parts = flow_kontakt_address_parts($street);
    $cityKey = flow_kontakt_city_key($city);
    $key = ($parts['street_key'] !== '' && $cityKey !== '') ? $parts['street_key'] . '|' . $cityKey : '';
    return $parts + ['city' => $cityKey, 'key' => $key];
}

/** @param array<string, mixed> $row */
function flow_kontakt_row_identity(array $row): array
{
    if (function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder((string) ($row['postal_code'] ?? ''), (string) ($row['city'] ?? ''), (string) ($row['street'] ?? ''), $row)) {
        $parts = flow_kontakt_address_parts('');

        return $parts + ['city' => '', 'key' => ''];
    }

    return flow_kontakt_address_identity((string) ($row['street'] ?? ''), (string) ($row['city'] ?? ''));
}

/**
 * Gata och postnummer. Tom när endera saknas.
 * Väg/vägen och 12A/12 a delar nyckel. Ort ingår inte.
 *
 * @param array<string, mixed> $row
 */
function flow_kontakt_channel_address_key(array $row): string
{
    $street = trim((string) ($row['street'] ?? ''));
    $stored = trim((string) ($row['street_key'] ?? ''));
    $streetKey = '';
    if ($street !== '') {
        $streetKey = (string) (flow_kontakt_address_parts($street)['street_key'] ?? '');
    }
    if ($streetKey === '' && $stored !== '') {
        $streetKey = (string) (flow_kontakt_address_parts($stored)['street_key'] ?? '');
    }
    if ($streetKey === '') {
        $streetKey = flow_kontakt_effective_street_key($street, $stored);
    }
    $postal = function_exists('flow_kontakt_postal') ? flow_kontakt_postal((string) ($row['postal_code'] ?? '')) : '';
    if (function_exists('flow_adress_region_is_placeholder') && flow_adress_region_is_placeholder($postal, (string) ($row['city'] ?? ''), (string) ($row['street'] ?? ''), $row)) {
        return '';
    }
    if ($streetKey === '' || $postal === '') {
        return '';
    }

    return $streetKey . '|' . $postal;
}

/**
 * Tom sträng när paret får slås ihop.
 * Bara när båda har gata och postnummer och de skiljer sig. Saknas adressen på ena sidan är det ingen konflikt.
 *
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_kontakt_channel_address_block(array $a, array $b, string $rule): string
{
    unset($rule);
    $left = flow_kontakt_channel_address_key($a);
    $right = flow_kontakt_channel_address_key($b);
    if ($left !== '' && $right !== '' && $left !== $right) {
        return 'olika adress';
    }

    return '';
}

/**
 * Adresspärren för hopslagning. Mejlregeln (KOM-180: samma mejl slås ihop även när adressen skiljer)
 * har ingen adresspärr. Undantagen prövas per grupp i flow_kontakt_same_email_group_block.
 * Adress- och telefonregeln är oförändrade.
 *
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_kontakt_merge_address_block(array $a, array $b, string $rule): string
{
    if ($rule === 'email') {
        return '';
    }

    return flow_kontakt_channel_address_block($a, $b, $rule);
}

/** Formulärtjänst eller noreply: aldrig en kundnyckel. */
function flow_kontakt_email_is_form_or_noreply(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    $local = (string) strstr($email, '@', true);
    $dom = (string) substr((string) strrchr($email, '@'), 1);
    if (preg_match('/^(?:noreply|no-reply|donotreply|do-not-reply)(?:[.+_-]|$)/', $local) === 1) {
        return true;
    }
    foreach (['web3forms', 'leadkit', 'nettbureau', 'wix'] as $needle) {
        if (str_contains($dom, $needle) || str_contains($local, $needle)) {
            return true;
        }
    }

    return false;
}

/** Rolladress: lokaldelen är en funktion, inte en person. */
function flow_kontakt_email_is_role(string $email): bool
{
    $email = flow_kontakt_email($email);
    $local = (string) strstr($email, '@', true);
    if ($local === '') {
        return false;
    }
    $roles = ['info', 'support', 'kontakt', 'contact', 'admin', 'order', 'mail', 'office', 'hej', 'post', 'faktura', 'sales', 'hello', 'kund', 'kunder', 'kundservice', 'installation', 'install', 'service', 'bokning', 'offert'];

    return in_array($local, $roles, true);
}

/** Tenantens egna domäner och plattformens (flow_internal_domains). Inga hårdkodade kunddomäner i kärnan. */
function flow_kontakt_email_is_own_domain(string $email): bool
{
    $email = flow_kontakt_email($email);
    $dom = (string) substr((string) strrchr($email, '@'), 1);
    if ($dom === '') {
        return false;
    }
    $own = function_exists('flow_internal_domains') ? flow_internal_domains() : [];
    foreach ($own as $d) {
        $d = mb_strtolower(trim((string) $d));
        if ($d !== '' && ($dom === $d || str_ends_with($dom, '.' . $d))) {
            return true;
        }
    }

    return false;
}

/**
 * Samma mejl på flera kontakter slås ihop (KOM-180). Tom sträng betyder att gruppen ska slås ihop.
 * Annars orsaken till undantaget. $rows är hela gruppen (kontaktrader, gärna med en kandidat 'ny').
 *
 * @param list<array<string, mixed>> $rows
 */
function flow_kontakt_same_email_group_block(array $rows, string $email): string
{
    $email = flow_kontakt_email($email);
    if ($email === '') {
        return 'saknar mejl';
    }
    if (flow_kontakt_email_is_form_or_noreply($email)) {
        return 'formulärtjänst eller noreply';
    }
    if (flow_kontakt_email_is_own_domain($email)) {
        return 'egen domän';
    }
    if (flow_kontakt_email_is_staff_or_platform($email)) {
        return 'personal eller plattform';
    }
    $n = count($rows);
    if ($n > 5) {
        return 'fler än fem kontakter';
    }
    $names = [];
    $streets = [];
    foreach ($rows as $row) {
        $names[] = flow_kontakt_row_name($row);
        $key = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        if ($key !== '') {
            $streets[$key] = true;
        }
    }
    $people = flow_kontakt_distinct_people($names);
    $addresses = count($streets);
    if (flow_kontakt_email_is_role($email) && $people > 1 && $addresses > 1) {
        return 'gemensam företagsadress';
    }
    if ($n >= 3 && $people >= 3 && $addresses > 1) {
        return 'gemensam företagsadress';
    }

    return '';
}

/**
 * Ett undantag från mejlregeln loggas som info (grönt), aldrig som gult «hoppades över».
 * Inga mejladresser i loggen, bara kontakt-id.
 *
 * @param list<string> $ids
 */
function flow_kontakt_merge_exception_log(array $ids, string $reason): void
{
    if ((int) ($GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY'] ?? 0) > 0 || $reason === '') {
        return;
    }
    $ids = array_values(array_unique(array_filter(array_map('trim', $ids), static fn(string $id): bool => $id !== '')));
    sort($ids, SORT_STRING);
    if (count($ids) < 2) {
        return;
    }
    $sig = 'email|' . implode(',', $ids) . '|' . $reason;
    if (isset($GLOBALS['_FLOW_KONTAKT_MERGE_EXC'][$sig]) || !function_exists('flow_log_app_error')) {
        return;
    }
    $GLOBALS['_FLOW_KONTAKT_MERGE_EXC'][$sig] = true;
    flow_log_app_error(
        'kontakter',
        'Hopslagning ej gjord (undantag). email. ' . $reason . '. ' . implode(' ', array_slice($ids, 0, 6)) . '.',
        [
            'level' => 'info',
            'no_webhook' => true,
            'skip_request' => true,
            'dedupe_seconds' => 86400,
            'fingerprint' => hash('sha256', 'kontakt_merge_exception|' . $sig),
        ]
    );
}

/**
 * Håller felloggen tyst medan en torr körning anropar find.
 * Objektet lever tills anroparen släpper variabeln.
 */
final class FlowKontaktMergeSkipGuard
{
    public function __construct()
    {
        $GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY'] = (int) ($GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY'] ?? 0) + 1;
    }

    public function __destruct()
    {
        $n = (int) ($GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY'] ?? 0) - 1;
        if ($n <= 0) {
            unset($GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY']);

            return;
        }
        $GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY'] = $n;
    }
}

function flow_kontakt_merge_skip_guard(bool $suppress): ?FlowKontaktMergeSkipGuard
{
    return $suppress ? new FlowKontaktMergeSkipGuard() : null;
}

function flow_kontakt_merge_skip_log(string $rule, string $leftId, string $rightId, string $reason): void
{
    if ((int) ($GLOBALS['_FLOW_KONTAKT_SKIP_LOG_DRY'] ?? 0) > 0) {
        return;
    }
    $leftId = trim($leftId);
    $rightId = trim($rightId);
    $reason = trim($reason);
    if ($reason === '') {
        return;
    }
    if ($leftId === '') {
        $leftId = 'ny';
    }
    if ($rightId === '') {
        $rightId = 'ny';
    }
    $ids = [$leftId, $rightId];
    sort($ids, SORT_STRING);
    $sig = $rule . '|' . $ids[0] . '|' . $ids[1] . '|' . $reason;
    if (!isset($GLOBALS['_FLOW_KONTAKT_MERGE_SKIP']) || !is_array($GLOBALS['_FLOW_KONTAKT_MERGE_SKIP'])) {
        $GLOBALS['_FLOW_KONTAKT_MERGE_SKIP'] = [];
    }
    if (isset($GLOBALS['_FLOW_KONTAKT_MERGE_SKIP'][$sig])) {
        return;
    }
    $GLOBALS['_FLOW_KONTAKT_MERGE_SKIP'][$sig] = true;
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    flow_log_app_error(
        'kontakter',
        'Hopslagning hoppades över. ' . $rule . '. ' . $reason . '. ' . $ids[0] . ' ' . $ids[1] . '.',
        [
            'level' => 'info',
            'no_webhook' => true,
            'skip_request' => true,
            'dedupe_seconds' => 86400,
            'fingerprint' => hash('sha256', 'kontakt_merge_skip|' . $sig),
        ]
    );
}

function flow_kontakt_email_is_staff_or_platform(string $email): bool
{
    $email = flow_kontakt_email($email);
    if ($email === '') {
        return false;
    }
    if (flow_kontakt_address_blocked($email)) {
        return true;
    }
    foreach (flow_kontakt_staff_directory() as $staff) {
        if ((string) ($staff['email'] ?? '') !== '' && (string) $staff['email'] === $email) {
            return true;
        }
    }
    $local = (string) strstr($email, '@', true);
    return preg_match('/^(?:noreply|no-reply|donotreply|info|support|admin|personal|staff)(?:[.+_-]|$)/', $local) === 1;
}

/** @param array<string, mixed> $row */
function flow_kontakt_row_is_brf(array $row): bool
{
    $names = flow_kontakt_row_owner_names($row);
    $top = trim((string) ($row['name'] ?? ''));
    if ($top !== '') {
        $names[] = $top;
    }
    foreach ($names as $name) {
        if (flow_kontakt_customer_company_name($name)) {
            return true;
        }
    }
    return false;
}

/** @param array<string, mixed> $row @return list<string> */
function flow_kontakt_row_owner_names(array $row): array
{
    $names = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name !== '') {
            $names[] = $name;
        }
    }
    if ($names === []) {
        $top = trim((string) ($row['name'] ?? ''));
        if ($top !== '') {
            $names[] = $top;
        }
    }
    return $names;
}

/** @param array<string, mixed> $row @return list<string> */
function flow_kontakt_row_emails(array $row): array
{
    $out = [];
    foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $email = flow_kontakt_email((string) ($owner['email'] ?? ''));
        if ($email !== '' && !isset($out[$email])) {
            $out[$email] = true;
        }
    }
    if ($out === []) {
        $email = flow_kontakt_email((string) ($row['email'] ?? ''));
        if ($email !== '') {
            $out[$email] = true;
        }
    }
    return array_keys($out);
}

/**
 * Tom sträng betyder att paret får slås ihop.
 *
 * @param array<string, mixed> $a
 * @param array<string, mixed> $b
 */
function flow_kontakt_dedupe_pair_block(array $a, array $b, string $rule): string
{
    $left = flow_kontakt_row_identity($a);
    $right = flow_kontakt_row_identity($b);
    $aptA = (string) $left['apartment'];
    $aptB = (string) $right['apartment'];
    if ($aptA !== '' && $aptB !== '' && $aptA !== $aptB) {
        return 'olika lägenhetsnummer';
    }
    if ($rule === 'address' && (($aptA === '') !== ($aptB === ''))) {
        return 'lägenhetsnummer bara på en kontakt';
    }
    $brfA = flow_kontakt_row_is_brf($a);
    $brfB = flow_kontakt_row_is_brf($b);
    if ($brfA !== $brfB || ($brfA && $brfB)) {
        return 'brf eller samfällighet';
    }
    if ($rule === 'address') {
        $names = array_merge(flow_kontakt_row_owner_names($a), flow_kontakt_row_owner_names($b));
        if (flow_kontakt_distinct_people($names) > 2) {
            return 'fler än två personer';
        }
    }
    if ($rule === 'email') {
        foreach (array_intersect(flow_kontakt_row_email_keys($a), flow_kontakt_row_email_keys($b)) as $email) {
            if (flow_kontakt_email_is_staff_or_platform($email)) {
                return 'personal eller plattform';
            }
        }
    }
    $addressBlock = flow_kontakt_merge_address_block($a, $b, $rule);
    if ($addressBlock !== '') {
        flow_kontakt_merge_skip_log(
            $rule,
            trim((string) ($a['id'] ?? '')),
            trim((string) ($b['id'] ?? '')),
            $addressBlock
        );

        return $addressBlock;
    }

    return '';
}

function flow_kontakt_dedupe_stamp(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    $ts = strtotime($value);
    return $ts === false ? 0 : $ts;
}

/**
 * Senaste order, bokning, påminnelse eller Help Scout-ärende.
 * Utan sådan aktivitet används kontaktens eget datum.
 *
 * @param array<string, array<string, mixed>> $contacts
 * @return array<string, int>
 */
function flow_kontakt_activity_index(array $contacts, ?FlowStore $store, ?array $only = null): array
{
    // $only: en liten grupp. Ordrar och inkorgstrådar läses då per kontakt i stället för hela tabellen.
    $only = $only === null ? null : array_values(array_filter(array_map(static fn($v): string => trim((string) $v), $only), static fn(string $v): bool => $v !== ''));
    $best = [];
    $seen = [];
    $bump = static function (string $id, string $value) use (&$best, &$seen): void {
        if ($id === '') {
            return;
        }
        $ts = flow_kontakt_dedupe_stamp($value);
        if ($ts <= 0) {
            return;
        }
        $seen[$id] = true;
        if ($ts > ($best[$id] ?? 0)) {
            $best[$id] = $ts;
        }
    };
    if ($store instanceof FlowStore) {
        foreach ($store->listReminders(true) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['contact_id'] ?? ''));
            $bump($id, (string) ($row['updated_at'] ?? ''));
            $bump($id, (string) ($row['created_at'] ?? ''));
            $bump($id, (string) ($row['due_at'] ?? ''));
        }
        foreach ($store->listAllBookings() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['contact_id'] ?? ''));
            $bump($id, (string) ($row['starts_at'] ?? ''));
            $bump($id, (string) ($row['updated_at'] ?? ''));
            $bump($id, (string) ($row['created_at'] ?? ''));
        }
    }
    $purchaseRows = static function () use ($only): iterable {
        if ($only !== null && function_exists('flow_purchase_for_contact')) {
            foreach ($only as $oid) {
                // Orderaktiviteten är bara ett urval. Saknas contact_id-kolumnen (grundtabellen före tickens DDL) hoppar vi över ordrarna.
                try {
                    $rows = flow_purchase_for_contact($oid);
                } catch (PDOException) {
                    return;
                }
                foreach ($rows as $row) {
                    yield $row;
                }
            }

            return;
        }
        foreach (flow_purchase_all() as $row) {
            yield $row;
        }
    };
    if (function_exists('flow_purchase_all') && (!function_exists('flow_purchase_sql_live') || flow_purchase_sql_live() instanceof PDO)) {
        foreach ($purchaseRows() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['contact_id'] ?? ''));
            $bump($id, (string) ($row['updated_at'] ?? ''));
            $bump($id, (string) ($row['created_at'] ?? ''));
            $bump($id, (string) ($row['closed_at'] ?? ''));
        }
    }
    if (flow_kontakt_hs_enabled() && function_exists('flow_hs_import_index_stream')) {
        foreach (flow_hs_import_index_stream() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bump(trim((string) ($row['contact_id'] ?? '')), (string) ($row['updated_at'] ?? ''));
        }
    }
    $inboxLive = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    $threadRows = static function () use ($only, $inboxLive): iterable {
        if ($only !== null && $inboxLive instanceof FlowPdoInkorgStore && method_exists($inboxLive, 'threadsForContact')) {
            foreach ($only as $oid) {
                foreach ($inboxLive->threadsForContact($oid) as $row) {
                    yield $row;
                }
            }

            return;
        }
        foreach (flow_inkorg_threads_meta() as $row) {
            yield $row;
        }
    };
    if ($inboxLive !== null && function_exists('flow_inkorg_threads_meta')) {
        foreach ($threadRows() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $bump(trim((string) ($row['contact_id'] ?? '')), (string) ($row['updated_at'] ?? ''));
        }
    }
    foreach ($contacts as $id => $row) {
        $id = (string) $id;
        if (!is_array($row) || isset($seen[$id])) {
            continue;
        }
        $bump($id, (string) ($row['updated_at'] ?? ''));
        $bump($id, (string) ($row['created_at'] ?? ''));
    }
    return $best;
}

/**
 * @param array<string, array<string, mixed>> $contacts
 * @param array<string, int> $activity
 * @param list<string> $ids
 */
function flow_kontakt_dedupe_winner(array $contacts, array $activity, array $ids): string
{
    $winner = (string) $ids[0];
    foreach ($ids as $id) {
        $id = (string) $id;
        $have = $activity[$winner] ?? 0;
        $next = $activity[$id] ?? 0;
        if ($next > $have) {
            $winner = $id;
            continue;
        }
        if ($next < $have) {
            continue;
        }
        $winnerStreet = trim((string) ($contacts[$winner]['street_key'] ?? ''));
        $nextStreet = trim((string) ($contacts[$id]['street_key'] ?? ''));
        if ($winnerStreet === '' && $nextStreet !== '') {
            $winner = $id;
        }
    }
    return $winner;
}

/**
 * @param array<string, string> $parent
 */
function flow_kontakt_dedupe_find(array &$parent, string $id): string
{
    if (($parent[$id] ?? $id) !== $id) {
        $parent[$id] = flow_kontakt_dedupe_find($parent, $parent[$id]);
    }
    return $parent[$id] ?? $id;
}

/**
 * @param array<string, array<string, mixed>> $contacts
 * @return array{merges:list<array{from:string,to:string,rule:string,reason:string}>,uncertain:list<array{ids:list<string>,rule:string,reason:string}>,needs_review:list<array{ids:list<string>,rule:string,reason:string}>}
 */
function flow_kontakt_dedupe_plan(array $contacts, ?FlowStore $store = null): array
{
    $rows = [];
    foreach ($contacts as $id => $row) {
        if (is_array($row)) {
            $row['id'] = (string) ($row['id'] ?? $id);
            $rows[(string) $id] = $row;
        }
    }
    $activity = flow_kontakt_activity_index($rows, $store);
    $merges = [];
    $uncertain = [];
    $needsReview = [];
    $parent = [];
    foreach (array_keys($rows) as $id) {
        $parent[$id] = $id;
    }
    $noteUncertain = static function (array $ids, string $rule, string $reason) use (&$uncertain): void {
        $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => $id !== '')));
        sort($ids);
        if (count($ids) < 2 || $reason === '') {
            return;
        }
        $uncertain[] = ['ids' => $ids, 'rule' => $rule, 'reason' => $reason];
    };
    $noteReview = static function (array $ids, string $reason) use (&$needsReview): void {
        $ids = array_values(array_unique(array_filter($ids, static fn(string $id): bool => $id !== '')));
        sort($ids);
        if (count($ids) < 2 || $reason === '') {
            return;
        }
        $needsReview[] = ['ids' => $ids, 'rule' => 'address', 'reason' => $reason];
    };
    $buckets = [];
    foreach ($rows as $id => $row) {
        $identity = flow_kontakt_row_identity($row);
        if ($identity['key'] === '') {
            continue;
        }
        $buckets[$identity['key']][] = $id;
    }
    foreach ($buckets as $ids) {
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $block = flow_kontakt_dedupe_pair_block($rows[$ids[$i]], $rows[$ids[$j]], 'address');
                if ($block !== '') {
                    $noteUncertain([(string) $ids[$i], (string) $ids[$j]], 'address', $block);
                    continue;
                }
                $left = flow_kontakt_dedupe_find($parent, (string) $ids[$i]);
                $right = flow_kontakt_dedupe_find($parent, (string) $ids[$j]);
                if ($left !== $right) {
                    $parent[$right] = $left;
                }
            }
        }
    }
    $clusters = [];
    $grouped = [];
    foreach ($buckets as $ids) {
        foreach ($ids as $id) {
            $grouped[(string) $id] = true;
        }
    }
    foreach (array_keys($grouped) as $id) {
        $clusters[flow_kontakt_dedupe_find($parent, (string) $id)][] = (string) $id;
    }
    $consumed = [];
    foreach ($clusters as $members) {
        if (count($members) < 2) {
            continue;
        }
        $winner = flow_kontakt_dedupe_winner($rows, $activity, $members);
        foreach ($members as $id) {
            if ($id === $winner) {
                continue;
            }
            $merges[] = ['from' => $id, 'to' => $winner, 'rule' => 'address', 'reason' => 'samma adress'];
            $consumed[$id] = true;
        }
    }
    $emailBuckets = [];
    foreach ($rows as $id => $row) {
        if (isset($consumed[$id])) {
            continue;
        }
        foreach (flow_kontakt_row_email_keys($row) as $email) {
            if (flow_kontakt_email_is_staff_or_platform($email) || flow_kontakt_email_is_form_or_noreply($email) || flow_kontakt_email_is_own_domain($email)) {
                $emailBuckets['staff:' . $email][] = $id;
                continue;
            }
            $emailBuckets[$email][] = $id;
        }
    }
    foreach ($emailBuckets as $key => $ids) {
        $ids = array_values(array_unique($ids));
        if (count($ids) < 2) {
            continue;
        }
        if (str_starts_with((string) $key, 'staff:')) {
            $noteUncertain($ids, 'email', 'personal eller plattform');
            continue;
        }
        $groupBlock = flow_kontakt_same_email_group_block(array_map(static fn($id): array => $rows[$id], $ids), (string) $key);
        if ($groupBlock !== '') {
            $noteUncertain($ids, 'email', $groupBlock);
            flow_kontakt_merge_exception_log(array_map('strval', $ids), $groupBlock);
            continue;
        }
        $emailParent = [];
        foreach ($ids as $id) {
            $emailParent[$id] = $id;
        }
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $block = flow_kontakt_dedupe_pair_block($rows[$ids[$i]], $rows[$ids[$j]], 'email');
                if ($block !== '') {
                    $noteUncertain([(string) $ids[$i], (string) $ids[$j]], 'email', $block);
                    continue;
                }
                $left = flow_kontakt_dedupe_find($emailParent, (string) $ids[$i]);
                $right = flow_kontakt_dedupe_find($emailParent, (string) $ids[$j]);
                if ($left !== $right) {
                    $emailParent[$right] = $left;
                }
            }
        }
        $emailClusters = [];
        foreach ($ids as $id) {
            $emailClusters[flow_kontakt_dedupe_find($emailParent, (string) $id)][] = (string) $id;
        }
        foreach ($emailClusters as $members) {
            if (count($members) < 2) {
                continue;
            }
            $winner = flow_kontakt_dedupe_winner($rows, $activity, $members);
            foreach ($members as $id) {
                if ($id === $winner || isset($consumed[$id])) {
                    continue;
                }
                $merges[] = ['from' => $id, 'to' => $winner, 'rule' => 'email', 'reason' => 'samma e-post'];
                $consumed[$id] = true;
            }
        }
    }
    $locBuckets = [];
    foreach ($rows as $id => $row) {
        if (isset($consumed[$id])) {
            continue;
        }
        $loc = flow_kontakt_effective_street_key((string) ($row['street'] ?? ''), (string) ($row['street_key'] ?? ''));
        if ($loc === '') {
            continue;
        }
        $locBuckets[$loc][] = $id;
    }
    foreach ($locBuckets as $ids) {
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $left = $rows[$ids[$i]];
                $right = $rows[$ids[$j]];
                $postalA = (string) ($left['postal_code'] ?? '');
                $postalB = (string) ($right['postal_code'] ?? '');
                $cityA = (string) ($left['city'] ?? '');
                $cityB = (string) ($right['city'] ?? '');
                if (flow_kontakt_place_confirmed($postalA, $cityA, $postalB, $cityB)) {
                    continue;
                }
                if (flow_kontakt_postal($postalA) !== '' && flow_kontakt_postal($postalB) !== '') {
                    continue;
                }
                $townA = flow_kontakt_city_key($cityA);
                $townB = flow_kontakt_city_key($cityB);
                $reason = ($townA !== '' && $townB !== '' && $townA !== $townB)
                    ? 'saknar postnummer och orten skiljer'
                    : 'saknar postnummer och ort';
                $noteReview([(string) $ids[$i], (string) $ids[$j]], $reason);
            }
        }
    }
    return [
        'merges' => $merges,
        'uncertain' => flow_kontakt_dedupe_unique_uncertain($uncertain),
        'needs_review' => flow_kontakt_dedupe_unique_uncertain($needsReview),
    ];
}

/**
 * @param list<array{ids:list<string>,rule:string,reason:string}> $rows
 * @return list<array{ids:list<string>,rule:string,reason:string}>
 */
function flow_kontakt_dedupe_unique_uncertain(array $rows): array
{
    $out = [];
    $seen = [];
    foreach ($rows as $row) {
        $ids = $row['ids'];
        sort($ids);
        $sig = $row['rule'] . '|' . $row['reason'] . '|' . implode(',', $ids);
        if (isset($seen[$sig])) {
            continue;
        }
        $seen[$sig] = true;
        $out[] = ['ids' => $ids, 'rule' => $row['rule'], 'reason' => $row['reason']];
    }
    return $out;
}

function flow_kontakt_phone_display(string $phone): string
{
    $phone = flow_kontakt_phone($phone);
    if (preg_match('/^\+46(\d{8,10})$/', $phone, $m) === 1) {
        $local = '0' . $m[1];
        if (strlen($local) >= 4) {
            return substr($local, 0, 3) . '-' . substr($local, 3);
        }
        return $local;
    }
    return trim($phone);
}

/** @param array<string, mixed> $row */
function flow_kontakt_removal_line(array $row, ?string $date = null): string
{
    $date = $date ?? substr((function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s')), 0, 10);
    $names = flow_kontakt_row_owner_names($row);
    $parts = [];
    if ($names !== []) {
        $parts[] = implode(' och ', $names);
    }
    $street = trim((string) ($row['street'] ?? ''));
    if ($street !== '') {
        $parts[] = $street;
    }
    $city = trim((string) ($row['city'] ?? ''));
    if ($city !== '') {
        $parts[] = $city;
    }
    $email = flow_kontakt_row_email($row);
    if ($email !== '') {
        $parts[] = $email;
    }
    $phone = flow_kontakt_phone_display(flow_kontakt_row_phone($row));
    if ($phone !== '') {
        $parts[] = $phone;
    }
    foreach (flow_kontakt_external_ref_labels($row) as $ref) {
        $parts[] = $ref;
    }
    if ($parts === []) {
        return '';
    }
    return $date . ' sammanslagen: ' . implode(', ', $parts);
}

function flow_kontakt_append_ovrigt(string $current, string $extra): string
{
    $current = trim($current);
    $extra = trim($extra);
    if ($extra === '') {
        return $current;
    }
    if ($current === '') {
        return $extra;
    }
    if (str_contains($current, $extra)) {
        return $current;
    }
    return $current . "\n" . $extra;
}

/**
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $drop
 * @return array<string, mixed>
 */
function flow_kontakt_merge_rows(array $keep, array $drop, string $rule): array
{
    $before = $keep;
    $history = flow_kontakt_append_ovrigt((string) ($keep['ovrigt'] ?? ''), (string) ($drop['ovrigt'] ?? ''));
    $line = flow_kontakt_removal_line($drop);
    $keep['ovrigt'] = flow_kontakt_append_ovrigt($history, $line);
    if (trim((string) ($keep['street_key'] ?? '')) === '' && trim((string) ($drop['street_key'] ?? '')) !== '') {
        foreach (['street', 'street_key', 'postal_code', 'city', 'fastighetsbeteckning'] as $field) {
            if (trim((string) ($keep[$field] ?? '')) === '') {
                $keep[$field] = (string) ($drop[$field] ?? '');
            }
        }
    }
    if ($rule === 'address') {
        $keep = flow_kontakt_merge_address_owners($keep, $drop);
    } else {
        $keep = flow_kontakt_fill_contact_channel($keep, $drop);
    }
    $keep = flow_kontakt_keep_personnummer($keep, $drop);
    $keep = flow_kontakt_preserve_external_refs($keep, $before);
    $keep['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    return $keep;
}

/**
 * Personnumret stannar på kontakten. Det skrivs inte i Övrigt och inte i loggen.
 *
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $drop
 * @return array<string, mixed>
 */
function flow_kontakt_keep_personnummer(array $keep, array $drop): array
{
    $owners = [];
    foreach (is_array($keep['owners'] ?? null) ? $keep['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }
    if ($owners === []) {
        $owners = [['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => '']];
    }
    foreach (is_array($drop['owners'] ?? null) ? $drop['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $pnr = trim((string) ($owner['personnummer'] ?? ''));
        if ($pnr === '') {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        $placed = false;
        foreach ($owners as $i => $have) {
            $haveName = trim((string) ($have['name'] ?? ''));
            $same = $name !== '' && $haveName !== '' && function_exists('flow_kontakt_names_same') && flow_kontakt_names_same($name, $haveName);
            if (!$same) {
                continue;
            }
            if (trim((string) ($have['personnummer'] ?? '')) === '') {
                $owners[$i]['personnummer'] = $pnr;
            }
            $placed = true;
            break;
        }
        if ($placed || count($owners) >= 2) {
            continue;
        }
        $email = flow_kontakt_email((string) ($owner['email'] ?? ''));
        if ($email !== '' && flow_kontakt_email_is_staff_or_platform($email)) {
            $email = '';
        }
        $owners[] = [
            'name' => $name,
            'personnummer' => $pnr,
            'contact' => false,
            'email' => $email,
            'phone' => '',
        ];
    }
    $keep['owners'] = $owners;
    return $keep;
}

/**
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $drop
 * @return array<string, mixed>
 */
function flow_kontakt_merge_address_owners(array $keep, array $drop): array
{
    $owners = [];
    foreach (is_array($keep['owners'] ?? null) ? $keep['owners'] : [] as $owner) {
        if (is_array($owner)) {
            $owners[] = $owner;
        }
    }
    if ($owners === []) {
        $owners = [['name' => '', 'personnummer' => '', 'contact' => true, 'email' => '', 'phone' => '']];
    }
    foreach (is_array($drop['owners'] ?? null) ? $drop['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        $pnr = trim((string) ($owner['personnummer'] ?? ''));
        $placed = false;
        foreach ($owners as $i => $have) {
            $haveName = trim((string) ($have['name'] ?? ''));
            if ($name !== '' && $haveName !== '' && function_exists('flow_kontakt_names_same') && flow_kontakt_names_same($name, $haveName)) {
                if ($pnr !== '' && trim((string) ($have['personnummer'] ?? '')) === '') {
                    $owners[$i]['personnummer'] = $pnr;
                }
                $placed = true;
                break;
            }
        }
        if ($placed || $name === '') {
            continue;
        }
        if (count($owners) >= 2) {
            continue;
        }
        $email = flow_kontakt_email((string) ($owner['email'] ?? ''));
        if ($email !== '' && flow_kontakt_email_is_staff_or_platform($email)) {
            $email = '';
        }
        $owners[] = [
            'name' => $name,
            'personnummer' => $pnr,
            'contact' => false,
            'email' => $email,
            'phone' => '',
        ];
    }
    $keep['owners'] = $owners;
    return flow_kontakt_fill_contact_channel($keep, $drop);
}

/**
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $drop
 * @return array<string, mixed>
 */
function flow_kontakt_fill_contact_channel(array $keep, array $drop): array
{
    $owners = is_array($keep['owners'] ?? null) ? array_values($keep['owners']) : [];
    if ($owners === [] || !is_array($owners[0])) {
        return $keep;
    }
    $slot = 0;
    foreach ($owners as $i => $owner) {
        if (is_array($owner) && !empty($owner['contact'])) {
            $slot = $i;
            break;
        }
    }
    $email = flow_kontakt_email((string) ($owners[$slot]['email'] ?? ''));
    $phone = flow_kontakt_phone((string) ($owners[$slot]['phone'] ?? ''));
    if ($email === '') {
        $email = flow_kontakt_row_email($drop);
        if ($email !== '' && !flow_kontakt_email_is_staff_or_platform($email)) {
            $owners[$slot]['email'] = $email;
        }
    }
    if ($phone === '') {
        $phone = flow_kontakt_row_phone($drop);
        if ($phone !== '') {
            $owners[$slot]['phone'] = $phone;
        }
    }
    $keep['owners'] = $owners;
    return $keep;
}

/**
 * Slår ihop i minnet. Returnerar de hopslagningar som gjordes.
 *
 * @param array<string, array<string, mixed>> $contacts
 * @return list<array{from:string,to:string,rule:string,reason:string}>
 */
function flow_kontakt_dedupe_fold(array &$contacts, ?FlowStore $store = null): array
{
    $plan = flow_kontakt_dedupe_plan($contacts, $store);
    foreach ($plan['merges'] as $merge) {
        $from = (string) $merge['from'];
        $to = (string) $merge['to'];
        if (!isset($contacts[$from], $contacts[$to]) || !is_array($contacts[$from]) || !is_array($contacts[$to])) {
            continue;
        }
        $rule = (string) $merge['rule'];
        $block = flow_kontakt_merge_address_block($contacts[$to], $contacts[$from], $rule);
        if ($block !== '') {
            flow_kontakt_merge_skip_log($rule, $from, $to, $block);
            continue;
        }
        $contacts[$to] = flow_kontakt_merge_rows($contacts[$to], $contacts[$from], (string) $merge['rule']);
        $contacts[$to]['id'] = $to;
        unset($contacts[$from]);
    }
    return $plan['merges'];
}

/**
 * @param array<string, array<string, mixed>> $contacts
 */
/** Testkontakt får inte bli träff för en riktig kund. */
function flow_kontakt_match_blocks_test(array $candidate, array $row): bool
{
    if (!function_exists('flow_inkorg_contact_is_test') || !flow_inkorg_contact_is_test($row)) {
        return false;
    }
    if (flow_inkorg_contact_is_test($candidate)) {
        return false;
    }
    $sawReal = false;
    foreach (flow_kontakt_row_emails($candidate) as $email) {
        if (flow_kontakt_email_is_staff_or_platform($email)) {
            continue;
        }
        if (function_exists('flow_inkorg_email_is_test') && flow_inkorg_email_is_test($email)) {
            continue;
        }
        $sawReal = true;
        break;
    }
    if ($sawReal) {
        return true;
    }
    if (flow_kontakt_row_emails($candidate) !== []) {
        return false;
    }
    foreach (flow_kontakt_row_owner_names($candidate) as $name) {
        if (function_exists('flow_auto_test_name') && flow_auto_test_name($name)) {
            return false;
        }
        if (trim($name) !== '') {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, array<string, mixed>> $contacts
 * @param list<string> $hits
 */
function flow_kontakt_dedupe_pick(array $contacts, array $hits): ?string
{
    $hits = array_values(array_unique($hits));
    if ($hits === []) {
        return null;
    }
    if (count($hits) === 1) {
        return $hits[0];
    }
    $activity = flow_kontakt_activity_index($contacts, function_exists('flow_store') ? flow_store() : null, count($hits) <= 5 ? $hits : null);

    return flow_kontakt_dedupe_winner($contacts, $activity, $hits);
}

function flow_kontakt_dedupe_match_contact(array $contacts, array $candidate): ?string
{
    $emails = [];
    $candidateEmails = function_exists('flow_kontakt_dup_emails') ? flow_kontakt_dup_emails($candidate) : flow_kontakt_row_emails($candidate);
    foreach ($candidateEmails as $email) {
        if (!flow_kontakt_email_is_staff_or_platform($email)) {
            $emails[] = $email;
        }
    }
    $emailHits = [];
    $emailHolders = [];
    foreach ($emails as $email) {
        foreach ($contacts as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowEmails = function_exists('flow_kontakt_dup_emails') ? flow_kontakt_dup_emails($row) : flow_kontakt_row_emails($row);
            if (!in_array($email, $rowEmails, true)) {
                continue;
            }
            $secondaryOnly = false;
            if (function_exists('flow_kontakt_secondary_list')) {
                $rowSecondary = in_array($email, flow_kontakt_secondary_list($row), true)
                    && !in_array($email, flow_kontakt_row_emails($row), true);
                $candidateSecondary = in_array($email, flow_kontakt_secondary_list($candidate), true)
                    && !in_array($email, flow_kontakt_row_emails($candidate), true);
                $secondaryOnly = $rowSecondary || $candidateSecondary;
            }
            if (!$secondaryOnly && flow_kontakt_dedupe_pair_block($candidate, $row, 'email') !== '') {
                continue;
            }
            if (flow_kontakt_match_blocks_test($candidate, $row)) {
                continue;
            }
            $emailHits[] = (string) $id;
            $emailHolders[$email][] = (string) $id;
        }
    }
    // Undantag från mejlregeln (rolladress, hushåll, över fem) prövas på hela gruppen med kandidaten.
    foreach ($emailHolders as $email => $holderIds) {
        $groupRows = [$candidate];
        foreach ($holderIds as $hid) {
            $groupRows[] = $contacts[$hid];
        }
        $groupBlock = flow_kontakt_same_email_group_block($groupRows, (string) $email);
        if ($groupBlock !== '') {
            flow_kontakt_merge_exception_log(array_merge(['ny'], $holderIds), $groupBlock);
            $emailHits = array_values(array_diff($emailHits, $holderIds));
        }
    }
    if ($emailHits !== []) {
        return flow_kontakt_dedupe_pick($contacts, $emailHits);
    }
    $hits = [];
    $left = flow_kontakt_row_identity($candidate);
    if ($left['key'] !== '') {
        foreach ($contacts as $id => $row) {
            if (!is_array($row)) {
                continue;
            }
            $right = flow_kontakt_row_identity($row);
            if ($right['key'] === '' || $left['key'] !== $right['key']) {
                continue;
            }
            if (flow_kontakt_dedupe_pair_block($candidate, $row, 'address') !== '') {
                continue;
            }
            if (flow_kontakt_match_blocks_test($candidate, $row)) {
                continue;
            }
            if ($emails !== []) {
                $rowEmails = [];
                $have = function_exists('flow_kontakt_dup_emails') ? flow_kontakt_dup_emails($row) : flow_kontakt_row_emails($row);
                foreach ($have as $email) {
                    if (!flow_kontakt_email_is_staff_or_platform($email)) {
                        $rowEmails[] = $email;
                    }
                }
                if ($rowEmails !== [] && array_intersect($emails, $rowEmails) === []) {
                    continue;
                }
            }
            $hits[] = (string) $id;
        }
    }

    return flow_kontakt_dedupe_pick($contacts, $hits);
}

/**
 * @param array<string, mixed> $row
 * @param array<string, mixed> $hint
 * @return array<string, mixed>
 */
function flow_kontakt_take_latest_address(array $row, array $hint): array
{
    $street = trim((string) ($hint['street'] ?? ''));
    $city = trim((string) ($hint['city'] ?? ''));
    if ($street === '') {
        return $row;
    }
    $next = flow_kontakt_address_identity($street, $city !== '' ? $city : (string) ($row['city'] ?? ''));
    $have = flow_kontakt_row_identity($row);
    if ($next['key'] === '' || $next['key'] === $have['key']) {
        return $row;
    }
    if ($next['apartment'] !== $have['apartment']) {
        return $row;
    }
    if ($have['key'] !== '') {
        $previous = $row;
        $previous['owners'] = $row['owners'] ?? [];
        $line = flow_kontakt_removal_line($previous);
        $line = str_replace(' sammanslagen: ', ' tidigare: ', $line);
        $row['ovrigt'] = flow_kontakt_append_ovrigt((string) ($row['ovrigt'] ?? ''), $line);
    }
    $row['street'] = $street;
    $row['street_key'] = (string) ($hint['street_key'] ?? flow_kontakt_street_key($street));
    if (trim((string) ($hint['postal_code'] ?? '')) !== '') {
        $row['postal_code'] = flow_kontakt_postal((string) $hint['postal_code']);
    }
    if ($city !== '') {
        $row['city'] = $city;
    }
    $row['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    return $row;
}

function flow_kontakt_dedupe_log(string $from, string $to, string $rule, string $reason, string $caller = ''): void
{
    if ($from === '' || $to === '' || $from === $to) {
        return;
    }
    $dir = function_exists('flow_data_dir') ? flow_data_dir() : '';
    if ($dir === '') {
        return;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return;
    }
    $payload = [
        'time' => function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s'),
        'from' => $from,
        'to' => $to,
        'rule' => $rule,
        'reason' => $reason,
    ];
    $caller = trim($caller);
    if ($caller !== '') {
        $payload['caller'] = $caller;
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
        return;
    }
    @file_put_contents($dir . '/kontakter-dedupe.log', $json . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * Senaste raderna i kontakter-dedupe.log. Bara tid, id, regel och anropare.
 *
 * @return list<array<string, string>>
 */
function flow_kontakter_dedupe_log_lines(int $limit): array
{
    $limit = max(1, min(200, $limit));
    $dir = function_exists('flow_data_dir') ? flow_data_dir() : '';
    $path = $dir !== '' ? $dir . '/kontakter-dedupe.log' : '';
    if ($path === '' || !is_file($path)) {
        return [];
    }
    $raw = file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($raw)) {
        return [];
    }
    $rows = [];
    foreach ($raw as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            continue;
        }
        $public = [];
        foreach (['time', 'from', 'to', 'rule', 'reason', 'caller'] as $key) {
            if (!array_key_exists($key, $decoded)) {
                continue;
            }
            $value = $decoded[$key];
            if (!is_string($value) && !is_int($value)) {
                continue;
            }
            $public[$key] = (string) $value;
        }
        if ($public === []) {
            continue;
        }
        $rows[] = $public;
    }
    if (count($rows) > $limit) {
        $rows = array_slice($rows, -$limit);
    }

    return array_values($rows);
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_dedupe_log_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $limit = array_key_exists('limit', $input) ? (int) $input['limit'] : 50;
    if ($limit < 1) {
        $limit = 1;
    }
    if ($limit > 200) {
        $limit = 200;
    }

    return [
        'ok' => true,
        'limit' => $limit,
        'lines' => flow_kontakter_dedupe_log_lines($limit),
        'status' => 200,
    ];
}

/**
 * Pekar om lokala contact_id och loggar. Returnerar antalet flyttade länkar.
 *
 * @param list<array{from:string,to:string,rule:string,reason:string}> $merges
 */
function flow_kontakt_dedupe_finish(array $merges, ?FlowStore $store = null): int
{
    if ($merges === []) {
        return 0;
    }
    return (int) flow_kontakt_quiet_call(static function () use ($merges, $store): int {
        $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
        $links = 0;
        $live = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
        foreach ($merges as $merge) {
            $from = (string) ($merge['from'] ?? '');
            $to = (string) ($merge['to'] ?? '');
            if ($from === '' || $to === '' || $from === $to) {
                continue;
            }
            $rule = (string) ($merge['rule'] ?? '');
            if (isset($live[$from], $live[$to]) && is_array($live[$from]) && is_array($live[$to])) {
                $block = flow_kontakt_merge_address_block($live[$to], $live[$from], $rule);
                if ($block !== '') {
                    flow_kontakt_merge_skip_log($rule, $from, $to, $block);
                    continue;
                }
            }
            $links += flow_kontakt_repoint($store instanceof FlowStore ? $store : null, $from, $to);
            flow_kontakt_dedupe_log($from, $to, (string) ($merge['rule'] ?? ''), (string) ($merge['reason'] ?? ''));
        }
        return $links;
    });
}

function flow_kontakt_repoint(?FlowStore $store, string $from, string $to): int
{
    if ($from === '' || $to === '' || $from === $to) {
        return 0;
    }
    $links = 0;
    if ($store instanceof FlowStore) {
        if (class_exists('FlowPdoStore') && $store instanceof FlowPdoStore) {
            // SQL över alla listor; listReminders läser bara standardlistan.
            $stmt = ReminderRepository::prepare($store->pdo(), 'r3c61db5e28');
            $stmt->execute([flow_tenant_param(), $from, 0]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rid) {
                if ((int) $rid > 0) {
                    ReminderRepository::prepare($store->pdo(), 're478168282')->execute([$to, flow_tenant_param(), (int) $rid]);
                    $links++;
                }
            }
            foreach (flow_booking_repository($store->pdo())->idsForContact($from) as $bid) {
                if ((int) $bid > 0) {
                    flow_booking_repository($store->pdo())->setContact((int) $bid, $to);
                    $links++;
                }
            }
        } else {
            foreach ($store->listReminders(true) as $row) {
                $id = is_array($row) && (string) ($row['contact_id'] ?? '') === $from ? (int) ($row['id'] ?? 0) : 0;
                if ($id > 0) {
                    $store->saveReminder($id, ['contact_id' => $to]);
                    $links++;
                }
            }
            foreach ($store->listAllBookings() as $row) {
                $id = is_array($row) && (string) ($row['contact_id'] ?? '') === $from ? (int) ($row['id'] ?? 0) : 0;
                if ($id > 0) {
                    $store->saveBooking($id, ['contact_id' => $to]);
                    $links++;
                }
            }
        }
    }
    if (function_exists('flow_purchase_all') && function_exists('flow_purchase_patch')) {
        $ids = [];
        foreach (flow_purchase_all() as $row) {
            if (is_array($row) && (string) ($row['contact_id'] ?? '') === $from && (int) ($row['reminder_id'] ?? 0) > 0) {
                $ids[] = (int) $row['reminder_id'];
            }
        }
        foreach ($ids as $rid) {
            // Mutatorn läser färsk rad; null = redan flyttad/ändrad, då skrivs inget.
            $res = flow_purchase_patch($rid, static function (array $r) use ($from, $to): ?array {
                if ((string) ($r['contact_id'] ?? '') !== $from) {
                    return null;
                }
                $r['contact_id'] = $to;
                return $r;
            });
            if (is_array($res)) {
                $links++;
            }
        }
    }
    $links += flow_kontakt_repoint_threads($from, $to);
    $links += flow_kontakt_repoint_hs($from, $to);
    $links += flow_kontakt_repoint_inbox_contacts($from, $to);
    $links += flow_kontakt_repoint_notes($from, $to);
    $omsattning = __DIR__ . '/kontakter_omsattning.php';
    if (is_file($omsattning)) {
        require_once $omsattning;
        flow_omsattning_follow($from, $to);
    }
    return $links;
}

function flow_kontakt_repoint_threads(string $from, string $to): int
{
    if (!function_exists('flow_inkorg_threads_meta') || !function_exists('flow_inkorg_thread_write')) {
        return 0;
    }
    $links = 0;
    foreach (flow_inkorg_threads_meta() as $tid => $row) {
        if (!is_array($row) || (string) ($row['contact_id'] ?? '') !== $from) {
            continue;
        }
        flow_inkorg_thread_write((string) $tid, static function (array $thread) use ($to): array {
            $thread['contact_id'] = $to;
            return $thread;
        });
        $links++;
    }
    return $links;
}

function flow_kontakt_repoint_hs(string $from, string $to): int
{
    if (!flow_kontakt_hs_enabled() || !function_exists('flow_hs_import_index_stream') || !function_exists('flow_hs_import_read_conv')) {
        return 0;
    }
    $links = 0;
    $targets = [];
    foreach (flow_hs_import_index_stream() as $tid => $row) {
        if (is_array($row) && (string) ($row['contact_id'] ?? '') === $from) {
            $targets[] = (string) $tid;
        }
    }
    foreach ($targets as $tid) {
        $conv = flow_hs_import_read_conv((string) $tid);
        if (!is_array($conv)) {
            continue;
        }
        $conv['contact_id'] = $to;
        $meta = is_array($conv['meta'] ?? null) ? $conv['meta'] : [];
        $meta['contact_id'] = $to;
        $conv['meta'] = $meta;
        if (flow_hs_import_save_conv($conv) && function_exists('flow_hs_import_index_row') && function_exists('flow_hs_import_index_append')) {
            flow_hs_import_index_append(flow_hs_import_index_row($conv));
            $links++;
        }
    }
    return $links;
}

function flow_kontakt_repoint_inbox_contacts(string $from, string $to): int
{
    if (function_exists('flow_inkorg_contacts_archived') && flow_inkorg_contacts_archived()) {
        return 0;
    }
    if (!function_exists('flow_kontakt_inbox_read') || !function_exists('flow_kontakt_inbox_locked')) {
        return 0;
    }
    if (!flow_kontakter_writes_sql_only() && !function_exists('flow_inkorg_locked')) {
        return 0;
    }
    $rows = flow_kontakt_inbox_read();
    if ($rows === []) {
        return 0;
    }
    $data = ['contacts' => $rows];
    $links = 0;
    foreach ($data['contacts'] as $id => $row) {
        if (!is_array($row)) {
            continue;
        }
        $hit = false;
        if ((string) ($row['contact_id'] ?? '') === $from) {
            $row['contact_id'] = $to;
            $hit = true;
        }
        $notes = (string) ($row['notes'] ?? '');
        if ($notes !== '' && str_contains($notes, $from)) {
            $row['notes'] = str_replace($from, $to, $notes);
            $hit = true;
        }
        if ($hit) {
            $links++;
        }
        $data['contacts'][$id] = $row;
    }
    if ($links === 0) {
        return 0;
    }
    flow_kontakt_inbox_locked(static function (?array $current) use ($data): array {
        unset($current);
        return [null, $data];
    });
    return $links;
}

function flow_kontakt_repoint_notes(string $from, string $to): int
{
    if (!function_exists('flow_notes_load') || !function_exists('flow_notes_mutate')) {
        return 0;
    }
    $loaded = flow_notes_load();
    $notes = is_array($loaded['notes'] ?? null) ? $loaded['notes'] : [];
    $links = 0;
    foreach ($notes as $row) {
        if (!is_array($row)) {
            continue;
        }
        if ((string) ($row['contact_id'] ?? '') === $from || str_contains((string) ($row['body'] ?? ''), $from) || str_contains((string) ($row['title'] ?? ''), $from)) {
            $links++;
        }
    }
    if ($links === 0) {
        return 0;
    }
    flow_notes_mutate(static function (array &$data) use ($from, $to): null {
        foreach ($data['notes'] as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((string) ($row['contact_id'] ?? '') === $from) {
                $row['contact_id'] = $to;
            }
            $body = (string) ($row['body'] ?? '');
            if ($body !== '' && str_contains($body, $from)) {
                $row['body'] = str_replace($from, $to, $body);
            }
            $title = (string) ($row['title'] ?? '');
            if ($title !== '' && str_contains($title, $from)) {
                $row['title'] = str_replace($from, $to, $title);
            }
            $data['notes'][$i] = $row;
        }
        return null;
    });
    return $links;
}

/** @param list<array{from:string,to:string,rule:string,reason:string}> $merges */
function flow_kontakt_dedupe_follow(string $id, array $merges): string
{
    $map = [];
    foreach ($merges as $merge) {
        $map[(string) ($merge['from'] ?? '')] = (string) ($merge['to'] ?? '');
    }
    $guard = 0;
    while (isset($map[$id]) && $map[$id] !== '' && $map[$id] !== $id && $guard < 20) {
        $id = $map[$id];
        $guard++;
    }
    return $id;
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_dedupe(array $input, ?FlowStore $store = null): array
{
    return flow_kontakt_quiet_call(static function () use ($input, $store): array {
        $store = $store ?? (function_exists('flow_store') ? flow_store() : null);
        $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
        $skipLog = flow_kontakt_merge_skip_guard($dry);
        $allowMass = function_exists('flow_kontakt_allow_mass') ? flow_kontakt_allow_mass($input) : false;
        $contacts = function_exists('flow_kontakter_load') ? flow_kontakter_load() : [];
        $plan = flow_kontakt_dedupe_plan($contacts, $store instanceof FlowStore ? $store : null);
        $preview = $contacts;
        flow_kontakt_dedupe_fold($preview, $store instanceof FlowStore ? $store : null);
        $drop = 0;
        foreach ($contacts as $id => $_row) {
            if (!isset($preview[$id])) {
                $drop++;
            }
        }
        $total = count($contacts);
        $blocked = function_exists('flow_kontakter_mass_delete_blocked')
            ? flow_kontakter_mass_delete_blocked($total, $drop)
            : false;
        if (!$dry && $blocked && !$allowMass) {
            $needsReview = is_array($plan['needs_review'] ?? null) ? $plan['needs_review'] : [];

            return [
                'ok' => false,
                'dry' => false,
                'error' => function_exists('flow_kontakter_mass_delete_error')
                    ? flow_kontakter_mass_delete_error($total, $drop)
                    : 'Raderingen stoppades.',
                'blocked' => true,
                'merges' => $plan['merges'],
                'uncertain' => $plan['uncertain'],
                'needs_review' => $needsReview,
                'counts' => [
                    'merges' => count($plan['merges']),
                    'uncertain' => count($plan['uncertain']),
                    'needs_review' => count($needsReview),
                    'would_remove' => $drop,
                    'removed' => 0,
                    'blocked' => 1,
                ],
            ];
        }
        $links = 0;
        if (!$dry && $plan['merges'] !== [] && function_exists('flow_kontakter_mutate')) {
            $applied = flow_kontakter_mutate(static function (array &$live) use ($store): array {
                return flow_kontakt_dedupe_fold($live, $store instanceof FlowStore ? $store : null);
            }, $allowMass);
            $applied = is_array($applied) ? $applied : [];
            $links = flow_kontakt_dedupe_finish($applied, $store instanceof FlowStore ? $store : null);
            $plan['merges'] = $applied;
        }
        $address = 0;
        $email = 0;
        foreach ($plan['merges'] as $merge) {
            $rule = (string) ($merge['rule'] ?? '');
            if ($rule === 'address') {
                $address++;
            } elseif ($rule === 'email') {
                $email++;
            }
        }
        $needsReview = is_array($plan['needs_review'] ?? null) ? $plan['needs_review'] : [];
        $counts = [
            'merges' => count($plan['merges']),
            'uncertain' => count($plan['uncertain']),
            'needs_review' => count($needsReview),
            'would_remove' => $drop,
            'blocked' => $blocked ? 1 : 0,
        ];
        if (!$dry) {
            $counts['merged_address'] = $address;
            $counts['merged_email'] = $email;
            $counts['removed'] = count($plan['merges']);
            $counts['links_moved'] = $links;
        }
        return [
            'ok' => true,
            'dry' => $dry,
            'blocked' => $blocked,
            'merges' => $plan['merges'],
            'uncertain' => $plan['uncertain'],
            'needs_review' => $needsReview,
            'counts' => $counts,
        ];
    });
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_dedupe_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_kontakter_dedupe($input);
    $result = function_exists('flow_kontakt_strip_secrets') ? flow_kontakt_strip_secrets($result) : $result;
    $result['status'] = !empty($result['ok']) ? 200 : 400;
    return $result;
}

/**
 * Slår ihop två kontaktrader med samma mejl utan att tappa något (KOM-180).
 * Bygger på flow_kontakt_merge_rows (Övrigt-rad, personnummer, externa id) och lägger till det regeln
 * 'email' annars tappar: andra ägaren, sekundära mejl och telefonnummer. Det som inte får plats i
 * fälten skrivs i Övrigt (aldrig personnummer).
 *
 * @param array<string, mixed> $keep
 * @param array<string, mixed> $drop
 * @return array<string, mixed>
 */
function flow_kontakt_merge_rows_lossless(array $keep, array $drop): array
{
    $out = flow_kontakt_merge_rows($keep, $drop, 'email');
    $extra = [];
    // Ägare och kontaktperson: andra ägaren in om det finns plats, annars i Övrigt.
    $have = flow_kontakt_row_owner_names($out);
    $owners = is_array($out['owners'] ?? null) ? array_values($out['owners']) : [];
    foreach (is_array($drop['owners'] ?? null) ? $drop['owners'] : [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $name = trim((string) ($owner['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $known = false;
        foreach ($have as $h) {
            if (flow_kontakt_names_same($name, $h)) {
                $known = true;
                break;
            }
        }
        if ($known) {
            continue;
        }
        if (count($owners) < 2) {
            $owners[] = ['name' => $name, 'personnummer' => trim((string) ($owner['personnummer'] ?? '')), 'contact' => false, 'email' => '', 'phone' => ''];
            $have[] = $name;
        } else {
            $extra[] = 'ägare ' . $name;
        }
    }
    if ($owners !== []) {
        $out['owners'] = $owners;
    }
    // Mejl: tomma platser email2 och email3, resten i Övrigt.
    $haveMail = flow_kontakt_row_email_keys($out);
    foreach (flow_kontakt_row_email_keys($drop) as $mail) {
        if (in_array($mail, $haveMail, true)) {
            continue;
        }
        $placed = false;
        foreach (['email2', 'email3'] as $slot) {
            if (trim((string) ($out[$slot] ?? '')) === '') {
                $out[$slot] = $mail;
                $placed = true;
                break;
            }
        }
        if (!$placed) {
            $extra[] = 'mejl ' . $mail;
        }
        $haveMail[] = $mail;
    }
    // Telefon: ägarnas, rad och phone2. Tom plats phone2, resten i Övrigt.
    $phones = static function (array $row): array {
        $list = [];
        foreach (is_array($row['owners'] ?? null) ? $row['owners'] : [] as $o) {
            if (is_array($o)) {
                $list[] = (string) ($o['phone'] ?? '');
                $list[] = (string) ($o['phone2'] ?? '');
            }
        }
        $list[] = (string) ($row['phone'] ?? '');
        $list[] = (string) ($row['phone2'] ?? '');
        $norm = [];
        foreach ($list as $raw) {
            $n = flow_kontakt_phone($raw);
            if ($n !== '' && !in_array($n, $norm, true)) {
                $norm[] = $n;
            }
        }
        return $norm;
    };
    $havePhone = $phones($out);
    foreach ($phones($drop) as $phone) {
        if (in_array($phone, $havePhone, true)) {
            continue;
        }
        if (trim((string) ($out['phone2'] ?? '')) === '') {
            $out['phone2'] = $phone;
        } else {
            $extra[] = 'tel ' . flow_kontakt_phone_display($phone);
        }
        $havePhone[] = $phone;
    }
    if ($extra !== []) {
        $date = substr((function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s')), 0, 10);
        $out['ovrigt'] = flow_kontakt_append_ovrigt((string) ($out['ovrigt'] ?? ''), $date . ' från sammanslagen kontakt: ' . implode(', ', $extra));
    }

    return $out;
}

/**
 * Slår ihop EN grupp kontakter med samma mejl (KOM-180). Rör bara gruppen.
 * Regel och undantag prövas här (flow_kontakt_same_email_group_block, brf och lägenhetsnummer per par).
 * Vinnaren väljs som dedupen gör (mest aktivitet). Förlorarna slås in i vinnaren: raden (flow_kontakt_merge_rows_lossless),
 * alla kopplingar (flow_contacts_merge_link_ops: ärenden, offerter, ordrar, påminnelser, bokningar, e-signeringar,
 * anteckningar m.fl., plus flow_kontakt_repoint) med ångerlogg (contacts_merge_undo), removal_line i Övrigt och
 * kontakter-dedupe.log. Ingen rå DELETE: raden tas bort av registrets egen hopslagning.
 *
 * @param list<string> $ids Kontakt-id i gruppen
 * @return array<string, mixed> ok, dry, merged, winner, losers, skipped, counts (kopplingar per typ)
 */
function flow_kontakt_email_merge_group(array $ids, string $email = '', bool $dry = true): array
{
    if (isset($GLOBALS['_FLOW_MERGE_META'])) {
        return flow_kontakt_email_merge_group_run($ids, $email, $dry);
    }
    // Tabellmetadata (tabeller, kolumner, nycklar) slås upp en gång per grupp, inte per förlorare och fas.
    // DDL mitt i körningen ses inte. Läses i flow_contacts_merge_tables/_columns/_primary.
    $GLOBALS['_FLOW_MERGE_META'] = ['t' => null, 'c' => [], 'p' => []];
    try {
        return flow_kontakt_email_merge_group_run($ids, $email, $dry);
    } finally {
        unset($GLOBALS['_FLOW_MERGE_META']);
    }
}

/** @param list<string> $ids @return array<string, mixed> */
function flow_kontakt_email_merge_group_run(array $ids, string $email, bool $dry): array
{
    $base = ['ok' => true, 'dry' => $dry, 'merged' => 0, 'winner' => '', 'losers' => [], 'skipped' => [], 'counts' => []];
    $ids = array_values(array_unique(array_filter(array_map(static fn($v): string => trim((string) $v), $ids), static fn(string $v): bool => $v !== '')));
    $rows = [];
    foreach ($ids as $id) {
        $row = function_exists('flow_kontakt_fetch') ? flow_kontakt_fetch($id) : null;
        if (!is_array($row)) {
            return ['ok' => false, 'error' => 'Kontakten finns inte: ' . $id] + $base;
        }
        $row['id'] = $id;
        $rows[$id] = $row;
    }
    if (count($rows) < 2) {
        return ['ok' => false, 'error' => 'Gruppen har färre än två kontakter.'] + $base;
    }
    $email = flow_kontakt_email($email);
    if ($email === '') {
        $common = null;
        foreach ($rows as $row) {
            $keys = flow_kontakt_row_email_keys($row);
            $common = $common === null ? $keys : array_values(array_intersect($common, $keys));
        }
        $email = (string) (($common ?? [])[0] ?? '');
    }
    if ($email === '') {
        return ['ok' => false, 'error' => 'Kontakterna har inget gemensamt mejl.'] + $base;
    }
    foreach ($rows as $id => $row) {
        if (!in_array($email, flow_kontakt_row_email_keys($row), true)) {
            return ['ok' => false, 'error' => 'Kontakt ' . $id . ' har inte mejlet.'] + $base;
        }
    }
    $base['group'] = array_keys($rows);
    $block = flow_kontakt_same_email_group_block(array_values($rows), $email);
    if ($block !== '') {
        if (!$dry) {
            flow_kontakt_merge_exception_log(array_keys($rows), $block);
        }
        return ['skipped_group' => $block] + $base;
    }
    $store = function_exists('flow_store') ? flow_store() : null;
    $activity = flow_kontakt_activity_index($rows, $store instanceof FlowStore ? $store : null, array_map('strval', array_keys($rows)));
    $winner = flow_kontakt_dedupe_winner($rows, $activity, array_keys($rows));
    $base['winner'] = $winner;
    $losers = [];
    foreach (array_keys($rows) as $id) {
        if ((string) $id === $winner) {
            continue;
        }
        $pair = flow_kontakt_dedupe_pair_block($rows[$winner], $rows[$id], 'email');
        if ($pair !== '') {
            $base['skipped'][] = ['id' => (string) $id, 'reason' => $pair];
            continue;
        }
        $losers[] = (string) $id;
    }
    $base['losers'] = $losers;
    if ($losers === []) {
        return $base;
    }
    $pdo = function_exists('flow_contact_store_pdo') ? flow_contact_store_pdo() : null;
    if (!function_exists('flow_contacts_merge_link_ops')) {
        require_once __DIR__ . '/contacts_merge_duplicates.php';
    }
    $counts = [];
    // En LIKE-skanning per tabell för alla förlorare (inte en per förlorare). PK:erna som LIKE hittade sparas
    // i $hintPks och skickas till transaktionerna, som hämtar dem med indexerad PK-uppslagning i stället.
    $perLoser = [];
    $hintPks = [];
    if ($pdo instanceof PDO) {
        flow_contacts_merge_link_ops_multi($pdo, $losers, $winner, $perLoser, $hintPks);
    }
    foreach ($losers as $loser) {
        foreach ($perLoser[$loser] ?? [] as $tbl => $n) {
            $counts[(string) $tbl] = ($counts[(string) $tbl] ?? 0) + $n;
        }
    }
    unset($perLoser);
    $base['counts'] = $counts;
    if ($dry) {
        $base['would_merge'] = count($losers);
        return $base;
    }
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'sql_store_required'] + $base;
    }
    flow_contacts_merge_ensure($pdo);
    if (!flow_contacts_merge_run_lock($pdo)) {
        return ['ok' => false, 'error' => 'busy'] + $base;
    }
    $undoId = bin2hex(random_bytes(8));
    $merged = 0;
    $repointed = 0;
    try {
        foreach ($losers as $loser) {
            try {
                flow_pdo_transaction($pdo, static function (PDO $tx) use ($undoId, $loser, $winner, $store, &$repointed, $hintPks): void {
                    foreach (flow_contacts_merge_link_ops($tx, $loser, $winner, $hintPks) as $op) {
                        if (!flow_contacts_merge_run_link($tx, $undoId, $op)) {
                            $fail = new FlowContactsMergePairException('link');
                            $fail->table = (string) $op['tbl'];
                            throw $fail;
                        }
                    }
                    // Det som ligger utanför tabellerna (trådar, HubSpot-import, inkorgens kontakter, anteckningar, omsättning).
                    $repointed += flow_kontakt_repoint($store instanceof FlowStore ? $store : null, $loser, $winner);
                    $before = null;
                    $dropRow = null;
                    flow_kontakter_mutate_ids([$winner, $loser], static function (array &$contacts) use ($winner, $loser, &$before, &$dropRow): void {
                        if (!isset($contacts[$winner], $contacts[$loser]) || !is_array($contacts[$winner]) || !is_array($contacts[$loser])) {
                            throw new FlowContactsMergePairException('changed');
                        }
                        $before = $contacts[$winner];
                        $dropRow = $contacts[$loser];
                        $contacts[$winner] = flow_kontakt_merge_rows_lossless($contacts[$winner], $contacts[$loser]);
                        $contacts[$winner]['id'] = $winner;
                        unset($contacts[$loser]);
                    }, true);
                    if (is_array($dropRow) && function_exists('flow_contacts_merge_json')) {
                        flow_contacts_merge_log($tx, [
                            'undo_id' => $undoId,
                            'kind' => 'contact_delete',
                            'tbl' => 'contacts',
                            'row_key' => $loser,
                            'col' => 'row_json',
                            'old_value' => flow_contacts_merge_json($dropRow),
                            'new_value' => '',
                        ]);
                        flow_contacts_merge_mark_row($tx, $undoId, 'contact_delete', $loser);
                    }
                });
                flow_contacts_merge_forget($loser);
                flow_kontakt_dedupe_log($loser, $winner, 'email', 'samma e-post (KOM-180)', 'kontakter.email_merge_same');
                $merged++;
            } catch (Throwable $e) {
                flow_contacts_merge_forget();
                $skip = ['id' => $loser, 'reason' => $e instanceof FlowContactsMergePairException ? $e->getMessage() : 'error'];
                if ($e instanceof FlowContactsMergePairException && $e->table !== '') {
                    $skip['table'] = $e->table;
                }
                $base['skipped'][] = $skip;
            }
        }
    } finally {
        if (function_exists('flow_db_release_lock')) {
            flow_db_release_lock($pdo, 'flow_contacts_merge');
        }
    }
    $base['merged'] = $merged;
    $base['links_repointed'] = $repointed;
    $base['undo_id'] = $undoId;
    $base['undo'] = 'contacts.merge_duplicates_undo';

    return $base;
}

/**
 * Skrivvägen (flow_kontakt_find_or_create): finns flera kontakter med samma mejl slås just den gruppen ihop.
 * Aldrig vid läsning. Tyst vid fel så att leadflödet inte stoppas. Returnerar vinnarens id, eller '' om inget slogs ihop.
 */
function flow_kontakt_email_group_autofold(string $email): array
{
    static $busy = false;
    $none = ['winner' => '', 'losers' => []];
    $email = flow_kontakt_email($email);
    if ($busy || $email === '' || flow_kontakt_address_blocked($email)) {
        return $none;
    }
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return $none;
    }
    $busy = true;
    try {
        $ids = $sql->candidateIds($email, '', '');
        if ($ids === null || count($ids) < 2) {
            return $none;
        }
        $res = flow_kontakt_email_merge_group($ids, $email, false);
        if (empty($res['ok']) || (int) ($res['merged'] ?? 0) < 1) {
            return $none;
        }

        return ['winner' => (string) $res['winner'], 'losers' => (array) $res['losers']];
    } catch (Throwable) {
        return $none;
    } finally {
        $busy = false;
    }
}

/**
 * Hook-åtgärden kontakter.email_merge_same. EN grupp: {email} eller {ids:[...]} (eller båda). dry=1 som standard.
 * Svarar med vinnarens id, förlorarna, kopplingar per typ och eventuella undantag. Hela dedupen körs aldrig.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_email_merge_same(array $input): array
{
    return flow_kontakt_quiet_call(static function () use ($input): array {
        $dry = function_exists('flow_kontakt_dry') ? flow_kontakt_dry($input) : true;
        $ids = $input['ids'] ?? ($input['group'] ?? []);
        if (is_string($ids)) {
            $ids = preg_split('/[\s,;]+/', trim($ids)) ?: [];
        }
        $ids = is_array($ids) ? array_values(array_filter(array_map('strval', $ids), static fn(string $v): bool => $v !== '')) : [];
        $email = flow_kontakt_email((string) ($input['email'] ?? ''));
        if ($ids === [] && $email !== '') {
            $found = [];
            foreach (flow_kontakter_load() as $id => $row) {
                if (is_array($row) && in_array($email, flow_kontakt_row_email_keys($row), true)) {
                    $found[] = (string) $id;
                }
            }
            $ids = $found;
        }
        if ($ids === []) {
            return ['ok' => false, 'action' => 'kontakter.email_merge_same', 'dry' => $dry, 'error' => 'Skicka email eller ids för EN grupp.'];
        }
        $guard = flow_kontakt_merge_skip_guard($dry);
        $res = flow_kontakt_email_merge_group($ids, $email, $dry);
        unset($guard);

        return ['action' => 'kontakter.email_merge_same'] + $res;
    });
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_kontakter_email_merge_same_dispatch(array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_kontakter_email_merge_same($input);
    $result = function_exists('flow_kontakt_strip_secrets') ? flow_kontakt_strip_secrets($result) : $result;
    $result['status'] = !empty($result['ok']) ? 200 : 400;

    return $result;
}

require_once __DIR__ . '/kontakter_migrate.php';
