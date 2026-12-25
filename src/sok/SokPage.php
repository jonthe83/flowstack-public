<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/SokDomain.php';

/** Sökfältet i menyn (GET, ingen CSRF behövs: bara läsning). Tom sträng när kunden har vyn av. */
function sok_form_html(): string
{
    if (!function_exists('flow_sok_on') || !flow_sok_on()) {
        return '';
    }

    return '<form class="sok" role="search" method="get" action="' . e(flow_url('index.php')) . '"><input type="hidden" name="p" value="sok">'
        . '<input type="search" name="q" maxlength="' . SOK_MAX . '" placeholder="' . e(flow_copy('Sök', 'Sök kontakter och mejl')) . '" aria-label="Sök i kontakter, mejl, bokningar" value="' . e(($_GET['p'] ?? '') === 'sok' ? sok_normalize((string) ($_GET['q'] ?? '')) : '') . '"></form>';
}

/**
 * Chippen för en kontakt: «Inkorg 2», «Kalender 1». Bara moduler med antal över noll. Länkar till kontaktkortet.
 *
 * @param array<string,mixed> $r
 */
function sok_chips_html(array $r): string
{
    $moduler = is_array($r['moduler'] ?? null) ? $r['moduler'] : [];
    $href = e(sok_contact_href((string) $r['id']));
    $chips = '';
    foreach (flow_kontakt_module_labels() as $key => $label) {
        $n = (int) ($moduler[$key] ?? 0);
        if ($n > 0) {
            $chips .= '<a class="sok-chip" href="' . $href . '">' . e($label) . ' ' . $n . '</a> ';
        }
    }

    return $chips !== '' ? $chips : '<span class="ink-muted">finns bara som kontakt</span>';
}

/** @param array{contacts:list<array<string,mixed>>,threads:list<array<string,mixed>>,bookings:list<array<string,mixed>>} $res */
function sok_page_html(string $q, array $res): string
{
    // Mobil: det globala fältet är dolt under 920 px, så sökrutan ligger överst på sidan. Dator: dold (.sok-mobil).
    $form = sok_form_html();
    $h = '<section class="sok-page"><h1>Sök</h1>' . ($form !== '' ? '<div class="sok-mobil">' . $form . '</div>' : '');
    if (sok_normalize($q) === '') {
        return $h . '<p class="ink-muted">Skriv minst ' . SOK_MIN . ' tecken i sökfältet.</p></section>';
    }
    $h .= '<p class="ink-muted">Träffar för «' . e(sok_normalize($q)) . '» (högst ' . SOK_LIMIT . ' per typ).</p>';
    $groups = [
        'contacts' => ['Kontakter', static fn (array $r): array => [sok_contact_href((string) $r['id']), ($r['name'] !== '' ? $r['name'] : 'Utan namn'), trim($r['email'] . ' ' . $r['phone'])]],
        'threads' => ['Mejl', static fn (array $r): array => [sok_inkorg_href((string) $r['id']), ($r['subject'] !== '' ? $r['subject'] : 'Utan ämne'), $r['email']]],
        'bookings' => ['Bokningar', static fn (array $r): array => [flow_bookings_url(), ($r['customer'] !== '' ? $r['customer'] : 'Bokning') . ($r['job_type'] !== '' ? ' · ' . $r['job_type'] : ''), trim(substr($r['starts_at'], 0, 16) . ' ' . $r['address'])]],
    ];
    foreach ($groups as $key => [$title, $fmt]) {
        $h .= '<h2>' . e($title) . ' (' . count($res[$key]) . ')</h2>';
        if ($res[$key] === []) {
            $h .= '<p class="ink-muted">Inga träffar.</p>';
            continue;
        }
        $h .= '<ul class="sok-list">';
        foreach ($res[$key] as $r) {
            [$href, $label, $meta] = $fmt($r);
            $h .= '<li><a href="' . e($href) . '">' . e($label) . '</a>' . ($meta !== '' ? ' <span class="ink-muted">' . e($meta) . '</span>' : '');
            if ($key === 'contacts') {
                $h .= ' ' . sok_chips_html($r);
            }
            $h .= '</li>';
        }
        $h .= '</ul>';
    }

    return $h . '</section>';
}

/** JSON-svar (intent=search). Ingen cache. Avslutar körningen. */
function sok_json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Sidan p=sok. Kund med vyn av (Flow) skickas till Påminnelser. Bara läsning.
 * intent=search ger steg 3 som JSON (kontakter först, utom=<modul> utesluter modulens övriga träffar). Utan intent: HTML.
 */
function sok_route(string $page): void
{
    if ($page !== 'sok') {
        return;
    }
    $json = (string) ($_GET['intent'] ?? '') === 'search';
    if (!flow_sok_on()) {
        if ($json) {
            sok_json_out(['fel' => 'sok-av'], 404);
        }
        flow_redirect(flow_reminders_url());
    }
    $q = (string) ($_GET['q'] ?? '');
    $office = sok_office();
    if ($json) {
        sok_json_out(sok_search_json($q, sok_utom((string) ($_GET['utom'] ?? '')), $office));
    }
    header('Cache-Control: no-store');
    $res = sok_collect($q, $office);
    $res['contacts'] = sok_attach_counts(flow_store()->pdo(), $res['contacts']);
    flow_layout('Sök · Flowstack', 'sok', sok_page_html($q, $res));
    exit;
}
