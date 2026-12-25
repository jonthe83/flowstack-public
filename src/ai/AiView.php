<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AiGateway.php';

/**
 * HTML för AI-medarbetaren. Rena funktioner: ingen SQL, ingen session, inga globaler. Routen (AiRoute.php) hämtar
 * data och anropar dem. Mockuper: /flowstack-mockups/ai_medarbetare_v1/ai_installningar, ai_rattigheter, ai_logg_stopp.
 *
 * REGLER FÖR DEN SOM FYLLER UT LAYOUTEN
 *  - All output som kommer från data (namn, texter, id, tal) ska gå genom e(). Ingen rå konkatenering.
 *  - Alla POST-formulär ska ha flow_csrf_field(), method="post" och action = flow_ai_view_action_url().
 *  - Formulärfälten och action-namnen nedan är routens kontrakt. Byt inte namn på dem:
 *      ai.settings_save   enabled=1 (hela företaget), app_<app>=1 (app på), cap_<app>=hela kronor (tak)
 *      ai.perms_save      perm[<nyckel>]=1 (bara nycklar ur AiCatalog::PERMS som inte är låsta)
 *      ai.account_toggle  active=1 eller 0
 *      ai.pause, ai.resume (inga fält utom t=<flik> för att landa på rätt flik)
 *  - Tenant skickas aldrig i formulär. Låsta rättigheter (AiCatalog::LOCKED) visas som avstängda och disabled, utan name.
 *  - Knappar: btn-prim (primär, under .resp-page), btn-quiet (sekundär). Egna klasser: ai-* i assets/css/ai.css,
 *    länkad överst i flow_ai_view_page. Återanvänds: u-card, u-input, login-badge, login-rows.
 *  - Ingen Ångra, ingen export och inga Kopplingar än. Fliken Väntar på godkännande ritas av AiQueueView.php (steg 2a).
 *
 * VYFUNKTIONER OCH PARAMETRAR
 *  flow_ai_view_page(string $tab, array $status, string $notice, string $content, bool $admin = true, ?int $pending = null): string
 *      $admin false = en ansvarig person som bara ser fliken godkannande (ingen Pausa, inga banners). $pending = antal väntande för badgen.
 *      $tab oversikt|konto|godkannande|logg. $status = flow_ai_status() (flag, account_active, paused, enabled, period, apps[app] =
 *      enabled, cap_ore, used_ore, pct, state). $notice färdig HTML från flow_ai_view_notice(). $content från en av vyerna.
 *      Ritar rubrik, statusbadge, Pausa/Återuppta, fliknavigering, banners ≥ 80 % och stoppkortet på fliken Logg.
 *  flow_ai_view_notice(bool $ok, string $text): string        kvittensruta (role="status")
 *  flow_ai_view_overview(array $status): string               fliken Påslag per app: företag på/av, app på/av, tak i kr, förbrukat, status
 *  flow_ai_view_account(array $status, array<string,bool> $perms): string
 *      fliken AI-kontot: rättighetsgrupper (read, do, out) ur AiCatalog::PERMS, de låsta nycklarna, Stäng av/Slå på kontot
 *  flow_ai_view_log(array $rows, string $filter, int $offset, int $limit): string
 *      fliken Logg. $rows = AiRepository::logList (id, created_at, app, kind, summary, ref_kind, ref_id, actor), upp till
 *      $limit + 1 rader (raden över $limit visas inte, den betyder att det finns en nästa sida). $filter = loggtyp eller ''.
 *  flow_ai_settings_card_html(): string                       länkkortet i Inställningar (bara admin, bara flagga på)
 *  Små hjälpare: flow_ai_view_action_url(), flow_ai_view_kr(int $ore), flow_ai_view_state_label(string $state),
 *  flow_ai_view_state_class(string $state), flow_ai_view_meter(array $st), flow_ai_view_kind_label(string $kind).
 */

function flow_ai_view_action_url(): string
{
    return flow_url('index.php?p=ai-medarbetare');
}

/** Ören som «12,50 kr». */
function flow_ai_view_kr(int $ore): string
{
    return number_format($ore / 100, $ore % 100 === 0 ? 0 : 2, ',', "\u{00A0}") . ' kr';
}

function flow_ai_view_state_label(string $state): string
{
    return match ($state) {
        'ok' => 'Aktiv',
        'nara' => 'Nära taket',
        'tak' => 'Pausad (tak nått)',
        'inget_tak' => 'Inget tak: inga anrop',
        default => 'Av',
    };
}

/** Klass för statustaggen (färg). Förbrukning 80 % = gul, 100 % = pausad (röd). */
function flow_ai_view_state_class(string $state): string
{
    return match ($state) {
        'ok' => 'ai-tag ai-tag--ok',
        'nara' => 'ai-tag ai-tag--warn',
        'tak' => 'ai-tag ai-tag--stop',
        default => 'ai-tag',
    };
}

/** Loggtypens visningsnamn. Okänd typ visas som den är. */
function flow_ai_view_kind_label(string $kind): string
{
    return match ($kind) {
        'gjort' => 'Gjort',
        'utkast' => 'Utkast',
        'forslag' => 'Förslag',
        'paus' => 'Paus',
        'aterupptag' => 'Återupptagen',
        'tak' => 'Tak nått',
        'rattighet' => 'Rättighet',
        'konto' => 'Konto',
        'installning' => 'Inställning',
        'godkand' => 'Godkänt',
        'avvisad' => 'Avvisat',
        default => $kind,
    };
}

/** Förbrukningsstapeln för en app. Inget tak ger ett streck. @param array{cap_ore: int, used_ore: int, pct: int, state: string} $st */
function flow_ai_view_meter(array $st): string
{
    if ($st['cap_ore'] <= 0) {
        return '<span class="ai-meter is-off"><span>–</span></span>';
    }
    $cls = match ($st['state']) {
        'nara' => ' is-warn',
        'tak' => ' is-full',
        default => '',
    };

    return '<div class="ai-meter' . $cls . '"><div class="ai-meter-bar"><i style="width:' . min(100, (int) $st['pct']) . '%"></i></div>'
        . '<span>' . e(flow_ai_view_kr((int) $st['used_ore'])) . ' av ' . e(flow_ai_view_kr((int) $st['cap_ore'])) . ' · ' . (int) $st['pct'] . ' %</span></div>';
}

function flow_ai_view_notice(bool $ok, string $text): string
{
    return '<p class="flash ai-notice' . ($ok ? '' : ' ai-notice--fel') . '" role="status">' . e($text) . '</p>';
}

/**
 * $admin false (en ansvarig person som bara får se fliken godkannande): ingen Pausa/Återuppta, bara den fliken och inga tak-banners.
 * $pending = antal väntande utkast för badgen på fliken godkannande (null = ingen badge).
 *
 * @param array<string, mixed> $status
 */
function flow_ai_view_page(string $tab, array $status, string $notice, string $content, bool $admin = true, ?int $pending = null): string
{
    $tabs = ['oversikt' => 'Översikt och påslag', 'konto' => 'AI-konto och rättigheter', 'godkannande' => 'Väntar på godkännande', 'logg' => 'Logg'];
    if (!$admin) {
        $tabs = ['godkannande' => $tabs['godkannande']];
    }
    [$tone, $badge] = $status['paused'] ? ['paus', 'Pausad (nödstopp)'] : (($status['enabled'] && $status['account_active']) ? ['ok', 'Aktiv'] : ['av', 'Av']);
    $h = '<link rel="stylesheet" href="' . e(flow_asset_url('assets/css/ai.css')) . '">'
        . '<div class="links-page settings-page resp-page ai-page"><div class="ai-top"><div><h1>AI-medarbetare</h1>'
        . '<p class="u-lead">Gäller hela företaget. AI:n läser och föreslår fritt. Allt som går ut till kunder blir ett utkast som en människa godkänner.</p></div>'
        . '<div class="ai-top-r"><span class="ai-status ai-status--' . e($tone) . '"><i></i>' . e($badge) . '</span>'
        . (!$admin ? '' : '<form method="post" action="' . e(flow_ai_view_action_url()) . '" class="ai-pause-form">' . flow_csrf_field()
        . '<input type="hidden" name="t" value="' . e($tab) . '">'
        . ($status['paused']
            ? '<input type="hidden" name="action" value="ai.resume"><button class="btn-quiet" type="submit">Återuppta AI</button>'
            : '<input type="hidden" name="action" value="ai.pause"><button class="btn-quiet ai-pause" type="submit">Pausa AI</button>')
        . '</form>')
        . '</div></div><nav class="ai-tabs" aria-label="AI-medarbetare">';
    foreach ($tabs as $key => $label) {
        $h .= '<a href="' . e(flow_url('index.php?p=ai-medarbetare&t=' . $key)) . '"' . ($key === $tab ? ' class="is-on" aria-current="page"' : '') . '>' . e($label)
            . ($key === 'godkannande' && $pending !== null && function_exists('flow_ai_queue_badge') ? flow_ai_queue_badge($pending) : '') . '</a>';
    }
    $h .= '</nav>' . $notice;
    foreach ($admin ? $status['apps'] : [] as $app => $st) {
        $h .= $st['enabled'] ? flow_ai_cap_banner_render((string) $app, $st) : '';
    }
    if ($tab === 'logg' && $admin) {
        $h .= flow_ai_view_stop_card((bool) $status['paused']);
    }

    return $h . $content . '</div>';
}

/** Stoppkortet överst på fliken Logg. Samma formulär som i sidhuvudet: ai.pause eller ai.resume, t=logg. */
function flow_ai_view_stop_card(bool $paused): string
{
    $text = $paused
        ? 'All AI är pausad för hela företaget. Det som redan är gjort finns kvar i loggen.'
        : 'Pausar AI:n i alla appar för hela företaget. Inga nya förslag eller utkast körs förrän AI slås på igen. Det som redan är gjort finns kvar i loggen.';

    return '<section class="ai-stop"><div><strong>' . e($paused ? 'AI är pausad' : 'Stoppa AI-medarbetaren direkt') . '</strong><p>' . e($text) . '</p></div>'
        . '<form method="post" action="' . e(flow_ai_view_action_url()) . '">' . flow_csrf_field()
        . '<input type="hidden" name="t" value="logg"><input type="hidden" name="action" value="' . ($paused ? 'ai.resume' : 'ai.pause') . '">'
        . '<button class="ai-stop-btn" type="submit">' . ($paused ? 'Återuppta AI' : 'Pausa AI') . '</button></form></section>';
}

/** @param array<string, mixed> $status */
function flow_ai_view_overview(array $status): string
{
    $h = '<form method="post" action="' . e(flow_ai_view_action_url()) . '" class="u-card ai-card">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="ai.settings_save">'
        . '<div class="ai-card-hd"><div><h2>Påslag per app</h2><p class="u-lead">Slå på AI-medarbetaren i de appar där den ska hjälpa till. Varje app har ett eget kostnadstak per månad. När taket nås pausas AI:n i den appen tills nästa månad eller tills taket höjs.</p></div>'
        . '<label class="ai-master"><input type="checkbox" role="switch" name="enabled" value="1"' . ($status['enabled'] ? ' checked' : '') . '> <span>AI på för hela företaget</span></label></div>'
        . '<div class="ai-table-wrap"><table class="ai-table ai-apps"><thead><tr><th>App</th><th>På</th><th>Kostnadstak</th><th>Förbrukat ' . e((string) $status['period']) . '</th><th>Status</th></tr></thead><tbody>';
    foreach (AiCatalog::APPS as $app => $name) {
        $st = $status['apps'][$app] ?? ['enabled' => false, 'cap_ore' => 0, 'used_ore' => 0, 'pct' => 0, 'state' => 'av'];
        $h .= '<tr' . ($st['enabled'] ? '' : ' class="is-off"') . '><td><strong>' . e($name) . '</strong></td>'
            . '<td><input type="checkbox" role="switch" name="app_' . e($app) . '" value="1"' . ($st['enabled'] ? ' checked' : '') . ' aria-label="' . e($name) . ' på"></td>'
            . '<td><span class="ai-cap"><input class="u-input" type="text" inputmode="numeric" name="cap_' . e($app) . '" value="' . e((string) intdiv((int) $st['cap_ore'], 100)) . '" size="7" aria-label="Tak i kronor för ' . e($name) . '"><span>kr/mån</span></span></td>'
            . '<td>' . flow_ai_view_meter($st) . '</td>'
            . '<td><span class="' . e(flow_ai_view_state_class((string) $st['state'])) . '">' . e(flow_ai_view_state_label((string) $st['state'])) . '</span></td></tr>';
    }

    return $h . '</tbody></table></div><p class="ai-foot-note">Utåt till kunder blir alltid utkast som en människa godkänner.</p>'
        . '<p class="settings-actions"><button class="btn-prim" type="submit">Spara</button></p></form>';
}

/**
 * @param array<string, mixed> $status
 * @param array<string, bool> $perms
 */
function flow_ai_view_account(array $status, array $perms): string
{
    $groups = ['read' => 'Får läsa', 'do' => 'Får göra själv', 'out' => 'Utåt till kunder (bara utkast)'];
    $locked = ['out.send_direct' => 'Skicka direkt till kund', 'out.delete_export' => 'Radera eller exportera data'];
    $h = '<form method="post" action="' . e(flow_ai_view_action_url()) . '" class="u-card ai-card">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="ai.perms_save"><input type="hidden" name="t" value="konto">'
        . '<h2>Rättigheter för AI-medarbetaren</h2><p class="u-lead">Rättigheterna gäller bara AI-kontot. Grått går inte att välja.</p><div class="ai-rights">';
    foreach ($groups as $g => $title) {
        $h .= '<div><h3>' . e($title) . '</h3>';
        foreach (AiCatalog::PERMS as $key => [$group, $label]) {
            if ($group === $g) {
                $h .= '<label class="ai-chk"><input type="checkbox" role="switch" name="perm[' . e($key) . ']" value="1"' . (AiCatalog::granted($key, $perms) ? ' checked' : '') . '><span><b>' . e($label) . '</b></span></label>';
            }
        }
        if ($g === 'out') {
            foreach ($locked as $label) { // låsta nycklar: ingen name, kan aldrig sparas
                $h .= '<label class="ai-chk is-dis ai-locked"><input type="checkbox" disabled><span><b>' . e($label) . '</b><small>Låst: AI gör aldrig detta</small></span></label>';
            }
        }
        $h .= '</div>';
    }
    $on = (bool) $status['account_active'];
    $h .= '</div><p class="settings-actions"><button class="btn-prim" type="submit">Spara rättigheter</button></p></form>';

    return $h . '<form method="post" action="' . e(flow_ai_view_action_url()) . '" class="u-card ai-card">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="ai.account_toggle"><input type="hidden" name="t" value="konto">'
        . '<input type="hidden" name="active" value="' . ($on ? '0' : '1') . '"><h2>AI-kontot</h2>'
        . '<p class="u-lead">AI-kontot är ' . ($on ? 'påslaget' : 'avstängt') . '. Det är ett eget konto som inte kan logga in.</p>'
        . '<button class="' . ($on ? 'btn-quiet ai-revoke' : 'btn-prim') . '" type="submit">' . ($on ? 'Stäng av AI-kontot' : 'Slå på AI-kontot') . '</button></form>';
}

/** @param list<array<string, mixed>> $rows */
function flow_ai_view_log(array $rows, string $filter, int $offset, int $limit): string
{
    $base = 'index.php?p=ai-medarbetare&t=logg' . ($filter !== '' ? '&f=' . rawurlencode($filter) : '');
    $h = '<section class="u-card ai-card"><h2>Logg</h2><div class="ai-filter"><span>Visa:</span>'
        . '<a class="ai-chip" href="' . e(flow_url('index.php?p=ai-medarbetare&t=logg')) . '"' . ($filter === '' ? ' aria-current="true"' : '') . '>Alla</a>';
    foreach (AiCatalog::LOG_KINDS as $k) {
        $h .= '<a class="ai-chip" href="' . e(flow_url('index.php?p=ai-medarbetare&t=logg&f=' . rawurlencode($k))) . '"' . ($k === $filter ? ' aria-current="true"' : '') . '>' . e(flow_ai_view_kind_label($k)) . '</a>';
    }
    $h .= '</div>';
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    if ($rows === []) {
        return $h . '<p class="u-lead">' . ($filter === '' ? 'Inget i loggen än.' : 'Inget i den här vyn.') . '</p></section>';
    }
    $h .= '<div class="ai-table-wrap"><table class="ai-table ai-log"><thead><tr><th>Tid</th><th>App</th><th>Vad AI:n gjorde</th><th>Typ</th><th>Av</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $app = (string) ($r['app'] ?? '');
        $h .= '<tr><td class="ai-time">' . e((string) ($r['created_at'] ?? '')) . '</td><td>' . e(AiCatalog::APPS[$app] ?? '–') . '</td>'
            . '<td>' . e((string) ($r['summary'] ?? '')) . '</td><td>' . e(flow_ai_view_kind_label((string) ($r['kind'] ?? ''))) . '</td><td>' . e((string) ($r['actor'] ?? '')) . '</td></tr>';
    }
    $h .= '</tbody></table></div>';
    $paging = ($offset > 0 ? '<a class="btn-quiet" href="' . e(flow_url($base . '&off=' . max(0, $offset - $limit))) . '">Nyare</a>' : '')
        . ($more ? '<a class="btn-quiet" href="' . e(flow_url($base . '&off=' . ($offset + $limit))) . '">Äldre</a>' : '');

    return $h . ($paging === '' ? '' : '<p class="ai-paging">' . $paging . '</p>') . '</section>';
}

/** Länkkortet i Inställningar. Tomt när flaggan är av. Anroparen kontrollerar admin. Visar 80 %-/tak-bannern. */
function flow_ai_settings_card_html(): string
{
    if (!flow_ai_enabled()) {
        return '';
    }
    $status = flow_ai_status(flow_tenant_param());
    $h = '<section class="u-card" id="ai-medarbetare"><h2>AI-medarbetare</h2><p class="u-lead">Påslag per app, kostnadstak, rättigheter och logg. Nödstopp finns på sidan.</p>';
    foreach ($status['apps'] as $app => $st) {
        $h .= $st['enabled'] ? flow_ai_cap_banner_render((string) $app, $st) : '';
    }

    return $h . '<p class="settings-actions"><a class="btn" href="' . e(flow_ai_view_action_url()) . '">Öppna AI-medarbetare</a></p></section>';
}
