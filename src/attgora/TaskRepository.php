<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/db/attgora_tabeller.php';

/**
 * All SQL för attgora_tasks (Att göra, egna uppgifter). Varje fråga har tenant_id = ? från flow_tenant_param() och användaren
 * från anroparen (inloggningen), aldrig från indata. Rader raderas aldrig: avbockade får done_at och slutar läsas efter 30 dygn.
 * Uppgift = {id, title, due, done_at} och, när de finns, created_at, from_booking, assignee {id,name,at}, rep, prev, star (true), my_day (Y-m-d).
 */
final class FlowAttgoraTaskRepository
{
    private const DONE_DAYS = 30;
    private const ROWS_MAX = 1000;

    public function __construct(private PDO $pdo)
    {
    }

    private function mysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Skapar tabellen när appen får (flow_schema_ddl_allowed). Deployens schemakörning gör det annars. */
    public function ensure(): self
    {
        $done = flow_pdo_cache('attgora_tasks_ensure');
        if (!isset($done[$this->pdo]) && flow_schema_ddl_allowed()) {
            flow_ensure_attgora_tasks($this->pdo, $this->mysql() ? 'mysql' : 'sqlite');
            $done[$this->pdo] = true;
        }

        return $this;
    }

    /** Öppna uppgifter och de som bockats av de senaste 30 dygnen (för Ångra och kalenderförslagen), öppna först. @return list<array<string,mixed>> */
    public function listFor(string $user): array
    {
        $st = $this->pdo->prepare(
            'SELECT id, title, due, starred, my_day, assignee_id, assignee_name, assigned_at, from_booking, rep, prev, done_at, created_at'
            . ' FROM attgora_tasks WHERE tenant_id = ? AND user_id = ? AND (done_at IS NULL OR done_at >= ?)'
            . ' ORDER BY CASE WHEN done_at IS NULL THEN 0 ELSE 1 END, done_at DESC, due, id ' . flow_sql_limit_clause(self::ROWS_MAX)
        );
        $st->execute([flow_tenant_param(), $user, date('Y-m-d H:i:s', time() - self::DONE_DAYS * 86400)]);

        return array_map(self::item(...), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Har användaren någon rad alls? Då är den gamla listan redan flyttad. */
    public function hasAny(string $user): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM attgora_tasks WHERE tenant_id = ? AND user_id = ? ' . flow_sql_limit_clause(1));
        $st->execute([flow_tenant_param(), $user]);

        return $st->fetchColumn() !== false;
    }

    /** Lägger till uppgifter, allt eller inget. Finns id:t redan rörs raden inte (två samtidiga flyttar ger inga dubbletter). @param list<array<string,mixed>> $items */
    public function insert(string $user, array $items): void
    {
        flow_pdo_transaction($this->pdo, function (PDO $tx) use ($user, $items): void {
            $st = $tx->prepare(
                'INSERT INTO attgora_tasks (tenant_id, user_id, id, title, due, starred, my_day, assignee_id, assignee_name, assigned_at, from_booking, rep, prev, done_at, updated_at, created_at)'
                . ' VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ($this->mysql() ? ' ON DUPLICATE KEY UPDATE id = id' : ' ON CONFLICT DO NOTHING')
            );
            foreach ($items as $i) {
                $st->execute([$user, $i['id'], ...self::values($i), $i['created_at'] ?? null]);
            }
        });
    }

    /** Skriver en uppgift. Bara användarens egen rad träffas. @param array<string,mixed> $item */
    public function update(string $user, array $item): void
    {
        $this->pdo->prepare(
            'UPDATE attgora_tasks SET title = ?, due = ?, starred = ?, my_day = ?, assignee_id = ?, assignee_name = ?, assigned_at = ?, from_booking = ?, rep = ?, prev = ?, done_at = ?, updated_at = ?'
            . ' WHERE tenant_id = ? AND user_id = ? AND id = ?'
        )->execute([...self::values($item), flow_tenant_param(), $user, $item['id']]);
    }

    /** Flyttar öppna uppgifter med datum före $today till $today. Klockslaget behålls. Ger antalet. */
    public function moveLateTo(string $user, string $today): int
    {
        $st = $this->pdo->prepare($this->mysql()
            ? 'UPDATE attgora_tasks SET due = CONCAT(?, SUBSTR(due, 11)), prev = NULL, updated_at = ? WHERE tenant_id = ? AND user_id = ? AND done_at IS NULL AND due < ?'
            : 'UPDATE attgora_tasks SET due = ? || SUBSTR(due, 11), prev = NULL, updated_at = ? WHERE tenant_id = ? AND user_id = ? AND done_at IS NULL AND due < ?');
        $st->execute([$today, date('Y-m-d H:i:s'), flow_tenant_param(), $user, $today]);

        return $st->rowCount();
    }

    /** Kolumnvärdena från title till updated_at, i samma ordning i INSERT och UPDATE. @param array<string,mixed> $i @return list<mixed> */
    private static function values(array $i): array
    {
        return [
            $i['title'], $i['due'], empty($i['star']) ? 0 : 1, $i['my_day'] ?? null,
            $i['assignee']['id'] ?? null, $i['assignee']['name'] ?? null, ($i['assignee']['at'] ?? '') ?: null,
            $i['from_booking'] ?? null,
            isset($i['rep']) ? json_encode($i['rep'], JSON_THROW_ON_ERROR) : null,
            isset($i['prev']) ? json_encode($i['prev'], JSON_THROW_ON_ERROR) : null,
            ($i['done_at'] ?? '') ?: null, date('Y-m-d H:i:s'),
        ];
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function item(array $r): array
    {
        $i = ['id' => (string) $r['id'], 'title' => (string) $r['title'], 'due' => (string) $r['due'], 'done_at' => (string) $r['done_at']];
        if ((string) $r['created_at'] !== '') {
            $i['created_at'] = (string) $r['created_at'];
        }
        if ((int) $r['from_booking'] > 0) {
            $i['from_booking'] = (int) $r['from_booking'];
        }
        if ((string) $r['assignee_id'] !== '') {
            $i['assignee'] = ['id' => (string) $r['assignee_id'], 'name' => (string) $r['assignee_name'], 'at' => (string) $r['assigned_at']];
        }
        foreach (['rep', 'prev'] as $k) {
            $v = json_decode((string) $r[$k], true);
            if (is_array($v)) {
                $i[$k] = $v;
            }
        }
        if ((int) $r['starred'] === 1) {
            $i['star'] = true;
        }
        if ((string) $r['my_day'] !== '') {
            $i['my_day'] = (string) $r['my_day'];
        }

        return $i;
    }
}

function flow_attgora_tasks(PDO $pdo): FlowAttgoraTaskRepository
{
    return (new FlowAttgoraTaskRepository($pdo))->ensure();
}
