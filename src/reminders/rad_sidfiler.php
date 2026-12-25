<?php

declare(strict_types=1);

/**
 * Kom-ihåg-sidan, ankomst, raden och sidfilerna.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * När ärendet kom in.
 *
 * Kopplat inkorgsärende: tidigaste received_at som inte är en intern anteckning.
 * Tråden är reminders.thread_id, annars id i anteckningens inkorgslänk.
 * Saknas ärende eller tidsstämpel används påminnelsens created_at, då kortet
 * självt kom in. Visas som d/m utan nollor, till exempel 3/10.
 */
/** Påminnelsesidan. Tom p löses som index.php: hemsidan, inte alltid Påminnelser. */
function flow_request_is_reminders_page(): bool
{
    if (!empty($GLOBALS['_FLOW_TICK']) || !empty($GLOBALS['_FLOW_NOTIS_HEAVY_ALLOW'])) {
        return false;
    }
    $given = array_key_exists('p', $_GET) ? trim((string) $_GET['p']) : '';
    if ($given === '') {
        $sapi = (string) ($GLOBALS['_FLOW_SAPI'] ?? PHP_SAPI);
        if ($sapi === 'cli' || $sapi === 'phpdbg') {
            return false;
        }
        $given = function_exists('flow_app_home_slug') ? flow_app_home_slug() : 'reminders';
    }
    $page = function_exists('flow_page_slug') ? flow_page_slug($given) : strtolower($given);

    return $page === 'reminders' || $page === 'reminder';
}

function flow_reminder_case_thread_id(array $row): string
{
    $tid = trim((string) ($row['thread_id'] ?? ''));
    if ($tid === '') {
        $tid = flow_reminder_thread_from_text(flow_reminder_notes_text($row));
    }
    if ($tid === '' || preg_match('/^[A-Za-z0-9_%.\-]+$/', $tid) !== 1) {
        return '';
    }

    return $tid;
}

/** @param list<array<string, mixed>> $rows */
function flow_reminder_arrived_preload(array $rows): void
{
    flow_reminder_contact_fail_preload($rows);
    $want = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = flow_reminder_case_thread_id($row);
        if ($tid === '' || !empty($GLOBALS['_FLOW_REMINDER_ARRIVED_READY'][$tid])) {
            continue;
        }
        $want[$tid] = true;
    }
    if ($want === []) {
        return;
    }
    $found = flow_reminder_arrived_lookup(array_keys($want));
    foreach (array_keys($want) as $tid) {
        $GLOBALS['_FLOW_REMINDER_ARRIVED'][$tid] = (string) ($found[$tid] ?? '');
        $GLOBALS['_FLOW_REMINDER_ARRIVED_READY'][$tid] = true;
    }
}

/**
 * @param list<string> $tids
 * @return array<string, string>
 */
function flow_reminder_arrived_lookup(array $tids): array
{
    $tids = array_values(array_unique(array_filter(
        $tids,
        static fn ($tid): bool => is_string($tid) && $tid !== ''
    )));
    if ($tids === [] || getenv('FLOW_DISABLE_SQLITE') === '1' || !function_exists('flow_store')) {
        return [];
    }
    try {
        $store = flow_store();
        if (!$store instanceof FlowPdoStore) {
            return [];
        }
        $pdo = $store->pdo();
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach (array_chunk($tids, 80) as $chunk) {
        try {
            if (!function_exists('flow_inbox_messages')) {
                require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
            }
            $hits = flow_inbox_messages($pdo)->arrivedForThreads($chunk);
        } catch (Throwable) {
            return [];
        }
        foreach (is_array($hits) ? $hits : [] as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $tid = (string) ($hit['thread_id'] ?? '');
            $at = trim((string) ($hit['arrived'] ?? ''));
            if ($tid !== '' && $at !== '') {
                $out[$tid] = $at;
            }
        }
    }

    return $out;
}

function flow_reminder_arrived_at(array $row): string
{
    $tid = flow_reminder_case_thread_id($row);
    if ($tid !== '') {
        if (empty($GLOBALS['_FLOW_REMINDER_ARRIVED_READY'][$tid])) {
            flow_reminder_arrived_preload([$row]);
        }
        $at = trim((string) ($GLOBALS['_FLOW_REMINDER_ARRIVED'][$tid] ?? ''));
        if ($at !== '') {
            return $at;
        }
    }

    return trim((string) ($row['created_at'] ?? ''));
}

function flow_reminder_arrived_day(array $row): string
{
    $at = flow_reminder_arrived_at($row);
    if ($at === '') {
        return '';
    }
    try {
        return flow_format_created_day($at);
    } catch (Throwable) {
        return '';
    }
}

function flow_reminder_arrived_html(array $row): string
{
    $day = flow_reminder_arrived_day($row);
    if ($day === '') {
        return '';
    }

    return '<p class="item-arrived"><span class="item-arrived-label" aria-label="Inkom ' . e($day) . '">' . e($day) . '</span></p>';
}

/**
 * Stängt listkort: adress, namn, förfallo och bocken. Redigeraren, knuff,
 * taggar och ansvarig byggs bara när kortet är öppet.
 */
function flow_reminder_row_closed(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $open = false;
    $done = !empty($row['completed_at']);
    $flagged = !empty($row['flagged']);
    $dueRaw = (string) ($row['due_at'] ?? '');
    $dueShutLabel = $done
        ? flow_reminder_card_due($row, false)
        : flow_format_due_short($row['due_at'] ?? null);
    $dueShutFull = flow_reminder_due_with_clock($dueShutLabel, $dueRaw);
    $dueShutClock = '';
    if ($dueShutFull !== $dueShutLabel && preg_match('/ (\d{2}:\d{2})$/', $dueShutFull, $dueShutClockMatch) === 1) {
        $dueShutClock = $dueShutClockMatch[1];
    }
    $view = flow_reminder_shown_customer($row);
    $name = flow_reminder_trim_sep((string) ($view['name'] ?? ''));
    $title = trim((string) ($row['title'] ?? ''));
    $street = (string) ($view['street'] ?? '');
    $city = (string) ($view['city'] ?? '');
    $inputAddress = (string) ($view['display'] ?? '');
    $shutAddr = $street !== '' ? $street : ($inputAddress !== '' ? $inputAddress : $title);
    if (function_exists('flow_name_address_card_lines')) {
        $lines = flow_name_address_card_lines($street, $inputAddress, $title);
        $street = (string) ($lines['street'] ?? $street);
        $shutAddr = (string) ($lines['shut'] ?? $shutAddr);
    }
    $street = flow_reminder_trim_sep($street);
    $city = flow_reminder_trim_sep($city);
    $shutAddr = flow_reminder_trim_sep($shutAddr);
    $noteSource = flow_reminder_notes_text($row);
    if (function_exists('flow_name_address_note_header')) {
        $noteSource = flow_name_address_note_header($noteSource, $name);
    }
    $noteHtml = flow_reminder_note_html($noteSource);
    $contactLink = flow_reminder_contact_link_html($row);
    $inkorgLink = flow_reminder_inkorg_link_html($row);
    $tapTotal = flow_reminder_tap_total($row);
    $tapMailLabel = flow_reminder_tap_total_label($row);
    $late = flow_reminder_is_late($row);
    $listAction = flow_reminders_url(['open' => $id]);
    $stamp = flow_reminder_row_stamp($row);
    $checkSvg = '<svg class="check-mark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

    ob_start();
    ?>
    <li class="item<?= $done ? ' is-done' : '' ?><?= $late ? ' is-late' : '' ?><?= $flagged ? ' is-flagged' : '' ?>" id="r-<?= $id ?>" data-id="<?= $id ?>" data-sync-stamp="<?= e($stamp) ?>"<?= !empty($row['_flow_open_extra']) ? ' data-open-extra="1"' : '' ?> data-due-at="<?= e($dueRaw) ?>" data-completed-at="<?= e((string) ($row['completed_at'] ?? '')) ?>">
        <form class="check-form" method="post" action="<?= e($listAction) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="reminder.toggle">
            <input type="hidden" name="id" value="<?= $id ?>">
            <button class="check" type="submit" aria-label="<?= $done ? 'Klar' : 'Markera som klar' ?>"><?= $checkSvg ?></button>
        </form>
        <div class="item-stack">
            <div class="item-headrow item-head-shut">
                <a class="item-main" href="<?= e($listAction) ?>">
                    <div class="item-shut-top">
                        <div class="item-shut-copy">
                            <p class="item-shut-addr"><?= e($shutAddr) ?><?php if ($city !== '' && $shutAddr !== ''): ?><span class="item-shut-city">, <?= e($city) ?></span><?php elseif ($city !== ''): ?><?= e($city) ?><?php endif; ?></p>
                            <?php if ($name !== ''): ?><p class="item-shut-name"><?= e($name) ?></p><?php endif; ?>
                        </div>
                    </div>
                    <?= flow_reminder_desk_face_html($row) ?>
                    <span class="visually-hidden"><?= flow_reminder_title_html_from_view($row, $view, $tapTotal) ?><?php if (!$open && trim((string) ($view['email'] ?? '')) !== ''): ?> <?= e((string) $view['email']) ?><?php endif; ?></span>
                </a>
                <div class="item-shut-meta">
                    <?= flow_reminder_test_chip_html($row) ?>
                    <?php if ($dueShutFull !== ''): ?><span class="item-due-chip"><?= e($dueShutClock !== '' ? $dueShutLabel : $dueShutFull) ?><?php if ($dueShutClock !== ''): ?><span class="item-due-clock"> <?= e($dueShutClock) ?></span><?php endif; ?></span><?php endif; ?>
                    <?php if ($tapTotal > 0): ?><span class="item-tap-total" title="<?= e($tapMailLabel) ?>" aria-label="<?= e($tapMailLabel) ?>"><?= (int) $tapTotal ?></span><?php endif; ?>
                    <?= flow_reminder_call_link((string) ($view['phone'] ?? ''), $done) ?>
                </div>
            </div>
            <?php if ($noteHtml !== ''): ?>
                <div class="item-note"><?= $noteHtml ?></div>
            <?php endif; ?>
            <?php if ($contactLink !== '' || $inkorgLink !== ''): ?>
                <div class="item-link-row"><?= $contactLink ?><?php if ($inkorgLink !== ''): ?><div class="item-inkorg-row"><?= $inkorgLink ?></div><?php endif; ?></div>
            <?php endif; ?>
            <?= flow_reminder_arrived_html($row) ?>
        </div>
    </li>
    <?php
    return (string) ob_get_clean();
}

function flow_reminder_row(array $row, ?bool $open = null): string
{
    $id = (int) ($row['id'] ?? 0);
    $open = $open ?? (flow_reminder_open_id() === $id);
    if (!$open) {
        return flow_reminder_row_closed($row);
    }
    $done = !empty($row['completed_at']);
    $flagged = !empty($row['flagged']);
    $due = flow_format_due_contact($row['due_at'] ?? null);
    $dueRaw = (string) ($row['due_at'] ?? '');
    $dueChip = flow_reminder_due_with_clock(flow_reminder_card_due($row, $open), $dueRaw);
    // Listkortet (stängt): kort datum «14/10». Klockslaget ligger i en egen span
    // så mobilen kan dölja det. Datorn visar datum och tid som förut.
    $dueShutLabel = !empty($row['completed_at'])
        ? flow_reminder_card_due($row, false)
        : flow_format_due_short($row['due_at'] ?? null);
    $dueShutFull = flow_reminder_due_with_clock($dueShutLabel, $dueRaw);
    $dueShutClock = '';
    if ($dueShutFull !== $dueShutLabel && preg_match('/ (\d{2}:\d{2})$/', $dueShutFull, $dueShutClockMatch) === 1) {
        $dueShutClock = $dueShutClockMatch[1];
    }
    $notes = flow_reminder_view_note(flow_reminder_display_note($row));
    $inkorgLink = flow_reminder_inkorg_link_html($row);
    $view = flow_reminder_shown_customer($row);
    $name = $view['name'];
    $title = trim((string) ($row['title'] ?? ''));
    $street = $view['street'];
    $city = $view['city'];
    $inputAddress = $view['display'];
    $shutAddr = $street !== '' ? $street : ($inputAddress !== '' ? $inputAddress : $title);
    if (function_exists('flow_name_address_card_lines')) {
        $lines = flow_name_address_card_lines($street, $inputAddress, $title);
        $street = $lines['street'];
        $inputAddress = $lines['input'];
        $shutAddr = $lines['shut'];
    } elseif ($inputAddress === '') {
        $inputAddress = $title;
    }
    $noteSource = flow_reminder_notes_text($row);
    if (function_exists('flow_name_address_note_header')) {
        $noteSource = flow_name_address_note_header($noteSource, $name);
    }
    $noteHtml = flow_reminder_note_html($noteSource);
    $contactLink = flow_reminder_contact_link_html($row);
    $tapTotal = flow_reminder_tap_total($row);
    $tapMailLabel = flow_reminder_tap_total_label($row);
    $street = flow_reminder_trim_sep($street);
    $city = flow_reminder_trim_sep($city);
    $name = flow_reminder_trim_sep($name);
    $late = flow_reminder_is_late($row);
    $created = flow_format_created_day($row['created_at'] ?? null);
    $listAction = flow_reminders_url(['open' => $id]);
    $checkSvg = '<svg class="check-mark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';

    ob_start();
    ?>
    <li class="item<?= $done ? ' is-done' : '' ?><?= $late ? ' is-late' : '' ?><?= $flagged ? ' is-flagged' : '' ?><?= $open ? ' is-open' : '' ?>" id="r-<?= $id ?>" data-id="<?= $id ?>" data-sync-stamp="<?= e(flow_reminder_row_stamp($row)) ?>"<?= !empty($row['_flow_open_extra']) ? ' data-open-extra="1"' : '' ?> data-due-at="<?= e((string) ($row['due_at'] ?? '')) ?>" data-completed-at="<?= e((string) ($row['completed_at'] ?? '')) ?>">
        <form class="check-form" id="chk-<?= $id ?>" method="post" action="<?= e($listAction) ?>">
            <?= flow_csrf_field() ?>
            <input type="hidden" name="action" value="reminder.toggle">
            <input type="hidden" name="id" value="<?= $id ?>">
            <button class="check" type="submit" aria-label="<?= $done ? 'Klar' : 'Markera som klar' ?>"><?= $checkSvg ?></button>
        </form>
        <div class="item-stack">
            <div class="item-headrow item-head-open"<?= $open ? '' : ' hidden' ?>>
                <form class="item-inline item-main" method="post" action="<?= e($listAction) ?>" data-js="inline">
                    <?= flow_csrf_field() ?>
                    <input type="hidden" name="action" value="reminder.update">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <div class="item-addr-row">
                        <textarea class="item-title box-field" name="address" rows="1" placeholder="Adress" autocomplete="street-address" data-js="grow-note"><?= e($inputAddress) ?></textarea>
                        <?php if ($dueChip !== ''): ?>
                            <button type="button" class="item-due-chip" data-js="collapse-row"><?= e($dueChip) ?></button>
                        <?php endif; ?>
                        <?php if ($due !== ''): ?><span class="item-due-label"><?= e($due) ?></span><?php endif; ?>
                    </div>
                    <div class="item-name-row">
                        <?= flow_reminder_test_chip_html($row) ?>
                        <input class="item-title box-field" type="text" name="customer" value="<?= e($name) ?>" placeholder="Namn" autocomplete="name">
                        <?php if ($tapTotal > 0): ?>
                            <span class="item-tap-total" title="<?= e($tapMailLabel) ?>" aria-label="<?= e($tapMailLabel) ?>"><?= (int) $tapTotal ?></span>
                        <?php endif; ?>
                    </div>
                    <span class="item-note-lbl" aria-hidden="true">Anteckning</span>
                    <textarea class="item-note box-field" name="notes" rows="2" placeholder="Anteckning" data-js="grow-note"><?= e($notes) ?></textarea>
                </form>
            </div>
            <div class="item-headrow item-head-shut"<?= $open ? ' hidden' : '' ?>>
                <a class="item-main" href="<?= e(flow_reminders_url(['open' => $id])) ?>">
                    <div class="item-shut-top">
                        <div class="item-shut-copy">
                            <p class="item-shut-addr"><?= e($shutAddr) ?><?php if ($city !== '' && $shutAddr !== ''): ?><span class="item-shut-city">, <?= e($city) ?></span><?php elseif ($city !== ''): ?><?= e($city) ?><?php endif; ?></p>
                            <?php if ($name !== ''): ?><p class="item-shut-name"><?= e($name) ?></p><?php endif; ?>
                        </div>
                    </div>
                    <?= flow_reminder_desk_face_html($row) ?>
                    <span class="visually-hidden"><?= flow_reminder_title_html_from_view($row, $view, $tapTotal) ?><?php if (!$open && trim((string) ($view['email'] ?? '')) !== ''): ?> <?= e((string) $view['email']) ?><?php endif; ?></span>
                </a>
                <div class="item-shut-meta">
                    <?= flow_reminder_test_chip_html($row) ?>
                    <?php if ($dueShutFull !== ''): ?><span class="item-due-chip"><?= e($dueShutClock !== '' ? $dueShutLabel : $dueShutFull) ?><?php if ($dueShutClock !== ''): ?><span class="item-due-clock"> <?= e($dueShutClock) ?></span><?php endif; ?></span><?php endif; ?>
                    <?php if ($tapTotal > 0): ?><span class="item-tap-total" title="<?= e($tapMailLabel) ?>" aria-label="<?= e($tapMailLabel) ?>"><?= (int) $tapTotal ?></span><?php endif; ?>
                    <?= flow_reminder_call_link((string) ($view['phone'] ?? ''), $done) ?>
                </div>
            </div>
            <?php if (!$open && $noteHtml !== ''): ?>
                <div class="item-note"><?= $noteHtml ?></div>
            <?php endif; ?>
            <?php // Mobil (≤ 600 px): Klarmarkera sitter på Kontakt-raden och skickar det vanliga .check-form-formuläret (form-attributet). Dold på dator. ?>
            <div class="item-link-row<?= $contactLink === '' && $inkorgLink === '' ? ' item-link-row--klar-only' : '' ?>"><?= $contactLink ?><?php if ($inkorgLink !== ''): ?><div class="item-inkorg-row"><?= $inkorgLink ?></div><?php endif; ?><button type="submit" form="chk-<?= $id ?>" class="item-klar"><span class="item-klar-t"><?= $done ? 'Klar' : 'Klarmarkera' ?></span><span class="item-klar-ring" aria-hidden="true"></span></button></div>
            <?= flow_contact_line_html($row, $open) ?>
            <div class="item-extra"<?= $open ? '' : ' hidden' ?>>
                <?php if (!$done): /* Klara: inga kontakt- eller knuffknappar */ ?>
                    <?= flow_reminder_taps_html($row, $listAction) ?>
                    <?= flow_snooze_forms($id, $listAction, $row) ?>
                <?php endif; ?>
                <?= flow_reminder_more_html($row, $listAction, $created, $due) ?>
            </div>
            <?= flow_reminder_arrived_html($row) ?>
        </div>
    </li>
    <?php
    return ob_get_clean();
}

/**
 * Återställning och dubblettstädning anropas från hook, inte från sidans HTML.
 * CLI och hela legacy-listan laddar dem direkt. En lat GET hoppar över ~2 ms.
 * deleted_audit laddar dem själv om hooken ändå körs i en redan laddad process.
 */
function flow_reminders_load_side_files(): void
{
    require_once dirname(__DIR__) . '/reminders_restore.php';
    require_once dirname(__DIR__) . '/reminders_dedupe.php';
}

function flow_reminders_defer_side_files(): bool
{
    if (!empty($GLOBALS['_FLOW_BOOT_ALL']) || !empty($GLOBALS['_FLOW_BOOT_LOADING_FULL'])) {
        return false;
    }
    if (!function_exists('flow_bootstrap_use_lazy') || !flow_bootstrap_use_lazy()) {
        return false;
    }

    return true;
}
