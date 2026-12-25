<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

require_once dirname(__DIR__, 2) . '/reminders/ReminderRepository.php';

/**
 * Parse @-mentions from an internal note body.
 *
 * @param string $body Note text, e.g. "@Anna kolla offerten"
 * @param array<string, string> $staff person_id => name from flow_inkorg_staff()
 * @return list<array{person_id: string, name: string}> Matched staff members
 */
function flow_inbox_mentions_parse(string $body, array $staff): array
{
    if (strpos($body, '@') === false || $staff === []) {
        return [];
    }
    $found = [];
    $seen = [];
    // Sort by name length descending so "Anna-Lena" matches before "Anna".
    $sorted = $staff;
    uasort($sorted, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    foreach ($sorted as $pid => $name) {
        $pattern = '@' . preg_quote($name, '/');
        if (preg_match('/(?<![\\w])' . $pattern . '(?![\\w-])/iu', $body) === 1 && !isset($seen[$pid])) {
            $found[] = ['person_id' => (string) $pid, 'name' => $name];
            $seen[$pid] = true;
        }
    }
    return $found;
}

/**
 * Process mentions: create a reminder (todo) for each mentioned colleague.
 *
 * @param list<array{person_id: string, name: string}> $mentions From flow_inbox_mentions_parse()
 * @param string $threadId The inbox thread this note belongs to
 * @param string $author Who wrote the note (flow_inkorg_me())
 * @param PDO $pdo Database connection
 * @return int Number of todos created
 */
function flow_inbox_mentions_process(array $mentions, string $threadId, string $author, PDO $pdo): int
{
    if ($mentions === []) {
        return 0;
    }

    $listId = (int) ReminderRepository::query($pdo, 'r757afa825b')->fetchColumn();
    if ($listId <= 0) {
        return 0;
    }

    $now = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
    $created = 0;

    foreach ($mentions as $m) {
        $title = 'Omnämnd i ärende av ' . $author;
        $cols = ['list_id', 'title', 'assignee', 'thread_id', 'created_at', 'updated_at'];
        $vals = [$listId, $title, $m['name'], $threadId, $now, $now];
        try {
            ReminderRepository::insertColumns($pdo, $cols)->execute($vals);
            $created++;
        } catch (Throwable) {
        }
    }

    return $created;
}
