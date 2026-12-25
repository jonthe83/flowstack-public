<?php

declare(strict_types=1);

/**
 * Migreringskörare: kör hela schemat uttryckligen (flow_migrate_* och registret i src/schema_registry.php).
 * Anropas av deploy-workflowens engångs-PHP (deploy/flow-flowstack/deploy-migrate.php.tpl) och av tester.
 * Aldrig av appens vanliga förfrågningar. Körarens egen överstyrning ($GLOBALS['_FLOW_SCHEMA_RUNNER']) gör att
 * den kör även när schema_ddl är av i appen. Idempotent, samma för alla kunder, additiv DDL.
 * Utdata har bara steg, antal och felkoder, aldrig SQL-text, värden eller hemligheter.
 */

require_once __DIR__ . '/schema_registry.php';

/**
 * @param array<string, string>|null $registry bara tester: egen lista (namn => fil) i stället för registret
 * @return array{ok: bool, driver: string, steps: int, failed: list<array{step: string, code: string}>, ms: int}
 */
function flow_schema_run(PDO $pdo, string $driver, ?array $registry = null): array
{
    $driver = $driver === 'mysql' ? 'mysql' : 'sqlite';
    $started = microtime(true);
    $prev = [$GLOBALS['_FLOW_SCHEMA_RUNNER'] ?? null, $GLOBALS['_FLOW_SCHEMA_DDL'] ?? null];
    $GLOBALS['_FLOW_SCHEMA_RUNNER'] = true;
    $GLOBALS['_FLOW_SCHEMA_DDL'] = true;
    $failed = [];
    $steps = 0;
    $note = static function (string $step, Throwable $e) use (&$failed): void {
        $code = $e instanceof PDOException && isset($e->errorInfo[1]) ? 'db' . (int) $e->errorInfo[1] : get_class($e);
        $failed[] = ['step' => $step, 'code' => preg_replace('/[^A-Za-z0-9_\\\\]/', '?', $code) ?? '?'];
    };
    try {
        $steps++;
        try {
            $GLOBALS['_FLOW_SCHEMA_MIGRATING'] = 1;
            if ($driver === 'mysql') {
                flow_migrate_mysql($pdo);
            } else {
                flow_migrate_sqlite($pdo);
            }
        } catch (Throwable $e) {
            $note('flow_migrate_' . $driver, $e);
        } finally {
            $GLOBALS['_FLOW_SCHEMA_MIGRATING'] = 0;
        }
        // Två varv: en post kan bero på en tabell som en senare post skapar. Fel räknas bara från det sista varvet.
        $entries = $registry ?? flow_schema_registry();
        for ($pass = 1; $pass <= 2; $pass++) {
            $failed = array_values(array_filter($failed, static fn (array $f): bool => $f['step'] === 'flow_migrate_' . $driver));
            foreach ($entries as $fn => $file) {
                if ($pass === 1) {
                    $steps++;
                }
                try {
                    if (!function_exists($fn) && $file !== '' && is_file($file)) {
                        require_once $file;
                    }
                    if (!function_exists($fn)) {
                        throw new RuntimeException('saknas');
                    }
                    $fn($pdo, $driver);
                } catch (Throwable $e) {
                    $note($fn, $e);
                }
            }
        }
        // Stämpeln skrivs bara efter helt lyckad körning, medan körarens flagga gäller (flow_schema_ddl_allowed).
        if ($failed === []) {
            flow_pdo_schema_mark($driver);
            try {
                if (flow_tenant_columns_probe($pdo, $driver)) {
                    flow_tenant_columns_ok_file($pdo, $driver, true);
                }
            } catch (Throwable) {
                // Cachefilen är bara en genväg; körningen är redan lyckad.
            }
        }
    } finally {
        foreach (['_FLOW_SCHEMA_RUNNER', '_FLOW_SCHEMA_DDL'] as $i => $key) {
            if ($prev[$i] === null) {
                unset($GLOBALS[$key]);
            } else {
                $GLOBALS[$key] = $prev[$i];
            }
        }
    }

    return [
        'ok' => $failed === [],
        'driver' => $driver,
        'steps' => $steps,
        'failed' => $failed,
        'ms' => (int) round((microtime(true) - $started) * 1000),
    ];
}
