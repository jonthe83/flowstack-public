<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Personal, produkter och inloggningsförval för Kalender, Påminnelser och Ordrar.
 * En ändring här slår igenom på alla tre. Personlistan kommer från personregistret.
 */

function flow_filter_staff(?string $company = null): array
{
    return flow_company_names($company);
}

function flow_filter_products(): array
{
    return flow_job_types();
}

/**
 * Produkt som är förvald tillsammans med personens namn.
 * Tom sträng = Alla (inget namn, ingen produkt), samma läge som kalendern utan query.
 * Id som saknas faller tillbaka på personens job i registret.
 *
 * @return array<string, string>
 */
function flow_filter_login_rules(): array
{
    // Kundens regler (katalogen, kunder/flow/bolag_personer.php). Kärnan har inga: kund utan regler får bara personens jobb.
    $rules = function_exists('flow_customer_catalog') ? flow_customer_catalog('filter_login_rules') : null;

    return is_array($rules) ? $rules : [];
}

function flow_filter_rule_job(array $person): ?string
{
    $id = (string) ($person['id'] ?? '');
    $rules = flow_filter_login_rules();
    if (array_key_exists($id, $rules)) {
        return flow_normalize_job_key($rules[$id]);
    }
    return flow_normalize_job_key($person['job'] ?? null);
}

/**
 * Inloggningens förval för de delade filterpillren.
 * Kalendern (standard): namn + produkt bara för personer med produktregel, annars Alla.
 * $whoOnly (Ordrar): personer utan produktregel (t.ex. Sam L) får sitt eget namn
 * och Alla produkter. Ingen koppling inloggning -> person = Alla.
 *
 * @return array{who:?string,job:?string}
 */
function flow_filter_login_preset(?string $company = null, bool $whoOnly = false): array
{
    $empty = ['who' => null, 'job' => null];
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $person = function_exists('flow_who_me_person') ? flow_who_me_person() : (function_exists('flow_auth_user_person') ? flow_auth_user_person() : null);
    if (!is_array($person) || ($person['company'] ?? '') !== $company) {
        return $empty;
    }
    $name = flow_resolve_person_name((string) ($person['name'] ?? ''), $company);
    if ($name === null) {
        return $empty;
    }
    $job = flow_filter_rule_job($person);
    if ($job === null) {
        return $whoOnly ? ['who' => $name, 'job' => null] : $empty;
    }
    return ['who' => $name, 'job' => $job];
}

function flow_filter_is_all_token(string $value): bool
{
    $value = trim($value);
    return $value === '' || strcasecmp($value, 'all') === 0;
}

/**
 * Query vinner över förvalet. Saknas både who och job används inloggningsförvalet.
 * who=all eller job=all är ett medvetet val och slår inte på förvalet igen.
 *
 * @return array{who:?string,job:?string,explicit:bool}
 */
function flow_filter_from_request(?string $company = null, bool $whoOnly = false): array
{
    $company = flow_normalize_company($company) ?? flow_selected_company();
    $hasWho = array_key_exists('who', $_GET);
    $hasJob = array_key_exists('job', $_GET);
    if ($whoOnly && ($hasWho || $hasJob) && !flow_filter_ordrar_choice_live($company)) {
        // Gammal who= (bokmärke, öppen flik) faller tillbaka till förvalet.
        // job=sol|batteri|laddbox gäller ändå, så ?p=ordrar&job=sol filtrerar.
        $jobRaw = $hasJob ? trim((string) $_GET['job']) : '';
        $jobSticks = $jobRaw !== ''
            && !flow_filter_is_all_token($jobRaw)
            && flow_normalize_job_key($jobRaw) !== null;
        $hasWho = false;
        if (!$jobSticks) {
            $hasJob = false;
            $GLOBALS['_FLOW_WHO_SRC'] = 'url-stale-ignored';
        } else {
            $GLOBALS['_FLOW_WHO_SRC'] = 'url-job';
        }
    } elseif ($whoOnly) {
        $GLOBALS['_FLOW_WHO_SRC'] = ($hasWho || $hasJob) ? 'url' : 'default';
    }
    if (!$hasWho && !$hasJob) {
        $preset = flow_filter_login_preset($company, $whoOnly);
        if ($whoOnly && function_exists('flow_who_diag_note')) {
            flow_who_diag_note('ordrar', $preset['who'], ($GLOBALS['_FLOW_WHO_SRC'] ?? '') . '>default:' . (function_exists('flow_who_me_source') ? flow_who_me_source() : '?'));
        }
        return [
            'who' => $preset['who'],
            'job' => $preset['job'],
            'explicit' => false,
        ];
    }
    $who = null;
    $job = null;
    if ($hasWho) {
        $raw = trim((string) $_GET['who']);
        if (!flow_filter_is_all_token($raw) && !(function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($raw))) {
            $who = flow_resolve_person_name($raw, $company);
            if ($who !== null && function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($who)) {
                $who = null;
                $GLOBALS['_FLOW_WHO_SRC'] = 'other-sam';
            }
            if ($who === null && function_exists('flow_who_me_name') && strcasecmp(flow_who_me_name(), $raw) === 0) {
                $who = flow_who_me_name();
            }
        } elseif (function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($raw)) {
            $GLOBALS['_FLOW_WHO_SRC'] = 'other-sam';
        }
    }
    if ($hasJob) {
        $raw = trim((string) $_GET['job']);
        if (!flow_filter_is_all_token($raw)) {
            $job = flow_normalize_job_key($raw);
        }
    }
    if ($whoOnly && function_exists('flow_who_diag_note')) {
        flow_who_diag_note('ordrar', $who, (string) ($GLOBALS['_FLOW_WHO_SRC'] ?? 'url'));
    }
    return ['who' => $who, 'job' => $job, 'explicit' => true];
}

/**
 * Ordrar: who/job i adressen gäller om de klickats nyss (ws=), redan används i sessionen
 * eller är samma som förvalet. Annars är adressen gammal och förvalet gäller.
 */
function flow_filter_ordrar_choice_live(string $company): bool
{
    $sig = strtolower(trim((string) ($_GET['who'] ?? ''))) . '|' . strtolower(trim((string) ($_GET['job'] ?? '')));
    $session = session_status() === PHP_SESSION_ACTIVE;
    // Efter session_write_close ligger valet kvar i $_SESSION men status är inte ACTIVE.
    $canRead = $session || !empty($GLOBALS['_FLOW_SESSION_RELEASED']);
    $saved = null;
    if ($canRead && isset($_SESSION['flow_ordrar_filter']) && is_array($_SESSION['flow_ordrar_filter'])) {
        $saved = $_SESSION['flow_ordrar_filter'][$company] ?? null;
    }
    $savedOk = is_array($saved) && ($saved['sig'] ?? '') === $sig
        && time() - (int) ($saved['at'] ?? 0) <= (defined('FLOW_WHO_URL_TTL') ? FLOW_WHO_URL_TTL : 1800);
    $preset = flow_filter_login_preset($company, true);
    $presetWho = strtolower((string) ($preset['who'] ?? ''));
    $qWhoRaw = trim((string) ($_GET['who'] ?? ''));
    if ($qWhoRaw !== '' && function_exists('flow_who_is_other_sam') && flow_who_is_other_sam($qWhoRaw)) {
        if ($session) {
            unset($_SESSION['flow_ordrar_filter'][$company]);
        }
        return false;
    }
    $qWho = strtolower($qWhoRaw);
    $qJob = strtolower(trim((string) ($_GET['job'] ?? '')));
    $isPreset = $presetWho !== '' && $qWho === $presetWho
        && ($qJob === strtolower((string) ($preset['job'] ?? '')) || ($preset['job'] === null && in_array($qJob, ['', 'all'], true)));
    $fresh = function_exists('flow_who_url_fresh') && flow_who_url_fresh();
    $loginWho = function_exists('flow_who_me_name') ? strtolower(flow_who_me_name()) : '';
    $isLogin = $loginWho !== '' && $qWho === $loginWho;
    $live = $fresh || $savedOk || $isPreset || $isLogin;
    if ($session) {
        if ($live) {
            $_SESSION['flow_ordrar_filter'][$company] = ['sig' => $sig, 'at' => time()];
        } else {
            unset($_SESSION['flow_ordrar_filter'][$company]);
        }
    }
    return $live;
}

/** @return array{who:string,job:string} */
function flow_filter_url_params(?string $who, ?string $job): array
{
    $state = flow_filter_from_request();
    if (!$state['explicit'] && $who === null && $job === null) {
        return [];
    }
    return [
        'who' => ($who !== null && $who !== '') ? $who : 'all',
        'job' => ($job !== null && $job !== '') ? $job : 'all',
    ];
}

function flow_filter_query_value(mixed $value, string $kind): string
{
    $value = trim((string) $value);
    if (flow_filter_is_all_token($value)) {
        return 'all';
    }
    if (str_contains($value, ',')) {
        $kept = [];
        foreach (preg_split('/\s*,\s*/', $value) ?: [] as $part) {
            $part = trim((string) $part);
            if ($part === '') {
                continue;
            }
            if ($kind === 'who') {
                $name = flow_resolve_person_name($part, flow_selected_company());
                if ($name !== null && !in_array($name, $kept, true)) {
                    $kept[] = $name;
                }
                continue;
            }
            $key = flow_normalize_job_key($part);
            if ($key !== null && !in_array($key, $kept, true)) {
                $kept[] = $key;
            }
        }
        if ($kind === 'who') {
            $order = flow_filter_staff(flow_selected_company());
            $kept = array_values(array_filter($order, static fn(string $name): bool => in_array($name, $kept, true)));
            if ($kept === [] || count($kept) >= count($order)) {
                return 'all';
            }
        } else {
            $order = array_keys(flow_filter_products());
            $kept = array_values(array_filter($order, static fn(string $key): bool => in_array($key, $kept, true)));
            if ($kept === [] || count($kept) >= count($order)) {
                return 'all';
            }
        }

        return implode(',', $kept);
    }
    if ($kind === 'who') {
        return flow_resolve_person_name($value, flow_selected_company()) ?? 'all';
    }
    return flow_normalize_job_key($value) ?? 'all';
}

/**
 * Personer som ett produktfilter på Ordrar ska träffa när ordern inte har en egen tilldelning.
 * Primär bokare (flow_ordrar_book_who) plus alla vars förval är samma produkt.
 *
 * @return list<string>
 */
function flow_filter_crew(string $job, ?string $company = null): array
{
    $job = flow_normalize_job_key($job);
    if ($job === null) {
        return [];
    }
    $company = flow_normalize_company($company);
    $names = [];
    $add = static function (?string $name) use (&$names): void {
        $name = trim((string) $name);
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    };
    $bookWhoFn = $company !== null ? flow_order_fn('book_who') : null;
    if ($bookWhoFn !== null) {
        $primary = $bookWhoFn($job, $company);
        if ($primary !== '') {
            $add(flow_resolve_person_name($primary, $company));
        }
    }
    foreach (flow_people() as $person) {
        if ($company !== null && ($person['company'] ?? '') !== $company) {
            continue;
        }
        if (flow_filter_rule_job($person) !== $job) {
            continue;
        }
        $add(flow_resolve_person_name((string) ($person['name'] ?? ''), (string) ($person['company'] ?? '')));
    }
    return $names;
}

/** @return list<string> */
function flow_order_explicit_workers(array $row, ?array $booking = null): array
{
    $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
    $names = [];
    $add = static function (array $found) use (&$names): void {
        foreach ($found as $name) {
            $name = trim((string) $name);
            if ($name !== '' && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
    };
    if (is_array($booking)) {
        $add(flow_assignees_from_row($booking));
    } elseif (flow_order_fn('linked_booking') !== null) {
        $linkedFn = flow_order_fn('linked_booking');
        $linked = $linkedFn($row);
        if (is_array($linked)) {
            $add(flow_assignees_from_row($linked));
        }
    }
    foreach (['assignees', 'assignee', 'person', 'who', 'worker'] as $key) {
        if (!array_key_exists($key, $row) || $row[$key] === null || $row[$key] === '') {
            continue;
        }
        $add(flow_parse_assignees($row[$key], $company));
    }
    return $names;
}

/**
 * Orderfunktionen $name (utan prefix) för aktuell tenant: Flows flow_ordrar_<name> när Inköpsmodulen finns (den laddas bara för Flow),
 * annars kärnans kopia af_ordrar_<name>, annars null. Flows ordrar.php finns i processen även för andra tenanter (skalet src/ordrar.php),
 * så function_exists('flow_ordrar_…') ensamt räcker inte: anropet kunde kasta «undefined function» i Administrativt flöde.
 */
function flow_order_fn(string $name): ?string
{
    if (function_exists('flow_purchase_normalize_kind') && function_exists('flow_ordrar_' . $name)) {
        return 'flow_ordrar_' . $name;
    }
    if (function_exists('af_ordrar_' . $name)) {
        return 'af_ordrar_' . $name;
    }

    return null;
}

function flow_order_job(array $row): ?string
{
    $kind = '';
    $uiKind = flow_order_fn('ui_kind');
    if ($uiKind !== null) {
        $kind = $uiKind($row['kind'] ?? '');
    }
    if ($kind !== '' && isset(flow_job_types()[$kind])) {
        return $kind;
    }
    foreach (['job', 'job_type', 'vad', 'produkt', 'product'] as $key) {
        if (!array_key_exists($key, $row)) {
            continue;
        }
        $norm = flow_normalize_job_key($row[$key]);
        if ($norm !== null) {
            return $norm;
        }
    }
    $boardProduct = flow_order_fn('board_product');
    if ($boardProduct !== null) {
        return flow_normalize_job_key($boardProduct($row));
    }
    return null;
}

/** @return list<string> */
function flow_order_workers(array $row, ?array $booking = null): array
{
    $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
    $names = flow_order_explicit_workers($row, $booking);
    $job = flow_order_job($row);
    if ($job !== null) {
        foreach (flow_filter_crew($job, $company) as $name) {
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
    }
    $bookWho = $job !== null && $names === [] ? flow_order_fn('book_who') : null;
    if ($bookWho !== null) {
        $fallback = flow_resolve_person_name($bookWho($job, $company), $company);
        if ($fallback !== null) {
            $names[] = $fallback;
        }
    }
    return $names;
}

function flow_order_matches_filter(array $row, ?string $who, ?string $job, ?array $booking = null): bool
{
    if ($who !== null) {
        $company = flow_normalize_company($row['company'] ?? null) ?? flow_company_fallback();
        $want = flow_resolve_person_name($who, $company) ?? $who;
        $hit = false;
        foreach (flow_order_workers($row, $booking) as $name) {
            if (strcasecmp($name, $want) === 0) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }
    if ($job !== null && flow_order_job($row) !== $job) {
        return false;
    }
    return true;
}

function flow_filter_orders(array $rows, ?string $who, ?string $job): array
{
    if ($who === null && $job === null) {
        return array_values($rows);
    }
    $out = [];
    foreach ($rows as $row) {
        if (is_array($row) && flow_order_matches_filter($row, $who, $job)) {
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * @param callable(array<string, string>): string $href
 */
function flow_filter_chips_html(callable $href, ?string $who, ?string $job, ?string $company = null, string $which = 'all'): string
{
    $html = '';
    if ($which !== 'job') {
        $html .= '<a class="chip' . ($who === null && $job === null ? ' is-on' : '') . '" href="'
            . e($href(['who' => 'all', 'job' => 'all'])) . '">Alla</a>';
        foreach (flow_filter_staff($company) as $name) {
            $on = $who !== null && strcasecmp($who, $name) === 0;
            $params = flow_calendar_filter_next($who, $job, 'who', $name);
            $html .= '<a class="chip' . ($on ? ' is-on' : '') . '" href="' . e($href($params)) . '">' . e($name) . '</a>';
        }
    }
    if ($which !== 'staff') {
        foreach (flow_filter_products() as $key => $label) {
            $on = $job === $key;
            $params = flow_calendar_filter_next($who, $job, 'job', $key);
            $html .= '<a class="chip chip-job is-' . e((string) $key) . ($on ? ' is-on' : '') . '" data-job="'
                . e((string) $key) . '" href="' . e($href($params)) . '">' . e($label) . '</a>';
        }
    }
    return $html;
}
