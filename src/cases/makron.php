<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once dirname(__DIR__) . '/inkorg/svar.php';

/**
 * Makron för Ärenden: färdigt svar + status + prioritet + ansvarig med ett klick. Mallar per kund i dokumentet
 * «arende_makron» (samma lagring som Färdiga svar). Makrot fyller bara i svarsrutan: det skickar och sparar inget svar.
 */

const FLOW_CASE_MACRO_DOC = 'arende_makron';
const FLOW_CASE_MACRO_MAX = 30;
const FLOW_CASE_MACRO_ME = '@mig';

/** @return list<array{id:string,name:string,svar_id:string,status:string,priority:string,assignee:string}> */
function flow_case_macro_defaults(): array
{
    $m = static fn (string $id, string $name, string $svar, string $status): array => ['id' => $id, 'name' => $name, 'svar_id' => $svar, 'status' => $status, 'priority' => '', 'assignee' => ''];

    return [
        $m('start_1', 'Svar skickat, väntar på kund', 'start_2', 'vantar'),
        $m('start_2', 'Löst', 'start_4', 'lost'),
        $m('start_3', 'Behöver mer info', 'start_3', 'vantar'),
    ];
}

/** Sparad lista, annars de tre startmakrona. Ett läsfel kastas, så att det aldrig skrivs över kundens lista. */
function flow_case_macros(PDO $pdo): array
{
    $doc = flow_sql_doc_get($pdo, FLOW_CASE_MACRO_DOC);
    if (!is_array($doc) || !is_array($doc['items'] ?? null)) {
        return flow_case_macro_defaults();
    }
    $out = [];
    foreach ($doc['items'] as $r) {
        if (is_array($r) && (string) ($r['id'] ?? '') !== '') {
            $out[] = array_map('strval', array_intersect_key($r, flow_case_macro_defaults()[0]) + ['id' => '', 'name' => '', 'svar_id' => '', 'status' => '', 'priority' => '', 'assignee' => '']);
        }
    }

    return $out;
}

/** @return array{id:string,name:string,svar_id:string,status:string,priority:string,assignee:string}|null */
function flow_case_macro_find(PDO $pdo, string $id): ?array
{
    foreach (flow_case_macros($pdo) as $m) {
        if ($m['id'] === $id) {
            return $m;
        }
    }

    return null;
}

/** Makroformulärets fält, okontrollerade. @param array<string,mixed> $post @return array{id:string,name:string,svar_id:string,status:string,priority:string,assignee:string} */
function flow_case_macro_from_post(array $post): array
{
    $in = static fn (string $k): string => is_string($post[$k] ?? null) ? trim($post[$k]) : '';

    return ['id' => $in('macro_id'), 'name' => $in('name'), 'svar_id' => $in('svar_id'), 'status' => $in('status'), 'priority' => $in('priority'), 'assignee' => $in('assignee')];
}

/** @param array<string,mixed> $post */
function flow_case_macro_save(PDO $pdo, array $post): void
{
    $m = flow_case_macro_from_post($post);
    if ($m['name'] === '' || mb_strlen($m['name']) > 80) {
        throw new InvalidArgumentException('Makrot behöver ett namn på högst 80 tecken.');
    }
    if ($m['svar_id'] !== '' && !in_array($m['svar_id'], array_column(flow_inkorg_svar_list(), 'id'), true)) {
        throw new InvalidArgumentException('Det färdiga svaret finns inte.');
    }
    if (($m['status'] !== '' && !isset(FLOW_CASE_STATUSES[$m['status']])) || ($m['priority'] !== '' && !isset(FLOW_CASE_PRIORITIES[$m['priority']]))) {
        throw new InvalidArgumentException('Okänd status eller prioritet.');
    }
    flow_case_macro_assignee($m['assignee'], flow_case_macro_staff());
    if ($m['svar_id'] . $m['status'] . $m['priority'] . $m['assignee'] === '') {
        throw new InvalidArgumentException('Välj minst en sak som makrot ska göra.');
    }
    $items = flow_case_macros($pdo);
    $at = $m['id'] === '' ? false : array_search($m['id'], array_column($items, 'id'), true);
    if ($at !== false) {
        $items[$at] = $m;
    } elseif (count($items) >= FLOW_CASE_MACRO_MAX) {
        throw new InvalidArgumentException('Högst ' . FLOW_CASE_MACRO_MAX . ' makron. Ta bort något först.');
    } else {
        $m['id'] = 'm_' . bin2hex(random_bytes(4));
        $items[] = $m;
    }
    flow_sql_doc_put($pdo, FLOW_CASE_MACRO_DOC, ['v' => 1, 'items' => $items]);
}

function flow_case_macro_delete(PDO $pdo, string $id): void
{
    $items = array_values(array_filter(flow_case_macros($pdo), static fn (array $m): bool => $m['id'] !== $id));
    flow_sql_doc_put($pdo, FLOW_CASE_MACRO_DOC, ['v' => 1, 'items' => $items]); // även sista: tom lista, inte startmakron
}

/** Personerna i alla bolag användaren når: makron sparas per kund, inte per bolag. @return list<string> */
function flow_case_macro_staff(): array
{
    $names = [];
    foreach (array_unique([flow_selected_company(), ...(flow_actor_companies() ?? array_keys(flow_app_company_catalog()))]) as $company) {
        array_push($names, ...array_map('strval', flow_filter_staff((string) $company)));
    }

    return array_values(array_unique($names));
}

/** Personen makrot tilldelar: '' (ingen ändring), den inloggade eller någon i $staff. @param list<string> $staff */
function flow_case_macro_assignee(string $assignee, array $staff): string
{
    if ($assignee === '') {
        return '';
    }
    if ($assignee === FLOW_CASE_MACRO_ME) {
        return flow_case_author();
    }
    if (!in_array($assignee, $staff, true)) {
        throw new InvalidArgumentException('Personen i makrot finns inte i listan.');
    }

    return $assignee;
}

/** Ändrar ärendet enligt makrot. Allt kontrolleras före första skrivningen; ändring och tidslinje sparas ihop. */
function flow_case_macro_apply(PDO $pdo, int $id, string $macroId): void
{
    $c = flow_case_load($pdo, $id);
    $m = flow_case_macro_find($pdo, $macroId);
    if ($m === null) {
        throw new InvalidArgumentException('Makrot finns inte.');
    }
    // Ärendets bolag, som i flow_case_validate(), inte det som är valt i menyn.
    $assignee = flow_case_macro_assignee($m['assignee'], array_map('strval', flow_filter_staff((string) ($c['company'] ?? ''))));
    $changed = static fn (string $new, string $old): ?string => $new !== '' && $new !== $old ? $new : null;
    flow_case_repo($pdo)->applyMacro(
        $id,
        'Makrot «' . $m['name'] . '» användes.',
        $changed($m['status'], (string) $c['status']),
        $changed($m['priority'], (string) $c['priority']),
        $changed($assignee, (string) $c['assignee']),
        flow_case_author(),
        flow_case_now()
    );
}

/** Det färdiga svaret med ärendets värden ifyllda, eller '' när makrot saknar svar eller svaret är borttaget. @param array<string,mixed> $case */
function flow_case_macro_reply(PDO $pdo, array $case, string $macroId): string
{
    $svarId = flow_case_macro_find($pdo, $macroId)['svar_id'] ?? '';
    foreach ($svarId === '' ? [] : flow_inkorg_svar_list() as $s) {
        if ($s['id'] !== $svarId) {
            continue;
        }
        $contact = flow_deal_contact_row($pdo, (string) ($case['contact_id'] ?? ''));
        $name = $contact === null ? '' : trim((string) (flow_contacts_sole_view_from_contact($contact)['name'] ?? ''));
        $name = str_contains($name, '@') ? '' : $name;

        return flow_inkorg_svar_fill($s['text'], [
            'förnamn' => (string) (preg_split('/\s+/u', $name)[0] ?? ''),
            'namn' => $name,
            'företag' => '{företag}', // ärendet vet inte företagsnamnet: variabeln står kvar så att det syns
            'ansvarig' => (string) ($case['assignee'] ?? ''),
            'avsändare' => flow_case_author(),
        ]);
    }

    return '';
}

/** «Status: Löst · Prioritet: Hög · Tilldela: mig» för listan och knappens förklaring. */
function flow_case_macro_summary(array $m, array $svarNames): string
{
    $out = [];
    if ($m['svar_id'] !== '') {
        $out[] = 'Svar: ' . ($svarNames[$m['svar_id']] ?? '(borttaget)');
    }
    if ($m['status'] !== '') {
        $out[] = 'Status: ' . flow_case_status_label($m['status']);
    }
    if ($m['priority'] !== '') {
        $out[] = 'Prioritet: ' . flow_case_priority_label($m['priority']);
    }
    if ($m['assignee'] !== '') {
        $out[] = 'Tilldela: ' . ($m['assignee'] === FLOW_CASE_MACRO_ME ? 'mig' : $m['assignee']);
    }

    return implode(' · ', $out);
}

/**
 * Vyn p=arenden&vy=makron: lista och formulär (makro=ny eller ett id öppnar formuläret).
 *
 * @param array{id:string,name:string,svar_id:string,status:string,priority:string,assignee:string}|null $unsaved ifyllda fält när sparningen nekades
 */
function flow_case_macros_page_html(PDO $pdo, string $edit, string $messages, ?array $unsaved = null): string
{
    $url = static fn (array $q = []): string => e(flow_cases_page_url(['vy' => 'makron'] + $q));
    $svar = array_column(flow_inkorg_svar_list(), 'name', 'id');
    $h = '<section class="apple-app deals-page cases-page"><header class="deals-head"><div><h1 class="crm-title">Makron</h1>'
        . '<p class="deals-sub">Ett klick fyller i svaret och ändrar ärendet. Du läser igenom och sparar svaret själv.</p></div>'
        . '<div class="deals-head-tools"><a class="deals-btn deals-btn-line" href="' . e(flow_cases_page_url([])) . '">← Ärenden</a>'
        . '<a class="deals-btn" href="' . $url(['makro' => 'ny']) . '">+ Nytt makro</a></div></header>' . $messages;

    $m = $unsaved ?? ($edit === 'ny' ? flow_case_macro_from_post([]) : flow_case_macro_find($pdo, $edit));
    if ($m !== null) {
        $select = static function (string $name, string $label, string $none, array $options) use ($m): string {
            if ($m[$name] !== '' && !isset($options[$m[$name]])) {
                $none .= ' (det gamla valet finns inte längre)';
            }
            $s = '<label class="deals-f"><span>' . $label . '</span><select class="deals-in" name="' . $name . '"><option value="">' . e($none) . '</option>';
            foreach ($options as $value => $text) {
                $s .= '<option value="' . e((string) $value) . '"' . ((string) $value === $m[$name] ? ' selected' : '') . '>' . e($text) . '</option>';
            }

            return $s . '</select></label>';
        };
        $staff = flow_case_macro_staff();
        $h .= '<form class="cases-macro-form" method="post" action="' . $url(['makro' => $m['id'] === '' ? 'ny' : $m['id']]) . '">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="case.macro_save"><input type="hidden" name="macro_id" value="' . e($m['id']) . '">'
            . '<h2>' . ($m['id'] === '' ? 'Nytt makro' : 'Ändra makro') . '</h2>'
            . '<label class="deals-f"><span>Namn</span><input class="deals-in" type="text" name="name" maxlength="80" value="' . e($m['name']) . '" required></label>'
            . $select('svar_id', 'Färdigt svar', 'Inget svar', $svar)
            . $select('status', 'Ny status', 'Ändra inte', FLOW_CASE_STATUSES)
            . $select('priority', 'Ny prioritet', 'Ändra inte', FLOW_CASE_PRIORITIES)
            . $select('assignee', 'Tilldela', 'Ändra inte', [FLOW_CASE_MACRO_ME => 'Mig (den som klickar)'] + array_combine($staff, $staff))
            . '<div class="cases-macro-foot"><a class="deals-btn deals-btn-line" href="' . $url() . '">Avbryt</a><button type="submit" class="deals-btn">Spara makro</button></div></form>';
    }

    $macros = flow_case_macros($pdo);
    $h .= $macros === [] ? '<p class="deals-empty">Inga makron ännu. Skapa det första med + Nytt makro.</p>' : '<ul class="cases-macros">';
    foreach ($macros as $row) {
        $h .= '<li><div><b>' . e($row['name']) . '</b><small>' . e(flow_case_macro_summary($row, $svar)) . '</small></div>'
            . '<a class="deals-btn deals-btn-line" href="' . $url(['makro' => $row['id']]) . '">Ändra</a>'
            . '<form method="post" action="' . $url() . '" onsubmit="return confirm(\'Ta bort makrot?\')">' . flow_csrf_field()
            . '<input type="hidden" name="action" value="case.macro_delete"><input type="hidden" name="macro_id" value="' . e($row['id']) . '"><button type="submit" class="deals-del">Ta bort</button></form></li>';
    }

    return $h . ($macros === [] ? '' : '</ul>')
        . '<p class="deals-note">Texterna ändrar du under <a class="deals-kont" href="' . e(flow_url('index.php?p=inkorg-svar')) . '">Färdiga svar</a>.</p></section>';
}
