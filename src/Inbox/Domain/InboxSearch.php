<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Sökoperatorer: från:, till:, ämne:, har:, före:, efter:, etikett:, är:.
 * Steg 3 i visionsplanen.
 */

/** @return array{text: string, from: list<string>, to: list<string>, subject: list<string>, has: list<string>, before: string, after: string, tag: list<string>, is: list<string>} */
function flow_inbox_search_parse(string $q): array
{
    $ops = ['från' => 'from', 'till' => 'to', 'ämne' => 'subject', 'har' => 'has', 'före' => 'before', 'efter' => 'after', 'etikett' => 'tag', 'är' => 'is'];
    $result = ['text' => '', 'from' => [], 'to' => [], 'subject' => [], 'has' => [], 'before' => '', 'after' => '', 'tag' => [], 'is' => []];
    $rest = [];
    $i = 0;
    $q = trim($q);
    $len = mb_strlen($q);

    while ($i < $len) {
        $found = false;
        foreach ($ops as $sv => $key) {
            $prefix = $sv . ':';
            $pLen = mb_strlen($prefix);
            if (mb_strtolower(mb_substr($q, $i, $pLen)) === $prefix) {
                $vi = $i + $pLen;
                $value = flow_inbox_search_extract_value($q, $vi, $len);
                $value = trim($value);
                if ($value !== '') {
                    if (in_array($key, ['before', 'after'], true)) {
                        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                            $result[$key] = $value;
                        }
                    } else {
                        $result[$key][] = mb_strtolower($value);
                    }
                }
                $i = $vi;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $next = mb_strpos($q, ' ', $i);
            if ($next === false) {
                $rest[] = mb_substr($q, $i);
                break;
            }
            $rest[] = mb_substr($q, $i, $next - $i);
            $i = $next + 1;
        }
    }

    $result['text'] = trim(implode(' ', array_filter($rest, static fn(string $s): bool => $s !== '')));

    return $result;
}

/** Extracts value after operator colon. Handles quoted values. Advances $pos past the value. */
function flow_inbox_search_extract_value(string $q, int &$pos, int $len): string
{
    while ($pos < $len && mb_substr($q, $pos, 1) === ' ') {
        $pos++;
    }
    if ($pos >= $len) {
        return '';
    }
    $ch = mb_substr($q, $pos, 1);
    if ($ch === '"' || $ch === "'") {
        $close = mb_strpos($q, $ch, $pos + 1);
        if ($close !== false) {
            $val = mb_substr($q, $pos + 1, $close - $pos - 1);
            $pos = $close + 1;
            if ($pos < $len && mb_substr($q, $pos, 1) === ' ') {
                $pos++;
            }
            return $val;
        }
    }
    $next = mb_strpos($q, ' ', $pos);
    if ($next === false) {
        $val = mb_substr($q, $pos);
        $pos = $len;
        return $val;
    }
    $val = mb_substr($q, $pos, $next - $pos);
    $pos = $next + 1;
    return $val;
}

function flow_inbox_search_has_operators(string $q): bool
{
    return preg_match('/(?:^|\s)(?:från|till|ämne|har|före|efter|etikett|är):/ui', $q) === 1;
}

function flow_inbox_search_matches(array $t, array $parsed, string $me): bool
{
    if ($parsed['text'] !== '' && function_exists('flow_inkorg_thread_search')) {
        if (!flow_inkorg_thread_search($t, $parsed['text'])) {
            return false;
        }
    }

    if ($parsed['from'] !== []) {
        $hay = flow_inbox_search_all_from($t);
        if (!flow_inbox_search_any_in($parsed['from'], $hay)) {
            return false;
        }
    }

    if ($parsed['to'] !== []) {
        $hay = flow_inbox_search_all_to($t);
        if (!flow_inbox_search_any_in($parsed['to'], $hay)) {
            return false;
        }
    }

    if ($parsed['subject'] !== []) {
        $hay = flow_inbox_search_all_subjects($t);
        $hit = false;
        foreach ($parsed['subject'] as $needle) {
            if (str_contains($hay, $needle)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }

    if (in_array('bilaga', $parsed['has'], true)) {
        if (!flow_inbox_search_has_attachment($t)) {
            return false;
        }
    }

    if ($parsed['before'] !== '') {
        $at = flow_inbox_search_thread_date($t);
        if ($at === '' || $at >= $parsed['before']) {
            return false;
        }
    }

    if ($parsed['after'] !== '') {
        $at = flow_inbox_search_thread_date($t);
        if ($at === '' || $at < $parsed['after']) {
            return false;
        }
    }

    if ($parsed['tag'] !== []) {
        $tags = array_map(static fn($v): string => mb_strtolower((string) $v), (array) ($t['tags'] ?? []));
        $hit = false;
        foreach ($parsed['tag'] as $want) {
            if (in_array($want, $tags, true)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return false;
        }
    }

    if (in_array('oläst', $parsed['is'], true)) {
        if (function_exists('flow_inkorg_is_unread')) {
            if (!flow_inkorg_is_unread($t, $me)) {
                return false;
            }
        }
    }

    return true;
}

function flow_inbox_search_all_from(array $t): string
{
    $bits = [];
    foreach (['first', 'last'] as $key) {
        $m = is_array($t[$key] ?? null) ? $t[$key] : [];
        $bits[] = (string) ($m['from'] ?? '');
        $bits[] = (string) ($m['from_name'] ?? '');
    }
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $bits[] = (string) ($m['from'] ?? '');
        $bits[] = (string) ($m['from_name'] ?? '');
    }
    return mb_strtolower(implode("\n", $bits));
}

function flow_inbox_search_all_to(array $t): string
{
    $bits = [];
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $bits[] = (string) ($m['to'] ?? '');
        foreach ((array) ($m['cc'] ?? []) as $cc) {
            $bits[] = (string) $cc;
        }
    }
    return mb_strtolower(implode("\n", $bits));
}

function flow_inbox_search_all_subjects(array $t): string
{
    $bits = [];
    foreach (['first', 'last'] as $key) {
        $m = is_array($t[$key] ?? null) ? $t[$key] : [];
        $bits[] = (string) ($m['subject'] ?? '');
    }
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $bits[] = (string) ($m['subject'] ?? '');
    }
    return mb_strtolower(implode("\n", $bits));
}

function flow_inbox_search_has_attachment(array $t): bool
{
    foreach ((array) ($t['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        if (is_array($m['attachments'] ?? null) && $m['attachments'] !== []) {
            return true;
        }
    }
    return false;
}

function flow_inbox_search_thread_date(array $t): string
{
    $at = (string) ($t['updated_at'] ?? '');
    if ($at === '') {
        $last = is_array($t['last'] ?? null) ? $t['last'] : [];
        $at = (string) ($last['received_at'] ?? '');
    }
    return mb_substr($at, 0, 10);
}

/** @param list<string> $needles */
function flow_inbox_search_any_in(array $needles, string $hay): bool
{
    foreach ($needles as $needle) {
        if (str_contains($hay, $needle)) {
            return true;
        }
    }
    return false;
}
