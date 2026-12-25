<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/kontakter/AktivitetSql.php';

/**
 * Enda stället som kör SQL mot newsletter_recipients för kontaktkortet, sökens antal och rapportens klickare, kontaktlista och jämförelse.
 * Läser bara contact_id, status och datum. Mejladressen läses bara av clickers() och engaged() (rapporten), förnamn aldrig.
 */
final class UtskickRecipientRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    /**
     * @param list<string> $ids
     * @return array<string,int>
     */
    public function countsForContacts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT contact_id, COUNT(*) AS n FROM newsletter_recipients WHERE tenant_id = ? AND contact_id IN (' . $in . ') GROUP BY contact_id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([flow_tenant_param()], $ids));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['contact_id']] = (int) $r['n'];
        }

        return $out;
    }

    /**
     * Mottagarrader för en kontakt: hela antalet och högst $cap rader, nyast först. $engagement: ta med skickat, öppnat och klickat.
     *
     * @return array{total:int,rows:list<array<string,mixed>>}
     */
    public function rowsForContact(string $contactId, int $cap, bool $engagement = false): array
    {
        // c.tenant_id i ON (inte i WHERE, som gör LEFT JOIN till INNER JOIN) ger spärren ett eget villkor för c.
        $args = [flow_tenant_param(), flow_tenant_param(), $contactId];
        $from = ' FROM newsletter_recipients r LEFT JOIN newsletter_campaigns c ON c.id = r.campaign_id AND c.tenant_id = ?'
            . ' WHERE r.tenant_id = ? AND r.contact_id = ?';
        $countSql = 'SELECT COUNT(*)' . $from;
        $count = $this->pdo->prepare($countSql);
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $listSql = 'SELECT r.id, r.status, r.created_at, c.name AS campaign_name'
            . ($engagement ? ', r.campaign_id, r.sent_at, r.open_count, r.click_count' : '') . $from . ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . (int) $cap;
        $list = $this->pdo->prepare($listSql);
        $list->execute($args);
        $rows = $list->fetchAll(PDO::FETCH_ASSOC);

        return ['total' => $total, 'rows' => is_array($rows) ? $rows : []];
    }

    /** @return list<array<string,mixed>> */
    public function clickers(int $campaignId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, contact_id, email, click_count FROM newsletter_recipients
             WHERE tenant_id = ? AND campaign_id = ? AND click_count > 0 AND status <> 'suppressed' ORDER BY click_count DESC, id"
        );
        $stmt->execute([flow_tenant_param(), $campaignId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Alla som öppnat eller klickat, flest klick först. Samma villkor som siffrorna i flow_utskick_report, så listan och rutorna stämmer överens.
     *
     * @return list<array<string,mixed>>
     */
    public function engaged(int $campaignId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, contact_id, email, click_count, first_open_at FROM newsletter_recipients
             WHERE tenant_id = ? AND campaign_id = ? AND (first_open_at IS NOT NULL OR click_count > 0) ORDER BY click_count DESC, id"
        );
        $stmt->execute([flow_tenant_param(), $campaignId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Utskicken som började skickas före det här, nyast först, med samma mått som flow_utskick_report.
     * shortcut: summerar kundens alla mottagarrader, spara summan per kampanj om rapporten blir långsam (hundratusentals rader).
     *
     * @return list<array{id:int,name:string,sent:int,opens:int,clicks:int,unsub:int}>
     */
    public function campaignsBefore(int $campaignId, int $limit): array
    {
        $first = $this->pdo->prepare('SELECT MIN(sent_at) FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ?');
        $first->execute([flow_tenant_param(), $campaignId]);
        $start = (string) $first->fetchColumn();
        if ($start === '') {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT r.campaign_id AS id, c.name AS name, SUM(CASE WHEN r.sent_at IS NOT NULL THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN r.first_open_at IS NOT NULL THEN 1 ELSE 0 END) AS opens,
                SUM(CASE WHEN r.click_count > 0 THEN 1 ELSE 0 END) AS clicks
             FROM newsletter_recipients r JOIN newsletter_campaigns c ON c.id = r.campaign_id AND c.tenant_id = ?
             WHERE r.tenant_id = ? AND r.campaign_id <> ? GROUP BY r.campaign_id, c.name
             HAVING MIN(r.sent_at) < ? OR (MIN(r.sent_at) = ? AND r.campaign_id < ?)
             ORDER BY MIN(r.sent_at) DESC, r.campaign_id DESC LIMIT " . $limit
        );
        $stmt->execute([flow_tenant_param(), flow_tenant_param(), $campaignId, $start, $start, $campaignId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $ids = array_map('intval', array_column($rows, 'id'));
        $unsub = $this->pdo->prepare(
            "SELECT campaign_id, COUNT(DISTINCT email) AS n FROM mail_events WHERE tenant_id = ? AND event_type = 'unsubscribe'
             AND campaign_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY campaign_id'
        );
        $unsub->execute([flow_tenant_param(), ...$ids]);
        $gone = array_column($unsub->fetchAll(PDO::FETCH_ASSOC), 'n', 'campaign_id');

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'sent' => (int) $r['sent'],
            'opens' => (int) $r['opens'],
            'clicks' => (int) $r['clicks'],
            'unsub' => (int) ($gone[$r['id']] ?? 0),
        ], $rows);
    }

    /**
     * Skickade utskick till kontakten för tidslinjen, nyast först.
     *
     * @param array{at:string,id:?string,incl:bool}|null $cursor
     * @return list<array<string,mixed>>
     */
    public function timelineRowsForContact(string $contactId, ?array $cursor, int $limit): array
    {
        $after = FlowKontaktAktivitetSql::cursorWhere('sent_at', 'id', $cursor, true);
        $sql = 'SELECT id, sent_at AS ev_at, open_count, click_count, campaign_id,
                (SELECT c.name FROM newsletter_campaigns c WHERE c.tenant_id = ? AND c.id = newsletter_recipients.campaign_id) AS campaign_name
            FROM newsletter_recipients WHERE tenant_id = ? AND contact_id = ? AND sent_at IS NOT NULL' . $after['sql'] . ' ORDER BY sent_at DESC, id DESC LIMIT ' . $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([flow_tenant_param(), flow_tenant_param(), $contactId, ...$after['args']]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
