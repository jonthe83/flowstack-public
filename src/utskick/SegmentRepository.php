<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * All SQL för segment i Utskick: villkor mot kontaktens id (relation, tidigare utskick), adresser ur tidigare utskick och
 * sparade segment (newsletter_segments). Varje fråga är bunden till aktuell kund. Domänen är src/utskick_segment.php.
 */
final class UtskickSegmentRepository
{
    private const OPENED = '(open_count > 0 OR click_count > 0)';

    /**
     * Fått brevet, kan ha fått det (sending, oklart) eller får det snart. Köade rader räknas oavsett ålder, men bara i en kampanj
     * som skickar eller kan återupptas: i en stoppad eller arkiverad ligger de kvar utan att gå iväg.
     */
    private const RECEIVED = "campaign_id <> ? AND (sent_at >= ?
        OR (status IN ('sending', 'oklart') AND updated_at >= ?)
        OR (status IN ('pending', 'retry') AND campaign_id IN (SELECT id FROM newsletter_campaigns WHERE tenant_id = ? AND status IN ('skickar', 'pausad'))))";

    public function __construct(private PDO $pdo)
    {
    }

    /** Parametrarna till tenant_id = ? AND RECEIVED. @return list<mixed> */
    private static function receivedParams(string $since, int $ownCampaignId): array
    {
        return [flow_tenant_param(), $ownCampaignId, $since, $since, flow_tenant_param()];
    }

    /**
     * Kontakter med någon av relationerna. En kontakt utan rad räknas som okänd (samma regel som i Kontakter).
     *
     * @param list<string> $relations
     * @return array{sql:string,params:list<mixed>}
     */
    public function relationWhere(array $relations): array
    {
        $in = implode(',', array_fill(0, count($relations), '?'));
        $sql = 'id IN (SELECT contact_id FROM contact_relation WHERE tenant_id = ? AND relation IN (' . $in . '))';
        $params = [flow_tenant_param(), ...$relations];
        if (in_array('okänd', $relations, true)) {
            $sql = '(' . $sql . ' OR id NOT IN (SELECT contact_id FROM contact_relation WHERE tenant_id = ?))';
            $params[] = flow_tenant_param();
        }

        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * Kontakter med någon av de sparade orterna. Ingen ort ger ingen kontakt.
     *
     * @param list<string> $cities
     * @return array{sql:string,params:list<mixed>}
     */
    public function cityWhere(array $cities): array
    {
        return $cities === []
            ? ['sql' => '1 = 0', 'params' => []]
            : ['sql' => 'sort_city IN (' . implode(',', array_fill(0, count($cities), '?')) . ')', 'params' => $cities];
    }

    /**
     * Kontakter som varken fått eller står i kö för ett utskick sedan $since. $ownCampaignId räknas inte (0 = räkna alla).
     *
     * @return array{sql:string,params:list<mixed>}
     */
    public function notSentWhere(string $since, int $ownCampaignId = 0): array
    {
        return [
            'sql' => 'id NOT IN (SELECT contact_id FROM newsletter_recipients WHERE tenant_id = ? AND ' . self::RECEIVED . ')',
            'params' => self::receivedParams($since, $ownCampaignId),
        ];
    }

    /**
     * Kontakter efter vad de gjort med ett tidigare utskick. $campaignId 0 = vilket som helst.
     *
     * @return array{sql:string,params:list<mixed>}
     */
    public function engagementWhere(string $kind, int $campaignId): array
    {
        $args = $campaignId > 0 ? [flow_tenant_param(), $campaignId] : [flow_tenant_param()];
        $from = 'SELECT contact_id FROM newsletter_recipients WHERE tenant_id = ?' . ($campaignId > 0 ? ' AND campaign_id = ?' : '');
        if ($kind === 'not_opened') {
            return [
                'sql' => 'id IN (' . $from . ' AND sent_at IS NOT NULL) AND id NOT IN (' . $from . ' AND ' . self::OPENED . ')',
                'params' => [...$args, ...$args],
            ];
        }

        return ['sql' => 'id IN (' . $from . ' AND ' . ($kind === 'clicked' ? 'click_count > 0' : self::OPENED) . ')', 'params' => $args];
    }

    /** Adresser som fått eller står i kö för ett utskick sedan $since, samma regel som notSentWhere. @return array<string,true> */
    public function emailsSentSince(string $since, int $ownCampaignId = 0): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT email FROM newsletter_recipients WHERE tenant_id = ? AND ' . self::RECEIVED);
        $stmt->execute(self::receivedParams($since, $ownCampaignId));

        return array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Adresser som fått utskicket (0 = något utskick) men varken öppnat eller klickat. @return array<string,true> */
    public function emailsNotOpened(int $campaignId): array
    {
        $sql = 'SELECT email FROM newsletter_recipients WHERE tenant_id = ?' . ($campaignId > 0 ? ' AND campaign_id = ?' : '')
            . ' AND sent_at IS NOT NULL GROUP BY email HAVING SUM(open_count) + SUM(click_count) = 0';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($campaignId > 0 ? [flow_tenant_param(), $campaignId] : [flow_tenant_param()]);

        return array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** Kampanjer som gått ut, nyast först. @return array<int,string> id => namn */
    public function sentCampaigns(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name FROM newsletter_campaigns WHERE tenant_id = ? AND status IN ('skickad', 'skickar', 'pausad', 'stoppad', 'avbruten', 'arkiverad')
             ORDER BY id DESC LIMIT 100"
        );
        $stmt->execute([flow_tenant_param()]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = (string) $row['name'];
        }

        return $out;
    }

    /** @return list<array{id:int,name:string,audience:string}> */
    public function all(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, audience FROM newsletter_segments WHERE tenant_id = ? AND archived = 0 ORDER BY name, id LIMIT 100');
        $stmt->execute([flow_tenant_param()]);

        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'audience' => (string) $r['audience']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function insert(string $name, string $audience, string $actor, string $now): int
    {
        $this->pdo->prepare('INSERT INTO newsletter_segments (tenant_id, name, audience, created_by, created_at, updated_at, archived) VALUES (?, ?, ?, ?, ?, ?, 0)')
            ->execute([flow_tenant_param(), $name, $audience, $actor, $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Döljer segmentet. Raden raderas aldrig. */
    public function archive(int $id, string $now): bool
    {
        $stmt = $this->pdo->prepare('UPDATE newsletter_segments SET archived = 1, updated_at = ? WHERE tenant_id = ? AND id = ? AND archived = 0');
        $stmt->execute([$now, flow_tenant_param(), $id]);

        return $stmt->rowCount() === 1;
    }
}
