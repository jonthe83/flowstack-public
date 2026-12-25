<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda stället som läser och skriver tabellerna people, companies och tenant_settings.
 * SQLite och MySQL. Varje rad bär tenant_id (flow är 1) så fas 4 slipper röra dem.
 * Skalära värden, ingen JSON. Inget utskick.
 */
final class FlowTenantConfigRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Idempotent. Anropas av flow_ensure_tenant_config() i src/db.php. */
    public function ensure(): void
    {
        if ($this->isMysql()) {
            $tail = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci';
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS people (
                    tenant_id INT NOT NULL,
                    id VARCHAR(64) NOT NULL,
                    email VARCHAR(191) NOT NULL DEFAULT \'\',
                    name VARCHAR(191) NOT NULL DEFAULT \'\',
                    company VARCHAR(32) NOT NULL DEFAULT \'\',
                    job VARCHAR(32) NOT NULL DEFAULT \'\',
                    username VARCHAR(64) NOT NULL DEFAULT \'\',
                    aliases VARCHAR(255) NOT NULL DEFAULT \'\',
                    sort_order INT NOT NULL DEFAULT 0,
                    PRIMARY KEY (tenant_id, id)
                )' . $tail
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS companies (
                    tenant_id INT NOT NULL,
                    id VARCHAR(32) NOT NULL,
                    field_name VARCHAR(64) NOT NULL,
                    field_value VARCHAR(512) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (tenant_id, id, field_name)
                )' . $tail
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS tenant_settings (
                    tenant_id INT NOT NULL,
                    k VARCHAR(64) NOT NULL,
                    v VARCHAR(512) NOT NULL DEFAULT \'\',
                    PRIMARY KEY (tenant_id, k)
                )' . $tail
            );

            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS people (
                tenant_id INTEGER NOT NULL,
                id TEXT NOT NULL,
                email TEXT NOT NULL DEFAULT \'\',
                name TEXT NOT NULL DEFAULT \'\',
                company TEXT NOT NULL DEFAULT \'\',
                job TEXT NOT NULL DEFAULT \'\',
                username TEXT NOT NULL DEFAULT \'\',
                aliases TEXT NOT NULL DEFAULT \'\',
                sort_order INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, id)
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS companies (
                tenant_id INTEGER NOT NULL,
                id TEXT NOT NULL,
                field_name TEXT NOT NULL,
                field_value TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, id, field_name)
            )'
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS tenant_settings (
                tenant_id INTEGER NOT NULL,
                k TEXT NOT NULL,
                v TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY (tenant_id, k)
            )'
        );
    }

    /**
     * Ersätter tenantens rader med värdena. En transaktion: antingen allt eller inget.
     * Körs när config_hash saknas eller skiljer sig från config. Ingen JSON.
     *
     * @param list<array{id:string,email:string,name:string,company:string,job:string,username:string,aliases:string}> $people
     * @param array<string, array<string, string>> $companies bolag => fält => värde
     * @param array<string, string> $settings
     */
    public function replace(int $tenant, array $people, array $companies, array $settings): void
    {
        // Vanlig INSERT: ett fel (för långt värde, dubblett-id) rullar tillbaka allt och config gäller.
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM people WHERE tenant_id = ?')->execute([$tenant]);
            $this->pdo->prepare('DELETE FROM companies WHERE tenant_id = ?')->execute([$tenant]);
            // mfa_policy och admin_person_ids sätts på sidan Användare och feature.* av plattformsadmin (src/platform_admin.php): inga av dem finns i config, speglingen får inte radera dem.
            // Efter övergången till kontoroller (admin_roles_unified = 1, sätts av user.role) är shared_login_emails kontots egen roll: config får inte skriva över den.
            $keepShared = $this->settingValue($tenant, 'admin_roles_unified') === '1';
            $this->pdo->prepare('DELETE FROM tenant_settings WHERE tenant_id = ? AND k NOT IN (?, ?, ?, ?) AND k NOT LIKE ?')->execute([$tenant, 'mfa_policy', 'admin_person_ids', 'admin_roles_unified', $keepShared ? 'shared_login_emails' : 'mfa_policy', 'feature.%']);
            $st = $this->pdo->prepare('INSERT INTO people (tenant_id, id, email, name, company, job, username, aliases, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($people as $order => $p) {
                $st->execute([$tenant, $p['id'], $p['email'], $p['name'], $p['company'], $p['job'], $p['username'], $p['aliases'], $order]);
            }
            $st = $this->pdo->prepare('INSERT INTO companies (tenant_id, id, field_name, field_value) VALUES (?, ?, ?, ?)');
            foreach ($companies as $id => $fields) {
                foreach ($fields as $name => $value) {
                    $st->execute([$tenant, (string) $id, (string) $name, $value]);
                }
            }
            $st = $this->pdo->prepare('INSERT INTO tenant_settings (tenant_id, k, v) VALUES (?, ?, ?)');
            foreach ($settings as $key => $value) {
                if (str_starts_with((string) $key, 'feature.')) {
                    continue; // config får inte skriva kundanpassningar
                }
                if ($key === 'admin_roles_unified' || ($keepShared && $key === 'shared_login_emails')) {
                    continue; // kontorollerna ägs av Användare, inte av config
                }
                $st->execute([$tenant, (string) $key, $value]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lägger en adress sist i kundens egen shared_login_emails (admin i kunden), en rad i tenant_settings. Övriga rader,
     * people och companies rörs inte. Körs i anroparens transaktion (PDO:n är transaktionens). Adressen finns redan: ingen ändring.
     * $onlyIfEmpty: bara när kundens egen lista saknas eller är tom efter trim (config-reserven räknas inte).
     *
     * @return 'added'|'present'|'skipped'|'full'|'invalid' invalid: adressen skulle delas fel av den kommaseparerade listan (komma, citattecken), inget skrivs. full: värdet skulle bli för långt (kolumnen är 512 tecken), inget skrivs
     */
    public function addSharedLoginEmail(int $tenant, string $email, bool $onlyIfEmpty): string
    {
        $email = strtolower(trim($email));
        if (str_contains($email, ',') || str_contains($email, '"') || flow_shared_login_emails_clean(explode(',', $email)) !== [$email]) {
            return 'invalid';
        }
        // MySQL: radlås så två samtidiga inbjudningar inte skriver över varandra. SQLite (testharnessen) har inget FOR UPDATE.
        $st = $this->pdo->prepare($this->isMysql() ? 'SELECT v FROM tenant_settings WHERE tenant_id = ? AND k = ? FOR UPDATE' : 'SELECT v FROM tenant_settings WHERE tenant_id = ? AND k = ?');
        $st->execute([$tenant, 'shared_login_emails']);
        $row = $st->fetchColumn();
        $st->closeCursor();
        $list = array_values(array_filter(array_map(static fn (string $x): string => strtolower(trim($x)), explode(',', $row === false ? '' : (string) $row)), static fn (string $x): bool => $x !== ''));
        if ($onlyIfEmpty && $list !== []) {
            return 'skipped';
        }
        if (in_array($email, $list, true)) {
            return 'present';
        }
        $value = implode(',', [...$list, $email]);
        if (strlen($value) > 512) {
            return 'full';
        }
        if ($row === false) {
            $this->pdo->prepare('INSERT INTO tenant_settings (tenant_id, k, v) VALUES (?, ?, ?)')->execute([$tenant, 'shared_login_emails', $value]);
        } else {
            $this->pdo->prepare('UPDATE tenant_settings SET v = ? WHERE tenant_id = ? AND k = ?')->execute([$value, $tenant, 'shared_login_emails']);
        }

        return 'added';
    }

    /**
     * En inställning för just den tenanten (inte config-cachen, som bara gäller förfrågans tenant). Null när raden saknas.
     * $lock: radlås på MySQL, för läs-ändra-skriv i anroparens transaktion. Kastar när läsningen misslyckas.
     */
    public function settingValue(int $tenant, string $key, bool $lock = false): ?string
    {
        $st = $this->pdo->prepare('SELECT v FROM tenant_settings WHERE tenant_id = ? AND k = ?' . ($lock && $this->isMysql() ? ' FOR UPDATE' : ''));
        $st->execute([$tenant, $key]);
        $v = $st->fetchColumn();
        $st->closeCursor();

        return $v === false ? null : (string) $v;
    }

    /** Sparar en inställning (ersätter raden). Körs i anroparens transaktion om det finns en. */
    public function putSetting(int $tenant, string $key, string $value): void
    {
        $st = $this->pdo->prepare('UPDATE tenant_settings SET v = ? WHERE tenant_id = ? AND k = ?');
        $st->execute([$value, $tenant, $key]);
        if ($st->rowCount() === 0 && $this->settingValue($tenant, $key) === null) {
            $this->pdo->prepare('INSERT INTO tenant_settings (tenant_id, k, v) VALUES (?, ?, ?)')->execute([$tenant, $key, $value]);
        }
    }

    /**
     * @return array{people: list<array<string, string>>, companies: array<string, array<string, string>>, settings: array<string, string>}
     */
    public function read(int $tenant): array
    {
        $st = $this->pdo->prepare('SELECT id, email, name, company, job, username, aliases FROM people WHERE tenant_id = ? ORDER BY sort_order, id LIMIT 500');
        $st->execute([$tenant]);
        $people = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $people[] = array_map('strval', $row);
        }
        $st = $this->pdo->prepare('SELECT id, field_name, field_value FROM companies WHERE tenant_id = ? ORDER BY id, field_name LIMIT 2000');
        $st->execute([$tenant]);
        $companies = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $companies[(string) $row['id']][(string) $row['field_name']] = (string) $row['field_value'];
        }
        $st = $this->pdo->prepare('SELECT k, v FROM tenant_settings WHERE tenant_id = ? LIMIT 100');
        $st->execute([$tenant]);
        $settings = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[(string) $row['k']] = (string) $row['v'];
        }

        return ['people' => $people, 'companies' => $companies, 'settings' => $settings];
    }
}
