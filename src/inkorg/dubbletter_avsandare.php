<?php

declare(strict_types=1);

/**
 * Dubbletter, avsändare, Filial-beslut och brevlåda.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Engångsstädning: alla regler bort, produktordlistor bort, instruktionen och produktetiketterna till startvärdet. Säkerhetskopior först. */
function flow_inkorg_rules_grok_only(): array
{
    $dir = flow_inkorg_dir();
    $stamp = date('Ymd-His');
    $backup = 'rules.backup-' . $stamp . '.json';
    $rulesDoc = flow_inkorg_json_file('rules.json');
    if (is_array($rulesDoc)) {
        $encoded = json_encode($rulesDoc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($encoded) || file_put_contents($dir . '/' . $backup, $encoded) === false) {
            throw new RuntimeException('Kunde inte göra säkerhetskopia.');
        }
    } elseif (!@copy($dir . '/rules.json', $dir . '/' . $backup)) {
        throw new RuntimeException('Kunde inte göra säkerhetskopia.');
    }
    $settingsDoc = flow_inkorg_json_file('settings.json');
    if (is_array($settingsDoc)) {
        $encoded = json_encode($settingsDoc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($encoded)) {
            @file_put_contents($dir . '/settings.backup-' . $stamp . '.json', $encoded);
        }
    } elseif (is_file($dir . '/settings.json')) {
        @copy($dir . '/settings.json', $dir . '/settings.backup-' . $stamp . '.json');
    }
    $res = flow_inkorg_locked('rules.json', function (?array $d) {
        $d = $d ?? [];
        $gone = array_values(array_map(fn($r) => (string) ($r['id'] ?? ''), (array) ($d['rules'] ?? [])));
        $d['rules'] = [];
        $d['removed_seeds'] = array_values(array_unique(array_merge((array) ($d['removed_seeds'] ?? []), $gone)));
        $lists = array_values(array_filter(array_keys((array) ($d['lists'] ?? [])), fn($id) => str_starts_with((string) $id, 'produkt-')));
        foreach ($lists as $l) {
            unset($d['lists'][$l]);
        }
        $d['removed_lists'] = array_values(array_unique(array_merge((array) ($d['removed_lists'] ?? []), $lists)));
        return [['deleted' => $gone], $d];
    });
    flow_inkorg_rules();
    $seed = flow_inkorg_seed_settings();
    flow_inkorg_settings_save($seed['intent'], $seed['product_tags']);
    return ['backup' => $backup, 'deleted' => count($res['deleted']), 'rules' => count(flow_inkorg_rules()), 'tags' => array_keys(flow_inkorg_tags())];
}


/** Befintliga dubbletter: Graph-ärenden som har en Help Scout-tvilling. Torrkörning om !$apply. */
function flow_inkorg_dedup_scan(bool $apply): array
{
    $meta = flow_inkorg_threads_meta();
    $pairs = [];
    $seen = [];
    foreach (flow_inkorg_messages() as $m) {
        $tid = (string) ($m['thread_id'] ?? $m['id']);
        if (!str_starts_with((string) ($m['source'] ?? ''), 'graph-') || isset($seen[$tid])) {
            continue;
        }
        $seen[$tid] = true;
        $twin = flow_inkorg_twin_find(flow_inkorg_sender_keys($m), (string) ($m['subject'] ?? ''), (string) ($m['received_at'] ?? ''), 'helpscout');
        if (!$twin['exact'] || $twin['thread_id'] === $tid) {
            continue;
        }
        $row = ['graph' => $tid, 'hs' => $twin['thread_id'], 'graph_deleted' => (string) ($meta[$tid]['deleted_at'] ?? '') !== ''];
        if ($apply && empty($meta[$tid]['duplicate_of'])) {
            flow_inkorg_merge_duplicate($tid, $twin['thread_id'], 'dubblett-hs');
            $row['merged'] = true;
        }
        $pairs[] = $row;
    }
    return ['ok' => true, 'apply' => $apply, 'pairs' => $pairs];
}

/** Länkar två ärenden som samma kund (båda håll). Inget flyttas eller raderas. */
function flow_inkorg_link_same_customer(string $a, string $b): array
{
    if ($a === '' || $b === '' || $a === $b) {
        throw new InvalidArgumentException('Två olika ärenden krävs.');
    }
    $known = array_column(flow_inkorg_threads(), 'id');
    if (!in_array($a, $known, true) || !in_array($b, $known, true)) {
        throw new InvalidArgumentException('Okänt ärende.');
    }
    foreach ([[$a, $b], [$b, $a]] as [$x, $y]) {
        flow_inkorg_thread_write($x, function (array $t) use ($y) {
            $t['same_customer'] = array_values(array_unique(array_merge((array) ($t['same_customer'] ?? []), [$y])));
            return $t;
        });
    }
    return ['ok' => true, 'linked' => [$a, $b]];
}

/** Flyttar ärendet $dupTid till papperskorgen som dubblett av $keepTid. Inget raderas. */
function flow_inkorg_merge_duplicate(string $dupTid, string $keepTid, string $by): string
{
    flow_inkorg_thread_write($dupTid, function (array $t) use ($keepTid, $by) {
        $t['deleted_at'] = date('c');
        $t['deleted_by'] = $by;
        $t['duplicate_of'] = $keepTid;
        $t['updated_at'] = date('c');
        return $t;
    });
    $convs = [];
    foreach (flow_inkorg_messages() as $m) {
        if ((string) ($m['thread_id'] ?? '') === $dupTid && (string) ($m['graph_conversation_id'] ?? '') !== '') {
            $convs[] = (string) $m['graph_conversation_id'];
        }
    }
    if ($convs && function_exists('flow_graph_state_update')) {
        flow_graph_state_update(function (array &$d) use ($convs, $keepTid) {
            foreach (array_unique($convs) as $c) {
                $d['conv'][$c] = $keepTid;
            }
            return true;
        });
    }
    return $dupTid;
}

/* ---------- Skicka från Inkorgen (förberett, brytaren AV) ---------- */

/** Avsändare per bolag: kontakt@ (inte contact@). */
function flow_inkorg_sender(string $company): string
{
    return flow_company_contact_email($company);
}

function flow_inkorg_send_status(): array
{
    return [
        'send_enabled' => flow_inkorg_send_enabled(),
        'senders' => ['hq' => flow_inkorg_sender('hq'), 'branch' => flow_inkorg_sender('branch')],
        'graph_fallback' => function_exists('flow_system_mail_graph'),
    ];
}

/** Kim-trådar (Filial) går från Kims personbrevlåda när kundens direct_person-krok finns. Bara avsändaren väljs, ingen grind. */
function flow_inkorg_kim_sender_opts(string $tid, string $company): array
{
    if ($company !== 'branch' || !function_exists('flow_branch_hs_kim_thread') || !flow_branch_hs_kim_thread($tid)) {
        return [];
    }
    $opts = ['branch_hs_kim' => true];
    if (!is_array(function_exists('flow_ext_mail_part') ? flow_ext_mail_part('direct_person', $opts, $company) : null)) {
        return [];
    }
    return $opts + [
        'person_email' => function_exists('flow_gp_catalog_person_email') ? flow_gp_catalog_person_email('branch_contact_person') : '',
        'from_name' => function_exists('flow_gp_catalog_sender_name') ? flow_gp_catalog_sender_name('branch') : flow_company_name('branch'),
    ];
}

/** Tydligt Filial eller Skåne i ämne eller formulär. «Filialvägen» och en webbadress räknas inte. */
function flow_inkorg_place_is_branch(string $text): bool
{
    $text = preg_replace('#https?://\S+#iu', ' ', $text) ?? $text;

    return function_exists('flow_ext_inkorg_place') && flow_ext_inkorg_place('text_is_region', $text) === true;
}

/** Äldsta inkommande mejlet. Butiksorder räknas inte som formulär. */
function flow_inkorg_thread_form_message(array $t): array
{
    $best = null;
    $bestAt = PHP_INT_MAX;
    $msgs = (array) ($t['messages'] ?? []);
    if ($msgs === [] && is_array($t['first'] ?? null)) {
        $msgs = [$t['first']];
    }
    foreach ($msgs as $m) {
        if (!is_array($m)) {
            continue;
        }
        $src = (string) ($m['source'] ?? '');
        if (str_starts_with($src, 'outbound')) {
            continue;
        }
        if (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($m)) {
            continue;
        }
        $at = strtotime((string) ($m['received_at'] ?? $m['date'] ?? '')) ?: 0;
        if ($best === null || ($at > 0 && $at < $bestAt)) {
            $best = $m;
            $bestAt = $at > 0 ? $at : $bestAt;
        }
    }
    return is_array($best) ? $best : [];
}

/** Äldsta inkommande formuläret. Butiksorder räknas inte som formulär. */
function flow_inkorg_thread_form_text(array $t): string
{
    $best = flow_inkorg_thread_form_message($t);
    if ($best === []) {
        return '';
    }
    return (string) ($best['subject'] ?? '') . "\n" . (string) ($best['body'] ?? '') . "\n" . (string) ($best['body_text'] ?? '');
}

/**
 * Grok först: ett kundlead är kopintresse, Ny lead, intent kop eller en leadplattform.
 * Information och support är inte lead.
 */
function flow_inkorg_customer_lead(array $thread, array $msg): bool
{
    $case = function_exists('flow_inkorg_case_of') ? flow_inkorg_case_of($msg, $thread) : [];
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'intent')) {
        $intent = (string) ($case['intent'] ?? '');
        if ($intent === 'kopintresse') {
            return true;
        }
        if ($intent !== '') {
            return false;
        }
    }
    if ($case !== [] && function_exists('flow_inkorg_case_confident') && flow_inkorg_case_confident($case, 'kind') && (string) ($case['kind'] ?? '') === 'information') {
        return false;
    }
    return function_exists('flow_lead_is_lead') && flow_lead_is_lead($thread, $msg);
}

/** Kodnät under klassningen: signerad handling, systemmejl eller leverantör. */
function flow_inkorg_branch_safety_reason(array $msg): string
{
    $blob = (string) ($msg['subject'] ?? '') . "\n" . (string) ($msg['body'] ?? '') . "\n" . (string) ($msg['body_text'] ?? '');
    if (preg_match('/signerad(?:\s+kopia)?|dokumentet är signerat|har signerats|e-?signering/iu', $blob) === 1) {
        return 'signerad handling';
    }
    if ((function_exists('flow_inkorg_is_fortnox_system') && flow_inkorg_is_fortnox_system($msg))
        || (function_exists('flow_lead_is_store_mail') && flow_lead_is_store_mail($msg))) {
        return 'systemmejl';
    }
    if (function_exists('flow_inkorg_case_supplier_backorder') && flow_inkorg_case_supplier_backorder($msg)) {
        return 'leverantör';
    }
    return '';
}

/** Huvudkontor-ärende som redan har ägare, order eller påminnelse byter inte bolag. */
function flow_inkorg_hq_keep_reason(array $t, array $msg): string
{
    $assignee = array_key_exists('assignee', $t) ? trim((string) $t['assignee']) : '';
    if ($assignee === '' && !array_key_exists('assignee', $t) && (string) ($t['id'] ?? '') !== '' && function_exists('flow_inkorg_thread_meta')) {
        $assignee = trim((string) (flow_inkorg_thread_meta((string) $t['id'])['assignee'] ?? ''));
    }
    if ($assignee !== '') {
        if (!function_exists('flow_company_of_person_token')) {
            $realign = dirname(__DIR__) . '/company_realign.php';
            if (is_file($realign)) {
                require_once $realign;
            }
        }
        $owner = function_exists('flow_company_of_person_token') ? flow_company_of_person_token($assignee) : '';
        // Personal i regionbolaget får följa med. Övriga ägare håller kvar hembolaget.
        $region = function_exists('flow_ext_inkorg_place') ? (string) (flow_ext_inkorg_place('region_company') ?? '') : '';
        if ($region === '' || $owner !== $region) {
            return 'har redan en ägare';
        }
    }
    if ((string) (($msg['labels']['type'] ?? '')) === 'Order') {
        return 'har redan en order';
    }
    $tid = (string) ($t['id'] ?? '');
    if ($tid !== '' && function_exists('flow_lead_find_reminder')) {
        $rem = flow_lead_find_reminder($tid, '');
        $home = function_exists('flow_ext_inkorg_place') ? (string) (flow_ext_inkorg_place('home_company') ?? '') : '';
        if (is_array($rem) && $home !== '' && function_exists('flow_inkorg_reminder_stored_company') && flow_inkorg_reminder_stored_company($rem) === $home) {
            $why = function_exists('flow_ext_inkorg_place') ? flow_ext_inkorg_place('keep_reminder_reason') : '';

            return is_string($why) && $why !== '' ? $why : 'har redan en påminnelse';
        }
    }
    return '';
}

/**
 * Filial/Skåne byter bolag bara för ett kundlead. Annars skip med orsak.
 *
 * @return array{switch:bool,skip:bool,reason:string}
 */
/**
 * Ort för bolag och ägare. Köpt lead (portal, kalkylformulär)
 * räknar bara kundens adress. Mallens Filial/Skåne får inte flytta en Huvudkontor-kund.
 */
function flow_inkorg_lead_place_text(array $thread, array $msg): string
{
    $portal = function_exists('flow_inkorg_purchase_portal_kind') ? flow_inkorg_purchase_portal_kind($msg) : '';
    $purchased = $portal !== '' || (function_exists('flow_lead_purchased') && flow_lead_purchased($msg));
    if ($purchased && function_exists('flow_lead_customer')) {
        return trim((string) (flow_lead_customer($msg)['address'] ?? ''));
    }
    return flow_inkorg_thread_form_text($thread);
}

function flow_inkorg_branch_lead_decision(array $t): array
{
    $none = ['switch' => false, 'skip' => false, 'reason' => ''];
    $msg = flow_inkorg_thread_form_message($t);
    $bought = function_exists('flow_inkorg_purchased_customer_place') ? flow_inkorg_purchased_customer_place($msg) : null;
    $fromBought = is_array($bought);
    $fromContact = false;
    if ($fromBought) {
        if (!flow_inkorg_contact_place_is_branch($bought)) {
            return $none;
        }
    } else {
        $contactPlace = function_exists('flow_inkorg_thread_contact_place') ? flow_inkorg_thread_contact_place($t) : null;
        $fromContact = is_array($contactPlace);
        if ($fromContact) {
            if (!flow_inkorg_contact_place_is_branch($contactPlace)) {
                return $none;
            }
        } elseif ($msg === [] || !flow_inkorg_place_is_branch(flow_inkorg_lead_place_text($t, $msg))) {
            return $none;
        }
    }
    $safety = flow_inkorg_branch_safety_reason($msg);
    if ($safety !== '') {
        return ['switch' => false, 'skip' => true, 'reason' => $safety];
    }
    $keep = flow_inkorg_hq_keep_reason($t, $msg);
    if ($keep !== '') {
        return ['switch' => false, 'skip' => true, 'reason' => $keep];
    }
    if (!flow_inkorg_customer_lead($t, $msg)) {
        return ['switch' => false, 'skip' => true, 'reason' => 'inte ett kundlead'];
    }
    $reason = 'kundlead anger Filial eller Skåne';
    if ($fromBought) {
        $reason = 'köpt leads adress är i Skåne';
    } elseif ($fromContact) {
        $reason = 'kontaktens adress är i Skåne';
    }

    return ['switch' => true, 'skip' => false, 'reason' => $reason];
}

/** Ligger brevlådan på bolagets egen domän (companies.<bolag>.domain)? Kund utan bolaget: nej. */
function flow_inkorg_mailbox_in_company_domain(string $mailbox, string $company): bool
{
    $domain = isset(flow_company_catalog()[$company]) ? flow_company_domain($company) : '';

    return $domain !== '' && str_contains(mb_strtolower($mailbox), '@' . $domain);
}

/** Bolag från mejlbox eller varumärke, utan ort i texten. */
function flow_inkorg_thread_mailbox_company(array $t): string
{
    $b = (string) ($t['brand'] ?? '');
    if (in_array($b, flow_company_scan_ids(), true)) {
        return $b;
    }
    foreach (array_reverse((array) ($t['messages'] ?? [])) as $m) {
        $gm = mb_strtolower((string) ($m['graph_mailbox'] ?? ''));
        $src = (string) ($m['source'] ?? '');
        if (in_array('branch', flow_company_scan_ids(), true) && (str_contains($gm, 'branch-demo') || flow_inkorg_mailbox_in_company_domain($gm, 'branch') || $src === 'graph-branch')) {
            return 'branch';
        }
        if (in_array('hq', flow_company_scan_ids(), true) && (str_contains($gm, 'hq-demo') || flow_inkorg_mailbox_in_company_domain($gm, 'hq') || $src === 'graph-hq')) {
            return 'hq';
        }
    }
    return flow_company_fallback();
}

/** Bolag för ett ärende. Låst bolag vinner. Annars mejlboxen, sedan Filial/Skåne i kundlead. */
function flow_inkorg_thread_company(array $t): string
{
    $locked = function_exists('flow_inkorg_thread_locked_company') ? flow_inkorg_thread_locked_company($t) : '';
    if ($locked !== '') {
        return $locked;
    }
    $mail = flow_inkorg_thread_mailbox_company($t);
    if ($mail === 'branch') {
        return 'branch';
    }
    $decision = flow_inkorg_branch_lead_decision($t);
    if (in_array('branch', flow_company_scan_ids(), true) && !empty($decision['switch'])) {
        return 'branch';
    }
    return $mail === '' ? flow_company_fallback() : $mail;
}

/** Delade kontaktbrevlådor. Personliga adresser på samma domän är inte en brevlåda. */
function flow_inkorg_mailbox_address(string $a): bool
{
    $a = mb_strtolower(trim($a));
    $own = array_filter(array_map('flow_company_contact_email', flow_company_scan_ids()), static fn($m) => $m !== '');

    return in_array($a, $own, true);
}

/**
 * Våra adresser är aldrig kunden.
 * Varje adress på company.example.com, branch.example.com och flowstack.example.test.
 * På testleadsdomänen (config test_lead_address) bara <lokal>@ och <lokal>+inkorg@. Övriga där, även <lokal>+test-, är kunden.
 */
function flow_inkorg_own_address(string $a): bool
{
    $a = mb_strtolower(trim($a));
    if (preg_match('/<([^>]+)>/', $a, $m) === 1) {
        $a = mb_strtolower(trim($m[1]));
    }
    if ($a === '' || !str_contains($a, '@')) {
        return false;
    }
    if (in_array($a, flow_test_lead_own_addresses(), true)) {
        return true;
    }
    $dom = (string) substr(strrchr($a, '@') ?: '', 1);
    // <lokal>+test-… på testleadsdomänen är kunden (ett testlead), även när domänen är bolagets egen.
    if (flow_test_lead_domain_match($dom) && str_starts_with((string) strstr($a, '@', true), flow_test_lead_local() . '+')) {
        return false;
    }
    return in_array($dom, flow_internal_domains(), true);
}

/** Mottagare som inte får ett manuellt svar: plattform, kontakt@ eller no-reply. Personalens egna adresser får svar i tråden. */
function flow_inkorg_reply_blocked(string $email): bool
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return true;
    }
    if (function_exists('flow_lead_platform') && flow_lead_platform($email) !== '') {
        return true;
    }
    if (flow_inkorg_mailbox_address($email)) {
        return true;
    }
    $local = (string) strstr($email, '@', true);
    return preg_match('/^(no-?reply|donotreply|do-not-reply|mailer-daemon|notifications?)([.+_-]|$)/', $local) === 1;
}

/**
 * Nytt importerat arkivärende som redan kommit in via Graph (samma mejl): Graph-kopian flyttas till
 * papperskorgen (deleted_by dubblett-hs, kan återställas) och svar i samma Graph-konversation trådas hit.
 */
function flow_inkorg_hs_absorb_graph(string $hsTid): array
{
    $first = null;
    foreach (flow_inkorg_messages() as $m) {
        if ((string) ($m['thread_id'] ?? '') === $hsTid && (string) ($m['hs_thread_type'] ?? 'customer') === 'customer') {
            $first = $m;
            break;
        }
    }
    if ($first === null) {
        return [];
    }
    $twin = flow_inkorg_twin_find(flow_inkorg_sender_keys($first), (string) ($first['subject'] ?? ''), (string) ($first['received_at'] ?? ''), 'graph-');
    if (!$twin['exact'] || $twin['thread_id'] === $hsTid) {
        return [];
    }
    return [flow_inkorg_merge_duplicate($twin['thread_id'], $hsTid, 'dubblett-hs')];
}
