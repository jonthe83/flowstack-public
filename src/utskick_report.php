<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_suppress.php';
require_once __DIR__ . '/utskick/kontaktnamn.php';

/**
 * @return array<string, int|list<array<string, mixed>>>
 */
function flow_utskick_report(int $campaignId): array
{
    $empty = [
        'sent' => 0,
        'delivered' => 0,
        'bounce_hard' => 0,
        'bounce_soft' => 0,
        'unique_opens' => 0,
        'unique_clicks' => 0,
        'unsub' => 0,
        'complaint' => 0,
        'failed' => 0,
        'pending' => 0,
        'oklart' => 0,
        'links' => [],
        'tests' => [],
    ];
    if ($campaignId <= 0 || !function_exists('flow_store')) {
        return $empty;
    }
    try {
        $pdo = flow_store()->pdo();
        $stmt = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN sent_at IS NOT NULL AND sent_at != '' THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN first_open_at IS NOT NULL AND first_open_at != '' THEN 1 ELSE 0 END) AS opens,
                SUM(CASE WHEN click_count > 0 THEN 1 ELSE 0 END) AS clicks,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN status IN ('pending', 'retry', 'sending') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN status = 'oklart' THEN 1 ELSE 0 END) AS oklart
             FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ?"
        );
        $stmt->execute([flow_tenant_param(), $campaignId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $empty['sent'] = (int) ($row['sent'] ?? 0);
        $empty['unique_opens'] = (int) ($row['opens'] ?? 0);
        $empty['unique_clicks'] = (int) ($row['clicks'] ?? 0);
        $empty['failed'] = (int) ($row['failed'] ?? 0);
        $empty['pending'] = (int) ($row['pending'] ?? 0);
        $empty['oklart'] = (int) ($row['oklart'] ?? 0);
        foreach (['delivered', 'bounce_hard', 'bounce_soft', 'unsubscribe', 'complaint'] as $type) {
            $count = $pdo->prepare('SELECT COUNT(DISTINCT email) FROM mail_events WHERE tenant_id = ? AND campaign_id = ? AND event_type = ?');
            $count->execute([flow_tenant_param(), $campaignId, $type]);
            $n = (int) $count->fetchColumn();
            if ($type === 'unsubscribe') {
                $empty['unsub'] = $n;
            } else {
                $empty[$type] = $n;
            }
        }
        $links = $pdo->prepare(
            'SELECT link_index, COUNT(DISTINCT email) AS n FROM mail_events
             WHERE tenant_id = ? AND campaign_id = ? AND event_type = \'click\' AND link_index IS NOT NULL
             GROUP BY link_index ORDER BY link_index'
        );
        $links->execute([flow_tenant_param(), $campaignId]);
        $empty['links'] = $links->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $tests = $pdo->prepare(
            "SELECT email, happened_at FROM mail_events WHERE tenant_id = ? AND campaign_id = ? AND event_type = 'test' ORDER BY id DESC LIMIT 20"
        );
        $tests->execute([flow_tenant_param(), $campaignId]);
        $empty['tests'] = $tests->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return $empty;
    }

    return $empty;
}

/**
 * De som klickat i utskicket, flest klick först, med namn ur Kontakter. Avregistrerade och studsade föreslås inte,
 * och inte heller kontakter användaren inte får öppna i Kontakter.
 *
 * @return list<array{id:int,contact_id:string,name:string,clicks:int}>
 */
function flow_utskick_report_clickers(int $campaignId): array
{
    require_once __DIR__ . '/utskick/RecipientRepository.php';
    $out = [];
    try {
        $pdo = flow_store()->pdo();
        // Spärrlistan gäller alla utskick: den som avregistrerat sig via ett annat brev föreslås inte heller.
        $rows = array_filter(UtskickRecipientRepository::on($pdo)->clickers($campaignId), static fn (array $r): bool => !flow_utskick_is_suppressed((string) $r['email']));
        // Taket på 50 räknas efter spärrarna, annars kan listan bli tom fast det finns klickare att visa.
        foreach (array_chunk($rows, 200) as $chunk) {
            $people = flow_contacts_row_names($pdo, array_column($chunk, 'contact_id'));
            foreach ($chunk as $r) {
                $person = $people[$r['contact_id']] ?? null;
                // Mottagare utan kontakt prövas som en kontakt utan bolag.
                if (!($person['allowed'] ?? flow_record_company_allowed(null))) {
                    continue;
                }
                $name = $person['name'] ?? '';
                $out[] = [
                    'id' => (int) $r['id'],
                    'contact_id' => $person !== null ? (string) $r['contact_id'] : '',
                    'name' => $name !== '' ? $name : (string) $r['email'],
                    'clicks' => (int) $r['click_count'],
                ];
                if (count($out) === 50) {
                    return $out;
                }
            }
        }
    } catch (Throwable) {
        return [];
    }

    return $out;
}

/**
 * De som öppnat eller klickat, bara de som användaren får öppna i Kontakter (samma spärr som flow_utskick_report_clickers).
 * Avregistrerade är med, annars stämmer listan inte mot siffrorna. 'hidden' är antalet som användaren inte får se.
 *
 * @param string $filter '' (alla), 'oppnat' eller 'klickat'
 * @return array{rows:list<array{contact_id:string,name:string,email:string,opened_at:string,clicks:int,gone:bool}>,total:int,hidden:int}|null null = gick inte att läsa
 */
function flow_utskick_report_people(int $campaignId, string $filter, int $offset, int $limit): ?array
{
    require_once __DIR__ . '/utskick/RecipientRepository.php';
    $rows = [];
    $total = $hidden = 0;
    try {
        $pdo = flow_store()->pdo();
        $all = array_filter(UtskickRecipientRepository::on($pdo)->engaged($campaignId), static fn (array $r): bool => match ($filter) {
            'oppnat' => (string) $r['first_open_at'] !== '',
            'klickat' => (int) $r['click_count'] > 0,
            default => true,
        });
        foreach (array_chunk($all, 200) as $chunk) {
            $people = flow_contacts_row_names($pdo, array_column($chunk, 'contact_id'));
            foreach ($chunk as $r) {
                $person = $people[$r['contact_id']] ?? null;
                // Mottagare utan kontakt prövas som en kontakt utan bolag.
                if (!($person['allowed'] ?? flow_record_company_allowed(null))) {
                    $hidden++;
                    continue;
                }
                if ($total++ < $offset || count($rows) >= $limit) {
                    continue;
                }
                $rows[] = [
                    'contact_id' => $person !== null ? (string) $r['contact_id'] : '',
                    'name' => $person['name'] ?? '',
                    'email' => (string) $r['email'],
                    'opened_at' => substr((string) $r['first_open_at'], 0, 16),
                    'clicks' => (int) $r['click_count'],
                    'gone' => flow_utskick_is_suppressed((string) $r['email']),
                ];
            }
        }
    } catch (Throwable) {
        return null;
    }

    return ['rows' => $rows, 'total' => $total, 'hidden' => $hidden];
}

/** Andel i procent med en decimal. Ett oklart utfall kan ha öppnats utan att räknas som skickat, därför taket. */
function flow_utskick_report_rate(int $part, int $sent): float
{
    return $sent > 0 ? min(100.0, round($part / $sent * 100, 1)) : 0.0;
}

/**
 * Kampanjens andelar mot förra utskicket och mot genomsnittet av de senaste tidigare. Genomsnittet vägs efter antal mottagare,
 * så ett litet utskick inte drar iväg det.
 *
 * @param array<string,mixed> $report svaret från flow_utskick_report, så siffrorna är desamma som i rapporten
 * @return array{prev:array{id:int,name:string},count:int,metrics:array<string,array{now:float,prev:float,avg:float}>}|null null = inget att jämföra
 */
function flow_utskick_report_compare(int $campaignId, array $report): ?array
{
    require_once __DIR__ . '/utskick/RecipientRepository.php';
    if ((int) $report['sent'] === 0) {
        return null;
    }
    try {
        $before = UtskickRecipientRepository::on(flow_store()->pdo())->campaignsBefore($campaignId, 12);
    } catch (Throwable) {
        return null;
    }
    if ($before === []) {
        return null;
    }
    $sent = array_sum(array_column($before, 'sent'));
    $metrics = [];
    foreach (['opens' => 'unique_opens', 'clicks' => 'unique_clicks', 'unsub' => 'unsub'] as $key => $own) {
        $metrics[$key] = [
            'now' => flow_utskick_report_rate((int) $report[$own], (int) $report['sent']),
            'prev' => flow_utskick_report_rate($before[0][$key], $before[0]['sent']),
            'avg' => flow_utskick_report_rate(array_sum(array_column($before, $key)), $sent),
        ];
    }

    return ['prev' => ['id' => $before[0]['id'], 'name' => $before[0]['name']], 'count' => count($before), 'metrics' => $metrics];
}

/** @return list<array<string, mixed>> */
function flow_utskick_report_rows(int $campaignId, string $category): array
{
    if ($campaignId <= 0 || !function_exists('flow_store')) {
        return [];
    }
    $pdo = flow_store()->pdo();
    if ($category === 'sent') {
        $stmt = $pdo->prepare("SELECT email, sent_at AS at FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ? AND sent_at IS NOT NULL AND sent_at != '' ORDER BY id");
    } elseif ($category === 'open') {
        $stmt = $pdo->prepare("SELECT email, first_open_at AS at FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ? AND first_open_at IS NOT NULL AND first_open_at != '' ORDER BY id");
    } elseif ($category === 'click') {
        $stmt = $pdo->prepare('SELECT email, updated_at AS at FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ? AND click_count > 0 ORDER BY id');
    } elseif ($category === 'test') {
        $stmt = $pdo->prepare("SELECT email, happened_at AS at FROM mail_events WHERE tenant_id = ? AND campaign_id = ? AND event_type = 'test' ORDER BY id");
    } elseif (in_array($category, ['delivered', 'bounce_hard', 'bounce_soft', 'unsubscribe', 'complaint'], true)) {
        $stmt = $pdo->prepare('SELECT email, happened_at AS at FROM mail_events WHERE tenant_id = ? AND campaign_id = ? AND event_type = ? ORDER BY id');
        $stmt->execute([flow_tenant_param(), $campaignId, $category]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } else {
        return [];
    }
    $stmt->execute([flow_tenant_param(), $campaignId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function flow_utskick_csv_cell(string $value): string
{
    if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
        return "'" . $value;
    }

    return $value;
}

function flow_utskick_report_csv(int $campaignId, string $category): void
{
    if (!function_exists('flow_is_admin') || !flow_is_admin()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Bara admin.';
        exit;
    }
    $rows = flow_utskick_report_rows($campaignId, $category);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="utskick-' . $campaignId . '-' . preg_replace('/[^a-z_]/', '', $category) . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    if ($out === false) {
        exit;
    }
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['email', 'tid']);
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        fputcsv($out, [
            flow_utskick_csv_cell((string) ($row['email'] ?? '')),
            flow_utskick_csv_cell((string) ($row['at'] ?? '')),
        ]);
    }
    fclose($out);
    if (function_exists('flow_store')) {
        try {
            require_once __DIR__ . '/utskick_events.php';
            flow_utskick_audit(flow_store()->pdo(), 'exported', $campaignId, $category);
        } catch (Throwable) {
        }
    }
    exit;
}
