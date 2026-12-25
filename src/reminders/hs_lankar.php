<?php

declare(strict_types=1);

/**
 * Help Scout-länkar i anteckning: uppslag, rensning och sammanslagning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Explicit Help Scout-id från bot/hook (hs_id, helpscout_id, conversation_id).
 *
 * @return array<string, mixed>
 */
function flow_reminder_hs_payload_fields(array $input): array
{
    $sources = [$input];
    if (is_array($input['data'] ?? null)) {
        $sources[] = $input['data'];
    }
    $out = [];
    foreach (['hs_id', 'helpscout_id', 'conversation_id'] as $key) {
        foreach ($sources as $source) {
            if (!array_key_exists($key, $source) || is_array($source[$key]) || array_key_exists($key, $out)) {
                continue;
            }
            $out[$key] = $source[$key];
        }
    }
    return $out;
}

function flow_reminder_hs_id_ok(string $digits): ?string
{
    if (preg_match('/^\d{1,12}$/', $digits) !== 1) {
        return null;
    }
    $digits = ltrim($digits, '0');
    if ($digits === '' || strlen($digits) > 12) {
        return null;
    }
    return $digits;
}

/** @return list<string> */
function flow_reminder_hs_ids_from_text(string $text): array
{
    $text = trim($text);
    if ($text === '') {
        return [];
    }
    $found = [];
    $add = static function (string $digits) use (&$found): void {
        $id = flow_reminder_hs_id_ok($digits);
        if ($id !== null && !in_array($id, $found, true)) {
            $found[] = $id;
        }
    };

    // HS#24563, HS #24563, HS# 24563
    if (preg_match_all('/\bHS\s*#\s*(\d{1,12})\b/iu', $text, $matches)) {
        foreach ($matches[1] as $digits) {
            $add((string) $digits);
        }
    }
    // Help Scout #24563, HelpScout #24563, help-scout conversation #24563
    if (preg_match_all('/\bhelp[\s-]*scout\b(?:\s*(?:conversation|konversation))?(?:\s*(?:nr|nummer|id))?\s*#\s*(\d{1,12})\b/iu', $text, $matches)) {
        foreach ($matches[1] as $digits) {
            $add((string) $digits);
        }
    }
    // https://secure.helpscout.net/conversation/24563/...
    if (preg_match_all('~helpscout\.net/(?:[\w./-]*?)conversation/(\d{1,12})\b~iu', $text, $matches)) {
        foreach ($matches[1] as $digits) {
            $add((string) $digits);
        }
    }
    // #24563 only when HS / Help Scout sits within 40 characters.
    if (preg_match_all('/(?:\bHS\b|\bhelp[\s-]*scout\b).{0,40}#\s*(\d{1,12})\b|#\s*(\d{1,12})\b.{0,40}(?:\bHS\b|\bhelp[\s-]*scout\b)/ius', $text, $matches)) {
        foreach ($matches[1] as $digits) {
            if ($digits !== '') {
                $add((string) $digits);
            }
        }
        foreach ($matches[2] as $digits) {
            if ($digits !== '') {
                $add((string) $digits);
            }
        }
    }

    return $found;
}

function flow_reminder_hs_id_from_value(mixed $raw): ?string
{
    if (is_int($raw)) {
        return $raw > 0 ? flow_reminder_hs_id_ok((string) $raw) : null;
    }
    if (is_float($raw)) {
        if ($raw <= 0 || floor($raw) !== $raw) {
            return null;
        }
        return flow_reminder_hs_id_ok((string) (int) $raw);
    }
    $text = trim((string) $raw);
    if ($text === '') {
        return null;
    }
    if (preg_match('/^\d{1,12}$/', $text) === 1) {
        return flow_reminder_hs_id_ok($text);
    }
    $fromText = flow_reminder_hs_ids_from_text($text);
    if ($fromText !== []) {
        return $fromText[0];
    }
    if (preg_match('~/conversation/(\d{1,12})\b~', $text, $match) === 1) {
        return flow_reminder_hs_id_ok($match[1]);
    }
    return null;
}

/** @return list<string> */
function flow_reminder_hs_explicit_ids(array $input): array
{
    $ids = [];
    foreach (flow_reminder_hs_payload_fields($input) as $value) {
        $id = flow_reminder_hs_id_from_value($value);
        if ($id !== null && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

/** @return list<string> */
function flow_reminder_hs_ids_for_create(?string $note, array $details): array
{
    $ids = flow_reminder_hs_explicit_ids($details);
    $texts = [];
    if ($note !== null && trim($note) !== '') {
        $texts[] = $note;
    }
    foreach (['note', 'notes', 'comment', 'kommentar', 'anteckning'] as $key) {
        if (!array_key_exists($key, $details) || is_array($details[$key])) {
            continue;
        }
        $text = trim((string) $details[$key]);
        if ($text !== '') {
            $texts[] = $text;
        }
    }
    foreach ($texts as $text) {
        foreach (flow_reminder_hs_ids_from_text($text) as $id) {
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
    }
    return $ids;
}

function flow_reminder_note_line_key(string $line): string
{
    $line = trim($line);
    if ($line === '') {
        return '';
    }
    $line = preg_replace('/\s+/u', ' ', $line) ?? $line;
    return function_exists('mb_strtolower') ? mb_strtolower($line, 'UTF-8') : strtolower($line);
}

function flow_reminder_note_with_hs(?string $note, array $ids): ?string
{
    $note = trim((string) $note);
    $present = [];
    foreach (flow_reminder_hs_ids_from_text($note) as $id) {
        $present['hs:' . $id] = true;
    }
    $missing = [];
    foreach ($ids as $id) {
        if (!isset($present['hs:' . $id])) {
            $missing[] = 'HS#' . $id;
        }
    }
    if ($missing === []) {
        return $note === '' ? null : $note;
    }
    $suffix = implode("\n", $missing);
    return $note === '' ? $suffix : $note . "\n" . $suffix;
}

/** Host som är helpscout.net eller en underdomän, med eller utan schema. */
function flow_reminder_hs_url_regex(): string
{
    return '(?<![\w@./])(?:(?:https?:)?//)?(?:[a-z0-9-]+\.)*helpscout\.net(?=[:/\?#]|[^\w.]|$)[^\s<>"\']*';
}

function flow_reminder_note_has_hs_url(string $text): bool
{
    if ($text === '') {
        return false;
    }
    return preg_match('~' . flow_reminder_hs_url_regex() . '~iu', $text) === 1;
}

/**
 * Tar bort Help Scout-adresser och en ledande HS:-etikett (även « | HS: »).
 * HS# lämnas kvar. Samma text en gång till ändras inte.
 */
function flow_reminder_strip_hs_links(string $text): string
{
    if ($text === '') {
        return '';
    }
    $clean = preg_replace_callback(
        '~' . flow_reminder_hs_url_regex() . '~iu',
        static function (array $match): string {
            $url = (string) ($match[0] ?? '');
            if (preg_match('/^(.*?)([.,;:!?)\\]]+)$/u', $url, $parts) === 1) {
                $core = (string) ($parts[1] ?? '');
                if ($core !== '' && preg_match('/helpscout\.net/iu', $core) === 1) {
                    return (string) ($parts[2] ?? '');
                }
            }
            return '';
        },
        $text
    );
    if (!is_string($clean)) {
        $clean = $text;
    }
    $clean = preg_replace('~\s*(?:\|\s*HS\s*:\s*)+~iu', ' ', $clean) ?? $clean;
    $clean = preg_replace('~(^|\R)\s*(?:HS\s*:\s*)+~iu', '$1', $clean) ?? $clean;
    $clean = preg_replace('~\s+\bHS\s*:\s*$~imu', '', $clean) ?? $clean;
    $clean = preg_replace('~\(\s*\)~u', '', $clean) ?? $clean;
    $clean = preg_replace('~<\s*>~u', '', $clean) ?? $clean;
    $clean = preg_replace('/[ \t]+([.,;:!?])/u', '$1', $clean) ?? $clean;
    $clean = preg_replace("/[ \t]{2,}/u", ' ', $clean) ?? $clean;
    $clean = preg_replace("/[ \t]+\n/u", "\n", $clean) ?? $clean;
    $lines = preg_split('/\R/u', $clean) ?: [];
    $kept = [];
    foreach ($lines as $line) {
        $line = trim((string) $line);
        $line = trim($line, " \t|");
        if ($line !== '') {
            $kept[] = $line;
        }
    }
    return trim(implode("\n", $kept));
}

/**
 * Läser HS-numret ur originalet, tar bort Help Scout-adressen och skriver
 * HS# om numret inte längre syns i texten.
 *
 * @param list<string> $extraIds
 */
function flow_reminder_note_for_save(?string $note, array $extraIds = []): ?string
{
    $raw = trim((string) $note);
    $ids = $raw === '' ? [] : flow_reminder_hs_ids_from_text($raw);
    foreach ($extraIds as $extra) {
        $id = flow_reminder_hs_id_ok((string) $extra);
        if ($id !== null && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    $stripped = flow_reminder_strip_hs_links($raw);
    if (function_exists('flow_text_drop_duplicate_via_lines')) {
        $stripped = flow_text_drop_duplicate_via_lines($stripped);
    }
    return flow_reminder_note_with_hs($stripped === '' ? null : $stripped, $ids);
}

function flow_reminder_clip_preview(string $text): string
{
    $text = trim($text);
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, 80, 'UTF-8');
    }
    return substr($text, 0, 80);
}

function flow_reminder_strip_hs_wants_dry(array $input): bool
{
    if (!array_key_exists('dry', $input)) {
        return true;
    }
    $dry = $input['dry'];
    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

/**
 * Hook reminders.strip_hs_links. dry=1 är standard och skriver inget.
 * dry=0 skriver om bara anteckningar som innehåller en Help Scout-adress.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_strip_hs_links_run(FlowStore $store, array $input = []): array
{
    $dry = flow_reminder_strip_hs_wants_dry($input);
    $ids = [];
    $preview = [];
    $updated = 0;
    foreach ($store->listReminders(true) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $before = flow_reminder_notes_text($row);
        if (!flow_reminder_note_has_hs_url($before)) {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $after = flow_reminder_note_for_save($before);
        $ids[] = $id;
        $preview[] = [
            'id' => $id,
            'before' => flow_reminder_clip_preview($before),
            'after' => flow_reminder_clip_preview((string) $after),
        ];
        if ($dry) {
            continue;
        }
        if (($after ?? '') === trim($before)) {
            continue;
        }
        flow_update_reminder($store, $id, ['note' => $before]);
        $updated++;
    }
    sort($ids);
    usort($preview, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));
    return [
        'ok' => true,
        'action' => 'reminders.strip_hs_links',
        'dry' => $dry ? 1 : 0,
        'ids' => $ids,
        'preview' => $preview,
        'updated' => $updated,
    ];
}

/**
 * reminders.lookup_hsi. Bara läsning. thread_id eller hs-id.
 * Svaret har id, tråd, Help Scout-id och träff. Ingen kundtext.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_lookup_hsi(FlowStore $store, array $input): array
{
    $thread = trim((string) ($input['thread_id'] ?? $input['thread'] ?? ''));
    $hsRaw = trim((string) ($input['hs_id'] ?? $input['hs'] ?? ''));
    if ($hsRaw === '' && preg_match('/^\d{1,12}$/', $thread) === 1) {
        $hsRaw = $thread;
        $thread = '';
    }
    $hs = '';
    if ($hsRaw !== '') {
        $digits = preg_replace('/\D+/', '', $hsRaw) ?? '';
        $hs = flow_reminder_hs_id_ok($digits) ?? '';
        if ($hs === '' && $thread === '') {
            return ['ok' => false, 'error' => 'hs-id ogiltigt', 'reminders' => []];
        }
    }
    if ($thread === '' && $hs === '') {
        return ['ok' => false, 'error' => 'thread_id eller hs-id krävs', 'reminders' => []];
    }
    $rows = [];
    foreach (flow_reminders_every($store) as $row) {
        if (!is_array($row) || (int) ($row['id'] ?? 0) < 1) {
            continue;
        }
        $note = (string) ($row['note'] ?? '');
        $title = (string) ($row['title'] ?? '');
        $blob = $note . "\n" . $title;
        $matched = [];
        $rowThread = trim((string) ($row['thread_id'] ?? ''));
        if ($thread !== '' && $rowThread === $thread) {
            $matched[] = 'thread_id';
        }
        if ($thread !== '' && function_exists('flow_lead_reminder_has_thread') && flow_lead_reminder_has_thread($blob, $thread)) {
            $matched[] = 'note';
        }
        $ids = flow_reminder_hs_ids_from_text($blob);
        if ($hs !== '' && in_array($hs, $ids, true)) {
            $matched[] = 'hs';
        }
        if ($matched === []) {
            continue;
        }
        $rows[] = [
            'id' => (int) $row['id'],
            'thread_id' => $rowThread,
            'hs_ids' => $ids,
            'company' => (string) ($row['company'] ?? ''),
            'closed' => trim((string) ($row['completed_at'] ?? '')) !== '',
            'matched' => array_values(array_unique($matched)),
        ];
    }
    usort($rows, static fn (array $a, array $b): int => ((int) $a['id']) <=> ((int) $b['id']));
    return [
        'ok' => true,
        'action' => 'reminders.lookup_hsi',
        'dry' => 1,
        'read_only' => true,
        'count' => count($rows),
        'reminders' => $rows,
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminders_lookup_hsi_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_reminders_lookup_hsi($store, $input);
    $result['status'] = !empty($result['ok']) ? 200 : 400;
    return $result;
}

function flow_reminders_strip_hs_links_dispatch(FlowStore $store, array $input): array
{
    if (!function_exists('flow_inkorg_hook_authorized') || !flow_inkorg_hook_authorized()) {
        return ['ok' => false, 'error' => 'Fel token.', 'status' => 401];
    }
    $result = flow_reminders_strip_hs_links_run($store, $input);
    $result['status'] = 200;
    return $result;
}

function flow_reminder_merge_hs_note(?string $existing, ?string $incoming): ?string
{
    $existing = trim((string) $existing);
    $incoming = trim((string) $incoming);
    if ($incoming === '') {
        return $existing === '' ? null : $existing;
    }
    if ($existing === '') {
        return $incoming;
    }
    $have = [];
    foreach (preg_split('/\R/u', $existing) ?: [] as $line) {
        $key = flow_reminder_note_line_key((string) $line);
        if ($key !== '') {
            $have[$key] = true;
        }
    }
    $add = [];
    foreach (preg_split('/\R/u', $incoming) ?: [] as $line) {
        $line = trim((string) $line);
        $key = flow_reminder_note_line_key($line);
        if ($key === '' || isset($have[$key])) {
            continue;
        }
        $have[$key] = true;
        $add[] = $line;
    }
    if ($add === []) {
        return $existing;
    }
    return $existing . "\n" . implode("\n", $add);
}

function flow_reminder_find_open_by_hs(FlowStore $store, array $ids): ?array
{
    if ($ids === []) {
        return null;
    }
    $open = [];
    foreach ($store->listReminders(false) as $row) {
        if (!empty($row['completed_at'])) {
            continue;
        }
        $rowIds = flow_reminder_hs_ids_from_text(flow_reminder_notes_text($row));
        if ($rowIds === []) {
            continue;
        }
        $keyed = [];
        foreach ($rowIds as $rowId) {
            $keyed['hs:' . $rowId] = true;
        }
        $open[] = ['row' => $row, 'ids' => $keyed];
    }
    foreach ($ids as $id) {
        $best = null;
        foreach ($open as $item) {
            if (!isset($item['ids']['hs:' . $id])) {
                continue;
            }
            if ($best === null || (int) $item['row']['id'] < (int) $best['id']) {
                $best = $item['row'];
            }
        }
        if ($best !== null) {
            return $best;
        }
    }
    return null;
}

function flow_reminder_reuse_open_hs(FlowStore $store, array $existing, ?string $incomingNote): array
{
    $current = trim((string) ($existing['note'] ?? ''));
    $merged = flow_reminder_merge_hs_note($current !== '' ? $current : null, $incomingNote);
    $next = trim((string) ($merged ?? ''));
    if ($next === $current) {
        return $existing;
    }
    return flow_update_reminder($store, (int) $existing['id'], ['note' => $merged]);
}

function flow_reminder_create_timing_begin(): void
{
    $GLOBALS['_FLOW_REMINDER_CREATE_MS'] = [];
    $GLOBALS['_FLOW_REMINDER_CREATE_T0'] = microtime(true);
}

function flow_reminder_create_mark(string $step, float $since): float
{
    $now = microtime(true);
    $step = strtolower((string) preg_replace('/[^a-z0-9_]/i', '', $step));
    if ($step === '') {
        return $now;
    }
    if (!isset($GLOBALS['_FLOW_REMINDER_CREATE_MS']) || !is_array($GLOBALS['_FLOW_REMINDER_CREATE_MS'])) {
        $GLOBALS['_FLOW_REMINDER_CREATE_MS'] = [];
    }
    $GLOBALS['_FLOW_REMINDER_CREATE_MS'][$step] = (int) ($GLOBALS['_FLOW_REMINDER_CREATE_MS'][$step] ?? 0) + (int) round(($now - $since) * 1000);

    return $now;
}

/** Långsamma steg i felloggen. Bara steg och millisekunder, inga adresser. */
function flow_reminder_create_timing_finish(): void
{
    $t0 = (float) ($GLOBALS['_FLOW_REMINDER_CREATE_T0'] ?? 0);
    if ($t0 <= 0) {
        return;
    }
    if (!isset($GLOBALS['_FLOW_REMINDER_CREATE_MS']) || !is_array($GLOBALS['_FLOW_REMINDER_CREATE_MS'])) {
        $GLOBALS['_FLOW_REMINDER_CREATE_MS'] = [];
    }
    $total = (int) round((microtime(true) - $t0) * 1000);
    $GLOBALS['_FLOW_REMINDER_CREATE_MS']['total'] = $total;
    $limit = (int) ($GLOBALS['_FLOW_REMINDER_CREATE_SLOW_MS'] ?? 250);
    if ($limit < 0) {
        $limit = 250;
    }
    $slow = $total >= $limit;
    $parts = [];
    foreach ($GLOBALS['_FLOW_REMINDER_CREATE_MS'] as $name => $ms) {
        $name = strtolower((string) preg_replace('/[^a-z0-9_]/i', '', (string) $name));
        if ($name === '') {
            continue;
        }
        $ms = (int) $ms;
        $parts[] = $name . '=' . $ms;
        if ($name !== 'total' && $ms >= $limit) {
            $slow = true;
        }
    }
    if (!$slow || !function_exists('flow_log_app_error') || $parts === []) {
        return;
    }
    flow_log_app_error('reminder.create', 'långsam påminnelse ' . implode(' ', $parts), [
        'level' => 'info',
        'skip_request' => true,
    ]);
}
