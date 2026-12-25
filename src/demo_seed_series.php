<?php

declare(strict_types=1);

/**
 * Samma påhittade serie som tools/demo_seed.php och den öppna demon (src/demo_data.php).
 * @example.test och nummer i serien 070-174 06 xx. Neutrala orter (Uppsala, Västerås), inga bolag, jobbtyper flytt och packning
 * som flow_job_config_default() i src/job_types.php. Inga produkter, inga ordrar och inga utskick.
 * Anroparen har redan valt databas. Funktionen tömmer inget.
 */

function flow_demo_seed_clear_files(string $data, bool $sqlite): void
{
    $names = [
        'store.json',
        'demo-send.log',
        'calendar-log.json',
        'kontakter-dedupe.log',
        'inkorg/threads.json',
        'inkorg/messages.json',
        'inkorg/contacts.json',
        'notiser/mallar.json',
    ];
    if ($sqlite) {
        array_unshift($names, 'app.sqlite', 'app.sqlite-wal', 'app.sqlite-shm');
    }
    foreach ($names as $name) {
        $path = rtrim(str_replace('\\', '/', $data), '/') . '/' . $name;
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/**
 * $synthetic: false hoppar över den syntetiska inläsningen (tools/synthetic_load.php). Används av testen som vill se
 * seedens egna rader.
 */
function flow_demo_seed_series(string $data, bool $synthetic = true): int
{
    $root = dirname(__DIR__);
    if (!function_exists('flow_kontakt_create_unmerged')) {
        require_once $root . '/src/inkorg_contact_create.php';
    }
    $fails = 0;
    $step = static function (string $label, callable $fn) use (&$fails): void {
        try {
            $fn();
            echo "OK  {$label}\n";
        } catch (Throwable $e) {
            $fails++;
            echo "FAIL {$label}: " . $e->getMessage() . "\n";
        }
    };

    $store = flow_store();
    $tomorrow = (new DateTimeImmutable('tomorrow 10:00'))->format('Y-m-d H:i:s');
    $due = (new DateTimeImmutable('today 09:00'))->format('Y-m-d H:i:s');

    $step('kontakt nora', static function (): void {
        $row = flow_kontakt_create_unmerged([
            'name' => 'Nora Exempel',
            'email' => 'nora.exempel@example.test',
            'phone' => '070-174 0618',
            'street' => 'Exempelgatan 1',
            'postal_code' => '75330',
            'city' => 'Uppsala',
            'source' => 'demo',
        ]);
        if (!is_array($row)) {
            throw new RuntimeException('kontakt skapades inte');
        }
    });

    $step('kontakt lars', static function (): void {
        $row = flow_kontakt_create_unmerged([
            'name' => 'Lars Provkund',
            'email' => 'lars.provkund@example.test',
            'phone' => '0701740619',
            'street' => 'Provgatan 4',
            'postal_code' => '72213',
            'city' => 'Västerås',
            'source' => 'demo',
        ]);
        if (!is_array($row)) {
            throw new RuntimeException('kontakt skapades inte');
        }
    });

    $reminderId = 0;
    $step('påminnelse', static function () use ($store, $due, &$reminderId): void {
        $row = flow_create_reminder($store, 'Nora Exempel – Flytt', $due, 'Vill ha flytthjälp. Påhittad demo.', null, [
            'customer' => 'Nora Exempel',
            'email' => 'nora.exempel@example.test',
            'phone' => '070-174 0618',
            'address' => 'Exempelgatan 1, 753 30 Uppsala',
            'postal' => '75330',
            'ort' => 'Uppsala',
            'assignees' => ['Demo Säljare'],
            'lookup' => false,
        ]);
        $reminderId = (int) ($row['id'] ?? 0);
        if ($reminderId <= 0) {
            throw new RuntimeException('påminnelse saknar id');
        }
    });

    $step('påminnelse två', static function () use ($store): void {
        flow_create_reminder($store, 'Lars Provkund – Packning', null, 'Vill ha hjälp med packning. Påhittad demo.', null, [
            'customer' => 'Lars Provkund',
            'email' => 'lars.provkund@example.test',
            'phone' => '0701740619',
            'address' => 'Provgatan 4, 722 13 Västerås',
            'postal' => '72213',
            'ort' => 'Västerås',
            'assignees' => ['Demo Säljare 2'],
            'lookup' => false,
        ]);
    });

    $step('bokning', static function () use ($store, $tomorrow, $reminderId): void {
        flow_create_booking($store, 'Nora Exempel', ['Demo Saljare'], $tomorrow, null, 'flytt', [
            'address' => 'Exempelgatan 1, 753 30 Uppsala',
            'phone' => '070-174 0618',
            'email' => 'nora.exempel@example.test',
            'reminder_id' => $reminderId,
            'lookup' => false,
        ], false);
    });

    $step('inkorg', static function (): void {
        $res = flow_inkorg_ingest([
            'message_id' => 'demo-nora@example.test',
            'from' => 'nora.exempel@example.test',
            'from_name' => 'Nora Exempel',
            'to' => 'demo.saljare@example.test',
            'subject' => 'Offert på flytthjälp',
            'body_text' => "Hej\n\nVi ska flytta från Exempelgatan 1 i Uppsala och vill ha en offert. Detta är påhittat.\n",
            'source' => 'demo',
            'test' => true,
            'thread_key' => 'demo-nora',
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string) ($res['error'] ?? 'inkorg'));
        }
    });

    $step('inkorg 2', static function (): void {
        $res = flow_inkorg_ingest([
            'message_id' => 'demo-lars@example.test',
            'from' => 'lars.provkund@example.test',
            'from_name' => 'Lars Provkund',
            'to' => 'demo.saljare2@example.test',
            'subject' => 'Fråga om packning',
            'body_text' => "Hej\n\nHur går packningen till inför en flytt? Påhittad demo.\n",
            'source' => 'demo',
            'test' => true,
            'thread_key' => 'demo-lars',
        ]);
        if (empty($res['ok'])) {
            throw new RuntimeException((string) ($res['error'] ?? 'inkorg'));
        }
    });

    $step('trådar öppna', static function () use ($data): void {
        $threads = rtrim(str_replace('\\', '/', $data), '/') . '/inkorg/threads.json';
        $raw = is_file($threads) ? json_decode((string) file_get_contents($threads), true) : null;
        if (is_array($raw) && isset($raw['threads']) && is_array($raw['threads'])) {
            foreach ($raw['threads'] as &$thread) {
                if (!is_array($thread)) {
                    continue;
                }
                $thread['status'] = 'open';
                unset($thread['hook_closed']);
            }
            unset($thread);
            file_put_contents($threads, json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    });

    if ($synthetic) {
        $step('syntetisk testdata', static function () use ($data): void {
            flow_demo_seed_synthetic(flow_store()->pdo(), $data);
        });
    }

    return $fails;
}

function flow_demo_seed_synthetic(PDO $pdo, string $dataDir): void
{
    $candidates = [
        dirname(__DIR__) . '/tools/synthetic_load.php',
        rtrim(str_replace('\\', '/', $dataDir), '/') . '/reseed-src/synthetic_load.php',
    ];
    foreach ($candidates as $file) {
        if (!is_file($file)) {
            continue;
        }
        require_once $file;
        synthetic_dataset_load($pdo);

        return;
    }

    throw new RuntimeException('syntetisk testdata saknas');
}
