<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/db/anteckningar_tabeller.php';

/**
 * All SQL för notes_sections och notes_history (Interna anteckningar för kunder). Varje fråga har tenant_id från flow_tenant_param(),
 * aldrig från indata. Inget raderas: avsnitt arkiveras och historiken växer bara (domänen slår ihop täta sparningar).
 */
final class FlowNotesTeamRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function mysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Skapar tabellerna när appen får (flow_schema_ddl_allowed). Deployens schemakörning gör det annars. */
    public function ensure(): self
    {
        $done = flow_pdo_cache('notes_team_ensure');
        if (!isset($done[$this->pdo]) && flow_schema_ddl_allowed() && !flow_pdo_tx_busy($this->pdo)) {
            flow_ensure_notes_team($this->pdo, $this->mysql() ? 'mysql' : 'sqlite');
            $done[$this->pdo] = true;
        }

        return $this;
    }

    /** Avsnittet $first ligger först, även när raden skapats sist (vid ett namnbyte). @return list<array{id:string,name:string,archived_at:?string}> */
    public function sections(string $first): array
    {
        $st = $this->pdo->prepare('SELECT id, name, archived_at FROM notes_sections WHERE tenant_id = ? ORDER BY CASE WHEN id = ? THEN 0 ELSE 1 END, created_at, id');
        $st->execute([flow_tenant_param(), $first]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveSection(string $id, string $name, ?string $archivedAt, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO notes_sections (tenant_id, id, name, archived_at, created_at, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)'
            . ($this->mysql()
                ? ' ON DUPLICATE KEY UPDATE name = VALUES(name), archived_at = VALUES(archived_at), updated_at = VALUES(updated_at)'
                : ' ON CONFLICT(tenant_id, id) DO UPDATE SET name = excluded.name, archived_at = excluded.archived_at, updated_at = excluded.updated_at')
        )->execute([$id, $name, $archivedAt, $now, $now]);
    }

    /** Sparar en tidigare version. Finns versionen redan rörs den inte. @param array<string,mixed> $note */
    public function addHistory(array $note): void
    {
        $this->pdo->prepare(
            'INSERT INTO notes_history (tenant_id, note_id, version, title, body, event_at, event_end, saved_by, saved_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?)'
            . ($this->mysql() ? ' ON DUPLICATE KEY UPDATE version = version' : ' ON CONFLICT DO NOTHING')
        )->execute([
            (int) $note['id'], (int) ($note['version'] ?? 0), mb_substr((string) $note['title'], 0, 255), (string) $note['body'], $note['event_at'], $note['event_end'],
            (string) $note['text_by']['name'], $note['text_at'],
        ]);
    }

    /** De senaste versionerna, nyast först. @return list<array<string,mixed>> */
    public function history(int $noteId, int $max): array
    {
        $st = $this->pdo->prepare(
            'SELECT version, title, body, event_at, event_end, saved_by, saved_at FROM notes_history WHERE tenant_id = ? AND note_id = ? ORDER BY version DESC' . flow_sql_limit_clause($max)
        );
        $st->execute([flow_tenant_param(), $noteId]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function historyVersion(int $noteId, int $version): ?array
    {
        $st = $this->pdo->prepare('SELECT version, title, body, event_at, event_end, saved_by, saved_at FROM notes_history WHERE tenant_id = ? AND note_id = ? AND version = ?');
        $st->execute([flow_tenant_param(), $noteId, $version]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}

function flow_notes_team_repo(PDO $pdo): FlowNotesTeamRepository
{
    return (new FlowNotesTeamRepository($pdo))->ensure();
}
