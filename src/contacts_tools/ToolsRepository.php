<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * SQL för kontaktverktygen. contact_email_audit läses och skrivs här.
 * CREATE för den tabellen ligger kvar i src/db.php.
 * Tabellnamn och kolumnlistor kommer från anroparen, samma validering som tidigare.
 * log_lines-texten står kvar i inkorg_contact_create.php. Logggränsen låser den dit.
 * inbox_link_contacts_undo körs av ContactMaintRepository.
 * Inget utskick.
 */
final class ContactsToolsRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function prepare(string $sql): PDOStatement|false
    {
        return $this->pdo->prepare($sql);
    }

    /** Fas 4: parametrar flow_tenant_args($table, [id]). */
    public function prepareRowJson(string $table): PDOStatement|false
    {
        $tenantSql = 'SELECT row_json FROM ' . $table . ' WHERE ' . flow_tenant_and($table) . 'id = ?';
        return $this->pdo->prepare($tenantSql);
    }

    public function insertEmailAudit(
        string $at,
        string $threadId,
        int $reminderId,
        ?string $oldThread,
        ?string $oldReminder,
        ?string $inbox,
        ?string $kontakt,
        string $email
    ): int {
        $this->pdo->prepare(
            'INSERT INTO contact_email_audit (tenant_id, created_at, thread_id, reminder_id, old_thread, old_reminder, old_inbox, old_kontakt, email) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $at,
            $threadId,
            $reminderId,
            $oldThread,
            $oldReminder,
            $inbox,
            $kontakt,
            $email,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function listEmailAudit(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT created_at, thread_id, reminder_id, old_thread, old_reminder, old_inbox, old_kontakt, email FROM contact_email_audit WHERE tenant_id = ? ORDER BY id'
        );
        $stmt->execute([flow_tenant_param()]);
        $rows = $stmt->fetchAll();

        return is_array($rows) ? $rows : [];
    }
}

function flow_contacts_tools_repo(PDO $pdo): ContactsToolsRepository
{
    return ContactsToolsRepository::on($pdo);
}
