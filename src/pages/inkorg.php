<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/Inbox/Http/InboxPage.php';
flow_inbox_page_boot();
if (!function_exists('flow_ikk_has_reply_draft')) {
    require_once dirname(__DIR__) . '/ikk_ui.php';
}
if (!function_exists('flow_inbox_accounts_for_tenant')) {
    require_once dirname(__DIR__) . '/Inbox/Domain/InboxAccounts.php';
}
if (!function_exists('flow_inkorg_reply_files_script')) {
    require_once dirname(__DIR__) . '/inkorg_reply_files.php';
}

/*
 * Inkorg. Utseende som Påminnelser och Ordrar: kort, chips och en mint primärknapp.
 * Mobil: listan i full bredd; ärendet på egen sida med «← Tillbaka» och fast svarsruta.
 * Inget skickas: svar blir utkast, godkännande = «godkänd, ej skickad».
 */
flow_inkorg_pamin_sweep_page(); // förfallna «påminn om inget svar» öppnar ärendet igen före listorna byggs (skickar inget)
$tags = flow_inkorg_tags();
$part = (string) ($_GET['ix_part'] ?? '');
if (!in_array($part, ['', 'list', 'thread', 'app', 'counts', 'all', 'attachments', 'calendar_suggest', 'presence'], true)) {
    $part = '';
}
if ($part === 'calendar_suggest') {
    require_once dirname(__DIR__) . '/Inbox/Domain/InboxCalendarSuggest.php';
    flow_inbox_calendar_suggest_respond();
}
if ($part === 'presence') {
    require_once dirname(__DIR__) . '/Inbox/Domain/InboxPresence.php';
    flow_inbox_presence_respond();
}
if ($part === 'attachments' && function_exists('flow_inkorg_attachments_respond')) {
    flow_inkorg_attachments_respond();
}
if ((string) ($_GET['intent'] ?? '') === 'kontakt-sok' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
    flow_inkorg_recipient_search_respond(); // Nytt ärende: mottagarsökning, läser bara (src/inkorg/mottagare_sok.php)
}
$flowIxSlot = null;
if (!empty($GLOBALS['_FLOW_IX_SLOT'])) {
    $flowIxSlot = $GLOBALS['_FLOW_IX_SLOT'];
} elseif (in_array($part, ['list', 'counts', 'thread', 'app', 'all'], true) && function_exists('flow_db_slot_acquire')) {
    $flowIxSlot = flow_db_slot_acquire(2);
    if ($flowIxSlot === null && $part === 'thread') {
        $flowIxSlot = 'open';
    }
    if ($flowIxSlot === null) {
        if (function_exists('flow_inkorg_trace_event')) {
            flow_inkorg_trace_event('page.slot_busy', null, ['part' => $part, 'scope' => function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : '']);
        }
        if (function_exists('flow_request_release')) {
            flow_request_release();
        }
        flow_json(['ok' => true, 'busy' => 1, 'retry' => 1, 'stale' => 1]);
    }
    register_shutdown_function(static function () use ($flowIxSlot): void {
        if (function_exists('flow_db_slot_release')) {
            flow_db_slot_release($flowIxSlot);
        }
    });
}
if ($part === 'counts') {
    if (function_exists('flow_timing_begin')) {
        flow_timing_begin();
    }
    $ixWall = microtime(true);
    $ixSql = function_exists('flow_sql_stats') ? (float) flow_sql_stats()['seconds'] : 0.0;
    $bag = flow_inkorg_fast_counts_refresh();
    if (function_exists('flow_inkorg_trace_page')) {
        flow_inkorg_trace_page('counts', [
            'counts' => (array) ($bag['counts'] ?? []),
            'box' => function_exists('flow_inkorg_box') ? flow_inkorg_box() : '',
            'scope' => function_exists('flow_inkorg_list_scope') ? flow_inkorg_list_scope() : '',
            'vyId' => (string) ($_GET['view'] ?? $_GET['vy'] ?? ''),
        ]);
    }
    $ixDb = (function_exists('flow_sql_stats') ? (float) flow_sql_stats()['seconds'] : 0.0) - $ixSql;
    if (function_exists('flow_timing_span')) {
        flow_timing_span('db', $ixDb);
        flow_timing_span('render', max(0, microtime(true) - $ixWall - $ixDb));
    }
    flow_json([
        'ok' => true,
        'counts' => (array) ($bag['counts'] ?? []),
        'unread' => (int) ($bag['unread'] ?? 0),
        'fresh' => (int) ($bag['fresh'] ?? 0),
        'box' => function_exists('flow_inkorg_box') ? flow_inkorg_box() : '',
    ]);
}
if ($part === 'app') {
    unset($_GET['id']);
}
if (function_exists('flow_timing_begin')) {
    flow_timing_begin();
}
$ixWall = microtime(true);
$ixSql = function_exists('flow_sql_stats') ? (float) flow_sql_stats()['seconds'] : 0.0;
$flowAllCounts = null;
$flowAppCounts = null;
if ($part === 'app' && function_exists('flow_inkorg_fast_counts_refresh')) {
    $flowAppCounts = flow_inkorg_fast_counts_refresh();
}
try {
    if (function_exists('flow_inkorg_design_boot')) {
        flow_inkorg_design_boot();
    }
    $prepareAs = ($part === 'list' || $part === 'all') ? 'list' : ($part === 'thread' ? 'thread' : '');
    $ixPrepT = microtime(true);
    $fast = flow_inkorg_fast_prepare(false, $prepareAs);
    if (function_exists('flow_timing_add')) {
        flow_timing_add('ix_prep', microtime(true) - $ixPrepT); // KOM-176: lista/tråd hämtas (SQL + projektion)
    }
} catch (Throwable $e) {
    if (function_exists('flow_inkorg_trace_event')) {
        flow_inkorg_trace_event('page.prepare_throw', $e, ['part' => $part]);
    }
    if ($part === 'thread' && function_exists('flow_inkorg_thread_part_fail')) {
        flow_inkorg_thread_part_fail($e, 'ix_open');
    }
    throw $e;
}
$flowIxJsonView = function_exists('flow_inkorg_design_json_view')
    ? flow_inkorg_design_json_view((string) ($fast['vyId'] ?? ''))
    : (string) ($fast['vyId'] ?? '');
if ($part === 'all' && function_exists('flow_inkorg_fast_counts_ready')) {
    // Samma vakt som i prepare: en obekräftad alla-noll-påse ritas inte när listan har rader (klicktest p1 steg 3/4/6).
    $readyCounts = flow_inkorg_counts_for_page(flow_inkorg_fast_counts_ready(
        is_array($fast['menu'] ?? null) ? $fast['menu'] : [],
        (string) ($fast['box'] ?? ''),
        (string) ($fast['me'] ?? '')
    ), (int) ($fast['total'] ?? 0));
    $readyMap = is_array($readyCounts['counts'] ?? null) ? $readyCounts['counts'] : [];
    if ((int) ($readyCounts['at'] ?? 0) > 0 && $readyMap !== []) {
        $flowAllCounts = $readyCounts;
    }
}
$flowAllThread = false;
if ($part === 'all') {
    if (is_array($flowAllCounts)) {
        if (is_array($flowAllCounts['counts'] ?? null)) {
            $fast['counts'] = $flowAllCounts['counts'];
        }
        $fast['counts_fresh'] = (int) ($flowAllCounts['fresh'] ?? 0);
        $GLOBALS['_FLOW_INKORG_UNREAD'] = (int) ($flowAllCounts['unread'] ?? ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0));
    }
    $wantId = trim((string) ($_GET['id'] ?? ''));
    if ($wantId === '' && preg_match('/data-ix-id="([^"]+)"/', (string) ($fast['html'] ?? ''), $flowAllMatch) === 1) {
        $wantId = html_entity_decode($flowAllMatch[1], ENT_QUOTES);
    }
    if ($wantId !== '') {
        $_GET['id'] = $wantId;
        try {
            $threadFast = flow_inkorg_fast_prepare(false, 'thread');
            $fast['open'] = $threadFast['open'] ?? null;
            $fast['panel'] = $threadFast['panel'] ?? [];
            $flowAllThread = is_array($fast['open']);
        } catch (Throwable $e) {
            if (function_exists('flow_inkorg_trace_event')) {
                flow_inkorg_trace_event('page.all_thread_catch', $e);
            }
            $fast['open'] = null;
            $fast['panel'] = [];
        }
    }
}
if (function_exists('flow_inkorg_trace_page')) {
    flow_inkorg_trace_page($part, $fast);
}
$ixDb = (function_exists('flow_sql_stats') ? (float) flow_sql_stats()['seconds'] : 0.0) - $ixSql;
if ($part === 'all' && !$flowAllThread) {
    if (function_exists('flow_timing_span')) {
        flow_timing_span('db', $ixDb);
        flow_timing_span('render', max(0, microtime(true) - $ixWall - $ixDb));
    }
    flow_json([
        'ok' => true,
        'html' => (string) ($fast['html'] ?? ''),
        'range' => (string) ($fast['range'] ?? ''),
        'total' => (int) ($fast['total'] ?? 0),
        'page' => (int) ($fast['page'] ?? 1),
        'pages' => (int) ($fast['pages'] ?? 1),
        'counts' => (array) ($fast['counts'] ?? []),
        'counts_fresh' => (int) ($fast['counts_fresh'] ?? 0),
        'unread' => (int) ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0),
        'title' => (string) ($fast['view']['name'] ?? 'Inkorg'),
        'view' => $flowIxJsonView,
        'box' => (string) ($fast['box'] ?? ''),
        'typ' => (string) ($fast['typ'] ?? ''),
        'stale' => 0,
        'thread' => null,
    ]);
}
if ($part === 'list') {
    if (function_exists('flow_timing_span')) {
        flow_timing_span('db', $ixDb);
        flow_timing_span('render', max(0, microtime(true) - $ixWall - $ixDb));
    }
    flow_json([
        'ok' => true,
        'html' => (string) $fast['html'],
        'range' => (string) $fast['range'],
        'total' => (int) ($fast['total'] ?? 0),
        'page' => (int) ($fast['page'] ?? 1),
        'pages' => (int) ($fast['pages'] ?? 1),
        'counts' => (array) $fast['counts'],
        'counts_fresh' => (int) ($fast['counts_fresh'] ?? 0),
        'unread' => (int) ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0),
        'title' => (string) ($fast['view']['name'] ?? 'Inkorg'),
        'view' => $flowIxJsonView,
        'box' => (string) $fast['box'],
        'typ' => (string) $fast['typ'],
        'stale' => 0,
    ]);
}
$me = (string) $fast['me'];
$box = (string) $fast['box'];
$vyId = (string) $fast['vyId'];
$view = is_array($fast['view']) ? $fast['view'] : ['id' => $vyId, 'name' => 'Inkorg', 'filter' => []];
$typ = (string) $fast['typ'];
$sok = (string) $fast['q'];
$filtered = (bool) $fast['filtered'];
$counts = (array) $fast['counts'];
$open = is_array($fast['open']) ? $fast['open'] : null;
$readonly = function_exists('flow_inkorg_box_readonly') && flow_inkorg_box_readonly();
if ($open !== null && (string) ($open['company'] ?? '') !== '' && (string) $open['company'] !== $box) {
    $open = null;
}
$ixPrefetch = function_exists('flow_request_is_prefetch') && flow_request_is_prefetch();
$readOnOpenHtml = $open !== null
    && !in_array($part, ['thread', 'all'], true)
    && !$ixPrefetch
    && flow_inkorg_is_unread($open, $me)
    && (string) ($open['import_source'] ?? '') !== 'helpscout_import';
$panelThreads = is_array($fast['panel'] ?? null) ? $fast['panel'] : [];
if (is_array($open)) {
    $known = false;
    foreach ($panelThreads as $t) {
        if ((string) ($t['id'] ?? '') === (string) $open['id']) {
            $known = true;
            break;
        }
    }
    if (!$known) {
        $panelThreads[] = $open;
    }
}
if (!in_array($part, ['thread', 'all'], true) && is_array($open) && function_exists('flow_hs_import_related_threads')) {
    $relEmail = mb_strtolower((string) ($open['first']['from'] ?? $open['last']['from'] ?? ''));
    $panelThreads = array_merge($panelThreads, flow_hs_import_related_threads($relEmail, (string) $open['id']));
}
if (($part === 'thread' || $part === 'all') && is_array($open) && count($panelThreads) > 24) {
    $openKeep = (string) $open['id'];
    $keptPanel = [];
    $restPanel = [];
    foreach ($panelThreads as $panelRow) {
        if (!is_array($panelRow)) {
            continue;
        }
        if ((string) ($panelRow['id'] ?? '') === $openKeep) {
            $keptPanel[] = $panelRow;
        } else {
            $restPanel[] = $panelRow;
        }
    }
    $panelThreads = array_merge($keptPanel, array_slice($restPanel, 0, max(0, 24 - count($keptPanel))));
}
$scope = (string) ($fast['scope'] ?? 'allas');
$ko = function_exists('flow_inkorg_queue') ? flow_inkorg_queue() : (string) ($fast['ko'] ?? '');
$produkt = function_exists('flow_inkorg_produkt_filter') ? flow_inkorg_produkt_filter() : (string) ($fast['produkt'] ?? '');
$keep = ['p' => 'inkorg', 'view' => $flowIxJsonView, 'scope' => $scope, 'ko' => $ko, 'produkt' => $produkt, 'q' => $sok, 'box' => $box, 'ansvarig' => (string) ($_GET['ansvarig'] ?? ''), 'alder' => (string) ($_GET['alder'] ?? '')];
if (function_exists('flow_inkorg_design_keep')) {
    $designKeep = flow_inkorg_design_keep($box);
    if (is_array($designKeep)) {
        $keep = $designKeep;
    }
}
$q = fn(array $over) => e(flow_url('index.php?' . http_build_query(array_filter(array_merge($keep, $over), fn($v) => $v !== '' && $v !== null))));
$sources = array_filter((array) ($fast['sources'] ?? []), fn($n, $s) => preg_match('/^(test)/', (string) $s) === 1, ARRAY_FILTER_USE_BOTH);
$name = fn(array $m) => (string) (($m['from_name'] ?? '') !== '' ? $m['from_name'] : $m['from']);
$staff = is_array($fast['staff'] ?? null) ? $fast['staff'] : flow_inkorg_staff();
$ownerName = fn(string $id) => (string) ($staff[$id] ?? ((function_exists('flow_who_person_by_id') ? flow_who_person_by_id($id) : null)['name'] ?? $id));
$initials = function (string $id) use ($ownerName): string {
    $n = trim($ownerName($id));
    $p = array_values(array_filter(preg_split('/\s+/u', $n) ?: []));
    return mb_strtoupper(count($p) > 1 ? mb_substr($p[0], 0, 1) . mb_substr($p[1], 0, 1) : mb_substr($p[0] ?? '', 0, 2));
};
$contactHits = $sok !== '' ? flow_inkorg_contact_hits(flow_inkorg_contacts(), $sok) : [];
$actionLabel = ['arkivera' => 'Arkivera', 'radera' => 'Radera (föreslås)'];
$post = e(flow_url('index.php?p=inkorg'));
$hidden = '<input type="hidden" name="view" value="' . e($flowIxJsonView) . '">';
$csrf = flow_csrf_field();
$title = (string) ($view['name'] ?? 'Inkorg');
$canApprove = flow_inkorg_can_approve();
$menuViews = is_array($fast['menu'] ?? null) ? $fast['menu'] : [];
$eyebrow = flow_company_label_for_ui((string) $box) ?: 'Mejl';
$threadReadonly = $readonly;

ob_start();
if ($part !== 'thread' && $part !== 'all'):
?>
<?php
/* Vilket kort som ligger kvar efter ett statusbyte (ixLeaveKeep i skriptet). Namnvarianterna är samma som vypredikatet använder. */
$ixDesign = function_exists('flow_inkorg_design_public') ? flow_inkorg_design_public() : [];
$ixTab = (string) ($ixDesign['view'] ?? $flowIxJsonView);
$ixAnsvarig = (string) ($ixDesign['ansvarig'] ?? 'alla');
$ixPeople = [];
if (function_exists('flow_inkorg_view_person_needles')) {
    $ixIds = array_keys(function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : []);
    $ixIds[] = (string) ($fast['me'] ?? '');
    foreach (array_unique(array_filter(array_map('strval', $ixIds), static fn (string $v): bool => trim($v) !== '')) as $ixPid) {
        $ixPeople[$ixPid] = array_values(array_map(
            static fn (string $n): string => mb_strtolower(str_replace(' ', '', trim($n))),
            flow_inkorg_view_person_needles($ixPid)
        ));
    }
}
$ixMe = (string) ($fast['me'] ?? '');
// Kontaktkortets «Nytt ärende» (nytt=<contact_id>): förifylld och öppen dialog. Främmande kontakt ger tom förifyllning.
$ixNewPre = function_exists('flow_inkorg_newcase_prefill') ? flow_inkorg_newcase_prefill((string) ($_GET['nytt'] ?? '')) : [];
?>
<div class="apple-app crm-app ix ix-nd<?= flow_copy_core() ? ' ix-nd-fold' : '' ?><?= $open ? ' is-open' : '' ?>" id="ix" data-ix-box="<?= e($box) ?>" data-ix-view="<?= e($flowIxJsonView) ?>" data-ix-tab="<?= e($ixTab) ?>" data-ix-ansvarig="<?= e($ixAnsvarig) ?>" data-ix-me="<?= e($ixMe) ?>" data-ix-today="<?= e(date('Y-m-d')) ?>" data-ix-people="<?= e((string) json_encode($ixPeople, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>" data-ix-staff="<?= e((string) json_encode(function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>"<?= $open ? ' data-ix-open="' . e((string) $open['id']) . '"' : '' ?><?= $readOnOpenHtml ? ' data-ix-read-on-open="1"' : '' ?>>
<?php if (!flow_inkorg_send_enabled()): ?>
<div class="ix-banner" role="status">⏸ Utskick är avstängt. Svar sparas som utkast och väntar på godkännande.</div>
<?php endif; ?>
<?= function_exists('flow_inkorg_grok_banner_html') ? flow_inkorg_grok_banner_html() : '' ?>
<?= flow_inkorg_sidebar_html($vyId, 'inkorg', $counts, $ixNewPre) ?>

<?php
$queueCounts = is_array($fast['queues'] ?? null) ? $fast['queues'] : [];
$ixShowNewCase = !$readonly && flow_inkorg_show_new_case();
$ixListHtml = (string) ($fast['html'] ?? '');
$ixUnreadRows = substr_count($ixListHtml, 'data-ix-unread="1"');
$ixListTotal = (int) ($fast['total'] ?? 0);
echo flow_inkorg_design_bars_html($counts, $queueCounts, $box, $ixShowNewCase, $ixListTotal, $ixUnreadRows);
// Sidopanelen: mapparna ligger i chromens .side-slot (docs/design.md). Vyraden i sidan är mobilens segment.
if (function_exists('flow_side_slot_set')) {
    $ixUnreadAll = function_exists('flow_inkorg_unread_count') ? (int) flow_inkorg_unread_count() : 0;
    flow_side_slot_set(flow_inkorg_design_side_html($counts, $queueCounts, $box, (string) $vyId, $ixUnreadAll));
}
?>

<div class="ix-split">
<section class="ix-list" id="ix-list" aria-label="Ärenden" data-ix-post="<?= $post ?>" data-ix-q="<?= e($sok) ?>"<?= flow_copy_attr() ?>>
<?= $csrf ?>
<?= function_exists('flow_mail_queue_banner_html') ? flow_mail_queue_banner_html() : '' ?>
<?php if (!$open): ?><div class="ix-flash"><?= flow_flash_html($flash ?? null) ?><?= flow_error_html($error ?? null) ?></div><?php endif; ?>
<?php $ixEgnaUnknown = function_exists('flow_egna_me_id') && flow_egna_me_id() === ''; ?>
<p class="ix-muted" role="status" data-ix-egna-fallback="1" data-ix-egna-unknown="<?= $ixEgnaUnknown ? '1' : '0' ?>"<?= ($scope === 'egna' && $ixEgnaUnknown) ? '' : ' hidden' ?>>Din e-postadress finns inte i personregistret, visar alla</p>
<?php if (!empty($fast['search_widened'])): ?>
<p class="ix-muted" role="status">Inget bland dina ärenden. Träffar hos andra medarbetare.</p>
<?php endif; ?>
<?php if ($ko === 'mina' && (int) ($fast['total'] ?? 0) === 0 && (function_exists('flow_egna_me_id') ? flow_egna_me_id() : '') === ''): ?>
<p class="ix-muted" role="status">Ingen person vald. Mina är tom tills du väljer vem du är.</p>
<?php endif; ?>
<?php if ($contactHits): ?>
<div class="ix-contacts" aria-label="Kontakter som matchar"><strong>Kontakter</strong>
    <?php foreach ($contactHits as $c):
        $hitEmail = '';
        foreach ((array) ($c['emails'] ?? []) as $em) {
            $em = trim((string) $em);
            if ($em !== '') {
                $hitEmail = $em;
                break;
            }
        }
    ?><div><a href="<?= e(flow_kontakt_page_url((string) ($c['contact_id'] ?? ''), $hitEmail)) ?>"><?= e((string) ($c['name'] !== '' ? $c['name'] : $hitEmail)) ?></a> <span class="ix-muted"><?= e($hitEmail) ?></span></div><?php endforeach; ?>
</div>
<?php endif; ?>
<div id="ix-items-wrap"><?= $fast['html'] ?></div>
<?php foreach ($sources as $src => $n): ?>
<form method="post" action="<?= $post ?>" class="ix-testdata" onsubmit="return confirm('Ta bort alla <?= (int) $n ?> testmejl från <?= e((string) $src) ?>?')">
    <?= $csrf ?><input type="hidden" name="action" value="inkorg.clear_source"><input type="hidden" name="source" value="<?= e((string) $src) ?>">
    <span>Testdata: <?= (int) $n ?> mejl från <?= e((string) $src) ?></span><button class="ix-btn" type="submit">Rensa testdata</button>
</form>
<?php endforeach; ?>
</section>
<?php endif; ?>

<section class="ix-conv" id="ix-conv" aria-label="Ärende">
<?php if (!$open): ?>
<div class="ix-cmain">
    <div class="empty ix-empty">
        <p>Inget ärende valt.</p>
        <p class="ix-empty-hint">Välj ett mejl i listan så visas det här.</p>
    </div>
</div>
<aside class="ix-cust ix-side ix-cust-empty" aria-label="<?= e(flow_copy('Kund', 'Kontakt')) ?>"><h3><?= e(flow_copy('Kund', 'Kontakt')) ?></h3><p class="ix-muted"><?= e(flow_copy('Ingen kund vald.', 'Ingen kontakt vald.')) ?></p></aside>
<?php elseif (flow_inkorg_is_junk($open)): ?>
<?= flow_inkorg_junk_html($open, $post, $csrf . $hidden, $q(['id' => '']), flow_flash_html($flash ?? null) . flow_error_html($error ?? null)) ?>
<?php else:
try {
    // KOM-176: Server-Timing-spann för ärenderenderingen: ix_head (kund, kontakt, offertstatus), ix_quote (offertvyn), ix_msgs (mejlen), ix_side (svar och kundkort).
    $ixLapT = microtime(true);
    $ixLap = static function (string $name) use (&$ixLapT): void {
        $now = microtime(true);
        if (function_exists('flow_timing_add')) {
            flow_timing_add($name, $now - $ixLapT);
        }
        $ixLapT = $now;
    };
    $ixBag = flow_inkorg_thread_view_bag($open);
    $open['last'] = $ixBag['last'];
    $open['first'] = $ixBag['first'];
    $open['messages'] = $ixBag['messages'];
    $open['drafts'] = $ixBag['drafts'];
    $open['tags'] = $ixBag['tags'];
    $ixSubject = (string) $ixBag['subject'];
    $last = $open['last']; $l = (array) ($last['labels'] ?? []); $cust = flow_inkorg_customer($open, $panelThreads); $contact = function_exists('flow_inkorg_panel_contact') ? flow_inkorg_panel_contact($open) : flow_inkorg_contact_for_thread($open);
    $viewMsgs = flow_inkorg_thread_view_messages((array) $open['messages']);
    $msgTotal = count($viewMsgs);
    $msgCap = function_exists('flow_inkorg_thread_message_cap') ? flow_inkorg_thread_message_cap() : 200;
    $showAllMsgs = (string) ($_GET['alla'] ?? '') === '1';
    if (!$showAllMsgs && $msgTotal > $msgCap) {
        $viewMsgs = array_slice($viewMsgs, 0, $msgCap);
    }
    $ixAttPartial = in_array($part, ['thread', 'all', 'list', 'app', 'counts'], true);
    $ixAttBlocked = function_exists('flow_page_blocks_external') && flow_page_blocks_external();
    if (function_exists('flow_inkorg_thread_attachments_fill') && !$ixAttPartial && !$ixAttBlocked) {
        $viewMsgs = flow_inkorg_thread_attachments_fill($viewMsgs);
    }
    // Påminnelsen för ärendet (högst en) och datumgränserna för datumfälten. Ett fel visar ingen påminnelse, sidan fungerar ändå.
    $pam = null;
    $pamShown = false;
    try {
        $pam = function_exists('flow_inkorg_pamin_badge') ? flow_inkorg_pamin_badge((string) $open['id'], $open) : null;
    } catch (Throwable) {
        $pam = null;
    }
    $pamMin = (new DateTimeImmutable(flow_inkorg_pamin_today(), flow_inkorg_pamin_zone()))->modify('+1 day')->format('Y-m-d');
    $pamMax = (new DateTimeImmutable(flow_inkorg_pamin_today(), flow_inkorg_pamin_zone()))->modify('+1 year')->format('Y-m-d');
    // Märket under det skickade svaret: «◷ Påminnelse … om inget svar» och Ändra (nytt datum eller ta bort) via serverdelen.
    $pamBadge = static function (array $pam, bool $edit) use ($post, $csrf, $hidden, $pamMin, $pamMax, $open): string {
        $t = e((string) $open['id']);
        $html = '<div class="ix-pamin-badge"><span class="ix-pamin-mark">◷ ' . e((string) $pam['label']) . '</span>';
        if (!$edit) {
            return $html . '</div>';
        }
        $html .= '<details class="ix-pamin-edit"><summary>Ändra</summary>'
            . '<form method="post" action="' . $post . '" class="ix-pamin-form" data-ix-pamin="edit">' . $csrf . $hidden
            . '<input type="hidden" name="action" value="inkorg.pamin_change"><input type="hidden" name="thread" value="' . $t . '">'
            . '<div class="ix-pamin-chips" role="radiogroup" aria-label="Nytt datum för påminnelsen">'
            . '<label class="ix-pamin-chip"><input type="radio" name="pamin" value="2d"><span>2 dagar</span></label>'
            . '<label class="ix-pamin-chip"><input type="radio" name="pamin" value="3d"><span>3 dagar</span></label>'
            . '<label class="ix-pamin-chip"><input type="radio" name="pamin" value="1w"><span>1 vecka</span></label>'
            . '<label class="ix-pamin-chip"><input type="radio" name="pamin" value="custom"><span>Eget datum…</span></label>'
            . '<input type="date" name="pamin_date" class="ix-pamin-date" min="' . $pamMin . '" max="' . $pamMax . '" hidden data-ix-pamin-date aria-label="Nytt datum">'
            . '</div><button class="ix-btn is-primary" type="submit">Spara datum</button></form>'
            . '<form method="post" action="' . $post . '" class="ix-pamin-form" onsubmit="return confirm(\'Ta bort påminnelsen?\')">' . $csrf . $hidden
            . '<input type="hidden" name="action" value="inkorg.pamin_delete"><input type="hidden" name="thread" value="' . $t . '">'
            . '<button class="ix-btn is-danger" type="submit">Ta bort påminnelsen</button></form></details>';

        return $html . '</div>';
    };

    $items = [];
    $seq = 0;
    foreach ($viewMsgs as $m) { $items[] = ['at' => (string) $m['received_at'], 'seq' => $seq++, 'm' => $m]; }
    foreach ($open['drafts'] as $d) { $items[] = ['at' => (string) $d['created_at'], 'seq' => $seq++, 'd' => $d]; }
    usort($items, static function (array $a, array $b): int {
        $cmp = strcmp($b['at'], $a['at']);
        return $cmp !== 0 ? $cmp : ($a['seq'] <=> $b['seq']);
    });
    $when = function (string $iso): string { $d = flow_inkorg_list_time($iso); return str_contains($d, ':') ? $d : $d . ' ' . date('H:i', strtotime($iso) ?: time()); };
    $curType = flow_inkorg_type_url((string) ($l['type'] ?? ''));
    $typeKnown = in_array($curType, flow_inkorg_type_list(), true);
    $statusFace = flow_inkorg_status_face((string) $open['status']);
    $statusChip = flow_inkorg_status_chip($open);
    $faceClass = (string) $statusChip['class'];
    $parkDay = '';
    $parkRaw = flow_inkorg_park_until($open);
    if ($parkRaw !== '') {
        $parkTs = strtotime($parkRaw);
        $parkDay = $parkTs !== false ? date('Y-m-d', $parkTs) : '';
    }
    $pillText = (string) $statusChip['label'];
    $pillPlain = (string) preg_replace('/\s*▾$/u', '', $pillText);
    $assigneeId = (string) ($open['assignee'] ?? '');
    $assigneeLabel = $assigneeId === '' ? 'Ingen' : $ownerName($assigneeId);
    $assigneeIni = $assigneeId === '' ? '–' : $initials($assigneeId);
    $tagNames = [];
    foreach ($tags as $tid => $tg) {
        if (in_array($tid, $open['tags'], true) && flow_inkorg_tag_selectable((string) $tid)) {
            $tagNames[] = (string) $tg['name'];
        }
    }
    $typeSum = $curType !== '' ? $curType : 'Oklassad';
    $tagSum = $tagNames !== [] ? implode(', ', $tagNames) : 'Inga etiketter';
    $ktId = '';
    if (is_array($contact)) {
        $ktId = trim((string) ($contact['id'] ?? $contact['contact_id'] ?? ''));
    }
    $ktUrl = flow_kontakt_page_url($ktId, (string) ($cust['email'] ?? ''));
    $caseCompany = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($open) : '';
    $parkMin = (new DateTimeImmutable('now', new DateTimeZone('Europe/Stockholm')))->format('Y-m-d');
    $boxCust = function_exists('flow_inkorg_contact_box')
        ? flow_inkorg_contact_box($open, is_array($contact) ? $contact : null, $cust)
        : ['emails' => is_array($contact) ? array_values((array) ($contact['emails'] ?? [])) : [(string) ($cust['email'] ?? '')], 'phone' => is_array($contact) ? (string) ($contact['mobile'] ?? '') : (string) ($cust['phone'] ?? '')];
    $companyName = static function (string $name): bool {
        return function_exists('flow_auto_company_name') && flow_auto_company_name($name);
    };
    $custName = '';
    $solePanel = function_exists('flow_contacts_sole') && flow_contacts_sole();
    if ($solePanel) {
        $custName = is_array($contact) ? trim((string) ($contact['name'] ?? '')) : '';
        $labelEmails = [];
        foreach ((array) ($boxCust['emails'] ?? []) as $em) {
            if (is_scalar($em) && trim((string) $em) !== '') {
                $labelEmails[] = trim((string) $em);
            }
        }
        if (trim((string) ($cust['email'] ?? '')) !== '') {
            $labelEmails[] = trim((string) $cust['email']);
        }
        if (function_exists('flow_contacts_sole_finish_display_name')) {
            $custName = flow_contacts_sole_finish_display_name($custName, $labelEmails);
        }
        if (is_array($contact)) {
            $centralId = trim((string) ($contact['contact_id'] ?? ''));
            if ($centralId !== '') {
                $ktId = $centralId;
                $mailForLink = is_array($contact) ? trim((string) (($contact['emails'][0] ?? '') ?: '')) : '';
                $ktUrl = flow_kontakt_page_url($ktId, $mailForLink !== '' ? $mailForLink : (string) ($cust['email'] ?? ''));
            }
        }
    } elseif (is_array($contact) && trim((string) ($contact['name'] ?? '')) !== '' && !$companyName(trim((string) $contact['name']))) {
        $custName = trim((string) $contact['name']);
    } elseif (trim((string) $cust['name']) !== '' && !$companyName(trim((string) $cust['name']))) {
        $custName = trim((string) $cust['name']);
    } else {
        $lead = is_array($open['lead_customer'] ?? null) ? $open['lead_customer'] : [];
        $leadName = trim((string) ($lead['name'] ?? ''));
        if ($leadName !== '' && !$companyName($leadName)) {
            $custName = $leadName;
        } else {
            $custName = trim((string) ($cust['email'] ?? ''));
        }
    }
    $panelPlace = function_exists('flow_inkorg_panel_place')
        ? flow_inkorg_panel_place($open, is_array($contact) ? $contact : null)
        : ['address' => '', 'town' => ''];
    $custTown = (string) $panelPlace['town'];
    $custAddr = (string) $panelPlace['address'];
    if (empty($solePanel) && $boxCust['phone'] === '' && function_exists('flow_inkorg_party')) {
        $boxCust['phone'] = trim((string) (flow_inkorg_party($open)['phone'] ?? ''));
    }
    $custHead = $custName;
    if ($custHead === '' && trim((string) ($boxCust['emails'][0] ?? '')) !== '') {
        $custHead = trim((string) $boxCust['emails'][0]);
    }
    $replyWho = $custName;
    $replyParts = array_values(array_filter(preg_split('/\s+/u', $custName) ?: []));
    if ($replyParts !== [] && !str_contains($replyParts[0], '@')) {
        $replyWho = $replyParts[0];
    }
    $replyPh = $replyWho !== '' ? 'Svara ' . $replyWho . '…' : 'Svara…';
    $replyTo = function_exists('flow_inkorg_reply_recipient') ? flow_inkorg_reply_recipient($open) : '';
    // KOM-181: offertknapparna och bekräftelsen använder samma mottagare som utskicket (kunden i formuläret), inte avsändaren i tråden. Svarsrutan behåller $replyTo.
    $quoteTo = function_exists('flow_inkorg_quote_recipient') ? flow_inkorg_quote_recipient($open) : $replyTo;
    // KOM-173: kontaktpersonen är kontaktens egen (owner['contact']); kundrutan visar den redan. Svarsmottagaren ($replyTo) är orörd.
    $cpChoices = function_exists('flow_inkorg_contact_person_choices') ? flow_inkorg_contact_person_choices($open, is_array($contact) ? $contact : null) : [];
    $cpSaved = function_exists('flow_inkorg_contact_person_view') ? flow_inkorg_contact_person_view($open) : null;
    $cpByName = is_array($cpSaved) ? $ownerName((string) ($cpSaved['by'] ?? '')) : '';
    $kkId = $ktId;
    $kkUrl = $ktUrl;
    $kkNote = is_array($contact) ? trim((string) ($contact['notes'] ?? '')) : '';
    $kkEmail = null;
    $kkPhone = null;
    // Mejlet som vidarebefordras: senaste icke-anteckning. Servern kontrollerar ändå att det ligger i ärendet.
    $fwdMsg = null;
    foreach (array_reverse((array) ($open['messages'] ?? [])) as $fwdCand) {
        if (is_array($fwdCand) && !(function_exists('flow_inkorg_row_is_note') && flow_inkorg_row_is_note($fwdCand))) {
            $fwdMsg = $fwdCand;
            break;
        }
    }
    if (($open['deleted'] ?? false) || $threadReadonly) {
        $fwdMsg = null;
    }
    $productKey = '';
    foreach (['sol', 'batteri', 'elbilsladdare'] as $productTag) {
        if (in_array($productTag, array_map('strval', (array) $open['tags']), true)) {
            $productKey = $productTag;
            break;
        }
    }
    if ($productKey === '' && function_exists('flow_inkorg_stored_offer')) {
        $productKey = match (flow_inkorg_stored_offer($open)) {
            'sol' => 'sol',
            'batteri' => 'batteri',
            'laddbox' => 'elbilsladdare',
            default => '',
        };
    }
    $productShown = function_exists('flow_inkorg_product_ui') ? flow_inkorg_product_ui($productKey) : '';
    $keepTags = [];
    foreach (array_map('strval', (array) $open['tags']) as $tagId) {
        if (!in_array($tagId, ['sol', 'batteri', 'elbilsladdare'], true)) {
            $keepTags[] = $tagId;
        }
    }
    // Ett fel i offertloggen får aldrig fälla trådvyn: behandla som osänt.
    try {
        $quoteSent = function_exists('flow_inkorg_quote_was_sent') && flow_inkorg_quote_was_sent($open);
        $quotePrev = function_exists('flow_inkorg_quote_sent_label') ? flow_inkorg_quote_sent_label($open) : '';
        $quoteDup = function_exists('flow_inkorg_quote_dup_note') ? flow_inkorg_quote_dup_note($open, (string) ($productKey ?? '')) : '';
        // Redan skickad enligt tråden eller enligt varningens källor (sent_log, kö, Graph-cache).
        $quoteOut = $quoteSent || $quoteDup !== '';
    } catch (Throwable $e) {
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'ix_quote_sent ' . $e::class, ['no_webhook' => true]);
        }
        $quoteSent = false;
        $quotePrev = '';
        $quoteDup = '';
        $quoteOut = false;
    }
    // Klassen Support m.fl. får aldrig offert (skyddet i flow_quote_build): knapparna erbjuds inte, samma beslut som nekningen.
    // KOM-185: klassen stänger inte längre av Skicka-offert. Den blir en varning (data-warn) med «Skicka ändå». Förhandsgranskningen är kvar som förut.
    $quoteClassBlock = function_exists('flow_inkorg_quote_class_block') ? flow_inkorg_quote_class_block($open) : '';
    $quoteWarnAttr = function_exists('flow_inkorg_quote_manual_warn_attrs') ? flow_inkorg_quote_manual_warn_attrs($open, (string) ($productKey ?? '')) : '';
    $quoteSenders = function_exists('flow_inkorg_quote_manual_senders') ? flow_inkorg_quote_manual_senders($open) : [];
    $quoteSenderAttr = e((string) json_encode($quoteSenders, JSON_UNESCAPED_UNICODE));
    $quoteOnsubmit = function_exists('flow_inkorg_quote_manual_onsubmit') ? e(flow_inkorg_quote_manual_onsubmit(true)) : '';
    $grokLine = function_exists('flow_inkorg_question_summary')
        ? flow_inkorg_question_summary([], $open)
        : (function_exists('flow_inkorg_grok_line') ? flow_inkorg_grok_line($open) : '');
    $caseUnread = function_exists('flow_inkorg_is_unread') && flow_inkorg_is_unread($open, $me);
    $leadTrash = false;
    $others = [];
    $ixLap('ix_head');
?>
<div class="ix-cmain ix-v2">
    <a class="ix-back ordrar-back" href="<?= $q(['id' => '']) ?>">← Tillbaka</a>
    <div class="ix-casehead">
    <div class="ix-flash"><?= flow_flash_html($flash ?? null) ?><?= flow_error_html($error ?? null) ?></div>
    <div class="ix-row">
        <h1 class="ix-h1"><span class="ix-h1-text" data-ix-title-text><?= e($ixSubject) ?></span><?php if (!$threadReadonly): ?><button type="button" class="ix-title-edit" data-ix-title-edit title="Redigera rubrik" aria-label="Redigera rubrik">✎</button><?php endif; ?></h1>
        <?php if (!$threadReadonly): ?>
        <form method="post" action="<?= $post ?>" class="ix-title-form" data-ix-title-form hidden><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.set_subject"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="subject" value="" data-ix-title-value><input type="hidden" data-ix-title-orig value="<?= e(trim((string) ($open['first']['subject'] ?? '')) !== '' ? trim((string) $open['first']['subject']) : '(ingen rubrik)') ?>"></form>
        <?php endif; ?>
        <?= function_exists('flow_ikk_account_chip_html') ? flow_ikk_account_chip_html($open) : '' ?>
        <?= flow_inkorg_test_chip_html($open, 'ix-chip is-test') ?>
        <form method="post" action="<?= $post ?>" data-autosave class="ix-headform" data-stored="<?= e((string) $open['status']) ?>" data-face="<?= e($statusFace) ?>">
            <?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.thread"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="status_ui" value="1">
            <div class="ix-dd">
                <button type="button" class="ix-chip ix-pill <?= e($faceClass) ?>" data-menu-btn="ix-st" data-status-btn><?= e($pillText) ?> ▾</button>
                <div class="ix-menu" id="ix-st" hidden>
                    <label class="ix-mi"><input type="radio" name="status" value="open" data-status<?= $statusFace === 'open' ? ' checked' : '' ?>><span class="ix-dot ix-s-open"></span><span>Öppen</span></label>
                    <label class="ix-mi"><input type="radio" name="status" value="parked" data-status<?= $statusFace === 'parked' ? ' checked' : '' ?>><span class="ix-dot ix-s-park"></span><span><?= e(flow_copy('Parkerad', 'Pausad')) ?></span>…</label>
                    <label class="ix-parkdate"><?= e(flow_copy('Åter', 'Visa igen den')) ?> <input type="date" name="park_until" value="<?= e($parkDay) ?>" min="<?= e($parkMin) ?>" data-park-until aria-label="Datum för återöppning"><button type="button" class="ix-chip" data-park-ok>OK</button></label>
                    <label class="ix-mi"><input type="radio" name="status" value="closed" data-status<?= $statusFace === 'closed' ? ' checked' : '' ?>><span class="ix-dot ix-s-closed"></span><span>Stängd</span></label>
                </div>
            </div>
            <?php if ($threadReadonly): ?>
            <span class="ix-chip"><span class="ix-av" hidden><?= e($assigneeIni) ?></span> <?= e($assigneeId === '' ? 'Ingen ansvarig' : $assigneeLabel) ?> ▾</span>
            <?php else: ?>
            <div class="ix-dd">
                <button type="button" class="ix-chip" data-menu-btn="ix-as" data-assign-btn><span class="ix-av" data-assign-ini hidden><?= e($assigneeIni) ?></span> <span data-assign-name><?= e($assigneeId === '' ? (flow_copy_core() ? 'Tilldela' : 'Ingen ansvarig') : $assigneeLabel) ?></span> ▾</button>
                <div class="ix-menu" id="ix-as" hidden>
                    <label class="ix-mi"><input type="radio" name="assignee" value=""<?= $assigneeId === '' ? ' checked' : '' ?>><span class="ix-av">–</span><span<?= flow_copy_core() ? ' data-label="Tilldela"' : '' ?>>Ingen ansvarig</span></label>
                    <?php
                    $assignStaff = $staff;
                    if (function_exists('flow_inkorg_assign_staff') && function_exists('flow_inkorg_thread_company')) {
                        $assignStaff = flow_inkorg_assign_staff(flow_inkorg_thread_company($open));
                    }
                    foreach ($assignStaff as $pid => $pn):
                    ?>
                    <label class="ix-mi"><input type="radio" name="assignee" value="<?= e((string) $pid) ?>"<?= $assigneeId !== '' && strcasecmp($assigneeId, (string) $pid) === 0 ? ' checked' : '' ?>><span class="ix-av"><?= e($initials((string) $pid)) ?></span><span><?= e($pn) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            <span class="ix-saved" data-saved aria-live="polite"></span>
            <noscript><button class="ix-btn" type="submit">Spara</button></noscript>
        </form>
        <?php if (!$threadReadonly && !$open['deleted']): ?>
        <div class="ix-dd ix-cp">
            <button type="button" class="ix-chip ix-cp-btn" data-menu-btn="ix-cp" aria-label="Byt kontaktperson"><span class="ix-cp-name">👤 <?= e($custName !== '' ? $custName : 'Kontaktperson') ?></span> ▾</button>
            <div class="ix-menu ix-cp-menu" id="ix-cp" hidden>
                <?php if ($cpChoices !== []): ?>
                <form method="post" action="<?= $post ?>" class="ix-cp-form"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.contact_person"><input type="hidden" name="thread" value="<?= e($open['id']) ?>">
                    <?php foreach ($cpChoices as $cpc): ?>
                    <label class="ix-mi ix-cp-opt"><input type="radio" name="choice" value="<?= e($cpc['key']) ?>"<?= $cpc['current'] ? ' checked' : '' ?><?= $cpc['disabled'] ? ' disabled' : '' ?>><span class="ix-cp-who"><b><?= e($cpc['name']) ?></b><small><?= e(implode(' · ', array_filter([$cpc['label'] . ($cpc['current'] ? ' (kontaktperson)' : ''), $cpc['email'], $cpc['phone'], $cpc['reason']], static fn($v) => $v !== ''))) ?></small></span></label>
                    <?php endforeach; ?>
                    <button class="ix-chip ix-cp-save" type="submit">Byt kontaktperson</button>
                </form>
                <?php endif; ?>
                <form method="post" action="<?= $post ?>" class="ix-cp-form ix-cp-find"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.contact_person"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="contact_id" value="" data-ix-cp-id>
                    <input type="search" class="ix-cp-search" placeholder="Sök befintlig kontakt (minst 2 tecken)" aria-label="Sök befintlig kontakt" autocomplete="off" data-ix-cp-search>
                    <ul class="ix-cp-hits" data-ix-cp-hits hidden></ul>
                </form>
                <?php if (is_array($cpSaved)): ?>
                <form method="post" action="<?= $post ?>" class="ix-cp-form"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.contact_person"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="undo" value="1"><button class="ix-chip ix-cp-reset" type="submit">Ångra</button></form>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if (flow_copy_core() && !$threadReadonly && !$open['deleted']): $ikkDraft = flow_ikk_has_reply_draft($open); ?>
        <button type="button" class="chip chip-primary ix-ikk" data-ix-compose="<?= $ikkDraft ? 'draft' : 'reply' ?>"><?= $ikkDraft ? 'Granska utkast' : 'Svara' ?></button>
        <?php if (($open['status'] ?? '') !== 'closed'): ?>
        <button type="submit" class="chip ix-ikk" form="ix-force-close">Klart</button>
        <?php endif; ?>
        <?= flow_ikk_waiting_html($open) ?>
        <?php endif; ?>
        <?php if (!$threadReadonly && ($open['status'] ?? '') !== 'closed'): ?>
        <form method="post" action="<?= $post ?>" id="ix-force-close" hidden><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.thread"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="status_ui" value="1"><input type="hidden" name="status_force" value="1"><input type="hidden" name="status" value="closed"></form>
        <?php endif; ?>
        <div class="ix-dd">
            <button type="button" class="ix-chip ix-more" data-menu-btn="ix-mo" aria-label="Mer"><?= flow_copy_core() ? 'Mer ▾' : '⋯' ?></button>
            <div class="ix-menu" id="ix-mo" hidden>
                <?php if (!$threadReadonly && !$open['deleted']): ?>
                <?php $flagLabel = flow_inkorg_flag_menu_label($open); ?>
                <form method="post" action="<?= $post ?>" onsubmit="return confirm('<?= $flagLabel === 'inte_skrap' ? 'Markera ärendet som inte skräp?' : 'Markera ärendet som skräp?' ?>')"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.flag"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="label" value="<?= e($flagLabel) ?>"><button class="ix-mi" type="submit"><?= $flagLabel === 'inte_skrap' ? 'Inte skräp' : 'Markera som skräp' ?></button></form>
                <?php endif; ?>
                <?php if (!$threadReadonly && !$open['deleted']): ?>
                <button type="button" class="ix-mi" data-ix-fwd-open<?= $fwdMsg !== null && flow_inkorg_send_enabled() ? '' : ' disabled title="Vidarebefordran är avstängd eller saknar mejl"' ?>>Vidarebefordra…</button>
                <button type="button" class="ix-mi" data-ix-merge-open>Slå ihop med annat ärende…</button>
                <?php endif; ?>
                <button type="button" class="ix-mi" data-orig-all><?= e(flow_copy('Visa original', 'Visa ursprungligt mejl')) ?></button>
                <?php if (!$threadReadonly && $open['deleted']): ?>
                <form method="post" action="<?= $post ?>"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.restore"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><button class="ix-mi" type="submit">Återställ från papperskorgen</button></form>
                <?php endif; ?>
                <?php if (!$threadReadonly && !$open['deleted']): ?>
                <?php if ($quoteTo === ''): ?>
                <button type="button" class="ix-mi" disabled title="Hittar ingen giltig kundadress – offerten skickas inte till formulärtjänstens adress.">Ingen kundadress för offert</button>
                <?php else: ?>
                <?php if (!$quoteSent && flow_inkorg_awaiting_quote($open)): ?>
                <form method="post" action="<?= $post ?>" data-quote-preview="1" onsubmit="if (this.getAttribute('data-busy')==='1') { return false; } this.setAttribute('data-busy','1'); var b=this.querySelector('button'); if (b) { b.setAttribute('aria-busy','true'); setTimeout(function(){ b.disabled=true; }, 0); } return true;"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.send_quote"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="dry" value="1"><button class="ix-mi" type="submit">Förhandsgranska offert</button></form>
                <?php endif; ?>
                <?php // Samma direkta Graph-väg som kundkortet: manual_now, assets/js/inkorg-quote-send.js tar över och svaret visas under menyn. ?>
                <form method="post" action="<?= $post ?>" data-send-quote="1" data-manual-quote="1" data-to="<?= e($quoteTo) ?>" data-senders="<?= $quoteSenderAttr ?>"<?= $quoteWarnAttr ?><?= $quoteOut ? ' data-sent="1"' : '' ?><?= !$quoteOut && flow_inkorg_quote_risk((string) ($open['id'] ?? ''), (string) $productKey) ? ' data-risk="1"' : '' ?><?= $quotePrev !== '' ? ' data-prev="' . e($quotePrev) . '"' : '' ?><?= $quoteDup !== '' ? ' data-dup="' . e($quoteDup) . '"' : '' ?> onsubmit="<?= $quoteOnsubmit ?>"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.send_quote"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="dry" value="0"><input type="hidden" name="manual_now" value="1"><input type="hidden" name="confirm_risk" value="0"><input type="hidden" name="confirm_override" value="0"><input type="hidden" name="confirm_reason" value=""><input type="hidden" name="send_key" value="<?= e(bin2hex(random_bytes(8))) ?>"><input type="hidden" name="template_only" value="1"><input type="hidden" name="force_product" value="1"><input type="hidden" name="product" value="<?= e($productKey) ?>"><button class="ix-mi" type="submit"><?= $quoteOut ? 'Skicka offert igen' : 'Skicka offert' ?></button></form>
                <p class="ix-quote-status" data-quote-status role="status" aria-live="polite" hidden></p>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (!$threadReadonly): ?>
                <form method="post" action="<?= $post ?>"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.read"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="read" value="<?= $caseUnread ? '1' : '0' ?>"><button class="ix-mi" type="submit"><?= $caseUnread ? 'Markera som läst' : 'Markera som oläst' ?></button></form>
                <?php endif; ?>
                <?php if (!$threadReadonly && !$open['deleted']): ?>
                <?php $leadTrash = flow_lead_trash_protected($open); ?>
                <?php if ($leadTrash): ?>
                <button type="button" class="ix-mi" data-trash-lead="1" onclick="document.getElementById('ix-trash-lead').showModal()">Flytta till papperskorgen</button>
                <?php else: ?>
                <form method="post" action="<?= $post ?>" data-trash="1" onsubmit="if (this.getAttribute('data-busy')==='1') { return false; } if (!confirm('Flytta ärendet till papperskorgen? Det kan återställas därifrån.')) { return false; } this.setAttribute('data-busy','1'); var b=this.querySelector('button'); if (b) { b.setAttribute('aria-busy','true'); setTimeout(function(){ b.disabled=true; }, 0); } return true;"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.trash"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><button class="ix-mi" type="submit" data-trash-lead="0">Flytta till papperskorgen</button></form>
                <?php endif; ?>
                <form method="post" action="<?= $post ?>" onsubmit="return confirm('<?= $leadTrash ? 'Det här är ett lead med produkt. Flytta till Skräppost ändå?' : 'Flytta till Skräppost? Mejlet flyttas även i Outlook när brevlådan är kopplad.' ?>')"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.junk"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><?php if ($leadTrash): ?><input type="hidden" name="confirm_lead" value="1"><?php endif; ?><button class="ix-mi" type="submit">Flytta till Skräppost</button></form>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$threadReadonly && !$open['deleted'] && !empty($leadTrash)): ?>
        <dialog id="ix-trash-lead" class="ix-trash-dialog">
            <form method="post" action="<?= $post ?>" data-trash="1" onsubmit="if (this.getAttribute('data-busy')==='1') { return false; } this.setAttribute('data-busy','1'); var b=this.querySelector('button[type=submit]'); if (b) { b.setAttribute('aria-busy','true'); setTimeout(function(){ b.disabled=true; }, 0); } return true;">
                <?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.trash"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="confirm_lead" value="1">
                <p>Det här är ett lead med produkt. Flytta till papperskorgen ändå? Det loggas vem som gör det och när.</p>
                <div class="ix-trash-actions">
                    <button type="button" class="ix-btn" onclick="this.closest('dialog').close()">Avbryt</button>
                    <button class="ix-btn is-danger" type="submit">Flytta till papperskorgen</button>
                </div>
            </form>
        </dialog>
        <?php endif; ?>
        <?php if (!$threadReadonly && !$open['deleted']): ?>
        <?php $mergeHead = function_exists('flow_inkorg_display_subject') ? flow_inkorg_display_subject($open) : (string) ($open['first']['subject'] ?? ''); ?>
        <dialog id="ix-merge" class="ix-merge-dialog" aria-labelledby="ix-merge-h">
            <form method="post" action="<?= $post ?>" id="ix-merge-form" data-ix-merge-form>
                <?= $csrf ?><?= $hidden ?>
                <input type="hidden" name="action" value="inkorg.merge">
                <input type="hidden" name="thread" value="<?= e($open['id']) ?>">
                <div class="ix-merge-h"><h2 id="ix-merge-h">Slå ihop ärenden</h2><button type="button" class="ix-merge-x" data-ix-merge-close aria-label="Stäng">×</button></div>
                <p class="ix-merge-p">Det öppna ärendet behålls. Alla mejl från det valda ärendet hamnar i det, i tidsordning. Rubriken tas från det äldsta av de två ärendena. Det andra ärendet läggs i papperskorgen och kan återställas därifrån.</p>
                <div class="ix-merge-keep"><span class="ix-merge-k">Öppet ärende</span><b><?= e($mergeHead) ?></b><span><?= e($custHead) ?></span></div>
                <label class="ix-merge-search"><input type="search" name="q" value="" placeholder="Sök ämne, avsändare eller adress" aria-label="Sök ärende" autocomplete="off" data-ix-merge-q></label>
                <div class="ix-merge-k">Förslag: andra ärenden från samma kontakt</div>
                <div class="ix-merge-list" data-ix-merge-list></div>
                <p class="ix-merge-none" data-ix-merge-none hidden>Inga träffar</p>
                <p class="ix-merge-status" data-ix-merge-status role="status" hidden></p>
                <div class="ix-merge-prev" data-ix-merge-prev hidden>
                    <span class="ix-merge-k">Efter sammanslagningen</span>
                    <div data-ix-merge-timeline></div>
                    <p class="ix-merge-pn" data-ix-merge-note></p>
                </div>
                <div class="ix-merge-f"><button type="button" class="ix-btn" data-ix-merge-close>Avbryt</button><button type="submit" class="ix-btn ix-pri" data-ix-merge-go disabled>Slå ihop</button></div>
            </form>
        </dialog>
        <?php endif; ?>
    </div>
    </div>
    <?php
    $quoteView = function_exists('flow_inkorg_case_quote_view') ? flow_inkorg_case_quote_view($open) : ['state' => 'hide', 'line' => '', 'subject' => '', 'text' => ''];
    $quoteState = (string) ($quoteView['state'] ?? 'hide');
    $quoteShow = in_array($quoteState, ['sent', 'none', 'manual', 'queued', 'failed'], true);
    $quoteLineClass = 'ix-quoteline';
    if ($quoteState === 'failed') {
        $quoteLineClass .= ' is-fail';
    } elseif ($quoteState === 'manual') {
        $quoteLineClass .= ' is-manual';
    } elseif ($quoteState === 'queued') {
        $quoteLineClass .= ' is-queued';
    }
    $quoteStatus = function_exists('flow_inkorg_case_quote_status_text') ? flow_inkorg_case_quote_status_text($quoteView) : (string) ($quoteView['line'] ?? '');
    $quoteAct = function_exists('flow_inkorg_case_quote_action') ? flow_inkorg_case_quote_action($quoteState) : '';
    $quoteMail = $quoteState === 'sent' && (trim((string) ($quoteView['subject'] ?? '')) !== '' || trim((string) ($quoteView['text'] ?? '')) !== '');
    $quoteBtn = !$threadReadonly && !$open['deleted'] && $quoteTo !== '' && in_array($quoteAct, ['send', 'retry'], true);
    $quoteNoTo = !$threadReadonly && !$open['deleted'] && $quoteTo === '' && in_array($quoteAct, ['send', 'retry'], true);
    $stripOn = $grokLine !== '' || $quoteShow;
    ?>
    <div class="ix-grokstrip" data-ix-casebox<?= !$stripOn ? ' hidden' : '' ?>>
    <p class="ix-grok ix-reason ix-nd-grok" data-ix-grok title="<?= e($grokLine) ?>"<?= $grokLine === '' ? ' hidden' : '' ?>><b><?= e(function_exists('flow_inkorg_grok_label') ? flow_inkorg_grok_label($open) : 'Grok') ?>:</b> <span data-grok><?= e($grokLine) ?></span></p>
    <?php if ($quoteShow && $quoteStatus !== ''): ?>
    <div class="ix-quotehead">
    <p class="<?= e($quoteLineClass) ?>"><?= e($quoteStatus) ?></p>
    <?php if ($quoteBtn): ?>
    <form method="post" action="<?= $post ?>" class="ix-quoteact" data-send-quote="1" data-manual-quote="1" data-label="<?= $quoteAct === 'retry' ? 'Försök igen' : 'Skicka offert' ?>" data-to="<?= e($quoteTo) ?>" data-senders="<?= $quoteSenderAttr ?>"<?= $quoteWarnAttr ?><?= $quoteOut ? ' data-sent="1"' : '' ?><?= !$quoteOut && flow_inkorg_quote_risk((string) ($open['id'] ?? ''), (string) $productKey) ? ' data-risk="1"' : '' ?><?= $quotePrev !== '' ? ' data-prev="' . e($quotePrev) . '"' : '' ?><?= $quoteDup !== '' ? ' data-dup="' . e($quoteDup) . '"' : '' ?> onsubmit="<?= $quoteOnsubmit ?>"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.send_quote"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="dry" value="0"><input type="hidden" name="manual_now" value="1"><input type="hidden" name="confirm_risk" value="0"><input type="hidden" name="confirm_override" value="0"><input type="hidden" name="confirm_reason" value=""><input type="hidden" name="send_key" value="<?= e(bin2hex(random_bytes(8))) ?>"><input type="hidden" name="template_only" value="1"><input type="hidden" name="force_product" value="1"><input type="hidden" name="product" value="<?= e($productKey) ?>"><button class="ix-btn" type="submit"<?= $productKey === '' ? ' disabled' : '' ?>><?= $quoteAct === 'retry' ? 'Försök igen' : 'Skicka offert' ?></button></form>
    <?php elseif ($quoteNoTo): ?>
    <button type="button" class="ix-btn" disabled title="Hittar ingen giltig kundadress – offerten skickas inte till formulärtjänstens adress.">Ingen kundadress för offert</button>
    <?php elseif ($quoteAct === 'mail' && $quoteMail): ?>
    <button type="button" class="ix-btn" data-ix-sent-toggle>Visa skickat mejl</button>
    <?php endif; ?>
    </div>
    <?php if ($quoteMail): ?>
    <details class="ix-sentmail" data-ix-sentmail>
        <summary>Visa skickat mejl</summary>
        <?php if (trim((string) ($quoteView['subject'] ?? '')) !== ''): ?><div class="ix-sec"><?= e((string) $quoteView['subject']) ?></div><?php endif; ?>
        <?php if (trim((string) ($quoteView['text'] ?? '')) !== ''): ?><div class="ix-body"><?= e((string) $quoteView['text']) ?></div><?php endif; ?>
    </details>
    <?php endif; ?>
    <p class="ix-quote-status" data-quote-status role="status" aria-live="polite" hidden></p>
    <?php endif; ?>
    </div>
    <?php $quotePreview = flow_inkorg_quote_preview_text((string) $open['id']); if ($quotePreview !== ''): ?>
    <pre class="ix-quote-preview"><?= e($quotePreview) ?></pre>
    <?php endif; ?>
    <div class="ix-vgrid">
    <div class="ix-vcol">
    <?php if ($msgTotal > $msgCap): ?>
    <p class="ix-muted" role="status"><?= $showAllMsgs ? 'Visar alla ' . (int) $msgTotal . ' mejl.' : 'Visar ' . (int) $msgCap . ' av ' . (int) $msgTotal . '.' ?> <?php if (!$showAllMsgs): ?><a href="<?= $q(['alla' => '1']) ?>">Visa alla</a><?php endif; ?></p>
    <?php endif; ?>
    <div class="ix-thread ix-readreply">
    <div class="ix-msgs">
    <?php
    $ixLap('ix_quote');
    $seenMail = false;
    $ixNdQuoteOpen = false;
    $ixNdSeenNonNote = false;
    $ixNdOlderCount = 0;
    $ixNdOlderMail = false;
    foreach ($items as $ixNdIt) {
        if (!isset($ixNdIt['m']) || !is_array($ixNdIt['m'])) {
            continue;
        }
        $ixNdNote = !empty($ixNdIt['m']['internal_note']) || (string) ($ixNdIt['m']['hs_thread_type'] ?? '') === 'note';
        if ($ixNdNote) {
            continue;
        }
        if ($ixNdSeenNonNote) {
            $ixNdOlderCount++;
        }
        $ixNdSeenNonNote = true;
    }
    $ixNdSeenNonNote = false;
    foreach ($items as $it):
        $ixNdOlderMail = false;
        if (isset($it['m']) && is_array($it['m'])) {
            $ixNdNoteNow = !empty($it['m']['internal_note']) || (string) ($it['m']['hs_thread_type'] ?? '') === 'note';
            if (!$ixNdNoteNow) {
                $ixNdOlderMail = $ixNdSeenNonNote;
                $ixNdSeenNonNote = true;
            }
        }
        if ($ixNdQuoteOpen && !$ixNdOlderMail) {
            echo '</details>';
            $ixNdQuoteOpen = false;
        }
        if ($ixNdOlderMail && !$ixNdQuoteOpen && $ixNdOlderCount > 0) {
            echo '<details class="ix-nd-quoted"><summary>Visa citerad text (' . (int) $ixNdOlderCount . ' tidigare mejl)</summary>';
            $ixNdQuoteOpen = true;
        }
    ?>
    <?php if (isset($it['m'])): $m = $it['m']; ?>
    <?php
        $isNote = !empty($m['internal_note']) || (string) ($m['hs_thread_type'] ?? '') === 'note';
        $ownMsg = !$isNote && (str_starts_with((string) ($m['source'] ?? ''), 'outbound-') || flow_inkorg_own_address((string) ($m['from'] ?? '')));
        $isLatestMail = !$seenMail;
        $seenMail = true;
        $olderSnips = [];
        if ($isLatestMail) {
            $olderN = 0;
            foreach ($viewMsgs as $olderMsg) {
                if ($olderN >= 6) {
                    break;
                }
                if (!is_array($olderMsg) || (string) ($olderMsg['id'] ?? '') === (string) ($m['id'] ?? '')) {
                    continue;
                }
                $olderSnips[] = (string) ($olderMsg['body'] ?? '');
                $olderN++;
            }
        }
        $shown = flow_inkorg_open_message_text_safe($m, $isLatestMail, $olderSnips, 'mellan');
        $msgDegraded = !empty($shown['degraded']);
        $rawBody = (string) ($shown['raw'] ?? '');
        $cleanBody = (string) ($shown['clean'] ?? '');
        $rawBody = flow_inkorg_attachment_strip_listing($m, $rawBody);
        $cleanBody = flow_inkorg_attachment_strip_listing($m, $cleanBody);
        $msgClass = $isNote ? 'is-note' : ($ownMsg ? 'is-us' : '');
        $clip = !$isLatestMail && mb_strlen($cleanBody) > 220;
        $toLine = trim((string) ($m['to'] ?? ''));
    ?>
    <article class="ix-msg<?= $msgClass !== '' ? ' ' . $msgClass : '' ?>"<?= $isLatestMail ? ' data-ix-latest="1"' : '' ?>>
        <div class="ix-mh"><span class="ix-t16"><?= e($name($m)) ?></span><span class="ix-meta"><?= e($when((string) $m['received_at'])) ?></span><?php if (!$ownMsg): ?><div class="ix-view" role="group" aria-label="Meddelandevy"><button type="button" class="is-on" data-orig-toggle data-view="clean" aria-pressed="true">Tvättad</button><button type="button" data-orig-toggle data-view="original" aria-pressed="false">Original</button></div><?php endif; ?></div>
        <?php if ($isNote): ?><div class="ix-sec ix-notehead"><span class="ix-notewho">Anteckning · <?= e($name($m)) ?></span><span class="ix-sr">intern anteckning</span></div><?php elseif ($toLine !== ''): ?><div class="ix-sec">till <?= e($toLine) ?></div><?php endif; ?>
        <?php if (!$ownMsg && !$isNote && $cust['email'] !== '' && mb_strtolower((string) $m['from']) !== $cust['email']): ?><?php $custLine = ($custHead !== '' && !str_contains($custHead, '@')) ? $custHead : ''; ?><div class="ix-sec">Kund: <?= e(flow_inkorg_trim_sep(($custLine !== '' ? $custLine . ' · ' : '') . $cust['email'])) ?></div><?php endif; ?>
        <?php if ($msgDegraded): ?><div class="ix-sec">Meddelandet kunde inte visas som vanligt.</div><?php endif; ?>
        <div class="ix-body ix-clean<?= $clip ? ' ix-clip' : '' ?>"><?= e($cleanBody) ?></div>
        <?php if ($clip): ?><button type="button" class="ix-morelink" data-clip>Visa mer</button><?php endif; ?>
        <?php if (!$ownMsg): ?><div class="ix-body ix-orig"><?= flow_inkorg_linkify_html((string) $rawBody) ?></div><?php endif; ?>
        <?php if (!empty($m['test'])): ?><div class="ix-sec">testmejl</div><?php endif; ?>
        <?php if (function_exists('flow_inkorg_attachment_slot_html')) { echo flow_inkorg_attachment_slot_html($m); } elseif (function_exists('flow_inkorg_attachment_links_html')) { echo flow_inkorg_attachment_links_html($m); } ?>
    </article>
    <?php if (!$isNote && !$ixNdOlderMail && $ixNdOlderCount === 0):
        $ixNdTail = function_exists('flow_inkorg_design_quoted_text') ? flow_inkorg_design_quoted_text($rawBody) : '';
        if ($ixNdTail !== ''): ?>
    <details class="ix-nd-quoted"><summary>Visa citerad text</summary><div class="ix-body"><?= flow_inkorg_linkify_html((string) $ixNdTail) ?></div></details>
    <?php endif; endif; ?>
    <?php else: $d = $it['d']; $cls = $d['kind'] === 'note' ? 'is-note' : (in_array($d['state'], ['approved', 'sent'], true) ? 'is-us' : 'is-draft'); ?>
    <article class="ix-msg <?= $cls ?>">
        <div class="ix-mh"><span class="ix-t16"><?= e((string) $d['author']) ?></span><span class="ix-meta"><?= e($when((string) $d['created_at'])) ?></span></div>
        <div class="ix-sec"><?= $d['kind'] === 'note' ? 'Anteckning · ' . e((string) $d['author']) . '<span class="ix-sr">intern anteckning</span>' : (($d['state'] ?? '') === 'sent' ? 'skickat från ' . e((string) ($d['from'] ?? '')) . ' till ' . e((string) ($d['to'] ?? '')) : ($d['state'] === 'approved' ? 'godkänd, ej skickad' : 'utkast')) ?><?= ($d['source'] ?? '') === 'grok' ? ' · från Grok Bot' : '' ?><?= $d['cc'] ? ' · CC ' . e(implode(', ', $d['cc'])) : '' ?><?php if ($d['status_after'] !== '' && $d['kind'] !== 'note'): $afterFace = flow_inkorg_status_face((string) $d['status_after']); ?> · status efter: <?= e(flow_inkorg_status_faces()[$afterFace] ?? (string) $d['status_after']) ?><?php endif; ?></div>
        <div class="ix-body" data-draft-body><?= e((string) $d['body']) ?></div>
        <?php if (($d['state'] ?? '') === 'sent' && !empty($d['attachments'])) { echo flow_inkorg_attachment_links_html(['id' => $d['id'], 'thread_id' => $open['id'], 'attachments' => $d['attachments']]); } ?>
        <?php if ($pam !== null && $d['kind'] === 'reply' && $d['state'] === 'sent' && (string) $d['id'] === (string) $pam['message_id']): $pamShown = true; echo $pamBadge($pam, !$threadReadonly); endif; ?>
        <?php if ($d['kind'] === 'reply' && $d['state'] === 'pending'): ?>
        <div class="ix-dl">
            <?php if ($canApprove): ?>
            <form method="post" action="<?= $post ?>"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.approve"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="draft" value="<?= e($d['id']) ?>"><button class="ix-btn is-primary" type="submit" title="Markerar utkastet som godkänt. Inget skickas – använd Skicka för att skicka.">Godkänn</button></form>
            <?php endif; ?>
            <button type="button" class="ix-btn" data-edit-draft="<?= e($d['id']) ?>" data-cc="<?= e(implode(', ', $d['cc'])) ?>" data-after="<?= e((string) $d['status_after']) ?>">Redigera</button>
            <form method="post" action="<?= $post ?>" onsubmit="return confirm('Ta bort utkastet?')"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.draft_delete"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="draft" value="<?= e($d['id']) ?>"><button class="ix-btn is-danger" type="submit">Ta bort utkast</button></form>
        </div>
        <?php endif; ?>
    </article>
    <?php endif; ?>
    <?php endforeach; ?>
    <?php $ixLap('ix_msgs'); ?>
    <?php if ($ixNdQuoteOpen) { echo '</details>'; } ?>
    </div>
    <?php if (!$threadReadonly): ?>
    <?php $draftUndo = function_exists('flow_inkorg_draft_undo_for') ? flow_inkorg_draft_undo_for((string) $open['id']) : null; ?>
    <?php if (is_array($draftUndo)): ?>
    <form method="post" action="<?= $post ?>" class="ix-draft-undo"><?= $csrf ?><?= $hidden ?><input type="hidden" name="action" value="inkorg.draft_undo"><input type="hidden" name="thread" value="<?= e($open['id']) ?>"><input type="hidden" name="token" value="<?= e((string) ($draftUndo['token'] ?? '')) ?>"><span>Utkastet är borttaget.</span> <button class="ix-btn" type="submit">Ångra</button></form>
    <?php endif; ?>
    <?php if (flow_copy_core() && flow_ikk_has_reply_draft($open)): ?><p class="ix-draftnote" role="note"><?= e(flow_ikk_draft_note()) ?></p><?php endif; ?>
    <?php
    // Kundens namn ur tråden (senaste mejlet från mottagaren). Används av påminnelsetexten, popupen och Färdiga svar.
    $svarName = ''; // kundens namn: senaste meddelandet från mottagaren (samma adress som svarsrutan)
    foreach (array_reverse((array) ($open['messages'] ?? [])) as $svarM) {
        if (is_array($svarM) && $replyTo !== '' && mb_strtolower((string) ($svarM['from'] ?? '')) === mb_strtolower($replyTo)) {
            $svarName = (string) (($svarM['from_name'] ?? '') !== '' ? $svarM['from_name'] : $svarM['from']);
            break;
        }
    }
    $pamNamn = (string) (flow_inkorg_svar_vars($open, $svarName)['förnamn'] ?? '');
    $pamNamn = $pamNamn !== '' ? $pamNamn : 'kunden';
    $pamDay3 = flow_inkorg_pamin_due('3d');
    if ($pam !== null && !$pamShown) { // märket hör inte till något synligt skickat svar: visas ovanför svarsrutan
        echo $pamBadge($pam, !$threadReadonly);
    }
    ?>
    <form class="ix-composer ix-attached ix-nd-compose" method="post" action="<?= $post ?>" id="ix-composer" enctype="multipart/form-data"<?= $replyTo === '' ? ' data-no-mail="1"' : '' ?>>
        <?= $csrf ?><?= $hidden ?>
        <input type="hidden" name="action" value="inkorg.reply">
        <input type="hidden" name="thread" value="<?= e($open['id']) ?>">
        <input type="hidden" name="replace" value="" data-replace>
        <div class="ix-ctabs" role="radiogroup" aria-label="Svar eller anteckning">
            <label class="ix-tab"><input type="radio" name="kind" value="reply" checked><span>Svara</span></label>
            <label class="ix-tab"><input type="radio" name="kind" value="note"><span>Anteckning</span></label>
            <?php if ($fwdMsg !== null): ?>
            <button type="button" class="ix-tab" data-ix-fwd-open aria-controls="ix-forward"<?= flow_inkorg_send_enabled() ? '' : ' disabled' ?>><span>Vidarebefordra</span></button>
            <?php endif; ?>
        </div>
        <p class="ix-to" data-reply-to><?= $replyTo !== '' ? 'Till: ' . e($replyTo) : 'Till: — (saknar mejl)' ?></p>
        <div class="ix-reply-tools">
            <button type="button" class="ix-reply-grip" data-ix-reply-grip aria-label="Dra för att ändra svarsrutans höjd"><span class="ix-reply-grip-bar" aria-hidden="true"></span></button>
            <button type="button" class="ix-reply-full" data-ix-reply-full aria-pressed="false" aria-label="Helskärm för svaret">Helskärm</button>
        </div>
        <textarea name="body" rows="4" placeholder="<?= e($replyPh) ?>" data-reply-ph="<?= e($replyPh) ?>" aria-label="Text" data-js="grow-note" data-clamp data-ix-reply required></textarea>
        <?php // Påminn mig om inget svar: standard ingen. Döljs för anteckning (inte i serverdelen, som ignorerar det där). ?>
        <fieldset class="ix-pamin" data-ix-pamin="new">
            <legend class="ix-pamin-lbl">◷ Påminn mig om inget svar:</legend>
            <div class="ix-pamin-chips" role="radiogroup" aria-label="Påminn mig om inget svar">
                <label class="ix-pamin-chip"><input type="radio" name="pamin" value="none" checked><span>Ingen</span></label>
                <label class="ix-pamin-chip"><input type="radio" name="pamin" value="2d" data-ymd="<?= e(flow_inkorg_pamin_due('2d')) ?>"><span>2 dagar</span></label>
                <label class="ix-pamin-chip"><input type="radio" name="pamin" value="3d" data-ymd="<?= e($pamDay3) ?>"><span>3 dagar · <?= e(flow_inkorg_pamin_date_label($pamDay3)) ?></span></label>
                <label class="ix-pamin-chip"><input type="radio" name="pamin" value="1w" data-ymd="<?= e(flow_inkorg_pamin_due('1w')) ?>"><span>1 vecka</span></label>
                <label class="ix-pamin-chip"><input type="radio" name="pamin" value="custom"><span>Eget datum…</span></label>
                <input type="date" name="pamin_date" class="ix-pamin-date" min="<?= e($pamMin) ?>" max="<?= e($pamMax) ?>" hidden data-ix-pamin-date aria-label="Eget datum för påminnelsen">
            </div>
            <p class="ix-pamin-text" data-ix-pamin-text hidden>Om <?= e($pamNamn) ?> inte har svarat <span data-ix-pamin-when></span> kommer ärendet tillbaka till <b>Behöver svar</b> och syns i <b>Att göra</b>. Svarar kunden innan dess händer ingenting.</p>
        </fieldset>
        <div class="ix-cfoot">
            <button type="button" class="ix-cc" data-cc>+ CC</button>
            <input type="text" name="cc" class="ix-cc-field" inputmode="email" autocomplete="email" autocapitalize="off" placeholder="CC" aria-label="CC" hidden>
            <input type="file" name="files[]" class="ix-files" multiple tabindex="-1" aria-hidden="true" data-ix-files>
            <button type="button" class="ix-btn ix-attach" data-ix-attach>Bifoga fil</button>
            <?php if (function_exists('flow_inbox_calendar_available') && flow_inbox_calendar_available()): ?>
            <button type="button" class="ix-btn" data-ix-cal-suggest>Föreslå lediga tider</button>
            <?php endif; ?>
            <button type="button" class="ix-btn ix-svar-btn" data-ix-svar-open aria-haspopup="dialog" aria-controls="ix-svar" aria-expanded="false">Färdiga svar <span class="ix-nytt">Nytt</span></button>
            <input type="hidden" name="send_key" value="<?= bin2hex(random_bytes(8)) ?>">
            <button class="ix-btn ix-draftsave" type="submit" name="do" value="draft">Spara utkast</button>
            <span class="ix-saved" data-saved aria-live="polite"></span>
            <div class="ix-split">
                <button class="ix-btn ix-pri" type="submit" name="do" value="send" data-savebtn<?= $replyTo === '' ? ' disabled' : '' ?>>Skicka och stäng</button>
                <button type="button" class="ix-btn ix-pri ix-car ix-replyonly" data-menu-btn="ix-sd" aria-label="Fler sätt att skicka"<?= $replyTo === '' ? ' disabled' : '' ?>>▾</button>
                <div class="ix-menu ix-up ix-replyonly" id="ix-sd" hidden>
                    <label class="ix-mi"><input type="radio" name="status_after" value="closed" checked><span>Skicka och stäng</span></label>
                    <label class="ix-mi"><input type="radio" name="status_after" value="open"><span><?= e(flow_copy('Skicka som öppet', 'Skicka och låt ärendet vara öppet')) ?></span></label>
                    <label class="ix-mi"><input type="radio" name="status_after" value="parked"><span><?= e(flow_copy('Skicka som parkerat', 'Skicka och pausa')) ?></span>…</label>
                    <label class="ix-sendpark"><?= e(flow_copy('Åter', 'Visa igen den')) ?> <input type="date" name="park_until" min="<?= e($parkMin) ?>" data-send-park aria-label="Datum för återöppning"><button type="button" class="ix-chip" data-send-park-ok>OK</button></label>
                </div>
            </div>
            <div class="ix-filechips" data-ix-filechips></div>
        </div>
    </form>
    <?php if ($fwdMsg !== null): ?>
    <?php
    // Vidarebefordra: egen form, bara synlig när fliken är vald. Citatet byggs av samma funktion som servern använder.
    $fwdAtts = [];
    foreach ((array) ($fwdMsg['attachments'] ?? []) as $fwdAtt) {
        if (is_array($fwdAtt) && empty($fwdAtt['is_inline']) && empty($fwdAtt['isInline'])) {
            $fwdSize = (int) ($fwdAtt['size'] ?? 0);
            $fwdAtts[] = trim((string) ($fwdAtt['name'] ?? $fwdAtt['filename'] ?? 'bilaga')) . ($fwdSize > 0 && function_exists('flow_inkorg_attachment_size_label') ? ' (' . flow_inkorg_attachment_size_label($fwdSize) . ')' : '');
        }
    }
    $fwdQuote = function_exists('flow_inkorg_forward_body') ? flow_inkorg_forward_body($fwdMsg, '') : '';
    ?>
    <form class="ix-composer ix-attached ix-nd-compose ix-fwd" method="post" action="<?= $post ?>" id="ix-forward" hidden>
        <?= $csrf ?><?= $hidden ?>
        <input type="hidden" name="action" value="inkorg.forward">
        <input type="hidden" name="thread" value="<?= e($open['id']) ?>">
        <input type="hidden" name="message" value="<?= e((string) ($fwdMsg['id'] ?? '')) ?>">
        <input type="hidden" name="send_key" value="<?= e(bin2hex(random_bytes(8))) ?>">
        <div class="ix-ctabs" aria-label="Svar eller anteckning">
            <button type="button" class="ix-tab" data-ix-fwd-back="reply"><span>Svara</span></button>
            <button type="button" class="ix-tab" data-ix-fwd-back="note"><span>Anteckning</span></button>
            <span class="ix-tab is-on" aria-current="true"><span>Vidarebefordra</span></span>
        </div>
        <div class="ix-fwd-head">
            <label class="ix-fwd-row"><span>Till:</span><input type="email" name="to" required placeholder="Mottagarens mejladress" aria-label="Till" autocomplete="off" autocapitalize="off" inputmode="email"></label>
            <p class="ix-fwd-row ix-fwd-subj"><span>Ämne:</span> <span><?= e(function_exists('flow_inkorg_forward_subject') ? flow_inkorg_forward_subject($fwdMsg) : '') ?></span></p>
        </div>
        <textarea name="body" rows="4" placeholder="Din text (valfritt)…" aria-label="Text" data-ix-fwd-body></textarea>
        <div class="ix-fwd-quote">
            <div class="ix-fwd-qh">Vidarebefordrat mejl<?php foreach ($fwdAtts as $fwdName): ?> <span>· bilagan <?= e($fwdName) ?> följer med</span><?php endforeach; ?></div>
            <div class="ix-fwd-qb"><?= e($fwdQuote) ?></div>
        </div>
        <div class="ix-cfoot">
            <button type="button" class="ix-cc" data-ix-fwd-cc>+ CC</button>
            <input type="text" name="cc" class="ix-cc-field" inputmode="email" autocomplete="email" autocapitalize="off" placeholder="CC" aria-label="CC" hidden>
            <button class="ix-btn ix-pri" type="submit">Vidarebefordra</button>
        </div>
    </form>
    <?php endif; ?>
    <?php // Popupen ligger utanför formuläret: inga submit-knappar, bara data från sidan. ?>
    <div class="ix-svar" id="ix-svar" role="dialog" aria-label="Färdiga svar" hidden data-ix-svar-data="<?= e(flow_inkorg_svar_json($open, $svarName)) ?>" data-ix-svar-vals="<?= e((string) json_encode(flow_inkorg_svar_values($open, $svarName), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
        <div class="ix-svar-list">
            <input type="search" class="ix-svar-q" placeholder="Sök färdiga svar..." aria-label="Sök färdiga svar" autocomplete="off" data-ix-svar-q>
            <ul class="ix-svar-items" role="listbox" aria-label="Färdiga svar" data-ix-svar-items></ul>
            <p class="ix-svar-none" data-ix-svar-none hidden>Inga träffar</p>
            <a class="ix-svar-manage" href="<?= e(flow_url('index.php?p=inkorg-svar')) ?>">Hantera färdiga svar</a>
        </div>
        <div class="ix-svar-pv">
            <p class="ix-svar-lbl">Förhandsvisning</p>
            <h3 class="ix-svar-name" data-ix-svar-name></h3>
            <div class="ix-svar-text" data-ix-svar-text></div>
            <p class="ix-svar-auto">Fylls i automatiskt: <span class="ix-fv">{förnamn}</span> = kundens förnamn, <span class="ix-fv">{namn}</span> = kundens namn, <span class="ix-fv">{företag}</span> = kundens företag, <span class="ix-fv">{ansvarig}</span> = ärendets ansvarig, <span class="ix-fv">{avsändare}</span> = du som svarar.</p>
            <div class="ix-svar-acts"><button type="button" class="ix-btn ix-svar-cancel" data-ix-svar-cancel>Avbryt</button><button type="button" class="ix-btn ix-pri ix-svar-ins" data-ix-svar-insert>Infoga i svaret</button></div>
        </div>
    </div>
    <?php endif; ?>
    </div>
    </div>
    <button type="button" class="ix-kcard-tab" data-ix-kcard-open aria-controls="ix-cust" aria-expanded="false"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><span><?= e(flow_copy('Kundkort', 'Kontaktkort')) ?></span></button>
    <aside class="ix-cust ix-side" id="ix-cust" aria-label="<?= e(flow_copy('Kund', 'Kontakt')) ?>">
        <button type="button" class="ix-sidefold" data-ix-sidefold aria-controls="ix-kund-body" aria-expanded="false" title="<?= e(flow_copy('Stäng kundkortet', 'Stäng kontaktkortet')) ?>"><span class="ix-sidefold-arrow" aria-hidden="true">&rsaquo;</span><span class="ix-sr"><?= e(flow_copy('Stäng kundkortet', 'Stäng kontaktkortet')) ?></span></button>
        <button type="button" class="ix-kund-toggle ix-mcust" data-kund-toggle aria-expanded="false" aria-controls="ix-kund-body"><?= e(flow_copy('Kund', 'Kontakt')) ?></button>
        <div id="ix-kund-body" class="ix-kund-body" hidden>
        <h2 class="ix-kund-label"><?= e(flow_copy('Kundkort', 'Kontaktkort')) ?></h2>
        <div class="kk-mod-top">
        <?php if ($threadReadonly): ?>
        <div class="ix-field"><span>Typ</span><select aria-label="Typ" disabled><option><?= e($curType === 'Skräp' ? flow_copy('Spam', 'Skräp') : ($curType !== '' ? $curType : flow_copy('Oklassad', 'Ej sorterad'))) ?></option></select></div>
        <div class="ix-field"><span>Produkt</span><select aria-label="Produkt" disabled><option><?= e($productShown !== '' ? $productShown : '—') ?></option></select></div>
        <?php else: ?>
        <form method="post" action="<?= $post ?>" data-autosave class="ix-field">
            <?= $csrf ?>
            <input type="hidden" name="action" value="inkorg.relabel">
            <input type="hidden" name="id" value="<?= e($last['id']) ?>">
            <span>Typ</span>
            <select name="type" aria-label="Typ">
                <?php if ($curType !== '' && !$typeKnown): ?>
                <option value="<?= e($curType) ?>" selected><?= e($curType) ?></option>
                <?php endif; ?>
                <?php foreach (flow_inkorg_types() as $types): ?>
                    <?php foreach ($types as $t): ?>
                    <option value="<?= e($t) ?>"<?= $curType === $t ? ' selected' : '' ?>><?= e($t === 'Skräp' ? flow_copy('Spam', 'Skräp') : $t) ?></option>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </select>
            <span class="ix-saved" data-saved aria-live="polite"></span>
        </form>
        <form method="post" action="<?= $post ?>" data-autosave data-case-product class="ix-field">
            <?= $csrf ?><?= $hidden ?>
            <input type="hidden" name="action" value="inkorg.thread">
            <input type="hidden" name="thread" value="<?= e($open['id']) ?>">
            <input type="hidden" name="status_ui" value="1">
            <input type="hidden" name="case_product" value="1">
            <input type="hidden" name="status" value="<?= e($statusFace) ?>">
            <input type="hidden" name="park_until" value="<?= e($parkDay) ?>">
            <input type="hidden" name="tags_present" value="1">
            <?php foreach ($keepTags as $tagId): ?>
            <input type="hidden" name="tags[]" value="<?= e($tagId) ?>">
            <?php endforeach; ?>
            <span>Produkt</span>
            <select name="tags[]" aria-label="Produkt">
                <option value=""<?= $productKey === '' ? ' selected' : '' ?>>—</option>
                <option value="sol"<?= $productKey === 'sol' ? ' selected' : '' ?>>Sol</option>
                <option value="batteri"<?= $productKey === 'batteri' ? ' selected' : '' ?>>Batteri</option>
                <option value="elbilsladdare"<?= $productKey === 'elbilsladdare' ? ' selected' : '' ?>>Elbilsladdare</option>
            </select>
            <span class="ix-saved" data-saved aria-live="polite"></span>
        </form>
        <?php endif; ?>
        <?php
            $caseReminder = flow_inkorg_case_reminder_link((string) $open['id'], (string) $caseCompany);
        ?>
        <div class="ix-lower" data-ix-lower>
        <section class="ix-lowsec">
            <h3>Offert</h3>
            <?php if (!$threadReadonly): ?>
            <div class="ix-lowacts">
        <form method="post" action="<?= $post ?>" data-quote-preview="1" data-panel-preview="1"<?= $quoteClassBlock !== '' ? ' data-class-block="1"' : '' ?><?= $quoteTo === '' ? ' data-no-mail="1"' : '' ?><?= $quoteSent ? ' data-sent="1"' : '' ?> onsubmit="var s=document.querySelector('[data-case-product] select'); var p=this.querySelector('input[name=product]'); if (p && s) { p.value = s.value; } if (!p || !p.value) { alert('Välj en produkt innan offerten förhandsgranskas.'); return false; } if (this.getAttribute('data-busy')==='1') { return false; } this.setAttribute('data-busy','1'); var b=this.querySelector('button'); if (b) { b.setAttribute('aria-busy','true'); setTimeout(function(){ b.disabled=true; }, 0); } return true;">
            <?= $csrf ?><?= $hidden ?>
            <input type="hidden" name="action" value="inkorg.send_quote">
            <input type="hidden" name="thread" value="<?= e($open['id']) ?>">
            <input type="hidden" name="dry" value="1">
            <input type="hidden" name="template_only" value="1">
            <input type="hidden" name="force_product" value="1">
            <input type="hidden" name="product" value="<?= e($productKey) ?>">
            <button class="ix-btn" type="submit"<?= ($quoteSent || $quoteTo === '' || $productKey === '' || $quoteClassBlock !== '') ? ' disabled' : '' ?><?= $quoteTo === '' ? ' title="Hittar ingen giltig kundadress – offerten skickas inte till formulärtjänstens adress."' : '' ?>>Förhandsgranska</button>
        </form>
        <form method="post" action="<?= $post ?>" data-panel-quote data-manual-quote="1" data-to="<?= e($quoteTo) ?>" data-senders="<?= $quoteSenderAttr ?>"<?= $quoteWarnAttr ?><?= $quoteTo === '' ? ' data-no-mail="1"' : '' ?><?= $quoteOut ? ' data-sent="1"' : '' ?><?= !$quoteOut && flow_inkorg_quote_risk((string) ($open['id'] ?? ''), $productKey) ? ' data-risk="1"' : '' ?><?= $quotePrev !== '' ? ' data-prev="' . e($quotePrev) . '"' : '' ?><?= $quoteDup !== '' ? ' data-dup="' . e($quoteDup) . '"' : '' ?> onsubmit="<?= $quoteOnsubmit ?>">
            <?= $csrf ?><?= $hidden ?>
            <input type="hidden" name="action" value="inkorg.send_quote">
            <input type="hidden" name="thread" value="<?= e($open['id']) ?>">
            <input type="hidden" name="dry" value="0">
            <input type="hidden" name="manual_now" value="1">
            <input type="hidden" name="confirm_risk" value="0">
            <input type="hidden" name="confirm_override" value="0"><input type="hidden" name="confirm_reason" value="">
            <input type="hidden" name="send_key" value="<?= e(bin2hex(random_bytes(8))) ?>">
            <input type="hidden" name="template_only" value="1">
            <input type="hidden" name="force_product" value="1">
            <input type="hidden" name="product" value="<?= e($productKey) ?>">
            <?php if ($quoteOut): ?>
            <button class="ix-btn is-primary" type="submit"<?= ($quoteTo === '' || $productKey === '') ? ' disabled' : '' ?><?= $quoteTo === '' ? ' title="Hittar ingen giltig kundadress – offerten skickas inte till formulärtjänstens adress."' : '' ?>>Skicka offert igen</button>
            <?php else: ?>
            <button class="ix-btn is-primary" type="submit"<?= ($quoteTo === '' || $productKey === '') ? ' disabled' : '' ?><?= $quoteTo === '' ? ' title="Hittar ingen giltig kundadress – offerten skickas inte till formulärtjänstens adress."' : '' ?>>Skicka offert</button>
            <?php endif; ?>
        </form>
            </div>
            <p class="ix-quote-status" data-quote-status role="status" aria-live="polite" hidden></p>
            <p class="ix-hint"><?= e(flow_copy('Ändringar sparas direkt och Grok lär sig av dem.', 'Ändringar sparas direkt och används för att förbättra automatiken.')) ?></p>
            <?php endif; ?>
        </section>
        <?php // Finns kontakten visas ärendets påminnelse som rad i kundblocket; utan kontakt är länken här enda vägen dit. ?>
        <?php $caseReminderHere = $caseReminder['id'] < 1 || $ktId === ''; ?>
        <?php if (!empty($open['duplicate_of']) || !empty($open['same_customer']) || $caseReminderHere): ?>
        <section class="ix-lowsec">
        <?php if (!empty($open['duplicate_of'])): ?>
        <?php
            $dupId = (string) $open['duplicate_of'];
            $dupSubject = '';
            foreach ($panelThreads as $dupThread) {
                if (!is_array($dupThread) || (string) ($dupThread['id'] ?? '') !== $dupId) {
                    continue;
                }
                $dupSubject = trim((string) ((array) ($dupThread['first'] ?? [])['subject'] ?? ''));
                break;
            }
            $dupCaption = function_exists('flow_hs_import_duplicate_caption')
                ? flow_hs_import_duplicate_caption($dupId, $dupSubject)
                : ('Dubblett av ' . ($dupSubject !== '' ? $dupSubject : $dupId));
            if ($dupSubject === '') {
                foreach ((array) ($open['messages'] ?? []) as $dupMsg) {
                    if (!is_array($dupMsg)) {
                        continue;
                    }
                    $dupBody = trim((string) ($dupMsg['body'] ?? ''));
                    if (str_starts_with($dupBody, 'Dubblett av ')) {
                        $dupCaption = $dupBody;
                        break;
                    }
                }
            }
        ?>
        <div class="ix-k"><?= e($dupCaption) ?></div><div class="ix-prev"><a href="<?= $q(['id' => $dupId]) ?>">Öppna originalärendet</a></div>
        <?php endif; ?>
        <?php if (!empty($open['same_customer'])): ?><div class="ix-k"><?= e(flow_copy('Samma kund', 'Samma kontakt')) ?></div><?php foreach ($open['same_customer'] as $sc): ?><div class="ix-prev"><a href="<?= $q(['id' => $sc]) ?>"><?= e($sc) ?></a></div><?php endforeach; ?><?php endif; ?>
        <?php if ($caseReminder['id'] < 1): ?><div class="ix-lowacts"><?= flow_inkorg_case_reminder_anchor((string) $open['id'], (string) $caseCompany, 'ix-chip') ?></div><?php elseif ($ktId === ''): ?><div class="ix-lowacts"><div class="ix-prev ix-reminder"><a href="<?= e($caseReminder['href']) ?>"><?= e($caseReminder['label']) ?></a></div></div><?php endif; ?>
        </section>
        <?php endif; ?>
        </div>
        </div>
        <?php
        // Gemensamma kundblocket (src/kundkort.php): Kontakt, sektioner där kunden finns, Visa historik.
        $kkEmails = array_values(array_filter(array_map('strval', (array) ($boxCust['emails'] ?? []))));
        echo flow_kundkort_block(null, $kkId, [
            'name' => $custName,
            'address' => $custAddr,
            'phone' => $kkPhone ?? (string) ($boxCust['phone'] ?? ''),
            'email' => $kkEmail ?? (string) ($kkEmails[0] ?? ''),
        ], [
            'contact_href' => $kkUrl,
            'skip' => ['arenden' => (string) $open['id']],
            'note' => $kkNote,
        ]);
        if (is_array($cpSaved)): ?>
        <p class="ix-cp-note">Kontaktperson ändrad<?= $cpByName !== '' ? ' av ' . e($cpByName) : '' ?></p>
        <?php endif; ?>
        </div>
    </aside>
    </div>
    <div class="ix-toast" id="ix-toast" hidden><span data-toast-text></span></div>
</div>
<?php
$ixLap('ix_side');
} catch (Throwable $e) {
    $ixFallback = ($part === 'thread' || $part === 'all')
        && flow_inkorg_thread_catch_fallback($e, $open ?? null, (string) ($ixSubject ?? ''));
    if ($ixFallback) {
        // Tråden är laddad: visningen är förenklad (ämne, avsändare, ren text), inget svarsformulär.
    } elseif ($part === 'thread') {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        flow_inkorg_thread_part_fail($e, 'ix_render');
    } else {
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'ix_render ' . $e::class, ['no_webhook' => true]);
    }
    echo '<div class="ix-cmain"><p class="empty">Ärendet kunde inte öppnas.</p></div>';
    }
}
endif; ?>
</section>
<?php
if ($part === 'thread' || $part === 'all') {
    $html = (string) ob_get_clean();
    if (function_exists('flow_timing_span')) {
        flow_timing_span('db', $ixDb);
        flow_timing_span('render', max(0, microtime(true) - $ixWall - $ixDb));
    }
    $markRead = is_array($open)
        && flow_inkorg_is_unread($open, $me)
        && (string) ($open['import_source'] ?? '') !== 'helpscout_import';
    $readOnOpen = $markRead && empty($ixPrefetch);
    if ($part === 'all') {
        flow_json([
            'ok' => true,
            'html' => (string) ($fast['html'] ?? ''),
            'range' => (string) ($fast['range'] ?? ''),
            'total' => (int) ($fast['total'] ?? 0),
            'page' => (int) ($fast['page'] ?? 1),
            'pages' => (int) ($fast['pages'] ?? 1),
            'counts' => (array) ($fast['counts'] ?? []),
            'counts_fresh' => (int) ($fast['counts_fresh'] ?? 0),
            'unread' => (int) ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0),
            'title' => (string) ($fast['view']['name'] ?? 'Inkorg'),
            'view' => $flowIxJsonView,
            'box' => $box,
            'typ' => (string) ($fast['typ'] ?? ''),
            'stale' => 0,
            'thread' => [
                'ok' => true,
                'html' => $html,
                'id' => is_array($open) ? (string) $open['id'] : '',
                'view' => $flowIxJsonView,
                'box' => $box,
                'read_on_open' => $readOnOpen,
                'mark_read' => $markRead,
                'rev' => is_array($open) ? flow_inkorg_thread_rev($open) : '',
            ],
        ]);
    }
    flow_json([
        'ok' => true,
        'html' => $html,
        'id' => is_array($open) ? (string) $open['id'] : '',
        'view' => $flowIxJsonView,
        'box' => $box,
        'read_on_open' => $readOnOpen,
        'mark_read' => $markRead,
        'rev' => is_array($open) ? flow_inkorg_thread_rev($open) : '',
    ]);
}
?>
<div class="ix-toast ix-sent-toast" id="ix-sent-toast" role="status" aria-live="polite" hidden><span data-sent-text></span></div>
</div>
<script src="<?= e(flow_asset_url('assets/js/inkorg-nav.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-quote-send.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-attachments.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-page.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-svar.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-calendar.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-pamin.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-merge.js')) ?>"></script>
<?php if (flow_copy_core()): ?>
<script src="<?= e(flow_asset_url('assets/js/inkorg-keys.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-presence.js')) ?>"></script>
<script src="<?= e(flow_asset_url('assets/js/inkorg-mentions.js')) ?>"></script>
<?php endif; ?>

<?php if (function_exists('flow_inkorg_reply_files_script')) { echo flow_inkorg_reply_files_script(); } ?>
<?php if (function_exists('flow_inkorg_design_script')) { echo flow_inkorg_design_script(); } ?>

</div>
<?php
$html = (string) ob_get_clean();
if ($part === 'app') {
    if (function_exists('flow_timing_span')) {
        flow_timing_span('db', $ixDb);
        flow_timing_span('render', max(0, microtime(true) - $ixWall - $ixDb));
    }
    $appCounts = is_array($flowAppCounts) ? $flowAppCounts : [];
    flow_json([
        'ok' => true,
        'html' => $html,
        'view' => $flowIxJsonView,
        'box' => $box,
        'counts' => is_array($appCounts['counts'] ?? null) ? $appCounts['counts'] : $counts,
        'unread' => (int) ($appCounts['unread'] ?? ($GLOBALS['_FLOW_INKORG_UNREAD'] ?? 0)),
        'counts_fresh' => (int) ($appCounts['fresh'] ?? 0),
    ]);
}
if (function_exists('flow_timing_span')) {
    flow_timing_span('db', $ixDb);
    flow_timing_span('render', max(0, microtime(true) - $ixWall - $ixDb));
}
return $html;
