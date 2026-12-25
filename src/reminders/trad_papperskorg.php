<?php

declare(strict_types=1);

/**
 * Ärendets tråd, kontaktfel, aktör, papperskorg och återställning.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_reminder_thread_from_text(string $text): string
{
    if (preg_match('/(?:^|[?&])id=([^&\s]+)/', $text, $m) !== 1) {
        return '';
    }
    return rawurldecode((string) $m[1]);
}

/** Påminnelsen som bara säger att kontakten måste läggas in för hand. */
function flow_reminder_is_contact_fail(array $row): bool
{
    $title = (string) ($row['title'] ?? '');
    $note = (string) ($row['note'] ?? '');

    return str_contains($title, 'Kontakt kunde inte skapas')
        || str_contains($note, 'måste läggas till manuellt i Kontakter');
}

/**
 * Avsändare och ämne för kontakt-misslyckad-påminnelser, läst vid visning. En fråga för alla
 * trådar på sidan (cache per request). Namn eller e-post; tomt namn om adressen är intern eller blockerad.
 *
 * @param list<string> $tids
 * @return array<string, array{name:string,subject:string}>
 */
function flow_reminder_case_sender_lookup(array $tids): array
{
    if ($tids === [] || getenv('FLOW_DISABLE_SQLITE') === '1' || !function_exists('flow_store')) {
        return [];
    }
    try {
        $store = flow_store();
        if (!$store instanceof FlowPdoStore) {
            return [];
        }
        $hits = flow_inbox_messages($store->pdo())->firstSenderForThreads($tids);
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($hits as $tid => $hit) {
        $email = mb_strtolower(trim((string) $hit['from']));
        $name = trim((string) $hit['from_name']);
        $internal = $email !== '' && (
            (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email))
            || (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($email))
        );
        if ($internal) {
            $name = '';
        } elseif ($name === '') {
            $name = $email;
        }
        $out[(string) $tid] = ['name' => $name, 'subject' => trim((string) $hit['subject'])];
    }

    return $out;
}

/** @param list<array<string, mixed>> $rows */
function flow_reminder_contact_fail_preload(array $rows): void
{
    $want = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !flow_reminder_is_contact_fail($row)) {
            continue;
        }
        $tid = flow_reminder_case_thread_id($row);
        if ($tid !== '' && empty($GLOBALS['_FLOW_REMINDER_CF_READY'][$tid])) {
            $want[$tid] = true;
        }
    }
    if ($want === []) {
        return;
    }
    $found = flow_reminder_case_sender_lookup(array_keys($want));
    foreach (array_keys($want) as $tid) {
        $GLOBALS['_FLOW_REMINDER_CF'][$tid] = $found[$tid] ?? null;
        $GLOBALS['_FLOW_REMINDER_CF_READY'][$tid] = true;
    }
}

/** @return array{name:string,subject:string}|null Null när påminnelsen inte är en kontakt-misslyckad eller tråden saknas. */
function flow_reminder_contact_fail_case(array $row): ?array
{
    if (!flow_reminder_is_contact_fail($row)) {
        return null;
    }
    $tid = flow_reminder_case_thread_id($row);
    if ($tid === '') {
        return null;
    }
    flow_reminder_contact_fail_preload([$row]);
    $hit = $GLOBALS['_FLOW_REMINDER_CF'][$tid] ?? null;

    return is_array($hit) && ($hit['name'] !== '' || $hit['subject'] !== '') ? $hit : null;
}

/** «Namn · Ämne» för listan och detaljen, tomt om inget finns. */
function flow_reminder_contact_fail_label(array $row): string
{
    $case = flow_reminder_contact_fail_case($row);
    if ($case === null) {
        return '';
    }
    $name = trim((string) ($row['customer_name'] ?? '')) !== '' ? trim((string) $row['customer_name']) : $case['name'];

    return implode(' · ', array_filter([$name, $case['subject']], static fn (string $v): bool => $v !== ''));
}

/** Senaste påminnelsen som pekar på ett inkorgsärende. */
function flow_reminder_for_thread(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '' || !function_exists('flow_store')) {
        return null;
    }
    $store = flow_store();
    if (!$store instanceof FlowStore) {
        return null;
    }
    $pick = static function (array $row) use ($tid): bool {
        if (trim((string) ($row['thread_id'] ?? '')) !== $tid) {
            return false;
        }
        if (flow_reminder_is_contact_fail($row) || flow_reminder_is_trashed($row)) {
            return false;
        }

        return (int) ($row['id'] ?? 0) > 0;
    };
    if ($store instanceof FlowPdoStore) {
        $stmt = ReminderRepository::prepare($store->pdo(), 'r1055bf18e2');
        $stmt->execute([flow_tenant_param(), $tid]);
        $rows = $stmt->fetchAll();
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $hydrated = flow_hydrate_reminder($row);
            if ($pick($hydrated)) {
                return $hydrated;
            }
        }

        return null;
    }
    $best = null;
    foreach ($store->listReminders(true) as $row) {
        if (!is_array($row) || !$pick($row)) {
            continue;
        }
        if ($best === null || (int) ($row['id'] ?? 0) > (int) ($best['id'] ?? 0)) {
            $best = $row;
        }
    }

    return $best;
}

function flow_reminder_remember_thread(FlowStore $store, int $id, string $tid): void
{
    if ($id < 1 || $tid === '') {
        return;
    }
    $row = $store->getReminder($id);
    if (!is_array($row) || trim((string) ($row['thread_id'] ?? '')) !== '') {
        return;
    }
    try {
        $store->saveReminder($id, ['thread_id' => $tid]);
    } catch (Throwable $e) {
        unset($e);
        return;
    }
    $fresh = $store->getReminder($id);
    if (is_array($fresh)) {
        flow_reminder_domain_close_inbox_case($fresh);
    }
}

function flow_reminder_require_actor(array $row): void
{
    if (!function_exists('flow_company_allowed')) {
        return;
    }
    if (!flow_company_allowed(flow_reminder_company($row))) {
        throw new InvalidArgumentException('Inte behörig.');
    }
}

/** Vem som raderade. Namn, annars e-post, annars inloggningens id. */
function flow_reminder_actor_label(): string
{
    $name = function_exists('flow_who_me_name') ? trim(flow_who_me_name()) : '';
    $email = '';
    if (function_exists('flow_auth_user_email')) {
        $email = trim((string) (flow_auth_user_email() ?? ''));
    }
    if ($email === '' && session_status() === PHP_SESSION_ACTIVE) {
        $email = trim((string) ($_SESSION['flow_email'] ?? ''));
    }
    if ($name !== '' && $email !== '') {
        return $name . ' <' . $email . '>';
    }
    if ($name !== '') {
        return $name;
    }
    if ($email !== '') {
        return $email;
    }
    return 'okänd';
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_reminder_overlay_trash(FlowStore $store, array $row, int $id): array
{
    if (!$store instanceof FlowPdoStore) {
        return $row;
    }
    $stamp = ReminderRepository::trashStamp($store->pdo(), $id);
    $row['deleted_at'] = $stamp['deleted_at'];
    $row['deleted_by'] = $stamp['deleted_by'];

    return $row;
}

/**
 * Mjuk radering. Raden ligger kvar med deleted_at och kan återställas.
 * confirm måste vara true. Anroparen (formuläret) visar dialogen först.
 *
 * @return array<string, mixed>
 */
function flow_reminder_trash(FlowStore $store, int $id, bool $confirm): array
{
    if (!$confirm) {
        throw new InvalidArgumentException('Bekräfta raderingen.');
    }
    if ($id <= 0) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    $row = $store->getReminder($id);
    if (!is_array($row)) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    flow_reminder_require_actor($row);
    if (flow_reminder_is_trashed($row)) {
        return $row;
    }
    $at = flow_now();
    $by = flow_reminder_actor_label();
    if ($store instanceof FlowPdoStore) {
        ReminderRepository::markTrashed($store->pdo(), $id, $at, $by);
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget($store->pdo());
        }
    } else {
        $store->saveReminder($id, [
            'deleted_at' => $at,
            'deleted_by' => $by,
            'updated_at' => $at,
        ]);
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget();
        }
    }
    $fresh = $store->getReminder($id);
    if (!is_array($fresh)) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    $fresh = flow_reminder_overlay_trash($store, $fresh, $id);
    if (trim((string) ($fresh['deleted_at'] ?? '')) === '') {
        $fresh['deleted_at'] = $at;
    }
    if (trim((string) ($fresh['deleted_by'] ?? '')) === '' && $by !== '') {
        $fresh['deleted_by'] = $by;
    }

    return $fresh;
}

/**
 * Systemets egen städning (misslyckad skapning, självtest): raden döljs med deleted_by = 'system', raderas aldrig.
 *
 * @param list<int> $ids
 */
function flow_reminders_trash_system(FlowStore $store, array $ids): int
{
    if (function_exists('flow_data_write_guard')) {
        flow_data_write_guard();
    }
    $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids), static fn (int $id): bool => $id > 0)));
    if ($ids === []) {
        return 0;
    }
    if ($store instanceof FlowPdoStore) {
        if (!function_exists('flow_reminders_sql_trash')) {
            require_once dirname(__DIR__) . '/restore_entities.php';
        }
        $GLOBALS['_FLOW_REMINDER_DELETE_LOCK'] = 1;
        try {
            return flow_reminders_sql_trash($store->pdo(), $ids);
        } finally {
            unset($GLOBALS['_FLOW_REMINDER_DELETE_LOCK']);
        }
    }
    $at = flow_now();
    $n = 0;
    foreach ($ids as $id) {
        $row = $store->getReminder($id);
        if (!is_array($row) || flow_reminder_is_trashed($row)) {
            continue;
        }
        $store->saveReminder($id, ['deleted_at' => $at, 'deleted_by' => 'system', 'updated_at' => $at]);
        $n++;
    }
    if ($n > 0 && function_exists('flow_reminders_count_cache_forget')) {
        flow_reminders_count_cache_forget();
    }

    return $n;
}

/**
 * Tar tillbaka en mjukt raderad påminnelse.
 *
 * @return array<string, mixed>
 */
function flow_reminder_restore(FlowStore $store, int $id): array
{
    if ($id <= 0) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    $row = $store->getReminder($id);
    if (!is_array($row)) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }
    flow_reminder_require_actor($row);
    if (!flow_reminder_is_trashed($row)) {
        return $row;
    }
    $at = flow_now();
    if ($store instanceof FlowPdoStore) {
        ReminderRepository::markRestored($store->pdo(), $id, $at);
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget($store->pdo());
        }
    } else {
        $store->saveReminder($id, [
            'deleted_at' => null,
            'deleted_by' => null,
            'trashed' => false,
            'updated_at' => $at,
        ]);
        if (function_exists('flow_reminders_count_cache_forget')) {
            flow_reminders_count_cache_forget();
        }
    }
    $fresh = $store->getReminder($id);
    if (!is_array($fresh)) {
        throw new InvalidArgumentException('Påminnelsen finns inte.');
    }

    return flow_reminder_overlay_trash($store, $fresh, $id);
}

/**
 * Texten efter «av» i papperskorgen för kund (tenant ≥ 2): «dig» när den inloggade själv raderade, annars namnet, annars
 * e-posten. Tomt för tom, «okänd», «system» och «graph-cutover» (då skrivs ingen «av»). Tar e-posten ur «Namn <e-post>».
 * $meEmail och $meName är valfria (null = inloggad aktör); tester skickar dem. Råtext; använd e() vid HTML.
 */
function flow_trash_by_text(string $by, ?string $meEmail = null, ?string $meName = null): string
{
    $by = trim($by);
    if (in_array(mb_strtolower($by), ['', 'okänd', 'system', 'graph-cutover'], true)) {
        return '';
    }
    $email = '';
    $name = $by;
    if (preg_match('/<([^>]+)>/', $by, $m) === 1) {
        $email = trim($m[1]);
        $name = trim((string) preg_replace('/<[^>]*>/', '', $by));
    } elseif (str_contains($by, '@') && preg_match('/\s/', $by) !== 1) {
        $email = $by;
        $name = '';
    }
    $meEmail ??= function_exists('flow_auth_user_email') ? trim((string) (flow_auth_user_email() ?? '')) : '';
    $meName ??= function_exists('flow_who_me_name') ? trim(flow_who_me_name()) : '';
    $isMe = $email !== ''
        ? $meEmail !== '' && mb_strtolower($email) === mb_strtolower($meEmail)
        : $name !== '' && $meName !== '' && mb_strtolower($name) === mb_strtolower($meName);

    return $isMe ? 'dig' : ($name !== '' ? $name : $email);
}

/** Vyn «Raderade» (?p=reminders&v=raderade): mjukt raderade påminnelser med en Återställ-knapp per rad, ingen popup. */
function flow_reminder_trash_page_html(FlowStore $store, ?string $flash = null, ?string $error = null): string
{
    // Bolagsfiltret i SQL (samma regel som flow_company_allowed), så de 200 raderna är tillåtna rader.
    $companySql = [];
    $companyParams = [];
    $actor = function_exists('flow_actor_companies') ? flow_actor_companies() : null;
    foreach ($actor ?? [] as $co) {
        [$sql, $params] = flow_reminder_company_sql((string) $co);
        $companySql[] = $sql;
        $companyParams = array_merge($companyParams, $params);
    }
    if ($actor !== null && $companySql === []) {
        $companySql = ['1 = 0'];
    }
    $rows = $store instanceof FlowPdoStore ? ReminderRepository::listTrashed($store->pdo(), 200, implode(' OR ', $companySql), $companyParams) : [];
    $action = flow_reminders_url(['v' => 'raderade', 'open' => null]);
    ob_start();
    echo flow_error_html($error);
    ?>
<div class="apple-app crm-app">
    <header class="crm-top">
        <div class="crm-top-text">
            <h1 class="crm-title"><?= e(flow_copy('Raderade påminnelser', 'Papperskorg')) ?></h1>
            <p class="crm-sub"><?= count($rows) ?> <?= e(flow_copy('st', 'i papperskorgen')) ?> · <a href="<?= e(flow_reminders_url(['v' => 'today', 'open' => null])) ?>">Tillbaka till <?= e(flow_copy(mb_strtolower(flow_reminders_app_name()), flow_reminders_app_name())) ?></a></p>
<?php if (flow_copy_core()): ?><p class="lead">Här ligger raderade påminnelser. Återställ en så kommer den tillbaka.</p><?php endif; ?>
        </div>
    </header>
    <?= flow_flash_html($flash) ?>
    <section class="apple-main crm-main">
        <?php if ($rows === []): ?>
            <?php if (flow_copy_core()): ?><div class="empty-first"><p><strong>Papperskorgen är tom.</strong></p><p>Det du raderar hamnar här först, så du kan ångra dig.</p><a class="chip chip-primary crm-add" href="<?= e(flow_reminders_url(['v' => 'today', 'open' => null])) ?>">Till <?= e(flow_reminders_app_name()) ?></a></div><?php else: ?><?= flow_empty_html() ?><?php endif; ?>
        <?php endif; ?>
        <ul class="list apple-list">
            <?php foreach ($rows as $row): ?>
                <?php $rid = (int) ($row['id'] ?? 0); $trashBy = flow_copy_core() ? flow_trash_by_text((string) ($row['deleted_by'] ?? '')) : (string) ($row['deleted_by'] ?? ''); ?>
                <li class="item">
                    <span class="item-main">
                        <strong><?= e((string) ($row['title'] ?? '')) ?></strong>
                        <span class="item-sub">Raderad <?= e((string) ($row['deleted_at'] ?? '')) ?><?php if (trim($trashBy) !== ''): ?> av <?= e($trashBy) ?><?php endif; ?></span>
                    </span>
                    <form method="post" action="<?= e($action) ?>">
                        <?= flow_csrf_field() ?>
                        <input type="hidden" name="action" value="reminder.restore">
                        <input type="hidden" name="id" value="<?= $rid ?>">
                        <button type="submit" class="chip">Återställ</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
</div>
    <?php

    return (string) ob_get_clean();
}

function flow_get_reminder(FlowStore $store, int $id): ?array
{
    $row = $store->getReminder($id);
    if (!is_array($row)) {
        return null;
    }
    if (function_exists('flow_company_allowed') && !flow_company_allowed(flow_reminder_company($row))) {
        return null;
    }

    return $row;
}
