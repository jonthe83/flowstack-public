<?php

declare(strict_types=1);

/**
 * Regler och listor: normalisering, sparande, import av avsändarregler och matchning.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Enda styrningen för «förenklad hantering» i inkorgen (Jonathan 2026-12-22): automatiken sparar inga
 * svarsutkast och sätter ingen tilldelning (assignee) på ärenden. Manuella utkast, manuell tilldelning,
 * interna anteckningar, standardoffert, påminnelseägare (säljaren per produkt) och send_guard berörs inte.
 * Standard true. Kan stängas av med konstanten FLOW_INKORG_AUTO_MINIMAL (false) eller testglobalen
 * $GLOBALS['_FLOW_INKORG_AUTO_MINIMAL'].
 */
function flow_inkorg_auto_minimal(): bool
{
    if (isset($GLOBALS['_FLOW_INKORG_AUTO_MINIMAL'])) {
        return (bool) $GLOBALS['_FLOW_INKORG_AUTO_MINIMAL'];
    }
    if (defined('FLOW_INKORG_AUTO_MINIMAL')) {
        return (bool) constant('FLOW_INKORG_AUTO_MINIMAL');
    }

    return true;
}

function flow_inkorg_rule_fields(): array
{
    return ['from' => 'Avsändare', 'domain' => 'Domän', 'subject' => 'Rubrik', 'body' => 'Rubrik eller text', 'header' => 'Mejlhuvud'];
}

function flow_inkorg_rule_ops(): array
{
    return [
        'contains' => 'innehåller', 'equals' => 'är exakt', 'regex' => 'matchar regex', 'exists' => 'finns',
        'in_list' => 'innehåller något ur listan', 'not_in_list' => 'innehåller inget ur listan',
        'dominant' => 'har fler ord ur lista A än B',
    ];
}

// ---------- listor (data, redigeras på Regler-sidan) ----------

function flow_inkorg_lists(): array
{
    flow_inkorg_rules();
    $d = flow_inkorg_json_file('rules.json');
    return is_array($d) ? (array) ($d['lists'] ?? []) : [];
}

function flow_inkorg_list_entries(string $ids): array
{
    $lists = flow_inkorg_lists();
    $out = [];
    foreach (flow_inkorg_word_list($ids) as $id) {
        foreach ((array) ($lists[$id]['entries'] ?? []) as $e) {
            $out[] = (string) $e;
        }
    }
    return $out;
}

function flow_inkorg_list_save(string $id, string $name, string $entries): array
{
    $id = strtolower(trim($id));
    if (!preg_match('/^[a-z0-9-]{2,40}$/', $id)) {
        throw new InvalidArgumentException('Listans id: små bokstäver, siffror och bindestreck.');
    }
    $items = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $entries) ?: []), fn($x) => $x !== ''));
    foreach ($items as $it) {
        if ($it[0] === '/' && @preg_match($it, '') === false) {
            throw new InvalidArgumentException('Ogiltig regex i listan.');
        }
    }
    return flow_inkorg_locked('rules.json', function (?array $d) use ($id, $name, $items) {
        $d = $d ?? [];
        $d['lists'][$id] = ['name' => mb_substr(trim($name) !== '' ? trim($name) : $id, 0, 80), 'entries' => $items];
        return [$d['lists'][$id], $d];
    });
}

function flow_inkorg_list_delete(string $id): void
{
    flow_inkorg_locked('rules.json', function (?array $d) use ($id) {
        $d = $d ?? [];
        unset($d['lists'][$id]);
        $d['removed_lists'] = array_values(array_unique(array_merge((array) ($d['removed_lists'] ?? []), [$id])));
        return [null, $d];
    });
}

/** Ett listord träffar som helt ord; ett listord som börjar med / är en regex. */
function flow_inkorg_entry_hits(string $text, string $entry): int
{
    $entry = trim($entry);
    if ($entry === '') {
        return 0;
    }
    if ($entry[0] === '/') {
        return (int) @preg_match_all($entry, $text);
    }
    return (int) preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote(mb_strtolower($entry), '/') . '(?![\p{L}\p{N}])/u', mb_strtolower($text));
}

function flow_inkorg_word_list(string $value): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[,\n;]+/u', $value) ?: []), fn($w) => $w !== ''));
}

function flow_inkorg_default_rules(): array
{
    return flow_inkorg_seed_rules();
}


/** «Låt Grok förfina»: lead kräver typen Ny lead, information kräver typen Information. Annars tomt. */
function flow_inkorg_refine_valid(string $refine, string $type): string
{
    return ($refine === 'lead' && $type === 'Ny lead') || ($refine === 'information' && $type === 'Information') ? $refine : '';
}

/** Gamla regler (ett villkor på toppnivå) blir villkorslista. */
function flow_inkorg_rule_normalize(array $r): array
{
    if (!isset($r['conditions']) || !is_array($r['conditions'])) {
        $r['conditions'] = [['field' => (string) ($r['field'] ?? 'from'), 'header' => (string) ($r['header'] ?? ''), 'op' => (string) ($r['op'] ?? 'contains'), 'value' => (string) ($r['value'] ?? '')]];
    }
    $r['match'] = ($r['match'] ?? 'all') === 'any' ? 'any' : 'all';
    $r['confidence'] = max(0, min(100, (int) ($r['confidence'] ?? 100)));
    $r['product'] = !empty($r['product']);
    $r['lead_sender'] = !empty($r['lead_sender']);
    $r['continue'] = !empty($r['continue']);
    $r['refine'] = flow_inkorg_refine_valid((string) ($r['refine'] ?? ''), flow_inkorg_type_new((string) ($r['type'] ?? '')));
    unset($r['field'], $r['header'], $r['op'], $r['value']);
    return $r;
}

/** Ett villkor som den enkla regelraden på Regler-sidan kan visa och spara: Avsändare/Ämne/Text (och Domän) med «innehåller» eller «är exakt». */
function flow_inkorg_cond_is_simple(array $c): bool
{
    return in_array((string) ($c['field'] ?? ''), ['from', 'subject', 'body', 'domain'], true)
        && in_array((string) ($c['op'] ?? ''), ['contains', 'equals'], true)
        && !preg_match('/[\r\n]/', (string) ($c['value'] ?? '')); // enradsfältet stryker radbrytning vid Spara
}

/** Enkel regel = bara enkla villkor, en kategori, och inga etiketter, tilldelning, fortsätt, leadavsändare eller inbyggd. Övriga redigeras under Avancerat. */
function flow_inkorg_rule_is_simple(array $r): bool
{
    $r = flow_inkorg_rule_normalize($r);
    if ((string) ($r['type'] ?? '') === '' || !empty($r['add_tags']) || (string) ($r['assign'] ?? '') !== ''
        || !empty($r['continue']) || !empty($r['lead_sender']) || !empty($r['builtin']) || !$r['conditions']) {
        return false;
    }
    foreach ($r['conditions'] as $c) {
        if (!is_array($c) || !flow_inkorg_cond_is_simple($c)) {
            return false;
        }
    }
    return true;
}

/** Regler i sparad ordning (numret på Regler-sidan). Första träffen vinner. */
function flow_inkorg_rules_ordered(): array
{
    return array_map('flow_inkorg_rule_normalize', flow_inkorg_rules());
}

function flow_inkorg_rules(): array
{
    $d = flow_inkorg_json_file('rules.json');
    $seeds = flow_inkorg_default_rules();
    $seedLists = function_exists('flow_inkorg_seed_lists') ? flow_inkorg_seed_lists() : [];
    $have = array_column(is_array($d) ? (array) ($d['rules'] ?? []) : [], 'id');
    $removed = is_array($d) ? (array) ($d['removed_seeds'] ?? []) : [];
    $haveLists = array_keys(is_array($d) ? (array) ($d['lists'] ?? []) : []);
    $removedLists = is_array($d) ? (array) ($d['removed_lists'] ?? []) : [];
    $missing = array_filter($seeds, fn($s) => !in_array($s['id'], $have, true) && !in_array($s['id'], $removed, true));
    $missingLists = array_diff(array_keys($seedLists), $haveLists, $removedLists);
    $seedViews = array_column(function_exists('flow_inkorg_seed_views') ? flow_inkorg_seed_views() : [], 'id');
    $missingViews = array_diff($seedViews, array_column(is_array($d) ? (array) ($d['views'] ?? []) : [], 'id'), is_array($d) ? (array) ($d['removed_views'] ?? []) : []);
    $missingTags = array_diff(array_keys(function_exists('flow_inkorg_seed_tags') ? flow_inkorg_seed_tags() : []), array_keys(is_array($d) ? (array) ($d['tags'] ?? []) : []), is_array($d) ? (array) ($d['removed_tags'] ?? []) : []);
    // views_v3, v5 och v6 hänvisar till FLOW:s vy-id (solceller, Filial-vyerna). De körs bara för kunder med egen startdata (krok inkorg_seed).
    $ownSeed = is_callable(flow_ext_template('inkorg_seed'));
    if (!is_array($d) || $missing || $missingLists || $missingViews || $missingTags || empty($d['views_v3']) || empty($d['views_v4']) || empty($d['views_v5']) || empty($d['views_v6']) || empty($d['views_v7']) || empty($d['views_v8']) || empty($d['views_v9'])) {
        // Förinställda regler och listor skrivs in en gång; borttagna kommer inte tillbaka.
        flow_inkorg_locked('rules.json', function (?array $cur) use ($seeds, $seedLists, $ownSeed) {
            $cur = $cur ?? ['rules' => [], 'lists' => [], 'removed_seeds' => [], 'removed_lists' => []];
            $ids = array_column((array) ($cur['rules'] ?? []), 'id');
            $top = [];
            foreach ($seeds as $s) {
                if (!in_array($s['id'], $ids, true) && !in_array($s['id'], (array) ($cur['removed_seeds'] ?? []), true)) {
                    // Etikettregler och leadavsändare hamnar överst (i startdatans ordning) så att de vinner över skräpreglerna.
                    if (!empty($s['lead_sender']) || !empty($s['continue']) || !empty($s['seed_top'])) {
                        $top[] = $s;
                    } else {
                        $cur['rules'][] = $s;
                    }
                }
            }
            $cur['rules'] = array_merge($top, (array) ($cur['rules'] ?? []));
            // Testregeln (seed_top) ligger alltid först, även när en ny förinställd regel läggs till senare.
            usort($cur['rules'], fn($a, $b) => (int) !empty($b['seed_top']) <=> (int) !empty($a['seed_top']));
            foreach ($seedLists as $id => $l) {
                if (!isset($cur['lists'][$id]) && !in_array($id, (array) ($cur['removed_lists'] ?? []), true)) {
                    $cur['lists'][$id] = $l;
                }
            }
            foreach (function_exists('flow_inkorg_seed_tags') ? flow_inkorg_seed_tags() : [] as $id => $t) {
                if (!isset($cur['tags'][$id]) && !in_array($id, (array) ($cur['removed_tags'] ?? []), true)) {
                    $cur['tags'][$id] = $t;
                }
            }
            $vids = array_column((array) ($cur['views'] ?? []), 'id');
            foreach (function_exists('flow_inkorg_seed_views') ? flow_inkorg_seed_views() : [] as $v) {
                if (!in_array($v['id'], $vids, true) && !in_array($v['id'], (array) ($cur['removed_views'] ?? []), true)) {
                    $cur['views'][] = $v;
                }
            }
            if (empty($cur['views_v3']) && !$ownSeed) {
                $cur['views_v3'] = true;
            }
            if (empty($cur['views_v3'])) {
                // En gång: gamla Sol/Batteri (utan statusfilter) ersätts av produktvyerna, Allt har ingen ägare
                // och produktvyerna hamnar direkt efter Otilldelade. Sedan styr bara sparade vyer.
                $old = ['v-sol', 'v-batteri'];
                $cur['views'] = array_values(array_filter((array) $cur['views'], fn($v) => !in_array($v['id'] ?? '', $old, true)));
                $cur['removed_views'] = array_values(array_unique(array_merge((array) ($cur['removed_views'] ?? []), $old)));
                foreach ($cur['views'] as $i => $v) {
                    if (($v['id'] ?? '') === 'v-allt' && ($v['owner'] ?? '') === 'Elin') {
                        $cur['views'][$i]['owner'] = '';
                    }
                }
                $first = ['v-mig', 'v-otilldelade', 'v-solceller', 'v-batteri-oppna', 'v-elbilsladdare', 'v-elbil-osorterat', 'v-osorterat', 'v-servicekund'];
                $rank = fn($v) => ($k = array_search($v['id'] ?? '', $first, true)) === false ? 100 : $k;
                $views = $cur['views'];
                uksort($views, fn($a, $b) => [$rank($views[$a]), $a] <=> [$rank($views[$b]), $b]);
                $cur['views'] = array_values($views);
                $cur['views_v3'] = true;
            }
            if (empty($cur['views_v4'])) {
                // En gång (Sam 14 okt): bara sju vyer i menyn. Övriga döljs med «Visa i menyn» (ändras på Vyer), inget raderas.
                $menu = flow_inkorg_seed_menu();
                foreach ($cur['views'] as $i => $v) {
                    $id = (string) ($v['id'] ?? '');
                    $cur['views'][$i]['menu'] = isset($menu[$id]);
                    if (isset($menu[$id])) {
                        $cur['views'][$i]['name'] = $menu[$id];
                    }
                }
                $order = array_keys($menu);
                $rank = fn($v) => ($k = array_search($v['id'] ?? '', $order, true)) === false ? 100 : $k;
                $views = $cur['views'];
                uksort($views, fn($a, $b) => [$rank($views[$a]), $a] <=> [$rank($views[$b]), $b]);
                $cur['views'] = array_values($views);
                $cur['views_v4'] = true;
            }
            if (empty($cur['views_v5']) && !$ownSeed) {
                $cur['views_v5'] = true;
            }
            if (empty($cur['views_v5']) && in_array('hq', flow_company_scan_ids(), true)) {
                // En gång (Sam 14 okt): egen inkorg för Filial. Huvudkontors personvyer gäller bara Huvudkontor;
                // Filial får Sam W (solceller + okänt) och Kim (Elbilsladdare + batteri). Allt redigeras på Vyer.
                $jf = ['v-solceller', 'v-batteri-oppna', 'v-elbil-osorterat'];
                foreach ($cur['views'] as $i => $v) {
                    if (in_array($v['id'] ?? '', $jf, true) && !isset($v['company'])) {
                        $cur['views'][$i]['company'] = 'hq';
                    }
                }
                $have = array_column((array) $cur['views'], 'id');
                $add = [];
                foreach (flow_inkorg_seed_views() as $v) {
                    if (($v['company'] ?? '') === 'branch' && !in_array($v['id'], $have, true) && !in_array($v['id'], (array) ($cur['removed_views'] ?? []), true)) {
                        $add[] = $v + ['menu' => true];
                    }
                }
                if ($add) {
                    $pos = array_search('v-elbil-osorterat', array_column((array) $cur['views'], 'id'), true);
                    $pos = $pos === false ? 0 : $pos + 1;
                    array_splice($cur['views'], $pos, 0, $add);
                }
                foreach ($cur['views'] as $i => $v) {
                    if (($v['company'] ?? '') === 'branch' && in_array($v['id'] ?? '', ['v-branch-jw', 'v-branch-kim'], true)) {
                        $cur['views'][$i]['menu'] = $cur['views'][$i]['menu'] ?? true;
                    }
                }
                $cur['views'] = array_values($cur['views']);
                $cur['views_v5'] = true;
            }
            if (empty($cur['views_v6']) && !$ownSeed) {
                $cur['views_v6'] = true;
            }
            if (empty($cur['views_v6'])) {
                // En gång: Filial-vyerna Sam W och Kim först i menyn, som Huvudkontors personvyer.
                $mv = array_values(array_filter((array) $cur['views'], fn($v) => in_array($v['id'] ?? '', ['v-branch-jw', 'v-branch-kim'], true)));
                $rest = array_values(array_filter((array) $cur['views'], fn($v) => !in_array($v['id'] ?? '', ['v-branch-jw', 'v-branch-kim'], true)));
                $pos = array_search('v-elbil-osorterat', array_column($rest, 'id'), true);
                array_splice($rest, $pos === false ? 0 : $pos + 1, 0, $mv);
                $cur['views'] = $rest;
                $cur['views_v6'] = true;
            }
            if (empty($cur['views_v7'])) {
                // Importerad historik syns i menyn för båda bolagen. Övriga vyer rörs inte.
                $have = array_column((array) $cur['views'], 'id');
                if (!in_array('v-historik', $have, true) && !in_array('v-historik', (array) ($cur['removed_views'] ?? []), true)) {
                    foreach (flow_inkorg_seed_views() as $v) {
                        if (($v['id'] ?? '') === 'v-historik') {
                            $cur['views'][] = $v;
                        }
                    }
                }
                foreach ($cur['views'] as $i => $v) {
                    if (($v['id'] ?? '') !== 'v-historik') {
                        continue;
                    }
                    $cur['views'][$i]['menu'] = true;
                    $cur['views'][$i]['name'] = 'Historik';
                    $cur['views'][$i]['company'] = '';
                    $filter = is_array($v['filter'] ?? null) ? $v['filter'] : [];
                    $filter['historik'] = true;
                    $cur['views'][$i]['filter'] = $filter;
                }
                $cur['views_v7'] = true;
            }
            if (empty($cur['views_v8'])) {
                // En gång: vyn Väntar på offert i menyn. views_v4 döljer nya vyer, så den här sätter menyn efteråt.
                $item = null;
                $rest = [];
                foreach ((array) ($cur['views'] ?? []) as $v) {
                    if (($v['id'] ?? '') === 'v-vantar-offert') {
                        $item = $v;
                    } else {
                        $rest[] = $v;
                    }
                }
                if ($item === null) {
                    foreach (flow_inkorg_seed_views() as $v) {
                        if ($v['id'] === 'v-vantar-offert' && !in_array('v-vantar-offert', (array) ($cur['removed_views'] ?? []), true)) {
                            $item = $v;
                        }
                    }
                }
                if (is_array($item)) {
                    $item['menu'] = true;
                    $item['name'] = 'Väntar på offert';
                    $item['filter'] = (array) ($item['filter'] ?? []);
                    $item['filter']['awaiting_quote'] = true;
                    $item['filter']['status'] = ['open'];
                    $pos = 0;
                    foreach ($rest as $i => $v) {
                        if (($v['id'] ?? '') === 'v-papperskorg') {
                            $pos = $i;
                            break;
                        }
                        $pos = $i + 1;
                    }
                    array_splice($rest, $pos, 0, [$item]);
                    $cur['views'] = array_values($rest);
                }
                $cur['views_v8'] = true;
            }
            if (empty($cur['views_v9'])) {
                // En gång: «Kräver åtgärd från oss» som egen menyvy. Gamla Support- och Service-trådar ligger kvar.
                $item = null;
                $rest = [];
                foreach ((array) ($cur['views'] ?? []) as $v) {
                    if (($v['id'] ?? '') === 'v-atgard') {
                        $item = $v;
                    } else {
                        $rest[] = $v;
                    }
                }
                if ($item === null && !in_array('v-atgard', (array) ($cur['removed_views'] ?? []), true)) {
                    foreach (flow_inkorg_seed_views() as $v) {
                        if ($v['id'] === 'v-atgard') {
                            $item = $v;
                        }
                    }
                }
                if (is_array($item)) {
                    $item['menu'] = true;
                    $item['name'] = 'Kräver åtgärd från oss';
                    $item['filter'] = (array) ($item['filter'] ?? []);
                    $item['filter']['types'] = ['Kräver åtgärd från oss'];
                    $item['filter']['status'] = ['open'];
                    $pos = 0;
                    foreach ($rest as $i => $v) {
                        if (($v['id'] ?? '') === 'v-information') {
                            $pos = $i;
                            break;
                        }
                        $pos = $i + 1;
                    }
                    array_splice($rest, $pos, 0, [$item]);
                    $cur['views'] = array_values($rest);
                }
                $cur['views_v9'] = true;
            }
            return [null, $cur];
        });
        $d = flow_inkorg_json_file('rules.json');
    }
    return array_values(is_array($d) ? (array) ($d['rules'] ?? []) : []);
}

function flow_inkorg_rules_write(callable $fn): mixed
{
    flow_inkorg_rules();
    return flow_inkorg_locked('rules.json', function (?array $d) use ($fn) {
        $d = $d ?? [];
        $rules = array_values((array) ($d['rules'] ?? []));
        [$out, $new] = $fn($rules);
        $gone = array_diff(array_column($rules, 'id'), array_column($new, 'id'));
        $d['removed_seeds'] = array_values(array_unique(array_merge((array) ($d['removed_seeds'] ?? []), $gone)));
        $d['rules'] = array_values($new);
        return [$out, $d];
    });
}

function flow_inkorg_cond_clean(array $c): ?array
{
    $field = (string) ($c['field'] ?? '');
    $op = (string) ($c['op'] ?? '');
    $value = trim((string) ($c['value'] ?? ''));
    $header = trim((string) ($c['header'] ?? ''));
    if ($field === '' || ($value === '' && $op !== 'exists')) {
        return null;
    }
    if (!isset(flow_inkorg_rule_fields()[$field])) {
        throw new InvalidArgumentException('Okänt villkor.');
    }
    if (!isset(flow_inkorg_rule_ops()[$op])) {
        throw new InvalidArgumentException('Okänd jämförelse.');
    }
    if ($field === 'header' && !preg_match('/^[A-Za-z0-9-]{1,64}$/', $header)) {
        throw new InvalidArgumentException('Ange namnet på mejlhuvudet, t.ex. X-Mailer.');
    }
    if ($op === 'exists' && $field !== 'header') {
        throw new InvalidArgumentException('«finns» gäller bara mejlhuvud.');
    }
    if ($op === 'dominant' && !preg_match('/^\s*[a-z0-9-]+\s*,\s*[a-z0-9-]+\s*,\s*\d+\s*,\s*\d+(\.\d+)?\s*$/', $value)) {
        throw new InvalidArgumentException('Skriv: lista A, lista B, minsta antal, gånger fler (t.ex. sprak-engelska, sprak-svenska, 3, 2).');
    }
    if ($op === 'regex' && @preg_match($value, '') === false) {
        throw new InvalidArgumentException('Ogiltig regex. Skriv t.ex. /nyhetsbrev/i');
    }
    return ['field' => $field, 'header' => $field === 'header' ? $header : '', 'op' => $op, 'value' => mb_substr($value, 0, 6000)];
}

function flow_inkorg_rule_clean(array $in, ?array $old = null): array
{
    $conds = [];
    foreach ((array) ($in['conditions'] ?? []) as $c) {
        $c = is_array($c) ? flow_inkorg_cond_clean($c) : null;
        if ($c !== null) {
            $conds[] = $c;
        }
    }
    if (!$conds) {
        throw new InvalidArgumentException('Ange minst ett villkor.');
    }
    $rawType = (string) ($in['type'] ?? '');
    $prefixRefine = null;
    if (str_starts_with($rawType, 'refine:')) {
        $prefixRefine = substr($rawType, 7);
        $rawType = $prefixRefine === 'lead' ? 'Ny lead' : ($prefixRefine === 'information' ? 'Information' : '');
    }
    $type = flow_inkorg_type_new($rawType);
    $action = (string) ($in['action'] ?? '');
    $continue = !empty($in['continue']);
    if ($prefixRefine !== null) {
        $refine = $prefixRefine;
    } elseif (array_key_exists('refine', $in)) {
        $refine = (string) $in['refine'];
    } else {
        $refine = $old !== null && flow_inkorg_type_new((string) ($old['type'] ?? '')) === $type ? (string) ($old['refine'] ?? '') : '';
    }
    if ($type === '' && $continue) {
        $action = '';
        if (empty($in['add_tags'])) {
            throw new InvalidArgumentException('En regel som bara sätter etikett behöver minst en etikett.');
        }
    } else {
        if (!in_array($type, flow_inkorg_type_store_list(), true) || $type === 'Oklassad') {
            throw new InvalidArgumentException('Välj typ.');
        }
        $action = flow_inkorg_derived_action($type);
    }
    $name = trim((string) ($in['name'] ?? ''));
    $fields = flow_inkorg_rule_fields();
    $out = [
        'id' => $old['id'] ?? ('r-' . bin2hex(random_bytes(4))),
        'name' => mb_substr($name !== '' ? $name : ($fields[$conds[0]['field']] . ' ' . $conds[0]['value']), 0, 80),
        'enabled' => $old === null ? true : (bool) ($old['enabled'] ?? true),
        'match' => ($in['match'] ?? 'all') === 'any' ? 'any' : 'all',
        'conditions' => $conds,
        'type' => $type,
        'action' => $action,
        'priority' => $type === '' ? 0 : flow_inkorg_default_priority($type),
        'confidence' => max(0, min(100, (int) ($in['confidence'] ?? 100))),
        'product' => !empty($in['product']),
        'continue' => $continue,
        'refine' => flow_inkorg_refine_valid($refine, $type),
        'assign' => preg_match('/^[A-Za-z0-9]{0,40}$/', (string) ($in['assign'] ?? '')) ? (string) ($in['assign'] ?? '') : '',
        'lead_sender' => !empty($in['lead_sender']),
        'add_tags' => array_values(array_filter(array_map('strval', (array) ($in['add_tags'] ?? [])), fn($t) => preg_match('/^[a-z0-9-]{1,40}$/', $t) === 1)),
    ];
    if (!empty($old['builtin'])) {
        $out['builtin'] = true;
    }
    if (!empty($old['seed_top'])) {
        $out['seed_top'] = true;
    }
    return $out;
}

function flow_inkorg_rule_save(array $in): array
{
    $id = trim((string) ($in['id'] ?? ''));
    return flow_inkorg_rules_write(function (array $rules) use ($in, $id) {
        if ($id !== '') {
            foreach ($rules as $i => $r) {
                if (($r['id'] ?? '') === $id) {
                    $in['lead_sender'] = !empty($r['lead_sender']);
                    $rules[$i] = flow_inkorg_rule_clean($in, $r);
                    return [$rules[$i], $rules];
                }
            }
            throw new InvalidArgumentException('Regeln finns inte.');
        }
        $new = flow_inkorg_rule_clean($in);
        // Nya regler hamnar först: mer specifika regler ska vinna över grundreglerna.
        array_unshift($rules, $new);
        return [$new, $rules];
    });
}

function flow_inkorg_rule_toggle(string $id): array
{
    return flow_inkorg_rules_write(function (array $rules) use ($id) {
        foreach ($rules as $i => $r) {
            if (($r['id'] ?? '') === $id) {
                $rules[$i]['enabled'] = empty($r['enabled']);
                return [$rules[$i], $rules];
            }
        }
        throw new InvalidArgumentException('Regeln finns inte.');
    });
}

function flow_inkorg_rule_delete(string $id): bool
{
    return flow_inkorg_rules_write(function (array $rules) use ($id) {
        $left = array_values(array_filter($rules, fn($r) => ($r['id'] ?? '') !== $id));
        if (count($left) === count($rules)) {
            throw new InvalidArgumentException('Regeln finns inte.');
        }
        return [true, $left];
    });
}

function flow_inkorg_rule_move(string $id, int $dir): array
{
    return flow_inkorg_rules_write(function (array $rules) use ($id, $dir) {
        foreach ($rules as $i => $r) {
            if (($r['id'] ?? '') === $id) {
                $j = $i + ($dir < 0 ? -1 : 1);
                if ($j >= 0 && $j < count($rules)) {
                    [$rules[$i], $rules[$j]] = [$rules[$j], $rules[$i]];
                }
                return [$r, $rules];
            }
        }
        throw new InvalidArgumentException('Regeln finns inte.');
    });
}

// ---------- avsändarregler att lägga in (kundens lista via kroken inkorg_sender_rules_seed) ----------

/** Kundens lista ['lead' => [...], 'information' => [...], 'spam' => [...]] av domäner och adresser. Kärnan har ingen egen: tom lista visar inget. */
function flow_inkorg_sender_rules_seed(): array
{
    $hook = flow_ext_template('inkorg_sender_rules_seed');
    $seed = is_callable($hook) ? $hook() : [];
    $out = [];
    foreach (['lead', 'information', 'spam'] as $kind) {
        $out[$kind] = is_array($seed) ? array_values(array_filter(array_map(fn($x) => trim((string) $x), (array) ($seed[$kind] ?? [])), fn($x) => $x !== '')) : [];
    }

    return $out;
}

/** En post med @ blir «Avsändare är exakt», annars «Domän är exakt» (med underdomäner). Gemener. */
function flow_inkorg_sender_rule_from_entry(string $entry, string $kind): array
{
    $entry = strtolower(trim($entry));
    $label = ['lead' => 'Lead-källa', 'information' => 'Information', 'spam' => 'Spam'][$kind] ?? null;
    if ($label === null || $entry === '') {
        throw new InvalidArgumentException('Okänd avsändarpost.');
    }

    return flow_inkorg_rule_clean([
        'name' => $label . ': ' . $entry, 'match' => 'all', 'confidence' => 100,
        'conditions' => [['field' => str_contains($entry, '@') ? 'from' : 'domain', 'header' => '', 'op' => 'equals', 'value' => $entry]],
        'type' => ['lead' => 'refine:lead', 'information' => 'refine:information', 'spam' => 'Skräp'][$kind],
    ]);
}

/**
 * Vilka poster som är nya och vilka som redan finns (en regel med exakt ett villkor, samma fält, jämförelse och värde).
 * $dry=false skriver alla nya överst i EN transaktion, i listans ordning. Inget tas bort eller ändras.
 *
 * @return array{add: list<array{kind: string, entry: string, rule: array}>, skip: list<array{kind: string, entry: string, rule: array}>}
 */
function flow_inkorg_sender_rules_import(bool $dry): array
{
    $seed = flow_inkorg_sender_rules_seed();
    $plan = function (array $rules) use ($seed): array {
        $have = [];
        foreach ($rules as $r) {
            $conds = (array) (flow_inkorg_rule_normalize((array) $r)['conditions'] ?? []);
            if (count($conds) === 1 && is_array($conds[0])) {
                $have[$conds[0]['field'] . '|' . $conds[0]['op'] . '|' . strtolower(trim((string) $conds[0]['value']))] = true;
            }
        }
        $res = ['add' => [], 'skip' => []];
        foreach ($seed as $kind => $entries) {
            foreach ($entries as $entry) {
                $rule = flow_inkorg_sender_rule_from_entry($entry, $kind);
                $c = $rule['conditions'][0];
                $key = $c['field'] . '|' . $c['op'] . '|' . strtolower($c['value']);
                $row = ['kind' => $kind, 'entry' => strtolower($entry), 'rule' => $rule];
                if (isset($have[$key])) {
                    $res['skip'][] = $row;
                } else {
                    $have[$key] = true;
                    $res['add'][] = $row;
                }
            }
        }

        return $res;
    };
    if ($dry) {
        return $plan(flow_inkorg_rules());
    }

    return flow_inkorg_rules_write(function (array $rules) use ($plan) {
        $res = $plan($rules);

        return [$res, $res['add'] ? array_merge(array_column($res['add'], 'rule'), $rules) : $rules];
    });
}

function flow_inkorg_header(array $headers, string $name): ?string
{
    foreach ($headers as $k => $v) {
        if (strcasecmp((string) $k, $name) === 0) {
            return is_array($v) ? implode(', ', array_map('strval', $v)) : (string) $v;
        }
    }
    return null;
}

/** Generisk utvärdering av ett villkor. Inga ord, avsändare eller gränser i koden: allt kommer från regeln och listorna. */
function flow_inkorg_cond_matches(array $c, array $msg): bool
{
    $from = strtolower((string) ($msg['from'] ?? ''));
    $subject = (string) ($msg['subject'] ?? '');
    $val = (string) ($c['value'] ?? '');
    $op = (string) ($c['op'] ?? '');
    switch ((string) ($c['field'] ?? '')) {
        case 'from':
            $hay = $from;
            break;
        case 'domain':
            $hay = (string) substr(strrchr($from, '@') ?: '', 1);
            break;
        case 'subject':
            $hay = $subject;
            break;
        case 'body':
            $hay = $subject . "\n" . (string) ($msg['body'] ?? '');
            break;
        case 'header':
            $h = flow_inkorg_header((array) ($msg['headers'] ?? []), (string) ($c['header'] ?? ''));
            if ($op === 'exists') {
                return $h !== null && trim($h) !== '';
            }
            if ($h === null) {
                return false;
            }
            $hay = $h;
            break;
        default:
            return false;
    }
    switch ($op) {
        case 'contains':
            return $val !== '' && mb_stripos($hay, $val) !== false;
        case 'equals':
            if (($c['field'] ?? '') === 'domain') {
                $v = strtolower(ltrim($val, '@'));
                return $hay === $v || str_ends_with($hay, '.' . $v);
            }
            return mb_strtolower(trim($hay)) === mb_strtolower(trim($val));
        case 'regex':
            return @preg_match($val, $hay) === 1;
        case 'in_list':
        case 'not_in_list':
            $hit = false;
            foreach (flow_inkorg_list_entries($val) as $e) {
                if (flow_inkorg_entry_hits($hay, $e) > 0) {
                    $hit = true;
                    break;
                }
            }
            return $op === 'not_in_list' ? !$hit : $hit;
        case 'dominant':
            $p = flow_inkorg_word_list($val);
            if (count($p) < 4) {
                return false;
            }
            $count = function (string $listId) use ($hay): int {
                $n = 0;
                foreach (flow_inkorg_list_entries($listId) as $e) {
                    $n += flow_inkorg_entry_hits($hay, $e);
                }
                return $n;
            };
            $a = $count($p[0]);
            $b = $count($p[1]);
            return $a >= (int) $p[2] && $a >= (float) $p[3] * max(1, $b);
        case 'exists':
            return trim($hay) !== '';
    }
    return false;
}

function flow_inkorg_rule_matches(array $rule, array $msg): bool
{
    $rule = flow_inkorg_rule_normalize($rule);
    if (empty($rule['enabled']) || !$rule['conditions']) {
        return false;
    }
    $any = $rule['match'] === 'any';
    foreach ($rule['conditions'] as $c) {
        $ok = flow_inkorg_cond_matches((array) $c, $msg);
        if ($any && $ok) {
            return true;
        }
        if (!$any && !$ok) {
            return false;
        }
    }
    return !$any;
}
// ---------- klassning ----------
