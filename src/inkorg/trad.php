<?php

declare(strict_types=1);

/**
 * Trådar: sök via referenser, tilldelning, läsning och metadata.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** In-Reply-To/References mot ett känt Message-ID. Tom sträng när inget träffar. */
function flow_inkorg_thread_by_refs(array $msg, array $messages): string
{
    $refs = array_filter(array_merge([(string) ($msg['in_reply_to'] ?? '')], (array) ($msg['references'] ?? [])));
    if (!$refs) {
        return '';
    }
    foreach ($messages as $m) {
        if (flow_inkorg_message_id_in_refs((string) ($m['message_id'] ?? ''), $refs)) {
            return (string) ($m['thread_id'] ?? $m['id']);
        }
    }
    return '';
}

/**
 * Träffar ett lagrat Message-ID någon av referenserna? Kund 2+ har gamla SES-rader sparade som `<id>.t<kund>`; de matchar
 * det råa id:t. Suffixet räknas bara för aktuell kund, så en annan kunds rader matchar aldrig. Kund 1 hade aldrig suffix.
 *
 * @param list<string> $refs
 */
function flow_inkorg_message_id_in_refs(string $stored, array $refs): bool
{
    if (in_array($stored, $refs, true)) {
        return true;
    }
    // SES-id jämförs oberoende av värd/region (rått id, id med SES-värd i valfri region). Graph-id och andra värdar berörs inte.
    $sesHost = '/^([a-z0-9-]+\.)*amazonses\.com$/i';
    $sesId = '/^[0-9A-Za-z][0-9A-Za-z-]{15,}$/';
    $cheap = false;
    foreach ($refs as $r) {
        if (str_ends_with(strtolower($r), '.amazonses.com')) {
            $cheap = true;
            break;
        }
    }
    if ($cheap) {
        $id = '';
        if (!str_contains($stored, '@')) {
            $id = $stored;
        } elseif (preg_match($sesHost, (string) substr(strrchr($stored, '@'), 1)) === 1) {
            $id = substr($stored, 0, (int) strrpos($stored, '@'));
        }
        if (preg_match($sesId, $id) === 1) {
            foreach ($refs as $r) {
                $at = strrpos($r, '@');
                if ($at !== false && substr($r, 0, $at) === $id && preg_match($sesHost, substr($r, $at + 1)) === 1) {
                    return true;
                }
            }
        }
    }
    $t = function_exists('flow_tenant_id') ? flow_tenant_id() : 1;
    $suffix = '.t' . $t;
    return $t > 1 && str_ends_with($stored, $suffix) && in_array(substr($stored, 0, -strlen($suffix)), $refs, true);
}

/**
 * Formulärkuvert följer kunden: öppen tråd, annars nytt id. Övriga mejl följer thread_key eller ämne+avsändare.
 *
 * @param array<string, mixed> $msg
 * @param list<array<string, mixed>> $messages
 */
function flow_inkorg_thread_assign(array $msg, array $messages, string $forceThread): string
{
    if ((string) ($msg['envelope_from'] ?? '') !== '') {
        $reply = flow_inkorg_thread_by_refs($msg, $messages);
        if ($reply !== '') {
            return $reply;
        }
        if ($forceThread !== '' && flow_inkorg_thread_stored($forceThread)) {
            return $forceThread;
        }
        $open = flow_form_open_thread($msg, $messages);
        if ($open !== '') {
            return $open;
        }
        if ($forceThread !== '' && str_starts_with($forceThread, 'autotest-')) {
            return $forceThread;
        }
        return (string) $msg['id'];
    }
    return $forceThread !== '' ? $forceThread : flow_inkorg_thread_for($msg, $messages);
}

/** Tråd: In-Reply-To/References mot kända Message-ID, annars samma rubrik + avsändare inom 30 dagar. */
function flow_inkorg_thread_for(array $msg, array $messages): string
{
    $refs = array_filter(array_merge([(string) ($msg['in_reply_to'] ?? '')], (array) ($msg['references'] ?? [])));
    if ($refs) {
        foreach ($messages as $m) {
            if (flow_inkorg_message_id_in_refs((string) ($m['message_id'] ?? ''), $refs)) {
                return (string) ($m['thread_id'] ?? $m['id']);
            }
        }
    }
    $subj = flow_inkorg_norm_subject((string) ($msg['subject'] ?? ''));
    if ($subj !== '') {
        $cut = date('c', time() - 30 * 86400);
        foreach (array_reverse($messages) as $m) {
            if (($m['from'] ?? '') === ($msg['from'] ?? '') && flow_inkorg_norm_subject((string) ($m['subject'] ?? '')) === $subj && (string) ($m['received_at'] ?? '') >= $cut) {
                return (string) ($m['thread_id'] ?? $m['id']);
            }
        }
    }
    return (string) $msg['id'];
}

/** Avsändaradresser för dubblettkontroll: From + Reply-To (kontaktformulär har kunden i Reply-To). */
function flow_inkorg_sender_keys(array $m): array
{
    $keys = [mb_strtolower((string) ($m['from'] ?? ''))];
    $rt = flow_inkorg_header((array) ($m['headers'] ?? []), 'Reply-To');
    if ($rt !== null && $rt !== '') {
        $keys[] = mb_strtolower((string) (flow_inkorg_addr($rt)[0] ?? ''));
    }
    return array_values(array_unique(array_filter($keys, fn($x) => filter_var($x, FILTER_VALIDATE_EMAIL))));
}

/**
 * Samma mejl i en annan källa (helpscout-* eller graph-*): någon avsändaradress gemensam,
 * samma rubrik. Exakt = inom 20 minuter. Hoppar över ärenden i papperskorgen.
 * Returnerar ['thread_id' => '', 'exact' => bool].
 */
/**
 * Valfria $opts: company (hoppa över rader som tydligt hör till ett annat bolag) och skip_deleted (hoppa över raderade
 * trådar, för alla källprefix, inne i sökningen så en senare kandidat kan väljas).
 */
function flow_inkorg_twin_find(array $senders, string $subject, string $received, string $sourcePrefix, int $window = 1200, array $opts = []): array
{
    $subj = flow_inkorg_norm_subject($subject);
    $senders = array_values(array_filter(array_map(fn($x) => mb_strtolower(trim((string) $x)), $senders)));
    if ($subj === '' || !$senders) {
        return ['thread_id' => '', 'exact' => false];
    }
    $ts = strtotime($received) ?: time();
    $meta = flow_inkorg_threads_meta();
    $hit = '';
    foreach (array_reverse(flow_inkorg_messages()) as $m) {
        if (!str_starts_with((string) ($m['source'] ?? ''), $sourcePrefix)) {
            continue;
        }
        $tid = (string) ($m['thread_id'] ?? $m['id']);
        if (($sourcePrefix === 'graph-' || !empty($opts['skip_deleted'])) && (string) ($meta[$tid]['deleted_at'] ?? '') !== '') {
            continue;
        }
        if (!empty($opts['company']) && !flow_inkorg_row_in_company($m, $meta, (string) $opts['company'])) {
            continue;
        }
        if (!array_intersect($senders, flow_inkorg_sender_keys($m)) || flow_inkorg_norm_subject((string) ($m['subject'] ?? '')) !== $subj) {
            continue;
        }
        $mt = strtotime((string) ($m['received_at'] ?? '')) ?: 0;
        if (abs($mt - $ts) > max($window, 1200)) {
            continue;
        }
        if (abs($mt - $ts) <= 1200) {
            return ['thread_id' => $tid, 'exact' => true];
        }
        $hit = $hit !== '' ? $hit : $tid;
    }
    return ['thread_id' => $hit, 'exact' => false];
}

/**
 * Hör raden till bolaget? Bolaget ur raden, annars tråden, annars källan (graph-<bolag>).
 * Okänt bolag på raden räknas som en träff (äldre Help Scout-rader saknar fältet).
 *
 * @param array<string, mixed> $m
 * @param array<string, mixed> $meta trådmeta per tråd-id
 */
function flow_inkorg_row_in_company(array $m, array $meta, string $company): bool
{
    if ($company === '') {
        return true;
    }
    $have = (string) ($m['company'] ?? '');
    if ($have === '') {
        $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
        $have = is_array($meta[$tid] ?? null) ? (string) ($meta[$tid]['company'] ?? '') : '';
    }
    if ($have === '') {
        $src = (string) ($m['source'] ?? '');
        if (str_starts_with($src, 'graph-')) {
            $have = substr($src, 6);
        }
    }

    return $have === '' || $have === $company;
}

/**
 * Rad med samma Internet-Message-ID (utan <>, skiftlägesokänsligt). Källprefix: lista, tom lista = alla källor.
 * Hoppar över anteckningar och raderade trådar. Används av Graph-intaget och Filial-synken mot varandra.
 */
function flow_inkorg_find_by_internet_message_id(string $mid, array $sourcePrefixes = [], string $company = ''): ?array
{
    $mid = mb_strtolower(trim($mid, "<> \t"));
    if ($mid === '') {
        return null;
    }
    $meta = flow_inkorg_threads_meta();
    foreach (array_reverse(flow_inkorg_messages()) as $m) {
        if (!is_array($m) || !empty($m['internal_note'])) {
            continue;
        }
        $have = trim((string) ($m['internet_message_id'] ?? ''), "<> \t");
        if ($have === '') {
            $have = trim((string) ($m['message_id'] ?? ''), "<> \t");
        }
        if ($have === '' || mb_strtolower($have) !== $mid) {
            continue;
        }
        if ($sourcePrefixes !== []) {
            $src = (string) ($m['source'] ?? '');
            $ok = false;
            foreach ($sourcePrefixes as $p) {
                if (str_starts_with($src, (string) $p)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                continue;
            }
        }
        $tid = (string) ($m['thread_id'] ?? $m['id'] ?? '');
        if ($tid !== '' && (string) ($meta[$tid]['deleted_at'] ?? '') !== '') {
            continue;
        }
        if (!flow_inkorg_row_in_company($m, $meta, $company)) {
            continue;
        }

        return $m;
    }

    return null;
}

/**
 * Befintlig tråd för samma mejl från en annan väg (Graph och Help Scout under parallelldrift).
 * Först Internet-Message-ID, sedan reserven avsändare + normaliserat ämne + tid inom 20 minuter.
 *
 * @param list<string> $senders
 * @param list<string> $sourcePrefixes
 * @return array{thread_id:string,id:string,by:string} thread_id tomt när inget hittades
 */
function flow_inkorg_find_thread_for_mail(string $mid, array $senders, string $subject, string $received, array $sourcePrefixes, string $company = ''): array
{
    $row = flow_inkorg_find_by_internet_message_id($mid, $sourcePrefixes, $company);
    if (is_array($row)) {
        return ['thread_id' => (string) ($row['thread_id'] ?? $row['id'] ?? ''), 'id' => (string) ($row['id'] ?? ''), 'by' => 'mid'];
    }
    foreach ($sourcePrefixes as $prefix) {
        $hit = flow_inkorg_twin_find($senders, $subject, $received, (string) $prefix, 1200, ['company' => $company, 'skip_deleted' => true]);
        if ($hit['thread_id'] !== '' && $hit['exact']) {
            return ['thread_id' => $hit['thread_id'], 'id' => '', 'by' => 'twin'];
        }
    }

    return ['thread_id' => '', 'id' => '', 'by' => ''];
}

function flow_inkorg_threads_meta(): array
{
    $fp = flow_inkorg_threads_fp();
    if (isset($GLOBALS['_FLOW_INKORG_META']) && is_array($GLOBALS['_FLOW_INKORG_META']) && ($GLOBALS['_FLOW_INKORG_META_FP'] ?? '') === $fp) {
        return $GLOBALS['_FLOW_INKORG_META'];
    }
    $store = flow_inkorg_sql_store_live();
    if (!$store instanceof FlowPdoInkorgStore) {
        if (flow_inkorg_sql_absent_ok()) {
            $rows = flow_inkorg_json_threads();
            $GLOBALS['_FLOW_INKORG_META'] = $rows;
            $GLOBALS['_FLOW_INKORG_META_FP'] = $fp;

            return $rows;
        }
        flow_inkorg_sql_fail();
    }
    $rows = $store->threadsMap();
    $GLOBALS['_FLOW_INKORG_META'] = $rows;
    $GLOBALS['_FLOW_INKORG_META_FP'] = $fp;

    return $rows;
}

function flow_inkorg_thread_meta(string $tid): array
{
    $fp = flow_inkorg_threads_fp();
    if (isset($GLOBALS['_FLOW_INKORG_META']) && is_array($GLOBALS['_FLOW_INKORG_META']) && ($GLOBALS['_FLOW_INKORG_META_FP'] ?? '') === $fp) {
        return (array) ($GLOBALS['_FLOW_INKORG_META'][$tid] ?? ['status' => 'open', 'tags' => []]);
    }
    $store = flow_inkorg_sql_store_live();
    if (!$store instanceof FlowPdoInkorgStore) {
        if (flow_inkorg_sql_absent_ok()) {
            $all = flow_inkorg_json_threads();

            return (array) ($all[$tid] ?? ['status' => 'open', 'tags' => []]);
        }
        flow_inkorg_sql_fail();
    }
    $one = $store->threadsByIds([$tid]);
    $row = (array) ($one[$tid] ?? ['status' => 'open', 'tags' => []]);
    // Tom markör är ingen offert. Listprojektionen skriver nyckeln även då.
    if (array_key_exists('quote_sent', $row) && flow_inkorg_quote_sent_public(is_array($row['quote_sent']) ? $row['quote_sent'] : []) === []) {
        unset($row['quote_sent']);
    }

    return $row;
}

/** Sant när ärendet redan har skrivits. Ett Graph-thread_key som bara är ett samtals-id räknas inte. */
function flow_inkorg_thread_stored(string $tid): bool
{
    if ($tid === '') {
        return false;
    }
    $row = flow_inkorg_thread_meta($tid);

    return trim((string) ($row['created_at'] ?? '')) !== '';
}

/** Stängt ärende kan inte vara parkerat. Datumet tas bort i samma skrivning. */
function flow_inkorg_thread_drop_park_if_closed(array $t): array
{
    if ((string) ($t['status'] ?? '') !== 'closed') {
        return $t;
    }
    unset($t['park_until'], $t['waiting_until']);

    return $t;
}
