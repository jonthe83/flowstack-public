<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AiGateway.php';
require_once __DIR__ . '/AiView.php';
require_once __DIR__ . '/AiQueue.php';
require_once __DIR__ . '/AiQueueView.php';

/**
 * Sidan p=ai-medarbetare (GET och POST). Ordningen är fast och varje steg avbryter:
 *   1. flaggan av (eller tenant som inte stämmer med inloggningen): 404 «Not found», ingen DB-kontakt
 *   2. inte tenant-admin: 403 «Bara admin.» (GET och POST). Enda undantaget: en person med säker identitet (flow_personal_login_person,
 *      inte i öppna demon) får nå fliken godkannande (GET t=godkannande) och actions ai.draft_approve / ai.draft_reject. Allt annat är admin.
 *   3. POST utan giltig CSRF: 419
 *   4. POST med okänd action: 400
 *   5. åtgärden, en loggrad per ändring, sedan 303 tillbaka (PRG)
 * Beslut om utkast prövas dessutom mot flow_ai_may_decide (admin eller ansvarig för ärendet).
 * Tenanten kommer alltid från inloggningen, aldrig från formulär eller URL. Inget här skickar mejl eller sms.
 */

/** Actions som även en icke-admin med säker personidentitet får köra (och dess flik). */
const FLOW_AI_QUEUE_ACTIONS = ['ai.draft_approve', 'ai.draft_reject'];

/** Kvittenserna efter en omdirigering. Bara koden (m=…) går i adressen, aldrig text. @return array<string, array{0: bool, 1: string}> kod => [lyckad, text] */
function flow_ai_messages(): array
{
    return [
        'saved' => [true, 'Sparat.'],
        'nochange' => [true, 'Ingenting ändrades.'],
        'badcap' => [false, 'Ogiltigt tak. Ange hela kronor mellan 0 och 100 000. Inget sparades.'],
        'bad' => [false, 'Ogiltigt värde. Inget sparades.'],
        'fail' => [false, 'Det gick inte att spara.'],
        'paused' => [true, 'Nödstopp: all AI är pausad.'],
        'resumed' => [true, 'AI är återupptagen.'],
        'account_on' => [true, 'AI-kontot är påslaget.'],
        'account_off' => [true, 'AI-kontot är avstängt.'],
        'draft_approved' => [true, 'Utkastet är godkänt. Inget skickades.'],
        'draft_rejected' => [true, 'Utkastet är avvisat.'],
        'gone' => [false, 'Utkastet är redan avgjort eller finns inte längre.'],
        'noperm' => [false, 'Bara admin eller den som är ansvarig för ärendet får avgöra utkastet.'],
        'draft_paused' => [false, 'AI är pausad (nödstopp). Utkast kan avvisas men inte godkännas.'],
    ];
}

/** Flikarna (t=). */
const FLOW_AI_TABS = ['oversikt', 'konto', 'godkannande', 'logg'];

const FLOW_AI_LOG_PAGE = 50;

/** @return array{status: int, text: string, html: string, location: string} */
function flow_ai_reply(int $status, string $text = '', string $html = '', string $location = ''): array
{
    return ['status' => $status, 'text' => $text, 'html' => $html, 'location' => $location];
}

/** Adress till sidan (alltid via flow_url, bara whitelistade delar). */
function flow_ai_route_url(string $tab, string $msg = '', string $kind = ''): string
{
    return flow_url('index.php?p=ai-medarbetare&t=' . (in_array($tab, FLOW_AI_TABS, true) ? $tab : 'oversikt') . ($msg !== '' ? '&m=' . rawurlencode($msg) : '') . (AiCatalog::isDraftKind($kind) ? '&k=' . rawurlencode($kind) : ''));
}

/** Tak i hela kronor (tom = 0) till ören. null = ogiltigt. */
function flow_ai_cap_from_kr(mixed $raw): ?int
{
    if (!is_string($raw)) {
        return null;
    }
    $raw = str_replace([' ', "\u{00A0}"], '', trim($raw));
    if ($raw === '') {
        return 0;
    }

    return preg_match('/^\d{1,6}$/', $raw) === 1 && (int) $raw <= 100000 ? (int) $raw * 100 : null;
}

/** ai.settings_save: allt valideras före första skrivningen. Saknat tak-fält behåller taket. @param array<string, mixed> $post @return string kvittenskod */
function flow_ai_act_settings_save(array $post, string $actor): string
{
    $repo = flow_ai_repo();
    $old = $repo->appSettings();
    $caps = [];
    foreach (array_keys(AiCatalog::APPS) as $app) {
        $caps[$app] = array_key_exists('cap_' . $app, $post) ? flow_ai_cap_from_kr($post['cap_' . $app]) : $old[$app]['cap_ore'];
        if ($caps[$app] === null) {
            return 'badcap';
        }
    }
    $enabled = ($post['enabled'] ?? '') === '1';
    $enabledBefore = $repo->settings()['enabled'];
    $changed = false;
    // Hela skrivsekvensen (inställningar, appar, loggrader) är en transaktion: ett fel lämnar ingen halv sparning.
    $ok = $repo->transaction(static function () use ($repo, $post, $actor, $old, $caps, $enabled, $enabledBefore, &$changed): bool {
        if ($enabled !== $enabledBefore) {
            if (!$repo->saveSettings(['enabled' => $enabled], $actor) || !$repo->log('', 'installning', 'Hela företaget: ' . ($enabled ? 'på' : 'av') . '.', '', '', $actor)) {
                return false;
            }
            $changed = true;
        }
        foreach (AiCatalog::APPS as $app => $name) {
            $on = ($post['app_' . $app] ?? '') === '1';
            if ($on === $old[$app]['enabled'] && $caps[$app] === $old[$app]['cap_ore']) {
                continue;
            }
            if (!$repo->saveApp($app, $on, $caps[$app])) {
                return false;
            }
            $what = [];
            if ($on !== $old[$app]['enabled']) {
                $what[] = $name . ': ' . ($on ? 'på' : 'av') . '.';
            }
            if ($caps[$app] !== $old[$app]['cap_ore']) {
                $what[] = $name . ': tak ' . intdiv($caps[$app], 100) . ' kr.';
            }
            foreach ($what as $line) {
                if (!$repo->log($app, 'installning', $line, '', '', $actor)) {
                    return false;
                }
            }
            $changed = true;
        }

        return true;
    });

    return !$ok ? 'fail' : ($changed ? 'saved' : 'nochange');
}

/** ai.perms_save: bara katalognycklar som inte är låsta. Låsta och okända nycklar i POST ignoreras. @param array<string, mixed> $post */
function flow_ai_act_perms_save(array $post, string $actor): string
{
    $repo = flow_ai_repo();
    $old = $repo->permissions();
    $sent = is_array($post['perm'] ?? null) ? $post['perm'] : [];
    $new = [];
    foreach (array_keys(AiCatalog::PERMS) as $key) {
        if (AiCatalog::isPermKey($key)) {
            $new[$key] = ($sent[$key] ?? '') === '1';
        }
    }
    $diff = array_filter($new, static fn (bool $v, string $k): bool => $v !== AiCatalog::granted($k, $old), ARRAY_FILTER_USE_BOTH);
    if ($diff === []) {
        return 'nochange';
    }
    // Rättigheterna och loggraderna är en transaktion (savePermissions nästlar i den): allt eller inget.
    $ok = $repo->transaction(static function () use ($repo, $new, $diff, $actor): bool {
        if (!$repo->savePermissions($new)) {
            return false;
        }
        foreach ($diff as $key => $on) {
            if (!$repo->log('', 'rattighet', 'Rättighet «' . AiCatalog::PERMS[$key][1] . '» (' . $key . '): ' . ($on ? 'på' : 'av') . '.', '', '', $actor)) {
                return false;
            }
        }

        return true;
    });

    return $ok ? 'saved' : 'fail';
}

/** ai.account_toggle: active=1 slår på, active=0 stänger av, allt annat är ogiltigt. @param array<string, mixed> $post */
function flow_ai_act_account_toggle(array $post, string $actor): string
{
    $v = $post['active'] ?? null;
    if ($v !== '1' && $v !== '0') {
        return 'bad';
    }
    $on = $v === '1';
    $repo = flow_ai_repo();
    if ($on === $repo->settings()['account_active']) {
        return 'nochange';
    }
    $ok = $repo->transaction(static fn (): bool => $repo->saveSettings(['account_active' => $on], $actor) && $repo->log('', 'konto', 'AI-kontot: ' . ($on ? 'påslaget' : 'avstängt') . '.', '', '', $actor));

    return !$ok ? 'fail' : ($on ? 'account_on' : 'account_off');
}

/**
 * Hela beslutet utan globala indata, så att det går att testa. Anroparen ger tenant ur inloggningen och svaret på
 * admin- och CSRF-frågan. Svaret är status plus text, html (innehåll till flow_layout) eller location (303).
 * $person är den säkert identifierade inloggade personen (flow_personal_login_person) eller null. En icke-admin med person når
 * bara fliken godkannande och actions ai.draft_approve / ai.draft_reject. Utan person, eller för allt annat: 403.
 *
 * @param array<string, mixed> $get
 * @param array<string, mixed> $post
 * @param array<string, mixed>|null $person
 * @return array{status: int, text: string, html: string, location: string}
 */
function flow_ai_dispatch(int $tenant, string $method, array $get, array $post, bool $admin, bool $csrfOk, string $actor, ?array $person = null): array
{
    if (!flow_ai_tenant_ok($tenant)) {
        return flow_ai_reply(404, "Not found\n"); // samma svar som reserverade slugar i index.php
    }
    $method = strtoupper($method);
    $action = is_string($post['action'] ?? null) ? $post['action'] : '';
    if (!$admin) {
        $queueOnly = $person !== null && (
            (($method === 'GET' || $method === 'HEAD') && ($get['t'] ?? null) === 'godkannande')
            || ($method === 'POST' && in_array($action, FLOW_AI_QUEUE_ACTIONS, true))
        );
        if (!$queueOnly) {
            return flow_ai_reply(403, 'Bara admin.');
        }
    }
    if ($method === 'POST') {
        if (!$csrfOk) {
            return flow_ai_reply(419, 'Ogiltig session. Ladda om sidan.');
        }
        $actor = $actor !== '' ? $actor : ($admin ? 'admin' : 'person');
        $tab = is_string($post['t'] ?? null) && in_array($post['t'], FLOW_AI_TABS, true) ? $post['t'] : 'oversikt';
        $kind = '';
        switch ($action) {
            case 'ai.draft_approve':
            case 'ai.draft_reject':
                $id = is_string($post['id'] ?? null) && preg_match('/^\d{1,18}$/', $post['id']) === 1 ? (int) $post['id'] : 0;
                $code = $id > 0 ? flow_ai_act_decide($id, $action === 'ai.draft_approve' ? 'approve' : 'reject', $admin, $person, $actor) : 'gone';
                $tab = 'godkannande';
                $kind = flow_ai_queue_kind($post['k'] ?? null);
                break;
            case 'ai.settings_save':
                $code = flow_ai_act_settings_save($post, $actor);
                $tab = 'oversikt';
                break;
            case 'ai.perms_save':
                $code = flow_ai_act_perms_save($post, $actor);
                $tab = 'konto';
                break;
            case 'ai.account_toggle':
                $code = flow_ai_act_account_toggle($post, $actor);
                $tab = 'konto';
                break;
            case 'ai.pause':
                $code = flow_ai_pause($tenant, $actor) ? 'paused' : 'fail';
                break;
            case 'ai.resume':
                $code = flow_ai_resume($tenant, $actor) ? 'resumed' : 'fail';
                break;
            default:
                return flow_ai_reply(400, 'Okänd åtgärd.');
        }

        return flow_ai_reply(303, '', '', flow_ai_route_url($tab, $code, $kind));
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        return flow_ai_reply(405, 'Metoden stöds inte.');
    }

    return flow_ai_reply(200, '', flow_ai_render($tenant, $get, $admin, $person));
}

/**
 * Ritar fliken. Alla värden ur $get prövas mot whitelist eller heltal. Icke-admin får alltid fliken godkannande.
 *
 * @param array<string, mixed> $get
 * @param array<string, mixed>|null $person
 */
function flow_ai_render(int $tenant, array $get, bool $admin = true, ?array $person = null): string
{
    $tab = !$admin ? 'godkannande' : (is_string($get['t'] ?? null) && in_array($get['t'], FLOW_AI_TABS, true) ? $get['t'] : 'oversikt');
    $msgs = flow_ai_messages();
    $m = is_string($get['m'] ?? null) ? ($msgs[$get['m']] ?? null) : null;
    $status = flow_ai_status($tenant);
    $repo = flow_ai_repo();
    $pending = null;
    $content = match ($tab) {
        'godkannande' => (static function () use ($admin, $person, $get, $status, &$pending): string {
            $kind = flow_ai_queue_kind($get['k'] ?? null);
            $q = flow_ai_queue_load($admin, $person, $kind);
            $pending = $q['counts']['all'];

            return flow_ai_view_queue($q['rows'], $q['counts'], $kind, (bool) $status['paused']);
        })(),
        'konto' => flow_ai_view_account($status, $repo->permissions()),
        'logg' => (static function () use ($repo, $get): string {
            $f = is_string($get['f'] ?? null) && in_array($get['f'], AiCatalog::LOG_KINDS, true) ? $get['f'] : '';
            $off = is_string($get['off'] ?? null) && preg_match('/^\d{1,6}$/', $get['off']) === 1 ? (int) $get['off'] : 0;

            return flow_ai_view_log($repo->logList($f, FLOW_AI_LOG_PAGE + 1, $off), $f, $off, FLOW_AI_LOG_PAGE); // en rad extra visar om det finns en nästa sida
        })(),
        default => flow_ai_view_overview($status),
    };

    $pending ??= flow_ai_queue_pending($admin, $person);

    return flow_ai_view_page($tab, $status, $m === null ? '' : flow_ai_view_notice($m[0], $m[1]), $content, $admin, $pending);
}

/** Sidan p=ai-medarbetare. Avslutar alltid. */
function flow_ai_route(): never
{
    $tenant = function_exists('flow_tenant_mode') && flow_tenant_mode() ? flow_auth_tenant_id() : 1;
    $on = flow_ai_tenant_ok($tenant); // flaggan före allt annat: av ger 404 utan att auth, session eller DB prövas vidare
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $admin = $on && function_exists('flow_is_admin') && flow_is_admin();
    // Icke-admin: bara en säkert identifierad person (e-posten finns i personregistret), aldrig i öppna demon.
    $person = $on && !$admin && function_exists('flow_personal_login_person') && !(function_exists('flow_demo_open_active') && flow_demo_open_active())
        ? flow_personal_login_person() : null;
    $csrf = ($admin || $person !== null) && strtoupper($method) === 'POST' && flow_csrf_ok();
    $actor = $admin || $person !== null ? (string) (function_exists('flow_auth_user_email') ? flow_auth_user_email() : '') : '';
    $r = flow_ai_dispatch($tenant, $method, $_GET, $_POST, $admin, $csrf, $actor, $person);
    header('Cache-Control: no-store', true, $r['status']); // tredje argumentet sätter statuskoden
    header('X-Robots-Tag: noindex');
    if ($r['location'] !== '') {
        header('Location: ' . $r['location'], true, 303);
        exit;
    }
    if ($r['html'] !== '') {
        flow_layout('AI-medarbetare · Flowstack', 'installningar', $r['html']);
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    echo $r['text'];
    exit;
}
