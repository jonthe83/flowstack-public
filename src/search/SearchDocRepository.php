<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/SearchDocText.php';

/**
 * Söktabellen search_doc: en smal, vikt rad per post (Inkorg, E-signering m.fl.), alltid per kund (tenant_id) och bolag.
 * Skapas bara av migreringsregistret (flow_ensure_search_doc), aldrig i en läs-request. Raderna är en kopia som kan byggas om
 * (backfill); originaldatat ligger kvar i modulens egen tabell. Läsvägarna: se docs/search-doc.md.
 */
final class SearchDocRepository
{
    public const BACKFILL_KEY = 'search_doc_backfill_';

    /** Största antal träffar från söktabellen. Når en läsning taket kan listan vara avkortad: anroparen använder då sin gamla sökning. */
    public const READ_CAP = 200;

    public function __construct(private PDO $pdo)
    {
    }

    public static function on(PDO $pdo): self
    {
        return new self($pdo);
    }

    private function mysql(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Additiv: bara CREATE TABLE/INDEX IF NOT EXISTS. folded_text söks med %q% och får därför inget prefixindex (skulle aldrig användas). */
    public function ensure(): void
    {
        if ($this->mysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS search_doc (
                    tenant_id INT NOT NULL,
                    company VARCHAR(32) NOT NULL DEFAULT \'\',
                    module VARCHAR(24) NOT NULL,
                    record_id VARCHAR(191) NOT NULL,
                    owner_id VARCHAR(191) NOT NULL DEFAULT \'\',
                    is_open TINYINT(1) NOT NULL DEFAULT 1,
                    status VARCHAR(32) NOT NULL DEFAULT \'\',
                    updated_at DATETIME NOT NULL,
                    folded_text VARCHAR(1000) NOT NULL DEFAULT \'\',
                    phone_digits VARCHAR(255) NOT NULL DEFAULT \'\',
                    title VARCHAR(191) NOT NULL DEFAULT \'\',
                    subtitle VARCHAR(191) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (tenant_id, module, record_id),
                    KEY search_doc_open (tenant_id, module, is_open, owner_id, updated_at),
                    KEY search_doc_company (tenant_id, company, module, updated_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS search_doc (
                tenant_id INTEGER NOT NULL,
                company TEXT NOT NULL DEFAULT \'\',
                module TEXT NOT NULL,
                record_id TEXT NOT NULL,
                owner_id TEXT NOT NULL DEFAULT \'\',
                is_open INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NOT NULL,
                folded_text TEXT NOT NULL DEFAULT \'\',
                phone_digits TEXT NOT NULL DEFAULT \'\',
                title TEXT NOT NULL DEFAULT \'\',
                subtitle TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, module, record_id)
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS search_doc_open ON search_doc (tenant_id, module, is_open, owner_id, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS search_doc_company ON search_doc (tenant_id, company, module, updated_at)');
    }

    /** Finns tabellen (migrerad)? Bara en provfråga, ingen DDL. Sant cachas per anslutning. */
    public function exists(): bool
    {
        static $known = null;
        $known ??= new WeakMap();
        if (isset($known[$this->pdo])) {
            return true;
        }
        try {
            flow_tenant_query($this->pdo, 'SELECT 1 FROM search_doc WHERE tenant_id = ? LIMIT 1')->fetchColumn();
        } catch (Throwable) {
            return false;
        }

        return $known[$this->pdo] = true;
    }

    /**
     * Skriver eller ersätter en rad (PRIMARY KEY (tenant_id, module, record_id), så bara kundens egen rad kan träffas).
     *
     * @param array<string, mixed> $r module, record_id, company, owner_id, is_open, status, updated_at, title, subtitle, folded_text, phone_digits
     */
    public function upsert(array $r): void
    {
        $module = mb_substr(trim((string) ($r['module'] ?? '')), 0, 24);
        $id = mb_substr(trim((string) ($r['record_id'] ?? '')), 0, 191);
        if ($module === '' || $id === '') {
            return;
        }
        $cols = [
            $module, $id,
            mb_substr((string) ($r['company'] ?? ''), 0, 32),
            mb_substr(mb_strtolower(trim((string) ($r['owner_id'] ?? ''))), 0, 191),
            empty($r['is_open']) ? 0 : 1,
            mb_substr((string) ($r['status'] ?? ''), 0, 32),
            (string) (($r['updated_at'] ?? '') !== '' ? $r['updated_at'] : date('Y-m-d H:i:s')),
            mb_substr((string) ($r['folded_text'] ?? ''), 0, 1000),
            mb_substr((string) ($r['phone_digits'] ?? ''), 0, 255),
            mb_substr((string) ($r['title'] ?? ''), 0, 191),
            mb_substr((string) ($r['subtitle'] ?? ''), 0, 191),
        ];
        $names = 'module, record_id, company, owner_id, is_open, status, updated_at, folded_text, phone_digits, title, subtitle';
        $insert = 'INSERT INTO search_doc (tenant_id, ' . $names . ') VALUES (' . flow_tenant_sql_id() . ', ' . implode(', ', array_fill(0, 11, '?')) . ')';
        $set = ['company', 'owner_id', 'is_open', 'status', 'updated_at', 'folded_text', 'phone_digits', 'title', 'subtitle'];
        if ($this->mysql()) {
            $sql = $insert . ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => $c . ' = VALUES(' . $c . ')', $set));
        } else {
            $sql = $insert . ' ON CONFLICT(tenant_id, module, record_id) DO UPDATE SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = excluded.' . $c, $set));
        }
        $this->pdo->prepare($sql)->execute($cols);
    }

    public function delete(string $module, string $recordId): void
    {
        $this->pdo->prepare('DELETE FROM search_doc WHERE tenant_id = ? AND module = ? AND record_id = ?')
            ->execute([flow_tenant_param(), $module, mb_substr($recordId, 0, 191)]);
    }

    /**
     * Sök i kundens rader. Frågan vikas (å/ä/ö), telefon matchas på rena siffror, 'vibblaby 1:23' även som 'vibblaby1:23'.
     * $o: company, module, is_open (bool|null), owner_id, limit (1–200, standard 50).
     *
     * @param array<string, mixed> $o
     * @return list<array<string, mixed>>
     */
    public function search(string $q, array $o = []): array
    {
        $fold = flow_search_fold($q);
        $where = ['1 = 1'];
        $args = [flow_tenant_param()]; // första villkoret i SQL:en är tenant_id = ?
        foreach (['company', 'module'] as $c) {
            if (($o[$c] ?? '') !== '') {
                $where[] = $c . ' = ?';
                $args[] = (string) $o[$c];
            }
        }
        if (isset($o['is_open'])) {
            $where[] = 'is_open = ?';
            $args[] = $o['is_open'] ? 1 : 0;
        }
        if (($o['owner_id'] ?? '') !== '') {
            $where[] = 'owner_id = ?';
            $args[] = mb_strtolower(trim((string) $o['owner_id']));
        }
        if ($fold !== '') {
            $any = ['folded_text LIKE ? ESCAPE \'!\''];
            $args[] = flow_search_doc_like($fold);
            if (($compact = flow_search_compact_property($fold)) !== '' && $compact !== $fold) {
                $any[] = 'folded_text LIKE ? ESCAPE \'!\'';
                $args[] = flow_search_doc_like($compact);
            }
            $digits = (string) preg_replace('/\D+/', '', $q);
            if (strlen($digits) >= 4 && !preg_match('/[[:alpha:]]/u', $q)) {
                $any[] = 'phone_digits LIKE ? ESCAPE \'!\'';
                $args[] = flow_search_doc_like(ltrim($digits, '0') === '' ? $digits : (str_starts_with($digits, '46') ? $digits : ltrim($digits, '0')));
            }
            $where[] = '(' . implode(' OR ', $any) . ')';
        }
        $limit = max(1, min(self::READ_CAP, (int) ($o['limit'] ?? 50)));
        $stmt = $this->pdo->prepare(
            'SELECT module, record_id, company, owner_id, is_open, status, updated_at, title, subtitle FROM search_doc WHERE tenant_id = ? AND '
            . implode(' AND ', $where) . ' ORDER BY updated_at DESC, record_id DESC' . flow_sql_limit_clause($limit)
        );
        $stmt->execute($args);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function markerKey(string $module): string
    {
        return flow_tenant_settings_key(self::BACKFILL_KEY . $module);
    }

    /** Har backfill körts klart för kundens modul? */
    public function isBackfilled(string $module): bool
    {
        return flow_settings_value($this->pdo, $this->mysql() ? 'mysql' : 'sqlite', $this->markerKey($module)) === 'ok';
    }

    public function markBackfilled(string $module): void
    {
        flow_settings_put($this->pdo, $this->mysql() ? 'mysql' : 'sqlite', $this->markerKey($module), 'ok');
    }

    /**
     * Säker läshjälpare med reservsignal: null när tabellen saknas eller modulen inte är backfilled för kunden (anroparen
     * använder då sin gamla sökning). Annars träffarna (kan vara tom lista).
     *
     * @param array<string, mixed> $o
     * @return list<array<string, mixed>>|null
     */
    public function searchOrNull(string $module, string $q, array $o = []): ?array
    {
        try {
            if (!$this->exists() || !$this->isBackfilled($module)) {
                return null;
            }

            return $this->search($q, ['module' => $module] + $o);
        } catch (Throwable) {
            return null;
        }
    }
}
