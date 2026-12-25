<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, inställningar för Inkorgens automatik: läsa, spara och återställa.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del A, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Grok-instruktionens avsnitt om köpintresse och automatik. Kundens egen text (krok templates, nyckel inkorg_intent_text)
 * gäller när den finns, annars den neutrala standarden.
 */
function flow_auto_intent_text(): string
{
    $custom = flow_ext_template('inkorg_intent_text');
    if (is_callable($custom)) {
        return (string) $custom();
    }

    return "\n\nKöpintresse och automatik:\n"
        . "- intent=kop och type Ny lead när någon vill ha offert eller pris, eller vill köpa eller beställa. Det är aldrig type Information.\n"
        . "- Den som vill sälja eller samarbeta, eller skriver till många mottagare, är inte intent=kop. En tråd som personal startat, även Re:, är inte intent=kop.\n"
        . "- question = kundens specifika fråga (kort), annars tomt. Formulärfält och standardtext räknas inte som fråga. Fyll question även vid avvikelse från standardpaketet (annan kabellängd, annan modell, extrakostnad, fråga om installationstid, «går det att…») och vid tvekan.\n"
        . "- intent=annat och type Kräver åtgärd från oss när ärendet gäller en befintlig kund men utan köpintresse (fel, frågor, support, service eller faktura). Sätt inte product och lämna offer tomt.\n"
        . "- intent=skrap för nyhetsbrev, reklam och skräp (type Skräp).\n"
        . "- intent=information för orderbekräftelser och annan information från leverantörer som inte kräver åtgärd (type Information).";
}

function flow_auto_settings(): array
{
    $d = function_exists('flow_inkorg_settings_doc') ? flow_inkorg_settings_doc() : null;
    $d = is_array($d) ? $d : [];
    $only = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) ($d['auto_quote_only_from'] ?? '')) ?: []), fn($x) => $x !== ''));
    $tpl = (array) ($d['quote_templates'] ?? []) + flow_auto_quote_seed();
    $fill = flow_ext_template('inkorg_quote_fill');
    if (is_callable($fill)) {
        $tpl = (array) $fill($tpl);
    }
    return [
        'quote_enabled' => !empty($d['auto_quote_enabled']),
        'follow_receipt_enabled' => !empty($d['follow_receipt_enabled']) && $d['follow_receipt_enabled'] !== '0',
        'grok_decides' => !empty($d['grok_decides']) && $d['grok_decides'] !== '0',
        'unknown_product_ask' => !empty($d['unknown_product_ask_enabled']),
        'only_from' => array_map('mb_strtolower', $only),
        'trash_spam' => !array_key_exists('auto_trash_spam', $d) || !empty($d['auto_trash_spam']),
        'sol_calendar_mail_off' => array_key_exists('sol_calendar_mail_off', $d) ? !empty($d['sol_calendar_mail_off']) : (bool) flow_inkorg_kundregler('sol_calendar_mail_off_default'),
        'templates' => $tpl,
        'min_confidence' => flow_auto_min_confidence_value($d),
        'per_hour' => flow_auto_cap_bound($d['auto_send_per_hour'] ?? null, 1, 500, 10),
        'per_day' => flow_auto_cap_bound($d['auto_send_per_day'] ?? null, 1, 2000, 40),
        'lead_sellers' => flow_lead_seller_rows(),
    ];
}

/**
 * Sparad 80 är den gamla standarden och följer review_min_confidence.
 * Andra sparade värden lämnas. Saknas nyckeln används gränsen.
 *
 * @param array<string, mixed> $d
 * @return array{value:int,report:string,was:?int}
 */
function flow_auto_min_confidence_pick(array $d): array
{
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    if (!array_key_exists('auto_min_confidence', $d) || $d['auto_min_confidence'] === '' || $d['auto_min_confidence'] === null) {
        return ['value' => $floor, 'report' => 'saknas, standard ' . $floor, 'was' => null];
    }
    $saved = (int) $d['auto_min_confidence'];
    if ($saved === 80) {
        return ['value' => $floor, 'report' => 'sparad 80 sänkt till ' . $floor, 'was' => 80];
    }
    $value = max(50, min(100, $saved));
    if ($value !== $saved) {
        return ['value' => $value, 'report' => 'sparad ' . $saved . ' begränsad till ' . $value, 'was' => $saved];
    }

    return ['value' => $value, 'report' => 'sparad ' . $value . ' lämnas', 'was' => $saved];
}

/** @param array<string, mixed> $d */
function flow_auto_min_confidence_value(array $d): int
{
    $pick = flow_auto_min_confidence_pick($d);
    $GLOBALS['_FLOW_AUTO_MIN_CONFIDENCE_REPORT'] = $pick['report'];

    return $pick['value'];
}

/** @param array<string, mixed> $in */
function flow_auto_min_confidence_store(array $in): int
{
    $floor = function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70;
    $posted = array_key_exists('auto_min_confidence', $in) ? (int) $in['auto_min_confidence'] : $floor;
    if ($posted === 80) {
        $GLOBALS['_FLOW_AUTO_MIN_CONFIDENCE_REPORT'] = 'sparad 80 sänkt till ' . $floor;

        return $floor;
    }
    $value = max(50, min(100, $posted));
    $GLOBALS['_FLOW_AUTO_MIN_CONFIDENCE_REPORT'] = $value === $posted
        ? 'sparad ' . $value . ' lämnas'
        : 'sparad ' . $posted . ' begränsad till ' . $value;

    return $value;
}

/**
 * Skriver om auto_min_confidence bara när filen fortfarande har 80.
 *
 * @return array{review_min_confidence:int,auto_min_confidence:int,report:string,rewritten:bool}
 */
function flow_inkorg_review_threshold_migrate(): array
{
    $d = function_exists('flow_inkorg_json_file') ? flow_inkorg_json_file('settings.json') : null;
    $d = is_array($d) ? $d : [];
    $pick = flow_auto_min_confidence_pick($d);
    $report = [
        'review_min_confidence' => function_exists('flow_inkorg_review_min_confidence') ? flow_inkorg_review_min_confidence() : 70,
        'auto_min_confidence' => $pick['value'],
        'report' => $pick['report'],
        'rewritten' => false,
    ];
    if (($pick['was'] ?? null) !== 80) {
        return $report;
    }
    $wrote = flow_inkorg_locked('settings.json', function (?array $cur) use ($pick) {
        $cur = $cur ?? [];
        if ((int) ($cur['auto_min_confidence'] ?? 0) !== 80) {
            return [false, null];
        }
        $cur['auto_min_confidence'] = $pick['value'];

        return [true, $cur];
    });
    $report['rewritten'] = $wrote === true;

    return $report;
}

function flow_auto_cap_bound(mixed $raw, int $min, int $max, int $fallback): int
{
    if ($raw === null || $raw === '') {
        return $fallback;
    }
    $n = (int) $raw;
    if ($n < $min) {
        return $fallback;
    }
    return min($max, $n);
}


/**
 * Regler som styr automatisk offert. Samma text visas på Regler-sidan.
 * Kundens egna rader (krok templates, nyckel inkorg_rule_lines) gäller när de finns, annars de neutrala.
 *
 * @return list<string>
 */
function flow_auto_rule_lines(): array
{
    $custom = flow_ext_template('inkorg_rule_lines');
    if (is_callable($custom)) {
        return array_values((array) $custom());
    }

    return [
        'Grok läser hela mejltexten och sätter typ, avsikt och produkt. Osäkert eller tyst svar hamnar i Behöver granskas.',
        'Automatisk offert skickas bara när «Skicka offerter automatiskt» är på, och bara vid första kontakten. En e-postadress som redan fått en offert de senaste 7 dagarna får ingen ny.',
        'Offertmallarna läggs in per kund. Är mallen tom skickas ingen automatisk offert.',
        'Offerten hålls med en anteckning om kundens e-post saknas, om mottagaren är en no-reply- eller formuläradress, eller om inlämningen är ett uppenbart test.',
        'Nyhetsbrev, reklam och skräp går direkt till Papperskorgen när den inställningen är på. Automatiken flyttar aldrig ett lead med produkt dit.',
        'Allt utskick går genom utskicksspärren.',
    ];
}

function flow_auto_settings_save(array $in): array
{
    return flow_inkorg_locked('settings.json', function (?array $d) use ($in) {
        $d = $d ?? [];
        $d['auto_quote_enabled'] = !empty($in['auto_quote_enabled']);
        $d['follow_receipt_enabled'] = !empty($in['follow_receipt_enabled']);
        $d['grok_decides'] = !empty($in['grok_decides']);
        $d['unknown_product_ask_enabled'] = !empty($in['unknown_product_ask_enabled']);
        $d['auto_trash_spam'] = !empty($in['auto_trash_spam']);
        $d['sol_calendar_mail_off'] = !empty($in['sol_calendar_mail_off']);
        $d['auto_quote_only_from'] = trim(mb_substr((string) ($in['auto_quote_only_from'] ?? ''), 0, 500));
        if (array_key_exists('lead_sellers', $in)) {
            $d['lead_sellers'] = flow_lead_seller_merge_input($in['lead_sellers'], (array) ($d['lead_sellers'] ?? []));
        }
        $d['auto_min_confidence'] = flow_auto_min_confidence_store($in);
        $d['auto_send_per_hour'] = flow_auto_cap_bound($in['auto_send_per_hour'] ?? ($d['auto_send_per_hour'] ?? null), 1, 500, 10);
        $d['auto_send_per_day'] = flow_auto_cap_bound($in['auto_send_per_day'] ?? ($d['auto_send_per_day'] ?? null), 1, 2000, 40);
        if (array_key_exists('follow_receipt', $in)) {
            $d['follow_receipt'] = mb_substr(trim(str_replace("\r\n", "\n", (string) $in['follow_receipt'])), 0, 500);
        }
        $tpl = [];
        foreach (array_keys(flow_auto_quote_seed()) as $k) {
            $tpl[$k] = mb_substr(str_replace("\r\n", "\n", (string) (($in['tpl'] ?? [])[$k] ?? '')), 0, 8000);
        }
        $d['quote_templates'] = $tpl;
        flow_inkorg_section_mark($d, 'automatik');
        return [$d, $d];
    });
}

/**
 * Hook inbox.quote_enabled. Sätter bara auto_quote_enabled och läser tillbaka.
 * Mallar och övriga nycklar skrivs inte om. Utan värdet, eller med mode get/state, bara läsning.
 */
function flow_auto_quote_enabled_hook(array $in): array
{
    if (flow_auto_quote_enabled_is_read($in)) {
        return flow_auto_quote_enabled_read();
    }
    $on = flow_auto_quote_enabled_bool($in['auto_quote_enabled']);
    if (flow_inkorg_settings_doc() === null) {
        return ['ok' => false, 'error' => 'settings.json kunde inte läsas.'];
    }
    flow_inkorg_locked('settings.json', function (?array $d) use ($on) {
        $d = $d ?? [];
        if (array_key_exists('auto_quote_enabled', $d) && $d['auto_quote_enabled'] === $on) {
            return [true, null];
        }
        $d['auto_quote_enabled'] = $on;
        return [true, $d];
    });
    $state = flow_auto_quote_enabled_read();
    if (empty($state['ok']) || $state['auto_quote_enabled'] !== $on) {
        return ['ok' => false, 'error' => 'auto_quote_enabled sparades inte.'];
    }
    return $state;
}

function flow_auto_quote_enabled_is_read(array $in): bool
{
    $mode = strtolower(trim((string) ($in['mode'] ?? '')));
    if (in_array($mode, ['get', 'state', 'read'], true)) {
        return true;
    }
    return !array_key_exists('auto_quote_enabled', $in);
}

function flow_auto_quote_enabled_bool(mixed $raw): bool
{
    if (is_bool($raw)) {
        return $raw;
    }
    if (is_int($raw) && ($raw === 0 || $raw === 1)) {
        return $raw === 1;
    }
    if (is_string($raw)) {
        $s = strtolower(trim($raw));
        if (in_array($s, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($s, ['0', 'false', 'off', 'no', ''], true)) {
            return false;
        }
    }
    throw new InvalidArgumentException('auto_quote_enabled ska vara sant eller falskt.');
}

function flow_auto_quote_enabled_read(): array
{
    $d = flow_inkorg_settings_doc();
    if ($d === null) {
        return ['ok' => false, 'error' => 'settings.json kunde inte läsas.'];
    }
    $stored = $d['auto_quote_enabled'] ?? false;

    return ['ok' => true, 'auto_quote_enabled' => !empty($stored) && $stored !== '0'];
}

/**
 * Diskens settings.json, inte SQL-raden. null = filen finns men går inte att läsa.
 *
 * @return array<string, mixed>|null
 */
function flow_inkorg_settings_restore_disk(): ?array
{
    if (function_exists('flow_inkorg_side_json_doc')) {
        return flow_inkorg_side_json_doc('settings.json');
    }
    if (!function_exists('flow_inkorg_json_side_disk')) {
        return [];
    }

    return flow_inkorg_json_side_disk('settings.json');
}

/**
 * Disknycklar fyller luckor. graph_person-flaggor som redan finns i SQL lämnas.
 *
 * @param array<string, mixed> $sql
 * @param array<string, mixed> $disk
 * @return array<string, mixed>
 */
function flow_inkorg_settings_restore_merge(array $sql, array $disk): array
{
    $out = $sql;
    foreach ($disk as $key => $value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (($key === 'graph_person_mail' || $key === 'graph_person_calendar') && array_key_exists($key, $sql)) {
            continue;
        }
        if (!array_key_exists($key, $sql)) {
            $out[$key] = $value;
        }
    }

    return $out;
}

/**
 * Nyckelnamn och antal. Inga värden.
 *
 * @param array<string, mixed> $sql
 * @param array<string, mixed> $disk
 * @return array{keys:list<string>,counts:array{disk:int,sql:int,fill:int,keep:int}}
 */
function flow_inkorg_settings_restore_view(array $sql, array $disk): array
{
    $fill = [];
    foreach ($disk as $key => $_value) {
        if (!is_string($key) || $key === '') {
            continue;
        }
        if (($key === 'graph_person_mail' || $key === 'graph_person_calendar') && array_key_exists($key, $sql)) {
            continue;
        }
        if (!array_key_exists($key, $sql)) {
            $fill[] = $key;
        }
    }
    $stored = $sql['auto_quote_enabled'] ?? false;
    $on = !empty($stored) && $stored !== '0';
    if (!$on && !in_array('auto_quote_enabled', $fill, true)) {
        $fill[] = 'auto_quote_enabled';
    }
    sort($fill);

    return [
        'keys' => $fill,
        'counts' => [
            'disk' => count($disk),
            'sql' => count($sql),
            'fill' => count($fill),
            'keep' => count($sql),
        ],
    ];
}

/** @param array<string, mixed> $doc */
function flow_inkorg_settings_restore_undo_save(string $undoId, array $doc): void
{
    $pdo = flow_inbox_undo_default_pdo();
    // Ångerposten ligger i SQL per kund (inbox_undo_data); den gamla katalogen är bara reserv för äldre poster.
    if (!$pdo instanceof PDO || !flow_inbox_undo_save($pdo, 'settings_restore', $undoId, ['undo_id' => $undoId, 'doc' => $doc])) {
        throw new RuntimeException('Ångring kunde inte sparas.');
    }
}

/**
 * inbox.settings_restore. dry=1 är standard. Skriver ingen SQL och skickar inget.
 * dry=0 med confirm=restore fyller SQL från disk, behåller graph_person-flaggor,
 * sparar undo_id och sätter auto_quote_enabled.
 *
 * @param array<string, mixed> $in
 * @return array<string, mixed>
 */
function flow_inkorg_settings_restore(array $in): array
{
    $dry = function_exists('flow_auto_send_quote_is_dry') ? flow_auto_send_quote_is_dry($in) : !array_key_exists('dry', $in);
    $base = [
        'ok' => false,
        'dry' => $dry ? 1 : 0,
        'sent' => 0,
        'would_send' => false,
    ];
    $disk = flow_inkorg_settings_restore_disk();
    if ($disk === null) {
        return array_merge($base, ['error' => 'settings.json kunde inte läsas.']);
    }
    $sql = flow_inkorg_settings_doc();
    if ($sql === null) {
        return array_merge($base, ['error' => 'settings.json kunde inte läsas.']);
    }
    $view = flow_inkorg_settings_restore_view($sql, $disk);
    if ($dry) {
        return array_merge($base, [
            'ok' => true,
            'keys' => $view['keys'],
            'counts' => $view['counts'],
            'wrote' => 0,
        ]);
    }
    if (trim((string) ($in['confirm'] ?? '')) !== 'restore') {
        return array_merge($base, ['error' => 'confirm', 'wrote' => 0]);
    }
    $undoId = bin2hex(random_bytes(8));
    flow_inkorg_settings_restore_undo_save($undoId, $sql);
    flow_inkorg_locked('settings.json', static function (?array $current) use ($disk): array {
        $next = flow_inkorg_settings_restore_merge(is_array($current) ? $current : [], $disk);
        $next['auto_quote_enabled'] = true;

        return [true, $next];
    });

    return array_merge($base, [
        'ok' => true,
        'undo_id' => $undoId,
        'keys' => $view['keys'],
        'counts' => $view['counts'],
        'wrote' => 1,
    ]);
}

/** Lägger till Sams regler i den redigerbara instruktionen en gång (synlig och ändringsbar). */
function flow_auto_intent_migrate(): void
{
    flow_inkorg_locked('settings.json', function (?array $d) {
        $d = $d ?? [];
        if (!empty($d['intent_auto_v1'])) {
            return [false, null];
        }
        $cur = trim((string) ($d['intent'] ?? ''));
        if ($cur === '') {
            $cur = (string) flow_inkorg_seed_settings()['intent'];
        }
        $d['intent'] = $cur . flow_auto_intent_text();
        $d['intent_auto_v1'] = date('c');
        return [true, $d];
    });
}

/** Lägger service-raden i den redigerbara instruktionen en gång. */
function flow_inkorg_service_intent_migrate(): void
{
    if (!function_exists('flow_inkorg_locked') || !function_exists('flow_inkorg_service_prompt_line')) {
        return;
    }
    $line = "\n- " . flow_inkorg_service_prompt_line();
    flow_inkorg_locked('settings.json', static function (?array $d) use ($line) {
        $d = $d ?? [];
        if (!empty($d['service_intent_v1'])) {
            return [false, null];
        }
        $cur = trim((string) ($d['intent'] ?? ''));
        if ($cur !== '' && !str_contains($cur, 'utan köpintresse är type Service')) {
            $d['intent'] = $cur . $line;
        }
        $d['service_intent_v1'] = date('c');
        return [true, $d];
    });
}

/**
 * Lägger privatperson- och formulärregeln i den redigerbara instruktionen en gång.
 * Skriver bara instruktionstexten. Klassar inte om gamla ärenden och skickar inget.
 */
function flow_inkorg_lead_form_intent_migrate(): void
{
    // Raden är kundens (FLOW:s solceller och laddbox): bara kunder med egen promptdel får den lagd i sin instruktion.
    if (!function_exists('flow_inkorg_locked') || flow_inkorg_prompt_part('lead_rules') === '') {
        return;
    }
    $marker = 'Kalkylator- och CTA-formulär';
    $line = "\n- Ett mejl från en privatperson om sol, batteri eller Elbilsladdare är Ny lead när avsändaren inte uttryckligen ber om service eller support och inte beskriver fel eller problem på en befintlig anläggning. "
        . $marker
        . " med Adress, Paneler och Pris för solceller, och formulär från Hitta-Solceller, Wix och Omtago, är Ny lead. Service och support kräver uttryckliga ord om fel, problem eller service på en befintlig anläggning. Leverantör, reklam och nyhetsbrev är Information eller Skräp. Saknas känd produkt lämnas offer tomt och ingen påminnelse skapas.";
    $old = 'Ny lead om det är en tydlig ny offertförfrågan';
    $newer = 'Ny lead även utan ordet offert, till exempel ett kalkylator- eller CTA-formulär, när det inte uttryckligen är service eller support på en befintlig anläggning';
    flow_inkorg_locked('settings.json', static function (?array $d) use ($marker, $line, $old, $newer): array {
        $d = $d ?? [];
        if (!empty($d['lead_form_intent_v1'])) {
            return [false, null];
        }
        $cur = (string) ($d['intent'] ?? '');
        $next = str_replace($old, $newer, $cur);
        if ($next !== '' && !str_contains($next, $marker)) {
            $next .= $line;
        }
        $d['intent'] = $next;
        $d['lead_form_intent_v1'] = date('c');

        return [true, $d];
    });
}

/**
 * Hopp över påminnelse eller offert. Bara SQL, ingen JSON-fil och ingen kundadress.
 */
function flow_inkorg_sales_skip_log(string $threadId, string $label, string $reason, string $path): void
{
    if ($reason === '') {
        return;
    }
    try {
        $store = function_exists('flow_store') ? flow_store() : null;
    } catch (Throwable $e) {
        unset($e);
        return;
    }
    if (!$store instanceof FlowPdoStore) {
        return;
    }
    $driver = function_exists('flow_driver') && flow_driver() === 'mysql' ? 'mysql' : 'sqlite';
    flow_ensure_inbox_service_skip($store->pdo(), $driver);
    InboxRestRepository::insertServiceSkip(
        $store->pdo(),
        date('Y-m-d H:i:s'),
        mb_substr($threadId, 0, 64),
        mb_substr($label, 0, 64),
        mb_substr($reason, 0, 200),
        mb_substr($path, 0, 32)
    );
}
