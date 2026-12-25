<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/MailAccountsRepository.php';
require_once __DIR__ . '/DomainProof.php'; // flow_mail_proof_rate_ok

/**
 * Kontakter från kundens egen brevlåda (Mejlkonton PR11): läsande import med urval, M365 (Graph) och Google (People API). Vilande: bara
 * kortens knappar anropar den, och bara för kund > 1, brevlåda med feat_contacts = 1 (av som standard), status ok och synlig.
 * Tenanten kommer alltid från anroparen (flow_tenant_id()) och måste vara aktuell kontext (flow_tenant_config_tenant()), annars tomt och inget HTTP.
 * Bara läsning (GET): inget skrivs till Microsoft eller Google och ingen synk sker. Förhandsvisningen ligger bara i sessionen (kort TTL) och
 * sparas aldrig. Spara skapar bara de valda raderna, genom befintliga flow_kontakt_checked_save (dubblett på e-post skapas aldrig).
 * Test: $GLOBALS['_FLOW_GRAPH_HTTP'] och $GLOBALS['_FLOW_GOOGLE_HTTP_FAKE'] (bara CLI). shortcut: kontakter utan e-post hoppas över (importvägen
 * kräver e-post eller gata) och högst 1000 per hämtning (flaggan truncated visar när fler fanns); ta fler när en kund ber om det.
 */

const FLOW_MAIL_CONTACTS_PAGE = 200;
const FLOW_MAIL_CONTACTS_MAX = 1000;
const FLOW_MAIL_CONTACTS_TTL = 900;
const FLOW_MAIL_CONTACTS_RATE = 10; // tryck på «Importera kontakter» per kund och timme (mail_rate, nyckeln contacts_import)
const FLOW_MAIL_CONTACTS_GRAPH_BASE = 'https://graph.microsoft.com/v1.0/';

/** Kontot om det får läsas för kontakter hos $tenant (aktuell kontext), annars null. @return array<string, mixed>|null */
function flow_mail_contacts_account(int $tenant, string $id, ?PDO $pdo = null): ?array
{
    $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO) {
        return null;
    }
    $a = (new FlowMailAccountsRepository($pdo))->find($tenant, $id);

    return $a !== null && in_array($a['provider'], ['m365', 'google'], true) && $a['feat_contacts'] === 1 && $a['status'] === 'ok' && $a['hidden_at'] === null ? $a : null;
}

/** Växeln «Kontakter (av/på)»: bara feat_contacts, tenant i WHERE, bara synlig rad hos kunden. */
function flow_mail_contacts_set(int $tenant, string $id, bool $on, ?PDO $pdo = null): bool
{
    $pdo ??= function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    if ($tenant <= 1 || flow_tenant_config_tenant() !== $tenant || !$pdo instanceof PDO) {
        return false;
    }
    $repo = new FlowMailAccountsRepository($pdo);
    $a = $repo->find($tenant, $id);
    if ($a === null || !in_array($a['provider'], ['m365', 'google'], true) || $a['hidden_at'] !== null || !$repo->setContactsEnabled($tenant, $id, $on)) {
        return false;
    }
    if (!$on) {
        flow_mail_contacts_preview_drop($tenant, $id);
    }

    return true;
}

/** @return string kortad text utan styrtecken */
function flow_mail_contacts_clip(mixed $v, int $len = 191): string
{
    return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($v) ? $v : '')), 0, $len, 'UTF-8');
}

/**
 * Normaliserar en rå post till {name, email, phone, company}. Null utan giltig e-post.
 *
 * @param array<string, mixed> $raw
 * @return array{name:string,email:string,phone:string,company:string}|null
 */
function flow_mail_contacts_shape(string $provider, array $raw): ?array
{
    $first = static function (mixed $list, string $key): string {
        foreach (is_array($list) ? $list : [] as $it) {
            $v = is_array($it) ? flow_mail_contacts_clip($it[$key] ?? '') : '';
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    };
    if ($provider === 'm365') {
        $email = $first($raw['emailAddresses'] ?? [], 'address');
        $name = flow_mail_contacts_clip($raw['displayName'] ?? '');
        $phone = flow_mail_contacts_clip($raw['mobilePhone'] ?? '', 40);
        if ($phone === '') {
            foreach (is_array($raw['businessPhones'] ?? null) ? $raw['businessPhones'] : [] as $p) {
                $phone = flow_mail_contacts_clip($p, 40);
                if ($phone !== '') {
                    break;
                }
            }
        }
        $company = flow_mail_contacts_clip($raw['companyName'] ?? '');
    } else {
        $email = $first($raw['emailAddresses'] ?? [], 'value');
        $name = $first($raw['names'] ?? [], 'displayName');
        $phone = mb_substr($first($raw['phoneNumbers'] ?? [], 'value'), 0, 40, 'UTF-8');
        $company = $first($raw['organizations'] ?? [], 'name');
    }
    $email = strtolower($email);
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }

    return ['name' => $name, 'email' => $email, 'phone' => $phone, 'company' => $company];
}

/**
 * Hämtar kontakter (GET) för ett konto. Samma grindar som flow_mail_contacts_account. Utan grind: inget HTTP.
 *
 * truncated = fler kontakter fanns än de som hämtades (taket 1000, sidvisningen avbröts eller nextLink föll utanför brevlådan).
 *
 * @return array{ok:bool,error:string,truncated:bool,contacts:list<array{name:string,email:string,phone:string,company:string}>}
 */
function flow_mail_contacts_fetch(int $tenant, string $accountId): array
{
    $out = static fn (bool $ok, string $error, array $contacts = [], bool $truncated = false): array => ['ok' => $ok, 'error' => $error, 'truncated' => $truncated, 'contacts' => $contacts];
    $a = flow_mail_contacts_account($tenant, $accountId);
    if ($a === null) {
        return $out(false, 'no_account');
    }
    $addr = (string) $a['address'];
    $provider = (string) $a['provider'];
    $rows = [];
    $truncated = false;
    $url = $provider === 'm365'
        ? FLOW_MAIL_CONTACTS_GRAPH_BASE . 'users/' . rawurlencode($addr) . '/contacts?$select=displayName,emailAddresses,mobilePhone,businessPhones,companyName&$top=' . FLOW_MAIL_CONTACTS_PAGE
        : 'https://people.googleapis.com/v1/people/me/connections?personFields=names,emailAddresses,phoneNumbers,organizations&pageSize=' . FLOW_MAIL_CONTACTS_PAGE;
    for ($page = 0; $page < FLOW_MAIL_CONTACTS_MAX / FLOW_MAIL_CONTACTS_PAGE && $url !== ''; $page++) {
        if ($provider === 'm365') {
            $r = flow_graph_api('GET', $url);
            $ok = (int) ($r['code'] ?? 0) === 200;
            $list = $r['body']['value'] ?? [];
            $next = (string) ($r['body']['@odata.nextLink'] ?? '');
            // nextLink bär vidare bara inom samma brevlådas kontakter (Graph-token skickas aldrig till annan adress)
            $url = str_starts_with($next, FLOW_MAIL_CONTACTS_GRAPH_BASE . 'users/' . rawurlencode($addr) . '/contacts') ? $next : '';
            $truncated = $truncated || ($next !== '' && $url === '');
        } else {
            $r = flow_google_api($tenant, $addr, 'GET', $url);
            $ok = $r['ok'];
            $list = $r['body']['connections'] ?? [];
            $tok = (string) ($r['body']['nextPageToken'] ?? '');
            $url = $tok !== '' ? 'https://people.googleapis.com/v1/people/me/connections?personFields=names,emailAddresses,phoneNumbers,organizations&pageSize=' . FLOW_MAIL_CONTACTS_PAGE . '&pageToken=' . rawurlencode($tok) : '';
        }
        if (!$ok) {
            return $out(false, 'fetch_failed');
        }
        foreach (is_array($list) ? $list : [] as $raw) {
            $c = is_array($raw) ? flow_mail_contacts_shape($provider, $raw) : null;
            if ($c !== null && count($rows) < FLOW_MAIL_CONTACTS_MAX) {
                $rows[] = $c;
            } elseif ($c !== null) {
                $truncated = true;
            }
        }
    }

    return $out(true, '', $rows, $truncated || $url !== '');
}

/** @return list<array{name:string,email:string,phone:string,company:string}> */
function flow_mail_contacts_list(int $tenant, string $accountId): array
{
    return flow_mail_contacts_fetch($tenant, $accountId)['contacts'];
}

/** Förhandsvisningens plats i sessionen (kund och konto i nyckeln). Läser och skriver bara $_SESSION. @return array<string, mixed>|null */
function flow_mail_contacts_preview_get(int $tenant, string $id): ?array
{
    $p = $_SESSION['mail_contacts_preview'][$tenant][$id] ?? null;
    if (!is_array($p) || (int) ($p['t'] ?? 0) < time() - FLOW_MAIL_CONTACTS_TTL) {
        unset($_SESSION['mail_contacts_preview'][$tenant][$id]);

        return null;
    }

    return $p;
}

function flow_mail_contacts_preview_drop(int $tenant, string $id): void
{
    unset($_SESSION['mail_contacts_preview'][$tenant][$id]);
}

/**
 * Hämtar och lägger förhandsvisningen i sessionen. Skriver inget i databasen. dup = e-posten finns redan hos kunden eller tidigare i listan.
 *
 * @return array{ok:bool,error:string,count:int,truncated:bool}
 */
function flow_mail_contacts_preview(int $tenant, string $accountId): array
{
    $f = flow_mail_contacts_fetch($tenant, $accountId);
    require_once dirname(__DIR__) . '/kontakt_paste.php'; // lat, som bookings/domain.php: importvägen ska inte laddas på varje sida
    if (!$f['ok']) {
        return ['ok' => false, 'error' => $f['error'], 'count' => 0, 'truncated' => false];
    }
    $seen = [];
    $rows = [];
    foreach ($f['contacts'] as $c) {
        $dup = isset($seen[$c['email']]) || (function_exists('flow_kontakt_email_holder') && flow_kontakt_email_holder($c['email']) !== null);
        $seen[$c['email']] = true;
        $rows[] = $c + ['dup' => $dup];
    }
    $_SESSION['mail_contacts_preview'][$tenant][$accountId] = ['t' => time(), 'rows' => $rows, 'truncated' => $f['truncated']];

    return ['ok' => true, 'error' => '', 'count' => count($rows), 'truncated' => $f['truncated']];
}

/**
 * Sparar bara de valda raderna ur förhandsvisningen i sessionen (index; uppgifterna kommer aldrig ur POST). Dubblett på e-post skapas inte.
 *
 * @param list<int> $picks
 * created = ny kontakt; updated = en befintlig kontakt (träff på kanal eller adress) fylldes på; skipped = dubblett på e-post eller fel.
 *
 * @return array{ok:bool,created:int,updated:int,skipped:int}
 */
function flow_mail_contacts_import(int $tenant, string $accountId, array $picks): array
{
    $p = flow_mail_contacts_account($tenant, $accountId) !== null ? flow_mail_contacts_preview_get($tenant, $accountId) : null;
    if ($p === null) {
        return ['ok' => false, 'created' => 0, 'updated' => 0, 'skipped' => 0];
    }
    require_once dirname(__DIR__) . '/kontakt_paste.php';
    $created = $updated = $skipped = 0;
    foreach (array_values(array_unique($picks)) as $i) {
        $c = $p['rows'][$i] ?? null;
        if (!is_array($c)) {
            $skipped++;
            continue;
        }
        try {
            // Namn saknas: e-postens lokaldel. Företaget har inget eget fält i importvägen, så det hamnar i ovrigt.
            $f = ['name' => $c['name'] !== '' ? $c['name'] : explode('@', $c['email'])[0], 'email' => $c['email'], 'phone' => $c['phone'], 'ovrigt' => $c['company'] !== '' ? 'Företag: ' . $c['company'] : ''];
            // En träff på kanal eller adress fyller på en befintlig rad (e-postdubbletter fångas före det, av flow_kontakt_checked_save): räknas som uppdaterad.
            $fills = flow_kontakt_checked_existing_id($f) !== '';
            $r = flow_kontakt_checked_save($f);
            if (empty($r['saved'])) {
                $skipped++;
            } elseif ($fills) {
                $updated++;
            } else {
                $created++;
            }
        } catch (Throwable) {
            $skipped++;
        }
    }
    flow_mail_contacts_preview_drop($tenant, $accountId);

    return ['ok' => true, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped];
}

/**
 * Åtgärderna kontakter, kontakter_forhandsvisa, kontakter_spara för M365 resp. Google. Anroparen har kontrollerat CSRF och admin.
 *
 * @param array<string, mixed> $post
 */
function flow_mail_contacts_action(string $provider, string $verb, int $tenant, array $post): string
{
    $id = is_string($post['id'] ?? null) ? $post['id'] : '';
    $pdo = function_exists('flow_tenant_config_pdo') ? flow_tenant_config_pdo() : null;
    $a = $pdo instanceof PDO && $tenant > 1 ? (new FlowMailAccountsRepository($pdo))->find($tenant, $id) : null;
    if ($a === null || $a['provider'] !== $provider) {
        return 'Kontot finns inte.';
    }
    if ($verb === 'kontakter') {
        $on = ($post['on'] ?? '') === '1';

        return flow_mail_contacts_set($tenant, $id, $on) ? ($on ? 'Kontakter är på för brevlådan.' : 'Kontakter är av för brevlådan.') : 'Kontot finns inte.';
    }
    if (flow_mail_contacts_account($tenant, $id) === null) {
        return 'Slå på Kontakter för brevlådan först.';
    }
    if ($verb === 'kontakter_forhandsvisa') {
        if (!flow_mail_proof_rate_ok($tenant, 'contacts_import', FLOW_MAIL_CONTACTS_RATE, $pdo)) {
            return 'För många försök den här timmen. Försök igen senare.';
        }
        $r = flow_mail_contacts_preview($tenant, $id);

        return $r['ok'] ? 'Hämtade ' . $r['count'] . ' kontakter. Välj vilka som ska importeras.' . ($r['truncated'] ? ' Fler kontakter finns, bara de första ' . FLOW_MAIL_CONTACTS_MAX . ' visas.' : '') : 'Kunde inte hämta kontakterna. Kontrollera att behörigheten för kontakter är godkänd.';
    }
    if ($verb === 'kontakter_spara') {
        $picks = array_map('intval', array_filter(is_array($post['pick'] ?? null) ? $post['pick'] : [], static fn (mixed $v): bool => is_string($v) && ctype_digit($v) && strlen($v) <= 4));
        $r = flow_mail_contacts_import($tenant, $id, $picks);

        return !$r['ok'] ? 'Förhandsvisningen har gått ut. Hämta kontakterna igen.' : 'Importerade ' . $r['created'] . ' kontakter' . ($r['updated'] > 0 ? ', uppdaterade ' . $r['updated'] . ' befintliga' : '') . ($r['skipped'] > 0 ? ', hoppade över ' . $r['skipped'] : '') . '.';
    }

    return 'Okänd åtgärd.';
}

/**
 * HTML för en brevlåda: växeln, knappen «Importera kontakter» och (efter hämtning) listan med kryssrutor. $prefix är
 * installningar.integration_m365_ eller installningar.integration_google_; $anchor ankaret efter POST.
 *
 * @param array<string, mixed> $a kontoraden
 */
function flow_mail_contacts_html(array $a, string $prefix, string $anchor): string
{
    $form = static fn (string $verb, string $inner, string $btn, string $cls = 'btn'): string => '<form method="post" action="' . e(flow_url('index.php?p=installningar')) . '#' . e($anchor) . '" class="integ-form">'
        . flow_csrf_field() . '<input type="hidden" name="action" value="' . e($prefix . $verb) . '"><input type="hidden" name="id" value="' . e((string) $a['id']) . '">' . $inner
        . '<button class="' . e($cls) . '" type="submit">' . e($btn) . '</button></form>';
    $on = (int) $a['feat_contacts'] === 1;
    $h = ' <span class="hint">Kontakter: ' . ($on ? 'på' : 'av') . '</span> '
        . $form('kontakter', '<input type="hidden" name="on" value="' . ($on ? '0' : '1') . '">', $on ? 'Stäng av kontakter' : 'Slå på kontakter');
    if (!$on) {
        return $h;
    }
    $h .= ' ' . $form('kontakter_forhandsvisa', '', 'Importera kontakter');
    $p = flow_mail_contacts_preview_get((int) $a['tenant_id'], (string) $a['id']);
    if ($p === null) {
        return $h;
    }
    $list = '';
    foreach ($p['rows'] as $i => $c) {
        $list .= '<li><label><input type="checkbox" name="pick[]" value="' . (int) $i . '"' . ($c['dup'] ? '' : ' checked') . '> ' . e($c['name'] !== '' ? $c['name'] : $c['email']) . ' · ' . e($c['email'])
            . ($c['phone'] !== '' ? ' · ' . e($c['phone']) : '') . ($c['company'] !== '' ? ' · ' . e($c['company']) : '') . ($c['dup'] ? ' <span class="hint">finns redan</span>' : '') . '</label></li>';
    }

    return $h . '<div class="integ-contacts-preview"><p class="hint">Förhandsvisning. Inget sparas förrän du trycker Spara. Inget skrivs tillbaka till brevlådan.</p>'
        . (!empty($p['truncated']) ? '<p class="hint">Fler kontakter finns, bara de första ' . FLOW_MAIL_CONTACTS_MAX . ' visas.</p>' : '')
        . ($list === '' ? '<p class="hint">Inga kontakter med e-post hittades.</p>' : $form('kontakter_spara', '<ul>' . $list . '</ul>', 'Spara valda', 'btn btn-primary')) . '</div>';
}
