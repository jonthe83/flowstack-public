<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
require_once __DIR__ . '/contacts/ContactRepository.php';
require_once __DIR__ . '/bookings/repository.php';
require_once __DIR__ . '/reminders/ReminderRepository.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_suppress.php';
require_once __DIR__ . '/utskick_segment.php';
require_once __DIR__ . '/utskick/kontaktnamn.php';

/**
 * Målgruppens produktgrupper [[etikett, nyckel]] ur kundens krok mail_company (del utskick_products). Kunden utan krok har inga.
 *
 * @return list<array{0:string,1:string}>
 */
function flow_utskick_products(): array
{
    $r = function_exists('flow_ext_mail_part') ? flow_ext_mail_part('utskick_products') : null;

    return is_array($r) ? array_values($r) : [];
}

/**
 * @param array<string, mixed> $post
 * @return array{kind:string,company:string,product:string,q:string,seg?:array<string,mixed>,sender_company?:string}
 */
function flow_utskick_audience_spec(array $post): array
{
    $kind = (string) ($post['aud_kind'] ?? $post['kind'] ?? 'all');
    if ($kind === 'segment') {
        // Utan tillgång till segment blir det ett tomt filter (noll mottagare), aldrig «alla».
        if (!flow_utskick_segment_on()) {
            return ['kind' => 'custom', 'company' => '', 'product' => '', 'q' => ''];
        }
        $spec = ['kind' => 'segment', 'company' => '', 'product' => '', 'q' => '', 'seg' => flow_utskick_segment_norm($post['seg'] ?? null)];
        // Styr bara avsändaren, aldrig urvalet. Nyckeln finns bara i omskick, så andra sparade segment är oförändrade.
        $sender = $post['sender_company'] ?? '';

        return in_array($sender, flow_utskick_company_ids(), true) ? $spec + ['sender_company' => $sender] : $spec;
    }
    if (!in_array($kind, ['all', 'company', 'product', 'custom'], true)) {
        $kind = 'all';
    }
    $company = (string) ($post['aud_company'] ?? $post['company'] ?? '');
    if (!in_array($company, flow_utskick_company_ids(), true)) {
        $company = '';
    }
    $product = (string) ($post['aud_product'] ?? $post['product'] ?? '');
    if (!in_array($product, array_column(flow_utskick_products(), 1), true)) {
        $product = '';
    }
    $q = trim((string) ($post['aud_q'] ?? $post['q'] ?? ''));
    if (strlen($q) > 40) {
        $q = substr($q, 0, 40);
    }

    return ['kind' => $kind, 'company' => $company, 'product' => $product, 'q' => $q];
}

/** @param array<string, mixed> $row */
function flow_utskick_audience_from_campaign(array $row): array
{
    $raw = (string) ($row['audience'] ?? '');
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return flow_utskick_audience_spec([]);
    }

    return flow_utskick_audience_spec($decoded);
}

/** Schemasvar per anslutning, både ja och nej. Ett kastat undantag ger false och cachas inte. */
function flow_utskick_probe_cached(PDO $pdo, string $key, callable $probe): bool
{
    $store = flow_pdo_cache('utskick_probe');
    $cache = is_array($store[$pdo] ?? null) ? $store[$pdo] : [];
    if (array_key_exists($key, $cache)) {
        return (bool) $cache[$key];
    }
    try {
        $found = (bool) $probe();
    } catch (Throwable) {
        return false;
    }
    $cache[$key] = $found;
    $store[$pdo] = $cache;

    return $found;
}

function flow_utskick_has_column(PDO $pdo, string $table, string $column): bool
{
    if (!in_array($table, ['bookings', 'reminders'], true) || !in_array($column, ['job_type', 'contact_id'], true)) {
        return false;
    }

    return flow_utskick_probe_cached($pdo, 'col' . "\0" . $table . "\0" . $column, static function () use ($pdo, $table, $column): bool {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach (is_array($rows) ? $rows : [] as $col) {
                if (is_array($col) && (string) ($col['name'] ?? '') === $column) {
                    return true;
                }
            }

            return false;
        }
        $stmt = $pdo->query('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $pdo->quote($column));

        return $stmt !== false && (bool) $stmt->fetch(PDO::FETCH_ASSOC);
    });
}

function flow_utskick_table_exists(PDO $pdo, string $table): bool
{
    if (!in_array($table, ['contacts', 'bookings', 'reminders', 'mail_suppression', 'newsletter_recipients', 'newsletter_campaigns', 'contact_relation'], true)) {
        return false;
    }

    return flow_utskick_probe_cached($pdo, 'tbl' . "\0" . $table, static function () use ($pdo, $table): bool {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $stmt->execute([$table]);

            return (bool) $stmt->fetchColumn();
        }
        $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));

        return $stmt !== false && (bool) $stmt->fetchColumn();
    });
}

/**
 * $strict (kön): ett läsfel kastas i stället för att bli en tom målgrupp, annars avslutas kampanjen utan mottagare.
 *
 * @param array{kind:string,company:string,product:string,q:string} $spec
 * @return list<array{id:string,owner_email:string,email2:string,email3:string,owner_name_fold:string}>
 */
function flow_utskick_audience_rows(array $spec, int $limit, int $offset, bool $strict = false): array
{
    return flow_utskick_audience_read($spec, $limit, $strict, static fn (PDO $pdo, array $where, int $max): array => flow_contacts_audience_rows($pdo, $where['sql'], $where['params'], $max, max(0, $offset)));
}

/**
 * Keyset-variant: högst $limit rader med id > $afterId, i id-ordning. Samma returform och felhantering som offset-varianten.
 *
 * @param array{kind:string,company:string,product:string,q:string} $spec
 * @return list<array{id:string,owner_email:string,email2:string,email3:string,owner_name_fold:string}>
 */
function flow_utskick_audience_rows_after(array $spec, int $limit, string $afterId, bool $strict = false): array
{
    return flow_utskick_audience_read($spec, $limit, $strict, static fn (PDO $pdo, array $where, int $max): array => flow_contacts_audience_rows_after($pdo, $where['sql'], $where['params'], $max, $afterId));
}

/**
 * @param array<string,mixed> $spec
 * @param callable(PDO,array{sql:string,params:list<mixed>},int):array $fetchRows
 * @return list<array{id:string,owner_email:string,email2:string,email3:string,owner_name_fold:string}>
 */
function flow_utskick_audience_read(array $spec, int $limit, bool $strict, callable $fetchRows): array
{
    if ($limit < 1) {
        return [];
    }
    $pdo = flow_utskick_audience_pdo();
    try {
        $where = $pdo === null ? null : flow_utskick_audience_where($pdo, $spec); // ortsvillkoret läser kontakterna
    } catch (Throwable $e) {
        if ($strict) {
            throw $e;
        }

        return [];
    }
    if ($pdo === null || $where === null) {
        // Ett segment med villkor saknar WHERE bara när en tabell inte går att läsa.
        if ($strict && ($pdo === null || ($spec['kind'] === 'segment' && !flow_utskick_segment_is_empty($spec['seg'])))) {
            throw new RuntimeException('utskick: målgruppen går inte att läsa');
        }

        return [];
    }
    try {
        $rows = $fetchRows($pdo, $where, min(5000, $limit));
    } catch (Throwable $e) {
        if ($strict) {
            throw $e;
        }

        return [];
    }

    return flow_utskick_audience_shape($rows);
}

function flow_utskick_audience_pdo(): ?PDO
{
    if (!function_exists('flow_store')) {
        return null;
    }
    try {
        $pdo = flow_store()->pdo();
    } catch (Throwable) {
        return null;
    }

    return flow_utskick_table_exists($pdo, 'contacts') ? $pdo : null;
}

/**
 * WHERE-villkoret för målgruppen. Null när målgruppen är tom (fel kind, saknat värde eller saknad produktkälla).
 *
 * @param array{kind:string,company:string,product:string,q:string} $spec
 * @return array{sql:string,params:list<mixed>}|null
 */
function flow_utskick_audience_where(PDO $pdo, array $spec): ?array
{
    $where = ["(owner_email != '' OR email2 != '' OR email3 != '')"];
    $params = [];
    if ($spec['kind'] === 'company') {
        if ($spec['company'] === '') {
            return null;
        }
        $where[] = 'company = ?';
        $params[] = $spec['company'];
    } elseif ($spec['kind'] === 'product') {
        if ($spec['product'] === '') {
            return null;
        }
        $productSql = flow_utskick_product_contact_sql($pdo, $spec['product']);
        if ($productSql['sql'] === '') {
            return null;
        }
        $where[] = 'id IN (' . $productSql['sql'] . ')';
        array_push($params, ...$productSql['params']);
    } elseif ($spec['kind'] === 'custom') {
        $q = $spec['q'];
        if ($q === '') {
            return null;
        }
        $like = flow_utskick_like_prefix($q);
        $where[] = "(owner_name_fold LIKE ? ESCAPE '\\' OR city_fold LIKE ? ESCAPE '\\')";
        $params[] = $like;
        $params[] = $like;
    } elseif ($spec['kind'] === 'segment') {
        $segment = flow_utskick_segment_where($pdo, $spec['seg'], (int) ($spec['campaign_id'] ?? 0));
        if ($segment === null) {
            return null;
        }
        $where[] = $segment['sql'];
        array_push($params, ...$segment['params']);
    }

    return ['sql' => implode(' AND ', $where), 'params' => $params];
}

/**
 * @param list<mixed> $rows
 * @return list<array{id:string,owner_email:string,email2:string,email3:string,owner_name_fold:string}>
 */
function flow_utskick_audience_shape(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $out[] = [
            'id' => (string) ($row['id'] ?? ''),
            'owner_email' => (string) ($row['owner_email'] ?? ''),
            'email2' => (string) ($row['email2'] ?? ''),
            'email3' => (string) ($row['email3'] ?? ''),
            'owner_name_fold' => (string) ($row['owner_name_fold'] ?? ''),
        ];
    }

    return $out;
}

/** @return array{sql:string,params:list<int|string>} */
function flow_utskick_product_contact_sql(PDO $pdo, string $product): array
{
    $parts = [];
    $params = [];
    if (flow_utskick_table_exists($pdo, 'bookings') && flow_utskick_has_column($pdo, 'bookings', 'job_type')) {
        $parts[] = flow_bookings_product_contact_select();
        array_push($params, flow_tenant_param(), $product); // fas 4: tenant och produkt
    }
    if (flow_utskick_table_exists($pdo, 'reminders') && flow_utskick_has_column($pdo, 'reminders', 'job_type')) {
        $parts[] = flow_reminders_product_contact_select();
        array_push($params, flow_tenant_param(), $product); // fas 4: tenant och produkt
    }
    if ($parts === []) {
        return ['sql' => '', 'params' => []];
    }

    return ['sql' => implode(' UNION ', $parts), 'params' => $params];
}

function flow_utskick_like_prefix(string $q): string
{
    $q = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);

    return $q . '%';
}

function flow_utskick_first_name(string $fold): string
{
    $fold = trim($fold);
    if ($fold === '') {
        return '';
    }
    $parts = preg_split('/\s+/u', $fold) ?: [];
    $token = (string) ($parts[0] ?? '');
    if ($token === '') {
        return '';
    }

    return mb_convert_case($token, MB_CASE_TITLE, 'UTF-8');
}

/**
 * @param array{kind:string,company:string,product:string,q:string} $spec
 * @return list<array{email:string,contact_id:string,first_name:string}>
 */
function flow_utskick_audience_chunk(array $spec, int $limit, int $offset): array
{
    $rows = flow_utskick_audience_rows($spec, $limit, $offset);
    $out = [];
    $seen = [];
    foreach ($rows as $row) {
        $name = flow_utskick_first_name($row['owner_name_fold']);
        foreach ([$row['owner_email'], $row['email2'], $row['email3']] as $raw) {
            $email = flow_utskick_email($raw);
            if ($email === '' || isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            $out[] = ['email' => $email, 'contact_id' => $row['id'], 'first_name' => $name];
        }
    }

    return $out;
}

/**
 * Får adressen brevet? Spärrlistan för alla urval, för segment även adressens egen historik.
 * Samma prövning i räkningen, granskningslistan och kön. Går historiken inte att läsa får ingen brevet;
 * med $strict (kön) kastas felet, så att kampanjen försöks igen.
 *
 * @param array<string,mixed> $spec
 * @return callable(string):bool
 */
function flow_utskick_audience_filter(array $spec, bool $strict = false): callable
{
    $blocked = flow_utskick_suppression_map();
    $segment = null;
    if ($spec['kind'] === 'segment') {
        try {
            $segment = flow_utskick_segment_email_filter(flow_store()->pdo(), $spec['seg'], (int) ($spec['campaign_id'] ?? 0));
        } catch (Throwable $e) {
            if ($strict) {
                throw $e;
            }
            $segment = static fn (string $email): bool => false;
        }
    }

    return static fn (string $email): bool => $email !== '' && !isset($blocked[$email]) && ($segment === null || $segment($email));
}

/**
 * De första mottagarna i urvalet, för granskning på skärmen. Bara kontakter användaren får öppna i Kontakter.
 *
 * @param array<string,mixed> $spec
 * @return list<array{contact_id:string,name:string,email:string}>
 */
function flow_utskick_audience_preview(array $spec, int $max): array
{
    if (!flow_record_company_allowed(null)) {
        return []; // Inloggad utan något bolag ser inga kontakter alls.
    }
    $allowed = flow_utskick_audience_filter($spec);
    $out = [];
    $afterId = '';
    do {
        $rows = flow_utskick_audience_rows_after($spec, 100, $afterId);
        $people = $rows === [] ? [] : flow_contacts_row_names(flow_store()->pdo(), array_column($rows, 'id'));
        foreach ($rows as $row) {
            $afterId = $row['id'];
            if (!($people[$row['id']]['allowed'] ?? false)) {
                continue;
            }
            foreach ([$row['owner_email'], $row['email2'], $row['email3']] as $raw) {
                $email = flow_utskick_email($raw);
                if (count($out) < $max && !isset($out[$email]) && $allowed($email)) {
                    $out[$email] = ['contact_id' => $row['id'], 'name' => $people[$row['id']]['name'], 'email' => $email];
                }
            }
        }
    } while (count($rows) === 100 && count($out) < $max);

    return array_values($out);
}

/**
 * $strict (bekräftelsen): ett läsfel kastas i stället för att räknas som noll mottagare.
 *
 * @param array{kind:string,company:string,product:string,q:string} $spec
 */
function flow_utskick_audience_count(array $spec, bool $strict = false): int
{
    // campaign_id sparas aldrig i målgruppen, så tvätten släpper den: bär med den.
    $spec = flow_utskick_audience_spec($spec) + ['campaign_id' => (int) ($spec['campaign_id'] ?? 0)];
    $allowed = flow_utskick_audience_filter($spec, $strict);
    $seen = [];
    $afterId = '';
    do {
        $rows = flow_utskick_audience_rows_after($spec, 500, $afterId, $strict);
        foreach ($rows as $row) {
            foreach ([$row['owner_email'], $row['email2'], $row['email3']] as $raw) {
                $email = flow_utskick_email($raw);
                if (isset($seen[$email]) || !$allowed($email)) {
                    continue;
                }
                $seen[$email] = true;
            }
        }
        if ($rows !== []) {
            $afterId = $rows[array_key_last($rows)]['id'];
        }
    } while (count($rows) === 500);

    return count($seen);
}

/** @return array{ok:bool,count:int} */
function flow_utskick_audience_intent(): array
{
    $spec = flow_utskick_audience_spec($_GET);

    return ['ok' => true, 'count' => flow_utskick_audience_count($spec)];
}
