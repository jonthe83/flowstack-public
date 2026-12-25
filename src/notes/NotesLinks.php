<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Interna anteckningar för kunder: kopplingar till kontakt, bokning, ärende och affär, nämna en kollega och «Gör till uppgift».
 * En koppling per slag. Målet slås alltid upp hos kunden med modulens egen behörighet, id från sidan litas aldrig på.
 * Notisen är en rad i kollegans Att göra (src/dashboard.php). Inget mejl och inget sms.
 */
const FLOW_NOTES_LINK_KINDS = ['contact' => 'Kontakt', 'booking' => 'Bokning', 'thread' => 'Ärende', 'deal' => 'Affär'];

/** Slagen som den inloggade kan koppla till. Begränsad roll når inte modulerna och får inget. @return array<string,string> */
function flow_notes_link_kinds(): array
{
    if (flow_restricted_is_limited()) {
        return [];
    }
    require_once dirname(__DIR__) . '/deals/domain.php';
    $on = ['contact' => true, 'booking' => flow_app_module_on('bookings'), 'thread' => flow_app_module_on('inkorg'), 'deal' => flow_deals_enabled()];

    return array_intersect_key(FLOW_NOTES_LINK_KINDS, array_filter($on));
}

/** Laddar det som notes-sidans smala fillista saknar. */
function flow_notes_link_boot(string $kind): void
{
    if (!isset(flow_notes_link_kinds()[$kind])) {
        throw new InvalidArgumentException('Det går inte att koppla till det.');
    }
    flow_bootstrap_load_files(flow_bootstrap_reminders_files());
    require_once dirname(__DIR__) . '/calendar/smart.php';
    if ($kind === 'thread') {
        require_once dirname(__DIR__) . '/inkorg.php';
    }
}

/** Målet hos kunden, eller null om det saknas eller inte får ses. @return array{id:string,name:string,sub:string}|null */
function flow_notes_link_target(string $kind, string $id): ?array
{
    $store = flow_store();
    if (!$store instanceof FlowPdoStore || $id === '') {
        return null;
    }
    if ($kind === 'contact') {
        $row = flow_deal_contact_row($store->pdo(), $id);
        if ($row === null) {
            return null;
        }
        $view = flow_contacts_sole_view_from_contact($row);

        return ['id' => $id, 'name' => trim((string) ($view['name'] ?? '')) ?: 'Kontakt', 'sub' => trim((string) ($view['city'] ?? ''))];
    }
    if ($kind === 'booking') {
        $row = flow_calendar_prep_row($store, (int) $id);

        return $row === null ? null : ['id' => (string) (int) $id, 'name' => trim((string) ($row['customer_name'] ?? '')) ?: 'Bokning', 'sub' => flow_notes_event_label(['event_at' => (string) $row['starts_at']])];
    }
    if ($kind === 'thread') {
        $row = flow_inkorg_thread_one($id);

        return !is_array($row) || (string) ($row['id'] ?? '') !== $id || !flow_inkorg_thread_row_allowed($row) ? null
            : ['id' => $id, 'name' => mb_substr(flow_inkorg_display_subject($row), 0, 200) ?: 'Utan ämne', 'sub' => ''];
    }
    try {
        $row = flow_deal_load($store->pdo(), (int) $id);
    } catch (InvalidArgumentException) {
        return null;
    }

    return ['id' => (string) (int) $id, 'name' => (string) $row['name'], 'sub' => flow_deal_step_label((string) $row['step'], (string) $row['status'])];
}

/** Träffar för dialogen Koppla, samma sökning som Sök i menyn. Varje träff prövas som vid koppling. @return list<array{id:string,name:string,sub:string}> */
function flow_notes_link_search(string $kind, string $q): array
{
    flow_notes_link_boot($kind);
    require_once dirname(__DIR__) . '/sok/SokDomain.php';
    $q = sok_normalize($q);
    $store = flow_store();
    if ($q === '' || !$store instanceof FlowPdoStore) {
        return [];
    }
    $sok = SokRepository::on($store->pdo());
    $rows = match ($kind) {
        'contact' => $sok->contactHits($q, SOK_LIMIT, sok_office()),
        'booking' => $sok->bookingHits($q, SOK_LIMIT),
        'thread' => $sok->threadHits($q, SOK_LIMIT),
        'deal' => flow_deal_repo($store->pdo())->listFor('all', null, $q, [], SOK_LIMIT),
    };

    return array_values(array_filter(array_map(static fn (array $r): ?array => flow_notes_link_target($kind, (string) $r['id']), $rows)));
}

/** Fälten som kopplingen sparar på anteckningen. Tomt $target tar bort den. @return array<string,mixed> */
function flow_notes_link_fields(string $kind, string $target): array
{
    flow_notes_link_boot($kind);
    $hit = $target === '' ? null : (flow_notes_link_target($kind, $target) ?? throw new InvalidArgumentException(FLOW_NOTES_LINK_KINDS[$kind] . ' hittades inte.'));

    return match ($kind) {
        'contact' => ['contact_id' => $hit['id'] ?? '', 'contact_name' => $hit['name'] ?? ''],
        'booking' => ['booking' => $hit === null ? [] : ['id' => (int) $hit['id'], 'series' => 0, 'occ' => '']],
        default => [$kind => $hit === null ? [] : ['id' => $hit['id'], 'name' => $hit['name']]],
    };
}

function flow_notes_link(int $id, string $kind, string $target): array
{
    $set = flow_notes_link_fields($kind, $target);

    return flow_notes_team_change($id, static function (array $cur) use ($set): array {
        flow_notes_team_touch($cur); // stoppar en anteckning i papperskorgen

        return $set + $cur;
    });
}

/** Kollegorna som går att nämna: kundens personlista utan mig och utan begränsad roll, som inte når anteckningarna. Okänd inloggning ger tom lista. @return list<array{id:string,name:string}> */
function flow_notes_colleagues(): array
{
    $me = flow_notes_team_me()['id'];
    $limited = flow_restricted_person_ids();
    $out = [];
    foreach ($me === '' ? [] : flow_people() as $p) {
        $id = trim((string) ($p['id'] ?? ''));
        $name = trim((string) ($p['name'] ?? ''));
        if ($id !== '' && $name !== '' && $id !== $me && !in_array($id, $limited, true)) {
            $out[$id] = ['id' => $id, 'name' => $name];
        }
    }

    return array_values($out);
}

/** Nämner en kollega: anteckningen syns under «Nämner mig» och en rad läggs i kollegans Att göra. Samma person får en notis per anteckning. notified säger om raden skrevs nu. */
function flow_notes_mention(int $id, string $person): array
{
    $name = array_column(flow_notes_colleagues(), 'name', 'id')[$person] ?? throw new InvalidArgumentException('Kollegan finns inte.');
    $new = false;
    $row = flow_notes_team_change($id, static function (array $cur) use ($person, $name, &$new): array {
        flow_notes_team_touch($cur);
        if (!empty($cur['private'])) {
            throw new InvalidArgumentException('En privat anteckning kan inte nämna någon annan.');
        }
        if (mb_stripos($cur['body'], '@' . $name) === false) {
            throw new InvalidArgumentException('@' . $name . ' står inte i anteckningen.');
        }
        $have = $cur['mentions'] ?? [];
        $new = !in_array($person, $have, true);

        return ['mentions' => $new ? [...$have, $person] : $have] + $cur;
    });
    $sent = false;
    if ($new) {
        flow_bootstrap_load_files(flow_bootstrap_reminders_files());
        require_once dirname(__DIR__) . '/dashboard.php';
        if (flow_dashboard_att_gora_on()) {
            try {
                $sent = flow_dashboard_att_gora_notify($person, (flow_notes_team_me()['name'] ?: 'En kollega') . ' nämnde dig i ' . ($row['title'] !== '' ? '«' . mb_substr($row['title'], 0, 120) . '»' : 'en anteckning'), $id);
            } finally {
                if (!$sent) { // nämningen tas bort, så att ett nytt försök kan ge notisen
                    $row = flow_notes_team_change($id, static fn (array $cur): array => ['mentions' => array_values(array_diff($cur['mentions'] ?? [], [$person]))] + $cur);
                }
            }
        }
    }

    return $row + ['notified' => $sent];
}

/** «Gör till uppgift»: raden blir en egen uppgift idag, med länk tillbaka. Anteckningen ändras inte. */
function flow_notes_task(int $id, string $text): array
{
    $row = flow_notes_get($id);
    if ($row === null || $row['deleted_at'] !== '') {
        throw new InvalidArgumentException('Anteckningen saknas.');
    }
    flow_bootstrap_load_files(flow_bootstrap_reminders_files());
    require_once dirname(__DIR__) . '/dashboard.php';
    if (!flow_dashboard_att_gora_on()) {
        throw new InvalidArgumentException('Att göra är inte på för er.');
    }
    flow_dashboard_att_gora_add(mb_substr(trim(flow_notes_team_plain($text)), 0, 200), date('Y-m-d'), $id);

    return $row;
}

/**
 * Anteckningarna som $match träffar, senaste först. Papperskorgen och andras privata är aldrig med.
 * shortcut: läser kundens alla anteckningar, lägg kopplingarna i en egen tabell när en kund har tusentals.
 *
 * @return list<array<string,mixed>>
 */
function flow_notes_linked(callable $match): array
{
    if (!flow_copy_core() || !flow_app_module_on('notes') || flow_restricted_is_limited()) {
        return [];
    }
    $out = [];
    foreach (flow_notes_load()['notes'] as $row) {
        if (empty($row['deleted_at']) && $match($row) && flow_notes_team_visible($row)) {
            $out[] = flow_notes_public($row);
        }
    }
    usort($out, static fn (array $a, array $b): int => [$b['event_at'], $b['id']] <=> [$a['event_at'], $a['id']]);

    return $out;
}

/** Rader till bokningskortet i Kalender. @param array{id:int,series:int,occ:string} $booking @return list<array{title:string,sub:string,when:string,href:string}> */
function flow_notes_booking_rows(array $booking): array
{
    return array_map(static fn (array $n): array => [
        'title' => $n['title'] !== '' ? $n['title'] : 'Utan titel',
        'sub' => $n['private'] ? 'Privat' : $n['updated_by_name'],
        'when' => $n['list_date'],
        'href' => flow_url('index.php?p=notes&id=' . $n['id']),
    ], flow_notes_linked(static fn (array $row): bool => ($row['booking'] ?? null) == $booking));
}

/** Rutan «Interna anteckningar» på kontaktkortet. Tom sträng när modulen är av. */
function flow_notes_contact_html(string $cid): string
{
    if (!flow_app_module_on('notes') || flow_restricted_is_limited()) {
        return '';
    }
    $rows = flow_notes_linked(static fn (array $row): bool => (string) ($row['contact_id'] ?? '') === $cid);
    $h = '<article class="card kt-team" aria-label="Interna anteckningar">'
        . '<div class="kt-team-head"><h3 class="crm-section-title">Interna anteckningar <span class="muted">' . count($rows) . '</span></h3>'
        . '<form method="post" action="' . e(flow_url('index.php?p=notes')) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="notes.create"><input type="hidden" name="contact_id" value="' . e($cid) . '">'
        . '<button type="submit" class="kt-team-new">+ Ny anteckning</button></form></div>';
    if ($rows === []) {
        return $h . '<p class="muted">Inga anteckningar är kopplade till kontakten än.</p></article>';
    }
    $h .= '<ul class="kt-team-list">';
    foreach ($rows as $n) {
        $text = trim((string) preg_replace('/\s*\n\s*/u', ' · ', trim(flow_notes_team_plain($n['body']))));
        $h .= '<li><a href="' . e(flow_url('index.php?p=notes&id=' . $n['id'])) . '"><b>' . e($n['title'] !== '' ? $n['title'] : 'Utan titel') . '</b>'
            . ($text !== '' ? '<span>' . e(mb_strimwidth($text, 0, 160, '…')) . '</span>' : '')
            . '<small>' . e(implode(' · ', array_filter([$n['list_date'], $n['updated_by_name'], $n['private'] ? 'Privat' : '']))) . '</small></a></li>';
    }

    return $h . '</ul></article>';
}
