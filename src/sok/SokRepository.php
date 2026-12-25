<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/search/SearchDocRepository.php';

/**
 * Globalt sök: läser fyra källor för aktuell kund. Bara SELECT, tenant_id = ? först (frågorna mot inkorg och bokningar ligger i deras egna repositoryn), alltid LIMIT, alltid escapad LIKE (ESCAPE '!').
 * Ett fel eller en tabell som saknas ger tom lista för källan, aldrig ett fel i sidan. Ingen tabell eller index skapas här.
 *
 * Vikning av å/ä/ö: kontakter söks på de redan folkade kolumnerna (owner_name_fold, city_fold, street_key) med vikt söktext.
 * Mejl och bokningar: först SQL-LIKE på originaltexten över smala kolumner (ingen row_json i SQL), sedan PHP-sökning på vikt text
 * över de SOK_SCAN senaste raderna, bara om LIKE gav färre än gränsen. Samma sökning i PHP ger samma träffar i MySQL och SQLite.
 * shortcut: äldre mejl och bokningar än de SOK_SCAN senaste hittas bara på e-post eller exakt LIKE, uppgradera med folkad söktextkolumn när Jonathan säger ja till schema.
 */
final class SokRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    private static function like(string $q): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
    }

    /**
     * Valt bolag som Kontakter: samma villkor som kontaktlistan (officeMemberSql). Tomt bolag = hela kunden.
     *
     * @param list<mixed> $args
     * @return array{0:string,1:list<mixed>}
     */
    private static function officeScope(PDO $pdo, string $office, string $where, array $args): array
    {
        if ($office === '') {
            return [$where, $args];
        }
        $contacts = ContactRepository::on($pdo);
        // Samma reserv som Kontakter (kontakt_store): saknas kolumnerna i ordrar/påminnelser filtreras bara på contacts.company.
        if (!function_exists('flow_order_repository')) {
            require_once dirname(__DIR__) . '/orders/OrderRepository.php';
        }
        $orderCols = flow_order_repository()->columnNames($pdo);
        if (!in_array('contact_id', $orderCols, true) || !in_array('company', $orderCols, true)) {
            return ["(company = ? OR company = '') AND (" . $where . ')', array_merge([$office], $args)];
        }

        return [$contacts->officeMemberSql() . ' AND (' . $where . ')', array_merge($contacts->officeMemberArgs($office), $args)];
    }

    /** @return array{id:string,name:string,email:string,phone:string} */
    private static function contactOut(array $r): array
    {
        $row = json_decode((string) ($r['row_json'] ?? ''), true);
        $row = is_array($row) ? $row : [];
        $name = function_exists('flow_kontakt_row_name') ? flow_kontakt_row_name($row) : '';
        if ($name === '') {
            $name = trim((string) ($row['owners'][0]['name'] ?? ''));
        }

        return ['id' => (string) $r['id'], 'name' => $name, 'email' => (string) $r['owner_email'], 'phone' => (string) $r['owner_phone']];
    }

    /**
     * Kontakter i valt bolag. Söktexten viks, eftersom de sökta kolumnerna är folkade. $office '' = hela kunden.
     *
     * @return list<array{id:string,name:string,email:string,phone:string}>
     */
    public function contactHits(string $q, int $limit, string $office = ''): array
    {
        try {
            if (!function_exists('flow_kontakt_search_clause')) {
                require_once dirname(__DIR__) . '/kontakt_store.php';
            }
            if (!class_exists('ContactRepository', false)) {
                require_once dirname(__DIR__) . '/contacts/ContactRepository.php';
            }
            $c = flow_kontakt_search_clause(sok_fold($q));
            if ($c['sql'] === '') {
                return [];
            }
            $where = preg_replace('/^\s*AND\s+/', '', $c['sql']) ?? '';
            [$where, $args] = self::officeScope($this->pdo, $office, $where, $c['args']);
            $rows = ContactRepository::on($this->pdo)->select('contacts', ['id', 'row_json', 'owner_email', 'owner_phone'], $where, $args, 'ORDER BY updated_at DESC' . flow_sql_limit_clause($limit));
        } catch (Throwable) {
            return [];
        }

        return array_map(static fn (array $r): array => self::contactOut($r), $rows);
    }

    /**
     * Kontakter vars e-post (owner_email) exakt är någon av $mails (gemener), i valt bolag. Varje rad har även «mail».
     *
     * @param list<string> $mails
     * @return list<array{id:string,name:string,email:string,phone:string,mail:string}>
     */
    public function contactsByEmail(array $mails, string $office): array
    {
        try {
            if (!class_exists('ContactRepository', false)) {
                require_once dirname(__DIR__) . '/contacts/ContactRepository.php';
            }
            $in = implode(',', array_fill(0, count($mails), '?'));
            [$where, $args] = self::officeScope($this->pdo, $office, 'LOWER(owner_email) IN (' . $in . ')', $mails);
            $rows = ContactRepository::on($this->pdo)->select('contacts', ['id', 'row_json', 'owner_email', 'owner_phone'], $where, $args, 'ORDER BY updated_at DESC' . flow_sql_limit_clause(SOK_LIMIT));
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $c = self::contactOut($r);
            $out[] = $c + ['mail' => mb_strtolower(trim($c['email']), 'UTF-8')];
        }

        return $out;
    }

    /**
     * Mejl: SQL-LIKE på kundens e-post (smal kolumn), sedan vikt sökning i PHP över de senaste SOK_SCAN trådarna.
     * Ingen LIKE mot row_json i SQL.
     *
     * @return list<array{id:string,subject:string,email:string,contact:string}>
     */
    public function threadHits(string $q, int $limit): array
    {
        try {
            if (!function_exists('flow_inbox_threads')) {
                require_once dirname(__DIR__) . '/Inbox/Repository/ThreadRepository.php';
            }
            $repo = flow_inbox_threads($this->pdo);
            // Söktabellen först. Null (tabell saknas, ej backfillad) eller taket nått: nuvarande sökning i else-grenen.
            $hits = SearchDocRepository::on($this->pdo)->searchOrNull('inkorg', $q, ['limit' => $limit]);
            $rows = $hits !== null && count($hits) < SearchDocRepository::READ_CAP
                ? $repo->rowsByIds(array_column($hits, 'record_id'))
                : $repo->searchList(self::like($q), $limit);
            // Söktabellen indexerar bara ämne/namn/e-post och kan sakna rader som inte skrivits om sedan backfill (#1265):
            // fyll alltid på med den vikta PHP-sökningen över row_json (som Inkorgens egen sök) tills gränsen är nådd.
            if (count($rows) < $limit) {
                $seen = array_flip(array_column($rows, 'id'));
                $needle = sok_fold($q);
                foreach ($repo->recentForSearch(SOK_SCAN) as $r) {
                    $row = json_decode((string) ($r['row_json'] ?? ''), true);
                    if (isset($seen[$r['id']]) || !str_contains(sok_fold((string) $r['customer_email'] . "\n" . sok_flat_text($row)), $needle)) {
                        continue;
                    }
                    $rows[] = $r;
                    if (count($rows) >= $limit) {
                        break;
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $row = json_decode((string) ($r['row_json'] ?? ''), true);
            $row = is_array($row) ? $row : [];
            if (!empty($row['deleted']) || !empty($row['test_lead'])) {
                continue;
            }
            $first = is_array($row['first'] ?? null) ? $row['first'] : [];
            $out[] = [
                'id' => (string) $r['id'], 'subject' => (string) ($first['subject'] ?? $row['subject'] ?? ''),
                'email' => (string) $r['customer_email'], 'contact' => (string) ($r['contact_id'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Bokningar: SQL-LIKE på kund, e-post och adress (smala kolumner), sedan vikt sökning i PHP över de senaste SOK_SCAN bokningarna.
     *
     * @return list<array{id:int,customer:string,address:string,starts_at:string,job_type:string,contact:string}>
     */
    public function bookingHits(string $q, int $limit): array
    {
        try {
            if (!function_exists('flow_booking_repository')) {
                require_once dirname(__DIR__) . '/bookings/repository.php';
            }
            $repo = flow_booking_repository($this->pdo);
            $rows = $repo->search(self::like($q), $limit);
            if (count($rows) < $limit) {
                $seen = array_flip(array_column($rows, 'id'));
                $needle = sok_fold($q);
                foreach ($repo->recentForSearch(SOK_SCAN) as $r) {
                    $hay = sok_fold((string) ($r['customer_name'] ?? '') . "\n" . (string) ($r['email'] ?? '') . "\n" . (string) ($r['address'] ?? ''));
                    if (isset($seen[$r['id']]) || !str_contains($hay, $needle)) {
                        continue;
                    }
                    $rows[] = $r;
                    if (count($rows) >= $limit) {
                        break;
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'customer' => (string) $r['customer_name'], 'address' => (string) $r['address'],
            'starts_at' => (string) $r['starts_at'], 'job_type' => (string) ($r['job_type'] ?? ''), 'contact' => (string) ($r['contact_id'] ?? ''),
        ], $rows);
    }
}
