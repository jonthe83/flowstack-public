<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/ai_flag.php';
require_once __DIR__ . '/AiCatalog.php';
require_once __DIR__ . '/AiProvider.php';
require_once __DIR__ . '/MockAiProvider.php';
require_once __DIR__ . '/AiRepository.php';

/**
 * Den enda vägen till en AI-leverantör. Spärrarna prövas i fast ordning och första felet är orsaken:
 * flagga, konto, paus (nödstopp), företag, app, rättighet, tak. Inget här skickar något utåt: ingen mejl- eller
 * sms-kod anropas, och förbrukning och loggrader bär bara neutrala texter och id, aldrig kunddata.
 */
final class AiBlocked
{
    /** @param string $reason flagga|tenant|konto|paus|foretag|app|ratt|tak|provider|fel */
    public function __construct(public readonly string $reason)
    {
    }
}

/** Alltid mocken i steg 1. */
function flow_ai_provider(): AiProvider
{
    return new MockAiProvider();
}

/** Aktuell period (YYYY-MM). Ny månad är en ny rad i ai_usage, ingen nollställning och inget jobb. */
function flow_ai_period(): string
{
    return flow_clock_now()->format('Y-m');
}

/** Tenanten stämmer med inloggningen och flaggan är på. Prövas före all DB-kontakt. */
function flow_ai_tenant_ok(int $tenant): bool
{
    return $tenant === flow_tenant_param() && flow_ai_enabled($tenant);
}

function flow_ai_repo(): AiRepository
{
    return new AiRepository(flow_store()->pdo());
}

/** Taket för en app: inget_tak (tak 0), ok, nara (≥ 80 %) eller tak (förbrukat ≥ tak, appen pausad). Härlett, sparas aldrig. */
function flow_ai_cap_state(int $used, int $cap): string
{
    if ($cap <= 0) {
        return 'inget_tak';
    }
    if ($used >= $cap) {
        return 'tak';
    }

    return $used * 100 >= $cap * 80 ? 'nara' : 'ok';
}

/** @return array{0: ?string, 1: int, 2: int} [orsak eller null, förbrukat, tak] för appen i aktuell period */
function flow_ai_gate(int $tenant, string $app, string $permKey): array
{
    if (!flow_ai_tenant_ok($tenant)) {
        return [flow_ai_enabled($tenant) ? 'tenant' : 'flagga', 0, 0];
    }
    if (!AiCatalog::isApp($app)) {
        return ['app', 0, 0];
    }
    $repo = flow_ai_repo();
    $s = $repo->settings();
    $a = $repo->appSettings()[$app];
    $used = $repo->used($app, flow_ai_period());
    $reason = match (true) {
        !$s['account_active'] => 'konto',
        $s['paused'] => 'paus',
        !$s['enabled'] => 'foretag',
        !$a['enabled'] => 'app',
        !AiCatalog::granted($permKey, $repo->permissions()) => 'ratt',
        $used >= $a['cap_ore'] => 'tak', // tak 0 (inget satt) ger också 'tak': inga anrop
        default => null,
    };

    return [$reason, $used, $a['cap_ore']];
}

/** Orsaken till att anropet inte får köras, eller null när det får. */
function flow_ai_block_reason(int $tenant, string $app, string $permKey): ?string
{
    return flow_ai_gate($tenant, $app, $permKey)[0];
}

function flow_ai_may_run(int $tenant, string $app, string $permKey): bool
{
    return flow_ai_block_reason($tenant, $app, $permKey) === null;
}

/**
 * Kör ett anrop genom spärrarna. Efter ett lyckat anrop bokas kostnaden villkorligt (AiRepository::bookUsage, en atomär
 * UPDATE som aldrig låter bokad förbrukning passera taket): ryms den inte kastas resultatet och ingenting bokas
 * (AiBlocked «tak»). Sedan en loggrad och, när taket nåtts, en `tak`-rad.
 * shortcut: bokningen är atomär men leverantören körs FÖRE den. Två samtidiga anrop kan därför båda köra leverantören och
 * bara det som ryms bokas. Det är ofarligt med mocken. Innan en riktig, betald leverantör kopplas in måste kostnaden i stället
 * reserveras före anropet (uppskattad kostnad, t.ex. AiProvider::estimateOre()) och justeras efteråt.
 */
function flow_ai_run(int $tenant, string $app, string $permKey, AiRequest $req): AiResult|AiBlocked
{
    [$reason, , $cap] = flow_ai_gate($tenant, $app, $permKey);
    if ($reason !== null) {
        return new AiBlocked($reason);
    }
    try {
        $res = flow_ai_provider()->complete($req);
    } catch (Throwable $e) {
        error_log('ai: provider ' . substr($e->getMessage(), 0, 120));

        return new AiBlocked('provider');
    }
    $cost = max(0, $res->costOre);
    $repo = flow_ai_repo();
    $booked = $repo->bookUsage($app, flow_ai_period(), $cost);
    if ($booked !== 'ok') {
        if ($booked === 'tak') {
            $repo->logTakOnce($app, flow_ai_period(), 'Månadens tak nått för ' . (AiCatalog::APPS[$app] ?? $app) . '. Anrop nekas till nästa månad eller höjt tak.');
        }

        return new AiBlocked($booked === 'tak' ? 'tak' : 'fel');
    }
    $summary = (AiCatalog::PERMS[$permKey][1] ?? $permKey) . ' (' . $permKey . '), ' . ($res->tokensIn + $res->tokensOut) . ' tecken';
    $repo->log($app, AiCatalog::logKindFor($permKey), $summary, $req->refKind, $req->refId, 'AI');
    // shortcut: vid ett race kan tak-raden skrivas två gånger (kosmetiskt, ingen påverkan på bokningen).
    if ($repo->used($app, flow_ai_period()) >= $cap) {
        $repo->log($app, 'tak', 'Månadens tak nått för ' . (AiCatalog::APPS[$app] ?? $app) . '. Appen är pausad till nästa månad eller höjt tak.', '', '', 'AI');
    }

    return $res;
}

/**
 * Enda ingången till kön «Väntar på godkännande»: ber leverantören skriva ett utkast och lägger det i kön med status «vantar».
 * Går via flow_ai_run (nyckel out.draft_<typ>), så alla spärrar gäller: flagga, konto, paus, företag, app, rättighet, tak.
 * Prompten innehåller bara typ och referens (aldrig kunddata). Titeln och undertiteln anges av anroparen (paneler, steg 2b);
 * utan dem används typens namn och referensen. Texten lagras i ai_drafts och loggas aldrig. Inget skickas utåt.
 *
 * @return int|AiBlocked utkastets id, eller orsaken till att inget lades i kön
 */
function flow_ai_draft_propose(int $tenant, string $app, string $kind, string $refKind, string $refId, string $why = '', string $title = '', string $subtitle = ''): int|AiBlocked
{
    if (!AiCatalog::isDraftKind($kind)) {
        return new AiBlocked('fel');
    }
    [$label, $permKey] = AiCatalog::DRAFT_KINDS[$kind];
    try {
        $req = new AiRequest('draft_' . $kind, 'draft ' . $kind . ' ' . $refKind . ' ' . $refId, null, $refKind, $refId);
    } catch (InvalidArgumentException) {
        return new AiBlocked('fel');
    }
    // En transaktion: bokning, loggrader och utkast hör ihop. Misslyckas utkastet rullas bokningen tillbaka (ingen betald utan utkast).
    // Är anropet blockerat committas det (ingenting bokat, men en tak-rad får ligga kvar).
    $out = null;
    $repo = flow_ai_repo();
    $done = $repo->transaction(static function () use ($repo, $tenant, $app, $kind, $permKey, $req, $label, $title, $subtitle, $why, $refKind, $refId, &$out): bool {
        $res = flow_ai_run($tenant, $app, $permKey, $req);
        if ($res instanceof AiBlocked) {
            $out = $res;

            return true;
        }
        $id = $repo->draftAdd($app, $kind, $title !== '' ? $title : $label . 'utkast', $subtitle !== '' ? $subtitle : trim($refKind . ' ' . $refId), $res->text, $why, $refKind, $refId);
        $out = $id > 0 ? $id : new AiBlocked('fel');

        return $id > 0;
    });
    if ($out === null) {
        // Transaktionen startade inte eller avbröts: anropa aldrig leverantören igen. Bara läsning av spärrorsak (flagga av m.m.).
        return new AiBlocked(flow_ai_block_reason($tenant, $app, $permKey) ?? 'fel');
    }

    return $done || $out instanceof AiBlocked ? $out : new AiBlocked('fel'); // rullades tillbaka: inget id att lämna ut
}

/** Nödstopp: allt stannar för tenanten vid nästa anrop. Det som redan gjorts ligger kvar i loggen. */
function flow_ai_pause(int $tenant, string $actor): bool
{
    if (!flow_ai_tenant_ok($tenant)) {
        return false;
    }
    $repo = flow_ai_repo();

    return $repo->setPaused(true, $actor) && $repo->log('', 'paus', 'Nödstopp: all AI pausad.', '', '', $actor);
}

/** Återupptar efter nödstopp. Anroparen (routen) ska kräva admin och CSRF. */
function flow_ai_resume(int $tenant, string $actor): bool
{
    if (!flow_ai_tenant_ok($tenant)) {
        return false;
    }
    $repo = flow_ai_repo();

    return $repo->setPaused(false, $actor) && $repo->log('', 'aterupptag', 'AI återupptagen efter nödstopp.', '', '', $actor);
}

/**
 * Läget för tenanten och varje app i aktuell period. Tomt (flagga av) utan någon DB-kontakt.
 *
 * @return array{flag: bool, account_active: bool, paused: bool, enabled: bool, period: string, apps: array<string, array{enabled: bool, cap_ore: int, used_ore: int, pct: int, state: string}>}
 */
function flow_ai_status(int $tenant): array
{
    $period = flow_ai_period();
    $out = ['flag' => false, 'account_active' => false, 'paused' => false, 'enabled' => false, 'period' => $period, 'apps' => []];
    if (!flow_ai_tenant_ok($tenant)) {
        return $out;
    }
    $repo = flow_ai_repo();
    $s = $repo->settings();
    $usage = $repo->usageAll($period);
    foreach ($repo->appSettings() as $app => $a) {
        $used = $usage[$app]['cost_ore'] ?? 0;
        $out['apps'][$app] = [
            'enabled' => $a['enabled'],
            'cap_ore' => $a['cap_ore'],
            'used_ore' => $used,
            'pct' => $a['cap_ore'] > 0 ? intdiv($used * 100, $a['cap_ore']) : 0,
            'state' => $a['enabled'] ? flow_ai_cap_state($used, $a['cap_ore']) : 'av',
        ];
    }

    return ['flag' => true, 'account_active' => $s['account_active'], 'paused' => $s['paused'], 'enabled' => $s['enabled']] + $out;
}

/** Bannern för en app ur dess status. Tom sträng under 80 %. Allt via e(). @param array{state: string, pct: int} $st */
function flow_ai_cap_banner_render(string $app, array $st): string
{
    $name = AiCatalog::APPS[$app] ?? '';
    if ($name === '' || !in_array($st['state'], ['nara', 'tak'], true)) {
        return '';
    }
    $text = $st['state'] === 'tak'
        ? 'AI i ' . $name . ' är pausad: månadens tak är nått. Andra appar påverkas inte.'
        : 'AI i ' . $name . ' har använt ' . $st['pct'] . ' % av månadens tak.';

    return '<div class="u-card ai-banner ai-banner--' . e($st['state']) . '" role="alert">' . e($text) . '</div>';
}

/**
 * Cache per request: tenant => status, och om ai.css redan har länkats. Nollställs med $reset (bara tester).
 *
 * @return array{status: array<int, array<string, mixed>>, css: bool}
 */
function &flow_ai_cap_banner_cache(bool $reset = false): array
{
    static $c = ['status' => [], 'css' => false];
    if ($reset) {
        $c = ['status' => [], 'css' => false];
    }

    return $c;
}

/**
 * Den rena inre delen av bannern, testbar utan inloggning. Tom sträng för okänd app, flagga av (före all SQL), icke-admin,
 * app av, under 80 % eller vid fel. Status läses en gång per request och tenant. ai.css länkas en gång per request,
 * i samma sträng som den första bannern, så en panel utanför AI-sidan inte visar en ostylad ruta.
 */
function flow_ai_cap_banner_for(int $tenant, string $app, bool $admin): string
{
    if (!$admin || !AiCatalog::isApp($app) || !flow_ai_tenant_ok($tenant)) {
        return '';
    }
    try {
        $c = &flow_ai_cap_banner_cache();
        $c['status'][$tenant] ??= flow_ai_status($tenant);
        $st = $c['status'][$tenant]['apps'][$app] ?? null;
        $html = $st !== null && $st['enabled'] ? flow_ai_cap_banner_render($app, $st) : '';
        if ($html !== '' && !$c['css']) {
            $c['css'] = true;
            $html = '<link rel="stylesheet" href="' . e(flow_asset_url('assets/css/ai.css')) . '">' . $html;
        }

        return $html;
    } catch (Throwable $e) {
        error_log('ai: banner ' . substr($e->getMessage(), 0, 120));

        return '';
    }
}

/**
 * Varningen i apparnas paneler vid ≥ 80 %: bara när flaggan är på och användaren är admin. Ger aldrig ett fel åt panelen,
 * vid problem blir svaret ''. Inget mejl, ingen sms.
 */
function flow_ai_cap_banner_html(string $app): string
{
    if (!flow_ai_enabled() || !function_exists('flow_is_admin')) {
        return '';
    }
    try {
        return flow_ai_cap_banner_for(flow_tenant_param(), $app, flow_is_admin());
    } catch (Throwable) {
        return '';
    }
}
