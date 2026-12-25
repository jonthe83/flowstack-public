<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/inbox_sent/InboxSentRepository.php';

/**
 * Enda stället som kör läsning och skrivning mot notis_sends,
 * notis_history, notis_switches, offert_mall_text, offert_mall_fil
 * och offert_mall_dolj. SQLite och MySQL.
 * CREATE ligger kvar i flow_ensure_notis_* (src/db.php) och i schema/.
 * Offert- och omsändningsrader i inbox_sent läses via InboxSentRepository.
 * Inget utskick.
 */
final class FlowNotisRepository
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

    /**
     * Senaste raderna per notis plus rader efter brytpunkten.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    public function sendLogRows(array $ids, string $cut): array
    {
        if ($ids === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $recent = $this->pdo->prepare(
            'SELECT notis_id, sent_at, ok, is_test, why FROM notis_sends WHERE tenant_id = ? AND notis_id IN (' . $place . ') AND sent_at >= ?'
        );
        $recent->execute(array_merge([flow_tenant_param()], $ids, [$cut]));
        $latest = $this->pdo->prepare(
            'SELECT s.notis_id, s.sent_at, s.ok, s.is_test, s.why
             FROM notis_sends s
             INNER JOIN (
                SELECT notis_id, ok, is_test, MAX(sent_at) AS sent_at
                FROM notis_sends
                WHERE tenant_id = ? AND notis_id IN (' . $place . ')
                GROUP BY notis_id, ok, is_test
             ) t ON t.notis_id = s.notis_id AND t.ok = s.ok AND t.is_test = s.is_test AND t.sent_at = s.sent_at
             WHERE s.tenant_id = ?'
        );
        $latest->execute(array_merge([flow_tenant_param()], $ids, [flow_tenant_param()]));
        $rows = array_merge($recent->fetchAll(PDO::FETCH_ASSOC) ?: [], $latest->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function historyRows(): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT notis_id, sent_at, ok, is_test, why FROM notis_history WHERE tenant_id = ? ORDER BY sent_at DESC LIMIT 200');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $out = [];
        foreach ($rows ?: [] as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Byter hela cachen i en transaktion. Anroparen har redan skapat tabellen.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function replaceHistory(array $rows): void
    {
        $this->pdo->beginTransaction();
        try {
            flow_tenant_query($this->pdo, 'DELETE FROM notis_history WHERE tenant_id = ?');
            $stmt = $this->pdo->prepare('INSERT INTO notis_history (tenant_id, notis_id, sent_at, ok, is_test, why) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)');
            foreach ($rows as $row) {
                $stmt->execute([$row['id'], $row['stamp'], $row['ok'], $row['test'], $row['why']]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, true> */
    public function sendKeys(): array
    {
        $have = [];
        $stmt = flow_tenant_query($this->pdo, 'SELECT notis_id, sent_at, ok, is_test FROM notis_sends WHERE tenant_id = ?');
        foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $have[(string) ($row['notis_id'] ?? '') . '|' . (string) ($row['sent_at'] ?? '') . '|' . (int) ($row['ok'] ?? 0) . '|' . (int) ($row['is_test'] ?? 0)] = true;
        }

        return $have;
    }

    /** @return array<int, string> */
    public function whySeenLike(string $notisId, string $likePrefix): array
    {
        $q = $this->pdo->prepare('SELECT why FROM notis_history WHERE tenant_id = ? AND notis_id = ? AND why LIKE ?');
        $q->execute([flow_tenant_param(), $notisId, $likePrefix . '%']);

        return array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    public function insertSend(string $id, string $stamp, int $ok, int $test, string $why): void
    {
        $this->pdo->prepare('INSERT INTO notis_sends (tenant_id, notis_id, sent_at, ok, is_test, why) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)')
            ->execute([$id, $stamp, $ok, $test, $why]);
    }

    public function insertHistory(string $id, string $stamp, int $ok, int $test, string $why): void
    {
        $this->pdo->prepare('INSERT INTO notis_history (tenant_id, notis_id, sent_at, ok, is_test, why) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)')
            ->execute([$id, $stamp, $ok, $test, $why]);
    }

    /** @return list<array<string, mixed>> */
    public function switchRows(): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT notis_id, enabled FROM notis_switches WHERE tenant_id = ?');
        if ($stmt === false) {
            return [];
        }
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    public function upsertSwitch(string $id, int $enabled, string $now, string $who, string $driver): void
    {
        $insert = 'INSERT INTO notis_switches (tenant_id, notis_id, enabled, updated_at, updated_by) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?)';
        $upsert = $driver === 'mysql'
            ? $insert . ' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)'
            : $insert . ' ON CONFLICT(tenant_id, notis_id) DO UPDATE SET enabled = excluded.enabled, updated_at = excluded.updated_at, updated_by = excluded.updated_by';
        // KOM-34: nyckeln är (tenant_id, notis_id). Upsert bara på egen rad (skyddar även om MySQL ännu har gamla nyckeln).
        flow_tenant_upsert($this->pdo, 'notis_switches', ['notis_id' => $id], $insert, $upsert, [$id, $enabled, $now, $who]);
    }

    /** @return list<array<string, mixed>> */
    public function inboxSentOfferResend(): array
    {
        return flow_inbox_sent_repo($this->pdo)->offerResendRows();
    }

    /**
     * Vem som sparat offertmallstext sedan $cut. Bara aktör och tid, i ordningen actor, created_at.
     *
     * @return list<array<int, mixed>>
     */
    public function mallActorsSince(string $cut): array
    {
        $st = $this->pdo->prepare('SELECT actor, created_at FROM offert_mall_text WHERE tenant_id = ? AND created_at >= ?');
        $st->execute([flow_tenant_param(), $cut]);

        return $st->fetchAll(PDO::FETCH_NUM) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function mallLatestText(): array
    {
        $stmt = flow_tenant_query(
            $this->pdo,
            'SELECT t.id, t.mall_id, t.kind, t.subject, t.body, t.actor, t.created_at
             FROM offert_mall_text t
             INNER JOIN (SELECT mall_id, MAX(id) AS id FROM offert_mall_text WHERE tenant_id = ? GROUP BY mall_id) s ON t.id = s.id
             WHERE t.tenant_id = ?',
            [flow_tenant_param()]
        );

        return $this->assocRows($stmt);
    }

    /** @return list<array<string, mixed>> */
    public function mallFiles(): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, mall_id, filename, mime, byte_size, storage_name, roll, actor, created_at, active, bort_actor, bort_at FROM offert_mall_fil WHERE tenant_id = ? ORDER BY id ASC');

        return $this->assocRows($stmt);
    }

    /** @return list<array<string, mixed>> */
    public function mallHidden(): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, mall_id, fil_key, doljd, actor, created_at FROM offert_mall_dolj WHERE tenant_id = ? ORDER BY id ASC');

        return $this->assocRows($stmt);
    }

    /** @return list<array<string, mixed>> */
    public function mallHistory(string $mallId): array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT id, kind, subject, actor, created_at FROM offert_mall_text WHERE tenant_id = ? AND mall_id = ? ORDER BY id DESC LIMIT 30', [$mallId]);

        return $this->assocRows($stmt);
    }

    public function mallInsertText(string $mallId, string $kind, string $subject, string $body, string $actor, string $createdAt): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO offert_mall_text (tenant_id, mall_id, kind, subject, body, actor, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$mallId, $kind, $subject, $body, $actor, $createdAt]);
    }

    /** @return array<string, mixed>|null */
    public function mallSavedText(int $id, string $mallId): ?array
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT kind, subject, body FROM offert_mall_text WHERE tenant_id = ? AND id = ? AND mall_id = ?', [$id, $mallId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function mallFileBytes(int $id, string $mallId): string
    {
        $stmt = flow_tenant_query($this->pdo, 'SELECT bytes FROM offert_mall_fil WHERE tenant_id = ? AND id = ? AND mall_id = ?', [$id, $mallId]);
        $raw = $stmt->fetchColumn();

        return is_string($raw) ? $raw : '';
    }

    public function mallInsertFile(string $mallId, string $filename, string $mime, int $byteSize, string $storageName, string $bytes, string $roll, string $actor, string $createdAt): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO offert_mall_fil (tenant_id, mall_id, filename, mime, byte_size, storage_name, bytes, roll, actor, created_at, active, bort_actor, bort_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, \'\', NULL)');
        $stmt->execute([$mallId, $filename, $mime, $byteSize, $storageName, $bytes, $roll, $actor, $createdAt]);
    }

    public function mallInsertHide(string $mallId, string $fileKey, int $hidden, string $actor, string $createdAt): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO offert_mall_dolj (tenant_id, mall_id, fil_key, doljd, actor, created_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, ?)');
        $stmt->execute([$mallId, $fileKey, $hidden, $actor, $createdAt]);
    }

    public function mallDeactivateFile(string $mallId, int $id, string $actor, string $at): int
    {
        $stmt = $this->pdo->prepare('UPDATE offert_mall_fil SET active = 0, bort_actor = ?, bort_at = ? WHERE tenant_id = ? AND id = ? AND mall_id = ? AND active = 1');
        $stmt->execute([$actor, $at, flow_tenant_param(), $id, $mallId]);

        return $stmt->rowCount();
    }

    public function mallReactivateFile(string $mallId, int $id): int
    {
        $stmt = $this->pdo->prepare('UPDATE offert_mall_fil SET active = 1, bort_actor = \'\', bort_at = NULL WHERE tenant_id = ? AND id = ? AND mall_id = ? AND active = 0');
        $stmt->execute([flow_tenant_param(), $id, $mallId]);

        return $stmt->rowCount();
    }

    /** @return list<array<string, mixed>> */
    private function assocRows(PDOStatement|false $stmt): array
    {
        if ($stmt === false) {
            return [];
        }
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }
}

function flow_notis_repo(PDO $pdo): FlowNotisRepository
{
    return FlowNotisRepository::on($pdo);
}
