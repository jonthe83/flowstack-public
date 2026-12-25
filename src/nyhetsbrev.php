<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/utskick_sender.php';

/**
 * Nyhetsbrev på Utskick. Bara utkast, block och förhandsvisning.
 * flow_nyhetsbrev_send_enabled är av. Ingen gren anropar mejl.
 */

function flow_nyhetsbrev_send_enabled(): bool
{
    require_once __DIR__ . '/utskick_gate.php';

    return flow_utskick_real_send_enabled();
}

function flow_nyhetsbrev_actor(): string
{
    $email = function_exists('flow_auth_user_email') ? trim((string) (flow_auth_user_email() ?? '')) : '';

    return $email !== '' && str_contains($email, '@') ? $email : 'inloggad';
}

function flow_nyhetsbrev_zone(): DateTimeZone
{
    return new DateTimeZone('Europe/Stockholm');
}

function flow_nyhetsbrev_now(): string
{
    return (new DateTimeImmutable('now', flow_nyhetsbrev_zone()))->format('Y-m-d H:i:s');
}

/** @return array{0:PDO,1:string}|null */
function flow_nyhetsbrev_read(): ?array
{
    try {
        $pdo = flow_store()->pdo();
    } catch (Throwable) {
        return null;
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $stmt = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'newsletter_campaigns'");
        $ready = $stmt !== false && (bool) $stmt->fetchColumn();
    } else {
        $stmt = $pdo->query("SHOW TABLES LIKE 'newsletter_campaigns'");
        $ready = $stmt !== false && (bool) $stmt->fetchColumn();
    }
    if (!$ready) {
        return null;
    }

    return [$pdo, $driver === 'mysql' ? 'mysql' : 'sqlite'];
}

/** @return array{0:PDO,1:string} */
function flow_nyhetsbrev_write(): array
{
    $pdo = flow_store()->pdo();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_newsletter_tables($pdo, $driver);
    flow_ensure_utskick_tables($pdo, $driver);

    return [$pdo, $driver];
}

/**
 * @param array<string, mixed> $post
 */
function flow_nyhetsbrev_action(string $action, array $post): string
{
    if ($action === 'nyhetsbrev.send') {
        return 'Massutskick är av.';
    }
    if ($action === 'nyhetsbrev.create') {
        return flow_nyhetsbrev_create($post);
    }
    if ($action === 'nyhetsbrev.save') {
        return flow_nyhetsbrev_save($post);
    }
    if ($action === 'nyhetsbrev.block') {
        return flow_nyhetsbrev_block($post);
    }
    if ($action === 'nyhetsbrev.to_visual') {
        require_once __DIR__ . '/utskick_editor.php';

        return flow_utskick_to_visual($post);
    }
    if (in_array($action, ['nyhetsbrev.design_save', 'nyhetsbrev.template_save', 'nyhetsbrev.template_use', 'nyhetsbrev.template_archive'], true)) {
        require_once __DIR__ . '/utskick_editor.php';

        return flow_utskick_editor_action($action, $post);
    }
    if ($action === 'nyhetsbrev.delete') {
        return flow_nyhetsbrev_delete($post);
    }

    throw new InvalidArgumentException('Okänd åtgärd.');
}

function flow_nyhetsbrev_redirect(string $action, string $flash): string
{
    $id = (int) ($GLOBALS['_FLOW_NEWS_ID'] ?? 0);
    if ($id <= 0) {
        $id = (int) ($_POST['id'] ?? 0);
    }
    $q = ['p' => 'utskick', 'flik' => 'nyhetsbrev'];
    if ($flash !== '') {
        $q['flash'] = $flash;
    }
    if ($action === 'nyhetsbrev.delete' || $id <= 0) {
        $q['vy'] = 'kampanjer';
    } elseif (($GLOBALS['_FLOW_NEWS_VY'] ?? '') === 'designa') {
        $q['vy'] = 'designa';
        $q['id'] = (string) $id;
    } else {
        $q['vy'] = 'redigera';
        $q['id'] = (string) $id;
    }

    return flow_url('index.php?' . http_build_query($q));
}

/**
 * @param array<string, mixed> $post
 */
function flow_nyhetsbrev_create(array $post): string
{
    $name = flow_nyhetsbrev_name((string) ($post['name'] ?? ''));
    if ($name === '') {
        return 'Namnet saknas.';
    }
    $subject = flow_nyhetsbrev_subject((string) ($post['subject'] ?? ''));
    [$pdo] = flow_nyhetsbrev_write();
    $count = (int) flow_tenant_query($pdo, "SELECT COUNT(*) FROM newsletter_campaigns WHERE tenant_id = ? AND status <> 'arkiverad'")->fetchColumn();
    if ($count >= 200) {
        return 'För många kampanjer.';
    }
    $now = flow_nyhetsbrev_now();
    if ((string) ($post['editor'] ?? '') === 'design') {
        // Visuell kampanj: editor sätts i själva INSERT. Saknas design-kolumnerna skapas ingen kampanj (aldrig tyst en block-kampanj).
        if (!flow_newsletter_has_design_columns($pdo)) {
            return 'Den visuella editorn är inte tillgänglig än. Ingen kampanj skapades.';
        }
        $template = null;
        if (flow_tenant_param() > 1 && (string) ($post['mall'] ?? '') !== '') {
            require_once __DIR__ . '/utskick_mallar.php';
            $template = flow_utskick_template_pick((string) $post['mall']);
            if ($template === null) {
                return 'Utskick. Mallen finns inte. Ingen kampanj skapades.';
            }
        }
        $stmt = $pdo->prepare(
            'INSERT INTO newsletter_campaigns (tenant_id, name, subject, status, scheduled_at, created_at, updated_at, created_by, editor)
             VALUES (' . flow_tenant_sql_id() . ', ?, ?, \'utkast\', NULL, ?, ?, ?, \'design\')'
        );
        $stmt->execute([$name, $subject, $now, $now, flow_nyhetsbrev_actor()]);
        $GLOBALS['_FLOW_NEWS_ID'] = (int) $pdo->lastInsertId();
        $GLOBALS['_FLOW_NEWS_VY'] = 'designa';
        if ($template !== null && !flow_utskick_design_save($GLOBALS['_FLOW_NEWS_ID'], $template['design_json'], $template['design_html'])['ok']) {
            return 'Utskick. Utkastet är skapat men mallen kunde inte läsas in. Välj den i editorn.';
        }

        return 'Utkast skapat.';
    }
    $stmt = $pdo->prepare(
        'INSERT INTO newsletter_campaigns (tenant_id, name, subject, status, scheduled_at, created_at, updated_at, created_by)
         VALUES (' . flow_tenant_sql_id() . ', ?, ?, \'utkast\', NULL, ?, ?, ?)'
    );
    $stmt->execute([$name, $subject, $now, $now, flow_nyhetsbrev_actor()]);
    $GLOBALS['_FLOW_NEWS_ID'] = (int) $pdo->lastInsertId();

    return 'Utkast skapat.';
}

/**
 * @param array<string, mixed> $post
 */
function flow_nyhetsbrev_save(array $post): string
{
    $id = (int) ($post['id'] ?? 0);
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return 'Kampanjen finns inte.';
    }
    $name = flow_nyhetsbrev_name((string) ($post['name'] ?? ''));
    if ($name === '') {
        return 'Namnet saknas.';
    }
    $subject = flow_nyhetsbrev_subject((string) ($post['subject'] ?? ''));
    $when = flow_nyhetsbrev_schedule((string) ($post['scheduled_at'] ?? ''));
    if ($when === false) {
        return 'Tiden är ogiltig.';
    }
    $preheader = flow_nyhetsbrev_subject((string) ($post['preheader'] ?? ''));
    if (($post['aud_kind'] ?? '') === 'segment') {
        require_once __DIR__ . '/utskick_audience.php';
        $segment = flow_utskick_segment_from_post($post, $row);
        if (is_string($segment)) {
            return $segment;
        }
        $post['seg'] = $segment;
        // Ett omskick behåller originalets bolag som avsändare så länge segmentet gäller samma kampanj. Aldrig ur formuläret.
        $prevEngId = flow_utskick_audience_from_campaign($row)['seg']['eng_id'] ?? 0;
        $post['sender_company'] = $segment['eng_id'] > 0 && $segment['eng_id'] === $prevEngId
            ? flow_utskick_audience_company((string) ($row['audience'] ?? ''))
            : '';
    } elseif ((int) ($post['aud_segment'] ?? 0) > 0) {
        // Annars sparas kampanjen till den andra målgruppen, till exempel alla, utan att det märks.
        return 'Utskick. Välj Segment under Mottagare, eller ta bort valet av segment. Inget är sparat.';
    }
    $audience = flow_nyhetsbrev_audience_json($post);
    $fromEmail = flow_utskick_sender_for_save((string) ($post['from_email'] ?? ''), $audience);
    $prevCompany = flow_utskick_audience_company((string) ($row['audience'] ?? ''));
    if ($fromEmail === null && $prevCompany !== flow_utskick_audience_company($audience)
        && in_array(strtolower(trim((string) ($post['from_email'] ?? ''))), flow_utskick_sender_options($prevCompany), true)) {
        // Målgruppen byttes: väljaren visade förra målgruppens adresser, så den nya målgruppens standard gäller.
        $fromEmail = '';
    }
    if ($fromEmail === null) {
        return 'Avsändaren finns inte bland bolagets tillåtna avsändare.';
    }
    $postedCategory = $post['mail_category'] ?? null;
    if ($postedCategory === null || $postedCategory === '') {
        $mailCategory = (int) ($row['mail_category'] ?? 2) === 3 ? 3 : 2;
    } elseif ((int) $postedCategory === 3) {
        if ((string) ($post['info_ack'] ?? '') !== '1') {
            return 'Viktig information måste bekräftas. Den når även dem som bara sagt nej till nyhetsbrev.';
        }
        $mailCategory = 3;
    } else {
        $mailCategory = 2;
    }
    $locked = ['skickar', 'pausad', 'stoppad', 'avbruten', 'skickad', 'arkiverad'];
    [$pdo] = flow_nyhetsbrev_write();
    if (in_array((string) ($row['status'] ?? ''), $locked, true)) {
        // Fynd 3: under utskick och efter arkivering går bara namn, ämne och förhandstext att ändra.
        $pdo->prepare(
            'UPDATE newsletter_campaigns SET name = ?, subject = ?, preheader = ?, updated_at = ? WHERE tenant_id = ? AND id = ?'
        )->execute([$name, $subject, $preheader, flow_nyhetsbrev_now(), flow_tenant_param(), $id]);
    } else {
        $status = $when === null ? 'utkast' : 'schemalagd';
        // Fynd 3: ny målgrupp, kategori eller tid kräver en ny bekräftelse.
        $changed = $audience !== (string) ($row['audience'] ?? '')
            || $mailCategory !== (int) ($row['mail_category'] ?? 2)
            || (string) $when !== (string) ($row['scheduled_at'] ?? '');
        $keep = !$changed && $when !== null;
        $confirmed = $keep ? (int) ($row['confirmed'] ?? 0) : 0;
        $confirmedBy = $keep ? (string) ($row['confirmed_by'] ?? '') : '';
        $confirmedAt = $keep ? ($row['confirmed_at'] ?? null) : null;
        $pdo->prepare(
            'UPDATE newsletter_campaigns
             SET name = ?, subject = ?, preheader = ?, audience = ?, from_email = ?, mail_category = ?, status = ?, scheduled_at = ?,
                 confirmed = ?, confirmed_by = ?, confirmed_at = ?, updated_at = ?
             WHERE tenant_id = ? AND id = ?'
        )->execute([
            $name,
            $subject,
            $preheader,
            $audience,
            $fromEmail,
            $mailCategory,
            $status,
            $when,
            $confirmed,
            $confirmedBy,
            $confirmedAt,
            flow_nyhetsbrev_now(),
            flow_tenant_param(),
            $id,
        ]);
    }
    $GLOBALS['_FLOW_NEWS_ID'] = $id;

    return 'Sparad.';
}

/**
 * @param array<string, mixed> $post
 */
function flow_nyhetsbrev_delete(array $post): string
{
    $id = (int) ($post['id'] ?? 0);
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return 'Kampanjen finns inte.';
    }
    [$pdo] = flow_nyhetsbrev_write();
    // Fynd 23: bara utkast raderas. Övriga arkiveras med en status, och mottagare och händelser ligger kvar.
    if ((string) ($row['status'] ?? '') !== 'utkast') {
        require_once __DIR__ . '/utskick_events.php';
        $pdo->prepare("UPDATE newsletter_campaigns SET status = 'arkiverad', updated_at = ? WHERE tenant_id = ? AND id = ?")
            ->execute([flow_nyhetsbrev_now(), flow_tenant_param(), $id]);
        flow_utskick_audit($pdo, 'archived', $id, (string) ($row['status'] ?? ''));
        $GLOBALS['_FLOW_NEWS_ID'] = 0;

        return 'Utskick. Arkiverad.';
    }
    foreach (['newsletter_blocks', 'newsletter_recipients', 'mail_events'] as $table) {
        try {
            $tenantSql = 'DELETE FROM ' . $table . ' WHERE tenant_id = ? AND campaign_id = ?';
            $pdo->prepare($tenantSql)->execute([flow_tenant_param(), $id]);
        } catch (Throwable) {
        }
    }
    $pdo->prepare('DELETE FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?')->execute([flow_tenant_param(), $id]);
    $GLOBALS['_FLOW_NEWS_ID'] = 0;

    return 'Raderad.';
}

/**
 * @param array<string, mixed> $post
 */
function flow_nyhetsbrev_block(array $post): string
{
    $id = (int) ($post['id'] ?? 0);
    if (flow_nyhetsbrev_campaign($id) === null) {
        return 'Kampanjen finns inte.';
    }
    $op = (string) ($post['op'] ?? '');
    $GLOBALS['_FLOW_NEWS_ID'] = $id;
    if ($op === 'template') {
        require_once __DIR__ . '/utskick_render.php';

        return flow_utskick_apply_template($id, (string) ($post['kind'] ?? ''));
    }
    if ($op === 'add') {
        return flow_nyhetsbrev_block_add($id, (string) ($post['kind'] ?? ''));
    }
    $blockId = (int) ($post['block_id'] ?? 0);
    $block = flow_nyhetsbrev_block_row($id, $blockId);
    if ($block === null) {
        return 'Kampanjen finns inte.';
    }
    if ($op === 'delete') {
        [$pdo] = flow_nyhetsbrev_write();
        $pdo->prepare('DELETE FROM newsletter_blocks WHERE tenant_id = ? AND id = ? AND campaign_id = ?')->execute([flow_tenant_param(), $blockId, $id]);
        flow_nyhetsbrev_renumber($pdo, $id);
        flow_nyhetsbrev_touch($pdo, $id);

        return 'Sparad.';
    }
    if ($op !== 'save' && $op !== 'up' && $op !== 'down') {
        return 'Kampanjen finns inte.';
    }
    $saved = flow_nyhetsbrev_block_store($id, $blockId, (string) ($block['kind'] ?? ''), $post);
    if ($saved !== '') {
        return $saved;
    }
    if ($op === 'up' || $op === 'down') {
        flow_nyhetsbrev_block_move($id, $blockId, $op === 'up' ? -1 : 1);
    }

    return 'Sparad.';
}

function flow_nyhetsbrev_block_add(int $campaignId, string $kind): string
{
    if (!in_array($kind, ['text', 'image', 'button', 'divider'], true)) {
        return 'Kampanjen finns inte.';
    }
    [$pdo] = flow_nyhetsbrev_write();
    $count = (int) flow_tenant_query($pdo, 'SELECT COUNT(*) FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ?', [$campaignId])->fetchColumn();
    if ($count >= 40) {
        return 'För många block.';
    }
    $sort = (int) flow_tenant_query($pdo, 'SELECT COALESCE(MAX(sort_order), 0) FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ?', [$campaignId])->fetchColumn();
    $body = $kind === 'button' ? 'Läs mer' : '';
    $pdo->prepare(
        'INSERT INTO newsletter_blocks (tenant_id, campaign_id, sort_order, kind, body, href, alt_text) VALUES (' . flow_tenant_sql_id() . ', ?, ?, ?, ?, \'\', \'\')'
    )->execute([$campaignId, $sort + 1, $kind, $body]);
    flow_nyhetsbrev_touch($pdo, $campaignId);

    return 'Sparad.';
}

/**
 * @param array<string, mixed> $post
 */
function flow_nyhetsbrev_block_store(int $campaignId, int $blockId, string $kind, array $post): string
{
    $body = str_replace("\r\n", "\n", trim((string) ($post['body'] ?? '')));
    if (strlen($body) > 8000) {
        return 'Texten är för lång.';
    }
    $alt = trim((string) ($post['alt_text'] ?? ''));
    if (strlen($alt) > 200) {
        $alt = substr($alt, 0, 200);
    }
    $href = '';
    if ($kind === 'button' || $kind === 'image') {
        $href = flow_nyhetsbrev_href((string) ($post['href'] ?? ''));
        if ($href === false) {
            return 'Länken ska börja med https://.';
        }
    }
    if ($kind === 'divider') {
        $body = '';
        $href = '';
        $alt = '';
    }
    if ($kind === 'text') {
        $href = '';
        $alt = '';
    }
    if ($kind === 'button') {
        $alt = '';
    }
    [$pdo] = flow_nyhetsbrev_write();
    $pdo->prepare(
        'UPDATE newsletter_blocks SET body = ?, href = ?, alt_text = ? WHERE tenant_id = ? AND id = ? AND campaign_id = ?'
    )->execute([$body, $href, $alt, flow_tenant_param(), $blockId, $campaignId]);
    flow_nyhetsbrev_touch($pdo, $campaignId);

    return '';
}

function flow_nyhetsbrev_block_move(int $campaignId, int $blockId, int $dir): void
{
    [$pdo] = flow_nyhetsbrev_write();
    $stmt = $pdo->prepare('SELECT id FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ? ORDER BY sort_order, id');
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $ids = array_map(static fn ($row): int => (int) ($row['id'] ?? 0), $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    $index = array_search($blockId, $ids, true);
    if ($index === false) {
        return;
    }
    $next = $index + $dir;
    if ($next < 0 || $next >= count($ids)) {
        return;
    }
    $swap = $ids[$index];
    $ids[$index] = $ids[$next];
    $ids[$next] = $swap;
    $upd = $pdo->prepare('UPDATE newsletter_blocks SET sort_order = ? WHERE tenant_id = ? AND id = ? AND campaign_id = ?');
    foreach ($ids as $sort => $id) {
        $upd->execute([$sort + 1, flow_tenant_param(), $id, $campaignId]);
    }
}

function flow_nyhetsbrev_renumber(PDO $pdo, int $campaignId): void
{
    $stmt = $pdo->prepare('SELECT id FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ? ORDER BY sort_order, id');
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $upd = $pdo->prepare('UPDATE newsletter_blocks SET sort_order = ? WHERE tenant_id = ? AND id = ?');
    $sort = 1;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $upd->execute([$sort, flow_tenant_param(), (int) ($row['id'] ?? 0)]);
        $sort++;
    }
}

function flow_nyhetsbrev_touch(PDO $pdo, int $campaignId): void
{
    $pdo->prepare('UPDATE newsletter_campaigns SET updated_at = ? WHERE tenant_id = ? AND id = ?')->execute([flow_nyhetsbrev_now(), flow_tenant_param(), $campaignId]);
}

function flow_nyhetsbrev_name(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '') {
        return '';
    }
    if (strlen($name) > 120) {
        $name = mb_strcut($name, 0, 120, 'UTF-8');
    }

    return $name;
}

function flow_nyhetsbrev_subject(string $subject): string
{
    $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
    if (strlen($subject) > 180) {
        $subject = mb_strcut($subject, 0, 180, 'UTF-8');
    }

    return $subject;
}

/** @return string|null|false null rensar, false är ogiltig */
function flow_nyhetsbrev_schedule(string $raw): string|null|false
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $raw = str_replace('T', ' ', $raw);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw) === 1) {
        $raw .= ':00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw) !== 1) {
        return false;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, flow_nyhetsbrev_zone());
    $errors = DateTimeImmutable::getLastErrors();
    if (!$dt instanceof DateTimeImmutable) {
        return false;
    }
    if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
        return false;
    }

    return $dt->format('Y-m-d H:i:s');
}

/** @return string|false tom sträng är tillåten */
function flow_nyhetsbrev_href(string $raw): string|false
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (preg_match('#^https://#i', $raw) !== 1 || preg_match('/[\s<>"\']/', $raw) === 1 || strlen($raw) > 500) {
        return false;
    }

    return $raw;
}

/** @return array<string, mixed>|null */
function flow_nyhetsbrev_campaign(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return null;
    }
    [$pdo] = $read;
    $sql = 'SELECT ' . flow_newsletter_campaign_select($pdo) . ' FROM newsletter_campaigns WHERE tenant_id = ? AND id = ?';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([flow_tenant_param(), $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/** @return array<string, mixed>|null */
function flow_nyhetsbrev_block_row(int $campaignId, int $blockId): ?array
{
    if ($campaignId <= 0 || $blockId <= 0) {
        return null;
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return null;
    }
    [$pdo] = $read;
    $stmt = $pdo->prepare('SELECT id, campaign_id, sort_order, kind, body, href, alt_text FROM newsletter_blocks WHERE tenant_id = ? AND id = ? AND campaign_id = ?');
    $stmt->execute([flow_tenant_param(), $blockId, $campaignId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/** @return list<array<string, mixed>> */
function flow_nyhetsbrev_blocks(int $campaignId): array
{
    $read = flow_nyhetsbrev_read();
    if ($read === null || $campaignId <= 0) {
        return [];
    }
    [$pdo] = $read;
    $stmt = $pdo->prepare('SELECT id, campaign_id, sort_order, kind, body, href, alt_text FROM newsletter_blocks WHERE tenant_id = ? AND campaign_id = ? ORDER BY sort_order, id');
    $stmt->execute([flow_tenant_param(), $campaignId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

/** @return array{all:int,utkast:int,schemalagd:int,skickad:int} */
function flow_nyhetsbrev_counts(): array
{
    $counts = ['all' => 0, 'utkast' => 0, 'schemalagd' => 0, 'skickad' => 0];
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return $counts;
    }
    [$pdo] = $read;
    $stmt = flow_tenant_query($pdo, 'SELECT status, COUNT(*) AS n FROM newsletter_campaigns WHERE tenant_id = ? GROUP BY status');
    foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $status = (string) ($row['status'] ?? '');
        $n = (int) ($row['n'] ?? 0);
        if (isset($counts[$status])) {
            $counts[$status] = $n;
        }
        $counts['all'] += $n;
    }

    return $counts;
}

/** @return list<array<string, mixed>> */
function flow_nyhetsbrev_list(string $status): array
{
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return [];
    }
    [$pdo] = $read;
    if (in_array($status, ['utkast', 'schemalagd', 'skickad'], true)) {
        $stmt = $pdo->prepare(
            'SELECT id, name, subject, status, scheduled_at, updated_at FROM newsletter_campaigns WHERE tenant_id = ? AND status = ? ORDER BY updated_at DESC LIMIT 100'
        );
        $stmt->execute([flow_tenant_param(), $status]);
    } else {
        $stmt = flow_tenant_query(
            $pdo,
            'SELECT id, name, subject, status, scheduled_at, updated_at FROM newsletter_campaigns WHERE tenant_id = ? ORDER BY updated_at DESC LIMIT 100'
        );
    }
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    return is_array($rows) ? $rows : [];
}

function flow_nyhetsbrev_week_monday(int $offset): DateTimeImmutable
{
    if ($offset > 12) {
        $offset = 12;
    }
    if ($offset < -12) {
        $offset = -12;
    }
    $now = new DateTimeImmutable('now', flow_nyhetsbrev_zone());
    $monday = $now->modify('-' . ((int) $now->format('N') - 1) . ' days')->setTime(0, 0);
    if ($offset !== 0) {
        $monday = $monday->modify(($offset > 0 ? '+' : '') . $offset . ' weeks');
    }

    return $monday;
}

/** @return array<string, list<array<string, mixed>>> */
function flow_nyhetsbrev_week_events(DateTimeImmutable $monday): array
{
    $byDay = [];
    for ($i = 0; $i < 7; $i++) {
        $byDay[$monday->modify('+' . $i . ' days')->format('Y-m-d')] = [];
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return $byDay;
    }
    [$pdo] = $read;
    $from = $monday->format('Y-m-d H:i:s');
    $to = $monday->modify('+7 days')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        'SELECT id, name, scheduled_at FROM newsletter_campaigns
         WHERE tenant_id = ? AND status = \'schemalagd\' AND scheduled_at >= ? AND scheduled_at < ?
         ORDER BY scheduled_at, id LIMIT 50'
    );
    $stmt->execute([flow_tenant_param(), $from, $to]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $day = substr((string) ($row['scheduled_at'] ?? ''), 0, 10);
        if (isset($byDay[$day])) {
            $byDay[$day][] = $row;
        }
    }

    return $byDay;
}

function flow_nyhetsbrev_sv_date(DateTimeImmutable $day): string
{
    $months = [1 => 'jan', 2 => 'feb', 3 => 'mar', 4 => 'apr', 5 => 'maj', 6 => 'jun', 7 => 'jul', 8 => 'aug', 9 => 'sep', 10 => 'okt', 11 => 'nov', 12 => 'dec'];

    return (int) $day->format('j') . ' ' . ($months[(int) $day->format('n')] ?? '');
}

function flow_nyhetsbrev_href_page(array $query): string
{
    $q = ['p' => 'utskick', 'flik' => 'nyhetsbrev'];
    foreach ($query as $key => $value) {
        if ($value === '' || $value === null) {
            continue;
        }
        $q[(string) $key] = (string) $value;
    }

    return flow_url('index.php?' . http_build_query($q));
}

function flow_nyhetsbrev_status_label(string $status): string
{
    return match ($status) {
        'schemalagd' => 'Schemalagd',
        'skickad' => 'Skickad',
        'skickar' => 'Skickar',
        'pausad' => 'Pausad',
        'avbruten' => 'Avbruten',
        'stoppad' => 'Stoppad',
        'arkiverad' => 'Arkiverad',
        default => 'Utkast',
    };
}

/** @param array<string, mixed> $post */
function flow_nyhetsbrev_audience_json(array $post): string
{
    require_once __DIR__ . '/utskick_gate.php';
    require_once __DIR__ . '/utskick_audience.php';
    $kind = (string) ($post['aud_kind'] ?? 'all');
    if ($kind === 'segment') {
        return json_encode(flow_utskick_audience_spec($post), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    if (!in_array($kind, ['all', 'company', 'product', 'custom'], true)) {
        $kind = 'all';
    }
    $company = (string) ($post['aud_company'] ?? '');
    if (!in_array($company, flow_utskick_company_ids(), true)) {
        $company = '';
    }
    $product = (string) ($post['aud_product'] ?? '');
    if (!in_array($product, array_column(flow_utskick_products(), 1), true)) {
        $product = '';
    }
    $q = trim((string) ($post['aud_q'] ?? ''));
    if (strlen($q) > 40) {
        $q = substr($q, 0, 40);
    }
    $json = json_encode(['kind' => $kind, 'company' => $company, 'product' => $product, 'q' => $q], JSON_UNESCAPED_UNICODE);

    return is_string($json) ? $json : '{"kind":"all","company":"","product":"","q":""}';
}

/** Ikon till kategoriraderna i översikten (egen, så sidan inte beror på layout.php). */
function flow_utskick_icon(string $key): string
{
    $paths = [
        'offert' => '<rect x="5" y="3" width="14" height="18" rx="1"/><path d="M8.5 7h7M8.5 11h2M13.5 11h2M8.5 15h2M13.5 15h2"/>',
        'reminders' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 20a1.9 1.9 0 0 0 3.4 0"/>',
        'mejl' => '<rect x="3" y="5" width="18" height="14" rx="1"/><path d="M3 7l9 6 9-6"/>',
    ];

    return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$key] ?? '') . '</svg>';
}

/**
 * @param array<string, int> $counts
 */
function flow_utskick_hub_html(array $counts, bool $offerAllowed): string
{
    $news = flow_nyhetsbrev_counts();
    $offset = (int) ($_GET['vecka'] ?? 0);
    $monday = flow_nyhetsbrev_week_monday($offset);
    $events = flow_nyhetsbrev_week_events($monday);
    $sunday = $monday->modify('+6 days');
    $today = (new DateTimeImmutable('now', flow_nyhetsbrev_zone()))->format('Y-m-d');
    $names = ['mån', 'tis', 'ons', 'tor', 'fre', 'lör', 'sön'];
    $aktiv = (int) ($counts['Aktiv'] ?? 0);
    $all = (int) ($counts['all'] ?? 0);
    $quoteOn = $offerAllowed && flow_utskick_quote_on();
    $weekUrl = static function (int $next) use ($offset): string {
        $value = $offset + $next;
        $q = ['p' => 'utskick', 'flik' => 'alla'];
        if ($value !== 0) {
            $q['vecka'] = (string) $value;
        }

        return flow_url('index.php?' . http_build_query($q));
    };
    ob_start();
    ?>
<div class="notis-page utsk-hub" data-utskick="hub">
    <header class="crm-top">
        <div class="crm-top-text">
            <p class="apple-eyebrow">Övrigt</p>
            <h1 class="crm-title">Utskick</h1>
        </div>
        <a class="chip" href="<?= e(flow_url('index.php?p=links')) ?>">Övrigt</a>
    </header>
    <?= flow_utskick_flash_html() ?>
    <?= flow_utskick_nav('alla', $offerAllowed) ?>
    <p class="notis-lead">Offerter, påminnelser och nyhetsbrev. Nyhetsbrev kan skrivas och förhandsvisas. Inget massutskick går härifrån.</p>
    <div class="utsk-split">
        <section class="utsk-cats" aria-label="Kategorier">
            <h2 class="utsk-colh">Kategorier</h2>
            <div class="utsk-clist">
                <?php if ($offerAllowed): ?>
                    <a class="utsk-crow" data-kind="offerter" href="<?= e(flow_url('index.php?p=utskick&flik=offerter')) ?>">
                        <span class="utsk-cico" aria-hidden="true"><?= flow_utskick_icon('offert') ?></span>
                        <span class="utsk-ctex"><b>Offerter</b><small>Automatiska offerter är <?= $quoteOn ? 'på' : 'av' ?>. Samma knappar som tidigare.</small></span>
                        <span class="utsk-cstat"><span class="utsk-pill<?= $quoteOn ? ' is-on' : '' ?>"><?= $quoteOn ? 'På' : 'Av' ?></span><em>Öppna</em></span>
                    </a>
                <?php endif; ?>
                <a class="utsk-crow" data-kind="paminnelser" href="<?= e(flow_url('index.php?p=utskick&flik=notiser')) ?>">
                    <span class="utsk-cico" aria-hidden="true"><?= flow_utskick_icon('reminders') ?></span>
                    <span class="utsk-ctex"><b>Påminnelser</b><small>Notiser till slutkund. Mallar för mejl och SMS, oförändrade.</small></span>
                    <span class="utsk-cstat"><span class="utsk-num"><?= (int) $aktiv ?> aktiva av <?= (int) $all ?></span><em>Öppna</em></span>
                </a>
                <a class="utsk-crow" data-kind="nyhetsbrev" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) ?>">
                    <span class="utsk-cico" aria-hidden="true"><?= flow_utskick_icon('mejl') ?></span>
                    <span class="utsk-ctex"><b>Nyhetsbrev</b><small>Utkast, schemalagda och skickade. Skicka är avstängt.</small></span>
                    <span class="utsk-cstat"><span class="utsk-num"><?= (int) $news['utkast'] ?> utkast · <?= (int) $news['schemalagd'] ?> schemalagda</span><em>Öppna</em></span>
                </a>
            </div>
        </section>
        <section class="utsk-cal" aria-label="Veckokalender">
            <div class="utsk-cal-head">
                <h2>Kommande utskick</h2>
                <p>v. <?= e($monday->format('W')) ?> · <?= e(flow_nyhetsbrev_sv_date($monday)) ?> – <?= e(flow_nyhetsbrev_sv_date($sunday)) ?></p>
                <div class="utsk-cal-nav">
                    <a class="chip" href="<?= e($weekUrl(-1)) ?>">Föregående</a>
                    <?php if ($offset !== 0): ?><a class="chip" href="<?= e($weekUrl(-$offset)) ?>">Den här veckan</a><?php endif; ?>
                    <a class="chip" href="<?= e($weekUrl(1)) ?>">Nästa</a>
                </div>
            </div>
            <div class="utsk-week">
                <?php $i = 0; foreach ($events as $day => $items): ?>
                    <div class="utsk-day<?= $day === $today ? ' utsk-today' : '' ?>">
                        <div class="utsk-day-lab">
                            <span class="utsk-day-name"><?= e($names[$i] ?? '') ?></span>
                            <span class="utsk-day-date"><?= e(flow_nyhetsbrev_sv_date($monday->modify('+' . $i . ' days'))) ?></span>
                            <?php if ($day === $today): ?><em>idag</em><?php endif; ?>
                        </div>
                        <?php if ($items === []): ?>
                            <p class="utsk-day-empty">Ledig</p>
                        <?php else: ?>
                            <ul>
                                <?php foreach ($items as $item): ?>
                                    <?php $at = substr((string) ($item['scheduled_at'] ?? ''), 11, 5); ?>
                                    <li>
                                        <a href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) ($item['id'] ?? '')])) ?>">
                                            <b><?= e($at) ?></b> <span><?= e((string) ($item['name'] ?? '')) ?></span>
                                        </a>
                                        <i>Schemalagd</i>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <?php $i++; ?>
                <?php endforeach; ?>
            </div>
            <p class="utsk-foot">Bara schemalagda nyhetsbrev syns här. Offerter och påminnelser skickas när händelsen inträffar.</p>
        </section>
    </div>
</div>
    <?php
    return (string) ob_get_clean();
}

function flow_nyhetsbrev_page(): string
{
    $vy = (string) ($_GET['vy'] ?? 'kampanjer');
    if (!in_array($vy, ['kampanjer', 'redigera', 'forhandsgranska', 'designa', 'mottagare', 'statistik', 'leverans', 'leverantor', 'avprenumeration'], true)) {
        $vy = 'kampanjer';
    }
    $idForUi = (int) ($_GET['id'] ?? 0);
    if ($vy === 'redigera' || $vy === 'mottagare' || $vy === 'leverans' || $vy === 'avprenumeration' || ($vy === 'statistik' && $idForUi > 0)) {
        require_once __DIR__ . '/utskick_ui.php';
    }
    if ($vy === 'leverantor') {
        require_once __DIR__ . '/utskick_leverantor.php';
    }
    $offerAllowed = function_exists('flow_offert_utskick_allowed') && flow_offert_utskick_allowed();
    $id = (int) ($_GET['id'] ?? 0);
    ob_start();
    ?>
<div class="notis-page utsk-news" data-utskick="nyhetsbrev" data-vy="<?= e($vy) ?>">
    <header class="crm-top">
        <div class="crm-top-text">
            <p class="apple-eyebrow">Övrigt</p>
            <h1 class="crm-title">Nyhetsbrev</h1>
        </div>
        <a class="chip" href="<?= e(flow_url('index.php?p=utskick&flik=alla')) ?>">Översikt</a>
    </header>
    <?= flow_utskick_flash_html() ?>
    <?= flow_utskick_nav('nyhetsbrev', $offerAllowed) ?>
    <nav class="utsk-sub" aria-label="Nyhetsbrev">
        <a class="chip<?= $vy === 'kampanjer' ? ' chip-primary is-on' : '' ?>" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) ?>">Kampanjer</a>
        <a class="chip<?= $vy === 'mottagare' ? ' chip-primary is-on' : '' ?>" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'mottagare'])) ?>">Mottagare</a>
        <a class="chip<?= $vy === 'statistik' ? ' chip-primary is-on' : '' ?>" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'statistik'])) ?>">Statistik</a>
        <a class="chip<?= $vy === 'leverans' ? ' chip-primary is-on' : '' ?>" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'leverans'])) ?>">Leverans</a>
        <?php if (function_exists('flow_is_admin') && flow_is_admin()): ?>
            <a class="chip<?= $vy === 'avprenumeration' ? ' chip-primary is-on' : '' ?>" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'avprenumeration'])) ?>">Avprenumeration</a>
            <a class="chip<?= $vy === 'leverantor' ? ' chip-primary is-on' : '' ?>" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'leverantor'])) ?>">Leverantör</a>
        <?php endif; ?>
    </nav>
    <?php
    if ($vy === 'leverantor' && function_exists('flow_utskick_leverantor_html')) {
        echo flow_utskick_leverantor_html();
    } elseif ($vy === 'avprenumeration' && function_exists('flow_utskick_pref_html')) {
        echo flow_utskick_pref_html();
    } elseif ($vy === 'leverans' && function_exists('flow_utskick_leverans_html')) {
        echo flow_utskick_leverans_html();
    } elseif ($vy === 'mottagare') {
        echo flow_nyhetsbrev_audience_html();
    } elseif ($vy === 'statistik') {
        echo flow_nyhetsbrev_stats_html();
    } elseif ($vy === 'forhandsgranska') {
        echo flow_nyhetsbrev_preview_html($id);
    } elseif ($vy === 'designa') {
        require_once __DIR__ . '/utskick_editor.php';
        echo flow_utskick_editor_html($id);
    } elseif ($vy === 'redigera') {
        echo flow_nyhetsbrev_editor_html($id);
    } else {
        echo flow_nyhetsbrev_list_html();
    }
    ?>
</div>
    <?php
    return (string) ob_get_clean();
}

/** @return array<int, true> id på kundens visuella kampanjer (tom när design-kolumnerna inte finns än) */
function flow_nyhetsbrev_visual_ids(bool $reset = false): array
{
    // Cache per request och kund. Bara lyckade läsningar cachas (ett fel ger [] utan att sparas). $reset tömmer den (testerna).
    static $cache = [];
    if ($reset) {
        $cache = [];
    }
    $key = (string) flow_tenant_param();
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $read = flow_nyhetsbrev_read();
    if ($read === null) {
        return [];
    }
    [$pdo] = $read;
    try {
        if (!flow_newsletter_has_design_columns($pdo)) {
            return [];
        }
        $out = [];
        $stmt = $pdo->prepare("SELECT id FROM newsletter_campaigns WHERE tenant_id = ? AND editor = 'design'");
        $stmt->execute([flow_tenant_param()]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable) {
        return [];
    }
    foreach (is_array($ids) ? $ids : [] as $one) {
        $out[(int) $one] = true;
    }

    return $cache[$key] = $out;
}

function flow_nyhetsbrev_list_html(): string
{
    $status = (string) ($_GET['status'] ?? '');
    if (!in_array($status, ['', 'utkast', 'schemalagd', 'skickad'], true)) {
        $status = '';
    }
    $rows = flow_nyhetsbrev_list($status);
    $visual = flow_nyhetsbrev_visual_ids();
    $canVisual = true; // Tabellen skapas (med design-kolumnerna) vid första skrivningen.
    $readForVisual = flow_nyhetsbrev_read();
    if ($readForVisual !== null) {
        try {
            $canVisual = flow_newsletter_has_design_columns($readForVisual[0]);
        } catch (Throwable) {
            $canVisual = false;
        }
    }
    $chip = static function (string $label, string $value) use ($status): string {
        $on = $status === $value;
        $href = flow_nyhetsbrev_href_page(['vy' => 'kampanjer', 'status' => $value]);

        return '<a class="chip' . ($on ? ' chip-primary is-on' : '') . '" href="' . e($href) . '">' . e($label) . '</a>';
    };
    $pick = $canVisual && flow_tenant_param() > 1;
    if ($pick) {
        require_once __DIR__ . '/utskick_segment_ui.php';
    }
    ob_start();
    ?>
<?php if ($pick): ?>
<?= flow_utskick_create_html() ?>
<?php else: ?>
<section class="utsk-panel" data-view="kampanjer">
    <h2 class="notis-section">Ny kampanj</h2>
    <p class="notis-lead">Kampanjen skapas som utkast och brevet byggs i den visuella editorn. Skicka går inte att använda.</p>
    <?php if ($canVisual): ?>
    <form class="utsk-create" method="post" action="<?= e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) ?>" data-create="visuell">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="nyhetsbrev.create">
        <input type="hidden" name="editor" value="design">
        <label>Namn <input name="name" maxlength="120" required autocomplete="off"></label>
        <label>Ämne <input name="subject" maxlength="180" autocomplete="off"></label>
        <button class="btn btn-primary" type="submit">Skapa kampanj</button>
        <button class="btn utsk-send" type="button" disabled aria-disabled="true">Skicka</button>
    </form>
    <?php else: ?>
    <?php // Reserv: bara när den visuella editorn inte går att använda (design-kolumnerna kunde inte läsas). ?>
    <p class="notis-lead" data-create="reserv">Den visuella editorn är inte tillgänglig just nu. Du kan skapa ett utkast med blockeditorn tills vidare.</p>
    <form class="utsk-create" method="post" action="<?= e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) ?>" data-create="block">
        <?= flow_csrf_field() ?>
        <input type="hidden" name="action" value="nyhetsbrev.create">
        <label>Namn <input name="name" maxlength="120" required autocomplete="off"></label>
        <label>Ämne <input name="subject" maxlength="180" autocomplete="off"></label>
        <button class="btn" type="submit">Skapa utkast</button>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>
<div class="utsk-sub" role="navigation" aria-label="Kampanjstatus">
    <?= $chip('Alla', '') ?>
    <?= $chip('Utkast', 'utkast') ?>
    <?= $chip('Schemalagda', 'schemalagd') ?>
    <?= $chip('Skickade', 'skickad') ?>
</div>
<?php if ($rows === []): ?>
    <p class="notis-empty">Inga kampanjer i det här urvalet.</p>
<?php else: ?>
    <ul class="utsk-campaigns">
        <?php foreach ($rows as $row): ?>
            <?php
            $cid = (int) ($row['id'] ?? 0);
            $st = (string) ($row['status'] ?? 'utkast');
            $when = trim((string) ($row['scheduled_at'] ?? ''));
            ?>
            <li class="utsk-campaign">
                <a href="<?= e(flow_nyhetsbrev_href_page(['vy' => isset($visual[$cid]) ? 'designa' : 'redigera', 'id' => (string) $cid])) ?>">
                    <strong><?= e((string) ($row['name'] ?? '')) ?></strong>
                    <span><?= e((string) ($row['subject'] ?? '')) !== '' ? e((string) $row['subject']) : 'Inget ämne' ?></span>
                </a>
                <span class="utsk-status is-<?= e($st) ?>"><?= e(flow_nyhetsbrev_status_label($st)) ?></span>
                <span class="utsk-when"><?= $when !== '' ? e(substr($when, 0, 16)) : 'Inte schemalagd' ?></span>
                <button class="btn utsk-send" type="button" disabled aria-disabled="true">Skicka</button>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<p class="notis-lead">Massutskick är av. Knappen Skicka gör inget.</p>
    <?php
    return (string) ob_get_clean();
}

function flow_nyhetsbrev_editor_html(int $id): string
{
    require_once __DIR__ . '/utskick_gate.php';
    require_once __DIR__ . '/utskick_segment_ui.php';
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return '<p class="notis-empty">Kampanjen finns inte. <a href="' . e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) . '">Till kampanjerna</a></p>';
    }
    $isVisual = (string) ($row['editor'] ?? 'block') === 'design';
    $blocks = $isVisual ? [] : flow_nyhetsbrev_blocks($id);
    $when = trim((string) ($row['scheduled_at'] ?? ''));
    $local = $when !== '' ? str_replace(' ', 'T', substr($when, 0, 16)) : '';
    $self = flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) $id]);
    ob_start();
    ?>
<p class="utsk-back"><a href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'kampanjer'])) ?>">Till kampanjerna</a></p>
<div data-view="editor">
<form class="utsk-meta" method="post" action="<?= e($self) ?>">
    <?= flow_csrf_field() ?>
    <input type="hidden" name="action" value="nyhetsbrev.save">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <label>Namn <input name="name" maxlength="120" required value="<?= e((string) ($row['name'] ?? '')) ?>"></label>
    <label>Ämne <input name="subject" maxlength="180" value="<?= e((string) ($row['subject'] ?? '')) ?>"></label>
    <label>Förtext <input name="preheader" maxlength="180" value="<?= e((string) ($row['preheader'] ?? '')) ?>"></label>
    <label>Kategori
        <?php $mailCategory = (int) ($row['mail_category'] ?? 2) === 3 ? 3 : 2; ?>
        <select name="mail_category">
            <option value="2"<?= $mailCategory === 2 ? ' selected' : '' ?>>Nyhetsbrev</option>
            <option value="3"<?= $mailCategory === 3 ? ' selected' : '' ?>>Viktig information</option>
        </select>
    </label>
    <p class="notis-lead" data-mail-category="varning">Vanliga nyhetsbrev stannar på nyhetsbrev. Viktig information är ett eget val och når även dem som bara sagt nej till nyhetsbrev, till exempel vid ändrade garantivillkor eller pris.</p>
    <label class="chip-opt"><input type="checkbox" name="info_ack" value="1"> Jag väljer viktig information och vet att den når dem som bara avsagt sig nyhetsbrev</label>
    <p class="notis-lead">Mötesbekräftelser och offerter är en egen sorts mejl. De går inte att välja bort och skickas inte härifrån.</p>
    <label>Mottagare
        <select name="aud_kind">
            <?php $aud = json_decode((string) ($row['audience'] ?? ''), true); $audKind = is_array($aud) ? (string) ($aud['kind'] ?? 'all') : 'all'; ?>
            <?php foreach (['all' => 'Alla med mejl', 'company' => 'Bolag', 'product' => 'Produkt', 'custom' => 'Filter'] + (flow_utskick_segment_on() ? ['segment' => 'Segment'] : []) as $key => $label): ?>
                <option value="<?= e($key) ?>"<?= $audKind === $key ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php if (flow_utskick_segment_on()): ?>
    <?= flow_utskick_segment_select($row) ?>
    <?php endif; ?>
    <label>Bolag
        <select name="aud_company">
            <?php $audCo = is_array($aud) ? (string) ($aud['company'] ?? '') : ''; ?>
            <option value="">—</option>
            <?php foreach (flow_utskick_company_labels() as $coId => $coLabel): ?>
            <option value="<?= e($coId) ?>"<?= $audCo === $coId ? ' selected' : '' ?>><?= e($coLabel) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
    $senderOpts = flow_utskick_sender_options(flow_utskick_audience_company((string) ($row['audience'] ?? '')));
    $senderNow = flow_utskick_campaign_from_email($row);
    ?>
    <?php if (count($senderOpts) >= 2): ?>
    <label>Avsändare
        <select name="from_email">
            <?php foreach ($senderOpts as $senderOpt): ?>
            <option value="<?= e($senderOpt) ?>"<?= $senderNow === $senderOpt ? ' selected' : '' ?>><?= e($senderOpt) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php endif; ?>
    <label>Produkt
        <select name="aud_product">
            <?php $audPr = is_array($aud) ? (string) ($aud['product'] ?? '') : ''; ?>
            <option value="">—</option>
            <?php foreach (['sol' => 'Sol', 'batteri' => 'Batteri', 'laddbox' => 'Laddbox'] as $key => $label): ?>
                <option value="<?= e($key) ?>"<?= $audPr === $key ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Tid i veckokalendern <input name="scheduled_at" type="datetime-local" value="<?= e($local) ?>"></label>
    <p class="notis-lead">Tiden sparas bara. Inget mejl skickas. Töm fältet för att göra om kampanjen till utkast.</p>
    <div class="utsk-meta-actions">
        <button class="btn btn-primary" style="min-height:44px" type="submit">Spara</button>
        <a class="btn btn-secondary utsk-link" style="min-height:44px" href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'forhandsgranska', 'id' => (string) $id])) ?>">Förhandsvisning</a>
        <button class="btn btn-secondary utsk-send" style="min-height:44px" type="button" disabled aria-disabled="true">Skicka</button>
    </div>
</form>
<p class="notis-lead">Massutskick är av.</p>
<?php if ($isVisual): ?>
<?php require_once __DIR__ . '/utskick_editor.php'; echo flow_utskick_editor_visual_panel($id); ?>
<?php else: ?>
<?php require_once __DIR__ . '/utskick_editor.php'; echo flow_utskick_to_visual_panel($row); ?>
<div class="utsk-editor">
    <aside class="utsk-palette" aria-label="Block">
        <p>Block</p>
        <?php foreach (['nyhetsbrev' => 'Mall nyhetsbrev', 'erbjudande' => 'Mall erbjudande', 'sasong' => 'Mall säsong'] as $kind => $label): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="nyhetsbrev.block">
                <input type="hidden" name="op" value="template">
                <input type="hidden" name="kind" value="<?= e($kind) ?>">
                <input type="hidden" name="id" value="<?= (int) $id ?>">
                <button class="btn btn-secondary" style="min-height:44px" type="submit"><?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
        <?php foreach (['text' => 'Text', 'image' => 'Bild', 'button' => 'Knapp', 'divider' => 'Avdelare'] as $kind => $label): ?>
            <form method="post" action="<?= e($self) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="nyhetsbrev.block">
                <input type="hidden" name="op" value="add">
                <input type="hidden" name="kind" value="<?= e($kind) ?>">
                <input type="hidden" name="id" value="<?= (int) $id ?>">
                <button class="btn btn-secondary" style="min-height:44px" type="submit"><?= e($label) ?></button>
            </form>
        <?php endforeach; ?>
    </aside>
    <div class="utsk-canvas">
        <?php if ($blocks === []): ?>
            <p class="notis-empty">Inga block ännu. Välj text, bild, knapp eller avdelare.</p>
        <?php endif; ?>
        <?php foreach ($blocks as $block): ?>
            <?php
            $bid = (int) ($block['id'] ?? 0);
            $kind = (string) ($block['kind'] ?? 'text');
            ?>
            <form class="utsk-block" method="post" action="<?= e($self) ?>" data-kind="<?= e($kind) ?>">
                <?= flow_csrf_field() ?>
                <input type="hidden" name="action" value="nyhetsbrev.block">
                <input type="hidden" name="id" value="<?= (int) $id ?>">
                <input type="hidden" name="block_id" value="<?= $bid ?>">
                <div class="utsk-block-head">
                    <span><?= e(flow_nyhetsbrev_kind_label($kind)) ?></span>
                    <span class="utsk-block-ops">
                        <button class="btn btn-secondary" style="min-height:44px" type="submit" name="op" value="up">Upp</button>
                        <button class="btn btn-secondary" style="min-height:44px" type="submit" name="op" value="down">Ner</button>
                        <button class="btn btn-danger" style="min-height:44px" type="submit" name="op" value="delete" onclick="return confirm('Ta bort blocket?')">Ta bort</button>
                    </span>
                </div>
                <?php if ($kind === 'text'): ?>
                    <label>Text <textarea name="body" rows="5" maxlength="8000"><?= e((string) ($block['body'] ?? '')) ?></textarea></label>
                <?php elseif ($kind === 'image'): ?>
                    <label>Bildadress, https <input name="href" value="<?= e((string) ($block['href'] ?? '')) ?>" placeholder="https://"></label>
                    <label>Alt-text <input name="alt_text" maxlength="200" value="<?= e((string) ($block['alt_text'] ?? '')) ?>"></label>
                    <p class="notis-lead">Ingen fil laddas upp. Adressen visas i förhandsvisningen.</p>
                <?php elseif ($kind === 'button'): ?>
                    <label>Knapptext <input name="body" maxlength="120" value="<?= e((string) ($block['body'] ?? '')) ?>"></label>
                    <label>Länk, https <input name="href" value="<?= e((string) ($block['href'] ?? '')) ?>" placeholder="https://"></label>
                <?php else: ?>
                    <hr class="utsk-divider">
                <?php endif; ?>
                <?php if ($kind !== 'divider'): ?>
                    <button class="btn btn-secondary" style="min-height:44px" type="submit" name="op" value="save">Spara block</button>
                <?php endif; ?>
            </form>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
<?php if (function_exists('flow_utskick_editor_extra')) {
    echo flow_utskick_editor_extra($row);
} ?>
</div>
<?php if ((string) ($row['status'] ?? '') === 'utkast'): ?>
<form class="utsk-delete" method="post" action="<?= e($self) ?>" onsubmit="return confirm('Ta bort utkastet?')">
    <?= flow_csrf_field() ?>
    <input type="hidden" name="action" value="nyhetsbrev.delete">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <button class="btn btn-danger" style="min-height:44px" type="submit">Ta bort kampanj</button>
</form>
<?php elseif ((string) ($row['status'] ?? '') !== 'arkiverad'): ?>
<form class="utsk-delete" method="post" action="<?= e($self) ?>" onsubmit="return confirm('Arkivera kampanjen? Mottagare och händelser sparas.')">
    <?= flow_csrf_field() ?>
    <input type="hidden" name="action" value="nyhetsbrev.delete">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <button class="btn btn-secondary" style="min-height:44px" type="submit">Arkivera kampanj</button>
</form>
<?php endif; ?>
    <?php
    return (string) ob_get_clean();
}

function flow_nyhetsbrev_kind_label(string $kind): string
{
    return match ($kind) {
        'image' => 'Bild',
        'button' => 'Knapp',
        'divider' => 'Avdelare',
        default => 'Text',
    };
}

function flow_nyhetsbrev_preview_html(int $id): string
{
    $row = flow_nyhetsbrev_campaign($id);
    if ($row === null) {
        return '<p class="notis-empty">Kampanjen finns inte.</p>';
    }
    if ((string) ($row['editor'] ?? 'block') === 'design') {
        require_once __DIR__ . '/utskick_editor.php';

        return flow_utskick_preview_design_html($row);
    }
    $blocks = flow_nyhetsbrev_blocks($id);
    ob_start();
    ?>
<?php
    $mobile = (string) ($_GET['yta'] ?? '') === 'mobil';
    $desk = flow_nyhetsbrev_href_page(['vy' => 'forhandsgranska', 'id' => (string) $id]);
    $phone = flow_nyhetsbrev_href_page(['vy' => 'forhandsgranska', 'id' => (string) $id, 'yta' => 'mobil']);
    ?>
<p class="utsk-back"><a href="<?= e(flow_nyhetsbrev_href_page(['vy' => 'redigera', 'id' => (string) $id])) ?>">Tillbaka till editorn</a></p>
<p class="notis-lead">Så ser brevet ut. Ingenting skickas. {{fornamn}} visas som Anna här, och blir förnamnet när brevet går. Saknas förnamn används du.</p>
<?php if (count(flow_utskick_sender_options(flow_utskick_audience_company((string) ($row['audience'] ?? '')))) >= 2): ?>
<p class="notis-lead">Avsändare: <?= e(flow_utskick_campaign_from_email($row)) ?></p>
<?php endif; ?>
<p class="utsk-sub">
    <a class="chip<?= $mobile ? '' : ' chip-primary is-on' ?>" href="<?= e($desk) ?>">Dator</a>
    <a class="chip<?= $mobile ? ' chip-primary is-on' : '' ?>" href="<?= e($phone) ?>">Mobil</a>
</p>
<article class="utsk-sheet<?= $mobile ? ' is-mobile' : '' ?>" data-view="<?= $mobile ? 'preview-mobile' : 'preview' ?>">
    <p class="utsk-sheet-subject"><?= e((string) ($row['subject'] ?? '')) !== '' ? e((string) $row['subject']) : 'Inget ämne' ?></p>
    <?php if (trim((string) ($row['preheader'] ?? '')) !== ''): ?>
        <p class="utsk-preheader"><?= e((string) $row['preheader']) ?></p>
    <?php endif; ?>
    <?php if ($blocks === []): ?>
        <p class="notis-empty">Inga block att visa.</p>
    <?php endif; ?>
    <?php foreach ($blocks as $block): ?>
        <?php $kind = (string) ($block['kind'] ?? 'text'); ?>
        <?php if ($kind === 'text'): ?>
            <div class="utsk-sheet-text"><?= nl2br(e(str_replace('{{fornamn}}', 'Anna', (string) ($block['body'] ?? '')))) ?></div>
        <?php elseif ($kind === 'image'): ?>
            <?php $src = (string) ($block['href'] ?? ''); ?>
            <?php if ($src !== '' && preg_match('#^https://#i', $src) === 1): ?>
                <img class="utsk-sheet-img" alt="<?= e((string) ($block['alt_text'] ?? '')) ?>" src="<?= e($src) ?>">
            <?php else: ?>
                <div class="utsk-sheet-ph"><?= e((string) ($block['alt_text'] ?? '') !== '' ? (string) $block['alt_text'] : 'Bild') ?></div>
            <?php endif; ?>
        <?php elseif ($kind === 'button'): ?>
            <?php $href = (string) ($block['href'] ?? ''); ?>
            <?php if ($href !== '' && preg_match('#^https://#i', $href) === 1): ?>
                <a class="utsk-sheet-btn" href="<?= e($href) ?>"><?= e((string) ($block['body'] ?? 'Läs mer')) ?></a>
            <?php else: ?>
                <span class="utsk-sheet-btn"><?= e((string) ($block['body'] ?? 'Läs mer')) ?></span>
            <?php endif; ?>
        <?php else: ?>
            <hr class="utsk-divider">
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="utsk-foot"><?= e(flow_utskick_default('postal')) ?></p>
    <p class="utsk-foot"><a href="#avregistrera">Avregistrera</a></p>
</article>
    <?php
    return (string) ob_get_clean();
}

function flow_nyhetsbrev_audience_html(): string
{
    if (!function_exists('flow_utskick_audience_panel')) {
        require_once __DIR__ . '/utskick_ui.php';
    }
    require_once __DIR__ . '/utskick_segment_ui.php';

    return (flow_utskick_segment_on() ? flow_utskick_segment_panel() : '') . flow_utskick_audience_panel();
}

function flow_nyhetsbrev_stats_html(): string
{
    $id = (int) ($_GET['id'] ?? 0);
    if ($id > 0 && function_exists('flow_utskick_report_html')) {
        return flow_utskick_report_html($id);
    }
    $html = '<section class="utsk-panel"><h2 class="notis-section">Statistik</h2>';
    $html .= '<p class="notis-lead">Siffrorna fylls när utskick är på. Just nu skickas inget.</p><div class="utsk-stats">';
    foreach (['Skickade', 'Öppnade', 'Klick', 'Avregistrerade'] as $label) {
        $html .= '<div class="utsk-stat"><b>—</b><span>' . e($label) . '</span></div>';
    }
    $html .= '</div></section>';

    return $html;
}
