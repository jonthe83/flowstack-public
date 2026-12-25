<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AiGateway.php';
require_once __DIR__ . '/AiAnsvarig.php';

/**
 * Kön «Väntar på godkännande»: vilka utkast en person ser och beslutet godkänn eller avvisa.
 * Ett beslut ändrar bara status (atomärt från «vantar») och skriver en loggrad. Ingenting skickas utåt: ingen kod här anropar
 * mejl, sms eller utskicksspärren. Loggraden innehåller bara neutral text och id, aldrig utkastets titel eller brödtext.
 */

const FLOW_AI_QUEUE_PAGE = 50;

/** Hämtar och filtrerar köns utkast för den här personen. shortcut: högst 200 väntande hämtas, 50 visas, ingen paginering. */
const FLOW_AI_QUEUE_FETCH = 200;

/** Filterchipsen (k=): '' = alla, annars en typ ur AiCatalog::DRAFT_KINDS. */
function flow_ai_queue_kind(mixed $raw): string
{
    return is_string($raw) && AiCatalog::isDraftKind($raw) ? $raw : '';
}

/**
 * Köns innehåll för en person. Admin ser alla utkast. Den som bara är ansvarig ser enbart sina (uppslag per rad, färskt).
 * Antalen (badge och chips) följer samma filter som raderna.
 *
 * @param array<string, mixed>|null $person flow_personal_login_person(), null = ingen säker identitet
 * @return array{rows: list<array<string, mixed>>, counts: array{all: int, mail: int, sms: int, quote: int}}
 */
function flow_ai_queue_load(bool $admin, ?array $person, string $kind = ''): array
{
    $repo = flow_ai_repo();
    $counts = ['all' => 0, 'mail' => 0, 'sms' => 0, 'quote' => 0];
    if (!$admin && $person === null) {
        return ['rows' => [], 'counts' => $counts];
    }
    $visible = [];
    foreach ($repo->draftList('', FLOW_AI_QUEUE_FETCH) as $d) {
        if ($admin || flow_ai_may_decide($d, false, $person)) {
            $visible[] = $d;
        }
    }
    if ($admin) {
        foreach ($repo->draftCount() as $k => $n) {
            $counts[$k] = $n;
            $counts['all'] += $n;
        }
    } else {
        foreach ($visible as $d) {
            if (isset($counts[(string) $d['kind']])) {
                $counts[(string) $d['kind']]++;
                $counts['all']++;
            }
        }
    }
    $rows = $kind === '' ? $visible : array_values(array_filter($visible, static fn (array $d): bool => $d['kind'] === $kind));

    return ['rows' => array_slice($rows, 0, FLOW_AI_QUEUE_PAGE), 'counts' => $counts];
}

/** Antal väntande för badgen på fliken. @param array<string, mixed>|null $person */
function flow_ai_queue_pending(bool $admin, ?array $person): int
{
    if ($admin) {
        return array_sum(flow_ai_repo()->draftCount()); // bara en räkning, inga hela utkast
    }

    return flow_ai_queue_load($admin, $person)['counts']['all'];
}

/**
 * ai.draft_approve (decision «approve») och ai.draft_reject («reject»). Tenanten är den inloggade (repot), aldrig indata.
 * Kvittenskoder: draft_approved, draft_rejected, gone (redan avgjort eller finns inte, även annan tenants id), noperm
 * (inte admin och inte ansvarig; prövas före status, och ett saknat id ger noperm åt icke-admin), draft_paused (nödstopp: godkänn blockeras, avvisa tillåts), fail.
 *
 * @param array<string, mixed>|null $person
 */
function flow_ai_act_decide(int $id, string $decision, bool $admin, ?array $person, string $actor): string
{
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return 'fail';
    }
    $repo = flow_ai_repo();
    $draft = $repo->draftFind($id);
    if ($draft === null) {
        return $admin ? 'gone' : 'noperm'; // icke-admin får inte se om ett id finns
    }
    if (!flow_ai_may_decide($draft, $admin, $person)) { // behörighet före status: samma svar oavsett om utkastet väntar eller är avgjort
        return 'noperm';
    }
    if ($draft['status'] !== 'vantar') {
        return 'gone';
    }
    $approve = $decision === 'approve';
    if ($approve && $repo->settings()['paused']) {
        return 'draft_paused'; // godkännande utlöser inget idag, men får inte bli ett kryphål när utskick kommer
    }
    $gone = false;
    $ok = $repo->transaction(static function () use ($repo, $draft, $id, $approve, $actor, &$gone): bool {
        if (!$repo->draftDecide($id, $approve ? 'godkand' : 'avvisad', $actor)) {
            $gone = true; // någon annan hann före (eller en annan tenants id)

            return false;
        }
        $label = AiCatalog::DRAFT_KINDS[(string) $draft['kind']][2] ?? 'Utkast';

        return $repo->log((string) $draft['app'], $approve ? 'godkand' : 'avvisad', $label . ' #' . $id . ($approve ? ' godkänt.' : ' avvisat.'), (string) $draft['ref_kind'], (string) $draft['ref_id'], $actor);
    });
    if ($ok) {
        return $approve ? 'draft_approved' : 'draft_rejected';
    }

    return $gone ? 'gone' : 'fail';
}
