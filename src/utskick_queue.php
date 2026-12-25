<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/utskick_audience.php';
require_once __DIR__ . '/utskick_render.php';
require_once __DIR__ . '/utskick_events.php';
require_once __DIR__ . '/mail_pref.php';
require_once __DIR__ . '/mail_transport/factory.php';

/** Målgruppen gick inte att läsa just nu. Kampanjen står kvar som skickar och köas vid nästa körning. */
class FlowUtskickAudienceException extends RuntimeException
{
}

function flow_utskick_campaign_cap(array $campaign): int
{
    $own = (int) ($campaign['cap'] ?? 0);

    return $own > 0 ? $own : flow_utskick_cap();
}

/**
 * @return array{second:int,minute:int,day:int,mark:int}
 */
function flow_utskick_rate_state(PDO $pdo, FlowMailTransport $transport): array
{
    $name = $transport->name();
    $now = flow_utskick_unix();
    $count = static function (int $window) use ($pdo, $name, $now): int {
        $since = flow_utskick_format_unix($now - $window);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM newsletter_recipients WHERE tenant_id = ? AND driver = ? AND status = 'sent' AND sent_at >= ?");
        $stmt->execute([flow_tenant_param(), $name, $since]);

        return (int) $stmt->fetchColumn();
    };

    return [
        'second' => $count(1),
        'minute' => $count(60),
        'day' => $count(86400),
        'mark' => $now,
    ];
}

/** @param array{second:int,minute:int,day:int,mark:int} $state */
function flow_utskick_rate_wait(array $state, FlowMailTransport $transport): ?int
{
    $limits = $transport->rateLimits();
    if ($state['second'] >= (int) $limits['per_second']) {
        return 1;
    }
    if ($state['minute'] >= (int) $limits['per_minute']) {
        return 60;
    }
    if ($state['day'] >= (int) $limits['per_day']) {
        return 3600;
    }

    return null;
}

/** @param array{second:int,minute:int,day:int,mark:int} $state */
function flow_utskick_rate_note(array &$state): void
{
    $now = flow_utskick_unix();
    if ($now !== $state['mark']) {
        $state['second'] = 0;
        $state['mark'] = $now;
    }
    $state['second']++;
    $state['minute']++;
    $state['day']++;
}

function flow_utskick_should_stop(PDO $pdo, int $campaignId): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ? AND sent_at IS NOT NULL AND sent_at != ''");
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $sent = (int) $stmt->fetchColumn();
    if ($sent < 100) {
        return false;
    }
    $hard = flow_utskick_event_count($pdo, $campaignId, 'bounce_hard');
    $complaint = flow_utskick_event_count($pdo, $campaignId, 'complaint');
    if (($hard / $sent) > 0.02) {
        return true;
    }

    return ($complaint / $sent) > 0.001;
}

function flow_utskick_event_count(PDO $pdo, int $campaignId, string $type): int
{
    $stmt = $pdo->prepare('SELECT COUNT(DISTINCT email) FROM mail_events WHERE tenant_id = ? AND campaign_id = ? AND event_type = ?');
    $stmt->execute([flow_tenant_param(), $campaignId, $type]);

    return (int) $stmt->fetchColumn();
}

/** Kampanjer som stoppats i den här processen (så drain kan lämna mottagarloopen utan extra fråga). */
function flow_utskick_stopped_here(int $campaignId, string $op = 'get'): bool
{
    static $stopped = [];
    if ($op === 'mark') {
        $stopped[$campaignId] = true;
    } elseif ($op === 'clear') {
        unset($stopped[$campaignId]);
    } elseif ($op === 'clearall') {
        $stopped = [];
    }

    return isset($stopped[$campaignId]);
}

function flow_utskick_stop_campaign(PDO $pdo, int $campaignId, string $why): void
{
    $upd = $pdo->prepare("UPDATE newsletter_campaigns SET status = 'stoppad', updated_at = ? WHERE tenant_id = ? AND id = ? AND status = 'skickar'");
    $upd->execute([flow_utskick_now(), flow_tenant_param(), $campaignId]);
    // Alltid markerad (även om kampanjen redan var pausad eller stoppad), så drain lämnar mottagarloopen.
    flow_utskick_stopped_here($campaignId, 'mark');
    if ($upd->rowCount() > 0) { // Statusbyte till ett nytt värde: rowCount är pålitligt även på MySQL. Bara då loggas stoppet.
        flow_utskick_audit($pdo, 'stopped', $campaignId, $why);
    }
}

/** @param array<string, mixed> $campaign */
function flow_utskick_enqueue_chunk(PDO $pdo, array $campaign): int
{
    $id = (int) ($campaign['id'] ?? 0);
    if ($id <= 0 || (int) ($campaign['enq_done'] ?? 0) === 1) {
        return 0;
    }
    $cap = flow_utskick_campaign_cap($campaign);
    $haveStmt = $pdo->prepare('SELECT COUNT(*) FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ?');
    $haveStmt->execute([flow_tenant_param(), $id]);
    $have = (int) $haveStmt->fetchColumn();
    if ($have >= $cap) {
        $pdo->prepare('UPDATE newsletter_campaigns SET enq_done = 1, updated_at = ? WHERE tenant_id = ? AND id = ?')->execute([flow_utskick_now(), flow_tenant_param(), $id]);

        return 0;
    }
    if (!flow_utskick_snapshot_links($pdo, $id)) {
        return 0; // Designen går inte att frysa: inga mottagare köas.
    }
    $spec = flow_utskick_audience_from_campaign($campaign) + ['campaign_id' => $id];
    $offset = (int) ($campaign['enq_offset'] ?? 0);
    $segment = $spec['kind'] === 'segment';
    try {
        $allowed = flow_utskick_audience_filter($spec, true);
        if ($segment) {
            // Ett segment ändras medan utskicket pågår (den som fått brevet faller ur «inte fått utskick»), så en offset skulle hoppa
            // över mottagare. Hela segmentet köas därför på en gång, före första sändningen. Avbryts det körs det om, IGNORE tar dubbletterna.
            // shortcut: alla rader i minnet, byt till en transaktion per sida om en kund får över cirka 50 000 kontakter.
            $offset = 0;
            $rows = [];
            do {
                $page = flow_utskick_audience_rows_after($spec, 500, $rows === [] ? '' : $rows[array_key_last($rows)]['id'], true);
                array_push($rows, ...$page);
            } while (count($page) === 500);
        } else {
            $rows = flow_utskick_audience_rows($spec, 400, $offset, true);
        }
    } catch (Throwable $e) {
        throw new FlowUtskickAudienceException('Målgruppen kunde inte läsas.', 0, $e);
    }
    if ($rows === []) {
        $pdo->prepare('UPDATE newsletter_campaigns SET enq_done = 1, enq_offset = ?, updated_at = ? WHERE tenant_id = ? AND id = ?')
            ->execute([$offset, flow_utskick_now(), flow_tenant_param(), $id]);

        return 0;
    }
    $driver = flow_utskick_driver_name($pdo);
    // fas 4: UNIQUE (campaign_id, email) är global, men campaign_id är alltid den egna kundens kampanj (id är unikt över kunder), så IGNORE träffar bara dubbletter i egen kampanj.
    $sql = $driver === 'mysql'
        ? 'INSERT IGNORE INTO newsletter_recipients (tenant_id, campaign_id, email, contact_id, first_name, status, created_at, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, \'pending\', ?, ?)'
        : 'INSERT OR IGNORE INTO newsletter_recipients (tenant_id, campaign_id, email, contact_id, first_name, status, created_at, updated_at) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, \'pending\', ?, ?)';
    $stmt = $pdo->prepare($sql);
    $now = flow_utskick_now();
    $inserted = 0;
    $pdo->beginTransaction();
    try {
        foreach ($rows as $row) {
            $name = flow_utskick_first_name($row['owner_name_fold']);
            foreach ([$row['owner_email'], $row['email2'], $row['email3']] as $raw) {
                if ($have + $inserted >= $cap) {
                    break 2;
                }
                $email = flow_utskick_email($raw);
                if (!$allowed($email)) {
                    continue;
                }
                $stmt->execute([$id, $email, substr($row['id'], 0, 32), substr($name, 0, 80), $now, $now]);
                $inserted += $stmt->rowCount() > 0 ? 1 : 0;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $newOffset = $offset + count($rows);
    $done = $segment || count($rows) < 400 || ($have + $inserted) >= $cap ? 1 : 0;
    $pdo->prepare('UPDATE newsletter_campaigns SET enq_offset = ?, enq_done = ?, updated_at = ? WHERE tenant_id = ? AND id = ?')
        ->execute([$newOffset, $done, flow_utskick_now(), flow_tenant_param(), $id]);

    return $inserted;
}

/**
 * Fryser kampanjens klicklänkar. Ger false när en designad kampanj inte går att frysa (skadad design): då stoppas en
 * bekräftad eller skickande kampanj, medan ett utkast lämnas som det är (status ändras inte) så att det går att rätta.
 */
function flow_utskick_snapshot_links(PDO $pdo, int $campaignId): bool
{
    $stmt = $pdo->prepare('SELECT links_json FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?');
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $raw = $stmt->fetchColumn();
    if (is_string($raw) && $raw !== '') {
        return true;
    }
    if (!function_exists('flow_nyhetsbrev_blocks')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    require_once __DIR__ . '/utskick_design.php';
    $design = flow_utskick_design_fetch($pdo, $campaignId);
    if ($design !== null && flow_utskick_design_is_visual($design) && !flow_utskick_design_is_design($design)) {
        // Visuell kampanj utan design (tom): aldrig frysa som block-brev. Bekräftad eller skickande kampanj stoppas.
        if ((int) $design['confirmed'] === 1 || $design['status'] === 'skickar') {
            flow_utskick_stop_campaign($pdo, $campaignId, 'design_ogiltig');
        }

        return false;
    }
    if ($design !== null && flow_utskick_design_is_design($design)) {
        // Designade brev: länkarna ur design_html, i samma ordning som renderaren skriver om dem.
        $walk = flow_utskick_design_walk($design['design_html'], null);
        if ($walk['ok']) {
            require_once __DIR__ . '/utskick_render.php';
            if (flow_utskick_design_precheck($design['design_html']) !== '') {
                $walk['ok'] = false; // Skulle klippas i Gmail eller inte gå att rendera: stoppas här, inte vid första mottagaren.
            }
        }
        if (!$walk['ok']) {
            if ((int) $design['confirmed'] === 1 || $design['status'] === 'skickar') {
                flow_utskick_stop_campaign($pdo, $campaignId, 'design_ogiltig');
            }

            return false;
        }
        $links = $walk['links'];
    } else {
        $links = flow_utskick_button_links(flow_nyhetsbrev_blocks($campaignId));
    }
    $json = json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare('UPDATE newsletter_campaigns SET links_json = ? WHERE tenant_id = ? AND id = ?')->execute([is_string($json) ? $json : '[]', flow_tenant_param(), $campaignId]);

    return true;
}

/**
 * @return array<string, mixed>|null
 */
function flow_utskick_claim(PDO $pdo, int $campaignId): ?array
{
    $now = flow_utskick_now();
    $stmt = $pdo->prepare(
        "SELECT id FROM newsletter_recipients
         WHERE tenant_id = ? AND campaign_id = ? AND status IN ('pending', 'retry')
           AND (retry_at IS NULL OR retry_at = '' OR retry_at <= ?)
         ORDER BY id LIMIT 1"
    );
    $stmt->execute([flow_tenant_param(), $campaignId, $now]);
    $id = (int) $stmt->fetchColumn();
    if ($id <= 0) {
        flow_utskick_finish_if_done($pdo, $campaignId);

        return null;
    }
    $upd = $pdo->prepare(
        "UPDATE newsletter_recipients SET status = 'sending', updated_at = ? WHERE tenant_id = ? AND id = ? AND status IN ('pending', 'retry')"
    );
    $upd->execute([$now, flow_tenant_param(), $id]);
    if ($upd->rowCount() !== 1) {
        return null;
    }
    $rowStmt = $pdo->prepare('SELECT * FROM newsletter_recipients WHERE tenant_id = ? AND id = ?');
    $rowStmt->execute([flow_tenant_param(), $id]);
    $row = $rowStmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

function flow_utskick_finish_if_done(PDO $pdo, int $campaignId): void
{
    $camp = $pdo->prepare('SELECT enq_done, status FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?');
    $camp->execute([flow_tenant_param(), $campaignId]);
    $meta = $camp->fetch(PDO::FETCH_ASSOC);
    if (!is_array($meta) || (string) ($meta['status'] ?? '') !== 'skickar' || (int) ($meta['enq_done'] ?? 0) !== 1) {
        return;
    }
    $left = $pdo->prepare("SELECT COUNT(*) FROM newsletter_recipients WHERE tenant_id = ? AND campaign_id = ? AND status IN ('pending', 'retry', 'sending')");
    $left->execute([flow_tenant_param(), $campaignId]);
    if ((int) $left->fetchColumn() > 0) {
        return;
    }
    $pdo->prepare("UPDATE newsletter_campaigns SET status = 'skickad', updated_at = ? WHERE tenant_id = ? AND id = ? AND status = 'skickar'")
        ->execute([flow_utskick_now(), flow_tenant_param(), $campaignId]);
}

function flow_utskick_apply_send_result(PDO $pdo, array $row, FlowMailResult $result, string $driver): void
{
    $now = flow_utskick_now();
    $id = (int) ($row['id'] ?? 0);
    if ($result->ok) {
        $mid = substr($result->providerMessageId, 0, 191);
        $pdo->prepare(
            "UPDATE newsletter_recipients
             SET status = 'sent', sent_at = ?, provider_message_id = ?, driver = ?, last_error = '', updated_at = ?
             WHERE tenant_id = ? AND id = ?"
        )->execute([$now, $mid, substr($driver, 0, 20), $now, flow_tenant_param(), $id]);

        return;
    }
    $attempts = (int) ($row['attempts'] ?? 0) + 1;
    $error = substr($result->error, 0, 180);
    if ($result->uncertain) {
        // Svaret uteblev efter att mejlet kan ha tagits emot. Hellre ett missat mejl än ett dubblerat.
        $pdo->prepare(
            "UPDATE newsletter_recipients SET status = 'oklart', attempts = ?, last_error = ?, driver = ?, updated_at = ? WHERE tenant_id = ? AND id = ?"
        )->execute([$attempts, $error, substr($driver, 0, 20), $now, flow_tenant_param(), $id]);

        return;
    }
    if ($result->permanentError || $attempts >= 5) {
        $pdo->prepare(
            "UPDATE newsletter_recipients SET status = 'failed', attempts = ?, last_error = ?, driver = ?, updated_at = ? WHERE tenant_id = ? AND id = ?"
        )->execute([$attempts, $error, substr($driver, 0, 20), $now, flow_tenant_param(), $id]);

        return;
    }
    $delay = $result->retryAfter ?? min(3600, 2 ** $attempts);
    if ($delay < 1) {
        $delay = 1;
    }
    if ($delay > 3600) {
        $delay = 3600;
    }
    $retryAt = flow_utskick_format_unix(flow_utskick_unix() + $delay);
    $pdo->prepare(
        "UPDATE newsletter_recipients
         SET status = 'retry', attempts = ?, retry_at = ?, last_error = ?, driver = ?, updated_at = ?
         WHERE tenant_id = ? AND id = ?"
    )->execute([$attempts, $retryAt, $error, substr($driver, 0, 20), $now, flow_tenant_param(), $id]);
}

/**
 * @param list<array<string, mixed>> $blocks
 * @param list<string> $links
 */
function flow_utskick_send_one(PDO $pdo, array $campaign, array $row, array $blocks, array $links, FlowMailTransport $transport): bool
{
    $email = (string) ($row['email'] ?? '');
    if (!flow_utskick_real_send_enabled() && !flow_utskick_is_test_recipient($email)) {
        $pdo->prepare("UPDATE newsletter_recipients SET status = 'skipped', last_error = 'inte_testadress', updated_at = ? WHERE tenant_id = ? AND id = ?")
            ->execute([flow_utskick_now(), flow_tenant_param(), (int) $row['id']]);

        return false;
    }
    $recipientId = (int) ($row['id'] ?? 0);
    $campaignId = (int) ($campaign['id'] ?? 0);
    if (flow_utskick_is_suppressed($email)) {
        $pdo->prepare("UPDATE newsletter_recipients SET status = 'suppressed', updated_at = ? WHERE tenant_id = ? AND id = ?")
            ->execute([flow_utskick_now(), flow_tenant_param(), $recipientId]);
        flow_mail_pref_log_skip($pdo, $campaignId, $recipientId, $email, 'sparr');

        return false;
    }
    $category = flow_mail_pref_campaign_category($campaign);
    if (!flow_mail_pref_should_send($email, $category)) {
        $why = 'pref:' . $category;
        $pdo->prepare("UPDATE newsletter_recipients SET status = 'suppressed', last_error = ?, updated_at = ? WHERE tenant_id = ? AND id = ?")
            ->execute([$why, flow_utskick_now(), flow_tenant_param(), $recipientId]);
        flow_mail_pref_log_skip($pdo, $campaignId, $recipientId, $email, $why);

        return false;
    }
    try {
        $message = flow_utskick_message($campaign, $row, $blocks, $links, $transport);
    } catch (Throwable $e) {
        // Designade brev som inte går att rendera (skadad design, fel klickantal, saknad avregistrering, för stort eller annat fel):
        // inget skickas, raden hoppas över och kampanjen stoppas. Block-kampanjer: andra fel än designfel bubblar upp som före fas 3.
        if (!($e instanceof FlowUtskickDesignException) && !flow_utskick_design_is_design($campaign)) {
            throw $e;
        }
        $why = $e instanceof FlowUtskickDesignException ? $e->why : 'render_fel';
        $pdo->prepare("UPDATE newsletter_recipients SET status = 'skipped', last_error = ?, updated_at = ? WHERE tenant_id = ? AND id = ?")
            ->execute([substr($why, 0, 60), flow_utskick_now(), flow_tenant_param(), $recipientId]);
        flow_utskick_stop_campaign($pdo, $campaignId, $why);
        if ($why === 'render_fel') {
            error_log('utskick: rendering misslyckades, kampanj ' . $campaignId . ' (' . get_class($e) . ')');
        }

        return false;
    }
    $result = $transport->send($message);
    flow_utskick_apply_send_result($pdo, $row, $result, $transport->name());

    return $result->ok;
}

/**
 * Får ett undantag för en kampanj fångas så att övriga kampanjer fortsätter? Ja för designfel, läsfel (kolumnlistan, målgruppen)
 * och designade kampanjer. Block-kampanjer: andra fel bubblar upp som före fas 3.
 *
 * @param array<string, mixed> $campaign
 */
function flow_utskick_drain_recoverable(Throwable $e, array $campaign): bool
{
    require_once __DIR__ . '/utskick_design.php';
    return $e instanceof FlowUtskickDesignException || flow_utskick_drain_retry($e) || flow_utskick_design_is_design($campaign);
}

/** Läsfel innan något köats: kampanjen hoppas över den här gången men stoppas inte. */
function flow_utskick_drain_retry(Throwable $e): bool
{
    return $e instanceof FlowUtskickColumnsException || $e instanceof FlowUtskickAudienceException;
}

/**
 * @return array{count:int,queued:int,wait:int,skipped:string,stopped:int}
 */
function flow_utskick_drain(PDO $pdo, float $deadline): array
{
    $out = ['count' => 0, 'queued' => 0, 'wait' => 0, 'skipped' => '', 'stopped' => 0];
    flow_utskick_stopped_here(0, 'clearall');
    if (!flow_utskick_real_send_enabled()) {
        $out['skipped'] = 'gate';

        return $out;
    }
    $stop = flow_utskick_nodstopp();
    if ($stop !== '') {
        $out['skipped'] = $stop;

        return $out;
    }
    if (!flow_utskick_ses_configured()) {
        $out['skipped'] = 'ses_saknas';

        return $out;
    }
    $stuck = flow_utskick_format_unix(flow_utskick_unix() - 600);
    // Fastnad i sending: mejlet kan ha lämnat servern, så den försöks inte igen.
    $pdo->prepare("UPDATE newsletter_recipients SET status = 'oklart', last_error = 'fastnade i sending', updated_at = ? WHERE tenant_id = ? AND status = 'sending' AND updated_at < ?")
        ->execute([flow_utskick_now(), flow_tenant_param(), $stuck]);
    $transport = flow_mail_transport();
    $rate = flow_utskick_rate_state($pdo, $transport);
    $campaignSql = 'SELECT ' . flow_newsletter_campaign_select($pdo) . " FROM newsletter_campaigns WHERE tenant_id = ? AND status = 'skickar' ORDER BY id LIMIT 5";
    $stmt = flow_tenant_query($pdo, $campaignSql);
    $campaigns = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    if (!function_exists('flow_nyhetsbrev_blocks')) {
        require_once __DIR__ . '/nyhetsbrev.php';
    }
    foreach ($campaigns as $campaign) {
        if (!is_array($campaign)) {
            continue;
        }
        if (microtime(true) > $deadline - 0.15) {
            break;
        }
        $cid = (int) ($campaign['id'] ?? 0);
        flow_utskick_stopped_here($cid, 'clear');
        $listed = $campaign;
        try {
            if (flow_utskick_should_stop($pdo, $cid)) {
                flow_utskick_stop_campaign($pdo, $cid, 'troskel');
                $out['stopped']++;
                continue;
            }
            $out['queued'] += flow_utskick_enqueue_chunk($pdo, $campaign);
            $freshSql = 'SELECT ' . flow_newsletter_campaign_select($pdo) . ' FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?';
            $fresh = $pdo->prepare($freshSql);
            $fresh->execute([flow_tenant_param(), $cid]);
            $campaign = $fresh->fetch(PDO::FETCH_ASSOC);
            if (!is_array($campaign) || (string) ($campaign['status'] ?? '') !== 'skickar') {
                continue;
            }
            $blocks = flow_nyhetsbrev_blocks($cid);
            $links = json_decode((string) ($campaign['links_json'] ?? ''), true);
            if (!is_array($links)) {
                $links = [];
            }
            $sentSinceCheck = 0;
            while (microtime(true) < $deadline - 0.1) {
                $stop = flow_utskick_nodstopp(true);
                if ($stop !== '') {
                    $out['skipped'] = $stop;
                    break 2;
                }
                $wait = flow_utskick_rate_wait($rate, $transport);
                if ($wait !== null) {
                    if (!empty($GLOBALS['FLOW_UTSKICK_VIRTUAL_CLOCK'])) {
                        flow_utskick_advance($wait);
                        $rate = flow_utskick_rate_state($pdo, $transport);
                        continue;
                    }
                    $out['wait'] = $wait;
                    break 2;
                }
                $row = flow_utskick_claim($pdo, $cid);
                if ($row === null) {
                    break;
                }
                $ok = flow_utskick_send_one($pdo, $campaign, $row, $blocks, $links, $transport);
                if (!$ok && flow_utskick_stopped_here($cid)) {
                    $out['stopped']++;
                    break; // Kampanjen stoppades av en renderingsfel: inga fler mottagare i den.
                }
                if ($ok) {
                    flow_utskick_rate_note($rate);
                    $out['count']++;
                    $sentSinceCheck++;
                    if ($sentSinceCheck >= 25) {
                        $sentSinceCheck = 0;
                        if (flow_utskick_should_stop($pdo, $cid)) {
                            flow_utskick_stop_campaign($pdo, $cid, 'troskel');
                            $out['stopped']++;
                            break;
                        }
                    }
                }
            }
    
        } catch (Throwable $e) {
            // Ett fel för en kampanj får inte stoppa tickjobbet för övriga.
            if (!flow_utskick_drain_recoverable($e, $listed)) {
                throw $e;
            }
            error_log('utskick: kampanj ' . $cid . ' hoppades över i drain (' . get_class($e) . ')');
            if (!flow_utskick_drain_retry($e)) {
                flow_utskick_stop_campaign($pdo, $cid, 'drain_fel');
                $out['stopped']++;
            }
        }
    }

    return $out;
}

function flow_utskick_promote(PDO $pdo): int
{
    if (!flow_utskick_real_send_enabled()) {
        return 0;
    }
    $now = flow_utskick_now();
    $stmt = $pdo->prepare(
        "SELECT id FROM newsletter_campaigns
         WHERE tenant_id = ? AND status = 'schemalagd' AND confirmed = 1 AND scheduled_at IS NOT NULL AND scheduled_at != '' AND scheduled_at <= ?"
    );
    $stmt->execute([flow_tenant_param(), $now]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $upd = $pdo->prepare("UPDATE newsletter_campaigns SET status = 'skickar', updated_at = ? WHERE tenant_id = ? AND id = ? AND status = 'schemalagd'");
    $n = 0;
    foreach ($ids as $id) {
        $upd->execute([$now, flow_tenant_param(), (int) $id]);
        $n += $upd->rowCount() > 0 ? 1 : 0;
    }

    return $n;
}

/** @return array{count:int,queued:int,wait:int,skipped:string,stopped:int,promoted:int} */
function flow_utskick_recipients_table_ready(PDO $pdo): bool
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $stmt = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'newsletter_recipients'");

        return $stmt !== false && (bool) $stmt->fetchColumn();
    }
    $stmt = $pdo->query("SHOW TABLES LIKE 'newsletter_recipients'");

    return $stmt !== false && (bool) $stmt->fetchColumn();
}

function flow_utskick_tick(float $deadline): array
{
    $pdo = flow_store()->pdo();
    $promoted = flow_utskick_promote($pdo);
    $drained = flow_utskick_drain($pdo, $deadline);
    $drained['promoted'] = $promoted;

    return $drained;
}
