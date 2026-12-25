<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/ai_flag.php';
require_once __DIR__ . '/AiCatalog.php';

/** Intern: får en transaktion att rullas tillbaka utan att räknas som ett fel. */
final class AiTxAbort extends RuntimeException
{
}

/**
 * All SQL för AI-medarbetaren. Varje fråga börjar med tenant_id = ? från flow_tenant_param(), aldrig från indata,
 * och alla värden är bundna parametrar. Är flaggan (flow_ai_enabled) av händer ingenting: ingen ensure, ingen fråga.
 * Läsningar ger förvalet (allt av, tak 0) när raden saknas eller något går fel, så ett fel stänger hellre än öppnar.
 * Inget raderas. Ingen kod här skickar något utåt.
 */
final class AiRepository
{
    private bool $ensured = false;

    public function __construct(private PDO $pdo)
    {
    }

    private function tenant(): int
    {
        return flow_tenant_param();
    }

    private function on(): bool
    {
        return flow_ai_enabled($this->tenant());
    }

    private function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    }

    /** Skapar tabellerna när flaggan är på och appen får (flow_schema_ddl_allowed). Deployens schema_runner gör annars jobbet. */
    private function ensure(): void
    {
        if ($this->ensured || !$this->on()) {
            return;
        }
        if (function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()) {
            flow_ensure_ai_tables($this->pdo, $this->driver());
        }
        $this->ensured = true;
    }

    /** ON DUPLICATE KEY / ON CONFLICT för kolumnerna i $cols (aldrig tenant_id). @param list<string> $cols @param list<string> $keys */
    private function upsertTail(array $keys, array $cols): string
    {
        if ($this->driver() === 'mysql') {
            return ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => $c . ' = VALUES(' . $c . ')', $cols));
        }

        return ' ON CONFLICT(' . implode(', ', $keys) . ') DO UPDATE SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = excluded.' . $c, $cols));
    }

    /**
     * Allt eller inget: $fn körs i en transaktion. Ger $fn något annat än true, eller kastas något, rullas allt tillbaka
     * och svaret är false. ensure() körs före transaktionen, eftersom DDL hoppas över under en pågående transaktion och
     * MySQL gör implicit commit vid DDL. Nästlade anrop delar den yttersta transaktionen (flow_pdo_transaction).
     * shortcut: en nästlad transaktion som avbryts kan inte ensam rulla tillbaka sin del, bara den yttersta; routen anropar
     * bara på yttersta nivån.
     *
     * @param callable(): bool $fn
     */
    public function transaction(callable $fn): bool
    {
        if (!$this->on()) {
            return false;
        }
        try {
            $this->ensure();

            return flow_pdo_transaction($this->pdo, static function () use ($fn): bool {
                if ($fn() !== true) {
                    throw new AiTxAbort();
                }

                return true;
            }) === true;
        } catch (AiTxAbort) {
            return false;
        } catch (Throwable $e) {
            error_log('ai: ' . substr($e->getMessage(), 0, 200));

            return false;
        }
    }

    /**
     * Skriver med upsert och kastar vid fel (för transaktioner). $cols är kolumnnamn ur en whitelist i anroparen (aldrig indata).
     *
     * @param list<string> $keys unika nyckeln efter tenant_id, med tenant_id först
     * @param array<string, int|string|null> $cols
     */
    private function writeOrThrow(string $table, array $keys, array $cols): void
    {
        $this->ensure();
        $names = array_keys($cols);
        $this->pdo->prepare(
            'INSERT INTO ' . $table . ' (tenant_id, ' . implode(', ', $names) . ') VALUES (?, ' . implode(', ', array_fill(0, count($names), '?')) . ')'
            . $this->upsertTail($keys, array_values(array_diff($names, $keys)))
        )->execute(array_merge([$this->tenant()], array_values($cols)));
    }

    /**
     * Skriver med upsert. Ger false utan flagga eller vid fel.
     *
     * @param list<string> $keys unika nyckeln efter tenant_id, med tenant_id först
     * @param array<string, int|string|null> $cols
     */
    private function write(string $table, array $keys, array $cols): bool
    {
        if (!$this->on()) {
            return false;
        }
        try {
            $this->writeOrThrow($table, $keys, $cols);

            return true;
        } catch (Throwable $e) {
            error_log('ai: ' . substr($e->getMessage(), 0, 200));

            return false;
        }
    }

    /** @return array{enabled: bool, account_active: bool, paused: bool, paused_at: ?string, paused_by: string} */
    public function settings(): array
    {
        $out = ['enabled' => false, 'account_active' => false, 'paused' => false, 'paused_at' => null, 'paused_by' => ''];
        if (!$this->on()) {
            return $out;
        }
        try {
            $st = $this->pdo->prepare('SELECT enabled, account_active, paused, paused_at, paused_by FROM ai_settings WHERE tenant_id = ?');
            $st->execute([$this->tenant()]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return $out;
        }
        if (!is_array($r)) {
            return $out;
        }

        return [
            'enabled' => (int) $r['enabled'] === 1,
            'account_active' => (int) $r['account_active'] === 1,
            'paused' => (int) $r['paused'] === 1,
            'paused_at' => $r['paused_at'] === null ? null : (string) $r['paused_at'],
            'paused_by' => (string) $r['paused_by'],
        ];
    }

    /** Hela företaget på/av, AI-kontot på/av. Bara de nycklar som anges ändras. @param array{enabled?: bool, account_active?: bool} $f */
    public function saveSettings(array $f, string $actor): bool
    {
        $cols = [];
        foreach (['enabled', 'account_active'] as $k) {
            if (isset($f[$k])) {
                $cols[$k] = $f[$k] ? 1 : 0;
            }
        }

        return $cols !== [] && $this->write('ai_settings', ['tenant_id'], $cols + ['updated_at' => flow_now(), 'updated_by' => mb_substr($actor, 0, 191)]);
    }

    /** Nödstopp på eller av för hela tenanten. */
    public function setPaused(bool $paused, string $actor): bool
    {
        $actor = mb_substr($actor, 0, 191);

        return $this->write('ai_settings', ['tenant_id'], [
            'paused' => $paused ? 1 : 0,
            'paused_at' => $paused ? flow_now() : null,
            'paused_by' => $paused ? $actor : '',
            'updated_at' => flow_now(),
            'updated_by' => $actor,
        ]);
    }

    /** @return array<string, array{enabled: bool, cap_ore: int}> alla appar, saknad rad = av och tak 0 */
    public function appSettings(): array
    {
        $out = array_map(static fn (): array => ['enabled' => false, 'cap_ore' => 0], AiCatalog::APPS);
        if (!$this->on()) {
            return $out;
        }
        try {
            $st = $this->pdo->prepare('SELECT app, enabled, cap_ore FROM ai_app_settings WHERE tenant_id = ?');
            $st->execute([$this->tenant()]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return $out;
        }
        foreach ($rows as $r) {
            if (AiCatalog::isApp((string) $r['app'])) {
                $out[(string) $r['app']] = ['enabled' => (int) $r['enabled'] === 1, 'cap_ore' => max(0, (int) $r['cap_ore'])];
            }
        }

        return $out;
    }

    /** På/av och tak (ören) för en app. Okänd app sparas aldrig. Båda måste anges: formuläret skickar båda. */
    public function saveApp(string $app, bool $enabled, int $capOre): bool
    {
        if (!AiCatalog::isApp($app) || $capOre < 0) {
            return false;
        }

        return $this->write('ai_app_settings', ['tenant_id', 'app'], ['app' => $app, 'enabled' => $enabled ? 1 : 0, 'cap_ore' => $capOre, 'updated_at' => flow_now()]);
    }

    /** @return array<string, bool> nyckel => beviljad. Bara nycklar ur katalogen som inte är låsta. */
    public function permissions(): array
    {
        $out = [];
        if (!$this->on()) {
            return $out;
        }
        try {
            $st = $this->pdo->prepare('SELECT perm_key, granted FROM ai_permissions WHERE tenant_id = ?');
            $st->execute([$this->tenant()]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return $out;
        }
        foreach ($rows as $r) {
            if (AiCatalog::isPermKey((string) $r['perm_key'])) {
                $out[(string) $r['perm_key']] = (int) $r['granted'] === 1;
            }
        }

        return $out;
    }

    /** Sparar rättigheter allt eller inget (en transaktion): alla katalognycklar får ett värde (saknad i $granted = av). Låsta och okända nycklar ignoreras. @param array<string, mixed> $granted */
    public function savePermissions(array $granted): bool
    {
        return $this->transaction(function () use ($granted): bool {
            foreach (array_keys(AiCatalog::PERMS) as $key) {
                if (AiCatalog::isPermKey($key)) {
                    $this->writeOrThrow('ai_permissions', ['tenant_id', 'perm_key'], ['perm_key' => $key, 'granted' => ($granted[$key] ?? false) ? 1 : 0, 'updated_at' => flow_now()]);
                }
            }

            return true;
        });
    }

    /** Förbrukade ören för en app och period (YYYY-MM). */
    public function used(string $app, string $period): int
    {
        return $this->usageAll($period)[$app]['cost_ore'] ?? 0;
    }

    /** @return array<string, array{cost_ore: int, calls: int}> */
    public function usageAll(string $period): array
    {
        $out = [];
        if (!$this->on()) {
            return $out;
        }
        try {
            $st = $this->pdo->prepare('SELECT app, cost_ore, calls FROM ai_usage WHERE tenant_id = ? AND period = ?');
            $st->execute([$this->tenant(), $period]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['app']] = ['cost_ore' => (int) $r['cost_ore'], 'calls' => (int) $r['calls']];
            }
        } catch (Throwable) {
            return [];
        }

        return $out;
    }

    /**
     * Bokar kostnaden villkorligt och atomärt. Första satsen säkrar raden (ändrar inget), andra är en enda UPDATE som bara
     * träffar när appens tak (> 0) rymmer förbrukningen plus kostnaden. Bokad förbrukning blir därför aldrig större än taket,
     * även vid samtidiga anrop. Landar kostnaden exakt på taket går den igenom.
     * 'ok' = bokat, 'tak' = rymdes inte (eller tak 0 eller saknad inställning), 'fel' = ogiltigt, flagga av eller databasfel.
     * mysql: rowCount() är 1 när raden träffas, eftersom calls ökar varje gång (annars räknas oförändrade rader som 0).
     * Obs: MySQL-varianten körs bara av nattens MySQL-körning, inte av sqlite-harnessen.
     *
     * @return 'ok'|'tak'|'fel'
     */
    public function bookUsage(string $app, string $period, int $costOre): string
    {
        if (!AiCatalog::isApp($app) || preg_match('/^\d{4}-\d{2}$/', $period) !== 1 || $costOre < 0 || !$this->on()) {
            return 'fel';
        }
        try {
            $this->ensure();
            $t = $this->tenant();
            $tail = $this->driver() === 'mysql' ? ' ON DUPLICATE KEY UPDATE calls = calls' : ' ON CONFLICT(tenant_id, app, period) DO NOTHING';
            $ensureRow = 'INSERT INTO ai_usage (tenant_id, app, period, cost_ore, calls) VALUES (?, ?, ?, 0, 0)' . $tail;
            $this->pdo->prepare($ensureRow)->execute([$t, $app, $period]);
            $st = $this->pdo->prepare(
                'UPDATE ai_usage SET cost_ore = cost_ore + ?, calls = calls + 1 WHERE tenant_id = ? AND app = ? AND period = ?'
                . ' AND EXISTS (SELECT 1 FROM ai_app_settings s WHERE s.tenant_id = ? AND s.app = ? AND s.cap_ore > 0 AND s.cap_ore >= ai_usage.cost_ore + ?)'
            );
            $st->execute([$costOre, $t, $app, $period, $t, $app, $costOre]);

            return $st->rowCount() === 1 ? 'ok' : 'tak';
        } catch (Throwable $e) {
            error_log('ai: ' . substr($e->getMessage(), 0, 200));

            return 'fel';
        }
    }

    /** En loggrad. Sammanfattningen kortas till 190 tecken. Ska aldrig innehålla kunddata (bara neutrala texter och id). */
    public function log(string $app, string $kind, string $summary, string $refKind, string $refId, string $actor): bool
    {
        if (!in_array($kind, AiCatalog::LOG_KINDS, true) || ($app !== '' && !AiCatalog::isApp($app)) || !$this->on()) {
            return false;
        }
        try {
            $this->ensure();
            $this->pdo->prepare('INSERT INTO ai_log (tenant_id, created_at, app, kind, summary, ref_kind, ref_id, actor) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->tenant(), flow_now(), $app, $kind, mb_substr($summary, 0, 190), mb_substr($refKind, 0, 16), mb_substr($refId, 0, 64), mb_substr($actor, 0, 191)]);

            return true;
        } catch (Throwable $e) {
            error_log('ai: ' . substr($e->getMessage(), 0, 200));

            return false;
        }
    }

    /**
     * Högst en tak-rad per app och period (nekade anrop kan komma tätt). Neutral text, inga id.
     * shortcut: kontroll och insert är två satser, så ett race kan ge två rader (kosmetiskt).
     */
    public function logTakOnce(string $app, string $period, string $summary): bool
    {
        if (!AiCatalog::isApp($app) || preg_match('/^\d{4}-\d{2}$/', $period) !== 1 || !$this->on()) {
            return false;
        }
        try {
            $this->ensure();
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM ai_log WHERE tenant_id = ? AND app = ? AND kind = 'tak' AND created_at >= ?");
            $st->execute([$this->tenant(), $app, $period . '-01 00:00:00']);
            if ((int) $st->fetchColumn() > 0) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return $this->log($app, 'tak', $summary, '', '', 'AI');
    }

    /** @return list<array<string, mixed>> nyast först. $kind tom = alla. */
    public function logList(string $kind = '', int $limit = 50, int $offset = 0): array
    {
        if (!$this->on() || ($kind !== '' && !in_array($kind, AiCatalog::LOG_KINDS, true))) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        try {
            // $limit och $offset är heltal efter max/min ovan, därför %d (PDO binder LIMIT som sträng i mysql).
            if ($kind === '') {
                $st = $this->pdo->prepare(sprintf('SELECT id, created_at, app, kind, summary, ref_kind, ref_id, actor FROM ai_log WHERE tenant_id = ? ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $limit, $offset));
                $st->execute([$this->tenant()]);
            } else {
                $st = $this->pdo->prepare(sprintf('SELECT id, created_at, app, kind, summary, ref_kind, ref_id, actor FROM ai_log WHERE tenant_id = ? AND kind = ? ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $limit, $offset));
                $st->execute([$this->tenant(), $kind]);
            }

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Lägger ett utkast i kön (status «vantar»). Ger nya id:t eller 0 vid ogiltig indata, flagga av eller fel.
     * Texten är kunddata och lagras bara här, tenant-avgränsad. Den får aldrig skrivas till loggen. Inget skickas utåt.
     */
    public function draftAdd(string $app, string $kind, string $title, string $subtitle, string $body, string $why, string $refKind, string $refId): int
    {
        if (!AiCatalog::isApp($app) || !AiCatalog::isDraftKind($kind) || preg_match('/^[a-z_]{0,16}$/', $refKind) !== 1 || preg_match('/^[A-Za-z0-9_-]{0,64}$/', $refId) !== 1 || !$this->on()) {
            return 0;
        }
        try {
            $this->ensure();
            $this->pdo->prepare(
                'INSERT INTO ai_drafts (tenant_id, created_at, app, kind, title, subtitle, body, why, ref_kind, ref_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$this->tenant(), flow_now(), $app, $kind, mb_substr($title, 0, 190), mb_substr($subtitle, 0, 190), mb_substr($body, 0, 20000), mb_substr($why, 0, 255), $refKind, $refId, 'vantar']);

            return (int) $this->pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('ai: ' . substr($e->getMessage(), 0, 200));

            return 0;
        }
    }

    /**
     * Väntande utkast, äldst först. $kind tom = alla typer. shortcut: högst $limit (max 200) rader, ingen paginering;
     * lägg till sidor när en kö kan bli längre än så.
     *
     * @return list<array<string, mixed>>
     */
    public function draftList(string $kind = '', int $limit = 50): array
    {
        if (!$this->on() || ($kind !== '' && !AiCatalog::isDraftKind($kind))) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        try {
            // $limit är ett heltal efter max/min ovan, därför %d (PDO binder LIMIT som sträng i mysql).
            if ($kind === '') {
                $st = $this->pdo->prepare(sprintf("SELECT id, created_at, app, kind, title, subtitle, body, why, ref_kind, ref_id, status, decided_at, decided_by FROM ai_drafts WHERE tenant_id = ? AND status = 'vantar' ORDER BY id ASC LIMIT %d", $limit));
                $st->execute([$this->tenant()]);
            } else {
                $st = $this->pdo->prepare(sprintf("SELECT id, created_at, app, kind, title, subtitle, body, why, ref_kind, ref_id, status, decided_at, decided_by FROM ai_drafts WHERE tenant_id = ? AND status = 'vantar' AND kind = ? ORDER BY id ASC LIMIT %d", $limit));
                $st->execute([$this->tenant(), $kind]);
            }

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, int> antal väntande per typ (bara typer som finns) */
    public function draftCount(): array
    {
        $out = [];
        if (!$this->on()) {
            return $out;
        }
        try {
            $st = $this->pdo->prepare("SELECT kind, COUNT(*) AS n FROM ai_drafts WHERE tenant_id = ? AND status = 'vantar' GROUP BY kind");
            $st->execute([$this->tenant()]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (AiCatalog::isDraftKind((string) $r['kind'])) {
                    $out[(string) $r['kind']] = (int) $r['n'];
                }
            }
        } catch (Throwable) {
            return [];
        }

        return $out;
    }

    /** Ett utkast (vilken status som helst) för den här tenanten. Annan tenants id ger null. @return array<string, mixed>|null */
    public function draftFind(int $id): ?array
    {
        if ($id < 1 || !$this->on()) {
            return null;
        }
        try {
            $st = $this->pdo->prepare('SELECT id, created_at, app, kind, title, subtitle, body, why, ref_kind, ref_id, status, decided_at, decided_by FROM ai_drafts WHERE tenant_id = ? AND id = ?');
            $st->execute([$this->tenant(), $id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);

            return is_array($r) ? $r : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Beslutet: en atomär övergång från «vantar». Bara ett av flera samtidiga anrop får rowCount 1; övriga (och annan tenants
     * id) ger false utan att något ändras. Kastar vid databasfel, så att anroparens transaktion rullas tillbaka.
     *
     * @param 'godkand'|'avvisad' $status
     */
    public function draftDecide(int $id, string $status, string $actor): bool
    {
        if ($id < 1 || !in_array($status, ['godkand', 'avvisad'], true) || !$this->on()) {
            return false;
        }
        $this->ensure();
        $st = $this->pdo->prepare("UPDATE ai_drafts SET status = ?, decided_at = ?, decided_by = ? WHERE tenant_id = ? AND id = ? AND status = 'vantar'");
        $st->execute([$status, flow_now(), mb_substr($actor, 0, 191), $this->tenant(), $id]);

        return $st->rowCount() === 1;
    }
}
