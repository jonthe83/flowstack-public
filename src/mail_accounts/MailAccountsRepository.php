<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som läser och skriver tabellen mail_accounts: kundens kopplade mejlkonton (Microsoft 365 eller Google).
 * Tenanten skickas alltid in av anroparen (flow_tenant_id()) och ingår i varje fråga. Inga hemligheter i tabellen (tokens
 * och nycklar bor i tenantens egna hemlighetsfiler). Data raderas aldrig: hide() sätter status 'off' och hidden_at.
 * Vilande: inga anropare i befintliga flöden. drafts_enabled är 0 (av) som standard. SQLite (test) och MySQL (live).
 */
final class FlowMailAccountsRepository
{
    public const PROVIDERS = ['m365', 'google'];
    public const KINDS = ['shared', 'user'];
    public const STATUSES = ['ok', 'login', 'fel', 'off'];
    private const FEATURES = ['mail' => 'feat_mail', 'calendar' => 'feat_calendar', 'contacts' => 'feat_contacts'];
    private const COLS = 'tenant_id, id, provider, address, kind, company_id, feat_mail, feat_calendar, feat_contacts, scopes_granted, connected_at, status, last_sync, sync_cursor, owner_person_id, rbac_scoped, drafts_enabled, %SEND%, hidden_at, created_at, updated_at';

    public function __construct(private PDO $pdo)
    {
    }

    /** @var WeakMap<PDO, true>|null kolumnen send_enabled finns (bara «ja» sparas, «nej» prövas igen) */
    private static ?WeakMap $hasSend = null;

    /**
     * Kolumnlistan. Före schemakörningen (deployen byter kod före migreringen) saknas send_enabled: då läses 0 (av) i stället för att
     * varje läsning av mail_accounts felar och intaget stannar. Läsande prov, ingen DDL i anropet.
     */
    private function hasSend(): bool
    {
        self::$hasSend ??= new WeakMap();
        if (!isset(self::$hasSend[$this->pdo])) {
            try {
                $probe = $this->pdo->query('SELECT send_enabled FROM mail_accounts LIMIT 0');
                if ($probe === false) {
                    return false; // ERRMODE_SILENT: kolumnen saknas, spara inget
                }
                $probe->closeCursor();
                self::$hasSend[$this->pdo] = true;
            } catch (PDOException) {
                return false;
            }
        }

        return true;
    }

    private function cols(): string
    {
        return str_replace('%SEND%', $this->hasSend() ? 'send_enabled' : '0 AS send_enabled', self::COLS);
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /**
     * Idempotent, bara CREATE TABLE IF NOT EXISTS (docs/sql-regler.md 5b).
     * address är utf8mb4_bin (avvikelse från swedish_ci i docs/sql-regler.md): swedish_ci likställer v/w (och ü/y), så
     * UNIQUE (tenant_id, address) skulle neka a@vv.test när a@ww.test finns och add() skulle återuppliva fel dold rad.
     * Adressen gemenas redan i add()/findByAddress(), så skiftläge påverkas inte av binär jämförelse.
     */
    public function ensure(): void
    {
        $this->create();
        // Additiv kolumn (PR5c) för tabeller som skapades före den; send_enabled = «Skicka från Flowstack», av som standard.
        if (function_exists('flow_ensure_table_columns')) {
            flow_ensure_table_columns($this->pdo, 'mail_accounts', ['send_enabled' => $this->isMysql() ? 'TINYINT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'], $this->isMysql() ? 'mysql' : 'sqlite');
        }
    }

    private function create(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS mail_accounts (
                    tenant_id INT NOT NULL,
                    id VARCHAR(32) NOT NULL,
                    provider VARCHAR(16) NOT NULL,
                    address VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    kind VARCHAR(16) NOT NULL DEFAULT \'shared\',
                    company_id VARCHAR(64) NOT NULL DEFAULT \'\',
                    feat_mail TINYINT NOT NULL DEFAULT 1,
                    feat_calendar TINYINT NOT NULL DEFAULT 0,
                    feat_contacts TINYINT NOT NULL DEFAULT 0,
                    scopes_granted TEXT NULL,
                    connected_at DATETIME NOT NULL,
                    status VARCHAR(16) NOT NULL DEFAULT \'ok\',
                    last_sync DATETIME NULL,
                    sync_cursor TEXT NULL,
                    owner_person_id INT NULL,
                    rbac_scoped TINYINT NOT NULL DEFAULT 0,
                    drafts_enabled TINYINT NOT NULL DEFAULT 0,
                    send_enabled TINYINT NOT NULL DEFAULT 0,
                    hidden_at DATETIME NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (tenant_id, id),
                    UNIQUE KEY mail_accounts_addr (tenant_id, address)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_accounts (
                tenant_id INTEGER NOT NULL,
                id TEXT NOT NULL,
                provider TEXT NOT NULL,
                address TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT \'shared\',
                company_id TEXT NOT NULL DEFAULT \'\',
                feat_mail INTEGER NOT NULL DEFAULT 1,
                feat_calendar INTEGER NOT NULL DEFAULT 0,
                feat_contacts INTEGER NOT NULL DEFAULT 0,
                scopes_granted TEXT NULL,
                connected_at TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT \'ok\',
                last_sync TEXT NULL,
                sync_cursor TEXT NULL,
                owner_person_id INTEGER NULL,
                rbac_scoped INTEGER NOT NULL DEFAULT 0,
                drafts_enabled INTEGER NOT NULL DEFAULT 0,
                send_enabled INTEGER NOT NULL DEFAULT 0,
                hidden_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (tenant_id, id),
                UNIQUE (tenant_id, address)
            )'
        );
    }

    /** Kundens synliga konton (dolda ingår inte), äldst först. @return list<array<string, mixed>> */
    public function listForTenant(int $tenant): array
    {
        $st = $this->pdo->prepare(str_replace('%COLS%', $this->cols(), 'SELECT %COLS% FROM mail_accounts WHERE tenant_id = ? AND hidden_at IS NULL ORDER BY created_at, id'));
        $st->execute([$tenant]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'shape'], $rows);
    }

    /** @return array<string, mixed>|null */
    public function find(int $tenant, string $id): ?array
    {
        $st = $this->pdo->prepare(str_replace('%COLS%', $this->cols(), 'SELECT %COLS% FROM mail_accounts WHERE tenant_id = ? AND id = ?'));
        $st->execute([$tenant, $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $this->shape($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function findByAddress(int $tenant, string $address): ?array
    {
        $st = $this->pdo->prepare(str_replace('%COLS%', $this->cols(), 'SELECT %COLS% FROM mail_accounts WHERE tenant_id = ? AND address = ?'));
        $st->execute([$tenant, strtolower(trim($address))]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $this->shape($row) : null;
    }

    /**
     * Lägger till ett konto och returnerar id. Nycklar i $row: provider, address (krävs), kind (shared), company_id, features
     * (['mail'=>bool,'calendar'=>bool,'contacts'=>bool]), scopes_granted, status (ok), connected_at, owner_person_id, rbac_scoped.
     * drafts_enabled sätts aldrig här (av). Finns adressen dold hos samma kund återupplivas raden (samma id), data raderas aldrig.
     * Kastar InvalidArgumentException vid ogiltigt värde eller om adressen redan är ett synligt konto.
     *
     * @param array<string, mixed> $row
     */
    public function add(int $tenant, array $row): string
    {
        $provider = (string) ($row['provider'] ?? '');
        $kind = (string) ($row['kind'] ?? 'shared');
        $status = (string) ($row['status'] ?? 'ok');
        $address = strtolower(trim((string) ($row['address'] ?? '')));
        $connectedAt = (string) ($row['connected_at'] ?? '');
        if ($connectedAt !== '' && !self::validTs($connectedAt)) {
            throw new InvalidArgumentException('ogiltig connected_at (Y-m-d H:i:s)');
        }
        $company = (string) ($row['company_id'] ?? '');
        if (!in_array($provider, self::PROVIDERS, true) || !in_array($kind, self::KINDS, true) || !in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('ogiltig provider, kind eller status');
        }
        if (strlen($address) > 191 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('ogiltig adress');
        }
        if (strlen($company) > 64) {
            throw new InvalidArgumentException('company_id för långt');
        }
        $f = is_array($row['features'] ?? null) ? $row['features'] : ['mail' => true];
        $feat = [];
        foreach (self::FEATURES as $key => $col) {
            $feat[$col] = empty($f[$key]) ? 0 : 1;
        }
        $now = gmdate('Y-m-d H:i:s');
        $vals = [
            $provider, $kind, $company, $feat['feat_mail'], $feat['feat_calendar'], $feat['feat_contacts'],
            (string) ($row['scopes_granted'] ?? ''), $connectedAt !== '' ? $connectedAt : $now, $status,
            isset($row['owner_person_id']) ? (int) $row['owner_person_id'] : null, empty($row['rbac_scoped']) ? 0 : 1, $now,
        ];
        $old = $this->findByAddress($tenant, $address);
        if ($old !== null) {
            if ($old['hidden_at'] === null) {
                throw new InvalidArgumentException('adressen finns redan');
            }
            // hidden_at IS NOT NULL i WHERE: två samtidiga add() kan inte båda återuppliva (den andra ser 0 rader)
            $st = $this->pdo->prepare(str_replace('%SEND0%', $this->hasSend() ? ' send_enabled = 0,' : '', 'UPDATE mail_accounts SET provider = ?, kind = ?, company_id = ?, feat_mail = ?, feat_calendar = ?, feat_contacts = ?, scopes_granted = ?, connected_at = ?, status = ?, owner_person_id = ?, rbac_scoped = ?, updated_at = ?, hidden_at = NULL, drafts_enabled = 0,%SEND0% sync_cursor = NULL, last_sync = NULL WHERE tenant_id = ? AND id = ? AND hidden_at IS NOT NULL'));
            $st->execute([...$vals, $tenant, $old['id']]);
            if ($st->rowCount() !== 1) {
                throw new InvalidArgumentException('adressen finns redan');
            }

            return (string) $old['id'];
        }
        $id = bin2hex(random_bytes(8));
        try {
            $this->pdo->prepare('INSERT INTO mail_accounts (provider, kind, company_id, feat_mail, feat_calendar, feat_contacts, scopes_granted, connected_at, status, owner_person_id, rbac_scoped, updated_at, tenant_id, id, address, created_at, drafts_enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)')
                ->execute([...$vals, $tenant, $id, $address, $now]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new InvalidArgumentException('adressen finns redan', 0, $e); // lopp: en annan begäran hann före
            }
            throw $e;
        }

        return $id;
    }

    public function updateStatus(int $tenant, string $id, string $status, ?string $lastSync): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('ogiltig status');
        }
        if ($lastSync !== null && !self::validTs($lastSync)) {
            throw new InvalidArgumentException('ogiltig last_sync (Y-m-d H:i:s)');
        }

        return $this->touch($tenant, $id, 'status = ?, last_sync = ?', [$status, $lastSync]);
    }

    private static function validTs(string $s): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $s);

        return $d !== false && $d->format('Y-m-d H:i:s') === $s;
    }

    /** Synkpekare (t.ex. Googles historyId). Inga hemligheter. */
    public function setCursor(int $tenant, string $id, ?string $cursor): bool
    {
        return $this->touch($tenant, $id, 'sync_cursor = ?', [$cursor]);
    }

    /** @param array{mail?: bool, calendar?: bool, contacts?: bool} $features */
    public function setFeatures(int $tenant, string $id, array $features): bool
    {
        return $this->touch($tenant, $id, 'feat_mail = ?, feat_calendar = ?, feat_contacts = ?', [
            empty($features['mail']) ? 0 : 1, empty($features['calendar']) ? 0 : 1, empty($features['contacts']) ? 0 : 1,
        ]);
    }

    /** «Visa upptaget från kalendern» per konto (av som standard). Rör bara feat_calendar, aldrig mejl eller kontakter. */
    public function setCalendarBusy(int $tenant, string $id, bool $on): bool
    {
        return $this->touch($tenant, $id, 'feat_calendar = ?', [$on ? 1 : 0]);
    }

    /** Spärren för svarsutkast per konto (av som standard). */
    public function setDraftsEnabled(int $tenant, string $id, bool $on): bool
    {
        return $this->touch($tenant, $id, 'drafts_enabled = ?', [$on ? 1 : 0]);
    }

    /** «Skicka från Flowstack» per konto (av som standard): utskick via Graph från brevlådan (PR5c). Rör bara send_enabled. */
    public function setSendEnabled(int $tenant, string $id, bool $on): bool
    {
        return $this->touch($tenant, $id, 'send_enabled = ?', [$on ? 1 : 0]);
    }

    /** Växeln «Kontakter» per konto (feat_contacts, av som standard). Rör inga andra features. */
    public function setContactsEnabled(int $tenant, string $id, bool $on): bool
    {
        return $this->touch($tenant, $id, 'feat_contacts = ?', [$on ? 1 : 0]);
    }

    /** Döljer kontot: status 'off', hidden_at och utkast av. Raden finns kvar (data raderas aldrig). */
    public function hide(int $tenant, string $id): bool
    {
        $now = gmdate('Y-m-d H:i:s');

        return $this->touch($tenant, $id, "status = 'off', drafts_enabled = 0," . ($this->hasSend() ? ' send_enabled = 0,' : '') . ' hidden_at = COALESCE(hidden_at, ?)', [$now], false);
    }

    /**
     * true när raden finns (även om inget värde ändrades: MySQL rowCount räknar ändrade rader, SQLite matchade), annars false.
     * Dolda rader ändras inte ($visibleOnly), så «dold = status off, utkast av» kan inte brytas; bara hide() släpper det.
     *
     * @param list<mixed> $args
     */
    private function touch(int $tenant, string $id, string $set, array $args, bool $visibleOnly = true): bool
    {
        // $set är alltid en konstant från klassen; villkoret byggs här (en bunden '0' är aldrig = 0 i SQLite)
        $sql = 'UPDATE mail_accounts SET ' . $set . ', updated_at = ? WHERE tenant_id = ? AND id = ?' . ($visibleOnly ? ' AND hidden_at IS NULL' : '');
        $st = $this->pdo->prepare($sql);
        $st->execute([...$args, gmdate('Y-m-d H:i:s'), $tenant, $id]);
        if ($st->rowCount() === 1) {
            return true;
        }
        $row = $this->find($tenant, $id);

        return $row !== null && (!$visibleOnly || $row['hidden_at'] === null);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function shape(array $r): array
    {
        foreach (['tenant_id', 'feat_mail', 'feat_calendar', 'feat_contacts', 'rbac_scoped', 'drafts_enabled', 'send_enabled'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        $r['owner_person_id'] = $r['owner_person_id'] === null ? null : (int) $r['owner_person_id'];

        return $r;
    }
}

/**
 * Tabellen mail_provider_claims: den GLOBALA spärren som hindrar en kund från att äga en annan kunds Entra-tenant (GUID)
 * eller Workspace-domän. Bara en VERIFIERAD claim äger nyckeln: kolumnen verified_key (NULL för pending och släppta rader,
 * flera NULL tillåts) har UNIQUE (provider, verified_key), utan tenant_id med flit: nyckeln identifierar en extern organisation
 * och två kunder får aldrig äga samma. En pending bevisar inget och blockerar ingen (inget squatting-problem): flera kunder kan ha
 * pending på samma nyckel, den som först klarar PR3:s riktiga bevis (markVerified) vinner, den andra får false. Pending är unik per
 * kund: PRIMARY KEY (tenant_id, provider, external_key). Subdomäner spärras inte (sub.exempel.se när exempel.se är verifierad):
 * PR3:s bevis måste gälla just den domän som hävdas.
 * Ägaren returneras aldrig av något publikt API (bara isClaimedByOther ja/nej). Frågan om verified_key saknar tenant_id med flit
 * (det är spärren); övriga frågor har tenant_id. Lopp: UNIQUE avgör i markVerified, dubblettfel (23000) ger false.
 * Release: raden raderas inte. status 'released', verified_key NULL och released_at sätts, så nyckeln blir ledig men raden finns kvar.
 * Binär kollation: provider, external_key, verified_key är ascii_bin i MySQL (nycklarna är ASCII-validerade i normKey). Standard-
 * kollationen utf8mb4_swedish_ci likställer v/w, så spärren skulle annars neka eller släppa igenom fel nycklar (falsk
 * claimed_by_other, falsk already_verified). Avvikelse från swedish_ci i docs/sql-regler.md, avsiktlig.
 */
final class FlowMailProviderClaims
{
    /** Pending äldre än så kan inte verifieras (samma utgång som PR3:s utmaning). claimPending ger ny utmaning. */
    public const PENDING_TTL = 7 * 86400;

    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    public function ensure(): void
    {
        if ($this->isMysql()) {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS mail_provider_claims (
                    tenant_id INT NOT NULL,
                    provider VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    external_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    verified_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
                    status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                    proof_token_hash VARCHAR(64) NULL,
                    created_at DATETIME NOT NULL,
                    verified_at DATETIME NULL,
                    released_at DATETIME NULL,
                    PRIMARY KEY (tenant_id, provider, external_key),
                    UNIQUE KEY mail_provider_claims_verified (provider, verified_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci'
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS mail_provider_claims (
                tenant_id INTEGER NOT NULL,
                provider TEXT NOT NULL,
                external_key TEXT NOT NULL,
                verified_key TEXT NULL,
                status TEXT NOT NULL DEFAULT \'pending\',
                proof_token_hash TEXT NULL,
                created_at TEXT NOT NULL,
                verified_at TEXT NULL,
                released_at TEXT NULL,
                PRIMARY KEY (tenant_id, provider, external_key),
                UNIQUE (provider, verified_key)
            )'
        );
    }

    /** Ogiltig provider eller nyckel ger null. M365: GUID. Google: domännamn (ASCII, giltiga etiketter). Alltid gemener. */
    private function normKey(string $provider, string $key): ?string
    {
        $k = strtolower(trim($key));
        $ok = match ($provider) {
            'm365' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $k) === 1,
            'google' => preg_match('/^(?=.{1,191}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/D', $k) === 1,
            default => false,
        };

        return $ok ? $k : null;
    }

    private function cutoff(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::PENDING_TTL);
    }

    private static function validHash(string $h): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $h) === 1;
    }

    /**
     * Registrerar en pending-claim för den egna tenanten, om ingen ANNAN tenant har verifierat nyckeln ('claimed_by_other',
     * utan att säga vilken). En pending blockerar ingen annan. Finns egen pending (även utgången) eller släppt rad får den ny
     * utmaning och nytt created_at; egen verifierad ger ['ok' => true, 'already_verified' => true] och rörs inte.
     * tokenHash ska vara sha256 i hex (64 tecken), annars 'invalid_token'.
     * VIKTIGT för framtida anropare (UI): hastighetsbegränsa claimPending. Svaret claimed_by_other avslöjar att en domän eller
     * Entra-tenant redan är kund hos oss.
     *
     * @return array{ok: bool, error?: string, already_verified?: bool}
     */
    public function claimPending(int $tenant, string $provider, string $key, string $tokenHash): array
    {
        $k = $this->normKey($provider, $key);
        if ($k === null) {
            return ['ok' => false, 'error' => 'invalid_key'];
        }
        if (!self::validHash($tokenHash)) {
            return ['ok' => false, 'error' => 'invalid_token'];
        }
        if ($this->isClaimedByOther($tenant, $provider, $k)) {
            return ['ok' => false, 'error' => 'claimed_by_other'];
        }
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->pdo->prepare("INSERT INTO mail_provider_claims (tenant_id, provider, external_key, status, proof_token_hash, created_at) VALUES (?, ?, ?, 'pending', ?, ?)")
                ->execute([$tenant, $provider, $k, $tokenHash, $now]);

            return ['ok' => true];
        } catch (PDOException $e) {
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
        }
        // Egen rad finns redan (pending, släppt eller verifierad).
        $st = $this->pdo->prepare("UPDATE mail_provider_claims SET status = 'pending', proof_token_hash = ?, created_at = ?, verified_at = NULL, released_at = NULL WHERE tenant_id = ? AND provider = ? AND external_key = ? AND status <> 'verified'");
        $st->execute([$tokenHash, $now, $tenant, $provider, $k]);
        if ($st->rowCount() === 1) {
            return ['ok' => true];
        }
        // 0 rader: antingen verifierad (rörs inte) eller redan identisk (MySQL räknar ändrade rader).
        $row = $this->ownRow($tenant, $provider, $k);

        if ($row === null) {
            return ['ok' => false, 'error' => 'claimed_by_other']; // raden försvann mitt i (kan inte ske: ingen radering)
        }

        return $row['status'] === 'verified' ? ['ok' => true, 'already_verified' => true] : ['ok' => true];
    }

    /**
     * Verifierar den egna pending-raden: raden ska vara egen, pending, inte äldre än PENDING_TTL och token-hashen ska stämma
     * (allt i UPDATE:ns WHERE, atomärt). Sätter verified_key, vilket är den globala spärren: har en annan tenant hunnit verifiera nyckeln före ger
     * UNIQUE dubblettfel (23000) och svaret false ('claimed_by_other'). Hashen nollas. Fel hash, utgången eller annans rad ger false.
     */
    public function markVerified(int $tenant, string $provider, string $key, string $tokenHash): bool
    {
        $k = $this->normKey($provider, $key);
        if ($k === null || !self::validHash($tokenHash)) {
            return false;
        }
        // Hash, utgång och status prövas i själva UPDATE (atomärt): en ny utmaning eller utgång mitt i kan inte slinka igenom.
        try {
            $st = $this->pdo->prepare("UPDATE mail_provider_claims SET status = 'verified', verified_at = ?, verified_key = external_key, proof_token_hash = NULL WHERE tenant_id = ? AND provider = ? AND external_key = ? AND status = 'pending' AND proof_token_hash = ? AND created_at >= ?");
            $st->execute([gmdate('Y-m-d H:i:s'), $tenant, $provider, $k, $tokenHash, $this->cutoff()]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return false; // claimed_by_other: en annan tenant hann verifiera nyckeln först
            }
            throw $e;
        }

        return $st->rowCount() === 1;
    }

    /**
     * Spärrlogik: har en ANNAN tenant verifierat nyckeln? Pending räknas aldrig. Ogiltig nyckel ger true (fail-closed). Avsiktligt utan tenant_id-filter
     * (se klassens docblock). Returnerar bara ja/nej, aldrig vilken tenant.
     */
    public function isClaimedByOther(int $tenant, string $provider, string $key): bool
    {
        $k = $this->normKey($provider, $key);
        if ($k === null) {
            return true; // fail-closed: en ogiltig nyckel är aldrig «ledig»
        }
        $st = $this->pdo->prepare('SELECT tenant_id FROM mail_provider_claims WHERE provider = ? AND verified_key = ?');
        $st->execute([$provider, $k]);
        $owner = $st->fetchColumn();
        $st->closeCursor();

        return $owner !== false && (int) $owner !== $tenant;
    }

    /** Tenantens egen rad för nyckeln. @return array<string, mixed>|null */
    private function ownRow(int $tenant, string $provider, string $k): ?array
    {
        $st = $this->pdo->prepare('SELECT status, created_at, proof_token_hash FROM mail_provider_claims WHERE tenant_id = ? AND provider = ? AND external_key = ?');
        $st->execute([$tenant, $provider, $k]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();

        return is_array($row) ? $row : null;
    }

    /** Kundens egna spärrar (inte frisläppta). @return list<array<string, mixed>> */
    public function forTenant(int $tenant): array
    {
        $st = $this->pdo->prepare('SELECT tenant_id, provider, external_key, status, created_at, verified_at FROM mail_provider_claims WHERE tenant_id = ? AND released_at IS NULL ORDER BY created_at, external_key');
        $st->execute([$tenant]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Frigör den egna nyckeln för andra: raden blir kvar (status 'released', verified_key NULL, released_at). */
    public function release(int $tenant, string $provider, string $key): bool
    {
        $k = $this->normKey($provider, $key);
        if ($k === null) {
            return false;
        }
        $st = $this->pdo->prepare("UPDATE mail_provider_claims SET status = 'released', verified_key = NULL, released_at = ?, proof_token_hash = NULL WHERE tenant_id = ? AND provider = ? AND external_key = ? AND released_at IS NULL");
        $st->execute([gmdate('Y-m-d H:i:s'), $tenant, $provider, $k]);

        return $st->rowCount() === 1;
    }
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar mail_accounts. */
function flow_ensure_mail_accounts(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowMailAccountsRepository($pdo))->ensure();
}

/** Schemaregistret (src/schema_registry.php, lat post): skapar mail_provider_claims. */
function flow_ensure_mail_provider_claims(PDO $pdo, string $driver): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    (new FlowMailProviderClaims($pdo))->ensure();
}
