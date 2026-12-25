<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SQL för inkorgens kontaktlänk. Ångertabellen inbox_link_contacts_undo
 * skrivs och läses här, liksom ångerdata för länkkrokarna (inbox_undo_data, inbox_undo_contact; CREATE TABLE i db.php).
 * Frågor mot andra tabeller byggs med samma identifierare som tidigare
 * och körs här. Inget utskick.
 */
final class InboxLinkRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function query(string $sql): PDOStatement|false
    {
        return $this->pdo->query($sql);
    }

    public function prepare(string $sql): PDOStatement|false
    {
        return $this->pdo->prepare($sql);
    }

    public function exec(string $sql): int|false
    {
        return $this->pdo->exec($sql);
    }

    public function prepareUndoInsert(): PDOStatement|false
    {
        return $this->prepare(
            'INSERT INTO inbox_link_contacts_undo (tenant_id, undo_id, created_at, thread_id, tbl, old_contact_id, new_contact_id, action, old_value) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?)'
        );
    }

    /** Parametrar: undo_id, tenant. */
    public function prepareUndoSelect(): PDOStatement|false
    {
        return $this->prepare(
            'SELECT undo_id, thread_id, tbl, old_contact_id, new_contact_id, action, old_value, undone_at'
            . ' FROM inbox_link_contacts_undo WHERE undo_id = ? AND tenant_id = ? ORDER BY id'
        );
    }

    /**
     * Ångerpost för en länkkrok (inbox_undo_data) med kontaktkoppling (inbox_undo_contact). $overwrite=false lägger bara in en ny post
     * (import av gamla filer skriver aldrig över). Sant när posten skrevs.
     *
     * @param list<string> $contactIds
     */
    public function undoDataSave(int $tenant, string $kind, string $undoId, string $payload, int $createdAt, array $contactIds, bool $overwrite = true): bool
    {
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            $ignore = $mysql ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
            $cols = 'inbox_undo_data (tenant_id, kind, undo_id, payload, created_at) VALUES (?, ?, ?, ?, ?)';
            if ($overwrite) {
                $sql = 'INSERT INTO ' . $cols . ($mysql
                    ? ' ON DUPLICATE KEY UPDATE payload = VALUES(payload), created_at = VALUES(created_at)'
                    : ' ON CONFLICT(tenant_id, kind, undo_id) DO UPDATE SET payload = excluded.payload, created_at = excluded.created_at');
            } else {
                $sql = $ignore . ' ' . $cols;
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$tenant, $kind, $undoId, $payload, $createdAt]);
            $wrote = $overwrite || $stmt->rowCount() === 1;
            if ($wrote) {
                $this->pdo->prepare('DELETE FROM inbox_undo_contact WHERE tenant_id = ? AND kind = ? AND undo_id = ?')->execute([$tenant, $kind, $undoId]);
                $link = $this->pdo->prepare($ignore . ' inbox_undo_contact (tenant_id, kind, undo_id, contact_id) VALUES (?, ?, ?, ?)');
                foreach ($contactIds as $cid) {
                    $link->execute([$tenant, $kind, $undoId, substr($cid, 0, 191)]);
                }
            }
            if ($own) {
                $this->pdo->commit();
            }

            return $wrote;
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Payload för en ångerpost, bara för den kunden. */
    public function undoDataLoad(int $tenant, string $kind, string $undoId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM inbox_undo_data WHERE tenant_id = ? AND kind = ? AND undo_id = ?');
        $stmt->execute([$tenant, $kind, $undoId]);
        $v = $stmt->fetchColumn();

        return is_string($v) ? $v : null;
    }

    /** Tar bort en ångerpost som just skrevs men vars ändring misslyckades (aldrig kunddata). */
    public function undoDataDelete(int $tenant, string $kind, string $undoId): void
    {
        $this->pdo->prepare('DELETE FROM inbox_undo_contact WHERE tenant_id = ? AND kind = ? AND undo_id = ?')->execute([$tenant, $kind, $undoId]);
        $this->pdo->prepare('DELETE FROM inbox_undo_data WHERE tenant_id = ? AND kind = ? AND undo_id = ?')->execute([$tenant, $kind, $undoId]);
    }

    /** Gallring: ångerposter av en sort som är äldre än $before (epoch), högst 500 per anrop, bara kundens egna. */
    public function undoDataPrune(int $tenant, string $kind, int $before): int
    {
        $stmt = $this->pdo->prepare('SELECT undo_id FROM inbox_undo_data WHERE tenant_id = ? AND kind = ? AND created_at < ? ORDER BY created_at LIMIT 500');
        $stmt->execute([$tenant, $kind, $before]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($ids as $id) {
            $this->undoDataDelete($tenant, $kind, (string) $id);
        }

        return count($ids);
    }

    /** Ångerposter som rör en kontakt (för kontaktkopplingen). */
    public function undoDataForContact(int $tenant, string $contactId): array
    {
        $stmt = $this->pdo->prepare('SELECT kind, undo_id FROM inbox_undo_contact WHERE tenant_id = ? AND contact_id = ? ORDER BY kind, undo_id');
        $stmt->execute([$tenant, $contactId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Parametrar: undone_at, undo_id, tenant. */
    public function prepareUndoMark(): PDOStatement|false
    {
        return $this->prepare('UPDATE inbox_link_contacts_undo SET undone_at = ? WHERE undo_id = ? AND undone_at IS NULL AND tenant_id = ?');
    }
}

function flow_inbox_link_repo(PDO $pdo): InboxLinkRepository
{
    return InboxLinkRepository::on($pdo);
}
