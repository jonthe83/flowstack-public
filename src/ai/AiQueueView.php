<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AiGateway.php';

/**
 * HTML för fliken «Väntar på godkännande». Rena funktioner: ingen SQL, ingen session. Routen (AiRoute.php) hämtar data med
 * flow_ai_queue_load() (AiQueue.php) och anropar dem. Mockup: /flowstack-mockups/ai_medarbetare_v1/ai_godkannande.html.
 * Avvikelser från mockupen (medvetna i steg 2a): knappen heter «Godkänn» (inte «Godkänn och skicka»), ingen «Ändra», ingen Ångra.
 * Under kön står raden «Godkännande skickar inget i den här versionen.»
 *
 * REGLER FÖR DEN SOM FYLLER UT LAYOUTEN
 *  - All output som kommer från data ska gå genom e(). Brödtexten radbryts med nl2br(e(...)), aldrig rå.
 *  - Formulären är routens kontrakt, byt inte namn: POST till flow_ai_view_action_url() med flow_csrf_field() och fälten
 *      action = ai.draft_approve | ai.draft_reject, id = utkastets heltal, t = godkannande, k = filtret (ofarligt om det saknas).
 *    Tenant skickas aldrig i formuläret. Klasser: ai-draft*, ai-chip, ai-kind, ai-why (se assets/css/ai.css), btn-prim/btn-quiet.
 *
 * VYFUNKTIONER OCH PARAMETRAR
 *  flow_ai_view_queue(array $rows, array $counts, string $kind, bool $paused): string
 *      Hela fliken. $rows och $counts kommer från flow_ai_queue_load(): rows = list av ai_drafts-rader (id, created_at, app,
 *      kind, title, subtitle, body, why, ref_kind, ref_id), counts = ['all', 'mail', 'sms', 'quote'] (antal väntande, samma filter
 *      som raderna). $kind = aktivt filter ('' = alla, annars mail|sms|quote). $paused = nödstopp: Godkänn är då avstängd, Avvisa
 *      fungerar. Tom kö ger en tom-text.
 *  flow_ai_queue_chips(array $counts, string $kind): string    filterchipsen Alla N | Mejl | SMS | Offerter (länkar med k=)
 *  flow_ai_queue_card(array $draft, string $kind, bool $paused, ?DateTimeImmutable $now = null): string   ett utkast med Avvisa och Godkänn
 *  flow_ai_queue_ago(string $createdAt, ?DateTimeImmutable $now = null): string   «för 12 min sedan»
 *  flow_ai_queue_badge(int $n): string    antalsbadge för flikraden (tom sträng vid 0)
 */

/** Tid som «för 12 min sedan». Ogiltig tid ger tom sträng. */
function flow_ai_queue_ago(string $createdAt, ?DateTimeImmutable $now = null): string
{
    try {
        $then = new DateTimeImmutable($createdAt);
    } catch (Throwable) {
        return '';
    }
    $s = max(0, ($now ?? flow_clock_now())->getTimestamp() - $then->getTimestamp());

    return match (true) {
        $s < 60 => 'för mindre än en minut sedan',
        $s < 3600 => 'för ' . intdiv($s, 60) . ' min sedan',
        $s < 86400 => 'för ' . intdiv($s, 3600) . ' tim sedan',
        default => 'för ' . intdiv($s, 86400) . ' dagar sedan',
    };
}

function flow_ai_queue_badge(int $n): string
{
    return $n > 0 ? '<span class="ai-badge">' . e((string) $n) . '</span>' : '';
}

/** @param array<string, int> $counts */
function flow_ai_queue_chips(array $counts, string $kind): string
{
    $chips = ['' => 'Alla ' . (int) ($counts['all'] ?? 0)];
    foreach (AiCatalog::DRAFT_KINDS as $k => [$label]) {
        $chips[$k] = ($k === 'quote' ? 'Offerter' : $label) . ' ' . (int) ($counts[$k] ?? 0);
    }
    $h = '<div class="ai-filter"><span>Visa:</span>';
    foreach ($chips as $k => $label) {
        $h .= '<a class="ai-chip' . ($k === $kind ? ' is-on' : '') . '" href="' . e(flow_url('index.php?p=ai-medarbetare&t=godkannande' . ($k !== '' ? '&k=' . rawurlencode($k) : ''))) . '"'
            . ($k === $kind ? ' aria-current="true"' : '') . '>' . e($label) . '</a>';
    }

    return $h . '<span class="ai-filter-r">' . e('Godkännare: admin och den som ansvarar för ärendet') . '</span></div>';
}

/** @param array<string, mixed> $draft */
function flow_ai_queue_card(array $draft, string $kind, bool $paused, ?DateTimeImmutable $now = null): string
{
    $k = (string) ($draft['kind'] ?? '');
    $app = (string) ($draft['app'] ?? '');
    $why = trim((string) ($draft['why'] ?? ''));
    $form = static fn (string $action, string $label, string $cls, bool $disabled): string => '<form method="post" action="' . e(flow_ai_view_action_url()) . '" class="ai-draft-form">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . e((string) (int) ($draft['id'] ?? 0)) . '">'
        . '<input type="hidden" name="t" value="godkannande"><input type="hidden" name="k" value="' . e($kind) . '">'
        . '<button class="' . e($cls) . '" type="submit"' . ($disabled ? ' disabled' : '') . '>' . e($label) . '</button></form>';

    return '<article class="ai-draft" id="ai-draft-' . e((string) (int) ($draft['id'] ?? 0)) . '"><header>'
        . '<span class="ai-kind ai-kind-' . e($k) . '">' . e(AiCatalog::DRAFT_KINDS[$k][0] ?? $k) . '</span>'
        . '<div><strong>' . e((string) ($draft['title'] ?? '')) . '</strong><small>' . e((string) ($draft['subtitle'] ?? '')) . '</small></div>'
        . '<span class="ai-draft-meta">' . e((AiCatalog::APPS[$app] ?? '') . ' · ' . flow_ai_queue_ago((string) ($draft['created_at'] ?? ''), $now)) . '</span></header>'
        . '<div class="ai-draft-body">' . nl2br(e((string) ($draft['body'] ?? ''))) . '</div>'
        . '<footer><span class="ai-why">' . ($why !== '' ? e('Varför: ' . $why) : '') . '</span>'
        . '<span class="ai-draft-btns">' . $form('ai.draft_reject', 'Avvisa', 'btn-quiet', false)
        . $form('ai.draft_approve', 'Godkänn', 'btn-prim', $paused) . '</span></footer></article>';
}

/**
 * @param list<array<string, mixed>> $rows
 * @param array<string, int> $counts
 */
function flow_ai_view_queue(array $rows, array $counts, string $kind, bool $paused): string
{
    $h = '<section class="u-card ai-card"><h2>Väntar på godkännande</h2>'
        . '<p class="u-lead">Utkast som AI-medarbetaren har skrivit. Inget går ut förrän en människa har godkänt det.</p>'
        . flow_ai_queue_chips($counts, $kind);
    if ($paused) {
        $h .= '<p class="flash ai-notice ai-notice--fel" role="status">' . e('AI är pausad (nödstopp). Utkast kan avvisas men inte godkännas.') . '</p>';
    }
    if ($rows === []) {
        $h .= '<p class="u-lead">' . e($kind === '' ? 'Inga utkast väntar på godkännande.' : 'Inga utkast av den här typen väntar.') . '</p>';
    } else {
        $now = flow_clock_now();
        $h .= '<div class="ai-drafts">';
        foreach ($rows as $d) {
            $h .= flow_ai_queue_card($d, $kind, $paused, $now);
        }
        $h .= '</div>';
    }

    return $h . '<p class="ai-foot-note">' . e('Godkännande skickar inget i den här versionen.') . '</p></section>';
}
