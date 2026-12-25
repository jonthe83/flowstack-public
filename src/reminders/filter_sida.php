<?php

declare(strict_types=1);

/**
 * Vyer, taggfilter, omfång, filtrering, sidor, sortering och rensningens tidsstämpel.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_reminder_view(): string
{
    $view = strtolower(trim((string) ($_GET['v'] ?? '')));
    if ($view === 'flagged') {
        return 'waiting';
    }
    $allowed = ['today', 'scheduled', 'all', 'waiting', 'done'];
    return in_array($view, $allowed, true) ? $view : 'today';
}

function flow_reminder_is_waiting(array $row, ?string $now = null): bool
{
    if (!empty($row['completed_at'])) {
        return false;
    }
    $due = $row['due_at'] ?? null;
    if (!$due) {
        return false;
    }
    return (string) $due > ($now ?? flow_now());
}

function flow_reminder_in_today(array $row, ?string $today = null, ?string $now = null): bool
{
    if (!empty($row['completed_at'])) {
        return false;
    }
    $due = $row['due_at'] ?? null;
    if (!$due) {
        return false;
    }
    $today = $today ?? (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $dueStr = (string) $due;
    if (substr($dueStr, 0, 10) > $today) {
        return false;
    }
    return $dueStr <= ($now ?? flow_now());
}

/** Öppen påminnelse vars datum (dag) har passerat: hamnar i gruppen «Försenat». */
function flow_reminder_is_late(array $row, ?string $today = null): bool
{
    if (!empty($row['completed_at'])) {
        return false;
    }
    $due = trim((string) ($row['due_at'] ?? ''));
    if ($due === '') {
        return false;
    }
    if ($today === null) {
        $cachedToday = $GLOBALS['_FLOW_TODAY_YMD'] ?? null;
        if (!is_string($cachedToday) || $cachedToday === '') {
            $cachedToday = (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
            $GLOBALS['_FLOW_TODAY_YMD'] = $cachedToday;
        }
        $today = $cachedToday;
    }
    return substr($due, 0, 10) < $today;
}

/** Bara raderna som taggfiltret släpper igenom (för flikarnas siffror). */
function flow_filter_reminders_by_tag(array $rows, string|array|null $tag): array
{
    $mode = flow_reminder_tag_mode($tag);
    if ($mode['mode'] === 'all') {
        return $rows;
    }
    $out = [];
    foreach ($rows as $row) {
        $tags = flow_parse_tags($row['tags'] ?? []);
        if ($mode['mode'] === 'none') {
            if ($tags === []) {
                $out[] = $row;
            }
            continue;
        }
        foreach ($tags as $name) {
            if (strcasecmp($name, (string) $mode['tag']) === 0) {
                $out[] = $row;
                break;
            }
        }
    }
    return $out;
}

function flow_reminder_tag_is_all(string $raw): bool
{
    return strcasecmp(trim($raw), 'all') === 0;
}

function flow_reminder_tag_is_none(string $raw): bool
{
    return strcasecmp(trim($raw), 'none') === 0;
}

function flow_reminder_tag_filter(): array
{
    if (!array_key_exists('tag', $_GET)) {
        return ['mode' => 'none', 'tag' => null];
    }
    $raw = trim((string) $_GET['tag']);
    if (flow_reminder_tag_is_all($raw)) {
        return ['mode' => 'all', 'tag' => null];
    }
    if ($raw === '' || flow_reminder_tag_is_none($raw)) {
        return ['mode' => 'none', 'tag' => null];
    }
    $tag = flow_normalize_tag($raw);
    if ($tag !== null && flow_reminder_tag_hidden($tag)) {
        return ['mode' => 'all', 'tag' => null];
    }
    if ($tag !== null) {
        return ['mode' => 'tag', 'tag' => $tag];
    }
    return ['mode' => 'all', 'tag' => null];
}

function flow_reminder_tag_query(?array $filter = null): string
{
    $filter ??= flow_reminder_tag_filter();
    return match ($filter['mode'] ?? 'none') {
        'all' => 'all',
        'tag' => (string) ($filter['tag'] ?? 'none'),
        default => 'none',
    };
}

function flow_reminder_tag_mode(string|array|null $tag): array
{
    if (is_array($tag)) {
        $mode = (string) ($tag['mode'] ?? 'all');
        $want = isset($tag['tag']) && is_string($tag['tag']) ? flow_normalize_tag($tag['tag']) : null;
        if ($mode === 'tag' && $want === null) {
            return ['mode' => 'all', 'tag' => null];
        }
        if ($mode === 'none') {
            return ['mode' => 'none', 'tag' => null];
        }
        if ($mode === 'all') {
            return ['mode' => 'all', 'tag' => null];
        }
        return ['mode' => 'tag', 'tag' => $want];
    }
    if (!is_string($tag) || trim($tag) === '') {
        return ['mode' => 'all', 'tag' => null];
    }
    if (flow_reminder_tag_is_none($tag)) {
        return ['mode' => 'none', 'tag' => null];
    }
    if (flow_reminder_tag_is_all($tag)) {
        return ['mode' => 'all', 'tag' => null];
    }
    $want = flow_normalize_tag($tag);
    return $want !== null
        ? ['mode' => 'tag', 'tag' => $want]
        : ['mode' => 'all', 'tag' => null];
}

function flow_reminder_list_scope(string $view, string|array|null $tag, string $query): array
{
    if (trim($query) !== '') {
        return [
            'view' => 'all',
            'tag' => ['mode' => 'all', 'tag' => null],
        ];
    }
    return [
        'view' => $view,
        'tag' => $tag,
    ];
}

/**
 * Träffar sökunderlaget (hela texten, vikt med flow_norm_fold) den vikta söktexten? Ett sök kör samma rader genom
 * flow_filter_reminders 3-4 gånger i en request (lista, räknare, personräknare, fallback). Underlaget innehåller hela
 * anteckningen, så det är över 200 tecken och viks annars om varje gång (#1413). Samma text och samma sök ger samma
 * svar, så minnet går på texten själv och sparar bara ja/nej. Det gäller en request, en söktext, och töms över 8 MB.
 */
function flow_reminder_hay_hit(string $hay, string $foldedQuery): bool
{
    if (strlen($hay) <= 200) {
        return str_contains(flow_norm_fold($hay), $foldedQuery);
    }
    $mem = &$GLOBALS['_FLOW_REM_FOLD'];
    if (!is_array($mem) || $mem['q'] !== $foldedQuery || $mem['bytes'] > 8000000) {
        $mem = ['q' => $foldedQuery, 'bytes' => 0, 'hit' => []];
    }
    if (!isset($mem['hit'][$hay])) {
        if (function_exists('flow_timing_count')) {
            flow_timing_count('rem_fold');
        }
        $mem['hit'][$hay] = str_contains(flow_norm_fold($hay), $foldedQuery);
        $mem['bytes'] += strlen($hay);
    }

    return $mem['hit'][$hay];
}

function flow_filter_reminders(array $rows, string $view, string|array|null $tag, string $query): array
{
    $today = (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
    $tagMode = flow_reminder_tag_mode($tag);
    // å/ä/ö viks i både sökningen och texten (flow_norm_fold), så «hq» hittar «Huvudkontor».
    $query = flow_norm_fold($query);
    // Sök i Alla träffar även klarmarkerade (de hamnar efter de öppna).
    // Alla utan sök gör samma sak, så Klara aldrig kan vara fler än Alla.
    $searchAll = $query !== '' && !in_array($view, ['today', 'scheduled', 'waiting', 'flagged', 'done'], true);
    $tailDone = $view === 'all' || $searchAll;
    $out = [];
    $doneHits = [];
    foreach ($rows as $row) {
        if (flow_reminder_is_trashed($row)) {
            continue;
        }
        $done = !empty($row['completed_at']);
        $due = $row['due_at'] ?? null;
        $ok = match ($view) {
            'today' => flow_reminder_in_today($row, $today),
            'scheduled' => !$done && $due,
            'waiting', 'flagged' => flow_reminder_is_waiting($row),
            'done' => $done,
            default => true,
        };
        if (!$ok) {
            continue;
        }
        $tags = flow_parse_tags($row['tags'] ?? []);
        if ($tagMode['mode'] === 'none') {
            if ($tags !== []) {
                continue;
            }
        } elseif ($tagMode['mode'] === 'tag' && $tagMode['tag'] !== null) {
            $hit = false;
            foreach ($tags as $name) {
                if (strcasecmp($name, $tagMode['tag']) === 0) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                continue;
            }
        }
        if ($query !== '') {
            if (!isset($soleWarmed) && function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_reminder_preload_contacts')) {
                $soleWarmed = true;
                flow_reminder_preload_contacts($rows);
            }
            $shown = flow_reminder_shown_customer($row);
            $sole = function_exists('flow_contacts_sole') && flow_contacts_sole();
            $hay = implode(' ', $sole ? [
                $row['title'] ?? '',
                $shown['name'],
                $shown['display'],
                $shown['street'],
                $shown['city'],
                $shown['postal'],
                $shown['email'],
                $shown['phone'],
                flow_reminder_notes_text($row),
                implode(' ', $tags),
            ] : [
                $row['title'] ?? '',
                $row['customer_name'] ?? '',
                $shown['name'],
                $row['address'] ?? '',
                $shown['display'],
                $shown['street'],
                $shown['city'],
                $shown['postal'],
                $row['email'] ?? '',
                $shown['email'],
                $row['phone'] ?? '',
                $shown['phone'],
                flow_reminder_notes_text($row),
                implode(' ', $tags),
            ]);
            if (!flow_reminder_hay_hit($hay, $query)) {
                continue;
            }
        }
        if ($tailDone && $done) {
            $doneHits[] = $row;
            continue;
        }
        $out[] = $row;
    }
    if ($view === 'done') {
        $out = flow_sort_completed_reminders($out);
    }
    if ($view === 'today') {
        // «Försenat» överst, sedan dagens. Ordningen inom grupperna behålls.
        $late = [];
        $rest = [];
        foreach ($out as $row) {
            if (flow_reminder_is_late($row, $today)) {
                $late[] = $row;
            } else {
                $rest[] = $row;
            }
        }
        $out = array_merge($late, $rest);
    }
    if ($doneHits !== []) {
        $out = array_merge($out, flow_sort_completed_reminders($doneHits));
    }
    return $out;
}

/** Listvyer utan sök visas sidvis (50). Sök visar träffarna. */
function flow_reminder_view_paged(string $view, string $search): bool
{
    unset($view);
    return trim($search) === '';
}

/**
 * Hur många rader den här träffen får rita.
 * Vanlig sida och n= stannar på en sida. Sync får läsa fönstret klienten redan har,
 * men flow_reminder_sync_payload ritar bara kort som saknar samma stämpel.
 */
function flow_reminder_draw_limit(int $requested, string $intent = ''): int
{
    if ($intent === 'more') {
        return FLOW_REMINDER_DONE_PAGE;
    }
    if ($intent === 'sync' || $intent === 'pulse') {
        $n = $requested > 0 ? $requested : FLOW_REMINDER_DONE_PAGE;

        return min(FLOW_REMINDER_SYNC_WINDOW, max(1, $n));
    }

    return FLOW_REMINDER_DONE_PAGE;
}

/**
 * En sida av listan. $limit över sidstorleken klipps. Ett öppet kort utanför
 * sidan läggs sist, så n= inte ritar hela listan fram till kortet.
 *
 * @param list<array<string, mixed>> $rows
 * @return array{rows:list<array<string, mixed>>,total:int,offset:int,next:?int}
 */
function flow_reminder_page(array $rows, string $view, string $search, int $offset = 0, int $limit = 0, int $openId = 0): array
{
    $rows = array_values($rows);
    $total = count($rows);
    if (!flow_reminder_view_paged($view, $search)) {
        return ['rows' => $rows, 'total' => $total, 'offset' => 0, 'next' => null];
    }
    $offset = max(0, min($offset, $total));
    $limit = $limit <= 0 ? FLOW_REMINDER_DONE_PAGE : min($limit, FLOW_REMINDER_DONE_PAGE);
    $slice = array_slice($rows, $offset, $limit);
    if ($openId > 0 && $offset === 0) {
        $seen = false;
        foreach ($slice as $row) {
            if ((int) ($row['id'] ?? 0) === $openId) {
                $seen = true;
                break;
            }
        }
        if (!$seen) {
            foreach ($rows as $row) {
                if ((int) ($row['id'] ?? 0) === $openId) {
                    $row['_flow_open_extra'] = true;
                    $slice[] = $row;
                    break;
                }
            }
        }
    }
    $end = $offset + count($slice);
    if ($openId > 0 && $slice !== [] && !empty($slice[count($slice) - 1]['_flow_open_extra'])) {
        $end = $offset + $limit;
    }

    return [
        'rows' => $slice,
        'total' => $total,
        'offset' => $offset,
        'next' => $end < $total ? $end : null,
    ];
}

function flow_sort_completed_reminders(array $rows): array
{
    usort($rows, static function (array $a, array $b): int {
        $cmp = strcmp((string) ($b['completed_at'] ?? ''), (string) ($a['completed_at'] ?? ''));
        return $cmp !== 0 ? $cmp : ((int) $b['id'] <=> (int) $a['id']);
    });
    return $rows;
}

function flow_prune_stamp_path(): string
{
    return flow_data_dir() . '/reminders-prune.json';
}

function flow_prune_due(int $interval = FLOW_REMINDER_PRUNE_INTERVAL): bool
{
    if (!function_exists('flow_biz_doc_load')) {
        require_once dirname(__DIR__) . '/biz_doc_store.php';
    }
    if (function_exists('flow_biz_doc_use_sql') && flow_biz_doc_use_sql('reminders_prune')) {
        $doc = flow_biz_doc_load('reminders_prune');
        $at = (int) ($doc['at'] ?? 0);
        return $at <= 0 || (time() - $at) >= $interval;
    }
    $path = flow_prune_stamp_path();
    if (!is_file($path)) {
        return true;
    }
    $raw = @file_get_contents($path);
    $at = (int) (is_string($raw) ? (json_decode($raw, true)['at'] ?? 0) : 0);
    return (time() - $at) >= $interval;
}
