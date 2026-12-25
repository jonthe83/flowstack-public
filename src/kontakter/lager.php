<?php

declare(strict_types=1);

/**
 * Registret: sökväg, minnescache, laddning, borttagningstak och mutering.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_kontakter_path(): string
{
    return flow_data_dir() . '/kontakter.json';
}

/**
 * Nyckel för registret i den här requesten. JSON-läget tar med filens
 * storlek och mtime så en skrivning i samma sekund inte lämnar den gamla listan.
 */
function flow_kontakter_mem_key(?FlowPdoContactStore $sql): string
{
    $req = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? '0');
    if ($sql instanceof FlowPdoContactStore) {
        return 'sql|' . $req;
    }
    $path = flow_kontakter_path();
    clearstatcache(true, $path);
    $size = is_file($path) ? (int) filesize($path) : 0;
    $mtime = is_file($path) ? (int) filemtime($path) : 0;

    return 'json|' . $req . '|' . $mtime . '|' . $size;
}

/** @return array<string, array<string, mixed>> */
function flow_kontakter_load(): array
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    $key = flow_kontakter_mem_key($sql instanceof FlowPdoContactStore ? $sql : null);
    if (
        isset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY'])
        && is_array($GLOBALS['_FLOW_KONTAKTER_MEM'])
        && $GLOBALS['_FLOW_KONTAKTER_MEM_KEY'] === $key
    ) {
        return $GLOBALS['_FLOW_KONTAKTER_MEM'];
    }
    $GLOBALS['_FLOW_KONTAKTER_LOADS'] = (int) ($GLOBALS['_FLOW_KONTAKTER_LOADS'] ?? 0) + 1;
    $hook = $GLOBALS['_FLOW_KONTAKTER_LOAD_HOOK'] ?? null;
    if ($hook instanceof Closure) {
        $hook();
    }
    if (!$sql instanceof FlowPdoContactStore) {
        if (!empty($GLOBALS['_FLOW_STORE_OPENING'])) {
            return [];
        }
        if (function_exists('flow_kontakter_sql_fail')) {
            flow_kontakter_sql_fail();
        }
        throw new RuntimeException('Kontaktregistret kan inte sparas.');
    }
    $rows = $sql->sqlAll();
    $GLOBALS['_FLOW_KONTAKTER_MEM'] = $rows;
    $GLOBALS['_FLOW_KONTAKTER_MEM_KEY'] = $key;

    return $rows;
}

/** Högst så många kontakter får en beslutad sammanslagning eller skräpradering ta bort per anrop. */
const FLOW_KONTAKTER_DECIDED_REMOVE_MAX = 50;
/** Från den här storleken gäller även taket 5 % av registret. Mindre register får ta bort de beslutade raderna. */
const FLOW_KONTAKTER_DECIDED_REMOVE_LARGE = 200;
const FLOW_KONTAKTER_DECIDED_REMOVE_SHARE = 0.05;

/** Ryms en beslutad radering av $removed kontakter i ett register med $before rader? */
function flow_kontakter_decided_remove_ok(int $before, int $removed): bool
{
    if ($removed <= 0) {
        return true;
    }
    if ($removed > FLOW_KONTAKTER_DECIDED_REMOVE_MAX) {
        return false;
    }
    if ($before >= FLOW_KONTAKTER_DECIDED_REMOVE_LARGE && $removed > (int) floor($before * FLOW_KONTAKTER_DECIDED_REMOVE_SHARE)) {
        return false;
    }

    return true;
}

/**
 * Beslutad radering (sammanslagning, skräpkontakter) med tak.
 * $fn körs på en kopia. Över taket sparas ingenting, felloggen får en rad
 * och svaret är null. Annars sparas kopian och $fn:s svar returneras.
 *
 * @param callable(array<string, array<string, mixed>>): mixed $fn
 */
function flow_kontakter_decided_remove(callable $fn, string $surface): mixed
{
    $GLOBALS['_FLOW_KONTAKTER_DECIDED_BLOCKED'] = null;

    return flow_kontakter_mutate(static function (array &$contacts) use ($fn, $surface): mixed {
        $copy = $contacts;
        $out = $fn($copy);
        $before = count($contacts);
        $removed = count(array_diff_key($contacts, $copy));
        if (!flow_kontakter_decided_remove_ok($before, $removed)) {
            $GLOBALS['_FLOW_KONTAKTER_DECIDED_BLOCKED'] = ['surface' => $surface, 'before' => $before, 'removed' => $removed];
            if (function_exists('flow_log_app_error')) {
                flow_log_app_error($surface, 'Radering över taket avbruten: ' . $removed . ' av ' . $before . ' kontakter');
            }

            return null;
        }
        $contacts = $copy;

        return $out;
    }, true);
}

/**
 * Mjuk radering av kända kontakter (arkiv i contacts_deleted, deleted_at/deleted_by). Raden syns inte längre i lista,
 * sök, dubblettkontroll eller uppslag, men finns kvar och kan ångras med flow_kontakter_restore_deleted().
 *
 * @param list<string> $ids
 * @return list<string> id som arkiverades
 */
function flow_kontakter_soft_delete(array $ids, string $reason, bool $allowMass = false): array
{
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        throw new RuntimeException('Kontaktregistret kan inte sparas.');
    }
    $by = function_exists('flow_auth_user_email') ? trim((string) (flow_auth_user_email() ?? '')) : '';
    $done = $sql->softDelete($ids, $by !== '' ? $by : 'system', $reason, $allowMass);
    flow_kontakter_after_write();

    return $done;
}

/**
 * Raderade kontakter för vyn Raderade: [id, row (avkodad row_json), deleted_at, deleted_by]. Bara bolag aktören får se.
 * shortcut: hämtar högst 5 × limit arkivrader och filtrerar, så en lista full av andra bolags rader kan visa färre; ge vyn paginering vid behov.
 *
 * @return list<array{id:string,row:array<string,mixed>,deleted_at:string,deleted_by:string}>
 */
function flow_kontakter_list_deleted(int $limit = 200): array
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return [];
    }
    $out = [];
    foreach ($sql->listDeleted(max(1, $limit) * 5) as $arch) {
        $row = json_decode((string) ($arch['row_json'] ?? ''), true);
        if (!is_array($row)) {
            continue;
        }
        if (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($row['company'] ?? null)) {
            continue;
        }
        $out[] = ['id' => (string) $arch['id'], 'row' => $row, 'deleted_at' => (string) $arch['deleted_at'], 'deleted_by' => (string) ($arch['deleted_by'] ?? '')];
        if (count($out) >= $limit) {
            break;
        }
    }

    return $out;
}

/** Arkivraden för en raderad kontakt, null när id inte är raderat (eller tabellen saknas). */
function flow_kontakter_deleted_row(string $id): ?array
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;

    return $sql instanceof FlowPdoContactStore ? $sql->deletedRow(trim($id)) : null;
}

/** Ångra mjuk radering: raden tillbaka som den var, deleted_at nollställd. False när ingen raderad rad finns. */
function flow_kontakter_restore_deleted(string $id): bool
{
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return false;
    }
    try {
        $ok = $sql->restoreDeleted(trim($id));
    } catch (Throwable) {
        return false; // arkivtabellen saknas (äldre schema): anroparen faller tillbaka på ångerbatchens kopia
    }
    flow_kontakter_after_write();

    return $ok;
}

function flow_kontakter_after_write(): void
{
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }
    flow_kontakter_generation_bump();
}

/** Ökas vid kontaktskrivning så bolagsvalets kontaktcache inte svarar med gammal ort i samma körning. */
function flow_kontakter_generation_bump(): void
{
    $GLOBALS['_FLOW_KONTAKTER_EPOCH'] = (int) ($GLOBALS['_FLOW_KONTAKTER_EPOCH'] ?? 0) + 1;
}

/**
 * @param callable(array<string, array<string, mixed>>): mixed $fn
 */
function flow_kontakter_mutate(callable $fn, bool $allowMass = false): mixed
{
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        if (!empty($GLOBALS['_FLOW_STORE_OPENING'])) {
            throw new RuntimeException('Kontaktregistret kan inte sparas.');
        }
        if (function_exists('flow_kontakter_sql_fail')) {
            flow_kontakter_sql_fail();
        }
        throw new RuntimeException('Kontaktregistret kan inte sparas.');
    }
    $result = $sql->mutate(static function (array &$contacts) use ($fn): mixed {
        $result = $fn($contacts);
        foreach ($contacts as $id => $row) {
            if (is_array($row)) {
                $norm = flow_idnr_normalize_row($row);
                if ($norm !== $row) { // oförändrade rader delar minne med före-läget
                    $contacts[$id] = $norm;
                }
            }
        }
        return $result;
    }, $allowMass);
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }
    flow_kontakter_generation_bump();

    return $result;
}

/**
 * Som flow_kontakter_mutate, men $fn får bara kontakterna i $ids (och kan lägga till nya).
 * Läser och skriver inte resten av registret. Null i $ids: ingen riktad väg finns, ta hela registret.
 * $ids får vara en funktion som räknar fram id:n i skrivtransaktionen (null därifrån = hela registret).
 *
 * @param list<string>|callable(): (list<string>|null)|null $ids
 * @param callable(array<string, array<string, mixed>>): mixed $fn
 */
function flow_kontakter_mutate_ids(array|callable|null $ids, callable $fn, bool $allowMass = false): mixed
{
    if ($ids === null) {
        return flow_kontakter_mutate($fn, $allowMass);
    }
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if (!$sql instanceof FlowPdoContactStore) {
        return flow_kontakter_mutate($fn, $allowMass);
    }
    $result = $sql->mutateIds($ids, static function (array &$contacts) use ($fn): mixed {
        $result = $fn($contacts);
        foreach ($contacts as $id => $row) {
            if (is_array($row)) {
                $norm = flow_idnr_normalize_row($row);
                if ($norm !== $row) { // oförändrade rader delar minne med före-läget
                    $contacts[$id] = $norm;
                }
            }
        }
        return $result;
    }, $allowMass);
    unset($GLOBALS['_FLOW_KONTAKTER_MEM'], $GLOBALS['_FLOW_KONTAKTER_MEM_KEY']);
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget(null);
    }
    flow_kontakter_generation_bump();

    return $result;
}
