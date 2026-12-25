<?php

declare(strict_types=1);

/**
 * SQL-listan: synk, återuppbyggnad, sparning och uppslag.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_sql_list_sync(FlowPdoInkorgStore $store, string $fp): void
{
    $t0 = microtime(true);
    $held = false;
    unset($GLOBALS['_FLOW_INKORG_LIST_SYNC']);
    try {
        $fp = $store->listFingerprint();
        $stamp = $store->listStamp();
        if ($stamp === $fp) {
            return;
        }
        // Tom stämpel byggs av ix_part=counts eller tick, inte av sidträffen.
        $part = (string) ($GLOBALS['_FLOW_INKORG_PART'] ?? '');
        if ($part === '' && function_exists('flow_inkorg_ix_part')) {
            $part = flow_inkorg_ix_part();
        }
        $first = $stamp === '' && $part === 'counts';
        if (!$first && !flow_inkorg_sql_may_rebuild()) {
            $GLOBALS['_FLOW_INKORG_LIST_SYNC'] = 'skip';

            return;
        }
        // Listan finns. ix_part=counts räknar de raderna. En ombyggnad håller
        // låset tills hela mejlboxen är omskriven, och nästa anrop svarar då
        // med en tom påse som ritas som 0.
        if ($part === 'counts' && $stamp !== '') {
            $GLOBALS['_FLOW_INKORG_LIST_SYNC'] = 'rows';

            return;
        }
        if (!flow_db_get_lock($store->pdo(), flow_inkorg_list_lock())) {
            $GLOBALS['_FLOW_INKORG_LIST_SYNC'] = 'locked';

            return;
        }
        $held = true;
        $fp = $store->listFingerprint();
        if ($store->listStamp() === $fp) {
            return;
        }
        $GLOBALS['_FLOW_INKORG_LIST_REBUILD'] = (int) ($GLOBALS['_FLOW_INKORG_LIST_REBUILD'] ?? 0) + 1;
        flow_inkorg_compute_mark('sql_list_sync');
        ignore_user_abort(true);
        @set_time_limit(300);
        flow_inkorg_sql_list_rebuild($store, $fp);
        $store->noteListRebuild();
    } finally {
        if ($held) {
            flow_db_release_lock($store->pdo(), flow_inkorg_list_lock());
        }
        if (function_exists('flow_timing_span')) {
            flow_timing_span('sql_list_sync', microtime(true) - $t0);
        }
    }
}

/**
 * Samma rader som ombyggnaden, utan att skriva inkorg_list. Används när
 * stämpeln är tom och låset redan är taget, så sidan kan ritas ändå.
 *
 * @return array{0: list<array<string, mixed>>, 1: array<string, int>}
 */
function flow_inkorg_sql_list_rows(FlowPdoInkorgStore $store): array
{
    $groups = [];
    $sources = [];
    foreach ($store->listMessages() as $m) {
        if (!is_array($m)) {
            continue;
        }
        $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
        if ($tid === '') {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        $sources[$src] = ($sources[$src] ?? 0) + 1;
        $groups[$tid][] = $m;
    }
    $meta = $store->threadsMap();
    $rows = [];
    foreach ($groups as $tid => $msgs) {
        usort($msgs, static fn(array $a, array $b): int => strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? '')));
        $rows[] = flow_inkorg_fast_list_row((string) $tid, $msgs, (array) ($meta[$tid] ?? []));
    }

    return [$rows, $sources];
}

function flow_inkorg_list_rebuild_authorized(): bool
{
    if (function_exists('flow_inkorg_hook_authorized') && flow_inkorg_hook_authorized()) {
        return true;
    }
    if (!function_exists('flow_hook_scoped_authorized')) {
        $path = dirname(__DIR__) . '/hook_scoped_tokens.php';
        if (is_file($path)) {
            require_once $path;
        }
    }

    return function_exists('flow_hook_scoped_authorized') && flow_hook_scoped_authorized('inkorg.list_rebuild');
}

/** Bygger om listan, stämpeln och räknarcachen. Mejl och trådar lämnas. */
function flow_inkorg_list_rebuild_hook(): array
{
    $store = function_exists('flow_inkorg_pdo_store') ? flow_inkorg_pdo_store() : null;
    if (!$store instanceof FlowPdoInkorgStore) {
        return ['ok' => false, 'error' => 'Ingen SQL-inkorg.', 'status' => 400];
    }
    ignore_user_abort(true);
    @set_time_limit(300);
    if (!flow_db_get_lock($store->pdo(), flow_inkorg_list_lock())) {
        return ['ok' => true, 'locked' => 1, 'stamp' => $store->listStamp()];
    }
    try {
        $fp = $store->listFingerprint();
        $GLOBALS['_FLOW_INKORG_LIST_REBUILD'] = (int) ($GLOBALS['_FLOW_INKORG_LIST_REBUILD'] ?? 0) + 1;
        flow_inkorg_compute_mark('sql_list_sync');
        flow_inkorg_sql_list_rebuild($store, $fp);
        $store->noteListRebuild();
    } finally {
        flow_db_release_lock($store->pdo(), flow_inkorg_list_lock());
    }

    return ['ok' => true, 'locked' => 0, 'stamp' => $store->listStamp()];
}

function flow_inkorg_sql_list_rebuild(FlowPdoInkorgStore $store, string $fp): void
{
    [$rows, $sources] = flow_inkorg_sql_list_rows($store);
    $GLOBALS['_FLOW_INKORG_LIST_REBUILDING'] = true;
    // Historik som bara finns i inkorg_list (import, utan mejl i inkorg_messages)
    // får inte raderas när ombyggnaden ser färre rader än listan. En tom mejlbox
    // ritade då 0 ärenden och 0 Historik efter cutover.
    $before = $store->countList();
    $keepHistory = $before < 0 || $before > count($rows);
    if ($keepHistory) {
        // #766: en transaktion per del om 100 rader i stället för en per rad.
        foreach (array_chunk($rows, 100) as $chunk) {
            flow_inkorg_sql_save_list_chunk($store, $chunk);
        }
    } else {
        $store->replaceListRows($rows);
    }
    $store->countCachePut(flow_tenant_settings_key('__sources'), ['sources' => $sources]);
    $store->setListStamp($fp);
    $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] = $sources;
    if ($keepHistory) {
        $GLOBALS['_FLOW_INKORG_LIST_SYNC'] = 'kept';
    }
    unset($GLOBALS['_FLOW_INKORG_LIST_REBUILDING']);
}

/**
 * #766: sparar en del av listraderna i EN transaktion. Vid låskonflikt (MySQL 1213/1205) görs högst tre försök,
 * med ökande väntetid. Inne i en yttre transaktion prövar flow_tenant_upsert inte om, därför ligger retryn här.
 * Andra fel kastas vidare.
 *
 * @param list<mixed> $chunk
 */
function flow_inkorg_sql_save_list_chunk(FlowPdoInkorgStore $store, array $chunk): void
{
    for ($try = 1; ; $try++) {
        try {
            flow_pdo_transaction($store->pdo(), static function () use ($store, $chunk): void {
                foreach ($chunk as $row) {
                    if (is_array($row)) {
                        $store->saveListRow($row);
                    }
                }
            });

            return;
        } catch (PDOException $e) {
            if ($try >= 3 || !flow_pdo_is_lock_conflict($e)) {
                throw $e;
            }
            usleep(20000 * $try);
        }
    }
}

/**
 * Tomma fält i projektionen lämnar kvar det som redan står på listraden.
 * Status, tilldelning och övriga skrivfält från trådraden skrivs alltid över.
 *
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $built
 * @return array<string, mixed>
 */
function flow_inkorg_sql_list_keep(array $existing, array $built, bool $fromThread): array
{
    $out = $existing;
    foreach ($built as $key => $value) {
        if ($value === null) {
            continue;
        }
        if (is_string($value) && trim($value) === '' && trim((string) ($existing[$key] ?? '')) !== '') {
            continue;
        }
        if (is_array($value) && $value === [] && is_array($existing[$key] ?? null) && $existing[$key] !== []) {
            continue;
        }
        $out[$key] = $value;
    }
    if ($fromThread) {
        foreach (['id', 'status', 'assignee', 'deleted', 'deleted_at', 'tags', 'read', 'company', 'updated_at', 'labels', 'manual_tags', 'auto_quote_manual'] as $key) {
            if (array_key_exists($key, $built)) {
                $out[$key] = $built[$key];
            }
        }
    }
    if (trim((string) ($out['id'] ?? '')) === '') {
        $out['id'] = (string) ($built['id'] ?? $existing['id'] ?? '');
    }

    return $out;
}

/** @return list<array<string, mixed>> */
function flow_inkorg_sql_list_project(FlowPdoInkorgStore $store, string $box): array
{
    [$rows, $sources] = flow_inkorg_sql_list_rows($store);
    $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] = $sources;
    $out = [];
    foreach ($rows as $row) {
        if ((string) ($row['company'] ?? '') === $box) {
            $out[] = $row;
        }
    }
    usort($out, static fn(array $a, array $b): int => strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? '')));

    return $out;
}

/** Sentinelstämpel under ett resumerbart helbygge (tickens catch-up): icke-tom, aldrig lika med fingerprinten. */
const FLOW_INKORG_CATCHUP_SENTINEL = 'catchup|';

/**
 * Delar liststämpeln (samma format som listFingerprint) i sina komponenter. Allt som inte följer formatet
 * (tom, «light», sentinel, annat) ger null.
 *
 * @return array{mn: int, mrecv: string, mupd: string, mrev: int, tn: int, tupd: string, trev: int}|null
 */
function flow_inkorg_list_stamp_parse(string $stamp): ?array
{
    $d = '(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)?';
    if (preg_match('/^sql\|(\d+):' . $d . ':' . $d . ':r(\d+)\|sql\|(\d+):' . $d . ':r(\d+)$/', $stamp, $m) !== 1) {
        return null;
    }

    return ['mn' => (int) $m[1], 'mrecv' => $m[2], 'mupd' => $m[3], 'mrev' => (int) $m[4], 'tn' => (int) $m[5], 'tupd' => $m[6], 'trev' => (int) $m[7]];
}

/**
 * Bygger om en listrad ur mejl och trådrad. $stamp=false (tickens catch-up): stämpeln lämnas orörd, så den bara
 * sätts när hela catch-upen är klar, och en rad som inte ändrats skrivs inte om. Standardvärdet är det gamla beteendet.
 */
function flow_inkorg_sql_refresh_thread(FlowPdoInkorgStore $store, string $tid, bool $stamp = true): void
{
    $cur = $stamp ? $store->listStamp() : '';
    // Under ett helbygge (sentinel) får en enskild tråd inte göra stämpeln «färsk» före resten.
    $hadList = $cur !== '' && !str_starts_with($cur, FLOW_INKORG_CATCHUP_SENTINEL);
    $existing = $store->listRow($tid) ?? [];
    $msgs = $store->findMessagesByThread($tid);
    usort($msgs, static fn(array $a, array $b): int => strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? '')));
    $meta = (array) ($store->threadsByIds([$tid])[$tid] ?? []);
    if ($msgs === [] && $meta === []) {
        if ($existing === []) {
            $store->deleteListRow($tid);
        }
    } else {
        $built = flow_inkorg_fast_list_row($tid, $msgs, $meta);
        if ($existing !== []) {
            $built = flow_inkorg_sql_list_keep($existing, $built, $meta !== []);
        }
        // Samma JSON som saveListRow skulle skriva: ingen skrivning, sökdoc-upsert eller räknarrensning för en oförändrad rad.
        if ($stamp || $existing === [] || json_encode($built, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !== json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) {
            $store->saveListRow($built);
        }
    }
    unset($GLOBALS['_FLOW_INKORG_LIGHT'], $GLOBALS['_FLOW_INKORG_LIGHT_FP']);
    // Raden är byggd nu: en köad rättning efter commit (touchListThread i transaktion) vore en andra, identisk ombyggnad.
    unset($GLOBALS['_FLOW_IX_LIST_PENDING'][spl_object_id($store->pdo())]['tids'][$tid]);
    if ($hadList && empty($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT'])) {
        $store->setListStamp($store->listFingerprint());
    }
}

/** Säkerhetstak för trådar per tick i catch-upen. Varje tråd är ca 14 frågor; deadline är den verkliga gränsen. */
const FLOW_INKORG_CATCHUP_BATCH = 200;
/** Fler ändrade trådar än så går inte att ta inkrementellt: helbygge. */
const FLOW_INKORG_CATCHUP_MAX_CHANGED = 200;
/** En markör utan framsteg på så här länge kastas (t sätts om vid varje sparning med framsteg). */
const FLOW_INKORG_CATCHUP_MARKER_TTL = 3600;
/** Nedre marginal (s) på fönstret för ändrade rader: en skrivning kan commit:as efter att stämpeln sattes (som mentionDelta). */
const FLOW_INKORG_CATCHUP_MARGIN = 600;

/** Batchstorlek; testerna kan sänka den via $GLOBALS för att provköra portioner utan hundratals trådar. */
function flow_inkorg_catchup_batch(): int
{
    return max(1, (int) ($GLOBALS['_FLOW_INKORG_CATCHUP_BATCH'] ?? FLOW_INKORG_CATCHUP_BATCH));
}

/** @return array<string, mixed>|null */
function flow_inkorg_catchup_marker_get(PDO $pdo): ?array
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $raw = flow_settings_value($pdo, $driver, flow_tenant_settings_key('inkorg_list_catchup'));
    $m = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($m) || !in_array($m['mode'] ?? '', ['inc', 'full'], true) || time() - (int) ($m['t'] ?? 0) > FLOW_INKORG_CATCHUP_MARKER_TTL) {
        return null;
    }

    return $m;
}

/** @param array<string, mixed>|null $m null raderar markören (tomt värde: settings har ingen DELETE-väg) */
function flow_inkorg_catchup_marker_put(PDO $pdo, ?array $m): void
{
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    flow_settings_put($pdo, $driver, flow_tenant_settings_key('inkorg_list_catchup'), $m === null ? '' : (string) json_encode($m));
}

/**
 * Vilka komponenter i fingerprinten som skiljer sig (bara namn, inga adresser, ämnen eller id).
 * Underlag för att utreda vad som får stämpeln att halka.
 *
 * @param array<string, mixed>|null $old
 * @param array<string, mixed>|null $new
 */
function flow_inkorg_catchup_diff(string $oldStamp, ?array $old, ?array $new): string
{
    if ($old === null || $new === null) {
        return $oldStamp === '' ? 'tom' : 'otolkbar';
    }
    $bits = [];
    foreach (['mn' => 'mejl', 'mrecv' => 'recv', 'mupd' => 'upd', 'tn' => 'trad', 'tupd' => 'tradupd'] as $key => $name) {
        if ($old[$key] !== $new[$key]) {
            $bits[] = $name;
        }
    }
    $rev = ($new['mrev'] + $new['trev']) - ($old['mrev'] + $old['trev']);

    return implode(',', $bits) . ($bits !== [] ? ',' : '') . 'rev(' . ($rev >= 0 ? '+' : '') . $rev . ')';
}

/**
 * Fast ordlista för loggraden (inga data): forts = pågående helbygge, tom = tom/otolkbar stämpel (tom stämpel efter
 * clearListStamp eller nytt bygge), delete = färre mejl eller trådar, skrivning = ändrade rader går att peka ut (en skrivväg
 * lämnade stämpeln), okand = bara rev skiljer. Vilken skrivväg det var syns inte i stämpeln; sync-testet mäter vägarna.
 *
 * @param array<string, mixed>|null $old
 * @param array<string, mixed> $new
 */
function flow_inkorg_catchup_trigger(bool $sentinel, ?array $old, array $new): string
{
    if ($sentinel) {
        return 'forts';
    }
    if ($old === null) {
        return 'tom';
    }
    if ($new['mn'] < $old['mn'] || $new['tn'] < $old['tn']) {
        return 'delete';
    }

    return $old['mupd'] !== $new['mupd'] || $old['tupd'] !== $new['tupd'] || $old['mn'] !== $new['mn'] || $old['tn'] !== $new['tn'] ? 'skrivning' : 'okand';
}

/** @param array<string, mixed> $info */
function flow_inkorg_catchup_log(string $typ, array $info, float $t0, int $q0): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    $ms = (int) round((microtime(true) - $t0) * 1000);
    $q = (int) ($GLOBALS['_FLOW_DB_QCOUNT'] ?? 0) - $q0;
    flow_log_app_error('inkorg', 'inkorg lista ' . $typ . ' trådar=' . (int) ($info['n'] ?? 0) . ' ' . $ms . ' ms q=' . $q . ' fel=' . (int) ($info['fel'] ?? 0) . ' diff=' . (string) ($info['diff'] ?? '') . ' trigger=' . (string) ($info['trigger'] ?? 'okand'), [
        'level' => 'info',
        'fingerprint' => hash('sha256', 'inkorg-list-catchup|' . $typ), // fast nyckel: olika ms och antal ska inte bli olika grupper
        'dedupe_seconds' => 600,
        'path' => '/tick',
    ]);
}

/**
 * Trådar vars mejl eller trådrad skrivits sedan stämpeln sattes. Index (tenant_id, updated_at) på båda tabellerna.
 * Fönstret börjar FLOW_INKORG_CATCHUP_MARGIN s före gamla MAX(updated_at) (commit-fördröjning, som mentionDelta).
 * shortcut: marginalen är kalendertid i serverns tidszon, så timmen som upprepas vid övergången till vintertid
 * (nästa gång okt 2027) täcks inte fullt ut; upgrade: 4200 s marginal som MessageRepository::mentionDelta om det visar sig.
 *
 * Null (→ helbygge) när fler än taket, eller när antalet rader ökat mer än fönstret kan förklara: en rad som är
 * bakdaterad eller har NULL updated_at syns inte i fönstret. Kontrollen räknar rader med updated_at >= gamla MAX
 * minus en (raden som definierade MAX fanns redan): fler tillagda rader än så finns inte att hitta här.
 * shortcut: en ändrad gammal rad som flyttas upp i fönstret samtidigt som en bakdaterad läggs till maskerar
 * varandra (samma antal syns); admin-hooken inkorg.list_rebuild rättar. Upgrade: radantal per fönster i stämpeln.
 *
 * @param array<string, mixed> $old
 * @param array<string, mixed> $new
 * @return list<string>|null
 */
function flow_inkorg_catchup_changed(PDO $pdo, array $old, array $new): ?array
{
    $cap = FLOW_INKORG_CATCHUP_MAX_CHANGED + 1;
    $ids = [];
    // Samma urval som findMessagesByThread: kolumnen thread_id, tom hoppas över (som ombyggnaden gör).
    // Tomt gammalt MAX betyder noll rader med updated_at (anroparen har redan skickat nya rader till helbygge): ingen jämförelse mot ''.
    if ($old['mupd'] !== '') {
        $from = date('Y-m-d H:i:s', strtotime($old['mupd']) - FLOW_INKORG_CATCHUP_MARGIN);
        foreach (flow_inbox_messages($pdo)->threadIdsUpdatedSince($from, $cap) as $id) {
            $ids[$id] = true;
        }
    }
    if ($old['tupd'] !== '') {
        $from = date('Y-m-d H:i:s', strtotime($old['tupd']) - FLOW_INKORG_CATCHUP_MARGIN);
        foreach (flow_inbox_threads($pdo)->idsUpdatedSince($from, $cap) as $id) {
            $ids[$id] = true;
        }
    }
    if (count($ids) > FLOW_INKORG_CATCHUP_MAX_CHANGED) {
        return null;
    }
    foreach ([['mn', 'mupd', flow_inbox_messages($pdo)], ['tn', 'tupd', flow_inbox_threads($pdo)]] as [$nKey, $uKey, $repo]) {
        $added = (int) $new[$nKey] - (int) $old[$nKey];
        if ($added <= 0) {
            continue;
        }
        // Strikt över gamla MAX, utan «-1»: flera rader kan dela MAX-sekunden, och en tillagd NULL-/bakdaterad rad får inte förklaras av dem (Opus runda 2). Säkra sidan: ny rad i samma sekund som gamla MAX ger helbygge.
        if ($added > $repo->countUpdatedAfter((string) $old[$uKey])) {
            return null; // fler tillagda rader än fönstret kan visa: bakdaterade eller NULL updated_at
        }
    }
    $out = array_map('strval', array_keys($ids));
    usort($out, 'strcmp');

    return $out;
}

/**
 * Nästa del tråd-id (stigande) för helbygget: alla trådar med mejl (som den gamla ombyggnaden). Läser inga rader, bara id.
 * Trådrader utan mejl får ingen listrad här; historikrader utan mejl rörs aldrig av tickens helbygge.
 *
 * @return list<string>
 */
function flow_inkorg_catchup_all_page(PDO $pdo, string $after, int $n): array
{
    return flow_inbox_messages($pdo)->threadIdsPage($after, $n);
}

/**
 * Tickens väg till en färsk lista. Ersätter ett helbygge med samma (idempotenta) trådrättning som sidskrivningar
 * redan gör, i begränsade portioner. Ingen listMessages, inga radering av listrader, stämpeln sätts först när allt är klart.
 *
 *  - stämpeln == fingerprint: inget att göra.
 *  - tolkbar stämpel: bara trådar ändrade sedan stämpeln (updated_at >= gamla MAX). Radering, för många trådar eller
 *    en ändring som inte går att attribuera → helbygge.
 *  - tom/otolkbar stämpel och en lista med rader: resumerbart helbygge under sentinelstämpeln (sidor och räknare ser
 *    den befintliga listan). Tom lista: dagens synkrona helbygge (en gång per kund).
 *
 * Stämpeln sätts till fingerprinten vid START, inte till en ny: skrivningar under körningen tas av nästa varv i stället
 * för att döljas. Allt går via flow_tenant_param() och är tenantnycklat (markör, lås). Hoppar över vid öppen transaktion
 * och när låset är taget.
 *
 * @return array{mode: string, n: int, partial: bool, fel?: int}
 */
function flow_inkorg_sql_list_catchup(FlowPdoInkorgStore $store, float $deadline): array
{
    $t0 = microtime(true);
    $q0 = (int) ($GLOBALS['_FLOW_DB_QCOUNT'] ?? 0);
    $out = ['mode' => 'none', 'n' => 0, 'partial' => false];
    $pdo = $store->pdo();
    if (!empty($GLOBALS['_FLOW_REMINDER_CLOSE_LIGHT']) || flow_pdo_tx_busy($pdo)) {
        return ['mode' => 'skip', 'n' => 0, 'partial' => false];
    }
    if ($store->listStamp() === $store->listFingerprint()) {
        return $out;
    }
    if (!flow_db_get_lock($pdo, flow_inkorg_list_lock())) {
        return ['mode' => 'locked', 'n' => 0, 'partial' => false];
    }
    $info = ['n' => 0, 'diff' => ''];
    try {
        $fp = $store->listFingerprint();
        $stamp = $store->listStamp();
        $new = flow_inkorg_list_stamp_parse($fp);
        if ($stamp === $fp) {
            return $out;
        }
        if ($new === null) {
            return ['mode' => 'skip', 'n' => 0, 'partial' => false];
        }
        $sentinel = str_starts_with($stamp, FLOW_INKORG_CATCHUP_SENTINEL);
        $old = $sentinel ? null : flow_inkorg_list_stamp_parse($stamp);
        $marker = flow_inkorg_catchup_marker_get($pdo);
        if ($marker !== null && (string) ($marker['base'] ?? '') !== $stamp) {
            $marker = null; // någon annan satte om stämpeln: markören gäller inte längre
        }
        $info['diff'] = $sentinel ? 'helbygge' : flow_inkorg_catchup_diff($stamp, $old, $new);
        $info['trigger'] = flow_inkorg_catchup_trigger($sentinel, $old, $new);
        $changed = null;
        $full = $sentinel || $old === null;
        if (!$full) {
            $sameData = $old['mn'] === $new['mn'] && $old['mrecv'] === $new['mrecv'] && $old['mupd'] === $new['mupd'] && $old['tn'] === $new['tn'] && $old['tupd'] === $new['tupd'];
            if ($sameData || $new['mn'] < $old['mn'] || $new['tn'] < $old['tn'] || ($old['mupd'] === '' && $new['mn'] > 0) || ($old['tupd'] === '' && $new['tn'] > 0)) {
                $full = true; // bara rev skiljer, raderat eller inte attribuerbart: ändringen går inte att peka ut
            } else {
                $changed = flow_inkorg_catchup_changed($pdo, $old, $new);
                $full = $changed === null || $changed === [];
            }
        }
        if ($full && !$sentinel) {
            $listRows = $store->countList();
            if ($listRows < 0) {
                return ['mode' => 'skip', 'n' => 0, 'partial' => false]; // DB-fel: aldrig ett synkront helbygge på en gissning
            }
            if ($listRows === 0) {
                // Första bygget för en kund: dagens synkrona helbygge, en gång.
                $GLOBALS['_FLOW_INKORG_LIST_REBUILD'] = (int) ($GLOBALS['_FLOW_INKORG_LIST_REBUILD'] ?? 0) + 1;
                flow_inkorg_compute_mark('sql_list_sync');
                flow_inkorg_sql_list_rebuild($store, $fp);
                $store->noteListRebuild();
                flow_inkorg_catchup_marker_put($pdo, null);
                $info['diff'] = $info['diff'] . ',tomlista';
                flow_inkorg_catchup_log('full', $info, $t0, $q0);

                return ['mode' => 'full', 'n' => 0, 'partial' => false];
            }
            $sent = FLOW_INKORG_CATCHUP_SENTINEL . $fp;
            $store->setListStamp($sent);
            $marker = ['mode' => 'full', 'base' => $sent, 'target' => $fp, 'cursor' => '', 'n' => 0, 't' => time()];
            flow_inkorg_catchup_marker_put($pdo, $marker);
            $stamp = $sent;
        }
        if ($full) {
            if ($marker === null || ($marker['mode'] ?? '') !== 'full') {
                $marker = ['mode' => 'full', 'base' => $stamp, 'target' => $fp, 'cursor' => '', 'n' => 0, 't' => time()];
            }
            $target = (string) ($marker['target'] ?? $fp);
            $cursor = (string) ($marker['cursor'] ?? '');
            $batch = flow_inkorg_catchup_batch();
            $ids = flow_inkorg_catchup_all_page($pdo, $cursor, $batch);
            $more = count($ids) >= $batch; // en full sida: det kan finnas fler
        } else {
            $marker = $marker !== null && ($marker['mode'] ?? '') === 'inc' ? $marker : ['mode' => 'inc', 'base' => $stamp, 'target' => $fp, 'cursor' => '', 'n' => 0, 't' => time()];
            $target = (string) ($marker['target'] ?? $fp);
            $cursor = (string) $marker['cursor'];
            $ids = array_values(array_filter((array) $changed, static fn (string $id): bool => strcmp($id, $cursor) > 0));
            $batch = flow_inkorg_catchup_batch();
            $more = count($ids) > $batch;
            $ids = array_slice($ids, 0, $batch);
        }
        $done = 0;
        $failed = 0;
        foreach ($ids as $tid) {
            if (microtime(true) >= $deadline) {
                $more = true;
                break;
            }
            try {
                flow_inkorg_sql_refresh_thread($store, $tid, false);
            } catch (Throwable) {
                $failed++; // ett trasigt tråd-id får inte hålla fast hela bygget; id loggas aldrig
            }
            $cursor = $tid;
            $done++;
        }
        $info['n'] = $done;
        $info['fel'] = $failed;
        $marker['cursor'] = $cursor;
        $marker['n'] = (int) ($marker['n'] ?? 0) + $done;
        if ($done < count($ids)) {
            $more = true;
        }
        if ($more) {
            $marker['t'] = time(); // TTL räknas från senaste framsteg, inte från start
            flow_inkorg_catchup_marker_put($pdo, $marker);
            flow_inkorg_catchup_log('avbruten', $info, $t0, $q0);

            return ['mode' => $full ? 'full' : 'inc', 'n' => $done, 'partial' => true, 'fel' => $failed];
        }
        // Klart: stämpeln först nu, och till fingerprinten vid start (skrivningar under körningen tas av nästa varv).
        $store->setListStamp($target);
        flow_inkorg_catchup_marker_put($pdo, null);
        if ($full) {
            $GLOBALS['_FLOW_INKORG_LIST_REBUILD'] = (int) ($GLOBALS['_FLOW_INKORG_LIST_REBUILD'] ?? 0) + 1;
            $store->noteListRebuild();
        }
        $info['n'] = (int) $marker['n'];
        flow_inkorg_catchup_log($full ? 'full' : 'inkrementell', $info, $t0, $q0);

        return ['mode' => $full ? 'full' : 'inc', 'n' => $done, 'partial' => false, 'fel' => $failed];
    } finally {
        flow_db_release_lock($pdo, flow_inkorg_list_lock());
    }
}

/** @return list<array<string, mixed>> */
function flow_inkorg_sql_light(): array
{
    $box = flow_inkorg_box();
    $fp = flow_inkorg_messages_fp() . '|' . flow_inkorg_threads_fp();
    $mem = $fp . '|' . $box;
    if (isset($GLOBALS['_FLOW_INKORG_LIGHT']) && is_array($GLOBALS['_FLOW_INKORG_LIGHT']) && ($GLOBALS['_FLOW_INKORG_LIGHT_FP'] ?? '') === $mem) {
        return $GLOBALS['_FLOW_INKORG_LIGHT'];
    }
    $store = flow_inkorg_pdo_store();
    if (!$store instanceof FlowPdoInkorgStore) {
        flow_inkorg_trace_event('sql_light.store_null_empty');

        return [];
    }
    flow_inkorg_sql_list_sync($store, $fp);
    if (($GLOBALS['_FLOW_INKORG_LIST_SYNC'] ?? '') === 'locked' && $store->listStamp() === '') {
        $rows = $store->listForCompany($box);
        if ($rows === []) {
            $rows = flow_inkorg_sql_list_project($store, $box);
        }
        $GLOBALS['_FLOW_INKORG_LIGHT'] = $rows;
        $GLOBALS['_FLOW_INKORG_LIGHT_FP'] = $mem;

        return $rows;
    }
    $rows = $store->listForCompany($box);
    $sources = $store->countCacheGet(flow_tenant_settings_key('__sources'), 86400 * 30);
    $GLOBALS['_FLOW_INKORG_LIGHT'] = $rows;
    $GLOBALS['_FLOW_INKORG_LIGHT_FP'] = $mem;
    $GLOBALS['_FLOW_INKORG_LIGHT_SOURCES'] = is_array($sources['sources'] ?? null) ? $sources['sources'] : [];

    return $rows;
}

function flow_inkorg_sql_open(FlowPdoInkorgStore $store, string $id): ?array
{
    $t0 = microtime(true);
    try {
        return flow_inkorg_sql_open_row($store, $id);
    } finally {
        if (function_exists('flow_timing_span')) {
            flow_timing_span('sql_open', microtime(true) - $t0);
        }
    }
}

function flow_inkorg_sql_open_row(FlowPdoInkorgStore $store, string $id): ?array
{
    return $store->openThread($id);
}

/** @param array<string, mixed> $open @return list<array<string, mixed>> */
function flow_inkorg_sql_related(array $open): array
{
    $store = flow_inkorg_pdo_store();
    $email = '';
    if (function_exists('flow_inkorg_party')) {
        $email = (string) (flow_inkorg_party($open)['email'] ?? '');
    }
    if (!$store instanceof FlowPdoInkorgStore || $email === '') {
        return [$open];
    }
    // #766: panelen i inkorg.php kapas till 24 rader både för 'thread' och 'all', så kapet gäller båda.
    $part = function_exists('flow_inkorg_ix_part') ? flow_inkorg_ix_part() : '';
    $cap = $part === 'thread' || $part === 'all' ? 24 : 0;
    $rows = $store->listForCustomer($email, $cap);
    $seen = false;
    foreach ($rows as $row) {
        if ((string) ($row['id'] ?? '') === (string) ($open['id'] ?? '')) {
            $seen = true;
            break;
        }
    }
    if (!$seen) {
        $rows[] = $open;
    }

    return $rows;
}
