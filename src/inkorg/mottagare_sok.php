<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Mottagarsökning i Nytt ärende. Läser bara, skickar inget.
 * Scope: aktuell tenant (kontaktlagret) och användarens egna bolag (flow_inkorg_compose_companies).
 * Aldrig flow_kontakter_load() eller flow_inkorg_contacts(): hela registret utan bolagsfiltrering.
 * Bolagen är samma som Nytt mejl hade (flow_inkorg_compose_companies, #1313), så även kund ≥ 2 utan kopplad person kan söka.
 */

/** Adressen duger som mottagare i ett nytt ärende (giltig, ingen plattform/formulär/egen brevlåda). */
function flow_inkorg_recipient_usable(string $email): bool
{
    $email = trim($email);
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }
    if (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($email)) {
        return false;
    }
    if (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($email)) {
        return false;
    }

    return !(function_exists('flow_inkorg_mailbox_address') && flow_inkorg_mailbox_address($email));
}

/** Bolag användaren får söka och skapa ärenden i. Tom lista: ej inloggad eller utan bolagstillhörighet. */
function flow_inkorg_recipient_companies(): array
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        return [];
    }
    $own = array_values(array_filter(
        flow_inkorg_compose_companies(),
        static fn($c): bool => is_string($c) && $c !== '' && flow_inkorg_company_live($c)
    ));

    return array_values(array_unique($own));
}

/**
 * Kontakten hör till ett av användarens bolag (eller saknar bolag, som i kontaktlistan per kontor).
 * Kontakten hämtas alltid ur aktuell tenants lager; här avgörs bara bolaget. Ett sparat bolag som inte är ett känt bolag släpps inte.
 *
 * @param array<string, mixed> $contact
 * @param list<string>|null $companies
 */
function flow_inkorg_contact_in_scope(array $contact, ?array $companies = null): bool
{
    $raw = trim((string) ($contact['company'] ?? ''));
    if ($raw === '') {
        return true;
    }
    $co = flow_normalize_company($raw);

    return $co !== null && in_array($co, $companies ?? flow_inkorg_recipient_companies(), true);
}

/**
 * Delar söksträngen i bolagsetikett (t.ex. «branch») och resten. Etiketten matchar id eller etikett, utan versaler och å/ä/ö.
 *
 * @param list<string> $companies användarens tillåtna bolag
 * @return array{0: string, 1: string} [bolag eller '', söktext utan etiketten]
 */
function flow_inkorg_recipient_company_token(string $q, array $companies): array
{
    $fold = static fn(string $s): string => strtr(mb_strtolower(trim($s), 'UTF-8'), ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    $names = [];
    foreach ($companies as $co) {
        $names[$fold($co)] = $co;
        $label = $fold(flow_company_label_for_ui($co));
        if ($label !== '') {
            $names[$label] = $co;
        }
    }
    $rest = [];
    $hit = '';
    foreach (preg_split('/\s+/u', trim($q)) ?: [] as $tok) {
        $key = $fold($tok);
        if ($hit === '' && $key !== '' && isset($names[$key])) {
            $hit = $names[$key];
            continue;
        }
        $rest[] = $tok;
    }

    return [$hit, trim(implode(' ', $rest))];
}

/**
 * Bolag vars id eller etikett BÖRJAR med söktexten eller ett ord i den («Demobolaget» → «Demobolaget AB», «malm» → Filial).
 * Bara användarens tillåtna bolag; flera träffar betyder tvetydigt och alla tas med. Minst 2 tecken.
 *
 * @param list<string> $companies användarens tillåtna bolag
 * @return list<array{0: string, 1: string}> [bolag, söktext utan det matchade ordet]
 */
function flow_inkorg_recipient_company_prefix(string $q, array $companies): array
{
    $fold = static fn(string $s): string => strtr(mb_strtolower(trim($s), 'UTF-8'), ['ä' => 'a', 'å' => 'a', 'ö' => 'o']);
    $starts = static fn(string $name, string $key): bool => $key !== '' && str_starts_with($name, $key);
    $out = [];
    $whole = $fold($q);
    $tokens = preg_split('/\s+/u', trim($q)) ?: [];
    foreach ($companies as $co) {
        $names = [$fold($co), $fold(flow_company_label_for_ui($co))];
        $hit = null;
        if (mb_strlen($whole, 'UTF-8') >= 2) {
            foreach ($names as $n) {
                if ($starts($n, $whole)) {
                    $hit = [$co, ''];
                }
            }
        }
        foreach ($tokens as $i => $tok) {
            $key = $fold($tok);
            if ($hit === null && mb_strlen($key, 'UTF-8') >= 2 && ($starts($names[0], $key) || $starts($names[1], $key))) {
                $hit = [$co, trim(implode(' ', array_diff_key($tokens, [$i => 1])))];
            }
        }
        if ($hit !== null) {
            $out[] = $hit;
        }
    }

    return $out;
}

/**
 * @return list<array{contact_id:string,name:string,email:string,emails:list<string>,phone:string,address:string,company:string,company_label:string,label:string}>
 */
function flow_inkorg_recipient_search(string $q, int $limit = 8): array
{
    $q = trim($q);
    $limit = max(1, min(20, $limit));
    if (mb_strlen($q, 'UTF-8') < 2) {
        return [];
    }
    $companies = flow_inkorg_recipient_companies();
    if ($companies === []) {
        return [];
    }
    if (!function_exists('flow_kontakter_list_ready_store') || !function_exists('flow_contacts_sole_view_from_contact')) {
        return [];
    }
    [$tokenCo, $rest] = flow_inkorg_recipient_company_token($q, $companies);
    // Söksträngar: hela texten överallt, och (när en bolagsetikett ingår) resten av texten bara inom det bolaget.
    $plans = [];
    foreach ($companies as $co) {
        $plans[] = [$co, $q];
    }
    // Bara bolagsnamnet («Demobolaget»): bläddra bolagets kontakter (tom söktext) i stället för att leta efter ordet i namn och adress.
    if ($tokenCo !== '' && ($rest === '' || mb_strlen($rest, 'UTF-8') >= 2)) {
        array_unshift($plans, [$tokenCo, $rest]);
    }
    // Bolagsnamnets början («Demobolaget» → «Demobolaget AB»): extra bläddringsplaner efter de vanliga, så namnträffar aldrig försvinner.
    $prefixPlans = [];
    foreach (flow_inkorg_recipient_company_prefix($q, $companies) as [$co, $text]) {
        if ($co !== $tokenCo && ($text === '' || mb_strlen($text, 'UTF-8') >= 2)) {
            $prefixPlans[] = [$co, $text];
        }
    }
    try {
        $sql = flow_kontakter_list_ready_store();
        if (!$sql instanceof FlowPdoContactStore) {
            return []; // kontaktlagret är inte klart: ingen fallback till fullständig laddning
        }
        $found = [];
        $plain = count($plans);
        foreach (array_merge($plans, $prefixPlans) as $n => [$co, $text]) {
            $rows = $sql->page(flow_kontakt_fold_text($text), 'alla', $co, $limit + 1, !flow_kontakter_sql_is_sole_source())['rows'];
            foreach ($rows as $id => $contact) {
                $id = (string) $id;
                if (!is_array($contact) || isset($found[$id])) {
                    continue;
                }
                // Ett satt bolag utanför användarens lista släpps aldrig igenom.
                if (!flow_inkorg_contact_in_scope($contact, $companies)) {
                    continue;
                }
                $found[$id] = $contact + ['_search_company' => $co, '_prefix' => $n >= $plain];
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('inkorg.kontakt-sok', $e);
        }

        return [];
    }
    $hits = [];
    foreach ($found as $id => $contact) {
        $view = flow_contacts_sole_view_from_contact($contact);
        $name = trim((string) ($view['name'] ?? ''));
        $emails = [];
        foreach (array_merge([(string) ($view['email'] ?? '')], function_exists('flow_kontakt_row_emails') ? flow_kontakt_row_emails($contact) : []) as $e) {
            $e = mb_strtolower(trim((string) $e));
            if ($e !== '' && !in_array($e, $emails, true) && flow_inkorg_recipient_usable($e)) {
                $emails[] = $e;
            }
        }
        if ($name === '' || $emails === []) {
            continue; // utan e-post kan kontakten inte vara mottagare
        }
        $co = (string) (flow_normalize_company($contact['company'] ?? null) ?? '');
        $coLabel = $co !== '' ? flow_company_label_for_ui($co) : '';
        $street = trim((string) ($view['street'] ?? ''));
        $hits[] = [
            'contact_id' => (string) $id,
            'name' => mb_substr($name, 0, 120),
            'email' => $emails[0],
            'emails' => $emails,
            'phone' => (string) ($view['phone'] ?? ''),
            'address' => $street !== '' ? $street : (string) ($view['display'] ?? ''),
            'company' => $co,
            'company_label' => $coLabel,
            'label' => mb_substr($name, 0, 120) . ' · ' . $emails[0],
            '_pri' => $tokenCo !== '' && $co === $tokenCo ? 0 : (!empty($contact['_prefix']) ? 3 : ($co === '' ? 1 : 2)),
        ];
    }
    // Träffar i det bolag söksträngen nämner först; i övrigt lagrets ordning (namn).
    usort($hits, static fn(array $a, array $b): int => $a['_pri'] <=> $b['_pri']);
    $hits = array_slice($hits, 0, $limit);
    foreach ($hits as &$h) {
        unset($h['_pri']);
    }
    unset($h);

    return $hits;
}

/**
 * Svaret för GET index.php?p=inkorg&intent=kontakt-sok&q=… : [JSON-innehåll, HTTP-kod]. Aldrig kontaktdata i fel.
 *
 * @return array{0: array<string, mixed>, 1: int}
 */
function flow_inkorg_recipient_search_payload(string $q): array
{
    if (!function_exists('flow_auth_ok') || !flow_auth_ok()) {
        return [['ok' => false, 'error' => 'Inte inloggad.'], 401];
    }
    try {
        $hits = flow_inkorg_recipient_search($q, 9); // en extra för «more»
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('inkorg.kontakt-sok', $e);
        }

        return [['ok' => false, 'error' => 'Sökningen misslyckades.'], 500];
    }

    return [['ok' => true, 'hits' => array_slice($hits, 0, 8), 'more' => count($hits) > 8], 200];
}

function flow_inkorg_recipient_search_respond(): never
{
    header('Cache-Control: no-store');
    // Autocomplete per tangenttryck: släpp sessionslåset (bolag/identitet läses ur redan inläst session).
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && function_exists('flow_auth_ok') && flow_auth_ok()
        && function_exists('flow_release_session') && session_status() === PHP_SESSION_ACTIVE) {
        flow_release_session();
    }
    [$payload, $code] = flow_inkorg_recipient_search_payload((string) ($_GET['q'] ?? ''));
    flow_json($payload, $code);
}
