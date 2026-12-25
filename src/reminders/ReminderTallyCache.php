<?php

declare(strict_types=1);

/**
 * Förräknad räknare för påminnelser (KOM-117). Ingen DDL.
 *
 * Skrivning av en påminnelse anropar flow_reminders_count_cache_forget(). Istället för att
 * bara tömma filcachen minns vi vilka räknarposter som fanns och räknar om dem en gång
 * efter requesten (shutdown), så att nästa sidladdning får träff utan ny SUM-fråga.
 * Filen skrivs atomärt så att samtidiga processer aldrig läser en halv fil.
 */
final class ReminderTallyCache
{
    private const MAX_SPECS = 8;

    /** @var array<string, array{pdo:PDO,specs:list<array<string,mixed>>}> */
    private static array $pending = [];
    private static bool $registered = false;

    /** Atomär skrivning till delad filcache. */
    public static function writeFile(string $file, string $json): bool
    {
        $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json) === false) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** Bygger specen som sparas med varje räknarpost. @param array<string,mixed> $tag */
    public static function spec(string $company, string $who, array $tag, string $today): array
    {
        return ['company' => $company, 'who' => $who, 'tag' => $tag, 'today' => $today];
    }

    /** Anropas först i forget($pdo): köar omräkning av de poster som fanns. */
    public static function queueRefresh(PDO $pdo, string $scope): void
    {
        if (flow_reminders_count_cache_ttl() <= 0) {
            return;
        }
        $specs = self::$pending[$scope]['specs'] ?? [];
        foreach (flow_reminders_count_cache_bag($scope) as $row) {
            $spec = $row['spec'] ?? null;
            if (is_array($spec) && isset($spec['company'], $spec['today'])) {
                $specs[hash('sha1', json_encode($spec))] = $spec;
            }
        }
        self::$pending[$scope] = ['pdo' => $pdo, 'specs' => array_slice($specs, 0, self::MAX_SPECS)];
        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** Räknar om köade poster en gång och sparar dem i cachen. */
    public static function flush(): void
    {
        $pending = self::$pending;
        self::$pending = [];
        foreach ($pending as $item) {
            try {
                $store = flow_store();
            } catch (Throwable) {
                // cachen är en optimering, ett fel här får inte stoppa requesten (shutdown-funktion)
                continue;
            }
            if (!$store instanceof FlowPdoStore || $store->pdo() !== $item['pdo']) {
                continue;
            }
            foreach ($item['specs'] as $spec) {
                try {
                    $today = (new DateTimeImmutable('today', new DateTimeZone(date_default_timezone_get())))->format('Y-m-d');
                    if ((string) $spec['today'] !== $today) {
                        continue; // gammal dag, räknas vid nästa sidladdning
                    }
                    flow_reminders_sql_tally(
                        $store,
                        (string) $spec['company'],
                        (string) ($spec['who'] ?? ''),
                        'today',
                        is_array($spec['tag'] ?? null) ? $spec['tag'] : [],
                        $today
                    );
                } catch (Throwable) {
                    // cachen är en optimering, ett fel här får inte stoppa requesten
                }
            }
        }
    }
}
