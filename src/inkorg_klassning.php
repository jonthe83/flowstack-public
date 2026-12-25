<?php

declare(strict_types=1);

require_once __DIR__ . '/test_lead_address.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';

/**
 * Klassning av nya mejl (Sam): skräp och information till Historik,
 * köpintention via befintlig offert, resten i Inkorgen.
 * Nyhetsbrev utan modellklass, köpta leads och privatkund som hamnat i Information.
 * inkorg.reclassify flyttar öppna och nyligen stängda. Inget nytt utskicksspår.
 */

function flow_inkorg_list_scope(): string
{
    $raw = mb_strtolower(trim((string) ($_GET['scope'] ?? '')));

    // mina och egna är den inloggades ärenden. alla, allas och tomt är hela boxen.
    return $raw === 'egna' || $raw === 'mina' ? 'egna' : 'allas';
}

/**
 * Köerna i trådlistan. Mina är trådar tilldelade den inloggade personen
 * (flow_egna_me_id, samma person som Påminnelser och Ordrar).
 *
 * @return list<string>
 */
function flow_inkorg_queue_ids(): array
{
    return ['mina', 'otilldelade', 'oppna', 'parkerade', 'stangda'];
}

function flow_inkorg_queue(): string
{
    $raw = mb_strtolower(trim((string) ($_GET['ko'] ?? '')));

    return in_array($raw, flow_inkorg_queue_ids(), true) ? $raw : '';
}

/** Öppen, parkerad (väntar på leverantör) eller stängd. Raderade räknas som stängda. */
function flow_inkorg_queue_ok(array $t, string $ko): bool
{
    if ($ko === '') {
        return true;
    }
    $face = function_exists('flow_inkorg_status_face')
        ? flow_inkorg_status_face((string) ($t['status'] ?? 'open'))
        : 'open';
    $assignee = trim((string) ($t['assignee'] ?? ''));
    $me = function_exists('flow_egna_me_id') ? flow_egna_me_id() : '';
    $deleted = !empty($t['deleted']);

    return match ($ko) {
        'mina' => !$deleted && $face === 'open' && $me !== '' && flow_inkorg_same_person($assignee, $me),
        'otilldelade' => !$deleted && $face === 'open' && $assignee === '',
        'oppna' => !$deleted && $face === 'open',
        'parkerade' => !$deleted && $face === 'parked',
        'stangda' => ($deleted || $face === 'closed') && !flow_inkorg_is_junk($t),
        default => true,
    };
}

/**
 * @param list<array<string, mixed>> $rows
 * @return array<string, int>
 */
function flow_inkorg_queue_counts(array $rows): array
{
    $out = array_fill_keys(flow_inkorg_queue_ids(), 0);
    foreach ($rows as $t) {
        if (!is_array($t)) {
            continue;
        }
        foreach (flow_inkorg_queue_ids() as $ko) {
            if (flow_inkorg_queue_ok($t, $ko)) {
                $out[$ko]++;
            }
        }
    }

    return $out;
}

/** Produktfiltret i listan. Elbilsladdare lagras som laddbox. */
function flow_inkorg_produkt_filter(): string
{
    $raw = mb_strtolower(trim((string) ($_GET['produkt'] ?? '')));

    return match ($raw) {
        'sol' => 'sol',
        'batteri' => 'batteri',
        'laddbox', 'elbilsladdare' => 'laddbox',
        default => '',
    };
}

function flow_inkorg_offer_ok(array $t, string $offer): bool
{
    if ($offer === '') {
        return true;
    }
    $got = function_exists('flow_inkorg_stored_offer') ? flow_inkorg_stored_offer($t) : (string) ($t['offer'] ?? '');

    return $got === $offer;
}

/** @return list<array<string, mixed>> */
function flow_inkorg_folder_views(): array
{
    $row = static function (string $id, string $name, string $folder): array {
        return [
            'id' => $id,
            'name' => $name,
            'menu' => true,
            'company' => '',
            'filter' => ['folder' => $folder],
        ];
    };

    return [
        $row('v-inkorg', 'Inkorg', 'inkorg'),
        $row('v-service', 'Service', 'service'),
        $row('v-information', 'Information', 'information'),
        $row('v-alla', 'Alla', 'alla'),
        $row('v-historik', 'Historik', 'historik'),
    ];
}

/** @return array<string, mixed>|null */
function flow_inkorg_folder_by_id(string $id): ?array
{
    foreach (flow_inkorg_folder_views() as $view) {
        if ((string) ($view['id'] ?? '') === $id) {
            return $view;
        }
    }

    return null;
}

/**
 * Bara Egna-filtret. flow_who_me_person() rörs inte. Personen är den inloggades e-postadress i personregistret, annars ingen.
 */
function flow_egna_person(): ?array
{
    $person = function_exists('flow_who_me_person') ? flow_who_me_person() : null;

    return is_array($person) && trim((string) ($person['id'] ?? '')) !== '' ? $person : null;
}

function flow_egna_me_id(): string
{
    $person = flow_egna_person();

    return is_array($person) ? trim((string) ($person['id'] ?? '')) : '';
}

/** @param list<array<string, mixed>> $menu @return list<array<string, mixed>> */
function flow_inkorg_fast_scope_menu(string $scope): array
{
    $menu = flow_inkorg_folder_views();
    if ($scope !== 'egna') {
        return $menu;
    }
    $me = flow_egna_me_id();
    if ($me === '') {
        // Okänd person: Egna visar samma vyer och tal som Alla.
        return $menu;
    }
    foreach ($menu as $i => $view) {
        $filter = (array) ($view['filter'] ?? []);
        $filter['assignee'] = 'me';
        $menu[$i]['filter'] = $filter;
    }

    return $menu;
}

/** Egna utan känd person faller tillbaka på Alla. Samma person som json-vägens Egna-filter. */
function flow_inkorg_egna_fallback(): bool
{
    return flow_inkorg_list_scope() === 'egna' && flow_egna_me_id() === '';
}

/** Personen som Egna och räknarna filtrerar på: flow_egna_me_id() under Egna, annars inloggningen. */
function flow_inkorg_scope_me_id(): string
{
    if (flow_inkorg_list_scope() === 'egna') {
        return flow_egna_me_id();
    }

    return function_exists('flow_inkorg_me_id') ? flow_inkorg_me_id() : '';
}

function flow_inkorg_same_person(string $a, string $b): bool
{
    $a = trim($a);
    $b = trim($b);
    if ($a === '' || $b === '') {
        return false;
    }
    if (strcasecmp($a, $b) === 0) {
        return true;
    }
    $ca = preg_replace('/\s+/u', '', $a) ?? $a;
    $cb = preg_replace('/\s+/u', '', $b) ?? $b;

    return strcasecmp($ca, $cb) === 0;
}

/** Bolag för produktägaren: ärendets bolag, annars den öppna boxen. */
function flow_inkorg_case_company(array $t): string
{
    $company = mb_strtolower(trim((string) ($t['company'] ?? '')));
    if ($company === 'branch') {
        $company = 'branch';
    }
    if (in_array($company, flow_company_scan_ids(), true)) {
        return $company;
    }
    $box = function_exists('flow_inkorg_box') ? flow_inkorg_box() : '';
    if ($box === 'branch') {
        $box = 'branch';
    }

    return in_array($box, flow_company_scan_ids(), true) ? $box : flow_company_fallback();
}

/**
 * Produkter personen äger i bolaget, via flow_lead_quote_owner_name / flow_lead_owner.
 * Vem som äger vilken produkt ges av kundens ansvarsmatris (flow_lead_quote_owner_name), inte av den här koden.
 *
 * @return list<string>
 */
function flow_inkorg_person_offers(string $personId, string $company): array
{
    $personId = trim($personId);
    if ($personId === '' || !function_exists('flow_lead_quote_owner_name')) {
        return [];
    }
    $company = mb_strtolower(trim($company));
    if ($company === 'branch') {
        $company = 'branch';
    }
    $company = flow_company_pick($company);
    $offers = [];
    foreach (['sol', 'batteri', 'laddbox'] as $offer) {
        $name = (string) flow_lead_quote_owner_name($offer, $company);
        $id = '';
        if ($company !== 'branch' && function_exists('flow_lead_owner')) {
            $id = (string) (flow_lead_owner($offer, $company)[0] ?? '');
        }
        if (flow_inkorg_same_person($personId, $name) || ($id !== '' && flow_inkorg_same_person($personId, $id))) {
            $offers[] = $offer;
        }
    }
    // Ansvarsmatrisen kan peka sol på en annan person. Inkorgens egna-vy räknar samma produkt
    // för sol-personen i kundens katalog, utan att flytta offertägaren.
    $solPerson = function_exists('flow_gp_catalog_sol_person') ? flow_gp_catalog_sol_person($company) : '';
    if ($solPerson !== '' && flow_inkorg_same_person($personId, $solPerson) && !in_array('sol', $offers, true)) {
        $offers[] = 'sol';
    }

    return $offers;
}

/**
 * Sparad produkt från klassningen: offer, case_class.primary_product, product, sedan tagg eller jobb.
 * Första mejlet räknas när senaste svaret saknar etikett. Ingen ämnesrad och ingen brödtext.
 *
 * @param list<string> $candidates
 */
function flow_inkorg_stored_offer_push(array &$candidates, array $bag, bool $labelsOnly): void
{
    $labels = is_array($bag['labels'] ?? null) ? $bag['labels'] : [];
    $case = is_array($bag['case_class'] ?? null) ? $bag['case_class'] : [];
    if ($case === [] && is_array($labels['case_class'] ?? null)) {
        $case = $labels['case_class'];
    }
    if ($labelsOnly) {
        foreach ([
            (string) ($labels['offer'] ?? ''),
            (string) ($bag['offer'] ?? ''),
            (string) ($case['primary_product'] ?? ''),
            (string) ($labels['product'] ?? ''),
            (string) ($bag['product'] ?? ''),
        ] as $raw) {
            $candidates[] = $raw;
        }

        return;
    }
    foreach ((array) ($bag['tags'] ?? []) as $tag) {
        $candidates[] = (string) $tag;
    }
    foreach ((array) ($bag['jobs'] ?? []) as $job) {
        if (is_array($job)) {
            $candidates[] = (string) ($job['product'] ?? $job['offer'] ?? '');
        } else {
            $candidates[] = (string) $job;
        }
    }
}

/** @return list<array<string, mixed>> */
function flow_inkorg_stored_offer_bags(array $t): array
{
    $bags = [$t];
    foreach (['first', 'last'] as $key) {
        if (is_array($t[$key] ?? null)) {
            $bags[] = $t[$key];
        }
    }
    foreach ((array) ($t['messages'] ?? []) as $msg) {
        if (is_array($msg)) {
            $bags[] = $msg;
        }
    }

    return $bags;
}

/** Känd produkt på ett mejl. Tomt när etiketten saknas. Ingen brödtext. */
function flow_inkorg_message_known_offer(array $msg): string
{
    $candidates = [];
    flow_inkorg_stored_offer_push($candidates, $msg, true);
    if (!function_exists('flow_inkorg_product_token')) {
        return '';
    }
    foreach ($candidates as $raw) {
        $raw = trim((string) $raw);
        if ($raw === '' || mb_strlen($raw) > 80) {
            continue;
        }
        $token = flow_inkorg_product_token($raw);
        if (in_array($token, ['sol', 'batteri', 'laddbox'], true)) {
            return $token;
        }
    }

    return '';
}

/** Äldst först. Listan har ofta bara first och last. Ingen extra SQL. */
function flow_inkorg_thread_messages_oldest(array $t): array
{
    $msgs = [];
    foreach ((array) ($t['messages'] ?? []) as $message) {
        if (is_array($message)) {
            $msgs[] = $message;
        }
    }
    if ($msgs === []) {
        if (is_array($t['first'] ?? null)) {
            $msgs[] = $t['first'];
        }
        $last = $t['last'] ?? null;
        if (is_array($last)) {
            $same = $msgs !== [] && (string) ($msgs[0]['id'] ?? '') !== '' && (string) ($msgs[0]['id'] ?? '') === (string) ($last['id'] ?? '');
            if (!$same) {
                $msgs[] = $last;
            }
        }
    }
    usort($msgs, static function (array $a, array $b): int {
        return strcmp((string) ($a['received_at'] ?? ''), (string) ($b['received_at'] ?? ''));
    });

    return $msgs;
}

/** Omtago-webhook. Källan omtago eller id omc*. */
function flow_inkorg_message_is_omtago(array $msg): bool
{
    if ((string) ($msg['source'] ?? '') === 'omtago' || (string) ($msg['lead_source'] ?? '') === 'omtago') {
        return true;
    }
    $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
    if ((string) ($labels['source'] ?? '') === 'omtago') {
        return true;
    }
    foreach (['thread_id', 'id'] as $key) {
        if (str_starts_with((string) ($msg[$key] ?? ''), 'omc')) {
            return true;
        }
    }

    return false;
}

/** Formulär: kuvertet är bytt, eller källan är ett formulär. */
function flow_inkorg_message_is_form(array $msg): bool
{
    if (trim((string) ($msg['envelope_from'] ?? '')) !== '') {
        return true;
    }
    $src = mb_strtolower(trim((string) ($msg['source'] ?? '')));

    return in_array($src, ['form', 'formulär', 'formular', 'wix', 'kalkyl'], true);
}

/** Första riktiga leadet: Omtago eller formulär. Ett senare säljmejl räknas inte. */
function flow_inkorg_message_is_real_lead(array $msg): bool
{
    return flow_inkorg_message_is_omtago($msg) || flow_inkorg_message_is_form($msg);
}

/**
 * Tomt mejl från Hitta-Solceller eller Drip.
 * Ett mejl med brödtext är kundens lead, även från de avsändarna.
 */
function flow_inkorg_message_is_empty_seller(array $msg): bool
{
    if (trim((string) ($msg['body'] ?? '')) !== '' || trim((string) ($msg['body_text'] ?? '')) !== '') {
        return false;
    }
    $blob = mb_strtolower(trim(
        (string) ($msg['from'] ?? '') . ' '
        . (string) ($msg['from_name'] ?? '') . ' '
        . (string) ($msg['subject'] ?? '')
    ));

    return preg_match('/hitta[\s-]?solceller|\bdrip\b|getdrip\.com/u', $blob) === 1;
}

/** @return array<string, mixed> */
function flow_inkorg_first_real_lead(array $t): array
{
    foreach (flow_inkorg_thread_messages_oldest($t) as $message) {
        if (flow_inkorg_message_is_real_lead($message)) {
            return $message;
        }
    }

    return [];
}

/** Senaste mejlet i tiden. Listans last används bara när tråden saknar mejl. */
function flow_inkorg_latest_message(array $t): array
{
    $oldest = flow_inkorg_thread_messages_oldest($t);
    if ($oldest !== []) {
        return $oldest[array_key_last($oldest)];
    }
    if (is_array($t['last'] ?? null)) {
        return $t['last'];
    }

    return [];
}

/**
 * Första Omtago- eller formulärleadet, när det senaste mejlet är ett tomt
 * Hitta-Solceller- eller Drip-mejl. Annars tomt, och senaste mejlet gäller.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_lead_over_empty_seller(array $t): array
{
    $latest = flow_inkorg_latest_message($t);
    if ($latest === [] || !flow_inkorg_message_is_empty_seller($latest)) {
        return [];
    }
    $lead = flow_inkorg_first_real_lead($t);
    if ($lead === []) {
        return [];
    }
    $leadId = (string) ($lead['id'] ?? '');
    $lateId = (string) ($latest['id'] ?? '');
    if ($leadId !== '' && $leadId === $lateId) {
        return [];
    }

    return $lead;
}

/**
 * Produkt i offertkön, en fråga per anrop. Skriver inget och skapar ingen tabell.
 * Okänd produkt blir tom.
 *
 * @return array<string, string>
 */
function flow_inkorg_queue_offer_map(): array
{
    if (isset($GLOBALS['_FLOW_INKORG_QUEUE_OFFERS']) && is_array($GLOBALS['_FLOW_INKORG_QUEUE_OFFERS'])) {
        return $GLOBALS['_FLOW_INKORG_QUEUE_OFFERS'];
    }
    $map = [];
    $backend = function_exists('flow_quote_queue_backend') ? flow_quote_queue_backend() : 'json';
    if ($backend === 'sql' && function_exists('flow_data_pdo')) {
        try {
            $pdo = flow_data_pdo();
        } catch (Throwable) {
            $pdo = null;
        }
        if ($pdo instanceof PDO) {
            try {
                if (!function_exists('flow_quote_repo')) {
                    require_once __DIR__ . '/quotes/QuoteRepository.php';
                }
                $repo = flow_quote_repo($pdo);
                // selectOfferMapRows hör till offertkön och finns inte här. Öppna rader
                // läses via den befintliga kartan, utan ny SQL.
                if (!method_exists($repo, 'selectOfferMapRows')) {
                    if (function_exists('flow_quote_outbox_load_map')) {
                        foreach (flow_quote_outbox_load_map() as $tid => $row) {
                            if (!is_string($tid) || !is_array($row)) {
                                continue;
                            }
                            $product = trim((string) ($row['product'] ?? ''));
                            if ($product !== '' && !str_contains($tid, '@')) {
                                $map[$tid] = $product;
                            }
                        }
                    }
                    $GLOBALS['_FLOW_INKORG_QUEUE_OFFERS'] = $map;

                    return $map;
                }
                $rows = $repo->selectOfferMapRows();
                $rank = ['waiting' => 0, 'sending' => 0, 'pending' => 1, 'retry' => 2, 'sent' => 3, 'skipped' => 4];
                $best = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $tid = trim((string) ($row['thread_id'] ?? ''));
                    $product = trim((string) ($row['product'] ?? ''));
                    if ($tid === '' || $product === '' || str_contains($tid, '@')) {
                        continue;
                    }
                    $score = $rank[(string) ($row['status'] ?? '')] ?? 9;
                    $at = (int) ($row['queued_at'] ?? 0);
                    $prev = $best[$tid] ?? null;
                    if (!is_array($prev) || $score < (int) $prev['score'] || ($score === (int) $prev['score'] && $at >= (int) $prev['at'])) {
                        $best[$tid] = ['score' => $score, 'at' => $at, 'product' => $product];
                    }
                }
                foreach ($best as $tid => $row) {
                    $map[$tid] = (string) $row['product'];
                }
                $GLOBALS['_FLOW_INKORG_QUEUE_OFFERS'] = $map;

                return $map;
            } catch (Throwable) {
                return [];
            }
        }
    }
    $GLOBALS['_FLOW_INKORG_QUEUE_OFFERS'] = $map;

    return $map;
}

function flow_inkorg_queue_offer(string $tid): string
{
    $tid = trim($tid);
    if ($tid === '' || str_contains($tid, '@')) {
        return '';
    }
    $raw = trim((string) (flow_inkorg_queue_offer_map()[$tid] ?? ''));
    if ($raw === '' || !function_exists('flow_inkorg_product_token')) {
        return '';
    }
    $token = flow_inkorg_product_token($raw);

    return in_array($token, ['sol', 'batteri', 'laddbox'], true) ? $token : '';
}

function flow_inkorg_stored_offer(array $t): string
{
    $lead = flow_inkorg_lead_over_empty_seller($t);
    if ($lead !== []) {
        $fromLead = flow_inkorg_message_known_offer($lead);
        if ($fromLead !== '') {
            return $fromLead;
        }
    }
    $candidates = [];
    $bags = flow_inkorg_stored_offer_bags($t);
    foreach ($bags as $bag) {
        flow_inkorg_stored_offer_push($candidates, $bag, true);
    }
    foreach ($bags as $bag) {
        flow_inkorg_stored_offer_push($candidates, $bag, false);
    }
    if (!function_exists('flow_inkorg_product_token')) {
        return '';
    }
    foreach ($candidates as $raw) {
        $raw = trim($raw);
        if ($raw === '' || mb_strlen($raw) > 80) {
            continue;
        }
        $token = flow_inkorg_product_token($raw);
        if (in_array($token, ['sol', 'batteri', 'laddbox'], true)) {
            return $token;
        }
    }
    $queued = flow_inkorg_queue_offer((string) ($t['id'] ?? ''));

    return $queued;
}

/**
 * Grok-raden. Första Omtago- eller formulärleadet vinner över ett senare tomt
 * mejl från Hitta-Solceller eller Drip. Annars senaste mejlet, som tidigare.
 */
function flow_inkorg_grok_line(array $t): string
{
    $lead = flow_inkorg_lead_over_empty_seller($t);
    $prefer = $lead !== [];
    $msg = $prefer ? $lead : flow_inkorg_latest_message($t);
    $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
    if (!$prefer && $labels === [] && is_array($t['labels'] ?? null)) {
        $labels = $t['labels'];
    }
    $case = is_array($labels['case_class'] ?? null) ? $labels['case_class'] : [];
    if ($case === [] && !$prefer && is_array($t['case_class'] ?? null)) {
        $case = $t['case_class'];
    }
    $line = trim((string) ($case['label'] ?? ''));
    if ($line !== '') {
        return $line;
    }
    $reason = trim((string) ($labels['reason'] ?? ''));
    if ($reason === ''
        || str_starts_with($reason, 'Ändrad av ')
        || str_starts_with($reason, 'Klassad av ')
        || str_starts_with($reason, 'Behöver granskas')) {
        return '';
    }

    return $reason;
}

/** Diskret rad överst i Inkorgen när kunden saknar Grok-nyckel. Länken till Integrationer visas bara för admin. Tom sträng när Grok är anslutet. */
function flow_inkorg_grok_banner_html(): string
{
    try {
        if (!function_exists('flow_inkorg_llm_config') || flow_inkorg_llm_config() !== null) {
            return '';
        }
    } catch (Throwable) {
        return '';
    }
    $link = function_exists('flow_is_admin') && flow_is_admin()
        ? ' <a href="' . e(flow_url('index.php?p=installningar#integrationer')) . '">Anslut under Inställningar → Integrationer</a>'
        : '';

    return '<div class="ix-banner" role="status">Grok ej ansluten – mejl klassas med regler.' . $link . '</div>';
}

/**
 * Etiketten framför klassningsraden: «Grok» bara när modellen faktiskt klassade (labels.source llm), annars «Regel»
 * (förkontroll, avsändarregel, manuell). Samma mejl som flow_inkorg_grok_line() väljer.
 */
function flow_inkorg_grok_label(array $t): string
{
    $lead = flow_inkorg_lead_over_empty_seller($t);
    $msg = $lead !== [] ? $lead : flow_inkorg_latest_message($t);
    $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
    if ($lead === [] && $labels === [] && is_array($t['labels'] ?? null)) {
        $labels = $t['labels'];
    }

    return in_array((string) ($labels['source'] ?? ''), ['llm', 'grok'], true) ? 'Grok' : 'Regel';
}

/**
 * Kort sammanfattning av kundens fråga. labels.question via flow_follow_summary()
 * när den finns, annars Grok-raden (klassning eller orsak).
 *
 * @param array<string, mixed> $msg
 * @param array<string, mixed> $thread
 */
function flow_inkorg_question_summary(array $msg, array $thread = []): string
{
    $labels = is_array($msg['labels'] ?? null) ? $msg['labels'] : [];
    if (trim((string) ($labels['question'] ?? '')) === '' && $thread !== []) {
        if (!isset($thread['messages']) && !isset($thread['first']) && function_exists('flow_auto_thread_by_id')) {
            $id = trim((string) ($thread['id'] ?? ''));
            $full = $id !== '' ? flow_auto_thread_by_id($id) : null;
            if (is_array($full) && (isset($full['messages']) || isset($full['first']))) {
                $thread = $full;
            }
        }
        $lead = function_exists('flow_inkorg_lead_over_empty_seller') ? flow_inkorg_lead_over_empty_seller($thread) : [];
        $leadLabels = is_array($lead) && is_array($lead['labels'] ?? null) ? $lead['labels'] : [];
        if ($lead !== [] && trim((string) ($leadLabels['question'] ?? '')) !== '') {
            $msg = $lead;
            $labels = $leadLabels;
        } elseif (function_exists('flow_inkorg_latest_message')) {
            $latest = flow_inkorg_latest_message($thread);
            $latestLabels = is_array($latest) && is_array($latest['labels'] ?? null) ? $latest['labels'] : [];
            if (trim((string) ($latestLabels['question'] ?? '')) !== '') {
                $msg = $latest;
                $labels = $latestLabels;
            }
        }
    }
    if (trim((string) ($labels['question'] ?? '')) !== '' && function_exists('flow_follow_summary')) {
        $sum = flow_follow_summary($msg);
        if ($sum !== '' && $sum !== 'svar') {
            return $sum;
        }
    }
    if ($thread !== []) {
        return flow_inkorg_grok_line($thread);
    }
    $reason = trim((string) ($labels['reason'] ?? ''));
    if ($reason === ''
        || str_starts_with($reason, 'Ändrad av ')
        || str_starts_with($reason, 'Klassad av ')
        || str_starts_with($reason, 'Behöver granskas')) {
        return '';
    }

    return mb_strlen($reason) > 80 ? rtrim(mb_substr($reason, 0, 77)) . '…' : $reason;
}

/**
 * Anteckning när en påminnelse skapas från inkorgen. Frågan först.
 * $rest är via-rad, mail-rad eller annan text som inte är offertstatus.
 * En anteckning som redan finns skrivs inte om.
 */
function flow_inkorg_reminder_seed_note(array $msg, array $thread = [], string $rest = ''): string
{
    $ask = flow_inkorg_question_summary($msg, $thread);
    $rest = trim($rest);
    if ($ask === '') {
        return $rest;
    }
    if ($rest === '' || str_starts_with($rest, $ask)) {
        return $rest === '' ? $ask : $rest;
    }

    return $ask . "\n" . $rest;
}

function flow_inkorg_reminder_status_line(string $line): bool
{
    return str_starts_with($line, 'Offertkö')
        || str_starts_with($line, 'Offert skickades inte')
        || str_starts_with($line, 'Offerten låg kvar')
        || str_starts_with($line, 'Ingen offert skickad')
        || str_starts_with($line, 'skickande av offert har stoppats')
        || preg_match('/^Offert skickad(?!es)/u', $line) === 1;
}

/** Sant när texten bara är offert- eller köstatus (och eventuella mail:-rader). */
function flow_inkorg_reminder_is_status_text(string $text): bool
{
    $text = trim($text);
    if ($text === '') {
        return false;
    }
    $any = false;
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim((string) $line);
        if ($line === '' || str_starts_with($line, 'mail:')) {
            continue;
        }
        $any = true;
        if (!flow_inkorg_reminder_status_line($line)) {
            return false;
        }
    }

    return $any;
}

/** Förslag och annan text som inte är offertstatus. mail:-rader lämnas till den som lägger dem. */
function flow_inkorg_reminder_keep_text(string $text): string
{
    $kept = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim((string) $line);
        if ($line === '' || str_starts_with($line, 'mail:') || flow_inkorg_reminder_status_line($line)) {
            continue;
        }
        $kept[] = $line;
    }

    return implode("\n", $kept);
}

/**
 * Mejlet en no_auto-påminnelse ska använda. Ett senare tomt säljmejl lämnas.
 * Produkten fylls från tråden eller kön när mejlet saknar den.
 * Misslyckad klassning på det mejlet lämnas orörd.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
function flow_inkorg_no_auto_reminder_message(array $thread, array $msg): array
{
    $face = $msg;
    $lead = flow_inkorg_first_real_lead($thread);
    if ($lead !== [] && flow_inkorg_message_is_empty_seller($msg)) {
        $face = $lead;
    }
    $labels = is_array($face['labels'] ?? null) ? $face['labels'] : [];
    $failed = function_exists('flow_auto_classify_failed') && flow_auto_classify_failed($labels);
    $offer = flow_inkorg_message_known_offer($face);
    if ($offer === '' && !$failed) {
        $offer = flow_inkorg_stored_offer($thread);
    }
    if ($offer !== '' && !$failed && flow_inkorg_message_known_offer($face) === '') {
        $labels['offer'] = $offer;
        $face['labels'] = $labels;
    }

    return $face;
}

function flow_inkorg_list_offer_label(string $offer): string
{
    return ['sol' => 'Sol', 'batteri' => 'Batteri', 'laddbox' => 'Elbilsladdare'][$offer] ?? '';
}

function flow_inkorg_assignee_ok(array $t, string $as): bool
{
    if ($as === '') {
        return true;
    }
    $scopeEgna = function_exists('flow_inkorg_list_scope') && flow_inkorg_list_scope() === 'egna';
    if ($scopeEgna) {
        $person = flow_egna_person();
        $me = is_array($person) ? (string) ($person['id'] ?? '') : '';
    } else {
        $me = function_exists('flow_who_me_person') ? (string) ((flow_who_me_person() ?? [])['id'] ?? '') : '';
    }
    $cur = (string) ($t['assignee'] ?? '');
    if ($as === 'none') {
        return $cur === '';
    }
    if ($as === 'me') {
        // Tilldelat mig, plus otilldelat bara när produkten är min.
        if ($me === '') {
            return false;
        }
        if ($cur !== '') {
            return flow_inkorg_same_person($cur, $me);
        }
        $offer = flow_inkorg_stored_offer($t);
        if ($offer === '') {
            return false;
        }

        return in_array($offer, flow_inkorg_person_offers($me, flow_inkorg_case_company($t)), true);
    }
    if ($as === 'others') {
        return $cur !== '' && ($me === '' || !flow_inkorg_same_person($cur, $me));
    }

    return flow_inkorg_same_person($cur, $as);
}

function flow_inkorg_in_historik(array $t): bool
{
    if (!empty($t['deleted'])) {
        return true;
    }
    // Öppen lagrad status är inte Historik, även utan ny klassning eller vid gammal import.
    if ((string) ($t['status'] ?? '') === 'open') {
        return false;
    }
    $status = function_exists('flow_inkorg_thread_status') ? flow_inkorg_thread_status($t) : (string) ($t['status'] ?? '');

    return $status === 'closed';
}

function flow_inkorg_folder_thread(array $t, string $folder): bool
{
    // Historik är stängd eller raderad. Partnerklassning hör inte hit och får inte köras per rad.
    if ($folder === 'historik') {
        return flow_inkorg_in_historik($t) && !flow_inkorg_is_junk($t);
    }
    $type = trim((string) ($t['labels']['type'] ?? ''));
    $tags = array_map('strval', (array) ($t['tags'] ?? []));
    $backorder = in_array('restnoterad', $tags, true);
    $manual = array_map('strval', (array) ($t['manual_tags'] ?? []));
    $hist = flow_inkorg_in_historik($t);
    if ($hist || !empty($t['deleted'])) {
        return false;
    }
    // Listan använder sparad klass. Hela tråden läses bara vid omklassning och ett enskilt ärende.
    $face = flow_inkorg_klassning_stored_message($t);
    // Sparad typ Information eller Service lämnar Inkorgen även när avsändaren är en person eller svaret har Sv:.
    // En kund med order, installation eller påminnelse stannar. Den kontrollen bygger orderkartan en gång.
    $typedAway = in_array($type, ['Information', 'Service'], true);
    if ($typedAway && !$backorder && flow_inkorg_klassning_purchase_sender($face)) {
        $typedAway = false;
    }
    $information = !$backorder && ($typedAway || flow_inkorg_klassning_quiet_information($face));
    $service = in_array('service', $manual, true) && !$information;
    if ($folder === 'information') {
        return $information;
    }
    if ($folder === 'service') {
        return $service;
    }
    if ($folder === 'alla') {
        return true;
    }
    if ($folder === 'inkorg') {
        if ($type === 'Skräp' || $information || $service) {
            return false;
        }

        // Saknad klass (tom typ) är Inkorg.
        return true;
    }

    return false;
}

/** Samma mejl klassas flera gånger i mappfiltret. Nyckeln följer fälten som styr svaret. */
function flow_inkorg_klassning_msg_key(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $body = (string) ($msg['body'] ?? '');
    $text = (string) ($msg['body_text'] ?? '');

    return (string) ($msg['id'] ?? '')
        . "\x1e" . (string) ($msg['from'] ?? '')
        . "\x1e" . (string) ($msg['from_name'] ?? '')
        . "\x1e" . (string) ($msg['subject'] ?? '')
        . "\x1e" . (string) ($labels['type'] ?? '')
        . "\x1e" . (string) ($labels['intent'] ?? '')
        . "\x1e" . (string) ($labels['confidence'] ?? '')
        . "\x1e" . (string) ($labels['offer'] ?? '')
        . "\x1e" . (string) ($msg['in_reply_to'] ?? '')
        . "\x1e" . (string) ($msg['envelope_from'] ?? '')
        . "\x1e" . (string) ($msg['source'] ?? '')
        . "\x1e" . (string) ($msg['thread_id'] ?? '')
        . "\x1e" . ($body === '' ? '0' : hash('md5', $body))
        . "\x1e" . ($text === '' ? '0' : hash('md5', $text));
}

function flow_inkorg_klassning_cached(string $bucket, array $msg, callable $body): bool
{
    $key = flow_inkorg_klassning_msg_key($msg);
    if (isset($GLOBALS['_FLOW_KLASSNING_MEMO'][$bucket][$key])) {
        return (bool) $GLOBALS['_FLOW_KLASSNING_MEMO'][$bucket][$key];
    }
    $value = (bool) $body($msg);
    $GLOBALS['_FLOW_KLASSNING_MEMO'][$bucket][$key] = $value;

    return $value;
}

function flow_inkorg_klassning_backorder(array $msg): bool
{
    return flow_inkorg_klassning_cached('back', $msg, flow_inkorg_klassning_backorder_body(...));
}

function flow_inkorg_klassning_backorder_body(array $msg): bool
{
    $text = function_exists('flow_inkorg_message_blob') ? flow_inkorg_message_blob($msg) : mb_strtolower((string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? ''));

    return preg_match('/restnot|ej\s+i\s+lager|inte\s+i\s+lager|slut\s+i\s+lager|out of stock|backorder/iu', $text) === 1;
}

function flow_inkorg_klassning_personal_domain(string $email): bool
{
    $email = mb_strtolower(trim($email));
    $at = strrpos($email, '@');
    if ($at === false) {
        return false;
    }
    $host = substr($email, $at + 1);

    return in_array($host, [
        'gmail.com', 'googlemail.com', 'hotmail.com', 'outlook.com', 'live.com', 'live.se',
        'icloud.com', 'me.com', 'yahoo.com', 'yahoo.se', 'telia.com', 'bredband.net',
        'msn.com', 'proton.me', 'protonmail.com',
    ], true);
}

/** Leverantörsmejl som inte kräver åtgärd. Kundsvar och restnoterat stannar i Inkorgen. */
function flow_inkorg_klassning_partner_info(array $msg): bool
{
    $GLOBALS['_FLOW_PARTNER_INFO_CALLS'] = (int) ($GLOBALS['_FLOW_PARTNER_INFO_CALLS'] ?? 0) + 1;

    return flow_inkorg_klassning_cached('pi', $msg, flow_inkorg_klassning_partner_info_body(...));
}

function flow_inkorg_klassning_partner_info_body(array $msg): bool
{
    if (flow_inkorg_klassning_backorder($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_supplier_quiet($msg)) {
        return true;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    $intent = (string) ($labels['intent'] ?? '');
    if (in_array($type, ['Ny lead', 'Support', 'Service', 'Kräver åtgärd från oss', 'Order', 'Bokning/ombokning', 'Skräp'], true)) {
        return false;
    }
    if (in_array($intent, ['kop', 'support', 'skrap'], true)) {
        return false;
    }
    if (flow_inkorg_klassning_customer_mail($msg) && !flow_inkorg_klassning_lead_sender($msg)) {
        return false;
    }
    $order = function_exists('flow_inkorg_order_confirmation') ? flow_inkorg_order_confirmation($msg) : ['confirm' => false];
    $fortnox = function_exists('flow_inkorg_is_fortnox_system') && flow_inkorg_is_fortnox_system($msg);
    $sure = (int) ($labels['confidence'] ?? 0) >= (function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70) || $fortnox || !empty($order['confirm']);
    if (!$sure) {
        return false;
    }
    if ($fortnox || !empty($order['confirm'])) {
        return true;
    }
    if ($type !== 'Information' && $intent !== 'information') {
        return false;
    }
    if (flow_inkorg_klassning_personal_domain((string) ($msg['from'] ?? ''))) {
        return false;
    }
    if (trim((string) ($msg['in_reply_to'] ?? '')) !== '') {
        return false;
    }
    if (preg_match('/^\s*(re|sv)\s*:/iu', (string) ($msg['subject'] ?? '')) === 1) {
        return false;
    }
    if (trim((string) ($msg['envelope_from'] ?? '')) !== '') {
        return false;
    }

    return true;
}

function flow_inkorg_klassning_label_type(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $type = (string) ($labels['type'] ?? '');

    return function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new($type) : $type;
}

/** @return array<string, mixed> */
function flow_inkorg_klassning_case_bag(array $msg): array
{
    $labels = (array) ($msg['labels'] ?? []);
    if (is_array($labels['case_class'] ?? null) && $labels['case_class'] !== []) {
        return $labels['case_class'];
    }

    return is_array($msg['case_class'] ?? null) ? $msg['case_class'] : [];
}

/**
 * Grok sa Information: typen, avsikten, eller case_class när «Grok bestämmer» är av.
 * En redan satt åtgärdstyp (Ny lead, Support, Service) vinner.
 */
function flow_inkorg_klassning_says_information(array $msg): bool
{
    $type = flow_inkorg_klassning_label_type($msg);
    $intent = (string) (($msg['labels']['intent'] ?? ''));
    $action = ['Ny lead', 'Support', 'Service', 'Kräver åtgärd från oss', 'Order', 'Bokning/ombokning', 'Skräp'];
    if (in_array($type, $action, true) || in_array($intent, ['kop', 'support', 'skrap'], true)) {
        return false;
    }
    if ($type === 'Information' || $intent === 'information') {
        return true;
    }
    $case = flow_inkorg_klassning_case_bag($msg);
    if ($case === []) {
        return false;
    }
    $caseType = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($case['type'] ?? '')) : (string) ($case['type'] ?? '');

    return $caseType === 'Information' || (string) ($case['kind'] ?? '') === 'information';
}

/** Privatperson via domän eller personnamn. Känd kontakt och rolladress räknas inte. */
function flow_inkorg_klassning_person_sender(array $msg): bool
{
    if (flow_inkorg_klassning_own($msg) || flow_inkorg_klassning_supplier_quiet($msg)) {
        return false;
    }
    $from = trim((string) ($msg['from'] ?? ''));
    if ($from === '' || flow_inkorg_klassning_role_address($from)) {
        return false;
    }
    if (flow_inkorg_klassning_personal_domain($from)) {
        return true;
    }
    $name = trim((string) ($msg['from_name'] ?? ''));
    if (preg_match('/^\p{L}{2,}(?:[ \'-]\p{L}{2,})+$/u', $name) !== 1) {
        return false;
    }
    if (preg_match('/\b(?:ab|hb|kb|inc|ltd|gmbh|group)\b/iu', $name) === 1) {
        return false;
    }

    return true;
}

/** Kund med order eller installation. Kontaktregistret ensamt räknas inte. */
function flow_inkorg_klassning_purchase_sender(array $msg): bool
{
    $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    if ($from === '' || !function_exists('flow_inkorg_purchase_customer_kind')) {
        return false;
    }

    return flow_inkorg_purchase_customer_kind($from) !== '';
}

/**
 * Information som inte kräver åtgärd. Öppen i mappen Information, inte Inkorg och inte Historik.
 * Privatperson, gmail, defekt, återmontering, svar och restnoterat ingår inte.
 */
function flow_inkorg_klassning_quiet_information(array $msg): bool
{
    if (!flow_inkorg_klassning_says_information($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_backorder($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_person_sender($msg) || flow_inkorg_klassning_purchase_sender($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_lead_sender($msg) || flow_inkorg_wix_known_product_offer($msg) !== '' || flow_inkorg_klassning_kop_offer($msg) !== '') {
        return false;
    }
    if (preg_match('/defekt|återmonter|atermonter|trasig|fungerar\s+inte/iu', flow_inkorg_klassning_blob($msg)) === 1) {
        return false;
    }
    if (trim((string) ($msg['in_reply_to'] ?? '')) !== '') {
        return false;
    }
    if (preg_match('/^\s*(re|sv)\s*:/iu', (string) ($msg['subject'] ?? '')) === 1) {
        return false;
    }

    return true;
}

/**
 * Produkt från Groks case_class när ärendet är ett lead.
 * Läser case_class även när brytaren «Grok bestämmer» är av. Skriver inget.
 * Tom sträng när det inte är ett offertlead.
 */
function flow_inkorg_lead_case_offer(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    if (!empty($labels['needs_review'])) {
        return '';
    }
    $labelType = flow_inkorg_klassning_label_type($msg);
    $blocked = ['Support', 'Service', 'Skräp', 'Order', 'Kräver åtgärd från oss', 'Bokning/ombokning'];
    if (in_array($labelType, $blocked, true)) {
        return '';
    }
    $case = flow_inkorg_klassning_case_bag($msg);
    $caseType = '';
    $caseIntent = '';
    $kind = '';
    if ($case !== []) {
        $caseType = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($case['type'] ?? '')) : (string) ($case['type'] ?? '');
        $caseIntent = (string) ($case['intent'] ?? '');
        $kind = (string) ($case['kind'] ?? '');
    }
    $labelLead = $labelType === 'Ny lead' || (string) ($labels['intent'] ?? '') === 'kop' || (string) ($labels['lead'] ?? '') === 'kopt';
    if ($kind === 'information' && !$labelLead) {
        return '';
    }
    $caseLead = $caseType === 'Ny lead' || $caseIntent === 'kopintresse';
    if (!$labelLead && !$caseLead) {
        return '';
    }
    if (!$labelLead) {
        $conf = (float) ($case['confidence']['primary_product'] ?? 0);
        $intentConf = (float) ($case['confidence']['intent'] ?? 0);
        if ($conf < 0.8 && $intentConf < 0.8) {
            return '';
        }
    }
    if ($case === []) {
        return '';
    }
    $product = function_exists('flow_inkorg_case_product_name') ? flow_inkorg_case_product_name((string) ($case['primary_product'] ?? '')) : '';
    $offer = function_exists('flow_inkorg_case_offer') ? flow_inkorg_case_offer($product) : '';
    if (!in_array($offer, ['laddbox', 'batteri', 'sol'], true)) {
        return '';
    }
    $second = array_map('strval', (array) ($case['secondary_products'] ?? []));
    if ($offer === 'sol' && in_array('Batteri', $second, true)) {
        return 'sol+batteri';
    }

    return $offer;
}

function flow_inkorg_klassning_kop_offer(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    if ($type !== 'Ny lead' && (string) ($labels['intent'] ?? '') !== 'kop') {
        return '';
    }
    $offer = (string) ($labels['offer'] ?? '');
    if (function_exists('flow_inkorg_force_offer')) {
        $offer = flow_inkorg_force_offer($offer);
    }
    if (!in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
        return '';
    }

    return $offer;
}

/** skrap, information, kop, egen eller inkorg. Skriver inget. */
function flow_inkorg_klassning_route(array $msg): string
{
    $labels = (array) ($msg['labels'] ?? []);
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    if (flow_inkorg_klassning_backorder($msg)) {
        return 'inkorg';
    }
    if (flow_inkorg_klassning_lead_sender($msg)) {
        return 'kop';
    }
    if (flow_inkorg_wix_known_product_offer($msg) !== '') {
        return 'kop';
    }
    $calcRoute = flow_inkorg_calculator_form_route($msg);
    if ($calcRoute !== '') {
        return $calcRoute;
    }
    if (flow_inkorg_klassning_own($msg)) {
        return 'egen';
    }
    if (flow_inkorg_klassning_kop_offer($msg) !== '') {
        return 'kop';
    }
    if (flow_inkorg_klassning_supplier_quiet($msg)) {
        return 'information';
    }
    if (flow_inkorg_klassning_newsletter($msg)) {
        return 'skrap';
    }
    if ($type === 'Skräp' || (string) ($labels['intent'] ?? '') === 'skrap') {
        return 'skrap';
    }
    if (flow_inkorg_klassning_quiet_information($msg)) {
        return 'information';
    }
    if (flow_inkorg_klassning_customer_mail($msg)) {
        return 'inkorg';
    }
    if (flow_inkorg_klassning_partner_info($msg)) {
        return 'information';
    }

    return 'inkorg';
}

function flow_inkorg_klassning_same_offer(string $a, string $b): bool
{
    $left = function_exists('flow_offer_product_family') ? flow_offer_product_family($a) : '';
    $right = function_exists('flow_offer_product_family') ? flow_offer_product_family($b) : '';
    if ($left !== '' && $left === $right) {
        return true;
    }

    return $a !== '' && $a === $b;
}

/** Offert till samma kund och produkt de senaste 6 månaderna. */
function flow_inkorg_klassning_recent_quote(array $thread, array $msg, string $offer): bool
{
    if (function_exists('flow_inkorg_force_offer')) {
        $offer = flow_inkorg_force_offer($offer);
    }
    if (!in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
        return false;
    }
    if (!function_exists('flow_lead_customer') || !function_exists('flow_inkorg_same_party') || !function_exists('flow_inkorg_quote_within_days')) {
        return false;
    }
    $cust = flow_lead_customer($msg);
    $contactIds = function_exists('flow_inkorg_party_contact_ids') ? flow_inkorg_party_contact_ids($cust) : [];
    if ($contactIds === null) {
        return false;
    }
    $tid = (string) ($thread['id'] ?? '');
    foreach (flow_inkorg_threads() as $other) {
        if (!is_array($other) || (string) ($other['id'] ?? '') === $tid || !empty($other['deleted'])) {
            continue;
        }
        $mark = (array) ($other['quote_sent'] ?? []);
        if ($mark === [] || !flow_inkorg_quote_within_days($mark, 183)) {
            continue;
        }
        $old = function_exists('flow_lead_infer_offer')
            ? flow_lead_infer_offer((array) ($other['first'] ?? []), (array) ($other['tags'] ?? []))
            : '';
        if (!flow_inkorg_klassning_same_offer($old, $offer)) {
            continue;
        }
        if (!flow_inkorg_same_party($other, $cust, $contactIds)) {
            continue;
        }

        return true;
    }

    return false;
}

function flow_inkorg_klassning_ensure_tag(string $tid, string $tag): void
{
    if ($tid === '' || $tag === '') {
        return;
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($tag): array {
        $tags = array_map('strval', (array) ($t['tags'] ?? []));
        if (!in_array($tag, $tags, true)) {
            $tags[] = $tag;
            $t['tags'] = array_values($tags);
        }

        return $t;
    });
}

function flow_inkorg_klassning_close(string $tid, string $via): void
{
    if ($tid === '') {
        return;
    }
    try {
        flow_inkorg_mark_hook_closed($tid, $via);
    } catch (Throwable $e) {
        unset($e);
    }
}

/**
 * Varje köpintention till Historik. Skickar inget.
 * kop-skickad: offerten gick iväg.
 * kop-sex-manader: samma produkt inom 6 månader, ingen ny offert.
 * kop-hallen: offertutskick är av, eller avsändaren står inte på listan.
 * Hållen offert har redan kontakt och påminnelse.
 */
function flow_inkorg_klassning_kop_historik(string $tid, string $via): void
{
    flow_inkorg_klassning_close($tid, $via);
}

/**
 * Mejl i tidsordning, äldst först. Interna anteckningar ingår inte.
 *
 * @return list<array<string, mixed>>
 */
function flow_inkorg_klassning_ordered_messages(array $t): array
{
    $GLOBALS['_FLOW_KLASSNING_FACE_SCANS'] = (int) ($GLOBALS['_FLOW_KLASSNING_FACE_SCANS'] ?? 0) + 1;
    $msgs = [];
    foreach ((array) ($t['messages'] ?? []) as $message) {
        if (is_array($message) && empty($message['internal_note'])) {
            $msgs[] = $message;
        }
    }
    if ($msgs === []) {
        if (is_array($t['first'] ?? null)) {
            $msgs[] = $t['first'];
        }
        $last = $t['last'] ?? null;
        if (is_array($last)) {
            $same = $msgs !== [] && (string) ($msgs[0]['id'] ?? '') !== '' && (string) ($msgs[0]['id'] ?? '') === (string) ($last['id'] ?? '');
            if (!$same) {
                $msgs[] = $last;
            }
        }
    }
    $decorated = [];
    foreach ($msgs as $i => $message) {
        $decorated[] = [$i, (string) ($message['received_at'] ?? $message['date'] ?? ''), $message];
    }
    usort($decorated, static function (array $a, array $b): int {
        if ($a[1] !== '' && $b[1] !== '' && $a[1] !== $b[1]) {
            return $a[1] <=> $b[1];
        }

        return $a[0] <=> $b[0];
    });
    $out = [];
    foreach ($decorated as $row) {
        $out[] = $row[2];
    }

    return $out;
}

/**
 * Sparad klass för listan. Senaste lagrade mejlet, inte en genomgång av alla mejl.
 *
 * @return array<string, mixed>
 */
function flow_inkorg_klassning_stored_message(array $t): array
{
    $face = [];
    if (is_array($t['last'] ?? null)) {
        $face = $t['last'];
    } elseif (is_array($t['first'] ?? null)) {
        $face = $t['first'];
    }
    if (!isset($face['labels']) && isset($t['labels']) && is_array($t['labels'])) {
        $face['labels'] = $t['labels'];
    }
    if (trim((string) ($face['from'] ?? '')) === '' && trim((string) ($t['from'] ?? '')) !== '') {
        $face['from'] = (string) $t['from'];
    }
    if (trim((string) ($face['from_name'] ?? '')) === '' && trim((string) ($t['from_name'] ?? '')) !== '') {
        $face['from_name'] = (string) $t['from_name'];
    }
    if (trim((string) ($face['subject'] ?? '')) === '' && trim((string) ($t['subject'] ?? '')) !== '') {
        $face['subject'] = (string) $t['subject'];
    }

    return $face;
}

/**
 * Egen bara när inget mejl kommer utifrån.
 * Annars kundens senaste inkommande mejl, oavsett vem som började tråden.
 * Omklassning och ett enskilt ärende. Listan använder den sparade klassen.
 */
function flow_inkorg_klassning_face(array $t): array
{
    $id = (string) ($t['id'] ?? '');
    $lastId = is_array($t['last'] ?? null) ? (string) ($t['last']['id'] ?? '') : '';
    $key = $id
        . "\x1e" . $lastId
        . "\x1e" . (string) ($t['updated_at'] ?? '')
        . "\x1e" . (string) ($t['from'] ?? '')
        . "\x1e" . (string) (($t['labels']['type'] ?? ''))
        . "\x1e" . count((array) ($t['messages'] ?? []));
    if ($id !== '' && isset($GLOBALS['_FLOW_KLASSNING_FACE'][$key]) && is_array($GLOBALS['_FLOW_KLASSNING_FACE'][$key])) {
        return $GLOBALS['_FLOW_KLASSNING_FACE'][$key];
    }
    $face = flow_inkorg_klassning_face_body($t);
    if ($id !== '') {
        $GLOBALS['_FLOW_KLASSNING_FACE'][$key] = $face;
    }

    return $face;
}

function flow_inkorg_klassning_face_body(array $t): array
{
    $msgs = flow_inkorg_klassning_ordered_messages($t);
    $omtago = flow_inkorg_klassning_omtago_lead($t, []);
    $face = [];
    foreach ($msgs as $message) {
        $probe = $message;
        if ($omtago) {
            $probe['source'] = 'omtago';
            if (str_starts_with((string) ($t['id'] ?? ''), 'omc')) {
                $probe['thread_id'] = (string) $t['id'];
            }
        }
        if (!flow_inkorg_klassning_own($probe)) {
            $face = $probe;
        }
    }
    if ($face === [] && $msgs !== []) {
        $face = $msgs[array_key_last($msgs)];
    }
    if (!isset($face['labels']) && isset($t['labels']) && is_array($t['labels'])) {
        $face['labels'] = $t['labels'];
    }
    if (trim((string) ($face['from'] ?? '')) === '' && trim((string) ($t['from'] ?? '')) !== '') {
        $face['from'] = (string) $t['from'];
    }
    if (trim((string) ($face['from_name'] ?? '')) === '' && trim((string) ($t['from_name'] ?? '')) !== '') {
        $face['from_name'] = (string) $t['from_name'];
    }
    if (trim((string) ($face['subject'] ?? '')) === '' && trim((string) ($t['subject'] ?? '')) !== '') {
        $face['subject'] = (string) $t['subject'];
    }

    return $face;
}

function flow_inkorg_klassning_blob(array $msg): string
{
    return mb_strtolower(trim(
        (string) ($msg['subject'] ?? '') . "\n"
        . (string) ($msg['body'] ?? '') . "\n"
        . (string) ($msg['body_text'] ?? '')
    ));
}

function flow_inkorg_klassning_role_address(string $email): bool
{
    $email = mb_strtolower(trim($email));
    $local = (string) strstr($email, '@', true);
    if ($local === '') {
        return false;
    }

    return preg_match('/^(?:info|order|orders|no-?reply|donotreply|do-not-reply|faktura|invoice|support|news|nyhetsbrev|newsletter|admin|kontakt|sales|office|hello|hej|mail|notification|notifications|ekonomi|kundtjanst|kundtjänst)(?:[.+_-]|$)/u', $local) === 1;
}

function flow_inkorg_klassning_contacts_sql(): bool
{
    if (array_key_exists('_FLOW_KLASSNING_SQL', $GLOBALS)) {
        return (bool) $GLOBALS['_FLOW_KLASSNING_SQL'];
    }
    $on = function_exists('flow_kontakter_use_sql') && flow_kontakter_use_sql();
    $GLOBALS['_FLOW_KLASSNING_SQL'] = $on;

    return $on;
}

/**
 * Ett indexerat uppslag, eller en IN-fråga för adresserna på sidan.
 * Träffar och missar memoiseras. Hela kontaktregistret läses inte.
 *
 * @param list<array<string, mixed>> $threads
 */
function flow_inkorg_klassning_contacts_prefetch(array $threads, bool $informationOnly = true): void
{
    $want = [];
    foreach ($threads as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        if ($informationOnly && trim((string) ($thread['labels']['type'] ?? '')) !== 'Information') {
            continue;
        }
        $from = mb_strtolower(trim((string) (flow_inkorg_klassning_stored_message($thread)['from'] ?? '')));
        if ($from === '' || !str_contains($from, '@') || array_key_exists($from, $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'] ?? [])) {
            continue;
        }
        $want[$from] = true;
    }
    if ($want === [] || !flow_inkorg_klassning_contacts_sql() || !function_exists('flow_contact_emails_find')) {
        return;
    }
    $found = flow_contact_emails_find(array_keys($want));
    foreach (array_keys($want) as $email) {
        $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'][$email] = isset($found[$email]);
    }
}

function flow_inkorg_klassning_contact_indexed(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (array_key_exists($email, $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'] ?? [])) {
        return (bool) $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'][$email];
    }
    if (!flow_inkorg_klassning_contacts_sql() || !function_exists('flow_contact_emails_find')) {
        $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'][$email] = false;

        return false;
    }
    $found = flow_contact_emails_find([$email]);
    $hit = isset($found[$email]);
    $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'][$email] = $hit;

    return $hit;
}

function flow_inkorg_klassning_known_contact(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (array_key_exists($email, $GLOBALS['_FLOW_KLASSNING_KNOWN'] ?? [])) {
        return (bool) $GLOBALS['_FLOW_KLASSNING_KNOWN'][$email];
    }
    $hit = flow_inkorg_klassning_contact_indexed($email);
    if (!$hit && function_exists('flow_inkorg_purchase_customer_kind') && flow_inkorg_purchase_customer_kind($email) !== '') {
        $hit = true;
    }
    $GLOBALS['_FLOW_KLASSNING_KNOWN'][$email] = $hit;

    return $hit;
}

/** Privatadress, känd kontakt, eller ett personnamn som inte är en rolladress. */
function flow_inkorg_klassning_private_person(array $msg): bool
{
    return flow_inkorg_klassning_cached('priv', $msg, flow_inkorg_klassning_private_person_body(...));
}

function flow_inkorg_klassning_private_person_body(array $msg): bool
{
    $from = trim((string) ($msg['from'] ?? ''));
    if ($from === '') {
        return false;
    }
    if (flow_inkorg_klassning_own($msg) || flow_inkorg_klassning_supplier_quiet($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_personal_domain($from) || flow_inkorg_klassning_known_contact($from)) {
        return true;
    }
    if (flow_inkorg_klassning_role_address($from)) {
        return false;
    }
    if (function_exists('flow_lead_platform') && flow_lead_platform($from) !== '') {
        return false;
    }
    $name = trim((string) ($msg['from_name'] ?? ''));
    if (preg_match('/^\p{L}{2,}(?:[ \'-]\p{L}{2,})+$/u', $name) !== 1) {
        return false;
    }
    if (preg_match('/\b(?:ab|hb|kb|inc|ltd|gmbh|group)\b/iu', $name) === 1) {
        return false;
    }

    return true;
}

/** Kundfråga eller privatperson. Aldrig en köpt lead, egen avsändare eller tyst leverantör. */
function flow_inkorg_klassning_customer_mail(array $msg): bool
{
    return flow_inkorg_klassning_cached('cust', $msg, flow_inkorg_klassning_customer_mail_body(...));
}

function flow_inkorg_klassning_customer_mail_body(array $msg): bool
{
    if (flow_inkorg_klassning_lead_sender($msg) || flow_inkorg_klassning_own($msg) || flow_inkorg_klassning_supplier_quiet($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_private_person($msg)) {
        return true;
    }
    $text = flow_inkorg_klassning_blob($msg);

    return preg_match('/defekt|återmonter|atermonter|trasig|fungerar\s+inte/iu', $text) === 1;
}

function flow_inkorg_klassning_lead_hay(array $msg): string
{
    return mb_strtolower(trim(
        (string) ($msg['from'] ?? '') . ' '
        . (string) ($msg['from_name'] ?? '') . ' '
        . (string) ($msg['subject'] ?? '')
    ));
}

/** Köpta leadkällor är alltid köpintention, även utan modellklass. */
function flow_inkorg_klassning_lead_sender(array $msg): bool
{
    return flow_inkorg_klassning_cached('lead', $msg, flow_inkorg_klassning_lead_sender_body(...));
}

/**
 * Wix-sammanfattning för Sol, Batteri eller Laddbox.
 * Bron skickar kundens adress som avsändare. Egen post (inkorgsadresserna från test_lead_address) är aldrig lead.
 * Kräver Wix-strukturen «A site visitor just submitted your form» och ett produktformulär.
 * «FLOW … lead» ensamt räcker inte. Kontakt Formulär är inte ett lead.
 */
function flow_inkorg_klassning_wix_lead_summary(array $msg): bool
{
    $from = flow_inkorg_klassning_email((string) ($msg['from'] ?? ''));
    if ($from !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from)) {
        return false;
    }
    $text = flow_inkorg_klassning_blob($msg);
    if ($text === '' || !str_contains($text, 'a site visitor just submitted your form')) {
        return false;
    }

    return preg_match('/\b(?:batteri|solceller|sol\s*\+\s*batteri|laddbox)\s+lead\b/iu', $text) === 1;
}

/** Formulärnamnet i «submitted your form», utan sajtnamn och utan spårlänk. */
function flow_inkorg_wix_form_title(array $msg): string
{
    $text = flow_inkorg_klassning_blob($msg);
    if ($text === '' || !str_contains($text, 'a site visitor just submitted your form')) {
        return '';
    }
    if (preg_match('/a site visitor just submitted your form:?\s*([^\n]{1,180})/iu', $text, $m) !== 1) {
        return '';
    }
    $title = (string) $m[1];
    $title = preg_replace('/[\x{200E}\x{200F}\x{2060}\x{FEFF}].*/u', '', $title) ?? $title;
    $title = preg_replace('/\s+on\s+.*/u', '', $title) ?? $title;
    $title = preg_replace('/<[^>]*>/', '', $title) ?? $title;

    return trim($title, " \t:.");
}

/** Brödtexten, en gång. Ämnet ingår inte. */
function flow_inkorg_wix_body_text(array $msg): string
{
    $chunks = [];
    foreach (['body', 'body_text'] as $key) {
        $chunk = trim((string) ($msg[$key] ?? ''));
        if ($chunk === '') {
            continue;
        }
        $keep = true;
        foreach ($chunks as $i => $have) {
            if ($have === $chunk || str_contains($have, $chunk)) {
                $keep = false;
                break;
            }
            if (str_contains($chunk, $have)) {
                $chunks[$i] = $chunk;
                $keep = false;
                break;
            }
        }
        if ($keep) {
            $chunks[] = $chunk;
        }
    }

    return trim(implode("\n", $chunks));
}

/** Formulärnamnet i brödtextens «submitted your form», inte i ämnet. */
function flow_inkorg_wix_title_in(string $text): string
{
    if ($text === '' || !str_contains(mb_strtolower($text), 'a site visitor just submitted your form')) {
        return '';
    }
    if (preg_match('/a site visitor just submitted your form:?\s*([^\n]{1,180})/iu', $text, $m) !== 1) {
        return '';
    }
    $title = (string) $m[1];
    $title = preg_replace('/[\x{200E}\x{200F}\x{2060}\x{FEFF}].*/u', '', $title) ?? $title;
    $title = preg_replace('/\s+on\s+.*/u', '', $title) ?? $title;
    $title = preg_replace('/<[^>]*>/', '', $title) ?? $title;
    $title = preg_replace('/https?:\/\/\S+/iu', '', $title) ?? $title;

    return trim($title, " \t:.");
}

/**
 * Kundens svar efter fältetiketter.
 * Allt till och med raden «submitted your form» tas bort, även ett formulärnamn på raden före.
 * Ämnet läses inte.
 */
function flow_inkorg_wix_answer_text(array $msg): string
{
    $text = flow_inkorg_wix_body_text($msg);
    $raw = preg_split("/\r\n|\n|\r/", $text) ?: [];
    $after = null;
    foreach ($raw as $i => $line) {
        if (str_contains(mb_strtolower((string) $line), 'submitted your form')) {
            $after = $i + 1;
            break;
        }
    }
    if ($after === null) {
        return '';
    }
    $title = mb_strtolower(flow_inkorg_wix_title_in($text));
    $lines = [];
    $pending = false;
    $choice = false;
    foreach (array_slice($raw, $after) as $line) {
        $line = trim((string) $line);
        if ($line === '' || preg_match('/^https?:\/\//iu', $line) === 1) {
            continue;
        }
        $low = mb_strtolower($line);
        if (str_contains($low, 'submitted your form')) {
            $pending = false;
            $choice = false;
            continue;
        }
        if ($title !== '' && ($low === $title || $low === 'flow ' . $title)) {
            $pending = false;
            $choice = false;
            continue;
        }
        if (function_exists('flow_inkorg_purchase_banner_line') && flow_inkorg_purchase_banner_line($line)) {
            $pending = false;
            $choice = false;
            continue;
        }
        if (preg_match('/^offert på din mail\b/iu', $line) === 1) {
            $pending = true;
            $choice = false;
            continue;
        }
        $isChoice = function_exists('flow_inkorg_form_choice_label') && flow_inkorg_form_choice_label($line);
        $isStop = function_exists('flow_inkorg_form_stop_label') && flow_inkorg_form_stop_label($line);
        if ($isChoice || $isStop) {
            $pending = true;
            $choice = $isChoice;
            if ($isChoice) {
                $lines[] = $line;
            }
            if (preg_match('/[:：]\s*(.+)$/u', $line, $m) === 1) {
                $inline = trim((string) $m[1]);
                if ($inline !== '' && !$isStop && !$isChoice) {
                    $lines[] = $inline;
                    $pending = false;
                }
            }
            continue;
        }
        if (!$pending && !$choice) {
            continue;
        }
        $lines[] = $line;
        if (!$choice) {
            $pending = false;
        }
    }

    return implode("\n", $lines);
}

/** Ämne och brödtext. Avsändaradressen ingår inte, så support@ i From inte räknas. */
function flow_inkorg_calculator_form_text(array $msg): string
{
    return (string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
}

/**
 * Uttryckligt fel, problem, service eller support.
 * Ett ifyllt fält «Pris för solceller» är inte det.
 */
function flow_inkorg_explicit_service_words(string $text): bool
{
    if (function_exists('flow_inkorg_service_keywords') && flow_inkorg_service_keywords(mb_strtolower($text))) {
        return true;
    }
    if (preg_match('/(?<![\p{L}\p{N}@])(?:service|support)(?![\p{L}\p{N}@])/iu', $text) === 1) {
        return true;
    }

    return preg_match('/\b(?:problem|reklamation|trasig|felanmälan|felanmalan)\b/iu', $text) === 1
        || preg_match('/fungerar\s+inte|befintlig(?:a)?\s+(?:anläggning|anlaggning|installation)/iu', $text) === 1
        || preg_match('/\bfel\s+på\b/iu', $text) === 1;
}

/** Vårt kalkylator- eller CTA-formulär. Andra mejl med ordet paneler räknas inte. */
function flow_inkorg_calculator_form_fields(string $text): bool
{
    if (preg_match('/(?:^|\n)\s*Pris för (?:solceller|batteri|laddbox|elbilsladdare)\s*[:：]/iu', $text) === 1) {
        return true;
    }
    $panels = preg_match('/(?:^|\n)\s*Paneler\s*[:：]\s*\d+/iu', $text) === 1;
    $address = preg_match('/(?:^|\n)\s*Adress\s*[:：]/iu', $text) === 1;

    return $panels && $address && preg_match('/(?:^|\n)\s*CTA\s*$/imu', $text) === 1;
}

/** Nyhetsbrev, massutskick och känd leverantör är inte ett kalkylatorlead. */
function flow_inkorg_calculator_form_skipped(array $msg): bool
{
    if (function_exists('flow_inkorg_purchase_bulk') && flow_inkorg_purchase_bulk($msg)) {
        return true;
    }
    if (function_exists('flow_inkorg_klassning_newsletter') && flow_inkorg_klassning_newsletter($msg)) {
        return true;
    }
    $from = mb_strtolower((string) ($msg['from'] ?? '') . ' ' . (string) ($msg['from_name'] ?? ''));
    if (function_exists('flow_inkorg_purchase_supplier_brands')) {
        foreach (flow_inkorg_purchase_supplier_brands() as $brand) {
            $brand = (string) $brand;
            if ($brand !== '' && str_contains($from, $brand)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Produkt från kalkylator- eller CTA-formuläret.
 * Tomt vid serviceord, nyhetsbrev, leverantör eller okänd produkt.
 */
function flow_inkorg_calculator_form_offer(array $msg): string
{
    if (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)) {
        return '';
    }
    $text = flow_inkorg_calculator_form_text($msg);
    if (flow_inkorg_explicit_service_words($text) || !flow_inkorg_calculator_form_fields($text) || flow_inkorg_calculator_form_skipped($msg)) {
        return '';
    }
    $solar = preg_match('/(?:^|\n)\s*Pris för solceller\s*[:：]/iu', $text) === 1
        || preg_match('/(?:^|\n)\s*Paneler\s*[:：]\s*\d+/iu', $text) === 1;
    $charger = preg_match('/(?:^|\n)\s*Pris för (?:laddbox|elbilsladdare)\s*[:：]/iu', $text) === 1;
    $battery = preg_match('/(?:^|\n)\s*Pris för batteri\s*[:：]/iu', $text) === 1;
    if ($charger && !$solar) {
        return 'laddbox';
    }
    if ($battery && !$solar) {
        return 'batteri';
    }
    if ($solar) {
        return 'sol';
    }

    return '';
}

/**
 * kop för ett kalkylatorlead, inkorg när samma formulär ber om service.
 * Tomt när det inte är formuläret. Egen domän (form@kalkyl) blir då inte egen post.
 */
function flow_inkorg_calculator_form_route(array $msg): string
{
    $text = flow_inkorg_calculator_form_text($msg);
    if (!flow_inkorg_calculator_form_fields($text) || flow_inkorg_calculator_form_skipped($msg)) {
        return '';
    }
    if (flow_inkorg_explicit_service_words($text) || (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg))) {
        return 'inkorg';
    }
    if (flow_inkorg_calculator_form_offer($msg) !== '') {
        return 'kop';
    }

    return '';
}

/**
 * Kända kalkylatorfält blir Ny lead med produkt.
 * Serviceord blir inte lead. Nyhetsbrev och leverantör lämnas.
 * Rör bara det mejl som klassas. Inget skickas.
 *
 * @param array<string, mixed> $labels
 * @param array<string, mixed> $msg
 * @return array<string, mixed>
 */
/** Timeout från xAI ska stanna Oklassad. Formuläret får inte låsa typen innan omförsöket. */
function flow_inkorg_classify_timeout_mark(array $labels): bool
{
    $mark = $labels['classify_timeout'] ?? null;

    return $mark === 1 || $mark === '1' || $mark === true;
}

function flow_inkorg_calculator_form_apply(array $labels, array $msg): array
{
    $source = (string) ($labels['source'] ?? '');
    if ($source === 'manual' || $source === 'test') {
        return $labels;
    }
    if (flow_inkorg_classify_timeout_mark($labels)) {
        return $labels;
    }
    $text = flow_inkorg_calculator_form_text($msg);
    $fields = flow_inkorg_calculator_form_fields($text);
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    if ($fields && !flow_inkorg_calculator_form_skipped($msg) && (flow_inkorg_explicit_service_words($text) || (function_exists('flow_inkorg_form_is_existing_support') && flow_inkorg_form_is_existing_support($msg)))) {
        if (!in_array($type, ['Ny lead', 'Oklassad', '', 'Information'], true)) {
            return $labels;
        }
        $labels['type'] = 'Kräver åtgärd från oss';
        $labels['intent'] = 'annat';
        $labels['offer'] = '';
        $labels['product'] = '';
        unset($labels['lead'], $labels['unclassified'], $labels['classify_error']);
        $labels['action'] = function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Kräver åtgärd från oss') : 'åtgärda';
        $labels['priority'] = function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Kräver åtgärd från oss') : 2;
        $labels['reason'] = 'Formulär med service';
        $labels['source'] = 'form';
        $labels['needs_review'] = false;
        $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
        if ((int) ($labels['confidence'] ?? 0) < $floor) {
            $labels['confidence'] = $floor;
        }
        $drop = ['sol', 'batteri', 'elbilsladdare'];
        $labels['add_tags'] = array_values(array_filter(
            array_map('strval', (array) ($labels['add_tags'] ?? [])),
            static fn (string $id): bool => !in_array($id, $drop, true)
        ));

        return $labels;
    }
    $offer = flow_inkorg_calculator_form_offer($msg);
    if (!in_array($offer, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
        return $labels;
    }
    if (in_array($type, ['Order', 'Bokning/ombokning'], true)) {
        return $labels;
    }
    $product = ['laddbox' => 'elbilsladdare', 'batteri' => 'batteri', 'sol' => 'solceller', 'sol+batteri' => 'solceller'][$offer];
    $tag = ['laddbox' => 'elbilsladdare', 'batteri' => 'batteri', 'sol' => 'sol', 'sol+batteri' => 'sol'][$offer];
    $primary = ['laddbox' => 'Elbilsladdare', 'batteri' => 'Batteri', 'sol' => 'Sol', 'sol+batteri' => 'Sol'][$offer];
    $labels['type'] = 'Ny lead';
    $labels['intent'] = 'kop';
    $labels['offer'] = $offer;
    $labels['product'] = $product;
    $labels['lead'] = (string) ($labels['lead'] ?? '') === 'kopt' ? 'kopt' : 'eget';
    $labels['action'] = function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Ny lead') : 'svara';
    $labels['priority'] = function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Ny lead') : 1;
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    if ((int) ($labels['confidence'] ?? 0) < $floor) {
        $labels['confidence'] = $floor;
    }
    $labels['needs_review'] = false;
    $labels['source'] = 'form';
    $labels['reason'] = 'Kalkylatorformulär';
    unset($labels['unclassified'], $labels['classify_error']);
    $tags = array_map('strval', (array) ($labels['add_tags'] ?? []));
    $tags[] = $tag;
    $labels['add_tags'] = array_values(array_unique($tags));
    $case = is_array($labels['case_class'] ?? null) ? $labels['case_class'] : [];
    $case['type'] = 'Ny lead';
    $case['intent'] = 'kopintresse';
    $case['kind'] = 'atgard';
    $case['primary_product'] = $primary;
    $case['is_lead_seller'] = false;
    $confidence = is_array($case['confidence'] ?? null) ? $case['confidence'] : [];
    foreach (['type', 'intent', 'kind', 'primary_product', 'is_lead_seller', 'label'] as $field) {
        $confidence[$field] = 1.0;
    }
    $case['confidence'] = $confidence;
    if (trim((string) ($case['label'] ?? '')) === '') {
        $case['label'] = 'Kalkylatorformulär';
    }
    $labels['case_class'] = $case;

    return $labels;
}

/**
 * Wix-formulär med känd produkt. Produkten är kundens svar i brödtexten.
 * Ämne, formulärnamn och «Ring mig» utan produktord lämnas tomt.
 */
function flow_inkorg_wix_known_product_offer(array $msg): string
{
    if (function_exists('flow_inkorg_wix_foreign_lead') && flow_inkorg_wix_foreign_lead($msg)) {
        return '';
    }
    if (function_exists('flow_inkorg_wix_is_reply') && flow_inkorg_wix_is_reply($msg)) {
        return '';
    }
    $body = flow_inkorg_wix_body_text($msg);
    if ($body === '' || !str_contains(mb_strtolower($body), 'a site visitor just submitted your form')) {
        return '';
    }
    $answerText = flow_inkorg_wix_answer_text($msg);
    if ($answerText === '') {
        return '';
    }
    $known = ['laddbox', 'batteri', 'sol', 'sol+batteri'];
    $answerMsg = ['subject' => '', 'body' => $answerText, 'body_text' => ''];
    if (function_exists('flow_inkorg_form_quote_offer')) {
        $form = flow_inkorg_form_quote_offer($answerMsg);
        if (!in_array($form, $known, true)) {
            // Svarstexten saknar ämne och formulärnamn. «laddare» i ett Ladbox-formulär läses där.
            $form = flow_inkorg_form_quote_offer($msg);
        }
        if (in_array($form, $known, true)) {
            return $form;
        }
    }
    if (function_exists('flow_inkorg_form_selected_answer') && function_exists('flow_inkorg_form_is_sol_batteri')) {
        $picked = flow_inkorg_form_selected_answer($answerText);
        if ($picked !== '' && flow_inkorg_form_is_sol_batteri($picked)) {
            return 'sol+batteri';
        }
    }
    if (!function_exists('flow_inkorg_product_token')) {
        return '';
    }
    $token = flow_inkorg_product_token($answerText);
    if (in_array($token, ['laddbox', 'batteri', 'sol'], true)) {
        return $token;
    }

    return '';
}

/**
 * Wix-formuläret kontakta-oss / Kontakt Formulär. Support, inte en produktlead.
 * Ett laddbox-, batteri- eller solformulär räknas inte, även om texten nämner kontakt.
 */
function flow_inkorg_wix_support_form(array $msg): bool
{
    if (flow_inkorg_wix_known_product_offer($msg) !== '') {
        return false;
    }
    $title = flow_inkorg_wix_form_title($msg);
    if ($title === '') {
        return false;
    }

    return preg_match('/kontakta[-\s]?oss|kontakt\s+formul/u', $title) === 1;
}

/** Oklassad på kontakta-oss blir Support. En satt typ (Ny lead, Information) lämnas. */
function flow_inkorg_wix_support_apply(array $labels, array $msg): array
{
    if (!flow_inkorg_wix_support_form($msg)) {
        return $labels;
    }
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    if (!empty($labels['unclassified']) || ((string) ($labels['source'] ?? '') === 'none' && $type === 'Oklassad')) {
        return $labels;
    }
    if ($type !== '' && $type !== 'Oklassad') {
        return $labels;
    }
    $labels['type'] = 'Kräver åtgärd från oss';
    $labels['intent'] = 'annat';
    $labels['offer'] = '';
    unset($labels['lead']);
    $labels['action'] = function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Kräver åtgärd från oss') : 'åtgärda';
    $labels['priority'] = function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Kräver åtgärd från oss') : 2;
    $labels['reason'] = 'Wix-formulär kontakta-oss';

    return $labels;
}

/**
 * Känd produkt på ett Wix-formulär är Ny lead när modellen är tyst eller under 70.
 * Ett säkert modellsvar och en manuell typ lämnas. Otydligt svar lämnas till granskning.
 */
function flow_inkorg_wix_known_product_apply(array $labels, array $msg): array
{
    $source = (string) ($labels['source'] ?? '');
    if ($source === 'manual' || $source === 'test') {
        return $labels;
    }
    if (flow_inkorg_classify_timeout_mark($labels)) {
        return $labels;
    }
    if (function_exists('flow_inkorg_model_missed') && !flow_inkorg_model_missed($labels)) {
        return $labels;
    }
    $offer = flow_inkorg_wix_known_product_offer($msg);
    if ($offer === '') {
        return $labels;
    }
    $labels['type'] = 'Ny lead';
    $labels['intent'] = 'kop';
    $labels['offer'] = $offer;
    $labels['action'] = function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Ny lead') : 'svara';
    $labels['priority'] = function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Ny lead') : 1;
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    if ((int) ($labels['confidence'] ?? 0) < $floor) {
        $labels['confidence'] = $floor;
    }
    $labels['needs_review'] = false;
    $labels['reason'] = 'Wix-formulär med känd produkt';

    return $labels;
}

/** Bara frågan om mailoffert. «Produkt:» på ett köpt lead är inte det fältet. */
function flow_inkorg_form_has_mailoffert_choice(array $msg): bool
{
    $chunks = [(string) ($msg['body'] ?? ''), (string) ($msg['body_text'] ?? ''), (string) ($msg['subject'] ?? '')];
    if (function_exists('flow_inkorg_purchase_text')) {
        $chunks[] = flow_inkorg_purchase_text($msg);
    }
    $blob = mb_strtolower(implode("\n", $chunks));

    return str_contains($blob, 'välj vad du vill ha information och mailoffert på');
}

/**
 * Svaret på «Välj vad du vill ha information och mailoffert på?» är en offertprodukt.
 * Formulärnamnet Kontakt Formulär räcker inte. Ett «Produkt:»-fält på Weply eller HemSol
 * lämnas, så omklassningen fortfarande kan göra Oklassad till Ny lead och skapa påminnelse.
 * Osäker Grok (under 70) lämnas till granskning.
 */
function flow_inkorg_form_answer_apply(array $labels, array $msg): array
{
    if ((string) ($labels['source'] ?? '') === 'manual') {
        return $labels;
    }
    if (flow_inkorg_classify_timeout_mark($labels)) {
        return $labels;
    }
    if (!flow_inkorg_form_has_mailoffert_choice($msg)) {
        return $labels;
    }
    $type = function_exists('flow_inkorg_type_new') ? flow_inkorg_type_new((string) ($labels['type'] ?? '')) : (string) ($labels['type'] ?? '');
    if (in_array($type, ['Support', 'Service', 'Information', 'Skräp', 'Order'], true)) {
        return $labels;
    }
    $offer = function_exists('flow_inkorg_form_offer_sure') ? flow_inkorg_form_offer_sure($msg, $labels) : '';
    if ($offer === '') {
        return $labels;
    }
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    $labels['type'] = 'Ny lead';
    $labels['intent'] = 'kop';
    $labels['offer'] = $offer;
    $labels['action'] = function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Ny lead') : 'svara';
    $labels['priority'] = function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Ny lead') : 1;
    if ((int) ($labels['confidence'] ?? 0) < $floor) {
        $labels['confidence'] = $floor;
    }
    $labels['needs_review'] = false;
    $labels['reason'] = 'Formulär: vald produkt';

    return $labels;
}

function flow_inkorg_klassning_lead_sender_body(array $msg): bool
{
    $from = flow_inkorg_klassning_email((string) ($msg['from'] ?? ''));
    if ($from !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from)) {
        return false;
    }
    if (flow_inkorg_klassning_wix_lead_summary($msg)) {
        return true;
    }
    $from = (string) ($msg['from'] ?? '');
    if (function_exists('flow_lead_platform_lead_only') && flow_lead_platform_lead_only($from) !== '') {
        return true;
    }
    if (function_exists('flow_lead_seller_match') && flow_lead_seller_match($from) !== '') {
        return true;
    }
    $domain = function_exists('flow_lead_email_domain') ? flow_lead_email_domain($from) : '';
    if ($domain !== '' && str_contains($domain, 'kalkyl')) {
        return true;
    }
    $hay = flow_inkorg_klassning_lead_hay($msg);
    foreach ([
        'hitta-solceller', 'hitta solceller', 'hittasolceller', 'offerta',
        'solöversikt', 'soloversikt', 'solceller.nu', 'hemsol', 'nordsolen',
        'leadkit', 'bra byggfirmor', 'brabyggfirmor', 'servicefinder',
        'byggahus', 'omtago', 'weply',
    ] as $needle) {
        if (str_contains($hay, $needle)) {
            return true;
        }
    }

    return false;
}

function flow_inkorg_klassning_lead_offer(array $msg): string
{
    if (!flow_inkorg_klassning_lead_sender($msg)) {
        return '';
    }
    $known = ['laddbox', 'batteri', 'sol', 'sol+batteri'];
    if (function_exists('flow_inkorg_purchase_offer_detail')) {
        $offer = (string) (flow_inkorg_purchase_offer_detail($msg)['offer'] ?? '');
        if (in_array($offer, $known, true)) {
            return $offer;
        }
    }
    if (function_exists('flow_lead_infer_offer')) {
        $offer = flow_lead_infer_offer($msg, []);
        if (function_exists('flow_inkorg_force_offer')) {
            $offer = flow_inkorg_force_offer($offer);
        }
        if (in_array($offer, $known, true)) {
            return $offer;
        }
    }
    return '';
}

/**
 * Egen domän, personal, bolagsnamn eller testavsändare. Köpt lead (kalkyl) räknas inte.
 */
function flow_inkorg_klassning_own(array $msg): bool
{
    return flow_inkorg_klassning_cached('own', $msg, flow_inkorg_klassning_own_body(...));
}

function flow_inkorg_klassning_own_body(array $msg): bool
{
    static $cache = [];
    $from = flow_inkorg_klassning_email((string) ($msg['from'] ?? ''));
    // Omtago-webhook (omc* eller source omtago) är kundens lead. Testnamn gör det inte till egen post.
    // Personalens egen adress är fortfarande vår.
    if (flow_inkorg_klassning_omtago_msg($msg)) {
        return $from !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from);
    }
    if ($from !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from)) {
        return true;
    }
    if (flow_inkorg_klassning_wix_lead_summary($msg) || flow_inkorg_klassning_lead_sender($msg)) {
        return false;
    }
    if ($from !== '' && array_key_exists($from, $cache)) {
        return $cache[$from];
    }
    $own = ($from !== '' && flow_inkorg_klassning_own_email($from))
        || flow_inkorg_klassning_staff_name((string) ($msg['from_name'] ?? ''))
        || flow_inkorg_klassning_test_sender($msg);
    if ($from !== '') {
        $cache[$from] = $own;
    }

    return $own;
}

/** Personaladress, en gång per adress och request. */
function flow_inkorg_klassning_own_email(string $email): bool
{
    static $cache = [];
    if (array_key_exists($email, $cache)) {
        return $cache[$email];
    }
    $cache[$email] = flow_inkorg_klassning_staff_address($email);

    return $cache[$email];
}

/**
 * Domäner, adresser och namn för personal. Byggs en gång per request.
 *
 * @return array{domains: array<string, true>, emails: array<string, true>, names: array<string, true>}
 */
function flow_inkorg_klassning_staff_sets(): array
{
    static $sets = null;
    if ($sets !== null) {
        return $sets;
    }
    $GLOBALS['_FLOW_KLASSNING_STAFF_BUILDS'] = (int) ($GLOBALS['_FLOW_KLASSNING_STAFF_BUILDS'] ?? 0) + 1;
    $domains = [
        'company.example.com' => true,
        'branch.example.com' => true,
        'flowstack.example.test' => true,
    ];
    if (function_exists('flow_platform_domain')) {
        $domains[flow_platform_domain()] = true;
    }
    $emails = [];
    $names = [
        'sam Demo' => true,
        'sam l' => true,
    ];
    $addDomain = static function (string $domain) use (&$domains): void {
        $domain = mb_strtolower(trim($domain));
        if ($domain !== '' && !str_contains($domain, '@') && !str_contains($domain, '/')) {
            $domains[$domain] = true;
        }
    };
    // Bara den exakta adressen. demo.person@example.invalid gör inte hela gmail.com till personal.
    $addEmail = static function (string $email) use (&$emails): void {
        $email = flow_inkorg_klassning_email($email);
        if ($email === '' || !str_contains($email, '@')) {
            return;
        }
        $emails[$email] = true;
    };
    if (function_exists('flow_company_catalog')) {
        foreach (flow_company_catalog() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $addDomain((string) ($row['domain'] ?? ''));
        }
    }
    foreach (flow_inkorg_klassning_company_name_keys() as $mail) {
        if ($mail !== '') {
            $names[$mail] = true;
        }
    }
    if (function_exists('flow_system_mail_sender_domains')) {
        foreach (flow_system_mail_sender_domains() as $list) {
            foreach ((array) $list as $domain) {
                $addDomain((string) $domain);
            }
        }
    }
    if (function_exists('flow_people')) {
        foreach (flow_people() as $person) {
            if (!is_array($person)) {
                continue;
            }
            $addEmail((string) ($person['email'] ?? ''));
            $personName = flow_inkorg_klassning_name_key((string) ($person['name'] ?? ''));
            if ($personName !== '') {
                $names[$personName] = true;
            }
        }
    }
    if (function_exists('flow_gp_staff_emails')) {
        foreach (array_keys(flow_gp_staff_emails()) as $email) {
            $addEmail((string) $email);
        }
    }
    if (function_exists('flow_system_mail_address')) {
        foreach (flow_company_scan_ids() as $company) {
            $addEmail(flow_system_mail_address($company));
        }
    }
    if (function_exists('flow_auto_selftest_addresses')) {
        foreach (flow_auto_selftest_addresses() as $one) {
            $addEmail((string) $one);
        }
    }
    $sets = ['domains' => $domains, 'emails' => $emails, 'names' => $names];

    return $sets;
}

function flow_inkorg_klassning_email(string $email): string
{
    $email = trim($email);
    if (preg_match('/<([^>]+)>/', $email, $m) === 1) {
        $email = trim($m[1]);
    }

    return mb_strtolower($email);
}

function flow_inkorg_klassning_staff_address(string $email): bool
{
    $email = flow_inkorg_klassning_email($email);
    if ($email === '' || !str_contains($email, '@')) {
        return false;
    }
    if (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        return true;
    }
    $sets = flow_inkorg_klassning_staff_sets();
    if (isset($sets['emails'][$email])) {
        return true;
    }
    $domain = (string) substr(strrchr($email, '@') ?: '', 1);

    return $domain !== '' && isset($sets['domains'][$domain]);
}

function flow_inkorg_klassning_name_key(string $name): string
{
    $name = mb_strtolower(trim($name));
    $name = strtr($name, ['ä' => 'a', 'å' => 'a', 'ö' => 'o', 'é' => 'e']);
    $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

    return trim($name);
}

/** Bolagsnamn från katalogen, plus varianten med AB. Bara exakt träff. */
function flow_inkorg_klassning_company_name_keys(): array
{
    if (isset($GLOBALS['_FLOW_KLASSNING_COMPANY_KEYS']) && is_array($GLOBALS['_FLOW_KLASSNING_COMPANY_KEYS'])) {
        return $GLOBALS['_FLOW_KLASSNING_COMPANY_KEYS'];
    }
    $keys = [];
    if (function_exists('flow_company_catalog')) {
        foreach (flow_company_catalog() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mail = flow_inkorg_klassning_name_key((string) ($row['mail_name'] ?? ''));
            if ($mail === '') {
                continue;
            }
            $keys[] = $mail;
            $keys[] = $mail . ' ab';
        }
    }

    $keys = array_values(array_unique($keys));
    $GLOBALS['_FLOW_KLASSNING_COMPANY_KEYS'] = $keys;

    return $keys;
}

function flow_inkorg_klassning_staff_name(string $name): bool
{
    $key = flow_inkorg_klassning_name_key($name);
    if ($key === '') {
        return false;
    }

    return isset(flow_inkorg_klassning_staff_sets()['names'][$key]);
}

function flow_inkorg_klassning_test_sender(array $msg): bool
{
    $name = (string) ($msg['from_name'] ?? '');
    if (function_exists('flow_test_lead_name_reason') && flow_test_lead_name_reason($name) !== '') {
        return true;
    }
    $from = (string) ($msg['from'] ?? '');

    return function_exists('flow_test_lead_email_reason') && flow_test_lead_email_reason($from) !== '';
}

/** Avdelningsnamn hos en leverantör, till exempel Export Sales. Ingen kundfråga. */
function flow_inkorg_klassning_supplier_name(string $name): bool
{
    return preg_match('/\b(?:export|sales|inköp|inkop|purchasing|procurement|order(?:desk)?|invoice|faktura|accounts|finance|ekonomi)\b/iu', $name) === 1;
}

function flow_inkorg_klassning_supplier_quiet(array $msg): bool
{
    return flow_inkorg_klassning_cached('quiet', $msg, flow_inkorg_klassning_supplier_quiet_body(...));
}

function flow_inkorg_klassning_supplier_quiet_body(array $msg): bool
{
    if (flow_inkorg_klassning_own($msg) || flow_inkorg_klassning_lead_sender($msg) || flow_inkorg_klassning_backorder($msg)) {
        return false;
    }
    if (!flow_inkorg_klassning_supplier_name((string) ($msg['from_name'] ?? ''))) {
        return false;
    }

    return preg_match('/defekt|återmonter|atermonter|trasig|fungerar\s+inte/iu', flow_inkorg_klassning_blob($msg)) !== 1;
}

/**
 * Nyhetsbrev utan modellklass: List-Unsubscribe, avregistreringslänk, massutskick eller no-reply.
 * Köpt lead, privatperson, egen avsändare, restnoterat, kvitto och orderbekräftelse ingår inte.
 */
function flow_inkorg_klassning_newsletter(array $msg): bool
{
    if (flow_inkorg_klassning_lead_sender($msg) || flow_inkorg_klassning_own($msg) || flow_inkorg_klassning_supplier_quiet($msg) || flow_inkorg_klassning_private_person($msg)) {
        return false;
    }
    if (flow_inkorg_klassning_backorder($msg)) {
        return false;
    }
    if (function_exists('flow_inkorg_is_fortnox_system') && flow_inkorg_is_fortnox_system($msg)) {
        return false;
    }
    if (function_exists('flow_inkorg_order_confirmation')) {
        $order = flow_inkorg_order_confirmation($msg);
        if (!empty($order['confirm'])) {
            return false;
        }
    }
    if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg)) {
        return false;
    }
    if (function_exists('flow_inkorg_purchase_bulk') && flow_inkorg_purchase_bulk($msg)) {
        return true;
    }
    $from = (string) ($msg['from'] ?? '');
    if (function_exists('flow_inkorg_purchase_noreply') && flow_inkorg_purchase_noreply($from)) {
        return true;
    }
    if (function_exists('flow_lead_noreply_local') && flow_lead_noreply_local($from)) {
        return true;
    }

    if (flow_inkorg_klassning_bulk_sender_domain($msg)) {
        return true;
    }

    return preg_match('/\b(?:unsubscribe|avregistrera|avprenumerera|avsluta prenumeration\w*|avsluta nyhetsbrev|avanmäl\w*|opt[- ]?out|list-unsubscribe)\b/iu', flow_inkorg_klassning_blob($msg)) === 1;
}

/** Transaktionsord i ämne eller text (order, faktura, föranmälan, RMA, offert, invoice …): skyddar mot avsändarregeln. */
function flow_inkorg_klassning_transaction_text(array $msg): bool
{
    return preg_match('/order|kvitto|faktura|leverans|föranmälan|\brma\b|ärende|bokning|offert|förfrågan|anslutning|avtal|kredit|ränta|beställ|signer|invoice|payment|shipment|receipt|quote|delivery/u', flow_inkorg_klassning_blob($msg)) === 1;
}

/**
 * Utskickssubdomän (mailing(s)/newsletter(s)/nyhetsbrev/campaign(s)/marketing/email/e-post/news/nl).
 * Alla prefix kräver en otvetydig kampanjsignal i ämnet, inga transaktionsord i ämne eller text och inget köpintresse.
 * Prefixet måste vara en subdomän: minst två led efter det, där ett offentligt suffix som co.uk räknas som ett led.
 * Svar/vidarebefordringar (re:, sv:, fw:, fwd:, vb:) och ämnen med frågetecken räknas aldrig.
 * Känd kontakt och privatperson stoppas redan före anropet (private_person).
 */
function flow_inkorg_klassning_bulk_sender_domain(array $msg): bool
{
    $from = (string) ($msg['from'] ?? '');
    $host = mb_strtolower((string) substr((string) strrchr(trim($from), '@'), 1));
    $host = rtrim(trim($host, "> \t"), '.');
    if (preg_match('/^(?:mailings?|newsletters?|nyhetsbrev|campaigns?|marketing|email|e-?posts?|news|nl)\.[a-z0-9-]+\.[a-z0-9.-]+$/', $host) !== 1) {
        return false;
    }
    // shortcut: kort lista över offentliga suffix i två led, inte hela Public Suffix List; lägg till fler om en ny träffar fel.
    $suffixLabels = preg_match('/\.(?:co|com|org|net|ac|gov|edu|ltd|plc)\.[a-z0-9-]+$/', $host) === 1 ? 2 : 1;
    if (count(explode('.', $host)) < 2 + $suffixLabels) {
        return false;
    }
    $subject = mb_strtolower((string) ($msg['subject'] ?? ''));
    // Svar, vidarebefordringar och frågor är inga massutskick.
    if (preg_match('/^\s*(?:(?:re|sv|fwd?|vb)\s*:\s*)+/u', $subject) === 1 || str_contains($subject, '?')) {
        return false;
    }
    if (preg_match('/black friday|bläck friday|cyber monday|\brea\b|fynda|upp till \d+\s?% rabatt|kampanj/u', $subject) !== 1) {
        return false;
    }
    if (flow_inkorg_klassning_transaction_text($msg)) {
        return false;
    }

    // Ett köpintresse («vill ha solceller») från en person på en utskickssubdomän är aldrig skräp.
    return !(function_exists('flow_inkorg_purchase_offer_product') && flow_inkorg_purchase_offer_product($msg) !== '');
}

/** Skriver om etiketten på ett redan sparat mejl. Ingen JSON-fil här. */
function flow_inkorg_klassning_stamp(string $mid, string $type, string $intent, string $offer, bool $forceOffer = false): void
{
    if ($mid === '' || !function_exists('flow_inkorg_update')) {
        return;
    }
    flow_inkorg_update($mid, static function (array $message) use ($type, $intent, $offer, $forceOffer): array {
        $labels = (array) ($message['labels'] ?? []);
        if ($type !== '') {
            $labels['type'] = $type;
        }
        if ($intent !== '') {
            $labels['intent'] = $intent;
        }
        if ($offer !== '' || $forceOffer) {
            $labels['offer'] = $offer;
        }
        if ($type === 'Skräp' || $type === 'Ny lead') {
            $labels['confidence'] = max(90, (int) ($labels['confidence'] ?? 0));
            $labels['needs_review'] = false;
        }
        $message['labels'] = $labels;

        return $message;
    });
}

/** Köpt lead blir Ny lead med offert, så befintlig offertväg kan ta vid. */
function flow_inkorg_klassning_as_lead(array $msg): array
{
    if (!flow_inkorg_klassning_lead_sender($msg)) {
        return $msg;
    }
    $labels = (array) ($msg['labels'] ?? []);
    if (function_exists('flow_auto_classify_failed') && flow_auto_classify_failed($labels) && function_exists('flow_auto_classify_mark_unclassified')) {
        $clean = flow_auto_classify_mark_unclassified($labels);
        $msg['labels'] = $clean;
        $mid = (string) ($msg['id'] ?? '');
        if ($mid !== '' && function_exists('flow_inkorg_update')) {
            flow_inkorg_update($mid, static function (array $message) use ($clean): array {
                if (function_exists('flow_auto_classify_hand_sorted') && flow_auto_classify_hand_sorted($message)) {
                    return $message;
                }
                $message['labels'] = $clean;

                return $message;
            });
        }

        return $msg;
    }
    $labels = (array) ($msg['labels'] ?? []);
    $own = function_exists('flow_lead_message_is_own') && flow_lead_message_is_own($msg);
    $leadKind = $own ? 'eget' : 'kopt';
    $src = (string) ($labels['source'] ?? '');
    $offer = flow_inkorg_klassning_lead_offer($msg);
    $grokProduct = function_exists('flow_lead_grok_product_exclusive') ? flow_lead_grok_product_exclusive($labels) : '';
    if ($grokProduct !== '' && $offer !== $grokProduct) {
        $offer = $grokProduct;
    }
    $typeNow = (string) ($labels['type'] ?? '');
    $silent = $src === 'llm' || (function_exists('flow_inkorg_model_missed') && flow_inkorg_model_missed($labels));
    $canFill = $offer !== '' && in_array($typeNow, ['', 'Oklassad', 'Ny lead'], true);
    $already = $typeNow === 'Ny lead' && (string) ($labels['intent'] ?? '') === 'kop' && (string) ($labels['offer'] ?? '') === $offer && (string) ($labels['lead'] ?? '') === $leadKind;
    if ($silent && (!$canFill || $already)) {
        if ($own && (string) ($labels['lead'] ?? '') !== 'eget') {
            $labels['lead'] = 'eget';
            $msg['labels'] = $labels;
            $mid = (string) ($msg['id'] ?? '');
            if ($mid !== '' && function_exists('flow_inkorg_update')) {
                flow_inkorg_update($mid, static function (array $message): array {
                    $stored = (array) ($message['labels'] ?? []);
                    $stored['lead'] = 'eget';
                    $message['labels'] = $stored;

                    return $message;
                });
            }
        }

        return $msg;
    }
    if ((string) ($labels['type'] ?? '') === 'Ny lead' && (string) ($labels['intent'] ?? '') === 'kop' && $offer !== '' && (string) ($labels['offer'] ?? '') === $offer && (string) ($labels['lead'] ?? '') === $leadKind) {
        return $msg;
    }
    $labels['type'] = 'Ny lead';
    $labels['intent'] = 'kop';
    $labels['lead'] = $leadKind;
    if ($offer !== '') {
        $labels['offer'] = $offer;
    }
    $labels['confidence'] = max(90, (int) ($labels['confidence'] ?? 0));
    $labels['needs_review'] = false;
    $msg['labels'] = $labels;
    $mid = (string) ($msg['id'] ?? '');
    flow_inkorg_klassning_stamp($mid, 'Ny lead', 'kop', $offer);
    if ($mid !== '' && function_exists('flow_inkorg_update')) {
        flow_inkorg_update($mid, static function (array $message) use ($leadKind): array {
            $stored = (array) ($message['labels'] ?? []);
            $stored['lead'] = $leadKind;
            $message['labels'] = $stored;

            return $message;
        });
    }

    return $msg;
}

function flow_inkorg_klassning_view_name(array $thread): string
{
    if ((string) ($thread['status'] ?? '') === 'closed' || flow_inkorg_in_historik($thread)) {
        return 'historik';
    }
    if (flow_inkorg_folder_thread($thread, 'information')) {
        return 'information';
    }
    if (flow_inkorg_folder_thread($thread, 'service')) {
        return 'service';
    }
    if (flow_inkorg_folder_thread($thread, 'inkorg')) {
        return 'inkorg';
    }

    return 'alla';
}

function flow_inkorg_klassning_thread_time(array $thread): int
{
    $best = 0;
    foreach (['updated_at', 'created_at'] as $key) {
        $ts = strtotime((string) ($thread[$key] ?? ''));
        if ($ts !== false && $ts > $best) {
            $best = $ts;
        }
    }
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        if (!is_array($message)) {
            continue;
        }
        $ts = strtotime((string) ($message['received_at'] ?? $message['date'] ?? ''));
        if ($ts !== false && $ts > $best) {
            $best = $ts;
        }
    }

    return $best;
}

function flow_inkorg_klassning_reclassify_dry(array $in): bool
{
    if (!array_key_exists('dry', $in)) {
        return true;
    }
    $dry = $in['dry'];

    return !($dry === false || $dry === 0 || $dry === '0' || $dry === 0.0);
}

function flow_inkorg_klassning_reclassify_days(array $in): int
{
    if (!array_key_exists('days', $in) || $in['days'] === '' || $in['days'] === null) {
        return 30;
    }
    $n = (int) $in['days'];
    if ($n < 1) {
        return 30;
    }

    return min(90, $n);
}

function flow_inkorg_klassning_reclassify_company(array $in): string
{
    $company = mb_strtolower(trim((string) ($in['company'] ?? '')));
    if ($company === 'branch') {
        return 'branch';
    }
    if ($company === '' || in_array($company, flow_company_scan_ids(), true)) {
        return $company;
    }

    return '';
}

/**
 * @return array{status:string,type:string,intent:string,offer:string,via:string,remind:bool}|null
 */
/** Webhook-lead från Omtago. Tråd-id omc* eller källa omtago. Aldrig egen post. */
function flow_inkorg_klassning_omtago_msg(array $msg): bool
{
    if ((string) ($msg['source'] ?? '') === 'omtago') {
        return true;
    }
    foreach (['thread_id', 'id'] as $key) {
        if (str_starts_with((string) ($msg[$key] ?? ''), 'omc')) {
            return true;
        }
    }

    return false;
}

function flow_inkorg_klassning_omtago_lead(array $thread, array $msg): bool
{
    if (str_starts_with((string) ($thread['id'] ?? ''), 'omc')) {
        return true;
    }
    if ((string) ($thread['lead_source'] ?? '') === 'omtago' || (string) ($thread['source'] ?? '') === 'omtago') {
        return true;
    }
    if (flow_inkorg_klassning_omtago_msg($msg)) {
        return true;
    }
    foreach ((array) ($thread['messages'] ?? []) as $message) {
        if (is_array($message) && flow_inkorg_klassning_omtago_msg($message)) {
            return true;
        }
    }

    return false;
}

/**
 * Påminnelse kopplad till ärendet. E-postträff på en annan kund räknas inte.
 *
 * @return array<string, true>
 */
function flow_inkorg_klassning_reclassify_reminder_ids(): array
{
    if (isset($GLOBALS['_FLOW_KLASSNING_REMINDER_IDS']) && is_array($GLOBALS['_FLOW_KLASSNING_REMINDER_IDS'])) {
        return $GLOBALS['_FLOW_KLASSNING_REMINDER_IDS'];
    }
    $ids = [];
    if (function_exists('flow_list_reminders') && function_exists('flow_store')) {
        try {
            foreach (flow_list_reminders(flow_store(), true) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $tid = trim((string) ($row['thread_id'] ?? ''));
                if ($tid !== '') {
                    $ids[$tid] = true;
                }
            }
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $GLOBALS['_FLOW_KLASSNING_REMINDER_IDS'] = $ids;

    return $ids;
}

function flow_inkorg_klassning_reclassify_protected(array $thread): bool
{
    if (function_exists('flow_inkorg_quote_sent_in_thread') && flow_inkorg_quote_sent_in_thread($thread)) {
        return true;
    }
    $tid = (string) ($thread['id'] ?? '');

    return $tid !== '' && isset(flow_inkorg_klassning_reclassify_reminder_ids()[$tid]);
}

/**
 * inkorg.reclassify får inte stänga ett öppet ärende.
 * Produkt och ansvarig rörs inte när offert är skickad eller en påminnelse finns.
 * Det som får göras är Skräp eller Oklassad → Ny lead, och ärendet lämnas öppet.
 * Omtago omc* klassas aldrig som egen post.
 *
 * @param array{status:string,type:string,intent:string,offer:string,via:string,remind:bool} $decision
 * @return array{status:string,type:string,intent:string,offer:string,via:string,remind:bool}|null
 */
function flow_inkorg_klassning_reclassify_guard(array $thread, array $msg, array $decision): ?array
{
    $labels = (array) ($msg['labels'] ?? []);
    $oldType = trim((string) ($labels['type'] ?? ''));
    if ($oldType === '') {
        $oldType = 'Oklassad';
    }
    $oldOffer = (string) ($labels['offer'] ?? '');
    $oldIntent = (string) ($labels['intent'] ?? '');
    $open = (string) ($thread['status'] ?? '') === 'open';
    $upgrade = in_array($oldType, ['Skräp', 'Oklassad'], true) && (string) ($decision['type'] ?? '') === 'Ny lead';
    $protected = flow_inkorg_klassning_reclassify_protected($thread);
    if (flow_inkorg_klassning_omtago_lead($thread, $msg) && (string) ($decision['via'] ?? '') === 'egen') {
        return null;
    }
    if ($open && (string) ($decision['status'] ?? '') === 'closed' && !$upgrade) {
        return null;
    }
    if ($open && $upgrade) {
        $decision['status'] = 'open';
        $decision['via'] = 'kop-oppen';
    }
    if ($protected) {
        $decision['offer'] = $oldOffer;
        $decision['remind'] = false;
        if (!$upgrade) {
            $decision['type'] = trim((string) ($labels['type'] ?? ''));
            $decision['intent'] = $oldIntent;
            if ($open) {
                $decision['status'] = 'open';
            }
        }
    }

    return $decision;
}

function flow_inkorg_klassning_decide(array $thread, array $msg): ?array
{
    $route = flow_inkorg_klassning_route($msg);
    if ($route === 'egen' && flow_inkorg_klassning_omtago_lead($thread, $msg)) {
        $route = 'inkorg';
    }
    $labels = (array) ($msg['labels'] ?? []);
    $type = trim((string) ($labels['type'] ?? ''));
    $closed = (string) ($thread['status'] ?? '') === 'closed' || flow_inkorg_in_historik($thread);
    if ($route === 'skrap') {
        return ['status' => 'closed', 'type' => 'Skräp', 'intent' => 'skrap', 'offer' => (string) ($labels['offer'] ?? ''), 'via' => 'skrap', 'remind' => false];
    }
    if ($route === 'kop') {
        $offer = flow_inkorg_klassning_lead_sender($msg) ? flow_inkorg_klassning_lead_offer($msg) : flow_inkorg_klassning_kop_offer($msg);
        if ($offer === '') {
            $offer = flow_inkorg_klassning_kop_offer($msg);
        }

        return ['status' => 'closed', 'type' => 'Ny lead', 'intent' => 'kop', 'offer' => $offer, 'via' => 'kop-omklass', 'remind' => true];
    }
    if ($route === 'egen') {
        return ['status' => 'closed', 'type' => 'Oklassad', 'intent' => '', 'offer' => '', 'via' => 'egen', 'remind' => false];
    }
    if ($route === 'information' && flow_inkorg_klassning_supplier_quiet($msg)) {
        return ['status' => 'open', 'type' => 'Information', 'intent' => 'information', 'offer' => '', 'via' => 'information', 'remind' => false];
    }
    if ($route === 'information') {
        // Redan stängd historik öppnas inte igen. Öppen information ligger kvar i mappen Information.
        if ($closed) {
            return null;
        }

        return ['status' => 'open', 'type' => 'Information', 'intent' => 'information', 'offer' => '', 'via' => 'information', 'remind' => false];
    }
    if ($closed && !in_array($type, ['Information', ''], true)) {
        return null;
    }
    if ($closed && !flow_inkorg_klassning_customer_mail($msg)) {
        return null;
    }

    return ['status' => 'open', 'type' => $type, 'intent' => (string) ($labels['intent'] ?? ''), 'offer' => (string) ($labels['offer'] ?? ''), 'via' => '', 'remind' => false];
}

function flow_inkorg_klassning_log_pdo(): ?PDO
{
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable $e) {
        unset($e);

        return null;
    }
    if (!$store instanceof FlowPdoStore) {
        return null;
    }
    $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
    if (function_exists('flow_ensure_inbox_klassning_log')) {
        flow_ensure_inbox_klassning_log($store->pdo(), $driver);
    }

    return $store->pdo();
}

function flow_inkorg_klassning_log_write(string $batch, array $row): void
{
    $pdo = flow_inkorg_klassning_log_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    InboxRestRepository::klassningInsert($pdo, [
        date('Y-m-d H:i:s'),
        mb_substr($batch, 0, 40),
        mb_substr((string) ($row['thread_id'] ?? ''), 0, 64),
        mb_substr((string) ($row['message_id'] ?? ''), 0, 64),
        mb_substr((string) ($row['old_status'] ?? ''), 0, 32),
        mb_substr((string) ($row['new_status'] ?? ''), 0, 32),
        mb_substr((string) ($row['old_type'] ?? ''), 0, 64),
        mb_substr((string) ($row['new_type'] ?? ''), 0, 64),
        mb_substr((string) ($row['old_intent'] ?? ''), 0, 32),
        mb_substr((string) ($row['new_intent'] ?? ''), 0, 32),
        mb_substr((string) ($row['old_offer'] ?? ''), 0, 32),
        mb_substr((string) ($row['new_offer'] ?? ''), 0, 32),
        mb_substr((string) ($row['old_hook'] ?? ''), 0, 64),
        mb_substr((string) ($row['new_hook'] ?? ''), 0, 64),
        mb_substr((string) ($row['old_view'] ?? ''), 0, 32),
        mb_substr((string) ($row['new_view'] ?? ''), 0, 32),
        (int) ($row['reminder_id'] ?? 0),
        !empty($row['dry']) ? 1 : 0,
    ]);
}

function flow_inkorg_klassning_log_reminder(string $batch, string $tid, int $reminderId): void
{
    $pdo = flow_inkorg_klassning_log_pdo();
    if (!$pdo instanceof PDO || $reminderId < 1 || $tid === '') {
        return;
    }
    InboxRestRepository::klassningSetReminder($pdo, $reminderId, $batch, $tid);
}

/**
 * inkorg.reclassify. dry=1 (standard) och days=30.
 * dry=0 stänger aldrig ett öppet ärende och byter inte produkt eller ansvarig
 * när offert är skickad eller en påminnelse finns. Skräp/Oklassad får bli Ny lead och lämnas öppet.
 * Inget utskick.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
/** Spärr runt omklassning. Släpps i finally. Påminnelse får skapas, inget utskick. */
function flow_inkorg_klassning_no_send(?bool $on = null): bool
{
    if ($on === true) {
        $GLOBALS['_FLOW_KLASSNING_NO_SEND'] = (int) ($GLOBALS['_FLOW_KLASSNING_NO_SEND'] ?? 0) + 1;

        return true;
    }
    if ($on === false) {
        $left = (int) ($GLOBALS['_FLOW_KLASSNING_NO_SEND'] ?? 0) - 1;
        if ($left <= 0) {
            unset($GLOBALS['_FLOW_KLASSNING_NO_SEND']);

            return false;
        }
        $GLOBALS['_FLOW_KLASSNING_NO_SEND'] = $left;

        return true;
    }

    return (int) ($GLOBALS['_FLOW_KLASSNING_NO_SEND'] ?? 0) > 0;
}

function flow_inkorg_klassning_reclassify(array $in): array
{
    $dry = flow_inkorg_klassning_reclassify_dry($in);
    if (!$dry) {
        flow_inkorg_klassning_no_send(true);
    }
    try {
        return flow_inkorg_klassning_reclassify_body($in);
    } finally {
        if (!$dry) {
            flow_inkorg_klassning_no_send(false);
        }
    }
}

function flow_inkorg_klassning_reclassify_body(array $in): array
{
    $dry = flow_inkorg_klassning_reclassify_dry($in);
    $days = flow_inkorg_klassning_reclassify_days($in);
    $company = flow_inkorg_klassning_reclassify_company($in);
    $cut = time() - $days * 86400;
    $batch = date('YmdHis') . bin2hex(random_bytes(3));
    $rows = [];
    $changed = 0;
    unset($GLOBALS['_FLOW_KLASSNING_KNOWN'], $GLOBALS['_FLOW_KLASSNING_CONTACT_SQL'], $GLOBALS['_FLOW_KLASSNING_REMINDER_IDS']);
    if (!function_exists('flow_inkorg_threads')) {
        return ['ok' => false, 'error' => 'ingen inkorg', 'dry' => $dry ? 1 : 0, 'days' => $days, 'company' => $company, 'rows' => [], 'changed' => 0];
    }
    $prefetch = [];
    foreach (flow_inkorg_threads() as $thread) {
        if (is_array($thread)) {
            $prefetch[] = $thread;
        }
    }
    flow_inkorg_klassning_contacts_prefetch($prefetch, false);
    foreach ($prefetch as $thread) {
        if (!is_array($thread) || !empty($thread['deleted'])) {
            continue;
        }
        $status = (string) ($thread['status'] ?? '');
        if (!in_array($status, ['open', 'closed'], true)) {
            continue;
        }
        $when = flow_inkorg_klassning_thread_time($thread);
        if ($when < $cut) {
            continue;
        }
        if ($company !== '' && function_exists('flow_inkorg_thread_company') && flow_inkorg_thread_company($thread) !== $company) {
            continue;
        }
        $msg = flow_inkorg_klassning_face($thread);
        if ($msg === []) {
            continue;
        }
        $labels = (array) ($msg['labels'] ?? []);
        if ((string) ($labels['source'] ?? '') === 'manual') {
            continue;
        }
        $decision = flow_inkorg_klassning_decide($thread, $msg);
        if ($decision === null) {
            continue;
        }
        $decision = flow_inkorg_klassning_reclassify_guard($thread, $msg, $decision);
        if ($decision === null) {
            continue;
        }
        $oldType = trim((string) ($labels['type'] ?? ''));
        $oldIntent = (string) ($labels['intent'] ?? '');
        $oldOffer = (string) ($labels['offer'] ?? '');
        $oldView = flow_inkorg_klassning_view_name($thread);
        $projected = $thread;
        $projected['status'] = $decision['status'];
        $projectedLabels = (array) ($projected['labels'] ?? []);
        if ((string) $decision['type'] !== '') {
            $projectedLabels['type'] = (string) $decision['type'];
        }
        $projected['labels'] = $projectedLabels;
        if ($decision['status'] === 'open') {
            unset($projected['hook_closed']);
        }
        $newView = flow_inkorg_klassning_view_name($projected);
        $same = $status === $decision['status']
            && $oldType === $decision['type']
            && $oldIntent === $decision['intent']
            && $oldOffer === (string) $decision['offer']
            && $oldView === $newView;
        if ($same) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        $mid = (string) ($msg['id'] ?? '');
        $oldHook = '';
        if (function_exists('flow_inkorg_thread_meta')) {
            $oldHook = (string) (flow_inkorg_thread_meta($tid)['hook_closed'] ?? '');
        }
        $row = [
            'thread_id' => $tid,
            'message_id' => $mid,
            'old' => $oldView,
            'new' => $newView,
            'old_status' => $status,
            'new_status' => $decision['status'],
            'old_type' => $oldType === '' ? 'Oklassad' : $oldType,
            'new_type' => $decision['type'] === '' ? 'Oklassad' : $decision['type'],
            'old_intent' => $oldIntent,
            'new_intent' => $decision['intent'],
            'old_offer' => $oldOffer,
            'new_offer' => (string) $decision['offer'],
            'old_hook' => $oldHook,
            'new_hook' => $decision['status'] === 'closed' ? (string) $decision['via'] : '',
            'old_view' => $oldView,
            'new_view' => $newView,
            'route' => flow_inkorg_klassning_route($msg),
            'would_send' => false,
            'would_remind' => false,
            'remind' => !empty($decision['remind']) ? 1 : 0,
            'dry' => $dry ? 1 : 0,
            'reminder_id' => 0,
        ];
        $rows[] = $row;
        if ($dry) {
            continue;
        }
        flow_inkorg_klassning_log_write($batch, $row);
        $changed++;
        if ($decision['type'] !== $oldType || $decision['intent'] !== $oldIntent || (string) $decision['offer'] !== $oldOffer) {
            flow_inkorg_klassning_stamp($mid, (string) $decision['type'], (string) $decision['intent'], (string) $decision['offer'], true);
        }
        if ($decision['status'] === 'closed' && $status !== 'closed') {
            flow_inkorg_klassning_close($tid, (string) $decision['via']);
        } elseif ($decision['status'] === 'open' && $status !== 'open') {
            flow_inkorg_thread_write($tid, static function (array $t): array {
                $t['status'] = 'open';
                unset($t['hook_closed']);
                $t['hook_reopened_at'] = date('c');

                return $t;
            });
        }
        if (!empty($decision['remind']) && function_exists('flow_lead_process') && function_exists('flow_inkorg_threads')) {
            $fresh = null;
            foreach (flow_inkorg_threads() as $again) {
                if (is_array($again) && (string) ($again['id'] ?? '') === $tid) {
                    $fresh = $again;
                    break;
                }
            }
            if (is_array($fresh)) {
                try {
                    $lead = flow_lead_process($fresh, true);
                    $reminderId = (int) ($lead['reminder'] ?? 0);
                    if ($reminderId > 0 && !empty($lead['reminder_created'])) {
                        flow_inkorg_klassning_log_reminder($batch, $tid, $reminderId);
                    }
                } catch (Throwable $e) {
                    unset($e);
                }
            }
        }
    }

    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'days' => $days,
        'company' => $company,
        'batch' => $dry ? '' : $batch,
        'rows' => $rows,
        'changed' => $dry ? 0 : $changed,
        'sent' => 0,
    ];
}

/**
 * Ångrar senaste wet-körningen av inkorg.reclassify. Skickar inget.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_klassning_reclassify_undo(array $in): array
{
    flow_inkorg_klassning_no_send(true);
    try {
        return flow_inkorg_klassning_reclassify_undo_body($in);
    } finally {
        flow_inkorg_klassning_no_send(false);
    }
}

function flow_inkorg_klassning_reclassify_undo_body(array $in): array
{
    $pdo = flow_inkorg_klassning_log_pdo();
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'ingen logg', 'undone' => 0];
    }
    $batch = trim((string) ($in['batch'] ?? ''));
    if ($batch === '') {
        $found = InboxRestRepository::klassningLatestBatch($pdo);
        $batch = is_array($found) ? (string) ($found['batch'] ?? '') : '';
    }
    if ($batch === '') {
        return ['ok' => true, 'batch' => '', 'undone' => 0, 'sent' => 0];
    }
    $n = 0;
    foreach (InboxRestRepository::klassningOpenRows($pdo, $batch) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tid = (string) ($row['thread_id'] ?? '');
        $mid = (string) ($row['message_id'] ?? '');
        $oldType = (string) ($row['old_type'] ?? '');
        if ($mid !== '') {
            flow_inkorg_klassning_stamp($mid, $oldType, (string) ($row['old_intent'] ?? ''), (string) ($row['old_offer'] ?? ''), true);
        }
        $oldStatus = (string) ($row['old_status'] ?? 'open');
        $oldHook = (string) ($row['old_hook'] ?? '');
        if ($tid !== '' && in_array($oldStatus, ['open', 'closed'], true)) {
            flow_inkorg_thread_write($tid, static function (array $t) use ($oldStatus, $oldHook): array {
                $t['status'] = $oldStatus;
                if ($oldHook === '') {
                    unset($t['hook_closed']);
                } else {
                    $t['hook_closed'] = $oldHook;
                }
                if ($oldStatus === 'open') {
                    unset($t['hook_reopened_at']);
                }

                return $t;
            });
        }
        $reminderId = (int) ($row['reminder_id'] ?? 0);
        if ($reminderId > 0 && function_exists('flow_store')) {
            try {
                flow_store()->saveReminder($reminderId, ['deleted_at' => date('Y-m-d H:i:s')]);
            } catch (Throwable $e) {
                unset($e);
            }
        }
        $n++;
    }
    InboxRestRepository::klassningMarkUndone($pdo, $batch);

    return ['ok' => true, 'batch' => $batch, 'undone' => $n, 'sent' => 0];
}

/**
 * Texten som den fasta webbshopregeln läser. HTML blir vanlig text.
 */
function flow_form_order_blob(array $msg): string
{
    $text = trim((string) ($msg['subject'] ?? '')) . "\n"
        . (string) ($msg['body'] ?? '') . "\n"
        . (string) ($msg['body_text'] ?? '');
    if (str_contains($text, '<')) {
        $text = str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    }

    return $text;
}

/**
 * Avsändaren är Formulär FLOW. Wix-butikens mejl (stores-emails.com och
 * butik på wix.com) är inte det: de följer den betalda/obetalda butiksregeln.
 */
function flow_form_order_from_us(array $msg): bool
{
    foreach ([(string) ($msg['from'] ?? ''), (string) ($msg['envelope_from'] ?? '')] as $email) {
        if ($email !== '' && function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail(['from' => $email])) {
            return false;
        }
    }
    if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg)) {
        return false;
    }
    foreach ([(string) ($msg['from_name'] ?? ''), (string) ($msg['envelope_from_name'] ?? '')] as $name) {
        $name = mb_strtolower(trim($name));
        if ($name === 'formulär flow' || $name === 'formular flow') {
            return true;
        }
    }

    return false;
}

function flow_form_order_subject_number(string $subject): string
{
    if (preg_match('/^Ny beställning mottagen \(nr\. (\d+)\)/u', trim($subject), $m) === 1) {
        return $m[1];
    }

    return '';
}

/**
 * Wix-butikens order, oavsett betalstatus: Klarna, obetald eller betala senare.
 * Orderbekräftelse länkas till en order som redan finns. Avbruten och övergiven
 * varukorg är ingen lagd order.
 */
function flow_form_order_wix(array $msg): bool
{
    if (!function_exists('flow_lead_is_store_mail') || !flow_lead_is_store_mail($msg)) {
        return false;
    }
    $text = function_exists('flow_webshop_mail_text') ? flow_webshop_mail_text($msg) : flow_form_order_blob($msg);
    if (preg_match('/orderbekräftelse|order confirmation/iu', $text) === 1) {
        return false;
    }
    if (preg_match('/\b(avbruten|annullerad|makulerad|cancelled|canceled|övergiven|overgiven|abandoned)\b|övergiven varukorg|abandoned cart/iu', $text) === 1) {
        return false;
    }
    $number = function_exists('flow_webshop_mail_number') ? flow_webshop_mail_number($text) : '';
    if ($number === '') {
        $number = flow_form_order_subject_number((string) ($msg['subject'] ?? ''));
    }

    return $number !== '';
}

/**
 * Fast regel före xAI. Formulär FLOW med ämnet «Ny beställning mottagen (nr. 123)»,
 * eller en Wix-butiksorder med ordernummer. Betalstatus spelar ingen roll.
 * Brödtexten ensam räcker inte.
 */
function flow_form_order_match(array $msg): bool
{
    if (!empty($msg['junk'])) {
        return false; // skräppost blir aldrig en order
    }
    if (flow_form_order_subject_number((string) ($msg['subject'] ?? '')) !== '' && flow_form_order_from_us($msg)) {
        return true;
    }

    return flow_form_order_wix($msg);
}

function flow_form_order_offer(string $text): string
{
    $plain = function_exists('flow_ordrar_vunnen_strip_battery_to_solar')
        ? flow_ordrar_vunnen_strip_battery_to_solar($text)
        : mb_strtolower($text);
    $hits = function_exists('flow_ordrar_vunnen_kind_hits') ? flow_ordrar_vunnen_kind_hits($plain) : [];
    $hasSol = in_array('sol', $hits, true);
    $hasBat = in_array('batteri', $hits, true);
    if ($hasSol && $hasBat) {
        return 'sol+batteri';
    }
    if (in_array('laddbox', $hits, true)) {
        return 'laddbox';
    }
    if ($hasBat) {
        return 'batteri';
    }
    if ($hasSol) {
        return 'sol';
    }
    if (!function_exists('flow_webshop_kind')) {
        return '';
    }
    $kind = flow_webshop_kind(['lines' => [['title' => $text, 'options' => '', 'sku' => '']]]);

    return in_array($kind, ['laddbox', 'batteri', 'sol'], true) ? $kind : '';
}

/**
 * Ordernummer ur ämnet, kund ur «Kund:» och produkt ur ordertexten när den finns.
 *
 * @return array{number:string,email:string,name:string,phone:string,address:string,postal:string,city:string,offer:string,product_title:string,company:string}
 */
function flow_form_order_parse(array $msg): array
{
    $subject = trim((string) ($msg['subject'] ?? ''));
    $blob = flow_form_order_blob($msg);
    $rawBody = (string) ($msg['body'] ?? $msg['body_text'] ?? '');
    $plain = function_exists('flow_lead_customer_plain') ? flow_lead_customer_plain($rawBody) : $rawBody;
    $kund = function_exists('flow_lead_kund_line')
        ? flow_lead_kund_line($plain !== '' ? $plain : $blob)
        : ['name' => '', 'email' => '', 'phone' => ''];
    $cust = function_exists('flow_lead_customer')
        ? flow_lead_customer($msg)
        : ['name' => '', 'email' => '', 'phone' => '', 'address' => ''];
    $email = mb_strtolower(trim((string) ($kund['email'] ?? '')));
    if ($email === '') {
        $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    }
    if ($email !== '' && function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)) {
        $email = '';
    }
    $name = trim((string) ($kund['name'] ?? ''));
    if ($name === '' || str_contains($name, '@')) {
        $name = trim((string) ($cust['name'] ?? ''));
    }
    if ($name !== '' && function_exists('flow_auto_unresolved_name') && flow_auto_unresolved_name($name)) {
        $name = '';
    }
    $phone = trim((string) ($kund['phone'] ?? ''));
    if ($phone === '') {
        $phone = trim((string) ($cust['phone'] ?? ''));
    }
    if (function_exists('flow_webshop_reminder_phone')) {
        $phone = flow_webshop_reminder_phone($phone);
    }
    $address = trim((string) ($cust['address'] ?? ''));
    $parsedAddr = function_exists('flow_kontakt_parse_address')
        ? flow_kontakt_parse_address($address)
        : ['postal' => '', 'city' => ''];
    if (function_exists('flow_webshop_mail_party')) {
        $party = flow_webshop_mail_party($blob);
        if ($party['name'] !== '' && trim((string) ($kund['name'] ?? '')) === '') {
            $name = $party['name'];
        }
        if ($party['street'] !== '') {
            $address = $party['address'];
            $parsedAddr['postal'] = $party['postal'];
            $parsedAddr['city'] = $party['city'];
        }
        if ($party['email'] !== '' && ($email === '' || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($email)))) {
            $email = $party['email'];
        }
        if ($party['phone'] !== '' && $phone === '') {
            $phone = function_exists('flow_webshop_reminder_phone') ? flow_webshop_reminder_phone($party['phone']) : $party['phone'];
        }
    }
    $number = flow_form_order_subject_number($subject);
    if ($number === '' && function_exists('flow_webshop_mail_number')) {
        $number = flow_webshop_mail_number($blob);
    }
    $title = '';
    if (function_exists('flow_webshop_mail_lines')) {
        foreach (flow_webshop_mail_lines($blob) as $line) {
            $title = trim((string) ($line['title'] ?? ''));
            if ($title !== '') {
                break;
            }
        }
    }
    $company = function_exists('flow_webshop_mail_company') ? flow_webshop_mail_company($msg) : flow_company_fallback();

    return [
        'number' => $number,
        'email' => $email,
        'name' => $name,
        'phone' => $phone,
        'address' => $address,
        'postal' => trim((string) ($parsedAddr['postal'] ?? '')),
        'city' => trim((string) ($parsedAddr['city'] ?? '')),
        'offer' => flow_form_order_offer($blob),
        'product_title' => $title,
        'company' => flow_company_pick($company),
    ];
}

/**
 * Etikett till klassningen. Null när regeln inte träffar, så xAI får mejlet.
 *
 * @return array<string, mixed>|null
 */
function flow_form_order_labels(array $msg): ?array
{
    if (!flow_form_order_match($msg)) {
        return null;
    }
    $parsed = flow_form_order_parse($msg);
    $labels = [
        'type' => 'Order',
        'action' => function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Order') : 'arkivera',
        'priority' => function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Order') : 4,
        'confidence' => 100,
        'source' => 'rule',
        'rule_id' => 'form-webbshoporder',
        'reason' => 'Webbshoporder',
        'intent' => '',
        'add_tags' => [],
    ];
    $offer = (string) $parsed['offer'];
    if ($offer !== '') {
        $labels['offer'] = $offer;
        $labels['product'] = [
            'laddbox' => 'elbilsladdare',
            'batteri' => 'batteri',
            'sol' => 'solceller',
            'sol+batteri' => 'solceller,batteri',
        ][$offer] ?? '';
    }

    return $labels;
}

function flow_form_order_existing(FlowStore $store, string $company, string $number): int
{
    if ($number === '') {
        return 0;
    }
    if (function_exists('flow_webshop_index_state')) {
        try {
            $state = flow_webshop_index_state($store, $company, $number);
        } catch (Throwable $e) {
            unset($e);
            $state = [];
        }
        $rid = (int) ($state['reminder_id'] ?? 0);
        if ($rid > 0 && is_array(flow_get_reminder($store, $rid))) {
            return $rid;
        }
    }
    $needle = 'Webbshoporder ' . $number;
    foreach (flow_list_reminders($store, true) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $note = (string) ($row['note'] ?? '');
        if (preg_match('/(?:^|\n)' . preg_quote($needle, '/') . '(?:\n|$)/', $note) === 1) {
            return (int) ($row['id'] ?? 0);
        }
    }

    return 0;
}

function flow_form_order_remember(FlowStore $store, string $company, string $number, int $rid): void
{
    if ($number === '' || $rid < 1 || !function_exists('flow_webshop_index_mutate') || !function_exists('flow_webshop_key')) {
        return;
    }
    $key = flow_webshop_key($company, $number);
    $entry = [
        'reminder_id' => $rid,
        'created_at' => function_exists('flow_now') ? flow_now() : date('c'),
        'wix_id' => '',
    ];
    try {
        flow_webshop_index_mutate(static function (array $fresh) use ($key, $entry, $store): array {
            $known = (int) (($fresh[$key]['reminder_id'] ?? 0));
            if ($known > 0 && $known !== (int) $entry['reminder_id'] && is_array(flow_get_reminder($store, $known))) {
                return $fresh;
            }
            $fresh[$key] = $entry;

            return $fresh;
        });
    } catch (Throwable $e) {
        unset($e);
    }
}

function flow_form_order_mark_won(FlowStore $store, array $row): array
{
    $rid = (int) ($row['id'] ?? 0);
    if ($rid < 1) {
        return ['ok' => false, 'reminder_id' => 0, 'error' => 'påminnelsen saknas'];
    }
    $tags = function_exists('flow_parse_tags') ? flow_parse_tags($row['tags'] ?? []) : [];
    if (!in_array('vunnen', $tags, true)) {
        $row = flow_toggle_reminder_tag($store, $rid, 'vunnen');
    }
    $source = flow_ordrar_vunnen_source($row);
    if (function_exists('flow_purchase_get') && flow_ordrar_vunnen_gaps($source, $row) === []) {
        flow_ordrar_backfill_vunnen($store, flow_reminder_company($row), false, $rid);
    }
    try {
        flow_ordrar_vunnen_from_tag($store, $row);
    } catch (Throwable $e) {
        $live = flow_get_reminder($store, $rid);
        $still = is_array($live) && in_array('vunnen', flow_parse_tags($live['tags'] ?? []), true);
        if ($still && function_exists('flow_purchase_get') && is_array(flow_purchase_get($rid))) {
            if (empty($live['completed_at'])) {
                flow_ordrar_vunnen_close_reminder($store, $rid);
            }

            return ['ok' => true, 'reminder_id' => $rid, 'error' => ''];
        }

        return ['ok' => false, 'reminder_id' => $rid, 'error' => $e->getMessage()];
    }

    return ['ok' => true, 'reminder_id' => $rid, 'error' => ''];
}

function flow_form_order_stamp(array $msg, array $parsed): void
{
    $id = (string) ($msg['id'] ?? '');
    if ($id === '' || !function_exists('flow_inkorg_update')) {
        return;
    }
    $offer = (string) ($parsed['offer'] ?? '');
    try {
        flow_inkorg_update($id, static function (array $m) use ($offer): array {
            $labels = (array) ($m['labels'] ?? []);
            $labels['type'] = 'Order';
            $labels['action'] = function_exists('flow_inkorg_derived_action') ? flow_inkorg_derived_action('Order') : 'arkivera';
            $labels['priority'] = function_exists('flow_inkorg_default_priority') ? flow_inkorg_default_priority('Order') : 4;
            $labels['source'] = 'rule';
            $labels['rule_id'] = 'form-webbshoporder';
            $labels['reason'] = 'Webbshoporder';
            $labels['confidence'] = 100;
            $labels['needs_review'] = false;
            $labels['intent'] = '';
            unset($labels['lead']);
            if ($offer !== '') {
                $labels['offer'] = $offer;
            }
            $m['labels'] = $labels;

            return $m;
        });
    } catch (Throwable $e) {
        unset($e);
    }
}

function flow_form_order_close_won(FlowStore $store, string $tid, int $rid, string $company): bool
{
    if ($rid < 1 || $tid === '') {
        return false;
    }
    $row = flow_get_reminder($store, $rid);
    if (!is_array($row) || !in_array('vunnen', flow_parse_tags($row['tags'] ?? []), true)) {
        return false;
    }
    $url = function_exists('flow_webshop_order_link') ? flow_webshop_order_link($rid, $company) : '';
    $note = $url !== '' ? "Vunnen.\n" . $url : 'Vunnen.';
    if (function_exists('flow_webshop_note_once')) {
        try {
            flow_webshop_note_once($tid, $note);
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if ((string) ($meta['status'] ?? '') !== 'closed' && function_exists('flow_inkorg_thread_set')) {
        try {
            flow_inkorg_thread_set($tid, 'closed', null);
        } catch (Throwable $e) {
            unset($e);

            return false;
        }
    }

    return true;
}

function flow_form_order_guard(string $number, callable $body): mixed
{
    $digits = preg_replace('/\D+/', '', $number) ?? '';
    if ($digits === '') {
        return $body();
    }
    $dir = function_exists('flow_data_dir') ? flow_data_dir() : sys_get_temp_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $fh = @fopen($dir . '/form-order-' . $digits . '.lock', 'c');
    if ($fh !== false) {
        flock($fh, LOCK_EX);
    }
    $pdo = null;
    $lockName = 'form_order_' . $digits;
    if (strlen($lockName) > 64) {
        $lockName = 'form_order_' . substr(hash('sha256', $digits), 0, 32);
    }
    $mysql = false;
    try {
        $store = null;
        try {
            $store = function_exists('flow_store') ? flow_store() : null;
        } catch (Throwable) {
            $store = null;
        }
        if ($store instanceof FlowPdoStore) {
            $pdo = $store->pdo();
            $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($mysql) {
                $stmt = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lockName) . ', 15)');
                $got = $stmt ? (int) $stmt->fetchColumn() : 0;
                if ($got !== 1) {
                    return [
                        'action' => 'skip',
                        'why' => 'orderlåset är upptaget',
                        'sent' => 0,
                        'number' => $digits,
                        'reminder_id' => 0,
                        'won' => false,
                    ];
                }
            }
        }

        return $body();
    } finally {
        if ($mysql && $pdo instanceof PDO) {
            try {
                $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockName) . ')');
            } catch (Throwable) {
            }
        }
        if (is_resource($fh)) {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}

function flow_form_order_act(array $msg): array
{
    $parsed = function_exists('flow_form_order_parse') ? flow_form_order_parse($msg) : ['number' => '', 'offer' => '', 'company' => flow_company_fallback(), 'email' => '', 'name' => '', 'phone' => '', 'address' => '', 'postal' => '', 'city' => '', 'product_title' => ''];
    $number = (string) ($parsed['number'] ?? '');
    flow_form_order_stamp($msg, $parsed);
    if ($number === '') {
        return ['action' => 'form_order', 'why' => 'saknar ordernummer', 'sent' => 0, 'reminder_id' => 0, 'won' => false, 'number' => ''];
    }

    return flow_form_order_guard($number, static function () use ($msg, $parsed, $number): array {
        return flow_form_order_act_held($msg, $parsed, $number);
    });
}

function flow_form_order_act_held(array $msg, array $parsed, string $number): array
{
    $tid = (string) ($msg['thread_id'] ?? '');
    $company = (string) ($parsed['company'] ?? flow_company_fallback());
    $offer = (string) ($parsed['offer'] ?? '');
    $store = flow_store();
    $existing = flow_form_order_existing($store, $company, $number);
    if ($existing > 0) {
        if (function_exists('flow_webshop_fill_from_mail')) {
            try {
                flow_webshop_fill_from_mail($store, $existing, $msg);
            } catch (Throwable) {
            }
        }
        $row = flow_get_reminder($store, $existing);
        if (is_array($row) && !in_array('vunnen', flow_parse_tags($row['tags'] ?? []), true)) {
            flow_form_order_mark_won($store, $row);
        }
        flow_form_order_close_won($store, $tid, $existing, $company);
        $live = flow_get_reminder($store, $existing);
        $out = [
            'action' => 'already_done',
            'why' => 'ordern har redan en påminnelse',
            'sent' => 0,
            'number' => $number,
            'reminder_id' => $existing,
            'won' => is_array($live) && in_array('vunnen', flow_parse_tags($live['tags'] ?? []), true),
        ];
        if (function_exists('flow_webshop_inbox_already')) {
            $done = flow_webshop_inbox_already($msg);
            if (is_array($done)) {
                $out['webshop'] = $done;
            }
        }

        return $out;
    }
    // Betald butiksorder blir vunnen i det vanliga butiksflödet, under samma lås.
    if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg)
        && function_exists('flow_webshop_mail_is_actionable') && flow_webshop_mail_is_actionable($msg)
        && function_exists('flow_webshop_inbox_apply')) {
        if (function_exists('flow_webshop_inbox_already')) {
            $done = flow_webshop_inbox_already($msg);
            if (is_array($done)) {
                return [
                    'action' => 'already_done',
                    'why' => 'ordern har redan en påminnelse',
                    'sent' => 0,
                    'number' => $number,
                    'reminder_id' => (int) ($done['reminder_id'] ?? 0),
                    'won' => true,
                    'webshop' => $done,
                ];
            }
        }
        try {
            $done = flow_webshop_inbox_apply($store, $msg, false);
        } catch (Throwable $e) {
            unset($e);
            if ($tid !== '') {
                flow_auto_note($tid, 'Webshoporder kunde inte sparas.');
            }

            return ['action' => 'skip', 'why' => 'webshoporder', 'sent' => 0, 'number' => $number, 'reminder_id' => 0, 'won' => false];
        }
        $rid = (int) ($done['reminder_id'] ?? 0);

        return [
            'action' => 'webshop_order',
            'why' => 'vunnen',
            'sent' => 0,
            'number' => $number,
            'reminder_id' => $rid,
            'won' => $rid > 0,
            'webshop' => $done,
        ];
    }
    $who = '';
    if ($offer !== '' && function_exists('flow_lead_reminder_owner')) {
        $who = (string) (flow_lead_reminder_owner($offer, $company)[1] ?? '');
    }
    $name = trim((string) ($parsed['name'] ?? ''));
    if ($name === '') {
        $name = 'Webshopkund';
    }
    $note = 'Webbshoporder ' . $number;
    if ($offer === 'sol+batteri') {
        $note .= "\nsolceller\nbatteri";
    } elseif ($offer !== '') {
        $note .= "\n" . $offer;
    }
    $productTitle = trim((string) ($parsed['product_title'] ?? ''));
    if ($productTitle !== '') {
        $note .= "\n" . $productTitle;
    }
    if ($tid !== '' && function_exists('flow_lead_mail_url')) {
        $link = flow_lead_mail_url($tid);
        if ($link !== '') {
            $note .= "\n" . $link;
        }
    }
    try {
        $created = flow_reminder_create_action($store, [
            'title' => $name . ' – Webbshoporder ' . $number,
            'name' => $name,
            'email' => (string) ($parsed['email'] ?? ''),
            'phone' => (string) ($parsed['phone'] ?? ''),
            'address' => (string) ($parsed['address'] ?? ''),
            'postal' => (string) ($parsed['postal'] ?? ''),
            'ort' => (string) ($parsed['city'] ?? ''),
            'company' => $company,
            'who' => $who,
            'note' => $note,
            'tags' => [],
            'webshop_order' => true,
        ], true);
    } catch (Throwable $e) {
        if ($tid !== '') {
            flow_auto_note($tid, 'Webbshoporder ' . $number . ' kunde inte sparas.');
        }

        return ['action' => 'form_order', 'why' => 'påminnelsen skapades inte', 'sent' => 0, 'number' => $number, 'reminder_id' => 0, 'won' => false];
    }
    $rid = (int) ($created['id'] ?? 0);
    flow_form_order_remember($store, $company, $number, $rid);
    $marked = $rid > 0 ? flow_form_order_mark_won($store, $created) : ['ok' => false, 'error' => 'påminnelsen saknas'];
    $won = !empty($marked['ok']);
    if ($won) {
        flow_form_order_close_won($store, $tid, $rid, $company);
    } elseif ($tid !== '') {
        $why = trim((string) ($marked['error'] ?? ''));
        flow_auto_note($tid, 'Webbshoporder ' . $number . ($why !== '' ? ': ' . $why : ' sattes inte som vunnen.'));
    }

    return [
        'action' => 'form_order',
        'why' => $won ? 'vunnen' : (trim((string) ($marked['error'] ?? '')) !== '' ? (string) $marked['error'] : 'inte vunnen'),
        'sent' => 0,
        'number' => $number,
        'reminder_id' => $rid,
        'won' => $won,
    ];
}
