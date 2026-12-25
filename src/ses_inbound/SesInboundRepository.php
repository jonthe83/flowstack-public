<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som kör SQL för mejl in via Amazon SES (docs/ses-inbound.md). SQLite (bara testharnessen) och MySQL.
 *
 * ses_inbound_addresses: lokal del (X i adressen X på app.example.com) -> kund (tenant) och kundens inkorgsadress. Plattformsnivå,
 *   alltså inte en tenant-tabell: slagningen sker före kundvalet och den lokala delen är unik över alla kunder.
 * ses_inbound_address_audit: vem lade till eller tog bort en mottagaradress (och seeden), aldrig mejlinnehåll.
 * ses_inbound_seen: dubblettmarkörer, en per (kund, SES mail.messageId) som sha256. Ingen affärsdata, inget mejlinnehåll.
 * ses_inbound_failed: mejl som inte kom in (kund, SES-id, S3-nyckel, felkod). Bara referenser, inget mejlinnehåll. Spelas upp manuellt av plattformsadmin.
 * ses_inbound_raw: (kund, inkorgsmeddelandets id) -> råmejlets S3-nyckel, bara för mejl med bilagor (nedladdning av bilaga hämtar ur S3 on demand).
 *   Bara en referens, aldrig mejlinnehåll. Ingen kolumn i inkorg_messages. Alla frågor har tenant_id i WHERE.
 */
final class FlowSesInboundRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Idempotent. Anropas bara via flow_ensure_ses_inbound_tables() i src/db.php, som kontrollerar flow_schema_ddl_allowed(). */
    public function ensure(): void
    {
        if ($this->isMysql()) {
            $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci';
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ses_inbound_addresses (
                    local_part VARCHAR(64) NOT NULL,
                    tenant_id INT NOT NULL,
                    mailbox VARCHAR(191) NOT NULL DEFAULT \'\',
                    company VARCHAR(16) NOT NULL DEFAULT \'\',
                    created_at VARCHAR(19) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (local_part),
                    KEY ses_inbound_addresses_tenant (tenant_id)
                )' . $tail
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ses_inbound_address_audit (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    created_at VARCHAR(19) NOT NULL,
                    actor VARCHAR(191) NOT NULL DEFAULT \'\',
                    action VARCHAR(16) NOT NULL,
                    tenant_id INT NOT NULL,
                    local_part VARCHAR(64) NOT NULL,
                    mailbox VARCHAR(191) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (id),
                    KEY ses_inbound_address_audit_local (local_part)
                )' . $tail
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ses_inbound_seen (
                    seen_key CHAR(64) NOT NULL,
                    seen_at INT NOT NULL,
                    PRIMARY KEY (seen_key),
                    KEY ses_inbound_seen_at (seen_at)
                )' . $tail
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ses_inbound_failed (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    tenant_id INT NOT NULL,
                    ses_id VARCHAR(128) NOT NULL,
                    s3_key VARCHAR(512) NOT NULL DEFAULT \'\',
                    local_part VARCHAR(64) NOT NULL DEFAULT \'\',
                    received VARCHAR(40) NOT NULL DEFAULT \'\',
                    spam TINYINT NOT NULL DEFAULT 0,
                    error VARCHAR(191) NOT NULL DEFAULT \'\',
                    attempts INT NOT NULL DEFAULT 1,
                    created_at VARCHAR(19) NOT NULL DEFAULT \'\',
                    last_at VARCHAR(19) NOT NULL DEFAULT \'\',
                    resolved_at VARCHAR(19) NULL DEFAULT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY ses_inbound_failed_key (tenant_id, ses_id)
                )' . $tail
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ses_inbound_raw (
                    tenant_id INT NOT NULL,
                    msg_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    s3_key VARCHAR(512) NOT NULL,
                    created_at VARCHAR(19) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (tenant_id, msg_id)
                )' . $tail
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ses_inbound_addresses (
                local_part TEXT NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL,
                mailbox TEXT NOT NULL DEFAULT \'\',
                company TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL DEFAULT \'\'
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS ses_inbound_addresses_tenant ON ses_inbound_addresses (tenant_id)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ses_inbound_address_audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at TEXT NOT NULL,
                actor TEXT NOT NULL DEFAULT \'\',
                action TEXT NOT NULL,
                tenant_id INTEGER NOT NULL,
                local_part TEXT NOT NULL,
                mailbox TEXT NOT NULL DEFAULT \'\'
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS ses_inbound_address_audit_local ON ses_inbound_address_audit (local_part)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ses_inbound_seen (
                seen_key TEXT NOT NULL PRIMARY KEY,
                seen_at INTEGER NOT NULL
            )'
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS ses_inbound_seen_at ON ses_inbound_seen (seen_at)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ses_inbound_failed (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                ses_id TEXT NOT NULL,
                s3_key TEXT NOT NULL DEFAULT \'\',
                local_part TEXT NOT NULL DEFAULT \'\',
                received TEXT NOT NULL DEFAULT \'\',
                spam INTEGER NOT NULL DEFAULT 0,
                error TEXT NOT NULL DEFAULT \'\',
                attempts INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT \'\',
                last_at TEXT NOT NULL DEFAULT \'\',
                resolved_at TEXT
            )'
        );
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ses_inbound_failed_key ON ses_inbound_failed (tenant_id, ses_id)');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ses_inbound_raw (
                tenant_id INTEGER NOT NULL,
                msg_id TEXT NOT NULL,
                s3_key TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, msg_id)
            )'
        );
    }

    /** Råmejlets S3-nyckel för ett inkorgsmeddelande. Bara referensen. $replace=false: insert-only (läkning). true: upsert (ny ingest). */
    public function putRaw(int $tenant, string $msgId, string $key, bool $replace = false): void
    {
        $args = [$tenant, substr($msgId, 0, 64), substr($key, 0, 512), date('Y-m-d H:i:s')];
        $sql = 'INSERT INTO ses_inbound_raw (tenant_id, msg_id, s3_key, created_at) VALUES (?, ?, ?, ?)';
        if ($this->isMysql()) {
            $sql .= $replace ? ' ON DUPLICATE KEY UPDATE s3_key = VALUES(s3_key)' : ' ON DUPLICATE KEY UPDATE tenant_id = tenant_id';
        } else {
            $sql .= $replace ? ' ON CONFLICT(tenant_id, msg_id) DO UPDATE SET s3_key = excluded.s3_key' : ' ON CONFLICT(tenant_id, msg_id) DO NOTHING';
        }
        $this->pdo->prepare($sql)->execute($args);
    }

    /** S3-nyckeln för (kund, meddelande), tom sträng om den saknas. Alltid per kund. */
    public function rawKey(int $tenant, string $msgId): string
    {
        $stmt = $this->pdo->prepare('SELECT s3_key FROM ses_inbound_raw WHERE tenant_id = ? AND msg_id = ?');
        $stmt->execute([$tenant, substr($msgId, 0, 64)]);
        $v = $stmt->fetchColumn();

        return is_string($v) ? $v : '';
    }

    /**
     * Lokala delar -> rad. Okända saknas i svaret.
     *
     * @param list<string> $locals
     * @return array<string, array{tenant_id:int, mailbox:string, company:string}>
     */
    public function lookup(array $locals): array
    {
        $locals = array_values(array_unique(array_slice($locals, 0, 50)));
        if ($locals === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($locals), '?'));
        $sql = 'SELECT local_part, tenant_id, mailbox, company FROM ses_inbound_addresses WHERE local_part IN (' . $in . ') LIMIT 50';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($locals);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string) $row['local_part']] = [
                'tenant_id' => (int) $row['tenant_id'],
                'mailbox' => (string) $row['mailbox'],
                'company' => (string) $row['company'],
            ];
        }

        return $out;
    }

    /** Sätter eller flyttar en adress (upsert). Adminsidan använder putIfFree, så att en annan kunds adress aldrig skrivs över. */
    public function put(string $local, int $tenant, string $mailbox = '', string $company = ''): void
    {
        $args = [$local, $tenant, $mailbox, $company, date('Y-m-d H:i:s')];
        if ($this->isMysql()) {
            $sql = 'INSERT INTO ses_inbound_addresses (local_part, tenant_id, mailbox, company, created_at) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE tenant_id = VALUES(tenant_id), mailbox = VALUES(mailbox), company = VALUES(company)';
        } else {
            $sql = 'INSERT INTO ses_inbound_addresses (local_part, tenant_id, mailbox, company, created_at) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT(local_part) DO UPDATE SET tenant_id = excluded.tenant_id, mailbox = excluded.mailbox, company = excluded.company';
        }
        $this->pdo->prepare($sql)->execute($args);
    }

    /**
     * Alla adresser för en kund, sorterade.
     *
     * @return list<array{local_part:string, mailbox:string, company:string}>
     */
    public function listByTenant(int $tenant): array
    {
        $stmt = $this->pdo->prepare('SELECT local_part, mailbox, company FROM ses_inbound_addresses WHERE tenant_id = ? ORDER BY local_part LIMIT 500');
        $stmt->execute([$tenant]);

        return array_map(static fn (array $r): array => ['local_part' => (string) $r['local_part'], 'mailbox' => (string) $r['mailbox'], 'company' => (string) $r['company']], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Tar bort en adress, men bara om den tillhör $tenant. Sant när en rad togs bort. */
    public function delete(string $local, int $tenant): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM ses_inbound_addresses WHERE local_part = ? AND tenant_id = ?');
        $stmt->execute([$local, $tenant]);

        return $stmt->rowCount() === 1;
    }

    /** Lokala delar som aldrig får användas som mottagaradress (exakt, gemener): RFC-systemadresser, CA/B Forum-domänvalidering och våra egna. */
    public const RESERVED = [
        'postmaster', 'abuse', 'admin', 'noreply', 'info',
        'hostmaster', 'webmaster', 'administrator', 'root', 'ssladmin', 'ssl-admin', 'security', 'support', 'kontakt', 'help', 'mailer-daemon',
        'flow', 'demo', 'flow', 'flowstack', 'billing', 'faktura', 'no-reply',
    ];

    public static function isReserved(string $local): bool
    {
        return in_array(strtolower($local), self::RESERVED, true);
    }

    /**
     * Lokal del ur ett kundnamn: gemener, åäö -> aao, allt annat än a-z0-9 blir ett bindestreck (flera blir ett, inga i kanterna).
     * Högst 64 tecken. Tomt resultat ger «kund». Passar ^[a-z0-9][a-z0-9._-]{0,63}$.
     */
    public static function slugFromName(string $name): string
    {
        $s = strtr(mb_strtolower(trim($name), 'UTF-8'), ['å' => 'a', 'ä' => 'a', 'ö' => 'o', 'é' => 'e', 'è' => 'e', 'ü' => 'u']);
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        $s = rtrim(substr($s, 0, 64), '-');

        return $s === '' ? 'kund' : $s;
    }

    /** Kandidat nummer $n för en slug: n=1 är slugen själv, därefter slug-2, slug-3 … Slugen kortas så att allt ryms i 64 tecken. */
    public static function candidate(string $slug, int $n): string
    {
        if ($n <= 1) {
            return $slug;
        }
        $suffix = '-' . $n;

        return rtrim(substr($slug, 0, 64 - strlen($suffix)), '-') . $suffix;
    }

    /** Finns tabellen? (Med schema_ddl av sväljer butiken «saknas», så katalogen läses i stället.) */
    public function hasTable(): bool
    {
        $sql = $this->isMysql()
            ? 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            : "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?";
        $st = $this->pdo->prepare($sql);
        $st->execute(['ses_inbound_addresses']);
        $n = (int) $st->fetchColumn();
        $st->closeCursor();

        return $n > 0;
    }

    /**
     * Ger kunden en mottagaradress ur kundnamnet när den saknar en (tom mailbox, tomt bolag). Aldrig kund 1 (flow) och aldrig
     * en kund som redan har en adress. Upptagna och reserverade namn får löpnummer (slug-2 …). Skriver bara en ledig rad
     * (putIfFree), så en annan kunds adress rörs aldrig. Anroparen håller låset för skapa kund.
     *
     * @return array{state: string, local: string} state: created | exists | full | skip (kund 1 eller ogiltigt id)
     */
    public function ensureForTenant(int $tenant, string $name, string $actor): array
    {
        if ($tenant < 2) {
            return ['state' => 'skip', 'local' => ''];
        }
        if ($this->listByTenant($tenant) !== []) {
            return ['state' => 'exists', 'local' => ''];
        }
        $slug = self::slugFromName($name);
        for ($n = 1; $n <= 99; $n++) {
            $local = self::candidate($slug, $n);
            if (self::isReserved($local) || preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $local) !== 1) {
                continue;
            }
            if ($this->putIfFree($local, $tenant)) {
                $this->audit($actor, 'auto', $tenant, $local);

                return ['state' => 'created', 'local' => $local];
            }
        }

        return ['state' => 'full', 'local' => ''];
    }

    /**
     * Byter den lokala delen på en av kundens egna rader. Mailbox, bolag och created_at bevaras. Ett UPDATE: nyckeln
     * (local_part) avvisar en upptagen adress, så en annan kunds rad flyttas eller skrivs aldrig över.
     *
     * @return string ok | missing (raden finns inte hos kunden) | taken (den nya lokala delen är upptagen)
     */
    public function rename(string $old, string $new, int $tenant): string
    {
        try {
            $stmt = $this->pdo->prepare('UPDATE ses_inbound_addresses SET local_part = ? WHERE local_part = ? AND tenant_id = ?');
            $stmt->execute([$new, $old, $tenant]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                return 'taken';
            }
            throw $e;
        }

        return $stmt->rowCount() === 1 ? 'ok' : 'missing';
    }

    /**
     * Tar bort en adress men aldrig kundens sista. Raderna läses med lås (FOR UPDATE i MySQL) i samma transaktion som
     * raderingen, så två samtidiga borttagningar inte kan ta bort båda.
     *
     * @return string ok | missing (finns inte hos kunden) | last (den sista adressen)
     */
    public function deleteKeepingOne(string $local, int $tenant): string
    {
        return (string) flow_pdo_transaction($this->pdo, function (PDO $pdo) use ($local, $tenant): string {
            $stmt = $pdo->prepare('SELECT local_part FROM ses_inbound_addresses WHERE tenant_id = ? LIMIT 500' . ($this->isMysql() ? ' FOR UPDATE' : ''));
            $stmt->execute([$tenant]);
            $all = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $stmt->closeCursor();
            if (!in_array($local, array_map('strval', $all), true)) {
                return 'missing';
            }
            if (count($all) <= 1) {
                return 'last';
            }
            $del = $pdo->prepare('DELETE FROM ses_inbound_addresses WHERE local_part = ? AND tenant_id = ?');
            $del->execute([$local, $tenant]);

            return $del->rowCount() === 1 ? 'ok' : 'missing';
        });
    }

    /** Lägger in raden bara när den lokala delen är ledig. Sant när raden skapades (ingen flytt, ingen överskrivning). */
    public function putIfFree(string $local, int $tenant, string $mailbox = '', string $company = ''): bool
    {
        $verb = $this->isMysql() ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
        $stmt = $this->pdo->prepare($verb . ' ses_inbound_addresses (local_part, tenant_id, mailbox, company, created_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$local, $tenant, $mailbox, $company, date('Y-m-d H:i:s')]);

        return $stmt->rowCount() === 1;
    }

    /** En rad i granskningsloggen. Bara adressuppgifter, aldrig mejlinnehåll. */
    public function audit(string $actor, string $action, int $tenant, string $local, string $mailbox = ''): void
    {
        $this->pdo->prepare('INSERT INTO ses_inbound_address_audit (created_at, actor, action, tenant_id, local_part, mailbox) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([date('Y-m-d H:i:s'), substr($actor, 0, 191), $action, $tenant, $local, substr($mailbox, 0, 191)]);
    }

    /** Har den lokala delen någon gång lagts till, tagits bort eller seedats? Då är den inte längre seedens att sätta. */
    public function everAudited(string $local): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM ses_inbound_address_audit WHERE local_part = ? LIMIT 1');
        $stmt->execute([$local]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Provmejl: 'provmejl' -> kund 2, men bara om kund 2 finns, är aktiv och saknar egen kundmapp, och 'provmejl' är ledig och aldrig
     * hanterad av en admin. Skapar aldrig en kund och skriver aldrig på kund 1. Körs en gång: seedens rad loggas (action seed),
     * så en admin som tar bort eller ändrar adressen får den aldrig tillbaka. Fel sväljs: ett seed-fel får inte stoppa mejl in.
     */
    public function seedProvmejl(): void
    {
        try {
            // Kärnan avgör inte från kundnamn eller om en kundmapp finns. Signalen är kundens egna krokar: har kunden
            // mail_company sköter den sin egen mejlhantering (bolagsmejl) och får inget provmejl.
            // Kund utan de krokarna (till exempel Flowstack, som bara har page_routes och ovrigt_links) seedas som förut.
            if (function_exists('flow_ext_has_for') && (flow_ext_has_for(2, 'mail_company'))) {
                return;
            }
            $stmt = $this->pdo->prepare('SELECT name FROM tenants WHERE id = ? AND status = ?');
            $stmt->execute([2, 'active']);
            $name = $stmt->fetchColumn();
            if (!is_string($name) || $this->everAudited('provmejl')) {
                return;
            }
            $box = 'provmejl@' . 'app.example.com';
            if ($this->putIfFree('provmejl', 2, $box, '')) {
                $this->audit('seed', 'seed', 2, 'provmejl', $box);
            }
        } catch (Throwable) {
        }
    }

    /** Sant när nyckeln redan är markerad (levererad eller permanent avvisad). */
    public function seen(string $key): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ses_inbound_seen WHERE seen_key = ?');
        $stmt->execute([$key]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** Sant när nyckeln var ny (nu markerad). Falskt när den redan fanns: dubblett. */
    public function claim(string $key): bool
    {
        $verb = $this->isMysql() ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
        $stmt = $this->pdo->prepare($verb . ' ses_inbound_seen (seen_key, seen_at) VALUES (?, ?)');
        $stmt->execute([$key, time()]);

        return $stmt->rowCount() === 1;
    }

    /** Ett mejl som inte kom in. En rad per (kund, SES-id): ett nytt fel räknar upp försöken. Bara referenser, aldrig mejlinnehåll. */
    public function recordFailure(int $tenant, string $sesId, string $s3Key, string $local, string $received, bool $spam, string $error): void
    {
        $now = date('Y-m-d H:i:s');
        $args = [$tenant, substr($sesId, 0, 128), substr($s3Key, 0, 512), substr($local, 0, 64), substr($received, 0, 40), $spam ? 1 : 0, substr($error, 0, 191), $now, $now];
        $cols = 'INSERT INTO ses_inbound_failed (tenant_id, ses_id, s3_key, local_part, received, spam, error, created_at, last_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $this->pdo->prepare($cols . ($this->isMysql()
            ? ' ON DUPLICATE KEY UPDATE attempts = attempts + 1, error = VALUES(error), last_at = VALUES(last_at)'
            : ' ON CONFLICT(tenant_id, ses_id) DO UPDATE SET attempts = attempts + 1, error = excluded.error, last_at = excluded.last_at'))->execute($args);
    }

    /**
     * Mejl som inte kommit in och inte spelats upp, för en kund.
     *
     * @return list<array{id:int, ses_id:string, s3_key:string, local_part:string, received:string, spam:int, error:string, attempts:int, created_at:string, last_at:string, resolved_at:string}>
     */
    public function failures(int $tenant, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT id, ses_id, s3_key, local_part, received, spam, error, attempts, created_at, last_at, resolved_at FROM ses_inbound_failed WHERE tenant_id = ? AND resolved_at IS NULL ORDER BY id LIMIT ' . max(1, min(200, $limit)));
        $stmt->execute([$tenant]);

        return array_map(static fn (array $r): array => self::failureRow($r), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Raden bara om den tillhör kunden. */
    public function failureById(int $tenant, int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, ses_id, s3_key, local_part, received, spam, error, attempts, created_at, last_at, resolved_at FROM ses_inbound_failed WHERE tenant_id = ? AND id = ?');
        $stmt->execute([$tenant, $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($r) ? self::failureRow($r) : null;
    }

    /** Märker mejlet som löst, av ett lyckat försök eller en uppspelning (raden ligger kvar som spår). */
    public function markResolved(int $tenant, string $sesId): void
    {
        $this->pdo->prepare('UPDATE ses_inbound_failed SET resolved_at = ? WHERE tenant_id = ? AND ses_id = ? AND resolved_at IS NULL')
            ->execute([date('Y-m-d H:i:s'), $tenant, $sesId]);
    }

    /**
     * Felet och notisens verdicts (spf, dkim, dmarc, SES From-domän) i samma kolumn, som suffixet « |ses:…». Ingen ny kolumn: felraden har
     * ingen JSON-kolumn, och verdicts är korta. Felet kapas så att suffixet alltid ryms i 191 tecken. Läses bara av splitError.
     *
     * @param array{spf:string, dkim:string, dmarc:string, from:string} $auth
     */
    public static function errorWithAuth(string $error, array $auth): string
    {
        $tag = ' |ses:spf=' . $auth['spf'] . ',dkim=' . $auth['dkim'] . ',dmarc=' . $auth['dmarc'] . ',from=' . $auth['from'];

        return mb_strcut($error, 0, 191 - strlen($tag), 'UTF-8') . $tag; // kapar på tecken, inte mitt i en UTF-8-sekvens
    }

    /**
     * Felet utan suffixet, och verdicts när raden har dem (null för rader från före sparandet, de blir overifierade vid uppspelning).
     *
     * @return array{error:string, auth:?array{spf:string, dkim:string, dmarc:string, from:string}}
     */
    public static function splitError(string $error): array
    {
        $word = 'pass|fail|neutral|temperror|none';
        if (preg_match('/ \|ses:spf=(' . $word . '),dkim=(' . $word . '),dmarc=(' . $word . '),from=([a-z0-9.-]{0,60})$/', $error, $m) !== 1) {
            return ['error' => $error, 'auth' => null];
        }

        return ['error' => substr($error, 0, strlen($error) - strlen($m[0])), 'auth' => ['spf' => $m[1], 'dkim' => $m[2], 'dmarc' => $m[3], 'from' => $m[4]]];
    }

    /** @param array<string, mixed> $r */
    private static function failureRow(array $r): array
    {
        $split = self::splitError((string) $r['error']);

        return [
            'id' => (int) $r['id'], 'ses_id' => (string) $r['ses_id'], 's3_key' => (string) $r['s3_key'], 'local_part' => (string) $r['local_part'],
            'received' => (string) $r['received'], 'spam' => (int) $r['spam'], 'error' => $split['error'], 'attempts' => (int) $r['attempts'],
            'created_at' => (string) $r['created_at'], 'last_at' => (string) $r['last_at'], 'resolved_at' => (string) ($r['resolved_at'] ?? ''),
            'auth' => $split['auth'],
        ];
    }

    /** Markörer äldre än 30 dagar. SNS slutar skicka om långt innan, och gamla meddelanden avvisas på tid. */
    public function prune(): void
    {
        $this->pdo->prepare('DELETE FROM ses_inbound_seen WHERE seen_at < ?')->execute([time() - 30 * 86400]);
    }
}
